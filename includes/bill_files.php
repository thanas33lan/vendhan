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
 * $form: id of the form the input belongs to (Quick Bill posts a hidden form). Photos are shrunk in the browser first.
 */
function bill_files_input_html(string $form = ''): string
{
    if (!bill_files_ready()) return '';
    ob_start(); ?>
    <div class="bf-box d-flex flex-wrap align-items-center gap-2">
      <label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-camera"></i> Add photo (warranty card …)
        <input type="file" name="bill_photos[]" accept="image/*" multiple class="d-none" data-bf-input<?= $form !== '' ? ' form="' . e($form) . '"' : '' ?>></label>
      <span class="small text-muted" data-bf-note>Saved with the bill — e.g. the battery's warranty card.</span>
      <span class="d-flex gap-1" data-bf-new></span>
    </div>
    <script>
    (() => {
      const root = document.currentScript.parentElement.querySelector('.bf-box') || document.currentScript.previousElementSibling;
      const inp = root.querySelector('[data-bf-input]'), box = root.querySelector('[data-bf-new]'), note = root.querySelector('[data-bf-note]');
      const shrink = f => new Promise(res => {
        if (!/^image\//.test(f.type)) return res(f);
        const img = new Image(), u = URL.createObjectURL(f);
        img.onload = () => {
          const k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
          c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
          const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
          URL.revokeObjectURL(u);
          c.toBlob(b => res(b ? new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f), 'image/jpeg', 0.82);
        };
        img.onerror = () => { URL.revokeObjectURL(u); res(f); };
        img.src = u;
      });
      inp.addEventListener('change', async () => {
        const files = [...inp.files].slice(0, <?= BILL_FILES_PER_BILL ?>); if (!files.length) { box.innerHTML = ''; return; }
        note.textContent = 'Preparing…';
        const out = await Promise.all(files.map(shrink));
        try { const dt = new DataTransfer(); out.forEach(f => dt.items.add(f)); inp.files = dt.files; } catch (e) {}
        box.innerHTML = out.map(f => `<img src="${URL.createObjectURL(f)}" alt="" style="height:40px;border-radius:6px;border:1px solid #ddd">`).join('');
        note.textContent = out.length + ' photo' + (out.length > 1 ? 's' : '') + ' — saved with the bill.';
      });
    })();
    </script>
    <?php return (string) ob_get_clean();
}
