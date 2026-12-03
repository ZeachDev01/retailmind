<?php
$summaryCashier = 'All cashiers';
foreach ($report->cashierOptions as $cashier) {
    if ((int)$cashier['user_id'] === $report->cashierId) {
        $summaryCashier = $cashier['display_name'] ?: $cashier['username'];
        break;
    }
}
$summaryDate = match ($report->period) {
    'today' => 'Today',
    'month_to_date' => 'Month-to-date',
    default => $report->startDate === $report->endDate ? $report->startDate : $report->startDate . ' – ' . $report->endDate,
};
?>
<div class="gcash-summary-scope" data-fragment="transactions-summary">
    <span><?= $activity === null ? 'Totals unavailable' : gcash_admin_e($summaryDate . ' · ' . $summaryCashier) ?></span>
    <span id="gcash-matching-record-count" hidden
        data-from="<?= gcash_admin_e($report->startDate) ?>" data-to="<?= gcash_admin_e($report->endDate) ?>"
        data-cashier-id="<?= gcash_admin_e($report->cashierId) ?>" data-search="<?= gcash_admin_e($report->filters['search']) ?>"
        data-type="<?= gcash_admin_e($report->filters['type']) ?>"><?= $activity === null ? 'Unavailable' : (int)$activity['matching_record_count'] ?></span>
</div>
