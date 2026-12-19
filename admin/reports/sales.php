<?php
// Sales report: bills of a period with filters (customer, bill no. / name, bill type, status, payment mode), sales trend,
// payment modes, top products / customers / categories, hour of day, and bill-wise + product-wise tables.
$PAGE_TITLE = 'Sales Report';
$NAV = 'rep_sales';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/report_kit.php';

$R = date_range('7d');
$by = rk_group($R);
$seeCost = can('items.cost');

// filters -> one WHERE for every query on invoices i
$W = ['i.account_only = 0', 'i.invoice_date BETWEEN ? AND ?'];
$P = [$R['sql_from'], $R['sql_to']];
if ($cid = (int) get('customer')) { $W[] = 'i.customer_id = ?'; $P[] = $cid; }
if (($q = trim((string) get('q'))) !== '') { $W[] = '(i.invoice_no LIKE ? OR i.customer_name LIKE ? OR i.customer_phone LIKE ?)'; array_push($P, "%$q%", "%$q%", "%$q%"); }
if (in_array(get('type'), ['gst', 'non_gst'], true)) { $W[] = 'i.invoice_type = ?'; $P[] = get('type'); }
if (in_array(get('status'), ['paid', 'partial', 'unpaid'], true)) { $W[] = bill_status_sql(get('status'), 'i.'); }
if (($mode = (string) get('mode')) !== '') { $W[] = 'i.payment_mode = ?'; $P[] = $mode; }
$WHERE = implode(' AND ', $W);

