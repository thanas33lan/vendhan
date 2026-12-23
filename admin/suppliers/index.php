<?php
$PAGE_TITLE = 'Suppliers';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';

$search = trim(get('q'));
$SORTS = ['' => 'Recently used first', 'new' => 'Newest added first', 'name' => 'Name A–Z', 'due' => 'Highest due first'];
$sort = ua_sort('suppliers', $SORTS);
$filter = get('filter');
$where = [party_sql('supplier', 'id')]; $params = [];
if ($filter === 'hidden') $where[] = 'active = 0'; elseif ($search === '') $where[] = 'active = 1';   // deleted but already used = hidden; a search still finds them
if ($search !== '') {
    $where[] = '(name LIKE :s1 OR phone LIKE :s2 OR gstin LIKE :s3' . (supplier_phone2_ready() ? ' OR phone2 LIKE :s4' : '') . (supplier_legal_ready() ? ' OR legal_name LIKE :s5' : '') . ')';
    $params['s1'] = $params['s2'] = $params['s3'] = "%$search%";
    if (supplier_phone2_ready()) $params['s4'] = "%$search%";
    if (supplier_legal_ready()) $params['s5'] = "%$search%";
}
$rows = all("SELECT * FROM suppliers WHERE " . implode(' AND ', $where) . " ORDER BY " . (['new' => 'id DESC', 'name' => 'name, id'][$sort] ?? supplier_last_activity_sql() . ' DESC, id DESC') . " LIMIT 500", $params);   // recently active first (latest purchase / payment); click a column header to sort
$HIDDEN_DUE = $filter !== 'hidden' && $search === '';   // a hidden supplier whose balance is not settled stays listed (and in the total dues)
if ($HIDDEN_DUE) $rows = array_merge($rows, all("SELECT * FROM suppliers WHERE " . implode(' AND ', array_map(fn($w) => $w === 'active = 1' ? 'active = 0' : $w, $where)) . " ORDER BY name, id LIMIT 500", $params));
$list = [];
foreach ($rows as $s) {
    $bal = supplier_balance((int) $s['id']);
    if ($HIDDEN_DUE && !(int) $s['active'] && abs($bal) <= 0.5) continue;
    $list[] = $s + ['bal' => $bal];
}
$DAYS = party_due_days('supplier', array_column($list, 'bal', 'id'));   // since the oldest purchase not paid yet
if ($sort === 'due') usort($list, fn($a, $b) => $b['bal'] <=> $a['bal']);
$totalDue = array_sum(array_map(fn($s) => max(0, $s['bal']), $list));
$lastBills = $rows ? array_column(all("SELECT supplier_id, MAX(bill_date) d FROM purchases WHERE supplier_id IN (" . implode(',', array_map('intval', array_column($rows, 'id'))) . ") GROUP BY supplier_id"), 'd', 'supplier_id') : [];   // app 1.64: when we last bought
$DELREQ_IDS = delreq_pending_ids('supplier');   // records the app asked to delete (V045)
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Suppliers <span class="text-muted fs-6">· total dues <?= inr($totalDue) ?></span></h4>
  <?php if (can('suppliers.create')): ?><a href="<?= url('admin/suppliers/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Supplier</a><?php endif; ?>
</div>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2">
  <div class="col-md-5"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Name, phone, GSTIN…"></div>
  <div class="col-md-2"><select class="form-select" name="filter" onchange="this.form.submit()" aria-label="Show"><option value="">All</option><option value="hidden" <?= $filter === 'hidden' ? 'selected' : '' ?>>Hidden</option></select></div>
  <div class="col-md-3"><?= ua_sort_select('suppliers', $SORTS, $sort) ?></div>
  <div class="col-md-2"><button class="btn btn-primary w-100">Search</button></div>
</form></div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Name</th><th class="num">Pending Due</th><th class="num text-nowrap" title="Since the oldest purchase not paid yet">Due days</th><th>Phone</th><th>GSTIN</th><th class="text-nowrap">Last purchase</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $s): ?>
      <tr>
        <td><a href="<?= url('admin/suppliers/view.php?id=' . $s['id']) ?>" class="fw-semibold"><?= e($s['name']) ?></a><?= (int) $s['active'] ? '' : ' <span class="badge bg-secondary">Hidden</span>' ?><?= !empty($s['legal_name']) && $s['legal_name'] !== $s['name'] ? '<div class="small text-muted">' . e($s['legal_name']) . '</div>' : '' ?><?= isset($DELREQ_IDS[(int) $s['id']]) ? delreq_badge() : '' ?></td>
        <td class="num <?= $s['bal'] > 0.5 ? 'text-danger fw-semibold' : '' ?>"><?= money($s['bal']) ?></td>
        <td class="num"><?= $DAYS[(int) $s['id']] ?? '<span class="text-muted">—</span>' ?></td>
        <td><?= e($s['phone']) ?><?= !empty($s['phone2']) ? '<br><span class="small text-muted">' . e($s['phone2']) . '</span>' : '' ?></td><td><?= e($s['gstin']) ?></td>
        <td class="text-nowrap"><?= date_ago($lastBills[(int) $s['id']] ?? null, '—') ?></td>
        <td class="text-end text-nowrap">
          <?php if (can('suppliers.edit')): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/suppliers/edit.php?id=' . $s['id']) ?>"><i class="bi bi-pencil"></i></a><?php endif; ?>
          <a class="btn btn-sm btn-outline-primary" href="<?= url('admin/suppliers/view.php?id=' . $s['id']) ?>">Ledger</a>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted py-4">No suppliers</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
