<?php
/**
 * Online shop: product photos. List of products with their photo count; one product (?id=): its photos (make main,
 * remove), upload the shop's own photos, or pick free pictures with no copyright (public domain / CC0, Openverse) —
 * optionally for every product of the same category that has no photo yet. See includes/shop.php.
 */
$PAGE_TITLE = 'Product Photos';
$NAV = 'shopphotos';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/shop.php';
need('shop.photos');
if (!shop_ready()) {
    echo '<div class="alert alert-warning">Product photos need a database update first: run <code>php tools/migrate.php</code> on the server (it takes a backup).</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

$id = (int) get('id');
$item = $id ? one("SELECT * FROM items WHERE id = ?", [$id]) : null;
if ($id && !$item) { flash('Product not found', 'danger'); redirect('admin/shop/photos.php'); }
$back = 'admin/shop/photos.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $item) {
    $act = (string) post('action');
    $room = fn() => SHOP_MAX_PHOTOS - shop_photo_count($id);
    if ($act === 'upload') {
        $f = $_FILES['photos'] ?? null;
        $n = 0; $errs = [];
        if ($f && is_array($f['name'])) {
            foreach ($f['name'] as $k => $name) {
                if (($f['error'][$k] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                if ($room() <= 0) { $errs[] = 'At most ' . SHOP_MAX_PHOTOS . ' photos per product — remove one first.'; break; }
                if ($f['error'][$k] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$k])) { $errs[] = e($name) . ': upload failed.'; continue; }
                if ($f['size'][$k] > 10 * 1024 * 1024) { $errs[] = e($name) . ': over 10 MB.'; continue; }
                [$rel, $err] = shop_image_from_file($f['tmp_name'][$k]);
                if (!$rel) { $errs[] = e($name) . ': ' . e($err); continue; }
                shop_add_photo($id, $rel, ['source' => 'upload']);
                $n++;
            }
        }
        if ($n) flash($n . ' photo' . ($n > 1 ? 's' : '') . ' added.');
        foreach ($errs as $er) flash($er, 'danger');
        if (!$n && !$errs) flash('Choose a photo first.', 'warning');
    } elseif ($act === 'free') {
        $ids = array_slice(array_values(array_unique(array_filter((array) post('pick', []), 'is_string'))), 0, SHOP_MAX_PHOTOS);
        $saved = [];
        foreach ($ids as $pid) {
            if ($room() <= 0) { flash('At most ' . SHOP_MAX_PHOTOS . ' photos per product.', 'warning'); break; }
            try {
                $pic = free_photo_get($pid);
                if (!$pic) { flash('A picture could not be used (not public domain / CC0, or gone).', 'warning'); continue; }
                $saved[] = free_photo_save($id, $pic);
            } catch (Throwable $e) { flash('Picture not saved: ' . e($e->getMessage()), 'danger'); }
        }
        if ($saved) flash(count($saved) . ' free picture' . (count($saved) > 1 ? 's' : '') . ' added.');
        // the same pictures for the other products of this category that have no photo yet
        if ($saved && post('whole_cat') && trim((string) $item['category']) !== '') {
            $others = array_column(all("SELECT i.id FROM items i WHERE i.active = 1 AND i.category = ? AND i.id <> ?
                                        AND NOT EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)", [$item['category'], $id]), 'id');
            $rows = all("SELECT * FROM item_images WHERE id IN (" . implode(',', array_map('intval', $saved)) . ") ORDER BY sort, id");
            foreach ($others as $oid) foreach ($rows as $r) shop_add_photo((int) $oid, $r['file'], $r);
            if ($others) flash('Also added to ' . count($others) . ' other product' . (count($others) > 1 ? 's' : '') . ' in ' . e($item['category']) . ' without a photo.', 'info');
        }
    } elseif ($act === 'delete' && ($pid = (int) post('photo_id'))) {
        if (scalar("SELECT 1 FROM item_images WHERE id = ? AND item_id = ?", [$pid, $id])) { shop_delete_photo($pid); flash('Photo removed.'); }
    } elseif ($act === 'main' && ($pid = (int) post('photo_id'))) {
        if (scalar("SELECT 1 FROM item_images WHERE id = ? AND item_id = ?", [$pid, $id])) { shop_photo_to_front($pid); flash('Main photo changed.'); }
    }
    $qs = trim((string) post('fq')) !== '' ? '&fq=' . rawurlencode((string) post('fq')) : '';
    redirect($back . $qs);
}

if (!$item):
    /* ---------------------------------------------------------------- list */
    $q = trim((string) get('q'));
    $f = in_array(get('f'), ['none', 'with', 'all'], true) ? get('f') : 'none';
    $where = ['i.active = 1']; $p = [];
    if ($q !== '') { $where[] = '(i.name LIKE :a OR i.part_number LIKE :b OR i.category LIKE :c OR i.brand LIKE :d OR i.mfr_part_no LIKE :e)'; $p = ['a' => "%$q%", 'b' => "%$q%", 'c' => "%$q%", 'd' => "%$q%", 'e' => "%$q%"]; }
    $cnt = "(SELECT COUNT(*) FROM item_images im WHERE im.item_id = i.id)";
    if ($f === 'none') $where[] = "$cnt = 0"; elseif ($f === 'with') $where[] = "$cnt > 0";
    $rows = all("SELECT i.id, i.part_number, i.name, i.brand, i.category, i.stock_qty, i.mrp, $cnt AS photos FROM items i WHERE " . implode(' AND ', $where) . " ORDER BY i.category, i.name LIMIT 300", $p);
    $thumbs = shop_images(array_column(array_filter($rows, fn($r) => $r['photos'] > 0), 'id'));
    $stats = one("SELECT COUNT(*) AS total, SUM($cnt > 0) AS done FROM items i WHERE i.active = 1");
    $cats = all("SELECT i.category, COUNT(*) AS n FROM items i WHERE i.active = 1 AND i.category IS NOT NULL AND i.category <> '' AND $cnt = 0 GROUP BY i.category ORDER BY n DESC LIMIT 12");
?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Product Photos <span class="text-muted fs-6">· <?= (int) $stats['done'] ?> of <?= (int) $stats['total'] ?> products have a photo</span></h4>
  <a class="btn btn-outline-secondary" href="<?= url('shop.php') ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i> Open the shop</a>
</div>
<div class="alert alert-light border small"><i class="bi bi-info-circle"></i> Up to <?= SHOP_MAX_PHOTOS ?> photos per product. Best: your own photo of the real part (phone photo is fine).
  Or pick <b>free pictures with no copyright</b> (public domain / CC0) — the shop shows them as “Representative picture” with their credit.
  <?php if ($cats): ?><br>Categories with the most products without a photo (open one product, pick pictures, tick “all of this category”):
  <?php foreach ($cats as $c): ?><a class="badge bg-secondary-subtle text-dark text-decoration-none me-1" href="<?= url('admin/shop/photos.php?f=none&q=' . rawurlencode($c['category'])) ?>"><?= e($c['category']) ?> · <?= (int) $c['n'] ?></a><?php endforeach; ?><?php endif; ?></div>
<div class="card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-center">
    <div class="col-md-5"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Name, part number, category, brand"></div>
    <div class="col-md-3"><select class="form-select" name="f" onchange="this.form.submit()">
      <option value="none"<?= $f === 'none' ? ' selected' : '' ?>>Without photo</option><option value="with"<?= $f === 'with' ? ' selected' : '' ?>>With photo</option><option value="all"<?= $f === 'all' ? ' selected' : '' ?>>All</option></select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">Search</button></div>
  </form>
</div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0 align-middle">
    <thead><tr><th style="width:64px"></th><th><?= biz('code') ?></th><th>Name</th><th>Category</th><th>Brand</th><th class="num">MRP</th><th class="num">Photos</th><th class="no-sort"></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $t = $thumbs[(int) $r['id']][0] ?? null; ?>
      <tr>
        <td><?= $t ? '<img src="' . e(shop_img_url($t['file'])) . '" alt="" style="width:52px;height:52px;object-fit:contain;background:#fff;border-radius:6px" loading="lazy">' : '<span class="text-muted"><i class="bi bi-image fs-4"></i></span>' ?></td>
        <td><?= e($r['part_number']) ?></td><td><?= e($r['name']) ?></td><td><?= e((string) $r['category']) ?></td><td><?= e((string) $r['brand']) ?></td>
        <td class="num"><?= (float) $r['mrp'] > 0 ? money($r['mrp']) : '<span class="text-muted" title="No MRP: the shop shows the retail price incl. GST">—</span>' ?></td>
        <td class="num"><?= (int) $r['photos'] ?></td>
        <td><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/shop/photos.php?id=' . $r['id']) ?>"><i class="bi bi-images"></i> Photos</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No products here.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php if (count($rows) >= 300): ?><p class="text-muted small mt-2">First 300 shown — search to narrow down.</p><?php endif; ?>
<?php
else:
    /* ---------------------------------------------------------------- one product */
    $photos = all("SELECT * FROM item_images WHERE item_id = ? ORDER BY sort, id", [$id]);
    $room = SHOP_MAX_PHOTOS - count($photos);
    $fq = trim((string) get('fq')) !== '' ? mb_substr(trim((string) get('fq')), 0, 80) : free_photo_query($item);
    $strict = get('loose') ? false : true;
    $results = []; $searchErr = '';
    if (get('search') && $fq !== '') {
        try { $results = free_photo_search($fq, 18, $strict); } catch (Throwable $e) { $searchErr = $e->getMessage(); }
    }
    $sameCat = trim((string) $item['category']) !== '' ? (int) scalar("SELECT COUNT(*) FROM items i WHERE i.active = 1 AND i.category = ? AND i.id <> ?
                AND NOT EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)", [$item['category'], $id]) : 0;
?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><a class="text-muted" href="<?= url('admin/shop/photos.php') ?>"><i class="bi bi-arrow-left"></i></a> Photos · <?= e($item['name']) ?></h4>
  <a class="btn btn-outline-secondary" href="<?= e(shop_product_url($item)) ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i> See in the shop</a>
</div>
<p class="text-muted"><?= e($item['part_number']) ?><?= $item['category'] ? ' · ' . e($item['category']) : '' ?><?= $item['brand'] ? ' · ' . e($item['brand']) : '' ?> · Shop price ₹<?= money(shop_price($item)) ?><?= (float) $item['mrp'] > 0 ? ' (MRP)' : ' (no MRP — retail incl. GST)' ?></p>

<div class="row g-3 mb-3">
  <?php foreach ($photos as $n => $ph): ?>
  <div class="col-6 col-md-3"><div class="card h-100">
    <img src="<?= e(shop_img_url($ph['file'])) ?>" alt="" class="card-img-top" style="aspect-ratio:1;object-fit:contain;background:#fff">
    <div class="card-body p-2 small">
      <?= $n === 0 ? '<span class="badge bg-primary">Main</span> ' : '' ?><?= $ph['source'] === 'free' ? '<span class="badge bg-info text-dark">Free · ' . e(strtoupper((string) $ph['licence'])) . '</span>' : '<span class="badge bg-success">Own photo</span>' ?>
      <?php if ($ph['credit']): ?><div class="text-muted mt-1"><?= e($ph['credit']) ?><?php if ($ph['source_url']): ?> · <a href="<?= e($ph['source_url']) ?>" target="_blank" rel="noopener">source</a><?php endif; ?></div><?php endif; ?>
      <div class="d-flex gap-1 mt-2">
        <?php if ($n): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="main"><input type="hidden" name="photo_id" value="<?= (int) $ph['id'] ?>"><button class="btn btn-sm btn-outline-primary">Make main</button></form><?php endif; ?>
        <form method="post" onsubmit="return confirm('Remove this photo?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="photo_id" value="<?= (int) $ph['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i></button></form>
      </div>
    </div>
  </div></div>
  <?php endforeach; ?>
  <?php if (!$photos): ?><div class="col-12 text-muted">No photos yet.</div><?php endif; ?>
</div>

<?php if ($room > 0): ?>
<div class="card mb-3"><div class="card-body">
  <h6><i class="bi bi-camera"></i> Your own photos <span class="text-muted fw-normal">(best — the real part; <?= $room ?> more allowed)</span></h6>
  <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap gap-2">
    <?= csrf_field() ?><input type="hidden" name="action" value="upload">
    <input class="form-control" style="max-width:420px" type="file" name="photos[]" accept="image/*" multiple required>
    <button class="btn btn-primary"><i class="bi bi-upload"></i> Upload</button>
  </form>
  <div class="form-text">JPG / PNG / WEBP, up to 10 MB each. On a phone you can take the photo straight away.</div>
</div></div>

<div class="card"><div class="card-body">
  <h6><i class="bi bi-globe"></i> Free pictures with no copyright <span class="text-muted fw-normal">(public domain / CC0 — shown as “Representative picture”)</span></h6>
  <form class="d-flex flex-wrap gap-2 mb-2">
    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="search" value="1">
    <input class="form-control" style="max-width:340px" name="fq" value="<?= e($fq) ?>" placeholder="e.g. spark plug, brake shoe" required>
    <div class="form-check align-self-center"><input class="form-check-input" type="checkbox" name="loose" value="1" id="loose"<?= $strict ? '' : ' checked' ?>><label class="form-check-label small" for="loose">show loose matches too</label></div>
    <button class="btn btn-outline-primary"><i class="bi bi-search"></i> Search</button>
  </form>
  <div class="form-text mb-2">Search in English with simple words for the kind of part (e.g. “clutch plate”, “chain sprocket”). Only pictures whose title / tags have all the words are shown, unless you tick “loose”. Check each picture really shows that part.</div>
  <?php if ($searchErr !== ''): ?><div class="alert alert-warning py-2"><?= e($searchErr) ?></div><?php endif; ?>
  <?php if (get('search') && !$results && $searchErr === ''): ?><div class="alert alert-light border py-2">No free pictures found for “<?= e($fq) ?>”. Try other / fewer words<?= $strict ? ', or tick “show loose matches”' : '' ?>.</div><?php endif; ?>
  <?php if ($results): ?>
  <form method="post" id="pickForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="free"><input type="hidden" name="fq" value="<?= e($fq) ?>">
    <div class="row g-2">
      <?php foreach ($results as $r): ?>
      <div class="col-6 col-md-3 col-xl-2">
        <label class="card h-100 pick" style="cursor:pointer">
          <img src="<?= e($r['thumb']) ?>" alt="" referrerpolicy="no-referrer" loading="lazy" style="aspect-ratio:1;object-fit:cover" class="card-img-top">
          <div class="card-body p-1 small">
            <input class="form-check-input me-1" type="checkbox" name="pick[]" value="<?= e($r['id']) ?>">
            <span title="<?= e($r['title']) ?>"><?= e(mb_strimwidth($r['title'], 0, 40, '…')) ?></span>
            <div class="text-muted"><?= e(strtoupper($r['licence'])) ?> · <?= e($r['source']) ?><?php if ($r['landing']): ?> · <a href="<?= e($r['landing']) ?>" target="_blank" rel="noopener">page</a><?php endif; ?></div>
          </div>
        </label>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="d-flex flex-wrap gap-3 align-items-center mt-3">
      <button class="btn btn-primary"><i class="bi bi-plus-lg"></i> Add the ticked pictures (up to <?= $room ?>)</button>
      <?php if ($sameCat): ?><div class="form-check"><input class="form-check-input" type="checkbox" name="whole_cat" value="1" id="wc"><label class="form-check-label" for="wc">Also use them for the <b><?= $sameCat ?></b> other product<?= $sameCat > 1 ? 's' : '' ?> in <b><?= e($item['category']) ?></b> that have no photo</label></div><?php endif; ?>
    </div>
  </form>
  <script>
  document.getElementById('pickForm').addEventListener('change', e => {
    const box = e.currentTarget.querySelectorAll('[name="pick[]"]:checked');
    if (box.length > <?= $room ?>) { e.target.checked = false; alert('At most <?= $room ?> more picture(s) for this product.'); }
  });
  </script>
  <p class="small text-muted mt-2 mb-0">Pictures from Openverse (openverse.org); only public domain mark and CC0 pictures are offered, so no copyright applies.</p>
  <?php endif; ?>
</div></div>
<?php else: ?>
<div class="alert alert-light border">This product has <?= SHOP_MAX_PHOTOS ?> photos — remove one to add another.</div>
<?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
