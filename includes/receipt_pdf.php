<?php
/**
 * Thermal-style receipt PDF (80 mm roll width, height fitted to the content).
 * Saved next to the A4 bill:  bills/<FY>/<same name>_receipt.pdf
 */

use Dompdf\Dompdf;
use Dompdf\Options;

require_once __DIR__ . '/invoice_pdf.php';

const RECEIPT_W = 226.77;   // 80 mm in pt
const RECEIPT_MARGIN = 10;  // pt, all sides

function receipt_pdf_path(array $inv): string
{
    return preg_replace('/\.pdf$/', '_receipt.pdf', invoice_pdf_path($inv));
}

/** Code 128-B barcode as a PNG data: URI (printable ASCII only; anything else becomes "?"). */
function code128_png_uri(string $text, int $module = 3, int $height = 90): string
{
    static $P = ['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
        '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
        '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
        '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
        '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
        '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
        '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
        '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
        '114131','311141','411131','211412','211214','211232','2331112'];
    $codes = [104];                                       // Start B
    foreach (str_split($text) as $ch) {
        $o = ord($ch);
        $codes[] = ($o >= 32 && $o <= 126) ? $o - 32 : 31; // 31 = "?"
    }
    $sum = 104;
    for ($i = 1; $i < count($codes); $i++) $sum += $i * $codes[$i];
    $codes[] = $sum % 103;                                // checksum
    $codes[] = 106;                                       // Stop

    $widths = '';
    foreach ($codes as $c) $widths .= $P[$c];
    $quiet = 10;
    $total = array_sum(str_split($widths)) + 2 * $quiet;

    $im = imagecreate($total * $module, $height);
    imagecolorallocate($im, 255, 255, 255);
    $black = imagecolorallocate($im, 0, 0, 0);
    $x = $quiet * $module;
    foreach (str_split($widths) as $i => $w) {
        $w = (int) $w * $module;
        if ($i % 2 === 0) imagefilledrectangle($im, $x, 0, $x + $w - 1, $height - 1, $black);
        $x += $w;
    }
    ob_start();
    imagepng($im);
    return 'data:image/png;base64,' . base64_encode(ob_get_clean());
}

/** Shop logo as a grey-scale PNG data: URI (thermal printers are black & white). */
/** [x, y, w, h] of the visible part of an image: pixels that are neither (nearly) transparent nor (nearly) white. */
function logo_content_box($im): ?array
{
    $w = imagesx($im); $h = imagesy($im);
    $x0 = $w; $y0 = $h; $x1 = $y1 = -1;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
            if ($c['alpha'] > 110 || ($c['red'] > 240 && $c['green'] > 240 && $c['blue'] > 240)) continue;
            if ($x < $x0) $x0 = $x; if ($x > $x1) $x1 = $x;
            if ($y < $y0) $y0 = $y; if ($y > $y1) $y1 = $y;
        }
    }
    if ($x1 < 0) return null;
    $pad = 2;
    $x0 = max(0, $x0 - $pad); $y0 = max(0, $y0 - $pad);
    $x1 = min($w - 1, $x1 + $pad); $y1 = min($h - 1, $y1 + $pad);
    return [$x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1];
}

function receipt_logo_uri(): ?string
{
    $uri = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 240);
    if (!$uri) return null;
    $im = @imagecreatefromstring(base64_decode(substr($uri, strpos($uri, ',') + 1)));
    if (!$im) return $uri;
    // trim the empty border around the logo (transparent or near-white), so the small receipt shows the logo itself
    imagesavealpha($im, true);
    if ($box = logo_content_box($im)) {
        $c = imagecreatetruecolor($box[2], $box[3]);
        imagealphablending($c, false); imagesavealpha($c, true);
        imagecopy($c, $im, 0, 0, $box[0], $box[1], $box[2], $box[3]);
        $im = $c;
    }
    imagefilter($im, IMG_FILTER_GRAYSCALE);
    ob_start();
    imagepng($im, null, 9);
    return 'data:image/png;base64,' . base64_encode(ob_get_clean());
}

function receipt_pdf_html(int $id, float $pageH = 0, bool $noGst = false): string
{
    require_once __DIR__ . '/pdf_lang.php';
    return pdf_lang_html(receipt_pdf_html_en($id, $pageH, $noGst));   // Tamil bills: Settings → bill language
}

