<?php
/**
 * Sales documents kept in the quotations table (quotations.doc_kind, migration V036):
 *   quote      Quotation         QT/…  price offer; no stock movement
 *   proforma   Proforma invoice  PI/…  advance bill before the real GST invoice; no stock movement
 *   challan    Delivery challan  DC/…  goods sent without a bill: stock goes OUT when it is saved, comes back when it
 *                                      is cancelled; converting it to a bill does not move the stock again
 * All three share the form (quotations/edit.php), list (index.php), print and "Convert to Bill" (view.php).
 * Before V036 only quotations exist, and everything here behaves as before.
 */
require_once __DIR__ . '/functions.php';

/** kind => [title on screen, printed heading, number prefix setting / default, icon, NAV key] */
const SALES_DOC_KINDS = [
    'quote'    => ['Quotation',        'QUOTATION',        ['quote_prefix', 'QT'],    'bi-file-earmark-text', 'quotations'],
    'proforma' => ['Proforma Invoice', 'PROFORMA INVOICE', ['proforma_prefix', 'PI'], 'bi-file-earmark-ruled', 'proformas'],
    'challan'  => ['Delivery Challan', 'DELIVERY CHALLAN', ['challan_prefix', 'DC'],  'bi-truck-flatbed',     'challans'],
];

/** Has the database got quotations.doc_kind (migration V036)? */
function sales_docs_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM quotations LIKE 'doc_kind'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** A valid kind from user input ('quote' when unknown or before V036). */
function sales_doc_kind($k): string
{
    return sales_docs_ready() && isset(SALES_DOC_KINDS[$k]) ? (string) $k : 'quote';
}

function sales_doc_label(string $kind): string { return SALES_DOC_KINDS[$kind][0] ?? 'Quotation'; }
function sales_doc_heading(string $kind): string { return SALES_DOC_KINDS[$kind][1] ?? 'QUOTATION'; }

function next_sales_doc_no(string $kind): string
{
    [$set, $def] = SALES_DOC_KINDS[$kind][2] ?? SALES_DOC_KINDS['quote'][2];
    return next_doc_no('quotations', 'quote_no', (string) setting($set, $def));
}

/** Status words per kind (the stored enum stays pending / accepted / rejected / converted). */
function sales_doc_status(string $kind, string $status): string
{
    if ($kind === 'challan') return ['pending' => 'delivered', 'accepted' => 'delivered', 'rejected' => 'cancelled', 'converted' => 'billed'][$status] ?? $status;
    if ($kind === 'proforma') return ['pending' => 'open', 'accepted' => 'accepted', 'rejected' => 'cancelled', 'converted' => 'billed'][$status] ?? $status;
    return $status;
}

/** Delivery challan: its goods go out of stock (+1) or come back (-1). */
function challan_stock(int $docId, int $dir, string $why): void
{
    $doc = one("SELECT quote_no FROM quotations WHERE id = ?", [$docId]);
    foreach (all("SELECT item_id, qty FROM quotation_items WHERE quotation_id = ? AND item_id IS NOT NULL", [$docId]) as $l) {
        move_stock((int) $l['item_id'], -$dir * (float) $l['qty'], $dir > 0 ? 'sale' : 'adjustment', 'challan', $docId, $why . ' ' . ($doc['quote_no'] ?? ''));
    }
}

/**
 * A new quotation / proforma / challan from the app. Lines: [{item_id, desc, qty, rate (with GST), disc (₹ off, with GST)}].
 * $d: customer_id, customer_name, customer_phone, date, valid_until, vehicle_no, extra_discount, notes, uuid (a retry on a
 * bad connection never makes two). Throws RuntimeException with a message for the user. Returns the document's id.
 */
