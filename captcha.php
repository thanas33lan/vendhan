<?php
/**
 * A new captcha picture as JSON {token, image, ttl} (includes/captcha.php) — for the website forms' "new picture"
 * button and for the mobile app (sign-up and sign-in). Any origin may ask: the answer is checked by the server only.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/captcha.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token'); exit; }
echo json_encode(captcha_new());
