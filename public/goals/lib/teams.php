<?php
// Sharing and teams. Each person picks which categories (and goals) teammates
// may see; teams pool everyone's shared XP into a team score.

// v8: share flags, teams and team members.
function gt_migrate_8(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
    if (!in_array('shared', $cols, true)) $pdo->exec('ALTER TABLE categories ADD COLUMN shared INTEGER NOT NULL DEFAULT 1');
    $cols = array_column($pdo->query('PRAGMA table_info(goals)')->fetchAll(), 'name');
    if (!in_array('hidden', $cols, true)) $pdo->exec('ALTER TABLE goals ADD COLUMN hidden INTEGER NOT NULL DEFAULT 0');
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS teams (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        emoji TEXT NOT NULL DEFAULT '🛡️',
        code TEXT NOT NULL UNIQUE,
        created_by INTEGER NOT NULL,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS team_members (
        team_id INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        joined_at TEXT NOT NULL,
        PRIMARY KEY (team_id, user_id)
    );
    ");
    // Connection (romance, sexuality...) starts private for everyone.
    $pdo->exec("UPDATE categories SET shared = 0 WHERE lower(name) = 'connection' OR parent_id IN (SELECT id FROM categories WHERE lower(name) = 'connection')");
    $pdo->exec('PRAGMA user_version = 8');
}

function gt_default_privacy($uid) {
    gt_exec("UPDATE categories SET shared = 0 WHERE user_id = ? AND (lower(name) = 'connection' OR parent_id IN (SELECT id FROM categories WHERE user_id = ? AND lower(name) = 'connection'))", [$uid, $uid]);
}

// Category ids a person lets teammates see (a sub-category needs its main one shared too).
function gt_visible_cats($uid) {
    $cats = gt_all('SELECT id, parent_id, shared FROM categories WHERE user_id = ? AND archived = 0', [$uid]);
    $shared = [];
    foreach ($cats as $c) $shared[(int)$c['id']] = (int)$c['shared'] === 1;
    $out = [];
    foreach ($cats as $c) {
        $id = (int)$c['id'];
        $p = $c['parent_id'] ? (int)$c['parent_id'] : null;
        if ($shared[$id] && (!$p || !empty($shared[$p]))) $out[] = $id;
    }
    return $out;
}

function gt_teammates($a, $b) {
    if ((int)$a === (int)$b) return true;
    return (bool)gt_val('SELECT 1 FROM team_members x JOIN team_members y ON y.team_id = x.team_id WHERE x.user_id = ? AND y.user_id = ?', [$a, $b]);
}

// XP from shared goals: this week (last 7 days in their time zone) and all time.
function gt_shared_xp($uid) {
    $vis = gt_visible_cats($uid);
    if (!$vis) return ['week' => 0, 'total' => 0];
    $u = gt_one('SELECT * FROM users WHERE id = ?', [$uid]);
    $weekAgo = gt_now($u)->modify('-6 days')->format('Y-m-d');
    $in = implode(',', array_map('intval', $vis));
    $hidden = 'AND goal_id NOT IN (SELECT id FROM goals WHERE user_id = ' . (int)$uid . ' AND hidden = 1)';
    return [
        'week' => (int)gt_val("SELECT COALESCE(SUM(xp), 0) FROM completions WHERE user_id = ? AND category_id IN ($in) $hidden AND day >= ?", [$uid, $weekAgo]),
        'total' => (int)gt_val("SELECT COALESCE(SUM(xp), 0) FROM completions WHERE user_id = ? AND category_id IN ($in) $hidden", [$uid]),
    ];
}

function gt_team_code() {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $c = '';
        for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    } while (gt_val('SELECT 1 FROM teams WHERE code = ?', [$c]));
    return $c;
}

function gt_teams_for($uid) {
    $out = [];
    foreach (gt_all('SELECT t.* FROM teams t JOIN team_members m ON m.team_id = t.id WHERE m.user_id = ? ORDER BY t.id', [$uid]) as $t) {
        $members = [];
        $week = 0; $total = 0;
        foreach (gt_all('SELECT u.id, u.name, u.username FROM team_members m JOIN users u ON u.id = m.user_id WHERE m.team_id = ? AND u.active = 1 ORDER BY m.joined_at', [$t['id']]) as $m) {
            $xp = gt_shared_xp((int)$m['id']);
            $week += $xp['week'];
            $total += $xp['total'];
            $members[] = ['id' => (int)$m['id'], 'name' => $m['name'] ?: $m['username'], 'me' => (int)$m['id'] === (int)$uid,
                'week_xp' => $xp['week'], 'total_xp' => $xp['total'], 'level' => gt_level($xp['total'])['level']];
        }
        usort($members, function ($a, $b) { return $b['week_xp'] <=> $a['week_xp']; });
        $out[] = [
            'id' => (int)$t['id'], 'name' => $t['name'], 'emoji' => $t['emoji'], 'code' => $t['code'],
            'mine' => (int)$t['created_by'] === (int)$uid, 'week_xp' => $week, 'total_xp' => $total,
            'members' => $members,
        ] + gt_level($total);
    }
    return $out;
}

// What a teammate sees of someone: only shared categories and goals that aren't hidden.
function gt_public_view($uid) {
    $u = gt_one('SELECT * FROM users WHERE id = ? AND active = 1', [$uid]);
    if (!$u) gt_fail('That person is gone.', 404);
    $s = gt_state($u);
    $vis = array_flip(gt_visible_cats($uid));
    $hidden = array_flip(array_map('intval', array_column(gt_all('SELECT id FROM goals WHERE user_id = ? AND hidden = 1', [$uid]), 'id')));
    $cats = array_values(array_filter($s['categories'], function ($c) use ($vis) { return isset($vis[$c['id']]); }));
    $goals = array_values(array_filter($s['goals'], function ($g) use ($vis, $hidden) { return isset($vis[$g['category_id']]) && !isset($hidden[$g['id']]); }));
    $goals = array_map(function ($g) { unset($g['why'], $g['reminder'], $g['snoozed']); return $g; }, $goals);
    $heroes = array_values(array_filter($s['heroes'], function ($h) use ($vis) {
        if (!$h['mix']) return false;
        foreach ($h['mix'] as $m) if (!isset($vis[$m['category_id']])) return false;
        return true;
    }));
    $history = [];
    foreach ($s['history'] as $day => $row) {
        foreach ($row as $cid => $v) if (isset($vis[$cid])) $history[$day][$cid] = $v;
    }
    $cats = array_map(function ($c) { unset($c['reminder']); return $c; }, $cats);
    $xp = gt_shared_xp($uid);
    return [
        'user' => ['id' => (int)$u['id'], 'name' => $u['name'] ?: $u['username']],
        'today' => $s['today'], 'categories' => $cats, 'goals' => $goals, 'heroes' => $heroes,
        'history' => $history, 'week_xp' => $xp['week'], 'total_xp' => $xp['total'],
    ];
}
