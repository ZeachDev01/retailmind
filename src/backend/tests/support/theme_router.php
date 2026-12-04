<?php
if (PHP_SAPI !== 'cli-server') { http_response_code(403); exit; }
$database = getenv('RM_THEME_TEST_DATABASE');
if (!is_string($database) || !preg_match('/^retailmind_theme_test_[a-f0-9]{12}$/', $database)) throw new RuntimeException('Disposable database required.');
// Real application routes; only a disposable database is permitted.
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/recovery/status') $path = '/components/backup/backup_status.php';
$file = realpath(__DIR__ . '/../../../frontend' . ($path === '/' ? '/index.php' : $path));
$root = realpath(__DIR__ . '/../../../frontend');
if (!$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) { http_response_code(404); exit; }
if (!str_ends_with($file, '.php')) return false;
$_SERVER['SCRIPT_FILENAME'] = $file;
require_once __DIR__ . '/../../bootstrap/app.php';
if ($clockFile = getenv('RM_SHIFT_TEST_CLOCK')) {
    $shiftReminderClock = new class($clockFile) implements \App\Attention\Clock {
        public function __construct(private string $file) {}
        public function now(): DateTimeImmutable {
            return new DateTimeImmutable(trim(file_get_contents($this->file)), new DateTimeZone('Asia/Manila'));
        }
    };
}
$_ENV['DB_NAME'] = $_SERVER['DB_NAME'] = $database;
$_ENV['APP_ENV'] = 'development'; // Includes the existing development-only forecast view.
if (($failureFile = getenv('RM_GCASH_OVERVIEW_FAILURE_FILE'))
    && in_array(basename($file), ['gcash_overview.php', 'gcash_overview_fragments.php'], true)) {
    require_once __DIR__ . '/../../includes/auth.php';
    $failure = match (trim(file_get_contents($failureFile))) {
        'custody' => "WHERE s.status = 'open'",
        'closing' => 's.cash_variance != 0 OR s.wallet_variance != 0',
        'unresolved' => "WHERE t.verification_status = 'Needs checking'",
        'activity' => "AS completed_exchange_count,",
        default => null,
    };
    if ($failure !== null) {
        class FailingGCashOverviewStatement extends PDOStatement
        {
            protected function __construct(private string $failure) {}

            public function execute(?array $params = null): bool
            {
                if (str_contains($this->queryString, $this->failure)) {
                    throw new RuntimeException('Simulated GCash Overview read failure.');
                }
                return parent::execute($params);
            }
        }
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FailingGCashOverviewStatement::class, [$failure]]);
    }
}
if (getenv('RM_TEST_PRODUCT_CATALOG') === '1') {
    $openFoodFactsRequest = require __DIR__ . '/open_food_facts_fixture.php';
    $imageFixtureState = getenv('RM_TEST_PRODUCT_PHOTO_STATE');
    $testStorage = getenv('BACKUP_STORAGE_PATH');
    if (!$testStorage) throw new RuntimeException('Disposable storage required for catalog fixtures.');
    $GLOBALS['app']['storage_path'] = $testStorage . '/app-storage';
    $openFoodFactsImageRequest = static function (string $url) use ($imageFixtureState): array {
        if (!preg_match('~^https://images\.openfoodfacts\.org/images/products/(?:001/234/567/8905|[0-9]{8})/front_en\.4\.400\.jpg$~D', $url)) {
            throw new RuntimeException('Unexpected Open Food Facts image request.');
        }
        $outcome = $imageFixtureState ? trim(file_get_contents($imageFixtureState)) : 'ok';
        return match ($outcome) {
            'missing' => [503, 'Unavailable'],
            'invalid' => [200, '<html>Not a photo</html>'],
            'large' => [200, str_repeat('x', 5 * 1024 * 1024 + 1)],
            default => [200, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')],
        };
    };
}
require $file;
