<?php
require __DIR__ . '/theme_fixture.php';
if ($argv[1] !== 'create') exit;
require_once __DIR__ . '/../../includes/functions.php';
$pdo->exec("INSERT INTO fiscal_periods (period_name, start_date, end_date, status, created_by)
    VALUES ('GCash fixture period', '2020-01-01', '2099-12-31', 'open', 1)");
$service = new App\Services\GCashTransactionService($pdo, require __DIR__ . '/../../config/gcash.php');
$service->openSession(4, 1000, 5000, '09171234567');
$service->recordCashIn(4, [
    'principal' => 1000, 'reference' => '0000000000101',
    'confirmed_cash' => true, 'confirmed_wallet' => true,
]);
$service->closeSession(4, 2000, 4000, 'Test closing cash count differs from expected by ten pesos');
$service->openSession(4, 2000, 4000, '09171234567');
$service->recordFundingMovement(4, 'cashier', [
    'movement_type' => 'replenishment', 'fund_type' => 'cash', 'direction' => 'in', 'amount' => 100,
    'source_destination' => 'Store safe', 'receipt_confirmed' => true,
    'approver_username' => 'theme_admin', 'approver_password' => 'ThemeTest@2026',
]);
$service->recordFundingMovement(1, 'admin', [
    'movement_type' => 'replenishment', 'fund_type' => 'wallet', 'direction' => 'in', 'amount' => 250,
    'evidence_reference' => 'WALLET-REF-250', 'receipt_confirmed' => true,
]);
if (($argv[3] ?? '') === 'with-cash-payout') {
    $service->recordCashOut(4, [
        'principal' => 2000, 'reference' => '0000000000102', 'fee_method' => 'Fee in cash',
        'confirmed_cash' => true, 'confirmed_wallet' => true,
    ]);
}
$service->recordCashIn(4, [
    'principal' => 500, 'outcome' => 'Needs checking',
    'confirmed_cash' => true, 'confirmed_wallet' => false,
    'notes' => 'Customer paid cash; wallet transfer requires checking in the GCash app.',
]);
