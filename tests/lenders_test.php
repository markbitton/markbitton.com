<?php
// Lenders: runs the real pages on a throwaway copy and checks that no login
// can reach loans outside its own book, except admins viewing a lender's.
$fail = 0;
function check($ok, $msg) { global $fail; if (!$ok) { echo "FAIL: $msg\n"; $fail++; } }

$root = sys_get_temp_dir() . '/lenders-test-' . getmypid();
mkdir($root, 0700);
exec('cp -r ' . escapeshellarg(realpath(__DIR__ . '/../public/admin')) . ' ' . escapeshellarg(realpath(__DIR__ . '/../public/loan')) . ' ' . escapeshellarg($root));
array_map('unlink', array_merge(glob("$root/admin/data/*.sqlite"), glob("$root/admin/data/*.json")));
file_put_contents("$root/admin/data/auth.json", json_encode(['hash' => password_hash('owner-password', PASSWORD_BCRYPT), 'ver' => 1]));
$port = 18000 + getmypid() % 2000;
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
            if (preg_match('/^Set-Cookie: (mb_admin=[^;]+)/i', $h, $m)) $this->cookie = $m[1];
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

$owner = new Browser;
check($owner->go('/admin/login.php', ['email' => '', 'password' => 'owner-password'])[0] === 303, 'owner signs in');
$own = add_loan($owner, 'Housebor');

$owner->go('/admin/admins.php', ['action' => 'invite', 'name' => 'Second Admin', 'email' => 'admin@example.com']);
$admin = accept_link('Second Admin');
check(strpos($admin->go('/admin/index.php')[1], 'Housebor') !== false, 'admins still share the house loans');
check(strpos($admin->go('/admin/lenders.php')[1], 'Invite a lender') !== false, 'a non-owner admin can invite lenders');

$admin->go('/admin/lenders.php', ['action' => 'invite', 'name' => 'Ann Lender', 'email' => 'ann@example.com']);
$ann = accept_link('Ann Lender');
$owner->go('/admin/lenders.php', ['action' => 'invite', 'name' => 'Bob Lender', 'email' => 'bob@example.com']);
$bob = accept_link('Bob Lender');
$annLoan = add_loan($ann, 'Annbor');
$bobLoan = add_loan($bob, 'Bobbor');

// Every book sees itself and nothing else.
foreach ([['owner', $owner, 'Housebor', $own], ['admin', $admin, 'Housebor', $own], ['Ann', $ann, 'Annbor', $annLoan], ['Bob', $bob, 'Bobbor', $bobLoan]] as [$n, $b, $mine, $myId]) {
    foreach (['/admin/index.php?show=all', '/admin/export.php'] as $page) {
        $body = $b->go($page)[1];
        foreach (['Housebor', 'Annbor', 'Bobbor'] as $x) check((strpos($body, $x) !== false) === ($x === $mine), "$n on $page: $x " . ($x === $mine ? 'shown' : 'hidden'));
    }
    $b->go("/admin/note.php?loan=$myId");
    foreach ([$own, $annLoan, $bobLoan] as $id) {
        $view = $myId === $own && $id !== $myId; // admins may look, not touch
        $want = $id === $myId || $view ? 200 : 404;
        check($b->go("/admin/loan.php?id=$id")[0] === $want, "$n opens loan $id: $want");
        check($b->go("/admin/loan.php?id=$id&quote=2026-05-01")[0] === $want, "$n quotes loan $id: $want");
        if ($id !== $myId) {
            if ($n === 'owner' || !$view) check($b->go("/admin/note.php?loan=$id")[0] === 404, "$n can't start a note on loan $id");
            foreach ([['action' => 'entry', 'type' => 'payment', 'entry_date' => '2026-02-01', 'amount' => '5'], ['action' => 'share_on'], ['action' => 'delete_loan', 'confirm' => 'DELETE']] as $post)
                check($b->go("/admin/loan.php?id=$id", $post)[0] === 404, "$n can't $post[action] on loan $id");
        }
    }
}
$db = new PDO("sqlite:$root/admin/data/loans.sqlite");
check((int)$db->query('SELECT COUNT(*) FROM loans')->fetchColumn() === 3, 'no loan was deleted across books');
check((int)$db->query('SELECT COUNT(*) FROM entries')->fetchColumn() === 0, 'no entry was added across books');
$notes = $db->query('SELECT loan_id, id FROM notes')->fetchAll(PDO::FETCH_KEY_PAIR);
check(count($notes) === 3, 'each book has its own note');
check($bob->go('/admin/note.php?id=' . $notes[$annLoan])[0] === 404, "Bob can't open Ann's note");
check($bob->go('/admin/note.php?id=' . $notes[$annLoan], ['action' => 'void'])[0] === 404, "Bob can't void Ann's note");
$r = $admin->go('/admin/note.php?id=' . $notes[$annLoan]);
check($r[0] === 200 && strpos($r[1], 'View only') !== false && !preg_match('/name="(action|body)"/', $r[1]), "an admin can read Ann's draft note with no controls");
foreach (['save', 'send', 'void'] as $a) check($admin->go('/admin/note.php?id=' . $notes[$annLoan], ['action' => $a, 'body' => 'x'])[0] === 404, "an admin can't $a Ann's note");

