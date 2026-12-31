<?php
// Borrower view: read-only page for one loan, opened with a private link, an
// access code or a borrower account (see admin/lib/borrowers.php).
define('LC_PUBLIC', true);
require __DIR__ . '/../admin/lib/bootstrap.php';
const A = '../admin/';

$k = $_GET['k'] ?? '';
$me = current_borrower();
$inAccount = false;

if ($k === '' && $me && isset($_GET['id'])) {
    // A loan opened from the borrower's account.
    $loan = borrower_loan($me, $_GET['id']);
    if (!$loan) { http_response_code(404); lc_fail('This loan isn\'t in your account, or your lender turned off online access. Please contact your lender.'); }
    $inAccount = true;
} elseif ($k === '') {
    // Entry page: sign in, or open one loan with its access code. Signed in: list of loans.
    $err = $codeErr = '';
    $email = post('email');
    // A loan to add to the account once signed in (from "Sign in" on a loan opened by link).
    $add = is_string($_GET['add'] ?? null) && preg_match('/^[a-f0-9]{48}$/', $_GET['add']) ? $_GET['add'] : '';
    if ($me && $add) redirect('/loan/?k=' . $add);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'signin') {
        csrf_check(false);
        if ($wait = lc_throttle_check('throttle-borrower-login.json')) {
            $err = "Too many tries. Please wait $wait minutes.";
        } else {
            $b = borrower_by_email($email);
            $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            // Same work whether or not the account exists.
            $ok = password_verify($pw, $b ? $b['hash'] : '$2y$10$67Y02DJCoqfxGejJw0TGAeImMEYB7JTrKLGEWoI95DQ4SaHUJy5se');
            if ($b && $ok) {
                lc_throttle_clear('throttle-borrower-login.json');
                borrower_sign_in($b);
                if ($add && ($l = loan_by_share($add))) { borrower_connect($b, $l); redirect('/loan/?id=' . (int)$l['id']); }
                redirect('/loan/?home=1');
            }
            lc_throttle_fail('throttle-borrower-login.json', 5, 100);
            usleep(300000);
            $err = 'Wrong email or password.';
        }
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($wait = lc_throttle_check('throttle-borrower.json')) {
            $codeErr = "Too many tries. Please wait $wait minutes.";
        } else {
            $code = lc_code_clean(post('code'));
            $row = null;
            if (strlen($code) === 10) {
                $st = db()->prepare('SELECT * FROM loans WHERE share_code = ? AND share_token IS NOT NULL');
                $st->execute([$code]);
                $row = $st->fetch();
            }
            if ($row && $me) {
                csrf_check(false);
                borrower_connect($me, $row);
                flash('Loan added to your account.');
                redirect('/loan/?id=' . (int)$row['id']);
            }
            if ($row) redirect('/loan/?k=' . $row['share_token']);
            lc_throttle_fail('throttle-borrower.json', 10, 100);
            usleep(300000);
            $codeErr = "That code didn't match a loan. Check it and try again, or ask your lender for a new one.";
        }
    }
    if ($me) {
        $loans = borrower_loans($me);
        // Right after signing in, go straight to the loan when there's only one.
        if (isset($_GET['home']) && count($loans) === 1) redirect('/loan/?id=' . (int)$loans[0]['id']);
        page_head('My loans · Loan Center', false, A);
        echo borrower_nav($me);
        ?>
        <main class="wrap">
          <?= borrower_flash() ?>
          <div class="head"><h1>My loans</h1></div>
          <?php if (!$loans): ?><p class="muted">No loans in your account yet. Add one below with the access code from your lender, or ask them to invite <?= h($me['email']) ?>.</p><?php endif; ?>
          <?php foreach ($loans as $l):
              $on = loan_as_of($l); $en = load_entries($l['id']); $c = lc_compute($l, $en, $on); $s = lc_status($l, $en, $on); $done = $l['status'] === 'paid_off'; ?>
            <a class="card loancard" href="./?id=<?= (int)$l['id'] ?>">
              <span><strong><?= h($l['borrower']) ?></strong>
                <?php if ($done): ?><span class="tag tag--done">Paid off</span><?php elseif ($s && $s['behind']): ?><span class="tag tag--late">Past due</span><?php elseif ($l['maturity_date'] && $l['maturity_date'] < today()): ?><span class="tag tag--late">Past maturity</span><?php endif; ?>
                <small class="muted">From <?= h(loan_lender($l)['name']) ?><?= $l['collateral'] ? ' · ' . h($l['collateral']) : '' ?></small></span>
              <?php if (!$done && $s && $s['next']): ?><span class="loancard__n"><small class="muted">Next payment · <?= h(nice_date($s['next']['date'])) ?></small><strong><?= money($s['next']['amount']) ?></strong></span><?php endif; ?>
              <span class="loancard__n"><small class="muted"><?= $done ? 'Balance' : 'Payoff today' ?></small><strong><?= money($c['payoff']) ?></strong></span>
            </a>
          <?php endforeach; ?>
          <form method="post" action="./" class="card stack">
            <h3>Add another loan</h3>
            <?php if ($codeErr): ?><p class="err"><?= h($codeErr) ?></p><?php endif; ?>
            <?= csrf_field() ?>
            <div class="sharerow"><input name="code" required aria-label="Access code" autocomplete="off" autocapitalize="characters" placeholder="Access code, XXXXX-XXXXX"><button class="btn btn--sm btn--ghost">Add loan</button></div>
          </form>
          <p class="muted small">Signed in as <?= h($me['email']) ?>. <a href="join.php?reset=1">Change password</a></p>
        </main>
        <?php
        page_foot(A);
        exit;
    }
    page_head('Loan Center', false, A);
    ?>
    <main class="wrap narrow entry">
      <?= borrower_flash() ?>
      <form method="post" class="card stack">
        <h1><span class="brand__mark">MB</span> Loan Center</h1>
        <p class="muted">Borrowers: sign in to see your balance, payoff and payment history.</p>
        <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
        <?= csrf_field() ?><input type="hidden" name="action" value="signin">
        <label>Email<input type="email" name="email" required autocomplete="username" value="<?= h($email) ?>"></label>
        <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
        <button class="btn">Sign in</button>
        <p class="small muted">New here? <a href="join.php<?= $add ? '?k=' . h($add) : '' ?>">Create an account</a> · <a href="join.php?reset=1">Forgot your password?</a></p>
      </form>
      <form method="post" action="./" class="card stack">
        <h3>Have an access code?</h3>
        <?php if ($codeErr): ?><p class="err"><?= h($codeErr) ?></p><?php endif; ?>
        <label>View your loan without an account<input name="code" required autocomplete="off" autocapitalize="characters" placeholder="XXXXX-XXXXX"></label>
        <button class="btn btn--ghost">View my loan</button>
      </form>
      <p class="muted small center">Lender? <a href="../admin/">Sign in here</a>.</p>
    </main>
    <?php
    page_foot(A);
    exit;
} else {
    if (!is_string($k) || !preg_match('/^[a-f0-9]{48}$/', $k)) {
        http_response_code(404);
        lc_fail('This link is not valid. Please ask your lender for a new one.');
    }
    if ($wait = lc_throttle_check('throttle-borrower.json')) {
        http_response_code(429);
        lc_fail("Too many tries. Please wait $wait minutes.");
    }
    $loan = loan_by_share($k);
    if (!$loan) {
        lc_throttle_fail('throttle-borrower.json', 10, 100);
        http_response_code(404);
        lc_fail('This link is not valid or has been turned off. Please ask your lender for a new one.');
    }
    if ($me && $_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'save') {
        csrf_check(false);
        borrower_connect($me, $loan);
        flash('Loan added to your account.');
        redirect('/loan/?id=' . (int)$loan['id']);
    }
    $inAccount = $me && borrower_loan($me, $loan['id']);
}

