<?php
// report/report_generation.php
// Refunds are counted on the refund issue date and linked to the original sale.
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/functions.php';
require_once __DIR__ . '/../../../backend/includes/csrf.php';
require_once __DIR__ . '/../../../backend/app/Services/PhilippineTime.php';
require_once __DIR__ . '/../../../backend/app/Services/GrossProfitService.php';
require_once __DIR__ . '/../../../backend/app/Forecasting/ForecastAggregateReader.php';
require_once __DIR__ . '/../../../backend/app/Forecasting/ForecastMetrics.php';

use App\Authorization\RoleCapabilityPolicy;
use App\Forecasting\ForecastMetrics;
use App\Services\GrossProfitService;
use App\Services\PhilippineTime;
use App\Services\ReportAccessService;
use App\Services\StoreShiftReportService;

require_once __DIR__ . '/../../../backend/app/Services/ReportAccessService.php';

require_capability(RoleCapabilityPolicy::VIEW_STORE_REPORTS);

$reportCatalog = ReportAccessService::catalogForRole((string)current_role());

function normalize_date(string $value, string $default): string
{
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date ? $date->format('Y-m-d') : $default;
}

function request_value(string $key, string $default = ''): string
{
    return trim((string)($_POST[$key] ?? $_GET[$key] ?? $default));
}

function gcash_report_selection(array $filters): array
{
    return [
        'period' => 'custom',
        'start_date' => $filters['from'],
        'end_date' => $filters['to'],
        'cashier_id' => $filters['cashier_id'],
        'type' => $filters['type'],
        'search' => $filters['search'],
    ];
}

function money_value($value): string
{
    return number_format((float)$value, 2);
}

function metric_value($value, int $decimals = 2): string
{
    return $value === null ? '-' : number_format((float)$value, $decimals);
}

function percentage_value($value, int $decimals = 2): string
{
    return $value === null ? '-' : number_format((float)$value, $decimals) . '%';
}

