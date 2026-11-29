<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/quotes.php';
require_once __DIR__ . '/heroes.php';
require_once __DIR__ . '/logic.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/teams.php';
require_once __DIR__ . '/status.php';
require_once __DIR__ . '/ai.php';

function gt_is_https() {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    return ($_SERVER['SERVER_PORT'] ?? '') == 443;
}
function gt_is_local() {
    $h = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($h, ['localhost', '127.0.0.1'], true);
}
function gt_web_headers() {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, private');
    if (GT_FORCE_HTTPS && !gt_is_https() && !gt_is_local() && PHP_SAPI !== 'cli') {
        header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
}

function gt_dir() {
    static $dir = null;
    if ($dir === null) {
        $dir = gt_data_dir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
    }
    return $dir;
}

class GtError extends Exception {
    public $status;
    function __construct($msg, $status = 400) { parent::__construct($msg); $this->status = $status; }
}
function gt_fail($msg, $status = 400) { throw new GtError($msg, $status); }

function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        gt_fail('This server\'s PHP is missing SQLite (pdo_sqlite). In cPanel, open "Select PHP Version" and turn on pdo_sqlite.', 500);
    }
    $pdo = new PDO('sqlite:' . gt_dir() . '/goals.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_TIMEOUT, 15);
    $pdo->exec('PRAGMA foreign_keys = ON');
    gt_schema($pdo);
    return $pdo;
}

