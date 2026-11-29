<?php
// Goals, periods, XP, levels, hero meters and the check-in schedule.

const GT_CADENCES = ['daily', 'days', 'weekly', 'monthly', 'annual'];
const GT_DEFAULT_POINTS = ['daily' => 10, 'days' => 15, 'weekly' => 30, 'monthly' => 80, 'annual' => 300];

function gt_default_reminder() { return ['mode' => 'times', 'times' => ['19:00']]; }

function gt_tz($u) {
    try { return new DateTimeZone($u['tz'] ?: GT_DEFAULT_TZ); } catch (Exception $e) { return new DateTimeZone(GT_DEFAULT_TZ); }
}
function gt_now($u, $ts = null) {
    return (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(gt_tz($u));
}

function gt_period($cadence, DateTimeImmutable $d) {
    switch ($cadence) {
        case 'weekly': return $d->format('o-\WW');
        case 'monthly': return $d->format('Y-m');
        case 'annual': return $d->format('Y');
        default: return $d->format('Y-m-d');
    }
}
function gt_prev_period($cadence, DateTimeImmutable $d) {
    switch ($cadence) {
        case 'weekly': return $d->modify('-7 days');
        case 'monthly': return $d->modify('first day of last month');
        case 'annual': return $d->modify('first day of january last year');
        default: return $d->modify('-1 day');
    }
}
function gt_scheduled_on($g, DateTimeImmutable $d) {
    if ($g['cadence'] !== 'days') return true;
    return ((int)$g['days'] & (1 << (int)$d->format('w'))) !== 0;
}
function gt_period_label($g) {
    $t = (int)$g['target'];
    switch ($g['cadence']) {
        case 'daily': return $t > 1 ? "{$t}× a day" : 'Every day';
        case 'days':
            $names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            $on = [];
            foreach ($names as $i => $n) if ((int)$g['days'] & (1 << $i)) $on[] = $n;
            $txt = count($on) === 7 ? 'Every day' : implode(' · ', $on);
            return $t > 1 ? "{$t}× · $txt" : $txt;
        case 'weekly': return $t > 1 ? "{$t}× a week" : 'Weekly';
        case 'monthly': return $t > 1 ? "{$t}× a month" : 'Monthly';
        case 'annual': return $t > 1 ? "{$t}× a year" : 'This year';
    }
    return '';
}
// How much XP a goal is worth in a typical week, for the "charge" gauges.
function gt_expected_week_xp($g) {
    $p = (int)$g['points'];
    $t = max(1, (int)$g['target']);
    switch ($g['cadence']) {
        case 'daily': return 7 * $t * $p;
        case 'days':
            $n = 0;
            for ($i = 0; $i < 7; $i++) if ((int)$g['days'] & (1 << $i)) $n++;
            return $n * $t * $p;
        case 'weekly': return $t * $p;
        case 'monthly': return $t * $p * 7 / 30.4;
        case 'annual': return $t * $p * 7 / 365;
    }
    return 0;
}

function gt_count_in_period($g, $period) {
    return (int)gt_val('SELECT COUNT(*) FROM completions WHERE goal_id = ? AND period = ?', [$g['id'], $period]);
}

// Completed periods in a row, counting back from the current one (the
// current period counts if it's done, but an unfinished one doesn't break it).
function gt_streak($g, DateTimeImmutable $now) {
    $counts = [];
    foreach (gt_all('SELECT period, COUNT(*) n FROM completions WHERE goal_id = ? GROUP BY period', [$g['id']]) as $r) $counts[$r['period']] = (int)$r['n'];
    $target = max(1, (int)$g['target']);
    $d = $now;
    $streak = 0;
    $first = true;
    $createdP = gt_period($g['cadence'], new DateTimeImmutable(substr((string)$g['created_at'], 0, 10) ?: 'now', $now->getTimezone()));
    for ($i = 0; $i < 800; $i++) {
        if ($g['cadence'] === 'days' && !gt_scheduled_on($g, $d)) { $d = $d->modify('-1 day'); continue; }
        $p = gt_period($g['cadence'], $d);
        if ($p < $createdP) break;
        $done = ($counts[$p] ?? 0) >= $target;
        if ($done) $streak++;
        elseif (!$first) break;
        $first = false;
        $d = gt_prev_period($g['cadence'], $d);
    }
    return $streak;
}

// Levels: level n starts at 50·n·(n-1) XP (100, 300, 600, 1000, ...).
function gt_level($xp) {
    $xp = max(0, $xp);
    $n = (int)floor((1 + sqrt(1 + $xp / 12.5)) / 2);
    $n = max(1, $n);
    while (50 * ($n + 1) * $n <= $xp) $n++;
    while ($n > 1 && 50 * $n * ($n - 1) > $xp) $n--;
    return ['level' => $n, 'floor' => 50 * $n * ($n - 1), 'next' => 50 * ($n + 1) * $n];
}
function gt_rank($ranks, $level) {
    $i = intdiv(max(1, $level) - 1, 2);
    $n = count($ranks);
    if (!$n) return ['now' => "Level $level", 'next' => null];
    if ($i < $n - 1) return ['now' => $ranks[$i], 'next' => $ranks[$i + 1], 'next_level' => ($i + 1) * 2 + 1];
    $stars = $i - ($n - 1);
    return ['now' => $ranks[$n - 1] . ($stars ? ' ' . str_repeat('★', min($stars, 5)) : ''), 'next' => $ranks[$n - 1] . ' ' . str_repeat('★', min($stars + 1, 5)), 'next_level' => ($i + 1) * 2 + 1];
}

function gt_goal($uid, $gid) {
    $g = gt_one('SELECT * FROM goals WHERE id = ? AND user_id = ?', [(int)$gid, $uid]);
    if (!$g) gt_fail('That goal is gone.', 404);
    return $g;
}

// Sub-categories count toward their parent: add each child's numbers to it.
function gt_parents($uid) {
    $p = [];
    foreach (gt_all('SELECT id, parent_id FROM categories WHERE user_id = ? AND parent_id IS NOT NULL', [$uid]) as $r) $p[(int)$r['id']] = (int)$r['parent_id'];
    return $p;
}
function gt_rollup(array $map, array $parents) {
    $out = $map;
    foreach ($parents as $child => $parent) {
        if (isset($map[$child])) $out[$parent] = ($out[$parent] ?? 0) + $map[$child];
    }
    return $out;
}

// Hero meters for a person: XP and levels, so we can tell when one levels up.
function gt_hero_levels($uid) {
    $u = gt_one('SELECT * FROM users WHERE id = ?', [$uid]);
    $cs = gt_category_status($uid, gt_now($u));
    $out = [];
    $mixes = gt_hero_mixes($uid);
    foreach (gt_all('SELECT h.id FROM heroes h WHERE h.user_id = ? AND h.archived = 0', [$uid]) as $h) {
        $out[(int)$h['id']] = gt_status_level(gt_hero_status($mixes[(int)$h['id']] ?? [], $cs));
    }
    return $out;
}

function gt_complete($u, $gid, $source = 'app') {
    $g = gt_goal($u['id'], $gid);
    $now = gt_now($u);
    $period = gt_period($g['cadence'], $now);
    $before = gt_hero_levels($u['id']);
    $streak = gt_streak($g, $now);
    $count = gt_count_in_period($g, $period);
    // Streak bonus: +10% per period in a row, up to +50%.
    $bonus = min(5, $count >= (int)$g['target'] ? 0 : $streak);
    $xp = (int)round($g['points'] * (1 + 0.1 * $bonus));
    gt_exec('INSERT INTO completions (user_id, goal_id, category_id, day, period, xp, created_at) VALUES (?,?,?,?,?,?,?)',
        [$u['id'], $g['id'], $g['category_id'], $now->format('Y-m-d'), $period, $xp, time()]);
    // Anything still waiting on this goal today is answered.
    gt_exec("UPDATE checkins SET status = 'done', answered_at = ? WHERE goal_id = ? AND day = ? AND status IN ('pending','now','later')", [time(), $g['id'], $now->format('Y-m-d')]);
    $after = gt_hero_levels($u['id']);
    $ups = [];
    foreach ($after as $hid => $lvl) if ($lvl > ($before[$hid] ?? 1)) $ups[] = $hid;
    return ['xp' => $xp, 'bonus' => $bonus * 10, 'level_ups' => $ups];
}

function gt_is_later($g, DateTimeImmutable $now) {
    return !empty($g['later_until']) && $g['later_until'] > $now->format('Y-m-d');
}

// Days this week (Mon-Sun) a day-based goal was fully done, out of the days it's on.
function gt_week_tally($g, DateTimeImmutable $now) {
    $start = $now->setISODate((int)$now->format('o'), (int)$now->format('W'), 1);
    $target = max(1, (int)$g['target']);
    $done = []; $slots = 0; $hit = 0;
    foreach (gt_all('SELECT day, COUNT(*) n FROM completions WHERE goal_id = ? AND day >= ? GROUP BY day', [$g['id'], $start->format('Y-m-d')]) as $r) $done[$r['day']] = (int)$r['n'];
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $d = $start->modify("+$i days");
        $on = gt_scheduled_on($g, $d);
        $k = $d->format('Y-m-d');
        $ok = ($done[$k] ?? 0) >= $target;
        if ($on) { $slots++; if ($ok) $hit++; }
        $days[] = $on ? ($ok ? 1 : ($k <= $now->format('Y-m-d') ? 0 : -1)) : null; // 1 done, 0 missed/today, -1 ahead, null off
    }
    return ['hit' => $hit, 'slots' => $slots, 'days' => $days];
}

