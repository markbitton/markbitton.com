<?php
// ===== KPI Center data =====
// The page reads one snapshot: kpi/snapshot.json in the private data folder.
// A refresh job (phase 2) will pull each business's sources several times a
// day and write that file. Until it exists, the page shows SAMPLE data made
// up here, so the repo (which is public) never holds a real number.

const KPI_STALE_HOURS = 8; // a business that hasn't synced in this long is flagged

// The businesses the KPI Center knows. A sync can only update one of these.
const KPI_BUSINESSES = [
    'rentduck' => ['name' => 'Rent Duck', 'url' => 'https://rentduck.com', 'kind' => 'web'],
    'atlas'    => ['name' => 'Atlas Adventurer', 'url' => 'https://atlasadventurer.com', 'kind' => 'web'],
    'axiom'    => ['name' => 'Axiom Properties', 'url' => '', 'kind' => 'property'],
    'hbc'      => ['name' => 'HBC Investor', 'url' => 'https://hbcinvestor.com', 'kind' => 'web'],
];
const KPI_UNITS = ['usd', 'int', 'pct', 'x', 'min', 'days'];
const KPI_SECTIONS = ['financial', 'marketing', 'traffic'];
const KPI_FEED_TYPES = ['distribution', 'document', 'capital_call', 'report', 'message', 'valuation', 'other'];

function kpi_dir() {
    $d = lc_dir() . '/kpi';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function kpi_read($name) {
    $f = kpi_dir() . '/' . $name;
    if (!is_file($f)) return null;
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : null;
}
function kpi_write($name, $data) {
    $f = kpi_dir() . '/' . $name;
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data), LOCK_EX) === false) return false;
    @chmod($tmp, 0600);
    return rename($tmp, $f);
}

// What the page shows: each business's latest sync, or sample numbers for a
// business that hasn't synced yet.
function kpi_snapshot() {
    $sample = kpi_sample();
    $out = ['businesses' => [], 'feed' => [], 'alerts' => [], 'sample' => true, 'sample_ids' => []];
    $latest = 0; $live = 0;
    foreach ($sample['businesses'] as $sb) {
        $b = kpi_read('biz-' . $sb['id'] . '.json');
        if (!$b) { $sb['sample'] = true; $out['businesses'][] = $sb; $out['sample_ids'][] = $sb['id']; continue; }
        $live++;
        $at = strtotime($b['received_at']);
        $latest = max($latest, $at);
        $stale = time() - $at > KPI_STALE_HOURS * 3600;
        $b['sources'] = array_map(function ($n) use ($b, $stale) {
            return ['name' => $n, 'status' => $stale ? 'error' : 'ok', 'at' => $b['received_at']];
        }, $b['sources'] ?: ['Sync']);
        if ($stale) $out['alerts'][] = ['level' => 'warn', 'biz' => $b['id'], 'text' => $b['name'] . ' hasn\'t synced since ' . date('M j, g:i A', $at) . '.'];
        foreach ($b['sections'] as $ms) foreach ($ms as $m) {
            if (isset($m['target']) && $m['target'] > 0 && $m['agg'] !== 'sum' && ($m['better'] === 'up' ? $m['value'] < $m['target'] : $m['value'] > $m['target'])) {
                $out['alerts'][] = ['level' => 'warn', 'biz' => $b['id'], 'text' => $b['name'] . ': ' . $m['label'] . ' is off its target.'];
            }
        }
        foreach ($b['alerts'] ?? [] as $a) $out['alerts'][] = $a + ['biz' => $b['id']];
        if ($b['id'] === 'hbc') $out['feed'] = $b['feed'] ?? [];
        unset($b['feed'], $b['alerts']);
        $out['businesses'][] = $b;
    }
    if (!$live) return $sample;
    if (!kpi_read('biz-hbc.json')) $out['feed'] = $sample['feed'];
    $out['sample'] = count($out['sample_ids']) > 0;
    $out['generated_at'] = date('c', $latest);
    $out['refresh_hours'] = $sample['refresh_hours'];
    return $out;
}

// ---------- Sync (businesses push their numbers here) ----------

function kpi_num($v) { return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)); }
function kpi_str($v, $max = 120) { return is_string($v) ? mb_substr(trim(preg_replace('/\s+/', ' ', $v)), 0, $max) : ''; }

