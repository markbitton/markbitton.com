<?php
// Payment schedules: amortization, balloons, interest-only, late payments,
// payoff charges, and the loan pages that show them.
require __DIR__ . '/../public/admin/lib/interest.php';
require __DIR__ . '/../public/admin/lib/schedule.php';
$fail = 0;
function check($ok, $msg) { global $fail; if (!$ok) { echo "FAIL: $msg\n"; $fail++; } }
function same($got, $want, $msg) { check($got === $want, "$msg: got " . json_encode($got) . ', want ' . json_encode($want)); }
$id = 0;
function entry($date, $type, $amount, $due = null) { global $id; return ['id' => ++$id, 'entry_date' => $date, 'type' => $type, 'amount_cents' => $amount, 'note' => '', 'for_due' => $due]; }

$L = ['principal_cents' => 20000000, 'rate' => 7, 'default_rate' => null, 'method' => 'simple', 'daycount' => '30360', 'status' => 'active',
      'start_date' => '2027-01-01', 'maturity_date' => '2057-01-01', 'pay_type' => 'amort', 'late_days' => 10, 'late_type' => 'pct', 'late_value' => 5];

// Standard mortgage figures: $200,000 at 7% for 30 years is $1,330.60.
$p = lc_plan($L, [], '2027-01-01');
same([count($p), $p[0]['due'], $p[0]['to_interest'], end($p)['balance']], [360, 133060, 116667, 0], '30-year loan');
check(abs(end($p)['due'] - 133060) < 1000 && !lc_balloon($L, $p), 'last payment is about the same as the rest');
same(array_sum(array_column($p, 'to_principal')), 20000000, 'principal adds up');
$p = lc_plan(['maturity_date' => '2042-01-01'] + $L, [], '2027-01-01');
same([count($p), $p[0]['due']], [180, 179766], '15-year loan ($1,797.66)');

// Balloon: 30-year payment, due in 5. Closed-form balance after 59 payments plus a month's interest.
$b = ['maturity_date' => '2032-01-01', 'amort_months' => 360] + $L;
$p = lc_plan($b, [], '2027-01-01');
$r = .07 / 12; $bal = 20000000 * (1 + $r) ** 59 - 133060 * ((1 + $r) ** 59 - 1) / $r;
same([count($p), $p[0]['due']], [60, 133060], 'balloon payment');
check(abs(end($p)['due'] - $bal * (1 + $r)) < 100 && lc_balloon($b, $p) === end($p)['due'], 'balloon amount ' . end($p)['due']);

// Every day count, method and frequency ends at zero with a level last payment.
foreach (array_keys(LC_DAYCOUNTS) as $dc) foreach (array_keys(LC_METHODS) as $m) foreach (array_keys(LC_FREQS) as $f) {
    $x = ['daycount' => $dc, 'method' => $m, 'pay_freq' => $f, 'start_date' => '2027-01-31', 'maturity_date' => '2037-01-31'] + $L;
    $p = lc_plan($x, [], '2027-01-31'); $e = end($p);
    check($e['balance'] === 0 && abs($e['due'] - $e['level']) < 600, "$dc $m $f ends level: {$e['due']} vs {$e['level']}");
}
same(lc_add_months('2027-01-31', 1), '2027-02-28', 'month ends clamp');

// Interest-only, then amortized, then a balloon.
$p = lc_plan(['io_months' => 12] + $b, [], '2027-01-01');
same([$p[11]['io'], $p[11]['due'], $p[12]['io'], $p[12]['due']], [true, 116667, false, 133060], 'interest-only period ends after 12 payments');
// Your own payment amount; zero rate.
$p = lc_plan(['pay_cents' => 200000] + $L, [], '2027-01-01');
check(end($p)['date'] < '2041-01-01' && end($p)['balance'] === 0, 'a bigger payment pays off early');
same(lc_plan(['rate' => 0] + $L, [], '2027-01-01')[0]['due'], 55556, 'zero-interest loan');

