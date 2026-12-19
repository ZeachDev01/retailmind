const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const net = require('node:net');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {chromium} = require('playwright');

const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const php = process.env.PHP_BINARY || 'php';
const recovery = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-rail-'));
const env = {...process.env, BACKUP_STORAGE_PATH: recovery};
const shots = path.resolve('output/rail-labels');
fs.mkdirSync(shots, {recursive: true});
const fixture = action => {
    const result = spawnSync(php, ['src/backend/tests/support/theme_fixture.php', action, database], {env, encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
};

(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
        fixture('operational_audit_export');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'], {env: {...env, RM_THEME_TEST_DATABASE: database}, stdio: 'ignore'});
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            if (attempt === 99) throw new Error('Test server did not start');
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({headless: true});
        for (const role of ['admin', 'super_admin', 'inventory_manager', 'cashier']) {
            const context = await browser.newContext({baseURL: origin, viewport: {width: 1440, height: 1000}});
            const page = await context.newPage();
            const errors = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.goto('/?login=1');
            await page.waitForFunction(() => document.activeElement.id === 'landing-login-username');
            await page.locator('#landing-login-username').fill('theme_' + role);
            await page.locator('#landing-login-password').fill(data.password);
            await Promise.all([page.waitForNavigation(), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
            const skipGuidance = page.getByRole('button', {name: 'Skip guidance'});
            if (await skipGuidance.count()) {
                await skipGuidance.click();
                await page.waitForTimeout(150);
            }
            await page.locator('#sidebarBrandToggle').click();
            await page.waitForTimeout(260);
            assert(await page.locator('body').evaluate(node => node.classList.contains('sidebar-collapsed')), role + ' collapsed');

            if (role === 'admin') {
                const calendar = page.locator('.sidebar-nav a[href$="administrator/store_calendar.php"]');
                const nextLink = await calendar.evaluate(node => {
                    const next = node.nextElementSibling;
                    return next ? {label: next.textContent.trim(), href: next.getAttribute('href')} : null;
                });
                assert.equal(nextLink?.label, 'Fiscal Periods', 'Fiscal Periods follows Store Calendar in the main sidebar');
                assert.match(nextLink.href, /\/components\/system_administrator\/fiscal_periods\.php$/);
                await page.goto('/components/administrator/store_settings.php');
                for (const section of ['remote-access', 'attention-thresholds', 'store-receipts']) {
                    const sectionLink = section === 'store-receipts'
                        ? '.settings-sidebar a[href$="store_settings.php"]'
                        : '.settings-sidebar a[href*="section=' + section + '"]';
                    await page.locator(sectionLink).click();
                    await page.waitForURL(section === 'store-receipts'
                        ? '**/store_settings.php'
                        : '**/store_settings.php?section=' + section);
                    await page.waitForFunction(() => document.querySelector('.main-content')?.getAttribute('aria-busy') !== 'true');
                    assert.equal(await page.locator('.sidebar .dropdown.open').count(), 0,
                        'Switching Store Configuration sections must not open a collapsed sidebar flyout');
                    assert.equal(await page.locator('.sidebar .dropbtn[aria-expanded="true"]').count(), 0);
                }
                await page.addInitScript(() => {
                    requestAnimationFrame(function measure() {
                        const rail = document.getElementById('appSidebar');
                        if (!rail?.offsetWidth && document.readyState === 'loading') return requestAnimationFrame(measure);
                        window.firstRailFrame = {
                            width: rail?.getBoundingClientRect().width,
                            flyout: !!rail?.querySelector('.dropdown.open .dropdown-content')?.offsetWidth,
                        };
                    });
                });
                await page.reload();
                const firstFrame = await page.waitForFunction(() => window.firstRailFrame);
                assert.deepEqual(await firstFrame.jsonValue(), {width: 78, flyout: false},
                    'Reload paints the saved rail without flashing the expanded sidebar or active flyout');
                assert.equal(await page.locator('.sidebar .dropdown.open').count(), 0, 'Reload keeps collapsed flyouts closed');
                await page.screenshot({path: path.join(shots, 'admin-settings-closed.png')});

                const collapseSidebar = async label => {
                    const collapsed = () => page.locator('body').evaluate(node => node.classList.contains('sidebar-collapsed'));
                    if (await collapsed()) {
                        await page.locator('#sidebarBrandToggle').click();
                        await page.waitForFunction(() => !document.body.classList.contains('sidebar-collapsed'));
                    }
                    await page.locator('#sidebarBrandToggle').click();
                    await page.waitForFunction(() => document.body.classList.contains('sidebar-collapsed'));
                    await page.waitForTimeout(260);
                    const rail = await page.locator('#appSidebar').evaluate(node => ({
                        width: Math.round(node.getBoundingClientRect().width),
                        flexBasis: getComputedStyle(node).flexBasis,
                        collapsed: document.body.classList.contains('sidebar-collapsed'),
                    }));
                    assert.equal(rail.width, 78, label + ' main sidebar collapses to the rail: ' + JSON.stringify(rail));
                };

                await page.locator('.settings-sidebar a[href*="database_backup.php"]').click();
                await page.waitForURL('**/database_backup.php');
                await page.waitForFunction(() => document.querySelector('.main-content')?.getAttribute('aria-busy') !== 'true');
                await collapseSidebar('Database Backup');
                assert.equal(await page.locator('.settings-sidebar a[href*="audit_logs.php"]').count(), 0);
                await page.locator('.settings-sidebar a[href*="registers.php"]').click();
                await page.waitForURL('**/registers.php');
                await page.waitForFunction(() => document.querySelector('.main-content')?.getAttribute('aria-busy') !== 'true');
                await collapseSidebar('Checkout Stations');
                assert.equal(await page.locator('.settings-sidebar a[href*="fiscal_periods.php"]').count(), 0,
                    'Fiscal Periods is moved out of Store Configuration');
                await page.locator('.sidebar-nav a[href$="system_administrator/fiscal_periods.php"]').click();
                await page.waitForURL('**/fiscal_periods.php');
                await page.waitForFunction(() => document.querySelector('.main-content')?.getAttribute('aria-busy') !== 'true');
                await collapseSidebar('Fiscal Periods');

                const reports = page.getByRole('button', {name: 'Store Reports', exact: true});
                await reports.click();
                await reports.locator('..').getByRole('link', {name: 'Operational Audit', exact: true}).click();
                await page.waitForURL('**/audit_logs.php');
                await page.getByRole('heading', {name: 'Operational Audit', exact: true}).waitFor();
                assert.equal(await page.locator('.settings-sidebar').count(), 0);
                const pdfButton = page.getByRole('button', {name: 'Print / Save as PDF', exact: true});
                await page.locator('#auditLogsTable_wrapper .dt-search input').fill('Audit export match');
                await page.waitForFunction(() => document.getElementById('matchingRecordsCount')?.textContent === '17');
                assert.equal(await page.locator('#auditLogsTable tbody tr').count(), 15);
                await page.evaluate(() => {
                    const original = HTMLCanvasElement.prototype.toDataURL;
                    HTMLCanvasElement.prototype.toDataURL = function (...args) {
                        const result = original.apply(this, args);
                        if (this.width === 1684 && this.height === 1190) (window.auditPdfPreviews ??= []).push(result);
                        return result;
                    };
                });
                const [payloadResponse, printPreview] = await Promise.all([
                    page.waitForResponse(response => response.request().method() === 'POST' && response.url().endsWith('/audit_logs.php')),
                    page.waitForEvent('popup'),
                    pdfButton.click(),
                ]);
                assert.equal(payloadResponse.status(), 200, await payloadResponse.text().then(body => body.slice(0, 500)));
                const payload = await payloadResponse.json();
                assert.equal(payload.rows.length, 17, 'PDF includes matches across table pages within the Store scope');
                assert(payload.rows.some(row => row[7].endsWith('Final value ₱25')), 'PDF payload preserves long Unicode values');
                await printPreview.getByRole('button', {name: 'Print / Save as PDF', exact: true}).waitFor();
                await printPreview.emulateMedia({media: 'print'});
                await printPreview.getByRole('button', {name: 'Print / Save as PDF', exact: true}).waitFor({state: 'hidden'});
                const pdf = (await printPreview.pdf({preferCSSPageSize: true})).toString('latin1');
                assert(pdf.startsWith('%PDF-'));
                assert.match(pdf, /\/Count [2-9]\d*\b/, 'PDF repeats the table on multiple pages');
                await printPreview.close();
                const previews = await page.evaluate(() => window.auditPdfPreviews);
                previews.forEach((preview, index) => fs.writeFileSync(
                    path.join(shots, `operational-audit-pdf-${index + 1}.png`),
                    Buffer.from(preview.split(',')[1], 'base64')
                ));
                const [csv] = await Promise.all([
                    page.waitForEvent('download'),
                    page.getByRole('button', {name: 'Export CSV', exact: true}).click(),
                ]);
                const csvText = fs.readFileSync(await csv.path(), 'utf8');
                assert.equal(csvText.match(/Audit export match/g)?.length, 17);
                assert(!/Technical detail|Unfiltered detail/.test(csvText));
                await collapseSidebar('Operational Audit');
                await page.reload();
                await page.locator('#auditLogsTable_wrapper').waitFor();
                await page.setViewportSize({width: 390, height: 900});
                for (const button of await page.locator('#auditLogExportForm button').all()) {
                    const box = await button.boundingBox();
                    assert(box.x >= 0 && box.x + box.width <= 390, 'Audit export buttons fit on mobile');
                }
                await page.screenshot({path: path.join(shots, 'operational-audit-mobile.png')});
                await page.setViewportSize({width: 1440, height: 1000});
            }

            const firstLink = page.locator('.sidebar-nav a[href]').first();
            const expectedLabel = await firstLink.getAttribute('title');
            await firstLink.hover();
            await page.waitForTimeout(200);
            const tip = page.locator('#rmSidebarTip');
            assert.equal(await tip.evaluate(node => getComputedStyle(node).opacity), '1', role + ' tooltip visible');
            assert.equal((await tip.textContent()).trim(), expectedLabel, role + ' tooltip matches the link label');
            const tipLeft = await tip.evaluate(node => node.getBoundingClientRect().left);
            assert(tipLeft >= 84, role + ' tooltip clears the rail, got ' + tipLeft);
            assert.equal(await firstLink.getAttribute('title'), null, role + ' native title suppressed while the card shows');
            await page.screenshot({path: path.join(shots, role + '-label.png')});
            await page.mouse.move(700, 12);
            await page.waitForFunction(() => getComputedStyle(document.querySelector('#rmSidebarTip')).opacity === '0');
            assert.equal(await firstLink.getAttribute('title'), expectedLabel, role + ' title restored after hover');
            assert.equal(await tip.evaluate(node => getComputedStyle(node).opacity), '0', role + ' tooltip hides after hover');

            await firstLink.focus();
            await page.waitForTimeout(150);
            assert.equal(await tip.evaluate(node => getComputedStyle(node).opacity), '1', role + ' keyboard focus shows the card');
            assert.equal(await firstLink.getAttribute('title'), expectedLabel, role + ' focused link keeps its accessible name');
            await page.evaluate(() => document.activeElement.blur());
            await page.waitForTimeout(150);

            const groups = page.locator('.sidebar .dropdown .dropbtn');
            const groupCount = await groups.count();
            assert(role === 'cashier' ? groupCount === 0 : groupCount > 0, role + ' group count: ' + groupCount);
            if (groupCount) {
                const group = groups.first();
                await group.click();
                await page.waitForTimeout(150);
                const panel = page.locator('.sidebar .dropdown-content').first();
                assert(await panel.isVisible(), role + ' flyout visible');
                const box = await panel.boundingBox();
                const groupBox = await group.boundingBox();
                assert(box.x >= 84, role + ' flyout clears the rail, got ' + box.x);
                assert(Math.abs(box.y - groupBox.y) <= 10, role + ' flyout aligns to its group button');
                const labels = await panel.locator('a span:not(.sidebar-badge)').evaluateAll(nodes =>
                    nodes.filter(node => node.getClientRects().length > 0).map(node => node.textContent.trim()));
                assert(labels.length > 0, role + ' flyout shows child labels');
                const topmost = await panel.evaluate(node => {
                    const rect = node.getBoundingClientRect();
                    const hit = document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
                    return hit ? node.contains(hit) : false;
                });
                assert(topmost, role + ' flyout paints above page content');
                assert.equal(await page.locator('#rmSidebarTip').evaluate(node => getComputedStyle(node).opacity), '0', role + ' tooltip hides for flyout');
                await page.screenshot({path: path.join(shots, role + '-flyout.png')});
                await page.keyboard.press('Escape');
                await page.waitForTimeout(100);
                assert(!(await panel.isVisible()), role + ' Escape closes flyout');
                await group.click();
                await page.locator('.main-content h1').first().click();
                assert(!(await panel.isVisible()), role + ' outside click closes flyout');

                if (role === 'admin') {
                    await page.evaluate(() => {
                        window.railSnapshots = [];
                        const start = document.startViewTransition.bind(document);
                        document.startViewTransition = callback => {
                            const rail = document.querySelector('#appSidebar').getBoundingClientRect();
                            railSnapshots.push({open: document.querySelectorAll('.sidebar .dropdown.open').length, left: rail.left, width: rail.width});
                            return start(callback);
                        };
                    });
                    const railBefore = await page.locator('#appSidebar').boundingBox();
                    for (const index of [0, 1, 2]) {
                        await group.click();
                        const link = panel.locator('a[href]').nth(index);
                        const destination = await link.getAttribute('href');
                        let release;
                        const pending = new Promise(resolve => { release = resolve; });
                        await page.route(destination, async route => { await pending; await route.continue(); });
                        let closedAtStart;
                        try {
                            await link.click();
                            await page.waitForFunction(() => document.querySelector('.main-content').getAttribute('aria-busy') === 'true');
                            closedAtStart = !(await panel.isVisible());
                        } finally { release(); }
                        await page.waitForFunction(() => document.querySelector('.main-content').getAttribute('aria-busy') !== 'true');
                        await page.unroute(destination);
                        assert(closedAtStart, 'Flyout closes before loading and transition snapshots');
                        assert(!(await panel.isVisible()), 'Flyout stays closed after navigation');
                    }
                    const snapshots = await page.evaluate(() => railSnapshots);
                    assert.equal(snapshots.length, 3, 'All three page switches use the existing transition');
                    assert(snapshots.every(state => state.open === 0), 'No open flyout is captured in page-transition snapshots');
                    assert(snapshots.every(state => state.left === railBefore.x && state.width === railBefore.width), 'Rail stays in place through page transitions');
                    await page.screenshot({path: path.join(shots, 'admin-after-navigation.png'), animations: 'disabled'});
                }

                await page.setViewportSize({width: 390, height: 844});
                await page.locator('#menuToggle').click();
                await group.click();
                assert(await panel.isVisible(), role + ' mobile submenu opens');
                await page.setViewportSize({width: 1440, height: 1000});
                await page.waitForFunction(() => !document.querySelector('#appSidebar').classList.contains('open'));
                assert(!(await panel.isVisible()), role + ' mobile submenu must not become a desktop flyout on resize');
            }

            await page.locator('#sidebarBrandToggle').click();
            await page.waitForTimeout(260);
            assert(!(await page.locator('body').evaluate(node => node.classList.contains('sidebar-collapsed'))), role + ' expands');
            assert.equal(await page.locator('#rmSidebarTip').evaluate(node => getComputedStyle(node).opacity), '0', role + ' no tooltip when expanded');
            if (role === 'super_admin') {
                await page.getByRole('button', {name: 'Platform Administration'}).click();
                await page.locator('.sidebar-nav a[href$="/system_settings.php"]').click();
                await page.waitForFunction(() => document.body.classList.contains('platform-settings-page') &&
                    document.body.classList.contains('sidebar-collapsed'));
                await page.locator('#sidebarBrandToggle').click();
                await page.reload();
                assert.equal(await page.locator('#sidebarBrandToggle').getAttribute('aria-expanded'), 'true',
                    'Reloading Platform Settings keeps the sidebar expanded when the user expanded it');
            }
            assert.equal(errors.length, 0, role + ' page errors: ' + errors.join('; '));
            await context.close();
        }
        console.log('Rail labels: PASS (4 roles)');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        try { fixture('cleanup'); } catch { /* database may already be gone */ }
    }
})().catch(error => { console.error(error); process.exit(1); });
