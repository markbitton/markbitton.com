<?php
// Payment schedules: amortized and interest-only loans, balloons, points,
// late charges. Built on the interest math in interest.php (whole cents).

const LC_PAY_TYPES = [
    'none'  => 'No set payments (all due at maturity)',
    'io'    => 'Interest-only payments',
    'amort' => 'Amortized payments (principal + interest)',
];
// Payments per year, one-payment wording, and the note's wording.
const LC_FREQS = [
    'monthly'    => ['Monthly', 12, 'month'],
    'quarterly'  => ['Quarterly', 4, 'quarter'],
    'semiannual' => ['Twice a year', 2, 'six months'],
    'annual'     => ['Yearly', 1, 'year'],
    'biweekly'   => ['Every 2 weeks', 26, 'two weeks'],
    'weekly'     => ['Weekly', 52, 'week'],
];
const LC_POINTS_HOW = [
    'withheld' => 'Taken out of the loan proceeds',
    'closing'  => 'Paid separately at closing',
];
const LC_PREPAY_TYPES = [
    ''       => 'None',
    'pct'    => '% of principal',
    'step'   => 'Step-down % (drops 1 each year)',
    'months' => 'Months of interest',
    'min'    => 'Minimum interest (months)',
];
const LC_PAID_TOLERANCE = 100; // a payment within $1 of the amount due counts as paid

function lc_has_schedule($loan) { return in_array($loan['pay_type'] ?? 'none', ['io', 'amort'], true); }
function lc_freq($loan) { return LC_FREQS[$loan['pay_freq'] ?? ''] ?? LC_FREQS['monthly']; }

// Date of payment number $k (0 = the first one).
function lc_nth_due($loan, $k) {
    $ppy = lc_freq($loan)[1];
    $step = function ($from, $n) use ($ppy) {
        return $ppy > 12 ? lc_date($from)->modify('+' . ($n * ($ppy === 52 ? 7 : 14)) . ' days')->format('Y-m-d')
                         : lc_add_months($from, $n * intdiv(12, $ppy));
    };
    return !empty($loan['first_due']) ? $step($loan['first_due'], $k) : $step($loan['start_date'], $k + 1);
}
function lc_periods($loan, $months) { return (int)round($months * lc_freq($loan)[1] / 12); }

// Every due date, ending with the maturity date. Open-ended loans run to $horizon.
function lc_due_dates($loan, $horizon) {
    $mat = $loan['maturity_date'] ?: null;
    $out = [];
    for ($k = 0; $k < 3000; $k++) {
        $d = lc_nth_due($loan, $k);
        if ($mat ? $d >= $mat : $d > $horizon) break;
        $out[] = $d;
    }
    if ($mat) $out[] = $mat;
    return $out;
}

// True when the payments are meant to bring the balance to zero by maturity.
function lc_fully_amortizes($loan) {
    if (($loan['pay_type'] ?? '') !== 'amort' || !empty($loan['pay_cents'])) return false;
    if (empty($loan['amort_months'])) return true;
    return !$loan['maturity_date']
        || lc_add_months($loan['start_date'], (int)$loan['amort_months'] + (int)($loan['io_months'] ?? 0)) <= $loan['maturity_date'];
}

// The equal payment that brings $owed (balance plus interest on the first
// date) to exactly zero on the last date, using the loan's own day count.
function lc_level_payment($loan, $owed, $dates) {
    $grow = 1.0; $sum = 1.0;
    for ($i = count($dates) - 1; $i > 0; $i--) {
        $grow *= 1 + lc_interest_piece(1, 0, (float)$loan['rate'], lc_days($dates[$i - 1], $dates[$i], $loan['daycount']), $loan);
        $sum += $grow;
    }
    return (int)round($owed * $grow / $sum);
}

