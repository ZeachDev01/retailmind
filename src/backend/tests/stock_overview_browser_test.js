'use strict';

// node src/backend/tests/concurrent_use_http_test.js --stock
const assert = require('node:assert/strict');
const {chromium} = require('playwright');

module.exports = async function stockOverview(clients, size, fixture) {
    const path = '/components/inventory_management/inventory_overview.php';
    const endpoint = path + '?action=product_page';
    const denied = await clients[0].get(endpoint, {maxRedirects: 0});
    assert.ok([302, 403].includes(denied.status()), 'Cashier cannot view Stock Overview');
    async function check(params, count, page, ids) {
        const response = await clients[1].get(endpoint + '&' + params);
        const data = await response.json();
        assert.deepEqual([data.count, data.page, [...data.rows.matchAll(/data-product-id="(\d+)"/g)].map(m => +m[1])],
            [count, page, ids], params);
        return data.rows;
    }
    const first = size === 1 ? [1] : [10,100,1000,1001,1002,1003,1004,1005,1006,1007,1008,1009,101,1010,1011];
    await check('', size, 1, first);
    await check('q=absent&page=23', 0, 1, []);
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({storageState: await clients[1].storageState()});
        const tab = await context.newPage();
        const url = new URL(path, (await clients[1].get(endpoint)).url()).href;
        const ids = () => tab.locator('[data-overview-product-row] [data-product-id]').evaluateAll(rows => rows.map(r => +r.dataset.productId));
        async function openProducts() {
            await tab.goto(url);
            await tab.locator('#overview-products-tab').click();
            await tab.locator('[data-overview-product-row]').first().waitFor();
        }
        await openProducts();
        assert.deepEqual(await ids(), first);
        if (size > 1) {
            const second = [1012,1013,1014,1015,1016,1017,1018,1019,102,1020,1021,1022,1023,1024,1025];
            await check('page=2&sort=8&direction=-1', size, 2, second);
            await tab.locator('#overview-page-next').click();
            await tab.getByText('Showing 16-30 of 2000', {exact:true}).waitFor();
            assert.deepEqual(await ids(), second);
            await check('page=999', size, 134, [996,997,998,999,1]);
            await check('sort=1&page=2&size=3', size, 2, [5,6,7]);
            await check('q=code-199&sort=3&direction=-1&size=3', 11, 1, [1999,1998,1997]);
        }
        for (const [action, quantity, price] of [['sale',2,25], ['price',2,26], ['receiving',10,26]]) {
            fixture('concurrent_' + action);
            await openProducts();
            await tab.locator('#overview-product-search').fill('theme-barcode');
            await tab.locator('#overview-page-summary').filter({hasText:'Showing 1-1 of 1'}).waitFor();
            const cells = tab.locator('[data-overview-product-row] td');
            assert.equal(await cells.nth(8).getAttribute('data-sort-value'), String(quantity));
            assert.equal(await cells.nth(6).getAttribute('data-sort-value'), String(price));
        }
    } finally {
        await browser.close();
    }
    if (size === 2000) {
        fixture('concurrent_history');
        fixture('concurrent_expiries');
        const overview = await (await clients[1].get(path)).text();
        assert.deepEqual([...overview.matchAll(/class="overview-metric-copy"><strong>([\d,]+)<\/strong>/g)].map(m => m[1]),
            ['1','2','2,000','19,981','2','1','1,997'], 'Summary counts include batches, units and distinct products');
        await check('sort=4&size=2', size, 1, [2,3]);
        await check('sort=5&size=2', size, 1, [1,10]);
        await check('sort=7&size=2', size, 1, [1,10]);
        const expired = await check('status=expired', 1, 1, [1]);
        assert.match(expired, /Saleable: 2/);
        assert.match(expired, /data-expiring="0" data-expired="1"/);
        await check('status=expiring', 1, 1, [2]);
        await check('status=missing-exp&size=1&sort=11&direction=-1', 1997, 1, [2]);
        await check('status=low', 2, 1, [4,5]);
        await check('status=out', 1, 1, [4]);
        await check('status=in-stock&size=2&sort=8', 1999, 1, [5,10]);
        await check('sort=9&direction=-1&size=1', size, 1, [1]);
        await check('sort=11&size=4', size, 1, [3,2,1,10]);
        await check('sort=2&direction=-1&size=5', size, 1, [4,5,2,1,10]);
        await check('category=Tea&q=caf%C3%A9&sort=6', 2, 1, [2,3]);
        await check('category=Tea&q=%25', 0, 1, []);
    }
    console.log('Stock Overview passed for ' + size + ' products');
};
