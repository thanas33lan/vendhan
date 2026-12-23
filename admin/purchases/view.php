<?php
$PAGE_TITLE = 'Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_once __DIR__ . '/../../includes/purchase.php';

$id = (int) get('id');
$p  = one("SELECT p.*, s.name sup, s.phone sup_phone, s.gstin sup_gstin, s.address sup_address, s.state_code sup_state" . (supplier_legal_ready() ? ', s.legal_name sup_legal' : '') . " FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$id]);
party_guard_purchase($p ?: null);
if (!$p) { flash('Purchase not found', 'danger'); redirect('admin/purchases/index.php'); }
delreq_web_post('purchase', $id, 'admin/purchases/index.php', (int) $U['id']);
$items = all("SELECT * FROM purchase_items WHERE purchase_id = ?", [$id]);
$returns = all("SELECT * FROM purchase_returns WHERE purchase_id = ? ORDER BY return_date DESC, id DESC", [$id]);   // newest first
$retTotal = array_sum(array_column($returns, 'total'));
$hasExp = (bool) array_filter($items, fn($i) => $i['expiry_date'] || $i['batch_no']);
require_once __DIR__ . '/../../includes/bill_scan.php';
require_once __DIR__ . '/../../includes/party_files.php';
// keep the supplier's bill (photo or PDF) with this purchase: attach, replace or remove
$canBill = can('purchases.create') || can('purchases.edit');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('action'), ['attach_bill', 'remove_bill'], true)) {
    if (!$canBill) {
        flash('You are not allowed to change the bill of a purchase.', 'danger');
    } elseif (post('action') === 'remove_bill') {
        flash(purchase_remove_bill($id, (int) post('file_id')) ? 'Removed from this purchase.' : 'This file is not there any more.', 'success');
    } else {
        [$n, $bad] = purchase_bills_upload($id, (int) $U['id']);
        if ($n) flash($n === 1 ? 'Bill saved with this purchase.' : $n . ' files saved with this purchase.');
        foreach ($bad as $b) flash('Not saved: ' . e($b), 'danger');
        if (!$n && !$bad) flash('Choose a photo or PDF first.', 'warning');
    }
    redirect('admin/purchases/view.php?id=' . $id);
}
$billFiles = array_values(array_filter(purchase_bill_files($id), fn($f) => bill_image_path($f['image_file'])));
?>
<?= delreq_banner('purchase', $id) ?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h4 class="mb-0">Purchase <?= e($p['bill_no'] ?: '#' . $p['id']) ?> <span class="text-muted fs-6">· <?= e($p['sup']) ?></span></h4>
  <div class="d-flex flex-wrap gap-2">
    <?php if (can('purchases.create') && can('purchases.edit') && !purchase_locked_reason($id)): ?><a href="<?= url('admin/purchases/edit.php?id=' . $id) ?>" class="btn btn-primary"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <a href="<?= url('admin/purchases/receipt.php?id=' . $id) ?>" target="_blank" class="btn btn-outline-secondary" title="Bill slip to print or send to the supplier"><i class="bi bi-receipt"></i> Receipt</a>
    <?php if (can('purchases.return')): ?><a href="<?= url('admin/purchases/return.php?purchase_id=' . $id) ?>" class="btn btn-outline-danger"><i class="bi bi-arrow-return-left"></i> Return goods</a><?php endif; ?>
    <a href="<?= url('admin/suppliers/view.php?id=' . $p['supplier_id']) ?>" class="btn btn-light">Supplier Ledger →</a>
    <?php if (delreq_can_ask('purchase')): ?><button type="button" class="btn btn-outline-danger" data-ua-open="#delSheet"><i class="bi bi-trash3"></i> Delete</button><?php endif; ?>
  </div>
