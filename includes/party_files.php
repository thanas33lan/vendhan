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

// ------------------------------------------------------------------ customer's shop: one photo + where it is (map)

/** The customer's shop photo (party_files kind 'shop', the newest one) without the image data, or null. */
function party_shop_photo(string $type, int $id): ?array
{
    if (!party_files_ready() || $id <= 0) return null;
    return one("SELECT id, width, height, bytes, created_at FROM party_files WHERE party_type = ? AND party_id = ? AND kind = 'shop' ORDER BY id DESC LIMIT 1",
               [$type, $id]) ?: null;
}

/** Saves a photo file as the shop photo (the old one goes). Throws a readable message. */
function party_shop_photo_set(string $type, int $id, string $tmp, int $userId): int
{
    if (!party_files_ready()) throw new RuntimeException('Shop photos need a database update: run php tools/migrate.php.');
    $j = party_file_jpeg($tmp);
    q("DELETE FROM party_files WHERE party_type = ? AND party_id = ? AND kind = 'shop'", [$type, $id]);
    return insert('party_files', ['party_type' => $type, 'party_id' => $id, 'kind' => 'shop', 'title' => 'shop-photo.jpg', 'mime' => 'image/jpeg',
                                  'width' => $j['width'], 'height' => $j['height'], 'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $userId]);
}

/** Saves a "data:image/…;base64,…" picture (from the app) as the shop photo. */
function party_shop_photo_set_data(string $type, int $id, string $dataUrl, int $userId): int
{
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) throw new RuntimeException('The shop photo did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The shop photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'shop');
    try { file_put_contents($tmp, $bin); return party_shop_photo_set($type, $id, $tmp, $userId); }
    finally { @unlink($tmp); }
}

function party_shop_photo_delete(string $type, int $id): void
{
    if (party_files_ready()) q("DELETE FROM party_files WHERE party_type = ? AND party_id = ? AND kind = 'shop'", [$type, $id]);
}

/** customers.latitude / longitude exist (V044)? Until then the location is simply not shown or saved. */
function customer_geo_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try { q("SELECT latitude, longitude FROM customers LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; }
    }
    return $ok;
}

/** Latitude / longitude typed or picked → [lat, lng] (both null = no location). Throws on a wrong value. Accepts "lat, lng" in the first box. */
function geo_clean($lat, $lng): array
{
    $lat = trim((string) $lat); $lng = trim((string) $lng);
    if ($lng === '' && preg_match('/^(-?\d+(?:\.\d+)?)\s*[, ]\s*(-?\d+(?:\.\d+)?)$/', $lat, $m)) [$lat, $lng] = [$m[1], $m[2]];   // pasted "11.0168, 76.9558"
    if ($lat === '' && $lng === '') return [null, null];
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180 || ((float) $lat == 0 && (float) $lng == 0)) {
        throw new RuntimeException('Location: enter latitude (−90 to 90) and longitude (−180 to 180), e.g. 11.0168 and 76.9558.');
    }
    return [round((float) $lat, 7), round((float) $lng, 7)];
}

/** Google Maps link for a location. */
function geo_map_url($lat, $lng): string
{
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(rtrim(rtrim((string) $lat, '0'), '.') . ',' . rtrim(rtrim((string) $lng, '0'), '.'));
}

/** The "Shop photo" + "Shop location" boxes for the website's customer form (form needs enctype="multipart/form-data"). */
function customer_shop_fields_html(int $id, array $c): string
{
    $photo = party_shop_photo('customer', $id);
    $geo = customer_geo_ready();
    ob_start(); ?>
    <div class="col-md-6">
      <label class="form-label">Shop photo</label>
      <div class="d-flex align-items-center gap-2 flex-wrap" data-shop-photo>
        <?php if ($photo): $src = url('admin/party/file.php?id=' . $photo['id']); ?>
          <a href="<?= e($src) ?>" target="_blank" data-sp-old><img src="<?= e($src) ?>&thumb=1" alt="Shop photo" style="height:72px;border-radius:8px;border:1px solid #ddd"></a>
        <?php endif; ?>
        <img alt="" data-sp-new style="height:72px;border-radius:8px;border:1px solid #ddd;display:none">
        <label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-camera"></i> <?= $photo ? 'Change photo' : 'Add shop photo' ?>
          <input type="file" name="shop_photo" accept="image/*" capture="environment" class="d-none"></label>
        <?php if ($photo): ?><label class="small text-muted mb-0"><input type="checkbox" name="shop_photo_remove" value="1"> Remove</label><?php endif; ?>
      </div>
    </div>
    <div class="col-md-6">
      <label class="form-label">Shop location</label>
      <?php if (!$geo): ?>
        <div class="small text-muted"><i class="bi bi-geo-alt"></i> Shop location needs a database update: run <code>php tools/migrate.php</code>.</div>
      <?php else: ?>
        <div class="input-group input-group-sm" data-shop-geo>
          <input class="form-control" name="latitude" inputmode="decimal" placeholder="Latitude e.g. 11.0168" value="<?= e((string) ($c['latitude'] ?? '')) ?>">
          <input class="form-control" name="longitude" inputmode="decimal" placeholder="Longitude e.g. 76.9558" value="<?= e((string) ($c['longitude'] ?? '')) ?>">
          <button class="btn btn-outline-primary" type="button" data-geo-here title="Use where this phone / computer is now"><i class="bi bi-crosshair"></i> Current location</button>
        </div>
        <div class="small text-muted mt-1" data-geo-note>
          <?php if (!empty($c['latitude'])): ?><a href="<?= e(geo_map_url($c['latitude'], $c['longitude'])) ?>" target="_blank"><i class="bi bi-map"></i> Open in Maps</a> · <?php endif; ?>
          At the customer's shop press <b>Current location</b>, or type / paste the latitude and longitude.</div>
      <?php endif; ?>
    </div>
    <script>
    (() => {
      const root = document.currentScript.parentElement;
      const inp = root.querySelector('input[name="shop_photo"]'), prev = root.querySelector('[data-sp-new]');
      inp && inp.addEventListener('change', () => {   // shrink phone photos in the browser first (the server takes 2 MB a file)
        const f = inp.files[0]; if (!f || !/^image\//.test(f.type)) return;
        const img = new Image(), u = URL.createObjectURL(f);
        img.onload = () => {
          const k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
          c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
          const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
          URL.revokeObjectURL(u);
          c.toBlob(b => {
            if (b) { try { const dt = new DataTransfer(); dt.items.add(new File([b], 'shop.jpg', { type: 'image/jpeg' })); inp.files = dt.files; } catch (e) {} }
            prev.src = URL.createObjectURL(b || f); prev.style.display = '';
            const old = root.querySelector('[data-sp-old]'); if (old) old.style.display = 'none';
          }, 'image/jpeg', 0.82);
        };
        img.src = u;
      });
      const here = root.querySelector('[data-geo-here]');
      here && here.addEventListener('click', () => {
        const note = root.querySelector('[data-geo-note]'), la = root.querySelector('[name="latitude"]'), lo = root.querySelector('[name="longitude"]');
        if (!navigator.geolocation) { note.textContent = 'This browser cannot tell the location — type the latitude and longitude.'; return; }
        here.disabled = true; note.textContent = 'Finding the current location…';
        navigator.geolocation.getCurrentPosition(p => {
          la.value = p.coords.latitude.toFixed(7); lo.value = p.coords.longitude.toFixed(7); here.disabled = false;
          note.innerHTML = 'Location set (accuracy about ' + Math.round(p.coords.accuracy) + ' m) — saved when you press Save. <a target="_blank" href="https://www.google.com/maps/search/?api=1&query=' + la.value + ',' + lo.value + '">Check on map</a>';
        }, e => {
          here.disabled = false;
          note.textContent = (e.code === 1 ? 'Location permission was refused' : 'Could not find the location') + ' — type the latitude and longitude instead.';
        }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
      });
    })();
    </script>
    <?php return (string) ob_get_clean();
}
