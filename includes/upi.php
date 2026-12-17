<?php
/**
 * UPI "scan & pay" QR for bills (GPay, PhonePe, Paytm, BHIM … all read the same upi://pay link).
 * Settings: upi_id (e.g. shopname@okaxis), upi_name (payee name shown in the app; defaults to the company name).
 * The QR carries the amount and bill number, so the customer only taps Pay.
 */

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

require_once APP_ROOT . '/vendor/autoload.php';

const UPI_ID_PATTERN = '/^[A-Za-z0-9._-]{2,256}@[A-Za-z][A-Za-z0-9]{1,63}$/';
const PAYQR_FILE = UPLOADS_REL . '/payqr.png';   // uploaded payment QR (from GPay / bank), always stored as PNG

/** Absolute path of the uploaded payment QR image, or null. */
function payqr_abs(): ?string
{
    $rel = (string) setting('company_payqr', '');
    return $rel !== '' && is_file(APP_ROOT . '/' . $rel) ? APP_ROOT . '/' . $rel : null;
}

function payqr_url(): ?string
{
    $abs = payqr_abs();
    return $abs ? url((string) setting('company_payqr')) . '?v=' . filemtime($abs) : null;
}

/**
 * Save an uploaded image file as a clean PNG (re-encoded with GD: strips anything that is not the picture),
 * scaled down to at most $maxPx on the long side. Returns null on success, or an error message.
 */
