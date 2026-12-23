<?php
/**
 * Licence server API — only answers on the copy that holds LICENCE_SIGN_SECRET (Vendhan's own server).
 *
 *   POST action=activate  key, edition, install_id, company, gstin, phone, host, app_url
 *        → {"ok":true,"edition":…,"token":"<signed licence>"}  or  {"ok":false,"error":"…"}
 *        A new key becomes "used" by that company; a used key only answers again for the copy that used it.
 *   POST action=check      install_id, secret, [key], company, … → {"ok":true,"status":"active|revoked|unknown","reason":…,"unread":n}
 *        Only the copy that used the key gets its real status; anyone else gets "unknown" (never locks anything).
 *   Support chat — every copy, also Demo: it proves itself with install_id + secret (or its key):
 *   POST action=chat_list  …, after → {"ok":true,"messages":[…],"seen":id,"status":…}
 *   POST action=chat_send  …, name, body, lang (en / ta: the AI assistant answers in it), file (photo / PDF, multipart) → {"ok":true,"id":…}  (the first one starts the conversation)
 *   POST action=chat_file  …, id → the file itself
 *   POST action=ai_voice   …, text, lang, page → {"ok":true,"command":{…}}  Premium licences only (includes/voice.php)
 *   POST action=chat_clear …     → {"ok":true}  the shop no longer sees the history (the provider still does)
 *   POST action=lang_build …, code → {"ok":true,"done":n,"total":n,"ready":bool}  one step of the server's language pack (any copy)
 *   POST action=lang_pack  …, code → {"ok":true,"d":{English: translation}}      the server's pack of that language
 *   POST action=owner_sync …, users (JSON), receipts (JSON) → {"ok":true,"messages":[…]}  the provider's messages to the
 *                          shop's users; the shop reports its app users and who received / read (includes/owner_messages.php)
 *   POST action=review     …, rating, comment, name, city, ver → {"ok":true}  "Rate Billora" from the app (approved by the owner)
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
    if ($secret === '' || !hash_equals($secret, (string) ($_GET['t'] ?? '')) || !in_array($ed, PAID_EDITIONS, true)) {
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

$act = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';
$json = function (array $r): never { echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };
if ($act === 'chat_file') {
    $t = support_thread_of($_POST);
    if (!$t) { http_response_code(404); exit('File not found.'); }
    licence_message_file_out((int) $t['id'], (int) ($_POST['id'] ?? 0));
}
header('Content-Type: application/json');
try {
    if ($act === 'activate') {
        $r = licence_server_activate($_POST);
        if (empty($r['ok'])) usleep(400000);   // slow down guessing
        $json($r);
    }
    if ($act === 'check') $json(licence_server_check($_POST));
    if ($act === 'owner_sync' || $act === 'review') {
        require_once __DIR__ . '/includes/owner_messages.php';
        $json($act === 'review' ? review_server_take($_POST) : owner_server_sync($_POST));
    }
    if ($act === 'ai_voice') {   // Premium voice control: the sentence → a command, with the provider's AI key
        require_once __DIR__ . '/includes/voice.php';
        $json(voice_server_answer($_POST));
    }
    if ($act === 'lang_build' || $act === 'lang_pack') {   // language packs for copies without their own AI key (includes/lang_world.php)
        $json($act === 'lang_build' ? lang_server_build($_POST) : lang_server_pack($_POST));
    }
    if ($act === 'chat_clear') {   // the shop clears its own history (the provider keeps it)
        $t = support_thread_of($_POST);
        if (!support_clear_ready()) $json(['ok' => false, 'error' => 'Clearing the chat is not ready on the software provider\'s server yet. Try again later.']);
        if ($t) support_client_clear($t);
        $json(['ok' => true]);
    }
    if ($act === 'chat_list' || $act === 'chat_send') {
        if (!support_ready()) $json(['ok' => false, 'error' => 'Messages are not ready on the software provider\'s server yet. Try again later.']);
        $chk = licence_server_check($_POST);   // also refreshes the copy's details
        $t = support_thread_of($_POST, $act === 'chat_send');
        if ($act === 'chat_send') {
            if (!$t) { usleep(400000); $json(['ok' => false, 'error' => 'The software provider\'s server did not accept this copy. Try again later.']); }
            [$ok, $res] = licence_message_add((int) $t['id'], 'customer', trim((string) ($_POST['name'] ?? '')) ?: null, (string) ($_POST['body'] ?? ''), $_FILES['file'] ?? null);
            if (!$ok) $json(['ok' => false, 'error' => $res]);
            $answer = json_encode(['ok' => true, 'id' => $res]);
            require_once __DIR__ . '/includes/support_ai.php';
            support_ai_set_lang((int) $t['id'], (string) ($_POST['lang'] ?? ''));
            if (support_ai_working()) {   // the AI assistant answers in the background, after this answer has gone out
                if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request')) {   // plain Apache: the shop must not wait for the AI
                    header('Content-Length: ' . strlen($answer));
                    header('Connection: close');
                }
                support_ai_after_send((int) $t['id']);
            }
            echo $answer;
            exit;
        }
        $list = $t ? licence_messages_list((int) $t['id'], 'customer', (int) ($_POST['after'] ?? 0)) : ['messages' => [], 'seen' => 0];   // not written yet
        $json(['ok' => true] + $list + ['status' => $chk['status'], 'reason' => $chk['reason'], 'revoked_at' => $chk['revoked_at'], 'unread' => 0,
                                        'provider_ago' => $chk['provider_ago'], 'ai_chat' => $chk['ai_chat']]);
    }
} catch (PDOException $e) {
    $json(['ok' => false, 'error' => 'The licence server is not ready (database). Try again later.']);
}
http_response_code(400);
$json(['ok' => false, 'error' => 'Unknown request.']);
