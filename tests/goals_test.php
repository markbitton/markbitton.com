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

// Sharing and teams
eq('Connection starts private', (int)gt_val("SELECT shared FROM categories WHERE user_id = 1 AND name = 'Connection'"), 0);
eq('Physical starts shared', (int)gt_val("SELECT shared FROM categories WHERE user_id = 1 AND name = 'Physical'"), 1);
gt_exec("INSERT INTO users (username, name, hash, created_at) VALUES ('kid', 'Kid', 'x', ?)", [date('c')]);
$kid = (int)db()->lastInsertId();
gt_setup_user($kid);
eq('not teammates yet', gt_teammates(1, $kid), false);
gt_exec("INSERT INTO teams (name, code, created_by, created_at) VALUES ('Fam', 'ABC234', 1, ?)", [date('c')]);
$tid = (int)db()->lastInsertId();
gt_exec('INSERT INTO team_members (team_id, user_id, joined_at) VALUES (?, 1, ?), (?, ?, ?)', [$tid, date('c'), $tid, $kid, date('c')]);
eq('teammates', gt_teammates($kid, 1), true);
$before = gt_shared_xp(1)['total'];
eq('shared XP counts Physical', $before > 0, true);
$view = gt_public_view(1);
eq('view hides Connection', in_array('Connection', array_column($view['categories'], 'name'), true), false);
eq('view shows Run goal', in_array('Run', array_column($view['goals'], 'title'), true), true);
gt_exec('UPDATE goals SET hidden = 1 WHERE id = ?', [$gid]);
$view = gt_public_view(1);
eq('hidden goal drops out', in_array('Run', array_column($view['goals'], 'title'), true), false);
eq('hidden goal XP drops out of team score', gt_shared_xp(1)['total'], 0);
gt_exec('UPDATE goals SET hidden = 0 WHERE id = ?', [$gid]);
gt_exec("UPDATE categories SET shared = 0 WHERE user_id = 1 AND name = 'Physical'");
eq('unshared category drops out', in_array('Physical', array_column(gt_public_view(1)['categories'], 'name'), true), false);
eq('heroes using private categories are hidden', in_array('indy', array_column(gt_public_view(1)['heroes'], 'preset'), true), false);
gt_exec("UPDATE categories SET shared = 1 WHERE user_id = 1 AND name = 'Physical'");
$t = gt_teams_for(1)[0];
eq('team score adds members', $t['total_xp'], $before);
eq('team has 2 members', count($t['members']), 2);

// Team goals: everyone's check-ins add up toward one target
gt_exec("INSERT INTO team_goals (team_id, title, cadence, target, created_by, created_at) VALUES (?, 'Family dinner', 'weekly', 3, 1, ?)", [$tid, date('c')]);
$tg = (int)db()->lastInsertId();
$tday = gt_now(gt_one('SELECT * FROM users WHERE id = 1'))->format('Y-m-d');
gt_exec('INSERT INTO team_goal_logs (team_goal_id, user_id, day, created_at) VALUES (?, 1, ?, ?), (?, 1, ?, ?), (?, ?, ?, ?)', [$tg, $tday, date('c'), $tg, $tday, date('c'), $tg, $kid, $tday, date('c')]);
$t2 = gt_teams_for(1)[0];
eq('team goal counts every member', [$t2['goals'][0]['count'], $t2['goals'][0]['done']], [3, true]);
eq('team goal shows who did what', array_column($t2['goals'][0]['by'], 'count'), [2, 1]);
eq('team goal check-ins add to the team score', $t2['total_xp'], $before + 3 * GT_TEAM_GOAL_XP);
eq('team goals show up for teammates on Today', count(gt_my_team_goals($kid)), 1);
gt_exec('INSERT INTO team_goal_logs (team_goal_id, user_id, day, created_at) VALUES (?, 1, ?, ?)', [$tg, '2000-01-03', date('c')]);
eq('old weeks do not count', gt_teams_for(1)[0]['goals'][0]['count'], 3);
gt_exec('UPDATE team_goals SET archived = 1 WHERE id = ?', [$tg]);
eq('removed team goal is gone', count(gt_teams_for(1)[0]['goals']), 0);

