<?php
$PAGE_TITLE = 'Quotations';
$NAV = 'quotations';
require_once __DIR__ . '/../../includes/header.php';

$status = get('status');
$w = ['1=1']; $p = [];
if (in_array($status, ['pending', 'accepted', 'rejected', 'converted'])) { $w[] = 'status = :s'; $p['s'] = $status; }
$rows = all("SELECT * FROM quotations WHERE " . implode(' AND ', $w) . " ORDER BY quote_date DESC, id DESC LIMIT 500", $p);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Quotations</h4>
  <div class="d-flex gap-2"><?php if (edition_has('group_quotes')): ?><a href="<?= url('admin/quotations/groups.php') ?>" class="btn btn-outline-primary" title="One price list for several customers"><i class="bi bi-grid-3x3-gap"></i> Group Quotations</a><?php endif; ?>
  <?php if (can('quotes.create')): ?><a href="<?= url('admin/quotations/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Quotation</a><?php endif; ?></div>
</div>
<div class="mb-3">
  <?php foreach (['' => 'All', 'pending' => 'Pending', 'accepted' => 'Accepted', 'converted' => 'Converted', 'rejected' => 'Rejected'] as $k => $lbl): ?>
    <a class="btn btn-sm <?= $status === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?status=<?= $k ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>No.</th><th>Date</th><th>Valid Until</th><th>Customer</th><th class="num">Total</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('admin/quotations/view.php?id=' . $r['id']) ?>" class="fw-semibold"><?= e($r['quote_no']) ?></a></td>
        <td><?= date('d-M-Y', strtotime($r['quote_date'])) ?></td>
        <td class="<?= $r['valid_until'] && $r['valid_until'] < today() && $r['status'] === 'pending' ? 'text-danger' : '' ?>"><?= $r['valid_until'] ? date('d-M-Y', strtotime($r['valid_until'])) : '—' ?></td>
        <td><?= e($r['customer_name']) ?></td>
        <td class="num"><?= money($r['total']) ?></td>
        <td><span class="badge bg-<?= ['pending' => 'warning text-dark', 'accepted' => 'info', 'converted' => 'success', 'rejected' => 'secondary'][$r['status']] ?>"><?= $r['status'] ?></span></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/quotations/view.php?id=' . $r['id']) ?>"><i class="bi bi-eye"></i></a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No quotations</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
