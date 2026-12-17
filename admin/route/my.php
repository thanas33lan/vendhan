<?php
/**
 * My Route (route collection phase 2, V062) — a route user's own day on the website: the same screens as the app
 * without GPS / camera: no check-in; collection proof is a file upload. Rules: includes/route_visits.php.
 *   (no args)          today's plan with the due badges
 *   ?c=<customer>      a customer: collect (proof upload), quotation (MRP − the admin's %), own collections / quotations
 *   ?c=…&edit=<id>     change a collection (until verified)        ?c=…&q=<id>  change a quotation (until the admin has seen it)
 *   ?tab=collections   own collections of a period (from / to)
 *   ?find=<text>&c=…   JSON: products with MRP → % → rate (never the purchase price)    ?pic=<id>&w=proof|ack  a proof photo
 */
$PAGE_TITLE = 'My Route';
$NAV = ($_GET['tab'] ?? '') === 'collections' ? 'route_mycol' : 'route_my';
require_once __DIR__ . '/../../includes/header.php';

if (!rv_ready() || !is_route_user($U)) {
    echo '<div class="alert alert-info">' . (rv_ready() ? 'This page is for route collection logins.' : 'My Route needs the database update (migration V062). Ask your software provider to run it.') . '</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if (isset($_GET['find'])) {   // product search for the quotation
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    try { exit(json_encode(rv_items($U, (int) get('c'), (string) get('find'), 30))); } catch (RuntimeException $e) { exit('[]'); }
}
if (isset($_GET['pic'])) {   // a proof / acknowledgement photo of an own collection
    $bin = rv_collection_picture($U, (int) get('pic'), get('w') === 'ack' ? 'ack' : 'proof');
    while (ob_get_level()) ob_end_clean();
    if ($bin === null) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=300');
    exit($bin);
}
/** An uploaded picture field → ['tmp' => file] or null. */
$upload = function (string $field): ?array {
    $f = $_FILES[$field] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new RuntimeException('The photo did not upload — try a smaller one.');
    return ['tmp' => $f['tmp_name']];
};
$cid = (int) get('c');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $cid = (int) post('customer_id') ?: $cid;
    try {
        if (post('action') === 'handover' && rc_money_ready()) {   // V063: cash handed to the office (the admin confirms it)
            $h = rc_handover($U, (float) post('amount'), (string) post('note'), (string) post('client_uuid'));
            flash(sprintf(__('%s handed over — waiting for the office to confirm.'), inr($h['amount'])));
            redirect('admin/route/my.php?tab=collections');
        }
        if (post('action') === 'collect') {
            $d = [];
            foreach (['client_uuid', 'mode', 'amount', 'ref_no', 'cheque_no', 'cheque_date', 'cheque_bank', 'note'] as $k) $d[$k] = post($k);
            $d['customer_id'] = $cid;
            $c = rv_collect($U, $d, $upload('proof'), $upload('ack'), (int) post('id'));
            flash(sprintf(__('%s by %s saved — awaiting verification by the office.'), inr($c['amount']), __($c['mode_label'])));
        } elseif (post('action') === 'quote') {
            $items = [];
            foreach ((array) post('item_id', []) as $i => $iid) $items[] = ['item_id' => (int) $iid, 'qty' => (float) (post('qty')[$i] ?? 0)];
            $photos = [];
            $f = $_FILES['photos'] ?? null;
            if ($f && is_array($f['name'])) foreach ($f['name'] as $i => $n) {
                if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'][$i])) $photos[] = ['tmp' => $f['tmp_name'][$i]];
            }
            $q = rv_quote_save($U, ['client_uuid' => post('client_uuid'), 'id' => (int) post('id'), 'customer_id' => $cid, 'notes' => post('notes'),
                                    'items' => $items, 'photos' => $photos, 'remove_files' => array_map('intval', (array) post('remove', []))]);
            flash(sprintf(__('Quotation %s saved · %s'), $q['no'], inr($q['total'])));
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'danger');
        if (post('action') === 'handover') redirect('admin/route/my.php?tab=collections');
        redirect('admin/route/my.php?c=' . $cid . (post('id') ? '&' . (post('action') === 'quote' ? 'q' : 'edit') . '=' . (int) post('id') : ''));
    }
    redirect('admin/route/my.php?c=' . $cid);
}

