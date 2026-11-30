<?php
/**
 * Photo-based purchase bill entry: private image storage, extraction through the
 * Claude API (image is sent to Anthropic), normalisation, supplier/item matching
 * and total checks. Nothing here writes purchases, items, suppliers or stock.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/purchase.php';

const BILL_MAX_BYTES  = 8 * 1024 * 1024;   // our own cap; PHP's upload_max_filesize may be lower
const BILL_MAX_SIDE   = 2400;              // px; larger photos are scaled down on save
const BILL_IMAGE_MIME = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
const BILL_PDF_MAX_PAGES = 10;            // a PDF bill (e.g. e-mailed e-invoice) is read whole; longer files are refused
const BILL_TOTAL_TOLERANCE = 1.00;         // ₹ difference allowed before a mismatch must be confirmed

class BillUploadError extends RuntimeException {}
class BillExtractError extends RuntimeException {}

function bill_storage_dir(): string
{
    return rtrim(BILL_STORAGE_DIR, '/');
}

/** Problems that stop the feature from working, as user-facing strings. */
function bill_scan_setup_problems(): array
{
    $p = [];
    $dir = bill_storage_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        $p[] = 'The private bill-photo folder ' . $dir . ' is missing or not writable by the web server.';
    }
    $root = realpath(APP_ROOT);
    $real = realpath($dir);
    $docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    foreach (array_filter([$root, $docRoot]) as $pub) {
        if ($real && str_starts_with($real . '/', rtrim($pub, '/') . '/')) {
            $p[] = 'The bill-photo folder is inside the public web folder; move it outside (see config/local.sample.php).';
            break;
        }
    }
    if (!extension_loaded('gd')) $p[] = 'PHP GD extension is not installed.';
    return $p;
}

function bill_ocr_configured(): bool
{
    return ANTHROPIC_API_KEY !== '';
}

/** Largest upload PHP will actually accept, in bytes. */
function bill_effective_max_bytes(): int
{
    $toBytes = function (string $v): int {
        $v = trim($v);
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    };
    return min(BILL_MAX_BYTES, $toBytes(ini_get('upload_max_filesize') ?: '2M'), $toBytes(ini_get('post_max_size') ?: '8M'));
}

/**
 * Validate an uploaded bill photo (or PDF) and store a re-encoded JPEG copy under a random name.
 * Never trusts the client file name or MIME type: content is sniffed and decoded.
 * A PDF is kept as uploaded next to the JPEG (same name, .pdf): the JPEG (all pages stacked) is shown on screen,
 * the PDF itself is what the bill reader gets. The hash is of the PDF then, so the same file twice is still caught.
 * Returns ['file' => name, 'sha256' => hash, 'pdf' => bool].
 */
function bill_store_upload(?array $up, bool $requireUploadedFile = true): array
{
    if (!$up || ($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new BillUploadError('Choose or take a photo of the bill first.');
    }
    $err = (int) ($up['error'] ?? UPLOAD_ERR_OK);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new BillUploadError('The photo is too large (limit ' . round(bill_effective_max_bytes() / 1048576, 1) . ' MB). Try again — the page shrinks photos automatically when JavaScript is on.');
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new BillUploadError('The upload did not complete (code ' . $err . '). Please try again.');
    }
    $tmp = (string) ($up['tmp_name'] ?? '');
    if ($requireUploadedFile ? !is_uploaded_file($tmp) : !is_file($tmp)) {
        throw new BillUploadError('The upload did not complete. Please try again.');
    }
    $size = filesize($tmp);
    if ($size === false || $size === 0) throw new BillUploadError('The uploaded file is empty.');
    if ($size > BILL_MAX_BYTES) throw new BillUploadError('The photo is larger than ' . (BILL_MAX_BYTES >> 20) . ' MB.');

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if ($mime === 'application/pdf') return bill_store_pdf($tmp);
    $info = @getimagesize($tmp);
    if (!isset(BILL_IMAGE_MIME[$mime]) || !$info || $info[2] !== BILL_IMAGE_MIME[$mime]) {
        throw new BillUploadError('That file is not a JPG, PNG or WEBP photo or a PDF. (iPhone HEIC photos: take the photo from this page, or set the camera to "Most Compatible".)');
    }
    [$w, $h] = $info;
    if ($w < 300 || $h < 300) throw new BillUploadError('The photo is too small to read (' . $w . '×' . $h . ' px). Take it closer, in good light.');
    if ($w * $h > 60_000_000) throw new BillUploadError('The photo has too many pixels to process.');

    $img = @imagecreatefromstring((string) file_get_contents($tmp));
    if (!$img) throw new BillUploadError('The photo could not be decoded. It may be damaged — please retake it.');

    // Respect camera rotation, then drop all metadata (location etc.) by re-encoding.
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmp);
        $rot = [3 => 180, 6 => -90, 8 => 90][(int) ($exif['Orientation'] ?? 1)] ?? 0;
        if ($rot) { $r = imagerotate($img, $rot, 0); if ($r) { imagedestroy($img); $img = $r; } }
    }
    $w = imagesx($img); $h = imagesy($img);
    $scale = min(1, BILL_MAX_SIDE / max($w, $h));
    if ($scale < 1) {
        $r = imagescale($img, (int) round($w * $scale), (int) round($h * $scale), IMG_BICUBIC);
        if ($r) { imagedestroy($img); $img = $r; }
    }

    $dir = bill_storage_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        imagedestroy($img);
        throw new BillUploadError('Bill photos cannot be stored yet: the private folder is not set up. Ask the administrator.');
    }
    $name = 'bill_' . date('Ymd') . '_' . bin2hex(random_bytes(16)) . '.jpg';
    $dest = $dir . '/' . $name;
    $ok = imagejpeg($img, $dest, 85);
    imagedestroy($img);
    if (!$ok) throw new BillUploadError('The photo could not be saved on the server.');
    @chmod($dest, 0640);
    return ['file' => $name, 'sha256' => hash_file('sha256', $dest), 'pdf' => false];
}

