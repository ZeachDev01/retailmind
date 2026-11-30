<?php
// Exercise the real CLI with isolated Store data, time and the external HTTP boundary.
if (PHP_SAPI !== 'cli') exit(1);
$database = $argv[1] ?? '';
if (!preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/D', $database)) throw new RuntimeException('Disposable database required.');
require_once __DIR__ . '/../../bootstrap/app.php';
require_once __DIR__ . '/../../includes/functions.php';
$config = require __DIR__ . '/../../config/database.php';
$config['database'] = $database;
$pdo = App\Core\Database::connection($config);
$scenario = json_decode(file_get_contents($argv[3]), true, 512, JSON_THROW_ON_ERROR);
$_ENV['MAIL_MAILER'] = $scenario['mailer'] ?? 'brevo';
$clock = new class($argv[2], $scenario['clock_times'] ?? []) implements App\Attention\Clock {
    public function __construct(private string $time, private array $times) {}
    public function now(): DateTimeImmutable {
        $this->time = array_shift($this->times) ?? $this->time;
        return new DateTimeImmutable($this->time, new DateTimeZone('Asia/Manila'));
    }
};
$brevoTransport = static function (array $payload) use ($scenario, $pdo): array {
    file_put_contents($scenario['capture'], json_encode($payload) . "\n", FILE_APPEND | LOCK_EX);
    if (!empty($scenario['crash_after_capture'])) exit(7);
    if (isset($scenario['after_send_sql'])) $pdo->exec($scenario['after_send_sql']);
    if (isset($scenario['delay_ms'])) usleep($scenario['delay_ms'] * 1000);
    return $scenario['responses'][$payload['to'][0]['email']] ?? ['status' => 201, 'body' => '{"messageId":"fake-accepted"}'];
};
require __DIR__ . '/../../scripts/run_shift_reminders.php';
