<?php
/**
 * Morning notification in the browser: at the shop's time (Reminders → Cheques & To-dos → Morning notification,
 * setting brief_time, default 09:00) sends one push to every browser that turned it on (includes/web_push.php).
 * Runs from cron every 15 minutes; sends once a day (setting brief_last_sent). Nothing to report = nothing sent.
 * (The Android app needs none of this: it asks for its brief by itself.)
 *
 *   php tools/morning_brief.php            send if it is time and not sent today
 *   php tools/morning_brief.php --force    send now (test)
 *
 * Cron (crontab -e, or hPanel → Advanced → Cron Jobs on shared hosting), every 15 minutes:
 *   minutes: 0,15,30,45  hours / days / months / weekdays: every   command: /usr/bin/php /var/www/vendhan/tools/morning_brief.php
 * Several sites on one server: tools/morning_all.sh runs this for each site folder (one cron line for all).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('LICENCE_NO_GUARD', true);
$_SERVER['DOCUMENT_ROOT'] ??= dirname(__DIR__, 2);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/web_push.php';

$force = in_array('--force', $argv, true);
$say = fn(string $m) => print('[' . date('Y-m-d H:i:s') . '] ' . company_name() . ': ' . $m . "\n");
if (!web_push_ready() || !function_exists('curl_init')) exit(0);
if (!$force && (date('H:i') < brief_time() || setting('brief_last_sent', '') === today())) exit(0);
if (licence_state()['locked']) exit(0);
$subs = all("SELECT * FROM push_subscriptions WHERE fails < 20");
if (!$subs) { save_setting('brief_last_sent', today()); exit(0); }

// anything to report at all? (looked at as the owner; each browser then gets its own user's brief)
$owner = (int) scalar("SELECT id FROM users WHERE active = 1 AND role = 'admin' ORDER BY id LIMIT 1") ?: (int) $subs[0]['user_id'];
$_SESSION = ['uid' => $owner, 'db' => session_db_key()];
$b = daily_brief();
save_setting('brief_last_sent', today());
if ($b['empty'] && !$force) { $say('nothing to report'); exit(0); }
$sent = 0;
foreach ($subs as $s) {
    try { $code = web_push_send($s); if ($code >= 200 && $code < 300) $sent++; else $say("push $code for subscription {$s['id']}"); }
    catch (Throwable $e) { $say('push failed: ' . $e->getMessage()); }
}
$say("sent to $sent of " . count($subs) . ' browser(s)');
