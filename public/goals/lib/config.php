<?php
// ===== Hero Goals settings =====

// Where the database and keys live. The deploy creates "goals-data" in the
// cPanel home folder (next to public_html, outside every website). If it
// isn't there, goals/data is used, which .htaccess locks.
function gt_data_dir() {
    if (getenv('GT_DATA_DIR')) return getenv('GT_DATA_DIR');
    $here = realpath(__DIR__) ?: __DIR__;
    if (preg_match('#^(/home\d*/[^/]+)/#', $here, $m)) {
        $outside = $m[1] . '/goals-data';
        if (is_dir($outside) && is_writable($outside)) return $outside;
    }
    return dirname(__DIR__) . '/data';
}

// Redirect plain http:// to https:// (push notifications need HTTPS anyway).
const GT_FORCE_HTTPS = true;

// Stay signed in on a phone for this many days after the last visit.
const GT_SESSION_DAYS = 180;

// Push services may contact this address about problems with our pushes.
const GT_PUSH_CONTACT = 'mailto:goals@markbitton.com';

// First sign-in: username "mark" with a starting password (only its bcrypt
// hash is here). Used once, only when there are no accounts yet; the app
// asks for a new password right away.
const GT_OWNER_USERNAME = 'mark';
const GT_OWNER_INITIAL_HASH = '$2y$12$qBcFU.XEKp6LdKfqOh.WluGSRUOncToQnoIKwFpqjQITvky1k8jxC';

// Default time zone for new accounts (each person can change theirs).
const GT_DEFAULT_TZ = 'America/Denver';
date_default_timezone_set('UTC');

// Local testing only: write pushes to a file instead of sending them.
if (getenv('GT_PUSH_LOG') && in_array(PHP_SAPI, ['cli-server', 'cli'], true)) define('GT_PUSH_LOG', getenv('GT_PUSH_LOG'));
