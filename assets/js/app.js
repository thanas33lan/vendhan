// Words that differ between a grocery and a spare-parts shop (set by includes/header.php; defaults = spare parts)
window.BIZ = Object.assign({ dealer: 'Dealer', retail: 'Retail', code: 'Part No.', item: 'Item', mfr_code: 'Part no.', unit: 'Nos', gst: 18, example_item: 'e.g. BRAKE SHOE SPLENDOR' }, window.BIZ || {});
// Vendhan billing - shared UI helpers

function money(n) {
  return (Math.round((parseFloat(n) || 0) * 100) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

// App-wide date display: "2026-08-25" (or a Date) -> "25-Aug-2026" (same as PHP date('d-M-Y'))
const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
/** "today", "yesterday", "12 days ago", "in 3 days" (same words as days_ago() in includes/functions.php). */
function daysAgo(d) {
  if (!d) return '';
  const t = new Date(), n = Math.round((Date.UTC(t.getFullYear(), t.getMonth(), t.getDate()) - Date.parse(String(d).slice(0, 10))) / 864e5);
  return n === 0 ? 'today' : n === 1 ? 'yesterday' : n > 1 ? n + ' days ago' : n === -1 ? 'tomorrow' : 'in ' + -n + ' days';
}
function fmtDate(d) {
  if (!d) return '';
  if (d instanceof Date) return String(d.getDate()).padStart(2, '0') + '-' + MONTHS_SHORT[d.getMonth()] + '-' + d.getFullYear();
  const m = String(d).match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? m[3] + '-' + MONTHS_SHORT[+m[2] - 1] + '-' + m[1] : String(d);
}

function escHtml(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// Live item search -> fills a row. Used on billing / quotation / purchase screens.
// The result list is attached to <body> with position:fixed, so it floats above everything and is never
// clipped by the scrolling .table-responsive around the line items. Keyboard: ↑ ↓ to move, Enter to pick, Esc to close.
// The last entry is "+ Add new product" (opts.quickAdd !== false): opens quickAddItem() and picks the new product.
function attachItemSearch(input, onPick, opts = {}) {
  const quickAdd = opts.quickAdd !== false && (typeof CAN === 'undefined' || CAN['items.create'] !== false);
  let box = null, active = -1, seq = 0;
  const close = () => { if (box) { box.remove(); box = null; active = -1; } };
  const place = () => {
    if (!box) return;
    const r = input.getBoundingClientRect();
    if (r.bottom < 0 || r.top > window.innerHeight) { close(); return; }   // row scrolled out of view
    const below = window.innerHeight - r.bottom - 8, above = r.top - 8;
    const up = below < 220 && above > below;                               // not enough room below -> open upwards
    box.style.left = Math.max(4, Math.min(r.left, window.innerWidth - box.offsetWidth - 4)) + 'px';
    box.style.maxHeight = Math.max(160, Math.min(340, up ? above : below)) + 'px';
    box.style.top = up ? '' : (r.bottom + 2) + 'px';
    box.style.bottom = up ? (window.innerHeight - r.top + 2) + 'px' : '';
  };
  const highlight = i => {
    const items = box ? box.querySelectorAll('button') : [];
    if (!items.length) return;
    active = (i + items.length) % items.length;
    [...items].forEach((el, k) => el.classList.toggle('active', k === active));
    items[active].scrollIntoView({ block: 'nearest' });
  };
  input.setAttribute('autocomplete', 'off');
  input.addEventListener('input', async () => {
    const term = input.value.trim(), my = ++seq;
    if (term.length < 2) { close(); return; }
    let rows;
    try { rows = await (await fetch(BASE_URL + 'admin/api/item_search.php?q=' + encodeURIComponent(term))).json(); } catch { return; }
    if (my !== seq) return;            // a newer search already started; ignore this older answer
    close();
    if (!rows.length && !quickAdd) return;
    box = document.createElement('div');
    box.className = 'list-group shadow item-search-results';
    if (!rows.length) {
      const none = document.createElement('div');
      none.className = 'list-group-item small text-muted qa-none';
      none.innerHTML = `<i class="bi bi-search"></i> No product found for “${escHtml(term)}”`;
      box.appendChild(none);
    }
    rows.forEach(r => {
      const wg = n => (parseFloat(n) || 0) * (1 + (parseFloat(r.gst_rate) || 0) / 100);   // prices with GST, so they can be compared
      const a = document.createElement('button');
      a.type = 'button';
      a.className = 'list-group-item list-group-item-action';
      a.innerHTML = `<strong>${escHtml(r.part_number)}</strong>${r.mfr_part_no ? ' <span class="text-muted">[' + escHtml(r.mfr_part_no) + ']</span>' : ''} — ${escHtml(r.name)} <span class="text-muted">(${escHtml(r.brand || '')})</span>
        <br><small>Stock: ${escHtml(r.stock_qty)} · MRP ₹${money(r.mrp)} · Retail ₹${money(wg(r.sale_price))}${parseFloat(r.dealer_price) > 0 ? ' · ' + BIZ.dealer + ' ₹' + money(wg(r.dealer_price)) : ''}${r.purchase_price !== undefined ? ' · Purchase ₹' + money(wg(r.purchase_price)) : ''} · with GST ${escHtml(+r.gst_rate)}%</small>`;
      a.addEventListener('mousedown', ev => ev.preventDefault());   // keep focus in the input
      a.onclick = () => { onPick(r); close(); };
      box.appendChild(a);
    });
    if (quickAdd) {
      const a = document.createElement('button');
      a.type = 'button';
      a.className = 'list-group-item list-group-item-action qa-add-btn';
      a.innerHTML = `<i class="bi bi-plus-circle-fill"></i><span>Add new product “<strong>${escHtml(term)}</strong>”</span><kbd>Enter</kbd>`;
      a.addEventListener('mousedown', ev => ev.preventDefault());
      a.onclick = () => { close(); quickAddItem(term, r => { onPick(r); input.focus(); }); };
      box.appendChild(a);
      if (!rows.length) { active = 0; a.classList.add('active'); }   // only choice: Enter = add it
    }
    document.body.appendChild(box);
    place();
  });
  input.addEventListener('keydown', ev => {
    if (!box) return;
    const items = [...box.querySelectorAll('button')];
    if (ev.key === 'ArrowDown') { ev.preventDefault(); highlight(active + 1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); highlight(active - 1); }
    else if (ev.key === 'Enter') { ev.preventDefault(); items[Math.max(0, active)]?.click(); }   // never submits the bill
    else if (ev.key === 'Escape') { close(); }
  });
  input.addEventListener('blur', () => setTimeout(close, 150));
  // opts.pickOnLeave(): true while the line has no product yet — a code typed / scanned and left with Tab or a click
  // (without picking from the list) is picked when it matches exactly one product's part no. / mfr part no. / barcode
  if (opts.pickOnLeave) input.addEventListener('change', async () => {
    const term = input.value.trim();
    if (term.length < 2 || !opts.pickOnLeave()) return;
    let rows;
    try { rows = await (await fetch(BASE_URL + 'admin/api/item_search.php?q=' + encodeURIComponent(term))).json(); } catch { return; }
    if (input.value.trim() !== term || !opts.pickOnLeave()) return;   // typed on meanwhile, or picked from the list
    const T = term.toUpperCase();
    const exact = rows.filter(r => [r.part_number, r.mfr_part_no, r.barcode].some(c => c && String(c).toUpperCase() === T));
    if (exact.length === 1) { onPick(exact[0]); close(); }
  });
  window.addEventListener('resize', place);
  document.addEventListener('scroll', place, true);   // capture: also catches the table's own horizontal scroll
}

// ---------------------------------------------------------------- quick add product
// Small form (Bootstrap modal) to create a product that is not in stock yet, straight from a search box.
// term = what was typed: a code-like term (no spaces, has a digit) goes to Part No., anything else to Name.
// onCreated(item) gets the new product in the same shape as api/item_search.php rows.
// opts.forBill (Quick Bill): the form also asks the qty for this bill and how many are in the shop now (= opening
// stock), keeps the optional fields folded under "More details", and calls onCreated(item, {qty}).
let qaMeta = null;
function quickAddItem(term, onCreated, opts = {}) {
  let el = document.getElementById('qaModal');
  if (!el) {
    el = document.createElement('div');
    el.className = 'modal fade'; el.id = 'qaModal'; el.tabIndex = -1;
    el.innerHTML = `
<div class="modal-dialog modal-dialog-centered modal-lg"><form class="modal-content qa-form" autocomplete="off" novalidate>
  <div class="modal-header qa-head">
    <div><h5 class="modal-title"><i class="bi bi-box-seam"></i> Quick add product</h5>
      <div class="small qa-sub">Not in stock yet? Save it here and it goes straight onto your bill.</div></div>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
  </div>
  <div class="modal-body">
    <div class="alert alert-danger py-2 small d-none qa-err"></div>
    <div class="row g-2">
      <div class="col-md-8"><label class="form-label">Product name <span class="text-danger">*</span></label>
        <input class="form-control" name="name" maxlength="200" required placeholder="${BIZ.example_item}"></div>
      <div class="col-md-4 qa-opt"><label class="form-label">${BIZ.mfr_code} <span class="text-muted small">(optional)</span></label>
        <input class="form-control" name="mfr_part_no" maxlength="80" placeholder="optional"></div>
      <div class="col-6 col-md-4 qa-opt"><label class="form-label">Brand</label><input class="form-control" name="brand" list="qaBrands" maxlength="80"></div>
      <div class="col-6 col-md-4 qa-opt"><label class="form-label">Category</label><input class="form-control" name="category" list="qaCats" maxlength="80"></div>
      <div class="col-6 col-md-2"><label class="form-label">GST %</label><select class="form-select" name="gst_rate">
        ${[0, 5, 12, 18, 28].map(g => '<option' + (g == BIZ.gst ? ' selected' : '') + '>' + g + '</option>').join('')}</select></div>
      <div class="col-6 col-md-2 qa-opt"><label class="form-label">Unit</label><input class="form-control" name="unit" list="qaUnits" value="${BIZ.unit}" maxlength="20"></div>
    </div>
    <div class="qa-prices mt-3">
      <div class="d-flex align-items-center mb-2">
        <span class="fw-semibold me-auto"><i class="bi bi-tags"></i> Prices</span>
        <div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" id="qaIncl" name="incl" value="1" checked>
          <label class="form-check-label small" for="qaIncl">Prices include GST</label></div>
      </div>
      <div class="row g-2">
        <div class="col-6 col-md-3"><label class="form-label">Retail price ₹ <span class="text-danger">*</span></label><input class="form-control num" name="sale_price" inputmode="decimal" required></div>
        <div class="col-6 col-md-3 qa-opt"><label class="form-label">${BIZ.dealer} price ₹</label><input class="form-control num" name="dealer_price" inputmode="decimal" placeholder="same as retail"></div>
        <div class="col-6 col-md-3 qa-opt"><label class="form-label">MRP ₹</label><input class="form-control num" name="mrp" inputmode="decimal"></div>
        <div class="col-6 col-md-3 qa-opt"><label class="form-label">Purchase price ₹</label><input class="form-control num" name="purchase_price" inputmode="decimal"></div>
      </div>
    </div>
    <div class="qa-bill mt-3">
      <div class="fw-semibold mb-2"><i class="bi bi-cart-check"></i> For this bill</div>
      <div class="row g-2 align-items-end">
        <div class="col-6 col-md-3"><label class="form-label">Qty to bill <span class="text-danger">*</span></label>
          <input class="form-control num" name="bill_qty" value="1" inputmode="decimal"></div>
        <div class="col-6 col-md-4"><label class="form-label">How many in your shop now? <span class="text-danger">*</span></label>
          <input class="form-control num" name="have_qty" inputmode="decimal" placeholder="count incl. this sale"></div>
        <div class="col-md-5 d-flex flex-wrap gap-1 pb-1">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-have="qty">Only these</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-have="0">None — ordering it</button>
        </div>
      </div>
      <div class="small mt-2 qa-have-hint text-muted"></div>
    </div>
    <button type="button" class="btn btn-link btn-sm px-0 mt-2 qa-more-btn"><i class="bi bi-chevron-down"></i> More details <span class="text-muted">(part no., brand, dealer price, MRP, HSN…)</span></button>
    <div class="row g-2 mt-1">
      <div class="col-6 col-md-3 qa-opt"><label class="form-label">HSN code</label><input class="form-control" name="hsn_code" maxlength="20" inputmode="numeric"></div>
      <div class="col-6 col-md-3 qa-nobill"><label class="form-label">Opening stock</label><input class="form-control num" name="opening_qty" value="0" inputmode="decimal"></div>
      <div class="col-md-6 small text-muted d-flex align-items-end pb-1 qa-nobill"><span><i class="bi bi-info-circle"></i> Leave stock 0 if you don't have it now — you can still bill it. A part no. like VEN… is made automatically.</span></div>
    </div>
    <datalist id="qaBrands"></datalist><datalist id="qaCats"></datalist><datalist id="qaUnits"></datalist>
  </div>
  <div class="modal-footer">
    <span class="small text-muted me-auto d-none d-md-inline"><kbd>Enter</kbd> save · <kbd>Esc</kbd> cancel</span>
    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
    <button type="submit" class="btn btn-primary qa-save"><i class="bi bi-check-lg"></i> Save &amp; add to bill</button>
  </div>
</form></div>`;
    document.body.appendChild(el);
    const f = el.querySelector('form');
    f.incl.checked = true;   // a new product always starts with prices including GST (switch off for this one if needed)
    el.addEventListener('shown.bs.modal', () => { const t = f.elements.name.value ? f.sale_price : f.elements.name; t.focus(); t.select(); });
    f.querySelector('.qa-more-btn').onclick = () => f.classList.toggle('show-more');
    const haveHint = () => {
      const q = parseFloat(f.bill_qty.value) || 0, h = f.have_qty.value.trim(), n = parseFloat(h), u = f.unit.value || 'Nos', box = f.querySelector('.qa-have-hint');
      box.className = 'small mt-2 qa-have-hint';
      if (h === '' || isNaN(n)) { box.classList.add('text-muted'); box.innerHTML = '<i class="bi bi-info-circle"></i> Count the pieces in your shop, including the ones you are selling now.'; return; }
      const left = Math.round((n - q) * 100) / 100;
      if (left >= 0) { box.classList.add('text-success'); box.innerHTML = `<i class="bi bi-check-circle"></i> After this bill <strong>${left} ${escHtml(u)}</strong> left in stock.`; }
      else { box.classList.add('text-danger'); box.innerHTML = `<i class="bi bi-exclamation-triangle"></i> You are billing ${q} but have ${n} — stock will show <strong>${left}</strong> until you enter a purchase.`; }
    };
    f.querySelectorAll('[data-have]').forEach(b => b.onclick = () => { f.have_qty.value = b.dataset.have === 'qty' ? (f.bill_qty.value || 1) : '0'; f.have_qty.classList.remove('is-invalid'); haveHint(); f.querySelector('.qa-save').focus(); });
    [f.bill_qty, f.have_qty, f.unit].forEach(i => i.addEventListener('input', haveHint));
    el._haveHint = haveHint;
    f.addEventListener('submit', async ev => {
      ev.preventDefault();
      const err = f.querySelector('.qa-err'), btn = f.querySelector('.qa-save');
      const bill = f.classList.contains('bill-mode');
      const need = bill ? [f.elements.name, f.sale_price, f.bill_qty, f.have_qty] : [f.elements.name, f.sale_price];
      const bad = need.find(i => !i.value.trim()
        || ((i === f.sale_price || i === f.bill_qty) && !(parseFloat(i.value) > 0))
        || (i === f.have_qty && !(parseFloat(i.value) >= 0)));
      need.forEach(i => i.classList.toggle('is-invalid', i === bad));
      if (bad) { if (bad.closest('.qa-opt')) f.classList.add('show-more'); bad.focus(); return; }
      if (bill) f.opening_qty.value = f.have_qty.value;   // what they have now = opening stock; the bill then takes qty out
      btn.disabled = true; err.classList.add('d-none');
      const body = new FormData(f); body.append('_csrf', typeof CSRF !== 'undefined' ? CSRF : '');
      let res;
      try { res = await (await fetch(BASE_URL + 'admin/api/item_quick_add.php', { method: 'POST', body })).json(); }
      catch (e) { res = { ok: false, error: 'Could not reach the server. Check the connection and try again.' }; }
      btn.disabled = false;
      if (res.ok) { bootstrap.Modal.getInstance(el).hide(); el._onCreated && el._onCreated(res.item, bill ? { qty: parseFloat(f.bill_qty.value) } : null); return; }
      err.innerHTML = '<i class="bi bi-exclamation-triangle"></i> ' + escHtml(res.error || 'Could not save.');
      if (res.existing) {
        const use = document.createElement('button');
        use.type = 'button'; use.className = 'btn btn-sm btn-outline-danger ms-2'; use.textContent = 'Use that product';
        use.onclick = () => { bootstrap.Modal.getInstance(el).hide(); el._onCreated && el._onCreated(res.existing); };
        err.appendChild(use);
      }
      err.classList.remove('d-none');
    });
  }
  const f = el.querySelector('form');
  f.reset(); f.unit.value = 'Nos'; f.gst_rate.value = '18'; f.opening_qty.value = '0';
  f.classList.toggle('bill-mode', !!opts.forBill); f.classList.remove('show-more');
  f.bill_qty.value = (opts.forBill && opts.forBill.qty) || 1; f.have_qty.value = '';
  el.querySelector('.qa-save').innerHTML = opts.forBill ? '<i class="bi bi-cart-plus"></i> Save &amp; add to bill' : '<i class="bi bi-check-lg"></i> Save &amp; add';
  f.incl.checked = true;   // a new product always starts with prices including GST (switch off for this one if needed)
  f.querySelectorAll('.is-invalid').forEach(i => i.classList.remove('is-invalid'));
  f.querySelector('.qa-err').classList.add('d-none');
  const t = String(term || '').trim();
  if (t && !/\s/.test(t) && /\d/.test(t)) { f.mfr_part_no.value = t.toUpperCase(); f.classList.add('show-more'); } else f.elements.name.value = t.toUpperCase();
  el._haveHint();
  el._onCreated = onCreated;
  if (!qaMeta) {
    qaMeta = fetch(BASE_URL + 'admin/api/item_quick_add.php?meta=1').then(r => r.json()).then(m => {
      const fill = (id, list) => { document.getElementById(id).innerHTML = (list || []).map(v => `<option value="${escHtml(v)}">`).join(''); };
      fill('qaBrands', m.brands); fill('qaCats', m.categories); fill('qaUnits', m.units);
    }).catch(() => { qaMeta = null; });
  }
  bootstrap.Modal.getOrCreateInstance(el).show();
}

// Retail / dealer pricing on bill & quotation forms.
// Stored item prices are before GST. Dealers get dealer_price when set, otherwise retail sale_price; if neither is set
// the MRP is used (MRP already includes GST). incl = the form's rates include GST.
const round2 = n => Math.round((n + Number.EPSILON) * 100) / 100;
function priceFor(r, type, incl = false) {
  const g = 1 + (parseFloat(r.gst_rate) || 0) / 100;
  const d = parseFloat(r.dealer_price) || 0, s = parseFloat(r.sale_price) || 0, m = parseFloat(r.mrp) || 0;
  const excl = type === 'dealer' && d > 0 ? d : s;
  if (excl > 0) return round2(incl ? excl * g : excl);
  return round2(incl ? m : m / g);
}
// HSN code as small text under a line's description (bill / quotation forms keep it in a hidden .hsn input)
function hsnNote(tr) {
  const h = tr.querySelector('.hsn'), n = tr.querySelector('.hsn-note');
  if (h && n) n.textContent = h.value.trim() ? 'HSN ' + h.value.trim() : '';
}
// Put an auto price on a line and remember the item, so a later customer / GST-mode change can re-price it.
function setAutoRate(tr, r, type, incl = false) {
  tr._item = r;
  const v = priceFor(r, type, incl);
  tr.querySelector('.rate').value = v;
  tr.dataset.autoRate = String(v);
}
// Re-price lines whose rate is still the automatic one (hand-typed rates are left alone). Returns how many changed.
function repriceLines(tbody, type, incl = false) {
  let n = 0;
  tbody.querySelectorAll('tr').forEach(tr => {
    if (!tr._item || !tr.querySelector('.iid').value) return;
    const rate = tr.querySelector('.rate');
    if (parseFloat(rate.value) !== parseFloat(tr.dataset.autoRate)) return;
    const v = priceFor(tr._item, type, incl);
    if (v !== parseFloat(rate.value)) { rate.value = v; n++; }
    tr.dataset.autoRate = String(v);
  });
  return n;
}

// Searchable dropdowns: add class "js-search" to any <select> with a long list (customers, suppliers, open bills).
// The original <select> stays in the form and still fires 'change', so page scripts keep working unchanged.
function makeSearchable(sel) {
  if (!window.TomSelect || sel.tomselect) return;
  new TomSelect(sel, {
    allowEmptyOption: true,          // keep "Walk-in / New", "General / On account" etc. selectable
    plugins: sel.multiple ? ['remove_button'] : [],   // pick many (Settings → Users → customers / suppliers): × on each
    maxOptions: null,                // show every match, not just the first 50
    // data-create="supplier": a name not in the list can be added — sent as "new:<name>", the server creates it
    create: sel.dataset.create ? input => ({ value: 'new:' + input.trim(), text: input.trim() + ' (new ' + sel.dataset.create + ')' }) : false,
    createFilter: input => input.trim().length > 0,
    searchField: ['text'],
    placeholder: sel.dataset.placeholder || 'Type to search…',
    render: {
      option: (d, escape) => '<div>' + escape(d.text) + (d.due ? '<div class="small ' + (d.owe === '1' ? 'text-danger' : 'text-success') + '" translate="no">' + escape(d.due) + '</div>' : '') + '</div>',   // balance and days (party_due_options())
      option_create: (data, escape) => '<div class="create"><i class="bi bi-plus-circle"></i> Add new ' + escape(sel.dataset.create || '') +
        ': <strong>' + escape(data.input) + '</strong></div>',
      no_results: sel.dataset.create ? () => null : () => '<div class="no-results">No match</div>',   // with "Add new" there is no dead end
    },
  });
}

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('select.js-search').forEach(makeSearchable);
  document.querySelectorAll('[data-confirm]').forEach(el => {
    el.addEventListener('click', ev => {
      if (!confirm(el.dataset.confirm)) ev.preventDefault();
    });
  });
});

// ---------------------------------------------------------------- date pickers (daterangepicker + moment)
// app.js loads in <head> (so page scripts can use money(), attachItemSearch() etc. right away);
// jQuery, moment and daterangepicker load at the end of <body>, so this part waits for the page.
document.addEventListener('DOMContentLoaded', function () {
  if (!window.jQuery || !jQuery.fn.daterangepicker || !window.moment) return;
  const $ = jQuery;
  const ISO = 'YYYY-MM-DD', SHOW = 'DD-MMM-YYYY';   // shown as 25-Aug-2026
  const fyStart = m => moment([m.month() >= 3 ? m.year() : m.year() - 1, 3, 1]);
  const ALL = 'All Dates';

  function rangePicker(el) {
    const $el = $(el), wrap = el.closest('.col-auto') || el.parentNode.parentNode;
    const hFrom = wrap.querySelector('input[name="from"]'), hTo = wrap.querySelector('input[name="to"]');
    const today = moment();
    const ranges = {   // same presets as date_preset() in includes/functions.php
      'Today': [today.clone(), today.clone()],
      'Yesterday': [today.clone().subtract(1, 'day'), today.clone().subtract(1, 'day')],
      'This Week': [today.clone().startOf('isoWeek'), today.clone()],
      'This Month': [today.clone().startOf('month'), today.clone()],
      'Last Month': [today.clone().subtract(1, 'month').startOf('month'), today.clone().subtract(1, 'month').endOf('month')],
      'Last 7 Days': [today.clone().subtract(6, 'days'), today.clone()],
      'Last 30 Days': [today.clone().subtract(29, 'days'), today.clone()],
      'This Quarter': [today.clone().startOf('quarter'), today.clone()],
      'This Financial Year': [fyStart(today), today.clone()],
      'Last Financial Year': [fyStart(today).subtract(1, 'year'), fyStart(today).subtract(1, 'day')],
    };
    ranges[ALL] = [moment('2000-01-01'), today.clone()];
    const f = el.dataset.from, t = el.dataset.to;
    $el.daterangepicker({
      startDate: f ? moment(f) : today.clone(), endDate: t ? moment(t) : today.clone(),
      ranges, alwaysShowCalendars: true, showDropdowns: true, autoUpdateInput: false,
      opens: el.getBoundingClientRect().left > window.innerWidth / 2 ? 'left' : 'right',
      linkedCalendars: false, locale: { format: SHOW, firstDay: 1, customRangeLabel: 'Custom Range' },
      parentEl: el.closest('.modal') || 'body',   // inside a modal: keep the popup in its focus trap
    });
    const show = (a, b) => a.isSame(b, 'day') ? a.format(SHOW) : a.format(SHOW) + ' – ' + b.format(SHOW);
    const submit = () => { const form = el.closest('form'); if (form) form.requestSubmit ? form.requestSubmit() : form.submit(); };
    $el.on('apply.daterangepicker', (ev, p) => {
      if (p.chosenLabel === ALL) { hFrom.value = ''; hTo.value = ''; el.value = 'All dates'; }
      else { hFrom.value = p.startDate.format(ISO); hTo.value = p.endDate.format(ISO); el.value = show(p.startDate, p.endDate); }
      submit();
    });
    // ‹ › step back / forward by the same length: whole months move by months (This month → last month), whole weeks by weeks, anything else by
    // its number of days (Today → yesterday, a 7-day range → the 7 days before). › never goes past today; All dates: no step.
    const steps = el.parentNode.querySelectorAll('.js-drstep');
    const stepRange = dir => {
      const a = moment(hFrom.value, ISO, true), b = moment(hTo.value, ISO, true);
      if (!a.isValid() || !b.isValid()) return null;
      if (a.isSame(b, 'day')) return [a.clone().add(dir, 'day'), b.clone().add(dir, 'day')];   // one day (Today on the 1st / a Monday too)
      const wholeMonths = a.date() === 1 && (b.isSame(b.clone().endOf('month'), 'day') || (dir < 0 && b.isSame(today, 'day') && a.isSame(b, 'month')));
      if (wholeMonths) {
        const n = b.clone().startOf('month').diff(a, 'months') + 1;
        const na = a.clone().add(dir * n, 'months');
        return [na, na.clone().add(n - 1, 'months').endOf('month')];
      }
      // whole weeks (Mon … Sun, or This week up to today) move by weeks
      if (a.isoWeekday() === 1 && (b.isoWeekday() === 7 || (dir < 0 && b.isSame(today, 'day') && a.isSame(b, 'isoWeek')))) {
        const n = b.clone().startOf('isoWeek').diff(a, 'weeks') + 1;
        const na = a.clone().add(dir * n, 'weeks');
        return [na, na.clone().add(n * 7 - 1, 'days')];
      }
      const days = b.diff(a, 'days') + 1;
      return [a.clone().add(dir * days, 'days'), b.clone().add(dir * days, 'days')];
    };
    steps.forEach(btn => {
      const dir = +btn.dataset.step, r = stepRange(dir);
      btn.disabled = !r || (dir > 0 && r[0].isAfter(today, 'day'));
      btn.addEventListener('click', () => {
        const s = stepRange(dir); if (!s) return;
        if (s[1].isAfter(today, 'day')) s[1] = today.clone();   // a month that has not ended yet: up to today
        hFrom.value = s[0].format(ISO); hTo.value = s[1].format(ISO); el.value = show(s[0], s[1]);
        submit();
      });
    });
  }

  // <input type="date"> -> same calendar, shown as dd-mmm-yyyy (25-Aug-2026); the original input keeps the yyyy-mm-dd value and name.
  function singlePicker(inp) {
    const disp = document.createElement('input');
    disp.type = 'text'; disp.className = inp.className; disp.readOnly = true; disp.placeholder = 'dd-mmm-yyyy';
    disp.style.background = '#fff'; disp.style.cursor = 'pointer';
    const required = inp.required;
    inp.type = 'hidden'; inp.required = false;
    inp.after(disp);
    if ('optional' in inp.dataset) {   // optional date (data-optional): Backspace / Delete clears it
      disp.placeholder = 'dd-mmm-yyyy';
      disp.title = 'Backspace / Delete to clear';
      disp.addEventListener('keydown', ev => {
        if (ev.key === 'Backspace' || ev.key === 'Delete') { ev.preventDefault(); inp.value = ''; disp.value = ''; inp.dispatchEvent(new Event('change', { bubbles: true })); }
      });
    }
    const show = () => { disp.value = inp.value ? moment(inp.value, ISO).format(SHOW) : ''; };
    show();
    $(disp).daterangepicker({
      singleDatePicker: true, showDropdowns: true, autoApply: true, autoUpdateInput: false,
      startDate: inp.value ? moment(inp.value, ISO) : moment(), locale: { format: SHOW, firstDay: 1 },
    });
    $(disp).on('apply.daterangepicker', (ev, p) => {
      inp.value = p.startDate.format(ISO); show();
      inp.dispatchEvent(new Event('change', { bubbles: true }));
    });
    if (required) {
      inp.closest('form')?.addEventListener('submit', ev => {
        if (!inp.value) { ev.preventDefault(); disp.classList.add('is-invalid'); disp.focus(); }
      });
    }
  }

  document.querySelectorAll('.js-daterange').forEach(rangePicker);
  document.querySelectorAll('input[type="date"]:not([data-native])').forEach(singlePicker);
});

// ---------------------------------------------------------------- side menu groups
// Opening / closing a group changes the menu height: tell the menu's scroller (Hope UI smooth-scrollbar) to re-measure,
// and bring the opened group into view.
['shown.bs.collapse', 'hidden.bs.collapse'].forEach(ev => document.addEventListener(ev, e => {
  if (!e.target.classList.contains('sub-nav')) return;
  const body = document.querySelector('.sidebar .data-scrollbar');
  const sb = body && window.Scrollbar && window.Scrollbar.get(body);
  if (!sb) return;
  sb.update();
  if (ev === 'shown.bs.collapse') sb.scrollIntoView(e.target, { onlyScrollIfNeeded: true, offsetBottom: 12 });
}));
// the open group of the current page: make sure it is visible after load
document.addEventListener('DOMContentLoaded', () => setTimeout(() => {
  const open = document.querySelector('.sidebar .sub-nav.show .nav-link.active');
  const body = document.querySelector('.sidebar .data-scrollbar');
  const sb = open && body && window.Scrollbar && window.Scrollbar.get(body);
  if (sb) { sb.update(); sb.scrollIntoView(open, { onlyScrollIfNeeded: true, offsetBottom: 40 }); }
}, 300));

// ---------------------------------------------------------------- frozen action column
// Every table whose LAST column holds action buttons (edit, clone, delete, view …) keeps that column in view on the
// right when the table scrolls sideways (CSS .sticky-actions in app.css). Found automatically: the last header is
// empty or "no-sort"/"Action(s)", or the last body cells hold buttons. Opt out with data-no-sticky on the table.
function freezeActionColumns(root = document) {
  root.querySelectorAll('table').forEach(t => {
    if (t.classList.contains('sticky-actions') || t.matches('[data-no-sticky]') || t.closest('.doc-print, [data-no-sticky]')) return;
    const head = t.tHead && t.tHead.rows[t.tHead.rows.length - 1];
    if (head && head.cells.length < 2) return;
    const last = head && head.cells[head.cells.length - 1];
    if (last && last.colSpan > 1) return;
    const headSays = last && (last.textContent.trim() === '' || last.classList.contains('no-sort') || /^actions?$/i.test(last.textContent.trim()));
    const bodyRows = [...(t.tBodies[0]?.rows || [])].slice(0, 20);
    const bodySays = bodyRows.some(r => r.cells.length > 1 && r.cells[r.cells.length - 1].querySelector('a.btn, button, .btn, form'));
    if (head ? headSays && (bodySays || !bodyRows.length || last.textContent.trim() === '') : bodySays) t.classList.add('sticky-actions');
  });
}
// Three or more icon buttons in that column take too much room: they go into one ⋮ menu with their names (2026-12-25).
// The real buttons and forms are moved, so their links, confirms and handlers stay. Buttons with words on them stay outside.
function rowActionMenus(root = document) {
  const iconBtn = b => b.matches('a.btn, button.btn') && b.textContent.trim() === '' && !!b.querySelector('i') && !b.matches('.d-none, [data-bs-toggle="dropdown"], [data-row-acts]');
  const pick = cell => [...cell.children].filter(el => iconBtn(el) || (el.tagName === 'FORM' && !el.matches('.d-none')
    && [...el.children].every(c => c.matches('input[type=hidden]') || iconBtn(c)) && [...el.children].filter(iconBtn).length === 1));
  root.querySelectorAll('table.sticky-actions:not([data-no-actmenu])').forEach(t => {
    const rows = [...t.tBodies].flatMap(b => [...b.rows]).filter(r => r.cells.length > 1).map(r => [r.lastElementChild, pick(r.lastElementChild)]);
    if (!t.dataset.actmenu && !rows.some(([, a]) => a.length > 2)) return;
    t.dataset.actmenu = '1';
    rows.forEach(([cell, acts]) => {
      if (acts.length < 2 || cell.querySelector('[data-row-acts]')) return;
      const box = document.createElement('div'), menu = document.createElement('ul');
      box.className = 'dropdown d-inline-block';
      box.innerHTML = '<button type="button" class="btn btn-sm btn-outline-secondary" data-row-acts data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="Actions"><i class="bi bi-three-dots-vertical"></i></button>';
      menu.className = 'dropdown-menu dropdown-menu-end row-acts';
      acts.forEach(el => {
        const b = el.tagName === 'FORM' ? el.querySelector('.btn') : el, li = document.createElement('li'), s = document.createElement('span');
        s.textContent = (b.title || b.getAttribute('aria-label') || (b.querySelector('.bi-trash') ? 'Delete' : 'Open')).split(/ — | \(/)[0];
        if (b.classList.contains('btn-outline-danger')) b.classList.add('text-danger');
        [...b.classList].filter(c => /^btn(-|$)/.test(c)).forEach(c => b.classList.remove(c));
        b.classList.add('dropdown-item'); b.removeAttribute('title'); b.append(s);
        li.append(el); menu.append(li);
      });
      box.append(menu); cell.append(box);
    });
  });
}
// edge shadow only while the table is wider than its scroll box (.table-responsive)
const hscrollWatch = 'ResizeObserver' in window ? new ResizeObserver(es => es.forEach(e => {
  const box = e.target.tagName === 'TABLE' ? e.target.parentElement : e.target;
  box.classList.toggle('has-hscroll', box.scrollWidth > box.clientWidth + 1);
})) : null;
function freezeInit() {
  freezeActionColumns(); rowActionMenus();
  // watch the box (window resize) and the table (rows added / removed)
  if (hscrollWatch) document.querySelectorAll('.sticky-actions').forEach(t => {
    if (t.dataset.freezeWatched || !t.parentElement) return;
    t.dataset.freezeWatched = '1'; hscrollWatch.observe(t.parentElement); hscrollWatch.observe(t);
  });
}
window.vendhanFreezeInit = freezeInit;
document.addEventListener('DOMContentLoaded', () => {
  freezeInit();
  // tables put on the page later (live search, tabs filled by script, reports) are frozen too
  let pending = null;
  new MutationObserver(ms => {
    if (pending || !ms.some(m => [...m.addedNodes].some(n => n.nodeType === 1 && (n.matches('table, tbody, tr') || n.querySelector('table, tr'))))) return;
    pending = requestAnimationFrame(() => { pending = null; freezeInit(); });
  }).observe(document.body, { childList: true, subtree: true });
});

// ---------------------------------------------------------------- sidebar: Ctrl+B to collapse / open, remembered per browser
document.addEventListener('DOMContentLoaded', () => {
  const sb = document.querySelector('aside.sidebar');
  if (!sb) return;
  const btn = sb.querySelector('.sidebar-toggle');
  const sync = () => {
    const mini = sb.classList.contains('sidebar-mini');
    if (btn) {
      btn.dataset.hint = mini ? 'Open menu' : 'Collapse menu';
      btn.setAttribute('aria-label', btn.dataset.hint + (document.documentElement.hasAttribute('data-no-shortcuts') ? '' : ' (Ctrl+B)'));
    }
    // remember only the user's choice, not Hope UI's automatic collapse on small screens
    if (!sb.classList.contains('on-resize')) { try { localStorage.setItem('vendhan.sidebarMini', mini ? '1' : '0'); } catch (e) {} }
  };
  new MutationObserver(sync).observe(sb, { attributes: true, attributeFilter: ['class'] });
  sync();
  document.addEventListener('keydown', ev => {
    if (document.documentElement.hasAttribute('data-no-shortcuts')) return;   // Demo edition
    if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && !ev.altKey && (ev.key === 'b' || ev.key === 'B')) {
      ev.preventDefault();
      sb.classList.remove('on-resize');
      sb.classList.toggle('sidebar-mini');
    }
  });
});

// Live search: a <form data-live-search> filters as you type. The page is fetched again with the form's values and
// every [data-live="…"] block (result table, totals) is swapped for the new one — the search box keeps focus.
// Dropdown filters in the same form apply instantly too. Enter / the Search button still work without JS.
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('form[data-live-search]').forEach(form => {
    const q = form.querySelector('[name=q]');
    if (!q) return;
    let timer = null, ctrl = null, last = new URLSearchParams(new FormData(form)).toString();
    const run = async () => {
      const qs = new URLSearchParams(new FormData(form)).toString();
      if (qs === last) return;
      last = qs;
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      const url = location.pathname + (qs ? '?' + qs : '');
      form.classList.add('live-busy');
      try {
        const html = await (await fetch(url, { signal: ctrl.signal, headers: { 'X-Live-Search': '1' } })).text();
        const doc = new DOMParser().parseFromString(html, 'text/html');
        document.querySelectorAll('[data-live]').forEach(el => {
          const fresh = doc.querySelector('[data-live="' + el.dataset.live + '"]');
          if (fresh) el.replaceWith(document.importNode(fresh, true));
        });
        history.replaceState(null, '', url);
        if (window.vendhanSortInit) window.vendhanSortInit();
        if (window.vendhanPagerInit) window.vendhanPagerInit();
        if (window.vendhanFreezeInit) window.vendhanFreezeInit();   // the new table keeps its frozen action column
        const term = q.value.trim();
        if (term.length > 1) markLive(document.querySelector('[data-live="list"]'), term);
      } catch (e) {
        if (e.name !== 'AbortError') form.submit();   // fall back to a normal search
      } finally { form.classList.remove('live-busy'); }
    };
    q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 220); });
    q.addEventListener('keydown', e => { if (e.key === 'Escape' && q.value) { q.value = ''; run(); } });
    form.addEventListener('submit', e => { e.preventDefault(); clearTimeout(timer); last = null; run(); });
    form.querySelectorAll('select').forEach(s => { s.removeAttribute('onchange'); s.addEventListener('change', run); });
  });

  // highlight the typed text in the swapped-in results (text nodes only, not inside buttons)
  function markLive(root, term) {
    if (!root) return;
    const re = new RegExp(term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
    const walk = document.createTreeWalker(root.querySelector('tbody') || root, NodeFilter.SHOW_TEXT, {
      acceptNode: n => n.nodeValue.trim() && !n.parentNode.closest('.btn, mark, script') ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT });
    const nodes = []; while (walk.nextNode()) nodes.push(walk.currentNode);
    nodes.forEach(n => {
      if (!re.test(n.nodeValue)) return;
      re.lastIndex = 0;
      const span = document.createElement('span');
      span.innerHTML = escHtml(n.nodeValue).replace(new RegExp(escHtml(term).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi'), m => '<mark class="live-hit">' + m + '</mark>');
      n.replaceWith(...span.childNodes);
    });
  }
});

/* 🧮 on price fields (inputs with data-calc): type 390-30%+18% → 322.14 (each % on the amount so far), Apply puts it in the box.
   Same rule as calcEval() in the mobile app. */
function priceCalcEval(s) {
  const t = String(s).replace(/×/g, '*').replace(/÷/g, '/').replace(/[−–]/g, '-').replace(/,/g, '').match(/\d+(?:\.\d+)?%?|[-+*/()]/g) || [];
  let i = 0;
  const num = () => { const x = t[i++]; if (x === '-') return -num(); if (x === '(') { const v = sum(); i++; return v; } return x && x.endsWith('%') ? parseFloat(x) / 100 : parseFloat(x); };
  const prod = () => { let v = num(); while (t[i] === '*' || t[i] === '/') { const o = t[i++], w = num(); v = o === '*' ? v * w : v / w; } return v; };
  const sum = () => {
    let v = prod();
    while (t[i] === '+' || t[i] === '-') { const o = t[i++]; const pct = t[i] && t[i].endsWith('%') && !/[*/]/.test(t[i + 1] || ''); let w = prod(); if (pct) w = v * w; v = o === '+' ? v + w : v - w; }
    return v;
  };
  if (!t.length) return NaN;
  const v = sum();
  return Number.isFinite(v) ? Math.round(v * 100) / 100 : NaN;
}
function priceCalcOpen(inp, btn) {
  document.querySelectorAll('.pcalc-pop').forEach(p => p.remove());
  const pop = document.createElement('div');
  pop.className = 'pcalc-pop shadow';
  pop.innerHTML = `<div class="d-flex justify-content-between align-items-center mb-1"><b class="small">🧮 Work out the price</b>
      <button type="button" class="btn-close btn-sm" aria-label="Close"></button></div>
    <input type="text" class="form-control form-control-sm pc-in" autocomplete="off" placeholder="390-30%+18%">
    <div class="d-flex flex-wrap gap-1 my-2">${['-10%', '-20%', '-30%', '+5%', '+12%', '+18%', '+28%'].map(c => `<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-c="${c}">${c}</button>`).join('')}</div>
    <div class="d-flex align-items-center gap-2"><div class="pc-out fw-bold fs-5 flex-grow-1">—</div>
      <button type="button" class="btn btn-sm btn-primary pc-apply" disabled>Apply</button></div>
    <div class="text-muted" style="font-size:11px;margin-top:4px">Each % is on the amount so far · Enter = Apply · Esc = close</div>`;
  document.body.appendChild(pop);
  const r = btn.getBoundingClientRect(), w = 270;
  pop.style.top = (window.scrollY + r.bottom + 6) + 'px';
  pop.style.left = Math.max(8, Math.min(window.scrollX + r.right - w, window.scrollX + document.documentElement.clientWidth - w - 8)) + 'px';
  const box = pop.querySelector('.pc-in'), out = pop.querySelector('.pc-out'), ap = pop.querySelector('.pc-apply');
  box.value = inp.value && parseFloat(inp.value) ? inp.value : '';
  const show = () => { const v = priceCalcEval(box.value); out.textContent = Number.isNaN(v) ? '—' : '₹' + v.toLocaleString('en-IN', { maximumFractionDigits: 2 }); ap.disabled = Number.isNaN(v) || v < 0; return v; };
  const close = () => { pop.remove(); document.removeEventListener('mousedown', outside, true); };
  const apply = () => {
    const v = show(); if (Number.isNaN(v) || v < 0) return;
    inp.value = String(v);
    inp.dispatchEvent(new Event('input', { bubbles: true })); inp.dispatchEvent(new Event('change', { bubbles: true }));
    close(); inp.focus();
  };
  const outside = e => { if (!pop.contains(e.target) && e.target !== btn && !btn.contains(e.target)) close(); };
  document.addEventListener('mousedown', outside, true);
  box.addEventListener('input', show);
  box.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); apply(); } if (e.key === 'Escape') { e.preventDefault(); close(); } });
  pop.querySelectorAll('[data-c]').forEach(b => b.onclick = () => { if (box.value && !/[-+*/]$/.test(box.value)) { box.value += b.dataset.c; show(); } box.focus(); });
  pop.querySelector('.btn-close').onclick = close;
  ap.onclick = apply;
  show(); box.focus(); box.select();
}
function priceCalcFields(root) {
  (root || document).querySelectorAll('input[data-calc]:not([data-calcd])').forEach(inp => {
    if (inp.closest('template')) return;
    inp.dataset.calcd = '1';
    const w = document.createElement('span'); w.className = 'pcalc-wrap';
    inp.parentNode.insertBefore(w, inp); w.appendChild(inp);
    const b = document.createElement('button');
    b.type = 'button'; b.className = 'pcalc-btn'; b.title = 'Calculator (e.g. 390-30%+18%)'; b.tabIndex = -1; b.textContent = '🧮';
    b.onclick = e => { e.preventDefault(); priceCalcOpen(inp, b); };
    w.appendChild(b);
  });
}
document.addEventListener('DOMContentLoaded', () => {
  priceCalcFields();
  new MutationObserver(() => { if (document.querySelector('input[data-calc]:not([data-calcd])')) priceCalcFields(); }).observe(document.body, { childList: true, subtree: true });
});

