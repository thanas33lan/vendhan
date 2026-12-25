<?php
// Quick Bill — the counter screen shown after login.
// Big product search → pick → qty + Retail/Dealer price → added to the bill → search is ready for the next product.
// Customer defaults to DIRECT CUSTOMERS; searching a customer shows their dues at once.
// The bill is saved by invoices/edit.php (same fields as the full New Bill form, plus after=quick to come back here).
$PAGE_TITLE = 'Quick Bill';
$NAV = 'quick';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/day_bill.php';
require_once __DIR__ . '/../../includes/books.php';   // UPI money: merchant QR or the bank account
require_once __DIR__ . '/../../includes/bill_files.php';   // photos on the bill (warranty card …)

if ($n = close_stale_day_bills(today(), (int) $U['id'])) flash("Closed $n earlier day bill" . ($n > 1 ? 's' : '') . ' for direct customers.', 'info');

$directId = direct_customer_id();
$direct = $directId ? one("SELECT id, name, customer_type, day_bill, phone, whatsapp, gstin, state_code, vehicle_no FROM customers WHERE id = ?", [$directId]) : null;
if ($direct) $direct['balance'] = customer_balance($directId);

$saved = (int) get('saved') ? one("SELECT id, invoice_no, total, paid_amount, payment_mode, customer_name, day_bill_id FROM invoices WHERE id = ?", [(int) get('saved')]) : null;
$todayN = (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND invoice_date = ?", [today()]);
// offers (buy N get M free) running today: shown on the cart line; given when the bill is saved
require_once __DIR__ . '/../../includes/stock_ops.php';
$qbOffers = [];
foreach (active_offers(today()) as $iid => $list) foreach ($list as $o) {
    $qbOffers[$iid][] = ['buy' => (float) $o['buy_qty'], 'free' => (float) $o['free_qty'], 'name' => $o['free_name'], 'type' => $o['customer_type'], 'text' => offer_text($o)];
}
$todaySale = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND invoice_date = ?", [today()]);
?>
<div class="qb" id="qb">
  <div class="qb-top d-flex flex-wrap align-items-center gap-2 mb-3">
    <h4 class="mb-0 me-2"><i class="bi bi-lightning-charge-fill text-warning"></i> Quick Bill</h4>
    <div class="btn-group btn-group-sm" role="group" aria-label="Bill type">
      <input type="radio" class="btn-check" name="qbType" id="qbTypeGst" value="gst" checked>
      <label class="btn btn-outline-primary" for="qbTypeGst">GST Bill</label>
      <input type="radio" class="btn-check" name="qbType" id="qbTypeCash" value="non_gst">
      <label class="btn btn-outline-primary" for="qbTypeCash">Cash Bill</label>
    </div>
    <div class="form-check form-switch mb-0 ms-1" id="qbInclWrap" title="On: rates shown are the final price including GST">
      <input class="form-check-input" type="checkbox" id="qbIncl" role="switch">
      <label class="form-check-label small" for="qbIncl">Rates incl. GST</label>
    </div>
    <div class="ms-auto d-flex align-items-center gap-3 small text-muted">
      <span><i class="bi bi-calendar3"></i> <?= date('d-M-Y') ?></span>
      <span>Today: <strong class="text-body"><?= $todayN ?></strong> bill<?= $todayN === 1 ? '' : 's' ?> · <strong class="text-body"><?= inr($todaySale) ?></strong></span>
      <?php if (can('bills.create')): ?><a href="<?= url('admin/invoices/edit.php') ?>" class="btn btn-sm btn-light" title="Full bill form (order date, HSN, discounts, service reminder…)"><i class="bi bi-layout-text-window"></i> Full form</a><?php endif; ?>
      <button type="button" class="btn btn-sm btn-light" id="qbFull" title="Full screen (F9)"><i class="bi bi-arrows-fullscreen"></i> <span>Full screen</span> <kbd class="ms-1">F9</kbd></button>
    </div>
  </div>

  <?php if ($saved): ?>
  <div class="qb-saved alert alert-success d-flex flex-wrap align-items-center gap-2 py-2" id="qbSaved">
    <i class="bi bi-check-circle-fill fs-4"></i>
    <div class="me-auto"><strong><?= $saved['day_bill_id'] ? 'Receipt' : 'Bill' ?> <?= e($saved['invoice_no']) ?></strong> saved ·
      <?= e($saved['customer_name']) ?> · <strong><?= inr($saved['total']) ?></strong>
      <?php $due = (float) $saved['total'] - (float) $saved['paid_amount']; ?>
      <?= $due > 0.5 ? '<span class="badge badge-soft-danger ms-1">' . inr($due) . ' on credit</span>' : '<span class="badge badge-soft-success ms-1">Paid · ' . e($saved['payment_mode']) . '</span>' ?></div>
    <button type="button" class="btn btn-sm btn-success" id="qbPrint"><i class="bi bi-printer"></i> Print <span id="qbPrintFmt" class="small opacity-75"></span></button>
    <a class="btn btn-sm btn-outline-success js-qr" target="_blank" href="<?= url('admin/invoices/pdf.php?id=' . $saved['id'] . '&fmt=receipt') ?>"><i class="bi bi-receipt"></i> Receipt</a>
    <a class="btn btn-sm btn-outline-success js-qr" target="_blank" href="<?= url('admin/invoices/pdf.php?id=' . $saved['id']) ?>"><i class="bi bi-file-earmark-pdf"></i> A4</a>
    <a class="btn btn-sm btn-outline-success" href="<?= url('admin/invoices/view.php?id=' . $saved['id']) ?>">Open bill</a>
    <button type="button" class="btn-close ms-1" aria-label="Close" onclick="this.parentElement.remove()"></button>
  </div>
  <?php endif; ?>

  <div class="row g-3">
    <div class="col-xl-8 col-lg-7">
      <!-- customer -->
      <div class="card qb-cust mb-3"><div class="card-body py-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="text-muted small text-uppercase fw-semibold">Customer</span>
          <div class="qb-cust-chip" id="qbCustChip"></div>
          <div class="qb-cust-search position-relative flex-grow-1">
            <i class="bi bi-person-search"></i>
            <input class="form-control" id="qbCustQ" placeholder="Search customer — name, phone<?= feature_on('vehicles') && !serials_imei() ? ', vehicle no.' : ', shop' ?>" autocomplete="off">
            <kbd class="qb-kbd qb-kbd-sm" title="Press F4 to search customer">F4</kbd>
            <div class="qb-drop d-none" id="qbCustDrop"></div>
          </div>
        </div>
        <div id="qbNewCust" class="row g-2 mt-1 d-none">
          <div class="col-sm-5"><input class="form-control form-control-sm" id="qbNewName" placeholder="New customer name"></div>
          <div class="col-sm-4"><input class="form-control form-control-sm" id="qbNewPhone" placeholder="Phone" inputmode="tel"></div>
          <div class="col-sm-3 small text-muted d-flex align-items-center">Saved as a retail customer</div>
        </div>
        <div id="qbDues" class="qb-dues d-none"></div>
        <div id="qbNoteWrap" class="mt-2 d-none">
          <input class="form-control form-control-sm" id="qbNote" maxlength="200" placeholder="Customer note (printed under DIRECT CUSTOMERS) — e.g. Ramesh · 98xxxxxxxx<?= feature_on('vehicles') && !serials_imei() ? ' · TN45 AB 1234' : ' · Main Road' ?>">
        </div>
      </div></div>

      <!-- product search -->
      <div class="qb-search position-relative mb-3">
        <i class="bi bi-search"></i>
        <input class="form-control" id="qbQ" placeholder="<?= business_type() === 'spares' && biz('code') === 'Part No.' ? 'Search product — part no., name, brand…' : 'Search or scan product — name, ' . (feature_on('packs') ? 'size, ' : '') . 'brand, barcode, ' . e(strtolower(biz('code'))) . '…' ?>" autocomplete="off" autofocus>
        <kbd class="qb-kbd">F2</kbd>
        <div class="qb-drop qb-drop-items d-none" id="qbDrop"></div>
      </div>

      <!-- bill lines -->
      <div class="card qb-lines">
        <div class="card-header d-flex align-items-center py-2">
          <h6 class="mb-0">Bill items <span class="badge bg-primary rounded-pill ms-1" id="qbCount">0</span></h6>
          <button type="button" class="btn btn-sm btn-link text-danger ms-auto" id="qbClear">Clear all</button>
        </div>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead><tr><th style="width:36px">#</th><th>Item</th><th class="text-center" style="width:150px">Qty</th><th class="num" style="width:130px" id="qbRateHead">Rate</th><th class="num" style="width:120px">Amount</th><th class="no-sort text-nowrap" style="width:40px">Action</th></tr></thead>
            <tbody id="qbBody"></tbody>
          </table>
        </div>
        <div class="qb-empty text-center text-muted py-5" id="qbEmpty">
          <?php if (!(int) scalar("SELECT COUNT(*) FROM items")): ?>
          <div class="qb-welcome text-start mx-auto">
            <div class="fw-bold fs-5 mb-1"><i class="bi bi-stars"></i> Welcome! Let's make your first bill</div>
            <div class="mb-2">Your product list is empty — that's fine. Add products while you bill:</div>
            <ol class="mb-2 ps-3">
              <li>Type the product name in the search box above and press <kbd>Enter</kbd>.</li>
              <li>Enter its <strong>selling price</strong>, the <strong>qty</strong> for this bill and <strong>how many you have</strong> in the shop.</li>
              <li>It goes onto the bill and is saved — next time just search it.</li>
            </ol>
            <div class="small">Have a product list in Excel? <a href="<?= url('admin/items/import.php') ?>">Import it from CSV</a>.</div>
          </div>
          <?php else: ?>
          <i class="bi bi-upc-scan fs-1 d-block mb-2 opacity-50"></i>
          Search or scan a product to start the bill
          <?php endif; ?>
          <div class="small mt-2"><kbd>F2</kbd> search · <kbd>F4</kbd> customer · <kbd>Ctrl</kbd>+<kbd>Enter</kbd> save bill</div>
        </div>
      </div>
    </div>

    <!-- summary -->
    <div class="col-xl-4 col-lg-5">
      <div class="card qb-sum">
        <div class="card-body">
          <div class="qb-total-box text-center mb-3">
            <div class="small text-uppercase opacity-75">Bill total</div>
            <div class="qb-total" id="qbTotal">₹0</div>
            <div class="small opacity-75" id="qbTotalSub">0 items</div>
          </div>
          <table class="table table-sm table-borderless mb-2 qb-sum-table">
            <tr><td>Taxable value</td><td class="num" id="qbTaxable">0.00</td></tr>
            <tr class="qb-gst"><td id="qbTaxLabel">GST</td><td class="num" id="qbTax">0.00</td></tr>
            <tr><td>Discount ₹</td><td class="num"><input class="form-control form-control-sm num ms-auto" id="qbExtra" value="0" inputmode="decimal" style="max-width:110px"></td></tr>
            <tr><td>Round off</td><td class="num" id="qbRound">0.00</td></tr>
          </table>

          <label class="form-label small mb-1">Payment</label>
          <div class="qb-modes mb-2" id="qbModes">
            <button type="button" data-mode="Cash"><i class="bi bi-cash"></i>Cash</button>
            <button type="button" data-mode="UPI"><i class="bi bi-qr-code"></i>UPI</button>
            <button type="button" data-mode="Card"><i class="bi bi-credit-card"></i>Card</button>
            <button type="button" data-mode="Credit"><i class="bi bi-journal-text"></i>Credit</button>
          </div>
          <div id="qbAcc" data-info="<?= e(json_encode(money_account_info(), JSON_UNESCAPED_UNICODE)) ?>" hidden></div>
          <div class="input-group mb-2">
            <span class="input-group-text">Paid now ₹</span>
            <input class="form-control num fw-semibold" id="qbPaid" inputmode="decimal" value="0">
            <button class="btn btn-outline-secondary" type="button" id="qbPaidFull" title="Full amount">Full</button>
          </div>
          <div class="qb-after small mb-3" id="qbAfter"></div>
          <div class="mb-3"><?= bill_files_input_html('qbForm') ?></div>

          <button type="button" class="btn btn-primary btn-lg w-100 qb-save" id="qbSave" disabled>
            <i class="bi bi-check2-circle"></i> Save Bill <span class="small opacity-75">Ctrl+Enter</span>
          </button>
          <div class="small text-muted mt-2" id="qbDocNote"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- qty / price popup -->
<div class="qb-pop d-none" id="qbPop" role="dialog" aria-modal="true" aria-labelledby="qbPopName">
  <div class="qb-pop-card">
    <div class="d-flex align-items-start gap-2 mb-3">
      <div class="me-auto">
        <div class="fw-bold fs-5" id="qbPopName"></div>
        <div class="small text-muted" id="qbPopMeta"></div>
      </div>
      <button type="button" class="btn-close" id="qbPopClose" aria-label="Close"></button>
    </div>
    <label class="form-label small mb-1">Price</label>
    <div class="qb-ptype mb-3" id="qbPtype">
      <button type="button" data-t="retail"><span>Retail <kbd>R</kbd></span><strong id="qbPRetail"></strong></button>
      <button type="button" data-t="dealer"><span><?= biz('dealer') ?> <kbd>D</kbd></span><strong id="qbPDealer"></strong></button>
    </div>
    <div class="row g-2 align-items-end mb-2">
      <div class="col-6"><label class="form-label small mb-1">Quantity</label>
        <div class="input-group input-group-lg qb-qty">
          <button class="btn btn-outline-secondary" type="button" data-step="-1">−</button>
          <input class="form-control text-center fw-bold" id="qbPopQty" inputmode="decimal" value="1">
          <button class="btn btn-outline-secondary" type="button" data-step="1">+</button>
        </div></div>
      <div class="col-6"><label class="form-label small mb-1" id="qbPopRateLbl">Rate</label>
        <input class="form-control form-control-lg num" id="qbPopRate" inputmode="decimal"></div>
    </div>
    <label class="qb-setprice d-none" id="qbSetPriceWrap" for="qbSetPrice">
      <input class="form-check-input" type="checkbox" id="qbSetPrice">
      <i class="bi bi-tag-fill"></i>
      <span>Save <strong id="qbSetPriceAmt"></strong> as the new <strong id="qbSetPriceType">Retail</strong> price<span id="qbSetPriceIncl"> (incl. GST)</span>
        <small class="d-block text-muted">Was <span id="qbSetPriceOld"></span> · updated when the bill is saved · <kbd>S</kbd></small></span>
    </label>
    <div class="small text-danger mb-2 d-none" id="qbPopStock"></div>
    <div class="d-flex align-items-center gap-2 mt-3">
      <div class="me-auto"><span class="small text-muted">Amount</span><div class="fs-4 fw-bold" id="qbPopAmt"></div></div>
      <button type="button" class="btn btn-primary btn-lg" id="qbPopAdd"><i class="bi bi-cart-plus"></i> Add <kbd class="ms-1">Enter</kbd></button>
    </div>
  </div>
</div>

<!-- posted to the normal bill save (invoices/edit.php) -->
<?= ua_paid_for_sheet() ?>
<form method="post" action="<?= url('admin/invoices/edit.php') ?>" id="qbForm" class="d-none" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="after" value="quick"></form>

<script>
(() => {
const COMPANY_STATE = <?= json_encode(setting('company_state_code', '33')) ?>;
const DIRECT = <?= json_encode($direct) ?>;
const SAVED = <?= json_encode((bool) $saved) ?>;
const SAVED_PDF = <?= json_encode($saved ? url('admin/invoices/pdf.php?id=' . $saved['id']) : null) ?>;
const SAVED_DAYBILL = <?= json_encode($saved && $saved['day_bill_id']) ?>;
const DRAFT_KEY = 'vendhan.quickDraft';
const $ = id => document.getElementById(id);
const num = v => parseFloat(String(v).replace(/,/g, '')) || 0;
const rupee = n => '₹' + money(n).replace(/\.00$/, '');

// ------------------------------------------------------------------ state
let S = {
  cust: DIRECT,              // selected customer row (from api/customer_search.php), null = new customer
  newCust: { name: '', phone: '' },
  type: 'gst', inclPref: true, lines: [], extra: 0,
  mode: 'Cash', paid: null,  // paid = null -> follows the mode (full amount, or 0 for credit)
  ptype: null,               // price list picked in the popup for this bill (null = the customer's own)
  note: '',
};
try { const v = localStorage.getItem('vendhan.billInclGst'); S.inclPref = v === null ? true : v === '1'; } catch (e) {}
if (SAVED) { try { localStorage.removeItem(DRAFT_KEY); } catch (e) {} }
else {
  try { const d = JSON.parse(localStorage.getItem(DRAFT_KEY) || 'null'); if (d && d.lines && d.lines.length) Object.assign(S, d, { inclPref: S.inclPref }); } catch (e) {}
}
const saveDraft = () => { try { localStorage.setItem(DRAFT_KEY, JSON.stringify({ cust: S.cust, newCust: S.newCust, type: S.type, lines: S.lines, extra: S.extra, mode: S.mode, paid: S.paid, ptype: S.ptype, note: S.note })); } catch (e) {} };

const incl = () => S.type === 'gst' && S.inclPref;
const isDirect = () => S.cust && DIRECT && S.cust.id === DIRECT.id;
const custType = () => (S.cust && S.cust.customer_type === 'dealer') ? 'dealer' : 'retail';
const defaultPtype = () => S.ptype || custType();
const interstate = () => {
  if (!S.cust || S.type !== 'gst') return false;
  if (isDirect() || (S.cust.day_bill == 1 && !String(S.cust.gstin || '').trim())) return false;   // day-bill receipts: always intra-state
  return !!(S.cust.state_code && COMPANY_STATE && S.cust.state_code !== COMPANY_STATE);
};

// ------------------------------------------------------------------ customer
function renderCustomer() {
  const chip = $('qbCustChip');
  if (S.cust) {
    chip.innerHTML = `<i class="bi bi-person-fill"></i> ${escHtml(S.cust.name)} `
      + (S.cust.customer_type === 'dealer' ? '<span class="badge badge-soft-dealer">' + BIZ.dealer + '</span>' : '<span class="badge badge-soft-secondary">Retail</span>')
      + (isDirect() ? '' : ' <button type="button" class="qb-x" title="Back to DIRECT CUSTOMERS" id="qbCustReset">×</button>');
  } else {
    chip.innerHTML = `<i class="bi bi-person-plus-fill"></i> New customer <button type="button" class="qb-x" title="Back to DIRECT CUSTOMERS" id="qbCustReset">×</button>`;
  }
  chip.classList.toggle('is-direct', !!isDirect());
  const r = $('qbCustReset'); if (r) r.onclick = () => setCustomer(DIRECT);
  $('qbNewCust').classList.toggle('d-none', !!S.cust);
  $('qbNewName').value = S.newCust.name; $('qbNewPhone').value = S.newCust.phone;
  $('qbNoteWrap').classList.toggle('d-none', !isDirect());
  $('qbNote').value = S.note;
  renderDues();
}

async function setCustomer(c) {
  const before = defaultPtype();
  S.cust = c; S.ptype = null;
  if (!isDirect()) S.note = '';
  S.paid = null;
  repriceDefault(before, defaultPtype());
  renderCustomer(); render();
  loadDues();
  $('qbQ').focus();
}
// full dues summary (unpaid bills, last payment …) for the selected customer
async function loadDues() {
  const c = S.cust;
  if (!c || isDirect()) return;
  try {
    const d = await (await fetch(BASE_URL + 'admin/api/customer_search.php?id=' + c.id)).json();
    if (S.cust && S.cust.id === d.id) { S.cust = d; renderCustomer(); render(); }
  } catch (e) {}
}

function renderDues() {
  const box = $('qbDues'), c = S.cust;
  if (!c || isDirect() || c.balance === undefined) { box.classList.add('d-none'); box.innerHTML = ''; return; }
  const bal = num(c.balance);
  const fmtD = fmtDate;   // 25-Aug-2026
  let html = `<div class="qb-dues-head">
      <div class="qb-due-amt ${bal > 0.5 ? 'is-due' : 'is-clear'}"><span>${bal > 0.5 ? 'Pending dues' : (bal < -0.5 ? 'Advance' : 'No dues')}</span><strong>${rupee(Math.abs(bal))}</strong></div>
      <div class="qb-dues-facts small">`;
  if (c.phone || c.whatsapp) html += `<div><i class="bi bi-telephone"></i> ${escHtml(c.whatsapp || c.phone)}</div>`;
  const vehs = window.SN_IMEI ? [] : (c.vehicles && c.vehicles.length ? c.vehicles : [c.vehicle_no]).filter(Boolean);   // mobile phone shop: no vehicles
  if (vehs.length) html += `<div><i class="bi bi-car-front"></i> ${escHtml(vehs.slice(0, 6).join(', '))}${vehs.length > 6 ? ` <span class="text-muted">+${vehs.length - 6} more</span>` : ''}</div>`;
  if (c.gstin) html += `<div><i class="bi bi-building"></i> ${escHtml(c.gstin)}</div>`;
  if (c.last_payment) html += `<div><i class="bi bi-cash-coin"></i> Last paid ${rupee(c.last_payment.amount)} on ${fmtD(c.last_payment.paid_on)} <span class="d-ago">${daysAgo(c.last_payment.paid_on)}</span></div>`;
  if (c.last_bill_row) html += `<div><i class="bi bi-receipt"></i> Last bill ${fmtD(c.last_bill_row.invoice_date)} <span class="d-ago">${daysAgo(c.last_bill_row.invoice_date)}</span> · ${rupee(c.last_bill_row.total)} · ${c.bill_count} bills</div>`;
  html += `</div><a class="btn btn-sm btn-outline-primary ms-auto align-self-start" target="_blank" href="${BASE_URL}customers/view?id=${c.id}">Ledger <i class="bi bi-box-arrow-up-right"></i></a></div>`;
  if (c.bills && c.bills.length) {
    html += '<div class="qb-bills">' + c.bills.map(b => {
      const days = parseInt(b.days, 10) || 0;
      return `<a class="qb-bill ${days > 60 ? 'old' : days > 30 ? 'mid' : ''}" target="_blank" href="${BASE_URL}invoices/view?id=${b.id}" title="Bill total ${rupee(b.total)}">
        <span>${escHtml(b.invoice_no)} · ${fmtD(b.invoice_date)}</span><strong>${rupee(b.due)}</strong><em>${daysAgo(b.invoice_date)}</em></a>`;
    }).join('') + (num(c.unpaid_bills) > c.bills.length ? `<span class="small text-muted align-self-center">+${num(c.unpaid_bills) - c.bills.length} more</span>` : '') + '</div>';
  }
  box.innerHTML = html; box.classList.remove('d-none');
}

// customer search dropdown
let custSeq = 0, custActive = -1;
async function custSearch() {
  const q = $('qbCustQ').value.trim(), my = ++custSeq;
  let rows = [];
  try { rows = await (await fetch(BASE_URL + 'admin/api/customer_search.php?q=' + encodeURIComponent(q) + '&skip=' + (DIRECT ? DIRECT.id : 0))).json(); } catch (e) { return; }
  if (my !== custSeq) return;
  const drop = $('qbCustDrop');
  let html = q === '' && rows.length ? '<div class="qb-drop-title">Highest pending dues</div>' : '';
  html += rows.map((c, i) => `<button type="button" data-i="${i}">
      <div class="me-auto"><strong>${escHtml(c.name)}</strong> ${c.customer_type === 'dealer' ? '<span class="badge badge-soft-dealer">' + BIZ.dealer + '</span>' : ''}
        <div class="small text-muted">${escHtml([c.phone, window.SN_IMEI ? '' : c.vehicle_no].filter(Boolean).join(' · '))}${num(c.unpaid_bills) ? ` · ${num(c.unpaid_bills)} unpaid bill${num(c.unpaid_bills) > 1 ? 's' : ''}` : ''}</div></div>
      <span class="qb-bal ${num(c.balance) > 0.5 ? 'is-due' : ''}">${num(c.balance) > 0.5 ? rupee(c.balance) + ' due' + (c.due_days !== null && c.due_days !== undefined ? `<small class="d-block text-end fw-normal">${c.due_days === 0 ? 'today' : c.due_days + (c.due_days === 1 ? ' day' : ' days')}</small>` : '') : 'No dues'}</span></button>`).join('');
  if (q !== '') html += `<button type="button" data-new="1" class="qb-new"><i class="bi bi-person-plus"></i> New customer “${escHtml(q)}”</button>`;
  drop.innerHTML = html;
  drop.classList.toggle('d-none', html === '');
  custActive = -1;
  drop.querySelectorAll('button').forEach(b => {
    b.addEventListener('mousedown', ev => ev.preventDefault());
    b.onclick = () => {
      closeDrop(drop); $('qbCustQ').value = '';
      if (b.dataset.new) { S.newCust = { name: q, phone: /^\d{6,}$/.test(q) ? q : '' }; if (S.newCust.phone) S.newCust.name = ''; setCustomer(null); $('qbNewName').focus(); }
      else setCustomer(rows[+b.dataset.i]);
    };
  });
}
$('qbCustQ').addEventListener('input', custSearch);
$('qbCustQ').addEventListener('focus', custSearch);
$('qbCustQ').addEventListener('blur', () => setTimeout(() => closeDrop($('qbCustDrop')), 150));
$('qbCustQ').addEventListener('keydown', ev => dropKeys(ev, $('qbCustDrop')));
$('qbNewName').addEventListener('input', e => { S.newCust.name = e.target.value; saveDraft(); });
$('qbNewPhone').addEventListener('input', e => { S.newCust.phone = e.target.value; saveDraft(); });
$('qbNote').addEventListener('input', e => { S.note = e.target.value; saveDraft(); });

function closeDrop(d) { d.classList.add('d-none'); d.innerHTML = ''; }
function dropKeys(ev, drop) {
  const items = [...drop.querySelectorAll('button')];
  if (ev.key === 'Escape') { closeDrop(drop); return; }
  if (!items.length) return;
  let a = items.findIndex(b => b.classList.contains('active'));
  if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
    ev.preventDefault();
    a = ev.key === 'ArrowDown' ? (a + 1) % items.length : (a <= 0 ? items.length - 1 : a - 1);
    items.forEach((b, k) => b.classList.toggle('active', k === a));
    items[a].scrollIntoView({ block: 'nearest' });
  } else if (ev.key === 'Enter') {
    ev.preventDefault(); items[Math.max(0, a)].click();
  }
}

// ------------------------------------------------------------------ product search
let itemSeq = 0, itemRows = [], pendingEnter = false;
async function itemSearch() {
  const q = $('qbQ').value.trim(), my = ++itemSeq, drop = $('qbDrop');
  if (q.length < 2) { closeDrop(drop); itemRows = []; return; }
  let rows;
  try { rows = await (await fetch(BASE_URL + 'admin/api/item_search.php?q=' + encodeURIComponent(q))).json(); } catch (e) { return; }
  if (my !== itemSeq) return;
  itemRows = rows;
  // last choice is always "+ Add new product": not in stock yet -> quick add form -> straight to the qty popup
  const canAdd = CAN['items.create'];   // role privilege "Add products"
  const addBtn = !canAdd ? '' : `<button type="button" class="qb-add-new${rows.length ? '' : ' active'}" data-add>
      <i class="bi bi-plus-circle-fill"></i><div class="me-auto text-start"><div class="fw-semibold">Add new product “${escHtml(q)}”</div>
      <div class="small text-muted">Not in stock yet? Save it and bill it now</div></div><kbd>${rows.length ? '↓ Enter' : 'Enter'}</kbd></button>`;
  if (!rows.length) {
    drop.innerHTML = '<div class="qb-drop-title py-2 text-center">No product found for “' + escHtml(q) + '”</div>'
      + (canAdd ? addBtn : '<div class="small text-muted text-center pb-2">Ask the admin to add this product.</div>');
    drop.classList.remove('d-none');
    if (!canAdd) { pendingEnter = false; return; }
    drop.querySelector('[data-add]').addEventListener('mousedown', ev => ev.preventDefault());
    drop.querySelector('[data-add]').onclick = () => quickAddFromSearch(q);
    if (pendingEnter) { pendingEnter = false; quickAddFromSearch(q); }   // scanned / typed code that we don't have
    return;
  }
  const inc = incl();
  drop.innerHTML = rows.map((r, i) => {
    const st = num(r.stock_qty), d = num(r.dealer_price);
    return `<button type="button" data-i="${i}" class="${i === 0 ? 'active' : ''}">
      <div class="me-auto text-start"><div class="fw-semibold">${escHtml(r.name)}</div>
        <div class="small text-muted"><span class="text-primary">${escHtml(r.part_number)}</span>${r.mfr_part_no ? ' · ' + escHtml(r.mfr_part_no) : ''}${r.brand ? ' · ' + escHtml(r.brand) : ''}</div></div>
      <span class="qb-stock ${st <= 0 ? 'out' : st <= 2 ? 'low' : ''}">${st <= 0 ? 'No stock' : escHtml(+st) + ' ' + escHtml(r.unit || '')}</span>
      <span class="qb-prices"><span>R ${rupee(priceFor(r, 'retail', inc))}</span>${d > 0 ? `<span class="dl">D ${rupee(priceFor(r, 'dealer', inc))}</span>` : ''}${r.purchase_price !== undefined ? `<span class="small text-muted fw-normal" title="Purchase price with GST">P ${rupee(num(r.purchase_price) * (1 + num(r.gst_rate) / 100))}</span>` : ''}</span></button>`;
  }).join('') + addBtn;
  drop.classList.remove('d-none');
  drop.querySelectorAll('button').forEach(b => {
    b.addEventListener('mousedown', ev => ev.preventDefault());
    b.onclick = 'add' in b.dataset ? () => quickAddFromSearch(q) : () => openPop(itemRows[+b.dataset.i]);
  });
  if (pendingEnter) { pendingEnter = false; openPop(rows[0]); }   // barcode scanner: Enter came before the results
}
function quickAddFromSearch(q) {
  closeDrop($('qbDrop'));
  // new product: the form asks price, qty and stock, then the line goes straight onto the bill
  quickAddItem(q, (r, x) => {
    $('qbQ').value = ''; itemRows = [];
    if (!x) { openPop(r); return; }   // "Use that product" (already existed): normal qty popup
    const ptype = defaultPtype(), rate = priceFor(r, ptype, incl());
    S.lines.push({ item_id: r.id, pn: r.part_number, name: r.name, hsn: r.hsn_code || '', gst: num(r.gst_rate), stock: num(r.stock_qty), unit: r.unit || '', item: r, qty: x.qty, rate, ptype, auto: true, setPrice: false });
    const sv = $('qbSaved'); if (sv) sv.remove();
    render(S.lines.length - 1);
    $('qbQ').focus();
  }, { forBill: { qty: 1 } });
}
let itemTimer;
$('qbQ').addEventListener('input', () => { clearTimeout(itemTimer); itemTimer = setTimeout(itemSearch, 120); });
$('qbQ').addEventListener('keydown', ev => {
  const drop = $('qbDrop');
  if (ev.key === 'Enter' && drop.classList.contains('d-none') && $('qbQ').value.trim().length >= 2) {
    ev.preventDefault(); pendingEnter = true; clearTimeout(itemTimer); itemSearch(); return;
  }
  dropKeys(ev, drop);
});
$('qbQ').addEventListener('blur', () => setTimeout(() => { if (!document.activeElement || document.activeElement.id !== 'qbQ') closeDrop($('qbDrop')); }, 150));
$('qbQ').addEventListener('focus', () => { if ($('qbQ').value.trim().length >= 2) itemSearch(); });

// ------------------------------------------------------------------ qty / price popup
let pop = null;   // { r, ptype, rateTouched }
function openPop(r) {
  closeDrop($('qbDrop'));
  const inc = incl(), d = num(r.dealer_price);
  pop = { r, ptype: defaultPtype(), rateTouched: false };
  $('qbPopName').textContent = r.name;
  $('qbPopMeta').innerHTML = `<span class="text-primary">${escHtml(r.part_number)}</span>${r.brand ? ' · ' + escHtml(r.brand) : ''} · Stock <strong>${escHtml(+num(r.stock_qty))}</strong> · GST ${escHtml(+num(r.gst_rate))}%${num(r.mrp) ? ' · MRP ' + rupee(r.mrp) : ''}`;
  $('qbPRetail').textContent = rupee(priceFor(r, 'retail', inc));
  $('qbPDealer').textContent = rupee(priceFor(r, 'dealer', inc)) + (d > 0 ? '' : ' (same)');
  $('qbPopRateLbl').textContent = S.type !== 'gst' ? 'Rate' : (inc ? 'Rate (incl. GST)' : 'Rate (+GST)');
  const existing = S.lines.find(l => l.item_id == r.id);
  $('qbPopQty').value = 1;
  $('qbSetPrice').checked = false;
  $('qbPopStock').classList.toggle('d-none', !existing);
  if (existing) $('qbPopStock').innerHTML = `<span class="text-primary">Already on this bill: ${existing.qty}</span>`;
  setPopType(pop.ptype);
  $('qbPop').classList.remove('d-none');
  setTimeout(() => { $('qbPopQty').focus(); $('qbPopQty').select(); }, 0);
}
function setPopType(t) {
  pop.ptype = t;
  $('qbPtype').querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.t === t));
  if (!pop.rateTouched) $('qbPopRate').value = priceFor(pop.r, t, incl());
  popCalc();
}
function popCalc() {
  const q = num($('qbPopQty').value), st = num(pop.r.stock_qty);
  $('qbPopAmt').textContent = rupee(round2(q * num($('qbPopRate').value) * (S.type === 'gst' && !incl() ? 1 + num(pop.r.gst_rate) / 100 : 1)));
  const warn = q > st;
  const already = S.lines.find(l => l.item_id == pop.r.id);
  $('qbPopStock').classList.toggle('d-none', !warn && !already);
  $('qbPopStock').innerHTML = (already ? `<span class="text-primary">Already on this bill: ${already.qty}. </span>` : '')
    + (warn ? `<i class="bi bi-exclamation-triangle"></i> Only ${+st} in stock` : '');
  setPriceUI();
}
// "Save as new price": offered when the typed rate differs from the product's saved Retail / Dealer price
function setPriceUI() {
  const rate = num($('qbPopRate').value), cur = priceFor(pop.r, pop.ptype, incl());
  const show = CAN['bills.price_save'] && rate > 0 && Math.abs(rate - cur) >= 0.005;
  $('qbSetPriceWrap').classList.toggle('d-none', !show);
  if (!show) return;
  const dealerUnset = pop.ptype === 'dealer' && !(num(pop.r.dealer_price) > 0);
  $('qbSetPriceAmt').textContent = rupee(rate);
  $('qbSetPriceType').textContent = pop.ptype === 'dealer' ? BIZ.dealer : 'Retail';
  $('qbSetPriceIncl').textContent = S.type === 'gst' ? (incl() ? ' (incl. GST)' : ' (+GST)') : '';
  $('qbSetPriceOld').textContent = dealerUnset ? 'not set (uses retail ' + rupee(cur) + ')' : rupee(cur);
}
function closePop() { $('qbPop').classList.add('d-none'); pop = null; $('qbQ').focus(); $('qbQ').select(); }
function addFromPop() {
  const q = num($('qbPopQty').value), rate = num($('qbPopRate').value);
  if (q <= 0) { $('qbPopQty').focus(); return; }
  const r = pop.r;
  const auto = !pop.rateTouched;
  const setPrice = !$('qbSetPriceWrap').classList.contains('d-none') && $('qbSetPrice').checked;
  const same = S.lines.find(l => l.item_id == r.id && l.ptype === pop.ptype && Math.abs(l.rate - rate) < 0.005);
  const scanned = r.scan_serial || '';   // a battery's serial number was scanned: it goes onto the line
  if (same) {
    same.qty = round2(same.qty + q); if (setPrice) same.setPrice = true;
    if (scanned && !(same.serials || '').split('\n').some(x => x.toUpperCase() === scanned.toUpperCase())) same.serials = (same.serials ? same.serials + '\n' : '') + scanned;
  }
  else S.lines.push({ item_id: r.id, pn: r.part_number, name: r.name, hsn: r.hsn_code || '', gst: num(r.gst_rate), stock: num(r.stock_qty), unit: r.unit || '', item: r, qty: q, rate, ptype: pop.ptype, auto, setPrice, serials: scanned });
  if (pop.ptype !== custType()) S.ptype = pop.ptype;   // keep the picked price list for the next product on this bill
  const sv = $('qbSaved'); if (sv) sv.remove();
  $('qbQ').value = ''; itemRows = []; closePop();   // clear first: closePop() focuses the search box, which re-runs the search
  const li = same ? S.lines.indexOf(same) : S.lines.length - 1, l = S.lines[li];
  render(li);
  if (+r.has_serial === 1 && snSplit(l.serials).length < l.qty) setTimeout(() => snBoxes[li] && snBoxes[li].ask());   // which unit is sold?
}
$('qbPtype').querySelectorAll('button').forEach(b => b.onclick = () => { setPopType(b.dataset.t); $('qbPopQty').focus(); });
$('qbPop').querySelectorAll('[data-step]').forEach(b => b.onclick = () => {
  $('qbPopQty').value = Math.max(1, round2(num($('qbPopQty').value) + +b.dataset.step)); popCalc(); $('qbPopQty').focus();
});
$('qbPopQty').addEventListener('input', popCalc);
$('qbPopRate').addEventListener('input', () => { pop.rateTouched = true; popCalc(); });
$('qbPopAdd').onclick = addFromPop;
$('qbPopClose').onclick = closePop;
$('qbPop').addEventListener('mousedown', ev => { if (ev.target.id === 'qbPop') closePop(); });
$('qbPop').addEventListener('keydown', ev => {
  if (ev.key === 'Enter') { ev.preventDefault(); addFromPop(); }
  else if (ev.key === 'Escape') { ev.preventDefault(); closePop(); }
  else if (ev.target.id === 'qbPopQty' && (ev.key === 'r' || ev.key === 'R' || ev.key === 'd' || ev.key === 'D')) { ev.preventDefault(); setPopType(ev.key.toLowerCase() === 'd' ? 'dealer' : 'retail'); }
  else if ((ev.key === 's' || ev.key === 'S') && /^qbPop(Qty|Rate)$/.test(ev.target.id) && !$('qbSetPriceWrap').classList.contains('d-none')) {
    ev.preventDefault(); $('qbSetPrice').checked = !$('qbSetPrice').checked;   // S = toggle "save as new price"
  }
  else if (ev.target.id === 'qbPopQty' && (ev.key === 'ArrowUp' || ev.key === 'ArrowDown')) {
    ev.preventDefault(); $('qbPopQty').value = Math.max(1, round2(num($('qbPopQty').value) + (ev.key === 'ArrowUp' ? 1 : -1))); popCalc();
  }
});

