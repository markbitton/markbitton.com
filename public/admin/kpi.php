<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/kpi.php';

// Part of the admin area: any admin unless the owner turned it off for them.
kpi_require_owner();

$snap = kpi_snapshot();

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($snap);
    exit;
}

$views = KPI_VIEWS;
$view = $_GET['view'] ?? 'progress';
if (!isset($views[$view])) $view = 'progress';

kpi_page_head('KPI Center', $view, $views);
?>
<main class="wrap kwrap" id="kpi-root"><p class="muted" id="kpi-loading">Loading…</p></main>
<script type="application/json" id="kpi-data"><?= json_encode($snap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="app.js?v=2"></script>
<script src="kpi.js?v=3"></script>
</body></html>