function sales_doc_create(string $kind, array $lines, array $d, int $userId): int
{
    $uuid = preg_match('/^[a-z0-9-]{10,40}$/i', (string) ($d['uuid'] ?? '')) ? (string) $d['uuid'] : null;
    $hasUuid = $uuid !== null && (bool) all("SHOW COLUMNS FROM quotations LIKE 'client_uuid'");
    if ($hasUuid && ($was = (int) scalar("SELECT id FROM quotations WHERE client_uuid = ? AND created_by = ?", [$uuid, $userId]))) return $was;
    $custId = (int) ($d['customer_id'] ?? 0) ?: null;
    $c = $custId ? one("SELECT * FROM customers WHERE id = ?", [$custId]) : null;
    if ($custId && !$c) throw new RuntimeException('Customer not found.');
    $date = (string) ($d['date'] ?? '') ?: today();
    if ($date > today()) throw new RuntimeException('The date is in the future.');
    $gstOn = gst_on();
    $rows = []; $gross = 0.0;
    foreach ($lines as $l) {
        $qty = num($l['qty'] ?? 0);
        if ($qty <= 0) continue;
        $it = (int) ($l['item_id'] ?? 0) ? one("SELECT * FROM items WHERE id = ? AND " . item_sql('id'), [(int) $l['item_id']]) : null;
        $desc = trim((string) ($l['desc'] ?? '')) ?: (string) ($it['name'] ?? '');
        if ($desc === '') continue;
        $amt = max(0, round($qty * max(0, num($l['rate'] ?? 0)) - max(0, num($l['disc'] ?? 0)), 2));
        $rows[] = ['it' => $it, 'desc' => mb_substr($desc, 0, 200), 'qty' => $qty, 'rate' => max(0, num($l['rate'] ?? 0)), 'amt' => $amt,
                   'gst' => $gstOn ? ($it ? (float) $it['gst_rate'] : num($l['gst'] ?? 0)) : 0.0];
        $gross += $amt;
    }
    if (!$rows) throw new RuntimeException('Add at least one product.');
    // the discount on the whole document goes onto the lines by value, so "Convert to bill" keeps it
    $extra = min($gross, max(0, num($d['extra_discount'] ?? 0)));
    $left = $extra; $sub = $disc = $gst = $total = 0.0;
    foreach ($rows as $i => &$r) {
        $cut = $i === count($rows) - 1 ? $left : ($gross > 0 ? round($extra * $r['amt'] / $gross, 2) : 0);
        $left = round($left - $cut, 2);
        $r['amt'] = max(0, round($r['amt'] - $cut, 2));
        $taxable = round($r['amt'] / (1 + $r['gst'] / 100), 2);
        $x = $r['rate'] / (1 + $r['gst'] / 100);
        $r['ex'] = round($x, 2);
        if ($r['ex'] * $r['qty'] < $taxable) $r['ex'] = ceil(round($x * 100, 6)) / 100;   // the rate has 2 decimals: rounded up, the difference is in the discount
        $off = round($r['ex'] * $r['qty'] - $taxable, 2);
        $r['off'] = max(0, $off);
        $sub += $r['ex'] * $r['qty']; $disc += $r['off']; $gst += $r['amt'] - $taxable; $total += $r['amt'];
    }
    unset($r);
    $state = (string) setting('company_state_code', '33');
    $data = [
        'quote_no' => '', 'customer_id' => $custId, 'customer_name' => $c['name'] ?? (mb_substr(trim((string) ($d['customer_name'] ?? '')), 0, 150) ?: 'Customer'),
        'customer_phone' => ($c ? ($c['whatsapp'] ?: $c['phone']) : mb_substr(trim((string) ($d['customer_phone'] ?? '')), 0, 20)) ?: null,
        'quote_date' => $date, 'valid_until' => $kind === 'challan' ? null : ((string) ($d['valid_until'] ?? '') ?: date('Y-m-d', strtotime("$date +15 days"))),
        'is_interstate' => $gstOn && $c && $c['state_code'] && $c['state_code'] !== $state ? 1 : 0,
        'subtotal' => round($sub, 2), 'discount' => round($disc, 2), 'gst_amount' => round($gst, 2), 'total' => round($total, 2),
        'notes' => mb_substr(trim((string) ($d['notes'] ?? '')), 0, 400) ?: null, 'created_by' => $userId,
    ];
    if (sales_docs_ready()) $data += ['doc_kind' => $kind, 'vehicle_no' => $kind === 'challan' && !serials_imei() ? (mb_substr(strtoupper(trim((string) ($d['vehicle_no'] ?? ''))), 0, 20) ?: null) : null];
    if ($hasUuid) $data['client_uuid'] = $uuid;
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $data['quote_no'] = next_sales_doc_no($kind);
        $id = (int) insert('quotations', $data);
        foreach ($rows as $r) insert('quotation_items', ['quotation_id' => $id, 'item_id' => $r['it'] ? (int) $r['it']['id'] : null, 'part_number' => $r['it']['part_number'] ?? null,
            'description' => $r['desc'], 'hsn_code' => ($r['it']['hsn_code'] ?? '') ?: null, 'qty' => $r['qty'], 'rate' => $r['ex'], 'discount' => $r['off'], 'gst_rate' => $r['gst'], 'amount' => $r['amt']]);
        if ($kind === 'challan') challan_stock($id, 1, 'Delivery challan');   // the goods leave the shop now
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return $id;
}

/**
 * Convert to a GST bill (website and app): stock goes down, except for a challan, whose goods already left.
 * Throws RuntimeException when it was converted or cancelled already. Returns the bill's [id, number].
 */