// Admins view a lender's loans, view only; lenders can't use the same address.
$annId = (int)$db->query("SELECT id FROM users WHERE email = 'ann@example.com'")->fetchColumn();
$bobId = (int)$db->query("SELECT id FROM users WHERE email = 'bob@example.com'")->fetchColumn();
foreach ([$owner, $admin] as $b) foreach (["/admin/index.php?lender=$annId", "/admin/index.php?lender=$annId&show=all", "/admin/export.php?lender=$annId"] as $page) {
    $body = $b->go($page)[1];
    check(strpos($body, 'Annbor') !== false && !preg_match('/Housebor|Bobbor|name="borrower"/', $body), "admins see only Ann's loans on $page");
}
$body = $owner->go("/admin/loan.php?id=$annLoan")[1];
check(strpos($body, 'View only') !== false && !preg_match('/name="action"|\/loan\/\?k=/', $body), "Ann's loan page has no controls or borrower link for admins");
check(strpos($owner->go("/admin/loan.php?id=$own")[1], 'name="action" value="entry"') !== false, 'admins keep full control of their own loans');
check(strpos($ann->go("/admin/loan.php?id=$annLoan")[1], 'name="action" value="entry"') !== false, 'Ann keeps full control of her loans');
foreach (['index', 'export'] as $pg) check(!preg_match('/Bobbor|Housebor/', $ann->go("/admin/$pg.php?lender=$bobId")[1]), "Ann can't view Bob's loans on $pg");
check($owner->go('/admin/index.php?lender=1')[0] === 404, "only lenders' books can be viewed this way");
check(strpos(mails(), "The site's admins can view them") !== false && strpos($ann->go('/admin/index.php')[1], 'admins can view your loans') !== false, 'lenders are told admins can view their loans');

// Lenders can't reach admin areas, by page or by post.
foreach (['kpi.php', 'kpi.php?format=json', 'kpi-sync.php', 'admins.php', 'lenders.php'] as $page) check($ann->go("/admin/$page")[0] === 403, "Ann can't open $page");
check($ann->go('/admin/kpi-sync.php', ['business' => 'axiom'])[0] === 403, "Ann can't make a sync key");
check($ann->go('/admin/lenders.php', ['action' => 'invite', 'name' => 'X', 'email' => 'x@example.com'])[0] === 403, "Ann can't invite lenders");
check($ann->go('/admin/admins.php', ['action' => 'invite', 'name' => 'X', 'email' => 'x@example.com'])[0] === 403, "Ann can't invite admins");
$nav = $ann->go('/admin/index.php')[1];
check(!preg_match('/KPI Center|admins\.php|lenders\.php|kpi-sync/', $nav), "Ann's menu has only her own pages");
$login = new Browser;
check($login->go('/admin/login.php?next=kpi', ['email' => 'ann@example.com', 'password' => 'long-password-1'])[2] === 'index.php', 'lenders land on their loans');

