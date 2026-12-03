<?php
$activityEmpty = $activity !== null && (int)$activity['completed_exchange_count'] === 0;
$metrics = [
    ['Cash-in', 'cash_in_principal', 'cash-in-principal'],
    ['Cash-out', 'cash_out_principal', 'cash-out-principal'],
    ['Cash fees', 'gross_fees_cash', 'gross-fees-cash'],
    ['Wallet fees', 'gross_fees_wallet', 'gross-fees-wallet'],
    ['Completed exchanges', 'completed_exchange_count', 'total-tx'],
    ['Gross fees', 'gross_fees_total', 'gross-fees-total'],
];
?>
<div id="gcash-completed-activity" data-fragment="activity-metrics">
    <dl class="gcash-metrics-grid" <?= $activityEmpty ? 'hidden' : '' ?>>
        <?php foreach ($metrics as [$label, $key, $id]): ?>
            <div class="gcash-metric-card">
                <dt class="gcash-card-label" <?= $key === 'gross_fees_total' ? 'title="Fees before returns"' : '' ?>><?= gcash_admin_e($label) ?></dt>
                <dd class="gcash-card-value <?= str_starts_with($key, 'gross_fees') ? 'gcash-income-value' : '' ?>" id="admin-metric-<?= $id ?>"><?= $activity === null ? 'Unavailable' : ($key === 'completed_exchange_count' ? number_format((int)$activity[$key]) : gcash_admin_money($activity[$key])) ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <p class="gcash-activity-empty" <?= !$activityEmpty ? 'hidden' : '' ?>>No completed exchanges for this period.</p>
</div>
