<?php
$PAGE_TITLE = 'New Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase.php';
require_once __DIR__ . '/../../includes/bill_scan.php';   // the supplier's bill (photo / PDF) kept with the purchase
require_once __DIR__ . '/../../includes/party_files.php';   // doc_scan_script()

$suppliers = all("SELECT id, name, gstin FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name");   // recently active first
$preSup = (int) ($_SERVER['REQUEST_METHOD'] === 'POST' ? post('supplier_id') : get('supplier_id'));   // kept when the form comes back with an error
// receiving a purchase order: supplier and what is still to come are filled in (includes/purchase_orders.php)
require_once __DIR__ . '/../../includes/purchase_orders.php';
$poId = purchase_orders_ready() ? (int) ($_POST['po_id'] ?? get('po_id')) : 0;
$PO = $poId ? one("SELECT * FROM purchase_orders WHERE id = ? AND status IN ('open', 'partial')", [$poId]) : null;
if ($poId && !$PO) { flash('That purchase order is not open.', 'warning'); $poId = 0; }
if ($PO) $preSup = (int) $PO['supplier_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplierId = (int) post('supplier_id');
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

    if (!$errors) {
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
            flash('Error: ' . $ex->getMessage(), 'danger');
        }
    } else {
        foreach ($errors as $er) flash($er, 'danger');
    }
}
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">New Purchase Entry<?= $PO ? ' <span class="text-muted fs-6">· receiving order <a href="' . url('admin/purchases/order.php?id=' . $poId) . '">' . e($PO['po_no']) . '</a></span>' : '' ?></h4>
  <?php if (can('purchases.scan')): ?><a href="<?= url('admin/purchases/scan.php' . ($preSup ? '?supplier_id=' . $preSup : '')) ?>" class="btn btn-outline-primary"><i class="bi bi-camera"></i> Upload bill photo</a><?php endif; ?>
</div>
<form method="post" enctype="multipart/form-data" class="card"><div class="card-body">
  <?= csrf_field() ?><?php if ($PO): ?><input type="hidden" name="po_id" value="<?= $poId ?>"><?php endif; ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><label class="form-label required">Supplier</label>
      <select class="form-select js-search" name="supplier_id" required>
        <option value="">— select —</option>
        <?php foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>" <?= $preSup === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['gstin'] ? ' · ' . e($s['gstin']) : '' ?></option><?php endforeach; ?>
      </select>
      <small><a href="#" id="supAdd"><i class="bi bi-plus-circle"></i> New supplier (search by GSTIN)</a></small>
    </div>
    <div class="col-md-3"><label class="form-label">Supplier Bill No.</label><input class="form-control" name="bill_no" id="billNo" value="<?= e((string) post('bill_no')) ?>"></div>
    <div class="col-md-3"><label class="form-label">Bill Date</label><input type="date" class="form-control" name="bill_date" value="<?= e((string) (post('bill_date') ?: today())) ?>"></div>
    <div class="col-12" id="supCard"></div><!-- the chosen supplier: GSTIN, legal name, address, state, phones, due (assets/js/supplier-card.js) -->
  </div>

  <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="width:<?= feature_on('batch') ? 14 : 22 ?>%"><?= biz('code') ?></th><th style="min-width:200px">Description</th>
        <th style="width:8%">Qty</th><th style="width:7%" title="Free from the supplier — goes into stock, not charged">Free</th>
        <?php if (feature_on('batch')): ?><th style="width:8%">Batch</th><th style="width:10%">Expiry</th><?php endif; ?>
        <th style="width:12%">Rate <small class="text-muted">with GST</small></th><th style="width:7%">GST%</th>
        <th style="width:11%">Sell ₹ <small class="text-muted">with GST</small></th><th style="width:11%">MRP ₹</th><th class="num">Amount <small class="text-muted">with GST</small></th><th class="no-sort text-nowrap">Action</th>
      </tr></thead>
      <tbody></tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-6">
      <label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea>
      <label class="form-label mt-3"><i class="bi bi-paperclip"></i> Supplier's bill <span class="text-muted small">(photo or PDF, optional — kept with the purchase)</span></label>
      <input type="file" class="form-control" name="bill_file" accept="image/*,application/pdf,.pdf" data-doc data-bill-file data-max-bytes="<?= (int) bill_effective_max_bytes() ?>">
    </div>
    <div class="col-md-6">
      <table class="table table-sm">
        <tr><td>Before GST</td><td class="num" id="t_sub">0.00</td></tr>
        <tr><td>GST</td><td class="num" id="t_gst">0.00</td></tr>
        <tr><td>Other Charges ₹</td><td class="num"><input class="form-control form-control-sm num" name="other_charges" value="0" oninput="calc()"></td></tr>
        <tr class="fw-bold"><td>Total</td><td class="num" id="t_total">0.00</td></tr>
        <tr><td>Paid Now ₹</td><td class="num"><input class="form-control form-control-sm num" name="paid_amount" value="0"></td></tr>
        <tr><td>Pay Mode</td><td><select class="form-select form-select-sm" name="pay_mode"><option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Cheque</option></select></td></tr>
      </table>
    </div>
  </div>
  <hr>
  <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save Purchase</button>
  <a href="<?= url('admin/purchases/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>

