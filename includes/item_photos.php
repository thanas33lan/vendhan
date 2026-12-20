<?php
/**
 * Product photos (up to ITEM_PHOTOS_MAX per product), shown and managed on the product page (admin/items/edit.php,
 * product.php) and saved from the app (New product → Fill from a photo keeps the label photo).
 * Table item_images (made by V050, kept when the online shop was taken out). Files: assets/uploads[/c/<code>]/products/*.webp
 * Nothing runs without the table: item_photos_ready() is false and the card stays hidden.
 */

const ITEM_PHOTOS_MAX = 3;
const ITEM_THUMB_PX = 240;   // long side of the list thumbnail (<photo>.t.webp next to the photo)

function item_photos_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'item_images'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function item_photo_dir(): string { return UPLOADS_REL . '/products'; }

/** Public URL of a photo file (cache-busted), '' when it is missing. */
function item_photo_url(string $rel): string
{
    if ($rel === '' || str_contains($rel, '..') || !str_starts_with($rel, item_photo_dir() . '/')) return '';
    $f = APP_ROOT . '/' . $rel;
    return is_file($f) ? url($rel) . '?v=' . filemtime($f) : '';
}

/** Thumbnail file of a photo: x.webp → x.t.webp */
function item_thumb_rel(string $rel): string { return preg_replace('/\.webp$/', '.t.webp', $rel); }

/** URL of a photo's thumbnail; photos saved before thumbnails existed fall back to the photo itself. */
function item_thumb_url(string $rel): string
{
    return item_photo_url(item_thumb_rel($rel)) ?: item_photo_url($rel);
}

/** Main photo of each of these products: [item_id => file]. Pack sizes share the photos of their first size (group_id). */
function item_main_photos(array $items): array
{
    if (!$items || !item_photos_ready()) return [];
    $key = fn($it) => (int) (is_array($it) ? (($it['group_id'] ?? null) ?: $it['id']) : $it);
    $heads = array_values(array_unique(array_map($key, $items)));
    $first = [];
    foreach (array_chunk($heads, 500) as $chunk) {
        foreach (all("SELECT item_id, file FROM item_images WHERE item_id IN (" . implode(',', $chunk) . ") ORDER BY item_id, sort, id") as $r) {
            $first[(int) $r['item_id']] ??= (string) $r['file'];
        }
    }
    $out = [];
    foreach ($items as $it) { $k = $key($it); if (isset($first[$k])) $out[is_array($it) ? (int) $it['id'] : (int) $it] = $first[$k]; }
    return $out;
}

/** The product's photos, main one first. */
function item_photos(int $itemId): array
{
    return item_photos_ready() ? all("SELECT * FROM item_images WHERE item_id = ? ORDER BY sort, id", [$itemId]) : [];
}

/**
 * Re-encode a picture file to WEBP (checked with getimagesize, drawn again with GD: nothing but the picture is kept),
 * at most $maxPx on the long side. Returns [relative path, null] or [null, error].
 */
function item_photo_from_file(string $path, int $maxPx = 1200): array
{
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return [null, 'use a JPG, PNG, WEBP or GIF picture'];
    if ($info[0] * $info[1] > 40_000_000) return [null, 'picture is too big (over 40 megapixels)'];
    $src = @imagecreatefromstring((string) file_get_contents($path));
    if (!$src) return [null, 'that file is not a readable picture'];
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {          // phone photos: honour rotation
        $or = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        if ($or === 3) $src = imagerotate($src, 180, 0); elseif ($or === 6) $src = imagerotate($src, -90, 0); elseif ($or === 8) $src = imagerotate($src, 90, 0);
    }
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = APP_ROOT . '/' . item_photo_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'could not create ' . item_photo_dir() . ' (is assets/uploads writable?)'];
    $rel = item_photo_dir() . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(5)) . '.webp';
    if (!@imagewebp($dst, APP_ROOT . '/' . $rel, 82)) return [null, 'could not save the picture'];
    @chmod(APP_ROOT . '/' . $rel, 0644);
    $tk = min(1, ITEM_THUMB_PX / max($nw, $nh));   // small copy for lists (product list, app's Stock)
    $tw = max(1, (int) round($nw * $tk)); $th = max(1, (int) round($nh * $tk));
    $t = imagecreatetruecolor($tw, $th);
    imagealphablending($t, false); imagesavealpha($t, true);
    imagefill($t, 0, 0, imagecolorallocatealpha($t, 255, 255, 255, 127));
    imagecopyresampled($t, $dst, 0, 0, 0, 0, $tw, $th, $nw, $nh);
    if (@imagewebp($t, APP_ROOT . '/' . item_thumb_rel($rel), 78)) @chmod(APP_ROOT . '/' . item_thumb_rel($rel), 0644);
    return [$rel, null];
}

