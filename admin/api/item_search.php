<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();
header('Content-Type: application/json');

$term = trim(get('q'));
if (strlen($term) < 2) {
    echo '[]';
    exit;
}
$like = '%' . $term . '%';
$rows = all(
    "SELECT id, part_number, mfr_part_no, name, brand, hsn_code, unit, gst_rate, sale_price, dealer_price, mrp, purchase_price, stock_qty
     FROM items
     WHERE active = 1 AND (part_number LIKE :a OR name LIKE :b OR brand LIKE :c OR mfr_part_no LIKE :d)
     ORDER BY (part_number = :exact OR mfr_part_no = :exact2) DESC, name
     LIMIT 15",
    ['a' => $like, 'b' => $like, 'c' => $like, 'd' => $like, 'exact' => $term, 'exact2' => $term]
);
echo json_encode($rows);
