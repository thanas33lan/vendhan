<?php
/**
 * Licence server: the provider's side of the chat with customer copies (admin/licence/index.php).
 * Only for the licence manager login (licence_manager_allowed()).
 *   GET  ?action=threads                    → {ok, unread, threads:[{id, unread, last}]}  (badges on the page)
 *   GET  ?action=list&key=<key id>&after=   → {ok, messages, seen}
 *   POST action=send, key, body, file, _csrf → {ok} | {ok:false, error}
 *   GET  ?action=file&id=<message id>       → the photo / PDF
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

header('Cache-Control: no-store');
$out = function (array $r): never {
    header('Content-Type: application/json');
    echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};
$U = current_user();
if (!$U || !licence_manager_allowed()) { http_response_code(403); $out(['ok' => false, 'error' => 'Only the licence manager can open the messages.']); }
if (!licence_chat_ready()) $out(['ok' => false, 'error' => 'Messages need a database update first: run php tools/migrate.php on the server.']);

$act = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('action') : (string) get('action');
$keyId = (int) (post('key') ?: get('key'));   // the chat sends it in the address (?key=) — also when posting a message

if ($act === 'file') {
    $m = one("SELECT key_id FROM licence_messages WHERE id = ?", [(int) get('id')]);
    licence_message_file_out($m ? (int) $m['key_id'] : 0, (int) get('id'));
}
if ($act === 'threads') {
    $rows = all("SELECT key_id AS id, SUM(sender = 'customer' AND read_at IS NULL) AS unread, MAX(created_at) AS last FROM licence_messages GROUP BY key_id");
    $out(['ok' => true, 'unread' => array_sum(array_column($rows, 'unread')),
          'threads' => array_map(fn($r) => ['id' => (int) $r['id'], 'unread' => (int) $r['unread'], 'last' => date('d-M h:i A', strtotime($r['last']))], $rows)]);
}
if (!$keyId || !scalar("SELECT 1 FROM licence_keys WHERE id = ?", [$keyId])) $out(['ok' => false, 'error' => 'Key not found.']);

if ($act === 'send') {
    check_csrf();
    [$ok, $res] = licence_message_add($keyId, 'admin', $U['name'], (string) post('body'), $_FILES['file'] ?? null);
    $out($ok ? ['ok' => true] : ['ok' => false, 'error' => $res]);
}
if ($act === 'list') {
    $r = licence_messages_list($keyId, 'admin', max(0, (int) get('after')));
    foreach ($r['messages'] as &$m) if ($m['file']) $m['file']['url'] = url('admin/licence/chat.php?action=file&id=' . $m['id']);
    unset($m);
    $out(['ok' => true] + $r);
}
http_response_code(400);
$out(['ok' => false, 'error' => 'Unknown request.']);
