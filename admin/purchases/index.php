<?php
$PAGE_TITLE = 'Purchases';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';

$R = date_range('7d');   // default: the last 7 days; empty from/to = all dates
$status = in_array(get('status'), ['paid', 'partial', 'unpaid'], true) ? get('status') : '';
$supId = (int) get('supplier');
$search = trim((string) get('q'));
$SORTS = ['' => 'Newest date first', 'new' => 'Last entered first', 'old' => 'Oldest first', 'amount' => 'Highest amount first', 'due' => 'Highest due first', 'name' => 'Supplier A–Z'];
$sort = ua_sort('purchases', $SORTS);
$order = ['new' => 'id DESC', 'old' => 'bill_date, id', 'amount' => 'total DESC, id DESC', 'due' => '(total - paid_amount - returned) DESC, id DESC', 'name' => 'sup, id DESC'][$sort] ?? 'bill_date DESC, id DESC';
$w = ['p.bill_date BETWEEN :f AND :t', party_purchase_sql('p.')]; $p = ['f' => $R['sql_from'], 't' => $R['sql_to']];
if ($supId) { $w[] = 'p.supplier_id = :s'; $p['s'] = $supId; }
if ($search !== '') {   // bill no., supplier, or a product on the bill
    $w[] = '(p.bill_no LIKE :q1 OR s.name LIKE :q2 OR s.phone LIKE :q3 OR EXISTS (SELECT 1 FROM purchase_items pi LEFT JOIN items it ON it.id = pi.item_id
            WHERE pi.purchase_id = p.id AND (pi.description LIKE :q4 OR pi.part_number LIKE :q5 OR it.name LIKE :q6)))';
    foreach (range(1, 6) as $i) $p["q$i"] = "%$search%";
}
$left = '(total - paid_amount - returned)';   // goods sent back settle the bill too, as on the supplier's page
$st = ['paid' => "$left <= 0.5", 'partial' => "$left > 0.5 AND paid_amount + returned > 0.01", 'unpaid' => "$left > 0.5 AND paid_amount + returned <= 0.01"][$status] ?? '1=1';
$rows = all("SELECT * FROM (SELECT p.*, s.name sup, (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) lines_n,
                    (SELECT COALESCE(SUM(r.total), 0) FROM purchase_returns r WHERE r.purchase_id = p.id) returned
             FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE " . implode(' AND ', $w) . ") x WHERE $st ORDER BY $order", $p);
foreach ($rows as &$r) {
    $r['due'] = max(0.0, round($r['total'] - $r['paid_amount'] - $r['returned'], 2));
    $r['state'] = $r['due'] <= 0.5 ? 'paid' : ($r['paid_amount'] + $r['returned'] > 0.01 ? 'partial' : 'unpaid');
}
unset($r);
$tot = array_sum(array_column($rows, 'total')); $due = array_sum(array_column($rows, 'due')); $gst = array_sum(array_column($rows, 'gst_amount'));
$suppliers = all("SELECT id, name FROM suppliers WHERE " . party_sql('supplier', 'id') . " ORDER BY name");
$filtered = $status !== '' || $supId || $search !== '';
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
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Purchases</div><div class="stat-value"><?= count($rows) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Purchase Total</div><div class="stat-value"><?= inr($tot) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Paid</div><div class="stat-value text-success"><?= inr(array_sum(array_column($rows, 'paid_amount'))) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">To Pay</div><div class="stat-value text-danger"><?= inr($due) ?></div></div></div></div>
</div>

<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><label class="form-label">Supplier</label><select class="form-select" name="supplier" style="max-width:220px">
    <option value="">All suppliers</option><?php foreach ($suppliers as $x): ?><option value="<?= (int) $x['id'] ?>"<?= $supId === (int) $x['id'] ? ' selected' : '' ?>><?= e($x['name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><label class="form-label">Status</label><select class="form-select" name="status">
    <option value="">All</option><?php foreach (['paid' => 'Paid', 'partial' => 'Partial', 'unpaid' => 'Unpaid'] as $k => $l): ?><option value="<?= $k ?>"<?= $status === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><label class="form-label">Sort</label><?= ua_sort_select('purchases', $SORTS, $sort) ?></div>
  <div class="col-auto"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Bill no / supplier / product"></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button><?php if ($filtered): ?> <a class="btn btn-light" href="<?= e(url('admin/purchases/index.php') . '?' . http_build_query(['from' => get('from'), 'to' => get('to')])) ?>">Clear</a><?php endif; ?></div>
  <div class="col text-end small text-muted">GST in range: <?= inr($gst) ?></div>
</form></div></div>

<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Bill</th><th>Date</th><th>Supplier</th><th class="num">Items</th><th class="num">Subtotal</th><th class="num">GST</th><th class="num">Total</th><th class="num">Due</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $view = url('admin/purchases/view.php?id=' . $r['id']); ?>
      <tr>
        <td><a href="<?= $view ?>" class="fw-semibold"><?= e($r['bill_no'] ?: '#' . $r['id']) ?></a><?= isset($DELREQ_IDS[(int) $r['id']]) ? delreq_badge() : '' ?></td>
        <td><?= date_ago($r['bill_date']) ?></td>
        <td><?= can('suppliers.view') ? '<a class="text-reset" href="' . url('admin/suppliers/view.php?id=' . $r['supplier_id']) . '">' . e($r['sup']) . '</a>' : e($r['sup']) ?></td>
        <td class="num"><?= (int) $r['lines_n'] ?></td>
        <td class="num"><?= money($r['subtotal']) ?></td>
        <td class="num"><?= money($r['gst_amount']) ?></td>
        <td class="num fw-semibold"><?= money($r['total']) ?></td>
        <td class="num <?= $r['due'] > 0.5 ? 'text-danger' : '' ?>"><?= money($r['due']) ?></td>
        <td><span class="badge badge-soft-<?= ['paid' => 'success', 'partial' => 'warning', 'unpaid' => 'danger'][$r['state']] ?>"><?= $r['state'] ?></span></td>
        <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?= $view ?>" title="Open" aria-label="Open"><i class="bi bi-eye"></i></a><?php if ($canEdit): ?>
          <a class="btn btn-sm btn-light" href="<?= url('admin/purchases/edit.php?id=' . $r['id']) ?>" title="Edit" aria-label="Edit"><i class="bi bi-pencil"></i></a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="10" class="text-center text-muted py-4"><?= $filtered ? 'No purchases match these filters' : 'No purchases in range' ?></td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
