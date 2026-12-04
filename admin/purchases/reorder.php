<?php
// Reorder list: products at / below their reorder level (or sold out), grouped by their usual supplier
// (the product's own supplier, else the one it was last bought from). Tick, change the quantities, and one button per
// supplier makes the purchase order — then send it by WhatsApp from the order page.
$PAGE_TITLE = 'Reorder list';
$NAV = 'porders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase_orders.php';
need('purchases.orders');

if (!purchase_orders_ready()) {
    echo '<div class="alert alert-warning">Purchase orders need the database update (migration V038). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = [];
    foreach ((array) ($_POST['pick'] ?? []) as $iid) {
        $iid = (int) $iid;
        $lines[] = ['item_id' => $iid, 'qty' => num($_POST['qty'][$iid] ?? 0), 'rate' => num($_POST['rate'][$iid] ?? 0), 'gst' => num($_POST['gst'][$iid] ?? 0)];
    }
    try {
        $newId = save_purchase_order(['supplier_id' => (int) post('supplier_id'), 'po_date' => today(), 'lines' => $lines], (int) $U['id']);
        flash('Purchase order made from the reorder list. Send it to the supplier by WhatsApp or print it.');
        redirect('admin/purchases/order.php?id=' . $newId);
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/purchases/reorder.php'); }
}

// low / sold-out products; "sold out" only for products that were ever stocked (not never-used ones)
$rows = all("SELECT i.id, i.part_number, i.name, i.unit, i.stock_qty, i.reorder_level, i.purchase_price, i.gst_rate,
        COALESCE(i.supplier_id, (SELECT p.supplier_id FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                                 WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1)) AS sup_id,
        (SELECT pi.qty FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1) AS last_qty,
        (SELECT COALESCE(SUM(oi.qty - oi.received_qty), 0) FROM purchase_order_items oi JOIN purchase_orders o ON o.id = oi.order_id
          WHERE oi.item_id = i.id AND o.status IN ('open', 'partial') AND oi.qty > oi.received_qty) AS on_order
    FROM items i
    WHERE i.active = 1 AND i.stock_qty <= i.reorder_level
      AND (i.reorder_level > 0 OR EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.item_id = i.id))
    ORDER BY i.name");
$sups = [];
foreach ($rows as $r) {
    // suggested: up to twice the reorder level (at least the last purchase quantity when no level is set), less what is already on order
    $want = (float) $r['reorder_level'] > 0 ? 2 * (float) $r['reorder_level'] - (float) $r['stock_qty'] : max(1, (float) $r['last_qty']);
    $r['suggest'] = max(0, round($want - (float) $r['on_order'], 3));
    $sups[(int) $r['sup_id']][] = $r;
}
$names = $sups ? array_column(all("SELECT id, name FROM suppliers WHERE id IN (" . implode(',', array_map('intval', array_keys($sups))) . ")"), 'name', 'id') : [];
uksort($sups, fn($a, $b) => ($a === 0) <=> ($b === 0) ?: strcasecmp($names[$a] ?? '', $names[$b] ?? ''));   // "no supplier yet" last
$allSup = isset($sups[0]) ? all("SELECT id, name FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name") : [];
$qn = fn($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-cart-check"></i> Reorder list</h4>
    <div class="small text-muted">Products at or below their reorder level, grouped by their usual supplier. Tick, change the quantity, and make the order.</div></div>
  <div class="d-flex gap-2"><a class="btn btn-light" href="<?= url('admin/purchases/orders.php') ?>">All orders</a>
    <a class="btn btn-light" href="<?= url('admin/items/index.php?filter=low') ?>">Low stock</a></div>
</div>

<?php if (!$rows): ?>
  <div class="card"><div class="card-body text-center text-muted py-5"><i class="bi bi-emoji-smile fs-2"></i><br>Nothing to reorder — every product is above its reorder level.
    <div class="small mt-2">Set a product's reorder level on its Edit page to get it here when stock runs low.</div></div></div>
<?php endif; ?>

<?php foreach ($sups as $sid => $items): $tot = 0; ?>
<form method="post" class="card mb-3 reorder-sup">
  <?= csrf_field() ?>
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <?php if ($sid): ?>
      <input type="hidden" name="supplier_id" value="<?= $sid ?>">
      <a class="fw-semibold me-auto" href="<?= url('admin/suppliers/view.php?id=' . $sid) ?>"><i class="bi bi-truck"></i> <?= e($names[$sid] ?? 'Supplier #' . $sid) ?></a>
    <?php else: ?>
      <span class="fw-semibold"><i class="bi bi-question-circle"></i> No supplier yet</span>
      <select class="form-select form-select-sm js-search me-auto" name="supplier_id" required style="max-width:260px"><option value="">— order from —</option>
        <?php foreach ($allSup as $s): ?><option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <span class="small text-muted"><?= count($items) ?> product<?= count($items) > 1 ? 's' : '' ?></span>
    <button class="btn btn-sm btn-primary"><i class="bi bi-clipboard-check"></i> Make purchase order</button>
  </div>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0" data-no-sort>
    <thead><tr><th style="width:32px"><input type="checkbox" class="form-check-input" data-all checked title="All"></th><th><?= biz('item') ?></th>
      <th class="num">In stock</th><th class="num">Reorder at</th><th class="num">On order</th><th style="width:110px">Order qty</th><th style="width:120px">Rate ₹ <small class="text-muted">before GST</small></th></tr></thead>
    <tbody>
    <?php foreach ($items as $r): $out = (float) $r['stock_qty'] <= 0; ?>
      <tr>
        <td><input type="checkbox" class="form-check-input" name="pick[]" value="<?= (int) $r['id'] ?>" <?= $r['suggest'] > 0 ? 'checked' : '' ?>></td>
        <td><a href="<?= url('admin/items/edit.php?id=' . $r['id']) ?>"><?= e($r['name']) ?></a><?php if ($r['part_number']): ?> <span class="small text-muted"><?= e($r['part_number']) ?></span><?php endif; ?></td>
        <td class="num <?= $out ? 'text-danger fw-semibold' : 'text-warning' ?>"><?= $qn($r['stock_qty']) ?> <span class="small text-muted"><?= e($r['unit']) ?></span></td>
        <td class="num"><?= (float) $r['reorder_level'] > 0 ? $qn($r['reorder_level']) : '—' ?></td>
        <td class="num"><?= (float) $r['on_order'] > 0 ? $qn($r['on_order']) : '' ?></td>
        <td><input class="form-control form-control-sm num" name="qty[<?= (int) $r['id'] ?>]" inputmode="decimal" value="<?= $qn($r['suggest'] ?: 1) ?>"></td>
        <td><input class="form-control form-control-sm num" name="rate[<?= (int) $r['id'] ?>]" inputmode="decimal" value="<?= can('items.cost') ? number_format((float) $r['purchase_price'], 2, '.', '') : '' ?>">
          <input type="hidden" name="gst[<?= (int) $r['id'] ?>]" value="<?= (float) $r['gst_rate'] ?>"></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</form>
<?php endforeach; ?>
<?php if ($rows): ?><p class="small text-muted">Suggested quantity = up to twice the reorder level (or the last purchase quantity when no level is set), less what is already on order. The rate is the last purchase price — change it to the agreed price.</p><?php endif; ?>
<script>
document.querySelectorAll('.reorder-sup [data-all]').forEach(a => a.addEventListener('change', () =>
  a.closest('table').querySelectorAll('input[name="pick[]"]').forEach(c => c.checked = a.checked)));
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
