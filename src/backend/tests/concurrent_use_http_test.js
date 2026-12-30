'use strict';

// node src/backend/tests/concurrent_use_http_test.js
const assert = require('node:assert/strict');
const {execFileSync, spawn} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {request} = require('playwright');

const routes = [
    ['cashier', 'cashier/pos.php?action=catalog_sync'],
    ['inventory_manager', 'inventory_management/inventory_overview.php?action=product_page'],
    ['admin', 'administrator/dashboard.php'],
    ['reporting', 'report/report_generation.php?report=inventory_valuation&product_id=1'],
    ['super_admin', 'super_administrator/dashboard.php'],
];
const php = process.env.PHP_BINARY || 'php';
const rounds = Number(process.env.PERFORMANCE_ROUNDS || 20);

assert.ok(Number.isInteger(rounds) && rounds > 0);
function report(size, phase, accounts, workload, outcome, samplesMs) {
    if (!samplesMs.length) return;
    const sorted = samplesMs.toSorted((a, b) => a - b);
    const n = sorted.length;
    const median = Number(((sorted[Math.floor(n/2)] + sorted[Math.floor((n-1)/2)]) / 2).toFixed(2));
    console.log(JSON.stringify({size, phase, accounts, workload, outcome, n, median, p95: sorted[Math.ceil(n*.95)-1], samplesMs}));
}