/*
 * Purchase screens: prices are KEPT before GST (bill totals, GST returns and profit need that) but SHOWN and TYPED with GST.
 *   gstPrice(inp, gst, { both: true })
 * inp = the line's before-GST box (posted as it is), gst = its GST % box. Puts a "with GST" box in front of it; the before-GST
 * box stays small under it (both: true — for bills that print the rate before GST) or is hidden. Whichever was typed last is kept
 * when the GST % changes. Returns show(): call it from the screen's calc() — fills the box after a product is picked.
 */
function gstPrice(inp, gst, o = {}) {
  const num = v => parseFloat(String(v).replace(/,/g, '')) || 0, f = () => 1 + num(gst.value) / 100;
  const box = document.createElement('input');
  box.className = 'form-control form-control-sm num gst-in' + (inp.classList.contains('field-check') ? ' field-check' : '');
  box.inputMode = 'decimal'; box.setAttribute('aria-label', 'Price with GST');
  if (inp.hasAttribute('data-calc')) { box.setAttribute('data-calc', ''); inp.removeAttribute('data-calc'); }
  inp.before(box);
  let ex = null;
  if (o.both) { ex = document.createElement('label'); ex.className = 'gst-ex'; ex.innerHTML = '<span>before GST</span>'; inp.after(ex); ex.appendChild(inp); inp.classList.remove('field-check'); }
  else inp.type = 'hidden';
  let typed = null, txt = '';   // txt = the typed with-GST price, typed = the before-GST value worked out from it; anything else in inp = came from the bill / product
  const take = () => { typed = inp.value = String(Math.round(num(txt) / f() * 10000) / 10000); inp.dispatchEvent(new Event('input', { bubbles: true })); };
  const show = () => {
    if (ex) ex.hidden = f() === 1;
    if (document.activeElement === box) return;
    if (typed !== null && typed === inp.value) { box.value = num(txt) ? txt : '0'; return; }
    box.value = num(inp.value) ? String(Math.round((num(inp.value) * f() + Number.EPSILON) * 100) / 100) : '0';
  };
  box.addEventListener('input', () => { txt = box.value; take(); });
  inp.addEventListener('input', show);
  gst.addEventListener('input', () => { if (typed !== null && typed === inp.value) take(); else show(); });
  show();
  return show;
}

