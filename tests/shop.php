<?php
/**
 * Tests for the online shop (V050, includes/shop.php): MRP pricing, listing rules, cart, orders, photos.
 * Uses a throwaway database `vendhan_test_shop` (re-created, and DROPPED at the end) and a temp uploads folder.
 * Makes no calls to the free picture library.
 *
 *   php tests/shop.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test_shop');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_shop');
$root->exec('CREATE DATABASE vendhan_test_shop CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_shop');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/shop.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function item(array $d): int
{
    static $n = 0; $n++;
    return insert('items', $d + ['part_number' => 'VENTST' . $n, 'item_no' => $n, 'name' => 'Item ' . $n, 'gst_rate' => 18, 'sale_price' => 100, 'mrp' => 0, 'stock_qty' => 10, 'active' => 1]);
}
$cleanup = [];

echo "Online shop\n";
test('migration V050 is in the full schema: tables + shop open', function () {
    ok(shop_ready(), 'tables');
    ok(shop_on(), 'shop_on setting');
    ok((bool) scalar("SELECT 1 FROM permissions WHERE perm = 'shop.orders'"), 'permission');
});

$plug = item(['name' => 'SPARK PLUG BOSCH', 'category' => 'SPARK PLUG', 'brand' => 'BOSCH', 'sale_price' => 100, 'mrp' => 135, 'stock_qty' => 5]);
$noMrp = item(['name' => 'CHAIN LUBE', 'category' => 'OIL', 'sale_price' => 200, 'gst_rate' => 18, 'mrp' => 0, 'stock_qty' => 2]);
$empty = item(['name' => 'BRAKE SHOE', 'category' => 'BRAKE SHOE', 'sale_price' => 50, 'mrp' => 80, 'stock_qty' => 0]);
$noPrice = item(['name' => 'FREE THING', 'sale_price' => 0, 'mrp' => 0]);
$off = item(['name' => 'OLD PART', 'active' => 0, 'mrp' => 99]);

test('website price is the MRP; without MRP the retail price incl. GST', function () use ($plug, $noMrp) {
    eq(shop_price(one("SELECT * FROM items WHERE id = ?", [$plug])), 135.0);
    eq(shop_price(one("SELECT * FROM items WHERE id = ?", [$noMrp])), 236.0);
});

test('listing: active with a price; out-of-stock per setting; photo-only per setting', function () use ($plug, $noMrp, $empty, $noPrice, $off) {
    $ids = fn() => array_map('intval', array_column(all("SELECT i.id FROM items i WHERE " . shop_where() . " ORDER BY i.id"), 'id'));
    eq($ids(), [$plug, $noMrp, $empty]);
    save_setting('shop_show_no_stock', '0');
    eq($ids(), [$plug, $noMrp]);
    save_setting('shop_show_no_stock', '1');
    save_setting('shop_need_photo', '1');
    eq($ids(), []);
    save_setting('shop_need_photo', '0');
});

test('out of stock cannot be ordered unless allowed; quantity capped at stock', function () use ($plug, $empty) {
    eq(shop_orderable(one("SELECT * FROM items WHERE id = ?", [$empty])), [false, 0]);
    eq(shop_orderable(one("SELECT * FROM items WHERE id = ?", [$plug])), [true, 5]);
    save_setting('shop_order_no_stock', '1');
    eq(shop_orderable(one("SELECT * FROM items WHERE id = ?", [$empty]))[0], true);
    save_setting('shop_order_no_stock', '0');
});

test('cart: priced from the database, too-large qty lowered, gone products dropped', function () use ($plug, $noMrp, $empty, $off) {
    $_SESSION = [];
    shop_cart_set($plug, 9); shop_cart_set($noMrp, 1); shop_cart_set($empty, 1); shop_cart_set($off, 1);
    [$lines, $problems] = shop_cart_lines();
    eq(count($lines), 2, 'lines');
    eq($lines[0]['qty'], 5, 'capped');
    eq($lines[0]['amount'], 675.0);
    eq(count($problems), 3, 'problems');
    eq(shop_cart(), [$plug => 5, $noMrp => 1], 'cart fixed');
});

test('totals: delivery charge, free above', function () {
    save_setting('shop_delivery_charge', '40'); save_setting('shop_free_above', '1000');
    eq(shop_totals([['amount' => 500]]), [500.0, 40.0, 540.0]);
    eq(shop_totals([['amount' => 1000]]), [1000.0, 0, 1000.0]);
    save_setting('shop_delivery_charge', '0'); save_setting('shop_free_above', '0');
});

test('checkout form: mobile number, address, PIN checked', function () {
    [$d, $err] = shop_order_form(['name' => 'Ravi', 'phone' => '+91 98765 43210', 'address' => '12, Main Road, Salem', 'pincode' => '636001']);
    eq($err, []); eq($d['phone'], '9876543210'); eq($d['email'], null);
    [, $err] = shop_order_form(['name' => 'R', 'phone' => '12345', 'address' => 'x', 'pincode' => '12', 'email' => 'bad']);
    eq(array_keys($err), ['name', 'phone', 'email', 'address', 'pincode']);
});

$custId = insert('customers', ['name' => 'RAVI MOTORS', 'phone' => '098765 43210']);
test('order: saved with MRP rates, numbered W00001, W00002; existing customer matched by phone', function () use ($plug, $noMrp, $custId) {
    [$d] = shop_order_form(['name' => 'Ravi', 'phone' => '9876543210', 'address' => '12, Main Road, Salem']);
    $o = shop_place_order($d, [$plug => 2, $noMrp => 1]);
    eq($o['order_no'], 'W00001'); eq($o['status'], 'new'); eq($o['customer_id'], $custId);
    eq((float) $o['total'], 2 * 135 + 236.0);
    eq(strlen($o['token']), 32);
    $l = all("SELECT * FROM web_order_items WHERE order_id = ? ORDER BY id", [$o['id']]);
    eq(count($l), 2); eq((float) $l[0]['rate'], 135.0); eq((float) $l[0]['qty'], 2.0);
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$plug]), 5.0, 'stock is reduced only by the bill');
    [$d2] = shop_order_form(['name' => 'New Buyer', 'phone' => '9000000001', 'address' => 'Somewhere street 4']);
    $o2 = shop_place_order($d2, [$plug => 1]);
    eq($o2['order_no'], 'W00002'); eq($o2['customer_id'], null);
    eq(shop_new_orders(), 2);
});

test('order refused when the cart changed or is below the smallest order', function () use ($plug, $empty) {
    [$d] = shop_order_form(['name' => 'Ravi', 'phone' => '9876543210', 'address' => '12, Main Road, Salem']);
    try { shop_place_order($d, [$plug => 50]); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Only 5'), $e->getMessage()); }
    try { shop_place_order($d, []); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'empty'), $e->getMessage()); }
    save_setting('shop_min_order', '500');
    try { shop_place_order($d, [$plug => 1]); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'smallest'), $e->getMessage()); }
    save_setting('shop_min_order', '0');
    eq((int) scalar("SELECT COUNT(*) FROM web_orders"), 2, 'nothing saved');
});

test('photos: re-encoded to WEBP, at most 3 shown, main photo, shared file kept until last use', function () use ($plug, $noMrp, &$cleanup) {
    $tmp = tempnam(sys_get_temp_dir(), 'shp');
    $im = imagecreatetruecolor(1600, 900); imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30)); imagejpeg($im, $tmp, 90);
    $ids = [];
    for ($i = 0; $i < 4; $i++) {
        [$rel, $err] = shop_image_from_file($tmp);
        ok($rel !== null, (string) $err);
        $cleanup[] = APP_ROOT . '/' . $rel;
        ok(str_ends_with($rel, '.webp') && str_starts_with($rel, shop_image_dir() . '/'));
        eq(getimagesize(APP_ROOT . '/' . $rel)[0], 1200, 'scaled');
        $ids[] = shop_add_photo($plug, $rel);
    }
    @unlink($tmp);
    eq(count(shop_images([$plug])[$plug]), 3, 'three shown');
    shop_photo_to_front($ids[2]);
    eq((int) shop_images([$plug])[$plug][0]['id'], $ids[2], 'main');
    $file = one("SELECT file FROM item_images WHERE id = ?", [$ids[0]])['file'];
    shop_add_photo($noMrp, $file, ['source' => 'free', 'licence' => 'cc0', 'credit' => '"x" by y']);
    shop_delete_photo($ids[0]);
    ok(is_file(APP_ROOT . '/' . $file), 'file still used by the other product');
    shop_delete_photo((int) scalar("SELECT id FROM item_images WHERE item_id = ? AND file = ?", [$noMrp, $file]));
    ok(!is_file(APP_ROOT . '/' . $file), 'file removed with its last use');
    [$rel, $err] = (function () { $t = tempnam(sys_get_temp_dir(), 'shp'); file_put_contents($t, '<?php echo 1;'); $r = shop_image_from_file($t); @unlink($t); return $r; })();
    eq($rel, null, 'non-picture refused');
});

test('free picture search words come from the category, without filler words', function () {
    eq(free_photo_query(['category' => 'SPARK PLUG', 'name' => 'x']), 'spark plug');
    eq(free_photo_query(['category' => '', 'name' => 'BRAKE SHOE FRONT SET 2345 SPLENDOR']), 'brake shoe splendor');
    eq(free_photo_query(['category' => 'CLUTCH PLATE ASSY', 'name' => '']), 'clutch plate');
});

foreach ($cleanup as $f) @unlink($f);
foreach (all("SELECT file FROM item_images") as $r) @unlink(APP_ROOT . '/' . $r['file']);
@rmdir(APP_ROOT . '/' . shop_image_dir());
$root->exec('DROP DATABASE IF EXISTS vendhan_test_shop');
echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
