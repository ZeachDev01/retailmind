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
use App\Store\StoreWriteGate;

$database = $argv[1] ?? '';
if (!preg_match('/\Aretailmind_theme_test_[a-f0-9]{12}\z/', $database)) {
    throw new RuntimeException('Disposable database required.');
}

class ObservedCustodyConnection extends PDO
{
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        try {
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        } catch (PDOException $exception) {
            if ((int)($exception->errorInfo[1] ?? 0) === 1205 && str_contains($query, 'FROM store_write_gate')) {
                echo "contended\n";
                flush();
            }
            throw $exception;
        }
    }
}

$config = require __DIR__ . '/../config/database.php';
$dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$database};charset=utf8mb4";
$worker = $argv[2] ?? null;
$pdo = $worker === null
    ? new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
    : new ObservedCustodyConnection($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start custody race worker.');
        }
        try {
            if (trim((string)fgets($pipes[1])) !== 'contended') {
                throw new RuntimeException('The second connection did not contend for the Store write gate.');
            }
            $postingWins ? $post($kind, $reference) : $handover();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $outcome = trim((string)stream_get_contents($pipes[1]));
            $error = trim((string)stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
        }
        if ($exit !== 0 || !str_ends_with($outcome, $postingWins ? 'accepted' : 'custody-transferred')) {
            throw new RuntimeException("Wrong result for {$kind} versus handover: {$outcome} {$error}");
        }
        $outgoing = $service->getSession($outgoingId);
        $incoming = $service->getCurrentSession();
        $table = $kind === 'cash-in' ? 'gcash_transactions' : 'gcash_funding_movements';
        $rows = $pdo->prepare("SELECT session_id FROM {$table} WHERE session_id IN (?, ?) ORDER BY session_id");
        $rows->execute([$outgoingId, $incoming['session_id']]);
        if (array_map('intval', $rows->fetchAll(PDO::FETCH_COLUMN)) !== ($postingWins ? [$outgoingId] : [])) {
            throw new RuntimeException('Accepted postings must belong to the outgoing session only.');
        }
        $expected = $service->calculateSessionExpected($outgoingId);
        if ((float)$outgoing['expected_service_cash'] !== $expected['expected_service_cash']
            || (float)$outgoing['closing_service_cash'] !== 1000.0
            || (float)$outgoing['cash_variance'] !== 1000.0 - $expected['expected_service_cash']
            || ($postingWins && (float)$outgoing['cash_variance'] >= 0)
            || (int)$incoming['cashier_id'] !== 5 || (float)$incoming['opening_service_cash'] !== 1000.0) {
            throw new RuntimeException('Handover must retain the actual count and reconcile accepted postings.');
        }
        $service->closeSession(5, 1000, 5000, 'Finish custody race case');
    }
}

echo "GCash custody races: passed\n";
