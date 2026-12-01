<?php
// Monthly GST report for the accountant / auditor: sales & purchase registers GST-wise, rate & HSN summaries,
// Excel + PDF downloads, and one PDF of all the month's sales GST bills (made on demand, never kept on disk).
$PAGE_TITLE = 'GST Monthly';
$NAV = 'gstmonth';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/gst_report.php';

close_stale_day_bills(today(), (int) $U['id']);   // past days' day bills are final before they are reported
// "GST filed up to": bills dated in a filed month become late bills (…/12LT001), reported in the current month instead
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'filed_upto') {
    $f = (string) post('filed_upto');
    if ($f === '' || (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $f) && $f < date('Y-m'))) {
        save_setting('gst_filed_upto', $f);
        flash($f === '' ? 'No month is marked as GST filed now.' : 'GST marked as filed up to ' . date('F Y', strtotime($f . '-01'))
              . '. New bills dated in these months become late bills, reported in the month they are entered.');
    } else {
        flash('Choose a month before this month.', 'danger');
    }
    redirect('admin/reports/gst_month.php?month=' . urlencode((string) get('month')));
}
$M = gst_month(get('month'));
$filedUpto = gst_filed_upto();
$sales = gst_sales_register($M['from'], $M['to']);
$lateN = count(array_filter($sales, fn($r) => $r['late']));
$purch = gst_purchase_register($M['from'], $M['to']);
$st = gst_totals($sales); $pt = gst_totals($purch);
$rateS = gst_rate_summary('sales', $M['from'], $M['to']);
$rateP = gst_rate_summary('purchase', $M['from'], $M['to']);
$hsn = gst_hsn_summary($M['from'], $M['to']);
$open = array_values(array_filter($sales, fn($r) => $r['open']));
$noGstin = count(array_filter($purch, fn($r) => $r['gstin'] === ''));
$noBillNo = count(array_filter($purch, fn($r) => $r['bill_no'] === ''));
require_once APP_ROOT . '/includes/gstr.php';
$cnT = gst_totals(gstr_credit_notes($M['from'], $M['to']));   // sales returns lower the tax on sales
$dnT = gst_totals(gstr_debit_notes($M['from'], $M['to']));    // purchase returns lower the input credit
$net = ($st['tax'] - $cnT['tax']) - ($pt['tax'] - $dnT['tax']);
$x = fn($w, $dl = false) => url('admin/reports/gst_export.php?month=' . $M['ym'] . '&what=' . $w . ($dl ? '&dl=1' : ''));
$d = fn($v) => date('d-M-Y', strtotime($v));
$prev = date('Y-m', strtotime($M['from'] . ' -1 month'));
$next = date('Y-m', strtotime($M['from'] . ' +1 month'));
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h4 class="mb-0">GST Monthly Report <span class="text-muted fs-6">· sales &amp; purchase GST-wise, for the accountant</span></h4>
  <form class="d-flex align-items-center gap-1">
    <a class="btn btn-outline-secondary" href="?month=<?= $prev ?>" title="Previous month"><i class="bi bi-chevron-left"></i></a>
    <input type="month" name="month" class="form-control" value="<?= e($M['ym']) ?>" onchange="this.form.submit()" style="width:170px">
    <a class="btn btn-outline-secondary <?= $next > date('Y-m') ? 'disabled' : '' ?>" href="?month=<?= $next ?>" title="Next month"><i class="bi bi-chevron-right"></i></a>
  </form>
</div>

<div class="card mb-3"><div class="card-body py-2"><form method="post" class="d-flex flex-wrap align-items-center gap-2">
  <?= csrf_field() ?><input type="hidden" name="action" value="filed_upto">
  <label class="fw-semibold mb-0" for="filedUpto"><i class="bi bi-lock"></i> GST return filed up to</label>
  <input type="month" class="form-control form-control-sm" style="width:170px" name="filed_upto" id="filedUpto" value="<?= e($filedUpto) ?>" max="<?= date('Y-m', strtotime('first day of last month')) ?>">
  <button class="btn btn-sm btn-outline-primary">Save</button>
  <span class="small text-muted">A bill dated in a filed month gets its own number after that date's last bill (e.g. …/12<b>LT001</b>) and goes in the
    <b><?= date('F Y', strtotime(gst_late_period() . '-01')) ?></b> report as a previous-period bill. Filed months never change.</span>
