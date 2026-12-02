<?php
// Called by the browser's service worker (admin/push-sw.js) when the morning push arrives: POST {endpoint} (JSON).
// No login cookie is needed (the session is long gone by morning): the subscription's endpoint is the secret that
// says whose brief to give. Out: {title, lines[], url, icon}.
define('MOBILE_API', true);          // no session cookie here
define('LICENCE_NO_GUARD', true);    // answered as JSON below
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/web_push.php';
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
$origin = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
$base = $origin . BASE_URL;
$icon = $origin . (company_logo_url() ?: url('assets/img/logo-default.png'));
$generic = ['title' => company_name(), 'lines' => ['Open to see today\'s reminders.'], 'url' => $base . 'admin/reminders/index.php?tab=todo', 'icon' => $icon];
$j = json_decode((string) file_get_contents('php://input'), true);
$ep = is_array($j) ? (string) ($j['endpoint'] ?? '') : '';
$s = $ep !== '' && web_push_ready() ? one("SELECT s.user_id FROM push_subscriptions s JOIN users u ON u.id = s.user_id AND u.active = 1 WHERE s.endpoint_hash = ?", [hash('sha256', $ep)]) : null;
if (!$s || licence_state()['locked']) exit(json_encode($generic));
$_SESSION = ['uid' => (int) $s['user_id'], 'db' => session_db_key()];
$b = daily_brief();
exit(json_encode(['title' => $b['title'], 'lines' => $b['empty'] ? ['Nothing due today 🎉'] : $b['body']] + $generic, JSON_UNESCAPED_UNICODE));
