<?php
require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/support/notification_schema.php';
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, (string)$error . PHP_EOL); exit(1); });

use App\Services\FiscalPeriodClosingReminder;
use App\Services\ActionNeeded;
use App\Attention\Clock;

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE roles (role_id INTEGER PRIMARY KEY, role_name TEXT);
    INSERT INTO roles VALUES (1,'cashier'),(2,'inventory_manager'),(3,'admin'),(4,'super_admin');
    CREATE TABLE users (user_id INTEGER PRIMARY KEY, role_id INTEGER, status TEXT);
    INSERT INTO users VALUES (1,1,'active'),(2,1,'active'),(3,2,'active'),(4,3,'active'),(5,4,'active'),(6,1,'disabled');
    CREATE TABLE notifications (notification_id INTEGER PRIMARY KEY, user_id INTEGER, type TEXT, title TEXT,
        message TEXT, reference_id INTEGER, reference_type TEXT, created_at TEXT);
    CREATE TABLE fiscal_periods (period_id INTEGER PRIMARY KEY, period_name TEXT, start_date TEXT, end_date TEXT, status TEXT);
    INSERT INTO fiscal_periods VALUES (1,'Old period','2026-11-01','2026-11-27','open'),
        (2,'Next period','2026-11-28','2026-12-31','scheduled');
    CREATE TABLE cashier_shifts (shift_id INTEGER PRIMARY KEY, cashier_id INTEGER, status TEXT, opened_at TEXT, locked_at TEXT);
    INSERT INTO cashier_shifts VALUES (1,1,'open','2026-11-25 10:00:00',NULL),(2,2,'open','2026-11-25 11:00:00',NULL);
    CREATE TABLE gcash_service_sessions (session_id INTEGER PRIMARY KEY, cashier_id INTEGER, status TEXT, opened_at TEXT);
    INSERT INTO gcash_service_sessions VALUES (1,1,'open','2026-11-25 10:00:00');
    CREATE TABLE inventory_counts (count_id INTEGER PRIMARY KEY, status TEXT, counted_at TEXT);
    INSERT INTO inventory_counts VALUES (1,'pending','2026-11-25 10:00:00');
    CREATE TABLE attention_settings (setting_scope TEXT, setting_key TEXT, setting_value TEXT);
    CREATE TABLE inventory_adjustments (adjustment_id INTEGER, reason TEXT, reported_at TEXT, status TEXT);
    CREATE TABLE products (product_id INTEGER, product_name TEXT, sku TEXT, warning_lead_time_days INTEGER, supplier_pullout_eligible INTEGER);
    CREATE TABLE product_batches (batch_id INTEGER, product_id INTEGER, batch_number TEXT, expiration_date TEXT, remaining_quantity INTEGER);");
notification_test_schema($pdo);
$pdo->exec('INSERT INTO user_roles (user_id,role_id) VALUES (5,4),(5,2)');
$clock = new class implements Clock {
    public string $time = '2026-11-25 15:59:59 UTC';
    public function now(): DateTimeImmutable { return new DateTimeImmutable($this->time); }
};
$reminders = new FiscalPeriodClosingReminder($pdo, $clock);
$actionNeeded = new ActionNeeded($pdo, $clock);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$assert($reminders->synchronize(1, 'cashier') === [], 'No reminder before the Philippine day before period end');
$clock->time = '2026-11-25 16:00:00 UTC';
$own = $reminders->synchronize(1, 'cashier');
$assert(count($own) === 2, 'At Philippine midnight, own open shift and GCash session need closing');
$snapshot = $actionNeeded->current(1, 'cashier');
$assert($snapshot['count'] === 2 && count($snapshot['groups']['tomorrow']) === 2 && count($snapshot['reminders']) === 1,
    'Tomorrow both tasks appear in the list, while only GCash opens a popup');
$assert($actionNeeded->current(2, 'cashier')['count'] === 1 && $actionNeeded->current(5, 'admin')['count'] === 0
    && $actionNeeded->current(6, 'cashier')['count'] === 0, 'Action needed is scoped to the active assigned Workspace');
$assert(count($reminders->synchronize(2, 'cashier')) === 1, 'Cashier sees only own work');
$assert(count($reminders->synchronize(3, 'inventory_manager')) === 1, 'Inventory reviewer sees pending count');
$assert(count($reminders->synchronize(4, 'admin')) === 1, 'Administrator gets period oversight');
$pdo->exec("INSERT INTO inventory_counts VALUES (2,'pending','2026-11-25 10:00:00')");
$inventory = $actionNeeded->current(3, 'inventory_manager');
$assert($inventory['count'] === 2 && count($inventory['reminders']) === 2
    && $inventory['reminders'][0]['explanation'] === $inventory['reminders'][1]['explanation'],
    'Different count records remain distinct even with identical reminder wording');