// Hero status: rises and falls with consistency over 90 days
gt_exec("INSERT INTO users (username, name, hash, tz, created_at) VALUES ('stat', 'Stat', 'x', 'America/Denver', ?)", [date('c')]);
$sid = (int)db()->lastInsertId();
gt_setup_user($sid);
$su = gt_one('SELECT * FROM users WHERE id = ?', [$sid]);
$snow = gt_now($su);
$sphys = (int)gt_val("SELECT id FROM categories WHERE user_id = ? AND name = 'Physical'", [$sid]);
gt_exec("INSERT INTO goals (user_id, category_id, title, cadence, points, created_at) VALUES (?, ?, 'Pushups', 'daily', 10, ?)", [$sid, $sphys, $snow->modify('-200 days')->format('Y-m-d')]);
$sg = (int)db()->lastInsertId();
$logDays = function ($from, $to, $every = 1) use ($sid, $sg, $sphys, $snow) {
    gt_exec('DELETE FROM completions WHERE goal_id = ?', [$sg]);
    for ($b = $from; $b >= $to; $b--) {
        if ($b % $every === 0) continue;
        $d = $snow->modify("-$b days")->format('Y-m-d');
        gt_exec('INSERT INTO completions (user_id, goal_id, category_id, day, period, xp, created_at) VALUES (?, ?, ?, ?, ?, 10, 0)', [$sid, $sg, $sphys, $d, $d]);
    }
};
$st = function () use ($sid, $snow, $sphys) { return gt_category_status($sid, $snow)[$sphys]['status']; };
$logDays(120, 1, 100000);
eq('every day for 3+ months = full status', $st(), 1.0);
$logDays(120, 1, 10);
eq('90% of days = full status', $st() >= 0.99, true);
$logDays(120, 1, 2);
eq('half the days = about 55%', round($st(), 1), 0.6);
$logDays(200, 91, 100000);
eq('nothing for the last 90 days = zero', $st(), 0.0);
$logDays(200, 46, 100000);
eq('nothing for 45 days = about half', round($st(), 1), 0.5);
gt_exec('DELETE FROM completions WHERE goal_id = ?', [$sg]);
gt_exec('UPDATE goals SET created_at = ? WHERE id = ?', [$snow->modify('-30 days')->format('Y-m-d'), $sg]);
$logDays(30, 1, 100000);
eq('a perfect month is about a third of the way', round($st(), 1), 0.4);
eq('levels run 1 to 10', [gt_status_level(0), gt_status_level(0.5), gt_status_level(0.999), gt_status_level(1)], [1, 5, 9, 10]);
$rk = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
eq('top rank only at full status', [gt_status_rank($rk, 0.99)['now'], gt_status_rank($rk, 1.0)['now'], gt_status_rank($rk, 0)['now']], ['G', 'H', 'A']);

// Editing past days and "do it later"
$su = gt_one('SELECT * FROM users WHERE id = ?', [$sid]);
$yday = $snow->modify('-1 day')->format('Y-m-d');
gt_set_day_count($su, $sg, $yday, 0);
eq('cleared a past day', (int)gt_val('SELECT COUNT(*) FROM completions WHERE goal_id = ? AND day = ?', [$sg, $yday]), 0);
gt_set_day_count($su, $sg, $yday, 2);
eq('logged a past day twice', (int)gt_val('SELECT COUNT(*) FROM completions WHERE goal_id = ? AND day = ?', [$sg, $yday]), 2);
$threw = false; try { gt_set_day_count($su, $sg, $snow->modify('+1 day')->format('Y-m-d'), 1); } catch (Throwable $e) { $threw = true; }
eq("can't log the future", $threw, true);
gt_exec('UPDATE goals SET later_until = ? WHERE id = ?', [$snow->modify('+3 days')->format('Y-m-d'), $sg]);
eq('later goal is off the check-in list', in_array($sg, array_column(gt_checkin_queue($su), 'goal_id'), true), false);
gt_exec('UPDATE goals SET later_until = NULL WHERE id = ?', [$sg]);
eq('week tally has 7 slots for a daily goal', gt_week_tally(gt_goal($sid, $sg), $snow)['slots'], 7);

