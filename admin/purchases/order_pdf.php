<?php
// Order sheet of a purchase order as a PDF, for the supplier.  ?id=<id>   &rates=1 with rates and value (logins that may see cost)   &dl=1 to download
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/purchase_orders.php';
require_login();
need('purchases.orders');

$po = purchase_orders_ready() ? one("SELECT o.*, s.name AS sup, s.phone, s.phone2, s.gstin, s.address FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE o.id = ?", [(int) get('id')]) : null;
if (!$po) error_page(404, 'Order not found', 'It may have been deleted, or the link is old.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
party_guard('supplier', (int) $po['supplier_id']);
$bytes = po_pdf_bytes($po, get('rates') && can('items.cost'));
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . po_pdf_name($po) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $bytes;
