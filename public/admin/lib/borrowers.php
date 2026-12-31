<?php
// ---------- Borrower accounts ----------
// Optional logins for borrowers at /loan/. They live in their own table with
// their own session cookie, so a borrower login can never open /admin/.
// An account sees a loan only while the loan's borrower link is on, and either
//  - the lender emailed the loan's invite to the account's (confirmed) address, or
//  - the person added it with the private link or access code. That stops
//    working when the lender makes a new link, just as the link itself does.

function lc_borrowers_schema($pdo) {
    $pdo->exec('CREATE TABLE IF NOT EXISTS borrowers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        hash TEXT NOT NULL,
        pw_ver INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        last_login TEXT
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS borrowers_email ON borrowers(lower(email))');
    $pdo->exec('CREATE TABLE IF NOT EXISTS borrower_loans (
        borrower_id INTEGER NOT NULL REFERENCES borrowers(id) ON DELETE CASCADE,
        loan_id INTEGER NOT NULL REFERENCES loans(id) ON DELETE CASCADE,
        share_token TEXT NOT NULL,
        PRIMARY KEY (borrower_id, loan_id)
    )');
    // Emailed links that confirm an address and set its password. Only a hash is stored.
    $pdo->exec('CREATE TABLE IF NOT EXISTS borrower_tokens (
        hash TEXT PRIMARY KEY,
        email TEXT NOT NULL,
        share_token TEXT,
        expires INTEGER NOT NULL,
        created INTEGER NOT NULL,
        used_at TEXT
    )');
}

const LC_BORROWER_ACCESS = '(l.share_token IS NOT NULL AND ((l.invited_at IS NOT NULL AND lower(l.borrower_email) = lower(b.email))
    OR EXISTS (SELECT 1 FROM borrower_loans bl WHERE bl.borrower_id = b.id AND bl.loan_id = l.id AND bl.share_token = l.share_token)))';

function borrower_loans($b) {
    $st = db()->prepare('SELECT l.* FROM loans l JOIN borrowers b ON b.id = ? WHERE ' . LC_BORROWER_ACCESS . " ORDER BY l.status = 'paid_off', l.start_date DESC, l.id DESC");
    $st->execute([(int)$b['id']]);
    return $st->fetchAll();
}
function borrower_loan($b, $loanId) {
    foreach (borrower_loans($b) as $l) if ((int)$l['id'] === (int)$loanId) return $l;
    return null;
}
// Accounts that can open a loan, for the lender's page.
function loan_borrower_accounts($loanId) {
    $st = db()->prepare('SELECT b.email, b.last_login FROM borrowers b JOIN loans l ON l.id = ? WHERE ' . LC_BORROWER_ACCESS . ' ORDER BY b.email');
    $st->execute([(int)$loanId]);
    return $st->fetchAll();
}
function loan_by_share($k) {
    if (!is_string($k) || !preg_match('/^[a-f0-9]{48}$/', $k)) return null;
    $st = db()->prepare('SELECT * FROM loans WHERE share_token = ?');
    $st->execute([$k]);
    return $st->fetch() ?: null;
}
function borrower_connect($b, $loan) {
    db()->prepare('INSERT OR REPLACE INTO borrower_loans (borrower_id, loan_id, share_token) VALUES (?,?,?)')
        ->execute([(int)$b['id'], (int)$loan['id'], $loan['share_token']]);
}
function borrower_by_email($email) {
    $st = db()->prepare('SELECT * FROM borrowers WHERE lower(email) = lower(?)');
    $st->execute([$email]);
    return $st->fetch() ?: null;
}

// ---------- Borrower sign-in ----------
function borrower_sign_in($b) {
    lc_session();
    session_regenerate_id(true);
    $_SESSION = ['bid' => (int)$b['id'], 'born' => time(), 'seen' => time(), 'ver' => (int)$b['pw_ver'], 'csrf' => bin2hex(random_bytes(32))];
    db()->prepare('UPDATE borrowers SET last_login = ? WHERE id = ?')->execute([now_stamp(), (int)$b['id']]);
}
// The signed-in borrower, or null. Same time limits as the admin side.
function current_borrower() {
    lc_session();
    if (empty($_SESSION['bid'])) return null;
    $st = db()->prepare('SELECT * FROM borrowers WHERE id = ?');
    $st->execute([(int)$_SESSION['bid']]);
    $b = $st->fetch();
    $now = time();
    if (!$b || (int)$b['pw_ver'] !== (int)($_SESSION['ver'] ?? -1)
        || $now - ($_SESSION['seen'] ?? 0) > IDLE_MINUTES * 60 || $now - ($_SESSION['born'] ?? 0) > 86400) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }
    $_SESSION['seen'] = $now;
    return $b;
}
function borrower_nav($b) {
    return '<header class="top noprint"><div class="wrap top__in"><a class="brand" href="./"><span class="brand__mark">MB</span> Loan Center</a><nav><a href="./">My loans</a>'
        . '<form method="post" action="logout.php" class="inline">' . csrf_field() . '<button class="link">Sign out</button></form></nav></div></header>';
}
function borrower_flash() {
    $f = flash();
    return $f ? '<p class="flash flash--' . h($f[0]) . '">' . h($f[1]) . '</p>' : '';
}

