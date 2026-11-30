<?php
namespace App\Services {
    function send_email_notification(string $email, string $subject, string $message, ?string $html = null): bool {
        return \CentralNotificationFixture\send_email_notification($email, $subject, $message, $html);
    }
}
namespace CentralNotificationFixture {
    use \NotificationService;
    use \FiscalPeriodGuardService;
    use \SystemHealthService;
    use \Throwable;
    use \App;
    if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
    $database = $argv[1] ?? '';
    if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/D', $database)) throw new \RuntimeException('Disposable database required.');
    require_once __DIR__ . '/../../bootstrap/app.php';
    $config = require __DIR__ . '/../../config/database.php';
    $config['database'] = $database;
    $pdo = \App\Core\Database::connection($config);
    $_ENV['MAIL_MAILER'] = 'disabled'; // Global mail calls can never reach a provider.
    function env(string $key, $default = null) {
        if ($key === 'MAIL_MAILER') return ($GLOBALS['fixtureMailDisabled'] ?? false) ? 'disabled' : 'fake';
        return \env($key, $default);
    }
    $GLOBALS['capturedMail'] = [];
    function send_email_notification(string $email, string $subject, string $message, ?string $html = null): bool {
        $GLOBALS['capturedMail'][] = compact('email','subject','message');
        return true;
    }
    if (($argv[2] ?? '') === 'setup') {
        $pdo->exec("UPDATE users SET email=CONCAT(username,'@example.test'), created_at=NOW(), last_login_at=NOW()");
        $pdo->exec("INSERT INTO notification_preferences (user_id,notify_low_stock,notify_adjustment,notify_inapp,notify_email) VALUES (1,0,0,0,0),(3,0,0,0,0),(4,0,0,0,1)");
        $pdo->exec("UPDATE inventory SET quantity_on_hand=0 WHERE product_id=1");
        $pdo->exec("INSERT INTO store_settings (setting_key,setting_value) VALUES ('store_email_alerts_enabled','1'),('store_email','store@example.test'),('tunnel_url_notify_enabled','0') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        $pdo->exec("INSERT INTO notifications (user_id,type,title,message,workspace,inapp_enabled,email_pending) VALUES (1,'system','Queued operational event','Fixture event','admin',1,1),(4,'adjustment','Queued adjustment','Fixture adjustment','cashier',1,1)");
        exit;
    }
    if (($argv[2] ?? '') === 'queue') {
        $pdo->exec("INSERT INTO notifications (user_id,type,title,message,workspace,inapp_enabled,email_pending) VALUES (1,'system','Fresh operational event','Current policy check','admin',1,1),(4,'adjustment','Fresh adjustment','Current policy check','cashier',1,1)");
        exit;
    }
    if (($argv[2] ?? '') === 'deliver-disabled') $GLOBALS['fixtureMailDisabled'] = true;
    // The real daily entrypoint must never inspect developer logs or model files.
    $notificationBackendPath = sys_get_temp_dir() . '/rm-central-notifications-' . bin2hex(random_bytes(6));
    $storageDirectories = ['sessions', 'logs', 'backups', 'imports', 'exports', 'receipts', 'profile-images'];
    foreach ($storageDirectories as $directory) mkdir($notificationBackendPath . '/storage/' . $directory, 0700, true);
    register_shutdown_function(static function () use ($notificationBackendPath, $storageDirectories): void {
        foreach ($storageDirectories as $directory) rmdir($notificationBackendPath . '/storage/' . $directory);
        rmdir($notificationBackendPath . '/storage');
        rmdir($notificationBackendPath);
    });
    $file = __DIR__ . '/../../scripts/run_notifications.php';
    $source = str_replace(['__DIR__', "if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }"], [var_export(dirname($file),true), ''], file_get_contents($file));
    ob_start();
    eval('namespace CentralNotificationFixture; use \\NotificationService; use \\FiscalPeriodGuardService; use \\SystemHealthService; use \\Throwable; use \\App; use \\PDO; ?>' . $source);
    $log = ob_get_clean();
    if (!str_contains($log,'Notification checks completed.')) throw new \RuntimeException($log);
    echo json_encode($GLOBALS['capturedMail']);
}