/** Adds a picture file to a product (last place). Returns null or an error to show. */
function item_photo_add(int $itemId, string $tmp): ?string
{
    if (!item_photos_ready()) return 'product photos need a database update';
    if ((int) scalar("SELECT COUNT(*) FROM item_images WHERE item_id = ?", [$itemId]) >= ITEM_PHOTOS_MAX) return 'at most ' . ITEM_PHOTOS_MAX . ' photos per product';
    [$rel, $err] = item_photo_from_file($tmp);
    if (!$rel) return $err;
    $sort = (int) scalar("SELECT COALESCE(MAX(sort) + 1, 0) FROM item_images WHERE item_id = ?", [$itemId]);
    insert('item_images', ['item_id' => $itemId, 'file' => $rel, 'sort' => min(120, $sort), 'source' => 'upload']);
    return null;
}

/** Adds a "data:image/…;base64,…" picture (from the app). Returns null or an error. */
function item_photo_add_data(int $itemId, string $dataUrl): ?string
{
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) return 'the photo did not arrive';
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') return 'the photo did not arrive';
    $tmp = tempnam(sys_get_temp_dir(), 'iph');
    try { file_put_contents($tmp, $bin); return item_photo_add($itemId, $tmp); }
    finally { @unlink($tmp); }
}

/** A photo as JPG (opens everywhere, white behind a cut-out product); null when the file is missing or not readable. */
function item_photo_jpg(string $rel): ?string
{
    if (item_photo_url($rel) === '') return null;
    $src = @imagecreatefromstring((string) file_get_contents(APP_ROOT . '/' . $rel));
    if (!$src) return null;
    $w = imagesx($src); $h = imagesy($src); $dst = imagecreatetruecolor($w, $h);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagealphablending($dst, true);
    imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
    ob_start(); imagejpeg($dst, null, 92); return (string) ob_get_clean();
}

/** File name of a product's photo number $n, without the ending: "BATTERY 35AH", "BATTERY 35AH (2)". */
function item_photo_name(string $product, int $n = 1): string
{
    $s = trim(mb_substr(trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '-', $product)), 0, 90), ' .-') ?: 'product';
    return $s . ($n > 1 ? " ($n)" : '');
}

/** ZIP file (its temporary path; the caller deletes it) with the photos as JPG. $photos: [{file, name (product)}]. Null when there are none. */
function item_photos_zip(array $photos): ?string
{
    $zip = tempnam(sys_get_temp_dir(), 'iphz'); $tmp = []; $used = [];
    $z = new ZipArchive();
    if ($z->open($zip, ZipArchive::OVERWRITE) !== true) { @unlink($zip); throw new RuntimeException('Cannot make the ZIP file.'); }
    foreach ($photos as $p) {
        $jpg = item_photo_jpg((string) $p['file']); if ($jpg === null) continue;
        for ($n = 1; isset($used[mb_strtolower($name = item_photo_name((string) $p['name'], $n))]); $n++);
        $used[mb_strtolower($name)] = true;
        file_put_contents($tmp[] = $t = tempnam(sys_get_temp_dir(), 'iphj'), $jpg);   // on disk: many photos do not fill the memory
        $z->addFile($t, $name . '.jpg'); $z->setCompressionName($name . '.jpg', ZipArchive::CM_STORE);
    }
    $ok = $tmp ? $z->close() : null;
    foreach ($tmp as $t) @unlink($t);
    if (!$ok) { @unlink($zip); if ($ok === null) return null; throw new RuntimeException('Cannot make the ZIP file.'); }
    return $zip;
}