</form></div></div>

<?php if ($filedUpto !== '' && $M['ym'] <= $filedUpto): ?>
<div class="alert alert-secondary small"><i class="bi bi-lock-fill"></i> <?= e($M['label']) ?> is marked as <b>filed</b>. Bills dated in it from now on are
  reported in the month they are entered, so these figures stay as filed.</div>
<?php endif; ?>
<?php if ($lateN): ?>
<div class="alert alert-info small"><i class="bi bi-clock-history"></i> <?= $lateN ?> previous-period bill<?= $lateN > 1 ? 's' : '' ?> (late bill<?= $lateN > 1 ? 's' : '' ?> dated in an earlier, filed month)
  <?= $lateN > 1 ? 'are' : 'is' ?> included in <?= e($M['label']) ?> — listed at the end of the sales register. Report them in this month's GSTR-1 (tax paid with interest, as your accountant advises).</div>
<?php endif; ?>
<?php if ($open): ?>
<div class="alert alert-warning">
  The day bill <?php foreach ($open as $o): ?><a class="fw-semibold" href="<?= url('admin/invoices/day_bills.php?id=' . $o['id']) ?>"><?= e($o['invoice_no']) ?></a> <?php endforeach; ?>
  is still open, so its GST bill is not final. Close the day before sending the bills to the auditor.
</div>
<?php endif; ?>
<?php if ($noGstin || $noBillNo): ?>
<div class="alert alert-warning small mb-3">
  <?= $noGstin ? "$noGstin purchase bill" . ($noGstin > 1 ? 's have' : ' has') . ' no supplier GSTIN' : '' ?><?= $noGstin && $noBillNo ? ' and ' : '' ?><?= $noBillNo ? "$noBillNo ha" . ($noBillNo > 1 ? 've' : 's') . ' no invoice number' : '' ?>
  — input tax credit needs both. Add them on the supplier / purchase (marked <span class="text-danger">missing</span> below).
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Sales (<?= count($sales) ?> bills)</div><div class="stat-value"><?= inr($st['value']) ?></div><div class="small text-muted">Taxable <?= inr($st['taxable']) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Output GST</div><div class="stat-value"><?= inr($st['tax']) ?></div><div class="small text-muted">C <?= money($st['cgst']) ?> · S <?= money($st['sgst']) ?><?= $st['igst'] ? ' · I ' . money($st['igst']) : '' ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Input GST (<?= count($purch) ?> purchases)</div><div class="stat-value"><?= inr($pt['tax']) ?></div><div class="small text-muted">Value <?= inr($pt['value']) ?> · Taxable <?= inr($pt['taxable']) ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label"><?= $net >= 0 ? 'Net GST payable' : 'Excess input credit' ?></div><div class="stat-value <?= $net >= 0 ? 'text-danger' : 'text-success' ?>"><?= inr(abs($net)) ?></div><div class="small text-muted">Output − input<?= $cnT['tax'] || $dnT['tax'] ? ', after credit notes ' . inr($cnT['tax']) . ' and purchase returns ' . inr($dnT['tax']) : '' ?>, before any earlier credit · <a href="<?= url('admin/reports/gstr.php?month=' . $M['ym']) ?>">GSTR-1 / 3B →</a></div></div></div></div>
</div>

