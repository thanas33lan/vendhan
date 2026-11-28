<?php
/**
 * Tests for group quotations (includes/group_quote.php): the "Sep 26 Order – TS and Anbu" sheet rebuilt and checked
 * against its own totals (TS 20 boxes ₹82,874 · Anbu 10 boxes ₹38,211, prices with GST).
 * Throwaway database `vendhan_test_gq`.   php tests/group_quote.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_gq');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_gq');
$root->exec('CREATE DATABASE vendhan_test_gq CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_gq');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/group_quote.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }

// the sheet: product, nett qty, price per pack (with GST), packs per box, TS boxes, Anbu boxes
$SHEET = [
    ['4T SM', '350ml', 88.5, 40, 1, 0], ['4T SM', '500ml', 120.36, 40, 1, 0], ['4T SM', '900ml', 212.4, 20, 1, 1], ['4T SM', '1L', 234.8, 20, 1, 0],
    ['4T SL', '900ml', 202.95, 20, 1, 1], ['4T SL', '1L', 224.2, 20, 1, 2], ['3DX', '500ml', 122.725, 40, 1, 0], ['3DX', '1L', 233.65, 20, 1, 0],
    ['3DX', '3L', 690.3, 6, 1, 0], ['3DX', '5L', 1132.75, 4, 1, 0], ['3DX', '7.5L', 1711.0, 2, 1, 0], ['RICH', '3L', 745.8, 6, 0, 1],
    ['RICH', '5L', 1237.75, 4, 0, 1], ['RICH', '7.5L', 1860.9, 2, 0, 1], ['COOLANT', '1L', 80.25, 20, 0, 2], ['PUMPSET OIL', '500ml', 114.45, 40, 1, 1],
    ['PUMPSET OIL', '1L', 226.55, 20, 1, 0], ['PUMPSET OIL', '3.5L', 767.00, 6, 1, 0], ['PUMPSET OIL', '5L', 1073.80, 4, 1, 0], ['PUMPSET OIL', '20L', 4153.60, 1, 1, 0],
    ['BREAK OIL (DOT 3)', '100ml', 31.86, 72, 1, 0], ['BREAK OIL (DOT 3)', '250ml', 55.46, 50, 1, 0], ['BREAK OIL (DOT 3)', '500ml', 109.74, 40, 1, 0], ['CHAIN LUBE', '500ml', 155.75, 24, 1, 0],
];
$ts = insert('customers', ['name' => 'TS Agencies']);
$lines = array_map(fn($r) => ['product' => $r[0], 'pack_size' => $r[1], 'unit' => 'Box', 'per_unit' => $r[3], 'rate' => $r[2] / 1.18, 'gst_rate' => 18,
                              'qty' => ['a' => $r[4], 'b' => $r[5]]], $SHEET);
$id = 0;

test('database is ready (V027)', fn() => ok(gq_ready()));
test('save: customers as columns, products as rows, quantities per customer', function () use (&$id, $lines, $ts) {
    $id = gq_save(null, ['title' => '', 'order_month' => '2026-09', 'parties' => ['a' => ['name' => 'TS', 'customer_id' => $ts], 'b' => ['name' => 'Anbu'], 'c' => ['name' => '  ']],
                         'lines' => array_merge($lines, [['product' => '', 'rate' => 5]])], 1);
    $G = gq_load($id);
    eq($G['gq']['title'], 'Sep 26 Order', 'title from the month'); eq($G['gq']['order_month'], '2026-09-01'); eq($G['gq']['quote_no'], 'GQ/26-27/SEP001', 'financial year + month number');
    eq(array_column($G['parties'], 'name'), ['TS', 'Anbu'], 'empty column dropped'); eq((int) $G['parties'][0]['customer_id'], $ts);
    eq(count($G['lines']), 24, 'empty row dropped');
});
test('totals match the sheet: TS 20 boxes ₹82,874 · Anbu 10 boxes ₹38,211 · 30 boxes (with GST)', function () use (&$id) {
    $G = gq_load($id); $T = $G['totals']; [$a, $b] = array_column($G['parties'], 'id');
    eq($T['units'][$a], 20.0); eq($T['units'][$b], 10.0); eq($T['all_units'], 30.0);
    // the sheet's own rows add up to 82,873 / 38,211 (it totals its unrounded cells): allow ₹1 of rounding on the totals
    ok(abs(round($T['amount_in'][$a]) - 82874) <= 1, 'TS ' . $T['amount_in'][$a]); ok(abs(round($T['amount_in'][$b]) - 38211) <= 1, 'Anbu ' . $T['amount_in'][$b]);
    // every row amount exactly as on the sheet
    $want = [3540, 4814, 4248, 4696, 4059, 4484, 4909, 4673, 4142, 4531, 3422, 0, 0, 0, 0, 4578, 4531, 4602, 4295, 4154, 2294, 2773, 4390, 3738];
    eq(array_map(fn($l) => (int) round($l['by_party'][$a]['in']), $G['lines']), $want, 'TS rows');
    $l = $G['lines'][5];   // 4T SL 1L: Anbu 2 boxes
    eq($l['units'], 3.0); eq(gq_rs($l['by_party'][$b]['in']), '8,968'); eq(gq_unit_label($l['unit'], $l['units']), 'Boxes');
    eq(gq_rs($T['amount_ex'][$a]), gq_rs($T['amount_in'][$a] / 1.18), 'without GST');
});
test('Indian grouping for amounts', function () { eq(gq_rs(123456.6), '1,23,457'); eq(gq_rs(999), '999'); eq(gq_rs(1000), '1,000'); });
test('edit: rename a column, change quantities, add a customer', function () use (&$id, $lines) {
    $G = gq_load($id);
    $keys = array_map(fn($p) => 'p' . $p['id'], $G['parties']);
    $ls = $lines; $ls[0]['qty'] = [$keys[0] => 3, $keys[1] => 0, 'n1' => 2]; foreach ($ls as $i => &$l) if ($i) $l['qty'] = [$keys[0] => $l['qty']['a'], $keys[1] => $l['qty']['b']]; unset($l);
    gq_save($id, ['title' => 'Sep 26 Order', 'order_month' => '2026-09', 'parties' => [$keys[0] => ['name' => 'TS'], $keys[1] => ['name' => 'Anbu'], 'n1' => ['name' => 'Ravi']], 'lines' => $ls], 1);
    $G = gq_load($id); eq(array_column($G['parties'], 'name'), ['TS', 'Anbu', 'Ravi']);
    [$a, , $c] = array_column($G['parties'], 'id'); eq($G['totals']['units'][$a], 22.0); eq($G['totals']['units'][$c], 2.0); eq(count($G['lines']), 24);
    eq((int) scalar("SELECT COUNT(*) FROM group_quote_lines WHERE gq_id = ?", [$id]), 24, 'old rows replaced');
});
test('numbers count per order month', function () {
    $mk = fn($m) => gq_load(gq_save(null, ['order_month' => $m, 'parties' => [['name' => 'A']], 'lines' => [['product' => 'X', 'rate' => 1]]], 1))['gq']['quote_no'];
    eq($mk('2026-09'), 'GQ/26-27/SEP002'); eq($mk('2026-10'), 'GQ/26-27/OCT001'); eq($mk('2026-09'), 'GQ/26-27/SEP003'); eq($mk('2026-10'), 'GQ/26-27/OCT002');
    eq($mk('2027-03'), 'GQ/26-27/MAR001', 'March is still the old year'); eq($mk('2027-04'), 'GQ/27-28/APR001', 'April starts the new year');
});
test('needs a customer and a product', function () {
    foreach ([['parties' => [], 'lines' => [['product' => 'X']]], ['parties' => [['name' => 'A']], 'lines' => []]] as $d) {
        try { gq_save(null, $d, 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(true); }
    }
});
test('PDF with GST and without GST', function () use (&$id) {
    $G = gq_load($id);
    foreach ([true, false] as $g) {
        $pdf = gq_pdf_bytes($G, $g); ok(str_starts_with($pdf, '%PDF'));
        file_put_contents(sys_get_temp_dir() . '/gq_test_' . ($g ? 'in' : 'ex') . '.pdf', $pdf);
        ok(str_ends_with(gq_pdf_name($G, $g), $g ? '_with_gst.pdf' : '_without_gst.pdf'), gq_pdf_name($G, $g));
    }
});
test('delete removes everything', function () use (&$id) {
    $lineIds = array_column(all("SELECT id FROM group_quote_lines WHERE gq_id = ?", [$id]), 'id');
    gq_delete($id); eq(gq_load($id), null);
    eq((int) scalar("SELECT COUNT(*) FROM group_quote_lines WHERE gq_id = ?", [$id]), 0); eq((int) scalar("SELECT COUNT(*) FROM group_quote_parties WHERE gq_id = ?", [$id]), 0);
    eq((int) scalar("SELECT COUNT(*) FROM group_quote_qty WHERE line_id IN (" . implode(',', array_map('intval', $lineIds)) . ")"), 0);
    ok((int) scalar("SELECT COUNT(*) FROM group_quotes") > 0, 'other group quotations untouched');
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
