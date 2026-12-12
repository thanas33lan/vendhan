<?php
// Purchase orders: what was ordered from which supplier, what came, what is still to come.
$PAGE_TITLE = 'Purchase Orders';
$NAV = 'porders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase_orders.php';

if (!purchase_orders_ready()) {
    echo '<div class="alert alert-warning">Purchase orders need the database update (migration V038). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$st = in_array(get('status'), ['open', 'partial', 'received', 'cancelled'], true) ? get('status') : '';
$w = [party_sql('supplier', 'o.supplier_id')]; $p = [];
if ($st !== '') { $w[] = 'o.status = ?'; $p[] = $st; }
elseif (get('status') === null || get('status') === '') { /* all */ }
if ($sid = (int) get('supplier_id')) { $w[] = 'o.supplier_id = ?'; $p[] = $sid; }
$rows = all("SELECT o.*, s.name AS sup, (SELECT COUNT(*) FROM purchase_order_items l WHERE l.order_id = o.id) n,
                    (SELECT COALESCE(SUM(GREATEST(0, qty - received_qty)), 0) FROM purchase_order_items l WHERE l.order_id = o.id) pending
             FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE " . implode(' AND ', $w) . " ORDER BY o.po_date DESC, o.id DESC LIMIT 500", $p);
$BADGE = ['open' => 'warning text-dark', 'partial' => 'info', 'received' => 'success', 'cancelled' => 'secondary'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-clipboard-check"></i> Purchase Orders</h4>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= url('admin/purchases/reorder.php') ?>"><i class="bi bi-cart-check"></i> Order sheets (low stock)</a>
  <a class="btn btn-primary" href="<?= url('admin/purchases/order.php') ?>"><i class="bi bi-plus-lg"></i> New purchase order</a></div>
</div>
<div class="mb-3"><?php foreach (['' => 'All', 'open' => 'Open', 'partial' => 'Part received', 'received' => 'Received', 'cancelled' => 'Cancelled'] as $k => $l): ?>
  <a class="btn btn-sm <?= $st === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?status=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></div>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0">
  <thead><tr><th>Order No.</th><th>Date</th><th>Supplier</th><th>Expected</th><th class="num">Products</th><th class="num">Still to come</th><th class="num">Value</th><th>Status</th></tr></thead>
  <tbody><?php foreach ($rows as $r): ?><tr>
    <td><a class="fw-semibold" href="<?= url('admin/purchases/order.php?id=' . $r['id']) ?>"><?= e($r['po_no']) ?></a></td>
    <td class="text-nowrap" data-sort="<?= e($r['po_date']) ?>"><?= date('d-M-Y', strtotime($r['po_date'])) ?></td>
    <td><a href="<?= url('admin/suppliers/view.php?id=' . $r['supplier_id']) ?>"><?= e($r['sup']) ?></a></td>
    <td class="text-nowrap <?= $r['expected_date'] && $r['expected_date'] < today() && in_array($r['status'], ['open', 'partial'], true) ? 'text-danger' : '' ?>"><?= $r['expected_date'] ? date('d-M-Y', strtotime($r['expected_date'])) : '—' ?></td>
    <td class="num"><?= (int) $r['n'] ?></td><td class="num"><?= in_array($r['status'], ['open', 'partial'], true) ? qty_fmt($r['pending']) : '—' ?></td>
    <td class="num"><?= money($r['total']) ?></td><td><span class="badge bg-<?= $BADGE[$r['status']] ?>"><?= $r['status'] === 'partial' ? 'part received' : $r['status'] ?></span></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No purchase orders.</td></tr><?php endif; ?></tbody>
</table></div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
