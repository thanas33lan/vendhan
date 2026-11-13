<?php
// Regenerates a bill's GST invoice PDF, saves it under bills/<FY>/, and sends it to the browser.
// ?id=<invoice id>   &dl=1 to download instead of opening in the browser.
// &fmt=receipt for the 80 mm thermal receipt instead of the A4 GST invoice.
// &nogst=1 shows a GST bill without GST (built on the fly, never saved — the saved file stays the GST bill).
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/invoice_pdf.php';
require_once __DIR__ . '/../includes/receipt_pdf.php';
require_login();

$id = (int) get('id');
$inv = one("SELECT * FROM invoices WHERE id = ?", [$id]);
if (!$inv) {
    http_response_code(404);
    exit('Bill not found.');
}

$receipt = get('fmt') === 'receipt';
// receipt of a DIRECT CUSTOMERS day bill: A4 copy titled RECEIPT, built on the fly (the day bill is the GST invoice)
$dayBillNo = $inv['day_bill_id'] ? scalar("SELECT invoice_no FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;
$noGst = get('nogst') && $inv['invoice_type'] === 'gst';

if ($dayBillNo && !$receipt && !$noGst) {
    $data = invoice_pdf_data($id);
    $data[0]['_receipt_of'] = $dayBillNo;
    $path = invoice_pdf_path($inv);
    $bytes = invoice_pdf_bytes_for($data);
} elseif ($noGst) {
    $path = $receipt ? receipt_pdf_path($inv) : invoice_pdf_path($inv);
    $bytes = $receipt ? receipt_pdf_bytes($id, true) : invoice_pdf_bytes($id, true);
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

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . basename($path) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
