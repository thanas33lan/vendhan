<?php
// Purchase return (debit note): goods sent back to the supplier.
//   ?purchase_id=  return from that supplier bill (shows what was bought, already returned, can still go back)
//   ?supplier_id=  return without a bill (pick products)
//   ?id=           view a saved return
$PAGE_TITLE = 'Purchase Return';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'delete') {
        try {
            $r = delete_purchase_return((int) post('id'));
            flash('Return ' . e($r['return_no']) . ' deleted — the goods are back in stock and the supplier due is back.');
            redirect('admin/suppliers/view.php?id=' . $r['supplier_id']);
        } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/purchases/returns.php'); }
    }
    $lines = [];
    foreach ((array) ($_POST['item_id'] ?? []) as $n => $iid) {
        $lines[] = ['item_id' => (int) $iid, 'purchase_item_id' => (int) ($_POST['pi'][$n] ?? 0), 'qty' => num($_POST['qty'][$n] ?? 0),
                    'rate' => num($_POST['rate'][$n] ?? 0), 'gst' => num($_POST['gst'][$n] ?? 0), 'serials' => (string) ($_POST['serials'][$n] ?? '')];
    }
    $reason = post('reason') === 'Other' && trim(post('reason_other')) !== '' ? trim(post('reason_other')) : post('reason');
    try {
        $snWarn = [];
        $rid = create_purchase_return([
            'supplier_id' => (int) post('supplier_id'), 'purchase_id' => (int) post('purchase_id'),
            'return_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('return_date')) ? post('return_date') : today(),
            'reason' => $reason, 'note' => post('note'), 'lines' => $lines,
        ], (int) $U['id'], $snWarn);
        $r = one("SELECT return_no, total FROM purchase_returns WHERE id = ?", [$rid]);
        if ($snWarn) flash('<i class="bi bi-upc-scan"></i> Serial numbers: ' . e(implode(' · ', $snWarn)) . '.', 'warning');
        flash('Return <strong>' . e($r['return_no']) . '</strong> saved — ' . inr($r['total']) . ' taken off the supplier due and the goods out of stock.');
        redirect('admin/purchases/return.php?id=' . $rid);
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
        redirect('admin/purchases/return.php?' . ((int) post('purchase_id') ? 'purchase_id=' . (int) post('purchase_id') : 'supplier_id=' . (int) post('supplier_id')));
    }
}

