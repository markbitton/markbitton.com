<?php
// The app's JSON API. Every call is POST {"action": ..., ...} except GET ?a=state.
require __DIR__ . '/lib/core.php';
gt_web_headers();
header('Content-Type: application/json; charset=utf-8');

function out($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function need_user() {
    $u = gt_current_user();
    if (!$u) gt_fail('Please sign in.', 401);
    return $u;
}

function str_in($in, $k, $max = 200) {
    $v = trim((string)($in[$k] ?? ''));
    return mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $v), 0, $max);
}
function art_in($v) { return is_string($v) && $v !== '' ? gt_svg_clean($v) : null; }
function color_in($v, $def) { return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $def; }
function hm_in($v, $def) { return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $def; }

function check_password($pw) {
    if (strlen($pw) < 8) gt_fail('Use at least 8 characters for the password.');
    if (strlen($pw) > 200) gt_fail('That password is too long.');
}
function check_username($name, $exceptId = 0) {
    if (!preg_match('/^[A-Za-z0-9._-]{2,32}$/', $name)) gt_fail('Usernames are 2 to 32 letters, numbers, dots, dashes or underscores.');
    if (gt_val('SELECT 1 FROM users WHERE lower(username) = lower(?) AND id != ?', [$name, $exceptId])) gt_fail('That username is taken.');
}

// A hero's mix: categories and/or single goals, with shares that add up to 100%.
function save_mix($uid, $hid, $mix, $checkOnly = false) {
    $cats = array_map('intval', array_column(gt_all('SELECT id FROM categories WHERE user_id = ?', [$uid]), 'id'));
    $goals = array_map('intval', array_column(gt_all('SELECT id FROM goals WHERE user_id = ? AND archived = 0', [$uid]), 'id'));
    $clean = []; $cleanG = [];
    foreach ((array)$mix as $m) {
        $pct = min(100, (int)round((float)($m['pct'] ?? 0)));
        if ($pct <= 0) continue;
        if (!empty($m['goal_id'])) {
            if (in_array((int)$m['goal_id'], $goals, true)) $cleanG[(int)$m['goal_id']] = $pct;
        } elseif (in_array((int)($m['category_id'] ?? 0), $cats, true)) {
            $clean[(int)$m['category_id']] = $pct;
        }
    }
    if (!$clean && !$cleanG) gt_fail('Give this hero at least one category or goal.');
    $sum = array_sum($clean) + array_sum($cleanG);
    if ($sum !== 100) gt_fail("The shares need to add up to 100% (they add up to $sum% now).");
    if ($checkOnly) return;
    gt_exec('DELETE FROM hero_mix WHERE hero_id = ?', [$hid]);
    gt_exec('DELETE FROM hero_mix_goals WHERE hero_id = ?', [$hid]);
    foreach ($clean as $cid => $pct) gt_exec('INSERT INTO hero_mix (hero_id, category_id, pct) VALUES (?, ?, ?)', [$hid, $cid, $pct]);
    foreach ($cleanG as $gid => $pct) gt_exec('INSERT INTO hero_mix_goals (hero_id, goal_id, pct) VALUES (?, ?, ?)', [$hid, $gid, $pct]);
}