// ------------------------------------------------------------------ lines & totals (same maths as invoices/edit.php)
function lineCalc(l) {
  const g = S.type === 'gst' ? l.gst : 0;
  if (incl()) { const amt = round2(Math.max(0, l.qty * l.rate)); const ta = round2(amt / (1 + g / 100)); return { ta, t: amt - ta, amt }; }
  const ta = Math.max(0, l.qty * l.rate), t = ta * g / 100;
  return { ta, t, amt: ta + t };
}
function totals() {
  let taxable = 0, tax = 0;
  S.lines.forEach(l => { const c = lineCalc(l); taxable += c.ta; tax += c.t; });
  let extra = num(S.extra);
  if (incl() && taxable > 0) { const share = Math.min(1, extra / (taxable + tax)); tax *= 1 - share; extra = round2(taxable * share); }
  taxable -= extra;
  const raw = taxable + tax, total = Math.round(raw);
  return { taxable, tax, round: total - raw, total };
}
function repriceDefault(from, to) {
  if (from === to) return;
  S.lines.forEach(l => { if (l.auto && l.ptype === from) { l.ptype = to; l.rate = priceFor(l.item, to, incl()); } });
}

// offer on this product: "Offer 10 + 1" hint, or "+1 FREE" once the quantity earns it (given when the bill is saved)
const QB_OFFERS = <?= json_encode($qbOffers, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
function offerBadge(l) {
  const list = (l.item && QB_OFFERS[l.item.id]) || [];
  const ct = custType();
  const o = list.find(x => x.type === 'all' || x.type === ct);
  if (!o) return '';
  const times = Math.floor((+l.qty + 0.0005) / o.buy);
  return times >= 1
    ? ` <span class="badge bg-success" title="${escHtml(o.text)} — given when the bill is saved"><i class="bi bi-gift-fill"></i> +${+(times * o.free).toFixed(3)} FREE ${o.name !== l.name ? escHtml(o.name) : ''}</span>`
    : ` <span class="badge badge-soft-success" title="${escHtml(o.text)}"><i class="bi bi-gift"></i> ${escHtml(o.text)}</span>`;
}
function render(flash = -1) {
  const body = $('qbBody'), inc = incl();
  $('qbRateHead').textContent = S.type !== 'gst' ? 'Rate' : (inc ? 'Rate incl. GST' : 'Rate +GST');
  $('qbInclWrap').classList.toggle('d-none', S.type !== 'gst');
  $('qbIncl').checked = S.inclPref;
  body.innerHTML = S.lines.map((l, i) => {
    const c = lineCalc(l);
    // rate differs from the product's saved price -> "save as new price" toggle (on = updated when the bill is saved)
    const diff = CAN['bills.price_save'] && l.item && l.rate > 0 && Math.abs(l.rate - priceFor(l.item, l.ptype, inc)) >= 0.005;
    if (!diff) l.setPrice = false;
    const sp = diff ? ` <button type="button" class="qb-sp${l.setPrice ? ' on' : ''}" data-sp title="${l.setPrice ? 'Will be saved as the product’s new ' + (l.ptype === 'dealer' ? BIZ.dealer : 'Retail') + ' price — click to undo' : 'Save this rate as the product’s new ' + (l.ptype === 'dealer' ? BIZ.dealer : 'Retail') + ' price'}">
        <i class="bi bi-tag${l.setPrice ? '-fill' : ''}"></i> ${l.setPrice ? 'New price ✓' : 'Save price'}</button>` : '';
    return `<tr data-i="${i}" class="${i === flash ? 'qb-flash' : ''}">
      <td class="text-muted">${i + 1}</td>
      <td><div class="fw-semibold">${escHtml(l.name)}</div>
        <div class="small text-muted">${escHtml(l.pn)} · <span class="badge ${l.ptype === 'dealer' ? 'badge-soft-dealer' : 'badge-soft-secondary'}">${l.ptype === 'dealer' ? BIZ.dealer : 'Retail'}</span>${l.qty > l.stock ? ' <span class="text-danger"><i class="bi bi-exclamation-triangle"></i> stock ' + (+l.stock) + '</span>' : ''}${sp}${offerBadge(l)}</div>
        ${hasSerial(l) ? `<div class="sn-slot" data-sn="${i}"></div>` : ''}</td>
      <td><div class="input-group input-group-sm qb-lqty"><button class="btn btn-outline-secondary" type="button" data-q="-1">−</button>
        <input class="form-control text-center" value="${+l.qty}" data-f="qty" inputmode="decimal"><button class="btn btn-outline-secondary" type="button" data-q="1">+</button></div></td>
      <td><input class="form-control form-control-sm num" value="${l.rate}" data-f="rate" inputmode="decimal"></td>
      <td class="num fw-semibold" data-amt>${money(c.amt)}</td>
      <td><button type="button" class="btn btn-sm btn-link text-danger p-0" data-del title="Remove"><i class="bi bi-trash"></i></button></td></tr>`;
  }).join('');
  $('qbEmpty').classList.toggle('d-none', S.lines.length > 0);
  // serial numbers (battery …): a box under each such line, kept in the line itself (redrawn with the rows)
  snBoxes = [];
  if (window.SerialBox) body.querySelectorAll('[data-sn]').forEach(slot => {
    const i = +slot.dataset.sn, l = S.lines[i];
    snBoxes[i] = SerialBox(slot, { mode: 'sale', itemId: l.item_id, must: !!(l.item && +l.item.has_serial === 1), name: () => l.name, value: l.serials || '', qty: () => l.qty, onChange: t => { l.serials = t; saveDraft(); } });
  });
  renderTotals();
  saveDraft();
}
const hasSerial = l => !!(l.item && (+l.item.has_serial === 1 || window.SN_ALL)) || !!l.serials;
let snBoxes = [];
function renderTotals() {
  const t = totals(), n = S.lines.length, units = S.lines.reduce((a, l) => a + l.qty, 0);
  $('qbCount').textContent = n;
  $('qbTotal').textContent = rupee(t.total);
  $('qbTotalSub').textContent = `${n} item${n === 1 ? '' : 's'} · ${+round2(units)} qty`;
  $('qbTaxable').textContent = money(t.taxable);
  $('qbTax').textContent = money(t.tax);
  $('qbTaxLabel').textContent = interstate() ? 'IGST' : 'GST (CGST + SGST)';
  document.querySelectorAll('.qb-gst').forEach(el => el.classList.toggle('d-none', S.type !== 'gst'));
  $('qbRound').textContent = money(t.round);
  // payment
  $('qbModes').querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.mode === S.mode));
  if (qbAcc && qbAcc.mode !== S.mode) { qbAcc.mode = S.mode; qbAcc.sync(); }
  const paid = S.paid === null ? (S.mode === 'Credit' ? 0 : t.total) : Math.min(num(S.paid), t.total);
  if (document.activeElement !== $('qbPaid')) $('qbPaid').value = S.paid === null ? paid : S.paid;
  const due = t.total - paid;
  let after = '';
  if (S.cust && !isDirect() && S.cust.balance !== undefined) {
    const extra = Math.max(0, round2(num(S.paid) - t.total)), prev = num(S.cust.balance);
    const toOld = Math.min(extra, Math.max(0, prev)), over = round2(extra - toOld), next = prev + due - toOld;   // more than the bill: to the old balance
    after = `Old balance ${rupee(prev)} → <strong class="${next > 0.5 ? 'text-danger' : 'text-success'}">new balance ${rupee(next)}</strong>`
      + (toOld > 0 ? `<br>${rupee(toOld)} extra goes to the old balance.` : '')
      + (over > 0 ? `<br><span class="text-danger">${rupee(over)} is more than everything owed: give it back as change.</span>` : '');
  } else if (due > 0.5) {
    after = `<span class="text-danger">${rupee(due)} will be on credit</span>`;
  }
  if (!S.cust && due > 0.5 && !S.newCust.name.trim()) after += '<br><span class="text-danger">Enter the new customer\'s name for a credit bill.</span>';
  $('qbAfter').innerHTML = after;
  // what the bill becomes
  const dayBill = S.type === 'gst' && S.cust && (isDirect() || (S.cust.day_bill == 1 && !String(S.cust.gstin || '').trim()));
  $('qbDocNote').innerHTML = dayBill ? '<span class="badge badge-soft-warning">Day bill</span> Saved as a receipt (26A, 26B…) — merged into one GST bill when the day is closed.'
    : (S.type === 'gst' ? 'GST tax invoice' + (interstate() ? ' · IGST (inter-state)' : '') : 'Cash bill — no GST');
  $('qbSave').disabled = n === 0;
}