function gt_schema(PDO $pdo) {
    $ver = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($ver === 1) { gt_migrate_2($pdo); $ver = 2; }
    if ($ver === 2) { gt_migrate_3($pdo); $ver = 3; }
    if ($ver === 3) { gt_migrate_4($pdo); $ver = 4; }
    if ($ver === 4) { gt_migrate_5($pdo); $ver = 5; }
    if ($ver === 5) { gt_migrate_6($pdo); $ver = 6; }
    if ($ver === 6) { gt_migrate_7($pdo); $ver = 7; }
    if ($ver === 7) { gt_migrate_8($pdo); $ver = 8; }
    if ($ver === 8) { $pdo->exec('UPDATE heroes SET seen_level = 1'); $pdo->exec('PRAGMA user_version = 9'); $ver = 9; } // levels now come from hero status
    if ($ver === 9) { gt_migrate_10($pdo); $ver = 10; }
    if ($ver === 10) { gt_migrate_11($pdo); $ver = 11; }
    if ($ver === 11) { gt_migrate_12($pdo); $ver = 12; }
    if ($ver === 12) { $pdo->exec("UPDATE heroes SET ranks = replace(ranks, '\"Wonder\"]', '\"Wonder Woman\"]') WHERE preset = 'wonder'"); $pdo->exec('PRAGMA user_version = 13'); $ver = 13; } // top rank is Wonder Woman
    if ($ver === 13) { gt_migrate_14($pdo); $ver = 14; }
    if ($ver === 14) { gt_migrate_15($pdo); $ver = 15; }
    if ($ver >= 1) return;
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT,
        name TEXT NOT NULL DEFAULT '',
        hash TEXT,
        is_owner INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        must_change INTEGER NOT NULL DEFAULT 0,
        gender TEXT NOT NULL DEFAULT '',
        tz TEXT NOT NULL DEFAULT '" . GT_DEFAULT_TZ . "',
        quiet_from TEXT NOT NULL DEFAULT '22:00',
        quiet_to TEXT NOT NULL DEFAULT '07:00',
        onboarded INTEGER NOT NULL DEFAULT 0,
        remind_last INTEGER,
        created_at TEXT NOT NULL,
        last_login TEXT
    );
    CREATE UNIQUE INDEX IF NOT EXISTS users_username ON users(lower(username));
    CREATE TABLE IF NOT EXISTS sessions (
        hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        expires INTEGER NOT NULL,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS tokens (
        hash TEXT PRIMARY KEY,
        kind TEXT NOT NULL,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        expires INTEGER NOT NULL,
        used_at TEXT,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        name TEXT NOT NULL,
        emoji TEXT NOT NULL DEFAULT '⭐',
        color TEXT NOT NULL DEFAULT '#38bdf8',
        parent_id INTEGER,
        reminder TEXT,
        sort INTEGER NOT NULL DEFAULT 0,
        archived INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS goals (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        category_id INTEGER NOT NULL REFERENCES categories(id),
        title TEXT NOT NULL,
        why TEXT NOT NULL DEFAULT '',
        cadence TEXT NOT NULL DEFAULT 'daily',
        days INTEGER NOT NULL DEFAULT 127,
        target INTEGER NOT NULL DEFAULT 1,
        points INTEGER NOT NULL DEFAULT 10,
        reminder TEXT,
        sort INTEGER NOT NULL DEFAULT 0,
        archived INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS goals_user ON goals(user_id, archived);
    CREATE TABLE IF NOT EXISTS completions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        goal_id INTEGER NOT NULL REFERENCES goals(id) ON DELETE CASCADE,
        category_id INTEGER NOT NULL,
        day TEXT NOT NULL,
        period TEXT NOT NULL,
        xp INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    );
    CREATE INDEX IF NOT EXISTS completions_goal ON completions(goal_id, period);
    CREATE INDEX IF NOT EXISTS completions_user ON completions(user_id, day);
    CREATE TABLE IF NOT EXISTS heroes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        preset TEXT,
        name TEXT NOT NULL,
        meter TEXT NOT NULL DEFAULT '',
        emoji TEXT NOT NULL DEFAULT '⭐',
        icon TEXT NOT NULL DEFAULT 'star',
        color TEXT NOT NULL,
        color2 TEXT NOT NULL,
        tagline TEXT NOT NULL DEFAULT '',
        ranks TEXT NOT NULL,
        icons TEXT,
        sort INTEGER NOT NULL DEFAULT 0,
        seen_level INTEGER NOT NULL DEFAULT 1,
        archived INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS hero_mix (
        hero_id INTEGER NOT NULL REFERENCES heroes(id) ON DELETE CASCADE,
        category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
        pct INTEGER NOT NULL,
        PRIMARY KEY (hero_id, category_id)
    );
    CREATE TABLE IF NOT EXISTS checkins (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        goal_id INTEGER NOT NULL REFERENCES goals(id) ON DELETE CASCADE,
        day TEXT NOT NULL,
        kind TEXT NOT NULL DEFAULT 'scheduled',
        status TEXT NOT NULL DEFAULT 'pending',
        quote_id INTEGER NOT NULL,
        created_at INTEGER NOT NULL,
        answered_at INTEGER,
        followup_at INTEGER,
        followup_sent INTEGER NOT NULL DEFAULT 0
    );
    CREATE INDEX IF NOT EXISTS checkins_user ON checkins(user_id, day, status);
    CREATE INDEX IF NOT EXISTS checkins_follow ON checkins(followup_at, followup_sent);
    CREATE TABLE IF NOT EXISTS push_subs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        endpoint TEXT NOT NULL UNIQUE,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        device TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        last_ok TEXT,
        last_error TEXT,
        fails INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS attempts (ip TEXT NOT NULL, at INTEGER NOT NULL);
    CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
    ");
    $pdo->exec('PRAGMA user_version = 7');
    gt_migrate_8($pdo);
    gt_migrate_10($pdo);
    gt_migrate_11($pdo);
    gt_migrate_12($pdo);
    gt_migrate_14($pdo);
    gt_migrate_15($pdo);
}

// v10: "do it later" on a goal hides it until a given day.
function gt_migrate_10(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(goals)')->fetchAll(), 'name');
    if (!in_array('later_until', $cols, true)) $pdo->exec('ALTER TABLE goals ADD COLUMN later_until TEXT');
    $pdo->exec('PRAGMA user_version = 10');
}

// v2: custom art for Bond (suit, car, pistol; no martini) and a Christus statue for Jesus.
function gt_migrate_2(PDO $pdo) {
    $cat = gt_hero_catalog();
    $pdo->prepare("UPDATE heroes SET emoji = ? WHERE preset = 'bond' AND emoji = '🍸'")->execute([$cat['bond']['emoji']]);
    $pdo->prepare("UPDATE heroes SET tagline = ? WHERE preset = 'bond' AND tagline = 'Shaken, not stirred.'")->execute([$cat['bond']['tagline']]);
    $pdo->prepare("UPDATE heroes SET ranks = ? WHERE preset = 'bond' AND ranks LIKE '%Shaken Not Stirred%'")->execute([json_encode($cat['bond']['ranks'])]);
    $pdo->prepare("UPDATE heroes SET emoji = ? WHERE preset = 'jesus' AND emoji = '✝️'")->execute([$cat['jesus']['emoji']]);
    $pdo->exec('PRAGMA user_version = 2');
}

// v7: the Walt Disney Meter becomes the Dreamer Meter, with Walt Disney on top.
function gt_migrate_7(PDO $pdo) {
    $pdo->exec('PRAGMA user_version = 7');
    $d = gt_hero_catalog()['disney'];
    $pdo->prepare("UPDATE heroes SET name = ?, meter = ?, tagline = ?, ranks = ? WHERE preset = 'disney' AND name = 'Walt Disney'")
        ->execute([$d['name'], $d['meter'], $d['tagline'], json_encode($d['ranks'])]);
    $pdo->prepare("UPDATE heroes SET icons = ? WHERE preset = 'disney' AND icons IS NOT NULL")->execute([json_encode($d['icons'], JSON_UNESCAPED_UNICODE)]);
}

// v6: Honor category and hero, his/hers hero versions, Santa = courage and
// kindness, and the Good Samaritan without the donkey.
function gt_migrate_6(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('gender', $cols, true)) $pdo->exec("ALTER TABLE users ADD COLUMN gender TEXT NOT NULL DEFAULT ''");
    $pdo->exec('PRAGMA user_version = 6');
    $cat = gt_hero_catalog();
    foreach ($pdo->query('SELECT id FROM users')->fetchAll() as $u) {
        $uid = (int)$u['id'];
        $st = $pdo->prepare("SELECT id FROM categories WHERE user_id = ? AND lower(name) = 'honor'");
        $st->execute([$uid]);
        $honor = $st->fetchColumn();
        $hasCats = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE user_id = ?');
        $hasCats->execute([$uid]);
        if (!$honor && $hasCats->fetchColumn()) {
            $pdo->prepare("INSERT INTO categories (user_id, name, emoji, color, reminder, sort) VALUES (?, 'Honor', '⚔️', '#d4a64a', ?, 99)")
                ->execute([$uid, json_encode(gt_default_reminder())]);
            $honor = (int)$pdo->lastInsertId();
        }
        $st = $pdo->prepare("SELECT 1 FROM heroes WHERE user_id = ? AND preset = 'honor'");
        $st->execute([$uid]);
        if ($honor && !$st->fetchColumn()) gt_add_preset_hero($uid, 'honor');
        if ($honor) {
            foreach ($pdo->query("SELECT id FROM heroes WHERE preset = 'santa' AND user_id = $uid")->fetchAll() as $h) {
                $pdo->prepare('INSERT OR IGNORE INTO hero_mix (hero_id, category_id, pct) VALUES (?, ?, 25)')->execute([$h['id'], $honor]);
            }
        }
    }
    $s = $cat['santa'];
    $pdo->prepare("UPDATE heroes SET ranks = ?, tagline = ? WHERE preset = 'santa' AND name = 'Santa Claus'")->execute([json_encode($s['ranks']), $s['tagline']]);
    $pdo->prepare("UPDATE heroes SET icons = ? WHERE preset = 'santa' AND icons IS NOT NULL")->execute([json_encode($s['icons'], JSON_UNESCAPED_UNICODE)]);
    $pdo->prepare("UPDATE heroes SET icons = ? WHERE preset = 'jesus' AND icons IS NOT NULL")->execute([json_encode($cat['jesus']['icons'], JSON_UNESCAPED_UNICODE)]);
}