<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
  <span class="fw-semibold me-1">Send to accountant:</span>
  <a class="btn btn-outline-danger" href="<?= $x('report_pdf', true) ?>"><i class="bi bi-file-earmark-pdf"></i> GST Report PDF</a>
  <a class="btn btn-outline-success" href="<?= $x('sales_csv') ?>"><i class="bi bi-file-earmark-excel"></i> Sales Excel</a>
  <a class="btn btn-outline-success" href="<?= $x('purchase_csv') ?>"><i class="bi bi-file-earmark-excel"></i> Purchase Excel</a>
  <a class="btn btn-outline-success" href="<?= $x('hsn_csv') ?>"><i class="bi bi-file-earmark-excel"></i> HSN Excel</a>
  <span class="vr mx-1"></span>
  <button type="button" class="btn btn-primary" id="gstZip" data-month="<?= e($M['ym']) ?>" onclick="gstZip(this)" title="Every file of <?= e($M['label']) ?> in one ZIP — Excel registers, GST report<?= can('reports.export') ? ', GSTR-1 / GSTR-3B' : '' ?> and the sales bills PDF (ticked bills). You can share it with the auditor as a link."><i class="bi bi-file-earmark-zip"></i> Download all (ZIP)</button>
  <?php if ($sales && !$open): ?>
  <a class="btn btn-danger" id="auditorPdf" href="<?= $x('bills_pdf', true) ?>" data-base="<?= $x('bills_pdf', true) ?>" data-month="<?= e($M['ym']) ?>" onclick="return auditorPdf(this)"><i class="bi bi-files"></i> Sales Bills PDF (auditor) · <span class="js-picked"><?= count($sales) ?></span> of <?= count($sales) ?></a>
  <?php else: ?>
  <button class="btn btn-danger" disabled title="<?= $sales ? 'Close the open day bill first' : 'No GST sales bills this month' ?>"><i class="bi bi-files"></i> Sales Bills PDF (auditor)</button>
  <?php endif; ?>
  <div class="small text-muted w-100">The auditor PDF has the full sales register of <?= e($M['label']) ?> first (every bill and the month's totals), then the bill copies
    <strong>ticked in the Sales tab</strong> (all by default). It is made in the background — watch it in <i class="bi bi-file-earmark-arrow-down"></i> <strong>Exports</strong> at the top, and keep working meanwhile —
    then downloads by itself. The server keeps it only until you clear it (at most one hour). <strong>Download all (ZIP)</strong> puts every file of the month
    in one ZIP; in Exports, <i class="bi bi-link-45deg"></i> <strong>Share a link with the auditor</strong> gives a secret link they can open without signing in (valid 7 days, stop it any time).</div>
</div></div>

<ul class="nav nav-tabs" role="tablist">
  <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tSales" type="button">Sales <span class="badge bg-secondary"><?= count($sales) ?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tPurch" type="button">Purchase <span class="badge bg-secondary"><?= count($purch) ?></span></button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tRate" type="button">Rate-wise</button></li>
  <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tHsn" type="button">HSN-wise</button></li>
</ul>
<div class="card border-top-0 rounded-0 rounded-bottom"><div class="tab-content">

  <div class="tab-pane fade show active" id="tSales"><div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th class="no-sort" style="width:1%"><input type="checkbox" class="form-check-input" id="pickAll" checked title="Tick / untick all bills for the auditor PDF"></th><th>GSTIN of buyer</th><th>Trade/Legal name</th><th>Invoice No.</th><th>Date</th><th>Type</th><th class="num">Invoice Value</th><th class="num">Taxable</th><th class="num">Central Tax</th><th class="num">State/UT Tax</th><th class="num">Integrated Tax</th></tr></thead>
      <tbody>
      <?php $lateShown = false; foreach ($sales as $r): if ($r['late'] && !$lateShown): $lateShown = true; ?>
        <tr class="table-warning"><td colspan="11" class="small fw-semibold"><i class="bi bi-clock-history"></i> Previous-period bills — dated in an earlier month whose return was already filed; reported in <?= e($M['label']) ?></td></tr>
      <?php endif; ?>
        <tr><td><input type="checkbox" class="form-check-input js-pick" value="<?= e(gst_row_key($r)) ?>" checked aria-label="Include <?= e($r['invoice_no']) ?> in the auditor PDF"></td>
          <td class="small"><?= e($r['gstin'] ?: '—') ?></td>
          <td><?= e($r['name']) ?><?php if ($r['legal_name'] && strcasecmp($r['legal_name'], $r['name'])): ?><div class="small text-muted"><?= e($r['legal_name']) ?></div><?php endif; ?>
            <?= $r['kind'] === 'day_bill' ? '<div class="small text-muted">Day bill · ' . $r['receipts'] . ' receipt' . ($r['receipts'] > 1 ? 's' : '') . '</div>' : '' ?></td>
          <td class="text-nowrap"><a class="fw-semibold" href="<?= $r['kind'] === 'day_bill' ? url('admin/invoices/day_bills.php?id=' . $r['id']) : url('admin/invoices/view.php?id=' . $r['id']) ?>"><?= e($r['invoice_no']) ?></a>
            <?= $r['open'] ? '<span class="badge bg-warning">open</span>' : '' ?></td>
          <td class="text-nowrap"><?= $d($r['date']) ?></td>
          <td><span class="badge bg-<?= $r['b2b'] ? 'primary' : 'light text-dark border' ?>"><?= $r['b2b'] ? 'B2B' : 'B2C' ?></span><?= $r['late'] ? ' <span class="badge bg-warning text-dark">late</span>' : '' ?></td>
          <td class="num fw-semibold"><?= money($r['value']) ?></td><td class="num"><?= money($r['taxable']) ?></td>
          <td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$sales): ?><tr><td colspan="11" class="text-center text-muted py-4">No GST sales bills in <?= e($M['label']) ?></td></tr><?php endif; ?>
      </tbody>
      <?php if ($sales): ?><tfoot>
        <?php foreach (gst_sales_subtotals($sales, $M['label']) as $lbl => $t): ?>
        <tr class="text-muted"><td colspan="6">Subtotal — <?= e($lbl) ?></td><td class="num"><?= money($t['value']) ?></td><td class="num"><?= money($t['taxable']) ?></td>
          <td class="num"><?= money($t['cgst']) ?></td><td class="num"><?= money($t['sgst']) ?></td><td class="num"><?= money($t['igst']) ?></td></tr>
        <?php endforeach; ?>
        <tr class="fw-bold"><td colspan="6">Total</td><td class="num"><?= money($st['value']) ?></td><td class="num"><?= money($st['taxable']) ?></td>
        <td class="num"><?= money($st['cgst']) ?></td><td class="num"><?= money($st['sgst']) ?></td><td class="num"><?= money($st['igst']) ?></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>

  <div class="tab-pane fade" id="tPurch"><div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>GSTIN of supplier</th><th>Trade/Legal name</th><th>Invoice number</th><th>Invoice Date</th><th class="num">Invoice Value</th><th class="num">Taxable Value</th><th class="num">Central Tax</th><th class="num">State/UT Tax</th><th class="num">Integrated Tax</th></tr></thead>
      <tbody>
      <?php foreach ($purch as $r): ?>
        <tr><td class="small"><?= $r['gstin'] !== '' ? e($r['gstin']) : '<span class="text-danger">missing</span>' ?></td><td><?= e($r['name']) ?></td>
          <td><a href="<?= url('admin/purchases/view.php?id=' . $r['id']) ?>"><?= $r['bill_no'] !== '' ? e($r['bill_no']) : '<span class="text-danger">missing</span>' ?></a></td>
          <td class="text-nowrap"><?= $d($r['date']) ?></td>
          <td class="num fw-semibold"><?= money($r['value']) ?></td><td class="num"><?= money($r['taxable']) ?></td>
          <td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$purch): ?><tr><td colspan="9" class="text-center text-muted py-4">No purchases entered for <?= e($M['label']) ?></td></tr><?php endif; ?>
      </tbody>
      <?php if ($purch): ?><tfoot><tr class="fw-bold"><td colspan="4">Total</td><td class="num"><?= money($pt['value']) ?></td><td class="num"><?= money($pt['taxable']) ?></td>
        <td class="num"><?= money($pt['cgst']) ?></td><td class="num"><?= money($pt['sgst']) ?></td><td class="num"><?= money($pt['igst']) ?></td></tr></tfoot><?php endif; ?>
    </table>
  </div></div>

  <div class="tab-pane fade" id="tRate"><div class="row g-0">
  <?php foreach (['Sales (output tax)' => $rateS, 'Purchases (input tax)' => $rateP] as $title => $rs): ?>
    <div class="col-lg-6"><div class="p-2 fw-semibold"><?= $title ?></div><div class="table-responsive"><table class="table table-sm mb-0">
      <thead><tr><th>GST Rate</th><th class="num">Taxable</th><th class="num">Central Tax</th><th class="num">State/UT Tax</th><th class="num">Integrated Tax</th></tr></thead>
      <tbody><?php foreach ($rs as $r): ?><tr><td><?= gst_rate_label($r['rate']) ?></td><td class="num"><?= money($r['taxable']) ?></td><td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr><?php endforeach; ?>
      <?php if (!$rs): ?><tr><td colspan="5" class="text-center text-muted py-3">None</td></tr><?php endif; ?></tbody>
      <?php if ($rs): ?><tfoot><tr class="fw-bold"><td>Total</td><?php foreach (['taxable', 'cgst', 'sgst', 'igst'] as $k): ?><td class="num"><?= money(array_sum(array_column($rs, $k))) ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
    </table></div></div>
  <?php endforeach; ?>
  </div></div>

  <div class="tab-pane fade" id="tHsn"><div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead><tr><th>HSN</th><th>UQC</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Total Value</th><th class="num">Taxable</th><th class="num">Central Tax</th><th class="num">State/UT Tax</th><th class="num">Integrated Tax</th></tr></thead>
      <tbody><?php foreach ($hsn as $r): ?>
        <tr><td><?= e($r['hsn']) ?></td><td><?= e(strtoupper($r['uqc'])) ?></td><td class="num"><?= rtrim(rtrim(number_format((float) $r['qty'], 2, '.', ''), '0'), '.') ?></td><td class="num"><?= gst_rate_label($r['rate']) ?></td>
          <td class="num"><?= money($r['value']) ?></td><td class="num"><?= money($r['taxable']) ?></td><td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$hsn): ?><tr><td colspan="9" class="text-center text-muted py-4">No GST sales</td></tr><?php endif; ?></tbody>
    </table>
  </div></div>