try {
    gt_ensure_owner();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        $a = $_GET['a'] ?? 'state';
        $in = $_GET;
    } else {
        // Same-origin JSON only (a cross-site form can't send this).
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($ct, 'application/json') !== 0) gt_fail('Bad request.', 400);
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin && parse_url($origin, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '')) gt_fail('Bad origin.', 403);
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) gt_fail('Bad request.');
        $a = $in['action'] ?? '';
    }

    switch ($a) {
    // ---------- Signing in ----------
    case 'login':
        gt_rate_check();
        $name = str_in($in, 'username', 64);
        $pw = (string)($in['password'] ?? '');
        $u = gt_one('SELECT * FROM users WHERE lower(username) = lower(?) AND active = 1', [$name]);
        if (!$u || !$u['hash'] || !password_verify($pw, $u['hash'])) {
            gt_rate_note();
            gt_fail('That username and password don\'t match.', 401);
        }
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) gt_exec('UPDATE users SET hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        gt_exec('UPDATE users SET last_login = ? WHERE id = ?', [date('c'), $u['id']]);
        gt_start_session((int)$u['id']);
        out(['ok' => true]);

    case 'logout':
        gt_end_session();
        out(['ok' => true]);

    case 'invite_info':
        $t = gt_find_token($in['token'] ?? '');
        if (!$t) gt_fail('This link has expired or was already used. Ask for a new one.', 404);
        out(['name' => $t['name'], 'kind' => $t['kind'], 'username' => $t['username'], 'catalog' => gt_hero_catalog_for('male'), 'catalog_f' => gt_hero_catalog_for('female')]);

    case 'invite_accept':
        gt_rate_check();
        $t = gt_find_token($in['token'] ?? '');
        if (!$t) { gt_rate_note(); gt_fail('This link has expired or was already used. Ask for a new one.', 404); }
        $pw = (string)($in['password'] ?? '');
        check_password($pw);
        $uid = (int)$t['user_id'];
        if ($t['kind'] === 'invite') {
            $username = str_in($in, 'username', 32);
            check_username($username, $uid);
            $name = str_in($in, 'name', 40) ?: $t['name'];
            $tz = gt_valid_tz($in['tz'] ?? '') ? $in['tz'] : GT_DEFAULT_TZ;
            $gender = in_array($in['gender'] ?? '', ['male', 'female'], true) ? $in['gender'] : '';
            gt_exec('UPDATE users SET username = ?, name = ?, tz = ?, gender = ? WHERE id = ?', [$username, $name, $tz, $gender, $uid]);
            $keys = array_values(array_intersect((array)($in['heroes'] ?? []), array_keys(gt_hero_catalog())));
            gt_setup_user($uid, $keys ?: gt_default_heroes());
        }
        gt_exec('UPDATE users SET hash = ?, must_change = 0 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $uid]);
        gt_exec('UPDATE tokens SET used_at = ? WHERE hash = ?', [date('c'), $t['hash']]);
        gt_exec('DELETE FROM sessions WHERE user_id = ?', [$uid]);
        gt_start_session($uid);
        out(['ok' => true]);

    // ---------- Sign up with a team code (no account needed yet) ----------
    case 'team_info':
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? '')));
        $team = null;
        if ($code !== '') {
            gt_rate_check();
            $t = gt_one('SELECT * FROM teams WHERE code = ?', [$code]);
            if (!$t) { gt_rate_note(); gt_fail('No team has that code. Check it and try again.', 404); }
            $team = ['name' => $t['name'], 'emoji' => $t['emoji'], 'code' => $t['code'],
                'members' => (int)gt_val('SELECT COUNT(*) FROM team_members WHERE team_id = ?', [$t['id']])];
        }
        out(['team' => $team, 'catalog' => gt_hero_catalog_for('male'), 'catalog_f' => gt_hero_catalog_for('female')]);

    case 'team_signup':
        gt_rate_check();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? '')));
        $t = $code !== '' ? gt_one('SELECT * FROM teams WHERE code = ?', [$code]) : null;
        if (!$t) { gt_rate_note(); gt_fail('No team has that code. Check it and try again.', 404); }
        $username = str_in($in, 'username', 32);
        check_username($username);
        $pw = (string)($in['password'] ?? '');
        check_password($pw);
        $name = str_in($in, 'name', 40) ?: $username;
        $tz = gt_valid_tz($in['tz'] ?? '') ? $in['tz'] : GT_DEFAULT_TZ;
        $gender = in_array($in['gender'] ?? '', ['male', 'female'], true) ? $in['gender'] : '';
        // Cap new accounts so a leaked code can't be used to mass-create them (failed logins are counted separately).
        if ((int)gt_val('SELECT COUNT(*) FROM users WHERE created_at > ?', [date('c', time() - 3600)]) >= 20) gt_fail('Lots of people are signing up right now. Try again in an hour.', 429);
        gt_exec('INSERT INTO users (username, name, hash, tz, gender, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$username, $name, password_hash($pw, PASSWORD_DEFAULT), $tz, $gender, date('c')]);
        $uid = (int)db()->lastInsertId();
        $keys = array_values(array_intersect((array)($in['heroes'] ?? []), array_keys(gt_hero_catalog())));
        gt_setup_user($uid, $keys ?: gt_default_heroes());
        gt_exec('INSERT OR IGNORE INTO team_members (team_id, user_id, joined_at) VALUES (?, ?, ?)', [$t['id'], $uid, date('c')]);
        gt_start_session($uid);
        out(['ok' => true, 'team' => $t['name']]);

    // ---------- Everything the app shows ----------
    case 'state':
        $u = need_user();
        // Backup for the cron job: if check-ins haven't run lately, run them now.
        if (time() - (int)gt_meta('remind_last_run') > 900) gt_run_reminders();
        $s = gt_state(gt_current_user());
        $s['catalog'] = gt_hero_catalog_for((string)(gt_current_user()['gender'] ?? ''));
        out($s);

    case 'checkin_queue':
        $u = need_user();
        out(['queue' => gt_checkin_queue($u, !empty($in['pending_only']))]);

    case 'answer':
        $u = need_user();
        $r = gt_answer($u, $in);
        out(['result' => $r, 'state' => gt_state(gt_current_user())]);

    case 'complete':
        $u = need_user();
        $r = gt_complete($u, $in['goal_id'] ?? 0);
        out(['result' => $r, 'state' => gt_state($u)]);

    case 'undo':
        $u = need_user();
        gt_undo($u, $in['goal_id'] ?? 0);
        out(['state' => gt_state($u)]);

    case 'goal_history':
        $u = need_user();
        out(['days' => gt_goal_history($u, (int)($in['goal_id'] ?? 0), 28)]);

    case 'goal_day':
        $u = need_user();
        gt_set_day_count($u, (int)($in['goal_id'] ?? 0), $in['day'] ?? '', $in['count'] ?? 0);
        out(['days' => gt_goal_history($u, (int)($in['goal_id'] ?? 0), 28), 'state' => gt_state($u)]);

    case 'goal_later':
        $u = need_user();
        $g = gt_goal($u['id'], (int)($in['goal_id'] ?? 0));
        $now = gt_now($u);
        $until = null;
        if (!empty($in['later'])) $until = $now->setISODate((int)$now->format('o'), (int)$now->format('W'), 1)->modify('+7 days')->format('Y-m-d'); // next Monday
        gt_exec('UPDATE goals SET later_until = ? WHERE id = ?', [$until, $g['id']]);
        if ($until) gt_exec("UPDATE checkins SET status = 'expired' WHERE goal_id = ? AND status IN ('pending','now','later')", [$g['id']]); // no follow-ups either
        out(['state' => gt_state($u)]);

    case 'hero_seen':
        $u = need_user();
        gt_exec('UPDATE heroes SET seen_level = ? WHERE id = ? AND user_id = ?', [max(1, (int)($in['level'] ?? 1)), (int)($in['id'] ?? 0), $u['id']]);
        out(['ok' => true]);

    // ---------- Goals ----------
    case 'goal_save':
        $u = need_user();
        $uid = (int)$u['id'];
        $title = str_in($in, 'title', 120);
        if ($title === '') gt_fail('Give the goal a name.');
        $cid = (int)($in['category_id'] ?? 0);
        if (!gt_val('SELECT 1 FROM categories WHERE id = ? AND user_id = ? AND archived = 0', [$cid, $uid])) gt_fail('Pick a category.');
        $cad = in_array($in['cadence'] ?? '', GT_CADENCES, true) ? $in['cadence'] : 'daily';
        $days = max(0, min(127, (int)($in['days'] ?? 127)));
        if ($cad === 'days' && !$days) gt_fail('Pick at least one day of the week.');
        $target = max(1, min(365, (int)($in['target'] ?? 1)));
        $points = max(1, min(5000, (int)($in['points'] ?? GT_DEFAULT_POINTS[$cad])));
        $rem = array_key_exists('reminder', $in) && $in['reminder'] !== null ? json_encode(gt_reminder_clean($in['reminder'])) : null;
        $why = str_in($in, 'why', 300);
        if (!empty($in['id'])) {
            gt_goal($uid, $in['id']);
            gt_exec('UPDATE goals SET title=?, why=?, category_id=?, cadence=?, days=?, target=?, points=?, reminder=? WHERE id=? AND user_id=?',
                [$title, $why, $cid, $cad, $days, $target, $points, $rem, (int)$in['id'], $uid]);
            // Keep XP with the goal's category if it moves.
            gt_exec('UPDATE completions SET category_id = ? WHERE goal_id = ?', [$cid, (int)$in['id']]);
        } else {
            $sort = (int)gt_val('SELECT COALESCE(MAX(sort), -1) + 1 FROM goals WHERE user_id = ?', [$uid]);
            gt_exec('INSERT INTO goals (user_id, category_id, title, why, cadence, days, target, points, reminder, sort, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$uid, $cid, $title, $why, $cad, $days, $target, $points, $rem, $sort, date('c')]);
        }
        out(['state' => gt_state($u)]);

    case 'goal_delete':
        $u = need_user();
        gt_goal($u['id'], $in['id'] ?? 0);
        // Archived, so the XP it earned stays on the meters.
        gt_exec('UPDATE goals SET archived = 1 WHERE id = ? AND user_id = ?', [(int)$in['id'], $u['id']]);
        out(['state' => gt_state($u)]);

    // ---------- Categories ----------
    case 'category_save':
        $u = need_user();
        $uid = (int)$u['id'];
        $name = str_in($in, 'name', 40);
        if ($name === '') gt_fail('Give the category a name.');
        $emoji = str_in($in, 'emoji', 16) ?: '⭐';
        $color = color_in($in['color'] ?? '', '#38bdf8');
        $parent = (int)($in['parent_id'] ?? 0) ?: null;
        $selfId = (int)($in['id'] ?? 0);
        if ($parent) {
            if ($parent === $selfId || !gt_val('SELECT 1 FROM categories WHERE id = ? AND user_id = ? AND parent_id IS NULL AND archived = 0', [$parent, $uid])) gt_fail('Pick a main category to put this under.');
            if ($selfId && gt_val('SELECT 1 FROM categories WHERE parent_id = ? AND archived = 0', [$selfId])) gt_fail('This category has its own sub-categories, so it can\'t go under another one.');
        }
        // A sub-category with no schedule of its own uses its parent's.
        $rem = $parent && (($in['reminder'] ?? null) === null) ? null : json_encode(gt_reminder_clean($in['reminder'] ?? ['mode' => 'off']));
        if (gt_val('SELECT 1 FROM categories WHERE user_id = ? AND lower(name) = lower(?) AND id != ? AND archived = 0', [$uid, $name, (int)($in['id'] ?? 0)])) gt_fail('You already have a category with that name.');
        if (!empty($in['id'])) {
            if (!gt_exec('UPDATE categories SET name=?, emoji=?, color=?, reminder=?, parent_id=? WHERE id=? AND user_id=?', [$name, $emoji, $color, $rem, $parent, (int)$in['id'], $uid])) gt_fail('That category is gone.', 404);
        } else {
            $sort = (int)gt_val('SELECT COALESCE(MAX(sort), -1) + 1 FROM categories WHERE user_id = ?', [$uid]);
            gt_exec('INSERT INTO categories (user_id, name, emoji, color, reminder, sort, parent_id) VALUES (?,?,?,?,?,?,?)', [$uid, $name, $emoji, $color, $rem, $sort, $parent]);
        }
        out(['state' => gt_state($u)]);

    case 'category_archive':
        $u = need_user();
        $cid = (int)($in['id'] ?? 0);
        $on = empty($in['restore']) ? 1 : 0;
        if ($on && gt_val('SELECT COUNT(*) FROM goals WHERE category_id = ? AND archived = 0', [$cid])) gt_fail('Move or remove the goals in this category first.');
        if ($on && gt_val('SELECT COUNT(*) FROM categories WHERE parent_id = ? AND archived = 0', [$cid])) gt_fail('Archive or move its sub-categories first.');
        gt_exec('UPDATE categories SET archived = ? WHERE id = ? AND user_id = ?', [$on, $cid, $u['id']]);
        out(['state' => gt_state($u)]);

    // ---------- Heroes ----------
    case 'hero_add':
        $u = need_user();
        $hid = gt_add_preset_hero((int)$u['id'], (string)($in['preset'] ?? ''));
        $h = gt_hero_levels((int)$u['id']);
        gt_exec('UPDATE heroes SET seen_level = ? WHERE id = ?', [$h[$hid] ?? 1, $hid]);
        out(['id' => $hid, 'state' => gt_state($u)]);

    case 'hero_save':
        $u = need_user();
        $uid = (int)$u['id'];
        $name = str_in($in, 'name', 40);
        if ($name === '') gt_fail('Give the hero a name.');
        $ranks = array_values(array_filter(array_map(function ($r) { return mb_substr(trim((string)$r), 0, 40); }, (array)($in['ranks'] ?? []))));
        if (!$ranks) $ranks = ['Rookie', 'Contender', 'Challenger', 'Pro', 'All-Star', 'Champion', 'Hall of Famer', 'Legend'];
        $vals = [
            $name, str_in($in, 'meter', 40) ?: "$name Meter", str_in($in, 'emoji', 16) ?: '⭐',
            color_in($in['color'] ?? '', '#38bdf8'), color_in($in['color2'] ?? '', '#0b1640'),
            str_in($in, 'tagline', 80), json_encode(array_slice($ranks, 0, 12)),
        ];
        if (!empty($in['id'])) {
            $hid = (int)$in['id'];
            if (!gt_val('SELECT 1 FROM heroes WHERE id = ? AND user_id = ?', [$hid, $uid])) gt_fail('That hero is gone.', 404);
            gt_exec('UPDATE heroes SET name=?, meter=?, emoji=?, color=?, color2=?, tagline=?, ranks=? WHERE id=?', array_merge($vals, [$hid]));
            // Evolving pictures: on for gallery heroes unless switched off.
            $preset = gt_val('SELECT preset FROM heroes WHERE id = ?', [$hid]);
            $cat = $preset ? (gt_hero_catalog_for((string)$u['gender'])[$preset] ?? null) : null;
            $icons = $cat && !empty($in['evolve']) ? json_encode($cat['icons'], JSON_UNESCAPED_UNICODE) : null;
            gt_exec('UPDATE heroes SET icons = ? WHERE id = ?', [$icons, $hid]);
            if (array_key_exists('art', $in)) gt_exec('UPDATE heroes SET art = ? WHERE id = ?', [art_in($in['art']), $hid]);
        } else {
            save_mix($uid, 0, $in['mix'] ?? [], true);
            $sort = (int)gt_val('SELECT COALESCE(MAX(sort), -1) + 1 FROM heroes WHERE user_id = ?', [$uid]);
            gt_exec('INSERT INTO heroes (user_id, preset, name, meter, emoji, color, color2, tagline, ranks, icon, sort) VALUES (?,NULL,?,?,?,?,?,?,?,\'star\',?)', array_merge([$uid], $vals, [$sort]));
            $hid = (int)db()->lastInsertId();
            gt_exec('UPDATE heroes SET art = ? WHERE id = ?', [art_in($in['art'] ?? ''), $hid]);
        }
        if (empty($in['id'])) save_mix($uid, $hid, $in['mix'] ?? []);
        if (empty($in['id'])) {
            $h = gt_hero_levels($uid);
            gt_exec('UPDATE heroes SET seen_level = ? WHERE id = ?', [$h[$hid] ?? 1, $hid]);
        }
        out(['id' => $hid, 'state' => gt_state($u)]);

    case 'hero_ai_icon':
        $u = need_user();
        $cats = array_filter(array_map(function ($c) { return mb_substr(trim((string)$c), 0, 30); }, (array)($in['powers'] ?? [])));
        $svg = gt_ai_icon((int)$u['id'], [
            'name' => str_in($in, 'name', 40) ?: 'Hero', 'meter' => str_in($in, 'meter', 40), 'tagline' => str_in($in, 'tagline', 80),
            'powers' => implode(', ', array_slice($cats, 0, 8)),
            'color' => color_in($in['color'] ?? '', '#38bdf8'), 'color2' => color_in($in['color2'] ?? '', '#0b1640'), 'again' => !empty($in['again']),
        ]);
        out(['svg' => $svg]);

    case 'hero_ai_suggest':
        $u = need_user();
        $cats = array_filter(array_map(function ($c) { return mb_substr(trim((string)$c), 0, 30); }, (array)($in['powers'] ?? [])));
        out(gt_ai_suggest((int)$u['id'], ($in['kind'] ?? '') === 'ranks' ? 'ranks' : 'names', [
            'name' => str_in($in, 'name', 40), 'meter' => str_in($in, 'meter', 40), 'tagline' => str_in($in, 'tagline', 80),
            'powers' => implode(', ', array_slice($cats, 0, 8)),
        ]));

    case 'hero_mix':
        $u = need_user();
        $hid = (int)($in['id'] ?? 0);
        if (!gt_val('SELECT 1 FROM heroes WHERE id = ? AND user_id = ?', [$hid, $u['id']])) gt_fail('That hero is gone.', 404);
        save_mix((int)$u['id'], $hid, $in['mix'] ?? []);
        $h = gt_hero_levels((int)$u['id']);
        gt_exec('UPDATE heroes SET seen_level = ? WHERE id = ?', [$h[$hid] ?? 1, $hid]); // a new mix isn't a level-up
        out(['state' => gt_state($u)]);

    case 'hero_remove':
        $u = need_user();
        gt_exec('DELETE FROM heroes WHERE id = ? AND user_id = ?', [(int)($in['id'] ?? 0), $u['id']]);
        out(['state' => gt_state($u)]);

    case 'hero_order':
        $u = need_user();
        foreach (array_values((array)($in['ids'] ?? [])) as $i => $id) gt_exec('UPDATE heroes SET sort = ? WHERE id = ? AND user_id = ?', [$i, (int)$id, $u['id']]);
        out(['state' => gt_state($u)]);

    // ---------- Notifications ----------
    case 'push_subscribe':
        $u = need_user();
        $ep = (string)($in['endpoint'] ?? '');
        $p = (string)($in['keys']['p256dh'] ?? '');
        $au = (string)($in['keys']['auth'] ?? '');
        if (!preg_match('#^https://[^\s]+$#', $ep) || strlen($ep) > 1000 || !$p || !$au) gt_fail('That push subscription looks wrong.');
        gt_exec('DELETE FROM push_subs WHERE endpoint = ?', [$ep]);
        gt_exec('INSERT INTO push_subs (user_id, endpoint, p256dh, auth, device, created_at) VALUES (?,?,?,?,?,?)', [$u['id'], $ep, $p, $au, str_in($in, 'device', 80), date('c')]);
        out(['ok' => true, 'devices' => (int)gt_val('SELECT COUNT(*) FROM push_subs WHERE user_id = ?', [$u['id']])]);

    case 'push_unsubscribe':
        $u = need_user();
        gt_exec('DELETE FROM push_subs WHERE endpoint = ? AND user_id = ?', [(string)($in['endpoint'] ?? ''), $u['id']]);
        out(['ok' => true]);

    case 'push_test':
        $u = need_user();
        $q = gt_quote();
        $n = gt_push_user((int)$u['id'], ['title' => 'Test check-in ⚡', 'body' => '“' . $q['text'] . '” — ' . $q['who'], 'url' => './#/', 'tag' => 'test']);
        $err = gt_val('SELECT last_error FROM push_subs WHERE user_id = ? AND last_error IS NOT NULL ORDER BY id DESC LIMIT 1', [$u['id']]);
        out(['sent' => $n, 'error' => $n ? null : ($err ?: 'No devices have notifications turned on yet.')]);

    // ---------- Settings ----------
    case 'settings_save':
        $u = need_user();
        $name = str_in($in, 'name', 40) ?: $u['name'];
        $username = str_in($in, 'username', 32) ?: $u['username'];
        if (strtolower($username) !== strtolower((string)$u['username'])) check_username($username, (int)$u['id']);
        $tz = gt_valid_tz($in['tz'] ?? '') ? $in['tz'] : $u['tz'];
        $gender = array_key_exists('gender', $in) ? (in_array($in['gender'], ['male', 'female'], true) ? $in['gender'] : '') : $u['gender'];
        gt_exec('UPDATE users SET name=?, username=?, tz=?, quiet_from=?, quiet_to=?, gender=?, onboarded=1 WHERE id=?',
            [$name, $username, $tz, hm_in($in['quiet_from'] ?? '', $u['quiet_from']), hm_in($in['quiet_to'] ?? '', $u['quiet_to']), $gender, $u['id']]);
        if ($gender !== $u['gender']) gt_apply_gender((int)$u['id']);
        out(['state' => gt_state(gt_one('SELECT * FROM users WHERE id = ?', [$u['id']]))]);

    case 'password':
        $u = need_user();
        gt_rate_check();
        if (!password_verify((string)($in['current'] ?? ''), (string)$u['hash'])) { gt_rate_note(); gt_fail('Your current password isn\'t right.', 403); }
        check_password((string)($in['new'] ?? ''));
        gt_exec('UPDATE users SET hash = ?, must_change = 0 WHERE id = ?', [password_hash((string)$in['new'], PASSWORD_DEFAULT), $u['id']]);
        // Sign out every other device.
        gt_exec('DELETE FROM sessions WHERE user_id = ?', [$u['id']]);
        gt_start_session((int)$u['id']);
        out(['ok' => true]);

    // ---------- Sharing and teams ----------
    case 'share_category':
        $u = need_user();
        gt_exec('UPDATE categories SET shared = ? WHERE id = ? AND user_id = ?', [empty($in['shared']) ? 0 : 1, (int)($in['id'] ?? 0), $u['id']]);
        out(['state' => gt_state($u)]);

    case 'share_goal':
        $u = need_user();
        gt_exec('UPDATE goals SET hidden = ? WHERE id = ? AND user_id = ?', [empty($in['hidden']) ? 0 : 1, (int)($in['id'] ?? 0), $u['id']]);
        out(['state' => gt_state($u)]);

    case 'teams':
        $u = need_user();
        out(['teams' => gt_teams_for((int)$u['id'])]);

    case 'team_create':
        $u = need_user();
        $name = str_in($in, 'name', 40);
        if ($name === '') gt_fail('Give the team a name.');
        $emoji = str_in($in, 'emoji', 16) ?: '🛡️';
        if ((int)gt_val('SELECT COUNT(*) FROM teams WHERE created_by = ?', [$u['id']]) >= 20) gt_fail('That\'s a lot of teams already.');
        gt_exec('INSERT INTO teams (name, emoji, code, created_by, created_at) VALUES (?, ?, ?, ?, ?)', [$name, $emoji, gt_team_code(), $u['id'], date('c')]);
        $tid = (int)db()->lastInsertId();
        gt_exec('INSERT INTO team_members (team_id, user_id, joined_at) VALUES (?, ?, ?)', [$tid, $u['id'], date('c')]);
        out(['id' => $tid, 'teams' => gt_teams_for((int)$u['id'])]);

    case 'team_join':
        $u = need_user();
        gt_rate_check();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['code'] ?? '')));
        $t = gt_one('SELECT * FROM teams WHERE code = ?', [$code]);
        if (!$t) { gt_rate_note(); gt_fail('No team has that code. Check it and try again.'); }
        gt_exec('INSERT OR IGNORE INTO team_members (team_id, user_id, joined_at) VALUES (?, ?, ?)', [$t['id'], $u['id'], date('c')]);
        out(['id' => (int)$t['id'], 'teams' => gt_teams_for((int)$u['id'])]);

    case 'team_rename':
        $u = need_user();
        $name = str_in($in, 'name', 40);
        if ($name === '') gt_fail('Give the team a name.');
        gt_exec('UPDATE teams SET name = ?, emoji = ? WHERE id = ? AND created_by = ?', [$name, str_in($in, 'emoji', 16) ?: '🛡️', (int)($in['id'] ?? 0), $u['id']]);
        out(['teams' => gt_teams_for((int)$u['id'])]);

    case 'team_leave':
        $u = need_user();
        $tid = (int)($in['id'] ?? 0);
        gt_exec('DELETE FROM team_members WHERE team_id = ? AND user_id = ?', [$tid, $u['id']]);
        if (!gt_val('SELECT 1 FROM team_members WHERE team_id = ?', [$tid])) gt_exec('DELETE FROM teams WHERE id = ?', [$tid]);
        out(['teams' => gt_teams_for((int)$u['id'])]);

    case 'team_goal_save':
        $u = need_user();
        $title = str_in($in, 'title', 80);
        if ($title === '') gt_fail('Name the team goal.');
        $cad = in_array($in['cadence'] ?? '', ['daily', 'weekly', 'monthly', 'annual'], true) ? $in['cadence'] : 'weekly';
        $target = max(1, min(1000, (int)($in['target'] ?? 1)));
        $emoji = str_in($in, 'emoji', 16) ?: '🎯';
        $gid = (int)($in['id'] ?? 0);
        if ($gid) {
            gt_team_goal_for($gid, (int)$u['id']);
            gt_exec('UPDATE team_goals SET title = ?, emoji = ?, cadence = ?, target = ? WHERE id = ?', [$title, $emoji, $cad, $target, $gid]);
        } else {
            $tid = (int)($in['team_id'] ?? 0);
            if (!gt_val('SELECT 1 FROM team_members WHERE team_id = ? AND user_id = ?', [$tid, $u['id']])) gt_fail('You are not on that team.', 403);
            if ((int)gt_val('SELECT COUNT(*) FROM team_goals WHERE team_id = ? AND archived = 0', [$tid]) >= 30) gt_fail('That team has a lot of goals already.');
            gt_exec('INSERT INTO team_goals (team_id, title, emoji, cadence, target, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$tid, $title, $emoji, $cad, $target, $u['id'], date('c')]);
        }
        out(['teams' => gt_teams_for((int)$u['id']), 'state' => gt_state($u)]);

    case 'team_goal_log':
        $u = need_user();
        $g = gt_team_goal_for((int)($in['id'] ?? 0), (int)$u['id']);
        $today = gt_now($u)->format('Y-m-d');
        if (($in['delta'] ?? 1) < 0) {
            gt_exec('DELETE FROM team_goal_logs WHERE id = (SELECT id FROM team_goal_logs WHERE team_goal_id = ? AND user_id = ? AND day = ? ORDER BY id DESC LIMIT 1)', [$g['id'], $u['id'], $today]);
        } else {
            if ((int)gt_val('SELECT COUNT(*) FROM team_goal_logs WHERE team_goal_id = ? AND user_id = ? AND day = ?', [$g['id'], $u['id'], $today]) >= 50) gt_fail('That is a lot for one day.');
            gt_exec('INSERT INTO team_goal_logs (team_goal_id, user_id, day, created_at) VALUES (?, ?, ?, ?)', [$g['id'], $u['id'], $today, date('c')]);
        }
        out(['teams' => gt_teams_for((int)$u['id']), 'state' => gt_state($u)]);

    case 'team_goal_remove':
        $u = need_user();
        $g = gt_team_goal_for((int)($in['id'] ?? 0), (int)$u['id']);
        gt_exec('UPDATE team_goals SET archived = 1 WHERE id = ?', [$g['id']]);
        out(['teams' => gt_teams_for((int)$u['id']), 'state' => gt_state($u)]);

    case 'team_member':
        $u = need_user();
        $mid = (int)($in['user_id'] ?? 0);
        if (!gt_teammates($u['id'], $mid)) gt_fail('You can only see people on your teams.', 403);
        out(['view' => gt_public_view($mid)]);

    // ---------- Family (owner only) ----------
    case 'members':
        $u = need_user();
        if (!$u['is_owner']) gt_fail('Only the owner can do that.', 403);
        $list = [];
        foreach (gt_all('SELECT id, username, name, is_owner, hash IS NOT NULL AS joined, last_login, created_at FROM users WHERE active = 1 ORDER BY id') as $m) {
            $m['level_xp'] = (int)gt_val('SELECT COALESCE(SUM(xp), 0) FROM completions WHERE user_id = ?', [$m['id']]);
            $list[] = $m;
        }
        out(['members' => $list]);

    case 'member_invite':
        $u = need_user();
        if (!$u['is_owner']) gt_fail('Only the owner can do that.', 403);
        $name = str_in($in, 'name', 40);
        if ($name === '') gt_fail('Who are you inviting?');
        gt_exec('INSERT INTO users (username, name, hash, created_at) VALUES (NULL, ?, NULL, ?)', [$name, date('c')]);
        $tok = gt_new_token((int)db()->lastInsertId(), 'invite', 14);
        out(['token' => $tok]);

    case 'member_link':
        $u = need_user();
        if (!$u['is_owner']) gt_fail('Only the owner can do that.', 403);
        $m = gt_one('SELECT * FROM users WHERE id = ? AND active = 1', [(int)($in['id'] ?? 0)]);
        if (!$m) gt_fail('Not found.', 404);
        $kind = $m['hash'] ? 'reset' : 'invite';
        out(['token' => gt_new_token((int)$m['id'], $kind, $kind === 'invite' ? 14 : 2), 'kind' => $kind]);

    case 'member_remove':
        $u = need_user();
        if (!$u['is_owner']) gt_fail('Only the owner can do that.', 403);
        $id = (int)($in['id'] ?? 0);
        if ($id === (int)$u['id']) gt_fail('You can\'t remove yourself.');
        gt_exec('DELETE FROM users WHERE id = ? AND is_owner = 0', [$id]);
        out(['ok' => true]);

    default:
        gt_fail('Unknown action.', 404);
    }
} catch (GtError $e) {
    out(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('hero-goals: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    out(['error' => 'Something went wrong on the server. Try again in a moment.'], 500);
}
