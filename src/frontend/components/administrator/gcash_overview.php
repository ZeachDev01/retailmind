<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/functions.php';
require_once __DIR__ . '/../../../backend/includes/csrf.php';
require_once __DIR__ . '/../../../backend/includes/gcash_admin.php';

use App\GCash\AdminOverviewReport;
use App\GCash\GCashActivityScopeReport;
use App\GCash\GCashExchangeReview;
use App\GCash\GCashLiveCustodySession;
use App\GCash\GCashSessionHistory;
use App\Services\GCashTransactionService;
use App\Services\PhilippineTime;

require_role(['admin', 'super_admin']);

$config = require __DIR__ . '/../../../backend/config/gcash.php';
$service = new GCashTransactionService($pdo, $config);
$custody = new GCashLiveCustodySession($pdo);
$reportBuilder = new AdminOverviewReport($custody, new GCashActivityScopeReport($pdo), new GCashExchangeReview($pdo, $config, $custody));

$canMutate = current_role() === 'admin' && !(function_exists('is_remote_request') && is_remote_request());

$interventionError = '';
$emergencySuccess = $_SESSION['gcash_emergency_success'] ?? '';
unset($_SESSION['gcash_emergency_success']);
$emergencyMode = filter_input(INPUT_POST, 'emergency_mode');
$emergencySelection = (string)filter_input(INPUT_POST, 'incoming_cashier_id');
$expectedSessionId = filter_input(INPUT_POST, 'expected_session_id', FILTER_VALIDATE_INT);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    try {
        if (!$canMutate || ($_POST['action'] ?? '') !== 'emergency_handover') throw new DomainException('Use the in-Store Administrator Workspace to hand over or stop GCash service.');
        if (!$expectedSessionId || ($_POST['confirmed'] ?? '') !== 'yes') throw new DomainException('Review and confirm the current GCash session.');
        $incoming = match ($emergencyMode) {
            'stop' => null,
            'handover' => filter_var($emergencySelection, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
            default => false,
        };
        if ($incoming === false) throw new DomainException('Select an action and a staff member for handover.');
        if (($_POST['checked'] ?? '') !== 'yes') throw new DomainException('Confirm that you counted the service cash and checked the GCash wallet.');
        $cash = filter_var($_POST['counted_cash'] ?? '', FILTER_VALIDATE_FLOAT);
        $wallet = filter_var($_POST['checked_wallet'] ?? '', FILTER_VALIDATE_FLOAT);
        if ($cash === false || $wallet === false) throw new DomainException('Enter both amounts in pesos.');
        $reason = trim((string)filter_input(INPUT_POST, 'reason'));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) throw new DomainException('Enter a reason between 5 and 255 characters.');
        $service->emergencyHandover((int)$_SESSION['user_id'], $incoming, $cash, $wallet, $reason, [], expectedSessionId: $expectedSessionId);
        $_SESSION['gcash_emergency_success'] = $incoming ? 'GCash handed over. The new staff member must accept each unfinished exchange.' : 'GCash service stopped. Open Needs review for any unfinished exchanges.';
        header('Location: ' . app_url('components/administrator/gcash_overview.php?tab=overview'));
        exit;
    } catch (DomainException $e) {
        $interventionError = $e->getMessage();
    } catch (Throwable $e) {
        $interventionError = \App\Support\OperatorAlert::message($e, 'The GCash action failed. Refresh GCash Overview to check the current session before trying again.');
    }
}
$moneyHistory = null;
$moneyHistoryError = '';
$movementSessions = [];
$movementCashiers = [];
$movementCashier = (string)($_GET['movement_cashier'] ?? '');
$allMoneyHistory = ($_GET['movement_scope'] ?? '') === 'all';
$eligibleCashiers = [];
try {
    if (($_GET['tab'] ?? '') === 'money') {
        try {
            $sessionHistory = new GCashSessionHistory($pdo);
            $movementCashiers = $sessionHistory->cashiers();
            $movementSessions = $sessionHistory->sessionOptions();
            $moneyHistory = $service->getMoneyHistory(['session_id' => $_GET['session_id'] ?? null, 'session_cashier' => $movementCashier, 'funding_only' => !$allMoneyHistory]);
        } catch (Throwable $e) {
            $moneyHistoryError = \App\Support\OperatorAlert::message($e, 'Service fund movements are unavailable. Reload or ask your Administrator to check the records.');
        }
    }
    if ($canMutate) $eligibleCashiers = $service->eligibleHandoverRecipients();
} catch (Throwable $e) {
    error_log((string)$e);
}