function receipt_pdf_html_en(int $id, float $pageH = 0, bool $noGst = false): string
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
    if (!$inv) throw new RuntimeException("Invoice $id not found");
    $items = all("SELECT ii.*, i.unit FROM invoice_items ii LEFT JOIN items i ON i.id = ii.item_id WHERE ii.invoice_id = ? ORDER BY ii.id", [$id]);
    $incl  = $noGst && $inv['invoice_type'] === 'gst';   // show as a plain bill, GST folded into rates
    $gstOn = $inv['invoice_type'] === 'gst' && !$noGst;
    $inter = (bool) $inv['is_interstate'];

    $gross = $lineDisc = $taxable = $tax = $qty = 0.0;
    foreach ($items as $it) {
        $gross += $it['amount']; $lineDisc += $it['discount']; $qty += $it['qty'];
        $taxable += $it['taxable_amount'];
        $tax += round($it['taxable_amount'] * $it['gst_rate'] / 100, 2);
    }
    $billDisc = max(0, round($inv['discount'] - $lineDisc, 2));
    if ($incl) {
        foreach ($items as &$it) {
            $f = 1 + $it['gst_rate'] / 100;
            $it['rate'] = round($it['rate'] * $f, 2);
            $it['discount'] = round($it['discount'] * $f, 2);
        }
        unset($it);
    }
    $own  = bill_with_due($inv); $due = $own['due'];   // money on account counts too
    $paid = round(invoice_paid_total($id) + $own['on_account'], 2);
    // the customer's account around this bill; not for walk-in / day-bill sales
    require_once APP_ROOT . '/includes/customer_ledger.php';
    $acct = empty($inv['day_bill_id']) ? bill_account($inv) : null;
    require_once APP_ROOT . '/includes/upi.php';
    $pay  = invoice_upi_qr($inv);   // UPI QR for the balance due (null when paid / no UPI ID)

    $logo  = receipt_logo_uri();
    $addr  = trim((string) setting('company_address', ''));
    $ph    = setting('company_phone', '');
    $gstin = setting('company_gstin', '');
    $when  = strtotime($inv['created_at'] ?: $inv['invoice_date']);
    $date  = date('d-M-Y', strtotime($inv['invoice_date']));
    $time  = $inv['created_at'] ? date('h:i A', $when) : '';
    $m = fn($n) => money($n);
    $pageCss = $pageH > 0 ? sprintf('%.2fpt %.2fpt', RECEIPT_W, $pageH) : sprintf('%.2fpt 5000pt', RECEIPT_W);

    require_once __DIR__ . '/doc_designs.php';
    $design = design_of('receipt');   // Settings → Designs; 'thermal' = the ordinary receipt
    $midHead = in_array($design, ['center', 'colour', 'royal'], true);

    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: <?= $pageCss ?>; margin: <?= RECEIPT_MARGIN ?>pt; }
  body { font-family: "DejaVu Sans Mono", monospace; font-size: 7.6pt; color: #000; margin: 0; line-height: 1.3; }
  table { border-collapse: collapse; width: 100%; }
  td { padding: 0.6pt 0; vertical-align: top; }
  .c { text-align: center; } .r { text-align: right; white-space: nowrap; } .b { font-weight: bold; }
  .cut { border-top: 0.9pt dashed #000; margin: 3pt 0; height: 0; }
  .co { font-size: 13pt; font-weight: bold; line-height: 1.15; }
  .co-addr { font-size: 7.8pt; line-height: 1.3; margin-top: 1pt; }
  .co-ph { font-size: 8.4pt; font-weight: bold; }
  .small { font-size: 6.6pt; }
  .sub td { font-size: 6.6pt; color: #333; padding-bottom: 2pt; }
  .grand td { font-size: 9.5pt; font-weight: bold; padding: 2pt 0; border-top: 0.6pt solid #000; }
  .rt { text-align: right; }
  .tot td { font-size: 8.6pt; font-weight: bold; padding: 2pt 0; border-top: 0.6pt solid #000; }
  .billno { font-size: 9.5pt; font-weight: bold; margin: 1pt 0 2pt; }
  .balbox td { font-size: 9pt; font-weight: bold; padding: 3pt; border-top: 1.2pt solid #000; border-bottom: 1.2pt solid #000; } .balbox td:first-child { border-left: 1.2pt solid #000; } .balbox td:last-child { border-right: 1.2pt solid #000; }
  .title { text-align: center; margin-bottom: 4pt; }
  .title span { font-size: 10pt; font-weight: bold; letter-spacing: 2pt; border-bottom: 1.2pt dotted #000; padding: 0 2pt 1pt; }
  .items td { padding: 1pt 0 1pt 3pt; } .items td:first-child { padding-left: 0; }
  .ih td { font-size: 6.6pt; font-weight: bold; border-bottom: 0.6pt solid #000; }
  <?= receipt_design_css($design) ?>

</style></head>
<body>
  <?php if ($midHead): ?>
  <div class="rh">
    <?php if ($logo): ?><img class="<?= $design === 'center' ? '' : 'lg' ?>" src="<?= $logo ?>" style="width:46pt"><?php endif; ?>
    <div class="co"><?= e(strtoupper(company_name())) ?></div>
    <div class="co-addr"><?= nl2br(e($addr)) ?></div>
    <?php if ($ph): ?><div class="co-ph">Ph: <?= e($ph) ?></div><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php $rcptOf = !empty($inv['day_bill_id']) ? scalar("SELECT invoice_no FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null; ?>
  <div class="title"><span><?= $rcptOf ? 'RECEIPT' : ($gstOn ? 'TAX INVOICE' : 'CASH BILL') ?></span></div>
  <?php if (!$midHead): ?>
  <!-- header: logo | company name, address, phone -->
  <table>
    <tr>
      <?php if ($logo && $design !== 'compact'): ?><td style="width:44pt; vertical-align:middle; padding-right:4pt"><img src="<?= $logo ?>" style="width:42pt"></td><?php endif; ?>
      <td class="rt">
        <div class="co"><?= e(strtoupper(company_name())) ?></div>
        <div class="co-addr"><?= nl2br(e($addr)) ?></div>
        <?php if ($ph): ?><div class="co-ph">Ph: <?= e($ph) ?></div><?php endif; ?>
      </td>
    </tr>
  </table>
  <div class="cut"></div>
  <?php endif; ?>
  <div class="billno"><?= $rcptOf ? 'Receipt' : 'Bill' ?> No: <?= e($inv['invoice_no']) ?></div>
  <!-- GSTIN | bill type (incl. GST) + bill no;  customer | date -->
  <table>
    <tr>
      <td><?php if ($gstOn && $gstin): ?>GSTIN: <?= e($gstin) ?><?php endif; ?></td>
      <td class="rt"><?php if ($gstOn): ?><span class="small">incl. GST</span><?php endif; ?></td>
    </tr>
    <tr>
      <td>
        <?php if (trim((string) $inv['customer_name']) !== ''): ?><b><?= e($inv['customer_name']) ?></b><?php endif; ?>
        <?php if (!empty($inv['customer_note'])): ?><br><span class="small"><?= e($inv['customer_note']) ?></span><?php endif; ?>
        <?php if ($inv['customer_phone']): ?><br><span class="small"><?= e($inv['customer_phone']) ?></span><?php endif; ?>
      </td>
      <td class="rt"><?= $date ?><?php if ($time): ?><br><span class="small"><?= $time ?></span><?php endif; ?></td>
    </tr>
  </table>

  <div class="cut"></div>
  <!-- one row per item; rate & amount include GST so qty x rate = amount -->
  <table class="items">
    <tr class="ih"><td>Item</td><td class="r">Qty</td><td class="r">Rate</td><td class="r">Amount</td></tr>
    <?php foreach ($items as $it):
        $f = $gstOn ? 1 + $it['gst_rate'] / 100 : 1; ?>
      <tr><td><?= pdf_text($it['description'], 7.5, false, '#000000', 110) ?></td><td class="r"><?= qty_fmt($it['qty']) ?></td><td class="r"><?= $m($it['rate'] * $f) ?></td><td class="r"><?= $m($it['amount']) ?></td></tr>
      <?php for ($i = 0, $c = count(serials_parse($it['serials'] ?? null)); $i < $c; $i += SERIALS_PER_ROW): ?><tr class="sub"><td colspan="4"><?= serials_html($it['serials'], 'margin-left:6pt', $i, SERIALS_PER_ROW) ?></td></tr><?php endfor; ?>
      <?php if ($it['discount'] > 0): ?><tr class="sub"><td colspan="4">&nbsp; less discount <?= $m($it['discount'] * $f) ?></td></tr><?php endif; ?>
    <?php endforeach; ?>
  </table>

  <div class="cut"></div>
  <table>
    <?php if ($gstOn): ?>
      <tr class="sub"><td>Taxable <?= $m($taxable) ?></td><td class="r"><?= $inter ? 'IGST ' . $m($tax) : 'CGST ' . $m($tax / 2) . ' + SGST ' . $m($tax - round($tax / 2, 2)) ?></td></tr>
    <?php endif; ?>
    <?php if ($billDisc > 0): ?><tr><td>Discount</td><td class="r">-<?= $m($billDisc * ($gstOn && $taxable > 0 ? 1 + $tax / $taxable : 1)) ?></td></tr><?php endif; ?>
    <?php if ((float) $inv['round_off'] != 0): ?><tr><td>Round Off</td><td class="r"><?= $inv['round_off'] > 0 ? '+' : '' ?><?= $m($inv['round_off']) ?></td></tr><?php endif; ?>
  </table>
  <table class="tot"><tr><td>TOTAL <span class="small" style="font-weight:normal">(<?= count($items) ?> item<?= count($items) === 1 ? '' : 's' ?>)</span></td><td class="r">Rs. <?= $m($inv['total']) ?></td></tr></table>
  <table>
    <tr><td>Payment</td><td class="r"><?= $due <= 0.009 ? e($inv['payment_mode'] ?: 'Cash') : ($paid > 0 ? 'Part paid' : 'Credit') ?></td></tr>
    <?php if ($acct): /* old balance, today's bill, subtotal, − collection, balance */ $hasOld = abs($acct['old']) > 0.5; $hasGot = abs($acct['got']) > 0.004; ?>
      <?php if ($hasOld): ?><tr><td><?= $acct['old'] < 0 ? 'Old advance' : 'Old balance' ?></td><td class="r"><?= ($acct['old'] < 0 ? '-' : '') . $m(abs($acct['old'])) ?></td></tr><?php endif; ?>
      <tr><td><?= $inv['invoice_date'] === today() ? "Today's bill" : 'This bill' ?></td><td class="r"><?= $m($acct['bill']) ?></td></tr>
      <?php if ($hasOld && $hasGot): ?><tr><td class="b">Subtotal</td><td class="r b"><?= ($acct['sub'] < 0 ? '-' : '') . $m(abs($acct['sub'])) ?></td></tr><?php endif; ?>
      <?php if ($hasGot): ?><tr><td>Paid<?= $acct['rc'] !== '' ? ' <span class="small">' . e($acct['rc']) . '</span>' : '' ?></td><td class="r"><?= ($acct['got'] < 0 ? '+' : '-') . $m(abs($acct['got'])) ?></td></tr><?php endif; ?>
      <?php $later = abs($acct['now'] - $acct['balance']) > 0.5; /* the last balance stands in a border */ ?>
      <tr class="<?= $later ? 'b' : 'balbox' ?>"><td><?= $acct['balance'] < -0.009 ? 'Advance with us' : 'Balance' ?></td><td class="r">Rs. <?= $m(abs($acct['balance'])) ?></td></tr>
      <?php if ($later): ?><tr class="balbox"><td><?= $acct['now'] < -0.009 ? 'Advance today' : 'Balance today <span class="small">(all bills)</span>' ?></td><td class="r">Rs. <?= $m(abs($acct['now'])) ?></td></tr><?php endif; ?>
    <?php else: ?>
      <tr><td>Total paid</td><td class="r"><?= $m($paid) ?></td></tr>
      <tr class="balbox"><td>This bill due</td><td class="r">Rs. <?= $m($due) ?></td></tr>
    <?php endif; ?>
  </table>
  <?php if ($pay): ?>
  <div class="c" style="margin-top:4pt">
    <div class="b">Scan &amp; Pay Rs. <?= $m($pay['amount']) ?></div>
    <img src="<?= $pay['qr'] ?>" style="width:96pt; height:96pt; margin:2pt 0">
    <?php if ($pay['uploaded']): ?><div class="small">Enter amount Rs. <?= $m($pay['amount']) ?></div><?php endif; ?>
    <?php if ($pay['upi'] !== ''): ?><div class="small">UPI: <?= e($pay['upi']) ?></div><?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="cut"></div>
  <div class="c small">Thank you! Goods once sold will not be taken back.</div>
  <div id="receipt-end"></div>
</body></html>
<?php
    return ob_get_clean();
}

function receipt_pdf_render(string $html, ?float &$endY = null): Dompdf
{
    $opt = new Options();
    $opt->set('isRemoteEnabled', false);
    $opt->set('defaultFont', 'DejaVu Sans Mono');
    $opt->setChroot(APP_ROOT);
    $pdf = new Dompdf($opt);
    $endY = null;
    // Note where the #receipt-end marker is drawn, so the page can be cut right below it.
    $pdf->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$endY) {
        $node = $frame->get_node();
        if ($node instanceof DOMElement && $node->getAttribute('id') === 'receipt-end') {
            $endY = (float) $frame->get_position('y');
        }
    }]]);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->render();
    return $pdf;
}

/** Render on a very tall page, measure where the content ends, then render again on a page cut to fit. */
function receipt_pdf_bytes(int $id, bool $noGst = false): string
{
    $probe = receipt_pdf_render(receipt_pdf_html($id, 0, $noGst), $endY);
    $h = $endY && $probe->getCanvas()->get_page_count() === 1 ? $endY + RECEIPT_MARGIN + 4 : 5000;
    return receipt_pdf_render(receipt_pdf_html($id, $h, $noGst))->output();
}

function save_receipt_pdf(int $id): string
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
    if (!$inv) throw new RuntimeException("Invoice $id not found");
    $path = receipt_pdf_path($inv);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create folder $dir (check write permission for the web server)");
    }
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, receipt_pdf_bytes($id)) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $path (check write permission for the web server)");
    }
    @chmod($path, 0664);
    return $path;
}
