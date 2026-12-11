<?php
/**
 * Route collection → Verify (V063): what route users collected and is awaiting verification, grouped user → date,
 * with the proof photo. Verify = the money goes into the customer's account (one customer_payments row, the same way as
 * "Receive payment") and the official receipt opens on WhatsApp (Settings: automatic, or a "Send receipt" button).
 * Reject (reason + note) = back to the route user as "Needs correction"; Cancel = never counted.
 *   ?user=<id>      one route user          ?pic=<collection>&w=proof|ack   a photo
 * POST (fetch → JSON, or a normal form): verify id · reject id reason_id note · cancel id · verify_all user_id ids[]
 */
$PAGE_TITLE = 'Verify Collections';
$NAV = 'route_verify';
require_once __DIR__ . '/../../includes/header.php';
need('route.verify');

if (!rc_money_ready()) {
    echo '<div class="alert alert-warning">Verify needs the database update (migration V063). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if (isset($_GET['pic'])) {
    $c = one("SELECT customer_id FROM route_collections WHERE id = ?", [(int) get('pic')]);
    $bin = $c && party_allowed('customer', (int) $c['customer_id']) ? rv_collection_picture($U, (int) get('pic'), get('w') === 'ack' ? 'ack' : 'proof') : null;
    while (ob_get_level()) ob_end_clean();
    if ($bin === null) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=600');
    exit($bin);
}
$auto = setting('route_receipt_auto', '1') === '1';
$json = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = (string) post('action');
    $res = ['ok' => true];
    try {
        $guard = function (int $id): void {   // a login limited to its own customers verifies only theirs
            $c = rc_get($id);
            if (!party_allowed('customer', (int) $c['customer_id'])) throw new RuntimeException('Collection not found.');
        };
        if ($act === 'verify') {
            $guard((int) post('id'));
            $pid = rc_verify((int) post('id'), (int) $U['id']);
            $res['receipt'] = rc_receipt($pid);
            $res['msg'] = __('Verified — it is in the customer\'s account now.');
        } elseif ($act === 'reject') {
            $guard((int) post('id'));
            rc_reject((int) post('id'), (int) post('reason_id'), (string) post('note'), (int) $U['id']);
            $res['msg'] = __('Sent back to the route user as "Needs correction".');
        } elseif ($act === 'cancel') {
            $guard((int) post('id'));
            rc_cancel((int) post('id'), (int) $U['id']);
            $res['msg'] = __('Collection cancelled — it is not counted anywhere.');
        } elseif ($act === 'verify_all') {
            $n = 0; $sum = 0.0; $fail = [];
            foreach (array_map('intval', (array) ($_POST['ids'] ?? [])) as $id) {   // exactly the ones shown on the page
                try {
                    $c = rc_get($id);
                    if ((int) $c['user_id'] !== (int) post('user_id') || !party_allowed('customer', (int) $c['customer_id'])) continue;
                    rc_verify($id, (int) $U['id']); $n++; $sum += (float) $c['amount'];
                } catch (RuntimeException $e) { $fail[] = $e->getMessage(); }
            }
            $res['msg'] = __('{n} collections verified ({amount}).', ['n' => $n, 'amount' => inr($sum)]) . ($fail ? ' ' . __('Not verified: {list}', ['list' => implode(' · ', array_unique($fail))]) : '');
        } else throw new RuntimeException('Unknown action.');
    } catch (RuntimeException $e) {
        $res = ['ok' => false, 'error' => $e->getMessage()];
    }
    if ($json) {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode($res, JSON_UNESCAPED_UNICODE));
    }
    flash(e($res['ok'] ? $res['msg'] : $res['error']), $res['ok'] ? 'success' : 'danger');
    redirect('admin/route/verify.php' . (get('user') ? '?user=' . (int) get('user') : ''));
}

