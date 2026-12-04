<?php
/**
 * A new captcha picture as JSON {token, image, ttl} (includes/captcha.php) — for the website forms' "new picture"
 * button and for the mobile app (sign-up and sign-in). Any origin may ask: the answer is checked by the server only.
 * POST check=1 + captcha_token + captcha: {ok} — the shop website's enquiry form asks this before it opens WhatsApp;
 * a wrong answer also gets a new picture (each token is good once).
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/captcha.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token'); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['check'])) {
    $ok = captcha_check((string) ($_POST['captcha_token'] ?? ''), (string) ($_POST['captcha'] ?? ''));
    echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => 'The letters did not match. Try the new picture.'] + captcha_new());
    exit;
}
echo json_encode(captcha_new());
