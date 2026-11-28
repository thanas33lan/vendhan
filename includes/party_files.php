<?php
/**
 * Photos of old records behind an opening balance (old credit-book pages, old ledger …) for customers and suppliers.
 * Kept in table party_files (V026) as resized JPEG: private (served only to signed-in users by
 * admin/party/file.php) and part of the daily database backup. The browser shrinks photos before upload
 * (party_files_input_html), the server checks and resizes them again here.
 */
require_once __DIR__ . '/functions.php';

const PARTY_FILE_MAX_PX = 2000;          // longest side kept
const PARTY_FILE_MAX_UPLOAD = 15 << 20;  // what we accept from the browser (it already shrinks them)
const PARTY_FILES_PER_PARTY = 30;

function party_files_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT id FROM party_files LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Photos of a party (without the image data). */
function party_files(string $type, int $id, string $kind = 'opening'): array
{
    if (!party_files_ready()) return [];
    return all("SELECT id, title, width, height, bytes, created_at FROM party_files WHERE party_type = ? AND party_id = ? AND kind = ? ORDER BY id",
               [$type, $id, $kind]);
}

/** Image upload → JPEG bytes, longest side PARTY_FILE_MAX_PX, turned upright (EXIF). Throws a readable message. */
function party_file_jpeg(string $tmp): array
{
    if (!is_file($tmp) || filesize($tmp) === 0) throw new RuntimeException('The photo did not arrive — try again.');
    if (filesize($tmp) > PARTY_FILE_MAX_UPLOAD) throw new RuntimeException('The photo is too big (over 15 MB).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) throw new RuntimeException('Only photos (JPG, PNG, WEBP) can be added.');
    $img = @imagecreatefromstring((string) file_get_contents($tmp));
    if (!$img) throw new RuntimeException('This photo could not be read.');
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $rot = [3 => 180, 6 => -90, 8 => 90][(int) ((@exif_read_data($tmp))['Orientation'] ?? 1)] ?? 0;
        if ($rot) { $r = imagerotate($img, $rot, 0); if ($r) { imagedestroy($img); $img = $r; } }
    }
    [$w, $h] = [imagesx($img), imagesy($img)];
    $k = min(1, PARTY_FILE_MAX_PX / max($w, $h));
    if ($k < 1) {
        $nw = (int) round($w * $k); $nh = (int) round($h * $k);
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img); $img = $dst; [$w, $h] = [$nw, $nh];
    } elseif ($mime !== 'image/jpeg') {   // flatten transparency on white
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopy($dst, $img, 0, 0, 0, 0, $w, $h);
        imagedestroy($img); $img = $dst;
    }
    ob_start(); imagejpeg($img, null, 82); $data = (string) ob_get_clean();
    imagedestroy($img);
    return ['data' => $data, 'width' => $w, 'height' => $h];
}

/**
 * Save the photos posted in $_FILES[$field] (multiple) for a party. Returns [saved count, error messages].
 */