// line edits
$('qbBody').addEventListener('input', ev => {
  const tr = ev.target.closest('tr'), l = S.lines[+tr.dataset.i], f = ev.target.dataset.f;
  if (!l || !f) return;
  l[f] = num(ev.target.value);
  if (f === 'rate') l.auto = false;
  tr.querySelector('[data-amt]').textContent = money(lineCalc(l).amt);
  if (f === 'qty' && snBoxes[+tr.dataset.i]) snBoxes[+tr.dataset.i].refresh();   // serial counter "2 / 4"
  renderTotals(); saveDraft();
});
$('qbBody').addEventListener('click', ev => {
  if (ev.target.closest('.sn-box')) return;   // the serial box handles its own clicks
  const tr = ev.target.closest('tr'); if (!tr) return;
  const i = +tr.dataset.i, b = ev.target.closest('button'); if (!b) return;
  if (b.hasAttribute('data-del')) S.lines.splice(i, 1);
  else if (b.hasAttribute('data-sp')) S.lines[i].setPrice = !S.lines[i].setPrice;
  else if (b.dataset.q) S.lines[i].qty = Math.max(1, round2(S.lines[i].qty + +b.dataset.q));
  render();
});
$('qbBody').addEventListener('change', ev => { if (ev.target.dataset.f === 'rate') render(); });   // show / hide "Save price"
$('qbBody').addEventListener('keydown', ev => { if (ev.key === 'Enter') { ev.preventDefault(); ev.target.blur(); $('qbQ').focus(); } });
$('qbClear').onclick = () => { if (S.lines.length && confirm('Remove all items from this bill?')) { S.lines = []; S.extra = 0; S.paid = null; $('qbExtra').value = 0; render(); $('qbQ').focus(); } };
$('qbExtra').addEventListener('input', e => { S.extra = num(e.target.value); renderTotals(); saveDraft(); });
$('qbPaid').addEventListener('input', e => { S.paid = e.target.value; renderTotals(); saveDraft(); });
$('qbPaidFull').onclick = () => { S.paid = null; if (S.mode === 'Credit') S.mode = 'Cash'; renderTotals(); saveDraft(); };
$('qbModes').querySelectorAll('button').forEach(b => b.onclick = () => { S.mode = b.dataset.mode; S.paid = null; renderTotals(); saveDraft(); });

