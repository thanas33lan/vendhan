<?php
/**
 * Phone notifications through Firebase Cloud Messaging (HTTP v1), app 1.28+.
 *
 * The service-account key (a JSON file from the Firebase console → Project settings → Service accounts) stays on the
 * server, outside the website folder: FIREBASE_SA_FILE in config/local.php. It is never in git.
 * Without it nothing breaks: messages still arrive in the app (it checks every 30 s while open) and on the website.
 *
 * Every message is sent as DATA only, so the app itself shows the notification and a tap opens the app on that
 * message (PushService.java): {type, title, body, open, base}.
 */

/** Is Firebase set up on this copy? */
function fcm_ready(): bool
{
    return defined('FIREBASE_SA_FILE') && is_readable((string) FIREBASE_SA_FILE);
}

/** The service account (project_id, client_email, private_key), or null. */
function fcm_account(): ?array
{
    static $sa = false;
    if ($sa === false) {
        $sa = null;
        if (fcm_ready()) {
            $j = json_decode((string) file_get_contents((string) FIREBASE_SA_FILE), true);
            if (is_array($j) && !empty($j['project_id']) && !empty($j['client_email']) && !empty($j['private_key'])) $sa = $j;
        }
    }
    return $sa;
}

function fcm_b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** A Google access token for sending (kept ~55 minutes in the settings table), or null. */
function fcm_access_token(): ?string
{
    $sa = fcm_account();
    if (!$sa) return null;
    $cached = json_decode((string) setting('fcm_access', ''), true);
    if (is_array($cached) && ($cached['exp'] ?? 0) > time() + 60 && ($cached['who'] ?? '') === $sa['client_email']) return (string) $cached['tok'];
    $now = time();
    $head = fcm_b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claim = fcm_b64url(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                                      'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600]));
    $key = openssl_pkey_get_private((string) $sa['private_key']);
    if (!$key || !openssl_sign("$head.$claim", $sig, $key, OPENSSL_ALGO_SHA256)) { error_log('fcm: could not sign with the service-account key'); return null; }
    [$code, $body] = fcm_http('https://oauth2.googleapis.com/token', http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => "$head.$claim." . fcm_b64url($sig)]), ['Content-Type: application/x-www-form-urlencoded']);
    $r = json_decode($body, true);
    if ($code !== 200 || empty($r['access_token'])) { error_log('fcm: token refused (' . $code . ') ' . substr($body, 0, 200)); return null; }
    save_setting('fcm_access', json_encode(['tok' => $r['access_token'], 'exp' => $now + (int) ($r['expires_in'] ?? 3600) - 300, 'who' => $sa['client_email']]));
    return (string) $r['access_token'];
}

/** [status code, body] */
function fcm_http(string $url, string $body, array $headers, int $timeout = 10): array
{
    if (!function_exists('curl_init')) return [0, ''];
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                           CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5]);
    $out = (string) curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $out];
}

/**
 * Send one data message to one phone. Returns 'ok', 'gone' (the app was removed / signed out: forget the address)
 * or 'error'. $data values must be strings.
 */
function fcm_send(string $deviceToken, array $data): string
{
    $sa = fcm_account();
    $tok = $sa ? fcm_access_token() : null;
    if (!$tok || $deviceToken === '') return 'error';
    $msg = ['message' => ['token' => $deviceToken, 'data' => array_map('strval', $data),
                          'android' => ['priority' => 'high', 'ttl' => '604800s']]];   // keep up to a week for a phone that is off
    [$code, $body] = fcm_http('https://fcm.googleapis.com/v1/projects/' . rawurlencode((string) $sa['project_id']) . '/messages:send',
                              json_encode($msg, JSON_UNESCAPED_UNICODE), ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]);
    if ($code === 200) return 'ok';
    if ($code === 404 || ($code === 400 && str_contains($body, 'INVALID_ARGUMENT') && str_contains($body, 'token'))) return 'gone';
    if ($code === 401) save_setting('fcm_access', '');   // token expired early: make a new one next time
    error_log('fcm: send failed (' . $code . ') ' . substr($body, 0, 200));
    return 'error';
}
