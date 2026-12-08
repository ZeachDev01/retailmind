(() => {
    const table = document.querySelector('.queue-list table');
    const catalog = document.getElementById('replenishment-rows');
    if (!table || !catalog) return;
    const rows = JSON.parse(catalog.textContent);
    const search = document.getElementById('queue-search');
    const stock = document.getElementById('queue-stock');
    const sort = document.getElementById('queue-sort');
    const pageSize = document.getElementById('queue-page-size');
    const pageStatus = document.getElementById('queue-page-status');
    const pagination = document.getElementById('queue-pagination');
    const actions = document.getElementById('queue-actions');
    const actionsTrigger = document.getElementById('queue-actions-trigger');
    const actionsMenu = document.getElementById('queue-actions-menu');
    const priority = { 'Out of stock': 0, 'Low stock': 1, 'In stock': 2 };
    const originalOrder = new Map(rows.map((row, index) => [row, index]));
    let lastSort;
    let currentPage = 1;

    if (actions && actionsTrigger && actionsMenu) {
        const setActionsOpen = open => {
            actionsMenu.hidden = !open;
            actionsTrigger.setAttribute('aria-expanded', String(open));
            if (open) actionsMenu.querySelector('[role="menuitem"]')?.focus();
        };
        actionsTrigger.addEventListener('click', () => setActionsOpen(actionsMenu.hidden));
        document.addEventListener('click', event => {
            if (!actions.contains(event.target)) setActionsOpen(false);
        });
        actions.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                setActionsOpen(false);
                actionsTrigger.focus();
            }
        });
    }

    const escape = value => String(value ?? '').replace(/[&<>"]/g, character => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'})[character]);

    function renderRow(item) {
        const stockClass = {'Out of stock':'tag-danger','Low stock':'tag-warning','In stock':'tag-success'}[item.stock];
        const rowClass = item.stock.toLowerCase().replace(/\s+/g, '-');
        const forecast = item.forecast;
        const forecastDetails = forecast ? `<details class="queue-details"><summary>Forecast details</summary>
            <strong class="queue-basis">Demand Forecast</strong><p class="queue-reason">${escape(forecast.explanation)}</p>
            <p class="queue-recommended">Recommended buying quantity: <strong>${Number(forecast.recommended)} units</strong></p>
            <p class="queue-forecast-status">${escape(forecast.status)}</p>
            ${forecast.model ? `<small class="queue-model muted" style="display:block;">Model: ${escape(forecast.model)}</small>` : ''}
            ${forecast.limitation ? `<small class="queue-limitations muted" style="display:block;">${escape(forecast.limitation)}</small>` : ''}
            ${forecast.origin ? `<span class="${forecast.origin === 'Demo origin' ? 'muted' : 'tag-warning'}">${escape(forecast.origin)}</span>` : ''}
            </details>` : '';
        const onHandLabel = [item.onHand + ' ' + item.baseUnit, item.breakdown, item.expired].filter(Boolean).join('\n');
        const stockDetails = [item.breakdown, item.expired].filter(Boolean).map(label => `<small class="muted queue-stock-breakdown">${escape(label)}</small>`).join('');
        const demand = item.expectedSales === null ? '<span class="muted">Not available yet</span>'
            : `<strong class="queue-number">${Number(item.expectedSales)}</strong> <small class="muted">units</small><small class="muted queue-forecast-period">${escape([item.forecastPeriod, item.forecastContext].join(' · '))}</small>`;
        return `<tr class="queue-item queue-${escape(rowClass)}" data-stock="${escape(item.stock)}" data-name="${escape(item.name)}" data-sku="${escape(item.sku)}" data-on-hand="${Number(item.onHand)}" data-quantity="${Number(item.quantity)}" data-expected-sales="${escape(item.expectedSales)}" data-forecast-period="${escape(item.forecastPeriod)}">
            <td><div class="queue-product-cell"><div class="queue-product-identity"><a class="queue-product" href="products.php?q=${encodeURIComponent(item.sku || '')}">${escape(item.name)}</a><small class="muted queue-sku">${escape(item.sku)}</small></div><span class="queue-priority ${escape(stockClass)}">${escape(item.stock)}</span>${forecastDetails}</div></td>
            <td data-on-hand-label="${escape(onHandLabel)}"><strong class="queue-number ${item.onHand <= 0 ? 'queue-out' : ''}">${Number(item.onHand)}</strong> <small class="muted">${escape(item.baseUnit)}</small>${stockDetails}</td>
            <td><span class="info-tooltip queue-stock-tooltip"><button class="info-tooltip-trigger" type="button" aria-describedby="queue-stock-rule-${Number(item.id)}"><strong class="queue-number">${Number(item.quantity)}</strong> <small class="muted">${escape(item.baseUnit)}</small></button><span class="tooltip-box no-print" id="queue-stock-rule-${Number(item.id)}" role="tooltip">Reorder level: ${Number(item.reorder)} units + Safety stock: ${Number(item.safety)} units</span></span></td>
            <td>${demand}</td></tr>`;
    }

    function update() {
        const query = search.value.trim().toLocaleLowerCase();
        const sortChanged = sort.value !== lastSort;
        if (sortChanged) {
            lastSort = sort.value;
            rows.sort((a, b) => {
                if (sort.value === 'name') return a.name.localeCompare(b.name);
                if (sort.value === 'stock') return Number(a.onHand) - Number(b.onHand);
                if (sort.value === 'quantity') return Number(b.quantity) - Number(a.quantity);
                return priority[a.stock] - priority[b.stock]
                    || Number(a.onHand) - Number(b.onHand)
                    || originalOrder.get(a) - originalOrder.get(b);
            });
        }
        const filtered = rows.filter(row => {
            const matchesQuery = `${row.name} ${row.sku}`.toLocaleLowerCase().includes(query);
            let matchesStock = true;
            if (stock.value === 'needs_replenishment') {
                matchesStock = Number(row.quantity) > 0 || row.stock === 'Out of stock' || row.stock === 'Low stock';
            } else if (stock.value) {
                matchesStock = row.stock === stock.value;
            }
            return matchesQuery && matchesStock;
        });
        const size = Number(pageSize?.value) || filtered.length || 1;
        const pages = Math.max(1, Math.ceil(filtered.length / size));
        currentPage = Math.min(currentPage, pages);
        const start = (currentPage - 1) * size;
        table.tBodies[0].innerHTML = filtered.slice(start, start + size).map(renderRow).join('');
        table.replenishmentRows = rows;
        document.getElementById('queue-results').textContent = pageSize
            ? `Showing ${filtered.length ? start + 1 : 0}–${Math.min(start + size, filtered.length)} of ${filtered.length} products`
            : `Showing ${filtered.length} of ${rows.length} products`;
        document.getElementById('queue-no-results').hidden = filtered.length !== 0;
        if (pageStatus) pageStatus.textContent = `Page ${currentPage} of ${pages}`;
        if (pagination) {
            RetailMindUI.renderPageButtons(pagination, currentPage, pages, page => {
                currentPage = page;
                update();
            });
        }
    }
    search.addEventListener('input', () => { currentPage = 1; update(); });
    [stock, sort].forEach(control => control.addEventListener('change', () => { currentPage = 1; update(); }));
    pageSize?.addEventListener('change', () => { currentPage = 1; update(); });
    window.addEventListener('beforeprint', () => { table.tBodies[0].innerHTML = rows.map(renderRow).join(''); });
    window.addEventListener('afterprint', update);
    update();
})();

// Auto-dismiss temporary replenishment notices after 2.5 seconds
(() => {
    const notices = document.querySelectorAll('.queue-temp-notice');
    if (!notices.length) return;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    window.setTimeout(() => {
        notices.forEach(notice => {
            notice.classList.add('is-fading');
            window.setTimeout(() => {
                if (notice.isConnected) notice.remove();
            }, reducedMotion ? 0 : 300);
        });
    }, 2500);
})();