function send_csv(string $filename, array $rows, array $headers, bool $gcashFormat = false): void
{
    // Stage the complete file so write failures cannot deliver a partial report.
    $output = fopen('php://temp', 'w+');
    if ($output === false) throw new RuntimeException('Unable to stage export.');
    try {
        if ($gcashFormat && fwrite($output, "\xEF\xBB\xBF") !== 3) throw new RuntimeException('Unable to stage export.');
        if (fputcsv($output, $headers, ',', '"', '') === false) throw new RuntimeException('Unable to stage export.');
        foreach ($rows as $row) {
            $cells = array_map(static function ($header) use ($row, $gcashFormat): string {
                $value = $row[$header] ?? '';
                return is_string($value) && ($gcashFormat || !is_numeric($value)) && preg_match('/^[\x00-\x20]*[=+@\-\t\r\n]/', $value) ? "'" . $value : (string)$value;
            }, $headers);
            if (fputcsv($output, $cells, ',', '"', '') === false) throw new RuntimeException('Unable to stage export.');
        }
        if (!rewind($output)) throw new RuntimeException('Unable to stage export.');
    } catch (Throwable $exception) {
        fclose($output);
        throw $exception;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
    header('Cache-Control: no-store');
    fpassthru($output);
    fclose($output);
    exit;
}

function product_filters(array $filters, string $alias = 'p'): array
{
    $where = [];
    $params = [];

    if ($filters['product_id'] > 0) {
        $where[] = "{$alias}.product_id = ?";
        $params[] = $filters['product_id'];
    }

    if ($filters['category_id'] > 0) {
        $where[] = "{$alias}.category_id = ?";
        $params[] = $filters['category_id'];
    }

    return [$where, $params];
}

function run_report(PDO $pdo, string $report, array $filters): array
{
    if (class_exists(\App\Services\ReportAccessService::class)) {
        \App\Services\ReportAccessService::enforceAccess(function_exists('current_role') ? current_role() : null, $report);
    }
    if ($report === 'cashier_shifts') {
        $shiftReport = (new StoreShiftReportService($pdo))->report((string)current_role(), $filters);
        $money = static fn($amount): string => '₱' . number_format((float)$amount, 2);
        $headers = ['Shift / Date', 'Cashier / Register', 'Status', 'Sales', 'Refunds', 'Expected Cash', 'Counted Cash', 'Variance'];
        $rows = [];
        foreach ($shiftReport['rows'] as $shift) {
            $legacy = $shift['Shift ID'] === '';
            $pending = $shift['Status'] === 'open' ? 'Pending' : '—';
            $status = match (true) {
                $legacy => 'Legacy',
                !empty($shift['reviewed_at']) => 'Reviewed',
                !empty($shift['variance_review_required']) => 'Needs review',
                default => ucfirst($shift['Status']),
            };
            $rows[] = array_combine($headers, [
                $legacy ? $shift['Record'] . ' · ' . $shift['Date'] : '#' . $shift['Shift ID'] . ' · ' . $shift['Opened At'],
                $shift['Cashier'] . "\n" . $shift['Register'], $status,
                $money($shift['Total Sales']), $money($shift['Total Refunds']),
                $shift['Expected Cash'] === '' ? '—' : $money($shift['Expected Cash']),
                $shift['Counted Cash'] === '' ? $pending : $money($shift['Counted Cash']),
                $shift['Variance'] === '' ? $pending : $money($shift['Variance']),
            ]);
        }
        $totals = $shiftReport['totals'];
        $metrics = $rows ? [
            'Transactions' => number_format((int)$totals['Sale Count']),
            'Total Sales' => $money($totals['Total Sales']), 'Total Refunds' => $money($totals['Total Refunds']),
            'Cash In' => $money($totals['Cash In']), 'Cash Out' => $money($totals['Cash Out']),
            'Safe Drops' => $money($totals['Safe Drops']),
        ] : [];
        return ['headers' => $headers, 'rows' => $rows, 'metrics' => $metrics];
    }
    if ($report === 'gcash_transactions') {
        $headers = ['Date / Time', 'Reference No.', 'Type', 'Principal', 'Fee', 'Fee Location', 'Status', 'Cashier', 'Shift', 'Service Cash Movement', 'Wallet Movement', 'Record Basis', 'Legacy Reference Amount'];
        $rows = [];
        $selection = gcash_report_selection($filters);
        foreach ((new \App\GCash\GCashActivityScopeReport($pdo))->adminTransactions($selection) as $row) {
            $rows[] = array_combine($headers, [$row['time_formatted'], $row['reference_number'], $row['transaction_type'], $row['is_legacy'] ? 'Not recorded' : $row['principal_amount'], $row['is_legacy'] ? 'Not recorded' : $row['gross_fee'], $row['fee_location'] ?? 'Not recorded', $row['verification_status'], $row['cashier_name'] ?: $row['cashier_username'], $row['shift_id'] ?? 'Not recorded', $row['is_legacy'] ? 'Not recorded' : $row['service_cash_delta'], $row['is_legacy'] ? 'Not recorded' : $row['wallet_delta'], $row['is_legacy'] ? 'Legacy reference only' : 'Service exchange', $row['is_legacy'] ? $row['amount'] : null]);
        }
        return ['headers' => $headers, 'rows' => $rows];
    }
    $fromStart = $filters['from'] . ' 00:00:00';
    $toEnd = $filters['to'] . ' 23:59:59';
    [$productWhere, $productParams] = product_filters($filters);
    $productSql = $productWhere ? ' AND ' . implode(' AND ', $productWhere) : '';
    $saleUnitsSql = sales_units_sql($pdo, 'si');
    // Aggregate by sale line first so multiple partial refunds do not multiply
    // the original sold quantity or sales value in grouped sales reports.
    $refundJoin = 'LEFT JOIN (SELECT sale_item_id, SUM(subtotal) AS refunded_amount
                    FROM cash_refund_items GROUP BY sale_item_id) refunds
                   ON refunds.sale_item_id = si.sale_item_id';

    switch ($report) {
        case 'refunds':
            $stmt = $pdo->prepare(
                "SELECT cr.refund_id, cr.sale_id, cr.created_at, u.display_name AS cashier,
                        cr.payment_method, cr.reason, cr.note, cri.quantity, cri.subtotal,
                        cri.disposition, COALESCE(p.barcode, p.sku) AS sku, p.product_name
                 FROM cash_refunds cr
                 JOIN cash_refund_items cri ON cri.refund_id = cr.refund_id
                 JOIN users u ON u.user_id = cr.cashier_id
                 JOIN products p ON p.product_id = cri.product_id
                 WHERE cr.created_at BETWEEN ? AND ? {$productSql}
                 ORDER BY cr.created_at DESC, cr.refund_id DESC, cri.refund_item_id"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Refund', 'Sale', 'Issued At', 'Cashier', 'Method', 'Reason', 'Note', 'SKU', 'Product', 'Quantity', 'Disposition', 'Amount'],
                'rows' => array_map(static fn($row) => [
                    'Refund' => (int)$row['refund_id'],
                    'Sale' => (int)$row['sale_id'],
                    'Issued At' => $row['created_at'],
                    'Cashier' => $row['cashier'],
                    'Method' => strtoupper((string)$row['payment_method']),
                    'Reason' => \App\Services\CashRefundService::REFUND_REASONS[(string)$row['reason']] ?? $row['reason'],
                    'Note' => $row['note'] ?? '',
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Quantity' => (int)$row['quantity'],
                    'Disposition' => ucfirst((string)$row['disposition']),
                    'Amount' => money_value($row['subtotal']),
                ], $stmt->fetchAll()),
            ];

        case 'sales_period':
            $granularity = in_array($filters['granularity'], ['daily', 'weekly', 'monthly'], true) ? $filters['granularity'] : 'daily';
            $isSqlite = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            if ($isSqlite) {
                $periodExprSales = [
                    'daily' => 'DATE(s.sale_date)',
                    'weekly' => "strftime('%Y-W%W', s.sale_date)",
                    'monthly' => "strftime('%Y-%m', s.sale_date)",
                ][$granularity];
                $periodExprRefunds = [
                    'daily' => 'DATE(cr.created_at)',
                    'weekly' => "strftime('%Y-W%W', cr.created_at)",
                    'monthly' => "strftime('%Y-%m', cr.created_at)",
                ][$granularity];
            } else {
                $periodExprSales = [
                    'daily' => 'DATE(s.sale_date)',
                    'weekly' => "CONCAT(YEAR(s.sale_date), '-W', LPAD(WEEK(s.sale_date, 1), 2, '0'))",
                    'monthly' => "DATE_FORMAT(s.sale_date, '%Y-%m')",
                ][$granularity];
                $periodExprRefunds = [
                    'daily' => 'DATE(cr.created_at)',
                    'weekly' => "CONCAT(YEAR(cr.created_at), '-W', LPAD(WEEK(cr.created_at, 1), 2, '0'))",
                    'monthly' => "DATE_FORMAT(cr.created_at, '%Y-%m')",
                ][$granularity];
            }

            $salesStmt = $pdo->prepare(
                "SELECT {$periodExprSales} AS period_label,
                        COUNT(DISTINCT s.sale_id) AS receipts,
                        COALESCE(SUM({$saleUnitsSql}), 0) AS units_sold,
                        COALESCE(SUM(si.subtotal), 0) AS total_sales,
                        MIN(s.sale_date) AS min_date
                 FROM sales s
                 JOIN sale_items si ON si.sale_id = s.sale_id
                 JOIN products p ON p.product_id = si.product_id
                 WHERE s.sale_date BETWEEN ? AND ? {$productSql}
                 GROUP BY period_label"
            );
            $salesStmt->execute(array_merge([$fromStart, $toEnd], $productParams));

            $refundsStmt = $pdo->prepare(
                "SELECT {$periodExprRefunds} AS period_label,
                        COALESCE(SUM(cri.subtotal), 0) AS refunds,
                        MIN(cr.created_at) AS min_date
                 FROM cash_refunds cr
                 JOIN cash_refund_items cri ON cri.refund_id = cr.refund_id
                 JOIN products p ON p.product_id = cri.product_id
                 WHERE cr.created_at BETWEEN ? AND ? {$productSql}
                 GROUP BY period_label"
            );
            $refundsStmt->execute(array_merge([$fromStart, $toEnd], $productParams));

            $periodMap = [];
            foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $label = (string)$row['period_label'];
                $periodMap[$label] = [
                    'period' => $label,
                    'receipts' => (int)$row['receipts'],
                    'units_sold' => (int)$row['units_sold'],
                    'total_sales' => (float)$row['total_sales'],
                    'refunds' => 0.0,
                    'min_date' => (string)$row['min_date'],
                ];
            }
            foreach ($refundsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $label = (string)$row['period_label'];
                if (!isset($periodMap[$label])) {
                    $periodMap[$label] = [
                        'period' => $label,
                        'receipts' => 0,
                        'units_sold' => 0,
                        'total_sales' => 0.0,
                        'refunds' => (float)$row['refunds'],
                        'min_date' => (string)$row['min_date'],
                    ];
                } else {
                    $periodMap[$label]['refunds'] = (float)$row['refunds'];
                    if (strcmp((string)$row['min_date'], $periodMap[$label]['min_date']) < 0) {
                        $periodMap[$label]['min_date'] = (string)$row['min_date'];
                    }
                }
            }

            uasort($periodMap, static function (array $a, array $b): int {
                $cmp = strcmp($b['min_date'], $a['min_date']);
                return $cmp !== 0 ? $cmp : strcmp($b['period'], $a['period']);
            });

            $rows = [];
            $sumReceipts = 0;
            $sumUnits = 0;
            $sumTotalSales = 0.0;
            $sumRefunds = 0.0;
            $sumNetSales = 0.0;

            foreach ($periodMap as $item) {
                $netSales = round($item['total_sales'] - $item['refunds'], 2);
                $sumReceipts += $item['receipts'];
                $sumUnits += $item['units_sold'];
                $sumTotalSales += $item['total_sales'];
                $sumRefunds += $item['refunds'];
                $sumNetSales += $netSales;

                $rows[] = [
                    'Period' => $item['period'],
                    'Receipts' => $item['receipts'],
                    'Units Sold' => $item['units_sold'],
                    'Total Sales' => money_value($item['total_sales']),
                    'Refunds' => money_value($item['refunds']),
                    'Net Sales' => money_value($netSales),
                ];
            }

            return [
                'headers' => ['Period', 'Receipts', 'Units Sold', 'Total Sales', 'Refunds', 'Net Sales'],
                'rows' => $rows,
                'metrics' => [
                    'Receipts' => number_format($sumReceipts),
                    'Units Sold' => number_format($sumUnits),
                    'Total Sales' => money_value($sumTotalSales),
                    'Refunds' => money_value($sumRefunds),
                    'Net Sales' => money_value($sumNetSales),
                ],
            ];

        case 'sales_product':
        case 'fast_moving':
            $order = 'units_sold DESC, total_sales DESC';
            $limit = $report === 'sales_product' ? '' : ' LIMIT 25';
            $stmt = $pdo->prepare(
                "SELECT COALESCE(p.barcode, p.sku) AS sku, p.product_name, COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        COALESCE(SUM({$saleUnitsSql}), 0) AS units_sold, COALESCE(SUM(si.subtotal), 0) AS total_sales,
                        COALESCE(SUM(refunds.refunded_amount), 0) AS refunds,
                        COUNT(DISTINCT s.sale_id) AS receipts
                 FROM sale_items si
                 {$refundJoin}
                 JOIN sales s ON s.sale_id = si.sale_id
                 JOIN products p ON p.product_id = si.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE s.sale_date BETWEEN ? AND ? {$productSql}
                 GROUP BY p.product_id, sku, p.product_name, category_name
                 ORDER BY {$order}{$limit}"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['SKU', 'Product', 'Category', 'Receipts', 'Units Sold', 'Total Sales', 'Refunds'],
                'rows' => array_map(static fn($row) => [
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Receipts' => (int)$row['receipts'],
                    'Units Sold' => (int)$row['units_sold'],
                    'Total Sales' => money_value($row['total_sales']),
                    'Refunds' => money_value($row['refunds']),
                ], $stmt->fetchAll()),
            ];

        case 'slow_moving':
            $stmt = $pdo->prepare(
                "SELECT COALESCE(p.barcode, p.sku) AS sku, p.product_name, COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        COALESCE(SUM(CASE WHEN s.sale_id IS NOT NULL THEN {$saleUnitsSql} ELSE 0 END), 0) AS units_sold,
                        COALESCE(SUM(CASE WHEN s.sale_id IS NOT NULL THEN si.subtotal ELSE 0 END), 0) AS total_sales,
                        COALESCE(SUM(CASE WHEN s.sale_id IS NOT NULL THEN refunds.refunded_amount ELSE 0 END), 0) AS refunds,
                        COUNT(DISTINCT s.sale_id) AS receipts
                 FROM products p
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 LEFT JOIN sale_items si ON si.product_id = p.product_id
                 {$refundJoin}
                 LEFT JOIN sales s ON s.sale_id = si.sale_id AND s.sale_date BETWEEN ? AND ?
                 WHERE 1=1 {$productSql}
                 GROUP BY p.product_id, sku, p.product_name, category_name
                 ORDER BY units_sold ASC, total_sales ASC, p.product_name
                 LIMIT 25"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['SKU', 'Product', 'Category', 'Receipts', 'Units Sold', 'Total Sales', 'Refunds'],
                'rows' => array_map(static fn($row) => [
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Receipts' => (int)$row['receipts'],
                    'Units Sold' => (int)$row['units_sold'],
                    'Total Sales' => money_value($row['total_sales']),
                    'Refunds' => money_value($row['refunds']),
                ], $stmt->fetchAll()),
            ];

        case 'sales_category':
            $stmt = $pdo->prepare(
                "SELECT COALESCE(c.category_name, 'Uncategorized') AS category_name, COUNT(DISTINCT p.product_id) AS products_sold,
                        COUNT(DISTINCT s.sale_id) AS receipts, COALESCE(SUM({$saleUnitsSql}), 0) AS units_sold,
                        COALESCE(SUM(si.subtotal), 0) AS total_sales,
                        COALESCE(SUM(refunds.refunded_amount), 0) AS refunds
                 FROM sale_items si
                 {$refundJoin}
                 JOIN sales s ON s.sale_id = si.sale_id
                 JOIN products p ON p.product_id = si.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE s.sale_date BETWEEN ? AND ? {$productSql}
                 GROUP BY category_name
                 ORDER BY total_sales DESC"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Category', 'Products Sold', 'Receipts', 'Units Sold', 'Total Sales', 'Refunds'],
                'rows' => array_map(static fn($row) => [
                    'Category' => $row['category_name'],
                    'Products Sold' => (int)$row['products_sold'],
                    'Receipts' => (int)$row['receipts'],
                    'Units Sold' => (int)$row['units_sold'],
                    'Total Sales' => money_value($row['total_sales']),
                    'Refunds' => money_value($row['refunds']),
                ], $stmt->fetchAll()),
            ];

        case 'sales_cashier':
            $stmt = $pdo->prepare(
                "SELECT u.display_name AS cashier, COUNT(DISTINCT s.sale_id) AS receipts,
                        COALESCE(SUM({$saleUnitsSql}), 0) AS units_sold, COALESCE(SUM(si.subtotal), 0) AS total_sales,
                        COALESCE(SUM(refunds.refunded_amount), 0) AS refunds
                 FROM sales s
                 JOIN users u ON u.user_id = s.cashier_id
                 LEFT JOIN sale_items si ON si.sale_id = s.sale_id
                 {$refundJoin}
                 LEFT JOIN products p ON p.product_id = si.product_id
                 WHERE s.sale_date BETWEEN ? AND ? {$productSql}
                 GROUP BY u.user_id, u.display_name
                 ORDER BY total_sales DESC"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Cashier', 'Receipts', 'Units Sold', 'Total Sales', 'Refunds'],
                'rows' => array_map(static fn($row) => [
                    'Cashier' => $row['cashier'],
                    'Receipts' => (int)$row['receipts'],
                    'Units Sold' => (int)$row['units_sold'],
                    'Total Sales' => money_value($row['total_sales']),
                    'Refunds' => money_value($row['refunds']),
                ], $stmt->fetchAll()),
            ];

        case 'low_stock':
            $stmt = $pdo->prepare(
                "SELECT COALESCE(p.barcode, p.sku) AS sku, p.product_name, COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        COALESCE(i.quantity_on_hand, 0) AS quantity_on_hand, COALESCE(p.reorder_level, 0) AS reorder_level,
                        CASE WHEN COALESCE(i.quantity_on_hand, 0) = 0 THEN 'Out of stock' ELSE 'Low stock' END AS stock_status
                 FROM products p
                 LEFT JOIN inventory i ON i.product_id = p.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE COALESCE(i.quantity_on_hand, 0) <= COALESCE(p.reorder_level, 0) {$productSql}
                 ORDER BY quantity_on_hand ASC, p.product_name"
            );
            $stmt->execute($productParams);
            return [
                'headers' => ['SKU', 'Product', 'Category', 'Current Stock', 'Reorder Level', 'Status'],
                'rows' => array_map(static fn($row) => [
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Current Stock' => (int)$row['quantity_on_hand'],
                    'Reorder Level' => (int)$row['reorder_level'],
                    'Status' => $row['stock_status'],
                ], $stmt->fetchAll()),
            ];

        case 'inventory_valuation':
            $productColumns = \App\Services\BatchAllocationEngine::getTableColumns($pdo, 'products');
            $batchColumns = \App\Services\BatchAllocationEngine::getTableColumns($pdo, 'product_batches');
            $knownProductSelect = isset($productColumns['cost_known']) ? 'p.cost_known' : '0 AS cost_known';
            $knownBatchSelect = isset($batchColumns['cost_known']) ? 'pb.cost_known' : 'NULL AS cost_known';
            $stmt = $pdo->prepare(
                "SELECT p.product_id, COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        COALESCE(i.quantity_on_hand, 0) AS quantity_on_hand,
                        p.cost_price, p.unit_price, {$knownProductSelect}
                 FROM products p
                 LEFT JOIN inventory i ON i.product_id = p.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE 1=1 {$productSql}
                 ORDER BY p.product_name ASC"
            );
            $stmt->execute($productParams);
            $products = $stmt->fetchAll();

            $batchesByProduct = [];
            try {
                $productJoin = $productWhere ? 'JOIN products p ON p.product_id = pb.product_id' : '';
                $batchStmt = $pdo->prepare(
                    "SELECT pb.batch_id, pb.product_id, pb.remaining_quantity, pb.cost_price AS batch_cost,
                            sr.cost_price AS sr_cost, sr.total_cost, sr.accepted_qty, {$knownBatchSelect}
                     FROM product_batches pb
                     {$productJoin}
                     LEFT JOIN stock_receiving sr ON sr.receiving_id = pb.receiving_id
                     WHERE pb.remaining_quantity > 0 {$productSql}
                     ORDER BY pb.batch_id ASC"
                );
                if ($batchStmt->execute($productParams)) {
                    foreach ($batchStmt as $b) {
                        $batchesByProduct[(int)$b['product_id']][] = $b;
                    }
                }
            } catch (\Throwable $e) {
                $batchesByProduct = [];
            }

            $headers = [
                'SKU', 'Product', 'Category', 'Current Stock', 'Cost Price', 'Retail Price',
                'Profit', 'Recorded Value', 'Estimated Value', 'Cost Missing Qty',
                'Valuation Basis', 'Valuation Status'
            ];

            $rows = [];
            $totalRecorded = 0.0;
            $totalEstimated = 0.0;
            $totalCostMissing = 0;
            $hasAnyMismatch = false;

            foreach ($products as $row) {
                $pId = (int)$row['product_id'];
                $currentStock = (int)$row['quantity_on_hand'];
                $catalogCost = \App\Inventory\ProductCost::known($row) ? (float)$row['cost_price'] : null;
                $unitPrice = $row['unit_price'] !== null ? (float)$row['unit_price'] : 0.0;
                $batches = $batchesByProduct[$pId] ?? [];

                $recordedVal = 0.0;
                $estimatedVal = 0.0;
                $costMissingQty = 0;
                $status = 'recorded';
                $basis = 'Recorded batch cost';

                $batchQtySum = 0;
                foreach ($batches as $b) {
                    $batchQtySum += (int)$b['remaining_quantity'];
                }

                if ($currentStock <= 0) {
                    $basis = 'Zero stock';
                    $status = 'recorded';
                } elseif (!empty($batches)) {
                    $hasMismatch = ($batchQtySum !== $currentStock);
                    if ($hasMismatch) {
                        $hasAnyMismatch = true;
                        $status = 'mismatch';
                        $basis = 'Quantity mismatch (unbatched stock)';
                        if ($currentStock > $batchQtySum) {
                            $costMissingQty += ($currentStock - $batchQtySum);
                        }
                    }

                    $hasEstimate = false;
                    foreach ($batches as $b) {
                        $bQty = (int)$b['remaining_quantity'];
                        if ((int)$b['accepted_qty'] > 0 && (float)$b['total_cost'] > 0) {
                            $recordedVal += (float)$b['total_cost'] * ($bQty / (int)$b['accepted_qty']);
                        } elseif ($b['batch_cost'] !== null) {
                            $recordedVal += $bQty * (float)$b['batch_cost'];
                        } elseif ($b['sr_cost'] !== null) {
                            $recordedVal += $bQty * (float)$b['sr_cost'];
                        } elseif (!$hasMismatch && ($b['cost_known'] ?? null) === null && $catalogCost !== null && $catalogCost > 0) {
                            $estimatedVal += $bQty * $catalogCost;
                            $hasEstimate = true;
                        } else {
                            $costMissingQty += $bQty;
                        }
                    }

                    if (!$hasMismatch) {
                        if ($costMissingQty === $currentStock) {
                            $status = 'missing';
                            $basis = 'No recorded or estimated cost';
                        } elseif ($costMissingQty > 0 || $hasEstimate) {
                            $status = 'estimated';
                            $basis = $hasEstimate ? 'Current product cost estimate' : 'Partial cost missing';
                        } else {
                            $status = 'recorded';
                            $basis = 'Recorded batch cost';
                        }
                    }
                } else {
                    if ($catalogCost !== null && $catalogCost > 0) {
                        $estimatedVal = $currentStock * $catalogCost;
                        $status = 'estimated';
                        $basis = 'Current product cost estimate';
                    } else {
                        $costMissingQty = $currentStock;
                        $status = 'missing';
                        $basis = 'No recorded or estimated cost';
                    }
                }

                $totalRecorded += $recordedVal;
                $totalEstimated += $estimatedVal;
                $totalCostMissing += $costMissingQty;

                $priceMinusCost = $unitPrice - ($catalogCost ?? 0.0);

                $rows[] = [
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Current Stock' => $currentStock,
                    'Cost Price' => $catalogCost !== null ? money_value($catalogCost) : 'Not recorded',
                    'Retail Price' => money_value($unitPrice),
                    'Profit' => $catalogCost !== null ? money_value($priceMinusCost) : 'Not recorded',
                    'Recorded Value' => money_value($recordedVal),
                    'Estimated Value' => money_value($estimatedVal),
                    'Cost Missing Qty' => $costMissingQty,
                    'Valuation Basis' => $basis,
                    'Valuation Status' => $status,
                ];
            }

            $metrics = [
                'Total Recorded Value' => money_value($totalRecorded),
                'Total Estimated Value' => money_value($totalEstimated),
                'Cost Missing Qty' => (string)$totalCostMissing,
            ];

            if ($totalCostMissing > 0 || $hasAnyMismatch) {
                $metrics['Combined (Partial: Recorded + Estimated)'] = money_value($totalRecorded + $totalEstimated);
            } else {
                $metrics['Combined Total (Recorded + Estimated)'] = money_value($totalRecorded + $totalEstimated);
            }

            return [
                'headers' => $headers,
                'rows' => $rows,
                'metrics' => $metrics,
            ];

        case 'stock_movements':
            $stmt = $pdo->prepare(
                "SELECT sm.moved_at, COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        sm.change_qty, sm.reason, COALESCE(u.display_name, 'System') AS moved_by
                 FROM stock_movements sm
                 JOIN products p ON p.product_id = sm.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 LEFT JOIN users u ON u.user_id = sm.moved_by
                 WHERE sm.moved_at BETWEEN ? AND ? {$productSql}
                 ORDER BY sm.moved_at DESC"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Date', 'SKU', 'Product', 'Category', 'Change Qty', 'Reason', 'Moved By'],
                'rows' => array_map(static fn($row) => [
                    'Date' => $row['moved_at'],
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Change Qty' => (int)$row['change_qty'],
                    'Reason' => ucfirst((string)$row['reason']),
                    'Moved By' => $row['moved_by'],
                ], $stmt->fetchAll()),
            ];

        case 'adjustments':
            $stmt = $pdo->prepare(
                "SELECT ia.reported_at, COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        ia.adjustment_type, ia.adjustment_qty, ia.status,
                        COALESCE(reporter.display_name, 'Unknown') AS reported_by,
                        COALESCE(approver.display_name, '-') AS approved_by, ia.reason
                 FROM inventory_adjustments ia
                 JOIN products p ON p.product_id = ia.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 LEFT JOIN users reporter ON reporter.user_id = ia.reported_by
                 LEFT JOIN users approver ON approver.user_id = ia.approved_by
                 WHERE ia.reported_at BETWEEN ? AND ? {$productSql}
                 ORDER BY ia.reported_at DESC"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Date', 'SKU', 'Product', 'Category', 'Type', 'Qty', 'Status', 'Reported By', 'Approved By', 'Reason'],
                'rows' => array_map(static fn($row) => [
                    'Date' => $row['reported_at'],
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Type' => ucfirst((string)$row['adjustment_type']),
                    'Qty' => (int)$row['adjustment_qty'],
                    'Status' => ucfirst((string)$row['status']),
                    'Reported By' => $row['reported_by'],
                    'Approved By' => $row['approved_by'],
                    'Reason' => $row['reason'],
                ], $stmt->fetchAll()),
            ];

        case 'forecast_actual':
            $aggregateReader = new \App\Forecasting\ForecastAggregateReader($pdo);
            $stmt = $pdo->prepare(
                "SELECT COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        'DemandForecaster' AS model_name, df.job_id, df.product_id, df.model_version,
                        28 AS forecast_period_days,
                        df.forecast_origin AS generated_at,
                        DATE_ADD(df.forecast_origin, INTERVAL 28 DAY) AS forecast_completed_at,
                        (
                            SELECT COALESCE(SUM({$saleUnitsSql}), 0)
                            FROM sale_items si
                            JOIN sales s ON s.sale_id = si.sale_id
                            WHERE si.product_id = df.product_id
                              AND s.sale_date >= df.forecast_origin
                              AND s.sale_date < DATE_ADD(df.forecast_origin, INTERVAL 28 DAY)
                        ) AS actual_quantity,
                        MAX(df.readiness_level) AS readiness_level
                 FROM demand_forecasts df
                 JOIN ml_jobs j ON j.job_id = df.job_id
                 JOIN products p ON p.product_id = df.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE DATE_ADD(df.forecast_origin, INTERVAL 28 DAY) <= NOW()
                   AND j.trigger_type = 'forecast_generation' AND j.status = 'succeeded'
                   AND DATE(DATE_ADD(df.forecast_origin, INTERVAL 28 DAY)) BETWEEN ? AND ?
                   {$productSql}
                 GROUP BY df.job_id, df.product_id, df.forecast_origin, p.barcode, p.sku, p.product_name, c.category_name, df.model_version"
            );
            $stmt->execute(array_merge([$filters['from'], $filters['to']], $productParams));

            $rawRows = $stmt->fetchAll();
            $jobAggregates = [];
            foreach ($rawRows as &$rawRow) {
                $jobId = (int)$rawRow['job_id'];
                if (!array_key_exists($jobId, $jobAggregates)) {
                    $jobAggregates[$jobId] = $aggregateReader->read($jobId);
                }
                $rawRow['forecast_quantity'] = $jobAggregates[$jobId][(int)$rawRow['product_id']]['forecast_28_day'] ?? 0;
            }
            unset($rawRow);

            usort($rawRows, static function (array $a, array $b): int {
                $byCompleted = strcmp((string)$b['forecast_completed_at'], (string)$a['forecast_completed_at']);
                if ($byCompleted !== 0) {
                    return $byCompleted;
                }
                return abs((int)$b['actual_quantity'] - (int)$b['forecast_quantity'])
                    <=> abs((int)$a['actual_quantity'] - (int)$a['forecast_quantity']);
            });

            $rows = [];
            $sumSquaredError = 0.0;
            $actualValues = [];
            $forecastValues = [];
            $actualTotal = 0;
            $forecastTotal = 0;

            foreach ($rawRows as $row) {
                $forecast = (int)$row['forecast_quantity'];
                $actual = (int)$row['actual_quantity'];
                $difference = $actual - $forecast;
                $absoluteError = abs($difference);
                $squaredError = $difference ** 2;
                $percentageError = $actual > 0 ? ($absoluteError / $actual) * 100 : ($forecast === 0 ? 0.0 : null);

                $sumSquaredError += $squaredError;
                $actualValues[] = $actual;
                $forecastValues[] = $forecast;
                $actualTotal += $actual;
                $forecastTotal += $forecast;

                $rows[] = [
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'Forecast Period' => (int)$row['forecast_period_days'] . ' days',
                    'Generated At' => $row['generated_at'],
                    'Completed At' => $row['forecast_completed_at'],
                    'Forecast' => $forecast,
                    'Actual Sales' => $actual,
                    'Difference' => $difference,
                    'Percentage Error' => percentage_value($percentageError),
                    'Readiness' => $row['readiness_level'],
                    'Model' => trim((string)$row['model_name'] . ' ' . (string)$row['model_version']),
                ];
            }

            $count = count($rows);
            $mae = ForecastMetrics::mae($actualValues, $forecastValues);
            $rmse = ForecastMetrics::rmse($actualValues, $forecastValues);
            $r2 = null;

            if ($count > 1) {
                $actualMean = array_sum($actualValues) / $count;
                $totalVariance = array_reduce(
                    $actualValues,
                    static fn($sum, $actual) => $sum + (($actual - $actualMean) ** 2),
                    0.0
                );
                $r2 = $totalVariance > 0 ? 1 - ($sumSquaredError / $totalVariance) : null;
            }

            return [
                'headers' => ['SKU', 'Product', 'Category', 'Forecast Period', 'Generated At', 'Completed At', 'Forecast', 'Actual Sales', 'Difference', 'Percentage Error', 'Readiness', 'Model'],
                'rows' => $rows,
                'metrics' => [
                    'Completed Periods' => number_format($count),
                    'Total Forecast' => number_format($forecastTotal),
                    'Total Actual Sales' => number_format($actualTotal),
                    'MAE' => metric_value($mae),
                    'RMSE' => metric_value($rmse),
                    'R^2' => metric_value($r2, 4),
                ],
            ];

        case 'gross_profit':
            GrossProfitService::enforceAdministratorWorkspace(current_role());
            return (new GrossProfitService($pdo))->runReport($filters);

        case 'expiration':
            $todayManila = \App\Services\PhilippineTime::today();
            $stmt = $pdo->prepare(
                "SELECT COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        COALESCE(pb.batch_number, '-') AS batch_number,
                        pb.remaining_quantity AS quantity,
                        pb.expiration_date AS expiration_date,
                        DATEDIFF(pb.expiration_date, ?) AS days_remaining
                 FROM product_batches pb
                 JOIN products p ON p.product_id = pb.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 WHERE pb.expiration_date IS NOT NULL AND pb.remaining_quantity > 0 {$productSql}
                 ORDER BY pb.expiration_date ASC, p.product_name"
            );
            $stmt->execute(array_merge([$todayManila], $productParams));
            return [
                'headers' => ['SKU', 'Product', 'Category', 'Batch', 'Qty', 'Expiration Date', 'Days Remaining', 'Status'],
                'rows' => array_map(static function ($row) {
                    $days = (int)$row['days_remaining'];
                    return [
                        'SKU' => $row['sku'],
                        'Product' => $row['product_name'],
                        'Category' => $row['category_name'],
                        'Batch' => $row['batch_number'],
                        'Qty' => (int)$row['quantity'],
                        'Expiration Date' => $row['expiration_date'],
                        'Days Remaining' => $days,
                        'Status' => $days < 0 ? 'Expired' : ($days <= 30 ? 'Expiring soon' : 'Active'),
                    ];
                }, $stmt->fetchAll()),
                'metrics' => [
                    'Scope' => 'As of Today (' . $todayManila . ')',
                ],
            ];

        case 'count_variance':
            $stmt = $pdo->prepare(
                "SELECT ic.counted_at, COALESCE(p.barcode, p.sku) AS sku, p.product_name,
                        COALESCE(c.category_name, 'Uncategorized') AS category_name,
                        ic.system_quantity, ic.physical_quantity, ic.difference_qty,
                        ic.status, COALESCE(counter.display_name, 'Unknown') AS counted_by,
                        COALESCE(approver.display_name, '-') AS approved_by, ic.discrepancy_reason
                 FROM inventory_counts ic
                 JOIN products p ON p.product_id = ic.product_id
                 LEFT JOIN categories c ON c.category_id = p.category_id
                 LEFT JOIN users counter ON counter.user_id = ic.counted_by
                 LEFT JOIN users approver ON approver.user_id = ic.approved_by
                 WHERE ic.counted_at BETWEEN ? AND ? {$productSql}
                 ORDER BY ABS(ic.difference_qty) DESC, ic.counted_at DESC"
            );
            $stmt->execute(array_merge([$fromStart, $toEnd], $productParams));
            return [
                'headers' => ['Date', 'SKU', 'Product', 'Category', 'System Qty', 'Physical Qty', 'Variance', 'Status', 'Counted By', 'Approved By', 'Reason'],
                'rows' => array_map(static fn($row) => [
                    'Date' => $row['counted_at'],
                    'SKU' => $row['sku'],
                    'Product' => $row['product_name'],
                    'Category' => $row['category_name'],
                    'System Qty' => (int)$row['system_quantity'],
                    'Physical Qty' => (int)$row['physical_quantity'],
                    'Variance' => (int)$row['difference_qty'],
                    'Status' => ucfirst((string)$row['status']),
                    'Counted By' => $row['counted_by'],
                    'Approved By' => $row['approved_by'],
                    'Reason' => $row['discrepancy_reason'],
                ], $stmt->fetchAll()),
            ];
    }

    return ['headers' => [], 'rows' => []];
}

