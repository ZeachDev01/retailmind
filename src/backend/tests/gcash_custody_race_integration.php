<?php

if (PHP_SAPI !== 'cli' || getenv('RUN_DB_TESTS') !== '1') {
    exit("GCash custody races: skipped (RUN_DB_TESTS=1 required)\n");
}

require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../includes/functions.php';
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, (string)$exception);
    exit(1);
});

use App\Services\GCashTransactionService;
use App\Store\StoreBusyException;
use App\Store\StoreWriteGate;

$database = $argv[1] ?? '';
if (!preg_match('/\Aretailmind_theme_test_[a-f0-9]{12}\z/', $database)) {
    throw new RuntimeException('Disposable database required.');
}

$config = require __DIR__ . '/../config/database.php';
$dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4";
$worker = $argv[2] ?? null;
$pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$service = new GCashTransactionService($pdo, ['min_length' => 13, 'max_length' => 13]);
$handover = static fn() => $service->handoverSession(4, 5, 1000, 5000, 'Observed custody race');
$post = static function (string $kind, string $reference) use ($service): int {
    return match ($kind) {
        'cash-in' => $service->recordCashIn(4, [
            'principal' => 100, 'reference' => $reference, 'confirmed_cash' => true, 'confirmed_wallet' => true,
        ]),
        'funding' => $service->recordFundingMovement(4, 'cashier', [
            'movement_type' => 'replenishment', 'fund_type' => 'cash', 'direction' => 'in', 'amount' => 50,
            'source_destination' => 'Store safe', 'receipt_confirmed' => true,
        ]),
    };
};

if ($worker !== null) {
    try {
        $worker === 'handover' ? $handover() : $post($worker, $argv[3]);
        throw new RuntimeException('The competing action was not refused.');
    } catch (StoreBusyException $exception) {
        if ($pdo->inTransaction()) throw new RuntimeException('Refused action left a transaction open.');
        echo "busy\n";
        flush();
    }
    if (trim((string)fgets(STDIN)) !== 'retry') exit(1);

    try {
        $worker === 'handover' ? $handover() : $post($worker, $argv[3]);
        echo "accepted\n";
    } catch (DomainException $exception) {
        if ($exception->getCode() !== 409 || !str_contains($exception->getMessage(), 'Another Cashier currently has responsibility')) {
            throw $exception;
        }
        echo "custody-transferred\n";
    }
    exit;
}

