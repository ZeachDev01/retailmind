<?php
if (PHP_SAPI !== 'cli' || !isset($pdo)) { http_response_code(403); exit; }
if ($argv[1] === 'concurrent_catalog') {
    $pdo->exec("USE `{$database}`");
    $pdo->exec("INSERT INTO users (user_id,display_name,username,password_hash,role_id,must_change_password)
        SELECT 5,'Reporting','theme_reporting',password_hash,3,0 FROM users WHERE user_id=3");
    $pdo->exec('INSERT INTO user_roles (user_id,role_id,is_primary) VALUES (5,3,1)');
    $pdo->exec("INSERT INTO fiscal_periods (period_name,start_date,end_date,status,created_by)
        VALUES ('Today',CURDATE()-INTERVAL 1 DAY,CURDATE()+INTERVAL 1 DAY,'open',1)");
    if (($argv[3] ?? '') === '2000') {
        $pdo->beginTransaction();
        $insert = $pdo->prepare("INSERT INTO products (product_id,sku,barcode,product_name,unit_price,cost_price) VALUES (?,?,?,?,25,3)");
        for ($id = 2; $id <= 2000; $id++) $insert->execute([$id,"SKU-$id","CODE-$id","Test Item $id"]);
        $pdo->exec('INSERT INTO inventory (product_id,quantity_on_hand) SELECT product_id,10 FROM products WHERE product_id>1');
        $pdo->commit();
    }
    $pdo->exec("UPDATE products SET cost_known=1,reorder_level=2");
    $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,loose_quantity,date_received,cost_price,cost_known)
        SELECT product_id,CONCAT('B-',product_id),10,10,10,NOW(),3,1 FROM products");
    echo json_encode(['php' => PHP_VERSION, 'database' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
    return;
}
$pdo->exec("USE `{$database}`");
switch ($argv[1]) {
    case 'concurrent_hold':
        switch ($argv[3]) {
            case 'posting':
            case 'gate':
                App\Store\StoreWriteGate::begin($pdo);
                if ($argv[3] === 'posting') $pdo->query('SELECT period_id FROM fiscal_periods FOR UPDATE')->fetchAll();
                break;
            case 'receiving':
                if ((int)$pdo->query("SELECT GET_LOCK(CONCAT('receiving:', LEFT(SHA2(DATABASE(), 256), 48)), 0)")->fetchColumn() !== 1) {
                    throw new RuntimeException('Receiving lock unavailable');
                }
                break;
            case 'capture':
                $coordination = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4",
                    $config['username'], $config['password']);
                $backup = new App\Backup\BackupCoordinator($pdo, null, $coordination);
                $key = $backup->claim(2, 'super_admin') ?? throw new RuntimeException('Backup already active');
                $backup->beginCapture(2);
                break;
            default:
                throw new InvalidArgumentException('Unknown Store lock');
        }
        echo "ready\n";
        flush();
        $released = trim((string)fgets(STDIN)) === 'release';
        if (isset($backup)) {
            $backup->releaseCapture();
            $backup->complete($key);
        }
        if (!$released) throw new RuntimeException('Lost Store lock barrier');
        break;
    case 'concurrent_cold':
        App\Dashboard\StoreOperationsDashboardWorkspace::invalidateCache();
        break;
    case 'concurrent_sale':
        require_once __DIR__ . '/../../app/Services/SalesWorkflowService.php';
        $sale = (new SalesWorkflowService($pdo))->checkout([['product_id'=>1,'qty'=>8]], 4, 'cashier', 'cash', ['cash_received'=>200]);
        if ($sale['total'] != 200 || $pdo->query('SELECT COUNT(*) FROM sale_receipt_details')->fetchColumn() != 2) {
            throw new RuntimeException('Sale or receipt mismatch');
        }
        break;
    case 'concurrent_notifications':
        require_once __DIR__ . '/../../app/Services/NotificationService.php';
        $selects = static fn(): int => (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $before = $selects();
        $samples = [];
        for ($i=0; $i<(int)$argv[4]; $i++) {
            $service = new NotificationService($pdo);
            $start = hrtime(true);
            $service->checkAndNotifyLowStock();
            $service->checkAndNotifyExpiringStock();
            $samples[] = round((hrtime(true)-$start)/1e6, 1);
        }
        $reads = ($selects() - $before) / count($samples);
        // A simultaneous restock must not resolve alerts before it commits.
        $writer = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4",
            $config['username'], $config['password']);
        $writer->beginTransaction();
        try {
            $writer->exec('UPDATE inventory SET quantity_on_hand=10 WHERE product_id=1');
            $service->checkAndNotifyLowStock();
        } finally {
            $writer->rollBack();
        }
        $alerts = $pdo->query("SELECT CONCAT(user_id, ':', workspace) FROM notifications
            WHERE type='low_stock' AND reference_id=1 AND resolved_at IS NULL AND inapp_enabled=1 ORDER BY user_id, workspace")->fetchAll(PDO::FETCH_COLUMN);
        $expected = ['3:inventory_manager', '4:cashier', '5:inventory_manager'];
        if ($alerts !== $expected) throw new RuntimeException('Unexpected post-sale alerts: ' . json_encode($alerts));
        if ($reads >= 45) throw new RuntimeException("Post-sale SELECTs per pass: $reads");
        echo json_encode($samples);
        break;
    case 'concurrent_price':
        require_once __DIR__ . '/../../app/Services/ProductService.php';
        $_SESSION = ['user_id'=>3, 'role'=>'inventory_manager'];
        $product = $pdo->query('SELECT product_name, category_id FROM products WHERE product_id=1')->fetch(PDO::FETCH_ASSOC);
        (new ProductService($pdo))->updateProductCatalogDetails(1, $product + ['selling_price'=>26], 3);
        break;
    case 'concurrent_receiving':
        require_once __DIR__ . '/../../app/Services/ReceivingService.php';
        $_SESSION = ['user_id'=>3, 'role'=>'inventory_manager'];
        (new ReceivingService($pdo))->receiveStock(['product_id'=>1,'received_qty'=>8,'cost_price'=>'3.00'], 3);
        break;
    case 'concurrent_mixed':
    case 'concurrent_overlap':
        // Pause the next transaction before commit so its HTTP reader is guaranteed to overlap.
        $pdo = new class("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4",
            $config['username'], $config['password']) extends PDO {
            public ?string $marker = null;

            public function commit(): bool {
                if ($this->marker === null) return parent::commit();
                echo $this->marker . "\n";
                $this->marker = null;
                flush();
                if (trim((string)fgets(STDIN)) !== 'commit') throw new RuntimeException('Receipt barrier failed');
                return parent::commit();
            }
        };
        if ($argv[1] === 'concurrent_mixed') {
            $_SESSION = ['user_id'=>4, 'role'=>'cashier'];
            require_once __DIR__ . '/../../app/Services/SalesWorkflowService.php';
            require_once __DIR__ . '/../../includes/functions.php';
            $sales = new SalesWorkflowService($pdo);
            $shift = new App\Services\CashierShiftService($pdo);
            $refunds = new App\Services\CashRefundService($pdo, $shift);
            $gcash = new App\Services\GCashTransactionService($pdo);
            $session = $gcash->openSession(4, 1000, 5000, '09171234567');
            $rounds = (int)$argv[4];
            for ($i=1; $i<=$rounds; $i++) {
                $pdo->marker = 'checkout';
                $sale = $sales->checkout([['product_id'=>1,'qty'=>1]], 4, 'cashier', 'cash', ['cash_received'=>25]);
                $item = $pdo->query('SELECT sale_item_id FROM sale_items WHERE sale_id=' . (int)$sale['sale_id'])->fetchColumn();
                $pdo->marker = 'refund';
                $refunds->refund(4, 'cashier', $sale['sale_id'], [$item=>['quantity'=>1,'disposition'=>'restockable']], 'customer_return');
                $pdo->marker = 'cash-in';
                $gcash->recordCashIn(4, ['principal'=>100, 'reference'=>sprintf('987654321%04d', $i),
                    'confirmed_cash'=>true, 'confirmed_wallet'=>true]);
            }
            $balances = $gcash->calculateSessionExpected($session);
            if ($balances['expected_service_cash'] != 1000 + 110*$rounds || $balances['expected_wallet_balance'] != 5000 - 100*$rounds
                || $shift->calculateShift(1)['calculated_expected_cash'] != 125
                || $pdo->query('SELECT quantity_on_hand FROM inventory WHERE product_id=1')->fetchColumn() != 10
                || $pdo->query('SELECT COUNT(*) FROM sale_receipt_details')->fetchColumn() != 1+$rounds
                || $pdo->query('SELECT COUNT(*) FROM refund_receipt_details')->fetchColumn() != $rounds) {
                throw new RuntimeException('Mixed workload reconciliation failed');
            }
            break;
        }
        $pdo->marker = 'saving';
        require_once __DIR__ . '/../../app/Services/ReceivingService.php';
        $_SESSION = ['user_id'=>3, 'role'=>'inventory_manager'];
        (new ReceivingService($pdo))->receiveStock(['product_id'=>2,'received_qty'=>1,'cost_price'=>'3.00'], 3);
        echo $pdo->query('SELECT quantity_on_hand FROM inventory WHERE product_id=2')->fetchColumn() . "\n";
        break;
    case 'concurrent_history':
        $pdo->exec('UPDATE sales SET sale_date=CURDATE()-INTERVAL 3 DAY WHERE sale_id=1');
        $pdo->exec('INSERT INTO forecast_sales_imports (product_id,sale_date,quantity,imported_by) VALUES (1,CURDATE()-INTERVAL 5 DAY,1,3)');
        $pdo->exec("UPDATE product_batches SET expiration_date=CURDATE()+INTERVAL 5 DAY WHERE batch_number='B-1'");
        $pdo->exec('UPDATE product_batches SET cost_price=NULL,cost_known=0,expiration_date=CURDATE()-INTERVAL 1 DAY WHERE product_id=1 AND receiving_id IS NOT NULL');
        $pdo->exec('UPDATE products SET cost_price=0,cost_known=0 WHERE product_id=1');
        break;
    case 'concurrent_expiries':
        $pdo->exec("INSERT INTO categories (category_name) VALUES ('Tea')");
        $pdo->exec("UPDATE products SET category_id=LAST_INSERT_ID(),brand='Café',warning_lead_time_days=5 WHERE product_id IN (2,3)");
        $pdo->exec("UPDATE product_batches SET remaining_quantity=6, loose_quantity=6 WHERE product_id=2");
        $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,loose_quantity,expiration_date)
            VALUES (2,'DATED',4,4,4,CURDATE()+INTERVAL 5 DAY)");
        $pdo->exec("UPDATE product_batches SET expiration_date=CURDATE()+INTERVAL 2 DAY WHERE product_id=3");
        $pdo->exec("UPDATE products SET warning_lead_time_days=1 WHERE product_id=3");
        $pdo->exec('UPDATE inventory SET quantity_on_hand=product_id-4 WHERE product_id IN (4,5)');
        $pdo->exec('UPDATE product_batches SET remaining_quantity=product_id-4,loose_quantity=product_id-4 WHERE product_id IN (4,5)');
        break;
    case 'concurrent_approved':
        $pdo->exec("INSERT INTO platform_settings (setting_key,setting_value) VALUES ('ml_approved_model_version','model-v1')
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        break;
    default:
        throw new InvalidArgumentException('Unknown benchmark fixture');
}
