const assert = require('node:assert/strict');
const {execFileSync, spawn} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const net = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {chromium} = require('playwright');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Cashier Shift Report default range: skipped (RUN_DB_TESTS=1 and disposable MySQL required)');
    process.exit(0);
}

const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const storage = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-shift-report-'));
const env = {...process.env, BACKUP_STORAGE_PATH: storage};
const php = env.PHP_BINARY || 'php';
const fixture = action => execFileSync(php, ['src/backend/tests/support/theme_fixture.php', action, database], {env, encoding: 'utf8'});

(async () => {
    let server, browser;
    try {
        const {password} = JSON.parse(fixture('create'));
        fixture('shift_report_previous_month');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: 'ignore'});
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            if (attempt === 99) throw new Error('Test server did not start');
            await new Promise(resolve => setTimeout(resolve, 50));
        }

        browser = await chromium.launch();
        const page = await browser.newPage();
        await page.route('https://**/*', route => route.fulfill({status: 200, body: ''}));
        await page.goto(origin + '/?login=1');
        await page.locator('#landing-login-username').fill('theme_admin');
        await page.locator('#landing-login-password').fill(password);
        await Promise.all([
            page.waitForURL('**/administrator/dashboard.php'),
            page.getByRole('button', {name: 'Log in', exact: true}).click(),
        ]);

        const reportUrl = origin + '/components/administrator/shift_report.php';
        const today = new Intl.DateTimeFormat('sv-SE', {timeZone: env.APP_TIMEZONE || 'Asia/Manila'}).format(new Date());
        const [year, month, day] = today.split('-').map(Number);
        const previousMonthEnd = new Date(Date.UTC(year, month - 1, 0));
        previousMonthEnd.setUTCDate(Math.min(day, previousMonthEnd.getUTCDate()));
        const monthAgo = previousMonthEnd.toISOString().slice(0, 10);

        await page.goto(reportUrl);
        assert.equal(await page.getByLabel('From date').inputValue(), monthAgo, 'Default report starts one calendar month ago');
        assert.equal(await page.getByLabel('To date').inputValue(), today, 'Default report ends today');
        const previousMonthShift = page.getByRole('button', {name: 'Breakdown for Shift #2', exact: true});
        assert.equal(await previousMonthShift.count(), 1, 'Default report includes a shift from the previous month');
        await page.goto(`${reportUrl}?from=${today}&to=${today}`);
        assert.equal(await page.getByLabel('From date').inputValue(), today, 'An explicit date range overrides the default');
        assert.equal(await previousMonthShift.count(), 0);

        const review = page.getByRole('heading', {name: 'Shift #2 Review', exact: true});
        const shiftScope = `shift_id=2&from=${today}&to=${today}`;
        await page.goto(`${reportUrl}?${shiftScope}`);
        assert.equal(await review.count(), 1, 'A Shift ID overrides the date range');
        assert.equal(await previousMonthShift.count(), 1);
        assert.deepEqual(await page.locator('.shift-cash-grid dd').allTextContents(), ['—', '—', '—']);

        await page.goto(`${reportUrl}?${shiftScope}&register_id=legacy`);
        assert.equal(await review.count(), 1, 'Review still opens the exact shift when the register filter excludes it');
        assert.equal(await previousMonthShift.count(), 0, 'The filtered list excludes the shift');
        assert.deepEqual(await page.locator('.shift-cash-grid dd').allTextContents(), ['—', '—', '—']);

        await page.addInitScript(() => { window.print = () => {}; });
        await Promise.all([
            page.waitForURL('**/report/report_generation.php?**'),
            page.getByRole('button', {name: 'Print / Save as PDF', exact: true}).click(),
        ]);
        const filteredPrint = new URL(page.url());
        assert.equal(filteredPrint.searchParams.get('register_id'), 'legacy');
        assert.equal(await page.getByRole('heading', {name: 'No shift records found'}).count(), 1);

        filteredPrint.searchParams.delete('register_id');
        await page.goto(filteredPrint.href);
        const printedCash = await page.locator('.report-results tbody tr').first().getByRole('cell').allTextContents();
        assert.deepEqual(printedCash.slice(-3), ['—', '—', '—'], 'The printable shift shows missing amounts as dashes');

        await page.goto(`${reportUrl}?shift_id=2x`);
        assert.equal(await review.count(), 0, 'An invalid Shift ID cannot open a different record');
        await page.getByText('Choose a valid filter.', {exact: true}).filter({visible: true}).first().waitFor();
        console.log('Cashier Shift Report default range, exact review, and print scope: passed');
    } finally {
        if (browser) await browser.close();
        if (server && server.exitCode === null && server.signalCode === null) {
            await new Promise(resolve => {
                server.once('exit', resolve);
                server.kill();
            });
        }
        fixture('cleanup');
        fs.rmSync(storage, {recursive: true, force: true});
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
