<?php
require __DIR__ . '/lib/bootstrap.php';
require_login();

$errors = [];
$form = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    [$d, $errors] = loan_from_post();
    if (!$errors) {
        $newId = save_loan($d);
        flash('Loan to ' . $d['borrower'] . ' added.');
        redirect('loan.php?id=' . $newId);
    }
    $form = $_POST;
    $form['_open_more'] = true;
}

$viewed = viewed_lender();
$q = $viewed ? 'lender=' . (int)$viewed['id'] . '&amp;' : '';
$show = ($_GET['show'] ?? '') === 'all' ? 'all' : (($_GET['show'] ?? '') === 'closed' ? 'closed' : 'active');
$where = 'WHERE ' . view_where($viewed) . ($show === 'all' ? '' : ($show === 'closed' ? " AND status = 'paid_off'" : " AND status = 'active'"));
$loans = db()->query("SELECT * FROM loans $where ORDER BY status, COALESCE(maturity_date, '9999'), start_date")->fetchAll();
$counts = db()->query("SELECT status, COUNT(*) n FROM loans WHERE " . view_where($viewed) . " GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

$tot = ['principal' => 0, 'interest' => 0, 'payoff' => 0, 'per_diem' => 0, 'behind' => 0];
$scheduled = false;
$rows = [];
foreach ($loans as $l) {
    $en = load_entries($l['id']);
    $c = lc_compute($l, $en, loan_as_of($l));
    $s = $l['status'] === 'active' ? lc_status($l, $en, loan_as_of($l)) : null;
    if ($s) { $tot['behind'] += $s['behind']; $scheduled = true; }
    if ($l['status'] === 'active') foreach (['principal', 'interest', 'payoff', 'per_diem'] as $k) $tot[$k] += $c[$k];
    $rows[] = [$l, $c, $s];
}
$today = today();

page_head(is_lender(current_user()) ? 'Loans · Loan Center' : 'Loans · Admin', true);
?>
<main class="wrap">
  <?php $me = current_user(); if (!empty($me['must_change'])): ?>
    <p class="flash flash--warn">You're using the starting password. <a href="password.php">Change it now</a>.</p>
  <?php elseif (empty($me['email'])): ?>
    <p class="flash flash--warn">Add your email on the <a href="password.php">Account</a> page. You'll need it to sign in once there are other admins, and to reset a forgotten password.</p>
  <?php endif; ?>
  <?php if ($viewed): ?><p class="crumb"><a href="lenders.php">← Lenders</a></p><?php endif; ?>
  <div class="head">
    <h1><?= $viewed ? h($viewed['name']) . '\'s loans <span class="tag tag--share">View only</span>' : 'Loans' ?></h1>
    <?php if ($viewed && $viewed['active']): ?><p><?= act_as_button($viewed['id'], 'Open as ' . $viewed['name'] . ' to make changes') ?></p><?php endif; ?>
    <p class="muted">Balances as of today, <?= h(nice_date($today)) ?>. <a href="export.php<?= $viewed ? '?lender=' . (int)$viewed['id'] : '' ?>">Export CSV</a><?= is_lender($me) ? '<br><small>The site\'s admins can view your loans and help fix them. Other lenders can\'t see them.</small>' : '' ?></p>
  </div>

  <?php if (($counts['active'] ?? 0) > 0): ?>
  <section class="stats">
    <div><span>Principal out</span><strong><?= money($tot['principal']) ?></strong></div>
    <div><span>Accrued interest</span><strong><?= money($tot['interest']) ?></strong></div>
    <div><span>Total payoff</span><strong><?= money($tot['payoff']) ?></strong></div>
    <div><span>Earning per day</span><strong><?= money($tot['per_diem']) ?></strong></div>
    <?php if ($scheduled): ?><div><span>Past-due payments</span><strong<?= $tot['behind'] ? ' class="bad"' : '' ?>><?= money($tot['behind']) ?></strong></div><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (!$viewed): ?>
  <details class="card newloan" <?= ($errors || !$loans) ? 'open' : '' ?>>
    <summary><span class="btn btn--sm">+ New loan</span></summary>
    <form method="post" class="stack">
      <?= csrf_field() ?>
      <?php foreach ($errors as $e): ?><p class="err"><?= h($e) ?></p><?php endforeach; ?>
      <?php loan_form_fields($form, true) ?>
      <div><button class="btn">Save loan</button></div>
    </form>
  </details>
  <?php endif; ?>

  <nav class="tabs">
    <a href="?<?= $q ?>show=active" class="<?= $show === 'active' ? 'on' : '' ?>">Active (<?= (int)($counts['active'] ?? 0) ?>)</a>
    <a href="?<?= $q ?>show=closed" class="<?= $show === 'closed' ? 'on' : '' ?>">Paid off (<?= (int)($counts['paid_off'] ?? 0) ?>)</a>
    <a href="?<?= $q ?>show=all" class="<?= $show === 'all' ? 'on' : '' ?>">All</a>
  </nav>

  <?php if (!$rows): ?>
    <p class="muted empty"><?= $show === 'active' ? ($viewed ? 'No active loans yet.' : 'No active loans yet. Use “New loan” above.') : 'Nothing here yet.' ?></p>
  <?php else: ?>
  <div class="tablewrap">
  <table class="loans">
    <thead><tr><th>Borrower</th><th class="hide-sm">Funded</th><th>Matures</th><th class="r hide-sm">Rate</th><th class="r hide-sm">Principal</th><th class="r hide-sm">Interest</th><th class="r">Payoff</th></tr></thead>
    <tbody>
    <?php foreach ($rows as [$l, $c, $s]):
        $tag = '';
        if ($l['status'] === 'paid_off') {
            $tag = '<span class="tag tag--done">Paid off ' . h(nice_date($l['closed_date'])) . '</span>';
        } elseif ($l['maturity_date'] && $l['maturity_date'] < $today) {
            $tag = '<span class="tag tag--late">' . lc_days($l['maturity_date'], $today, 'act365') . ' days past due</span>';
        } elseif ($l['maturity_date'] && lc_days($today, $l['maturity_date'], 'act365') <= 30) {
            $tag = '<span class="tag tag--soon">Due in ' . lc_days($today, $l['maturity_date'], 'act365') . ' days</span>';
        }
        $pay = '';
        if ($s && $s['behind']) {
            $pay = '<span class="tag tag--' . ($s['missed'] ? 'late">' . ($s['missed'] > 1 ? $s['missed'] . ' payments late' : 'Payment late') : 'soon">Payment due') . ' · ' . money($s['behind']) . '</span>';
        } elseif ($s && $s['next'] && !$s['next']['final']) {
            $pay = '<small class="muted">Next: ' . money($s['next']['amount']) . ' on ' . h(nice_date($s['next']['date'])) . '</small>';
        }
    ?>
      <tr data-href="loan.php?id=<?= (int)$l['id'] ?>">
        <td><a href="loan.php?id=<?= (int)$l['id'] ?>"><strong><?= h($l['borrower']) ?></strong></a><?= $l['share_token'] ? ' <span class="tag tag--share" title="Borrower link is on">shared</span>' : '' ?><?= $l['collateral'] ? '<br><small class="muted">' . h($l['collateral']) . '</small>' : '' ?></td>
        <td class="hide-sm"><?= h(nice_date($l['start_date'])) ?></td>
        <td><?= $l['maturity_date'] ? h(nice_date($l['maturity_date'])) : '<span class="muted">Open</span>' ?><?= $tag ? '<br>' . $tag : '' ?><?= $pay ? '<br>' . $pay : '' ?></td>
        <td class="r hide-sm"><?= h(rtrim(rtrim(number_format((float)$l['rate'], 3), '0'), '.')) ?>%</td>
        <td class="r hide-sm"><?= money($c['principal']) ?></td>
        <td class="r hide-sm"><?= money($c['interest']) ?></td>
        <td class="r"><strong><?= money($c['payoff']) ?></strong></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</main>
<?php page_foot();
