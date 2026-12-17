<?php
/**
 * Tests for photos on a sales bill (V051, includes/bill_files.php): add from a file and from the app (data URL),
 * resize, limit, delete, drop with the bill. Throwaway database `vendhan_test_bf`, dropped at the end.
 *
 *   php tests/bill_files.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_bf');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_bf');
$root->exec('CREATE DATABASE vendhan_test_bf CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_bf');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/bill_files.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function pic(int $w, int $h): string
{
    $t = tempnam(sys_get_temp_dir(), 'bft');
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 200)); imagepng($im, $t);
    return $t;
}
$inv = insert('invoices', ['invoice_no' => 'T/1', 'invoice_type' => 'gst', 'customer_name' => 'Walk-in', 'invoice_date' => date('Y-m-d'), 'total' => 5000]);
$tmps = [];

echo "Bill photos\n";
test('V051 is in the full schema', fn() => ok(bill_files_ready()));
test('a big PNG is kept as JPEG, longest side 2000 px; list has no image data', function () use ($inv, &$tmps) {
    $tmps[] = $t = pic(3000, 1500);
    $id = bill_file_add($inv, $t, 'warranty.png', 1);
    $l = bill_files($inv);
    eq(count($l), 1); eq((int) $l[0]['id'], $id); eq((int) $l[0]['width'], 2000); ok(!isset($l[0]['data']));
    $data = (string) scalar("SELECT data FROM invoice_files WHERE id = ?", [$id]);
    eq(getimagesizefromstring($data)['mime'], 'image/jpeg');
    eq(max(getimagesizefromstring(bill_file_jpeg_bytes($data, true))[0], getimagesizefromstring(bill_file_jpeg_bytes($data, true))[1]), 320, 'thumb');
});
test('from the app: data URL; a non-picture is refused', function () use ($inv, &$tmps) {
    $tmps[] = $t = pic(400, 300);
    bill_file_add_data($inv, 'data:image/png;base64,' . base64_encode((string) file_get_contents($t)), 1);
    eq(count(bill_files($inv)), 2);
    try { bill_file_add_data($inv, 'data:text/html;base64,' . base64_encode('<b>x</b>'), 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'did not arrive')); }
    try { bill_file_add_data($inv, 'data:image/png;base64,' . base64_encode('<?php echo 1;'), 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'photo'), $e->getMessage()); }
    eq(count(bill_files($inv)), 2, 'nothing saved');
});
test('a PDF is kept as it came; something else named PDF is refused', function () use ($inv) {
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $n = count(bill_files($inv));
    $id = bill_file_add_data($inv, 'data:application/pdf;base64,' . base64_encode("\n" . $pdf), 1, 'order.pdf');
    $f = array_column(bill_files($inv), null, 'id')[$id];
    eq([(int) $f['pdf'], $f['title']], [1, 'order.pdf']); eq((string) scalar("SELECT data FROM invoice_files WHERE id = ?", [$id]), $pdf);
    eq((int) bill_files($inv)[0]['pdf'], 0, 'a photo');
    try { bill_file_add_data($inv, 'data:application/pdf;base64,' . base64_encode('<script>x</script>'), 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Only photos'), $e->getMessage()); }
    eq(count(bill_files($inv)), $n + 1);
});
test('at most BILL_FILES_PER_BILL photos', function () use ($inv, &$tmps) {
    $tmps[] = $t = pic(50, 50);
    for ($i = count(bill_files($inv)); $i < BILL_FILES_PER_BILL; $i++) bill_file_add($inv, $t, 'p.jpg', 1);
    try { bill_file_add($inv, $t, 'p.jpg', 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'At most')); }
});
test('delete only within its own bill; cancelling the bill drops its photos', function () use ($inv) {
    $other = insert('invoices', ['invoice_no' => 'T/2', 'invoice_type' => 'gst', 'customer_name' => 'Walk-in', 'invoice_date' => date('Y-m-d'), 'total' => 1]);
    $first = (int) bill_files($inv)[0]['id'];
    ok(!bill_file_delete($other, $first), 'other bill cannot delete it');
    ok(bill_file_delete($inv, $first));
    eq(count(bill_files($inv)), BILL_FILES_PER_BILL - 1);
    bill_files_drop($inv);
    eq(bill_files($inv), []);
});

foreach ($tmps as $t) @unlink($t);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_bf');
echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
