<?php
/**
 * Route collection → Rank (V064): route users ranked for a period (default this month) — score out of 100 from
 * collection % (verified ÷ due at the start), visit % (visited ÷ planned; leave days do not count), overdue reduced
 * and proof quality (verified ÷ verified + sent back). Weights: Settings → Route collection. Tie → higher total collected.
 */
$PAGE_TITLE = 'Route Rank';
$NAV = 'route_rank';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/route_tracking.php';
need('route.rank');

if (!rt_ready()) {
    echo '<div class="alert alert-warning">The rank needs the database update (migration V064). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$R = date_range('month');
$from = $R['from'] ?: date('Y-m-01'); $to = $R['to'] ?: today();
$rows = route_rank($from, $to);
$w = rt_weights();
$pct = fn(float $x) => (int) round($x * 100) . '%';
$bar = fn(float $x, string $cls) => '<div class="progress" style="height:5px"><div class="progress-bar ' . $cls . '" style="width:' . (int) round($x * 100) . '%"></div></div>';
?>
<form class="row g-2 align-items-end mb-3" method="get">
  <div class="col-auto me-auto"><h4 class="mb-0"><i class="bi bi-trophy"></i> Route rank</h4>
    <div class="text-muted small">Score out of 100 · collection <?= $w[0] ?> · visits <?= $w[1] ?> · overdue <?= $w[2] ?> · proof <?= $w[3] ?></div></div>
  <?= date_range_field($R, 'Period') ?>
</form>
<?php if (!$rows): ?><div class="alert alert-info">No route users yet.</div><?php else: ?>
<div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th style="width:50px">#</th><th>Route user</th><th class="text-end">Score</th><th style="min-width:130px">Collection</th><th style="min-width:130px">Visits</th>
    <th style="min-width:130px">Overdue reduced</th><th style="min-width:130px">Proof</th><th class="text-end">Collected</th></tr></thead><tbody>
  <?php foreach ($rows as $r): $p = $r['parts']; ?><tr>
    <td class="fw-bold"><?= $r['rank'] ?></td>
    <td class="fw-semibold"><?= e($r['name']) ?></td>
    <td class="text-end fs-5 fw-bold"><?= e((string) $r['score']) ?></td>
    <td><?= $pct($p['collection']) ?> <span class="small text-muted"><?= inr($r['verified']) ?> of <?= inr($r['due_start']) ?></span><?= $bar($p['collection'], 'bg-success') ?></td>
    <td><?= $pct($p['visits']) ?> <span class="small text-muted"><?= $r['visited'] ?> of <?= $r['planned'] ?></span><?= $bar($p['visits'], 'bg-primary') ?></td>
    <td><?= $pct($p['overdue']) ?> <span class="small text-muted"><?= inr($r['overdue_start']) ?> → <?= inr($r['overdue_end']) ?></span><?= $bar($p['overdue'], 'bg-warning') ?></td>
    <td><?= $pct($p['proof']) ?> <span class="small text-muted"><?= $r['n_verified'] ?> ok · <?= $r['n_rejected'] ?> sent back</span><?= $bar($p['proof'], 'bg-info') ?></td>
    <td class="text-end"><?= inr($r['total']) ?></td>
  </tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
