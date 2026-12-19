<?php
// New purchase, or (?id=) a saved one opened for editing — same rules as Edit purchase in the app: update_purchase().
$PAGE_TITLE = !empty($_GET['id']) ? 'Edit Purchase' : 'New Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase.php';
require_once __DIR__ . '/../../includes/bill_scan.php';   // the supplier's bill (photo / PDF) kept with the purchase
require_once __DIR__ . '/../../includes/party_files.php';   // doc_scan_script()
require_once __DIR__ . '/../../includes/payment_files.php';   // payment receipt / G-Pay screenshot with what is paid now

// editing a saved purchase
$EDIT = (int) get('id') ? one("SELECT * FROM purchases WHERE id = ?", [(int) get('id')]) : null;
if ((int) get('id')) {
    if (!$EDIT) { flash('Purchase not found', 'danger'); redirect('admin/purchases/index.php'); }
    need('purchases.edit');
    party_guard_purchase($EDIT);
    if ($why = purchase_locked_reason((int) $EDIT['id'])) { flash(e($why), 'warning'); redirect('admin/purchases/view.php?id=' . $EDIT['id']); }
    $paidParts = purchase_paid_parts($EDIT);
    $discount = purchase_discount($EDIT);   // bills from the old software: in the total only
}

$suppliers = all("SELECT id, name, gstin FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name");   // recently active first
$preSup = (int) ($_SERVER['REQUEST_METHOD'] === 'POST' ? post('supplier_id') : get('supplier_id'));   // kept when the form comes back with an error
// receiving a purchase order: supplier and what is still to come are filled in (includes/purchase_orders.php)
require_once __DIR__ . '/../../includes/purchase_orders.php';
if ($EDIT) $preSup = (int) $EDIT['supplier_id'];   // the supplier of a saved bill stays
$poId = !$EDIT && purchase_orders_ready() ? (int) ($_POST['po_id'] ?? get('po_id')) : 0;
$PO = $poId ? one("SELECT * FROM purchase_orders WHERE id = ? AND status IN ('open', 'partial')", [$poId]) : null;
if ($poId && !$PO) { flash('That purchase order is not open.', 'warning'); $poId = 0; }
if ($PO) $preSup = (int) $PO['supplier_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplierId = $EDIT ? (int) $EDIT['supplier_id'] : (int) post('supplier_id');
    $lines = [];
    foreach ((array) post('pn', []) as $i => $pn) {
        $pn = trim($pn);
        $nm = trim(post('name')[$i] ?? '');
        $qty = num(post('qty')[$i] ?? 0);
        $rate = num(post('rate')[$i] ?? 0);
        if (($pn === '' && $nm === '') || $qty <= 0) continue;
        $lines[] = [
            'pn' => $pn,
            'item_id' => (int) (post('item_id')[$i] ?? 0) ?: null,
            'name' => $nm !== '' ? $nm : $pn,
            'free' => num(post('free')[$i] ?? 0),
            'batch' => trim(post('batch')[$i] ?? ''),
            'expiry' => trim(post('expiry')[$i] ?? ''),
            'qty' => $qty,
            'rate' => $rate,
            'gst' => num(post('gst')[$i] ?? 0),
            'sell' => num(post('sell')[$i] ?? 0),
            'mrp'  => num(post('mrp')[$i] ?? 0),
            'hsn'  => trim(post('hsn')[$i] ?? ''),
            'serials' => (string) (post('serials')[$i] ?? ''),   // battery … serial numbers, one per line
        ];
    }
    $errors = [];
    if (!$supplierId) $errors[] = 'Choose a supplier.';
    if (!$lines) $errors[] = 'Add at least one item with quantity.';

    $billDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('bill_date')) && strtotime(post('bill_date')) ? post('bill_date') : '';
    if ($EDIT && $billDate > today()) $errors[] = 'The bill date is in the future.';
    if ($EDIT && !$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            one("SELECT id FROM purchases WHERE id = ? FOR UPDATE", [$EDIT['id']]);
            if (!hash_equals(purchase_stamp((int) $EDIT['id']), (string) post('stamp'))) throw new RuntimeException('This purchase was changed somewhere else meanwhile (maybe in the app). Open it again and repeat your change.');
            foreach ($lines as &$l) {   // a product typed here that isn't chosen from the list: the one with that code, else a new one
                if (!$l['item_id']) $l['item_id'] = (int) (find_item_by_pn($l['pn'])['id'] ?? 0) ?: purchase_new_item($l);
                if (!feature_on('batch')) unset($l['batch'], $l['expiry']);   // not on this page: kept as they are
            }
            unset($l);
            update_purchase((int) $EDIT['id'], ['bill_no' => mb_substr(trim((string) post('bill_no')), 0, 50), 'bill_date' => $billDate ?: $EDIT['bill_date'],
                'other_charges' => num(post('other_charges')), 'paid_amount' => num(post('paid_amount')), 'pay_mode' => post('pay_mode'), 'notes' => post('notes'), 'lines' => $lines]
                + ($discount > 0 ? ['discount' => num(post('discount', $discount))] : []), (int) $U['id']);
            $pdo->commit();
            flash('Purchase updated. Stock adjusted.');
            payment_files_from_purchase((int) $EDIT['id'], (int) $U['id']);
            redirect('admin/purchases/view.php?id=' . $EDIT['id']);
        } catch (RuntimeException $ex) {
            $pdo->rollBack();
            if ($ex instanceof PDOException) throw $ex;   // database trouble: logged, not shown
            flash(e($ex->getMessage()), 'danger');
        } catch (Throwable $ex) { $pdo->rollBack(); throw $ex; }
    } elseif (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $purchaseId = create_purchase([
                'supplier_id'   => $supplierId,
                'bill_no'       => trim(post('bill_no')),
                'bill_date'     => post('bill_date') ?: today(),
                'other_charges' => num(post('other_charges')),
                'paid_amount'   => num(post('paid_amount')),
                'pay_mode'      => post('pay_mode'),
                'notes'         => post('notes'),
                'lines'         => $lines,
            ], (int) $U['id'], true);
            if ($PO) po_receive($poId, $purchaseId);   // the order's lines: received
            $pdo->commit();
            flash('Purchase recorded. Stock updated.' . ($PO ? ' Purchase order ' . e($PO['po_no']) . ' updated.' : ''));
            payment_files_from_purchase((int) $purchaseId, (int) $U['id']);   // payment receipt / G-Pay screenshot
            // the supplier's bill (photo / PDF), if one was chosen: kept with the purchase; a bad file doesn't undo the purchase
            if (($_FILES['bill_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    purchase_attach_bill($purchaseId, $_FILES['bill_file'], (int) $U['id']);
                } catch (BillUploadError $ex) {
                    flash('The bill photo was not saved: ' . $ex->getMessage() . ' Use "Attach bill" on the purchase to try again.', 'warning');
                }
            }
            redirect('admin/purchases/view.php?id=' . $purchaseId);
        } catch (Throwable $ex) {
            $pdo->rollBack();
            flash('Error: ' . e($ex->getMessage()), 'danger');
        }
    } else {
        foreach ($errors as $er) flash($er, 'danger');
    }
}
$posted = $_SERVER['REQUEST_METHOD'] === 'POST';
$val = fn(string $k, $saved = '') => (string) ($posted ? post($k) : $saved);   // what was typed, when the form comes back with an error
// rows to start with: what was typed (the form came back with an error), else the saved bill
$initLines = $posted ? array_map(fn($l) => ['iid' => $l['item_id'] ?: '', 'pn' => $l['pn'], 'nm' => $l['name'], 'hsn' => $l['hsn'], 'qty' => $l['qty'], 'free' => $l['free'], 'batch' => $l['batch'],
                        'expiry' => $l['expiry'], 'rate' => $l['rate'], 'gst' => $l['gst'], 'sell' => $l['sell'], 'mrp' => $l['mrp'], 'sn' => $l['serials'],
                        'must' => $l['item_id'] && serials_ready() ? (int) scalar("SELECT has_serial FROM items WHERE id = ?", [$l['item_id']]) : 0], $lines)
                     : ($EDIT ? purchase_edit_lines($EDIT) : []);
