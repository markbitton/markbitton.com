<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/kpi.php';

// Private to the account owner: other Loan Center admins can't see it.
if (!lc_password_set()) redirect('setup.php');
if (!lc_logged_in()) redirect('login.php?next=kpi');
if (empty(current_user()['is_owner'])) { http_response_code(403); lc_fail('The KPI Center is only open to the account owner.'); }

$snap = kpi_snapshot();

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($snap);
    exit;
}

$views = ['progress' => 'Progress report', 'overview' => 'Overview', 'business' => 'By business', 'scorecard' => 'Scorecard'];
$view = $_GET['view'] ?? 'progress';
if (!isset($views[$view])) $view = 'progress';

header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>KPI Center</title>
<link rel="icon" href="../images/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500&family=Inter:wght@400;500;600&display=swap">
<link rel="stylesheet" href="app.css?v=2">
<link rel="stylesheet" href="kpi.css?v=1">
</head><body class="kpi" data-view="<?= h($view) ?>">
<header class="top"><div class="wrap kwrap top__in">
  <a class="brand" href="kpi.php"><span class="brand__mark">MB</span> KPI Center</a>
  <nav>
    <span class="seg"><?php foreach ($views as $k => $label): ?><a href="?view=<?= h($k) ?>" class="<?= $k === $view ? 'on' : '' ?>"><?= h($label) ?></a><?php endforeach; ?></span>
    <a href="index.php">Loan Center</a>
    <form method="post" action="logout.php" class="inline"><?= csrf_field() ?><button class="link">Sign out</button></form>
  </nav>
</div></header>
<main class="wrap kwrap" id="kpi-root"><p class="muted" id="kpi-loading">Loading…</p></main>
<script type="application/json" id="kpi-data"><?= json_encode($snap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="app.js?v=2"></script>
<script src="kpi.js?v=1"></script>
</body></html>
