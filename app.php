<?php
/**
 * Old address of the Android app download (sign-in page, admin top bar, QR codes): the app now lives in one place
 * (app_apk_url(): codewemedia.com/downloads/billora.apk → always the latest Billora-x.y.z.apk), so this only redirects.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
$u = app_apk_url();
if ($u === null) { http_response_code(404); exit('The app is not available here.'); }
header('Cache-Control: no-store');
header('Location: ' . $u, true, 302);
