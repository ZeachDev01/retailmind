'use strict';

const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const fs = require('node:fs/promises');
const http = require('node:http');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {once} = require('node:events');
const {setTimeout: delay} = require('node:timers/promises');

async function withOrigin(storage, monitoring, check) {
    const reservation = net.createServer();
    await new Promise(resolve => reservation.listen(0, '127.0.0.1', resolve));
    const {port} = reservation.address();
    await new Promise(resolve => reservation.close(resolve));
    const server = spawn(process.env.PHP_BINARY || 'php', ['-S', `127.0.0.1:${port}`, '-t', 'src/frontend'], {
        env: {...process.env, BACKUP_STORAGE_PATH: storage, RETAILMIND_REMOTE: monitoring ? '1' : '0',
            RETAILMIND_TUNNEL_HOST: 'approved.trycloudflare.com'},
        stdio: ['ignore', 'ignore', 'pipe']
    });
    const closed = once(server, 'close');
    const listening = new Promise(resolve => server.stderr.once('data', resolve));
    const status = headers => new Promise((resolve, reject) => {
        http.get({host: '127.0.0.1', port, path: '/components/backup/recovery.php',
            headers: {accept: 'application/json', ...headers}}, response => {
            response.resume();
            response.once('end', () => resolve(response.statusCode));
        }).on('error', reject);
    });
    try {
        await Promise.race([listening, closed, delay(3000, null, {ref: false})]);
        await check(status);
    } finally {
        server.kill();
        await closed;
    }
}

(async () => {
    const storage = await fs.mkdtemp(path.join(os.tmpdir(), 'rm-ingress-test-'));
    try {
        await withOrigin(storage, true, async status => {
            assert.equal(await status({host: 'approved.trycloudflare.com'}), 403,
                'A monitoring origin does not grant access to the Recovery Console');
        });
        await withOrigin(storage, false, async status => {
            assert.equal(await status({host: 'monitoring.example.test', 'x-forwarded-host': 'approved.trycloudflare.com'}), 403,
                'Forwarded hostname alone does not authorize access');
            assert.equal(await status({host: 'localhost'}), 200, 'Loopback access still works');
            assert.equal(await status({host: '192.168.1.20'}), 200, 'Private LAN host still works');
            assert.equal(await status({host: 'approved.trycloudflare.com', 'cf-ray': 'fixture'}), 200,
                'Approved loopback tunnel keeps full access');
            assert.equal(await status({host: 'unapproved.trycloudflare.com'}), 403,
                'An unapproved public host is classified as monitoring');
        });
        console.log('Tunnel ingress HTTP: passed');
    } finally {
        await fs.rm(storage, {recursive: true, force: true});
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
