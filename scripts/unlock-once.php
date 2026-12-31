<?php
// Temporary helper, uploaded for one request and then deleted.
require __DIR__ . '/lib/core.php';
$key = trim((string)@file_get_contents(gt_dir() . '/cron_key.txt'));
if (strlen($key) < 20 || !hash_equals($key, (string)($_POST['key'] ?? ''))) { http_response_code(403); exit("no\n"); }
$now = time();
$locked = function () use ($now) { return gt_all('SELECT ip, COUNT(*) AS n, MAX(at) AS last FROM attempts WHERE at > ? GROUP BY ip HAVING COUNT(*) >= 5', [$now - 900]); };
$l = $locked();
echo 'locked addresses: ', count($l), '; misses in the last hour, everyone: ', (int)gt_val('SELECT COUNT(*) FROM attempts WHERE at > ?', [$now - 3600]), "\n";
if (count($l) !== 1) exit("nothing changed\n");
echo 'last miss ', (int)(($now - $l[0]['last']) / 60), " min ago\n";
gt_exec('DELETE FROM attempts WHERE ip = ?', [$l[0]['ip']]);
echo 'locked addresses now: ', count($locked()), "\n";