function party_files_save_upload(string $type, int $id, string $field, int $userId, string $kind = 'opening'): array
{
    if (!party_files_ready() || empty($_FILES[$field]['name'])) return [0, []];
    $f = $_FILES[$field];
    $names = (array) $f['name']; $tmps = (array) $f['tmp_name']; $errs = (array) $f['error'];
    $have = (int) scalar("SELECT COUNT(*) FROM party_files WHERE party_type = ? AND party_id = ? AND kind = ?", [$type, $id, $kind]);
    $saved = 0; $problems = [];
    foreach ($names as $i => $name) {
        if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE || $name === '') continue;
        $label = mb_substr(basename((string) $name), 0, 150);
        if ($have + $saved >= PARTY_FILES_PER_PARTY) { $problems[] = 'At most ' . PARTY_FILES_PER_PARTY . ' photos — ' . $label . ' was not added.'; continue; }
        if ($errs[$i] !== UPLOAD_ERR_OK) {
            $problems[] = $label . ': ' . (in_array($errs[$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too big for the server' : 'upload failed');
            continue;
        }
        try {
            if (!is_uploaded_file($tmps[$i])) throw new RuntimeException('upload failed');
            $j = party_file_jpeg($tmps[$i]);
            insert('party_files', ['party_type' => $type, 'party_id' => $id, 'kind' => $kind, 'title' => $label, 'mime' => 'image/jpeg',
                                   'width' => $j['width'], 'height' => $j['height'], 'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $userId]);
            $saved++;
        } catch (Throwable $e) {
            $problems[] = $label . ': ' . $e->getMessage();
        }
    }
    return [$saved, $problems];
}

/** Remove the ticked photos (ids) of this party. */
function party_files_delete(string $type, int $id, array $fileIds): int
{
    $ids = array_values(array_filter(array_map('intval', $fileIds)));
    if (!$ids || !party_files_ready()) return 0;
    return q("DELETE FROM party_files WHERE party_type = ? AND party_id = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")",
             [$type, $id, ...$ids])->rowCount();
}

/** Thumbnails of a party's photos (click = full size in a new tab). $removable: tick boxes named remove_file[]. */
function party_files_thumbs_html(array $files, bool $removable = false): string
{
    if (!$files) return '';
    ob_start(); ?>
    <div class="pf-thumbs">
      <?php foreach ($files as $f): $src = url('admin/party/file.php?id=' . $f['id']); ?>
        <div class="pf-thumb">
          <a href="<?= e($src) ?>" target="_blank" title="<?= e(($f['title'] ?: 'Photo') . ' · added ' . date('d-M-Y', strtotime($f['created_at']))) ?>"><img src="<?= e($src) ?>&thumb=1" alt="" loading="lazy"></a>
          <?php if ($removable): ?><label class="pf-del" title="Remove this photo when saving"><input type="checkbox" name="remove_file[]" value="<?= (int) $f['id'] ?>"> <i class="bi bi-trash3"></i></label><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php return (string) ob_get_clean();
}

/** The "photos of old records" box for the customer / supplier form (needs enctype="multipart/form-data"). */
function party_files_input_html(string $type, int $id): string
{
    if (!party_files_ready()) {
        return '<div class="small text-muted"><i class="bi bi-image"></i> Photos of old records need a database update: run <code>php tools/migrate.php</code>.</div>';
    }
    $files = $id ? party_files($type, $id) : [];
    ob_start(); ?>
    <div class="pf-box">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-camera"></i> Add photos of old records
          <input type="file" name="opening_files[]" accept="image/*" multiple class="d-none" data-pf-input></label>
        <span class="small text-muted" data-pf-note>Old credit book / ledger pages behind this opening balance — for reference.</span>
      </div>
      <div class="pf-new" data-pf-new></div>
      <?= party_files_thumbs_html($files, true) ?>
    </div>
    <script>
    // Photos are shrunk in the browser first (phone photos are 3–6 MB; the server takes 2 MB a file).
    (() => {
      const inp = document.currentScript.parentElement.querySelector('[data-pf-input]'), box = document.currentScript.parentElement.querySelector('[data-pf-new]');
      const note = document.currentScript.parentElement.querySelector('[data-pf-note]');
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
        const files = [...inp.files]; if (!files.length) return;
        note.textContent = 'Preparing ' + files.length + ' photo' + (files.length > 1 ? 's' : '') + '…';
        const out = await Promise.all(files.map(shrink));
        try { const dt = new DataTransfer(); out.forEach(f => dt.items.add(f)); inp.files = dt.files; } catch (e) {}
        box.innerHTML = out.map(f => `<span class="pf-chip"><img src="${URL.createObjectURL(f)}" alt=""></span>`).join('');
        note.textContent = out.length + ' photo' + (out.length > 1 ? 's' : '') + ' ready — saved when you press Save.';
      });
    })();
    </script>
    <?php return (string) ob_get_clean();
}
