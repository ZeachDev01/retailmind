const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Super Administrator provisioning: skipped (set RUN_DB_TESTS=1)');
    process.exit(0);
}

(async () => {
    const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
    const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-provisioning-'));
    const php = process.env.PHP_BINARY || 'php';
    const env = {...process.env, DB_NAME: database, SESSION_SAVE_PATH: path.join(temp, 'sessions'),
        SESSION_SECURE_COOKIE: 'false', BACKUP_STORAGE_PATH: temp};
    const fixture = action => spawnSync(php, ['src/backend/tests/support/theme_fixture.php', action, database], {env, encoding: 'utf8'});
    const provision = () => spawnSync(php, ['src/backend/scripts/provision_superadmin.php'], {env, encoding: 'utf8'});
    let server;
    try {
        const setup = fixture('fresh_install');
        assert.equal(setup.status, 0, setup.stderr || setup.stdout);
        const provisioned = provision();
        assert.equal(provisioned.status, 0, 'Offline provisioning must succeed on a freshly imported schema');
        const temporaryPassword = provisioned.stdout.match(/^Temporary password: (\S+)\r?$/m)?.[1];
        assert(temporaryPassword, 'Provisioning supplies a temporary credential');
        const repeated = provision();
        assert.notEqual(repeated.status, 0, 'Provisioning cannot replace an account that is already enrolled');
        assert.doesNotMatch(repeated.stdout, /^Temporary password:/m);

        server = spawn(php, ['-S', '127.0.0.1:0', '-t', 'src/frontend'], {env});
        const origin = await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.once('exit', code => reject(new Error(`HTTP fixture exited (${code})`)));
            server.stderr.on('data', chunk => {
                const match = String(chunk).match(/\(http:\/\/127\.0\.0\.1:(\d+)\) started/);
                if (match) resolve(`http://127.0.0.1:${match[1]}`);
            });
        });
        const csrf = await fetch(`${origin}/?csrf_refresh=1`);
        const cookie = csrf.headers.getSetCookie()[0].split(';', 1)[0];
        const {csrf_token} = await csrf.json();
        const login = await fetch(origin, {method: 'POST', redirect: 'manual', headers: {cookie},
            body: new URLSearchParams({username: 'superadmin', password: temporaryPassword, csrf_token})});
        const destination = login.headers.get('location');
        assert.match(destination ?? '', /(?:super_administrator\/dashboard|auth\/change_password)\.php$/);
        const session = login.headers.getSetCookie()[0].split(';', 1)[0];
        const workspace = await fetch(`${origin}/components/super_administrator/dashboard.php`, {
            redirect: 'manual', headers: {cookie: session},
        });
        assert.equal(workspace.headers.get('location'), '/components/auth/change_password.php',
            'First sign-in requires password change before accessing the Workspace');
        console.log('Super Administrator provisioning HTTP: passed');
    } finally {
        if (server) {
            const stopped = new Promise(resolve => server.once('exit', resolve));
            server.kill();
            await stopped;
        }
        const cleanup = fixture('cleanup');
        fs.rmSync(temp, {recursive: true, force: true});
        assert.equal(cleanup.status, 0, cleanup.stderr || cleanup.stdout);
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
