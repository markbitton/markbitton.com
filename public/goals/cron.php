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
// Redacted health report for the deploy log (public): no names, keys or full endpoints.
if (!empty($_GET['diag']) || in_array('--diag', $argv ?? [], true)) {
    $now = time();
    $users = [];
    foreach (gt_all('SELECT * FROM users WHERE active = 1') as $u) {
        $uid = (int)$u['id'];
        $subs = array_map(function ($s) use ($now) {
            return [
                'service' => parse_url($s['endpoint'], PHP_URL_HOST),
                'device' => substr($s['device'], 0, 40),
                'age_days' => round(($now - strtotime($s['created_at'])) / 86400, 1),
                'last_ok' => $s['last_ok'] ? round(($now - strtotime($s['last_ok'])) / 60) . ' min ago' : 'never',
                'fails' => (int)$s['fails'],
                'last_error' => $s['last_error'] ? substr(preg_replace('/[A-Za-z0-9_-]{30,}/', '…', $s['last_error']), 0, 160) : null,
            ];
        }, gt_all('SELECT * FROM push_subs WHERE user_id = ?', [$uid]));
        $withTimes = 0;
        foreach (gt_all('SELECT g.reminder, c.reminder AS cr, p.reminder AS pr FROM goals g JOIN categories c ON c.id = g.category_id LEFT JOIN categories p ON p.id = c.parent_id WHERE g.user_id = ? AND g.archived = 0 AND c.archived = 0', [$uid]) as $g) {
            if (gt_reminder_decode($g['reminder']) ?? gt_reminder_decode($g['cr']) ?? gt_reminder_decode($g['pr'])) $withTimes++;
        }
        $users[] = [
            'user' => $uid, 'tz' => $u['tz'], 'quiet' => $u['quiet_from'] . '-' . $u['quiet_to'],
            'goals' => (int)gt_val('SELECT COUNT(*) FROM goals WHERE user_id = ? AND archived = 0', [$uid]),
            'goals_with_checkin_times' => $withTimes,
            'checkins_today' => gt_all('SELECT status, COUNT(*) n FROM checkins WHERE user_id = ? AND day = ? GROUP BY status', [$uid, gt_now($u)->format('Y-m-d')]),
            'remind_last' => $u['remind_last'] ? round(($now - (int)$u['remind_last']) / 60) . ' min ago' : 'never',
            'devices' => $subs,
        ];
    }
    $last = (int)gt_meta('remind_last_run');
    echo json_encode(['cron_last_run' => $last ? round(($now - $last) / 60) . ' min ago' : 'never', 'php_curl' => function_exists('curl_init'), 'openssl' => OPENSSL_VERSION_TEXT, 'php' => PHP_VERSION, 'ai_icons' => ['find_key' => gt_ai_find_key(), 'key' => gt_ai_key() !== '', 'library' => is_file(__DIR__ . '/lib/vendor/autoload.php'), 'ready' => gt_ai_ready(), 'made_24h' => (int)gt_val('SELECT COUNT(*) FROM ai_uses WHERE at > ?', [time() - 86400])], 'users' => $users], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit;
}
try {
    $r = gt_run_reminders();
    echo date('c') . ' ' . json_encode($r) . "\n";
} catch (Throwable $e) {
    error_log('hero-goals cron: ' . $e->getMessage());
    http_response_code(500);
    echo "error\n";
}