$hideNew = $EDIT ? ' d-none' : '';   // selling price, MRP and HSN belong to the product, not to a saved bill
$modes = ['Cash', 'UPI', 'Bank Transfer', 'Cheque'];
$mode = $val('pay_mode', $EDIT ? $paidParts['mode'] : 'Cash');
if ($mode !== '' && !in_array($mode, $modes, true)) $modes[] = $mode;
?>
<?php foreach ($posted ? flash() : [] as $f): ?><div class="alert alert-<?= e($f['type']) ?>"><?= $f['msg'] ?></div><?php endforeach; /* the header was printed before the form was checked */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><?= $EDIT ? 'Edit Purchase <span class="text-muted fs-6">· ' . e($EDIT['bill_no'] ?: '#' . $EDIT['id']) . '</span>' : 'New Purchase Entry' ?><?= $PO ? ' <span class="text-muted fs-6">· receiving order <a href="' . url('admin/purchases/order.php?id=' . $poId) . '">' . e($PO['po_no']) . '</a></span>' : '' ?></h4>
  <?php if (!$EDIT && can('purchases.scan')): ?><a href="<?= url('admin/purchases/scan.php' . ($preSup ? '?supplier_id=' . $preSup : '')) ?>" class="btn btn-outline-primary"><i class="bi bi-camera"></i> Upload bill photo</a><?php endif; ?>
