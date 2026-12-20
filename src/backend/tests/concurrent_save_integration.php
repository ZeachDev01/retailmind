<?php
// Run with RUN_DB_TESTS=1. Times include synchronous work up to the service response.
if (PHP_SAPI !== 'cli' || getenv('RUN_DB_TESTS') !== '1') exit("Requires CLI and RUN_DB_TESTS=1\n");

require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../app/Services/SalesWorkflowService.php';
require_once __DIR__ . '/../app/Services/ReceivingService.php';

use App\Backup\BackupCoordinator;
use App\Services\CashierShiftService;
use App\Services\CashRefundService;
use App\Services\GCashTransactionService;
use App\Store\StoreWriteGate;
use App\Store\StoreWritePausedException;

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, (string)$e . "\n");
    exit(1);
});
$database = 'retailmind_theme_test_' . bin2hex(random_bytes(6));
$fixture = static function (string $action) use ($database): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/support/theme_fixture.php')
        . ' ' . $action . ' ' . $database, $output, $code);
    if ($code !== 0) throw new RuntimeException(implode("\n", $output));
};
$config = require __DIR__ . '/../config/database.php';
$connect = static fn() => new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4",
    $config['username'], $config['password'], [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$rounds = (int)(getenv('PERFORMANCE_ROUNDS') ?: 20);
if ($rounds < 1 || $rounds > 50) throw new InvalidArgumentException('Use 1 to 50 rounds to stay within wallet funds.');
$samples = [];
$time = static function (string $name, string $condition, callable $action) use (&$samples) {
    $start = hrtime(true);
    $outcome = 'success';
    $result = null;
    try {
        $result = $action();
    } catch (StoreWritePausedException $e) {
        $outcome = 'paused';
    } catch (Throwable $e) {
        // Baseline throws a raw lock timeout or wraps it after repeated attempts.
        $cause = $e->getPrevious() ?? $e;
        if (!$cause instanceof PDOException || !in_array($cause->errorInfo[1] ?? 0, [1205, 1213, 3572], true)) throw $e;
        $outcome = $e instanceof PDOException ? 'failure' : 'refused';
    }
    $samples["$name/$condition/$outcome"][] = round((hrtime(true) - $start) / 1e6, 2);
    if (!in_array($outcome, match ($condition) {
        'busy' => ['failure', 'refused'],
        'capture' => ['paused'],
        default => ['success'],
    }, true)) throw new RuntimeException("$name/$condition had unexpected outcome $outcome");
    return $result;
};
try {
    $fixture('create');
    $pdo = $connect();
    $other = $connect();
    $backup = new BackupCoordinator($other, null, $connect());
    $pdo->exec("INSERT INTO fiscal_periods (period_name,start_date,end_date,status,created_by)
        VALUES ('Today',CURDATE()-INTERVAL 1 DAY,CURDATE()+INTERVAL 1 DAY,'open',1)");
    $pdo->exec('UPDATE products SET cost_known=1');
    $pdo->exec("INSERT INTO product_batches (product_id,batch_number,quantity,remaining_quantity,loose_quantity,date_received,cost_price,cost_known)
        VALUES (1,'B-1',10,10,10,NOW(),3,1)");
    $sales = new SalesWorkflowService($pdo);
    $receiving = new ReceivingService($pdo);
    $shift = new CashierShiftService($pdo);
    $refunds = new CashRefundService($pdo, $shift);
    $gcash = new GCashTransactionService($pdo, ['min_length' => 13, 'max_length' => 13]);
    $session = $gcash->openSession(4, 1000, 5000, '09171234567');
    $cart = [['product_id' => 1, 'qty' => 1]];
    $exercise = static function (string $name, callable $action) use ($other, $backup, $time) {
        $records = static fn() => $other->query('SELECT (SELECT COUNT(*) FROM sales) + (SELECT COUNT(*) FROM cash_refunds)
            + (SELECT COUNT(*) FROM gcash_transactions) + (SELECT COUNT(*) FROM stock_receiving_groups)')->fetchColumn();
        $before = $records();
        StoreWriteGate::begin($other);
        try {
            $time($name, 'busy', $action);
        } finally {
            $other->rollBack();
        }
        $key = $backup->claim(2, 'super_admin');
        $backup->beginCapture(2);
        try {
            $time($name, 'capture', $action);
        } finally {
            $backup->releaseCapture();
            $backup->complete($key);
        }
        if ($records() !== $before) throw new RuntimeException("$name saved during refusal");
        return $time($name, 'retry', $action);
    };
    for ($i = 1; $i <= $rounds; $i++) {
        $_SESSION = ['role' => 'cashier', 'user_id' => 4];
        $attempt = bin2hex(random_bytes(16));
        $details = ['checkout_attempt' => $attempt, 'cash_received' => 25,
            'reviewed_quote' => $sales->reviewQuote($cart, 4, 'cashier')['state_hash']];
        $sale = $exercise('checkout', fn() => $sales->checkout($cart, 4, 'cashier', 'cash', $details));
        $saved = $time('recovery', 'committed', fn() => $sales->recoverAttempt($attempt, 4, 'cashier'));
        if ($saved !== $sale) throw new RuntimeException('Original sale missing');
        $item = $pdo->query('SELECT sale_item_id FROM sale_items WHERE sale_id=' . (int)$sale['sale_id'])->fetchColumn();
        $exercise('refund', fn() => $refunds->refund(4, 'cashier', $sale['sale_id'],
            [$item => ['quantity' => 1, 'disposition' => 'restockable']], 'customer_return'));
        $exercise('cash-in', fn() => $gcash->recordCashIn(4, ['principal' => 100, 'reference' => sprintf('987654321%04d', $i),
            'confirmed_cash' => true, 'confirmed_wallet' => true]));
        $_SESSION = ['role' => 'inventory_manager', 'user_id' => 3];
        $entry = ['product_id' => 1, 'received_qty' => 2, 'cost_price' => 3, 'operation_token' => bin2hex(random_bytes(24))];
        $exercise('receiving', fn() => $receiving->receiveStock($entry, 3));
    }
    $balances = $gcash->calculateSessionExpected($session);
    $checks = [
        'COUNT(*) FROM sales' => 1 + $rounds,
        'SUM(total_amount) FROM sales' => 25 * (1 + $rounds),
        'COUNT(*) FROM sale_receipt_details' => 1 + $rounds,
        'COUNT(*) FROM checkout_attempts WHERE sale_id IS NOT NULL' => $rounds,
        'COUNT(*) FROM refund_receipt_details' => $rounds,
        'SUM(refund_amount) FROM cash_refunds' => $rounds * 25,
        'COUNT(*) FROM gcash_transactions WHERE responsible_user_id=4' => $rounds,
        'COUNT(*) FROM stock_receiving_groups' => $rounds,
        'quantity_on_hand FROM inventory WHERE product_id=1' => 10 + 2 * $rounds,
        'SUM(remaining_quantity) FROM product_batches' => 10 + 2 * $rounds,
    ];
    foreach ($checks as $query => $expected) {
        $value = $pdo->query("SELECT $query")->fetchColumn();
        if ((float)$value !== (float)$expected) throw new RuntimeException("$query expected $expected, got $value");
    }
    if ($balances['expected_service_cash'] !== 1000.0 + 110 * $rounds ||
        $balances['expected_wallet_balance'] !== 5000.0 - 100 * $rounds ||
        (float)$shift->calculateShift(1)['calculated_expected_cash'] !== 125.0) {
        throw new RuntimeException('Wallet, service cash or drawer mismatch');
    }
    echo json_encode($samples, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
} finally {
    $fixture('cleanup');
}
