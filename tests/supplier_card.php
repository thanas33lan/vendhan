<?php
/**
 * Tests for the supplier panel on the purchase pages (includes/supplier_card.php): details, CGST+SGST / IGST,
 * the same bill number entered before, quick add / edit (GSTIN checks, other fields left alone).
 * Throwaway database `vendhan_test_supcard`, re-created each run and dropped at the end.   php tests/supplier_card.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_supcard');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_supcard');
$root->exec('CREATE DATABASE vendhan_test_supcard CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_supcard');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/gstin_lookup.php';
require_once __DIR__ . '/../includes/supplier_card.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function set_setting(string $k, string $v): void { save_setting($k, $v); }

set_setting('company_gstin', '33AAICP2912R1Z2');
set_setting('company_state_code', '33');

test('quick add: GSTIN cleaned, state from the GSTIN, legal name kept', function () {
    [$id, $err] = supplier_quick_save(['name' => 'Kumar Spares', 'legal_name' => 'KUMAR TRADERS PVT LTD', 'gstin' => '29 aaicp2912r1zr', 'address' => 'Bengaluru', 'phone' => '9840012345']);
    eq($err, null); ok($id > 0);
    $s = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
    eq($s['gstin'], '29AAICP2912R1ZR'); eq($s['state_code'], '29'); eq($s['legal_name'], 'KUMAR TRADERS PVT LTD'); eq((float) $s['opening_balance'], 0);
});
test('details: other state → IGST, state name, nothing due', function () {
    $id = (int) scalar("SELECT id FROM suppliers WHERE name = 'Kumar Spares'");
    $i = supplier_card_info($id);
    eq($i['tax'], 'inter'); eq($i['state'], 'Karnataka'); eq($i['balance'], 0); eq($i['purchases'], 0); eq($i['last'], null); ok($i['gstin_ok']);
});
test('same state → CGST + SGST; no GSTIN → no tax badge', function () {
    [$a] = supplier_quick_save(['name' => 'Local One', 'gstin' => '33AAAAA0000A1Z9']);
    eq(supplier_card_info($a)['tax'], 'intra');
    [$b] = supplier_quick_save(['name' => 'Cash Seller']);
    eq(supplier_card_info($b)['tax'], ''); eq(supplier_card_info($b)['gstin'], '');
});
test('refused: no name, own GSTIN, short GSTIN, GSTIN of another supplier', function () {
    ok(supplier_quick_save(['name' => ' '])[1]);
    ok(str_contains(supplier_quick_save(['name' => 'X', 'gstin' => '33AAICP2912R1Z2'])[1], 'own'));
    ok(supplier_quick_save(['name' => 'X', 'gstin' => '29AAICP'])[1]);
    ok(str_contains(supplier_quick_save(['name' => 'X', 'gstin' => '29AAICP2912R1ZR'])[1], 'Kumar Spares'));
});
test('edit: details change, opening balance stays, own GSTIN is not a duplicate of itself', function () {
    $id = (int) scalar("SELECT id FROM suppliers WHERE name = 'Kumar Spares'");
    q("UPDATE suppliers SET opening_balance = 500 WHERE id = ?", [$id]);
    [$r, $err] = supplier_quick_save(['name' => 'Kumar Auto Spares', 'gstin' => '29AAICP2912R1ZR', 'address' => 'New address', 'state_code' => ''], $id);
    eq($err, null); eq($r, $id);
    $s = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
    eq($s['name'], 'Kumar Auto Spares'); eq($s['address'], 'New address'); eq((float) $s['opening_balance'], 500); eq($s['state_code'], '29');
    eq(supplier_card_info($id)['balance'], 500);
});
test('last purchase and the same bill number', function () {
    $id = (int) scalar("SELECT id FROM suppliers WHERE name = 'Kumar Auto Spares'");
    q("INSERT INTO purchases (supplier_id, bill_no, bill_date, total) VALUES (?, 'INV 101', '2026-12-01', 1180), (?, 'INV-102', '2026-12-05', 236)", [$id, $id]);
    $i = supplier_card_info($id);
    eq($i['purchases'], 2); eq($i['last']['bill_no'], 'INV-102'); eq($i['balance'], 500 + 1180 + 236);
    eq(count(supplier_card_same_bill($id, 'inv101')), 1, 'spaces / case ignored');
    eq(count(supplier_card_same_bill($id, 'INV-999')), 0);
    eq(count(supplier_card_same_bill($id, '')), 0);
});

if (!getenv('KEEP_DB')) (new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS))->exec('DROP DATABASE IF EXISTS vendhan_test_supcard');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
