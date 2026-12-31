<?php
require __DIR__ . '/lib/bootstrap.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$loan = load_loan($id);
$ro = loan_readonly($loan); // an admin looking at a lender's loan
$self = 'loan.php?id=' . $id;

// Payoff quote for any date (used by the payment form).
if (isset($_GET['quote'])) {
    header('Content-Type: application/json');
    $d = (string)$_GET['quote'];
    if (!lc_date($d) || $d < $loan['start_date']) { echo json_encode(['error' => 'bad date']); exit; }
    $c = lc_compute($loan, load_entries($id), $d);
    $extra = '';
    foreach (LC_PAYOFF_FEES as $k => $label) if ($c[$k]) $extra .= ' and a ' . money($c[$k]) . ' ' . strtolower($label);
    echo json_encode(['extra' => $extra, 'payoff' => $c['payoff'], 'payoff_fmt' => money($c['payoff']), 'interest_fmt' => money($c['interest'])]);
    exit;
}

// The payment schedule as a spreadsheet.
if (($_GET['schedule'] ?? '') === 'csv' && lc_has_schedule($loan)) {
    $s = lc_status($loan, load_entries($id), loan_as_of($loan));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="payment-schedule-' . $id . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Due', 'Payment', 'Interest', 'Principal', 'Balance after', 'Status', 'Paid on']);
    foreach ($s['past'] as $p) fputcsv($out, [$p['date'], $p['due'] / 100, '', '', '', ['paid' => 'Paid', 'paid_late' => 'Paid late', 'late' => 'Late', 'due' => 'Due'][$p['state']], $p['paid_on']]);
    foreach ($s['future'] as $p) fputcsv($out, [$p['date'], $p['due'] / 100, $p['to_interest'] / 100, $p['to_principal'] / 100, $p['balance'] / 100, $p['final'] ? ($s['balloon'] ? 'Balloon' : 'Final payment') : 'Upcoming', '']);
    exit;
}

