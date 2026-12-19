<?php
/**
 * Photo-based purchase bill entry: private image storage, extraction through the
 * Claude API (image is sent to Anthropic), normalisation, supplier/item matching
 * and total checks. Nothing here writes purchases, items, suppliers or stock.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/purchase.php';
require_once __DIR__ . '/ai.php';   // cost log, provider switches, monthly limit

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
function bill_store_upload(?array $up, bool $requireUploadedFile = true, bool $pdfWithoutPicture = false): array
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
    if ($mime === 'application/pdf') return bill_store_pdf($tmp, $pdfWithoutPicture);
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

/**
 * Store an uploaded PDF bill: the PDF as it is, plus a JPEG of its pages (stacked) for the screen.
 * $withoutPicture: a server that cannot turn PDFs into pictures (no pdftoppm, Imagick barred from PDFs) still keeps
 * the PDF — with a plain "PDF bill" card as its picture. For a bill kept with a purchase; the photo entry needs the pages.
 */
function bill_store_pdf(string $tmp, bool $withoutPicture = false): array
{
    $pdf = (string) file_get_contents($tmp);
    if (!str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF-')) throw new BillUploadError('That PDF could not be opened. It may be damaged.');
    $pages = max(1, preg_match_all('#/Type\s*/Page(?!s)#', $pdf));
    if ($pages > BILL_PDF_MAX_PAGES) throw new BillUploadError('That PDF has ' . $pages . ' pages; up to ' . BILL_PDF_MAX_PAGES . ' can be read. Upload only the bill pages.');
    try {
        $png = pdf_to_png_bytes($pdf, 150);
        $img = @imagecreatefromstring($png);
        if (!$img) throw new RuntimeException('the picture of the PDF could not be read');
    } catch (Throwable $e) {
        error_log('bill_scan: PDF render failed: ' . $e->getMessage());
        if (!$withoutPicture) throw new BillUploadError('That PDF could not be turned into a picture on this server (it may be password-protected or damaged). Take a photo or screenshot of the bill instead.');
        $img = bill_pdf_card($pages);
    }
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

/** Stand-in picture for a PDF bill this server cannot draw: a page-shaped card saying "PDF bill". */
function bill_pdf_card(int $pages): GdImage
{
    $img = imagecreatetruecolor(1240, 1754);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    $navy = imagecolorallocate($img, 30, 41, 82); $grey = imagecolorallocate($img, 110, 117, 135); $red = imagecolorallocate($img, 200, 40, 40); $white = imagecolorallocate($img, 255, 255, 255);
    imagerectangle($img, 40, 40, 1199, 1713, $grey);
    imagefilledrectangle($img, 470, 560, 770, 900, $red);   // a simple PDF file icon
    $font = APP_ROOT . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf';
    $lines = [[72, $white, 'PDF', 760],
              [64, $navy, 'Supplier\'s bill (PDF)', 1060], [36, $grey, $pages . ' page' . ($pages === 1 ? '' : 's') . ' — open the PDF to see it', 1140]];
    foreach ($lines as [$size, $color, $text, $y]) {
        if (is_file($font) && function_exists('imagettftext')) {
            $box = imagettfbbox($size, 0, $font, $text);
            imagettftext($img, $size, 0, (int) ((1240 - ($box[2] - $box[0])) / 2), $y, $color, $font, $text);
        } else {
            $text = str_replace('—', '-', $text);
            imagestring($img, 5, (int) ((1240 - imagefontwidth(5) * strlen($text)) / 2), $y - 15, $text, $color);
        }
    }
    return $img;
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

/* ------------------------------------------------------------------ bill kept with a saved purchase */

const PURCHASE_BILLS_MAX = 10;   // photos and PDFs kept with one purchase

/** Every photo / PDF of the supplier's bill kept with a purchase (rows of purchase_bill_drafts, status 'saved'), first added first. */
function purchase_bill_files(int $purchaseId): array
{
    return all("SELECT id, image_file, created_at FROM purchase_bill_drafts WHERE purchase_id = ? AND status = 'saved' ORDER BY id", [$purchaseId]);
}

/** The newest of them, or null: what an app before 1.69.1 shows, replaces and removes. */
function purchase_bill_file(int $purchaseId): ?array
{
    return one("SELECT id, image_file FROM purchase_bill_drafts WHERE purchase_id = ? AND status = 'saved' ORDER BY id DESC LIMIT 1", [$purchaseId]) ?: null;
}

/**
 * Keep an uploaded bill photo or PDF with a saved purchase (entered by hand, or before this option existed).
 * Same private storage and checks as the photo entry. $add: one more page, up to PURCHASE_BILLS_MAX; without it the newest one
 * is replaced (its files deleted).
 * Throws BillUploadError with a message for the user.
 */
function purchase_attach_bill(int $purchaseId, ?array $upload, ?int $userId, bool $requireUploadedFile = true, bool $add = false): int
{
    if (!one("SELECT id FROM purchases WHERE id = ?", [$purchaseId])) throw new BillUploadError('Purchase not found.');
    if ($add && count(purchase_bill_files($purchaseId)) >= PURCHASE_BILLS_MAX) throw new BillUploadError('At most ' . PURCHASE_BILLS_MAX . ' files with one purchase.');
    $st = bill_store_upload($upload, $requireUploadedFile, true);   // a PDF is kept even where it can't be drawn
    try {
        $old = $add ? null : purchase_bill_file($purchaseId);
        $id = (int) insert('purchase_bill_drafts', [
            'image_file' => $st['file'], 'image_sha256' => $st['sha256'], 'status' => 'saved',
            'purchase_id' => $purchaseId, 'created_by' => $userId,
        ]);
    } catch (Throwable $e) {
        bill_delete_files($st['file']);
        throw $e;
    }
    if ($old) purchase_remove_bill($purchaseId, (int) $old['id']);
    return $id;
}

/** Take one kept bill photo / PDF off a purchase ($fileId; 0 = the newest) and delete its files. False = it is not there. */
function purchase_remove_bill(int $purchaseId, int $fileId = 0): bool
{
    $o = $fileId ? one("SELECT id, image_file FROM purchase_bill_drafts WHERE id = ? AND purchase_id = ? AND status = 'saved'", [$fileId, $purchaseId]) : purchase_bill_file($purchaseId);
    if (!$o) return false;
    update('purchase_bill_drafts', ['status' => 'discarded', 'purchase_id' => null], 'id = :id', ['id' => $o['id']]);
    bill_delete_files($o['image_file']);
    return true;
}

/** "Add photos / PDF" of a purchase form (multipart): several at once, sharp enough for small print. */
function purchase_bills_input_html(int $have = 0): string
{
    require_once __DIR__ . '/party_files.php';
    return photo_box_html('bill_files[]', PURCHASE_BILLS_MAX - $have, 'Add photos / PDF', 'Choose several at once — every page of the bill.', '', bill_effective_max_bytes(), 2000);
}

/** The files posted by it, kept with the purchase: [saved count, problems]. */
function purchase_bills_upload(int $purchaseId, ?int $userId): array
{
    require_once __DIR__ . '/bill_files.php';
    return upload_each('bill_files', fn($tmp) => purchase_attach_bill($purchaseId, ['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK], $userId, true, true));
}

/* ------------------------------------------------------------------ extraction */

function bill_extraction_schema(): array
{
    // The API allows at most 16 nullable (union-typed) fields in a schema: text uses "" for "not on the bill"
    // (bill_str() reads "" as missing), only the numbers keep null — 15 of them.
    $str = ['type' => 'string'];
    $numN = ['type' => ['number', 'null']];
    $conf = ['type' => 'string', 'enum' => ['high', 'medium', 'low']];
    return [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['readable', 'problem', 'supplier', 'bill_no', 'bill_date', 'lines', 'subtotal',
            'cgst', 'sgst', 'igst', 'tax_total', 'other_charges', 'round_off', 'bill_total', 'old_balance', 'confidence', 'notes'],
        'properties' => [
            'readable' => ['type' => 'boolean', 'description' => 'false if this is not a supplier bill/invoice or is too blurred/dark/cut off to read'],
            'problem'  => $str + ['description' => 'Short reason when readable is false, else ""'],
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
                        'gst_rate', 'taxable_amount', 'line_total', 'serials', 'confidence', 'note'],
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
                        'serials'          => ['type' => 'array', 'items' => $str, 'description' => 'Serial numbers of the units on this line (battery, inverter …) when printed under / beside it, one per unit, exactly as printed; [] if none'],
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
            'bill_total'    => $numN + ['description' => 'Total of THIS bill\'s goods (after GST, round-off) — never including an old / previous balance'],
            'old_balance'   => $numN + ['description' => 'Old / previous / opening balance carried forward and written on the bill (O/B, Old Bal, Prev. Bal, B/F), else null'],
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
This is a photo (or PDF) of a supplier's purchase bill (tax invoice) for an Indian shop (any trade: spare parts, groceries, hardware, electricals, mobiles, textiles …). Read it and fill in the schema.

- Copy values exactly as printed. Never guess: if a value is missing, cut off or unreadable, use "" for text or null for a number, and set the related confidence to "low".
- Part numbers: copy character for character (keep dashes/spaces). Do not invent one from the description.
- Numbers: plain numbers without currency symbols or thousands separators. Quantities as counts (e.g. 2, not "2 Nos").
- Dates are day-first on Indian bills (05/11/26 = 5 November 2026). Return YYYY-MM-DD.
- GSTIN is 15 characters. Supplier = the seller who issued the bill, not the buyer ("Bill to"/"Consignee").
- Serial numbers: bills for batteries, inverters, mobiles … often print each unit's serial number in small text under the product line (e.g. EAE4447A406565). Put them in that line's "serials" (one entry per unit) — they are NOT separate product lines and NOT part of the description. [] when none are printed.
- Include every product line; skip sub-total, tax and total rows. Use "medium" or "low" confidence for any line where you had to interpret smudged or ambiguous text, and say why in "note".
- Hand-written bills and estimates: when the bill shows no GST at all (no GST %, no CGST/SGST/IGST, often titled "Estimate"), the amount written on each line is the final amount: put it in both taxable_amount and line_total, set gst_rate to 0, and unit_rate = amount ÷ qty. Read quantities with their unit carefully ("50 Lt" is 50, not 504).
- Old balance: many bills add the supplier's previous balance below this bill's total (O/B, Old Bal, Prev. Bal, B/F) and then show the sum. Put that previous balance in old_balance and keep it OUT of bill_total: bill_total is only this bill's goods.
- If this is not a bill, or it is too blurred, dark or cut off to read, set readable=false and explain in "problem".
TXT;

/**
 * Send the stored image to Claude and return the normalised extraction. A bill uploaded as a PDF is sent as
 * that PDF (every page, and its text when it has one) instead of the picture made from it.
 * $caller lets tests replace the API call: fn(string $bytes, string $mediaType): array (raw decoded JSON).
 */
function bill_extract(string $absPath, ?callable $caller = null, ?int $draftId = null): array
{
    $pdf = substr($absPath, 0, -4) . '.pdf';
    [$absPath, $type] = str_ends_with($absPath, '.jpg') && is_file($pdf) ? [$pdf, 'application/pdf'] : [$absPath, 'image/jpeg'];
    $bytes = @file_get_contents($absPath);
    if ($bytes === false) throw new BillExtractError('The stored bill photo could not be read.');
    $raw = $caller ? $caller($bytes, $type) : bill_call_claude($bytes, $type, $draftId);
    return bill_normalize($raw);
}

function bill_call_claude(string $bytes, string $mediaType = 'image/jpeg', ?int $draftId = null): array
{
    if ($why = ai_blocked_reason()) throw new BillExtractError($why . ' Until then, enter the bill by hand beside the photo.');
    if (!bill_ocr_configured()) {
        throw new BillExtractError('Bill reading is not set up (no Anthropic API key). You can still enter the bill by hand beside the photo.');
    }
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new BillExtractError('The Anthropic SDK is not installed (run composer install).');
    require_once $autoload;

    $client = new Anthropic\Client(apiKey: ANTHROPIC_API_KEY, requestOptions: ['timeout' => 120, 'maxRetries' => 2]);
    // If a safety classifier declines the request, Anthropic retries it on a fallback model. Haiku has no such fallback
    // (the request would be refused), so it is asked for only on the larger models.
    $fallback = str_contains(BILL_OCR_MODEL, 'haiku') ? [] : ['fallbacks' => 'default', 'betas' => ['server-side-fallback-2026-07-01']];
    try {
        $msg = $client->beta->messages->create(
            ...$fallback,
            model: BILL_OCR_MODEL,
            maxTokens: 16000,
            outputConfig: [
                'effort' => 'medium',
                'format' => ['type' => 'json_schema', 'schema' => bill_extraction_schema()],
            ],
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
        error_log('bill_scan: Anthropic API status error ' . get_class($e) . ' ' . $e->getCode() . ' ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 400));
        if (stripos($e->getMessage(), 'credit balance') !== false) {   // the Anthropic account has run out of credit
            throw new BillExtractError('Automatic bill reading is paused: the Anthropic account that reads bills has no credit left. Ask the administrator to add credit (console.anthropic.com → Plans & Billing). Until then, enter the bill by hand beside the photo.');
        }
        throw new BillExtractError('The bill-reading service returned an error. Press Retry, or enter the bill by hand.');
    } catch (Anthropic\Core\Exceptions\APIException $e) {
        error_log('bill_scan: Anthropic connection error ' . get_class($e));
        throw new BillExtractError('Could not reach the bill-reading service (network problem). Press Retry, or enter the bill by hand.');
    }

    ai_log_use('bill_read', BILL_OCR_MODEL, $msg->usage ?? null, $draftId);   // an answer was given: it is paid for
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
        'old_balance' => bill_num($raw['old_balance'] ?? null),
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
            'serials' => implode("\n", serials_parse(implode("\n", array_map('strval', array_filter((array) ($l['serials'] ?? []), 'is_scalar'))))),   // units' serial numbers printed on the line
            'confidence' => $flags ? 'low' : $lc,
            'flags' => $flags,
            'note' => bill_str($l['note'] ?? null, 300),
        ];
    }

    // The old balance must not be in this bill's total: when the total is the lines + the old balance, take it out.
    if ($d['old_balance'] !== null && abs($d['old_balance']) < 0.005) $d['old_balance'] = null;
    if ($d['old_balance'] !== null && $d['bill_total'] !== null && $d['lines']) {
        $lineSum = 0.0;
        foreach ($d['lines'] as $l) $lineSum += $l['line_total'] ?? ($l['taxable'] !== null ? $l['taxable'] * (1 + $l['gst'] / 100) : $l['qty'] * $l['rate'] * (1 + $l['gst'] / 100));
        if (abs($d['bill_total'] - $d['old_balance'] - $lineSum) <= max(2, $lineSum * 0.01)) $d['bill_total'] = round($d['bill_total'] - $d['old_balance'], 2);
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

/* ---- what each supplier calls our products (V053 supplier_item_names): learned when a scanned bill is saved */

function bill_memory_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { q("SELECT id FROM supplier_item_names LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

function bill_memory_key(string $pn, string $name): string
{
    return substr(norm_key(trim($pn . ' ' . $name)), 0, 190);
}

/** The product picked last time for this written name from this supplier (still active), or null. */
function bill_memory_get(int $supplierId, string $pn, string $name): ?int
{
    $k = bill_memory_key($pn, $name);
    if (!$supplierId || $k === '' || !bill_memory_ready()) return null;
    $id = scalar("SELECT m.item_id FROM supplier_item_names m JOIN items i ON i.id = m.item_id AND i.active = 1
                  WHERE m.supplier_id = ? AND m.name_key = ?", [$supplierId, $k]);
    return $id ? (int) $id : null;
}

/** Remember: this supplier's written name is our product $itemId (a later different pick replaces it). */
function bill_memory_learn(int $supplierId, string $pn, string $name, int $itemId): void
{
    $k = bill_memory_key($pn, $name);
    if (!$supplierId || !$itemId || $k === '' || !bill_memory_ready()) return;
    q("INSERT INTO supplier_item_names (supplier_id, name_key, bill_name, item_id) VALUES (?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE uses = IF(item_id = VALUES(item_id), uses + 1, 1), item_id = VALUES(item_id), bill_name = VALUES(bill_name)",
      [$supplierId, $k, mb_substr(trim($pn . ' ' . $name), 0, 255), $itemId]);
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
    $own = own_gstin();
    $gst = norm_key($ext['gstin'] ?? '');
    if ($own !== '' && $gst === $own) $gst = '';   // the buyer's (our own) GSTIN, read by mistake
    $phones = [];
    foreach (preg_split('/[,\/;]| or /', (string) ($ext['phone'] ?? '')) as $ph) {
        if ($p = phone_digits($ph)) $phones[] = $p;
    }
    $nm = norm_company($ext['name'] ?? '');
    $cands = [];
    foreach ($suppliers as $s) {
        $why = []; $score = 0.0;
        $sg = norm_key($s['gstin']);
        if ($own !== '' && $sg === $own) $sg = '';   // a supplier wrongly saved with our own GSTIN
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

/** The shop's own GSTIN (normalised), '' when not set. A supplier must never carry it. */
function own_gstin(): string
{
    return norm_key((string) setting('company_gstin', ''));
}

/**
 * Pack size in a product name, as ['ml', n] or ['g', n] — the LAST size given, so a case line
 * "(20X1 L)" / "(16X500 GM)" / "[4x(4.5L+0.5L Free)]" gives the unit pack (1 L, 500 g, 4.5 L). Null when none.
 */
function pack_size(string $name): ?array
{
    $s = strtoupper($name);
    $s = preg_replace('/\+\s*[\d.]+\s*(?:L|LTR|ML|KG|GMS?|G)\b\s*FREE/', ' ', $s);   // "+0.5L free" is not the pack
    if (!preg_match_all('/(\d+(?:\.\d+)?)\s*(LITRES?|LTRS?|LT|L|ML|KGS?|KG|GMS?|GRAMS?|GM|G)\b/', $s, $m, PREG_SET_ORDER)) return null;
    [$n, $u] = [(float) end($m)[1], end($m)[2]];
    if ($n <= 0) return null;
    return match (true) {
        str_starts_with($u, 'ML') => ['ml', $n],
        str_starts_with($u, 'L') => ['ml', $n * 1000],
        str_starts_with($u, 'K') => ['g', $n * 1000],
        default => ['g', $n],
    };
}

/** Words of a product name for matching: upper case, hyphen/slash joined words split, sizes and case counts dropped. */
function name_tokens(string $name): array
{
    $s = strtoupper($name);
    $s = preg_replace('/\b\d+\s*X\s*[\d.]+(\s*X\s*[\d.]+)*\s*(LITRES?|LTRS?|LT|L|ML|KGS?|GMS?|GM|G|EA)?\b/', ' ', $s);   // 20X1 L, 12x8x125ml
    $s = preg_replace('/\b\d+(?:\.\d+)?\s*(LITRES?|LTRS?|LT|L|ML|KGS?|KG|GMS?|GRAMS?|GM|G)\b/', ' ', $s);                  // 500 GM, 1LTR
    $t = array_filter(preg_split('/[^A-Z0-9]+/', $s), fn($w) => $w !== '' && !in_array($w, ['FREE', 'EA', 'NOS', 'PCS', 'PKT', 'THE', 'AND', 'WITH', 'FOR', 'T'], true));
    return array_values(array_unique($t));
}

/**
 * How well a bill line's words fit a product's words, 0..1. Words also match when the other side writes them
 * joined or split ("TAKE-OFF" / "TAKEOFF" / "TAKE OFF"). Brand words are added from the item's brand.
 */
function token_score(array $line, array $item): float
{
    if (!$line || !$item) return 0.0;
    $join = function (array $t): array { $o = $t; for ($i = 0; $i + 1 < count($t); $i++) $o[] = $t[$i] . $t[$i + 1]; return $o; };
    $li = $join($line); $it = $join($item);
    $hitL = count(array_filter($line, fn($w) => in_array($w, $it, true)));
    $hitI = count(array_filter($item, fn($w) => in_array($w, $li, true)));
    $p = $hitL / count($line); $r = $hitI / count($item);
    return $p + $r > 0 ? round(2 * $p * $r / ($p + $r), 3) : 0.0;
}

/** Known brands named in a text (a bill line, or the supplier's name such as "S.G.J. Distributors - Veedol Division"). */
function brands_in(string $text): array
{
    $brands = array_column(all("SELECT DISTINCT brand FROM items WHERE active = 1 AND brand IS NOT NULL AND brand <> ''"), 'brand');
    $words = name_tokens($text);
    $out = [];
    foreach ($brands as $b) {
        $bt = name_tokens($b);
        if ($bt && strlen($bt[0]) >= 3 && in_array($bt[0], $words, true)) $out[] = $b;   // first word of the brand ("VEEDOL", "CASTROL")
    }
    return $out;
}

/**
 * Item candidates for one bill line, best first. Auto-selects on an exact part-number match, a unique match that
 * differs only in spacing/punctuation/case, or — for bills without part numbers — a clear name match of the same
 * brand and pack size. $context['supplier_name'] (as printed on the bill) helps find the brand.
 */
function match_item(array $line, ?array $items = null, array $context = []): array
{
    $pn = (string) ($line['pn'] ?? '');
    $key = norm_key($pn);
    $lname = (string) ($line['name'] ?? '');
    $brands = array_unique(array_merge(brands_in($lname), $lname !== '' || $pn !== '' ? brands_in((string) ($context['supplier_name'] ?? '')) : []));
    if ($items === null) {
        $items = [];
        $sql = []; $params = [];
        foreach (['part_number', 'mfr_part_no'] as $col) {   // our VEN code, or the supplier's / maker's part no.
            if ($pn !== '') { $sql[] = "$col = ?"; $params[] = $pn; }
            if ($key !== '') {
                $sql[] = "UPPER(REPLACE(REPLACE(REPLACE(REPLACE($col,'-',''),' ',''),'.',''),'/','')) = ?"; $params[] = $key;
                if (strlen($key) >= 4) { $sql[] = "$col LIKE ?"; $params[] = '%' . substr($pn, 0, 4) . '%'; }
            }
        }
        $words = array_filter(name_tokens($lname), fn($w) => strlen($w) >= 3 && !ctype_digit($w));
        foreach (array_slice(array_values($words), 0, 5) as $w) { $sql[] = 'name LIKE ?'; $params[] = '%' . $w . '%'; }
        foreach ($brands as $b) { $sql[] = 'brand = ?'; $params[] = $b; }
        if ($sql) {
            $items = all("SELECT id, part_number, mfr_part_no, name, brand, hsn_code, gst_rate, purchase_price, sale_price, mrp, stock_qty
                          FROM items WHERE active = 1 AND (" . implode(' OR ', $sql) . ") LIMIT 300", $params);
        }
    }
    $nm = strtolower(trim($lname));
    $lt = name_tokens($lname);
    $lsize = pack_size($lname);
    $cands = [];
    foreach ($items as $it) {
        $why = ''; $score = 0.0; $byName = false;
        $pns = array_values(array_filter([(string) $it['part_number'], (string) ($it['mfr_part_no'] ?? '')], 'strlen'));
        $exact = $pn !== '' && array_filter($pns, fn($x) => strcasecmp($x, $pn) === 0);
        $loose = $key !== '' && array_filter($pns, fn($x) => norm_key($x) === $key);
        if ($exact) { $score = 1.0; $why = 'part number matches'; }
        elseif ($loose) { $score = 0.95; $why = 'part number matches (ignoring spaces/dashes)'; }
        else {
            $brandHit = ($it['brand'] ?? '') !== '' && in_array($it['brand'], $brands, true);
            $itTokens = array_values(array_diff(name_tokens($it['name']), $brandHit ? name_tokens($it['brand']) : []));
            $sim = max(name_similarity($nm, strtolower($it['name'])), token_score(array_values(array_diff($lt, $brandHit ? name_tokens($it['brand']) : [])), $itTokens));
            $isize = pack_size($it['name']);
            $sizeSame = $lsize && $isize && $lsize[0] === $isize[0] && abs($lsize[1] - $isize[1]) < 0.001;
            $sizeDiff = $lsize && $isize && !$sizeSame;
            if ($sim >= 0.4) {
                $byName = true;
                $score = $sim * 0.7 + ($brandHit ? 0.1 : 0) + ($sizeSame ? 0.15 : 0) - ($sizeDiff ? 0.3 : 0);
                $bits = ['name ' . round($sim * 100) . '%'];
                if ($brandHit) $bits[] = 'brand ' . $it['brand'];
                if ($sizeSame) $bits[] = 'same pack size';
                if ($sizeDiff) $bits[] = 'different pack size';
                $why = implode(', ', $bits);
            }
            if ($key !== '' && strlen($key) >= 4 && array_filter($pns, fn($x) => str_contains(norm_key($x), $key))) { $score = max($score, 0.6); $why = 'part number contains ' . $pn; $byName = false; }
            $score = max(0.0, min(0.94, $score));
            // name + brand + pack size all agree (or neither has a pack size and the name is nearly the same)
            $it['_sure'] = $byName && $brandHit && $sim >= 0.6 && ($sizeSame || (!$lsize && !$isize && $sim >= 0.9));
        }
        if ($score > 0.05) $cands[] = ['id' => (int) $it['id'], 'part_number' => $it['part_number'], 'name' => $it['name'],
            'brand' => $it['brand'] ?? null, 'stock_qty' => $it['stock_qty'] ?? null,
            'purchase_price' => $it['purchase_price'] ?? 0, 'sale_price' => $it['sale_price'] ?? 0, 'mrp' => $it['mrp'] ?? 0,
            'hsn_code' => $it['hsn_code'] ?? null, 'gst_rate' => $it['gst_rate'] ?? null,
            'score' => round($score, 3), 'why' => $why, 'sure' => !empty($it['_sure'])];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
    $cands = array_slice($cands, 0, 6);
    $selected = null;
    if ($cands && $cands[0]['score'] >= 0.95 && (count($cands) === 1 || $cands[1]['score'] < 0.95)) {
        $selected = $cands[0]['id'];
    } elseif ($cands && $cands[0]['sure'] && (count($cands) === 1 || !$cands[1]['sure'] || $cands[0]['score'] - $cands[1]['score'] >= 0.1)) {
        $selected = $cands[0]['id'];
    }
    return ['candidates' => $cands, 'selected' => $selected];
}

/**
 * Warnings for one bill line against the product it is matched to (never blocking):
 * price up/down against the last purchase price, cost with GST at or above the MRP / selling price,
 * and an HSN that differs from the product's (saving would change the product's HSN).
 */
function bill_line_warnings(array $line, ?array $item): array
{
    if (!$item) return [];
    $w = [];
    $rate = (float) ($line['rate'] ?? 0);
    $gst = (float) ($line['gst'] ?? 0);
    $last = (float) ($item['purchase_price'] ?? 0);
    if ($rate > 0 && $last > 0) {
        $ch = ($rate - $last) / $last * 100;
        if (abs($ch) >= 10) $w[] = sprintf('Price %s %d%%: last cost ₹%s → now ₹%s (with GST)', $ch > 0 ? 'up' : 'down', round(abs($ch)), money(with_gst($last, $gst)), money(with_gst($rate, $gst)));
    }
    $cost = $rate * (1 + $gst / 100);
    $mrp = (float) ($item['mrp'] ?? 0); $sale = (float) ($item['sale_price'] ?? 0);
    if ($rate > 0 && $mrp > 0 && $cost >= $mrp * 0.95) $w[] = sprintf('Cost with GST ₹%s is %s the MRP ₹%s — check the selling price', money($cost), $cost > $mrp ? 'above' : 'close to', money($mrp));
    elseif ($rate > 0 && $sale > 0 && $rate >= $sale) $w[] = sprintf('Cost ₹%s is %s your selling price ₹%s (both with GST)', money($cost), $rate > $sale ? 'above' : 'equal to', money(with_gst($sale, $gst)));   // sale_price is stored before GST
    $bh = preg_replace('/\D/', '', (string) ($line['hsn'] ?? '')); $ih = preg_replace('/\D/', '', (string) ($item['hsn_code'] ?? ''));
    if ($bh !== '' && $ih !== '' && !str_starts_with($bh, $ih) && !str_starts_with($ih, $bh)) {
        $w[] = "HSN on the bill $bh, product has $ih — saving will change the product's HSN to $bh";
    } elseif ($bh === '' && $ih !== '' && !in_array(strlen($ih), [4, 6, 8], true)) {
        $w[] = "The product's HSN $ih looks wrong (" . strlen($ih) . ' digits) — please check it';
    }
    return $w;
}

/**
 * GSTIN problems for the review screen: the bill reader picked up the shop's own GSTIN (the buyer's) as the
 * supplier's, or the chosen supplier has the shop's own GSTIN saved.
 */
function bill_gstin_warnings(?array $data, ?int $supplierId): array
{
    $own = own_gstin();
    if ($own === '') return [];
    $w = [];
    if ($data && norm_key($data['supplier']['gstin'] ?? '') === $own) {
        $w[] = 'The GSTIN read as the supplier\'s (' . $own . ') is YOUR shop\'s GSTIN — that is the buyer\'s GSTIN on the bill. It was ignored when finding the supplier; check the supplier below.';
    }
    if ($supplierId && ($s = one("SELECT name, gstin FROM suppliers WHERE id = ?", [$supplierId])) && norm_key($s['gstin']) === $own) {
        $w[] = 'Supplier "' . $s['name'] . '" has your shop\'s own GSTIN saved. Edit the supplier and put their real GSTIN (or clear it).';
    }
    return $w;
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
        // the rate box is the rate BEFORE discount; the discount box is a % of qty × rate, or ₹ off the line (disc_type = amt).
        // The purchase keeps one net rate per unit (after discount): rate = (qty × rate − discount) ÷ qty.
        $qty = num($P['qty'][$i] ?? 0); $grate = num($P['rate'][$i] ?? 0);
        $disc = max(0, num($P['disc'][$i] ?? 0)); $dtype = ($P['disc_type'][$i] ?? '') === 'amt' ? 'amt' : 'pct';
        $off = $dtype === 'amt' ? $disc : round($qty * $grate * min($disc, 100) / 100, 2);
        $net = $disc > 0 && $qty > 0 ? round(($qty * $grate - $off) / $qty, 4) : $grate;
        $lines[] = [
            'pn'    => trim((string) $pn),
            'name'  => trim((string) ($P['name'][$i] ?? '')),
            'hsn'   => trim((string) ($P['hsn'][$i] ?? '')),
            'qty'   => $qty,
            'rate'  => $net,                                   // net per unit (after discount, before GST): what is saved
            'grate' => $grate, 'disc' => $disc, 'disc_type' => $dtype, 'disc_off' => $off,   // as typed (shown again after a check)
            'gst'   => num($P['gst'][$i] ?? 0),
            'sell'  => num($P['sell'][$i] ?? 0),
            'mrp'   => num($P['mrp'][$i] ?? 0),
            'match' => (string) ($P['match'][$i] ?? ''),
            'flags' => array_values(array_filter(explode('|', (string) ($P['flags'][$i] ?? '')))),
            'note'  => (string) ($P['lnote'][$i] ?? ''),
            'serials' => (string) ($P['serials'][$i] ?? ''),   // battery … serial numbers (products with "Has serial numbers")
            'has_sn' => (string) ($P['has_sn'][$i] ?? ''),     // the "has serial numbers" tick: '1' / '0', '' = not asked
            'bname' => trim((string) ($P['bname'][$i] ?? '')),   // the name as read from the bill (to remember the product picked)
        ];
    }
    // the bill's own discount (before the taxable subtotal): % of the lines, or ₹ — spread over the lines' net rates
    $bdisc = max(0, num($P['bill_disc'] ?? 0)); $bdtype = ($P['bill_disc_type'] ?? '') === 'amt' ? 'amt' : 'pct';
    $sub = 0.0;
    foreach ($lines as $l) $sub += max(0, $l['qty']) * $l['rate'];
    $boff = $sub > 0 ? round(min($sub, $bdtype === 'amt' ? $bdisc : $sub * min($bdisc, 100) / 100), 2) : 0.0;
    if ($boff > 0) {
        $k = ($sub - $boff) / $sub;
        foreach ($lines as &$l) { $l['rate'] = round($l['rate'] * $k, 4); }
        unset($l);
    }
    $optNum = fn($k) => (isset($P[$k]) && trim((string) $P[$k]) !== '') ? num($P[$k]) : null;
    return [
        'bill_disc' => $bdisc, 'bill_disc_type' => $bdtype, 'bill_disc_off' => $boff,
        'supplier_choice' => (string) ($P['supplier_choice'] ?? ''),
        'new_supplier' => [
            'name' => trim((string) ($P['ns_name'] ?? '')), 'gstin' => strtoupper(trim((string) ($P['ns_gstin'] ?? ''))),
            'phone' => trim((string) ($P['ns_phone'] ?? '')), 'address' => trim((string) ($P['ns_address'] ?? '')),
            'legal_name' => trim((string) ($P['ns_legal_name'] ?? '')),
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
            elseif (own_gstin() !== '' && norm_key($ns['gstin']) === own_gstin()) $errors[] = 'GSTIN ' . $ns['gstin'] . ' is your own shop\'s GSTIN (the buyer on the bill), not the supplier\'s. Enter the supplier\'s GSTIN or leave it empty.';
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
    if (($f['bill_disc'] ?? 0) > 100 && ($f['bill_disc_type'] ?? 'pct') === 'pct') $errors[] = 'The bill discount cannot be more than 100 %.';
    $lines = [];
    $newPns = []; $newNames = [];
    foreach ($f['lines'] as $i => $l) {
        $n = $i + 1;
        if ($l['pn'] === '' && $l['name'] === '' && $l['qty'] <= 0) continue;   // blank row
        if ($l['qty'] <= 0) $errors[] = "Line $n: enter a quantity above zero.";
        if ($l['qty'] > 99999) $errors[] = "Line $n: quantity {$l['qty']} looks wrong.";
        if ($l['rate'] < 0) $errors[] = "Line $n: rate cannot be negative.";
        if (($l['disc'] ?? 0) > 0 && ($l['disc_type'] ?? 'pct') === 'pct' && $l['disc'] > 100) $errors[] = "Line $n: the discount cannot be more than 100 %.";
        elseif (($l['disc'] ?? 0) > 0 && ($l['disc_off'] ?? 0) > $l['qty'] * ($l['grate'] ?? $l['rate']) + 0.005) $errors[] = "Line $n: the discount ₹" . money($l['disc_off']) . " is more than the line (qty × rate).";
        if ($l['rate'] > 9999999 || $l['sell'] > 9999999 || $l['mrp'] > 9999999) $errors[] = "Line $n: an amount is too large — please check it.";
        if ($l['gst'] < 0 || $l['gst'] > 28) $errors[] = "Line $n: GST % must be between 0 and 28.";
        $line = ['pn' => $l['pn'], 'name' => $l['name'] !== '' ? $l['name'] : $l['pn'], 'hsn' => $l['hsn'],
            'qty' => $l['qty'], 'rate' => $l['rate'], 'gst' => $l['gst'], 'sell' => $l['sell'], 'mrp' => $l['mrp'],
            'serials' => (string) ($l['serials'] ?? ''), 'bname' => (string) ($l['bname'] ?? ''),
            'has_serial' => in_array($l['has_sn'] ?? '', ['0', '1'], true) ? (int) $l['has_sn'] : null];
        $label = $l['pn'] !== '' ? $l['pn'] : mb_strimwidth($line['name'], 0, 40, '…');
        if ($l['match'] === 'new') {
            // bills without part numbers: the new product gets its own code; the supplier's part no. (if any) is kept too
            if ($line['name'] === '') $errors[] = "Line $n: enter the description for the new item.";
            if ($l['pn'] !== '' && find_item_by_pn($l['pn'])) {
                $errors[] = "Line $n: part number {$l['pn']} already exists in stock — choose that item instead of creating a new one.";
            }
            if ($l['pn'] !== '' && isset($newPns[strtoupper($l['pn'])])) $errors[] = "Line $n: part number {$l['pn']} is set to be created twice — use one line, or match the second to the first.";
            if ($l['pn'] === '' && isset($newNames[mb_strtoupper($line['name'])])) $errors[] = "Line $n: \"{$line['name']}\" is set to be created twice — use one line, or match the second to the first.";
            if ($l['pn'] !== '') $newPns[strtoupper($l['pn'])] = true; else $newNames[mb_strtoupper($line['name'])] = true;
            $line['new_item'] = true;
        } elseif (ctype_digit($l['match']) && ($it = one("SELECT id, part_number FROM items WHERE id = ?", [(int) $l['match']]))) {
            $line['item_id'] = (int) $l['match'];
            if ($line['pn'] === '') $line['pn'] = $it['part_number'];   // bill had no part number: the product's own code
        } else {
            $errors[] = "Line $n ($label): choose which stock item this is, or choose \"Create new item\".";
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
            ] + (supplier_legal_ready() ? ['legal_name' => mb_substr((string) ($ns['legal_name'] ?? ''), 0, 200) ?: null] : []));
            party_map_new('supplier', (int) $supplierId);
        }
        $notes = trim($f['notes'] . ' [Entered from bill photo #' . $draftId . ']');
        $purchaseId = create_purchase([
            'supplier_id' => $supplierId, 'bill_no' => $f['bill_no'], 'bill_date' => $f['bill_date'],
            'other_charges' => $f['other_charges'], 'paid_amount' => $f['paid_amount'], 'pay_mode' => $f['pay_mode'],
            'notes' => mb_substr($notes, 0, 400), 'lines' => $chk['lines'],
        ], $userId, false);
        // remember what this supplier calls each product (new products too: the saved lines come back in the same order)
        $saved = array_column(all("SELECT item_id FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$purchaseId]), 'item_id');
        foreach ($chk['lines'] as $k => $l) {
            $item = !empty($l['item_id']) ? (int) $l['item_id'] : (count($saved) === count($chk['lines']) ? (int) $saved[$k] : 0);
            if ($l['bname'] !== '' && $item) bill_memory_learn((int) $supplierId, '', $l['bname'], $item);
        }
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
    $supId = (int) ($sm['selected'] ?: $preSupplier);
    $lines = [];
    foreach ($d['lines'] ?? [] as $l) {
        $mem = bill_memory_get($supId, (string) $l['pn'], (string) $l['name']);   // picked for this written name last time
        $m = $mem ? ['selected' => $mem] : match_item($l, null, ['supplier_name' => (string) ($sup['name'] ?? '')]);
        // the bill's discount %: shown as rate before discount + "x %" (the net rate stays the one read from the bill)
        $hasDisc = (float) ($l['discount'] ?? 0) > 0 && ($l['unit_rate'] ?? null) !== null;
        $lines[] = ['pn' => $l['pn'], 'name' => $l['name'], 'hsn' => $l['hsn'], 'qty' => $l['qty'], 'rate' => $l['rate'],
            'grate' => $hasDisc ? (float) $l['unit_rate'] : $l['rate'], 'disc' => $hasDisc ? (float) $l['discount'] : 0, 'disc_type' => 'pct',
            'gst' => $l['gst'], 'sell' => 0, 'mrp' => 0, 'match' => $m['selected'] ? (string) $m['selected'] : '',
            'flags' => $l['flags'], 'note' => (string) ($l['note'] ?? ''), 'serials' => (string) ($l['serials'] ?? ''),
            'bname' => trim($l['pn'] . ' ' . $l['name']), 'memo' => (bool) $mem];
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
