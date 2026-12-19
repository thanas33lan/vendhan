<?php
// Grocery product form: one product in many pack sizes / weights, each with its own prices and stock.
// Each size is its own stock item (billing, stock and reports work per size); they share items.group_id = id of the first size.
//   ?id=<any size of the product>   edit the product and all its sizes
//   (no id)                          new product
//   ?clone=<id>                      new product pre-filled from another one (sizes and prices, no stock)
$PAGE_TITLE = 'Product';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/item_photos.php';

$id = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
need($id ? 'items.edit' : 'items.create');
$seeCost = can('items.cost');
$first = $id ? one("SELECT * FROM items WHERE id = ?", [$id]) : null;
if ($id && !$first) { flash('Product not found', 'danger'); redirect('admin/items/index.php'); }
$gid = $first ? (int) ($first['group_id'] ?: $first['id']) : 0;
$sizes = $gid ? all("SELECT * FROM items WHERE id = ? OR group_id = ? ORDER BY id", [$gid, $gid]) : [];
$head = $sizes[0] ?? null;
$cloneOf = !$id && get('clone') ? one("SELECT * FROM items WHERE id = ?", [(int) get('clone')]) : null;
if ($cloneOf) {
    $cg = (int) ($cloneOf['group_id'] ?: $cloneOf['id']);
    $head = $cloneOf;
    $sizes = array_map(fn($r) => array_diff_key($r, array_flip(['id', 'item_no', 'part_number', 'barcode', 'stock_qty'])) + ['stock_qty' => 0],
                       all("SELECT * FROM items WHERE id = ? OR group_id = ? ORDER BY id", [$cg, $cg]));
}