// bill type & GST-inclusive switch: auto-priced lines re-priced from the item, typed rates converted
function switchPricing(apply) {
  const was = incl(); apply(); const now = incl();
  if (was !== now) S.lines.forEach(l => {
    if (l.auto) l.rate = priceFor(l.item, l.ptype, now);
    else { const f = 1 + l.gst / 100; l.rate = round2(now ? l.rate * f : l.rate / f); }
  });
  render();
}
document.querySelectorAll('[name=qbType]').forEach(r => r.addEventListener('change', () => switchPricing(() => { S.type = r.value; })));
$('qbIncl').addEventListener('change', e => switchPricing(() => { S.inclPref = e.target.checked; try { localStorage.setItem('vendhan.billInclGst', S.inclPref ? '1' : '0'); } catch (x) {} }));

// ------------------------------------------------------------------ save
function saveBill(e, paidFor) {
  if (!CAN['bills.create']) { alert('Your role may not save bills. Ask the admin to allow "Save new bills".'); return; }
  if (!S.lines.length) { $('qbQ').focus(); return; }
  if (!S.cust && !S.newCust.name.trim()) { $('qbNewName').classList.add('is-invalid'); $('qbNewName').focus(); return; }
  if (window.serialsOk && !serialsOk($('qbBody'))) return;
  const t = totals(), f = $('qbForm');
  const paid = S.paid === null ? (S.mode === 'Credit' ? 0 : t.total) : num(S.paid);   // more than the bill: the server takes the extra to the old balance
  if (!paidFor && S.cust && !isDirect() && window.uaPaidFor) return uaPaidFor(paid, t.total, num(S.cust.balance), k => saveBill(null, k));   // old dues: what is this money for?
  const add = (name, value) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = value; f.appendChild(i); };
  f.querySelectorAll('input:not([name=_csrf]):not([name=after])').forEach(i => i.remove());
  add('invoice_type', S.type);
  add('invoice_date', <?= json_encode(today()) ?>);
  if (incl()) add('prices_include_gst', '1');
  if (interstate()) add('is_interstate', '1');
  if (S.cust) add('customer_id', S.cust.id);
  else { add('customer_name', S.newCust.name.trim()); add('customer_phone', S.newCust.phone.trim()); add('save_customer', '1'); }
  if (isDirect()) add('customer_note', S.note);
  S.lines.forEach(l => {
    add('item_id[]', l.item_id); add('pn[]', l.pn); add('desc[]', l.name); add('hsn[]', l.hsn);
    add('qty[]', l.qty); add('rate[]', l.rate); add('disc[]', 0); add('gst[]', l.gst);
    add('set_price[]', l.setPrice ? l.ptype : '');
    add('serials[]', l.serials || '');
  });
  add('extra_discount', num(S.extra));
  add('paid_amount', paid);
  add('paid_for', paidFor || 'bill');
  add('payment_mode', S.mode === 'Credit' && paid > 0 ? 'Cash' : S.mode);
  if (S.acc) add('account_id', S.acc);
  $('qbSave').disabled = true;
  $('qbSave').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
  f.submit();
}
$('qbSave').onclick = saveBill;
let qbAcc = null;   // UPI: received in the merchant QR or the bank account (money_acc.js, loaded after this script)
addEventListener('DOMContentLoaded', () => { const i = JSON.parse($('qbAcc').dataset.info || 'null'); if (i && i.qr.length) { qbAcc = maBill($('qbAcc'), i, { mode: () => S.mode, pick: v => { S.acc = v; } }); qbAcc.mode = S.mode; } });

