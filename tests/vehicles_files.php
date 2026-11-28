<?php
/**
 * Tests for many vehicles per customer (includes/vehicles.php) and photos of old records behind an opening balance
 * (includes/party_files.php). Throwaway database `vendhan_test_vf`.   php tests/vehicles_files.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_vf');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_vf');
$root->exec('CREATE DATABASE vendhan_test_vf CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_vf');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/vehicles.php';
require_once __DIR__ . '/../includes/party_files.php';
require_once __DIR__ . '/../includes/migrate.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }

echo "Vehicles\n";
test('V026 copies each customer\'s existing vehicle into the list', function () {
    $old = insert('customers', ['name' => 'Old Customer', 'vehicle_no' => ' tn45 ab 1 ', 'vehicle_model' => 'Splendor']);
    q("DELETE FROM customer_vehicles");
    foreach (sql_statements((string) file_get_contents(APP_ROOT . '/config/migrations/V026__vehicles_and_opening_photos.sql')) as $st) db()->exec($st);
    eq(customer_vehicles($old), [['vehicle_no' => 'TN45 AB 1', 'model' => 'Splendor']]);
});
$school = insert('customers', ['name' => 'St. Joseph School']);
test('form rows: cleaned, upper case, blanks and repeats dropped', function () {
    eq(vehicles_from_post(['tn 45  bus 1', '', 'TN 45 BUS 1', 'tn45 bus 2'], ['Tata', 'x', 'dup', '']),
       [['vehicle_no' => 'TN 45 BUS 1', 'model' => 'Tata'], ['vehicle_no' => 'TN45 BUS 2', 'model' => null]]);
});
test('save 5 buses: list in order, first one also on the customer row', function () use ($school) {
    $buses = vehicles_from_post(['TN45 B 1', 'TN45 B 2', 'TN45 B 3', 'TN45 B 4', 'TN45 B 5'], ['Eicher', '', '', '', '']);
    save_customer_vehicles($school, $buses);
    eq(array_column(customer_vehicles($school), 'vehicle_no'), ['TN45 B 1', 'TN45 B 2', 'TN45 B 3', 'TN45 B 4', 'TN45 B 5']);
    $c = one("SELECT vehicle_no, vehicle_model FROM customers WHERE id = ?", [$school]); eq($c['vehicle_no'], 'TN45 B 1'); eq($c['vehicle_model'], 'Eicher');
});
test('remove two (−) and add one (+)', function () use ($school) {
    save_customer_vehicles($school, vehicles_from_post(['TN45 B 2', 'TN45 B 4', 'TN45 B 6'], []));
    eq(array_column(customer_vehicles($school), 'vehicle_no'), ['TN45 B 2', 'TN45 B 4', 'TN45 B 6']);
    eq(scalar("SELECT vehicle_no FROM customers WHERE id = ?", [$school]), 'TN45 B 2', 'main vehicle follows the first row');
    add_customer_vehicle($school, 'tn45 b 6'); eq(count(customer_vehicles($school)), 3, 'already there');
    add_customer_vehicle($school, 'TN45 B 7'); eq(count(customer_vehicles($school)), 4);
});
test('remove all: customer has no vehicle', function () {
    $c = insert('customers', ['name' => 'Tmp', 'vehicle_no' => 'X1']);
    save_customer_vehicles($c, []); eq(customer_vehicles($c), []); eq(scalar("SELECT vehicle_no FROM customers WHERE id = ?", [$c]), null);
});
test('search finds the school by any bus number', function () use ($school) {
    $ids = array_column(all("SELECT c.id FROM customers c WHERE c.vehicle_no LIKE ?" . vehicle_search_sql('c'), ['%B 4%', '%B 4%']), 'id');
    eq($ids, [$school]);
    eq(customer_vehicles_map([$school])[$school], ['TN45 B 2', 'TN45 B 4', 'TN45 B 6', 'TN45 B 7']);
});

echo "Photos of old records\n";
$tmpImg = function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 200, 220, 255));
    $f = tempnam(sys_get_temp_dir(), 'pf'); imagepng($im, $f); return $f;
};
test('a big photo becomes a JPEG of at most 2000 px', function () use ($tmpImg) {
    $j = party_file_jpeg($tmpImg(4000, 3000));
    eq([$j['width'], $j['height']], [2000, 1500]); ok(str_starts_with($j['data'], "\xFF\xD8"), 'jpeg');
    $s = party_file_jpeg($tmpImg(800, 600)); eq([$s['width'], $s['height']], [800, 600], 'small photo keeps its size');
});
test('a non-photo is refused', function () {
    $f = tempnam(sys_get_temp_dir(), 'pf'); file_put_contents($f, '%PDF-1.4 not an image');
    try { party_file_jpeg($f); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Only photos'), $e->getMessage()); }
});
test('photos belong to their party; remove only touches that party', function () use ($tmpImg, $school) {
    $sup = insert('suppliers', ['name' => 'Old Supplier', 'opening_balance' => 5000]);
    $j = party_file_jpeg($tmpImg(600, 400));
    $mk = fn($t, $id) => insert('party_files', ['party_type' => $t, 'party_id' => $id, 'title' => 'page.jpg', 'bytes' => strlen($j['data']), 'data' => $j['data'], 'width' => 600, 'height' => 400]);
    $a = $mk('customer', $school); $b = $mk('customer', $school); $x = $mk('supplier', $sup);
    eq(array_column(party_files('customer', $school), 'id'), [$a, $b]); eq(count(party_files('supplier', $sup)), 1);
    eq(party_files_delete('customer', $school, [$a, $x]), 1, 'the supplier photo is not this customer\'s');
    eq(array_column(party_files('customer', $school), 'id'), [$b]); eq(count(party_files('supplier', $sup)), 1);
    ok(str_contains(party_files_thumbs_html(party_files('customer', $school), true), 'remove_file[]'));
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
