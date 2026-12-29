<?php
require __DIR__ . '/config.php';
require __DIR__ . '/interest.php';
require __DIR__ . '/notes.php';

// ---------- Security headers ----------
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin'); // never sent to other sites; lets the browser confirm our own form posts
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

function lc_is_https() {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    return ($_SERVER['SERVER_PORT'] ?? '') == 443;
}
function lc_is_local() {
    $h = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($h, ['localhost', '127.0.0.1'], true);
}

if (FORCE_HTTPS && !lc_is_https() && !lc_is_local() && PHP_SAPI !== 'cli') {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/admin/'), true, 301);
    exit;
}

// ---------- Storage ----------
function lc_dir() {
    static $dir = null;
    if ($dir === null) {
        $dir = lc_data_dir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
    }
    return $dir;
}

function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        lc_fail('This server\'s PHP is missing SQLite (pdo_sqlite). In cPanel, open "Select PHP Version" and turn on pdo_sqlite.');
    }
    $pdo = new PDO('sqlite:' . lc_dir() . '/loans.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('CREATE TABLE IF NOT EXISTS loans (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        borrower TEXT NOT NULL,
        contact TEXT NOT NULL DEFAULT \'\',
        collateral TEXT NOT NULL DEFAULT \'\',
        principal_cents INTEGER NOT NULL,
        rate REAL NOT NULL,
        default_rate REAL,
        method TEXT NOT NULL DEFAULT \'simple\',
        daycount TEXT NOT NULL DEFAULT \'act365\',
        start_date TEXT NOT NULL,
        maturity_date TEXT,
        status TEXT NOT NULL DEFAULT \'active\',
        closed_date TEXT,
        notes TEXT NOT NULL DEFAULT \'\',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS entries (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        loan_id INTEGER NOT NULL REFERENCES loans(id) ON DELETE CASCADE,
        entry_date TEXT NOT NULL,
        type TEXT NOT NULL,
        amount_cents INTEGER NOT NULL,
        note TEXT NOT NULL DEFAULT \'\',
        created_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS entries_loan ON entries(loan_id, entry_date)');
    $cols = array_column($pdo->query('PRAGMA table_info(loans)')->fetchAll(), 'name');
    if (!in_array('share_token', $cols, true)) {
        $pdo->exec('ALTER TABLE loans ADD COLUMN share_token TEXT');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS loans_share ON loans(share_token)');
    }
    if (!in_array('share_code', $cols, true)) {
        $pdo->exec('ALTER TABLE loans ADD COLUMN share_code TEXT');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS loans_share_code ON loans(share_code)');
    }
    foreach (['borrower_email TEXT', 'invited_at TEXT', 'created_by INTEGER', 'lender_id INTEGER'] as $col) {
        if (!in_array(strtok($col, ' '), $cols, true)) $pdo->exec('ALTER TABLE loans ADD COLUMN ' . $col);
    }
    $ecols = array_column($pdo->query('PRAGMA table_info(entries)')->fetchAll(), 'name');
    if (!in_array('created_by', $ecols, true)) $pdo->exec('ALTER TABLE entries ADD COLUMN created_by INTEGER');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT,
        name TEXT NOT NULL DEFAULT \'\',
        hash TEXT,
        is_owner INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1,
        pw_ver INTEGER NOT NULL DEFAULT 1,
        must_change INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        last_login TEXT
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS users_email ON users(lower(email))');
    $ucols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('kpi_off', $ucols, true)) $pdo->exec('ALTER TABLE users ADD COLUMN kpi_off INTEGER NOT NULL DEFAULT 0');
    if (!in_array('role', $ucols, true)) $pdo->exec('ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT \'admin\'');
    $pdo->exec('CREATE TABLE IF NOT EXISTS tokens (
        hash TEXT PRIMARY KEY,
        kind TEXT NOT NULL,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        expires INTEGER NOT NULL,
        used_at TEXT,
        created_at TEXT NOT NULL
    )');
    lc_notes_schema($pdo);
    // The single-password setup from the first version becomes the owner account.
    if (!(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()) {
        $a = lc_json_read('auth.json');
        if ($a && !empty($a['hash'])) {
            $pdo->prepare('INSERT INTO users (email, name, hash, is_owner, pw_ver, must_change, created_at) VALUES (NULL, ?, ?, 1, ?, ?, ?)')
                ->execute(['Mark', $a['hash'], (int)($a['ver'] ?? 1), empty($a['initial']) ? 0 : 1, date('c')]);
        }
    }
    return $pdo;
}

function lc_json_read($name) {
    $f = lc_dir() . '/' . $name;
    if (!is_file($f)) return null;
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : null;
}
function lc_json_write($name, $data) {
    $f = lc_dir() . '/' . $name;
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data), LOCK_EX) === false) lc_fail('Could not write to the data folder. Check that admin/data is writable.');
    @chmod($tmp, 0600);
    rename($tmp, $f);
}

