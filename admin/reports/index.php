<?php
$PAGE_TITLE = 'Business Summary';
$NAV = 'reports';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/report_kit.php';

$R = date_range('7d');
$P = ['f' => $R['sql_from'], 't' => $R['sql_to']];

// Daily sale
$daily = all("SELECT invoice_date d, COUNT(*) bills, SUM(total) total, SUM(taxable_value) taxable,
              SUM(cgst+sgst+igst) gst, SUM(paid_amount) paid
              FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN :f AND :t GROUP BY invoice_date ORDER BY invoice_date DESC", $P);
$saleTotal = array_sum(array_column($daily, 'total'));

// Collections (payments table + invoice paid)
$collected = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE account_only = 0 AND amount > 0 AND paid_on BETWEEN :f AND :t", $P)
           + (float) scalar("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN :f AND :t", $P);

// GST summary by rate
$gstByRate = all("SELECT ii.gst_rate, SUM(ii.taxable_amount) taxable, SUM(ii.cgst) cgst, SUM(ii.sgst) sgst, SUM(ii.igst) igst
                  FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                  WHERE i.invoice_type = 'gst' AND i.invoice_date BETWEEN :f AND :t
                  GROUP BY ii.gst_rate ORDER BY ii.gst_rate DESC", $P);

// Payment mode split
$modes = all("SELECT payment_mode m, SUM(paid_amount) amt FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN :f AND :t GROUP BY payment_mode", $P);

// Profit (approx): taxable amount billed - cost * qty (cash bills: cost with GST, unit_cost_sql())
$profitRows = all("SELECT ii.description, SUM(ii.qty) qty, SUM(ii.taxable_amount) revenue,
                   SUM(ii.qty * " . unit_cost_sql() . ") cost
                   FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                   LEFT JOIN items it ON it.id = ii.item_id
                   WHERE i.account_only = 0 AND i.invoice_date BETWEEN :f AND :t
                   GROUP BY ii.description ORDER BY (SUM(ii.taxable_amount) - SUM(ii.qty * " . unit_cost_sql() . ")) DESC", $P);
$revenue = array_sum(array_column($profitRows, 'revenue'));
$cost    = array_sum(array_column($profitRows, 'cost'));
require_once APP_ROOT . '/includes/credit_notes.php';
if (credit_notes_ready()) {   // sales returns: their value comes off the sales, the goods put back come off the cost
    $revenue -= (float) scalar("SELECT COALESCE(SUM(taxable_value),0) FROM credit_notes WHERE note_date BETWEEN :f AND :t", $P);
    $cost    -= (float) scalar("SELECT COALESCE(SUM(ci.qty * " . unit_cost_sql('ci') . "),0) FROM credit_note_items ci JOIN credit_notes cn ON cn.id = ci.credit_note_id
                                LEFT JOIN items it ON it.id = ci.item_id WHERE cn.restock = 1 AND cn.note_date BETWEEN :f AND :t", $P);
}
$grossProfit = $revenue - $cost;

$expenses = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_on BETWEEN :f AND :t", $P);
$purchases = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE bill_date BETWEEN :f AND :t", $P);
$netProfit = $grossProfit - $expenses;
?>
<div class="d-flex justify-content-between align-items-center mb-3 d-print-none">
  <div><h4 class="mb-0">Business Summary</h4><div class="small text-muted">Profit &amp; loss, daily sale, GST and collections</div></div>
  <div><?php if (can('reports.pnl')): ?><a class="btn btn-outline-primary" href="<?= url('admin/reports/pnl.php') ?>"><i class="bi bi-clipboard2-data"></i> Profit &amp; Loss statement</a><?php endif; ?>
  <?php if (can('reports.gst')): ?><a class="btn btn-outline-primary" href="<?= url('admin/reports/gst_month.php') ?>"><i class="bi bi-file-earmark-spreadsheet"></i> GST Monthly (for accountant)</a><?php endif; ?>
  <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button></div>
</div>

<div class="d-none d-print-block mb-3">
  <?php if ($lt = logo_tag('max-height:52px;max-width:200px;object-fit:contain')): ?><div class="mb-1"><?= $lt ?></div><?php endif; ?>
  <div style="font-size:1.3rem;font-weight:700"><?= e(company_name()) ?></div>
  <div class="small"><?= e(setting('company_address', '')) ?><?= setting('company_phone') ? ' · Ph: ' . e(setting('company_phone')) : '' ?><?= setting('company_gstin') ? ' · GSTIN: ' . e(setting('company_gstin')) : '' ?></div>
  <div class="small">Business Report &nbsp;·&nbsp; <?= e($R['label']) ?></div>
  <hr>
</div>
<div class="card mb-3 d-print-none"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col-12"><?= date_range_chips($R) ?></div>
</form></div></div>

<p class="text-muted">Period: <strong><?= e($R['label']) ?></strong></p>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Total Sale</div><div class="stat-value"><?= inr($saleTotal) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Collected</div><div class="stat-value text-success"><?= inr($collected) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Gross Profit</div><div class="stat-value"><?= inr($grossProfit) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Net (after expenses)</div><div class="stat-value <?= $netProfit < 0 ? 'text-danger' : 'text-success' ?>"><?= inr($netProfit) ?></div></div></div></div>
</div>

<script>window.RK_META = <?= rk_json(['company' => company_name(), 'period' => $R['label'], 'report' => 'Business Summary']) ?>;</script>
<?php if (!can('reports.export')): ?><style>.rk-dl { display: none !important; }</style><?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-xl-8"><?= rk_chart('chDaily', 'Daily sale', 'sales and amount collected at billing') ?></div>
  <div class="col-xl-4"><?= rk_chart('chPL', 'Profit & loss') ?></div>
  <div class="col-xl-6"><?= rk_chart('chModes', 'Collection by mode') ?></div>
  <div class="col-xl-6"><?= rk_chart('chGst', 'GST output by rate') ?></div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card mb-3"><div class="card-header">Daily Sale</div><div class="table-responsive">
      <table class="table table-sm mb-0" data-export="Daily sale"><thead><tr><th>Date</th><th class="num">Bills</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th class="num">Collected</th></tr></thead>
      <tbody>
      <?php foreach ($daily as $d): ?>
        <tr><td><?= date('d-M-Y', strtotime($d['d'])) ?></td><td class="num"><?= $d['bills'] ?></td>
        <td class="num"><?= money($d['taxable']) ?></td><td class="num"><?= money($d['gst']) ?></td>
        <td class="num fw-semibold"><?= money($d['total']) ?></td><td class="num"><?= money($d['paid']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$daily): ?><tr><td colspan="6" class="text-center text-muted py-3">No sales</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td>Total</td><td class="num"><?= array_sum(array_column($daily, 'bills')) ?></td>
        <td class="num"><?= money(array_sum(array_column($daily, 'taxable'))) ?></td>
        <td class="num"><?= money(array_sum(array_column($daily, 'gst'))) ?></td>
        <td class="num"><?= money($saleTotal) ?></td>
        <td class="num"><?= money(array_sum(array_column($daily, 'paid'))) ?></td></tr></tfoot>
      </table>
    </div></div>

    <div class="card"><div class="card-header">Item-wise Profit (approx.)</div><div class="table-responsive" style="max-height:420px;overflow:auto">
      <table class="table table-sm mb-0" data-export="Item-wise profit"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Revenue</th><th class="num">Cost</th><th class="num">Profit</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($profitRows, 0, 100) as $r): $pf = $r['revenue'] - $r['cost']; ?>
        <tr><td><?= e($r['description']) ?></td><td class="num"><?= rtrim(rtrim($r['qty'], '0'), '.') ?></td>
        <td class="num"><?= money($r['revenue']) ?></td><td class="num"><?= money($r['cost']) ?></td>
        <td class="num <?= $pf < 0 ? 'text-danger' : 'text-success' ?>"><?= money($pf) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td colspan="2">Total</td><td class="num"><?= money($revenue) ?></td><td class="num"><?= money($cost) ?></td><td class="num"><?= money($grossProfit) ?></td></tr></tfoot>
      </table>
    </div></div>
  </div>

  <div class="col-lg-5">
    <div class="card mb-3"><div class="card-header">GST Output Summary</div>
      <table class="table table-sm mb-0" data-export="GST output summary"><thead><tr><th>Rate</th><th class="num">Taxable</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">IGST</th></tr></thead>
      <tbody>
      <?php foreach ($gstByRate as $g): ?>
        <tr><td><?= rtrim(rtrim($g['gst_rate'], '0'), '.') ?>%</td><td class="num"><?= money($g['taxable']) ?></td>
        <td class="num"><?= money($g['cgst']) ?></td><td class="num"><?= money($g['sgst']) ?></td><td class="num"><?= money($g['igst']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$gstByRate): ?><tr><td colspan="5" class="text-center text-muted py-3">No GST bills</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr class="fw-bold"><td>Total</td>
        <td class="num"><?= money(array_sum(array_column($gstByRate, 'taxable'))) ?></td>
        <td class="num"><?= money(array_sum(array_column($gstByRate, 'cgst'))) ?></td>
        <td class="num"><?= money(array_sum(array_column($gstByRate, 'sgst'))) ?></td>
        <td class="num"><?= money(array_sum(array_column($gstByRate, 'igst'))) ?></td></tr></tfoot>
      </table>
    </div>

    <div class="card mb-3"><div class="card-header">Collection by Mode</div>
      <table class="table table-sm mb-0">
      <?php foreach ($modes as $m): ?><tr><td><?= e($m['m']) ?></td><td class="num"><?= money($m['amt']) ?></td></tr><?php endforeach; ?>
      </table>
    </div>

    <div class="card"><div class="card-header">Period P&amp;L</div>
      <table class="table table-sm mb-0">
        <tr><td>Sale Revenue (taxable)</td><td class="num"><?= money($revenue) ?></td></tr>
        <tr><td>Cost of Goods Sold</td><td class="num">− <?= money($cost) ?></td></tr>
        <tr class="fw-semibold"><td>Gross Profit</td><td class="num"><?= money($grossProfit) ?></td></tr>
        <tr><td>Operating Expenses</td><td class="num">− <?= money($expenses) ?></td></tr>
        <tr class="fw-bold"><td>Net Profit</td><td class="num <?= $netProfit < 0 ? 'text-danger' : '' ?>"><?= money($netProfit) ?></td></tr>
        <tr class="text-muted"><td>Purchases in period</td><td class="num"><?= money($purchases) ?></td></tr>
      </table>
    </div>
  </div>
</div>
<?php
$dAsc = array_reverse($daily);
$FOOT_JS = rk_scripts() . '<script>
rkChart("chDaily", "Daily sale", { chart: { type: "line", height: 330 }, stroke: { width: [0, 3], curve: "straight" }, markers: { size: [0, 3] },
  series: [{ name: "Sales", type: "column", data: ' . rk_json(array_map(fn($d) => round((float) $d['total'], 2), $dAsc)) . ' },
           { name: "Collected", type: "line", data: ' . rk_json(array_map(fn($d) => round((float) $d['paid'], 2), $dAsc)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($d) => date('d M', strtotime($d['d'])), $dAsc)) . ', labels: { rotate: -45, hideOverlappingLabels: true } },
  plotOptions: { bar: { columnWidth: "60%", borderRadius: 3 } } });
rkChart("chPL", "Profit & loss", { chart: { type: "bar", height: 330 }, colors: ["#0ea5e9", "#f59e0b", "#22c55e", "#ef4444", ' . rk_json($netProfit < 0 ? '#ef4444' : '#16a34a') . '],
  plotOptions: { bar: { distributed: true, borderRadius: 4, columnWidth: "60%" } }, legend: { show: false },
  series: [{ name: "Amount", data: ' . rk_json([round($revenue, 2), round($cost, 2), round($grossProfit, 2), round($expenses, 2), round($netProfit, 2)]) . ' }],
  xaxis: { categories: ["Revenue", "Cost of goods", "Gross profit", "Expenses", "Net profit"] } });
rkChart("chModes", "Collection by mode", { chart: { type: "donut", height: 320 }, valueLabel: "Collected",
  series: ' . rk_json(array_map(fn($m) => round((float) $m['amt'], 2), $modes)) . ', labels: ' . rk_json(array_map(fn($m) => $m['m'] ?: 'Cash', $modes)) . ' });
rkChart("chGst", "GST output by rate", { chart: { type: "bar", height: 320, stacked: true }, plotOptions: { bar: { columnWidth: "50%", borderRadius: 2 } },
  series: [{ name: "CGST", data: ' . rk_json(array_map(fn($g) => round((float) $g['cgst'], 2), $gstByRate)) . ' }, { name: "SGST", data: ' . rk_json(array_map(fn($g) => round((float) $g['sgst'], 2), $gstByRate)) . ' },
           { name: "IGST", data: ' . rk_json(array_map(fn($g) => round((float) $g['igst'], 2), $gstByRate)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($g) => rtrim(rtrim($g['gst_rate'], '0'), '.') . '%', $gstByRate)) . ' } });
</script>';
require_once __DIR__ . '/../../includes/footer.php'; ?>
