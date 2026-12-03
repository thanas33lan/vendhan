<?php
/**
 * Tests for grocery mode and stock control: pack sizes, supplier free qty, purchase returns, goods taken by a supplier,
 * free goods / wastage, offers (buy N get M free) on bills, supplier statement, migration V018 on an older database.
 * Uses the throwaway database `vendhan_test` (re-created on every run). Never touches the live `vendhan` database.
 *
 *   php tests/grocery.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test');
define('ANTHROPIC_API_KEY', '');
define('INVOICE_PDF_DIR', sys_get_temp_dir() . '/vendhan_test_bills_' . getmypid());   // never the live bills/ folder
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test');
$root->exec('CREATE DATABASE vendhan_test CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/purchase.php';
require __DIR__ . '/../includes/stock_ops.php';
require __DIR__ . '/../includes/invoice_calc.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function throws(callable $fn, string $contains): void
{
    try { $fn(); } catch (Throwable $e) { if (stripos($e->getMessage(), $contains) === false) throw new Exception("message '{$e->getMessage()}' lacks '$contains'"); return; }
    throw new Exception("expected an error containing '$contains'");
}
$stock = fn(int $id) => (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$id]);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid;
$_SESSION['db'] = session_db_key();

echo "Business type\n";
test('a new shop is "any business": neutral words, no extras', function () {
    eq(business_type(), 'general');
    eq(biz('dealer'), 'Wholesale'); eq(biz('code'), 'Item Code'); eq(biz('item'), 'Product');
    ok(!feature_on('vehicles') && !feature_on('packs') && !feature_on('batch'), 'no extras on a new shop');
    eq(biz_default_gst(), 18.0);
    ok(in_array('Pcs', biz_units(), true));
});

test('old spare-parts copy (like vendhan) keeps everything: Part No., Dealer, vehicles', function () {
    q("DELETE FROM settings WHERE k = 'business_type'");   // very old copy: no setting at all = spare parts
    $c = &settings_cache(); unset($c['business_type']);
    eq(business_type(), 'spares');
    save_setting('business_type', 'spares');
    eq(biz('code'), 'Part No.'); eq(biz('dealer'), 'Dealer'); eq(biz('dealer_price'), 'Dealer Price'); eq(biz('item'), 'Item');
    eq(biz('mfr_code'), 'Mfr / Supplier Part No.'); eq(biz('search_hint'), 'Search part number, name, brand…'); eq(biz('stock_menu'), 'Stock');
    ok(feature_on('vehicles'), 'vehicles on'); ok(!feature_on('packs') && !feature_on('batch'), 'no grocery extras');
    // the shop's own choices win over the old kind
    save_setting('feat_vehicles', '0'); ok(!feature_on('vehicles'), 'switched off');
    save_setting('feat_vehicles', '1'); ok(feature_on('vehicles'), 'switched on again');
    save_setting('word_code', 'sku'); eq(biz('code'), 'SKU');
    save_setting('word_code', 'bogus'); eq(biz('code'), 'Part No.', 'an unknown choice falls back');
    q("DELETE FROM settings WHERE k IN ('feat_vehicles', 'word_code')");
    $c = &settings_cache(); unset($c['feat_vehicles'], $c['word_code']);
});

test('old grocery copy keeps pack sizes, batch & expiry, wholesale words; makes DIRECT CUSTOMERS', function () {
    save_setting('business_type', 'grocery');
    apply_business_defaults('grocery');
    ok(is_grocery());
    ok(feature_on('packs') && feature_on('batch') && !feature_on('vehicles'), 'grocery extras on');
    eq(biz('dealer'), 'Wholesale');
    eq(biz_default_gst(), 5.0);
    ok(in_array('Kg', biz_units(), true));
    ok((int) setting('direct_customer_id') > 0, 'direct customer created');
    eq(scalar("SELECT name FROM customers WHERE id = ?", [(int) setting('direct_customer_id')]), 'DIRECT CUSTOMERS');
    apply_business_defaults('grocery');   // twice: no second direct customer
    eq((int) scalar("SELECT COUNT(*) FROM customers WHERE name = 'DIRECT CUSTOMERS'"), 1);
    eq(pack_item_name(' Turmeric  Powder ', '50 GM'), '50 GM Turmeric Powder');
    eq(qty_fmt('10.000'), '10'); eq(qty_fmt('0.250'), '0.25'); eq(qty_fmt(1.125), '1.125');
});

$sup = insert('suppliers', ['name' => 'ARUN ENTERPRISES', 'phone' => '9962855122', 'opening_balance' => 0]);
$shop = insert('customers', ['name' => 'AYYANAR STORES', 'customer_type' => 'dealer', 'phone' => '9788935846']);
$g50 = create_item(['name' => '50 GM Turmeric Powder', 'base_name' => 'Turmeric Powder', 'pack_size' => '50 GM', 'unit' => 'Pkt', 'brand' => 'AE', 'category' => 'Masala',
                    'gst_rate' => 5, 'purchase_price' => 200, 'sale_price' => 238.10, 'dealer_price' => 230, 'stock_qty' => 0]);
$g100 = create_item(['name' => '100 GM Turmeric Powder', 'base_name' => 'Turmeric Powder', 'pack_size' => '100 GM', 'unit' => 'Pkt', 'brand' => 'AE', 'category' => 'Masala',
                     'gst_rate' => 5, 'purchase_price' => 390, 'sale_price' => 450, 'stock_qty' => 0, 'group_id' => $g50]);
$chilli = create_item(['name' => '50 GM Chilli Powder', 'base_name' => 'Chilli Powder', 'pack_size' => '50 GM', 'unit' => 'Kg', 'gst_rate' => 5, 'purchase_price' => 250, 'sale_price' => 285.71, 'stock_qty' => 0]);

echo "Pack sizes & purchases\n";
test('sizes of one product share a group; qty keeps 3 decimals', function () use ($g50, $g100, $stock) {
    eq((int) scalar("SELECT COUNT(*) FROM items WHERE id = ? OR group_id = ?", [$g50, $g50]), 2);
    move_stock($g50, 0.125, 'opening', 'opening', null, 'test');
    eq($stock($g50), 0.125);
    move_stock($g50, -0.125, 'adjustment', 'adjust', null, 'test');
});
$pid = 0;
test('purchase with free qty from supplier: stock gets qty + free, bill charges qty only; batch & expiry kept', function () use ($sup, $g50, $chilli, $stock, &$pid) {
    db()->beginTransaction();
    $pid = create_purchase(['supplier_id' => $sup, 'bill_no' => 'DE2481', 'bill_date' => '2026-08-03', 'lines' => [
        ['pn' => '', 'item_id' => $g50, 'name' => '50 GM Turmeric Powder', 'qty' => 10, 'free' => 1, 'rate' => 200, 'gst' => 5, 'batch' => 'B12', 'expiry' => '2027-02-01'],
        ['pn' => '', 'item_id' => $chilli, 'name' => '50 GM Chilli Powder', 'qty' => 10.5, 'rate' => 250, 'gst' => 5],
    ]], $GLOBALS['uid'], true);
    db()->commit();
    eq($stock($g50), 11.0);
    eq($stock($chilli), 10.5);
    eq((float) scalar("SELECT total FROM purchases WHERE id = ?", [$pid]), round((10 * 200 + 10.5 * 250) * 1.05, 2));
    $l = one("SELECT * FROM purchase_items WHERE purchase_id = ? AND item_id = ?", [$pid, $g50]);
    eq($l['batch_no'], 'B12'); eq($l['expiry_date'], '2027-02-01'); eq((float) $l['free_qty'], 1.0);
});

echo "Purchase returns\n";
test('return from a bill: checks what can go back, stock out, supplier due down; delete puts it back', function () use ($sup, $g50, $stock, &$pid) {
    $before = supplier_balance($sup);
    $pi = (int) scalar("SELECT id FROM purchase_items WHERE purchase_id = ? AND item_id = ?", [$pid, $g50]);
    throws(fn() => create_purchase_return(['purchase_id' => $pid, 'lines' => [['item_id' => $g50, 'purchase_item_id' => $pi, 'qty' => 12, 'rate' => 200, 'gst' => 5]]], 1), 'only 11 can go back');
    $rid = create_purchase_return(['purchase_id' => $pid, 'reason' => 'Damaged', 'lines' => [['item_id' => $g50, 'purchase_item_id' => $pi, 'qty' => 2, 'rate' => 200, 'gst' => 5]]], 1);
    eq((float) scalar("SELECT total FROM purchase_returns WHERE id = ?", [$rid]), 420.0);
    eq($stock($g50), 9.0);
    eq(supplier_balance($sup), round($before - 420, 2));
    $left = array_column(purchase_returnable($pid), 'can_return', 'item_id');
    eq((float) $left[$g50], 9.0);
    ok(str_starts_with((string) scalar("SELECT return_no FROM purchase_returns WHERE id = ?", [$rid]), 'PR/'));
    delete_purchase_return($rid);
    eq($stock($g50), 11.0);
    eq(supplier_balance($sup), $before);
    $rid = create_purchase_return(['supplier_id' => $sup, 'lines' => [['item_id' => $g50, 'qty' => 1, 'rate' => 200, 'gst' => 5]]], 1);   // without a bill
    eq($stock($g50), 10.0);
    eq(supplier_balance($sup), round($before - 210, 2));
});

echo "Goods taken by a supplier\n";
test('supplier takes stock: stock out, value off what we owe; money received is a negative payment', function () use ($sup, $chilli, $stock) {
    $before = supplier_balance($sup);
    $gid = create_supplier_goods($sup, '2026-08-05', [['item_id' => $chilli, 'qty' => 2, 'rate' => 300]], 'took back', 1);
    eq($stock($chilli), 8.5);
    eq(supplier_balance($sup), round($before - 600, 2));
    insert('supplier_payments', ['supplier_id' => $sup, 'amount' => -100, 'mode' => 'Cash', 'paid_on' => '2026-08-05']);
    eq(supplier_balance($sup), round($before - 500, 2));
    $L = supplier_ledger($sup, '', '');
    eq($L['closing'], supplier_balance($sup), 'statement closing = balance');
    ok(in_array('goods', array_column($L['rows'], 'type'), true) && in_array('return', array_column($L['rows'], 'type'), true));
    $L2 = supplier_ledger($sup, '2026-08-04', '');
    eq($L2['closing'], $L['closing'], 'opening carries earlier rows');
    delete_supplier_goods($gid);
    eq($stock($chilli), 10.5);
    ok(strlen(supplier_statement_pdf_bytes($L)) > 1000, 'statement PDF');
});

echo "Free goods & wastage\n";
test('wastage and free goods leave stock, valued at cost, with reason and shop', function () use ($g100, $chilli, $shop, $stock) {
    move_stock($g100, 20, 'opening', 'opening', null, 'test');
    $w = create_stock_issue('waste', ['reason' => 'Expired', 'lines' => [['item_id' => $g100, 'qty' => 3]]], 1);
    eq($stock($g100), 17.0);
    eq((float) scalar("SELECT total_cost FROM stock_issues WHERE id = ?", [$w]), 1170.0);
    eq(scalar("SELECT type FROM stock_movements WHERE ref_type = 'stock_issue' AND ref_id = ?", [$w]), 'waste');
    throws(fn() => create_stock_issue('waste', ['reason' => '', 'lines' => [['item_id' => $g100, 'qty' => 1]]], 1), 'why');
    $f = create_stock_issue('free', ['reason' => 'Sample', 'customer_id' => $shop, 'lines' => [['item_id' => $chilli, 'qty' => 0.5]]], 1);
    eq($stock($chilli), 10.0);
    eq((int) scalar("SELECT customer_id FROM stock_issues WHERE id = ?", [$f]), $shop);
    delete_stock_issue($w);
    eq($stock($g100), 20.0);
});

echo "Offers on bills\n";
test('buy 10 get 1 free: earned per 10, best offer wins, customer type respected', function () use ($g50, $g100) {
    insert('offers', ['name' => '10 + 1', 'item_id' => $g50, 'buy_qty' => 10, 'free_qty' => 1, 'customer_type' => 'all', 'active' => 1]);
    insert('offers', ['name' => '5 + 1 for wholesale', 'item_id' => $g100, 'buy_qty' => 5, 'free_qty' => 1, 'customer_type' => 'dealer', 'active' => 1]);
    insert('offers', ['name' => 'expired', 'item_id' => $g50, 'buy_qty' => 2, 'free_qty' => 1, 'customer_type' => 'all', 'active' => 1, 'valid_to' => '2020-01-01']);
    $e = offers_earned([$g50 => 25, $g100 => 5], '2026-08-10', 'retail');
    eq(count($e), 1); eq($e[0][2], 2.0);
    $e = offers_earned([$g50 => 9.999, $g100 => 10], '2026-08-10', 'dealer');
    eq(count($e), 1); eq($e[0][2], 2.0); eq($e[0][1], $g100);
});
test('saving a bill gives the free goods to the shop; re-applying replaces them; cancelling brings stock back', function () use ($g50, $shop, $stock) {
    $s0 = $stock($g50);
    $inv = insert('invoices', ['invoice_no' => 'T/9', 'invoice_type' => 'gst', 'invoice_date' => '2026-08-10', 'customer_id' => $shop, 'customer_name' => 'AYYANAR STORES', 'total' => 2500]);
    insert('invoice_items', ['invoice_id' => $inv, 'item_id' => $g50, 'description' => '50 GM Turmeric Powder', 'qty' => 10, 'rate' => 238.10, 'gst_rate' => 5]);
    move_stock($g50, -10, 'sale', 'invoice', $inv, 'Bill T/9');
    $given = apply_bill_offers($inv, 1);
    eq(count($given), 1); eq($given[0][1], 1.0);
    eq($stock($g50), $s0 - 11);
    apply_bill_offers($inv, 1);   // bill edited / saved again: still just one free entry
    eq((int) scalar("SELECT COUNT(*) FROM stock_issues WHERE invoice_id = ?", [$inv]), 1);
    eq($stock($g50), $s0 - 11);
    eq((int) scalar("SELECT customer_id FROM stock_issues WHERE invoice_id = ?", [$inv]), $shop);
    eq(count(invoice_free_lines($inv)), 1);
    remove_invoice_free($inv);
    eq($stock($g50), $s0 - 10);
});

echo "Tally-style bill\n";
test('bill like the shop photo: rates incl. GST, 2% discount, GST after discount, Tamil names, one page', function () use ($shop) {
    require_once APP_ROOT . '/includes/invoice_calc.php';
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    save_setting('invoice_layout', 'tally');
    eq(invoice_layout(), 'tally');
    $lines = [];
    foreach ([['50 GM மஞ்சள் பொடி', 10, 250], ['50 GM வத்தல் பொடி', 10, 300], ['50 GM சிக்கன் மசாலா', 20, 330]] as [$d, $q, $r]) {
        $id = create_item(['name' => $d, 'unit' => 'Kg', 'gst_rate' => 5, 'sale_price' => $r / 1.05, 'stock_qty' => 0]);
        $lines[] = ['item_id' => $id, 'pn' => '', 'desc' => $d, 'hsn' => '09109100', 'qty' => $q, 'rate' => $r, 'disc' => 0, 'gst' => 5];
    }
    [$lines, $tot] = compute_bill($lines, 'gst', true, false, 242.00);      // 2% of 12,100 incl. GST
    eq($tot['total'], 11858.0);
    ok(abs($tot['taxable_value'] * 0.05 - ($tot['cgst'] + $tot['sgst'])) < 0.02, 'GST on the amount after discount');
    $inv = insert('invoices', ['invoice_no' => 'T/50', 'invoice_type' => 'gst', 'invoice_date' => '2026-11-18', 'customer_id' => $shop, 'customer_name' => 'AYYANAR STORES',
                               'prices_include_gst' => 1, 'vehicle_no' => 'TN76AU5320'] + $tot);
    foreach ($lines as $l) insert('invoice_items', bill_line_row($inv, $l, 'gst'));
    eq(round((float) scalar("SELECT rate FROM invoice_items WHERE invoice_id = ? ORDER BY id LIMIT 1", [$inv]) * 1.05, 2), 250.0, 'rate keeps 4 decimals');
    $html = invoice_pdf_html($inv);
    ok(str_contains($html, 'TN76AU5320') && str_contains($html, '(-)2') && str_contains($html, 'Description of Goods'), 'tally layout parts');
    ok(str_contains($html, '250.00'), 'rate incl. tax printed back as typed');
    ok(class_exists('Imagick') ? str_contains($html, 'data:image/png') : true, 'Tamil drawn as picture');
    $pdf = invoice_pdf_bytes($inv);
    ok(str_starts_with($pdf, '%PDF'), 'pdf');
    ok(substr_count($pdf, '/Type /Page') - substr_count($pdf, '/Type /Pages') === 1, 'one page');
    // non-GST view of the same bill and the modern design still render
    ok(str_contains(invoice_pdf_html($inv, 0, true), '(-)2'), 'discount kept in the without-GST view');
    save_setting('invoice_layout', 'modern');
    ok(str_contains(invoice_pdf_html($inv), 'NET TOTAL'), 'modern design');
});

echo "Migration V018 on an older database\n";
test('V018 + V019 apply on top of a V017 database and keep data', function () {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // schema as it was just before V018 was added
    $schema = shell_exec('cd ' . escapeshellarg(APP_ROOT) . ' && c=$(git log --diff-filter=A --format=%H -- config/migrations/V018__grocery_mode.sql | tail -1)'
                         . ' && git show "${c:-HEAD}~1:config/schema.sql" 2>/dev/null');
    if (!$schema) { echo "       (skipped: no git history)\n"; return; }
    $pdo->exec('DROP DATABASE IF EXISTS vendhan_test'); $pdo->exec('CREATE DATABASE vendhan_test CHARACTER SET utf8mb4'); $pdo->exec('USE vendhan_test');
    $pdo->exec($schema);
    $pdo->exec("INSERT INTO items (item_no, part_number, name, stock_qty) VALUES (1, 'VENX', 'OLD', 2.5)");
    require_once APP_ROOT . '/includes/migrate.php';
    foreach (['V018__grocery_mode', 'V019__invoice_transport'] as $mf)
        foreach (sql_statements((string) file_get_contents(APP_ROOT . "/config/migrations/$mf.sql")) as $st) $pdo->exec($st);
    eq($pdo->query("SELECT stock_qty FROM items WHERE part_number = 'VENX'")->fetchColumn(), '2.500');
    eq($pdo->query("SELECT v FROM settings WHERE k = 'business_type'")->fetchColumn(), 'spares');
    eq((int) $pdo->query("SELECT COUNT(*) FROM permissions WHERE perm IN ('purchases.return','stock.free','reports.stock')")->fetchColumn(), 3);
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
