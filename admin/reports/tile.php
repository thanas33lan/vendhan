<?php
/**
 * The report behind a dashboard tile (?kind=sales|collected|profit|gst|dues|purchases|expenses|stock|low|out): the same
 * figures as the app's (includes/tile_reports.php). ?dl=xlsx|pdf downloads it, ?dl=pdf&view=1 opens it to print.
 */
if (isset($_GET['dl'])) {   // a file: no page around it
    require_once __DIR__ . '/../../includes/auth.php';
    require_once __DIR__ . '/../../includes/functions.php';
    require_login();
    need('reports.export');
}
$PAGE_TITLE = 'Report';
$NAV = 'dashboard';
if (!isset($_GET['dl'])) require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/tile_reports.php';
require_once __DIR__ . '/../../includes/report_kit.php';
party_guard_shop_wide();

$kind = (string) get('kind', 'sales');
if (!isset(TILE_KINDS[$kind])) $kind = 'sales';
if (!tile_report_allowed($kind)) {
    if (isset($_GET['dl'])) error_page(403, 'No access', 'Your login may not open this report.', error_links(false), 'lock');
    flash('Your login may not open this report. Ask the admin.', 'danger'); redirect('admin/index.php');
}
$D = date_range('month');
$from = $D['from'] ?: (string) scalar("SELECT LEAST(COALESCE((SELECT MIN(invoice_date) FROM invoices WHERE account_only = 0), CURDATE()), COALESCE((SELECT MIN(bill_date) FROM purchases), CURDATE()), COALESCE((SELECT MIN(spent_on) FROM expenses), CURDATE()))");
$to = $D['to'] ?: today();
if (isset($_GET['dl'])) tile_send(tile_report($kind, $from, $to, TILE_ROWS_MAX), get('dl') === 'xlsx' ? 'xlsx' : 'pdf', (bool) get('view'));

$R = tile_report($kind, $from, $to, 1000);
$qs = fn(array $x = []) => url('admin/reports/tile.php?' . http_build_query($x + ['kind' => $kind] + ($R['dated'] ? ['from' => $D['from'], 'to' => $D['to']] : [])));
$val = fn($v, $f) => ($f === 'money' ? '₹' : '') . tile_fmt($v, $f);
$link = fn($go) => !$go ? '' : match ($go[0]) {
    'bill'     => can('bills.view') ? url('admin/invoices/view.php?id=' . $go[1]) : '',
    'customer' => can('customers.view') ? url('admin/customers/view.php?id=' . $go[1]) : '',
    'purchase' => can('purchases.view') ? url('admin/purchases/view.php?id=' . $go[1]) : '',
    'item'     => can('items.view') ? url('admin/items/view.php?id=' . $go[1]) : '',
    default    => '',
};
$pct = $R['prev'] && (float) $R['prev']['total'] > 0 ? round(($R['total'] - $R['prev']['total']) / $R['prev']['total'] * 100) : null;
$hero = ['collected' => 'good', 'dues' => 'due', 'expenses' => 'due', 'out' => 'due', 'profit' => 'violet', 'purchases' => 'violet'][$kind] ?? '';
$hasChart = $R['trend'] && count($R['trend']) > 1;
$presets = [];
foreach (['Today' => ['today', 'today'], 'Yesterday' => ['-1 day', '-1 day'], 'This week' => ['monday this week', 'today'], 'This month' => [date('Y-m-01'), 'today'],
          'Last month' => ['first day of last month', 'last day of last month'], 'This year' => [substr(fin_year_full(today()), 0, 4) . '-04-01', 'today']] as $l => [$f, $t])
    $presets[$l] = [date('Y-m-d', strtotime($f)), date('Y-m-d', strtotime($t))];
$max = max([0.01, ...array_map(fn($x) => abs((float) $x['v']), $R['split'])]);
$splitFmt = in_array($R['fmt'], ['money'], true) ? 'money' : 'int';
?>
<script>window.RK_META = <?= rk_json(['company' => company_name(), 'period' => tile_period_text($R), 'report' => $R['title']]) ?>;</script>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 d-print-none">
  <h4 class="mb-0"><?= e($R['title']) ?></h4>
  <?php if (can('reports.export')): ?>
  <div class="dropdown">
    <button class="btn btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download"></i> Download</button>
    <ul class="dropdown-menu dropdown-menu-end">
      <li><a class="dropdown-item" href="<?= e($qs(['dl' => 'xlsx'])) ?>"><i class="bi bi-file-earmark-excel text-success me-2"></i>Excel</a></li>
      <li><a class="dropdown-item" href="<?= e($qs(['dl' => 'pdf'])) ?>"><i class="bi bi-file-earmark-pdf text-danger me-2"></i>PDF</a></li>
      <?php if ($hasChart): ?><li><button type="button" class="dropdown-item" data-rk-chart="trChart" data-k="image"><i class="bi bi-image text-primary me-2"></i>Chart image</button></li><?php endif; ?>
      <li><a class="dropdown-item" target="_blank" href="<?= e($qs(['dl' => 'pdf', 'view' => 1])) ?>"><i class="bi bi-printer me-2"></i>Print</a></li>
      <li><button type="button" class="dropdown-item" id="trShare"><i class="bi bi-share me-2"></i>Share</button></li>
    </ul>
  </div>
  <?php endif; ?>
