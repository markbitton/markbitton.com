<?php
// Invite other lenders. Each one tracks their own loans and borrowers; nobody
// else's loans are visible to them. Admins can view their loans, and open
// their account (as.php) to fix something for them.
require __DIR__ . '/lib/bootstrap.php';
require_admin();
$me = current_user();
$err = '';
$newLink = null;

function send_lender_link($u, $me) {
    $invite = !$u['hash'];
    $link = site_url('/admin/invite.php?t=' . lc_make_token($u['id'], $invite ? 'invite' : 'reset', $invite ? 24 * 7 : 24));
    $from = $me['name'] ?: 'Mark';
    $ok = $invite
        ? lc_mail($u['email'], "$from invited you to track your loans on markbitton.com",
            "Hi {$u['name']},\n\n$from invited you to use the markbitton.com Loan Center to track your own loans and borrowers: balances, accrued interest, payments, payoff quotes and promissory notes. "
            . "Other lenders and their borrowers can't see your loans. The site's admins can view them and help fix them.\n\nOpen this link within 7 days to choose your password:\n\n$link\n\nAfter that, sign in any time at " . site_url('/admin/') . " with this email address.\n", $me['email'] ?? '')
        : lc_mail($u['email'], 'Reset your Loan Center password',
            "Hi {$u['name']},\n\nUse this link within 24 hours to choose a new password for the markbitton.com Loan Center:\n\n$link\n");
    $_SESSION['lender_link'] = [$u['email'], $link];
    flash($ok ? "Emailed to {$u['email']}. You can also copy the link below and send it yourself." : "Couldn't send the email. Copy the link below and send it to {$u['email']} yourself.", $ok ? 'ok' : 'warn');
    redirect('lenders.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = post('action');
    if ($a === 'invite') {
        $email = post('email'); $name = post('name');
        $st = db()->prepare('SELECT * FROM users WHERE lower(email) = lower(?)'); $st->execute([$email]);
        $ex = $st->fetch();
        if ($name === '') $err = 'Enter their name.';
        elseif (!lc_valid_email($email)) $err = 'Enter a valid email address.';
        elseif ($ex && $ex['active']) $err = $email . (is_lender($ex) ? ' is already a lender.' : ' is already an admin. Use a different email for their lender account.');
        elseif ($ex && $ex['is_owner']) $err = 'That email can\'t be used.';
        else {
            if ($ex) {
                db()->prepare("UPDATE users SET active = 1, role = 'lender', name = ?, hash = NULL, pw_ver = pw_ver + 1 WHERE id = ?")->execute([$name, $ex['id']]);
                $id = $ex['id'];
            } else {
                db()->prepare("INSERT INTO users (email, name, hash, is_owner, role, created_at) VALUES (?, ?, NULL, 0, 'lender', ?)")->execute([$email, $name, now_stamp()]);
                $id = db()->lastInsertId();
            }
            send_lender_link(['id' => $id, 'email' => $email, 'name' => $name, 'hash' => null], $me);
        }
    } else {
        $st = db()->prepare("SELECT * FROM users WHERE id = ? AND role = 'lender' AND active = 1"); $st->execute([(int)post('user_id')]);
        if ($t = $st->fetch()) {
            if ($a === 'resend') send_lender_link($t, $me);
            if ($a === 'remove') {
                db()->prepare('UPDATE users SET active = 0, pw_ver = pw_ver + 1 WHERE id = ?')->execute([$t['id']]);
                db()->prepare('DELETE FROM tokens WHERE user_id = ?')->execute([$t['id']]);
                flash($t['name'] . ' can no longer sign in. Their loans are kept, and come back if you invite the same email again.');
                redirect('lenders.php');
            }
        }
    }
}
if (!empty($_SESSION['lender_link'])) { $newLink = $_SESSION['lender_link']; unset($_SESSION['lender_link']); }
$lenders = db()->query("SELECT u.*, (SELECT COUNT(*) FROM loans WHERE lender_id = u.id) AS loans FROM users u WHERE role = 'lender' AND (active = 1 OR EXISTS (SELECT 1 FROM loans WHERE lender_id = u.id)) ORDER BY active DESC, name")->fetchAll();

page_head('Lenders · Admin', true);
?>
<main class="wrap narrow narrow--top">
  <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
  <?php if ($newLink): ?>
    <div class="card share">
      <p class="small muted">Link for <?= h($newLink[0]) ?>:</p>
      <div class="sharerow"><input readonly value="<?= h($newLink[1]) ?>" data-copy><button type="button" class="btn btn--sm" data-copy-btn>Copy link</button></div>
    </div>
  <?php endif; ?>
  <div class="card">
    <h2>Lenders</h2>
    <p class="muted small">Each lender signs in to their own Loan Center with only their own loans and borrowers. They can't see your loans, other lenders' loans, the KPI Center or these settings. You can view everything on their loans. To fix something for them, click <strong>Open as them</strong>: you'll see what they see and can change it. Lenders are told this in their invite and on their loans page.</p>
    <?php if (!$lenders): ?><p class="muted">No lenders yet. Invite one below.</p><?php else: ?>
    <table class="admins">
      <?php foreach ($lenders as $u): ?>
      <tr>
        <td><strong><?= h($u['name']) ?></strong><?= $u['active'] ? '' : ' <span class="tag tag--late">Removed</span>' ?><br>
          <a href="index.php?lender=<?= (int)$u['id'] ?>">View <?= (int)$u['loans'] ?> loan<?= (int)$u['loans'] === 1 ? '' : 's' ?></a><br>
          <small class="muted"><?= h($u['email']) ?><?= !$u['active'] ? '' : (!$u['hash'] ? ' · invite not accepted yet' : ($u['last_login'] ? ' · last sign-in ' . h(nice_date(substr($u['last_login'], 0, 10))) : '')) ?></small></td>
        <td class="r"><?php if ($u['active']): ?>
          <?= act_as_button($u['id'], 'Open as them') ?><br>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="resend">
            <button class="link"><?= $u['hash'] ? 'Send reset link' : 'Resend invite' ?></button></form>
          &nbsp;
          <form method="post" class="inline" data-confirm="Remove <?= h($u['name']) ?>? They'll be signed out right away. Their loans are kept, and their borrowers' links keep working."><?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="remove">
            <button class="link danger">Remove</button></form><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
  <form method="post" class="card stack">
    <h3>Invite a lender</h3>
    <?= csrf_field() ?><input type="hidden" name="action" value="invite">
    <div class="grid g2">
      <label>Name or company<input name="name" required value="<?= h(post('name')) ?>"></label>
      <label>Email<input type="email" name="email" required value="<?= h(post('email')) ?>"></label>
    </div>
    <div><button class="btn">Send invite</button></div>
    <p class="muted small">They get an email with a link to set their password. The link works once and expires in 7 days. Their borrowers see this name on their loan pages and emails; the lender can change it.</p>
  </form>
</main>
<?php page_foot();