$errors = [];
$editForm = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');

    if ($action === 'entry') {
        $type = post('type');
        $date = post('entry_date');
        $amtRaw = post('amount');
        if (!isset(LC_ENTRY_TYPES[$type])) $errors[] = 'Pick what kind of entry this is.';
        if (!lc_date($date)) $errors[] = 'Enter a valid date.';
        elseif ($date < $loan['start_date']) $errors[] = 'The date is before the loan was funded.';
        $amt = parse_money($amtRaw);
        if ($type === 'payoff' && $amtRaw === '' && lc_date($date)) {
            $amt = lc_compute($loan, load_entries($id), $date)['payoff'];
        }
        if (!$amt) $errors[] = 'Enter an amount, e.g. 1500 or 1,500.00.';
        if (!$errors) {
            $db = db();
            $db->beginTransaction();
            $ins = $db->prepare('INSERT INTO entries (loan_id, entry_date, type, amount_cents, note, created_at, created_by) VALUES (?,?,?,?,?,?,?)');
            $waived = 0;
            if ($type === 'payoff') {
                // Prepayment charge and exit fee go on the books with the payoff.
                // Taking less than the full payoff waives them first.
                $q = lc_compute($loan, load_entries($id), $date);
                $room = max(0, $amt - $q['balance']);
                foreach (LC_PAYOFF_FEES as $k => $label) {
                    $take = min($q[$k], $room);
                    $room -= $take; $waived += $q[$k] - $take;
                    if ($take) $ins->execute([$id, $date, $k, $take, 'Added with the payoff', now_stamp(), real_user()['id']]);
                }
            }
            $ins->execute([$id, $date, $type, $amt, post('note'), now_stamp(), real_user()['id']]);
            if ($type === 'payoff') {
                $db->prepare("UPDATE loans SET status = 'paid_off', closed_date = ?, updated_at = ? WHERE id = ?")
                   ->execute([$date, now_stamp(), $id]);
                $after = lc_compute(load_loan($id), load_entries($id), $date);
                $db->commit();
                if ($after['payoff'] > 0) {
                    flash('Payoff of ' . money($amt) . ' recorded and the loan is closed, but it was ' . money($after['payoff'])
                        . ' short of the full payoff. If that was a mistake, delete the payoff below.', 'warn');
                } elseif ($after['credit'] > 0) {
                    flash('Payoff recorded and the loan is closed. The borrower overpaid by ' . money($after['credit']) . '.', 'warn');
                } else {
                    flash('Paid off in full: ' . money($amt) . '. The loan is closed.' . ($waived ? ' ' . money($waived) . ' of payoff charges was waived.' : ''));
                }
            } else {
                $db->commit();
                flash(LC_ENTRY_TYPES[$type] . ' of ' . money($amt) . ' recorded.');
            }
            redirect($self);
        }
    } elseif ($action === 'delete_entry') {
        $st = db()->prepare('SELECT * FROM entries WHERE id = ? AND loan_id = ?');
        $st->execute([(int)post('entry_id'), $id]);
        $e = $st->fetch();
        if ($e) {
            db()->prepare('DELETE FROM entries WHERE id = ?')->execute([$e['id']]);
            if ($e['type'] === 'payoff') {
                db()->prepare("DELETE FROM entries WHERE loan_id = ? AND entry_date = ? AND type IN ('prepay', 'exit')")->execute([$id, $e['entry_date']]);
                db()->prepare("UPDATE loans SET status = 'active', closed_date = NULL, updated_at = ? WHERE id = ?")->execute([now_stamp(), $id]);
                flash('Payoff deleted. The loan is open again.');
            } else {
                flash('Entry deleted.');
            }
        }
        redirect($self);
    } elseif ($action === 'late_charge') {
        $s = lc_status($loan, load_entries($id), loan_as_of($loan));
        foreach ($s['past'] ?? [] as $p) {
            if ($p['date'] !== post('for_due') || !$p['late_charge']) continue;
            db()->prepare("INSERT INTO entries (loan_id, entry_date, type, amount_cents, note, created_at, created_by, for_due) VALUES (?,?,'late',?,?,?,?,?)")
                ->execute([$id, $p['charge_date'], $p['late_charge'], 'For the ' . nice_date($p['date']) . ' payment', now_stamp(), real_user()['id'], $p['date']]);
            flash('Late charge of ' . money($p['late_charge']) . ' added for the ' . nice_date($p['date']) . ' payment.');
        }
        redirect($self);
    } elseif ($action === 'edit') {
        [$d, $errors] = loan_from_post();
        if (!$errors) {
            save_loan($d, $id);
            flash('Loan details saved.');
            redirect($self);
        }
        $editForm = $_POST;
        $editForm['_open_more'] = true;
    } elseif ($action === 'share_on') {
        db()->prepare('UPDATE loans SET share_token = ?, share_code = ?, updated_at = ? WHERE id = ?')->execute([bin2hex(random_bytes(24)), lc_new_code(), now_stamp(), $id]);
        flash($loan['share_token'] ? 'New borrower link made. The old link no longer works.' : 'Borrower link made. Copy it and send it to ' . $loan['borrower'] . '.');
        redirect($self);
    } elseif ($action === 'invite_borrower') {
        $to = post('borrower_email');
        if (!lc_valid_email($to)) {
            $errors[] = 'Enter a valid email address for the borrower.';
        } else {
            if (!$loan['share_token']) {
                $loan['share_token'] = bin2hex(random_bytes(24));
                $loan['share_code'] = lc_new_code();
            } elseif (!$loan['share_code']) {
                $loan['share_code'] = lc_new_code();
            }
            $lender = loan_lender($loan);
            $ok = lc_mail($to, "Your loan with {$lender['name']}: online access",
                "Hi {$loan['borrower']},\n\nYou can now check your loan with {$lender['name']} online any time: current balance, payoff amount and payment history.\n\n"
                . "Open your loan:\n" . share_url($loan['share_token']) . "\n\n"
                . "Or go to markbitton.com, click \"Loan Center\" at the bottom of the page, and enter your access code: " . lc_code_fmt($loan['share_code']) . "\n\n"
                . "Want to sign in any time without this link? Create an account with this email address (optional):\n" . site_url('/loan/join.php?k=' . $loan['share_token']) . "\n\n"
                . "Please keep this link and code private. Questions? Just reply to this email.\n\n{$lender['name']}\n",
                current_user()['email'] ?? '', $lender['from'], lc_borrower_invite_html($loan, $lender));
            db()->prepare('UPDATE loans SET share_token = ?, share_code = ?, borrower_email = ?, invited_at = ?, updated_at = ? WHERE id = ?')
                ->execute([$loan['share_token'], $loan['share_code'], $to, $ok ? now_stamp() : $loan['invited_at'], now_stamp(), $id]);
            flash($ok ? "Invite emailed to $to." : "Couldn't send the email from the server. Copy the link and code below and send them yourself.", $ok ? 'ok' : 'warn');
            redirect($self);
        }
    } elseif ($action === 'share_off') {
        db()->prepare('UPDATE loans SET share_token = NULL, share_code = NULL, invited_at = NULL, updated_at = ? WHERE id = ?')->execute([now_stamp(), $id]);
        flash('Borrower access turned off.');
        redirect($self);
    } elseif ($action === 'delete_loan') {
        if (post('confirm') === 'DELETE') {
            db()->prepare('DELETE FROM loans WHERE id = ?')->execute([$id]);
            flash('Loan to ' . $loan['borrower'] . ' deleted.');
            redirect('index.php');
        }
        $errors[] = 'Type DELETE in capitals to delete this loan.';
    }
}

