<?php
// The signed-in person's app picture (explorer for women, adventurer otherwise),
// used on the startup screen so it always matches their account.
require __DIR__ . '/lib/core.php';
$u = null;
try { $u = gt_current_user(); } catch (Throwable $e) { /* signed out */ }
$g = $_GET['g'] ?? '';
$f = $u ? (($u['gender'] ?? '') === 'female') : $g === 'f';
$size = ($_GET['s'] ?? '') === '192' ? '192' : '512';
$file = __DIR__ . '/icons/' . ($f ? 'f/' : '') . "icon-$size.png";
header('Content-Type: image/png');
header('Cache-Control: private, no-cache');
header('Vary: Cookie');
header('Content-Length: ' . filesize($file));
readfile($file);