// ------------------------------------------------------------------ print the bill just saved
// Same format choice as the bill page: day-bill receipts on the 80 mm receipt, other bills as last chosen there
// (its "Receipt" switch, localStorage billAsReceipt), else the A4 GST invoice. Its "QR" switch (billShowQr) too.
const noQr = () => { try { return localStorage.getItem('billShowQr') === '0' ? '&noqr=1' : ''; } catch (e) { return ''; } };
function printSaved() {
  let receipt = SAVED_DAYBILL;
  if (!receipt) { try { receipt = localStorage.getItem('billAsReceipt') === '1'; } catch (e) {} }
  const src = SAVED_PDF + (receipt ? '&fmt=receipt' : '') + noQr();
  let f = $('qbPrintFrame');
  if (f && f.dataset.src === src) { try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.open(src, '_blank'); } return; }
  if (f) f.remove();
  f = document.createElement('iframe');
  f.id = 'qbPrintFrame'; f.dataset.src = src;
  f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
  f.src = src;
  f.onload = () => setTimeout(() => {
    try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.open(src, '_blank'); }
    $('qbQ').focus();   // after printing, ready for the next bill
  }, 300);
  document.body.appendChild(f);
}
if (SAVED_PDF) {
  let receipt = SAVED_DAYBILL;
  if (!receipt) { try { receipt = localStorage.getItem('billAsReceipt') === '1'; } catch (e) {} }
  $('qbPrintFmt').textContent = receipt ? '(receipt)' : '(A4)';
  $('qbPrint').onclick = printSaved;
  document.querySelectorAll('.js-qr').forEach(a => { a.href += noQr(); });
  // print dialog opens by itself once — a page refresh must not print the bill again
  const key = 'vendhan.qbPrinted';
  let done = false;
  try { done = sessionStorage.getItem(key) === SAVED_PDF; sessionStorage.setItem(key, SAVED_PDF); } catch (e) {}
  if (!done) printSaved();
}