// Set how many times a goal was done on a given (past or current) day.
function gt_set_day_count($u, $gid, $day, $count) {
    $g = gt_goal($u['id'], $gid);
    $now = gt_now($u);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$day)) gt_fail('Pick a day.');
    $d = new DateTimeImmutable($day . ' 12:00', $now->getTimezone());
    if ($d->format('Y-m-d') > $now->format('Y-m-d')) gt_fail("You can't log the future.");
    if ($d < $now->modify('-120 days')) gt_fail('That day is too far back to change.');
    $count = max(0, min(50, (int)$count));
    $have = gt_all('SELECT id FROM completions WHERE goal_id = ? AND day = ? ORDER BY id DESC', [$g['id'], $d->format('Y-m-d')]);
    $period = gt_period($g['cadence'], $d);
    for ($i = count($have); $i < $count; $i++) {
        gt_exec('INSERT INTO completions (user_id, goal_id, category_id, day, period, xp, created_at) VALUES (?,?,?,?,?,?,?)',
            [$u['id'], $g['id'], $g['category_id'], $d->format('Y-m-d'), $period, (int)$g['points'], time()]);
    }
    foreach (array_slice($have, 0, max(0, count($have) - $count)) as $r) gt_exec('DELETE FROM completions WHERE id = ?', [$r['id']]);
}