/** Removes a photo of this product; its file goes too unless another product uses the same file. */
function item_photo_delete(int $itemId, int $photoId): void
{
    $p = one("SELECT * FROM item_images WHERE id = ? AND item_id = ?", [$photoId, $itemId]);
    if (!$p) return;
    q("DELETE FROM item_images WHERE id = ?", [$photoId]);
    if (!scalar("SELECT 1 FROM item_images WHERE file = ? LIMIT 1", [$p['file']])
        && str_starts_with((string) $p['file'], item_photo_dir() . '/') && !str_contains((string) $p['file'], '..')) {
        @unlink(APP_ROOT . '/' . $p['file']);
        @unlink(APP_ROOT . '/' . item_thumb_rel((string) $p['file']));
    }
}

/** All photos of a product (the product is deleted). */
function item_photos_drop(int $itemId): void
{
    if (!item_photos_ready()) return;
    foreach (item_photos($itemId) as $p) item_photo_delete($itemId, (int) $p['id']);
}

/** Make this photo the product's main (first) picture. */
function item_photo_to_front(int $itemId, int $photoId): void
{
    $ids = array_map('intval', array_column(all("SELECT id FROM item_images WHERE item_id = ? ORDER BY sort, id", [$itemId]), 'id'));
    if (!in_array($photoId, $ids, true)) return;
    $ids = array_merge([$photoId], array_values(array_diff($ids, [$photoId])));
    foreach ($ids as $n => $id) q("UPDATE item_images SET sort = ? WHERE id = ?", [$n, $id]);
}

