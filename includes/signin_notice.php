<?php
/**
 * "New sign-in" email: sent when a login is used on a phone or computer it was not used on before.
 * Known devices per login: settings key signin_dev_<user id>, a JSON list of hashes (the last 20).
 *   website  a random number in a cookie of this browser
 *   app      the phone's model (the app sends its browser line; version numbers change, the model does not)
 * The first device ever seen for a login is only remembered. Nothing here may ever stop a sign-in. Sent only with a real
 * mail server (MAIL_SMTP_HOST), after the person already has the next page.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/mail_design.php';

const SIGNIN_COOKIE = 'bdev';

/** Remembers the device; true when the login was used before, but never on this one. $known: other devices it has already. */
function signin_is_new(int $uid, string $device, array $known = []): bool
{
    $k = 'signin_dev_' . $uid;
    $hash = fn(string $d) => substr(hash('sha256', $d), 0, 24);
    $list = json_decode((string) setting($k, ''), true);
    $list = is_array($list) ? $list : array_values(array_unique(array_map($hash, $known)));
    $h = $hash($device);
    $new = $list && !in_array($h, $list, true);
    $list = array_values(array_diff($list, [$h])); $list[] = $h;   // the last used one is at the end
    save_setting($k, json_encode(array_slice($list, -20)));
    return $new;
}

/** The phone's model from the app's browser line: "… (Linux; Android 14; SM-A155F Build/…; wv) …" → "SM-A155F". */
function signin_phone_model(string $ua): string
{
    if (preg_match('/Android[^;)]*;\s*([^;)]+?)(?:\s+Build\b[^;)]*)?\s*(?:[;)]|$)/i', $ua, $m)) return $m[1];
    return preg_match('/Android/i', $ua) ? 'Android phone' : 'Phone';
}

function signin_browser_name(string $ua): string
{
    $b = match (true) { str_contains($ua, 'Edg') => 'Edge', (bool) preg_match('/OPR|Opera/', $ua) => 'Opera', str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
        (bool) preg_match('/Firefox|FxiOS/', $ua) => 'Firefox', (bool) preg_match('/Chrome|CriOS/', $ua) => 'Chrome', str_contains($ua, 'Safari') => 'Safari', default => 'A browser' };
    $o = match (true) { str_contains($ua, 'Android') => 'an Android phone', (bool) preg_match('/iPhone|iPad/', $ua) => 'an iPhone or iPad', str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'Mac OS') => 'Mac', str_contains($ua, 'Linux') => 'Linux', default => '' };
    return $b . ($o !== '' ? " on $o" : '');
}

function signin_note_web(?array $u): void
{
    if (!$u) return;
    try {
        $id = (string) ($_COOKIE[SIGNIN_COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $id)) $id = bin2hex(random_bytes(16));
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        setcookie(SIGNIN_COOKIE, $id, ['expires' => time() + 400 * 86400, 'path' => BASE_URL, 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
        if (signin_is_new((int) $u['id'], 'web:' . $id)) signin_mail_later($u, signin_browser_name((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
    } catch (Throwable $e) { error_log('signin_note: ' . $e->getMessage()); }
}

function signin_note_app(array $u, string $ua): void
{
    try {
        $model = signin_phone_model($ua);
        $known = array_map(fn($t) => 'app:' . signin_phone_model((string) $t['device']), all("SELECT DISTINCT device FROM mobile_tokens WHERE user_id = ?", [$u['id']]));
        if (signin_is_new((int) $u['id'], 'app:' . $model, $known)) signin_mail_later($u, 'Billora app on ' . $model);
    } catch (Throwable $e) { error_log('signin_note: ' . $e->getMessage()); }
}

function signin_mail_ready(array $u): bool
{
    return filter_var($u['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false
        && ((defined('MAIL_SMTP_HOST') && MAIL_SMTP_HOST !== '') || (defined('MAIL_LOG_FILE') && MAIL_LOG_FILE !== ''));
}

function signin_mail_later(array $u, string $device): void
{
    if (!signin_mail_ready($u)) return;
    $when = date('d M Y, h:i A');
    mail_after_answer(fn() => signin_mail($u['email'], $u['name'], company_name(), $when, $device));
}

/** Sends after the person already has the page or the app's answer (a mail server can take seconds). */
function mail_after_answer(callable $send): void
{
    register_shutdown_function(function () use ($send) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        while (ob_get_level()) ob_end_flush();
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $f) if (function_exists($f)) { $f(); break; }
        try { $send(); } catch (Throwable $e) { error_log('mail_after_answer: ' . $e->getMessage()); }
    });
}

function signin_mail(string $email, string $name, string $company, string $when, string $device): bool
{
    $app = APP_NAME;
    $why = "You get this email because this address belongs to a login of $company on $app.";
    $steps = ['Change the password' => 'Press "Forgot password?" on the sign-in page. Choose one you use nowhere else.', 'Tell us' => 'Write to ' . VENDOR_EMAIL . ' or call ' . VENDOR_PHONE . '.'];
    $intro = "Your login was used to sign in to $company on a phone or computer we have not seen before.";
    return send_mail($email, "New sign-in to $company",
        "Hello $name,\n\n$intro\n\nTime: $when\nDevice: $device\n\nIf it was you, there is nothing to do.\n\n" . mail_steps_text('If it was not you', $steps) . "\n" . mail_foot_text($why),
        mail_page('New sign-in', "Your login was used on a new device: $device.", mail_p("Hello $name,") . mail_p("$intro If it was you, there is nothing to do.")
            . mail_facts(['Shop' => $company, 'Time' => $when, 'Device' => $device]) . mail_steps('If it was not you', $steps), $why));
}
