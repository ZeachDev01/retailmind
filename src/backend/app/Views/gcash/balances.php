<?php
$funds = $live['recorded_balances'] ?? null;
$cash = $funds['service_cash'] ?? null;
$wallet = $funds['wallet_balance'] ?? null;
$balancesEmpty = $funds !== null && $cash === null && $wallet === null;
$balancesExpected = ($funds['state'] ?? null) === 'expected';
?>
<section class="pos-panel gcash-overview-section gcash-funds-panel" aria-labelledby="gcash-admin-balances-title" data-fragment="balances">
    <div class="pos-panel-header">
        <h2 id="gcash-admin-balances-title">Service balances</h2>
        <span class="gcash-funds-scope">Outside report filters</span>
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
        <p class="gcash-funds-state" id="gcash-balances-state"><?= $balancesExpected ? 'Expected balances' : 'Last counted balances' ?></p>
        <div class="gcash-overview-grid gcash-balances-grid" role="group" aria-labelledby="gcash-balances-state">
            <?php foreach (['cash' => ['Service cash', $cash], 'wallet' => ['GCash wallet', $wallet]] as $key => [$label, $amount]): ?>
            <div class="gcash-card gcash-card-balance gcash-balance-card-<?= $key ?>">
                <span class="gcash-card-label"><?= $label ?></span>
                <div class="gcash-card-value" id="admin-expected-<?= $key ?>"><?= $amount === null ? '—' : gcash_admin_money($amount) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ($cash !== null && $wallet !== null): ?>
        <div class="gcash-combined-pool">
            <span>Total funds</span>
            <div class="gcash-combined-amount"><?= gcash_admin_money((float)$cash + (float)$wallet) ?></div>
        </div>
        <?php endif; ?>
        <dl class="gcash-fund-details" id="admin-cash-checked">
            <div><dt>Cashier</dt><dd><?= gcash_admin_e($funds['cashier_name'] ?? '—') ?></dd></div>
            <div><dt><?= $balancesExpected ? 'Session opened' : 'Last counted' ?></dt><dd><?= gcash_admin_e($funds['checked_at_formatted'] ?? '—') ?></dd></div>
        </dl>
    </div>
</section>
