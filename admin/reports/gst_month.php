<?php
// Monthly GST report for the accountant / auditor: sales & purchase registers GST-wise, rate & HSN summaries,
// Excel + PDF downloads, and one PDF of all the month's sales GST bills (made on demand, never kept on disk).
$PAGE_TITLE = 'GST Monthly';
$NAV = 'gstmonth';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/gst_report.php';

close_stale_day_bills(today(), (int) $U['id']);   // past days' day bills are final before they are reported
$M = gst_month(get('month'));
$sales = gst_sales_register($M['from'], $M['to']);
$purch = gst_purchase_register($M['from'], $M['to']);
$st = gst_totals($sales); $pt = gst_totals($purch);
$rateS = gst_rate_summary('sales', $M['from'], $M['to']);
$rateP = gst_rate_summary('purchase', $M['from'], $M['to']);
$hsn = gst_hsn_summary($M['from'], $M['to']);
$open = array_values(array_filter($sales, fn($r) => $r['open']));
$noGstin = count(array_filter($purch, fn($r) => $r['gstin'] === ''));
$noBillNo = count(array_filter($purch, fn($r) => $r['bill_no'] === ''));
$net = $st['tax'] - $pt['tax'];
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
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label"><?= $net >= 0 ? 'Net GST payable' : 'Excess input credit' ?></div><div class="stat-value <?= $net >= 0 ? 'text-danger' : 'text-success' ?>"><?= inr(abs($net)) ?></div><div class="small text-muted">Output − input, before any earlier credit</div></div></div></div>
</div>

<div class="card mb-3"><div class="card-body d-flex flex-wrap gap-2 align-items-center">
  <span class="fw-semibold me-1">Send to accountant:</span>
  <a class="btn btn-outline-danger" target="_blank" href="<?= $x('report_pdf') ?>"><i class="bi bi-file-earmark-pdf"></i> GST Report PDF</a>
  <a class="btn btn-outline-success" href="<?= $x('sales_csv') ?>"><i class="bi bi-file-earmark-excel"></i> Sales Excel</a>
  <a class="btn btn-outline-success" href="<?= $x('purchase_csv') ?>"><i class="bi bi-file-earmark-excel"></i> Purchase Excel</a>
  <a class="btn btn-outline-success" href="<?= $x('hsn_csv') ?>"><i class="bi bi-file-earmark-excel"></i> HSN Excel</a>
  <span class="vr mx-1"></span>
  <?php if ($sales && !$open): ?>
  <a class="btn btn-danger" href="<?= $x('bills_pdf', true) ?>" onclick="this.classList.add('disabled');this.innerHTML='<span class=\'spinner-border spinner-border-sm\'></span> Making PDF…';setTimeout(()=>{this.classList.remove('disabled');this.innerHTML=this.dataset.html},8000)" data-html="<i class='bi bi-files'></i> All Sales Bills PDF (auditor)"><i class="bi bi-files"></i> All Sales Bills PDF (auditor)</a>
  <?php else: ?>
  <button class="btn btn-danger" disabled title="<?= $sales ? 'Close the open day bill first' : 'No GST sales bills this month' ?>"><i class="bi bi-files"></i> All Sales Bills PDF (auditor)</button>
  <?php endif; ?>
  <div class="small text-muted w-100">The auditor PDF has the sales register first, then all <?= count($sales) ?> GST bills of <?= e($M['label']) ?>. It is made when you click, downloaded to your computer, and is <strong>not kept on the server</strong>.</div>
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
      <thead><tr><th>GSTIN of buyer</th><th>Trade/Legal name</th><th>Invoice No.</th><th>Date</th><th>Type</th><th class="num">Invoice Value</th><th class="num">Taxable</th><th class="num">Central Tax</th><th class="num">State/UT Tax</th><th class="num">Integrated Tax</th></tr></thead>
      <tbody>
      <?php foreach ($sales as $r): ?>
        <tr><td class="small"><?= e($r['gstin'] ?: '—') ?></td>
          <td><?= e($r['name']) ?><?php if ($r['legal_name'] && strcasecmp($r['legal_name'], $r['name'])): ?><div class="small text-muted"><?= e($r['legal_name']) ?></div><?php endif; ?>
            <?= $r['kind'] === 'day_bill' ? '<div class="small text-muted">Day bill · ' . $r['receipts'] . ' receipt' . ($r['receipts'] > 1 ? 's' : '') . '</div>' : '' ?></td>
          <td class="text-nowrap"><a class="fw-semibold" href="<?= $r['kind'] === 'day_bill' ? url('admin/invoices/day_bills.php?id=' . $r['id']) : url('admin/invoices/view.php?id=' . $r['id']) ?>"><?= e($r['invoice_no']) ?></a>
            <?= $r['open'] ? '<span class="badge bg-warning">open</span>' : '' ?></td>
          <td class="text-nowrap"><?= $d($r['date']) ?></td>
          <td><span class="badge bg-<?= $r['b2b'] ? 'primary' : 'light text-dark border' ?>"><?= $r['b2b'] ? 'B2B' : 'B2C' ?></span></td>
          <td class="num fw-semibold"><?= money($r['value']) ?></td><td class="num"><?= money($r['taxable']) ?></td>
          <td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$sales): ?><tr><td colspan="10" class="text-center text-muted py-4">No GST sales bills in <?= e($M['label']) ?></td></tr><?php endif; ?>
      </tbody>
      <?php if ($sales): ?><tfoot><tr class="fw-bold"><td colspan="5">Total</td><td class="num"><?= money($st['value']) ?></td><td class="num"><?= money($st['taxable']) ?></td>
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
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