$pdo->exec("INSERT INTO users (user_id, first_name, display_name, username, password_hash, role_id, must_change_password)
    VALUES (5, 'Incoming', 'Incoming Cashier', 'custody_test_incoming', 'unused', 4, 0)");
$pdo->exec('INSERT INTO user_roles (user_id, role_id, is_primary) VALUES (5, 4, 1)');
$pdo->exec("INSERT INTO registers (register_id, name) VALUES (2, 'Incoming register')");
$pdo->exec('INSERT INTO cashier_shifts (cashier_id, register_id, opening_cash) VALUES (5, 2, 200)');
$pdo->exec("INSERT INTO fiscal_periods (period_name, start_date, end_date, status, created_by)
    VALUES ('Custody test period', '2020-01-01', '2099-12-31', 'open', 1)");

foreach (['cash-in', 'funding'] as $index => $kind) {
    foreach ([true, false] as $postingWins) {
        $outgoingId = $service->openSession(4, 1000, 5000, '09171234567');
        $reference = '987654321000' . ($index * 2 + (int)$postingWins);
        StoreWriteGate::begin($pdo);
        $proc = proc_open([PHP_BINARY, __FILE__, $database, $postingWins ? 'handover' : $kind, $reference],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start custody race worker.');
        }
        try {
            if (trim((string)fgets($pipes[1])) !== 'busy') {
                throw new RuntimeException('The second connection did not contend for the Store write gate.');
            }
            $postingWins ? $post($kind, $reference) : $handover();
            fwrite($pipes[0], "retry\n");
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fclose($pipes[0]);
            $outcome = trim((string)stream_get_contents($pipes[1]));
            $error = trim((string)stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
        }
        if ($exit !== 0 || $outcome !== ($postingWins ? 'accepted' : 'custody-transferred')) {
            throw new RuntimeException("Wrong result for {$kind} versus handover: {$outcome} {$error}");
        }
        $outgoing = $service->getSession($outgoingId);
        $incoming = $service->getCurrentSession();
        $table = $kind === 'cash-in' ? 'gcash_transactions' : 'gcash_funding_movements';
        $actor = $kind === 'cash-in' ? 'responsible_user_id' : 'recorded_by';
        $rows = $pdo->prepare("SELECT session_id, {$actor} FROM {$table} WHERE session_id IN (?, ?)");
        $rows->execute([$outgoingId, $incoming['session_id']]);
        if ($rows->fetchAll(PDO::FETCH_NUM) !== ($postingWins ? [[$outgoingId, 4]] : [])) {
            throw new RuntimeException('Accepted postings must belong to the outgoing session only.');
        }
        $expected = $service->calculateSessionExpected($outgoingId);
        if ($expected['expected_service_cash'] !== ($postingWins ? ($kind === 'cash-in' ? 1110.0 : 1050.0) : 1000.0)
            || $expected['expected_wallet_balance'] !== ($postingWins && $kind === 'cash-in' ? 4900.0 : 5000.0)
            || (float)$outgoing['expected_wallet_balance'] !== $expected['expected_wallet_balance']
            || (float)$incoming['opening_wallet_balance'] !== 5000.0
            || (float)$outgoing['expected_service_cash'] !== $expected['expected_service_cash']
            || (float)$outgoing['closing_service_cash'] !== 1000.0
            || (float)$outgoing['cash_variance'] !== 1000.0 - $expected['expected_service_cash']
            || ($postingWins && (float)$outgoing['cash_variance'] >= 0)
            || (int)$incoming['cashier_id'] !== 5 || (float)$incoming['opening_service_cash'] !== 1000.0) {
            throw new RuntimeException('Handover must retain the actual count and reconcile accepted postings.');
        }
        $service->closeSession(5, 1000, 5000, 'Finish custody race case');
    }
}

$sessionId = $service->openSession(4, 1000, 100, '09171234567');
$second = new GCashTransactionService(new PDO($dsn, $config['username'], $config['password']));
$retry = static fn() => $second->recordCashIn(4, [
    'principal' => 100, 'reference' => '9876543210005', 'confirmed_cash' => true, 'confirmed_wallet' => true,
]);
StoreWriteGate::begin($pdo);
try {
    $retry();
    throw new RuntimeException('A concurrent Cash-In must be refused.');
} catch (StoreBusyException) {
    $post('cash-in', '9876543210004');
}
try {
    $retry();
    throw new RuntimeException('Retry must check the remaining wallet balance.');
} catch (DomainException $exception) {
    if (!str_contains($exception->getMessage(), 'Insufficient Store GCash wallet balance')) throw $exception;
}
$balances = $service->calculateSessionExpected($sessionId);
$activity = $pdo->prepare("SELECT COUNT(*) FROM gcash_transactions t JOIN activity_log a
    ON a.record_id=t.transaction_id AND a.action='GCash Cash-In completed' AND a.user_id=t.cashier_id
    WHERE t.session_id=? AND t.reference_number='9876543210004' AND t.responsible_user_id=4");
$activity->execute([$sessionId]);
if ($balances['expected_wallet_balance'] !== 0.0 || $balances['expected_service_cash'] !== 1110.0
    || (int)$activity->fetchColumn() !== 1) {
    throw new RuntimeException('Only the accepted Cash-In should affect balances and activity.');
}
$service->closeSession(4, 1110, 0, 'Finish wallet race case');

echo "GCash custody races: passed\n";
