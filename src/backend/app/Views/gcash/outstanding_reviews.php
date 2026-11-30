<section class="pos-panel gcash-overview-section" aria-labelledby="gcash-outstanding-title" id="gcash-outstanding-reviews" data-fragment="outstanding-reviews">
    <div class="pos-panel-header">
        <div class="pos-panel-title">
            <div>
                <h2 id="gcash-outstanding-title">Needs review</h2>
            </div>
        </div>
        <div class="gcash-review-header-actions">
        <span class="info-tooltip" id="gcash-review-help">
            <button type="button" class="info-tooltip-trigger" aria-label="About Needs review" aria-describedby="gcash-review-tooltip"><i class="bi bi-info-circle" aria-hidden="true"></i></button>
            <span class="tooltip-box" id="gcash-review-tooltip" role="tooltip">Unresolved exchanges and unreviewed closing cash/wallet differences.</span>
        </span>
        <?php
        $unresolvedCount = $report->unresolved === null ? null : count($report->unresolved);
        $diffCount = $report->pendingClosingDifferenceCount;
        $totalIssues = $unresolvedCount !== null && $diffCount !== null ? $unresolvedCount + $diffCount : null;
        ?>
        <?php if ($totalIssues > 0): ?>
            <span class="gcash-badge gcash-badge-attention">
                <i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i> <?= (int)$totalIssues ?> pending
            </span>
        <?php endif; ?>
        </div>
    </div>
    <?php if ($unresolvedCount === null): ?>
        <p role="alert">Unresolved exchanges unavailable. Refresh to try again.</p>
    <?php endif; ?>
    <?php if ($diffCount === null): ?>
        <p role="alert">Closing checks unavailable. Refresh to try again.</p>
    <?php endif; ?>
    <?php if ($totalIssues === 0): ?>
        <div class="gcash-empty-state">
            <i class="bi bi-check2-circle" aria-hidden="true"></i>
            <h3>Nothing needs review</h3>
        </div>
    <?php elseif ($unresolvedCount > 0 || $diffCount > 0): ?>
        <div class="gcash-actions gcash-review-action-list">
            <?php if ($unresolvedCount > 0): ?>
                <button type="button" class="btn btn-secondary gcash-review-card-btn gcash-review-unresolved" data-review-tab="unresolved">
                    <span class="gcash-review-card-left">
                        <span class="gcash-review-icon gcash-review-icon-unresolved"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                        <span class="gcash-review-card-text">
                            <strong>Unresolved exchanges &middot; <?= $unresolvedCount ?></strong>
                        </span>
                    </span>
                    <i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
            <?php if ($diffCount > 0): ?>
                <button type="button" class="btn btn-secondary gcash-review-card-btn gcash-review-diff" data-review-tab="reconciliation">
                    <span class="gcash-review-card-left">
                        <span class="gcash-review-icon gcash-review-icon-diff"><i class="bi bi-journal-check" aria-hidden="true"></i></span>
                        <span class="gcash-review-card-text">
                            <strong>Closing checks &middot; <?= $diffCount ?> pending</strong>
                        </span>
                    </span>
                    <i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                </button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
