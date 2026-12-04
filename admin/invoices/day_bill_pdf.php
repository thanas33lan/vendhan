<?php
// GST bill PDF of a day bill (all DIRECT CUSTOMERS receipts of the day merged).  ?id=<day bill id>  &dl=1 to download.
// A closed day bill is saved under bills/<FY>/ and reused; an open one is shown as a provisional preview (not saved).
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/day_bill.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$db = one("SELECT * FROM day_bills WHERE id = ?", [(int) get('id')]);
if (!$db || !scalar("SELECT COUNT(*) FROM invoices WHERE day_bill_id = ?", [$db['id']])) {
    http_response_code(404);
    error_page(404, 'Day bill not found', 'It may have been deleted, or it has no receipts yet.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}
[$path, $bytes] = day_bill_pdf_bytes((int) $db['id']);
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . basename($path) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
