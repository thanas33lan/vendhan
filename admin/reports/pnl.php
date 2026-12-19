<?php
// Profit & loss statement (trading + profit & loss, before tax), all amounts without GST:
//   Net sales      = bills' taxable value − sales returns (credit notes)
//   Cost of goods  = opening stock + purchases (+ goods bought from customers) − purchase returns − goods suppliers
//                    took − closing stock;  stock valued at today's purchase price of each product
//   Gross profit   = net sales − cost of goods;   Net profit = gross profit − expenses (by category)
$PAGE_TITLE = 'Profit & Loss';
$NAV = 'pnl';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/credit_notes.php';
need('reports.pnl');

$R = date_range('7d');
$f = $R['sql_from']; $t = $R['sql_to'];
$P = [$f, $t];

/** Stock value (at purchase price) at the end of $date: today's stock minus every movement after that day. */
$stockValue = function (string $date): float {
    return (float) scalar("SELECT COALESCE(SUM(GREATEST(0, i.stock_qty - COALESCE(m.after, 0)) * i.purchase_price), 0) FROM items i
                           LEFT JOIN (SELECT item_id, SUM(qty_change) after FROM stock_movements WHERE created_at > ? GROUP BY item_id) m ON m.item_id = i.id",
                          [$date . ' 23:59:59']);
};
$sales      = (float) scalar("SELECT COALESCE(SUM(taxable_value), 0) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $P);
$salesN     = (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", $P);
$returns    = credit_notes_ready() ? (float) scalar("SELECT COALESCE(SUM(taxable_value), 0) FROM credit_notes WHERE note_date BETWEEN ? AND ?", $P) : 0.0;
$netSales   = $sales - $returns;
$opening    = $stockValue(date('Y-m-d', strtotime($f . ' -1 day')));
$closing    = $stockValue($t);
$purchases  = (float) scalar("SELECT COALESCE(SUM(subtotal + other_charges), 0) FROM purchases WHERE bill_date BETWEEN ? AND ?", $P);
$custGoods  = (float) scalar("SELECT COALESCE(SUM(total), 0) FROM customer_goods WHERE entry_date BETWEEN ? AND ?", $P);
$purReturns = (float) scalar("SELECT COALESCE(SUM(subtotal), 0) FROM purchase_returns WHERE return_date BETWEEN ? AND ?", $P);
$supGoods   = (float) scalar("SELECT COALESCE(SUM(total), 0) FROM supplier_goods WHERE entry_date BETWEEN ? AND ?", $P);
$cogs       = $opening + $purchases + $custGoods - $purReturns - $supGoods - $closing;
$gross      = $netSales - $cogs;
$expenses   = all("SELECT category, SUM(amount) amt FROM expenses WHERE spent_on BETWEEN ? AND ? GROUP BY category ORDER BY amt DESC", $P);
$expTotal   = array_sum(array_column($expenses, 'amt'));
$net        = $gross - $expTotal;
$pct        = fn($v) => $netSales > 0 ? ' <span class="text-muted small">' . number_format($v / $netSales * 100, 1) . '%</span>' : '';
$line = function (string $label, float $v, string $cls = '', string $hint = '', int $indent = 0) {
    echo '<tr class="' . $cls . '"><td style="padding-left:' . (0.5 + $indent * 1.25) . 'rem">' . e($label) . ($hint !== '' ? '<div class="small text-muted">' . e($hint) . '</div>' : '') . '</td><td class="num">' . ($v < 0 ? '− ' . money(-$v) : money($v)) . '</td></tr>';
};
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 d-print-none">
  <div><h4 class="mb-0"><i class="bi bi-clipboard2-data"></i> Profit &amp; Loss</h4><div class="small text-muted">Trading and profit &amp; loss statement, without GST</div></div>
  <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
</div>
<div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> · Profit &amp; Loss · <?= e($R['label']) ?></div>
<div class="card mb-3 d-print-none"><div class="card-body py-2"><form class="row g-2 align-items-end"><?= date_range_field($R) ?><div class="col-auto"><button class="btn btn-primary">Go</button></div><div class="col-12"><?= date_range_chips($R) ?></div></form></div></div>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Net sales</div><div class="stat-value"><?= inr($netSales) ?></div><div class="small text-muted"><?= $salesN ?> bills</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Gross profit</div><div class="stat-value <?= $gross < 0 ? 'text-danger' : '' ?>"><?= inr($gross) ?></div><div class="small text-muted"><?= $netSales > 0 ? number_format($gross / $netSales * 100, 1) . '% margin' : '' ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Expenses</div><div class="stat-value"><?= inr($expTotal) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Net profit</div><div class="stat-value <?= $net < 0 ? 'text-danger' : 'text-success' ?>"><?= inr($net) ?></div></div></div></div>
</div>

<div class="card" style="max-width:760px"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th><?= e($R['label']) ?></th><th class="num">₹</th></tr></thead>
  <tbody>
    <tr class="table-light"><td colspan="2" class="fw-semibold">Income</td></tr>
    <?php $line('Sales', $sales, '', 'taxable value of the bills', 1); ?>
    <?php if ($returns): $line('Less: sales returns', -$returns, '', 'credit notes', 1); endif; ?>
    <tr class="fw-semibold"><td>Net sales</td><td class="num"><?= money($netSales) ?></td></tr>
    <tr class="table-light"><td colspan="2" class="fw-semibold">Cost of goods sold</td></tr>
    <?php $line('Opening stock', $opening, '', 'at purchase price', 1); ?>
    <?php $line('Add: purchases', $purchases, '', 'before GST, incl. other charges', 1); ?>
    <?php if ($custGoods): $line('Add: goods bought from customers', $custGoods, '', '', 1); endif; ?>
    <?php if ($purReturns): $line('Less: purchase returns', -$purReturns, '', '', 1); endif; ?>
    <?php if ($supGoods): $line('Less: goods taken by suppliers', -$supGoods, '', '', 1); endif; ?>
    <?php $line('Less: closing stock', -$closing, '', 'at purchase price', 1); ?>
    <tr class="fw-semibold"><td>Cost of goods sold</td><td class="num"><?= money($cogs) ?></td></tr>
    <tr class="fw-bold <?= $gross < 0 ? 'table-danger' : 'table-success' ?>"><td>Gross profit<?= $pct($gross) ?></td><td class="num"><?= money($gross) ?></td></tr>
    <tr class="table-light"><td colspan="2" class="fw-semibold">Expenses</td></tr>
    <?php foreach ($expenses as $x) $line($x['category'], (float) $x['amt'], '', '', 1); ?>
    <?php if (!$expenses): ?><tr><td class="ps-4 text-muted small">No expenses recorded</td><td></td></tr><?php endif; ?>
    <tr class="fw-semibold"><td>Total expenses</td><td class="num"><?= money($expTotal) ?></td></tr>
    <tr class="fw-bold fs-5 <?= $net < 0 ? 'table-danger' : 'table-success' ?>"><td><?= $net < 0 ? 'Net loss' : 'Net profit' ?><?= $pct($net) ?></td><td class="num"><?= money($net) ?></td></tr>
  </tbody>
</table></div>
<div class="card-footer small text-muted">Stock is valued at each product's current purchase price; free goods and wastage are inside the cost of goods (they left the stock). Before income tax and depreciation.</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
