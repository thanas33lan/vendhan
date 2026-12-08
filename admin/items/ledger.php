<?php
$PAGE_TITLE = 'Item Ledger';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
$item = one("SELECT * FROM items WHERE id = ?", [$id]);
if (!$item) { flash('Item not found', 'danger'); redirect('admin/items/index.php'); }

$moves = all("SELECT * FROM stock_movements WHERE item_id = ? ORDER BY id DESC LIMIT 300", [$id]);
?>
<?= delreq_banner('item', $id) ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Movement History — <?= e($item['part_number']) ?> <span class="text-muted fs-6"><?= e($item['name']) ?></span></h4>
  <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">← Back</a>
</div>
<?= price_alert_html($id) ?>
<?php if (serials_ready() && ($item['has_serial'] || scalar("SELECT 1 FROM item_serials WHERE item_id = ? LIMIT 1", [$id]))):
    $rt = serials_returns_ready();
    $sns = all("SELECT s.serial, s.status, s.sold_on, s.created_at, s.purchase_id, s.invoice_id, p.bill_no, p.bill_date, i.invoice_no, i.customer_name"
             . ($rt ? ", s.return_id, r.return_no, r.return_date" : ", NULL AS return_id, NULL AS return_no, NULL AS return_date") . "
                FROM item_serials s LEFT JOIN purchases p ON p.id = s.purchase_id LEFT JOIN invoices i ON i.id = s.invoice_id"
             . ($rt ? " LEFT JOIN purchase_returns r ON r.id = s.return_id" : '') . "
                WHERE s.item_id = ? ORDER BY s.status <> 'in_stock', s.id DESC LIMIT 2000", [$id]);
    $cnt = array_count_values(array_column($sns, 'status'));
    $inStock = $cnt['in_stock'] ?? 0; ?>
<div class="card mb-3" id="serials"><div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
  <strong><i class="bi bi-upc-scan"></i> Serial numbers <span class="badge bg-success"><?= $inStock ?> in stock</span> <span class="badge bg-secondary"><?= $cnt['sold'] ?? 0 ?> sold</span><?php if (!empty($cnt['returned'])): ?> <span class="badge bg-warning text-dark"><?= $cnt['returned'] ?> returned</span><?php endif; ?></strong>
  <input type="search" class="form-control form-control-sm" style="max-width:240px" placeholder="Find a serial number…" oninput="const q=this.value.trim().toUpperCase();document.querySelectorAll('#serials tbody tr').forEach(tr=>tr.classList.toggle('d-none',!!q&&!tr.dataset.sn.includes(q)))">
</div>
<?php if (!$sns): ?><div class="card-body text-muted small">No serial numbers yet — they are added when this product is purchased or billed with its serial numbers.</div>
<?php else: ?>
<div class="table-responsive" style="max-height:340px"><table class="table table-sm mb-0">
  <thead><tr><th>Serial no.</th><th>Status</th><th>Bought</th><th>Sold / returned</th></tr></thead>
  <tbody>
  <?php foreach ($sns as $r): ?>
    <tr data-sn="<?= e(mb_strtoupper($r['serial'])) ?>">
      <td class="font-monospace fw-semibold"><?= e($r['serial']) ?></td>
      <td><?= ['in_stock' => '<span class="badge badge-soft-success">In stock</span>', 'sold' => '<span class="badge badge-soft-secondary">Sold</span>',
                'returned' => '<span class="badge badge-soft-warning">Returned</span>'][$r['status']] ?? e($r['status']) ?></td>
      <td class="small"><?= $r['purchase_id'] ? '<a href="' . url('admin/purchases/view.php?id=' . $r['purchase_id']) . '">' . e($r['bill_no'] ?: 'Purchase #' . $r['purchase_id']) . '</a> · ' . date('d-M-Y', strtotime($r['bill_date'])) : '<span class="text-muted">— not on a purchase</span>' ?></td>
      <td class="small"><?= $r['status'] === 'returned' && $r['return_id'] ? 'To supplier: <a href="' . url('admin/purchases/return.php?id=' . $r['return_id']) . '">' . e($r['return_no']) . '</a>' . ($r['return_date'] ? ' · ' . date('d-M-Y', strtotime($r['return_date'])) : '')
          : ($r['invoice_id'] ? '<a href="' . url('admin/invoices/view.php?id=' . $r['invoice_id']) . '">' . e($r['invoice_no']) . '</a> · ' . e($r['customer_name']) . ($r['sold_on'] ? ' · ' . date('d-M-Y', strtotime($r['sold_on'])) : '') : '') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>
</div>
<?php endif; ?>
<div class="card"><div class="table-responsive">
  <table class="table table-sm mb-0">
    <thead><tr><th>Date</th><th>Type</th><th class="num">Change</th><th class="num">Balance</th><th>Reference</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($moves as $m): ?>
      <tr>
        <td><?= date('d-M-Y h:i A', strtotime($m['created_at'])) ?></td>
        <td><?php if (!empty($m['godown_id']) && godowns_on()): ?><span class="badge badge-soft-secondary me-1"><?= e(godown_list(true)[(int) $m['godown_id']]['name'] ?? '') ?></span><?php endif; ?><span class="badge bg-<?= $m['type'] === 'waste' ? 'dark' : ($m['type'] === 'free' ? 'info' : ($m['qty_change'] >= 0 ? 'success' : 'danger')) ?>"><?= str_replace('_', ' ', $m['type']) ?></span></td>
        <td class="num <?= $m['qty_change'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= $m['qty_change'] > 0 ? '+' : '' ?><?= qty_fmt($m['qty_change']) ?></td>
        <td class="num"><?= qty_fmt($m['balance']) ?></td>
        <td><?php if ($m['ref_type'] === 'invoice'): ?><a href="<?= url('admin/invoices/view.php?id=' . $m['ref_id']) ?>">Bill #<?= $m['ref_id'] ?></a>
            <?php elseif ($m['ref_type'] === 'purchase'): ?><a href="<?= url('admin/purchases/view.php?id=' . $m['ref_id']) ?>">Purchase #<?= $m['ref_id'] ?></a>
            <?php elseif ($m['ref_type'] === 'customer_goods' && ($gc = scalar("SELECT customer_id FROM customer_goods WHERE id = ?", [$m['ref_id']]))): ?><a href="<?= url('admin/customers/view.php?id=' . $gc . '#g' . $m['ref_id']) ?>">Goods from customer</a>
            <?php elseif ($m['ref_type'] === 'customer_goods'): ?>Goods from customer (deleted)
            <?php elseif ($m['ref_type'] === 'stock_transfer'): ?><a href="<?= url('admin/stock/godowns.php?tab=transfers&from=&to=') ?>">Stock transfer</a>
            <?php elseif ($m['ref_type'] === 'challan'): ?><a href="<?= url('admin/quotations/view.php?id=' . $m['ref_id']) ?>">Delivery challan</a>
            <?php elseif ($m['ref_type'] === 'credit_note'): ?><a href="<?= url('admin/invoices/credit_note.php?id=' . $m['ref_id']) ?>">Sales return</a>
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
