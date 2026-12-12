<?php
/**
 * Serial numbers on purchases: a line with serials is saved as one row per unit (qty 1, its serial — like a bill that
 * lists each battery), the product is remembered as "Has serial numbers", the bill scan asks the AI for them.
 * Throwaway database `vendhan_test_psn`, dropped at the end.
 *
 *   php tests/purchase_serials.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_psn');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_psn');
$root->exec('CREATE DATABASE vendhan_test_psn CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_psn');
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
$bat = insert('items', ['part_number' => 'VEN-0001', 'name' => 'AUC-PZ-48PZTZ4L', 'gst_rate' => 18, 'stock_qty' => 0]);
$bat2 = insert('items', ['part_number' => 'VEN-0002', 'name' => 'AUC-PZ-36PZTX25', 'gst_rate' => 18, 'stock_qty' => 0]);
$oil = insert('items', ['part_number' => 'VEN-0003', 'name' => 'ENGINE OIL 1L', 'gst_rate' => 18, 'stock_qty' => 0]);
$buy = fn(array $lines, string $no) => in_tx(fn() => create_purchase(['supplier_id' => $sup, 'bill_no' => $no, 'bill_date' => today(), 'lines' => $lines], 1, false));
$rows = fn(int $pid) => all("SELECT item_id, qty, free_qty, amount, serials FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$pid]);

test('6 batteries with 6 serials → 6 rows of 1, each with its serial; stock 6; product remembered as having serials', function () use ($buy, $rows, $bat) {
    $pid = $buy([['item_id' => $bat, 'pn' => '', 'name' => 'AUC-PZ-48PZTZ4L', 'qty' => 6, 'rate' => 611.02, 'gst' => 18,
                  'serials' => "EAE4447A406565\nEAE4447A406566\nEAE4447A406569\nEAE4447A406567\nEAE4447A406561\nEAE4447A406563"]], 'D-1');
    $r = $rows($pid);
    eq(count($r), 6); eq(array_sum(array_column($r, 'qty')), 6);
    eq(array_column($r, 'serials'), ['EAE4447A406565', 'EAE4447A406566', 'EAE4447A406569', 'EAE4447A406567', 'EAE4447A406561', 'EAE4447A406563']);
    eq(round(array_sum(array_column($r, 'amount')), 2), 3666.12, 'amounts');
    eq((float) scalar("SELECT total FROM purchases WHERE id = ?", [$pid]), round(3666.12 * 1.18, 2), 'bill total');
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$bat]), 6.0);
    eq((int) scalar("SELECT COUNT(*) FROM item_serials WHERE item_id = ? AND status = 'in_stock'", [$bat]), 6);
    eq((int) scalar("SELECT has_serial FROM items WHERE id = ?", [$bat]), 1, 'has_serial');
});

test('3 units, 2 serials, 1 free → 2 rows with a serial + 1 row of the rest carrying the free one', function () use ($buy, $rows, $bat2) {
    $pid = $buy([['item_id' => $bat2, 'pn' => '', 'name' => 'AUC-PZ-36PZTX25', 'qty' => 3, 'free' => 1, 'rate' => 509.32, 'gst' => 18, 'serials' => "BAA1, BAA2"]], 'D-2');
    $r = $rows($pid);
    eq(array_map(fn($x) => [(float) $x['qty'], (float) $x['free_qty'], $x['serials']], $r), [[1.0, 0.0, 'BAA1'], [1.0, 0.0, 'BAA2'], [1.0, 1.0, null]]);
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$bat2]), 4.0, 'stock incl. free');
});

test('no serials → one row as before; has_serial asked "no" switches it off, "yes" on', function () use ($buy, $rows, $oil, $bat) {
    $pid = $buy([['item_id' => $oil, 'pn' => '', 'name' => 'ENGINE OIL 1L', 'qty' => 12, 'rate' => 300, 'gst' => 18]], 'D-3');
    eq(count($rows($pid)), 1); eq((int) scalar("SELECT has_serial FROM items WHERE id = ?", [$oil]), 0);
    $buy([['item_id' => $oil, 'pn' => '', 'name' => 'ENGINE OIL 1L', 'qty' => 1, 'rate' => 300, 'gst' => 18, 'has_serial' => 1]], 'D-4');
    eq((int) scalar("SELECT has_serial FROM items WHERE id = ?", [$oil]), 1, 'asked yes');
    $buy([['item_id' => $oil, 'pn' => '', 'name' => 'ENGINE OIL 1L', 'qty' => 1, 'rate' => 300, 'gst' => 18, 'has_serial' => 0]], 'D-5');
    eq((int) scalar("SELECT has_serial FROM items WHERE id = ?", [$oil]), 0, 'asked no');
    $buy([['item_id' => $bat, 'pn' => '', 'name' => 'AUC-PZ-48PZTZ4L', 'qty' => 1, 'rate' => 611.02, 'gst' => 18, 'has_serial' => null]], 'D-6');
    eq((int) scalar("SELECT has_serial FROM items WHERE id = ?", [$bat]), 1, 'not asked: stays on');
});

test('bill scan: the schema asks for serials per line; the reading keeps them (one per unit, no repeats)', function () {
    $li = bill_extraction_schema()['properties']['lines']['items'];
    eq(array_keys($li['properties']), $li['required']); ok(isset($li['properties']['serials']));
    $d = bill_normalize(['readable' => true, 'lines' => [['part_number' => '', 'description' => 'AUC-PZ-48PZTX50', 'hsn' => '', 'qty' => 3, 'unit_rate' => 800,
        'discount_percent' => null, 'gst_rate' => 18, 'taxable_amount' => 2400, 'line_total' => null, 'serials' => ['EAB1', ' EAB2 ', 'eab2', 'EAE3'], 'confidence' => 'high', 'note' => '']]]);
    eq($d['lines'][0]['serials'], "EAB1\nEAB2\nEAE3");
    ok(str_contains(BILL_EXTRACT_PROMPT, 'NOT separate product lines'));
});

test('a scanned battery finds its product: the number, inside a QR, a part of it, one that only looks the same; sold = with its bill', function () use ($bat, $bat2, $oil) {
    $names = fn(string $code) => serials_search($code, fn(string $or = '', array $p = []) => all("SELECT id, name, part_number FROM items WHERE (name LIKE ? OR part_number LIKE ? OR barcode = ?$or) ORDER BY id", ["%$code%", "%$code%", $code, ...$p]));
    [$r, $u] = $names('eae4447a406565');
    eq(array_column($r, 'id'), [$bat]); eq($u[$bat]['match'], 'exact'); eq(serials_unit_info($u[$bat])['serial'], 'EAE4447A406565');
    foreach (["S/N:EAE4447A406565;MFG:11/2026;PZTZ4L", "https://battery.example/v?sn=EAE4447A406565&m=9", "AMARON\r\nEAE4447A406565\r\n12V", '{"sn":"EAE4447A406565"}'] as $qr) {
        [$r, $u] = $names($qr); eq((int) ($r[0]['id'] ?? 0), $bat, $qr); eq($u[$bat]['match'], 'exact');
    }
    [$r] = $names('MODEL=VEN-0003;LOT=77812'); eq(array_column($r, 'id'), [$oil], 'the part number inside a QR');
    [$r, $u] = $names('A40656'); eq(array_column($r, 'id'), [$bat]); eq($u[$bat]['match'], 'part');
    [$r, $u] = $names('EAE4447A406599'); eq(array_column($r, 'id'), [$bat]); eq($u[$bat]['match'], 'similar'); eq(serials_unit_info($u[$bat])['text'], '');
    [$r, $u] = $names('ZZZ9999X000111'); eq($r, []); eq($u, []);
    [$r, $u] = $names('ENGINE'); eq(array_column($r, 'id'), [$oil]); eq($u, []);
    [$r, $u] = $names('100% _x1'); eq($r, []);
    $inv = insert('invoices', ['invoice_no' => 'T/1', 'invoice_date' => today(), 'customer_name' => 'RAVI', 'total' => 1]);
    serials_sold($bat, ['EAE4447A406566'], $inv, today());
    [$r, $u] = $names('EAE4447A406566'); eq($u[$bat]['status'], 'sold'); ok(str_starts_with(serials_unit_info($u[$bat])['text'], 'Sold on ' . date('d-m-Y')));
});

db()->exec('DROP DATABASE IF EXISTS vendhan_test_psn');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