// Switch someone's gallery heroes to the his or hers version (heroes they
// renamed themselves are left alone).
function gt_apply_gender($uid) {
    $u = gt_one('SELECT gender FROM users WHERE id = ?', [$uid]);
    $mine = gt_hero_catalog_for($u['gender'] ?? '');
    $his = gt_hero_catalog_for('male');
    $hers = gt_hero_catalog_for('female');
    foreach (gt_all('SELECT * FROM heroes WHERE user_id = ? AND preset IS NOT NULL', [$uid]) as $h) {
        $k = $h['preset'];
        if (!isset($mine[$k]) || $his[$k]['name'] === $hers[$k]['name'] && $his[$k]['ranks'] === $hers[$k]['ranks']) continue;
        if (!in_array($h['name'], [$his[$k]['name'], $hers[$k]['name']], true)) continue;
        $c = $mine[$k];
        gt_exec('UPDATE heroes SET name = ?, meter = ?, emoji = ?, color = ?, color2 = ?, tagline = ?, ranks = ?, icons = CASE WHEN icons IS NULL THEN NULL ELSE ? END WHERE id = ?',
            [$c['name'], $c['meter'], $c['emoji'], $c['color'], $c['color2'], $c['tagline'], json_encode($c['ranks']), json_encode($c['icons'], JSON_UNESCAPED_UNICODE), $h['id']]);
    }
}

