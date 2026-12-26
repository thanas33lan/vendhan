<?php
$PAGE_TITLE = 'Item';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/serials.php';
require_once __DIR__ . '/../../includes/item_photos.php';

$id   = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
// pack sizes switched on: one form for the product and all its sizes
if (feature_on('packs')) redirect('admin/items/product.php' . ($id ? '?id=' . $id : (get('clone') ? '?clone=' . (int) get('clone') : '')));
need($id ? 'items.edit' : 'items.create');
$seeCost = can('items.cost');   // purchase price is hidden (and kept as it was) without "See purchase (cost) prices"
$item = $id ? one("SELECT * FROM items WHERE id = ?", [$id]) : null;
if ($id && !$item) { flash('Item not found', 'danger'); redirect('admin/items/index.php'); }

// Clone: ?clone=<id> opens a New Item form pre-filled from that item (part number and stock are not copied).
$cloneOf = !$id && get('clone') ? one("SELECT * FROM items WHERE id = ?", [(int) get('clone')]) : null;
if ($cloneOf && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $item = array_diff_key($cloneOf, array_flip(['id', 'item_no', 'part_number', 'mfr_part_no', 'stock_qty', 'created_at', 'updated_at']));
}

item_photos_handle_post($id, 'admin/items/edit.php?id=' . $id);   // Photos card

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = [
        'mfr_part_no'    => trim(post('mfr_part_no')) ?: null,
        'name'           => trim(post('name')),
        'brand'          => trim(post('brand')) ?: null,
        'category'       => trim(post('category')) ?: null,
        'hsn_code'       => trim(post('hsn_code')) ?: null,
        'unit'           => trim(post('unit')) ?: 'Nos',
        'gst_rate'       => num(post('gst_rate')),
        'purchase_price' => num(post('purchase_price')),
        'sale_price'     => num(post('sale_price')),
        'dealer_price'   => num(post('dealer_price')),
        'mrp'            => num(post('mrp')),
        'reorder_level'  => num(post('reorder_level')),
        'rack_location'  => trim(post('rack_location')) ?: null,
        'active'         => post('active') ? 1 : 0,
        'price_includes_gst' => post('price_includes_gst') ? 1 : 0,
    ] + (serials_ready() ? ['has_serial' => post('has_serial') ? 1 : 0] : []) + (serials_claims_ready() ? ['warranty_months' => min(600, max(0, (int) post('warranty_months'))) ?: null] : []);   // V031: battery … each unit has its own serial number
    // Prices are stored before GST. When entered including GST, take GST out (MRP always includes GST — stored as typed).
    if ($data['price_includes_gst']) {
        foreach (['sale_price', 'dealer_price'] as $k) $data[$k] = without_gst($data[$k], $data['gst_rate']);
    }
    // the purchase price is always typed with GST (buy_incl; a page opened before this change follows the switch). Not touched = kept exactly
    if ($data['price_includes_gst'] || post('buy_incl')) {
        $was = $id ? one("SELECT purchase_price p, gst_rate g FROM items WHERE id = ?", [$id]) : null;
        $data['purchase_price'] = $was && (float) $was['g'] === $data['gst_rate'] && abs(with_gst($was['p'], $was['g']) - $data['purchase_price']) < 0.005
            ? (float) $was['p'] : without_gst($data['purchase_price'], $data['gst_rate']);
    }
    if (!$seeCost) $data['purchase_price'] = $id ? (float) scalar("SELECT purchase_price FROM items WHERE id = ?", [$id]) : 0;
    $errors = [];
    if ($data['name'] === '') $errors[] = 'Name is required.';
    // the boxes as typed (includes/validate.php): no minus prices, a real GST rate, nothing longer than its column
    $V = new Checks;
    foreach (['name' => ['Name', 180], 'mfr_part_no' => ['Maker\'s part no.', 80], 'brand' => ['Brand', 100], 'category' => ['Category', 100],
              'hsn_code' => ['HSN code', 20], 'unit' => ['Unit', 20], 'rack_location' => ['Rack', 60]] as $k => [$label, $max]) {
        $V->take(v_text(post($k), $label, $max), $k);
    }
    if (trim((string) post('hsn_code')) !== '' && !preg_match('/^\d{4}(\d{2})?(\d{2})?$/', preg_replace('/\s+/', '', (string) post('hsn_code')))) $V->add('hsn_code', 'HSN code: 4, 6 or 8 digits.');
    $V->take(v_gst_rate(post('gst_rate')), 'gst_rate');
    foreach (['purchase_price' => 'Purchase price', 'sale_price' => 'Selling price', 'dealer_price' => 'Dealer price', 'mrp' => 'MRP', 'reorder_level' => 'Reorder level'] as $k => $label) {
        if (isset($_POST[$k])) $V->take(v_amount(post($k), $label, 0, 100000000), $k);
    }
    // selling above the MRP is not allowed in India: saved, but said plainly (a wrong MRP is the usual reason)
    $sellGst = $data['price_includes_gst'] ? num(post('sale_price')) : with_gst($data['sale_price'], $data['gst_rate']);
    $mrpWarn = $data['mrp'] > 0 && $sellGst > $data['mrp'] + 0.5
        ? 'Check the prices: the selling price with GST (' . money($sellGst) . ') is more than the MRP (' . money($data['mrp']) . ').' : null;
    if (!$id && num(post('opening_qty')) < 0) $V->add('opening_qty', 'Opening stock cannot be below 0.');
    foreach ($V->errors as $er) $errors[] = e($er);
    $GLOBALS['FORM_ERRORS'] = $V->errors;   // the wrong boxes turn red (includes/footer.php)

    // Supplier: an existing one (id), or "new:<name>" typed in the box — reuses a supplier of that name, else adds it
    $sup = trim((string) post('supplier_id'));
    $newSupplier = null;
    $data['supplier_id'] = null;
    if (str_starts_with($sup, 'new:')) {
        $sname = trim(preg_replace('/\s+/', ' ', substr($sup, 4)));
        if ($sname !== '') {
            $found = scalar("SELECT id FROM suppliers WHERE UPPER(TRIM(name)) = UPPER(?) ORDER BY active DESC, id LIMIT 1", [$sname]);
            if ($found) $data['supplier_id'] = (int) $found;
            elseif (!can('suppliers.create')) $errors[] = 'You are not allowed to add suppliers — pick one from the list.';
            else $newSupplier = mb_substr($sname, 0, 150);
        }
    } elseif ((int) $sup && scalar("SELECT 1 FROM suppliers WHERE id = ?", [(int) $sup])) {
        $data['supplier_id'] = (int) $sup;
    }
    if (!$errors && $newSupplier !== null) {
        $data['supplier_id'] = insert('suppliers', ['name' => $newSupplier]); party_map_new('supplier', (int) $data['supplier_id']);
        flash('New supplier added: <strong>' . e($newSupplier) . '</strong> — add phone / GSTIN on the <a href="' . url('admin/suppliers/edit.php?id=' . $data['supplier_id']) . '">supplier page</a>.', 'info');
    }

    if (!$errors) {
        if ($id) {
            $oldName = (string) scalar("SELECT name FROM items WHERE id = ?", [$id]);
            $oldPrices = one("SELECT purchase_price, sale_price, dealer_price, mrp FROM items WHERE id = ?", [$id]);
            update('items', $data, 'id = :id', ['id' => $id]);
            log_price_changes($id, $oldPrices, array_intersect_key($data, PRICE_FIELDS), 'manual', null, null, true);
            q("UPDATE item_price_changes SET seen_at = NOW() WHERE item_id = ? AND seen_at IS NULL", [$id]);   // reviewed on this page
            $pn = sync_item_code($id);   // brand/category change -> new letters, same number
            if (!empty($data['has_serial'])) { [, $snNotes] = serials_add_to_item($id, serials_parse(mb_substr((string) post('serials'), 0, 20000))); if ($snNotes) flash('Serial numbers: ' . e(implode(' · ', $snNotes)), 'warning'); }
            $renamed = sync_item_name($id, $oldName, $data['name']);   // old bills / quotations / purchases show the new name too
            flash('Item updated · ' . biz('code') . ' ' . $pn . ($renamed ? " · name updated on $renamed bill/quotation/purchase line" . ($renamed > 1 ? 's' : '') : ''));
        } else {
            $openingQty = num(post('opening_qty'));
            $newId = create_item($data + ['stock_qty' => 0]);
            $pn = (string) scalar("SELECT part_number FROM items WHERE id = ?", [$newId]);
            if ($openingQty != 0) {
                move_stock($newId, $openingQty, 'opening', 'opening', null, 'Opening stock');
            }
            if (!empty($data['has_serial'])) serials_add_to_item($newId, serials_parse(mb_substr((string) post('serials'), 0, 20000)));   // numbers of the units on the shelf
            $id = $newId;
            flash('Item created · ' . biz('code') . ' ' . $pn);
            foreach (item_photos_save_new($newId) as $er) flash('Photo not saved — ' . e($er), 'warning');
        }
        if ($mrpWarn) flash($mrpWarn, 'warning');
        redirect('admin/items/index.php?q=' . urlencode($pn));
    }
    foreach ($errors as $er) flash($er, 'danger');
    $item = $data + ['id' => $id, 'stock_qty' => $item['stock_qty'] ?? 0];
}

