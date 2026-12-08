'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const source = fs.readFileSync('src/frontend/components/cashier/pos.php', 'utf8');
const shiftFixture = 'src/backend/tests/support/drawer_movement_fixture.php';

(async () => {
    assert.doesNotMatch(source, /Register ready/, 'Loading POS with an open shift must not show Register ready');
    const renderShifts = (...args) => execFileSync(process.env.PHP_BINARY || 'php', [shiftFixture, ...args], { encoding: 'utf8' });
    assert.doesNotMatch(renderShifts(), /Register ready/, 'Refreshing Cashier Shifts must not show Register ready');
    const registerToast = renderShifts('--opened').match(/<script>(RetailMindUI\.toast\([^\r\n]*"Register ready"[^\r\n]*\);)<\/script>/);
    assert.ok(registerToast, 'Opening a shift renders a Register ready toast');
    const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
    try {
        const page = await browser.newPage();
        await page.setContent('<body class="cashier-pos-page"><input id="scan"><div id="products">Products</div></body>');
        for (const file of ['style.css', 'cashier.css']) {
            await page.addStyleTag({ path: `src/frontend/assets/css/${file}` });
        }
        // Use the full fixture viewport on browsers that reserve a scrollbar gutter.
        await page.addStyleTag({ content: 'html { scrollbar-gutter: auto; }' });
        await page.addScriptTag({ path: 'src/frontend/assets/js/ui.js' });
        await page.clock.install();
        await page.clock.pauseAt(new Date());
        await page.addScriptTag({ content: registerToast[1] });
        assert.equal(await page.locator('.rm-toast .rm-toast-copy strong').textContent(), 'Register ready');
        assert.equal(await page.locator('.rm-toast .rm-toast-copy > span').textContent(), 'Shift #20 opened on Fixture Till.');
        await page.clock.runFor(2999);
        assert.equal(await page.locator('.rm-toast.show').count(), 1, 'Register ready remains visible before three seconds');
        await page.clock.runFor(1);
        assert.equal(await page.locator('.rm-toast.show').count(), 0, 'Register ready dismisses at three seconds');
        await page.clock.runFor(250);
        assert.equal(await page.locator('.rm-toast').count(), 0, 'Register ready is removed after its exit transition');
        await page.clock.resume();
        await page.addScriptTag({ content: source.slice(source.indexOf('function showCartMessage('), source.indexOf('function playScanTone(')) });
        const originalTop = await page.locator('#products').evaluate(node => node.getBoundingClientRect().top);
        await page.focus('#scan');
        await page.evaluate(() => {
            for (const type of ['success', 'error', 'warning', 'info']) showCartMessage(type + ' message', type);
        });
        await page.waitForTimeout(300);
        assert.equal(await page.locator('.rm-toast').count(), 1, 'Only the newest notification is shown');
        assert.equal(await page.locator('.rm-toast .rm-toast-copy > span').textContent(), 'info message', 'The newest notification replaces the earlier ones');
        assert.equal(await page.locator('#products').evaluate(node => node.getBoundingClientRect().top), originalTop, 'toasts do not move products');
        assert.equal(await page.locator('#scan').evaluate(node => node === document.activeElement), true, 'toasts do not steal scanner focus');
        for (const width of [1440, 768, 375]) {
            await page.setViewportSize({ width, height: 900 });
            const inset = width <= 480 ? 11.2 : 16;
            const stack = await page.locator('.rm-toast-stack').boundingBox();
            assert.ok(stack.x >= 0 && stack.x + stack.width <= width, 'stack stays within screen');
            assert.ok(Math.abs(stack.y - inset) < 2, 'stack is at the top');
            assert.ok(Math.abs(stack.x + stack.width - (width - inset)) < 2, 'stack is at the right edge');
        }
        await page.locator('.rm-toast-close').first().click();
        await page.waitForTimeout(300);
        assert.equal(await page.locator('.rm-toast').count(), 0, 'dismiss removes the toast');
        await page.evaluate(() => showCartMessage('final message', 'success'));
        await page.waitForFunction(() => document.querySelectorAll('.rm-toast').length === 0, { timeout: 4500 });
        assert.ok(!source.includes('id="cart-message"'), 'inline search notification is removed');
        console.log('POS toasts: passed (desktop, tablet, mobile, top-right position, dismissal, expiry, focus)');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
