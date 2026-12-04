<?php
/**
 * AI usage — what this shop's AI features (bill reading, voice assistant backup) cost: this month, last month, and
 * every answer of the last 60 days. Numbers only (includes/ai.php, table ai_log). Billora companies also see their
 * monthly limit; a shop the provider switched off sees that.
 */
$PAGE_TITLE = 'AI usage';
$NAV = 'settings';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/ai.php';
need('settings.view');

$ready = ai_log_ready();
$thisM = date('Y-m'); $lastM = date('Y-m', strtotime('first day of -1 month'));
$tot = $ready ? ai_month_totals(2) : [];
$sum = function (string $m) use ($tot): array {
    $r = ['uses' => 0, 'in' => 0, 'out' => 0, 'usd' => 0.0];
    foreach ($tot[$m] ?? [] as $t) foreach ($r as $k => $_) $r[$k] += $t[$k];
    return $r;
};
[$used, $limit] = ai_limit_state();
$why = ai_blocked_reason();
$rows = $ready ? all("SELECT a.*, u.name uname FROM ai_log a LEFT JOIN users u ON u.id = a.user_id
                      WHERE a.install_id IS NULL AND a.created_at >= NOW() - INTERVAL 60 DAY ORDER BY a.id DESC LIMIT 300") : [];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-stars"></i> AI usage</h4>
    <div class="small text-muted">What the AI features cost this shop: reading supplier bills, and the voice assistant when its free reader needs help</div></div>
  <a class="btn btn-light" href="<?= url('admin/settings/index.php') ?>">← Settings</a>
</div>

<?php if (!$ready): ?>
  <div class="alert alert-warning">The AI usage table is not there yet — the database update (V049) has to run first.</div>
<?php else: ?>
<?php if ($why): ?><div class="alert alert-warning"><i class="bi bi-pause-circle"></i> <?= e($why) ?></div><?php endif; ?>

<div class="row g-2 mb-3">
  <?php foreach ([[$thisM, 'This month'], [$lastM, 'Last month']] as [$m, $label]): $s = $sum($m); ?>
  <div class="col-sm-6 col-lg-3"><div class="card h-100"><div class="card-body py-2">
    <div class="small text-muted"><?= $label ?> · <?= date('M Y', strtotime($m . '-01')) ?></div>
    <div class="fs-4 fw-semibold"><?= ai_money($s['usd']) ?></div>
    <div class="small text-muted"><?= $s['uses'] ?> AI answer<?= $s['uses'] === 1 ? '' : 's' ?> · <?= number_format($s['in'] + $s['out']) ?> tokens</div>
  </div></div></div>
  <?php endforeach; ?>
  <?php if ($limit !== null): $pct = $limit > 0 ? min(100, (int) round($used * 100 / $limit)) : 100; ?>
  <div class="col-lg-6"><div class="card h-100"><div class="card-body py-2">
    <div class="small text-muted">This month's AI readings</div>
    <div class="fs-4 fw-semibold"><?= $used ?> <span class="fs-6 text-muted">of <?= $limit ?></span></div>
    <div class="progress" style="height:6px"><div class="progress-bar <?= $pct >= 90 ? 'bg-danger' : ($pct >= 70 ? 'bg-warning' : '') ?>" style="width:<?= $pct ?>%"></div></div>
    <div class="small text-muted mt-1">Starts again on the 1st of next month.</div>
  </div></div></div>
  <?php endif; ?>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><strong>Every AI answer · last 60 days</strong>
  <span class="small text-muted">₹ at <?= rtrim(rtrim(number_format(AI_USD_INR, 2), '0'), '.') ?> per US$ · Anthropic may add GST to its bill</span></div>
<?php if (!$rows): ?>
  <div class="card-body text-muted">No AI use yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>When</th><th>What</th><th>By</th><th class="text-end">Tokens in</th><th class="text-end">Tokens out</th><th class="text-end">Cost</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="small text-nowrap"><?= e(date('d-M-Y h:i A', strtotime($r['created_at']))) ?></td>
      <td><?= e(AI_FEATURES[$r['feature']] ?? $r['feature']) ?>
        <?php if ($r['feature'] === 'bill_read' && $r['ref_id'] && can('purchases.scan')): ?><a class="small ms-1" href="<?= url('admin/purchases/scan_review.php?id=' . (int) $r['ref_id']) ?>">open</a><?php endif; ?></td>
      <td class="small"><?= e($r['uname'] ?: '—') ?></td>
      <td class="text-end small"><?= number_format((int) $r['input_tokens']) ?></td>
      <td class="text-end small"><?= number_format((int) $r['output_tokens']) ?></td>
      <td class="text-end"><?= ai_money((float) $r['cost_usd']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