// ---------- Session & auth ----------
function lc_session() {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('mb_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin/',
        'secure' => lc_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // Keep sessions in the private data folder: shared hosting cleans its
    // common session folder on its own schedule, which signs people out early.
    $dir = lc_dir() . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
        ini_set('session.gc_maxlifetime', (string)(IDLE_MINUTES * 60));
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }
    session_start();
}

function lc_password_set() {
    if ((int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) return true;
    $a = lc_json_read('auth.json');
    return $a && !empty($a['hash']);
}

function current_user() {
    static $u = false;
    if ($u !== false) return $u;
    lc_session();
    $u = null;
    if (!empty($_SESSION['uid'])) {
        $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
        $st->execute([(int)$_SESSION['uid']]);
        $u = $st->fetch() ?: null;
    }
    return $u;
}

function lc_logged_in() {
    lc_session();
    if (empty($_SESSION['uid'])) return false;
    $now = time();
    if ($now - ($_SESSION['seen'] ?? 0) > IDLE_MINUTES * 60 || $now - ($_SESSION['born'] ?? 0) > 86400) {
        $_SESSION = [];
        session_regenerate_id(true);
        return false;
    }
    // A password change or removal signs out every other session of that person.
    $u = current_user();
    if (!$u || (int)$u['pw_ver'] !== (int)($_SESSION['ver'] ?? -1)) {
        $_SESSION = [];
        return false;
    }
    $_SESSION['seen'] = $now;
    return true;
}

function require_login() {
    if (!lc_password_set()) { header('Location: setup.php'); exit; }
    if (!lc_logged_in()) { header('Location: login.php'); exit; }
}
// ---------- Lenders ----------
// Invited lenders share this Loan Center but each has a private book of loans.
// loans.lender_id is the lender's user id, or NULL for the admins' own loans.
// Admin pages reach loans only through load_loan(), book_where() and view_where().
// Admins can look at a lender's loans but never change them: load_loan() refuses
// anything but a page view, and pages hide their forms when loan_readonly().
function is_lender($u) { return $u && ($u['role'] ?? 'admin') !== 'admin'; }
function book_id() {
    $u = current_user();
    if (!$u) { http_response_code(403); lc_fail('Please sign in again.'); }
    return is_lender($u) ? (int)$u['id'] : null;
}
function book_where($col = 'lender_id') {
    $b = book_id();
    return $b === null ? "$col IS NULL" : "$col = $b";
}
function lender_loan_count($userId) {
    $st = db()->prepare('SELECT COUNT(*) FROM loans WHERE lender_id = ?');
    $st->execute([(int)$userId]);
    return (int)$st->fetchColumn();
}
// The lender whose loans an admin is looking at (?lender=ID), or null for one's own book.
function viewed_lender() {
    if (!isset($_GET['lender']) || is_lender(current_user())) return null;
    $st = db()->prepare("SELECT * FROM users WHERE id = ? AND role = 'lender'");
    $st->execute([(int)$_GET['lender']]);
    if (!($u = $st->fetch())) { http_response_code(404); lc_fail('Lender not found.'); }
    return $u;
}
function view_where($viewed, $col = 'lender_id') { return $viewed ? "$col = " . (int)$viewed['id'] : book_where($col); }
function loan_readonly($loan) { return ($loan['lender_id'] === null ? null : (int)$loan['lender_id']) !== book_id(); }
// Admin pages that lenders can't open.
function require_admin() {
    require_login();
    if (is_lender(current_user())) { http_response_code(403); lc_fail('This page is only for the site\'s admins.'); }
}
// Who a loan is from, for borrower pages and emails.
function loan_lender($loan) {
    if (!empty($loan['lender_id'])) {
        $st = db()->prepare('SELECT name FROM users WHERE id = ?');
        $st->execute([(int)$loan['lender_id']]);
        $n = trim((string)$st->fetchColumn()) ?: 'your lender';
        return ['name' => $n, 'short' => $n, 'from' => $n === 'your lender' ? '' : $n];
    }
    return ['name' => 'Mark Bitton', 'short' => 'Mark', 'from' => ''];
}

// The KPI Center is part of the same admin area as the loans: every admin can
// open it (lenders never can) unless the owner has turned it off for them.
function kpi_allowed($u) { return $u && !is_lender($u) && (!empty($u['is_owner']) || empty($u['kpi_off'])); }

// One top bar for the whole admin area (KPI Center, loans, settings).
function admin_nav() {
    $u = current_user();
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $links = [];
    if (kpi_allowed($u)) $links['kpi.php'] = 'KPI Center';
    $links['index.php'] = 'Loans';
    if (kpi_allowed($u)) $links['kpi-sync.php'] = 'Connections';
    if (!empty($u['is_owner'])) $links['admins.php'] = 'Admins';
    if (!is_lender($u)) $links['lenders.php'] = 'Lenders';
    $links['password.php'] = 'Account';
    $group = ['loan.php' => 'index.php', 'note.php' => 'index.php', 'export.php' => 'index.php'];
    $here = $group[$here] ?? $here;
    $out = '<header class="top"><div class="wrap top__in"><a class="brand" href="' . (kpi_allowed($u) ? 'kpi.php' : 'index.php') . '"><span class="brand__mark">MB</span> ' . (is_lender($u) ? 'Loan Center' : 'Admin') . '</a><nav>';
    foreach ($links as $href => $label) $out .= '<a href="' . $href . '"' . ($href === $here ? ' class="on"' : '') . '>' . $label . '</a>';
    return $out . '<form method="post" action="logout.php" class="inline">' . csrf_field() . '<button class="link">Sign out</button></form></nav></div></header>';
}

function require_owner() {
    require_login();
    if (empty(current_user()['is_owner'])) { http_response_code(403); lc_fail('Only the account owner can manage admins.'); }
}

function lc_sign_in($user) {
    lc_session();
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$user['id'], 'born' => time(), 'seen' => time(), 'ver' => (int)$user['pw_ver'],
                 'csrf' => bin2hex(random_bytes(32))];
    db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([date('c'), $user['id']]);
}

