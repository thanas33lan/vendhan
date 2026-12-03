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

/** upi://pay link for an amount (0 = customer types the amount) with a short note, e.g. the bill number. */
function upi_pay_uri(float $amount, string $note = ''): string
{
    $q = 'pa=' . upi_id() . '&pn=' . rawurlencode(mb_substr(upi_payee_name(), 0, 50));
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
 * An uploaded QR image (Settings) is used first — the customer then types the amount. Otherwise, with a UPI ID set,
 * a QR is generated with the amount due and bill number filled in.
 * ['qr' => data URI, 'amount' => due, 'upi' => id or '', 'name' => payee, 'uri' => upi link or null, 'uploaded' => bool]
 */
function invoice_upi_qr(array $inv): ?array
{
    if (upi_qr_hidden()) return null;
    $img = payqr_abs();
    if (!$img && upi_id() === '') return null;
    require_once __DIR__ . '/credit_notes.php';
    $due = round((float) $inv['total'] - invoice_paid_total((int) $inv['id']) - invoice_credited((int) $inv['id']), 2);
    if ($due <= 0.009) return null;
    if ($img) {
        return ['qr' => 'data:image/png;base64,' . base64_encode(file_get_contents($img)), 'amount' => $due,
                'upi' => upi_id(), 'name' => upi_payee_name(), 'uri' => null, 'uploaded' => true];
    }
    $uri = upi_pay_uri($due, 'Bill ' . $inv['invoice_no']);
    return ['qr' => qr_png_data_uri($uri), 'amount' => $due, 'upi' => upi_id(), 'name' => upi_payee_name(), 'uri' => $uri, 'uploaded' => false];
}

/**
 * Pay QR for a customer's balance due (due reminder picture / app): the uploaded QR image if there is one (customer
 * types the amount), else a QR with the amount filled in from the UPI ID. Null when nothing is due or no UPI is set.
 * ['qr' => data URI, 'amount' => due, 'upi' => id or '', 'name' => payee, 'uploaded' => bool]
 */
function customer_due_upi_qr(float $due, string $note = ''): ?array
{
    $due = round($due, 2);
    if ($due <= 0.5) return null;
    $img = payqr_abs();
    if ($img) return ['qr' => 'data:image/png;base64,' . base64_encode((string) file_get_contents($img)), 'amount' => $due, 'upi' => upi_id(), 'name' => upi_payee_name(), 'uploaded' => true];
    if (upi_id() === '') return null;
    return ['qr' => qr_png_data_uri(upi_pay_uri($due, $note), 6), 'amount' => $due, 'upi' => upi_id(), 'name' => upi_payee_name(), 'uploaded' => false];
}
