<?php
/**
 * Barcode labels: of one product (?id=<item>) or of many in one print. A4 sticker sheets or a label printer, with or without
 * the name, the brand, the category and the MRP. A product without a barcode gets an in-shop EAN-13 (includes/barcode.php), saved so scanning finds it.
 * The stickers are drawn by label_print.php in the frame below; Print prints that frame.
 */
$PAGE_TITLE = 'Barcode labels';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/barcode.php';
need('items.view');

$id = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
if ($id && !scalar("SELECT id FROM items WHERE id = ?", [$id])) { echo '<div class="alert alert-warning">Product not found.</div>'; require __DIR__ . '/../../includes/footer.php'; exit; }
$vals = fn(string $c) => array_column(all("SELECT DISTINCT $c AS v FROM items WHERE active = 1 AND $c IS NOT NULL AND TRIM($c) <> '' AND " . item_sql('id') . " ORDER BY $c"), 'v');
$cats = $vals('category'); $brands = $vals('brand');
?>
<style>
#lbFrame { width: 100%; height: 72vh; min-height: 420px; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: #e9ecef; }
#lbList { max-height: 46vh; overflow: auto; }
#lbList table { table-layout: fixed; } #lbList td { white-space: normal; overflow-wrap: anywhere; } #lbList input { width: 84px; }
#lbFound { position: absolute; z-index: 20; left: 0; right: 0; top: 100%; max-height: 300px; overflow: auto; box-shadow: 0 6px 18px rgba(0,0,0,.15); }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-upc-scan"></i> Barcode labels</h4>
  <a class="btn btn-outline-secondary btn-sm" href="<?= url('admin/items/index.php') ?>"><i class="bi bi-arrow-left"></i> Stock</a>
</div>
<div class="row g-3">
  <div class="col-lg-5">
    <div class="card mb-3"><div class="card-body">
      <label class="form-label small mb-1" for="lbQ">Add a product</label>
      <div class="position-relative mb-2">
        <input class="form-control" id="lbQ" type="search" autocomplete="off" placeholder="<?= e(biz('search_hint')) ?>">
        <div class="list-group" id="lbFound" hidden></div>
      </div>
      <label class="form-label small mb-1" for="lbSet">Add many products</label>
      <div class="input-group">
        <select class="form-select" id="lbSet">
          <option value="stock">All products in stock</option>
          <option value="all">All active products</option>
          <?php if ($cats): ?><optgroup label="Category"><?php foreach ($cats as $c): ?><option value="c:<?= e($c) ?>" data-no-tr><?= e($c) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
          <?php if ($brands): ?><optgroup label="Brand"><?php foreach ($brands as $b): ?><option value="b:<?= e($b) ?>" data-no-tr><?= e($b) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
        </select>
        <button type="button" class="btn btn-outline-primary" id="lbAddSet"><i class="bi bi-plus-lg"></i> Add</button>
      </div>
      <div class="small text-warning-emphasis mt-2" id="lbNote" role="status" hidden></div>
    </div></div>

    <div class="card mb-3" id="lbListCard" hidden>
      <div class="card-body pb-2 d-flex flex-wrap gap-2 align-items-end">
        <div><label class="form-label small mb-1" for="lbAll">Labels for each</label><input class="form-control form-control-sm" id="lbAll" type="number" min="1" max="<?= LABELS_EACH_MAX ?>" value="1" style="width:90px"></div>
        <button type="button" class="btn btn-sm btn-outline-primary" id="lbSetAll">Set for all</button>
        <button type="button" class="btn btn-sm btn-outline-primary" id="lbStock">Same as stock</button>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" id="lbClear">Clear list</button>
      </div>
      <div class="px-3 pb-2" id="lbNoCode" hidden>
        <div class="alert alert-warning py-2 mb-0 small"><span id="lbNoCodeN"></span> without a barcode: no label is printed for these.
          <?php if (can('items.edit')): ?><button type="button" class="btn btn-sm btn-primary ms-1" id="lbMake"><i class="bi bi-upc"></i> Make barcodes</button><div class="mt-1">The barcode is saved with the product, so scanning the label finds it in billing and stock.</div>
          <?php else: ?>Ask the admin: making a barcode needs "Edit products".<?php endif; ?></div>
      </div>
      <div id="lbList"><table class="table table-sm align-middle mb-0"><tbody></tbody></table></div>
    </div>
  </div>

  <div class="col-lg-7">
    <form class="card mb-3" id="lbForm" method="post" action="<?= url('admin/items/label_print.php') ?>"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="items">
      <div class="row g-2 align-items-end">
        <div class="col-sm-7"><label class="form-label small mb-1" for="lbLayout">Paper</label>
          <select class="form-select" name="layout" id="lbLayout">
            <?php foreach (LABEL_LAYOUTS as $k => $l): ?><option value="<?= $k ?>" data-per="<?= empty($l['roll']) ? $l['cols'] * $l['rows'] : 1 ?>"<?= $k === 'a4-40' ? ' selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-sm-5" data-a4><label class="form-label small mb-1" for="lbSkip">Labels already used on the sheet</label>
          <input class="form-control" type="number" name="skip" id="lbSkip" min="0" max="64" value="0"></div>
      </div>
      <div class="d-flex flex-wrap gap-3 mt-3">
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="name" value="1" id="lbName" checked><label class="form-check-label" for="lbName">Product name</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="brand" value="1" id="lbBrand" checked><label class="form-check-label" for="lbBrand">Brand</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="cat" value="1" id="lbCat"><label class="form-check-label" for="lbCat">Category</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="mrp" value="1" id="lbMrp" checked><label class="form-check-label" for="lbMrp">MRP</label></div>
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="lines" value="1" id="lbLines"><label class="form-check-label" for="lbLines">Cut lines (plain paper)</label></div>
      </div>
      <details class="mt-2 small"><summary class="text-muted">The print is not exactly on the stickers?</summary>
        <div class="d-flex flex-wrap gap-2 mt-2">
          <div><label class="form-label small mb-1" for="lbDx">Move right (mm)</label><input class="form-control form-control-sm" type="number" step="0.5" min="-10" max="10" name="dx" id="lbDx" value="0" style="width:110px"></div>
          <div><label class="form-label small mb-1" for="lbDy">Move down (mm)</label><input class="form-control form-control-sm" type="number" step="0.5" min="-10" max="10" name="dy" id="lbDy" value="0" style="width:110px"></div>
        </div></details>
      <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
        <button type="button" class="btn btn-primary" id="lbPrint" disabled><i class="bi bi-printer"></i> Print</button>
        <span class="small text-muted" id="lbSum"></span>
      </div>
      <div class="small text-muted mt-2">In the print window: Margins "None" or "Default", Scale 100.</div>
    </div></form>
    <iframe id="lbFrame" title="Labels"></iframe>
  </div>
