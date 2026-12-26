<?php
/** Phones for service, or warranty claims (V075): new requests from the website, work in progress, ready and finished ones. */
$PAGE_TITLE = 'Service';
$NAV = 'service';
require_once __DIR__ . '/../../includes/header.php';
need('service.view');
if (!service_on()) { echo '<div class="alert alert-info">' . (service_ready() ? 'Warranty claims are switched off. Switch them on in Settings → Company & Invoice ("Warranty claims"), or "Mobile phones: IMEI numbers" for a mobile phone shop.' : 'Run the database update (V075) first.') . '</div>'; require __DIR__ . '/../../includes/footer.php'; exit; }

$f = (string) get('f'); $q = trim((string) get('q'));
if ($f !== 'all' && !isset(SERVICE_STATUS[$f])) $f = '';
$kind = service_kind(); $two = count(service_kinds()) > 1 ? '&kind=' . $kind : '';   // ?kind= was read in header.php
$rows = service_jobs($U, $f, $q, 300, $kind);
$n = service_counts($U, $kind);
$open = array_sum(array_intersect_key($n, array_flip(SERVICE_OPEN)));
$tabs = ['' => ['Open', $open]] + array_combine(array_keys(SERVICE_STATUS), array_map(fn($s) => [service_status($s)[0], 0], array_keys(SERVICE_STATUS))) + ['all' => ['All', array_sum($n)]];
foreach ($n as $k => $c) if (isset($tabs[$k])) $tabs[$k][1] = $c;
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi <?= service_w('icon') ?>"></i> <?= $kind === 'warranty' ? 'Warranty claims' : 'Service jobs' ?></h4>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" class="btn btn-outline-primary" data-ua-open="#svcLinks"><i class="bi bi-link-45deg"></i> Customer pages</button>
    <?php if (can('service.manage')): ?><a class="btn btn-primary" href="<?= url('admin/service/edit.php?kind=' . $kind) ?>"><i class="bi bi-plus-lg"></i> <?= service_w('new') ?></a><?php endif; ?>
  </div>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
  <?php foreach ($tabs as $k => [$l, $c]): if ($c === 0 && $k !== $f && !in_array($k, ['', 'all'], true)) continue; ?>
    <a class="btn btn-sm <?= $f === (string) $k && $q === '' ? 'btn-primary' : ($k === 'requested' ? 'btn-outline-primary' : 'btn-outline-secondary') ?>" href="?f=<?= $k . $two ?>"><?= e($l) ?> <span class="badge bg-light text-dark ms-1"><?= $c ?></span></a>
  <?php endforeach; ?>
</div>
<form class="mb-3" style="max-width:460px"><?php if ($two): ?><input type="hidden" name="kind" value="<?= $kind ?>"><?php endif; ?><div class="input-group"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Name, phone, tracking code, serial number or product" aria-label="Search">
  <button class="btn btn-outline-primary" aria-label="Search"><i class="bi bi-search"></i></button></div></form>
<div class="card"><div class="table-responsive">
  <table class="table table-hover align-middle mb-0">
    <thead><tr><th>Tracking code</th><th>Customer</th><th><?= service_w('thing') ?></th><th><?= service_w('need') ?></th><th>Received</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $j): [$sl, $si, $sc] = service_status($j['status'], $j['kind']); $late = $j['promised_on'] && $j['promised_on'] < today() && in_array($j['status'], SERVICE_WORK, true); ?>
      <tr>
        <td><a class="fw-semibold font-monospace" href="<?= url('admin/service/view.php?id=' . $j['id']) ?>" data-no-tr><?= e(service_code_show($j['track_code'])) ?></a><div class="small text-muted" data-no-tr><?= e($j['job_no']) ?><?= $j['source'] === 'web' ? ' · website' : '' ?></div></td>
        <td data-no-tr><?= e($j['cust_name']) ?><div class="small text-muted"><?= e($j['cust_phone']) ?></div></td>
        <td data-no-tr><?= e(service_device($j)) ?><?= $j['imei'] ? '<div class="small text-muted">' . e($j['imei']) . '</div>' : '' ?><?php if ($j['kind'] === 'warranty' && $j['warranty_until']): ?><div class="small <?= warranty_state($j['warranty_until'], substr($j['received_at'] ?: $j['created_at'], 0, 10)) === 'over' ? 'text-danger' : 'text-success' ?>"><?= warranty_state($j['warranty_until'], substr($j['received_at'] ?: $j['created_at'], 0, 10)) === 'over' ? 'Warranty over since' : 'Warranty until' ?> <?= date('d-M-Y', strtotime($j['warranty_until'])) ?></div><?php endif; ?></td>
        <td><?= e($j['service_need']) ?></td>
        <td><?= date_ago($j['received_at'] ?: $j['created_at']) ?><?php if ($late): ?><div class="small text-danger">Expected <?= date('d-M', strtotime($j['promised_on'])) ?></div><?php endif; ?></td>
        <td><span class="badge bg-<?= $sc ?><?= $sc === 'warning' || $sc === 'info' ? ' text-dark' : '' ?>"><i class="bi <?= $si ?>"></i> <?= e($sl) ?></span></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4"><?= $q !== '' ? 'Nothing found' : 'Nothing here yet' ?></td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php ob_start(); ?>
<p class="small text-muted">Share these addresses with your customers. They are also linked on your website.<?= $two ? ' A tracking code of a phone or a claim works on both tracking pages.' : '' ?></p>
<?php foreach (service_links() as $u => $l): $u = service_public_url($u); ?>
  <label class="form-label small mb-1"><?= $l ?></label>
  <div class="input-group mb-3"><input class="form-control" readonly value="<?= e($u) ?>" data-no-tr onclick="this.select()"><a class="btn btn-outline-primary" href="<?= e($u) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open</a></div>
<?php endforeach; ?>
<?= ua_modal('svcLinks', 'Customer pages', (string) ob_get_clean()) ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
