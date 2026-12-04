<?php
// Supplier account statement as a receipt-size slip.  ?id=<supplier id>&from=Y-m-d&to=Y-m-d (default this month)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/account_slip.php';
require_login();
need('suppliers.statement');
$id = (int) get('id');
party_guard('supplier', $id);
$R = date_range('month');
$S = account_slip('supplier', $id, $R['from'], $R['to']);
if (!$S) error_page(404, 'Supplier not found', 'It may have been deleted, or the link is old.', error_links(false), 'search');
account_slip_page($S, url('admin/suppliers/view.php?id=' . $id));
