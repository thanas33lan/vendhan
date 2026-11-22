<?php
// Expenses report: expenses of a period with filters (category, payment mode, paid to / note), trend, categories,
// modes, top payees, expenses against gross sales, and the expense list + category summary.
$PAGE_TITLE = 'Expenses Report';
$NAV = 'rep_exp';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/report_kit.php';

$R = date_range('month');
$by = rk_group($R);
$F = [$R['sql_from'], $R['sql_to']];

$W = ['x.spent_on BETWEEN ? AND ?'];
$P = $F;
if (($cat = (string) get('category')) !== '') { $W[] = 'x.category = ?'; $P[] = $cat; }
if (($mode = (string) get('mode')) !== '') { $W[] = 'x.mode = ?'; $P[] = $mode; }
if (($q = trim((string) get('q'))) !== '') { $W[] = '(x.paid_to LIKE ? OR x.note LIKE ?)'; array_push($P, "%$q%", "%$q%"); }
$WHERE = implode(' AND ', $W);

$rows = all("SELECT x.* FROM expenses x WHERE $WHERE ORDER BY x.spent_on DESC, x.id DESC", $P);
$total = round(array_sum(array_map(fn($r) => (float) $r['amount'], $rows)), 2);
$n = count($rows);
$byCat = all("SELECT x.category c, SUM(x.amount) v, COUNT(*) n, MAX(x.spent_on) last FROM expenses x WHERE $WHERE GROUP BY x.category ORDER BY v DESC", $P);
$byMode = all("SELECT COALESCE(NULLIF(x.mode, ''), 'Cash') m, SUM(x.amount) v FROM expenses x WHERE $WHERE GROUP BY m ORDER BY v DESC", $P);
$payees = all("SELECT COALESCE(NULLIF(TRIM(x.paid_to), ''), '(not given)') p, SUM(x.amount) v FROM expenses x WHERE $WHERE GROUP BY p ORDER BY v DESC LIMIT 10", $P);
$buckets = rk_buckets($R, $by, (string) scalar("SELECT MIN(x.spent_on) FROM expenses x WHERE $WHERE", $P));
$trend = all("SELECT " . rk_bucket_sql('x.spent_on', $by) . " b, SUM(x.amount) v FROM expenses x WHERE $WHERE GROUP BY b", $P);
$sales = all("SELECT " . rk_bucket_sql('invoice_date', $by) . " b, SUM(total) v FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ? GROUP BY b", $F);
$salesTotal = (float) scalar("SELECT COALESCE(SUM(total), 0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $F);
$days = max(1, count(rk_buckets($R, 'day', $rows ? end($rows)['spent_on'] : '')));
// stacked trend: the 5 biggest categories, the rest as "Other"
$topCats = array_slice(array_column($byCat, 'c'), 0, 5);
$stackRows = all("SELECT " . rk_bucket_sql('x.spent_on', $by) . " b, x.category c, SUM(x.amount) v FROM expenses x WHERE $WHERE GROUP BY b, c", $P);
$stack = [];
foreach ($stackRows as $r) {
    $k = in_array($r['c'], $topCats, true) ? $r['c'] : 'Other';
    $stack[$k][$r['b']] = ($stack[$k][$r['b']] ?? 0) + (float) $r['v'];
}
$stackSeries = [];
foreach (array_merge($topCats, isset($stack['Other']) ? ['Other'] : []) as $c) {
    $stackSeries[] = ['name' => $c, 'data' => array_map(fn($b) => round($stack[$c][$b] ?? 0, 2), array_keys($buckets))];
}

$cats = array_column(all("SELECT DISTINCT category c FROM expenses UNION SELECT name FROM expense_categories ORDER BY c"), 'c', 'c');
$modes = array_column(all("SELECT DISTINCT mode m FROM expenses WHERE mode <> '' ORDER BY m"), 'm', 'm');
rk_head('Expenses Report', 'bi-wallet2', 'Where the money went', $R);
rk_filters($R,
    rk_select('category', 'Category', $cats, 'All categories', true, '190px')
    . rk_select('mode', 'Payment mode', $modes, 'All', false, '140px')
    . rk_text('q', 'Paid to / note', 'search')
    . rk_by_field($by),
    url('admin/reports/expenses.php'));

rk_kpis([
    ['Expenses', inr($total), $n . ' entr' . ($n === 1 ? 'y' : 'ies')],
    ['Per day', inr($total / $days), 'over ' . $days . ' day' . ($days === 1 ? '' : 's')],
    ['Biggest category', $byCat ? e($byCat[0]['c']) : '—', $byCat ? inr($byCat[0]['v']) . ($total > 0 ? ' · ' . round($byCat[0]['v'] / $total * 100) . '%' : '') : ''],
    ['Against sales', $salesTotal > 0 ? round($total / $salesTotal * 100, 1) . '%' : '—', 'of ' . inr($salesTotal) . ' sales'],
]);
?>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><?= rk_chart('chStack', 'Expenses by category over time', 'by ' . $by) ?></div>
  <div class="col-xl-4"><?= rk_chart('chCats', 'Expenses by category') ?></div>
  <div class="col-xl-6"><?= rk_chart('chVs', 'Expenses vs sales', 'by ' . $by) ?></div>
  <div class="col-xl-3 col-md-6"><?= rk_chart('chModes', 'By payment mode') ?></div>
  <div class="col-xl-3 col-md-6"><?= rk_chart('chPayees', 'Top paid to') ?></div>
</div>

<ul class="nav nav-tabs" role="tablist">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tList" type="button">Expenses <span class="badge bg-secondary"><?= $n ?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tCat" type="button">Category-wise <span class="badge bg-secondary"><?= count($byCat) ?></span></button></li>
</ul>
<div class="card border-top-0 rounded-0 rounded-bottom"><div class="tab-content">
  <div class="tab-pane fade show active" id="tList"><div class="table-responsive" style="max-height:620px">
    <table class="table table-sm table-hover mb-0" data-export="Expenses">
      <thead><tr><th>Date</th><th>Category</th><th>Paid To</th><th>Mode</th><th>Note</th><th class="num">Amount</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr><td class="text-nowrap" data-sort="<?= e($r['spent_on']) ?>"><?= date('d-M-Y', strtotime($r['spent_on'])) ?></td><td><?= e($r['category']) ?></td>
          <td><?= e($r['paid_to']) ?></td><td><?= e($r['mode']) ?></td><td class="small"><?= e($r['note']) ?></td><td class="num fw-semibold"><?= money($r['amount']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr class="rk-empty"><td colspan="6" class="text-center text-muted py-4">No expenses for these filters</td></tr><?php endif; ?>
      </tbody>
      <?php if ($rows): ?><tfoot><tr class="fw-bold"><td colspan="5">Total · <?= $n ?> entries</td><td class="num"><?= money($total) ?></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
  <div class="tab-pane fade" id="tCat"><div class="table-responsive">
    <table class="table table-sm table-hover mb-0" data-export="Expenses by category">
      <thead><tr><th>Category</th><th class="num">Entries</th><th class="num">Amount</th><th class="num">Share %</th><th>Last spent</th></tr></thead>
      <tbody>
      <?php foreach ($byCat as $c): ?>
        <tr><td><?= e($c['c']) ?></td><td class="num"><?= (int) $c['n'] ?></td><td class="num fw-semibold"><?= money($c['v']) ?></td>
          <td class="num"><?= $total > 0 ? number_format($c['v'] / $total * 100, 1) : '0' ?></td><td class="text-nowrap" data-sort="<?= e($c['last']) ?>"><?= date('d-M-Y', strtotime($c['last'])) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$byCat): ?><tr class="rk-empty"><td colspan="5" class="text-center text-muted py-4">No expenses</td></tr><?php endif; ?>
      </tbody>
      <?php if ($byCat): ?><tfoot><tr class="fw-bold"><td>Total</td><td class="num"><?= $n ?></td><td class="num"><?= money($total) ?></td><td class="num">100</td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>
</div></div>
<?php
$cats8 = count($byCat) > 8 ? array_merge(array_slice($byCat, 0, 7), [['c' => 'Others', 'v' => array_sum(array_column(array_slice($byCat, 7), 'v'))]]) : $byCat;
$FOOT_JS = rk_scripts() . '<script>
const EB = ' . rk_json(array_values($buckets)) . ';
rkChart("chStack", "Expenses by category over time", { chart: { type: "bar", height: 340, stacked: true }, plotOptions: { bar: { columnWidth: "60%", borderRadius: 2 } },
  series: ' . rk_json($stackSeries) . ', xaxis: { categories: EB, labels: { rotate: -45, hideOverlappingLabels: true } } });
rkChart("chCats", "Expenses by category", { chart: { type: "donut", height: 340 }, valueLabel: "Amount",
  series: ' . rk_json(array_map(fn($c) => round((float) $c['v'], 2), $cats8)) . ', labels: ' . rk_json(array_column($cats8, 'c')) . ' });
rkChart("chVs", "Expenses vs sales", { chart: { type: "line", height: 320 }, colors: ["#ef4444", "#22c55e"], stroke: { width: [3, 3], curve: "straight" }, markers: { size: 3 },
  series: [{ name: "Expenses", data: ' . rk_json(rk_series($buckets, $trend, ['v' => 'Expenses'])[0]['data']) . ' },
           { name: "Sales", data: ' . rk_json(rk_series($buckets, $sales, ['v' => 'Sales'])[0]['data']) . ' }],
  xaxis: { categories: EB, labels: { rotate: -45, hideOverlappingLabels: true } } });
rkChart("chModes", "By payment mode", { chart: { type: "donut", height: 320 }, valueLabel: "Amount",
  series: ' . rk_json(array_map(fn($m) => round((float) $m['v'], 2), $byMode)) . ', labels: ' . rk_json(array_column($byMode, 'm')) . ' });
rkChart("chPayees", "Top paid to", { chart: { type: "bar", height: 320 }, colors: ["#a855f7"], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "65%" } },
  series: [{ name: "Amount", data: ' . rk_json(array_map(fn($p) => round((float) $p['v'], 2), $payees)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($p) => mb_strimwidth((string) $p['p'], 0, 20, '…'), $payees)) . ', labels: { formatter: v => "₹" + short(v) } },
  yaxis: { labels: { formatter: v => v, maxWidth: 140 } } });
function short(n) { return n >= 1e5 ? (n / 1e5).toFixed(1) + "L" : n >= 1e3 ? (n / 1e3).toFixed(1) + "k" : Math.round(n); }
</script>';
require_once __DIR__ . '/../../includes/footer.php';