/** Store an uploaded PDF bill: the PDF as it is, plus a JPEG of its pages (stacked) for the screen. */
function bill_store_pdf(string $tmp): array
{
    $pdf = (string) file_get_contents($tmp);
    if (!str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-')) throw new BillUploadError('That PDF could not be opened. It may be damaged.');
    $pages = max(1, preg_match_all('#/Type\s*/Page(?!s)#', $pdf));
    if ($pages > BILL_PDF_MAX_PAGES) throw new BillUploadError('That PDF has ' . $pages . ' pages; up to ' . BILL_PDF_MAX_PAGES . ' can be read. Upload only the bill pages.');
    try {
        $png = pdf_to_png_bytes($pdf, 150);
    } catch (Throwable $e) {
        error_log('bill_scan: PDF render failed: ' . $e->getMessage());
        throw new BillUploadError('That PDF could not be turned into a picture on this server (it may be password-protected or damaged). Take a photo or screenshot of the bill instead.');
    }
    $img = @imagecreatefromstring($png);
    if (!$img) throw new BillUploadError('That PDF could not be turned into a picture. Take a photo or screenshot of the bill instead.');
    // keep pages readable on screen: limit the width, allow a tall stack of pages
    $w = imagesx($img); $h = imagesy($img);
    $scale = min(1, 1700 / $w, 16000 / $h);
    if ($scale < 1) {
        $r = imagescale($img, (int) round($w * $scale), (int) round($h * $scale), IMG_BICUBIC);
        if ($r) { imagedestroy($img); $img = $r; }
    }
    $dir = bill_storage_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        imagedestroy($img);
        throw new BillUploadError('Bill photos cannot be stored yet: the private folder is not set up. Ask the administrator.');
    }
    $stem = 'bill_' . date('Ymd') . '_' . bin2hex(random_bytes(16));
    $ok = imagejpeg($img, "$dir/$stem.jpg", 85);
    imagedestroy($img);
    if (!$ok || file_put_contents("$dir/$stem.pdf", $pdf) === false) {
        @unlink("$dir/$stem.jpg");
        throw new BillUploadError('The PDF could not be saved on the server.');
    }
    @chmod("$dir/$stem.jpg", 0640);
    @chmod("$dir/$stem.pdf", 0640);
    return ['file' => "$stem.jpg", 'sha256' => hash('sha256', $pdf), 'pdf' => true];
}

/** The original PDF kept beside a stored bill image (uploaded as a PDF), or null. */
function bill_pdf_path(string $file): ?string
{
    $jpg = bill_image_path($file);
    if (!$jpg) return null;
    $p = substr($jpg, 0, -4) . '.pdf';
    return is_file($p) ? $p : null;
}

/** Delete a stored bill image and its PDF (if any). */
function bill_delete_files(string $file): void
{
    if ($p = bill_pdf_path($file)) @unlink($p);
    if ($p = bill_image_path($file)) @unlink($p);
}

/** Absolute path of a stored bill image, refusing anything that is not one of our names. */
function bill_image_path(string $file): ?string
{
    if (!preg_match('/^bill_\d{8}_[a-f0-9]{32}\.jpg$/', $file)) return null;
    $p = bill_storage_dir() . '/' . $file;
    return is_file($p) ? $p : null;
}

/* ------------------------------------------------------------------ extraction */

function bill_extraction_schema(): array
{
    $str = ['type' => ['string', 'null']];
    $numN = ['type' => ['number', 'null']];
    $conf = ['type' => 'string', 'enum' => ['high', 'medium', 'low']];
    return [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['readable', 'problem', 'supplier', 'bill_no', 'bill_date', 'lines', 'subtotal',
            'cgst', 'sgst', 'igst', 'tax_total', 'other_charges', 'round_off', 'bill_total', 'confidence', 'notes'],
        'properties' => [
            'readable' => ['type' => 'boolean', 'description' => 'false if this is not a supplier bill/invoice or is too blurred/dark/cut off to read'],
            'problem'  => $str + ['description' => 'Short reason when readable is false, else null'],
            'supplier' => [
                'type' => 'object', 'additionalProperties' => false,
                'required' => ['name', 'gstin', 'phone', 'address'],
                'properties' => ['name' => $str, 'gstin' => $str, 'phone' => $str, 'address' => $str],
            ],
            'bill_no'   => $str,
            'bill_date' => $str + ['description' => 'YYYY-MM-DD. Indian bills write dates day-first (dd/mm/yyyy).'],
            'lines' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object', 'additionalProperties' => false,
                    'required' => ['part_number', 'description', 'hsn', 'qty', 'unit_rate', 'discount_percent',
                        'gst_rate', 'taxable_amount', 'line_total', 'confidence', 'note'],
                    'properties' => [
                        'part_number'      => $str,
                        'description'      => $str,
                        'hsn'              => $str,
                        'qty'              => $numN,
                        'unit_rate'        => $numN + ['description' => 'Rate per unit before discount and before GST'],
                        'discount_percent' => $numN,
                        'gst_rate'         => $numN + ['description' => 'Total GST % (CGST+SGST or IGST)'],
                        'taxable_amount'   => $numN + ['description' => 'Line value after discount, before GST'],
                        'line_total'       => $numN + ['description' => 'Line value including GST, only if printed'],
                        'confidence'       => $conf,
                        'note'             => $str,
                    ],
                ],
            ],
            'subtotal'      => $numN + ['description' => 'Total taxable value before GST'],
            'cgst'          => $numN, 'sgst' => $numN, 'igst' => $numN,
            'tax_total'     => $numN,
            'other_charges' => $numN + ['description' => 'Freight, packing etc. (not round-off)'],
            'round_off'     => $numN,
            'bill_total'    => $numN + ['description' => 'Grand total / net amount payable'],
            'confidence' => [
                'type' => 'object', 'additionalProperties' => false,
                'required' => ['supplier', 'bill_no', 'bill_date', 'totals'],
                'properties' => ['supplier' => $conf, 'bill_no' => $conf, 'bill_date' => $conf, 'totals' => $conf],
            ],
            'notes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Anything the person checking the bill should know'],
        ],
    ];
}

