'use strict';
// Browser-to-HTTP inventory workflow, with persisted stock and checkout assertions (#187).

const { spawn, spawnSync } = require('node:child_process');
const net = require('node:net');
const path = require('node:path');
const holdStoreLock = require('./support/hold_store_lock');

const repoRoot = path.resolve(__dirname, '..', '..', '..');
const fixtureScript = path.join(__dirname, 'support', 'scan_workflow_fixture.php');
const receivingPath = '/components/report/stock_receiving.php';
const historyPath = '/components/report/receiving_history.php';
const phpBinary = process.env.PHP_BINARY || 'php';
const database = 'retailmind_theme_test_' + require('node:crypto').randomBytes(6).toString('hex');
const testEnv = {...process.env, DB_NAME:database, RM_THEME_TEST_DATABASE:database};
function databaseFixture(action) {
    const result = spawnSync(phpBinary, [path.join(__dirname, 'support', 'theme_fixture.php'), action, database], {encoding:'utf8'});
    if (result.status !== 0) throw new Error(result.stderr || result.stdout);
}

function skip(reason) {
    console.log('Stock receiving scan browser workflow: skipped (' + reason + ')');
    process.exit(process.env.CI ? 1 : 0);
}

if (process.env.RUN_DB_TESTS !== '1') {
    skip('set RUN_DB_TESTS=1');
}

let playwright;
try {
    playwright = require('playwright');
} catch (error) {
    skip('playwright is not installed');
}

function runFixture(...args) {
    const result = spawnSync(phpBinary, [fixtureScript, ...args], { encoding: 'utf8', cwd: repoRoot, env:testEnv });
    if (result.error || result.status !== 0 || !result.stdout.trim()) {
        throw new Error('Fixture failed: ' + (result.error?.message || result.stderr || result.stdout || result.status));
    }
    return JSON.parse(result.stdout.trim().split('\n').at(-1));
}

function freePort() {
    return new Promise((resolve, reject) => {
        const server = net.createServer();
        server.unref();
        server.on('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const port = server.address().port;
            server.close(() => resolve(port));
        });
    });
}

async function waitForHttp(url) {
    const deadline = Date.now() + 20000;
    while (Date.now() < deadline) {
        try {
            const response = await fetch(url);
            if (response.status < 500) return;
        } catch (error) {
            // Server is still starting.
        }
        await new Promise((resolve) => setTimeout(resolve, 200));
    }
    throw new Error('Application server did not start.');
}

async function login(page, member) {
    await page.route('https://**/*', route => route.fulfill({status: 200, body: '', contentType: route.request().resourceType() === 'stylesheet' ? 'text/css' : 'text/javascript'}));
    await page.goto('/?login=1');
    await page.waitForFunction(() => document.activeElement === document.getElementById('landing-login-username'));
    await page.fill('#landing-login-username', member.username);
    await page.fill('#landing-login-password', member.password);
    await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
        page.locator('#landing-login-password').press('Enter')
    ]);
}

async function dismissBlockingDialog(page) {
    const confirm = page.locator('.swal2-confirm');
    if (await confirm.count() && await confirm.isVisible().catch(() => false)) {
        await confirm.click();
    }
}

async function eventually(page, expression, argument) {
    try {
        await page.waitForFunction(expression, argument, { timeout: 5000, polling: 100 });
        return true;
    } catch (error) {
        return false;
    }
}

async function selectProducts(page) {
    while (await page.locator('.receiving-form').getAttribute('data-step') !== '1') await page.locator('#receiving_back').click();
}
async function enterQuantities(page) {
    await page.locator('.receiving-extras').evaluateAll(rows => rows.forEach(row => { row.open = true; }));
}
async function setLegacyLot(page, id, lot) {
    await page.locator(id).evaluate((field, value) => { field.value = value; }, lot);
}
async function saveEntry(page, double = false) {
    await enterQuantities(page);
    if (await page.locator('.receiving-form').getAttribute('data-step') === '1') {
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
    }
    if (await page.locator('.receiving-form').getAttribute('data-step') !== '3') throw new Error('Cannot review: ' + await page.locator('#entry_status').innerText());
    await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}), double
        ? page.evaluate(() => { const button = document.querySelector('.btn-submit'); button.click(); button.click(); })
        : page.locator('.btn-submit').click()]);
}

async function scan(page, code) {
    await selectProducts(page);
    const input = page.locator('#product_search_scan');
    await input.fill(code);
    const response = page.waitForResponse(response => response.url().includes('product_code_lookup.php'));
    await input.press('Enter');
    await response;
    await page.waitForFunction(() => !document.getElementById('scan_status').textContent.includes('Checking'));
}

async function receivingForm(page, fields = {}) {
    await page.goto(receivingPath, { waitUntil: 'domcontentloaded' });
    return {
        csrf_token: await page.inputValue('input[name="csrf_token"]'),
        receiving_nonce: await page.inputValue('input[name="receiving_nonce"]'),
        product_id: '', quantity_mode: 'units', received_qty: '1',
        received_packages: '0', damaged_qty: '0', discrepancy_qty: '0',
        ...fields
    };
}

async function shoppingForm(page, lines, entry = {}) {
    const form = await receivingForm(page, { entry_mode: 'shopping_trip', ...entry });
    lines.forEach((line, index) => {
        for (const [name, value] of Object.entries(line)) form[`lines[${index}][${name}]`] = String(value);
    });
    form.receiving_complete = '1';
    return form;
}

const failures = [];
function check(condition, message) {
    console.log((condition ? '  ok - ' : '  FAIL - ') + message);
    if (!condition) failures.push(message);
}