// v5: a broader, more playful path for the Jesus Meter.
function gt_migrate_5(PDO $pdo) {
    $j = gt_hero_catalog()['jesus'];
    $pdo->prepare("UPDATE heroes SET icons = ? WHERE preset = 'jesus' AND icons IS NOT NULL")->execute([json_encode($j['icons'], JSON_UNESCAPED_UNICODE)]);
    $pdo->prepare("UPDATE heroes SET ranks = ? WHERE preset = 'jesus' AND ranks LIKE '%Fisher of Men%'")->execute([json_encode($j['ranks'])]);
    $pdo->prepare("UPDATE heroes SET tagline = ? WHERE preset = 'jesus' AND tagline = 'Love one another.'")->execute([$j['tagline']]);
    $pdo->exec('PRAGMA user_version = 5');
}

// v4: sub-categories. "Sexual" becomes "Connection", with Romance,
// Sexuality and Communication under it.
function gt_migrate_4(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
    if (!in_array('parent_id', $cols, true)) $pdo->exec('ALTER TABLE categories ADD COLUMN parent_id INTEGER');
    $pdo->exec("UPDATE categories SET name = 'Connection', emoji = '💞' WHERE name = 'Sexual' AND parent_id IS NULL");
    $pdo->exec('PRAGMA user_version = 4');
    foreach ($pdo->query('SELECT id FROM users')->fetchAll() as $u) gt_add_default_subs($pdo, (int)$u['id']);
}

function gt_add_default_subs(PDO $pdo, $uid) {
    foreach (gt_default_subcategories() as [$parent, $name, $emoji]) {
        $st = $pdo->prepare('SELECT id, color FROM categories WHERE user_id = ? AND lower(name) = lower(?) AND parent_id IS NULL AND archived = 0');
        $st->execute([$uid, $parent]);
        $p = $st->fetch();
        if (!$p) continue;
        $st = $pdo->prepare('SELECT 1 FROM categories WHERE user_id = ? AND lower(name) = lower(?)');
        $st->execute([$uid, $name]);
        if ($st->fetchColumn()) continue;
        $pdo->prepare('INSERT INTO categories (user_id, name, emoji, color, parent_id, reminder, sort) VALUES (?, ?, ?, ?, ?, NULL, 100)')
            ->execute([$uid, $name, $emoji, $p['color'], $p['id']]);
    }
}

