const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const net = require('node:net');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {chromium} = require('playwright');
if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Forecast decision browser: skipped (set RUN_DB_TESTS=1; disposable MySQL database required)');
    process.exit(process.env.CI ? 1 : 0);
}
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const php = process.env.PHP_BINARY || 'php';
const recovery = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-forecast-decision-'));
const testEnv = {...process.env, APP_DEBUG: 'false', BACKUP_STORAGE_PATH: recovery};
const route = '/components/inventory_management/replenishment_requests.php';
const fixture = action => {
    const result = spawnSync(php, ['src/backend/tests/support/forecast_decision_fixture.php', action, database], {encoding: 'utf8', env: testEnv});
    if (result.status !== 0) throw new Error(result.stderr || result.stdout);
    return result.stdout;
};
async function checkQueueAccessibility(page) {
    await page.waitForFunction(() => document.getAnimations().every(animation =>
        animation.effect?.getComputedTiming().iterations === Infinity || animation.playState !== 'running'));
    const issues = await page.locator('main').evaluate(main => {
        const rgba = color => {
            if (!/^rgba?\(/.test(color)) throw new Error('Unsupported computed contrast color: ' + color);
            return color.match(/[\d.]+/g).map(Number);
        };
        const blend = (front, back) => front.slice(0, 3).map((value, i) => value * (front[3] ?? 1) + back[i] * (1 - (front[3] ?? 1)));
        const luminance = rgb => rgb.map(v => v / 255).map(v => v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4)
            .reduce((sum, value, i) => sum + value * [.2126, .7152, .0722][i], 0);
        const issues = [];
        const walker = document.createTreeWalker(main, NodeFilter.SHOW_TEXT);
        while (walker.nextNode()) {
            const node = walker.currentNode, el = node.parentElement;
            if (!node.textContent.trim() || !el.checkVisibility() || el.closest('button:disabled, [hidden], script, style')) continue;
            const row = el.closest('tr.queue-item');
            if (row && row.rowIndex > 10) continue;
            const style = getComputedStyle(el);
            const layers = [];
            for (let parent = el; parent; parent = parent.parentElement) layers.unshift(rgba(getComputedStyle(parent).backgroundColor));
            const background = layers.reduce((back, front) => blend(front, back), [255, 255, 255]);
            const foreground = blend(rgba(style.color), background);
            const values = [luminance(foreground), luminance(background)].sort((a, b) => b - a);
            const ratio = (values[0] + .05) / (values[1] + .05);
            const large = parseFloat(style.fontSize) >= 24 || (parseFloat(style.fontSize) >= 18.667 && parseInt(style.fontWeight) >= 700);
            if (ratio < (large ? 3 : 4.5)) issues.push(`${node.textContent.trim().slice(0, 40)}: contrast ${ratio.toFixed(2)}`);
        }
        for (const el of main.querySelectorAll('a, button, input, select, summary')) {
            if (!el.checkVisibility()) continue;
            // WCAG target sizing exempts links constrained by surrounding sentence text.
            if (el.matches('p a') && getComputedStyle(el).display === 'inline') continue;
            const row = el.closest('tr.queue-item');
            if (row && row.rowIndex > 10) continue;
            const rect = el.getBoundingClientRect();
            if (rect.height < 44 || rect.width < 44) issues.push(`${el.textContent.trim() || el.getAttribute('aria-label')}: target ${rect.width}×${rect.height}`);
        }
        return issues;
    });
    assert.deepEqual(issues, [], 'Queue text meets AA contrast and controls have 44px targets');
}
(async () => {
    let browser, server;
    try {
        const data = JSON.parse(fixture('create'));
        fixture('stock_guidance');
        console.log('Disposable forecast database seeded.');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...testEnv, RM_THEME_TEST_DATABASE: database}, stdio: ['ignore', 'ignore', 'pipe']});
        let errors = ''; server.stderr.on('data', chunk => { errors += chunk; });
        for (let i = 0; i < 100; i++) {
            try { if ((await fetch(origin, {signal: AbortSignal.timeout(1000)})).ok) break; } catch {}
            if (i === 99) throw new Error(errors);
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({headless: true});
        console.log('Browser launched.');
        const context = await browser.newContext({baseURL: origin});
        const page = await context.newPage();
        const pageErrors = [];
        page.on('pageerror', error => pageErrors.push(error.message));
        await page.goto('/?login=1', {waitUntil: 'domcontentloaded'});
        await page.waitForFunction(() => document.activeElement.id === 'landing-login-username');
        await page.locator('#landing-login-username').fill('decision_manager');
        await page.locator('#landing-login-password').fill(data.password);
        await Promise.all([page.waitForNavigation({waitUntil: 'domcontentloaded'}), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        const queueRoute = '/components/inventory_management/replenishment_queue.php';
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        const stockOnly = page.locator('.queue-item[data-sku="DECISION-ITEM"]');
        const guidance = () => JSON.parse(fixture('recommendations')).find(item => item.sku === 'DECISION-ITEM');
        async function checkGuidance(row, expectedSales, stockQuantity) {
            assert.equal(await row.getAttribute('data-quantity'), String(stockQuantity));
            assert.equal(await row.getAttribute('data-expected-sales'), expectedSales === null ? '' : String(expectedSales));
            assert.equal(await row.locator('.queue-details').count(), expectedSales === null ? 0 : 1);
            if (expectedSales === null) assert.match(await row.innerText(), /Not available yet/);
            else {
                await row.locator('.queue-details').evaluate(details => { details.open = true; });
                assert.match(await row.innerText(), /Demand Forecast/);
                assert.doesNotMatch(await row.innerText(), /Not available yet/);
            }
        }
        await checkGuidance(stockOnly, null, 16);
        assert.match(await stockOnly.innerText(), /Out of stock/);
        await stockOnly.locator('.info-tooltip-trigger').focus();
        assert.match(await stockOnly.getByRole('tooltip').innerText(), /Reorder level: 10 units \+ Safety stock: 5 units/);
        assert.equal(guidance().basis, 'Stock-rule suggestion');
        fixture('seed');
        const unchanged = JSON.parse(fixture('state'));
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        await checkGuidance(stockOnly, 14, 16);
        const missing = page.locator('.queue-item[data-sku="UNRELATED"]');
        await checkGuidance(missing, null, 10);
        assert.match(await missing.innerText(), /Low stock/);
        await checkGuidance(page.locator('.queue-item[data-sku="ZERO-ITEM"]'), 0, 0);
        await checkGuidance(page.locator('.queue-item[data-sku="STALE-ITEM"]'), null, 16);
        assert.equal(await page.getByRole('link', {name: 'Review Request', exact: true}).count(), 0);
        const response = await context.request.post(queueRoute, {form: {action: 'accept', product_id: 1}});
        assert.equal(response.status(), 405);
        assert.deepEqual(JSON.parse(fixture('state')), unchanged, 'Viewing and accepting guidance cannot mutate stock or purchasing');
        for (const mode of ['low_readiness', 'demo', 'production', 'unavailable', 'observe', 'suspend']) {
            fixture(mode);
            const beforeView = JSON.parse(fixture('state'));
            await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
            const result = guidance();
            await checkGuidance(stockOnly, ['low_readiness', 'production'].includes(mode) ? 14 : null, 16);
            if (mode === 'low_readiness') assert.match(result.forecast_status, /Low readiness forecast/);
            if (mode === 'demo') assert.match(await page.locator('main').innerText(), /Demo Mode|Demo:/);
            if (mode === 'production') assert.match(await page.locator('main').innerText(), /Production forecast/);
            if (mode === 'unavailable') assert.match(result.forecast_status, /Forecast unavailable/);
            if (mode === 'observe') assert.match(result.forecast_status, /Observation Mode/);
            if (mode === 'suspend') assert.match(result.forecast_status, /Recommendations Suspended by Administrator/);
            assert.deepEqual(JSON.parse(fixture('state')), beforeView, 'Guidance leaves the database unchanged in ' + mode);
        }
        fixture('activate');
        fixture('restore_forecast');
        fs.mkdirSync('.scratch/ticket179', {recursive: true});
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        await page.screenshot({path: '.scratch/ticket179/desktop.png', fullPage: true});
        await page.setViewportSize({width: 390, height: 844});
        await page.screenshot({path: '.scratch/ticket179/mobile.png', fullPage: true});
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Recommendations fit mobile width');
        await page.setViewportSize({width: 1280, height: 720});
        // Ensure recommendations page contains no receiving action links or stock mutations
        assert.equal(await page.locator('.queue-item a.queue-receive').count(), 0);
        assert.equal(await page.getByRole('link', {name: 'Add bought goods', exact: true}).count(), 0);
        assert.equal(await page.getByRole('link', {name: 'Record bought stock', exact: true}).count(), 0);

        fixture('queue_many');
        const started = performance.now();
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        const rows = page.locator('.queue-item');
        assert.equal(await rows.count(), 15);
        const results = page.locator('#queue-results');
        assert.equal(await results.innerText(), 'Showing 1–15 of 1002 products');
        const loadMs = Math.round(performance.now() - started);
        assert.match(await rows.first().innerText(), /Out of stock/);
        await page.getByRole('button', {name: 'Next page', exact: true}).click();
        assert.equal(await results.innerText(), 'Showing 16–30 of 1002 products');
        await page.locator('#queue-search').fill('QUEUE-0999');
        assert.equal(await page.locator('.queue-item:visible').count(), 1);
        assert.match(await page.locator('.queue-item:visible').innerText(), /Queue product 999/);
        assert.equal(await page.locator('#queue-results').innerText(), 'Showing 1–1 of 1 products');
        await page.locator('#queue-search').fill('no-such-queue-product');
        assert.equal(await page.locator('.queue-item:visible').count(), 0);
        assert.equal(await page.locator('#queue-no-results').isVisible(), true);
        assert.equal(await page.locator('#queue-results').innerText(), 'Showing 0–0 of 0 products');
        await page.locator('#queue-search').fill('');
        assert.equal(await page.locator('.queue-item:visible').count(), 15);
        assert.equal(await results.innerText(), 'Showing 1–15 of 1002 products');
        const artifacts = 'output/playwright/replenishment';
        fs.mkdirSync(artifacts, {recursive: true});
        for (const colorScheme of ['light', 'dark']) {
            await page.setViewportSize({width: 1280, height: 900});
            await page.emulateMedia({colorScheme, reducedMotion: 'reduce'});
            await page.waitForFunction(theme => document.documentElement.dataset.theme === theme, colorScheme);
            for (const width of [1280, 768, 390, 320]) {
                await page.setViewportSize({width, height: 900});
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true,
                    `${colorScheme} queue fits ${width}px`);
                if (width < 900) assert.equal(await page.locator('.queue-list').evaluate(el => el.scrollWidth > el.clientWidth), true, 'Wide recommendation tables scroll inside their container');
                await checkQueueAccessibility(page);
                if (width === 1280 || width === 390) {
                    await page.evaluate(() => { document.activeElement.blur(); window.scrollTo(0, 0); });
                    await page.screenshot({path: `${artifacts}/${colorScheme}-${width}.png`});
                }
            }
        }
        // Drive native horizontal scrolling with Chromium's synthesized touch input.
        await page.setViewportSize({width: 390, height: 900});
        await page.locator('.queue-list').scrollIntoViewIfNeeded();
        const bounds = await page.locator('.queue-list').boundingBox();
        const touch = await context.newCDPSession(page);
        await touch.send('Emulation.setTouchEmulationEnabled', {enabled: true});
        const y = Math.max(160, Math.min(700, bounds.y + 150));
        await touch.send('Input.dispatchTouchEvent', {type: 'touchStart', touchPoints: [{x: 290, y}]});
        for (const x of [250, 200, 150, 100, 60]) {
            await touch.send('Input.dispatchTouchEvent', {type: 'touchMove', touchPoints: [{x, y}]});
        }
        await touch.send('Input.dispatchTouchEvent', {type: 'touchEnd', touchPoints: []});
        await page.waitForFunction(() => document.querySelector('.queue-list').scrollLeft > 0);
        await touch.detach();
        await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
        for (const width of [1280, 390]) {
            await page.setViewportSize({width, height: 900});
            assert.equal(await page.locator('main').evaluate(el => el.scrollWidth <= el.clientWidth), true,
                `200% text fits ${width}px without clipping the page`);
        }
        await page.evaluate(() => { document.documentElement.style.fontSize = ''; });
        await page.locator('.queue-list').press('Tab');
        assert.equal(await page.evaluate(() => !!document.activeElement.closest('.queue-list')), true, 'Keyboard enters product links');
        await page.setViewportSize({width: 1280, height: 900});
        assert.doesNotMatch(await page.locator('main').textContent(), /Non-binding buying guidance|Stock rules suggest how much to buy\. Expected sales estimate customer purchases\. The Inventory Manager decides how much to buy\./);
        await page.locator('#queue-stock').selectOption('Out of stock');
        const filteredVisible = await page.locator('.queue-item:visible').count();
        assert.equal(filteredVisible, 1);
        await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
        await page.emulateMedia({media: 'print'});
        await page.setViewportSize({width: 794, height: 1123});
        assert.equal(await page.locator('.queue-item:visible').count(), 1002, 'Print includes every row beyond active filter');
        assert.equal(await page.locator('#queue-actions-trigger').isVisible(), false);
        await page.evaluate(() => { document.activeElement.blur(); window.scrollTo(0, 0); });
        await page.screenshot({path: `${artifacts}/print.png`});
        await page.emulateMedia({media: 'screen'});
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
        assert.equal(await page.locator('.queue-item:visible').count(), filteredVisible, 'Printing preserves screen filter state');
        await page.locator('#queue-stock').selectOption('');
        console.log('Queue 1002-product load: ' + loadMs + 'ms; search, filter, light/dark, 320–1280px, keyboard, and print passed.');
        fixture('queue_empty');
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        assert.match(await page.locator('main').innerText(), /No active products available/);
        assert.equal(await page.locator('#queue-download-pdf').count(), 0);

        // Assert retired procurement routes return 404 and cannot execute
        for (const retiredRoute of [
            '/components/inventory_management/legacy_reorder_planner.php',
            '/components/inventory_management/reorder_planner.php',
            route,
            '/components/invoice/purchase_orders.php',
            '/components/inventory_management/suppliers.php',
        ]) {
            const resp = await page.goto(retiredRoute);
            assert.equal(resp.status(), 404, retiredRoute + ' must return 404');
        }

        // Direct POST to retired procurement URLs must return 404 and cannot mutate stock or create records
        const beforePost = JSON.parse(fixture('state'));
        for (const [targetUrl, payload] of [
            [route, {action: 'create', product_id: 1, request_qty: 10}],
            ['/components/invoice/purchase_orders.php', {action: 'create', supplier_id: 1, 'request_ids[]': 1}],
            ['/components/inventory_management/suppliers.php', {action: 'save', supplier_name: 'Test'}]
        ]) {
            const postResp = await context.request.post(targetUrl, {form: payload});
            assert.equal(postResp.status(), 404, targetUrl + ' POST must return 404');
        }
        assert.deepEqual(JSON.parse(fixture('state')), beforePost, 'Direct HTTP calls cannot mutate records or stock');
        fixture('queue_failure');
        await page.goto(queueRoute, {waitUntil: 'domcontentloaded'});
        const failedText = await page.locator('main').innerText();
        assert.match(failedText, /Recommendations could not be loaded/);
        assert.doesNotMatch(failedText, /No active products available|SQLSTATE|PDOException/);
        assert.equal(await page.getByRole('link', {name: 'Reload', exact: true}).count(), 1);
        fixture('queue_recover');
        await page.getByRole('link', {name: 'Reload', exact: true}).click();
        await page.waitForSelector('.queue-item');
        assert.equal(await page.locator('.queue-item').count(), 2, 'Reload recovers recommendations after a load failure');
        assert.equal(await page.locator('main .alert[role="status"]').count(), 0);
        assert.deepEqual(pageErrors, [], 'No JavaScript exceptions during queue workflows');
        console.log('Forecast decision browser passed.');
    } finally {
        await browser?.close();
        server?.kill();
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
