<?php
require_once __DIR__ . '/../../includes/sales_docs.php';
$id = (int) ($_GET['id'] ?? 0);
$existing = $id ? one("SELECT * FROM quotations WHERE id = ?", [$id]) : null;
$KIND = sales_doc_kind($existing['doc_kind'] ?? ($_GET['kind'] ?? 'quote'));   // quotation / proforma invoice / delivery challan
$KL = sales_doc_label($KIND);
$PAGE_TITLE = $KL;
$NAV = SALES_DOC_KINDS[$KIND][4];
require_once __DIR__ . '/../../includes/header.php';

need($id ? 'quotes.edit' : 'quotes.create');
if (is_route_user()) {   // V062: a route user's prices are MRP − the admin's % — taken on My Route (or the app), never typed here
    if ($existing && (int) $existing['created_by'] === (int) $U['id'] && $existing['customer_id']) redirect('admin/route/my.php?c=' . (int) $existing['customer_id'] . '&q=' . $id . '#quote');
    redirect('admin/route/my.php');
}
if ($id && !$existing) { flash($KL . ' not found', 'danger'); redirect('admin/quotations/index.php?kind=' . $KIND); }
if ($existing && $KIND === 'challan' && $existing['status'] !== 'pending') {   // billed / cancelled: its stock is settled
    flash('This delivery challan is ' . sales_doc_status($KIND, $existing['status']) . ' — it cannot be changed.', 'warning');
    redirect('admin/quotations/view.php?id=' . $id);
}
$exItems = $id ? all("SELECT * FROM quotation_items WHERE quotation_id = ?", [$id]) : [];
$customers = all("SELECT id, name, customer_type, phone, whatsapp, state_code FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY " . customer_last_activity_sql() . " DESC, name");   // recently active first
$companyStateCode = setting('company_state_code', '33');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = [];
    foreach ((array) post('desc', []) as $i => $desc) {
        $desc = trim($desc); $qty = num(post('qty')[$i] ?? 0);
        if ($desc === '' || $qty <= 0) continue;
        $lines[] = [
            'item_id' => (int) (post('item_id')[$i] ?? 0) ?: null,
            'pn' => trim(post('pn')[$i] ?? ''), 'desc' => $desc, 'hsn' => trim(post('hsn')[$i] ?? ''),
            'qty' => $qty, 'rate' => num(post('rate')[$i] ?? 0), 'disc' => num(post('disc')[$i] ?? 0), 'gst' => num(post('gst')[$i] ?? 0),
        ];
    }
    if (!$lines) { flash('Add at least one line.', 'danger'); }
    elseif (!$id && ($lim = edition_limit_msg('quotations'))) { flash($lim, 'danger'); }   // Demo: only the first 2 quotations
    else {
        $custId = (int) post('customer_id') ?: null;
        $custName = trim(post('customer_name'));
        $custPhone = trim(post('customer_phone'));
        if ($custId) { $c = one("SELECT * FROM customers WHERE id=?", [$custId]); $custName = $c['name']; $custPhone = $c['whatsapp'] ?: $c['phone']; }
        $isInter = post('is_interstate') ? 1 : 0;
        $sub = $disc = $gst = 0;
        foreach ($lines as &$l) {
            $gross = $l['qty'] * $l['rate']; $ta = max(0, $gross - $l['disc']);
            $t = $ta * $l['gst'] / 100;
            $l['_amt'] = $ta + $t; $sub += $gross; $disc += $l['disc']; $gst += $t;
        }
        unset($l);
        $extra = num(post('extra_discount'));
        $total = round($sub - $disc - $extra + $gst, 2);

        $pdo = db(); $pdo->beginTransaction();
        try {
            $data = [
                'customer_id' => $custId, 'customer_name' => $custName ?: 'Customer', 'customer_phone' => $custPhone ?: null,
                'quote_date' => post('quote_date') ?: today(), 'valid_until' => post('valid_until') ?: null,
                'is_interstate' => $isInter, 'subtotal' => round($sub, 2), 'discount' => round($disc + $extra, 2),
                'gst_amount' => round($gst, 2), 'total' => $total, 'notes' => trim(post('notes')) ?: null,
            ];
            if (sales_docs_ready()) $data['vehicle_no'] = $KIND === 'challan' ? (serials_imei() ? ($existing['vehicle_no'] ?? null) : (strtoupper(trim(post('vehicle_no'))) ?: null)) : null;   // mobile phone shop: no vehicle field
            if ($KIND === 'challan') $data['valid_until'] = null;
            if ($id) {
                if ($KIND === 'challan') challan_stock($id, -1, 'Delivery challan edited:');   // old lines back in, new lines out below
                update('quotations', $data, 'id = :id', ['id' => $id]);
                q("DELETE FROM quotation_items WHERE quotation_id = ?", [$id]);
                $qid = $id;
            } else {
                $data['quote_no'] = next_sales_doc_no($KIND);
                if (sales_docs_ready()) $data['doc_kind'] = $KIND;
                $data['created_by'] = $U['id'];
                $qid = insert('quotations', $data);
            }
            foreach ($lines as $l) {
                insert('quotation_items', [
                    'quotation_id' => $qid, 'item_id' => $l['item_id'], 'part_number' => $l['pn'] ?: null,
                    'description' => $l['desc'], 'hsn_code' => $l['hsn'] ?: null, 'qty' => $l['qty'],
                    'rate' => $l['rate'], 'discount' => $l['disc'], 'gst_rate' => $l['gst'], 'amount' => round($l['_amt'], 2),
                ]);
            }
            if ($KIND === 'challan') challan_stock($qid, 1, 'Delivery challan');   // goods leave the shop now
            $pdo->commit();
            flash($KL . ' saved.' . ($KIND === 'challan' ? ' The goods are out of stock.' : ''));
            redirect('admin/quotations/view.php?id=' . $qid);
        } catch (Throwable $ex) { $pdo->rollBack(); flash('Error: ' . $ex->getMessage(), 'danger'); }
    }
}
$jsRows = [];
foreach ($exItems as $it) $jsRows[] = ['pn' => $it['part_number'], 'desc' => $it['description'], 'hsn' => $it['hsn_code'], 'qty' => rtrim(rtrim($it['qty'], '0'), '.'), 'rate' => $it['rate'], 'disc' => $it['discount'], 'gst' => rtrim(rtrim($it['gst_rate'], '0'), '.'), 'iid' => $it['item_id']];
?>
<h4 class="mb-3"><?= $id ? 'Edit' : 'New' ?> <?= e($KL) ?></h4>
<?php if ($KIND === 'challan'): ?><div class="alert alert-info py-2 small"><i class="bi bi-truck-flatbed"></i> A delivery challan sends goods without a bill: they go out of stock when you save it. Convert it to a bill later (stock is not taken out twice), or cancel it to bring the goods back.</div><?php endif; ?>
<form method="post" class="card" action="?<?= e(http_build_query(array_filter(['id' => $id ?: null, 'kind' => $id ? null : $KIND]))) ?>"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3 mb-3">
    <div class="col-md-3"><label class="form-label">Customer</label>
      <select class="form-select js-search" name="customer_id" id="custSelect">
        <option value="">New / one-time</option>
        <?php $dueOf = party_due_options('customer'); foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?> data-state="<?= e($c['state_code']) ?>" data-type="<?= e($c['customer_type']) ?>" <?= ($existing['customer_id'] ?? 0) == $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['customer_type'] === 'dealer' ? ' [Dealer]' : '' ?></option><?php endforeach; ?>
      </select>
      <div class="small mt-1">Price list: <span id="priceTypeBadge"></span> <span id="repriceNote" class="text-muted"></span></div></div>
    <div class="col-md-3 newcust"><label class="form-label">Name</label><input class="form-control" name="customer_name" value="<?= e($existing['customer_name'] ?? '') ?>"></div>
    <div class="col-md-2 newcust"><label class="form-label">Phone</label><input class="form-control" name="customer_phone" value="<?= e($existing['customer_phone'] ?? '') ?>"></div>
    <div class="col-md-2"><label class="form-label">Date</label><input type="date" class="form-control" name="quote_date" value="<?= e($existing['quote_date'] ?? today()) ?>"></div>
    <?php if ($KIND === 'challan'): if (!serials_imei()): ?>
    <div class="col-md-2"><label class="form-label">Vehicle No.</label><input class="form-control text-uppercase" name="vehicle_no" maxlength="20" value="<?= e($existing['vehicle_no'] ?? '') ?>" placeholder="TN 00 AB 1234"></div>
    <?php endif; else: ?>
    <div class="col-md-2"><label class="form-label">Valid Until</label><input type="date" class="form-control" name="valid_until" value="<?= e($existing['valid_until'] ?? date('Y-m-d', strtotime('+15 days'))) ?>"></div>
    <?php endif; ?>
    <div class="col-12 newcust"><div class="form-check"><input type="checkbox" class="form-check-input" id="newDealer">
      <label class="form-check-label" for="newDealer">Quote at dealer price</label></div></div>
    <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" name="is_interstate" id="inter" <?= ($existing['is_interstate'] ?? 0) ? 'checked' : '' ?>>
      <label class="form-check-label" for="inter">Inter-state (IGST)</label></div></div>
  </div>

  <div class="table-responsive"><table class="table table-sm line-table" id="lines"><thead><tr>
    <th style="width:16%">Part No.</th><th style="min-width:200px">Description</th><th style="width:7%">Qty</th>
    <th style="width:11%">Rate</th><th style="width:9%">Disc ₹</th><th style="width:6%">GST%</th><th class="num">Amount</th><th class="no-sort text-nowrap">Action</th>
  </tr></thead><tbody></tbody></table></div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-5"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"><?= e($existing['notes'] ?? '') ?></textarea></div>
    <div class="col-md-4 offset-md-3"><table class="table table-sm">
      <tr><td>Subtotal</td><td class="num" id="t_sub">0.00</td></tr>
      <tr><td>Discounts</td><td class="num" id="t_disc">0.00</td></tr>
      <tr><td>Extra Discount ₹</td><td class="num"><input class="form-control form-control-sm num" name="extra_discount" value="0" oninput="calc()"></td></tr>
      <tr><td>GST</td><td class="num" id="t_gst">0.00</td></tr>
      <tr class="fw-bold"><td>Total</td><td class="num" id="t_total">0.00</td></tr>
    </table></div>
  </div>
  <hr><button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save <?= e($KL) ?></button>
  <a href="<?= url('admin/quotations/index.php?kind=' . $KIND) ?>" class="btn btn-light">Cancel</a>
