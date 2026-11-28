<?php
/**
 * Licence server API — only answers on the copy that holds LICENCE_SIGN_SECRET (Vendhan's own server).
 *
 *   POST action=activate  key, edition, install_id, company, gstin, phone, host, app_url
 *        → {"ok":true,"edition":…,"token":"<signed licence>"}  or  {"ok":false,"error":"…"}
 *        A new key becomes "used" by that company; a used key only answers again for the copy that used it.
 *   GET  ?latest=professional|enterprise&t=<link secret>
 *        → the newest unused key of that edition, as plain text (the "latest key" link in the licence manager).
 * Customer copies find this file from the address encoded in each key (or LICENCE_SERVER_URL for keys without one).
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/licence.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (!licence_is_server()) {
    http_response_code(404);
    header('Content-Type: application/json');
    exit(json_encode(['ok' => false, 'error' => 'This is not the licence server.']));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['latest'])) {
    header('Content-Type: text/plain; charset=utf-8');
    $secret = (string) setting('licence_latest_secret', '');
    $ed = (string) $_GET['latest'];
    if ($secret === '' || !hash_equals($secret, (string) ($_GET['t'] ?? '')) || !in_array($ed, ['professional', 'enterprise'], true)) {
        http_response_code(403);
        exit('Not allowed.');
    }
    try {
        $r = one("SELECT licence_key, server_addr FROM licence_keys WHERE edition = ? AND status = 'new' ORDER BY id DESC LIMIT 1", [$ed]);
        $k = $r ? licence_key_full($r['licence_key'], $r['server_addr']) : null;
    } catch (PDOException $e) { $k = null; }
    if (!$k) { http_response_code(404); exit('No unused ' . edition_label($ed) . ' key — make one in the licence manager.'); }
    exit((string) $k);
}

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'activate') {
    http_response_code(400);
    exit(json_encode(['ok' => false, 'error' => 'Unknown request.']));
}
$r = licence_server_activate($_POST);
if (empty($r['ok'])) usleep(400000);   // slow down guessing
echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