$selectedReport = request_value('report', '');
if ($selectedReport !== '') {
    try {
        ReportAccessService::enforceAccess((string)current_role(), $selectedReport);
    } catch (DomainException) {
        access_denied_page('Choose a report available in your active workspace.', 'Report access');
    }
} else {
    $selectedReport = array_key_first($reportCatalog) ?? 'sales_period';
}
if (!array_key_exists($selectedReport, $reportCatalog)) {
    $selectedReport = array_key_first($reportCatalog) ?? 'sales_period';
}
$isCashierShiftReport = $selectedReport === 'cashier_shifts';
$cashierShiftId = $isCashierShiftReport ? request_value('shift_id') : '';
$hasSpecificShift = $cashierShiftId !== '' && $cashierShiftId !== 'legacy';
$exportCsv = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'export_csv';
$previewGcash = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'preview_gcash_pdf';
if ($previewGcash) {
    if ($selectedReport !== 'gcash_transactions') {
        http_response_code(400);
        exit;
    }
    require_local_request('Bulk exports are not available during remote monitoring.');
    verify_csrf_token($_POST['csrf_token'] ?? '');
}
if ($exportCsv) {
    if ($isCashierShiftReport) {
        http_response_code(400);
        exit('Use Print / Save as PDF for this report.');
    }
    require_local_request('Bulk exports are not available during remote monitoring.');
    verify_csrf_token($_POST['csrf_token'] ?? '');
}