// v3: hero pictures that evolve at every level.
function gt_migrate_3(PDO $pdo) {
    $cols = array_column($pdo->query('PRAGMA table_info(heroes)')->fetchAll(), 'name');
    if (!in_array('icons', $cols, true)) $pdo->exec('ALTER TABLE heroes ADD COLUMN icons TEXT');
    $st = $pdo->prepare('UPDATE heroes SET icons = ? WHERE preset = ? AND icons IS NULL');
    foreach (gt_hero_catalog() as $k => $h) $st->execute([json_encode($h['icons'], JSON_UNESCAPED_UNICODE), $k]);
    $pdo->exec('PRAGMA user_version = 3');
}

function gt_meta($k, $v = null) {
    if ($v === null) {
        $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
        $st->execute([$k]);
        $r = $st->fetchColumn();
        return $r === false ? null : $r;
    }
    db()->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, (string)$v]);
    return $v;
}

function gt_one($sql, $args = []) { $st = db()->prepare($sql); $st->execute($args); return $st->fetch() ?: null; }
function gt_all($sql, $args = []) { $st = db()->prepare($sql); $st->execute($args); return $st->fetchAll(); }
function gt_val($sql, $args = []) { $st = db()->prepare($sql); $st->execute($args); return $st->fetchColumn(); }
function gt_exec($sql, $args = []) { $st = db()->prepare($sql); $st->execute($args); return $st->rowCount(); }

// ---------- Accounts ----------

// The very first account (the owner) is created from the starting password.
function gt_ensure_owner() {
    if ((int)gt_val('SELECT COUNT(*) FROM users')) return;
    db()->prepare('INSERT INTO users (username, name, hash, is_owner, must_change, created_at) VALUES (?, ?, ?, 1, 1, ?)')
        ->execute([GT_OWNER_USERNAME, 'Mark', GT_OWNER_INITIAL_HASH, date('c')]);
    gt_setup_user((int)db()->lastInsertId());
}

