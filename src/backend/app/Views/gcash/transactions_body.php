<tbody id="gcash-admin-history-body" data-fragment="transactions-body">
    <?php if ($activity === null): ?>
        <tr><td colspan="8" role="alert">Transaction history unavailable for this selection. Try again.</td></tr>
    <?php elseif (empty($activity['transactions'])): ?>
        <tr>
            <td colspan="8" class="gcash-empty-msg gcash-empty-cell">
                <div class="gcash-empty-state">
                    <i class="bi bi-receipt" aria-hidden="true"></i>
                    <h3>No transactions found</h3>
                    <p>Try a different date range, cashier, or search.</p>
                    <a class="btn btn-secondary" href="<?= gcash_admin_e(app_url('components/administrator/gcash_overview.php?tab=transactions')) ?>">Reset filters</a>
                </div>
            </td>
        </tr>
    <?php else: ?>
        <?php foreach ($activity['transactions'] as $tx): ?>
            <tr tabindex="0" data-transaction="<?= gcash_admin_e(json_encode($tx, JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                <td><?= gcash_admin_e($tx['time_formatted'] ?? $tx['created_at_formatted'] ?? $tx['created_at']) ?></td>
                <td><code><?= gcash_admin_e($tx['reference_number'] ?: '—') ?></code></td>
                <td>
                    <span class="gcash-type-badge gcash-type-<?= strtolower(str_replace('-', '', $tx['transaction_type'])) ?>">
                        <i class="bi <?= $tx['transaction_type'] === 'Cash-In' ? 'bi-arrow-down-left' : ($tx['transaction_type'] === 'Cash-Out' ? 'bi-arrow-up-right' : 'bi-arrow-left-right') ?>" aria-hidden="true"></i>
                        <?= gcash_admin_e($tx['transaction_type']) ?>
                    </span>
                </td>
                <td><strong><?= gcash_admin_money($tx['principal_amount']) ?></strong></td>
                <td><span class="gcash-fee-value"><?= $tx['is_legacy'] ? '—' : gcash_admin_money($tx['gross_fee']) ?></span></td>
                <td>
                    <?php
                    $stClass = match($tx['verification_status']) {
                        'Completed', 'Verified' => 'gcash-status-completed',
                        'Rejected' => 'gcash-status-rejected',
                        'Needs checking' => 'gcash-status-needs-checking',
                        default => ''
                    };
                    ?>
                    <span class="gcash-status <?= $stClass ?>"><?= gcash_admin_e($tx['verification_status']) ?></span>
                </td>
                <td><?= gcash_admin_e($tx['cashier_name'] ?: $tx['cashier_username']) ?></td>
                <td>
                    <button type="button" class="btn btn-secondary btn-sm gcash-tx-details">View details</button>
                    <?php if ($tx['has_receipt']): ?>
                        <button type="button" class="btn btn-secondary btn-sm gcash-receipt" data-transaction-id="<?= (int)$tx['transaction_id'] ?>">Receipt</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
</tbody>