item_photos_handle_post($gid, 'admin/items/product.php?id=' . $id);   // Photos card (on the product's first size)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $base = trim(preg_replace('/\s+/', ' ', (string) post('base_name')));
    $common = [
        'base_name' => $base,
        'brand'     => trim(post('brand')) ?: null,
        'category'  => trim(post('category')) ?: null,
        'hsn_code'  => trim(post('hsn_code')) ?: null,
        'gst_rate'  => num(post('gst_rate')),
        'rack_location' => trim(post('rack_location')) ?: null,
        'price_includes_gst' => post('price_includes_gst') ? 1 : 0,
    ];
    $incl = (bool) $common['price_includes_gst'];
    $errors = [];
    if ($base === '') $errors[] = 'Type the product name.';

    // supplier: existing id, or "new:<name>" typed in the box
    $sup = trim((string) post('supplier_id'));
    $common['supplier_id'] = null;
    if (str_starts_with($sup, 'new:')) {
        $sname = mb_substr(trim(preg_replace('/\s+/', ' ', substr($sup, 4))), 0, 150);
        if ($sname !== '') {
            $found = scalar("SELECT id FROM suppliers WHERE UPPER(TRIM(name)) = UPPER(?) ORDER BY active DESC, id LIMIT 1", [$sname]);
            if ($found) $common['supplier_id'] = (int) $found;
            elseif (can('suppliers.create')) { $common['supplier_id'] = insert('suppliers', ['name' => $sname]); party_map_new('supplier', (int) $common['supplier_id']); }
            else $errors[] = 'You are not allowed to add suppliers — pick one from the list.';
        }
    } elseif ((int) $sup) {
        $common['supplier_id'] = (int) $sup;
    }

    $rows = [];
    $seen = [];
    foreach ((array) ($_POST['size'] ?? []) as $n => $size) {
        $size = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $size)));
        $rid = (int) ($_POST['row_id'][$n] ?? 0);
        $retail = num($_POST['sale_price'][$n] ?? 0);
        if ($size === '' && !$rid && $retail <= 0) continue;   // empty spare row
        if (isset($seen[$size])) { $errors[] = 'Pack size "' . ($size ?: '(none)') . '" is typed twice.'; continue; }
        $seen[$size] = true;
        $g = $common['gst_rate'];
        $px = fn($k) => $incl ? without_gst(num($_POST[$k][$n] ?? 0), $g) : round(num($_POST[$k][$n] ?? 0), 4);
        $barcode = preg_replace('/\s+/', '', (string) ($_POST['barcode'][$n] ?? '')) ?: null;
        if ($barcode && scalar("SELECT id FROM items WHERE barcode = ? AND id <> ?", [$barcode, $rid])) $errors[] = "Barcode $barcode is already on another product.";
        $rows[] = [
            'id' => $rid, 'opening' => num($_POST['opening'][$n] ?? 0),
            'data' => [
                'pack_size' => $size !== '' ? $size : null, 'name' => mb_substr(pack_item_name($base, $size), 0, 180),
                'unit' => trim((string) ($_POST['unit'][$n] ?? '')) ?: 'Pkt', 'barcode' => $barcode,
                'purchase_price' => post('buy_incl') ? without_gst(num($_POST['purchase_price'][$n] ?? 0), $g) : $px('purchase_price'),   // always typed with GST
                'sale_price' => $px('sale_price'), 'dealer_price' => $px('dealer_price'),
                'mrp' => round(num($_POST['mrp'][$n] ?? 0), 2), 'reorder_level' => num($_POST['reorder'][$n] ?? 0),
                'active' => !empty($_POST['row_active'][$n]) ? 1 : 0,
            ],
        ];
    }
    if (!$rows) $errors[] = 'Add at least one pack size with its price.';
    // a size row that belongs to another product cannot be posted here
    foreach ($rows as $r) if ($r['id'] && !in_array($r['id'], array_map('intval', array_column($sizes, 'id')), true)) $errors[] = 'A size row does not belong to this product.';

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $groupId = $gid ?: null;
            $msg = [];
            foreach ($rows as $r) {
                $data = $r['data'] + $common;
                if (!$seeCost) unset($data['purchase_price']);
                if ($r['id']) {
                    $old = one("SELECT name, purchase_price, sale_price, dealer_price, mrp FROM items WHERE id = ?", [$r['id']]);
                    update('items', $data + ['group_id' => $groupId === $r['id'] ? null : $groupId], 'id = :id', ['id' => $r['id']]);
                    log_price_changes($r['id'], $old, array_intersect_key($data, PRICE_FIELDS), 'manual', null, null, true);
                    q("UPDATE item_price_changes SET seen_at = NOW() WHERE item_id = ? AND seen_at IS NULL", [$r['id']]);
                    sync_item_code($r['id']);
                    sync_item_name($r['id'], $old['name'], $data['name']);
                } else {
                    if (!$seeCost) $data['purchase_price'] = 0;
                    $newId = create_item($data + ['stock_qty' => 0, 'group_id' => $groupId]);
                    if (!$groupId) $groupId = $newId;   // the first size heads the group (group_id stays NULL on itself)
                    if ($r['opening'] != 0) move_stock($newId, $r['opening'], 'opening', 'opening', null, 'Opening stock');
                    $msg[] = $data['pack_size'] ?: 'size';
                }
            }
            $pdo->commit();
            if (!$gid && $groupId) foreach (item_photos_save_new((int) $groupId) as $er) flash('Photo not saved — ' . e($er), 'warning');
            flash(($gid ? 'Product updated' : 'Product created') . ': <strong>' . e($base) . '</strong> · ' . count($rows) . ' pack size' . (count($rows) > 1 ? 's' : '')
                . ($gid && $msg ? ' (new: ' . e(implode(', ', $msg)) . ')' : ''));
            redirect('admin/items/index.php?q=' . urlencode($base));
        } catch (Throwable $e) {
            $pdo->rollBack();
            $errors[] = $e->getMessage();
        }
    }
    foreach ($errors as $er) flash(e($er), 'danger');
    // show the form again with what was typed
    $head = $common + ['base_name' => $base];
    $sizes = array_map(fn($r) => $r['data'] + ['id' => $r['id'], 'stock_qty' => $r['id'] ? scalar("SELECT stock_qty FROM items WHERE id = ?", [$r['id']]) : 0, 'gst_rate' => $common['gst_rate']], $rows);
}