// Links made before access codes existed get a code the first time they're viewed.
if (!$ro && $loan['share_token'] && empty($loan['share_code'])) {
    $loan['share_code'] = lc_new_code();
    db()->prepare('UPDATE loans SET share_code = ? WHERE id = ?')->execute([$loan['share_code'], $id]);
}

$entries = load_entries($id);
// On a lender's loan, name the admin on entries an admin added for them.
$helpers = [];
if ($loan['lender_id'] !== null) {
    $st = db()->prepare('SELECT e.id, u.name FROM entries e JOIN users u ON u.id = e.created_by WHERE e.loan_id = ? AND e.created_by <> ?');
    $st->execute([$id, (int)$loan['lender_id']]);
    $helpers = $st->fetchAll(PDO::FETCH_KEY_PAIR);
}
$asOf = loan_as_of($loan);
$c = lc_compute($loan, $entries, $asOf);
$closed = $loan['status'] === 'paid_off';
$sched = lc_status($loan, $entries, $asOf);
$today = today();

$quoteDate = $_GET['asof'] ?? '';
$quote = (lc_date($quoteDate) && $quoteDate >= $loan['start_date']) ? lc_compute($loan, $entries, $quoteDate) : null;

$terms = rtrim(rtrim(number_format((float)$loan['rate'], 3), '0'), '.') . '% · ' . LC_METHODS[$loan['method']] . ' · ' . LC_DAYCOUNTS[$loan['daycount']];
if ($loan['default_rate'] !== null) $terms .= ' · ' . rtrim(rtrim(number_format((float)$loan['default_rate'], 3), '0'), '.') . '% after maturity';

function invite_form($self, $loan) {
    $email = $loan['borrower_email'] ?: (lc_valid_email(trim($loan['contact'])) ? trim($loan['contact']) : '');
    $sent = $loan['invited_at'] ? '<p class="small muted">Invite last emailed to ' . h($loan['borrower_email']) . ' on ' . h(nice_date(substr($loan['invited_at'], 0, 10))) . '.</p>' : '';
    return $sent . '<form method="post" action="' . h($self) . '" class="sharerow">' . csrf_field()
        . '<input type="hidden" name="action" value="invite_borrower">'
        . '<input type="email" name="borrower_email" required placeholder="borrower@email.com" value="' . h($email) . '">'
        . '<button class="btn btn--sm">' . ($loan['invited_at'] ? 'Email invite again' : 'Email invite to borrower') . '</button></form>';
}