</div>
<form method="post" enctype="multipart/form-data" class="card"><div class="card-body">
  <?= csrf_field() ?><?php if ($EDIT): ?><input type="hidden" name="stamp" value="<?= e($val('stamp', purchase_stamp((int) $EDIT['id']))) ?>"><?php endif; ?><?php if ($PO): ?><input type="hidden" name="po_id" value="<?= $poId ?>"><?php endif; ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><label class="form-label required">Supplier</label>
      <select class="form-select js-search" name="supplier_id" required<?= $EDIT ? ' disabled' : '' ?>>
        <option value="">— select —</option>
        <?php $dueOf = party_due_options('supplier'); foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $preSup === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['gstin'] ? ' · ' . e($s['gstin']) : '' ?></option><?php endforeach; ?>
      </select>
      <small<?= $EDIT ? ' class="d-none"' : '' ?>><a href="#" id="supAdd"><i class="bi bi-plus-circle"></i> New supplier (search by GSTIN)</a></small>
    </div>
    <div class="col-md-3"><label class="form-label">Supplier Bill No.</label><input class="form-control" name="bill_no" id="billNo" value="<?= e($val('bill_no', $EDIT['bill_no'] ?? '')) ?>"></div>
    <div class="col-md-3"><label class="form-label">Bill Date</label><input type="date" class="form-control" name="bill_date" value="<?= e($val('bill_date', $EDIT['bill_date'] ?? '') ?: today()) ?>"<?= $EDIT ? ' max="' . today() . '"' : '' ?>></div>
    <div class="col-12" id="supCard"></div><!-- the chosen supplier: GSTIN, legal name, address, state, phones, due (assets/js/supplier-card.js) -->
  </div>

  <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="width:<?= feature_on('batch') ? 14 : 22 ?>%"><?= biz('code') ?></th><th style="min-width:200px">Description</th>
        <th style="width:8%">Qty</th><th style="width:7%" title="Free from the supplier — goes into stock, not charged">Free</th>
        <?php if (feature_on('batch')): ?><th style="width:8%">Batch</th><th style="width:10%">Expiry</th><?php endif; ?>
        <th style="width:12%">Rate <small class="text-muted">with GST</small></th><th style="width:7%">GST%</th>
        <th class="<?= trim($hideNew) ?>" style="width:11%">Sell ₹ <small class="text-muted">with GST</small></th><th class="<?= trim($hideNew) ?>" style="width:11%">MRP ₹</th><th class="num">Amount <small class="text-muted">with GST</small></th><th class="no-sort text-nowrap">Action</th>
      </tr></thead>
      <tbody></tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-6">
      <label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"><?= e($val('notes', $EDIT['notes'] ?? '')) ?></textarea>
      <?php if (!$EDIT): ?><label class="form-label mt-3"><i class="bi bi-paperclip"></i> Supplier's bill <span class="text-muted small">(photo or PDF, optional — kept with the purchase)</span></label>
      <div class="d-flex flex-wrap gap-2 mb-2" id="billPick">
        <button type="button" class="btn btn-outline-primary" data-pick="camera"><i class="bi bi-camera"></i> Camera</button>
        <button type="button" class="btn btn-outline-primary" data-pick="photo"><i class="bi bi-image"></i> Photo</button>
        <button type="button" class="btn btn-outline-primary" data-pick="pdf"><i class="bi bi-file-earmark-pdf"></i> PDF</button>
        <button type="button" class="btn btn-outline-danger d-none" data-pick="clear"><i class="bi bi-x-lg"></i> Remove</button></div>
      <input type="file" class="d-none" id="billFile" name="bill_file" accept="image/*,application/pdf,.pdf" data-doc data-bill-file data-max-bytes="<?= (int) bill_effective_max_bytes() ?>"><?php endif; ?>
    </div>
    <div class="col-md-6">
      <table class="table table-sm">
        <tr><td>Before GST</td><td class="num" id="t_sub">0.00</td></tr>
        <tr><td>GST</td><td class="num" id="t_gst">0.00</td></tr>
        <?php if ($EDIT && $discount > 0): ?><tr><td>Discount on this bill ₹ <small class="text-muted">(with GST)</small></td><td class="num"><input class="form-control form-control-sm num" name="discount" value="<?= e($val('discount', $discount)) ?>" oninput="calc()"></td></tr><?php endif; ?>
        <tr><td>Other Charges ₹</td><td class="num"><input class="form-control form-control-sm num" name="other_charges" value="<?= e($val('other_charges', $EDIT ? (float) $EDIT['other_charges'] : '0')) ?>" oninput="calc()"></td></tr>
        <tr class="fw-bold"><td>Total</td><td class="num" id="t_total">0.00</td></tr>
        <tr><td><?= $EDIT ? 'Paid with this bill ₹' : 'Paid Now ₹' ?></td><td class="num"><input class="form-control form-control-sm num" name="paid_amount" value="<?= e($val('paid_amount', $EDIT ? $paidParts['amount'] : '0')) ?>"></td></tr>
        <?php if ($EDIT && $paidParts['later'] > 0): ?><tr><td>Paid later <small class="text-muted">(stays)</small></td><td class="num"><?= money($paidParts['later']) ?></td></tr><?php endif; ?>
        <tr><td>Pay Mode</td><td><select class="form-select form-select-sm" name="pay_mode"><?php foreach ($modes as $m): ?><option<?= $m === $mode ? ' selected' : '' ?>><?= e($m) ?></option><?php endforeach; ?></select></td></tr>
      </table>
      <?= payment_files_input_html() ?>
    </div>
  </div>
  <hr>
  <button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= $EDIT ? 'Save changes' : 'Save Purchase' ?></button>
  <a href="<?= url($EDIT ? 'admin/purchases/view.php?id=' . $EDIT['id'] : 'admin/purchases/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>

