<?php
$PAGE_TITLE = 'Purchase';
$NAV = 'purchases';
require_once __DIR__ . '/../includes/header.php';

$id = (int) get('id');
$p  = one("SELECT p.*, s.name sup, s.phone sup_phone FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$id]);
if (!$p) { flash('Purchase not found', 'danger'); redirect('purchases/index.php'); }
$items = all("SELECT * FROM purchase_items WHERE purchase_id = ?", [$id]);
$billPhotoId = scalar("SELECT id FROM purchase_bill_drafts WHERE purchase_id = ? AND status = 'saved' ORDER BY id DESC LIMIT 1", [$id]);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Purchase <?= e($p['bill_no'] ?: '#' . $p['id']) ?> <span class="text-muted fs-6">· <?= e($p['sup']) ?></span></h4>
  <div class="d-flex gap-2">
    <?php if ($billPhotoId): ?><a href="<?= url('purchases/bill_image.php?id=' . $billPhotoId) ?>" target="_blank" rel="noopener" class="btn btn-outline-secondary"><i class="bi bi-image"></i> Bill photo</a><?php endif; ?>
    <a href="<?= url('suppliers/view.php?id=' . $p['supplier_id']) ?>" class="btn btn-light">Supplier Ledger →</a>
  </div>
</div>
<div class="card"><div class="card-body">
  <div class="row mb-3">
    <div class="col-md-4"><strong>Supplier:</strong> <?= e($p['sup']) ?><br><strong>Date:</strong> <?= date('d-m-Y', strtotime($p['bill_date'])) ?></div>
    <div class="col-md-4"><strong>Bill No:</strong> <?= e($p['bill_no'] ?: '—') ?></div>
    <div class="col-md-4">
      <strong>Total:</strong> <?= inr($p['total']) ?><br>
      <strong>Paid:</strong> <?= inr($p['paid_amount']) ?> · <strong>Due:</strong> <span class="<?= $p['total'] - $p['paid_amount'] > 0.5 ? 'text-danger' : '' ?>"><?= inr($p['total'] - $p['paid_amount']) ?></span>
    </div>
  </div>
  <table class="table table-sm">
    <thead><tr><th>Part No.</th><th>Description</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $it): ?>
      <tr><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?></td>
      <td class="num"><?= rtrim(rtrim($it['qty'], '0'), '.') ?></td><td class="num"><?= money($it['rate']) ?></td>
      <td class="num"><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?></td><td class="num"><?= money($it['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr><th colspan="5" class="num">Subtotal</th><th class="num"><?= money($p['subtotal']) ?></th></tr>
      <tr><th colspan="5" class="num">GST</th><th class="num"><?= money($p['gst_amount']) ?></th></tr>
      <?php if ($p['other_charges'] > 0): ?><tr><th colspan="5" class="num">Other Charges</th><th class="num"><?= money($p['other_charges']) ?></th></tr><?php endif; ?>
      <tr><th colspan="5" class="num">Total</th><th class="num"><?= money($p['total']) ?></th></tr>
    </tfoot>
  </table>
  <?php if ($p['notes']): ?><p class="text-muted"><strong>Notes:</strong> <?= e($p['notes']) ?></p><?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
