<?php
/**
 * GST invoice in the classic Tally layout (the grocery default; Settings → Company → Bill design):
 * seller + invoice details, buyer, transport; one ruled items table with Sl No, Description of Goods HSN/SAC, GST Rate,
 * Quantity, Rate (Incl. of Tax), Rate, per, Amount; discount / CGST / SGST / round off inside the table; amount in words;
 * HSN-wise tax summary; declaration, bank details, customer's seal and authorised signatory.
 * Same data as the modern layout (invoice_pdf_data() or a merged day bill); $fillerH stretches the items table so the
 * totals sit at the foot of a one-page bill (invoice_pdf_bytes_for() finds the height).
 */

/** Unit as Tally prints it: KG -> KGS, PKT -> PKTS. */
function tally_unit(string $u): string
{
    return in_array($u, ['KG', 'PKT', 'BAG', 'BOX', 'LTR', 'TIN', 'JAR', 'BOTTLE'], true) ? $u . 'S' : $u;
}

function invoice_pdf_tally_html(array $data, int $fillerH = 0, bool $noGst = false): string
{
    [$inv, $items, $cust] = $data;
    $gstOn = $inv['invoice_type'] === 'gst' && !$noGst;
    $fold  = $noGst && $inv['invoice_type'] === 'gst';          // "without GST" view of a GST bill: GST folded into the rates
    $inter = (bool) $inv['is_interstate'];
    $m = fn($n) => number_format((float) $n, 2, '.', ',');
    $words = fn($n) => bill_lang() === 'ta' ? amount_words_ta($n) : (bill_lang() !== 'en' ? amount_words_lang(bill_lang(), $n) : 'INR ' . preg_replace('/\s*Rupees Only$/', '', amount_words($n)) . ' Only');

    // lines: Amount = value before GST (after any line discount), as Tally prints it
    $sumLines = $sumQty = $lineDisc = 0.0;
    $units = [];
    foreach ($items as &$it) {
        $g = (float) $it['gst_rate'];
        $it['_unit'] = strtoupper(trim((string) ($it['unit'] ?? '')) ?: 'NOS');
        $it['_rate_incl'] = round((float) $it['rate'] * (1 + $g / 100), 2);
        $it['_amt'] = $fold ? (float) $it['amount'] : (float) $it['taxable_amount'];
        $sumLines += $it['_amt']; $sumQty += (float) $it['qty']; $lineDisc += (float) $it['discount'];
        $units[$it['_unit']] = true;
    }
    unset($it);
    $showDisc = $lineDisc > 0.004;
    $sameUnit = count($units) === 1 ? array_key_first($units) : '';
    // quantity like Tally: weights / volumes with 3 decimals ("10.000 KGS"), counts without
    $qty = function ($q, string $unit): string {
        $u = rtrim($unit, 'S');
        $dec = in_array($u, ['KG', 'GM', 'LTR', 'ML', 'LITRE', 'MTR', 'METRE', 'QTL', 'TON'], true) ? 3 : 0;
        $n = $dec ? number_format((float) $q, 3, '.', ',') : qty_fmt($q);
        return $n . ' ' . tally_unit($unit);
    };

    // bill-level discount and taxes, exactly as saved: lines − discount + GST + round off = total
    // (without-GST view: lines include GST, so the discount is what is left between them and the total before round off)
    $billDisc = $fold ? max(0, round($sumLines - ((float) $inv['total'] - (float) $inv['round_off']), 2))
                      : max(0, round((float) $inv['discount'] - $lineDisc, 2));
    $taxVal = round($sumLines - $billDisc, 2);
    $cgst = $gstOn ? (float) $inv['cgst'] : 0.0; $sgst = $gstOn ? (float) $inv['sgst'] : 0.0; $igst = $gstOn ? (float) $inv['igst'] : 0.0;
    $round = round((float) $inv['total'] - ($taxVal + $cgst + $sgst + $igst), 2);
    $pct = $sumLines > 0 ? $billDisc / $sumLines * 100 : 0;
    $pctTxt = $billDisc > 0 && abs($pct - round($pct, 2)) < 0.006 ? rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') : '';

    // HSN-wise tax summary: discount shared in proportion, rows made to add up to the bill's figures
    $hsn = [];
    if ($gstOn) {
        $share = $sumLines > 0 ? $billDisc / $sumLines : 0;
        foreach ($items as $it) {
            $k = ($it['hsn_code'] ?: '—') . '|' . (float) $it['gst_rate'];
            $hsn[$k] ??= ['hsn' => $it['hsn_code'] ?: '—', 'rate' => (float) $it['gst_rate'], 'tv' => 0.0];
            $hsn[$k]['tv'] += (float) $it['taxable_amount'] * (1 - $share);
        }
        $taxTot = $cgst + $sgst + $igst;
        $calc = 0.0;
        foreach ($hsn as &$h) { $h['tv'] = round($h['tv'], 2); $h['tax'] = round($h['tv'] * $h['rate'] / 100, 2); $calc += $h['tax']; }
        unset($h);
        if ($hsn) {   // paisa difference from rounding goes to the biggest row
            uasort($hsn, fn($a, $b) => $b['tv'] <=> $a['tv']);
            $first = array_key_first($hsn);
            $hsn[$first]['tax'] = round($hsn[$first]['tax'] + $taxTot - $calc, 2);
            $hsn[$first]['tv'] = round($hsn[$first]['tv'] + $taxVal - array_sum(array_column($hsn, 'tv')), 2);
        }
    }

    // free goods given with the bill
    $free = [];
    if (!empty($inv['id']) && empty($inv['_day_bill'])) {
        require_once APP_ROOT . '/includes/stock_ops.php';
        foreach (invoice_free_lines((int) $inv['id']) as $fl) {
            $fl['_unit'] = strtoupper((string) scalar("SELECT unit FROM items WHERE id = ?", [$fl['item_id']]) ?: 'NOS');
            $sumQty += (float) $fl['qty'];   // free goods count in the total quantity, as on Tally bills
            $units[$fl['_unit']] = true;
            $free[] = $fl;
        }
        $sameUnit = count($units) === 1 ? array_key_first($units) : '';
    }

    $logo  = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 260);
    $sign  = pdf_image_uri(company_signature_abs(), 260);
    require_once APP_ROOT . '/includes/upi.php';
    $pay   = !empty($inv['_day_bill']) ? null : invoice_upi_qr($inv);
    $co    = company_name();
    $addr  = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) setting('company_address', '')))));
    $state = (string) setting('company_state', '') ?: (GST_STATES[setting('company_state_code', '33')] ?? '');
    $stCode = (string) setting('company_state_code', '');
    $bank = [];
    foreach (preg_split('/\r?\n|\\\\n/', (string) setting('bank_details', '')) as $ln) {
        if (trim($ln) === '') continue;
        $p = explode(':', $ln, 2);
        $bank[] = count($p) === 2 ? [trim($p[0]), trim($p[1])] : ['', trim($ln)];
    }
    $custGst = $fold ? '' : (string) ($cust['gstin'] ?? '');
    $bCode = (string) (($cust['state_code'] ?? '') ?: ($custGst ? substr($custGst, 0, 2) : $stCode));
    $bState = GST_STATES[str_pad($bCode, 2, '0', STR_PAD_LEFT)] ?? $state;
    $vehicle = (string) (($inv['vehicle_no'] ?? '') ?: ($cust['vehicle_no'] ?? ''));
    $paid = (float) $inv['paid_amount'];
    $terms = $paid + 0.01 >= (float) $inv['total'] ? (string) $inv['payment_mode'] : ($paid > 0 ? $inv['payment_mode'] . ' / Credit' : 'Credit');
    if (!empty($inv['_day_bill'])) $terms = 'Cash / UPI';
    $title = !empty($inv['_receipt_of']) ? 'Receipt' : (!empty($inv['account_only']) ? 'Account Receipt' : ($gstOn ? 'Tax Invoice' : ($inv['invoice_type'] === 'gst' ? 'Invoice' : 'Bill of Supply')));
    $copy  = !empty($inv['_receipt_of']) ? 'Included in tax invoice ' . $inv['_receipt_of'] : (!empty($inv['_day_bill']) ? 'Day bill · Direct customers' : 'Original for Recipient');
    $decl  = (string) setting('invoice_declaration', '') ?: 'We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.';
    $termsTxt = trim((string) setting('invoice_terms', ''));

    // columns: [header, width pt, css class]
    $showHsn = (bool) array_filter($items, fn($it) => trim((string) $it['hsn_code']) !== '');   // its own column, only when a product has one
    $cols = [['SNO', 24, 'c'], ['Description of Goods', 0, '']];
    if ($showHsn) $cols[] = ['HSN/SAC', 46, 'c'];
    if ($gstOn) $cols[] = ['GST<br>Rate', 30, 'c'];
    $cols[] = ['Quantity', 58, 'r'];
    if ($gstOn) $cols[] = ['Rate<br><span class="sm">(Incl. of Tax)</span>', 50, 'r'];
    $cols[] = ['Rate', 50, 'r'];
    $cols[] = ['per', 28, 'c'];
    if ($showDisc) $cols[] = ['Disc.', 40, 'r'];
    $cols[] = ['Amount', 66, 'r'];
    $n = count($cols);
    $ix = array_flip(array_map(fn($c) => strip_tags(explode('<br>', $c[0])[0]), $cols));   // header text -> column index
    // a row of empty cells, with $set = [column index => html] filled in
    $row = function (array $set, string $cls = '') use ($cols) {
        $h = '<tr' . ($cls ? ' class="' . $cls . '"' : '') . '>';
        foreach ($cols as $i => [, , $c]) $h .= '<td class="' . $c . '">' . ($set[$i] ?? '') . '</td>';
        return $h . '</tr>';
    };
    $D = $ix['Description of Goods']; $A = $ix['Amount']; $Q = $ix['Quantity']; $P = $ix['per']; $RT = $ix['Rate'];

    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 20pt 22pt 26pt 22pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 7.6pt; color: #111; margin: 0; line-height: 1.25; }
  table { border-collapse: collapse; width: 100%; }
  td, th { vertical-align: top; padding: 0; }
  .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; } .i { font-style: italic; }
  .sm { font-size: 6.4pt; font-weight: normal; } .mut { color: #444; }
  .frame { border: 0.8pt solid #222; }
  .bl { border-left: 0.6pt solid #222; } .bt { border-top: 0.6pt solid #222; } .bb { border-bottom: 0.6pt solid #222; }
  .pad { padding: 3pt 6pt; }
  .k { font-size: 6.8pt; color: #333; }
  .v { font-weight: bold; font-size: 8.4pt; }
  .co { font-size: 13.5pt; font-weight: bold; letter-spacing: .2pt; }
  .meta td { border-bottom: 0.6pt solid #222; padding: 2pt 6pt; height: 19pt; }
  .meta td + td { border-left: 0.6pt solid #222; }
  .items th { font-size: 7pt; font-weight: bold; padding: 3pt 3pt; border-bottom: 0.6pt solid #222; border-left: 0.6pt solid #222; text-align: center; vertical-align: middle; background: #f2f2f2; }
  .items th:first-child, .items td:first-child { border-left: none; }
  .items td { padding: 1.4pt 3pt; border-left: 0.6pt solid #222; font-size: 7.7pt; }
  .items thead { display: table-header-group; }
  .items tr.it td { padding-top: 2.2pt; padding-bottom: 1.6pt; }
  .items td.desc { font-weight: bold; }
  .items .pn { font-weight: normal; font-size: 6.4pt; color: #444; }
  .items tr.sub td { padding-top: 1pt; }
  .items tr.sub td.r.amt { border-top: 0.6pt solid #222; }
  .items tr.adj td { font-weight: bold; }
  .items tr.tot td { border-top: 0.6pt solid #222; border-bottom: 0.6pt solid #222; padding: 3pt 3pt; font-weight: bold; }
  .items tr.tot td.grand { font-size: 10pt; }
  .hsn th { font-size: 6.6pt; font-weight: bold; padding: 1.3pt 3pt; border: 0.6pt solid #222; text-align: center; background: #f2f2f2; }
  .hsn td { font-size: 7.2pt; padding: 1.3pt 3pt; border: 0.6pt solid #222; text-align: right; }
  .hsn tr.t td { font-weight: bold; }
  .hsn tr > :first-child { border-left: none; } .hsn tr > :last-child { border-right: none; }
  .bank td { padding: 0.6pt 0; font-size: 7.4pt; }
</style></head>
<body>
  <table><tr>
    <td style="width:33%"></td>
    <td class="c b" style="font-size:12pt; letter-spacing:.6pt"><?= e($title) ?></td>
    <td style="width:33%" class="r i" ><span style="font-size:7pt">(<?= e(strtoupper($copy)) ?>)</span></td>
  </tr></table>

  <div class="frame" style="margin-top:3pt">
  <!-- seller | invoice details -->
  <table>
    <tr>
      <td style="width:52%" class="pad bb">
        <table><tr>
          <?php if ($logo): ?><td style="width:54pt; vertical-align:middle"><img src="<?= $logo ?>" style="width:48pt"></td><?php endif; ?>
          <td style="vertical-align:middle">
            <div class="co"><?= pdf_text(strtoupper($co), 13.5, true, '#111111', 230) ?></div>
            <?php if (setting('company_tagline')): ?><div class="i" style="font-size:7pt"><?= e(setting('company_tagline')) ?></div><?php endif; ?>
          </td>
        </tr></table>
        <div style="margin-top:3pt">
          <?php foreach ($addr as $a): ?><?= e($a) ?><br><?php endforeach; ?>
          <?php if ($state): ?>State Name : <?= e($state) ?><?= $stCode ? ', Code : ' . e($stCode) : '' ?><br><?php endif; ?>
          <?php if (setting('company_phone')): ?>Contact : <?= e(setting('company_phone')) ?><br><?php endif; ?>
          <?php if (setting('company_email')): ?>E-Mail : <?= e(setting('company_email')) ?><br><?php endif; ?>
          <?php if (!$fold && setting('company_gstin')): ?><b>GSTIN/UIN : <?= e(setting('company_gstin')) ?></b><?php endif; ?>
        </div>
      </td>
      <td class="bl bb" style="padding:0">
        <table class="meta">
          <?php // two in a row; a detail without a value is left out
          $meta = array_values(array_filter([['Invoice No.', $inv['invoice_no']], ['Dated', date('j-M-y', strtotime($inv['invoice_date']))], ['Mode/Terms of Payment', $terms],
              ["Buyer's Order Date", !empty($inv['order_date']) ? date('j-M-y', strtotime($inv['order_date'])) : ''],
              ['Motor Vehicle No.', serials_imei() ? '' : $vehicle], ['Bill of Lading/LR-RR No.', serials_imei() ? '' : (string) ($inv['lr_no'] ?? '')],   // mobile phone shop: no transport
              ['Place of Supply', $bState], ['Tax Type', $gstOn ? ($inter ? 'IGST' : 'CGST + SGST') : '']], fn($x) => trim((string) $x[1]) !== ''));
          foreach ($pairs = array_chunk($meta, 2) as $i => $pair): $last = $i === count($pairs) - 1 ? ' style="border-bottom:none"' : ''; ?>
          <tr><?php foreach ($pair as [$k, $v]): ?><td<?= $last ?><?= count($pair) === 1 ? ' colspan="2"' : ' width="50%"' ?>><div class="k"><?= e($k) ?></div><div class="v"><?= e($v) ?></div></td><?php endforeach; ?></tr>
          <?php endforeach; ?>
        </table>
      </td>
    </tr>
    <!-- buyer -->
    <tr>
      <td class="pad bb" colspan="2">
        <table><tr>
          <td style="width:52%">
            <div class="k">Buyer (Bill to)</div>
            <div class="b" style="font-size:9.5pt"><?= pdf_text(strtoupper($inv['customer_name'] ?: 'Cash'), 9.5, true, '#111111', 260) ?></div>
            <?php if (!empty($inv['customer_note'])): ?><div><?= pdf_text($inv['customer_note'], 7.8) ?></div><?php endif; ?>
            <?php $legal = trim((string) ($cust['legal_name'] ?? '')); if ($legal !== '' && strcasecmp($legal, (string) $inv['customer_name']) !== 0): ?><div><?= pdf_text($legal, 7.8) ?></div><?php endif; ?>
            <?php foreach (array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($cust['address'] ?? '')))) as $a): ?><div><?= pdf_text($a, 7.8) ?></div><?php endforeach; ?>
          </td>
          <td>
            <table class="bank">
              <?php if ($gstOn): ?><tr><td style="width:36%">GSTIN/UIN</td><td class="b">: <?= e($custGst ?: 'Unregistered') ?></td></tr><?php endif; ?>
              <tr><td style="width:36%">State Name</td><td>: <?= e($bState) ?><?= $bCode ? ', Code : ' . e($bCode) : '' ?></td></tr>
              <?php if ($inv['customer_phone']): ?><tr><td>Contact</td><td>: <?= e($inv['customer_phone']) ?></td></tr><?php endif; ?>
              <tr><td>Place of Supply</td><td>: <?= e($bState) ?></td></tr>
            </table>
          </td>
        </tr></table>
      </td>
    </tr>
  </table>

  <!-- items -->
  <table class="items">
    <thead><tr><?php foreach ($cols as [$h, $w]): ?><th<?= $w ? ' style="width:' . $w . 'pt"' : '' ?>><?= $h ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($items as $k => $it):
        $set = [0 => $k + 1, $D => pdf_text(strtoupper($it['description']), 7.8, true, '#111111', $showHsn ? 165 : 200)
                  . ($it['part_number'] && !feature_on('packs') ? '<br><span class="pn">' . e(biz('code')) . ': ' . e($it['part_number']) . '</span>' : '')
                  . '<div class="pn">' . serials_html($it['serials'] ?? null, '', 0, SERIALS_PER_ROW) . '</div>',
                $Q => '<b>' . e($qty($it['qty'], $it['_unit'])) . '</b>',
                $RT => $m($fold ? $it['_rate_incl'] : $it['rate']), $P => e(tally_unit($it['_unit'])), $A => '<b>' . $m($it['_amt']) . '</b>'];
        if ($gstOn) { $set[$ix['GST']] = pdf_num($it['gst_rate']) . ' %'; $set[$ix['Rate'] - 1] = $m($it['_rate_incl']); }
        if ($showDisc) $set[$ix['Disc.']] = (float) $it['discount'] > 0 ? $m($fold ? $it['discount'] * (1 + $it['gst_rate'] / 100) : $it['discount']) : '';
        if ($showHsn) $set[$ix['HSN/SAC']] = e(trim((string) $it['hsn_code']));
        echo $row($set, 'it');
        for ($i = SERIALS_PER_ROW, $c = count(serials_parse($it['serials'] ?? null)); $i < $c; $i += SERIALS_PER_ROW) echo $row([$D => '<div class="pn">' . serials_html($it['serials'], '', $i, SERIALS_PER_ROW) . '</div>']);
    endforeach; ?>
    <?php foreach ($free as $fl): echo $row([0 => '', $D => pdf_text(strtoupper($fl['description']), 7.8, true, '#111111', 170) . ' <b>(FREE)</b><br><span class="pn">'
            . e($fl['offer_name'] ?: $fl['reason']) . '</span>', $Q => '<b>' . e($qty($fl['qty'], $fl['_unit'])) . '</b>', $P => e(tally_unit($fl['_unit'])), $A => '0.00'], 'it'); endforeach; ?>
    <?php
        $adj = $billDisc > 0 || $gstOn || abs($round) >= 0.005;
        if ($adj) echo $row([$A => $m($sumLines)], 'sub');
        $lbl = fn($left, $right) => '<table><tr><td class="i" style="border:none; padding:0">' . $left . '</td><td class="r b i" style="border:none; padding:0">' . $right . '</td></tr></table>';
        if ($billDisc > 0) echo $row([$D => $lbl('Less :', 'Discount'), $RT => $pctTxt !== '' ? '(-)' . $pctTxt : '', $P => $pctTxt !== '' ? '%' : '', $A => '(-)' . $m($billDisc)], 'adj');
        if ($gstOn && $inter) echo $row([$D => $lbl('', 'IGST'), $A => $m($igst)], 'adj');
        if ($gstOn && !$inter) { echo $row([$D => $lbl('', 'CGST'), $A => $m($cgst)], 'adj'); echo $row([$D => $lbl('', 'SGST'), $A => $m($sgst)], 'adj'); }
        if (abs($round) >= 0.005) echo $row([$D => $lbl($round < 0 ? 'Less :' : '', 'Round Off'), $A => ($round < 0 ? '(-)' : '') . $m(abs($round))], 'adj');
    ?>
    <?php if ($fillerH > 0): ?><tr><?php for ($i = 0; $i < $n; $i++): ?><td style="height:<?= $fillerH ?>pt"></td><?php endfor; ?></tr><?php endif; ?>
    <?= $row([$D => '<div class="r">Total</div>', $Q => e($sameUnit ? $qty($sumQty, $sameUnit) : qty_fmt($sumQty)), $A => '<span class="grand">&#8377; ' . $m($inv['total']) . '</span>'], 'tot') ?>
    </tbody>
  </table>

  <div style="page-break-inside: avoid">
  <!-- amount in words -->
  <table><tr>
    <td class="pad bb"><span class="k">Amount Chargeable (in words)</span><br><b style="font-size:8.6pt"><?= e($words($inv['total'])) ?></b></td>
    <td class="pad bb r i" style="width:60pt">E. &amp; O.E</td>
  </tr></table>

  <?php if ($gstOn && $hsn): ?>
  <!-- HSN-wise tax summary -->
  <table class="hsn">
    <tr><th rowspan="2" style="text-align:left">HSN/SAC</th><th rowspan="2">Taxable<br>Value</th>
      <?php if ($inter): ?><th colspan="2">Integrated Tax</th><?php else: ?><th colspan="2">Central Tax</th><th colspan="2">State Tax</th><?php endif; ?>
      <th rowspan="2">Total<br>Tax Amount</th></tr>
    <tr><?php if ($inter): ?><th>Rate</th><th>Amount</th><?php else: ?><th>Rate</th><th>Amount</th><th>Rate</th><th>Amount</th><?php endif; ?></tr>
    <?php $sumTax = 0.0; foreach ($hsn as $h): $sumTax += $h['tax']; $half = round($h['tax'] / 2, 2); ?>
    <tr><td style="text-align:left"><?= e($h['hsn']) ?></td><td><?= $m($h['tv']) ?></td>
      <?php if ($inter): ?><td><?= pdf_num($h['rate']) ?>%</td><td><?= $m($h['tax']) ?></td>
      <?php else: ?><td><?= pdf_num($h['rate'] / 2) ?>%</td><td><?= $m($half) ?></td><td><?= pdf_num($h['rate'] / 2) ?>%</td><td><?= $m($h['tax'] - $half) ?></td><?php endif; ?>
      <td><?= $m($h['tax']) ?></td></tr>
    <?php endforeach; ?>
    <tr class="t"><td style="text-align:right">Total</td><td><?= $m($taxVal) ?></td>
      <?php if ($inter): ?><td></td><td><?= $m($igst) ?></td><?php else: ?><td></td><td><?= $m($cgst) ?></td><td></td><td><?= $m($sgst) ?></td><?php endif; ?>
      <td><?= $m($cgst + $sgst + $igst) ?></td></tr>
  </table>
  <div class="pad bb">Tax Amount (in words) : <b><?= e($words(round($cgst + $sgst + $igst))) ?></b></div>
  <?php endif; ?>

  <!-- declaration | bank -->
  <table>
    <tr>
      <td class="pad" style="width:50%">
        <?php if ($inv['notes']): ?><div style="margin-bottom:4pt"><span class="k">Remarks:</span><br><?= e($inv['notes']) ?></div><?php endif; ?>
        <div class="b" style="text-decoration:underline">Declaration</div>
        <div><?= e($decl) ?></div>
        <?php if ($termsTxt !== ''): ?><div class="mut" style="margin-top:3pt; font-size:6.8pt"><?= e($termsTxt) ?></div><?php endif; ?>
      </td>
      <td class="pad bl">
        <?php if ($bank): ?>
        <div class="b">Company's Bank Details</div>
        <table class="bank"><?php foreach ($bank as [$bk, $bv]): ?><tr><td style="width:38%"><?= e($bk) ?></td><td class="b"><?= $bk !== '' ? ': ' : '' ?><?= e($bv) ?></td></tr><?php endforeach; ?></table>
        <?php endif; ?>
        <?php if ($pay): ?>
        <table style="margin-top:4pt"><tr>
          <td style="width:58pt"><img src="<?= $pay['qr'] ?>" style="width:54pt; height:54pt"></td>
          <td style="vertical-align:middle; font-size:7pt">Scan &amp; pay by UPI<br><b style="font-size:9pt">&#8377; <?= $m($pay['amount']) ?></b>
            <?php if ($pay['upi'] !== ''): ?><br><?= e($pay['upi']) ?><?php endif; ?></td>
        </tr></table>
        <?php endif; ?>
      </td>
    </tr>
    <!-- signatures -->
    <tr>
      <td class="pad bt" style="vertical-align:bottom; height:46pt"><b>Customer's Seal and Signature</b></td>
      <td class="pad bt bl r" style="height:46pt">
        <div class="b">for <?= pdf_text(strtoupper($co), 7.8, true) ?></div>
        <?php if ($sign): ?><img src="<?= $sign ?>" style="height:26pt; margin:1pt 0"><?php else: ?><div style="height:26pt"></div><?php endif; ?>
        <div class="b">Authorised Signatory</div>
      </td>
    </tr>
  </table>
  </div>
  </div>
  <div class="c" style="margin-top:4pt; font-size:7pt">This is a Computer Generated Invoice</div>
</body></html>
<?php
    return (string) ob_get_clean();
}
