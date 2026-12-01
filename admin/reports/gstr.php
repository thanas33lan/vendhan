<?php
// GST returns for the month: GSTR-1 (sections as on the GST portal, CSV files for the offline tool) and GSTR-3B
// (tax on sales, input credit, what is left to pay in cash). ?month=YYYY-MM  &dl=gstr1 | gstr3b
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/gstr.php';
if (in_array($_GET['dl'] ?? '', ['gstr1', 'gstr3b'], true)) {
    require_login();
    need('reports.gst');
    need('reports.export');
    $M = gst_month($_GET['month'] ?? null);
    $co = preg_replace('/[^A-Za-z0-9]+/', '_', company_name());
    if ($_GET['dl'] === 'gstr1') {
        $bytes = gstr1_zip(gstr1_data($M));
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="GSTR1_' . $co . '_' . $M['ym'] . '.zip"');
        header('Cache-Control: private, no-store');
        exit($bytes);
    }
    $B = gstr3b_data($M);
    $rows = [['3.1(a) Outward taxable supplies', $B['out']['taxable'], $B['out']['igst'], $B['out']['cgst'], $B['out']['sgst']],
             ['3.1(c) Nil rated / exempted', $B['nil']['taxable'], 0, 0, 0]];
    foreach ($B['inter'] as $r) $rows[] = ['3.2 Unregistered persons — ' . gstr_pos($r['pos']), round($r['taxable'], 2), round($r['igst'], 2), '', ''];
    $rows[] = ['4(A)(5) All other ITC (purchases)', '', $B['purchases']['igst'], $B['purchases']['cgst'], $B['purchases']['sgst']];
    $rows[] = ['4(B)(2) ITC reversed (purchase returns)', '', $B['debit_notes']['igst'], $B['debit_notes']['cgst'], $B['debit_notes']['sgst']];
    $rows[] = ['4(C) Net ITC available', '', $B['itc']['igst'], $B['itc']['cgst'], $B['itc']['sgst']];
    $rows[] = ['Tax payable in cash', '', $B['cash']['igst'], $B['cash']['cgst'], $B['cash']['sgst']];
    $rows[] = ['Credit carried forward', '', $B['carry']['igst'], $B['carry']['cgst'], $B['carry']['sgst']];
    gst_send_csv('GSTR3B_' . $co . '_' . $M['ym'] . '.csv', ['Table', 'Taxable value', 'IGST', 'CGST', 'SGST'], $rows);
    exit;
}

$PAGE_TITLE = 'GST Returns';
$NAV = 'gstr';
require_once __DIR__ . '/../../includes/header.php';
need('reports.gst');
close_stale_day_bills(today(), (int) $U['id']);
$M = gst_month(get('month'));
$G = gstr1_data($M);
$B = gstr3b_data($M);
$tab = in_array(get('tab'), ['gstr1', 'gstr3b'], true) ? get('tab') : 'gstr1';
$prev = date('Y-m', strtotime($M['from'] . ' -1 month'));
$next = date('Y-m', strtotime($M['from'] . ' +1 month'));
$sumRows = fn(array $rows, string $k) => round(array_sum(array_column($rows, $k)), 2);
$tax = fn(array $r) => round(($r['cgst'] ?? 0) + ($r['sgst'] ?? 0) + ($r['igst'] ?? 0), 2);
$d = fn($v) => date('d-M-Y', strtotime($v));
$sections = [
    'b2b'   => ['4A · B2B invoices', 'Bills to customers with a GSTIN', $G['b2b']],
    'b2cl'  => ['5 · B2C (large)', 'Other-state bills above ₹1 lakh, no GSTIN', $G['b2cl']],
    'b2cs'  => ['7 · B2C (others)', 'All other bills without a GSTIN, by state and rate (less their credit notes)', $G['b2cs']],
    'cdnr'  => ['9B · Credit notes (registered)', 'Sales returns of customers with a GSTIN', $G['cdnr']],
    'cdnur' => ['9B · Credit notes (unregistered)', 'Sales returns of B2C large bills', $G['cdnur']],
];
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-bank"></i> GST Returns <span class="text-muted fs-6">· GSTR-1 &amp; GSTR-3B for <?= e($M['label']) ?></span></h4>
  <form class="d-flex align-items-center gap-1">
    <input type="hidden" name="tab" value="<?= e($tab) ?>">
    <a class="btn btn-outline-secondary" href="?tab=<?= $tab ?>&month=<?= $prev ?>" title="Previous month"><i class="bi bi-chevron-left"></i></a>
    <input type="month" name="month" class="form-control" value="<?= e($M['ym']) ?>" onchange="this.form.submit()" style="width:170px">
    <a class="btn btn-outline-secondary <?= $next > date('Y-m') ? 'disabled' : '' ?>" href="?tab=<?= $tab ?>&month=<?= $next ?>" title="Next month"><i class="bi bi-chevron-right"></i></a>
  </form>
