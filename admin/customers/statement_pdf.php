<?php
// Customer account statement PDF.  ?id=<customer id>&from=Y-m-d&to=Y-m-d   (&dl=1 to download, &lang=ta|en language)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/customer_ledger.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$id = (int) get('id');
party_guard('customer', $id);
if (!one("SELECT id FROM customers WHERE id = ?", [$id])) {
    http_response_code(404);
    error_page(404, 'Customer not found', 'It may have been deleted, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}
require_once __DIR__ . '/../../includes/pdf_lang.php';
bill_lang_force((string) get('lang'));
$R = date_range('all');
$L = customer_ledger($id, $R['from'], $R['to']);
$bytes = customer_statement_pdf_bytes($L);

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . customer_statement_pdf_name($L) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
