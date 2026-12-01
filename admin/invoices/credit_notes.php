<?php
// Sales returns (credit notes): what came back, from whom, on which bill, how much, refunded or off the due.
$PAGE_TITLE = 'Sales Returns';
$NAV = 'creditnotes';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/credit_notes.php';

if (!credit_notes_ready()) {
    echo '<div class="alert alert-warning">Sales returns need the database update (migration V035). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$R = date_range('all');
$cid = (int) get('customer_id');
$w = ['cn.note_date BETWEEN ? AND ?']; $p = [$R['sql_from'], $R['sql_to']];
if ($cid) { $w[] = 'cn.customer_id = ?'; $p[] = $cid; }
if (($q = trim((string) get('q'))) !== '') { $w[] = '(cn.note_no LIKE ? OR cn.customer_name LIKE ? OR i.invoice_no LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
$rows = all("SELECT cn.*, i.invoice_no FROM credit_notes cn LEFT JOIN invoices i ON i.id = cn.invoice_id
             WHERE " . implode(' AND ', $w) . " ORDER BY cn.note_date DESC, cn.id DESC LIMIT 500", $p);
$lines = $rows ? all("SELECT * FROM credit_note_items WHERE credit_note_id IN (" . implode(',', array_map('intval', array_column($rows, 'id'))) . ") ORDER BY id") : [];
$by = [];
foreach ($lines as $l) $by[(int) $l['credit_note_id']][] = $l;
$refunded = array_sum(array_map(fn($r) => $r['refund_mode'] !== null ? (float) $r['total'] : 0, $rows));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-arrow-counterclockwise"></i> Sales Returns <span class="text-muted fs-6">· credit notes</span></h4>
  <?php if (can('creditnotes.create')): ?><a class="btn btn-warning" href="<?= url('admin/invoices/credit_note.php') ?>"><i class="bi bi-plus-lg"></i> New sales return</a><?php endif; ?>
</div>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="CN no., customer, bill no."></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col text-end small text-muted"><?= count($rows) ?> return<?= count($rows) === 1 ? '' : 's' ?> · total <?= inr(array_sum(array_column($rows, 'total'))) ?>
    <?= $refunded > 0 ? ' · refunded ' . inr($refunded) : '' ?></div>
</form></div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>Date</th><th>Credit Note</th><th>Customer</th><th>Against bill</th><th><?= biz('items') ?> returned</th><th>Reason</th><th>Settled</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="text-nowrap" data-sort="<?= e($r['note_date']) ?>"><?= date('d-M-Y', strtotime($r['note_date'])) ?></td>
        <td><a href="<?= url('admin/invoices/credit_note.php?id=' . $r['id']) ?>"><?= e($r['note_no']) ?></a></td>
        <td><?= $r['customer_id'] ? '<a href="' . url('admin/customers/view.php?id=' . $r['customer_id']) . '">' . e($r['customer_name']) . '</a>' : e($r['customer_name']) ?></td>
        <td><?= $r['invoice_id'] ? '<a href="' . url('admin/invoices/view.php?id=' . $r['invoice_id']) . '">' . e($r['invoice_no'] ?: '#' . $r['invoice_id']) . '</a>' : '<span class="text-muted">—</span>' ?></td>
        <td class="small"><?php foreach ($by[(int) $r['id']] ?? [] as $l): ?><div><?= e($l['description']) ?> <strong>× <?= qty_fmt($l['qty']) ?></strong></div><?php endforeach; ?>
          <?= $r['restock'] ? '' : '<span class="badge badge-soft-danger">not back in stock</span>' ?></td>
        <td class="small"><?= e($r['reason']) ?><?= $r['note'] ? '<br><span class="text-muted">' . e($r['note']) . '</span>' : '' ?></td>
        <td class="small"><?= $r['refund_mode'] !== null ? 'Refunded · ' . e($r['refund_mode']) : 'Off the due' ?></td>
        <td class="num"><?= money($r['total']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No sales returns in this period.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
