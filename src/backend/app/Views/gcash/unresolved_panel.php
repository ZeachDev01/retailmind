<section class="pos-panel gcash-overview-section" aria-labelledby="gcash-admin-nc-title" data-fragment="unresolved">
    <div class="pos-panel-header">
        <div class="pos-panel-title">
            <i class="bi bi-clock-history gcash-panel-icon" aria-hidden="true"></i>
            <h2 id="gcash-admin-nc-title">Unresolved exchanges</h2>
        </div>
        <div class="gcash-panel-meta">
            <span class="gcash-badge <?= !empty($report->unresolved) ? 'gcash-status-needs-checking' : '' ?>" id="admin-nc-count-badge">
                Pending <strong id="admin-nc-count"><?= $report->unresolved === null ? 'Unavailable' : count($report->unresolved) ?></strong>
            </span>
        </div>
    </div>
    <p class="gcash-review-scope">All cashiers, regardless of report filters.</p>
    <div class="gcash-table-wrap" tabindex="0" role="region" aria-label="Unresolved activity">
        <table class="table" id="gcash-admin-nc-table" data-no-ghost-rows data-no-smart-table>
            <thead>
                <tr>
                    <th scope="col">Date &amp; time</th>
                    <th scope="col">Cashier</th>
                    <th scope="col">Type</th>
                    <th scope="col">Principal</th>
                    <th scope="col">Fee</th>
                    <th scope="col">Balance changes</th>
                    <th scope="col">Reference</th>
                    <th scope="col">Notes</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody id="gcash-admin-nc-body">
                <?php if ($report->unresolved === null): ?>
                    <tr><td colspan="9" role="alert">Unresolved activity unavailable. Refresh to try again.</td></tr>
                <?php elseif (empty($report->unresolved)): ?>
                    <tr>
                        <td colspan="9" class="gcash-empty-msg gcash-empty-cell">
                            <div class="gcash-empty-state">
                                <i class="bi bi-check2-circle" aria-hidden="true"></i>
                                <h3>No unresolved exchanges</h3>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($report->unresolved as $nc): ?>
                        <tr>
                            <td><?= gcash_admin_date($nc['created_at_formatted'] ?: $nc['created_at']) ?><small class="gcash-cell-meta">Exchange #<?= gcash_admin_e($nc['transaction_id']) ?></small></td>
                            <td><?= gcash_admin_e($nc['cashier_name']) ?></td>
                            <td><?= gcash_admin_type($nc['transaction_type']) ?></td>
                            <td><strong><?= gcash_admin_money($nc['principal_amount']) ?></strong></td>
                            <td>
                                <?= $nc['is_legacy'] ? '—' : gcash_admin_money($nc['gross_fee']) ?>
                                <?php if (!empty($nc['fee_location'])): ?>
                                    <small class="gcash-cell-meta"><?= gcash_admin_e(ucfirst($nc['fee_location'])) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($nc['is_legacy']): ?>
                                <span class="gcash-badge gcash-badge-legacy">Legacy reference</span>
                                <?php else: ?>
                                <div class="gcash-movement-line"><span class="gcash-movement-label">Cash</span> <?= gcash_admin_delta($nc['service_cash_delta']) ?></div>
                                <div class="gcash-movement-line"><span class="gcash-movement-label">Wallet</span> <?= gcash_admin_delta($nc['wallet_delta']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><code><?= gcash_admin_e($nc['reference_number'] ?: '—') ?></code></td>
                            <td>
                                <?php if ($nc['notes'] ?: $nc['verification_note']): ?>
                                    <details class="gcash-row-details">
                                        <summary>Notes</summary>
                                        <p><?= gcash_admin_e($nc['notes'] ?: $nc['verification_note']) ?></p>
                                    </details>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$nc['is_legacy']): ?>
                                    <?php if ($canMutate): ?><button type="button" class="btn btn-primary gcash-verify" data-transaction-id="<?= (int)$nc['transaction_id'] ?>" data-reference="<?= gcash_admin_e($nc['reference_number'] ?? '') ?>" data-cashier-id="<?= (int)$nc['cashier_id'] ?>" data-confirmed-cash="<?= (int)$nc['confirmed_cash'] ?>" data-confirmed-wallet="<?= (int)$nc['confirmed_wallet'] ?>"><i class="bi bi-check2-circle" aria-hidden="true"></i> Verify &amp; Clear</button><?php else: ?><span class="text-muted gcash-muted-placeholder">—</span><?php endif; ?>
                                <?php else: ?>
                                    <span class="gcash-muted-placeholder">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
