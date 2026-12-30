<?php

namespace App\Services;

use App\Attention\AttentionCenter;
use App\Attention\Clock;
use App\Attention\SystemClock;
use DateTimeZone;
use NotificationService;
use PDO;
use SystemHealthService;

require_once __DIR__ . '/NotificationService.php';

final class ActionNeeded
{
    private const GROUP_ORDER = ['blocked' => 0, 'overdue' => 1, 'today' => 2, 'tomorrow' => 3, 'upcoming' => 4, 'review' => 5];
    private const PRIORITY = ['critical' => 0, 'warning' => 1];
    private const LIVE_PLATFORM_KEYS = ['platform.backup.scheduled-failure', 'platform.recovery.failures', 'platform.database.setup'];

    private Clock $clock;

    public function __construct(private PDO $pdo, ?Clock $clock = null)
    {
        $this->clock = $clock ?? new SystemClock();
    }

    public function current(int $userId, string $workspace): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('Asia/Manila'));
        $today = $now->format('Y-m-d');
        $tomorrow = $now->modify('+1 day')->format('Y-m-d');
        $result = ['day' => $today, 'count' => 0, 'groups' => [], 'reminders' => [], 'batches' => []];
        $notifications = new NotificationService($this->pdo, $this->clock);
        if (!$notifications->inWorkspace($userId, $workspace)) {
            return $result;
        }

        $work = (new FiscalPeriodClosingReminder($this->pdo, $this->clock))->refresh($userId, $workspace, $now);
        $required = $notifications->requiredWork($userId, $workspace);
        if ($workspace === 'super_admin') {
            $required = $this->resolveCompletedPlatformWork($userId, $required);
        }
        foreach ($required as $item) {
            $key = $item['attention_key'] ?? '';
            if (str_contains($key, '.fiscal-closing.') || str_starts_with($key, 'store.fiscal-period.')) {
                continue;
            }
            $stockIssue = $item['reference_type'] === 'stock_issue' && $item['reference_id'] !== null;
            $item['id'] = $stockIssue ? 'stock-issue:' . $item['reference_id'] . ':review' : $key;
            $item['action'] = $stockIssue ? 'Review Stock Issue' : self::reviewAction($key);
            $item['owner'] = $workspace;
            $item['severity'] = $item['attention_severity'] ?? '';
            $work[] = $item;
        }

        if ($workspace === 'inventory_manager') {
            $result['batches'] = $notifications->getBatchReminders($userId, $today);
            foreach ($result['batches'] as $batch) {
                if (!$batch['active']) {
                    continue;
                }
                $pullout = $batch['supplier_pullout_eligible'];
                $work[] = [
                    'id' => 'batch:' . $batch['batch_id'] . ($pullout ? ':pullout' : ':review'),
                    'title' => $batch['title'],
                    'message' => $batch['message'],
                    'destination' => $pullout
                        ? 'components/inventory_management/supplier_pullouts.php?' . http_build_query(['product_id' => $batch['product_id'], 'batch_id' => $batch['batch_id']])
                        : 'components/inventory_management/stock_issues.php',
                    'action' => $pullout ? 'Record Supplier Pullout' : 'Review Stock Issues',
                    'owner' => $workspace,
                    'product' => 'components/inventory_management/products.php?' . http_build_query(['q' => $batch['sku']]),
                    'due' => $batch['expiration_date'],
                    'severity' => 'warning',
                ];
            }
        }

        foreach ($work as &$item) {
            $due = $item['due'] ?? null;
            $item['group'] = match (true) {
                !empty($item['blocked']) => 'blocked',
                $due === null => 'review',
                $due < $today => 'overdue',
                $due === $today => 'today',
                $due === $tomorrow => 'tomorrow',
                default => 'upcoming',
            };
        }
        unset($item);
        usort($work, static fn(array $left, array $right): int =>
            self::GROUP_ORDER[$left['group']] <=> self::GROUP_ORDER[$right['group']]
            ?: strcmp($left['due'] ?? '', $right['due'] ?? '')
            ?: (self::PRIORITY[$left['severity']] ?? 2) <=> (self::PRIORITY[$right['severity']] ?? 2)
            ?: strcmp($left['id'], $right['id']));

        $seen = [];
        foreach ($work as $item) {
            if (isset($seen[$item['id']])) {
                continue;
            }
            $seen[$item['id']] = true;
            if (isset($item['reminder'], $item['popup']) && $item['owner'] === $workspace) {
                $popup = $item['reminder']->toArray() + $item['popup_details'];
                if ($item['popup'] === 'shift_cutoff') {
                    $popup['shift_cutoff'] = true;
                    $popup['title'] = 'Fiscal period ends within an hour';
                    $cutoff = "The cutoff is 12:00 AM Philippine time.\n";
                    $popup['explanation'] = $cutoff . $popup['explanation'];
                    $popup['instruction'] = $cutoff . $popup['instruction'];
                }
                $result['reminders'][] = $popup;
            }
            unset($item['reminder'], $item['popup'], $item['popup_details']);
            $result['groups'][$item['group']][] = $item;
        }
        $result['count'] = count($seen);
        return $result;
    }

    private function resolveCompletedPlatformWork(int $userId, array $required): array
    {
        $pending = array_intersect(self::LIVE_PLATFORM_KEYS, array_column($required, 'attention_key'));
        if (!$pending) {
            return $required;
        }
        $checks = [];
        if (in_array('platform.database.setup', $pending, true)) {
            require_once __DIR__ . '/SystemHealthService.php';
            $checks[] = (new SystemHealthService($this->pdo, dirname(__DIR__, 2)))->migrationCheck();
        }
        $attention = new AttentionCenter($this->pdo, $this->clock);
        $active = array_column($attention->getAttention($userId, 'super_admin', $checks), 'key');
        $resolved = array_diff($pending, $active);
        foreach ($resolved as $key) {
            // Resolve existing history without creating or escalating unrelated worker notices.
            $attention->synchronizeItems($userId, [], true, $key);
        }
        return $resolved
            ? array_values(array_filter($required, static fn(array $item): bool => !in_array($item['attention_key'], $resolved, true)))
            : $required;
    }

    private static function reviewAction(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'store.inventory.') => 'Review Stock Issue',
            str_starts_with($key, 'store.cash.') => 'Review reports',
            str_starts_with($key, 'platform.backup.'), $key === 'platform.recovery.failures' => 'Review backups',
            str_starts_with($key, 'platform.security.'), str_starts_with($key, 'platform.recovery-account.') => 'Review Protected Audit Records',
            str_starts_with($key, 'platform.access.') => 'Review accounts',
            str_starts_with($key, 'platform.service.'), str_starts_with($key, 'platform.database.'),
                str_starts_with($key, 'platform.forecasting.') => 'Review system health',
            str_starts_with($key, 'platform-training.'), $key === 'platform.ml.stale-model',
                in_array($key, ['store.forecasting.stalled', 'store.forecasting.legacy'], true) => 'Review model training',
            in_array($key, ['store.forecasting.candidate-review', 'store.forecasting.setup-due'], true) => 'Review forecast model',
            $key === 'store.forecasting.failure' => 'Review forecasts',
            default => 'Review details',
        };
    }
}
