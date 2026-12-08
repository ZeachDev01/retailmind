<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/backend/bootstrap/app.php';
require_once dirname(__DIR__, 3) . '/backend/includes/csrf.php';
require_once dirname(__DIR__, 3) . '/backend/includes/theme.php';
require_once dirname(__DIR__, 3) . '/backend/includes/auth.php';
require_once dirname(__DIR__, 3) . '/backend/includes/functions.php';

use App\Core\Session;
use App\Support\OperatorAlert;
use App\Forecasting\DemandForecastService;
use App\Forecasting\CandidateEvaluationService;
use App\Forecasting\ReplenishmentQueueService;

Session::start();
require_role(['admin', 'super_admin', 'inventory_manager']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$pageTitle = 'Replenishment Recommendations';
$error = '';
$activeModelVersion = '';
$isDemo = false;
$demoSource = '';
$isProduction = false;
$queueUnavailable = false;
$demoReplay = null;
$isHistoricalDemo = false;
$canReceive = has_capability(\App\Authorization\RoleCapabilityPolicy::MUTATE_INVENTORY);

$jobId = null;
$coverage = null;
try {
    $forecastService = new DemandForecastService($pdo, new CandidateEvaluationService($pdo), new ReplenishmentQueueService($pdo));
    $jobId = $forecastService->getLatestUsableJobId() ?? $forecastService->getLatestSuccessfulJobId();
    $coverage = $forecastService->getCoverage($jobId);

    $queue = [];
    if ($jobId) {
        $jobMeta = $forecastService->getJobMetadata($jobId);
        $activeModelVersion = $jobMeta['model_version'] ?? '';
        $isDemo = $jobMeta['is_demo'] ?? false;
        $demoSource = $jobMeta['source_label'] ?? '';
        $isProduction = ($jobMeta['dataset_kind'] ?? null) === 'store';
    }
} catch (Throwable $e) {
    $jobId = null;
    $error = OperatorAlert::message($e, 'Forecast unavailable. Showing stock-rule guidance.');
}

try {
    $queue = (new ReplenishmentQueueService($pdo))->getRecommendations($jobId);
} catch (Throwable $e) {
    $error = OperatorAlert::message($e, 'Forecast unavailable. Showing stock-rule guidance.');
    try {
        $queue = (new ReplenishmentQueueService($pdo))->getRecommendations();
    } catch (Throwable $stockError) {
        $queue = [];
        $queueUnavailable = true;
        $error = OperatorAlert::message($stockError, 'Could not load replenishment recommendations. Reload the page or tell your Administrator.');
    }
}

try {
    $demoSettings = $pdo->query("SELECT setting_key,setting_value FROM platform_settings
        WHERE setting_key IN ('demo_import_metadata','demo_replay_result')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $demoReplay = json_decode($demoSettings['demo_replay_result'] ?? '', true);
    $demoMetadata = json_decode($demoSettings['demo_import_metadata'] ?? '', true);
    if ($queue && !$queueUnavailable && ($demoReplay['kind'] ?? null) === 'm5_historical'
        && ($demoMetadata['source_kind'] ?? null) === 'm5_daily'
        && preg_match('/^retailmind_demo_[a-z0-9_]+$/D', (string)$pdo->query('SELECT DATABASE()')->fetchColumn())) {
        $historical = array_column((new ReplenishmentQueueService($pdo))->getReplayPreview((int)$demoReplay['preview_job']), null, 'product_id');
        foreach ($queue as &$item) {
            $saved = $historical[$item['product_id']] ?? [];
            if (empty($saved['complete_forecast'])) continue;
            $origin = new DateTimeImmutable($saved['forecast_origin']);
            $item['expected_sales_28_day'] = $saved['forecast_28_day'];
            $item['expected_sales_period'] = $origin->modify('+1 day')->format('Y-m-d') . ' – ' . $origin->modify('+28 days')->format('Y-m-d');
            $item['expected_sales_context'] = 'Historical demo · unapproved';
            $isHistoricalDemo = true;
        }
        unset($item);
    }
} catch (Throwable $e) {
    $error = OperatorAlert::message($e, 'Historical preview unavailable. Showing stock-rule guidance.');
}

$stockPriority = ['Out of stock' => 0, 'Low stock' => 1, 'In stock' => 2];
usort($queue, static fn (array $a, array $b): int =>
    ($stockPriority[$a['stock_status']] <=> $stockPriority[$b['stock_status']])
    ?: ($a['current_stock'] <=> $b['current_stock'])
    ?: ($a['product_id'] <=> $b['product_id']));
$stockCounts = array_count_values(array_column($queue, 'stock_status'));
$outOfStockCount = (int)($stockCounts['Out of stock'] ?? 0);
$lowStockCount = (int)($stockCounts['Low stock'] ?? 0);
$inStockCount = (int)($stockCounts['In stock'] ?? 0);
$totalSuggestedUnits = (int)array_sum(array_column($queue, 'stock_rule_quantity'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?> - RetailMind</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/style.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/replenishment.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/replenishment.css')) ?>">
    <script src="<?= htmlspecialchars(app_url('assets/js/report-print-preview.js')) ?>" defer></script>
    <script src="<?= htmlspecialchars(app_url('assets/js/replenishment-pdf.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/replenishment-pdf.js')) ?>" defer></script>
    <script src="<?= htmlspecialchars(app_url('assets/js/replenishment.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/replenishment.js')) ?>" defer></script>
    <?php require_once __DIR__ . '/../report/forecast_ui.php'; ?>
</head>
<body class="forecast-workspace replenishment-page">
<div class="app-shell">
    <?php include __DIR__ . '/../sidebar.php'; ?>
    <main class="main-content">
        <header class="page-heading">
            <div>
                <h1>Replenishment Recommendations</h1>
            </div>
        </header>

        <section class="queue-summary" role="region" aria-label="Stock health overview">
            <div class="queue-stat queue-out-of-stock">
                <div class="queue-stat-icon-wrap" aria-hidden="true"><i class="bi bi-exclamation-octagon-fill"></i></div>
                <div class="queue-stat-content">
                    <div class="queue-stat-label">Out of Stock</div>
                    <strong class="queue-stat-number"><?= $outOfStockCount ?></strong>
                </div>
            </div>
            <div class="queue-stat queue-low-stock">
                <div class="queue-stat-icon-wrap" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <div class="queue-stat-content">
                    <div class="queue-stat-label">Low Stock</div>
                    <strong class="queue-stat-number"><?= $lowStockCount ?></strong>
                </div>
            </div>
            <div class="queue-stat queue-in-stock">
                <div class="queue-stat-icon-wrap" aria-hidden="true"><i class="bi bi-check-circle-fill"></i></div>
                <div class="queue-stat-content">
                    <div class="queue-stat-label">In Stock</div>
                    <strong class="queue-stat-number"><?= $inStockCount ?></strong>
                </div>
            </div>
            <div class="queue-stat queue-suggested-total">
                <div class="queue-stat-icon-wrap" aria-hidden="true"><i class="bi bi-cart-check-fill"></i></div>
                <div class="queue-stat-content">
                    <div class="queue-stat-label">Suggested to Buy</div>
                    <strong class="queue-stat-number"><?= number_format($totalSuggestedUnits) ?> <small>units</small></strong>
                </div>
            </div>
        </section>

            <?php if ($error): ?>
                <div class="alert tag-warning" role="note" data-rm-alert-processed="1">
                    <span><?= htmlspecialchars($error) ?></span>
                    <a class="btn btn-secondary no-print" href="replenishment_queue.php">Reload</a>
                </div>
            <?php endif; ?>

            <?php if ($coverage && $coverage['latest_attempt_status'] !== 'failed' && $coverage['forecast_backed_count'] > 0 && $coverage['stock_rule_count'] > 0): ?>
                <p class="muted"><?= (int)$coverage['forecast_backed_count'] ?> products use forecasts · <?= (int)$coverage['stock_rule_count'] ?> use stock rules. <a href="../report/forecast_exceptions.php">Review exclusions</a> <?php forecast_help('queue-coverage-help', $coverage['coverage_summary_text'], 'About forecast coverage'); ?></p>
            <?php endif; ?>

            <?php if ($isDemo): ?>
                <p class="muted"><span class="badge tag-info">Demo Mode</span> Demo: <?= htmlspecialchars($demoSource) ?> historical sales. Current stock and planning settings are demonstration inputs, not source observations. No Store accuracy is established.</p>
            <?php elseif ($isProduction): ?>
                <p class="muted"><span class="badge tag-light">Production forecast</span> Store demand forecast from approved model <?= htmlspecialchars($activeModelVersion) ?>.</p>
            <?php endif; ?>
            <?php if ($isHistoricalDemo): ?>
                <p class="tag-warning" role="status">Historical M5 demo: expected sales use the original 2016 dates shown in each row. Stock is illustrative. These predictions are unapproved and are not current Store forecasts. <a href="../report/forecast_replay.php">Compare predictions with actual sales</a>.</p>
            <?php elseif ($demoReplay): ?>
                <p class="tag-warning">Experimental forecasts are not approved. This page retains stock-rule guidance. <a href="../report/forecast_replay.php">Compare historical predictions and review the Demo</a>.</p>
            <?php endif; ?>
            <section class="queue-panel" id="queue-products" tabindex="-1">
                    <?php if ($queueUnavailable): ?>
                        <p>Recommendations could not be loaded. Reload to try again.</p>
                    <?php elseif (empty($queue)): ?>
                        <div class="empty-state">
                            <i class="bi bi-inbox empty-state-icon" aria-hidden="true"></i>
                            <p>No active products available for recommendations.</p>
                        </div>
                    <?php else: ?>
                        <div class="queue-filters no-print" role="search" aria-label="Filter recommendations">
                            <label class="queue-search">Search products<div><i class="bi bi-search" aria-hidden="true"></i><input id="queue-search" type="search" placeholder="Product name or SKU…"></div></label>
                            <label>Stock status<select id="queue-stock"><option value="" selected>All statuses</option><option value="needs_replenishment">🔵 Needs replenishment</option><option value="Out of stock">🔴 Out of stock</option><option value="Low stock">🟡 Low stock</option><option value="In stock">🟢 In stock</option></select></label>
                            <label>Sort by<select id="queue-sort"><option value="priority">Stock priority</option><option value="name">Product name</option><option value="stock">Lowest stock</option><option value="quantity">Stock-rule quantity</option></select></label>
                            <div class="queue-actions" id="queue-actions">
                                <button class="btn btn-secondary" id="queue-actions-trigger" type="button" aria-expanded="false" aria-controls="queue-actions-menu" aria-haspopup="menu">Actions</button>
                                <div class="queue-actions-menu" id="queue-actions-menu" role="menu" hidden>
                                    <a class="queue-actions-item queue-recalculate" id="queue-recalculate" role="menuitem" href="replenishment_queue.php?recalculate=1"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Recalculate</a>
                                    <?php if ($queue): ?>
                                        <button class="queue-actions-item queue-print" id="queue-download-pdf" type="button" role="menuitem"><i class="bi bi-printer" aria-hidden="true"></i> Print / Save as PDF</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="queue-list table-wrap" tabindex="0" role="region" aria-label="Replenishment recommendations">
                            <table class="table" data-no-smart-table>
                                <thead><tr>
                                    <th scope="col">Product</th><th scope="col">On hand <small class="muted queue-stock-breakdown">Saleable stock</small></th>
                                    <th scope="col">Stock-rule suggestion
                                        <span class="info-tooltip no-print">
                                            <button class="info-tooltip-trigger" type="button" aria-label="About stock-rule suggestions" aria-describedby="queue-stock-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button>
                                            <span class="tooltip-box" id="queue-stock-help" role="tooltip">Suggested units to buy at or below the reorder level: reorder level + safety stock − on hand, rounded up for the minimum order and package size. Review before buying. Recommendations do not place orders or change stock.</span>
                                        </span>
                                    </th>
                                    <th scope="col">Expected sales (28 days)
                                        <?php if ($isHistoricalDemo): ?><small class="muted queue-forecast-period">Historical M5 demo</small><?php endif; ?>
                                        <span class="info-tooltip no-print">
                                            <button class="info-tooltip-trigger" type="button" aria-label="About expected sales" aria-describedby="queue-sales-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button>
                                            <span class="tooltip-box" id="queue-sales-help" role="tooltip"><?= $isHistoricalDemo ? 'Saved historical M5 predictions for the dates shown, not current or approved Store forecasts.' : 'Estimated customer purchases, not a buying quantity. Requires a complete, current forecast from the approved model.' ?> The Inventory Manager decides how much to buy.</span>
                                        </span>
                                    </th>
                                </tr></thead>
                                <tbody>
                                </tbody>
                            </table>
                        </div>
                                    <?php
                                    $queueRows = array_map(static function (array $item) use ($isDemo): array {
                                        $baseUnit = (string)($item['base_unit'] ?? 'piece');
                                        $packs = (int)($item['pack_size'] ?? 0) > 1;
                                        $breakdown = $packs ? sprintf('%d pack%s + %d loose · %d %s/pack', $item['saleable_sealed_packs'], (int)$item['saleable_sealed_packs'] === 1 ? '' : 's', $item['saleable_loose_pieces'], $item['pack_size'], $baseUnit) : '';
                                        $expired = (int)$item['expired_quantity'] > 0
                                            ? sprintf('Expired: %d %s', $item['expired_quantity'], $baseUnit)
                                                . ($packs ? sprintf(' (%d pack%s + %d loose)', $item['expired_sealed_packs'], (int)$item['expired_sealed_packs'] === 1 ? '' : 's', $item['expired_loose_pieces']) : '')
                                            : '';
                                        $forecast = $item['basis'] === 'Demand Forecast' ? [
                                            'explanation' => $item['explanation'],
                                            'recommended' => (int)$item['recommended_quantity'],
                                            'status' => $item['forecast_status'],
                                            'model' => empty($item['model_version']) ? '' : $item['model_version'] . (!empty($item['job_id']) ? ' (run #' . (int)$item['job_id'] . ')' : ''),
                                            'limitation' => $item['limitation_marker'] ?? '',
                                            'origin' => !empty($item['forecast_origin']) && strtotime((string)$item['forecast_origin']) < strtotime('-3 days') ? ($isDemo ? 'Demo origin' : 'Stale forecast') : '',
                                        ] : null;
                                        return ['id' => (int)$item['product_id'], 'name' => $item['product_name'], 'sku' => $item['sku'],
                                            'stock' => $item['stock_status'], 'onHand' => (int)$item['current_stock'],
                                            'quantity' => (int)$item['stock_rule_quantity'], 'baseUnit' => $baseUnit,
                                            'expectedSales' => $item['expected_sales_28_day'] === null ? null : (int)$item['expected_sales_28_day'],
                                            'forecastPeriod' => $item['expected_sales_period'] ?? '',
                                            'forecastContext' => $item['expected_sales_context'] ?? (($item['readiness_level'] ?? '') . ' readiness'),
                                            'breakdown' => $breakdown, 'expired' => $expired, 'forecast' => $forecast,
                                            'reorder' => (int)$item['reorder_level'], 'safety' => (int)$item['safety_stock']];
                                    }, $queue);
                                    ?>
                        <script type="application/json" id="replenishment-rows"><?= json_encode($queueRows, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
                        <p id="queue-no-results" class="empty-state" hidden>No products match these filters.</p>
                        <footer class="queue-panel-footer rm-table-footer">
                            <span id="queue-results" role="status">Showing <?= count($queue) ?> of <?= count($queue) ?> products</span>
                            <label class="rm-page-size"><select id="queue-page-size" aria-label="Rows per page"><option>10</option><option selected>15</option><option>25</option><option>50</option><option>100</option></select></label>
                            <span hidden id="queue-page-status" aria-live="polite"></span>
                            <nav class="queue-pagination" id="queue-pagination" aria-label="Recommendation pages"></nav>
                        </footer>
                    <?php endif; ?>
            </section>
        </main>
    </div>
</body>
</html>
