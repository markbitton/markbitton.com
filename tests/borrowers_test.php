<?php
// Borrower accounts: runs the real pages on a throwaway copy and checks that
// each account opens only its own loans, and never the admin area.
$fail = 0;
function check($ok, $msg) { global $fail; if (!$ok) { echo "FAIL: $msg\n"; $fail++; } }

$root = sys_get_temp_dir() . '/borrowers-test-' . getmypid();
mkdir($root, 0700);
exec('cp -r ' . escapeshellarg(realpath(__DIR__ . '/../public/admin')) . ' ' . escapeshellarg(realpath(__DIR__ . '/../public/loan')) . ' ' . escapeshellarg($root));
array_map('unlink', array_merge(glob("$root/admin/data/*.sqlite"), glob("$root/admin/data/*.json")));
file_put_contents("$root/admin/data/auth.json", json_encode(['hash' => password_hash('owner-password', PASSWORD_BCRYPT), 'ver' => 1]));
$port = 20000 + getmypid() % 2000;
$env = getenv(); $env['LC_MAIL_LOG'] = "$root/mail.txt";
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [['file', '/dev/null', 'r'], ['file', "$root/out.txt", 'w'], ['file', "$root/err.txt", 'w']], $p, $root, $env);
register_shutdown_function(function () use ($srv, $root) { proc_terminate($srv); exec('rm -rf ' . escapeshellarg($root)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

// One browser: returns [status, body, location]; keeps its own cookie.
class Browser {
    public $cookie = '';
    function go($path, $post = null) {
        global $port;
        $o = ['ignore_errors' => true, 'follow_location' => 0, 'header' => "Origin: http://127.0.0.1:$port\r\nCookie: {$this->cookie}\r\n"];
        if ($post !== null) { $o['method'] = 'POST'; $o['content'] = http_build_query($post); $o['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n"; }
        $body = (string)file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => $o]));
        $loc = '';
        foreach ($http_response_header as $h) {
            if (preg_match('/^Set-Cookie: (mb_(?:admin|loan)=[^;]+)/i', $h, $m)) $this->cookie = $m[1];
            if (preg_match('/^Location: (.+)/i', $h, $m)) $loc = $m[1];
        }
        preg_match('/ (\d{3})/', $http_response_header[0], $m);
        return [(int)$m[1], $body, $loc];
    }
}
function mails() { global $root; return (string)@file_get_contents("$root/mail.txt"); }
function accept_link($name) { // opens the newest invite link and sets a password
    preg_match_all('#/admin/invite\.php\?t=[a-f0-9]{48}#', mails(), $m);
    $b = new Browser;
    $r = $b->go(end($m[0]), ['name' => $name, 'password' => 'long-password-1', 'confirm' => 'long-password-1']);
    check($r[0] === 303, "$name can accept the invite");
    return $b;
}
function add_loan($b, $who) {
    $r = $b->go('/admin/index.php', ['borrower' => $who, 'principal' => '1000', 'rate' => '12', 'start_date' => '2026-01-01', 'maturity_date' => '2026-07-01']);
    check($r[0] === 303 && preg_match('/id=(\d+)/', $r[2], $m), "adds the loan to $who");
    return (int)($m[1] ?? 0);
}

function last_link($path) { preg_match_all('#' . preg_quote($path) . '[a-f0-9]{48}#', mails(), $m); return end($m[0]) ?: ''; }
function count_mail($to) { return substr_count(mails(), "To: $to\n"); }
function set_password($pw = 'borrower-pass-1') {
    $b = new Browser; $r = $b->go(last_link('/loan/join.php?t='), ['password' => $pw, 'confirm' => $pw]);
    check($r[0] === 303, 'the emailed link sets a password'); return $b;
}
function invite($who, $id, $email) { $who->go("/admin/loan.php?id=$id", ['action' => 'invite_borrower', 'borrower_email' => $email]); return substr(last_link('/loan/?k='), -48); }
function sees($b, $names, $msg) { $p = $b->go('/loan/')[1]; foreach (['Alphaloan', 'Betaloan', 'Annloan', 'Otherloan'] as $n) check((strpos($p, $n) !== false) === in_array($n, $names, true), "$msg: $n"); }

$owner = new Browser;
$owner->go('/admin/login.php', ['email' => '', 'password' => 'owner-password']);
$owner->go('/admin/lenders.php', ['action' => 'invite', 'name' => 'Ann Lender', 'email' => 'ann@example.com']);
$ann = accept_link('Ann Lender');
$alpha = add_loan($owner, 'Alphaloan'); $beta = add_loan($owner, 'Betaloan'); $other = add_loan($owner, 'Otherloan'); $annLoan = add_loan($ann, 'Annloan');
$db = new PDO("sqlite:$root/admin/data/loans.sqlite");

// The form doesn't email strangers, and says the same thing either way.
$v = new Browser;
$r1 = $v->go('/loan/join.php', ['email' => 'stranger@example.com'])[1];
check(count_mail('stranger@example.com') === 0, 'no email to an address without a loan');
$k = invite($owner, $alpha, 'Pat@Example.com');
$r2 = $v->go('/loan/join.php', ['email' => 'pat@example.com'])[1];
check(count_mail('pat@example.com') === 1, 'an invited address gets the link');
$strip = fn($s) => preg_replace('/value="[^"]*"|[\w.]+@example\.com/', '', $s);
check($strip($r1) === $strip($r2), 'the page looks the same for known and unknown addresses');
$v->go('/loan/join.php', ['email' => 'pat@example.com']);
check(count_mail('pat@example.com') === 1, 'a double click sends one email');

// Sign up, land on the one loan.
$link = last_link('/loan/join.php?t=');
check(strpos((new Browser)->go($link)[1], 'pat@example.com') !== false, 'the link shows the address');
check((new Browser)->go($link, ['password' => 'short', 'confirm' => 'short'])[0] === 200, 'short passwords are refused');
$pat = set_password();
check((new Browser)->go($link)[0] === 404, 'the link works once');
check($pat->go('/loan/?home=1')[2] === "/loan/?id=$alpha", 'one loan opens straight away');
$r = $pat->go("/loan/?id=$alpha");
check($r[0] === 200 && strpos($r[1], 'Loan statement from Mark Bitton') !== false && strpos($r[1], $k) === false, 'the loan opens without its link');
check(strpos($pat->go("/loan/?id=$alpha&d=" . date('Y-m-d', strtotime('+30 days')))[1], 'Payoff on ') !== false, 'payoff quotes work from the account');
foreach ([$beta, $other, $annLoan, 999] as $id) check($pat->go("/loan/?id=$id")[0] === 404, "loan $id is closed to Pat");
check((new Browser)->go("/loan/?id=$alpha")[1] !== '' && strpos((new Browser)->go("/loan/?id=$alpha")[1], 'Alphaloan') === false, 'signed out, a loan number shows nothing');

// Loans from different lenders on one address show up together.
invite($ann, $annLoan, 'pat@example.com');
sees($pat, ['Alphaloan', 'Annloan'], 'Pat sees both lenders');
check(strpos($ann->go("/admin/loan.php?id=$annLoan")[1], 'pat@example.com</strong>') !== false, 'the lender sees who has an account');

// Adding with the code, then a new link and turning access off.
invite($owner, $beta, 'someone@example.com');
$code = $db->query("SELECT share_code FROM loans WHERE id = $beta")->fetchColumn();
check($pat->go('/loan/', ['code' => $code])[2] === "/loan/?id=$beta", 'an access code adds a loan');
sees($pat, ['Alphaloan', 'Betaloan', 'Annloan'], 'after adding a code');
foreach ([$alpha, $beta] as $id) $owner->go("/admin/loan.php?id=$id", ['action' => 'share_on']);
sees($pat, ['Alphaloan', 'Annloan'], 'a new link drops code access but not the invited address');
$owner->go("/admin/loan.php?id=$alpha", ['action' => 'share_off']);
sees($pat, ['Annloan'], 'turning access off removes it from the account');
$owner->go("/admin/loan.php?id=$alpha", ['action' => 'share_on']);
sees($pat, ['Annloan'], 'a later link alone does not bring the account back');
$k = invite($owner, $alpha, 'new@example.com');
sees($pat, ['Annloan'], 'inviting a different address does not either');

// Links and codes still work with no account; a link holder can sign up or save the loan.
$anon = new Browser;
$r = $anon->go("/loan/?k=$k");
check($r[0] === 200 && strpos($r[1], "join.php?k=$k") !== false, 'the private link works without an account and offers one');
$code = $db->query("SELECT share_code FROM loans WHERE id = $alpha")->fetchColumn();
check((new Browser)->go('/loan/', ['code' => $code])[2] === "/loan/?k=$k", 'the access code works without an account');
$anon->go("/loan/join.php?k=$k", ['email' => 'lee@example.com']);
$lee = set_password();
sees($lee, ['Alphaloan'], 'signing up from a link adds that loan');
$pat->go("/loan/?k=$k", ['action' => 'save']);
sees($pat, ['Alphaloan', 'Annloan'], 'a signed-in borrower can save a loan from its link');

// Signing in and out, wrong passwords, password change.
$pat->go('/loan/logout.php', []);
check(strpos($pat->go('/loan/')[1], 'name="password"') !== false && $pat->go("/loan/?id=$annLoan")[1] !== '' && strpos($pat->go("/loan/?id=$annLoan")[1], 'Annloan') === false, 'signing out closes the account');
$in = new Browser;
check($in->go('/loan/', ['action' => 'signin', 'email' => 'pat@example.com', 'password' => 'wrong-password'])[0] === 200, 'a wrong password is refused');
check($in->go("/loan/?add=$k", ['action' => 'signin', 'email' => 'PAT@example.com', 'password' => 'borrower-pass-1'])[2] === "/loan/?id=$alpha", 'signs in, back to the loan they came from');
$db->exec("UPDATE borrower_tokens SET created = created - 120");
(new Browser)->go('/loan/join.php?reset=1', ['email' => 'pat@example.com']);
$pat = set_password('another-pass-2');
sees($pat, ['Alphaloan', 'Annloan'], 'loans survive a password change');
check(strpos($in->go('/loan/')[1], 'name="password"') !== false, 'a password change signs out other devices');
$db->exec("INSERT INTO borrower_tokens (hash, email, expires, created) VALUES ('" . hash('sha256', str_repeat('a', 48)) . "', 'pat@example.com', " . (time() - 5) . ", 1)");
check((new Browser)->go('/loan/join.php?t=' . str_repeat('a', 48))[0] === 404, 'expired links are refused');

// A borrower login is never an admin login, even with the cookie renamed.
check((new Browser)->go('/admin/login.php', ['email' => 'pat@example.com', 'password' => 'another-pass-2'])[0] === 200, 'borrowers can\'t sign in to the admin');
$sneak = new Browser; $pat2 = new Browser;
$pat2->go('/loan/', ['action' => 'signin', 'email' => 'pat@example.com', 'password' => 'another-pass-2']);
$sneak->cookie = str_replace('mb_loan=', 'mb_admin=', $pat2->cookie);
foreach (['index.php', "loan.php?id=$alpha", 'kpi.php', 'export.php'] as $pg) check($sneak->go("/admin/$pg")[2] === 'login.php' || strpos($sneak->go("/admin/$pg")[2], 'login.php') === 0, "a borrower session doesn't open $pg");
$sneak->cookie = str_replace('mb_admin=', 'mb_loan=', $ann->cookie);
check(strpos($sneak->go('/loan/')[1], 'name="password"') !== false, 'a lender session is not a borrower session');

for ($i = 0; $i < 6; $i++) $r = (new Browser)->go('/loan/', ['action' => 'signin', 'email' => 'pat@example.com', 'password' => 'wrong-password']);
check(strpos($r[1], 'Too many tries') !== false, 'repeated wrong passwords are locked out');
$owner->go("/admin/loan.php?id=$annLoan");
$ann->go("/admin/loan.php?id=$annLoan", ['action' => 'delete_loan', 'confirm' => 'DELETE']);
sees($pat, ['Alphaloan'], 'a deleted loan leaves the account');
$warn = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)/', file("$root/err.txt"));
check(!$warn, 'no PHP warnings: ' . implode('', $warn));

echo $fail ? "$fail borrower check(s) failed\n" : "Borrower checks passed\n";
exit($fail ? 1 : 0);