$tz = new DateTimeZone(PhilippineTime::ZONE);
$nowPh = new DateTimeImmutable('now', $tz);
$todayPh = $nowPh->format('Y-m-d');
$dayOfWeek = (int)$nowPh->format('N');
$daysFromMonday = $dayOfWeek - 1;
$weekStartPh = $nowPh->modify("-{$daysFromMonday} days")->format('Y-m-d');
$monthStartPh = $nowPh->setDate((int)$nowPh->format('Y'), (int)$nowPh->format('n'), 1)->format('Y-m-d');

$requestedPeriod = request_value('period', '');
$rawFrom = request_value('from', '');
$rawTo = request_value('to', '');
if ($selectedReport === 'gcash_transactions' && $requestedPeriod === '' && $rawFrom === '' && $rawTo === '') {
    $requestedPeriod = 'today';
}

if ($requestedPeriod === 'today') {
    $fromVal = $todayPh;
    $toVal = $todayPh;
    $activePeriod = 'today';
} elseif ($requestedPeriod === 'week') {
    $fromVal = $weekStartPh;
    $toVal = $todayPh;
    $activePeriod = 'week';
} elseif ($requestedPeriod === 'month') {
    $fromVal = $monthStartPh;
    $toVal = $todayPh;
    $activePeriod = 'month';
} elseif ($rawFrom !== '' || $rawTo !== '') {
    $fromVal = $rawFrom;
    $toVal = $rawTo !== '' ? $rawTo : $todayPh;
    if ($fromVal === $todayPh && $toVal === $todayPh) {
        $activePeriod = 'today';
    } elseif ($fromVal === $weekStartPh && $toVal === $todayPh) {
        $activePeriod = 'week';
    } elseif ($fromVal === $monthStartPh && $toVal === $todayPh) {
        $activePeriod = 'month';
    } else {
        $activePeriod = 'custom';
    }
} else {
    $fromVal = $monthStartPh;
    $toVal = $todayPh;
    $activePeriod = 'month';
}
if ($selectedReport === 'gcash_transactions' && ($requestedPeriod === 'custom' || $activePeriod === 'week')) $activePeriod = 'custom';

$fiscalPeriods = [];
$selectedFiscalPeriod = null;
$fiscalPeriodRequest = $selectedReport === 'stock_movements' ? request_value('fiscal_period_id') : '';
if ($selectedReport === 'stock_movements') {
    $fiscalPeriods = $pdo->query('SELECT period_id, period_name, start_date, end_date, status FROM fiscal_periods ORDER BY start_date DESC, period_id DESC')->fetchAll();
    foreach ($fiscalPeriods as $fiscalPeriod) {
        if ((string)$fiscalPeriod['period_id'] === $fiscalPeriodRequest) {
            $selectedFiscalPeriod = $fiscalPeriod;
            $fromVal = $fiscalPeriod['start_date'];
            $toVal = $fiscalPeriod['end_date'];
            $activePeriod = 'custom';
            break;
        }
    }
}

$validationError = null;
$fromDateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $fromVal, $tz);
$toDateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $toVal, $tz);

if (!$hasSpecificShift && ($fromDateObj === false || $fromDateObj->format('Y-m-d') !== $fromVal
    || $toDateObj === false || $toDateObj->format('Y-m-d') !== $toVal)) {
    $validationError = 'Choose a valid Philippine calendar date.';
} elseif (!$hasSpecificShift && strcmp($fromVal, $toVal) > 0) {
    $validationError = 'Start date must not be after end date.';
}
if ($fiscalPeriodRequest !== '' && $selectedFiscalPeriod === null) {
    $validationError = 'Fiscal period not found. Choose an available fiscal period or Custom dates.';
}