// The payments as agreed: every due date with its amount, assuming each is
// paid on time. Advances raise the balance and re-figure the equal payment;
// extra principal lowers the balance and leaves the payment the same.
function lc_plan($loan, $entries, $asOf) {
    if (!lc_has_schedule($loan)) return [];
    $horizon = lc_add_months(max($asOf, $loan['start_date']), 12);
    $dates = lc_due_dates($loan, $horizon);
    $amort = $loan['pay_type'] === 'amort';
    $ioCount = $amort ? lc_periods($loan, (int)($loan['io_months'] ?? 0)) : PHP_INT_MAX;
    $full = lc_fully_amortizes($loan);
    $mat = $loan['maturity_date'] ?: null;

    $events = [];
    foreach (lc_compute($loan, $entries, $asOf)['rows'] as $r) {
        if ($r['type'] === 'start') continue;
        $adv = $r['type'] === 'advance';
        $events[] = ['date' => $r['date'], 'advance' => $adv,
            'agreed' => $adv ? $r['amount'] : ($r['type'] === 'principal' ? -$r['to_principal'] : 0),
            'actual' => $adv ? $r['amount'] : -$r['to_principal']];
    }

    $B = (int)$loan['principal_cents']; $U = 0; $last = $loan['start_date'];
    $level = $amort && !empty($loan['pay_cents']) ? (int)$loan['pay_cents'] : null;
    $solve = $amort && $level === null;
    $rows = []; $ev = 0;
    foreach ($dates as $i => $d) {
        $io = $i < $ioCount;
        $int = 0.0; $t = $last;
        // The same period without any extra principal: what the equal payment is
        // figured on, so paying extra never lowers it.
        $B0 = $B; $int0 = 0.0;
        $piece = function ($b, $i, $to) use ($loan, &$t, &$U) { return lc_interest_piece($b, $U + $i, (float)$loan['rate'], lc_days($t, $to, $loan['daycount']), $loan); };
        for (; $ev < count($events) && $events[$ev]['date'] <= $d; $ev++) {
            $x = $events[$ev];
            if ($x['date'] > $t) {
                $int += $piece($B, $int, $x['date']); $int0 += $piece($B0, $int0, $x['date']);
                $t = $x['date'];
            }
            // While payments are interest-only, any principal paid lowers the next one.
            $B = max(0, $B + ($io ? $x['actual'] : $x['agreed']));
            if ($x['advance']) $B0 += $x['agreed'];
            if ($x['advance'] && $amort && empty($loan['pay_cents'])) $solve = true;
        }
        $int0 += $piece($B0, $int0, $d);
        $int = (int)round($int + $piece($B, $int, $d));
        $owed = $B + $U + $int;
        $final = $d === $mat;
        if (!$io && $solve) {
            if ($full) $left = array_slice($dates, $i);
            else {
                $left = [];
                for ($k = $i, $end = $ioCount + max(1, lc_periods($loan, (int)$loan['amort_months'])); $k < max($end, $i + 1); $k++) $left[] = lc_nth_due($loan, $k);
                $left[0] = $d;
            }
            $level = lc_level_payment($loan, $B0 + $U + $int0, $left);
            $solve = false;
        }
        $due = $final ? $owed : ($io ? $U + $int : min($level, $owed));
        $toI = min($due, $U + $int);
        $toP = $due - $toI;
        $U += $int - $toI; $B -= $toP;
        $last = $d;
        if ($due > 0) $rows[] = ['n' => count($rows) + 1, 'date' => $d, 'due' => $due, 'to_interest' => $toI, 'to_principal' => $toP,
            'balance' => $B + $U, 'io' => $io, 'level' => $level, 'final' => $final];
    }
    return $rows;
}

// A last payment much bigger than the regular one is a balloon.
function lc_balloon($loan, $rows) {
    $f = end($rows);
    if (!$f || !$f['final'] || ($f['level'] === null && $f['to_principal'] <= 0)) return 0;
    return ($loan['pay_type'] === 'io' || $f['io'] || $f['due'] > 1.25 * $f['level']) ? $f['due'] : 0;
}

// Late charge for one missed or late installment, in cents.
function lc_late_charge($loan, $due) {
    $v = (float)($loan['late_value'] ?? 0);
    if ($v <= 0) return 0;
    return ($loan['late_type'] ?? 'pct') === 'flat' ? (int)round($v * 100) : (int)round($due * $v / 100);
}

