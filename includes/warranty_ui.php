<?php
/** The parts the warranty pages of the website share: the search in the shop's records, and the two forms of a unit at the company. */
require_once __DIR__ . '/warranty.php';

/** Search box: a serial number, a bill number or a product name. warranty_find_js() makes it work: warrantyFind(row => …). */
function warranty_find_html(): string
{
    return '<div class="input-group" style="max-width:560px"><span class="input-group-text"><i class="bi bi-upc-scan"></i></span><input class="form-control" type="search" id="wfQ" autocomplete="off" maxlength="200" placeholder="Serial number, bill number or product"><button class="btn btn-outline-primary" type="button" id="wfGo">Find</button></div>'
        . '<div class="form-text">It fills in the product, the bill and the warranty. You can also type them yourself.</div><div class="list-group mt-2" id="wfList" style="max-width:760px" role="status"></div>';
}

function warranty_find_js(): string
{
    $u = json_encode(url('admin/api/warranty_lookup.php'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    return <<<JS
<script>
function warrantyFind(use) {
  const q = document.getElementById('wfQ'), list = document.getElementById('wfList'); let seq = 0;
  const el = (t, c, x) => { const n = document.createElement(t); n.className = c; if (x) n.textContent = x; return n; };
  const run = async () => {
    const v = q.value.trim(), my = ++seq; list.textContent = ''; if (v.length < 2) return;
    let r = []; try { r = (await (await fetch($u + '?q=' + encodeURIComponent(v), { cache: 'no-store' })).json()).rows || []; } catch (e) { if (my === seq) list.append(el('div', 'text-danger small', 'The search did not work. Try again.')); return; }
    if (my !== seq) return;
    if (!r.length) return list.append(el('div', 'text-muted small', 'Nothing found in your bills or products. Type the details below.'));
    r.forEach(u => {
      const b = el('button', 'list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-3'), t = el('div', ''); b.type = 'button';
      t.append(el('div', 'fw-semibold', u.product + (u.serial ? ' · ' + u.serial : ''))); if (u.text) t.append(el('div', 'small text-muted', u.text));
      if (u.away) t.append(el('div', 'small text-danger', 'At the company since ' + u.away.sent_on.split('-').reverse().join('-') + ' (' + u.away.no + ')'));
      if (u.job) t.append(el('div', 'small text-danger', 'Already taken in: ' + u.job.no));
      t.setAttribute('translate', 'no'); b.append(t);
      if (u.state) b.append(el('span', 'badge flex-shrink-0 ' + (u.state === 'over' ? 'bg-danger' : 'bg-success'), (u.state === 'over' ? 'Warranty over ' : 'Under warranty until ') + u.warranty_until.split('-').reverse().join('-')));
      b.onclick = () => { list.textContent = ''; use(u); }; list.append(b);
    });
  };
  document.getElementById('wfGo').onclick = run;
  q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); run(); } });   // a barcode scanner ends with Enter
}
</script>
JS;
}