$assert($actionNeeded->current(4, 'admin')['count'] === 1, 'Administrator reviews a Fiscal Period once across prerequisites');
$assert(count($reminders->synchronize(5, 'inventory_manager')) === 2, 'Secondary assigned inventory role is eligible');
$assert($reminders->synchronize(5, 'admin') === [], 'Unassigned workspace cannot access reminders');
$assert($reminders->synchronize(6, 'cashier') === [], 'Disabled user cannot receive reminders');
$assert($reminders->synchronize(1, 'super_admin') === [], 'No operational reminder in technical workspace');
$before = (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn();
$reminders->synchronize(1, 'cashier');
$assert((int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === $before, 'Repeated polls do not duplicate bell notices');
$assert((int)$pdo->query('SELECT SUM(email_pending) FROM notifications')->fetchColumn() === 0, 'Bell reminders never queue email');
$pdo->exec('UPDATE notifications SET is_read = 1 WHERE user_id = 1');
$assert(count($reminders->synchronize(1, 'cashier')) === 2, 'Reading does not resolve work or suppress daily popup');
$assert($actionNeeded->current(1, 'cashier')['count'] === 2, 'Acknowledgement leaves live work pending');
$clock->time = '2026-11-26 16:00:00 UTC';
$dueToday = $actionNeeded->current(1, 'cashier');
$shiftTask = array_column($dueToday['groups']['today'] ?? [], null, 'id')['fiscal-shift:1'] ?? [];
$shiftMessage = $shiftTask['message'] ?? '';
$assert(str_contains($shiftMessage, 'At the end of your shift') && str_contains($shiftMessage, 'while this fiscal period is open'),
    'The shift task explains when to close and when trading can continue on the last day');
$clock->time = '2026-11-27 14:59:59 UTC';
$assert($actionNeeded->current(2, 'cashier')['reminders'] === [], 'No shift popup at 10:59 PM Manila time');
$clock->time = '2026-11-27 15:00:00 UTC';
$cutoff = $actionNeeded->current(1, 'cashier')['reminders'];
$shiftPopup = array_column($cutoff, null, 'key')['cashier.fiscal-closing.1.shift.1'] ?? [];
$assert(count($cutoff) === 2 && ($shiftPopup['shift_cutoff'] ?? false)
    && $shiftPopup['title'] === 'Fiscal period ends within an hour'
    && str_contains($shiftPopup['explanation'], 'At the end of your shift'),
    'At 11:00 PM Manila time the cutoff popup joins the normal GCash reminder');
$pdo->exec("UPDATE cashier_shifts SET status = 'closed' WHERE shift_id = 2");
$closedShift = $actionNeeded->current(2, 'cashier');
$assert($closedShift['reminders'] === [] && $closedShift['count'] === 0,
    'A shift closed by the cutoff has no popup or pending task');
$pdo->exec("UPDATE cashier_shifts SET status = 'open' WHERE shift_id = 2");
$clock->time = '2026-11-27 16:00:00 UTC';
$afterMidnight = $actionNeeded->current(2, 'cashier')['reminders'][0] ?? [];
$assert(!isset($afterMidnight['shift_cutoff']) && ($afterMidnight['title'] ?? '') === 'Fiscal period has ended',
    'Midnight replaces the cutoff popup with the overdue reminder');
$clock->time = '2026-11-28 04:00:00 UTC';
$overdue = $reminders->synchronize(1, 'cashier');
$assert(count($overdue) === 2 && $overdue[0]->severity === 'critical', 'First return after end still warns about unfinished work');
$assert(str_contains($overdue[0]->explanation, '2026-11-27'), 'Reminder identifies period end date');
$assert(isset($actionNeeded->current(1, 'cashier')['groups']['overdue'])
    && isset($actionNeeded->current(4, 'admin')['groups']['blocked']), 'Overdue reconciliation and blocked period opening have distinct priorities');
$pdo->exec("UPDATE cashier_shifts SET status = 'closed' WHERE cashier_id = 1;
    UPDATE gcash_service_sessions SET status = 'closed';");
$blocked = $actionNeeded->current(1, 'cashier');
$assert($blocked['reminders'] === [] && $blocked['count'] === 1 && $blocked['groups']['blocked'][0]['owner'] === 'admin'
    && $blocked['groups']['blocked'][0]['destination'] === null, 'Completion clears own work and leaves the Administrator blocker in the count with no popup');
$assert((int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND resolved_at IS NULL AND attention_key NOT LIKE '%.blocked'")->fetchColumn() === 0,
    'Completed work resolves its notification history');
$assert(count($reminders->synchronize(2, 'cashier')) === 1, 'Another cashier remains responsible');
$pdo->exec("UPDATE fiscal_periods SET status = 'closed' WHERE period_id = 1");
$assert(count($reminders->synchronize(2, 'cashier')) === 1, 'Legacy unfinished work is still visible after period finalization');
$pdo->exec("UPDATE inventory_counts SET status = 'rejected'; UPDATE cashier_shifts SET status = 'closed';");
$assert($actionNeeded->current(3, 'inventory_manager')['reminders'] === [], 'Resolving counts clears inventory popup');
$assert($reminders->synchronize(4, 'admin') === [], 'Administrator reminder clears after all work completes');
$pdo->exec("UPDATE fiscal_periods SET status = 'open' WHERE period_id = 2");
$assert($actionNeeded->current(3, 'inventory_manager')['count'] === 0, 'Opening the successor clears the staff blocker');
$pdo->exec("INSERT INTO notifications (user_id,type,title,message,reference_id,reference_type,attention_key,attention_severity,workspace)
    VALUES (4,'attention','Stock Issue warning','Needs review',11,'stock_issue','store.inventory.warning.11','warning','admin'),
           (4,'attention','Stock Issue critical','Needs review',11,'stock_issue','store.inventory.critical.11','critical','admin'),
           (4,'attention','Another Stock Issue','Needs review',12,'stock_issue','store.inventory.warning.12','warning','admin');
    INSERT INTO attention_states (user_id,attention_key,is_active) VALUES
        (4,'store.inventory.warning.11',1),(4,'store.inventory.critical.11',1),(4,'store.inventory.warning.12',1);");
$reviews = $actionNeeded->current(4, 'admin');
$assert($reviews['count'] === 2 && array_keys($reviews['groups']) === ['review']
    && array_column($reviews['groups']['review'], 'title') === ['Stock Issue critical', 'Another Stock Issue'],
    'Equivalent alerts count once, with the most urgent first and no false blocker');
echo "Fiscal period closing reminders: passed\n";
