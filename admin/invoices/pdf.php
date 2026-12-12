<?php
// Regenerates a bill's GST invoice PDF, saves it under bills/<FY>/, and sends it to the browser.
// ?id=<invoice id>   &dl=1 to download instead of opening in the browser.
// &fmt=receipt for the 80 mm thermal receipt instead of the A4 GST invoice.
// &img=1 downloads the same bill as a PNG image (A4 or receipt).
// &noqr=1 leaves out the UPI pay QR (the bill page's "QR" switch; built on the fly, never saved).
// &nogst=1 shows a GST bill without GST (built on the fly, never saved — the saved file stays the GST bill).
// &lang=ta|en this copy in Tamil / English (Send → language); another language than the shop's is never saved.
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/invoice_pdf.php';
require_once __DIR__ . '/../../includes/receipt_pdf.php';
require_once __DIR__ . '/../../includes/upi.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$id = (int) get('id');
$inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
party_guard_bill($inv ?: null);
if (!$inv) {
    http_response_code(404);
    error_page(404, 'Bill not found', 'It may have been deleted or cancelled, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}

$receipt = get('fmt') === 'receipt';
// receipt of a DIRECT CUSTOMERS day bill: A4 copy titled RECEIPT, built on the fly (the day bill is the GST invoice)
$dayBillNo = $inv['day_bill_id'] ? scalar("SELECT invoice_no FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;
$noGst = get('nogst') && $inv['invoice_type'] === 'gst';
$noQr  = (bool) get('noqr');
$otherLang = bill_lang_force((string) get('lang'));   // includes/pdf_lang.php
if ($noQr) upi_qr_hidden(true);

if ($dayBillNo && !$receipt && !$noGst) {
    $data = invoice_pdf_data($id);
    $data[0]['_receipt_of'] = $dayBillNo;
    $path = invoice_pdf_path($inv);
    $bytes = invoice_pdf_bytes_for($data);
} elseif ($noGst || $noQr || $otherLang) {   // a one-off copy: the saved file stays the full bill. Without GST only when asked (nogst=1)
    $path = $receipt ? receipt_pdf_path($inv) : invoice_pdf_path($inv);
    $bytes = $receipt ? receipt_pdf_bytes($id, $noGst) : invoice_pdf_bytes($id, $noGst);
} elseif ($receipt) {
    // Always rebuilt: it shows paid / balance, which change with every payment.
    try {
        $path = save_receipt_pdf($id);
        $bytes = file_get_contents($path);
    } catch (Throwable $e) {
        error_log('Receipt PDF save failed: ' . $e->getMessage());
        $path = receipt_pdf_path($inv);
        $bytes = receipt_pdf_bytes($id);
    }
} else {
    [$path, $bytes] = invoice_pdf_saved($id, (bool) get('regen'));
}

if (get('img')) {
    try {
        $png = pdf_to_png_bytes($bytes, $receipt ? 300 : 170);   // receipt is narrow (80 mm): higher dpi keeps it readable
    } catch (Throwable $e) {
        error_log('Bill image failed: ' . $e->getMessage());
        http_response_code(500);
        exit('Could not make the image. Use the PDF instead.');
    }
    header('Content-Type: image/png');
    header('Content-Length: ' . strlen($png));
    header('Content-Disposition: attachment; filename="' . preg_replace('/\.pdf$/i', '', basename($path)) . '.png"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $png;
    exit;
}

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . basename($path) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
