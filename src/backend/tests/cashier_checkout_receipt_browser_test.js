const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const os = require('node:os');
const net = require('node:net');
const {randomBytes} = require('node:crypto');
const {spawn, spawnSync} = require('node:child_process');
const {chromium} = require('playwright');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Cashier checkout receipt: skipped (RUN_DB_TESTS=1 and disposable MySQL required)');
    process.exit(0);
}
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const php = process.env.PHP_BINARY || 'php';
const output = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-checkout-receipt-'));
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(output, 'recovery')};
const fixture = action => {
    const result = spawnSync(php, [path.join(__dirname, 'support/theme_fixture.php'), action, database], {encoding: 'utf8', env});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return JSON.parse(result.stdout || 'null');
};

(async () => {
    let server, browser, created = false;
    try {
        const data = fixture('create');
        created = true;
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
        }
        browser = await chromium.launch({headless: true});
        const page = await browser.newPage({serviceWorkers: 'block'});
        await page.addInitScript(() => { window.printCalls = 0; window.print = () => window.printCalls++; });
        page.setDefaultTimeout(5000);
        await page.route('https://**/*', route => route.fulfill({body: ''}));
        const login = await page.goto(origin + '/?login=1');
        assert.equal(login.status(), 200, logs + await page.locator('body').innerText());
        await page.locator('#landing-login-username').fill('theme_cashier');
        await page.locator('#landing-login-password').fill(data.password);
        await Promise.all([page.waitForURL(url => !url.search.includes('login=1')), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        await page.goto(origin + '/components/cashier/pos.php');
        await page.locator('#sku-input').fill('THEME-BARCODE');
        await page.locator('#add-code-btn').click();
        const holdResponse = page.waitForResponse(response => response.url().includes('/held_sales.php')
            && response.request().postDataJSON()?.action === 'hold');
        await page.locator('#hold-sale-btn').click();
        const held = await (await holdResponse).json();
        assert.equal(held.success, true);
        const resume = page.locator(`[data-resume-held-sale="${held.id}"]`);
        await resume.waitFor();
        const heldCount = Number(await page.locator('#held-count').innerText());
        await resume.click();
        await page.waitForFunction(id => document.querySelector('#held-sale-id-input').value === String(id), held.id);
        assert.equal(await resume.count(), 0, 'Resumed cart leaves the held list');
        assert.equal(Number(await page.locator('#held-count').innerText()), heldCount - 1);
        assert.equal(await page.locator('#cart-item-count').innerText(), '1');
        await page.reload();
        await page.waitForFunction(count => Number(document.querySelector('#held-count').textContent) === count, heldCount - 1);
        assert.equal(await resume.count(), 0, 'Reload keeps resumed cart in the current sale');
        assert.equal(await page.locator('#held-sale-id-input').inputValue(), String(held.id));
        await page.locator('#void-sale-btn').click();
        await page.locator('#discard-modal.open').waitFor();
        assert.equal(await page.locator('#discard-modal select, #discard-modal textarea').count(), 0);
        for (const width of [390, 1440]) {
            await page.setViewportSize({width, height: 900});
            await page.waitForTimeout(250);
            assert.equal(await page.locator('#confirm-discard-sale').isVisible(), true);
            assert.equal(await page.locator('#discard-modal').evaluate(el => el.scrollWidth > el.clientWidth + 1), false);
            await page.screenshot({path: path.join(output, `discard-sale-${width}.png`)});
        }
        await page.getByRole('button', {name: 'Keep working', exact: true}).click();
        assert.equal(await page.locator('#cart-item-count').innerText(), '1', 'Cancelling discard preserves the current sale');
        await page.locator('#void-sale-btn').click();
        const discardResponse = page.waitForResponse(response => response.url().includes('/held_sales.php')
            && response.request().postDataJSON()?.action === 'discard');
        await page.locator('#confirm-discard-sale').click();
        const discarded = await discardResponse;
        assert.equal(discarded.request().postDataJSON().discard_reason, undefined);
        assert.equal((await discarded.json()).success, true);
        await page.waitForFunction(() => document.querySelector('#cart-item-count').textContent === '0');
        await page.locator('#sku-input').fill('THEME-BARCODE');
        await page.locator('#add-code-btn').click();
        await page.locator('#checkout-button').click();
        await page.locator('#review-cash').fill('50');
        const autoPrint = page.getByRole('checkbox', {name: 'Auto-print receipt'});
        assert.equal(await autoPrint.isChecked(), false);
        await autoPrint.check();
        await page.getByRole('button', {name: 'Review cart', exact: true}).click();
        await page.locator('#checkout-button').click();
        await autoPrint.waitFor();
        assert.equal(await autoPrint.isChecked(), false, 'A new payment review starts unchecked');
        const paymentRequest = page.waitForRequest(request => request.method() === 'POST' && request.postData()?.includes('checkout_attempt='));
        const waitForCompletedSale = () => page.waitForResponse(response => response.request().method() === 'GET'
            && new URL(response.url()).searchParams.get('checkout') === 'complete');
        const [paymentPage] = await Promise.all([waitForCompletedSale(), page.locator('#confirm-checkout-button').click()]);
        const attempt = new URLSearchParams((await paymentRequest).postData()).get('checkout_attempt');
        assert.equal(new URL(page.url()).pathname, '/components/cashier/pos.php', 'Payment stays in cashier POS');
        const paymentToast = page.locator('.swal2-toast.cashier-payment-toast', {hasText: 'Payment completed'});
        await paymentToast.waitFor();
        const toastBounds = await paymentToast.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return {
                offsetX: Math.abs(rect.left + rect.width / 2 - window.innerWidth / 2),
                offsetY: Math.abs(rect.top + rect.height / 2 - window.innerHeight / 2),
                width: rect.width,
                height: rect.height,
            };
        });
        assert.ok(toastBounds.offsetX < 10 && toastBounds.offsetY < 2 && toastBounds.width <= 360 && toastBounds.height < 76,
            'Payment confirmation is compact and centered ' + JSON.stringify(toastBounds));
        assert.equal(await paymentToast.evaluate(el => getComputedStyle(el).pointerEvents), 'none');
        assert.equal(await page.evaluate(() => window.printCalls), 0, 'checkout waits for Print Receipt');
        assert.equal((await paymentToast.innerText()).trim(), 'Payment completed');
        assert.equal(await paymentToast.getByRole('button').count(), 0);
        assert.equal(await page.locator('#receiptModal[open]').count(), 0);
        await page.locator('#rm-nav-progress').waitFor({state: 'hidden'});
        await page.screenshot({path: path.join(output, 'payment-completed.png')});
        const receiptUrl = paymentPage.url();
        assert.equal(await page.locator('#receiptsTable').count(), 0, 'Checkout does not show Receipt History');
        await page.waitForURL(url => !url.searchParams.has('sale_id'));
        await paymentToast.waitFor({state: 'hidden'});
        assert.equal(await page.locator('#sku-input').evaluate(el => document.activeElement === el), true, 'Keyboard focus returns to cashier scanner');
        assert.equal(await page.locator('#cart-item-count').innerText(), '0', 'Paid cart is cleared');
        await page.reload();
        assert.equal(await page.locator('#receiptModal[open]').count(), 0, 'Reload does not reopen dismissed receipt');
        await page.goto(receiptUrl);
        await page.locator('#receiptModal[open] .sale-receipt').waitFor();
        assert.doesNotMatch(await page.locator('#receiptModal').innerText(), /Payment completed/, 'Revisiting receipt does not announce another payment');
        await page.getByRole('button', {name: 'Close Sale Receipt'}).click();
        await page.evaluate(id => localStorage.setItem('retailmind.checkout.4', JSON.stringify({id, fields: {}, cart: {}})), attempt);
        await page.reload();
        await page.locator('#receiptModal[open] .sale-receipt').waitFor();
        assert.equal(new URL(page.url()).pathname, '/components/cashier/pos.php', 'Lost-response recovery also stays on POS');
        assert.equal(await page.evaluate(() => localStorage.getItem('retailmind.checkout.4')), null, 'Recovery clears the committed attempt');
        await page.getByRole('button', {name: 'Close Sale Receipt'}).click();
        await page.waitForURL(url => !url.searchParams.has('sale_id'));
        await page.locator('#sku-input').fill('THEME-BARCODE');
        await page.locator('#add-code-btn').click();
        await page.locator('#checkout-button').click();
        await page.locator('#review-cash').fill('50');
        assert.equal(await autoPrint.isChecked(), false);
        await autoPrint.check();
        for (const width of [1440, 390]) {
            await page.setViewportSize({width, height: 900});
            await page.screenshot({path: path.join(output, `auto-print-sale-${width}.png`)});
            assert.equal(await page.locator('#checkout-modal').evaluate(el => el.scrollWidth > el.clientWidth + 1), false);
            assert.ok(await autoPrint.evaluate(el => el.closest('label').getBoundingClientRect().height >= 44));
        }
        const [autoPrintPage] = await Promise.all([waitForCompletedSale(), page.locator('#confirm-checkout-button').click()]);
        await page.waitForFunction(() => window.printCalls === 1);
        await paymentToast.getByText('Receipt sent for printing', {exact: true}).waitFor();
        await page.locator('#rm-nav-progress').waitFor({state: 'hidden'});
        assert.ok(await paymentToast.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= window.innerWidth && el.scrollWidth <= el.clientWidth
                && Math.abs(rect.top + rect.height / 2 - window.innerHeight / 2) < 2;
        }), 'Payment and print confirmation are centered and fit the mobile viewport');
        await page.screenshot({path: path.join(output, 'payment-completed-auto-print-390.png')});
        assert.equal(await page.locator('.swal2-toast').count(), 1, 'Payment and automatic printing share one SweetAlert');
        assert.equal(await page.locator('#receiptModal[open]').count(), 0, 'Auto-print uses the saved receipt without opening the modal');
        assert.equal(await page.locator('.receipt-print-root .receipt-print-area').getAttribute('data-paper-width-mm'), '80');
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
        await page.reload();
        assert.equal(await page.evaluate(() => window.printCalls), 0, 'refresh does not print again');
        assert.equal(await paymentToast.count(), 0, 'refresh does not announce payment again');
        await page.goto(autoPrintPage.url());
        await page.locator('#receiptModal[open]').waitFor();
        assert.equal(await page.getByRole('button', {name: 'Print to Store Printer', exact: true}).count(), 0, 'Saved receipt offers browser printing only');
        await page.getByRole('button', {name: 'Print Receipt', exact: true}).click();
        assert.equal(await page.evaluate(() => window.printCalls), 1, 'manual retry remains available');
        await page.getByRole('button', {name: 'Close Sale Receipt'}).click();
        await page.locator('#sku-input').fill('THEME-BARCODE');
        await page.locator('#add-code-btn').click();
        await page.locator('#checkout-button').click();
        await page.locator('#review-cash').fill('50');
        await autoPrint.check();
        await page.evaluate(() => {
            HTMLFormElement.prototype.submit = function () {
                window.pendingCheckoutBody = new URLSearchParams(new FormData(this)).toString();
            };
        });
        await page.locator('#confirm-checkout-button').click();
        const submission = await page.waitForFunction(() => window.pendingCheckoutBody);
        const response = await page.request.post(origin + '/components/cashier/pos.php', {
            data: await submission.jsonValue(),
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            maxRedirects: 0,
        });
        assert.equal(response.status(), 302);
        assert.match(response.headers().location, /[?&]print_receipt=1/);
        await page.goto(origin + '/components/cashier/pos.php');
        await page.locator('#receiptModal[open] .sale-receipt').waitFor();
        assert.equal(new URL(page.url()).searchParams.has('print_receipt'), false);
        assert.equal(await page.evaluate(() => window.printCalls), 0, 'Recovery opens the opted-in sale without printing');
        console.log('Cashier payment → saved receipt on POS → close/reload: passed');
        console.log('Sale auto-print opt-in, refresh, recovery and manual retry: passed; screenshots: ' + output);
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        if (created) fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
