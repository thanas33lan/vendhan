<?php
/**
 * A customer gives more than the new bill: the extra goes to the old balance (bill_extra_paid(), includes/customer_ledger.php).
 * App (admin/api/mobile.php) and website (admin/invoices/edit.php) on PHP's own server, throwaway database (dropped at the end).
 *
 *   php tests/bill_extra_paid.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_xp');
$tmp = sys_get_temp_dir() . '/vendhan_xp_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_xp');
$root->exec('CREATE DATABASE vendhan_test_xp CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_xp');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/customer_ledger.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_xp'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
$port = 8974;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_xp');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
$item = insert('items', ['name' => 'ENGINE OIL', 'part_number' => 'EO1', 'unit' => 'pcs', 'stock_qty' => 1000, 'sale_price' => 1000, 'gst_rate' => 0]);
$new = fn(float $due) => insert('customers', ['name' => 'CUST ' . uniqid(), 'state_code' => '33', 'opening_balance' => $due]);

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
function app(string $a, array $body = []): array
{
    global $port;
    $r = file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?a=$a", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Auth-Token: tok\r\n", 'content' => json_encode($body)]]));
    return json_decode((string) $r, true) ?? ['ok' => false, 'error' => 'NOT JSON: ' . substr((string) $r, 0, 400)];
}

web('admin/login.php', ['_csrf' => csrf(web('admin/login.php')), 'username' => 'owner', 'password' => 'pass1234']);


$tok = csrf(web('admin/invoices/quick.php'));
// one bill of 1000 with `paid` given; the two ways a bill is made
$ways = [
    'app' => fn(?int $c, $paid, $mode = 'Cash') => app('bill_save', ['type' => 'non_gst', 'customer_id' => $c, 'customer_name' => 'Walk', 'mode' => $mode, 'paid' => $paid, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 1000, 'disc' => 0]]]),
    'website' => fn(?int $c, $paid, $mode = 'Cash') => web('admin/invoices/edit.php', ['_csrf' => $tok, 'after' => 'quick', 'invoice_type' => 'non_gst', 'invoice_date' => today(), 'customer_id' => $c ?: '', 'customer_name' => 'Walk', 'payment_mode' => $mode,
        'paid_amount' => $paid, 'extra_discount' => 0, 'item_id' => [$item], 'pn' => ['EO1'], 'desc' => ['ENGINE OIL'], 'hsn' => [''], 'qty' => [1], 'rate' => [1000], 'disc' => [0], 'gst' => [0], 'set_price' => [''], 'serials' => ['']]),
];
$last = fn() => one("SELECT * FROM invoices ORDER BY id DESC LIMIT 1");
$pays = fn(int $c) => array_map('floatval', array_column(all("SELECT amount FROM customer_payments WHERE customer_id = ? ORDER BY id", [$c]), 'amount'));
foreach ($ways as $w => $bill) {
    test("$w: due 4000, bill 1000, 2000 given → balance 3000", function () use ($bill, $new, $last, $pays) {
        $c = $new(4000); $r = $bill($c, 2000, 'UPI'); $i = $last();
        eq([(int) $i['customer_id'], (float) $i['paid_amount'], $i['status']], [$c, 1000, 'paid'], 'bill ' . json_encode($r));
        eq([$pays($c), customer_balance($c)], [[1000.0], 3000]);
        eq(scalar("SELECT mode FROM customer_payments WHERE customer_id = ?", [$c]), 'UPI');
        if (is_array($r)) eq([$r['balance'], $r['paid'], count($r['notes'])], [3000, 1000, 1]);
    });
    test("$w: 20000 given → all 5000 settled, no false advance", function () use ($bill, $new, $pays) {
        $c = $new(4000); $r = $bill($c, 20000);
        eq([$pays($c), customer_balance($c)], [[4000.0], 0]);
        if (is_array($r)) eq(str_contains($r['notes'][1], '15,000'), true, json_encode($r['notes'], JSON_UNESCAPED_UNICODE));
    });
    test("$w: exact, part paid, credit and walk-in as before", function () use ($bill, $new, $last, $pays) {
        foreach ([[1000, 'Cash', 4000], [400, 'Cash', 4600], [0, 'Credit', 5000]] as [$p, $m, $left]) { $c = $new(4000); $bill($c, $p, $m); eq([$pays($c), customer_balance($c)], [[], $left], "$p $m"); }
        $n = (int) scalar("SELECT COUNT(*) FROM customer_payments"); $bill(null, 2000);
        eq([(float) $last()['paid_amount'], (int) scalar("SELECT COUNT(*) FROM customer_payments")], [1000, $n], 'walk-in');
    });
    test("$w: no old due: the extra is change, not an advance", function () use ($bill, $new, $pays) { $c = $new(0); $bill($c, 2000); eq([$pays($c), customer_balance($c)], [[], 0]); });
}
test('app: amount left empty = paid in full', function () use ($ways, $new) { $c = $new(500); $ways['app']($c, ''); eq(customer_balance($c), 500); });
test('editing a bill never books the extra twice', function () use ($ways, $new, $pays, $item) {
    $c = $new(4000); $id = $ways['app']($c, 2000)['id'];
    $r = app('bill_update', ['id' => $id, 'mode' => 'Cash', 'paid' => 2000, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 1000, 'disc' => 0]]]);
    eq([$r['ok'], $pays($c), customer_balance($c), count($r['notes'])], [true, [1000.0], 3000, 1]);
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
