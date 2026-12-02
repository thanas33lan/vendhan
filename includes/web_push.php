<?php
/**
 * Web push for the morning notification in the browser (migration V043, table push_subscriptions).
 *
 * The push itself carries no data (no payload = no message encryption needed): it only wakes the browser's service
 * worker (admin/push-sw.js), which then asks admin/api/push.php?a=brief for the brief of the user who subscribed
 * (found by the subscription's secret endpoint address) and shows it. Pushes are signed with this copy's VAPID key
 * (ES256), made on first use and kept in the settings table (vapid_public, vapid_private).
 */
require_once __DIR__ . '/daily_brief.php';

/** Has the database got push_subscriptions (migration V043)? */
function web_push_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'push_subscriptions'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** [public key (base64url, 65-byte point), private key PEM] — made once per copy. */
function vapid_keys(): array
{
    $pub = (string) setting('vapid_public', ''); $pem = (string) setting('vapid_private', '');
    if ($pub !== '' && $pem !== '') return [$pub, $pem];
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k || !openssl_pkey_export($k, $pem)) throw new RuntimeException('Could not make the push key (OpenSSL).');
    $d = openssl_pkey_get_details($k)['ec'];
    $pub = b64url("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT));
    save_setting('vapid_private', $pem);
    save_setting('vapid_public', $pub);
    return [$pub, $pem];
}

/** ES256 signature: OpenSSL gives DER (SEQUENCE of r, s); JWT wants r‖s, 32 bytes each. */
function es256_sign(string $data, string $pem): string
{
    if (!openssl_sign($data, $der, $pem, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign the push.');
    $o = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);   // skip SEQUENCE header
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$o + 1]);
        $int = ltrim(substr($der, $o + 2, $len), "\0");
        $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
        $o += 2 + $len;
    }
    return $out;
}

/** Authorization header value for one push service (aud = its origin). */
function vapid_header(string $endpoint): string
{
    [$pub, $pem] = vapid_keys();
    $u = parse_url($endpoint);
    $sub = (string) setting('push_contact', '');
    if (!preg_match('~^(mailto:|https://)~', $sub)) $sub = 'https://codewemedia.com';
    $head = b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $body = b64url(json_encode(['aud' => $u['scheme'] . '://' . $u['host'], 'exp' => time() + 12 * 3600, 'sub' => $sub]));
    $jwt = "$head.$body." . b64url(es256_sign("$head.$body", $pem));
    return "vapid t=$jwt, k=$pub";
}

/** Sends an empty push. Returns the HTTP status (201 = sent; 404 / 410 = the browser unsubscribed — row removed). */
function web_push_send(array $sub): int
{
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: ' . vapid_header($sub['endpoint']), 'TTL: 43200', 'Urgency: normal', 'Content-Length: 0'],
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 404 || $code === 410) q("DELETE FROM push_subscriptions WHERE id = ?", [$sub['id']]);
    elseif ($code >= 200 && $code < 300) q("UPDATE push_subscriptions SET last_sent_at = NOW(), fails = 0 WHERE id = ?", [$sub['id']]);
    else q("UPDATE push_subscriptions SET fails = fails + 1 WHERE id = ?", [$sub['id']]);
    return $code;
}

/** Saves this browser's subscription for the user (same browser again = updated). */
function web_push_subscribe(int $userId, array $s, string $device): void
{
    $ep = (string) ($s['endpoint'] ?? '');
    if (!preg_match('~^https://[^\s]+$~', $ep) || strlen($ep) > 2000) throw new RuntimeException('This browser gave no push address.');
    $row = ['user_id' => $userId, 'endpoint' => $ep, 'p256dh' => mb_substr((string) ($s['keys']['p256dh'] ?? ''), 0, 200) ?: null,
            'auth' => mb_substr((string) ($s['keys']['auth'] ?? ''), 0, 100) ?: null, 'device' => mb_substr($device, 0, 150) ?: null, 'fails' => 0];
    $h = hash('sha256', $ep);
    $id = scalar("SELECT id FROM push_subscriptions WHERE endpoint_hash = ?", [$h]);
    if ($id) update('push_subscriptions', $row, 'id = :id', ['id' => $id]);
    else insert('push_subscriptions', $row + ['endpoint_hash' => $h]);
}

/** Time of the morning brief (setting brief_time, HH:MM, default 09:00). */
function brief_time(): string
{
    $t = (string) setting('brief_time', '09:00');
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : '09:00';
}