$filters = [
    'store_id' => store_scope_id($pdo),
    'from' => $fromVal,
    'to' => $toVal,
    'product_id' => max(0, (int)request_value('product_id', '0')),
    'category_id' => max(0, (int)request_value('category_id', '0')),
    'granularity' => request_value('granularity', 'daily'),
    'period' => $activePeriod,
];
if ($selectedReport === 'gcash_transactions') {
    $filters['cashier_id'] = request_value('cashier_id');
    $filters['type'] = request_value('type', 'all');
    $filters['search'] = request_value('search');
}

$cashiers = [];
$registers = [];
if ($selectedReport === 'gcash_transactions') {
    $cashiers = $pdo->query('SELECT DISTINCT u.user_id, u.display_name, u.username FROM gcash_transactions t JOIN users u ON u.user_id = t.cashier_id ORDER BY u.display_name, u.username')->fetchAll();
} elseif ($isCashierShiftReport) {
    $filters['cashier_id'] = request_value('cashier_id');
    $filters['register_id'] = request_value('register_id');
    $filters['shift_id'] = $cashierShiftId;
    [$cashiers, $registers] = (new StoreShiftReportService($pdo))->filterOptions();
}

$productStatement = $pdo->prepare(
    "SELECT p.product_id, COALESCE(p.barcode, p.sku) AS sku, p.product_name
     FROM products p
     ORDER BY p.product_name"
);
$products = $productStatement->fetchAll();
$categoryStatement = $pdo->prepare(
    'SELECT DISTINCT c.category_id, c.category_name
     FROM categories c JOIN products p ON p.category_id = c.category_id
     ORDER BY c.category_name'
);
$categories = $categoryStatement->fetchAll();

$reportData = ['headers' => [], 'rows' => [], 'metrics' => [], 'summary' => null];
$loadError = null;
$gcashExport = $selectedReport === 'gcash_transactions' && ($exportCsv || $previewGcash);

if ($validationError === null) {
    $snapshotStarted = false;
    try {
        if ($gcashExport) {
            // Keep all batches and the printable summary on one read snapshot.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
            $snapshotStarted = true;
        }
        $reportData = run_report($pdo, $selectedReport, $filters);
        if ($previewGcash && $reportData['rows']) {
            $gcashSummary = (new \App\GCash\GCashActivityScopeReport($pdo))->filteredOverview(gcash_report_selection($filters));
        }
        if ($snapshotStarted) $pdo->commit();
    } catch (InvalidArgumentException $e) {
        $validationError = $e->getMessage();
    } catch (DomainException $e) {
        if ($selectedReport !== 'gcash_transactions') throw $e;
        $validationError = $e->getMessage();
    } catch (\Throwable $e) {
        $loadError = 'Report data could not be loaded. Try again.';
    } finally {
        if ($snapshotStarted && $pdo->inTransaction()) $pdo->rollBack();
    }
}

if ($exportCsv) {
    if ($selectedReport === 'gcash_transactions' && ($validationError !== null || $loadError !== null)) {
        http_response_code($validationError !== null ? 400 : 503);
        exit($validationError !== null ? 'Unable to export. Check the filters and try again.' : 'Unable to export the complete report. Try again.');
    }
    if ($validationError === null && $loadError === null && ($reportData['rows'] || $selectedReport === 'gcash_transactions')) {
        log_activity(
            $pdo,
            (int)$_SESSION['user_id'],
            'Report generation',
            'Reports',
            null,
            null,
            [
                'report_type' => $selectedReport,
                'format' => 'csv',
                'filters' => $filters,
                'row_count' => count($reportData['rows']),
            ]
        );
        try {
            send_csv($selectedReport . '_' . date('Ymd_His') . '.csv', $reportData['rows'], $reportData['headers'], $selectedReport === 'gcash_transactions');
        } catch (Throwable) {
            http_response_code(503);
            exit('Unable to export the complete report. Try again.');
        }
    }
}

if ($previewGcash) {
    if ($validationError !== null || $loadError !== null || !$reportData['rows']) {
        http_response_code($validationError !== null ? 400 : ($loadError !== null ? 503 : 409));
        exit;
    }
    try {
        $store = get_store_settings($pdo);
        log_activity($pdo, (int)$_SESSION['user_id'], 'Report generation', 'Reports', null, null, [
            'report_type' => $selectedReport,
            'format' => 'pdf_preview',
            'filters' => $filters,
            'row_count' => count($reportData['rows']),
        ]);
    } catch (Throwable $error) {
        error_log('GCash print preview unavailable: ' . $error->getMessage());
        http_response_code(503);
        exit;
    }
    header('Cache-Control: no-store');
    header('X-RetailMind-Report: gcash-print');
    require __DIR__ . '/../../../backend/app/Views/gcash/print_report.php';
    exit;
}

$totalRows = count($reportData['rows']);
$pageTitle = $selectedReport === 'gross_profit' ? 'Gross Profit Report' : 'Generate Report';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php retailmind_theme_head(); ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($pageTitle) ?></title>
<link rel="stylesheet" href="<?= htmlspecialchars(theme_url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/reports.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/reports.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/report-generation.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/report-generation.css')) ?>">
</head>
<body class="report-generation-page <?= $selectedReport === 'gross_profit' ? 'report-gross-profit' : '' ?>">
<?php
// Print-only letterhead details. Every lookup is guarded so the template can be
// rendered in isolation by the report layout tests.
$printStoreName = 'Shalom Store';
$printStoreContact = [];
if (isset($pdo) && $pdo instanceof PDO && function_exists('get_store_settings')) {
    try {
        $printStoreSettings = get_store_settings($pdo);
        $printStoreName = trim((string)($printStoreSettings['store_name'] ?? '')) ?: $printStoreName;
        foreach (['store_address', 'store_phone', 'store_email'] as $printStoreKey) {
            $printStoreValue = trim((string)($printStoreSettings[$printStoreKey] ?? ''));
            if ($printStoreValue !== '') {
                $printStoreContact[] = $printStoreValue;
            }
        }
    } catch (\Throwable $e) {
        // Store settings are optional for the printed letterhead.
    }
}
$printPreparedBy = trim((string)($_SESSION['display_name'] ?? ''));
$printRoleLabel = function_exists('current_role') ? ucwords(str_replace('_', ' ', (string)current_role())) : '';
$printCashierLabel = 'All Cashiers';
foreach ($cashiers ?? [] as $printCashier) {
    if ((string)$printCashier['user_id'] === ($filters['cashier_id'] ?? '')) {
        $printCashierLabel = $printCashier['display_name'] ?: ($printCashier['username'] ?? 'Cashier #' . $printCashier['user_id']);
        break;
    }
}
$printRegisterLabel = 'All Registers';
if ($isCashierShiftReport && $filters['register_id'] === 'legacy') {
    $printRegisterLabel = StoreShiftReportService::UNASSIGNED;
}
foreach ($registers as $register) {
    if ((string)$register['register_id'] === ($filters['register_id'] ?? '')) {
        $printRegisterLabel = $register['name'];
        break;
    }
}

$printProductLabel = 'All products';
foreach ($products as $printProduct) {
    if ((int)($printProduct['product_id'] ?? 0) === (int)$filters['product_id']) {
        $printProductLabel = (string)($printProduct['product_name'] ?? 'All products');
        break;
    }
}
$printCategoryLabel = 'All categories';
foreach ($categories as $printCategory) {
    if ((int)($printCategory['category_id'] ?? 0) === (int)$filters['category_id']) {
        $printCategoryLabel = (string)($printCategory['category_name'] ?? 'All categories');
        break;
    }
}

$printFromStamp = strtotime($filters['from'] . ' 00:00:00');
$printToStamp = strtotime($filters['to'] . ' 00:00:00');
$printRangeLabel = $printFromStamp === false || $printToStamp === false
    ? $filters['from'] . ' to ' . $filters['to']
    : ($filters['from'] === $filters['to']
        ? date('M j, Y', $printFromStamp)
        : date('M j, Y', $printFromStamp) . ' – ' . date('M j, Y', $printToStamp));