$uf = (int) get('user');
$Q = rc_queue($uf ?: null);
foreach ($Q as $u => &$g) {   // hide customers outside a limited login's own
    foreach ($g['days'] as $d => &$rows) $rows = array_values(array_filter($rows, fn($r) => party_allowed('customer', (int) $r['customer_id'])));
    unset($rows);
    $g['days'] = array_filter($g['days']);
    $all = array_merge(...array_values($g['days'] ?: [[]]));
    $g['count'] = count($all); $g['total'] = round(array_sum(array_column($all, 'amount')), 2);
    if (!$g['count']) unset($Q[$u]);
}
unset($g);
$sent = all("SELECT r.*, c.name customer, u.name user_name, rr.label reason FROM route_collections r JOIN customers c ON c.id = r.customer_id LEFT JOIN users u ON u.id = r.user_id
             LEFT JOIN route_reasons rr ON rr.id = r.reject_reason_id WHERE r.status = 'needs_correction'" . ($uf ? ' AND r.user_id = ' . $uf : '') . " ORDER BY r.verified_at DESC LIMIT 200");
$sent = array_values(array_filter($sent, fn($r) => party_allowed('customer', (int) $r['customer_id'])));
$reasons = all("SELECT id, label FROM route_reasons WHERE type = 'reject' AND active = 1 ORDER BY sort, id");
$users = route_users();
$modeBadge = ['cash' => 'bg-success-subtle text-success-emphasis', 'upi' => 'bg-primary-subtle text-primary-emphasis', 'bank' => 'bg-info-subtle text-info-emphasis', 'cheque' => 'bg-warning-subtle text-warning-emphasis'];
?>
<div class="d-flex flex-wrap align-items-end gap-2 mb-3">
  <div class="me-auto"><h4 class="mb-0"><i class="bi bi-patch-check"></i> Verify collections</h4>
    <div class="text-muted small">Verified money goes into the customer's account and the receipt opens on WhatsApp<?= $auto ? '' : ' (one tap)' ?>. Rejected ones go back to the route user to fix.</div></div>
  <form class="d-flex gap-2" method="get">
    <select name="user" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width:180px">
      <option value="">All route users</option>
      <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= $uf === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?>
    </select>
  </form>
</div>

<?php if (!$Q): ?>
  <div class="card"><div class="card-body text-center text-muted py-5"><i class="bi bi-check2-all fs-1 d-block mb-2 text-success"></i>Nothing waits for verification.</div></div>
<?php endif; ?>

<?php foreach ($Q as $g): $ids = []; foreach ($g['days'] as $rows) foreach ($rows as $r) $ids[] = (int) $r['id']; ?>
<div class="card mb-3 rv-user"><div class="card-header d-flex flex-wrap align-items-center gap-2">
  <div class="me-auto"><strong><?= e($g['name']) ?></strong> · <span class="text-muted"><?= $g['count'] ?> awaiting · <?= inr($g['total']) ?></span></div>
  <form method="post" class="m-0 js-verify-all" data-count="<?= $g['count'] ?>" data-total="<?= e(inr($g['total'])) ?>" data-name="<?= e($g['name']) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="verify_all"><input type="hidden" name="user_id" value="<?= $g['user_id'] ?>">
    <?php foreach ($ids as $i): ?><input type="hidden" name="ids[]" value="<?= $i ?>"><?php endforeach; ?>
    <button class="btn btn-success btn-sm"><i class="bi bi-check2-all"></i> Verify all for <?= e($g['name']) ?></button>
  </form>
</div>
<div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th>Customer</th><th>Mode</th><th class="text-end">Amount</th><th>Proof</th><th class="text-end" style="min-width:230px"></th></tr></thead>
  <tbody>
  <?php foreach ($g['days'] as $day => $rows): ?>
    <tr class="table-light"><td colspan="5" class="small fw-semibold"><?= e(date('D, d-M-Y', strtotime($day))) ?> · <?= count($rows) ?> · <?= inr(array_sum(array_column($rows, 'amount'))) ?></td></tr>
    <?php foreach ($rows as $r): $pic = url('admin/route/verify.php') . '?pic=' . (int) $r['id']; ?>
    <tr data-id="<?= (int) $r['id'] ?>">
      <td><a href="<?= url('admin/customers/view.php?id=' . (int) $r['customer_id']) ?>" class="fw-semibold"><?= e($r['customer']) ?></a>
        <div class="small text-muted"><?= e(date('h:i a', strtotime($r['collected_at']))) ?><?= $r['note'] ? ' · ' . e($r['note']) : '' ?></div></td>
      <td><span class="badge <?= $modeBadge[$r['mode']] ?>"><?= e(RC_PAY_MODE[$r['mode']]) ?></span>
        <?php if ($r['ref_no']): ?><div class="small text-muted">Ref <?= e($r['ref_no']) ?></div><?php endif; ?>
        <?php if ($r['cheque_no']): ?><div class="small text-muted">No. <?= e($r['cheque_no']) ?> · <?= e($r['cheque_bank']) ?> · <?= e(date('d-M-Y', strtotime($r['cheque_date']))) ?></div><?php endif; ?></td>
      <td class="text-end fw-semibold"><?= inr($r['amount']) ?></td>
      <td><?php if ($r['proof_id']): ?><a href="<?= e($pic) ?>&w=proof" class="js-pic"><img src="<?= e($pic) ?>&w=proof" alt="Proof" class="rounded border" style="height:48px;width:64px;object-fit:cover" loading="lazy"></a><?php endif; ?>
        <?php if ($r['ack_id']): ?><a href="<?= e($pic) ?>&w=ack" class="js-pic ms-1"><img src="<?= e($pic) ?>&w=ack" alt="Acknowledgement" class="rounded border" style="height:48px;width:48px;object-fit:cover" loading="lazy"></a><?php endif; ?></td>
      <td class="text-end"><div class="js-acts">
        <button class="btn btn-success btn-sm js-verify"><i class="bi bi-check2"></i> Verify</button>
        <button class="btn btn-outline-danger btn-sm js-reject"><i class="bi bi-x"></i> Reject</button></div>
        <div class="js-done small d-none"></div></td>
    </tr>
    <?php endforeach; ?>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
<?php endforeach; ?>

<?php if ($sent): ?>
<h6 class="mt-4">Sent back — waiting for the route user to fix <span class="badge bg-warning text-dark"><?= count($sent) ?></span></h6>
<div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th>Route user</th><th>Customer</th><th>Mode</th><th class="text-end">Amount</th><th>Reason</th><th></th></tr></thead><tbody>
  <?php foreach ($sent as $r): ?><tr data-id="<?= (int) $r['id'] ?>">
    <td><?= e($r['user_name']) ?><div class="small text-muted"><?= e(date('d-M h:i a', strtotime($r['collected_at']))) ?></div></td>
    <td><?= e($r['customer']) ?></td><td><?= e(RC_PAY_MODE[$r['mode']]) ?></td><td class="text-end"><?= inr($r['amount']) ?></td>
    <td class="small"><?= e($r['reason'] ?? '') ?><?= $r['reject_note'] ? ' — ' . e($r['reject_note']) : '' ?></td>
    <td class="text-end"><form method="post" class="m-0" onsubmit="return confirm('Cancel this collection? It will not be counted anywhere.')"><?= csrf_field() ?>
      <input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
      <button class="btn btn-outline-secondary btn-sm">Cancel it</button></form></td>
  </tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>

<div class="modal fade" id="rjModal" tabindex="-1"><div class="modal-dialog"><form class="modal-content" id="rjForm">
  <div class="modal-header"><h5 class="modal-title">Reject — send back to fix</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <label class="form-label">Reason</label>
    <select class="form-select mb-3" name="reason_id" required><option value="">Choose…</option>
      <?php foreach ($reasons as $r): ?><option value="<?= (int) $r['id'] ?>"><?= e($r['label']) ?></option><?php endforeach; ?></select>
    <label class="form-label">Note <span class="text-muted small">(needed for "Other")</span></label>
    <input class="form-control" name="note" maxlength="255">
    <div class="text-danger small mt-2 d-none" id="rjErr"></div>
  </div>
  <div class="modal-footer"><button class="btn btn-danger">Reject</button></div>
</form></div></div>
<div class="modal fade" id="picModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
  <div class="modal-body p-1 text-center"><img id="picBig" src="" alt="" style="max-width:100%;max-height:80vh"></div></div></div></div>

<script>
(() => {
  const AUTO = <?= $auto ? 'true' : 'false' ?>, CSRF = <?= json_encode(csrf_token()) ?>, URL_ = <?= json_encode(url('admin/route/verify.php')) ?>;
  const send = async (body) => {
    const fd = new FormData(); fd.append('_csrf', CSRF);
    for (const [k, v] of Object.entries(body)) fd.append(k, v);
    const r = await fetch(URL_, {method: 'POST', body: fd, headers: {'X-Requested-With': 'fetch'}});
    return r.json();
  };
  const done = (tr, html, cls) => {
    tr.querySelector('.js-acts').classList.add('d-none');
    const d = tr.querySelector('.js-done'); d.classList.remove('d-none'); d.className = 'js-done small ' + cls; d.innerHTML = html;
  };
  document.querySelectorAll('.js-verify').forEach(b => b.addEventListener('click', async () => {
    const tr = b.closest('tr'); b.disabled = true;
    const w = AUTO ? window.open('', '_blank') : null;   // opened in the click itself, so the browser allows it
    try {
      const j = await send({action: 'verify', id: tr.dataset.id});
      if (!j.ok) { if (w) w.close(); alert(j.error); b.disabled = false; return; }
      const rc = j.receipt || {};
      if (w) { if (rc.wa) w.location = rc.wa; else if (rc.page) w.location = rc.page; else w.close(); }
      done(tr, '<span class="text-success fw-semibold"><i class="bi bi-check2-circle"></i> Verified</span> ' +
        (rc.wa ? '<a class="btn btn-sm btn-outline-success ms-1" target="_blank" href="' + rc.wa + '"><i class="bi bi-whatsapp"></i> Send receipt</a>' : '') +
        (rc.page ? '<a class="btn btn-sm btn-link" target="_blank" href="' + rc.page + '">Receipt</a>' : ''), '');
    } catch (e) { if (w) w.close(); alert('Could not verify — check the connection.'); b.disabled = false; }
  }));
  let rjRow = null; const rjM = new bootstrap.Modal(document.getElementById('rjModal')), rjF = document.getElementById('rjForm'), rjE = document.getElementById('rjErr');
  document.querySelectorAll('.js-reject').forEach(b => b.addEventListener('click', () => { rjRow = b.closest('tr'); rjF.reset(); rjE.classList.add('d-none'); rjM.show(); }));
  rjF.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const j = await send({action: 'reject', id: rjRow.dataset.id, reason_id: rjF.reason_id.value, note: rjF.note.value});
    if (!j.ok) { rjE.textContent = j.error; rjE.classList.remove('d-none'); return; }
    rjM.hide(); done(rjRow, '<span class="text-warning-emphasis fw-semibold"><i class="bi bi-arrow-return-left"></i> Sent back</span>', '');
  });
  document.querySelectorAll('.js-verify-all').forEach(f => f.addEventListener('submit', (ev) => {
    if (!confirm('Verify all ' + f.dataset.count + ' collections of ' + f.dataset.name + ' — ' + f.dataset.total + '?\nThey go into the customers\' accounts.')) ev.preventDefault();
  }));
  const pm = new bootstrap.Modal(document.getElementById('picModal'));
  document.querySelectorAll('.js-pic').forEach(a => a.addEventListener('click', (ev) => { ev.preventDefault(); document.getElementById('picBig').src = a.href; pm.show(); }));
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
