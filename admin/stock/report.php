<?php
// Stock reports: stock status (out of stock, at reorder level, not selling, old MRP), how much we spent, what needs re-ordering, free goods given (which shop, why), wastage (why), expiry.
$PAGE_TITLE = 'Stock Reports';
$NAV = 'stockrep';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_once __DIR__ . '/../../includes/report_kit.php';

$TABS = ['status' => ['Stock status', 'bi-clipboard-check'], 'spend' => ['Spend', 'bi-wallet2'], 'reorder' => ['Reorder', 'bi-cart-plus'], 'free' => ['Free goods', 'bi-gift'],
         'waste' => ['Wastage', 'bi-trash3'], 'expiry' => ['Expiry', 'bi-hourglass-split']];
$tab = isset($TABS[get('tab')]) ? get('tab') : 'status';
$R = date_range('7d');
$P = [$R['sql_from'], $R['sql_to']];
$seeCost = can('items.cost');
$qs = fn(array $extra = []) => url('admin/stock/report.php?' . http_build_query(array_merge(['tab' => $tab, 'from' => $R['from'], 'to' => $R['to']], $extra)));
/** Small horizontal bar for a share of the biggest value. */
$bar = fn($v, $max) => '<div class="rep-bar"><span style="width:' . ($max > 0 ? max(2, round($v / $max * 100)) : 0) . '%"></span></div>';
?>
<style>
  .rep-bar { height: 6px; background: rgba(var(--brand-rgb, 58, 87, 232), .12); border-radius: 3px; min-width: 60px; }
  .rep-bar span { display: block; height: 100%; border-radius: 3px; background: var(--brand, #3a57e8); }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">Stock Reports</h4>
  <div class="d-flex gap-2 d-print-none">
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
  </div>
</div>
<ul class="nav nav-tabs mb-0 d-print-none">
  <?php foreach ($TABS as $k => [$l, $ic]): ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= url('admin/stock/report.php?tab=' . $k . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to'])) ?>"><i class="bi <?= $ic ?>"></i> <?= $l ?></a></li>
  <?php endforeach; ?>
</ul>
<script>window.RK_META = <?= rk_json(['company' => company_name(), 'period' => in_array($tab, ['spend', 'free', 'waste'], true) ? $R['label'] : date('d-M-Y'), 'report' => 'Stock Reports']) ?>;</script>
<?php if (!can('reports.export')): ?><style>.rk-dl { display: none !important; }</style><?php endif; ?>
<div class="card" style="border-top-left-radius:0"><div class="card-body">
<?php if (in_array($tab, ['spend', 'free', 'waste'], true)): ?>
  <form class="row g-2 align-items-end mb-3 d-print-none"><input type="hidden" name="tab" value="<?= $tab ?>"><?= date_range_field($R, 'Period') ?>
    <div class="col-auto"><button class="btn btn-primary">Go</button></div><div class="col-12"><?= date_range_chips($R) ?></div></form>
  <div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> — <?= $TABS[$tab][0] ?> · <?= e($R['label']) ?></div>
<?php endif; ?>

<?php require_once APP_ROOT . '/includes/purchase_orders.php'; $canPo = can('purchases.orders') && purchase_orders_ready(); ?>
<?php if ($tab === 'status'):
    // One row per active product with what it needs to be put in a status:
    //   out      no stock left
    //   reorder  some stock, but at or below its reorder level
    //   idle     has stock, last sold before the "not sold for" cut-off
    //   never    has stock, no bill on record has ever sold it
    //   oldmrp   MRP changed, and stock bought before the change is probably still on the shelf (oldest sold first)
    $IDLE = [180 => '6 months', 365 => '1 year', 730 => '2 years', 1095 => '3 years'];
    $idleDays = isset($IDLE[(int) get('idle')]) ? (int) get('idle') : 365;
    $cut = date('Y-m-d', strtotime("-$idleDays days"));
    $ST = ['out' => ['Out of stock', 'bi-x-octagon', 'danger', 'nothing left to sell'],
           'reorder' => ['Reorder level reached', 'bi-cart-plus', 'warning', 'some left, at or below the reorder level'],
           'idle' => ['Not sold for ' . $IDLE[$idleDays], 'bi-hourglass-bottom', 'secondary', 'in stock, last sale before ' . date('d-M-Y', strtotime($cut))],
           'never' => ['Never sold', 'bi-moon-stars', 'secondary', 'in stock, no bill has sold it yet'],
           'oldmrp' => ['Old MRP stock', 'bi-tag', 'info', 'bought before the MRP changed, probably still on the shelf']];
    $st = isset($ST[get('status')]) ? get('status') : '';
    $cat = trim((string) get('category')); $sid = (int) get('supplier_id'); $qx = trim((string) get('q'));
    $rows = all("SELECT i.id, i.name, i.part_number, i.brand, i.category, i.unit, i.stock_qty, i.reorder_level, i.purchase_price, i.gst_rate, i.mrp,
                        COALESCE(i.supplier_id, (SELECT p.supplier_id FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1)) AS sup_id,
                        (SELECT MAX(v.invoice_date) FROM invoice_items ii JOIN invoices v ON v.id = ii.invoice_id WHERE ii.item_id = i.id AND v.account_only = 0) AS last_sold,
                        (SELECT MAX(p.bill_date) FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.item_id = i.id) AS last_bought,
                        c.old_value AS mrp_old, c.created_at AS mrp_changed,
                        IF(c.id IS NULL, 0, (SELECT COALESCE(SUM(pi.qty + pi.free_qty), 0) FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                                             WHERE pi.item_id = i.id AND (p.created_at > c.created_at OR (c.source = 'purchase' AND p.id = c.ref_id)))) AS mrp_new_qty
                 FROM items i
                 LEFT JOIN item_price_changes c ON c.id = (SELECT MAX(x.id) FROM item_price_changes x WHERE x.item_id = i.id AND x.field = 'mrp' AND x.old_value > 0)
                 WHERE i.active = 1");
    $sup = array_column(all("SELECT id, name FROM suppliers ORDER BY name"), 'name', 'id');
    $cats = [];
    $count = array_fill_keys(array_keys($ST), 0); $worth = array_fill_keys(array_keys($ST), 0.0); $list = [];
    foreach ($rows as $r) {
        if ($r['category'] !== null && $r['category'] !== '') $cats[$r['category']] = $r['category'];
        if ($cat !== '' && $r['category'] !== $cat) continue;
        if ($sid && (int) $r['sup_id'] !== $sid) continue;
        if ($qx !== '' && stripos($r['name'] . ' ' . $r['part_number'] . ' ' . $r['brand'], $qx) === false) continue;
        $stock = (float) $r['stock_qty']; $rl = (float) $r['reorder_level'];
        $r['old_left'] = $r['mrp_changed'] ? max(0, $stock - (float) $r['mrp_new_qty']) : 0;
        $r['tags'] = [];
        if ($stock <= 0) $r['tags'][] = 'out';
        elseif ($rl > 0 && $stock <= $rl) $r['tags'][] = 'reorder';
        if ($stock > 0 && $r['last_sold'] && $r['last_sold'] < $cut) $r['tags'][] = 'idle';
        if ($stock > 0 && !$r['last_sold']) $r['tags'][] = 'never';
        if ($r['old_left'] > 0.0005) $r['tags'][] = 'oldmrp';
        if (!$r['tags']) continue;
        $cost = max(0, $stock) * (float) $r['purchase_price'];
        foreach ($r['tags'] as $t) { $count[$t]++; $worth[$t] += $t === 'oldmrp' ? $r['old_left'] * (float) $r['purchase_price'] : $cost; }
        if ($st === '' || in_array($st, $r['tags'], true)) $list[] = $r;
    }
    ksort($cats, SORT_NATURAL | SORT_FLAG_CASE);
    usort($list, fn($a, $b) => [array_search($a['tags'][0], array_keys($ST)), $a['name']] <=> [array_search($b['tags'][0], array_keys($ST)), $b['name']]);
    $shown = count($list); $list = array_slice($list, 0, 1000);
    $link = fn(string $s) => url('admin/stock/report.php?' . http_build_query(array_filter(['tab' => 'status', 'status' => $s, 'idle' => $idleDays, 'category' => $cat, 'supplier_id' => $sid ?: '', 'q' => $qx], fn($v) => $v !== '' && $v !== null)));
    ?>
  <style>
    .st-card { display: block; text-decoration: none; color: inherit; border: 1px solid var(--bs-border-color, rgba(0,0,0,.1)); border-radius: .75rem; padding: .65rem .8rem; height: 100%; transition: border-color .15s, box-shadow .15s, transform .15s; }
    .st-card:hover { transform: translateY(-2px); border-color: rgba(var(--brand-rgb, 58, 87, 232), .5); color: inherit; }
    .st-card.on { border-color: var(--brand, #3a57e8); box-shadow: 0 0 0 2px rgba(var(--brand-rgb, 58, 87, 232), .25); }
    .st-card .st-n { font-size: 1.45rem; font-weight: 700; line-height: 1.2; }
    .st-card .st-l { font-size: .8rem; font-weight: 600; }
    .st-card .st-h { font-size: .72rem; }
  </style>
  <form class="row g-2 align-items-end mb-3 d-print-none">
    <input type="hidden" name="tab" value="status"><?php if ($st): ?><input type="hidden" name="status" value="<?= e($st) ?>"><?php endif; ?>
    <?= rk_select('category', 'Category', $cats, 'All categories', true, '180px') ?>
    <?= rk_select('supplier_id', 'Supplier', $sup, 'All suppliers', true, '200px') ?>
    <div class="col-auto"><label class="form-label">"Not sold" means not sold for</label><select class="form-select" name="idle">
      <?php foreach ($IDLE as $d => $l): ?><option value="<?= $d ?>" <?= $idleDays === $d ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <?= rk_text('q', biz('item') . ' / part no. / brand', 'Search…', '200px') ?>
    <div class="col-auto"><button class="btn btn-primary"><i class="bi bi-funnel"></i> Apply</button>
      <?php if ($cat !== '' || $sid || $qx !== '' || $st): ?><a class="btn btn-outline-secondary" href="<?= url('admin/stock/report.php?tab=status&idle=' . $idleDays) ?>" title="Clear filters"><i class="bi bi-x-lg"></i></a><?php endif; ?></div>
  </form>
  <div class="row g-2 mb-3">
    <?php foreach ($ST as $k => [$l, $ic, $tone, $hint]): ?>
      <div class="col-6 col-md-4 col-xl"><a class="st-card <?= $st === $k ? 'on' : '' ?>" href="<?= $link($st === $k ? '' : $k) ?>" title="<?= $st === $k ? 'Show all again' : 'Show only these' ?>">
        <div class="st-l text-<?= $tone ?>"><i class="bi <?= $ic ?>"></i> <?= e($l) ?></div>
        <div class="st-n"><?= number_format($count[$k]) ?></div>
        <div class="st-h text-muted"><?= e($hint) ?><?php if ($seeCost && $k !== 'out' && $worth[$k] > 0): ?> · <?= inr($worth[$k]) ?> at cost<?php endif; ?></div>
      </a></div>
    <?php endforeach; ?>
  </div>
  <div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> — Stock status<?= $st ? ': ' . e($ST[$st][0]) : '' ?> · <?= date('d-M-Y') ?></div>
  <?php if ($canPo && in_array($st, ['', 'out', 'reorder'], true)): ?><a class="btn btn-primary btn-sm mb-2 d-print-none" href="<?= url('admin/purchases/reorder.php?' . http_build_query(array_filter(['supplier_id' => $sid, 'show' => ['out' => 'out', 'reorder' => 'low'][$st] ?? '']))) ?>"><i class="bi bi-file-earmark-text"></i> Prepare order sheets</a><?php endif; ?>
  <p class="small text-muted mb-2"><?= $st ? 'Showing <strong>' . e($ST[$st][0]) . '</strong> — tap the card again to see all.' : 'Tap a card to see only those.' ?>
    <?= number_format($shown) ?> <?= strtolower(biz('items')) ?><?= $shown > 1000 ? ' (first 1,000 shown — narrow the filters)' : '' ?>. "Old MRP" assumes the oldest stock is sold first.</p>
  <div class="table-responsive"><table class="table table-sm" data-export="<?= e('Stock status' . ($st ? ' – ' . $ST[$st][0] : '')) ?>">
    <thead><tr><th><?= biz('item') ?></th><th>Status</th><th class="num">In stock</th><th class="num">Reorder level</th><th>Last sold</th><th>Last bought</th><th class="num">MRP</th><th>Supplier</th><?php if ($seeCost): ?><th class="num">Stock at cost</th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($list as $r): ?><tr>
      <td><a href="<?= url('admin/items/ledger.php?id=' . $r['id']) ?>"><?= e($r['name']) ?></a><?php if ($r['part_number']): ?> <small class="text-muted"><?= e($r['part_number']) ?></small><?php endif; ?><?php if ($r['category']): ?><br><small class="text-muted"><?= e($r['category']) ?></small><?php endif; ?></td>
      <td><?php foreach ($r['tags'] as $t): ?><span class="badge bg-soft-<?= $ST[$t][2] ?> text-<?= $ST[$t][2] ?> me-1"><?= e($t === 'idle' ? 'Not sold ' . $IDLE[$idleDays] : $ST[$t][0]) ?></span><?php endforeach; ?></td>
      <td class="num fw-semibold <?= (float) $r['stock_qty'] <= 0 ? 'text-danger' : '' ?>"><?= qty_fmt($r['stock_qty']) ?> <small class="text-muted"><?= e($r['unit']) ?></small></td>
      <td class="num"><?= (float) $r['reorder_level'] > 0 ? qty_fmt($r['reorder_level']) : '' ?></td>
      <td class="text-nowrap" data-sort="<?= e($r['last_sold'] ?? '') ?>"><?= $r['last_sold'] ? date('d-M-Y', strtotime($r['last_sold'])) : '<span class="text-muted">never</span>' ?></td>
      <td class="text-nowrap" data-sort="<?= e($r['last_bought'] ?? '') ?>"><?= $r['last_bought'] ? date('d-M-Y', strtotime($r['last_bought'])) : '' ?></td>
      <td class="num text-nowrap"><?php if (in_array('oldmrp', $r['tags'], true)): ?><s class="text-muted"><?= money($r['mrp_old']) ?></s> → <?= money($r['mrp']) ?><br><small class="text-muted"><?= qty_fmt($r['old_left']) ?> at old MRP · changed <?= date('d-M-Y', strtotime($r['mrp_changed'])) ?></small><?php else: ?><?= (float) $r['mrp'] > 0 ? money($r['mrp']) : '' ?><?php endif; ?></td>
      <td class="small"><?= e($sup[(int) $r['sup_id']] ?? '') ?></td>
      <?php if ($seeCost): ?><td class="num"><?= (float) $r['stock_qty'] > 0 ? money($r['stock_qty'] * $r['purchase_price']) : '' ?></td><?php endif; ?>
    </tr><?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="9" class="text-center text-muted py-3">Nothing here<?= $st ? ' — ' . e(strtolower($ST[$st][0])) : '' ?>.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php elseif ($tab === 'spend'):
    $pur = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE bill_date BETWEEN ? AND ?", $P);
    $gst = (float) scalar("SELECT COALESCE(SUM(gst_amount),0) FROM purchases WHERE bill_date BETWEEN ? AND ?", $P);
    $ret = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE return_date BETWEEN ? AND ?", $P);
    $paid = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE paid_on BETWEEN ? AND ?", $P);
    $exp = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_on BETWEEN ? AND ?", $P);
    $free = (float) scalar("SELECT COALESCE(SUM(total_cost),0) FROM stock_issues WHERE kind = 'free' AND issue_date BETWEEN ? AND ?", $P);
    $waste = (float) scalar("SELECT COALESCE(SUM(total_cost),0) FROM stock_issues WHERE kind = 'waste' AND issue_date BETWEEN ? AND ?", $P);
    $bySup = all("SELECT s.id, s.name, COUNT(p.id) AS bills, SUM(p.total) AS total,
                    (SELECT COALESCE(SUM(r.total),0) FROM purchase_returns r WHERE r.supplier_id = s.id AND r.return_date BETWEEN ? AND ?) AS returned
                  FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.bill_date BETWEEN ? AND ? GROUP BY s.id ORDER BY total DESC", [...$P, ...$P]);
    $byCat = all("SELECT COALESCE(NULLIF(i.category,''), 'Not set') AS cat, SUM(pi.amount * (1 + pi.gst_rate / 100)) AS total, SUM(pi.qty) AS qty
                  FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id LEFT JOIN items i ON i.id = pi.item_id
                  WHERE p.bill_date BETWEEN ? AND ? GROUP BY cat ORDER BY total DESC", $P);
    $byItem = all("SELECT pi.item_id, MAX(pi.description) AS name, SUM(pi.qty) AS qty, SUM(pi.free_qty) AS free, SUM(pi.amount * (1 + pi.gst_rate / 100)) AS total,
                          MAX(i.unit) AS unit, ROUND(SUM(pi.amount) / NULLIF(SUM(pi.qty), 0), 2) AS avg_rate
                   FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id LEFT JOIN items i ON i.id = pi.item_id
                   WHERE p.bill_date BETWEEN ? AND ? GROUP BY pi.item_id ORDER BY total DESC LIMIT 50", $P);
    $byMonth = all("SELECT DATE_FORMAT(bill_date, '%Y-%m') AS m, SUM(total) AS total FROM purchases WHERE bill_date BETWEEN ? AND ? GROUP BY m ORDER BY m", $P);
    $maxS = $bySup ? max(array_column($bySup, 'total')) : 0; $maxC = $byCat ? max(array_column($byCat, 'total')) : 0; $maxM = $byMonth ? max(array_column($byMonth, 'total')) : 0;
    ?>
  <div class="row g-2 mb-3">
    <?php foreach ([['Purchases', $pur, 'GST in it ' . inr($gst)], ['Returned to suppliers', -$ret, ''], ['Net spend on stock', $pur - $ret, 'purchases − returns'],
                    ['Paid to suppliers', $paid, 'in this period'], ['Shop expenses', $exp, 'rent, salary …'],
                    ['Free goods (cost)', $free, ''], ['Wastage (cost)', $waste, '']] as [$l, $v, $h]):
        if (!$seeCost && str_contains($l, 'cost')) continue; ?>
      <div class="col-6 col-md-3 col-xl"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label"><?= $l ?></div>
        <div class="stat-value fs-5 <?= $v < 0 ? 'text-success' : '' ?>"><?= inr(abs($v)) ?></div><?php if ($h): ?><div class="small text-muted"><?= e($h) ?></div><?php endif; ?></div></div></div>
    <?php endforeach; ?>
  </div>
  <div class="row g-3 mb-3">
    <div class="col-xl-6"><?= rk_chart('chSpendMonth', 'Purchases by month') ?></div>
    <div class="col-xl-3 col-md-6"><?= rk_chart('chSpendSup', 'Spend by supplier') ?></div>
    <div class="col-xl-3 col-md-6"><?= rk_chart('chSpendCat', 'Spend by category') ?></div>
  </div>
  <?php
    $top8 = fn($rows, $lk, $vk) => count($rows) > 8 ? array_merge(array_slice($rows, 0, 7), [[$lk => 'Others', $vk => array_sum(array_column(array_slice($rows, 7), $vk))]]) : $rows;
    $sup8 = $top8($bySup, 'name', 'total'); $cat8 = $top8($byCat, 'cat', 'total');
    $FOOT_JS = rk_scripts() . '<script>
rkChart("chSpendMonth", "Purchases by month", { chart: { type: "bar", height: 300 }, plotOptions: { bar: { columnWidth: "55%", borderRadius: 3 } },
  series: [{ name: "Purchases", data: ' . rk_json(array_map(fn($m) => round((float) $m['total'], 2), $byMonth)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($m) => date('M Y', strtotime($m['m'] . '-01')), $byMonth)) . ' } });
rkChart("chSpendSup", "Spend by supplier", { chart: { type: "donut", height: 300 }, valueLabel: "Spend",
  series: ' . rk_json(array_map(fn($r) => round((float) $r['total'], 2), $sup8)) . ', labels: ' . rk_json(array_column($sup8, 'name')) . ' });
rkChart("chSpendCat", "Spend by category", { chart: { type: "donut", height: 300 }, valueLabel: "Spend",
  series: ' . rk_json(array_map(fn($r) => round((float) $r['total'], 2), $cat8)) . ', labels: ' . rk_json(array_column($cat8, 'cat')) . ' });
</script>';
  ?>
  <div class="row g-3">
    <div class="col-lg-6"><h6>By supplier</h6><div class="table-responsive"><table class="table table-sm" data-export="Spend by supplier">
      <thead><tr><th>Supplier</th><th class="num">Bills</th><th class="num">Purchased</th><th class="num">Returned</th><th class="num">Net</th><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php foreach ($bySup as $r): ?><tr><td><a href="<?= url('admin/suppliers/view.php?id=' . $r['id']) ?>"><?= e($r['name']) ?></a></td><td class="num"><?= (int) $r['bills'] ?></td>
        <td class="num"><?= money($r['total']) ?></td><td class="num"><?= $r['returned'] > 0 ? money($r['returned']) : '' ?></td><td class="num fw-semibold"><?= money($r['total'] - $r['returned']) ?></td><td><?= $bar($r['total'], $maxS) ?></td></tr><?php endforeach; ?>
      <?php if (!$bySup): ?><tr><td colspan="6" class="text-muted text-center">No purchases</td></tr><?php endif; ?>
    </tbody></table></div></div>
    <div class="col-lg-6"><h6>By category</h6><div class="table-responsive"><table class="table table-sm" data-export="Spend by category">
      <thead><tr><th>Category</th><th class="num">Qty</th><th class="num">Spent (incl. GST)</th><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php foreach ($byCat as $r): ?><tr><td><?= e($r['cat']) ?></td><td class="num"><?= qty_fmt($r['qty']) ?></td><td class="num"><?= money($r['total']) ?></td><td><?= $bar($r['total'], $maxC) ?></td></tr><?php endforeach; ?>
      <?php if (!$byCat): ?><tr><td colspan="4" class="text-muted text-center">No purchases</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if (count($byMonth) > 1): ?><h6 class="mt-3">By month</h6><table class="table table-sm"><tbody>
      <?php foreach ($byMonth as $r): ?><tr><td><?= date('M Y', strtotime($r['m'] . '-01')) ?></td><td class="num"><?= money($r['total']) ?></td><td style="width:50%"><?= $bar($r['total'], $maxM) ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?></div>
    <div class="col-12"><h6>Top <?= strtolower(biz('items')) ?> by spend</h6><div class="table-responsive"><table class="table table-sm" data-export="Top items by spend">
      <thead><tr><th><?= biz('item') ?></th><th class="num">Qty bought</th><th class="num">Free from supplier</th><th class="num">Avg rate</th><th class="num">Spent (incl. GST)</th></tr></thead><tbody>
      <?php foreach ($byItem as $r): ?><tr><td><a href="<?= url('admin/items/ledger.php?id=' . (int) $r['item_id']) ?>"><?= e($r['name']) ?></a></td><td class="num"><?= qty_fmt($r['qty']) ?> <small class="text-muted"><?= e($r['unit']) ?></small></td>
        <td class="num"><?= (float) $r['free'] > 0 ? qty_fmt($r['free']) : '' ?></td><td class="num"><?= money($r['avg_rate']) ?></td><td class="num"><?= money($r['total']) ?></td></tr><?php endforeach; ?>
      <?php if (!$byItem): ?><tr><td colspan="5" class="text-muted text-center">No purchases</td></tr><?php endif; ?>
    </tbody></table></div></div>
  </div>

<?php elseif ($tab === 'reorder'):
    $sid = (int) get('supplier_id');
    $days = max(7, min(180, (int) (get('days') ?: 30)));
    $since = date('Y-m-d', strtotime("-$days days"));
    $rows = all("SELECT i.id, i.name, i.part_number, i.unit, i.stock_qty, i.reorder_level, i.purchase_price, i.gst_rate, i.category,
                        COALESCE(i.supplier_id, (SELECT p.supplier_id FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1)) AS sup_id,
                        COALESCE((SELECT SUM(ii.qty) FROM invoice_items ii JOIN invoices v ON v.id = ii.invoice_id
                                  WHERE ii.item_id = i.id AND v.invoice_date >= ? AND v.account_only = 0), 0) AS sold
                 FROM items i WHERE i.active = 1", [$since]);
    $sup = array_column(all("SELECT id, name, phone FROM suppliers"), null, 'id');
    $need = []; $soon = [];
    foreach ($rows as $r) {
        if ($sid && (int) $r['sup_id'] !== $sid) continue;
        $perDay = (float) $r['sold'] / $days;
        $stock = (float) $r['stock_qty']; $rl = (float) $r['reorder_level'];
        $r['per_day'] = $perDay;
        $r['days_left'] = $perDay > 0 ? max(0, ($stock - $rl) / $perDay) : null;
        // order enough for the selling days chosen, plus the reorder level as the safety stock
        $r['suggest'] = max(0, ceil($perDay * $days + $rl - $stock));
        if ($rl > 0 && $stock <= $rl || $rl <= 0 && $stock <= 0 && $perDay > 0) { if (!$r['suggest']) $r['suggest'] = max(1, ceil($rl * 2 - $stock)); $need[] = $r; }
        elseif ($r['days_left'] !== null && $r['days_left'] <= 7) $soon[] = $r;
    }
    usort($need, fn($a, $b) => [$a['sup_id'] ?? 0, $a['name']] <=> [$b['sup_id'] ?? 0, $b['name']]);
    usort($soon, fn($a, $b) => $a['days_left'] <=> $b['days_left']);
    $groups = [];
    foreach ($need as $r) $groups[(int) $r['sup_id']][] = $r;
    ?>
  <form class="row g-2 align-items-end mb-3 d-print-none"><input type="hidden" name="tab" value="reorder">
    <div class="col-auto" style="min-width:220px"><label class="form-label">Supplier</label><select class="form-select js-search" name="supplier_id" onchange="this.form.submit()">
      <option value="">All suppliers</option><?php foreach ($sup as $s): ?><option value="<?= $s['id'] ?>" <?= $sid === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-auto"><label class="form-label">Order for how many days of sales?</label><select class="form-select" name="days" onchange="this.form.submit()">
      <?php foreach ([7, 15, 30, 45, 60, 90] as $d): ?><option value="<?= $d ?>" <?= $days === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?></select></div>
  </form>
  <p class="small text-muted">Suggested qty = average sale of the last <?= $days ?> days × <?= $days ?> days + reorder level − stock in hand. Set a product's reorder level on its product page.</p>
  <?php if ($canPo): ?><a class="btn btn-primary mb-3 d-print-none" href="<?= url('admin/purchases/reorder.php' . ($sid ? '?supplier_id=' . $sid : '')) ?>"><i class="bi bi-file-earmark-text"></i> Prepare order sheets</a><?php endif; ?>
  <h6 class="text-danger"><i class="bi bi-exclamation-triangle"></i> At or below reorder level — order now (<?= count($need) ?>)</h6>
  <?php foreach ($groups as $gs => $list): $s = $sup[$gs] ?? null;
      require_once APP_ROOT . '/includes/wa_messages.php';   // Settings → WhatsApp messages → Purchase order
      $msg = wa_msg_text('order', [['', "Order from " . company_name() . ":\n" . implode("\n", array_map(fn($r) => '• ' . $r['name'] . ' — ' . qty_fmt($r['suggest']) . ' ' . $r['unit'], $list))]]); ?>
    <div class="d-flex flex-wrap align-items-center gap-2 mt-3 mb-1">
      <strong><?= $s ? e($s['name']) : 'Supplier not set' ?></strong>
      <?php if ($s && $s['phone'] && $msg !== ''): ?><a class="btn btn-sm btn-success d-print-none" target="_blank" rel="noopener" href="<?= e(wa_link($s['phone'], $msg)) ?>"><i class="bi bi-whatsapp"></i> Send order on WhatsApp</a><?php endif; ?>
      <?php if ($s && $canPo): ?><a class="btn btn-sm btn-primary d-print-none" href="<?= url('admin/purchases/reorder.php?supplier_id=' . $s['id']) ?>"><i class="bi bi-file-earmark-text"></i> Prepare order sheet</a><?php endif; ?>
      <?php if ($s): ?><a class="btn btn-sm btn-outline-primary d-print-none" href="<?= url('admin/purchases/edit.php?supplier_id=' . $s['id']) ?>"><i class="bi bi-truck"></i> Enter purchase</a><?php endif; ?>
    </div>
    <div class="table-responsive"><table class="table table-sm" data-export="<?= e('Reorder – ' . ($s ? $s['name'] : 'Supplier not set')) ?>">
      <thead><tr><th><?= biz('item') ?></th><th class="num">In stock</th><th class="num">Reorder level</th><th class="num">Sold (<?= $days ?> d)</th><th class="num">Per day</th><th class="num">Suggested order</th><?php if ($seeCost): ?><th class="num">Approx. cost</th><?php endif; ?></tr></thead><tbody>
      <?php foreach ($list as $r): ?><tr class="<?= (float) $r['stock_qty'] <= 0 ? 'table-danger' : 'table-warning' ?>">
        <td><a href="<?= url('admin/items/ledger.php?id=' . $r['id']) ?>"><?= e($r['name']) ?></a> <small class="text-muted"><?= e($r['category']) ?></small></td>
        <td class="num fw-semibold"><?= qty_fmt($r['stock_qty']) ?> <small><?= e($r['unit']) ?></small></td><td class="num"><?= qty_fmt($r['reorder_level']) ?></td>
        <td class="num"><?= qty_fmt($r['sold']) ?></td><td class="num"><?= qty_fmt(round($r['per_day'], 2)) ?></td>
        <td class="num fw-bold"><?= qty_fmt($r['suggest']) ?> <small><?= e($r['unit']) ?></small></td>
        <?php if ($seeCost): ?><td class="num"><?= money($r['suggest'] * $r['purchase_price'] * (1 + $r['gst_rate'] / 100)) ?></td><?php endif; ?></tr><?php endforeach; ?>
    </tbody></table></div>
  <?php endforeach; ?>
  <?php if (!$need): ?><p class="text-success"><i class="bi bi-check-circle"></i> Nothing is at the reorder level.</p><?php endif; ?>

  <h6 class="mt-4 text-warning"><i class="bi bi-hourglass-split"></i> Will reach the reorder level within 7 days (<?= count($soon) ?>)</h6>
  <div class="table-responsive"><table class="table table-sm" data-export="Reaching reorder level in 7 days">
    <thead><tr><th><?= biz('item') ?></th><th>Supplier</th><th class="num">In stock</th><th class="num">Reorder level</th><th class="num">Per day</th><th class="num">Days left</th><th class="num">Suggested order</th></tr></thead><tbody>
    <?php foreach ($soon as $r): ?><tr><td><a href="<?= url('admin/items/ledger.php?id=' . $r['id']) ?>"><?= e($r['name']) ?></a></td><td class="small"><?= e($sup[(int) $r['sup_id']]['name'] ?? '—') ?></td>
      <td class="num"><?= qty_fmt($r['stock_qty']) ?></td><td class="num"><?= qty_fmt($r['reorder_level']) ?></td><td class="num"><?= qty_fmt(round($r['per_day'], 2)) ?></td>
      <td class="num fw-semibold"><?= number_format($r['days_left'], 1) ?></td><td class="num"><?= qty_fmt($r['suggest']) ?> <small><?= e($r['unit']) ?></small></td></tr><?php endforeach; ?>
    <?php if (!$soon): ?><tr><td colspan="7" class="text-muted text-center">Nothing running out this week.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php elseif ($tab === 'free' || $tab === 'waste'):
    $k = $tab;
    $tot = one("SELECT COUNT(DISTINCT s.id) AS n, COALESCE(SUM(si.qty),0) AS qty, COALESCE(SUM(si.cost),0) AS cost
                FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id WHERE s.kind = ? AND s.issue_date BETWEEN ? AND ?", [$k, ...$P]);
    $byReason = all("SELECT s.reason, COUNT(DISTINCT s.id) AS n, SUM(si.qty) AS qty, SUM(si.cost) AS cost FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id
                     WHERE s.kind = ? AND s.issue_date BETWEEN ? AND ? GROUP BY s.reason ORDER BY cost DESC, qty DESC", [$k, ...$P]);
    $byItem = all("SELECT si.item_id, MAX(si.description) AS name, SUM(si.qty) AS qty, SUM(si.cost) AS cost, MAX(i.unit) AS unit, GROUP_CONCAT(DISTINCT s.reason SEPARATOR ', ') AS reasons
                   FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id LEFT JOIN items i ON i.id = si.item_id
                   WHERE s.kind = ? AND s.issue_date BETWEEN ? AND ? GROUP BY si.item_id ORDER BY cost DESC, qty DESC LIMIT 100", [$k, ...$P]);
    $byCust = $k === 'free' ? all("SELECT s.customer_id, COALESCE(c.name, 'Walk-in / not a customer') AS name, COUNT(DISTINCT s.id) AS n, SUM(si.qty) AS qty, SUM(si.cost) AS cost,
                                          GROUP_CONCAT(DISTINCT s.reason SEPARATOR ', ') AS reasons
                                   FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id LEFT JOIN customers c ON c.id = s.customer_id
                                   WHERE s.kind = 'free' AND s.issue_date BETWEEN ? AND ? GROUP BY s.customer_id ORDER BY cost DESC, qty DESC", $P) : [];
    $maxR = $byReason ? max(array_map(fn($r) => $seeCost ? $r['cost'] : $r['qty'], $byReason)) : 0;
    ?>
  <div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label">Entries</div><div class="stat-value fs-5"><?= (int) $tot['n'] ?></div></div></div></div>
    <div class="col-6 col-md-3"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label">Quantity <?= $k === 'free' ? 'given free' : 'wasted' ?></div><div class="stat-value fs-5"><?= qty_fmt($tot['qty']) ?></div></div></div></div>
    <?php if ($seeCost): ?><div class="col-6 col-md-3"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label"><?= $k === 'free' ? 'Cost of free goods' : 'Loss at cost' ?></div><div class="stat-value fs-5 text-danger"><?= inr($tot['cost']) ?></div></div></div></div><?php endif; ?>
    <div class="col-6 col-md-3 d-flex align-items-center d-print-none"><a class="btn btn-outline-primary" href="<?= url('admin/stock/issues.php?kind=' . $k . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to'])) ?>"><i class="bi bi-list-ul"></i> Every entry</a></div>
  </div>
  <div class="row g-3">
    <div class="col-12"><?= rk_chart('chReason', ($k === 'free' ? 'Free goods' : 'Wastage') . ' by reason', $seeCost ? 'at cost' : 'quantity') ?></div>
    <?php $FOOT_JS = rk_scripts() . '<script>
rkChart("chReason", ' . rk_json(($k === 'free' ? 'Free goods' : 'Wastage') . ' by reason') . ', { chart: { type: "bar", height: 280 }, money: ' . ($seeCost ? 'true' : 'false') . ',
  colors: [' . rk_json($k === 'free' ? '#a855f7' : '#ef4444') . '], plotOptions: { bar: { horizontal: true, borderRadius: 3, barHeight: "60%" } },
  series: [{ name: ' . rk_json($seeCost ? 'Cost' : 'Qty') . ', data: ' . rk_json(array_map(fn($r) => round((float) ($seeCost ? $r['cost'] : $r['qty']), 2), $byReason)) . ' }],
  xaxis: { categories: ' . rk_json(array_map(fn($r) => (string) ($r['reason'] ?: 'Not given'), $byReason)) . ' } });
</script>'; ?>
    <div class="col-lg-5"><h6>Why — by reason</h6><table class="table table-sm" data-export="<?= $k === 'free' ? 'Free goods by reason' : 'Wastage by reason' ?>"><thead><tr><th>Reason</th><th class="num">Times</th><th class="num">Qty</th><?php if ($seeCost): ?><th class="num">Cost</th><?php endif; ?><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php foreach ($byReason as $r): ?><tr><td><a href="<?= url('admin/stock/issues.php?kind=' . $k . '&reason=' . urlencode($r['reason']) . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to'])) ?>"><?= e($r['reason']) ?></a></td>
        <td class="num"><?= (int) $r['n'] ?></td><td class="num"><?= qty_fmt($r['qty']) ?></td><?php if ($seeCost): ?><td class="num"><?= money($r['cost']) ?></td><?php endif; ?><td><?= $bar($seeCost ? $r['cost'] : $r['qty'], $maxR) ?></td></tr><?php endforeach; ?>
      <?php if (!$byReason): ?><tr><td colspan="5" class="text-muted text-center">Nothing in this period</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($k === 'free'): ?>
    <div class="col-lg-7"><h6>Which shop got it</h6><table class="table table-sm" data-export="Free goods by shop"><thead><tr><th>Shop / customer</th><th class="num">Times</th><th class="num">Qty</th><?php if ($seeCost): ?><th class="num">Cost</th><?php endif; ?><th>Why</th></tr></thead><tbody>
      <?php foreach ($byCust as $r): ?><tr><td><?= $r['customer_id'] ? '<a href="' . url('admin/stock/issues.php?kind=free&customer_id=' . $r['customer_id'] . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to'])) . '">' . e($r['name']) . '</a>' : e($r['name']) ?></td>
        <td class="num"><?= (int) $r['n'] ?></td><td class="num"><?= qty_fmt($r['qty']) ?></td><?php if ($seeCost): ?><td class="num"><?= money($r['cost']) ?></td><?php endif; ?><td class="small"><?= e($r['reasons']) ?></td></tr><?php endforeach; ?>
      <?php if (!$byCust): ?><tr><td colspan="5" class="text-muted text-center">Nothing in this period</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php endif; ?>
    <div class="<?= $k === 'free' ? 'col-12' : 'col-lg-7' ?>"><h6>By <?= strtolower(biz('item')) ?></h6><table class="table table-sm" data-export="<?= $k === 'free' ? 'Free goods by item' : 'Wastage by item' ?>"><thead><tr><th><?= biz('item') ?></th><th class="num">Qty</th><?php if ($seeCost): ?><th class="num">Cost</th><?php endif; ?><th>Reasons</th></tr></thead><tbody>
      <?php foreach ($byItem as $r): ?><tr><td><a href="<?= url('admin/items/ledger.php?id=' . (int) $r['item_id']) ?>"><?= e($r['name']) ?></a></td><td class="num"><?= qty_fmt($r['qty']) ?> <small class="text-muted"><?= e($r['unit']) ?></small></td>
        <?php if ($seeCost): ?><td class="num"><?= money($r['cost']) ?></td><?php endif; ?><td class="small"><?= e($r['reasons']) ?></td></tr><?php endforeach; ?>
      <?php if (!$byItem): ?><tr><td colspan="4" class="text-muted text-center">Nothing in this period</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>

<?php else: /* expiry */
    $within = max(7, min(365, (int) (get('within') ?: 60)));
    $limit = date('Y-m-d', strtotime("+$within days"));
    $rows = all("SELECT pi.*, p.bill_no, p.bill_date, p.supplier_id, s.name AS sup, i.stock_qty, i.unit, i.name AS item_name
                 FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id JOIN items i ON i.id = pi.item_id LEFT JOIN suppliers s ON s.id = p.supplier_id
                 WHERE pi.expiry_date IS NOT NULL AND pi.expiry_date <= ? AND i.stock_qty > 0 ORDER BY pi.expiry_date, i.name", [$limit]);
    // stock is sold oldest first, so a batch can still be on the shelf only if the newer purchases do not cover the stock in hand
    $out = [];
    foreach ($rows as $r) {
        $newer = (float) scalar("SELECT COALESCE(SUM(pi.qty + pi.free_qty),0) FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                                 WHERE pi.item_id = ? AND (p.bill_date > ? OR (p.bill_date = ? AND pi.id > ?))", [$r['item_id'], $r['bill_date'], $r['bill_date'], $r['id']]);
        $left = min((float) $r['qty'] + (float) $r['free_qty'], (float) $r['stock_qty'] - $newer);
        if ($left <= 0.0005) continue;
        $r['left'] = $left;
        $out[] = $r;
    }
    $t = today();
    ?>
  <form class="row g-2 align-items-end mb-3 d-print-none"><input type="hidden" name="tab" value="expiry">
    <div class="col-auto"><label class="form-label">Expired or expiring within</label><select class="form-select" name="within" onchange="this.form.submit()">
      <?php foreach ([15, 30, 60, 90, 180] as $d): ?><option value="<?= $d ?>" <?= $within === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?></select></div>
  </form>
  <p class="small text-muted">From the expiry dates typed on purchase entries. "Probably left" assumes the oldest stock is sold first. Sell these first, return them to the supplier, or record them as wastage.</p>
  <div class="table-responsive"><table class="table table-sm" data-export="Expiring stock">
    <thead><tr><th><?= biz('item') ?></th><th>Batch</th><th>Expiry</th><th class="num">Probably left</th><th>Bought from</th><th class="no-sort d-print-none text-nowrap">Action</th></tr></thead><tbody>
    <?php foreach ($out as $r): $exp = $r['expiry_date'] < $t; $dl = (int) round((strtotime($r['expiry_date']) - strtotime($t)) / 86400); ?>
      <tr class="<?= $exp ? 'table-danger' : ($dl <= 15 ? 'table-warning' : '') ?>">
        <td><a href="<?= url('admin/items/ledger.php?id=' . (int) $r['item_id']) ?>"><?= e($r['item_name']) ?></a></td>
        <td class="small"><?= e($r['batch_no'] ?: '—') ?></td>
        <td class="text-nowrap" data-sort="<?= e($r['expiry_date']) ?>"><?= date('d-M-Y', strtotime($r['expiry_date'])) ?><br><small class="<?= $exp ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= $exp ? 'expired ' . abs($dl) . ' days ago' : 'in ' . $dl . ' days' ?></small></td>
        <td class="num fw-semibold"><?= qty_fmt($r['left']) ?> <small><?= e($r['unit']) ?></small></td>
        <td class="small"><a href="<?= url('admin/purchases/view.php?id=' . $r['purchase_id']) ?>"><?= e($r['sup']) ?> · <?= e($r['bill_no'] ?: '#' . $r['purchase_id']) ?></a><br><?= date('d-M-Y', strtotime($r['bill_date'])) ?></td>
        <td class="text-nowrap d-print-none">
          <?php if (can('purchases.return')): ?><a class="btn btn-sm btn-outline-danger" href="<?= url('admin/purchases/return.php?purchase_id=' . $r['purchase_id']) ?>" title="Return to supplier"><i class="bi bi-arrow-return-left"></i></a><?php endif; ?>
          <?php if (can('stock.waste')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('admin/stock/issues.php?kind=waste') ?>" title="Record as wastage"><i class="bi bi-trash3"></i></a><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$out): ?><tr><td colspan="6" class="text-center text-muted py-3">Nothing expired or expiring within <?= $within ?> days<?= scalar("SELECT 1 FROM purchase_items WHERE expiry_date IS NOT NULL LIMIT 1") ? '' : ' — type expiry dates on purchase entries to use this' ?>.</td></tr><?php endif; ?>
  </tbody></table></div>
<?php endif; ?>
</div></div>
<?php $FOOT_JS ??= rk_scripts(); require_once __DIR__ . '/../../includes/footer.php'; ?>