<template id="rowTpl">
  <tr>
    <td><input type="hidden" class="iid" name="item_id[]"><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off" placeholder="<?= business_type() === 'spares' ? '' : 'search…' ?>"></td>
    <td><input class="form-control form-control-sm nm" name="name[]">
      <div class="hsn-line<?= $hideNew ?>"><span>HSN</span><input class="form-control form-control-sm hsn" name="hsn[]" placeholder="—" maxlength="10"></div>
      <input type="hidden" class="sn" name="serials[]"><div class="sn-host"></div><!-- serial numbers: products with "Has serial numbers" --></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
    <td><input class="form-control form-control-sm free num" name="free[]" value="0"></td>
    <?php if (feature_on('batch')): ?><td><input class="form-control form-control-sm batch" name="batch[]"></td>
    <td><input type="date" class="form-control form-control-sm expiry" name="expiry[]"></td><?php endif; ?>
    <td><input class="form-control form-control-sm rate num" name="rate[]" data-calc value="0" oninput="calc()"></td>
    <td><input class="form-control form-control-sm gst num" name="gst[]" value="<?= qty_fmt(biz_default_gst()) ?>" oninput="calc()"></td>
    <td class="<?= trim($hideNew) ?>"><input class="form-control form-control-sm sell num" name="sell[]" value="0"></td>
    <td class="<?= trim($hideNew) ?>"><input class="form-control form-control-sm mrp num" data-calc name="mrp[]" value="0"></td>
    <td class="num amt">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove();calc()"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