$report = $reportBuilder->forRequest($_GET, (string)current_role(), (int)($_SESSION['user_id'] ?? 0));
$live = $report->live;
$eligibleCashiers = array_filter($eligibleCashiers, fn($person) => (int)$person['user_id'] !== (int)($live['controlling_cashier_id'] ?? 0));
$retryEmergency = $interventionError !== '' && $expectedSessionId === (int)($live['session_id'] ?? 0);
$activity = $report->activity;
$filterError = $report->filterError;
$page = $report->page;
$period = $report->period;
$startDate = $report->startDate;
$endDate = $report->endDate;
$cashierId = $report->cashierId;
$activeTab = $report->activeTab;
$reviewTab = in_array($activeTab, ['unresolved', 'reconciliation'], true) ? $activeTab : '';
$activeTab = match ($activeTab) {
    'unresolved' => 'overview',
    'reconciliation' => 'sessions',
    default => $activeTab,
};
?>
<!DOCTYPE html>
<html lang="en">
<head><?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrator GCash Overview</title>
    <link rel="stylesheet" href="<?= gcash_admin_e(theme_url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= gcash_admin_e(theme_url('assets/css/cashier.css')) ?>">
    <link rel="stylesheet" href="<?= gcash_admin_e(theme_url('assets/css/gcash.css')) ?>">
    <link rel="stylesheet" href="<?= gcash_admin_e(theme_url('assets/css/gcash-admin.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/gcash-admin.css')) ?>">
    <link rel="stylesheet" href="<?= gcash_admin_e(theme_url('assets/css/sale-receipt.css')) ?>">
