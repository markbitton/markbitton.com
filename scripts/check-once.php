<?php
// Temporary read-only helper, uploaded for one request and then deleted.
require __DIR__ . '/lib/core.php';
$key = trim((string)@file_get_contents(gt_dir() . '/cron_key.txt'));
if (strlen($key) < 20 || !hash_equals($key, (string)($_POST['key'] ?? ''))) { http_response_code(403); exit("no\n"); }
$d = dirname(gt_dir()) . '/loan-center-data/';
if (!is_file($d . 'loans.sqlite')) exit("database not found\n");
$p = new PDO('sqlite:' . $d . 'loans.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$p->exec('PRAGMA query_only = 1');
$dom = function ($e) { return $e ? '@' . substr(strrchr($e, '@'), 1, 1) : 'none'; };
$ago = function ($t) { return $t ? (int)((time() - (is_numeric($t) ? $t : strtotime($t))) / 60) . 'm ago' : 'never'; };
foreach ($p->query('SELECT * FROM users') as $u) echo "user {$u['id']} owner={$u['is_owner']} role=" . ($u['role'] ?? '') . " active={$u['active']} email=" . $dom($u['email']) . ' password=' . ($u['hash'] ? 'set' : 'none') . ' last sign-in ' . $ago($u['last_login']) . "\n";
foreach ($p->query('SELECT * FROM tokens ORDER BY created_at DESC LIMIT 5') as $t) echo "token user {$t['user_id']} {$t['kind']} made " . $ago($t['created_at']) . ' used ' . $ago($t['used_at']) . "\n";
foreach ($p->query('SELECT * FROM borrowers') as $b) echo 'borrower ' . $dom($b['email']) . ' made ' . $ago($b['created_at']) . ' last sign-in ' . $ago($b['last_login']) . "\n";
foreach ($p->query('SELECT * FROM borrower_tokens ORDER BY created DESC LIMIT 5') as $t) echo 'borrower token ' . $dom($t['email']) . ' made ' . $ago($t['created']) . ' used ' . $ago($t['used_at']) . "\n";
foreach (['throttle.json', 'throttle-reset.json', 'throttle-borrower-login.json', 'throttle-borrower-mail.json'] as $f) { $j = json_decode((string)@file_get_contents($d . $f), true) ?: []; echo $f; foreach ($j['ip'] ?? [] as $r) if (time() - ($r['last'] ?? 0) < 100000) echo ' [n=' . $r['n'] . ' last ' . $ago($r['last']) . (($r['until'] ?? 0) > time() ? ' LOCKED' : '') . ']'; echo "\n"; }
