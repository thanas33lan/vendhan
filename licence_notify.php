<?php
/**
 * Customer copy: the provider's server calls this right after it cancels or restores this copy's key, or answers in
 * its support chat, so the copy closes / opens again / shows the new message within seconds.
 * Nothing in the call is trusted: it only makes this copy ask the licence server now (licence_remote_check), at most
 * once every few seconds. install_id must match, so a stray call does not even do that.
 *   POST install_id → {"ok":true,"status":"revoked|active"}
 *   POST install_id, what=owner → this copy asks the server for the provider's new messages now and reports its app
 *                                 users (includes/owner_messages.php owner_sync_now) → {"ok":true,"status":"synced"}
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/licence.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$fail = function (int $code): never { http_response_code($code); echo json_encode(['ok' => false]); exit; };
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || support_api_url() === '') $fail(404);
    if (!hash_equals(install_id(), (string) ($_POST['install_id'] ?? ''))) $fail(403);
    if (($_POST['what'] ?? '') === 'owner') {   // the provider sent a message / wants the app users: ask it ourselves
        require_once __DIR__ . '/includes/owner_messages.php';
        if (time() - (int) setting('owner_sync_at', '0') >= 2) owner_sync_now();
        echo json_encode(['ok' => true, 'status' => 'synced']);
        exit;
    }
    if (time() - (int) setting('licence_notify_at', '0') < 1) $fail(429);   // a burst of calls → one check
    save_setting('licence_notify_at', (string) time());
    licence_remote_check(0);
    $s = licence_state(true);
    echo json_encode(['ok' => true, 'status' => $s['status'] === 'revoked' ? 'revoked' : 'active']);
} catch (Throwable $e) {
    $fail(500);
}
