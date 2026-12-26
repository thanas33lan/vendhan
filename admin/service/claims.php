<?php
/** Units at the company or distributor (V075): which number was given when, how long it is away, and what came back. */
$PAGE_TITLE = 'Sent to company';
$NAV = 'claims';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/warranty_ui.php';
need('service.view');
if (!service_on()) redirect('admin/service/index.php');
$MAY = can('service.manage');
$f = (string) get('f', 'out'); $q = trim((string) get('q')); $sup = (int) get('supplier');
if (!in_array($f, ['out', 'back', 'all'], true) && !isset(CLAIM_OUTCOMES[$f])) $f = 'out';
$here = 'admin/service/claims.php?f=' . $f . ($q !== '' ? '&q=' . urlencode($q) : '') . ($sup ? '&supplier=' . $sup : '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need('service.manage');
    try { claim_post((string) post('action'), null, $U); }
    catch (PDOException $e) { throw $e; }
    catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect($here);
}
$rows = claims_list($U, $f, $q, $sup); $n = claims_counts($U); $suppliers = claim_suppliers();
$tabs = ['out' => ['At the company', $n['out']]] + array_map(fn($o) => [$o[0], 0], CLAIM_OUTCOMES) + ['all' => ['All', $n['out'] + $n['back']]];
foreach (CLAIM_OUTCOMES as $k => $_) $tabs[$k][1] = $n[$k];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-truck"></i> Sent to company</h4>
  <?php if ($MAY): ?><button type="button" class="btn btn-primary" data-ua-open="#clSend"><i class="bi bi-plus-lg"></i> Send a unit</button><?php endif; ?>
</div>
<?php if ($n['late']): ?><div class="alert alert-warning py-2"><i class="bi bi-clock-history"></i> <?= $n['late'] === 1 ? 'One unit is' : $n['late'] . ' units are' ?> at the company for more than <?= CLAIM_LATE_DAYS ?> days.</div><?php endif; ?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <?php foreach ($tabs as $k => [$l, $c]): if (!$c && $k !== $f && !in_array($k, ['out', 'all'], true)) continue; ?>
    <a class="btn btn-sm <?= $f === $k && $q === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?f=<?= $k ?><?= $sup ? '&supplier=' . $sup : '' ?>"><?= e($l) ?> <span class="badge bg-light text-dark ms-1"><?= $c ?></span></a>
  <?php endforeach; ?>
</div>
<form class="row g-2 mb-3" style="max-width:760px"><input type="hidden" name="f" value="<?= e($q === '' ? $f : 'all') ?>">
  <div class="col-sm-6"><div class="input-group"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Serial number, product, company or customer" aria-label="Search"><button class="btn btn-outline-primary" aria-label="Search"><i class="bi bi-search"></i></button></div></div>
  <?php if ($suppliers): ?><div class="col-sm-5"><select class="form-select js-search" name="supplier" aria-label="Supplier" onchange="this.form.submit()" data-no-tr><option value="">All suppliers</option><?php foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>" <?= $sup === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?></form>
<div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Product</th><th>Serial number given</th><th>Company</th><th>Given on</th><th>What came back</th></tr></thead><tbody>
  <?php foreach ($rows as $c): ?><tr>
    <td data-no-tr><span class="fw-semibold"><?= e($c['product']) ?></span><div class="small text-muted"><?= e($c['claim_no']) ?><?php if ($c['job_id']): ?> · <a href="<?= url('admin/service/view.php?id=' . $c['job_id']) ?>"><?= e($c['cust_name'] . ' ' . $c['job_no']) ?></a><?php else: ?> · our stock<?php endif; ?></div></td>
    <td class="font-monospace" data-no-tr><?= e($c['serial_out'] ?? '—') ?></td>
    <td data-no-tr><?= e($c['company']) ?><?= $c['ref_no'] ? '<div class="small text-muted">' . e($c['ref_no']) . '</div>' : '' ?><?= $c['courier'] ? '<div class="small text-muted">' . e($c['courier']) . '</div>' : '' ?></td>
    <td><?= date('d-M-Y', strtotime($c['sent_on'])) ?><?= $c['note_out'] ? '<div class="small text-muted" data-no-tr>' . e($c['note_out']) . '</div>' : '' ?></td>
    <td><?= claim_result_html($c) ?>
      <?php if ($MAY): ?><div class="d-flex flex-wrap align-items-center gap-2 mt-1"><?php endif; ?><?php if ($MAY && !$c['back_on']): ?><button type="button" class="btn btn-sm btn-primary" data-ua-open="#clBack<?= $c['id'] ?>"><i class="bi bi-box-arrow-in-down"></i> It came back</button><?php endif; ?>
      <?php if ($MAY): ?><form method="post" class="d-inline" onsubmit="return confirm(<?= $c['back_on'] ? "'Mark it as still at the company? What came back is removed.'" : "'It was never sent? The entry is removed.'" ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $c['back_on'] ? 'claim_undo' : 'claim_off' ?>"><input type="hidden" name="claim" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-link p-0"><?= $c['back_on'] ? 'Correct this' : 'Was not sent' ?></button></form></div><?php endif; ?></td>
  </tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="5" class="text-center text-muted py-4"><?= $q !== '' ? 'Nothing found' : ($f === 'out' ? 'Nothing is at the company now' : 'Nothing here yet') ?></td></tr><?php endif; ?>
  </tbody></table></div></div>
<?php if ($MAY):
    foreach ($rows as $c) if (!$c['back_on']) echo ua_modal('clBack' . $c['id'], 'What came back?', claim_back_form($c));
    echo claim_back_js();
    echo ua_modal('clSend', 'Send a unit to the company', '<form method="post" id="clForm">' . csrf_field() . '<input type="hidden" name="action" value="claim_send"><input type="hidden" name="item_id">'
        . '<p class="small text-muted">For your own faulty stock. For a customer, open the job and send it from there, so the customer sees it too.</p><label class="form-label" for="wfQ">Find the unit</label>' . warranty_find_html()
        . '<div class="row g-3 my-1"><div class="col-sm-7"><label class="form-label">Product *</label><input class="form-control" name="product" maxlength="180" required></div><div class="col-sm-5"><label class="form-label">Serial number</label><input class="form-control" name="serial" maxlength="80"></div></div>'
        . claim_send_fields() . '<button class="btn btn-primary mt-3"><i class="bi bi-truck"></i> Save as sent</button></form>') . warranty_find_js(); ?>
<script>
(function () {
  const f = document.getElementById('clForm');
  f.product.addEventListener('input', () => { f.item_id.value = ''; });
  warrantyFind(u => { f.item_id.value = u.item_id || ''; f.product.value = u.product; f.serial.value = u.serial; if (u.supplier_id && [...f.supplier_id.options].some(o => +o.value === u.supplier_id)) { f.supplier_id.value = u.supplier_id; f.supplier_id.dispatchEvent(new Event('change')); } });
  f.addEventListener('submit', () => setTimeout(() => f.querySelectorAll('button').forEach(b => b.disabled = true)));
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