$bills = bills_with_due(all("SELECT i.id, i.invoice_no, i.invoice_date, i.invoice_type, i.customer_id, i.customer_name, i.payment_mode, i.status,
                     i.taxable_value, i.cgst + i.sgst + i.igst gst, i.total, i.paid_amount,
                     i.paid_amount + COALESCE((SELECT SUM(p.amount) FROM customer_payments p WHERE p.invoice_id = i.id), 0) paid
              FROM invoices i WHERE $WHERE ORDER BY i.invoice_date DESC, i.id DESC", $P));
foreach ($bills as &$b) $b['paid'] = round((float) $b['paid'] + $b['on_account'], 2);   // money on account settles bills too (includes/party_dues.php)
unset($b);
$sum = fn($k) => round(array_sum(array_map(fn($r) => (float) $r[$k], $bills)), 2);
$total = $sum('total'); $paid = $sum('paid'); $gst = $sum('gst'); $taxable = $sum('taxable_value');
$n = count($bills);
$gstBills = count(array_filter($bills, fn($r) => $r['invoice_type'] === 'gst'));

// trend
$buckets = rk_buckets($R, $by, (string) scalar("SELECT MIN(i.invoice_date) FROM invoices i WHERE $WHERE", $P));
$onAcc = array_filter(array_column($bills, 'on_account', 'id'));
$accSql = $onAcc ? ' + COALESCE(ELT(FIELD(i.id, ' . implode(',', array_keys($onAcc)) . '), ' . implode(',', $onAcc) . '), 0)' : '';
$trendRows = all("SELECT " . rk_bucket_sql('i.invoice_date', $by) . " b, SUM(i.total) sales, COUNT(*) bills,
                         SUM(i.paid_amount + COALESCE((SELECT SUM(p.amount) FROM customer_payments p WHERE p.invoice_id = i.id), 0)$accSql) paid
                  FROM invoices i WHERE $WHERE GROUP BY b", $P);
$modes = all("SELECT COALESCE(NULLIF(i.payment_mode, ''), 'Cash') m, SUM(i.total) v FROM invoices i WHERE $WHERE GROUP BY m ORDER BY v DESC", $P);
$topProducts = all("SELECT COALESCE(NULLIF(ii.part_number, ''), '') pn, ii.description d, it.category cat, SUM(ii.qty) qty, SUM(ii.amount) amt,
                           SUM(ii.taxable_amount) taxable, SUM(ii.qty * " . unit_cost_sql() . ") cost, COUNT(DISTINCT i.id) bills
                    FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id LEFT JOIN items it ON it.id = ii.item_id
                    WHERE $WHERE GROUP BY pn, d, cat ORDER BY amt DESC", $P);
$topCustomers = all("SELECT i.customer_name c, SUM(i.total) v, COUNT(*) n FROM invoices i WHERE $WHERE GROUP BY i.customer_id, i.customer_name ORDER BY v DESC LIMIT 10", $P);
$categories = all("SELECT COALESCE(NULLIF(it.category, ''), 'Other') c, SUM(ii.amount) v FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                   LEFT JOIN items it ON it.id = ii.item_id WHERE $WHERE GROUP BY c ORDER BY v DESC", $P);
if (count($categories) > 8) {   // keep the donut readable
    $rest = array_slice($categories, 7);
    $categories = array_merge(array_slice($categories, 0, 7), [['c' => 'Others (' . count($rest) . ')', 'v' => array_sum(array_column($rest, 'v'))]]);
}
// hour of day (bills with a real time; imported ones are at midnight)
$hours = all("SELECT HOUR(i.created_at) h, SUM(i.total) v, COUNT(*) n FROM invoices i
              WHERE $WHERE AND TIME(i.created_at) <> '00:00:00' AND DATE(i.created_at) = i.invoice_date GROUP BY h", $P);
$hourMap = array_column($hours, 'v', 'h');
$hourRange = range(min(8, ...array_map('intval', array_keys($hourMap) ?: [8])), max(21, ...array_map('intval', array_keys($hourMap) ?: [21])));

$customers = array_column(all("SELECT id, CONCAT(name, IF(phone IS NULL OR phone = '', '', CONCAT(' · ', phone))) n FROM customers WHERE active = 1 ORDER BY name"), 'n', 'id');
$modeList = array_column(all("SELECT DISTINCT payment_mode m FROM invoices WHERE payment_mode IS NOT NULL AND payment_mode <> '' ORDER BY m"), 'm', 'm');

rk_head('Sales Report', 'bi-graph-up-arrow', 'Bills, trend, products and payment modes', $R);
rk_filters($R,
    rk_select('customer', 'Customer', $customers, 'All customers', true, '230px')
    . rk_text('q', 'Bill no. / name / phone', 'e.g. 12LT or Murugan')
    . rk_select('type', 'Bill type', ['gst' => 'GST bills', 'non_gst' => 'Cash bills (no GST)'], 'All', false, '150px')
    . rk_select('status', 'Status', ['paid' => 'Paid', 'partial' => 'Partly paid', 'unpaid' => 'Unpaid'], 'All', false, '130px')
    . rk_select('mode', 'Payment mode', $modeList, 'All', false, '140px')
    . rk_by_field($by),
    url('admin/reports/sales.php'));

rk_kpis([
    ['Sales', inr($total), $n . ' bill' . ($n === 1 ? '' : 's') . ' · ' . $gstBills . ' GST'],
    ['Average bill', inr($n ? $total / $n : 0), 'per bill'],
    ['Taxable value', inr($taxable), 'GST ' . inr($gst)],
    ['Collected', inr($paid), $total > 0 ? round($paid / $total * 100) . '% of sales' : '', 'text-success'],
    ['Due on these bills', inr(max(0, $total - $paid)), 'still to collect', $total - $paid > 0.5 ? 'text-danger' : ''],
]);
?>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><?= rk_chart('chTrend', 'Sales trend', 'by ' . $by) ?></div>
  <div class="col-xl-4"><?= rk_chart('chModes', 'Sales by payment mode') ?></div>
  <div class="col-xl-6"><?= rk_chart('chProducts', 'Top 10 products') ?></div>
  <div class="col-xl-6"><?= rk_chart('chCustomers', 'Top 10 customers') ?></div>
  <div class="col-xl-5"><?= rk_chart('chCats', 'Sales by category') ?></div>
  <div class="col-xl-7"><?= rk_chart('chHours', 'Sales by hour of the day', 'busy hours') ?></div>
</div>

<ul class="nav nav-tabs" role="tablist">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tBills" type="button">Bills <span class="badge bg-secondary"><?= $n ?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tProducts" type="button">Product-wise <span class="badge bg-secondary"><?= count($topProducts) ?></span></button></li>
</ul>
<div class="card border-top-0 rounded-0 rounded-bottom"><div class="tab-content">
  <div class="tab-pane fade show active" id="tBills"><div class="table-responsive" style="max-height:620px">
    <table class="table table-sm table-hover mb-0" data-export="Sales bills">
      <thead><tr><th>Bill No.</th><th>Date</th><th>Customer</th><th>Type</th><th>Mode</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Due</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
      <tbody>
      <?php foreach ($bills as $b): $due = max(0, (float) $b['total'] - (float) $b['paid']); ?>
        <tr><td class="text-nowrap fw-semibold"><?= e($b['invoice_no']) ?></td>
          <td class="text-nowrap" data-sort="<?= e($b['invoice_date']) ?>"><?= date_ago($b['invoice_date']) ?></td>
          <td><?= $b['customer_id'] ? '<a href="' . url('admin/customers/view.php?id=' . $b['customer_id']) . '">' . e($b['customer_name']) . '</a>' : e($b['customer_name']) ?></td>
          <td><?= $b['invoice_type'] === 'gst' ? 'GST' : 'Cash' ?></td><td><?= e($b['payment_mode']) ?></td>
          <td class="num"><?= money($b['taxable_value']) ?></td><td class="num"><?= money($b['gst']) ?></td><td class="num fw-semibold"><?= money($b['total']) ?></td>
          <td class="num"><?= money($b['paid']) ?></td><td class="num <?= $due > 0.5 ? 'text-danger' : '' ?>"><?= money($due) ?></td>
          <td><span class="badge badge-soft-<?= ['paid' => 'success', 'partial' => 'warning', 'unpaid' => 'danger'][$b['status']] ?? 'secondary' ?>"><?= e($b['status']) ?></span></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/invoices/view.php?id=' . $b['id']) ?>" title="Open bill"><i class="bi bi-eye"></i></a></td></tr>
      <?php endforeach; ?>
      <?php if (!$bills): ?><tr class="rk-empty"><td colspan="12" class="text-center text-muted py-4">No bills for these filters</td></tr><?php endif; ?>
      </tbody>
      <?php if ($bills): ?><tfoot><tr class="fw-bold"><td colspan="5">Total · <?= $n ?> bills</td><td class="num"><?= money($taxable) ?></td><td class="num"><?= money($gst) ?></td>
        <td class="num"><?= money($total) ?></td><td class="num"><?= money($paid) ?></td><td class="num"><?= money(max(0, $total - $paid)) ?></td><td></td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
  <div class="tab-pane fade" id="tProducts"><div class="table-responsive" style="max-height:620px">
    <table class="table table-sm table-hover mb-0" data-export="Product-wise sales">
      <thead><tr><th><?= biz('code') ?></th><th>Product</th><th>Category</th><th class="num">Bills</th><th class="num">Qty</th><th class="num">Taxable</th><th class="num">Sales</th>
        <?php if ($seeCost): ?><th class="num">Cost</th><th class="num">Profit</th><th class="num">Margin %</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($topProducts as $p): $pf = (float) $p['taxable'] - (float) $p['cost']; ?>
        <tr><td class="text-nowrap small"><?= e($p['pn']) ?></td><td><?= e($p['d']) ?></td><td><?= e($p['cat'] ?? '') ?></td><td class="num"><?= (int) $p['bills'] ?></td>
          <td class="num"><?= qty_fmt($p['qty']) ?></td><td class="num"><?= money($p['taxable']) ?></td><td class="num fw-semibold"><?= money($p['amt']) ?></td>
          <?php if ($seeCost): ?><td class="num"><?= money($p['cost']) ?></td><td class="num <?= $pf < 0 ? 'text-danger' : 'text-success' ?>"><?= money($pf) ?></td>
          <td class="num"><?= (float) $p['taxable'] > 0 ? number_format($pf / (float) $p['taxable'] * 100, 1) : '—' ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      <?php if (!$topProducts): ?><tr class="rk-empty"><td colspan="<?= $seeCost ? 10 : 7 ?>" class="text-center text-muted py-4">No products sold</td></tr><?php endif; ?>
      </tbody>
      <?php if ($topProducts): $pt = fn($k) => array_sum(array_map(fn($r) => (float) $r[$k], $topProducts)); ?>
      <tfoot><tr class="fw-bold"><td colspan="4">Total</td><td class="num"><?= qty_fmt($pt('qty')) ?></td><td class="num"><?= money($pt('taxable')) ?></td><td class="num"><?= money($pt('amt')) ?></td>
        <?php if ($seeCost): ?><td class="num"><?= money($pt('cost')) ?></td><td class="num"><?= money($pt('taxable') - $pt('cost')) ?></td><td></td><?php endif; ?></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
</div></div>
<?php
$top10 = array_slice($topProducts, 0, 10);
$FOOT_JS = rk_scripts() . '<script>
const B = ' . rk_json(array_values($buckets)) . ';
rkChart("chTrend", "Sales trend", { chart: { type: "line", height: 330 }, stroke: { width: [0, 3], curve: "straight" }, markers: { size: [0, 4] },
  series: [{ name: "Sales", type: "column", data: ' . rk_json(rk_series($buckets, $trendRows, ['sales' => 'Sales'])[0]['data']) . ' },
           { name: "Collected", type: "line", data: ' . rk_json(rk_series($buckets, $trendRows, ['paid' => 'Collected'])[0]['data']) . ' }],
  xaxis: { categories: B, labels: { rotate: -45, hideOverlappingLabels: true } }, plotOptions: { bar: { columnWidth: "60%", borderRadius: 3 } } });
rkChart("chModes", "Sales by payment mode", { chart: { type: "donut", height: 330 }, valueLabel: "Sales",
  series: ' . rk_json(array_map(fn($m) => round((float) $m['v'], 2), $modes)) . ', labels: ' . rk_json(array_column($modes, 'm')) . ' });
rkChart("chProducts", "Top 10 products", { chart: { type: "bar", height: 360 }, plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
  series: [{ name: "Sales", data: ' . rk_json(array_map(fn($p) => round((float) $p['amt'], 2), $top10)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($p) => mb_strimwidth($p['d'], 0, 34, '…'), $top10)) . ', labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN") } },
  yaxis: { labels: { formatter: v => v, maxWidth: 220 } } });
rkChart("chCustomers", "Top 10 customers", { chart: { type: "bar", height: 360 }, colors: ["#0ea5e9"], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
  series: [{ name: "Sales", data: ' . rk_json(array_map(fn($c) => round((float) $c['v'], 2), $topCustomers)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($c) => mb_strimwidth((string) $c['c'], 0, 24, '…'), $topCustomers)) . ', labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN") } },
  yaxis: { labels: { formatter: v => v, maxWidth: 200 } } });
rkChart("chCats", "Sales by category", { chart: { type: "donut", height: 340 }, valueLabel: "Sales",
  series: ' . rk_json(array_map(fn($c) => round((float) $c['v'], 2), $categories)) . ', labels: ' . rk_json(array_column($categories, 'c')) . ' });
rkChart("chHours", "Sales by hour of the day", { chart: { type: "bar", height: 340 }, colors: ["#f59e0b"], plotOptions: { bar: { borderRadius: 3, columnWidth: "70%" } },
  series: [{ name: "Sales", data: ' . rk_json(array_map(fn($h) => round((float) ($hourMap[$h] ?? 0), 2), $hourRange)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($h) => date('g A', mktime($h, 0, 0)), $hourRange)) . ' } });
</script>';
require_once __DIR__ . '/../../includes/footer.php';
