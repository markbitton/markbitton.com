<?php
require __DIR__ . '/lib/bootstrap.php';
require_login();
$viewed = viewed_lender();
$loans = db()->query('SELECT * FROM loans WHERE ' . view_where($viewed) . ' ORDER BY start_date, id')->fetchAll();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="loans-' . today() . '.csv"');
$out = fopen('php://output', 'w');
$cell = function ($v) { // keep spreadsheets from treating text as formulas
    $v = (string)$v;
    return ($v !== '' && strpos('=+-@', $v[0]) !== false && !is_numeric($v)) ? "'" . $v : $v;
};
fputcsv($out, ['Loan #', 'Borrower', 'Status', 'Funded', 'Maturity', 'Amount loaned', 'Rate %', 'Default rate %', 'Method', 'Day count',
               'As of', 'Principal owed', 'Accrued interest', 'Fees owed', 'Payoff', 'Total paid', 'Total interest earned', 'Collateral', 'Notes',
               'Payments', 'How often', 'Next payment due', 'Next payment', 'Past due', 'Late payments', 'Points %', 'Points and closing fees', 'Exit fee %', 'Prepayment charge']);
foreach ($loans as $l) {
    $en = load_entries($l['id']);
    $c = lc_compute($l, $en, loan_as_of($l));
    $s = $l['status'] === 'active' ? lc_status($l, $en, loan_as_of($l)) : null;
    fputcsv($out, array_map($cell, [$l['id'], $l['borrower'], $l['status'] === 'paid_off' ? 'Paid off' : 'Active', $l['start_date'], $l['maturity_date'],
        $l['principal_cents'] / 100, $l['rate'], $l['default_rate'], LC_METHODS[$l['method']] ?? $l['method'], LC_DAYCOUNTS[$l['daycount']] ?? $l['daycount'],
        $c['as_of'], $c['principal'] / 100, $c['interest'] / 100, $c['fees'] / 100, $c['payoff'] / 100, $c['total_paid'] / 100, $c['total_interest'] / 100,
        $l['collateral'], $l['notes'],
        lc_has_schedule($l) ? LC_PAY_TYPES[$l['pay_type']] : '', lc_has_schedule($l) ? lc_freq($l)[0] : '', $s['next']['date'] ?? '', isset($s['next']) ? $s['next']['amount'] / 100 : '',
        $s ? $s['behind'] / 100 : '', $s ? $s['missed'] : '', $l['points'], lc_closing_fees($l) / 100, $l['exit_points'], lc_prepay_summary($l)]));
}
fputcsv($out, []);
fputcsv($out, ['Loan #', 'Borrower', 'Date', 'Type', 'Amount', 'Note']);
foreach (db()->query('SELECT e.*, l.borrower FROM entries e JOIN loans l ON l.id = e.loan_id WHERE ' . view_where($viewed, 'l.lender_id') . ' ORDER BY e.loan_id, e.entry_date, e.id') as $e) {
    fputcsv($out, array_map($cell, [$e['loan_id'], $e['borrower'], $e['entry_date'], lc_entry_label($e['type']), $e['amount_cents'] / 100, $e['note']]));
}
