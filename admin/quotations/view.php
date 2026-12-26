<?php
require_once __DIR__ . '/../../includes/sales_docs.php';
$id = (int) ($_GET['id'] ?? 0);
$qn = $id ? one("SELECT * FROM quotations WHERE id = ?", [$id]) : null;
$KIND = sales_doc_kind($qn['doc_kind'] ?? 'quote');
$KL = sales_doc_label($KIND);
$PAGE_TITLE = $KL;
$NAV = SALES_DOC_KINDS[$KIND][4];
require_once __DIR__ . '/../../includes/header.php';
if (!$qn) { flash('Quotation not found', 'danger'); redirect('admin/quotations/index.php'); }
// a limited login: only its own customers' (a route user: only what they took)
if ((is_route_user() && (int) $qn['created_by'] !== (int) $U['id'])
    || (party_scoped() && (int) $qn['created_by'] !== (int) $U['id'] && !($qn['customer_id'] && party_allowed('customer', (int) $qn['customer_id'])))) {
    flash('Quotation not found', 'danger'); redirect('admin/quotations/index.php');
}
$QFILES = rv_ready() ? all("SELECT id, kind, mime, seconds, bytes FROM quotation_files WHERE quotation_id = ? ORDER BY id", [$id]) : [];
if (isset($_GET['file'])) {   // V062: a voice order / photo of the list
    $f = rv_quote_file($U, (int) get('file'));
    while (ob_get_level()) ob_end_clean();
    if (!$f || !in_array((int) get('file'), array_map('intval', array_column($QFILES, 'id')), true)) { http_response_code(404); exit; }
    header('Content-Type: ' . $f[0]); header('Content-Length: ' . strlen($f[1])); header('Cache-Control: private, max-age=300');
    exit($f[1]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') rv_quote_seen($id, $U);   // the admin opened it: the route user can no longer change it
delreq_web_post('quote', $id, 'admin/quotations/index.php?kind=' . $KIND, (int) $U['id']);
$items = all("SELECT * FROM quotation_items WHERE quotation_id = ?", [$id]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if ($KIND === 'challan' && in_array($act, ['accepted', 'rejected', 'pending'])) {
        // a challan is only ever cancelled (goods back into stock) — or reopened (goods out again)
        need('quotes.status');
        if ($act === 'rejected' && $qn['status'] === 'pending') { challan_stock($id, -1, 'Delivery challan cancelled:'); q("UPDATE quotations SET status = 'rejected' WHERE id = ?", [$id]); flash('Challan cancelled — the goods are back in stock.'); }
        elseif ($act === 'pending' && $qn['status'] === 'rejected') { challan_stock($id, 1, 'Delivery challan reopened:'); q("UPDATE quotations SET status = 'pending' WHERE id = ?", [$id]); flash('Challan reopened — the goods are out of stock again.'); }
        redirect('admin/quotations/view.php?id=' . $id);
    }
    if (in_array($act, ['accepted', 'rejected', 'pending'])) {
        need('quotes.status');
        q("UPDATE quotations SET status = ? WHERE id = ?", [$act, $id]);
        flash('Status updated.');
        redirect('admin/quotations/view.php?id=' . $id);
    }
    if ($act === 'convert' && $KIND === 'challan' && $qn['status'] === 'rejected') { flash('This challan is cancelled. Reopen it first.', 'warning'); redirect('admin/quotations/view.php?id=' . $id); }
    if ($act === 'convert' && $qn['status'] !== 'converted') {
        need('quotes.convert');
        if ($lim = edition_limit_msg('invoices')) { flash($lim, 'danger'); redirect('admin/quotations/view.php?id=' . $id); }   // Demo: only the first 2 bills
        try {
            [$invId, $invNo] = sales_doc_convert($id, (int) $U['id']);   // includes/sales_docs.php, shared with the app
            flash('Converted to bill ' . $invNo . '. Review payment & print.');
            redirect('admin/invoices/view.php?id=' . $invId);
        } catch (Throwable $ex) { flash('Error: ' . $ex->getMessage(), 'danger'); }
    }
    redirect('admin/quotations/view.php?id=' . $id);
}

$wa = $qn['customer_phone'];
require_once __DIR__ . '/../../includes/wa_messages.php';   // what is in it: Settings → WhatsApp messages → Quotation
$shareMsg = quote_wa_text((string) $qn['customer_name'], strtolower($KL), $qn['quote_no'], date('d-M-Y', strtotime($qn['quote_date'])), (float) $qn['total'],
    $KIND === 'quote' && $qn['valid_until'] ? date('d-M-Y', strtotime($qn['valid_until'])) : '');
?>
<div class="d-flex justify-content-between align-items-center mb-3 d-print-none">
  <h4 class="mb-0"><?= e($qn['quote_no']) ?> <span class="badge bg-secondary"><?= e(sales_doc_status($KIND, $qn['status'])) ?></span></h4>
  <div>
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
    <?php if ($wa): ?><a class="btn btn-outline-success" target="_blank" href="<?= e(wa_link($wa, $shareMsg)) ?>"><i class="bi bi-whatsapp"></i> Send</a><?php endif; ?>
    <?php if (can('quotes.edit')): ?><a class="btn btn-outline-primary" href="<?= url('admin/quotations/edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <?php if (delreq_can_ask('quote')): ?><button type="button" class="btn btn-outline-danger" data-ua-open="#delSheet"><i class="bi bi-trash3"></i> Delete</button><?php endif; ?>
  </div>
</div>
<?= delreq_web_sheet('quote', $id) ?>

<div class="d-print-none mb-3">
  <?php if (can('quotes.status') && $KIND === 'challan'): ?>
    <?php if ($qn['status'] === 'pending'): ?><form method="post" class="d-inline" onsubmit="return confirm('Cancel this challan? The goods come back into stock.')"><?= csrf_field() ?><input type="hidden" name="action" value="rejected"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle"></i> Cancel challan</button></form>
    <?php elseif ($qn['status'] === 'rejected'): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="pending"><button class="btn btn-sm btn-outline-secondary">Reopen challan</button></form><?php endif; ?>
  <?php elseif (can('quotes.status')): ?>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="accepted"><button class="btn btn-sm btn-info">Mark Accepted</button></form>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="rejected"><button class="btn btn-sm btn-outline-secondary">Mark <?= $KIND === 'proforma' ? 'Cancelled' : 'Rejected' ?></button></form>
  <?php endif; ?>
  <?php if ($qn['status'] !== 'converted' && !can('quotes.convert')): ?>
  <?php elseif ($qn['status'] !== 'converted' && !($KIND === 'challan' && $qn['status'] === 'rejected')): ?>
  <form method="post" class="d-inline" onsubmit="return confirm(<?= e(json_encode($KIND === 'challan' ? 'Convert to a GST bill? The goods already left with the challan, so stock is not reduced again.' : 'Convert to a GST bill? Stock will be reduced.')) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="convert"><button class="btn btn-sm btn-success"><i class="bi bi-arrow-right-circle"></i> Convert to Bill</button></form>
  <?php else: ?>
  <a class="btn btn-sm btn-success" href="<?= url('admin/invoices/view.php?id=' . $qn['converted_invoice_id']) ?>">View Bill →</a>
  <?php endif; ?>
</div>

<div class="card print-box" style="max-width:820px"><div class="card-body doc-print">
  <div class="d-flex justify-content-between">
    <div><?php if ($lt = logo_tag()): ?><div class="mb-1"><?= $lt ?></div><?php endif; ?>
      <h1 class="mb-0"><?= e(company_name()) ?></h1>
      <div class="small"><?= nl2br(e(setting('company_address', ''))) ?></div>
      <div class="small">Ph: <?= e(setting('company_phone', '')) ?><?= setting('company_gstin') ? ' · GSTIN: ' . e(setting('company_gstin')) : '' ?></div></div>
    <div class="text-end"><h4 class="mb-0"><?= e(sales_doc_heading($KIND)) ?></h4>
      <div class="small"><strong><?= e($qn['quote_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($qn['quote_date'])) ?>
      <?= $qn['valid_until'] ? '<br>Valid until: ' . date('d-M-Y', strtotime($qn['valid_until'])) : '' ?>
      <?= !empty($qn['vehicle_no']) && !serials_imei() ? '<br>Vehicle No.: ' . e($qn['vehicle_no']) : '' ?></div></div>
  </div>
  <hr>
  <p class="small mb-2"><strong>To:</strong> <?= e($qn['customer_name']) ?><?= $qn['customer_phone'] ? ' · ' . e($qn['customer_phone']) : '' ?></p>
  <table>
    <thead><tr><th>SNO</th><th>Part No.</th><th>Description</th><?php $showHsn = (bool) array_filter($items, fn($it) => trim((string) $it['hsn_code']) !== ''); ?><?= $showHsn ? '<th>HSN</th>' : '' ?><th class="num">Qty</th><th class="num">Rate</th><th class="num">Disc</th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $k => $it): ?>
      <tr><td><?= $k + 1 ?></td><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?></td><?= $showHsn ? '<td>' . e(trim((string) $it['hsn_code'])) . '</td>' : '' ?>
      <td class="num"><?= rtrim(rtrim($it['qty'], '0'), '.') ?></td><td class="num"><?= money($it['rate']) ?></td>
      <td class="num"><?= money($it['discount']) ?></td><td class="num"><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?></td><td class="num"><?= money($it['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row mt-2">
    <div class="col-7 small"><strong>In words:</strong> <?= e(amount_words($qn['total'])) ?>
      <?php if ($qn['notes']): ?><br><strong>Note:</strong> <?= e($qn['notes']) ?><?php endif; ?>
      <div class="text-muted mt-2"><?= $KIND === 'challan' ? 'Goods sent for delivery — not a tax invoice. A GST bill follows.' : ($KIND === 'proforma' ? 'This is a proforma invoice, not a tax invoice. The GST invoice is issued on supply.' : 'Prices subject to change. Taxes as applicable.') ?></div>
      <?php if ($KIND === 'challan'): ?><div class="d-flex justify-content-between mt-5"><span>Receiver's signature</span><span>For <?= e(company_name()) ?></span></div><?php endif; ?>
    </div>
    <div class="col-5"><table class="totals">
      <tr><td>Subtotal</td><td class="num"><?= money($qn['subtotal']) ?></td></tr>
      <?php if ($qn['discount'] > 0): ?><tr><td>Discount</td><td class="num">− <?= money($qn['discount']) ?></td></tr><?php endif; ?>
      <tr><td>GST</td><td class="num"><?= money($qn['gst_amount']) ?></td></tr>
      <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($qn['total']) ?></td></tr>
    </table></div>
  </div>
</div></div>
<?php if ($QFILES): ?>
<div class="card mt-3 d-print-none" style="max-width:820px"><div class="card-body">
  <h6 class="mb-2">Voice order and photos of the list<?= $qn['seen_at'] ? ' <span class="badge bg-light text-dark border">Seen ' . e(date('d-M h:i a', strtotime($qn['seen_at']))) . '</span>' : '' ?></h6>
  <div class="d-flex flex-wrap gap-3 align-items-start">
  <?php foreach ($QFILES as $f): $src = 'view.php?id=' . $id . '&file=' . (int) $f['id']; ?>
    <?php if ($f['kind'] === 'voice'): ?>
      <div><audio controls preload="none" src="<?= e($src) ?>"></audio><div class="small text-muted">🎤 <?= (int) $f['seconds'] ?> s</div></div>
    <?php else: ?>
      <a href="<?= e($src) ?>" target="_blank"><img src="<?= e($src) ?>" alt="Photo" style="max-height:160px;max-width:220px" class="rounded border"></a>
    <?php endif; ?>
  <?php endforeach; ?>
  </div>
</div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
