<?php
$PAGE_TITLE = 'New Bill';
$NAV = 'invoices';
require_once __DIR__ . '/../../includes/header.php';

$customers = all("SELECT id, name, customer_type, day_bill, phone, whatsapp, gstin, state_code, vehicle_no FROM customers WHERE active = 1 ORDER BY name");
$preCust = (int) get('customer_id');
$companyStateCode = setting('company_state_code', '33');
require_once __DIR__ . '/../../includes/day_bill.php';
$directId = direct_customer_id();
if ($n = close_stale_day_bills(today(), (int) $U['id'])) flash("Closed $n earlier day bill" . ($n > 1 ? 's' : '') . ' for direct customers.', 'info');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = [];
    foreach ((array) post('desc', []) as $i => $desc) {
        $desc = trim($desc);
        $qty  = num(post('qty')[$i] ?? 0);
        if ($desc === '' || $qty <= 0) continue;
        $lines[] = [
            'item_id' => (int) (post('item_id')[$i] ?? 0) ?: null,
            'pn'   => trim(post('pn')[$i] ?? ''),
            'desc' => $desc,
            'hsn'  => trim(post('hsn')[$i] ?? ''),
            'qty'  => $qty,
            'rate' => num(post('rate')[$i] ?? 0),
            'disc' => num(post('disc')[$i] ?? 0),
            'gst'  => num(post('gst')[$i] ?? 0),
            // "Save as new price": '' / 'retail' / 'dealer' — the typed rate becomes the product's price
            'set_price' => in_array(post('set_price')[$i] ?? '', ['retail', 'dealer'], true) ? post('set_price')[$i] : '',
        ];
    }
    $errors = [];
    if (!$lines) $errors[] = 'Add at least one line item.';

    // resolve customer
    $custId = (int) post('customer_id') ?: null;
    $custName = trim(post('customer_name'));
    $custPhone = trim(post('customer_phone'));
    if (!$custId && $custName !== '' && post('save_customer')) {
        $custId = insert('customers', [
            'name' => $custName, 'phone' => $custPhone ?: null, 'whatsapp' => $custPhone ?: null,
            'gstin' => trim(post('customer_gstin')) ?: null, 'vehicle_no' => strtoupper(trim(post('vehicle_no'))) ?: null,
            'customer_type' => post('new_dealer') ? 'dealer' : 'retail',
            'legal_name' => trim(post('customer_legal_name')) ?: null,
        ]);
    }
    if ($custId) {
        $c = one("SELECT * FROM customers WHERE id = ?", [$custId]);
        $custName = $c['name']; $custPhone = $c['whatsapp'] ?: $c['phone'];
    }

    $isInter = post('is_interstate') ? 1 : 0;
    $type = post('invoice_type') === 'non_gst' ? 'non_gst' : 'gst';
    $incl = post('prices_include_gst') && $type === 'gst' ? 1 : 0;
    if (is_direct_sale($custId, $type)) $isInter = 0;   // day-bill receipts: over-the-counter B2C sale, always CGST + SGST   // rates typed including GST (cash bills have no GST)

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            // product prices to update from this bill (rate as typed, before the incl-GST conversion below)
            $priceUpdates = [];
            foreach ($lines as $l) {
                if ($l['set_price'] && $l['item_id'] && can('bills.price_save')) $priceUpdates[] = [(int) $l['item_id'], $l['set_price'], $l['rate']];
            }
            $subtotal = $discountTotal = $taxable = $cgst = $sgst = $igst = 0;
            foreach ($lines as &$l) {
                $rate = $type === 'gst' ? $l['gst'] : 0;
                if ($incl) {
                    // Rate & discount include GST: the line amount is final, GST is taken out of it.
                    // Stored rate / discount / taxable are before GST, so the tax invoice prints as usual.
                    $amt = round(max(0, $l['qty'] * $l['rate'] - $l['disc']), 2);
                    $ta = round($amt / (1 + $rate / 100), 2);
                    $tax = $amt - $ta;
                    $l['rate'] = without_gst($l['rate'], $rate);
                    $l['disc'] = round($l['disc'] / (1 + $rate / 100), 2);
                    $gross = $ta + $l['disc'];
                } else {
                    $gross = $l['qty'] * $l['rate'];
                    $ta = max(0, $gross - $l['disc']);
                    $tax = $ta * $rate / 100;
                }
                $l['_taxable'] = $ta; $l['_tax'] = $tax;
                $l['_cgst'] = $isInter ? 0 : $tax / 2;
                $l['_sgst'] = $isInter ? 0 : $tax / 2;
                $l['_igst'] = $isInter ? $tax : 0;
                $l['_amount'] = $ta + $tax;
                $subtotal += $gross; $discountTotal += $l['disc']; $taxable += $ta;
                $cgst += $l['_cgst']; $sgst += $l['_sgst']; $igst += $l['_igst'];
            }
            unset($l);
            $extraDisc = num(post('extra_discount'));
            if ($incl && $taxable > 0) {
                // extra discount was typed including GST: take it off taxable value and GST in proportion
                $share = min(1, $extraDisc / ($taxable + $cgst + $sgst + $igst));
                $cgst *= 1 - $share; $sgst *= 1 - $share; $igst *= 1 - $share;
                $extraDisc = round($taxable * $share, 2);
            }
            $taxable -= $extraDisc; // treat extra discount as reducing taxable base roughly
            // from the rounded figures that get printed, so taxable + GST + round off = total exactly
            $rawTotal = round($taxable, 2) + round($cgst, 2) + round($sgst, 2) + round($igst, 2);
            $roundedTotal = round($rawTotal);
            $roundOff = round($roundedTotal - $rawTotal, 2);

            // DIRECT CUSTOMERS: a receipt (26A, 26B …) of the day bill; everyone else: the next GST bill number
            $dayBill = is_direct_sale($custId, $type) ? open_day_bill(post('invoice_date') ?: today(), (int) $U['id']) : null;
            $invNo = $dayBill ? next_receipt_no($dayBill)
                : ($type === 'gst'
                    ? next_invoice_no(setting('invoice_prefix', 'VEN'), post('invoice_date') ?: today())
                    : next_doc_no('invoices', 'invoice_no', setting('invoice_prefix', 'VEN') . '/C'));
            $paid = min(num(post('paid_amount')), $roundedTotal);

            $invId = insert('invoices', [
                'invoice_no' => $invNo, 'invoice_type' => $type, 'day_bill_id' => $dayBill['id'] ?? null,
                'customer_id' => $custId, 'customer_name' => $custName ?: 'Walk-in', 'customer_phone' => $custPhone ?: null,
                'invoice_date' => post('invoice_date') ?: today(),
                'order_date'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('order_date')) && strtotime(post('order_date')) ? post('order_date') : null,
                'is_interstate' => $isInter, 'prices_include_gst' => $incl,
                'subtotal' => round($subtotal, 2), 'discount' => round($discountTotal + $extraDisc, 2),
                'taxable_value' => round($taxable, 2),
                'cgst' => round($cgst, 2), 'sgst' => round($sgst, 2), 'igst' => round($igst, 2),
                'round_off' => $roundOff, 'total' => $roundedTotal,
                'paid_amount' => $paid, 'payment_mode' => post('payment_mode') ?: 'Cash',
                'status' => $paid <= 0 ? 'unpaid' : ($paid + 0.01 >= $roundedTotal ? 'paid' : 'partial'),
                'notes' => trim(post('notes')) ?: null,
                'customer_note' => $custId && (int) $custId === $directId ? (mb_substr(trim(preg_replace('/\s+/', ' ', (string) post('customer_note'))), 0, 200) ?: null) : null,
                'created_by' => $U['id'],
            ]);

            foreach ($lines as $l) {
                insert('invoice_items', [
                    'invoice_id' => $invId, 'item_id' => $l['item_id'], 'part_number' => $l['pn'] ?: null,
                    'description' => $l['desc'], 'hsn_code' => $l['hsn'] ?: null,
                    'qty' => $l['qty'], 'rate' => $l['rate'], 'discount' => $l['disc'], 'gst_rate' => $type === 'gst' ? $l['gst'] : 0,
                    'taxable_amount' => round($l['_taxable'], 2),
                    'cgst' => round($l['_cgst'], 2), 'sgst' => round($l['_sgst'], 2), 'igst' => round($l['_igst'], 2),
                    'amount' => round($l['_amount'], 2),
                ]);
                if ($l['item_id']) {
                    move_stock((int) $l['item_id'], -$l['qty'], 'sale', 'invoice', $invId, 'Bill ' . $invNo);
                }
            }

            if ($paid > 0 && $custId) {
                // reflected via invoices.paid_amount; no separate row needed
            }

            // optional service reminder
            if (post('rem_type') && $custId) {
                $months = max(1, (int) post('rem_months') ?: 3);
                insert('service_reminders', [
                    'customer_id' => $custId, 'invoice_id' => $invId,
                    'service_type' => post('rem_type'),
                    'vehicle_no' => strtoupper(trim(post('vehicle_no'))) ?: ($c['vehicle_no'] ?? null),
                    'last_service_date' => post('invoice_date') ?: today(),
                    'due_date' => date('Y-m-d', strtotime("+$months months", strtotime(post('invoice_date') ?: today()))),
                    'note' => 'Auto-created from bill ' . $invNo,
                    'created_by' => $U['id'],
                ]);
            }

            $changedPrices = [];
            foreach ($priceUpdates as [$pid, $ptype, $typed]) {
                if ($ch = save_item_price_from_bill($pid, $ptype, $typed, (bool) $incl, (int) $invId)) $changedPrices[] = $ch;
            }

            $pdo->commit();
            if ($changedPrices) {
                flash('<i class="bi bi-tag-fill"></i> New price saved: ' . implode(', ', array_map(
                    fn($c) => '<strong>' . e($c[0]) . '</strong> ' . ($c[1] === 'dealer' ? 'Dealer' : 'Retail') . ' ' . inr($c[2]) . ' incl. GST', $changedPrices)), 'info');
            }
            $quick = post('after') === 'quick';   // sent from the Quick Bill screen: go back there, ready for the next bill
            if ($dayBill) {
                if ($quick) redirect('admin/invoices/quick.php?saved=' . $invId);
                flash('Receipt ' . $invNo . ' saved — it joins the day bill ' . $dayBill['invoice_no'] . ' (GST bill for direct customers, made when the day is closed).');
                redirect('admin/invoices/view.php?id=' . $invId . '&receipt=1');
            }
            flash('Bill ' . $invNo . ' created.');
            try {
                require_once __DIR__ . '/../../includes/invoice_pdf.php';
                save_invoice_pdf((int) $invId);
            } catch (Throwable $pe) {
                flash('Bill saved, but its PDF could not be saved: ' . $pe->getMessage(), 'warning');
            }
            redirect($quick ? 'admin/invoices/quick.php?saved=' . $invId : 'admin/invoices/view.php?id=' . $invId);
        } catch (Throwable $ex) {
            $pdo->rollBack();
            flash('Error: ' . $ex->getMessage(), 'danger');
            if (post('after') === 'quick') redirect('admin/invoices/quick.php');   // the quick screen keeps its cart as a draft
        }
    } else {
        foreach ($errors as $er) flash($er, 'danger');
        if (post('after') === 'quick') redirect('admin/invoices/quick.php');
    }
}
?>
<h4 class="mb-3">New Bill</h4>
<form method="post" class="card" id="billForm"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3 mb-2">
    <div class="col-md-3"><label class="form-label">Bill Type</label>
      <select class="form-select" name="invoice_type" id="invType">
        <option value="gst">GST Invoice</option>
        <option value="non_gst">Cash Bill (no GST)</option>
      </select></div>
    <div class="col-md-2"><label class="form-label">Date</label><input type="date" class="form-control" name="invoice_date" value="<?= today() ?>"></div>
    <div class="col-md-2"><label class="form-label" title="Customer order date">Order Date</label><input type="date" class="form-control" name="order_date" value="" data-optional>
      <div class="form-text">Customer's order · optional</div></div>
    <div class="col-md-5">
      <div class="form-check form-switch mt-2 gstopt"><input type="checkbox" class="form-check-input" name="prices_include_gst" id="inclGst" role="switch">
        <label class="form-check-label fw-semibold" for="inclGst">Rates include GST</label>
        <small class="text-muted" id="inclHint"></small></div>
      <div class="form-check"><input type="checkbox" class="form-check-input" name="is_interstate" id="inter">
        <label class="form-check-label" for="inter">Inter-state sale (charge IGST instead of CGST+SGST)</label></div>
    </div>
  </div>

  <div class="row g-3 mb-3 align-items-end">
    <div class="col-md-4"><label class="form-label">Customer</label>
      <select class="form-select js-search" name="customer_id" id="custSelect">
        <option value="">Walk-in / New</option>
        <?php foreach ($customers as $c): ?>
          <option value="<?= $c['id'] ?>" data-phone="<?= e($c['whatsapp'] ?: $c['phone']) ?>" data-state="<?= e($c['state_code']) ?>" data-vehicle="<?= e($c['vehicle_no']) ?>" data-type="<?= e($c['customer_type']) ?>" data-daybill="<?= $c['day_bill'] && trim((string) $c['gstin']) === '' ? 1 : 0 ?>" <?= $preCust === (int) $c['id'] ? 'selected' : '' ?>>
            <?= e($c['name']) ?><?= $c['customer_type'] === 'dealer' ? ' [Dealer]' : '' ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <div class="small mt-1">Price list: <span id="priceTypeBadge"></span> <span id="repriceNote" class="text-muted"></span></div>
      <?php
        $openDb = one("SELECT * FROM day_bills WHERE bill_date = ? AND status = 'open' ORDER BY id DESC LIMIT 1", [today()]);
        $nextRcpt = $openDb ? $openDb['invoice_no'] . receipt_suffix((int) $openDb['next_seq'])
                            : next_invoice_no(setting('invoice_prefix', 'VEN'), today()) . 'A';   // first receipt of a new day bill
      ?>
      <div class="small mt-1 d-none" id="directNote"><span class="badge badge-soft-warning">Direct sale</span>
        Saved as receipt <strong><?= e($nextRcpt) ?></strong>; merged into one GST bill when the day is closed
        (<a href="<?= url('admin/invoices/day_bills.php') ?>" target="_blank">Day Bills</a>).</div>
    </div>
    <div class="col-md-4 d-none" id="custNoteWrap"><label class="form-label">Customer Note <span class="fw-normal text-muted">(printed under DIRECT CUSTOMERS)</span></label>
      <input class="form-control" name="customer_note" id="custNote" maxlength="200" placeholder="e.g. Ramesh · 98xxxxxxxx · TN45 AB 1234"></div>
    <div class="col-md-3 newcust"><label class="form-label">Name</label><input class="form-control" name="customer_name" id="custName"></div>
    <div class="col-md-2 newcust"><label class="form-label">Phone</label><input class="form-control" name="customer_phone" id="custPhone"></div>
    <div class="col-md-3 newcust"><label class="form-label">GSTIN</label><input class="form-control" name="customer_gstin"></div>
    <div class="col-md-2"><label class="form-label">Vehicle No.</label><input class="form-control text-uppercase" name="vehicle_no" id="vehNo"></div>
    <div class="col-md-3 newcust"><div class="form-check"><input type="checkbox" class="form-check-input" name="save_customer" id="saveCust" checked>
      <label class="form-check-label" for="saveCust">Save as customer</label></div>
      <div class="form-check"><input type="checkbox" class="form-check-input" name="new_dealer" id="newDealer">
      <label class="form-check-label" for="newDealer">Dealer (use dealer price)</label></div></div>
    <div class="col-md-4 newcust d-none" id="newLegalWrap"><label class="form-label required">Legal Name <span class="fw-normal text-muted">(as per GST)</span></label>
      <input class="form-control" name="customer_legal_name" id="newLegal" maxlength="200"></div>
  </div>

  <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="width:16%">Part No.</th><th>Description</th><th style="width:8%">HSN</th>
        <th style="width:7%">Qty</th><th style="width:11%" class="ratehead">Rate</th><th style="width:9%">Disc ₹</th>
        <th style="width:6%" class="gstcol">GST%</th><th class="num">Amount</th><th></th>
      </tr></thead>
      <tbody></tbody>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>

  <div class="row g-3 mt-2">
    <div class="col-md-5">
      <label class="form-label">Notes (on bill)</label>
      <textarea class="form-control" name="notes" rows="2"></textarea>
      <div class="border rounded p-2 mt-2 bg-light">
        <label class="form-label">Set Service Reminder (WhatsApp later)</label>
        <div class="row g-2">
          <div class="col-6"><select class="form-select form-select-sm" name="rem_type">
            <option value="">— none —</option>
            <option value="oil">Engine Oil change</option>
            <option value="battery">Battery check</option>
            <option value="tyre">Tyre rotation</option>
            <option value="general">General service</option>
          </select></div>
          <div class="col-6"><div class="input-group input-group-sm"><input class="form-control" name="rem_months" value="3"><span class="input-group-text">months</span></div></div>
        </div>
      </div>
    </div>
    <div class="col-md-4 offset-md-3">
      <table class="table table-sm">
        <tr><td>Subtotal</td><td class="num" id="t_sub">0.00</td></tr>
        <tr><td>Line Discounts</td><td class="num" id="t_ldisc">0.00</td></tr>
        <tr><td>Extra Discount ₹</td><td class="num"><input class="form-control form-control-sm num" name="extra_discount" value="0" oninput="calc()"></td></tr>
        <tr><td>Taxable Value</td><td class="num" id="t_taxable">0.00</td></tr>
        <tr class="gstrow"><td>CGST</td><td class="num" id="t_cgst">0.00</td></tr>
        <tr class="gstrow"><td>SGST</td><td class="num" id="t_sgst">0.00</td></tr>
        <tr class="gstrow"><td>IGST</td><td class="num" id="t_igst">0.00</td></tr>
        <tr><td>Round Off</td><td class="num" id="t_round">0.00</td></tr>
        <tr class="fw-bold fs-6"><td>Total</td><td class="num" id="t_total">0.00</td></tr>
        <tr><td>Paid Now ₹</td><td class="num"><input class="form-control form-control-sm num" name="paid_amount" id="paidNow" value="0"></td></tr>
        <tr><td>Mode</td><td><select class="form-select form-select-sm" name="payment_mode">
          <option>Cash</option><option>UPI</option><option>Card</option><option>Bank Transfer</option><option>Credit</option></select></td></tr>
      </table>
      <button type="button" class="btn btn-sm btn-outline-success w-100 mb-2" onclick="document.getElementById('paidNow').value=document.getElementById('t_total').textContent.replace(/,/g,'')">Mark Fully Paid</button>
    </div>
  </div>
  <hr>
  <button class="btn btn-primary btn-lg"><i class="bi bi-check-lg"></i> Save Bill</button>
  <a href="<?= url('admin/invoices/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>