async function run(size) {
    const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
    const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-load-'));
    const env = {...process.env, BACKUP_STORAGE_PATH: path.join(temp, 'private'), SESSION_SAVE_PATH: path.join(temp, 'sessions'),
        SESSION_SECURE_COOKIE: 'false', RM_THEME_TEST_DATABASE: database, DB_NAME: database};
    const options = {cwd: path.resolve(__dirname, '../../..'), env};
    const args = action => ['-d', 'sys_temp_dir=' + temp, 'src/backend/tests/support/theme_fixture.php', action, database, String(size), String(rounds)];
    const fixture = action => execFileSync(php, args(action), options);
    const workers = [], clients = [];
    try {
        const {password} = JSON.parse(fixture('create'));
        console.log(JSON.stringify({size, rounds, ...JSON.parse(fixture('concurrent_catalog'))}));
        for (const [role] of routes) {
            const worker = spawn(php, ['-d', 'sys_temp_dir=' + temp, '-S', '127.0.0.1:0', '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'], options);
            workers.push(worker);
            const baseURL = await new Promise((resolve, reject) => {
                worker.on('error', reject);
                worker.on('exit', () => reject(Error('Server stopped')));
                worker.stderr.on('data', chunk => {
                    const origin = String(chunk).match(/http:\/\/127\.0\.0\.1:\d+/);
                    if (origin) resolve(origin[0]);
                    if (/Fatal|Warning/.test(chunk)) console.error(String(chunk));
                });
            });
            const client = await request.newContext({baseURL, maxRedirects: 0});
            clients.push(client);
            const landing = await client.get('/?login=1');
            const csrf = (await landing.text()).match(/name="csrf_token" value="([^"]+)"/);
            const login = await client.post('/', {form: {username: 'theme_' + role, password, csrf_token: csrf[1]}, maxRedirects: 0});
            assert.match(login.headers().location || '', /components/, role);
        }
        if (process.argv.includes('--stock')) {
            await require('./stock_overview_browser_test')(clients, size, fixture);
            return;
        }
        let etag;
        let valuationStock = 10;
        async function read(index, page = 1, expected = null) {
            const [role, url] = routes[index];
            const start = performance.now();
            const response = await clients[index].get('/components/' + url + (index === 1 ? '&page=' + page : ''),
                {headers: index === 0 && etag ? {'If-None-Match': etag} : {}, maxRedirects: 0});
            const body = await response.text();
            const ms = Math.round((performance.now() - start)*10)/10;
            await response.dispose();
            assert.equal(response.status(), index === 0 && !expected ? 304 : 200, role + ' ' + body.slice(0, 150));
            if (index === 0) {
                if (!expected) assert.equal(body, '');
                else {
                    const {catalog} = JSON.parse(body);
                    assert.equal(catalog.length, size);
                    const item = catalog.find(row => row.product_id === 1);
                    assert.deepEqual([item.quantity_on_hand, item.unit_price], expected);
                    etag = response.headers().etag;
                    assert.ok(etag);
                }
            }
            if (index === 1) {
                const data = JSON.parse(body);
                assert.equal(data.count, size);
                if (expected !== null) assert.ok(data.rows.includes('<strong>' + expected + '</strong>'));
                assert.equal(data.page, page);
                assert.equal((data.rows.match(/<tr\b/g) || []).length, Math.min(size, 15));
            }
            if (index === 2) {
                assert.match(body, /<h1>Store Operations/);
                if (expected !== null) assert.equal(body.match(/id="gross-sales-card-value">([^<]+)/)?.[1], expected);
                assert.doesNotMatch(body, /dashboard-state-error/);
            }
            if (index === 3) {
                const cells = Array.from(body.matchAll(/<td>([^<]*)<\/td>/g), match => match[1]);
                const value = valuationStock === 10 ? '30.00' : '6.00';
                assert.equal(cells.length, 12);
                assert.equal(cells[1], 'Theme Test Item');
                assert.equal(cells[3], String(valuationStock));
                assert.deepEqual(cells.slice(7, 10), [value, '0.00', '0']);
                assert.equal(body.match(/Total Recorded Value<\/dt>\s*<dd>([^<]+)/)?.[1], value);
            }
            if (index === 4) {
                assert.match(body, /<h1>Platform Control Center/);
                assert.doesNotMatch(body, /state-block state-error/);
            }
            return ms;
        }
        async function duringWrites(action, observe) {
            const worker = spawn(php, args(action), {...options, stdio: ['pipe', 'pipe', 'inherit']});
            const finished = require('node:events').once(worker, 'exit');
            const output = require('node:readline').createInterface({input: worker.stdout});
            try {
                for await (const marker of output) {
                    await observe(marker);
                    worker.stdin.write('commit\n');
                }
            } finally {
                worker.stdin.end();
                assert.equal((await finished)[0], 0);
            }
        }
        if (process.argv.includes('--mixed')) {
            const samples = {checkout: [], refund: [], 'cash-in': []};
            await duringWrites('concurrent_mixed', async name => {
                const ms = await read(1, 1, name === 'refund' ? 9 : 10);
                samples[name].push(ms);
            });
            for (const [name, times] of Object.entries(samples)) {
                assert.equal(times.length, rounds);
                report(size, 'during-' + name, 2, 'inventory_manager', 'success', times);
            }
            return;
        }
        const five = [0,1,2,3,4];
        async function measure(phase, groups) {
            for (const group of groups) {
                const samples = group.map(() => []);
                const dashboard = group.includes(2) || group.includes(4);
                const repeat = group.map(() => []);
                for (let i = 0; i < rounds; i++) {
                    if (dashboard) fixture('concurrent_cold');
                    const page = size > 1 ? 1 + i%2 : 1;
                    const dispatch = async target => {
                        const results = await Promise.all(group.map(id => read(id, page)));
                        results.forEach((ms, j) => target[j].push(ms));
                    };
                    await dispatch(samples);
                    if (dashboard) await dispatch(repeat);
                }
                group.forEach((id, j) => {
                    const row = (label, times) => report(size, phase + label, group.length, routes[id][0], 'success', times);
                    row(dashboard ? '-cold' : '', samples[j]);
                    if (dashboard) row('-repeat', repeat[j]);
                });
            }
        }
        await read(0, 1, [10,25]);
        for (let i = 1; i < routes.length; i++) await read(i);
        const all = [[0], [1], [2], [3], [4], [0,1], five];
        await measure('initial', all);
        fixture('concurrent_sale');
        await read(2, 1, '₱225.00');
        valuationStock = 2;
        await read(0, 1, [2,25]);
        report(size, 'sale', 1, 'notification-pass', 'success', JSON.parse(fixture('concurrent_notifications')));
        await measure('sale', all);
        fixture('concurrent_price');
        await read(0, 1, [2,26]);
        await measure('price', all);
        fixture('concurrent_receiving');
        valuationStock = 10;
        await read(0, 1, [10,26]);
        await measure('receiving', all);
        if (size > 1) {
            const pos = '/components/cashier/pos.php';
            const csrf = (await (await clients[0].get(pos)).text()).match(/name="csrf_token" value="([^"]+)"/)[1];
            const times = {success: [], failure: []};
            for (let i = 0; i < rounds; i++) {
                const receiver = spawn(php, args('concurrent_overlap'), {...options, stdio: ['pipe','pipe','inherit']});
                const finished = require('node:events').once(receiver, 'exit');
                try {
                    const lines = require('node:readline').createInterface({input: receiver.stdout});
                    const output = lines[Symbol.asyncIterator]();
                    assert.equal((await output.next()).value, 'saving');
                    const start = performance.now();
                    const response = await clients[0].post(pos, {form: {action: 'review_quote', csrf_token: csrf,
                        cart: JSON.stringify([{product_id: 1, qty: 1}]), payment_method: 'cash', cash_received: '26'}});
                    const body = await response.json();
                    const ms = Math.round((performance.now()-start)*10)/10;
                    if (response.status() === 409 && body.success === false) times.failure.push(ms);
                    else {
                        assert.equal(response.status(), 200);
                        assert.equal(body.quote.total, 26);
                        times.success.push(ms);
                    }
                    await response.dispose();
                    receiver.stdin.end('commit\n');
                    assert.equal(Number((await output.next()).value), 11 + i);
                } finally {
                    receiver.stdin.end();
                    assert.equal((await finished)[0], 0);
                }
            }
            for (const [outcome, samples] of Object.entries(times)) report(size, 'during-receiving', 2, 'quote', outcome, samples);
        }
        fixture('concurrent_history');
        etag = null;
        await read(0, 1, [10,26]);
        await measure('history', [five]);
        fixture('concurrent_approved');
        await measure('approved', [five]);
    } finally {
        await Promise.all(clients.map(c => c.dispose()));
        for (const worker of workers) worker.kill();
        fixture('cleanup');
        fs.rmSync(temp, {recursive: true, force: true});
    }
}

(process.argv.includes('--mixed') ? run(1) : run(1).then(() => run(2000))).catch(error => { console.error(error.stack.slice(0, 800)); process.exitCode = 1; });