// serial numbers under the line: only for products with "Has serial numbers" (assets/js/serials.js)
function serialBox(tr, on, must) {
  tr._must = !!must;
  const host = tr.querySelector('.sn-host'), sn = tr.querySelector('.sn');
  if (!on || !window.SerialBox) { host.innerHTML = ''; sn.value = ''; tr._sn = null; return; }
  if (tr._sn) return;   // already there: keep what was typed
  const qty = () => (parseFloat(tr.querySelector('.qty').value) || 0) + (parseFloat(tr.querySelector('.free').value) || 0);   // free units have serials too
  tr._sn = SerialBox(host, { mode: 'purchase', get itemId() { return tr.querySelector('.iid').value; }, get must() { return tr._must; }, name: () => tr.querySelector('.nm').value, value: sn.value, qty, onChange: t => { sn.value = t; } });
}
function addRow(data) {
  const tpl = document.getElementById('rowTpl').content.cloneNode(true);
  document.querySelector('#lines tbody').appendChild(tpl);
  const tr = document.querySelector('#lines tbody tr:last-child');
  const pn = tr.querySelector('.pn'), gstBox = tr.querySelector('.gst');
  tr._gp = [gstPrice(tr.querySelector('.rate'), gstBox, { both: true }), gstPrice(tr.querySelector('.sell'), gstBox)];   // shown and typed with GST
  attachItemSearch(pn, r => {
    pn.value = r.part_number;
    tr.querySelector('.iid').value = r.id;
    tr.querySelector('.nm').value = r.name;
    tr.querySelector('.hsn').value = r.hsn_code || '';
    tr.querySelector('.gst').value = parseFloat(r.gst_rate);
    tr.querySelector('.rate').value = parseFloat(r.purchase_price) || 0;
    tr.querySelector('.sell').value = parseFloat(r.sale_price) || 0;
    tr.querySelector('.mrp').value = parseFloat(r.mrp) || 0;
    serialBox(tr, +r.has_serial === 1 || window.SN_ALL, +r.has_serial === 1);
    calc();
    if (tr._sn && +r.has_serial === 1) setTimeout(() => tr._sn && tr._sn.ask());   // which units came?
  }, { quickAdd: false, pickOnLeave: () => !tr.querySelector('.iid').value });
  pn.addEventListener('input', () => { tr.querySelector('.iid').value = ''; tr._must = false; if (!window.SN_ALL) serialBox(tr, false); });
  tr.querySelector('.free').addEventListener('input', () => tr._sn && tr._sn.refresh());   // typed something else: not the picked product any more   // unknown part numbers become new items when the purchase is saved
  if (data) Object.entries(data).forEach(([k, v]) => { const el = tr.querySelector('.' + k); if (el) el.value = v; });
  if (data && (data.sn || data.must)) { const go = () => window.SerialBox && serialBox(tr, true, data.must); window.SerialBox ? go() : document.addEventListener('DOMContentLoaded', go); }   // a saved bill's numbers
  else if (window.SN_ALL) { const go = () => serialBox(tr, true); window.SerialBox ? go() : document.addEventListener('DOMContentLoaded', go); }   // every line (Settings)
  calc();
}
function calc() {
  let sub = 0, gst = 0;
  document.querySelectorAll('#lines tbody tr').forEach(tr => {
    if (tr._sn) tr._sn.refresh();
    if (tr._gp) tr._gp.forEach(show => show());
    const q = parseFloat(tr.querySelector('.qty').value) || 0;
    const r = parseFloat(tr.querySelector('.rate').value) || 0;
    const g = parseFloat(tr.querySelector('.gst').value) || 0;
    const amt = q * r;
    tr.querySelector('.amt').textContent = money(amt * (1 + g / 100));
    sub += amt; gst += amt * g / 100;
  });
  const other = parseFloat(document.querySelector('[name=other_charges]').value) || 0;
  const less = Math.max(0, parseFloat(document.querySelector('[name=discount]')?.value) || 0);
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_gst').textContent = money(gst);
  document.getElementById('t_total').textContent = money(sub + gst + other - less);
}
<?php if ($initLines): ?>
<?= json_encode($initLines, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>.forEach(addRow);
<?php elseif ($PO): ?>
// what is still to come on the order — change the qty / rate to what the bill says
<?= json_encode(array_map(fn($l) => ['pn' => (string) $l['part_number'], 'iid' => (int) $l['item_id'], 'nm' => $l['description'], 'hsn' => (string) $l['hsn_code'],
    'qty' => qty_fmt($l['pending']), 'rate' => (float) $l['rate'], 'gst' => qty_fmt($l['gst_rate']), 'sell' => (float) $l['sale_price'], 'mrp' => (float) $l['mrp']], po_pending_lines($poId))) ?>.forEach(addRow);
<?php else: ?>
addRow(); addRow();
<?php endif; ?>
</script>
<?= doc_scan_script() ?><script src="<?= url('assets/js/bill-file.js') ?>"></script>
<script>
(() => {   // the supplier's bill: camera, a saved photo or a PDF — one file
  const box = document.getElementById('billPick'), inp = document.getElementById('billFile'); if (!box) return;
  const clear = box.querySelector('[data-pick=clear]'), show = () => clear.classList.toggle('d-none', !inp.files.length);
  box.addEventListener('click', e => {
    const b = e.target.closest('[data-pick]'); if (!b) return;
    const k = b.dataset.pick;
    if (k === 'clear') { inp.value = ''; inp.dispatchEvent(new Event('change', { bubbles: true })); show(); return; }
    inp.accept = k === 'pdf' ? 'application/pdf,.pdf' : 'image/*';
    if (k === 'camera') inp.setAttribute('capture', 'environment'); else inp.removeAttribute('capture');
    inp.toggleAttribute('data-doc', k !== 'pdf');   // a PDF is never "Normal or Document?"
    inp.dataset.picked = '1';                       // camera or gallery was already chosen here
    inp.click();
  });
  inp.addEventListener('change', show);
  inp.addEventListener('cancel', show);
})();
</script>
<?php require_once __DIR__ . '/../../includes/invoice_pdf.php'; ?>
<script src="<?= url('assets/js/supplier-card.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/supplier-card.js') ?>"></script>
<script>
SupplierCard({self: <?= (int) ($EDIT['id'] ?? 0) ?>, select: document.querySelector('[name=supplier_id]'), host: document.getElementById('supCard'), billNo: document.getElementById('billNo'),
  addBtn: document.getElementById('supAdd'), api: <?= json_encode(url('admin/api/supplier_card.php')) ?>, gstApi: <?= json_encode(url('admin/api/gstin.php')) ?>,
  token: <?= json_encode(csrf_token()) ?>, states: <?= json_encode(GST_STATES) ?>, canCreate: <?= json_encode(can('suppliers.create')) ?>, canEdit: <?= json_encode(can('suppliers.edit')) ?>});
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
