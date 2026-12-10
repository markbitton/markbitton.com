<?php
// KPI Center: the sample snapshot has the shape the page expects.
require __DIR__ . '/../public/admin/lib/config.php';
function lc_dir() { $d = sys_get_temp_dir() . '/kpi-test-' . getmypid(); if (!is_dir($d)) mkdir($d, 0700, true); return $d; }
require __DIR__ . '/../public/admin/lib/kpi.php';

$fail = 0;
function check($ok, $msg) { global $fail; if (!$ok) { echo "FAIL: $msg\n"; $fail++; } }

$s = kpi_snapshot();
check($s['sample'] === true, 'falls back to sample data when no snapshot exists');
check(count($s['businesses']) === 4, 'four businesses');
foreach ($s['businesses'] as $b) {
    check(isset($b['sections']['financial'], $b['sections']['marketing']), "$b[id] has financial and marketing");
    check(($b['kind'] === 'web') === isset($b['sections']['traffic']), "$b[id] has site traffic only if it is a web business");
    foreach ($b['sections'] as $sec => $ms) foreach ($ms as $m) {
        check(count($m['series']) === 30, "$b[id] $m[label] has 30 days");
        check(is_numeric($m['value']) && is_numeric($m['prev']), "$b[id] $m[label] has numbers");
        check(in_array($m['better'], ['up', 'down'], true), "$b[id] $m[label] says which way is better");
    }
}
check(kpi_snapshot() == $s, 'sample data is stable within a day');
foreach ($s['feed'] as $f) check(in_array($f['who'], ['Mark Bitton', 'MBREC'], true), 'feed items are tied to Mark Bitton or MBREC');

// Sync payloads
[$b, $e] = kpi_normalize('rentduck', ['metrics' => [
    ['section' => 'financial', 'label' => 'Revenue (30 days)', 'unit' => 'usd', 'agg' => 'sum', 'daily' => array_merge(array_fill(0, 30, 10), array_fill(0, 30, 20))],
    ['section' => 'traffic', 'label' => 'Bounce rate', 'unit' => 'pct', 'agg' => 'avg', 'better' => 'down', 'value' => 40, 'prev' => 45],
]]);
check(!$e, 'a good payload has no errors: ' . implode('; ', $e));
check($b['sections']['financial'][0]['value'] == 600 && $b['sections']['financial'][0]['prev'] == 300, 'daily values sum the last 30 days vs the 30 before');
check(count($b['sections']['financial'][0]['series']) === 30, 'series is the last 30 days');
check($b['sections']['traffic'][0]['better'] === 'down', 'better=down is kept');
[, $e] = kpi_normalize('axiom', ['metrics' => [['section' => 'traffic', 'label' => 'Sessions', 'value' => 1]]]);
check($e, 'a property business cannot send site traffic');
[, $e] = kpi_normalize('rentduck', ['metrics' => [['section' => 'financial', 'label' => 'X', 'value' => 1]], 'feed' => []]);
check($e, 'only HBC sends a feed');
[$b, $e] = kpi_normalize('hbc', ['metrics' => [['section' => 'financial', 'label' => 'X', 'value' => 1]],
    'feed' => [['at' => '2026-12-01', 'who' => 'MBREC', 'title' => 'Distribution', 'type' => 'distribution', 'amount' => 5]]]);
check(!$e && count($b['feed']) === 1, 'HBC feed item for MBREC is accepted');
[, $e] = kpi_normalize('hbc', ['metrics' => [['section' => 'financial', 'label' => 'X', 'value' => 1]],
    'feed' => [['at' => '2026-12-01', 'who' => 'Someone Else', 'title' => 'Distribution']]]);
check($e, 'feed items for anyone but Mark Bitton or MBREC are refused');
$k = kpi_new_key('atlas');
check(kpi_key_business($k) === 'atlas', 'a new key works for its business');
check(kpi_key_business(str_replace('atlas', 'hbc', $k)) === null, 'a key cannot be used for another business');
check(kpi_key_business(kpi_new_key('atlas') ? $k : '') === null, 'replacing a key turns the old one off');

echo $fail ? "$fail failed\n" : "kpi ok\n";
exit($fail ? 1 : 0);
