'use strict';

const assert = require('node:assert/strict');
const {randomBytes} = require('node:crypto');
const {execFileSync, spawn} = require('node:child_process');
const {createServer} = require('node:net');
const os = require('node:os');
const path = require('node:path');
const {chromium, devices} = require('playwright');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('GCash slow refresh: skipped (RUN_DB_TESTS=1 required)');
    process.exit(0);
}

const php = process.env.PHP_BINARY || 'php';
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const fixture = action => execFileSync(php, ['src/backend/tests/support/theme_fixture.php', action, database], {encoding: 'utf8'});

(async () => {
    let server, browser;
    try {
        const {password} = JSON.parse(fixture('create'));
        execFileSync(php, [], {
            env: {...process.env, DB_NAME: database},
            input: `<?php
                require 'src/backend/bootstrap/app.php';
                $config = require 'src/backend/config/database.php';
                if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/D', $config['database'])) exit(1);
                $pdo = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password']);
                $pdo->exec("INSERT INTO fiscal_periods (period_name, start_date, end_date, status, created_by)
                    VALUES ('Fixture period', '2020-01-01', '2099-12-31', 'open', 1)");
            `
        });
        const listener = createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...process.env, RM_THEME_TEST_DATABASE: database}, stdio: 'ignore'});
        for (let attempt = 0; ; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            if (attempt === 99) throw new Error('Fixture web server unavailable');
            await new Promise(resolve => setTimeout(resolve, 50));
        }

        browser = await chromium.launch();
        const page = await browser.newPage({...devices['Galaxy Tab S4'], serviceWorkers: 'block'});
        page.setDefaultTimeout(5000);
        await page.route('https://**/*', route => route.abort());
        await page.goto(origin + '/?login=1');
        await page.locator('#landing-login-username').fill('theme_cashier');
        await page.locator('#landing-login-password').fill(password);
        await page.getByRole('button', {name: 'Log in', exact: true}).click();
        await page.waitForURL(url => !url.searchParams.has('login'));
        await page.goto(origin + '/components/cashier/gcash.php?type=cash-in');
        await page.locator('#gcash-open-session-btn').click();
        await page.locator('#gcash-open-number').fill('09171234567');
        await page.locator('#gcash-open-cash').fill('1000');
        await page.locator('#gcash-open-wallet').fill('5000');
        await page.locator('#gcash-open-submit').click();
        await page.locator('#gcash-session-status').filter({hasText: 'Active (You)'}).waitFor();
        const amount = page.locator('#gcash-amount');
        const confirmation = page.locator('#gcash-complete-dialog');
        const autoPrint = confirmation.getByRole('checkbox', {name: 'Auto-print receipt'});
        const toast = page.locator('.cashier-payment-toast');
        await page.evaluate(() => { window.printCalls = 0; window.print = () => window.printCalls++; });
        for (const [type, reference, refresh, matchesQuery] of [
            ['Cash-In', '0012345678910', 'history', query => query.has('page')],
            ['Cash-Out', '0012345678911', 'session status', query => query.get('action') === 'session_status'],
        ]) {
            await page.setViewportSize({width: type === 'Cash-In' ? 1440 : 390, height: 900});
            await page.locator('#gcash-type').selectOption(type);
            await amount.fill('100');
            await page.locator('#gcash-reference').fill(reference);
            await page.locator('#gcash-confirm-wallet').check();
            await page.locator('#gcash-confirm-cash').check();

            let releaseRefresh;
            const refreshGate = new Promise(resolve => { releaseRefresh = resolve; });
            const refreshUrl = url => url.pathname.endsWith('/gcash_api.php') && matchesQuery(url.searchParams);
            await page.route(refreshUrl, async route => {
                await refreshGate;
                await route.continue();
            });
            try {
                const refreshRequest = page.waitForRequest(request => refreshUrl(new URL(request.url())));
                const launch = page.locator('#gcash-complete-' + type.toLowerCase());
                await launch.click();
                assert.equal(await confirmation.evaluate(dialog => dialog.matches(':modal') && dialog.scrollWidth <= dialog.clientWidth + 1), true);
                assert.equal(await autoPrint.isChecked(), false);
                if (type === 'Cash-In') {
                    await autoPrint.check();
                    await confirmation.getByRole('button', {name: 'Cancel'}).click();
                    await launch.click();
                    assert.equal(await autoPrint.isChecked(), false, 'Cancel clears the print choice');
                } else {
                    await autoPrint.check();
                }
                await page.screenshot({path: path.join(os.tmpdir(), `retailmind-gcash-confirm-${type}.png`)});
                await confirmation.getByRole('button', {name: 'Complete exchange'}).click();
                await toast.getByText(type + ' completed', {exact: true}).waitFor();
                assert.equal(await page.evaluate(() => window.printCalls), Number(type === 'Cash-Out'));
                if (type === 'Cash-Out') {
                    await toast.getByText('Receipt sent for printing', {exact: true}).waitFor();
                    assert.match(await page.locator('.receipt-print-root').textContent(), new RegExp(reference));
                    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
                }
                await refreshRequest;
                assert.equal(await page.locator('#receiptModal').isVisible(), false, 'Completion leaves the receipt in History');
                assert.equal(await amount.isEnabled(), true, type + ' form stays usable while ' + refresh + ' is still loading');
                await amount.fill('50');
            } finally {
                releaseRefresh();
                await page.unroute(refreshUrl);
            }
            await page.locator('#gcash-history-body tr').filter({hasText: reference}).waitFor({state: 'attached'});
            console.log('GCash ' + type + ' with slow ' + refresh + ': passed');
        }
        await page.locator('#tab-history').click();
        await page.locator('#gcash-history-body tr', {hasText: '0012345678911'}).getByRole('button', {name: 'Receipt', exact: true}).click();
        const receipt = page.locator('#receiptModal');
        await receipt.locator('.gcash-service-receipt').waitFor();
        assert.equal(await page.evaluate(() => window.printCalls), 1, 'History opens without printing');
        await receipt.getByRole('button', {name: 'Print Receipt', exact: true}).click();
        await page.waitForFunction(() => window.printCalls === 2);
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
        await receipt.getByRole('button', {name: 'Close GCash Service Receipt'}).click();
        await page.locator('#tab-new-transaction').click();
        await page.locator('#gcash-type').selectOption('Cash-In');
        await amount.fill('100');
        await page.locator('#gcash-confirm-cash').check();
        await page.locator('#gcash-needs-checking-btn').click();
        await page.locator('#gcash-nc-notes').fill('Waiting for wallet confirmation');
        const holdResponse = page.waitForResponse(response => response.url().endsWith('/gcash_api.php') && response.request().method() === 'POST');
        await page.locator('#gcash-nc-submit').click();
        const held = await (await holdResponse).json();
        assert.ok(held.success, held.message);
        await page.locator('#gcash-follow-up p', {hasText: `#${held.id} ·`}).getByRole('button').click();
        const resolve = page.locator('#gcash-resolve-dialog');
        const resolvePrint = resolve.getByRole('checkbox', {name: 'Auto-print receipt'});
        assert.equal(await resolvePrint.isChecked(), false);
        await resolvePrint.check();
        await page.locator('#gcash-resolve-action').selectOption('return');
        assert.equal(await resolvePrint.isVisible(), false);
        await page.locator('#gcash-resolve-action').selectOption('complete');
        assert.equal(await resolvePrint.isChecked(), false);
        await page.locator('#gcash-resolve-reference').fill('0012345678912');
        await resolvePrint.check();
        const isReceipt = url => url.pathname.endsWith('/gcash_receipt.php');
        await page.route(isReceipt, route => route.fulfill({status: 503, body: ''}));
        const printFetch = page.waitForResponse(response => isReceipt(new URL(response.url())));
        await page.locator('#gcash-resolve-submit').click();
        assert.equal((await printFetch).status(), 503);
        await toast.getByText('Cash-In completed', {exact: true}).waitFor();
        await toast.getByText(/Printing could not start/).waitFor();
        assert.equal(await page.evaluate(() => window.printCalls), 2);
        await page.unroute(isReceipt);
        await page.locator('#tab-history').click();
        await page.locator('#gcash-history-body tr', {hasText: '0012345678912'}).getByRole('button', {name: 'Receipt', exact: true}).click();
        await receipt.locator('.gcash-service-receipt').waitFor();
        console.log('GCash held completion, print failure and receipt recovery: passed');
    } finally {
        if (browser) await browser.close();
        if (server) {
            const closed = new Promise(resolve => server.once('close', resolve));
            if (server.kill()) await closed;
        }
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