$v = fn($k, $d = '') => e($item[$k] ?? $d);
$units = ['Nos', 'Set', 'Pair', 'Litre', 'Box', 'Metre', 'Kg'];
foreach (all("SELECT DISTINCT unit FROM items WHERE unit <> '' ORDER BY unit") as $u) {   // keep units like ML from imported items
    if (!in_array($u['unit'], $units, true)) $units[] = $u['unit'];
}
if (($item['unit'] ?? '') !== '' && !in_array($item['unit'], $units, true)) $units[] = $item['unit'];
$gstRates = [0, 3, 5, 12, 18, 28, 40];   // 40: GST 2.0 (Sept 2025) luxury / sin goods

// Supplier box: the product's supplier; for a product without one, the supplier of its last purchase is suggested
$supId = (int) ($item['supplier_id'] ?? 0);
$supFromPurchase = false;
if (!$supId && $id && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $supId = (int) scalar("SELECT p.supplier_id FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                            WHERE pi.item_id = ? ORDER BY p.bill_date DESC, p.id DESC LIMIT 1", [$id]);
    $supFromPurchase = $supId > 0;
}
$suppliers = all("SELECT id, name, phone FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY name", [$supId]);
?>
<?= $id ? delreq_banner('item', $id) : '' ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><?= $id ? 'Edit Item' : ($cloneOf ? 'New Item (clone)' : 'New Item') ?></h4>
  <?php if ($id && can('items.create')): ?><a class="btn btn-outline-secondary" href="<?= url('admin/items/edit.php?clone=' . $id) ?>"><i class="bi bi-copy"></i> Clone</a><?php endif; ?>