// One-time links (admin invites, password resets). Only a hash is stored.
function lc_make_token($userId, $kind, $hours) {
    $t = bin2hex(random_bytes(24));
    db()->prepare('DELETE FROM tokens WHERE user_id = ? AND kind = ? AND used_at IS NULL')->execute([$userId, $kind]);
    db()->prepare('INSERT INTO tokens (hash, kind, user_id, expires, created_at) VALUES (?,?,?,?,?)')
        ->execute([hash('sha256', $t), $kind, $userId, time() + $hours * 3600, date('c')]);
    return $t;
}
function lc_find_token($t) {
    if (!is_string($t) || !preg_match('/^[a-f0-9]{48}$/', $t)) return null;
    $st = db()->prepare('SELECT t.*, u.email, u.name, u.role, u.hash AS user_hash FROM tokens t JOIN users u ON u.id = t.user_id
        WHERE t.hash = ? AND t.used_at IS NULL AND t.expires > ? AND u.active = 1');
    $st->execute([hash('sha256', $t), time()]);
    return $st->fetch() ?: null;
}
function site_url($path) {
    $host = $_SERVER['HTTP_HOST'] ?? 'markbitton.com';
    return (lc_is_local() ? 'http://' : 'https://') . $host . $path;
}

// ---------- Email ----------
function lc_valid_email($e) { return (bool)filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $e); }
// $fromName: the lender's name when an invited lender is writing to a borrower.
function lc_mail($to, $subject, $body, $replyTo = '', $fromName = '') {
    if (!lc_valid_email($to)) return false;
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    $from = MAIL_FROM;
    if ($fromName !== '') $from = '=?UTF-8?B?' . base64_encode(mb_strcut(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $fromName), 0, 40)) . '?= <' . MAIL_FROM_ADDRESS . '>';
    $headers = 'From: ' . $from . "\r\n" . 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
    if ($replyTo && lc_valid_email($replyTo)) $headers .= 'Reply-To: ' . $replyTo . "\r\n";
    if (defined('LC_MAIL_LOG')) { // local testing only
        file_put_contents(LC_MAIL_LOG, "To: $to\nSubject: $subject\n$headers\n$body\n-----\n", FILE_APPEND);
        return true;
    }
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . MAIL_FROM_ADDRESS);
}