// Borrowers see their own lender's name.
$ann->go("/admin/loan.php?id=$annLoan", ['action' => 'invite_borrower', 'borrower_email' => 'bor@example.com']);
$last = substr(mails(), strrpos(mails(), 'To: bor@example.com'));
check(strpos($last, 'Your loan with Ann Lender') !== false && strpos($last, 'Mark Bitton') === false, "Ann's borrower email is from Ann");
check(strpos($last, 'Reply-To: ann@example.com') !== false, 'replies go to Ann');
preg_match('#/loan/\?k=[a-f0-9]{48}#', $last, $m);
$pub = (new Browser)->go($m[0]);
check($pub[0] === 200 && strpos($pub[1], 'Loan statement from Ann Lender') !== false && strpos($pub[1], 'Mark') === false, "Ann's borrower page names Ann");
$owner->go("/admin/loan.php?id=$own", ['action' => 'invite_borrower', 'borrower_email' => 'hb@example.com']);
preg_match_all('#/loan/\?k=[a-f0-9]{48}#', mails(), $m);
check(strpos((new Browser)->go(end($m[0]))[1], 'Loan statement from Mark Bitton') !== false, 'house borrower page still names Mark Bitton');

// A lender's note: blanks must be filled before sending, then the borrower can sign.
$np = '/admin/note.php?id=' . $notes[$annLoan];
$body = html_entity_decode($ann->go($np)[1]);
check(strpos($body, 'pay to the order of Ann Lender') !== false && strpos($body, 'Utah') === false, "Ann's note names Ann and assumes no state");
$ann->go($np, ['action' => 'build', 'city_state' => 'Boise, Idaho', 'governing_state' => 'Idaho', 'borrower_email' => 'bor@example.com']);
$text = $db->query('SELECT body FROM notes WHERE id = ' . $notes[$annLoan])->fetchColumn();
check($ann->go($np, ['action' => 'send', 'body' => $text])[0] === 303, 'Ann sends her note');
preg_match_all('#/loan/sign\.php\?t=[a-f0-9]{48}#', mails(), $m);
$sign = end($m[0]);
check(strpos((new Browser)->go($sign)[1], 'Promissory note from Ann Lender') !== false, 'signing page names Ann');
check((new Browser)->go($sign, ['consent' => '1', 'signed_name' => 'Annbor Person'])[0] === 303, 'borrower signs');
check(preg_match('/To: ann@example\.com\nSubject: Signed: Promissory Note/', mails()) === 1, 'Ann gets the signed copy');

// Removing a lender signs them out, keeps their loans, and inviting again restores them.
$annId = (int)$db->query("SELECT id FROM users WHERE email = 'ann@example.com'")->fetchColumn();
$adminId = (int)$db->query("SELECT id FROM users WHERE email = 'admin@example.com'")->fetchColumn();
$owner->go('/admin/lenders.php', ['action' => 'remove', 'user_id' => $adminId]);
check($admin->go('/admin/index.php')[0] === 200, "the Lenders page can't remove an admin");
$owner->go('/admin/admins.php', ['action' => 'kpi', 'on' => '1', 'user_id' => $annId]);
check($ann->go('/admin/kpi.php')[0] === 403, "KPI access can't be turned on for a lender");
$admin->go('/admin/lenders.php', ['action' => 'remove', 'user_id' => $annId]);
check($ann->go('/admin/index.php')[2] === 'login.php', 'a removed lender is signed out');
check(strpos($owner->go('/admin/lenders.php')[1], "index.php?lender=$annId") !== false, 'a removed lender\'s loans stay viewable');
$owner->go('/admin/admins.php', ['action' => 'invite', 'name' => 'Ann', 'email' => 'ann@example.com']);
check((int)$db->query("SELECT active FROM users WHERE id = $annId")->fetchColumn() === 0, "a former lender with loans can't become an admin");
$admin->go('/admin/lenders.php', ['action' => 'invite', 'name' => 'Ann Lender', 'email' => 'ann@example.com']);
check(strpos(accept_link('Ann Lender')->go('/admin/index.php')[1], 'Annbor') !== false, 'inviting again brings their loans back');
check(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', file_get_contents("$root/err.txt")), 'no PHP warnings: ' . implode("\n", preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)/', file("$root/err.txt"))));

echo $fail ? "$fail lender check(s) failed\n" : "Lender checks passed\n";
exit($fail ? 1 : 0);
