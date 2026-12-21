<?php
// cashier/refunds.php — Append-only Cash Refunds (ticket #92).
//
// A Cashier issues a full or partial refund against one of their own completed
// sales. The refund is a new record: the completed sale is never edited, and
// what is left refundable on it is a sum over the refunds already issued
// against it. This page holds no rules of its own — the workspace check, the
// remaining-balance caps, the reason set, the Restockable/Damaged
// classification, and the Protected Audit Record all live in CashRefundService,
// because this form can be posted directly and a hand-crafted request must not
// be able to skip any of them.
//
// The refund is settled on the original payment method, so a card or e-wallet
// refund is recorded here too; only a cash refund reduces the drawer's expected
// cash, and the shift page shows that figure.
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/functions.php';
require_once __DIR__ . '/../../../backend/app/Services/CashierShiftService.php';
require_once __DIR__ . '/../../../backend/app/Services/CashRefundService.php';
require_once __DIR__ . '/../../../backend/app/Receipts/ReceiptEngine.php';

require_once __DIR__ . '/../../../backend/app/Services/CashierOperationalHistoryService.php';

use App\Services\CashRefundService;
use App\Services\CashierShiftService;

require_role(['cashier']);
$storeId = store_scope_id($pdo);

$shiftService = new CashierShiftService($pdo);
$refundService = new CashRefundService($pdo, $shiftService);

$actorId = (int)$_SESSION['user_id'];
// The active workspace, never the account's stored role (#86).
$actorRole = (string)current_role();
$conditionService = new \App\Services\RefundReturnConditionService($pdo);
if (isset($_GET['condition_details'])) {
    try {
        $conditionLines = $conditionService->details($actorId, $actorRole, (int)$_GET['condition_details']);
        require __DIR__ . '/../../../backend/app/Views/refund_return_conditions.php';
    } catch (DomainException $e) { http_response_code(403); echo htmlspecialchars($e->getMessage()); }
    exit;
}
$openShift = $shiftService->getOpenShift($actorId);
$registerLocked = $shiftService->isRegisterLocked($actorId);

// A Cashier can be the operator of a Register even without a shift open, so the
// shift is refreshed rather than captured once, and a locked Register is
// explained here while the refusal itself lives in the service.
$canRefund = $openShift !== null && !$registerLocked;

