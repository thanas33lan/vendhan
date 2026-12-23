<?php
/**
 * Customer copy: support chat with the software provider (the chat button on every page, activate.php), passed on to
 * the provider's server (licence_api.php chat_list / chat_send / chat_file) with this copy's install id + secret
 * (and key, when licensed). Every edition, every signed-in user.
 *   GET  ?action=list&after=<id>         → {ok, messages, seen, status, reason, changed}
 *   POST action=send, body, file, _csrf  → {ok} | {ok:false, error}
 *   GET  ?action=file&id=<message id>    → the photo / PDF
 *   POST action=clear, _csrf             → {ok}  hide the history on this shop's side
 * Stays open while the licence is cancelled (LICENCE_NO_GUARD) — that is when it is needed most.
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$out = function (array $r): never {
    header('Content-Type: application/json');
    echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};
$U = current_user();
if (!$U) { http_response_code(403); $out(['ok' => false, 'error' => 'Sign in to send messages.']); }

$act = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('action') : (string) get('action');

if ($act === 'file') {
    $u = support_api_url();
    $id = (int) get('id');
    if ($u === '' || $id <= 0) licence_file_send(null, '', '');
    [$raw, $type] = licence_http($u, ['action' => 'chat_file', 'id' => $id] + support_auth_fields(), 30);
    $type = strtolower(trim(explode(';', (string) $type)[0]));
    licence_file_send($raw === false || $raw === '' ? null : (string) $raw, $type, 'file-' . $id . '.' . (LICENCE_CHAT_TYPES[$type] ?? 'bin'));
}

if ($act === 'send') {
    check_csrf();
    $f = $_FILES['file'] ?? null;
    [$mime, $err] = licence_chat_file_check($f);
    if ($err) $out(['ok' => false, 'error' => $err]);
    $fields = ['name' => mb_substr(company_name() . ' · ' . $U['name'], 0, 100), 'body' => (string) post('body'),
               'lang' => in_array(post('lang'), ['en', 'ta'], true) ? (string) post('lang') : ''];   // the AI assistant answers in it
    if ($mime) $fields['file'] = new CURLFile($f['tmp_name'], $mime, basename((string) $f['name']) ?: 'photo.' . LICENCE_CHAT_TYPES[$mime]);
    $r = licence_client_chat('chat_send', $fields, 60);
    $out(!empty($r['ok']) ? ['ok' => true] : ['ok' => false, 'error' => (string) ($r['error'] ?? 'The message was not sent.')]);
}

if ($act === 'clear') {   // clear this shop's chat history (the provider still keeps it)
    check_csrf();
    $r = licence_client_chat('chat_clear');
    save_setting('licence_chat_unread', '0');
    $out(!empty($r['ok']) ? ['ok' => true] : ['ok' => false, 'error' => (string) ($r['error'] ?? 'Could not clear the chat.')]);
}

if ($act === 'list') {
    $r = licence_client_chat('chat_list', ['after' => max(0, (int) get('after'))]);
    if (empty($r['ok'])) $out(['ok' => false, 'error' => (string) ($r['error'] ?? 'Could not load the messages.')]);
    $msgs = [];
    foreach ((array) ($r['messages'] ?? []) as $m) {
        if (!is_array($m)) continue;
        if (!empty($m['file'])) $m['file']['url'] = url('licence_chat.php?action=file&id=' . (int) $m['id']);
        $msgs[] = $m;
    }
    $out(['ok' => true, 'messages' => $msgs, 'seen' => (int) ($r['seen'] ?? 0), 'status' => (string) ($r['status'] ?? ''),
          'reason' => (string) ($r['reason'] ?? ''), 'changed' => !empty($r['changed']), 'provider' => support_provider_status(),
          'ai' => setting('provider_ai', '') === '1']);   // the provider's AI assistant answers: show the language choice
}

http_response_code(400);
$out(['ok' => false, 'error' => 'Unknown request.']);
