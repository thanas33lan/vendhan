<?php
/**
 * App 1.49: order sheets (os_*, orders, order, order_share and the PDF link) and Roles & privileges with separate website / app
 * switches (V067). Runs the site on PHP's own server against a throwaway database (dropped at the end). Needs pdftotext.
 *
 *   php tests/app_orders.php            (--keep: leave the server running for a look in the browser; Enter stops it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_or');
$tmp = sys_get_temp_dir() . '/vendhan_or_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_or');
$root->exec('CREATE DATABASE vendhan_test_or CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_or');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/migrate.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_or'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
foreach (['vendor', 'assets/hope-ui', 'assets/vendor', 'mobile'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$tmp/site/$l");
$lic = file_get_contents("$tmp/site/includes/licence.php");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
$cap = preg_replace('/^(function captcha_check\([^)]*\)[^{]*\{)/m', '$1 return true;', file_get_contents("$tmp/site/includes/captcha.php"), 1, $n);
if ($n !== 1) exit("captcha_check() was not found in includes/captcha.php\n");
file_put_contents("$tmp/site/includes/captcha.php", $cap);
$port = 8977;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_or');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
foreach (['company_state_code' => '33', 'company_gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'VEN'] as $k => $v) save_setting($k, $v);
$staff = insert('users', ['name' => 'Staff', 'username' => 'staff', 'password_hash' => 'x', 'role' => 'staff']);
insert('mobile_tokens', ['user_id' => $staff, 'token_hash' => hash('sha256', 'tok2')]);
$sup = insert('suppliers', ['name' => 'KAVIN AGENCIES', 'phone' => '9876543210']);
$other = insert('suppliers', ['name' => 'OTHER TRADERS']);
$it = fn(string $n, float $stock, float $lvl, ?int $s) => insert('items', ['name' => $n, 'part_number' => 'P-' . substr(md5($n), 0, 8), 'brand' => 'TVS', 'unit' => 'pcs', 'stock_qty' => $stock, 'reorder_level' => $lvl, 'supplier_id' => $s, 'purchase_price' => 80, 'gst_rate' => 18]);
$low = $it('BRAKE PAD FRONT DISC SET', 2, 5, $sup); $out = $it('CLUTCH CABLE', 0, 4, $sup); $ok = $it('HORN', 20, 5, $sup); $none = $it('MIRROR', 0, 3, null);
$staffRole = (int) scalar("SELECT id FROM roles WHERE slug = 'staff'"); $adminRole = (int) scalar("SELECT id FROM roles WHERE slug = 'admin'");
$field = insert('roles', ['slug' => 'field', 'name' => 'Field', 'is_route_collection' => 1]);

/** Call the app's API. */
function app(string $a, array $body = [], string $tok = 'tok'): array
{
    global $port;
    $r = file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?a=$a", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Auth-Token: $tok\r\n", 'content' => json_encode($body)]]));
    return json_decode((string) $r, true) ?? ['ok' => false, 'error' => 'NOT JSON: ' . substr((string) $r, 0, 400)];
}
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $name\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception("$m: expected " . var_export($b, true) . ', got ' . var_export($a, true)); }
$good = function (array $r): array { if (empty($r['ok'])) throw new Exception('API: ' . ($r['error'] ?? '?')); return $r; };
$err = function (array $r, string $part): void { if (!empty($r['ok']) || !str_contains($r['error'] ?? '', $part)) throw new Exception("expected '$part', got " . json_encode($r)); };
$pdf = function (string $url) use ($tmp): string { file_put_contents("$tmp/t.pdf", file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true]]))); return (string) shell_exec('pdftotext -layout ' . escapeshellarg("$tmp/t.pdf") . ' - 2>/dev/null'); };
$set = fn(int $role, string $perm, string $side, bool $on) => app('role_set', ['id' => $role, 'perms' => [$perm], 'side' => $side, 'on' => $on ? 1 : 0]);
$sees = fn(string $perm) => app('me', [], 'tok2')['perms'][$perm];

