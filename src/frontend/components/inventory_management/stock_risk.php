<?php
$riskRows = $riskRows ?? [];
$riskError = $riskError ?? '';
$movementPeriod = $movementPeriod ?? \App\Inventory\StockMovementReader::period();
$criteria = [
    'fast' => ['green', 'lightning-charge', 'Sold on 10–30 days in the last 30 days.'],
    'slow' => ['orange', 'clock', 'Sold on 0–9 days in the last 30 days, with a sale in the last 90 days.'],
    'dead' => ['red', 'dash-circle', 'Stock on hand, but no sales in a full 90-day history.'],
    'limited' => ['slate', 'clock-history', 'Under 90 days of product history, or start date unknown.'],
    'stockout' => ['orange', 'box', 'Out of stock now or during the 90-day review. Fast/Slow and trend unavailable.'],
];
$movementLabels = ['fast' => 'Fast-Moving', 'slow' => 'Slow-Moving', 'dead' => 'Dead Stock', 'limited' => 'Limited history', 'stockout' => 'Stockout affected'];
$coverageLabels = ['complete' => '', 'partial' => 'Partial', 'unavailable' => 'History unavailable', 'unknown' => 'Coverage unknown'];
$coverageNote = '0 means no sales were recorded. A dash (—) means no figure is available. Partial means the product was created during the period. History unavailable means the period predates the product. Coverage unknown means the creation date is missing.';
$stockFlowColumns = ['balance' => 'Opening (reconstructed)', 'received' => 'Received', 'sale_out' => 'Sales stock movement', 'returns' => 'Returns to stock', 'other' => 'Corrections / other', 'remaining' => 'Closing stock (yesterday)'];
$calculationNotes = [
    'Sales are recorded before refunds or reversals; returns to stock are separate. Corrections / other includes stock issues and supplier pullouts. Forecast-only imports are excluded. Quantities use base units, including pieces sold in packs.',
    "Opening + received + sales stock movement + returns + corrections / other = closing. Balances are reconstructed from current recorded stock; missing movements and unrecorded losses can affect accuracy. Stock now includes today's recorded changes.",
];
$salesMismatchNote = 'Recorded sales and sales stock movements differ. Review the underlying records before relying on the balance.';
$movementStore = ['store_name' => 'Shalom Store'];
if (isset($pdo) && $pdo instanceof PDO && function_exists('get_store_settings')) {
    try {
        $movementStore = get_store_settings($pdo);
    } catch (\Throwable $e) {
        // Optional letterhead details must not block stock review.
    }
}
$movementWeeks = $movementPeriod['weeks'];
$weeklyTotals = array_fill(0, count($movementWeeks), 0);
$coverageCounts = ['complete' => 0, 'limited' => 0];
foreach ($riskRows as $row) {
    foreach ($row['weekly_sales'] ?? [] as $week => $units) {
        $weeklyTotals[$week] += (int)$units;
    }
    $coverage = array_column($row['sales_periods'], 'coverage');
    $key = array_diff($coverage, ['complete']) === [] ? 'complete' : 'limited';
    $coverageCounts[$key]++;
}
$topMovers = $riskRows;
usort($topMovers, static fn(array $a, array $b): int => $b['total_sales'] <=> $a['total_sales']);
$topMovers = array_slice($topMovers, 0, 5);
$movementChartData = [
    'weekly' => ['labels' => array_column($movementWeeks, 'label'), 'values' => $weeklyTotals],
    'top' => ['labels' => array_map(static fn(array $row): string => $row['product_name'], $topMovers),
        'values' => array_map(static fn(array $row): int => (int)$row['total_sales'], $topMovers)],
    'coverage' => ['labels' => ['Complete history', 'Limited history'],
        'values' => array_values($coverageCounts)],
];
?>
<div class="stock-risk" id="stock-risk">
    <?php if ($riskError !== ''): ?>
        <div class="message error"><span role="alert"><?= htmlspecialchars($riskError) ?></span></div>
    <?php else: ?>
    <div class="sr-records">
        <header class="sr-toolbar sr-heading">
            <div><h2>Stock Movement</h2><p class="sr-caption sr-period-label"><?= htmlspecialchars($movementPeriod['review_label']) ?> · 90-day review <span class="info-tooltip"><button class="info-tooltip-trigger" type="button" aria-label="About the review period" aria-describedby="movement-period-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button><span class="tooltip-box" id="movement-period-help" role="tooltip"><?= htmlspecialchars($movementPeriod['review_label']) ?>. Three consecutive 30-day periods ending yesterday in Philippine time. Today's sales are excluded.</span></span></p></div>
            <button type="button" class="btn btn-primary" id="movement-report"><i class="bi bi-printer" aria-hidden="true"></i>Generate Report</button>
        </header>
        <script type="application/json" id="movement-chart-data"><?= json_encode($movementChartData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
        <div class="sr-cards">
            <div class="overview-chart-card sr-weekly">
                <div class="overview-chart-header"><div><h3>Weekly movement</h3></div><span class="sr-caption">Units sold</span></div>
                <div class="sr-card-chart"><canvas id="movement-chart-weekly" role="img" aria-label="Units sold each week across all products"></canvas></div>
            </div>
            <div class="overview-chart-card">
                <div class="overview-chart-header"><div><h3>Fastest movers</h3></div><span class="sr-caption">90-day units sold</span></div>
                <div class="sr-card-chart"><canvas id="movement-chart-top" role="img" aria-label="Five products with the most units sold in 90 days"></canvas></div>
            </div>
            <div class="overview-chart-card">
                <div class="overview-chart-header"><div><h3>Product history</h3></div><span class="info-tooltip"><button class="info-tooltip-trigger" type="button" aria-label="About product history" aria-describedby="movement-coverage-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button><span class="tooltip-box" id="movement-coverage-help" role="tooltip">Complete history covers the full 90-day review. Limited history covers fewer than 90 days or has an unknown start date. Open product details for the reason.</span></span></div>
                <div class="sr-coverage">
                    <div class="sr-card-chart"><canvas id="movement-chart-coverage" role="img" aria-label="Products with enough or limited history for the 90-day review"></canvas></div>
                    <ul class="sr-coverage-counts">
                        <?php foreach ($movementChartData['coverage']['labels'] as $i => $coverageLabel): ?>
                            <li><span><?= htmlspecialchars($coverageLabel) ?></span><strong><?= (int)$movementChartData['coverage']['values'][$i] ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <div class="sr-tools">
            <label class="sr-search"><span class="sr-only">Search Stock Movement products</span><i class="bi bi-search" aria-hidden="true"></i><input type="search" id="risk-search" placeholder="Search products" aria-controls="risk-table-body" autocomplete="off"></label>
            <label><span class="sr-only">Stock</span><select id="movement-stock" aria-label="Stock"><option value="in-stock">With stock</option><option value="all">All products</option></select></label>
            <label><span class="sr-only">Status</span><select id="movement-status" aria-label="Status" aria-controls="risk-table-body"><option value="all">All statuses</option><?php foreach ($movementLabels as $kind => $label): ?><option value="<?= htmlspecialchars($kind) ?>"><?= htmlspecialchars($label) ?></option><?php endforeach; ?></select></label>
        </div>
        <p id="movement-report-status" class="sr-caption" role="status"></p>
        <label class="sr-mobile-sort" for="risk-sort-mobile">Sort products<select id="risk-sort-mobile" aria-label="Sort products"><option value="days">Selling days: low to high</option><option value="name">Product A–Z</option><option value="stock">Stock: high to low</option><option value="sales">Latest units sold: low to high</option></select></label>
        <div class="sr-mobile-status">Status <?php $statusGuideId = 'movement-status-mobile-help'; include __DIR__ . '/stock_movement_status_help.php'; ?></div>
        <div class="sr-table-scroll" role="region" aria-label="Stock Movement comparison table" tabindex="0">
        <table class="sr-table" data-no-smart-table data-no-ghost-rows>
            <thead><tr>
                <th scope="col" aria-sort="none"><button type="button" data-risk-sort="name">Product<i class="bi bi-arrow-down-up" aria-hidden="true"></i></button></th>
                <th scope="col" class="sr-num" aria-sort="none"><button type="button" data-risk-sort="stock">Stock<i class="bi bi-arrow-down-up" aria-hidden="true"></i></button></th>
                <th scope="col" class="sr-num" aria-sort="none"><button type="button" data-risk-sort="sales" aria-label="90-day sales, sort by latest units sold" title="Sort by latest units sold">90-day sales<i class="bi bi-arrow-down-up" aria-hidden="true"></i></button></th>
                <th scope="col" class="sr-num" aria-sort="ascending"><button type="button" data-risk-sort="days">Selling days<i class="bi bi-arrow-up" aria-hidden="true"></i></button><span class="info-tooltip"><button class="info-tooltip-trigger" type="button" aria-label="About selling days" aria-describedby="movement-days-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button><span class="tooltip-box" id="movement-days-help" role="tooltip">Distinct days with recorded sales in the latest 30 days. Multiple purchases on one day count as one day. Quantity sold is measured separately.</span></span></th>
                <th scope="col" class="sr-status-col">Status <?php $statusGuideId = 'movement-status-help'; include __DIR__ . '/stock_movement_status_help.php'; ?></th><th scope="col">Trend</th><th scope="col"><span class="sr-only">Product details</span></th>
            </tr></thead>
            <tbody id="risk-table-body">
            <?php foreach ($riskRows as $row):
                $id = (int)$row['product_id'];
                [$color, $icon, $criterion] = $criteria[$row['movement_kind']];
                $trendLabel = $row['trend'] === null ? 'Unavailable' : ($row['trend'] > 0 ? 'Nisaka' : ($row['trend'] < 0 ? 'Nihinay' : 'Pareho'));
                $trendIcon = $row['trend'] > 0 ? 'arrow-up-right' : ($row['trend'] < 0 ? 'arrow-down-right' : 'arrow-right');
            ?>
            <tr data-risk-row data-movement-status="<?= htmlspecialchars($row['movement_kind']) ?>" data-product-id="<?= $id ?>" data-name="<?= htmlspecialchars($row['product_name']) ?>" data-stock="<?= (int)$row['quantity_on_hand'] ?>" data-sales="<?= $row['recent_sales'] ?>" data-days="<?= $row['selling_days'] ?>" data-search="<?= htmlspecialchars(strtolower($row['product_name'] . ' ' . ($row['sku'] ?? '') . ' ' . ($row['category_name'] ?? ''))) ?>">
                <td><div class="sr-product"><button type="button" class="sr-product-link" data-risk-review="<?= $id ?>" aria-haspopup="dialog" aria-controls="movement-drawer" aria-expanded="false" aria-label="View details for <?= htmlspecialchars($row['product_name']) ?>"><?= htmlspecialchars($row['product_name']) ?></button><span><?= htmlspecialchars($row['sku'] ?? '') ?></span></div></td>
                <td class="sr-num" data-label="Stock"><?= number_format((int)$row['quantity_on_hand']) ?></td>
                <td class="sr-num" data-label="90-day sales"><?= array_diff(array_column($row['sales_periods'], 'coverage'), ['unavailable']) === [] ? '—' : number_format((int)$row['total_sales']) ?></td>
                <td class="sr-num" data-label="Selling days"><?= $row['selling_days'] ?><span class="sr-caption"> / 30</span></td>
                <td class="sr-status" data-label="Status"><span class="info-tooltip"><button type="button" class="info-tooltip-trigger sr-badge sr-<?= $color ?>" aria-label="<?= htmlspecialchars($row['movement_label']) ?> criteria for <?= htmlspecialchars($row['product_name']) ?>" aria-describedby="movement-criterion-<?= $id ?>"><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i><?= htmlspecialchars($row['movement_label']) ?></button><span class="tooltip-box" id="movement-criterion-<?= $id ?>" role="tooltip"><?= htmlspecialchars($criterion) ?></span></span></td>
                <td data-label="Trend"><span class="sr-trend"><?php if ($row['trend'] !== null): ?><i class="bi bi-<?= $trendIcon ?>" aria-hidden="true"></i><?= $trendLabel ?><?php else: ?><span aria-label="Trend unavailable">—</span><?php endif; ?></span></td>
                <td class="sr-row-action"><button type="button" class="sr-review" data-risk-review="<?= $id ?>" aria-label="Open details for <?= htmlspecialchars($row['product_name']) ?>" aria-haspopup="dialog" aria-expanded="false" aria-controls="movement-drawer"><i class="bi bi-chevron-right" aria-hidden="true"></i></button></td>
            </tr>
            <?php endforeach; ?>
            <tr id="risk-empty" <?= $riskRows ? 'hidden' : '' ?>><td colspan="7"><div class="sr-empty"><strong>No matching products</strong><p>Try another search, stock or status filter.</p></div></td></tr>
            </tbody>
        </table>
        </div>
        <nav class="sr-pagination" aria-label="Stock Movement pagination"><span id="risk-page-summary" role="status"></span><div class="rm-page-buttons"><span class="sr-units">Quantities in base units</span><button type="button" id="risk-previous" aria-label="Previous Stock Movement page"><i class="bi bi-chevron-left" aria-hidden="true"></i>Previous</button><span hidden id="risk-page-status"></span><span id="risk-page-numbers" class="rm-page-buttons"></span><button type="button" id="risk-next" aria-label="Next Stock Movement page">Next<i class="bi bi-chevron-right" aria-hidden="true"></i></button></div></nav>
    </div>
    <template id="movement-report-template">
        <main class="stock-risk sr-report">
            <header class="sr-report-letterhead">
                <div class="sr-report-brand"><strong><?= htmlspecialchars(trim((string)($movementStore['store_name'] ?? '')) ?: 'Shalom Store') ?></strong><span><?= htmlspecialchars(implode(' · ', array_filter(array_map('trim', [$movementStore['store_address'] ?? '', $movementStore['store_phone'] ?? '', $movementStore['store_email'] ?? ''])))) ?></span></div>
                <div class="sr-report-stamp"><span>Generated</span><strong></strong></div>
                <h1>Stock Movement Report</h1>
                <p class="sr-period-label"><?= htmlspecialchars($movementPeriod['review_label']) ?> · 90-day review</p>
                <p class="sr-report-scope"></p>
                <?php if (trim((string)($_SESSION['display_name'] ?? '')) !== ''): ?><p class="sr-report-preparer">Prepared by <?= htmlspecialchars($_SESSION['display_name']) ?></p><?php endif; ?>
            </header>
            <h2 class="sr-report-heading">Sales history</h2>
            <div class="sr-table-scroll" role="region" aria-label="Summary" tabindex="0">
                <table class="sr-table" aria-label="Stock Movement summary">
                    <colgroup span="2"></colgroup><colgroup span="3"></colgroup><colgroup span="2"></colgroup>
                    <thead>
                        <tr>
                            <th rowspan="2" scope="col">Product</th>
                            <th rowspan="2" scope="col" class="sr-num">Stock now</th>
                            <th colspan="3" scope="colgroup" class="sr-report-units">Units sold · Days with sales</th>
                            <th rowspan="2" scope="col">Status</th>
                            <th rowspan="2" scope="col">Trend</th>
                        </tr>
                        <tr>
                            <?php foreach (array_reverse($movementPeriod['windows']) as $window): ?>
                                <th scope="col" class="sr-num sr-report-period"><?= htmlspecialchars($window['label']) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($riskRows as $row):
                            [$color, $icon] = $criteria[$row['movement_kind']];
                            $trend = $row['trend'];
                            $trendIcon = $trend > 0 ? 'arrow-up-right' : ($trend < 0 ? 'arrow-down-right' : 'arrow-right');
                        ?>
                        <tr data-product-id="<?= (int)$row['product_id'] ?>">
                            <th scope="row"><div class="sr-product"><?= htmlspecialchars($row['product_name']) ?><span><?= htmlspecialchars($row['sku'] ?? '') ?></span></div></th>
                            <td class="sr-num"><?= number_format((int)$row['quantity_on_hand']) ?></td>
                            <?php foreach ($row['sales_periods'] as $salesPeriod):
                                $coverageLabel = ['complete' => '', 'partial' => 'Partial', 'unavailable' => 'No history', 'unknown' => 'Unknown'][$salesPeriod['coverage']];
                            ?>
                                <td class="sr-num">
                                    <?= $salesPeriod['units_sold'] === null ? '—' : number_format($salesPeriod['units_sold']) ?>
                                    <?php if ($salesPeriod['selling_days'] !== null): ?><span class="sr-caption"><?= $salesPeriod['selling_days'] ?> <?= $salesPeriod['selling_days'] === 1 ? 'day' : 'days' ?></span><?php endif; ?>
                                    <?php if ($coverageLabel !== ''): ?><span class="sr-caption"><?= htmlspecialchars($coverageLabel) ?></span><?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                            <td><span class="sr-badge sr-<?= $color ?>"><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i><?= htmlspecialchars($row['movement_label']) ?></span></td>
                            <td><span class="sr-trend"><?php if ($trend === null): ?><span aria-label="Trend unavailable">—</span><?php else: ?><i class="bi bi-<?= $trendIcon ?>" aria-hidden="true"></i><?= $trend > 0 ? 'Nisaka' : ($trend < 0 ? 'Nihinay' : 'Pareho') ?><?php endif; ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <h2 class="sr-report-heading">Stock flow <span class="sr-caption">· <?= htmlspecialchars($movementPeriod['label']) ?></span></h2>
            <div class="sr-table-scroll" role="region" aria-label="Stock flow" tabindex="0">
                <table class="sr-table" aria-label="Stock flow for the latest 30 days">
                    <thead><tr>
                        <th scope="col">Product</th>
                        <?php foreach (['Opening', 'Received', 'Sales (−)', 'Returned', 'Other (+/−)', 'Closing'] as $label): ?><th scope="col" class="sr-num"><?= htmlspecialchars($label) ?></th><?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($riskRows as $row): ?>
                            <tr data-product-id="<?= (int)$row['product_id'] ?>">
                                <th scope="row"><div class="sr-product"><?= htmlspecialchars($row['product_name']) ?><span><?= htmlspecialchars($row['sku'] ?? '') ?></span>
                                    <?php if (-$row['sale_out'] !== $row['recent_sales']): ?><span>Sales and stock movement differ. Review records.</span><?php endif; ?>
                                </div></th>
                                <?php foreach ($stockFlowColumns as $key => $label): ?><td class="sr-num"><?= number_format($row[$key]) ?></td><?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <section class="sr-report-notes">
                <h2 class="sr-report-heading">Notes</h2>
                <p class="sr-caption"><strong>Figures.</strong> Base units, packs converted. Sales end yesterday (PHT), before refunds; stock now includes today. Days count dates with sales. Forecast-only imports are excluded.</p>
                <p class="sr-caption"><strong>Key.</strong> 0 = no recorded sales; — = unavailable. Partial = created during period; No history = before creation; Unknown = creation date missing.</p>
                <p class="sr-caption"><strong>Status.</strong> Latest 30 days: Fast = 10–30 selling days; Slow = 0–9, with sales in 90 days. Dead Stock = stock remaining, no sales in full 90-day history. Limited history or stockouts restrict classification; eligible Dead Stock takes precedence.</p>
                <p class="sr-caption"><strong>Trend.</strong> Nisaka / Nihinay / Pareho = selling days above / below / equal to the prior two-period average. — = limited history or stockouts.</p>
                <p class="sr-caption"><strong>Balance.</strong> Opening + received + sales (−) + returned + other = closing yesterday. Other includes corrections, stock issues and pullouts. Balances are reconstructed; missing records or losses affect accuracy. Review flagged sales mismatches.</p>
            </section>
        </main>
    </template>
    <?php foreach ($riskRows as $row):
        $id = (int)$row['product_id'];
        [$color, $icon, $criterion] = $criteria[$row['movement_kind']];
    ?>
    <template id="risk-detail-<?= $id ?>"><article class="sr-detail">
        <header class="sr-detail-heading"><h3 id="movement-detail-title"><?= htmlspecialchars($row['product_name']) ?></h3><p class="sr-caption"><?= htmlspecialchars($row['sku'] ?? '') ?> · <?= htmlspecialchars($row['category_name'] ?? 'Uncategorized') ?></p></header>
        <div class="sr-detail-status"><span class="sr-badge sr-<?= $color ?>"><i class="bi bi-<?= $icon ?>" aria-hidden="true"></i><?= htmlspecialchars($row['movement_label']) ?></span></div>
        <div class="sr-stock-now"><span>Stock now</span><strong><?= number_format((int)$row['quantity_on_hand']) ?></strong></div>
        <section class="sr-detail-section" data-screen-only><h4>Weekly sales <span class="sr-caption">· 13 weeks</span></h4>
            <div class="sr-detail-chart"><canvas aria-hidden="true" data-movement-weekly="<?= htmlspecialchars(json_encode($row['weekly_sales'])) ?>"></canvas></div>
            <p class="sr-caption">Units sold each week. A blank week has no figure, not zero sales.</p>
            <table class="sr-only"><caption>Weekly sales in base units</caption><thead><tr><th scope="col">Week of</th><th scope="col">Units sold</th></tr></thead><tbody>
            <?php foreach ($movementPeriod['weeks'] as $week => $weekRange): ?>
                <tr><th scope="row"><?= htmlspecialchars($weekRange['label']) ?></th><td><?= $row['weekly_sales'][$week] === null ? 'No figure' : number_format($row['weekly_sales'][$week]) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <section class="sr-detail-section">
            <p class="sr-caption sr-coverage-note"><?= htmlspecialchars($coverageNote) ?></p>
            <?php if ($row['trend'] !== null): ?><p class="sr-trend-basis"><?= $row['selling_days'] ?> selling days now · <?= number_format($row['previous_average'], 1) ?> average in the previous two periods.</p><?php endif; ?>
        </section>
        <section class="sr-detail-section"><h4>Stock flow <span class="sr-caption">· Latest 30 days</span></h4><dl class="sr-flow">
            <?php foreach ($stockFlowColumns as $key => $label): ?>
            <div><dt><?= $label ?></dt><dd><?= number_format($row[$key]) ?></dd></div>
            <?php endforeach; ?>
        </dl></section>
        <p class="sr-history-note"><?= htmlspecialchars($row['history_note']) ?></p>
        <?php if (-$row['sale_out'] !== $row['recent_sales']): ?><p class="sr-history-note"><?= htmlspecialchars($salesMismatchNote) ?></p><?php endif; ?>
        <details class="sr-calculation"><summary>Calculation basis</summary><p><?= htmlspecialchars($criterion) ?></p><?php foreach ($calculationNotes as $note): ?><p><?= htmlspecialchars($note) ?></p><?php endforeach; ?></details>
        <footer class="sr-caption sr-detail-footer">Through <?= htmlspecialchars((new DateTimeImmutable($movementPeriod['end']))->modify('-1 day')->format('M j, Y')) ?> · Philippine time</footer>
    </article></template>
    <?php endforeach; ?>
    <dialog id="movement-drawer" class="sr-drawer" aria-labelledby="movement-detail-title"><div class="sr-drawer-bar"><span class="sr-caption">Product details</span><button type="button" class="sr-review" id="movement-drawer-close" aria-label="Close product details" autofocus><i class="bi bi-x-lg" aria-hidden="true"></i></button></div><div id="movement-detail-body"></div></dialog>
    <?php endif; ?>
</div>
