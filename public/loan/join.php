<?php
// Create a borrower account or reset its password. Step 1 (?k= from a loan's
// link, or nothing) asks for an email; step 2 (?t=, from that email) sets the password.
define('LC_PUBLIC', true);
require __DIR__ . '/../admin/lib/bootstrap.php';
const A = '../admin/';
lc_session();
$err = '';

if (isset($_GET['t'])) {
    if ($wait = lc_throttle_check('throttle-borrower.json')) { http_response_code(429); lc_fail("Too many tries. Please wait $wait minutes."); }
    $tok = borrower_find_token($_GET['t']);
    if (!$tok) {
        lc_throttle_fail('throttle-borrower.json', 10, 100);
        http_response_code(404);
        lc_fail('This link has expired or was already used. Go to markbitton.com/loan to sign in or get a new one.');
    }
    $isNew = !borrower_by_email($tok['email']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check(false);
        $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (strlen($pw) < 10) $err = 'Use at least 10 characters.';
        elseif ($pw !== ($_POST['confirm'] ?? null)) $err = 'The two passwords do not match.';
        elseif (!($b = borrower_use_token($tok, $pw))) $err = 'This link was already used.';
        else {
            borrower_sign_in($b);
            flash($isNew ? 'Your account is ready. Next time, sign in at markbitton.com/loan.' : 'Password changed. You are signed in.');
            redirect('/loan/?home=1');
        }
    }
    page_head(($isNew ? 'Create your account' : 'New password') . ' · Loan Center', false, A);
    ?>
    <main class="wrap narrow">
      <form method="post" class="card stack">
        <h1><span class="brand__mark">MB</span> <?= $isNew ? 'Create your account' : 'Choose a new password' ?></h1>
        <p class="muted">You'll sign in with <strong><?= h($tok['email']) ?></strong>.</p>
        <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
        <?= csrf_field() ?>
        <input type="hidden" name="username" value="<?= h($tok['email']) ?>" autocomplete="username">
        <label>Password (10+ characters)<input type="password" name="password" required minlength="10" autocomplete="new-password" autofocus></label>
        <label>Repeat password<input type="password" name="confirm" required minlength="10" autocomplete="new-password"></label>
        <button class="btn"><?= $isNew ? 'Create my account' : 'Save password' ?></button>
        <?php if ($isNew): ?><p class="small muted">Your account is view only. Your lender can see your email and when you last signed in.</p><?php endif; ?>
      </form>
    </main>
    <?php
    page_foot(A);
    exit;
}

$loan = null;
if (isset($_GET['k'])) {
    if ($wait = lc_throttle_check('throttle-borrower.json')) { http_response_code(429); lc_fail("Too many tries. Please wait $wait minutes."); }
    $loan = loan_by_share($_GET['k']);
    if (!$loan) {
        lc_throttle_fail('throttle-borrower.json', 10, 100);
        http_response_code(404);
        lc_fail('This link is not valid or has been turned off. Please ask your lender for a new one.');
    }
}
$reset = isset($_GET['reset']);
$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(false);
    if ($wait = lc_throttle_check('throttle-borrower-mail.json')) $err = "Too many requests. Please wait $wait minutes.";
    elseif (!lc_valid_email(post('email'))) $err = 'Enter a valid email address.';
    else {
        lc_throttle_fail('throttle-borrower-mail.json', 6, 60); // every request counts, found or not
        borrower_send_link(post('email'), $loan);
        $sent = true;
    }
}
page_head(($reset ? 'Reset password' : 'Create an account') . ' · Loan Center', false, A);
?>
<main class="wrap narrow">
  <form method="post" class="card stack">
    <h1><span class="brand__mark">MB</span> <?= $sent ? 'Check your email' : ($reset ? 'Reset password' : 'Create an account') ?></h1>
    <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
    <?php if ($sent): ?>
      <?php if ($loan): ?>
        <p>We sent a link to <strong><?= h(post('email')) ?></strong>. Open it to choose your password.</p>
        <p class="muted small">Check spam if it doesn't arrive in a few minutes.</p>
      <?php else: ?>
        <p>If <strong><?= h(post('email')) ?></strong> is on a loan here, a link to choose your password is on its way.</p>
        <p class="muted small">Nothing after a few minutes? Check spam, or make sure it's the address your lender sent the invite to. You can also open your loan with your link or access code and create the account from there.</p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted"><?= $reset ? 'Enter your email and we\'ll send you a link to choose a new password.'
        : ($loan ? 'Sign in any time to see your loan with ' . h(loan_lender($loan)['name']) . ', without looking for the link.' : 'Use the email address your lender sent your loan invite to.') ?></p>
      <?= csrf_field() ?>
      <label>Your email<input type="email" name="email" required autocomplete="email" value="<?= h(post('email')) ?>" autofocus></label>
      <button class="btn"><?= $reset ? 'Send reset link' : 'Continue' ?></button>
      <?php if (!$reset): ?><p class="small muted">We'll email you a link to confirm it's you and choose a password.</p><?php endif; ?>
    <?php endif; ?>
    <p class="small muted"><?= $reset || $sent ? '' : 'Already have an account? ' ?><a href="./<?= $loan ? '?add=' . h($loan['share_token']) : '' ?>"><?= $reset || $sent ? 'Back to sign in' : 'Sign in' ?></a></p>
  </form>
</main>
<?php page_foot(A);
