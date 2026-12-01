<?php
// Customer report: customer-wise sales and collections in a period, current balance (same sum as the customer ledger),
// dues ageing (the balance matched to the newest bills, so what is left is the oldest — 0-30 / 31-60 / 61-90 / 90+ days),
// new customers, retail vs dealer. Filters: customer, type, name / phone, dues only.
$PAGE_TITLE = 'Customer Report';
$NAV = 'rep_cust';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/report_kit.php';
require_once __DIR__ . '/../../includes/credit_notes.php';

$R = date_range('month');
$by = rk_group($R);
$F = [$R['sql_from'], $R['sql_to']];

// which customers
$W = ['1 = 1']; $P = [];
if ($cid = (int) get('customer')) { $W[] = 'c.id = ?'; $P[] = $cid; }
if (in_array(get('type'), ['retail', 'dealer'], true)) { $W[] = 'c.customer_type = ?'; $P[] = get('type'); }
require_once APP_ROOT . '/includes/vehicles.php';
if (($q = trim((string) get('q'))) !== '') { $W[] = '(c.name LIKE ? OR c.phone LIKE ? OR c.whatsapp LIKE ? OR c.vehicle_no LIKE ?' . vehicle_search_sql('c') . ')'; array_push($P, "%$q%", "%$q%", "%$q%", "%$q%"); if (vehicles_ready()) $P[] = "%$q%"; }
$show = in_array(get('show'), ['dues', 'active', 'advance'], true) ? get('show') : '';

