<?php
/**
 * Bill date chosen in the app (1.48): new GST / cash bills on an earlier day, late bills for a filed GST month, changing the
 * date of a saved bill. Runs admin/api/mobile.php on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/app_bill_date.php            (--keep: leave the server running for a look in the browser; Enter stops it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_bd');
$tmp = sys_get_temp_dir() . '/vendhan_bd_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_bd');
$root->exec('CREATE DATABASE vendhan_test_bd CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_bd');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_bd'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
$port = 8971;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_bd');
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
$bill = fn(array $x = []) => $x + ['type' => 'gst', 'customer_id' => $cust, 'mode' => 'Cash', 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 118, 'disc' => 0]]];
$date = fn(int $id) => scalar("SELECT invoice_date FROM invoices WHERE id = ?", [$id]);
$yday = date('Y-m-d', strtotime('-1 day')); $tomorrow = date('Y-m-d', strtotime('+1 day'));
$fy = substr(fin_year_full(today()), 0, 4) . '-04-01';                       // first day of this financial year
$sameFy = $yday >= $fy;                                                    // (false only on 1 April)

test('new GST and cash bills: today without a date, the chosen day with one, never the future', function () use ($good, $bill, $date, $yday, $tomorrow) {
    eq($date($good(app('bill_save', $bill()))['id']), today(), 'no date');
    $r = $good(app('bill_save', $bill(['date' => $yday]))); eq([$date($r['id']), $r['date']], [$yday, $yday], 'GST');
    eq($date($good(app('bill_save', $bill(['type' => 'non_gst', 'date' => $yday])))['id']), $yday, 'cash');
    eq(app('bill_save', $bill(['date' => $tomorrow]))['error'] ?? '', 'The bill date is in the future.', 'future');
});
test('walk-in GST bill on an earlier day joins that day\'s day bill; its date cannot be changed', function () use ($good, $bill, $direct, $yday, $sameFy) {
    $r = $good(app('bill_save', $bill(['customer_id' => $direct, 'date' => $yday])));
    eq($r['receipt'], true, 'receipt');
    eq(scalar("SELECT d.bill_date FROM day_bills d JOIN invoices i ON i.day_bill_id = d.id WHERE i.id = ?", [$r['id']]), $yday, 'day bill date');
    eq((bool) $good(app('bill_edit', ['id' => $r['id']]))['bill']['date_lock'], true, 'locked in the app');
    $u = app('bill_update', $bill(['id' => $r['id'], 'date' => today()])); eq(str_contains($u['error'] ?? '', 'day bill'), true, 'refused: ' . json_encode($u));
});
test('editing: the date moves, number and stock stay; no date sent (older app) keeps it', function () use ($good, $bill, $date, $yday, $tomorrow, $item, $fy, $sameFy) {
    foreach (['gst', 'non_gst'] as $t) {
        $r = $good(app('bill_save', $bill(['type' => $t])));
        $stock = scalar("SELECT stock_qty FROM items WHERE id = ?", [$item]);
        $e = $good(app('bill_edit', ['id' => $r['id']]))['bill']; eq([$e['date'], $e['date_lock'], $e['date_min']], [today(), null, $t === 'gst' ? $fy : ''], 'edit data');
        if (!$sameFy) continue;
        $u = $good(app('bill_update', $bill(['id' => $r['id'], 'date' => $yday]))); eq([$date($r['id']), $u['no']], [$yday, $r['no']], "$t moved");
        $good(app('bill_update', $bill(['id' => $r['id']]))); eq($date($r['id']), $yday, "$t kept");
        eq(scalar("SELECT stock_qty FROM items WHERE id = ?", [$item]), $stock, 'stock');
        eq(app('bill_update', $bill(['id' => $r['id'], 'date' => $tomorrow]))['ok'], false, 'future');
    }
    $r = $good(app('bill_save', $bill()));
    $u = app('bill_update', $bill(['id' => $r['id'], 'date' => date('Y-m-d', strtotime("$fy -1 day"))])); eq(str_contains($u['error'] ?? '', 'belongs to the year'), true, 'other year: ' . json_encode($u));
});
test('a filed GST month: a new bill there is a late bill; no saved bill moves in or out', function () use ($good, $bill, $date) {
    $last = date('Y-m-d', strtotime('last day of previous month'));
    $old = $good(app('bill_save', $bill(['date' => $last]))); $now = $good(app('bill_save', $bill()));
    save_setting('gst_filed_upto', substr($last, 0, 7));
    eq($good(app('bill_start'))['dates']['filed'], substr($last, 0, 7), 'the app knows');
    $r = $good(app('bill_save', $bill(['date' => $last])));
    eq((bool) preg_match('/LT\d{3}$/', $r['no']), true, 'late number ' . $r['no']);
    eq([$date($r['id']), scalar("SELECT gst_period FROM invoices WHERE id = ?", [$r['id']])], [$last, date('Y-m')], 'date and GST month');
    eq(app('bill_update', $bill(['id' => $old['id'], 'date' => today()]))['ok'], false, 'out of the filed month');
    eq(app('bill_update', $bill(['id' => $now['id'], 'date' => $last]))['ok'], false, 'into the filed month');
    $good(app('bill_update', $bill(['id' => $old['id'], 'date' => $last])));   // other changes on it still save
    $c = $good(app('bill_save', $bill(['type' => 'non_gst', 'date' => $last]))); eq(str_contains($c['no'], 'LT'), false, 'a cash bill is never late');
    q("DELETE FROM settings WHERE k = 'gst_filed_upto'");
});
test('customer payment: an earlier day is kept, the future is refused', function () use ($good, $cust, $yday, $tomorrow) {
    $r = $good(app('payment', ['customer_id' => $cust, 'amount' => 50, 'mode' => 'Cash', 'paid_on' => $yday]));
    eq(scalar("SELECT paid_on FROM customer_payments WHERE id = ?", [$r['id']]), $yday);
    eq(app('payment', ['customer_id' => $cust, 'amount' => 50, 'mode' => 'Cash', 'paid_on' => $tomorrow])['ok'], false, 'future');
});

test('the photo crop of the website and the app is the same file', fn() => eq(md5_file(__DIR__ . '/../assets/js/photo_crop.js'), md5_file(__DIR__ . '/../mobile/www/crop.js'), 'copy one over the other'));

if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/ token tok, customer $cust, supplier $sup, item $item\n"; for ($i = 0; $i < 600 && !is_file(sys_get_temp_dir() . '/vendhan_bd_stop'); $i++) sleep(1); @unlink(sys_get_temp_dir() . '/vendhan_bd_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