function gt_goal_history($u, $gid, $days = 28) {
    $g = gt_goal($u['id'], $gid);
    $now = gt_now($u);
    $from = $now->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    $n = [];
    foreach (gt_all('SELECT day, COUNT(*) c FROM completions WHERE goal_id = ? AND day >= ? GROUP BY day', [$g['id'], $from]) as $r) $n[$r['day']] = (int)$r['c'];
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = $now->modify("-$i days");
        $k = $d->format('Y-m-d');
        $out[] = ['day' => $k, 'count' => $n[$k] ?? 0, 'on' => gt_scheduled_on($g, $d), 'dow' => (int)$d->format('w')];
    }
    return $out;
}

function gt_undo($u, $gid) {
    $g = gt_goal($u['id'], $gid);
    $period = gt_period($g['cadence'], gt_now($u));
    $id = gt_val('SELECT id FROM completions WHERE goal_id = ? AND period = ? ORDER BY id DESC LIMIT 1', [$g['id'], $period]);
    if ($id) gt_exec('DELETE FROM completions WHERE id = ?', [$id]);
}

function gt_reminder_decode($json) {
    $r = $json ? json_decode($json, true) : null;
    return is_array($r) ? $r : null;
}
function gt_reminder_clean($r) {
    if (!is_array($r)) return null;
    $mode = $r['mode'] ?? 'off';
    $hm = function ($s) { return is_string($s) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) ? $s : null; };
    if ($mode === 'times') {
        $times = array_values(array_unique(array_filter(array_map($hm, (array)($r['times'] ?? [])))));
        sort($times);
        return $times ? ['mode' => 'times', 'times' => array_slice($times, 0, 12)] : ['mode' => 'off'];
    }
    if ($mode === 'every') {
        $every = max(0.5, min(12, (float)($r['every'] ?? 3)));
        return ['mode' => 'every', 'every' => $every, 'from' => $hm($r['from'] ?? '') ?? '09:00', 'to' => $hm($r['to'] ?? '') ?? '20:00'];
    }
    return ['mode' => 'off'];
}

