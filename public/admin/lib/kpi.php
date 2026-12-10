<?php
// ===== KPI Center data =====
// The page reads one snapshot: kpi/snapshot.json in the private data folder.
// A refresh job (phase 2) will pull each business's sources several times a
// day and write that file. Until it exists, the page shows SAMPLE data made
// up here, so the repo (which is public) never holds a real number.

const KPI_STALE_HOURS = 8; // warn when the live snapshot is older than this

function kpi_snapshot() {
    $f = lc_dir() . '/kpi/snapshot.json';
    if (is_file($f)) {
        $d = json_decode((string)file_get_contents($f), true);
        if (is_array($d) && !empty($d['businesses'])) { $d['sample'] = false; return $d; }
    }
    return kpi_sample();
}

// ---------- Sample data ----------
// Same numbers all day (seeded by date) so the page doesn't jump on reload.

function kpi_series($n, $start, $end, $noise, $weekly = 0.0) {
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $t = $n > 1 ? $i / ($n - 1) : 1;
        $base = $start + ($end - $start) * $t;
        $wk = $weekly ? 1 + $weekly * sin(($i % 7) / 7 * 2 * M_PI) : 1;
        $r = (mt_rand() / mt_getrandmax() - .5) * 2 * $noise;
        $out[] = max(0, $base * $wk * (1 + $r));
    }
    return $out;
}

// agg: sum = total over the period, avg = average, last = latest value.
function kpi_metric($label, $unit, $agg, $start, $end, $o = []) {
    $s = kpi_series(60, $start, $end, $o['noise'] ?? .08, $o['weekly'] ?? 0);
    $cur = array_slice($s, 30); $prev = array_slice($s, 0, 30);
    $f = function ($a) use ($agg) {
        if ($agg === 'sum') return array_sum($a);
        if ($agg === 'avg') return array_sum($a) / count($a);
        return end($a);
    };
    $round = in_array($unit, ['pct', 'x', 'min'], true) ? 2 : ($unit === 'usd' ? 0 : 0);
    $m = [
        'label' => $label, 'unit' => $unit, 'agg' => $agg,
        'value' => round($f($cur), $round), 'prev' => round($f($prev), $round),
        'better' => $o['better'] ?? 'up',
        'series' => array_map(function ($v) use ($round) { return round($v, $round); }, $cur),
    ];
    if (isset($o['target'])) $m['target'] = $o['target'];
    if (!empty($o['key'])) $m['key'] = true;
    return $m;
}

