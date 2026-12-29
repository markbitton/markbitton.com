<?php
// Live preview for the loan form: works out the payment from what's typed so
// far. Saves nothing.
require __DIR__ . '/lib/bootstrap.php';
require_login();
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{}'; exit; }
csrf_check();
$_POST['borrower'] = post('borrower') ?: 'Preview';
if (!parse_money(post('principal')) || parse_rate(post('rate')) === null) { echo '{}'; exit; }
[$d, $errors] = loan_from_post();
if ($errors) { echo json_encode(['error' => $errors[0]]); exit; }
$plan = lc_plan($d, [], $d['start_date']);
$interest = array_sum(array_column($plan, 'to_interest'));
echo json_encode([
    'payments' => lc_payment_summary($d, $plan),
    'total' => $plan && $d['maturity_date'] ? 'Total interest ' . money($interest) . ' if every payment is on time. Last payment ' . nice_date(end($plan)['date']) . '.' : '',
    'points' => lc_points_summary($d),
]);
