<section class="pos-panel gcash-overview-section" aria-labelledby="gcash-admin-diff-title" data-fragment="reconciliation">
    <div class="pos-panel-header">
        <div class="pos-panel-title">
            <i class="bi bi-journal-check gcash-panel-icon" aria-hidden="true"></i>
            <h2 id="gcash-admin-diff-title">Closing checks</h2>
        </div>
        <?php $diffCount = $report->pendingClosingDifferenceCount; ?>
        <?php if ($diffCount > 0): ?>
            <span class="gcash-badge gcash-badge-attention"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= $diffCount ?> pending</span>
        <?php endif; ?>
    </div>
    <div class="gcash-table-wrap" tabindex="0" role="region" aria-label="Reconciliation differences">
        <table class="table" id="gcash-admin-diff-table" data-no-ghost-rows data-no-smart-table>
            <thead>
                <tr>
                    <th scope="col">Session</th>
                    <th scope="col">Cashier</th>
                    <th scope="col">Closed</th>
                    <th scope="col">Service cash</th>
                    <th scope="col">GCash wallet</th>
                    <th scope="col">Details</th>
                    <th scope="col">Status</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody id="gcash-admin-diff-body">
                <?php if ($report->closingDifferences === null): ?>
                    <tr><td colspan="8" role="alert">Reconciliation history unavailable. Refresh to try again.</td></tr>
                <?php elseif (empty($report->closingDifferences)): ?>
                    <tr>
                        <td colspan="8" class="gcash-empty-msg gcash-empty-cell">
                            <div class="gcash-empty-state">
                                <i class="bi bi-journal-check" aria-hidden="true"></i>
                                <h3>No closing differences</h3>
                            </div>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($report->closingDifferences as $diff): ?>
                        <tr data-session-id="<?= gcash_admin_e($diff['session_id']) ?>">
                            <td><strong>#<?= gcash_admin_e($diff['session_id']) ?></strong><small class="gcash-cell-meta">Shift #<?= gcash_admin_e($diff['shift_id']) ?></small></td>
                            <td><?= gcash_admin_e($diff['cashier_name']) ?></td>
                            <td><?= gcash_admin_date($diff['closed_at_formatted'] ?: $diff['closed_at']) ?></td>
                            <td>
                                <dl class="gcash-balance-comparison">
                                    <dt>Expected</dt><dd><?= gcash_admin_money($diff['expected_service_cash']) ?></dd>
                                    <dt>Counted</dt><dd><?= gcash_admin_money($diff['closing_service_cash']) ?></dd>
                                    <dt>Difference</dt><dd class="<?= $diff['cash_variance'] < 0 ? 'gcash-variance-negative' : 'gcash-variance-zero' ?>"><?= ($diff['cash_variance'] > 0 ? '+' : '') . gcash_admin_money($diff['cash_variance']) ?></dd>
                                </dl>
                            </td>
                            <td>
                                <dl class="gcash-balance-comparison">
                                    <dt>Expected</dt><dd><?= gcash_admin_money($diff['expected_wallet_balance']) ?></dd>
                                    <dt>Counted</dt><dd><?= gcash_admin_money($diff['closing_wallet_balance']) ?></dd>
                                    <dt>Difference</dt><dd class="<?= $diff['wallet_variance'] < 0 ? 'gcash-variance-negative' : 'gcash-variance-zero' ?>"><?= ($diff['wallet_variance'] > 0 ? '+' : '') . gcash_admin_money($diff['wallet_variance']) ?></dd>
                                </dl>
                            </td>
                            <td>
                                <details class="gcash-row-details">
                                    <summary>Session details</summary>
                                    <dl>
                                        <dt>Closed by</dt><dd><?= gcash_admin_e($diff['closed_by_name'] ?? '—') ?></dd>
                                        <dt>Notes</dt><dd><?= gcash_admin_e($diff['closing_notes'] ?: '—') ?></dd>
                                    </dl>
                                </details>
                            </td>
                            <td>
                                <?php if ($diff['is_waived']): ?>
                                    <span class="gcash-status gcash-status-completed"><i class="bi bi-check2" aria-hidden="true"></i> Reviewed</span>
                                    <details class="gcash-row-details">
                                        <summary>Review details</summary>
                                        <dl>
                                            <dt>Reviewed by</dt><dd><?= gcash_admin_e($diff['waived_by_name'] ?? 'Admin') ?></dd>
                                            <dt>Reason</dt><dd><?= gcash_admin_e($diff['waiver_notes']) ?></dd>
                                        </dl>
                                    </details>
                                <?php else: ?>
                                    <span class="gcash-status gcash-status-needs-checking"><i class="bi bi-clock-history" aria-hidden="true"></i> Pending review</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$diff['is_waived']): ?>
                                    <?php if ($canMutate): ?><button type="button" class="btn btn-secondary btn-sm admin-btn-waive"
                                            data-session-id="<?= gcash_admin_e($diff['session_id']) ?>"
                                            data-cashier="<?= gcash_admin_e($diff['cashier_name']) ?>"
                                            data-cash-variance="<?= gcash_admin_e($diff['cash_variance']) ?>"
                                            data-wallet-variance="<?= gcash_admin_e($diff['wallet_variance']) ?>">
                                        <i class="bi bi-journal-check" aria-hidden="true"></i> Mark reviewed
                                    </button><?php else: ?><span class="text-muted gcash-muted-placeholder">—</span><?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted gcash-muted-placeholder">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
