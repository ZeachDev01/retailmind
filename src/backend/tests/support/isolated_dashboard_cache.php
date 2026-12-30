<?php
// sys_temp_dir is startup-only. Run the test and its fixture commands in a private directory.
if (($argv[1] ?? '') !== '--isolated-cache') {
    $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rm-dashboard-' . bin2hex(random_bytes(8));
    if (!mkdir($temp, 0700)) throw new RuntimeException('Cannot isolate dashboard cache');
    try {
        $child = proc_open([PHP_BINARY, '-d', 'sys_temp_dir=' . $temp, $argv[0], '--isolated-cache', $temp],
            [STDIN, STDOUT, STDERR], $pipes);
        $status = proc_close($child);
    } finally {
        foreach (glob($temp . '/retailmind_*_dashboard_*.json') as $file) unlink($file);
        rmdir($temp);
    }
    exit($status);
}
if (($argv[2] ?? null) !== sys_get_temp_dir()) throw new RuntimeException('Dashboard cache is not isolated');