// Check-in times (unix seconds) on the local date of $day for a schedule.
function gt_slots($sched, DateTimeImmutable $day) {
    if (!$sched || ($sched['mode'] ?? 'off') === 'off') return [];
    $at = function ($hm) use ($day) { [$h, $m] = array_map('intval', explode(':', $hm)); return $day->setTime($h, $m)->getTimestamp(); };
    if ($sched['mode'] === 'times') return array_map($at, $sched['times'] ?? []);
    $out = [];
    $start = $at($sched['from'] ?? '09:00');
    $end = $at($sched['to'] ?? '20:00');
    $step = (int)round(max(0.5, (float)($sched['every'] ?? 3)) * 3600);
    for ($t = $start; $t <= $end && count($out) < 48; $t += $step) $out[] = $t;
    return $out;
}

function gt_in_quiet($u, DateTimeImmutable $t) {
    $f = $u['quiet_from'] ?? ''; $to = $u['quiet_to'] ?? '';
    if (!$f || !$to || $f === $to) return false;
    $hm = $t->format('H:i');
    return $f < $to ? ($hm >= $f && $hm < $to) : ($hm >= $f || $hm < $to);
}

// ---------- The state the app shows ----------

function gt_state($u) {
    $uid = (int)$u['id'];
    $now = gt_now($u);
    $today = $now->format('Y-m-d');
    gt_exec("UPDATE checkins SET status = 'expired' WHERE user_id = ? AND status = 'pending' AND day < ?", [$uid, $today]);

    $cats = gt_all('SELECT * FROM categories WHERE user_id = ? ORDER BY archived, sort, id', [$uid]);
    $goals = gt_all('SELECT * FROM goals WHERE user_id = ? AND archived = 0 ORDER BY sort, id', [$uid]);

    $catXp = []; $catWeek = []; $catToday = [];
    foreach (gt_all('SELECT category_id, SUM(xp) x FROM completions WHERE user_id = ? GROUP BY category_id', [$uid]) as $r) $catXp[(int)$r['category_id']] = (int)$r['x'];
    $weekAgo = $now->modify('-6 days')->format('Y-m-d');
    foreach (gt_all('SELECT category_id, SUM(xp) x FROM completions WHERE user_id = ? AND day >= ? GROUP BY category_id', [$uid, $weekAgo]) as $r) $catWeek[(int)$r['category_id']] = (int)$r['x'];

    $expected = [];
    $goalOut = [];
    foreach ($goals as $g) {
        $cid = (int)$g['category_id'];
        $expected[$cid] = ($expected[$cid] ?? 0) + gt_expected_week_xp($g);
        $period = gt_period($g['cadence'], $now);
        $count = gt_count_in_period($g, $period);
        $goalOut[] = [
            'id' => (int)$g['id'], 'category_id' => $cid, 'title' => $g['title'], 'why' => $g['why'],
            'cadence' => $g['cadence'], 'days' => (int)$g['days'], 'target' => (int)$g['target'], 'points' => (int)$g['points'],
            'reminder' => gt_reminder_decode($g['reminder']), 'label' => gt_period_label($g),
            'count' => $count, 'done' => $count >= (int)$g['target'], 'today' => gt_scheduled_on($g, $now),
            'done_today' => (int)gt_val('SELECT COUNT(*) FROM completions WHERE goal_id = ? AND day = ?', [$g['id'], $today]),
            'streak' => gt_streak($g, $now), 'hidden' => (int)($g['hidden'] ?? 0),
            'later' => gt_is_later($g, $now) ? $g['later_until'] : null,
            'week' => in_array($g['cadence'], ['daily', 'days'], true) ? gt_week_tally($g, $now) : null,
            'snoozed' => (bool)gt_val("SELECT 1 FROM checkins WHERE goal_id = ? AND day = ? AND status = 'cant'", [$g['id'], $today]),
        ];
    }

    $totalXp = array_sum($catXp);
    $parents = gt_parents($uid);
    $ownXp = $catXp;
    $catXp = gt_rollup($catXp, $parents);
    $catWeek = gt_rollup($catWeek, $parents);
    $expected = gt_rollup($expected, $parents);
    $catOut = [];
    $momentum = [];
    $cs = gt_category_status($uid, $now);
    foreach ($cats as $c) {
        $cid = (int)$c['id'];
        $xp = $catXp[$cid] ?? 0;
        $exp = $expected[$cid] ?? 0;
        $wk = $catWeek[$cid] ?? 0;
        $momentum[$cid] = $exp > 0 ? min(1, $wk / $exp) : ($wk > 0 ? 1 : 0);
        $catOut[] = [
            'id' => $cid, 'name' => $c['name'], 'emoji' => $c['emoji'], 'color' => $c['color'],
            'parent_id' => $c['parent_id'] ? (int)$c['parent_id'] : null, 'own_xp' => $ownXp[$cid] ?? 0,
            'reminder' => gt_reminder_decode($c['reminder']), 'archived' => (int)$c['archived'], 'sort' => (int)$c['sort'],
            'xp' => $xp, 'week_xp' => $wk, 'charge' => round($momentum[$cid], 3), 'shared' => (int)($c['shared'] ?? 1),
            'status' => $cs[$cid]['status'] ?? 0, 'status_week_ago' => $cs[$cid]['week_ago'] ?? 0, 'recent' => $cs[$cid]['recent'] ?? null,
        ] + gt_level($xp);
    }

    $heroOut = [];
    $mixes = gt_hero_mixes($uid);
    $goalXp = [];
    foreach (gt_all('SELECT goal_id, SUM(xp) x FROM completions WHERE user_id = ? GROUP BY goal_id', [$uid]) as $r) $goalXp[(int)$r['goal_id']] = (int)$r['x'];
    foreach (gt_all('SELECT * FROM heroes WHERE user_id = ? AND archived = 0 ORDER BY sort, id', [$uid]) as $h) {
        $hid = (int)$h['id'];
        $xp = 0; $charge = 0; $top = null; $topV = -1; $parts = [];
        foreach ($mixes[$hid] ?? [] as $m) {
            $isGoal = !empty($m['goal_id']);
            $v = ($isGoal ? ($goalXp[$m['goal_id']] ?? 0) : ($catXp[$m['category_id']] ?? 0)) * $m['pct'] / 100;
            $xp += $v;
            $charge += ($momentum[$m['category_id']] ?? 0) * $m['pct'] / 100;
            $sk = $isGoal ? 'g' . $m['goal_id'] : $m['category_id'];
            $parts[] = $m + ['xp' => (int)round($v), 'status' => $cs[$sk]['status'] ?? 0];
            $w = $v + $m['pct'] / 1000; // ties go to the bigger share
            if ($w > $topV) { $topV = $w; $top = $m['category_id']; }
        }
        $xp = (int)round($xp);
        $ranks = json_decode($h['ranks'], true) ?: [];
        $status = gt_hero_status($mixes[$hid] ?? [], $cs);
        $level = gt_status_level($status);
        $lvl = ['level' => $level, 'status' => round($status, 4), 'status_week_ago' => round(gt_hero_status($mixes[$hid] ?? [], $cs, 'week_ago'), 4),
            'floor' => gt_level_status($level), 'next' => $level >= GT_MAX_LEVEL ? 1 : gt_level_status($level + 1)];
        $heroOut[] = [
            'id' => $hid, 'preset' => $h['preset'], 'name' => $h['name'], 'meter' => $h['meter'], 'emoji' => $h['emoji'], 'icon' => $h['icon'],
            'color' => $h['color'], 'color2' => $h['color2'], 'tagline' => $h['tagline'], 'ranks' => $ranks,
            'icons' => $h['icons'] ? (json_decode($h['icons'], true) ?: null) : null, 'art' => $h['art'] ?? null,
            'mix' => $parts, 'xp' => $xp, 'charge' => round($charge, 3), 'top_category' => $top,
            'seen_level' => (int)$h['seen_level'], 'rank' => gt_status_rank($ranks, $status),
        ] + $lvl;
    }

    // The last 15 weeks, for the heat map.
    $since = $now->modify('-104 days')->format('Y-m-d');
    $history = [];
    foreach (gt_all('SELECT day, category_id, COUNT(*) n, SUM(xp) x FROM completions WHERE user_id = ? AND day >= ? GROUP BY day, category_id', [$uid, $since]) as $r) {
        $history[$r['day']][(int)$r['category_id']] = ['n' => (int)$r['n'], 'xp' => (int)$r['x']];
    }

    $qIndex = crc32($today . $uid) % count(gt_quotes());
    return [
        'user' => [
            'id' => $uid, 'name' => $u['name'], 'username' => $u['username'], 'is_owner' => (int)$u['is_owner'],
            'tz' => $u['tz'], 'quiet_from' => $u['quiet_from'], 'quiet_to' => $u['quiet_to'],
            'must_change' => (int)$u['must_change'], 'onboarded' => (int)$u['onboarded'],
            'gender' => (string)($u['gender'] ?? ''),
        ],
        'today' => $today, 'weekday' => (int)$now->format('w'), 'now' => $now->format('c'),
        'categories' => $catOut, 'goals' => $goalOut, 'heroes' => $heroOut, 'history' => $history,
        'total_xp' => $totalXp,
        'pending' => (int)gt_val("SELECT COUNT(*) FROM checkins WHERE user_id = ? AND day = ? AND status = 'pending'", [$uid, $today]),
        'team_goals' => gt_my_team_goals($uid),
        'quote' => gt_quote($qIndex),
        'push' => [
            'public_key' => gt_vapid()['public'],
            'devices' => (int)gt_val('SELECT COUNT(*) FROM push_subs WHERE user_id = ?', [$uid]),
            'last_run' => (int)gt_meta('remind_last_run'),
        ],
    ];
}

