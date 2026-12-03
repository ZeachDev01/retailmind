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
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-central-notifications-'));
const output = path.resolve('output/playwright/central-notifications');
fs.mkdirSync(output, {recursive: true});
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(directory, 'recovery')};
function fixture(action, helper = 'theme_fixture.php') {
    const result = spawnSync('php', ['src/backend/tests/support/' + helper, action, database], {env, encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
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
        await page.goto('/components/administrator/store_settings.php?section=notifications');
        for (const [key, value] of Object.entries({notify_low_stock:'1', notify_adjustment:'0', notify_inapp:'1', notify_email:'0'})) {
            await expect(page.locator('#' + key)).toHaveValue(value);
        }
        assert.equal(await page.locator('.notification-setting-label .info-tooltip-trigger').count(), 4, 'Each notification setting has adjacent help');
        await expect(page.locator('#notify_low_stock-help')).toContainText('Store Admins, Inventory Managers, and Cashiers');
        await expect(page.locator('#notify_low_stock-help')).toContainText('Daily Stock Brief');
        await expect(page.locator('#notify_adjustment-help')).toContainText('reporting Cashier');
        await expect(page.locator('#notify_email-help')).toContainText('verified Store email delivery');
        await page.locator('[aria-describedby="notify_inapp-help"]').focus();
        await expect(page.locator('#notify_inapp-help')).toBeVisible();
        const csrf = await page.locator('[name="csrf_token"]').first().inputValue();
        const url = '/components/administrator/store_settings.php?section=notifications';
        const save = values => context.request.post(url, {form:{csrf_token:csrf, action:'save_notifications', ...values}});
        const on = {notify_low_stock:'0',notify_adjustment:'1',notify_inapp:'0',notify_email:'1'};
        assert.match(await (await save(on)).text(), /Store notifications saved/);
        await page.reload();
        for (const [key,value] of Object.entries(on)) await expect(page.locator('#'+key)).toHaveValue(value);
        assert.match(await (await save({...on,notify_email:'yes'})).text(), /Choose On or Off/);
        assert.equal((await context.request.post(url, {form:{action:'save_notifications',...on}})).status(),403);
        for (const legacy of ['/components/auth/preferences.php','/components/notification/notification_preferences.php']) {
            const response = await context.request.get(legacy,{maxRedirects:0});
            assert.equal(response.status(),302);
            assert.match(response.headers().location,/store_settings.php\?section=notifications/);
            assert.equal((await context.request.post(legacy,{form:{csrf_token:csrf,notify_email:'0'}})).status(),410);
        }
        for (const theme of ['light','dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme=theme,theme);
            for (const width of [390,1280]) {
                await page.setViewportSize({width,height:900});
                assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth+1));
                await page.screenshot({path:path.join(output,theme+'-'+width+'.png'),fullPage:true});
            }
        }
        const delivery = action => {
            const result = spawnSync('php',['src/backend/tests/support/central_notifications_fixture.php',database,action],{env,encoding:'utf8'});
            assert.equal(result.status,0,result.stderr || result.stdout);
            return result.stdout ? JSON.parse(result.stdout) : [];
        };
        delivery('setup');
        await save({...on,notify_low_stock:'1',notify_inapp:'1',notify_email:'0'});
        assert.deepEqual(delivery('deliver'),[], 'Email defaults/policy suppress queued optional events and stock brief');
        await save({...on,notify_low_stock:'1',notify_inapp:'1',notify_email:'1'});
        const messages = delivery('deliver');
        const brief = messages.filter(mail=>mail.subject.includes('Daily Stock Brief'));
        assert.ok(brief.some(mail=>mail.email==='theme_admin@example.test'), 'Historical opt-out no longer overrides central email');
        assert.ok(brief.some(mail=>mail.email==='theme_inventory_manager@example.test'));
        assert.ok(brief.some(mail=>mail.email==='store@example.test'));
        assert.ok(!brief.some(mail=>mail.email==='theme_cashier@example.test'), 'Cashiers never join brief audience');
        assert.ok(brief.every(mail=>mail.message.includes('Theme Test Item')), 'Nonempty brief retains stock content');
        await save({...on,notify_adjustment:'0',notify_inapp:'0',notify_email:'1'});
        delivery('queue');
        const queued = delivery('deliver');
        assert.ok(queued.some(mail=>mail.subject==='Fresh operational event'), 'Current central Email On delivers queued operations despite historical opt-out');
        assert.ok(!queued.some(mail=>mail.subject==='Fresh adjustment'), 'Current Inventory adjustments Off suppresses queued adjustments');
        await save({...on,notify_adjustment:'1',notify_inapp:'0',notify_email:'1'});
        delivery('queue');
        assert.ok(delivery('deliver').some(mail=>mail.subject==='Fresh adjustment'), 'Current Inventory adjustments On permits queued adjustment email');
        assert.deepEqual(delivery('deliver-disabled'),[], 'Environment mail override wins');
        assert.ok(messages.some(mail=>mail.subject==='Queued operational event') === false, 'Previously suppressed events are not replayed');
        await save({...on,notify_inapp:'0',notify_email:'0'});
        delivery('deliver');
        await login('inventory_manager');
        await page.goto('/components/notification/notifications.php');
        await expect(page.locator('main')).toContainText('Pending Stock Issue');
        await login('cashier');
        assert.equal((await context.request.get(url)).status(),403);
        assert.equal((await context.request.post(url,{form:{csrf_token:csrf,action:'save_notifications',...on}})).status(),403);
        assert.match((await context.request.get('/components/auth/preferences.php',{maxRedirects:0})).headers().location,/notification\/notifications.php/);
        assert.deepEqual(errors, [], 'No browser errors');
        console.log('Central notification routes: defaults, persistence, validation, CSRF, Administrator-only writes, retired routes, responsive themes passed');
    } finally {
        await browser?.close();
        server?.kill();
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