const BILL_EXTRACT_PROMPT = <<<TXT
This is a photo (or PDF) of a supplier's purchase bill (tax invoice) for an Indian auto spare-parts shop. Read it and fill in the schema.

- Copy values exactly as printed. Never guess: if a value is missing, cut off or unreadable, use null and set the related confidence to "low".
- Part numbers: copy character for character (keep dashes/spaces). Do not invent one from the description.
- Numbers: plain numbers without currency symbols or thousands separators. Quantities as counts (e.g. 2, not "2 Nos").
- Dates are day-first on Indian bills (05/11/26 = 5 November 2026). Return YYYY-MM-DD.
- GSTIN is 15 characters. Supplier = the seller who issued the bill, not the buyer ("Bill to"/"Consignee").
- Include every product line; skip sub-total, tax and total rows. Use "medium" or "low" confidence for any line where you had to interpret smudged or ambiguous text, and say why in "note".
- If this is not a bill, or it is too blurred, dark or cut off to read, set readable=false and explain in "problem".
TXT;

/**
 * Send the stored image to Claude and return the normalised extraction. A bill uploaded as a PDF is sent as
 * that PDF (every page, and its text when it has one) instead of the picture made from it.
 * $caller lets tests replace the API call: fn(string $bytes, string $mediaType): array (raw decoded JSON).
 */
function bill_extract(string $absPath, ?callable $caller = null): array
{
    $pdf = substr($absPath, 0, -4) . '.pdf';
    [$absPath, $type] = str_ends_with($absPath, '.jpg') && is_file($pdf) ? [$pdf, 'application/pdf'] : [$absPath, 'image/jpeg'];
    $bytes = @file_get_contents($absPath);
    if ($bytes === false) throw new BillExtractError('The stored bill photo could not be read.');
    $raw = $caller ? $caller($bytes, $type) : bill_call_claude($bytes, $type);
    return bill_normalize($raw);
}

function bill_call_claude(string $bytes, string $mediaType = 'image/jpeg'): array
{
    if (!bill_ocr_configured()) {
        throw new BillExtractError('Bill reading is not set up (no Anthropic API key). You can still enter the bill by hand beside the photo.');
    }
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new BillExtractError('The Anthropic SDK is not installed (run composer install).');
    require_once $autoload;

    $client = new Anthropic\Client(apiKey: ANTHROPIC_API_KEY, requestOptions: ['timeout' => 120, 'maxRetries' => 2]);
    try {
        $msg = $client->beta->messages->create(
            model: BILL_OCR_MODEL,
            maxTokens: 16000,
            outputConfig: [
                'effort' => 'medium',
                'format' => ['type' => 'json_schema', 'schema' => bill_extraction_schema()],
            ],
            // If the request is declined by a safety classifier, Anthropic retries it on a fallback model.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
            messages: [[
                'role' => 'user',
                'content' => [
                    $mediaType === 'application/pdf'
                        ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode($bytes)]]
                        : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($bytes)]],
                    ['type' => 'text', 'text' => BILL_EXTRACT_PROMPT],
                ],
            ]],
        );
    } catch (Anthropic\Core\Exceptions\AuthenticationException | Anthropic\Core\Exceptions\PermissionDeniedException $e) {
        error_log('bill_scan: Anthropic auth error ' . get_class($e));
        throw new BillExtractError('The bill-reading service rejected the API key. Ask the administrator to check it.');
    } catch (Anthropic\Core\Exceptions\RateLimitException | Anthropic\Core\Exceptions\OverloadedException $e) {
        error_log('bill_scan: Anthropic busy ' . get_class($e));
        throw new BillExtractError('The bill-reading service is busy right now. Wait a minute and press Retry.');
    } catch (Anthropic\Core\Exceptions\APIStatusException $e) {
        error_log('bill_scan: Anthropic API status error ' . get_class($e) . ' ' . $e->getCode());
        throw new BillExtractError('The bill-reading service returned an error. Press Retry, or enter the bill by hand.');
    } catch (Anthropic\Core\Exceptions\APIException $e) {
        error_log('bill_scan: Anthropic connection error ' . get_class($e));
        throw new BillExtractError('Could not reach the bill-reading service (network problem). Press Retry, or enter the bill by hand.');
    }

    if ($msg->stopReason === 'refusal') {
        throw new BillExtractError('The bill-reading service declined this image. Please enter the bill by hand.');
    }
    if ($msg->stopReason === 'max_tokens') {
        throw new BillExtractError('This bill is too long to read in one go. Please enter it by hand.');
    }
    foreach ($msg->content as $block) {
        if ($block->type === 'text') {
            $data = json_decode($block->text, true);
            if (is_array($data)) return $data;
        }
    }
    throw new BillExtractError('The bill-reading service gave an unreadable answer. Press Retry.');
}