// What to ask about in a check-in: today's waiting check-ins first, then
// every unfinished goal that's on for today.
function gt_checkin_queue($u, $onlyPending = false) {
    $uid = (int)$u['id'];
    $now = gt_now($u);
    $today = $now->format('Y-m-d');
    $out = []; $seen = [];
    $pend = gt_all("SELECT c.*, g.title FROM checkins c JOIN goals g ON g.id = c.goal_id WHERE c.user_id = ? AND c.day = ? AND c.status = 'pending' AND g.archived = 0 ORDER BY c.id", [$uid, $today]);
    foreach ($pend as $c) {
        if (isset($seen[$c['goal_id']])) continue;
        $g = gt_one('SELECT * FROM goals WHERE id = ?', [$c['goal_id']]);
        if (gt_count_in_period($g, gt_period($g['cadence'], $now)) >= (int)$g['target']) {
            gt_exec("UPDATE checkins SET status = 'done', answered_at = ? WHERE id = ?", [time(), $c['id']]);
            continue;
        }
        $seen[$c['goal_id']] = 1;
        $out[] = ['checkin_id' => (int)$c['id'], 'goal_id' => (int)$c['goal_id'], 'kind' => $c['kind'], 'quote' => gt_quote((int)$c['quote_id'])];
    }
    if (!$onlyPending) {
        $snoozed = array_flip(array_column(gt_all("SELECT goal_id FROM checkins WHERE user_id = ? AND day = ? AND status = 'cant'", [$uid, $today]), 'goal_id'));
        foreach (gt_all('SELECT g.* FROM goals g JOIN categories c ON c.id = g.category_id WHERE g.user_id = ? AND g.archived = 0 AND c.archived = 0 ORDER BY c.sort, g.sort, g.id', [$uid]) as $g) {
            if (isset($seen[$g['id']]) || isset($snoozed[$g['id']]) || !gt_scheduled_on($g, $now) || gt_is_later($g, $now)) continue;
            if (gt_count_in_period($g, gt_period($g['cadence'], $now)) >= (int)$g['target']) continue;
            $out[] = ['checkin_id' => null, 'goal_id' => (int)$g['id'], 'kind' => 'manual', 'quote' => gt_quote()];
        }
    }
    return $out;
}

