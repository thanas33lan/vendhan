<?php
// Morning notification in this browser (includes/web_push.php). Signed-in page calls, JSON out.
//   GET  ?a=key                          VAPID public key + whether this copy can push
//   POST a=subscribe  sub=<JSON of PushSubscription>   turn it on for this browser
//   POST a=unsubscribe endpoint=…                        turn it off for this browser
//   POST a=test       endpoint=…                         send the push now to this browser
//   POST a=settings   brief_time=HH:MM supplier_due_days=N   (reminders.send) shop-wide
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/web_push.php';
$U = require_login();
check_csrf();
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
function out(array $x, int $code = 200): never { http_response_code($code); exit(json_encode($x)); }
$out = 'out';
if (!can('reminders.view')) $out(['ok' => false, 'error' => 'Not allowed for your login.'], 403);
if (!web_push_ready()) $out(['ok' => false, 'error' => 'Needs the database update (migration V043). Ask your software provider.'], 400);
if (!function_exists('curl_init')) $out(['ok' => false, 'error' => 'This server cannot send notifications (PHP curl missing).'], 400);
$a = (string) ($_POST['a'] ?? get('a'));
try {
    if ($a === 'key') $out(['ok' => true, 'key' => vapid_keys()[0]]);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'error' => 'POST only'], 405);
    if ($a === 'subscribe') {
        web_push_subscribe((int) $U['id'], (array) json_decode((string) post('sub'), true), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (!setting('push_contact', '')) save_setting('push_contact', 'https://' . ($_SERVER['HTTP_HOST'] ?? 'codewemedia.com'));
        $out(['ok' => true]);
    }
    if ($a === 'unsubscribe') { q("DELETE FROM push_subscriptions WHERE endpoint_hash = ?", [hash('sha256', (string) post('endpoint'))]); $out(['ok' => true]); }
    if ($a === 'test') {
        $s = one("SELECT * FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?", [hash('sha256', (string) post('endpoint')), $U['id']]);
        if (!$s) $out(['ok' => false, 'error' => 'Turn it on for this browser first.'], 400);
        $code = web_push_send($s);
        $out($code >= 200 && $code < 300 ? ['ok' => true] : ['ok' => false, 'error' => 'The browser\'s push service said ' . $code . '.']);
    }
    if ($a === 'settings') {
        need('reminders.send');
        $t = (string) post('brief_time');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $out(['ok' => false, 'error' => 'Pick a time.'], 400);
        save_setting('brief_time', $t);
        save_setting('supplier_due_days', (string) max(1, min(365, (int) post('supplier_due_days'))));
        $out(['ok' => true]);
    }
} catch (Throwable $e) { error_log('push: ' . $e->getMessage()); $out(['ok' => false, 'error' => $e->getMessage()], 500); }
$out(['ok' => false, 'error' => 'Unknown action'], 400);
