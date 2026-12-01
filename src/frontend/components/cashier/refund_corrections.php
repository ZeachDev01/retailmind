<?php
require_once __DIR__ . '/../../../backend/includes/auth.php';
require_once __DIR__ . '/../../../backend/includes/functions.php';

use App\Services\RefundCorrectionReviewService;

require_role(['admin', 'cashier', 'inventory_manager']);
$role = (string)current_role();
$actorId = (int)$_SESSION['user_id'];
if ($role === 'cashier' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: ' . app_url('components/cashier/shifts.php?tab=close'));
    exit;
}

$service = new RefundCorrectionReviewService($pdo);
$error = '';
$remote = is_remote_request();
$refundId = filter_var($_GET['refund_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$path = 'components/cashier/refund_corrections.php';
$filters = $refundId === null ? [] : ['refund_id' => $refundId];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token($_POST['csrf_token'] ?? '');
    try {
        if ($role !== 'inventory_manager' || ($_POST['action'] ?? '') !== 'stock') {
            throw new DomainException('Only earlier stock tasks can be completed here. Use Closing notes in Cashier Shift to explain a cash difference.');
        }
        if ($remote) throw new DomainException('Stock corrections are unavailable during remote monitoring.');
        $id = (int)($_POST['review_id'] ?? 0);
        $review = $service->getReview($id);
        if (!$review || ($refundId !== null && (int)$review['refund_id'] !== $refundId)) {
            throw new DomainException('Stock correction not found.');
        }
        $proposal = json_decode((string)$review['proposed_correction'], true) ?: [];
        if (!isset($proposal['product_id'], $proposal['quantity'])) {
            throw new DomainException('This review needs a complete approved stock correction before execution.');
        }
        $service->executeStockCorrection($id, $actorId, $role, (int)$proposal['product_id'], (int)$proposal['quantity'], (string)($_POST['note'] ?? ''));
        $_SESSION['_flash_success'] = 'Stock correction recorded.';
        header('Location: ' . app_url($path . ($filters ? '?' . http_build_query($filters) : '')));
        exit;
    } catch (DomainException | InvalidArgumentException $e) {
        http_response_code(422);
        $error = $e->getMessage();
    } catch (Throwable $e) {
        http_response_code(500);
        $error = \App\Support\OperatorAlert::message($e, 'The correction could not be saved. Refresh the review before trying again.');
    }
}

$reviews = match ($role) {
    'admin' => $service->listReviews($refundId),
    'inventory_manager' => $refundId === null
        ? $service->getPendingReviewsForInventoryManager($actorId)
        : $service->listReviews($refundId, $actorId),
    'cashier' => [],
};
$totalRows = count($reviews);
$pageSize = filter_var($_GET['length'] ?? 15, FILTER_VALIDATE_INT);
$pageSize = in_array($pageSize, [10, 15, 25, 50, 100], true) ? $pageSize : 15;
$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = is_int($page) ? min(max(1, $page), $totalPages) : 1;
$hasNext = $page < $totalPages;
$reviews = array_slice($reviews, ($page - 1) * $pageSize, $pageSize);
$paginationFilters = $filters;
$url = static fn(array $params): string => app_url($path . '?' . http_build_query($params + $filters + ['length' => $pageSize]));

$products = [];
try {
    $products = $pdo->query('SELECT product_id, product_name FROM products ORDER BY product_name')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable) {
    $products = [];
}

$productMap = [];
foreach ($products as $p) {
    $productMap[(int)$p['product_id']] = (string)$p['product_name'];
}

$userMap = [];
try {
    $uRows = $pdo->query('SELECT user_id, display_name FROM users')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($uRows as $u) {
        $userMap[(int)$u['user_id']] = (string)$u['display_name'];
    }
} catch (Throwable) {}

function correction_e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php retailmind_theme_head(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Refund corrections</title>
    <link rel="stylesheet" href="<?= correction_e(theme_url('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= correction_e(theme_url('assets/css/cashier.css')) ?>">
    <link rel="stylesheet" href="<?= correction_e(theme_url('assets/css/refund-corrections.css') . '?v=' . filemtime(__DIR__ . '/../../assets/css/refund-corrections.css')) ?>">
</head>
<body class="cashier-page refund-corrections-page">
<a class="skip-link" href="#refund-corrections-main">Skip to main content</a>
<div class="app-shell">
<?php include __DIR__ . '/../sidebar.php'; ?>
<main class="main-content" id="refund-corrections-main">
    <header class="correction-header">
        <div class="correction-title-row">
            <h1 class="correction-title">Earlier refund corrections<?= $refundId === null ? '' : ' · Refund #' . $refundId ?></h1>
            <div class="correction-badges">
                <span class="role-pill role-<?= correction_e($role) ?>">
                    <span class="role-dot"></span>
                    <?= match($role) {
                        'admin' => 'Administrator',
                        'cashier' => 'Cashier',
                        'inventory_manager' => 'Inventory Manager',
                        default => correction_e(ucwords(str_replace('_', ' ', $role)))
                    } ?>
                </span>
                <?php if ($remote): ?>
                    <span class="status-chip chip-warning">Remote</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="correction-header-stats">
            <div class="stat-card">
                <span class="stat-label"><?= $refundId === null && $role === 'inventory_manager' ? 'Pending' : 'Total' ?></span>
                <span class="stat-value"><?= $totalRows ?></span>
            </div>
        </div>
    </header>

    <?php if ($error !== ''): ?>
        <div class="correction-alert correction-alert-danger" role="alert">
            <svg class="alert-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.28 7.22a.75.75 0 00-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 101.06 1.06L10 11.06l1.72 1.72a.75.75 0 101.06-1.06L11.06 10l1.72-1.72a.75.75 0 00-1.06-1.06L10 8.94 8.28 7.22z" clip-rule="evenodd" />
            </svg>
            <div><?= correction_e($error) ?></div>
        </div>
    <?php endif; ?>

    <section class="pos-panel correction-panel" aria-labelledby="correction-tasks-title">
        <div class="panel-header-block">
            <h2 id="correction-tasks-title"><?= $refundId === null && $role === 'inventory_manager' ? 'Pending stock corrections' : 'Correction history' ?></h2>
            <span class="stat-card" style="padding: 0.35rem 0.75rem;">
                <span class="stat-label">Records</span>
                <span class="stat-value" style="font-size: 1.15rem;"><?= $totalRows ?></span>
            </span>
        </div>

        <?php if (!$reviews): ?>
            <!-- THE DISTILLED EMPTY STATE -->
            <div class="correction-empty-state" id="correction-empty-state">
                <div class="empty-graphic-wrap">
                    <svg class="empty-illustration" viewBox="0 0 160 140" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                        <ellipse cx="80" cy="118" rx="54" ry="12" class="empty-shadow" />
                        <circle cx="80" cy="65" r="50" class="empty-ring" stroke-dasharray="4 4" />
                        <circle cx="80" cy="65" r="40" class="empty-ring-inner" />
                        
                        <path d="M28 38 L32 42 L28 46 L24 42 Z" class="empty-sparkle" />
                        <path d="M132 34 L135 37 L132 40 L129 37 Z" class="empty-sparkle" />
                        <circle cx="26" cy="85" r="3" class="empty-dot" />
                        <circle cx="136" cy="75" r="2.5" class="empty-dot" />
                        
                        <g class="empty-card-group">
                            <rect x="48" y="24" width="64" height="82" rx="8" class="empty-sheet" />
                            <rect x="56" y="36" width="34" height="5" rx="2.5" class="empty-line-strong" />
                            <rect x="56" y="47" width="48" height="3" rx="1.5" class="empty-line-light" />
                            <rect x="56" y="55" width="40" height="3" rx="1.5" class="empty-line-light" />
                            <rect x="56" y="63" width="48" height="3" rx="1.5" class="empty-line-light" />
                            <line x1="56" y1="73" x2="104" y2="73" class="empty-divider" stroke-dasharray="3 2" />
                            <rect x="56" y="80" width="22" height="4" rx="2" class="empty-line-strong" />
                            <rect x="88" y="80" width="16" height="4" rx="2" class="empty-line-currency" />
                        </g>
                        
                        <g class="empty-shield-group">
                            <circle cx="106" cy="94" r="17" class="empty-shield-bg" />
                            <circle cx="106" cy="94" r="14" class="empty-shield-ring" />
                            <path d="M100 94.5 L104 98.5 L113 89.5" class="empty-check" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.6" />
                        </g>
                    </svg>
                </div>
                <div class="empty-content">
                    <h3 class="empty-title">
                        <?= match($role) {
                            'cashier' => 'Cash differences go in Closing notes',
                            'inventory_manager' => 'No pending stock corrections',
                            default => 'No corrections recorded'
                        } ?>
                    </h3>
                    <p class="empty-text">
                        <?= match($role) {
                            'cashier' => 'Open Cashier Shift to record your closing count.',
                            'inventory_manager' => 'All physical inventory tasks are complete.',
                            default => 'No post-refund corrections have been recorded.'
                        } ?>
                    </p>
                </div>
            </div>
        <?php else: ?>
            <div class="correction-table-wrap">
                <table class="correction-table">
                    <thead>
                        <tr>
                            <th>Review</th>
                            <th>Refund</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Tasks</th>
                            <th>Reviewed By</th>
                            <th>Reviewed At</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reviews as $review): 
                            $proposal = json_decode((string)$review['proposed_correction'], true) ?: [];
                            $isOutstanding = ($review['status'] === RefundCorrectionReviewService::STATUS_REVIEWED_OUTSTANDING);
                            $isCorrected = ($review['status'] === RefundCorrectionReviewService::STATUS_CORRECTED);
                            $badgeClass = $isCorrected ? 'badge-completed' : ($isOutstanding ? 'badge-outstanding' : 'badge-other');
                            $typeLabel = match($review['correction_type']) {
                                'cash_drawer' => 'Cash drawer',
                                'stock_only' => 'Stock only',
                                'combined' => 'Combined',
                                default => ucfirst(str_replace('_', ' ', $review['correction_type']))
                            };
                            $reviewerName = $userMap[(int)$review['reviewed_by']] ?? ('User #' . (int)$review['reviewed_by']);
                        ?>
                            <tr>
                                <td><span class="table-id-tag">#<?= (int)$review['review_id'] ?></span></td>
                                <td>#<?= (int)$review['refund_id'] ?></td>
                                <td><span class="type-pill"><?= correction_e($typeLabel) ?></span></td>
                                <td>
                                    <span class="status-badge-modern <?= $badgeClass ?>">
                                        <span class="badge-dot"></span>
                                        <?= correction_e($review['cash_status'] === 'pending' && $review['stock_status'] !== 'pending' ? 'Cash task retired' : $review['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="task-summary-cell">
                                        <?php if ($review['cash_status'] !== 'not_required'): ?>
                                            <span class="task-mini-item">
                                                <span class="task-dot dot-<?= correction_e($review['cash_status']) ?>"></span>
                                                Cash: <strong><?= (float)($proposal['cash_amount'] ?? 0) >= 0 ? '+₱' : '-₱' ?><?= number_format(abs((float)($proposal['cash_amount'] ?? 0)), 2) ?></strong>
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($review['stock_status'] !== 'not_required'): ?>
                                            <span class="task-mini-item">
                                                <span class="task-dot dot-<?= correction_e($review['stock_status']) ?>"></span>
                                                Stock: <strong><?= (int)($proposal['quantity'] ?? 0) >= 0 ? '+' : '' ?><?= (int)($proposal['quantity'] ?? 0) ?></strong>
                                                <?= correction_e($productMap[(int)($proposal['product_id'] ?? 0)] ?? ('Product #' . (int)($proposal['product_id'] ?? 0))) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><?= correction_e($reviewerName) ?></td>
                                <td><span class="table-time"><?= correction_e($review['reviewed_at']) ?></span></td>
                                <td style="text-align: right;">
                                    <button type="button" class="btn-table-action correction-open-drawer" data-review='<?= htmlspecialchars(json_encode($review), ENT_QUOTES, 'UTF-8') ?>'>
                                        <?= (!$remote && $role === 'inventory_manager') ? 'Review' : 'Details' ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php $rows = $reviews; require __DIR__ . '/../../../backend/app/Views/table_pagination.php'; ?>

        <dialog id="correction-details-drawer" class="correction-details-drawer" aria-labelledby="correction-drawer-title">
            <div class="drawer-header">
                <h2 id="correction-drawer-title">Review Details</h2>
                <button type="button" class="drawer-close" id="correction-drawer-close" aria-label="Close">&times;</button>
            </div>
            
            <div class="drawer-body">
                <div class="drawer-overview-card" id="drawer-overview">
                    <div class="drawer-meta-item">
                        <span class="meta-kicker">Status</span>
                        <span class="meta-val" id="drawer-status-val">—</span>
                    </div>
                    <div class="drawer-meta-item">
                        <span class="meta-kicker">Approved by</span>
                        <span class="meta-val" id="drawer-reviewer-val">—</span>
                    </div>
                </div>

                <div class="drawer-quote-card">
                    <h4>Explanation</h4>
                    <p id="correction-drawer-explanation">—</p>
                </div>

                <!-- Cash Task Card -->
                <div class="drawer-task-card" id="drawer-cash-card">
                    <div class="drawer-task-card-header">
                        <span>Cash drawer</span>
                        <span id="drawer-cash-status-badge" class="status-badge-modern">—</span>
                    </div>
                    <div class="drawer-task-card-body">
                        <div class="task-prop-row">
                            <dt>Cashier</dt>
                            <dd id="drawer-cashier-val">—</dd>
                        </div>
                        <div class="task-prop-row">
                            <dt>Amount</dt>
                            <dd id="drawer-cash-amount-val">—</dd>
                        </div>
                    </div>
                </div>

                <!-- Stock Task Card -->
                <div class="drawer-task-card" id="drawer-stock-card">
                    <div class="drawer-task-card-header">
                        <span>Stock</span>
                        <span id="drawer-stock-status-badge" class="status-badge-modern">—</span>
                    </div>
                    <div class="drawer-task-card-body">
                        <div class="task-prop-row">
                            <dt>Inventory Manager</dt>
                            <dd id="drawer-inv-val">—</dd>
                        </div>
                        <div class="task-prop-row">
                            <dt>Product</dt>
                            <dd id="drawer-product-val">—</dd>
                        </div>
                        <div class="task-prop-row">
                            <dt>Stock change</dt>
                            <dd id="drawer-quantity-val">—</dd>
                        </div>
                    </div>
                </div>

                <?php if (!$remote && $role === 'inventory_manager'): ?>
                <div class="drawer-action-card" id="drawer-action-section">
                    <h3>Execute task</h3>
                    <form method="post" class="correction-form" id="correction-drawer-form">
                        <input type="hidden" name="csrf_token" value="<?= correction_e(generate_csrf_token()) ?>">
                        <input type="hidden" name="review_id" id="correction-drawer-review-id" value="">
                        <input type="hidden" name="action" value="stock">
                        
                        <div class="form-group">
                            <label for="drawer-task-note">Evidence and reason</label>
                            <textarea id="drawer-task-note" class="pos-input" name="note" required minlength="8" maxlength="255" rows="2"></textarea>
                        </div>

                        <label class="correction-confirm-box" for="record-task-check">
                            <input id="record-task-check" type="checkbox" required>
                            <span class="confirmation-label">I confirm the exact approved stock change was physically checked.</span>
                        </label>

                        <button class="btn-primary-action" type="submit" style="width: 100%;">
                            Record stock correction
                        </button>
                    </form>
                </div>
                <?php endif; ?>
            </div>

            <div class="drawer-footer">
                <button type="button" class="btn btn-secondary" id="correction-drawer-dismiss">Close</button>
            </div>
        </dialog>
    </section>
</main>
</div>

<script>
window.refundContext = {
    users: <?= json_encode($userMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    products: <?= json_encode($productMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    currentRole: <?= json_encode($role) ?>
};

(() => {
    // Drawer Modal Controller
    const drawer = document.getElementById('correction-details-drawer');
    if (!drawer) return;

    const titleEl = document.getElementById('correction-drawer-title');
    const statusValEl = document.getElementById('drawer-status-val');
    const reviewerValEl = document.getElementById('drawer-reviewer-val');
    const expEl = document.getElementById('correction-drawer-explanation');
    const reviewIdInput = document.getElementById('correction-drawer-review-id');
    const actionSection = document.getElementById('drawer-action-section');

    const cashCard = document.getElementById('drawer-cash-card');
    const cashStatusBadge = document.getElementById('drawer-cash-status-badge');
    const cashierValEl = document.getElementById('drawer-cashier-val');
    const cashAmountValEl = document.getElementById('drawer-cash-amount-val');

    const stockCard = document.getElementById('drawer-stock-card');
    const stockStatusBadge = document.getElementById('drawer-stock-status-badge');
    const invValEl = document.getElementById('drawer-inv-val');
    const productValEl = document.getElementById('drawer-product-val');
    const quantityValEl = document.getElementById('drawer-quantity-val');

    const closeBtn = document.getElementById('correction-drawer-close');
    const dismissBtn = document.getElementById('correction-drawer-dismiss');

    const formatCurrency = amount => {
        const num = parseFloat(amount) || 0;
        const sign = num >= 0 ? '+' : '−';
        const formatted = Math.abs(num).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        return { text: `${sign}₱${formatted}`, isPositive: num >= 0 };
    };

    const openDrawer = review => {
        if (!review) return;
        const users = window.refundContext?.users || {};
        const products = window.refundContext?.products || {};

        if (titleEl) titleEl.textContent = `Review #${review.review_id} · Refund #${review.refund_id}`;
        if (reviewIdInput) reviewIdInput.value = review.review_id;
        if (expEl) expEl.textContent = review.explanation || '';

        if (statusValEl) statusValEl.textContent = review.cash_status === 'pending' && review.stock_status !== 'pending'
            ? 'Cash task retired' : (review.status || 'Unknown');
        if (reviewerValEl) {
            const reviewerName = users[review.reviewed_by] || `User #${review.reviewed_by}`;
            reviewerValEl.textContent = `${reviewerName} · ${review.reviewed_at || ''}`;
        }

        const proposal = (typeof review.proposed_correction === 'string'
            ? JSON.parse(review.proposed_correction || '{}')
            : review.proposed_correction) || {};

        if (cashCard) {
            if (review.cash_status === 'not_required') {
                cashCard.style.display = 'none';
            } else {
                cashCard.style.display = '';
                if (cashStatusBadge) {
                    cashStatusBadge.textContent = review.cash_status === 'pending' ? 'Use Shift Closing notes' : (review.cash_status || '');
                    cashStatusBadge.className = `status-badge-modern ${review.cash_status === 'completed' ? 'badge-completed' : 'badge-outstanding'}`;
                }
                if (cashierValEl) {
                    cashierValEl.textContent = users[review.responsible_cashier_id] || `Cashier #${review.responsible_cashier_id}`;
                }
                if (cashAmountValEl) {
                    const curr = formatCurrency(proposal.cash_amount);
                    cashAmountValEl.textContent = curr.text;
                    cashAmountValEl.className = curr.isPositive ? 'amount-positive' : 'amount-negative';
                }
            }
        }

        if (stockCard) {
            if (review.stock_status === 'not_required') {
                stockCard.style.display = 'none';
            } else {
                stockCard.style.display = '';
                if (stockStatusBadge) {
                    stockStatusBadge.textContent = review.stock_status || '';
                    stockStatusBadge.className = `status-badge-modern ${review.stock_status === 'completed' ? 'badge-completed' : 'badge-outstanding'}`;
                }
                if (invValEl) {
                    invValEl.textContent = users[review.responsible_inventory_manager_id] || `Manager #${review.responsible_inventory_manager_id}`;
                }
                if (productValEl) {
                    const pName = products[proposal.product_id] || `Product #${proposal.product_id}`;
                    productValEl.textContent = `${pName} (#${proposal.product_id})`;
                }
                if (quantityValEl) {
                    const q = parseInt(proposal.quantity, 10) || 0;
                    quantityValEl.textContent = `${q >= 0 ? 'Add' : 'Remove'} ${Math.abs(q)} base unit${Math.abs(q) === 1 ? '' : 's'} ${q >= 0 ? 'to' : 'from'} available stock`;
                    quantityValEl.className = q >= 0 ? 'amount-positive' : 'amount-negative';
                }
            }
        }

        if (actionSection) {
            const role = window.refundContext?.currentRole;
            const needsAction = role === 'inventory_manager' && review.stock_status === 'pending';
            actionSection.style.display = needsAction ? '' : 'none';
        }

        drawer.showModal();
    };

    document.querySelectorAll('.correction-open-drawer').forEach(btn => {
        btn.addEventListener('click', () => {
            const raw = btn.getAttribute('data-review');
            if (raw) {
                try { openDrawer(JSON.parse(raw)); } catch (_) {}
            }
        });
    });

    const closeDrawer = () => drawer.close();
    closeBtn?.addEventListener('click', closeDrawer);
    dismissBtn?.addEventListener('click', closeDrawer);
    drawer.addEventListener('click', e => {
        if (e.target === drawer) closeDrawer();
    });
})();
</script>
</body>
</html>