// Checks a sync payload and turns it into what the page reads.
// Returns [business, errors].
function kpi_normalize($id, $p) {
    $e = [];
    $info = KPI_BUSINESSES[$id];
    $b = ['id' => $id, 'name' => $info['name'], 'url' => $info['url'], 'kind' => $info['kind'],
          'blurb' => kpi_str($p['blurb'] ?? '', 100), 'sections' => [], 'sources' => []];
    foreach (array_slice((array)($p['sources'] ?? []), 0, 10) as $s) if (kpi_str($s)) $b['sources'][] = kpi_str($s, 40);
    $metrics = $p['metrics'] ?? null;
    if (!is_array($metrics) || !$metrics) $e[] = 'metrics: send at least one metric.';
    foreach ((array)$metrics as $i => $m) {
        $w = "metrics[$i]";
        if (!is_array($m)) { $e[] = "$w: must be an object."; continue; }
        $sec = $m['section'] ?? '';
        if (!in_array($sec, KPI_SECTIONS, true)) { $e[] = "$w.section: use financial, marketing or traffic."; continue; }
        if ($sec === 'traffic' && $info['kind'] !== 'web') { $e[] = "$w: $info[name] has no site traffic section."; continue; }
        $label = kpi_str($m['label'] ?? '', 60);
        if ($label === '') { $e[] = "$w.label: required."; continue; }
        $unit = $m['unit'] ?? 'int';
        if (!in_array($unit, KPI_UNITS, true)) { $e[] = "$w.unit: use one of " . implode(', ', KPI_UNITS) . '.'; continue; }
        $agg = $m['agg'] ?? 'sum';
        if (!in_array($agg, ['sum', 'avg', 'last'], true)) { $e[] = "$w.agg: use sum, avg or last."; continue; }
        $out = ['label' => $label, 'unit' => $unit, 'agg' => $agg, 'better' => ($m['better'] ?? 'up') === 'down' ? 'down' : 'up'];
        if (!empty($m['key'])) $out['key'] = true;
        if (isset($m['target']) && kpi_num($m['target'])) $out['target'] = (float)$m['target'];
        if (isset($m['daily'])) {
            // 60 days, oldest first: the page compares the last 30 with the 30 before.
            $d = array_values(array_filter((array)$m['daily'], 'kpi_num'));
            if (count($d) < 2 || count($d) > 400) { $e[] = "$w.daily: send 60 numbers, oldest first."; continue; }
            $d = array_map('floatval', array_slice($d, -60));
            $half = intdiv(count($d), 2);
            $cur = array_slice($d, -min(30, count($d) - $half)); $prev = array_slice($d, 0, count($d) - count($cur));
            $f = function ($a) use ($agg) { return $agg === 'sum' ? array_sum($a) : ($agg === 'avg' ? array_sum($a) / count($a) : end($a)); };
            $out['value'] = round($f($cur), 2); $out['prev'] = round($f($prev), 2); $out['series'] = $cur;
        } elseif (isset($m['value']) && kpi_num($m['value'])) {
            $out['value'] = (float)$m['value'];
            $out['prev'] = isset($m['prev']) && kpi_num($m['prev']) ? (float)$m['prev'] : null;
            $s = array_values(array_filter((array)($m['series'] ?? []), 'kpi_num'));
            $out['series'] = count($s) >= 2 ? array_map('floatval', array_slice($s, -60)) : [$out['prev'] ?? $out['value'], $out['value']];
        } else { $e[] = "$w: send daily (60 numbers) or value (with prev)."; continue; }
        $b['sections'][$sec][] = $out;
    }
    // Keep sections in a fixed order.
    $b['sections'] = array_intersect_key(array_merge(array_fill_keys(KPI_SECTIONS, null), $b['sections']), $b['sections']);
    if (isset($p['channels']) && is_array($p['channels'])) {
        foreach (array_slice($p['channels'], 0, 8, true) as $k => $v) if (kpi_num($v) && kpi_str($k)) $b['channels'][kpi_str($k, 30)] = round((float)$v, 1);
    }
    if (isset($p['sites']) && is_array($p['sites'])) {
        foreach (array_slice($p['sites'], 0, 50) as $i => $s) {
            if (!is_array($s) || kpi_str($s['name'] ?? '') === '') { $e[] = "sites[$i].name: required."; continue; }
            $b['sites'][] = ['name' => kpi_str($s['name'], 60), 'units' => (int)($s['units'] ?? 0), 'occ' => (float)($s['occupancy'] ?? $s['occ'] ?? 0),
                'rent' => (float)($s['rent_30d'] ?? $s['rent'] ?? 0), 'late' => (float)($s['late_rent'] ?? $s['late'] ?? 0), 'open_wo' => (int)($s['open_work_orders'] ?? $s['open_wo'] ?? 0)];
        }
    }
    if (isset($p['feed'])) {
        if ($id !== 'hbc') $e[] = 'feed: only HBC Investor sends feed items.';
        else foreach (array_slice((array)$p['feed'], 0, 200) as $i => $f) {
            $w = "feed[$i]";
            if (!is_array($f)) { $e[] = "$w: must be an object."; continue; }
            $who = $f['who'] ?? '';
            if (!in_array($who, ['Mark Bitton', 'MBREC'], true)) { $e[] = "$w.who: must be \"Mark Bitton\" or \"MBREC\"."; continue; }
            $at = strtotime((string)($f['at'] ?? ''));
            if (!$at || kpi_str($f['title'] ?? '') === '') { $e[] = "$w: needs at (a date) and title."; continue; }
            $type = in_array($f['type'] ?? '', KPI_FEED_TYPES, true) ? $f['type'] : 'other';
            $b['feed'][] = ['at' => date('c', $at), 'type' => $type, 'who' => $who, 'title' => kpi_str($f['title'], 100),
                'detail' => kpi_str($f['detail'] ?? '', 140), 'amount' => isset($f['amount']) && kpi_num($f['amount']) ? (float)$f['amount'] : null];
        }
        if (!empty($b['feed'])) usort($b['feed'], function ($x, $y) { return strcmp($y['at'], $x['at']); });
    }
    foreach (array_slice((array)($p['alerts'] ?? []), 0, 5) as $a) {
        if (is_array($a) && kpi_str($a['text'] ?? '')) $b['alerts'][] = ['level' => in_array($a['level'] ?? '', ['warn', 'info', 'good'], true) ? $a['level'] : 'info', 'text' => kpi_str($a['text'], 160)];
    }
    return [$b, $e];
}

