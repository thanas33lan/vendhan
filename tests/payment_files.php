<?php
/**
 * App 1.54: photos with payments (V068, includes/payment_files.php) on the website and in the app, and the document scanner's
 * places. Runs the site on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/payment_files.php            (--keep: leave the server running; touch /tmp/vendhan_pp_stop ends it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_pp');
$tmp = sys_get_temp_dir() . '/vendhan_pp_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_pp');
$root->exec('CREATE DATABASE vendhan_test_pp CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_pp');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/payment_files.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_pp'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
// a copy of the code with every edition feature on: the Demo edition allows only 2 bills (everything else as it is)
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
$lic = file_get_contents("$tmp/site/includes/licence.php");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
$port = 8979;
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_pp');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
foreach (['company_state_code' => '33', 'company_gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'VEN'] as $k => $v) save_setting($k, $v);
$item = insert('items', ['name' => 'BRAKE PAD', 'part_number' => 'BP1', 'unit' => 'pcs', 'stock_qty' => 100, 'sale_price' => 100, 'gst_rate' => 18]);
$cust = insert('customers', ['name' => 'Ravi Motors', 'state_code' => '33']);
$sup = insert('suppliers', ['name' => 'Ganesh Agency']);
$direct = direct_id();
function direct_id(): int { return (int) scalar("SELECT id FROM customers WHERE name = 'DIRECT CUSTOMERS'") ?: insert('customers', ['name' => 'DIRECT CUSTOMERS']); }

/** Call the app's API. */
function app(string $a, array $body = []): array
{
    global $port;
    $r = file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?a=$a", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Auth-Token: tok\r\n", 'content' => json_encode($body)]]));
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
$n = fn(string $kind, int $id) => count(payment_files($kind, $id));
function pic(int $w = 600, int $h = 900): string { $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 200)); ob_start(); imagejpeg($im); return (string) ob_get_clean(); }
$url = 'data:image/jpeg;base64,' . base64_encode(pic());

$cookie = 'VBS' . substr(md5("$tmp/site"), 0, 10) . '=owner';   // includes/auth.php names the cookie after the folder
/** A website page as the signed-in owner; $post with $files = a form with photos. Returns [status, body]. */
file_put_contents("$tmp/sess/sess_owner", 'uid|' . serialize($uid) . 'db|' . serialize(session_db_key()) . 'csrf|' . serialize('tk'));
function web(string $path, ?array $post = null, array $files = []): array
{
    global $port, $cookie;
    $c = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => $cookie, CURLOPT_FOLLOWLOCATION => true]);
    if ($post !== null) { foreach ($files as $k => $f) $post[$k] = new CURLFile($f, 'image/jpeg', 'p.jpg'); curl_setopt($c, CURLOPT_POSTFIELDS, $post + ['_csrf' => 'tk']); }
    $r = (string) curl_exec($c);
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $r];
}
file_put_contents("$tmp/p.jpg", pic());

