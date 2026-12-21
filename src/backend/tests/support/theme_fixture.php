<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../../bootstrap/app.php';
set_exception_handler(static function(Throwable $exception): void { fwrite(STDERR, (string)$exception); exit(1); });
$database = $argv[2] ?? '';
if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Invalid disposable database name.');
$config = require __DIR__ . '/../../config/database.php';
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config['host'], $config['port']),
    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($argv[1] === 'cleanup') { $pdo->exec("DROP DATABASE IF EXISTS `{$database}`"); exit; }
if (str_starts_with($argv[1], 'concurrent_')) {
    require __DIR__ . '/concurrent_fixture.php';
    exit;
}
if ($argv[1] === 'operational_audit_export') {
    $pdo->exec("USE `{$database}`");
    $insert = $pdo->prepare("INSERT INTO activity_log (user_id,action,category,module,record_id,new_value)
        VALUES (2, ?, ?, 'Inventory', ?, ?)");
    for ($record = 2100; $record < 2117; $record++) {
        $value = $record === 2116 ? str_repeat('Count variance reviewed. ', 80) . 'Final value ₱25' : 'Count recorded';
        $insert->execute(['Audit export match', 'store_operation', $record, $value]);
    }
    $insert->execute(['Audit export match', 'security', 2117, 'Technical detail']);
    $insert->execute(['Other action', 'store_operation', 2118, 'Unfiltered detail']);
    exit;
}
if ($argv[1] === 'shift_report_previous_month') {
    $pdo->exec("USE `{$database}`");
    $openedAt = date('Y-m-d', strtotime('last day of previous month')) . ' 08:00:00';
    $pdo->prepare("INSERT INTO cashier_shifts (shift_id,cashier_id,register_id,status,opening_cash,opened_at,closed_at)
        VALUES (2,4,1,'closed',100,?,?)")->execute([$openedAt, $openedAt]);
    exit;
}
if ($argv[1] === 'fiscal_report_setup') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("INSERT INTO fiscal_periods (period_id,period_name,start_date,end_date,status,created_by) VALUES
        (101,'Report January','2020-01-01','2020-01-31','closed',1),
        (102,'Report February','2020-02-01','2020-02-29','locked',1),
        (103,'Report March','2020-03-01','2020-03-31','scheduled',1)");
    $pdo->exec("INSERT INTO stock_movements (product_id,change_qty,reason,moved_by,moved_at) VALUES
        (1,5,'purchase',1,'2020-01-01 00:00:00'),
        (1,-2,'sale',1,'2020-01-31 23:59:59'),
        (1,7,'purchase',1,'2020-02-01 00:00:00'),
        (1,-3,'sale',1,'2020-02-29 23:59:59')");
    exit;
}
if (in_array($argv[1], ['inventory_count_setup', 'inventory_count_state', 'inventory_count_changed', 'inventory_count_history'], true)) {
    $pdo->exec("USE `{$database}`");
    if ($argv[1] === 'inventory_count_setup') {
        $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,loose_quantity,expiration_date)
            VALUES (1,'COUNT-A',6,6,6,'2030-06-01'),(1,'COUNT-B',4,4,4,NULL)");
        $pdo->exec("INSERT INTO inventory_counts (product_id,system_quantity,physical_quantity,difference_qty,discrepancy_reason,counted_by,status)
            VALUES (1,10,8,-2,'Old pending shelf count',3,'pending')");
        $pdo->exec("INSERT INTO products (product_id,sku,barcode,product_name,pack_size,pack_barcode,pack_price,unit_price,cost_price)
            VALUES (2,'COUNT-PACK','COUNT-PACK-UNIT','Count Pack Item',12,'COUNT-PACK-BARCODE',100,10,3),
                   (3,'COUNT-EMPTY','COUNT-EMPTY-BARCODE','Count Empty Item',NULL,NULL,NULL,10,3),
                   (4,'COUNT-UNBATCHED','COUNT-UNBATCHED-UNIT','Count Unbatched Pack',12,'COUNT-UNBATCHED-PACK',100,10,3)");
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (2,26),(3,0),(4,14)');
        $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,sealed_quantity,loose_quantity)
            VALUES (2,'COUNT-PACK-A',26,26,2,2)");
    } elseif ($argv[1] === 'inventory_count_changed') {
        $pdo->exec('UPDATE inventory SET quantity_on_hand=quantity_on_hand-1 WHERE product_id=1');
        $pdo->exec("UPDATE product_batches SET remaining_quantity=remaining_quantity-1,loose_quantity=loose_quantity-1 WHERE batch_number='COUNT-A'");
    } elseif ($argv[1] === 'inventory_count_history') {
        $insert = $pdo->prepare("INSERT INTO inventory_counts (product_id,system_quantity,physical_quantity,difference_qty,discrepancy_reason,counted_by,status,counted_at) VALUES (1,10,?,?,'History page fixture',3,'approved',?)");
        for ($i = 0; $i < 65; $i++) $insert->execute([$i, $i - 10, '2026-10-' . str_pad((string)(1 + $i % 28), 2, '0', STR_PAD_LEFT) . ' 12:00:00']);
    }
    echo json_encode([
        'counts' => $pdo->query('SELECT * FROM inventory_counts ORDER BY count_id')->fetchAll(PDO::FETCH_ASSOC),
        'stock' => $pdo->query('SELECT product_id,quantity_on_hand FROM inventory ORDER BY product_id')->fetchAll(PDO::FETCH_ASSOC),
        'batches' => $pdo->query('SELECT batch_id,product_id,batch_number,remaining_quantity,sealed_quantity,loose_quantity,expiration_date FROM product_batches ORDER BY batch_id')->fetchAll(PDO::FETCH_ASSOC),
    ]);
    exit;
}
if (in_array($argv[1], ['barcode_correction_setup', 'barcode_correction_state', 'barcode_correction_claim'], true)) {
    require_once __DIR__ . '/../../app/Services/ProductService.php';
    require_once __DIR__ . '/../../app/Services/ProductCodeLookupService.php';
    $pdo->exec("USE `{$database}`");
    $_SESSION['role'] = 'inventory_manager';
    $service = new ProductService($pdo);
    $base = ['category_id' => (int)$pdo->query('SELECT MIN(category_id) FROM categories')->fetchColumn(),
        'base_unit' => 'piece', 'cost_price' => 1, 'selling_price' => 10];
    if ($argv[1] === 'barcode_correction_setup') {
        $pdo->exec("UPDATE products SET sku=barcode, case_barcode='OLD-CARTON', pack_size=6, pack_barcode='OLD-PACK', pack_price=30 WHERE product_id=1");
        $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,sealed_quantity,loose_quantity)
            VALUES (1,'CORRECTION',10,10,1,4)");
        $ids = [];
        foreach ([
            'automatic' => ['barcode' => '001234000002'],
            'custom' => ['barcode' => '001234000003', 'sku' => '001234000003'],
            'legacy' => ['barcode' => '001234000004'],
            'active' => ['barcode' => 'ACTIVE-ITEM', 'sku' => 'ACTIVE-SKU'],
            'inactive' => ['barcode' => 'INACTIVE-ITEM', 'sku' => 'INACTIVE-SKU', 'status' => 'inactive'],
        ] as $name => $fields) {
            $ids[$name] = $service->createProduct($base + $fields + ['product_name' => ucfirst($name) . ' barcode fixture'], 3);
        }
        $pdo->prepare('UPDATE products SET sku_follows_barcode = NULL WHERE product_id = ?')->execute([$ids['legacy']]);
        echo json_encode($ids, JSON_THROW_ON_ERROR);
    } elseif ($argv[1] === 'barcode_correction_claim') {
        $claim = $argv[3] ?? '';
        if (!in_array($claim, ['pack', 'item'], true)) throw new RuntimeException('Invalid claim fixture.');
        if (($argv[4] ?? '') === 'barrier') {
            echo "ready\n";
            flush();
            if (trim((string)fgets(STDIN)) !== 'go') throw new RuntimeException('Worker barrier failed.');
        }
        try {
            if ($claim === 'pack') {
                $service->correctProductBarcode(1, ['barcode_field' => 'pack_barcode', 'previous_barcode' => 'NEW-PACK', 'replacement_barcode' => 'SHARED-CLAIM'], 3);
            } else {
                $service->createProduct($base + ['product_name' => 'Concurrent barcode fixture', 'barcode' => 'SHARED-CLAIM'], 3);
            }
            echo json_encode('saved', JSON_THROW_ON_ERROR);
        } catch (PDOException $exception) {
            if (!in_array($exception->errorInfo[1] ?? 0, [1205, 1213], true)) throw $exception;
            echo json_encode('busy', JSON_THROW_ON_ERROR);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'That barcode is already assigned to another product.') throw $exception;
            echo json_encode('conflict', JSON_THROW_ON_ERROR);
        }
    } else {
        echo json_encode([
            'identifiers' => $pdo->query('SELECT product_id, sku, barcode, case_barcode, pack_barcode, sku_follows_barcode FROM products ORDER BY product_id')->fetchAll(PDO::FETCH_ASSOC),
            'audit' => $pdo->query("SELECT user_id, record_id, previous_value, new_value FROM activity_log WHERE action='Product barcode corrected' ORDER BY log_id")->fetchAll(PDO::FETCH_ASSOC),
            'batch' => $pdo->query("SELECT quantity, remaining_quantity, sealed_quantity, loose_quantity FROM product_batches WHERE batch_number='CORRECTION'")->fetch(PDO::FETCH_ASSOC),
            'sale' => $pdo->query('SELECT product_id, quantity FROM sale_items WHERE sale_id=1')->fetch(PDO::FETCH_ASSOC),
            'stock' => (int)$pdo->query('SELECT quantity_on_hand FROM inventory WHERE product_id=1')->fetchColumn(),
        ], JSON_THROW_ON_ERROR);
    }
    exit;
}
if ($argv[1] === 'forecast_workspace') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("INSERT INTO platform_settings (setting_key,setting_value) VALUES ('ml_approved_model_version','workspace-test') ON DUPLICATE KEY UPDATE setting_value='workspace-test';
        INSERT INTO ml_jobs (job_id,trigger_type,status,queued_at,completed_at) VALUES (10,'forecast_generation','succeeded',NOW(),NOW());
        INSERT INTO model_training_runs (model_name,model_version,status,metrics_json) VALUES ('Random Forest','workspace-test','completed','{\"metadata\":{\"dataset_kind\":\"store\"}}');
        UPDATE inventory SET quantity_on_hand=20 WHERE product_id=1");
    $statement = $pdo->prepare("INSERT INTO demand_forecasts (job_id,product_id,forecast_origin,target_date,horizon_day,predicted_units,model_version,readiness_level)
        VALUES (10,1,CURDATE()-INTERVAL 1 DAY,CURDATE()+INTERVAL (? - 1) DAY,?,2,'workspace-test','High')");
    for ($day = 1; $day <= 28; $day++) $statement->execute([$day, $day]);
    exit;
}
if ($argv[1] === 'forecast_replay_workspace') {
    $pdo->exec("USE `{$database}`");
    $source = ['date_window' => ['2020-01-01'], 'replay' => ['shift_days' => 0, 'stock_scenario' => 'Illustrative test stock', 'money' => 'Synthetic test amounts']];
    $result = ['preview_job' => 20, 'jobs' => [20], 'model_version' => 'workspace-replay', 'validation_outcome' => 'test only', 'training_end' => '2020-01-28', 'test_start' => '2020-01-29', 'test_end' => '2020-02-25', 'metrics' => [7 => ['mae' => 1, 'rmse' => 1, 'wape' => null, 'baseline_wape' => null]]];
    $setting = $pdo->prepare('INSERT INTO platform_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $setting->execute(['demo_import_metadata', json_encode($source)]);
    $setting->execute(['demo_replay_result', json_encode($result)]);
    $pdo->exec("INSERT INTO ml_jobs (job_id,trigger_type,status,queued_at,completed_at) VALUES (20,'forecast_observation','succeeded',NOW(),NOW())");
    $statement = $pdo->prepare("INSERT INTO demand_forecasts (job_id,product_id,forecast_origin,target_date,horizon_day,predicted_units,model_version,readiness_level) VALUES (20,1,'2020-01-28',DATE_ADD('2020-01-28',INTERVAL ? DAY),?,2,'workspace-replay','High')");
    for ($day = 1; $day <= 28; $day++) $statement->execute([$day, $day]);
    exit;
}
if ($argv[1] === 'create_admin_with_temp_password') {
    $pdo->exec("USE `{$database}`");
    $username = $argv[3] ?? 'new_admin';
    $tempPassword = 'TempPassword123';
    $stmt = $pdo->prepare("INSERT INTO users (display_name, username, password_hash, role_id, must_change_password) VALUES (?, ?, ?, 1, 1)");
    $stmt->execute(['New Admin ' . $username, $username, password_hash($tempPassword, PASSWORD_DEFAULT)]);
    $newId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_primary) VALUES (?, 1, 1)")->execute([$newId]);
    echo json_encode(['user_id' => $newId, 'username' => $username, 'password' => $tempPassword]);
    exit;
}
if ($argv[1] === 'complete_store_setup') {
    $pdo->exec("USE `{$database}`");
    $tasks = ['catalog_ready', 'opening_stock_ready', 'calendar_reviewed'];
    foreach ($tasks as $task) {
        $pdo->prepare("INSERT INTO store_setup_confirmations (task_key, confirmed_by_user_id, confirmed_workspace) VALUES (?, 1, 'admin') ON DUPLICATE KEY UPDATE confirmed_at = CURRENT_TIMESTAMP")->execute([$task]);
    }
    exit;
}
if ($argv[1] === 'get_guidance_row') {
    $pdo->exec("USE `{$database}`");
    $userId = (int)($argv[3] ?? 1);
    $workspace = $argv[4] ?? 'admin';
    $stmt = $pdo->prepare("SELECT * FROM workspace_guidance WHERE user_id = ? AND workspace = ?");
    $stmt->execute([$userId, $workspace]);
    echo json_encode($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    exit;
}
if (in_array($argv[1], ['stock_issue_loading_failure', 'stock_issue_loading_allow'], true)) {
    $pdo->exec("USE `{$database}`");
    $pdo->exec($argv[1] === 'stock_issue_loading_failure'
        ? 'RENAME TABLE inventory_adjustments TO unavailable_stock_issues'
        : 'RENAME TABLE unavailable_stock_issues TO inventory_adjustments');
    exit;
}
if (in_array($argv[1], ['store_settings_state', 'store_settings_failure', 'store_settings_allow'], true)) {
    $pdo->exec("USE `{$database}`");
    if ($argv[1] === 'store_settings_state') {
        echo json_encode([
            'store' => $pdo->query('SELECT setting_key, setting_value, updated_by FROM store_settings ORDER BY setting_key')->fetchAll(PDO::FETCH_ASSOC),
            'platform' => $pdo->query('SELECT setting_key, setting_value FROM platform_settings ORDER BY setting_key')->fetchAll(PDO::FETCH_ASSOC),
            'attention' => $pdo->query('SELECT setting_scope, setting_key, setting_value FROM attention_settings ORDER BY setting_scope, setting_key')->fetchAll(PDO::FETCH_ASSOC),
            'audit' => $pdo->query("SELECT user_id, new_value FROM activity_log WHERE action='Store settings update' ORDER BY log_id")->fetchAll(PDO::FETCH_ASSOC),
        ], JSON_THROW_ON_ERROR);
    } elseif ($argv[1] === 'store_settings_failure') {
        $pdo->exec("CREATE TRIGGER reject_store_settings BEFORE INSERT ON store_settings FOR EACH ROW BEGIN IF NEW.setting_key IN ('store_phone','receipt_logo') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture persistence failure'; END IF; END");
    } else {
        $pdo->exec('DROP TRIGGER reject_store_settings');
    }
    exit;
}
if ($argv[1] === 'open_fiscal_period') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("INSERT INTO fiscal_periods (period_name,start_date,end_date,status,created_by) VALUES ('Test Fiscal Period','2026-01-01','2026-12-31','open',1)");
    exit;
}
if ($argv[1] === 'receiving_empty_catalog') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("UPDATE products SET status='inactive'");
    exit;
}
if (in_array($argv[1], ['identity_historical', 'identity_reset_count'], true)) {
    $pdo->exec("USE `{$database}`");
    if ($argv[1] === 'identity_historical') {
        $pdo->exec("UPDATE users SET role_id=NULL,status='disabled',email='historical@example.test',password_hash='!',is_recovery_account=0 WHERE user_id=3");
        $pdo->exec('DELETE FROM user_roles WHERE user_id=3');
        $pdo->exec('DELETE FROM password_reset_tokens WHERE user_id=3');
    } else echo (int)$pdo->query('SELECT COUNT(*) FROM password_reset_tokens WHERE user_id=3')->fetchColumn();
    exit;
}
if ($argv[1] === 'scheduled_backup_history') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("UPDATE backup_history SET backup_type='scheduled' WHERE status='completed' ORDER BY backup_id DESC LIMIT 1");
    exit;
}
if ($argv[1] === 'backup_package_contents') {
    require_once __DIR__ . '/../../includes/backup.php';
    $pdo->exec("USE `{$database}`");
    $package = App\Backup\StorePackageFormat::decode((string)file_get_contents($argv[3]), App\Backup\SqlBackupFormat::schema($pdo));
    echo json_encode(array_map('count', $package['rows']), JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[1] === 'backup_stale_session') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec('UPDATE users SET session_version = session_version + 1 WHERE user_id = 1');
    exit;
}
if ($argv[1] === 'backup_password_change') {
    $pdo->exec("USE `{$database}`");
    $password = 'ChangedThemeTest@2026';
    $pdo->prepare('UPDATE users SET password_hash=?, session_version=session_version+1')->execute([password_hash($password, PASSWORD_DEFAULT)]);
    echo json_encode(['password' => $password], JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[1] === 'audit_contract') {
    $_ENV['DB_NAME'] = $_SERVER['DB_NAME'] = $database;
    require __DIR__ . '/../audit_visibility_integration.php';
    exit;
}
if ($argv[1] === 'audit_payload') {
    $pdo->exec("USE `{$database}`");
    $service = new App\Audit\ProtectedAuditRecordService($pdo, new App\Authorization\RoleCapabilityPolicy());
    $result = [];
    foreach ([1000, 25] as $limit) {
        $rows = $service->records('super_admin', ['limit' => $limit]);
        $result[$limit] = ['rows' => count($rows), 'bytes' => strlen(json_encode($rows, JSON_THROW_ON_ERROR))];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[1] === 'audit') {
    $pdo->exec("USE `{$database}`");
    // Keep global searches for a numbered action independent of today's date.
    $insert = $pdo->prepare("INSERT INTO activity_log (user_id,action,category,module,record_id,new_value,ip_address,created_at)
        VALUES (2,?,'security','Authentication',?,?,'127.0.0.1','2026-11-22 12:00:00')");
    foreach (range(1, 28) as $index) {
        $insert->execute(['Audit layout fixture ' . sprintf('%02d', $index), $index,
            json_encode(['review_note' => str_repeat('Long audit evidence remains readable. ', 12)])]);
    }
    $pdo->beginTransaction();
    foreach (range(1, 1005) as $index) {
        $insert->execute(['Audit archive fixture ' . $index, $index, json_encode(['note' => 'Archive evidence'])]);
    }
    $pdo->commit();
    $pdo->exec("INSERT INTO login_attempts (username,ip_address) VALUES ('theme_super_admin','127.0.0.1'),('unrecognized_test_account','127.0.0.2')");
    exit;
}
if (in_array($argv[1], ['reset_ready', 'reset_state', 'reset_failure', 'reset_allow', 'reset_fiscal_block', 'reset_fiscal_open', 'reset_forecast_lock'], true)) {
    $pdo->exec("USE `{$database}`");
    if ($argv[1] === 'reset_ready') {
        $pdo->exec("UPDATE cashier_shifts SET status = 'closed', closed_at = NOW(), closed_by = 1");
        $pdo->exec("INSERT INTO stock_receiving_groups (received_by,supplier,invoice_number,notes) VALUES (3,'Reset shopping store','RESET-RECEIPT','Remove shopping metadata')");
        $products = App\Database\ProductSeeder::loadProducts(__DIR__ . '/../../database/seeds/product_seed.csv');
        App\Database\ProductSeeder::run($pdo, $products);
        (new App\Database\DailySalesTrendSeeder($pdo))->run();
        $pdo->exec("INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (90000,'DELETE-TEST','DELETE-TEST','Unused deletion test',1,1)");
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (90000,0)');
        $pdo->exec("INSERT INTO promotions (promotion_name,discount_type,discount_value,scope,product_id,starts_at,ends_at,created_by) VALUES ('Product reset test','fixed',1,'product',1,NOW(),DATE_ADD(NOW(),INTERVAL 1 DAY),1),('General preserved test','fixed',1,'all',NULL,NOW(),DATE_ADD(NOW(),INTERVAL 1 DAY),1)");
        $pdo->exec("INSERT INTO forecast_sales_imports (product_id,sale_date,quantity,imported_by) VALUES (1,'2026-01-01',5,1)");
        $pdo->exec("INSERT INTO model_training_runs (model_name,model_version,status) VALUES ('Random Forest','rf-v2','completed')");
        $pdo->exec("INSERT INTO forecast_runs (model_name,model_version,forecast_period_days) VALUES ('Random Forest','rf-v2',30)");
        $runId = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO stock_predictions (forecast_run_id,product_id,forecast_period_days,forecast_value) VALUES ({$runId},1,30,10)");
        $pdo->exec("INSERT INTO activity_log (user_id,action,category,module) VALUES (1,'Preserve reset audit sentinel','security','Authentication')");
        $pdo->exec("INSERT INTO fiscal_periods (period_name,start_date,end_date,status,created_by) VALUES ('Reset Test Period','2026-01-01','2026-12-31','open',1)");
    } elseif ($argv[1] === 'reset_failure') {
        $pdo->exec('CREATE TABLE reset_failure_probe (id INT PRIMARY KEY, sale_id INT NOT NULL, FOREIGN KEY (sale_id) REFERENCES sales(sale_id)) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO reset_failure_probe SELECT 1, MIN(sale_id) FROM sales');
    } elseif ($argv[1] === 'reset_allow') {
        $pdo->exec('DROP TABLE reset_failure_probe');
    } elseif ($argv[1] === 'reset_fiscal_block') {
        $pdo->exec("UPDATE fiscal_periods SET status = 'closed'");
    } elseif ($argv[1] === 'reset_fiscal_open') {
        $pdo->exec("UPDATE fiscal_periods SET status = 'open'");
    } elseif ($argv[1] === 'reset_forecast_lock') {
        fclose(App\Backup\RecoveryStore::exclusive());
        if ((int)$pdo->query("SELECT GET_LOCK('retailmind_forecast_pipeline', 0)")->fetchColumn() !== 1) throw new RuntimeException('Could not acquire test forecast lock.');
        echo "LOCKED\n";
        fflush(STDOUT);
        fgets(STDIN);
        $pdo->query("SELECT RELEASE_LOCK('retailmind_forecast_pipeline')");
    } else {
        $state = [];
        foreach (App\Services\OperationalDataResetService::TABLES as $table) {
            $state[$table] = App\Database\Schema::tableExists($pdo, $table) ? (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() : 0;
        }
        $state['promotions'] = (int)$pdo->query('SELECT COUNT(*) FROM promotions WHERE product_id IS NOT NULL')->fetchColumn();
        $state['general_promotions'] = (int)$pdo->query('SELECT COUNT(*) FROM promotions WHERE product_id IS NULL')->fetchColumn();
        $state['inventory_units'] = (int)$pdo->query('SELECT SUM(quantity_on_hand) FROM inventory')->fetchColumn();
        foreach (['products', 'users', 'categories', 'roles', 'registers', 'fiscal_periods'] as $table) {
            $state[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        }
        $state['preserved_audit'] = (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'Preserve reset audit sentinel'")->fetchColumn();
        $state['reset_audits'] = (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'Operational data reset' AND category = 'recovery'")->fetchColumn();
        echo json_encode($state);
    }
    exit;
}
if ($argv[1] === 'reports') {
    $pdo->exec("USE `{$database}`");
    $product = $pdo->prepare('INSERT IGNORE INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (?,?,?,?,?,?)');
    for ($id = 100; $id < 165; $id++) {
        $product->execute([$id, 'REPORT-' . $id, 'REPORT-' . $id, 'Report pagination item ' . $id, 25, 3]);
        $pdo->exec("INSERT IGNORE INTO inventory (product_id,quantity_on_hand) VALUES ({$id},10)");
    }
    $pdo->exec("INSERT INTO categories (category_name) VALUES ('Tea & Coffee')");
    $categoryId = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE products SET category_id={$categoryId}, brand='Lookup Brand' WHERE product_id=164");
    $pdo->exec("UPDATE products SET unit_price=2.50, cost_price=1.15 WHERE product_id=100");
    $pdo->exec("UPDATE products SET unit_price=10, cost_price=9.50 WHERE product_id=101");
    $pdo->exec("UPDATE products SET unit_price=1000, cost_price=100 WHERE product_id=102");
    $pdo->exec("UPDATE inventory SET quantity_on_hand=2 WHERE product_id=100");
    $pdo->exec("UPDATE inventory SET quantity_on_hand=100 WHERE product_id=102");
    $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,expiration_date) VALUES
        (100,'SORT-100-EXPIRED',1,1,'2000-01-01'), (100,'SORT-100-FUTURE',1,1,'2099-12-01'),
        (101,'SORT-101-EXPIRED',8,8,'2000-01-01'), (101,'SORT-101-FUTURE',2,2,'2099-02-01'),
        (102,'SORT-102-EXPIRED',12,12,'2000-01-01')");
    $pdo->exec("INSERT IGNORE INTO forecast_runs (forecast_run_id,model_name,model_version,forecast_period_days) VALUES (100,'Random Forest','theme-test',7)");
    $pdo->exec('INSERT IGNORE INTO stock_predictions (prediction_id,forecast_run_id,product_id,forecast_period_days,forecast_value,actual_demand) VALUES (100,100,1,7,8,6)');
    $pdo->exec("INSERT IGNORE INTO model_training_runs (training_run_id,model_name,model_version,status,metrics_json) VALUES (100,'Random Forest','theme-test','completed','{\"wape\":12,\"mean_absolute_error\":2}'),(101,'Random Forest','theme-test','completed','{\"wape\":10,\"mean_absolute_error\":1}')");
    exit;
}
if ($argv[1] === 'responsive') {
    $pdo->exec("USE `{$database}`");
    for ($index = 0; $index < 6; $index++) {
        $pdo->exec("INSERT INTO notifications (user_id,type,title,message) VALUES (4,'system','Inventory review needed','Review the available stock and contact your Administrator if an item needs attention.')");
    }
    exit;
}
if ($argv[1] === 'setup_state') {
    $pdo->exec("USE `{$database}`");
    echo json_encode($pdo->query('SELECT task_key, confirmed_by_user_id, confirmed_workspace FROM store_setup_confirmations ORDER BY task_key')->fetchAll(PDO::FETCH_ASSOC));
    exit;
}
if ($argv[1] === 'guidance_state') {
    $pdo->exec("USE `{$database}`");
    echo json_encode($pdo->query('SELECT user_id, workspace, status FROM workspace_guidance ORDER BY user_id, workspace')->fetchAll(PDO::FETCH_ASSOC));
    exit;
}
if (in_array($argv[1], ['receiving_pack_config', 'receiving_conversion_changed', 'receiving_unavailable'], true)) {
    $pdo->exec("USE `{$database}`");
    $pdo->exec(match ($argv[1]) {
        'receiving_pack_config' => "UPDATE products SET pack_size=6,pack_barcode='THEME-PACK',pack_price=150,units_per_package=24,case_barcode='THEME-CASE',receiving_unit='case' WHERE product_id=1",
        'receiving_conversion_changed' => 'UPDATE products SET units_per_package=12,cost_price=5 WHERE product_id=1',
        'receiving_unavailable' => "UPDATE products SET status='inactive' WHERE product_id=1",
    });
    exit;
}
if ($argv[1] === 'inventory_state') {
    $pdo->exec("USE `{$database}`");
    $state = [];
    foreach (['products', 'inventory', 'stock_movements', 'inventory_counts', 'inventory_adjustments', 'stock_predictions', 'forecast_runs', 'forecast_decisions', 'stock_receiving', 'promotions'] as $table) {
        $state[$table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($state); exit;
}
if ($argv[1] === 'governance_state') {
    $pdo->exec("USE `{$database}`");
    $state = [];
    foreach (['registers', 'attention_settings', 'platform_settings', 'store_settings', 'ml_settings', 'user_roles', 'fiscal_periods', 'store_calendar', 'store_weekly_schedule'] as $table) {
        $state[$table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    }
    $state['users'] = $pdo->query('SELECT user_id,username,display_name,password_hash,role_id,status,must_change_password FROM users ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($state); exit;
}
if ($argv[1] === 'forecast_import_setup') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("UPDATE sales SET sale_date='2025-12-31 12:00:00' WHERE sale_id=1");
    exit;
}
if ($argv[1] === 'forecast_import_state') {
    $pdo->exec("USE `{$database}`");
    $state = [];
    foreach (['forecast_sales_imports', 'stock_movements', 'model_training_runs'] as $table) {
        $state[$table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    }
    $state['audits'] = $pdo->query("SELECT user_id FROM activity_log WHERE action = 'Forecast history import' ORDER BY log_id")->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode($state); exit;
}
if ($argv[1] === 'state') {
    $pdo->exec("USE `{$database}`");
    echo json_encode(['users'=>$pdo->query('SELECT user_id,theme_preference,must_change_password FROM users ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC),
        'shift'=>$pdo->query('SELECT status,locked_at FROM cashier_shifts WHERE shift_id=1')->fetch(PDO::FETCH_ASSOC),
        'sales'=>(int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn(),
        'stock'=>(int)$pdo->query('SELECT quantity_on_hand FROM inventory WHERE product_id=1')->fetchColumn()]); exit;
}
if ($argv[1] === 'cashier_state') {
    $pdo->exec("USE `{$database}`");
    $state = [];
    foreach (['cashier_shifts', 'cash_drawer_movements', 'held_sales', 'sales', 'sale_items', 'sale_receipt_details', 'cash_refunds', 'cash_refund_items', 'refund_receipt_details', 'inventory', 'inventory_adjustments', 'stock_movements'] as $table) {
        $state[$table] = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($state); exit;
}
if ($argv[1] === 'receipts') {
    $pdo->exec("USE `{$database}`");
    require_once __DIR__ . '/../../app/Services/CashRefundService.php';
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO sales (sale_id,cashier_id,shift_id,total_amount,payment_method) VALUES (2,4,1,25,'cash'),(3,4,1,25,'cash'),(4,1,NULL,25,'cash')");
    $pdo->exec('INSERT INTO sale_items (sale_item_id,sale_id,product_id,quantity,unit_price,subtotal) VALUES (2,2,1,1,25,25),(3,3,1,1,25,25),(4,4,1,1,25,25)');
    (new App\Receipts\ReceiptEngine($pdo))->preserveSale(2);
    $pdo->exec("INSERT INTO cash_refunds (refund_id,sale_id,shift_id,cashier_id,refund_amount,reason) VALUES (1,2,1,4,25,'customer_return'),(2,4,1,1,25,'customer_return')");
    $pdo->exec('INSERT INTO cash_refund_items (refund_id,sale_item_id,product_id,quantity,unit_price,subtotal) VALUES (1,2,1,1,25,25),(2,4,1,1,25,25)');
    (new App\Receipts\ReceiptEngine($pdo))->preserveRefund(1);
    (new App\Receipts\ReceiptEngine($pdo))->preserveRefund(2);
    $pdo->commit();
    $pdo->exec("UPDATE products SET product_name='Edited live product' WHERE product_id=1");
    $pdo->exec("UPDATE registers SET name='Edited live Register' WHERE register_id=1");
    $pdo->exec("INSERT INTO store_settings (setting_key,setting_value) VALUES ('store_name','Edited live Store'),('receipt_footer','Edited live footer') ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    exit;
}
if (in_array($argv[1], ['paper58', 'paper80'], true)) {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("UPDATE registers SET paper_width_mm='" . ($argv[1] === 'paper58' ? '58' : '80') . "' WHERE register_id=1");
    exit;
}
if ($argv[1] === 'gates') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec('UPDATE users SET must_change_password=1 WHERE user_id=1');
    $pdo->exec('UPDATE cashier_shifts SET locked_at=CURRENT_TIMESTAMP WHERE shift_id=1'); exit;
}
if ($argv[1] === 'gcash_legacy') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("INSERT INTO gcash_transactions (cashier_id, reference_number, transaction_type, amount, verification_status, created_at) VALUES (4, '0012345678990', 'Cash-In', 500.00, 'Verified', NOW())");
    exit;
}
$pdo->exec("CREATE DATABASE `{$database}`");
$pdo->exec("USE `{$database}`");
if ($argv[1] === 'fresh_install') {
    require_once __DIR__ . '/../../includes/backup.php';
    $schema = file_get_contents(__DIR__ . '/../../database/sql/schema.sql');
    $schema = preg_replace('/\/\*!\d{5}\s*(.*?)\*\//s', '$1', $schema);
    foreach (split_sql_statements($schema) as $statement) {
        $pdo->query($statement)->closeCursor();
    }
    exit;
}
preg_match_all('/CREATE TABLE `[^`]+` \(.*?\) ENGINE=[^;]+;/s', file_get_contents(__DIR__ . '/../../database/sql/schema.sql'), $tables);
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($tables[0] as $ddl) $pdo->exec($ddl);
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$rolesMigration = require __DIR__ . '/../../database/migrations/202609250001_user_multi_roles.php';
$rolesMigration['up']($pdo);
$backupMigration = require __DIR__ . '/../../database/migrations/202609260001_shared_database_backups.php';
$forecastImportMigration = require __DIR__ . '/../../database/migrations/202610100001_forecast_history_import.php';
$forecastImportMigration['up']($pdo);
$backupMigration['up']($pdo);
$fresh = $pdo->query("SHOW COLUMNS FROM users LIKE 'theme_preference'")->fetch(PDO::FETCH_ASSOC);
$password = 'ThemeTest@2026';
$roles = ['admin','super_admin','inventory_manager','cashier'];
foreach ($roles as $index => $role) {
    $id = $index + 1;
    $pdo->prepare('INSERT INTO roles (role_id,role_name) VALUES (?,?)')->execute([$id,$role]);
    $pdo->prepare('INSERT INTO users (user_id,first_name,display_name,username,password_hash,role_id,must_change_password) VALUES (?,?,?,?,?,?,0)')
        ->execute([$id,'Theme Test ' . $role,'Theme Test ' . $role,'theme_' . $role,password_hash($password,PASSWORD_DEFAULT),$id]);
    if ($pdo->query('SELECT theme_preference FROM users WHERE user_id=' . $id)->fetchColumn() !== 'system') {
        throw new RuntimeException('Fresh accounts must default to System.');
    }
    $pdo->prepare('INSERT INTO user_roles (user_id,role_id,is_primary) VALUES (?,?,1)')->execute([$id,$id]);
}
$pdo->exec("INSERT INTO user_roles (user_id, role_id, is_primary) VALUES (2, 1, 0), (2, 3, 0), (2, 4, 0)");
if (getenv('RM_CONCURRENT_TEST_DATABASE') === $database) {
    $pdo->exec('INSERT INTO user_roles (user_id, role_id, is_primary) VALUES (3, 4, 0)');
}
$pdo->exec('ALTER TABLE users DROP COLUMN theme_preference');
$migration = require __DIR__ . '/../../database/migrations/202610040001_user_theme.php';
$migration['up']($pdo); $migration['up']($pdo);
$upgraded = $pdo->query("SHOW COLUMNS FROM users LIKE 'theme_preference'")->fetch(PDO::FETCH_ASSOC);
if ($fresh !== $upgraded) throw new RuntimeException('Fresh/upgrade appearance storage differs.');
if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE theme_preference='system'")->fetchColumn() !== count($roles)) {
    throw new RuntimeException('Existing accounts must default to System after upgrade.');
}
(new App\Database\MigrationRunner($pdo, __DIR__ . '/../../database/migrations'))->runPending();
$pdo->exec("INSERT INTO registers (register_id,name) VALUES (1,'Theme Register')");
$pdo->exec('INSERT INTO cashier_shifts (shift_id,cashier_id,register_id,opening_cash) VALUES (1,4,1,100)');
$pdo->prepare('INSERT INTO held_sales (cashier_id,shift_id,reference_no,customer_label,item_count,total_amount) VALUES (4,1,?,?,?,?)')
    ->execute(['THEME-HELD', 'Unfinished theme customer', 1, 25]);
$pdo->exec("INSERT INTO held_sale_items (held_sale_id,cart_key,line_position,product_id,selling_form,product_name,quantity,price,server_price) VALUES (1,'1',0,1,'piece','Theme Test Item',1,25,25)");
$pdo->exec("INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (1,'THEME-ITEM','THEME-BARCODE','Theme Test Item',25,3)");
$pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) VALUES (1,10)');
if ($argv[1] === 'page_performance') {
    $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,loose_quantity)
        VALUES (1,'PERF',10,10,10)");
}
$pdo->exec("INSERT INTO inventory_adjustments (product_id,adjustment_qty,adjustment_type,reported_by,shift_id,reason) VALUES (1,1,'damaged',4,1,'Disposable theme Stock Issue')");
App\Store\StoreWriteGate::begin($pdo); $pdo->commit();
$pdo->exec("INSERT INTO sales (sale_id,cashier_id,shift_id,total_amount,payment_method) VALUES (1,4,1,25,'cash')");
$pdo->exec('INSERT INTO sale_items (sale_item_id,sale_id,product_id,quantity,unit_price,subtotal) VALUES (1,1,1,1,25,25)');
$pdo->beginTransaction(); (new App\Receipts\ReceiptEngine($pdo))->preserveSale(1); $pdo->commit();
echo json_encode(['database'=>$database,'password'=>$password]);
