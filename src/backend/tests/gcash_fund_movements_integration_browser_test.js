'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const {randomBytes} = require('node:crypto');
const {spawn, spawnSync} = require('node:child_process');
const {chromium} = require('playwright');
if (process.env.RUN_DB_TESTS !== '1') { console.log('GCash browser: skipped (RUN_DB_TESTS=1 required)'); process.exit(0); }
const php = process.env.PHP_BINARY || 'php';
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const output = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-gcash-'));
const overviewFailure = path.join(output, 'overview-failure.txt');
fs.writeFileSync(overviewFailure, '');
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(output, 'recovery'), RM_GCASH_OVERVIEW_FAILURE_FILE: overviewFailure};
const run = (file, args) => {
    const result = spawnSync(php, [file, ...args], {encoding: 'utf8', env});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
};
const fixture = action => run('src/backend/tests/support/gcash_admin_layout_fixture.php', [action, database]);
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
        run('src/backend/tests/gcash_cashier_recording_upgrade_integration.php', [database]);

        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'], {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: ['ignore', 'ignore', 'pipe']});
        let logs = '';
        server.stderr.on('data', chunk => { logs += chunk; });
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch (_) {}
            await new Promise(resolve => setTimeout(resolve, 50));
            if (attempt === 99) throw new Error(logs);
        }
        browser = await chromium.launch({headless: true});
        const context = await browser.newContext({viewport: {width: 1440, height: 900}});
        await context.route('https://**/*', route => route.fulfill({status: 200, body: '', contentType: route.request().resourceType() === 'stylesheet' ? 'text/css' : 'text/javascript'}));
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.setDefaultTimeout(10000);
        const login = async (target, role) => {
            await target.goto(origin + '/?login=1');
            await target.locator('#landing-login-username').fill('theme_' + role);
            await target.locator('#landing-login-password').fill(data.password);
            await Promise.all([target.waitForURL(url => !url.search.includes('login=1')), target.getByRole('button', {name: 'Log in', exact: true}).click()]).catch(async error => { throw new Error(error.message + '\n' + await target.locator('body').innerText() + '\n' + logs.slice(-3000)); });
        };
        await login(page, 'admin');
        const overviewUrl = origin + '/components/administrator/gcash_overview.php';
        const reads = {
            custody: '#gcash-session-status',
            closing: '[data-fragment="reconciliation-badge"]',
            unresolved: '#admin-nc-count',
            activity: '#admin-metric-total-tx',
        };
        const readOverview = async () => Object.fromEntries(await Promise.all(Object.entries(reads).map(async ([name, selector]) =>
            [name, (await page.locator(selector).textContent()).trim()])));
        await page.goto(overviewUrl);
        const normalOverview = await readOverview();
        for (const [section, selector] of Object.entries(reads)) {
            assert.notEqual(normalOverview[section], 'Unavailable');
            const failedOverview = {...normalOverview, [section]: 'Unavailable'};
            fs.writeFileSync(overviewFailure, section);
            await page.goto(overviewUrl);
            assert.deepEqual(await readOverview(), failedOverview, section + ' failure is isolated on first load');

            fs.writeFileSync(overviewFailure, '');
            await page.goto(overviewUrl + '?tab=transactions');
            fs.writeFileSync(overviewFailure, section);
            await page.locator('#btn-apply-filters').click();
            await page.waitForFunction(target => document.querySelector(target).textContent.trim() === 'Unavailable', selector);
            assert.deepEqual(await readOverview(), failedOverview, section + ' failure is isolated on refresh');
            fs.writeFileSync(overviewFailure, '');
        }
        await page.goto(origin + '/components/administrator/gcash_overview.php?tab=money');
        assert.equal(await page.getByRole('tab', {name: 'Fund movements', exact: true}).getAttribute('aria-selected'), 'true');
        assert.equal(await page.locator('#gcash-money-table tbody tr:not(.table-ghost-row)').count(), 2, 'Administrator sees fund movements by every recorder');
        const applyMovements = page.locator('#tab-money').getByRole('button', {name: 'Apply filters', exact: true});
        const changes = row => row.locator('[data-label="Cash change"], [data-label="Wallet change"]').allInnerTexts();
        const movements = page.locator('#gcash-money-table tbody tr');
        assert.deepEqual(await changes(movements.filter({hasText: 'WALLET-REF-250'})), ['—', '+₱250.00']);
        assert.deepEqual(await changes(movements.filter({hasText: 'Store safe'})), ['+₱100.00', '—']);
        await page.locator('#gcash-money-cashier').selectOption('4');
        const sessionOptions = page.locator('#gcash-money-session option:not([value=""])');
        assert.ok(await sessionOptions.count() >= 2, 'Session dropdown includes earlier and current sessions');
        const earlierSession = await sessionOptions.last().getAttribute('value');
        await page.locator('#gcash-money-session').selectOption(earlierSession);
        await Promise.all([page.waitForURL(url => url.searchParams.get('session_id') === earlierSession), applyMovements.click()]);
        assert.equal(await page.locator('#gcash-money-table').count(), 0, 'Earlier session has no funding movements');
        assert.equal(await page.locator('#tab-money').getByText('No fund movements found', {exact: true}).count(), 1);
        await page.locator('#gcash-money-session').selectOption('');
        await Promise.all([page.waitForURL(url => url.searchParams.get('session_id') === ''), applyMovements.click()]);
        assert.equal(await page.locator('#gcash-money-table tbody tr:not(.table-ghost-row)').count(), 2, 'Cashier filter includes another recorder in their session');
        await page.getByLabel('Records', {exact: true}).selectOption('all');
        await Promise.all([page.waitForURL(url => url.searchParams.get('movement_scope') === 'all'), applyMovements.click()]);
        assert.ok(await page.locator('#gcash-money-table tbody tr:not(.table-ghost-row)').count() > 2, 'Complete money history remains accessible');
        await page.getByLabel('Records', {exact: true}).selectOption('funds');
        await Promise.all([page.waitForURL(url => url.searchParams.get('movement_scope') === 'funds'), applyMovements.click()]);
        await page.getByRole('tab', {name: 'Overview', exact: true}).click();
        await page.getByRole('tab', {name: /^Transactions/}).click();
        assert.equal(await page.locator('#gcash-admin-history-table thead th').count(), 8, 'Transaction table keeps eight concise columns');
        const filterBounds = await page.evaluate(() => ['gcash-search', 'gcash-reporting-period', 'filter-cashier-id'].map(id => {
            const rect = document.getElementById(id).getBoundingClientRect();
            return {top: rect.top, width: rect.width};
        }));
        assert.ok(filterBounds.every(rect => Math.abs(rect.top - filterBounds[0].top) <= 1 && rect.width > 100), 'Search, period and Cashier share one desktop filter row');
        await page.getByRole('button', {name: 'View details', exact: true}).first().click();
        const fields = await page.locator('#tx-detail-fields dt').allTextContents();
        assert.ok(fields.includes('Net change in Service Cash'), 'View details retains cash movements');
        assert.ok(fields.includes('Net change in GCash Wallet'), 'View details retains wallet movements');
        await page.locator('#txDetailModal [data-close-dialog]').click();
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({width, height: 900});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Transaction filters fit ' + width);
            if (width === 390) assert.equal(await page.locator('#gcash-search').evaluate(element => Math.abs(element.getBoundingClientRect().width - element.parentElement.getBoundingClientRect().width) < 1), true, 'Mobile search fills its filter column');
            await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            assert.equal(await page.locator('#gcash-reporting-period').inputValue(), 'today');
            assert.equal(await page.locator('#filter-cashier-id').inputValue(), '');
            await page.screenshot({path: path.join(output, 'admin-transactions-' + width + '.png'), fullPage: true});
        }
        await page.setViewportSize({width: 1440, height: 900});
        await page.getByRole('tab', {name: 'Overview', exact: true}).click();
        const cashierContext = await browser.newContext();
        const cashierPage = await cashierContext.newPage();
        await login(cashierPage, 'cashier');
        await cashierPage.goto(origin + '/components/cashier/gcash.php');
        await cashierPage.getByRole('tab', {name: 'Service Fund Movements', exact: true}).click();
        await cashierPage.locator('#gcash-funds-body tr').waitFor();
        assert.equal(await cashierPage.locator('#gcash-funds-body tr').count(), 1, 'Cashier sees only own recorded fund movements');
        const ownResponse = await cashierContext.request.get(origin + '/components/cashier/gcash_api.php?action=fund_movements&recorded_by=1');
        const ownData = await ownResponse.json();
        assert.equal(ownData.movements.length, 1, 'Client cannot request another recorder through the cashier endpoint');
        assert.equal(ownData.movements[0].amount, 100);
        for (const width of [1440, 768, 390]) {
            await cashierPage.setViewportSize({width, height: 900});
            assert.equal(await cashierPage.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Cashier fund history fits ' + width);
            await cashierPage.waitForFunction(() => {
                const tab = document.getElementById('tab-funds');
                const bounds = tab.getBoundingClientRect(), nav = tab.parentElement.getBoundingClientRect();
                return bounds.left >= nav.left - 1 && bounds.right <= nav.right + 1 && tab.scrollWidth <= tab.clientWidth;
            });
            await cashierPage.screenshot({path: path.join(output, 'cashier-funds-' + width + '.png'), fullPage: true});
        }
        await cashierPage.locator('#gcash-funding-btn').click();
        assert.equal(await cashierPage.locator('#gcash-funding-dialog input[type="password"]').count(), 0,
            'Service funds recording does not ask for Administrator credentials');
        await cashierPage.locator('#gcash-funding-type').selectOption('product_drawer_transfer');
        const amount = cashierPage.locator('#gcash-funding-amount');
        const check = cashierPage.getByRole('button', {name: 'Check drawer', exact: true});
        const checkStatus = cashierPage.locator('#gcash-funding-check-status');
        const confirmation = cashierPage.locator('#gcash-funding-confirmation');
        await amount.fill('200');
        assert.equal(await confirmation.isVisible(), false, 'Confirmation is hidden until the drawer passes its check');
        await check.click();
        await checkStatus.filter({hasText: 'Insufficient expected drawer cash'}).waitFor();
        assert.equal(await checkStatus.getAttribute('data-state'), 'failed');
        assert.equal(await cashierPage.locator('#gcash-funding-submit').isDisabled(), true, 'A failed drawer check blocks submission');
        await amount.fill('25');
        await check.click();
        await checkStatus.filter({hasText: 'Drawer check passed'}).waitFor();
        assert.equal(await checkStatus.getAttribute('data-state'), 'passed');
        assert.equal(await confirmation.isVisible(), true);
        await cashierPage.locator('#gcash-funding-receipt').check();
        for (const width of [390, 1440]) {
            await cashierPage.setViewportSize({width, height: 900});
            const dialog = cashierPage.locator('#gcash-funding-dialog');
            assert.equal(await dialog.evaluate(element => element.scrollWidth <= element.clientWidth), true, 'Drawer check fits ' + width);
            await dialog.screenshot({path: path.join(output, 'drawer-check-' + width + '.png')});
        }
        await amount.fill('26');
        assert.equal(await checkStatus.getAttribute('data-state'), 'pending', 'Editing the amount clears the passed status');
        assert.equal(await confirmation.isVisible(), false, 'Editing the amount invalidates the previous drawer check');
        assert.equal(await cashierPage.locator('#gcash-funding-receipt').isChecked(), false);
        await check.click();
        await checkStatus.filter({hasText: 'Drawer check passed'}).waitFor();
        await cashierPage.locator('#gcash-funding-receipt').check();
        await cashierPage.locator('#gcash-funding-submit').click();
        await cashierPage.locator('#gcash-funding-dialog').waitFor({state: 'hidden'});
        const posted = await cashierContext.request.post(origin + '/components/cashier/gcash_api.php', {
            headers: {'X-CSRF-Token': await cashierPage.locator('#gcash-workspace').getAttribute('data-csrf')},
            data: {action: 'funding_movement', movement_type: 'replenishment', fund_type: 'cash', direction: 'in', amount: 25,
                source_destination: 'Store counter', reason: '', receipt_confirmed: true}
        });
        assert.equal(posted.status(), 200, 'Responsible Cashier can record routine funding without Administrator credentials');
        const savedMovement = await posted.json();
        assert.equal(savedMovement.success, true);
        const directHistory = await (await cashierContext.request.get(origin + '/components/cashier/gcash_api.php?action=fund_movements')).json();
        assert.equal(directHistory.movements.filter(movement => movement.amount === 26 && movement.movement_type === 'product_drawer_transfer').length, 1,
            'A checked and confirmed drawer transfer records exactly once');
        assert.equal(directHistory.movements.find(movement => movement.id === savedMovement.movement_id).authorizer_name, null,
            'Direct recording does not invent an Administrator approval');
        await cashierPage.getByRole('tab', {name: 'History', exact: true}).click();
        await cashierPage.getByRole('tab', {name: 'Service Fund Movements', exact: true}).click();
        await cashierPage.waitForFunction(() => document.querySelectorAll('#gcash-funds-body tr').length === 3);
        await cashierContext.close();
        await page.getByRole('tab', {name: 'Fund movements', exact: true}).click();
        await page.waitForFunction(() => document.querySelectorAll('#gcash-money-table tbody tr:not(.table-ghost-row)').length === 4);
        await page.goto(origin + '/components/administrator/gcash_overview.php?tab=overview&session_id=999');
        await page.getByRole('tab', {name: 'Fund movements', exact: true}).click();
        await page.waitForURL(url => url.searchParams.get('tab') === 'money' && !url.searchParams.has('session_id'));
        assert.equal(await page.locator('#gcash-money-table tbody tr:not(.table-ghost-row)').count(), 4, 'Opening fund movements clears stale session restrictions');
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({width, height: 900});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Admin fund history fits ' + width);
            await page.waitForFunction(() => {
                const tab = document.getElementById('gcash-tab-money');
                const bounds = tab.getBoundingClientRect(), nav = tab.parentElement.getBoundingClientRect();
                return bounds.left >= nav.left - 1 && bounds.right <= nav.right + 1;
            });
            await page.screenshot({path: path.join(output, 'admin-funds-' + width + '.png'), fullPage: true});
        }
        assert.deepEqual(errors, []);
        console.log('GCash fund movements integration: passed (all recorders, own records, endpoint authorization, full history, Cashier/session filters, compact transactions, stale filters, responsive layout)');
        console.log('Screenshots: ' + output);
    } finally {
        if (browser) await browser.close();
        if (server && server.exitCode === null) { const exited = new Promise(resolve => server.once('exit', resolve)); server.kill(); await exited; }
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
