<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/serials.php';
require_login();
header('Content-Type: application/json');

$term = trim(get('q'));
if (mb_strlen($term) < 2) {
    echo '[]';
    exit;
}
// Every word typed must appear somewhere (name, brand, category, codes): "turmeric 50" finds "50 GM Turmeric Powder".
// A scanned barcode / exact code comes first, then the recently used products (sold / bought / adjusted), never used last.
$where = []; $p = [];
foreach (array_slice(preg_split('/\s+/', $term), 0, 6) as $n => $w) {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
    $where[] = "(name LIKE :w{$n}a OR part_number LIKE :w{$n}b OR brand LIKE :w{$n}c OR mfr_part_no LIKE :w{$n}d OR category LIKE :w{$n}e OR barcode LIKE :w{$n}f)";
    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $k) $p["w$n$k"] = $like;
}
// a scanned / typed serial number of a unit in stock (battery …) finds its product, with that serial ready to bill
// (also inside a longer QR); a sold one still finds its product (return, warranty). A part of a number only when nothing else is found.
$sn = serials_find($term, false)[0] ?? null;
$run = fn(?array $sn) => all(
    "SELECT id, part_number, mfr_part_no, barcode, name, base_name, pack_size, group_id, brand, category, hsn_code, unit, gst_rate, price_includes_gst,
            sale_price, dealer_price, mrp, purchase_price, stock_qty, " . (serials_ready() ? 'has_serial' : '0 AS has_serial') . "
     FROM items
     WHERE active = 1 AND " . item_sql('id') . " AND (" . implode(' AND ', $where) . " OR barcode = :bc OR id = :sn1)
     ORDER BY id = :sn2 DESC, (part_number = :x1 OR mfr_part_no = :x2 OR barcode = :x3) DESC, " . item_last_used_sql() . " DESC, COALESCE(base_name, name), group_id, id
     LIMIT 25",
    $p + ['bc' => $term, 'x1' => $term, 'x2' => $term, 'x3' => $term, 'sn1' => (int) ($sn['item_id'] ?? 0), 'sn2' => (int) ($sn['item_id'] ?? 0)]
);
$rows = $run($sn);
if (!$rows && ($sn = serials_find($term)[0] ?? null)) $rows = $run($sn);
if ($sn && $sn['match'] === 'exact' && $sn['status'] === 'in_stock') foreach ($rows as &$r) if ((int) $r['id'] === (int) $sn['item_id']) { $r['scan_serial'] = $sn['serial']; break; }
unset($r);
if (!can('items.cost')) foreach ($rows as &$r) unset($r['purchase_price']);   // purchase price only for logins that may see it (route users never)
unset($r);
echo json_encode($rows);