/** The fields of "send to the company" ($own = the shop's own unit: product and number are typed or found). $sup: chosen supplier. */
function claim_send_fields(int $sup = 0): string
{
    $o = '<option value="">Another company (type it below)</option>';
    foreach (claim_suppliers() as $s) $o .= '<option value="' . $s['id'] . '"' . ((int) $s['id'] === $sup ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    return '<input type="hidden" name="uuid" value="' . bin2hex(random_bytes(16)) . '"><div class="row g-3">'
        . '<div class="col-12"><label class="form-label">Supplier</label><select class="form-select" name="supplier_id" data-no-tr onchange="this.form.company.closest(\'.col-12\').hidden = !!this.value">' . $o . '</select></div>'
        . '<div class="col-12"' . ($sup ? ' hidden' : '') . '><label class="form-label">Company or distributor</label><input class="form-control" name="company" maxlength="150"></div>'
        . '<div class="col-sm-6"><label class="form-label">Sent on</label><input class="form-control" type="date" name="sent_on" required max="' . today() . '" value="' . today() . '"></div>'
        . '<div class="col-sm-6"><label class="form-label">Complaint number</label><input class="form-control" name="ref_no" maxlength="80" placeholder="From the company"></div>'
        . '<div class="col-12"><label class="form-label">Sent by</label><input class="form-control" name="courier" maxlength="150" placeholder="Courier and docket number, or the person"></div>'
        . '<div class="col-12"><label class="form-label"><i class="bi bi-lock"></i> Private note</label><input class="form-control" name="note" maxlength="500"></div></div>';
}

/** The form "it came back" of one unit, posted to the page it is on (action=claim_back). */
function claim_back_form(array $c): string
{
    $n = (int) $c['id']; $r = '';
    foreach (CLAIM_OUTCOMES as $k => [$l, $i]) $r .= '<input type="radio" class="btn-check" name="outcome" id="co' . $n . $k . '" value="' . $k . '" required><label class="btn btn-sm btn-outline-' . ($k === 'rejected' ? 'danger' : 'primary') . '" for="co' . $n . $k . '"><i class="bi ' . $i . '"></i> ' . e($l) . '</label>';
    return '<form method="post" class="js-claim-back">' . csrf_field() . '<input type="hidden" name="action" value="claim_back"><input type="hidden" name="claim" value="' . $n . '">'
        . '<p class="mb-3"><strong data-no-tr>' . e($c['product']) . '</strong>' . ($c['serial_out'] !== null ? '<br><span class="small text-muted">Serial number</span> <span class="font-monospace" data-no-tr>' . e($c['serial_out']) . '</span>' : '') . '<br><span class="small text-muted" data-no-tr>' . e($c['company']) . ' · ' . date('d-M-Y', strtotime($c['sent_on'])) . '</span></p>'
        . '<div class="d-flex flex-wrap gap-2 mb-3" role="radiogroup" aria-label="What came back">' . $r . '</div><div class="row g-3">'
        . '<div class="col-12" data-new hidden><label class="form-label">New serial number</label><input class="form-control" name="serial_in" maxlength="80" autocomplete="off"' . ($c['serial_out'] !== null ? ' data-must' : '') . '></div>'
        . '<div class="col-sm-6"><label class="form-label">Came back on</label><input class="form-control" type="date" name="back_on" required min="' . e($c['sent_on']) . '" max="' . today() . '" value="' . today() . '"></div>'
        . '<div class="col-sm-6" data-amt hidden><label class="form-label">Amount ₹</label><input class="form-control" name="amount" inputmode="decimal"></div>'
        . '<div class="col-12"><label class="form-label"><i class="bi bi-lock"></i> Private note</label><input class="form-control" name="note" maxlength="500"></div>'
        . ($c['job_id'] ? '' : '<div class="col-12 small text-muted" data-credit hidden>The stock count does not change here. Enter a purchase return for the credit.</div>')
        . '</div><button class="btn btn-primary mt-3"><i class="bi bi-check-lg"></i> Save</button></form>';
}

function claim_back_js(): string
{
    return <<<'JS'
<script>
document.querySelectorAll('.js-claim-back').forEach(f => {
  const sync = () => {
    const o = (f.querySelector('[name=outcome]:checked') || {}).value, n = f.querySelector('[data-new]'), cr = f.querySelector('[data-credit]');
    n.hidden = o !== 'replaced'; f.serial_in.required = o === 'replaced' && 'must' in f.serial_in.dataset; f.querySelector('[data-amt]').hidden = o !== 'credit' && o !== 'repaired'; if (cr) cr.hidden = o !== 'credit';
  };
  f.addEventListener('change', sync); sync();
  f.addEventListener('submit', () => setTimeout(() => f.querySelectorAll('button').forEach(b => b.disabled = true)));
});
</script>
JS;
}

/** The posts both pages share; true = it was one of them. $job: the job of the page, null on the list. */
function claim_post(string $act, ?array $job, array $u): bool
{
    if (!in_array($act, ['claim_send', 'claim_back', 'claim_undo', 'claim_off'], true)) return false;
    need('service.manage');
    if ($act === 'claim_send') { claim_send($_POST, $job, $u); flash('Marked as sent to the company.'); return true; }
    $c = claim_get((int) post('claim'), $u) ?? ($job ? (array_column(claims_of_job((int) $job['id']), null, 'id')[(int) post('claim')] ?? null) : null);
    if (!$c) throw new RuntimeException('This entry was not found.');
    if ($act === 'claim_back') { claim_back((int) $c['id'], $_POST, $u); flash('Saved: ' . CLAIM_OUTCOMES[post('outcome')][0] . '.'); }
    else { claim_undo((int) $c['id'], $act === 'claim_off', $u); flash($act === 'claim_off' ? 'Taken off the list.' : 'It is marked as still at the company.'); }
    return true;
}

/** One unit's way as a table row cell / card text: outcome with the new number, amount and note. */
function claim_result_html(array $c): string
{
    if (!$c['back_on']) return '<span class="badge bg-' . ($c['days'] > CLAIM_LATE_DAYS ? 'danger' : 'warning text-dark') . '">At the company · ' . $c['days'] . ((int) $c['days'] === 1 ? ' day' : ' days') . '</span>';
    [$l, $i, $col] = CLAIM_OUTCOMES[$c['outcome']];
    return '<span class="badge bg-' . $col . ($col === 'info' ? ' text-dark' : '') . '"><i class="bi ' . $i . '"></i> ' . e($l) . '</span> <span class="small text-muted">' . date('d-M-Y', strtotime($c['back_on'])) . '</span>'
        . ($c['serial_in'] ? '<div class="small">New: <span class="font-monospace fw-semibold" data-no-tr>' . e($c['serial_in']) . '</span></div>' : '') . ($c['amount'] > 0 ? '<div class="small">' . inr($c['amount']) . '</div>' : '')
        . ($c['note_back'] ? '<div class="small text-muted" data-no-tr>' . e($c['note_back']) . '</div>' : '');
}
