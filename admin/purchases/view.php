<?php
$PAGE_TITLE = 'Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';

$id = (int) get('id');
$p  = one("SELECT p.*, s.name sup, s.phone sup_phone FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$id]);
party_guard_purchase($p ?: null);
if (!$p) { flash('Purchase not found', 'danger'); redirect('admin/purchases/index.php'); }
$items = all("SELECT * FROM purchase_items WHERE purchase_id = ?", [$id]);
$returns = all("SELECT * FROM purchase_returns WHERE purchase_id = ? ORDER BY return_date DESC, id DESC", [$id]);   // newest first
$retTotal = array_sum(array_column($returns, 'total'));
$hasExp = (bool) array_filter($items, fn($i) => $i['expiry_date'] || $i['batch_no']);
$billPhoto = one("SELECT id, image_file FROM purchase_bill_drafts WHERE purchase_id = ? AND status = 'saved' ORDER BY id DESC LIMIT 1", [$id]);
$billPhotoId = $billPhoto['id'] ?? null;
if ($billPhoto) require_once __DIR__ . '/../../includes/bill_scan.php';
$billIsPdf = $billPhoto && bill_pdf_path($billPhoto['image_file']);
?>
<?= delreq_banner('purchase', $id) ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Purchase <?= e($p['bill_no'] ?: '#' . $p['id']) ?> <span class="text-muted fs-6">· <?= e($p['sup']) ?></span></h4>
  <div class="d-flex gap-2">
    <?php if ($billPhotoId): ?><a href="<?= url('admin/purchases/bill_image.php?' . ($billIsPdf ? 'pdf=1&' : '') . 'id=' . $billPhotoId) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary"><i class="bi bi-<?= $billIsPdf ? 'file-earmark-pdf' : 'image' ?>"></i> Bill <?= $billIsPdf ? 'PDF' : 'photo' ?></a><?php endif; ?>
    <?php if (can('purchases.return')): ?><a href="<?= url('admin/purchases/return.php?purchase_id=' . $id) ?>" class="btn btn-outline-danger"><i class="bi bi-arrow-return-left"></i> Return goods</a><?php endif; ?>
    <a href="<?= url('admin/suppliers/view.php?id=' . $p['supplier_id']) ?>" class="btn btn-light">Supplier Ledger →</a>
  </div>
</div>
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
    <div class="col-md-4"><strong>Supplier:</strong> <?= e($p['sup']) ?><br><strong>Date:</strong> <?= date('d-M-Y', strtotime($p['bill_date'])) ?></div>
    <div class="col-md-4"><strong>Bill No:</strong> <?= e($p['bill_no'] ?: '—') ?></div>
    <div class="col-md-4">
      <strong>Total:</strong> <?= inr($p['total']) ?><br>
      <?php if ($retTotal > 0): ?><strong>Returned:</strong> <span class="text-danger">− <?= inr($retTotal) ?></span><br><?php endif; ?>
      <?php $pdue = $p['total'] - $p['paid_amount'] - $retTotal; ?>
      <strong>Paid:</strong> <?= inr($p['paid_amount']) ?> · <strong>Due:</strong> <span class="<?= $pdue > 0.5 ? 'text-danger' : '' ?>"><?= inr($pdue) ?></span>
    </div>
  </div>
  <table class="table table-sm" data-no-pager data-no-sort>
    <thead><tr><th><?= biz('code') ?></th><th>Description</th><?php if ($hasExp): ?><th>Batch</th><th>Expiry</th><?php endif; ?><th class="num">Qty</th><th class="num">Rate</th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $it): ?>
      <tr><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?><?php if (($sn = serials_note($it['serials'] ?? null)) !== ''): ?><br><small class="text-muted"><i class="bi bi-upc-scan"></i> <?= e($sn) ?></small><?php endif; ?></td>
      <?php if ($hasExp): $ex = $it['expiry_date']; ?><td class="small"><?= e($it['batch_no']) ?></td>
        <td class="small <?= $ex && $ex < today() ? 'text-danger fw-semibold' : ($ex && $ex <= date('Y-m-d', strtotime('+30 days')) ? 'text-warning' : '') ?>"><?= $ex ? date('d-M-Y', strtotime($ex)) : '' ?></td><?php endif; ?>
      <td class="num"><?= qty_fmt($it['qty']) ?><?= (float) $it['free_qty'] > 0 ? '<br><span class="small text-success">+' . qty_fmt($it['free_qty']) . ' free</span>' : '' ?></td><td class="num"><?= money($it['rate']) ?></td>
      <td class="num"><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?></td><td class="num"><?= money($it['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">Subtotal</th><th class="num"><?= money($p['subtotal']) ?></th></tr>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">GST</th><th class="num"><?= money($p['gst_amount']) ?></th></tr>
      <?php if ($p['other_charges'] > 0): ?><tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">Other Charges</th><th class="num"><?= money($p['other_charges']) ?></th></tr><?php endif; ?>
      <tr><th colspan="<?= $hasExp ? 7 : 5 ?>" class="num">Total</th><th class="num"><?= money($p['total']) ?></th></tr>
    </tfoot>
  </table>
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
