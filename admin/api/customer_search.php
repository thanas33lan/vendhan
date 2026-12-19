<?php
// Customer lookup for the Quick Bill screen.
//   ?q=<name / phone / vehicle>  -> up to 12 matches, each with its balance due (same maths as customer_balance())
//   ?q=                          -> customers with the biggest dues (shown when the search box is opened empty)
//   ?id=<customer id>            -> one customer with the dues summary: unpaid bills, last payment, last bill
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/vehicles.php';
require_once __DIR__ . '/../../includes/credit_notes.php';
require_login();
header('Content-Type: application/json');

// balance = opening + bills - paid at billing - later payments - goods received from the customer - sales returns (see customer_balance())
define('CUST_SQL', "SELECT c.id, c.name, c.legal_name, c.customer_type, c.day_bill, c.phone, c.whatsapp, c.gstin, c.state_code, c.vehicle_no,
        ROUND(c.opening_balance + COALESCE(i.billed, 0) - COALESCE(i.paid, 0) - COALESCE(p.paid, 0) - COALESCE(g.goods, 0) - COALESCE(cn.cn, 0), 2) AS balance,
        COALESCE(i.unpaid, 0) AS unpaid_bills, i.last_bill
    FROM customers c
    LEFT JOIN (SELECT customer_id, SUM(total) billed, SUM(paid_amount) paid, SUM(status <> 'paid') unpaid, MAX(invoice_date) last_bill
               FROM invoices GROUP BY customer_id) i ON i.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(amount) paid FROM customer_payments GROUP BY customer_id) p ON p.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(total) goods FROM customer_goods GROUP BY customer_id) g ON g.customer_id = c.id
    " . credit_notes_join_sql());

$id = (int) get('id');
if ($id) {
    party_guard('customer', $id);
    $c = one(CUST_SQL . " WHERE c.id = ?", [$id]);
    if (!$c) { http_response_code(404); echo '{}'; exit; }
    // open bills, oldest first, with what is still owed on each
    $open = array_values(array_filter(bills_with_due(all("SELECT i.id, i.customer_id, i.invoice_no, i.invoice_date, i.total, i.status, DATEDIFF(CURDATE(), i.invoice_date) AS days
         FROM invoices i WHERE i.customer_id = ? AND i.status <> 'paid' ORDER BY i.invoice_date, i.id", [$id])), fn($b) => $b['status'] !== 'paid'));
    $c['bills'] = array_slice($open, 0, 6);
    $c['unpaid_bills'] = count($open);
    $c['last_payment'] = one(
        "SELECT amount, paid_on, mode FROM (
            SELECT amount, paid_on, mode, created_at FROM customer_payments WHERE customer_id = :a AND amount > 0
            UNION ALL
            SELECT paid_amount, invoice_date, payment_mode, created_at FROM invoices WHERE customer_id = :b AND paid_amount > 0
         ) x ORDER BY paid_on DESC, created_at DESC LIMIT 1", ['a' => $id, 'b' => $id]);
    $c['last_bill_row'] = one("SELECT id, invoice_no, invoice_date, total FROM invoices WHERE customer_id = ? ORDER BY invoice_date DESC, id DESC LIMIT 1", [$id]);
    $c['bill_count'] = (int) scalar("SELECT COUNT(*) FROM invoices WHERE customer_id = ?", [$id]);
    $c['vehicles'] = array_column(customer_vehicles($id), 'vehicle_no');
    echo json_encode($c);
    exit;
}

$term = trim(get('q'));
if ($term === '') {
    // &skip=<id>: leave out the default DIRECT CUSTOMERS account (its "dues" are walk-in day bills)
    $rows = all(CUST_SQL . " WHERE c.active = 1 AND " . party_sql('customer', 'c.id') . " AND c.id <> ? HAVING balance > 0.5 ORDER BY balance DESC LIMIT 8", [(int) get('skip')]);
} else {
    $like = '%' . $term . '%';
    $rows = all(CUST_SQL . " WHERE c.active = 1 AND " . party_sql('customer', 'c.id') . " AND (c.name LIKE :a OR c.legal_name LIKE :b OR c.phone LIKE :c OR c.whatsapp LIKE :d OR c.vehicle_no LIKE :e" . vehicle_search_sql('c', ':f') . ")
        ORDER BY (c.name LIKE :starts) DESC, " . customer_last_activity_sql('c') . " DESC, c.name LIMIT 12",
        ['a' => $like, 'b' => $like, 'c' => $like, 'd' => $like, 'e' => $like, 'starts' => $term . '%'] + (vehicles_ready() ? ['f' => $like] : []));
    $vm = customer_vehicles_map(array_column($rows, 'id'));
    foreach ($rows as &$r) {   // a school with many buses: show the vehicle that matched
        $r['vehicles'] = $vm[(int) $r['id']] ?? [];
        foreach ($r['vehicles'] as $vno) if (stripos($vno, $term) !== false) { $r['vehicle_no'] = $vno; break; }
    }
    unset($r);
}
if ($rows) {   // how many bills are really unpaid (money on account counts), and since how many days
    $n = array_count_values(array_map('intval', array_column(array_filter(bills_with_due(all("SELECT id, customer_id, total, status FROM invoices WHERE status <> 'paid' AND customer_id IN ("
        . implode(',', array_map('intval', array_column($rows, 'id'))) . ")")), fn($b) => $b['status'] !== 'paid'), 'customer_id')));
    foreach ($rows as &$r) $r['unpaid_bills'] = $n[(int) $r['id']] ?? 0;
    unset($r);
    $rows = with_due_days('customer', $rows);
}
echo json_encode($rows);