test('suppliers with low / sold-out products, then the products', function () use ($good, $sup, $low, $out) {
    $r = $good(app('os_suppliers'))['rows'];
    eq(array_map(fn($x) => [$x['id'], $x['low'], $x['out']], $r), [[$sup, 1, 1], [0, 0, 1]]);
    $x = $good(app('os_items', ['supplier_id' => $sup])); $s = array_column($x['rows'], 'suggest', 'id'); ksort($s); eq($s, [$low => 8, $out => 8]); eq($x['rows'][0]['rate'], 80);
    eq(count($good(app('os_items', ['supplier_id' => 0]))['suppliers']), 2);
});
$po = 0;
test('make an order, add to it, list it', function () use ($good, $err, $sup, $other, $low, $out, $ok, &$po) {
    $po = $good(app('os_save', ['supplier_id' => $sup, 'lines' => [['id' => $low, 'qty' => 7], ['id' => $ok, 'qty' => 2]]]))['id'];
    eq($good(app('os_save', ['supplier_id' => $sup, 'order_id' => $po, 'lines' => [['id' => $low, 'qty' => 1], ['id' => $out, 'qty' => 4]]]))['id'], $po);
    $o = $good(app('order', ['id' => $po]))['order']; eq(array_column($o['lines'], 'qty'), [8, 2, 4]); eq($o['total'], 14 * 80 * 1.18);
    eq($good(app('orders'))['rows'][0]['n'], 3);
    $err(app('os_save', ['supplier_id' => $other, 'order_id' => $po, 'lines' => [['id' => $low, 'qty' => 1]]]), 'not open');
    $err(app('os_save', ['supplier_id' => $sup, 'lines' => [['id' => $low, 'qty' => 0]]]), 'at least one'); $err(app('os_save', ['supplier_id' => 0, 'lines' => []]), 'Choose the supplier');
});
test('PDF link: without prices, with rates, not with a changed link', function () use ($good, $pdf, &$po) {
    $r = $good(app('order_share', ['id' => $po])); eq($r['phone'], '919876543210');
    $t = $pdf($r['url']); eq([str_contains($t, 'CLUTCH CABLE'), str_contains($t, '80.00') || str_contains($t, '94.40')], [true, false]);
    eq(str_contains($pdf($good(app('order_share', ['id' => $po, 'rates' => 1]))['url']), '94.40'), true, 'rates, shown with GST');
    eq(str_contains($pdf(str_replace('w=po&', 'w=por&', $r['url'])), 'CLUTCH'), false, 'link changed to the one with rates');
});
test('app switch off: gone in the app, still on the website', function () use ($good, $err, $set, $sees, $staffRole) {
    eq($sees('purchases.orders'), true); $good(app('os_suppliers', [], 'tok2'));
    $good($set($staffRole, 'purchases.orders', 'app', false));
    eq($sees('purchases.orders'), false); $err(app('os_suppliers', [], 'tok2'), 'Not allowed'); eq(isset(role_denied('staff', true)['purchases.orders']), false, 'website');
    $good($set($staffRole, 'purchases.orders', 'app', true)); eq($sees('purchases.orders'), true);
});
test('website switch off: off in both, also with the app switch on', function () use ($good, $set, $sees, $staffRole) {
    $good($set($staffRole, 'purchases.orders', 'web', false)); $good($set($staffRole, 'purchases.orders', 'app', true));
    eq($sees('purchases.orders'), false); eq(isset(role_denied('staff', true)['purchases.orders']), true);
    $good($set($staffRole, 'purchases.orders', 'web', true)); eq($sees('purchases.orders'), true);
});
test('no cost price in the app: no rates, no PDF with rates', function () use ($good, $err, $set, $pdf, $sup, $staffRole, &$po) {
    $url = $good(app('order_share', ['id' => $po, 'rates' => 1], 'tok2'))['url'];
    $good($set($staffRole, 'items.cost', 'app', false));
    eq($good(app('os_items', ['supplier_id' => $sup], 'tok2'))['rows'][0]['rate'], null); eq($good(app('order', ['id' => $po], 'tok2'))['order']['total'], null);
    $err(app('order_share', ['id' => $po, 'rates' => 1], 'tok2'), 'Not allowed'); eq(str_contains($pdf($url), 'CLUTCH'), false, 'a link made before');
});
test('locked: Admin keeps users & roles, a route role stays without orders; staff may not open roles', function () use ($err, $good, $set, $adminRole, $field) {
    foreach (['web', 'app'] as $s) $err($set($adminRole, 'settings.users', $s, false), 'cannot be changed');
    foreach (['web', 'app'] as $s) $err($set($field, 'purchases.orders', $s, true), 'cannot be changed');
    $p = array_merge(...array_column($good(app('role', ['id' => $field]))['modules'], 'perms')); $p = array_column($p, null, 'perm');
    eq([$p['purchases.orders']['web'], $p['purchases.orders']['lock'], $p['customers.view']['web']], [false, 'off', true]); eq($p['site.manage']['app'], null);
    $err(app('roles', [], 'tok2'), 'Not allowed'); $err($set(999, 'bills.view', 'web', false), 'Role not found');
});
test('before the database update (V067) everything works with the website switches alone', function () use ($good, $err, $set, $sees, $staffRole) {
    q("ALTER TABLE role_permissions DROP COLUMN app_allowed");
    eq($sees('items.cost'), true); $good($set($staffRole, 'items.cost', 'web', false)); eq($sees('items.cost'), false); $good($set($staffRole, 'items.cost', 'web', true));
    $err($set($staffRole, 'items.cost', 'app', false), 'V067'); eq($good(app('role', ['id' => $staffRole]))['app_ready'], false);
    foreach (sql_statements((string) file_get_contents(APP_ROOT . '/config/migrations/V067__app_privileges.sql')) as $q) db()->exec($q);
    eq($good(app('role', ['id' => $staffRole]))['app_ready'], true);
});

