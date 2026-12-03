<?php // Tab badges are returned as fragments so the rail never has to be re-rendered. ?>
<span class="gcash-badge" data-fragment="reconciliation-badge"><?= $report->pendingClosingDifferenceCount === null ? 'Unavailable' : $report->pendingClosingDifferenceCount . ' pending' ?></span>
