<?php
// Run from the worktree root with a unique PHP sys_temp_dir for dashboard caches.
if (PHP_SAPI !== 'cli' || getenv('RUN_DB_TESTS') !== '1') exit(1);
use App\Dashboard\StoreOperationsDashboardWorkspace;
use App\Forecasting\ForecastSetupStatus;
require 'src/backend/bootstrap/app.php';
require 'src/backend/app/Services/NotificationService.php';
set_exception_handler(static function (Throwable $e) {fwrite(STDERR, (string)$e); exit(1);});
$config = require 'src/backend/config/database.php';
foreach ([1,2000] as $size) {
    $db = 'retailmind_theme_test_' . bin2hex(random_bytes(6));
    $fixture = static function (string $action) use ($db,$size) {
        exec(escapeshellarg(PHP_BINARY) . ' -d sys_temp_dir=' . escapeshellarg(sys_get_temp_dir()) . " src/backend/tests/support/theme_fixture.php $action $db $size", $out, $status);
        if ($status !== 0) throw new RuntimeException("Fixture failed: $action");
    };
    try {
        $fixture('create');
        $fixture('concurrent_catalog');
        $pdo = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$db};charset=utf8mb4",
            $config['username'], $config['password'], [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        $_SESSION = ['user_id'=>1,'role'=>'admin'];
        $dashboard = new StoreOperationsDashboardWorkspace($pdo, new App\Attention\SystemClock(), new App\Authorization\RoleCapabilityPolicy());
        $count = static fn() => (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $samples = [];
        $measure = static function (string $name, callable $fn) use ($count,&$samples) {
            $before=$count();
            $start=hrtime(true);
            $result=$fn();
            $samples[$name]['ms'][]=round((hrtime(true)-$start)/1e6,2);
            $samples[$name]['selects'][]=$count()-$before;
            return $result;
        };
        $rounds = (int)(getenv('PERFORMANCE_ROUNDS') ?: 20);
        for ($i=0;$i<$rounds;$i++) {
            StoreOperationsDashboardWorkspace::invalidateCache();
            $setup=$measure('forecast',fn()=>ForecastSetupStatus::snapshot($pdo));
            if ($setup['total_products'] !== $size || $setup['state'] !== 'collecting') throw new RuntimeException('Unexpected eligibility');
            StoreOperationsDashboardWorkspace::invalidateCache();
            $fresh=$measure('fresh',fn()=>$dashboard->load('admin'));
            $cached=$measure('repeat',fn()=>$dashboard->load('admin'));
            if ($fresh['state']==='error' || $fresh['attention']!=$cached['attention'] || $fresh['exceptions']!=$cached['exceptions']) throw new RuntimeException('Inconsistent dashboard');
        }
        $fixture('concurrent_sale');
        for ($i=0;$i<$rounds;$i++) {
            $measure('notifications',static function () use ($pdo) {
                $service = new NotificationService($pdo);
                $service->checkAndNotifyLowStock();
                $service->checkAndNotifyExpiringStock();
            });
        }
        echo json_encode(['size'=>$size,'samples'=>$samples],JSON_THROW_ON_ERROR),"\n";
    } finally {
        $fixture('cleanup');
    }
}
