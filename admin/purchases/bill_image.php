<?php
// Serves a stored bill photo to logged-in users only. Photos live outside the web root.
// ?pdf=1 serves the original PDF of a bill that was uploaded as a PDF.
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/bill_scan.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$d = one("SELECT image_file FROM purchase_bill_drafts WHERE id = ?", [(int) get('id')]);
$path = $d ? bill_image_path($d['image_file']) : null;
if (!$path) {
    http_response_code(404);
    error_page(404, 'Bill photo not found', 'The photo of this bill is not kept any more.', [['Go back', 'back', true], ['Purchases', url('admin/purchases/index.php')]]);
}
$pdf = get('pdf') ? bill_pdf_path($d['image_file']) : null;
if (get('pdf') && !$pdf) {
    http_response_code(404);
    error_page(404, 'No PDF for this bill', 'This bill was saved as a photo, not as a PDF.', [['Go back', 'back', true], ['Purchases', url('admin/purchases/index.php')]]);
}
if (get('thumb') && !$pdf) {
    require_once __DIR__ . '/../../includes/bill_files.php';
    file_photo_or_pdf_out((string) file_get_contents($path), 'bill-' . (int) get('id'), true);
}
if ($pdf) $path = $pdf;
header('Content-Type: ' . ($pdf ? 'application/pdf' : 'image/jpeg'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="bill-' . (int) get('id') . ($pdf ? '.pdf' : '.jpg') . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($path);
