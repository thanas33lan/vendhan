<?php
/**
 * GSTIN search: legal name, trade name, address, state and status from the GST records (supplier form).
 * Source: Cashfree Verification API, POST {base}/gstin with x-client-id / x-client-secret (keys in config/local.php,
 * see local.sample.php). Each search is charged by Cashfree, so it runs only when someone presses Search.
 * The GST portal itself blocks requests from servers (bot shield), so it cannot be used directly.
 */

/** Is the GSTIN search set up (keys in config/local.php)? */
function gstin_lookup_ready(): bool
{
    return CASHFREE_CLIENT_ID !== '' && CASHFREE_CLIENT_SECRET !== '';
}

/** Does $g look like a real GSTIN: 15 characters, valid state code, PAN pattern and the check character right? */
function gstin_valid(string $g): bool
{
    $g = strtoupper(trim($g));
    if (!preg_match('/^(\d{2})[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $g, $m)) return false;
    if ((int) $m[1] < 1 || (int) $m[1] > 99) return false;
    $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $p = strpos($chars, $g[$i]) * ($i % 2 ? 2 : 1);
        $sum += intdiv($p, 36) + $p % 36;
    }
    return $g[14] === $chars[(36 - $sum % 36) % 36];
}

/**
 * Look up a GSTIN. Returns ['ok' => true, 'legal_name', 'trade_name', 'address', 'state_code', 'state', 'status',
 * 'registered_on', 'type'] or ['ok' => false, 'error' => message for the shop].
 */
function gstin_lookup(string $gstin): array
{
    $gstin = strtoupper(trim($gstin));
    if (!gstin_valid($gstin)) return ['ok' => false, 'error' => 'This is not a valid GSTIN — check the 15 characters.'];
    if (!gstin_lookup_ready()) return ['ok' => false, 'error' => 'GST search is not set up on this website yet. Fill the details by hand.', 'setup' => true];
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'GST search needs PHP curl on the server.'];

    $base = CASHFREE_ENV === 'sandbox' ? 'https://sandbox.cashfree.com/verification' : 'https://api.cashfree.com/verification';
    $head = ['Content-Type: application/json', 'Accept: application/json',
             'x-client-id: ' . CASHFREE_CLIENT_ID, 'x-client-secret: ' . CASHFREE_CLIENT_SECRET];
    if (($sig = gstin_cf_signature()) !== '') $head[] = 'x-cf-signature: ' . $sig;
    $c = curl_init($base . '/gstin');
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['GSTIN' => $gstin]),
        CURLOPT_HTTPHEADER => $head, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]);   // IPv4 only: Cashfree whitelists the server's IPv4 address
    $body = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $cerr = curl_error($c);
    curl_close($c);
    if ($body === false || $code === 0) return ['ok' => false, 'error' => 'Could not reach the GST search service' . ($cerr ? ' (' . $cerr . ')' : '') . '. Try again.'];
    $j = json_decode((string) $body, true);
    if (!is_array($j)) return ['ok' => false, 'error' => 'The GST search service gave an unreadable answer (HTTP ' . $code . ').'];

    if ($code !== 200) {
        $msg = (string) ($j['message'] ?? 'error');
        error_log('gstin_lookup: HTTP ' . $code . ' ' . ($j['code'] ?? '') . ' ' . $msg);
        $err = match (true) {
            $code === 401, $code === 403 => 'GST search refused the website\'s keys (' . $msg . '). The software provider needs to check the Cashfree keys / IP whitelist.',
            $code === 422 => 'GST search balance is used up — the software provider needs to top it up.',
            $code === 429 => 'Too many GST searches just now — wait a minute and try again.',
            $code === 400 => 'GST search: ' . $msg,
            default => 'GST search failed (' . $msg . '). Try again, or fill the details by hand.',
        };
        return ['ok' => false, 'error' => $err];
    }
    if (empty($j['valid']) || empty($j['legal_name_of_business'])) {
        return ['ok' => false, 'error' => 'No business found for GSTIN ' . $gstin . ($j['message'] ?? '' ? ' (' . $j['message'] . ')' : '') . '.'];
    }

    require_once __DIR__ . '/invoice_pdf.php';   // GST_STATES
    $sc = substr($gstin, 0, 2);
    $legal = gstin_tidy((string) $j['legal_name_of_business']);
    $trade = gstin_tidy((string) ($j['trade_name_of_business'] ?? ''));
    return ['ok' => true, 'gstin' => $gstin,
        'legal_name' => $legal, 'trade_name' => $trade !== '' ? $trade : $legal,
        'address' => gstin_address($j), 'state_code' => $sc, 'state' => GST_STATES[$sc] ?? (string) ($j['principal_place_split_address']['state'] ?? ''),
        'status' => (string) ($j['gst_in_status'] ?? ''), 'registered_on' => (string) ($j['date_of_registration'] ?? ''),
        'type' => trim(($j['constitution_of_business'] ?? '') . ' · ' . ($j['taxpayer_type'] ?? ''), ' ·')];
}

/** One-line spacing, no stray spaces around commas. */
function gstin_tidy(string $s): string
{
    return trim(preg_replace(['/\s+/', '/\s+,/', '/,{2,}/'], [' ', ',', ','], $s), " ,");
}

/** The principal place of business as a postal address (from the split parts when they are there). */
function gstin_address(array $j): string
{
    $a = $j['principal_place_split_address'] ?? null;
    if (is_array($a) && array_filter($a, fn($v) => is_string($v) && trim($v) !== '')) {
        $clean = fn($k) => trim((string) ($a[$k] ?? ''));
        $line1 = array_filter([$clean('flat_number'), $clean('building_number'), $clean('building_name')], 'strlen');
        $line2 = array_filter([$clean('street'), $clean('location')], 'strlen');
        $city  = $clean('city') !== '' ? $clean('city') : $clean('district');
        $line3 = array_filter([$city, $clean('district') !== $city ? $clean('district') : '', $clean('state')], 'strlen');
        $parts = array_filter([implode(', ', $line1), implode(', ', $line2), implode(', ', $line3) . ($clean('pincode') !== '' ? ' - ' . $clean('pincode') : '')], 'strlen');
        $s = gstin_tidy(implode(', ', $parts));
        if ($s !== '') return mb_substr($s, 0, 400);
    }
    return mb_substr(gstin_tidy((string) ($j['principal_place_address'] ?? '')), 0, 400);
}

/** x-cf-signature (only when 2FA public key is on): RSA-OAEP of "clientId.unixTime" with Cashfree's public key, base64. */
function gstin_cf_signature(): string
{
    if (CASHFREE_PUBLIC_KEY === '' || !is_readable(CASHFREE_PUBLIC_KEY)) return '';
    $key = openssl_pkey_get_public((string) file_get_contents(CASHFREE_PUBLIC_KEY));
    if (!$key || !openssl_public_encrypt(CASHFREE_CLIENT_ID . '.' . time(), $enc, $key, OPENSSL_PKCS1_OAEP_PADDING)) return '';
    return base64_encode($enc);
}
