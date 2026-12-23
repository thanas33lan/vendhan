<?php
/**
 * Licence server: the provider's side of the support chat (Support Inbox, admin/licence/messages.php, and the alerts
 * on every page — assets/js/support.js). Only for the licence manager login (licence_manager_allowed()).
 *   GET  ?action=threads                       → {ok, unread, latest:{id, thread, company, preview}, threads:[…]}
 *   GET  ?action=list&thread=<id>&after=<id>   → {ok, messages, seen}
 *   POST action=send, thread, body, file, _csrf → {ok, reached} | {ok:false, error}   (the copy is told at once)
 *   GET  ?action=file&id=<message id>          → the photo / PDF
 *   GET  ?action=presence                      → {ok, keys:{<key id>:{online, label}}}  (Licence Keys page)
 *   POST action=ai, thread, on, _csrf          → {ok, ai}   the AI assistant answers this shop, or only the owner does
 *   POST action=delete, thread, _csrf          → {ok}  the whole conversation, every message and file, for both sides
 * thread may also be given as key=<licence key id> (the chat button on the Licence Keys page).
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/support_ai.php';

header('Cache-Control: no-store');
$out = function (array $r): never {
    header('Content-Type: application/json');
    echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};
$U = current_user();
if (!$U || !licence_manager_allowed()) { http_response_code(403); $out(['ok' => false, 'error' => 'Only the licence manager can open the messages.']); }
if (!support_ready()) $out(['ok' => false, 'error' => 'Messages need a database update first: run php tools/migrate.php on the server.']);

$act = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('action') : (string) get('action');
support_provider_touch();   // the provider has the inbox / a page open (polled every few seconds)

if ($act === 'presence') {   // Licence Keys page: which shops are online now — by licence key id
    $keys = [];
    foreach (all("SELECT id, last_seen_at FROM licence_keys WHERE used_install_id IS NOT NULL") as $k) {
        [$on, $label] = presence_label($k['last_seen_at'] ? max(0, time() - strtotime($k['last_seen_at'])) : null);
        $keys[$k['id']] = ['online' => $on, 'label' => $on ? 'Online' : ($label !== '' ? 'Offline · ' . lcfirst($label) : 'Offline')];
    }
    $out(['ok' => true, 'keys' => $keys]);
}

if ($act === 'file') {
    $m = one("SELECT thread_id FROM licence_messages WHERE id = ?", [(int) get('id')]);
    licence_message_file_out($m ? (int) $m['thread_id'] : 0, (int) get('id'));
}

if ($act === 'threads') {
    $cl = support_clear_ready() ? 't.client_cleared_at' : 'NULL';
    $ai = support_ai_ready();   // V074. needs = the AI passed it on and no person has written since
    $aiCols = $ai ? "t.ai_off, lm.ai AS last_ai, EXISTS (SELECT 1 FROM licence_messages h WHERE h.thread_id = t.id AND h.ai = 2
                         AND h.id > (SELECT COALESCE(MAX(p.id), 0) FROM licence_messages p WHERE p.thread_id = t.id AND p.sender = 'admin' AND p.ai = 0)) AS needs"
                  : "0 AS ai_off, 0 AS last_ai, 0 AS needs";
    $aiOn = $ai && support_ai_why_off() === null;
    $rows = all("SELECT t.id, $aiCols, $cl AS cleared_at, t.company, t.contact, t.phone, t.edition, t.app_url, t.last_seen_at, k.licence_key, k.status AS key_status,
                        s.n, s.unread, s.last_id, s.last_at, lm.sender AS last_sender, lm.body AS last_body, lm.file_name AS last_file
                 FROM support_threads t
                 LEFT JOIN (SELECT thread_id, COUNT(*) n, SUM(sender = 'customer' AND read_at IS NULL) unread, MAX(id) last_id, MAX(created_at) last_at
                       FROM licence_messages WHERE thread_id IS NOT NULL GROUP BY thread_id) s ON s.thread_id = t.id
                 LEFT JOIN licence_messages lm ON lm.id = s.last_id
                 LEFT JOIN licence_keys k ON k.id = t.key_id
                 WHERE s.thread_id IS NOT NULL OR t.id = ?
                 ORDER BY s.last_id IS NULL DESC, s.last_id DESC LIMIT 300", [(int) get('include')]);   // include: a conversation just opened, still empty
    $ago = function (?string $t): array {
        if (!$t) return ['', false];
        $m = (int) floor((time() - strtotime($t)) / 60);
        return [$m < 2 ? 'online' : ($m < 60 ? "$m min ago" : ($m < 1440 ? floor($m / 60) . ' h ago' : date('d-M', strtotime($t)))), $m < 2];
    };
    $preview = fn($body, $file) => $body !== null && $body !== '' ? mb_strimwidth(preg_replace('/\s+/', ' ', (string) $body), 0, 90, '…') : ($file ? '📎 ' . $file : '');
    $threads = [];
    foreach ($rows as $r) {
        [$seen, $online] = $ago($r['last_seen_at']);
        $threads[] = ['id' => (int) $r['id'], 'company' => (string) ($r['company'] ?: 'Unnamed shop'), 'contact' => (string) $r['contact'], 'phone' => (string) $r['phone'],
                      'edition' => (string) ($r['edition'] ?: 'demo'), 'site' => (string) $r['app_url'], 'key' => (string) $r['licence_key'], 'key_status' => (string) $r['key_status'],
                      'cleared' => $r['cleared_at'] ? date('d-M-Y h:i A', strtotime($r['cleared_at'])) : '',
                      'seen' => $seen, 'online' => $online, 'n' => (int) $r['n'], 'unread' => (int) $r['unread'],
                      'last' => $r['last_at'] ? date(substr($r['last_at'], 0, 10) === date('Y-m-d') ? 'h:i A' : 'd-M', strtotime($r['last_at'])) : 'new',
                      'needs' => (bool) $r['needs'], 'ai' => $aiOn ? !(int) $r['ai_off'] : null,
                      'preview' => ($r['last_sender'] === 'admin' ? ((int) $r['last_ai'] ? 'Yazh: ' : 'You: ') : '') . $preview($r['last_body'], $r['last_file'])];
    }
    $latest = one("SELECT m.id, m.thread_id, m.body, m.file_name, t.company FROM licence_messages m JOIN support_threads t ON t.id = m.thread_id
                   WHERE m.sender = 'customer' AND m.read_at IS NULL ORDER BY m.id DESC LIMIT 1");
    $out(['ok' => true, 'unread' => array_sum(array_column($threads, 'unread')), 'threads' => $threads, 'ticker' => support_ticker_items(),
          'latest' => $latest ? ['id' => (int) $latest['id'], 'thread' => (int) $latest['thread_id'], 'company' => (string) ($latest['company'] ?: 'Customer'),
                                 'preview' => $preview($latest['body'], $latest['file_name'])] : null]);
}

// one conversation: by thread id, or by licence key id (Licence Keys page)
$tid = (int) (post('thread') ?: get('thread'));
$kid = (int) (post('key') ?: get('key'));
if (!$tid && $kid) $tid = support_thread_for_key($kid);   // a licensed copy that has not written yet: start it
$T = $tid ? one("SELECT * FROM support_threads WHERE id = ?", [$tid]) : null;
if (!$T) $out(['ok' => false, 'error' => 'Conversation not found.']);

if ($act === 'delete') {
    check_csrf();
    support_thread_delete((int) $T['id']);
    $out(['ok' => true]);
}
if ($act === 'ai') {   // who answers this shop: the AI assistant too, or only the owner
    check_csrf();
    if (!support_ai_ready()) $out(['ok' => false, 'error' => 'The AI assistant needs a database update first (V074).']);
    $on = post('on') === '1';
    q("UPDATE support_threads SET ai_off = ? WHERE id = ?", [$on ? 0 : 1, $T['id']]);
    $out(['ok' => true, 'ai' => $on]);
}
if ($act === 'send') {
    check_csrf();
    [$ok, $res] = licence_message_add((int) $T['id'], 'admin', $U['name'], (string) post('body'), $_FILES['file'] ?? null);
    if (!$ok) $out(['ok' => false, 'error' => $res]);
    $reached = licence_notify_copy((string) $T['app_url'], (string) $T['install_id'], 4) !== null;   // the shop sees it within seconds
    $out(['ok' => true, 'reached' => $reached]);
}
if ($act === 'list') {
    $r = licence_messages_list((int) $T['id'], 'admin', max(0, (int) get('after')));
    foreach ($r['messages'] as &$m) if ($m['file']) $m['file']['url'] = url('admin/licence/chat.php?action=file&id=' . $m['id']);
    unset($m);
    $out(['ok' => true, 'thread' => (int) $T['id']] + $r);
}
http_response_code(400);
$out(['ok' => false, 'error' => 'Unknown request.']);
