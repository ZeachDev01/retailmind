<?php // Tab badges are returned as fragments so the rail never has to be re-rendered. ?>
<span class="gcash-badge" data-fragment="transactions-badge"><?= $activity === null ? 'Unavailable' : (int)$activity['matching_record_count'] ?></span>
<span class="gcash-badge" data-fragment="reconciliation-badge"><?= $live === null ? 'Unavailable' : (int)$live['differences_count'] . ' pending' ?></span>
<span class="gcash-badge <?= !empty($live['unresolved_count']) ? 'gcash-status-needs-checking' : '' ?>" data-fragment="unresolved-badge"><?= $live === null ? 'Unavailable' : (int)$live['unresolved_count'] ?></span>