</div></div>
<script>
// auditor PDF: bill copies of the ticked bills (all ticked by default); the register in front always lists every bill
const picks = [...document.querySelectorAll('.js-pick')], pickAll = document.getElementById('pickAll');
function pickCount() {
  const n = picks.filter(c => c.checked).length;
  document.querySelectorAll('.js-picked').forEach(s => s.textContent = n);
  if (pickAll) { pickAll.checked = n === picks.length; pickAll.indeterminate = n > 0 && n < picks.length; }
  document.getElementById('auditorPdf')?.classList.toggle('disabled', n === 0);
}
picks.forEach(c => c.addEventListener('change', pickCount));
pickAll?.addEventListener('change', () => { picks.forEach(c => c.checked = pickAll.checked); pickCount(); });
function gstZip(b) {
  if (!window.Exports) return;
  Exports.start({ kind: 'gst_zip', month: b.dataset.month, skip: picks.filter(c => !c.checked).map(c => c.value).join(',') });
}
function auditorPdf(a) {
  const skip = picks.filter(c => !c.checked).map(c => c.value);
  if (skip.length === picks.length) return false;
  // made in the background with progress (top-bar Exports panel); the plain link below is the fallback
  if (window.Exports) { Exports.start({ kind: 'gst_bills', month: a.dataset.month, skip: skip.join(',') }); return false; }
  a.href = a.dataset.base + (skip.length ? '&skip=' + encodeURIComponent(skip.join(',')) : '');
  const html = a.innerHTML;
  a.classList.add('disabled'); a.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Making PDF…';
  setTimeout(() => { a.classList.remove('disabled'); a.innerHTML = html; }, 8000);
  return true;
}
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
