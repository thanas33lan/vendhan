<?php
// Day book: every bill, payment, purchase, return, expense and money entry of a day (or a date range), in the
// order they happened, with money in / out by mode and the totals of the day.
$PAGE_TITLE = 'Day Book';
$NAV = 'daybook';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/books.php';
need('reports.daybook');

$R = date_range('today');
$from = $R['sql_from']; $to = $R['sql_to'];
$cut = (strtotime($to) - strtotime($from)) / 86400 > 92;
if ($cut) $from = date('Y-m-d', strtotime($to . ' -92 days'));   // up to 3 months at a time
$kind = (string) get('kind');
$ev = money_events($from, $to, true);
$KINDS = ['sale' => 'Sales bills', 'sale_return' => 'Sales returns', 'receipt' => 'Payments received', 'paid_customer' => 'Paid to customers',
          'purchase' => 'Purchases', 'purchase_return' => 'Purchase returns', 'payment' => 'Paid to suppliers', 'received_supplier' => 'Received from suppliers',
          'expense' => 'Expenses', 'transfer' => 'Money entries'];
$T = ['sale' => 0, 'purchase' => 0, 'sale_return' => 0, 'purchase_return' => 0, 'expense' => 0];
$byMode = [];
foreach ($ev as $e) {
    if (isset($T[$e['kind']])) $T[$e['kind']] += $e['kind'] === 'expense' ? $e['out'] : abs($e['doc']);
    if ($e['in'] > 0 || $e['out'] > 0) {
        $m = $e['kind'] === 'transfer' ? 'Money entries' : ($e['mode'] ?: 'Cash');
        $byMode[$m] ??= ['in' => 0.0, 'out' => 0.0];
        $byMode[$m]['in'] += $e['in']; $byMode[$m]['out'] += $e['out'];
    }
}
ksort($byMode);
$shown = $kind !== '' ? array_values(array_filter($ev, fn($e) => $e['kind'] === $kind)) : $ev;
$in = array_sum(array_column($shown, 'in')); $out = array_sum(array_column($shown, 'out'));
$oneDay = $from === $to;
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 d-print-none">
  <div><h4 class="mb-0"><i class="bi bi-journal-text"></i> Day Book</h4><div class="small text-muted">Everything that happened, in order — bills, payments, purchases, returns, expenses</div></div>
  <div class="d-flex gap-1">
    <?php if ($oneDay): ?>
    <a class="btn btn-outline-secondary" href="?from=<?= date('Y-m-d', strtotime($from . ' -1 day')) ?>&to=<?= date('Y-m-d', strtotime($from . ' -1 day')) ?>" title="Previous day"><i class="bi bi-chevron-left"></i></a>
    <a class="btn btn-outline-secondary <?= $from >= today() ? 'disabled' : '' ?>" href="?from=<?= date('Y-m-d', strtotime($from . ' +1 day')) ?>&to=<?= date('Y-m-d', strtotime($from . ' +1 day')) ?>" title="Next day"><i class="bi bi-chevron-right"></i></a>
    <?php endif; ?>
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
  </div>
</div>
<div class="d-none d-print-block mb-2"><strong><?= e(company_name()) ?></strong> · Day Book · <?= e($R['label']) ?></div>
<div class="card mb-3 d-print-none"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <?= date_range_field($R) ?>
  <div class="col-auto"><label class="form-label">Show</label><select class="form-select" name="kind" onchange="this.form.submit()">
    <option value="">Everything</option><?php foreach ($KINDS as $k => $l): ?><option value="<?= $k ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col-12"><?= date_range_chips($R) ?></div>
</form></div></div>

<?php if ($cut): ?><div class="alert alert-info small py-2">The day book shows up to 3 months at a time — from <?= date('d-M-Y', strtotime($from)) ?>.</div><?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-md"><div class="card stat-card"><div class="card-body"><div class="stat-label">Sales</div><div class="stat-value"><?= inr($T['sale']) ?></div><?php if ($T['sale_return']): ?><div class="small text-muted">returns <?= inr($T['sale_return']) ?></div><?php endif; ?></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card"><div class="card-body"><div class="stat-label">Purchases</div><div class="stat-value"><?= inr($T['purchase']) ?></div><?php if ($T['purchase_return']): ?><div class="small text-muted">returns <?= inr($T['purchase_return']) ?></div><?php endif; ?></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card"><div class="card-body"><div class="stat-label">Expenses</div><div class="stat-value"><?= inr($T['expense']) ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card"><div class="card-body"><div class="stat-label">Money in</div><div class="stat-value text-success"><?= inr(array_sum(array_column($byMode, 'in'))) ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card"><div class="card-body"><div class="stat-label">Money out</div><div class="stat-value text-danger"><?= inr(array_sum(array_column($byMode, 'out'))) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-9"><div class="card"><div class="table-responsive">
    <table class="table table-sm table-hover mb-0" data-pager>
      <thead><tr><?php if (!$oneDay): ?><th>Date</th><?php endif; ?><th>Time</th><th>Particulars</th><th>Ref.</th><th>Party</th><th class="num">Bill / document</th><th class="num">Money in</th><th class="num">Money out</th><th>Mode</th></tr></thead>
      <tbody>
      <?php foreach ($shown as $e): ?>
        <tr>
          <?php if (!$oneDay): ?><td class="text-nowrap" data-sort="<?= e($e['date']) ?>"><?= date('d-M', strtotime($e['date'])) ?></td><?php endif; ?>
          <td class="text-nowrap small text-muted"><?= $e['at'] && substr((string) $e['at'], 0, 10) === $e['date'] ? date('h:i A', strtotime($e['at'])) : '' ?></td>
          <td><?= e($e['label']) ?></td>
          <td class="small"><?= $e['link'] ? '<a href="' . e(url($e['link'])) . '">' . e($e['ref'] ?: 'open') . '</a>' : e($e['ref']) ?></td>
          <td class="small"><?= e($e['party']) ?></td>
          <td class="num"><?= $e['doc'] ? money($e['doc']) : '' ?></td>
          <td class="num text-success"><?= $e['in'] > 0 ? money($e['in']) : '' ?></td>
          <td class="num text-danger"><?= $e['out'] > 0 ? money($e['out']) : '' ?></td>
          <td class="small"><?= e($e['mode']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$shown): ?><tr><td colspan="9" class="text-center text-muted py-4">Nothing recorded on <?= e($R['label']) ?>.</td></tr><?php endif; ?>
      </tbody>
      <?php if ($shown): ?><tfoot><tr class="fw-bold"><td colspan="<?= $oneDay ? 5 : 6 ?>" class="text-end">Total</td><td class="num text-success"><?= money($in) ?></td><td class="num text-danger"><?= money($out) ?></td><td></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div></div>
  <div class="col-xl-3"><div class="card"><div class="card-header fw-semibold">Money by mode</div><div class="table-responsive">
    <table class="table table-sm mb-0"><thead><tr><th>Mode</th><th class="num">In</th><th class="num">Out</th><th class="num">Net</th></tr></thead><tbody>
    <?php foreach ($byMode as $m => $v): ?><tr><td><?= e($m) ?></td><td class="num"><?= money($v['in']) ?></td><td class="num"><?= money($v['out']) ?></td><td class="num fw-semibold"><?= money($v['in'] - $v['out']) ?></td></tr><?php endforeach; ?>
    <?php if (!$byMode): ?><tr><td colspan="4" class="text-muted small">No money moved.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if (can('books.view') && books_ready()): ?><div class="card-footer small"><a href="<?= url('admin/books/index.php') ?>">Cash &amp; bank balances →</a></div><?php endif; ?></div></div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