<template id="rowTpl">
  <tr>
    <td><input class="form-control form-control-sm pn" name="pn[]" autocomplete="off"><input type="hidden" class="iid" name="item_id[]" value=""></td>
    <td><input class="form-control form-control-sm desc" name="desc[]" required></td>
    <td><input class="form-control form-control-sm hsn" name="hsn[]"></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1" oninput="calc()"></td>
    <td><input class="form-control form-control-sm rate num" name="rate[]" value="0" oninput="calc()">
      <input type="hidden" class="sp" name="set_price[]" value="">
      <button type="button" class="bill-sp d-none" title="Save this rate as the product's new price"><i class="bi bi-tag"></i> <span>Save price</span></button></td>
    <td><input class="form-control form-control-sm disc num" name="disc[]" value="0" oninput="calc()"></td>
    <td class="gstcol"><input class="form-control form-control-sm gst num" name="gst[]" value="18" oninput="calc()"></td>
    <td class="num amt">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove();calc()"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
const companyState = <?= json_encode($companyStateCode) ?>;
function addRow(data) {
  document.querySelector('#lines tbody').appendChild(document.getElementById('rowTpl').content.cloneNode(true));
  const tr = document.querySelector('#lines tbody tr:last-child');
  const pn = tr.querySelector('.pn');
  attachItemSearch(pn, r => {
    pn.value = r.part_number;
    tr.querySelector('.iid').value = r.id;
    tr.querySelector('.desc').value = r.name;
    tr.querySelector('.hsn').value = r.hsn_code || '';
    setAutoRate(tr, r, priceType(), inclOn());
    tr.querySelector('.gst').value = parseFloat(r.gst_rate);
    calc();
  });
  pn.addEventListener('input', () => { tr.querySelector('.iid').value = ''; tr._item = null; tr.dataset.sp = ''; calc(); });
  tr.querySelector('.bill-sp').addEventListener('click', () => { tr.dataset.sp = tr.dataset.sp === '1' ? '' : '1'; calc(); });
  if (data) Object.entries(data).forEach(([k, v]) => { const el = tr.querySelector('.' + k); if (el) el.value = v; });
  calc();
}
// "Rates include GST": typed rate / discount are final prices and GST is taken out of them.
// Same maths as the server (invoices/edit.php POST), which stores the before-GST values.
const inclEl = document.getElementById('inclGst');
const inclOn = () => inclEl.checked && document.getElementById('invType').value === 'gst';
function calc() {
  const gstOn = document.getElementById('invType').value === 'gst';
  const inter = document.getElementById('inter').checked;
  const incl = inclOn();
  document.querySelectorAll('.gstcol,.gstrow,.gstopt').forEach(el => el.style.display = gstOn ? '' : 'none');
  document.querySelectorAll('.ratehead').forEach(el => el.textContent = incl ? 'Rate (incl. GST)' : (gstOn ? 'Rate (+GST)' : 'Rate'));
  document.getElementById('inclHint').textContent = incl ? '— typed rate is the final price' : '— GST is added on top of the rate';
  let sub = 0, ldisc = 0, taxable = 0, tax = 0;
  document.querySelectorAll('#lines tbody tr').forEach(tr => {
    const q = parseFloat(tr.querySelector('.qty').value) || 0;
    const r = parseFloat(tr.querySelector('.rate').value) || 0;
    // "Save price": rate typed differs from the product's saved price for this customer's price list
    const spBtn = tr.querySelector('.bill-sp'), spIn = tr.querySelector('.sp');
    if (spBtn) {
      const pt = priceType();
      const diff = !!(CAN['bills.price_save'] && tr._item && tr.querySelector('.iid').value && r > 0 && Math.abs(r - priceFor(tr._item, pt, incl)) >= 0.005);
      if (!diff) tr.dataset.sp = '';
      const on = diff && tr.dataset.sp === '1';
      spBtn.classList.toggle('d-none', !diff);
      spBtn.classList.toggle('on', on);
      spBtn.querySelector('i').className = on ? 'bi bi-tag-fill' : 'bi bi-tag';
      spBtn.querySelector('span').textContent = on ? 'New ' + (pt === 'dealer' ? 'dealer' : 'retail') + ' price ✓' : 'Save price';
      spBtn.title = on ? 'Will be saved as the product’s new ' + pt + ' price when the bill is saved — click to undo' : 'Save this rate as the product’s new ' + pt + ' price';
      spIn.value = on ? pt : '';
    }
    const d = parseFloat(tr.querySelector('.disc').value) || 0;
    const g = gstOn ? (parseFloat(tr.querySelector('.gst').value) || 0) : 0;
    let ta, t, dEx;
    if (incl) {
      const amt = round2(Math.max(0, q * r - d));
      ta = round2(amt / (1 + g / 100)); t = amt - ta; dEx = round2(d / (1 + g / 100));
    } else {
      ta = Math.max(0, q * r - d); t = ta * g / 100; dEx = d;
    }
    tr.querySelector('.amt').textContent = money(ta + t);
    sub += ta + dEx; ldisc += dEx; taxable += ta; tax += t;
  });
  let extra = parseFloat(document.querySelector('[name=extra_discount]').value) || 0;
  if (incl && taxable > 0) {              // extra discount typed including GST: off taxable value and GST in proportion
    const share = Math.min(1, extra / (taxable + tax));
    tax *= 1 - share; extra = round2(taxable * share);
  }
  taxable -= extra;
  const cgst = inter ? 0 : tax / 2, sgst = inter ? 0 : tax / 2, igst = inter ? tax : 0;
  const raw = taxable + tax;
  const total = Math.round(raw);
  document.getElementById('t_sub').textContent = money(sub);
  document.getElementById('t_ldisc').textContent = money(ldisc);
  document.getElementById('t_taxable').textContent = money(taxable);
  document.getElementById('t_cgst').textContent = money(cgst);
  document.getElementById('t_sgst').textContent = money(sgst);
  document.getElementById('t_igst').textContent = money(igst);
  document.getElementById('t_round').textContent = money(total - raw);
  document.getElementById('t_total').textContent = money(total);
}
// Switching the mode converts the lines: auto-priced lines are re-priced from the item, typed rates are converted.
let lastIncl = inclOn();
function onInclChange() {
  const incl = inclOn();
  if (incl !== lastIncl) {
    document.querySelectorAll('#lines tbody tr').forEach(tr => {
      const rate = tr.querySelector('.rate'), disc = tr.querySelector('.disc');
      const f = 1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100;
      if (tr._item && tr.querySelector('.iid').value && parseFloat(rate.value) === parseFloat(tr.dataset.autoRate)) {
        setAutoRate(tr, tr._item, priceType(), incl);
      } else if (parseFloat(rate.value)) {
        rate.value = round2(incl ? rate.value * f : rate.value / f);
      }
      if (parseFloat(disc.value)) disc.value = round2(incl ? disc.value * f : disc.value / f);
    });
    lastIncl = incl;
  }
  try { localStorage.setItem('vendhan.billInclGst', inclEl.checked ? '1' : '0'); } catch (e) {}
  calc();
}
try { inclEl.checked = localStorage.getItem('vendhan.billInclGst') === '1'; } catch (e) {}   // remember the last choice
lastIncl = inclOn();
inclEl.addEventListener('change', onInclChange);
document.getElementById('invType').addEventListener('change', onInclChange);
document.getElementById('inter').addEventListener('change', calc);

