<?php
// KPI Center: the sample snapshot has the shape the page expects.
require __DIR__ . '/../public/admin/lib/config.php';
function lc_dir() { return sys_get_temp_dir() . '/kpi-test-' . getmypid(); }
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

echo $fail ? "$fail failed\n" : "kpi ok\n";
exit($fail ? 1 : 0);
