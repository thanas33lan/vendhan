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
 * Many companies on one copy (MULTI_COMPANY, billora): runs for every active company, each with its own time, users,
 * browsers and push keys. --company=<code> (or BILLORA_COMPANY) runs one company only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('LICENCE_NO_GUARD', true);
$_SERVER['DOCUMENT_ROOT'] ??= dirname(__DIR__, 2);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/web_push.php';

$force = in_array('--force', $argv, true);
if (!function_exists('curl_init')) exit(0);

/** One shop (or the company chosen with tenant_use): send its brief if it is time. */
function morning_brief_run(bool $force): void
{
    $say = fn(string $m) => print('[' . date('Y-m-d H:i:s') . '] ' . (tenant() !== '' ? tenant() . ' · ' : '') . company_name() . ': ' . $m . "\n");
    if (!web_push_ready()) return;
    if (!$force && (date('H:i') < brief_time() || setting('brief_last_sent', '') === today())) return;
    if (licence_state(true)['locked']) return;
    $subs = all("SELECT * FROM push_subscriptions WHERE fails < 20");
    if (!$subs) { save_setting('brief_last_sent', today()); return; }

    // anything to report at all? (looked at as the owner; each browser then gets its own user's brief)
    $owner = (int) scalar("SELECT id FROM users WHERE active = 1 AND role = 'admin' ORDER BY id LIMIT 1") ?: (int) $subs[0]['user_id'];
    $_SESSION = ['uid' => $owner, 'db' => session_db_key()];
    auth_reset();
    $b = daily_brief();
    save_setting('brief_last_sent', today());
    if ($b['empty'] && !$force) { $say('nothing to report'); return; }
    $sent = 0;
    foreach ($subs as $s) {
        try { $code = web_push_send($s); if ($code >= 200 && $code < 300) $sent++; else $say("push $code for subscription {$s['id']}"); }
        catch (Throwable $e) { $say('push failed: ' . $e->getMessage()); }
    }
    $say("sent to $sent of " . count($subs) . ' browser(s)');
}

if (multi_company() && tenant() === '') {
    try { $codes = array_column(all("SELECT code FROM companies WHERE status = 'active' ORDER BY id"), 'code'); }
    catch (PDOException $e) { $codes = []; }   // no company registered yet
    foreach ($codes as $code) {
        try { tenant_use($code); morning_brief_run($force); }
        catch (Throwable $e) { echo '[' . date('Y-m-d H:i:s') . "] $code: " . $e->getMessage() . "\n"; }
    }
    tenant('');
} else {
    morning_brief_run($force);
}
