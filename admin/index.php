<?php
$PAGE_TITLE = 'Dashboard';
$NAV = 'dashboard';
require_once dirname(__DIR__) . '/includes/header.php';

$today = today();
$R = date_range('7d');                      // dashboard period (picker at the top): the last 7 days unless chosen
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
// the same number of days just before the period, to compare with
$prevSale = $prevColl = null;
if ($R['from'] && $R['to']) {
    $days = (int) round((strtotime($R['to']) - strtotime($R['from'])) / 86400) + 1;
    $PP = [date('Y-m-d', strtotime($R['from'] . " -$days days")), date('Y-m-d', strtotime($R['from'] . ' -1 day'))];
    $prevSale = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $PP);
    $prevColl = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN ? AND ?", $PP)
              + (float) scalar("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $PP);
}

// Receivables / payables
$custPending = 0.0;
foreach (all("SELECT id FROM customers") as $c) $custPending += max(0, customer_balance((int) $c['id']));
$suppPending = 0.0;
$suppTop = ['', 0.0]; $suppDueN = 0;
foreach (all("SELECT id, name FROM suppliers") as $s) {
    $b = max(0, supplier_balance((int) $s['id'])); $suppPending += $b;
    if ($b > 0.5) $suppDueN++;
    if ($b > $suppTop[1]) $suppTop = [$s['name'], $b];
}

