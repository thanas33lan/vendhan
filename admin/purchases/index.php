<?php
$PAGE_TITLE = 'Purchases';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';

$R = date_range('7d');
$SORTS = ['' => 'Newest date first', 'new' => 'Last entered first', 'old' => 'Oldest first', 'amount' => 'Highest amount first', 'due' => 'Highest due first', 'name' => 'Supplier A–Z'];
$sort = ua_sort('purchases', $SORTS);
$order = ['new' => 'p.id DESC', 'old' => 'p.bill_date, p.id', 'amount' => 'p.total DESC, p.id DESC', 'due' => '(p.total - p.paid_amount) DESC, p.id DESC', 'name' => 's.name, p.id DESC'][$sort] ?? 'p.bill_date DESC, p.id DESC';
$rows = all("SELECT p.*, s.name sup FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
             WHERE p.bill_date BETWEEN ? AND ? AND " . party_purchase_sql('p.') . " ORDER BY $order", [$R['sql_from'], $R['sql_to']]);
$tot = array_sum(array_column($rows, 'total'));
$due = array_sum(array_map(fn($r) => $r['total'] - $r['paid_amount'], $rows));
$canEdit = can('purchases.create') && can('purchases.edit');
$DELREQ_IDS = delreq_pending_ids('purchase');   // records the app asked to delete (V045)
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Purchases</h4>
  <div class="d-flex gap-2">
    <?php if (can('purchases.scan')): ?><a href="<?= url('admin/purchases/scan.php') ?>" class="btn btn-outline-primary"><i class="bi bi-camera"></i> From Bill Photo</a><?php endif; ?>
    <?php if (can('purchases.create')): ?><a href="<?= url('admin/purchases/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Purchase</a><?php endif; ?>
  </div>
</div>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><label class="form-label">Sort</label><?= ua_sort_select('purchases', $SORTS, $sort) ?></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col text-end small text-muted">Total <?= inr($tot) ?> · Pending <?= inr($due) ?></div>
</form></div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Bill</th><th>Date</th><th>Supplier</th><th class="num">Subtotal</th><th class="num">GST</th><th class="num">Total</th><th class="num">Due</th><?php if ($canEdit): ?><th class="no-sort"></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('admin/purchases/view.php?id=' . $r['id']) ?>"><?= e($r['bill_no'] ?: '#' . $r['id']) ?></a><?= isset($DELREQ_IDS[(int) $r['id']]) ? delreq_badge() : '' ?></td>
        <td><?= date('d-M-Y', strtotime($r['bill_date'])) ?></td>
        <td><?= e($r['sup']) ?></td>
        <td class="num"><?= money($r['subtotal']) ?></td>
        <td class="num"><?= money($r['gst_amount']) ?></td>
        <td class="num"><?= money($r['total']) ?></td>
        <td class="num <?= $r['total'] - $r['paid_amount'] > 0.5 ? 'text-danger' : '' ?>"><?= money($r['total'] - $r['paid_amount']) ?></td>
        <?php if ($canEdit): ?><td class="text-end"><a class="btn btn-sm btn-light" href="<?= url('admin/purchases/edit.php?id=' . $r['id']) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></a></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="<?= $canEdit ? 8 : 7 ?>" class="text-center text-muted py-4">No purchases in range</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