// Starter categories and heroes for a new person.
function gt_setup_user($uid, $heroKeys = null) {
    $pdo = db();
    if (!(int)gt_val('SELECT COUNT(*) FROM categories WHERE user_id = ?', [$uid])) {
        $i = 0;
        foreach (gt_default_categories() as [$name, $emoji, $color]) {
            $pdo->prepare('INSERT INTO categories (user_id, name, emoji, color, reminder, sort) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$uid, $name, $emoji, $color, json_encode(gt_default_reminder()), $i++]);
        }
        gt_add_default_subs($pdo, $uid);
        gt_default_privacy($uid);
    }
    if (!(int)gt_val('SELECT COUNT(*) FROM heroes WHERE user_id = ?', [$uid])) {
        foreach ($heroKeys ?? gt_default_heroes() as $key) gt_add_preset_hero($uid, $key);
    }
}

function gt_add_preset_hero($uid, $key) {
    $gender = (string)gt_val('SELECT gender FROM users WHERE id = ?', [$uid]);
    $cat = gt_hero_catalog_for($gender)[$key] ?? null;
    if (!$cat) gt_fail('Unknown hero.');
    $sort = (int)gt_val('SELECT COALESCE(MAX(sort), -1) + 1 FROM heroes WHERE user_id = ?', [$uid]);
    db()->prepare('INSERT INTO heroes (user_id, preset, name, meter, emoji, icon, color, color2, tagline, ranks, icons, sort) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$uid, $key, $cat['name'], $cat['meter'], $cat['emoji'], $cat['icon'], $cat['color'], $cat['color2'], $cat['tagline'], json_encode($cat['ranks']), json_encode($cat['icons'], JSON_UNESCAPED_UNICODE), $sort]);
    $hid = (int)db()->lastInsertId();
    $cats = [];
    foreach (gt_all('SELECT id, name FROM categories WHERE user_id = ? AND archived = 0', [$uid]) as $c) $cats[strtolower($c['name'])] = (int)$c['id'];
    foreach ($cat['mix'] as $name => $pct) {
        if (isset($cats[strtolower($name)])) {
            db()->prepare('INSERT INTO hero_mix (hero_id, category_id, pct) VALUES (?, ?, ?)')->execute([$hid, $cats[strtolower($name)], $pct]);
        }
    }
    return $hid;
}

function gt_client_ip() { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

function gt_rate_check() {
    $now = time();
    gt_exec('DELETE FROM attempts WHERE at < ?', [$now - 3600]);
    $mine = (int)gt_val('SELECT COUNT(*) FROM attempts WHERE ip = ? AND at > ?', [gt_client_ip(), $now - 900]);
    $all = (int)gt_val('SELECT COUNT(*) FROM attempts WHERE at > ?', [$now - 3600]);
    if ($mine >= 5 || $all >= 25) gt_fail('Too many tries. Wait 15 minutes and try again.', 429);
}
function gt_rate_note() { gt_exec('INSERT INTO attempts (ip, at) VALUES (?, ?)', [gt_client_ip(), time()]); }

function gt_base_path() {
    $p = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($p, '/') . '/';
}

function gt_cookie($value, $expires) {
    setcookie('hero_goals', $value, [
        'expires' => $expires,
        'path' => gt_base_path(),
        'secure' => gt_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function gt_start_session($uid) {
    $tok = bin2hex(random_bytes(32));
    $exp = time() + GT_SESSION_DAYS * 86400;
    gt_exec('INSERT INTO sessions (hash, user_id, expires, created_at) VALUES (?, ?, ?, ?)', [hash('sha256', $tok), $uid, $exp, date('c')]);
    gt_exec('DELETE FROM sessions WHERE expires < ?', [time()]);
    gt_cookie($tok, $exp);
}

function gt_current_user() {
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    $tok = $_COOKIE['hero_goals'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $tok)) return null;
    $h = hash('sha256', $tok);
    $s = gt_one('SELECT * FROM sessions WHERE hash = ? AND expires > ?', [$h, time()]);
    if (!$s) return null;
    $u = gt_one('SELECT * FROM users WHERE id = ? AND active = 1', [$s['user_id']]);
    if ($u && $s['expires'] - time() < (GT_SESSION_DAYS - 7) * 86400) {
        // Slide the expiry forward about once a week.
        $exp = time() + GT_SESSION_DAYS * 86400;
        gt_exec('UPDATE sessions SET expires = ? WHERE hash = ?', [$exp, $h]);
        gt_cookie($tok, $exp);
    }
    return $u;
}

function gt_end_session() {
    $tok = $_COOKIE['hero_goals'] ?? '';
    if ($tok) gt_exec('DELETE FROM sessions WHERE hash = ?', [hash('sha256', $tok)]);
    gt_cookie('', time() - 3600);
}

function gt_new_token($uid, $kind, $days = 7) {
    $tok = bin2hex(random_bytes(24));
    gt_exec('DELETE FROM tokens WHERE user_id = ? AND kind = ? AND used_at IS NULL', [$uid, $kind]);
    gt_exec('INSERT INTO tokens (hash, kind, user_id, expires, created_at) VALUES (?, ?, ?, ?, ?)', [hash('sha256', $tok), $kind, $uid, time() + $days * 86400, date('c')]);
    return $tok;
}
function gt_find_token($tok) {
    if (!preg_match('/^[a-f0-9]{48}$/', (string)$tok)) return null;
    return gt_one('SELECT t.*, u.name, u.username FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.hash = ? AND t.used_at IS NULL AND t.expires > ? AND u.active = 1', [hash('sha256', $tok), time()]);
}

function gt_valid_tz($tz) {
    return in_array($tz, DateTimeZone::listIdentifiers(), true);
}
