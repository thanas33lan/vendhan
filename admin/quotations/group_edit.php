<?php
// Group quotation: one wholesale price list for one or more customers, each with their own quantities (includes/group_quote.php).
//   ?id=<group quotation> edit · no id = new (?copy=<id> starts from a copy)
$id = (int) ($_GET['id'] ?? 0);
$PAGE_TITLE = $id ? 'Edit Group Quotation' : 'New Group Quotation';
$NAV = 'gquotes';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/group_quote.php';
need_feature('group_quotes', 'Group Quotations');   // Enterprise only
need($id ? 'quotes.edit' : 'quotes.create');

if (!gq_ready()) {
    echo '<div class="alert alert-warning">Group quotations need a database update first: run <code>php tools/migrate.php</code> on the server.</div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
$src = $id ?: (int) get('copy');
$G = $src ? gq_load($src) : null;
if ($id && !$G) { flash('Group quotation not found', 'danger'); redirect('admin/quotations/groups.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $incl = (bool) post('prices_incl');
    $lines = [];
    foreach ((array) post('lines', []) as $l) {
        $g = num($l['gst_rate'] ?? 0); $r = num($l['rate'] ?? 0);
        $l['rate'] = $incl ? $r / (1 + $g / 100) : $r;   // stored before GST
        $lines[] = $l;
    }
    try {
        $newId = gq_save($id ?: null, ['title' => post('title'), 'order_month' => post('order_month'), 'notes' => post('notes'),
                                       'parties' => (array) post('parties', []), 'lines' => $lines], (int) $U['id']);
        try { setcookie('gq_incl', $incl ? '1' : '0', ['expires' => time() + 365 * 86400, 'path' => BASE_URL]); } catch (Throwable $e) {}
        flash('Group quotation saved.');
        redirect('admin/quotations/group_view.php?id=' . $newId);
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
    }
}

$incl = ($_COOKIE['gq_incl'] ?? '1') === '1';   // prices are usually typed with GST
$month = $G && $id ? date('Y-m', strtotime($G['gq']['order_month'])) : date('Y-m');
$init = ['parties' => [], 'lines' => []];
if ($G) {
    foreach ($G['parties'] as $p) $init['parties'][] = ['key' => 'p' . $p['id'], 'name' => $p['name'], 'customer_id' => (int) $p['customer_id']];
    foreach ($G['lines'] as $l) {
        $q = []; foreach ($l['qty'] as $pid => $u) if ($u > 0) $q['p' . $pid] = $u;
        $init['lines'][] = ['item_id' => (int) $l['item_id'], 'product' => $l['product'], 'pack_size' => $l['pack_size'], 'unit' => $l['unit'],
                            'per_unit' => (float) $l['per_unit'], 'rate' => round($incl ? $l['rate_in'] : (float) $l['rate'], 2), 'gst_rate' => (float) $l['gst_rate'], 'qty' => $q];
    }
}
$customers = all("SELECT id, name FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY " . customer_last_activity_sql() . " DESC, name");   // recently active first
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><?= $id ? 'Edit ' . e($G['gq']['quote_no']) : ($G ? 'Clone of ' . e($G['gq']['quote_no']) : 'New Group Quotation') ?></h4>
    <div class="small text-muted">One price list for one or more customers — each customer gets their own quantity column.</div></div>
  <a class="btn btn-light" href="<?= url($id ? 'admin/quotations/group_view.php?id=' . $id : 'admin/quotations/groups.php') ?>"><i class="bi bi-arrow-left"></i> Back</a>
</div>

<form method="post" id="gqForm" class="card"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><label class="form-label">Title</label>
      <input class="form-control" name="title" id="gqTitle" maxlength="120" value="<?= e($G && $id ? $G['gq']['title'] : '') ?>" placeholder="e.g. <?= date('M y') ?> Order"></div>
    <div class="col-md-3"><label class="form-label">Order month</label>
      <input type="month" class="form-control" name="order_month" id="gqMonth" value="<?= e($month) ?>"></div>
    <div class="col-md-5"><label class="form-label d-block">Prices typed</label>
      <div class="btn-group" role="group">
        <input type="radio" class="btn-check" name="prices_incl" id="gqIn" value="1" <?= $incl ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="gqIn">With GST</label>
        <input type="radio" class="btn-check" name="prices_incl" id="gqEx" value="0" <?= $incl ? '' : 'checked' ?>><label class="btn btn-outline-primary" for="gqEx">Without GST</label>
      </div>
      <div class="form-text">Only how you type them here — the PDF can be made with or without GST either way.</div></div>
  </div>

  <div class="gq-parties mb-3">
    <div class="d-flex align-items-center gap-2 mb-2"><span class="fw-semibold"><i class="bi bi-people"></i> Customers</span>
      <span class="small text-muted">each one is a quantity column (short name on the sheet: TS, Anbu …)</span></div>
    <div id="gqParties" class="d-flex flex-wrap gap-2"></div>
    <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="gqAddParty"><i class="bi bi-plus-lg"></i> Add customer</button>
  </div>

  <div class="table-responsive">
    <table class="table table-sm align-middle line-table gq-grid" id="gqGrid" data-no-sort data-no-pager>
      <thead></thead><tbody></tbody><tfoot></tfoot>
    </table>
  </div>
  <button type="button" class="btn btn-sm btn-outline-primary" id="gqAddRow"><i class="bi bi-plus-lg"></i> Add product</button>
  <span class="small text-muted ms-2">Search a product to fill its name, pack, wholesale price and GST — or type them.</span>

  <div class="row g-3 mt-2">
    <div class="col-md-7"><label class="form-label">Notes <span class="text-muted small">(printed under the table)</span></label>
      <textarea class="form-control" name="notes" rows="2" maxlength="400"><?= e($G && $id ? (string) $G['gq']['notes'] : '') ?></textarea></div>
  </div>
  <hr>
  <button class="btn btn-primary btn-lg"><i class="bi bi-check-lg"></i> Save</button>
</div></form>

<template id="gqPartyTpl">
  <div class="gq-party">
    <span class="gq-sw"></span>
    <select class="form-select form-select-sm gq-cust"><option value="">— customer (optional) —</option>
      <?php foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select>
    <input class="form-control form-control-sm gq-pname" maxlength="60" placeholder="Short name" required>
    <button type="button" class="btn btn-sm btn-outline-danger gq-pdel" title="Remove this customer"><i class="bi bi-dash-lg"></i></button>
  </div>
</template>

<script>
document.addEventListener('DOMContentLoaded', () => {   // after the footer scripts (searchable customer lists)
  const INIT = <?= json_encode($init, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const COLOURS = <?= json_encode(GQ_COLOURS) ?>, COLOURS_DARK = <?= json_encode(GQ_COLOURS_DARK) ?>, UNITS = <?= json_encode(GQ_UNITS) ?>;
  const grid = document.getElementById('gqGrid'), partiesBox = document.getElementById('gqParties');
  const incl = () => document.getElementById('gqIn').checked;
  let parties = [], rowSeq = 0, keySeq = 0;
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const num = v => parseFloat(v) || 0;
  const rs = n => Math.round(n).toLocaleString('en-IN');

  // ---------------------------------------------------------------- customers (columns)
  function addParty(p = {}) {
    const el = document.getElementById('gqPartyTpl').content.firstElementChild.cloneNode(true);
    const key = p.key || 'n' + (++keySeq);
    el.dataset.key = key;
    const sel = el.querySelector('.gq-cust'), nm = el.querySelector('.gq-pname');
    sel.name = `parties[${key}][customer_id]`; nm.name = `parties[${key}][name]`;
    if (p.customer_id) sel.value = String(p.customer_id);
    nm.value = p.name || '';
    sel.addEventListener('change', () => { if (!nm.value.trim() && sel.value) nm.value = sel.selectedOptions[0].textContent.trim().split(/\s+/)[0]; redraw(); });
    nm.addEventListener('input', () => headers());
    el.querySelector('.gq-pdel').addEventListener('click', () => {
      if (partiesBox.children.length === 1) return;
      if ([...grid.querySelectorAll(`[data-q="${key}"]`)].some(i => num(i.value) > 0) && !confirm('Remove this customer and their quantities?')) return;
      el.remove(); redraw();
    });
    partiesBox.appendChild(el);
    if (window.makeSearchable && sel.options.length > 12) try { makeSearchable(sel); } catch (e) {}
    return key;
  }
  const readParties = () => [...partiesBox.children].map((el, i) => ({ key: el.dataset.key, name: el.querySelector('.gq-pname').value.trim() || 'Customer ' + (i + 1), colour: COLOURS[i % COLOURS.length], dark: COLOURS_DARK[i % COLOURS_DARK.length], el }));

  // ---------------------------------------------------------------- grid
  function headers() {
    parties = readParties();
    parties.forEach(p => { const sw = p.el.querySelector('.gq-sw'); sw.style.setProperty('--gq', p.colour); sw.style.setProperty('--gqd', p.dark); });
    grid.tHead.innerHTML = `<tr><th style="width:28px">#</th><th style="min-width:200px">Product</th><th style="width:90px">Nett qty</th>
      <th style="width:110px">Counted in</th><th style="width:80px" title="Packs in one unit, e.g. 40 bottles in a box">Packs / unit</th>
      <th style="width:100px">Rate / pack <span class="fw-normal">(${incl() ? 'incl.' : 'excl.'} GST)</span></th><th style="width:64px">GST%</th>
      ${parties.map(p => `<th class="gq-qh gq-c" style="--gq:${p.colour};--gqd:${p.dark}">${esc(p.name)}</th>`).join('')}
      <th style="width:64px">Total</th><th class="num" style="width:110px">Amount</th><th class="no-sort"></th></tr>`;
  }
  function rowHtml(n, l) {
    return `<td class="gq-n"></td>
      <td><input class="form-control form-control-sm gq-prod" name="lines[${n}][product]" value="${esc(l.product)}" autocomplete="off" placeholder="Search or type…">
        <input type="hidden" class="gq-iid" name="lines[${n}][item_id]" value="${l.item_id || ''}"></td>
      <td><input class="form-control form-control-sm gq-pack" name="lines[${n}][pack_size]" value="${esc(l.pack_size)}" placeholder="500ml"></td>
      <td><select class="form-select form-select-sm gq-unit" name="lines[${n}][unit]">${UNITS.map(u => `<option${u === (l.unit || 'Box') ? ' selected' : ''}>${u}</option>`).join('')}</select></td>
      <td><input class="form-control form-control-sm num gq-per" name="lines[${n}][per_unit]" value="${l.per_unit ?? 1}" inputmode="decimal"></td>
      <td><input class="form-control form-control-sm num gq-rate" name="lines[${n}][rate]" value="${l.rate ?? ''}" inputmode="decimal"></td>
      <td><input class="form-control form-control-sm num gq-gst" name="lines[${n}][gst_rate]" value="${l.gst_rate ?? 18}" inputmode="decimal"></td>
      <td class="gq-qslot"></td>
      <td class="num gq-units fw-semibold"></td><td class="num gq-amt"></td>
      <td><button type="button" class="btn btn-sm btn-outline-danger gq-del" title="Remove"><i class="bi bi-x"></i></button></td>`;
  }
  function addRow(l = {}) {
    const n = ++rowSeq, tr = document.createElement('tr');
    tr.dataset.n = n; tr._qty = Object.assign({}, l.qty || {});
    tr.innerHTML = rowHtml(n, l);
    grid.tBodies[0].appendChild(tr);
    const prod = tr.querySelector('.gq-prod');
    attachItemSearch(prod, r => {
      prod.value = r.base_name || r.name;
      tr.querySelector('.gq-iid').value = r.id;
      if (r.pack_size) tr.querySelector('.gq-pack').value = r.pack_size;
      tr.querySelector('.gq-gst').value = parseFloat(r.gst_rate);
      tr.querySelector('.gq-rate').value = priceFor(r, 'dealer', incl());   // wholesale price
      calc();
    }, { quickAdd: false });
    prod.addEventListener('input', () => { tr.querySelector('.gq-iid').value = ''; });
    tr.querySelector('.gq-del').addEventListener('click', () => { tr.remove(); calc(); });
    qtyCells(tr);
    return tr;
  }
  // quantity inputs, one per customer, after the GST% column
  function qtyCells(tr) {
    tr.querySelectorAll('.gq-q').forEach(td => { const i = td.querySelector('input'); tr._qty[i.dataset.q] = i.value; td.remove(); });
    const slot = tr.querySelector('.gq-qslot');
    parties.slice().reverse().forEach(p => {
      const td = document.createElement('td'); td.className = 'gq-q gq-c'; td.style.setProperty('--gq', p.colour); td.style.setProperty('--gqd', p.dark);
      td.innerHTML = `<input class="form-control form-control-sm num" data-q="${p.key}" name="lines[${tr.dataset.n}][qty][${p.key}]" value="${tr._qty[p.key] && num(tr._qty[p.key]) ? tr._qty[p.key] : ''}" inputmode="decimal">`;
      slot.after(td);
    });
    slot.style.display = 'none';
  }
  function redraw() { headers(); grid.querySelectorAll('tbody tr').forEach(qtyCells); calc(); }

  function calc() {
    const tot = Object.fromEntries(parties.map(p => [p.key, { u: 0, a: 0 }]));
    let allU = 0, allA = 0;
    [...grid.tBodies[0].rows].forEach((tr, i) => {
      tr.querySelector('.gq-n').textContent = i + 1;
      const per = num(tr.querySelector('.gq-per').value) || 1, rate = num(tr.querySelector('.gq-rate').value);
      let u = 0, a = 0;
      parties.forEach(p => { const q = num(tr.querySelector(`[data-q="${p.key}"]`)?.value); u += q; a += q * per * rate; tot[p.key].u += q; tot[p.key].a += q * per * rate; });
      tr.querySelector('.gq-units').textContent = u ? +u.toFixed(3) : '';
      tr.querySelector('.gq-amt').textContent = a ? rs(a) : '';
      allU += u; allA += a;
    });
    grid.tFoot.innerHTML = `<tr class="gq-tot"><td></td><td colspan="6" class="text-end">Total ${incl() ? '(incl. GST)' : '(before GST)'}</td>
      ${parties.map(p => `<td class="text-center gq-c" style="--gq:${p.colour};--gqd:${p.dark}"><div class="fw-bold">${+tot[p.key].u.toFixed(3)}</div><div class="small">₹${rs(tot[p.key].a)}</div></td>`).join('')}
      <td class="num fw-bold">${+allU.toFixed(3)}</td><td class="num fw-bold">₹${rs(allA)}</td><td></td></tr>`;
  }

  // switching how prices are typed converts the typed rates
  let lastIncl = incl();
  document.querySelectorAll('[name=prices_incl]').forEach(r => r.addEventListener('change', () => {
    const now = incl(); if (now === lastIncl) return;
    grid.querySelectorAll('tbody tr').forEach(tr => {
      const rate = tr.querySelector('.gq-rate'), f = 1 + num(tr.querySelector('.gq-gst').value) / 100;
      if (rate.value !== '') rate.value = Math.round((now ? num(rate.value) * f : num(rate.value) / f) * 100) / 100;
    });
    lastIncl = now; headers(); calc();
  }));
  grid.addEventListener('input', calc);
  grid.addEventListener('change', calc);
  document.getElementById('gqAddParty').addEventListener('click', () => { addParty(); redraw(); partiesBox.lastElementChild.querySelector('.gq-pname').focus(); });
  document.getElementById('gqAddRow').addEventListener('click', () => { addRow().querySelector('.gq-prod').focus(); calc(); });
  // Enter in a quantity box moves down to the next product (spreadsheet feel); never submits the form
  grid.addEventListener('keydown', ev => {
    if (ev.key !== 'Enter' || !ev.target.matches('input') || ev.target.closest('.gq-prod')) return;
    ev.preventDefault();
    const td = ev.target.closest('td'), tr = td.parentElement, idx = [...tr.cells].indexOf(td);
    const next = tr.nextElementSibling || addRow();
    calc(); next.cells[idx]?.querySelector('input')?.focus();
  });
  // title follows the month until typed
  const title = document.getElementById('gqTitle'), month = document.getElementById('gqMonth');
  let titleTouched = title.value.trim() !== '';
  title.addEventListener('input', () => titleTouched = true);
  const autoTitle = () => { if (!titleTouched && month.value) { const d = new Date(month.value + '-01T00:00:00'); title.value = d.toLocaleString('en-GB', { month: 'short' }) + ' ' + String(d.getFullYear()).slice(2) + ' Order'; } };
  month.addEventListener('change', autoTitle); autoTitle();

  (INIT.parties.length ? INIT.parties : [{}, {}]).forEach(p => addParty(p));
  headers();
  (INIT.lines.length ? INIT.lines : [{}, {}, {}]).forEach(l => addRow(l));
  calc();
});
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
