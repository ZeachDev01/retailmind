<?php
$funds = $live['recorded_balances'] ?? null;
$cash = $funds['service_cash'] ?? null;
$wallet = $funds['wallet_balance'] ?? null;
$balancesEmpty = $funds !== null && $cash === null && $wallet === null;
$balancesExpected = ($funds['state'] ?? null) === 'expected';
$totalFunds = $cash !== null && $wallet !== null ? (float)$cash + (float)$wallet : null;
$showSplit = $totalFunds > 0 && $cash >= 0 && $wallet >= 0;
?>
<section class="pos-panel gcash-overview-section gcash-funds-panel" aria-labelledby="gcash-admin-balances-title" data-fragment="balances">
    <div class="pos-panel-header">
        <h2 id="gcash-admin-balances-title">Service balances</h2>
        <span class="gcash-funds-scope">Report filters don’t apply</span>
    </div>

    <p class="gcash-funds-unavailable" role="alert" <?= $funds !== null ? 'hidden' : '' ?>>Service balances unavailable. Refresh to try again.</p>
    <?php if ($balancesEmpty): ?>
    <div class="gcash-empty-state">
        <i class="bi bi-wallet2" aria-hidden="true"></i>
        <h3>No service balances yet</h3>
        <p>Balances appear after a GCash session starts.</p>
    </div>
    <?php endif; ?>
    <div class="gcash-funds-data" <?= $balancesEmpty || $funds === null ? 'hidden' : '' ?>>
        <div class="gcash-funds-summary">
            <p class="gcash-funds-state" id="gcash-balances-state"><?= $balancesExpected ? 'Expected balances' : 'Last counted balances' ?></p>
            <?php if ($totalFunds !== null): ?>
                <div class="gcash-combined-pool">
                    <span>Total funds</span>
                    <strong class="gcash-combined-amount"><?= gcash_admin_money($totalFunds) ?></strong>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($showSplit): ?>
            <svg class="gcash-fund-split" width="100%" height="8" aria-hidden="true">
                <rect width="<?= round(100 * $cash / $totalFunds, 4) ?>%" height="100%" fill="currentColor"/>
            </svg>
        <?php endif; ?>
        <div class="gcash-overview-grid gcash-balances-grid" role="group" aria-labelledby="gcash-balances-state">
            <?php foreach (['cash' => ['Service cash', $cash], 'wallet' => ['GCash wallet', $wallet]] as $key => [$label, $amount]): ?>
            <div class="gcash-card gcash-card-balance gcash-balance-card-<?= $key ?>">
                <span class="gcash-card-label"><i class="bi <?= $key === 'cash' ? 'bi-cash-stack' : 'bi-wallet2' ?>" aria-hidden="true"></i><?= $label ?>
                    <?php if ($showSplit): ?><small><?= number_format(100 * $amount / $totalFunds, 1) ?>%</small><?php endif; ?>
                </span>
                <div class="gcash-card-value" id="admin-expected-<?= $key ?>"><?= $amount === null ? '—' : gcash_admin_money($amount) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <dl class="gcash-fund-details" id="admin-cash-checked">
            <div><dt><i class="bi bi-person" aria-hidden="true"></i>Cashier</dt><dd><?= gcash_admin_e($funds['cashier_name'] ?? '—') ?></dd></div>
            <div><dt><i class="bi bi-clock" aria-hidden="true"></i><?= $balancesExpected ? 'Session opened' : 'Last counted' ?></dt><dd><?= gcash_admin_e($funds['checked_at_formatted'] ?? '—') ?></dd></div>
        </dl>
    </div>
</section>