$lender = loan_lender($loan);
$entries = load_entries($loan['id']);
$closed = $loan['status'] === 'paid_off';
$asOf = loan_as_of($loan);
$c = lc_compute($loan, $entries, $asOf);
$today = today();
$sched = lc_status($loan, $entries, $asOf);
$qd = $_GET['d'] ?? '';
$quote = (!$closed && is_string($qd) && lc_date($qd) && $qd >= $today && $qd <= date('Y-m-d', strtotime('+1 year')))
    ? lc_compute($loan, $entries, $qd) : null;
$rate = function ($r) { return rtrim(rtrim(number_format((float)$r, 3), '0'), '.') . '%'; };

page_head('Your loan · ' . $loan['borrower'], false, A);
if ($me) echo borrower_nav($me);
?>
<main class="wrap">
  <?= borrower_flash() ?>
  <?php if (!$me): ?>
    <p class="flash flash--info noprint">Want to come back without this link? <a href="join.php?k=<?= h($k) ?>">Create an account</a> or <a href="./?add=<?= h($k) ?>">sign in</a>.</p>
  <?php elseif (!$inAccount): ?>
    <form method="post" class="flash flash--info noprint"><?= csrf_field() ?><input type="hidden" name="action" value="save">This loan isn't in your account yet. <button class="link">Add it to my account</button></form>
  <?php endif; ?>
  <div class="portal-head">
    <p class="muted"><span class="brand__mark">MB</span>&nbsp; Loan statement from <?= h($lender['name']) ?></p>
    <h1><?= h($loan['borrower']) ?>
      <?php if ($closed): ?><span class="tag tag--done">Paid off <?= h(nice_date($loan['closed_date'])) ?></span>
      <?php elseif ($loan['maturity_date'] && $loan['maturity_date'] < $today): ?><span class="tag tag--late">Past maturity</span><?php endif; ?>
    </h1>
    <p class="muted"><?= money($loan['principal_cents']) ?> funded <?= h(nice_date($loan['start_date'])) ?>
      <?= $loan['maturity_date'] ? ' · due ' . h(nice_date($loan['maturity_date'])) : '' ?>
      · <?= h($rate($loan['rate'])) ?> per year, <?= h(strtolower(LC_METHODS[$loan['method']])) ?> (<?= h(LC_DAYCOUNTS[$loan['daycount']]) ?>)
      <?= $loan['default_rate'] !== null ? ' · ' . h($rate($loan['default_rate'])) . ' after the due date' : '' ?>
      <?= $loan['collateral'] ? '<br>' . h($loan['collateral']) : '' ?></p>
    <?php if ($sched): ?><p><?= h(lc_payment_summary($loan, $sched['plan'])) ?></p><?php endif; ?>
  </div>

  <section class="stats">
    <?php if ($sched && !$closed && $sched['next']): ?><div><span>Next payment · <?= h(nice_date($sched['next']['date'])) ?></span><strong><?= money($sched['next']['amount']) ?></strong></div><?php endif; ?>
    <?php if ($sched && !$closed && $sched['behind']): ?><div><span>Past due</span><strong class="bad"><?= money($sched['behind']) ?></strong></div><?php endif; ?>
    <div><span>Principal owed</span><strong><?= money($c['principal']) ?></strong></div>
    <div><span>Interest owed</span><strong><?= money($c['interest']) ?></strong></div>
    <?php if ($c['fees']): ?><div><span>Fees owed</span><strong><?= money($c['fees']) ?></strong></div><?php endif; ?>
    <div class="hl"><span><?= $closed ? 'Balance' : 'Payoff today' ?></span><strong><?= money($c['payoff']) ?></strong></div>
    <?php if (!$closed): ?><div><span>Interest per day</span><strong><?= money($c['per_diem']) ?></strong></div><?php endif; ?>
    <div><span>Paid so far</span><strong><?= money($c['total_paid']) ?></strong></div>
  </section>

  <?php if (!$closed): ?>
  <form method="get" class="card stack">
    <h3>Payoff on a future date</h3>
    <input type="hidden" name="<?= $k === '' ? 'id' : 'k' ?>" value="<?= h($k === '' ? $loan['id'] : $k) ?>">
    <div class="sharerow">
      <input type="date" name="d" required min="<?= h($today) ?>" value="<?= h($quote ? $qd : $today) ?>">
      <button class="btn btn--sm btn--ghost">Show payoff</button>
    </div>
    <?php if ($quote): ?>
      <p>Payoff on <?= h(nice_date($qd)) ?>: <strong><?= money($quote['payoff']) ?></strong>
        <span class="muted">(principal <?= money($quote['principal']) ?> + interest <?= money($quote['interest']) ?><?= $quote['fees'] ? ' + fees ' . money($quote['fees']) : '' ?><?php foreach (LC_PAYOFF_FEES as $fk => $label) if ($quote[$fk]) echo ' + ' . h(strtolower($label)) . ' ' . money($quote[$fk]); ?>), assuming no other payments before then.</span></p>
    <?php endif; ?>
  </form>
  <?php endif; ?>

  <?php if (!$closed && ($c['prepay'] || $c['exit'])): ?>
    <p class="muted small">Payoff today includes <?= h(implode(' and ', array_filter([$c['prepay'] ? 'a ' . money($c['prepay']) . ' prepayment charge' : '', $c['exit'] ? 'a ' . money($c['exit']) . ' exit fee' : '']))) ?>.</p>
  <?php endif; ?>
  <?php if ($sched && ($sched['past'] || $sched['future'])): ?>
  <h2 class="h3">Payment schedule</h2>
  <?php schedule_table($sched); endif; ?>

  <h2 class="h3">Payment history</h2>
  <div class="tablewrap">
  <table class="ledger">
    <thead><tr><th>Date</th><th>Item</th><th class="r">Amount</th><th class="r hide-sm">To interest</th><th class="r hide-sm">To principal</th><th class="r">Principal left</th></tr></thead>
    <tbody>
    <?php foreach ($c['rows'] as $r): ?>
      <tr>
        <td><?= h(nice_date($r['date'])) ?></td>
        <td><?= $r['type'] === 'start' ? 'Loan funded' : h(lc_entry_label($r['type'])) ?></td>
        <td class="r"><?= money($r['amount']) ?></td>
        <td class="r hide-sm"><?= ($r['to_interest'] || $r['to_fees']) ? money($r['to_interest'] + $r['to_fees']) : '' ?></td>
        <td class="r hide-sm"><?= $r['to_principal'] ? money($r['to_principal']) : '' ?></td>
        <td class="r"><?= money($r['principal']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="muted portal-foot">Figures as of <?= h(nice_date($asOf)) ?>. Questions about this loan? Contact <?= h($lender['short']) ?> directly.<?= $k === '' ? '' : ' Please keep this link private.' ?></p>
</main>
<?php page_foot(A);
