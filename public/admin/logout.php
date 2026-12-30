<?php
require __DIR__ . '/lib/bootstrap.php';
lc_session();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(false);
    $_SESSION = [];
    session_regenerate_id(true);
    session_destroy();
}
$next = $_GET['next'] ?? '';
redirect(is_string($next) && in_array($next, ['kpi', 'kpi-sync'], true) ? 'login.php?next=' . $next : 'login.php');