/** Handles the Photos card's form (photo_action = add / del / main), then comes back to $back. Call before the page's own POST. */
function item_photos_handle_post(int $itemId, string $back): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !post('photo_action') || !$itemId || !item_photos_ready()) return;
    need('items.edit');   // the product page also opens for logins that may only look
    $a = (string) post('photo_action');
    if ($a === 'add') {
        $f = $_FILES['photos'] ?? null;
        $n = 0; $errs = [];
        foreach ((array) ($f['tmp_name'] ?? []) as $k => $tmp) {
            if (($f['error'][$k] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            if (($f['error'][$k] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) { $errs[] = ($f['name'][$k] ?? 'photo') . ': upload failed'; continue; }
            $err = item_photo_add($itemId, $tmp);
            if ($err) $errs[] = ($f['name'][$k] ?? 'photo') . ': ' . $err; else $n++;
        }
        if ($n) flash($n . ' photo' . ($n > 1 ? 's' : '') . ' added.');
        foreach ($errs as $er) flash(e($er), 'danger');
        if (!$n && !$errs) flash('Choose a photo first.', 'warning');
    } elseif ($a === 'del') {
        item_photo_delete($itemId, (int) post('photo_id'));
        flash('Photo removed.');
    } elseif ($a === 'main') {
        item_photo_to_front($itemId, (int) post('photo_id'));
        flash('Main photo changed.');
    }
    redirect($back);
}

/** The Photos card on the product page: the photos (main first, ☆ = make main, 🗑 = remove), then a + tile until the limit. */
function item_photos_card_html(int $itemId): string
{
    if (!$itemId || !item_photos_ready()) return '';
    $photos = item_photos($itemId);
    $canAdd = count($photos) < ITEM_PHOTOS_MAX;
    ob_start(); ?>
<div class="card mt-3">
  <div class="card-header py-2 d-flex justify-content-between align-items-center">
    <h6 class="mb-0"><i class="bi bi-images"></i> Photos</h6><small class="text-muted"><?= count($photos) ?> of <?= ITEM_PHOTOS_MAX ?><?= count($photos) > 1 ? ' · the first is the main photo' : '' ?><?php if (count($photos) > 1): ?> · <a href="<?= url('admin/items/photos.php?id=' . $itemId) ?>"><i class="bi bi-download"></i> Download all</a><?php endif; ?></small></div>
  <div class="card-body">
    <div class="iphotos">
      <?php foreach ($photos as $n => $p): $src = item_photo_url((string) $p['file']); ?>
      <div class="iph">
        <a href="<?= e($src) ?>" target="_blank"><img src="<?= e(item_thumb_url((string) $p['file'])) ?>" alt="" loading="lazy"></a>
        <?php if ($n === 0 && count($photos) > 1): ?><span class="iph-main">Main</span><?php endif; ?>
        <div class="iph-btns">
          <a class="btn btn-sm btn-light" href="<?= url('admin/items/photos.php?id=' . $itemId . '&photo=' . (int) $p['id']) ?>" title="Download"><i class="bi bi-download"></i></a>
          <?php if ($n > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="photo_action" value="main"><input type="hidden" name="photo_id" value="<?= (int) $p['id'] ?>">
            <button class="btn btn-sm btn-light" title="Make main photo"><i class="bi bi-star"></i></button></form><?php endif; ?>
          <form method="post" onsubmit="return confirm('Remove this photo?')"><?= csrf_field() ?><input type="hidden" name="photo_action" value="del"><input type="hidden" name="photo_id" value="<?= (int) $p['id'] ?>">
            <button class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-trash"></i></button></form>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if ($canAdd): ?>
      <form method="post" enctype="multipart/form-data" class="iph iph-add" title="Add a photo">
        <?= csrf_field() ?><input type="hidden" name="photo_action" value="add">
        <label><i class="bi bi-plus-lg"></i><span><?= $photos ? 'Add another' : 'Add photo' ?></span>
          <input type="file" name="photos[]" accept="image/*" hidden onchange="if (this.files.length) { this.closest('label').classList.add('busy'); this.form.submit(); }"></label>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php return (string) ob_get_clean();
}

/** Photos picked in a New product form (inputs new_photos[]): saved after the product. Returns errors to show. */
function item_photos_save_new(int $itemId): array
{
    $f = $_FILES['new_photos'] ?? null; $errs = [];
    if (!$f || !item_photos_ready()) return [];
    foreach ((array) ($f['tmp_name'] ?? []) as $k => $tmp) {
        if (($f['error'][$k] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        if (($f['error'][$k] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) { $errs[] = ($f['name'][$k] ?? 'photo') . ': upload failed'; continue; }
        if ($err = item_photo_add($itemId, $tmp)) $errs[] = ($f['name'][$k] ?? 'photo') . ': ' . $err;
    }
    return $errs;
}

/** Photo tiles inside a New product form: pick one, it shows, a + tile comes back until the limit (the form needs multipart). */
function item_photos_new_html(): string
{
    if (!item_photos_ready()) return '';
    ob_start(); ?>
<div class="col-12">
  <label class="form-label mb-1"><i class="bi bi-images"></i> Photos <small class="text-muted">— up to <?= ITEM_PHOTOS_MAX ?>, the first is the main photo</small></label>
  <div class="iphotos" data-newphotos data-max="<?= ITEM_PHOTOS_MAX ?>"></div>
</div>
<script>
(() => {
  const box = document.currentScript.previousElementSibling.querySelector('[data-newphotos]'), max = +box.dataset.max;
  const plus = () => {
    if (box.querySelectorAll('.iph:not(.iph-add)').length >= max || box.querySelector('.iph-add')) return;
    const t = document.createElement('div'); t.className = 'iph iph-add';
    t.innerHTML = '<label><i class="bi bi-plus-lg"></i><span>' + (box.children.length ? 'Add another' : 'Add photo') + '</span><input type="file" name="new_photos[]" accept="image/*" hidden></label>';
    const inp = t.querySelector('input');
    inp.onchange = () => {
      if (!inp.files.length) return;
      t.className = 'iph';
      t.innerHTML = '<a><img alt=""></a><div class="iph-btns"><button type="button" class="btn btn-sm btn-light text-danger" title="Remove"><i class="bi bi-trash"></i></button></div>';
      t.appendChild(inp);   // the chosen file goes with the form
      t.querySelector('img').src = URL.createObjectURL(inp.files[0]);
      t.querySelector('button').onclick = () => { t.remove(); plus(); };
      plus();
    };
    box.appendChild(t);
  };
  plus();
})();
</script>
<?php return (string) ob_get_clean();
}
