<?php
// Purchase report: supplier bills of a period with filters (supplier, bill no., paid / due, category), purchase trend
// next to sales, top suppliers, categories bought, GST rates (input tax), and bill-wise + supplier-wise tables.
$PAGE_TITLE = 'Purchase Report';
$NAV = 'rep_purch';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/report_kit.php';

$R = date_range('month');
$by = rk_group($R);
$F = [$R['sql_from'], $R['sql_to']];

$W = ['p.bill_date BETWEEN ? AND ?'];
$P = $F;
if ($sid = (int) get('supplier')) { $W[] = 'p.supplier_id = ?'; $P[] = $sid; }
if (($q = trim((string) get('q'))) !== '') { $W[] = '(p.bill_no LIKE ? OR s.name LIKE ? OR p.notes LIKE ?)'; array_push($P, "%$q%", "%$q%", "%$q%"); }
$RET = '(SELECT COALESCE(SUM(r.total), 0) FROM purchase_returns r WHERE r.purchase_id = p.id)';
if (get('status') === 'due') $W[] = "p.total - p.paid_amount - $RET > 0.5";
if (get('status') === 'paid') $W[] = "p.total - p.paid_amount - $RET <= 0.5";
if (($cat = (string) get('category')) !== '') { $W[] = 'EXISTS (SELECT 1 FROM purchase_items pi JOIN items it ON it.id = pi.item_id WHERE pi.purchase_id = p.id AND it.category = ?)'; $P[] = $cat; }
$WHERE = implode(' AND ', $W);
$FROM = 'purchases p JOIN suppliers s ON s.id = p.supplier_id';