/* ---------- view a saved return */
if ($id = (int) get('id')) {
    need('purchases.returns_view');
    $r = one("SELECT r.*, s.name AS sup, s.phone, s.gstin, s.address, p.bill_no, p.bill_date, u.name AS by_name FROM purchase_returns r
              JOIN suppliers s ON s.id = r.supplier_id LEFT JOIN purchases p ON p.id = r.purchase_id LEFT JOIN users u ON u.id = r.created_by WHERE r.id = ?", [$id]);
    if (!$r) { flash('Return not found', 'danger'); redirect('admin/purchases/returns.php'); }
    $lines = all("SELECT * FROM purchase_return_items WHERE return_id = ? ORDER BY id", [$id]);
    ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 d-print-none">
  <h4 class="mb-0">Purchase Return <?= e($r['return_no']) ?></h4>
  <div class="d-flex gap-2">
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print debit note</button>
    <a class="btn btn-light" href="<?= url('admin/suppliers/view.php?id=' . $r['supplier_id']) ?>">Supplier statement →</a>
    <?php if (can('purchases.return')): ?>
    <form method="post" onsubmit="return confirm('Delete this return? The goods come back into stock and the supplier due goes back up.')">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
      <button class="btn btn-outline-danger"><i class="bi bi-trash"></i> Delete</button></form>
    <?php endif; ?>
  </div>
</div>
<div class="card print-box"><div class="card-body doc-print">
  <div class="d-flex justify-content-between">
    <div><?php if ($lt = logo_tag()): ?><div class="mb-1"><?= $lt ?></div><?php endif; ?>
      <h1 class="mb-0"><?= e(company_name()) ?></h1>
      <div class="small"><?= nl2br(e(setting('company_address', ''))) ?></div>
      <div class="small">Ph: <?= e(setting('company_phone', '')) ?><?= setting('company_gstin') ? ' · GSTIN: ' . e(setting('company_gstin')) : '' ?></div></div>
    <div class="text-end"><h4 class="mb-0">DEBIT NOTE</h4><div class="small text-muted">Purchase return</div>
      <div class="small"><strong><?= e($r['return_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($r['return_date'])) ?>
        <?php if ($r['bill_no'] || $r['purchase_id']): ?><br>Against bill: <a href="<?= url('admin/purchases/view.php?id=' . $r['purchase_id']) ?>"><?= e($r['bill_no'] ?: '#' . $r['purchase_id']) ?></a> (<?= date('d-M-Y', strtotime($r['bill_date'])) ?>)<?php endif; ?></div></div>
  </div>
  <hr>
  <div class="small mb-2"><strong>To (supplier):</strong><br><?= e($r['sup']) ?><br><?= nl2br(e($r['address'])) ?><?= $r['phone'] ? '<br>Ph: ' . e($r['phone']) : '' ?><?= $r['gstin'] ? '<br>GSTIN: ' . e($r['gstin']) : '' ?></div>
  <table>
    <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th class="num">Rate <small>with GST</small></th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $k => $l): ?>
      <tr><td><?= $k + 1 ?></td><td><?= e($l['description']) ?><?php if (($sn = serials_note($l['serials'] ?? null)) !== ''): ?><br><small class="text-muted"><?= e($sn) ?></small><?php endif; ?></td><td class="num"><?= qty_fmt($l['qty']) ?></td><td class="num"><?= money(with_gst($l['rate'], $l['gst_rate'])) ?></td>
        <td class="num"><?= qty_fmt($l['gst_rate']) ?></td><td class="num"><?= money(with_gst($l['amount'], $l['gst_rate'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row mt-2">
    <div class="col-7 small"><strong>Reason:</strong> <?= e($r['reason'] ?: '—') ?><?php if ($r['note']): ?><br><strong>Note:</strong> <?= e($r['note']) ?><?php endif; ?>
      <br><strong>Amount in words:</strong> <?= e(amount_words($r['total'])) ?></div>
    <div class="col-5"><table class="totals">
      <tr><td>Before GST</td><td class="num"><?= money($r['subtotal']) ?></td></tr>
      <tr><td>GST</td><td class="num"><?= money($r['gst_amount']) ?></td></tr>
      <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($r['total']) ?></td></tr>
    </table><div class="text-end mt-5 small">For <?= e(company_name()) ?><br><br>Authorised Signatory</div></div>
  </div>
</div></div>
<?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

need('purchases.return');
$pid = (int) get('purchase_id');
$p = $pid ? one("SELECT p.*, s.name AS sup FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$pid]) : null;
party_guard_purchase($p ?: null);
if ($pid && !$p) { flash('Purchase not found', 'danger'); redirect('admin/purchases/index.php'); }
$sid = $p ? (int) $p['supplier_id'] : (int) get('supplier_id');
$suppliers = all("SELECT id, name FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY " . supplier_last_activity_sql() . " DESC, name", [$sid]);
$bills = $sid ? all("SELECT id, bill_no, bill_date, total FROM purchases WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC LIMIT 60", [$sid]) : [];
$left = $p ? purchase_returnable($pid) : [];
$snItems = serials_returns_ready() ? array_column(all("SELECT id FROM items WHERE has_serial = 1"), 'id', 'id') : [];   // battery …: pick the serials going back
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-arrow-return-left"></i> Return goods to supplier <span class="text-muted fs-6">· <?= e(next_return_no()) ?></span></h4>
  <a class="btn btn-light" href="<?= url('admin/purchases/returns.php') ?>">All returns</a>
</div>
<form method="get" class="card mb-3"><div class="card-body py-2 row g-2 align-items-end">
  <div class="col-md-4"><label class="form-label">Supplier</label>
    <select class="form-select js-search" name="supplier_id" onchange="this.form.purchase_id.value='';this.form.submit()">
      <option value="">— select —</option>
      <?php $dueOf = party_due_options('supplier'); foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $sid === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
    </select></div>
  <div class="col-md-5"><label class="form-label">From which bill?</label>
    <select class="form-select" name="purchase_id" onchange="this.form.submit()" <?= $sid ? '' : 'disabled' ?>>
      <option value="">No bill — pick products</option>
      <?php foreach ($bills as $b): ?><option value="<?= $b['id'] ?>" <?= $pid === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['bill_no'] ?: '#' . $b['id']) ?> · <?= date('d-M-Y', strtotime($b['bill_date'])) ?> · <?= inr($b['total']) ?></option><?php endforeach; ?>
    </select></div>
</div></form>

<?php if ($sid): ?>
<form method="post" class="card" id="retForm"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="supplier_id" value="<?= $sid ?>"><input type="hidden" name="purchase_id" value="<?= $pid ?>">
  <div class="row g-2 mb-3">
    <div class="col-sm-3"><label class="form-label">Return date</label><input type="date" class="form-control" name="return_date" value="<?= today() ?>" max="<?= today() ?>"></div>
    <div class="col-sm-4"><label class="form-label">Reason</label>
      <select class="form-select" name="reason" id="reasonSel"><?php foreach (RETURN_REASONS as $x): ?><option><?= e($x) ?></option><?php endforeach; ?></select>
      <input class="form-control mt-1 d-none" name="reason_other" id="reasonOther" maxlength="60" placeholder="Type the reason"></div>
    <div class="col-sm-5"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="e.g. sent back with the van driver"></div>
  </div>
  <?php if ($p): ?>
    <p class="small text-muted mb-2">Bill <strong><?= e($p['bill_no'] ?: '#' . $p['id']) ?></strong> of <?= date('d-M-Y', strtotime($p['bill_date'])) ?> — type how many of each go back. The rate is the bill rate (with GST).</p>
    <div class="table-responsive"><table class="table table-sm align-middle line-table" id="retLines" data-no-sort>
      <thead><tr><th><?= biz('item') ?></th><th class="num">Bought</th><th class="num">Returned</th><th class="num">Can return</th><th style="width:110px">Return qty</th><th style="width:120px">Rate ₹ <small class="text-muted">with GST</small></th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
      <tbody>
      <?php foreach ($left as $l): ?>
        <tr>
          <td><input type="hidden" name="item_id[]" value="<?= (int) $l['item_id'] ?>"><input type="hidden" name="pi[]" value="<?= (int) $l['id'] ?>"><input type="hidden" name="gst[]" class="gst" value="<?= (float) $l['gst_rate'] ?>">
            <div class="fw-semibold"><?= e($l['description']) ?></div><div class="small text-muted"><?= e($l['part_number']) ?><?= $l['expiry_date'] ? ' · exp ' . date('d-M-Y', strtotime($l['expiry_date'])) : '' ?></div>
            <input type="hidden" class="sn" name="serials[]"><?php if ((isset($snItems[(int) $l['item_id']]) || serials_all_lines()) && $l['can_return'] > 0): ?><div class="sn-host" data-item="<?= (int) $l['item_id'] ?>"></div><?php endif; ?></td>
          <td class="num"><?= qty_fmt($l['qty']) ?><?= (float) $l['free_qty'] > 0 ? ' <span class="small text-success">+' . qty_fmt($l['free_qty']) . ' free</span>' : '' ?></td>
          <td class="num"><?= qty_fmt($l['returned']) ?></td>
          <td class="num fw-semibold"><?= qty_fmt($l['can_return']) ?></td>
          <td><input class="form-control form-control-sm num qty" name="qty[]" value="0" data-max="<?= $l['can_return'] ?>" <?= $l['can_return'] > 0 ? '' : 'disabled' ?>></td>
          <td><input class="form-control form-control-sm num rate" name="rate[]" value="<?= (float) $l['rate'] ?>"></td>
          <td class="num"><?= qty_fmt($l['gst_rate']) ?></td>
          <td class="num amt">0.00</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td colspan="7" class="text-end">Total (with GST) — taken off the supplier due</td><td class="num fs-5" id="retTotal">0.00</td></tr></tfoot>
    </table></div>
  <?php else: ?>
    <input class="form-control mb-2" id="retSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
    <div class="table-responsive"><table class="table table-sm align-middle line-table" id="retLines" data-no-sort>
      <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:90px">In stock</th><th style="width:100px">Qty</th><th style="width:110px">Rate ₹ <small class="text-muted">with GST</small></th><th style="width:80px">GST%</th><th class="num">Amount</th><th class="no-sort text-nowrap" style="width:40px">Action</th></tr></thead>
      <tbody></tbody>
      <tfoot><tr class="fw-bold"><td colspan="5" class="text-end">Total (with GST) — taken off the supplier due</td><td class="num fs-5" id="retTotal">0.00</td><td></td></tr></tfoot>
    </table></div>
    <div class="small text-muted mb-2" id="retEmpty"><i class="bi bi-arrow-up"></i> Search and pick the products going back. Better: choose the bill above so the rate and quantities are checked.</div>
  <?php endif; ?>
  <hr>
  <button class="btn btn-danger" id="retSave"><i class="bi bi-arrow-return-left"></i> Save return — out of stock, off supplier due</button>
</div></form>
<?php endif; ?>
<script>
<?php if ($p): ?>
(() => {
  const fmt = n => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const calc = () => { let t = 0;
    document.querySelectorAll('#retLines tbody tr').forEach(tr => {
      const q = tr.querySelector('.qty'), max = parseFloat(q.dataset.max) || 0;
      q.classList.toggle('is-invalid', (parseFloat(q.value) || 0) > max + 0.0005);
      const a = (parseFloat(q.value) || 0) * (parseFloat(tr.querySelector('.rate').value) || 0) * (1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100);
      tr.querySelector('.amt').textContent = fmt(a); t += a; });
    document.getElementById('retTotal').textContent = fmt(t); };
  document.querySelectorAll('#retLines tbody tr').forEach(tr => gstPrice(tr.querySelector('.rate'), tr.querySelector('.gst'), { both: true }));   // shown and typed with GST
  document.querySelectorAll('#retLines input').forEach(i => i.addEventListener('input', calc)); calc();
  // battery …: which units go back — the serials from this bill that are still in stock are offered
  document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('#retLines .sn-host').forEach(h => {
    const tr = h.closest('tr'), q = tr.querySelector('.qty'), sn = tr.querySelector('.sn');
    const box = SerialBox(h, { mode: 'return', itemId: +h.dataset.item, purchaseId: <?= (int) $pid ?>, value: '', qty: () => q.value, onChange: t => { sn.value = t; } });
    q.addEventListener('input', () => box.refresh());
  }));
})();
<?php elseif ($sid): ?>
lineTable({ table: '#retLines', search: '#retSearch', rate: r => parseFloat(r.purchase_price) || 0, gst: true, serials: <?= serials_returns_ready() ? "'return'" : 'false' ?>, total: '#retTotal', save: '#retSave', empty: '#retEmpty' });
<?php endif; ?>
(() => { const s = document.getElementById('reasonSel'), o = document.getElementById('reasonOther');
  if (s) s.addEventListener('change', () => { o.classList.toggle('d-none', s.value !== 'Other'); if (s.value === 'Other') o.focus(); }); })();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
