<?php
/**
 * Photos on a sales bill (V051, table invoice_files): a battery's warranty card, the fitted part, the customer's slip …
 * Added while billing (website New bill / Quick Bill, app new bill) or later on the bill page / app bill screen.
 * Kept as resized JPEG in the database (party_file_jpeg), shown only to signed-in users who may see the bill.
 * A PDF (app 1.58: the customer's order, a company's invoice …) is kept in the same table as it came; its data starts with %PDF-.
 */
require_once __DIR__ . '/party_files.php';   // party_file_jpeg()

const BILL_FILES_PER_BILL = 10;
const BILL_FILE_PDF_MAX = 8 * 1024 * 1024;   // our own cap for a PDF; PHP's limits may be lower

/** Largest PDF this server takes, in bytes. $encoded: sent by the app as text (base64), a third bigger on the way. */
function bill_file_pdf_max(bool $encoded = false): int
{
    $post = ini_parse_quantity(ini_get('post_max_size') ?: '8M') ?: PHP_INT_MAX;   // 0 = no limit
    return (int) min(BILL_FILE_PDF_MAX, $encoded ? $post * 0.7 : min(ini_parse_quantity(ini_get('upload_max_filesize') ?: '2M'), $post));
}

function bill_file_is_pdf(string $data): bool { return str_starts_with($data, '%PDF-'); }

/** The bytes of an uploaded PDF, from its first %PDF- on; null = not a PDF. Throws when it is too big. */
function bill_file_pdf_bytes(string $tmp): ?string
{
    $at = strpos((string) file_get_contents($tmp, false, null, 0, 1024), '%PDF-');
    if ($at === false || (new finfo(FILEINFO_MIME_TYPE))->buffer((string) file_get_contents($tmp, false, null, $at, 4096)) !== 'application/pdf') return null;
    if (filesize($tmp) > BILL_FILE_PDF_MAX) throw new RuntimeException('The PDF is too big (over ' . (BILL_FILE_PDF_MAX >> 20) . ' MB).');
    return (string) file_get_contents($tmp, false, null, $at);
}

/** A picture or PDF file, checked and ready to keep: ['data', 'width', 'height', 'mime']. Throws a readable message. */
function file_photo_or_pdf(string $tmp): array
{
    if (is_file($tmp) && ($pdf = bill_file_pdf_bytes($tmp)) !== null) return ['data' => $pdf, 'width' => null, 'height' => null, 'mime' => 'application/pdf'];
    if (is_file($tmp) && filesize($tmp) > 0 && !str_starts_with((string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp), 'image/')) throw new RuntimeException('Only photos (JPG, PNG, WEBP) and PDFs can be added.');
    return party_file_jpeg($tmp) + ['mime' => 'image/jpeg'];
}

