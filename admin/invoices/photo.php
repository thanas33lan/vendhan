<?php
// A photo or PDF on a sales bill (warranty card …) — only for signed-in users who may see that bill.
//   ?id=<invoice_files id>   (&thumb=1 → small preview)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/bill_files.php';
require_login();
need('bills.view');

$f = bill_files_ready() ? one("SELECT * FROM invoice_files WHERE id = ?", [(int) get('id')]) : null;
$inv = $f ? one("SELECT * FROM invoices WHERE id = ?", [$f['invoice_id']]) : null;
if (!$f || !$inv) error_page(404, 'Photo not found', 'It may have been removed.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
party_guard_bill($inv);

if (bill_file_is_pdf($f['data'])) bill_file_pdf_out($f, $inv);
$data = bill_file_jpeg_bytes($f['data'], (bool) get('thumb'));
header('Content-Type: image/jpeg');
header('Content-Length: ' . strlen($data));
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $inv['invoice_no'] . '-' . $f['id']) . '.jpg"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
echo $data;