function gt_answer($u, $in) {
    $uid = (int)$u['id'];
    $g = gt_goal($uid, $in['goal_id'] ?? 0);
    $now = gt_now($u);
    $today = $now->format('Y-m-d');
    $answer = $in['answer'] ?? '';
    if (!in_array($answer, ['yes', 'now', 'later', 'cant'], true)) gt_fail('Pick an answer.');
    $cid = (int)($in['checkin_id'] ?? 0);
    $c = $cid ? gt_one('SELECT * FROM checkins WHERE id = ? AND user_id = ?', [$cid, $uid]) : null;
    if (!$c) {
        $qid = isset($in['quote_id']) ? (int)$in['quote_id'] : gt_quote()['id'];
        gt_exec('INSERT INTO checkins (user_id, goal_id, day, kind, status, quote_id, created_at) VALUES (?,?,?,?,?,?,?)', [$uid, $g['id'], $today, 'manual', 'pending', $qid, time()]);
        $cid = (int)db()->lastInsertId();
    }
    $result = ['answer' => $answer];
    $follow = null;
    if ($answer === 'yes') {
        $result += gt_complete($u, $g['id'], 'checkin');
    } elseif ($answer === 'now') {
        $follow = time() + 45 * 60;
    } elseif ($answer === 'later') {
        $hours = (float)($in['hours'] ?? 3);
        if ($hours <= 0) {
            // "This evening": 7 PM, or two hours from now if that's passed.
            $t = $now->setTime(19, 0)->getTimestamp();
            $follow = $t > time() + 1800 ? $t : time() + 2 * 3600;
        } else {
            $follow = time() + (int)round(min(12, $hours) * 3600);
        }
        // Keep it on today and outside quiet hours.
        $endOfDay = $now->setTime(21, 30)->getTimestamp();
        if ($follow > $endOfDay) $follow = max(time() + 1800, $endOfDay);
    }
    $status = $answer === 'yes' ? 'done' : $answer;
    gt_exec("UPDATE checkins SET status = ?, answered_at = ? WHERE goal_id = ? AND user_id = ? AND day = ? AND status = 'pending'", [$status, time(), $g['id'], $uid, $today]);
    gt_exec('UPDATE checkins SET status = ?, answered_at = ?, followup_at = ?, followup_sent = 0 WHERE id = ?', [$status, time(), $follow, $cid]);
    if ($follow) $result['followup_at'] = $follow;
    return $result;
}