async function main() {
    const token = 'rcv' + Math.random().toString(36).slice(2, 8);
    let server;
    let secondServer;
    let browser;
    let fixture;

    try {
        databaseFixture('create');
        fixture = runFixture('--create', '--token', token);
        runFixture('--seed-batches', '--token', token);
        const port = await freePort();
        const baseURL = 'http://127.0.0.1:' + port;
        server = spawn(phpBinary, ['-S', '127.0.0.1:' + port, '-t', path.join(repoRoot, 'src', 'frontend')], {
            env:testEnv, cwd: repoRoot,
            stdio: ['ignore', 'ignore', 'pipe']
        });
        server.stderr.resume();
        await waitForHttp(baseURL + '/?login=1');

        browser = await playwright.chromium.launch({ headless: true, args: ['--no-sandbox'] });
        const context = await browser.newContext({ baseURL, reducedMotion: 'reduce' });
        const page = await context.newPage();
        await page.addInitScript(() => { localStorage.clear(); sessionStorage.clear(); });
        await login(page, fixture.staff.manager);
        await page.goto('/components/inventory_management/inventory_overview.php');
        const primaryNavigation = page.locator('.sidebar-section').first();
        const navItems = await primaryNavigation.locator(':scope > a > span, :scope > .dropdown > .dropbtn > span').allTextContents();
        const expected = ['Stock Overview', 'Products', 'Replenishment Recommendations', 'Stock Receiving', 'Receiving History', 'Inventory Control'];
        check(JSON.stringify(navItems) === JSON.stringify(expected),
            'Inventory Manager has primary destinations in daily-work order');
        check(await page.getByRole('heading', {name: 'Stock Overview', exact: true}).count() === 1 || await page.locator('.overview-tab.is-active', {hasText: 'Stock Overview'}).count() === 1,
            'stock page uses the destination name');
        const control = primaryNavigation.getByRole('button', {name: 'Inventory Control', exact: true});
        check(await control.count() === 1, 'Inventory Control is a primary navigation group');
        if (await control.count()) {
            await control.focus();
            await page.keyboard.press('Enter');
            check(await control.getAttribute('aria-expanded') === 'true', 'keyboard opens Inventory Control');
            check(await primaryNavigation.getByRole('link', {name: 'Inventory Counts', exact: true}).isVisible()
                && await primaryNavigation.getByRole('link', {name: 'Stock Issues', exact: true}).isVisible(),
                'Inventory Control exposes existing counts and Stock Issue review');
        }
        if (failures.length) throw new Error(failures.join('\n'));
        await primaryNavigation.getByRole('link', {name: 'Inventory Counts', exact: true}).click();
        await page.waitForURL('**/inventory_management/inventory_counts.php');
        check(await page.locator('.sidebar .dropdown').filter({hasText: 'Inventory Control'}).getByRole('button').getAttribute('aria-expanded') === 'true'
            && await page.locator('.sidebar a[aria-current="page"]').innerText() === 'Inventory Counts',
            'count destination keeps Inventory Control open and marks the current page');
        await page.locator('.sidebar').getByRole('link', {name: 'Stock Issues', exact: true}).click();
        await page.waitForURL('**/inventory_management/stock_issues.php');
        check(await page.locator('.sidebar a[aria-current="page"]').innerText() === 'Stock Issues',
            'Stock Issue review is reached through Inventory Control');
        await page.locator('.sidebar').getByRole('link', {name: 'Stock Overview', exact: true}).click();
        await page.waitForURL('**/inventory_management/inventory_overview.php');
        for (const state of ['all', 'low', 'out', 'expiring', 'expired']) {
            check(await page.locator(`[data-overview-view="${state}"]`).isVisible(), 'Stock Overview exposes ' + state + ' stock review');
        }
        for (const [name, width, height] of [['desktop', 1280, 720], ['mobile', 390, 844]]) {
            await page.setViewportSize({width, height});
            if (name === 'mobile') await page.locator('#menuToggle').click();
            const inventoryControl = page.locator('.sidebar').getByRole('button', {name: 'Inventory Control', exact: true});
            if (await inventoryControl.getAttribute('aria-expanded') !== 'true') await inventoryControl.click();
            await page.waitForFunction(() => Math.abs(document.querySelector('.sidebar').getBoundingClientRect().left) < 1);
            check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), name + ' Stock Overview and navigation have no page overflow');
            check(await page.locator('.sidebar').getByRole('link', {name: 'Stock Issues', exact: true}).isVisible(), name + ' Inventory Control links remain reachable');
            await page.screenshot({animations: 'disabled', path: path.join(repoRoot, '.scratch', 'inventory187-' + name + '.png')});
        }
        await page.setViewportSize({width: 1280, height: 720});
        await page.goto('/components/inventory_management/inventory_overview.php');
        check(await page.locator('main').getByRole('link', { name: 'Review recommendations', exact: true }).count() === 0
            && await page.locator('main').getByRole('link', { name: 'Record bought stock', exact: true }).count() === 0,
            'Stock Overview omits replenishment and bought-stock actions');
        await page.goto('/components/inventory_management/replenishment_queue.php', { waitUntil: 'domcontentloaded' });
        check(page.url().endsWith('/inventory_management/replenishment_queue.php'),
            'replenishment guidance remains directly reachable');
        check(await page.locator('main').getByRole('link', { name: 'Check stock', exact: true }).count() === 0
            && await page.locator('main').getByRole('link', { name: 'Record bought stock', exact: true }).count() === 0,
            'replenishment guidance omits stock and bought-stock actions');
        check(await page.locator('.sidebar').getByRole('link', { name: 'Stock Receiving', exact: true }).count() === 1,
            'Stock Receiving is available from Inventory Manager navigation');
        await page.goto(receivingPath);
        check(await page.locator('main').getByRole('link', { name: 'Check stock', exact: true }).count() === 0
            && await page.locator('main').getByRole('link', { name: 'Review recommendations', exact: true }).count() === 0,
            'Stock Receiving omits stock and replenishment actions');

        console.log('Shopping trip entry');
        check(await page.getByRole('heading', { name: 'Receive stock', exact: true }).isVisible(),
            'receiving starts at product selection');
        if (!await page.locator('#receiving_next').count()) throw new Error('Guided receiving steps are unavailable.');
        check(await page.locator('#purchase_order_item_id, #replenishment_request_id, #scan_document_review').count() === 0,
            'receiving exposes no document selectors or resolution');
        check(await page.locator('#receiving_line_template').count() === 1
            && await page.locator('.receiving-card-add').count() > 1,
            'Stock Receiving offers catalog products for one reviewed multi-product save');

        const before = runFixture('--state', '--token', token);
        const historicalReceipt = before.receipts.find(item => item.invoice_number === 'HISTORICAL-' + token);
        const beforeZero = before.products.find((product) => product.sku === fixture.products.zero.sku);

        console.log('Scan-only identification');
        check(await page.locator('#product_search_scan').count() === 1,
            'Stock Receiving renders the unified search and scan field');
        await scan(page, fixture.products.zero.barcode);
        check(await eventually(page, (productId) =>
            document.getElementById('product_id').value === String(productId), fixture.products.zero.product_id),
            'a unit barcode selects the zero-stock product');
        check((await page.locator('#scan_status').innerText()).includes(fixture.products.zero.product_name),
            'the matched product is visibly identified');
        check(await page.inputValue('#quantity_mode') === 'units',
            'a scan selects Base units');
        check(await page.inputValue('#received_qty') === '',
            'a scan does not infer a delivered quantity');

        await page.goto(receivingPath);
        await page.locator('#add_scanned_item').focus();
        await page.keyboard.type(fixture.products.direct.barcode, { delay: 10 });
        await page.keyboard.press('Enter');
        check(await eventually(page, id => document.getElementById('product_id')?.value === String(id),
            fixture.products.direct.product_id), 'an Enter-terminated keyboard-wedge scan selects a product from an idle control');

        const after = runFixture('--state', '--token', token);
        const afterZero = after.products.find((product) => product.sku === fixture.products.zero.sku);
        check(Number(afterZero.quantity_on_hand) === Number(beforeZero.quantity_on_hand),
            'a scan alone does not update stock');
        check(after.receipts.length === before.receipts.length,
            'a scan alone creates no receiving record');

        console.log('Guided selection and retained draft');
        await page.goto(receivingPath);
        await scan(page, fixture.products.zero.barcode);
        await scan(page, fixture.products.zero.barcode);
        await page.waitForFunction(() => document.getElementById('scan_status').textContent.includes('already added'));
        check(await page.locator('.receiving-line').count() === 1 && await page.inputValue('#received_qty') === '',
            'duplicate scan preserves the existing line and never infers quantity');
        await page.locator('#receiving_next').focus();
        await page.keyboard.press('Enter');
        check(await page.getByRole('heading', {name: 'Receive stock', exact: true}).isVisible(),
            'keyboard continues to quantities');
        await page.locator('#receiving_next').click();
        check((await page.locator('#entry_status').innerText()).includes('positive whole-number'),
            'blank bought quantity cannot reach review');
        await enterQuantities(page);
        await page.fill('#received_qty', '5');
        await page.fill('#cost_price', '');
        await page.fill('#supplier', 'Reviewed shopping store');
        await page.fill('#invoice_number', 'INV-REVIEW-' + token);
        await setLegacyLot(page, '#batch_number', 'BATCH-REVIEW-' + token);
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        check((await page.locator('#receiving_review').innerText()).includes('5 units')
            && /Cost: ₱5\.00 per \S+ \(saved\) · Batch total: ₱25\.00/.test(await page.locator('#receiving_review').innerText()),
            'review shows accepted quantities and the saved product cost');
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(before),
            'selection, quantities and review never write stock');
        await page.getByRole('button', {name: 'Edit line 1', exact: true}).click();
        check(await page.inputValue('#received_qty') === '5' && await page.inputValue('#supplier') === 'Reviewed shopping store',
            'edit and back preserve all draft values');
        await scan(page, 'UNKNOWN-' + token);
        await page.getByRole('heading', {name: 'Barcode not found'}).waitFor();
        await scan(page, fixture.products.ambiguous_a.barcode);
        await page.getByRole('heading', {name: 'Barcode needs review'}).waitFor();
        check(await page.inputValue('#product_id') === String(fixture.products.zero.product_id)
            && await page.inputValue('#received_qty') === '5', 'unknown and ambiguous scans preserve the draft');
        await page.goto(receivingPath);
        await page.fill('#product_search_scan', fixture.products.short.sku);
        check(await page.locator('.receiving-card').count() === 1, 'search filters active products by SKU');
        await scan(page, fixture.products.short.sku);
        await page.waitForFunction(id => document.getElementById('product_id')?.value === String(id), fixture.products.short.product_id);
        await enterQuantities(page);
        await enterQuantities(page);
        await page.fill('#received_qty', '1');
        await saveEntry(page);
        check((await page.locator('.message.success').innerText()).includes('1 accepted units'),
            'an Inventory Manager can receive directly without purchasing documents');

        console.log('CSRF and role boundaries');
        const receiptsBeforeCsrf = runFixture('--state', '--token', token).receipts.length;
        const csrfResponse = await context.request.post(receivingPath, {
            form: {
                csrf_token: 'invalid-token',
                product_id: fixture.products.zero.product_id,
                quantity_mode: 'units',
                received_qty: 1
            }
        });
        check(csrfResponse.status() === 403, 'a receiving submission with an invalid CSRF token is refused');
        check(runFixture('--state', '--token', token).receipts.length === receiptsBeforeCsrf,
            'the refused CSRF submission creates no receipt');

        const cashierContext = await browser.newContext({ baseURL });
        const cashierPage = await cashierContext.newPage();
        await login(cashierPage, fixture.staff.cashier);
        check(await cashierPage.locator('#appSidebar').getByRole('link', { name: 'Stock Receiving', exact: true }).count() === 0
            && await cashierPage.locator('#appSidebar').getByRole('link', { name: 'Receiving History', exact: true }).count() === 0,
            'Cashier navigation has no Stock Receiving or Receiving History destination');
        const cashierResponse = await cashierPage.goto(receivingPath);
        check(cashierResponse.status() === 403 || !cashierPage.url().includes(receivingPath),
            'a Cashier cannot open Stock Receiving');
        const cashierHistoryResponse = await cashierPage.goto(historyPath);
        check(cashierHistoryResponse.status() === 403 || !cashierPage.url().includes(historyPath),
            'a Cashier cannot open Receiving History');
        await cashierPage.goto('/components/auth/logout.php');
        await cashierContext.close();

        check(await page.locator('#emergency_reason').count() === 0,
            'the Inventory Manager has no emergency-receiving control');
        const adminContext = await browser.newContext({ baseURL });
        const adminPage = await adminContext.newPage();
        await login(adminPage, fixture.staff.admin);
        await adminPage.goto(receivingPath);
        check(await adminPage.locator('#emergency_reason').count() === 0
            && await adminPage.locator('.btn-submit').isDisabled(),
            'Administrator receiving view has no emergency bypass and cannot submit');
        await adminContext.close();

        console.log('Direct bought stock without purchasing history');
        await page.goto(receivingPath);
        await scan(page, fixture.products.direct.case_barcode);
        check(await eventually(page, id => document.getElementById('product_id')?.value === String(id),
            fixture.products.direct.product_id), 'a case barcode selects a product without purchasing history');
        check(await page.locator('[data-field="cost_price"]').inputValue() === '' && (await page.locator('[data-field="cost_hint"]').textContent()).includes('5.00'), 'blank receiving cost shows the current product fallback');
        await enterQuantities(page);
        await page.fill('#cost_price', '');
        await page.fill('#received_packages', '2');
        check((await page.locator('#package_conversion').innerText()).includes('Accepted: 48 units.')
            && (await page.locator('.receiving-product-pack').innerText()).includes('24'),
            'two saved cases display 48 units before saving');
        const duplicateForm = {
            csrf_token: await page.inputValue('input[name="csrf_token"]'),
            receiving_nonce: await page.inputValue('input[name="receiving_nonce"]'),
            product_id: fixture.products.direct.product_id, quantity_mode: 'packages',
            received_packages: '2', received_qty: '0'
        };
        await saveEntry(page);
        let state = runFixture('--state', '--token', token);
        let directProduct = state.products.find(item => item.sku === fixture.products.direct.sku);
        let directReceipt = state.receipts.find(item => item.sku === fixture.products.direct.sku);
        check(Number(directProduct.quantity_on_hand) === 56, '8 + two cases of 24 = 56 units');
        check(Number(directReceipt.cost_price) === 5 && directReceipt.supplier === null
            && directReceipt.invoice_number === null
            && Number(directProduct.cost_price) === 5
            && directProduct.preferred_supplier === 'Original preferred supplier',
            'missing optional details preserve cost and preferred supplier without purchasing links');
        check(state.purchase_history.filter(item => item.sku === fixture.products.direct.sku).length === 1,
            'omitted cost records the saved product cost in purchase history');
        check(await page.locator('.history-table').count() === 0,
            'entry workspace contains no embedded receiving history table');
        const successText = await page.locator('.message.success').innerText();
        check(successText.includes(fixture.products.direct.product_name)
            && successText.includes('Scan WF Manager') && successText.includes(directReceipt.received_at),
            'success identifies product, recording staff and time');
        await page.goto(historyPath + '?q=' + encodeURIComponent(fixture.products.direct.sku));
        const historyRow = page.locator('.receiving-history-container tbody tr').first();
        check((await historyRow.innerText()).includes('Scan WF Manager')
            && (await historyRow.innerText()).includes(directReceipt.received_at),
            'history identifies recording staff and time');
        await context.request.post(receivingPath, { form: duplicateForm });
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(state),
            'replaying the same form cannot record a second receipt');

        console.log('Supplied cost and damage');
        const costForm = await receivingForm(page, {
            product_id: fixture.products.direct.product_id, received_qty: '5', damaged_qty: '2',
            cost_price: '7.25', supplier: 'Shopping store', invoice_number: 'DIRECT-' + token,
            batch_number: 'DIRECT-BATCH-' + token, expiration_date: '2027-12-31'
        });
        const costResponse = await context.request.post(receivingPath, { form: costForm });
        const costBody = await costResponse.text();
        if (!costBody.includes('3 accepted units')) throw new Error('Cost/damage receipt failed: ' + (costBody.match(/<div class="message error">([\s\S]*?)<\/div>/)?.[1] || costResponse.status()));
        check((await costResponse.text()).includes('3 accepted units'), 'direct damage excludes two of five bought units');
        state = runFixture('--state', '--token', token);
        directProduct = state.products.find(item => item.sku === fixture.products.direct.sku);
        directReceipt = state.receipts.filter(item => item.sku === fixture.products.direct.sku).at(-1);
        const purchase = state.purchase_history.filter(item => item.sku === fixture.products.direct.sku).at(-1);
        const batch = state.product_batches.find(item => Number(item.receiving_id) === Number(directReceipt.receiving_id));
        const damage = state.inventory_adjustments.find(item => item.sku === fixture.products.direct.sku);
        check(Number(directProduct.quantity_on_hand) === 59 && Number(directProduct.cost_price) === 7.25
            && directProduct.preferred_supplier === 'Original preferred supplier'
            && directProduct.supplier === 'Original supplier', 'accepted units add to stock; cost updates without replacing supplier');
        check(Number(purchase.quantity_purchased) === 3 && Number(purchase.cost_price) === 7.25
            && Number(purchase.total_cost) === 21.75 && purchase.supplier === 'Shopping store',
            'supplied cost uses the displayed base-unit basis and retains purchase history');
        check(directReceipt.supplier === 'Shopping store' && directReceipt.invoice_number === 'DIRECT-' + token
            && Number(batch.remaining_quantity) === 3 && batch.expiration_date === '2027-12-31',
            'receipt and saleable batch retain shopping, receipt, batch and expiry details');
        check(Number(damage.adjustment_qty) === -2 && damage.status === 'cancelled'
            && Number(damage.reported_by) === fixture.staff.manager.user_id
            && damage.review_notes.includes('excluded from accepted stock'),
            'bought damage is attributable and closed without a pending deduction');
        check(state.stock_movements.filter(item => item.sku === fixture.products.direct.sku)
            .reduce((sum, item) => sum + Number(item.change_qty), 0) === 51,
            'movements account only for accepted units');

        console.log('Strict validation saves nothing');
        const invalidEntries = [
            { received_qty: '0' }, { received_qty: '-1' }, { received_qty: '1.5' },
            { received_qty: 'abc' }, { received_qty: '1e2' }, { received_qty: '2147483648' },
            { received_qty: '2147483640' },
            { quantity_mode: 'invalid' }, { damaged_qty: '-1' }, { damaged_qty: '1.5' },
            { damaged_qty: '2' }, { cost_price: '-1' }, { cost_price: 'oops' },
            { cost_price: '1.234' }, { expiration_date: '2027-02-30' },
            { supplier: 's'.repeat(151) }, { invoice_number: 'r'.repeat(101) },
            { discrepancy_qty: '1x' }, { discrepancy_type: 'invalid' },
            { product_id: fixture.products.inactive.product_id },
            { product_id: fixture.products.invalid_pack.product_id, quantity_mode: 'packages', received_packages: '2' },
            { quantity_mode: 'packages', received_packages: '0' },
            { quantity_mode: 'packages', received_packages: '1.5' },
            { received_qty: '2147483647', cost_price: '99999999.99' }
        ];
        const beforeInvalid = JSON.stringify(state);
        for (const invalid of invalidEntries) {
            const form = await receivingForm(page, { product_id: fixture.products.direct.product_id, ...invalid });
            const response = await context.request.post(receivingPath, { form });
            check((await response.text()).includes('message error'), 'invalid entry rejected: ' + JSON.stringify(invalid));
            check(JSON.stringify(runFixture('--state', '--token', token)) === beforeInvalid,
                'invalid entry rolls back every stock, cost, batch and history change');
        }
        await page.goto(receivingPath);
        await scan(page, fixture.products.direct.sku);
        await enterQuantities(page);
        await page.fill('#received_qty', 'bad quantity');
        await page.fill('#supplier', 'Keep entered store');
        await page.evaluate(() => {
            document.getElementById('receiving_form').noValidate = true;
            const expiry = document.getElementById('expiration_date');
            expiry.type = 'text';
            expiry.value = '2027-02-30';
        });
        await Promise.all([page.waitForNavigation(), page.evaluate(() => document.getElementById('receiving_form').submit())]);
        check(await page.inputValue('#received_qty') === 'bad quantity'
            && await page.inputValue('#supplier') === 'Keep entered store'
            && await page.inputValue('#expiration_date') === '2027-02-30'
            && await page.inputValue('#product_id') === String(fixture.products.direct.product_id),
            'validation errors preserve product, malformed quantity, invalid date and optional details');

        const failedPurchase = await receivingForm(page, {
            product_id: fixture.products.direct.product_id, received_qty: '3', cost_price: '8.50'
        });
        try {
            runFixture('--fail-purchase', '--token', token);
            const response = await context.request.post(receivingPath, { form: failedPurchase });
            check((await response.text()).includes('message error'), 'a late purchase-history DB failure reports a failed save');
            check(JSON.stringify(runFixture('--state', '--token', token)) === beforeInvalid,
                'late DB failure rolls back receipt, inventory, batches, movement and product cost together');
        } finally {
            runFixture('--allow-purchase', '--token', token);
        }

        console.log('Fiscal Period and Store write gates');
        const gatedForm = await receivingForm(page, { product_id: fixture.products.direct.product_id });
        try {
            runFixture('--close-period', '--token', token);
            const response = await context.request.post(receivingPath, { form: gatedForm });
            check((await response.text()).includes('Fiscal Period is closed'), 'a closed Fiscal Period blocks direct receiving');
        } finally {
            runFixture('--open-period', '--token', token);
        }
        const gate = spawn(phpBinary, [fixtureScript, '--hold-gate', '--token', token], { cwd: repoRoot, env:testEnv });
        try {
            await new Promise((resolve, reject) => {
                gate.stdout.once('data', resolve);
                gate.once('exit', code => reject(new Error('Gate fixture exited: ' + code)));
            });
            const response = await context.request.post(receivingPath, { form: gatedForm });
            check((await response.text()).includes('message error'), 'the locked Store write gate blocks direct receiving');
        } finally {
            gate.stdin.end('\n');
            await new Promise(resolve => gate.once('exit', resolve));
        }
        check(JSON.stringify(runFixture('--state', '--token', token)) === beforeInvalid,
            'Fiscal Period and Store rejection leave all receiving data unchanged');

        console.log('Direct HTTP workspace boundaries');
        for (const role of ['cashier', 'admin', 'super_admin']) {
            const deniedContext = await browser.newContext({ baseURL });
            const deniedPage = await deniedContext.newPage();
            await login(deniedPage, fixture.staff[role]);
            await deniedPage.goto('/components/auth/workspace.php');
            const csrf = await deniedPage.inputValue('input[name="csrf_token"]');
            const response = await deniedContext.request.post(receivingPath, {
                form: { ...gatedForm, csrf_token: csrf, emergency_reason: 'Must not bypass workspace policy' }
            });
            check(response.status() === 403, role + ' workspace cannot mutate receiving through HTTP');
            await response.text();
            if (role === 'admin') {
                await deniedContext.request.post('/components/auth/workspace.php', {
                    form: { csrf_token: csrf, workspace: 'inventory_manager' }
                });
                const privilegedForm = await receivingForm(deniedPage, {
                    product_id: fixture.products.direct.product_id, received_qty: '2'
                });
                const privilegedResponse = await deniedContext.request.post(receivingPath, { form: privilegedForm });
                check((await privilegedResponse.text()).includes('2 accepted units'),
                    'Administrator identity can receive only after entering Inventory Manager workspace');
            }
            await deniedPage.goto('/components/auth/logout.php');
            await deniedContext.close();
        }

        const concurrentPage = await context.newPage();
        const firstForm = await receivingForm(page, { product_id: fixture.products.direct.product_id, received_qty: '3' });
        const secondForm = await receivingForm(concurrentPage, { product_id: fixture.products.direct.product_id, received_qty: '4' });
        const simultaneous = await Promise.all([
            context.request.post(receivingPath, { form: firstForm }),
            context.request.post(receivingPath, { form: secondForm })
        ]);
        check((await simultaneous[0].text()).includes('3 accepted units')
            && (await simultaneous[1].text()).includes('4 accepted units'),
            'two distinct forms submitted together both record their quantities');
        check(Number(runFixture('--state', '--token', token).products.find(item => item.sku === fixture.products.direct.sku).quantity_on_hand) === 68,
            'distinct receipts add to existing stock rather than overwriting it');
        await concurrentPage.close();

        // Capture both device classes during the same browser verification pass.
        await page.goto(historyPath);
        check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            'receiving history stays inside the desktop viewport');
        await page.screenshot({ path: path.join(repoRoot, '.scratch', 'receiving-177-desktop.png'), fullPage: true });
        await page.setViewportSize({ width: 390, height: 844 });
        check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            'receiving history scrolls within the mobile viewport');
        await page.screenshot({ path: path.join(repoRoot, '.scratch', 'receiving-177-mobile.png'), fullPage: true });
        await page.setViewportSize({ width: 1280, height: 720 });

        console.log('Explicit submission and accepted-stock outcome');
        await page.goto(receivingPath);
        await scan(page, fixture.products.countable.case_barcode);
        check(await eventually(page, (productId) =>
            document.getElementById('product_id').value === String(productId), fixture.products.countable.product_id),
            'the PO product is selected by case barcode');
        check(await page.inputValue('#quantity_mode') === 'packages',
            'the submission path remains in Packages / cases mode');
        console.log('Newest scan outcome wins');
        let releaseDelayedLookup;
        const delayedLookup = new Promise((resolve) => { releaseDelayedLookup = resolve; });
        await page.route('**/product_code_lookup.php?code=*', async (route) => {
            if (route.request().url().includes(encodeURIComponent(fixture.products.zero.barcode))) {
                await delayedLookup;
            }
            await route.continue();
        });
        const delayedScan = scan(page, fixture.products.zero.barcode);
        await page.waitForTimeout(100);
        await scan(page, 'LATEST-UNKNOWN-' + token);
        await page.getByRole('heading', {name: 'Barcode not found'}).waitFor();
        releaseDelayedLookup();
        await delayedScan;
        await page.waitForTimeout(250);
        check(await page.inputValue('#product_id') === String(fixture.products.countable.product_id),
            'an older delayed match cannot replace the newer unknown result');
        await page.unroute('**/product_code_lookup.php?code=*');

        await enterQuantities(page);
        await page.fill('#received_packages', '2');
        await page.fill('#invoice_number', 'INV-' + token);
        await setLegacyLot(page, '#batch_number', 'BATCH-' + token);
        await page.fill('#expiration_date', '2027-12-31');
        await saveEntry(page);
        check((await page.locator('.message.success').innerText()).includes('12 accepted units'),
            'the controlled form reports only accepted units added');

        const finalState = runFixture('--state', '--token', token);
        const finalProduct = finalState.products.find((product) => product.sku === fixture.products.countable.sku);
        const receipt = finalState.receipts.filter((item) => item.sku === fixture.products.countable.sku).at(-1);
        check(Number(finalProduct.quantity_on_hand) === Number(fixture.products.countable.quantity_on_hand) + 12,
            'submission increments stock by accepted units only');
        check(receipt && Number(receipt.received_packages) === 2
            && Number(receipt.units_per_package_used) === 6
            && Number(receipt.received_qty) === 12 && Number(receipt.accepted_qty) === 12
            && Number(receipt.damaged_qty) === 0,
            'the receipt converts explicit packages and records accepted base units');
        check(receipt && receipt.invoice_number === 'INV-' + token
            && receipt.batch_number === 'BATCH-' + token
            && receipt.expiration_date === '2027-12-31',
            'the receipt retains reviewed invoice, batch and expiry details');
        check(historicalReceipt && JSON.stringify(finalState.receipts.find(item =>
            Number(item.receiving_id) === Number(historicalReceipt.receiving_id))) === JSON.stringify(historicalReceipt),
            'earlier receiving records retain their quantities, cost, staff and time');

        console.log('Reviewed mixed-product shopping trip');
        runFixture('--seed-guidance', '--token', token);
        await page.goto('/components/inventory_management/replenishment_queue.php');
        const packGuidance = page.locator('.queue-item').filter({ hasText: fixture.products.bulk_pack.sku });
        const unitGuidance = page.locator('.queue-item').filter({ hasText: fixture.products.bulk_units.sku });
        await packGuidance.locator('.queue-details').evaluateAll(details => details.forEach(item => { item.open = true; }));
        check(await packGuidance.getAttribute('data-on-hand') === '8'
            && await packGuidance.getAttribute('data-quantity') === '24'
            && await packGuidance.getAttribute('data-expected-sales') === '',
            'an incomplete forecast retains honest stock-rule guidance rounded to cases');
        check(await unitGuidance.getAttribute('data-quantity') === '7'
            && await unitGuidance.getAttribute('data-expected-sales') === '',
            'products without a usable forecast retain stock-rule guidance');
        check(await page.locator('main').getByRole('link', {name: 'Record bought stock', exact: true}).count() === 0,
            'recommendations do not execute receiving');
        await page.goto(receivingPath);
        const beforeTrip = runFixture('--state', '--token', token);
        await scan(page, fixture.products.bulk_units.sku);
        await enterQuantities(page);
        await page.fill('#received_qty', '5');
        await page.fill('#cost_price', '7.25');
        await setLegacyLot(page, '#batch_number', 'SHOP-UNITS-' + token);
        await page.fill('#expiration_date', '2028-12-31');
        await page.fill('#supplier', 'Shopping trip store');
        await page.fill('#invoice_number', 'SHOP-' + token);
        await selectProducts(page);
        await scan(page, fixture.products.bulk_pack.case_barcode);
        check(await page.locator('.receiving-line').count() === 2, 'keyboard scan adds a second product line');
        check(await eventually(page, id => document.getElementById('product_id_1').value === String(id),
            fixture.products.bulk_pack.product_id), 'case lookup selects the active second line without replacing the first');
        await enterQuantities(page);
        await page.fill('#received_packages_1', '2');
        check((await page.locator('#package_conversion_1').innerText()).includes('Accepted: 48 units.')
            && (await page.locator('#package_conversion').innerText()).includes('Accepted: 5 units.'),
            'every line displays its pack basis and actual accepted units before saving');
        check(await page.locator('.receiving-line').nth(1).locator('[data-field="product_id"]').inputValue()
            === String(fixture.products.bulk_pack.product_id), 'cloned line labels remain associated with their fields');
        await scan(page, fixture.products.bulk_units.barcode);
        check(await eventually(page, () => document.getElementById('scan_status').textContent.includes('already added'))
            && await page.inputValue('#product_id_1') === String(fixture.products.bulk_pack.product_id)
            && await page.inputValue('#received_packages_1') === '2',
            'scanning an existing product explains duplicates and preserves both reviewed lines');
        const reviewedDelivery = async () => {
            await page.locator('#receiving_next').click();
            await page.locator('#receiving_review').waitFor({state: 'visible'});
            return page.locator('#receiving_form').evaluate(form => JSON.stringify(Array.from(new FormData(form))
                .filter(([name]) => !['csrf_token', 'receiving_nonce'].includes(name))));
        };
        const original = await reviewedDelivery();
        for (const kind of ['receiving', 'posting', 'capture']) {
            const release = await holdStoreLock(database, kind, testEnv);
            try {
                await saveEntry(page);
                const notice = page.locator('.message.error [role="alert"]');
                const expected = kind === 'capture' ? /paused.*backup/i : /Store is busy\. Nothing was saved\. Try again/i;
                check(await notice.isVisible() && expected.test(await notice.innerText()),
                    kind + ' shows the correct refusal before release');
            } finally {
                await release();
            }
            await page.waitForFunction(() => !window.RetailMindUI.backupStatus.isPaused());
            check(await reviewedDelivery() === original, kind + ' keeps every delivery field and operation token');
            check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(beforeTrip),
                kind + ' never replays the save after release');
        }
        await saveEntry(page, true);
        const tripState = runFixture('--state', '--token', token);
        const tripReceipts = tripState.receipts.filter(item => item.invoice_number === 'SHOP-' + token);
        const tripSuccess = await page.locator('.message.success').innerText();
        check(tripSuccess.includes(fixture.products.bulk_units.product_name) && tripSuccess.includes('5 accepted units')
            && tripSuccess.includes(fixture.products.bulk_pack.product_name) && tripSuccess.includes('48 accepted units'),
            'one success summary identifies every product and actual accepted quantity');
        check(tripState.receipts.length === beforeTrip.receipts.length + 2 && tripReceipts.length === 2,
            'ordinary repeated clicks record one two-line shopping entry');
        check(tripReceipts[0].group_id && tripReceipts[0].group_id === tripReceipts[1].group_id,
            'multi-product shopping lines persist a shared atomic group ID');
        check(tripState.receiving_groups.filter(g => Number(g.group_id) === Number(tripReceipts[0].group_id)).length === 1,
            'shopping trip persists exactly one stock receiving group');
        check(Number(tripState.products.find(item => item.sku === fixture.products.bulk_pack.sku).quantity_on_hand) === 56
            && Number(tripState.products.find(item => item.sku === fixture.products.bulk_units.sku).quantity_on_hand) === 13,
            'mixed unit/package lines add accepted units; eight plus two cases of 24 is 56');
        check(tripReceipts.every(item => item.supplier === 'Shopping trip store'
            && Number(item.received_by) === fixture.staff.manager.user_id)
            && Number(tripReceipts.find(item => item.sku === fixture.products.bulk_pack.sku).units_per_package_used) === 24,
            'shared shopping details, staff attribution and saved pack size persist on each receiving line');
        check(Number(tripReceipts.find(item => item.sku === fixture.products.bulk_pack.sku).cost_price) === 5
            && tripState.products.filter(item => [fixture.products.bulk_units.sku, fixture.products.bulk_pack.sku].includes(item.sku))
                .every(item => item.preferred_supplier === 'Original preferred supplier'),
            'mixed optional costs use the saved cost and preserve preferred suppliers');
        const unitBatch = tripState.product_batches.find(item => item.batch_number === 'SHOP-UNITS-' + token);
        const unitPurchase = tripState.purchase_history.filter(item => item.sku === fixture.products.bulk_units.sku).at(-1);
        check(Number(unitBatch.remaining_quantity) === 5 && unitBatch.expiration_date === '2028-12-31'
            && Number(unitPurchase.quantity_purchased) === 5 && Number(unitPurchase.cost_price) === 7.25
            && Number(unitPurchase.total_cost) === 36.25 && tripReceipts.every(item => item.received_at),
            'bulk receiving preserves accepted batch quantities, expiry, per-unit costs and recording time');
        check(JSON.stringify(tripState.forecasts) === JSON.stringify(beforeTrip.forecasts)
            && JSON.stringify(tripState.forecast_jobs) === JSON.stringify(beforeTrip.forecast_jobs),
            'bulk receiving preserves saved forecasts and starts no generation or retraining jobs');
        check(Number(tripState.recommendations.find(item => item.sku === fixture.products.bulk_pack.sku).recommended_quantity) === 0
            && Number(tripState.recommendations.find(item => item.sku === fixture.products.bulk_units.sku).recommended_quantity) === 0,
            'committed stock updates forecast-backed and stock-rule buying guidance');
        await dismissBlockingDialog(page);
        await page.locator('.sidebar').getByRole('link', {name: 'Replenishment Recommendations', exact: true}).click();
        await page.waitForURL('**/inventory_management/replenishment_queue.php');
        await packGuidance.locator('.queue-details').evaluateAll(details => details.forEach(item => { item.open = true; }));
        check(await packGuidance.getAttribute('data-on-hand') === '56'
            && await packGuidance.getAttribute('data-quantity') === '0',
            'received stock refreshes case-product guidance without another buying suggestion');
        check(await unitGuidance.getAttribute('data-on-hand') === '13'
            && await unitGuidance.getAttribute('data-quantity') === '0',
            'stock rules reflect the actual accepted quantity');
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(tripState),
            'reviewing refreshed recommendations changes no inventory, purchasing or forecast records');
        await page.screenshot({ path: path.join(repoRoot, '.scratch', 'receiving180-guidance-desktop.png') });
        await page.setViewportSize({ width: 390, height: 844 });
        check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
            'guidance and daily-path actions fit the mobile viewport');
        await page.screenshot({ path: path.join(repoRoot, '.scratch', 'receiving180-guidance-mobile.png') });
        await page.setViewportSize({ width: 1280, height: 720 });

        await page.goto(historyPath);
        const tripRow = page.locator('.receiving-history-container tbody tr').filter({hasText: 'SHOP-' + token});
        const entryLink = tripRow.getByRole('link');
        await entryLink.focus();
        await page.keyboard.press('Enter');
        await page.waitForURL(url => url.searchParams.has('entry'));
        const detailText = await page.locator('main').innerText();
        check(detailText.includes('Shopping trip store')
            && detailText.includes('SHOP-' + token)
            && detailText.includes('Scan WF Manager')
            && detailText.includes('48 units')
            && detailText.includes('2 packages × 24')
            && detailText.includes('SHOP-UNITS-' + token)
            && detailText.includes('2028-12-31')
            && detailText.includes('₱5.00'),
            'receiving history inspects store, receipt, staff, pack conversion, batch, expiry, and saved cost');
        const receiptReference = page.locator('.history-entry-summary dd').nth(2);
        await receiptReference.evaluate(el => { el.textContent = 'X'.repeat(100); });
        for (const width of [320, 375, 1280]) {
            await page.setViewportSize({ width, height: 844 });
            check(await page.getByRole('link', {name:'Back to History'}).evaluate(link => {
                const bounds = link.getBoundingClientRect();
                return bounds.left >= 0 && bounds.right <= innerWidth
                    && document.documentElement.scrollWidth <= innerWidth;
            }), 'long receipt reference keeps history navigation inside the viewport at ' + width + 'px');
        }
        await Promise.all([
            page.waitForURL(url => !url.searchParams.has('entry')),
            page.getByRole('link', {name:'Back to History'}).click()
        ]);
        await page.fill('#history_search', 'SHOP-' + token);
        await Promise.all([page.waitForURL(url => url.searchParams.get('q') === 'SHOP-' + token), page.locator('#history_search').press('Enter')]);
        check(await tripRow.isVisible(), 'matching entry remains visible when filtering history');
        await page.fill('#history_search', 'NONEXISTENT_QUERY_' + token);
        await Promise.all([page.waitForURL(url => url.searchParams.get('q') === 'NONEXISTENT_QUERY_' + token), page.locator('#history_search').press('Enter')]);
        check(!await tripRow.isVisible() && await page.getByRole('heading', { name: 'No matching receipts' }).isVisible(),
            'non-matching search explains the empty result');
        await page.getByRole('link', { name: 'Clear search' }).click();

        const oversightContext = await browser.newContext({ baseURL });
        const oversightPage = await oversightContext.newPage();
        await login(oversightPage, fixture.staff.admin);
        await oversightPage.goto('/components/auth/workspace.php');
        await oversightContext.request.post('/components/auth/workspace.php', {
            form: {csrf_token: await oversightPage.inputValue('input[name="csrf_token"]'), workspace: 'admin'}
        });
        await oversightPage.goto('/components/inventory_management/replenishment_queue.php');
        check(await oversightPage.locator('.queue-item').filter({ hasText: fixture.products.bulk_pack.sku }).getAttribute('data-on-hand') === '56'
            && await oversightPage.locator('main').getByRole('link', { name: 'Record bought stock', exact: true }).count() === 0,
            'Administrator sees refreshed guidance without an inventory execution action');
        await oversightPage.goto(historyPath);
        await Promise.all([
            oversightPage.waitForURL(url => url.searchParams.has('entry')),
            oversightPage.locator('.receiving-history-container tbody tr').filter({hasText: 'SHOP-' + token}).getByRole('link').click()
        ]);
        const oversightText = await oversightPage.locator('main').innerText();
        check(oversightText.includes('SHOP-' + token)
            && oversightText.includes('Shopping trip store')
            && await oversightPage.locator('.btn-submit').count() === 0
            && await oversightPage.locator('main').getByRole('link', { name: 'Record bought stock', exact: true }).count() === 0,
            'Administrator retains read-only oversight of direct bulk receiving history');
        await oversightContext.close();

        console.log('Add/remove and empty shopping entries');
        await page.goto(receivingPath);
        await scan(page, fixture.products.bulk_units.sku);
        await enterQuantities(page);
        await page.fill('#received_qty', '7');
        await selectProducts(page);
        await scan(page, fixture.products.bulk_units.sku);
        await page.waitForFunction(() => document.getElementById('scan_status').textContent.includes('already added'));
        check(await page.locator('.receiving-line').count() === 1,
            'duplicate scan focuses the existing line without adding another');
        await scan(page, fixture.products.bulk_pack.sku);
        await page.locator('.receiving-line').nth(1).getByRole('button', { name: /^Remove / }).click();
        check(await page.locator('.receiving-line').count() === 1 && await page.inputValue('#received_qty') === '7',
            'removing a line preserves the other entered product and quantity');
        page.once('dialog', dialog => dialog.accept());
        await page.locator('.remove-receiving-line').click();
        await page.locator('#receiving_next').click();
        check((await page.locator('#entry_status').innerText()).includes('Add at least one product'),
            'empty shopping entries show a correction message');
        await scan(page, fixture.products.zero.barcode);
        await page.waitForFunction(() => document.querySelectorAll('.receiving-line').length === 1);
        check(await page.inputValue('#received_qty') === '', 'scanning after removal starts an empty bought quantity');

        console.log('Later-line validation retains the complete entry');
        await page.goto(receivingPath);
        await scan(page, fixture.products.bulk_units.sku);
        await enterQuantities(page);
        await page.fill('#received_qty', '7');
        await page.fill('#cost_price', '11.25');
        await setLegacyLot(page, '#batch_number', 'RETAIN-FIRST-' + token);
        await page.fill('#expiration_date', '2029-01-31');
        await page.fill('#supplier', 'Retain trip store');
        await page.fill('#invoice_number', 'RETAIN-' + token);
        await selectProducts(page);
        await scan(page, fixture.products.bulk_pack.sku);
        await enterQuantities(page);
        await page.selectOption('#quantity_mode_1', 'packages');
        await enterQuantities(page);
        await page.fill('#received_packages_1', '1.5');
        await setLegacyLot(page, '#batch_number_1', 'RETAIN-SECOND-' + token);
        await page.evaluate(() => document.getElementById('receiving_form').noValidate = true);
        await Promise.all([page.waitForNavigation(), page.evaluate(() => document.getElementById('receiving_form').submit())]);
        check((await page.locator('.message.error').innerText()).includes('Line 2')
            && await page.inputValue('#received_packages_1') === '1.5'
            && await page.inputValue('#received_qty') === '7'
            && await page.inputValue('#cost_price') === '11.25'
            && await page.inputValue('#batch_number_1') === 'RETAIN-SECOND-' + token
            && await page.inputValue('#supplier') === 'Retain trip store'
            && await page.inputValue('#invoice_number') === 'RETAIN-' + token,
            'invalid later line identifies the line and retains all lines and shared optional details');
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(tripState),
            'invalid later line rolls back earlier inventory, batch, cost, damage, history and movement writes');
        const guidancePage = await context.newPage();
        await guidancePage.goto('/components/inventory_management/replenishment_queue.php');
        check(await guidancePage.locator('.queue-item').filter({ hasText: fixture.products.bulk_pack.sku }).getAttribute('data-on-hand') === '56',
            'failed receiving leaves visible guidance at committed stock');
        await guidancePage.close();

        console.log('Later-line database failure rolls back the entire entry');
        await dismissBlockingDialog(page);
        await enterQuantities(page);
        await page.fill('#received_packages_1', '2');
        await page.fill('#cost_price_1', '3.25');
        const invalidControls = await page.evaluate(() => Array.from(document.getElementById('receiving_form').elements)
            .filter(field => field.willValidate && !field.validity.valid)
            .map(field => ({ name: field.name, value: field.value, message: field.validationMessage })));
        if (invalidControls.length) throw new Error('Corrected shopping form remains invalid: ' + JSON.stringify(invalidControls));
        try {
            runFixture('--fail-purchase', '--purchase-product', 'bulk_pack', '--token', token);
            await saveEntry(page);
            check(await page.locator('.message.error').count() === 1
                && await page.inputValue('#received_qty') === '7' && await page.inputValue('#received_packages_1') === '2'
                && await page.inputValue('#cost_price_1') === '3.25', 'later DB failure retains both reviewed lines for correction');
            check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(tripState),
                'later persistence failure rolls back all earlier cost, damage, batch, history, movement and inventory effects');
        } finally {
            runFixture('--allow-purchase', '--token', token);
        }

        const validFirst = { product_id: fixture.products.bulk_units.product_id, received_qty: '4', cost_price: '8.50', damaged_qty: '1', batch_number: 'ROLLBACK' };
        for (const invalidSecond of [
            { product_id: fixture.products.bulk_units.product_id, received_qty: '2' },
            { product_id: fixture.products.bulk_pack.product_id, received_qty: 'malformed' },
            { product_id: fixture.products.bulk_pack.product_id, received_qty: '1.5' },
            { product_id: fixture.products.inactive.product_id, received_qty: '2' },
            { product_id: fixture.products.invalid_pack.product_id, quantity_mode: 'packages', received_packages: '1' }
        ]) {
            const invalidForm = await shoppingForm(page, [validFirst, invalidSecond], { supplier: 'Keep shopping details' });
            const response = await context.request.post(receivingPath, { form: invalidForm });
            check((await response.text()).includes('message error'), 'invalid shopping line refused: ' + JSON.stringify(invalidSecond));
            check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(tripState),
                'invalid shopping entry saves nothing');
        }
        const emptyForm = await shoppingForm(page, []);
        check((await (await context.request.post(receivingPath, { form: emptyForm })).text()).includes('Add at least one product line'),
            'direct HTTP cannot save an empty shopping entry');

        console.log('Overlapping shopping receipts across independent HTTP servers');
        const secondPort = await freePort();
        const secondURL = 'http://127.0.0.1:' + secondPort;
        secondServer = spawn(phpBinary, ['-S', '127.0.0.1:' + secondPort, '-t', path.join(repoRoot, 'src', 'frontend')], {
            env:testEnv, cwd: repoRoot, stdio: ['ignore', 'ignore', 'pipe']
        });
        secondServer.stderr.resume();
        await waitForHttp(secondURL + '/?login=1');
        const concurrentContext = await browser.newContext({ baseURL: secondURL });
        const concurrentPage2 = await concurrentContext.newPage();
        await login(concurrentPage2, fixture.staff.manager_two);
        const firstTrip = await shoppingForm(page, [
            { product_id: fixture.products.bulk_units.product_id, received_qty: '3', cost_price: '8.50' },
            { product_id: fixture.products.bulk_pack.product_id, received_qty: '4' }
        ], { invoice_number: 'CONCURRENT-A-' + token });
        const reverseTrip = await shoppingForm(concurrentPage2, [
            { product_id: fixture.products.bulk_pack.product_id, received_qty: '5' },
            { product_id: fixture.products.bulk_units.product_id, received_qty: '2', cost_price: '8.50' }
        ], { invoice_number: 'CONCURRENT-B-' + token });
        try {
            runFixture('--delay-purchase', '--purchase-product', 'bulk_units', '--token', token);
            const responses = await Promise.all([
                context.request.post(receivingPath, { form: firstTrip }),
                concurrentContext.request.post(receivingPath, { form: reverseTrip })
            ]);
            const receipts = await Promise.all(responses.map(response => response.text()));
            const busy = receipts.findIndex(body => body.includes('The Store is busy. Nothing was saved.'));
            check(busy >= 0 && receipts[1 - busy].includes('Receiving entry saved'),
                'one overlapping receipt is refused while the other saves');
            if (busy >= 0) {
                const retry = await [context, concurrentContext][busy].request.post(receivingPath, {form: [firstTrip, reverseTrip][busy]});
                check((await retry.text()).includes('Receiving entry saved'), 'manual retry saves the refused receipt');
            }
        } finally {
            runFixture('--allow-purchase', '--token', token);
        }
        const concurrentState = runFixture('--state', '--token', token);
        check(Number(concurrentState.products.find(item => item.sku === fixture.products.bulk_units.sku).quantity_on_hand) === 18
            && Number(concurrentState.products.find(item => item.sku === fixture.products.bulk_pack.sku).quantity_on_hand) === 65,
            'the original save and manual retry each contribute to current stock once');
        await context.request.post(receivingPath, { form: firstTrip });
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(concurrentState),
            'replaying a multi-line shopping entry records no additional lines');
        await page.goto(historyPath);
        const ownHistory = await page.locator('.receiving-history-container').innerText();
        check(ownHistory.includes('CONCURRENT-A-' + token) && !ownHistory.includes('CONCURRENT-B-' + token),
            'Inventory Manager receiving history remains scoped to their own receipts');
        await concurrentContext.close();

        await page.goto(receivingPath);
        await scan(page, fixture.products.bulk_units.sku);
        await enterQuantities(page);
        await page.fill('#received_qty', '5');
        await selectProducts(page);
        await scan(page, fixture.products.bulk_pack.sku);
        await enterQuantities(page);
        await page.selectOption('#quantity_mode_1', 'packages');
        await enterQuantities(page);
        await page.fill('#received_packages_1', '2');
        require('node:fs').mkdirSync(path.join(repoRoot, '.impeccable', 'review'), {recursive:true});
        await page.evaluate(() => window.scrollTo({top:0, left:0, behavior:'instant'}));
        await page.screenshot({ path: path.join(repoRoot, '.impeccable', 'review', 'desktop.png'), fullPage: true });
        await page.setViewportSize({ width: 390, height: 844 });
        check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
            'multi-line entry fits the mobile viewport');
        require('node:fs').mkdirSync(path.join(repoRoot, '.impeccable', 'review'), {recursive:true});
        await page.evaluate(() => window.scrollTo({top:0, left:0, behavior:'instant'}));
        await page.screenshot({ path: path.join(repoRoot, '.impeccable', 'review', 'mobile.png'), fullPage: true });
        await page.locator('#receiving_next').click();
        await page.locator('#receiving_review').waitFor({state:'visible'});
        check(await page.locator('.btn-submit').isVisible() && !await page.locator('#supplier').isVisible()
            && (await page.locator('#receiving_review').innerText()).includes('48 units'),
            'only review exposes final save and summarizes saved case conversion');
        for (const [name, width, height] of [['mobile', 390, 844], ['desktop', 1280, 720]]) {
            await page.setViewportSize({width, height});
            check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), name + ' review has no page overflow');
            await page.evaluate(() => window.scrollTo({top:0, left:0, behavior:'instant'}));
            await page.screenshot({animations:'disabled', path: path.join(repoRoot, '.impeccable', 'review', 'review-' + name + '.png'), fullPage:true});
        }
        await selectProducts(page);
        for (const [name, width, height] of [['desktop', 1280, 720], ['mobile', 390, 844]]) {
            await page.setViewportSize({width, height});
            check(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), name + ' selection has no page overflow');
            await page.evaluate(() => window.scrollTo({top:0, left:0, behavior:'instant'}));
            await page.screenshot({animations:'disabled', path: path.join(repoRoot, '.impeccable', 'review', 'selection-' + name + '.png'), fullPage:true});
        }

        await reviewedDelivery();
        await page.route('**/stock_receiving.php', route => route.abort(), {times: 1});
        await page.locator('.btn-submit').click();
        await page.getByRole('alert').filter({hasText: 'Check Receiving History before trying again'}).waitFor();
        check(await page.locator('.btn-submit').isDisabled(), 'an interrupted save never invites an unverified retry');

        console.log('Received goods through the shared Cashier checkout boundary');
        runFixture('--checkout-setup', '--token', token);
        const checkoutContext = await browser.newContext({baseURL: secondURL});
        const checkoutPage = await checkoutContext.newPage();
        await login(checkoutPage, fixture.staff.cashier);
        const posPath = '/components/cashier/pos.php';
        await checkoutPage.goto(posPath);
        const checkoutCsrf = await checkoutPage.inputValue('#checkout-form input[name="csrf_token"]');
        const payment = (product, quantity) => ({csrf_token: checkoutCsrf,
            cart: JSON.stringify([{product_id: product.product_id, qty: quantity}]), payment_method: 'cash', cash_received: '1000'});
        const quote = async fields => checkoutContext.request.post(posPath, {form: {...fields, action: 'review_quote'}});
        const pay = async (fields, token) => checkoutContext.request.post(posPath, {form: {...fields, action: 'checkout',
            quote_token: token, checkout_attempt: require('node:crypto').randomBytes(16).toString('hex')}});
        const zeroFields = payment(fixture.products.zero, 1);
        const damagedForm = await receivingForm(page, {product_id: fixture.products.zero.product_id,
            received_qty: '4', damaged_qty: '4', cost_price: '6.50'});
        await context.request.post(receivingPath, {form: damagedForm});
        let saleState = runFixture('--state', '--token', token);
        check(Number(saleState.products.find(item => item.sku === fixture.products.zero.sku).quantity_on_hand) === 0
            && saleState.product_batches.every(item => item.sku !== fixture.products.zero.sku)
            && saleState.inventory_adjustments.filter(item => item.sku === fixture.products.zero.sku)
                .every(item => item.status === 'cancelled'), 'fully damaged bought goods add no stock or saleable batch and leave no later deduction');
        check((await quote(zeroFields)).status() === 409, 'damaged-only receiving cannot be sold');
        const expiredForm = await receivingForm(page, {product_id: fixture.products.zero.product_id,
            received_qty: '4', expiration_date: '2020-01-01'});
        await context.request.post(receivingPath, {form: expiredForm});
        check((await quote(zeroFields)).status() === 409, 'expired received goods cannot be sold as usable stock');
        const freshForm = await receivingForm(page, {product_id: fixture.products.zero.product_id,
            received_qty: '3', expiration_date: '2030-12-31', cost_price: '5.00'});
        await context.request.post(receivingPath, {form: freshForm});
        const freshQuote = await (await quote(zeroFields)).json();
        const staleQuote = await (await quote(zeroFields)).json();
        check(Boolean(freshQuote.token), 'accepted nonexpired receiving is saleable by a Cashier with an open shift');
        const sold = await pay(zeroFields, freshQuote.token);
        check(sold.url().includes('checkout=complete'), 'received goods complete shared checkout');
        saleState = runFixture('--state', '--token', token);
        const freshReceipt = saleState.receipts.filter(item => item.sku === fixture.products.zero.sku).at(-1);
        check(Number(saleState.products.find(item => item.sku === fixture.products.zero.sku).quantity_on_hand) === 6
            && Number(saleState.product_batches.find(item => Number(item.receiving_id) === Number(freshReceipt.receiving_id)).remaining_quantity) === 2,
            'checkout deducts accepted nonexpired batch and shared inventory exactly once');
        await pay(zeroFields, staleQuote.token);
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(saleState),
            'stale checkout cannot deduct from a changed received batch');
        check((await quote(payment(fixture.products.zero, 3))).status() === 409,
            'checkout cannot oversell the remaining nonexpired units');

        const overlapForm = await receivingForm(page, {product_id: fixture.products.zero.product_id,
            received_qty: '3', cost_price: '5.00', expiration_date: '2030-12-31'});
        const overlapQuote = await (await quote(zeroFields)).json();
        try {
            runFixture('--delay-purchase', '--purchase-product', 'zero', '--token', token);
            const receiving = context.request.post(receivingPath, {form: overlapForm});
            await new Promise(resolve => setTimeout(resolve, 100));
            const results = await Promise.all([receiving, pay(zeroFields, overlapQuote.token)]);
            check((await results[0].text()).includes('Receiving entry saved'), 'overlapping receiving commits the whole entry');
            const afterOverlap = runFixture('--state', '--token', token);
            const stock = Number(afterOverlap.products.find(item => item.sku === fixture.products.zero.sku).quantity_on_hand);
            check(stock === (results[1].url().includes('checkout=complete') ? 8 : 9),
                'overlapping checkout preserves committed additions and deducts only a completed sale');
            if (!results[1].url().includes('checkout=complete')) {
                const retryQuote = await (await quote(zeroFields)).json();
                check((await pay(zeroFields, retryQuote.token)).url().includes('checkout=complete'),
                    'checkout succeeds after reviewing stock committed by overlapping receiving');
            }
            check(Number(runFixture('--state', '--token', token).products.find(item => item.sku === fixture.products.zero.sku).quantity_on_hand) === 8,
                'receiving plus checkout finishes at prior stock plus three minus one');
        } finally {
            runFixture('--allow-purchase', '--token', token);
        }

        console.log('Sales refresh guidance and Stock Issue control deducts once');
        const packFields = payment(fixture.products.bulk_pack, 48);
        const packQuote = await (await quote(packFields)).json();
        check((await pay(packFields, packQuote.token)).url().includes('checkout=complete'),
            'Cashier can sell mixed-trip case stock through authorized checkout');
        const afterSale = runFixture('--state', '--token', token);
        check(Number(afterSale.products.find(item => item.sku === fixture.products.bulk_pack.sku).quantity_on_hand) === 17
            && afterSale.product_batches.filter(item => item.sku === fixture.products.bulk_pack.sku)
                .reduce((sum, item) => sum + Number(item.remaining_quantity), 0) === 17,
            'case-stock sale reduces shared inventory and received batches by 48');
        await page.goto('/components/inventory_management/inventory_overview.php');
        await page.locator('[data-overview-view="all"]').click();
        check((await page.locator('[data-overview-product-row]').filter({hasText: fixture.products.bulk_pack.sku}).innerText()).includes('17'),
            'Stock Overview reloads committed stock after Cashier sale');
        await page.goto('/components/inventory_management/replenishment_queue.php');
        const soldGuidance = page.locator('.queue-item').filter({hasText: fixture.products.bulk_pack.sku});
        check(await soldGuidance.getAttribute('data-on-hand') === '17' && await soldGuidance.getAttribute('data-quantity') === '0',
            'normal navigation refreshes case-rounded buying guidance after sale');

        const reportPath = '/components/cashier/stock_issues.php';
        await checkoutPage.goto(reportPath);
        const report = await checkoutContext.request.post(reportPath, {form: {
            csrf_token: await checkoutPage.inputValue('#stock-issue-form input[name="csrf_token"]'),
            product_id: String(fixture.products.bulk_pack.product_id), category: 'damaged', quantity: '2',
            explanation: 'Shelf damage discovered after receiving ' + token
        }});
        check((await report.text()).includes('submitted for review'), 'Cashier reports a separate shelf Stock Issue');
        const reported = runFixture('--state', '--token', token);
        const pendingIssue = reported.inventory_adjustments.find(item => item.sku === fixture.products.bulk_pack.sku && item.status === 'pending');
        check(JSON.stringify(reported.products) === JSON.stringify(afterSale.products)
            && JSON.stringify(reported.product_batches) === JSON.stringify(afterSale.product_batches),
            'Stock Issue reporting alone changes neither stock nor batches');
        await page.goto('/components/inventory_management/stock_issues.php?detail=' + pendingIssue.adjustment_id);
        const review = await page.locator('.review-form').evaluate(form => Object.fromEntries(new FormData(form)));
        Object.assign(review, {action: 'approve', review_notes: 'Confirmed shelf damage'});
        check((await (await context.request.post('/components/inventory_management/stock_issues.php', {form: review})).text()).includes('approved. Inventory deducted'),
            'Inventory Manager approves the reported Stock Issue');
        const approved = runFixture('--state', '--token', token);
        check(Number(approved.products.find(item => item.sku === fixture.products.bulk_pack.sku).quantity_on_hand) === 15,
            'approval deducts only the two separately reported shelf units');
        await context.request.post('/components/inventory_management/stock_issues.php', {form: review});
        check(JSON.stringify(runFixture('--state', '--token', token)) === JSON.stringify(approved),
            'replayed approval cannot deduct the Stock Issue twice');
        const boughtDamage = approved.inventory_adjustments.find(item => item.sku === fixture.products.bulk_units.sku && item.status === 'cancelled');
        await context.request.post('/components/inventory_management/stock_issues.php', {form: {...review, adjustment_id: String(boughtDamage?.adjustment_id)}});
        const afterIssues = runFixture('--state', '--token', token);
        check(JSON.stringify(afterIssues) === JSON.stringify(approved), 'excluded bought damage cannot be approved for a second deduction');
        check(JSON.stringify(afterIssues.forecasts) === JSON.stringify(beforeTrip.forecasts)
            && JSON.stringify(afterIssues.forecast_jobs) === JSON.stringify(beforeTrip.forecast_jobs),
            'connected stock workflow never changes saved forecasts or enqueues forecasting jobs');
        await checkoutContext.close();

        await context.close();
        if (failures.length) {
            throw new Error(failures.join('\n'));
        }
        console.log('Stock receiving scan browser workflow: passed');
    } finally {
        if (browser) await browser.close().catch(() => {});
        if (server) server.kill();
        if (secondServer) secondServer.kill();
        if (fixture) runFixture('--cleanup', '--token', token);
        databaseFixture('cleanup');
    }
}

main().catch((error) => {
    console.error(error.stack || error);
    process.exit(1);
});