// Where the loan stands against its schedule on $asOf: each due date so far
// with what was paid toward it, then the payments still to come, worked out
// from the real balance. Payments cover the oldest unpaid installment first.
function lc_status($loan, $entries, $asOf) {
    if (!lc_has_schedule($loan)) return null;
    $entries = array_values(array_filter($entries, function ($e) use ($asOf) { return $e['entry_date'] <= $asOf; }));
    $c = lc_compute($loan, $entries, $asOf);
    $plan = lc_plan($loan, $entries, $asOf);
    $closed = ($loan['status'] ?? 'active') === 'paid_off';
    $grace = (int)($loan['late_days'] ?? 0);
    $charged = [];
    foreach ($entries as $e) if ($e['type'] === 'late' && !empty($e['for_due'])) $charged[$e['for_due']] = true;

    // Payments and due dates in one timeline (payments first on the same day).
    $line = [];
    foreach ($c['rows'] as $r) if (in_array($r['type'], ['payment', 'payoff', 'late'], true)) $line[] = [$r['date'], 0, $r];
    $past = [];
    foreach ($plan as $p) if ($p['date'] <= $asOf && !$p['final']) { $past[] = $p + ['paid' => 0, 'paid_on' => null]; $line[] = [$p['date'], 1, count($past) - 1]; }
    usort($line, function ($a, $b) { return [$a[0], $a[1]] <=> [$b[0], $b[1]]; });

    // Money that went to late charges still counts toward the installment it
    // came with, so one late charge can't make every later payment look short.
    $credit = 0; $lateOwed = 0; $latePool = 0; $lastPaid = null; $open = 0;
    foreach ($line as [$date, $kind, $x]) {
        if ($kind === 0) {
            if ($x['type'] === 'late') { $lateOwed += $x['amount']; continue; }
            $late = min($x['to_fees'], $lateOwed);
            $lateOwed -= $late; $latePool += $late;
            $credit += $x['amount'] - $x['to_fees'];
            $lastPaid = $date;
        }
        $billed = $kind === 1 ? $x + 1 : count(array_filter($past, function ($p) use ($date) { return $p['date'] <= $date; }));
        for (; $open < $billed; $open++) {
            $p = &$past[$open];
            $use = min($credit, $p['due'] - $p['paid']); $credit -= $use; $p['paid'] += $use;
            $use = min($latePool, $p['due'] - $p['paid']); $latePool -= $use; $p['paid'] += $use;
            $done = $p['due'] - $p['paid'] <= LC_PAID_TOLERANCE;
            if ($done) $p['paid_on'] = $lastPaid;
            unset($p);
            if (!$done) break;
        }
        // Interest-only: paying more already lowered the balance, so what's left
        // over doesn't also cover the payments after the next one.
        if ($kind === 1 && $past[$x]['io']) $credit = 0;
    }

    $behind = 0; $missed = 0; $next = null;
    foreach ($past as &$p) {
        $graceEnd = lc_date($p['date'])->modify("+$grace days")->format('Y-m-d');
        $p['short'] = $p['paid_on'] ? 0 : $p['due'] - $p['paid'];
        if ($p['paid_on']) $p['state'] = $p['paid_on'] > $graceEnd ? 'paid_late' : 'paid';
        elseif ($asOf > $graceEnd) $p['state'] = 'late';
        else $p['state'] = 'due';
        if (!$p['paid_on'] && $p['date'] < $asOf) $behind += $p['short'];
        if ($p['state'] === 'late') $missed++;
        if (!$p['paid_on'] && !$next && $p['date'] >= $asOf) $next = ['date' => $p['date'], 'amount' => $p['short'], 'final' => false];
        $p['late_charge'] = in_array($p['state'], ['late', 'paid_late'], true) && empty($charged[$p['date']]) ? lc_late_charge($loan, $p['due']) : 0;
        $p['late_charged'] = !empty($charged[$p['date']]);
        $p['charge_date'] = lc_date($graceEnd)->modify('+1 day')->format('Y-m-d');
    }
    unset($p);

    // What's still to come, starting from today's real balance and assuming
    // anything past due is brought current now.
    $future = [];
    $mat = $loan['maturity_date'] ?: null;
    if (!$closed && (!$mat || $asOf <= $mat) && $c['balance'] > 0) {
        $byDate = array_column($plan, null, 'date');
        $B = $c['principal']; $U = $c['interest']; $last = $asOf;
        $pay = array_sum(array_column($past, 'short'));
        $x = min($pay, $U); $U -= $x; $B = max(0, $B - ($pay - $x));
        $level = null; $first = true;
        $ioCount = $loan['pay_type'] === 'amort' ? lc_periods($loan, (int)($loan['io_months'] ?? 0)) : PHP_INT_MAX;
        foreach ($plan as $p) if ($p['level'] !== null) { $level = $p['level']; break; }
        foreach ($past as $p) if ($p['level'] !== null) $level = $p['level'];
        foreach (lc_due_dates($loan, lc_add_months($asOf, 12)) as $i => $d) {
            $p = $byDate[$d] ?? null;
            if ($p && $p['level'] !== null) $level = $p['level'];
            $final = $d === $mat;
            if ($d < $asOf || ($d === $asOf && !$final)) continue;
            $int = lc_accrue($loan, $B, $U, $last, $d);
            $U += $int; $last = $d;
            $io = $i < $ioCount;
            if ($final) $due = $B + $U;
            elseif ($io) $due = $first && $p ? min($B + $U, max(0, $p['due'] - $credit)) : $U;
            else { $due = min($level, $B + $U); $x = min($credit, $due); $credit -= $x; $due -= $x; }
            $first = false;
            $toI = min($due, $U); $U -= $toI; $B -= $due - $toI;
            $row = ['date' => $d, 'due' => $due, 'to_interest' => $toI, 'to_principal' => $due - $toI, 'balance' => $B + $U,
                'io' => $io, 'level' => $level, 'final' => $final];
            if ($final) $row['due'] += $c['fees'] + $c['exit'];
            $future[] = $row;
            if (!$next && $row['due'] > 0) $next = ['date' => $d, 'amount' => $row['due'], 'final' => $final];
            if ($B + $U <= 0 && !$final) break;
        }
    }
    return ['past' => $past, 'future' => $future, 'behind' => $behind, 'missed' => $missed, 'next' => $next,
        'balloon' => lc_balloon($loan, $future), 'plan' => $plan];
}