</div>
<?= delreq_web_sheet('purchase', $id) ?>
<?php if ($billFiles || $canBill): ?>
<div class="card mb-3 d-print-none"><div class="card-body py-3">
  <div class="mb-2"><strong><i class="bi bi-paperclip"></i> Supplier's bill</strong> <span class="small text-muted"><?= $billFiles ? count($billFiles) . (count($billFiles) === 1 ? ' file' : ' files') : 'photos or PDFs kept with this purchase' ?></span></div>
  <?php if ($billFiles): ?><div class="pf-thumbs mb-2">
    <?php foreach ($billFiles as $i => $f): $pdf = (bool) bill_pdf_path($f['image_file']); $src = url('admin/purchases/bill_image.php?id=' . $f['id']); ?>
    <div class="pf-thumb">
      <a href="<?= e($src . ($pdf ? '&pdf=1' : '')) ?>" target="_blank" rel="noopener" title="Added <?= date('d-M-Y', strtotime($f['created_at'])) ?>"><?php if ($pdf): ?><span class="pf-pdf"><i class="bi bi-file-earmark-pdf"></i><small>Bill <?= $i + 1 ?></small></span><?php else: ?><img src="<?= e($src) ?>&thumb=1" alt="Supplier's bill" loading="lazy"><?php endif; ?></a>
      <?php if ($canBill): ?><form method="post" class="pf-del" onsubmit="return confirm('Remove this file from the purchase? It is deleted.')"><?= csrf_field() ?><input type="hidden" name="action" value="remove_bill"><input type="hidden" name="file_id" value="<?= (int) $f['id'] ?>"><button class="btn btn-link btn-sm p-0 text-danger" title="Remove"><i class="bi bi-trash3"></i></button></form><?php endif; ?>
    </div>
    <?php endforeach; ?></div><?php endif; ?>
  <?php if ($canBill && count($billFiles) < PURCHASE_BILLS_MAX): ?>
  <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="attach_bill">
    <?= purchase_bills_input_html(count($billFiles)) ?><button class="btn btn-sm btn-primary"><i class="bi bi-upload"></i> Save files</button></form>
  <?php endif; ?>