// ---------- Scheduled check-ins (run by cron every few minutes) ----------

function gt_run_reminders($force = false) {
    $lock = @fopen(gt_dir() . '/remind.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) return ['skipped' => 'already running'];
    $now = time();
    $sent = 0; $users = 0; $log = [];
    foreach (gt_all('SELECT * FROM users WHERE active = 1') as $u) {
        $last = (int)($u['remind_last'] ?: $now - 600);
        if ($now - $last > 3 * 3600) $last = $now - 900; // after a long gap, don't replay the whole day
        if ($last >= $now) continue;
        $due = gt_due_checkins($u, $last, $now);
        gt_exec('UPDATE users SET remind_last = ? WHERE id = ?', [$now, $u['id']]);
        if (!$due) continue;
        $users++;
        $n = gt_send_checkin_push($u, $due);
        $sent += $n;
        $log[] = ['user' => (int)$u['id'], 'goals' => count($due), 'pushed' => $n];
    }
    gt_meta('remind_last_run', $now);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return ['users' => $users, 'sent' => $sent, 'detail' => $log];
}

// Goals that should get a check-in between $from (exclusive) and $to.
// Creates the check-in rows and returns [[checkin, goal], ...].
function gt_due_checkins($u, $from, $to) {
    $uid = (int)$u['id'];
    $now = gt_now($u, $to);
    $today = $now->format('Y-m-d');
    $dayStart = $now->setTime(0, 0);
    gt_exec("UPDATE checkins SET status = 'expired' WHERE user_id = ? AND status = 'pending' AND day < ?", [$uid, $today]);
    $due = [];

    // Follow-ups the person asked for ("No, but I will today" / "Yes, now").
    foreach (gt_all("SELECT * FROM checkins WHERE user_id = ? AND followup_sent = 0 AND followup_at IS NOT NULL AND followup_at <= ? AND status IN ('now','later')", [$uid, $to]) as $c) {
        gt_exec('UPDATE checkins SET followup_sent = 1 WHERE id = ?', [$c['id']]);
        if ($c['day'] !== $today) continue;
        $g = gt_one('SELECT * FROM goals WHERE id = ? AND archived = 0', [$c['goal_id']]);
        if (!$g || gt_count_in_period($g, gt_period($g['cadence'], $now)) >= (int)$g['target']) continue;
        $due[(int)$g['id']] = ['goal' => $g, 'kind' => 'followup', 'was' => $c['status']];
    }

    if (!gt_in_quiet($u, $now)) {
        $goals = gt_all('SELECT g.*, c.reminder AS cat_reminder, p.reminder AS parent_reminder FROM goals g JOIN categories c ON c.id = g.category_id LEFT JOIN categories p ON p.id = c.parent_id WHERE g.user_id = ? AND g.archived = 0 AND c.archived = 0', [$uid]);
        foreach ($goals as $g) {
            if (isset($due[(int)$g['id']]) || !gt_scheduled_on($g, $now) || gt_is_later($g, $now)) continue;
            $sched = gt_reminder_decode($g['reminder']) ?? gt_reminder_decode($g['cat_reminder']) ?? gt_reminder_decode($g['parent_reminder']);
            $hit = false;
            foreach (gt_slots($sched, $dayStart) as $t) if ($t > $from && $t <= $to) { $hit = true; break; }
            if (!$hit) continue;
            if (gt_count_in_period($g, gt_period($g['cadence'], $now)) >= (int)$g['target']) continue;
            // Said "I'm not able to right now", or a follow-up is already coming: leave it be today.
            if (gt_val("SELECT 1 FROM checkins WHERE goal_id = ? AND day = ? AND (status = 'cant' OR (status IN ('now','later') AND followup_sent = 0))", [$g['id'], $today])) continue;
            $due[(int)$g['id']] = ['goal' => $g, 'kind' => 'scheduled'];
        }
    }

    $out = [];
    foreach ($due as $gid => $d) {
        $c = gt_one("SELECT * FROM checkins WHERE goal_id = ? AND day = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$gid, $today]);
        if ($c) {
            gt_exec('UPDATE checkins SET kind = ?, created_at = ? WHERE id = ?', [$d['kind'], $to, $c['id']]);
        } else {
            $q = gt_quote()['id'];
            gt_exec('INSERT INTO checkins (user_id, goal_id, day, kind, status, quote_id, created_at) VALUES (?,?,?,?,?,?,?)', [$uid, $gid, $today, $d['kind'], 'pending', $q, $to]);
            $c = gt_one('SELECT * FROM checkins WHERE id = ?', [db()->lastInsertId()]);
        }
        $out[] = ['checkin' => $c, 'goal' => $d['goal'], 'kind' => $d['kind']];
    }
    return $out;
}

function gt_send_checkin_push($u, $due) {
    $first = $due[0];
    $q = gt_quote((int)$first['checkin']['quote_id']);
    $n = count($due);
    $follow = count(array_filter($due, function ($d) { return $d['kind'] === 'followup'; }));
    if ($n === 1) {
        $title = ($first['kind'] === 'followup' ? 'Checking back in: ' : 'Check-in: ') . $first['goal']['title'];
    } else {
        $title = $follow === $n ? "Checking back in on $n goals" : "Check-in time: $n goals";
    }
    $payload = [
        'title' => $title,
        'body' => '“' . $q['text'] . '” — ' . $q['who'],
        'url' => './#/checkin',
        'tag' => 'checkin',
        'count' => $n,
    ];
    return gt_push_user((int)$u['id'], $payload);
}
