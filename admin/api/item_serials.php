<?php
// Serial numbers of a product that are in stock — the picker on bills and purchases (assets/js/serials.js).
//   GET ?item_id=<id>[&q=<part>][&purchase_id=<id> — only from that purchase (returns)][&free=1 — only those entered on the
//       product itself, on no purchase yet] → {"serials":["A1","A2",…]}
//   POST (with _csrf) item_id, remove=<serial> — a wrongly entered number off the product (and off its purchase) → {ok} | {ok:false, error}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/serials.php';
require_login();
header('Content-Type: application/json');
header('Cache-Control: no-store');
$id = (int) ($_POST['item_id'] ?? get('item_id'));
$mine = (bool) scalar("SELECT 1 FROM items WHERE id = ? AND " . item_sql('id'), [$id]);   // a login limited to its own products
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (!$mine || !can('items.edit')) exit(json_encode(['ok' => false, 'error' => 'Not allowed.']));
    try { serials_change($id, (string) post('remove')); }
    catch (PDOException $e) { throw $e; }
    catch (RuntimeException $e) { exit(json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE)); }
    exit(json_encode(['ok' => true]));
}
$rows = !$mine ? [] : (get('free')
    ? (serials_ready() ? array_column(all("SELECT serial FROM item_serials WHERE item_id = ? AND status = 'in_stock' AND purchase_id IS NULL ORDER BY id LIMIT 300", [$id]), 'serial') : [])
    : serials_in_stock($id, trim((string) get('q')), 300, (int) get('purchase_id')));
echo json_encode(['serials' => $rows], JSON_UNESCAPED_UNICODE);
