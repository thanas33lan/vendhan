<?php
$PAGE_TITLE = 'Dashboard';
$NAV = 'dashboard';
require_once dirname(__DIR__) . '/includes/header.php';

$today = today();
$R = date_range('today');                      // dashboard period (picker at the top)
$RP = [$R['sql_from'], $R['sql_to']];
$rangeQs = http_build_query(['from' => $R['from'], 'to' => $R['to']]);

$sale      = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $RP);
$bills     = (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $RP);
$gstRange  = (float) scalar("SELECT COALESCE(SUM(cgst+sgst+igst),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $RP);
$collected = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN ? AND ?", $RP)   // money in only
           + (float) scalar("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $RP);
$expense   = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_on BETWEEN ? AND ?", $RP);
$purchase  = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE bill_date BETWEEN ? AND ?", $RP);
$purchaseN = (int) scalar("SELECT COUNT(*) FROM purchases WHERE bill_date BETWEEN ? AND ?", $RP);

// Receivables / payables
$custPending = 0.0;
foreach (all("SELECT id FROM customers") as $c) $custPending += max(0, customer_balance((int) $c['id']));
$suppPending = 0.0;
foreach (all("SELECT id FROM suppliers") as $s) $suppPending += max(0, supplier_balance((int) $s['id']));

$lowStock = all("SELECT id, part_number, name, stock_qty, reorder_level FROM items
                 WHERE active = 1 AND stock_qty <= reorder_level ORDER BY stock_qty ASC LIMIT 8");
$lowStockCount = (int) scalar("SELECT COUNT(*) FROM items WHERE active = 1 AND stock_qty <= reorder_level");

$dueReminders = all("SELECT * FROM service_reminders WHERE status = 'pending' AND due_date <= ? ORDER BY due_date LIMIT 8", [date('Y-m-d', strtotime('+7 days'))]);
$dueRemCount  = (int) scalar("SELECT COUNT(*) FROM service_reminders WHERE status = 'pending' AND due_date <= ?", [date('Y-m-d', strtotime('+7 days'))]);

$recent = all("SELECT i.*, c.name cust FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id
                WHERE i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? ORDER BY i.invoice_date DESC, i.id DESC LIMIT 8", $RP);

$topPending = [];
foreach (all("SELECT id, name, phone FROM customers") as $c) {
    $b = customer_balance((int) $c['id']);
    if ($b > 0.5) $topPending[] = $c + ['bal' => $b];
}
usort($topPending, fn($a, $b) => $b['bal'] <=> $a['bal']);
$topPending = array_slice($topPending, 0, 6);

function stat_card($label, $value, $sub = '', $icon = 'bi-cash', $color = 'var(--brand)') {
    echo '<div class="col-6 col-lg-3"><div class="card stat-card h-100" style="border-left-color:' . $color . '"><div class="card-body">';
    echo '<div class="stat-label">' . e($label) . '</div>';
    echo '<div class="stat-value">' . $value . '</div>';
    if ($sub) echo '<div class="text-muted small">' . e($sub) . '</div>';
    echo '</div></div></div>';
}
?>
<div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3">
  <h4 class="mb-0">Dashboard <span class="text-muted fs-6">· <?= date('D, d-M-Y') ?></span></h4>
  <div class="d-flex align-items-end gap-2">
    <form class="row g-2 align-items-end"><?= date_range_field($R, 'Period') ?></form>
    <a href="<?= url('admin/invoices/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Bill</a>
  </div>
</div>

<div class="row g-3 mb-1">
  <?php
  stat_card('Sale', inr($sale), "$bills bill(s) · GST " . inr($gstRange), 'bi-receipt', '#0d4b8f');
  stat_card('Collected', inr($collected), 'cash + part payments', 'bi-wallet2', '#1e7e34');
  stat_card('Purchases', inr($purchase), "$purchaseN bill(s)", 'bi-truck', '#6f42c1');
  stat_card('Expenses', inr($expense), '', 'bi-cash-stack', '#c0392b');
  ?>
</div>
<div class="row g-3 mb-4">
  <?php
  stat_card("Customer Pending", inr($custPending), 'to collect', 'bi-people', '#d97706');
  stat_card("Supplier Dues", inr($suppPending), 'to pay', 'bi-building', '#b45309');
  stat_card("Low Stock Items", $lowStockCount, 'at / below reorder level', 'bi-box-seam', '#c0392b');
  stat_card("Service Reminders", $dueRemCount, 'due within 7 days', 'bi-whatsapp', '#1e7e34');
  ?>
</div>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card">
      <div class="card-header d-flex justify-content-between"><span>Bills · <?= e($R['label']) ?></span><a href="<?= url('admin/invoices/index.php?' . $rangeQs) ?>" class="small">All →</a></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead><tr><th>No.</th><th>Date</th><th>Customer</th><th class="num">Total</th><th>Status</th></tr></thead>
          <tbody>
          <?php foreach ($recent as $r): ?>
            <tr>
              <td><a href="<?= url('admin/invoices/view.php?id=' . $r['id']) ?>"><?= e($r['invoice_no']) ?></a></td>
              <td><?= date('d-M-Y', strtotime($r['invoice_date'])) ?></td>
              <td><?= e($r['cust'] ?: $r['customer_name'] ?: 'Walk-in') ?></td>
              <td class="num"><?= money($r['total']) ?></td>
              <td><span class="badge badge-soft-<?= $r['status'] === 'paid' ? 'success' : ($r['status'] === 'partial' ? 'warning' : 'danger') ?>"><?= $r['status'] ?></span></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$recent): ?><tr><td colspan="5" class="text-muted text-center py-3">No bills in this period</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between"><span>Top Pending Customers</span><a href="<?= url('admin/customers/index.php?filter=pending') ?>" class="small">All →</a></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <tbody>
          <?php foreach ($topPending as $c): ?>
            <tr>
              <td><a href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>"><?= e($c['name']) ?></a> <span class="text-muted small"><?= e($c['phone']) ?></span></td>
              <td class="num text-danger fw-semibold"><?= money($c['bal']) ?></td>
              <td class="text-end" style="width:1%">
                <?php if ((string) $c['phone'] !== ''): ?>
                <a class="btn btn-sm btn-outline-success" target="_blank"
                   href="<?= e(wa_link($c['phone'], strtr(setting('due_msg', ''), ['{name}' => $c['name'], '{company}' => company_name(), '{amount}' => money($c['bal'])]))) ?>"><i class="bi bi-whatsapp"></i></a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$topPending): ?><tr><td class="text-muted text-center py-3">Nothing pending 🎉</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <div class="card-header d-flex justify-content-between"><span>Low Stock</span><a href="<?= url('admin/items/index.php?filter=low') ?>" class="small">All →</a></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <tbody>
          <?php foreach ($lowStock as $it): ?>
            <tr>
              <td><a href="<?= url('admin/items/edit.php?id=' . $it['id']) ?>"><?= e($it['part_number']) ?></a> — <?= e($it['name']) ?></td>
              <td class="num"><span class="badge badge-soft-danger"><?= rtrim(rtrim($it['stock_qty'], '0'), '.') ?></span> <span class="text-muted small">/ <?= rtrim(rtrim($it['reorder_level'], '0'), '.') ?></span></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$lowStock): ?><tr><td class="text-muted text-center py-3">All good 👍</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php if ($dueReminders): ?>
<div class="card mt-3">
  <div class="card-header d-flex justify-content-between"><span>Upcoming Service Reminders</span><a href="<?= url('admin/reminders/index.php') ?>" class="small">All →</a></div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>Customer</th><th>Vehicle</th><th>Type</th><th>Due</th><th class="no-sort text-nowrap">Action</th></tr></thead>
      <tbody>
      <?php foreach ($dueReminders as $r):
        $cust = one("SELECT name, whatsapp, phone FROM customers WHERE id = ?", [$r['customer_id']]);
        $ph = $cust['whatsapp'] ?: $cust['phone'];
        $msg = strtr(setting('service_msg_' . $r['service_type'], setting('service_msg_general', '')), [
          '{name}' => $cust['name'], '{vehicle}' => $r['vehicle_no'], '{due}' => date('d-M-Y', strtotime($r['due_date'])),
          '{company}' => company_name(), '{phone}' => setting('company_phone', ''),
        ]);
      ?>
        <tr>
          <td><?= e($cust['name']) ?></td>
          <td><?= e($r['vehicle_no']) ?></td>
          <td><span class="badge bg-secondary"><?= ucfirst($r['service_type']) ?></span></td>
          <td class="<?= $r['due_date'] < $today ? 'text-danger fw-semibold' : '' ?>"><?= date('d-M-Y', strtotime($r['due_date'])) ?></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-success" target="_blank" href="<?= e(wa_link($ph, $msg)) ?>"><i class="bi bi-whatsapp"></i> Send</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
