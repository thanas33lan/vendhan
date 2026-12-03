<?php
/**
 * Landing page (multi-company copy) → "Ask a question": saves the visitor's questions (JSON POST
 * {questions: [...], captcha_token, captcha, website: honeypot}) into site_questions. {waiting: [ids]} answers which
 * of the visitor's sent questions are still waiting (hidden / deleted / answered ones leave their list). They are answered on the licence
 * server (Website Questions) and then shown in the landing FAQ. See includes/site_questions.php.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/site_questions.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = function (int $code, array $d): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };
if (!multi_company() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $reply(404, ['ok' => false, 'error' => 'Not found.']);

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;

// {waiting: [ids]} — which of the visitor's own sent questions still wait for an answer; the page drops the others
// (answered ones are in the FAQ; hidden or deleted ones must disappear from the visitor's list too)
if (isset($in['waiting'])) {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) $in['waiting']), fn($i) => $i > 0))), 0, 50);
    if (!$ids) $reply(200, ['ok' => true, 'waiting' => []]);
    try {
        $pdo = db();
        site_questions_ready($pdo);
        $st = $pdo->prepare("SELECT id FROM site_questions WHERE status = 'new' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $reply(200, ['ok' => true, 'waiting' => array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))]);
    } catch (Throwable $e) { $reply(500, ['ok' => false]); }   // the page keeps its list as it is
}
if (trim((string) ($in['website'] ?? '')) !== '') $reply(200, ['ok' => true, 'ids' => []]);   // a bot filled the hidden field

$qs = [];
foreach ((array) ($in['questions'] ?? []) as $q) {
    $q = site_question_clean((string) $q);
    if (mb_strlen($q) >= 8 && !in_array($q, $qs, true)) $qs[] = $q;
}
if (!$qs) $reply(400, ['ok' => false, 'error' => 'Type your question (a few words at least).']);
if (count($qs) > SITE_Q_PER_POST) $reply(400, ['ok' => false, 'error' => 'At most ' . SITE_Q_PER_POST . ' questions at a time, please.']);
if (!captcha_check((string) ($in['captcha_token'] ?? ''), (string) ($in['captcha'] ?? ''))) {
    $reply(400, ['ok' => false, 'error' => 'The letters did not match. Type the new picture.', 'captcha' => captcha_new()]);
}

$ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
try {
    $pdo = db();
    site_questions_ready($pdo);
    $st = $pdo->prepare("SELECT COUNT(*) FROM site_questions WHERE ip = ? AND created_at > NOW() - INTERVAL 1 DAY");
    $st->execute([$ip]);
    if ((int) $st->fetchColumn() + count($qs) > SITE_Q_PER_IP_DAY) $reply(429, ['ok' => false, 'error' => 'Thank you — we already have many questions from you today. Please ask the rest tomorrow or on WhatsApp.']);
    $ins = $pdo->prepare("INSERT INTO site_questions (question, ip) VALUES (?, ?)");
    $ids = [];
    foreach ($qs as $q) { $ins->execute([$q, $ip]); $ids[] = (int) $pdo->lastInsertId(); }
} catch (Throwable $e) {
    error_log('site_ask: ' . $e->getMessage());
    $reply(500, ['ok' => false, 'error' => 'Could not save it just now. Please try again.']);
}
$reply(200, ['ok' => true, 'ids' => $ids, 'questions' => $qs]);