// On-time payments: nothing late, and the balance follows the plan to the cent.
$plan = lc_plan($L, [], '2027-01-01'); $E = [];
foreach (array_slice($plan, 0, 6) as $x) $E[] = entry($x['date'], 'payment', $x['due']);
$s = lc_status($L, $E, '2027-07-05');
same([$s['missed'], $s['behind'], $s['next']['date'], $s['next']['amount'], count($s['future'])], [0, 0, '2027-08-01', 133060, 354], 'on time') ;
same(lc_compute($L, $E, '2027-07-01')['principal'], $plan[5]['balance'], 'ledger matches the schedule');

// Miss April: late only after the grace period, and the next payment covers the oldest.
$M = [$E[0], $E[1], $E[2]]; array_splice($M, 2, 1);
$s = lc_status($L, $M, '2027-04-05'); same([$s['missed'], $s['behind'], $s['past'][2]['state']], [0, 133060, 'due'], 'inside the grace period');
$s = lc_status($L, $M, '2027-04-12'); same([$s['missed'], $s['past'][2]['state'], $s['past'][2]['late_charge']], [1, 'late', 6653], 'after the grace period');
$s = lc_status($L, array_merge($M, [entry('2027-05-01', 'payment', 133060)]), '2027-05-02');
same([$s['past'][2]['state'], $s['past'][3]['state'], $s['behind']], ['paid_late', 'due', 133060], 'one payment short');

// A late charge doesn't make later payments look short (no pyramiding).
$C = array_merge($M, [entry('2027-04-12', 'late', 6653, '2027-04-01'), entry('2027-04-20', 'payment', 133060), entry('2027-05-01', 'payment', 133060)]);
$s = lc_status($L, $C, '2027-05-20');
same([$s['missed'], $s['behind'], $s['past'][2]['late_charge'], $s['past'][2]['late_charged']], [0, 0, 0, true], 'no late charge on a late charge');
$s = lc_status($L, array_merge($M, [entry('2027-04-12', 'late', 6653, '2027-04-01'), entry('2027-04-20', 'payment', 139713)]), '2027-04-21');
same([$s['behind'], $s['next']['amount']], [0, 133060], 'payment plus late charge clears both');

// Paying a few days early, short, ahead, and extra principal.
$s = lc_status($L, [entry('2027-01-28', 'payment', 133060)], '2027-02-15'); same([$s['past'][0]['state'], $s['behind']], ['paid', 0], 'early payment');
$s = lc_status($L, [entry('2027-02-01', 'payment', 100000)], '2027-02-15'); same([$s['past'][0]['state'], $s['behind']], ['late', 33060], 'short payment');
$s = lc_status($L, [entry('2027-02-01', 'payment', 266120)], '2027-02-15'); same([$s['next']['date'], $s['next']['amount']], ['2027-04-01', 133060], 'paid ahead');
$s = lc_status($L, [entry('2027-02-01', 'payment', 133060), entry('2027-02-01', 'principal', 5000000)], '2027-02-15');
same([$s['next']['date'], $s['next']['amount']], ['2027-03-01', 133060], 'extra principal keeps the payment');
check(end($s['future'])['date'] < '2050-01-01', 'extra principal pays off sooner');

// Interest-only follows the real balance; an advance raises the payment.
$io = ['pay_type' => 'io', 'maturity_date' => '2028-01-01'] + $L;
$s = lc_status($io, [entry('2027-02-01', 'payment', 116667), entry('2027-02-01', 'principal', 10000000)], '2027-02-02');
same([$s['next']['amount'], $s['balloon']], [58333, 10058333], 'interest-only after paying down half');
$s = lc_status($io, [entry('2027-01-28', 'payment', 116667)], '2027-02-02'); same($s['behind'], 0, 'interest-only paid early');
$s = lc_status($io, [entry('2027-01-01', 'advance', 10000000)], '2027-01-02'); same($s['next']['amount'], 175000, 'interest-only after an advance');
$s = lc_status($L, [entry('2027-01-01', 'advance', 10000000)], '2027-01-02'); same($s['next']['amount'], 199591, 'amortized after an advance');
$s = lc_status(['maturity_date' => null] + $io, [], '2027-01-02'); check($s['next']['amount'] === 116667 && !$s['balloon'], 'open-ended interest-only');
same(lc_status(['pay_type' => 'none'] + $L, [], '2027-01-02'), null, 'no schedule');

