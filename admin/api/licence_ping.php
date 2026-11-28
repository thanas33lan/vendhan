<?php
/**
 * Open pages of a licensed customer copy ask this every minute (includes/header.php): is the key still good,
 * any new message from the software provider? Asks the licence server at most every LICENCE_PING_EVERY seconds.
 *   → {ok, revoked, reason, unread, url}
 */
define('LICENCE_NO_GUARD', true);   // answers also when the key has just been cancelled
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!current_user()) { http_response_code(401); exit(json_encode(['ok' => false])); }
licence_remote_check(LICENCE_PING_EVERY);
$s = licence_state(true);
echo json_encode(['ok' => true, 'revoked' => $s['status'] === 'revoked', 'reason' => (string) ($s['reason'] ?? ''),
                  'unread' => is_admin() ? (int) setting('licence_chat_unread', '0') : 0, 'url' => url('activate.php')], JSON_UNESCAPED_UNICODE);
