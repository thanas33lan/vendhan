<?php
/**
 * Tests for the supplier GSTIN search (includes/gstin_lookup.php) and the supplier legal name (V065).
 * Throwaway database `vendhan_test_gstin`, re-created each run and dropped at the end.   php tests/supplier_gstin.php
 * No call to Cashfree: the lookup is tested with no keys (not set up) and with the address / validity helpers.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_gstin');
foreach (['CASHFREE_CLIENT_ID', 'CASHFREE_CLIENT_SECRET', 'CASHFREE_PUBLIC_KEY'] as $k) define($k, '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_gstin');
$root->exec('CREATE DATABASE vendhan_test_gstin CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_gstin');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/party.php';
require_once __DIR__ . '/../includes/gstin_lookup.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }

test('GSTIN check character', function () {
    ok(gstin_valid('29AAICP2912R1ZR')); ok(gstin_valid('27aapfu0939f1zv'), 'lower case is fine');
    ok(!gstin_valid('27AAPFU0939F1ZW'), 'wrong check character'); ok(!gstin_valid('12345')); ok(!gstin_valid('00AAPFU0939F1ZV'));
});
test('address from the split parts, district not repeated', function () {
    eq(gstin_address(['principal_place_split_address' => ['flat_number' => 'No 12', 'building_name' => 'Ram Complex', 'street' => 'Big Bazaar St',
        'location' => 'Town Hall', 'city' => 'Coimbatore', 'district' => 'Coimbatore', 'state' => 'Tamil Nadu', 'pincode' => '641001', 'latitude' => '11.0']]),
        'No 12, Ram Complex, Big Bazaar St, Town Hall, Coimbatore, Tamil Nadu - 641001');
});
test('address falls back to the one-line address', function () {
    eq(gstin_address(['principal_place_split_address' => ['state' => ''], 'principal_place_address' => " 5 ,  Main  Rd , Salem 636001 "]), '5, Main Rd, Salem 636001');
});
test('lookup without keys: says not set up, no call', function () {
    $r = gstin_lookup('29AAICP2912R1ZR'); ok(!$r['ok']); ok(!empty($r['setup'])); ok(!gstin_lookup_ready());
});
test('lookup of a bad GSTIN: says so before anything else', function () {
    $r = gstin_lookup('29AAICP2912R1ZX'); ok(!$r['ok']); ok(str_contains($r['error'], 'not a valid GSTIN'), $r['error']);
});
test('suppliers have a legal name column (V065 in schema.sql)', fn() => ok(supplier_legal_ready()));
test('supplier made a customer: the customer gets the supplier\'s legal name', function () {
    $sid = insert('suppliers', ['name' => 'Sri Murugan Auto', 'legal_name' => 'MURUGAN ENTERPRISES PRIVATE LIMITED', 'gstin' => '33AAICP2912R1ZQ', 'state_code' => '33']);
    $c = one("SELECT * FROM customers WHERE id = ?", [party_make_customer($sid)]);
    eq($c['name'], 'Sri Murugan Auto'); eq($c['legal_name'], 'MURUGAN ENTERPRISES PRIVATE LIMITED');
});
test('supplier with no legal name: the customer\'s legal name is the trade name', function () {
    $sid = insert('suppliers', ['name' => 'Kumar Spares', 'gstin' => '33AAAAA0000A1Z5', 'state_code' => '33']);
    eq(one("SELECT legal_name FROM customers WHERE id = ?", [party_make_customer($sid)])['legal_name'], 'Kumar Spares');
});

if (!getenv('KEEP_DB')) (new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS))->exec('DROP DATABASE IF EXISTS vendhan_test_gstin');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