// Points and payoff charges.
$pt = ['points' => 2, 'orig_fee_cents' => 50000, 'points_how' => 'withheld'] + $L;
same(lc_closing_fees($pt), 450000, 'points and fees');
check(strpos(lc_points_summary($pt), 'receives $195,500.00') !== false, 'net proceeds');
$po = function ($x, $d) use ($L) { $c = lc_compute($x + $L, [], $d); return [$c['prepay'], $c['exit'], $c['payoff'] - $c['balance']]; };
same($po(['prepay_type' => 'pct', 'prepay_value' => 3, 'prepay_months' => 12], '2027-12-31'), [600000, 0, 600000], '3% in year one');
same($po(['prepay_type' => 'pct', 'prepay_value' => 3, 'prepay_months' => 12], '2028-01-01')[0], 0, 'nothing after year one');
same([$po(['prepay_type' => 'step', 'prepay_value' => 5], '2027-06-01')[0], $po(['prepay_type' => 'step', 'prepay_value' => 5], '2028-01-01')[0], $po(['prepay_type' => 'step', 'prepay_value' => 5], '2032-01-01')[0]], [1000000, 800000, 0], 'step-down');
same($po(['prepay_type' => 'months', 'prepay_value' => 6], '2027-06-01')[0], 700000, 'six months of interest');
same([$po(['prepay_type' => 'min', 'prepay_value' => 3], '2027-02-01')[0], $po(['prepay_type' => 'min', 'prepay_value' => 3], '2027-05-01')[0]], [233333, 0], 'minimum interest');
same($po(['exit_points' => 1], '2057-01-01'), [0, 200000, 200000], 'exit fee at maturity');

