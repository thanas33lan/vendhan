<?php
/**
 * Order sheets: the low / sold-out list by supplier, one order per supplier from the ticked products, more products added to an
 * open order, and the order sheet PDF with and without rates.
 * Runs the website on PHP's own server against a throwaway database (dropped at the end). Needs pdftotext (poppler).
 *
 *   php tests/order_sheet.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_os');
$tmp = sys_get_temp_dir() . '/vendhan_os_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_os');
$root->exec('CREATE DATABASE vendhan_test_os CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_os');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_os'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
// a copy of the code with every edition feature on: the Demo edition allows only 2 bills (everything else as it is)
mkdir("$tmp/site");
foreach (['admin', 'includes', 'config', 'lang', 'assets/js', 'assets/css', 'assets/img'] as $d) {
    $from = dirname(__DIR__) . "/$d";
    @mkdir("$tmp/site/$d", 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $to = "$tmp/site/$d" . substr((string) $f, strlen($from));
        if ($f->isDir()) mkdir($to); elseif ($f->isReadable()) copy((string) $f, $to);
    }
}
foreach (['vendor', 'assets/hope-ui', 'assets/vendor', 'assets/site', 'mobile'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$tmp/site/$l");
$lic = file_get_contents("$tmp/site/includes/licence.php");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
// the temporary copy signs in without the picture captcha
$cap = preg_replace('/^(function captcha_check\([^)]*\)[^{]*\{)/m', '$1 return true;', file_get_contents("$tmp/site/includes/captcha.php"), 1, $n);
if ($n !== 1) exit("captcha_check() was not found in includes/captcha.php\n");
file_put_contents("$tmp/site/includes/captcha.php", $cap);
$port = 8975;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_os');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$sup = insert('suppliers', ['name' => 'KAVIN AGENCIES', 'phone' => '9876543210', 'address' => "12 Bazaar St\nMadurai"]);
$other = insert('suppliers', ['name' => 'OTHER TRADERS']);
$it = fn(string $n, float $stock, float $lvl, ?int $s, array $x = []) => insert('items', ['name' => $n, 'part_number' => 'P-' . substr(md5($n), 0, 12), 'unit' => 'pcs', 'stock_qty' => $stock, 'reorder_level' => $lvl, 'supplier_id' => $s, 'purchase_price' => 80, 'gst_rate' => 18] + $x);
$low = $it('BRAKE PAD', 2, 5, $sup, ['mfr_part_no' => 'MFR-777', 'brand' => 'TVS']);
$out = $it('CLUTCH CABLE', 0, 4, $sup);
$ok = $it('HORN', 20, 5, $sup);
$none = $it('MIRROR', 0, 3, null);
$never = $it('NEVER STOCKED', 0, 0, $sup);

$jar = [];
/** A page of the website as the signed-in owner. $post = form fields. */
function web(string $path, ?array $post = null): string
{
    global $port, $jar;
    $r = file_get_contents("http://127.0.0.1:$port/$path", false, stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: " . implode('; ', array_map(fn($k) => "$k={$jar[$k]}", array_keys($jar))) . "\r\n", 'content' => http_build_query($post ?? [])]]));
    foreach ($http_response_header as $h) if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $h, $m)) $jar[$m[1]] = $m[2];
    return (string) $r;
}
function csrf(string $html): string { return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? $m[1] : ''; }
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $name\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception("$m: expected " . substr(var_export($b, true), 0, 300) . ', got ' . substr(var_export($a, true), 0, 300)); }
/** Text of an order's PDF (poppler's pdftotext). */
function pdf_txt(string $q): string
{
    global $tmp;
    file_put_contents("$tmp/t.pdf", web("admin/purchases/order_pdf.php?$q"));
    return (string) shell_exec('pdftotext -layout ' . escapeshellarg("$tmp/t.pdf") . ' - 2>/dev/null');
}
function has(string $hay, string $needle, bool $want = true): void { if (str_contains($hay, $needle) !== $want) throw new Exception(($want ? 'missing: ' : 'should not be there: ') . $needle . ' in ' . substr(strip_tags($hay), 0, 600)); }

web('admin/login.php', ['_csrf' => csrf(web('admin/login.php')), 'username' => 'owner', 'password' => 'pass1234']);

require_once __DIR__ . '/../includes/purchase_orders.php';
$make = fn(int $s, array $lines, string $to = '') => web('admin/purchases/reorder.php', ['_csrf' => csrf(web('admin/purchases/reorder.php')), 'supplier_id' => $s, 'order_id' => $to, 'lines' => json_encode($lines)]);
$qty = fn(int $po) => array_column(all("SELECT item_id, qty FROM purchase_order_items WHERE order_id = ?", [$po]), 'qty', 'item_id');