</head>
<body class="admin-page">
<div class="app-shell">
    <?php include __DIR__ . '/../sidebar.php'; ?>
    <main class="main-content" id="gcash-admin-workspace" data-api="<?= gcash_admin_e(app_url('components/administrator/gcash_overview_api.php')) ?>" data-fragments="<?= gcash_admin_e(app_url('components/administrator/gcash_overview_fragments.php')) ?>" data-csrf="<?= gcash_admin_e(csrf_token()) ?>">
        <?php if ($emergencySuccess !== ''): ?>
            <p class="alert alert-success" role="status"><?= gcash_admin_e($emergencySuccess) ?></p>
        <?php endif; ?>
        <header class="gcash-page-heading">
            <div class="gcash-page-title">
                <img class="gcash-session-logo" src="<?= gcash_admin_e(theme_url('assets/img/gcash-brandmark.svg')) ?>" alt="" width="36" height="31">
                <h1>GCash Overview</h1>
                <?php require __DIR__ . '/../../../backend/app/Views/gcash/session_status.php'; ?>
            </div>
        <?php if ($canMutate && !empty($live['session_id'])): ?>
        <button type="button" class="btn btn-secondary" id="emergency-open" aria-haspopup="dialog" aria-controls="emergency-panel">
            <i class="bi bi-shield-exclamation" aria-hidden="true"></i>
            Emergency actions
        </button>
        <dialog class="gcash-emergency" id="emergency-panel" aria-labelledby="emergency-heading">
            <div class="gcash-emergency-header">
                <h2 id="emergency-heading">Emergency handover or stop service</h2>
                <button type="button" class="btn btn-secondary" aria-label="Close emergency actions" data-close-dialog><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= gcash_admin_e(generate_csrf_token()) ?>">
                <input type="hidden" name="action" value="emergency_handover">
                <input type="hidden" name="expected_session_id" value="<?= (int)$live['session_id'] ?>">
                <?php if ($interventionError !== ''): ?><div class="alert alert-danger" role="alert"><?= gcash_admin_e($interventionError) ?></div><?php endif; ?>
                <fieldset>
                    <legend>Choose an action for <?= gcash_admin_e($live['controlling_cashier_name'] ?? 'the current cashier') ?> &middot; Session #<?= (int)$live['session_id'] ?></legend>
                    <div class="gcash-emergency-row">
                        <label class="gcash-confirmation">
                            <input type="radio" name="emergency_mode" value="handover" required <?= !$eligibleCashiers ? 'disabled' : ($retryEmergency && $emergencyMode === 'handover' ? 'checked' : '') ?>>
                            Hand over to staff
                        </label>
                        <label class="gcash-confirmation">
                            <input type="radio" name="emergency_mode" value="stop" required <?= $retryEmergency && $emergencyMode === 'stop' ? 'checked' : '' ?>>
                            Stop GCash service
                        </label>
                    </div>
                </fieldset>
                <?php if (!$eligibleCashiers): ?>
                    <small>Handover unavailable. No other eligible staff member has an open shift.</small>
                <?php endif; ?>
                <label id="emergency-recipient" for="emergency-incoming-cashier" hidden>Staff member taking over
                    <select id="emergency-incoming-cashier" class="form-control" name="incoming_cashier_id" required disabled>
                        <option value="">Choose staff on an open shift</option>
                        <?php foreach ($eligibleCashiers as $person): ?>
                            <option value="<?= (int)$person['user_id'] ?>" <?= $retryEmergency && $emergencySelection === (string)$person['user_id'] ? 'selected' : '' ?>><?= gcash_admin_e($person['display_name'] . ' (@' . $person['username'] . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="gcash-emergency-impact" id="emergency-impact" role="status"></p>
                <div class="gcash-emergency-row">
                    <label for="emergency-counted-cash">Cash counted for GCash (PHP)
                        <input id="emergency-counted-cash" class="form-control" name="counted_cash" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" autocomplete="off" value="<?= $retryEmergency ? gcash_admin_e((string)filter_input(INPUT_POST, 'counted_cash')) : '' ?>" required>
                    </label>
                    <label for="emergency-checked-wallet">Balance shown in GCash (PHP)
                        <input id="emergency-checked-wallet" class="form-control" name="checked_wallet" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" autocomplete="off" value="<?= $retryEmergency ? gcash_admin_e((string)filter_input(INPUT_POST, 'checked_wallet')) : '' ?>" required>
                    </label>
                </div>
                <label for="emergency-reason">Reason (5&ndash;255 characters)
                    <textarea id="emergency-reason" class="form-control" name="reason" required minlength="5" maxlength="255" rows="2"><?= $retryEmergency ? gcash_admin_e((string)filter_input(INPUT_POST, 'reason')) : '' ?></textarea>
                </label>
                <div class="gcash-emergency-footer">
                    <label class="gcash-confirmation" for="emergency-checked">
                        <input id="emergency-checked" name="checked" type="checkbox" value="yes" required>
                        <span>I counted the service cash and checked the GCash wallet balance.</span>
                    </label>
                    <button class="btn btn-primary" id="emergency-review" type="submit">Review action</button>
                </div>
                <dialog id="gcash-emergency-dialog" aria-labelledby="emergency-title">
                    <h2 id="emergency-title">Close session #<?= (int)$live['session_id'] ?> for <?= gcash_admin_e($live['controlling_cashier_name'] ?? 'the current cashier') ?>?</h2>
                    <p id="emergency-outcome"></p>
                    <dl>
                        <dt>Service cash</dt><dd id="emergency-cash-review"></dd>
                        <dt>GCash wallet</dt><dd id="emergency-wallet-review"></dd>
                        <dt>Reason</dt><dd id="emergency-reason-review"></dd>
                    </dl>
                    <div class="gcash-actions">
                        <button class="btn btn-secondary" type="button" data-close-dialog autofocus>Go back</button>
                        <button class="btn btn-primary" id="emergency-submit" name="confirmed" value="yes" type="submit">Confirm handover</button>
                    </div>
                </dialog>
            </form>
        </dialog>
        <?php elseif ($interventionError !== ''): ?>
            <p class="alert alert-danger" role="alert"><?= gcash_admin_e($interventionError) ?></p>
        <?php endif; ?>
        </header>
        <nav class="gcash-section-nav gcash-tablist" role="tablist" aria-label="GCash overview sections">
            <?php foreach (['overview' => 'Overview', 'transactions' => 'Transactions', 'sessions' => 'Sessions', 'money' => 'Fund movements'] as $key => $label): ?>
                <button type="button" role="tab" class="gcash-tab <?= $key === $activeTab ? 'active' : '' ?>" id="gcash-tab-<?= $key ?>" aria-controls="tab-<?= $key ?>" aria-selected="<?= $key === $activeTab ? 'true' : 'false' ?>" tabindex="<?= $key === $activeTab ? '0' : '-1' ?>">
                    <i class="bi <?= ['overview' => 'bi-wallet2', 'transactions' => 'bi-arrow-left-right', 'sessions' => 'bi-clock-history', 'money' => 'bi-arrow-down-up'][$key] ?>" aria-hidden="true"></i>
                    <?= $label ?>
                </button>
            <?php endforeach; ?>
        </nav>
        <p class="alert alert-danger" id="gcash-tab-error" role="alert" hidden>Could not load records. Select the tab again to retry.</p>

        <div id="tab-overview" role="tabpanel" aria-labelledby="gcash-tab-overview" tabindex="0" <?= $activeTab !== 'overview' ? 'hidden' : '' ?>>
        <div class="gcash-balances-row">
            <?php require __DIR__ . '/../../../backend/app/Views/gcash/balances.php'; ?>
            <?php require __DIR__ . '/../../../backend/app/Views/gcash/outstanding_reviews.php'; ?>
        </div>
        </div>

        <div id="tab-transactions" role="tabpanel" aria-labelledby="gcash-tab-transactions" tabindex="0" <?= $activeTab !== 'transactions' ? 'hidden' : '' ?>>
        <section class="pos-panel gcash-overview-section gcash-transactions-panel" aria-labelledby="gcash-reporting-title">
            <div class="gcash-summary">
                <div class="gcash-summary-header">
                    <div class="gcash-summary-title">
                        <i class="bi bi-bar-chart-line gcash-panel-icon" aria-hidden="true"></i>
                        <h2 id="gcash-reporting-title">Summary</h2>
                        <?php require __DIR__ . '/../../../backend/app/Views/gcash/transactions_summary.php'; ?>
                    </div>
                    <?php if (current_role() === 'admin'): ?>
                    <div class="gcash-export" data-export-url="<?= gcash_admin_e(app_url('components/report/report_generation.php')) ?>">
                        <button type="button" class="btn btn-secondary" id="gcash-export-toggle" aria-expanded="false" aria-controls="gcash-export-options" <?= empty($activity['matching_record_count']) ? 'disabled' : '' ?>>
                            <i class="bi bi-download" aria-hidden="true"></i> Export <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div class="gcash-export-options" id="gcash-export-options" hidden>
                            <p data-export-count></p>
                            <button type="button" class="btn btn-secondary" data-export-action="export_csv"><i class="bi bi-download" aria-hidden="true"></i> Export CSV</button>
                            <button type="button" class="btn btn-secondary" data-export-action="preview_gcash_pdf"><i class="bi bi-printer" aria-hidden="true"></i> Print / Save as PDF</button>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php require __DIR__ . '/../../../backend/app/Views/gcash/activity_metrics.php'; ?>
            </div>
            <?php if (current_role() === 'admin'): ?>
            <div class="gcash-export-feedback" id="gcash-export-feedback" hidden>
                <span id="gcash-export-status" role="status"></span>
                <button type="button" class="btn btn-secondary" id="gcash-export-retry" hidden>Try again</button>
            </div>
            <?php endif; ?>
            <div class="gcash-transaction-filters" id="gcash-transaction-filters" data-today="<?= gcash_admin_e(PhilippineTime::today()) ?>">
                <div class="gcash-field gcash-filter-search">
                    <label for="gcash-search" class="gcash-filter-label"><i class="bi bi-search" aria-hidden="true"></i> Search</label>
                    <input type="search" id="gcash-search" name="search" form="gcash-admin-filter-form" maxlength="200" class="form-control" autocomplete="off" value="<?= gcash_admin_e($_GET['search'] ?? '') ?>" placeholder="Reference, shift, or cashier">
                </div>
                <input type="hidden" name="type" form="gcash-admin-filter-form" id="gcash-type-filter" value="<?= gcash_admin_e($_GET['type'] ?? 'all') ?>">
                <div class="gcash-field">
                    <label for="gcash-reporting-period" class="gcash-filter-label"><i class="bi bi-clock-history" aria-hidden="true"></i> Period</label>
                    <select id="gcash-reporting-period" name="period" form="gcash-admin-filter-form" class="form-control" autocomplete="off">
                        <?php foreach (['today' => 'Today', 'month_to_date' => 'Month-to-date', 'custom' => 'Custom dates'] as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $period === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gcash-field gcash-filter-cashier">
                    <label for="filter-cashier-id" class="gcash-filter-label"><i class="bi bi-person-badge" aria-hidden="true"></i> Cashier</label>
                    <select id="filter-cashier-id" name="cashier_id" form="gcash-admin-filter-form" class="form-control" autocomplete="off">
                        <option value="">All cashiers</option>
                        <?php foreach ($report->cashierOptions as $c): ?>
                            <option value="<?= gcash_admin_e($c['user_id']) ?>" <?= $cashierId === (int)$c['user_id'] ? 'selected' : '' ?>>
                                <?= gcash_admin_e($c['display_name'] ?: $c['username']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="gcash-field gcash-report-start"><label for="filter-start-date" class="gcash-filter-label"><i class="bi bi-calendar-event" aria-hidden="true"></i> Start date</label><input type="date" id="filter-start-date" required name="start_date" form="gcash-admin-filter-form" class="form-control" autocomplete="off" value="<?= gcash_admin_e($startDate) ?>"></div>
                <div class="gcash-field gcash-report-end"><label for="filter-end-date" class="gcash-filter-label"><i class="bi bi-calendar-check" aria-hidden="true"></i> End date</label><input type="date" id="filter-end-date" required name="end_date" form="gcash-admin-filter-form" class="form-control" autocomplete="off" value="<?= gcash_admin_e($endDate) ?>"></div>
                <?php require __DIR__ . '/../../../backend/app/Views/gcash/transactions_type_pills.php'; ?>
                <div class="gcash-actions gcash-filter-actions">
                    <button type="submit" form="gcash-admin-filter-form" class="btn btn-primary" id="btn-apply-filters">
                        <i class="bi bi-funnel-fill" aria-hidden="true"></i>Apply filters
                    </button>
                    <a href="<?= gcash_admin_e(app_url('components/administrator/gcash_overview.php?tab=transactions')) ?>" class="btn btn-secondary" id="btn-reset-filters">
                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Reset filters
                    </a>
                </div>
                <?php require __DIR__ . '/../../../backend/app/Views/gcash/filter_error.php'; ?>
                <p id="gcash-filter-status" role="status" aria-live="polite"></p>
            </div>
            <div class="gcash-table-wrap" tabindex="0" role="region" aria-label="Store-wide transaction history">
                <table class="table" id="gcash-admin-history-table" data-no-ghost-rows data-no-smart-table>
                    <thead>
                        <tr>
                            <th scope="col">Date &amp; time</th>
                            <th scope="col">Reference</th>
                            <th scope="col">Type</th>
                            <th scope="col">Principal</th>
                            <th scope="col">Fee</th>
                            <th scope="col">Status</th>
                            <th scope="col">Cashier</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <?php require __DIR__ . '/../../../backend/app/Views/gcash/transactions_body.php'; ?>
                </table>
            </div>
            <?php require __DIR__ . '/../../../backend/app/Views/gcash/transactions_pagination.php'; ?>
        </section>

        </div>

        <dialog id="tab-reconciliation" class="gcash-review-drawer" aria-labelledby="gcash-admin-diff-title" data-initial-open="<?= $reviewTab === 'reconciliation' ? 'true' : 'false' ?>">
        <button type="button" class="btn btn-secondary gcash-drawer-close" aria-label="Close" data-close-dialog><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        <!-- SECTION 4: Reconciliation Differences -->
        <?php require __DIR__ . '/../../../backend/app/Views/gcash/reconciliation_panel.php'; ?>

        </dialog>

        <div id="tab-sessions" role="tabpanel" aria-labelledby="gcash-tab-sessions" tabindex="0" <?= $activeTab !== 'sessions' ? 'hidden' : '' ?>>
            <div class="gcash-session-actions"><button type="button" id="gcash-tab-reconciliation" class="btn btn-secondary" data-review-tab="reconciliation" aria-haspopup="dialog" aria-controls="tab-reconciliation"><i class="bi bi-journal-check" aria-hidden="true"></i> Closing checks <span class="gcash-badge" data-fragment="reconciliation-badge"><?= $report->pendingClosingDifferenceCount === null ? 'Unavailable' : $report->pendingClosingDifferenceCount . ' pending' ?></span></button></div>
            <?php if ($activeTab === 'sessions') {
                $sessionHistoryCashierId = null;
                $sessionHistoryPath = app_url('components/administrator/gcash_overview.php');
                require __DIR__ . '/../../../backend/app/Views/gcash/session_history.php';
            } ?>
        </div>

        <dialog id="tab-unresolved" class="gcash-review-drawer" aria-labelledby="gcash-admin-nc-title" data-initial-open="<?= $reviewTab === 'unresolved' ? 'true' : 'false' ?>">
        <button type="button" class="btn btn-secondary gcash-drawer-close" aria-label="Close" data-close-dialog><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        <!-- SECTION 5: Unresolved Exchanges (Needs Checking) -->
        <?php require __DIR__ . '/../../../backend/app/Views/gcash/unresolved_panel.php'; ?>

        </dialog>

        <form method="get" action="<?= gcash_admin_e(app_url('components/administrator/gcash_overview.php')) ?>" id="gcash-admin-filter-form">
            <input type="hidden" name="tab" value="<?= gcash_admin_e($activeTab) ?>">
        </form>
        <dialog id="gcash-record-details" class="gcash-filter-drawer" aria-labelledby="gcash-record-details-title">
            <div class="pos-panel-header"><h2 id="gcash-record-details-title">Record details</h2><button type="button" class="btn btn-secondary" data-close-dialog>Close</button></div>
            <div id="gcash-record-details-body"></div>
        </dialog>

        <dialog id="gcash-verify-dialog" aria-labelledby="gcash-verify-title">
            <h2 id="gcash-verify-title">Verify &amp; Clear Exchange</h2>
            <p>Clears the exchange and posts only the remaining movements.</p>
            <p class="gcash-dialog-routing text-muted">Failed exchange? Verify &amp; Clear cannot dismiss it — cancel it in the <a href="<?= gcash_admin_e(app_url('components/cashier/gcash.php')) ?>" class="gcash-switch-link">Cashier workspace</a>.</p>
            <form id="gcash-verify-form">
                <input type="hidden" id="gcash-verify-tx" name="transaction_id">
                <input type="hidden" id="gcash-verify-cashier-id" name="cashier_id">
                <div class="gcash-field"><label for="gcash-verify-reference">GCash reference number</label><input class="form-control" id="gcash-verify-reference" name="reference" autocomplete="off" required inputmode="numeric" pattern="[0-9]{13}" minlength="13" maxlength="13"></div>
                <label class="gcash-confirmation"><input type="checkbox" id="gcash-verify-wallet" name="confirmed_wallet" required> Wallet transfer confirmed in the GCash app</label>
                <div class="gcash-field"><label for="gcash-verify-cash-finding">Cash check evidence &amp; finding</label><input class="form-control" id="gcash-verify-cash-finding" name="cash_finding" autocomplete="off" required placeholder="Describe physical service cash check and finding…" value="Physical service cash verified"></div>
                <label class="gcash-confirmation"><input type="checkbox" id="gcash-verify-cash" name="confirmed_cash" required> Physical service cash exchange confirmed</label>
                <div class="gcash-field"><label for="gcash-verify-wallet-finding">Wallet check evidence &amp; finding</label><input class="form-control" id="gcash-verify-wallet-finding" name="wallet_finding" autocomplete="off" required placeholder="Describe GCash app wallet check and finding…" value="Wallet transfer verified in GCash app"></div>
                <p id="gcash-verify-error" role="alert"></p>
                <div class="gcash-actions"><button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button><button type="submit" class="btn btn-primary">Verify &amp; Clear</button></div>
            </form>
        </dialog>
        <dialog id="txDetailModal" aria-labelledby="tx-detail-title">
            <h2 id="tx-detail-title">Transaction Breakdown</h2>
            <dl id="tx-detail-fields"></dl>
            <div class="gcash-actions"><button type="button" class="btn btn-secondary" data-close-dialog>Close</button></div>
        </dialog>
        <div id="tab-money" data-loaded="<?= $moneyHistory !== null ? 'true' : 'false' ?>" role="tabpanel" aria-labelledby="gcash-tab-money" tabindex="0" <?= $activeTab !== 'money' ? 'hidden' : '' ?>>
            <section class="pos-panel gcash-overview-section" aria-labelledby="gcash-money-title">
            <div class="pos-panel-header">
                <div class="pos-panel-title">
                    <i class="bi bi-journal-text gcash-panel-icon" aria-hidden="true"></i>
                    <h2 id="gcash-money-title">Service Fund Movements</h2>
                </div>
                <span class="info-tooltip">
                    <button class="info-tooltip-trigger" type="button" aria-describedby="gcash-money-rules">Time &amp; corrections <i class="bi bi-info-circle" aria-hidden="true"></i></button>
                    <span class="tooltip-box" id="gcash-money-rules" role="tooltip">Completed exchanges show completion time. Unfinished exchanges show start time. Corrections show when they were recorded.</span>
                </span>
            </div>
            <form method="get" class="gcash-money-filters">
                <input type="hidden" name="tab" value="money">
                <div class="gcash-field"><label for="gcash-money-scope"><i class="bi bi-list-ul" aria-hidden="true"></i> Records</label><select class="form-control" id="gcash-money-scope" name="movement_scope"><option value="funds" <?= !$allMoneyHistory ? 'selected' : '' ?>>Service fund movements</option><option value="all" <?= $allMoneyHistory ? 'selected' : '' ?>>All money history</option></select></div>
                <div class="gcash-field"><label for="gcash-money-cashier"><i class="bi bi-person-badge" aria-hidden="true"></i> Cashier</label><select class="form-control" id="gcash-money-cashier" name="movement_cashier"><option value="">All cashiers</option><?php foreach ($movementCashiers as $person): ?><option value="<?= (int)$person['user_id'] ?>" <?= $movementCashier === (string)$person['user_id'] ? 'selected' : '' ?>><?= gcash_admin_e($person['cashier_name']) ?></option><?php endforeach; ?></select></div>
                <div class="gcash-field"><label for="gcash-money-session"><i class="bi bi-clock-history" aria-hidden="true"></i> GCash session</label><select class="form-control" id="gcash-money-session" name="session_id"><option value="">All sessions</option><?php foreach ($movementSessions as $session): ?><option value="<?= (int)$session['session_id'] ?>" data-cashier="<?= (int)$session['cashier_id'] ?>" <?= (string)($_GET['session_id'] ?? '') === (string)$session['session_id'] ? 'selected' : '' ?>><?= gcash_admin_e('#' . $session['session_id'] . ' · ' . $session['cashier_name'] . ' · ' . $session['opened_at'] . ' · ' . ucfirst($session['status'])) ?></option><?php endforeach; ?></select></div>
                <div class="gcash-actions gcash-filter-actions">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-funnel-fill" aria-hidden="true"></i> Apply filters</button>
                    <a class="btn btn-secondary" href="?tab=money<?= $allMoneyHistory ? '&amp;movement_scope=all' : '' ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> All sessions</a>
                </div>
            </form>
            <?php if ($moneyHistoryError !== ''): ?>
                <p role="alert"><?= gcash_admin_e($moneyHistoryError) ?></p>
            <?php elseif ($moneyHistory === null): ?>
                <p role="status">Loading fund movements…</p>
            <?php elseif (!$moneyHistory): ?>
                <div class="gcash-empty-state">
                    <i class="bi bi-arrow-down-up" aria-hidden="true"></i>
                    <h3><?= $allMoneyHistory ? 'No matching records' : 'No fund movements found' ?></h3>
                    <?php if ($movementCashier !== '' || !empty($_GET['session_id'])): ?><p>Try another cashier or session.</p><?php endif; ?>
                </div>
            <?php else: ?>
            <div class="gcash-table-wrap" tabindex="0" role="region" aria-label="GCash money history">
                <table class="gcash-table" id="gcash-money-table" data-no-ghost-rows data-no-smart-table>
                    <thead><tr>
                        <th scope="col">Date &amp; time</th>
                        <th scope="col">Movement</th>
                        <th scope="col">Session</th>
                        <th scope="col">Cash change</th>
                        <th scope="col">Wallet change</th>
                        <th scope="col">Recorded by</th>
                        <th scope="col">Evidence &amp; reason</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($moneyHistory as $movement):
                        if ($movement['kind'] === 'funding_movement') {
                            $change = $movement['direction'] === 'in' ? $movement['amount'] : -$movement['amount'];
                            $cashChange = $movement['fund_type'] === 'cash' ? $change : null;
                            $walletChange = $movement['fund_type'] === 'wallet' ? $change : null;
                        } else {
                            $cashChange = $movement['service_cash_delta'];
                            $walletChange = $movement['wallet_delta'];
                        }
                    ?>
                        <tr>
                            <td><time datetime="<?= gcash_admin_e($movement['created_at']) ?>" title="<?= gcash_admin_e($movement['created_at']) ?>"><?= gcash_admin_date(PhilippineTime::format($movement['created_at'])) ?></time></td>
                            <td>
                                <strong><?= gcash_admin_e(ucfirst(str_replace('_', ' ', $movement['movement_type']))) ?></strong>
                                <?php if (empty($movement['is_actual_movement'])): ?><small class="gcash-cell-meta">No money moved</small><?php endif; ?>
                            </td>
                            <td>
                                <strong>#<?= (int)$movement['session_id'] ?></strong>
                                <?php if (!empty($movement['linked_transaction_id'])): ?><small class="gcash-cell-meta">Exchange #<?= (int)$movement['linked_transaction_id'] ?></small><?php endif; ?>
                                <?php if (!empty($movement['linked_session_id'])): ?><small class="gcash-cell-meta">Recovery for session #<?= (int)$movement['linked_session_id'] ?></small><?php endif; ?>
                            </td>
                            <td><?= gcash_admin_delta($cashChange) ?></td>
                            <td><?= gcash_admin_delta($walletChange) ?></td>
                            <td>
                                <?= gcash_admin_e($movement['recorder_name'] ?? '—') ?>
                                <?php if (!empty($movement['authorizer_name'])): ?><small class="gcash-cell-meta">Approved by <?= gcash_admin_e($movement['authorizer_name']) ?></small><?php endif; ?>
                            </td>
                            <td>
                                <?php if ((string)$movement['evidence'] !== ''): ?>
                                    <?= gcash_admin_e($movement['evidence']) ?>
                                    <?php if ((string)$movement['reason'] !== ''): ?><small class="gcash-cell-meta"><?= gcash_admin_e($movement['reason']) ?></small><?php endif; ?>
                                <?php else: ?>
                                    <?= (string)$movement['reason'] !== '' ? gcash_admin_e($movement['reason']) : '—' ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            </section>
        </div>
        <!-- Closing-difference review dialog -->
        <dialog id="gcash-admin-waiver-dialog" aria-labelledby="waiver-dialog-title">
            <h2 id="waiver-dialog-title" class="gcash-dialog-title">Mark Closing Difference Reviewed</h2>
            <p>The variance stays on record. Your findings are logged; this does not settle repayment.</p>
            <div id="admin-waiver-summary" class="gcash-waiver-summary">
                <p class="gcash-waiver-session"><strong>Session:</strong> #<span id="waiver-target-session"></span> (<span id="waiver-target-cashier"></span>)</p>
                <p class="gcash-waiver-cash"><strong>Cash Variance:</strong> <span id="waiver-target-cash-var"></span></p>
                <p><strong>Wallet Variance:</strong> <span id="waiver-target-wallet-var"></span></p>
            </div>
            <div id="admin-waiver-error" class="alert alert-danger gcash-waiver-error" hidden></div>
            <form id="admin-waiver-form">
                <label class="gcash-confirmation"><input id="admin-review-cash-checked" name="cash_checked" type="checkbox" required> I checked the physical service cash difference.</label>
                <div class="gcash-field"><label for="admin-review-cash-explanation">Physical service cash findings</label><textarea class="form-control" id="admin-review-cash-explanation" name="cash_explanation" required maxlength="500" rows="2"></textarea></div>
                <label class="gcash-confirmation"><input id="admin-review-wallet-checked" name="wallet_checked" type="checkbox" required> I checked the GCash wallet difference.</label>
                <div class="gcash-field"><label for="admin-review-wallet-explanation">GCash wallet findings</label><textarea class="form-control" id="admin-review-wallet-explanation" name="wallet_explanation" required maxlength="500" rows="2"></textarea></div>
                <input type="hidden" id="waiver-session-id" name="session_id" value="">
                <div class="gcash-field">
                    <label for="admin-waiver-notes" class="gcash-waiver-label">Investigation explanation (5–500 characters)</label>
                    <textarea id="admin-waiver-notes" name="waiver_notes" class="form-control" rows="3" required minlength="5" maxlength="500" placeholder="Explain the conclusion of the physical cash and wallet checks…"></textarea>
                </div>
                <div class="gcash-actions gcash-waiver-actions">
                    <button type="button" class="btn btn-secondary" id="admin-waiver-cancel-btn">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="admin-waiver-confirm-btn">Mark reviewed</button>
                </div>
            </form>
        </dialog>
    </main>
    <?php require __DIR__ . '/../../../backend/app/Views/gcash_receipt_dialog.php'; ?>
</div>
<script src="<?= gcash_admin_e(app_url('assets/js/sale-receipt.js')) ?>"></script>
<script src="<?= gcash_admin_e(app_url('assets/js/sale-receipt-dialog.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/sale-receipt-dialog.js')) ?>"></script>
<script src="<?= gcash_admin_e(app_url('assets/js/gcash-admin-overview.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/gcash-admin-overview.js')) ?>"></script>
<script src="<?= gcash_admin_e(app_url('assets/js/info-tooltip.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/info-tooltip.js')) ?>"></script>
</body>
</html>