require_once __DIR__ . '/../includes/serials.php';
$bat = insert('items', ['part_number' => 'BAT-35', 'name' => 'AMARON 35AH', 'gst_rate' => 18, 'stock_qty' => 2, 'sale_price' => 3000, 'has_serial' => 1]);
foreach (['EAE4447A406565', 'EAE4447A406566'] as $sn) insert('item_serials', ['item_id' => $bat, 'serial' => $sn]);
test('a battery\'s serial number (QR) finds its product: stock, bill, purchase and the website search', function () use ($good, $bat) {
    $qr = "S/N:EAE4447A406565;MFG:11/2026";
    $r = $good(app('stock', ['q' => $qr]))['rows']; eq(array_column($r, 'id'), [$bat]); eq([$r[0]['sn']['serial'], $r[0]['sn']['match'], $r[0]['sn']['text']], ['EAE4447A406565', 'exact', 'In stock']);
    foreach (['bill_items', 'purchase_items'] as $a) { $r = $good(app($a, ['q' => $qr]))['rows']; eq([count($r), $r[0]['sn']['serial']], [1, 'EAE4447A406565'], $a); }
    eq($good(app('stock', ['q' => 'EAE4447A406999']))['rows'][0]['sn']['match'], 'similar');
    eq($good(app('stock', ['q' => 'AMARON']))['rows'][0]['sn'], null); eq($good(app('stock', ['q' => 'NOSUCH12345']))['rows'], []);
    eq(count($good(app('stock', ['q' => '', 'f' => '']))['rows']) > 3, true);
});

if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/ token tok, supplier $sup\n"; for ($i = 0; $i < 600 && !is_file(sys_get_temp_dir() . '/vendhan_or_stop'); $i++) sleep(1); @unlink(sys_get_temp_dir() . '/vendhan_or_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