$printGeneratedAt = isset($nowPh) && $nowPh instanceof DateTimeInterface ? $nowPh : new DateTimeImmutable('now');
$printGeneratedLabel = $printGeneratedAt->format('M j, Y · g:i A');
if ($selectedFiscalPeriod !== null) {
    $printRangeLabel = $selectedFiscalPeriod['period_name'] . ' · ' . $printRangeLabel;
}
$reportScopeLabel = $hasSpecificShift ? 'Shift #' . $cashierShiftId : $printRangeLabel;
?>
<div class="app-shell">
    <?php include __DIR__ . '/../sidebar.php'; ?>
    <main class="main-content">
        <header class="page-heading topbar">
            <div>
                <h1 id="page-heading"><?= htmlspecialchars($pageTitle) ?></h1>
                <p class="report-page-description"><?= $selectedReport === 'gross_profit' ? 'Understand what you earned after discounts, refunds, and product costs.' : 'Review Store activity and export the records you need.' ?></p>
            </div>
            <?php if ($selectedReport === 'gross_profit'): ?>
                <div class="topbar-actions">
                    <a href="<?= htmlspecialchars(app_url('components/administrator/dashboard.php') . '?' . http_build_query(array_filter(['period' => in_array($activePeriod, ['today', 'week', 'month'], true) ? $activePeriod : null, 'from' => $filters['from'], 'to' => $filters['to']]))) ?>" class="btn btn-secondary back-to-dashboard-btn" id="back-to-dashboard">
                        &larr; Back to dashboard
                    </a>
                </div>
            <?php endif; ?>
        </header>

        <div class="report-workspace">
        <section class="report-filters no-print" aria-labelledby="report-filters-heading">
            <div class="report-filters-head">
                <div class="report-filters-heading">
                    <h2 id="report-filters-heading">Choose your report</h2>
                    <p class="report-filters-hint">Pick a report and period, then generate it.</p>
                </div>
                <?php if ($validationError === null && $loadError === null): ?>
                    <div class="report-actions report-filter-actions" aria-label="Report actions">
                        <?php if (!$isCashierShiftReport): ?>
                        <form method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="export_csv">
                            <input type="hidden" name="report" value="<?= htmlspecialchars($selectedReport) ?>">
                            <?php if ($selectedFiscalPeriod !== null): ?>
                                <input type="hidden" name="fiscal_period_id" value="<?= (int)$selectedFiscalPeriod['period_id'] ?>">
                            <?php endif; ?>
                            <input type="hidden" name="period" value="<?= htmlspecialchars($activePeriod) ?>">
                            <input type="hidden" name="granularity" value="<?= htmlspecialchars($filters['granularity']) ?>">
                            <input type="hidden" name="from" value="<?= htmlspecialchars($filters['from']) ?>">
                            <input type="hidden" name="to" value="<?= htmlspecialchars($filters['to']) ?>">
                            <input type="hidden" name="product_id" value="<?= (int)$filters['product_id'] ?>">
                            <input type="hidden" name="category_id" value="<?= (int)$filters['category_id'] ?>">
                            <?php if ($selectedReport === 'gcash_transactions'): ?>
                                <?php foreach (['cashier_id', 'type', 'search'] as $key): ?>
                                    <input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars($filters[$key]) ?>">
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-secondary report-export-btn" id="export-csv-btn">
                                <svg aria-hidden="true" viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3v9m0 0 3-3m-3 3L7 9"/><path d="M4 13v2a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2v-2"/></svg>
                                <span>Export CSV</span>
                            </button>
                        </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-secondary" onclick="window.print()" aria-label="Print or save as PDF">
                            <svg aria-hidden="true" viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 7V3h8v4"/><rect x="3" y="7" width="14" height="7" rx="2"/><path d="M6 12h8v5H6z"/></svg>
                            <span>Print / Save as PDF</span>
                        </button>
                    </div>
                <?php endif; ?>
            </div>
            <form method="GET" class="report-filter-grid" id="report-filter-form">
                <div class="form-group report-type-field">
                    <label for="report">Report</label>
                    <select id="report" name="report">
                        <?php foreach ($reportCatalog as $key => $label): ?>
                            <option value="<?= htmlspecialchars($key) ?>" <?= $selectedReport === $key ? 'selected' : '' ?>><?= htmlspecialchars($key === 'sales_period' ? 'Sales report' : $label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($selectedReport === 'stock_movements'): ?>
                    <div class="form-group">
                        <label for="fiscal_period_id">Fiscal period</label>
                        <select id="fiscal_period_id" name="fiscal_period_id">
                            <option value="">Custom dates</option>
                            <?php foreach ($fiscalPeriods as $fiscalPeriod):
                                $status = $fiscalPeriod['status'] === 'locked' ? 'closed' : $fiscalPeriod['status'];
                            ?>
                                <option value="<?= (int)$fiscalPeriod['period_id'] ?>" <?= $fiscalPeriodRequest === (string)$fiscalPeriod['period_id'] ? 'selected' : '' ?>><?= htmlspecialchars($fiscalPeriod['period_name'] . ' · ' . ucfirst($status)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php if ($selectedReport === 'gcash_transactions'): ?>
                    <div class="form-group">
                        <label for="gcash-period">Reporting period</label>
                        <select id="gcash-period" name="period">
                            <?php foreach (['today' => 'Today', 'month' => 'Month-to-date', 'custom' => 'Custom dates'] as $key => $label): ?>
                                <option value="<?= $key ?>" <?= $activePeriod === $key ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php elseif ($selectedReport === 'gross_profit'): ?>
                    <div class="form-group period-controls-group" id="period_group">
                        <label for="period_input">Period</label>
                        <select name="period" id="period_input">
                            <?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'custom' => 'Custom dates'] as $key => $label): ?>
                                <option value="<?= $key ?>" <?= $activePeriod === $key ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php else: ?>
                    <div class="form-group" id="granularity_group" <?= $selectedReport !== 'sales_period' ? 'style="display:none;"' : '' ?>>
                        <label for="granularity">Group sales by</label>
                        <select id="granularity" name="granularity">
                            <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>" <?= $filters['granularity'] === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php $hideDates = in_array($selectedReport, ['low_stock', 'inventory_valuation', 'expiration'], true); ?>
                <div class="form-group" id="from_group" <?= $hideDates ? 'style="display:none;"' : '' ?>>
                    <label for="from">Start date</label>
                    <input type="date" id="from" name="from" autocomplete="off" value="<?= htmlspecialchars($filters['from']) ?>" <?= $selectedFiscalPeriod !== null ? 'readonly' : '' ?>>
                </div>
                <div class="form-group" id="to_group" <?= $hideDates ? 'style="display:none;"' : '' ?>>
                    <label for="to">End date</label>
                    <input type="date" id="to" name="to" autocomplete="off" value="<?= htmlspecialchars($filters['to']) ?>" <?= $selectedFiscalPeriod !== null ? 'readonly' : '' ?>>
                </div>
                <?php if ($selectedReport === 'gcash_transactions' || $isCashierShiftReport): ?>
                    <div class="form-group">
                        <label for="cashier_id">Cashier</label>
                        <select id="cashier_id" name="cashier_id">
                            <option value="">All Cashiers</option>
                            <?php foreach ($cashiers as $cashier): ?>
                                <option value="<?= (int)$cashier['user_id'] ?>" <?= (string)$cashier['user_id'] === $filters['cashier_id'] ? 'selected' : '' ?>><?= htmlspecialchars($cashier['display_name'] ?: ($cashier['username'] ?? 'Cashier #' . $cashier['user_id'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?php if ($isCashierShiftReport): ?>
                    <div class="form-group">
                        <label for="register_id">Register</label>
                        <select id="register_id" name="register_id">
                            <option value="">All Registers</option>
                            <option value="legacy" <?= $filters['register_id'] === 'legacy' ? 'selected' : '' ?>>Legacy / Unassigned</option>
                            <?php foreach ($registers as $register): ?>
                                <option value="<?= (int)$register['register_id'] ?>" <?= (string)$register['register_id'] === $filters['register_id'] ? 'selected' : '' ?>><?= htmlspecialchars($register['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="shift_id">Shift ID</label>
                        <input id="shift_id" name="shift_id" type="text" value="<?= htmlspecialchars($cashierShiftId) ?>" autocomplete="off" pattern="[1-9][0-9]*|legacy" placeholder="All shifts" aria-describedby="report-shift-help">
                        <small id="report-shift-help">A specific Shift ID overrides the dates.</small>
                    </div>
                <?php elseif ($selectedReport === 'gcash_transactions'): ?>
                    <div class="form-group">
                        <label for="gcash-type">Exchange type</label>
                        <select id="gcash-type" name="type">
                            <?php foreach (['all' => 'All types', 'Cash-In' => 'Cash-In', 'Cash-Out' => 'Cash-Out'] as $key => $label): ?>
                                <option value="<?= $key ?>" <?= $filters['type'] === $key ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="gcash-search">Search transactions</label>
                        <input type="search" id="gcash-search" name="search" maxlength="200" value="<?= htmlspecialchars($filters['search']) ?>" placeholder="Reference, shift, or cashier">
                    </div>
                <?php else: ?>
                <div class="form-group report-product-field">
                    <label for="product_id">Product</label>
                    <select data-search-dropdown id="product_id" name="product_id">
                        <option value="0">All products</option>
                        <?php foreach ($products as $product): ?>
                            <option value="<?= (int)$product['product_id'] ?>" <?= $filters['product_id'] === (int)$product['product_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($product['product_name'] . ' (' . $product['sku'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group report-category-field">
                    <label for="category_id">Category</label>
                    <select data-search-dropdown id="category_id" name="category_id">
                        <option value="0">All categories</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int)$category['category_id'] ?>" <?= $filters['category_id'] === (int)$category['category_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($category['category_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn report-run-btn">Generate report</button>
            </form>
        </section>

        <?php if ($validationError !== null): ?>
            <div class="alert alert-danger u-my-1" role="alert" data-rm-alert-processed="1" id="gp-validation-error"><?= htmlspecialchars($validationError) ?></div>
        <?php elseif ($loadError !== null): ?>
            <div class="alert alert-danger u-my-1" role="alert" data-rm-alert-processed="1" id="gp-load-error"><?= htmlspecialchars($loadError) ?></div>
        <?php endif; ?>

        <?php if ($validationError === null && $loadError === null): ?>
            <?php if ($selectedReport === 'gross_profit'): ?>
                <!-- Gross Profit Layout C -->
                <section class="report-results gross-profit-results" aria-labelledby="gross-profit-heading">
                    <div class="section-header">
                        <div>
                            <h2 id="gross-profit-heading">Gross Profit Report</h2>
                            <div class="report-meta">
                                <span><?= htmlspecialchars($filters['from']) ?> to <?= htmlspecialchars($filters['to']) ?></span>
                                <span><?= number_format($totalRows) ?> product<?= $totalRows === 1 ? '' : 's' ?></span>
                                <span class="badge"><?= ucfirst($activePeriod) ?></span>
                            </div>
                        </div>
                    </div>

                    <div class="print-report-header">
                        <div class="print-doc-brand">
                            <span class="print-store-name"><?= htmlspecialchars($printStoreName) ?></span>
                            <?php if ($printStoreContact): ?><span class="print-store-contact"><?= htmlspecialchars(implode(' · ', $printStoreContact)) ?></span><?php endif; ?>
                        </div>
                        <div class="print-doc-stamp">
                            <span>Generated</span>
                            <strong><?= htmlspecialchars($printGeneratedLabel) ?> PHT</strong>
                        </div>
                        <p class="print-report-eyebrow">RetailMind &middot; Profit report</p>
                        <h1>Gross Profit Report</h1>
                        <p class="print-report-scope"><strong><?= htmlspecialchars($printRangeLabel) ?></strong> &middot; <?= htmlspecialchars(ucfirst($activePeriod)) ?> period &middot; <?= number_format($totalRows) ?> product<?= $totalRows === 1 ? '' : 's' ?></p>
                        <p class="print-report-filters">
                            <?php if ($selectedReport === 'gcash_transactions'): ?>
                                Cashier: <?= htmlspecialchars($printCashierLabel) ?> &middot; Type: <?= htmlspecialchars($filters['type'] === 'all' ? 'All types' : $filters['type']) ?>
                                <?php if ($filters['search'] !== ''): ?>&middot; Search: <?= htmlspecialchars($filters['search']) ?><?php endif; ?>
                            <?php else: ?>
                                Product: <?= htmlspecialchars($printProductLabel) ?> &middot; Category: <?= htmlspecialchars($printCategoryLabel) ?>
                            <?php endif; ?>
                            <?php if ($printPreparedBy !== ''): ?>&middot; Prepared by <?= htmlspecialchars($printPreparedBy) ?><?= $printRoleLabel !== '' ? ' (' . htmlspecialchars($printRoleLabel) . ')' : '' ?><?php endif; ?>
                        </p>
                    </div>

                    <?php
                        $summary = $reportData['summary'] ?? [];
                        $sumStatus = (string)($summary['status'] ?? 'recorded');
                        $isSumInc = $sumStatus === 'incomplete';
                        $sumNetSales = (float)($summary['total_net_sales'] ?? 0);
                        $sumNetCost = $summary['total_net_cost'] ?? null;
                        $sumProfit = $summary['total_gross_profit'] ?? null;
                        $sumMargin = $summary['total_margin'] ?? null;
                        $sumUnits = (int)($summary['total_units'] ?? 0);
                        if (!isset($summary['total_units'])) {
                            foreach ($reportData['rows'] as $sumRow) {
                                $sumUnits += (int)($sumRow['raw']['net_units'] ?? 0);
                            }
                        }
                        $sumMoney = static function ($value): string {
                            if ($value === null) {
                                return '—';
                            }
                            $value = (float)$value;
                            return ($value < 0 ? '-₱' : '₱') . number_format(abs($value), 2);
                        };
                    ?>
                    <div class="gross-profit-layout-c">
                        <!-- Left Panel on desktop: Product Table -->
                        <div class="gp-table-panel">
                            <h3 class="report-table-heading">Product breakdown</h3>

                            <div class="gp-table-wrap" tabindex="0" role="region" aria-label="Products gross profit table container">
                                <table class="gp-product-table" aria-label="Gross Profit by Product">
                                    <thead>
                                        <tr>
                                            <th scope="col">Product</th>
                                            <th scope="col" class="num-cell">Net Units</th>
                                            <th scope="col" class="num-cell">Net Sales</th>
                                            <th scope="col" class="num-cell">Product Cost</th>
                                            <th scope="col" class="num-cell">Gross Profit</th>
                                            <th scope="col">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($reportData['rows'] as $row): 
                                            $raw = $row['raw'] ?? [];
                                            $isInc = !empty($raw['is_incomplete']);
                                            $profitVal = $raw['gross_profit'] ?? null;
                                            $costVal = $raw['net_cost'] ?? null;
                                            $salesVal = (float)($raw['net_sales'] ?? 0);
                                            $unitsVal = (int)($raw['net_units'] ?? 0);
                                            $statusVal = strtolower((string)($raw['status'] ?? 'recorded'));
                                        ?>
                                            <tr>
                                                <td>
                                                    <div class="product-identity">
                                                        <span class="product-name font-weight-bold"><?= htmlspecialchars($row['Product']) ?></span>
                                                        <span class="product-meta text-muted small"><?= htmlspecialchars($row['SKU']) ?> &middot; <?= htmlspecialchars($row['Category']) ?></span>
                                                    </div>
                                                </td>
                                                <td class="num-cell <?= $unitsVal < 0 ? 'is-negative' : '' ?>">
                                                    <?= number_format($unitsVal) ?>
                                                </td>
                                                <td class="num-cell <?= $salesVal < 0 ? 'is-negative' : '' ?>">
                                                    <?= $salesVal < 0 ? '-₱' : '₱' ?><?= number_format(abs($salesVal), 2) ?>
                                                </td>
                                                <td class="num-cell <?= $costVal !== null && $costVal < 0 ? 'is-negative' : '' ?>">
                                                    <?= $isInc ? '—' : ($costVal !== null && $costVal < 0 ? '-₱' . number_format(abs($costVal), 2) : '₱' . number_format((float)$costVal, 2)) ?>
                                                </td>
                                                <td class="num-cell <?= $profitVal !== null && $profitVal < 0 ? 'is-negative' : '' ?>">
                                                    <?= $isInc ? '—' : ($profitVal !== null && $profitVal < 0 ? '-₱' . number_format(abs($profitVal), 2) : '₱' . number_format((float)$profitVal, 2)) ?>
                                                </td>
                                                <td>
                                                    <span class="profit-status-badge status-<?= $statusVal ?>"><?= htmlspecialchars(ucfirst($statusVal)) ?></span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <?php if (empty($reportData['rows'])): ?>
                                            <tr>
                                                <td colspan="6" class="empty-table-message" style="text-align:center; padding: 2.5rem 1rem; color: var(--muted);">
                                                    <i class="bi bi-cash-stack" aria-hidden="true" style="display:block; font-size:1.75rem; margin-bottom:.35rem; color: var(--theme-info-text, #1d4ed8);"></i>
                                                    <strong style="display:block; color: var(--text); font-size:1.05rem; margin-bottom:.25rem;">No profit data yet</strong>
                                                    No sales or refund activity in the selected period.
                                                </td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                    <?php if (!empty($reportData['rows'])): ?>
                                        <tfoot>
                                            <tr class="gp-total-row">
                                                <td class="gp-total-label">Totals <span class="gp-total-caption"><?= number_format($totalRows) ?> product<?= $totalRows === 1 ? '' : 's' ?></span></td>
                                                <td class="num-cell"><?= number_format($sumUnits) ?></td>
                                                <td class="num-cell <?= $sumNetSales < 0 ? 'is-negative' : '' ?>"><?= $sumMoney($sumNetSales) ?></td>
                                                <td class="num-cell <?= !$isSumInc && $sumNetCost !== null && $sumNetCost < 0 ? 'is-negative' : '' ?>"><?= $isSumInc ? '—' : $sumMoney($sumNetCost) ?></td>
                                                <td class="num-cell <?= !$isSumInc && $sumProfit !== null && $sumProfit < 0 ? 'is-negative' : '' ?>"><?= $isSumInc ? '—' : $sumMoney($sumProfit) ?></td>
                                                <td class="gp-total-margin"><?= $isSumInc || $sumMargin === null ? '—' : 'Avg ' . number_format((float)$sumMargin, 2) . '%' ?></td>
                                            </tr>
                                        </tfoot>
                                    <?php endif; ?>
                                </table>
                            </div>
                            <p class="net-units-note" id="net-units-explanation">
                                <strong>Net units:</strong> Units sold minus units refunded in this period. Negative values can be refunds for earlier sales.
                            </p>
                        </div>

                        <!-- Right Panel on desktop: At a glance summary -->
                        <div class="gp-summary-panel">
                            <div class="gp-glance-card" id="at-a-glance-summary">
                                <h3>At a glance</h3>
                                <div class="glance-summary-list">
                                    <div class="glance-line">
                                        <span class="glance-label">Sales before deductions</span>
                                        <span class="glance-val" id="glance-gross-sales">₱<?= number_format((float)($summary['total_gross_sales'] ?? 0), 2) ?></span>
                                    </div>
                                    <div class="glance-line">
                                        <span class="glance-label">Less discounts</span>
                                        <span class="glance-val deduction" id="glance-discounts">-₱<?= number_format((float)($summary['total_discounts'] ?? 0), 2) ?></span>
                                    </div>
                                    <div class="glance-line">
                                        <span class="glance-label">Less refunds issued</span>
                                        <span class="glance-val deduction" id="glance-refunds">-₱<?= number_format((float)($summary['total_refunds'] ?? 0), 2) ?></span>
                                    </div>
                                    <div class="glance-line highlight-net">
                                        <span class="glance-label">Net Sales</span>
                                        <span class="glance-val <?= $sumNetSales < 0 ? 'is-negative' : '' ?>" id="glance-net-sales"><?= $sumNetSales < 0 ? '-₱' : '₱' ?><?= number_format(abs($sumNetSales), 2) ?></span>
                                    </div>
                                    <div class="glance-line">
                                        <span class="glance-label">Less cost of products sold</span>
                                        <span class="glance-val <?= $isSumInc ? 'is-incomplete' : 'deduction' ?>" id="glance-net-cost">
                                            <?= $isSumInc || $sumNetCost === null ? '—' : ($sumNetCost < 0 ? '₱' . number_format(abs($sumNetCost), 2) : '-₱' . number_format($sumNetCost, 2)) ?>
                                        </span>
                                    </div>
                                    <div class="glance-line highlight-profit <?= !$isSumInc && $sumProfit !== null ? ($sumProfit > 0 && $sumStatus === 'recorded' ? 'is-positive' : ($sumProfit < 0 ? 'is-negative' : '')) : '' ?>">
                                        <span class="glance-label">Gross Profit</span>
                                        <span class="glance-val <?= !$isSumInc && $sumProfit !== null && $sumProfit < 0 ? 'is-negative' : '' ?>" id="glance-gross-profit">
                                            <?= $isSumInc || $sumProfit === null ? '—' : ($sumProfit < 0 ? '-₱' . number_format(abs($sumProfit), 2) : '₱' . number_format($sumProfit, 2)) ?>
                                        </span>
                                    </div>
                                    <?php if ($sumStatus === 'recorded' && $sumNetSales > 0 && $sumMargin !== null): ?>
                                        <div class="glance-margin-badge" id="glance-margin">
                                            <span>Profit Margin:</span>
                                            <strong class="<?= $sumMargin < 0 ? 'is-negative' : '' ?>"><?= number_format($sumMargin, 2) ?>%</strong>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($isSumInc): ?>
                                    <div class="profit-incomplete-explanation" id="profit-incomplete-explanation" role="alert">
                                        <div>
                                            <strong><?= (int)($summary['affected_lines_count'] ?? 0) ?> affected sold line<?= ($summary['affected_lines_count'] ?? 0) === 1 ? '' : 's' ?></strong> missing cost snapshots.
                                            Full cost, gross profit, and margin are withheld to prevent misleading financial totals.
                                        </div>
                                    </div>
                                    <div class="known-costs-subtotal" id="known-costs-subtotal">
                                        <h4>Known-Cost Subtotal (Partial)</h4>
                                        <div class="known-subtotal-grid">
                                            <div><span class="known-label">Known Net Sales</span> <span class="known-val">₱<?= number_format((float)($summary['known_net_sales'] ?? 0), 2) ?></span></div>
                                            <div><span class="known-label">Known Product Cost</span> <span class="known-val">₱<?= number_format((float)($summary['known_net_cost'] ?? 0), 2) ?></span></div>
                                            <div><span class="known-label">Known Gross Profit</span> <span class="known-val">₱<?= number_format((float)($summary['known_gross_profit'] ?? 0), 2) ?></span></div>
                                            <?php if (($summary['known_margin'] ?? null) !== null): ?>
                                                <div><span class="known-label">Known Margin</span> <span class="known-val"><?= number_format((float)$summary['known_margin'], 2) ?>%</span></div>
                                            <?php endif; ?>
                                        </div>
                                        <p class="small text-muted" style="margin: 0.5rem 0 0;">Excludes lines without cost snapshots.</p>
                                    </div>
                                <?php endif; ?>

                                <details class="profit-return-help" id="profit-return-help">
                                    <summary>How returns affect profit</summary>
                                    <div class="return-help-drawer">
                                        <p><strong>Restockable returns:</strong> Return their product cost in this period.</p>
                                        <p><strong>Damaged / Disposed returns:</strong> Do not return product cost because the merchandise cannot be resold.</p>
                                    </div>
                                </details>

                                <p class="profit-exclusion-note" id="profit-exclusion-note">Gross profit reflects product revenue minus product cost. Rent, wages, electricity, and other operating expenses are excluded.</p>
                            </div>
                        </div>
                    </div>
                </section>
            <?php else: ?>
                <!-- Ordinary Reports (preserved) -->
                <div class="dashboard-section report-results">
                    <div class="print-report-header">
                        <div class="print-doc-brand">
                            <span class="print-store-name"><?= htmlspecialchars($printStoreName) ?></span>
                            <?php if ($printStoreContact): ?><span class="print-store-contact"><?= htmlspecialchars(implode(' · ', $printStoreContact)) ?></span><?php endif; ?>
                        </div>
                        <div class="print-doc-stamp">
                            <span>Generated</span>
                            <strong><?= htmlspecialchars($printGeneratedLabel) ?> PHT</strong>
                        </div>
                        <p class="print-report-eyebrow">RetailMind &middot; Store report</p>
                        <h1><?= htmlspecialchars($reportCatalog[$selectedReport]) ?></h1>
                        <p class="print-report-scope">
                            <strong><?php if (in_array($selectedReport, ['low_stock', 'inventory_valuation'], true)): ?>Current stock<?php elseif ($selectedReport === 'expiration'): ?>As of <?= htmlspecialchars(date('M j, Y', strtotime($todayPh))) ?><?php else: ?><?= htmlspecialchars($reportScopeLabel) ?><?php endif; ?></strong>
                            &middot; <?= number_format($totalRows) ?> row<?= $totalRows === 1 ? '' : 's' ?>
                            <?php if ($selectedReport === 'sales_period'): ?>&middot; <?= htmlspecialchars(ucfirst($filters['granularity'])) ?> totals<?php endif; ?>
                        </p>
                        <p class="print-report-filters">
                            <?php if ($isCashierShiftReport): ?>
                                Cashier: <?= htmlspecialchars($printCashierLabel) ?> &middot; Register: <?= htmlspecialchars($printRegisterLabel) ?>
                                <?php if ($cashierShiftId === 'legacy'): ?>&middot; Legacy / Unassigned records<?php endif; ?>
                            <?php else: ?>
                                Product: <?= htmlspecialchars($printProductLabel) ?> &middot; Category: <?= htmlspecialchars($printCategoryLabel) ?>
                            <?php endif; ?>
                            <?php if ($printPreparedBy !== ''): ?>&middot; Prepared by <?= htmlspecialchars($printPreparedBy) ?><?= $printRoleLabel !== '' ? ' (' . htmlspecialchars($printRoleLabel) . ')' : '' ?><?php endif; ?>
                        </p>
                    </div>
                    <div class="section-header">
                        <div>
                            <h2><?= htmlspecialchars($selectedReport === 'sales_period' ? 'Sales report' : $reportCatalog[$selectedReport]) ?><?php if ($selectedReport === 'inventory_valuation'): ?>
                                <span class="info-tooltip no-print">
                                    <button class="info-tooltip-trigger" type="button" aria-label="How Inventory Valuation is computed" aria-describedby="valuation-help"><i class="bi bi-info-circle" aria-hidden="true"></i></button>
                                    <span class="tooltip-box" id="valuation-help" role="tooltip">Value is computed per batch from recorded purchase costs, not the catalog price: the recorded receiving amount prorated by remaining units (PHP 100 for 24 pcs; 12 left = PHP 50), else the batch or receiving unit cost. Catalog cost shows only as Estimated Value; units with no recorded cost land in Cost Missing Qty. Current-stock snapshot: date filters do not apply.</span>
                                </span>
                            <?php endif; ?></h2>
                            <div class="report-meta">
                                <?php if (in_array($selectedReport, ['low_stock', 'inventory_valuation'], true)): ?>
                                    <span>Current stock</span>
                                <?php elseif ($selectedReport === 'expiration'): ?>
                                    <span>As of Today (<?= htmlspecialchars($todayPh) ?>)</span>
                                <?php elseif ($hasSpecificShift): ?>
                                    <span><?= htmlspecialchars($reportScopeLabel) ?></span>
                                <?php else: ?>
                                    <span><?= htmlspecialchars($filters['from']) ?> to <?= htmlspecialchars($filters['to']) ?></span>
                                <?php endif; ?>
                                <span><?= number_format($totalRows) ?> row<?= $totalRows === 1 ? '' : 's' ?></span>
                                <?php if ($selectedReport === 'sales_period'): ?>
                                    <span class="badge"><?= htmlspecialchars(ucfirst($filters['granularity'])) ?> totals</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($reportData['metrics'])): ?>
                        <dl class="report-metrics">
                            <?php foreach ($reportData['metrics'] as $label => $value): ?>
                                <div class="report-metric">
                                    <dt><?= htmlspecialchars((string)$label) ?></dt>
                                    <dd><?= htmlspecialchars((string)$value) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>

                    <?php if (!$reportData['rows']): ?>
                        <?php [$emptyIcon, $emptyTitle, $emptyMessage] = match ($selectedReport) {
                            // Per-report empty state: [icon, title, message].
                            'sales_period' => ['receipt', 'No sales recorded', 'No sales were recorded for this period yet.'],
                            'sales_product' => ['box-seam', 'No product sales', 'No product sales match this period and filters.'],
                            'fast_moving' => ['trophy', 'No sales to rank', 'No product sales match this period and filters.'],
                            'slow_moving' => ['hourglass-split', 'No products to rank', 'No products match the selected filters.'],
                            'sales_category' => ['tag', 'No category sales', 'No category sales match this period and filters.'],
                            'sales_cashier' => ['person-badge', 'No cashier sales', 'No cashier sales were recorded for this period.'],
                            'cashier_shifts' => ['person-badge', 'No shift records found', 'Choose a different date range, cashier, register, or Shift ID.'],
                            'refunds' => ['arrow-counterclockwise', 'No refunds issued', 'No refunds were recorded for this period.'],
                            'gcash_transactions' => ['phone', 'No GCash transactions', 'No GCash exchanges match this period and filters.'],
                            'low_stock' => ['clipboard-check', 'Stock levels look healthy', 'Every product is currently above its reorder level.'],
                            'inventory_valuation' => ['calculator', 'Nothing to value', 'No products match the selected filters.'],
                            'stock_movements' => ['arrow-left-right', 'No stock movements', 'No stock movements were recorded in this period.'],
                            'adjustments' => ['pencil-square', 'No adjustments reported', 'No inventory adjustments were reported in this period.'],
                            'count_variance' => ['card-checklist', 'No counts recorded', 'No inventory counts were recorded in this period.'],
                            'forecast_actual' => ['graph-up', 'No forecast results yet', 'No completed forecast periods fall within this range.'],
                            'expiration' => ['calendar-x', 'No expiring batches', 'No in-stock batches have recorded expiration dates.'],
                            default => ['inbox', 'No records found', 'Try a different date range, product, or category, then generate the report again.'],
                        }; ?>
                        <div class="report-empty-state analytics-empty-state">
                            <span class="analytics-empty-art" aria-hidden="true">
                                <span class="analytics-empty-shape analytics-empty-shape-back"></span>
                                <span class="analytics-empty-shape analytics-empty-shape-front"></span>
                                <span class="analytics-empty-dot"></span>
                                <span class="analytics-empty-icon"><i class="bi bi-<?= htmlspecialchars($emptyIcon) ?>"></i></span>
                            </span>
                            <h3><?= htmlspecialchars($emptyTitle) ?></h3>
                            <p><?= htmlspecialchars($emptyMessage) ?></p>
                            <a href="#report" class="report-adjust-filters no-print">Adjust report filters</a>
                        </div>
                    <?php else: ?>
                    <div class="table-wrap" tabindex="0" role="region" aria-label="Report records">
                        <table class="report-records-table<?= $isCashierShiftReport ? ' cashier-shift-records-table' : '' ?>" data-no-smart-table <?= $isCashierShiftReport ? 'data-no-ghost-rows' : '' ?>>
                            <thead>
                                <tr>
                                    <?php foreach ($reportData['headers'] as $header): ?>
                                        <th scope="col"><?= htmlspecialchars($header) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reportData['rows'] as $row): ?>
                                    <tr>
                                        <?php foreach ($reportData['headers'] as $header):
                                            $cell = (string)($row[$header] ?? '');
                                            $tag = $cell === 'Out of stock' ? 'tag-danger' : ($cell === 'Low stock' ? 'tag-warning' : '');
                                        ?>
                                            <td><?= $tag !== '' ? '<span class="' . $tag . '">' . htmlspecialchars($cell) . '</span>' : htmlspecialchars($cell) ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($validationError === null && $loadError === null): ?>
                <footer class="print-doc-footer" aria-hidden="true">
                    <span><?= htmlspecialchars($printStoreName) ?> &middot; RetailMind report</span>
                    <span>Generated <?= htmlspecialchars($printGeneratedLabel) ?> PHT</span>
                    <span>End of report &middot; <?= number_format($totalRows) ?> row<?= $totalRows === 1 ? '' : 's' ?></span>
                </footer>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </main>
</div>
<script src="<?= htmlspecialchars(app_url('assets/js/info-tooltip.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/info-tooltip.js')) ?>"></script>
<script>
<?php if ($isCashierShiftReport && request_value('print') === '1' && $validationError === null && $loadError === null): ?>
window.addEventListener('load', () => window.print(), {once: true});
<?php endif; ?>
const reportSelect = document.getElementById('report');
const granularityGroup = document.getElementById('granularity_group');
const periodGroup = document.getElementById('period_group');
const fromGroup = document.getElementById('from_group');
const toGroup = document.getElementById('to_group');
function syncReportControls() {
    const hideDates = ['low_stock', 'inventory_valuation', 'expiration'].includes(reportSelect.value);
    if (fromGroup) fromGroup.style.display = hideDates ? 'none' : '';
    if (toGroup) toGroup.style.display = hideDates ? 'none' : '';
    if (granularityGroup) {
        granularityGroup.style.display = reportSelect.value === 'sales_period' ? '' : 'none';
    }
    if (periodGroup) {
        periodGroup.style.display = reportSelect.value === 'gross_profit' ? '' : 'none';
    }
}
if (reportSelect) {
    reportSelect.addEventListener('change', () => {
        syncReportControls();
        const form = document.getElementById('report-filter-form');
        if (form) form.submit();
    });
    syncReportControls();
}

const fromInput = document.getElementById('from');
const toInput = document.getElementById('to');
const periodInput = document.getElementById('period_input');
const gcashPeriod = document.getElementById('gcash-period');
const fiscalPeriodSelect = document.getElementById('fiscal_period_id');
if (fiscalPeriodSelect) {
    fiscalPeriodSelect.addEventListener('change', () => {
        document.getElementById('report-filter-form').requestSubmit();
    });
}
if (gcashPeriod) {
    [fromInput, toInput].forEach(input => input.addEventListener('change', () => { gcashPeriod.value = 'custom'; }));
}
if (fromInput && toInput && periodInput) {
    const onDateChange = () => { periodInput.value = 'custom'; };
    fromInput.addEventListener('change', onDateChange);
    toInput.addEventListener('change', onDateChange);
    // Presets resubmit so the server recomputes from/to; Custom just points at the date fields.
    periodInput.addEventListener('change', () => {
        if (periodInput.value === 'custom') {
            fromInput.focus();
            return;
        }
        const form = document.getElementById('report-filter-form');
        if (form) form.submit();
    });
}
</script>
</body>
</html>
