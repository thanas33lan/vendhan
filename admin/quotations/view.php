<?php
$PAGE_TITLE = 'Quotation';
$NAV = 'quotations';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
$qn = one("SELECT * FROM quotations WHERE id = ?", [$id]);
if (!$qn) { flash('Quotation not found', 'danger'); redirect('admin/quotations/index.php'); }
$items = all("SELECT * FROM quotation_items WHERE quotation_id = ?", [$id]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if (in_array($act, ['accepted', 'rejected', 'pending'])) {
        need('quotes.status');
        q("UPDATE quotations SET status = ? WHERE id = ?", [$act, $id]);
        flash('Status updated.');
        redirect('admin/quotations/view.php?id=' . $id);
    }
    if ($act === 'convert' && $qn['status'] !== 'converted') {
        need('quotes.convert');
        if ($lim = edition_limit_msg('invoices')) { flash($lim, 'danger'); redirect('admin/quotations/view.php?id=' . $id); }   // Demo: only the first 2 bills
        $pdo = db(); $pdo->beginTransaction();
        try {
            $sub = $disc = $taxable = $cgst = $sgst = $igst = 0;
            $rows = [];
            foreach ($items as $it) {
                $gross = $it['qty'] * $it['rate']; $ta = max(0, $gross - $it['discount']);
                $tax = $ta * $it['gst_rate'] / 100;
                $c = $qn['is_interstate'] ? 0 : $tax / 2; $s = $c; $ig = $qn['is_interstate'] ? $tax : 0;
                $sub += $gross; $disc += $it['discount']; $taxable += $ta; $cgst += $c; $sgst += $s; $igst += $ig;
                $rows[] = compact('it', 'ta', 'c', 's', 'ig', 'tax');
            }
            $raw = $taxable + $cgst + $sgst + $igst;
            $total = round($raw); $ro = round($total - $raw, 2);
            $invNo = next_doc_no('invoices', 'invoice_no', setting('invoice_prefix', 'VAS'));
            $invId = insert('invoices', [
                'invoice_no' => $invNo, 'invoice_type' => 'gst', 'customer_id' => $qn['customer_id'],
                'customer_name' => $qn['customer_name'], 'customer_phone' => $qn['customer_phone'],
                'invoice_date' => today(), 'is_interstate' => $qn['is_interstate'],
                'subtotal' => round($sub, 2), 'discount' => round($disc, 2), 'taxable_value' => round($taxable, 2),
                'cgst' => round($cgst, 2), 'sgst' => round($sgst, 2), 'igst' => round($igst, 2),
                'round_off' => $ro, 'total' => $total, 'paid_amount' => 0, 'status' => 'unpaid',
                'notes' => 'From quotation ' . $qn['quote_no'], 'created_by' => $U['id'],
            ]);
            foreach ($rows as $r) {
                $it = $r['it'];
                insert('invoice_items', [
                    'invoice_id' => $invId, 'item_id' => $it['item_id'], 'part_number' => $it['part_number'],
                    'description' => $it['description'], 'hsn_code' => $it['hsn_code'], 'qty' => $it['qty'],
                    'rate' => $it['rate'], 'discount' => $it['discount'], 'gst_rate' => $it['gst_rate'],
                    'taxable_amount' => round($r['ta'], 2), 'cgst' => round($r['c'], 2), 'sgst' => round($r['s'], 2),
                    'igst' => round($r['ig'], 2), 'amount' => round($r['ta'] + $r['tax'], 2),
                ]);
                if ($it['item_id']) move_stock((int) $it['item_id'], -$it['qty'], 'sale', 'invoice', $invId, 'Bill ' . $invNo . ' (from quote)');
            }
            q("UPDATE quotations SET status = 'converted', converted_invoice_id = ? WHERE id = ?", [$invId, $id]);
            $pdo->commit();
            flash('Converted to bill ' . $invNo . '. Review payment & print.');
            redirect('admin/invoices/view.php?id=' . $invId);
        } catch (Throwable $ex) { $pdo->rollBack(); flash('Error: ' . $ex->getMessage(), 'danger'); }
    }
    redirect('admin/quotations/view.php?id=' . $id);
}