echo "Photos with payments\n";
test('the scanner of the website and the app is the same file', fn() => eq(md5_file(__DIR__ . '/../assets/js/doc_scan.js'), md5_file(__DIR__ . '/../mobile/www/scan.js'), 'copy one over the other'));
$ids = [];
test('app: a payment from a customer and one to a supplier keep their photos', function () use ($good, $cust, $sup, $url, $n, &$ids) {
    eq($good(app('me'))['pay_photos'], PAYMENT_FILES_MAX, 'session');
    $r = $good(app('payment', ['customer_id' => $cust, 'amount' => 500, 'mode' => 'UPI', 'photos' => [$url, $url]]));
    $ids['c'] = (int) $r['id']; eq([$r['warn'], count($r['slip']['photos']), $r['slip']['photo_rights']['add'], $n('customer', $ids['c'])], ['', 2, true, 2], 'customer');
    $r = $good(app('supplier_payment', ['supplier_id' => $sup, 'amount' => 700, 'mode' => 'Cash', 'photos' => [$url]]));
    $ids['s'] = (int) $r['id']; eq([$r['warn'], count($r['slip']['photos']), $n('supplier', $ids['s'])], ['', 1, 1], 'supplier');
    $r = $good(app('supplier_payment', ['supplier_id' => $sup, 'direction' => 'in', 'amount' => 50, 'mode' => 'UPI', 'photos' => [$url]])); eq($n('supplier', (int) $r['id']), 1, 'received from a supplier');
    eq($good(app('ledger', ['id' => $cust]))['rows'][0]['photos'], 2, 'customer ledger'); eq(max(array_column($good(app('supplier_ledger', ['id' => $sup]))['rows'], 'photos')), 1, 'supplier ledger');
});
test('app: a bad photo never loses the payment; none is fine', function () use ($good, $cust) {
    $r = $good(app('payment', ['customer_id' => $cust, 'amount' => 10, 'photos' => ['data:image/png;base64,' . base64_encode('<?php x')]]));
    eq([str_contains($r['warn'], 'a photo was not'), $r['slip']['photos']], [true, []], 'warn');
    eq($good(app('payment', ['customer_id' => $cust, 'amount' => 10]))['warn'], '', 'older app');
});
test('app: see, add up to the limit, remove; wrong payment refused', function () use ($good, $url, $n, &$ids) {
    $r = $good(app('payment_photo_add', ['kind' => 'customer', 'id' => $ids['c'], 'photo' => $url])); eq(count($r['photos']), 3, 'added');
    eq(str_starts_with($good(app('payment_photo', ['kind' => 'customer', 'id' => $ids['c'], 'photo_id' => $r['photos'][0]['id']]))['photo'], 'data:image/jpeg;base64,'), true, 'full');
    eq(app('payment_photo', ['kind' => 'supplier', 'id' => $ids['s'], 'photo_id' => $r['photos'][0]['id']])['ok'], false, 'photo of another payment');
    for ($i = 0; $i < 2; $i++) $good(app('payment_photo_add', ['kind' => 'customer', 'id' => $ids['c'], 'photo' => $url]));
    eq(str_contains(app('payment_photo_add', ['kind' => 'customer', 'id' => $ids['c'], 'photo' => $url])['error'] ?? '', 'At most'), true, 'limit');
    eq(count($good(app('payment_photo_del', ['kind' => 'customer', 'id' => $ids['c'], 'photo_id' => $r['photos'][0]['id']]))['photos']), 4, 'removed');
    eq(app('payment_photo_add', ['kind' => 'customer', 'id' => 99999, 'photo' => $url])['ok'], false, 'no payment');
});
test('app: deleting a payment takes its photos', function () use ($good, $n, &$ids) {
    $good(app('delete_now', ['kind' => 'cpay', 'id' => $ids['c']])); eq([(int) scalar("SELECT COUNT(*) FROM customer_payments WHERE id = ?", [$ids['c']]), $n('customer', $ids['c'])], [0, 0], 'customer');
    eq($n('supplier', $ids['s']), 1, 'the others stay');
    $good(app('delete_now', ['kind' => 'spay', 'id' => $ids['s']])); eq($n('supplier', $ids['s']), 0, 'supplier');
});
test('website: pay forms with a photo, the photo page, remove, delete', function () use ($cust, $sup, $tmp, $n) {
    foreach ([['customer', 'customers', $cust, ['action' => 'collect', 'direction' => 'in'], 'delete_payment', 'payment_id'], ['customer', 'customers', $cust, ['action' => 'collect', 'direction' => 'out'], 'delete_payment', 'payment_id'],
              ['supplier', 'suppliers', $sup, ['action' => 'pay', 'direction' => 'out'], 'del_pay', 'pid']] as [$k, $dir, $party, $post, $del, $f]) {
        web("admin/$dir/view.php?id=$party", $post + ['amount' => '250', 'mode' => 'UPI', 'paid_on' => today(), 'note' => 'web'], ['pay_photos[0]' => "$tmp/p.jpg"]);
        [$c, $h] = web("admin/$dir/view.php?id=$party");   // (PHP's own server does not know the clean address it redirects to)
        $id = (int) scalar("SELECT MAX(id) FROM " . payment_files_table($k)); eq([$c, $n($k, $id)], [200, 1], "$k saved");
        eq([str_contains($h, "payment_photos?kind=$k&amp;id=$id") || str_contains($h, "payment_photos.php?kind=$k&amp;id=$id"), substr_count($h, 'doc_scan.js'), str_contains($h, 'data-doc')], [true, 1, true], "$k page");
        $p = "admin/party/payment_photos.php?kind=$k&id=$id"; [$c, $h] = web($p); eq([$c, str_contains($h, '250.00')], [200, true], 'photo page');
        $fid = (int) payment_files($k, $id)[0]['id']; [$c, $j] = web("$p&photo=$fid&thumb=1"); eq([$c, substr($j, 0, 2)], [200, "\xFF\xD8"], 'jpeg');
        web($p, ['action' => 'add'], ['pay_photos[0]' => "$tmp/p.jpg", 'pay_photos[1]' => "$tmp/p.jpg"]); eq($n($k, $id), 3, 'added');
        web($p, ['action' => 'del', 'file_id' => $fid]); eq($n($k, $id), 2, 'removed');
        web("admin/$dir/view.php?id=$party", ['action' => $del, $f => $id]); eq($n($k, $id), 0, 'deleted with the payment');
    }
});
test('website: every page with a document photo opens', function () use ($good, $cust, $sup, $item, $tmp, $n) {
    $b = $good(app('bill_save', ['type' => 'gst', 'customer_id' => $cust, 'mode' => 'Credit', 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 118, 'disc' => 0]]]));
    foreach (["admin/invoices/view.php?id={$b['id']}", 'admin/invoices/edit.php', 'admin/invoices/quick.php', "admin/customers/edit.php?id=$cust", "admin/suppliers/edit.php?id=$sup", 'admin/purchases/edit.php', 'admin/reminders/index.php?tab=todo'] as $p) {
        [$c, $h] = web($p); eq([$c, preg_match('/(Fatal error|Warning<|Notice<|Uncaught)/', $h)], [200, 0], $p);
        if (!str_contains($p, 'reminders')) eq([str_contains($h, 'data-doc'), substr_count($h, 'doc_scan.js')], [true, 1], $p);
    }
    web("admin/invoices/view.php?id={$b['id']}", ['action' => 'collect', 'amount' => '18', 'mode' => 'UPI', 'paid_on' => today()], ['pay_photos[0]' => "$tmp/p.jpg"]);
    eq($n('customer', (int) scalar("SELECT MAX(id) FROM customer_payments")), 1, 'collected on the bill');
});
test('before the database update (V068) payments work as before', function () use ($good, $cust, $sup, $url) {
    db()->exec('RENAME TABLE payment_files TO pf_off');
    try {
        eq($good(app('me'))['pay_photos'], 0, 'session');
        $r = $good(app('supplier_payment', ['supplier_id' => $sup, 'amount' => 5, 'photos' => [$url]])); eq([$r['slip']['photos'], $r['slip']['photo_rights']], [[], null], 'slip');
        $good(app('ledger', ['id' => $cust])); $good(app('delete_now', ['kind' => 'spay', 'id' => $r['id']]));
        [$c, $h] = web("admin/suppliers/view.php?id=$sup"); eq([$c, str_contains($h, 'pay_photos')], [200, false], 'page');
        web("admin/suppliers/view.php?id=$sup", ['action' => 'pay', 'direction' => 'out', 'amount' => '77']); eq((float) scalar("SELECT amount FROM supplier_payments ORDER BY id DESC LIMIT 1"), 77.0, 'web payment');
    } finally { db()->exec('RENAME TABLE pf_off TO payment_files'); }
});
if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/ token tok, cookie $cookie, customer $cust, supplier $sup\n"; for ($i = 0; $i < 900 && !is_file(sys_get_temp_dir() . '/vendhan_pp_stop'); $i++) sleep(1); @unlink(sys_get_temp_dir() . '/vendhan_pp_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
