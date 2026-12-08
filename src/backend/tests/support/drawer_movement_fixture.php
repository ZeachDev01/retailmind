<?php
function retailmind_theme_head(): void {}
// Render the production form with synthetic data; no Store connection or writes.
require_once __DIR__ . '/../../bootstrap/app.php';
function app_url(string $path): string { return '/' . $path; }
function generate_csrf_token(): string { return 'fixture-csrf'; }
function format_display_datetime(string $value): string { return $value; }
$_GET['tab'] = $argv[2] ?? (in_array($argv[1] ?? '', ['record', 'current', 'close', 'recent'], true) ? $argv[1] : ($_GET['tab'] ?? ''));
$_GET['return_tab'] = $argv[3] ?? ($_GET['return_tab'] ?? '');
$isCashier = true;
$actorRole = 'cashier';
$actorId = $targetCashierId = 1;
$message = $error = '';
$ownRegisterLocked = false;
$countPreview = $closedSummary = null;
$openShift = ['shift_id'=>20, 'register_name'=>'Fixture Till', 'opened_at'=>'2026-10-01 08:00:00'];
if (($argv[1] ?? '') === '--opened') {
    $shiftId = $openShift['shift_id'];
    $message = "Shift #{$shiftId} opened on Fixture Till.";
}
$summary = ['opening_cash'=>50, 'sale_count'=>1, 'refund_count'=>0, 'cash_sales'=>50, 'cash_in'=>100, 'safe_drop'=>50, 'calculated_expected_cash'=>150];
if (($argv[1] ?? '') === '--refund') {
    $summary = ['opening_cash'=>0, 'sale_count'=>1, 'refund_count'=>2, 'cash_sales'=>71, 'cash_in'=>100, 'cash_refunds'=>60, 'ewallet_refunds'=>25, 'calculated_expected_cash'=>111];
}
if (($argv[1] ?? '') === '--shortage') {
    $countPreview = ['cash_variance' => -20, 'expected_cash' => 150, 'counted_cash' => 130,
        'variance_threshold' => 100, 'variance_review_required' => false];
    $pendingCount = ['denominations' => ['bill_100' => 1, 'bill_20' => 1, 'coin_10' => 1]];
}
$movementToken = 'fixture-movement';
$movements = $unresolvedHeldSales = $recent = $availableRegisters = [];
$movements = [
    ['created_at'=>'2026-11-12 09:00:00', 'movement_type'=>'cash_in', 'amount'=>100, 'reason'=>'additional_float', 'note'=>'From: Owner <cash box>', 'full_name'=>'Fixture Cashier'],
    ['created_at'=>'2026-11-12 10:00:00', 'movement_type'=>'safe_drop', 'amount'=>50, 'reason'=>'excess_cash', 'note'=>'To: Store safe', 'full_name'=>'Fixture Cashier'],
];
if (($argv[1] ?? '') === '--refund') $movements = [$movements[0]];
if (($argv[1] ?? '') === '--empty') {
    $summary = App\Services\ShiftReconciliationCalculator::defaultSummary();
    $movements = [];
}
if (($argv[1] ?? '') === '--history') {
    $recent = array_fill(0, 23, $openShift + [
        'full_name' => 'Fixture Cashier', 'closed_at' => null, 'status' => 'open',
        'expected_cash' => null, 'actual_cash' => null, 'cash_variance' => null,
    ]);
}
$path = __DIR__ . '/../../../frontend/components/cashier/shifts.php';
$source = file_get_contents($path);
$source = substr($source, strpos($source, '<!DOCTYPE html>'));
$source = str_replace("<?php include __DIR__ . '/../sidebar.php'; ?>", '', $source);
$source = str_replace('__DIR__', var_export(dirname($path), true), $source);
$source = str_replace('CashierShiftService::', '\\App\\Services\\CashierShiftService::', $source);
$source = str_replace('CashDenominationCounter::', '\\App\\Services\\CashDenominationCounter::', $source);
eval('?>' . $source);
