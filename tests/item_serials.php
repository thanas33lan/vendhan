<?php
/**
 * App 1.55: serial numbers entered on the product (app and website), the numbers offered on purchases and bills, and what is
 * read from a scan / photo (serial_find.js). Runs the site on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/item_serials.php            (--keep: leave the server running until /tmp/vendhan_sn_stop exists)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_sn');
define('ANTHROPIC_API_KEY', '');
$tmp = sys_get_temp_dir() . '/vendhan_sn_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_sn');
$root->exec('CREATE DATABASE vendhan_test_sn CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_sn');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/photo_read.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_sn'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
// a copy of the code with every edition feature on and no captcha (everything else as it is)
mkdir("$tmp/site"); mkdir("$tmp/sess", 0700);
foreach (['admin', 'includes', 'config', 'lang', 'assets/js', 'assets/css', 'assets/img'] as $d) {
    $from = dirname(__DIR__) . "/$d";
    @mkdir("$tmp/site/$d", 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $to = "$tmp/site/$d" . substr((string) $f, strlen($from));
        if ($f->isDir()) mkdir($to); elseif ($f->isReadable()) copy((string) $f, $to);
    }
}
foreach (['vendor', 'assets/hope-ui', 'assets/vendor', 'mobile'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$tmp/site/$l");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", file_get_contents("$tmp/site/includes/licence.php"), $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
file_put_contents("$tmp/site/includes/captcha.php", preg_replace('/^(function captcha_check\([^)]*\)[^{]*\{)/m', '$1 return true;', file_get_contents("$tmp/site/includes/captcha.php"), 1, $n));
if ($n !== 1) exit("captcha_check() was not found in includes/captcha.php\n");
$port = 8979;
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_sn');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
foreach (['company_state_code' => '33', 'company_gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'VEN', 'serials_all_lines' => '0'] as $k => $v) save_setting($k, $v);
$sup = insert('suppliers', ['name' => 'KAVIN AGENCIES', 'phone' => '9876543210', 'state_code' => '33']);

file_put_contents("$tmp/sess/sess_owner", 'uid|' . serialize($uid) . 'db|' . serialize(session_db_key()) . 'csrf|' . serialize('tk'));   // signed in on the website
/** A page of the website as the owner. */
function web(string $path, ?array $post = null): string
{
    global $port;
    static $name = null;
    if ($name === null) { file_get_contents("http://127.0.0.1:$port/admin/login.php"); foreach ($http_response_header as $h) if (preg_match('/^Set-Cookie: (VBS\w+)=/', $h, $m)) $name = $m[1]; }
    return (string) file_get_contents("http://127.0.0.1:$port/$path", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'method' => $post === null ? 'GET' : 'POST',
        'header' => "Cookie: $name=owner\r\n" . ($post === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\n"), 'content' => $post === null ? '' : http_build_query($post + ['_csrf' => 'tk'])]]));
}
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
$reg = fn(int $id) => array_column(all("SELECT serial, status FROM item_serials WHERE item_id = ? ORDER BY id", [$id]), 'status', 'serial');
$stock = fn(int $id) => (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$id]);
$form = fn(array $x = []) => $x + ['name' => 'AMARON 35AH', 'gst' => 18, 'sale' => 3540, 'purchase' => 2950, 'unit' => 'Nos', 'has_serial' => '1'];

$bat = 0;
test('New product in the app: its numbers go on the register, the stock is what was typed', function () use ($good, $form, $reg, $stock, &$bat) {
    $r = $good(app('item_save', $form(['opening' => 2, 'serials' => "AA1001\nAA1002, aa1001"])))['item'];
    $bat = $r['id']; eq($r['serial'], true); eq($reg($bat), ['AA1001' => 'in_stock', 'AA1002' => 'in_stock']); eq($stock($bat), 2);
    $r = $good(app('item_save', $form(['name' => 'OIL', 'has_serial' => '0', 'serials' => 'ZZ9999'])))['item']; eq($reg($r['id']), [], 'switched off: nothing kept');
});
test('Edit product: more numbers, one already there is reported, the stock does not move', function () use ($good, $form, $reg, $stock, &$bat) {
    $r = $good(app('item_update', $form(['id' => $bat, 'serials' => "AA1002\nAA1003"]))); eq($r['sn_warn'], 'AA1002 was already added');
    eq(count($reg($bat)), 3); eq($stock($bat), 2);
    eq($good(app('item_update', $form(['id' => $bat])))['sn_warn'], null, 'an older app sends none'); eq(count($reg($bat)), 3);
});
test('Purchase: the number entered on the product comes in on it', function () use ($good, $reg, $sup, &$bat) {
    $free = fn() => array_column(array_filter($good(app('item_serials', ['item_id' => $bat]))['rows'], fn($x) => $x['free']), 'sn');
    eq($free(), ['AA1001', 'AA1002', 'AA1003']);
    $good(app('purchase_save', ['supplier_id' => $sup, 'bill_no' => 'K-1', 'bill_date' => today(), 'mode' => 'Credit', 'paid' => 0, 'lines' => [['item_id' => $bat, 'qty' => 2, 'rate' => 2500, 'gst' => 18, 'serials' => "AA1003\nAA1004"]]]));
    eq($free(), ['AA1001', 'AA1002']); eq(count($reg($bat)), 4);
    $good(app('item_serial_del', ['item_id' => $bat, 'serial' => 'AA1002'])); eq(isset($reg($bat)['AA1002']), false);
});
test('A wrong number is corrected or removed, on its purchase too; sold, taken and double numbers are refused', function () use ($good, $form, $reg, $stock, $sup) {
    $b = $good(app('item_save', $form(['name' => 'FIX 40AH', 'opening' => 1, 'serials' => 'FX1'])))['item']['id'];
    $good(app('purchase_save', ['supplier_id' => $sup, 'bill_no' => 'K-9', 'bill_date' => today(), 'mode' => 'Credit', 'paid' => 0, 'lines' => [['item_id' => $b, 'qty' => 3, 'rate' => 2500, 'gst' => 18, 'serials' => "FX2\nFX3\nFX4"]]]));
    $line = fn() => implode("\n", array_filter(array_column(all("SELECT serials FROM purchase_items WHERE item_id = ? ORDER BY id", [$b]), 'serials'))); $q = $stock($b);
    $ed = fn($a, $n) => app('item_serial_edit', ['item_id' => $b, 'serial' => $a, 'new' => $n]);
    eq($good($ed('FX1', ' fx-1 '))['serial'], 'fx-1'); eq($line(), "FX2\nFX3\nFX4");
    $good($ed('FX3', 'FX33')); eq($line(), "FX2\nFX33\nFX4");
    foreach (['FX2' => 'already on this product', '' => 'Enter the serial number', 'A1, A2' => 'one serial number only'] as $n => $why) { $r = $ed('FX33', (string) $n); eq($r['ok'], false); if (!str_contains($r['error'], $why)) throw new Exception($r['error']); }
    $good(app('item_serial_del', ['item_id' => $b, 'serial' => 'FX4'])); eq($line(), "FX2\nFX33");
    $good(app('bill_save', ['type' => 'gst', 'customer_name' => 'MANI', 'mode' => 'Cash', 'paid' => 3540, 'lines' => [['item_id' => $b, 'qty' => 1, 'rate' => 3540, 'disc' => 0, 'serials' => 'FX2']]]));
    eq($ed('FX2', 'FX22')['ok'], false, 'sold'); eq(app('item_serial_del', ['item_id' => $b, 'serial' => 'FX2'])['ok'], false, 'sold');
    eq($reg($b), ['fx-1' => 'in_stock', 'FX2' => 'sold', 'FX33' => 'in_stock']); eq($stock($b), $q - 1, 'only the sale moved the stock');
    if (!str_contains(web("admin/items/view.php?id=$b"), 'data-snfix="FX33"')) throw new Exception('website list');
    web("admin/items/view.php?id=$b", ['action' => 'serial_fix', 'serial' => 'FX33', 'new' => 'FX3']); eq($line(), "FX2\nFX3", 'website: corrected');
    web("admin/items/view.php?id=$b", ['action' => 'serial_fix', 'serial' => 'FX3', 'new' => 'FX3', 'remove' => '1']); eq($line(), 'FX2', 'website: removed');
});
test('Bill: the numbers in stock are offered, the one sold leaves stock and cannot be added again', function () use ($good, $form, $reg, &$bat) {
    eq($good(app('serials', ['item_id' => $bat]))['rows'], ['AA1001', 'AA1003', 'AA1004']);
    $good(app('bill_save', ['type' => 'gst', 'customer_name' => 'RAVI', 'mode' => 'Cash', 'paid' => 3540, 'lines' => [['item_id' => $bat, 'qty' => 1, 'rate' => 3540, 'disc' => 0, 'serials' => 'AA1001']]]));
    eq($reg($bat)['AA1001'], 'sold'); eq($good(app('serials', ['item_id' => $bat]))['rows'], ['AA1003', 'AA1004']);
    eq($good(app('item_update', $form(['id' => $bat, 'serials' => 'AA1001'])))['sn_warn'], 'AA1001 is already sold'); eq($reg($bat)['AA1001'], 'sold');
});
test('AI answer for a label without a barcode (website) is cleaned', function () {
    eq(serial_read('x', fn() => ['serials' => [' B7K 2291 ', 'b7k 2291', 'AMARON', '12', 'C-9981']]), ['B7K 2291', 'C-9981']);
});
test('serial_find.js: the same file in the app and on the website; what a scan / photo gives', function () {
    $f = __DIR__ . '/../assets/js/serial_find.js'; eq(md5_file($f), md5_file(__DIR__ . '/../mobile/www/serial_find.js'), 'copy one over the other');
    $js = file_get_contents($f) . ';const t=' . json_encode([
        [['EAE4447A406565'], []], [['S/N:EAE4447A406565;MFG:11/2026'], []], [['8901234567890'], []], [['https://x.in/v?sn=AB12CD34'], []],
        [[], ['AMARON PRO', 'Serial No. : EAE4447A406565', 'MRP 4,500.00', '12-11-2026', 'MODEL FL-550114B24LS']], [['EAE4447A406565', '8901234567890'], []], [[], ['AMARON']], [[], ['SERIAL NUMBER', 'K8812-01']],
        [['A1111111', 'A1111112'], []],
    ]) . ';console.log(JSON.stringify(t.map(x=>snFind(x[0],x[1]))))';
    $r = json_decode((string) shell_exec('node -e ' . escapeshellarg($js)), true);
    eq(array_column($r, 'sure'), [['EAE4447A406565'], ['EAE4447A406565'], [], ['AB12CD34'], ['EAE4447A406565'], ['EAE4447A406565'], [], ['K8812-01'], ['A1111111', 'A1111112']]);
    eq([$r[2]['maybe'], $r[4]['maybe']], [['8901234567890'], ['FL-550114B24LS']], 'a product barcode is only a maybe');
});
test('Website: product page adds and removes numbers, purchases are offered the ones on the product, pages open', function () use ($port, $reg, $stock, &$bat) {
    $was = $stock($bat);
    web("admin/items/edit.php?id=$bat", ['name' => 'AMARON 35AH', 'unit' => 'Nos', 'gst_rate' => 18, 'sale_price' => 3540, 'purchase_price' => 2950, 'price_includes_gst' => 1, 'buy_incl' => 1, 'active' => 1, 'has_serial' => 1, 'serials' => "WW1\nWW2"]);
    eq([$reg($bat)['WW1'], $reg($bat)['WW2'], $stock($bat)], ['in_stock', 'in_stock', $was]);
    eq(json_decode(web("admin/api/item_serials.php?item_id=$bat&free=1"), true)['serials'], ['WW1', 'WW2']);
    eq(json_decode(web("admin/api/item_serials.php?item_id=$bat"), true)['serials'], ['AA1003', 'AA1004', 'WW1', 'WW2']);
    eq(json_decode(web('admin/api/item_serials.php', ['item_id' => $bat, 'remove' => 'WW2']), true)['ok'], true); eq(isset($reg($bat)['WW2']), false);
    eq(json_decode(web('admin/api/item_serials.php', ['item_id' => $bat, 'remove' => 'AA1001']), true)['ok'], false, 'sold');
    eq(str_contains(json_decode(web('admin/api/serial_photo.php', ['x' => 1]), true)['error'], 'No barcode'), true, 'no AI key');
    foreach (["admin/items/edit.php?id=$bat", 'admin/items/edit.php', 'admin/purchases/edit.php', 'admin/invoices/edit.php', 'admin/invoices/quick.php'] as $p) {
        $h = web($p); eq([str_contains($h, 'serial_find.js'), preg_match('/(Fatal error|Warning<|Notice<|Uncaught)/', $h)], [true, 0], $p);
    }

    $h = (string) @file_get_contents("http://127.0.0.1:$port/admin/api/item_serials.php?item_id=$bat"); eq(str_contains($h, 'AA1003'), false);
});

if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/ token tok, item $bat\n"; for ($i = 0; $i < 600 && !is_file(sys_get_temp_dir() . '/vendhan_sn_stop'); $i++) sleep(1); @unlink(sys_get_temp_dir() . '/vendhan_sn_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
