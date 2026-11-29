<?php
// Sends due check-ins. The deploy adds a cPanel cron job that calls this
// every 10 minutes with a secret key: https://.../goals/cron.php?key=...
// It also runs from the command line: php cron.php
require __DIR__ . '/lib/core.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $f = gt_dir() . '/cron_key.txt';
    $key = is_file($f) ? trim((string)file_get_contents($f)) : '';
    if (strlen($key) < 20 || !hash_equals($key, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        exit("no\n");
    }
}
try {
    $r = gt_run_reminders();
    echo date('c') . ' ' . json_encode($r) . "\n";
} catch (Throwable $e) {
    error_log('hero-goals cron: ' . $e->getMessage());
    http_response_code(500);
    echo "error\n";
}