$rows = all("SELECT c.id, c.name, c.phone, c.customer_type, c.created_at, c.opening_balance,
       COALESCE(a.inv, 0) inv, COALESCE(a.at_bill, 0) at_bill, COALESCE(pa.pay, 0) pay, COALESCE(g.goods, 0) + COALESCE(cn.cn, 0) goods,
       COALESCE(s.sales, 0) sales, COALESCE(s.bills, 0) bills, COALESCE(s.paid_at_bill, 0) + COALESCE(pp.recv, 0) received, a.last_bill
  FROM customers c
  LEFT JOIN (SELECT customer_id, SUM(total) inv, SUM(paid_amount) at_bill, MAX(invoice_date) last_bill FROM invoices GROUP BY customer_id) a ON a.customer_id = c.id
  LEFT JOIN (SELECT customer_id, SUM(amount) pay FROM customer_payments GROUP BY customer_id) pa ON pa.customer_id = c.id
  LEFT JOIN (SELECT customer_id, SUM(total) goods FROM customer_goods GROUP BY customer_id) g ON g.customer_id = c.id
  " . credit_notes_join_sql() . "
  LEFT JOIN (SELECT customer_id, SUM(total) sales, COUNT(*) bills, SUM(paid_amount) paid_at_bill FROM invoices
             WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? GROUP BY customer_id) s ON s.customer_id = c.id
  LEFT JOIN (SELECT customer_id, SUM(amount) recv FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN ? AND ? GROUP BY customer_id) pp ON pp.customer_id = c.id
 WHERE " . implode(' AND ', $W) . " ORDER BY c.name", array_merge($F, $F, $P));

$list = [];
foreach ($rows as $r) {
    $r['balance'] = round((float) $r['opening_balance'] + (float) $r['inv'] - (float) $r['at_bill'] - (float) $r['pay'] - (float) $r['goods'], 2);
    if ($show === 'dues' && $r['balance'] <= 0.5) continue;
    if ($show === 'advance' && $r['balance'] >= -0.5) continue;
    if ($show === 'active' && (float) $r['sales'] <= 0 && (float) $r['received'] <= 0) continue;
    $list[] = $r + ['age' => [0, 0, 0, 0]];
}

// ageing: walk each customer's bills newest first until the balance is used up; the rest of the balance is older than
// every bill (opening balance) and counts as 90+ days
$AGE = ['0–30 days', '31–60 days', '61–90 days', '90+ days'];
$owing = array_values(array_filter(array_keys($list), fn($k) => $list[$k]['balance'] > 0.5));
if ($owing) {
    $ids = array_map(fn($k) => (int) $list[$k]['id'], $owing);
    $billsBy = [];
    foreach (all("SELECT customer_id, invoice_date, total FROM invoices WHERE customer_id IN (" . implode(',', $ids) . ") AND total > 0 ORDER BY invoice_date DESC, id DESC") as $b) {
        $billsBy[$b['customer_id']][] = $b;
    }
    $now = strtotime(today());
    foreach ($owing as $k) {
        $left = $list[$k]['balance'];
        foreach ($billsBy[$list[$k]['id']] ?? [] as $b) {
            if ($left <= 0.004) break;
            $take = min($left, (float) $b['total']);
            $days = (int) (($now - strtotime($b['invoice_date'])) / 86400);
            $list[$k]['age'][$days <= 30 ? 0 : ($days <= 60 ? 1 : ($days <= 90 ? 2 : 3))] += $take;
            $left -= $take;
        }
        if ($left > 0.004) $list[$k]['age'][3] += $left;
    }
}

$sumL = fn($f) => round(array_sum(array_map($f, $list)), 2);
$outstanding = $sumL(fn($r) => max(0, $r['balance']));
$advance = $sumL(fn($r) => max(0, -$r['balance']));
$sales = $sumL(fn($r) => (float) $r['sales']);
$received = $sumL(fn($r) => (float) $r['received']);
$billed = count(array_filter($list, fn($r) => (float) $r['sales'] > 0));
$ageTot = array_map(fn($i) => $sumL(fn($r) => $r['age'][$i]), range(0, 3));

// new customers per bucket (same customer filters)
$buckets = rk_buckets($R, $by, (string) scalar("SELECT DATE(MIN(created_at)) FROM customers"));
$newRows = all("SELECT " . rk_bucket_sql('DATE(c.created_at)', $by) . " b, COUNT(*) n FROM customers c
                WHERE DATE(c.created_at) BETWEEN ? AND ? AND " . implode(' AND ', $W) . " GROUP BY b", array_merge($F, $P));
$newCount = array_sum(array_column($newRows, 'n'));
$byType = ['retail' => 0, 'dealer' => 0];
foreach ($list as $r) $byType[$r['customer_type']] = ($byType[$r['customer_type']] ?? 0) + (float) $r['sales'];
$topSales = array_slice(array_values(array_filter($list, fn($r) => (float) $r['sales'] > 0)), 0);
usort($topSales, fn($a, $b) => $b['sales'] <=> $a['sales']); $topSales = array_slice($topSales, 0, 10);
$topDues = array_values(array_filter($list, fn($r) => $r['balance'] > 0.5));
usort($topDues, fn($a, $b) => $b['balance'] <=> $a['balance']); $topDues = array_slice($topDues, 0, 10);

$customers = array_column(all("SELECT id, CONCAT(name, IF(phone IS NULL OR phone = '', '', CONCAT(' · ', phone))) n FROM customers WHERE active = 1 ORDER BY name"), 'n', 'id');
rk_head('Customer Report', 'bi-person-lines-fill', 'Sales, collections, dues and ageing by customer', $R);
rk_filters($R,
    rk_select('customer', 'Customer', $customers, 'All customers', true, '230px')
    . rk_text('q', 'Name / phone / vehicle', 'search')
    . rk_select('type', 'Type', ['retail' => 'Retail', 'dealer' => biz('dealer')], 'All', false, '120px')
    . rk_select('show', 'Show', ['active' => 'Billed or paid in period', 'dues' => 'With dues', 'advance' => 'With advance'], 'All customers', false, '190px')
    . rk_by_field($by),
    url('admin/reports/customers.php'));

rk_kpis([
    ['Outstanding (all time)', inr($outstanding), count($topDues) ? count(array_filter($list, fn($r) => $r['balance'] > 0.5)) . ' customers owe' : 'nobody owes', $outstanding > 0.5 ? 'text-danger' : ''],
    ['Over 90 days', inr($ageTot[3]), $outstanding > 0 ? round($ageTot[3] / $outstanding * 100) . '% of dues' : '', $ageTot[3] > 0.5 ? 'text-danger' : ''],
    ['Sales in period', inr($sales), $billed . ' customers billed'],
    ['Received in period', inr($received), $sales > 0 ? round($received / $sales * 100) . '% of sales' : '', 'text-success'],
    ['New customers', (string) $newCount, 'Advance held ' . inr($advance)],
]);
?>
<div class="row g-3 mb-3">
  <div class="col-xl-6"><?= rk_chart('chDues', 'Top 10 dues', 'current balance') ?></div>
  <div class="col-xl-6"><?= rk_chart('chAge', 'Dues ageing', 'how old the unpaid amount is') ?></div>
  <div class="col-xl-6"><?= rk_chart('chTop', 'Top 10 customers by sales') ?></div>
  <div class="col-xl-3 col-md-6"><?= rk_chart('chType', 'Retail vs ' . biz('dealer')) ?></div>
  <div class="col-xl-3 col-md-6"><?= rk_chart('chNew', 'New customers', 'by ' . $by) ?></div>
</div>

<div class="card"><div class="table-responsive" style="max-height:640px">
  <table class="table table-sm table-hover mb-0" data-export="Customer report">
    <thead><tr><th>Customer</th><th>Type</th><th>Phone</th><th class="num">Bills</th><th class="num">Sales</th><th class="num">Received</th><th class="num">Balance</th>
      <?php foreach ($AGE as $a): ?><th class="num text-nowrap"><?= $a ?></th><?php endforeach; ?><th>Last bill</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr><td><?= e($r['name']) ?></td><td><?= $r['customer_type'] === 'dealer' ? biz('dealer') : 'Retail' ?></td><td class="text-nowrap small"><?= e($r['phone']) ?></td>
        <td class="num"><?= (int) $r['bills'] ?></td><td class="num"><?= money($r['sales']) ?></td><td class="num"><?= money($r['received']) ?></td>
        <td class="num fw-semibold <?= $r['balance'] > 0.5 ? 'text-danger' : ($r['balance'] < -0.5 ? 'text-success' : '') ?>"><?= money($r['balance']) ?></td>
        <?php foreach ($r['age'] as $i => $v): ?><td class="num <?= $i === 3 && $v > 0.5 ? 'text-danger' : '' ?>"><?= $v > 0.004 ? money($v) : '' ?></td><?php endforeach; ?>
        <td class="text-nowrap" data-sort="<?= e((string) $r['last_bill']) ?>"><?= $r['last_bill'] ? date('d-M-Y', strtotime($r['last_bill'])) : '—' ?></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/customers/view.php?id=' . $r['id']) ?>">Ledger</a></td></tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr class="rk-empty"><td colspan="13" class="text-center text-muted py-4">No customers for these filters</td></tr><?php endif; ?>
    </tbody>
    <?php if ($list): ?><tfoot><tr class="fw-bold"><td colspan="3">Total · <?= count($list) ?> customers</td><td class="num"><?= array_sum(array_map(fn($r) => (int) $r['bills'], $list)) ?></td>
      <td class="num"><?= money($sales) ?></td><td class="num"><?= money($received) ?></td><td class="num"><?= money($sumL(fn($r) => $r['balance'])) ?></td>
      <?php foreach ($ageTot as $v): ?><td class="num"><?= money($v) ?></td><?php endforeach; ?><td></td><td></td></tr></tfoot><?php endif; ?>
  </table>
</div></div>
<?php
$names = fn($a) => array_map(fn($r) => mb_strimwidth((string) $r['name'], 0, 24, '…'), $a);
$FOOT_JS = rk_scripts() . '<script>
const hbar = (id, title, color, names, vals) => rkChart(id, title, { chart: { type: "bar", height: 360 }, colors: color ? [color] : undefined,
  plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } }, series: [{ name: title.includes("dues") ? "Balance" : "Sales", data: vals }],
  xaxis: { categories: names, labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN") } }, yaxis: { labels: { formatter: v => v, maxWidth: 200 } } });
hbar("chDues", "Top 10 dues", "#ef4444", ' . rk_json($names($topDues)) . ', ' . rk_json(array_map(fn($r) => $r['balance'], $topDues)) . ');
hbar("chTop", "Top 10 customers by sales", null, ' . rk_json($names($topSales)) . ', ' . rk_json(array_map(fn($r) => round((float) $r['sales'], 2), $topSales)) . ');
rkChart("chAge", "Dues ageing", { chart: { type: "bar", height: 360 }, colors: ["#22c55e", "#f59e0b", "#f97316", "#ef4444"],
  plotOptions: { bar: { distributed: true, borderRadius: 4, columnWidth: "55%" } }, legend: { show: false },
  dataLabels: { enabled: true, formatter: v => v ? "₹" + Number(v).toLocaleString("en-IN", { maximumFractionDigits: 0 }) : "", offsetY: -4, style: { fontSize: "11px" } },
  series: [{ name: "Due", data: ' . rk_json($ageTot) . ' }], xaxis: { categories: ' . rk_json($AGE) . ' } });
rkChart("chType", ' . rk_json('Retail vs ' . biz('dealer')) . ', { chart: { type: "donut", height: 320 }, valueLabel: "Sales",
  series: ' . rk_json([round($byType['retail'], 2), round($byType['dealer'] ?? 0, 2)]) . ', labels: ' . rk_json(['Retail', biz('dealer')]) . ' });
rkChart("chNew", "New customers", { chart: { type: "bar", height: 320 }, money: false, colors: ["#a855f7"], plotOptions: { bar: { borderRadius: 3, columnWidth: "60%" } },
  series: [{ name: "New customers", data: ' . rk_json(rk_series($buckets, $newRows, ['n' => 'New'])[0]['data']) . ' }],
  xaxis: { categories: ' . rk_json(array_values($buckets)) . ', labels: { rotate: -45, hideOverlappingLabels: true } }, yaxis: { labels: { formatter: v => Math.round(v) } } });
</script>';
require_once __DIR__ . '/../../includes/footer.php';