</div>
<?php if ($G['open']): ?><div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> Day bill <?= e(implode(', ', array_column($G['open'], 'invoice_no'))) ?> is still open — its figures can still change.</div><?php endif; ?>
<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'gstr1' ? 'active' : '' ?>" href="?tab=gstr1&month=<?= $M['ym'] ?>">GSTR-1 <span class="text-muted small">sales</span></a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'gstr3b' ? 'active' : '' ?>" href="?tab=gstr3b&month=<?= $M['ym'] ?>">GSTR-3B <span class="text-muted small">summary &amp; tax to pay</span></a></li>
  <li class="nav-item ms-auto"><a class="nav-link" href="<?= url('admin/reports/gst_month.php?month=' . $M['ym']) ?>">GST Monthly (registers, auditor PDF) →</a></li>
</ul>

<?php if ($tab === 'gstr1'): ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <div class="small text-muted">Upload these in the GST portal's <b>Returns Offline Tool</b> (Import files → CSV), or type the totals in GSTR-1 online.</div>
  <?php if (can('reports.export')): ?><a class="btn btn-success" href="?dl=gstr1&month=<?= $M['ym'] ?>"><i class="bi bi-file-earmark-zip"></i> Download GSTR-1 files (CSV, ZIP)</a><?php endif; ?>
</div>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Section</th><th class="num">Rows</th><th class="num">Taxable value</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">Total tax</th></tr></thead>
  <tbody>
  <?php foreach ($sections as $k => [$title, $hint, $rows]): ?>
    <tr><td><a href="#s_<?= $k ?>"><?= e($title) ?></a><div class="small text-muted"><?= e($hint) ?></div></td><td class="num"><?= count($rows) ?></td>
      <td class="num"><?= money($sumRows($rows, 'taxable')) ?></td><td class="num"><?= money($sumRows($rows, 'igst')) ?></td><td class="num"><?= money($sumRows($rows, 'cgst')) ?></td>
      <td class="num"><?= money($sumRows($rows, 'sgst')) ?></td><td class="num fw-semibold"><?= money($sumRows($rows, 'igst') + $sumRows($rows, 'cgst') + $sumRows($rows, 'sgst')) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>

<?php foreach (['b2b', 'b2cl'] as $k): if (!$sections[$k][2]) continue; ?>
<h6 id="s_<?= $k ?>" class="mt-3"><?= e($sections[$k][0]) ?></h6>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0" data-pager>
  <thead><tr><?php if ($k === 'b2b'): ?><th>GSTIN</th><th>Receiver</th><?php endif; ?><th>Bill No.</th><th>Date</th><th class="num">Bill value</th><th>Place of supply</th><th class="num">Rate</th><th class="num">Taxable</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th></tr></thead>
  <tbody><?php foreach ($sections[$k][2] as $r): ?><tr>
    <?php if ($k === 'b2b'): ?><td class="text-nowrap"><?= e($r['gstin']) ?></td><td><?= e($r['name']) ?></td><?php endif; ?>
    <td class="text-nowrap"><?= e($r['invoice_no']) ?></td><td class="text-nowrap" data-sort="<?= e($r['date']) ?>"><?= $d($r['date']) ?></td><td class="num"><?= money($r['value']) ?></td><td><?= e(gstr_pos($r['pos'])) ?></td>
    <td class="num"><?= gst_rate_label($r['rate']) ?></td><td class="num"><?= money($r['taxable']) ?></td><td class="num"><?= money($r['igst']) ?></td><td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td></tr><?php endforeach; ?></tbody>
</table></div></div>
<?php endforeach; ?>

