<?php
$PAGE_TITLE = 'Customers';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';

$search = trim(get('q'));
$filter = get('filter');
$ctype = get('type');
$SORTS = ['' => 'Recently used first', 'new' => 'Newest added first', 'name' => 'Name A–Z', 'due' => 'Highest balance first'];
$sort = ua_sort('customers', $SORTS);   // default: recently active first (latest bill / payment), old inactive last
$where = [party_sql('customer', 'id')]; $params = [];
if ($filter === 'hidden') $where[] = 'active = 0'; elseif ($search === '') $where[] = 'active = 1';   // deleted but already used = hidden; a search still finds them
if (in_array($ctype, ['retail', 'dealer'], true)) { $where[] = 'customer_type = :ct'; $params['ct'] = $ctype; }
require_once APP_ROOT . '/includes/vehicles.php';
if ($search !== '') { $where[] = '(name LIKE :s1 OR phone LIKE :s2 OR whatsapp LIKE :s3 OR vehicle_no LIKE :s4 OR legal_name LIKE :s5' . vehicle_search_sql('customers', ':s6') . ')'; $params['s1'] = $params['s2'] = $params['s3'] = $params['s4'] = $params['s5'] = "%$search%"; if (vehicles_ready()) $params['s6'] = "%$search%"; }

$rows = all("SELECT * FROM customers WHERE " . implode(' AND ', $where) . " ORDER BY " . ($sort === 'name' ? 'name, id' : ($sort === 'new' ? 'created_at DESC, id DESC' : customer_last_activity_sql() . ' DESC, id DESC')) . " LIMIT 500", $params);
$HIDDEN_DUE = $filter !== 'hidden' && $search === '';   // a hidden customer whose balance is not settled stays listed (and in the total)
if ($HIDDEN_DUE) $rows = array_merge($rows, all("SELECT * FROM customers WHERE " . implode(' AND ', array_map(fn($w) => $w === 'active = 1' ? 'active = 0' : $w, $where)) . " ORDER BY name, id LIMIT 500", $params));
$VEH = feature_on('vehicles') || !serials_imei() && (bool) scalar("SELECT 1 FROM customers WHERE vehicle_no IS NOT NULL AND vehicle_no <> '' LIMIT 1");   // vehicle column: switch on, or vehicles already saved
$lastBills = $rows ? array_column(all("SELECT customer_id, MAX(invoice_date) d FROM invoices WHERE customer_id IN (" . implode(',', array_map('intval', array_column($rows, 'id'))) . ") GROUP BY customer_id"), 'd', 'customer_id') : [];   // app 1.64
$vehMap = customer_vehicles_map(array_column($rows, 'id'));   // customers with more than one vehicle
$list = [];
foreach ($rows as $c) {
    $bal = customer_balance((int) $c['id']);
    if ($filter === 'pending' && $bal <= 0.5) continue;
    if ($HIDDEN_DUE && !(int) $c['active'] && abs($bal) <= 0.5) continue;
    $list[] = $c + ['bal' => $bal];
}
$DAYS = party_due_days('customer', array_column($list, 'bal', 'id'));   // since the oldest bill not paid yet
if ($sort === 'due') usort($list, fn($a, $b) => $b['bal'] <=> $a['bal']);
$totalPending = array_sum(array_map(fn($c) => max(0, $c['bal']), $list));
$DELREQ_IDS = delreq_pending_ids('customer');   // records the app asked to delete (V045)
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Customers <span class="text-muted fs-6" data-live="sum">· pending shown <?= inr($totalPending) ?></span></h4>
  <?php if (can('customers.create')): ?><a href="<?= url('admin/customers/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Customer</a><?php endif; ?>
</div>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2" data-live-search>
  <div class="col-md-3"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Name, phone<?= $VEH ? ', vehicle no' : '' ?>…" autocomplete="off" type="search"></div>
  <div class="col-md-3"><select class="form-select" name="filter" onchange="this.form.submit()">
    <option value="">All</option><option value="pending" <?= $filter === 'pending' ? 'selected' : '' ?>>With pending balance</option><option value="hidden" <?= $filter === 'hidden' ? 'selected' : '' ?>>Hidden</option>
  </select></div>
  <div class="col-md-2"><select class="form-select" name="type" onchange="this.form.submit()">
    <option value="">Retail + <?= biz('dealer') ?></option>
    <option value="retail" <?= $ctype === 'retail' ? 'selected' : '' ?>>Retail only</option>
    <option value="dealer" <?= $ctype === 'dealer' ? 'selected' : '' ?>><?= biz('dealers') ?> only</option>
  </select></div>
  <div class="col-md-2"><?= ua_sort_select('customers', $SORTS, $sort) ?></div>
  <div class="col-md-2"><button class="btn btn-primary w-100">Search</button></div>
</form></div></div>
<div class="card" data-live="list"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Name</th><th class="num">Balance</th><th class="num text-nowrap" title="Since the oldest bill not paid yet">Due days</th><th>Phone</th><?php if ($VEH): ?><th>Vehicle</th><?php endif; ?><th>GSTIN</th><th class="text-nowrap">Created</th><th class="text-nowrap">Last bill</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $c): ?>
      <tr>
        <td><a href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>" class="fw-semibold"><?= e($c['name']) ?></a> <?= customer_type_badge($c['customer_type']) ?><?= (int) $c['active'] ? '' : ' <span class="badge bg-secondary">Hidden</span>' ?><?= isset($DELREQ_IDS[(int) $c['id']]) ? delreq_badge() : '' ?><?php if (trim((string) $c['legal_name']) !== '' && strcasecmp(trim($c['legal_name']), $c['name']) !== 0): ?><br><small class="text-muted"><?= e($c['legal_name']) ?></small><?php endif; ?></td>
        <td class="num <?= $c['bal'] > 0.5 ? 'text-danger fw-semibold' : ($c['bal'] < -0.5 ? 'text-success' : '') ?>"><?= money($c['bal']) ?></td>
        <td class="num"><?= $DAYS[(int) $c['id']] ?? '<span class="text-muted">—</span>' ?></td>
        <td><?= e($c['phone']) ?></td>
        <?php $vs = $vehMap[(int) $c['id']] ?? []; ?>
        <?php if ($VEH): ?><td><?= e($c['vehicle_no']) ?> <span class="text-muted small"><?= e($c['vehicle_model']) ?></span><?php if (count($vs) > 1): ?> <span class="badge bg-soft-primary text-primary" title="<?= e(implode(', ', $vs)) ?>">+<?= count($vs) - 1 ?> more</span><?php endif; ?></td><?php endif; ?>
        <td><?= e($c['gstin']) ?></td>
        <td class="text-nowrap small"><?php $ts = strtotime($c['created_at']); ?><?= date('d-M-Y', $ts) ?><?php if (date('H:i:s', $ts) !== '00:00:00'): ?> <span class="text-muted"><?= date('h:i A', $ts) ?></span><?php endif; ?></td>
        <td class="text-nowrap"><?= date_ago($lastBills[(int) $c['id']] ?? null, '—') ?></td>
        <td class="text-nowrap text-end">
          <?php if (can('customers.edit')): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/customers/edit.php?id=' . $c['id']) ?>"><i class="bi bi-pencil"></i></a><?php endif; ?>
          <a class="btn btn-sm btn-outline-primary" href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>">Ledger</a>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="9" class="text-center text-muted py-4">No customers</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