$wa = $qn['customer_phone'];
$shareMsg = strtr("Hello {name}, please find our quotation {no} dated {date} for Rs.{total} from {company}. Valid till {valid}.", [
    '{name}' => $qn['customer_name'], '{no}' => $qn['quote_no'], '{date}' => date('d-M-Y', strtotime($qn['quote_date'])),
    '{total}' => money($qn['total']), '{company}' => company_name(), '{valid}' => $qn['valid_until'] ? date('d-M-Y', strtotime($qn['valid_until'])) : '-',
]);
?>
<div class="d-flex justify-content-between align-items-center mb-3 d-print-none">
  <h4 class="mb-0"><?= e($qn['quote_no']) ?> <span class="badge bg-secondary"><?= $qn['status'] ?></span></h4>
  <div>
    <button class="btn btn-outline-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
    <?php if ($wa): ?><a class="btn btn-outline-success" target="_blank" href="<?= e(wa_link($wa, $shareMsg)) ?>"><i class="bi bi-whatsapp"></i> Send</a><?php endif; ?>
    <?php if (can('quotes.edit')): ?><a class="btn btn-outline-primary" href="<?= url('admin/quotations/edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
  </div>
</div>

<div class="d-print-none mb-3">
  <?php if (can('quotes.status')): ?>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="accepted"><button class="btn btn-sm btn-info">Mark Accepted</button></form>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="rejected"><button class="btn btn-sm btn-outline-secondary">Mark Rejected</button></form>
  <?php endif; ?>
  <?php if ($qn['status'] !== 'converted' && !can('quotes.convert')): ?>
  <?php elseif ($qn['status'] !== 'converted'): ?>
  <form method="post" class="d-inline" onsubmit="return confirm('Convert to a GST bill? Stock will be reduced.')"><?= csrf_field() ?><input type="hidden" name="action" value="convert"><button class="btn btn-sm btn-success"><i class="bi bi-arrow-right-circle"></i> Convert to Bill</button></form>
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
    <div class="text-end"><h4 class="mb-0">QUOTATION</h4>
      <div class="small"><strong><?= e($qn['quote_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($qn['quote_date'])) ?>
      <?= $qn['valid_until'] ? '<br>Valid until: ' . date('d-M-Y', strtotime($qn['valid_until'])) : '' ?></div></div>
  </div>
  <hr>
  <p class="small mb-2"><strong>To:</strong> <?= e($qn['customer_name']) ?><?= $qn['customer_phone'] ? ' · ' . e($qn['customer_phone']) : '' ?></p>
  <table>
    <thead><tr><th>#</th><th>Part No.</th><th>Description</th><th class="num">Qty</th><th class="num">Rate</th><th class="num">Disc</th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($items as $k => $it): ?>
      <tr><td><?= $k + 1 ?></td><td><?= e($it['part_number']) ?></td><td><?= e($it['description']) ?><?php if (trim((string) $it['hsn_code']) !== ''): ?><br><small class="text-muted">HSN <?= e($it['hsn_code']) ?></small><?php endif; ?></td>
      <td class="num"><?= rtrim(rtrim($it['qty'], '0'), '.') ?></td><td class="num"><?= money($it['rate']) ?></td>
      <td class="num"><?= money($it['discount']) ?></td><td class="num"><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?></td><td class="num"><?= money($it['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="row mt-2">
    <div class="col-7 small"><strong>In words:</strong> <?= e(amount_words($qn['total'])) ?>
      <?php if ($qn['notes']): ?><br><strong>Note:</strong> <?= e($qn['notes']) ?><?php endif; ?>
      <div class="text-muted mt-2">Prices subject to change. Taxes as applicable.</div>
    </div>
    <div class="col-5"><table class="totals">
      <tr><td>Subtotal</td><td class="num"><?= money($qn['subtotal']) ?></td></tr>
      <?php if ($qn['discount'] > 0): ?><tr><td>Discount</td><td class="num">− <?= money($qn['discount']) ?></td></tr><?php endif; ?>
      <tr><td>GST</td><td class="num"><?= money($qn['gst_amount']) ?></td></tr>
      <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($qn['total']) ?></td></tr>
    </table></div>
  </div>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