/** A "data:image/…;base64,…" picture or "data:application/pdf;base64,…" from the app, as a file for $save(tmp, name). */
function file_from_data_url(string $dataUrl, string $name, callable $save): int
{
    if (!preg_match('#^data:(?:image/(?:jpeg|png|webp)|application/pdf);base64,#', $dataUrl, $m)) throw new RuntimeException('The file did not arrive. Try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The file did not arrive. Try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'att');
    try { file_put_contents($tmp, $bin); return $save($tmp, $name !== '' ? basename($name) : (str_contains($m[0], 'pdf') ? 'file.pdf' : 'photo.jpg')); }
    finally { @unlink($tmp); }
}

/** Every file posted in $_FILES[$field] (multiple) through $save(tmp, name). Returns [saved count, problems]. */
function upload_each(string $field, callable $save): array
{
    if (empty($_FILES[$field]['name'])) return [0, []];
    $f = $_FILES[$field]; $saved = 0; $problems = [];
    foreach ((array) $f['name'] as $i => $name) {
        $err = ((array) $f['error'])[$i] ?? UPLOAD_ERR_NO_FILE; $tmp = ((array) $f['tmp_name'])[$i] ?? '';
        if ($err === UPLOAD_ERR_NO_FILE || $name === '') continue;
        $label = mb_substr(basename((string) $name), 0, 150);
        try {
            if ($err !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too big for the server' : 'upload failed');
            if (!is_uploaded_file($tmp)) throw new RuntimeException('upload failed');
            $save($tmp, $label);
            $saved++;
        } catch (Throwable $e) { $problems[] = $label . ': ' . $e->getMessage(); }
    }
    return [$saved, $problems];
}

/** Sends a kept photo (small with $thumb) or PDF to the browser / the phone's viewer. */
function file_photo_or_pdf_out(string $data, string $name, bool $thumb = false): never
{
    $pdf = bill_file_is_pdf($data);
    if (!$pdf) $data = bill_file_jpeg_bytes($data, $thumb);
    header('Content-Type: ' . ($pdf ? 'application/pdf' : 'image/jpeg'));
    header('Content-Length: ' . strlen($data));
    header('Content-Disposition: inline; filename="' . (preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'file') . ($pdf ? '.pdf' : '.jpg') . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, ' . ($pdf ? 'no-store' : 'max-age=86400'));
    echo $data;
    exit;
}

function bill_files_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT id FROM invoice_files LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Photos and PDFs of a bill (without the data); pdf = 1 for a PDF. */
function bill_files(int $invoiceId): array
{
    if (!bill_files_ready() || $invoiceId <= 0) return [];
    return all("SELECT id, title, width, height, bytes, created_at, LEFT(data, 5) = 0x255044462D AS pdf FROM invoice_files WHERE invoice_id = ? ORDER BY id", [$invoiceId]);
}

/** Saves one picture or PDF file on the bill. Throws a readable message. */
function bill_file_add(int $invoiceId, string $tmp, string $title, ?int $userId): int
{
    if (!bill_files_ready()) throw new RuntimeException('Bill photos need a database update: run php tools/migrate.php.');
    if ((int) scalar("SELECT COUNT(*) FROM invoice_files WHERE invoice_id = ?", [$invoiceId]) >= BILL_FILES_PER_BILL) {
        throw new RuntimeException('At most ' . BILL_FILES_PER_BILL . ' photos on a bill.');
    }
    if (($pdf = bill_file_pdf_bytes($tmp)) !== null)
        return insert('invoice_files', ['invoice_id' => $invoiceId, 'title' => mb_substr($title !== '' ? $title : 'file.pdf', 0, 150), 'bytes' => strlen($pdf), 'data' => $pdf, 'created_by' => $userId]);
    if (is_file($tmp) && filesize($tmp) > 0 && !str_starts_with((string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp), 'image/')) throw new RuntimeException('Only photos (JPG, PNG, WEBP) and PDFs can be added.');
    $j = party_file_jpeg($tmp);
    return insert('invoice_files', ['invoice_id' => $invoiceId, 'title' => mb_substr($title !== '' ? $title : 'photo.jpg', 0, 150),
        'width' => $j['width'], 'height' => $j['height'], 'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $userId]);
}

/** A "data:image/…;base64,…" picture or "data:application/pdf;base64,…" (from the app) on the bill. */
function bill_file_add_data(int $invoiceId, string $dataUrl, ?int $userId, string $name = ''): int
{
    if (!preg_match('#^data:(?:image/(?:jpeg|png|webp)|application/pdf);base64,#', $dataUrl, $m)) throw new RuntimeException('The photo did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'bph');
    try { file_put_contents($tmp, $bin); return bill_file_add($invoiceId, $tmp, $name !== '' ? basename($name) : (str_contains($m[0], 'pdf') ? 'file.pdf' : 'photo.jpg'), $userId); }
    finally { @unlink($tmp); }
}

/** The photos posted in $_FILES[$field] (multiple). Returns [saved count, problems]. */
function bill_files_save_upload(int $invoiceId, string $field, ?int $userId): array
{
    if (!bill_files_ready() || empty($_FILES[$field]['name'])) return [0, []];
    $f = $_FILES[$field];
    $names = (array) $f['name']; $tmps = (array) $f['tmp_name']; $errs = (array) $f['error'];
    $saved = 0; $problems = [];
    foreach ($names as $i => $name) {
        if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || $name === '') continue;
        $label = mb_substr(basename((string) $name), 0, 150);
        try {
            if ($errs[$i] !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($errs[$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too big for the server' : 'upload failed');
            if (!is_uploaded_file($tmps[$i])) throw new RuntimeException('upload failed');
            bill_file_add($invoiceId, $tmps[$i], $label, $userId);
            $saved++;
        } catch (Throwable $e) {
            $problems[] = $label . ': ' . $e->getMessage();
        }
    }
    return [$saved, $problems];
}

function bill_file_delete(int $invoiceId, int $fileId): bool
{
    return bill_files_ready() && q("DELETE FROM invoice_files WHERE invoice_id = ? AND id = ?", [$invoiceId, $fileId])->rowCount() > 0;
}

/** All photos of a bill go with it (bill cancelled). */
function bill_files_drop(int $invoiceId): void
{
    if (bill_files_ready()) q("DELETE FROM invoice_files WHERE invoice_id = ?", [$invoiceId]);
}

/** JPEG bytes of a photo, $thumb = small preview (longest side 320 px). */
function bill_file_jpeg_bytes(string $data, bool $thumb): string
{
    if (!$thumb) return $data;
    $img = @imagecreatefromstring($data);
    if (!$img) return $data;
    $k = min(1, 320 / max(imagesx($img), imagesy($img)));
    $t = imagescale($img, max(1, (int) round(imagesx($img) * $k)), -1, IMG_BICUBIC);
    ob_start(); imagejpeg($t ?: $img, null, 75); return (string) ob_get_clean();
}

/** Sends a PDF kept on a bill to the browser / the phone's viewer. */
function bill_file_pdf_out(array $f, array $inv): never
{
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($f['data']));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $inv['invoice_no'] . '-' . $f['id']) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $f['data'];
    exit;
}

/**
 * "Photos (warranty card …)" picker for a bill form — the form needs enctype="multipart/form-data".
 * $form: id of the form the input belongs to (Quick Bill posts a hidden form).
 */
function bill_files_input_html(string $form = ''): string
{
    return bill_files_ready() ? photo_box_html('bill_photos[]', BILL_FILES_PER_BILL, 'Add photo / PDF (warranty card …)', 'Saved with the bill — e.g. the battery\'s warranty card.', $form, bill_file_pdf_max()) : '';
}
