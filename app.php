<?php
/**
 * Old address of the Android app download (sign-in page, admin top bar, QR codes): the app now lives in one place
 * (app_apk_url(): codewemedia.com/downloads/billora → always the latest Billora-x.y.z.apk), so this only redirects.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
$u = app_apk_url();
if ($u === null) { require_once __DIR__ . '/includes/error_page.php'; error_page(404, 'App not available here', 'This site does not offer the Android app download.', [['Go to the home page', BASE_URL, true]]); }
header('Cache-Control: no-store');
header('Location: ' . $u, true, 302);
