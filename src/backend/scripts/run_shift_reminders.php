<?php
// Run once per minute, independently of daily maintenance. No browser/session required.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once dirname(__DIR__) . '/bootstrap/app.php';
require_once dirname(__DIR__) . '/includes/functions.php';
set_exception_handler(static function (Throwable $exception): void {
    error_log((string)$exception);
    fwrite(STDERR, 'Shift reminder evaluation failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
});
$pdo = App\Core\Database::connection();
$clock ??= new App\Attention\SystemClock();
echo json_encode((new App\Services\ShiftEmailReminder($pdo, $clock, $brevoTransport ?? null))->run(), JSON_THROW_ON_ERROR) . PHP_EOL;
