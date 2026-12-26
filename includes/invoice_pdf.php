<?php
require_once __DIR__ . '/pdf_lang.php';
/**
 * GST invoice PDF (A4, laid out like the shop's original Crystal Reports bill).
 *
 * Saved PDFs live in  bills/<financial year>/<customer>_<dd_mon_yyyy>_<invoice no>.pdf
 * e.g. bills/2026-27/lakshmi_solar_01_oct_2026_vasi_26_27_0024.pdf
 */

use Dompdf\Dompdf;
use Dompdf\Options;

require_once APP_ROOT . '/vendor/autoload.php';

defined('INVOICE_PDF_DIR') || define('INVOICE_PDF_DIR', APP_ROOT . '/bills');

function pdf_slug(string $s): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $s), '_'));
    return $s === '' ? 'x' : $s;
}

/** Absolute path where an invoice's PDF is stored. */
function invoice_pdf_path(array $inv): string
{
    $name = pdf_slug($inv['customer_name'] ?: 'walk_in')
        . '_' . strtolower(date('d_M_Y', strtotime($inv['invoice_date'])))
        . '_' . pdf_slug($inv['invoice_no']) . '.pdf';
    return INVOICE_PDF_DIR . '/' . fin_year_full($inv['invoice_date']) . '/' . $name;
}

/** Image file -> data: URI, downscaled to $maxW px wide so the PDF stays small. */
function pdf_image_uri(?string $abs, int $maxW = 360): ?string
{
    if (!$abs || !is_file($abs) || !($info = @getimagesize($abs))) return null;
    [$w, $h] = $info;
    $src = @imagecreatefromstring(file_get_contents($abs));
    if (!$src) return null;
    if ($w > $maxW) {
        $nh = (int) round($h * $maxW / $w);
        $dst = imagecreatetruecolor($maxW, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $maxW, $nh, $w, $h);
        $src = $dst;
    } else {
        imagesavealpha($src, true);
    }
    ob_start();
    imagepng($src, null, 9);
    return 'data:image/png;base64,' . base64_encode(ob_get_clean());
}

function company_signature_abs(): ?string
{
    $rel = (string) setting('company_signature', '');
    $abs = $rel !== '' ? APP_ROOT . '/' . ltrim($rel, '/') : '';
    return $abs !== '' && is_file($abs) ? $abs : null;
}

/** Does the text contain Tamil letters? */
function has_tamil(?string $s): bool
{
    return (bool) preg_match('/[\x{0B80}-\x{0BFF}]/u', (string) $s);
}

/**
 * Text for a PDF. dompdf cannot join Tamil letters (vowel signs land in the wrong place), so text with Tamil is drawn by
 * ImageMagick + Pango (which shapes it correctly) into a sharp transparent picture placed inline. Other text: escaped as is.
 * $pt = font size, $maxPt = widest the picture may be (shrunk to fit). Falls back to plain text when Imagick / Pango is missing.
 */