/* ------------------------------------------------------------------ normalisation */

function bill_num($v): ?float
{
    if ($v === null || $v === '') return null;
    if (is_numeric($v)) return (float) $v;
    $s = preg_replace('/[^0-9.\-]/', '', (string) $v);
    return is_numeric($s) ? (float) $s : null;
}

function bill_str($v, int $max = 200): ?string
{
    if ($v === null) return null;
    $s = trim(preg_replace('/\s+/u', ' ', (string) $v));
    return $s === '' ? null : mb_substr($s, 0, $max);
}

function bill_date_or_null($v): ?string
{
    $s = bill_str($v, 20);
    if (!$s || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
    return $s;
}

/**
 * Turn raw extraction JSON into the draft shape used by the review screen, with an
 * explicit list of questions for anything missing, uncertain or inconsistent.
 */
function bill_normalize(array $raw): array
{
    $conf = (array) ($raw['confidence'] ?? []);
    $c = fn($k) => in_array($conf[$k] ?? null, ['high', 'medium', 'low'], true) ? $conf[$k] : 'low';
    $sup = (array) ($raw['supplier'] ?? []);
    $d = [
        'readable'  => (bool) ($raw['readable'] ?? false),
        'problem'   => bill_str($raw['problem'] ?? null, 300),
        'supplier'  => [
            'name'    => bill_str($sup['name'] ?? null, 150),
            'gstin'   => ($g = bill_str($sup['gstin'] ?? null, 20)) ? strtoupper(str_replace(' ', '', $g)) : null,
            'phone'   => bill_str($sup['phone'] ?? null, 40),
            'address' => bill_str($sup['address'] ?? null, 400),
        ],
        'bill_no'   => bill_str($raw['bill_no'] ?? null, 60),
        'bill_date' => bill_date_or_null($raw['bill_date'] ?? null),
        'subtotal'  => bill_num($raw['subtotal'] ?? null),
        'cgst' => bill_num($raw['cgst'] ?? null), 'sgst' => bill_num($raw['sgst'] ?? null), 'igst' => bill_num($raw['igst'] ?? null),
        'tax_total' => bill_num($raw['tax_total'] ?? null),
        'other_charges' => bill_num($raw['other_charges'] ?? null),
        'round_off' => bill_num($raw['round_off'] ?? null),
        'bill_total' => bill_num($raw['bill_total'] ?? null),
        'confidence' => ['supplier' => $c('supplier'), 'bill_no' => $c('bill_no'), 'bill_date' => $c('bill_date'), 'totals' => $c('totals')],
        'notes' => array_values(array_filter(array_map(fn($n) => bill_str($n, 300), (array) ($raw['notes'] ?? [])))),
        'lines' => [],
        'questions' => [],
    ];
    if ($d['tax_total'] === null && ($d['cgst'] !== null || $d['sgst'] !== null || $d['igst'] !== null)) {
        $d['tax_total'] = round(($d['cgst'] ?? 0) + ($d['sgst'] ?? 0) + ($d['igst'] ?? 0), 2);
    }

    foreach ((array) ($raw['lines'] ?? []) as $i => $l) {
        $l = (array) $l;
        $qty = bill_num($l['qty'] ?? null);
        $unit = bill_num($l['unit_rate'] ?? null);
        $disc = bill_num($l['discount_percent'] ?? null) ?? 0.0;
        $taxable = bill_num($l['taxable_amount'] ?? null);
        $gst = bill_num($l['gst_rate'] ?? null);
        // The app stores one net purchase rate per unit (before GST). Prefer the printed taxable value.
        $rate = null;
        if ($qty && $taxable !== null) $rate = round($taxable / $qty, 2);
        elseif ($unit !== null) $rate = round($unit * (1 - $disc / 100), 2);

        $flags = [];
        if (!bill_str($l['part_number'] ?? null)) $flags[] = 'part number missing';
        if (!$qty || $qty <= 0) $flags[] = 'quantity missing';
        if ($rate === null) $flags[] = 'rate missing';
        if ($gst === null) $flags[] = 'GST % missing';
        elseif (!in_array((float) $gst, [0.0, 0.1, 0.25, 1.5, 3.0, 5.0, 12.0, 18.0, 28.0], true)) $flags[] = 'unusual GST % ' . $gst;
        if ($qty && $unit !== null && $taxable !== null && abs($qty * $unit * (1 - $disc / 100) - $taxable) > 1) {
            $flags[] = 'qty × rate does not match the line amount on the bill';
        }
        $lc = in_array($l['confidence'] ?? null, ['high', 'medium', 'low'], true) ? $l['confidence'] : 'low';
        $d['lines'][] = [
            'pn' => bill_str($l['part_number'] ?? null, 80) ?? '',
            'name' => bill_str($l['description'] ?? null, 180) ?? '',
            'hsn' => bill_str($l['hsn'] ?? null, 20) ?? '',
            'qty' => $qty ?? 0, 'unit_rate' => $unit, 'discount' => $disc, 'rate' => $rate ?? 0,
            'gst' => $gst ?? 18, 'gst_missing' => $gst === null,
            'taxable' => $taxable, 'line_total' => bill_num($l['line_total'] ?? null),
            'sell' => 0, 'mrp' => 0,
            'confidence' => $flags ? 'low' : $lc,
            'flags' => $flags,
            'note' => bill_str($l['note'] ?? null, 300),
        ];
    }

    // Round-off is folded into "Other charges" because purchases have no round-off column.
    if ($d['round_off'] !== null || $d['other_charges'] !== null) {
        $d['other_total'] = round(($d['other_charges'] ?? 0) + ($d['round_off'] ?? 0), 2);
    } else {
        $d['other_total'] = 0.0;
    }

    $q = &$d['questions'];
    if (!$d['readable']) $q[] = 'The photo could not be read' . ($d['problem'] ? ': ' . $d['problem'] : '') . '. Retake it, or enter the bill by hand.';
    if (!$d['supplier']['name'] && !$d['supplier']['gstin']) $q[] = 'Which supplier issued this bill? The name was not readable.';
    if (!$d['bill_no']) $q[] = 'What is the supplier bill number? It was not found on the photo.';
    elseif ($d['confidence']['bill_no'] !== 'high') $q[] = 'Please check the bill number "' . $d['bill_no'] . '" against the photo.';
    if (!$d['bill_date']) $q[] = 'What is the bill date? It was not found or not readable.';
    elseif ($d['confidence']['bill_date'] !== 'high') $q[] = 'Please check the bill date against the photo.';
    if ($d['bill_total'] === null) $q[] = 'What is the bill grand total? It was not readable — enter it so the totals can be checked.';
    if ($d['readable'] && !$d['lines']) $q[] = 'No item lines were found. Add them by hand.';
    if ($d['round_off']) $q[] = 'Round-off of ₹' . money($d['round_off']) . ' was added to Other charges.';
    return $d;
}

/* ------------------------------------------------------------------ matching */

function norm_key(?string $s): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $s));
}