// ---------- The real pages ----------
$root = sys_get_temp_dir() . '/schedule-test-' . getmypid();
mkdir($root, 0700);
exec('cp -r ' . escapeshellarg(realpath(__DIR__ . '/../public/admin')) . ' ' . escapeshellarg(realpath(__DIR__ . '/../public/loan')) . ' ' . escapeshellarg($root));
array_map('unlink', array_merge(glob("$root/admin/data/*.sqlite"), glob("$root/admin/data/*.json")));
file_put_contents("$root/admin/data/auth.json", json_encode(['hash' => password_hash('owner-password', PASSWORD_BCRYPT), 'ver' => 1]));
// A database from before payment terms existed, with a loan in it.
$db = new PDO("sqlite:$root/admin/data/loans.sqlite");
$db->exec("CREATE TABLE loans (id INTEGER PRIMARY KEY AUTOINCREMENT, borrower TEXT NOT NULL, contact TEXT NOT NULL DEFAULT '', collateral TEXT NOT NULL DEFAULT '', principal_cents INTEGER NOT NULL, rate REAL NOT NULL, default_rate REAL, method TEXT NOT NULL DEFAULT 'simple', daycount TEXT NOT NULL DEFAULT 'act365', start_date TEXT NOT NULL, maturity_date TEXT, status TEXT NOT NULL DEFAULT 'active', closed_date TEXT, notes TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
$db->exec("INSERT INTO loans (borrower, principal_cents, rate, start_date, created_at, updated_at) VALUES ('Oldbor', 100000, 12, '2026-01-01', '', '')");
$port = 20000 + getmypid() % 2000;
$env = getenv(); $env['LC_MAIL_LOG'] = "$root/mail.txt";
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root], [['file', '/dev/null', 'r'], ['file', "$root/out.txt", 'w'], ['file', "$root/err.txt", 'w']], $pp, $root, $env);
register_shutdown_function(function () use ($srv, $root) { proc_terminate($srv); exec('rm -rf ' . escapeshellarg($root)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$cookie = '';
function go($path, $post = null) {
    global $port, $cookie;
    $o = ['ignore_errors' => true, 'follow_location' => 0, 'header' => "Origin: http://127.0.0.1:$port\r\nCookie: $cookie\r\n"];
    if ($post !== null) { $o['method'] = 'POST'; $o['content'] = http_build_query($post); $o['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n"; }
    $body = (string)file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => $o]));
    $loc = '';
    foreach ($http_response_header as $h) {
        if (preg_match('/^Set-Cookie: (mb_admin=[^;]+)/i', $h, $m)) $cookie = $m[1];
        if (preg_match('/^Location: (.+)/i', $h, $m)) $loc = $m[1];
    }
    preg_match('/ (\d{3})/', $http_response_header[0], $m);
    return [(int)$m[1], html_entity_decode($body, ENT_QUOTES), $loc];
}
check(go('/admin/calc.php', ['principal' => '1'])[2] === 'login.php', 'the preview needs a sign-in');
go('/admin/login.php', ['email' => '', 'password' => 'owner-password']);
$old = go('/admin/loan.php?id=1');
check($old[0] === 200 && strpos($old[1], 'Oldbor') !== false && strpos($old[1], 'Payment schedule') === false, 'a loan from before opens unchanged');

$mon = function ($n) { return lc_add_months(date('Y-m-01'), $n); };
$new = ['borrower' => 'Amy', 'principal' => '200,000', 'rate' => '7', 'start_date' => $mon(-4), 'term_months' => '60', 'maturity_date' => '', 'daycount' => '30360', 'pay_type' => 'amort', 'amort_months' => '360',
        'points' => '2', 'orig_fee' => '500', 'late_value' => '5', 'late_days' => '0', 'late_type' => 'pct', 'prepay_type' => 'pct', 'prepay_value' => '3', 'prepay_months' => '12', 'exit_points' => '1'];
$q = json_decode(go('/admin/calc.php', $new)[1], true);
check(strpos($q['payments'] ?? '', '$1,330.60 every month, 59 payments, then a balloon of $189,59') === 0, 'preview: ' . json_encode($q));
check(strpos(go('/admin/index.php', ['amort_months' => '36'] + $new)[1], 'shorter than the term') !== false, 'amortization shorter than the term is refused');
$r = go('/admin/index.php', $new); preg_match('/id=(\d+)/', $r[2], $m); $lid = (int)($m[1] ?? 0);
check($lid > 1, 'amortized loan saved');
foreach ([-3, -2] as $k) go("/admin/loan.php?id=$lid", ['action' => 'entry', 'type' => 'payment', 'entry_date' => $mon($k), 'amount' => '1330.60']);
$lone = strtotime('today') > strtotime($mon(0)) ? 2 : 1; // the 1st itself isn't late yet
$body = go("/admin/loan.php?id=$lid")[1];
check(strpos($body, $lone === 2 ? '2 payments are late' : 'A payment is late') !== false && strpos($body, 'Balloon') !== false, 'late payments flagged');
check(strpos($body, 'Add $66.53 late charge') !== false, 'late charge offered');
go("/admin/loan.php?id=$lid", ['action' => 'late_charge', 'for_due' => $mon(-1)]);
go("/admin/loan.php?id=$lid", ['action' => 'late_charge', 'for_due' => $mon(-1)]);
same((int)$db->query("SELECT COUNT(*) FROM entries WHERE type = 'late'")->fetchColumn(), 1, 'one late charge per payment');
check(strpos(go('/admin/index.php')[1], $lone === 2 ? '2 payments late' : 'Payment late') !== false, 'late payments on the loan list');
check(count(explode("\n", trim(go("/admin/loan.php?id=$lid&schedule=csv")[1]))) === 61, 'schedule download');
check(go('/admin/export.php')[0] === 200, 'export');

// Editing keeps the terms, starting with what the form itself shows.
check(preg_match('/<option value="30360" selected>/', $body) === 1, 'the edit form shows the loan\'s own day count');
$row = $db->query("SELECT * FROM loans WHERE id = $lid")->fetch(PDO::FETCH_ASSOC);
$edit = ['action' => 'edit', 'term_months' => '', 'maturity_date' => $row['maturity_date']] + $new;
go("/admin/loan.php?id=$lid", $edit);
$again = $db->query("SELECT * FROM loans WHERE id = $lid")->fetch(PDO::FETCH_ASSOC);
unset($row['updated_at'], $again['updated_at']); same($again, $row, 'saving without changes');

// The note.
go("/admin/note.php?loan=$lid");
$text = $db->query("SELECT body FROM notes WHERE loan_id = $lid")->fetchColumn();
foreach (['59 consecutive installments of $1,330.60 each, due on the 1st day of each month', 'amortization period of 360 months', 'REQUIRES A BALLOON PAYMENT', 'origination fee of $4,000.00 (2% of the original principal amount)',
          'closing fees of $500.00', 'exit fee of $2,000.00', 'prepayment charge of 3%', 'late charge of 5% of the late payment'] as $want) check(strpos($text, $want) !== false, "note says: $want");
check(strpos($text, 'without penalty') === false, 'note drops the no-penalty wording');
go("/admin/loan.php?id=$lid", ['rate' => '8'] + $edit);
$nid = (int)$db->query("SELECT id FROM notes WHERE loan_id = $lid")->fetchColumn();
check(strpos(go("/admin/note.php?id=$nid")[1], "loan's terms changed") !== false, 'draft note warns when the loan changes');
$r = go("/admin/note.php?id=$nid", ['action' => 'send', 'body' => $text, 'borrower_email' => 'a@example.com']);
check($r[0] === 200 && strpos($r[1], 'terms changed since the text') !== false, 'an out-of-date note is not sent');
go("/admin/loan.php?id=$lid", $edit);

// Borrower page, then payoff with its charges, then undo.
go("/admin/loan.php?id=$lid", ['action' => 'share_on']);
$tok = $db->query("SELECT share_token FROM loans WHERE id = $lid")->fetchColumn();
$pub = go("/loan/?k=$tok")[1];
check(strpos($pub, 'Payment schedule') !== false && strpos($pub, 'Past due') !== false && strpos($pub, 'late charge</button>') === false, 'borrower sees the schedule without controls');
$po = json_decode(go("/admin/loan.php?id=$lid&quote=" . date('Y-m-d'))[1], true);
check(strpos($po['extra'], 'prepayment charge') !== false && strpos($po['extra'], '$2,000.00 exit fee') !== false, 'quote names the charges');
go("/admin/loan.php?id=$lid", ['action' => 'entry', 'type' => 'payoff', 'entry_date' => date('Y-m-d'), 'amount' => '']);
$body = go("/admin/loan.php?id=$lid")[1];
check(strpos($body, 'Paid off in full') !== false && preg_match('/Balance left<\/span><strong>\$0\.00/', $body), 'payoff clears the loan');
same((int)$db->query("SELECT SUM(amount_cents) FROM entries WHERE type = 'payoff'")->fetchColumn(), $po['payoff'], 'payoff amount');
$pe = (int)$db->query("SELECT id FROM entries WHERE type = 'payoff'")->fetchColumn();
go("/admin/loan.php?id=$lid", ['action' => 'delete_entry', 'entry_id' => $pe]);
same((int)$db->query("SELECT COUNT(*) FROM entries WHERE type IN ('payoff', 'prepay', 'exit')")->fetchColumn(), 0, 'undoing a payoff removes its charges');
$warn = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)/', file("$root/err.txt"));
check(!$warn, 'no PHP warnings: ' . implode("\n", $warn));

echo $fail ? "$fail schedule check(s) failed\n" : "Schedule checks passed\n";
exit($fail ? 1 : 0);
