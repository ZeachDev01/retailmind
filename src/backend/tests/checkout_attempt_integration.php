<?php
// Every financial fixture lives in a disposable database, never the Store.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (getenv('RUN_CHECKOUT_DB_TESTS') !== '1') {
    echo "Checkout attempts: skipped (set RUN_CHECKOUT_DB_TESTS=1; requires CREATE DATABASE)\n";
    exit;
}
require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../app/Services/SalesWorkflowService.php';

$config = require __DIR__ . '/../config/database.php';
$connect = static fn(?string $database = null): PDO => new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4%s', $config['host'], $config['port'], $database ? ';dbname=' . $database : ''),
    $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$cart = [['product_id' => 1, 'qty' => 2]];
$details = ['checkout_attempt' => str_repeat('a', 32), 'cash_received' => 50];
if (($argv[1] ?? '') === '--worker') {
    try {
        $database = $argv[2] ?? '';
        $assert((bool)preg_match('/^retailmind_checkout_test_[a-f0-9]{12}$/D', $database), 'Invalid fixture database');
        $details['held_sale_id'] = (int)$argv[3];
        $service = new SalesWorkflowService($connect($database));
        $details['reviewed_quote'] = $service->reviewQuote($cart, 1, 'cashier', $details)['state_hash'];
        echo "ready\n"; flush();
        $assert(trim((string)fgets(STDIN)) === 'go', 'Worker barrier');
        echo json_encode($service->checkout($cart, 1, 'cashier', 'cash', $details), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) . "\n";
    } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }
    exit;
}