function sales_doc_convert(int $id, int $userId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $qn = one("SELECT * FROM quotations WHERE id = ? FOR UPDATE", [$id]);
        if (!$qn) throw new RuntimeException('Not found.');
        $kind = sales_doc_kind($qn['doc_kind'] ?? 'quote');
        $label = strtolower(sales_doc_label($kind));
        if ($qn['status'] === 'converted') throw new RuntimeException("This $label is already billed.");
        if ($kind === 'challan' && $qn['status'] === 'rejected') throw new RuntimeException('This challan is cancelled. Reopen it first.');
        $items = all("SELECT * FROM quotation_items WHERE quotation_id = ?", [$id]);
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
        $invNo = next_invoice_no(setting('invoice_prefix', 'VEN'), today());   // the shop's one bill series (same as New Bill)
        $invId = insert('invoices', [
            'invoice_no' => $invNo, 'invoice_type' => 'gst', 'customer_id' => $qn['customer_id'],
            'customer_name' => $qn['customer_name'], 'customer_phone' => $qn['customer_phone'],
            'invoice_date' => today(), 'is_interstate' => $qn['is_interstate'],
            'subtotal' => round($sub, 2), 'discount' => round($disc, 2), 'taxable_value' => round($taxable, 2),
            'cgst' => round($cgst, 2), 'sgst' => round($sgst, 2), 'igst' => round($igst, 2),
            'round_off' => $ro, 'total' => $total, 'paid_amount' => 0, 'status' => 'unpaid',
            'notes' => "From $label " . $qn['quote_no'], 'created_by' => $userId,
        ] + ($kind === 'challan' && !empty($qn['vehicle_no']) && !serials_imei() ? ['vehicle_no' => $qn['vehicle_no']] : []));
        foreach ($rows as $r) {
            $it = $r['it'];
            insert('invoice_items', [
                'invoice_id' => $invId, 'item_id' => $it['item_id'], 'part_number' => $it['part_number'],
                'description' => $it['description'], 'hsn_code' => $it['hsn_code'], 'qty' => $it['qty'],
                'rate' => $it['rate'], 'discount' => $it['discount'], 'gst_rate' => $it['gst_rate'],
                'taxable_amount' => round($r['ta'], 2), 'cgst' => round($r['c'], 2), 'sgst' => round($r['s'], 2),
                'igst' => round($r['ig'], 2), 'amount' => round($r['ta'] + $r['tax'], 2),
            ]);
            if ($it['item_id'] && $kind === 'challan') q("UPDATE stock_movements SET ref_type = 'invoice', ref_id = ?, note = CONCAT(COALESCE(note, ''), ' → bill ', ?) WHERE ref_type = 'challan' AND ref_id = ? AND item_id = ? AND qty_change < 0 ORDER BY id DESC LIMIT 1", [$invId, $invNo, $id, (int) $it['item_id']]);
            elseif ($it['item_id']) move_stock((int) $it['item_id'], -$it['qty'], 'sale', 'invoice', $invId, 'Bill ' . $invNo . " (from $label)");
        }
        q("UPDATE quotations SET status = 'converted', converted_invoice_id = ? WHERE id = ?", [$invId, $id]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return [(int) $invId, $invNo];
}

/** A4 PDF of a quotation / proforma / challan, to share from the app. Rates are shown with GST, as on the app's screens. */
function sales_doc_pdf_bytes(array $qn): string
{
    require_once __DIR__ . '/invoice_pdf.php';
    $kind = sales_doc_kind($qn['doc_kind'] ?? 'quote');
    $lines = all("SELECT l.*, i.unit FROM quotation_items l LEFT JOIN items i ON i.id = l.item_id WHERE l.quotation_id = ? ORDER BY l.id", [$qn['id']]);
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $gst = (float) $qn['gst_amount'] > 0;
    $d = fn($x) => date('d-M-Y', strtotime($x));
    ob_start(); ?>
<!doctype html><html><head><meta charset="utf-8"><style>
  @page { size: A4; margin: 28pt 28pt 40pt 28pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.4; }
  table { border-collapse: collapse; width: 100%; } td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .muted { color: #6b7280; } .navy { color: #1e3a8a; }
  .title { background: #1e3a8a; color: #fff; font-size: 11pt; font-weight: bold; text-align: center; padding: 7pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 7pt 9pt; } .lbl { font-size: 6.8pt; color: #6b7280; font-weight: bold; }
  .li { margin-top: 10pt; } .li th { background: #1e3a8a; color: #fff; font-size: 7.4pt; padding: 5pt; text-align: left; } .li th.r { text-align: right; }
  .li thead { display: table-header-group; } .li tr { page-break-inside: avoid; } .li td { padding: 5pt; border-bottom: 0.5pt solid #d8dee8; }
  .sum td { padding: 3pt 5pt; }
</style></head><body>
<table><tr><?php if ($logo): ?><td style="width:62pt"><img src="<?= $logo ?>" style="width:56pt"></td><?php endif; ?>
  <td><div class="navy b" style="font-size:15pt"><?= pdf_text(company_name(), 15, true, '#1e3a8a') ?></div>
    <div style="font-size:7.6pt"><?= pdf_text($addr, 7.6) ?><br><?= e(implode('  |  ', array_filter([setting('company_phone', '') ? 'Ph: ' . setting('company_phone', '') : '', setting('company_gstin', '') ? 'GSTIN: ' . setting('company_gstin', '') : '']))) ?></div></td>
  <td style="width:160pt"><div class="title"><?= e(sales_doc_heading($kind)) ?></div></td></tr></table>
<table style="margin-top:10pt"><tr>
  <td style="width:58%; padding-right:8pt"><div class="box"><div class="lbl">TO</div><div class="b" style="font-size:10pt"><?= pdf_text((string) $qn['customer_name'], 10, true) ?></div><?= e((string) $qn['customer_phone']) ?></div></td>
  <td><div class="box"><table><tr><td class="muted">No.</td><td class="r b"><?= e($qn['quote_no']) ?></td></tr><tr><td class="muted">Date</td><td class="r b"><?= $d($qn['quote_date']) ?></td></tr>
    <?php if ($qn['valid_until']): ?><tr><td class="muted">Valid until</td><td class="r b"><?= $d($qn['valid_until']) ?></td></tr><?php endif; ?>
    <?php if (!empty($qn['vehicle_no']) && !serials_imei()): ?><tr><td class="muted">Vehicle</td><td class="r b"><?= e($qn['vehicle_no']) ?></td></tr><?php endif; ?></table></div></td></tr></table>
<?php if ($qn['status'] === 'rejected'): ?><div class="b" style="color:#b91c1c; font-size:11pt; margin-top:8pt">CANCELLED</div><?php endif; ?>
<table class="li"><thead><tr><th style="width:24pt">SNO</th><th>Item</th><?php if ($hsn = $gst && array_filter($lines, fn($l) => trim((string) $l['hsn_code']) !== '')): ?><th style="width:52pt">HSN</th><?php endif; ?><th class="r" style="width:60pt">Qty</th><th class="r" style="width:72pt">Rate<?= $gst ? ' with GST' : '' ?></th><?php if ($gst): ?><th class="r" style="width:36pt">GST%</th><?php endif; ?><th class="r" style="width:74pt">Amount</th></tr></thead><tbody>
<?php foreach ($lines as $n => $l): ?><tr><td class="muted"><?= $n + 1 ?></td><td><?= pdf_text((string) $l['description'], 8) ?></td><?= $hsn ? '<td>' . e(trim((string) $l['hsn_code'])) . '</td>' : '' ?>
  <td class="r"><?= e(qty_fmt($l['qty'])) ?> <?= e((string) $l['unit']) ?></td><td class="r"><?= money((float) $l['qty'] > 0 ? $l['amount'] / $l['qty'] : 0) ?></td><?php if ($gst): ?><td class="r"><?= e(qty_fmt($l['gst_rate'])) ?></td><?php endif; ?><td class="r b"><?= money($l['amount']) ?></td></tr><?php endforeach; ?>
</tbody></table>
<table style="margin-top:10pt; page-break-inside:avoid"><tr><td style="padding-right:12pt"><b>In words:</b> <?= e(amount_words($qn['total'])) ?>
  <?php if ($qn['notes']): ?><div style="margin-top:5pt"><b>Note:</b> <?= pdf_text((string) $qn['notes'], 8) ?></div><?php endif; ?>
  <div class="muted" style="margin-top:6pt"><?= $kind === 'challan' ? 'Goods sent for delivery. This is not a tax invoice; a bill follows.' : ($kind === 'proforma' ? 'This is a proforma invoice, not a tax invoice. The invoice is issued on supply.' : 'Prices are valid until the date above and subject to stock.') ?></div></td>
  <td style="width:190pt"><table class="sum"><?php if ($gst): ?><tr><td>Value before GST</td><td class="r"><?= money($qn['total'] - $qn['gst_amount']) ?></td></tr><tr><td>GST</td><td class="r"><?= money($qn['gst_amount']) ?></td></tr><?php endif; ?>
    <tr><td class="b navy" style="border-top:1pt solid #1e3a8a; font-size:10pt">Total</td><td class="r b navy" style="border-top:1pt solid #1e3a8a; font-size:10pt">₹ <?= money($qn['total']) ?></td></tr></table>
    <div class="r" style="margin-top:14pt">For <?= pdf_text(company_name(), 8, true) ?></div><div class="r muted" style="margin-top:30pt">Authorised Signatory</div></td></tr></table>
</body></html>
<?php
    return invoice_pdf_render(ob_get_clean())->output();
}
