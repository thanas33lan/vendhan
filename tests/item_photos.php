<?php
/**
 * Product photos (includes/item_photos.php): add from a file and from the app's data URL, limit, main photo, delete,
 * drop with the product, other products protected. Throwaway database `vendhan_test_ip`, dropped at the end.
 *   php tests/item_photos.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_ip');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_ip');
$root->exec('CREATE DATABASE vendhan_test_ip CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_ip');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';   // csrf_field() for the card
require_once __DIR__ . '/../includes/item_photos.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
$tmps = [];
function pic(int $w, int $h): string
{
    global $tmps;
    $t = $tmps[] = tempnam(sys_get_temp_dir(), 'ipt');
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 200, 60, 30)); imagepng($im, $t);
    return $t;
}
$a = insert('items', ['part_number' => 'T1', 'name' => 'BATTERY 35AH', 'stock_qty' => 0]);
$b = insert('items', ['part_number' => 'T2', 'name' => 'WIPER BLADE', 'stock_qty' => 0]);
$files = [];

echo "Product photos\n";
test('ready (table from schema)', fn() => ok(item_photos_ready()));
test('add a file: resized to webp', function () use ($a, &$files) {
    eq(item_photo_add($a, pic(3000, 1500)), null);
    $p = item_photos($a)[0];
    $files[] = $p['file'];
    ok(str_ends_with($p['file'], '.webp') && str_starts_with($p['file'], item_photo_dir() . '/'), 'path');
    [$w, $h] = getimagesize(APP_ROOT . '/' . $p['file']);
    eq([$w, $h], [1200, 600]);
    ok(item_photo_url($p['file']) !== '', 'url');
    $t = APP_ROOT . '/' . item_thumb_rel($p['file']);
    ok(is_file($t), 'thumbnail made');
    eq(getimagesize($t)[0], ITEM_THUMB_PX, 'thumbnail width');
    ok(str_contains(item_thumb_url($p['file']), '.t.webp'), 'thumb url');
});
test('main photo per product; pack sizes use their first size', function () use ($a, $b) {
    $c = insert('items', ['part_number' => 'T3', 'name' => 'BATTERY 35AH 2', 'group_id' => $a, 'stock_qty' => 0]);
    $m = item_main_photos([['id' => $a, 'group_id' => null], ['id' => $b, 'group_id' => null], ['id' => $c, 'group_id' => $a]]);
    eq(array_keys($m), [$a, $c]);
    eq($m[$c], item_photos($a)[0]['file']);
    eq(item_main_photos([]), []);
});
test('add from the app (data URL), bad data refused', function () use ($a) {
    $data = 'data:image/png;base64,' . base64_encode(file_get_contents(pic(400, 400)));
    eq(item_photo_add_data($a, $data), null);
    ok(item_photo_add_data($a, 'data:text/plain;base64,aGk=') !== null);
    eq(count(item_photos($a)), 2);
});
test('not a picture is refused', function () use ($a) {
    global $tmps; $t = $tmps[] = tempnam(sys_get_temp_dir(), 'ipt'); file_put_contents($t, 'hello');
    ok(item_photo_add($a, $t) !== null);
});
test('download: JPG with white behind, ZIP with one name per photo', function () use ($a) {
    $p = item_photos($a); $j = item_photo_jpg($p[0]['file']); eq(getimagesizefromstring($j)['mime'], 'image/jpeg');
    eq(item_photo_jpg('assets/../config/config.php'), null); eq(item_photo_name('A/B: "C"', 2), 'A-B- -C (2)');
    $z = item_photos_zip(array_map(fn($x) => $x + ['name' => 'BATTERY 35AH'], $p)); $zip = new ZipArchive(); $zip->open($z);
    eq([$zip->numFiles, $zip->getNameIndex(0), $zip->getNameIndex(1)], [2, 'BATTERY 35AH.jpg', 'BATTERY 35AH (2).jpg']); eq(getimagesizefromstring($zip->getFromIndex(1))['mime'], 'image/jpeg');
    $zip->close(); unlink($z); eq(item_photos_zip([]), null);
});
test('limit per product', function () use ($a) {
    while (count(item_photos($a)) < ITEM_PHOTOS_MAX) eq(item_photo_add($a, pic(50, 50)), null);
    ok(str_contains((string) item_photo_add($a, pic(50, 50)), 'at most'));
});
test('make main photo', function () use ($a) {
    $all = item_photos($a); $last = (int) end($all)['id'];
    item_photo_to_front($a, $last);
    eq((int) item_photos($a)[0]['id'], $last);
});
test('other product cannot delete it; delete removes the file', function () use ($a, $b) {
    $p = item_photos($a)[0];
    item_photo_delete($b, (int) $p['id']);
    eq(count(item_photos($a)), ITEM_PHOTOS_MAX, 'still there');
    item_photo_delete($a, (int) $p['id']);
    eq(count(item_photos($a)), ITEM_PHOTOS_MAX - 1);
    ok(!is_file(APP_ROOT . '/' . $p['file']), 'file gone');
    ok(!is_file(APP_ROOT . '/' . item_thumb_rel($p['file'])), 'thumbnail gone');
});
test('Photos card: main badge, remove buttons, upload form while under the limit', function () use ($a) {
    $h = item_photos_card_html($a);
    ok(str_contains($h, '>Main<') && substr_count($h, 'value="del"') === ITEM_PHOTOS_MAX - 1, 'photos listed');
    ok(str_contains($h, 'name="photos[]"'), 'upload form');
    eq(item_photos_card_html(0), '', 'no card on a new product');
});
test('drop with the product', function () use ($a) {
    $f = array_column(item_photos($a), 'file');
    item_photos_drop($a);
    eq(item_photos($a), []);
    foreach ($f as $x) ok(!is_file(APP_ROOT . '/' . $x), 'file gone');
});

foreach (all("SELECT file FROM item_images") as $r) { @unlink(APP_ROOT . '/' . $r['file']); @unlink(APP_ROOT . '/' . item_thumb_rel($r['file'])); }
foreach ($tmps as $t) @unlink($t);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_ip');
echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