function kpi_sample() {
    mt_srand(crc32('kpi-sample-' . date('Y-m-d')));
    $now = time();
    $src = function ($name, $mins) use ($now) { return ['name' => $name, 'status' => 'sample', 'at' => date('c', $now - $mins * 60)]; };

    $businesses = [
        [
            'id' => 'rentduck', 'name' => 'Rent Duck', 'url' => 'https://rentduck.com', 'kind' => 'web',
            'blurb' => 'Rental marketplace: paid listings and ad revenue',
            'sources' => [$src('Stripe', 22), $src('Google Analytics 4', 22), $src('Google AdSense', 22), $src('Mailchimp', 95)],
            'sections' => [
                'financial' => [
                    kpi_metric('Revenue (30 days)', 'usd', 'sum', 540, 690, ['key' => true, 'target' => 19000, 'weekly' => .1]),
                    kpi_metric('Paid listings live', 'int', 'last', 412, 468, ['noise' => .02]),
                    kpi_metric('Gold / Black Card upgrades', 'int', 'sum', 2.2, 3.1, ['noise' => .5]),
                    kpi_metric('AdSense earnings', 'usd', 'sum', 66, 52, ['noise' => .2]),
                ],
                'marketing' => [
                    kpi_metric('Landlord sign-ups', 'int', 'sum', 9, 12, ['key' => true, 'noise' => .35]),
                    kpi_metric('Renter inquiries sent', 'int', 'sum', 310, 365, ['weekly' => .15]),
                    kpi_metric('Ad spend', 'usd', 'sum', 75, 82, ['better' => 'down', 'noise' => .1]),
                    kpi_metric('Cost per landlord', 'usd', 'avg', 8.6, 7.1, ['better' => 'down', 'noise' => .25]),
                ],
                'traffic' => [
                    kpi_metric('Sessions', 'int', 'sum', 4100, 4650, ['key' => true, 'weekly' => .18]),
                    kpi_metric('Users', 'int', 'sum', 2900, 3300, ['weekly' => .18]),
                    kpi_metric('Bounce rate', 'pct', 'avg', 48, 45, ['better' => 'down', 'noise' => .05]),
                    kpi_metric('Organic search share', 'pct', 'avg', 62, 58, ['noise' => .03]),
                ],
            ],
            'channels' => ['Organic search' => 61, 'Direct' => 18, 'Paid' => 11, 'Referral' => 6, 'Social' => 4],
        ],
        [
            'id' => 'atlas', 'name' => 'Atlas Adventurer', 'url' => 'https://atlasadventurer.com', 'kind' => 'web',
            'blurb' => 'Adventure travel club: booking commissions and outfitter leads',
            'sources' => [$src('Partner bookings', 40), $src('Google Analytics 4', 22), $src('Mailchimp', 95), $src('Meta Ads', 40)],
            'sections' => [
                'financial' => [
                    kpi_metric('Commission revenue (30 days)', 'usd', 'sum', 290, 410, ['key' => true, 'target' => 11000, 'noise' => .3]),
                    kpi_metric('Trips booked', 'int', 'sum', 3.1, 4.2, ['noise' => .45]),
                    kpi_metric('Outfitter lead fees', 'usd', 'sum', 55, 70, ['noise' => .4]),
                    kpi_metric('Avg booking value', 'usd', 'avg', 3750, 3250, ['noise' => .15]),
                ],
                'marketing' => [
                    kpi_metric('New members', 'int', 'sum', 38, 46, ['key' => true, 'noise' => .25]),
                    kpi_metric('Email list', 'int', 'last', 18400, 19650, ['noise' => .003]),
                    kpi_metric('Ad spend', 'usd', 'sum', 120, 135, ['better' => 'down', 'noise' => .1]),
                    kpi_metric('Return on ad spend', 'x', 'avg', 2.4, 3.0, ['noise' => .2]),
                ],
                'traffic' => [
                    kpi_metric('Sessions', 'int', 'sum', 6800, 7900, ['key' => true, 'weekly' => .22]),
                    kpi_metric('Users', 'int', 'sum', 5100, 5900, ['weekly' => .22]),
                    kpi_metric('Avg time on site', 'min', 'avg', 3.4, 3.1, ['noise' => .1]),
                    kpi_metric('Trip planner starts', 'int', 'sum', 140, 175, ['noise' => .2]),
                ],
            ],
            'channels' => ['Organic search' => 44, 'Social' => 24, 'Email' => 14, 'Direct' => 12, 'Paid' => 6],
        ],
        [
            'id' => 'axiom', 'name' => 'Axiom Properties', 'url' => '', 'kind' => 'property',
            'blurb' => 'Rental portfolio, totals across all sites',
            'sources' => [$src('Property management system', 55), $src('Rent Duck listings', 22), $src('Maintenance tracker', 55)],
            'sections' => [
                'financial' => [
                    kpi_metric('Rent collected (30 days)', 'usd', 'sum', 7600, 6700, ['key' => true, 'target' => 225000, 'noise' => .2]),
                    kpi_metric('Net operating income', 'usd', 'sum', 3900, 4300, ['noise' => .25]),
                    kpi_metric('Occupancy', 'pct', 'last', 93.1, 95.4, ['key' => true, 'noise' => .004, 'target' => 95]),
                    kpi_metric('Delinquent rent', 'usd', 'last', 9800, 7400, ['better' => 'down', 'noise' => .05]),
                ],
                'marketing' => [
                    kpi_metric('Vacant units', 'int', 'last', 11, 8, ['better' => 'down', 'noise' => .05]),
                    kpi_metric('Leads and inquiries', 'int', 'sum', 8, 5.5, ['noise' => .35]),
                    kpi_metric('Showings', 'int', 'sum', 2.4, 3.2, ['noise' => .45]),
                    kpi_metric('Avg days on market', 'days', 'avg', 26, 21, ['better' => 'down', 'noise' => .08]),
                ],
            ],
            'sites' => [
                ['name' => 'Sample Site A', 'units' => 48, 'occ' => 97.9, 'rent' => 61200, 'late' => 1250, 'open_wo' => 3],
                ['name' => 'Sample Site B', 'units' => 36, 'occ' => 94.4, 'rent' => 43900, 'late' => 2800, 'open_wo' => 5],
                ['name' => 'Sample Site C', 'units' => 24, 'occ' => 91.7, 'rent' => 27800, 'late' => 1900, 'open_wo' => 2],
                ['name' => 'Sample Site D', 'units' => 60, 'occ' => 96.7, 'rent' => 71400, 'late' => 1450, 'open_wo' => 7],
                ['name' => 'Sample Site E', 'units' => 12, 'occ' => 91.7, 'rent' => 13100, 'late' => 0, 'open_wo' => 1],
            ],
        ],
        [
            'id' => 'hbc', 'name' => 'HBC Investor', 'url' => 'https://hbcinvestor.com', 'kind' => 'web',
            'blurb' => 'Investor portal: capital, distributions and investor activity',
            'sources' => [$src('HBC investor portal', 30), $src('Google Analytics 4', 22)],
            'sections' => [
                'financial' => [
                    kpi_metric('Capital under management', 'usd', 'last', 41200000, 43800000, ['key' => true, 'noise' => .002]),
                    kpi_metric('Capital raised (30 days)', 'usd', 'sum', 38000, 52000, ['noise' => .9]),
                    kpi_metric('Distributions paid (30 days)', 'usd', 'sum', 9800, 10400, ['noise' => 1.2]),
                    kpi_metric('Mark Bitton / MBREC position', 'usd', 'last', 1840000, 1905000, ['key' => true, 'noise' => .002]),
                ],
                'marketing' => [
                    kpi_metric('New investor accounts', 'int', 'sum', .6, .9, ['key' => true, 'noise' => .8]),
                    kpi_metric('Investor inquiries', 'int', 'sum', 1.6, 2.1, ['noise' => .6]),
                    kpi_metric('Report email open rate', 'pct', 'avg', 64, 57, ['noise' => .06]),
                    kpi_metric('Active investors', 'int', 'last', 212, 219, ['noise' => .003]),
                ],
                'traffic' => [
                    kpi_metric('Portal sign-ins', 'int', 'sum', 30, 37, ['key' => true, 'weekly' => .25, 'noise' => .2]),
                    kpi_metric('Documents viewed', 'int', 'sum', 54, 43, ['noise' => .3]),
                    kpi_metric('Site sessions', 'int', 'sum', 160, 185, ['weekly' => .2]),
                    kpi_metric('Mobile share', 'pct', 'avg', 38, 41, ['noise' => .05]),
                ],
            ],
            'channels' => ['Direct' => 58, 'Email' => 27, 'Organic search' => 10, 'Referral' => 5],
        ],
    ];

    $d = function ($days, $h = 9) use ($now) { return date('c', strtotime(date('Y-m-d', $now - $days * 86400)) + $h * 3600); };
    $feed = [
        ['at' => $d(0, 7), 'type' => 'distribution', 'who' => 'MBREC', 'title' => 'Quarterly distribution posted', 'detail' => 'Sample Fund II · Q4', 'amount' => 18450],
        ['at' => $d(1, 14), 'type' => 'document', 'who' => 'Mark Bitton', 'title' => 'Capital account statement available', 'detail' => 'Sample Fund I · November', 'amount' => null],
        ['at' => $d(2, 10), 'type' => 'capital_call', 'who' => 'MBREC', 'title' => 'Capital call notice', 'detail' => 'Sample Development LP · due in 14 days', 'amount' => 25000],
        ['at' => $d(4, 16), 'type' => 'report', 'who' => 'MBREC', 'title' => 'Q3 investor report published', 'detail' => 'Sample Fund II', 'amount' => null],
        ['at' => $d(6, 11), 'type' => 'message', 'who' => 'Mark Bitton', 'title' => 'Message from investor relations', 'detail' => 'Year-end tax document timeline', 'amount' => null],
        ['at' => $d(9, 9), 'type' => 'valuation', 'who' => 'MBREC', 'title' => 'Position revalued', 'detail' => 'Sample Fund I · +2.1%', 'amount' => 38200],
        ['at' => $d(13, 15), 'type' => 'document', 'who' => 'Mark Bitton', 'title' => 'Subscription agreement countersigned', 'detail' => 'Sample Development LP', 'amount' => null],
    ];

    $alerts = [
        ['level' => 'warn', 'biz' => 'axiom', 'text' => 'Sample Site C occupancy is below the 95% target (91.7%).'],
        ['level' => 'info', 'biz' => 'hbc', 'text' => 'MBREC capital call of $25,000 is due in 12 days.'],
        ['level' => 'good', 'biz' => 'atlas', 'text' => 'Atlas Adventurer return on ad spend is the best in 60 days.'],
    ];

    return [
        'sample' => true,
        'generated_at' => date('c', $now - 22 * 60),
        'next_refresh' => date('c', $now + 98 * 60),
        'refresh_hours' => [6, 10, 14, 18, 22],
        'businesses' => $businesses,
        'feed' => $feed,
        'alerts' => $alerts,
    ];
}