function pdf_text(?string $s, float $pt = 8, bool $bold = false, string $color = '#111827', float $maxPt = 0): string
{
    $s = (string) $s;
    // names / addresses / product names: never translated on Tamil bills (includes/pdf_lang.php)
    if (!pdf_needs_picture($s) || !class_exists('Imagick')) return '<span translate="no">' . e($s) . '</span>';
    static $cache = [];
    $key = md5("$s|$pt|$bold|$color|$maxPt");
    if (isset($cache[$key])) return $cache[$key];
    try {
        $im = new Imagick();
        $im->setResolution(288, 288);                         // 4 px per pt: crisp when printed
        $im->setBackgroundColor(new ImagickPixel('transparent'));
        $im->readImage('pango:<span font="DejaVu Sans, ' . (function_exists('pdf_pango_fonts') ? pdf_pango_fonts() : 'Lohit Tamil, Noto Sans Tamil') . ', Latha ' . round($pt * 1.06, 1) . '"' . ($bold ? ' weight="bold"' : '')
            . ' foreground="' . preg_replace('/[^#0-9a-fA-F]/', '', $color) . '">' . htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</span>');
        $im->setImageFormat('png');
        $w = $im->getImageWidth() / 4; $h = $im->getImageHeight() / 4;
        if ($maxPt > 0 && $w > $maxPt) { $h *= $maxPt / $w; $w = $maxPt; }
        $out = '<img src="data:image/png;base64,' . base64_encode($im->getImageBlob()) . '" style="width:' . round($w, 2) . 'pt; height:' . round($h, 2)
             . 'pt; vertical-align:middle" alt="' . e($s) . '">';
        $im->clear();
    } catch (Throwable $e) {
        $out = e($s);
    }
    return $cache[$key] = $out;
}

/** Bill design: a key of BILL_DESIGNS (includes/doc_designs.php). 'tally' has its own layout, the others are made from 'modern'. */
function invoice_layout(): string
{
    require_once __DIR__ . '/doc_designs.php';
    return design_of('bill');
}

/** "Rupees Ten Thousand Two Hundred Fifty Only" */
function amount_words_rupees($n): string
{
    if (bill_lang() === 'ta') return amount_words_ta($n);
    if (bill_lang() !== 'en') return amount_words_lang(bill_lang(), $n);
    $w = amount_words($n);
    return 'Rupees ' . preg_replace('/\s*Rupees Only$/', '', $w) . ' Only';
}

/** Trim trailing zeros: 18.00 -> 18, 2.50 -> 2.5 */
function pdf_num($n): string
{
    return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
}

/** GST state code -> state name (for "Place of Supply"). */
const GST_STATES = ['01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
    '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
    '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya',
    '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
    '24' => 'Gujarat', '26' => 'Dadra & Nagar Haveli and Daman & Diu', '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa',
    '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman & Nicobar Islands',
    '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh'];

function gst_state_label(?string $code): string
{
    $code = str_pad(substr(preg_replace('/\D/', '', (string) $code), 0, 2), 2, '0', STR_PAD_LEFT);
    return isset(GST_STATES[$code]) ? GST_STATES[$code] . ' (' . $code . ')' : '';
}

/**
 * Build the invoice HTML that dompdf renders.
 * $noGst: show a GST bill as a plain bill (GST-inclusive rates, no tax columns / GSTIN). Same total.
 */
function invoice_pdf_html(int $id, int $fillerH = 0, bool $noGst = false): string
{
    return invoice_pdf_html_for(invoice_pdf_data($id), $fillerH, $noGst);
}

/** [invoice row, its lines, customer row|null] for a stored bill. */
function invoice_pdf_data(int $id): array
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
    if (!$inv) throw new RuntimeException("Invoice $id not found");
    $items = all("SELECT ii.*, i.unit FROM invoice_items ii LEFT JOIN items i ON i.id = ii.item_id WHERE ii.invoice_id = ? ORDER BY ii.id", [$id]);
    $cust  = $inv['customer_id'] ? one("SELECT * FROM customers WHERE id = ?", [$inv['customer_id']]) : null;
    return [$inv, $items, $cust];
}

/**
 * Invoice HTML from data: a stored bill (invoice_pdf_data) or a merged day bill (day_bill_pdf_data).
 * Extra keys on $inv: _day_bill (merged GST bill of the day's receipts), _receipt_of (receipt: the day bill number it belongs to).
 */
function invoice_pdf_html_for(array $data, int $fillerH = 0, bool $noGst = false): string
{
    return pdf_lang_html(invoice_pdf_html_layout($data, $fillerH, $noGst));   // Tamil bills: Settings → bill language
}

