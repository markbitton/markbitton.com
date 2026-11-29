<?php
// Tests for Hero Goals: levels, periods, check-in times, streaks, and the
// Web Push encryption (decrypted again here the way a phone would).
$dir = sys_get_temp_dir() . '/hero-goals-test-' . getmypid();
@mkdir($dir, 0700, true);
putenv("GT_DATA_DIR=$dir");
require __DIR__ . '/../public/goals/lib/core.php';

$fails = 0;
function eq($name, $got, $want) {
    global $fails;
    if ($got === $want) { echo "ok   $name\n"; return; }
    $fails++;
    echo "FAIL $name: got " . json_encode($got) . ', want ' . json_encode($want) . "\n";
}

// Levels: 100, 300, 600, 1000 XP...
eq('level 0 xp', gt_level(0)['level'], 1);
eq('level 99 xp', gt_level(99)['level'], 1);
eq('level 100 xp', gt_level(100)['level'], 2);
eq('level 299 xp', gt_level(299)['level'], 2);
eq('level 300 xp', gt_level(300)['level'], 3);
eq('level 4500 xp', gt_level(4500)['level'], 10);
eq('level 4499 xp', gt_level(4499)['level'], 9);
eq('rank 1', gt_rank(['A', 'B', 'C'], 1)['now'], 'A');
eq('rank 3', gt_rank(['A', 'B', 'C'], 3)['now'], 'B');
eq('rank past the top', gt_rank(['A', 'B', 'C'], 7)['now'], 'C ★');

// Periods
$d = new DateTimeImmutable('2026-12-31 10:00', new DateTimeZone('America/Denver'));
eq('daily period', gt_period('daily', $d), '2026-12-31');
eq('weekly period (ISO)', gt_period('weekly', $d), '2026-W53');
eq('monthly period', gt_period('monthly', $d), '2026-12');
eq('annual period', gt_period('annual', $d), '2026');
eq('days-of-week on Thursday', gt_scheduled_on(['cadence' => 'days', 'days' => 1 << 4], $d), true);
eq('days-of-week not Friday', gt_scheduled_on(['cadence' => 'days', 'days' => 1 << 5], $d), false);

// Check-in times
$day = $d->setTime(0, 0);
$s = gt_slots(['mode' => 'every', 'every' => 3, 'from' => '09:00', 'to' => '18:00'], $day);
eq('every 3h from 9 to 6', array_map(function ($t) use ($d) { return (new DateTimeImmutable("@$t"))->setTimezone($d->getTimezone())->format('H:i'); }, $s), ['09:00', '12:00', '15:00', '18:00']);
eq('times', count(gt_slots(['mode' => 'times', 'times' => ['07:30', '19:00']], $day)), 2);
eq('off', gt_slots(['mode' => 'off'], $day), []);
eq('clean bad times', gt_reminder_clean(['mode' => 'times', 'times' => ['25:00', 'x']]), ['mode' => 'off']);
$u = ['quiet_from' => '22:00', 'quiet_to' => '07:00'];
eq('quiet at 23:00', gt_in_quiet($u, $d->setTime(23, 0)), true);
eq('quiet at 06:59', gt_in_quiet($u, $d->setTime(6, 59)), true);
eq('not quiet at 07:00', gt_in_quiet($u, $d->setTime(7, 0)), false);

