<?php
// KPI Center sync: each business POSTs its latest numbers here as JSON,
// with its own key:  Authorization: Bearer kpi_<business>_<...>
// The instructions are in docs/kpi-sync.md in the markbitton.com repo.
define('LC_PUBLIC', true);
require __DIR__ . '/../admin/lib/bootstrap.php';
require __DIR__ . '/../admin/lib/kpi.php';

header('Content-Type: application/json; charset=utf-8');
function kpi_reply($code, $data) { http_response_code($code); echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') kpi_reply(405, ['ok' => false, 'error' => 'POST your numbers as JSON. See docs/kpi-sync.md.']);

if ($wait = lc_throttle_check('kpi-throttle.json')) kpi_reply(429, ['ok' => false, 'error' => "Too many bad keys. Try again in $wait minutes."]);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$key = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : ($_SERVER['HTTP_X_KPI_KEY'] ?? '');
$id = kpi_key_business($key);
if (!$id) { lc_throttle_fail('kpi-throttle.json', 10, 50); kpi_reply(401, ['ok' => false, 'error' => 'Missing or wrong sync key.']); }

$raw = file_get_contents('php://input', false, null, 0, 2000001);
if (strlen($raw) > 2000000) kpi_reply(413, ['ok' => false, 'error' => 'Payload is over 2 MB.']);
$p = json_decode($raw, true);
if (!is_array($p)) kpi_reply(400, ['ok' => false, 'error' => 'Body is not valid JSON.']);
if (isset($p['business']) && $p['business'] !== $id) kpi_reply(400, ['ok' => false, 'error' => "This key is for \"$id\", not \"$p[business]\"."]);

[$b, $errors] = kpi_normalize($id, $p);
if ($errors) kpi_reply(422, ['ok' => false, 'errors' => array_slice($errors, 0, 30)]);
if (!empty($p['dry_run'])) kpi_reply(200, ['ok' => true, 'dry_run' => true, 'business' => $id, 'metrics' => array_sum(array_map('count', $b['sections']))]);

$b['received_at'] = date('c');
if (!kpi_write('biz-' . $id . '.json', $b)) kpi_reply(500, ['ok' => false, 'error' => 'Could not save. Try again later.']);
kpi_reply(200, ['ok' => true, 'business' => $id, 'received_at' => $b['received_at'],
    'metrics' => array_sum(array_map('count', $b['sections'])), 'feed_items' => count($b['feed'] ?? [])]);
