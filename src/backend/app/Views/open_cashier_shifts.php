<?php
$shiftEscape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<div class="section-header">
    <h2 id="open-shifts-heading">Open cashier shifts <span class="tag"><?= $openShifts === null ? 'Unavailable' : count($openShifts) ?></span></h2>
</div>
<?php if ($openShifts === null): ?>
    <p role="status">Open shifts unavailable. Retrying automatically.</p>
<?php elseif ($openShifts === []): ?>
    <p role="status">No open cashier shifts.</p>
<?php else: ?>
    <ul class="shift-list">
        <?php foreach ($openShifts as $openShift):
            $opened = new DateTimeImmutable($openShift['opened_at'], new DateTimeZone('Asia/Manila'));
        ?>
            <li>
                <div class="shift-cashier">
                    <strong><?= $shiftEscape($openShift['display_name']) ?></strong>
                    <span><i class="bi bi-display" aria-hidden="true"></i> <?= $shiftEscape($openShift['register_name'] ?? 'Unassigned counter') ?></span>
                </div>
                <div class="shift-opened">
                    <span>Opened <span class="visually-hidden">(Philippine time)</span></span>
                    <time datetime="<?= $shiftEscape($opened->format(DATE_ATOM)) ?>"><?= $shiftEscape($opened->format('M j, Y g:i A')) ?></time>
                </div>
                <span class="tag <?= empty($openShift['locked_at']) ? 'tag-success' : 'tag-warning' ?>"><?= empty($openShift['locked_at']) ? 'Open' : 'Locked' ?></span>
                <a href="<?= $shiftEscape(app_url('components/administrator/shift_report.php?shift_id=' . (int)$openShift['shift_id'])) ?>" aria-label="View shift report for <?= $shiftEscape($openShift['display_name']) ?>">View report <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