</div>
<?= $id ? price_alert_html($id) : '' ?>
<?php if ($cloneOf): ?>
<div class="alert alert-info py-2"><i class="bi bi-copy"></i> Copied from <strong><?= e($cloneOf['part_number']) ?></strong> — <?= e($cloneOf['name']) ?>.
  Change what differs and save — it gets its own new <?= e(strtolower(biz('code_long'))) ?>. Stock is not copied.</div>
<?php endif; ?>
<form method="post" class="card" enctype="multipart/form-data"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-md-3"><label class="form-label"><?= e(ucwords(biz('code_long'))) ?> <span class="text-muted small">(auto)</span></label>
      <input class="form-control fw-semibold" id="pnPreview" value="<?= $id ? e(scalar('SELECT part_number FROM items WHERE id = ?', [$id])) : '' ?>" readonly tabindex="-1"
        data-no="<?= $id ? (int) scalar('SELECT item_no FROM items WHERE id = ?', [$id]) : (int) scalar('SELECT COALESCE(MAX(item_no), 0) + 1 FROM items') ?>" placeholder="VEN + brand + category + no.">
      <small class="text-muted"><?= $id ? 'VEN + 3 letters brand + 3 letters category + item no.' : 'Next free number — confirmed when you save.' ?></small></div>
    <div class="col-md-2"><label class="form-label"><?= e(biz('mfr_code')) ?></label>
      <input class="form-control" name="mfr_part_no" value="<?= $v('mfr_part_no') ?>" placeholder="optional" maxlength="80"></div>
    <div class="col-md-3"><label class="form-label required">Item Name</label>
      <input class="form-control" name="name" value="<?= $v('name') ?>" required maxlength="180" <?= $id ? '' : 'autofocus' ?>></div>
    <div class="col-md-2"><label class="form-label">Brand</label>
      <input class="form-control" name="brand" value="<?= $v('brand') ?>" list="brands" maxlength="100"></div>
    <div class="col-md-2"><label class="form-label">Category</label>
      <input class="form-control" name="category" value="<?= $v('category') ?>" list="cats" maxlength="100"></div>

    <div class="col-md-4"><label class="form-label">Supplier</label>
      <select class="form-select js-search" name="supplier_id" id="supplierSel" data-placeholder="Type supplier name…"<?= can('suppliers.create') ? ' data-create="supplier"' : '' ?>>
        <option value="">— not set —</option>
        <?php $dueOf = party_due_options('supplier'); foreach ($suppliers as $s): ?>
          <option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $supId === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['phone'] ? ' · ' . e($s['phone']) : '' ?></option>
        <?php endforeach; ?>
      </select>
      <small class="text-muted"><?= $supFromPurchase ? 'From the last purchase of this product — saved when you save.' : (can('suppliers.create') ? 'Pick an existing supplier, or type a new name to add it.' : 'Pick an existing supplier.') ?></small></div>
    <div class="col-md-2"><label class="form-label">HSN Code</label>
      <input class="form-control" name="hsn_code" value="<?= $v('hsn_code') ?>" inputmode="numeric" maxlength="8" pattern="\d{4}(\d{2})?(\d{2})?" title="4, 6 or 8 digits"></div>
    <div class="col-md-2"><label class="form-label">Unit</label>
      <select class="form-select" name="unit">
        <?php foreach ($units as $u): ?><option <?= ($item['unit'] ?? 'Nos') === $u ? 'selected' : '' ?>><?= $u ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-2"><label class="form-label">GST %</label>
      <select class="form-select" name="gst_rate">
        <?php foreach ($gstRates as $g): ?><option <?= (float) ($item['gst_rate'] ?? 18) === (float) $g ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?>
      </select></div>
    <div class="col-md-2"><label class="form-label">Rack / Location</label>
      <input class="form-control" name="rack_location" value="<?= $v('rack_location') ?>" maxlength="60"></div>
    <div class="col-md-2"><label class="form-label">Reorder Level</label>
      <input class="form-control num" name="reorder_level" value="<?= $v('reorder_level', '0') ?>" inputmode="decimal"></div>

    <?php
      $pIncl = $item ? (int) ($item['price_includes_gst'] ?? 0) === 1 : true;   // a new product starts with prices including GST
      $gstNow = (float) ($item['gst_rate'] ?? 18);
      // shown in the item's own mode: including GST, or the stored before-GST value (up to 4 decimals, no trailing zeros)
      $pv = function (string $k) use ($item, $pIncl, $gstNow) {
          $x = (float) ($item[$k] ?? 0);
          if ($pIncl) return number_format(with_gst($x, $gstNow), 2, '.', '');
          return preg_replace('/(\.\d{2}\d*?)0+$/', '$1', number_format($x, 4, '.', ''));   // 237.2880 -> 237.288, 84.7500 -> 84.75
      };
    ?>
    <div class="col-12" id="prices">
      <div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="price_includes_gst" id="priceIncl" <?= $pIncl ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="priceIncl">Prices include GST</label>
        <small class="text-muted">— switch on to type Retail / <?= e(biz('dealer')) ?> prices including GST. The purchase price and MRP always include GST.</small></div>
    </div>
    <?php if ($seeCost): ?>
    <div class="col-md-3"><label class="form-label">Purchase Price (₹) <span class="text-muted small">(incl. GST)</span></label>
      <input type="hidden" name="buy_incl" value="1"><input class="form-control num" id="buyPrice" name="purchase_price" data-calc value="<?= number_format(with_gst($item['purchase_price'] ?? 0, $gstNow), 2, '.', '') ?>"><small class="text-muted" id="buyEx"></small></div>
    <?php endif; ?>
    <div class="col-md-3"><label class="form-label">Retail Price (₹) <span class="text-muted small gstlbl"></span></label>
      <input class="form-control num gstprice" name="sale_price" data-calc value="<?= $pv('sale_price') ?>"><small class="text-muted other"></small></div>
    <div class="col-md-3"><label class="form-label"><?= e(biz('dealer_price')) ?> (₹) <span class="text-muted small gstlbl"></span></label>
      <input class="form-control num gstprice" name="dealer_price" data-calc value="<?= $pv('dealer_price') ?>"><small class="text-muted other"></small>
      <small class="text-muted d-block">For <?= e(strtolower(biz('dealer'))) ?> customers · 0 = same as retail</small></div>
    <div class="col-md-3"><label class="form-label">MRP (₹) <span class="text-muted small">(incl. GST)</span></label>
      <input class="form-control num" data-calc name="mrp" value="<?= $v('mrp', '0') ?>"></div>
    <?php if (!$id): ?>
    <div class="col-md-3"><label class="form-label">Opening Stock Qty</label>
      <input class="form-control num" name="opening_qty" value="0" inputmode="decimal"></div>
    <?= item_photos_new_html() ?>
    <?php else: ?>
    <div class="col-md-3"><label class="form-label">Current Stock</label>
      <input class="form-control" value="<?= rtrim(rtrim($item['stock_qty'], '0'), '.') ?>" disabled>
      <small class="text-muted">Use <a href="<?= url('admin/items/adjust.php?id=' . $id) ?>">Adjust</a> to change</small></div>
    <?php endif; ?>

    <?php if (serials_claims_ready()): ?>
    <div class="col-md-3"><label class="form-label" for="wMonths">Warranty (months)</label>
      <input class="form-control" type="number" name="warranty_months" id="wMonths" min="0" max="600" step="1" inputmode="numeric" value="<?= e((string) ($item['warranty_months'] ?? '')) ?>">
      <small class="text-muted">Counted from the bill date. Empty: no warranty.</small></div>
    <?php endif; ?>

    <?php if (serials_ready()): ?>
    <div class="col-12">
      <div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="has_serial" id="hasSerial" <?= !empty($item['has_serial']) ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="hasSerial"><i class="bi bi-upc-scan"></i> Has serial numbers</label>
        <small class="text-muted">— each unit has its own number (battery, inverter…). Purchases and bills then ask for the serial numbers (optional) and print them under the product.</small></div>
      <div id="snItem" class="mt-2<?= empty($item['has_serial']) ? ' d-none' : '' ?>">
        <?php $snHave = $id ? all("SELECT serial, purchase_id FROM item_serials WHERE item_id = ? AND status = 'in_stock' ORDER BY purchase_id IS NOT NULL, id LIMIT 500", [$id]) : []; ?>
        <?php if ($snHave): ?><div class="mb-2"><small class="text-muted d-block">Serial numbers in stock</small>
          <?php foreach ($snHave as $s): ?><span class="sn-chip me-1 mb-1"><?= e($s['serial']) ?><?php if (serials_can_change((int) $s['purchase_id'])): ?><button type="button" data-sndel="<?= e($s['serial']) ?>" aria-label="Remove <?= e($s['serial']) ?>">×</button><?php endif; ?></span><?php endforeach; ?></div><?php endif; ?>
        <label class="form-label mb-0"><?= $id ? 'Add serial numbers' : 'Serial numbers of the units in stock' ?></label>
        <input type="hidden" name="serials" value="<?= e((string) post('serials')) ?>"><div class="sn-host"></div>
        <small class="text-muted"><?= $id ? 'The stock quantity does not change here.' : 'Optional. Type their number in Opening Stock Qty too, unless a purchase will bring them in.' ?></small>
      </div>
      <script>
      document.addEventListener('DOMContentLoaded', () => {
        const wrap = document.getElementById('snItem'), sw = document.getElementById('hasSerial'), inp = wrap.querySelector('[name=serials]');
        SerialBox(wrap.querySelector('.sn-host'), { mode: 'item', value: inp.value, onChange: t => { inp.value = t; } });
        sw.addEventListener('change', () => wrap.classList.toggle('d-none', !sw.checked));
        wrap.querySelectorAll('[data-sndel]').forEach(b => b.onclick = async () => {
          if (!confirm('Remove serial number ' + b.dataset.sndel + '?')) return;
          const f = new FormData(); f.append('_csrf', CSRF); f.append('item_id', '<?= (int) $id ?>'); f.append('remove', b.dataset.sndel);
          const r = await (await fetch(BASE_URL + 'admin/api/item_serials.php', { method: 'POST', body: f })).json().catch(() => ({}));
          if (r.ok) b.parentElement.remove(); else alert(r.error || 'Not removed — reload the page and try again.');
        });
      });
      </script>
    </div>
    <?php endif; ?>
    <div class="col-12">
      <div class="form-check"><input type="checkbox" class="form-check-input" name="active" id="active" <?= ($item['active'] ?? 1) ? 'checked' : '' ?>>
        <label class="form-check-label" for="active">Active (available for billing)</label></div>
    </div>
  </div>
  <hr>
  <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save</button>
  <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<?= item_photos_card_html($id) ?>
