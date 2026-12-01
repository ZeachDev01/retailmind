const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

(async () => {
    const browser = await chromium.launch({headless: true});
    try {
        const css = ['style', 'notifications', 'notifications-utilities', 'theme'].map(name => fs.readFileSync(`src/frontend/assets/css/${name}.css`, 'utf8')).join('\n');
        const source = fs.readFileSync('src/frontend/components/notification/notifications.php', 'utf8');
        const extract = marker => {
            const start = source.indexOf(marker);
            return source.slice(start, source.indexOf('<?php endforeach; ?>', start)).replace(/<\?[\s\S]*?\?>/g, '');
        };
        const card = extract('<article class="notification-item <?=');
        const script = source.slice(source.lastIndexOf('<script>') + 8, source.lastIndexOf('</script>'));
        const page = await browser.newPage();
        const output = require('node:os').tmpdir() + '/retailmind-notification-rows';
        fs.mkdirSync(output, {recursive: true});
        for (const [type, title, message, values] of [
            ['low_stock', 'Scan WF Short Numeric Code', 'Product Scan WF Short Numeric Code (6931551) is at or below the threshold. Current: 6, Threshold: 10', ['6', '10']],
            ['low_stock', 'Flour (bulk) <bag>', 'Product Flour (bulk) <bag> (SKU-2) is at or below the threshold. Current: 0, Threshold: 2.5', ['0', '2.5']],
            ['low_stock', 'Old notice', 'Historical message without quantities', null],
            ['system', 'System update', 'SKU-' + '0123456789'.repeat(12), null],
        ]) {
            await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width"><style>${css}</style><div class="app-shell"><aside class="sidebar">Navigation</aside><main class="main-content notifications-page"><section class="notification-list">${card}</section></main></div>`);
            await page.locator('.notification-item').evaluate((el, data) => {
                window.readClicks = 0;
                el.dataset.notificationType = data.type;
                el.querySelector('h2').textContent = data.title;
                el.querySelector('.notification-description p').textContent = data.message;
                el.querySelector('.notification-category').append(document.createTextNode(data.type === 'low_stock' ? 'Low stock' : 'System'));
                el.querySelector('.notification-time').textContent = 'Oct 19, 2026 · 1:34 PM';
                el.querySelector('form').addEventListener('submit', event => { event.preventDefault(); window.readClicks = (window.readClicks || 0) + 1; });
            }, {type, title, message});
            await page.addScriptTag({content: script});
            assert.equal(await page.locator('.notification-toggle, .notification-chevron, [aria-expanded], [inert]').count(), 0, 'Rows have no accordion controls');
            assert.equal(await page.locator('h2').textContent(), title);
            assert.equal(await page.locator('h2 > *').count(), 0, 'Product names remain plain text');
            assert.equal(await page.locator('.notification-description').isVisible(), !values);
            if (values) {
                assert.equal(await page.locator('.notification-current').textContent(), values[0]);
                assert.equal(await page.locator('.notification-threshold').textContent(), values[1]);
            } else {
                assert.equal(await page.locator('.notification-description p').textContent(), message, 'Other messages remain intact');
            }
            for (const width of [320, 390, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                const overflow = await page.locator('.notification-item').evaluate(el => [el, ...el.querySelectorAll('*')]
                    .filter(node => node.getClientRects().length && node.scrollWidth > node.clientWidth + 1).map(node => node.className));
                assert.deepEqual(overflow, [], `Rows fit at ${width}px`);
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
                const button = page.getByRole('button', {name: 'Mark as read', exact: true});
                assert((await button.boundingBox()).height >= 44);
                await button.click();
                if (values && width === 1440) {
                    const boxes = await Promise.all(['.notification-category', 'h2', '.notification-quantities > div:first-child', '.notification-quantities > div:last-child'].map(selector => page.locator(selector).boundingBox()));
                    for (let i = 1; i < boxes.length; i++) assert(boxes[i].x >= boxes[i - 1].x + boxes[i - 1].width, 'Desktop order: warning, name, Current, Threshold');
                }
            }
            assert.equal(await page.evaluate(() => readClicks), 4, 'Read action works at every width');
            if (values && values[0] === '6') {
                for (const theme of ['light', 'dark']) {
                    await page.locator('html').evaluate((el, theme) => { el.dataset.theme = theme; }, theme);
                    for (const width of [390, 1440]) {
                        await page.setViewportSize({width, height: 900});
                        await page.screenshot({path: `${output}/${theme}-${width}.png`, fullPage: true});
                    }
                }
            }
        }
        const requiredStart = source.indexOf('<article class="notification-required-item"');
        const requiredEnd = source.indexOf('</article>', requiredStart) + '</article>'.length;
        assert.ok(requiredStart >= 0 && requiredEnd > requiredStart);
        const required = source.slice(requiredStart, requiredEnd).replace(/<\?[\s\S]*?\?>/g, '');
        await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width"><style>${css}</style><div class="app-shell"><aside class="sidebar">Navigation</aside><main class="main-content notifications-page"><section class="notification-required-work"><h2>Action needed</h2><nav class="notification-work-jumps notification-work-jumps-short"><a href="#work">Needs review <span>2</span></a></nav><section class="notification-work-group" data-work-group="blocked"><h3 id="work" tabindex="-1">Blocked or urgent</h3>${required.repeat(2)}</section></section></main></div>`);
        const rows = page.locator('.notification-required-item');
        await rows.evaluateAll(items => items.forEach((item, index) => {
            item.querySelector('h4').textContent = index ? 'SKU-' + '0123456789'.repeat(12) : 'Store training needs sales history';
            item.querySelector('p').textContent = 'Check the current records and review the details.';
            item.querySelector('.notification-history-link').remove();
            item.querySelector('.notification-work-state').remove();
            const action = item.querySelector('.notification-work-action');
            action.textContent = 'Review details';
            action.href = '#work';
        }));
        for (const theme of ['light', 'dark']) {
            await page.locator('html').evaluate((el, theme) => { el.dataset.theme = theme; }, theme);
            for (const width of [320, 390, 768, 1440]) {
                await page.setViewportSize({width, height: 900});
                assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `Required work fits at ${width}px in ${theme}`);
                assert.equal(await page.locator('.notification-work-jumps').isVisible(), width > 560);
                await page.locator('.notification-work-jumps').evaluate(nav => nav.classList.remove('notification-work-jumps-short'));
                assert(await page.locator('.notification-work-jumps').isVisible(), 'Long queues retain their shortcuts at every width');
                await page.locator('.notification-work-jumps').evaluate(nav => nav.classList.add('notification-work-jumps-short'));
                for (const action of await rows.getByRole('link').all()) {
                    assert((await action.boundingBox()).height >= 44, 'Review links meet touch target size');
                }
                if ([390, 1440].includes(width)) {
                    await page.screenshot({path: `${output}/required-${theme}-${width}.png`, fullPage: true});
                }
            }
        }
        const review = rows.getByRole('link').first();
        await page.keyboard.press('Tab');
        await review.focus();
        assert.equal(await review.evaluate(el => getComputedStyle(el).outlineStyle), 'solid', 'Keyboard focus outlines the action');
        await review.press('Enter');
        assert.equal(await page.evaluate(() => document.activeElement.id), 'work', 'Group navigation focuses its heading');
        console.log('Notification rows: passed (320–1440px; history quantities, read actions, responsive work shortcuts and targets). Screenshots: ' + output);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
