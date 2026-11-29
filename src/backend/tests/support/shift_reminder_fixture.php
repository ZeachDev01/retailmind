<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../../bootstrap/app.php';
$database = $argv[2] ?? '';
if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Disposable database required.');
$config = require __DIR__ . '/../../config/database.php';
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $database),
    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET time_zone = '+08:00'");
switch ($argv[1]) {
    case 'email-setup':
        require_once __DIR__ . '/../../includes/functions.php';
        $migration = require __DIR__ . '/../../database/migrations/202611300001_shift_email_deliveries.php';
        $migration['up']($pdo);
        $pdo->exec('DELETE FROM shift_email_deliveries');
        $pdo->exec("UPDATE users SET email=CONCAT('account',user_id,'@example.test'),status='active'");
        $pdo->exec("UPDATE cashier_shifts SET status='open',closed_at=NULL,opened_at='2026-11-30 08:00:00',locked_at=NULL WHERE shift_id=1");
        save_key_value_settings($pdo, 'store_settings', ['shift_reminder_enabled'=>'1','shift_reminder_time'=>'20:00',
            'shift_reminder_email_enabled'=>'1','notify_email'=>'1','store_email_alerts_enabled'=>'1',
            'brevo_api_key'=>encrypt_store_email_secret('fake-only'), 'brevo_sender_email'=>'sender@example.test', 'store_name'=>'Fixture Store'], 1);
        break;
    case 'email-mutate':
        // Test-owned SQL is only accepted after the disposable database guard above.
        $pdo->exec(file_get_contents($argv[3]));
        break;
    case 'opening':
        $opened = new DateTimeImmutable($argv[3], new DateTimeZone('Asia/Manila'));
        $pdo->prepare('UPDATE cashier_shifts SET opened_at = ?, locked_at = NULL WHERE shift_id = 1')->execute([$opened->format('Y-m-d H:i:s')]);
        break;
    case 'overdue':
        $pdo->exec("UPDATE cashier_shifts SET opened_at = DATE_SUB(NOW(), INTERVAL 2 DAY), locked_at = NULL WHERE shift_id = 1");
        break;
    case 'lock':
        $pdo->exec('UPDATE cashier_shifts SET locked_at = NOW() WHERE shift_id = 1');
        break;
    case 'unlock':
        $pdo->exec('UPDATE cashier_shifts SET locked_at = NULL WHERE shift_id = 1');
        break;
    case 'close':
        $pdo->exec("UPDATE cashier_shifts SET status = 'closed', closed_at = NOW(), closed_by = 4 WHERE shift_id = 1");
        break;
    default: throw new RuntimeException('Unknown fixture action.');
}