<?php if ($G['b2cs']): ?>
<h6 id="s_b2cs" class="mt-3"><?= e($sections['b2cs'][0]) ?></h6>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Type</th><th>Place of supply</th><th class="num">Rate</th><th class="num">Taxable</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th></tr></thead>
  <tbody><?php foreach ($G['b2cs'] as $r): ?><tr><td>OE</td><td><?= e(gstr_pos($r['pos'])) ?></td><td class="num"><?= gst_rate_label($r['rate']) ?></td><td class="num"><?= money($r['taxable']) ?></td>
    <td class="num"><?= money($r['igst']) ?></td><td class="num"><?= money($r['cgst']) ?></td><td class="num"><?= money($r['sgst']) ?></td></tr><?php endforeach; ?></tbody>
</table></div></div>
<?php endif; ?>

<?php if ($G['cn']): ?>
<h6 id="s_cdnr" class="mt-3">Credit notes (sales returns) this month</h6>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Note No.</th><th>Date</th><th>Customer</th><th>GSTIN</th><th>Against bill</th><th>Goes in</th><th class="num">Taxable</th><th class="num">GST</th><th class="num">Value</th></tr></thead>
  <tbody><?php foreach ($G['cn'] as $n): ?><tr><td><a href="<?= url('admin/invoices/credit_note.php?id=' . $n['id']) ?>"><?= e($n['note_no']) ?></a></td><td class="text-nowrap"><?= $d($n['date']) ?></td>
    <td><?= e($n['name']) ?></td><td><?= e($n['gstin']) ?: '—' ?></td><td><?= e($n['invoice_no'] ?? '') ?: '—' ?></td><td><?= ['cdnr' => 'CDNR', 'cdnur' => 'CDNUR', 'b2cs' => 'B2C (others), less'][$n['section']] ?></td>
    <td class="num"><?= money($n['taxable']) ?></td><td class="num"><?= money($tax($n)) ?></td><td class="num"><?= money($n['value']) ?></td></tr><?php endforeach; ?></tbody>
</table></div></div>
<?php endif; ?>

<?php foreach (['b2b' => '12 · HSN summary — B2B', 'b2c' => '12 · HSN summary — B2C'] as $s => $title): if (!$G['hsn'][$s]) continue; ?>
<h6 class="mt-3"><?= $title ?></h6>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0" data-pager>
  <thead><tr><th>HSN</th><th>Description</th><th>UQC</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Taxable</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th><th class="num">Value</th></tr></thead>
  <tbody><?php foreach ($G['hsn'][$s] as $h): ?><tr class="<?= $h['hsn'] === 'NA' ? 'table-warning' : '' ?>"><td><?= e($h['hsn']) ?></td><td class="small"><?= e($h['desc']) ?></td><td><?= e($h['uqc']) ?></td><td class="num"><?= qty_fmt($h['qty']) ?></td>
    <td class="num"><?= gst_rate_label($h['rate']) ?></td><td class="num"><?= money($h['taxable']) ?></td><td class="num"><?= money($h['igst']) ?></td><td class="num"><?= money($h['cgst']) ?></td><td class="num"><?= money($h['sgst']) ?></td><td class="num"><?= money($h['value']) ?></td></tr><?php endforeach; ?></tbody>
</table></div>
<?php if (array_filter($G['hsn'][$s], fn($h) => $h['hsn'] === 'NA')): ?><div class="card-footer small text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Some products have no HSN code (NA) — add it on the product so the return is complete.</div><?php endif; ?></div>
<?php endforeach; ?>

<?php if ($G['docs']): ?>
<h6 class="mt-3">13 · Documents issued</h6>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Nature of document</th><th>From</th><th>To</th><th class="num">Total</th><th class="num">Cancelled</th></tr></thead>
  <tbody><?php foreach ($G['docs'] as $x): ?><tr><td><?= e($x['nature']) ?></td><td><?= e($x['from']) ?></td><td><?= e($x['to']) ?></td><td class="num"><?= $x['total'] ?></td><td class="num"><?= $x['cancelled'] ?></td></tr><?php endforeach; ?></tbody>
</table></div></div>
<?php endif; ?>

<?php else: /* GSTR-3B */ ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
  <div class="small text-muted">Figures for GSTR-3B. Purchases are taken by their bill date; check them with your accountant (blocked credit, reverse charge) before filing.</div>
  <?php if (can('reports.export')): ?><a class="btn btn-outline-success" href="?dl=gstr3b&month=<?= $M['ym'] ?>"><i class="bi bi-file-earmark-spreadsheet"></i> Download GSTR-3B (CSV)</a><?php endif; ?>
