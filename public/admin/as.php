<?php
// Lets an admin work inside a lender's account to fix their entries, then go
// back. The admin's own sign-in stays underneath; only the account shown changes.
require __DIR__ . '/lib/bootstrap.php';
require_login();
if (is_lender(real_user())) { http_response_code(403); lc_fail('This page is only for the site\'s admins.'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
csrf_check(false);
if (post('action') === 'start') {
    $l = active_lender((int)post('user_id'));
    if (!$l) { http_response_code(404); lc_fail('Lender not found.'); }
    $_SESSION['as'] = (int)$l['id'];
    $loan = (int)post('loan');
    redirect($loan ? 'loan.php?id=' . $loan : 'index.php');
}
unset($_SESSION['as']);
redirect('lenders.php');
