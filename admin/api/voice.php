<?php
/**
 * Voice control (Premium): a spoken sentence → what the page does (includes/voice.php).
 *   POST text, lang (en-IN / ta-IN), page (the screen), _csrf  → {ok, do: bill|go|answer|search|none, say, …}
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/voice.php';
require_login();
header('Content-Type: application/json');
header('Cache-Control: no-store');
$out = function (array $r): never { echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); $out(['ok' => false, 'error' => 'POST only.']); }
check_csrf();
if (!edition_has('voice')) $out(['ok' => false, 'error' => 'Voice control comes with the Premium edition.']);
$text = trim((string) post('text'));
if ($text === '') $out(['ok' => false, 'error' => 'Nothing was heard.']);
$lang = post('lang') === 'ta-IN' ? 'ta-IN' : 'en-IN';
$page = mb_substr(preg_replace('/[^a-z_]/', '', (string) post('page')), 0, 30);
try {
    $cmd = voice_interpret($text, $lang, $page);
    $out(['ok' => true, 'heard' => $text] + voice_resolve($cmd, $lang === 'ta-IN'));
} catch (RuntimeException $e) {
    $out(['ok' => false, 'error' => $e->getMessage()]);
}
