const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const net = require('node:net');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {chromium, expect} = require('@playwright/test');

if (process.env.RUN_DB_TESTS !== '1') throw new Error('RUN_DB_TESTS=1 and disposable MySQL required');
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-shift-reminder-'));
const output = path.resolve('output/playwright/shift-reminders');
fs.mkdirSync(output, {recursive: true});
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(directory, 'recovery')};
env.RM_SHIFT_TEST_CLOCK = path.join(directory, 'clock');
const clock = time => fs.writeFileSync(env.RM_SHIFT_TEST_CLOCK, time);
function fixture(action, helper = 'theme_fixture.php') {
    const result = spawnSync('php', ['src/backend/tests/support/' + helper, action, database], {env, encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
const state = action => fixture(action, 'shift_reminder_fixture.php');
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
        clock('2026-11-26 20:00:00');
        const opening = time => {
            const result = spawnSync('php', ['src/backend/tests/support/shift_reminder_fixture.php', 'opening', database, time], {env, encoding: 'utf8'});
            assert.equal(result.status, 0, result.stderr || result.stdout);
        };
        opening('2026-11-26 20:00:01');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: 'ignore'});
        for (let i = 0; i < 100; i++) {
            try { if ((await fetch(origin)).ok) break; } catch (_) {}
            if (i === 99) throw new Error('Test server unavailable');
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({headless: true});
        const context = await browser.newContext({baseURL: origin});
        const page = await context.newPage();
        page.setDefaultTimeout(10000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const login = async role => {
            await page.goto('/components/auth/logout.php');
            await page.goto('/?login=1');
            await page.waitForFunction(() => document.activeElement.id === 'landing-login-username');
            await page.locator('#landing-login-username').fill('theme_' + role);
            await page.locator('#landing-login-password').fill(data.password);
            await Promise.all([page.waitForURL(url => url.pathname.includes('/components/')), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        };
        await login('admin');
        await expect(page.locator('#open-cashier-shifts')).toContainText('Theme Register');
        const statusURL = '/components/auth/shift_status.php';
        assert.equal((await context.request.get(statusURL)).status(), 200);
        await page.goto('/components/administrator/store_settings.php?section=shift-reminders');
        const form = page.locator('form').filter({has: page.locator('[name="action"][value="save_shift_reminders"]')});
        await expect(form.locator('#shift_reminder_enabled')).toHaveValue('0');
        await expect(form.locator('#shift_reminder_email_enabled')).toHaveValue('0');
        await expect(form.locator('#shift_reminder_email_enabled')).toBeDisabled();
        const links = await page.locator('.settings-sidebar a').allTextContents();
        assert.match(links[links.findIndex(text => text.includes('Attention thresholds')) + 1], /Shift reminders/);
        await form.locator('#shift_reminder_enabled').selectOption('1');
        await form.locator('#shift_reminder_time').fill('20:00');
        await expect(form.locator('#shift_reminder_email_enabled')).toBeEnabled();
        await form.locator('#shift_reminder_email_enabled').selectOption('1');
        await form.getByRole('button', {name: 'Save reminders'}).click();
        await expect(page.locator('.alert.tag-success')).toContainText('Shift reminders saved');
        await page.reload();
        await expect(page.locator('#shift_reminder_time')).toHaveValue('20:00');
        await expect(page.locator('#shift_reminder_email_enabled')).toHaveValue('1');
        await page.locator('#shift_reminder_enabled').selectOption('0');
        await expect(page.locator('#shift_reminder_email_enabled')).toBeDisabled();
        await page.locator('#shift_reminder_enabled').selectOption('1');
        const csrf = await page.locator('[name="csrf_token"]').first().inputValue();
        const invalid = await context.request.post('/components/administrator/store_settings.php?section=shift-reminders',
            {form: {csrf_token: csrf, action: 'save_shift_reminders', shift_reminder_enabled: '1', shift_reminder_time: '24:61'}});
        assert.match(await invalid.text(), /Choose a valid reminder time/);
        const invalidEmail = await context.request.post('/components/administrator/store_settings.php?section=shift-reminders',
            {form:{csrf_token:csrf, action:'save_shift_reminders', shift_reminder_enabled:'1',shift_reminder_time:'20:00',shift_reminder_email_enabled:'invalid'}});
        assert.match(await invalidEmail.text(), /Choose On or Off for shift email reminders/);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [390, 1280]) {
                await page.setViewportSize({width, height: 900});
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'No page overflow');
                await page.screenshot({path: path.join(output, 'settings-' + theme + '-' + width + '.png'), fullPage: true});
            }
        }
        clock('2026-11-26 20:00:01');
        await login('cashier');
        const alert = page.locator('.swal2-popup');
        await expect(alert).toContainText('Close your shift');
        await page.waitForTimeout(400);
        const own = await (await context.request.get(statusURL)).json();
        assert.equal(own.shift_id, 1);
        assert.equal(own.due_at, own.now, 'Late opening is due immediately rather than tomorrow');
        for (const [opened, now, due, previousDay] of [
            ['2026-11-26 08:00:00', '2026-11-26T19:59:59+08:00', '2026-11-26T20:00:00+08:00', false],
            ['2026-11-26 20:00:00', '2026-11-26T20:00:00+08:00', '2026-11-26T20:00:00+08:00', false],
            ['2026-11-26 21:00:00', '2026-11-26T21:00:00+08:00', '2026-11-26T21:00:00+08:00', false],
            ['2026-11-26 23:45:00', '2026-11-26T23:45:01+08:00', '2026-11-26T23:45:00+08:00', false],
            ['2026-11-26 23:45:00', '2026-11-26T16:00:00+00:00', '2026-11-26T23:45:00+08:00', true],
        ]) {
            opening(opened);
            clock(now);
            const status = await (await context.request.get(statusURL)).json();
            assert.equal(status.due_at, Date.parse(due) / 1000, 'Fixed Philippine deadline for ' + opened);
            assert.equal(status.previous_day, previousDay, 'Philippine opening-date comparison');
        }
        opening('2026-11-26 20:00:01');
        clock('2026-11-26 20:00:01');
        assert.equal((await context.request.get('/components/administrator/store_settings.php?section=shift-reminders')).status(), 403);
        await page.screenshot({path: path.join(output, 'cashier-reminder.png'), fullPage: true});
        await page.getByRole('button', {name: 'Later', exact: true}).click();
        const key = 'retailmind.shift-reminder.4.1';
        const snooze = await page.evaluate(key => Number(localStorage.getItem(key)), key);
        assert.ok(snooze >= own.now + 600 && snooze < own.now + 620, 'Later snoozes for ten minutes');
        assert.equal((await (await context.request.get(statusURL)).json()).due_at, own.due_at, 'Snooze leaves the email deadline unchanged');
        await page.reload();
        await expect(alert).toBeHidden();
        // Exercise page replacement, not a full reload, and verify reminder initialization survives it.
        await page.evaluate(() => RetailMindUI.navigate('/components/cashier/dashboard.php'));
        await page.waitForURL('**/cashier/dashboard.php');
        await page.route('**/auth/shift_status.php', async route => {
            const response = await route.fetch();
            const status = await response.json();
            await route.fulfill({response, json: {...status, now: status.now + 601}});
        });
        await page.evaluate(key => localStorage.removeItem(key), key);
        state('lock');
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        state('unlock');
        await page.evaluate(() => { const dialog = document.createElement('dialog'); dialog.id = 'test-dialog'; document.body.append(dialog); dialog.showModal(); document.dispatchEvent(new Event('visibilitychange')); });
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        await page.evaluate(() => { document.getElementById('test-dialog').remove(); document.dispatchEvent(new Event('visibilitychange')); });
        await expect(alert).toContainText('Close your shift');
        await page.getByRole('button', {name: 'Close shift', exact: true}).click();
        await page.waitForURL('**/cashier/shifts.php?tab=close');
        const stillOpen = await (await context.request.get(statusURL)).json();
        assert.equal(stillOpen.shift_id, 1, 'Reminder does not close shift');
        await page.unroute('**/auth/shift_status.php');
        clock('2026-11-27 00:00:00');
        state('lock');
        await page.goto('/components/cashier/dashboard.php');
        await expect(alert).toBeHidden();
        await page.evaluate(() => window.__retailMindActionInProgress = true);
        const locked = await (await context.request.get(statusURL)).json();
        assert.equal(locked.previous_day_acknowledged, false, 'Locked deferral never acknowledges');
        await context.request.post('/components/cashier/pos.php', {form: {
            csrf_token: locked.csrf_token, action: 'unlock_register', pos_unlock_password: data.password,
        }});
        assert.equal((await (await context.request.get(statusURL)).json()).locked, false, 'Normal password unlock remains available');
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        await page.evaluate(() => {
            window.__retailMindActionInProgress = false;
            const dialog = document.createElement('dialog'); dialog.id = 'test-dialog'; document.body.append(dialog); dialog.showModal();
            window.dispatchEvent(new Event('focus'));
        });
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        await page.evaluate(key => { localStorage.setItem(key, String(9999999999)); document.getElementById('test-dialog').remove(); window.dispatchEvent(new Event('focus')); }, key);
        await expect(alert).toContainText('Previous shift still open');
        await expect(alert.getByRole('button', {name: 'Later', exact: true})).toBeHidden();
        const previous = await (await context.request.get(statusURL)).json();
        assert.equal((await context.request.post(statusURL, {form: {csrf_token: 'invalid', shift_id: '1', day: previous.day}})).status(), 403);
        assert.equal((await context.request.post(statusURL, {form: {csrf_token: previous.csrf_token, shift_id: '2', day: previous.day}})).status(), 409);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [390, 1280]) {
                await page.setViewportSize({width, height: 900});
                const bounds = await alert.evaluate(element => {
                    const rect = element.getBoundingClientRect();
                    return {left: rect.left, right: rect.right, bottom: rect.bottom, viewport: innerWidth, height: innerHeight};
                });
                assert.ok(bounds.left >= 0 && bounds.right <= bounds.viewport && bounds.bottom <= bounds.height, 'Previous-day dialog fits viewport');
                await page.screenshot({path: path.join(output, 'previous-day-' + theme + '-' + width + '.png'), fullPage: true});
            }
        }
        await alert.getByRole('button', {name: 'OK', exact: true}).click();
        await page.waitForURL('**/cashier/shifts.php?tab=close');
        assert.equal((await (await context.request.get(statusURL)).json()).previous_day_acknowledged, true, 'OK acknowledges for this session, shift and date');
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        await page.goto('/components/cashier/dashboard.php');
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        clock('2026-11-29 09:00:00');
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        await expect(alert).toContainText('Previous shift still open');
        await alert.getByRole('button', {name: 'OK', exact: true}).click();
        await page.waitForURL('**/cashier/shifts.php?tab=close');
        await login('cashier');
        await expect(alert).toContainText('Previous shift still open');
        await alert.getByRole('button', {name: 'OK', exact: true}).click();
        await page.waitForURL('**/cashier/shifts.php?tab=close');
        await login('admin');
        const saveReminder = async enabled => {
            await page.goto('/components/administrator/store_settings.php?section=shift-reminders');
            await page.locator('#shift_reminder_enabled').selectOption(enabled);
            await page.getByRole('button', {name: 'Save reminders', exact: true}).click();
            await expect(page.locator('.alert.tag-success')).toContainText('Shift reminders saved');
        };
        await saveReminder('0');
        await login('cashier');
        assert.equal((await (await context.request.get(statusURL)).json()).due_at, null);
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        opening('2026-11-29 08:00:00');
        clock('2026-11-29 21:00:00');
        await page.reload();
        await page.waitForTimeout(300);
        await expect(alert).toBeHidden();
        await login('admin');
        await saveReminder('1');
        opening('2026-11-26 20:00:01');
        state('lock');
        await page.goto('/components/administrator/dashboard.php');
        await expect(page.locator('#open-cashier-shifts')).toContainText('Locked');
        await page.locator('#open-cashier-shifts').screenshot({path: path.join(output, 'open-shifts.png')});
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [390, 1280]) {
                await page.setViewportSize({width, height: 900});
                const geometry = await page.locator('#open-cashier-shifts').evaluate(element => ({
                    width: element.getBoundingClientRect().width, viewport: innerWidth, overflow: document.documentElement.scrollWidth > innerWidth + 1,
                }));
                assert.ok(geometry.width <= geometry.viewport && !geometry.overflow, 'Shift list fits viewport');
                await page.locator('#open-cashier-shifts').screenshot({path: path.join(output, 'open-shifts-' + theme + '-' + width + '.png')});
            }
        }
        state('close');
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await expect(page.locator('#open-cashier-shifts')).toContainText('No open cashier shifts');
        await page.route('**/auth/shift_status.php', route => route.fulfill({status: 503, json: {error: 'Unavailable'}}));
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await expect(page.locator('#open-cashier-shifts')).toContainText('Open shifts unavailable');
        assert.deepEqual(errors, [], 'No browser errors');
        console.log('Shift reminder browser: Philippine clock boundaries, fixed snooze deadline, previous-day priority, session/date acknowledgement, OK navigation, normal unlock, payment/dialog deferral, foreground return, CSRF, master-Off, live overview and desktop/mobile light/dark passed.');
    } finally {
        await browser?.close();
        server?.kill();
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