</div>
<nav class="tr-kinds ua-chips mb-3 d-print-none" aria-label="Reports">
  <?php foreach (tile_report_kinds() as $k): ?><a class="<?= $k === $kind ? 'on' : '' ?>" <?= $k === $kind ? 'aria-current="page" ' : '' ?>href="<?= e(url('admin/reports/tile.php?' . http_build_query(['kind' => $k] + (isset($_GET['from']) ? ['from' => $D['from'], 'to' => $D['to']] : [])))) ?>"><i class="bi <?= TILE_KINDS[$k][1] ?>"></i> <?= e(TILE_KINDS[$k][0]) ?></a><?php endforeach; ?>
</nav>
<?php if ($R['dated']): ?>
<div class="card mb-3 d-print-none"><div class="card-body py-3 d-flex flex-wrap align-items-end gap-3">
  <div class="ua-chips me-auto"><?php foreach ($presets as $l => [$f, $t]): ?><a class="<?= $D['from'] === $f && $D['to'] === $t ? 'on' : '' ?>" href="<?= e($qs(['from' => $f, 'to' => $t])) ?>"><?= $l ?></a><?php endforeach; ?></div>
  <form class="row g-2 align-items-end"><input type="hidden" name="kind" value="<?= e($kind) ?>"><?= date_range_field($D, 'Other dates') ?></form>
</div></div>
<?php endif; ?>

<div class="row g-3 mb-3">
  <div class="<?= $hasChart ? 'col-lg-4' : 'col-12' ?>"><div class="ua-hero <?= $hero ?> h-100 d-flex flex-column justify-content-center">
    <div class="lab"><i class="bi <?= $R['icon'] ?>"></i> <?= e(tile_period_text($R)) ?></div>
    <div class="val" <?= in_array($R['fmt'], ['money', 'int'], true) ? 'data-ua-count="' . e((string) $R['total']) . '" data-fmt="' . $R['fmt'] . '"' : '' ?>><?= e($val($R['total'], $R['fmt'])) ?></div>
    <?php if ($R['sub'] !== ''): ?><div class="sub"><?= e($R['sub']) ?></div><?php endif; ?>
    <?php if ($R['prev']): ?><div class="mt-3"><?php if ($pct !== null): ?><span class="tr-badge"><i class="bi bi-arrow-<?= $pct >= 0 ? 'up' : 'down' ?>-right"></i><?= abs($pct) ?>% <?= $pct >= 0 ? 'more' : 'less' ?></span><?php endif; ?>
      <div class="sub mt-1"><?= date('d M', strtotime($R['prev']['from'])) ?> – <?= date('d M', strtotime($R['prev']['to'])) ?>: <?= e($val($R['prev']['total'], $R['fmt'])) ?></div></div><?php endif; ?>
  </div></div>
  <?php if ($hasChart): ?><div class="col-lg-8"><div class="card h-100 mb-0"><div class="card-body"><div class="rk-chart" id="trChart" style="min-height:260px"></div></div></div></div><?php endif; ?>
</div>
<?php if ($R['cards']): ?><div class="tr-cards mb-3">
  <?php foreach ($R['cards'] as [$l, $v, $f]): ?><div class="card mb-0"><div class="card-body py-3"><div class="small text-muted"><?= e($l) ?></div><div class="fs-5 fw-bold num text-start"><?= e($val($v, $f)) ?></div></div></div><?php endforeach; ?>
</div><?php endif; ?>