/** The bill in the chosen design, in English. */
function invoice_pdf_html_layout(array $data, int $fillerH = 0, bool $noGst = false): string
{
    $design = invoice_layout();
    if ($design === 'tally') {
        require_once __DIR__ . '/invoice_pdf_tally.php';
        return invoice_pdf_tally_html($data, $fillerH, $noGst);
    }
    [$inv, $items, $cust] = $data;
    $incl  = $noGst && $inv['invoice_type'] === 'gst';   // fold GST into the rates
    $gstOn = $inv['invoice_type'] === 'gst' && !$noGst;
    $inter = (bool) $inv['is_interstate'];

    // Totals as printed on the bill
    $gross = $taxTotal = $lineDisc = $taxable = $qtyTotal = 0.0;
    $slabs = []; // gst% => [taxable, tax]
    foreach ($items as &$it) {
        // GST shown per line = taxable x rate (avoids the paisa drift of summing rounded CGST+SGST halves)
        $tax = $it['_tax'] = round($it['taxable_amount'] * $it['gst_rate'] / 100, 2);
        $gross += $it['amount']; $taxTotal += $tax; $lineDisc += $it['discount'];
        $taxable += $it['taxable_amount']; $qtyTotal += $it['qty'];
        $k = pdf_num($it['gst_rate']);
        $slabs[$k] ??= [0.0, 0.0];
        $slabs[$k][0] += $it['taxable_amount'];
        $slabs[$k][1] += $tax;
    }
    unset($it);
    ksort($slabs, SORT_NUMERIC);
    $billDisc = max(0, round($inv['discount'] - $lineDisc, 2));
    // Totals box: GST from the lines (same figures as the GST table), so Taxable + GST = Gross Total and
    // Gross − Discount + Round Off = Net Total exactly. (The stored CGST/SGST are rounded halves per bill and can drift by
    // a paisa or two — visible on a day bill that adds many receipts.) Falls back to the stored figures if that would
    // need a round-off of a rupee or more.
    $shown = ['cgst' => (float) $inv['cgst'], 'sgst' => (float) $inv['sgst'], 'igst' => (float) $inv['igst'], 'gross' => $gross, 'round' => (float) $inv['round_off']];
    if ($inv['invoice_type'] === 'gst' && !$noGst) {
        $tt = round($taxTotal, 2);
        $cg = $inv['is_interstate'] ? 0.0 : round($tt / 2, 2);
        $try = ['cgst' => $cg, 'sgst' => $inv['is_interstate'] ? 0.0 : round($tt - $cg, 2), 'igst' => $inv['is_interstate'] ? $tt : 0.0,
                'gross' => round($taxable + $tt, 2)];
        $try['round'] = round((float) $inv['total'] - ($try['gross'] - $billDisc), 2);
        if (abs($try['round']) < 1) $shown = $try;
    }
    if ($incl) {
        $lineDisc = 0.0;
        foreach ($items as &$it) {
            $f = 1 + $it['gst_rate'] / 100;
            $it['rate'] = round($it['rate'] * $f, 2);
            $it['discount'] = round($it['discount'] * $f, 2);
            $lineDisc += $it['discount'];
        }
        unset($it);
    }
    $showDisc = $lineDisc > 0;
    $showHsn = (bool) array_filter($items, fn($it) => trim((string) $it['hsn_code']) !== '');   // its own column, only when a product has one
    $descW = 190 - ($showHsn ? 26 : 0) - ($showHsn && $showDisc ? 24 : 0);

    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $sign = pdf_image_uri(company_signature_abs(), 260);
    require_once APP_ROOT . '/includes/upi.php';
    $pay  = !empty($inv['_day_bill']) ? null : invoice_upi_qr($inv);   // UPI QR for the amount still due (null when paid / no UPI ID; never on a day bill)
    $co   = strtoupper(company_name());
    $tag  = setting('company_tagline', '');
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $ph   = setting('company_phone', '');
    $mail = setting('company_email', '');
    $gstin = $incl ? '' : setting('company_gstin', '');
    $terms = trim((string) setting('invoice_terms', ''));

    $bank = [];
    foreach (preg_split('/\r?\n|\\\\n/', (string) setting('bank_details', '')) as $ln) {
        if (trim($ln) === '') continue;
        $p = explode(':', $ln, 2);
        $bank[] = count($p) === 2 ? [trim($p[0]), trim($p[1])] : ['', trim($ln)];
    }

    $custAddr = $cust ? trim((string) $cust['address']) : '';
    $custGst  = $cust['gstin'] ?? '';
    $placeCode = $cust['state_code'] ?? '' ?: ($custGst ? substr($custGst, 0, 2) : setting('company_state_code', '33'));
    $place = gst_state_label($placeCode);

    $m2 = fn($n) => money($n);                                        // 1,234.50
    $cols = 10 + ($showDisc ? 1 : 0) - ($gstOn ? 0 : 2);

    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 36pt 26pt; }
  * { box-sizing: border-box; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; }
  td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; }
  .navy { color: #1e3a8a; } .muted { color: #6b7280; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }

  .head td { vertical-align: middle; }
  .co { font-size: 17pt; font-weight: bold; color: #1e3a8a; letter-spacing: .3pt; }
  .tag { font-size: 8.5pt; color: #2b8fcb; font-style: italic; margin: 1pt 0 4pt; }
  .doc-title { background: #1e3a8a; color: #fff; font-size: 12pt; font-weight: bold; letter-spacing: 1.5pt; text-align: center; padding: 6pt 0; }
  .copy { text-align: center; font-size: 6.5pt; color: #6b7280; letter-spacing: .8pt; padding: 3pt 0 4pt; }
  .meta td { padding: 2.5pt 6pt; border-bottom: 0.5pt solid #e5e7eb; font-size: 8pt; }
  .meta td.k { color: #6b7280; width: 46%; }
  .meta td.v { font-weight: bold; text-align: right; }
  .accent { height: 3pt; background: #2b8fcb; margin: 8pt 0 8pt; }

  .box { border: 0.75pt solid #cbd5e1; }
  .box-h { background: #eef2fb; padding: 4pt 8pt; border-bottom: 0.75pt solid #cbd5e1; }
  .box-b { padding: 6pt 8pt; }

  .items { margin-top: 8pt; }
  .items th { background: #1e3a8a; color: #fff; font-size: 7pt; font-weight: bold; padding: 5pt 4pt; text-align: left; white-space: nowrap; }
  .items th.r, .items td.r { text-align: right; } .items th.c, .items td.c { text-align: center; }
  .items td { padding: 4.5pt 4pt; border-bottom: 0.5pt solid #e5e7eb; font-size: 7.8pt; }
  .items tr.alt td { background: #f8fafc; }
  .items td.desc { font-weight: bold; color: #111827; }
  .items .pn { font-weight: normal; color: #6b7280; font-size: 6.6pt; }
  .items tfoot td { background: #eef2fb; font-weight: bold; border-top: 1pt solid #1e3a8a; border-bottom: 1pt solid #1e3a8a; padding: 5pt 4pt; }

  .gstd th { background: #eef2fb; font-size: 6.6pt; color: #374151; padding: 3pt 4pt; border: 0.5pt solid #cbd5e1; text-align: right; }
  .gstd td { font-size: 7.3pt; padding: 3pt 4pt; border: 0.5pt solid #cbd5e1; text-align: right; }
  .tot td { padding: 3.5pt 8pt; font-size: 8pt; border-bottom: 0.5pt solid #e5e7eb; }
  .tot td.v { text-align: right; font-weight: bold; }
  .grand td { background: #1e3a8a; color: #fff; font-size: 11pt; font-weight: bold; padding: 7pt 8pt; }
  .words { background: #f8fafc; border-left: 3pt solid #2b8fcb; padding: 5pt 8pt; font-size: 7.8pt; }
  .bank td { font-size: 7.6pt; padding: 1pt 0; }
  .sign { text-align: center; }
  .foot { margin-top: 8pt; border-top: 0.5pt solid #cbd5e1; padding-top: 4pt; font-size: 6.6pt; color: #6b7280; }
  <?= bill_design_css($design) ?>

</style></head>
<body>
  <?php
    $docTitle = !empty($inv['_receipt_of']) ? 'RECEIPT' : (!empty($inv['account_only']) ? 'ACCOUNT RECEIPT' : ($gstOn ? 'TAX INVOICE' : 'CASH BILL'));
    $docCopy  = !empty($inv['_receipt_of']) ? 'INCLUDED IN TAX INVOICE ' . e($inv['_receipt_of']) : (!empty($inv['_day_bill']) ? 'ORIGINAL · DAY BILL (DIRECT CUSTOMERS)' : 'ORIGINAL FOR RECIPIENT');
    $stateLine = !$incl && setting('company_state') ? (gst_state_label(setting('company_state_code', '33')) ?: setting('company_state')) : '';
    $wide = in_array($design, ['band', 'royal', 'wave'], true);
  ?>
  <?php if ($design === 'royal'): ?><div class="frame"></div><?php endif; ?>
  <?php if ($design === 'elegant'): ?>
  <!-- header: everything in the centre -->
  <div class="hc">
    <?php if ($logo): ?><img src="<?= $logo ?>"><?php endif; ?>
    <div class="co"><?= e($co) ?></div>
    <?php if ($tag !== ''): ?><div class="tag"><?= e($tag) ?></div><?php endif; ?>
    <div style="font-size:7.8pt; color:#374151"><?= e($addr) ?><br>
      <?php if ($ph): ?>Ph: <?= e($ph) ?><?php endif; ?><?php if ($ph && $mail): ?> &nbsp;|&nbsp; <?php endif; ?><?php if ($mail): ?><?= e($mail) ?><?php endif; ?><br>
      <?php if ($gstin): ?><b class="navy">GSTIN: <?= e($gstin) ?></b><?php endif; ?><?php if ($stateLine !== ''): ?> &nbsp;|&nbsp; State: <?= e($stateLine) ?><?php endif; ?></div>
    <div class="rule"></div>
    <table class="hm"><tr><td style="width:30%; text-align:left">Invoice No.<br><b class="navy"><?= e($inv['invoice_no']) ?></b></td>
      <td><div class="doc-title"><?= $docTitle ?></div><div class="copy"><?= $docCopy ?></div></td>
      <td style="width:30%; text-align:right">Invoice Date<br><b><?= date('d-M-Y', strtotime($inv['invoice_date'])) ?></b></td></tr></table>
  </div>
  <?php else: ?>
  <!-- header: seller | document -->
  <?= $wide ? '<div class="hb">' : '' ?>
  <table class="head">
    <tr>
      <td style="width:<?= $wide && !$logo ? 1 : 66 ?>pt"><?php if ($logo): ?><?php if ($wide): ?><div class="lg"><img src="<?= $logo ?>" style="width:52pt"></div><?php else: ?><img src="<?= $logo ?>" style="width:60pt"><?php endif; ?><?php endif; ?></td>
      <td style="padding-left:<?= $wide && !$logo ? 0 : 8 ?>pt">
        <div class="co"><?= e($co) ?></div>
        <?php if ($tag !== ''): ?><div class="tag"><?= e($tag) ?></div><?php endif; ?>
        <div class="sm" style="font-size:7.6pt;<?= $wide ? '' : ' color:#374151' ?>">
          <?= e($addr) ?><br>
          <?php if ($ph): ?>Ph: <?= e($ph) ?><?php endif; ?><?php if ($ph && $mail): ?> &nbsp;|&nbsp; <?php endif; ?><?php if ($mail): ?><?= e($mail) ?><?php endif; ?><br>
          <?php if ($gstin): ?><b class="navy">GSTIN: <?= e($gstin) ?></b><?php endif; ?>
          <?php if ($stateLine !== ''): ?> &nbsp;|&nbsp; State: <?= e($stateLine) ?><?php endif; ?>
        </div>
      </td>
      <td style="width:172pt">
        <div class="doc-title"><?= $docTitle ?></div>
        <div class="copy"><?= $docCopy ?></div>
        <table class="meta">
          <tr><td class="k">Invoice No.</td><td class="v navy"><?= e($inv['invoice_no']) ?></td></tr>
          <tr><td class="k">Invoice Date</td><td class="v"><?= date('d-M-Y', strtotime($inv['invoice_date'])) ?></td></tr>
        </table>
      </td>
    </tr>
  </table>
  <?= $wide ? '</div>' : '' ?>
  <?= $wide ? '<div style="height:9pt"></div>' : '<div class="accent"></div>' ?>
  <?php endif; ?>

  <!-- parties: the Details box only when it has something in it -->
  <?php $details = ($gstOn ? 1 : 0) || !empty($inv['order_date']) || ($cust && $cust['vehicle_no'] && !serials_imei()); ?>
  <table>
    <tr>
      <td style="<?= $details ? 'width:58%; padding-right:6pt' : '' ?>">
        <div class="box">
          <div class="box-h lbl">Bill To</div>
          <div class="box-b" style="min-height:58pt">
            <div class="b" style="font-size:9.5pt; color:#111827"><?= pdf_text(strtoupper($inv['customer_name'] ?: 'Walk-in'), 9.5, true) ?></div>
            <?php if (!empty($inv['customer_note'])): ?><div style="font-size:8.2pt"><?= e($inv['customer_note']) ?></div><?php endif; ?>
            <?php $legal = trim((string) ($cust['legal_name'] ?? '')); if ($legal !== '' && strcasecmp($legal, (string) $inv['customer_name']) !== 0): ?>
              <div style="font-size:7.8pt"><span class="muted">Legal Name:</span> <b><?= e($legal) ?></b></div>
            <?php endif; ?>
            <?php if ($custAddr !== ''): ?><div><?= nl2br(e($custAddr)) ?></div><?php endif; ?>
            <?php if ($inv['customer_phone']): ?><div>Ph: <?= e($inv['customer_phone']) ?></div><?php endif; ?>
            <?php if ($gstOn): ?><div style="margin-top:2pt"><b>GSTIN / PAN:</b> <b class="navy"><?= e($custGst ?: 'Unregistered') ?></b></div><?php endif; ?>
          </div>
        </div>
      </td>
      <?php if ($details): ?><td>
        <div class="box">
          <div class="box-h lbl">Details</div>
          <div class="box-b" style="min-height:58pt">
            <table class="bank">
              <?php if ($gstOn && $place): ?><tr><td class="muted" style="width:46%">Place of Supply</td><td class="b"><?= e($place) ?></td></tr><?php endif; ?>
              <?php if ($gstOn): ?><tr><td class="muted">Tax Type</td><td class="b"><?= $inter ? 'IGST (Inter-state)' : 'CGST + SGST' ?></td></tr><?php endif; ?>
              <?php if (!empty($inv['order_date'])): ?><tr><td class="muted" style="width:46%">Customer Order Date</td><td class="b"><?= date('d-M-Y', strtotime($inv['order_date'])) ?></td></tr><?php endif; ?>
              <?php if ($cust && $cust['vehicle_no'] && !serials_imei()): ?><tr><td class="muted">Vehicle No.</td><td class="b"><?= e($cust['vehicle_no']) ?></td></tr><?php endif; ?>
            </table>
          </div>
        </div>
      </td><?php endif; ?>
    </tr>
  </table>

  <!-- items -->
  <table class="items">
    <thead><tr>
      <th class="c" style="width:22pt">SNO</th><th>Item Description</th><?php if ($showHsn): ?><th>HSN</th><?php endif; ?>
      <th class="r">Qty</th><th>UOM</th><th class="r">Rate</th>
      <?php if ($showDisc): ?><th class="r">Disc</th><?php endif; ?>
      <?php if ($gstOn): ?><th class="r">Taxable</th><th class="r">GST%</th><th class="r">GST Amt</th><?php endif; ?>
      <th class="r">Amount</th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $k => $it): ?>
      <tr class="<?= $k % 2 ? 'alt' : '' ?>">
        <td class="c"><?= $k + 1 ?></td>
        <td class="desc"><?= pdf_text(strtoupper($it['description']), 7.8, true, '#111827', $descW) ?><?php if ($it['part_number'] && strtoupper($it['part_number']) !== strtoupper($it['description']) && !ctype_digit((string) $it['part_number'])): ?><br><span class="pn"><?= biz('code') ?>: <?= e($it['part_number']) ?></span><?php endif; ?><div class="pn"><?= serials_html($it['serials'] ?? null, '', 0, SERIALS_PER_ROW) ?></div></td>
        <?php if ($showHsn): ?><td><?= e(trim((string) $it['hsn_code'])) ?></td><?php endif; ?>
        <td class="r"><?= qty_fmt($it['qty']) ?></td>
        <td><?= e(strtoupper($it['unit'] ?: 'PCS')) ?></td>
        <td class="r"><?= $m2($it['rate']) ?></td>
        <?php if ($showDisc): ?><td class="r"><?= $it['discount'] > 0 ? $m2($it['discount']) : '–' ?></td><?php endif; ?>
        <?php if ($gstOn): ?>
          <td class="r"><?= $m2($it['taxable_amount']) ?></td>
          <td class="r"><?= pdf_num($it['gst_rate']) ?>%</td>
          <td class="r"><?= number_format($it['_tax'], 2, '.', ',') ?></td>
        <?php endif; ?>
        <td class="r b"><?= $m2($it['amount']) ?></td>
      </tr>
      <?php for ($i = SERIALS_PER_ROW, $c = count(serials_parse($it['serials'] ?? null)); $i < $c; $i += SERIALS_PER_ROW): ?>
      <tr class="<?= $k % 2 ? 'alt' : '' ?>"><td></td><td class="desc"><div class="pn"><?= serials_html($it['serials'], '', $i, SERIALS_PER_ROW) ?></div></td><td colspan="<?= 4 + ($showHsn ? 1 : 0) + ($showDisc ? 1 : 0) + ($gstOn ? 3 : 0) ?>"></td></tr>
      <?php endfor; ?>
    <?php endforeach; ?>
    <?php // free goods given with this bill (offers, gifts): printed at no charge so the customer can check them
    if (!empty($inv['id']) && empty($inv['_day_bill'])) { require_once APP_ROOT . '/includes/stock_ops.php';
      foreach (invoice_free_lines((int) $inv['id']) as $fl): ?>
      <tr>
        <td class="c">+</td>
        <td class="desc"><?= pdf_text(strtoupper($fl['description']), 7.8, true, '#111827', 160) ?> <b>(FREE)</b><br><span class="pn"><?= e($fl['offer_name'] ?: $fl['reason']) ?></span></td>
        <?php if ($showHsn): ?><td></td><?php endif; ?>
        <td class="r"><?= qty_fmt($fl['qty']) ?></td><td></td><td class="r">0.00</td>
        <?php if ($showDisc): ?><td></td><?php endif; ?><?php if ($gstOn): ?><td></td><td></td><td></td><?php endif; ?>
        <td class="r b">0.00</td>
      </tr>
    <?php endforeach; } ?>
    </tbody>
    <tfoot><tr>
      <td></td><td>Total</td><?php if ($showHsn): ?><td></td><?php endif; ?>
      <td class="r"><?= qty_fmt($qtyTotal) ?></td><td></td><td></td>
      <?php if ($showDisc): ?><td class="r"><?= $m2($lineDisc) ?></td><?php endif; ?>
      <?php if ($gstOn): ?><td class="r"><?= $m2($taxable) ?></td><td></td><td class="r"><?= $m2($taxTotal) ?></td><?php endif; ?>
      <td class="r"><?= $m2($gross) ?></td>
    </tr></tfoot>
  </table>

  <?php if ($fillerH > 0): ?><div style="height:<?= $fillerH ?>pt"></div><?php endif; ?>

  <!-- summary -->
  <div style="page-break-inside: avoid">
  <table style="margin-top:8pt">
    <tr>
      <td style="width:60%; padding-right:10pt">
        <div class="words"><span class="lbl">Amount in words</span><br><b><?= e(amount_words_rupees($inv['total'])) ?></b></div>
        <?php if ($gstOn && $slabs): ?>
        <table class="gstd" style="margin-top:7pt">
          <tr><th style="text-align:left">GST %</th><th>Taxable</th>
            <?php if ($inter): ?><th>IGST %</th><th>IGST Amt</th>
            <?php else: ?><th>CGST %</th><th>CGST Amt</th><th>SGST %</th><th>SGST Amt</th><?php endif; ?>
            <th>Total Tax</th></tr>
          <?php foreach ($slabs as $rate => [$tv, $tx]): ?>
          <tr><td style="text-align:left"><?= pdf_num($rate) ?>%</td><td><?= $m2($tv) ?></td>
            <?php if ($inter): ?><td><?= pdf_num($rate) ?>%</td><td><?= $m2($tx) ?></td>
            <?php else: ?><td><?= pdf_num($rate / 2) ?>%</td><td><?= $m2($tx / 2) ?></td><td><?= pdf_num($rate / 2) ?>%</td><td><?= $m2($tx / 2) ?></td><?php endif; ?>
            <td class="b"><?= $m2($tx) ?></td></tr>
          <?php endforeach; ?>
        </table>
        <?php endif; ?>
        <?php if ($bank): ?>
        <div class="box" style="margin-top:7pt">
          <div class="box-h lbl">Bank Details</div>
          <div class="box-b" style="padding-top:4pt; padding-bottom:4pt">
            <table class="bank"><?php foreach ($bank as [$k, $v]): ?><tr><td class="muted" style="width:32%"><?= e($k) ?></td><td class="b"><?= e($v) ?></td></tr><?php endforeach; ?></table>
          </div>
        </div>
        <?php endif; ?>
        <?php if ($pay): ?>
        <div class="box" style="margin-top:7pt">
          <div class="box-h lbl">Scan &amp; Pay — UPI</div>
          <div class="box-b" style="padding:5pt 6pt">
            <table><tr>
              <td style="width:80pt"><img src="<?= $pay['qr'] ?>" style="width:76pt; height:76pt"></td>
              <td style="vertical-align:middle; padding-left:6pt">
                <div class="muted" style="font-size:7pt">Amount due</div>
                <div class="b navy" style="font-size:12pt">₹ <?= $m2($pay['amount']) ?></div>
                <div style="font-size:7.4pt; margin-top:3pt">Scan with GPay, PhonePe, Paytm or any UPI app<?= $pay['uploaded'] ? ' and enter this amount' : '' ?></div>
                <?php if ($pay['upi'] !== ''): ?><div style="font-size:7.4pt; margin-top:2pt"><span class="muted">UPI ID:</span> <b><?= e($pay['upi']) ?></b></div><?php endif; ?>
                <div class="muted" style="font-size:6.8pt"><?= e($pay['name']) ?></div>
              </td>
            </tr></table>
          </div>
        </div>
        <?php endif; ?>
      </td>
      <td>
        <table class="tot box">
          <?php if ($gstOn): ?><tr><td>Taxable Value</td><td class="v"><?= $m2($taxable) ?></td></tr><?php endif; ?>
          <?php if ($gstOn && $inter): ?>
            <tr><td>Add: IGST</td><td class="v"><?= $m2($shown['igst']) ?></td></tr>
          <?php elseif ($gstOn): ?>
            <tr><td>Add: CGST</td><td class="v"><?= $m2($shown['cgst']) ?></td></tr>
            <tr><td>Add: SGST</td><td class="v"><?= $m2($shown['sgst']) ?></td></tr>
          <?php endif; ?>
          <tr><td><?= $gstOn ? 'Gross Total' : 'Sub Total' ?></td><td class="v"><?= $m2($gstOn ? $shown['gross'] : $gross) ?></td></tr>
          <?php if ($billDisc > 0): ?><tr><td>Less: Discount</td><td class="v">− <?= $m2($billDisc) ?></td></tr><?php endif; ?>
          <tr><td>Round Off (+/−)</td><td class="v"><?= number_format($gstOn ? $shown['round'] : (float) $inv['round_off'], 2) ?></td></tr>
          <tr class="grand"><td>NET TOTAL</td><td class="r">₹ <?= $m2($inv['total']) ?></td></tr>
        </table>
        <div class="box sign" style="margin-top:7pt; padding:5pt 6pt 6pt">
          <div style="font-size:7.6pt">For <b class="navy"><?= e($co) ?></b></div>
          <?php if ($sign): ?><img src="<?= $sign ?>" style="height:34pt; margin:3pt 0 1pt"><?php else: ?><div style="height:38pt"></div><?php endif; ?>
          <div class="muted" style="font-size:7pt; border-top:0.5pt solid #cbd5e1; padding-top:2pt">Authorised Signatory</div>
        </div>
      </td>
    </tr>
  </table>
  <?php if ($inv['notes']): ?><div style="margin-top:6pt; font-size:7.6pt"><b>Note:</b> <?= e($inv['notes']) ?></div><?php endif; ?>
  <div class="foot">
    <?php if ($terms !== ''): ?><b>Terms &amp; Conditions:</b> <?= e($terms) ?><br><?php endif; ?>
    <span>This is a computer generated invoice.</span>
  </div>
  </div>
</body></html>
<?php
    $html = ob_get_clean();
    return isset(BILL_INK[$design]) ? str_replace(['#1e3a8a', '#2b8fcb', '#eef2fb'], BILL_INK[$design], $html) : $html;   // same bill in the design's colours
}

/** Render HTML to a finished Dompdf object. */
function invoice_pdf_render(string $html): Dompdf
{
    $opt = new Options();
    $opt->set('isRemoteEnabled', false);
    $opt->set('defaultFont', 'DejaVu Sans');
    $opt->setChroot(APP_ROOT);
    $pdf = new Dompdf($opt);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'portrait');
    $pdf->render();
    return $pdf;
}

/**
 * Render the invoice to PDF bytes. On a one-page bill the totals block is pushed to the foot of the page:
 * the largest spacer that still keeps the bill on one page is found by rendering (binary search, ~6 renders).
 */
function invoice_pdf_bytes(int $id, bool $noGst = false): string
{
    return invoice_pdf_bytes_for(invoice_pdf_data($id), $noGst);
}

function invoice_pdf_bytes_for(array $data, bool $noGst = false): string
{
    $pdf = invoice_pdf_render(invoice_pdf_html_for($data, 0, $noGst));
    if ($pdf->getCanvas()->get_page_count() === 1) {
        $lo = 0; $hi = 640; $best = null;
        while ($hi - $lo > 12) {
            $mid = intdiv($lo + $hi, 2);
            $try = invoice_pdf_render(invoice_pdf_html_for($data, $mid, $noGst));
            if ($try->getCanvas()->get_page_count() === 1) { $lo = $mid; $best = $try; } else { $hi = $mid; }
        }
        if ($best) $pdf = $best;
    }
    // page numbers in the bottom margin
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/**
 * (Re)generate and save the invoice PDF under bills/<FY>/. Returns the saved path.
 * Removes an older file for the same invoice if the customer/date (and so the name) changed.
 */
function save_invoice_pdf(int $id): string
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
    if (!$inv) throw new RuntimeException("Invoice $id not found");
    $path = invoice_pdf_path($inv);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create folder $dir (check write permission for the web server)");
    }
    $bytes = invoice_pdf_bytes($id);
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $path (check write permission for the web server)");
    }
    @chmod($path, 0664);
    return $path;
}

/**
 * [path, bytes] of a bill's GST invoice PDF: the saved file under bills/<FY>/ is reused unless the template or company
 * settings changed since it was made, or a payment changed the amount due (its UPI QR asks for that amount); then it is
 * rebuilt and saved again. If saving fails (folder not writable) the PDF is still built in memory.
 */
function invoice_pdf_saved(int $id, bool $regen = false): array
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
    if (!$inv) throw new RuntimeException("Invoice $id not found");
    $path = invoice_pdf_path($inv);
    try {
        $changed = max(strtotime((string) ($inv['updated_at'] ?? '')) ?: 0,
                       strtotime((string) scalar("SELECT MAX(created_at) FROM customer_payments WHERE invoice_id = ?", [$id])) ?: 0);
        $fresh = is_file($path) && !$regen
            && filemtime($path) >= filemtime(APP_ROOT . '/includes/invoice_pdf.php')
            && filemtime($path) >= filemtime(APP_ROOT . '/includes/invoice_pdf_tally.php')
            && filemtime($path) >= filemtime(APP_ROOT . '/includes/doc_designs.php')
            && filemtime($path) >= filemtime(APP_ROOT . '/includes/upi.php')
            && filemtime($path) >= (int) setting('pdf_settings_ts', 0)
            && filemtime($path) >= $changed;
        if (!$fresh) $path = save_invoice_pdf($id);
        return [$path, file_get_contents($path)];
    } catch (Throwable $e) {
        error_log('Invoice PDF save failed: ' . $e->getMessage());
        return [$path, invoice_pdf_bytes($id)];
    }
}

/** Delete the stored PDF of an invoice (used when a bill is cancelled). */
function delete_invoice_pdf(array $inv): void
{
    $path = invoice_pdf_path($inv);
    @unlink($path);
    @unlink(preg_replace('/\.pdf$/', '_receipt.pdf', $path));
}