// Login throttling: 5 misses from one address locks it for 15 minutes;
// 25 misses from anywhere in an hour locks all logins for 15 minutes.
function lc_client_ip() { return $_SERVER['REMOTE_ADDR'] ?? 'unknown'; }
function lc_throttle_check($file = 'throttle.json') {
    $t = lc_json_read($file) ?: [];
    $now = time();
    $ip = hash('sha256', lc_client_ip());
    if (($t['ip'][$ip]['until'] ?? 0) > $now) return (int)ceil(($t['ip'][$ip]['until'] - $now) / 60);
    if (($t['all']['until'] ?? 0) > $now) return (int)ceil(($t['all']['until'] - $now) / 60);
    return 0;
}
function lc_throttle_fail($file = 'throttle.json', $perIp = 5, $global = 25) {
    $t = lc_json_read($file) ?: [];
    $now = time();
    $ip = hash('sha256', lc_client_ip());
    foreach (($t['ip'] ?? []) as $k => $v) if (($v['last'] ?? 0) < $now - 86400) unset($t['ip'][$k]);
    $r = $t['ip'][$ip] ?? ['n' => 0];
    $r['n'] = ($r['last'] ?? 0) < $now - 900 ? 1 : $r['n'] + 1;
    $r['last'] = $now;
    if ($r['n'] >= $perIp) { $r['until'] = $now + 900; $r['n'] = 0; }
    $t['ip'][$ip] = $r;
    $g = $t['all'] ?? ['n' => 0, 'since' => $now];
    if ($g['since'] < $now - 3600) $g = ['n' => 0, 'since' => $now];
    $g['n']++;
    if ($g['n'] >= $global) { $g['until'] = $now + 900; $g['n'] = 0; $g['since'] = $now; }
    $t['all'] = $g;
    lc_json_write($file, $t);
}
function lc_throttle_clear($file = 'throttle.json') {
    $t = lc_json_read($file) ?: [];
    unset($t['ip'][hash('sha256', lc_client_ip())]);
    lc_json_write($file, $t);
}

// ---------- CSRF ----------
function csrf_token() {
    lc_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}