<?php
$history = $id ? all("SELECT c.*, i.gst_rate, i.price_includes_gst, s.name AS supplier_name, p.bill_no, p.bill_date
                      FROM item_price_changes c JOIN items i ON i.id = c.item_id
                      LEFT JOIN suppliers s ON s.id = c.supplier_id LEFT JOIN purchases p ON p.id = c.ref_id AND c.source = 'purchase'
                      WHERE c.item_id = ? ORDER BY c.id DESC LIMIT 50", [$id]) : [];
if ($history): ?>
<div class="card mt-3">
  <div class="card-header py-2"><h6 class="mb-0"><i class="bi bi-graph-up-arrow"></i> Price History</h6></div>
  <div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Date</th><th>Change</th><th>From</th></tr></thead>
    <tbody>
    <?php foreach ($history as $c): ?>
      <tr<?= $c['seen_at'] ? '' : ' class="pa-new"' ?>>
        <td class="text-nowrap" data-sort="<?= e($c['created_at']) ?>"><?= date('d-M-Y h:i A', strtotime($c['created_at'])) ?></td>
        <td><?= price_change_text($c) ?></td>
        <td class="small"><?= price_change_source($c) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<datalist id="brands"><?php foreach (all("SELECT DISTINCT brand FROM items WHERE brand<>'' ORDER BY brand") as $b): ?><option value="<?= e($b['brand']) ?>"><?php endforeach; ?></datalist>
<datalist id="cats"><?php foreach (all("SELECT DISTINCT category FROM items WHERE category<>'' ORDER BY category") as $b): ?><option value="<?= e($b['category']) ?>"><?php endforeach; ?></datalist>
<script>
// "Prices include GST": labels, live conversion when switched, and the other figure under each price.
(() => {
  const sw = document.getElementById('priceIncl'), gst = document.querySelector('[name=gst_rate]');
  const f = () => 1 + (parseFloat(gst.value) || 0) / 100;
  const r2 = n => (Math.round((n + Number.EPSILON) * 100) / 100).toFixed(2);
  const buy = document.getElementById('buyPrice'), buyEx = document.getElementById('buyEx');   // always with GST, whatever the switch says
  const show = () => {
    if (buy) { const b = parseFloat(buy.value) || 0; buyEx.textContent = b ? '= ₹' + r2(b / f()) + ' before GST' : ''; }
    document.querySelectorAll('.gstlbl').forEach(el => el.textContent = sw.checked ? '(incl. GST)' : '(before GST)');
    document.querySelectorAll('.gstprice').forEach(inp => {
      const x = parseFloat(inp.value) || 0, hint = inp.closest('div').querySelector('.other');   // closest div: the 🧮 wrapper sits between
      hint.textContent = !x ? '' : sw.checked ? '= ₹' + r2(x / f()) + ' before GST' : '= ₹' + r2(x * f()) + ' with ' + gst.value + '% GST';
    });
  };
  sw.addEventListener('change', () => {
    document.querySelectorAll('.gstprice').forEach(inp => {
      const x = parseFloat(inp.value) || 0;
      if (!x) return;
      // switching back without editing restores the exact value (no rounding drift)
      if (inp.dataset.flip && inp.dataset.flipTo === inp.value) { inp.value = inp.dataset.flip; delete inp.dataset.flip; return; }
      const before = inp.value;
      inp.value = sw.checked ? r2(x * f()) : (Math.round(x / f() * 10000) / 10000).toString();
      inp.dataset.flip = before; inp.dataset.flipTo = inp.value;
    });
    show();
  });
  document.querySelectorAll('.gstprice').forEach(inp => inp.addEventListener('input', show));
  if (buy) buy.addEventListener('input', show);
  gst.addEventListener('change', show);
  show();
})();
// live preview of the auto part number (same rule as item_code() in functions.php)
(() => {
  const out = document.getElementById('pnPreview'), b = document.querySelector('[name=brand]'), c = document.querySelector('[name=category]');
  const L = s => { s = (s || '').toUpperCase().replace(/[^A-Z0-9]/g, ''); return s ? s.slice(0, 3).padEnd(3, 'X') : 'GEN'; };
  const upd = () => { const no = out.dataset.no; out.value = <?= json_encode(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) setting('item_code_prefix', ITEM_CODE_PREFIX))) ?: ITEM_CODE_PREFIX) ?> + L(b.value) + L(c.value) + (no ? String(no).padStart(3, '0') : '###'); };
  b.addEventListener('input', upd); c.addEventListener('input', upd); upd();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