$error = '';
$retry = [];
$unconfirmed = false;
$saleId = (int)($_REQUEST['sale_id'] ?? 0);
$exceptionToken = trim((string)($_POST['exception_token'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    $saleId = (int)($_POST['sale_id'] ?? 0);

    try {
        if (($_POST['action'] ?? '') === 'correct_condition') {
            $savedLine = $conditionService->correctSubmission($actorId, $actorRole, $_POST);
            $_SESSION['condition_correction_saved'] = $savedLine['confirmation'];
            $_SESSION['condition_correction_refund'] = (int)$savedLine['refund_id'];
            header('Location: ' . app_url('components/cashier/refunds.php?condition_saved=1'), true, 303);
            exit;
        } elseif (($_POST['action'] ?? '') === 'exception_lookup') {
            $exceptionToken = (new \App\Services\RefundExceptionService($pdo))->openSale($actorId, $actorRole, $saleId,
                (string)($_POST['approver_username'] ?? ''), (string)($_POST['approver_password'] ?? ''), (string)($_POST['exception_reason'] ?? ''));
        } else {
        // The form posts one row per line: quantity[line_id] and
        // disposition[line_id]. Only the rows with a quantity are returned, so
        // the page can render every line of the sale and let the Cashier leave
        // the ones they are not returning at zero.
        $quantities = (array)($_POST['quantity'] ?? []);
        $dispositions = (array)($_POST['disposition'] ?? []);
        $items = [];
        foreach ($quantities as $lineId => $quantity) {
            $rawQty = trim((string)$quantity);
            if ($rawQty === '' || $rawQty === '0') {
                continue;
            }
            $items[(int)$lineId] = [
                'quantity' => $rawQty,
                'disposition' => (string)($dispositions[$lineId] ?? ''),
            ];
        }

        $refundId = $refundService->refund(
            $actorId,
            $actorRole,
            $saleId,
            $items,
            (string)($_POST['reason'] ?? ''),
            (string)($_POST['note'] ?? ''),
            (string)($_POST['payment_reference'] ?? ''),
            ($_POST['external_completed'] ?? '') === '1',
            $exceptionToken === '' ? null : ['token'=>$exceptionToken,
                'username'=>(string)($_POST['approver_username'] ?? ''), 'password'=>(string)($_POST['approver_password'] ?? '')]
        );
        $_SESSION['completed_refunds'] = array_slice($_SESSION['completed_refunds'] ?? [], -19, null, true);
        $_SESSION['completed_refunds'][$refundId] = ($_POST['auto_print_receipt'] ?? '') === '1' && !is_remote_request();
        $receiptUrl = app_url('components/cashier/refunds.php?refund_id=' . $refundId . '&refund_complete=1');
        // A refresh or canceled print revisits a GET, never another payout.
        header('Location: ' . $receiptUrl, true, 303);
        exit;
        }
    } catch (Throwable $e) {
        if (isset($items) && ($e instanceof \App\Store\StoreBusyException || $e instanceof \App\Store\StoreWritePausedException)) {
            $retry = $_POST;
        } elseif (isset($items) && !($e instanceof DomainException || $e instanceof InvalidArgumentException || $e instanceof FiscalPeriodPostingBlockedException)) {
            $unconfirmed = true;
            $canRefund = false;
        }
        // ADR-0002: the operator is told what to do, never a database error.
        $error = \App\Support\OperatorAlert::message(
            $e,
            'The refund could not be recorded. Check the details and try again. Tell your Administrator if this keeps happening.'
        );
    }
}

// Scoped to this Cashier, so a Cashier can only ever open a sale of their own.
try {
    $sale = $saleId > 0 ? $refundService->refundableSaleForCashier($actorId, $saleId, $exceptionToken ?: null) : null;
} catch (DomainException $e) {
    $sale = null;
    $error = \App\Support\OperatorAlert::message($e, 'Ask your Administrator to authorize this sale again.');
    $exceptionToken = '';
}
$refundHistory = (new \App\Services\CashierOperationalHistoryService($pdo))->resolve($actorId, [
    'type' => 'refunds', 'page' => $_GET['page'] ?? 1, 'length' => $_GET['length'] ?? 15,
]);
$refunds = $refundHistory['rows'];
['page' => $page, 'pageSize' => $pageSize, 'totalRows' => $totalRows,
    'totalPages' => $totalPages, 'hasNext' => $hasNext] = $refundHistory;
$paginationFilters = array_intersect_key($_GET, array_flip(['sale_id', 'refund_id']));
$paginationFilters = array_filter($paginationFilters, static fn($value): bool => is_scalar($value) && (int)$value > 0);
$url = static fn(array $params): string => app_url('components/cashier/refunds.php?' . http_build_query($params + $paginationFilters + ['length' => $pageSize])) . '#refund-history';
$receiptId = (int)($_GET['refund_id'] ?? 0);
$receipt = $receiptId > 0 ? (new \App\Receipts\ReceiptEngine($pdo))->fetchRefundForCashier($receiptId, $actorId, $storeId) : null;
$refundCompleted = $receipt !== null && ($_GET['refund_complete'] ?? '') === '1'
    && ($_SERVER['HTTP_X_RETAILMIND_BACKGROUND'] ?? '') !== '1'
    && isset($_SESSION['completed_refunds'][$receiptId]);
$autoPrintRefund = false;
if ($refundCompleted) {
    $autoPrintRefund = $_SESSION['completed_refunds'][$receiptId] && !is_remote_request();
    unset($_SESSION['completed_refunds'][$receiptId]);
}
$savedConditionRefund = null;
if (isset($_GET['condition_saved'], $_SESSION['condition_correction_refund'])) {
    $savedQuery = $pdo->prepare('SELECT * FROM cash_refunds WHERE refund_id=? AND cashier_id=?');
    $savedQuery->execute([(int)$_SESSION['condition_correction_refund'], $actorId]);
    $savedConditionRefund = $savedQuery->fetch(PDO::FETCH_ASSOC) ?: null;
    unset($_SESSION['condition_correction_refund']);
}
$paperWidthMm = (new \App\Receipts\ReceiptEngine($pdo))->resolvePaperWidth($actorId, $actorRole);
if ($receiptId > 0 && $receipt === null) {
    // Missing and unauthorized receipts share one response, without exposing ownership.
    http_response_code(404);
}
?>
<!DOCTYPE html>
<html lang="en">

<head><?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Refunds</title>
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/style.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/cashier-pages.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/cashier-pages.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/refunds.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/refunds.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(app_url('assets/css/sale-receipt.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/sale-receipt.css')) ?>">
    <script src="<?= htmlspecialchars(app_url('assets/js/sale-receipt.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/sale-receipt.js')) ?>" defer></script>
    <script src="<?= htmlspecialchars(app_url('assets/js/sale-receipt-dialog.js') . '?v=' . filemtime(__DIR__ . '/../../assets/js/sale-receipt-dialog.js')) ?>" defer></script>
</head>

<body class="cashier-refunds-page">
<?php if (isset($_GET['condition_saved'], $_SESSION['condition_correction_saved'])): ?><p role="status" class="alert alert-success"><?= htmlspecialchars($_SESSION['condition_correction_saved']) ?></p><?php unset($_SESSION['condition_correction_saved']); endif; ?>
    <a class="skip-link" href="#main-content">Skip to main content</a>
    <div class="app-shell"><?php include __DIR__ . '/../sidebar.php'; ?><main class="main-content" id="main-content">
            <div class="topbar refund-topbar">
                <div class="refund-topbar-title">
                    <div class="refund-title-row">
                        <h1>Refunds</h1>
                        <span class="refund-badge <?= $canRefund ? 'badge-active' : 'badge-inactive' ?>">
                            <i class="bi <?= $canRefund ? 'bi-check-circle-fill' : 'bi-lock-fill' ?>" aria-hidden="true"></i>
                            <?= $canRefund ? 'Register Ready' : ($registerLocked ? 'Register Locked' : 'No Open Shift') ?>
                        </span>
                    </div>
                </div>
                <div class="refund-topbar-actions">
                    <a class="btn btn-secondary" href="<?= htmlspecialchars(app_url('components/cashier/pos.php')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i>Return to POS</a>
                </div>
            </div>
            <?php if ($error && !$unconfirmed): ?><div class="message error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <div id="refund-unconfirmed" class="workflow-notice" role="alert" tabindex="-1" <?= $unconfirmed ? '' : 'hidden' ?>>
                <p>We could not confirm whether this refund was recorded. Do not pay again.</p>
                <a class="btn" href="<?= htmlspecialchars(app_url('components/cashier/refunds.php')) ?>" data-no-navigation>Check My refunds</a>
            </div>
            <?php if ($registerLocked): ?>
                <div class="workflow-notice" role="note" data-rm-alert-processed="1">
                    <div>
                        <h2>Register locked</h2>
                        <p><?= htmlspecialchars(CashierShiftService::LOCKED_MESSAGE) ?></p>
                    </div>
                    <a class="btn" href="<?= htmlspecialchars(app_url('components/cashier/pos.php')) ?>">Unlock at POS</a>
                </div>
            <?php endif; ?>

            <?php if ($receipt !== null): ?>
            <dialog id="receiptModal" class="sale-receipt-dialog" aria-labelledby="saleReceiptTitle"
                data-receipt-param="refund_id" data-initial-receipt="1"
                <?= $refundCompleted ? 'data-completion-title="Refund completed"' : '' ?>
                <?= $autoPrintRefund ? 'data-auto-print="1"' : '' ?>>
                <div class="sale-receipt-dialog-header">
                    <h2 id="saleReceiptTitle" tabindex="-1">Refund Receipt #<?= (int)$receipt['refund']['refund_id'] ?></h2>
                    <button type="button" class="btn btn-secondary" data-close-receipt aria-label="Close Refund Receipt">Close</button>
                </div>
                <div id="receiptContent">
                    <section class="receipt-container" aria-label="Completed Refund Receipt">
                        <div class="receipt-actions no-print">
                            <button class="btn btn-secondary" type="button" data-print-receipt><i class="bi bi-printer" aria-hidden="true"></i> Print Refund Receipt</button>
                        </div>
                        <?php \App\Receipts\ReceiptEngine::renderRefund($receipt, $paperWidthMm); ?>
                    </section>
                </div>
            </dialog>
            <?php elseif ($receiptId > 0): ?>
            <div class="message warning" role="status" aria-live="polite">Refund Receipt not found or unavailable for your account.</div>
            <?php endif; ?>

            <section class="dashboard-section refund-search">
                <div class="refund-section-header">
                    <div class="refund-section-icon">
                        <i class="bi bi-receipt" aria-hidden="true"></i>
                    </div>
                    <div>
                        <h2>Find a sale to refund</h2>
                    </div>
                </div>
                <form method="GET" class="refund-search-form">
                    <div class="refund-input-wrap">
                        <label for="sale_id">Receipt number</label>
                        <div class="refund-input-group">
                            <i class="bi bi-search refund-input-icon" aria-hidden="true"></i>
                            <input type="number" min="1" inputmode="numeric" autocomplete="off" name="sale_id" id="sale_id" value="<?= $saleId ?: '' ?>" placeholder="e.g. 1042…" required>
                        </div>
                    </div>
                    <button class="btn refund-submit-btn" type="submit"><i class="bi bi-arrow-right" aria-hidden="true"></i> Load sale</button>
                </form>
                <?php if (!$sale): ?>
                    <details class="refund-supervisor-details">
                        <summary><i class="bi bi-shield-lock" aria-hidden="true"></i> Refund another Cashier’s sale <span class="refund-override-pill">Supervisor override</span></summary>
                        <form method="POST" class="refund-form refund-supervisor-form" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                            <input type="hidden" name="action" value="exception_lookup">
                            <div class="refund-supervisor-grid">
                                <div>
                                    <label for="exception-sale">Receipt number</label>
                                    <input id="exception-sale" name="sale_id" type="number" min="1" inputmode="numeric" autocomplete="off" placeholder="e.g. 1042…" required>
                                </div>
                                <div>
                                    <label for="exception-reason">Override reason</label>
                                    <input id="exception-reason" name="exception_reason" maxlength="255" autocomplete="off" placeholder="e.g. Shift ended, absent…" required>
                                </div>
                                <div>
                                    <label for="lookup-approver">Administrator username or email</label>
                                    <input id="lookup-approver" name="approver_username" autocomplete="off" spellcheck="false" placeholder="e.g. admin@example.com…" required>
                                </div>
                                <div>
                                    <label for="lookup-password">Administrator password</label>
                                    <input id="lookup-password" name="approver_password" type="password" autocomplete="current-password" placeholder="Password…" required>
                                </div>
                            </div>
                            <button class="btn" type="submit" <?= $canRefund ? '' : 'disabled' ?>><i class="bi bi-unlock" aria-hidden="true"></i> Authorize and open sale</button>
                        </form>
                    </details>
                <?php endif; ?>
            </section>

            <?php if ($sale): ?>
                <section class="dashboard-section refund-sale">
                    <div class="refund-sale-heading">
                        <div>
                            <div class="refund-sale-title-row">
                                <h2>Refund sale #<?= (int)$sale['sale_id'] ?></h2>
                                <span class="refund-method-badge method-<?= strtolower((string)$sale['payment_method']) ?>"><?= htmlspecialchars(strtoupper((string)$sale['payment_method'])) ?></span>
                            </div>
                            <span class="refund-timestamp"><i class="bi bi-clock-history" aria-hidden="true"></i> <?= htmlspecialchars(format_display_datetime((string)$sale['sale_date'])) ?></span>
                        </div>
                    </div>
                    <dl class="refund-sale-details">
                        <div class="refund-stat-card"><dt><i class="bi bi-cart-check" aria-hidden="true"></i> Original total</dt><dd>&#8369;<?= number_format((float)$sale['total_amount'], 2) ?></dd></div>
                        <div class="refund-stat-card"><dt><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Refunded</dt><dd>&#8369;<?= number_format((float)$sale['refunded_amount'], 2) ?></dd></div>
                        <div class="refund-stat-card stat-refundable"><dt><i class="bi bi-wallet2" aria-hidden="true"></i> Available to refund</dt><dd>&#8369;<?= number_format((float)$sale['refundable_amount'], 2) ?></dd></div>
                    </dl>

                    <?php if (!array_filter($sale['items'], static fn(array $item): bool => $item['refundable_quantity'] > 0)): ?>
                        <div class="message warning" role="status">This sale has already been fully refunded.</div>
                    <?php elseif (!in_array((string)$sale['payment_method'], CashRefundService::SUPPORTED_PAYMENT_METHODS, true)): ?>
                        <div class="message warning" role="status">This payment method cannot be refunded here. Ask your Administrator for help.</div>
                    <?php else: ?>
                        <form method="POST" class="refund-form" id="record-refund-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generate_csrf_token()) ?>">
                            <input type="hidden" name="sale_id" value="<?= (int)$sale['sale_id'] ?>">
                            <?php if ($exceptionToken !== ''): ?>
                            <input type="hidden" name="exception_token" value="<?= htmlspecialchars($exceptionToken) ?>">
                            <?php endif; ?>
                            <h3 id="return-items-heading">Items to return</h3>
                            <div class="table-wrap" role="region" aria-labelledby="return-items-heading" tabindex="0">
                                <table class="refund-items-table" data-no-smart-table>
                                    <thead><tr>
                                        <th>Product</th>
                                        <th>Form</th>
                                        <th>Sold</th>
                                        <th>Still refundable</th>
                                        <th>Returning</th>
                                        <th>Condition</th>
                                    </tr></thead><tbody>
                                    <?php foreach ($sale['items'] as $line): ?>
                                        <?php
                                        $remaining = (int)$line['refundable_quantity'];
                                        $lineId = (int)$line['sale_item_id'];
                                        $isPack = ($line['selling_form'] ?? 'piece') === 'pack';
                                        $packSize = isset($line['pack_size']) ? (int)$line['pack_size'] : null;
                                        $formLabel = CashRefundService::formatSellingForm($isPack ? 'pack' : 'piece', $packSize);
                                        $unitLabel = $isPack ? 'per pack' : 'each';
                                        $qtyUnit = $isPack ? ($line['quantity'] === 1 ? 'pack' : 'packs') : ($line['quantity'] === 1 ? 'pc' : 'pcs');
                                        $remUnit = $isPack ? ($remaining === 1 ? 'pack' : 'packs') : ($remaining === 1 ? 'pc' : 'pcs');
                                        ?>
                                        <tr data-selling-form="<?= htmlspecialchars($isPack ? 'pack' : 'piece') ?>">
                                            <td>
                                                <strong><?= htmlspecialchars($line['product_name']) ?></strong><br>
                                                <small><?= htmlspecialchars($line['sku']) ?> &middot; &#8369;<?= number_format((float)$line['unit_price'], 2) ?> <?= htmlspecialchars($unitLabel) ?></small>
                                            </td>
                                            <td><?= htmlspecialchars($formLabel) ?></td>
                                            <td class="refund-qty-cell"><?= (int)$line['quantity'] ?>&nbsp;<?= htmlspecialchars($qtyUnit) ?></td>
                                            <td class="refund-qty-cell"><?= $remaining ?>&nbsp;<?= htmlspecialchars($remUnit) ?></td>
                                            <td>
                                                <label class="refund-sr-only" for="return-quantity-<?= (int)$line['sale_item_id'] ?>">Returning quantity for <?= htmlspecialchars($line['product_name']) ?> (<?= htmlspecialchars($formLabel) ?>)</label>
                                                <input id="return-quantity-<?= $lineId ?>" type="number" name="quantity[<?= $lineId ?>]" min="0" max="<?= $remaining ?>" step="1" value="<?= (int)($retry['quantity'][$lineId] ?? 0) ?>" inputmode="numeric" autocomplete="off" <?= $remaining <= 0 ? 'disabled' : '' ?>>
                                            </td>
                                            <td>
                                                <label class="refund-sr-only" for="return-condition-<?= (int)$line['sale_item_id'] ?>">Condition for <?= htmlspecialchars($line['product_name']) ?> (<?= htmlspecialchars($formLabel) ?>)</label>
                                                <select id="return-condition-<?= (int)$line['sale_item_id'] ?>" name="disposition[<?= (int)$line['sale_item_id'] ?>]" <?= $remaining <= 0 ? 'disabled' : '' ?>>
                                                    <option value="">Choose condition</option>
                                                    <?php foreach (CashRefundService::DISPOSITIONS as $value => $label): ?>
                                                        <?php $optionLabel = ($isPack && $value === CashRefundService::RESTOCKABLE) ? 'Restockable (whole, sealed, complete pack)' : $label; ?>
                                                        <option value="<?= htmlspecialchars($value) ?>" <?= ($retry['disposition'][$lineId] ?? '') === $value ? 'selected' : '' ?>><?= htmlspecialchars($optionLabel) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?></tbody>
                                </table>
                            </div>

                            <div class="form-row refund-reason-row">
                                <div>
                                    <label for="reason">Reason <span class="required">(required)</span></label>
                                    <select name="reason" id="reason" required>
                                        <option value="">-- Select a reason --</option>
                                        <?php foreach (CashRefundService::REFUND_REASONS as $value => $label): ?>
                                            <option value="<?= htmlspecialchars($value) ?>" <?= ($retry['reason'] ?? '') === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label for="note">Note (required for Other)</label>
                                    <input type="text" name="note" id="note" value="<?= htmlspecialchars((string)($retry['note'] ?? '')) ?>" maxlength="255" placeholder="e.g. Customer changed mind, incorrect item size…" autocomplete="off">
                                </div>
                            </div>

                            <?php if ($sale['payment_method'] !== 'cash'): ?>
                            <fieldset><legend>External refund settlement</legend>
                                <label for="refund-reference">Payment Reference</label><input id="refund-reference" name="payment_reference" value="<?= htmlspecialchars((string)($retry['payment_reference'] ?? '')) ?>" maxlength="100" autocomplete="off" spellcheck="false" placeholder="e.g. REF-2026-0891…" required>
                                <label><input type="checkbox" name="external_completed" value="1" <?= ($retry['external_completed'] ?? '') === '1' ? 'checked' : '' ?> required> I completed and verified this refund outside RetailMind.</label>
                            </fieldset>
                            <?php endif; ?>
                            <?php if ($exceptionToken !== ''): ?>
                            <fieldset><legend>Administrator refund approval</legend>
                                <label for="refund-approver">Administrator username or email</label><input id="refund-approver" name="approver_username" value="<?= htmlspecialchars((string)($retry['approver_username'] ?? '')) ?>" autocomplete="off" spellcheck="false" placeholder="e.g. admin@example.com…" required>
                                <label for="refund-password">Administrator password</label><input id="refund-password" name="approver_password" type="password" autocomplete="current-password" placeholder="Password…" required>
                            </fieldset>
                            <?php endif; ?>

                            <button class="btn btn-primary" type="submit" <?= $canRefund ? '' : 'disabled' ?>><i class="bi bi-check2-circle" aria-hidden="true"></i> Record refund</button>
                        </form>
                        <dialog class="rm-modal refund-confirm-modal" id="refund-confirm" aria-labelledby="refund-confirm-title" aria-describedby="refund-confirm-details">
                            <div class="rm-modal-header">
                                <h2 id="refund-confirm-title">Record refund</h2>
                                <button class="rm-close" type="button" data-refund-confirm-close aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                            </div>
                            <div class="rm-modal-body">
                                <p id="refund-confirm-details">Use the original payment method. Only Restockable items go back into stock.</p>
                                <?php if (!is_remote_request()): ?>
                                    <label class="refund-print-option">
                                        <input type="checkbox" name="auto_print_receipt" value="1" form="record-refund-form" autocomplete="off">
                                        Print receipt
                                    </label>
                                <?php endif; ?>
                            </div>
                            <div class="rm-modal-actions">
                                <button class="btn btn-quiet" type="button" data-refund-confirm-close>Cancel</button>
                                <button class="btn" type="submit" form="record-refund-form" <?= $canRefund ? '' : 'disabled' ?>>Record refund</button>
                            </div>
                        </dialog>
                    <?php endif; ?>
                </section>
            <?php elseif ($saleId > 0): ?>
                <section class="dashboard-section refund-not-found">
                    <div class="refund-not-found-inner">
                        <div class="refund-not-found-icon"><i class="bi bi-search" aria-hidden="true"></i></div>
                        <div>
                            <h3>Sale #<?= (int)$saleId ?> was not found</h3>
                            <p>Sale not found in your completed transactions. Use Supervisor Override if completed by another cashier.</p>
                            <a href="<?= htmlspecialchars(app_url('components/cashier/refunds.php')) ?>" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Clear search</a>
                        </div>
                    </div>
                </section>
            <?php endif; ?>

            <section class="dashboard-section refund-history" id="refund-history" <?= $sale ? 'hidden' : '' ?>>
                <div class="refund-history-heading">
                    <div>
                        <h2 id="refund-history-heading">My refunds</h2>
                    </div>
                    <?php if ($totalRows > 0): ?><span><?= $totalRows ?>&nbsp;refund<?= $totalRows === 1 ? '' : 's' ?></span><?php endif; ?>
                </div>
                <?php if (!$refunds): ?>
                    <div class="refund-empty">
                        <?php if ($totalRows === 0): ?>
                            <div class="refund-empty-receipt" aria-hidden="true"><i class="bi bi-receipt"></i></div>
                            <h3>No refunds yet</h3>
                            <p class="refund-empty-desc">No refunds recorded during this register session.</p>
                            <a href="#sale_id" class="refund-empty-btn"><i class="bi bi-search" aria-hidden="true"></i> Find a sale to refund</a>
                        <?php else: ?>
                            <div class="refund-empty-past-icon"><i class="bi bi-compass" aria-hidden="true"></i></div>
                            <h3>No refunds on this page</h3>
                            <p class="refund-empty-desc">You have browsed past the last available page of your refund history.</p>
                            <a href="<?= htmlspecialchars($url(['page' => 1])) ?>" class="btn btn-secondary refund-empty-btn"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> View first page</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="table-wrap" role="region" aria-labelledby="refund-history-heading" tabindex="0">
                        <table class="refund-history-table" data-no-smart-table>
                            <thead><tr>
                                <th>Refund</th>
                                <th>Sale</th>
                                <th>Shift</th>
                                <th>Time</th>
                                <th>Reason</th>
                                <th>Method</th>
                                <th>Amount</th>
                                <th>Receipt</th>
                            </tr></thead><tbody>
                            <?php foreach ($refunds as $refund): ?>
                                <tr>
                                    <td><span class="refund-id-tag">#<?= (int)$refund['refund_id'] ?></span></td>
                                    <td>#<?= (int)$refund['sale_id'] ?></td>
                                    <td>#<?= (int)$refund['shift_id'] ?></td>
                                    <td><?= htmlspecialchars(format_display_datetime((string)$refund['created_at'])) ?></td>
                                    <td>
                                        <?= htmlspecialchars(CashRefundService::REFUND_REASONS[(string)$refund['reason']] ?? (string)$refund['reason']) ?>
                                        <?php if (!empty($refund['note'])): ?><br><small><?= htmlspecialchars((string)$refund['note']) ?></small><?php endif; ?>
                                    </td>
                                    <td><span class="refund-method"><?= htmlspecialchars(strtoupper((string)$refund['payment_method'])) ?></span></td>
                                    <td class="refund-money">&#8369;<?= number_format((float)$refund['refund_amount'], 2) ?></td>
                                    <td>
                                        <div class="refund-actions-group">
                                            <a href="<?= htmlspecialchars(app_url('components/cashier/refunds.php?refund_id=' . (int)$refund['refund_id'])) ?>" class="btn btn-secondary btn-sm" aria-label="Preview Refund Receipt #<?= (int)$refund['refund_id'] ?>">Receipt</a>
                                            <button type="button" class="btn btn-secondary btn-sm refund-open-drawer" data-refund="<?= htmlspecialchars(json_encode($refund), ENT_QUOTES, 'UTF-8') ?>" aria-label="Details for refund #<?= (int)$refund['refund_id'] ?>">Details</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php
                            $targetRows = 6;
                            $ghostCount = max(0, $targetRows - count($refunds));
                            for ($i = 0; $i < $ghostCount; $i++):
                            ?>
                                <tr class="table-ghost-row" aria-hidden="true">
                                    <td>&nbsp;</td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                </tr>
                            <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php $rows = $refunds; require __DIR__ . '/../../../backend/app/Views/table_pagination.php'; ?>
                <dialog id="refund-details-drawer" class="refund-details-drawer" aria-labelledby="refund-drawer-title">
                    <div class="history-drawer-header">
                        <div class="history-drawer-header-left">
                            <button type="button" class="history-drawer-back-btn" id="refund-drawer-back-btn" aria-label="Back to details" hidden>
                                <i class="bi bi-arrow-left" aria-hidden="true"></i>
                            </button>
                            <div>
                                <span class="history-drawer-badge" id="refund-drawer-badge">Cash Refund</span>
                                <h2 id="refund-drawer-title">Refund Details</h2>
                            </div>
                        </div>
                        <button type="button" class="history-drawer-close" id="refund-drawer-close" aria-label="Close details">&times;</button>
                    </div>
                    <div class="drawer-view-stage" id="refund-drawer-stage">
                        <!-- View 1: Details -->
                        <div class="drawer-view drawer-view-details is-active" id="refund-drawer-view-details">
                            <div class="history-drawer-body">
                                <dl class="history-drawer-kv" id="refund-drawer-fields"></dl>
                                <div id="refund-drawer-conditions" aria-live="polite"></div>
                            </div>
                            <div class="history-drawer-footer">
                                <button type="button" class="btn btn-primary" id="refund-drawer-receipt-btn" hidden><i class="bi bi-receipt" aria-hidden="true"></i> View receipt</button>
                                <button type="button" class="btn btn-secondary" id="refund-drawer-dismiss">Close</button>
                            </div>
                        </div>
                        <!-- View 2: Receipt -->
                        <div class="drawer-view drawer-view-receipt" id="refund-drawer-view-receipt" hidden>
                            <div class="history-drawer-body history-drawer-receipt-body" id="refund-drawer-receipt-body">
                                <div class="history-drawer-receipt-loading" id="refund-drawer-receipt-loading" hidden>
                                    <div class="drawer-spinner" aria-hidden="true"></div>
                                    <span>Loading receipt…</span>
                                </div>
                                <div class="history-drawer-receipt-error" id="refund-drawer-receipt-error" role="alert" hidden>
                                    <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                                    <p id="refund-drawer-error-msg">The receipt could not be loaded.</p>
                                    <button type="button" class="btn btn-secondary btn-sm" id="refund-drawer-retry-btn">Retry</button>
                                </div>
                                <div class="history-drawer-receipt-content" id="refund-drawer-receipt-content"></div>
                            </div>
                            <div class="history-drawer-footer">
                                <button type="button" class="btn btn-secondary" id="refund-drawer-return-btn"><i class="bi bi-arrow-left" aria-hidden="true"></i> Back to details</button>
                                <button type="button" class="btn btn-secondary" id="refund-drawer-receipt-dismiss">Close</button>
                            </div>
                        </div>
                    </div>
                </dialog>
            </section>
        </main>
    </div>
    <script src="<?= htmlspecialchars(app_url('assets/js/refund-return-conditions.js')) ?>"></script>
    <script>
        const refundReason = document.getElementById('reason');
        const refundNote = document.getElementById('note');
        if (refundReason && refundNote) {
            const syncNoteRequirement = () => {
                refundNote.required = refundReason.value === 'other';
            };
            refundReason.addEventListener('change', syncNoteRequirement);
            syncNoteRequirement();
        }

        document.querySelectorAll('[data-print-receipt]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (typeof window.printReceiptSection === 'function') {
                    window.printReceiptSection(btn);
                }
            });
        });

        const refundForm = document.getElementById('record-refund-form');
        if (refundForm) {
            const confirmation = document.getElementById('refund-confirm');
            const autoPrint = confirmation.querySelector('input[name="auto_print_receipt"]');
            let isSubmitting = false;
            refundForm.addEventListener('retailmind:submiterror', event => {
                event.preventDefault();
                refundForm.querySelector('button[type="submit"]').disabled = true;
                const warning = document.getElementById('refund-unconfirmed');
                warning.hidden = false;
                warning.focus();
            });
            confirmation.addEventListener('click', (event) => {
                if (event.target === confirmation || event.target.closest('[data-refund-confirm-close]')) confirmation.close();
            });
            refundForm.addEventListener('submit', (event) => {
                if (isSubmitting) {
                    event.preventDefault();
                    return;
                }
                if (confirmation.open && confirmation.contains(event.submitter)) {
                    isSubmitting = true;
                    confirmation.close();
                    return;
                }
                event.preventDefault();
                if (autoPrint) autoPrint.checked = false;
                confirmation.showModal();
                RetailMindUI.syncScrollLock();
            });
            window.addEventListener('beforeunload', (e) => {
                if (isSubmitting) return;
                const qtyInputs = refundForm.querySelectorAll('input[name^="quantity["]');
                const hasDirty = Array.from(qtyInputs).some(input => parseInt(input.value || '0', 10) > 0);
                if (hasDirty) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });
        }

        (() => {
            const drawer = document.getElementById('refund-details-drawer');
            if (!drawer) return;
            const titleEl = document.getElementById('refund-drawer-title');
            const badgeEl = document.getElementById('refund-drawer-badge');
            const fieldsEl = document.getElementById('refund-drawer-fields');
            const closeBtn = document.getElementById('refund-drawer-close');
            const dismissBtn = document.getElementById('refund-drawer-dismiss');
            const receiptDismissBtn = document.getElementById('refund-drawer-receipt-dismiss');
            const receiptBtn = document.getElementById('refund-drawer-receipt-btn');
            const backBtn = document.getElementById('refund-drawer-back-btn');
            const returnBtn = document.getElementById('refund-drawer-return-btn');
            const retryBtn = document.getElementById('refund-drawer-retry-btn');
            const viewDetails = document.getElementById('refund-drawer-view-details');
            const viewReceipt = document.getElementById('refund-drawer-view-receipt');
            const receiptContent = document.getElementById('refund-drawer-receipt-content');
            const receiptLoading = document.getElementById('refund-drawer-receipt-loading');
            const receiptError = document.getElementById('refund-drawer-receipt-error');
            const receiptErrorMsg = document.getElementById('refund-drawer-error-msg');
            const receiptEndpoint = <?= json_encode(app_url('components/invoice/sales.php?action=view&ajax=1')) ?>;

            let currentRefund = null;
            let activeSaleId = null;
            let currentView = 'details';
            let isAnimating = false;
            let pendingFetch = null;

            const switchView = (targetView, animated = true) => {
                if (currentView === targetView) return;
                const outgoing = currentView === 'details' ? viewDetails : viewReceipt;
                const incoming = targetView === 'details' ? viewDetails : viewReceipt;
                const isForward = targetView === 'receipt';
                const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

                if (!animated || prefersReducedMotion) {
                    outgoing.classList.remove('is-active', 'anim-slide-out-left', 'anim-slide-out-right');
                    outgoing.hidden = true;
                    incoming.hidden = false;
                    incoming.classList.remove('anim-slide-in-left', 'anim-slide-in-right');
                    incoming.classList.add('is-active');
                    currentView = targetView;
                    return;
                }

                if (isAnimating) return;
                isAnimating = true;

                const outClass = isForward ? 'anim-slide-out-left' : 'anim-slide-out-right';
                const inClass = isForward ? 'anim-slide-in-right' : 'anim-slide-in-left';

                incoming.hidden = false;
                incoming.classList.add(inClass);
                outgoing.classList.add(outClass);

                setTimeout(() => {
                    outgoing.classList.remove('is-active', outClass);
                    outgoing.hidden = true;
                    incoming.classList.remove(inClass);
                    incoming.classList.add('is-active');
                    isAnimating = false;
                    currentView = targetView;
                }, 240);
            };

            const loadReceipt = async (saleId) => {
                if (pendingFetch) {
                    pendingFetch.abort();
                    pendingFetch = null;
                }
                const controller = new AbortController();
                pendingFetch = controller;

                receiptLoading.hidden = false;
                receiptError.hidden = true;
                receiptContent.replaceChildren();

                try {
                    const url = new URL(receiptEndpoint, window.location.href);
                    url.searchParams.set('sale_id', Number(saleId));
                    const res = await fetch(url.toString(), {
                        signal: controller.signal,
                        headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
                    });
                    if (!res.ok) throw new Error('Receipt unavailable: HTTP ' + res.status);
                    const html = await res.text();
                    if (pendingFetch !== controller) return;
                    receiptLoading.hidden = true;
                    receiptContent.innerHTML = html;
                } catch (err) {
                    if (err.name === 'AbortError') return;
                    receiptLoading.hidden = true;
                    receiptError.hidden = false;
                    if (receiptErrorMsg) receiptErrorMsg.textContent = 'Unable to load receipt for sale #' + saleId + '.';
                } finally {
                    if (pendingFetch === controller) pendingFetch = null;
                }
            };

            const openDrawer = async refund => {
                if (!refund) return;
                currentRefund = refund;
                switchView('details', false);
                if (backBtn) backBtn.hidden = true;
                if (badgeEl) badgeEl.textContent = 'Cash Refund';
                if (titleEl) titleEl.textContent = `Refund #${refund.refund_id ?? ''}`;
                if (fieldsEl) {
                    fieldsEl.replaceChildren();
                    const map = {
                        'Refund ID': '#' + (refund.refund_id ?? '—'),
                        'Sale ID': '#' + (refund.sale_id ?? '—'),
                        'Shift ID': '#' + (refund.shift_id ?? '—'),
                        'Recorded At': refund.created_at ?? '—',
                        'Payment Method': (refund.payment_method || '—').toUpperCase(),
                        'Refund Amount': '₱' + Number(refund.refund_amount || 0).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}),
                        'Reason': <?= json_encode(CashRefundService::REFUND_REASONS) ?>[refund.reason] || refund.reason || '—',
                        'Note': refund.note || 'None'
                    };
                    for (const [label, val] of Object.entries(map)) {
                        const dt = document.createElement('dt');
                        dt.textContent = label;
                        const dd = document.createElement('dd');
                        dd.textContent = val;
                        fieldsEl.append(dt, dd);
                    }
                }

                activeSaleId = refund.sale_id ? Number(refund.sale_id) : null;
                if (receiptBtn) {
                    if (activeSaleId) {
                        receiptBtn.hidden = false;
                        receiptBtn.onclick = () => {
                            if (badgeEl) badgeEl.textContent = 'Sale Receipt';
                            if (titleEl) titleEl.textContent = `Sale Receipt #${activeSaleId}`;
                            if (backBtn) backBtn.hidden = false;
                            switchView('receipt', true);
                            loadReceipt(activeSaleId);
                        };
                    } else {
                        receiptBtn.hidden = true;
                        receiptBtn.onclick = null;
                    }
                }
                drawer.showModal();
                const conditions = document.getElementById('refund-drawer-conditions');
                conditions.textContent = 'Loading returned items...';
                try {
                    const response = await fetch('?condition_details=' + encodeURIComponent(refund.refund_id));
                    const html = await response.text();
                    if (currentRefund !== refund) return;
                    if (!response.ok) throw new Error(html);
                    conditions.innerHTML = html;
                    window.initRefundConditions(conditions);
                } catch (error) { conditions.textContent = 'Returned items could not be loaded. Reopen the refund details.'; }
            };

            const savedConditionRefund = <?= json_encode($savedConditionRefund) ?>;
            if (savedConditionRefund) openDrawer(savedConditionRefund);

            const returnToDetails = () => {
                if (!currentRefund) { drawer.close(); return; }
                if (badgeEl) badgeEl.textContent = 'Cash Refund';
                if (titleEl) titleEl.textContent = `Refund #${currentRefund.refund_id ?? ''}`;
                if (backBtn) backBtn.hidden = true;
                switchView('details', true);
                receiptBtn?.focus();
            };

            backBtn?.addEventListener('click', returnToDetails);
            returnBtn?.addEventListener('click', returnToDetails);
            retryBtn?.addEventListener('click', () => {
                if (activeSaleId) loadReceipt(activeSaleId);
            });

            document.querySelectorAll('.refund-open-drawer').forEach(btn => {
                btn.addEventListener('click', () => {
                    const raw = btn.getAttribute('data-refund');
                    if (raw) {
                        try { openDrawer(JSON.parse(raw)); } catch (_) {}
                    }
                });
            });

            const closeDrawer = () => {
                if (pendingFetch) {
                    pendingFetch.abort();
                    pendingFetch = null;
                }
                drawer.close();
            };
            closeBtn?.addEventListener('click', closeDrawer);
            dismissBtn?.addEventListener('click', closeDrawer);
            receiptDismissBtn?.addEventListener('click', closeDrawer);
            drawer.addEventListener('click', e => {
                if (e.target === drawer) closeDrawer();
            });
        })();
    </script>
</body>

</html>
