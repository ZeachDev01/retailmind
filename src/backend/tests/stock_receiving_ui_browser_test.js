const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const net = require('node:net');
const {randomBytes} = require('node:crypto');
const {spawn, spawnSync} = require('node:child_process');
const {chromium} = require('playwright');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Receiving UI: skipped (RUN_DB_TESTS=1 and disposable MySQL required)');
    process.exit(0);
}
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const output = path.resolve('output/playwright/stock-receiving');
const php = process.env.PHP_BINARY || 'php';
const env = {...process.env, BACKUP_STORAGE_PATH: fs.mkdtempSync(path.join(os.tmpdir(), 'rm-receiving-'))};
function fixture(action) {
    const result = spawnSync(php, ['src/backend/tests/support/receiving_ui_fixture.php', action, database], {encoding: 'utf8', env});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
        fixture('open_fiscal_period');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: ['ignore', 'ignore', 'pipe']});
        let logs = '';
        server.stderr.on('data', chunk => { logs += chunk; });
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            await new Promise(resolve => setTimeout(resolve, 50));
            if (attempt === 99) throw new Error(logs);
        }
        browser = await chromium.launch({headless: true});
        const page = await browser.newPage({viewport: {width: 1440, height: 1000}});
        // Each navigation starts a separate scenario; draft persistence has its own test.
        await page.addInitScript(() => {
            Object.keys(sessionStorage).filter(key => key.startsWith('receiving-draft:')).forEach(key => sessionStorage.removeItem(key));
        });
        page.setDefaultTimeout(6000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(origin + '/?login=1');
        await page.locator('#landing-login-username').fill('theme_inventory_manager');
        await page.locator('#landing-login-password').fill(data.password);
        await Promise.all([page.waitForURL(url => !url.search.includes('login=1')), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        const url = origin + '/components/report/stock_receiving.php';
        await page.goto(url);
        const navbar = await page.locator('.sidebar').innerHTML();
        assert.equal(await page.locator('.receiving-category-tile[data-category="all"]').getAttribute('aria-pressed'), 'true');
        assert.match(await page.locator('.receiving-category-tile[data-category="all"]').innerText(), /All/);
        assert.equal(await page.locator('.receiving-catalog').evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').length), 2, '2-column responsive card grid');
        const firstCard = page.locator('.receiving-card').first();
        assert.ok(await firstCard.locator('.receiving-card-media').evaluate(el => el.getBoundingClientRect().height) <= 96, 'catalog thumbnails stay compact');
        assert.match(await firstCard.locator('.receiving-card-stock').innerText(), /in stock|Out of stock|Low stock/);
        assert.match(await firstCard.locator('.receiving-card-pack').innerText(), /1 case = 24 pieces|1 package = 1 piece/);
        assert.match(await firstCard.locator('.receiving-card-add').innerText(), /Add to delivery/);
        assert.equal(await firstCard.locator('.receiving-card-add').isDisabled(), false, 'depleted and in-stock items remain enabled for receiving replenishment');
        await page.setViewportSize({width: 390, height: 844});
        const catalog = page.getByRole('region', {name: 'Available products'});
        await catalog.focus();
        await page.keyboard.press('PageDown');
        await page.waitForFunction(() => document.getElementById('receiving_catalog').scrollTop > 0);
        const reviewButton = await page.locator('#receiving_next').boundingBox();
        const draftActions = await page.locator('.receiving-actions').boundingBox();
        assert.equal(reviewButton.width, draftActions.width, 'Review fills the draft action row');
        await page.setViewportSize({width: 1440, height: 1000});
        const draftEditor = await page.locator('.delivery-editor').boundingBox();
        const draftSummary = await page.locator('.receiving-summary').boundingBox();
        assert.equal(draftSummary.y - (draftEditor.y + draftEditor.height), 16, 'Catalog height does not widen the delivery panel gap');
        assert.equal(await page.locator('#summary_products').innerText(), '0');
        assert.match(await page.locator('.receiving-accepted').innerText(), /Products/);
        // Verification 1: Empty start state and removal of dropdown / "Add another product" button
        assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 0, 'starts with 0 delivery lines');
        assert.equal(await page.locator('#delivery_empty_state').isVisible(), true, 'empty state visible');
        assert.match(await page.locator('#delivery_empty_state').innerText(), /No products added yet\. Scan a barcode or add a product from the catalog\./);
        assert.equal(await page.locator('select[name="product_id"]').count(), 0, 'select dropdown removed');
        assert.equal(await page.locator('#add_receiving_line').count(), 0, 'Add another product button removed');
        await page.locator('#receiving_next').click();
        assert.equal(await page.locator('#entry_status').innerText(), 'Add at least one product before continuing.');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'product_search_scan', 'focus returned to search');

        // Verification 2: Pre-population from ?product_id=... as line 1
        await page.goto(url + '?product_id=1');
        assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 1, 'pre-populated with line 1');
        assert.equal(await page.locator('#delivery_empty_state').isVisible(), false, 'empty state hidden when pre-populated');
        const prepop = page.locator('#receiving_lines .receiving-line').first();
        assert.equal(await prepop.locator('input[data-field="product_id"]').inputValue(), '1');
        await prepop.getByRole('row', {name: '01 Not recorded'}).waitFor();
        assert.equal(await prepop.locator('.line-number').innerText(), '1');
        assert.match(await prepop.locator('.receiving-product-name').innerText(), /.+/);
        assert.match(await prepop.locator('.receiving-product-sku').innerText(), /.+/);
        assert.match(await prepop.locator('.receiving-product-pack').innerText(), /1 case = 24 pieces|1 package = 1 piece/);
        assert.equal(await prepop.locator('.move-line-up').isDisabled(), true, 'boundary disabled move up on single line');
        assert.equal(await prepop.locator('.move-line-down').isDisabled(), true, 'boundary disabled move down on single line');

        // Verification 3: Add second product, verify playlist row rendering, boundary states, and sequential indexing
        await page.getByLabel('Scan barcode or search by name or SKU').fill('UI-999');
        assert.equal(await page.locator('.receiving-card').filter({hasText: 'Receiving test product 999'}).locator('.receiving-card-meta').innerText(), 'General');
        const history = page.locator('.receiving-line .receiving-extras + .receiving-batch-history').last();
        let releaseHistory;
        const historyReady = new Promise(resolve => { releaseHistory = resolve; });
        const recentHistory = url => url.searchParams.has('receiving_batches') && url.searchParams.get('all') === '0';
        await page.route(recentHistory, async route => { await historyReady; await route.continue(); });
        try {
            await page.getByRole('button', {name: 'Add Receiving test product 999', exact: true}).click();
            assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 2);
            const draftNumber = page.getByLabel('Draft batch number', {exact: true}).last();
            assert.equal(await draftNumber.inputValue(), '08');
            assert.equal(await draftNumber.getAttribute('readonly'), '');
        } finally {
            releaseHistory();
        }
        const numbers = history.locator('.receiving-saved-batches td:first-child');
        const more = history.getByRole('button', {name: 'Show more'});
        await more.waitFor();
        assert.deepEqual(await history.getByRole('columnheader').allTextContents(), ['Batch number', 'Expiry date']);
        assert.deepEqual(await numbers.allTextContents(), ['05', '06', '07', '04', '03']);
        assert.equal(await history.locator('tbody tr').last().locator('td').last().textContent(), 'Not recorded');
        await more.focus();
        await more.press('Enter');
        const less = history.getByRole('button', {name: 'Show less'});
        await less.waitFor();
        assert.deepEqual(await numbers.allTextContents(), ['01', '05', '06', '07', '04', '02', '03']);
        assert.equal(await less.getAttribute('aria-expanded'), 'true');
        assert.equal(await less.evaluate(button => document.activeElement === button), true);
        await less.click();
        assert.deepEqual(await numbers.allTextContents(), ['05', '06', '07', '04', '03']);
        const second = page.locator('#receiving_lines .receiving-line').nth(1);
        assert.equal(await second.locator('.line-number').innerText(), '2');
        assert.match(await second.locator('.receiving-product-name').innerText(), /Receiving test product 999/);
        assert.match(await second.locator('.receiving-product-sku').innerText(), /UI-999/);
        assert.equal(await prepop.locator('.move-line-up').isDisabled(), true, 'first line move up disabled');
        assert.equal(await prepop.locator('.move-line-down').isDisabled(), false, 'first line move down enabled');
        assert.equal(await second.locator('.move-line-up').isDisabled(), false, 'second line move up enabled');
        assert.equal(await second.locator('.move-line-down').isDisabled(), true, 'second line move down disabled');
        assert.equal(await prepop.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[0][product_id]');
        assert.equal(await second.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[1][product_id]');

        const firstToggle = page.locator('.receiving-group-toggle').first();
        const secondToggle = page.locator('.receiving-group-toggle').nth(1);
        assert.equal(await firstToggle.getAttribute('aria-expanded'), 'false');
        assert.equal(await prepop.locator('[data-field="batch_number"]').isVisible(), false);
        assert.match(await firstToggle.innerText(), /Enter quantity/);
        await firstToggle.press('Enter');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'received_qty');
        await page.locator('#received_qty').fill('abc');
        assert.doesNotMatch(await page.locator('#package_conversion').innerText(), /NaN/);
        await secondToggle.click();
        assert.match(await firstToggle.innerText(), /Check quantity/);
        await page.locator('#receiving_next').click();
        assert.equal(await firstToggle.getAttribute('aria-expanded'), 'true');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'received_qty');
        await page.locator('#quantity_mode').selectOption('packages');
        await page.locator('#received_packages').fill('2');
        await secondToggle.click();
        assert.match(await firstToggle.innerText(), /2 cases · 48 accepted pieces/);
        assert.equal(await page.locator('#received_packages').isVisible(), false);
        assert.equal(await page.locator('#received_packages').inputValue(), '2');
        assert.equal(await page.locator('.receiving-group-editor:visible').count(), 1);
        fs.mkdirSync(output, {recursive:true});
        for (const [width, theme] of [[1440, 'light'], [390, 'dark']]) {
            await page.setViewportSize({width, height:1000});
            await page.evaluate(theme => {
                document.documentElement.dataset.theme = theme;
                document.documentElement.style.colorScheme = theme;
            }, theme);
            assert.equal(await firstToggle.evaluate(row => row.getBoundingClientRect().height >= 44 && row.scrollWidth <= row.clientWidth), true);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            assert.equal(await history.evaluate(panel => Math.abs(panel.clientWidth - panel.querySelector('table').getBoundingClientRect().width) < 1), true);
            await page.locator('.delivery-editor').screenshot({path:path.join(output, `compact-${width}-${theme}.png`)});
        }
        await page.setViewportSize({width:1440, height:1000});
        await page.evaluate(() => { document.documentElement.dataset.theme = 'light'; document.documentElement.style.colorScheme = 'light'; });
        await page.locator('#product_search_scan').fill('THEME-CASE');
        await page.locator('#product_search_scan').press('Enter');
        await page.waitForFunction(() => document.activeElement.id === 'received_packages');
        assert.equal(await page.locator('#received_packages').inputValue(), '2', 'rescan reopens without changing the input');
        assert.equal(await secondToggle.getAttribute('aria-expanded'), 'false');
        await page.locator('#received_packages').clear();
        await page.locator('#quantity_mode').selectOption('units');
        await page.locator('#received_qty').clear();

        // Verification 4: Move up / Move down reordering with boundary disabling and sequential updates
        await prepop.locator('.move-line-down').click();
        const row1 = page.locator('#receiving_lines .receiving-line').nth(0);
        const row2 = page.locator('#receiving_lines .receiving-line').nth(1);
        assert.match(await row1.locator('.receiving-product-name').innerText(), /Receiving test product 999/);
        assert.equal(await row1.locator('.line-number').innerText(), '1');
        assert.equal(await row2.locator('.line-number').innerText(), '2');
        assert.equal(await row1.locator('.move-line-up').isDisabled(), true);
        assert.equal(await row1.locator('.move-line-down').isDisabled(), false);
        assert.equal(await row2.locator('.move-line-up').isDisabled(), false);
        assert.equal(await row2.locator('.move-line-down').isDisabled(), true);
        assert.equal(await row1.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[0][product_id]');
        assert.equal(await row2.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[1][product_id]');

        await row2.locator('.move-line-up').click();
        const back1 = page.locator('#receiving_lines .receiving-line').nth(0);
        const back2 = page.locator('#receiving_lines .receiving-line').nth(1);
        assert.equal(await back1.locator('input[data-field="product_id"]').inputValue(), '1');
        assert.equal(await back1.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[0][product_id]');
        assert.equal(await back2.locator('input[data-field="product_id"]').getAttribute('name'), 'lines[1][product_id]');

        // Verification 5: HTML5 Drag-and-Drop reordering
        await secondToggle.click();
        await page.evaluate(() => {
            const lines = document.querySelectorAll('#receiving_lines .receiving-line');
            const target = document.querySelector('.receiving-group-toggle');
            const dt = new DataTransfer();
            lines[1].dispatchEvent(new DragEvent('dragstart', {dataTransfer: dt, bubbles: true}));
            target.dispatchEvent(new DragEvent('dragover', {dataTransfer: dt, bubbles: true, clientY: target.getBoundingClientRect().top}));
            target.dispatchEvent(new DragEvent('drop', {dataTransfer: dt, bubbles: true}));
            lines[1].dispatchEvent(new DragEvent('dragend', {dataTransfer: dt, bubbles: true}));
        });
        assert.match(await page.locator('#receiving_lines .receiving-line').first().locator('.receiving-product-name').innerText(), /Receiving test product 999/);
        assert.equal(await page.locator('#receiving_lines .receiving-line').first().locator('.line-number').innerText(), '1');
        assert.equal(await page.locator('#receiving_lines .receiving-line').first().locator('input[data-field="product_id"]').getAttribute('name'), 'lines[0][product_id]');

        // Verification 6: Immediate deletion of untouched line and confirmed deletion of touched line
        await secondToggle.click();
        await page.locator('#receiving_lines .receiving-line').nth(1).locator('.remove-receiving-line').click();
        assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 1, 'untouched line deleted immediately');
        assert.equal(await page.locator('#receiving_lines .receiving-line').first().locator('.line-number').innerText(), '1');
        assert.equal(await page.locator('#receiving_lines .receiving-line').first().locator('input[data-field="product_id"]').getAttribute('name'), 'lines[0][product_id]');

        assert.equal(await page.locator('.receiving-extras').first().evaluate(el => el.open), false, 'extras disclosure collapsed by default');
        await page.locator('.receiving-extras summary').first().click();
        assert.equal(await page.locator('.receiving-extras').first().evaluate(el => el.open), true, 'extras disclosure opened on summary click');
        assert.equal(await page.locator('.receiving-extras').first().locator('textarea').count(), 0, 'no notes or damage details field remains');
        assert.equal(await page.locator('#cost_price').isVisible(), true);
        assert.equal(await page.locator('#draft_batch_number').isVisible(), true);
        assert.equal(await page.getByLabel('Supplier lot (optional)').count(), 0);
        assert.equal(await page.locator('#expiration_date').isVisible(), true);
        await page.locator('#received_qty').fill('12');
        await page.locator('#cost_price').fill('3.50');
        assert.equal(await page.locator('#summary_accepted').innerText(), '12');
        assert.equal(await page.locator('#summary_cost').innerText(), '₱42.00');
        assert.equal(await page.locator('#package_conversion').innerText(), 'Accepted: 12 units.');
        assert.equal(await page.locator('#receiving_back').isVisible(), false);
        assert.equal(await page.locator('#receiving_return_products').count(), 0, 'one action returns to products');

        page.once('dialog', dialog => dialog.dismiss());
        await page.locator('.remove-receiving-line').first().click();
        assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 1, 'cancel removal preserves entered details');
        assert.equal(await page.locator('#received_qty').inputValue(), '12');

        page.once('dialog', dialog => dialog.accept());
        await page.locator('.remove-receiving-line').first().click();
        assert.equal(await page.locator('#receiving_lines .receiving-line').count(), 0, 'confirmed removal deletes line');
        assert.equal(await page.locator('#delivery_empty_state').isVisible(), true, 'empty state message shown');

        // Review step check
        await page.goto(url);
        await page.locator('#product_search_scan').fill('Receiving test product 999');
        await page.getByRole('button', {name: 'Add Receiving test product 999', exact: true}).click();
        await page.locator('#received_qty').fill('10');
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.match(await page.locator('#receiving_review').innerText(), /Accepted/);
        assert.equal(await page.locator('#receiving_review .receiving-review-quantities dd').first().innerText(), '10 units');
        assert.equal(await page.locator('#receiving_review > p').count(), 0, 'blank receipt details stay out of review');
        assert.doesNotMatch(await page.locator('#receiving_review').innerText(), /Not supplied/);
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.match(await page.locator('#receiving_review').innerText(), /Cost: ₱3.00 per piece/);
        assert.equal(await page.locator('#receiving_back').innerText(), 'Back to editing');
        assert.equal(await page.locator('.receiving-form').getAttribute('data-step'), '3');
        assert.equal(await page.locator('.sidebar').innerHTML(), navbar, 'receiving steps preserve navigation');

        await page.goto(url);
        await page.locator('#product_search_scan').fill('THEME-CASE');
        await page.locator('#product_search_scan').press('Enter');
        await page.waitForFunction(() => document.querySelector('#scan_status').textContent.includes('case barcode'));
        assert.equal(await page.locator('#quantity_mode').inputValue(), 'packages', 'case barcode selects packages mode');
        assert.equal(await page.locator('#product_search_scan').inputValue(), '', 'input cleared after scan');
        assert.equal(await page.locator('#summary_products').innerText(), '1', 'live delivery summary updated');
        await page.locator('#product_search_scan').fill('THEME-CASE');
        await page.locator('#add_scanned_item').click();
        await page.waitForFunction(() => document.querySelector('#scan_status').textContent.includes('already added'));
        assert.equal(await page.locator('.receiving-line').count(), 1, 'duplicate scan creates no duplicate line');
        await page.locator('#product_search_scan').fill('UNKNOWN-9999');
        await page.locator('#add_scanned_item').click();
        await page.getByRole('heading', {name: 'Barcode not found'}).waitFor();
        assert.equal(await page.locator('.receiving-line').count(), 1, 'unknown code preserves line');

        await page.goto(url + '?product_id=1');
        assert.equal(await page.locator('.receiving-extras').first().evaluate(el => el.open), false, 'extras disclosure collapsed by default');
        await page.locator('#received_qty').fill('10');
        await page.locator('#cost_price').evaluate(el => { el.value = 'invalid-cost'; });
        await page.locator('#receiving_next').click();
        assert.equal(await page.locator('.receiving-extras').first().evaluate(el => el.open), true, 'validation error auto-expands extras disclosure');
        assert.equal(await page.locator('#cost_price').getAttribute('aria-invalid'), 'true', 'invalid cost highlighted');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'cost_price', 'invalid cost focused');
        await page.locator('#cost_price').fill('');
        await page.locator('#received_qty').fill('abc');
        await page.locator('#quantity_mode').selectOption('packages');
        await page.locator('#received_packages').fill('2');
        assert.equal(await page.locator('#received_qty').isDisabled(), true);
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.equal(await page.locator('#receiving_review').isVisible(), true, 'inactive invalid unit quantity does not block package review');
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.match(await page.locator('#receiving_review').innerText(), /48 units/);
        await page.locator('#receiving_back').click();
        await page.locator('#quantity_mode').selectOption('units');
        await page.locator('#receiving_next').click();
        assert.equal(await page.locator('#received_qty').getAttribute('aria-invalid'), 'true');
        assert.equal(await page.locator('#received_qty').getAttribute('aria-describedby'), 'received_qty_error');
        await page.locator('#received_qty').fill('2');
        assert.equal(await page.locator('#received_qty').getAttribute('aria-invalid'), null);

        await page.goto(url);

        const metrics = await page.evaluate(() => {
            const start = performance.now();
            const search = document.querySelector('#product_search_scan');
            search.value = 'Receiving test product 999';
            search.dispatchEvent(new Event('input', {bubbles: true}));
            return {cards: document.querySelectorAll('.receiving-card').length, searchMs: performance.now() - start};
        });
        console.log('Receiving UI metrics:', JSON.stringify(metrics));
        assert.ok(metrics.searchMs < 200, '1,001-product search stays below the interaction latency budget');
        assert.match(await page.locator('#product_search_status').innerText(), /1 matching product/);
        await page.locator('#product_search_scan').fill('no-such-product');
        assert.match(await page.locator('#product_search_status').innerText(), /No matching products/);
        assert.equal(await page.locator('#add_scanned_item').isVisible(), true, '+ Add item button is visible in search/scan bar');
        await page.locator('#product_search_scan').fill('THEME-BARCODE');
        await page.locator('#product_search_scan').press('Enter');
        await page.waitForFunction(() => document.querySelector('#scan_status').textContent.includes('selected. Matched'));
        assert.equal(await page.locator('#receiving_lines .receiving-line').last().locator('input[data-field="product_id"]').inputValue(), '1', 'barcode lookup can select outside the search filter');
        assert.deepEqual(errors, []);
        fs.mkdirSync(output, {recursive: true});
        await page.goto(url);
        const measurements = [];
        await page.evaluate(() => addReceivingLine({product_id: 1, discrepancy_notes: 'Damaged packaging', notes: 'Check delivery'}));
        assert.equal(await page.locator('#notes').count(), 0, 'legacy notes and damage details have no field to restore into');
        await page.goto(url);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => { document.documentElement.dataset.theme = theme; document.documentElement.style.colorScheme = theme; }, theme);
            for (const width of [1440, 768, 600, 390, 320]) {
                await page.setViewportSize({width, height: 1000});
                for (let step = 1; step <= 3; step++) {
                    if (step === 1 && await page.locator('#receiving_back').isVisible()) {
                        while (await page.locator('#receiving_back').isVisible()) await page.locator('#receiving_back').click();
                    }
                    if (step === 2) {
                        if (await page.locator('#receiving_lines .receiving-line').count() === 0) {
                            await page.locator('.receiving-card-add').first().click();
                        }
                    }
                    if (step === 3) {
                        await page.locator('#received_qty').fill('5');
                        if (!await page.locator('.receiving-extras').first().evaluate(el => el.open)) {
                            await page.locator('.receiving-extras summary').first().click();
                        }
                        const batchLayout = await page.evaluate(() => {
                            const column = id => {
                                const {x, width} = document.getElementById(id).getBoundingClientRect();
                                return {x, width};
                            };
                            return {
                                batch: column('draft_batch_number'), expiry: column('expiration_date'),
                                basis: column('cost_basis'), cost: column('cost_price'),
                            };
                        });
                        assert.deepEqual(batchLayout.basis, batchLayout.batch, `${width}px: cost basis aligns with batch number`);
                        assert.deepEqual(batchLayout.cost, batchLayout.expiry, `${width}px: purchase cost aligns with expiry`);
                        await page.locator('#cost_price').fill('3.50');
                        await page.locator('#receiving_next').click();
                        await page.locator('#receiving_review').waitFor({state:'visible'});
                    }
                    const layout = await page.evaluate(() => ({
                        overflow: document.documentElement.scrollWidth > innerWidth,
                        controls: Array.from(document.querySelectorAll('.receiving-form button, .receiving-form input:not([type="hidden"]), .receiving-form select, .receiving-form textarea'))
                            .filter(element => element.getClientRects().length)
                            .map(element => ({id:element.id, height:element.getBoundingClientRect().height, font:getComputedStyle(element).fontSize})),
                        unlabeled: Array.from(document.querySelectorAll('.receiving-form input:not([type="hidden"]), .receiving-form select, .receiving-form textarea')).filter(element => !element.labels?.length).map(element => element.id)
                    }));
                    assert.equal(layout.overflow, false, `${theme} ${width}px step ${step}: no page overflow`);
                    assert.deepEqual(layout.unlabeled, []);
                    assert.ok(layout.controls.every(control => control.height >= 44), `${theme} ${width}px step ${step}: 44px controls ${JSON.stringify(layout.controls.filter(c => c.height < 44))}`);
                    const contrast = await page.evaluate(() => {
                        const rgb = color => color.match(/[\d.]+/g).slice(0, 3).map(Number);
                        const luminance = color => rgb(color).map(value => value / 255).map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4)
                            .reduce((sum, value, index) => sum + value * [.2126, .7152, .0722][index], 0);
                        const ratio = (one, two) => (Math.max(luminance(one), luminance(two)) + .05) / (Math.min(luminance(one), luminance(two)) + .05);
                        const background = element => {
                            while (element) {
                                const color = getComputedStyle(element).backgroundColor;
                                if (color !== 'rgba(0, 0, 0, 0)' && color !== 'transparent') return color;
                                element = element.parentElement;
                            }
                            return 'rgb(255,255,255)';
                        };
                        const failures = [];
                        let minimumText = Infinity, minimumBorder = Infinity;
                        for (const element of document.querySelectorAll('.receiving-form :is(p, label, small, li, h2, h3, h4, button, input:not([type="hidden"]), select, textarea)')) {
                            if (!element.getClientRects().length) continue;
                            const style = getComputedStyle(element);
                            const textRatio = ratio(style.color, background(element));
                            const large = parseFloat(style.fontSize) >= 24 || (parseFloat(style.fontSize) >= 18.66 && Number(style.fontWeight) >= 700);
                            minimumText = Math.min(minimumText, textRatio);
                            if (textRatio < (large ? 3 : 4.5)) failures.push({id:element.id, text:element.textContent.slice(0, 40), textRatio});
                            if (element.matches('input, textarea') && element.placeholder) {
                                const placeholderRatio = ratio(getComputedStyle(element, '::placeholder').color, background(element));
                                minimumText = Math.min(minimumText, placeholderRatio);
                                if (placeholderRatio < 4.5) failures.push({id:element.id, placeholderRatio});
                            }
                            if (element.matches('input, select, textarea')) {
                                const borderRatio = ratio(style.borderTopColor, background(element.parentElement));
                                minimumBorder = Math.min(minimumBorder, borderRatio);
                                if (borderRatio < 3) failures.push({id:element.id, borderRatio});
                            }
                        }
                        return {failures, minimumText, minimumBorder};
                    });
                    assert.deepEqual(contrast.failures, [], `${theme} ${width}px step ${step}: AA text, placeholder and control contrast`);
                    measurements.push({theme, width, step, ...layout, contrast});
                    if (width === 1440 || width === 390) {
                        await page.evaluate(() => window.scrollTo({top:0, behavior:'instant'}));
                        await page.screenshot({path: path.join(output, `${theme}-${width}-step${step}.png`), fullPage: true});
                        if (step === 2) {
                            if (!await page.locator('.receiving-extras').first().evaluate(el => el.open)) {
                                await page.locator('.receiving-extras summary').first().click();
                            }
                            await page.screenshot({path: path.join(output, `${theme}-${width}-optional-details.png`), fullPage: true});
                        }
                    }
                }
            }
        }
        await page.setViewportSize({width: 640, height: 900});
        await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false, '200% text zoom remains readable without page overflow');
        await page.evaluate(() => { document.documentElement.style.fontSize = ''; });
        await page.goto(url + '?product_id=1');
        await page.locator('#product_search_scan').fill('THEME-BARCODE');
        await page.route('**/product_code_lookup.php?**', route => route.fulfill({status:500, contentType:'application/json', body:'{"success":false}'}));
        await page.locator('#add_scanned_item').click();
        await page.getByRole('heading', {name: 'Barcode lookup needs attention'}).waitFor();
        await page.unroute('**/product_code_lookup.php?**');
        await page.locator('#received_qty').fill('invalid inactive units');
        await page.locator('#quantity_mode').selectOption('packages');
        await page.locator('#received_packages').fill('2');
        await page.locator('.receiving-extras summary').first().click();
        await page.locator('#cost_price').fill('4.50');
        await page.locator('#batch_number').evaluate(field => { field.value = 'B-99'; });
        await page.locator('#expiration_date').fill('2028-06-30');
        await page.locator('#supplier').fill('Review test store');
        await page.locator('#invoice_number').fill('REVIEW-123');
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.equal(await page.locator('#receiving_review > p').innerText(), 'Bought from: Review test store · Receipt: REVIEW-123');
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.match(await page.locator('#receiving_review').innerText(), /Cost: ₱4.50 per piece · Batch total: ₱216.00 · Supplier lot: B-99 · Expiry: 2028-06-30/);
        await page.locator('#receiving_review').waitFor({state:'visible'});
        assert.match(await page.locator('#receiving_review').innerText(), /B-99/);
        await page.getByRole('button', {name: 'Edit line 1'}).click();
        assert.equal(await page.locator('.receiving-form').getAttribute('data-step'), '1', 'edit line returns to editor');
        await page.locator('#receiving_next').click();
        await page.locator('[name="operation_token"]').evaluate(input => { input.value = 'invalid-ui-test'; });
        await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded',timeout:20000}), page.locator('.btn-submit').click()]);
        assert.match(await page.locator('.message.error').innerText(), /cannot be identified/);
        assert.equal(await page.locator('.receiving-form').getAttribute('data-step'), '1', 'server rejection restores to editor');
        assert.equal(await page.locator('#received_packages').inputValue(), '2', 'server rejection retains entered package quantity');
        assert.equal(await page.locator('#cost_price').inputValue(), '4.50', 'server rejection retains cost price');
        assert.equal(await page.locator('#batch_number').inputValue(), 'B-99', 'server rejection retains batch number');
        assert.equal(await page.locator('#expiration_date').inputValue(), '2028-06-30', 'server rejection retains expiry date');
        assert.equal(await page.locator('.receiving-extras').first().evaluate(el => el.open), true, 'extras auto-expanded on server rejection restoration');
        if (await page.locator('.swal2-confirm').isVisible({timeout: 1000}).catch(() => false)) {
            await page.locator('.swal2-confirm').click();
        }
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        const [savedRequest] = await Promise.all([
            page.waitForRequest(request => request.method() === 'POST' && request.url().includes('/report/stock_receiving.php')),
            page.waitForNavigation({waitUntil:'domcontentloaded',timeout:20000}), page.locator('.btn-submit').click()
        ]);
        assert.match(await page.locator('.message.success').innerText(), /48 accepted units/);
        const state = JSON.parse(fixture('inventory_state'));
        assert.ok(!state.stock_receiving.find(row => Number(row.product_id) === 1).notes, 'receipt persists no notes now that the field is removed');
        assert.equal(Number(state.inventory.find(row => Number(row.product_id) === 1).quantity_on_hand), 58, 'package submission updates persisted stock once');
        const replay = await page.context().request.post(url, {form:Object.fromEntries(new URLSearchParams(savedRequest.postData()))});
        assert.match(await replay.text(), /Receiving entry saved/);
        const replayState = JSON.parse(fixture('inventory_state'));
        assert.equal(Number(replayState.inventory.find(row => Number(row.product_id) === 1).quantity_on_hand), 58, 'replayed receipt never updates stock twice');
        await page.goto(url);
        await page.locator('.receiving-skip-link').focus();
        await page.keyboard.press('Enter');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'receiving_main', 'keyboard bypasses repeated navigation');
        await page.locator('#product_search_scan').focus();
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'add_scanned_item', 'keyboard reaches the scan item action');
        const touchContext = await browser.newContext({storageState: await page.context().storageState(), viewport:{width:390, height:844}, isMobile:true, hasTouch:true});
        const touchPage = await touchContext.newPage();
        await touchPage.goto(url);
        await touchPage.locator('.receiving-card-add').first().tap();
        await touchPage.locator('.receiving-card-add').nth(1).tap();
        assert.equal(await touchPage.locator('#receiving_lines .receiving-line').count(), 2, 'synthesized touch adds two products');
        assert.equal(await touchPage.locator('.receiving-form').getAttribute('data-step'), '1');
        await touchPage.locator('.receiving-group-toggle').first().tap();
        await touchPage.locator('#received_qty').tap();
        await touchPage.locator('#received_qty').fill('1');
        await touchPage.locator('.receiving-group-toggle').nth(1).tap();
        await touchPage.locator('#received_qty_1').tap();
        await touchPage.locator('#received_qty_1').fill('2');
        await touchPage.locator('#receiving_next').tap();
        await touchPage.locator('#receiving_review').waitFor({state:'visible'});
        assert.equal(await touchPage.locator('#receiving_review').isVisible(), true, 'synthesized touch completes review with multiple products');
        await touchContext.close();
        const readonlyPage = await browser.newPage();
        await readonlyPage.goto(origin + '/?login=1');
        await readonlyPage.locator('#landing-login-username').fill('theme_super_admin');
        await readonlyPage.locator('#landing-login-password').fill(data.password);
        await Promise.all([readonlyPage.waitForURL(url => !url.search.includes('login=1')), readonlyPage.getByRole('button', {name:'Log in', exact:true}).click()]);
        await readonlyPage.goto(url);
        assert.equal(await readonlyPage.locator('#product_search_scan').isDisabled(), true, 'technical workspace cannot record routine stock');
        assert.match(await readonlyPage.locator('.receiving-form').innerText(), /authorized Inventory Manager/);

        // Verification of read-only playlist and disabled mutations in oversight mode:
        await readonlyPage.goto(url + '?product_id=1');
        assert.equal(await readonlyPage.locator('#receiving_lines .receiving-line').count(), 1, 'oversight shows playlist line');
        assert.equal(await readonlyPage.locator('.move-line-up').isDisabled(), true, 'oversight move up disabled');
        assert.equal(await readonlyPage.locator('.move-line-down').isDisabled(), true, 'oversight move down disabled');
        assert.equal(await readonlyPage.locator('.remove-receiving-line').isDisabled(), true, 'oversight remove line disabled');
        assert.equal(await readonlyPage.locator('.receiving-form').getAttribute('data-step'), '1', 'oversight starts in editor');
        assert.equal(await readonlyPage.locator('#received_qty').isDisabled(), true, 'oversight quantity disabled');
        assert.equal(await readonlyPage.locator('#quantity_mode').isDisabled(), true, 'oversight mode selector disabled');
        assert.equal(await readonlyPage.locator('#expiration_date').isDisabled(), true, 'oversight expiry date disabled');
        assert.equal(await readonlyPage.locator('#cost_price').isDisabled(), true, 'oversight cost disabled');
        await readonlyPage.locator('#receiving_next').click();
        assert.equal(await readonlyPage.locator('.receiving-form').getAttribute('data-step'), '3', 'oversight advances to Step 3 review');
        assert.equal(await readonlyPage.locator('#receiving_review').isVisible(), true, 'oversight review visible');
        assert.equal(await readonlyPage.locator('.btn-submit').isDisabled(), true, 'oversight submit action disabled');
        await readonlyPage.getByRole('button', {name: 'Edit line 1'}).click();
        assert.equal(await readonlyPage.locator('.receiving-form').getAttribute('data-step'), '1', 'edit line returns to editor in oversight');
        await readonlyPage.close();
        assert.deepEqual(errors, []);
        fs.writeFileSync(path.join(output, 'measurements.json'), JSON.stringify({metrics, measurements, errors}, null, 2));
        console.log('Receiving UI hardening, search, themes and responsive checks: passed');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
