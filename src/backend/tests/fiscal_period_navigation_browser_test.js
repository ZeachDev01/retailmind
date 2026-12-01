const assert = require('node:assert/strict');
const {spawn, spawnSync} = require('node:child_process');
const {randomBytes} = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {chromium, expect} = require('@playwright/test');

if (process.env.RUN_DB_TESTS !== '1') throw new Error('RUN_DB_TESTS=1 and disposable MySQL required');
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-fiscal-navigation-'));
const output = path.resolve('output/playwright/fiscal-navigation');
fs.mkdirSync(output, {recursive: true});
const env = {...process.env, BACKUP_STORAGE_PATH: path.join(directory, 'recovery')};
function fixture(action) {
    const result = spawnSync('php', ['src/backend/tests/support/theme_fixture.php', action, database], {env, encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
(async () => {
    let server, browser;
    try {
        const data = JSON.parse(fixture('create'));
        fixture('fiscal_report_setup');
        server = spawn('php', ['-S', '127.0.0.1:0', '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            {env: {...env, RM_THEME_TEST_DATABASE: database}});
        const origin = await new Promise((resolve, reject) => {
            server.on('error', reject);
            server.on('exit', code => reject(new Error('PHP server exited: ' + code)));
            server.stderr.on('data', chunk => {
                const match = chunk.toString().match(/http:\/\/127\.0\.0\.1:(\d+)/);
                if (match) resolve('http://127.0.0.1:' + match[1]);
            });
        });
        browser = await chromium.launch({headless: true});
        const page = await browser.newPage({baseURL: origin});
        await page.goto('/?login=1');
        await page.waitForFunction(() => document.activeElement.id === 'landing-login-username');
        await page.locator('#landing-login-username').fill('theme_admin');
        await page.locator('#landing-login-password').fill(data.password);
        await Promise.all([page.waitForURL(url => url.pathname.includes('/components/')), page.getByRole('button', {name: 'Log in', exact: true}).click()]);
        await page.goto('/components/system_administrator/fiscal_periods.php');
        await expect(page.getByRole('heading', {name: 'Fiscal Periods', exact: true})).toBeVisible();
        const legacyPeriod = page.getByRole('article', {name: 'Report February'});
        await expect(legacyPeriod.locator('.fiscal-status-badge.closed')).toHaveText('Closed');
        await expect(page.locator('.fiscal-summary-item.is-closed strong')).toHaveText('2');
        await expect(page.getByText('Locked', {exact: true})).toHaveCount(0);
        await page.screenshot({path: path.join(output, 'current.png'), fullPage: true});
        await expect(page.getByRole('navigation', {name: 'Store configuration sections'})).toHaveCount(0);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [1440, 390]) {
                await page.setViewportSize({width, height: 900});
                await expect(page.getByRole('switch', {name: /Automatic rollover/})).toBeVisible();
                await expect(page.locator('#period_name')).toBeVisible();
                await expect(page.locator('#start_date')).toBeVisible();
                await expect(page.locator('#end_date')).toBeVisible();
                const geometry = await page.locator('.fiscal-period-create').evaluate(element => {
                    const box = element.getBoundingClientRect();
                    return {left: box.left, right: box.right, viewport: innerWidth};
                });
                assert.ok(geometry.left >= 0 && geometry.right <= geometry.viewport, 'Fiscal period form fits viewport ' + width);
                await page.screenshot({path: path.join(output, theme + '-' + width + '.png'), fullPage: true});
            }
        }
        await page.getByRole('link', {name: 'View records for Report January', exact: true}).click();
        await expect(page.locator('#fiscal_period_id')).toHaveValue('101');
        await expect(page.locator('#fiscal_period_id option[value="102"]')).toHaveText('Report February · Closed');
        await expect(page.locator('#from')).toHaveValue('2020-01-01');
        await expect(page.locator('#to')).toHaveValue('2020-01-31');
        await expect(page.locator('#from')).toHaveAttribute('readonly', '');
        const rows = page.locator('.report-records-table tbody tr:not(.table-ghost-row)');
        await expect(rows).toHaveCount(2);
        await expect(rows).toContainText(['2020-01-31', '2020-01-01']);
        await page.locator('#fiscal_period_id').selectOption('102');
        await expect(page.locator('#from')).toHaveValue('2020-02-01');
        await expect(page.locator('#to')).toHaveValue('2020-02-29');
        await expect(rows).toHaveCount(2);
        await expect(rows).toContainText(['2020-02-29', '2020-02-01']);
        for (const theme of ['light', 'dark']) {
            await page.evaluate(theme => document.documentElement.dataset.theme = theme, theme);
            for (const width of [1440, 390]) {
                await page.setViewportSize({width, height: 900});
                const geometry = await page.locator('#fiscal_period_id').evaluate(element => {
                    const box = element.getBoundingClientRect();
                    return {left: box.left, right: box.right, viewport: innerWidth};
                });
                assert.ok(geometry.left >= 0 && geometry.right <= geometry.viewport, 'Fiscal selector fits viewport ' + width);
                await page.screenshot({path: path.join(output, 'report-' + theme + '-' + width + '.png'), fullPage: true});
            }
        }
        // Selected dates must come from the stored period, even on a crafted request.
        await page.goto('/components/report/report_generation.php?report=stock_movements&fiscal_period_id=101&from=2020-02-01&to=2020-02-29');
        await expect(rows).toContainText(['2020-01-31', '2020-01-01']);
        const downloadPromise = page.waitForEvent('download');
        await page.locator('#export-csv-btn').click();
        const download = await downloadPromise;
        const csv = fs.readFileSync(await download.path(), 'utf8');
        assert.ok(csv.includes('2020-01-31') && csv.includes('2020-01-01') && !csv.includes('2020-02-01'));
        await page.locator('#fiscal_period_id').selectOption('103');
        await expect(page.getByRole('heading', {name: 'No stock movements', exact: true})).toBeVisible();
        await page.locator('#fiscal_period_id').selectOption('');
        await expect(page.locator('#from')).not.toHaveAttribute('readonly', '');
        await page.locator('#from').fill('2020-02-01');
        await page.locator('#to').fill('2020-02-29');
        await page.getByRole('button', {name: 'Generate report', exact: true}).click();
        await expect(rows).toContainText(['2020-02-29', '2020-02-01']);
        await page.goto('/components/report/report_generation.php?report=stock_movements&fiscal_period_id=99999');
        await expect(page.getByText('Fiscal period not found. Choose an available fiscal period or Custom dates.', {exact: true})).toBeVisible();
        await expect(rows).toHaveCount(0);
        console.log('Fiscal period navigation: passed (period links, closed/locked filters, boundaries, export, custom/invalid/empty, desktop/mobile, light/dark)');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        fixture('cleanup');
        fs.rmSync(directory, {recursive: true, force: true});
    }
})().catch(error => {console.error(error); process.exitCode = 1;});