<template id="rowTpl">
  <tr>
    <td><input type="hidden" class="iid" name="item_id[]"><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off" placeholder="<?= business_type() === 'spares' ? '' : 'search…' ?>"></td>
    <td><input class="form-control form-control-sm nm" name="name[]">
      <div class="hsn-line"><span>HSN</span><input class="form-control form-control-sm hsn" name="hsn[]" placeholder="—" maxlength="10"></div>
      <input type="hidden" class="sn" name="serials[]"><div class="sn-host"></div><!-- serial numbers: products with "Has serial numbers" --></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
    <td><input class="form-control form-control-sm free num" name="free[]" value="0"></td>
    <?php if (feature_on('batch')): ?><td><input class="form-control form-control-sm batch" name="batch[]"></td>
    <td><input type="date" class="form-control form-control-sm expiry" name="expiry[]"></td><?php endif; ?>
    <td><input class="form-control form-control-sm rate num" name="rate[]" data-calc value="0" oninput="calc()"></td>
    <td><input class="form-control form-control-sm gst num" name="gst[]" value="<?= qty_fmt(biz_default_gst()) ?>" oninput="calc()"></td>
    <td><input class="form-control form-control-sm sell num" name="sell[]" value="0"></td>
    <td><input class="form-control form-control-sm mrp num" data-calc name="mrp[]" value="0"></td>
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
  if (window.SN_ALL) { const go = () => serialBox(tr, true); window.SerialBox ? go() : document.addEventListener('DOMContentLoaded', go); }   // every line (Settings)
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
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_gst').textContent = money(gst);
  document.getElementById('t_total').textContent = money(sub + gst + other);
}
<?php if ($PO): ?>
// what is still to come on the order — change the qty / rate to what the bill says
<?= json_encode(array_map(fn($l) => ['pn' => (string) $l['part_number'], 'iid' => (int) $l['item_id'], 'nm' => $l['description'], 'hsn' => (string) $l['hsn_code'],
    'qty' => qty_fmt($l['pending']), 'rate' => (float) $l['rate'], 'gst' => qty_fmt($l['gst_rate']), 'sell' => (float) $l['sale_price'], 'mrp' => (float) $l['mrp']], po_pending_lines($poId))) ?>.forEach(addRow);
<?php else: ?>
addRow(); addRow();
<?php endif; ?>
</script>
<?= doc_scan_script() ?><script src="<?= url('assets/js/bill-file.js') ?>"></script>
<?php require_once __DIR__ . '/../../includes/invoice_pdf.php'; ?>
<script src="<?= url('assets/js/supplier-card.js') ?>"></script>
<script>
SupplierCard({select: document.querySelector('[name=supplier_id]'), host: document.getElementById('supCard'), billNo: document.getElementById('billNo'),
  addBtn: document.getElementById('supAdd'), api: <?= json_encode(url('admin/api/supplier_card.php')) ?>, gstApi: <?= json_encode(url('admin/api/gstin.php')) ?>,
  token: <?= json_encode(csrf_token()) ?>, states: <?= json_encode(GST_STATES) ?>, canCreate: <?= json_encode(can('suppliers.create')) ?>, canEdit: <?= json_encode(can('suppliers.edit')) ?>});
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
