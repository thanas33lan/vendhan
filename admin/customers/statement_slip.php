<?php
// Customer account statement as a receipt-size slip.  ?id=<customer id>&from=Y-m-d&to=Y-m-d (default this month)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/account_slip.php';
require_login();
need('customers.view');
$id = (int) get('id');
party_guard('customer', $id);
$R = date_range('month');
$S = account_slip('customer', $id, $R['from'], $R['to']);
if (!$S) error_page(404, 'Customer not found', 'It may have been deleted, or the link is old.', error_links(false), 'search');
account_slip_page($S, url('admin/customers/view.php?id=' . $id));