function norm_company(?string $s): string
{
    $s = strtolower((string) $s);
    $s = preg_replace('/\b(m\/s|ms|messrs|pvt|private|ltd|limited|llp|co|company|and|the|&)\b\.?/', ' ', $s);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

function name_similarity(string $a, string $b): float
{
    if ($a === '' || $b === '') return 0.0;
    similar_text($a, $b, $pct);
    // token overlap helps with re-ordered words ("Sri Ganesh Auto" vs "Ganesh Auto Sri")
    $ta = array_filter(explode(' ', $a)); $tb = array_filter(explode(' ', $b));
    $overlap = count(array_intersect($ta, $tb)) / max(1, max(count($ta), count($tb)));
    return round(max($pct / 100, $overlap), 3);
}

function phone_digits(?string $s): string
{
    $d = preg_replace('/\D+/', '', (string) $s);
    return strlen($d) >= 10 ? substr($d, -10) : '';
}

/**
 * Supplier candidates for an extracted supplier block, best first.
 * 'selected' is only set when one match is unambiguous (GSTIN, phone, or exact name with no rival).
 */
function match_supplier(array $ext, ?array $suppliers = null): array
{
    $suppliers ??= all("SELECT id, name, phone, gstin, address FROM suppliers WHERE active = 1");
    $gst = norm_key($ext['gstin'] ?? '');
    $phones = [];
    foreach (preg_split('/[,\/;]| or /', (string) ($ext['phone'] ?? '')) as $ph) {
        if ($p = phone_digits($ph)) $phones[] = $p;
    }
    $nm = norm_company($ext['name'] ?? '');
    $cands = [];
    foreach ($suppliers as $s) {
        $why = []; $score = 0.0;
        $sg = norm_key($s['gstin']);
        if ($gst !== '' && $sg !== '' && $sg === $gst) { $score = 1.0; $why[] = 'GSTIN matches'; }
        if ($phones && ($sp = phone_digits($s['phone'])) && in_array($sp, $phones, true)) { $score = max($score, 0.95); $why[] = 'phone matches'; }
        $sim = name_similarity($nm, norm_company($s['name']));
        if ($sim >= 0.999) { $score = max($score, 0.9); $why[] = 'name matches'; }
        elseif ($sim >= 0.6) { $score = max($score, $sim * 0.8); $why[] = 'similar name (' . round($sim * 100) . '%)'; }
        $conflict = $gst !== '' && $sg !== '' && $sg !== $gst;
        if ($conflict && $score > 0) { $score = min($score, 0.5); $why[] = 'but GSTIN differs'; }
        if ($score > 0) $cands[] = ['id' => (int) $s['id'], 'name' => $s['name'], 'gstin' => $s['gstin'], 'phone' => $s['phone'], 'score' => round($score, 3), 'why' => implode(', ', $why)];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
    $cands = array_slice($cands, 0, 5);
    $selected = null;
    if ($cands && $cands[0]['score'] >= 0.9 && (count($cands) === 1 || $cands[1]['score'] < 0.9)) {
        $selected = $cands[0]['id'];
    }
    return ['candidates' => $cands, 'selected' => $selected];
}

/**
 * Item candidates for one bill line, best first. Auto-selects only on an exact
 * part-number match, or a unique match that differs only in spacing/punctuation/case.
 */
function match_item(array $line, ?array $items = null): array
{
    $pn = (string) ($line['pn'] ?? '');
    $key = norm_key($pn);
    if ($items === null) {
        $items = [];
        $words = array_filter(preg_split('/\s+/', strtolower((string) ($line['name'] ?? ''))), fn($w) => strlen($w) >= 3);
        $sql = []; $params = [];
        foreach (['part_number', 'mfr_part_no'] as $col) {   // our VEN code, or the supplier's / maker's part no.
            if ($pn !== '') { $sql[] = "$col = ?"; $params[] = $pn; }
            if ($key !== '') {
                $sql[] = "UPPER(REPLACE(REPLACE(REPLACE(REPLACE($col,'-',''),' ',''),'.',''),'/','')) = ?"; $params[] = $key;
                if (strlen($key) >= 4) { $sql[] = "$col LIKE ?"; $params[] = '%' . substr($pn, 0, 4) . '%'; }
            }
        }
        foreach (array_slice(array_values($words), 0, 4) as $w) { $sql[] = 'name LIKE ?'; $params[] = '%' . $w . '%'; }
        if ($sql) {
            $items = all("SELECT id, part_number, mfr_part_no, name, brand, hsn_code, gst_rate, purchase_price, sale_price, mrp, stock_qty
                          FROM items WHERE active = 1 AND (" . implode(' OR ', $sql) . ") LIMIT 60", $params);
        }
    }
    $nm = strtolower(trim((string) ($line['name'] ?? '')));
    $cands = [];
    foreach ($items as $it) {
        $why = ''; $score = 0.0;
        $pns = array_values(array_filter([(string) $it['part_number'], (string) ($it['mfr_part_no'] ?? '')], 'strlen'));
        $exact = $pn !== '' && array_filter($pns, fn($x) => strcasecmp($x, $pn) === 0);
        $loose = $key !== '' && array_filter($pns, fn($x) => norm_key($x) === $key);
        if ($exact) { $score = 1.0; $why = 'part number matches'; }
        elseif ($loose) { $score = 0.95; $why = 'part number matches (ignoring spaces/dashes)'; }
        else {
            $sim = name_similarity($nm, strtolower($it['name']));
            if ($sim >= 0.5) { $score = $sim * 0.7; $why = 'similar description (' . round($sim * 100) . '%)'; }
            if ($key !== '' && strlen($key) >= 4 && array_filter($pns, fn($x) => str_contains(norm_key($x), $key))) { $score = max($score, 0.6); $why = 'part number contains ' . $pn; }
        }
        if ($score > 0) $cands[] = ['id' => (int) $it['id'], 'part_number' => $it['part_number'], 'name' => $it['name'],
            'brand' => $it['brand'] ?? null, 'stock_qty' => $it['stock_qty'] ?? null,
            'sale_price' => $it['sale_price'] ?? 0, 'mrp' => $it['mrp'] ?? 0, 'hsn_code' => $it['hsn_code'] ?? null,
            'score' => round($score, 3), 'why' => $why];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
    $cands = array_slice($cands, 0, 5);
    $selected = null;
    if ($cands && $cands[0]['score'] >= 0.95 && (count($cands) === 1 || $cands[1]['score'] < 0.95)) {
        $selected = $cands[0]['id'];
    }
    return ['candidates' => $cands, 'selected' => $selected];
}

/* ------------------------------------------------------------------ total checks */

/**
 * Compare what the app will save with what the bill says.
 * Returns a list of ['field', 'bill', 'calc', 'diff'] for differences above tolerance.
 */
function bill_total_discrepancies(array $lines, float $other, array $billValues): array
{
    $t = purchase_totals($lines, $other);
    $out = [];
    foreach (['subtotal' => 'Taxable subtotal', 'gst' => 'GST total', 'total' => 'Bill total'] as $k => $label) {
        $bill = $billValues[$k] ?? null;
        if ($bill === null || $bill === '') continue;
        $bill = (float) $bill;
        if (abs($bill - $t[$k]) > BILL_TOTAL_TOLERANCE) {
            $out[] = ['field' => $label, 'bill' => $bill, 'calc' => $t[$k], 'diff' => round($t[$k] - $bill, 2)];
        }
    }
    return $out;
}

function load_bill_draft(int $id, bool $forUpdate = false): ?array
{
    $d = one("SELECT * FROM purchase_bill_drafts WHERE id = ?" . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    if ($d) $d['data'] = $d['extracted_json'] ? (json_decode($d['extracted_json'], true) ?: null) : null;
    return $d;
}

/* ------------------------------------------------------------------ review: validate + confirmed save */

class BillReviewError extends RuntimeException
{
    public array $errors;
    public function __construct(array $errors)
    {
        $this->errors = $errors;
        parent::__construct(implode(' ', $errors));
    }
}

/** Read the review form from POST into a plain array. */
function bill_review_form_from_post(array $P): array
{
    $lines = [];
    foreach ((array) ($P['pn'] ?? []) as $i => $pn) {
        $lines[] = [
            'pn'    => trim((string) $pn),
            'name'  => trim((string) ($P['name'][$i] ?? '')),
            'hsn'   => trim((string) ($P['hsn'][$i] ?? '')),
            'qty'   => num($P['qty'][$i] ?? 0),
            'rate'  => num($P['rate'][$i] ?? 0),
            'gst'   => num($P['gst'][$i] ?? 0),
            'sell'  => num($P['sell'][$i] ?? 0),
            'mrp'   => num($P['mrp'][$i] ?? 0),
            'match' => (string) ($P['match'][$i] ?? ''),
            'flags' => array_values(array_filter(explode('|', (string) ($P['flags'][$i] ?? '')))),
            'note'  => (string) ($P['lnote'][$i] ?? ''),
            'serials' => (string) ($P['serials'][$i] ?? ''),   // battery … serial numbers (products with "Has serial numbers")
        ];
    }
    $optNum = fn($k) => (isset($P[$k]) && trim((string) $P[$k]) !== '') ? num($P[$k]) : null;
    return [
        'supplier_choice' => (string) ($P['supplier_choice'] ?? ''),
        'new_supplier' => [
            'name' => trim((string) ($P['ns_name'] ?? '')), 'gstin' => strtoupper(trim((string) ($P['ns_gstin'] ?? ''))),
            'phone' => trim((string) ($P['ns_phone'] ?? '')), 'address' => trim((string) ($P['ns_address'] ?? '')),
        ],
        'bill_no' => trim((string) ($P['bill_no'] ?? '')),
        'bill_date' => trim((string) ($P['bill_date'] ?? '')),
        'notes' => trim((string) ($P['notes'] ?? '')),
        'other_charges' => num($P['other_charges'] ?? 0),
        'paid_amount' => num($P['paid_amount'] ?? 0),
        'pay_mode' => (string) ($P['pay_mode'] ?? 'Cash'),
        'bill_subtotal' => $optNum('bill_subtotal'),
        'bill_gst' => $optNum('bill_gst'),
        'bill_total' => $optNum('bill_total'),
        'lines' => $lines,
        'confirm_totals' => !empty($P['confirm_totals']),
        'confirm_duplicate' => !empty($P['confirm_duplicate']),
        'confirm_review' => !empty($P['confirm_review']),
    ];
}

/**
 * Check a review form. Returns errors (blocking), plus discrepancies and duplicates
 * (blocking unless the matching confirmation box is ticked) and the cleaned lines.
 */
function bill_review_check(array $f, array $draft): array
{
    $errors = [];
    $supplierId = null;
    if ($f['supplier_choice'] === 'new') {
        $ns = $f['new_supplier'];
        if ($ns['name'] === '') $errors[] = 'Enter the new supplier\'s name.';
        if ($ns['gstin'] !== '') {
            if (!preg_match('/^\d{2}[A-Z0-9]{13}$/', $ns['gstin'])) $errors[] = 'The new supplier\'s GSTIN should be 15 characters starting with the 2-digit state code.';
            elseif ($ex = one("SELECT id, name FROM suppliers WHERE REPLACE(UPPER(gstin),' ','') = ?", [$ns['gstin']])) {
                $errors[] = 'A supplier with GSTIN ' . $ns['gstin'] . ' already exists (' . $ex['name'] . '). Choose it instead of creating a new one.';
            }
        }
    } elseif (ctype_digit($f['supplier_choice']) && one("SELECT id FROM suppliers WHERE id = ? AND active = 1", [(int) $f['supplier_choice']])) {
        $supplierId = (int) $f['supplier_choice'];
    } else {
        $errors[] = 'Choose the supplier (or choose "Create new supplier").';
    }

    if ($f['bill_date'] === '' || !bill_date_or_null($f['bill_date'])) $errors[] = 'Enter a valid bill date.';
    elseif ($f['bill_date'] > date('Y-m-d', strtotime('+1 day'))) $errors[] = 'The bill date is in the future — please check it.';

    if ($f['other_charges'] < -9999999 || $f['other_charges'] > 9999999 || $f['paid_amount'] < 0 || $f['paid_amount'] > 99999999) {
        $errors[] = 'Check the other charges / paid amount.';
    }
    $lines = [];
    $newPns = [];
    foreach ($f['lines'] as $i => $l) {
        $n = $i + 1;
        if ($l['pn'] === '' && $l['name'] === '' && $l['qty'] <= 0) continue;   // blank row
        if ($l['pn'] === '') $errors[] = "Line $n: enter the part number.";
        if ($l['qty'] <= 0) $errors[] = "Line $n: enter a quantity above zero.";
        if ($l['qty'] > 99999) $errors[] = "Line $n: quantity {$l['qty']} looks wrong.";
        if ($l['rate'] < 0) $errors[] = "Line $n: rate cannot be negative.";
        if ($l['rate'] > 9999999 || $l['sell'] > 9999999 || $l['mrp'] > 9999999) $errors[] = "Line $n: an amount is too large — please check it.";
        if ($l['gst'] < 0 || $l['gst'] > 28) $errors[] = "Line $n: GST % must be between 0 and 28.";
        $line = ['pn' => $l['pn'], 'name' => $l['name'] !== '' ? $l['name'] : $l['pn'], 'hsn' => $l['hsn'],
            'qty' => $l['qty'], 'rate' => $l['rate'], 'gst' => $l['gst'], 'sell' => $l['sell'], 'mrp' => $l['mrp'],
            'serials' => (string) ($l['serials'] ?? '')];
        if ($l['match'] === 'new') {
            if ($l['pn'] !== '' && find_item_by_pn($l['pn'])) {
                $errors[] = "Line $n: part number {$l['pn']} already exists in stock — choose that item instead of creating a new one.";
            }
            if (isset($newPns[strtoupper($l['pn'])])) $errors[] = "Line $n: part number {$l['pn']} is set to be created twice — use one line, or match the second to the first.";
            $newPns[strtoupper($l['pn'])] = true;
            $line['new_item'] = true;
        } elseif (ctype_digit($l['match']) && one("SELECT id FROM items WHERE id = ?", [(int) $l['match']])) {
            $line['item_id'] = (int) $l['match'];
        } else {
            $errors[] = "Line $n ({$l['pn']}): choose which stock item this is, or choose \"Create new item\".";
        }
        $lines[] = $line;
    }
    if (!$lines) $errors[] = 'Add at least one item line.';

    $disc = bill_total_discrepancies($lines, $f['other_charges'],
        ['subtotal' => $f['bill_subtotal'], 'gst' => $f['bill_gst'], 'total' => $f['bill_total']]);
    $totalsNeedConfirm = $disc || $f['bill_total'] === null;
    if ($totalsNeedConfirm && !$f['confirm_totals']) {
        $errors[] = $f['bill_total'] === null
            ? 'The bill total is empty, so the totals cannot be checked. Enter it, or tick the box to confirm saving without the check.'
            : 'The calculated totals differ from the bill. Correct the lines or charges, or tick the box to confirm the difference.';
    }

    $dups = [];
    if ($supplierId) {
        $t = purchase_totals($lines, $f['other_charges']);
        $dups = find_duplicate_purchases($supplierId, $f['bill_no'], $f['bill_date'] ?: null, $t['total']);
    }
    $samePhoto = all("SELECT d.purchase_id id FROM purchase_bill_drafts d WHERE d.image_sha256 = ? AND d.status = 'saved' AND d.id <> ?",
        [$draft['image_sha256'], $draft['id']]);
    foreach ($samePhoto as $sp) $dups[] = ['id' => $sp['id'], 'bill_no' => null, 'bill_date' => null, 'total' => null, 'reason' => 'the same photo was already saved'];
    if ($dups && !$f['confirm_duplicate']) {
        $errors[] = 'This looks like a bill that is already entered. Check the existing purchase, or tick the box to save it anyway.';
    }
    if (!$f['confirm_review']) $errors[] = 'Tick "I have checked these details against the bill" to save.';

    return ['errors' => $errors, 'discrepancies' => $disc, 'duplicates' => $dups, 'lines' => $lines, 'supplier_id' => $supplierId];
}

/**
 * The only place the photo flow writes purchases/items/suppliers/stock. All-or-nothing.
 * Throws BillReviewError when the form is not ready to save.
 */
function bill_review_save(int $draftId, array $f, int $userId): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $draft = load_bill_draft($draftId, true);   // row lock: blocks a double submit
        if (!$draft) throw new BillReviewError(['This bill photo no longer exists.']);
        if ($draft['status'] === 'saved') throw new BillReviewError(['This bill was already saved as purchase #' . $draft['purchase_id'] . '.']);
        if ($draft['status'] === 'discarded') throw new BillReviewError(['This bill photo was discarded.']);

        $chk = bill_review_check($f, $draft);
        if ($chk['errors']) throw new BillReviewError($chk['errors']);

        $supplierId = $chk['supplier_id'];
        if (!$supplierId) {
            $ns = $f['new_supplier'];
            $supplierId = insert('suppliers', [
                'name' => $ns['name'], 'phone' => $ns['phone'] !== '' ? mb_substr($ns['phone'], 0, 20) : null,
                'gstin' => $ns['gstin'] ?: null, 'state_code' => $ns['gstin'] ? substr($ns['gstin'], 0, 2) : null,
                'address' => $ns['address'] ?: null,
            ]);
        }
        $notes = trim($f['notes'] . ' [Entered from bill photo #' . $draftId . ']');
        $purchaseId = create_purchase([
            'supplier_id' => $supplierId, 'bill_no' => $f['bill_no'], 'bill_date' => $f['bill_date'],
            'other_charges' => $f['other_charges'], 'paid_amount' => $f['paid_amount'], 'pay_mode' => $f['pay_mode'],
            'notes' => mb_substr($notes, 0, 400), 'lines' => $chk['lines'],
        ], $userId, false);
        update('purchase_bill_drafts', ['status' => 'saved', 'purchase_id' => $purchaseId], 'id = :id', ['id' => $draftId]);
        $pdo->commit();
        return $purchaseId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Initial review form built from the extraction (or empty when extraction failed). */
function bill_review_form_from_draft(array $draft, int $preSupplier = 0): array
{
    $d = $draft['data'] ?? null;
    $sup = $d['supplier'] ?? ['name' => null, 'gstin' => null, 'phone' => null, 'address' => null];
    $sm = $d ? match_supplier($sup) : ['selected' => null];
    $lines = [];
    foreach ($d['lines'] ?? [] as $l) {
        $m = match_item($l);
        $lines[] = ['pn' => $l['pn'], 'name' => $l['name'], 'hsn' => $l['hsn'], 'qty' => $l['qty'], 'rate' => $l['rate'],
            'gst' => $l['gst'], 'sell' => 0, 'mrp' => 0, 'match' => $m['selected'] ? (string) $m['selected'] : '',
            'flags' => $l['flags'], 'note' => (string) ($l['note'] ?? '')];
    }
    if (!$lines) $lines[] = ['pn' => '', 'name' => '', 'hsn' => '', 'qty' => 1, 'rate' => 0, 'gst' => 18, 'sell' => 0, 'mrp' => 0, 'match' => '', 'flags' => [], 'note' => ''];
    return [
        'supplier_choice' => $sm['selected'] ? (string) $sm['selected'] : (!$d && $preSupplier ? (string) $preSupplier : ''),
        'new_supplier' => ['name' => (string) $sup['name'], 'gstin' => (string) $sup['gstin'], 'phone' => (string) $sup['phone'], 'address' => (string) $sup['address']],
        'bill_no' => (string) ($d['bill_no'] ?? ''), 'bill_date' => (string) ($d['bill_date'] ?? ''), 'notes' => '',
        'other_charges' => (float) ($d['other_total'] ?? 0), 'paid_amount' => 0, 'pay_mode' => 'Cash',
        'bill_subtotal' => $d['subtotal'] ?? null, 'bill_gst' => $d['tax_total'] ?? null, 'bill_total' => $d['bill_total'] ?? null,
        'lines' => $lines, 'confirm_totals' => false, 'confirm_duplicate' => false, 'confirm_review' => false,
    ];
}