</div></div>
<?php endif; ?>
<?php
$pc = all("SELECT c.*, i.name, i.gst_rate, i.price_includes_gst FROM item_price_changes c JOIN items i ON i.id = c.item_id
           WHERE c.source = 'purchase' AND c.ref_id = ? ORDER BY c.id", [$id]);
if ($pc): $unseen = count(array_filter($pc, fn($c) => !$c['seen_at'])); ?>
<div class="price-alert card mb-3"><div class="card-body py-2">
  <div class="d-flex align-items-center gap-2 mb-1"><span class="pa-bell"><i class="bi bi-bell-fill"></i></span>
    <div class="fw-semibold">This purchase changed the price of <?= count(array_unique(array_column($pc, 'item_id'))) ?> product<?= count(array_unique(array_column($pc, 'item_id'))) > 1 ? 's' : '' ?>
      <?php if ($unseen): ?><span class="badge bg-warning text-dark ms-1"><?= $unseen ?> new</span><?php endif; ?></div></div>
  <ul class="mb-0 small ps-4">
  <?php foreach ($pc as $c): ?>
    <li><a href="<?= url('admin/items/edit.php?id=' . (int) $c['item_id']) ?>#prices"><?= e($c['name']) ?></a> — <?= price_change_text($c) ?></li>
  <?php endforeach; ?>
  </ul>
</div></div>
<?php endif; ?>
<div class="card"><div class="card-body">
  <div class="row mb-3">
    <div class="col-md-4"><strong>Supplier:</strong> <?= e($p['sup']) ?>
      <?php if (!empty($p['sup_legal']) && $p['sup_legal'] !== $p['sup']): ?><div class="small text-muted">Legal name: <?= e($p['sup_legal']) ?></div><?php endif; ?>
      <div class="small text-muted"><?= $p['sup_gstin'] ? 'GSTIN <span class="font-monospace">' . e($p['sup_gstin']) . '</span>' : '<span class="text-danger">No GSTIN</span>' ?><?= $p['sup_phone'] ? ' · ' . e($p['sup_phone']) : '' ?></div>
      <?php if ($p['sup_address']): ?><div class="small text-muted"><?= e($p['sup_address']) ?></div><?php endif; ?>
      <strong>Date:</strong> <?= date_ago($p['bill_date']) ?></div>
    <div class="col-md-4"><strong>Bill No:</strong> <?= e($p['bill_no'] ?: '—') ?></div>
    <div class="col-md-4">
      <strong>Total:</strong> <?= inr($p['total']) ?><br>
      <?php if ($retTotal > 0): ?><strong>Returned:</strong> <span class="text-danger">− <?= inr($retTotal) ?></span><br><?php endif; ?>
      <?php $pdue = $p['total'] - $p['paid_amount'] - $retTotal; ?>
      <strong>Paid:</strong> <?= inr($p['paid_amount']) ?> · <strong>Due:</strong> <span class="<?= $pdue > 0.5 ? 'text-danger' : '' ?>"><?= inr($pdue) ?></span>
    </div>
  </div>
  <div class="table-responsive">
  <table class="table table-sm" data-no-pager data-no-sort>
    <thead><tr><th><?= biz('code') ?></th><th>Description</th><?php if ($hasExp): ?><th>Batch</th><th>Expiry</th><?php endif; ?><th class="num">Qty</th><th class="num">Rate <small class="text-muted">with GST</small></th><th class="num">GST%</th><th class="num">Amount <small class="text-muted">with GST</small></th></tr></thead>
    <tbody>
    <?php foreach ($items as $it): ?>
      <tr><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?><?php if (($sn = serials_note($it['serials'] ?? null)) !== ''): ?><br><small class="text-muted"><i class="bi bi-upc-scan"></i> <?= e($sn) ?></small><?php endif; ?></td>
      <?php if ($hasExp): $ex = $it['expiry_date']; ?><td class="small"><?= e($it['batch_no']) ?></td>
        <td class="small <?= $ex && $ex < today() ? 'text-danger fw-semibold' : ($ex && $ex <= date('Y-m-d', strtotime('+30 days')) ? 'text-warning' : '') ?>"><?= $ex ? date('d-M-Y', strtotime($ex)) : '' ?></td><?php endif; ?>
      <td class="num"><?= qty_fmt($it['qty']) ?><?= (float) $it['free_qty'] > 0 ? '<br><span class="small text-success">+' . qty_fmt($it['free_qty']) . ' free</span>' : '' ?></td><td class="num"><?= money(with_gst($it['rate'], $it['gst_rate'])) ?><?php if ((float) $it['gst_rate'] > 0): ?><br><small class="text-muted"><?= money($it['rate']) ?> <span>before GST</span></small><?php endif; ?></td>
      <td class="num"><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?></td><td class="num"><?= money(with_gst($it['amount'], $it['gst_rate'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">Before GST</th><th class="num"><?= money($p['subtotal']) ?></th></tr>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">GST</th><th class="num"><?= money($p['gst_amount']) ?></th></tr>
      <?php if (abs((float) $p['other_charges']) >= 0.005): ?><tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num"><?= abs((float) $p['other_charges']) < 1 ? 'Round off' : 'Other Charges' ?></th><th class="num"><?= money($p['other_charges']) ?></th></tr><?php endif; ?>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">Total</th><th class="num"><?= money($p['total']) ?></th></tr>
    </tfoot>
  </table>
  </div>
  <?php if ($returns): ?>
  <h6 class="mt-3"><i class="bi bi-arrow-return-left"></i> Returned to supplier</h6>
  <table class="table table-sm" data-no-pager data-no-sort><thead><tr><th>Date</th><th>Return No.</th><th><?= biz('items') ?></th><th>Reason</th><th class="num">Amount</th></tr></thead><tbody>
  <?php foreach ($returns as $r): $rl = all("SELECT description, qty FROM purchase_return_items WHERE return_id = ?", [$r['id']]); ?>
    <tr><td><?= date('d-M-Y', strtotime($r['return_date'])) ?></td><td><a href="<?= url('admin/purchases/return.php?id=' . $r['id']) ?>"><?= e($r['return_no']) ?></a></td>
      <td class="small" title="<?= e(lines_summary($rl, 200)) ?>"><?= e(lines_summary($rl)) ?></td><td class="small"><?= e($r['reason']) ?></td><td class="num"><?= money($r['total']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php if ($p['notes']): ?><p class="text-muted"><strong>Notes:</strong> <?= e($p['notes']) ?></p><?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
