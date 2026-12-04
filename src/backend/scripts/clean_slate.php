<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../config/db.php';

if (!$pdo->query("SELECT 1 FROM users u JOIN roles r ON r.role_id = u.role_id
    WHERE u.user_id = 1 AND r.role_name = 'super_admin' AND u.status = 'active' AND u.password_hash <> ''")->fetchColumn()) {
    fwrite(STDERR, "Provision the Super Administrator before resetting the demo data.\n");
    exit(1);
}

echo "Starting clean slate reset...\n";

$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

$tablesToTruncate = [
    // Transactions & cashier/sales/refunds/GCash
    'cash_refund_items',
    'cash_refund_exception_access',
    'refund_receipt_details',
    'cash_refunds',
    'sale_reversal_items',
    'sale_reversals',
    'sale_item_batches',
    'sale_receipt_details',
    'sale_items',
    'sales',
    'held_sale_items',
    'held_sales',
    'checkout_attempts',
    'cash_drawer_movements',
    'cashier_shifts',
    'gcash_transactions',
    'gcash_funding_movements',
    'gcash_adjustments',
    'gcash_service_sessions',
    'barcode_scans',
    'barcode_pairings',

    // Products & Inventory
    'product_batches',
    'stock_issue_batches',
    'supplier_pullouts',
    'stock_movements',
    'stock_receiving',
    'stock_receiving_groups',
    'inventory_adjustment_revisions',
    'inventory_adjustments',
    'inventory_counts',
    'inventory_count_batches',
    'cycle_count_schedules',
    'purchase_history',
    'promotions',
    'scheduled_demand_drivers',
    'inventory',
    'products',
    'csv_import_logs',

    // Forecasting & ML runs
    'demand_forecasts',
    'forecast_decisions',
    'forecast_evaluations',
    'forecast_runs',
    'forecast_sales_imports',
    'ml_jobs',
    'ml_model_evaluations',
    'model_training_runs',
    'stock_predictions',

    // Logs & Notifications
    'activity_log',
    'attention_states',
    'notifications',
    'login_attempts',
    'password_reset_tokens',
    'backup_history',
    'backup_operations',
    'notification_preferences',
    'recovery_accounts',

    // Fiscal periods & calendar
    'fiscal_period_locks',
    'fiscal_periods',
    'store_calendar',
];

foreach ($tablesToTruncate as $table) {
    try {
        $pdo->exec("TRUNCATE TABLE `{$table}`");
        echo "Truncated {$table}\n";
    } catch (PDOException $e) {
        echo "Warning truncating {$table}: " . $e->getMessage() . "\n";
    }
}

// Re-seed open fiscal period for current testing
$pdo->prepare("INSERT INTO fiscal_periods (period_id, period_name, start_date, end_date, status, created_by, created_at) VALUES (1, 'FY2026', '2026-01-01', '2026-12-31', 'open', 1, NOW())")->execute();
echo "Created open fiscal period FY2026 (2026-01-01 to 2026-12-31)\n";

// Re-seed today's open store calendar
$pdo->prepare("INSERT INTO store_calendar (calendar_date, status, recorded_by, recorded_at) VALUES (CURDATE(), 'open', 1, NOW())")->execute();
echo "Initialized store calendar date as open\n";

// Reset store write gate
$pdo->exec("UPDATE store_write_gate SET paused_at = NULL, paused_by = NULL WHERE gate_key = 'store_writes'");
echo "Unpaused store write gate\n";

// Keep the existing Super Administrator credentials and role assignments.
$pdo->exec("DELETE FROM user_roles WHERE user_id <> 1");
$pdo->exec("DELETE FROM users WHERE user_id <> 1");
echo "Removed non-superadmin users\n";

$pdo->exec('UPDATE users SET session_version = session_version + 1 WHERE user_id = 1');

$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

// Clean session files
$sessionFiles = glob(__DIR__ . '/../storage/sessions/sess_*');
if ($sessionFiles) {
    foreach ($sessionFiles as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    echo "Purged " . count($sessionFiles) . " active session file(s)\n";
}

echo "Clean slate complete.\n";

