<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
$U = require_login();
need_page();

$id = (int) get('id');
$r = one("SELECT * FROM service_reminders WHERE id = ?", [$id]);
if ($r) {
    q("UPDATE service_reminders SET status = 'sent', last_sent_at = NOW() WHERE id = ?", [$id]);
    insert('reminder_log', [
        'reminder_kind' => 'service', 'customer_id' => $r['customer_id'], 'ref_id' => $id,
        'phone' => get('phone') ?: null, 'message' => get('msg') ?: null, 'sent_by' => $U['id'],
    ]);
}
header('Content-Type: application/json');
echo json_encode(['ok' => true]);
