<?php
/**
 * PDFs of returns, to share from the app (app 1.72):
 *   'sale'      a sales return = CREDIT NOTE to the customer (credit_notes / credit_note_items)
 *   'purchase'  a purchase return = DEBIT NOTE to the supplier (purchase_returns / purchase_return_items)
 * Same look as the order sheet (includes/purchase_orders.php): letterhead, party box, lines, totals, signature.
 * HSN has its own column when a product has one.
 */
require_once __DIR__ . '/invoice_pdf.php';   // dompdf + pdf_image_uri(), pdf_text(), pdf_slug(), gst_state_label()

/** The return and its lines, or null. */
function return_doc(string $kind, int $id): ?array
{
    if ($kind === 'purchase') {
        $r = one("SELECT r.*, s.name party, s.address, s.phone, s.gstin, s.state_code, p.bill_no ref_no, p.bill_date ref_date
                  FROM purchase_returns r JOIN suppliers s ON s.id = r.supplier_id LEFT JOIN purchases p ON p.id = r.purchase_id WHERE r.id = ?", [$id]);
        if (!$r) return null;
        $lines = all("SELECT l.description, l.part_number, l.qty, l.rate, l.gst_rate, l.amount, i.hsn_code, i.unit FROM purchase_return_items l
                      LEFT JOIN items i ON i.id = l.item_id WHERE l.return_id = ? ORDER BY l.id", [$id]);
        return ['kind' => 'purchase', 'no' => $r['return_no'], 'date' => $r['return_date'], 'party' => $r['party'], 'address' => $r['address'], 'phone' => $r['phone'],
                'gstin' => $r['gstin'], 'state' => $r['state_code'], 'ref_no' => $r['ref_no'], 'ref_date' => $r['ref_date'], 'reason' => $r['reason'], 'note' => $r['note'],
                'taxable' => (float) $r['subtotal'], 'gst' => (float) $r['gst_amount'], 'cgst' => null, 'sgst' => null, 'igst' => null, 'round' => 0.0, 'total' => (float) $r['total'],
                'settle' => 'Taken off what we owe you.',
                'lines' => array_map(fn($l) => ['name' => $l['description'], 'part' => $l['part_number'], 'hsn' => $l['hsn_code'], 'unit' => $l['unit'], 'qty' => (float) $l['qty'],
                    'rate' => (float) $l['rate'], 'gst' => (float) $l['gst_rate'], 'taxable' => (float) $l['amount'], 'amount' => round((float) $l['amount'] * (1 + (float) $l['gst_rate'] / 100), 2)], $lines)];
    }
    $r = one("SELECT n.*, c.address, c.gstin, c.state_code, c.phone cphone, i.invoice_no ref_no, i.invoice_date ref_date
              FROM credit_notes n LEFT JOIN customers c ON c.id = n.customer_id LEFT JOIN invoices i ON i.id = n.invoice_id WHERE n.id = ?", [$id]);
    if (!$r) return null;
    $lines = all("SELECT l.*, it.unit FROM credit_note_items l LEFT JOIN items it ON it.id = l.item_id WHERE l.credit_note_id = ? ORDER BY l.id", [$id]);
    return ['kind' => 'sale', 'no' => $r['note_no'], 'date' => $r['note_date'], 'party' => $r['customer_name'] ?: 'Walk-in customer', 'address' => $r['address'],
            'phone' => $r['customer_phone'] ?: $r['cphone'], 'gstin' => $r['gstin'], 'state' => $r['state_code'], 'ref_no' => $r['ref_no'], 'ref_date' => $r['ref_date'],
            'reason' => $r['reason'], 'note' => $r['note'], 'gst_doc' => $r['note_type'] === 'gst', 'refund' => $r['refund_mode'],
            'taxable' => (float) $r['taxable_value'], 'gst' => (float) $r['cgst'] + (float) $r['sgst'] + (float) $r['igst'],
            'cgst' => (float) $r['cgst'], 'sgst' => (float) $r['sgst'], 'igst' => (float) $r['igst'], 'round' => (float) $r['round_off'], 'total' => (float) $r['total'],
            'settle' => $r['refund_mode'] !== null ? 'Money paid back by ' . $r['refund_mode'] . '.' : ($r['customer_id'] ? 'Taken off your account.' : ''),
            'lines' => array_map(fn($l) => ['name' => $l['description'], 'part' => $l['part_number'], 'hsn' => $l['hsn_code'], 'unit' => $l['unit'], 'qty' => (float) $l['qty'],
                'rate' => (float) $l['rate'], 'gst' => (float) $l['gst_rate'], 'taxable' => (float) $l['taxable_amount'], 'amount' => (float) $l['amount']], $lines)];
}

function return_pdf_name(array $d): string
{
    return ($d['kind'] === 'purchase' ? 'debit_note_' : 'credit_note_') . pdf_slug((string) $d['party']) . '_' . pdf_slug((string) $d['no']) . '.pdf';
}

/** The message that goes with the PDF. */
function return_send_text(array $d): string
{
    require_once __DIR__ . '/wa_messages.php';
    if ($d['kind'] !== 'purchase') {   // the shop's own "Credit note" message (Settings → WhatsApp messages), like the website sends
        return credit_wa_text(['customer_name' => $d['party'], 'note_no' => $d['no'], 'note_date' => $d['date'], 'total' => $d['total'], 'refund_mode' => $d['refund']]);
    }
    return wa_msg_text('order', [['', 'Debit note ' . $d['no'] . ' from ' . company_name() . ' dated ' . date('d-M-Y', strtotime($d['date'])) . ' for Rs.' . wa_money($d['total'])
        . ': goods sent back' . ($d['ref_no'] ? ' from your bill ' . $d['ref_no'] : '') . '. Please see the debit note attached.']]);
}

function return_pdf_bytes(array $d): string
{
    $buy = $d['kind'] === 'purchase';
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $contact = implode('  |  ', array_filter([setting('company_phone', '') ? 'Ph: ' . setting('company_phone', '') : '', (string) setting('company_email', '')]));
    $dt = fn($x) => $x ? date('d-M-Y', strtotime((string) $x)) : '';
    $title = $buy ? 'DEBIT NOTE' : 'CREDIT NOTE';
    $sub = $buy ? 'Purchase return' : 'Sales return';
    $withGst = $buy || !empty($d['gst_doc']);
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; }
  td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .navy { color: #1e3a8a; } .muted { color: #6b7280; }
  .doc-title { background: #1e3a8a; color: #fff; font-size: 12pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0 2pt; }
  .doc-sub { background: #1e3a8a; color: #c7d2fe; font-size: 7pt; text-align: center; padding: 0 0 5pt; letter-spacing: .6pt; text-transform: uppercase; }
  .accent { height: 3pt; background: #2b8fcb; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .kv td { padding: 1.5pt 0; }
  .li { margin-top: 10pt; }
  .li thead { display: table-header-group; }
  .li tr { page-break-inside: avoid; }
  .li th { background: #1e3a8a; color: #fff; font-size: 7.4pt; padding: 5pt 5pt; text-align: left; }
  .li th.r { text-align: right; }
  .li td { padding: 5pt 5pt; border-bottom: 0.5pt solid #d8dee8; font-size: 8.6pt; }
  .li tr.alt td { background: #f8fafc; }
  .sum td { padding: 2.5pt 5pt; }
</style></head>
<body>
  <table><tr>
    <?php if ($logo): ?><td style="width:62pt; vertical-align:middle"><img src="<?= $logo ?>" style="width:56pt"></td><?php endif; ?>
    <td style="vertical-align:middle">
      <div class="navy b" style="font-size:15pt"><?= pdf_text(company_name(), 15, true, '#1e3a8a') ?></div>
      <div style="font-size:7.6pt; color:#374151"><?= pdf_text($addr, 7.6) ?><?= $contact !== '' ? '<br>' . e($contact) : '' ?>
        <?php if (setting('company_gstin')): ?><br><b class="navy">GSTIN: <?= e(setting('company_gstin')) ?></b><?php endif; ?></div></td>
    <td style="width:150pt; vertical-align:middle"><div class="doc-title"><?= $title ?></div><div class="doc-sub"><?= $sub ?></div></td>
  </tr></table>
  <div class="accent"></div>
  <table><tr>
    <td style="width:58%; padding-right:8pt"><div class="box"><div class="lbl"><?= $buy ? 'To (supplier)' : 'To (customer)' ?></div>
      <div class="b" style="font-size:10pt; margin-top:2pt"><?= pdf_text((string) $d['party'], 10, true) ?></div>
      <?php if ($d['address']): ?><div><?= pdf_text(trim(preg_replace('/\s*\n\s*/', ', ', (string) $d['address'])), 8) ?></div><?php endif; ?>
      <?php if ($d['phone']): ?><div>Ph: <?= e($d['phone']) ?></div><?php endif; ?>
      <?php if ($d['gstin']): ?><div>GSTIN: <?= e($d['gstin']) ?></div><?php endif; ?>
      <?php if ($d['state'] && ($sl = gst_state_label((string) $d['state']))): ?><div>State: <?= e($sl) ?></div><?php endif; ?></div></td>
    <td><div class="box"><table class="kv">
      <tr><td class="muted"><?= $buy ? 'Debit note no.' : 'Credit note no.' ?></td><td class="r b"><?= e($d['no']) ?></td></tr>
      <tr><td class="muted">Date</td><td class="r b"><?= $dt($d['date']) ?></td></tr>
      <?php if ($d['ref_no']): ?><tr><td class="muted"><?= $buy ? 'Your bill no.' : 'Against bill' ?></td><td class="r b"><?= e($d['ref_no']) ?></td></tr>
        <?php if ($d['ref_date']): ?><tr><td class="muted">Bill date</td><td class="r b"><?= $dt($d['ref_date']) ?></td></tr><?php endif; ?><?php endif; ?>
      <?php if ($d['reason']): ?><tr><td class="muted">Reason</td><td class="r b"><?= pdf_text((string) $d['reason'], 8, true) ?></td></tr><?php endif; ?></table></div></td>
  </tr></table>
  <table class="li">
    <thead><tr><th style="width:24pt">SNO</th><th>Product</th><?php if ($hsn = array_filter($d['lines'], fn($l) => trim((string) $l['hsn']) !== '')): ?><th style="width:50pt">HSN</th><?php endif; ?><th class="r" style="width:48pt">Qty</th><th class="r" style="width:62pt">Rate</th>
      <?php if ($withGst): ?><th class="r" style="width:36pt">GST%</th><th class="r" style="width:64pt">Taxable</th><?php endif; ?><th class="r" style="width:66pt">Amount</th></tr></thead>
    <tbody><?php foreach ($d['lines'] as $n => $l): ?>
      <tr<?= $n % 2 ? ' class="alt"' : '' ?>><td class="muted"><?= $n + 1 ?></td>
        <td><?= pdf_text((string) $l['name'], 8.6) ?>
          <?php if (trim((string) $l['part']) !== ''): ?><div class="muted" style="font-size:7pt"><?= e(trim((string) $l['part'])) ?></div><?php endif; ?></td><?= $hsn ? '<td>' . e(trim((string) $l['hsn'])) . '</td>' : '' ?>
        <td class="r b"><?= e(qty_fmt($l['qty'])) ?> <span class="muted" style="font-size:7pt"><?= e((string) $l['unit']) ?></span></td>
        <td class="r"><?= money($l['rate']) ?></td>
        <?php if ($withGst): ?><td class="r"><?= e(qty_fmt($l['gst'])) ?></td><td class="r"><?= money($l['taxable']) ?></td><?php endif; ?>
        <td class="r b"><?= money($l['amount']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <table style="margin-top:10pt; page-break-inside:avoid"><tr>
    <td style="padding-right:10pt">
      <?php if ($d['settle'] !== ''): ?><div class="box" style="margin-bottom:6pt"><div class="lbl">Settled</div><?= e($d['settle']) ?></div><?php endif; ?>
      <?php if ($d['note']): ?><div class="box"><div class="lbl">Note</div><?= pdf_text((string) $d['note'], 8) ?></div><?php endif; ?></td>
    <td style="width:200pt">
      <table class="sum">
        <?php if ($withGst): ?><tr><td>Value before GST</td><td class="r"><?= money($d['taxable']) ?></td></tr>
          <?php if ($d['cgst'] === null): ?><tr><td>GST</td><td class="r"><?= money($d['gst']) ?></td></tr>
          <?php elseif ($d['igst'] > 0): ?><tr><td>IGST</td><td class="r"><?= money($d['igst']) ?></td></tr>
          <?php else: ?><tr><td>CGST</td><td class="r"><?= money($d['cgst']) ?></td></tr><tr><td>SGST</td><td class="r"><?= money($d['sgst']) ?></td></tr><?php endif; ?><?php endif; ?>
        <?php if (abs($d['round']) >= 0.005): ?><tr><td>Round off</td><td class="r"><?= money($d['round']) ?></td></tr><?php endif; ?>
        <tr><td class="b navy" style="border-top:1pt solid #1e3a8a"><?= $buy ? 'Debit amount' : 'Credit amount' ?></td><td class="r b navy" style="border-top:1pt solid #1e3a8a">₹ <?= money($d['total']) ?></td></tr></table>
      <div class="r" style="margin-top:14pt">For <?= pdf_text(company_name(), 8, true) ?></div><div class="r muted" style="margin-top:30pt">Authorised Signatory</div></td>
  </tr></table>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}
