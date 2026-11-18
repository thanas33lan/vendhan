<?php
// Purchase returns: which products went back, to which supplier, from which bill, how much.
$PAGE_TITLE = 'Purchase Returns';
$NAV = 'returns';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';

$R = date_range('all');
$sid = (int) get('supplier_id');
$w = ['r.return_date BETWEEN ? AND ?']; $p = [$R['sql_from'], $R['sql_to']];
if ($sid) { $w[] = 'r.supplier_id = ?'; $p[] = $sid; }
$rows = all("SELECT r.*, s.name AS sup, pu.bill_no FROM purchase_returns r JOIN suppliers s ON s.id = r.supplier_id
             LEFT JOIN purchases pu ON pu.id = r.purchase_id WHERE " . implode(' AND ', $w) . " ORDER BY r.return_date DESC, r.id DESC LIMIT 500", $p);
$lines = $rows ? all("SELECT * FROM purchase_return_items WHERE return_id IN (" . implode(',', array_map('intval', array_column($rows, 'id'))) . ") ORDER BY id") : [];
$by = [];
foreach ($lines as $l) $by[(int) $l['return_id']][] = $l;
$suppliers = all("SELECT DISTINCT s.id, s.name FROM suppliers s JOIN purchase_returns r ON r.supplier_id = s.id ORDER BY s.name");
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-arrow-return-left"></i> Purchase Returns</h4>
  <?php if (can('purchases.return')): ?><a class="btn btn-danger" href="<?= url('admin/purchases/return.php') ?>"><i class="bi bi-plus-lg"></i> New return</a><?php endif; ?>
</div>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto" style="min-width:220px"><label class="form-label">Supplier</label><select class="form-select js-search" name="supplier_id" onchange="this.form.submit()">
    <option value="">All suppliers</option>
    <?php foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>" <?= $sid === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
  </select></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col text-end small text-muted"><?= count($rows) ?> return<?= count($rows) === 1 ? '' : 's' ?> · total <?= inr(array_sum(array_column($rows, 'total'))) ?></div>
</form></div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Date</th><th>Return No.</th><th>Supplier</th><th>Against bill</th><th><?= biz('items') ?> returned</th><th>Reason</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="text-nowrap" data-sort="<?= e($r['return_date']) ?>"><?= date('d-M-Y', strtotime($r['return_date'])) ?></td>
        <td><a href="<?= url('admin/purchases/return.php?id=' . $r['id']) ?>"><?= e($r['return_no']) ?></a></td>
        <td><a href="<?= url('admin/suppliers/view.php?id=' . $r['supplier_id']) ?>"><?= e($r['sup']) ?></a></td>
        <td><?= $r['purchase_id'] ? '<a href="' . url('admin/purchases/view.php?id=' . $r['purchase_id']) . '">' . e($r['bill_no'] ?: '#' . $r['purchase_id']) . '</a>' : '<span class="text-muted">—</span>' ?></td>
        <td class="small"><?php foreach ($by[(int) $r['id']] ?? [] as $l): ?><div><?= e($l['description']) ?> <strong>× <?= qty_fmt($l['qty']) ?></strong> <span class="text-muted">@ <?= money($l['rate']) ?></span></div><?php endforeach; ?></td>
        <td class="small"><?= e($r['reason']) ?><?= $r['note'] ? '<br><span class="text-muted">' . e($r['note']) . '</span>' : '' ?></td>
        <td class="num"><?= money($r['total']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No returns in this period.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