// ------------------------------------------------------------------ full screen
// Browser full screen + hide the sidebar / top bar so the whole screen is the bill. Esc (or the button) leaves it.
const fsActive = () => !!document.fullscreenElement;
function syncFull() {
  const on = fsActive();
  document.body.classList.toggle('qb-full', on);
  $('qbFull').querySelector('i').className = on ? 'bi bi-fullscreen-exit' : 'bi bi-arrows-fullscreen';
  $('qbFull').querySelector('span').textContent = on ? 'Exit full screen' : 'Full screen';
}
function toggleFull() {
  const p = fsActive() ? document.exitFullscreen() : document.documentElement.requestFullscreen();
  Promise.resolve(p).catch(() => {}).finally(() => $('qbQ').focus());
}
if (!document.documentElement.requestFullscreen) $('qbFull').classList.add('d-none');
$('qbFull').addEventListener('click', toggleFull);
document.addEventListener('fullscreenchange', syncFull);

// ------------------------------------------------------------------ keyboard
document.addEventListener('keydown', ev => {
  if (pop || document.querySelector('.modal.show')) return;   // quick add product form is open
  if ((ev.key === 'F9' || ev.key === 'F11') && document.documentElement.requestFullscreen) { ev.preventDefault(); toggleFull(); }
  else if (ev.key === 'F2') { ev.preventDefault(); $('qbQ').focus(); $('qbQ').select(); }
  else if (ev.key === 'F4') { ev.preventDefault(); $('qbCustQ').focus(); $('qbCustQ').select(); }
  else if ((ev.ctrlKey || ev.metaKey) && ev.key === 'Enter') { ev.preventDefault(); saveBill(); }
});

