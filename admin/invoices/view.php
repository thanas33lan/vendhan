<?php
$PAGE_TITLE = 'Bill';
$NAV = 'invoices';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
$inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
party_guard_bill($inv ?: null);
if (!$inv) { flash('Bill not found', 'danger'); redirect('admin/invoices/index.php'); }

require_once APP_ROOT . '/includes/bill_files.php';   // photos on the bill (warranty card …)
require_once APP_ROOT . '/includes/payment_files.php';   // photos with a payment
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'photo_add') {
        if (!can('bills.create') && !can('bills.edit')) need('bills.edit');
        [$n, $bad] = bill_files_save_upload($id, 'bill_photos', (int) $U['id']);
        if ($n) flash($n . ' file' . ($n > 1 ? 's' : '') . ' added to the bill.');
        foreach ($bad as $b) flash(e($b), 'warning');
        if (!$n && !$bad) flash('Choose a photo or PDF first.', 'warning');
        redirect('admin/invoices/view.php?id=' . $id);
    } elseif (post('action') === 'photo_del') {
        need('bills.edit');
        if (bill_file_delete($id, (int) post('file_id'))) flash('Removed from the bill.');
        redirect('admin/invoices/view.php?id=' . $id);
    }
    if (post('action') === 'collect') {
        need('payments.receive');
        $amt = num(post('amount'));
        if ($amt > 0 && $inv['customer_id']) {
            $payId = insert('customer_payments', [
                'customer_id' => $inv['customer_id'], 'invoice_id' => $id, 'amount' => $amt,
                'mode' => post('mode') ?: 'Cash', 'paid_on' => post('paid_on') ?: today(),
                'note' => 'Against ' . $inv['invoice_no'], 'created_by' => $U['id'],
            ]);
            try { pay_account_after('customer_payments', (int) $payId, (string) (post('mode') ?: 'Cash'), pay_account_input('post'), (int) $U['id']); }
            catch (PDOException $ex) { throw $ex; } catch (RuntimeException $ex) { flash('Payment saved, but not its account: ' . e($ex->getMessage()), 'warning'); }
            payment_files_from_form('customer', (int) $payId, (int) $U['id']);
            refresh_invoice_status($id);
            flash('Payment recorded.');
        } elseif ($amt > 0) {
            q("UPDATE invoices SET paid_amount = paid_amount + ? WHERE id = ?", [$amt, $id]);
            refresh_invoice_status($id);
            foreach (bill_files_save_upload($id, 'pay_photos', (int) $U['id'])[1] as $b) flash('Payment saved, but a photo was not: ' . e($b), 'warning');   // no customer: kept with the bill
            flash('Payment recorded.');
        }
    } elseif (post('action') === 'delete') {
        need('bills.delete');
        require_once APP_ROOT . '/includes/credit_notes.php';
        if (invoice_credit_notes($id)) {
            flash('This bill has sales returns (credit notes). Delete them first, then cancel the bill.', 'danger');
            redirect('admin/invoices/view.php?id=' . $id);
        }
        $dbOf = $inv['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;
        if ($dbOf && $dbOf['status'] !== 'open') {
            flash('Receipt ' . $inv['invoice_no'] . ' is part of the closed day bill ' . $dbOf['invoice_no'] . ' (a GST invoice already made) — it cannot be cancelled.', 'danger');
            redirect('admin/invoices/view.php?id=' . $id);
        }
        foreach (all("SELECT item_id, qty FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL", [$id]) as $li) {
            move_stock((int) $li['item_id'], (float) $li['qty'], 'sale_return', 'invoice', $id, 'Bill ' . $inv['invoice_no'] . ' cancelled');
        }
        require_once __DIR__ . '/../../includes/stock_ops.php';
        remove_invoice_free($id);   // free goods given with the bill come back too
        require_once __DIR__ . '/../../includes/serials.php';
        serials_release_invoice($id);   // battery … serials back in stock
        bill_files_drop($id);           // its photos (warranty card …) go with it
        q("DELETE FROM invoice_items WHERE invoice_id = ?", [$id]);
        q("DELETE FROM customer_payments WHERE invoice_id = ?", [$id]);
        payment_files_drop('customer');
        q("DELETE FROM invoices WHERE id = ?", [$id]);
        require_once __DIR__ . '/../../includes/invoice_pdf.php';
        delete_invoice_pdf($inv);
        flash('Bill cancelled and stock restored.');
        $xp = $inv['customer_id'] ? (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE customer_id = ? AND note = ?", [$inv['customer_id'], 'Extra paid with bill ' . $inv['invoice_no']]) : 0;
        if ($xp > 0) flash(inr($xp) . ' paid extra with this bill stays on the customer\'s account. Delete that payment on the customer\'s page if the money was given back.', 'warning');
        redirect('admin/invoices/index.php');
    }
    redirect('admin/invoices/view.php?id=' . $id);
}

$items = all("SELECT * FROM invoice_items WHERE invoice_id = ?", [$id]);
$paid  = invoice_paid_total($id);
require_once APP_ROOT . '/includes/credit_notes.php';
$cnotes   = invoice_credit_notes($id);   // sales returns of this bill
$credited = invoice_credited($id);       // the ones taken off the due (not refunded)
$inv   = bill_with_due($inv);            // money on account counts too: status, due, on_account
$due   = $inv['due'];
$gstOn = $inv['invoice_type'] === 'gst';
$cust  = $inv['customer_id'] ? one("SELECT * FROM customers WHERE id = ?", [$inv['customer_id']]) : null;
require_once APP_ROOT . '/includes/upi.php';
$pay   = invoice_upi_qr($inv);   // UPI scan & pay for the balance due
$dayBill = $inv['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;   // this is a receipt of it
$waPhone = $inv['customer_phone'] ?: ($cust['whatsapp'] ?? $cust['phone'] ?? '');

require_once __DIR__ . '/../../includes/wa_messages.php';
$shareMsgs = [];   // Send asks which language (every language of the shop)
foreach (array_keys(langs_menu()) as $l) $shareMsgs[$l] = bill_wa_text($inv, $l);
?>
<div class="ua-billtop d-flex justify-content-between align-items-center gap-2 mb-3 d-print-none">
  <h4 class="mb-0 text-nowrap"><?php if ($dayBill): ?><span class="badge badge-soft-warning me-1">Receipt</span><?php endif; ?><?= e($inv['invoice_no']) ?>
    <span id="statusBadge" style="user-select:none; -webkit-user-select:none" class="badge badge-soft-<?= $inv['status'] === 'paid' ? 'success' : ($inv['status'] === 'partial' ? 'warning' : 'danger') ?>"><?= $inv['status'] ?></span></h4>
  <div class="d-flex align-items-center flex-nowrap gap-1 text-nowrap small">
    <?php if ($gstOn): ?>
    <div id="noGstWrap" class="form-check form-switch d-none align-items-center gap-1 me-2 mb-0 align-middle" title="Show this bill without GST (not saved)">
      <input class="form-check-input" type="checkbox" id="noGst">
      <label class="form-check-label" for="noGst">Without GST</label>
    </div>
    <?php endif; ?>
    <?php if ($pay): ?>
    <div class="form-check form-switch d-inline-flex align-items-center gap-1 me-2 mb-0 align-middle" title="Show or hide the UPI scan &amp; pay QR on the printed bill / receipt">
      <input class="form-check-input" type="checkbox" id="showQr" checked>
      <label class="form-check-label" for="showQr"><i class="bi bi-qr-code"></i> QR</label>
    </div>
    <?php endif; ?>
    <div class="form-check form-switch d-inline-flex align-items-center gap-1 me-2 mb-0 align-middle" title="Use the small 80 mm receipt instead of the A4 GST invoice">
      <input class="form-check-input" type="checkbox" id="asReceipt">
      <label class="form-check-label" for="asReceipt"><i class="bi bi-receipt"></i> Receipt</label>
    </div>
    <a class="d-none js-pdf" id="actPdf" target="_blank" data-base="<?= e(url('admin/invoices/pdf.php?id=' . $id)) ?>" href="<?= url('admin/invoices/pdf.php?id=' . $id) ?>" aria-hidden="true" tabindex="-1">PDF</a>
    <a class="d-none js-pdf" id="actImg" data-base="<?= e(url('admin/invoices/pdf.php?id=' . $id . '&dl=1&img=1')) ?>" href="<?= url('admin/invoices/pdf.php?id=' . $id . '&dl=1&img=1') ?>" aria-hidden="true" tabindex="-1">Picture</a>
    <button type="button" class="btn btn-sm btn-outline-secondary position-relative" id="sidePanelBtn" title="Payment, UPI QR &amp; bill options" aria-controls="billSidePanel" aria-expanded="false"><i class="bi bi-gear"></i><?php if ($due > 0.5): ?><span class="position-absolute top-0 start-100 translate-middle p-1 bg-danger rounded-circle"><span class="visually-hidden">Balance due</span></span><?php endif; ?></button>
  </div>
</div>
<?php $canCollect = $due > 0.5 && can('payments.receive'); $canEditBill = can('bills.edit') && !$cnotes; ?>
<div class="ua-party mb-3 d-print-none">
  <div class="ua-hero <?= $due > 0.5 ? 'due' : 'good' ?> d-flex flex-column justify-content-center">
    <div class="lab"><?= $due > 0.5 ? 'Balance due' : 'Paid in full' ?> · <?= date_ago($inv['invoice_date']) ?></div>
    <div class="val" data-ua-count="<?= round($due > 0.5 ? $due : $inv['total'], 2) ?>" data-fmt="money"><?= inr($due > 0.5 ? $due : $inv['total']) ?></div>
    <div class="sub"><?= $cust ? '<a class="fw-semibold" translate="no" href="' . url('admin/customers/view.php?id=' . $cust['id']) . '">' . e($inv['customer_name']) . '</a>' : '<span translate="no">' . e($inv['customer_name'] ?: 'Walk-in') . '</span>' ?><?= $due > 0.5 ? ' · bill ' . inr($inv['total']) : '' ?></div>
  </div>
  <div class="card mb-0"><div class="card-body">
    <div class="ua-main">
      <button type="button" class="btn btn-success" onclick="sendBill()" title="Send on WhatsApp"><i class="bi bi-whatsapp"></i> Share</button>
      <?php if ($canCollect): ?><button type="button" class="btn btn-primary" data-ua-open="#paySheet"><i class="bi bi-cash-coin"></i> Collect</button>
      <?php else: ?><button type="button" class="btn btn-primary" onclick="printBillPdf()"><i class="bi bi-printer"></i> Print</button><?php endif; ?><?= ua_plus('billPlus') ?></div>
  </div></div>
</div>
<?= $canCollect ? ua_form_sheet('paySheet', 'Collect for ' . $inv['invoice_no'], '#payCard') : '' ?>
<?= ($bk = ua_bill_kinds()) ? ua_sheet('billSheet', 'What do you want to make?', [['', ua_bill_buttons()]]) : '' ?>
<?= ua_sheet('billPlus', 'Bill ' . $inv['invoice_no'], [
    ['This bill', [
        ['bi-printer', 'Print', 'blue', '', 'onclick="uaAfter(this, printBillPdf)"'],
        ['bi-file-earmark-pdf', 'PDF', 'red', '', 'data-ua-click="#actPdf"'],
        ['bi-image', 'Picture', 'violet', '', 'data-ua-click="#actImg"'],
        $canEditBill ? ['bi-pencil', 'Edit bill', 'teal', url('admin/invoices/edit.php?id=' . $id)] : null,
        credit_notes_ready() && can('creditnotes.create') && !$dayBill ? ['bi-arrow-counterclockwise', 'Return items', 'orange', url('admin/invoices/credit_note.php?invoice_id=' . $id)] : null,
        ['bi-gear', $pay ? 'UPI QR and options' : 'Bill options', 'rose', '', 'data-ua-click="#sidePanelBtn"'],
    ]],
    ['Customer', [
        $cust && can('customers.view') ? ['bi-journal-text', 'Ledger', 'blue', url('admin/customers/view.php?id=' . $cust['id'])] : null,
        $inv['customer_phone'] ? ['bi-telephone', 'Call', 'green', 'tel:' . preg_replace('/[^+0-9]/', '', $inv['customer_phone'])] : null,
        $due > 0.5 && $cust && can('reminders.send') ? ['bi-alarm', 'Due date', 'orange', url('admin/reminders/index.php?tab=todo&kind=payment&party=c:' . $cust['id'] . '&amount=' . round($due, 2) . '#taskForm')] : null,
        $bk ? ['bi-plus-lg', 'New bill', 'violet', '', 'data-ua-open="#billSheet"'] : null,
    ]],
]) ?>

<div class="row g-3">
  <div class="col-12">
    <div class="card print-box"><div class="card-body doc-print">
      <div class="d-flex justify-content-between">
        <div>
          <?php if ($lt = logo_tag()): ?><div class="mb-1"><?= $lt ?></div><?php endif; ?>
          <h1 class="mb-0"><?= e(company_name()) ?></h1>
          <div class="small"><?= nl2br(e(setting('company_address', ''))) ?></div>
          <div class="small">Ph: <?= e(setting('company_phone', '')) ?><?= setting('company_gstin') ? ' · GSTIN: ' . e(setting('company_gstin')) : '' ?></div>
        </div>
        <div class="text-end">
          <h4 class="mb-0"><?= $dayBill ? 'RECEIPT' : (!empty($inv['account_only']) ? 'ACCOUNT RECEIPT' : ($gstOn ? 'TAX INVOICE' : 'CASH BILL')) ?></h4>
          <?php if (!empty($inv['account_only'])): ?><div class="small text-muted d-print-none">Customer account entry — not in sales / GST reports</div><?php endif; ?>
          <?php if ($dayBill): ?><div class="small d-print-none">Part of day bill <a href="<?= url('admin/invoices/day_bills.php?id=' . $dayBill['id']) ?>"><?= e($dayBill['invoice_no']) ?></a> (<?= e($dayBill['status']) ?>)</div><?php endif; ?>
          <div class="small"><strong><?= e($inv['invoice_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($inv['invoice_date'])) ?><?php if (!empty($inv['order_date'])): ?><br>Customer Order Date: <?= date('d-M-Y', strtotime($inv['order_date'])) ?><?php endif; ?></div>
        </div>
      </div>
      <hr>
      <div class="row small mb-2">
        <div class="col-6">
          <strong>Bill To:</strong><br>
          <?php if ($cust): ?><a class="bill-cust-link fw-semibold" href="<?= url('admin/customers/view.php?id=' . $cust['id']) ?>" title="Open customer ledger"><?= e($inv['customer_name']) ?> <i class="bi bi-box-arrow-up-right small d-print-none"></i></a><?php else: ?><?= e($inv['customer_name']) ?><?php endif; ?><br>
          <?php if (!empty($inv['customer_note'])): ?><?= e($inv['customer_note']) ?><br><?php endif; ?>
          <?php if ($cust && trim((string) $cust['legal_name']) !== '' && strcasecmp(trim($cust['legal_name']), (string) $inv['customer_name']) !== 0): ?>Legal Name: <?= e($cust['legal_name']) ?><br><?php endif; ?>
          <?= $cust ? nl2br(e($cust['address'])) . '<br>' : '' ?>
          <?= $inv['customer_phone'] ? 'Ph: ' . e($inv['customer_phone']) . '<br>' : '' ?>
          <?= $cust && $cust['gstin'] ? 'GSTIN: ' . e($cust['gstin']) . '<br>' : '' ?>
        </div>
        <div class="col-6 text-end">
          <?= $cust && $cust['vehicle_no'] ? '<strong>Vehicle:</strong> ' . e($cust['vehicle_no']) . ' ' . e($cust['vehicle_model']) : '' ?>
        </div>
      </div>
      <table>
        <thead><tr>
          <th>#</th><th><?= biz('code') ?></th><th>Description</th>
          <th class="num">Qty</th><th class="num">Rate</th><th class="num">Disc</th>
          <?= $gstOn ? '<th class="num">GST%</th>' : '' ?><th class="num">Amount</th>
        </tr></thead>
        <tbody>
        <?php foreach ($items as $k => $it): ?>
          <tr>
            <td><?= $k + 1 ?></td><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?><?php if (trim((string) $it['hsn_code']) !== ''): ?><br><small class="text-muted">HSN <?= e($it['hsn_code']) ?></small><?php endif; ?><?php if (($sn = serials_note($it['serials'] ?? null)) !== ''): ?><br><small class="text-muted"><i class="bi bi-upc-scan"></i> <?= e($sn) ?></small><?php endif; ?></td>
            <td class="num"><?= qty_fmt($it['qty']) ?></td>
            <td class="num"><?= money($it['rate']) ?></td>
            <td class="num"><?= money($it['discount']) ?></td>
            <?= $gstOn ? '<td class="num">' . rtrim(rtrim($it['gst_rate'], '0'), '.') . '</td>' : '' ?>
            <td class="num"><?= money($it['taxable_amount']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php require_once APP_ROOT . '/includes/stock_ops.php';
        foreach (invoice_free_lines($id) as $fl): ?>
          <tr class="bill-free-line">
            <td><i class="bi bi-gift"></i></td><td></td><td><?= e($fl['description']) ?> <span class="badge badge-soft-success">FREE</span>
              <span class="small text-muted"><?= e($fl['offer_name'] ?: $fl['reason']) ?></span></td>
            <td class="num"><?= qty_fmt($fl['qty']) ?></td><td class="num">0.00</td><td class="num"></td><?= $gstOn ? '<td></td>' : '' ?><td class="num">0.00</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <div class="row mt-2">
        <div class="col-7 small">
          <strong>Amount in words:</strong> <?= e(amount_words($inv['total'])) ?><br>
          <?php if (setting('bank_details')): ?><strong>Bank:</strong> <?= nl2br(e(setting('bank_details'))) ?><br><?php endif; ?>
          <div class="mt-2 text-muted"><?= nl2br(e(setting('invoice_terms', ''))) ?></div>
          <?php if ($inv['notes']): ?><div class="mt-1"><strong>Note:</strong> <?= e($inv['notes']) ?></div><?php endif; ?>
          <?php if ($gstOn && !empty($inv['prices_include_gst'])): ?><div class="mt-1 text-muted d-print-none"><i class="bi bi-info-circle"></i> Rates were entered including GST; the rates shown are before GST.</div><?php endif; ?>
        </div>
        <div class="col-5">
          <table class="totals">
            <tr><td>Subtotal</td><td class="num"><?= money($inv['subtotal']) ?></td></tr>
            <?php if ($inv['discount'] > 0): ?><tr><td>Discount</td><td class="num">− <?= money($inv['discount']) ?></td></tr><?php endif; ?>
            <tr><td>Taxable Value</td><td class="num"><?= money($inv['taxable_value']) ?></td></tr>
            <?php if ($gstOn && !$inv['is_interstate']): ?>
              <tr><td>CGST</td><td class="num"><?= money($inv['cgst']) ?></td></tr>
              <tr><td>SGST</td><td class="num"><?= money($inv['sgst']) ?></td></tr>
            <?php elseif ($gstOn): ?>
              <tr><td>IGST</td><td class="num"><?= money($inv['igst']) ?></td></tr>
            <?php endif; ?>
            <?php if ($gstOn): ?>
              <tr class="fw-semibold" style="border-top:1px solid #ccc"><td>Total GST</td><td class="num"><?= money((float) $inv['cgst'] + (float) $inv['sgst'] + (float) $inv['igst']) ?></td></tr>
            <?php endif; ?>
            <?php if ($inv['round_off'] != 0): ?><tr><td>Round Off</td><td class="num"><?= money($inv['round_off']) ?></td></tr><?php endif; ?>
            <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($inv['total']) ?></td></tr>
            <tr><td>Paid</td><td class="num"><?= money($paid) ?></td></tr>
            <?php if ($inv['on_account'] > 0.004): ?><tr><td>Of this, paid on account</td><td class="num"><?= money($inv['on_account']) ?></td></tr><?php endif; ?>
            <?php if ($credited > 0): ?><tr><td>Returned (credit note)</td><td class="num">− <?= money($credited) ?></td></tr><?php endif; ?>
            <tr class="fw-bold"><td>Balance Due</td><td class="num">₹ <?= money($due) ?></td></tr>
          </table>
          <div class="text-end mt-5 small">For <?= e(company_name()) ?><br><br>Authorised Signatory</div>
        </div>
      </div>
    </div></div>
    <?php $billPhotos = bill_files($id); if (bill_files_ready() && ($billPhotos || can('bills.create') || can('bills.edit'))): ?>
    <div class="card mt-3 d-print-none"><div class="card-body">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-2"><strong><i class="bi bi-images"></i> Photos and PDFs on this bill</strong>
        <span class="small text-muted">warranty card, fitted part …<?= $billPhotos ? ' · ' . count($billPhotos) : '' ?></span></div>
      <?php if ($billPhotos): ?><div class="pf-thumbs mb-2">
        <?php foreach ($billPhotos as $ph): $src = url('admin/invoices/photo.php?id=' . $ph['id']); ?>
        <div class="pf-thumb">
          <a href="<?= e($src) ?>" target="_blank" title="<?= e(($ph['title'] ?: 'Photo') . ' · added ' . date('d-M-Y', strtotime($ph['created_at']))) ?>"><?php if ($ph['pdf']): ?><span class="pf-pdf"><i class="bi bi-file-earmark-pdf"></i><small translate="no"><?= e($ph['title'] ?: 'PDF') ?></small></span><?php else: ?><img src="<?= e($src) ?>&thumb=1" alt="Bill photo" loading="lazy"><?php endif; ?></a>
          <?php if (can('bills.edit')): ?><form method="post" class="pf-del" onsubmit="return confirm('Remove this file from the bill?')"><?= csrf_field() ?><input type="hidden" name="action" value="photo_del"><input type="hidden" name="file_id" value="<?= (int) $ph['id'] ?>"><button class="btn btn-link btn-sm p-0 text-danger" title="Remove"><i class="bi bi-trash3"></i></button></form><?php endif; ?>
        </div>
        <?php endforeach; ?></div><?php endif; ?>
      <?php if ((can('bills.create') || can('bills.edit')) && count($billPhotos) < BILL_FILES_PER_BILL): ?>
      <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="photo_add">
        <?= bill_files_input_html() ?><button class="btn btn-sm btn-primary"><i class="bi bi-upload"></i> Save files</button></form>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>
  </div>

</div>

<!-- Floating side panel (gear button): payment, UPI QR, customer, cancel — kept off the bill so it never covers it -->
<div class="bill-side-panel d-print-none" id="billSidePanel" aria-hidden="true">
  <div class="d-flex justify-content-between align-items-center mb-2">
    <strong><i class="bi bi-gear"></i> Bill options</strong>
    <button type="button" class="btn-close" id="sidePanelClose" aria-label="Close"></button>
  </div>
  <div style="font-size: small;">
    <?php if ($pay): ?>
    <div class="card mb-3"><div class="card-header"><i class="bi bi-qr-code"></i> Scan &amp; Pay — UPI</div><div class="card-body text-center">
      <img src="<?= e($pay['qr']) ?>" alt="UPI QR for <?= e(money($pay['amount'])) ?>" style="width:200px;height:200px">
      <div class="fs-5 fw-bold mt-1"><?= inr($pay['amount']) ?></div>
      <div class="small text-muted">GPay · PhonePe · Paytm · any UPI app<?= $pay['uploaded'] ? ' — customer enters this amount' : '' ?>
        <?php if ($pay['upi'] !== ''): ?><br>UPI ID: <strong><?= e($pay['upi']) ?></strong><?php endif; ?></div>
      <div class="small text-muted mt-1">After the customer pays, record it below with mode <strong>UPI</strong>.</div>
    </div></div>
    <?php endif; ?>
    <?php if ($due > 0.5 && can('payments.receive')): ?>
    <div class="card mb-3"><div class="card-header">Collect Payment</div><div class="card-body" id="payCard">
      <form method="post" class="row g-2" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="collect">
        <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" value="<?= money($due) ?>" required></div>
        <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="paid_on" value="<?= today() ?>"></div>
        <div class="col-12"><label class="form-label">Mode</label><select class="form-select" name="mode"><option>Cash</option><option>UPI</option><option>Card</option><option>Bank Transfer</option><option>Cheque</option></select></div>
        <?php if ($inv['customer_id']): ?><div class="col-12"><?= pay_account_html('in', ['cheque' => true]) ?></div><?php endif; ?>
        <?php if (payment_files_ready()): ?><div class="col-12"><?= payment_files_input_html() ?></div><?php endif; ?>
        <div class="col-12"><button class="btn btn-success w-100">Record</button></div>
      </form>
    </div></div>
    <?php endif; ?>
    <div class="card"><div class="card-body">
      <p class="mb-1"><strong>Customer:</strong> <?= $cust ? '<a href="' . url('admin/customers/view.php?id=' . $cust['id']) . '">' . e($cust['name']) . '</a>' : e($inv['customer_name']) ?></p>
      <p class="mb-1"><strong>Created:</strong> <?= date('d-M-Y h:i A', strtotime($inv['created_at'])) ?></p>
      <?php if ($cnotes): ?><p class="mb-1"><strong>Sales returns:</strong>
        <?php foreach ($cnotes as $n): ?><br><a href="<?= url('admin/invoices/credit_note.php?id=' . $n['id']) ?>"><?= e($n['note_no']) ?></a> · <?= date('d-M', strtotime($n['note_date'])) ?> · <?= inr($n['total']) ?><?= $n['refund_mode'] !== null ? ' <span class="text-muted">refunded</span>' : '' ?><?php endforeach; ?></p><?php endif; ?>
      <?php if (credit_notes_ready() && can('creditnotes.create') && !$dayBill): ?>
      <a class="btn btn-outline-warning btn-sm w-100 mt-2" href="<?= url('admin/invoices/credit_note.php?invoice_id=' . $id) ?>"><i class="bi bi-arrow-counterclockwise"></i> Sales return (credit note)</a>
      <?php endif; ?>
      <?php if (can('bills.delete')): ?>
      <hr>
      <form method="post" onsubmit="return confirm('Cancel this bill and restore stock? This cannot be undone.')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete">
        <button class="btn btn-outline-danger btn-sm w-100"><i class="bi bi-trash"></i> Cancel Bill</button>
      </form>
      <?php endif; ?>
    </div></div>
  </div>
</div>
<script>
// Floating side panel: gear button opens/closes it, Esc or the X closes it. Open/closed is remembered per browser.
(() => {
  const panel = document.getElementById('billSidePanel'), btn = document.getElementById('sidePanelBtn');
  const set = open => {
    panel.classList.toggle('show', open);
    panel.setAttribute('aria-hidden', open ? 'false' : 'true');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    btn.classList.toggle('active', open);
    try { localStorage.setItem('billSidePanel', open ? '1' : '0'); } catch (e) {}
  };
  btn.addEventListener('click', () => set(!panel.classList.contains('show')));
  document.getElementById('sidePanelClose').addEventListener('click', () => set(false));
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && panel.classList.contains('show')) set(false); });
  let open = false;
  try { open = localStorage.getItem('billSidePanel') === '1'; } catch (e) {}
  if (open) set(true);
})();

// "Receipt" switch: PDF, download, print and send use the 80 mm receipt instead of the A4 GST invoice.
const PDF_URL = <?= json_encode(url('admin/invoices/pdf.php?id=' . $id)) ?>;
const SHARE_MSG = <?= json_encode($shareMsgs, JSON_UNESCAPED_UNICODE) ?>;
const WA_BASE = <?= json_encode($waPhone && wa_link($waPhone, '') !== '#' ? wa_link($waPhone, '') : 'https://wa.me/?text=') ?>;
const asReceipt = document.getElementById('asReceipt');
const noGst = document.getElementById('noGst');
const showQr = document.getElementById('showQr');   // only there when the bill has a pay QR (balance due + UPI set)
const isReceipt = () => asReceipt.checked;
const withFmt = u => u + (isReceipt() ? '&fmt=receipt' : '') + (noGst && noGst.checked ? '&nogst=1' : '') + (showQr && !showQr.checked ? '&noqr=1' : '');
function syncPdfLinks() {
  document.querySelectorAll('.js-pdf').forEach(a => a.href = withFmt(a.dataset.base));
}
try { asReceipt.checked = localStorage.getItem('billAsReceipt') === '1'; } catch (e) {}
<?php if ($dayBill): ?>asReceipt.checked = true;   // direct-customer receipts print on the small receipt by default
<?php endif; ?>
asReceipt.addEventListener('change', () => {
  syncPdfLinks();
  // remember the choice for normal bills (receipts of a day bill always start on the receipt format)
  <?php if (!$dayBill): ?>try { localStorage.setItem('billAsReceipt', isReceipt() ? '1' : '0'); } catch (e) {}<?php endif; ?>
});
if (noGst) noGst.addEventListener('change', syncPdfLinks);
// "QR" switch: print / PDF / send with or without the UPI pay QR — remembered on this computer (Quick Bill uses it too)
if (showQr) {
  try { showQr.checked = localStorage.getItem('billShowQr') !== '0'; } catch (e) {}
  showQr.addEventListener('change', () => { syncPdfLinks(); try { localStorage.setItem('billShowQr', showQr.checked ? '1' : '0'); } catch (e) {} });
}

// Hidden option: three quick clicks on the paid/unpaid badge shows the "Without GST" switch;
// three more hide it again (and switch it off). Never remembered — it is hidden on every page load.
(() => {
  const badge = document.getElementById('statusBadge'), wrap = document.getElementById('noGstWrap');
  if (!badge || !wrap) return;
  let n = 0, timer;
  badge.addEventListener('click', () => {
    clearTimeout(timer);
    timer = setTimeout(() => n = 0, 800);
    if (++n < 3) return;
    n = 0;
    const show = wrap.classList.contains('d-none');
    wrap.classList.toggle('d-none', !show);
    wrap.classList.toggle('d-inline-flex', show);
    if (!show) { noGst.checked = false; syncPdfLinks(); }
  });
})();
syncPdfLinks();

// Print the chosen PDF (same design as the saved file) through a hidden frame.
function printBillPdf() {
  const src = withFmt(PDF_URL);
  let f = document.getElementById('pdfPrintFrame');
  if (f && f.dataset.src === src) { f.contentWindow.focus(); f.contentWindow.print(); return; }
  if (f) f.remove();
  f = document.createElement('iframe');
  f.id = 'pdfPrintFrame'; f.dataset.src = src;
  f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
  f.src = src;
  f.onload = () => setTimeout(() => { try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.open(src, '_blank'); } }, 300);
  document.body.appendChild(f);
}

// Send: share the file itself where the device allows it (phones, most tablets); otherwise download it and open
// WhatsApp with the message so the file can be attached. With "Receipt" on, the receipt goes as a picture (PNG),
// not a PDF — the PDF is used only when the picture can't be made.
const BILL_ATT = <?= json_encode(array_map(fn($f) => ['url' => url('admin/invoices/photo.php?id=' . $f['id']), 'name' => preg_replace('/[^A-Za-z0-9_-]+/', '_', $inv['invoice_no']) . '_file_' . $f['id'] . ($f['pdf'] ? '.pdf' : '.jpg'), 'mime' => $f['pdf'] ? 'application/pdf' : 'image/jpeg'], $billPhotos)) ?>;   // photos and PDFs kept with the bill
function sendBill() { SendLang.pick(lang => sendBillIn(lang)); }   // English / தமிழ் first (assets/js/send_lang.js)
async function sendBillIn(lang) {
  const pdf = withFmt(PDF_URL) + '&lang=' + lang, asImg = isReceipt(), msg = SHARE_MSG[lang] ?? SHARE_MSG.en, WA_LINK = WA_BASE + encodeURIComponent(msg);
  let src = asImg ? pdf + '&img=1' : pdf, type = asImg ? 'image/png' : 'application/pdf';
  try {
    let res = await fetch(src, { credentials: 'same-origin' });
    if (!res.ok && asImg) { src = pdf; type = 'application/pdf'; res = await fetch(src, { credentials: 'same-origin' }); }   // no picture: PDF
    if (!res.ok) throw new Error('File ' + res.status);
    const name = (res.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || (type === 'image/png' ? 'receipt.png' : 'bill.pdf');
    const blob = await res.blob();
    const files = [new File([blob], name, { type })];
    if (BILL_ATT.length && await ask(BILL_ATT.length === 1 ? 'This bill has 1 photo or PDF. Send it too?' : 'This bill has ' + BILL_ATT.length + ' photos or PDFs. Send them too?', { ok: 'With attachments', no: 'Only the bill' })) {
      for (const f of BILL_ATT) { const x = await fetch(f.url, { credentials: 'same-origin' }); if (!x.ok) throw new Error('File ' + x.status); files.push(new File([await x.blob()], f.name, { type: f.mime })); }
    }
    if (navigator.canShare && navigator.canShare({ files })) {
      await navigator.share({ files, text: msg });
      return;
    }
    // computer: save the same file, then open WhatsApp to attach it
    for (const f of files) {
      const a = document.createElement('a');
      a.href = URL.createObjectURL(f); a.download = f.name; document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    }
    window.open(WA_LINK, '_blank');
    return;
  } catch (e) {
    if (e.name === 'AbortError') return;   // user closed the share sheet
  }
  const a = document.createElement('a');
  a.href = pdf + '&dl=1'; document.body.appendChild(a); a.click(); a.remove();
  window.open(WA_LINK, '_blank');
}
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
