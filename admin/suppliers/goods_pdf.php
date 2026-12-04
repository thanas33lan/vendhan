<?php
// Goods note PDF of one "goods taken by supplier" entry.  ?id=<supplier_goods id>   (&dl=1 to download)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_login();
need('suppliers.view');

$g = supplier_goods_doc((int) get('id'));
if (!$g) {
    http_response_code(404);
    error_page(404, 'Goods entry not found', 'It may have been deleted, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}
$bytes = supplier_goods_pdf_bytes($g);
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . supplier_goods_pdf_name($g) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
