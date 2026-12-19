<?php
$shiftEscape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
?>
<div class="section-header">
    <h2 id="open-shifts-heading"><i class="bi bi-people" aria-hidden="true"></i> Open cashier shifts</h2>
    <?php if ($openShifts !== null): ?><span class="tag"><?= count($openShifts) ?></span><?php endif; ?>
</div>
<?php if ($openShifts === null): ?>
    <p role="status">Open shifts unavailable. Retrying automatically.</p>
<?php elseif ($openShifts === []): ?>
    <p role="status"><i class="bi bi-clock-history" aria-hidden="true"></i> No open cashier shifts.</p>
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
                <?php if (empty($openShift['locked_at'])): ?>
                    <span class="tag tag-success">Open</span>
                <?php else: ?>
                    <span class="tag tag-warning"><i class="bi bi-lock" aria-hidden="true"></i> Locked</span>
                <?php endif; ?>
                <a href="<?= $shiftEscape(app_url('components/administrator/shift_report.php?shift_id=' . (int)$openShift['shift_id'])) ?>" aria-label="View shift report for <?= $shiftEscape($openShift['display_name']) ?>"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> Report</a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
