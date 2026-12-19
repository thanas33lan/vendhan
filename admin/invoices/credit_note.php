<?php
// Sales return (credit note): goods a customer brings back.
//   ?invoice_id=   from that bill (what was sold, already returned, can still come back — at the bill's rate)
//   ?bill=         find a bill by its number
//   ?customer_id=  without a bill, for that customer (pick products);  ?walkin=1  without a bill, walk-in customer
//   ?id=           view / print a saved credit note
$PAGE_TITLE = 'Sales Return';
$NAV = 'creditnotes';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/credit_notes.php';

if (!credit_notes_ready()) {
    echo '<div class="alert alert-warning">Sales returns need the database update (migration V035). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'delete') {
        need('creditnotes.delete');
        try {
            $cn = delete_credit_note((int) post('id'));
            flash('Credit note ' . e($cn['note_no']) . ' deleted' . ($cn['restock'] ? ' — the goods are out of stock again' : '') . '.');
            redirect($cn['invoice_id'] ? 'admin/invoices/view.php?id=' . $cn['invoice_id'] : 'admin/invoices/credit_notes.php');
        } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/invoices/credit_notes.php'); }
    }
    need('creditnotes.create');
    $lines = [];
    foreach ((array) ($_POST['qty'] ?? []) as $n => $qty) {
        $lines[] = ['invoice_item_id' => (int) ($_POST['ii'][$n] ?? 0), 'item_id' => (int) ($_POST['item_id'][$n] ?? 0), 'qty' => num($qty),
                    'rate' => num($_POST['rate'][$n] ?? 0), 'gst' => num($_POST['gst'][$n] ?? 0), 'serials' => (string) ($_POST['serials'][$n] ?? '')];
    }
    $reason = post('reason') === 'Other' && trim(post('reason_other')) !== '' ? trim(post('reason_other')) : post('reason');
    $back = (int) post('invoice_id') ? 'invoice_id=' . (int) post('invoice_id') : ((int) post('customer_id') ? 'customer_id=' . (int) post('customer_id') : 'walkin=1');
    try {
        $warn = [];
        $id = create_credit_note([
            'invoice_id' => (int) post('invoice_id'), 'customer_id' => (int) post('customer_id'),
            'customer_name' => post('customer_name'), 'customer_phone' => post('customer_phone'), 'note_type' => post('note_type'),
            'note_date' => post('note_date'), 'reason' => $reason, 'note' => post('note'),
            'restock' => post('restock') !== '0', 'refund_mode' => post('settle') === 'refund' ? (post('refund_mode') ?: 'Cash') : '',
            'lines' => $lines,
        ], (int) $U['id'], $warn);
        $cn = one("SELECT note_no, total, refund_mode FROM credit_notes WHERE id = ?", [$id]);
        if ($warn) flash('<i class="bi bi-upc-scan"></i> Serial numbers: ' . e(implode(' · ', $warn)) . '.', 'warning');
        flash('Credit note <strong>' . e($cn['note_no']) . '</strong> saved — ' . inr($cn['total'])
            . ($cn['refund_mode'] !== null ? ' refunded (' . e($cn['refund_mode']) . ').' : ' taken off the customer\'s due.'));
        redirect('admin/invoices/credit_note.php?id=' . $id);
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
        redirect('admin/invoices/credit_note.php?' . $back);
    }
}