function save_upload_as_png(array $up, string $destRel, int $maxPx = 1000): ?string
{
    if (!is_uploaded_file($up['tmp_name'] ?? '') || ($up['error'] ?? 1) !== UPLOAD_ERR_OK) return 'upload failed (code ' . (int) ($up['error'] ?? 0) . ')';
    if ($up['size'] > 5 * 1024 * 1024) return 'file is over 5 MB';
    $info = @getimagesize($up['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return 'use a PNG, JPG, WEBP or GIF image';
    $src = @imagecreatefromstring(file_get_contents($up['tmp_name']));
    if (!$src) return 'that file is not a readable image';
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $tmp = APP_ROOT . '/' . $destRel . '.tmp';
    if (!@imagepng($dst, $tmp, 6) || !@rename($tmp, APP_ROOT . '/' . $destRel)) { @unlink($tmp); return 'could not write the file (is assets/uploads writable?)'; }
    @chmod(APP_ROOT . '/' . $destRel, 0644);
    return null;
}

function upi_id(): string
{
    $id = trim((string) setting('upi_id', ''));
    return preg_match(UPI_ID_PATTERN, $id) ? $id : '';
}

function upi_payee_name(): string
{
    return trim((string) setting('upi_name', '')) ?: company_name();
}

/**
 * App 1.62: the upi://pay link inside the uploaded QR picture ('' = no picture, not readable, a signed QR, or one that already
 * carries an amount). The QR is read once per picture; the result is kept in the setting payqr_uri as "<file time>|<link>".
 */
function payqr_uri(): string
{
    $abs = payqr_abs();
    if (!$abs) return '';
    $key = filemtime($abs) . '-' . filesize($abs) . '|';
    $was = (string) setting('payqr_uri', '');
    if (str_starts_with($was, $key)) return substr($was, strlen($key));
    $uri = '';
    try {
        $t = trim((string) (new QRCode(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromFile($abs)->data);
        if (preg_match('~^upi://pay/?\?(.+)$~i', $t, $m) && strlen($t) < 900) {
            parse_str($m[1], $p);
            $p = array_change_key_case($p);
            if (preg_match(UPI_ID_PATTERN, (string) ($p['pa'] ?? '')) && empty($p['sign']) && (float) ($p['am'] ?? 0) <= 0) $uri = $t;
        }
    } catch (Throwable $e) { /* not readable: the picture is used as it is */ }
    save_setting('payqr_uri', $key . $uri);
    return $uri;
}

/** The UPI ID money goes to: the one in the uploaded QR, else the one typed in Settings ('' = none). */
function upi_pay_id(): string
{
    if ($u = payqr_uri()) { parse_str(substr($u, strpos($u, '?') + 1), $p); return (string) (array_change_key_case($p)['pa'] ?? ''); }
    return upi_id();
}

/** Bills and reminders print the uploaded picture itself (the customer types the amount) instead of the same QR with the amount in it. */
function payqr_as_picture(): bool
{
    return payqr_abs() !== null && (payqr_uri() === '' || setting('payqr_amount', '1') === '0');
}

/** upi://pay link for an amount (0 = customer types the amount) with a short note, e.g. the bill number. */
function upi_pay_uri(float $amount, string $note = '', string $vpa = ''): string
{
    if ($vpa !== '' && strcasecmp($vpa, upi_pay_id()) !== 0) $q = 'pa=' . $vpa . '&pn=' . rawurlencode(mb_substr(upi_payee_name(), 0, 50));   // another saved UPI ID
    elseif ($u = payqr_uri()) {   // the shop's own QR, with the amount and the note added
        $keep = array_filter(explode('&', substr($u, strpos($u, '?') + 1)), fn($x) => $x !== '' && !preg_match('/^(am|cu|tn|mam)=/i', $x));
        $q = implode('&', $keep);
    } else $q = 'pa=' . upi_id() . '&pn=' . rawurlencode(mb_substr(upi_payee_name(), 0, 50));
    if ($amount > 0) $q .= '&am=' . number_format($amount, 2, '.', '');
    $q .= '&cu=INR';
    if ($note !== '') $q .= '&tn=' . rawurlencode(mb_substr($note, 0, 60));
    return 'upi://pay?' . $q;
}

/** PNG QR code as a data: URI (works in <img> and in dompdf). */
function qr_png_data_uri(string $data, int $scale = 8): string
{
    $opt = new QROptions([
        'outputType'    => QROutputInterface::GDIMAGE_PNG,
        'eccLevel'      => EccLevel::M,
        'scale'         => $scale,
        'quietzoneSize' => 2,
        'outputBase64'  => true,
    ]);
    return (new QRCode($opt))->render($data);
}

/**
 * Print this bill / receipt without the pay QR — the "QR" switch on the bill page (pdf.php?noqr=1). Pass true / false
 * to set it for the rest of the request; no argument just reads it.
 */
function upi_qr_hidden(?bool $set = null): bool
{
    static $hidden = false;
    if ($set !== null) $hidden = $set;
    return $hidden;
}

/**
 * Everything a bill needs to print its pay QR, or null when there is no QR to show or nothing is due.
 * The uploaded QR (Settings) with the amount due and bill number added; the picture itself when it cannot be read or the
 * switch is off (the customer then types the amount). Without a picture the QR is made from the UPI ID.
 * ['qr' => data URI, 'amount' => due, 'upi' => id or '', 'name' => payee, 'uri' => upi link or null, 'uploaded' => bool]
 */
function invoice_upi_qr(array $inv): ?array
{
    if (upi_qr_hidden()) return null;
    $img = payqr_abs();
    if (!$img && upi_id() === '') return null;
    if ($img && !payqr_as_picture()) $img = null;
    require_once __DIR__ . '/credit_notes.php';
    $due = round((float) $inv['total'] - invoice_paid_total((int) $inv['id']) - invoice_credited((int) $inv['id']), 2);
    if ($due <= 0.009) return null;
    if ($img) {
        return ['qr' => 'data:image/png;base64,' . base64_encode(file_get_contents($img)), 'amount' => $due,
                'upi' => upi_pay_id(), 'name' => upi_payee_name(), 'uri' => null, 'uploaded' => true];
    }
    $uri = upi_pay_uri($due, 'Bill ' . $inv['invoice_no']);
    return ['qr' => qr_png_data_uri($uri), 'amount' => $due, 'upi' => upi_pay_id(), 'name' => upi_payee_name(), 'uri' => $uri, 'uploaded' => false];
}

/**
 * Pay QR for a customer's balance due (due reminder picture / app): with the amount filled in, or the uploaded picture itself
 * (see invoice_upi_qr). Null when nothing is due or no UPI is set.
 * ['qr' => data URI, 'amount' => due, 'upi' => id or '', 'name' => payee, 'uploaded' => bool]
 */
function customer_due_upi_qr(float $due, string $note = ''): ?array
{
    $due = round($due, 2);
    if ($due <= 0.5) return null;
    $img = payqr_as_picture() ? payqr_abs() : null;
    if ($img) return ['qr' => 'data:image/png;base64,' . base64_encode((string) file_get_contents($img)), 'amount' => $due, 'upi' => upi_pay_id(), 'name' => upi_payee_name(), 'uploaded' => true];
    if (upi_pay_id() === '') return null;
    return ['qr' => qr_png_data_uri(upi_pay_uri($due, $note), 6), 'amount' => $due, 'upi' => upi_pay_id(), 'name' => upi_payee_name(), 'uploaded' => false];
}

/** App 1.62: a QR for any amount, shown to a customer who pays now — {uri, qr, vpa, payee, amount} or null (no UPI ID, bad amount). */
function upi_collect_qr(float $amount, string $note = '', string $vpa = ''): ?array
{
    $amount = round($amount, 2);
    if ($amount < 1 || $amount > 9999999 || upi_pay_id() === '') return null;
    if ($vpa !== '' && !in_array(strtolower($vpa), array_map('strtolower', upi_ids()), true)) return null;   // only the shop's own IDs
    $uri = upi_pay_uri($amount, $note, $vpa);
    return ['uri' => $uri, 'qr' => qr_png_data_uri($uri, 8), 'vpa' => $vpa !== '' ? $vpa : upi_pay_id(), 'payee' => upi_payee_name(), 'amount' => $amount];
}

/** The shop's UPI IDs: the main one first, then the others of Settings (setting upi_ids, one per line). A QR can ask for any of these. */
function upi_ids(): array
{
    $out = [];
    foreach (array_merge([upi_pay_id()], preg_split('/[\s,;]+/', (string) setting('upi_ids', ''))) as $v)
        if ($v !== '' && preg_match(UPI_ID_PATTERN, $v) && !isset($out[strtolower($v)])) $out[strtolower($v)] = $v;
    return array_values($out);
}

/** Save the other UPI IDs; returns the ones that do not look right. Admins only (the caller checks settings.company). */
function upi_ids_save(string $text): array
{
    $ok = $bad = [];
    foreach (preg_split('/[\s,;]+/', trim($text)) as $v) if ($v !== '') { if (preg_match(UPI_ID_PATTERN, $v)) $ok[strtolower($v)] = $v; else $bad[] = $v; }
    save_setting('upi_ids', implode("\n", array_slice($ok, 0, 10)));
    return $bad;
}
