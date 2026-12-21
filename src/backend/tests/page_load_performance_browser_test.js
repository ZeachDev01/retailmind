'use strict';

// Run: node src/backend/tests/page_load_performance_browser_test.js
// Uses a disposable database; PERFORMANCE_PUBLIC_URL only measures a public GET.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const { randomBytes } = require('node:crypto');
const { spawn, spawnSync, execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../../..');
const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-page-performance-'));
const env = {
    ...process.env,
    BACKUP_STORAGE_PATH: path.join(temporary, 'recovery'),
    SESSION_SAVE_PATH: path.join(temporary, 'sessions'),
    SESSION_SECURE_COOKIE: 'false',
};

function fixture(action) {
    const result = spawnSync(process.env.PHP_BINARY || 'php',
        ['src/backend/tests/support/theme_fixture.php', action, database],
        { cwd: root, env, encoding: 'utf8' });
    assert.equal(result.status, 0, 'Disposable fixture ' + action + ' failed');
    return result.stdout;
}

async function measure(browser, origin, screen, mobile, password, publicOnly = false) {
    const context = await browser.newContext({ viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 } });
    try {
        if (screen.role) {
            const landing = await context.request.get(origin + '/?login=1');
            const csrf = (await landing.text()).match(/name="csrf_token" value="([^"]+)"/);
            assert.ok(csrf, 'Login must provide a CSRF token');
            const login = await context.request.post(origin + '/', {
                form: { username: 'theme_' + screen.role, password, csrf_token: csrf[1] }, maxRedirects: 0,
            });
            assert.equal(login.status(), 302, 'Disposable account must log in');
            assert.ok(login.headers().location?.includes('/components/'), 'Login must enter a workspace');
        }
        const page = await context.newPage();
        let errors = 0;
        page.on('pageerror', () => errors++);
        page.on('response', response => { if (response.status() >= 500) errors++; });
        const cdp = await context.newCDPSession(page);
        await cdp.send('Network.enable');
        if (mobile) {
            await cdp.send('Network.emulateNetworkConditions', {
                offline: false, latency: 150, downloadThroughput: 200000, uploadThroughput: 93750,
            });
            await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
        }
        const results = [];
        for (const repeat of [false, true]) {
            errors = 0;
            const encoding = {};
            let serviceWorkerResponses = 0;
            const cached = ({ response }) => {
                if (response.fromServiceWorker) serviceWorkerResponses++;
                if (response.fromServiceWorker || response.fromDiskCache || !response.url.startsWith('http')) return;
                const value = Object.entries(response.headers).find(([name]) => name.toLowerCase() === 'content-encoding')?.[1] || 'none';
                encoding[value] = (encoding[value] || 0) + 1;
            };
            const visit = repeat ? 'repeat' : 'first';
            cdp.on('Network.responseReceived', cached);
            try {
                const response = await page.goto(publicOnly ? origin : origin + screen.url, { waitUntil: 'domcontentloaded', timeout: 60000 });
                assert.equal(response.status(), 200, screen.name + ' must load');
                if (!publicOnly) assert.match(response.headers()['cache-control'] || '', /no-store/i, 'Session HTML must not be cached');
                if (screen.name === 'stock-overview') await page.locator('#overview-products-tab').click();
                // POS exposes Products directly, with All as the default category.
                if (screen.name === 'cashier-pos') await page.locator('[data-quick-category="all"]').click();
                const control = page.locator(screen.control);
                const input = screen.role ? 'no-such-item' : 'theme_cashier';
                await control.fill(input);
                assert.equal(await control.inputValue(), input, screen.name + ' control must accept input');
                const usableMs = Math.round(await page.evaluate(() => performance.now()));
                if (screen.role) {
                    await page.locator(screen.empty).waitFor({ state: 'visible' });
                    await control.fill('Theme');
                    await page.locator(screen.products).getByText('Theme Test Item', { exact: true }).waitFor({ state: 'visible' });
                } else {
                    await page.locator('#landing-login-password-toggle').click();
                    assert.equal(await page.locator('#landing-login-password').getAttribute('type'), 'text');
                    await page.keyboard.press('Space');
                    assert.equal(await page.locator('#landing-login-password').getAttribute('type'), 'password');
                }
                await page.waitForLoadState('load', { timeout: 60000 });
                if (screen.name === 'stock-overview') {
                    // Include any chart transfer started before Products opened.
                    await page.waitForFunction(() => !document.querySelector('script[src*="/chartjs/"]') || window.Chart);
                }
                await page.waitForTimeout(300);
                assert.equal(errors, 0, screen.name + ' must have no browser or server errors');
                const timing = await page.evaluate(() => {
                    const navigation = performance.getEntriesByType('navigation')[0];
                    const resources = performance.getEntriesByType('resource').filter(entry => entry.name.startsWith('http'));
                    const bytes = pattern => resources.reduce((sum, entry) =>
                        sum + (pattern.test(new URL(entry.name).pathname) ? entry.transferSize : 0), 0);
                    return {
                        requestMs: Math.round(navigation.responseEnd - navigation.requestStart),
                        ttfbMs: Math.round(navigation.responseStart - navigation.requestStart),
                        domReadyMs: Math.round(navigation.domContentLoadedEventStart),
                        loadMs: Math.round(navigation.loadEventEnd),
                        htmlBytes: navigation.encodedBodySize,
                        transferBytes: navigation.transferSize + bytes(/./),
                        requests: resources.length + 1,
                        sharedCssBytes: bytes(/\/style\.css$/),
                        iconBytes: bytes(/bootstrap-icons|\/icons\//),
                        chartBytes: bytes(/\/chartjs\//),
                    };
                });
                if (screen.name === 'login' && !publicOnly) {
                    assert.equal(timing.sharedCssBytes, 0, 'Login should not transfer workspace styles');
                    assert.equal(await page.locator('link[href*="bootstrap-icons"]').count(), 0, 'Login should not transfer the password reset icon set');
                }
                if (screen.role) {
                    await control.press('End');
                    await control.press('Backspace');
                    assert.equal(await control.inputValue(), 'Them');
                    await page.evaluate(() => document.fonts.ready);
                    assert.equal(await page.evaluate(() => [...document.fonts].some(font =>
                        font.family === 'bootstrap-icons-common' && font.status === 'loaded')), true, 'Common controls have a working icon font');
                    assert.equal(await page.evaluate(() => performance.getEntriesByType('resource').some(
                        entry => /\/bootstrap-icons\.woff2?($|\?)/.test(entry.name))), false, 'Common controls do not require the full icon font');
                }
                results.push({ visit, usableMs, ...timing, serviceWorkerResponses, encoding });
            } catch (error) {
                results.push({ visit, failure: error.message.split('\n')[0] });
                break;
            } finally {
                cdp.off('Network.responseReceived', cached);
            }
        }
        return results;
    } finally {
        await context.close();
    }
}

(async () => {
    let browser, server;
    try {
        const rounds = Number(process.env.PERFORMANCE_ROUNDS || 1);
        assert.ok(Number.isSafeInteger(rounds) && rounds > 0, 'Expected positive PERFORMANCE_ROUNDS');
        const revision = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim();
        let account = JSON.parse(fixture('page_performance'));
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const port = listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        const origin = 'http://127.0.0.1:' + port;
        server = spawn(process.env.PHP_BINARY || 'php',
            ['-S', '127.0.0.1:' + port, '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            { cwd: root, env: { ...env, RM_THEME_TEST_DATABASE: database }, stdio: 'ignore' });
        for (let attempt = 0; ; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            assert.ok(attempt < 100, 'Disposable PHP server must start');
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({ headless: true });
        const screens = [
            { name: 'login', url: '/?login=1', control: '#landing-login-username' },
            { name: 'cashier-pos', url: '/components/cashier/pos.php', role: 'cashier', control: '#sku-input',
                empty: '.quick-products-empty', products: '#quick-product-grid' },
            { name: 'stock-overview', url: '/components/inventory_management/inventory_overview.php', role: 'inventory_manager', control: '#overview-product-search',
                empty: '#overview-product-empty', products: '#overview-product-table-body' },
        ];
        const results = [];
        if (process.env.PERFORMANCE_PUBLIC_URL) {
            const url = new URL(process.env.PERFORMANCE_PUBLIC_URL);
            assert.ok(['http:', 'https:'].includes(url.protocol) && !url.username && !url.password, 'Public measurement requires an HTTP(S) URL without credentials');
            screens.push({ ...screens[0], publicUrl: url.href });
        }
        for (let round = 1; round <= rounds; round++) {
            for (const mobile of [false, true]) {
                if (round > 1 || mobile) {
                    fixture('cleanup');
                    account = JSON.parse(fixture('page_performance'));
                }
                for (const screen of screens) {
                    const meta = { round, page: screen.name, device: mobile ? 'mobile' : 'desktop',
                        environment: screen.publicUrl ? 'public-read-only' : 'php-loopback' };
                    try {
                        const pair = await measure(browser, screen.publicUrl || origin, screen, mobile, account.password, !!screen.publicUrl);
                        for (const visit of pair) results.push({ ...meta, ...visit });
                    } catch (error) {
                        results.push({ ...meta, visit: 'first', failure: error.message.split('\n')[0] });
                    }
                }
            }
            const failures = results.filter(row => row.failure);
            const json = JSON.stringify({ revision, browser: browser.version(), measuredAt: new Date().toISOString(),
                rounds: round, failures: failures.length, results }) + '\n';
            if (process.env.PERFORMANCE_OUTPUT) fs.writeFileSync(process.env.PERFORMANCE_OUTPUT, json);
            else if (round === rounds) process.stdout.write(json);
            if (failures.length) process.exitCode = 1;
        }
    } finally {
        await browser?.close();
        if (server) {
            server.kill();
            await new Promise(resolve => server.exitCode !== null ? resolve() : server.once('exit', resolve));
        }
        try { fixture('cleanup'); } finally { fs.rmSync(temporary, { recursive: true, force: true }); }
    }
})().catch(error => { console.error(error.message); process.exitCode = 1; });