// True when the browser says this request came from a page on this site.
function lc_same_origin() {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($host === '' || $src === '' || $src === 'null') return false;
    $h = strtolower((string)parse_url($src, PHP_URL_HOST));
    $p = parse_url($src, PHP_URL_PORT);
    return ($p ? "$h:$p" : $h) === $host;
}
function csrf_check() {
    lc_session();
    $t = $_POST['csrf'] ?? '';
    $tokenOk = is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
    // The session cookie is SameSite=Strict, so a form posted from this site's
    // own pages is accepted even if the page's token went stale (e.g. after
    // signing in again in another tab). Posts from other sites are refused.
    if (!$tokenOk && !lc_same_origin()) {
        http_response_code(400);
        lc_fail('Your session expired. Go back, reload the page and try again.');
    }
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// ---------- Helpers ----------
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($cents) {
    $neg = $cents < 0;
    return ($neg ? '-' : '') . '$' . number_format(abs($cents) / 100, 2);
}
function parse_money($s) {
    $s = preg_replace('/[\s$,]/', '', (string)$s);
    if (!preg_match('/^\d+(\.\d{1,2})?$/', $s)) return null;
    return (int)round(((float)$s) * 100);
}
function parse_rate($s) {
    $s = trim(str_replace('%', '', (string)$s));
    if ($s === '' || !is_numeric($s) || (float)$s < 0 || (float)$s > 200) return null;
    return (float)$s;
}
function today() { return date('Y-m-d'); }
function nice_date($d) { $x = lc_date($d); return $x ? $x->format('M j, Y') : ''; }
function now_stamp() { return date('c'); }
function post($k) { $v = $_POST[$k] ?? ''; return is_string($v) ? trim($v) : ''; }

function flash($msg = null, $kind = 'ok') {
    lc_session();
    if ($msg !== null) { $_SESSION['flash'] = [$kind, $msg]; return null; }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function redirect($url) { header('Location: ' . $url, true, 303); exit; }

function lc_fail($msg) {
    $a = defined('LC_PUBLIC') ? '../admin/' : '';
    page_head('Loan Center', false, $a);
    echo '<main class="wrap narrow"><div class="card"><p class="err">' . h($msg) . '</p>' . (defined('LC_PUBLIC') ? '' : '<p><a href="index.php">Back to loans</a></p>') . '</div></main>';
    page_foot($a);
    exit;
}

function page_head($title, $nav = false, $assets = '') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow">'
       . '<title>' . h($title) . '</title>'
       . '<link rel="icon" href="../images/favicon.svg" type="image/svg+xml">'
       . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500&family=Inter:wght@400;500;600&display=swap">'
       . '<link rel="stylesheet" href="' . $assets . 'app.css?v=3"></head><body>';
    if ($nav) {
        echo admin_nav();
        $f = flash();
        if ($f) echo '<div class="wrap"><p class="flash flash--' . h($f[0]) . '">' . h($f[1]) . '</p></div>';
    }
}
function page_foot($assets = '') {
    echo '<script src="' . $assets . 'app.js?v=2"></script></body></html>';
}

function load_loan($id) {
    $st = db()->prepare('SELECT * FROM loans WHERE id = ?');
    $st->execute([(int)$id]);
    $loan = $st->fetch();
    // Signed-in pages only open loans in that person's own book, except that
    // admins may view (not post to) a lender's loan. (Borrower pages find the
    // loan by its private link or signing token instead.)
    if ($loan && !defined('LC_PUBLIC') && loan_readonly($loan)
        && (is_lender(current_user()) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET')) $loan = null;
    if (!$loan) { http_response_code(404); lc_fail('Loan not found.'); }
    return $loan;
}
function load_entries($id) {
    $st = db()->prepare('SELECT * FROM entries WHERE loan_id = ? ORDER BY entry_date, id');
    $st->execute([(int)$id]);
    return $st->fetchAll();
}
function loan_as_of($loan) {
    return ($loan['status'] === 'paid_off' && $loan['closed_date']) ? $loan['closed_date'] : today();
}

// Validates the loan form. Returns [data, errors].
function loan_from_post() {
    $e = [];
    $d = [
        'borrower' => post('borrower'),
        'contact' => post('contact'),
        'collateral' => post('collateral'),
        'principal_cents' => parse_money(post('principal')),
        'rate' => parse_rate(post('rate')),
        'default_rate' => post('default_rate') === '' ? null : parse_rate(post('default_rate')),
        'method' => post('method') ?: 'simple',
        'daycount' => post('daycount') ?: 'act365',
        'start_date' => post('start_date'),
        'maturity_date' => post('maturity_date'),
        'notes' => post('notes'),
    ];
    if ($d['borrower'] === '') $e[] = 'Enter the borrower.';
    if (!$d['principal_cents']) $e[] = 'Enter the loan amount, e.g. 50000.';
    if ($d['rate'] === null) $e[] = 'Enter the annual interest rate, e.g. 12.';
    if (post('default_rate') !== '' && $d['default_rate'] === null) $e[] = 'The default rate is not a valid number.';
    if (!isset(LC_METHODS[$d['method']])) $e[] = 'Pick an interest method.';
    if (!isset(LC_DAYCOUNTS[$d['daycount']])) $e[] = 'Pick a day count.';
    if (!lc_date($d['start_date'])) $e[] = 'Enter the date the loan was funded.';
    $term = post('term_months');
    if ($d['maturity_date'] === '' && ctype_digit($term) && (int)$term > 0 && lc_date($d['start_date'])) {
        $d['maturity_date'] = lc_date($d['start_date'])->modify('+' . (int)$term . ' months')->format('Y-m-d');
    }
    if ($d['maturity_date'] === '') {
        $d['maturity_date'] = null;
    } elseif (!lc_date($d['maturity_date'])) {
        $e[] = 'The maturity date is not valid.';
    } elseif (lc_date($d['start_date']) && $d['maturity_date'] <= $d['start_date']) {
        $e[] = 'Maturity must be after the start date.';
    }
    return [$d, $e];
}

function loan_form_fields($v) {
    $sel = function ($opts, $cur) {
        $o = '';
        foreach ($opts as $k => $label) $o .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($label) . '</option>';
        return $o;
    };
    $amt = isset($v['principal_cents']) && $v['principal_cents'] ? number_format($v['principal_cents'] / 100, 2, '.', '') : ($v['principal'] ?? '');
    ?>
    <div class="grid">
      <label class="span2">Borrower<input name="borrower" required value="<?= h($v['borrower'] ?? '') ?>" autocomplete="off"></label>
      <label>Amount loaned ($)<input name="principal" required inputmode="decimal" value="<?= h($amt) ?>" placeholder="50,000"></label>
      <label>Rate (% per year)<input name="rate" required inputmode="decimal" value="<?= h($v['rate'] ?? '') ?>" placeholder="12"></label>
      <label>Funded on<input type="date" name="start_date" required value="<?= h($v['start_date'] ?? today()) ?>" data-start></label>
      <label>Term (months)<input name="term_months" inputmode="numeric" value="<?= h($v['term_months'] ?? '') ?>" placeholder="6" data-term></label>
      <label>Maturity date<input type="date" name="maturity_date" value="<?= h($v['maturity_date'] ?? '') ?>" data-maturity></label>
    </div>
    <details class="more"<?= !empty($v['_open_more']) ? ' open' : '' ?>>
      <summary>More options (interest method, default rate, contact, notes)</summary>
      <div class="grid">
        <label>Interest method<select name="method"><?= $sel(LC_METHODS, $v['method'] ?? 'simple') ?></select></label>
        <label>Day count<select name="daycount"><?= $sel(LC_DAYCOUNTS, $v['daycount'] ?? 'act365') ?></select></label>
        <label>Default rate after maturity (%)<input name="default_rate" inputmode="decimal" value="<?= h($v['default_rate'] ?? '') ?>" placeholder="blank = same rate"></label>
        <label>Borrower contact<input name="contact" value="<?= h($v['contact'] ?? '') ?>" placeholder="phone or email"></label>
        <label class="span2">Collateral / property<input name="collateral" value="<?= h($v['collateral'] ?? '') ?>"></label>
        <label class="span4">Notes<textarea name="notes" rows="2"><?= h($v['notes'] ?? '') ?></textarea></label>
      </div>
    </details>
    <?php
}

function share_url($token) {
    $host = $_SERVER['HTTP_HOST'] ?? 'markbitton.com';
    return (lc_is_local() ? 'http://' : 'https://') . $host . '/loan/?k=' . $token;
}

// Short access code a borrower can type on markbitton.com/loan/ (about 50 bits).
function lc_new_code() {
    $a = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $c = '';
    for ($i = 0; $i < 10; $i++) $c .= $a[random_int(0, strlen($a) - 1)];
    return $c;
}
function lc_code_fmt($c) { return substr($c, 0, 5) . '-' . substr($c, 5); }
function lc_code_clean($s) {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$s));
}
