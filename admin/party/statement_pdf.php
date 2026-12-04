<?php
// Account statement PDF of a party that is both supplier and customer (one account, includes/party.php).
//   ?supplier_id=<id>&from=Y-m-d&to=Y-m-d   (&dl=1 to download)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/party.php';
require_login();
need('customers.view');
need('suppliers.view');

$sid = (int) get('supplier_id');
$cid = $sid ? supplier_customer_id($sid) : null;
if (!$cid) {
    http_response_code(404);
    error_page(404, 'Not linked', 'This supplier is not linked to a customer, so there is no joint statement.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
}
$R = date_range('all');
$L = party_ledger($cid, $sid, $R['from'], $R['to']);
$bytes = party_statement_pdf_bytes($L);

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . party_statement_pdf_name($L) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
