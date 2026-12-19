<?php
// Day bills: one GST invoice per day merging all receipts (26A, 26B …) to DIRECT CUSTOMERS. See includes/day_bill.php.
$PAGE_TITLE = 'Day Bills';
$NAV = 'daybills';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/day_bill.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'close') {
    need('daybills.close');
    $db = one("SELECT * FROM day_bills WHERE id = ?", [(int) post('id')]);
    if ($db && $db['status'] === 'open') {
        $st = close_day_bill((int) $db['id'], (int) $U['id']);
        flash($st === 'closed'
            ? 'Day closed — GST bill ' . $db['invoice_no'] . ' made for all receipts of ' . date('d-M-Y', strtotime($db['bill_date'])) . '.'
            : 'Day closed with no receipts — number ' . $db['invoice_no'] . ' is void.', $st === 'closed' ? 'success' : 'warning');
    }
    redirect('admin/invoices/day_bills.php' . ($db ? '?id=' . $db['id'] : ''));
}
if ($n = close_stale_day_bills(today(), (int) $U['id'])) flash("Closed $n earlier day bill" . ($n > 1 ? 's' : '') . '.', 'info');

$directId = direct_customer_id();
$one = get('id') ? one("SELECT * FROM day_bills WHERE id = ?", [(int) get('id')]) : null;
$R = date_range('7d');
$list = all("SELECT d.*, COUNT(v.id) receipts, COALESCE(SUM(v.total),0) total, COALESCE(SUM(v.taxable_value),0) taxable,
                    COALESCE(SUM(v.cgst + v.sgst + v.igst),0) gst
             FROM day_bills d LEFT JOIN invoices v ON v.day_bill_id = d.id
             WHERE d.bill_date BETWEEN ? AND ? GROUP BY d.id ORDER BY d.bill_date DESC, d.id DESC", [$R['sql_from'], $R['sql_to']]);
$badge = fn($s) => ['open' => 'warning', 'closed' => 'success', 'void' => 'secondary'][$s] ?? 'secondary';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Day Bills <span class="text-muted fs-6">· one GST bill per day for direct customers</span></h4>
  <div>
    <a class="btn btn-outline-secondary" href="<?= url('admin/invoices/index.php') ?>"><i class="bi bi-list"></i> All Bills</a>
    <?php if ($directId): ?><a class="btn btn-primary" href="<?= url('admin/invoices/edit.php?customer_id=' . $directId) ?>"><i class="bi bi-plus-lg"></i> Direct Sale</a><?php endif; ?>
  </div>
</div>
<?php if (!$directId): ?>
<div class="alert alert-warning">No customer named <strong>DIRECT CUSTOMERS</strong> exists — create it to use day bills.</div>
<?php endif; ?>
<div class="alert alert-light border small">
  Bills for <strong>DIRECT CUSTOMERS</strong> are printed as receipts <strong>VEN…/26A, 26B, 26C …</strong>. The plain number
  (<strong>VEN…/26</strong>) is kept for that day's GST bill, which merges all its receipts when the day is closed.
  Other customers' bills meanwhile take the next number. A day left open is closed automatically when billing starts on a later date.
</div>

<?php if ($one):
  $rec = day_bill_receipts((int) $one['id']);
  $t = fn($k) => array_sum(array_column($rec, $k));
?>
<div class="card mb-3 border-<?= $badge($one['status']) ?>"><div class="card-body">
  <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
    <div>
      <h5 class="mb-1"><?= e($one['invoice_no']) ?> <span class="badge bg-<?= $badge($one['status']) ?>"><?= e($one['status']) ?></span></h5>
      <div class="text-muted small">Date <?= date('d-M-Y', strtotime($one['bill_date'])) ?> · <?= count($rec) ?> receipt<?= count($rec) === 1 ? '' : 's' ?>
        <?= $one['closed_at'] ? ' · closed ' . date('d-M-Y h:i A', strtotime($one['closed_at'])) . ($one['auto_closed'] ? ' (automatically)' : '') : '' ?></div>
    </div>
    <div class="d-flex gap-1 flex-wrap">
      <?php if ($rec): ?>
      <a class="btn btn-outline-danger" target="_blank" href="<?= url('admin/invoices/day_bill_pdf.php?id=' . $one['id']) ?>"><i class="bi bi-file-earmark-pdf"></i> <?= $one['status'] === 'open' ? 'Preview GST Bill' : 'GST Bill PDF' ?></a>
      <a class="btn btn-outline-danger" href="<?= url('admin/invoices/day_bill_pdf.php?id=' . $one['id'] . '&dl=1') ?>" title="Download"><i class="bi bi-download"></i></a>
      <?php endif; ?>
      <?php if ($one['status'] === 'open' && can('daybills.close')): ?>
      <form method="post" class="d-inline" onsubmit="return confirm('Close <?= e(date('d-M-Y', strtotime($one['bill_date']))) ?> and make the GST bill <?= e($one['invoice_no']) ?> from <?= count($rec) ?> receipt(s)? Later direct sales today will start a new day bill.')">
        <?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="id" value="<?= $one['id'] ?>">
        <button class="btn btn-success"><i class="bi bi-check2-circle"></i> Close day &amp; make GST bill</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive mt-3"><table class="table table-sm mb-0">
    <thead><tr><th>Receipt</th><th>Time</th><th>Customer</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th class="num">Paid</th><th>Mode</th></tr></thead>
    <tbody>
    <?php foreach (bills_with_due($rec) as $r): ?>
      <tr><td><a href="<?= url('admin/invoices/view.php?id=' . $r['id']) ?>" class="fw-semibold"><?= e($r['invoice_no']) ?></a></td>
        <td><?= date('h:i A', strtotime($r['created_at'])) ?></td>
        <td><?php if ($r['customer_id'] && (int) $r['customer_id'] !== $directId): ?><a href="<?= url('admin/customers/view.php?id=' . $r['customer_id']) ?>"><?= e($r['customer_name']) ?></a><?php else: ?><?= e($r['customer_name']) ?><?php endif; ?><?php if (!empty($r['customer_note'])): ?><br><small class="text-muted"><?= e($r['customer_note']) ?></small><?php endif; ?></td>
        <td class="num"><?= money($r['taxable_value']) ?></td><td class="num"><?= money($r['cgst'] + $r['sgst'] + $r['igst']) ?></td>
        <td class="num fw-semibold"><?= money($r['total']) ?></td><td class="num"><?= money(invoice_paid_total((int) $r['id']) + $r['on_account']) ?></td>
        <td><?= e($r['payment_mode']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$rec): ?><tr><td colspan="8" class="text-center text-muted py-3">No receipts</td></tr><?php endif; ?>
    </tbody>
    <?php if ($rec): ?><tfoot><tr class="fw-bold"><td colspan="3">Day bill total</td><td class="num"><?= money($t('taxable_value')) ?></td>
      <td class="num"><?= money($t('cgst') + $t('sgst') + $t('igst')) ?></td><td class="num"><?= money($t('total')) ?></td><td colspan="2"></td></tr></tfoot><?php endif; ?>
  </table></div>
</div></div>
<?php endif; ?>

<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
</form></div></div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>GST Bill No.</th><th>Date</th><th class="num">Receipts</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Total</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $d): ?>
      <tr class="<?= $one && $one['id'] == $d['id'] ? 'table-active' : '' ?>">
        <td><a class="fw-semibold" href="<?= url('admin/invoices/day_bills.php?id=' . $d['id']) ?>"><?= e($d['invoice_no']) ?></a></td>
        <td><?= date('d-M-Y', strtotime($d['bill_date'])) ?></td>
        <td class="num"><?= (int) $d['receipts'] ?></td>
        <td class="num"><?= money($d['taxable']) ?></td><td class="num"><?= money($d['gst']) ?></td>
        <td class="num fw-semibold"><?= money($d['total']) ?></td>
        <td><span class="badge bg-<?= $badge($d['status']) ?>"><?= e($d['status']) ?></span><?= $d['auto_closed'] ? ' <small class="text-muted">auto</small>' : '' ?></td>
        <td class="text-end text-nowrap">
          <?php if ($d['receipts']): ?><a class="btn btn-sm btn-outline-danger" target="_blank" href="<?= url('admin/invoices/day_bill_pdf.php?id=' . $d['id']) ?>" title="GST bill PDF"><i class="bi bi-file-earmark-pdf"></i></a><?php endif; ?>
          <a class="btn btn-sm btn-outline-primary" href="<?= url('admin/invoices/day_bills.php?id=' . $d['id']) ?>"><i class="bi bi-eye"></i></a>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="8" class="text-center text-muted py-4">No day bills in range</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
