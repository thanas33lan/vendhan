<?php
$PAGE_TITLE = 'Item Ledger';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
$item = one("SELECT * FROM items WHERE id = ?", [$id]);
if (!$item) { flash('Item not found', 'danger'); redirect('admin/items/index.php'); }

$moves = all("SELECT * FROM stock_movements WHERE item_id = ? ORDER BY id DESC LIMIT 300", [$id]);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Movement History — <?= e($item['part_number']) ?> <span class="text-muted fs-6"><?= e($item['name']) ?></span></h4>
  <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">← Back</a>
</div>
<?= price_alert_html($id) ?>
<div class="card"><div class="table-responsive">
  <table class="table table-sm mb-0">
    <thead><tr><th>Date</th><th>Type</th><th class="num">Change</th><th class="num">Balance</th><th>Reference</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($moves as $m): ?>
      <tr>
        <td><?= date('d-M-Y h:i A', strtotime($m['created_at'])) ?></td>
        <td><span class="badge bg-<?= $m['type'] === 'waste' ? 'dark' : ($m['type'] === 'free' ? 'info' : ($m['qty_change'] >= 0 ? 'success' : 'danger')) ?>"><?= str_replace('_', ' ', $m['type']) ?></span></td>
        <td class="num <?= $m['qty_change'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= $m['qty_change'] > 0 ? '+' : '' ?><?= qty_fmt($m['qty_change']) ?></td>
        <td class="num"><?= qty_fmt($m['balance']) ?></td>
        <td><?php if ($m['ref_type'] === 'invoice'): ?><a href="<?= url('admin/invoices/view.php?id=' . $m['ref_id']) ?>">Bill #<?= $m['ref_id'] ?></a>
            <?php elseif ($m['ref_type'] === 'purchase'): ?><a href="<?= url('admin/purchases/view.php?id=' . $m['ref_id']) ?>">Purchase #<?= $m['ref_id'] ?></a>
            <?php elseif ($m['ref_type'] === 'customer_goods' && ($gc = scalar("SELECT customer_id FROM customer_goods WHERE id = ?", [$m['ref_id']]))): ?><a href="<?= url('admin/customers/view.php?id=' . $gc . '#g' . $m['ref_id']) ?>">Goods from customer</a>
            <?php elseif ($m['ref_type'] === 'customer_goods'): ?>Goods from customer (deleted)
            <?php elseif ($m['ref_type'] === 'purchase_return'): ?><a href="<?= url('admin/purchases/return.php?id=' . $m['ref_id']) ?>">Purchase return</a>
            <?php elseif ($m['ref_type'] === 'supplier_goods' && ($sg = scalar("SELECT supplier_id FROM supplier_goods WHERE id = ?", [$m['ref_id']]))): ?><a href="<?= url('admin/suppliers/view.php?tab=goods&id=' . $sg) ?>">Taken by supplier</a>
            <?php elseif ($m['ref_type'] === 'stock_issue'): ?><a href="<?= url('admin/stock/issues.php?kind=' . ($m['type'] === 'waste' ? 'waste' : 'free') . '&from=&to=') ?>"><?= $m['type'] === 'waste' ? 'Wastage' : 'Free goods' ?></a>
            <?php else: ?><?= e($m['ref_type']) ?><?php endif; ?></td>
        <td><?= e($m['note']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$moves): ?><tr><td colspan="6" class="text-center text-muted py-4">No movements</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