$h = fn($k, $d = '') => e($head[$k] ?? $d);
// product name without the size: base_name, else the item name with a leading pack size taken off (items made before grocery mode)
$baseName = '';
if ($head) {
    $baseName = trim((string) ($head['base_name'] ?? ''));
    if ($baseName === '') {
        $nm = (string) ($head['name'] ?? '');
        $ps = (string) ($head['pack_size'] ?? '');
        $baseName = $ps !== '' ? trim(preg_replace('/^' . preg_quote($ps, '/') . '\s*/i', '', $nm)) : $nm;
    }
}
$pIncl = (int) ($head['price_includes_gst'] ?? 1) === 1;   // grocery prices are usually typed including GST
$gstNow = (float) ($head['gst_rate'] ?? biz_default_gst());
$pv = function (array $row, string $k) use ($pIncl, $gstNow) {
    $x = (float) ($row[$k] ?? 0);
    if (!$x) return '';
    return $pIncl ? number_format(with_gst($x, $gstNow), 2, '.', '') : preg_replace('/(\.\d{2}\d*?)0+$/', '$1', number_format($x, 4, '.', ''));
};
if (!$sizes) $sizes = [['id' => 0, 'pack_size' => '', 'unit' => 'Pkt', 'active' => 1]];
$units = biz_units();
foreach (all("SELECT DISTINCT unit FROM items WHERE unit <> '' ORDER BY unit") as $u) if (!in_array($u['unit'], $units, true)) $units[] = $u['unit'];
$supId = (int) ($head['supplier_id'] ?? 0);
$suppliers = all("SELECT id, name, phone FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY name", [$supId]);
$cats = array_values(array_unique(array_merge(array_column(all("SELECT DISTINCT category FROM items WHERE category <> '' ORDER BY category"), 'category'), GROCERY_CATEGORIES)));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><?= $gid ? 'Edit Product' : ($cloneOf ? 'New Product (copy)' : 'New Product') ?></h4>
  <div class="d-flex gap-2">
    <?php if ($gid && can('items.create')): ?><a class="btn btn-outline-secondary" href="<?= url('admin/items/product.php?clone=' . $gid) ?>"><i class="bi bi-copy"></i> Copy as new product</a><?php endif; ?>
    <?php if ($gid): ?><a class="btn btn-outline-primary" href="<?= url('admin/items/ledger.php?id=' . $id) ?>"><i class="bi bi-clock-history"></i> Stock history</a><?php endif; ?>
  </div>