// Sync keys: only a hash is kept. One key per business.
function kpi_keys() { return kpi_read('keys.json') ?: []; }
function kpi_new_key($id) {
    $k = 'kpi_' . $id . '_' . bin2hex(random_bytes(20));
    $keys = kpi_keys();
    $keys[$id] = ['hash' => hash('sha256', $k), 'created_at' => date('c')];
    kpi_write('keys.json', $keys);
    return $k;
}
function kpi_key_business($k) {
    if (!is_string($k) || !preg_match('/^kpi_([a-z]+)_[a-f0-9]{40}$/', $k, $m)) return null;
    $keys = kpi_keys();
    if (empty($keys[$m[1]]['hash']) || !hash_equals($keys[$m[1]]['hash'], hash('sha256', $k))) return null;
    return isset(KPI_BUSINESSES[$m[1]]) ? $m[1] : null;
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

// ---------- Page chrome ----------
function kpi_page_head($title, $active, $views) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
       . '<title>' . h($title) . '</title><link rel="icon" href="../images/favicon.svg" type="image/svg+xml">'
       . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500&family=Inter:wght@400;500;600&display=swap">'
       . '<link rel="stylesheet" href="app.css?v=2"><link rel="stylesheet" href="kpi.css?v=2"></head>'
       . '<body class="kpi" data-view="' . h($active) . '"><header class="top"><div class="wrap kwrap top__in">'
       . '<a class="brand" href="kpi.php"><span class="brand__mark">MB</span> KPI Center</a><nav><span class="seg">';
    foreach ($views as $k => $label) {
        $href = $k === 'sync' ? 'kpi-sync.php' : 'kpi.php?view=' . $k;
        echo '<a href="' . h($href) . '" class="' . ($k === $active ? 'on' : '') . '">' . h($label) . '</a>';
    }
    echo '</span><a href="kpi-sync.php" class="' . ($active === 'sync' ? 'on' : '') . '">Connections</a><a href="index.php">Loan Center</a>'
       . '<form method="post" action="logout.php" class="inline">' . csrf_field() . '<button class="link">Sign out</button></form></nav></div></header>';
}
function kpi_require_owner($next = 'kpi') {
    if (!lc_password_set()) redirect('setup.php');
    if (!lc_logged_in()) redirect('login.php?next=' . $next);
    if (empty(current_user()['is_owner'])) { http_response_code(403); lc_fail('The KPI Center is only open to the account owner.'); }
}
const KPI_VIEWS = ['progress' => 'Progress report', 'overview' => 'Overview', 'business' => 'By business', 'scorecard' => 'Scorecard'];
