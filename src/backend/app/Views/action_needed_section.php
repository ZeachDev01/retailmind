<?php
$work_groups = $actionNeeded['groups'] ?? [];
$work_labels = ['blocked' => 'Blocked', 'overdue' => 'Overdue', 'today' => 'Due today', 'tomorrow' => 'Due tomorrow', 'upcoming' => 'Upcoming deadlines', 'review' => 'Needs review'];
?>
<section class="notification-required-work" aria-labelledby="required-work-heading">
    <div class="notification-section-heading">
        <h2 id="required-work-heading" tabindex="-1">Action needed</h2>
        <?php if ($actionNeeded !== null): ?>
            <span class="notification-required-count"><?= $actionNeeded['count'] ?></span>
        <?php endif; ?>
    </div>
    <?php if ($actionNeeded === null): ?>
        <div class="notification-work-state">
            <h3>Action needed couldn’t load</h3>
            <p>Try again to see which issues still need attention.</p>
            <a class="mark-all-btn" href="?<?= htmlspecialchars($view_query) ?>#required-work-heading">Try again</a>
        </div>
    <?php elseif (!$actionNeeded['count']): ?>
        <div class="notification-work-state">
            <h3>No actions needed</h3>
            <p>You can review previous alerts in History.</p>
        </div>
    <?php else: ?>
        <?php if (count($work_groups) > 1): ?>
            <nav class="notification-work-jumps<?= $actionNeeded['count'] < 4 ? ' notification-work-jumps-short' : '' ?>" aria-label="Jump to urgency group">
                <?php foreach ($work_groups as $group => $items): ?>
                    <a href="#notification-work-<?= htmlspecialchars($group) ?>"><?= htmlspecialchars($work_labels[$group]) ?> <span><?= count($items) ?></span></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php foreach ($work_groups as $group => $items): ?>
            <section class="notification-work-group" data-work-group="<?= htmlspecialchars($group) ?>" aria-labelledby="notification-work-<?= htmlspecialchars($group) ?>">
                <h3 id="notification-work-<?= htmlspecialchars($group) ?>" tabindex="-1"><?= htmlspecialchars($work_labels[$group]) ?></h3>
                <?php foreach ($items as $work): ?>
                    <?php
                    $destination = $work['destination'];
                    $path = $destination === null ? '' : parse_url($destination, PHP_URL_PATH);
                    $available = is_string($path) && preg_match('#^components/[a-z0-9_/.-]+\.php$#iD', $path)
                        && !str_contains($path, '..') && is_file(dirname(__DIR__, 3) . '/frontend/' . $path);
                    ?>
                    <article class="notification-required-item" data-work-id="<?= htmlspecialchars($work['id']) ?>"<?= isset($work['product']) ? ' data-batch-reminder' : '' ?>>
                        <div>
                            <h4><?= htmlspecialchars($work['title']) ?></h4>
                            <p><?= htmlspecialchars($work['message'] ?? '') ?></p>
                        </div>
                        <?php if ($available): ?>
                            <div class="notification-work-actions">
                                <a class="notification-work-action" href="<?= htmlspecialchars(app_url($destination)) ?>"><?= htmlspecialchars($work['action']) ?></a>
                                <?php if (isset($work['product'])): ?>
                                    <a class="notification-history-link" href="<?= htmlspecialchars(app_url($work['product'])) ?>">View product</a>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($work['owner'] === $role): ?>
                            <div class="notification-work-state">
                                <p>Review couldn’t open. The issue is still pending.</p>
                                <a class="mark-all-btn" href="?<?= htmlspecialchars($view_query) ?>#notification-work-<?= htmlspecialchars($group) ?>">Try again</a>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