$bills = all("SELECT p.id, p.bill_no, p.bill_date, p.supplier_id, s.name supplier, p.subtotal, p.gst_amount, p.other_charges, p.total, p.paid_amount,
                     $RET returned, (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) line_count
              FROM $FROM WHERE $WHERE ORDER BY p.bill_date DESC, p.id DESC", $P);
$sum = fn($k) => round(array_sum(array_map(fn($r) => (float) $r[$k], $bills)), 2);
$total = $sum('total'); $gst = $sum('gst_amount'); $paidB = $sum('paid_amount'); $retB = $sum('returned');
$dueB = round(array_sum(array_map(fn($r) => max(0, (float) $r['total'] - (float) $r['paid_amount'] - (float) $r['returned']), $bills)), 2);
$n = count($bills);
$returnsInPeriod = (float) scalar("SELECT COALESCE(SUM(total), 0) FROM purchase_returns WHERE return_date BETWEEN ? AND ?" . ($sid ? ' AND supplier_id = ' . $sid : ''), $F);

// trend: purchases next to sales (same buckets)
$buckets = rk_buckets($R, $by, (string) scalar("SELECT MIN(p.bill_date) FROM $FROM WHERE $WHERE", $P));
$trendP = all("SELECT " . rk_bucket_sql('p.bill_date', $by) . " b, SUM(p.total) v FROM $FROM WHERE $WHERE GROUP BY b", $P);
$trendS = all("SELECT " . rk_bucket_sql('invoice_date', $by) . " b, SUM(total) v FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? GROUP BY b", $F);
$topSup = all("SELECT s.name n, SUM(p.total) v FROM $FROM WHERE $WHERE GROUP BY p.supplier_id, s.name ORDER BY v DESC LIMIT 10", $P);
$cats = all("SELECT COALESCE(NULLIF(it.category, ''), 'Other') c, SUM(pi.amount) v FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
             JOIN suppliers s ON s.id = p.supplier_id LEFT JOIN items it ON it.id = pi.item_id WHERE $WHERE GROUP BY c ORDER BY v DESC", $P);
if (count($cats) > 8) { $rest = array_slice($cats, 7); $cats = array_merge(array_slice($cats, 0, 7), [['c' => 'Others (' . count($rest) . ')', 'v' => array_sum(array_column($rest, 'v'))]]); }
$rates = all("SELECT pi.gst_rate r, SUM(pi.amount) taxable, SUM(pi.amount * pi.gst_rate / 100) tax FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
              JOIN suppliers s ON s.id = p.supplier_id WHERE $WHERE GROUP BY pi.gst_rate ORDER BY pi.gst_rate", $P);

// supplier-wise (suppliers with bills in the filtered set) + their balance now (same sum as the supplier ledger)
$supRows = all("SELECT s.id, s.name, s.phone, COUNT(p.id) bills, SUM(p.total) purchased, SUM(p.paid_amount) paid, SUM($RET) returned,
       s.opening_balance + (SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = s.id) - (SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = s.id)
       - (SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE supplier_id = s.id) - (SELECT COALESCE(SUM(total),0) FROM supplier_goods WHERE supplier_id = s.id) balance
  FROM $FROM WHERE $WHERE GROUP BY s.id, s.name, s.phone, s.opening_balance ORDER BY purchased DESC", $P);

$suppliers = array_column(all("SELECT id, name FROM suppliers WHERE active = 1 ORDER BY name"), 'name', 'id');
$catList = array_column(all("SELECT DISTINCT category c FROM items WHERE category IS NOT NULL AND category <> '' ORDER BY category"), 'c', 'c');
rk_head('Purchase Report', 'bi-cart-check', 'Supplier bills, categories, input GST and dues', $R);
rk_filters($R,
    rk_select('supplier', 'Supplier', $suppliers, 'All suppliers', true, '220px')
    . rk_text('q', 'Bill no. / supplier', 'search')
    . rk_select('status', 'Status', ['due' => 'With due', 'paid' => 'Fully paid'], 'All', false, '130px')
    . rk_select('category', 'Category', $catList, 'All', true, '170px')
    . rk_by_field($by),
    url('admin/reports/purchases.php'));

rk_kpis([
    ['Purchases', inr($total), $n . ' bill' . ($n === 1 ? '' : 's')],
    ['Input GST', inr($gst), 'taxable ' . inr($sum('subtotal'))],
    ['Paid on these bills', inr($paidB), $total > 0 ? round($paidB / $total * 100) . '% paid' : '', 'text-success'],
    ['Due on these bills', inr($dueB), 'after returns', $dueB > 0.5 ? 'text-danger' : ''],
    ['Returns in period', inr($returnsInPeriod), 'goods sent back'],
]);
?>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><?= rk_chart('chTrend', 'Purchases vs sales', 'by ' . $by) ?></div>
  <div class="col-xl-4"><?= rk_chart('chCats', 'Purchases by category') ?></div>
  <div class="col-xl-7"><?= rk_chart('chSup', 'Top 10 suppliers') ?></div>
  <div class="col-xl-5"><?= rk_chart('chRates', 'Input GST by rate') ?></div>
</div>

<ul class="nav nav-tabs" role="tablist">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tBills" type="button">Purchase bills <span class="badge bg-secondary"><?= $n ?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tSup" type="button">Supplier-wise <span class="badge bg-secondary"><?= count($supRows) ?></span></button></li>
</ul>
<div class="card border-top-0 rounded-0 rounded-bottom"><div class="tab-content">
  <div class="tab-pane fade show active" id="tBills"><div class="table-responsive" style="max-height:620px">
    <table class="table table-sm table-hover mb-0" data-export="Purchase bills">
      <thead><tr><th>Bill No.</th><th>Date</th><th>Supplier</th><th class="num">Lines</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Other</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Returned</th><th class="num">Due</th><th class="no-sort text-nowrap">Action</th></tr></thead>
      <tbody>
      <?php foreach ($bills as $b): $due = max(0, (float) $b['total'] - (float) $b['paid_amount'] - (float) $b['returned']); ?>
        <tr><td class="text-nowrap fw-semibold"><?= e($b['bill_no'] ?: '—') ?></td><td class="text-nowrap" data-sort="<?= e($b['bill_date']) ?>"><?= date('d-M-Y', strtotime($b['bill_date'])) ?></td>
          <td><a href="<?= url('admin/suppliers/view.php?id=' . $b['supplier_id']) ?>"><?= e($b['supplier']) ?></a></td><td class="num"><?= (int) $b['line_count'] ?></td>
          <td class="num"><?= money($b['subtotal']) ?></td><td class="num"><?= money($b['gst_amount']) ?></td><td class="num"><?= money($b['other_charges']) ?></td>
          <td class="num fw-semibold"><?= money($b['total']) ?></td><td class="num"><?= money($b['paid_amount']) ?></td><td class="num"><?= money($b['returned']) ?></td>
          <td class="num <?= $due > 0.5 ? 'text-danger' : '' ?>"><?= money($due) ?></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/purchases/view.php?id=' . $b['id']) ?>" title="Open purchase"><i class="bi bi-eye"></i></a></td></tr>
      <?php endforeach; ?>
      <?php if (!$bills): ?><tr class="rk-empty"><td colspan="12" class="text-center text-muted py-4">No purchases for these filters</td></tr><?php endif; ?>
      </tbody>
      <?php if ($bills): ?><tfoot><tr class="fw-bold"><td colspan="4">Total · <?= $n ?> bills</td><td class="num"><?= money($sum('subtotal')) ?></td><td class="num"><?= money($gst) ?></td>
        <td class="num"><?= money($sum('other_charges')) ?></td><td class="num"><?= money($total) ?></td><td class="num"><?= money($paidB) ?></td><td class="num"><?= money($retB) ?></td><td class="num"><?= money($dueB) ?></td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
  <div class="tab-pane fade" id="tSup"><div class="table-responsive" style="max-height:620px">
    <table class="table table-sm table-hover mb-0" data-export="Supplier-wise purchases">
      <thead><tr><th>Supplier</th><th>Phone</th><th class="num">Bills</th><th class="num">Purchased</th><th class="num">Paid</th><th class="num">Returned</th><th class="num">Balance now</th><th class="no-sort text-nowrap">Action</th></tr></thead>
      <tbody>
      <?php foreach ($supRows as $s): ?>
        <tr><td><?= e($s['name']) ?></td><td class="small text-nowrap"><?= e($s['phone']) ?></td><td class="num"><?= (int) $s['bills'] ?></td><td class="num fw-semibold"><?= money($s['purchased']) ?></td>
          <td class="num"><?= money($s['paid']) ?></td><td class="num"><?= money($s['returned']) ?></td>
          <td class="num <?= (float) $s['balance'] > 0.5 ? 'text-danger' : '' ?>"><?= money($s['balance']) ?></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/suppliers/view.php?id=' . $s['id']) ?>">Ledger</a></td></tr>
      <?php endforeach; ?>
      <?php if (!$supRows): ?><tr class="rk-empty"><td colspan="8" class="text-center text-muted py-4">No suppliers for these filters</td></tr><?php endif; ?>
      </tbody>
      <?php if ($supRows): $st = fn($k) => array_sum(array_map(fn($r) => (float) $r[$k], $supRows)); ?>
      <tfoot><tr class="fw-bold"><td colspan="2">Total</td><td class="num"><?= (int) $st('bills') ?></td><td class="num"><?= money($st('purchased')) ?></td><td class="num"><?= money($st('paid')) ?></td>
        <td class="num"><?= money($st('returned')) ?></td><td class="num"><?= money($st('balance')) ?></td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
</div></div>
<?php
$FOOT_JS = rk_scripts() . '<script>
rkChart("chTrend", "Purchases vs sales", { chart: { type: "bar", height: 340 }, colors: ["#0ea5e9", getComputedStyle(document.documentElement).getPropertyValue("--brand").trim() || "#3a57e8"],
  plotOptions: { bar: { columnWidth: "65%", borderRadius: 3 } },
  series: [{ name: "Purchases", data: ' . rk_json(rk_series($buckets, $trendP, ['v' => 'Purchases'])[0]['data']) . ' },
           { name: "Sales", data: ' . rk_json(rk_series($buckets, $trendS, ['v' => 'Sales'])[0]['data']) . ' }],
  xaxis: { categories: ' . rk_json(array_values($buckets)) . ', labels: { rotate: -45, hideOverlappingLabels: true } } });
rkChart("chCats", "Purchases by category", { chart: { type: "donut", height: 340 }, valueLabel: "Purchased",
  series: ' . rk_json(array_map(fn($c) => round((float) $c['v'], 2), $cats)) . ', labels: ' . rk_json(array_column($cats, 'c')) . ' });
rkChart("chSup", "Top 10 suppliers", { chart: { type: "bar", height: 360 }, colors: ["#14b8a6"], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
  series: [{ name: "Purchased", data: ' . rk_json(array_map(fn($s) => round((float) $s['v'], 2), $topSup)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($s) => mb_strimwidth((string) $s['n'], 0, 26, '…'), $topSup)) . ', labels: { formatter: v => "₹" + Number(v).toLocaleString("en-IN") } },
  yaxis: { labels: { formatter: v => v, maxWidth: 210 } } });
rkChart("chRates", "Input GST by rate", { chart: { type: "bar", height: 360 }, plotOptions: { bar: { columnWidth: "55%", borderRadius: 3 } },
  series: [{ name: "Taxable", data: ' . rk_json(array_map(fn($r) => round((float) $r['taxable'], 2), $rates)) . ' },
           { name: "GST", data: ' . rk_json(array_map(fn($r) => round((float) $r['tax'], 2), $rates)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($r) => rtrim(rtrim(number_format((float) $r['r'], 2), '0'), '.') . '%', $rates)) . ' } });
</script>';
require_once __DIR__ . '/../../includes/footer.php';
