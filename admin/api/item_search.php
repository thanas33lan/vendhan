<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();
header('Content-Type: application/json');

$term = trim(get('q'));
if (mb_strlen($term) < 2) {
    echo '[]';
    exit;
}
// Every word typed must appear somewhere (name, brand, category, codes): "turmeric 50" finds "50 GM Turmeric Powder".
// A scanned barcode / exact code comes first.
$where = []; $p = [];
foreach (array_slice(preg_split('/\s+/', $term), 0, 6) as $n => $w) {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
    $where[] = "(name LIKE :w{$n}a OR part_number LIKE :w{$n}b OR brand LIKE :w{$n}c OR mfr_part_no LIKE :w{$n}d OR category LIKE :w{$n}e OR barcode LIKE :w{$n}f)";
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $k) $p["w$n$k"] = $like;
}
$rows = all(
    "SELECT id, part_number, mfr_part_no, barcode, name, base_name, pack_size, group_id, brand, category, hsn_code, unit, gst_rate, price_includes_gst,
            sale_price, dealer_price, mrp, purchase_price, stock_qty
     FROM items
     WHERE active = 1 AND (" . implode(' AND ', $where) . " OR barcode = :bc)
     ORDER BY (part_number = :x1 OR mfr_part_no = :x2 OR barcode = :x3) DESC, COALESCE(base_name, name), group_id, id
     LIMIT 25",
    $p + ['bc' => $term, 'x1' => $term, 'x2' => $term, 'x3' => $term]
);
echo json_encode($rows);
