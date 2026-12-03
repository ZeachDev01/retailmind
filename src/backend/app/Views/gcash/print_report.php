<?php
require_once __DIR__ . '/../../../includes/gcash_admin.php';
$gcashCashier = 'All cashiers';
foreach ($cashiers as $cashier) {
    if ((string)$cashier['user_id'] === $filters['cashier_id']) {
        $gcashCashier = $cashier['display_name'] ?: $cashier['username'];
        break;
    }
}
$gcashRange = $fromDateObj->format('M j, Y');
if ($filters['from'] !== $filters['to']) $gcashRange .= ' – ' . $toDateObj->format('M j, Y');
$gcashMetrics = [
    'Cash-in' => 'cash_in_principal',
    'Cash-out' => 'cash_out_principal',
    'Cash fees' => 'gross_fees_cash',
    'Wallet fees' => 'gross_fees_wallet',
    'Completed exchanges' => 'completed_exchange_count',
    'Gross fees' => 'gross_fees_total',
];
$moneyColumns = ['Principal', 'Fee', 'Service Cash Movement', 'Wallet Movement', 'Legacy Reference Amount'];
$columnWidths = [10, 10, 6, 7, 5, 6, 7, 9, 5, 9, 8, 8, 10];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GCash Transactions</title>
    <style><?php readfile(__DIR__ . '/../../../../frontend/assets/css/report-print-preview.css'); ?></style>
</head>
<body class="print-preview-landscape">
    <div class="report-preview-actions">
        <button type="button" id="gcash-print-report">Print / Save as PDF</button>
    </div>
    <main class="report-preview-sheet">
        <header class="report-preview-heading">
            <div>
                <h1>GCash Transactions</h1>
                <p><?= gcash_admin_e(trim((string)($store['store_name'] ?? '')) ?: 'Shalom Store') ?></p>
            </div>
            <p>Generated <?= gcash_admin_e($nowPh->format('M j, Y · g:i A')) ?> PHT</p>
        </header>
        <section class="report-preview-summary" aria-labelledby="print-summary-title">
            <h2 id="print-summary-title">Summary</h2>
            <p><?= gcash_admin_e($gcashRange) ?> · <?= gcash_admin_e($gcashCashier) ?></p>
            <dl>
                <?php foreach ($gcashMetrics as $label => $key): ?>
                    <div><dt><?= gcash_admin_e($label) ?></dt><dd><?= $key === 'completed_exchange_count' ? number_format((int)$gcashSummary[$key]) : gcash_admin_money($gcashSummary[$key]) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>
        <section aria-labelledby="print-results-title">
            <h2 id="print-results-title">Matching transactions</h2>
            <p><?= number_format(count($reportData['rows'])) ?> <?= count($reportData['rows']) === 1 ? 'match' : 'matches' ?> · <?= gcash_admin_e($filters['type'] === 'all' ? 'All types' : $filters['type']) ?><?= $filters['search'] !== '' ? ' · Search: ' . gcash_admin_e($filters['search']) : '' ?></p>
            <div class="report-preview-table" role="region" aria-label="Matching transactions" tabindex="0">
                <table>
                    <colgroup><?php foreach ($columnWidths as $width): ?><col style="width: <?= $width ?>%"><?php endforeach; ?></colgroup>
                    <thead><tr><?php foreach ($reportData['headers'] as $column): ?><th scope="col"><?= gcash_admin_e($column) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach ($reportData['rows'] as $row): ?>
                        <tr>
                        <?php foreach ($reportData['headers'] as $column):
                            $value = $row[$column] ?? '—';
                            $money = in_array($column, $moneyColumns, true);
                            if (($money || $column === 'Fee Location' || $column === 'Shift') && $value === 'Not recorded') $value = '—';
                        ?>
                            <td<?= $money ? ' class="report-preview-money"' : '' ?>><?= $money && is_numeric($value) ? gcash_admin_money($value) : gcash_admin_e($value) ?></td>
                        <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="report-preview-note">A dash means the field has no recorded value.</p>
        </section>
    </main>
</body>
</html>
