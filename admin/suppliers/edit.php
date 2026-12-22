<?php
$PAGE_TITLE = 'Supplier';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/party_files.php';   // photos of old records (opening balance)

$id = (int) get('id');
need($id ? 'suppliers.edit' : 'suppliers.create');
if ($id) party_guard('supplier', $id);
$s  = $id ? one("SELECT * FROM suppliers WHERE id = ?", [$id]) : null;
if ($id && !$s) { flash('Supplier not found', 'danger'); redirect('admin/suppliers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $V = new Checks;   // includes/validate.php
    $gst = $V->take(v_gstin(post('gstin')), 'gstin');
    $data = [
        'name'    => (string) $V->take(v_text(post('name'), 'Trade name', 150, true), 'name'),
        'phone'   => $V->take(v_phone(post('phone')), 'phone'),
        'gstin'   => $gst,
        'state_code' => $V->take(v_state(post('state_code'), isset($V->errors['gstin']) ? null : $gst), 'state_code'),
        'address' => $V->take(v_text(post('address'), 'Address', 400), 'address'),
        'opening_balance' => $V->take(v_amount(post('opening_balance'), 'Opening balance', -100000000, 100000000), 'opening_balance'),
        'active'  => 1,
    ];
    if (supplier_phone2_ready()) $data['phone2'] = $V->take(v_phone(post('phone2'), 'Second phone'), 'phone2');
    if (supplier_legal_ready()) $data['legal_name'] = $V->take(v_text(post('legal_name'), 'Legal name', 200), 'legal_name');   // V065
    $own = norm_key_gstin((string) setting('company_gstin', ''));
    if ($gst && $own !== '' && $gst === $own) $V->add('gstin', 'GSTIN ' . $gst . ' is your own shop\'s GSTIN, not the supplier\'s. Enter the supplier\'s GSTIN or leave it empty.');
    if (!$V->ok()) $V->flash();
    else {
        if ($id) { update('suppliers', $data, 'id = :id', ['id' => $id]); flash('Supplier updated.'); }
        else { $id = insert('suppliers', $data); party_map_new('supplier', $id); flash('Supplier added.'); }
        if (post('party_users_sent') && can('settings.users')) party_set_users('supplier', (int) $id, (array) ($_POST['party_users'] ?? []));   // V047
        $gone = party_files_delete('supplier', $id, (array) post('remove_file', []));
        [$added, $bad] = party_files_save_upload('supplier', $id, 'opening_files', (int) $U['id']);
        if ($added || $gone) flash(($added ? $added . ' file' . ($added > 1 ? 's' : '') . ' of old records added. ' : '') . ($gone ? $gone . ' removed.' : ''), 'info');
        foreach ($bad as $m) flash(e($m), 'warning');
        redirect('admin/suppliers/view.php?id=' . $id);
    }
    $s = $data + ['id' => $id];
}
$v = fn($k, $d = '') => e($s[$k] ?? $d);
$legalOn = supplier_legal_ready();
$askGst  = !$id && $_SERVER['REQUEST_METHOD'] !== 'POST';   // a new supplier starts with the big GSTIN box
?>
<style>
  .gst-filled { background: #ecfdf3 !important; border-color: #6cc895 !important; color: #14532d !important; }
  #gstQ { font-size: 1.6rem; letter-spacing: .12em; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; text-transform: uppercase; }
  #gstQ::placeholder { letter-spacing: normal; font-family: inherit; font-size: 1.05rem; text-transform: none; }
  #sGstCmp table { table-layout: fixed; width: 100%; min-width: 0 !important; }
  #sGstCmp th, #sGstCmp td { white-space: normal !important; word-break: break-word; }
  #sGstCmp th:first-child { width: 110px; }
  #sGstin { text-transform: uppercase; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
</style>
<h4 class="mb-3"><?= $id ? 'Edit Supplier' : 'New Supplier' ?></h4>

<?php if ($askGst): ?>
<div class="card" id="gstStep" style="max-width:760px"><div class="card-body p-4">
  <label class="form-label fw-semibold fs-5 mb-1" for="gstQ">Supplier's GSTIN</label>
  <p class="text-muted small mb-3">Type or paste the 15-character GST number. The trade name, legal name, address and state fill by themselves from the GST records.</p>
  <div class="input-group input-group-lg">
    <input class="form-control" id="gstQ" maxlength="20" autocomplete="off" autofocus placeholder="15-character GST number" inputmode="text">
    <button class="btn btn-primary px-4" type="button" id="gstGo"><i class="bi bi-search"></i> Search</button>
  </div>
  <div id="gstMsg" class="mt-2 small"></div>
  <hr>
  <button type="button" class="btn btn-link p-0" id="gstSkip">No GSTIN? Fill the details by hand <i class="bi bi-arrow-right"></i></button>
</div></div>
<?php endif; ?>

<form method="post" class="card<?= $askGst ? ' d-none' : '' ?>" id="supForm" style="max-width:760px" enctype="multipart/form-data"><div class="card-body">
  <?= csrf_field() ?>
  <div id="gstFound" class="d-none"></div>
  <div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="sGstin">GSTIN</label>
      <div class="input-group"><input class="form-control" name="gstin" id="sGstin" value="<?= $v('gstin') ?>" maxlength="20" autocomplete="off" placeholder="33ABCDE1234F1Z5">
        <button class="btn btn-outline-primary d-none" type="button" id="sGstGo"><i class="bi bi-search"></i> Search GST</button></div>
      <div id="sGstMsg" class="small mt-1"></div></div>
    <div class="col-md-2"><label class="form-label" for="sState">State Code</label><input class="form-control" name="state_code" id="sState" value="<?= $v('state_code') ?>" maxlength="2" inputmode="numeric" pattern="\d{1,2}" title="2-digit GST state code"></div>
    <div class="col-md-4 d-flex align-items-end"><div class="small text-muted" id="sStateName"></div></div>
    <div class="col-12 d-none" id="sGstCmp"></div>
    <div class="col-md-6"><label class="form-label required" for="sName">Trade Name</label><input class="form-control" name="name" id="sName" value="<?= $v('name') ?>" maxlength="150" required <?= $askGst ? '' : 'autofocus' ?>>
      <div class="form-text">The shop / brand name you know them by.</div></div>
    <?php if ($legalOn): ?>
    <div class="col-md-6"><label class="form-label" for="sLegal">Legal Name</label><input class="form-control" name="legal_name" id="sLegal" value="<?= $v('legal_name') ?>" maxlength="200" placeholder="Registered legal name of the business">
      <div class="form-text">As per the GST registration.</div></div>
    <?php endif; ?>
    <div class="col-12"><label class="form-label" for="sAddr">Address</label><textarea class="form-control" name="address" id="sAddr" rows="2" maxlength="400"><?= $v('address') ?></textarea></div>
    <div class="col-md-4"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= $v('phone') ?>" maxlength="20" type="tel" inputmode="tel" pattern="[0-9+\-\s().]{10,20}" title="10-digit mobile, or landline with STD code"></div>
    <?php if (supplier_phone2_ready()): ?>
    <div class="col-md-4"><label class="form-label">Second Phone</label><input class="form-control" name="phone2" value="<?= $v('phone2') ?>" maxlength="20" type="tel" inputmode="tel" pattern="[0-9+\-\s().]{10,20}" title="10-digit mobile, or landline with STD code"></div>
    <?php endif; ?>
    <div class="col-md-4"><label class="form-label">Opening Balance (₹)</label><input class="form-control num" name="opening_balance" value="<?= $v('opening_balance', '0') ?>" inputmode="decimal">
      <small class="text-muted">+ve = you owe them</small></div>
    <div class="col-md-8"><label class="form-label">Old records <span class="fw-normal text-muted">(photos / PDFs behind the opening balance)</span></label>
      <?= party_files_input_html('supplier', (int) $id) ?></div>
  </div>
<?php $psUsers = can('settings.users') ? party_scoped_users() : []; if ($psUsers): $psOn = array_flip($s ? party_users_of('supplier', (int) $s['id']) : []); ?>
  <div class="mb-3 mt-3"><label class="form-label">Logins that see this supplier <small class="text-muted">(logins limited to their own customers &amp; suppliers)</small></label>
    <select class="form-select js-search" name="party_users[]" multiple data-placeholder="Pick logins"><?php foreach ($psUsers as $pu): ?><option value="<?= $pu['id'] ?>" <?= isset($psOn[(int) $pu['id']]) ? 'selected' : '' ?>><?= e($pu['name']) ?> (<?= e($pu['username']) ?>)</option><?php endforeach; ?></select>
    <input type="hidden" name="party_users_sent" value="1"></div>
  <?php endif; ?>
  <hr><button class="btn btn-primary">Save</button>
  <a href="<?= url('admin/suppliers/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<?php require_once __DIR__ . '/../../includes/invoice_pdf.php'; ?>
<script>
(() => {
  const API = <?= json_encode(url('admin/api/gstin.php')) ?>, TOKEN = <?= json_encode(csrf_token()) ?>, SUP_ID = <?= (int) $id ?>;
  const STATES = <?= json_encode(GST_STATES) ?>;
  const ORIG = <?= json_encode(norm_key_gstin((string) ($s['gstin'] ?? ''))) ?>;   // edit: the GSTIN as saved
  const ORIG_STATE = <?= json_encode(GST_STATES[str_pad(trim((string) ($s['state_code'] ?? '')), 2, '0', STR_PAD_LEFT)] ?? '') ?>;
  const $ = id => document.getElementById(id);
  const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const norm = g => String(g || '').toUpperCase().replace(/[^0-9A-Z]/g, '');
  const valid = g => {   // same check as gstin_valid() in PHP
    if (!/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/.test(g) || g.slice(0, 2) === '00') return false;
    const ch = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'; let sum = 0;
    for (let i = 0; i < 14; i++) { const p = ch.indexOf(g[i]) * (i % 2 ? 2 : 1); sum += Math.floor(p / 36) + p % 36; }
    return g[14] === ch[(36 - sum % 36) % 36];
  };
  const stateName = () => { const c = $('sState').value.trim().padStart(2, '0'); $('sStateName').textContent = $('sState').value.trim() && STATES[c] ? STATES[c] : ''; };
  $('sState').addEventListener('input', stateName); stateName();

  let busy = false;
  async function search(g) {
    const fd = new FormData(); fd.append('_csrf', TOKEN); fd.append('gstin', g); fd.append('id', SUP_ID);
    const r = await fetch(API, {method: 'POST', body: fd, credentials: 'same-origin'});
    try { return await r.json(); } catch (e) { return {ok: false, error: 'Search failed (HTTP ' + r.status + '). Try again.'}; }
  }
  const existingNote = d => d.existing ? `<div class="alert alert-warning py-2 px-3 mb-2 small"><i class="bi bi-exclamation-triangle"></i> This GSTIN is already saved as <a href="${esc(d.existing.url)}" class="fw-semibold">${esc(d.existing.name)}</a>.</div>` : '';
  const statusBadge = st => st ? `<span class="badge ${/^active$/i.test(st) ? 'bg-success' : 'bg-danger'}">${esc(st)}</span>` : '';

  const fill = (el, val) => { if (!el || !val) return; el.value = val; el.classList.add('gst-filled'); };
  ['sName', 'sLegal', 'sAddr', 'sState', 'sGstin'].forEach(id => $(id) && $(id).addEventListener('input', e => e.target.classList.remove('gst-filled')));
  function applyResult(d, g) {
    fill($('sGstin'), g); fill($('sState'), g.slice(0, 2)); stateName();
    if (d.ok) { fill($('sName'), d.trade_name); fill($('sLegal'), d.legal_name); fill($('sAddr'), d.address); }
  }

  // ---- New supplier: the big GSTIN box first
  if ($('gstStep')) {
    const q = $('gstQ'), msg = $('gstMsg'); let last = '';
    const open = () => { $('gstStep').classList.add('d-none'); $('supForm').classList.remove('d-none'); };
    $('gstSkip').addEventListener('click', () => { open(); const g = norm(q.value); if (valid(g)) applyResult({ok: false}, g); $('sName').focus(); });
    async function go() {
      const g = norm(q.value);
      if (!valid(g)) { msg.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle"></i> ' + (g.length === 15 ? 'This GSTIN\'s check character is wrong — look at it again.' : 'A GSTIN has 15 characters (' + g.length + ' typed).') + '</span>'; return; }
      if (busy || g === last) return; busy = true; last = g;
      $('gstGo').disabled = true; msg.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm"></span> Searching the GST records…</span>';
      const d = await search(g); busy = false; $('gstGo').disabled = false;
      if (!d.ok && !d.setup) { last = ''; msg.innerHTML = existingNote(d) + '<span class="text-danger"><i class="bi bi-x-circle"></i> ' + esc(d.error) + '</span> <button type="button" class="btn btn-sm btn-link p-0 ms-1" id="gstHand">Fill by hand</button>';
        $('gstHand').onclick = () => { open(); applyResult({ok: false}, g); $('sName').focus(); }; return; }
      applyResult(d, g); open();
      $('gstFound').className = 'mb-3';
      $('gstFound').innerHTML = existingNote(d) + (d.ok
        ? `<div class="alert alert-success mb-0"><div class="fw-semibold mb-1"><i class="bi bi-check-circle"></i> Found in GST records ${statusBadge(d.status)}</div>
             <div class="small">${esc(d.legal_name)}${d.type ? ' · ' + esc(d.type) : ''}${d.registered_on ? ' · registered ' + esc(d.registered_on) : ''}</div>
             <div class="small mt-1">The <span class="px-1 rounded gst-filled border">green boxes</span> are filled from GST. Check them, change anything you like, and add the phone and opening balance.</div>
             ${d.status && !/^active$/i.test(d.status) ? '<div class="small text-danger fw-semibold mt-1">This GSTIN is not active — check with the supplier before buying on GST.</div>' : ''}</div>`
        : `<div class="alert alert-info mb-0 small"><i class="bi bi-info-circle"></i> ${esc(d.error)} The GSTIN and state are filled.</div>`);
      (d.ok ? document.querySelector('input[name=phone]') : $('sName')).focus();
    }
    $('gstGo').addEventListener('click', go);
    q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); go(); } });
    q.addEventListener('input', () => { msg.innerHTML = ''; if (valid(norm(q.value))) go(); });   // full valid GSTIN typed / pasted → search at once
  }

  // ---- Form GSTIN box: a changed GSTIN can be searched; the state code follows it
  const sg = $('sGstin'), sgo = $('sGstGo'), smsg = $('sGstMsg'), cmp = $('sGstCmp');
  let lastForm = norm(sg.value);
  const changed = () => { const g = norm(sg.value); return valid(g) && g !== ORIG && g !== lastForm ? g : ''; };
  sg.addEventListener('input', () => {
    const g = norm(sg.value); smsg.innerHTML = ''; cmp.classList.add('d-none'); cmp.innerHTML = '';
    if (g.length >= 2 && /^\d{2}/.test(g) && (!$('sState').value.trim() || g !== ORIG)) { $('sState').value = g.slice(0, 2); stateName(); }
    sgo.classList.toggle('d-none', !changed());
    if (g.length === 15 && !valid(g)) smsg.innerHTML = '<span class="text-danger">This GSTIN\'s check character is wrong.</span>';
  });
  sgo.addEventListener('click', async () => {
    const g = changed(); if (!g || busy) return; busy = true; sgo.disabled = true;
    smsg.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm"></span> Searching…</span>';
    const d = await search(g); busy = false; sgo.disabled = false;
    if (!d.ok) { smsg.innerHTML = existingNote(d) + '<span class="text-danger">' + esc(d.error) + '</span>'; return; }
    lastForm = g; sgo.classList.add('d-none');
    const row = (label, now, gst) => `<tr><th class="fw-normal text-muted small">${label}</th><td class="small">${esc(now) || '<span class="text-muted">—</span>'}</td><td class="small fw-semibold">${esc(gst)}</td></tr>`;
    smsg.innerHTML = '';
    cmp.classList.remove('d-none');
    cmp.innerHTML = existingNote(d) + `<div class="border rounded p-3 bg-light">
      <div class="small fw-semibold mb-1"><i class="bi bi-check-circle text-success"></i> GST records for ${esc(g)} ${statusBadge(d.status)}</div>
      <table class="table table-sm mb-2"><tr><th></th><th class="small">Now</th><th class="small">GST records</th></tr>
        ${row('Trade name', $('sName').value, d.trade_name)}${$('sLegal') ? row('Legal name', $('sLegal').value, d.legal_name) : ''}${row('Address', $('sAddr').value, d.address)}${row('State', ORIG_STATE, d.state)}</table>
      ${d.status && !/^active$/i.test(d.status) ? '<div class="small text-danger fw-semibold mb-2">This GSTIN is not active — check with the supplier before buying on GST.</div>' : ''}
      <button type="button" class="btn btn-sm btn-primary" id="gstUse">Use the GST details</button>
      <button type="button" class="btn btn-sm btn-light" id="gstKeep">Keep mine</button></div>`;
    $('gstUse').onclick = () => { applyResult(d, g); cmp.classList.add('d-none'); smsg.innerHTML = '<span class="text-success small"><i class="bi bi-check"></i> Filled from GST — check the green boxes, then Save.</span>'; };
    $('gstKeep').onclick = () => { cmp.classList.add('d-none'); };
  });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
