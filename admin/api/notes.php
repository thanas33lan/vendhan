<?php
/**
 * The website's bell (includes/header.php): how many messages wait for this user. Open pages ask once a minute;
 * the software provider's new messages are fetched here too (at most once a minute, includes/owner_messages.php).
 *   → {ok, unread}
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/owner_messages.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$u = current_user();
if (!$u) { http_response_code(401); exit(json_encode(['ok' => false])); }
owner_sync_maybe();
echo json_encode(['ok' => true, 'unread' => appmsg_unread((int) $u['id'])]);
