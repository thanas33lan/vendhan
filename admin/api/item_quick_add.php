<?php
// Quick add a product from a search dropdown (Quick Bill, New Bill, Quotation, Goods from customer).
//   GET  ?meta=1  -> {brands, categories, units} for the form's suggestion lists
//   POST (with _csrf) name, brand, category, mfr_part_no, hsn_code, unit, gst_rate, sale_price, dealer_price, mrp,
//        purchase_price, incl (prices typed incl. GST), opening_qty
//        -> {ok: true, item: {...same fields as api/item_search.php}}
//        -> {ok: false, error: "...", existing: {...item}}  when the part no. / name is already in stock
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();
header('Content-Type: application/json');

const QA_FIELDS = "id, part_number, mfr_part_no, name, brand, hsn_code, unit, gst_rate, sale_price, dealer_price, mrp, purchase_price, stock_qty";
$fail = function (string $msg, ?array $existing = null, int $code = 422) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg, 'existing' => $existing]);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (!get('meta')) $fail('POST only', null, 405);
    $col = fn($c) => array_column(all("SELECT DISTINCT $c v FROM items WHERE $c IS NOT NULL AND $c <> '' ORDER BY $c LIMIT 400"), 'v');
    echo json_encode(['brands' => $col('brand'), 'categories' => $col('category'), 'units' => array_values(array_unique(array_merge(['Nos', 'Set', 'Pair', 'Litre', 'Box', 'Metre', 'Kg'], $col('unit'))))]);
    exit;
}
need('items.create');   // role privilege "Add products"
if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) $fail('Session expired — reload the page and try again.', null, 403);

$name = trim(preg_replace('/\s+/', ' ', (string) post('name')));
$pn   = trim((string) post('mfr_part_no'));
if ($name === '') $fail('Enter the product name.');
if (mb_strlen($name) > 200) $fail('Product name is too long.');

// already there? (supplier part no. / our code, or exactly the same name)
if ($pn !== '' && ($dup = find_item_by_pn($pn))) {
    $fail('Part no. "' . $pn . '" is already in stock as ' . $dup['name'] . ' (' . $dup['part_number'] . ').', one("SELECT " . QA_FIELDS . " FROM items WHERE id = ?", [$dup['id']]));
}
if ($dup = one("SELECT " . QA_FIELDS . " FROM items WHERE LOWER(name) = LOWER(?) AND active = 1 LIMIT 1", [$name])) {
    $fail('A product named "' . $dup['name'] . '" already exists (' . $dup['part_number'] . ').', $dup);
}

$gst = num(post('gst_rate'));
if (!in_array($gst, [0.0, 0.25, 3.0, 5.0, 12.0, 18.0, 28.0], true)) $gst = 18.0;
$incl = (bool) post('incl');
$price = fn($k) => max(0, num(post($k)));
$data = [
    'mfr_part_no'    => $pn !== '' ? $pn : null,
    'name'           => $name,
    'brand'          => trim((string) post('brand')) ?: null,
    'category'       => trim((string) post('category')) ?: null,
    'hsn_code'       => trim((string) post('hsn_code')) ?: null,
    'unit'           => trim((string) post('unit')) ?: 'Nos',
    'gst_rate'       => $gst,
    'purchase_price' => $price('purchase_price'),
    'sale_price'     => $price('sale_price'),
    'dealer_price'   => $price('dealer_price'),
    'mrp'            => $price('mrp'),        // MRP always includes GST
    'active'         => 1,
    'price_includes_gst' => $incl ? 1 : 0,
];
// prices are stored before GST (see items/edit.php)
if ($incl) foreach (['purchase_price', 'sale_price', 'dealer_price'] as $k) $data[$k] = without_gst($data[$k], $gst);

$pdo = db();
$pdo->beginTransaction();
try {
    $id = create_item($data + ['stock_qty' => 0]);
    $qty = num(post('opening_qty'));
    if ($qty != 0) move_stock($id, $qty, 'opening', 'opening', null, 'Opening stock (quick add)');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    error_log('Quick add item failed: ' . $e->getMessage());
    $fail('Could not save the product: ' . $e->getMessage(), null, 500);
}
echo json_encode(['ok' => true, 'item' => one("SELECT " . QA_FIELDS . " FROM items WHERE id = ?", [$id])]);
