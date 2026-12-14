<?php
/**
 * Photos on a sales bill (V051, table invoice_files): a battery's warranty card, the fitted part, the customer's slip …
 * Added while billing (website New bill / Quick Bill, app new bill) or later on the bill page / app bill screen.
 * Kept as resized JPEG in the database (party_file_jpeg), shown only to signed-in users who may see the bill.
 */
require_once __DIR__ . '/party_files.php';   // party_file_jpeg()

const BILL_FILES_PER_BILL = 10;

function bill_files_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT id FROM invoice_files LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Photos of a bill (without the image data). */
function bill_files(int $invoiceId): array
{
    if (!bill_files_ready() || $invoiceId <= 0) return [];
    return all("SELECT id, title, width, height, bytes, created_at FROM invoice_files WHERE invoice_id = ? ORDER BY id", [$invoiceId]);
}

/** Saves one picture file on the bill. Throws a readable message. */
function bill_file_add(int $invoiceId, string $tmp, string $title, ?int $userId): int
{
    if (!bill_files_ready()) throw new RuntimeException('Bill photos need a database update: run php tools/migrate.php.');
    if ((int) scalar("SELECT COUNT(*) FROM invoice_files WHERE invoice_id = ?", [$invoiceId]) >= BILL_FILES_PER_BILL) {
        throw new RuntimeException('At most ' . BILL_FILES_PER_BILL . ' photos on a bill.');
    }
    $j = party_file_jpeg($tmp);
    return insert('invoice_files', ['invoice_id' => $invoiceId, 'title' => mb_substr($title !== '' ? $title : 'photo.jpg', 0, 150),
        'width' => $j['width'], 'height' => $j['height'], 'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $userId]);
}

/** A "data:image/…;base64,…" picture (from the app) on the bill. */
function bill_file_add_data(int $invoiceId, string $dataUrl, ?int $userId): int
{
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) throw new RuntimeException('The photo did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'bph');
    try { file_put_contents($tmp, $bin); return bill_file_add($invoiceId, $tmp, 'photo.jpg', $userId); }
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

/**
 * "Photos (warranty card …)" picker for a bill form — the form needs enctype="multipart/form-data".
 * $form: id of the form the input belongs to (Quick Bill posts a hidden form).
 */
function bill_files_input_html(string $form = ''): string
{
    return bill_files_ready() ? photo_box_html('bill_photos[]', BILL_FILES_PER_BILL, 'Add photo (warranty card …)', 'Saved with the bill — e.g. the battery\'s warranty card.', $form) : '';
}