</div>
<?= $gid ? price_alert_html($id) : '' ?>
<form method="post" class="card" id="prodForm" enctype="multipart/form-data"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-md-5"><label class="form-label required">Product name</label>
      <input class="form-control form-control-lg" name="base_name" id="baseName" value="<?= e($baseName) ?>" required <?= $gid ? '' : 'autofocus' ?> placeholder="e.g. Turmeric Powder, Ponni Rice, Toor Dal">
      <small class="text-muted">Without the size — the size is added for each pack below (e.g. <em>50 GM Turmeric Powder</em>). Tamil names are fine.</small></div>
    <div class="col-md-3"><label class="form-label">Brand</label><input class="form-control" name="brand" value="<?= $h('brand') ?>" list="brands" placeholder="e.g. Aachi, Sakthi, own brand"></div>
    <div class="col-md-4"><label class="form-label">Category</label><input class="form-control" name="category" value="<?= $h('category') ?>" list="cats" placeholder="e.g. Masala & Spices"></div>

    <div class="col-md-4"><label class="form-label">Supplier</label>
      <select class="form-select js-search" name="supplier_id" data-placeholder="Type supplier name…"<?= can('suppliers.create') ? ' data-create="supplier"' : '' ?>>
        <option value="">— not set —</option>
        <?php $dueOf = party_due_options('supplier'); foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $supId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['phone'] ? ' · ' . e($s['phone']) : '' ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-3"><label class="form-label">HSN Code</label><input class="form-control" name="hsn_code" value="<?= $h('hsn_code') ?>" list="hsns" placeholder="e.g. 09103030"></div>
    <div class="col-md-2"><label class="form-label">GST %</label>
      <select class="form-select" name="gst_rate" id="gstRate"><?php foreach ([0, 5, 12, 18, 28] as $g): ?><option <?= $gstNow === (float) $g ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><label class="form-label">Rack / shelf</label><input class="form-control" name="rack_location" value="<?= $h('rack_location') ?>"></div>
  </div>

  <div class="d-flex flex-wrap align-items-center gap-3 mt-4 mb-2">
    <h6 class="mb-0"><i class="bi bi-boxes"></i> Pack sizes &amp; prices</h6>
    <div class="form-check form-switch mb-0"><input type="checkbox" class="form-check-input" role="switch" name="price_includes_gst" id="priceIncl" <?= $pIncl ? 'checked' : '' ?>>
      <label class="form-check-label" for="priceIncl">Prices include GST</label></div>
    <small class="text-muted">MRP always includes GST. <?= biz('dealer_price') ?> = rate for shops buying wholesale (empty = same as retail).</small>
  </div>
  <input type="hidden" name="buy_incl" value="1">
  <div class="table-responsive">
    <table class="table table-sm align-middle line-table pack-table" id="sizes" data-no-sort>
      <thead><tr>
        <th style="min-width:120px">Pack size</th><th style="min-width:105px">Unit</th>
        <?php if ($seeCost): ?><th style="width:110px">Buy ₹ <small class="text-muted">with GST</small></th><?php endif; ?>
        <th style="width:110px">Retail ₹ <span class="text-danger">*</span></th><th style="width:110px"><?= biz('dealer') ?> ₹</th><th style="width:100px">MRP ₹</th>
        <th style="width:90px" title="Below this, the product shows in the reorder list">Reorder at</th><th style="width:100px">Stock</th><th style="min-width:130px">Barcode</th><th style="width:60px" title="Available for billing">Active</th>
      </tr></thead>
      <tbody>
      <?php foreach ($sizes as $n => $sz): $rid = (int) ($sz['id'] ?? 0); ?>
        <tr>
          <td><input type="hidden" name="row_id[]" value="<?= $rid ?>"><input class="form-control form-control-sm fw-semibold text-uppercase" name="size[]" value="<?= e($sz['pack_size'] ?? '') ?>" list="packs" placeholder="50 GM"></td>
          <td><select class="form-select form-select-sm" name="unit[]"><?php foreach ($units as $u): ?><option <?= ($sz['unit'] ?? 'Pkt') === $u ? 'selected' : '' ?>><?= e($u) ?></option><?php endforeach; ?></select></td>
          <?php if ($seeCost): ?><td><input class="form-control form-control-sm num" name="purchase_price[]" value="<?= (float) ($sz['purchase_price'] ?? 0) ? number_format(with_gst($sz['purchase_price'], $gstNow), 2, '.', '') : '' ?>"></td><?php endif; ?>
          <td><input class="form-control form-control-sm num" name="sale_price[]" value="<?= $pv($sz, 'sale_price') ?>"></td>
          <td><input class="form-control form-control-sm num" name="dealer_price[]" value="<?= $pv($sz, 'dealer_price') ?>" placeholder="same"></td>
          <td><input class="form-control form-control-sm num" name="mrp[]" value="<?= (float) ($sz['mrp'] ?? 0) ? e($sz['mrp']) : '' ?>"></td>
          <td><input class="form-control form-control-sm num" name="reorder[]" value="<?= qty_fmt($sz['reorder_level'] ?? 0) ?>"></td>
          <td><?php if ($rid): ?><span class="fw-semibold"><?= qty_fmt($sz['stock_qty']) ?></span>
              <?php if (can('items.adjust')): ?> <a class="small" href="<?= url('admin/items/adjust.php?id=' . $rid) ?>" title="Adjust">adjust</a><?php endif; ?><input type="hidden" name="opening[]" value="0">
            <?php else: ?><input class="form-control form-control-sm num" name="opening[]" value="<?= qty_fmt($sz['stock_qty'] ?? 0) ?>" title="Opening stock (how many in the shop now)"><?php endif; ?></td>
          <td><input class="form-control form-control-sm" name="barcode[]" value="<?= e($sz['barcode'] ?? '') ?>" placeholder="scan"></td>
          <td class="text-center"><input type="hidden" name="row_active[]" value="<?= (int) ($sz['active'] ?? 1) ?>" class="act-val"><input type="checkbox" class="form-check-input act-box" style="width:1.3em;height:1.3em;flex:none" <?= (int) ($sz['active'] ?? 1) ? 'checked' : '' ?>></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" id="addSize"><i class="bi bi-plus-lg"></i> Add pack size</button>
  <span class="small text-muted ms-2">Quick add:</span>
  <?php foreach (['50 GM', '100 GM', '250 GM', '500 GM', '1 KG', '5 KG', 'LOOSE (per KG)'] as $q): ?><button type="button" class="btn btn-sm btn-light quick-size" data-size="<?= e($q) ?>"><?= e($q) ?></button><?php endforeach; ?>
  <div class="small text-muted mt-2"><i class="bi bi-info-circle"></i> Each size has its own stock and prices and shows separately when billing.
    Loose goods sold by weight: use size <em>LOOSE (per KG)</em>, unit <em>Kg</em> and bill 0.250 / 1.5 etc. To stop selling a size, untick <em>Active</em>.</div>
  <?php if (!$gid): ?><div class="row mt-3"><?= item_photos_new_html() ?></div><?php endif; ?>
  <hr>
  <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save product</button>
  <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<?= item_photos_card_html($gid) ?>
