const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const {spawnSync} = require('node:child_process');
const {chromium, firefox} = require('playwright');
const php = process.env.PHP_BINARY || (process.platform === 'win32' ? 'C:/xampp/php/php.exe' : 'php');
const ui = fs.readFileSync('src/frontend/assets/js/ui.js', 'utf8');
const navigation = fs.readFileSync('src/frontend/assets/js/page-navigation.js', 'utf8');
const css = fs.readFileSync('src/frontend/assets/css/page-navigation.css', 'utf8');
const scanner = fs.readFileSync('src/frontend/assets/vendor/html5-qrcode/html5-qrcode.min.js', 'utf8');
const render = (html, partial) => {
    const result = spawnSync(php, ['src/backend/tests/support/navigation_response_fixture.php', partial ? '1' : ''], {input: html, encoding: 'utf8', maxBuffer: 4 * 1024 * 1024});
    assert.equal(result.status, 0, result.stderr);
    return result.stdout;
};

(async () => {
    let submitted;
    const server = http.createServer(async (req, res) => {
        if (req.url === '/navigation.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(navigation); return; }
        if (req.url === '/scanner.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(scanner); return; }
        if (req.url === '/deferred.js') { res.setHeader('Content-Type', 'text/javascript'); res.end(`document.addEventListener('DOMContentLoaded', () => { document.querySelector('#deferred').textContent = 'Ready'; });`); return; }
        if (req.url.startsWith('/shared.css')) { res.setHeader('Content-Type', 'text/css'); res.end('#control { color: rgb(12, 34, 56); }'); return; }
        if (req.url === '/error.php') { res.writeHead(500); res.end('SQLSTATE: private error'); return; }
        if (req.url === '/expired.php') { res.writeHead(302, {Location: '/login.php'}); res.end(); return; }
        if (req.url === '/login.php') { res.setHeader('Content-Type', 'text/html'); res.end('<h1>Sign in</h1>'); return; }
        if (req.url === '/download.php') { res.writeHead(200, {'Content-Disposition': 'attachment; filename="report.csv"'}); res.end('a,b'); return; }
        if (req.url === '/slow.php') await new Promise(resolve => setTimeout(resolve, 300));
        if (req.method === 'POST') { submitted = ''; for await (const chunk of req) submitted += chunk; }
        const partial = req.headers['x-retailmind-navigation'] === '1';
        const contentTag = req.url.startsWith('/second.php') ? 'div' : 'main';
        const html = `<!doctype html><html><head><title>${req.url}</title><script data-rm-persistent>document.documentElement.dataset.theme = 'light';</script><link rel="stylesheet" href="/shared.css"><style>${css}</style><script src="/deferred.js" defer></script></head>
            <body class="page-${req.url.split('.')[0].slice(1)}">
            ${contentTag === 'div' ? '<a class="skip-link" href="#page-content">Skip to main content</a>' : ''}<div class="app-shell">
            <!--rm-shell-start--><script src="/navigation.js" data-workspace="admin"></script>
            <a id="workspace-skip-link" class="skip-link" href="#page-content" hidden>Skip to main content</a>
            <aside id="appSidebar" class="open"><a id="first" href="/first.php">First</a><a id="second" href="/second.php">Second</a><a id="slow" href="/slow.php">Slow</a><a id="error" href="/error.php">Error</a><a id="expired" href="/expired.php">Expired</a><a id="download" href="/download.php">Download</a></aside>
            <header id="navbar"><button data-fullscreen-toggle><i></i><span>Full Screen</span></button></header><script>${ui}</script><!--rm-shell-end-->
            <${contentTag} class="main-content" ${req.url.startsWith('/first.php') ? 'id="first-content"' : contentTag === 'div' ? 'id="page-content"' : ''}><h1>${req.url}</h1><span id="deferred"></span><button id="control" onclick="changeControl()">Control</button>
            <form method="post" enctype="multipart/form-data"><input name="csrf" value="token"><input type="file" name="photo"><button name="action" value="save">Save</button></form>
            <form id="get-form" method="get"><input name="search" value="needle"><button>Search</button></form>
            <form id="ajax-form" method="post"><button>Existing AJAX</button></form></${contentTag}>
            <div id="page-modal" class="rm-modal-overlay" aria-hidden="true">Modal ${req.url}</div></div>
            <script src="/scanner.js"></script><script>
            /* ${req.url.startsWith('/second.php') ? 'x'.repeat(1_100_000) : ''} */
            const localValue = 'Working';
            function changeControl() { document.querySelector('#control').textContent = localValue; }
            document.addEventListener('test-page-handler', () => window.handlerCalls = (window.handlerCalls || 0) + 1);
            document.addEventListener('DOMContentLoaded', () => window.readyCalls = (window.readyCalls || 0) + 1);
            document.addEventListener('submit', event => { if (event.target.id === 'ajax-form') { event.preventDefault(); window.ajaxHandled = true; } });
            setInterval(() => { window.ticks = (window.ticks || 0) + 1; }, 20);
            </script></body></html>`;
        const output = render(html, partial);
        if (partial) {
            assert(!JSON.parse(output).html.includes('id="appSidebar"'), 'Partial response excludes persistent shell');
            res.setHeader('Content-Type', 'application/vnd.retailmind.page+json');
        } else res.setHeader('Content-Type', 'text/html');
        res.end(output);
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;
    try {
        for (const browserType of process.env.NAVIGATION_FIREFOX === '1' ? [chromium, firefox] : [chromium]) {
            console.log(`Checking navigation in ${process.env.NAVIGATION_CHANNEL || browserType.name()}`);
            const browser = await browserType.launch({headless: true, timeout: 15000, ...(process.env.NAVIGATION_CHANNEL ? {channel: process.env.NAVIGATION_CHANNEL} : {})});
            try {
                for (const fallback of [false, true]) {
                    submitted = undefined;
                    const page = await browser.newPage({viewport: {width: 1280, height: 800}});
                    await page.addInitScript(() => {
                        const start = document.startViewTransition.bind(document);
                        window.workspaceTransitions = 0;
                        document.startViewTransition = callback => {
                            window.workspaceTransitions++;
                            const transition = start(callback);
                            window.workspaceTransitionFinished = transition.finished;
                            transition.ready.then(() => {
                                window.workspaceTransitionStyle = {
                                    group: getComputedStyle(document.documentElement, '::view-transition-group(workspace-content)').animationName,
                                    old: getComputedStyle(document.documentElement, '::view-transition-old(workspace-content)').display,
                                    incoming: getComputedStyle(document.documentElement, '::view-transition-new(workspace-content)').animationName,
                                };
                            }).catch(() => {});
                            return transition;
                        };
                    });
                    page.setDefaultTimeout(10000);
                    const errors = [];
                    await page.route('**/*', route => route.request().url().startsWith(origin + '/') ? route.continue() : route.abort());
                    page.on('pageerror', error => errors.push(error.message));
                    await page.goto(origin + '/first.php');
                    await page.keyboard.press('Tab');
                    assert.equal(await page.evaluate(() => document.activeElement.id), 'workspace-skip-link');
                    await page.keyboard.press('Enter');
                    assert.equal(await page.evaluate(() => document.activeElement.id), 'first-content');
                    let releaseRefresh;
                    const refreshPending = new Promise(resolve => { releaseRefresh = resolve; });
                    await page.route('**/deferred.js', async route => { await refreshPending; await route.continue(); });
                    try {
                        await page.reload({waitUntil: 'commit'});
                        await page.locator('#rm-nav-progress').waitFor({state: 'visible'});
                        assert.equal(await page.locator('#rm-nav-progress').evaluate(node => getComputedStyle(node, '::after').backgroundColor), 'rgb(37, 99, 235)', 'Refresh shows the blue loading line');
                        if (process.env.NAVIGATION_SCREENSHOTS) {
                            for (const width of [1280, 390]) {
                                await page.setViewportSize({width, height: 800});
                                await page.screenshot({path: `${process.env.NAVIGATION_SCREENSHOTS}/refresh-${width}-${fallback}.png`, animations: 'disabled'});
                            }
                            await page.setViewportSize({width: 1280, height: 800});
                        }
                    } finally { releaseRefresh(); }
                    await page.waitForLoadState('load');
                    await page.unroute('**/deferred.js');
                    await page.waitForFunction(() => {
                        const line = document.querySelector('#rm-nav-progress');
                        if (!line) return false;
                        const style = getComputedStyle(line, '::after');
                        const transform = new DOMMatrixReadOnly(style.transform);
                        return Math.abs(parseFloat(style.width) * transform.a - innerWidth) < 1;
                    });
                    assert.equal(await page.locator('#control').isEnabled(), true, 'Content is usable while the loading line finishes across the viewport');
                    await page.locator('#rm-nav-progress').waitFor({state: 'detached'});
                    const stockPrefetches = [];
                    page.on('request', request => {
                        if (/\/(?:pos|inventory_overview)\.php$/.test(new URL(request.url()).pathname)) stockPrefetches.push(request.url());
                    });
                    await page.evaluate(() => {
                        RetailMindNavigation.prefetch('/components/cashier/pos.php');
                        RetailMindNavigation.prefetch('/components/inventory_management/inventory_overview.php');
                    });
                    await page.waitForTimeout(100);
                    assert.deepEqual(stockPrefetches, [], 'Stock pages must fetch current data on open, without reusing speculative snapshots');
                    await page.addStyleTag({content: fs.readFileSync('src/frontend/assets/css/theme.css', 'utf8')});
                    const theme = fallback ? 'dark' : 'light';
                    await page.evaluate(theme => { document.documentElement.dataset.theme = theme; }, theme);
                    assert.equal(await page.locator('.main-content').getAttribute('id'), 'first-content', 'Initial navigation preserves page anchors');
                    await page.evaluate(() => { window.originalDocument = document; window.originalSidebar = document.querySelector('#appSidebar'); window.originalNavbar = document.querySelector('#navbar'); });
                    if (fallback) await page.evaluate(() => Object.defineProperty(document.documentElement, 'requestFullscreen', {value: () => Promise.reject(new Error('Unavailable'))}));
                    await page.locator('[data-fullscreen-toggle]').click();
                    await page.waitForFunction(() => !!document.fullscreenElement || document.documentElement.classList.contains('rm-app-fullscreen'));
                    const waitPage = path => page.waitForFunction(path => location.pathname + location.search === path && !document.querySelector('[data-navigation-status], #rm-nav-progress'), path);
                    await page.evaluate(() => {
                        window.navigationFrames = [];
                        new MutationObserver(() => {
                            const main = document.querySelector('.main-content');
                            if (main) navigationFrames.push({opacity: getComputedStyle(main).opacity, transform: getComputedStyle(main).transform});
                        }).observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['aria-busy']});
                    });
                    for (const id of ['second', 'first', 'second']) {
                        await page.evaluate(() => RetailMindNavigation.initializePage(() => RetailMindUI.toast('Register: 2nd Register · Shift #3243', 'info', 'Register ready', 3000)));
                        assert.equal(await page.locator('.rm-toast').count(), 1);
                        await page.evaluate(() => RetailMindNavigation.initializePage(() => {
                            window.overlayClosed = [];
                            window.confirmationResult = undefined;
                            // Open order deliberately differs from document order.
                            const drawer = document.createElement('div');
                            drawer.className = 'rm-drawer-overlay';
                            drawer.innerHTML = '<button>Drawer action</button>';
                            document.querySelector('.main-content').append(drawer);
                            for (const [name, overlay] of [['drawer', drawer], ['modal', document.querySelector('#page-modal')]]) {
                                overlay.addEventListener('retailmind:overlayclose', () => window.overlayClosed.push(name));
                                RetailMindUI.openOverlay(overlay);
                            }
                            RetailMindUI.confirm({message: 'Pending page action'}).then(value => window.confirmationResult = value);
                            const dialog = document.createElement('dialog');
                            dialog.innerHTML = '<button>Receipt</button>';
                            document.querySelector('.main-content').append(dialog);
                            dialog.showModal();
                        }));
                        assert(await page.locator('body').evaluate(node => node.classList.contains('no-scroll')));
                        await page.evaluate(() => { navigationFrames.length = 0; });
                        await page.evaluate(id => RetailMindNavigation.navigate(document.getElementById(id).href), id);
                        await waitPage('/' + id + '.php');
                        await page.evaluate(() => window.workspaceTransitionFinished);
                        assert.deepEqual(await page.evaluate(() => window.workspaceTransitionStyle), {group: 'none', old: 'none', incoming: 'workspace-text-enter'}, 'All workspace pages use a stable text fade');
                        assert.equal(await page.locator('#rm-nav-progress').count(), 0, 'Completed navigation clears the blue loading line');
                        await page.waitForTimeout(3300);
                        assert.equal(await page.locator('.rm-toast').count(), 0, 'Navigation removes outgoing toasts whose timers and dismiss handlers were cancelled');
                        assert(await page.evaluate(() => navigationFrames.length > 0 && navigationFrames.every(frame => frame.opacity === '1' && frame.transform === 'none')), 'Sidebar navigation keeps outgoing and incoming content opaque and stationary');
                        assert.equal(await page.locator('html').getAttribute('data-theme'), theme, 'Sidebar navigation preserves the active theme');
                        const contentId = id === 'first' ? 'first-content' : 'page-content';
                        assert.equal(await page.locator('.main-content').getAttribute('id'), contentId, 'Page switching preserves authored IDs and supplies a fallback');
                        const skipLink = page.getByRole('link', {name: 'Skip to main content'});
                        assert.equal(await skipLink.count(), 1, 'Each page has one available skip link');
                        assert.equal(await skipLink.getAttribute('href'), '#' + contentId);
                        assert(await skipLink.evaluate(link => Boolean(link.compareDocumentPosition(document.querySelector('#appSidebar')) & Node.DOCUMENT_POSITION_FOLLOWING)));
                        await skipLink.press('Enter');
                        assert.equal(await page.evaluate(() => document.activeElement.id), contentId);
                        assert.equal(new URL(page.url()).hash, '', 'Skipping content does not trigger route navigation');
                        assert(await page.evaluate(() => document === originalDocument && document.querySelector('#appSidebar') === originalSidebar && document.querySelector('#navbar') === originalNavbar));
                        assert(await page.evaluate(() => !!document.fullscreenElement || document.documentElement.classList.contains('rm-app-fullscreen')));
                        assert.equal(await page.locator('body').evaluate(node => node.classList.contains('no-scroll')), false, 'Navigation releases removed modal scroll lock');
                        assert.deepEqual(await page.evaluate(() => window.overlayClosed), ['modal', 'drawer'], 'Navigation closes overlays newest first before removing page handlers');
                        assert.equal(await page.evaluate(() => window.confirmationResult), false, 'Navigation settles outgoing confirmation');
                        assert.equal(await page.locator('dialog[open], [data-rm-confirm]').count(), 0, 'Navigation immediately removes confirmations and closes native dialogs');
                        assert.equal(await page.locator('.rm-modal-overlay').count(), 1, 'Navigation removes temporary confirmation nodes');
                        assert.equal(await page.locator('iframe').count(), 0);
                        assert.equal(await page.locator('#page-modal').count(), 1);
                        assert.equal(await page.locator('#appSidebar .active').getAttribute('id'), id);
                        assert(await page.locator('#appSidebar').evaluate(node => node.classList.contains('open')));
                        assert.equal(await page.locator('#deferred').textContent(), 'Ready');
                        assert.equal(await page.evaluate(() => typeof window.Html5Qrcode), 'function', 'Scanner loads locally with external requests blocked');
                        await page.locator('#control').click();
                        assert.equal(await page.locator('#control').textContent(), 'Working');
                        assert.equal(await page.locator('#control').evaluate(node => getComputedStyle(node).color), 'rgb(12, 34, 56)');
                        assert.equal(await page.evaluate(() => { window.handlerCalls = 0; document.dispatchEvent(new Event('test-page-handler')); return handlerCalls; }), 1, 'Old document handlers are removed');
                    }
                    await page.goBack(); await waitPage('/first.php');
                    await page.goForward(); await waitPage('/second.php');
                    await page.getByRole('button', {name: 'Existing AJAX', exact: true}).click();
                    assert(await page.evaluate(() => window.ajaxHandled));
                    assert.equal(submitted, undefined, 'Existing AJAX handlers retain submission ownership');
                    await page.locator('input[type=file]').setInputFiles({name: 'photo.txt', mimeType: 'text/plain', buffer: Buffer.from('upload content')});
                    await page.getByRole('button', {name: 'Save', exact: true}).click();
                    await page.waitForFunction(() => window.readyCalls === 7 && !document.querySelector('[data-navigation-status]'));
                    assert(submitted.includes('upload content') && submitted.includes('token') && submitted.includes('save'), 'Multipart upload, CSRF and submitter preserved');
                    await page.locator('#get-form').evaluate(form => form.submit());
                    await waitPage('/second.php?search=needle');
                    const download = page.waitForEvent('download');
                    await page.locator('#download').click();
                    assert.equal((await download).suggestedFilename(), 'report.csv');
                    await page.locator('#error').click();
                    await page.locator('[data-navigation-status][role=alert]').waitFor();
                    await page.locator('#rm-nav-progress').waitFor({state: 'detached'});
                    assert.equal(await page.locator('#rm-nav-progress').count(), 0, 'Failed navigation clears the loading line');
                    assert(!(await page.locator('[data-navigation-status]').textContent()).includes('connection'), 'Loading errors do not assume an internet connection failure');
                    assert(!(await page.locator('#page-content').textContent()).includes('SQLSTATE'));
                    assert.equal(new URL(page.url()).search, '?search=needle');
                    await page.locator('#slow').click();
                    await page.locator('[data-navigation-status][role=status]').waitFor();
                    await page.locator('#rm-nav-progress').waitFor({state: 'visible'});
                    assert.equal(await page.locator('#rm-nav-progress').evaluate(node => getComputedStyle(node).position), 'fixed', 'Loading line stays outside page layout');
                    assert.notEqual(await page.locator('#rm-nav-progress').evaluate(node => getComputedStyle(node, '::after').animationName), 'none', 'Pending navigation animates the loading line');
                    await page.locator('#first').click(); await waitPage('/first.php');
                    assert.equal(await page.locator('#rm-nav-progress').count(), 0, 'Competing navigation clears the loading line');
                    assert(await page.evaluate(() => !!document.fullscreenElement || document.documentElement.classList.contains('rm-app-fullscreen')));
                    assert.deepEqual(errors, []);
                    const transitions = await page.evaluate(() => window.workspaceTransitions);
                    await page.emulateMedia({reducedMotion: 'reduce'});
                    await page.locator('#slow').click();
                    await page.locator('#rm-nav-progress').waitFor({state: 'visible'});
                    assert.equal(await page.locator('#rm-nav-progress').evaluate(node => getComputedStyle(node, '::after').animationName), 'none', 'Reduced motion retains static loading feedback');
                    await page.locator('#second').click(); await waitPage('/second.php');
                    assert.equal(await page.evaluate(() => window.workspaceTransitions), transitions, 'Reduced motion skips workspace transitions');
                    await page.emulateMedia({reducedMotion: 'no-preference'});
                    await page.evaluate(() => { document.startViewTransition = undefined; });
                    await page.locator('#first').click(); await waitPage('/first.php');
                    assert.equal(await page.evaluate(() => window.workspaceTransitions), transitions, 'Browsers without View Transitions still navigate');
                    await page.locator('#expired').click();
                    await page.getByRole('heading', {name: 'Sign in'}).waitFor();
                    await page.close();
                }
            } finally { await browser.close(); }
        }
        console.log('Fetch navigation: passed (fullscreen, persistent shell, scripts, history, forms/uploads, CSS, downloads, errors, authentication redirect, competing requests)');
    } finally { server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
})().catch(error => { console.error(error); process.exitCode = 1; });
