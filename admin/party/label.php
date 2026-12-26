<?php
/**
 * Barcode labels of one customer, supplier or phone for service (includes/party_labels.php, mobile phone shops).
 * ?kind=customer|supplier|job&id=. POST = only the stickers, shown and printed in the frame below.
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/party_labels.php';
require_login();
$kind = (string) get('kind'); $id = (int) get('id');
$L = isset(LABEL_KINDS[$kind]) ? party_label($kind, $id, current_user()) : null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (!$L) { http_response_code(404); exit('Not found'); }
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: private, no-store');
    exit(party_label_sheet($L, (int) post('n'), array_map('strval', (array) post('p', [])), ['layout' => (string) post('layout'), 'name' => (bool) post('name'), 'lines' => (bool) post('lines'),
        'skip' => (int) post('skip'), 'dx' => (float) post('dx'), 'dy' => (float) post('dy')]));
}
$PAGE_TITLE = 'Barcode label';
$NAV = ['customer' => 'customers', 'supplier' => 'suppliers', 'job' => 'service'][$kind] ?? 'customers';
require_once __DIR__ . '/../../includes/header.php';
if (!$L) { echo '<div class="alert alert-warning">Not found, or not allowed for your login.</div>'; require __DIR__ . '/../../includes/footer.php'; exit; }
?>
<style>#plFrame { width: 100%; height: 66vh; min-height: 360px; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: #e9ecef; }</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-upc-scan"></i> Barcode label</h4><div class="me-auto text-secondary" data-no-tr><?= e($L['name']) ?></div>
  <a class="btn btn-outline-secondary btn-sm" href="<?= url($L['back']) ?>"><i class="bi bi-arrow-left"></i> Back</a>
</div>
<div class="row g-3">
  <div class="col-lg-5"><form class="card" id="plForm" method="post"><div class="card-body"><?= csrf_field() ?>
    <div class="row g-3">
      <div class="col-sm-8"><label class="form-label" for="plLayout">Paper</label><select class="form-select" name="layout" id="plLayout">
        <?php foreach (LABEL_LAYOUTS as $k => $l): ?><option value="<?= $k ?>" data-per="<?= empty($l['roll']) ? $l['cols'] * $l['rows'] : 1 ?>"<?= $k === 'r50-25' ? ' selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-4"><label class="form-label" for="plN">Labels</label><input class="form-control" type="number" name="n" id="plN" min="1" max="<?= LABELS_EACH_MAX ?>" value="1"></div>
      <div class="col-12" data-a4><label class="form-label" for="plSkip">Labels already used on the sheet</label><input class="form-control" type="number" name="skip" id="plSkip" min="0" max="64" value="0"></div>
    </div>
    <div class="d-flex flex-wrap gap-3 mt-3">
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="name" value="1" id="plName" checked><label class="form-check-label" for="plName">Name</label></div>
      <?php foreach ($L['sub'] as [$k, $t]): ?><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="p[]" value="<?= $k ?>" id="pl_<?= $k ?>" <?= in_array($k, ['address', 'date'], true) ? '' : 'checked' ?>><label class="form-check-label" for="pl_<?= $k ?>"><?= e($t) ?></label></div><?php endforeach; ?>
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="lines" value="1" id="plLines"><label class="form-check-label" for="plLines">Cut lines (plain paper)</label></div>
    </div>
    <details class="mt-3 small"><summary class="text-muted">The print is not exactly on the stickers?</summary><div class="d-flex gap-2 mt-2">
      <div><label class="form-label small mb-1" for="plDx">Move right (mm)</label><input class="form-control form-control-sm" type="number" step="0.5" min="-10" max="10" name="dx" id="plDx" value="0"></div>
      <div><label class="form-label small mb-1" for="plDy">Move down (mm)</label><input class="form-control form-control-sm" type="number" step="0.5" min="-10" max="10" name="dy" id="plDy" value="0"></div></div></details>
    <button type="button" class="btn btn-primary mt-3" id="plPrint" disabled><i class="bi bi-printer"></i> Print</button>
    <p class="small text-muted mt-3 mb-0">Scan the label in the search (Ctrl+K) or with Scan in the app: this <?= ['customer' => 'customer', 'supplier' => 'supplier', 'job' => 'service job'][$kind] ?> opens at once.</p>
  </div></form></div>
  <div class="col-lg-7"><iframe id="plFrame" title="Labels"></iframe></div>
</div>
<script>
(function () {
  const $ = s => document.querySelector(s), form = $('#plForm'), KEY = 'partyLabel.<?= $kind ?>', KEEP = ['layout', 'dx', 'dy'];
  try { const o = JSON.parse(localStorage.getItem(KEY) || '{}'); KEEP.forEach(k => { if (o[k] !== undefined) form.elements[k].value = o[k]; }); if ($('#plLayout').selectedIndex < 0) $('#plLayout').value = 'r50-25';
    if (o.on) form.querySelectorAll('[type=checkbox]').forEach(c => { if (c.id in o.on) c.checked = o.on[c.id]; }); } catch (e) { }
  let shown = 0, timer;
  async function show() {
    const s = ++shown; $('#plPrint').disabled = true; let h;
    try { const r = await fetch(location.href, { method: 'POST', body: new FormData(form) }); if (!r.ok) throw 0; h = await r.text(); } catch (e) { return; }
    if (s !== shown) return;
    const d = $('#plFrame').contentDocument; d.open(); d.write(h); d.close(); $('#plPrint').disabled = !d.querySelector('.page');
  }
  function sync() {
    const per = +$('#plLayout').selectedOptions[0].dataset.per; $('[data-a4]').hidden = per < 2; $('#plSkip').max = per - 1; if (per < 2) $('#plSkip').value = 0;
    try { localStorage.setItem(KEY, JSON.stringify({ ...Object.fromEntries(KEEP.map(k => [k, form.elements[k].value])), on: Object.fromEntries([...form.querySelectorAll('[type=checkbox]')].map(c => [c.id, c.checked])) })); } catch (e) { }
    clearTimeout(timer); timer = setTimeout(show, 200);
  }
  form.addEventListener('input', sync); form.addEventListener('submit', e => { e.preventDefault(); sync(); });
  $('#plPrint').onclick = () => { const w = $('#plFrame').contentWindow; w.focus(); w.print(); };
  sync();
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
