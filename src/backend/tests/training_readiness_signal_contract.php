<?php
// Contract for the Training Readiness notification decision:
//
// Zero eligible Products stays quiet. Eligible Products produce a ready announcement.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../bootstrap/app.php';
require_once __DIR__ . '/../app/Forecasting/TrainingReadinessSignal.php';

use App\Forecasting\TrainingReadinessSignal;

$failures = [];
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
        fwrite(STDERR, "  fail - {$message}\n");
    } else {
        echo "  ok - {$message}\n";
    }
};

$assert(TrainingReadinessSignal::signal(0) === null, 'No eligible Product produces no training readiness notification');

$ready = TrainingReadinessSignal::signal(1);
$assert($ready['key'] === 'ready', 'First eligible Product produces the ready signal');
$assert($ready['severity'] === 'info', 'Ready announcement is informational');
$assert($ready['count'] === 1, 'Ready signal counts eligible Products');
$assert(str_contains($ready['message'], '1 Product now meets'), 'Ready message handles the singular case');

$readyMany = TrainingReadinessSignal::signal(2);
$assert(str_contains($readyMany['message'], '2 Products now meet'), 'Ready message handles the plural case');

if ($failures) {
    fwrite(STDERR, "\nTraining readiness signal contract failed (" . count($failures) . " errors):\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "\nTraining readiness signal contract: passed\n";
