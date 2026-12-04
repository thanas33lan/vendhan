<?php
// Supplier account statement PDF.  ?id=<supplier id>&from=Y-m-d&to=Y-m-d   (&dl=1 to download)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$id = (int) get('id');
party_guard('supplier', $id);
if (!one("SELECT id FROM suppliers WHERE id = ?", [$id])) {
    http_response_code(404);
    error_page(404, 'Supplier not found', 'It may have been deleted, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}
$R = date_range('all');
$L = supplier_ledger($id, $R['from'], $R['to']);
$bytes = supplier_statement_pdf_bytes($L);

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . supplier_statement_pdf_name($L) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