// ---------- Confirm-your-email links ----------
// Emails a link only to an address with an account or an invited loan, or to
// someone holding a loan's private link, so the form can't be used to email
// strangers. The page says the same thing either way.
function borrower_send_link($email, $loan) {
    $acct = borrower_by_email($email);
    $st = db()->prepare('SELECT 1 FROM loans WHERE share_token IS NOT NULL AND invited_at IS NOT NULL AND lower(borrower_email) = lower(?) LIMIT 1');
    $st->execute([$email]);
    if (!$acct && !$loan && !$st->fetchColumn()) return;
    $share = $loan ? $loan['share_token'] : null;
    db()->prepare('DELETE FROM borrower_tokens WHERE expires < ?')->execute([time()]);
    // A double click doesn't send two emails.
    $st = db()->prepare('SELECT 1 FROM borrower_tokens WHERE lower(email) = lower(?) AND share_token IS ? AND used_at IS NULL AND created > ?');
    $st->execute([$email, $share, time() - 60]);
    if ($st->fetchColumn()) return;
    $t = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO borrower_tokens (hash, email, share_token, expires, created) VALUES (?,?,?,?,?)')
        ->execute([hash('sha256', $t), $email, $share, time() + 86400, time()]);
    $link = site_url('/loan/join.php?t=' . $t);
    [$subject, $title, $gold, $text, $button] = $acct
        ? ['Choose a new Loan Center password', 'Choose a', 'new password', 'Use this link to choose a new password for your markbitton.com Loan Center account.', 'Choose my password']
        : ['Finish creating your Loan Center account', 'Finish', 'your account', 'Confirm this is your email address and choose a password. After that you can sign in any time to see your loan.', 'Create my account'];
    $foot = 'This link works once, within 24 hours. If you didn\'t ask for it, you can ignore this email.';
    lc_mail($email, $subject, "Hi,\n\n$text\n\n$link\n\n$foot\n", '', $loan ? loan_lender($loan)['from'] : '', borrower_email_html($loan, $title, $gold, $text, $button, $link, $foot));
}
function borrower_find_token($t) {
    if (!is_string($t) || !preg_match('/^[a-f0-9]{48}$/', $t)) return null;
    $st = db()->prepare('SELECT * FROM borrower_tokens WHERE hash = ? AND used_at IS NULL AND expires > ?');
    $st->execute([hash('sha256', $t), time()]);
    return $st->fetch() ?: null;
}
// Uses the emailed link: creates the account or changes its password. Returns
// the account, or null if the link was used in the meantime.
function borrower_use_token($tok, $password) {
    $db = db();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $db->beginTransaction();
    $st = $db->prepare('UPDATE borrower_tokens SET used_at = ? WHERE hash = ? AND used_at IS NULL');
    $st->execute([now_stamp(), $tok['hash']]);
    if (!$st->rowCount()) { $db->rollBack(); return null; }
    if ($b = borrower_by_email($tok['email'])) {
        $db->prepare('UPDATE borrowers SET hash = ?, pw_ver = pw_ver + 1 WHERE id = ?')->execute([$hash, $b['id']]);
    } else {
        $db->prepare('INSERT INTO borrowers (email, hash, created_at) VALUES (?,?,?)')->execute([$tok['email'], $hash, now_stamp()]);
    }
    // Any other link still in the inbox stops working too.
    $db->prepare('DELETE FROM borrower_tokens WHERE lower(email) = lower(?) AND used_at IS NULL')->execute([$tok['email']]);
    $b = borrower_by_email($tok['email']);
    if ($loan = loan_by_share($tok['share_token'])) borrower_connect($b, $loan);
    $db->commit();
    return $b;
}

// $title's last words ($gold) show in gold. A loan's lender is named at the top.
function borrower_email_html($loan, $title, $gold, $text, $button, $link, $foot) {
    $from = $loan ? loan_lender($loan) + ['mark' => empty($loan['lender_id'])] : ['name' => 'markbitton.com'];
    $rows = '<tr><td class="px" style="padding:36px 40px;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:27px;color:#606b7b;"><p style="margin:0 0 28px;">' . h($text) . '</p>'
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr><td bgcolor="#0c294f" style="background:#0c294f;"><a href="' . h($link) . '" style="display:inline-block;padding:16px 30px;font-size:15px;line-height:20px;font-weight:bold;color:#ffffff;text-decoration:none;">' . h($button) . ' &rarr;</a></td></tr></table></td></tr>'
        . '<tr><td class="px" style="border-top:1px solid #dce5ee;padding:24px 40px 28px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:22px;color:#606b7b;">' . h($foot) . '</td></tr>';
    return lc_email_html($from, $title, $gold, $text, $rows);
}
