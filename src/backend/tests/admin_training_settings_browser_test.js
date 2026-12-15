const assert = require('node:assert/strict');
const { spawn, spawnSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const net = require('node:net');
const { chromium } = require('playwright');
if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Administrator training settings: skipped (set RUN_DB_TESTS=1; disposable database required)');
    process.exit(0);
}
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const php = process.env.PHP_BINARY || 'php';
const fixture = (action, settings = false) => {
    const result = spawnSync(php, ['src/backend/tests/support/' + (settings ? 'training_settings_fixture.php' : 'theme_fixture.php'), action, database], { encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
};
const state = () => JSON.parse(fixture('state', true));
(async () => {
    let browser, server;
    try {
        const data = JSON.parse(fixture('create'));
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            { env: { ...process.env, RM_THEME_TEST_DATABASE: database }, stdio: 'ignore' });
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({ headless: true });
        for (const role of ['admin', 'super_admin', 'inventory_manager', 'cashier']) {
            const context = await browser.newContext();
            const page = await context.newPage();
            await page.goto(origin + '/?login=1');
            await page.locator('#landing-login-username').fill('theme_' + role);
            await page.locator('#landing-login-password').fill(data.password);
            await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.getByRole('button', { name: 'Log in', exact: true }).click()]);
            const trainingUrl = origin + '/components/system_administrator/ml_settings.php';
            const url = origin + '/components/system_administrator/training_configuration.php';
            const response = await page.goto(url);
            if (['inventory_manager', 'cashier'].includes(role)) {
                assert.equal(response.status(), 403, role + ' cannot view training settings');
                assert.equal((await context.request.post(url, { form: { action: 'save_schedule', schedule_weekly_retrain_day: 'Monday' } })).status(), 403);
                await context.close();
                continue;
            }
            assert.equal(response.status(), 200, role + ' can view training settings');
            const dismissGuidance = page.getByRole('button', {name: 'Skip guidance', exact: true});
            if (await dismissGuidance.isVisible()) {
                await dismissGuidance.click();
                await dismissGuidance.waitFor({state: 'hidden'});
            }
            assert.equal(await page.getByRole('heading', {name: 'Training Configuration', exact: true}).count(), 1);
            assert.equal(await page.locator('#schedule_weekly_retrain_day').count(), 1);
            assert.equal(await page.locator('#training-guide-heading').evaluate(el => el.parentElement.open), false, 'Guide starts collapsed');
            await page.locator('#training-guide-heading').click();
            assert.equal(await page.getByRole('table', {name: 'Product data collection progress'}).count(), 0, 'Product evidence stays on Data Readiness');
            for (const theme of ['light', 'dark']) {
                await page.evaluate(mode => document.documentElement.dataset.theme = mode, theme);
                for (const width of [1440, 640, 390, 320]) {
                    await page.setViewportSize({width, height: 1000});
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Settings fit ' + width + ' in ' + theme);
                    for (const name of ['About weekly training', 'About daily forecasts', 'About training eligibility', 'About the model recipe', 'About model approval']) {
                        const trigger = page.getByRole('button', {name, exact: true});
                        await page.mouse.move(0, 0);
                        await trigger.scrollIntoViewIfNeeded();
                        await trigger.focus();
                        await trigger.press('Enter');
                        const tooltip = page.locator('#' + await trigger.getAttribute('aria-describedby'));
                        assert.equal(await tooltip.isVisible(), true, name + ' opens by keyboard');
                        const bounds = await tooltip.boundingBox();
                        assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1 && bounds.y >= 0 && bounds.y + bounds.height <= 1001, name + ' fits viewport');
                        await trigger.press('Escape');
                        assert.equal(await tooltip.isVisible(), false, name + ' dismisses with Escape');
                    }
                    if (process.env.ML_SETTINGS_SCREENSHOTS) {
                        const fs = require('node:fs');
                        fs.mkdirSync(process.env.ML_SETTINGS_SCREENSHOTS, {recursive:true});
                        await page.locator('h1').click();
                        await page.mouse.move(0, 0);
                        await page.evaluate(() => window.scrollTo(0, 0));
                        await page.screenshot({path: `${process.env.ML_SETTINGS_SCREENSHOTS}/${role}-${theme}-${width}.png`, fullPage:true, animations:'disabled'});
                    }
                }
            }
            assert.equal(await page.locator('.forecast-studio-nav a[href*="ml_settings.php"]').count(), 1, role + ' can reach Model Training in workflow');
            assert.equal(await page.locator('nav[aria-label="Main navigation"] a[href*="ml_settings.php"]').count(), 1, role + ' can reach Model Training in sidebar');
            await page.getByRole('link', {name: 'Back to Model Training', exact: true}).click();
            await page.locator('#training-title').waitFor();
            assert.deepEqual((await page.locator('main > .dashboard-section > .section-header h2').allInnerTexts()).map(text => text.trim()), ['Training overview', 'Training history']);
            const overview = page.locator('[aria-labelledby="training-title"]');
            assert.equal(await overview.getByRole('heading', {name: 'Not ready to train', exact: true}).isVisible(), true);
            assert.equal(await overview.getByRole('button', {name: 'Train candidate model', exact: true}).isDisabled(), true);
            assert.doesNotMatch(await overview.innerText(), /Windows forecasting task|scheduler log|SCHEDULER_CHECK_/);
            assert.equal(await overview.getByRole('link', {name: 'Forecast analytics', exact: true}).count(), 0);
            assert.equal(await overview.locator('.ml-training-status .ml-job-status').count(), 2);
            const readinessLink = page.getByRole('link', {name: 'Check training readiness', exact: true});
            assert.equal(await readinessLink.isVisible(), true);
            assert.match(await readinessLink.getAttribute('href'), /\/report\/data_readiness\.php$/);
            assert.equal(await page.locator('.forecast-status-summary').getByRole('link', {name: 'Check training readiness', exact: true}).count(), 1);
            assert.equal(await page.locator('[aria-labelledby="training-title"] a[href*="data_readiness.php"]').count(), 0, 'Overview does not repeat the readiness action');
            assert.equal(await page.getByText('No candidate model yet', {exact: true}).count(), 0, 'Empty model state is stated once');
            await readinessLink.click();
            await page.getByRole('heading', {name: 'Forecast Data Readiness', exact: true}).waitFor();
            assert.match(page.url(), /\/report\/data_readiness\.php$/);
            await page.goto(trainingUrl);
            assert.equal(await page.locator('#schedule_weekly_retrain_day').count(), 0);
            for (const theme of ['light', 'dark']) {
                await page.evaluate(mode => document.documentElement.dataset.theme = mode, theme);
                for (const width of [1440, 640, 390, 320]) {
                    await page.setViewportSize({width, height: 1000});
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Training fits ' + width + ' in ' + theme);
                    const trigger = page.getByRole('button', {name: 'About training history', exact: true});
                    await trigger.scrollIntoViewIfNeeded();
                    await trigger.click();
                    const tooltip = page.locator('#training-history-help');
                    assert.equal(await tooltip.isVisible(), true);
                    const bounds = await tooltip.boundingBox();
                    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1);
                    await trigger.press('Escape');
                    if (process.env.ML_SETTINGS_SCREENSHOTS) {
                        await page.locator('h1').click();
                        await page.mouse.move(0, 0);
                        await page.evaluate(() => window.scrollTo(0, 0));
                        await page.screenshot({path: `${process.env.ML_SETTINGS_SCREENSHOTS}/${role}-training-${theme}-${width}.png`, fullPage: true, animations: 'disabled'});
                    }
                }
            }
            for (const [title, table] of [['Recent training runs', 'Recent training runs log'], ['Training jobs', 'Recent training jobs']]) {
                await page.getByRole('navigation', {name: 'Training history', exact: true}).getByRole('link', {name: title, exact: true}).click();
                await page.getByRole('table', {name: table, exact: true}).waitFor();
                assert.equal(await page.getByRole('table', {name: table, exact: true}).isVisible(), true);
                assert.equal(await page.locator('#training-title').isVisible(), true);
                assert.equal(await page.locator('.table-ghost-row').count(), 0);
            }
            await page.getByRole('link', {name: 'Configure', exact: true}).click();
            await page.locator('#schedule_weekly_retrain_day').waitFor();
            assert.equal(await page.locator('nav[aria-label="Main navigation"] a[href*="ml_settings.php"]').getAttribute('aria-current'), 'page', 'Training remains selected after configuration navigation');
            assert.equal(await page.locator('.forecast-studio-nav a[href*="ml_settings.php"]').getAttribute('aria-current'), 'page');
            assert.match(await page.locator('#effective-training-schedule').innerText(), /Asia\/Manila/);
            const before = state();
            const limits = Object.fromEntries(before.platform_settings.map(row => [row.setting_key, row.setting_value]));
            for (const horizon of [7, 14, 28]) {
                const key = `ml_max_wape_${horizon}d`;
                const field = page.locator(`#${key}`);
                assert.equal(await field.isVisible(), true, `${horizon}-day limit is visible on load`);
                assert.equal(await field.inputValue(), limits[key] === undefined ? '35' : String(Number(limits[key]) * 100));
            }
            await page.locator('#schedule_weekly_retrain_day').selectOption('Tuesday');
            await page.locator('#schedule_hour').selectOption('12');
            await page.locator('#schedule_minute').selectOption('30');
            await page.locator('#schedule_period').selectOption('AM');
            await Promise.all([page.waitForNavigation(), page.getByRole('button', {name: 'Save Weekly Schedule', exact: true}).click()]);
            assert.match(await page.locator('main').innerText(), /Weekly schedule saved/);
            await page.reload();
            assert.match(await page.locator('#effective-training-schedule').innerText(), /Tuesday at 12:30 AM/);
            const schedule = await page.locator('form:has([name="action"][value="save_schedule"])').evaluate(form => Object.fromEntries(new FormData(form)));
            for (const [key, initial, value] of [['ml_n_estimators', '15', '9'], ['ml_max_depth', '8', '4']]) {
                const input = page.locator('#' + key);
                assert.ok(await input.isVisible(), key + ' is editable');
                assert.equal(await input.inputValue(), limits[key] ?? initial);
                await input.fill(value);
            }
            const forestButton = page.getByRole('button', {name: 'Save Random Forest', exact: true});
            assert.ok(await forestButton.isVisible(), 'Random Forest has its own save action');
            await Promise.all([page.waitForNavigation(), forestButton.click()]);
            assert.equal(await page.locator('#ml_max_wape_7d').inputValue(), limits.ml_max_wape_7d === undefined ? '35' : String(Number(limits.ml_max_wape_7d) * 100));
            const forest = await page.locator('#ml_max_depth').evaluate(input => Object.fromEntries(new FormData(input.form)));
            assert.ok(!('ml_max_wape_7d' in forest));
            await page.locator('#ml_max_wape_7d').fill('21.5');
            await page.locator('#ml_max_wape_14d').fill('27');
            await page.locator('#ml_max_wape_28d').fill('35');
            await Promise.all([page.waitForNavigation(), page.locator('#model-quality-settings button[type="submit"]').click()]);
            assert.match(await page.locator('main').innerText(), /Forecast settings saved/);
            await page.reload();
            assert.equal(await page.locator('#ml_max_wape_7d').inputValue(), '21.5');
            assert.equal(await page.locator('#ml_max_wape_14d').inputValue(), '27');
            assert.equal(await page.locator('#ml_max_wape_28d').inputValue(), '35');
            assert.equal(await page.locator('#ml_n_estimators').inputValue(), '9');
            assert.equal(await page.locator('#ml_max_depth').inputValue(), '4');
            const quality = await page.locator('#model-quality-settings').evaluate(form => Object.fromEntries(new FormData(form)));
            assert.ok(!('ml_max_depth' in quality));
            assert.equal((await context.request.post(url, {form: {...quality, ml_max_depth: '3'}})).status(), 403);
            assert.equal((await context.request.post(url, {form: {...forest, ml_max_wape_7d: '20'}})).status(), 403);
            const saved = state();
            const actor = role === 'admin' ? 1 : 2;
            assert.ok(saved.audit.slice(-3).every(row => Number(row.user_id) === actor), 'audit attributes all saves to acting account');
            const settings = Object.fromEntries(saved.platform_settings.map(row => [row.setting_key, row]));
            for (const key of ['schedule_weekly_retrain_day', 'schedule_weekly_retrain_time', 'ml_max_wape_7d', 'ml_max_wape_14d', 'ml_max_wape_28d', 'ml_n_estimators', 'ml_max_depth']) {
                assert.equal(Number(settings[key].updated_by), actor, key + ' attributed to actor');
            }
            for (const table of ['ml_jobs', 'model_training_runs']) assert.deepEqual(saved[table], before[table], table + ' unaffected by saving');
            const editable = ['schedule_weekly_retrain_day', 'schedule_weekly_retrain_time', 'ml_max_wape_7d', 'ml_max_wape_14d', 'ml_max_wape_28d', 'ml_n_estimators', 'ml_max_depth'];
            for (const table of ['platform_settings', 'ml_settings']) {
                assert.deepEqual(saved[table].filter(row => !editable.includes(row.setting_key)), before[table].filter(row => !editable.includes(row.setting_key)), 'daily schedule, approval, observation and technical settings stay unchanged');
            }
            for (const form of [
                {...schedule, schedule_weekly_retrain_day: 'Funday'}, {...schedule, schedule_hour: '13'},
                {...schedule, schedule_minute: '60'}, {...schedule, schedule_period: 'evening'},
                {...schedule, 'schedule_weekly_retrain_day[]': 'Tuesday'},
                {...forest, ml_n_estimators: '0'}, {...forest, ml_n_estimators: '101'},
                {...forest, ml_max_depth: '3.5'}, {...forest, ml_max_depth: '21'},
                {...forest, ml_max_depth: '', ml_n_estimators: '10'},
                {...quality, ml_max_wape_7d: '22', ml_max_wape_28d: '201'},
                {...quality, ml_max_wape_7d: ''}, {...quality, ml_max_wape_7d: '-1'},
                {...quality, 'ml_max_wape_7d[]': '21.5'},
                {...quality, ml_max_wape_14d: 'NaN'}, {...quality, ml_max_wape_14d: '1e999'},
            ]) {
                const invalid = await context.request.post(url, {form});
                assert.equal(invalid.status(), 200);
                assert.match(await invalid.text(), /(?:Settings were|Schedule was) not saved/);
                assert.deepEqual(state(), saved, 'invalid input cannot partially save or add audit');
            }
            for (const base of [schedule, forest, quality]) {
                for (const key of ['schedule_daily_forecast_time', 'forecast_engine', 'ml_approved_model_version']) {
                    const crafted = await context.request.post(url, {form: {...base, [key]: '23:59'}});
                    assert.equal(crafted.status(), 403, key + ' rejected at request boundary');
                    assert.deepEqual(state(), saved, 'crafted input changes nothing');
                }
                assert.equal((await context.request.post(url, {form: {...base, csrf_token: ''}})).status(), 403);
            }
            const noJs = await browser.newContext({javaScriptEnabled: false, storageState: await context.storageState()});
            const plain = await noJs.newPage();
            await plain.goto(trainingUrl);
            assert.equal(await plain.getByRole('table', {name: 'Recent training jobs', exact: true}).isVisible(), true);
            const runsLink = plain.getByRole('navigation', {name: 'Training history', exact: true}).getByRole('link', {name: 'Recent training runs', exact: true});
            await runsLink.focus();
            await runsLink.press('Enter');
            await plain.getByRole('table', {name: 'Recent training runs log', exact: true}).waitFor();
            assert.equal(await plain.getByRole('table', {name: 'Recent training runs log', exact: true}).isVisible(), true);
            await plain.goto(trainingUrl + '?history[]=runs');
            assert.equal(await plain.getByRole('table', {name: 'Recent training jobs', exact: true}).isVisible(), true, 'Invalid history selection defaults safely');
            await plain.getByRole('link', {name: 'Configure', exact: true}).click();
            await plain.locator('#schedule_weekly_retrain_day').waitFor();
            assert.equal(await plain.locator('#schedule_weekly_retrain_day').isVisible(), true);
            await noJs.close();
            fixture('fail_audit', true);
            for (const form of [{...schedule, schedule_weekly_retrain_day: 'Wednesday'}, {...forest, ml_max_depth: '5'}, {...quality, ml_max_wape_7d: '12'}]) {
                const failed = await context.request.post(url, {form});
                assert.equal(failed.status(), 200);
                assert.match(await failed.text(), /Could not save/);
                assert.deepEqual(state(), saved, 'audit failure rolls back every setting');
            }
            fixture('allow_audit', true);
            await context.close();
        }
        console.log('Administrator training settings passed (browser persistence, validation, role/CSRF/allowlist boundaries, atomic audit, no job or approval side effects)');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