$database = 'retailmind_checkout_test_' . bin2hex(random_bytes(6));
$server = $connect();
$created = false;
$workers = [];
try {
    $server->exec("CREATE DATABASE `{$database}`");
    $created = true;
    $pdo = $connect($database);
    preg_match_all('/CREATE TABLE `[^`]+` \(.*?\) ENGINE=[^;]+;/s', file_get_contents(__DIR__ . '/../database/sql/schema.sql'), $tables);
    $assert(count($tables[0]) > 0, 'Canonical schema must be parsed');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tables[0] as $ddl) $pdo->exec($ddl);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $gateMigration = require __DIR__ . '/../database/migrations/202609260001_shared_database_backups.php';
    $gateMigration['up']($pdo);
    $pdo->exec('DROP TABLE checkout_attempts');
    $migration = require __DIR__ . '/../database/migrations/202610010001_checkout_attempts.php';
    $migration['up']($pdo);
    $migration['up']($pdo);
    $cancellationMigration = require __DIR__ . '/../database/migrations/202610170001_cancel_checkout_attempts.php';
    $cancellationMigration['up']($pdo);
    $cancellationMigration['up']($pdo);
    $pdo->exec("INSERT INTO roles (role_id, role_name) VALUES (1, 'cashier')");
    $pdo->exec("INSERT INTO users (user_id, display_name, username, password_hash, role_id) VALUES (1, 'Fixture Cashier', 'checkout-test', 'unused', 1), (2, 'Other Cashier', 'other-test', 'unused', 1)");
    $pdo->exec("INSERT INTO fiscal_periods (period_name, start_date, end_date, status, created_by) VALUES ('Fixture period', CURDATE() - INTERVAL 1 DAY, CURDATE() + INTERVAL 1 DAY, 'open', 1)");
    $pdo->exec("INSERT INTO registers (register_id, name) VALUES (1, 'Fixture Till')");
    $pdo->exec('INSERT INTO cashier_shifts (shift_id, cashier_id, register_id, opening_cash) VALUES (1, 1, 1, 100)');
    $pdo->exec("INSERT INTO products (product_id, sku, barcode, product_name, unit_price, cost_price) VALUES (1, 'CHECKOUT-TEST', 'CHECKOUT-TEST', 'Fixture Item', 25, 10)");
    $pdo->exec('INSERT INTO inventory (product_id, quantity_on_hand) VALUES (1, 10)');
    // Stock forms: a piece-only product holds its stock as loose pieces, so a
    // fresh-schema batch with zero sealed/loose balances is not sellable.
    $pdo->exec("INSERT INTO product_batches (batch_id, product_id, batch_number, quantity, remaining_quantity, sealed_quantity, loose_quantity, date_received) VALUES (1, 1, 'TEST-BATCH', 10, 10, 0, 10, NOW())");
    $heldSales = new App\Services\HeldSaleService($pdo, new App\Services\CashierShiftService($pdo));
    $held = $heldSales->hold(1, 'cashier', $cart);
    $details['held_sale_id'] = $held['held_sale_id'];
    $heldSales->resume(1, 'cashier', $held['held_sale_id']);

    // Both requests leave the barrier together; either may win the gate race.
    for ($i = 0; $i < 2; $i++) {
        $process = proc_open([PHP_BINARY, __FILE__, '--worker', $database, (string)$held['held_sale_id']], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $assert(is_resource($process), 'Checkout worker starts');
        $workers[] = [$process, $pipes];
        if (trim((string)fgets($pipes[1])) !== 'ready') {
            throw new RuntimeException('Checkout worker failed to reach barrier: ' . stream_get_contents($pipes[2]));
        }
    }
    foreach ($workers as [$process, $pipes]) { fwrite($pipes[0], "go\n"); fflush($pipes[0]); }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $assert(proc_close($process) === 0, 'Checkout worker succeeds: ' . $error);
        $results[] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
    $workers = [];
    $assert($results[0] === $results[1], 'Concurrent double submission returns the identical saved outcome');
    $service = new SalesWorkflowService($pdo);
    $assert($service->checkout($cart, 1, 'cashier', 'cash', $details) === $results[0], 'Repeated double click returns same sale');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 1, 'One sale only');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sale_receipt_details')->fetchColumn() === 1, 'One receipt only');
    $receipts = new App\Receipts\ReceiptEngine($pdo);
    $original = $receipts->fetchSale($results[0]['sale_id']);
    $assert(isset($original['receipt_items']) && (float)$original['total_amount'] === 50.0, 'Saved receipt shows the original charge');
    $assert($pdo->query("SELECT change_qty FROM stock_movements WHERE reason='sale'")->fetchAll(PDO::FETCH_COLUMN) === [-2], 'One deduction of two pieces');
    $assert((int)$pdo->query('SELECT quantity_on_hand FROM inventory')->fetchColumn() === 8, 'Inventory depleted once');
    $assert((int)$pdo->query('SELECT remaining_quantity FROM product_batches')->fetchColumn() === 8, 'Batch depleted once');
    $assert((int)$pdo->query("SELECT sale_id FROM held_sales WHERE status='completed'")->fetchColumn() === $results[0]['sale_id'], 'Held Sale completed by that sale');
    $pdo->exec("UPDATE cashier_shifts SET status='closed' WHERE shift_id=1");
    $recovered = $service->recoverAttempt($details['checkout_attempt'], 1, 'cashier');
    $assert($recovered === $results[0], 'Lost response recovers after navigation and shift closure');
    $assert($receipts->fetchSale($recovered['sale_id']) === $original, 'Recovery returns the original receipt');
    $assert($service->checkout($cart, 1, 'cashier', 'cash', $details) === $results[0], 'Committed replay does not require another payment or open shift');
    $assert($service->recoverAttempt($details['checkout_attempt'], 2, 'cashier') === null, 'Another Cashier cannot recover the receipt');
    foreach ([[$cart, 'cash', array_replace($details, ['cash_received' => 100])], [[['product_id' => 1, 'qty' => 1]], 'cash', $details], [$cart, 'card', array_replace($details, ['payment_reference' => 'NEW'])]] as [$retryCart, $method, $retryDetails]) {
        try { $service->checkout($retryCart, 1, 'cashier', $method, $retryDetails); throw new LogicException('Incompatible reuse succeeded'); }
        catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'different cart or payment'), 'Reuse explains incompatibility'); }
    }
    $pdo->exec("UPDATE cashier_shifts SET status='open' WHERE shift_id=1");

    // Fail on the last write, after the receipt and Held Sale update.
    $held = $heldSales->hold(1, 'cashier', $cart);
    $heldSales->resume(1, 'cashier', $held['held_sale_id']);
    $pdo->exec("CREATE TRIGGER fail_attempt AFTER INSERT ON checkout_attempts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected attempt failure'");
    $atomic = ['checkout_attempt' => str_repeat('b', 32), 'cash_received' => 50, 'held_sale_id' => $held['held_sale_id']];
    $atomic['reviewed_quote'] = $service->reviewQuote($cart, 1, 'cashier', $atomic)['state_hash'];
    $writer = $connect($database);
    try { (new SalesWorkflowService($writer))->checkout($cart, 1, 'cashier', 'cash', $atomic); throw new LogicException('Injected failure succeeded'); }
    catch (PDOException $e) { $assert(str_contains($e->getMessage(), 'Injected attempt failure'), 'Attempt failure injected'); }
    $assert(!$writer->inTransaction(), 'Failed checkout ended the transaction');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 1, 'Partial sale rolled back');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sale_receipt_details')->fetchColumn() === 1, 'Partial receipt rolled back');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sale_items')->fetchColumn() === 1, 'Partial lines rolled back');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM stock_movements')->fetchColumn() === 1, 'Partial movement rolled back');
    $assert((int)$pdo->query('SELECT quantity_on_hand FROM inventory')->fetchColumn() === 8, 'Inventory rollback');
    $assert((int)$pdo->query('SELECT remaining_quantity FROM product_batches')->fetchColumn() === 8, 'Batch rollback');
    $assert($heldSales->openForCashier(1)[0]['status'] === 'resumed', 'Held Sale still unresolved');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM checkout_attempts')->fetchColumn() === 1, 'No second attempt persisted');
    $assert($service->recoverAttempt($atomic['checkout_attempt'], 1, 'cashier') === null, 'Failed attempt has no committed outcome');
    $pdo->exec('DROP TRIGGER fail_attempt');

    $notifications = new class($pdo) extends NotificationService {
        public int $calls = 0;
        public function checkAndNotifyLowStock(): void { $this->calls++; throw new RuntimeException('Injected notification failure'); }
        public function checkAndNotifyExpiringStock(int $days = 30): void { $this->calls++; throw new RuntimeException('Injected notification failure'); }
    };
    $service = new SalesWorkflowService($pdo, null, $notifications);
    $saved = $service->checkout($cart, 1, 'cashier', 'cash', $atomic);
    $assert($notifications->calls === 2, 'Both notification failures are isolated');
    $assert($saved['sale_id'] !== $results[0]['sale_id'], 'A new attempt has a new sale');
    $assert($service->recoverAttempt($atomic['checkout_attempt'], 1, 'cashier') === $saved, 'Post-commit failure still returns and recovers success');
    $assert($service->checkout($cart, 1, 'cashier', 'cash', $atomic) === $saved && $notifications->calls === 2,
        'Replay after failed alerts returns the original sale without redelivery');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sale_receipt_details')->fetchColumn() === 2, 'One receipt per committed sale');
    $assert($pdo->query("SELECT change_qty FROM stock_movements WHERE reason='sale'")->fetchAll(PDO::FETCH_COLUMN) === [-2, -2],
        'One stock deduction per committed sale');
    $receipt = $receipts->fetchSale($saved['sale_id']);
    $assert(isset($receipt['receipt_items']), 'Saved customer receipt remains available');
    $assert($service->cancelAttempt($atomic['checkout_attempt'], 1, 'cashier') === $saved, 'Cancellation recovers an already committed sale instead');
    $cancelled = str_repeat('c', 32);
    $assert($service->cancelAttempt($cancelled, 1, 'cashier') === ['cancelled' => true], 'Unsuccessful checkout can be cancelled');
    $assert($service->cancelAttempt($cancelled, 1, 'cashier') === ['cancelled' => true], 'Cancellation is idempotent');
    $assert((int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action LIKE 'Cancelled unsuccessful checkout%'")->fetchColumn() === 1, 'Cancellation audit is recorded once');
    $assert($service->recoverAttempt($cancelled, 1, 'cashier') === ['cancelled' => true], 'Lost cancellation response is recoverable');
    $late = array_replace($atomic, ['checkout_attempt' => $cancelled]);
    try { $service->checkout($cart, 1, 'cashier', 'cash', $late); throw new LogicException('Late checkout succeeded'); }
    catch (DomainException $e) { $assert(str_contains($e->getMessage(), 'cancelled'), 'Late checkout cannot commit after cancellation'); }
    $assert($service->recoverAttempt($cancelled, 2, 'cashier') === null, 'Cancellation is Cashier scoped');
    try { $service->cancelAttempt(str_repeat('d', 32), 1, 'administrator'); throw new LogicException('Wrong workspace cancelled'); }
    catch (DomainException $e) { /* Active Cashier workspace required. */ }
    $pdo->exec('UPDATE cashier_shifts SET locked_at=CURRENT_TIMESTAMP WHERE shift_id=1');
    try { $service->cancelAttempt(str_repeat('d', 32), 1, 'cashier'); throw new LogicException('Locked register cancelled'); }
    catch (DomainException $e) { /* Own unlocked shift required. */ }
    $assert($service->recoverAttempt(str_repeat('d', 32), 1, 'cashier') === null, 'Refused cancellation writes nothing');
    $assert((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn() === 2, 'Cancellation creates no sale');
    echo "Checkout attempts integration: passed (concurrency, replay, lost response, scope, incompatible reuse, atomic rollback, notification failure, cancellation, late retry, audit, locked register)\n";
} catch (Throwable $e) { fwrite(STDERR, 'Checkout attempts integration failed: ' . $e->getMessage() . "\n"); $failed = true; }
finally {
    foreach ($workers as [$process, $pipes]) {
        foreach ($pipes as $pipe) { if (is_resource($pipe)) fclose($pipe); }
        if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    }
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if ($created) $server->exec("DROP DATABASE `{$database}`");
}
exit(isset($failed) ? 1 : 0);