page_head($loan['borrower'] . ' · Loan Center', true);
?>
<main class="wrap">
  <p class="crumb"><a href="index.php<?= $ro ? '?lender=' . (int)$loan['lender_id'] : '' ?>">← <?= $ro ? h(loan_lender($loan)['name']) . '\'s loans' : 'All loans' ?></a><?= $ro ? ' <span class="tag tag--share">View only</span>' : '' ?></p>
  <?php if ($ro && ($rl = active_lender($loan['lender_id']))): ?><p><?= act_as_button($rl['id'], 'Fix this loan as ' . $rl['name'], $id) ?></p><?php endif; ?>
  <div class="head">
    <h1><?= h($loan['borrower']) ?>
      <?php if ($closed): ?><span class="tag tag--done">Paid off <?= h(nice_date($loan['closed_date'])) ?></span>
      <?php elseif ($loan['maturity_date'] && $loan['maturity_date'] < $today): ?><span class="tag tag--late">Past due since <?= h(nice_date($loan['maturity_date'])) ?></span><?php endif; ?>
    </h1>
    <p class="muted"><?= money($loan['principal_cents']) ?> funded <?= h(nice_date($loan['start_date'])) ?>
      <?= $loan['maturity_date'] ? ' · matures ' . h(nice_date($loan['maturity_date'])) : ' · no maturity date' ?> · <?= h($terms) ?>
      <?= $loan['collateral'] ? '<br>' . h($loan['collateral']) : '' ?><?= $loan['contact'] ? ' · ' . h($loan['contact']) : '' ?></p>
    <?php $lines = array_filter([
        'Payments' => $sched ? lc_payment_summary($loan, $sched['plan']) : '',
        'Points and fees' => lc_points_summary($loan),
        'Late charge' => $loan['late_value'] ? ($loan['late_type'] === 'flat' ? money($loan['late_value'] * 100) : lc_num($loan['late_value']) . '% of the payment') . ' after ' . (int)$loan['late_days'] . ' days' : '',
        'Prepayment charge' => lc_prepay_summary($loan),
        'Exit fee' => $loan['exit_points'] ? lc_num($loan['exit_points']) . '% of the loan amount, due at payoff' : '',
    ]); if ($lines): ?><dl class="termlist"><?php foreach ($lines as $k => $v): ?><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd><?php endforeach; ?></dl><?php endif; ?>
  </div>

  <?php
    $st = db()->prepare("SELECT id, status FROM notes WHERE loan_id = ? AND status NOT IN ('void', 'superseded') ORDER BY id DESC LIMIT 1");
    $st->execute([$id]);
    $pn = $st->fetch();
  ?>
  <div class="sharerow notebar">
    <?php if (!$ro): ?><a class="btn btn--sm btn--ghost" href="#edit" data-open>Edit loan</a><?php endif; ?>
    <?php if (!$pn && $ro): ?>
      <span class="muted small">No promissory note yet.</span>
    <?php elseif (!$pn): ?>
      <a class="btn btn--sm" href="note.php?loan=<?= (int)$id ?>">Create a Promissory note</a>
    <?php else: ?>
      <a class="btn btn--sm btn--ghost" href="note.php?id=<?= (int)$pn['id'] ?>">Promissory note</a>
      <span class="tag <?= $pn['status'] === 'signed' ? 'tag--done' : 'tag--soon' ?>"><?= h(['draft' => 'Draft', 'out_for_signature' => 'Waiting for signatures', 'signed' => 'Signed'][$pn['status']] ?? $pn['status']) ?></span>
      <?php if (note_outdated(load_note($pn['id']), $loan)): ?><span class="tag tag--late">Doesn't list all advances</span><?php endif; ?>
    <?php endif; ?>
  </div>

  <?php foreach ($errors as $e): ?><p class="err"><?= h($e) ?></p><?php endforeach; ?>

  <?php if ($sched && !$closed && $sched['missed']): ?>
    <p class="err"><strong><?= $sched['missed'] === 1 ? 'A payment is late' : $sched['missed'] . ' payments are late' ?>.</strong> <?= money($sched['behind']) ?> is past due.</p>
  <?php endif; ?>
  <section class="stats">
    <?php if ($sched && !$closed && $sched['next']): ?><div><span>Next payment · <?= h(nice_date($sched['next']['date'])) ?></span><strong><?= money($sched['next']['amount']) ?></strong></div><?php endif; ?>
    <?php if ($sched && !$closed && $sched['behind']): ?><div><span>Past due</span><strong class="bad"><?= money($sched['behind']) ?></strong></div><?php endif; ?>
    <div><span>Principal owed</span><strong><?= money($c['principal']) ?></strong></div>
    <div><span>Accrued interest</span><strong><?= money($c['interest']) ?></strong></div>
    <?php if ($c['fees']): ?><div><span>Fees owed</span><strong><?= money($c['fees']) ?></strong></div><?php endif; ?>
    <div class="hl"><span><?= $closed ? 'Balance left' : 'Payoff today' ?></span><strong><?= money($c['payoff']) ?></strong></div>
    <?php if (!$closed): ?><div><span>Per day</span><strong><?= money($c['per_diem']) ?></strong></div><?php endif; ?>
    <div><span>Received so far</span><strong><?= money($c['total_paid']) ?></strong></div>
    <div><span>Interest earned</span><strong><?= money($c['total_interest']) ?></strong></div>
    <?php if (lc_closing_fees($loan)): ?><div><span>Points and fees</span><strong><?= money(lc_closing_fees($loan)) ?></strong></div><?php endif; ?>
  </section>

  <div class="two">
    <?php if (!$ro): ?>
    <form method="post" action="<?= h($self) ?>" class="card stack" id="entryForm" data-quote-url="<?= h($self) ?>&quote=">
      <h3>Record a payment</h3>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="entry">
      <div class="seg" role="radiogroup">
        <?php foreach (LC_ENTRY_TYPES as $k => $label): ?>
          <label><input type="radio" name="type" value="<?= h($k) ?>" <?= $k === ($_POST['type'] ?? 'payment') ? 'checked' : '' ?>><span><?= h($label) ?></span></label>
        <?php endforeach; ?>
      </div>
      <div class="grid g2">
        <label>Date<input type="date" name="entry_date" required value="<?= h($_POST['entry_date'] ?? $today) ?>"></label>
        <label>Amount ($)<input name="amount" inputmode="decimal" value="<?= h($_POST['amount'] ?? '') ?>" placeholder="<?= $sched && $sched['behind'] ? h(number_format($sched['behind'] / 100, 2)) . ' past due' : ($sched && $sched['next'] ? h(number_format($sched['next']['amount'] / 100, 2)) . ' due next' : '0.00') ?>"></label>
      </div>
      <p class="hint muted" data-payoff-hint></p>
      <label>Note<input name="note" value="<?= h($_POST['note'] ?? '') ?>" placeholder="check #, wire, etc."></label>
      <div><button class="btn">Save</button></div>
      <p class="muted small">Payments go to fees first, then accrued interest, then principal.<?= $sched ? ' Use Extra principal for money beyond the regular payments; otherwise it counts toward the next ones.' : ' Extra principal skips the interest.' ?> A payoff closes the loan.</p>
    </form>
    <?php endif; ?>

    <form method="get" class="card stack">
      <h3>Payoff quote</h3>
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <label>Payoff on<input type="date" name="asof" required value="<?= h($quoteDate ?: $today) ?>"></label>
      <div><button class="btn btn--ghost">Get quote</button></div>
      <?php if ($quote): ?>
        <dl class="quote">
          <dt>Principal</dt><dd><?= money($quote['principal']) ?></dd>
          <dt>Interest to <?= h(nice_date($quoteDate)) ?></dt><dd><?= money($quote['interest']) ?></dd>
          <?php if ($quote['fees']): ?><dt>Fees</dt><dd><?= money($quote['fees']) ?></dd><?php endif; ?>
          <?php foreach (LC_PAYOFF_FEES as $k => $label): if ($quote[$k]): ?><dt><?= h($label) ?></dt><dd><?= money($quote[$k]) ?></dd><?php endif; endforeach; ?>
          <dt><strong>Payoff</strong></dt><dd><strong><?= money($quote['payoff']) ?></strong></dd>
          <dt>Per day after that</dt><dd><?= money($quote['per_diem']) ?></dd>
        </dl>
        <?php if ($quoteDate < $asOf || ($closed && $quoteDate > $loan['closed_date'])): ?><p class="muted small">Based on entries up to that date.</p><?php endif; ?>
      <?php endif; ?>
    </form>
  </div>

  <?php if (!$closed && ($c['prepay'] || $c['exit'])): ?>
    <p class="muted small paynote">Payoff today includes <?= h(implode(' and ', array_filter([$c['prepay'] ? 'a ' . money($c['prepay']) . ' prepayment charge' : '', $c['exit'] ? 'a ' . money($c['exit']) . ' exit fee' : '']))) ?>. To waive any of it, record the payoff with a smaller amount.</p>
  <?php endif; ?>

  <?php if ($sched && ($sched['past'] || $sched['future'])): ?>
  <h2 class="h3">Payment schedule <a class="small" href="<?= h($self) ?>&amp;schedule=csv">Download</a></h2>
  <?php schedule_table($sched, ($ro || $closed) ? null : function ($p) use ($self) { ?>
    <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="late_charge"><input type="hidden" name="for_due" value="<?= h($p['date']) ?>">
      <button class="link addlate">Add <?= money($p['late_charge']) ?> late charge</button></form><?php
  }); endif; ?>

  <h2 class="h3">History</h2>
  <div class="tablewrap">
  <table class="ledger">
    <thead><tr><th>Date</th><th>Entry</th><th class="r">Amount</th><th class="r">Interest accrued</th><th class="r">To interest</th><th class="r">To principal</th><th class="r">Principal left</th><th class="r">Unpaid interest</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($c['rows'] as $r): ?>
      <tr>
        <td><?= h(nice_date($r['date'])) ?></td>
        <td><?= $r['type'] === 'start' ? 'Loan funded' : h(lc_entry_label($r['type'])) ?><?= ($r['note'] && $r['type'] !== 'start') ? '<br><small class="muted">' . h($r['note']) . '</small>' : '' ?><?= ($r['id'] && isset($helpers[$r['id']])) ? '<br><small class="muted">Added by ' . h($helpers[$r['id']]) . '</small>' : '' ?></td>
        <td class="r"><?= money($r['amount']) ?></td>
        <td class="r"><?= $r['interest'] ? money($r['interest']) : '' ?></td>
        <td class="r"><?= ($r['to_interest'] || $r['to_fees']) ? money($r['to_interest'] + $r['to_fees']) : '' ?></td>
        <td class="r"><?= $r['to_principal'] ? money($r['to_principal']) : '' ?></td>
        <td class="r"><?= money($r['principal']) ?></td>
        <td class="r"><?= money($r['unpaid']) ?></td>
        <td class="r"><?php if ($r['id'] && !$ro && !isset(LC_PAYOFF_FEES[$r['type']])): ?>
          <form method="post" action="<?= h($self) ?>" class="inline" data-confirm="Delete this entry?">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete_entry"><input type="hidden" name="entry_id" value="<?= (int)$r['id'] ?>">
            <button class="link danger" title="Delete entry">Delete</button>
          </form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($c['interest_since_last'] > 0): ?>
      <tr class="muted">
        <td><?= h(nice_date($asOf)) ?></td><td><em>Accrued to <?= $closed ? 'payoff' : 'today' ?></em></td><td></td>
        <td class="r"><?= money($c['interest_since_last']) ?></td><td></td><td></td>
        <td class="r"><?= money($c['principal']) ?></td><td class="r"><?= money($c['interest']) ?></td><td></td>
      </tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>

  <?php if (!$ro): ?>
  <div class="card share">
    <h3>Borrower view</h3>
    <?php if ($loan['share_token']): ?>
      <p class="muted small">Anyone with this private link can see this loan's balance, payoff and payment history (not your notes). They can't change anything.</p>
      <div class="sharerow">
        <input readonly value="<?= h(share_url($loan['share_token'])) ?>" data-copy>
        <button type="button" class="btn btn--sm" data-copy-btn>Copy link</button>
        <a class="btn btn--sm btn--ghost" href="<?= h(share_url($loan['share_token'])) ?>" target="_blank" rel="noopener">Open</a>
      </div>
      <p class="small">Or they can go to <strong>markbitton.com</strong>, click <em>Loan Center</em>, and enter access code <strong class="code"><?= h(lc_code_fmt($loan['share_code'])) ?></strong>.</p>
      <p class="small"><?php if ($accts = loan_borrower_accounts($id)): ?>Borrower account<?= count($accts) > 1 ? 's' : '' ?>: <?= implode(', ', array_map(function ($a) {
          return '<strong>' . h($a['email']) . '</strong> <span class="muted">(last sign-in ' . h(nice_date(substr((string)$a['last_login'], 0, 10))) . ')</span>'; }, $accts)) ?>.
        <?php else: ?><span class="muted">They can also create their own account from the invite and sign in. No one has yet.</span><?php endif; ?></p>
      <?= invite_form($self, $loan) ?>
      <div class="sharerow">
        <form method="post" action="<?= h($self) ?>" class="inline" data-confirm="Make a new link and code? The current ones will stop working. An account on the invited email address keeps access; accounts that used the old link or code lose it.">
          <?= csrf_field() ?><input type="hidden" name="action" value="share_on"><button class="link">Make a new link</button>
        </form>
        <form method="post" action="<?= h($self) ?>" class="inline" data-confirm="Turn off the borrower's access? The link and code stop working, and the loan disappears from their account.">
          <?= csrf_field() ?><input type="hidden" name="action" value="share_off"><button class="link danger">Turn off access</button>
        </form>
      </div>
    <?php else: ?>
      <p class="muted small">Give <?= h($loan['borrower']) ?> a private link to check their balance, payoff and payments any time. View only.</p>
      <?= invite_form($self, $loan) ?>
      <div class="small muted sharerow">Or <form method="post" action="<?= h($self) ?>" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="share_on"><button class="link">just create the link</button></form> and send it yourself.</div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($loan['notes']): ?><div class="card"><h3>Notes</h3><p><?= nl2br(h($loan['notes'])) ?></p></div><?php endif; ?>

  <?php if (!$ro): ?>
  <details class="card" id="edit" <?= $editForm ? 'open' : '' ?>>
    <summary><strong>Edit loan details</strong></summary>
    <form method="post" action="<?= h($self) ?>" class="stack">
      <?= csrf_field() ?><input type="hidden" name="action" value="edit">
      <?php loan_form_fields($editForm ?: $loan) ?>
      <div><button class="btn">Save changes</button></div>
    </form>
    <hr>
    <form method="post" action="<?= h($self) ?>" class="stack danger-zone">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete_loan">
      <label>To delete this loan and all its history, type DELETE<input name="confirm" autocomplete="off"></label>
      <div><button class="btn btn--danger">Delete loan</button></div>
    </form>
  </details>
  <?php endif; ?>
</main>
<?php page_foot();
