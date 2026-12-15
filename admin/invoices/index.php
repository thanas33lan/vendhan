<?php
$PAGE_TITLE = 'Billing';
$NAV = 'invoices';
require_once __DIR__ . '/../../includes/header.php';

$R = date_range('7d');   // default: the last 7 days; empty from/to = all dates
$status = get('status');
$search = trim(get('q'));
$SORTS = ['' => 'Newest date first', 'new' => 'Last entered first', 'old' => 'Oldest first', 'amount' => 'Highest amount first', 'due' => 'Highest due first', 'name' => 'Customer A–Z'];
$sort = ua_sort('bills', $SORTS);
$order = ['new' => 'id DESC', 'old' => 'invoice_date, id', 'amount' => 'total DESC, id DESC', 'due' => '(total - paid_amount - (SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp WHERE cp.invoice_id = invoices.id)) DESC, id DESC', 'name' => 'customer_name, id DESC'][$sort] ?? 'invoice_date DESC, id DESC';
$w = ['invoice_date BETWEEN :f AND :t', party_bill_sql()]; $p = ['f' => $R['sql_from'], 't' => $R['sql_to']];
if ($status && in_array($status, ['paid', 'partial', 'unpaid'])) { $w[] = 'status = :st'; $p['st'] = $status; }
if ($search === '') $w[] = 'account_only = 0';   // credit-book account entries: on the customer's page (or search by number)
if ($search !== '') { $w[] = '(invoice_no LIKE :q1 OR customer_name LIKE :q2 OR customer_phone LIKE :q3)'; $p['q1'] = $p['q2'] = $p['q3'] = "%$search%"; }

$rows = all("SELECT * FROM invoices WHERE " . implode(' AND ', $w) . " ORDER BY $order", $p);
$sumTotal = array_sum(array_column($rows, 'total'));
$sumPaid  = 0; foreach ($rows as $r) $sumPaid += invoice_paid_total((int) $r['id']);
$sumGst   = array_sum(array_map(fn($r) => $r['cgst'] + $r['sgst'] + $r['igst'], $rows));
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Billing</h4>
  <div>
    <a href="<?= url('admin/invoices/day_bills.php') ?>" class="btn btn-outline-primary"><i class="bi bi-calendar-check"></i> Day Bills
      <?php if ($openDays = (int) scalar("SELECT COUNT(*) FROM day_bills WHERE status = 'open'")): ?><span class="badge bg-warning text-dark"><?= $openDays ?> open</span><?php endif; ?></a>
    <?php if (can('bills.create')): ?><a href="<?= url('admin/invoices/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Bill</a><?php endif; ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Bills</div><div class="stat-value"><?= count($rows) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Sale Total</div><div class="stat-value"><?= inr($sumTotal) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Collected</div><div class="stat-value text-success"><?= inr($sumPaid) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Outstanding</div><div class="stat-value text-danger"><?= inr($sumTotal - $sumPaid) ?></div></div></div></div>
</div>

<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><label class="form-label">Status</label><select class="form-select" name="status">
    <option value="">All</option><option value="paid" <?= $status === 'paid' ? 'selected' : '' ?>>Paid</option>
    <option value="partial" <?= $status === 'partial' ? 'selected' : '' ?>>Partial</option>
    <option value="unpaid" <?= $status === 'unpaid' ? 'selected' : '' ?>>Unpaid</option></select></div>
  <div class="col-auto"><label class="form-label">Sort</label><?= ua_sort_select('bills', $SORTS, $sort) ?></div>
  <div class="col-auto"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="No / name / phone"></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col text-end small text-muted">GST in range: <?= inr($sumGst) ?></div>
</form></div></div>

<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>No.</th><th>Date</th><th>Customer</th><th>Type</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th class="num">Due</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $paid = invoice_paid_total((int) $r['id']); ?>
      <tr>
        <td><a href="<?= url('admin/invoices/view.php?id=' . $r['id']) ?>" class="fw-semibold"><?= e($r['invoice_no']) ?></a></td>
        <td><?= date('d-M-Y', strtotime($r['invoice_date'])) ?></td>
        <td><?= e($r['customer_name']) ?></td>
        <td><?php if ($r['day_bill_id']): ?><a href="<?= url('admin/invoices/day_bills.php?id=' . $r['day_bill_id']) ?>" class="badge badge-soft-warning text-decoration-none" title="Receipt — merged into the day GST bill">Receipt</a>
            <?php else: ?><span class="badge bg-<?= $r['invoice_type'] === 'gst' ? 'primary' : 'secondary' ?>"><?= $r['invoice_type'] === 'gst' ? 'GST' : 'Cash' ?></span><?php endif; ?></td>
        <td class="num"><?= money($r['taxable_value']) ?></td>
        <td class="num"><?= money($r['cgst'] + $r['sgst'] + $r['igst']) ?></td>
        <td class="num fw-semibold"><?= money($r['total']) ?></td>
        <td class="num <?= $r['total'] - $paid > 0.5 ? 'text-danger' : '' ?>"><?= money(max(0, $r['total'] - $paid)) ?></td>
        <td><span class="badge badge-soft-<?= $r['status'] === 'paid' ? 'success' : ($r['status'] === 'partial' ? 'warning' : 'danger') ?>"><?= $r['status'] ?></span></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/invoices/view.php?id=' . $r['id']) ?>"><i class="bi bi-eye"></i></a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="10" class="text-center text-muted py-4">No bills in range</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
