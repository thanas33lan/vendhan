<?php
/**
 * Open pages of a licensed customer copy ask this every LICENCE_PAGE_PING seconds (includes/header.php): is the key
 * still good, any new message from the software provider? Mostly answered from this copy's own settings (the licence
 * server pushes a cancel / restore through licence_notify.php); the server itself is asked at most every LICENCE_PING_EVERY s.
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
// app 1.28+: the bell (messages to this user) and the provider's messages (at most once a minute)
require_once __DIR__ . '/../../includes/owner_messages.php';
owner_sync_maybe();
$notes = appmsg_unread((int) current_user()['id']);
echo json_encode(['ok' => true, 'revoked' => $s['status'] === 'revoked', 'reason' => (string) ($s['reason'] ?? ''),
                  'unread' => (int) setting('licence_chat_unread', '0'), 'provider' => support_provider_status(), 'url' => url('activate.php'),
                  'notes' => $notes], JSON_UNESCAPED_UNICODE);