/* ---------- view / print a saved credit note */
if ($id = (int) get('id')) {
    need('creditnotes.view');
    $cn = one("SELECT cn.*, i.invoice_no, i.invoice_date, c.gstin, c.address, c.legal_name, u.name AS by_name FROM credit_notes cn
               LEFT JOIN invoices i ON i.id = cn.invoice_id LEFT JOIN customers c ON c.id = cn.customer_id
               LEFT JOIN users u ON u.id = cn.created_by WHERE cn.id = ?", [$id]);
    if (!$cn) { flash('Credit note not found', 'danger'); redirect('admin/invoices/credit_notes.php'); }
    $lines = all("SELECT * FROM credit_note_items WHERE credit_note_id = ? ORDER BY id", [$id]);
    $gstOn = $cn['note_type'] === 'gst';
    ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 d-print-none">
  <h4 class="mb-0">Credit Note <?= e($cn['note_no']) ?></h4>
  <div class="d-flex gap-2">
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print credit note</button>
    <?php if ($cn['customer_phone']): ?><a class="btn btn-outline-success" target="_blank" rel="noopener" href="<?= e(wa_link($cn['customer_phone'], 'Hello ' . $cn['customer_name'] . ', credit note ' . $cn['note_no'] . ' dated ' . date('d-M-Y', strtotime($cn['note_date'])) . ' for Rs.' . money($cn['total']) . ' from ' . company_name() . ($cn['refund_mode'] !== null ? ' (refunded by ' . $cn['refund_mode'] . ').' : ' has been taken off your account.'))) ?>"><i class="bi bi-whatsapp"></i> WhatsApp</a><?php endif; ?>
    <?php if ($cn['customer_id']): ?><a class="btn btn-light" href="<?= url('admin/customers/view.php?id=' . $cn['customer_id']) ?>">Customer statement →</a><?php endif; ?>
    <?php if (can('creditnotes.delete')): ?>
    <form method="post" onsubmit="return confirm('Delete this credit note? <?= $cn['restock'] ? 'The goods go out of stock again and ' : '' ?>the amount goes back on the customer\'s due.')">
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
    <div class="text-end"><h4 class="mb-0">CREDIT NOTE</h4><div class="small text-muted">Sales return</div>
      <div class="small"><strong><?= e($cn['note_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($cn['note_date'])) ?>
        <?php if ($cn['invoice_id']): ?><br>Against bill: <a href="<?= url('admin/invoices/view.php?id=' . $cn['invoice_id']) ?>"><?= e($cn['invoice_no'] ?: '#' . $cn['invoice_id']) ?></a><?= $cn['invoice_date'] ? ' (' . date('d-M-Y', strtotime($cn['invoice_date'])) . ')' : '' ?><?php endif; ?></div></div>
  </div>
  <hr>
  <div class="small mb-2"><strong>Customer:</strong><br><?= e($cn['legal_name'] ?: $cn['customer_name']) ?><?= $cn['address'] ? '<br>' . nl2br(e($cn['address'])) : '' ?><?= $cn['customer_phone'] ? '<br>Ph: ' . e($cn['customer_phone']) : '' ?><?= $cn['gstin'] ? '<br>GSTIN: ' . e($cn['gstin']) : '' ?></div>
  <table>
    <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th class="num">Rate</th><?php if ($gstOn): ?><th class="num">Taxable</th><th class="num">GST%</th><?php endif; ?><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $k => $l): ?>
      <tr><td><?= $k + 1 ?></td><td><?= e($l['description']) ?><?php if ($l['hsn_code']): ?><br><small class="text-muted">HSN <?= e($l['hsn_code']) ?></small><?php endif; ?><?php if (($sn = serials_note($l['serials'] ?? null)) !== ''): ?><br><small class="text-muted"><?= e($sn) ?></small><?php endif; ?></td>
        <td class="num"><?= qty_fmt($l['qty']) ?></td><td class="num"><?= money($l['rate']) ?></td>
        <?php if ($gstOn): ?><td class="num"><?= money($l['taxable_amount']) ?></td><td class="num"><?= qty_fmt($l['gst_rate']) ?></td><?php endif; ?>
        <td class="num"><?= money($l['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row mt-2">
    <div class="col-7 small"><strong>Reason:</strong> <?= e($cn['reason'] ?: '—') ?><?php if ($cn['note']): ?><br><strong>Note:</strong> <?= e($cn['note']) ?><?php endif; ?>
      <br><strong>Settled:</strong> <?= $cn['refund_mode'] !== null ? 'Refunded by ' . e($cn['refund_mode']) : 'Adjusted in the customer\'s account' ?>
      <?= $cn['restock'] ? '' : '<br><strong>Goods:</strong> damaged — not taken back into stock' ?>
      <br><strong>Amount in words:</strong> <?= e(amount_words($cn['total'])) ?></div>
    <div class="col-5"><table class="totals">
      <tr><td>Taxable value</td><td class="num"><?= money($cn['taxable_value']) ?></td></tr>
      <?php if ((float) $cn['igst'] > 0): ?><tr><td>IGST</td><td class="num"><?= money($cn['igst']) ?></td></tr><?php endif; ?>
      <?php if ((float) $cn['cgst'] > 0 || (float) $cn['sgst'] > 0): ?><tr><td>CGST</td><td class="num"><?= money($cn['cgst']) ?></td></tr><tr><td>SGST</td><td class="num"><?= money($cn['sgst']) ?></td></tr><?php endif; ?>
      <?php if ((float) $cn['round_off'] != 0): ?><tr><td>Round off</td><td class="num"><?= money($cn['round_off']) ?></td></tr><?php endif; ?>
      <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($cn['total']) ?></td></tr>
    </table><div class="text-end mt-5 small">For <?= e(company_name()) ?><br><br>Authorised Signatory</div></div>
  </div>
</div></div>
<?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

need('creditnotes.create');
if (($billNo = trim((string) get('bill'))) !== '') {
    $f = one("SELECT id FROM invoices WHERE invoice_no = ? OR invoice_no LIKE ? ORDER BY invoice_no = ? DESC, id DESC LIMIT 1", [$billNo, '%' . $billNo, $billNo]);
    if ($f) redirect('admin/invoices/credit_note.php?invoice_id=' . $f['id']);
    flash('No bill ' . e($billNo) . ' found.', 'warning');
}
$invId = (int) get('invoice_id');
$inv = $invId ? one("SELECT * FROM invoices WHERE id = ?", [$invId]) : null;
party_guard_bill($inv ?: null);
if ($invId && !$inv) { flash('Bill not found', 'danger'); redirect('admin/invoices/credit_notes.php'); }
$cid = $inv ? (int) $inv['customer_id'] : (int) get('customer_id');
$cust = $cid ? one("SELECT * FROM customers WHERE id = ?", [$cid]) : null;
$walkin = !$inv && !$cust && get('walkin');
$left = $inv ? invoice_returnable($invId) : [];
$recent = !$inv && $cust ? all("SELECT id, invoice_no, invoice_date, total FROM invoices WHERE customer_id = ? ORDER BY invoice_date DESC, id DESC LIMIT 40", [$cid]) : [];
$customers = !$inv && !$cust ? all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY name LIMIT 3000") : [];
$snItems = serials_ready() ? array_column(all("SELECT id FROM items WHERE has_serial = 1"), 'id', 'id') : [];
$gstOn = $inv ? $inv['invoice_type'] === 'gst' : true;
$canAccount = (bool) $cid;
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-arrow-counterclockwise"></i> Sales return <span class="text-muted fs-6">· credit note <?= e(next_credit_note_no()) ?></span></h4>
  <a class="btn btn-light" href="<?= url('admin/invoices/credit_notes.php') ?>">All sales returns</a>
</div>

<?php if (!$inv && !$cust && !$walkin): ?>
<div class="row g-3">
  <div class="col-md-6"><form method="get" class="card h-100"><div class="card-body">
    <h6><i class="bi bi-receipt"></i> From a bill <span class="badge badge-soft-success">best</span></h6>
    <p class="small text-muted">The rate, GST and how many can come back are taken from the bill.</p>
    <div class="input-group"><input class="form-control" name="bill" placeholder="Bill number, e.g. 2026-27/145" autofocus required>
      <button class="btn btn-primary">Open bill</button></div>
  </div></form></div>
  <div class="col-md-6"><form method="get" class="card h-100"><div class="card-body">
    <h6><i class="bi bi-person"></i> Without a bill</h6>
    <p class="small text-muted">Pick the customer, then the products that came back.</p>
    <div class="input-group"><select class="form-select js-search" name="customer_id" required>
      <option value="">— customer —</option>
      <?php $dueOf = party_due_options('customer'); foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?>><?= e($c['name']) ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?></option><?php endforeach; ?>
    </select><button class="btn btn-primary">Next</button></div>
    <a class="small d-inline-block mt-2" href="?walkin=1">Walk-in customer (no account) — refund in cash →</a>
  </div></form></div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; exit; endif; ?>

<form method="post" class="card" id="cnForm"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="invoice_id" value="<?= $invId ?>"><input type="hidden" name="customer_id" value="<?= $cid ?>">
  <div class="mb-3">
    <?php if ($inv): ?>
      Bill <a href="<?= url('admin/invoices/view.php?id=' . $invId) ?>"><strong><?= e($inv['invoice_no']) ?></strong></a> of <?= date('d-M-Y', strtotime($inv['invoice_date'])) ?>
      · <?= e($inv['customer_name']) ?> · <?= inr($inv['total']) ?> <?= $gstOn ? '' : '<span class="badge badge-soft-secondary">non-GST</span>' ?>
    <?php elseif ($cust): ?>
      Customer <a href="<?= url('admin/customers/view.php?id=' . $cid) ?>"><strong><?= e($cust['name']) ?></strong></a> · due now <?= inr(customer_balance($cid)) ?>
      <?php if ($recent): ?><span class="ms-2 small">From a bill instead:
        <select class="form-select form-select-sm d-inline-block w-auto" onchange="if(this.value)location='?invoice_id='+this.value">
          <option value="">— bill —</option><?php foreach ($recent as $b): ?><option value="<?= $b['id'] ?>"><?= e($b['invoice_no']) ?> · <?= date('d-M', strtotime($b['invoice_date'])) ?> · <?= inr($b['total']) ?></option><?php endforeach; ?>
        </select></span><?php endif; ?>
    <?php else: ?>
      <div class="row g-2"><div class="col-sm-5"><label class="form-label">Customer name</label><input class="form-control" name="customer_name" placeholder="Walk-in customer"></div>
        <div class="col-sm-3"><label class="form-label">Phone</label><input class="form-control" name="customer_phone" inputmode="tel"></div></div>
    <?php endif; ?>
  </div>
  <div class="row g-2 mb-3">
    <div class="col-sm-3 col-6"><label class="form-label">Return date</label><input type="date" class="form-control" name="note_date" value="<?= today() ?>" max="<?= today() ?>"<?= $inv ? ' min="' . e($inv['invoice_date']) . '"' : '' ?>></div>
    <div class="col-sm-3 col-6"><label class="form-label">Reason</label>
      <select class="form-select" name="reason" id="reasonSel"><?php foreach (CREDIT_REASONS as $x): ?><option><?= e($x) ?></option><?php endforeach; ?></select>
      <input class="form-control mt-1 d-none" name="reason_other" id="reasonOther" maxlength="60" placeholder="Type the reason"></div>
    <div class="col-sm-3 col-6"><label class="form-label">Goods</label>
      <select class="form-select" name="restock"><option value="1">Good — back into stock</option><option value="0">Damaged — not back in stock</option></select></div>
    <?php if (!$inv): ?><div class="col-sm-3 col-6"><label class="form-label">Type</label>
      <select class="form-select" name="note_type"><option value="gst">GST credit note</option><option value="non_gst">Without GST</option></select></div><?php endif; ?>
  </div>
  <?php if ($inv): ?>
    <p class="small text-muted mb-2">Type how many of each came back. The rate is the bill's rate per unit after its discounts (before GST).</p>
    <div class="table-responsive"><table class="table table-sm align-middle line-table" id="cnLines" data-no-sort>
      <thead><tr><th><?= biz('item') ?></th><th class="num">Sold</th><th class="num">Returned</th><th class="num">Can return</th><th style="width:110px">Return qty</th><th style="width:120px">Rate ₹</th><?php if ($gstOn): ?><th class="num">GST%</th><?php endif; ?><th class="num">Amount</th></tr></thead>
      <tbody>
      <?php foreach ($left as $l): ?>
        <tr>
          <td><input type="hidden" name="ii[]" value="<?= (int) $l['id'] ?>"><input type="hidden" name="item_id[]" value="<?= (int) $l['item_id'] ?>"><input type="hidden" name="gst[]" class="gst" value="<?= $gstOn ? (float) $l['gst_rate'] : 0 ?>">
            <div class="fw-semibold"><?= e($l['description']) ?></div><div class="small text-muted"><?= e($l['part_number']) ?><?= ($sn = serials_note($l['serials'] ?? null)) !== '' ? ' · ' . e($sn) : '' ?></div>
            <input type="hidden" class="sn" name="serials[]"><?php if ((isset($snItems[(int) $l['item_id']]) || ($l['serials'] ?? '') !== '') && $l['can_return'] > 0): ?>
            <input class="form-control form-control-sm mt-1 sn-type" placeholder="Serial numbers coming back (one per line or comma)" data-sold="<?= e(str_replace("\n", ', ', (string) $l['serials'])) ?>"><?php endif; ?></td>
          <td class="num"><?= qty_fmt($l['qty']) ?> <small><?= e($l['unit']) ?></small></td>
          <td class="num"><?= qty_fmt($l['returned']) ?></td>
          <td class="num fw-semibold"><?= qty_fmt($l['can_return']) ?></td>
          <td><input class="form-control form-control-sm num qty" name="qty[]" value="0" data-max="<?= $l['can_return'] ?>" inputmode="decimal" <?= $l['can_return'] > 0 ? '' : 'readonly' ?>></td>
          <td><input class="form-control form-control-sm num rate" name="rate[]" value="<?= round((float) $l['unit_rate'], 2) ?>" inputmode="decimal"></td>
          <?php if ($gstOn): ?><td class="num"><?= qty_fmt($l['gst_rate']) ?></td><?php endif; ?>
          <td class="num amt">0.00</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td colspan="<?= $gstOn ? 7 : 6 ?>" class="text-end">Credit note total<?= $gstOn ? ' (with GST)' : '' ?></td><td class="num fs-5" id="cnTotal">0.00</td></tr></tfoot>
    </table></div>
  <?php else: ?>
    <input class="form-control mb-2" id="cnSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
    <div class="table-responsive"><table class="table table-sm align-middle line-table" id="cnLines" data-no-sort>
      <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:90px">In stock</th><th style="width:100px">Qty</th><th style="width:110px">Rate ₹ <small class="text-muted">before GST</small></th><th style="width:80px">GST%</th><th class="num">Amount</th><th class="no-sort" style="width:40px"></th></tr></thead>
      <tbody></tbody>
      <tfoot><tr class="fw-bold"><td colspan="5" class="text-end">Credit note total (with GST)</td><td class="num fs-5" id="cnTotal">0.00</td><td></td></tr></tfoot>
    </table></div>
    <div class="small text-muted mb-2" id="cnEmpty"><i class="bi bi-arrow-up"></i> Search and pick the products that came back.</div>
  <?php endif; ?>
  <div class="row g-2 align-items-end mt-1">
    <div class="col-sm-4"><label class="form-label">Settle by</label>
      <select class="form-select" name="settle" id="settleSel">
        <?php if ($canAccount): ?><option value="account">Take off the customer's due (credit)</option><?php endif; ?>
        <option value="refund">Pay the money back (refund)</option>
      </select></div>
    <div class="col-sm-3" id="refundBox"><label class="form-label">Refund by</label>
      <select class="form-select" name="refund_mode"><option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Cheque</option></select></div>
    <div class="col-sm-5"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="optional"></div>
  </div>
  <hr>
  <button class="btn btn-warning" id="cnSave"><i class="bi bi-arrow-counterclockwise"></i> Save credit note</button>
</div></form>
<script>
(() => {
  const s = document.getElementById('settleSel'), b = document.getElementById('refundBox');
  const sync = () => b.classList.toggle('d-none', s.value !== 'refund'); s.addEventListener('change', sync); sync();
  const r = document.getElementById('reasonSel'), o = document.getElementById('reasonOther');
  r.addEventListener('change', () => { o.classList.toggle('d-none', r.value !== 'Other'); if (r.value === 'Other') o.focus(); });
})();
<?php if ($inv): ?>
(() => {
  const fmt = n => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const calc = () => { let t = 0;
    document.querySelectorAll('#cnLines tbody tr').forEach(tr => {
      const q = tr.querySelector('.qty'), max = parseFloat(q.dataset.max) || 0;
      q.classList.toggle('is-invalid', (parseFloat(q.value) || 0) > max + 0.0005);
      const a = (parseFloat(q.value) || 0) * (parseFloat(tr.querySelector('.rate').value) || 0) * (1 + (parseFloat(tr.querySelector('.gst').value) || 0) / 100);
      tr.querySelector('.amt').textContent = fmt(a); t += a; });
    document.getElementById('cnTotal').textContent = fmt(Math.round(t)); };
  document.querySelectorAll('#cnLines input').forEach(i => i.addEventListener('input', calc)); calc();
  document.querySelectorAll('#cnLines .sn-type').forEach(i => i.addEventListener('input', () => { i.closest('tr').querySelector('.sn').value = i.value.split(/[\n,]+/).map(x => x.trim()).filter(Boolean).join('\n'); }));
  document.getElementById('cnForm').addEventListener('submit', ev => {
    const any = [...document.querySelectorAll('#cnLines .qty')].some(q => (parseFloat(q.value) || 0) > 0);
    if (!any) { ev.preventDefault(); alert('Type how many came back for at least one line.'); }
  });
})();
<?php else: ?>
lineTable({ table: '#cnLines', search: '#cnSearch', rate: r => parseFloat(<?= $cust && $cust['customer_type'] === 'dealer' ? '+r.dealer_price || r.sale_price' : 'r.sale_price' ?>) || 0, gst: true, total: '#cnTotal', save: '#cnSave', empty: '#cnEmpty' });
<?php endif; ?>
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
