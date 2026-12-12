<?php
/**
 * Purchase prices: kept before GST, shown and typed with GST (the numbers of THAMARAI bill D-2431: 721 / 944 / 911 / 601 with GST,
 * total 11,093). A price typed with GST must never raise the bill total. Throwaway database `vendhan_test_pgst`, dropped at the end.
 *
 *   php tests/purchase_gst.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_pgst');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_pgst');
$root->exec('CREATE DATABASE vendhan_test_pgst CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_pgst');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/purchase.php';
require_once __DIR__ . '/../includes/stock_ops.php';
require_once __DIR__ . '/../includes/bill_scan.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }

$sup = insert('suppliers', ['name' => 'THAMARAI ENTERPRISES', 'state_code' => '33']);
$bill = [['48PZTZ4L', 6, 721], ['48PZTX50', 3, 944], ['48PZTZ5L', 3, 911], ['36PZTX25', 2, 601]];
$typed = fn(float $incl) => round($incl / 1.18, 4);   // what the screens post for a price typed with GST (gstPrice in app.js, editLine in the app)

test('prices typed with GST: the bill total is exactly the paper bill, nothing added on top', function () use ($sup, $bill, $typed) {
    db()->beginTransaction();
    $id = create_purchase(['supplier_id' => $sup, 'bill_no' => 'TE/2627/D-2431', 'bill_date' => '2026-12-07',
        'lines' => array_map(fn($b) => ['pn' => $b[0], 'name' => $b[0], 'qty' => $b[1], 'rate' => $typed($b[2]), 'gst' => 18, 'sell' => $b[0] === '48PZTX50' ? $typed(1450) : 0, 'mrp' => 0, 'hsn' => ''], $bill)], 1);
    db()->commit();
    $p = one("SELECT * FROM purchases WHERE id = ?", [$id]);
    eq((float) $p['total'], 11093.0); eq((float) $p['subtotal'], 9400.85); eq((float) $p['gst_amount'], 1692.15);
    foreach (all("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$id]) as $k => $l) eq(with_gst($l['rate'], $l['gst_rate']), (float) $bill[$k][2], $l['description']);
});
test('new products of a purchase show their prices with GST; a selling price typed 1,450 stays 1,450 on a GST bill', function () {
    $i = one("SELECT * FROM items WHERE mfr_part_no = '48PZTX50'");
    eq((int) $i['price_includes_gst'], 1); eq(with_gst($i['purchase_price'], 18), 944.0); eq(with_gst($i['sale_price'], 18), 1450.0);
});
test('price history and warnings speak with GST, whatever the product\'s own switch says', function () {
    $c = ['field' => 'purchase_price', 'old_value' => 500, 'new_value' => 611.02, 'gst_rate' => 18, 'price_includes_gst' => 0];
    ok(str_contains(price_change_text($c), '590') && str_contains(price_change_text($c), '721'), price_change_text($c));
    $w = implode(' ', bill_line_warnings(['rate' => 611.02, 'gst' => 18], ['purchase_price' => 500, 'sale_price' => 600, 'mrp' => 0]));
    ok(str_contains($w, '590.00') && str_contains($w, '721.00') && str_contains($w, '708.00'), $w);
});
test('photo review: a % discount keeps the exact total', function () use ($typed) {
    $f = bill_review_form_from_post(['pn' => ['A'], 'qty' => ['3'], 'rate' => [(string) $typed(1000)], 'disc' => ['10'], 'disc_type' => ['pct'], 'gst' => ['18']]);
    eq(purchase_totals($f['lines'], 0)['total'], 2700.0);
});
test('editing a saved purchase without a change keeps its total to the paisa (also serial numbers, rates before GST, mixed)', function () use ($sup, $typed) {
    $mk = fn(string $pn, float $q, float $r, array $x = []) => $x + ['pn' => $pn, 'name' => $pn, 'hsn' => '', 'qty' => $q, 'rate' => $r, 'gst' => 18, 'sell' => 0, 'mrp' => 0];
    $sn = fn(string $p, int $n) => implode("\n", array_map(fn($i) => $p . (100000 + $i), range(1, $n)));
    foreach (['with GST' => [$mk('E1', 6, $typed(721)), $mk('E2', 3, $typed(911))], 'serials' => [$mk('E3', 6, $typed(721), ['serials' => $sn('EAE', 6)])],
              'before GST' => [$mk('E4', 1000, 100.13), $mk('E5', 7, 611.02)], 'mixed' => [$mk('E6', 60, $typed(721)), $mk('E7', 7, 800)]] as $k => $lines) {
        db()->beginTransaction();
        $id = create_purchase(['supplier_id' => $sup, 'bill_no' => 'ED-' . $k, 'bill_date' => today(), 'other_charges' => 0, 'paid_amount' => 0, 'pay_mode' => 'Cash', 'notes' => '', 'lines' => $lines], 1);
        db()->commit();
        $p = one("SELECT * FROM purchases WHERE id = ?", [$id]); $L = all("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$id]);
        $r = purchase_exact_rates($p, $L);
        $new = purchase_totals(array_map(fn($l, $x) => ['qty' => $l['qty'], 'rate' => $x, 'gst' => $l['gst_rate']], $L, $r), 0)['total'];
        eq($new, (float) $p['total'], $k);
        if ($k === 'serials') continue;   // the app may not edit bills with serial numbers in use
        db()->beginTransaction();
        update_purchase($id, ['bill_no' => 'ED-' . $k, 'bill_date' => today(), 'paid_amount' => 0, 'pay_mode' => 'Cash', 'lines' => array_map(fn($l, $x) => ['item_id' => $l['item_id'], 'qty' => $l['qty'], 'free' => 0, 'rate' => $x, 'gst' => $l['gst_rate']], $L, $r)], 1);
        db()->commit();
        eq((float) scalar("SELECT total FROM purchases WHERE id = ?", [$id]), (float) $p['total'], "$k saved again");
    }
});
test('order sheet typed with GST: the order value is exact', function () use ($sup, $typed) {
    require_once __DIR__ . '/../includes/purchase_orders.php';
    $it = one("SELECT id FROM items WHERE mfr_part_no = '48PZTZ4L'");
    $id = save_purchase_order(['supplier_id' => $sup, 'po_date' => today(), 'lines' => [['item_id' => $it['id'], 'qty' => 60, 'rate' => $typed(721), 'gst' => 18]]], 1);
    eq((float) scalar("SELECT total FROM purchase_orders WHERE id = ?", [$id]), 43260.0);
});

db()->exec('DROP DATABASE vendhan_test_pgst');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
