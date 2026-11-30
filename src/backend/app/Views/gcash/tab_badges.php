<?php // Tab badges are returned as fragments so the rail never has to be re-rendered. ?>
<span class="gcash-badge" data-fragment="transactions-badge"><?= $activity === null ? 'Unavailable' : (int)$activity['matching_record_count'] ?></span>
<span class="gcash-badge" data-fragment="reconciliation-badge"><?= $report->pendingClosingDifferenceCount === null ? 'Unavailable' : $report->pendingClosingDifferenceCount . ' pending' ?></span>
<span class="gcash-badge <?= !empty($report->unresolved) ? 'gcash-status-needs-checking' : '' ?>" data-fragment="unresolved-badge"><?= $report->unresolved === null ? 'Unavailable' : count($report->unresolved) ?></span>
