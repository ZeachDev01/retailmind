const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {chromium, expect} = require('@playwright/test');

if (process.env.RUN_DB_TESTS !== '1') throw new Error('RUN_DB_TESTS=1 and disposable MySQL required');
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-fiscal-closing-'));
const output = path.resolve('output/playwright/fiscal-closing');
fs.mkdirSync(output, {recursive: true});
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(directory, 'recovery')};
function fixture(action, helper = 'fiscal_closing_fixture.php') {
    const result = spawnSync('php', ['src/backend/tests/support/' + helper, action, database], {env, encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create', 'theme_fixture.php'));
        fixture('setup');
        server = spawn('php', ['-S', '127.0.0.1:0', '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...env, RM_THEME_TEST_DATABASE: database}});
        const origin = await new Promise((resolve, reject) => {
            server.on('error', reject);
            server.on('exit', code => reject(new Error('PHP server exited: ' + code)));
            server.stderr.on('data', chunk => {
                const match = chunk.toString().match(/http:\/\/127\.0\.0\.1:(\d+)/);
                if (match) resolve('http://127.0.0.1:' + match[1]);
            });
        });
        browser = await chromium.launch({headless: true});
        const context = await browser.newContext({baseURL: origin});
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.setDefaultTimeout(15000);
        const statusURL = '/components/auth/fiscal_closing_status.php';
        const alert = page.locator('.swal2-popup');
        const login = async role => {
            await page.goto('/components/auth/logout.php');
            await page.goto('/?login=1');
            await page.waitForFunction(() => document.activeElement.id === 'landing-login-username');
            await page.locator('#landing-login-username').fill('theme_' + role);
            await page.locator('#landing-login-password').fill(data.password);
            await Promise.all([page.waitForURL(url => url.pathname.includes('/components/')), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        };
        assert.equal((await context.request.get(statusURL, {maxRedirects: 0})).status(), 401);
        await login('cashier');
        await expect(alert).toContainText('Fiscal period ends tomorrow');
        await expect(alert.locator('.swal2-title small')).toHaveText(/^Closing reminder fixture · \w+ \d+, \d{4}$/);
        await expect(alert).toContainText('New transactions need an open Fiscal Period.');
        await expect(alert).toContainText('GCash session');
        const own = await (await context.request.get(statusURL)).json();
        assert.equal(own.reminders.length, 1);
        for (const bell of await page.locator('.global-notification-button').all()) await expect(bell).toHaveAttribute('aria-label', 'Notifications: 2 unread');
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [390, 1280]) {
                await page.setViewportSize({width, height: 900});
                const geometry = await alert.evaluate(element => ({width: element.getBoundingClientRect().width, viewport: innerWidth}));
                assert.ok(geometry.width <= geometry.viewport, 'Closing alert fits viewport');
                await page.screenshot({path: path.join(output, 'reminder-' + theme + '-' + width + '.png'), fullPage: true});
            }
        }
        await page.getByRole('button', {name: 'Later', exact: true}).click();
        await page.reload();
        await expect(alert).toBeHidden();
        const cutoffRoute = '**' + statusURL;
        await page.route(cutoffRoute, route => route.fulfill({json: {
            ...own,
            reminders: [own.reminders[0], {shift_cutoff: true, title: 'Fiscal period ends within an hour', explanation: 'Close your shift.'}],
        }}));
        await page.reload();
        await expect(alert).toContainText('Fiscal period ends within an hour');
        await page.getByRole('button', {name: 'Later', exact: true}).click();
        await Promise.all([page.waitForResponse(response => response.url().endsWith(statusURL)), page.reload()]);
        await expect(alert).toBeHidden();
        await page.unroute(cutoffRoute);
        await page.goto('/components/cashier/gcash.php');
        await expect(alert).toBeHidden();
        const key = 'retailmind.fiscal-closing.4.cashier';
        fixture('lock');
        await Promise.all([page.waitForResponse(response => response.url().endsWith(statusURL)), page.reload()]);
        await page.evaluate(key => localStorage.setItem(key, '2000-01-01'), key);
        await expect(alert).toBeHidden();
        fixture('unlock');
        await Promise.all([
            page.waitForResponse(response => response.url().endsWith(statusURL)),
            page.evaluate(() => { const dialog = document.createElement('dialog'); dialog.id = 'test-dialog'; document.body.append(dialog); dialog.showModal(); document.dispatchEvent(new Event('visibilitychange')); }),
        ]);
        await expect(alert).toBeHidden();
        await page.evaluate(() => document.getElementById('test-dialog').remove());
        await expect(async () => {
            await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
            await expect(alert).toContainText('Fiscal period ends tomorrow', {timeout: 1000});
        }).toPass({timeout: 10000});
        await page.getByRole('button', {name: 'Review closing tasks'}).click();
        await page.waitForURL('**/notification/notifications.php?category=fiscal_period');
        await expect(page.locator('.main-content')).toContainText('Reconcile and close your GCash session');
        fixture('due_today');
        await page.reload();
        const work = page.getByRole('region', {name: 'Action needed'});
        await expect(work.locator('.notification-required-count')).toHaveText('2');
        const bell = page.locator('.global-topbar .global-notification-button');
        const liveStatus = statusURL + '?include_work=1';
        const checkLive = () => Promise.all([
            page.waitForResponse(response => response.url().endsWith(liveStatus)),
            page.evaluate(() => document.dispatchEvent(new Event('visibilitychange'))),
        ]);
        const shiftTask = work.getByRole('article').filter({has: page.getByRole('link', {name: 'Close Cashier Shift'})});
        await expect(shiftTask).toContainText('Fiscal period ends today');
        const shiftNotice = page.locator('.notification-item').filter({hasText: 'Count your drawer and close your Cashier Shift.'});
        await shiftNotice.getByRole('button', {name: 'Mark as read', exact: true}).click();
        await expect(bell).toHaveAttribute('aria-label', 'Notifications: 1 unread');
        await expect(work.getByRole('link', {name: 'Close Cashier Shift'})).toBeVisible();
        await expect(work.locator('.notification-required-count')).toHaveText('2');
        const read = page.getByRole('button', {name: 'Mark category as read', exact: true});
        await read.click();
        await expect(read).toBeHidden();
        await expect(work.getByRole('link', {name: 'Reconcile GCash', exact: true})).toBeVisible();
        await expect(work.locator('.notification-required-count')).toHaveText('2');
        await expect(page.locator('.global-topbar .global-notification-button strong')).toHaveCount(0);
        const [readStatus] = await checkLive();
        assert.equal((await readStatus.json()).unread, 0, 'Polling an unchanged reminder keeps it read');
        await page.reload();
        await expect(bell).toHaveAttribute('aria-label', 'Notifications');
        await expect(bell.locator('strong')).toHaveCount(0);
        await expect(work.getByRole('link', {name: 'Close Cashier Shift'})).toBeVisible();
        await page.screenshot({path: path.join(output, 'fiscal-reminder-acknowledged.png')});
        fixture('expired');
        await page.goto('/components/cashier/gcash.php');
        const blockedGCash = await context.request.post('/components/cashier/gcash_api.php', {
            headers: {'X-CSRF-Token': await page.locator('#gcash-workspace').getAttribute('data-csrf')},
            data: {action: 'save', reference: '1234567890123', amount: '100', type: 'Cash-In'}
        });
        assert.equal(blockedGCash.status(), 409);
        assert.match((await blockedGCash.json()).message, /the Fiscal Period is scheduled.*Ask your Administrator/);
        await page.locator('#gcash-close-session-btn').click();
        await page.locator('#gcash-close-cash').fill('100');
        await page.locator('#gcash-close-wallet').fill('100');
        await page.locator('#gcash-close-submit').click();
        await expect(page.locator('#gcash-open-session-btn')).toBeVisible();
        const remaining = await (await context.request.get(statusURL)).json();
        assert.equal(remaining.reminders.length, 1, 'Actual GCash closure clears only the GCash reminder');
        await login('inventory_manager');
        await expect(alert).toContainText('Fiscal period has ended');
        await expect(alert).toContainText('Inventory Count');
        await page.getByRole('button', {name: 'Review closing tasks'}).click();
        await page.waitForURL('**/notification/notifications.php?category=fiscal_period');
        await work.getByRole('link', {name: 'Review Inventory Counts', exact: true}).click();
        await page.waitForURL('**/inventory_management/inventory_counts.php');
        const csrf = await page.locator('input[name=csrf_token]').first().inputValue();
        const scanner = await context.newPage({viewport: {width: 390, height: 850}});
        const scannerApi = '/components/barcodeScanner/apiScanner/barcode.php';
        await scanner.route('**' + scannerApi, route => route.continue({
            headers: {...route.request().headers(), 'x-csrf-token': csrf}
        }));
        await scanner.goto('/components/barcodeScanner/index.html?api=' + encodeURIComponent(scannerApi));
        await scanner.locator('#settingsBtn2').click();
        await scanner.locator('#scanAction').selectOption('update_stock');
        await scanner.locator('#saveSettings').click();
        const [blockedStock] = await Promise.all([
            scanner.waitForResponse(response => response.url().endsWith(scannerApi)),
            scanner.evaluate(() => sendBarcodeToServer('THEME-BARCODE'))
        ]);
        assert.equal(blockedStock.status(), 409);
        await expect(scanner.locator('#resultTitle')).toHaveText('Stock update blocked');
        await expect(scanner.locator('#resultSub')).toContainText(/the Fiscal Period is scheduled.*Ask your Administrator/);
        await scanner.locator('#resultCard').screenshot({path: path.join(output, 'scanner-fiscal-blocker.png')});
        await scanner.evaluate(() => sendBarcodeToServer('MISSING-BARCODE-FIXTURE'));
        await expect(scanner.locator('#resultTitle')).toHaveText('Product not found');
        await scanner.close();
        assert.equal((await context.request.post(statusURL)).status(), 405);
        await page.goto('/components/notification/notifications.php?category=fiscal_period');
        const reviewCount = work.getByRole('link', {name: 'Review Inventory Counts', exact: true});
        const sectionCount = work.locator('.notification-required-count');
        await expect(reviewCount).toBeVisible();
        await expect(sectionCount).toHaveText('2');
        await reviewCount.focus();
        await checkLive();
        const interrupted = '**' + statusURL + '?include_work=1';
        await page.route(interrupted, route => route.fulfill({status: 503}));
        fixture('resolved');
        await checkLive();
        await expect(reviewCount).toBeFocused();
        await expect(sectionCount).toHaveText('2');
        await page.unroute(interrupted);
        await checkLive();
        await expect(reviewCount).toHaveCount(0);
        await expect(work).toContainText('Ask the Administrator to open a Fiscal Period that covers today.');
        await expect(work.getByRole('heading', {name: 'Action needed', exact: true})).toBeFocused();
        await expect(sectionCount).toHaveText('2');
        await expect(bell).toHaveAttribute('aria-label', 'Notifications: 1 unread');
        const status = await (await context.request.get(statusURL)).json();
        assert.equal(status.reminders.length, 0, 'An affected-staff advisory does not open a closing modal');
        assert.equal(status.pending, 2, 'One affected-period advisory and the unrelated open Stock Issue remain pending');
        await page.reload();
        await expect(alert).toBeHidden();
        await page.goto('/components/notification/notifications.php?category=fiscal_period&view=resolved');
        await expect(work).toContainText('Ask the Administrator to open a Fiscal Period that covers today.');
        await expect(work.getByRole('link', {name: 'Review Inventory Counts', exact: true})).toHaveCount(0);
        await expect(page.getByRole('region', {name: 'Resolved notifications: Fiscal periods'})).toContainText('Closing reminder fixture');
        await login('admin');
        fixture('aggregate');
        await page.goto('/components/notification/notifications.php');
        await expect(work.locator('.notification-required-item').filter({hasText: 'Closing reminder fixture'})).toHaveCount(1);
        await expect(work.getByText('Fiscal Period action is overdue', {exact: true})).toHaveCount(0);
        const reviewPeriod = work.getByRole('link', {name: 'Review fiscal period', exact: true});
        await expect(reviewPeriod).toHaveAttribute('href', /#period-heading-1$/);
        const periodRoute = '**/components/system_administrator/fiscal_periods.php';
        const unavailable = route => route.fulfill({status: 503});
        await page.route(periodRoute, unavailable);
        await page.evaluate(href => window.RetailMindNavigation.navigate(href), await reviewPeriod.getAttribute('href'));
        const retry = page.getByRole('alert').getByRole('link', {name: 'Try again'});
        await expect(retry).toBeVisible();
        await page.unroute(periodRoute, unavailable);
        await retry.click();
        await expect(page.locator('#period-heading-1')).toBeFocused();
        assert.equal(new URL(page.url()).hash, '#period-heading-1');
        fixture('rollover_blocked');
        await page.goto('/components/system_administrator/fiscal_periods.php');
        await expect(page.locator('#rm-toast-stack').getByText(/Automatic rollover is blocked by open Cashier Shifts/)).toBeVisible();
        const blockedResolution = await context.request.post('/components/administrator/gcash_overview_api.php', {
            headers: {'X-CSRF-Token': await page.locator('input[name=csrf_token]').first().inputValue()},
            data: {action: 'resolve_exchange', transaction_id: 1, confirmed_wallet: true, confirmed_cash: true}
        });
        assert.equal(blockedResolution.status(), 409);
        assert.match((await blockedResolution.json()).error, /GCash exchange resolution.*Fiscal Period is scheduled/);
        fixture('rollover_without_successor');
        await page.goto('/components/system_administrator/fiscal_periods.php');
        await expect(page.locator('#rm-toast-stack').getByText(/closed without a replacement\. Create the missing Fiscal Period/)).toBeVisible();
        await page.goto('/components/notification/notifications.php?category=fiscal_period');
        const notices = page.getByRole('region', {name: 'All notifications: Fiscal periods'});
        await expect(notices.getByRole('heading', {name: 'Fiscal Period rollover is blocked'})).toBeVisible();
        await expect(notices).toContainText('open Cashier Shifts');
        await expect(notices).toContainText('Resolve this work, then review Fiscal Periods to open a period that covers today.');
        await expect(notices.getByRole('heading', {name: 'No Fiscal Period opened after rollover'})).toBeVisible();
        await expect(notices).toContainText('New transactions are blocked until an open Fiscal Period covers today.');
        await expect(notices).toContainText('Go to Fiscal Periods to create the missing period.');
        await login('super_admin');
        await page.goto('/components/notification/notifications.php');
        const platformResponse = await context.request.get(liveStatus);
        assert.equal(platformResponse.status(), 200);
        const platform = await platformResponse.json();
        assert.equal(platform.workspace, 'super_admin');
        assert.equal(platform.reminders.length, 0);
        assert.ok(platform.work_html.includes('Action needed'));
        await expect(work.locator('.notification-required-count')).toHaveText(String(platform.pending));
        assert.deepEqual(errors, []);
        console.log('Fiscal closing browser: passed (Workspace routing, unread bell, persistent work, retry, focus, popup, themes, GCash closure)');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        fixture('cleanup', 'theme_fixture.php');
        fs.rmSync(directory, {recursive: true, force: true});
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