test('list: low and sold out by supplier, with a suggested quantity', function () use ($sup, $low, $out, $none) {
    $r = reorder_rows();
    $ids = array_column($r[$sup], 'suggest', 'id'); ksort($ids);
    eq($ids, [$low => 8, $out => 8]);
    eq(array_column($r[0], 'id'), [$none]);
});
test('the page shows them, nothing ticked', function () use ($sup) {
    $h = web('admin/purchases/reorder.php');
    has($h, 'BRAKE PAD'); has($h, 'No supplier yet'); has($h, 'HORN', false); has($h, 'Warning', false);
    has(web("admin/purchases/reorder.php?supplier_id=$sup"), 'MIRROR', false);
});
test('ticked products become one order with the given quantities', function () use ($make, $qty, $sup, $low, $ok) {
    $make($sup, [['id' => $low, 'qty' => '7', 'rate' => '75'], ['id' => $ok, 'qty' => '3', 'rate' => '80']]);
    $po = one("SELECT * FROM purchase_orders"); eq($po['supplier_id'], $sup); eq($po['subtotal'], 765);
    eq($qty((int) $po['id']), [$low => 7, $ok => 3]);
});
test('what is on order is taken off the suggestion', fn() => eq(array_column(reorder_rows()[$sup], 'suggest', 'id')[$low], 1));
test('add to the open order: same product adds up, the rest stays', function () use ($make, $qty, $sup, $low, $ok, $out) {
    $id = (int) scalar("SELECT id FROM purchase_orders");
    $make($sup, [['id' => $low, 'qty' => '1', 'rate' => '99'], ['id' => $out, 'qty' => '4', 'rate' => '80']], (string) $id);
    eq(scalar("SELECT COUNT(*) FROM purchase_orders"), 1); eq($qty($id), [$low => 8, $ok => 3, $out => 4]);
    eq(scalar("SELECT rate FROM purchase_order_items WHERE item_id = ?", [$low]), 75);
});
test("another supplier's order is refused", function () use ($make, $other, $low) {
    $make($other, [['id' => $low, 'qty' => '1']], (string) scalar("SELECT id FROM purchase_orders"));
    eq(scalar("SELECT COUNT(*) FROM purchase_orders"), 1); eq(scalar("SELECT COUNT(*) FROM purchase_order_items"), 3);
});
test('nothing ticked or no quantity: no order', function () use ($make, $sup, $low) {
    $make($sup, []); $make($sup, [['id' => $low, 'qty' => '0']]); eq(scalar("SELECT COUNT(*) FROM purchase_orders"), 1);
});
test('1200 products in one order', function () use ($make, $other, $it) {
    $l = []; for ($i = 0; $i < 1200; $i++) $l[] = ['id' => $it("BULK $i", 0, 0, $other), 'qty' => '2', 'rate' => '10'];
    $make($other, $l); eq(scalar("SELECT COUNT(*) FROM purchase_order_items l JOIN purchase_orders o ON o.id = l.order_id WHERE o.supplier_id = ?", [$other]), 1200);
});
test('PDF for the supplier: products and quantities, no prices', function () use ($sup) {
    $id = scalar("SELECT id FROM purchase_orders WHERE supplier_id = ?", [$sup]); $t = pdf_txt("id=$id");
    has(preg_replace('/\s/', '', $t), 'ORDERSHEET');
    foreach (['KAVIN AGENCIES', 'BRAKE PAD', 'MFR-777', 'TVS', 'CLUTCH CABLE', '9876543210'] as $w) has($t, $w);
    has($t, '75.00', false); has($t, '88.50', false); has($t, 'Order value', false);
    $r = pdf_txt("id=$id&rates=1"); has($r, '88.50'); has($r, 'Order value');
    has(web("admin/purchases/order.php?id=$id"), 'Send PDF to supplier');
});
test('a login without the cost price gets no rates, even with rates=1', function () use ($sup) {
    insert('users', ['name' => 'Staff', 'username' => 'staff', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'staff']);
    foreach (['items.cost' => 0, 'purchases.orders' => 1] as $p => $a) q("INSERT INTO role_permissions (role_id, perm, allowed) SELECT id, ?, ? FROM roles WHERE slug = 'staff' ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)", [$p, $a]);
    $GLOBALS['jar'] = []; web('admin/login.php', ['_csrf' => csrf(web('admin/login.php')), 'username' => 'staff', 'password' => 'pass1234']);
    $t = pdf_txt('rates=1&id=' . scalar("SELECT id FROM purchase_orders WHERE supplier_id = ?", [$sup])); has($t, 'BRAKE PAD'); has($t, '75.00', false); has($t, '88.50', false);
    has(preg_replace('~<script.*?</script>~s', '', web('admin/purchases/reorder.php')), 'os-rate', false);
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