</div>
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Tax on sales</div><div class="stat-value"><?= inr($B['out']['igst'] + $B['out']['cgst'] + $B['out']['sgst']) ?></div><div class="small text-muted">after credit notes</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Input tax credit</div><div class="stat-value text-success"><?= inr($B['itc']['igst'] + $B['itc']['cgst'] + $B['itc']['sgst']) ?></div><div class="small text-muted">purchases less returns</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Pay in cash</div><div class="stat-value text-danger"><?= inr(array_sum($B['cash'])) ?></div><div class="small text-muted">after using the credit</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Credit left over</div><div class="stat-value"><?= inr(array_sum($B['carry'])) ?></div><div class="small text-muted">carried to next month</div></div></div></div>
</div>
<div class="card mb-3"><div class="card-header fw-semibold">3.1 Outward supplies</div><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Nature of supplies</th><th class="num">Taxable value</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th></tr></thead>
  <tbody>
    <tr><td>(a) Outward taxable supplies (other than zero / nil rated)<div class="small text-muted">Sales <?= inr($B['out']['taxable'] + $B['credit_notes']['taxable']) ?> less credit notes <?= inr($B['credit_notes']['taxable']) ?></div></td><td class="num"><?= money($B['out']['taxable']) ?></td><td class="num"><?= money($B['out']['igst']) ?></td><td class="num"><?= money($B['out']['cgst']) ?></td><td class="num"><?= money($B['out']['sgst']) ?></td></tr>
    <tr><td>(c) Other outward supplies (nil rated, exempted)</td><td class="num"><?= money($B['nil']['taxable']) ?></td><td class="num">—</td><td class="num">—</td><td class="num">—</td></tr>
  </tbody></table></div></div>
<?php if ($B['inter']): ?>
<div class="card mb-3"><div class="card-header fw-semibold">3.2 Inter-state supplies to unregistered persons</div><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Place of supply</th><th class="num">Taxable value</th><th class="num">IGST</th></tr></thead>
  <tbody><?php foreach ($B['inter'] as $r): ?><tr><td><?= e(gstr_pos($r['pos'])) ?></td><td class="num"><?= money($r['taxable']) ?></td><td class="num"><?= money($r['igst']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<div class="card mb-3"><div class="card-header fw-semibold">4 Eligible ITC</div><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Details</th><th class="num">IGST</th><th class="num">CGST</th><th class="num">SGST</th></tr></thead>
  <tbody>
    <tr><td>(A)(5) All other ITC — purchase bills</td><td class="num"><?= money($B['purchases']['igst']) ?></td><td class="num"><?= money($B['purchases']['cgst']) ?></td><td class="num"><?= money($B['purchases']['sgst']) ?></td></tr>
    <tr><td>(B)(2) Reversed — purchase returns (debit notes)</td><td class="num"><?= money($B['debit_notes']['igst']) ?></td><td class="num"><?= money($B['debit_notes']['cgst']) ?></td><td class="num"><?= money($B['debit_notes']['sgst']) ?></td></tr>
    <tr class="fw-semibold"><td>(C) Net ITC available</td><td class="num"><?= money($B['itc']['igst']) ?></td><td class="num"><?= money($B['itc']['cgst']) ?></td><td class="num"><?= money($B['itc']['sgst']) ?></td></tr>
  </tbody></table></div></div>
<div class="card mb-3"><div class="card-header fw-semibold">6.1 Payment of tax</div><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Tax</th><th class="num">Tax payable</th><th class="num">Paid by IGST credit</th><th class="num">Paid by CGST credit</th><th class="num">Paid by SGST credit</th><th class="num fw-bold">Pay in cash</th></tr></thead>
  <tbody><?php foreach (['igst' => 'Integrated tax (IGST)', 'cgst' => 'Central tax (CGST)', 'sgst' => 'State tax (SGST)'] as $k => $lbl): ?>
    <tr><td><?= $lbl ?></td><td class="num"><?= money(max(0, $B['out'][$k])) ?></td><td class="num"><?= money($B['used']['igst'][$k]) ?></td><td class="num"><?= money($B['used']['cgst'][$k]) ?></td><td class="num"><?= money($B['used']['sgst'][$k]) ?></td><td class="num fw-bold"><?= money($B['cash'][$k]) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <div class="card-footer small text-muted">Credit used in the order the law sets (rule 88A): IGST credit first for IGST, then CGST and SGST; CGST and SGST credit for their own tax, then IGST. Earlier months' left-over credit is not counted here.</div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