<datalist id="brands"><?php foreach (all("SELECT DISTINCT brand FROM items WHERE brand<>'' ORDER BY brand") as $b): ?><option value="<?= e($b['brand']) ?>"><?php endforeach; ?></datalist>
<datalist id="cats"><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
<datalist id="packs"><?php foreach (GROCERY_PACK_SIZES as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist>
<datalist id="hsns"><?php foreach (GROCERY_HSN as $c => $l): ?><option value="<?= e($c) ?>"><?= e($l) ?></option><?php endforeach; ?></datalist>
<script>
(() => {
  const tbody = document.querySelector('#sizes tbody');
  const wire = tr => {
    const box = tr.querySelector('.act-box'), val = tr.querySelector('.act-val');
    box.addEventListener('change', () => { val.value = box.checked ? 1 : 0; tr.classList.toggle('opacity-50', !box.checked); });
    tr.classList.toggle('opacity-50', !box.checked);
    const size = tr.querySelector('[name="size[]"]'), unit = tr.querySelector('[name="unit[]"]');
    size.addEventListener('change', () => { if (/LOOSE|PER KG/i.test(size.value)) unit.value = 'Kg'; else if (/\bML\b|\bLTR\b/i.test(size.value) && unit.value === 'Kg') unit.value = 'Bottle'; });
  };
  const addRow = (sizeText) => {
    const last = tbody.lastElementChild, tr = last.cloneNode(true);
    tr.querySelectorAll('input').forEach(i => { if (i.type === 'checkbox') i.checked = true; else if (i.classList.contains('act-val')) i.value = 1; else i.value = ''; });
    tr.querySelector('[name="row_id[]"]').value = 0;
    // existing size rows show stock text + adjust link: a new row needs the opening-stock box instead
    const st = tr.children[<?= $seeCost ? 7 : 6 ?>];
    st.innerHTML = '<input class="form-control form-control-sm num" name="opening[]" value="0" title="Opening stock (how many in the shop now)">';
    tr.classList.remove('opacity-50');
    tbody.appendChild(tr); wire(tr);
    const s = tr.querySelector('[name="size[]"]');
    if (sizeText) { s.value = sizeText; s.dispatchEvent(new Event('change')); tr.querySelector('[name="sale_price[]"]').focus(); } else s.focus();
  };
  tbody.querySelectorAll('tr').forEach(wire);
  document.getElementById('addSize').onclick = () => addRow();
  document.querySelectorAll('.quick-size').forEach(b => b.onclick = () => {
    const empty = [...tbody.querySelectorAll('[name="size[]"]')].find(i => !i.value.trim() && i.closest('tr').querySelector('[name="row_id[]"]').value === '0');
    if (empty) { empty.value = b.dataset.size; empty.dispatchEvent(new Event('change')); empty.closest('tr').querySelector('[name="sale_price[]"]').focus(); }
    else addRow(b.dataset.size);
  });
  // switching "Prices include GST" converts the typed prices
  const sw = document.getElementById('priceIncl'), gst = document.getElementById('gstRate');
  const f = () => 1 + (parseFloat(gst.value) || 0) / 100;
  sw.addEventListener('change', () => document.querySelectorAll('[name="sale_price[]"],[name="dealer_price[]"]').forEach(i => {
    const x = parseFloat(i.value); if (!x) return;
    i.value = sw.checked ? (Math.round(x * f() * 100) / 100).toFixed(2) : String(Math.round(x / f() * 10000) / 10000);
  }));
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