$badge = function (array $d): string {
    $h = $d['due'] > 0.5 ? '<span class="badge ' . ($d['overdue'] ? 'bg-danger' : 'text-bg-danger bg-opacity-75') . '">' . __('Due') . ' ' . inr($d['due'])
        . ($d['days'] !== null ? ' · ' . date('d-M-Y', strtotime('-' . (int) $d['days'] . ' days')) . ' · ' . days_ago(date('Y-m-d', strtotime('-' . (int) $d['days'] . ' days'))) : '') . '</span>' : '<span class="badge bg-success-subtle text-success">' . __('No due') . '</span>';
    if ($d['awaiting'] > 0.5) $h .= ' <span class="badge bg-warning text-dark">' . inr($d['awaiting']) . ' ' . __('awaiting verify') . '</span>';
    return $h;
};
$statusBadge = fn(string $s) => '<span class="badge ' . ['awaiting' => 'bg-warning text-dark', 'needs_correction' => 'bg-warning text-dark border border-dark',
    'verified' => 'bg-success', 'rejected' => 'bg-secondary', 'cancelled' => 'bg-secondary'][$s] . '">' . e(__(RV_STATUS[$s])) . '</span>';

// ------------------------------------------------------------------------------------------- own collections
if (get('tab') === 'collections') {
    $R = date_range('today');
    $rows = rv_collections($U, $R['from'], $R['to']);
    $live = array_filter($rows, fn($r) => !in_array($r['status'], ['cancelled', 'rejected'], true));
    $sum = fn($w) => array_sum(array_map(fn($r) => $r['amount'], array_filter($live, $w)));
    ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3"><h4 class="mb-0 me-auto"><i class="bi bi-cash-coin"></i> My collections</h4>
      <form class="d-flex gap-2"><input type="hidden" name="tab" value="collections"><?= date_range_field($R) ?></form></div>
    <div class="row g-3 mb-3">
      <div class="col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">Collected</div><div class="fs-3 fw-bold"><?= inr($sum(fn() => true)) ?></div></div></div></div>
      <div class="col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">Cash</div><div class="fs-4 fw-bold"><?= inr($sum(fn($r) => $r['mode'] === 'cash')) ?></div>
        <div class="small text-muted">verified <?= inr($sum(fn($r) => $r['mode'] === 'cash' && $r['status'] === 'verified')) ?> · awaiting <?= inr($sum(fn($r) => $r['mode'] === 'cash' && $r['status'] !== 'verified')) ?></div></div></div></div>
      <div class="col-md-4"><div class="card"><div class="card-body"><div class="text-muted small">Online (UPI · Bank · Cheque)</div><div class="fs-4 fw-bold"><?= inr($sum(fn($r) => $r['mode'] !== 'cash')) ?></div>
        <div class="small text-muted">verified <?= inr($sum(fn($r) => $r['mode'] !== 'cash' && $r['status'] === 'verified')) ?> · awaiting <?= inr($sum(fn($r) => $r['mode'] !== 'cash' && $r['status'] !== 'verified')) ?></div></div></div></div>
    </div>
    <?php if (rc_money_ready()): $M = rc_level_user((int) $U['id'], today(), today()); $free = max(0, $M['in_hand'] - $M['handover_pending']); ?>
    <div class="card mb-3"><div class="card-body d-flex flex-wrap align-items-center gap-3">
      <div class="me-auto"><div class="text-muted small">Cash in hand</div><div class="fs-4 fw-bold"><?= inr($M['in_hand']) ?></div>
        <?php if ($M['handover_pending'] > 0): ?><div class="small text-warning-emphasis"><?= inr($M['handover_pending']) ?> handed over — waiting for the office</div><?php endif; ?></div>
      <?php if ($free > 0.5): ?><form method="post" class="d-flex gap-2 m-0"><?= csrf_field() ?><input type="hidden" name="action" value="handover">
        <input type="hidden" name="client_uuid" value="<?= e(rv_new_uuid()) ?>">
        <input class="form-control" name="amount" type="number" min="1" step="0.01" max="<?= e((string) $free) ?>" value="<?= e((string) round($free, 2)) ?>" style="width:140px" required>
        <input class="form-control" name="note" maxlength="255" placeholder="Note (optional)" style="width:200px">
        <button class="btn btn-primary"><i class="bi bi-wallet2"></i> Hand over</button></form><?php endif; ?>
    </div></div>
    <?php endif; ?>
    <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
      <thead><tr><th>When</th><th>Customer</th><th>Mode</th><th class="text-end">Amount</th><th>Status</th><th>Proof</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?><tr>
        <td class="small"><?= e(date('d-M-Y h:i a', strtotime($r['collected_at']))) ?></td>
        <td><a href="<?= url('admin/route/my.php') ?>?c=<?= $r['customer_id'] ?>"><?= e($r['customer']) ?></a></td>
        <td><?= e($r['mode_label']) ?><?= $r['ref_no'] ? '<div class="small text-muted">' . e($r['ref_no']) . '</div>' : '' ?><?= $r['cheque_no'] ? '<div class="small text-muted">' . e($r['cheque_no'] . ' · ' . $r['cheque_bank']) . '</div>' : '' ?></td>
        <td class="text-end fw-semibold"><?= inr($r['amount'], 2) ?></td>
        <td><?= $statusBadge($r['status']) ?><?= $r['reject_reason'] ? '<div class="small text-muted">' . e($r['reject_reason'] . ($r['reject_note'] ? ' — ' . $r['reject_note'] : '')) . '</div>' : '' ?></td>
        <td><?= $r['proof'] ? '<a href="' . url('admin/route/my.php') . '?pic=' . $r['id'] . '" target="_blank"><i class="bi bi-image"></i></a>' : '' ?><?= $r['ack'] ? ' <a href="' . url('admin/route/my.php') . '?pic=' . $r['id'] . '&w=ack" target="_blank" title="Acknowledgement"><i class="bi bi-file-earmark-text"></i></a>' : '' ?></td>
        <td class="text-end"><?= $r['editable'] ? '<a class="btn btn-sm btn-outline-primary" href="' . url('admin/route/my.php') . '?c=' . $r['customer_id'] . '&edit=' . $r['id'] . '#collect">' . ($r['status'] === 'needs_correction' ? __('Correct') : __('Change')) . '</a>' : '' ?></td>
      </tr><?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No collections in this period.</td></tr><?php endif; ?>
      </tbody></table></div></div>
    <?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

// ------------------------------------------------------------------------------------------- one customer
if ($cid) {
    try { $cust = rv_customer($U, $cid); } catch (RuntimeException $e) { echo '<div class="alert alert-warning">' . e($e->getMessage()) . '</div>'; require_once __DIR__ . '/../../includes/footer.php'; exit; }
    $due = rv_due($cid);
    $edit = null; $editQ = null;
    try { if (get('edit')) $edit = rv_collection_row(rv_collection($U, (int) get('edit'))); if (get('q')) $editQ = rv_quote($U, (int) get('q')); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'danger'); }
    if ($edit && !$edit['editable']) $edit = null;
    if ($editQ && !$editQ['editable']) { echo '<div class="alert alert-info">' . e(__('The admin has already seen this quotation — it cannot be changed now.')) . '</div>'; $editQ = null; }
    $cols = rv_collections($U, date('Y-m-d', strtotime('-60 days')), today(), $cid);
    $quotes = rv_quotes($U, $cid, 20);
    ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
      <a class="btn btn-light" href="<?= url('admin/route/my.php') ?>"><i class="bi bi-arrow-left"></i></a>
      <div class="me-auto"><h4 class="mb-0"><?= e($cust['name']) ?></h4><div><?= $badge($due) ?></div></div>
      <a class="btn btn-outline-primary" href="<?= url('admin/customers/view.php') ?>?id=<?= $cid ?>"><i class="bi bi-journal-text"></i> Statement &amp; past bills</a>
    </div>
    <div class="row g-3">
    <div class="col-lg-5" id="collect"><div class="card"><div class="card-body">
      <h5 class="mb-3"><i class="bi bi-cash-coin"></i> <?= $edit ? 'Change collection' : 'Collect' ?></h5>
      <form method="post" enctype="multipart/form-data" class="row g-2">
        <?= csrf_field() ?><input type="hidden" name="action" value="collect"><input type="hidden" name="customer_id" value="<?= $cid ?>">
        <input type="hidden" name="client_uuid" value="<?= e(rv_new_uuid()) ?>"><?php if ($edit): ?><input type="hidden" name="id" value="<?= $edit['id'] ?>"><?php endif; ?>
        <div class="col-12"><div class="btn-group w-100" role="group">
          <?php foreach (RV_MODES as $k => $l): ?><input type="radio" class="btn-check" name="mode" id="m<?= $k ?>" value="<?= $k ?>" <?= ($edit['mode'] ?? 'cash') === $k ? 'checked' : '' ?>>
          <label class="btn btn-outline-primary" for="m<?= $k ?>"><?= e($l) ?></label><?php endforeach; ?></div></div>
        <div class="col-6"><label class="form-label small mb-1">Amount ₹</label><input class="form-control" name="amount" inputmode="decimal" required value="<?= e($edit['amount'] ?? '') ?>"></div>
        <div class="col-6 rm-ref"><label class="form-label small mb-1">Reference no.</label><input class="form-control" name="ref_no" maxlength="60" value="<?= e($edit['ref_no'] ?? '') ?>"></div>
        <div class="col-4 rm-chq"><label class="form-label small mb-1">Cheque no.</label><input class="form-control" name="cheque_no" maxlength="30" value="<?= e($edit['cheque_no'] ?? '') ?>"></div>
        <div class="col-4 rm-chq"><label class="form-label small mb-1">Cheque date</label><input class="form-control" type="date" name="cheque_date" value="<?= e($edit['cheque_date'] ?? '') ?>"></div>
        <div class="col-4 rm-chq"><label class="form-label small mb-1">Bank</label><input class="form-control" name="cheque_bank" maxlength="80" value="<?= e($edit['cheque_bank'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label small mb-1">Proof — photo of the cash / cheque, or the UPI / bank screenshot<?= $edit ? ' (only to replace it)' : '' ?></label>
          <input class="form-control" type="file" name="proof" accept="image/*" data-doc <?= $edit ? '' : 'required' ?>></div>
        <div class="col-12"><label class="form-label small mb-1">Photo of a written acknowledgement (optional)</label><input class="form-control" type="file" name="ack" accept="image/*" data-doc></div>
        <div class="col-12"><label class="form-label small mb-1">Note</label><input class="form-control" name="note" maxlength="250" value="<?= e($edit['note'] ?? '') ?>"></div>
        <div class="col-12"><button class="btn btn-primary w-100"><i class="bi bi-check2"></i> <?= $edit ? 'Save changes' : 'Save · awaiting verification' ?></button>
          <div class="small text-muted mt-1">Not in the customer's account until the office verifies it.</div></div>
      </form>
      <script>
      (() => { const f = document.currentScript.previousElementSibling, show = () => { const m = f.mode.value;
        f.querySelectorAll('.rm-ref').forEach(x => x.hidden = !(m === 'upi' || m === 'bank')); f.ref_no.required = m === 'upi' || m === 'bank';
        f.querySelectorAll('.rm-chq').forEach(x => x.hidden = m !== 'cheque'); ['cheque_no', 'cheque_date', 'cheque_bank'].forEach(n => f[n].required = m === 'cheque'); };
        f.querySelectorAll('[name=mode]').forEach(r => r.addEventListener('change', show)); show(); })();
      </script>
    </div></div>
    <?php if ($cols): ?><div class="card mt-3"><div class="card-body p-0"><table class="table table-sm align-middle mb-0">
      <thead><tr><th class="ps-3">Collected</th><th class="text-end">Amount</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach ($cols as $r): ?><tr><td class="ps-3 small"><?= e(date('d-M h:i a', strtotime($r['collected_at']))) ?> · <?= e($r['mode_label']) ?></td><td class="text-end"><?= inr($r['amount'], 2) ?></td>
        <td><?= $statusBadge($r['status']) ?></td><td class="text-end pe-3"><?= $r['editable'] ? '<a href="' . url('admin/route/my.php') . '?c=' . $cid . '&edit=' . $r['id'] . '#collect">' . __('Change') . '</a>' : '' ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div><?php endif; ?>
    </div>
    <div class="col-lg-7" id="quote"><div class="card"><div class="card-body">
      <h5 class="mb-1"><i class="bi bi-file-earmark-text"></i> <?= $editQ ? 'Change quotation ' . e($editQ['no']) : 'Quotation' ?></h5>
      <p class="small text-muted">Prices are MRP − the discount the admin set for this customer. You cannot change the discount.</p>
      <form method="post" enctype="multipart/form-data" id="qf">
        <?= csrf_field() ?><input type="hidden" name="action" value="quote"><input type="hidden" name="customer_id" value="<?= $cid ?>">
        <input type="hidden" name="client_uuid" value="<?= e(rv_new_uuid()) ?>"><?php if ($editQ): ?><input type="hidden" name="id" value="<?= $editQ['id'] ?>"><?php endif; ?>
        <div class="position-relative mb-2"><input class="form-control" id="qs" placeholder="Search products by name, part no. or brand" autocomplete="off">
          <div class="list-group position-absolute w-100 shadow" id="qr" style="z-index:10;max-height:320px;overflow:auto"></div></div>
        <table class="table table-sm align-middle"><thead><tr><th>Product</th><th class="text-end">MRP</th><th class="text-end">Disc.</th><th class="text-end">Rate</th><th style="width:90px">Qty</th><th class="text-end">Amount</th><th></th></tr></thead>
          <tbody id="ql"></tbody><tfoot><tr><th colspan="5" class="text-end">Total</th><th class="text-end" id="qt">₹0</th><th></th></tr></tfoot></table>
        <?php if ($editQ && $editQ['files']): ?><div class="mb-2 small">Voice / photos: <?php foreach ($editQ['files'] as $f): ?>
          <label class="me-2"><input type="checkbox" name="remove[]" value="<?= $f['id'] ?>"> remove <?= $f['kind'] === 'voice' ? '🎤 ' . (int) $f['seconds'] . ' s' : '📷 photo' ?></label><?php endforeach; ?></div><?php endif; ?>
        <div class="row g-2"><div class="col-md-6"><label class="form-label small mb-1">Photos of a handwritten list (up to 5)</label><input class="form-control" type="file" name="photos[]" accept="image/*" data-doc multiple></div>
          <div class="col-md-6"><label class="form-label small mb-1">Note</label><input class="form-control" name="notes" maxlength="400" value="<?= e($editQ['notes'] ?? '') ?>"></div></div>
        <button class="btn btn-primary mt-3"><i class="bi bi-check2"></i> Save quotation</button>
      </form>
    </div></div>
    <?php if ($quotes): ?><div class="card mt-3"><div class="card-body p-0"><table class="table table-sm align-middle mb-0">
      <thead><tr><th class="ps-3">Quotation</th><th>Date</th><th class="text-end">Total</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach ($quotes as $q): ?><tr><td class="ps-3"><?= e($q['no']) ?><?= $q['files'] ? ' <span class="small text-muted">· ' . count($q['files']) . ' 🎤/📷</span>' : '' ?></td><td class="small"><?= e(date('d-M-Y', strtotime($q['date']))) ?></td>
        <td class="text-end"><?= inr($q['total'], 2) ?></td><td><span class="badge <?= $q['status'] === 'taken' ? 'bg-primary' : 'bg-secondary' ?>"><?= e(__($q['status_label'])) ?></span></td>
        <td class="text-end pe-3"><?= $q['editable'] ? '<a href="' . url('admin/route/my.php') . '?c=' . $cid . '&q=' . $q['id'] . '#quote">' . __('Change') . '</a>' : '' ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div><?php endif; ?>
    </div></div>
    <script>
    (() => {
      const T = s => (window.t ? window.t(s) : s), money = n => '₹' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const lines = <?= json_encode(array_map(fn($l) => ['item_id' => $l['item_id'], 'name' => $l['name'], 'mrp' => $l['mrp'], 'pct' => $l['pct'], 'rate' => $l['rate'], 'qty' => $l['qty']], $editQ['lines'] ?? [])) ?>;
      const ql = document.getElementById('ql'), qs = document.getElementById('qs'), qr = document.getElementById('qr'), qt = document.getElementById('qt');
      const draw = () => {
        ql.innerHTML = lines.map((l, i) => `<tr><td>${l.name.replace(/</g, '&lt;')}<input type="hidden" name="item_id[]" value="${l.item_id}"></td><td class="text-end">${money(l.mrp)}</td>
          <td class="text-end text-muted">−${+l.pct}%</td><td class="text-end">${money(l.rate)}</td>
          <td><input class="form-control form-control-sm" name="qty[]" inputmode="decimal" value="${l.qty}" data-i="${i}"></td><td class="text-end">${money(l.rate * l.qty)}</td>
          <td><button type="button" class="btn btn-sm btn-link text-danger" data-x="${i}">×</button></td></tr>`).join('') || `<tr><td colspan="7" class="text-center text-muted small">${T('No products yet')}</td></tr>`;
        qt.textContent = money(lines.reduce((t, l) => t + l.rate * l.qty, 0));
      };
      ql.addEventListener('change', e => { const i = e.target.dataset.i; if (i !== undefined) { lines[i].qty = parseFloat(e.target.value) || 0; draw(); } });
      ql.addEventListener('click', e => { const i = e.target.dataset.x; if (i !== undefined) { lines.splice(i, 1); draw(); } });
      let tm, found = [];
      qs.addEventListener('input', () => { clearTimeout(tm); tm = setTimeout(async () => {
        const q = qs.value.trim(); if (!q) { qr.innerHTML = ''; return; }
        found = await fetch(location.pathname + '?c=<?= $cid ?>&find=' + encodeURIComponent(q)).then(r => r.json()).catch(() => []);
        qr.innerHTML = found.map((it, i) => `<button type="button" class="list-group-item list-group-item-action" data-a="${i}"><b>${it.name.replace(/</g, '&lt;')}</b>
          <span class="small text-muted d-block">${[it.brand, it.part].filter(Boolean).join(' · ')} · MRP ${money(it.mrp)} − ${+it.pct}% → <b>${money(it.rate)}</b></span></button>`).join('')
          || `<div class="list-group-item small text-muted">${T('Nothing found')}</div>`;
      }, 250); });
      qr.addEventListener('click', e => { const b = e.target.closest('[data-a]'); if (!b) return; const it = found[b.dataset.a], l = lines.find(x => x.item_id === it.id);
        if (l) l.qty += 1; else lines.push({ item_id: it.id, name: it.name, mrp: it.mrp, pct: it.pct, rate: it.rate, qty: 1 });
        qr.innerHTML = ''; qs.value = ''; draw(); qs.focus(); });
      draw();
    })();
    </script>
    <?php
    echo doc_scan_script();   // "Normal or Document?" on the photo fields
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

// ------------------------------------------------------------------------------------------- today's plan
$t = rv_today($U);
$route = $t['day']['route'] ?? ($t['plan'] && !$t['plan']['absent'] ? $t['plan']['route'] : '');
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="me-auto"><h4 class="mb-0"><i class="bi bi-signpost-2"></i> Today's plan · <?= e(date('d-M-Y')) ?></h4>
    <div class="text-muted small"><?= e($route ?: ($t['plan'] && $t['plan']['absent'] ? __('Leave today') : __('No route today'))) ?> · <?= $t['summary']['stops'] ?> stops ·
      <?= $t['summary']['visited'] ?> visited · <?= inr($t['summary']['collected']) ?> collected</div></div>
  <a class="btn btn-outline-primary" href="<?= url('admin/route/my.php') ?>?tab=collections"><i class="bi bi-cash-coin"></i> My collections</a>
</div>
<div class="alert alert-light border small"><i class="bi bi-phone"></i> Start Day, check-in with a selfie and check-out are done in the Billora app. Here you can collect (with a proof file),
  take quotations and see statements.</div>
<?php if ($t['plan'] && $t['plan']['absent']): ?><div class="alert alert-info">You are on leave today.</div>
<?php elseif (!$t['stops']): ?><div class="alert alert-info">No route today. Ask the admin to set your weekly schedule.</div><?php endif; ?>
<?php if ($t['stops']): ?>
<div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th style="width:50px">#</th><th>Customer</th><th>Due</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($t['stops'] as $s): ?><tr>
    <td><?= $s['seq'] ?></td>
    <td><a class="fw-semibold" href="<?= url('admin/route/my.php') ?>?c=<?= $s['customer_id'] ?>"><?= e($s['name']) ?></a>
      <div class="small text-muted"><?= e($s['address']) ?><?= $s['planned'] ? '' : ' · ' . __('not planned') ?><?= $s['lat'] === null ? ' · <span class="badge bg-light text-dark">' . __('No location') . '</span>' : '' ?></div></td>
    <td><?= $badge($s['due']) ?></td>
    <td><span class="badge <?= ['planned' => 'bg-light text-dark', 'checked_in' => 'bg-primary', 'visited' => 'bg-success', 'missed' => 'bg-danger-subtle text-danger'][$s['status']] ?>"><?= e(__(['planned' => 'Planned', 'checked_in' => 'Checked in', 'visited' => 'Visited', 'missed' => 'Missed'][$s['status']])) ?></span>
      <?= $s['visit'] ? '<div class="small text-muted">' . e(date('h:i a', strtotime($s['visit']['in_at']))) . ($s['visit']['minutes'] !== null ? ' · ' . $s['visit']['minutes'] . ' min' : '') . '</div>' : '' ?></td>
    <td class="text-end"><a class="btn btn-sm btn-primary" href="<?= url('admin/route/my.php') ?>?c=<?= $s['customer_id'] ?>">Collect · Quotation</a></td>
  </tr><?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>
<?= doc_scan_script() ?>
<?php require_once __DIR__ . '/../../includes/footer.php';