$lowStock = all("SELECT id, part_number, name, stock_qty, reorder_level FROM items
                 WHERE active = 1 AND stock_qty <= reorder_level ORDER BY stock_qty ASC LIMIT 8");
$lowStockCount = (int) scalar("SELECT COUNT(*) FROM items WHERE active = 1 AND stock_qty <= reorder_level");

$dueReminders = all("SELECT * FROM service_reminders WHERE status = 'pending' AND due_date <= ? ORDER BY due_date LIMIT 8", [date('Y-m-d', strtotime('+7 days'))]);
$dueRemCount  = (int) scalar("SELECT COUNT(*) FROM service_reminders WHERE status = 'pending' AND due_date <= ?", [date('Y-m-d', strtotime('+7 days'))]);

$recent = bills_with_due(all("SELECT i.*, c.name cust FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id
                WHERE i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? ORDER BY i.invoice_date DESC, i.id DESC LIMIT 8", $RP));

$topPending = [];
foreach (all("SELECT id, name, phone FROM customers") as $c) {
    $b = customer_balance((int) $c['id']);
    if ($b > 0.5) $topPending[] = $c + ['bal' => $b];
}
usort($topPending, fn($a, $b) => $b['bal'] <=> $a['bal']);
$custDueN = count($topPending);
$topPending = array_slice($topPending, 0, 6);

// ---------------------------------------------------------------- charts (follow the period; see the "Charts" menu to show / hide)
require_once APP_ROOT . '/includes/report_kit.php';
$todaySale = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND invoice_date = ?", [$today]);
$TR = $R;   // trend span: a single day shows the 14 days up to it
if ($R['from'] && $R['from'] === $R['to']) $TR['from'] = date('Y-m-d', strtotime($R['to'] . ' -13 days'));
$firstBill = (string) scalar("SELECT MIN(invoice_date) FROM invoices WHERE account_only = 0") ?: $today;
$by = rk_group($TR);
$buckets = rk_buckets($TR, $by, $firstBill);
$TP = [$TR['from'] ?: '1000-01-01', $R['sql_to']];
$bk = rk_bucket_sql('invoice_date', $by);
$trendSales = rk_series($buckets, all("SELECT $bk b, SUM(total) v FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? GROUP BY b", $TP), ['v' => 'Sales'])[0]['data'];
$trendColl  = rk_series($buckets, all("SELECT b, SUM(v) v FROM (
        SELECT " . rk_bucket_sql('paid_on', $by) . " b, amount v FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN ? AND ?
        UNION ALL SELECT $bk, paid_amount FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?) x GROUP BY b", [...$TP, ...$TP]), ['v' => 'Collected'])[0]['data'];

// last 12 months: sales, purchases, expenses
$m12 = [];
for ($i = 11; $i >= 0; $i--) { $t = strtotime(date('Y-m-01') . " -$i months"); $m12[date('Y-m', $t)] = date('M y', $t); }
$m12From = array_key_first($m12) . '-01';
$m12Series = function (string $sql) use ($m12, $m12From): array {
    $got = [];
    foreach (all($sql, [$m12From]) as $r) $got[$r['b']] = round((float) $r['v'], 2);
    return array_map(fn($k) => $got[$k] ?? 0, array_keys($m12));
};
$y12Sales = $m12Series("SELECT DATE_FORMAT(invoice_date,'%Y-%m') b, SUM(total) v FROM invoices WHERE account_only = 0 AND invoice_date >= ? GROUP BY b");
$y12Purch = $m12Series("SELECT DATE_FORMAT(bill_date,'%Y-%m') b, SUM(total) v FROM purchases WHERE bill_date >= ? GROUP BY b");
$y12Exp   = $m12Series("SELECT DATE_FORMAT(spent_on,'%Y-%m') b, SUM(amount) v FROM expenses WHERE spent_on >= ? GROUP BY b");

$modes = all("SELECT name, ROUND(SUM(v), 2) v FROM (
        SELECT CASE WHEN payment_mode IN ('', 'Credit') OR payment_mode IS NULL THEN 'Cash' WHEN payment_mode = 'Bank Transfer' THEN 'Bank' ELSE payment_mode END name, paid_amount v
          FROM invoices WHERE account_only = 0 AND paid_amount > 0 AND invoice_date BETWEEN ? AND ?
        UNION ALL SELECT CASE WHEN mode = 'Bank Transfer' THEN 'Bank' ELSE COALESCE(NULLIF(mode, ''), 'Cash') END, amount
          FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN ? AND ?) x GROUP BY name ORDER BY v DESC", [...$RP, ...$RP]);
$types = one("SELECT COALESCE(SUM(CASE WHEN invoice_type = 'gst' THEN total END),0) g, COALESCE(SUM(CASE WHEN invoice_type <> 'gst' THEN total END),0) c
              FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $RP);
$topItems = all("SELECT ii.description name, ROUND(SUM(ii.amount), 2) v, SUM(ii.qty) q FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                 WHERE i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? GROUP BY ii.description ORDER BY v DESC LIMIT 8", $RP);
require_once APP_ROOT . '/includes/day_bill.php';
$topCust = all("SELECT c.name, ROUND(SUM(i.total), 2) v FROM invoices i JOIN customers c ON c.id = i.customer_id
                WHERE i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? AND c.id <> ? GROUP BY c.id, c.name ORDER BY v DESC LIMIT 8", [...$RP, (int) direct_customer_id()]);
$catRows = all("SELECT COALESCE(NULLIF(it.category, ''), 'Other') name, ROUND(SUM(ii.amount), 2) v FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                LEFT JOIN items it ON it.id = ii.item_id WHERE i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? GROUP BY name ORDER BY v DESC", $RP);
if (count($catRows) > 7) {   // biggest 6 + the rest together
    $rest = array_sum(array_column(array_slice($catRows, 6), 'v'));
    $catRows = [...array_slice($catRows, 0, 6), ['name' => 'Others', 'v' => round($rest, 2)]];
}
$expCats = all("SELECT category name, ROUND(SUM(amount), 2) v FROM expenses WHERE spent_on BETWEEN ? AND ? GROUP BY category ORDER BY v DESC LIMIT 8", $RP);
$stockSt = one("SELECT SUM(stock_qty > 0 AND stock_qty > reorder_level) ok, SUM(stock_qty > 0 AND stock_qty <= reorder_level) low, SUM(stock_qty <= 0) out_ FROM items WHERE active = 1");
$hours = array_fill(8, 14, 0);   // 8 AM – 9 PM, other hours added when there are bills
foreach (all("SELECT HOUR(created_at) h, COUNT(*) n FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? AND TIME(created_at) <> '00:00:00' GROUP BY h", $RP) as $r) $hours[(int) $r['h']] = (int) $r['n'];
ksort($hours);
$hourLabels = array_map(fn($h) => date('g A', mktime($h, 0, 0)), array_keys($hours));
$wdNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$weekdays = array_fill(0, 7, 0);
foreach (all("SELECT WEEKDAY(invoice_date) d, SUM(total) v FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? GROUP BY d", $RP) as $r) $weekdays[(int) $r['d']] = round((float) $r['v'], 2);

require_once APP_ROOT . '/includes/tile_reports.php';
$profit = tile_report_allowed('profit') ? (float) tile_report('profit', $R['from'] ?: $firstBill, $R['to'] ?: $today, 1)['total'] : null;

// shop at a glance
$glance = one("SELECT COUNT(*) n, COUNT(DISTINCT NULLIF(brand, '')) brands, COUNT(DISTINCT NULLIF(category, '')) cats,
                      COALESCE(SUM(CASE WHEN stock_qty > 0 THEN stock_qty * purchase_price END), 0) cost, COALESCE(SUM(CASE WHEN stock_qty > 0 THEN stock_qty * sale_price END), 0) worth
               FROM items WHERE active = 1");
$custN = (int) scalar("SELECT COUNT(*) FROM customers WHERE active = 1");
$suppN = (int) scalar("SELECT COUNT(*) FROM suppliers WHERE active = 1");
$fyFrom = substr(fin_year_full($today), 0, 4) . '-04-01';
$fySale = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND invoice_date >= ?", [$fyFrom]);
$fyBills = (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND invoice_date >= ?", [$fyFrom]);

/** One chart column for the dashboard (hidden / shown from the "Charts" menu). */
function dash_chart(string $key, string $cols, string $title, string $hint = ''): void
{
    echo '<div class="' . e($cols) . ' dash-chart" data-dash="' . e($key) . '" data-title="' . e($title) . '">' . rk_chart('ch_' . $key, $title, $hint) . '</div>';
}

/** The report behind a tile for the chosen dates; $else when this login may not open it. */
function dash_tile(string $kind, string $else = ''): string
{
    global $R;
    return tile_report_allowed($kind) ? 'admin/reports/tile.php?' . http_build_query(['kind' => $kind] + (TILE_KINDS[$kind][2] ? ['from' => $R['from'], 'to' => $R['to']] : [])) : $else;
}

/** A main figure: $tone = blue / green / amber / red, $was = the period before (null = nothing to compare), $line = numbers for the small line. */
function dash_kpi(string $label, float $value, string $sub, string $icon, string $tone, string $href = '', ?float $was = null, array $line = [], array $top = []): void
{
    $cmp = '';
    if ($was !== null && $was > 0.5) {
        $pc = (int) round(($value - $was) / $was * 100);
        $cmp = '<span class="dk-cmp ' . ($pc > 0 ? 'up' : ($pc < 0 ? 'down' : '')) . '" title="' . e('Before: ' . inr($was)) . '"><i class="bi ' . ($pc > 0 ? 'bi-arrow-up-right' : ($pc < 0 ? 'bi-arrow-down-right' : 'bi-dash')) . '"></i> ' . ($pc > 999 ? '999+' : abs($pc)) . '%</span>';
    }
    $svg = '';
    if (count($line) > 2 && max($line) > 0) {
        $max = max($line); $n = count($line) - 1; $pts = [];
        foreach (array_values($line) as $i => $v) $pts[] = round($i / $n * 200, 1) . ',' . round(38 - max(0, $v) / $max * 34, 1);
        $svg = '<svg class="dk-line" viewBox="0 0 200 40" preserveAspectRatio="none" aria-hidden="true"><polygon points="0,40 ' . implode(' ', $pts) . ' 200,40"/><polyline points="' . implode(' ', $pts) . '"/></svg>';
    }
    echo '<div class="col-6 col-xl-3"><div class="card dk dk-' . $tone . ' h-100 mb-0"><div class="card-body"><div class="dk-top"><span class="dk-label">'
        . ($href !== '' ? '<a class="stretched-link" href="' . e(url($href)) . '">' . e($label) . '</a>' : e($label)) . '</span><i class="bi ' . $icon . ' dk-ic"></i></div>'
        . '<div class="dk-val"><span>' . inr($value) . '</span>' . $cmp . '</div><div class="dk-sub">' . e($sub) . '</div></div>' . $svg
        . (!empty($top[0]) ? '<div class="dk-foot"><span>Highest</span><b translate="no">' . e($top[0]) . '</b><span>' . inr($top[1]) . '</span></div>' : '') . '</div></div>';
}

/** A smaller figure in the strip under the main ones. */
function dash_fig(string $label, string $value, string $sub = '', string $href = '', string $class = ''): void
{
    echo '<div class="df"><span class="df-l">' . ($href !== '' ? '<a class="stretched-link" href="' . e(url($href)) . '">' . e($label) . '</a>' : e($label)) . '</span><b class="df-v ' . $class . '">' . $value . '</b>'
        . ($sub !== '' ? '<span class="df-s">' . e($sub) . '</span>' : '') . '</div>';
}

$billKinds = ua_bill_kinds();
$canCollect = can('payments.receive') && can('customers.view');
$canRem = can('reminders.view');
if ($canRem) {
    require_once APP_ROOT . '/includes/daily_brief.php';
    $B = daily_brief(5);
    $taskRows = task_reminders_open(true, 50);
    $taskLate = count(array_filter($taskRows, fn($t) => $t['days'] < 0));
}
?>
<div class="dash-head">
  <div class="me-auto"><h4 class="mb-0">Dashboard</h4><div class="text-muted small"><?= date('l, d-M-Y') ?></div></div>
  <form class="row g-2 align-items-end"><?= date_range_field($R, 'Period') ?></form>
  <div class="dropdown">
    <button class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bi bi-bar-chart"></i> Charts</button>
    <div class="dropdown-menu dropdown-menu-end p-2" id="dashMenu" style="min-width:240px">
      <div class="small text-muted px-1 pb-1">Show on the dashboard (saved in this browser)</div>
      <div id="dashToggles"></div>
      <div class="d-flex gap-2 pt-2 border-top mt-1"><button type="button" class="btn btn-sm btn-light flex-fill" data-dash-all="1">Show all</button><button type="button" class="btn btn-sm btn-light flex-fill" data-dash-all="0">Hide all</button></div>
    </div>
  </div>
  <?php if ($canCollect): ?><a class="btn btn-outline-primary" href="<?= url('admin/customers/collect.php') ?>"><i class="bi bi-cash-coin"></i> Receive payment</a><?php endif; ?>
  <?php if (count($billKinds) === 1): $bk1 = reset($billKinds); ?><a class="btn btn-primary" href="<?= e($bk1[3]) ?>"><i class="bi bi-plus-lg"></i> New bill</a>
  <?php elseif ($billKinds): ?><div class="dropdown"><button type="button" class="btn btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-plus-lg"></i> New bill</button>
    <div class="dropdown-menu dropdown-menu-end"><?php foreach ($billKinds as [$t, $ic, , $href]): ?><a class="dropdown-item" href="<?= e($href) ?>"><i class="bi <?= $ic ?> me-2 text-muted"></i><?= e($t) ?></a><?php endforeach; ?></div></div><?php endif; ?>
</div>

<div class="row g-3 mb-3">
  <?php
  dash_kpi('Sales', $sale, $bills . ' bill' . ($bills === 1 ? '' : 's') . ($R['from'] === $today && $R['to'] === $today ? '' : ' · today ' . inr($todaySale)), 'bi-receipt', 'blue', dash_tile('sales', can('bills.view') ? 'admin/invoices/index.php?' . $rangeQs : ''), $prevSale, $trendSales);
  dash_kpi('Collected', $collected, 'With bills and old dues', 'bi-wallet2', 'green', dash_tile('collected'), $prevColl, $trendColl);
  dash_kpi('To collect', $custPending, $custDueN . ' customer' . ($custDueN === 1 ? '' : 's'), 'bi-people', 'amber', dash_tile('dues'), null, [], $topPending ? [$topPending[0]['name'], $topPending[0]['bal']] : []);
  dash_kpi('To pay', $suppPending, $suppDueN . ' supplier' . ($suppDueN === 1 ? '' : 's'), 'bi-truck', 'red', can('suppliers.view') ? 'admin/suppliers/index.php' : '', null, [], can('suppliers.view') ? $suppTop : []);
  ?>
</div>
<div class="card dash-figs mb-3">
  <?php
  dash_fig('Purchases', inr($purchase), $purchaseN . ' bill' . ($purchaseN === 1 ? '' : 's'), dash_tile('purchases'));
  dash_fig('Expenses', inr($expense), '', dash_tile('expenses'));
  if ($profit !== null) dash_fig('Profit on products', inr($profit), 'sale price less purchase price', dash_tile('profit'));
  dash_fig('GST on sales', inr($gstRange));
  dash_fig('Stock value', inr(can('items.cost') ? $glance['cost'] : $glance['worth']), can('items.cost') ? 'at purchase price' : 'at selling price', isset($links['items']) ? 'admin/items/index.php' : '');
  dash_fig('Low stock', (string) $lowStockCount, 'of ' . number_format((int) $glance['n']) . ' products', dash_tile('low'), $lowStockCount ? 'text-danger' : '');
  dash_fig('Sales this financial year', inr($fySale), number_format($fyBills) . ' bills');
  dash_fig('Customers · Suppliers', number_format($custN) . ' · ' . number_format($suppN));
  ?>
</div>

<?php if ($canRem): ?>
<div class="row g-3 mb-3">
  <div class="col-xl-8">
    <div class="card h-100 mb-0" id="dashTasks">
      <div class="card-header dash-ch"><span>Reminders</span><?php if ($taskRows): ?><span class="badge badge-soft-<?= $taskLate ? 'danger' : 'warning' ?>"><?= $taskLate ? $taskLate . ' overdue' : count($taskRows) . ' to do' ?></span><?php endif; ?>
        <span class="ms-auto small d-flex gap-3 text-nowrap"><?php if (can('reminders.send')): ?><a href="<?= url('admin/reminders/index.php?tab=todo#taskForm') ?>"><i class="bi bi-plus-lg"></i> Add</a><?php endif; ?><a href="<?= url('admin/reminders/index.php?tab=todo') ?>">All →</a></span></div>
      <?php if ($taskRows): ?><div class="table-responsive"><table class="table table-sm align-middle mb-0 dash-tasks">
        <thead><tr><th>Reminder</th><th class="d-none d-sm-table-cell">Due date</th><th class="num">Amount</th><th class="no-sort text-end">Action</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($taskRows, 0, 6) as $t): ?>
          <tr>
            <td class="dt-w"><a href="<?= e(url($t['link'] ?: 'admin/reminders/index.php?tab=todo')) ?>"<?= $t['party'] !== '' ? ' translate="no"' : '' ?>><?= e($t['party'] ?: $t['title']) ?></a><?php if ($t['party'] !== ''): ?><div class="small text-muted"><?= e($t['title']) ?></div><?php endif; ?><div class="small d-sm-none<?= $t['days'] < 0 ? ' dt-late' : '' ?>"><?= date_ago($t['due_date']) ?></div></td>
            <td class="d-none d-sm-table-cell text-nowrap<?= $t['days'] < 0 ? ' dt-late' : '' ?>" data-sort="<?= e($t['due_date']) ?>"><?= date_ago($t['due_date']) ?></td>
            <td class="num"><?= (float) $t['amount'] > 0 ? money($t['amount']) : '' ?></td>
            <td class="text-end text-nowrap"><?php if (can('reminders.send')): ?><a class="btn btn-sm btn-icon btn-light" title="Edit" aria-label="Edit" href="<?= e(url('admin/reminders/index.php?tab=todo&edit=' . (int) $t['id'] . '#taskForm')) ?>"><i class="bi bi-pencil"></i></a> <?php endif; ?><?= ua_task_button($t, 'btn btn-sm btn-outline-success') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if (count($taskRows) > 6): ?><a class="dash-more" href="<?= url('admin/reminders/index.php?tab=todo') ?>">See all <?= count($taskRows) ?> reminders</a><?php endif; ?>
      <?php else: ?><div class="dash-empty"><i class="bi bi-check2-circle"></i> Nothing to do today</div><?php endif; ?>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="card h-100 mb-0">
      <div class="card-header dash-ch"><span>Follow up</span></div>
      <div class="dash-follow">
        <?php if ($B['collect']): ?><a href="<?= url('admin/reminders/index.php?tab=due') ?>"><i class="bi bi-people"></i><span><b>Customers to collect</b><small><?= $B['collect']['count'] . ' customer' . ($B['collect']['count'] === 1 ? '' : 's') ?></small></span><strong><?= inr($B['collect']['total']) ?></strong></a><?php endif; ?>
        <?php if ($B['pay']): ?><a href="<?= url('admin/reminders/index.php?tab=todo') ?>"><i class="bi bi-truck"></i><span><b>Suppliers to pay</b><small><?= $B['pay']['count'] . ' supplier' . ($B['pay']['count'] === 1 ? '' : 's') . ' · purchases over ' . $B['pay']['days'] . ' days' ?></small></span><strong><?= inr($B['pay']['total']) ?></strong></a><?php endif; ?>
        <?php if (feature_on('vehicles') || $dueRemCount): ?><a href="<?= url('admin/reminders/index.php?tab=service') ?>"><i class="bi bi-tools"></i><span><b>Service reminders</b><small>due within 7 days</small></span><strong><?= $dueRemCount ?></strong></a><?php endif; ?>
        <?php if (can('purchases.orders')): ?><a href="<?= url('admin/purchases/reorder.php') ?>"><i class="bi bi-cart-check"></i><span><b>Products to order</b><small>at / below reorder level</small></span><strong><?= $lowStockCount ?></strong></a><?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?= $taskRows ? ua_task_sheet('dash') : '' ?>
<?php endif; ?>

<div class="row g-3 mb-4">
  <?php
  dash_chart('trend', 'col-lg-8', 'Sales vs collected', $R['from'] && $R['from'] === $R['to'] ? '· last 14 days' : '· by ' . $by);
  dash_chart('modes', 'col-lg-4', 'Payment modes', '· money received');
  dash_chart('year', 'col-lg-8', 'Sales, purchases & expenses', '· last 12 months');
  dash_chart('types', 'col-lg-4', 'GST / cash bills');
  dash_chart('items', 'col-lg-6', 'Top products', '· by sale amount');
  dash_chart('customers', 'col-lg-6', 'Top customers', '· walk-in left out');
  dash_chart('cats', 'col-lg-4', 'Sales by category');
  dash_chart('expenses', 'col-lg-4', 'Expenses by category');
  dash_chart('stock', 'col-lg-4', 'Stock status', '· products');
  dash_chart('hours', 'col-lg-6', 'Busy hours', '· bills by time of day');
  dash_chart('weekdays', 'col-lg-6', 'Sales by day of the week');
  ?>
  <?php
  // Customers on the map (shop locations from the customer form, V044): bubble size = balance due. Full width.
  $mapRows = null; $mapMissing = 0;
  if (can('customers.view')) {
      require_once APP_ROOT . '/includes/party_files.php';     // customer_geo_ready()
      require_once APP_ROOT . '/includes/credit_notes.php';
      require_once APP_ROOT . '/includes/daily_brief.php';     // customers_sql(): balance due
      if (customer_geo_ready()) {
          $mapRows = all("SELECT x.id, x.name, x.phone, x.balance, x.last_bill, g.latitude lat, g.longitude lng
                          FROM (" . customers_sql() . " WHERE c.active = 1) x JOIN customers g ON g.id = x.id
                          WHERE g.latitude IS NOT NULL AND g.longitude IS NOT NULL");
          $mapMissing = (int) scalar("SELECT COUNT(*) FROM customers WHERE active = 1 AND (latitude IS NULL OR longitude IS NULL)");
      }
  }
  if ($mapRows !== null):
      $mapDue = array_sum(array_map(fn($r) => max(0, (float) $r['balance']), $mapRows));
  ?>
  <div class="col-md-12 dash-chart" data-dash="map" data-title="Customers on the map">
    <div class="card mb-0">
      <div class="card-header d-flex align-items-center gap-2 py-2 flex-wrap">
        <div class="fw-semibold me-auto"><i class="bi bi-geo-alt"></i> Customers on the map
          <span class="small text-muted fw-normal">· <?= count($mapRows) ?> with a location<?= $mapDue > 0.5 ? ' · ' . inr($mapDue) . ' due' : '' ?></span></div>
        <div class="btn-group btn-group-sm" role="group" id="mapShow">
          <button type="button" class="btn btn-outline-secondary active" data-show="all">All</button>
          <button type="button" class="btn btn-outline-secondary" data-show="due">With dues</button>
        </div>
      </div>
      <div class="card-body p-0 position-relative">
        <div id="custMap" style="height:440px;border-radius:0 0 var(--bs-border-radius) var(--bs-border-radius)"></div>
        <?php if (!$mapRows): ?>
          <div class="position-absolute top-50 start-50 translate-middle text-center bg-white rounded shadow-sm p-3 small" style="z-index:500;max-width:320px">
            <i class="bi bi-geo-alt fs-4 text-primary"></i><br>No customer has a shop location yet.<br>
            Open a customer → <b>Edit</b> → <b>Shop location</b> → <b>Current location</b> (at their shop), or type the latitude and longitude.</div>
        <?php endif; ?>
      </div>
      <div class="card-footer small text-muted d-flex flex-wrap gap-3 py-2">
        <span><span class="d-inline-block rounded-circle" style="width:10px;height:10px;background:#ef4444"></span> Balance due (bigger = more)</span>
        <span><span class="d-inline-block rounded-circle" style="width:10px;height:10px;background:#22c55e"></span> Nothing due</span>
        <span><span class="d-inline-block rounded-circle" style="width:10px;height:10px;background:#3b82f6"></span> Advance with us</span>
        <?php if ($mapMissing): ?><a class="ms-auto" href="<?= url('admin/customers/index.php') ?>"><?= $mapMissing ?> customer<?= $mapMissing > 1 ? 's' : '' ?> without a location — add from the customer's Edit page</a><?php endif; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>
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
              <td><?= date_ago($r['invoice_date']) ?></td>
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
                   <?= wa_lang_attrs((string) $c['phone'], fn($l) => due_message($c['name'], (float) $c['bal'], $l)) ?>><i class="bi bi-whatsapp"></i></a>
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
      <div class="card-header d-flex justify-content-between"><span>Low Stock</span><span class="small"><?php if (can('purchases.orders')): ?><a href="<?= url('admin/purchases/reorder.php') ?>"><i class="bi bi-cart-check"></i> Order sheets</a> · <?php endif; ?><a href="<?= url('admin/items/index.php?filter=low') ?>">All →</a></span></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <tbody>
          <?php foreach ($lowStock as $it): ?>
            <tr>
              <td><a href="<?= url('admin/items/view.php?id=' . $it['id']) ?>"><?= e($it['part_number']) ?></a> — <?= e($it['name']) ?></td>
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

<?php if (!can('reports.export')): ?><style>.rk-dl { display: none !important; }</style><?php endif; ?>
<?php
$FOOT_JS = '<script>window.RK_META = ' . rk_json(['company' => company_name(), 'period' => $R['label'], 'report' => 'Dashboard']) . ';</script>' . rk_scripts() . '<script>
(function () {
  const KEY = "vendhan.dashHide";
  let hide = []; try { hide = JSON.parse(localStorage.getItem(KEY) || "[]"); } catch (e) {}
  const cols = [...document.querySelectorAll(".dash-chart")];
  const box = document.getElementById("dashToggles");
  const apply = () => { cols.forEach(c => c.classList.toggle("d-none", hide.includes(c.dataset.dash))); window.dispatchEvent(new Event("resize")); };
  const save = () => { try { localStorage.setItem(KEY, JSON.stringify(hide)); } catch (e) {} };
  box.innerHTML = cols.map(c => `<label class="dropdown-item d-flex align-items-center gap-2 rounded"><input type="checkbox" class="form-check-input m-0" value="${c.dataset.dash}" ${hide.includes(c.dataset.dash) ? "" : "checked"}> ${c.dataset.title.replace(/[<&]/g, "")}</label>`).join("");
  box.addEventListener("change", e => { const v = e.target.value; hide = e.target.checked ? hide.filter(x => x !== v) : [...hide, v]; save(); apply(); });
  document.querySelectorAll("[data-dash-all]").forEach(b => b.onclick = () => {
    hide = b.dataset.dashAll === "1" ? [] : cols.map(c => c.dataset.dash); save();
    box.querySelectorAll("input").forEach(i => i.checked = b.dataset.dashAll === "1"); apply();
  });
  apply();
  const brand = getComputedStyle(document.documentElement).getPropertyValue("--brand").trim() || "#3a57e8";
  const cats = ' . rk_json(array_values($buckets)) . ';
  rkChart("ch_trend", "Sales vs collected", { chart: { type: "line", height: 320 }, stroke: { width: [0, 3], curve: "straight" }, markers: { size: [0, cats.length > 31 ? 0 : 3] },
    colors: [brand, "#22c55e"], plotOptions: { bar: { columnWidth: "60%", borderRadius: 3 } },
    series: [{ name: "Sales", type: "column", data: ' . rk_json($trendSales) . ' }, { name: "Collected", type: "line", data: ' . rk_json($trendColl) . ' }],
    xaxis: { categories: cats, labels: { rotate: -45, hideOverlappingLabels: true } } });
  rkChart("ch_modes", "Payment modes", { chart: { type: "donut", height: 320 }, valueLabel: "Received",
    series: ' . rk_json(array_map(fn($m) => (float) $m['v'], $modes)) . ', labels: ' . rk_json(array_column($modes, 'name')) . ' });
  rkChart("ch_year", "Sales, purchases & expenses", { chart: { type: "bar", height: 320 }, colors: [brand, "#0ea5e9", "#ef4444"],
    plotOptions: { bar: { columnWidth: "70%", borderRadius: 3 } },
    series: [{ name: "Sales", data: ' . rk_json($y12Sales) . ' }, { name: "Purchases", data: ' . rk_json($y12Purch) . ' }, { name: "Expenses", data: ' . rk_json($y12Exp) . ' }],
    xaxis: { categories: ' . rk_json(array_values($m12)) . ' } });
  rkChart("ch_types", "GST / cash bills", { chart: { type: "donut", height: 320 }, valueLabel: "Sales", colors: [brand, "#14b8a6"],
    series: ' . rk_json([round((float) $types['g'], 2), round((float) $types['c'], 2)]) . ', labels: ["GST bills", "Cash bills"] });
  rkChart("ch_items", "Top products", { chart: { type: "bar", height: 340 }, colors: ["#8b5cf6"], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
    series: [{ name: "Sales", data: ' . rk_json(array_map(fn($r) => (float) $r['v'], $topItems)) . ' }],
    xaxis: { categories: ' . rk_json(array_map(fn($r) => mb_strimwidth($r['name'], 0, 34, '…'), $topItems)) . ', labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN", { notation: "compact" }) } }, yaxis: { labels: { formatter: v => v, maxWidth: 220 } } });
  rkChart("ch_customers", "Top customers", { chart: { type: "bar", height: 340 }, colors: ["#f59e0b"], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
    series: [{ name: "Sales", data: ' . rk_json(array_map(fn($r) => (float) $r['v'], $topCust)) . ' }],
    xaxis: { categories: ' . rk_json(array_map(fn($r) => mb_strimwidth($r['name'], 0, 34, '…'), $topCust)) . ', labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN", { notation: "compact" }) } }, yaxis: { labels: { formatter: v => v, maxWidth: 220 } } });
  rkChart("ch_cats", "Sales by category", { chart: { type: "donut", height: 320 }, valueLabel: "Sales",
    series: ' . rk_json(array_map(fn($r) => (float) $r['v'], $catRows)) . ', labels: ' . rk_json(array_column($catRows, 'name')) . ' });
  rkChart("ch_expenses", "Expenses by category", { chart: { type: "donut", height: 320 }, valueLabel: "Spent",
    series: ' . rk_json(array_map(fn($r) => (float) $r['v'], $expCats)) . ', labels: ' . rk_json(array_column($expCats, 'name')) . ' });
  rkChart("ch_stock", "Stock status", { chart: { type: "donut", height: 320 }, money: false, colors: ["#22c55e", "#f59e0b", "#ef4444"], valueLabel: "Products",
    series: ' . rk_json([(int) $stockSt['ok'], (int) $stockSt['low'], (int) $stockSt['out_']]) . ', labels: ["In stock", "Running low", "Out of stock"] });
  rkChart("ch_hours", "Busy hours", { chart: { type: "area", height: 300 }, money: false, colors: ["#0ea5e9"], fill: { type: "gradient", gradient: { opacityFrom: .45, opacityTo: .05 } },
    series: [{ name: "Bills", data: ' . rk_json(array_values($hours)) . ' }], xaxis: { categories: ' . rk_json($hourLabels) . ' } });
  rkChart("ch_weekdays", "Sales by day of the week", { chart: { type: "bar", height: 300 }, colors: ["#14b8a6"], plotOptions: { bar: { columnWidth: "55%", borderRadius: 4, distributed: false } },
    series: [{ name: "Sales", data: ' . rk_json($weekdays) . ' }], xaxis: { categories: ' . rk_json($wdNames) . ' } });
})();
</script>';
if ($mapRows !== null) {
    $FOOT_JS .= '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function () {   // customers on the map: OpenStreetMap, one bubble per shop, size by balance due
  const el = document.getElementById("custMap"); if (!el || !window.L) return;
  const rows = ' . rk_json(array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone'], 'bal' => round((float) $r['balance'], 2),
                                              'last' => $r['last_bill'] ? date('d-M-Y', strtotime($r['last_bill'])) . ' · ' . days_ago($r['last_bill']) : '', 'lat' => (float) $r['lat'], 'lng' => (float) $r['lng']], $mapRows)) . ';
  const base = ' . rk_json(url('admin/customers/view.php?id=')) . ';
  const map = L.map(el, { scrollWheelZoom: false }).setView([11.0, 78.5], 7);   // Tamil Nadu until the shops are known
  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 19, attribution: "&copy; OpenStreetMap contributors" }).addTo(map);
  map.on("focus", () => map.scrollWheelZoom.enable()); map.on("blur", () => map.scrollWheelZoom.disable());
  const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;" }[c]));
  const money = n => "₹" + Number(n).toLocaleString("en-IN", { maximumFractionDigits: 2 });
  const max = Math.max(1, ...rows.map(r => r.bal));
  const layer = L.featureGroup().addTo(map);
  const draw = onlyDue => {
    layer.clearLayers();
    rows.filter(r => !onlyDue || r.bal > 0.5).forEach(r => {
      const due = r.bal > 0.5, adv = r.bal < -0.5, col = due ? "#ef4444" : adv ? "#3b82f6" : "#22c55e";
      L.circleMarker([r.lat, r.lng], { radius: due ? 7 + 18 * Math.sqrt(r.bal / max) : 7, color: "#fff", weight: 2, fillColor: col, fillOpacity: .85 })
        .bindTooltip(esc(r.name) + (due ? " · " + money(r.bal) : ""))
        .bindPopup(`<b>${esc(r.name)}</b>${r.phone ? "<br>" + esc(r.phone) : ""}<br>${due ? `<span class="text-danger fw-semibold">Due ${money(r.bal)}</span>` : adv ? `Advance ${money(-r.bal)}` : "Nothing due"}`
          + (r.last ? `<br><span class="text-muted">Last bill ${r.last}</span>` : "")
          + `<div class="mt-1 d-flex gap-2"><a href="${base}${r.id}">Open</a><a target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&destination=${r.lat},${r.lng}">Directions</a></div>`)
        .addTo(layer);
    });
    if (layer.getLayers().length) map.fitBounds(layer.getBounds().pad(0.15), { maxZoom: 15 });
  };
  draw(false);
  document.querySelectorAll("#mapShow [data-show]").forEach(b => b.onclick = () => {
    document.querySelectorAll("#mapShow [data-show]").forEach(x => x.classList.toggle("active", x === b)); draw(b.dataset.show === "due");
  });
  window.addEventListener("resize", () => map.invalidateSize());
})();
</script>';
}
require_once dirname(__DIR__) . '/includes/footer.php'; ?>
