<?php
// One group quotation: the order sheet on screen, PDF with GST / without GST, edit, copy for another month, delete.
$PAGE_TITLE = 'Group Quotation';
$NAV = 'gquotes';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/group_quote.php';
need_feature('group_quotes', 'Group Quotations');   // Enterprise only
need('quotes.view');

$id = (int) get('id');
$G = gq_ready() ? gq_load($id) : null;
if (!$G) { flash('Group quotation not found', 'danger'); redirect('admin/quotations/groups.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'delete') {
        need('quotes.edit');
        gq_delete($id);
        flash('Group quotation ' . e($G['gq']['quote_no']) . ' deleted.', 'warning');
        redirect('admin/quotations/groups.php');
    }
}
$g = $G['gq']; $P = $G['parties']; $T = $G['totals'];
$wGst = get('gst', '1') !== '0';   // screen view: with GST unless asked
$amt = $wGst ? 'in' : 'ex';
$pdf = fn(bool $gst, bool $dl = false) => url('admin/quotations/group_pdf.php?id=' . $id . '&gst=' . ($gst ? 1 : 0) . ($dl ? '&dl=1' : ''));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><?= e($g['title']) ?> <span class="text-muted fs-6">· <?= e(date('F Y', strtotime($g['order_month']))) ?> · <?= e($g['quote_no']) ?></span></h4>
    <div class="small text-muted"><?= count($P) ?> customer<?= count($P) > 1 ? 's' : '' ?>: <?= e(implode(', ', array_column($P, 'name'))) ?> · <?= count($G['lines']) ?> products</div></div>
  <div class="d-flex flex-wrap gap-2">
    <div class="btn-group"><a class="btn btn-success" target="_blank" href="<?= $pdf(true) ?>"><i class="bi bi-file-earmark-pdf"></i> PDF with GST</a>
      <a class="btn btn-outline-success" href="<?= $pdf(true, true) ?>" title="Download"><i class="bi bi-download"></i></a></div>
    <div class="btn-group"><a class="btn btn-primary" target="_blank" href="<?= $pdf(false) ?>"><i class="bi bi-file-earmark-pdf"></i> PDF without GST</a>
      <a class="btn btn-outline-primary" href="<?= $pdf(false, true) ?>" title="Download"><i class="bi bi-download"></i></a></div>
    <?php if (can('quotes.edit')): ?><a class="btn btn-outline-primary" href="<?= url('admin/quotations/group_edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <?php if (can('quotes.create')): ?><a class="btn btn-outline-secondary" href="<?= url('admin/quotations/group_edit.php?copy=' . $id) ?>" title="New group quotation with the same customers, products, prices and quantities — change what you need"><i class="bi bi-copy"></i> Clone</a><?php endif; ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <?php foreach ($P as $p): ?>
  <div class="col-6 col-md-3 col-xl-2"><div class="card stat-card mb-0 gq-card" style="--gq:<?= $p['colour'] ?>;--gqd:<?= $p['colour_dark'] ?>"><div class="card-body">
    <div class="stat-label"><?= e($p['name']) ?><?= $p['customer_id'] ? ' <a href="' . url('admin/customers/view.php?id=' . $p['customer_id']) . '" class="small"><i class="bi bi-box-arrow-up-right"></i></a>' : '' ?></div>
    <div class="stat-value">₹<?= gq_rs($T['amount_' . $amt][$p['id']]) ?></div>
    <div class="small text-muted"><?= gq_num($T['units'][$p['id']]) ?> units · <?= $wGst ? 'incl.' : 'excl.' ?> GST</div></div></div></div>
  <?php endforeach; ?>
  <div class="col-6 col-md-3 col-xl-2"><div class="card stat-card mb-0"><div class="card-body">
    <div class="stat-label">All customers</div><div class="stat-value">₹<?= gq_rs($T['all_' . $amt]) ?></div>
    <div class="small text-muted"><?= gq_num($T['all_units']) ?> units</div></div></div></div>
</div>

<div class="card"><div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
  <span class="fw-semibold">Order sheet</span>
  <div class="btn-group btn-group-sm">
    <a class="btn <?= $wGst ? 'btn-primary' : 'btn-outline-primary' ?>" href="?id=<?= $id ?>&gst=1">With GST</a>
    <a class="btn <?= $wGst ? 'btn-outline-primary' : 'btn-primary' ?>" href="?id=<?= $id ?>&gst=0">Without GST</a></div>
</div>
<div class="table-responsive"><table class="table table-sm table-bordered mb-0 gq-sheet" data-no-sort data-no-pager>
  <thead>
    <tr><th>S. No.</th><th>Product</th><th>Nett quantity</th><th>Amount per pack</th>
      <?php foreach ($P as $p): ?><th class="gq-c" style="--gq:<?= $p['colour'] ?>;--gqd:<?= $p['colour_dark'] ?>"><?= e($p['name']) ?></th><?php endforeach; ?>
      <th>Qty</th><th>Packs</th>
      <?php foreach ($P as $p): ?><th class="num gq-c" style="--gq:<?= $p['colour'] ?>;--gqd:<?= $p['colour_dark'] ?>"><?= e($p['name']) ?></th><?php endforeach; ?></tr>
    <tr class="gq-tot"><td colspan="4"></td>
      <?php foreach ($P as $p): ?><td><?= gq_num($T['units'][$p['id']]) ?></td><?php endforeach; ?>
      <td><?= gq_num($T['all_units']) ?></td><td></td>
      <?php foreach ($P as $p): ?><td class="num"><?= gq_rs($T['amount_' . $amt][$p['id']]) ?></td><?php endforeach; ?></tr>
  </thead>
  <tbody>
  <?php foreach ($G['lines'] as $n => $l): $r = $wGst ? $l['rate_in'] : (float) $l['rate']; ?>
    <tr><td><?= $n + 1 ?></td><td class="text-start"><?= e($l['product']) ?></td><td><?= e($l['pack_size']) ?></td>
      <td class="gq-rate num" title="<?= gq_num($l['per_unit']) ?> packs per <?= e(strtolower($l['unit'])) ?> · GST <?= gq_num($l['gst_rate']) ?>%"><?= number_format($r, abs($r - round($r)) < 0.005 ? 0 : 2) ?></td>
      <?php foreach ($P as $p): $u = $l['qty'][$p['id']]; ?><td class="gq-c" style="--gq:<?= $p['colour'] ?>;--gqd:<?= $p['colour_dark'] ?>"><?= $u > 0 ? gq_num($u) : '' ?></td><?php endforeach; ?>
      <td class="gq-units"><?= $l['units'] > 0 ? gq_num($l['units']) : '' ?></td><td><?= e(gq_unit_label($l['unit'], $l['units'])) ?></td>
      <?php foreach ($P as $p): $a = $l['by_party'][$p['id']][$amt]; ?><td class="num gq-c" style="--gq:<?= $p['colour'] ?>;--gqd:<?= $p['colour_dark'] ?>"><?= $a > 0.005 ? gq_rs($a) : '' ?></td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php if ($g['notes']): ?><div class="card-body py-2 small"><?= nl2br(e($g['notes'])) ?></div><?php endif; ?>
</div>
<?php if (can('quotes.edit')): ?>
<form method="post" class="mt-3" onsubmit="return confirm('Delete <?= e($g['quote_no']) ?>?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete">
  <button class="btn btn-sm btn-link text-danger p-0"><i class="bi bi-trash3"></i> Delete this group quotation</button></form>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