// ------------------------------------------------------------------ voice control (Premium, assets/js/voice.js)
// A spoken bill: customer, lines, payment, discount — filled in like typing them; saved only when "save" was said.
window.QB_voice = async (r) => {
  if (r.customer && r.customer.id && !(S.cust && S.cust.id === r.customer.id)) {
    try { await setCustomer(await (await fetch(BASE_URL + 'admin/api/customer_search.php?id=' + r.customer.id)).json()); } catch (e) {}
  }
  let last = -1;
  (r.lines || []).forEach(v => {
    const it = v.item, ptype = defaultPtype(), rate = v.rate != null ? +v.rate : priceFor(it, ptype, incl());
    const same = S.lines.find(l => l.item_id == it.id && l.ptype === ptype && Math.abs(l.rate - rate) < 0.005);
    const sn = v.serial ? String(v.serial).trim() : '';
    if (same) {
      same.qty = round2(same.qty + +v.qty);
      if (sn) same.serials = (same.serials ? same.serials + '\n' : '') + sn;
      last = S.lines.indexOf(same);
    } else {
      S.lines.push({ item_id: it.id, pn: it.part_number, name: it.name, hsn: it.hsn_code || '', gst: num(it.gst_rate), stock: num(it.stock_qty), unit: it.unit || '',
                     item: it, qty: +v.qty, rate, ptype, auto: v.rate == null, setPrice: false, serials: sn });
      last = S.lines.length - 1;
    }
  });
  if (r.payment) { S.mode = r.payment; S.paid = null; }
  if (r.discount != null && r.discount !== '') { S.extra = num(r.discount); $('qbExtra').value = S.extra; }
  const sv = $('qbSaved'); if (sv && (r.lines || []).length) sv.remove();
  render(last);
  if (r.save) {
    if (!S.lines.length) { alert('There is nothing on the bill to save yet.'); return; }
    saveBill();
  }
};
// a spoken bill started on another page: fill it in now
try {
  const vb = sessionStorage.getItem('vendhan.voiceBill');
  if (vb) { sessionStorage.removeItem('vendhan.voiceBill'); setTimeout(() => window.QB_voice(JSON.parse(vb)), 300); }
} catch (e) {}

$('qbExtra').value = S.extra;
document.querySelector(`[name=qbType][value="${S.type}"]`).checked = true;
renderCustomer();
render();
if (!window.SerialBox) document.addEventListener('DOMContentLoaded', () => render());   // serial boxes (assets/js/serials.js loads deferred)
loadDues();   // restored draft: refresh the customer's dues
$('qbQ').focus();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