const custSelect = document.getElementById('custSelect');
function priceType() {
  const opt = custSelect.selectedOptions[0];
  return custSelect.value ? (opt && opt.dataset.type === 'dealer' ? 'dealer' : 'retail')
                          : (document.getElementById('newDealer').checked ? 'dealer' : 'retail');
}
let lastPriceType = null;
function applyPriceType() {
  const t = priceType();
  document.getElementById('priceTypeBadge').innerHTML = t === 'dealer'
    ? '<span class="badge badge-soft-dealer">Dealer</span>' : '<span class="badge badge-soft-secondary">Retail</span>';
  if (lastPriceType !== null && t !== lastPriceType) {
    const n = repriceLines(document.querySelector("#lines tbody"), t, inclOn());
    document.getElementById('repriceNote').textContent = n ? '· ' + n + ' line rate(s) updated to ' + t + ' price' : '';
    calc();
  }
  lastPriceType = t;
}
document.getElementById('newDealer').addEventListener('change', applyPriceType);
// a new dealer saved from the bill needs its legal name too
function syncNewLegal() {
  const on = document.getElementById('newDealer').checked && document.getElementById('saveCust').checked && !custSelect.value;
  document.getElementById('newLegalWrap').classList.toggle('d-none', !on);
  document.getElementById('newLegal').required = on;
}
['newDealer', 'saveCust'].forEach(id => document.getElementById(id).addEventListener('change', syncNewLegal));
custSelect.addEventListener('change', syncNewLegal);
function toggleNewCust() {
  const isNew = !custSelect.value;
  document.querySelectorAll('.newcust').forEach(el => el.style.display = isNew ? '' : 'none');
  const opt = custSelect.selectedOptions[0];
  if (!isNew && opt) {
    document.getElementById('vehNo').value = opt.dataset.vehicle || '';
    if (opt.dataset.state && companyState) document.getElementById('inter').checked = (opt.dataset.state !== companyState), calc();
  }
}
const directId = <?= json_encode($directId ?: null) ?>;
function showDirect() {
  const opt = custSelect.selectedOptions[0];
  const on = document.getElementById('invType').value === 'gst'
    && ((directId && custSelect.value === String(directId)) || (opt && opt.dataset.daybill === '1'));
  document.getElementById('directNote').classList.toggle('d-none', !on);
  // customer note: for any bill to DIRECT CUSTOMERS (GST receipt or non-GST)
  const isDirect = directId && custSelect.value === String(directId);
  document.getElementById('custNoteWrap').classList.toggle('d-none', !isDirect);
  if (!isDirect) document.getElementById('custNote').value = '';
}
document.getElementById('invType').addEventListener('change', showDirect);
custSelect.addEventListener('change', showDirect);
custSelect.addEventListener('change', () => { toggleNewCust(); applyPriceType(); });
toggleNewCust();
applyPriceType();
showDirect();
addRow();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
