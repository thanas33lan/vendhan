<?php
// Products for the barcode labels page (admin/items/label.php).
//   GET  ids=1,2 | set=stock | set=all | set=c:<category> | set=b:<brand>   → {items, more}
//   POST make=1, ids=1,2   an in-shop barcode for those without one          → {items, more}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/barcode.php';
require_login();
need('items.view');
header('Content-Type: application/json');

$ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) (post('ids') ?: get('ids')))))), 0, LABELS_ITEMS_MAX);
$set = (string) get('set');
$p = [];
if ($ids) $where = 'id IN (' . implode(',', $ids) . ')';
elseif ($set === 'stock') $where = 'active = 1 AND stock_qty > 0';
elseif ($set === 'all') $where = 'active = 1';
elseif (str_starts_with($set, 'c:')) { $where = 'active = 1 AND category = ?'; $p = [substr($set, 2)]; }
elseif (str_starts_with($set, 'b:')) { $where = 'active = 1 AND brand = ?'; $p = [substr($set, 2)]; }
else { echo '{"items":[],"more":0}'; exit; }
$where .= ' AND ' . item_sql('id');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('make')) {
    check_csrf();
    need('items.edit');
    foreach ($ids ? all("SELECT id FROM items WHERE $where AND (barcode IS NULL OR TRIM(barcode) = '')") : [] as $r) {
        try { item_barcode_ensure((int) $r['id']); } catch (RuntimeException $e) { }   // stays without one in the list
    }
}
$n = (int) scalar("SELECT COUNT(*) FROM items WHERE $where", $p);
$rows = all("SELECT id, name, part_number, brand, barcode, mrp, stock_qty FROM items WHERE $where ORDER BY name, id LIMIT " . LABELS_ITEMS_MAX, $p);
echo json_encode(['more' => max(0, $n - count($rows)), 'items' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => (string) $r['part_number'],
    'brand' => (string) $r['brand'], 'code' => trim((string) $r['barcode']), 'mrp' => (float) $r['mrp'], 'stock' => (float) $r['stock_qty']], $rows)], JSON_INVALID_UTF8_SUBSTITUTE);