// Points and closing fees.
function lc_points_cents($loan) { return (int)round((int)$loan['principal_cents'] * (float)($loan['points'] ?? 0) / 100); }
function lc_closing_fees($loan) { return lc_points_cents($loan) + (int)($loan['orig_fee_cents'] ?? 0); }
function lc_num($n) { return rtrim(rtrim(number_format((float)$n, 3), '0'), '.'); }

// One-sentence summaries used on the loan page, borrower page and form preview.
function lc_payment_summary($loan, $plan) {
    if (!$plan) return '';
    $per = lc_freq($loan)[2];
    $reg = null; $n = 0; $ioN = 0;
    foreach ($plan as $p) {
        if ($p['io'] && !$p['final']) $ioN++;
        if (!$p['io'] && !$p['final']) $n++;
        if (!$p['io'] && $reg === null) $reg = $p['level'];
    }
    $s = [];
    $m = function ($c) { return '$' . number_format($c / 100, 2); };
    $pl = function ($n) { return $n . ' payment' . ($n === 1 ? '' : 's'); };
    if ($ioN && $loan['maturity_date']) $s[] = 'Interest only for ' . $pl($ioN) . ' (first one ' . $m($plan[0]['due']) . ')';
    elseif ($ioN) $s[] = 'Interest only every ' . $per . ' (first one ' . $m($plan[0]['due']) . ')';
    $balloon = lc_balloon($loan, $plan);
    if ($reg !== null) $s[] = $m($reg) . ' every ' . $per . ', ' . $pl($n + (end($plan)['final'] && !$balloon ? 1 : 0));
    $out = implode(', then ', $s);
    if ($balloon) $out .= ($out ? ', then ' : '') . 'a balloon of ' . $m($balloon) . ' on ' . lc_date(end($plan)['date'])->format('M j, Y');
    return $out . '.';
}
function lc_points_summary($loan) {
    $fees = lc_closing_fees($loan);
    if (!$fees) return '';
    $m = function ($c) { return '$' . number_format($c / 100, 2); };
    $parts = [];
    if ((float)$loan['points'] > 0) $parts[] = lc_num($loan['points']) . ' point' . ((float)$loan['points'] == 1 ? '' : 's') . ' (' . $m(lc_points_cents($loan)) . ')';
    if ((int)$loan['orig_fee_cents'] > 0) $parts[] = $m($loan['orig_fee_cents']) . ' in fees';
    return implode(' plus ', $parts) . ($loan['points_how'] === 'closing'
        ? ', paid separately at closing.'
        : ', taken out of the proceeds, so the borrower receives ' . $m($loan['principal_cents'] - $fees) . '.');
}
function lc_prepay_summary($loan) {
    $v = lc_num($loan['prepay_value'] ?? 0);
    $until = !empty($loan['prepay_months']) ? ' in the first ' . (int)$loan['prepay_months'] . ' months' : ' before maturity';
    switch ($loan['prepay_type'] ?? '') {
        case 'pct': return "$v% of principal if paid off$until";
        case 'months': return "$v months of interest if paid off$until";
        case 'min': return "at least $v months of interest if paid off before maturity";
        case 'step': return "$v% of principal if paid off in the first year, one point less each year after";
    }
    return '';
}
