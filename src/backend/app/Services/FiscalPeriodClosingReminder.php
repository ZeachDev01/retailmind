<?php
namespace App\Services;

use App\Attention\AttentionItem;
use App\Attention\AttentionNotificationService;
use App\Attention\AttentionSettingsService;
use App\Attention\Clock;
use App\Attention\SystemClock;
use DateTimeZone;
use PDO;

require_once __DIR__ . '/NotificationService.php';

final class FiscalPeriodClosingReminder
{
    private Clock $clock;

    public function __construct(private PDO $pdo, ?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    /** @return AttentionItem[] Live work is independent of whether its notification was read. */
    public function synchronize(int $userId, string $workspace): array
    {
        return array_column($this->refresh($userId, $workspace), 'reminder');
    }

    public function refresh(int $userId, string $workspace, ?\DateTimeImmutable $now = null): array
    {
        if (!in_array($workspace, ['cashier', 'inventory_manager', 'admin'], true)
            || !(new \NotificationService($this->pdo))->inWorkspace($userId, $workspace)) {
            return [];
        }
        $now = ($now ?? $this->clock->now())->setTimezone(new DateTimeZone('Asia/Manila'));
        $prefix = match ($workspace) {
            'cashier' => 'cashier', 'inventory_manager' => 'inventory', default => 'oversight',
        };
        $scope = $prefix . '.fiscal-closing.';
        $today = $now->format('Y-m-d');
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');
        $daysAhead = $workspace === 'admin'
            ? max(1, (int)(new AttentionSettingsService($this->pdo, $this->clock))->storeSettings()['fiscal_period_days_to_close'])
            : 1;
        $query = $this->pdo->prepare("SELECT p.period_id, p.period_name, p.end_date, p.status, w.kind, w.record_id
            FROM fiscal_periods p LEFT JOIN (
                SELECT 'shift' AS kind, shift_id AS record_id, cashier_id AS owner_id, opened_at AS work_date
                FROM cashier_shifts WHERE status = 'open'
                UNION ALL
                SELECT 'gcash', session_id, cashier_id, opened_at FROM gcash_service_sessions WHERE status = 'open'
                UNION ALL
                SELECT 'count', count_id, NULL, counted_at FROM inventory_counts WHERE status = 'pending'
            ) w ON DATE(w.work_date) BETWEEN p.start_date AND p.end_date
                AND (? = 'admin' OR (? = 'inventory_manager' AND w.kind = 'count')
                    OR (? = 'cashier' AND w.kind IN ('shift', 'gcash') AND w.owner_id = ?))
            WHERE p.status IN ('open', 'closed', 'locked')
                AND ((w.kind IS NOT NULL AND p.end_date <= ?) OR (? = 'admin' AND p.status = 'open' AND p.end_date <= ?)
                    OR (? <> 'admin' AND p.period_id = (
                        SELECT latest.period_id FROM fiscal_periods latest
                        WHERE latest.status IN ('open', 'closed', 'locked') AND latest.end_date < ?
                        ORDER BY latest.end_date DESC, latest.period_id DESC LIMIT 1
                    ) AND NOT EXISTS (
                        SELECT 1 FROM fiscal_periods current_period WHERE current_period.status = 'open'
                        AND ? BETWEEN current_period.start_date AND current_period.end_date
                    )))
            ORDER BY p.end_date, p.period_id, w.kind, w.record_id");
        $query->execute([$workspace, $workspace, $workspace, $userId, $tomorrow,
            $workspace, $now->modify("+{$daysAhead} days")->format('Y-m-d'), $workspace, $today, $today]);
        $items = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $work) {
            $ended = $work['end_date'] < $today;
            $key = $scope . $work['period_id'] . ($workspace === 'admin' ? '' : '.' . ($work['kind'] ?? 'blocked')
                . ($work['record_id'] === null ? '' : '.' . $work['record_id']));
            $kind = $workspace === 'admin' ? 'period' : $work['kind'];
            [$label, $action, $destination] = match ($kind) {
                'shift' => ['Close Cashier Shift', 'Count your drawer and close your Cashier Shift.', 'components/cashier/shifts.php?tab=close'],
                'gcash' => ['Reconcile GCash', 'Reconcile and close your GCash session.', 'components/cashier/gcash.php'],
                'count' => ['Review Inventory Counts', 'Review the pending Inventory Count.', 'components/inventory_management/inventory_counts.php'],
                'period' => ['Review fiscal period', $work['kind'] === null
                    ? 'Review this fiscal period and confirm the next one is ready.'
                    : 'Review open Cashier Shifts, GCash sessions and pending Inventory Counts.', 'components/system_administrator/fiscal_periods.php'],
                default => ['Ask the Administrator', 'Ask the Administrator to open a Fiscal Period that covers today.', 'components/notification/notifications.php?category=fiscal_period'],
            };
            $transactionNote = $kind === null ? 'New transactions are blocked.' : 'New transactions need an open Fiscal Period.';
            $lastOpenShiftDay = $kind === 'shift' && $work['end_date'] === $today && $work['status'] === 'open';
            if ($lastOpenShiftDay) {
                $action = 'At the end of your shift, count your drawer and close your Cashier Shift.';
                $transactionNote = 'You can continue trading while this fiscal period is open.';
            }
            $period = '“' . $work['period_name'] . '” · ' . $work['end_date'];
            $message = ($kind === 'count' ? 'Review pending Inventory Count #' . $work['record_id'] . '.' : $action)
                . ' ' . $transactionNote;
            $reminder = new AttentionItem(
                $key, $ended ? 'critical' : 'warning', 'fiscal',
                match ($work['end_date']) {
                    $today => 'Fiscal period ends today',
                    $tomorrow => 'Fiscal period ends tomorrow',
                    default => $ended ? 'Fiscal period has ended' : 'Fiscal period ends soon',
                },
                $action . "\n" . $transactionNote . "\n\n" . $period,
                $now, $destination, null, true, 'fiscal_period', (int)$work['period_id'], 'fiscal_period', $work['end_date']
            );
            $items[$key] = [
                'id' => $kind === 'period' || $kind === null
                    ? 'fiscal-period:' . $work['period_id'] . ':' . ($kind ?? 'ask-admin')
                    : 'fiscal-' . $kind . ':' . $work['record_id'],
                'title' => $reminder->title . ' · ' . $period,
                'message' => $message,
                'destination' => match ($kind) {
                    null => null,
                    'period' => $destination . '#period-heading-' . $work['period_id'],
                    default => $destination,
                },
                'owner' => $kind === null ? 'admin' : $workspace,
                'action' => $label,
                'blocked' => $kind === null || ($kind === 'period' && $ended && $work['status'] === 'open'),
                'due' => $work['end_date'],
                'severity' => $reminder->severity,
                'reminder' => $reminder,
                'popup_details' => [
                    'period' => $work['period_name'] . ' · ' . (new \DateTimeImmutable($work['end_date']))->format('M j, Y'),
                    'instruction' => $action,
                    'note' => $transactionNote,
                ],
                'popup' => match (true) {
                    $lastOpenShiftDay && $now->format('H') === '23' => 'shift_cutoff',
                    $kind === 'shift' && !$ended => null,
                    default => 'daily',
                },
            ];
        }
        (new AttentionNotificationService($this->pdo, $this->clock))->synchronize($userId, array_column($items, 'reminder'), true, $scope, false);
        return array_values($items);
    }
}
