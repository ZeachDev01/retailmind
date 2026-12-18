'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const {randomBytes} = require('node:crypto');
const {spawn, spawnSync} = require('node:child_process');
const {chromium} = require('playwright');
if (process.env.RUN_DB_TESTS !== '1') { console.log('GCash browser: skipped (RUN_DB_TESTS=1 required)'); process.exit(0); }
const php = process.env.PHP_BINARY || 'php';
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const output = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-gcash-'));
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(output, 'recovery')};
const run = (file, args) => {
    const result = spawnSync(php, [file, ...args], {encoding: 'utf8', env});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
};
const fixture = action => run('src/backend/tests/support/gcash_admin_layout_fixture.php', [action, database, 'with-cash-payout']);
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));

        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'], {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: ['ignore', 'ignore', 'pipe']});
        let logs = '';
        server.stderr.on('data', chunk => { logs += chunk; });
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch (_) {}
            await new Promise(resolve => setTimeout(resolve, 50));
            if (attempt === 99) throw new Error(logs);
        }
        browser = await chromium.launch({headless: true});
        const context = await browser.newContext({viewport: {width: 1440, height: 900}});
        await context.route('https://**/*', route => route.fulfill({status: 200, body: '', contentType: route.request().resourceType() === 'stylesheet' ? 'text/css' : 'text/javascript'}));
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => { errors.push(error.message); console.error(error.stack); });
        const clickPageLink = async link => Promise.all([
            page.evaluate(() => new Promise(resolve => window.addEventListener('retailmind:pagechange', () => resolve(), {once: true}))),
            link.click(),
        ]);
        page.setDefaultTimeout(10000);
        const login = async (target, role) => {
            await target.goto(origin + '/?login=1');
            await target.locator('#landing-login-username').fill('theme_' + role);
            await target.locator('#landing-login-password').fill(data.password);
            await Promise.all([target.waitForURL(url => !url.search.includes('login=1')), target.getByRole('button', {name: 'Log in', exact: true}).click()]).catch(async error => { throw new Error(error.message + '\n' + await target.locator('body').innerText() + '\n' + logs.slice(-3000)); });
        };
        const openPanel = async panel => {
            for (const drawer of await page.locator('.gcash-review-drawer[open]').all()) await drawer.getByRole('button', {name: 'Close', exact: true}).click();
            const parent = {unresolved: 'overview', reconciliation: 'sessions'}[panel] || panel;
            if (parent === 'sessions') {
                await page.locator('#gcash-tab-sessions').click();
                await page.locator('.gcash-session-history').waitFor();
            } else await page.locator('#gcash-tab-' + parent).click();
            if (panel === 'unresolved') {
                const pending = page.locator('.gcash-review-unresolved');
                if (await pending.count()) await pending.click();
                else await page.goto(origin + '/components/administrator/gcash_overview.php?tab=unresolved');
            } else if (parent !== panel) await page.locator('#gcash-tab-' + panel).click();
            await page.locator('#tab-' + panel).waitFor({state: 'visible'});
        };
        await login(page, 'admin');
        await page.evaluate(async () => {
            await navigator.serviceWorker.ready;
            if (!navigator.serviceWorker.controller) await new Promise(resolve => navigator.serviceWorker.addEventListener('controllerchange', resolve, {once: true}));
        });
        // Older cached scripts predate tab handlers; retain a sentinel at the old URL.
        await page.evaluate(async () => {
            const cache = await caches.open('retailmind-static-v2');
            await cache.put(new URL('/assets/js/gcash-admin-overview.js', location.href), new Response('window.legacyGCashScript = true;', {headers: {'Content-Type': 'text/javascript'}}));
        });
        await page.goto(origin + '/components/administrator/gcash_overview.php');
        assert.equal(await page.evaluate(() => window.scrollY), 0, 'Opening overview keeps the page title visible');
        assert.equal(await page.locator('.gcash-section-nav [role="tab"]').count(), 4);
        assert.equal(await page.locator('#gcash-coin-flip-trigger').count(), 0, 'Overview view toggle needs no separate flip control');
        assert.equal(await page.locator('[data-coin-switch]').count(), 0, 'Overview needs no duplicate view-switch shortcut');
        assert.equal(await page.locator('[data-coin-face]').count(), 0, 'Overview has one navigation level');
        for (const panel of ['[data-fragment="balances"]', '#gcash-outstanding-reviews']) {
            assert.equal(await page.locator(panel).isVisible(), true, panel + ' is available without switching views');
        }
        assert.equal(await page.locator('#gcash-completed-activity').isVisible(), false);
        assert.equal(await page.locator('#gcash-balances-state').textContent(), 'Expected balances');
        assert.equal(await page.locator('.gcash-combined-amount').innerText(), '₱6,880.00');
        const cashShare = await page.locator('.gcash-fund-split').evaluate(bar =>
            bar.querySelector('rect').getBoundingClientRect().width / bar.getBoundingClientRect().width);
        assert.ok(Math.abs(cashShare - 630 / 6880) < 0.001, 'Cash share matches the recorded balances');
        assert.deepEqual(await page.locator('.gcash-balances-grid small').allTextContents(), ['9.2%', '90.8%']);
        assert.deepEqual(await page.locator('#admin-cash-checked dt').allTextContents(), ['Cashier', 'Session opened']);
        assert.equal(await page.locator('#gcash-filter-dialog, #gcash-session-filter-dialog').count(), 0, 'Date filters do not require a drawer');
        const reviewHelp = page.getByRole('button', {name: 'About Needs review', exact: true});
        await reviewHelp.focus();
        assert.equal(await page.locator('#gcash-review-tooltip').isVisible(), true, 'Review explanation opens on keyboard focus');
        assert.match(await page.locator('#gcash-review-tooltip').innerText(), /Unresolved exchanges.*closing cash\/wallet differences/);
        await page.keyboard.press('Escape');
        assert.equal(await page.locator('#gcash-review-tooltip').isVisible(), false, 'Escape dismisses the tooltip');
        const serviceCash = await page.locator('#admin-expected-cash').textContent();
        const sessionStatus = page.locator('#gcash-session-status');
        const originalSessionStatus = await sessionStatus.elementHandle();
        assert.equal(await sessionStatus.getAttribute('role'), 'status');
        assert.equal(await page.locator('#gcash-tab-overview').evaluate(tab => {
            const style = getComputedStyle(tab);
            return tab.classList.contains('active') && style.borderBottomWidth === '2px' && style.borderRadius === '0px';
        }), true, 'Administrator uses the shared GCash underline tabs');
        await page.route('**/gcash_overview.php?tab=sessions', route => route.abort(), {times: 1});
        await page.locator('#gcash-tab-sessions').click();
        await page.locator('#gcash-tab-error').waitFor();
        assert.ok(await page.locator('#tab-overview').isVisible(), 'A failed request leaves the previous tab usable');
        for (const key of ['sessions', 'money']) {
            const duringLoad = await page.evaluate(key => {
                const overview = document.getElementById('tab-overview');
                const height = overview.getBoundingClientRect().height;
                document.getElementById('gcash-tab-' + key).click();
                return overview.getBoundingClientRect().height === height && !overview.hidden;
            }, key);
            assert.ok(duringLoad, key + ' keeps the previous panel intact until records arrive');
            await page.locator('#tab-' + key + ':visible tbody td[data-label]').first().waitFor();
            assert.ok(await originalSessionStatus.evaluate(node => node.isConnected), key + ' keeps the workspace mounted');
            await page.locator('#gcash-tab-overview').click();
        }
        await page.evaluate(() => {
            document.getElementById('gcash-tab-money').click();
            document.getElementById('gcash-tab-sessions').click();
        });
        await page.locator('#tab-sessions:visible .gcash-session-history').waitFor();
        assert.equal(await page.locator('.gcash-tab[aria-busy], #gcash-tab-error:visible').count(), 0, 'Rapid tab changes keep only the final request');
        await page.getByRole('tab', {name: 'Transactions'}).click();
        assert.equal(await page.locator('#tab-transactions').isVisible(), true, 'Transactions tab opens with an older GCash script cached');
        assert.equal(await page.evaluate(() => window.legacyGCashScript), undefined, 'Stale unversioned script is bypassed');
        await page.getByRole('heading', {name: 'Summary', exact: true}).waitFor();
        await page.getByLabel('Period', {exact: true}).selectOption('month_to_date');
        await page.locator('#btn-apply-filters').click();
        await page.waitForURL(url => url.searchParams.get('period') === 'month_to_date');
        assert.equal(await page.locator('#gcash-completed-activity').isVisible(), true, 'Filtered totals remain visible beside the report controls');
        assert.equal(await page.locator('#gcash-admin-history-body tr').first().locator('td').nth(3).getAttribute('data-label'), 'Principal', 'Filtered rows retain mobile headings');
        assert.equal(await page.locator('#admin-expected-cash').textContent(), serviceCash, 'Report dates do not change service funds');
        assert.equal(await originalSessionStatus.evaluate(node => node === document.getElementById('gcash-session-status')), true, 'Report refresh preserves the session live region');
        await page.getByRole('tab', {name: 'Overview', exact: true}).click();
        assert.equal(await page.locator('#admin-cash-checked').isVisible(), true, 'Balance provenance remains visible after filtering');
        await reviewHelp.focus();
        assert.equal(await page.locator('#gcash-review-tooltip').isVisible(), true, 'Tooltip still works after report fragments refresh');
        await page.keyboard.press('Escape');
        await page.getByRole('tab', {name: 'Transactions', exact: true}).click();
        await clickPageLink(page.locator('#btn-reset-filters'));
        await page.waitForURL(url => url.searchParams.get('tab') === 'transactions' && !url.searchParams.has('period'));
        assert.equal(await page.getByLabel('Period', {exact: true}).inputValue(), 'today', 'Reset restores Today without leaving Transactions');
        await page.getByLabel('Start date', {exact: true}).fill('2099-01-01');
        await page.getByLabel('End date', {exact: true}).fill('2099-01-01');
        await page.locator('#btn-apply-filters').click();
        await page.waitForURL(url => url.searchParams.get('start_date') === '2099-01-01');
        assert.equal(await page.locator('.gcash-activity-empty').isVisible(), true, 'No completed exchanges shows the report empty state');
        assert.equal(await page.locator('.gcash-metrics-grid').isVisible(), false, 'Empty report omits zero metrics');
        for (const width of [320, 390, 768, 1024, 1440]) {
            await page.setViewportSize({width, height: 900});
            for (const theme of ['light', 'dark']) {
                await page.evaluate(value => { document.documentElement.dataset.theme = value; }, theme);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Empty report fits ' + width + 'px in ' + theme);
                assert.equal(await page.locator('.gcash-activity-empty').evaluate(element => {
                    const bounds = element.getBoundingClientRect();
                    return bounds.left >= 0 && bounds.right <= innerWidth;
                }), true, 'Empty state stays inside the viewport');
                fs.mkdirSync('output/playwright/gcash-admin-empty', {recursive: true});
                await page.screenshot({path: 'output/playwright/gcash-admin-empty/' + theme + '-' + width + '.png', fullPage: true});
            }
        }
        const sessionStatusBeforeFailure = await sessionStatus.elementHandle();
        await page.route('**/gcash_overview_fragments.php*', route => route.abort());
        await page.locator('#btn-apply-filters').click();
        await page.waitForFunction(() => document.querySelector('#gcash-filter-status').textContent.includes('unavailable'));
        assert.equal(await sessionStatusBeforeFailure.evaluate(node => node === document.getElementById('gcash-session-status') && node.textContent.trim() === 'Unavailable'), true, 'Failed refresh updates the existing live region');
        assert.equal(await page.locator('.gcash-funds-unavailable').evaluate(element => element.hidden), false, 'Failed refresh shows the balance error on Overview');
        assert.equal(await page.locator('.gcash-funds-data').evaluate(element => element.hidden), true, 'Failed refresh hides stale balances, total and custody details');
        assert.equal(await page.locator('.gcash-activity-empty').isVisible(), false, 'Failed loading is not an empty report');
        assert.equal(await page.locator('.gcash-metrics-grid').isVisible(), true, 'Failed report exposes unavailable totals');
        await page.unroute('**/gcash_overview_fragments.php*');
        await page.locator('#btn-apply-filters').click();
        await page.waitForFunction(() => document.querySelector('.gcash-funds-unavailable').hidden);
        await clickPageLink(page.locator('#btn-reset-filters'));
        await page.waitForURL(url => !url.searchParams.has('period'));
        assert.equal(await page.locator('.gcash-activity-empty').isVisible(), false, 'Reset restores the populated report');
        assert.equal(await page.locator('.gcash-metrics-grid').isVisible(), true);
        await page.evaluate(() => { document.documentElement.dataset.theme = 'light'; });
        for (const width of [1440, 768, 390]) {
            await page.setViewportSize({width, height: 900});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'No page overflow at ' + width + 'px');
            for (const [name, panel] of [['Closing checks', 'reconciliation'], ['Unresolved exchanges', 'unresolved'], ['Overview', 'overview'], ['Transactions', 'transactions']]) {
                await openPanel(panel);
                assert.equal(await page.locator('#tab-' + panel).isVisible(), true, name + ' opens at ' + width + 'px');
            }
            await page.keyboard.press('Home');
            assert.equal(await page.locator('#tab-overview').isVisible(), true);
            await page.keyboard.press('End');
            await page.waitForURL(url => url.searchParams.get('tab') === 'money');
            await page.locator('#tab-money').waitFor({state: 'visible'});
            assert.equal(await page.locator('#tab-money').isVisible(), true);
            await page.getByRole('tab', {name: 'Transactions', exact: true}).click();
            assert.equal(new URL(await page.locator('#btn-reset-filters').getAttribute('href'), origin).searchParams.get('tab'), 'transactions', 'Reset preserves the current report tab');
            assert.equal(await page.locator('.gcash-transactions-panel #gcash-completed-activity').isVisible(), true);
            await page.evaluate(() => window.scrollTo(0, 0));
            fs.mkdirSync('output/playwright/gcash-admin-clarity', {recursive: true});
            for (const theme of ['light', 'dark']) {
                await page.evaluate(value => { document.documentElement.dataset.theme = value; }, theme);
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, theme + ' fits ' + width + 'px');
                await page.screenshot({path: 'output/playwright/gcash-admin-clarity/overview-' + theme + '-' + width + '.png', fullPage: true});
            }
            await page.evaluate(() => { document.documentElement.dataset.theme = 'light'; });
        }
        await page.emulateMedia({reducedMotion: 'reduce'});
        fs.mkdirSync('.impeccable/review', {recursive: true});
        for (const width of [1440, 768, 390, 375, 320]) {
            await page.setViewportSize({width, height: 900});
            for (const [name, panel] of [['Overview', 'overview'], ['Transactions', 'transactions'], ['Sessions', 'sessions'], ['Closing checks', 'reconciliation'], ['Unresolved exchanges', 'unresolved'], ['Service Fund Movements', 'money']]) {
                await openPanel(panel);
                await page.locator('#tab-' + panel).waitFor({state: 'visible'});
                if (width <= 768 && panel !== 'overview') {
                    const records = page.locator('#tab-' + panel + ' .gcash-table-wrap');
                    await records.locator('tbody [data-label]').first().waitFor();
                    assert.equal(await records.evaluate(el => el.scrollWidth <= el.clientWidth), true, name + ' fits without horizontal scrolling at ' + width);
                }
                assert.equal(await page.locator('#tab-' + panel + ' .table-ghost-row').count(), 0, 'Reports show only actual rows');
                assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, panel + ' fits ' + width);
                if (panel === 'reconciliation') {
                    assert.equal(await page.locator('#gcash-admin-diff-table th').count(), 8);
                    assert.equal(await page.locator('.gcash-balance-comparison').count(), 2);
                }
                if (panel === 'transactions') {
                    assert.equal(await page.locator('#gcash-admin-history-table th').count(), 8);
                    await page.getByRole('row').filter({hasText: '0000000000102'}).getByRole('button', {name: 'View details'}).click();
                    const detail = page.getByRole('dialog', {name: 'Transaction Breakdown'});
                    assert.equal(await detail.isVisible(), true);
                    const amounts = await detail.locator('dt').evaluateAll(terms => Object.fromEntries(
                        terms.map(term => [term.textContent, term.nextElementSibling.textContent])
                    ));
                    assert.equal(amounts['Cash payout'], '₱2,000.00');
                    assert.equal(amounts['Cash fee'], '₱20.00');
                    assert.equal(amounts['Net change in Service Cash'], '−₱1,980.00');
                    assert.equal(amounts['Net change in GCash Wallet'], '+₱2,000.00');
                    assert.equal(await detail.evaluate(dialog => dialog.scrollWidth <= dialog.clientWidth), true, 'Breakdown fits ' + width);
                    await page.keyboard.press('Escape');
                }
                if (panel === 'money') {
                    await page.reload();
                    await page.locator('#tab-money').waitFor({state: 'visible'});
                    assert.equal(await page.getByLabel('GCash session', {exact: true}).isVisible(), true);
                    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
                    assert.equal(await page.locator('#gcash-tab-money').evaluate(tab => {
                        const bounds = tab.getBoundingClientRect();
                        const nav = tab.parentElement.getBoundingClientRect();
                        return bounds.left >= nav.left && bounds.right <= nav.right;
                    }), true, 'Money tab stays visible after loading at ' + width);
                }
                await page.evaluate(async () => {
                    document.querySelectorAll('.gcash-table-wrap').forEach(element => element.scrollTo(0, 0));
                    window.scrollTo(0, 0);
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                });
                if (panel === 'money') await page.screenshot({path: '.impeccable/review/gcash-money-' + width + '-viewport.png'});
                await page.screenshot({path: '.impeccable/review/gcash-' + panel + '-' + width + '.png', fullPage: true});
                fs.mkdirSync('output/playwright/gcash-distill', {recursive: true});
                for (const theme of ['light', 'dark']) {
                    await page.evaluate(value => { document.documentElement.dataset.theme = value; }, theme);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, panel + ' fits ' + width + ' in ' + theme);
                    assert.equal((await page.locator('#tab-' + panel).innerText()).includes('Not recorded'), false, 'No repetitive missing-value prose in ' + panel);
                    await page.screenshot({path: 'output/playwright/gcash-distill/' + panel + '-' + theme + '-' + width + '.png', fullPage: true});
                }
                await page.evaluate(() => { document.documentElement.dataset.theme = 'light'; });
            }
        }
        for (const [review, parent] of [['unresolved', 'overview'], ['reconciliation', 'sessions']]) {
            await page.goto(origin + '/components/administrator/gcash_overview.php?tab=' + review + '&start_date=2099-01-01&end_date=2099-01-01');
            assert.equal(await page.locator('#tab-' + review).isVisible(), true, 'Legacy review link opens its drawer');
            assert.equal(await page.locator('#gcash-tab-' + parent).getAttribute('aria-selected'), 'true');
            if (review === 'unresolved') {
                assert.ok(await page.locator('#gcash-admin-nc-body tr').count() > 0, 'Pending queue survives dates with no matching transactions');
                await page.locator('.gcash-verify').first().click();
                assert.equal(await page.locator('#gcash-verify-dialog').isVisible(), true);
                await page.keyboard.press('Escape');
                assert.equal(await page.locator('#tab-unresolved').isVisible(), true, 'Evidence dialog returns to pending queue');
            }
            await page.keyboard.press('Escape');
            await page.waitForURL(url => url.searchParams.get('tab') === parent);
            assert.equal(new URL(page.url()).searchParams.get('tab'), parent);
        }
        fixture('cleanup');
        run('src/backend/tests/support/theme_fixture.php', ['create', database]);
        await page.goto(origin + '/components/administrator/gcash_overview.php');
        assert.equal(await page.locator('.gcash-funds-panel .gcash-empty-state').isVisible(), true);
        assert.equal(await page.locator('.gcash-fund-split').count(), 0, 'Missing balances have no breakdown');
        fs.mkdirSync('output/playwright/gcash-empty-states', {recursive: true});
        for (const width of [1440, 1024, 768, 390, 320]) {
            await page.setViewportSize({width, height: 900});
            for (const [name, panel] of [['Overview', 'overview'], ['Transactions', 'transactions'], ['Closing checks', 'reconciliation'], ['Unresolved exchanges', 'unresolved'], ['Service Fund Movements', 'money']]) {
                await openPanel(panel);
                await page.locator('#tab-' + panel).waitFor({state: 'visible'});
                if (panel === 'money') {
                    await page.waitForLoadState('networkidle');
                    const help = page.getByRole('button', {name: 'Timestamp & correction rules'});
                    assert.equal(await help.evaluate(button => Boolean(button.closest('#tab-money .pos-panel-header'))), true, 'Rules sit inside the money panel header');
                    await help.focus();
                    await page.locator('#gcash-money-rules').waitFor({state: 'visible'});
                    assert.equal(await page.locator('#gcash-money-rules').evaluate(element => {
                        const bounds = element.getBoundingClientRect();
                        return bounds.left >= 0 && bounds.right <= innerWidth && bounds.top >= 0 && bounds.bottom <= innerHeight;
                    }), true, 'Rules tooltip stays inside the viewport');
                    await page.keyboard.press('Escape');
                    assert.equal(await page.locator('#gcash-money-rules').isVisible(), false, 'Escape dismisses rules');
                    await help.click();
                    assert.equal(await page.locator('#gcash-money-rules').isVisible(), true, 'Rules open on click');
                    await page.keyboard.press('Escape');
                }
                for (const theme of ['light', 'dark']) {
                    await page.evaluate(value => { document.documentElement.dataset.theme = value; }, theme);
                    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Empty ' + panel + ' fits ' + width);
                    const states = page.locator('#tab-' + panel + ' .gcash-empty-state:visible');
                    assert.ok(await states.count() > 0, panel + ' has an empty state');
                    for (const state of await states.all()) {
                        assert.equal(await state.evaluate(element => {
                            const bounds = element.getBoundingClientRect();
                            const wrap = element.closest('.gcash-table-wrap')?.getBoundingClientRect();
                            return bounds.left >= 0 && bounds.right <= innerWidth && element.scrollWidth <= element.clientWidth && (!wrap || Math.abs(bounds.width - wrap.width) < 2);
                        }), true, 'Empty content is fully visible without horizontal scrolling');
                        for (const button of await state.locator('.btn').all()) {
                            assert.ok((await button.boundingBox()).height >= 44, 'Empty-state actions retain touch target height');
                        }
                    }
                    await page.locator('#tab-' + panel).screenshot({path: 'output/playwright/gcash-empty-states/' + panel + '-' + theme + '-' + width + '.png'});
                }
            }
        }
        await page.setViewportSize({width: 1440, height: 1800});
        for (const panel of ['transactions', 'reconciliation', 'unresolved', 'money']) {
            await openPanel(panel);
            await page.locator('#tab-' + panel).waitFor({state: 'visible'});
            if (panel === 'money') await page.waitForLoadState('networkidle');
            await page.evaluate(() => window.scrollTo(0, 0));
            const gap = await page.locator('#tab-' + panel + ' > section').evaluate(element => {
                const workspace = document.getElementById('gcash-admin-workspace');
                return innerHeight - element.getBoundingClientRect().bottom - parseFloat(getComputedStyle(workspace).paddingBottom);
            });
            assert.ok(gap > 500, panel + ' keeps empty content compact; gap=' + gap);
            await page.locator('#tab-' + panel).screenshot({path: 'output/playwright/gcash-empty-states/viewport-' + panel + '-1440.png'});
        }
        await openPanel('transactions');
        await page.getByLabel('Period', {exact: true}).selectOption('month_to_date');
        await page.locator('#btn-apply-filters').click();
        await page.waitForURL(url => url.searchParams.get('period') === 'month_to_date');
        await clickPageLink(page.locator('#btn-reset-filters'));
        await page.waitForURL(url => url.searchParams.get('tab') === 'transactions' && !url.searchParams.has('period'));
        await page.waitForLoadState('networkidle');
        assert.equal(await page.locator('#tab-transactions .gcash-empty-state').isVisible(), true, 'Reset preserves the Transactions tab');
        await page.route('**/gcash_overview_fragments.php*', route => route.abort());
        await page.locator('#btn-apply-filters').click();
        await page.waitForFunction(() => document.querySelector('#gcash-filter-status').textContent.includes('unavailable'));
        await page.getByRole('tab', {name: 'Overview', exact: true}).click();
        assert.equal(await page.locator('.gcash-funds-panel .gcash-empty-state').isVisible(), false, 'Failed loading hides the missing-balance state');
        await page.locator('#gcash-outstanding-reviews [role="alert"]').waitFor({state: 'visible'});
        await page.unroute('**/gcash_overview_fragments.php*');
        await page.getByRole('tab', {name: 'Transactions', exact: true}).click();
        await page.locator('#btn-apply-filters').click();
        await page.getByRole('tab', {name: 'Overview', exact: true}).click();
        await page.locator('.gcash-funds-panel .gcash-empty-state').waitFor({state: 'visible'});
        assert.deepEqual(errors, []);
        console.log('GCash cached-script tab regression: passed');
    } finally {
        if (browser) await browser.close();
        if (server && server.exitCode === null) { const exited = new Promise(resolve => server.once('exit', resolve)); server.kill(); await exited; }
        fixture('cleanup');
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
