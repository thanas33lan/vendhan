<?php
/**
 * App 1.33 (Part C): a sales bill from a photo, and an expense from a receipt photo — the server side, without the AI
 * (a fake answer stands in for it). Throwaway database `vendhan_test_photo`, dropped at the end.
 *
 *   php tests/photo_sale.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_photo');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_photo');
$root->exec('CREATE DATABASE vendhan_test_photo CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_photo');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/party_scope.php';
require_once __DIR__ . '/../includes/photo_read.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }

$oil  = insert('items', ['part_number' => 'VEN-0001', 'mfr_part_no' => 'OF-1001', 'name' => 'OIL FILTER SPLENDOR', 'brand' => 'HERO', 'gst_rate' => 18, 'stock_qty' => 5, 'sale_price' => 120]);
$cab  = insert('items', ['part_number' => 'VEN-0002', 'name' => 'CLUTCH CABLE SPLENDOR', 'brand' => 'HERO', 'gst_rate' => 18, 'stock_qty' => 3, 'sale_price' => 95]);
$cab2 = insert('items', ['part_number' => 'VEN-0003', 'name' => 'CLUTCH CABLE PULSAR', 'brand' => 'BAJAJ', 'gst_rate' => 18, 'stock_qty' => 0, 'sale_price' => 110]);
$cas  = insert('items', ['part_number' => 'VEN-0004', 'name' => 'CASTROL ACTIV 4T 20W40 1L', 'brand' => 'CASTROL', 'gst_rate' => 18, 'stock_qty' => 12, 'sale_price' => 420]);
$ravi = insert('customers', ['name' => 'RAVI MOTORS', 'phone' => '98765 43210', 'customer_type' => 'retail', 'state_code' => '33']);
insert('customers', ['name' => 'RAVI AUTO WORKS', 'phone' => '9000000001', 'customer_type' => 'retail', 'state_code' => '33']);

$fake = fn(array $answer) => fn(string $jpeg) => $answer;

test('the AI answer is tidied: capitals, totals dropped, qty 1 when missing, silly numbers dropped', function () use ($fake) {
    $r = sale_read('x', $fake(['readable' => true, 'customer_name' => ' ravi  motors ', 'customer_phone' => '+91 98765 43210', 'problem' => '', 'lines' => [
        ['name' => 'oil filter splendor', 'part_no' => '', 'qty' => 2, 'rate' => null],
        ['name' => 'clutch cable', 'part_no' => '', 'qty' => null, 'rate' => 95],
        ['name' => 'Total', 'part_no' => '', 'qty' => null, 'rate' => 430],
        ['name' => 'brake shoe', 'part_no' => '', 'qty' => -3, 'rate' => -5],
    ]]));
    ok($r['readable']); eq(count($r['lines']), 3);
    eq($r['lines'][0]['name'], 'OIL FILTER SPLENDOR'); eq($r['lines'][1]['qty'], 1); eq($r['lines'][1]['rate'], 95);
    eq($r['lines'][2]['qty'], 1); eq($r['lines'][2]['rate'], null);
    eq($r['customer_name'], 'ravi motors'); eq($r['customer_phone'], '9876543210');
});
test('nothing readable → not readable', function () use ($fake) {
    ok(!sale_read('x', $fake(['readable' => true, 'customer_name' => '', 'customer_phone' => '', 'problem' => '', 'lines' => []]))['readable']);
});
test('sure matches go on the bill; unsure lines come back with likely products; unknown ones with none', function () use ($fake, $oil, $cab, $cab2, $cas) {
    $r = sale_read('x', $fake(['readable' => true, 'customer_name' => '', 'customer_phone' => '', 'problem' => '', 'lines' => [
        ['name' => 'OIL FILTER', 'part_no' => 'OF-1001', 'qty' => 2, 'rate' => null],     // maker's part no.
        ['name' => 'CASTROL ACTIV 4T 20W40 1L', 'part_no' => '', 'qty' => 3, 'rate' => 400], // brand + name + pack size
        ['name' => 'CLUTCH CABLE', 'part_no' => '', 'qty' => 1, 'rate' => null],             // two of them → ask
        ['name' => 'HELMET LOCK', 'part_no' => '', 'qty' => 1, 'rate' => null],              // not in the list
    ]]));
    $m = sale_read_match($r);
    eq(array_column($m['lines'], 'id'), [$oil, $cas]);
    eq($m['lines'][0]['qty'], 2); eq($m['lines'][1]['rate'], 400);
    eq(count($m['pending']), 2);
    $ids = array_column($m['pending'][0]['cands'], 'id'); sort($ids);
    eq($ids, [$cab, $cab2], 'both clutch cables offered');
    eq($m['pending'][1]['cands'], [], 'nothing like a helmet lock');
    eq($m['pending'][1]['q'], 'HELMET LOCK');
});
test('customer: by phone, by nearly the same name, and not when unclear', function () use ($ravi) {
    eq(sale_read_customer(['customer_phone' => '9876543210', 'customer_name' => ''])['id'] ?? null, $ravi);
    eq(sale_read_customer(['customer_phone' => '', 'customer_name' => 'Ravi Motors'])['id'] ?? null, $ravi);
    eq(sale_read_customer(['customer_phone' => '', 'customer_name' => 'Ravi']), null, 'two Ravis: do not guess');
    eq(sale_read_customer(['customer_phone' => '', 'customer_name' => '']), null);
});
test('expense: amount, date, mode, the shop\'s own category spelling; future / bad dates dropped', function () use ($fake) {
    $r = expense_read('x', ['Fuel', 'Tea / snacks'], $fake(['readable' => true, 'amount' => 1850.5, 'date' => '2026-12-01', 'paid_to' => 'Indian Oil  Bunk', 'mode' => 'UPI',
        'category' => 'fuel', 'note' => 'Diesel 20 L', 'problem' => '']));
    ok($r['readable']); eq($r['amount'], 1850.5); eq($r['date'], '2026-12-01'); eq($r['category'], 'Fuel'); eq($r['mode'], 'UPI'); eq($r['paid_to'], 'Indian Oil Bunk');
    $r = expense_read('x', [], $fake(['readable' => true, 'amount' => 50, 'date' => date('Y-m-d', strtotime('+5 days')), 'paid_to' => '', 'mode' => 'Cheque', 'category' => 'Tea', 'note' => '', 'problem' => '']));
    eq($r['date'], ''); eq($r['mode'], '');
    $r = expense_read('x', [], $fake(['readable' => true, 'amount' => null, 'date' => '', 'paid_to' => '', 'mode' => '', 'category' => '', 'note' => '', 'problem' => 'blurred']));
    ok(!$r['readable']); eq($r['problem'], 'blurred');
});
test('the answer formats are valid for structured output (every property required, no extras)', function () {
    foreach ([sale_read_schema(), expense_read_schema(['Fuel'])] as $s) {
        eq(array_keys($s['properties']), $s['required']); eq($s['additionalProperties'], false);
    }
    $li = sale_read_schema()['properties']['lines']['items']; eq(array_keys($li['properties']), $li['required']);
});

db()->exec('DROP DATABASE IF EXISTS vendhan_test_photo');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
