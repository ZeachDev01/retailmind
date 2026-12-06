<?php
if (str_starts_with($argv[1] ?? '', 'forecasting_')) {
    require_once __DIR__ . '/../../bootstrap/app.php';
    require_once __DIR__ . '/../../app/Services/NotificationService.php';
    require_once __DIR__ . '/../../app/Attention/Clock.php';
    require_once __DIR__ . '/../../app/Attention/SystemClock.php';
    set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, (string)$error); exit(1); });
    $database = $argv[2] ?? '';
    if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Disposable database required.');
    $config = require __DIR__ . '/../../config/database.php';
    $pdo = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4", $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+08:00'");
    $clock = new \App\Attention\SystemClock();
    $notifications = new \NotificationService($pdo, $clock);
    require_once __DIR__ . '/../../app/Dashboard/StoreOperationsDashboardWorkspace.php';
    \App\Dashboard\StoreOperationsDashboardWorkspace::invalidateCache();

    if ($argv[1] === 'forecasting_seed_failure') {
        $pdo->exec("INSERT INTO ml_jobs (trigger_type, status, queued_at, completed_at, attempts, operator_message, diagnostic_reference) VALUES
            ('forecast_generation', 'failed', NOW(), NOW(), 3, 'Demand forecast generation failed due to insufficient sales data.', 'Stack: raw internal trace line 99')");
        $notifications->checkAndNotifyForecasts();
    } elseif ($argv[1] === 'forecasting_seed_candidate') {
        $pdo->exec("INSERT INTO platform_settings (setting_key, setting_value) VALUES
            ('ml_max_wape_7d', '35.0'), ('ml_max_wape_14d', '40.0'), ('ml_max_wape_28d', '45.0'), ('ml_approved_model_version', 'rf_prod_v1')
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $pdo->exec("INSERT INTO model_training_runs (model_version, status, started_at, completed_at) VALUES
            ('rf_candidate_v9', 'completed', NOW(), NOW())");
        $pdo->exec("INSERT INTO ml_model_evaluations (model_version, horizon_days, wape, candidate_gate_outcome) VALUES
            ('rf_candidate_v9', 7, 20.0, 'passed'),
            ('rf_candidate_v9', 14, 25.0, 'passed'),
            ('rf_candidate_v9', 28, 30.0, 'passed')");
        $notifications->checkAndNotifyForecasts();
    } elseif ($argv[1] === 'forecasting_seed_success') {
        $pdo->exec("INSERT INTO ml_jobs (trigger_type, status, queued_at, completed_at, attempts) VALUES
            ('forecast_generation', 'succeeded', NOW(), NOW(), 1)");
        $notifications->checkAndNotifyForecasts();
    } elseif ($argv[1] === 'forecasting_complete_onboarding') {
        $pdo->exec("INSERT INTO workspace_guidance (user_id, workspace, status) VALUES (2, 'admin', 'completed')
            ON DUPLICATE KEY UPDATE status = 'completed'");
    } elseif ($argv[1] === 'forecasting_check') {
        $notifications->checkAndNotifyForecasts();
    }
    exit;
}

if (str_starts_with($argv[1] ?? '', 'bread_') || str_starts_with($argv[1] ?? '', 'workspace_') || str_starts_with($argv[1] ?? '', 'platform_')) {
    require_once __DIR__ . '/../../bootstrap/app.php';
    require_once __DIR__ . '/../../app/Services/NotificationService.php';
    require_once __DIR__ . '/../../app/Services/SupplierPulloutService.php';
    set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, (string)$error); exit(1); });
    $database = $argv[2] ?? '';
    if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Disposable database required.');
    $config = require __DIR__ . '/../../config/database.php';
    $pdo = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4", $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET time_zone = '+08:00'");
    if (str_starts_with($argv[1], 'platform_')) {
        $files = glob(__DIR__ . '/../../database/migrations/*.php');
        $migration = require end($files);
        if ($argv[1] === 'platform_report_failures') {
            $pdo->prepare('DELETE FROM schema_migrations WHERE migration_key = ?')->execute([$migration['key']]);
            $pdo->exec("INSERT INTO backup_history (filename, backup_type, status, created_at) VALUES
                ('scheduled-test.rmpkg','scheduled','failed',NOW() - INTERVAL 2 MINUTE),
                ('restore-test.rmpkg','restore','failed',NOW() - INTERVAL 2 MINUTE)");
            require_once __DIR__ . '/../../app/Services/SystemHealthService.php';
            $checks = [(new SystemHealthService($pdo, dirname(__DIR__, 2)))->migrationCheck()];
            $center = new \App\Attention\AttentionCenter($pdo);
            $keys = ['platform.backup.scheduled-failure', 'platform.recovery.failures', 'platform.database.setup'];
            $items = array_filter($center->getAttention(2, 'super_admin', $checks), static fn($item) => in_array($item->key, $keys, true));
            $center->synchronizeItems(2, $items, true, 'platform.');
        } elseif ($argv[1] === 'platform_complete_work') {
            $pdo->prepare('INSERT INTO schema_migrations (migration_key, description) VALUES (?, ?)')->execute([$migration['key'], $migration['description']]);
            $pdo->exec("INSERT INTO backup_history (filename, backup_type, status)
                VALUES ('scheduled-test.rmpkg','scheduled','completed');
                INSERT INTO activity_log (user_id, category, action, module)
                VALUES (2,'security','Recovery store reopened','Database Restore')");
        }
    } elseif ($argv[1] === 'bread_create') {
        $pdo->exec("INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price,supplier_pullout_eligible,warning_lead_time_days) VALUES (901,'REMINDER-BREAD','REMINDER-BREAD','Reminder Bread',25,3,1,2)");
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (901,10)');
        $pdo->exec("INSERT INTO product_batches (batch_id,product_id,batch_number,quantity,remaining_quantity,expiration_date) VALUES (901,901,'COLLECT-10',10,10,'2000-10-25')");
        $clock = new class implements \App\Attention\Clock {
            public function now(): DateTimeImmutable { return new DateTimeImmutable('now'); }
        };
        (new NotificationService($pdo, $clock))->checkAndNotifyExpiringStock(30);
    } elseif ($argv[1] === 'bread_ineligible') {
        $pdo->exec("INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (902,'ORDINARY-BREAD','ORDINARY-BREAD','Ordinary Bread',25,3)");
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (902,5)');
        $pdo->exec("INSERT INTO product_batches (batch_id,product_id,batch_number,quantity,remaining_quantity,expiration_date) VALUES (902,902,'ORDINARY-5',5,5,'2000-10-25')");
        (new NotificationService($pdo))->checkAndNotifyExpiringStock();
    } elseif (str_starts_with($argv[1], 'workspace_')) {
        // Store Workspace coverage uses an Administrator with two assigned Store roles.
        if ($argv[1] === 'workspace_check_stock') {
            (new NotificationService($pdo))->checkAndNotifyLowStock();
        } elseif ($argv[1] === 'workspace_admin_review') {
            (new \App\Attention\AttentionCenter($pdo))->synchronizeItems(1, [new \App\Attention\AttentionItem(
                'store.cash.review', 'warning', 'cash', 'Cash variance review', 'Review this cash variance.',
                new DateTimeImmutable('now'), 'components/administrator/cashier_shifts.php', null, true
            )], true, 'store.cash.');
        } elseif ($argv[1] === 'workspace_receive_stock') {
            require_once __DIR__ . '/../../app/Services/ReceivingService.php';
            (new ReceivingService($pdo))->receiveStock([
                'product_id' => 1, 'quantity_mode' => 'units', 'received_qty' => 100,
                'damaged_qty' => 0, 'cost_price' => '10.00', 'supplier' => 'Recovery Supplier',
                'invoice_number' => 'RECOVERY-420', 'batch_number' => 'RECOVERY-420',
                'expiration_date' => '2027-12-31',
            ], 3);
        } elseif ($argv[1] === 'workspace_seed') {
            $pdo->exec("INSERT IGNORE INTO user_roles (user_id, role_id, is_primary) VALUES (1, 3, 0), (1, 4, 0)");
            $pdo->exec('DELETE FROM notifications WHERE user_id = 1');
            $insert = $pdo->prepare("INSERT INTO notifications (notification_id,user_id,type,title,message,workspace,is_read,created_at) VALUES (?,1,?,?,'Disposable Workspace fixture.',?,?,?)");
            foreach ([
                [9310, 'adjustment', 'Admin adjustment notice', 'admin', 0, '2026-09-02 09:00:00'],
                [9311, 'system', 'Admin system notice', 'admin', 1, '2026-09-03 09:00:00'],
                [9320, 'system', 'Inventory notice one', 'inventory_manager', 0, '2026-09-04 09:00:00'],
                [9321, 'system', 'Inventory notice two', 'inventory_manager', 0, '2026-09-05 09:00:00'],
                [9330, 'adjustment', 'Cashier notice', 'cashier', 0, '2026-09-06 09:00:00'],
            ] as $row) $insert->execute($row);
            $pdo->exec("UPDATE notifications SET attention_destination='components/administrator/stock_issues.php?detail=1' WHERE notification_id=9310");
        } elseif ($argv[1] === 'workspace_revoke_role') {
            $pdo->exec('DELETE FROM user_roles WHERE user_id = 1 AND role_id = 3');
        } elseif ($argv[1] === 'workspace_restore_role') {
            $pdo->exec('INSERT IGNORE INTO user_roles (user_id, role_id, is_primary) VALUES (1, 3, 0)');
        } elseif ($argv[1] === 'workspace_disable') {
            $pdo->exec("UPDATE users SET status = 'disabled' WHERE user_id = 1;
                DELETE FROM cashier_login_sessions WHERE user_id = 1;");
        } elseif ($argv[1] === 'workspace_enable') {
            $pdo->exec("UPDATE users SET status = 'active' WHERE user_id = 1");
        } else {
            throw new RuntimeException('Unknown workspace fixture action: ' . $argv[1]);
        }
    } else {
        (new SupplierPulloutService($pdo, null, 'inventory_manager'))->recordPullout([
            'product_id' => 901, 'batch_id' => 901, 'quantity' => $argv[1] === 'bread_partial' ? 8 : 2, 'reason' => 'Supplier collection',
        ], 3);
    }
    exit;
}
require __DIR__ . '/theme_fixture.php';
if ($argv[1] !== 'create') exit;
$pdo->exec('DELETE FROM notifications');
if (($argv[3] ?? '') === 'fixed_list') {
    // Keep on-visit stock checks from adding in-app notices to the seeded list.
    $pdo->exec("INSERT INTO notification_preferences (user_id, notify_low_stock) VALUES (3, 0)
        ON DUPLICATE KEY UPDATE notify_low_stock = 0");
}
$pdo->exec("INSERT INTO fiscal_periods (period_name,start_date,end_date,status,created_by) VALUES ('Notification workflow period','2026-01-01','2027-12-31','open',1)");
$product = $pdo->prepare('INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (?,?,?,?,1,1)');
$insert = $pdo->prepare("INSERT INTO notifications (notification_id,user_id,type,title,message,reference_type,reference_id,workspace,is_read,created_at) VALUES (?,?,?,?,?,?,?,'inventory_manager',FALSE,'2026-10-01 12:00:00')");
for ($id = 1; $id <= 27; $id++) {
    if ($id <= 13) {
        $product->execute([1000 + $id, 'NOTICE-' . $id, 'NOTICE-' . $id, 'Notice ' . $id]);
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (' . (1000 + $id) . ',3)');
    }
    $insert->execute([$id, 3, $id <= 13 ? 'low_stock' : 'system', $id <= 13 ? 'Low Stock Alert: Outdated name' : 'Notice ' . $id, 'Review this Store update.', $id <= 13 ? 'product' : null, $id <= 13 ? 1000 + $id : null]);
}
$insert->execute([9000, 2, 'adjustment', 'Private notice', 'Another user only.', null, null]);
$pdo->exec("UPDATE notifications SET workspace='super_admin', attention_destination='components/system_administrator/system_settings.php' WHERE notification_id=9000");

// Exercise retained surfaces with no purchasing schema, after upgrading old notices.
$insert->execute([9001, 1, 'replenishment', 'Retired purchasing approval', 'Obsolete request.', null, null]);
$migration = require __DIR__ . '/../../database/migrations/202610150002_retire_procurement_attention.php';
$migration['up']($pdo);

// Deleted-product alerts must not affect counts, category options, or pagination.
$insert->execute([9100, 3, 'low_stock', 'Low Stock Alert: Deleted test product', 'Current: 6, Threshold: 10', 'product', 999999]);
$insert->execute([9101, 2, 'low_stock', 'Low Stock Alert: Deleted private product', 'Current: 6, Threshold: 10', 'product', 999999]);

// Resolved updates remain in history but do not affect the unread view.
foreach (['low_stock', 'system', 'adjustment', 'fiscal_period'] as $index => $type) {
    $id = 9200 + $index;
    $insert->execute([$id, 3, $type, 'Resolved notice ' . $type, 'Already resolved.', $type === 'low_stock' ? 'product' : null, $type === 'low_stock' ? 1001 : null]);
    $pdo->exec("UPDATE notifications SET created_at = '2026-09-30 12:00:00', resolved_at = '2026-10-02 12:00:00', is_read = " . ($index % 2) . " WHERE notification_id = {$id}");
}
