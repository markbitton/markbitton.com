<?php
define('LC_PUBLIC', true);
require __DIR__ . '/../admin/lib/bootstrap.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(false);
    $_SESSION = [];
    session_regenerate_id(true);
    flash('You are signed out.');
}
redirect('/loan/');
