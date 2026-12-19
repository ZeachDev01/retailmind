<?php
// Run daily from Task Scheduler/cron to create and email operational alerts.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__) . '/bootstrap/app.php';
set_exception_handler(static function (Throwable $exception): void {
    error_log((string)$exception);
    fwrite(STDERR, 'Daily notification checks failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
});
$pdo = App\Core\Database::connection();
require_once dirname(__DIR__) . '/includes/functions.php';

$clock ??= new App\Attention\SystemClock();
$notificationBackendPath ??= dirname(__DIR__);
$notificationLogPath = $notificationBackendPath . '/storage/logs';
(new App\Authorization\DormancyRunner($pdo, $clock))->run();

// Automatic Fiscal Period rollover runs on the daily tick, and lazily on the
// Administrator landing pages, so trading keeps fiscal coverage.
require_once dirname(__DIR__) . '/app/Services/FiscalPeriodGuardService.php';
try {
    (new FiscalPeriodGuardService($pdo))->rolloverIfDue(null, null);
} catch (Throwable $rolloverError) {
    error_log('Fiscal period automatic rollover failed: ' . $rolloverError->getMessage());
}

require_once dirname(__DIR__) . '/app/Services/NotificationService.php';
$notifications = new NotificationService($pdo, $clock, $notificationLogPath);
$notifications->checkAndNotifyLowStock();
$notifications->checkAndNotifyExpiringStock();
$closingReminders = new App\Services\FiscalPeriodClosingReminder($pdo, $clock);
foreach (['admin', 'cashier', 'inventory_manager'] as $workspace) {
    foreach ($notifications->recipients($workspace) as $recipient) {
        $closingReminders->synchronize((int)$recipient['user_id'], $workspace);
    }
}

require_once dirname(__DIR__) . '/app/Services/SystemHealthService.php';
$healthChecks = (new SystemHealthService($pdo, $notificationBackendPath))->checks();
$attentionCenter = new App\Attention\AttentionCenter($pdo, $clock, null, $notificationLogPath);
foreach (['super_admin', 'admin'] as $role) {
    $external = $role === 'super_admin' ? $healthChecks : [];
    foreach ($notifications->recipients($role) as $recipient) {
        $attentionCenter->synchronize(
            (int)$recipient['user_id'],
            $role,
            $external,
            (bool)($recipient['notify_inapp'] ?? true)
        );
    }
}

$notifications->checkAndNotifyForecasts();

// Persisted events let transaction checks queue email for the daily run, including email-only accounts.
// Only a genuinely new or escalated condition is queued, so an unchanged rerun has nothing pending.
$emailDeliveryDisabled = strtolower((string)env('MAIL_MAILER', '')) === 'disabled';
$storeSettings = get_store_settings($pdo);
$storeEmailEnabled = !empty($storeSettings['store_email_alerts_enabled']);
$storeEmailTypes = ['low_stock', 'expiring_stock', 'expired_stock'];

// Remote-access URL notice is separate from stock alerts. This daily catch-up
// covers admins created after the tunnel started and retries failed sends.
if (!$emailDeliveryDisabled) {
    require_once dirname(__DIR__) . '/app/Services/CloudflareTunnelService.php';
    try {
        $tunnelService = new \App\Services\CloudflareTunnelService();
        if (tunnel_supports_url_notices($tunnelService->getActiveMode())) {
            notify_tunnel_url_change($pdo, $tunnelService->getStatus());
        }
    } catch (Throwable $tunnelError) {
        error_log('Remote access URL notice failed: ' . $tunnelError->getMessage());
    }
}

// Individual per-product stock emails are replaced by the consolidated Daily Stock Brief.
$pdo->exec("UPDATE notifications SET email_pending = 0 WHERE email_pending = 1 AND type IN ('low_stock', 'expiring_stock', 'expired_stock')");

if ($storeEmailEnabled && !$emailDeliveryDisabled) {
    require_once dirname(__DIR__) . '/app/Services/StockBriefService.php';
    try {
        (new App\Services\StockBriefService($pdo))->dispatch();
    } catch (Throwable $briefError) {
        error_log('Daily Stock Brief dispatch failed: ' . $briefError->getMessage());
    }

    foreach (['super_admin', 'admin', 'inventory_manager', 'cashier'] as $role) {
        foreach ($notifications->recipients($role) as $recipient) {
            $pdo->beginTransaction();
            try {
                $pending = $pdo->prepare('SELECT n.notification_id, n.type, n.title, n.message
                    FROM notifications n
                    LEFT JOIN attention_states s ON s.user_id = n.user_id AND s.attention_key = n.attention_key
                    WHERE n.user_id = ? AND n.workspace = ? AND n.email_pending = 1
                      AND (n.attention_key IS NULL OR COALESCE(s.is_active, 1) = 1)
                    ORDER BY n.notification_id FOR UPDATE');
                $pending->execute([(int)$recipient['user_id'], $role]);
                $clear = $pdo->prepare('UPDATE notifications SET email_pending = 0 WHERE notification_id = ?');
                foreach ($pending->fetchAll(PDO::FETCH_ASSOC) as $event) {
                    if (in_array($event['type'], $storeEmailTypes, true)) {
                        $clear->execute([(int)$event['notification_id']]);
                        continue;
                    }
                    $address = trim((string)($recipient['email'] ?? ''));
                    $optedIn = !empty($recipient['notify_email']);
                    if ($role !== 'super_admin' && $event['type'] === 'adjustment') {
                        $optedIn = $optedIn && App\Services\OperationalNotificationPolicy::enabled($pdo, 'notify_adjustment');
                    }
                    if (!$optedIn || $address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                        // Nothing deliverable: stop retrying, but a failed attempt below stays queued.
                        $clear->execute([(int)$event['notification_id']]);
                        continue;
                    }
                    if (send_email_notification($address, $event['title'], $event['message'])) {
                        $clear->execute([(int)$event['notification_id']]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
        }
    }
} elseif ($emailDeliveryDisabled) {
    $pdo->exec('UPDATE notifications SET email_pending = 0 WHERE email_pending = 1');
}

echo "Notification checks completed.\n";