// A person, a goal, streaks, XP and hero levels
gt_ensure_owner();
$user = gt_one('SELECT * FROM users WHERE id = 1');
eq('owner gets 7 main categories', (int)gt_val('SELECT COUNT(*) FROM categories WHERE user_id = 1 AND parent_id IS NULL'), 7);
eq('Connection has 3 sub-categories', (int)gt_val("SELECT COUNT(*) FROM categories c JOIN categories p ON p.id = c.parent_id WHERE p.name = 'Connection'"), 3);
eq('owner gets 7 heroes', (int)gt_val('SELECT COUNT(*) FROM heroes WHERE user_id = 1'), 7);
$hon = gt_hero_catalog()['honor'];
eq('Gladiator is the top Honor rank', end($hon['ranks']), 'General Maximus, the Gladiator');
eq('Female catalog swaps Indy for Lara', gt_hero_catalog_for('female')['indy']['name'], 'Lara Croft');
eq('Female catalog swaps Bond for Black Widow', gt_hero_catalog_for('female')['bond']['name'], 'Black Widow');
$phys = (int)gt_val("SELECT id FROM categories WHERE name = 'Physical'");
gt_exec('INSERT INTO goals (user_id, category_id, title, cadence, points, created_at) VALUES (1, ?, ?, ?, 10, ?)', [$phys, 'Run', 'daily', '2020-01-01']);
$gid = (int)db()->lastInsertId();
$now = gt_now($user);
foreach ([3, 2, 1] as $back) {
    $day = $now->modify("-$back days");
    gt_exec('INSERT INTO completions (user_id, goal_id, category_id, day, period, xp, created_at) VALUES (1, ?, ?, ?, ?, 10, 0)', [$gid, $phys, $day->format('Y-m-d'), $day->format('Y-m-d')]);
}
$g = gt_goal(1, $gid);
eq('streak of 3 (today not done yet)', gt_streak($g, $now), 3);
$r = gt_complete($user, $gid);
eq('streak bonus +30%', $r['xp'], 13);
eq('streak of 4', gt_streak($g, $now), 4);
$state = gt_state($user);
$indy = array_values(array_filter($state['heroes'], function ($h) { return $h['preset'] === 'indy'; }))[0];
eq('Indiana Jones gets 60% of Physical', $indy['xp'], (int)round(43 * 0.6));
eq('Physical powers Indy most', $indy['top_category'], $phys);

// Check-in answers
$a = gt_answer($user, ['goal_id' => $gid, 'answer' => 'later', 'hours' => 1]);
eq('later sets a follow-up', isset($a['followup_at']), true);

// Web Push: encrypt for a "phone" key, then decrypt with the phone's private key.
$ua = gt_p256_new();
$uaPub = gt_p256_raw($ua);
$auth = random_bytes(16);
$body = gt_push_encrypt('{"title":"Hi ✓"}', gt_b64u($uaPub), gt_b64u($auth));
$salt = substr($body, 0, 16);
$idlen = ord($body[20]);
$asPub = substr($body, 21, $idlen);
$ct = substr($body, 21 + $idlen);
$shared = str_pad(openssl_pkey_derive(openssl_pkey_get_public(gt_p256_pem($asPub)), $ua, 32), 32, "\0", STR_PAD_LEFT);
$ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
$cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
$nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
$pt = openssl_decrypt(substr($ct, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($ct, -16));
eq('push payload decrypts', $pt, "{\"title\":\"Hi ✓\"}\x02");
$jwt = explode(',', substr(gt_vapid_header('https://fcm.googleapis.com/fcm/send/x'), 8))[0];
[$h, $c, $sig] = explode('.', $jwt);
$raw = gt_b64u_dec($sig);
$der = function ($i) { $i = ltrim($i, "\0"); if (ord($i[0]) & 0x80) $i = "\0" . $i; return "\x02" . chr(strlen($i)) . $i; };
$seq = $der(substr($raw, 0, 32)) . $der(substr($raw, 32));
eq('VAPID JWT signature verifies', openssl_verify("$h.$c", "\x30" . chr(strlen($seq)) . $seq, gt_p256_pem(gt_b64u_dec(gt_vapid()['public'])), OPENSSL_ALGO_SHA256), 1);
eq('VAPID audience', json_decode(gt_b64u_dec($c), true)['aud'], 'https://fcm.googleapis.com');

array_map('unlink', glob("$dir/*"));
@rmdir($dir);
echo $fails ? "\n$fails failed\n" : "\nAll Hero Goals tests passed\n";
exit($fails ? 1 : 0);
