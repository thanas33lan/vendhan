<?php
$PAGE_TITLE = 'New Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase.php';

$suppliers = all("SELECT id, name FROM suppliers WHERE active = 1 ORDER BY name");
$preSup = (int) get('supplier_id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplierId = (int) post('supplier_id');
    $lines = [];
    foreach ((array) post('pn', []) as $i => $pn) {
        $pn = trim($pn);
        $qty = num(post('qty')[$i] ?? 0);
        $rate = num(post('rate')[$i] ?? 0);
        if ($pn === '' || $qty <= 0) continue;
        $lines[] = [
            'pn' => $pn,
            'name' => trim(post('name')[$i] ?? $pn),
            'qty' => $qty,
            'rate' => $rate,
            'gst' => num(post('gst')[$i] ?? 0),
            'sell' => num(post('sell')[$i] ?? 0),
            'mrp'  => num(post('mrp')[$i] ?? 0),
            'hsn'  => trim(post('hsn')[$i] ?? ''),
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
            $pdo->commit();
            flash('Purchase recorded. Stock updated.');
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
  <h4 class="mb-0">New Purchase Entry</h4>
  <a href="<?= url('admin/purchases/scan.php' . ($preSup ? '?supplier_id=' . $preSup : '')) ?>" class="btn btn-outline-primary"><i class="bi bi-camera"></i> Upload bill photo</a>
</div>
<form method="post" class="card"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><label class="form-label required">Supplier</label>
      <select class="form-select js-search" name="supplier_id" required>
        <option value="">— select —</option>
        <?php foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>" <?= $preSup === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select>
      <small><a href="<?= url('admin/suppliers/edit.php') ?>" target="_blank">+ Add supplier</a></small>
    </div>
    <div class="col-md-3"><label class="form-label">Supplier Bill No.</label><input class="form-control" name="bill_no"></div>
    <div class="col-md-3"><label class="form-label">Bill Date</label><input type="date" class="form-control" name="bill_date" value="<?= today() ?>"></div>
  </div>

  <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="width:22%">Part No.</th><th>Description</th><th>HSN</th>
        <th style="width:8%">Qty</th><th style="width:11%">Rate</th><th style="width:7%">GST%</th>
        <th style="width:11%">Sell ₹</th><th style="width:11%">MRP ₹</th><th class="num">Amount</th><th></th>
      </tr></thead>
      <tbody></tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-6">
      <label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea>
    </div>
    <div class="col-md-6">
      <table class="table table-sm">
        <tr><td>Subtotal</td><td class="num" id="t_sub">0.00</td></tr>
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
    <td><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off"></td>
    <td><input class="form-control form-control-sm nm" name="name[]"></td>
    <td><input class="form-control form-control-sm hsn" name="hsn[]" style="width:80px"></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
    <td><input class="form-control form-control-sm rate num" name="rate[]" value="0" oninput="calc()"></td>
    <td><input class="form-control form-control-sm gst num" name="gst[]" value="18" oninput="calc()"></td>
    <td><input class="form-control form-control-sm sell num" name="sell[]" value="0"></td>
    <td><input class="form-control form-control-sm mrp num" name="mrp[]" value="0"></td>
    <td class="num amt">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove();calc()"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
function addRow(data) {
  const tpl = document.getElementById('rowTpl').content.cloneNode(true);
  document.querySelector('#lines tbody').appendChild(tpl);
  const tr = document.querySelector('#lines tbody tr:last-child');
  const pn = tr.querySelector('.pn');
  attachItemSearch(pn, r => {
    pn.value = r.part_number;
    tr.querySelector('.nm').value = r.name;
    tr.querySelector('.hsn').value = r.hsn_code || '';
    tr.querySelector('.gst').value = parseFloat(r.gst_rate);
    tr.querySelector('.rate').value = parseFloat(r.purchase_price) || 0;
    tr.querySelector('.sell').value = parseFloat(r.sale_price) || 0;
    tr.querySelector('.mrp').value = parseFloat(r.mrp) || 0;
    calc();
  }, { quickAdd: false });   // unknown part numbers become new items when the purchase is saved
  if (data) Object.entries(data).forEach(([k, v]) => { const el = tr.querySelector('.' + k); if (el) el.value = v; });
  calc();
}
function calc() {
  let sub = 0, gst = 0;
  document.querySelectorAll('#lines tbody tr').forEach(tr => {
    const q = parseFloat(tr.querySelector('.qty').value) || 0;
    const r = parseFloat(tr.querySelector('.rate').value) || 0;
    const g = parseFloat(tr.querySelector('.gst').value) || 0;
    const amt = q * r;
    tr.querySelector('.amt').textContent = money(amt);
    sub += amt; gst += amt * g / 100;
  });
  const other = parseFloat(document.querySelector('[name=other_charges]').value) || 0;
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_gst').textContent = money(gst);
  document.getElementById('t_total').textContent = money(sub + gst + other);
}
addRow(); addRow();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