// Heroes tuned to single goals
gt_exec('DELETE FROM completions WHERE user_id = ?', [$sid]);
gt_exec('UPDATE goals SET archived = 1 WHERE user_id = ? AND id != ?', [$sid, $sg]);
gt_exec("INSERT INTO goals (user_id, category_id, title, cadence, target, created_at) VALUES (?, ?, 'Cardio', 'daily', 1, ?)", [$sid, $sphys, $snow->modify('-120 days')->format('Y-m-d')]);
$cardio = (int)db()->lastInsertId();
gt_exec('UPDATE goals SET created_at = ? WHERE id = ?', [$snow->modify('-120 days')->format('Y-m-d'), $sg]);
$logDays(120, 1, 100000); // only the first goal (lifting) every day
$hulk = (int)gt_val('SELECT id FROM heroes WHERE user_id = ? ORDER BY id LIMIT 1', [$sid]);
$mixOf = function ($items) use ($sid, $hulk) {
    gt_exec('DELETE FROM hero_mix WHERE hero_id = ?', [$hulk]);
    gt_exec('DELETE FROM hero_mix_goals WHERE hero_id = ?', [$hulk]);
    foreach ($items as $it) {
        if (isset($it['goal_id'])) gt_exec('INSERT INTO hero_mix_goals (hero_id, goal_id, pct) VALUES (?, ?, ?)', [$hulk, $it['goal_id'], $it['pct']]);
        else gt_exec('INSERT INTO hero_mix (hero_id, category_id, pct) VALUES (?, ?, ?)', [$hulk, $it['category_id'], $it['pct']]);
    }
    $su = gt_one('SELECT * FROM users WHERE id = ?', [$sid]);
    foreach (gt_state($su)['heroes'] as $h) if ($h['id'] === $hulk) return $h;
};
eq('hero on the lifting goal alone is full', $mixOf([['goal_id' => $sg, 'pct' => 100]])['status'], 1.0);
eq('hero on the skipped goal alone is zero', $mixOf([['goal_id' => $cardio, 'pct' => 100]])['status'], 0.0);
$hh = $mixOf([['goal_id' => $sg, 'pct' => 80], ['goal_id' => $cardio, 'pct' => 20]]);
eq('80/20 lifting/cardio mix is about 80%', round($hh['status'], 2), 0.8);
eq('goal parts carry their title and status', [$hh['mix'][0]['title'] ?? null, $hh['mix'][0]['status'] ?? null], ['Pushups', 1.0]);

// AI icons: only plain drawing survives the cleaner.
$dirty = 'Sure! <svg viewBox="0 0 128 128" onload="x()"><script>x()</script><circle cx="64" cy="64" r="40" fill="url(#g)"/><rect x="1" y="1" width="9" height="9" fill="url(http://evil)"/><image href="http://evil/a.png"/><a href="javascript:x()"><path d="M0 0L9 9"/></a></svg> done';
$clean = gt_svg_clean($dirty);
eq('svg cleaner keeps the drawing', strpos((string)$clean, '<circle') !== false && strpos($clean, 'url(#g)') !== false, true);
eq('svg cleaner drops scripts, links and outside urls', preg_match('/script|onload|image|href|javascript|evil/i', (string)$clean), 0);
eq('svg cleaner rejects non-svg', gt_svg_clean('no drawing here'), null);
eq('category-only mix is about half', round($mixOf([['category_id' => $sphys, 'pct' => 100]])['status'], 1), 0.6);

array_map('unlink', glob("$dir/*"));
@rmdir($dir);
echo $fails ? "\n$fails failed\n" : "\nAll Hero Goals tests passed\n";
exit($fails ? 1 : 0);