/* One look for wrong boxes on every form: when the browser stops a save (required, too short, wrong pattern …),
   the box turns red with the reason under it, like a save the server refused (form_errors_js() in includes/validate.php).
   The red goes away as soon as the box is changed. GSTIN boxes are typed in capitals. */
(() => {
  const tip = el => {
    const v = el.validity;
    if (v.valueMissing) return 'Please fill this in.';
    if (v.tooShort) return 'At least ' + el.minLength + ' characters (you typed ' + el.value.length + ').';
    if (v.tooLong) return 'At most ' + el.maxLength + ' characters.';
    if (v.rangeUnderflow) return 'At least ' + el.min + '.';
    if (v.rangeOverflow) return 'At most ' + el.max + '.';
    if (v.typeMismatch && el.type === 'email') return 'Enter a full email address, like name@example.com.';
    if (v.patternMismatch) return el.title || 'Check the format.';
    return el.validationMessage;
  };
  document.addEventListener('invalid', e => {
    const el = e.target; if (!(el instanceof HTMLElement) || !el.matches('input, select, textarea') || el.type === 'hidden') return;
    el.classList.add('is-invalid');
    const anchor = el.closest('.input-group') || el;
    let f = anchor.nextElementSibling;
    if (!f || !f.classList.contains('js-invalid')) { f = document.createElement('div'); f.className = 'invalid-feedback d-block js-invalid'; anchor.insertAdjacentElement('afterend', f); }
    f.textContent = tip(el);
  }, true);
  const clear = e => {
    const el = e.target; if (!el.classList || !el.classList.contains('is-invalid')) return;
    el.classList.remove('is-invalid');
    const anchor = el.closest('.input-group') || el, f = anchor.nextElementSibling;
    if (f && f.classList.contains('js-invalid')) f.remove();
  };
  document.addEventListener('input', clear, true);
  document.addEventListener('change', clear, true);
  document.addEventListener('input', e => { const el = e.target; if (el.name && /(^|_)gstin$/.test(el.name)) { const p = el.selectionStart; el.value = el.value.toUpperCase(); try { el.setSelectionRange(p, p); } catch (x) {} } }, true);
})();
