<?php
/**
 * Tests for "fill a form from a photo" (includes/photo_read.php): answer formats, cleaning of what the AI read
 * (phones, GSTIN, our own GSTIN dropped, MRP / GST checked). No AI calls: a fake reader stands in.
 * Throwaway database `vendhan_test_pr`, dropped at the end.   php tests/photo_read.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_pr');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_pr');
$root->exec('CREATE DATABASE vendhan_test_pr CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_pr');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/photo_read.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a !== $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
save_setting('company_gstin', '33AAAAA0000A1Z5');

echo "Photo → form\n";
test('answer formats: every field required, at most 16 nullable (API limit)', function () {
    foreach (PHOTO_READ_KINDS as $k) {
        $s = photo_read_schema($k);
        eq(array_keys($s['properties']), $s['required'], $k);
        ok(count(array_filter($s['properties'], fn($p) => is_array($p['type']))) <= 16, $k);
        ok(photo_read_prompt($k) !== '', $k);
    }
    ok(str_contains(photo_read_prompt('supplier'), '33AAAAA0000A1Z5'), 'own GSTIN named');
});
test('supplier from a bill: M/s dropped, +91 and spaces out, PIN joined, state from GSTIN', function () {
    $r = photo_read('supplier', 'x', fn() => ['readable' => true, 'name' => 'M/s. Sathya  Metals', 'owner' => '', 'phone' => '+91 98765 43210',
        'phone2' => '0422-2345678', 'email' => 'SATHYA@Example.com', 'gstin' => '33 abcde1234f1z5', 'address' => '12, Main Road, Coimbatore', 'pincode' => '641001', 'problem' => '']);
    eq($r['name'], 'SATHYA METALS'); eq($r['phone'], '9876543210'); eq($r['phone2'], '4222345678'); eq($r['email'], 'sathya@example.com');
    eq($r['gstin'], '33ABCDE1234F1Z5'); eq($r['state_code'], '33'); eq($r['address'], '12, Main Road, Coimbatore - 641001');
});
test('our own GSTIN and a broken GSTIN are never given; bad email dropped', function () {
    $r = photo_read('customer', 'x', fn() => ['readable' => true, 'name' => 'Ravi Motors', 'owner' => 'Ravi', 'phone' => '12', 'phone2' => '', 'email' => 'no',
        'gstin' => '33AAAAA0000A1Z5', 'address' => '', 'pincode' => '', 'problem' => '']);
    eq($r['gstin'], ''); eq($r['phone'], ''); eq($r['email'], ''); eq($r['state_code'], '');
    eq(photo_read('customer', 'x', fn() => ['readable' => true, 'name' => 'X', 'gstin' => '33ABC'])['gstin'], '');
});
test('product: capitals, MRP / GST checked, barcode and HSN digits only', function () {
    $r = photo_read('product', 'x', fn() => ['readable' => true, 'name' => 'Amaron battery 35Ah', 'brand' => 'amaron', 'category' => 'battery', 'part_no' => 'AAM-FL-0BH',
        'barcode' => '8 901234 567890', 'mrp' => 4599.5, 'unit' => 'Nos', 'hsn' => '8507.10', 'gst' => 28, 'problem' => '']);
    eq($r['name'], 'AMARON BATTERY 35AH'); eq($r['brand'], 'AMARON'); eq($r['barcode'], '8901234567890'); eq($r['mrp'], 4599.5); eq($r['gst'], 28.0); eq($r['hsn'], '850710');
    $r = photo_read('product', 'x', fn() => ['readable' => true, 'name' => 'X', 'mrp' => -5, 'gst' => 17]);
    eq($r['mrp'], null); eq($r['gst'], null);
});
test('unreadable photo and unknown kind', function () {
    $r = photo_read('product', 'x', fn() => ['readable' => false, 'name' => '', 'problem' => 'Too dark']);
    ok(!$r['readable']); eq($r['problem'], 'Too dark');
    try { photo_read('vehicle', 'x', fn() => []); throw new Exception('no error'); } catch (BillExtractError $e) { ok(true); }
});
test('editions: Enterprise / Premium only (AI key needed too)', function () {
    ok(in_array('purchases.scan', EDITION_DENY['professional'] ?? [], true), 'professional denied');
    ok(!in_array('purchases.scan', EDITION_DENY['enterprise'] ?? [], true), 'enterprise allowed');
    ok(str_contains(json_encode(EDITION_POINTS['enterprise']), 'from a photo'), 'listed');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_pr');
echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
