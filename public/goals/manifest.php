<?php
// The app manifest, served per person: women get the explorer icon set
// (icons/f/), everyone else the adventurer. One stable URL means a phone's
// installed app can pick up the right icon when Chrome refreshes it.
require __DIR__ . '/lib/core.php';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache, private');
header('Vary: Cookie');
$g = $_GET['g'] ?? '';
if ($g !== 'f' && $g !== 'm') {
    $u = null;
    try { $u = gt_current_user(); } catch (Throwable $e) { /* signed out */ }
    $g = ($u && ($u['gender'] ?? '') === 'female') ? 'f' : 'm';
}
$m = json_decode(file_get_contents(__DIR__ . '/manifest.webmanifest'), true);
if ($g === 'f') {
    foreach ($m['icons'] as &$i) $i['src'] = 'icons/f/' . substr($i['src'], strlen('icons/'));
    unset($i);
}
echo json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