</div>
<script>
(function () {
  const $ = s => document.querySelector(s), esc = s => String(s ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
  const API = <?= json_encode(url('admin/api/label_items.php')) ?>, FIND = <?= json_encode(url('admin/api/item_search.php')) ?>, FIRST = <?= $id ?>;
  const EACH = <?= LABELS_EACH_MAX ?>, MAX = <?= LABELS_MAX ?>, ITEMS = <?= LABELS_ITEMS_MAX ?>;
  const form = $('#lbForm'), list = new Map();   // product id → {…, n}
  const note = t => { $('#lbNote').textContent = t || ''; $('#lbNote').hidden = !t; };
  const clamp = n => Math.max(0, Math.min(EACH, Math.floor(+n) || 0));

  // what was chosen last time on this computer
  const KEY = 'barcodeLabels', KEEP = ['layout', 'name', 'brand', 'cat', 'mrp', 'lines', 'dx', 'dy'];
  try {
    const o = JSON.parse(localStorage.getItem(KEY) || '{}');
    KEEP.forEach(k => { const f = form.elements[k]; if (!(k in o)) return; if (f.type === 'checkbox') f.checked = !!o[k]; else { f.value = o[k]; if (f.tagName === 'SELECT' && f.selectedIndex < 0) f.value = 'a4-40'; } });
  } catch (e) { }
  const keep = () => { try { localStorage.setItem(KEY, JSON.stringify(Object.fromEntries(KEEP.map(k => [k, form.elements[k].type === 'checkbox' ? form.elements[k].checked : form.elements[k].value])))); } catch (e) { } };

  let timer, ready = false;
  function preview() {   // the frame follows every change
    ready = false; shown++; $('#lbPrint').disabled = true;
    const per = +form.elements.layout.selectedOptions[0].dataset.per, a4 = per > 1;
    $('[data-a4]').hidden = !a4;
    form.elements.skip.max = per - 1;
    const skip = a4 ? Math.max(0, Math.min(per - 1, +form.elements.skip.value || 0)) : 0;
    const on = [...list.values()].filter(x => x.code && x.n), all = on.reduce((s, x) => s + x.n, 0), total = Math.min(MAX, all);
    $('#lbSum').textContent = total ? total + (total === 1 ? ' label' : ' labels') + (a4 ? ' · ' + Math.ceil((total + skip) / per) + ' A4' : '') + (all > MAX ? ' (most in one print: ' + MAX + ')' : '') : '';
    form.elements.items.value = on.map(x => x.id + ':' + x.n).join(',');
    clearTimeout(timer); timer = setTimeout(show, 250);
    keep();
  }
  let shown = 0;
  async function show() {   // written into the frame, not loaded there: the Back button stays on this page
    const s = ++shown; let h;
    try { const r = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form) }); if (!r.ok) throw 0; h = await r.text(); }
    catch (e) { if (s === shown) note('Could not load the labels. Try again.'); return; }
    if (s !== shown) return;
    const d = $('#lbFrame').contentDocument; d.open(); d.write(h); d.close();
    ready = !!d.querySelector('.page'); $('#lbPrint').disabled = !ready;
  }
  $('#lbPrint').onclick = () => { if (ready) { const w = $('#lbFrame').contentWindow; w.focus(); w.print(); } };
  form.addEventListener('input', preview);
  form.addEventListener('submit', e => { e.preventDefault(); preview(); });

  function draw() {
    $('#lbListCard').hidden = !list.size;
    const none = [...list.values()].filter(x => !x.code).length;
    $('#lbNoCode').hidden = !none; $('#lbNoCodeN').textContent = none;
    $('#lbList tbody').innerHTML = [...list.values()].map(x => `<tr data-id="${x.id}"><td class="ps-3"><div class="fw-semibold" data-no-tr>${esc(x.name)}</div><div class="small text-muted" data-no-tr>${esc([x.part, x.brand, x.code].filter(Boolean).join(' · '))}</div>${x.code ? '' : '<span class="badge bg-warning text-dark">No barcode</span>'}</td>
      <td class="text-end" style="width:104px"><input class="form-control form-control-sm d-inline-block" type="number" min="0" max="${EACH}" value="${x.n}" aria-label="Labels"></td>
      <td class="text-end pe-3" style="width:64px"><button type="button" class="btn btn-sm btn-outline-danger" title="Remove" aria-label="Remove"><i class="bi bi-x-lg"></i></button></td></tr>`).join('');
    preview();
  }
  function add(items, more) {
    let left = more || 0;
    items.forEach(x => { const o = list.get(x.id); if (o) Object.assign(o, x); else if (list.size < ITEMS) list.set(x.id, { ...x, n: clamp($('#lbAll').value) || 1 }); else left++; });
    note(left ? 'Only ' + ITEMS + ' products in one print: ' + left + ' not added.' : '');
    draw();
  }
  async function load(url, opt) {
    try { const r = await fetch(url, { headers: { Accept: 'application/json' }, ...opt }); if (!r.ok) throw 0; const j = await r.json(); add(j.items, j.more); if (!j.items.length) note('No products found.'); }
    catch (e) { note('Could not load the products. Try again.'); }
  }
  $('#lbList').addEventListener('input', e => { const x = list.get(+e.target.closest('tr').dataset.id); if (x) { x.n = clamp(e.target.value); preview(); } });
  $('#lbList').addEventListener('change', e => { const x = list.get(+e.target.closest('tr').dataset.id); if (x) e.target.value = x.n; });
  $('#lbList').addEventListener('click', e => { if (!e.target.closest('button')) return; list.delete(+e.target.closest('tr').dataset.id); note(''); draw(); });
  $('#lbSetAll').onclick = () => { const n = clamp($('#lbAll').value) || 1; list.forEach(x => x.n = n); draw(); };
  $('#lbStock').onclick = () => { list.forEach(x => x.n = clamp(x.stock)); draw(); };
  $('#lbClear').onclick = () => { list.clear(); note(''); draw(); };
  $('#lbAddSet').onclick = () => load(API + '?set=' + encodeURIComponent($('#lbSet').value));
  if ($('#lbMake')) $('#lbMake').onclick = async e => {
    const b = e.currentTarget, d = new FormData(); b.disabled = true;
    d.append('_csrf', form.elements._csrf.value); d.append('make', 1); d.append('ids', [...list.values()].filter(x => !x.code).map(x => x.id).join(','));
    await load(API, { method: 'POST', body: d }); b.disabled = false;
  };

  // search: name, code, barcode (a scanner types it and presses Enter: the first one is added)
  let qt, seq = 0, found = [];
  const close = () => { seq++; clearTimeout(qt); $('#lbFound').hidden = true; found = []; };
  async function find() {
    const s = ++seq, t = $('#lbQ').value.trim(); if (t.length < 2) { close(); return false; }
    let r; try { r = await (await fetch(FIND + '?q=' + encodeURIComponent(t))).json(); } catch (e) { return false; }
    if (s !== seq) return false;
    found = r;
    $('#lbFound').innerHTML = r.length ? r.map((x, i) => `<button type="button" class="list-group-item list-group-item-action py-2" data-i="${i}" data-no-tr><span class="fw-semibold">${esc(x.name)}</span> <small class="text-muted">${esc([x.part_number, x.brand].filter(Boolean).join(' · '))}</small></button>`).join('') : '<div class="list-group-item text-muted">No products found.</div>';
    $('#lbFound').hidden = false; return true;
  }
  const take = x => { close(); $('#lbQ').value = ''; $('#lbQ').focus(); load(API + '?ids=' + x.id); };
  $('#lbQ').addEventListener('input', () => { seq++; clearTimeout(qt); qt = setTimeout(find, 200); });
  $('#lbQ').addEventListener('keydown', async e => { if (e.key === 'Escape') close(); if (e.key !== 'Enter') return; e.preventDefault(); clearTimeout(qt); if (await find() && found[0]) take(found[0]); });
  $('#lbFound').addEventListener('click', e => { const b = e.target.closest('[data-i]'); if (b) take(found[+b.dataset.i]); });
  document.addEventListener('click', e => { if (!e.target.closest('#lbFound, #lbQ')) close(); });

  if (FIRST) load(API + '?ids=' + FIRST); else preview();
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
