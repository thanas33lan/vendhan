<?php
/**
 * Download of the Android app (Billora) for this shop: serves downloads/billora.apk (uploaded to each site, not in git).
 * Linked from the sign-in page and the admin top bar. The app itself asks for this shop's website, username and password.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
$f = APP_ROOT . '/' . APP_APK_FILE;
if (!is_file($f)) { http_response_code(404); exit('The app is not available here yet. Please ask the shop owner.'); }
header('Content-Type: application/vnd.android.package-archive');
header('Content-Length: ' . filesize($f));
header('Content-Disposition: attachment; filename="Billora.apk"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache');
readfile($f);