<div class="row g-3">
  <?php if ($R['split']): ?><div class="col-lg-4 order-lg-2"><div class="card mb-0"><div class="card-body"><h6 class="mb-3"><?= e($R['split_title']) ?></h6><div class="tr-split">
    <?php foreach ($R['split'] as $i => $x): ?><div><div class="ln"><span><?= e($x['name']) ?></span><b class="text-nowrap"><?= e($val($x['v'], $splitFmt)) ?></b></div><div class="tr-bar"><i style="width:<?= round(max(0, $x['v']) / $max * 100, 1) ?>%;animation-delay:<?= $i * 50 ?>ms"></i></div></div><?php endforeach; ?>
  </div></div></div></div><?php endif; ?>
  <div class="<?= $R['split'] ? 'col-lg-8 order-lg-1' : 'col-12' ?>"><div class="card mb-0">
    <div class="card-body d-flex flex-wrap align-items-center gap-2 py-3"><h6 class="mb-0 me-auto"><?= number_format($R['count']) ?> <?= $R['count'] === 1 ? 'entry' : 'entries' ?></h6>
      <input type="search" class="form-control d-print-none" style="max-width:260px" placeholder="Search" aria-label="Search" data-ua-find="#trRows tr" data-none="#trNone"></div>
    <div class="table-responsive"><table class="table table-hover mb-0">
      <thead><tr><?php foreach ($R['cols'] as [$k, $l, $f]): ?><th<?= in_array($f, ['money', 'qty', 'pct', 'int'], true) ? ' class="num"' : '' ?>><?= e($l) ?></th><?php endforeach; ?></tr></thead>
      <tbody id="trRows">
      <?php foreach ($R['rows'] as $r): $h = $link($r['go'] ?? null); ?><tr data-find="<?= e(mb_strtolower(implode(' ', array_filter(array_map(fn($c) => $c[2] === 'text' ? (string) $r[$c[0]] : '', $R['cols']))))) ?>">
        <?php foreach ($R['cols'] as $i => [$k, , $f]): $n = in_array($f, ['money', 'qty', 'pct', 'int'], true); $t = e(tile_fmt($r[$k], $f)); ?><td class="<?= $n ? 'num' : '' ?><?= $k === 'v' ? ' fw-semibold' : '' ?><?= $f === 'date' ? ' text-nowrap' : '' ?>"><?= $i === 0 && $h !== '' ? '<a class="fw-semibold" href="' . e($h) . '">' . $t . '</a>' : $t ?></td><?php endforeach; ?></tr><?php endforeach; ?>
      </tbody></table></div>
    <div class="text-center text-muted py-4" id="trNone"<?= $R['rows'] ? ' hidden' : '' ?>><?= $R['rows'] ? 'Nothing found' : 'Nothing in this period' ?></div>
    <?php if ($R['count'] > count($R['rows'])): ?><div class="small text-muted text-center py-2">The first <?= count($R['rows']) ?> are shown. Excel and PDF have them all.</div><?php endif; ?>
    <?php if ($R['note'] !== ''): ?><div class="small text-muted px-3 pb-3"><?= e($R['note']) ?></div><?php endif; ?>
  </div></div>
</div>
<?php
$FOOT_JS = rk_scripts() . '<script>(() => {
  ' . ($hasChart ? 'rkChart("trChart", ' . rk_json($R['title']) . ', { chart: { type: "' . (count($R['trend']) > 31 ? 'area' : 'bar') . '", height: 270 }, money: ' . ($R['fmt'] === 'money' ? 'true' : 'false') . ', plotOptions: { bar: { columnWidth: "58%", borderRadius: 5 } },
    series: [{ name: ' . rk_json($R['title']) . ', data: ' . rk_json(array_map('floatval', $R['trend'])) . ' }], xaxis: { categories: ' . rk_json($R['labels']) . ', labels: { rotate: -45, hideOverlappingLabels: true } } });' : '') . '
  const b = document.getElementById("trShare"); if (!b) return;
  const file = ' . rk_json($qs(['dl' => 'pdf'])) . ', name = ' . rk_json(tile_file_name($R, 'pdf')) . ', text = ' . rk_json($R['title'] . ' · ' . tile_period_text($R) . ': ' . $val($R['total'], $R['fmt']) . ' · ' . company_name()) . ';
  b.onclick = async () => {
    try {
      const f = new File([await (await fetch(file, { credentials: "same-origin" })).blob()], name, { type: "application/pdf" });
      if (navigator.canShare && navigator.canShare({ files: [f] })) { await navigator.share({ files: [f], text }); return; }
    } catch (e) { if (e.name === "AbortError") return; }
    window.open("https://wa.me/?text=" + encodeURIComponent(text), "_blank");
  };
})();</script>';
require_once __DIR__ . '/../../includes/footer.php'; ?>