</div></form>

<template id="rowTpl"><tr>
  <td><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off"><input type="hidden" class="iid" name="item_id[]"></td>
  <td><input class="form-control form-control-sm desc" name="desc[]">
    <input type="hidden" class="hsn" name="hsn[]"><small class="hsn-note text-muted"></small></td>
  <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
  <td><input class="form-control form-control-sm rate num" name="rate[]" value="0" oninput="calc()"></td>
  <td><input class="form-control form-control-sm disc num" name="disc[]" value="0" oninput="calc()"></td>
  <td><input class="form-control form-control-sm gst num" name="gst[]" value="<?= qty_fmt(biz_default_gst()) ?>" oninput="calc()"></td>
  <td class="num amt">0.00</td>
  <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove();calc()"><i class="bi bi-x"></i></button></td>
</tr></template>

<script>
const companyState = <?= json_encode($companyStateCode) ?>;
function addRow(data) {
  document.querySelector('#lines tbody').appendChild(document.getElementById('rowTpl').content.cloneNode(true));
  const tr = document.querySelector('#lines tbody tr:last-child');
  const pn = tr.querySelector('.pn');
  attachItemSearch(pn, r => {
    pn.value = r.part_number; tr.querySelector('.iid').value = r.id; tr.querySelector('.desc').value = r.name;
    tr.querySelector('.hsn').value = r.hsn_code || ''; setAutoRate(tr, r, priceType());
    tr.querySelector('.gst').value = parseFloat(r.gst_rate); calc();
  });
  if (data) Object.entries(data).forEach(([k, v]) => { const el = tr.querySelector('.' + k); if (el) el.value = v; });
  calc();
}
function calc() {
  const inter = document.getElementById('inter').checked;
  let sub = 0, disc = 0, gst = 0;
  document.querySelectorAll('#lines tbody tr').forEach(tr => {
    const q = parseFloat(tr.querySelector('.qty').value) || 0, r = parseFloat(tr.querySelector('.rate').value) || 0;
    const d = parseFloat(tr.querySelector('.disc').value) || 0, g = parseFloat(tr.querySelector('.gst').value) || 0;
    const ta = Math.max(0, q * r - d), t = ta * g / 100;
    tr.querySelector('.amt').textContent = money(ta + t);
    hsnNote(tr);
    sub += q * r; disc += d; gst += t;
  });
  const extra = parseFloat(document.querySelector('[name=extra_discount]').value) || 0;
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_disc').textContent = money(disc);
  document.getElementById('t_gst').textContent = money(gst);
  document.getElementById('t_total').textContent = money(sub - disc - extra + gst);
}
const custSelect = document.getElementById('custSelect');
function toggleNewCust() { const n = !custSelect.value; document.querySelectorAll('.newcust').forEach(el => el.style.display = n ? '' : 'none');
  const o = custSelect.selectedOptions[0]; if (!n && o && o.dataset.state && companyState) { document.getElementById('inter').checked = o.dataset.state !== companyState; calc(); } }
function priceType() {
  const o = custSelect.selectedOptions[0];
  return custSelect.value ? (o && o.dataset.type === 'dealer' ? 'dealer' : 'retail') : (document.getElementById('newDealer').checked ? 'dealer' : 'retail');
}
let lastPriceType = null;
function applyPriceType() {
  const t = priceType();
  document.getElementById('priceTypeBadge').innerHTML = t === 'dealer'
    ? '<span class="badge badge-soft-dealer">Dealer</span>' : '<span class="badge badge-soft-secondary">Retail</span>';
  if (lastPriceType !== null && t !== lastPriceType) {
    const n = repriceLines(document.querySelector('#lines tbody'), t);
    document.getElementById('repriceNote').textContent = n ? '· ' + n + ' line rate(s) updated to ' + t + ' price' : '';
    calc();
  }
  lastPriceType = t;
}
document.getElementById('newDealer').addEventListener('change', applyPriceType);
custSelect.addEventListener('change', () => { toggleNewCust(); applyPriceType(); }); toggleNewCust(); applyPriceType();
const seed = <?= json_encode($jsRows) ?>;
if (seed.length) seed.forEach(addRow); else addRow();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
