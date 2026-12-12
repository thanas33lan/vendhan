<?php
/**
 * Two-panel bulk picker (includes/assign_list.php, admin/api/assign_list.php): recently used first, saving what a login sees
 * (Settings → Users) and the customers of a route in bulk, past PHP's 1000-field limit. Runs the website on PHP's own server
 * against a throwaway database (dropped at the end).
 *
 *   php tests/assign_bulk.php            (--keep: leave the server running for a look in the browser; touch /tmp/vendhan_ab_stop ends it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_ab');
$tmp = sys_get_temp_dir() . '/vendhan_ab_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_ab');
$root->exec('CREATE DATABASE vendhan_test_ab CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_ab');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/assign_list.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_ab'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
$port = 8972;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_ab');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$ravi = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'staff']);
$c = [];
foreach (['ALPHA', 'BETA', 'GAMMA', 'DELTA', 'OLD ONE'] as $n) $c[$n] = insert('customers', ['name' => $n, 'phone' => '98' . strlen($n), 'active' => $n === 'OLD ONE' ? 0 : 1]);
$s1 = insert('suppliers', ['name' => 'AAA SUP']); $s2 = insert('suppliers', ['name' => 'ZED SUP']);
$root->exec("INSERT INTO items (name, part_number) VALUES " . implode(',', array_map(fn($i) => "('PRODUCT " . sprintf('%04d', $i) . "', 'P$i')", range(1, 1500))));
$items = array_map('intval', array_column(all("SELECT id FROM items ORDER BY id"), 'id'));
insert('customer_payments', ['customer_id' => $c['GAMMA'], 'amount' => 10, 'paid_on' => '2026-11-20']);
insert('customer_payments', ['customer_id' => $c['BETA'], 'amount' => 10, 'paid_on' => '2026-12-01']);
$pur = insert('purchases', ['supplier_id' => $s2, 'bill_no' => 'X1', 'bill_date' => '2026-12-02']);
insert('purchase_items', ['purchase_id' => $pur, 'item_id' => $items[700], 'qty' => 1]);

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
$mapped = fn(string $t) => array_map('intval', array_column(all("SELECT party_id FROM user_parties WHERE user_id = ? AND party_type = ? ORDER BY party_id", [$ravi, $t]), 'party_id'));

web('admin/login.php', ['_csrf' => csrf(web('admin/login.php')), 'username' => 'owner', 'password' => 'pass1234']);
$page = web('admin/settings/index.php'); $tok = csrf($page);

test('recently used first, then by name; switched off only when already assigned', function () use ($c, $s2, $items) {
    eq(array_column(assign_rows('customer'), 'name'), ['BETA', 'GAMMA', 'ALPHA', 'DELTA']);
    eq(count(assign_rows('customer', [$c['OLD ONE']])), 5);
    eq(assign_rows('supplier')[0]['id'], $s2);
    eq(assign_rows('item')[0]['id'], $items[700]);
});
test('the list of a login', function () use ($ravi, $uid) {
    $r = json_decode(web("admin/api/assign_list.php?user=$ravi"), true);
    eq([$r['ok'], array_keys($r['kinds']), count($r['kinds']['item']['rows'])], [true, ['customer', 'supplier', 'item'], 1500]);
    eq(json_decode(web("admin/api/assign_list.php?user=$uid"), true)['ok'], false, 'the owner is never limited');
});
test('1500 products saved at once', function () use ($ravi, $tok, $items, $c, $s1, $mapped) {
    web('admin/settings/index.php', ['_csrf' => $tok, 'action' => 'user_parties', 'id' => $ravi, 'party_scope' => 1, 'item_scope' => 1,
        'customers' => $c['ALPHA'] . ',' . $c['OLD ONE'], 'suppliers' => $s1, 'items' => implode(',', $items)]);
    eq([count($mapped('item')), $mapped('customer'), $mapped('supplier')], [1500, [$c['ALPHA'], $c['OLD ONE']], [$s1]]);
});
test('a list that was not sent stays; an empty one is cleared', function () use ($ravi, $tok, $mapped) {
    web('admin/settings/index.php', ['_csrf' => $tok, 'action' => 'user_parties', 'id' => $ravi, 'party_scope' => 1, 'item_scope' => 1, 'suppliers' => '']);
    eq([count($mapped('item')), count($mapped('customer')), $mapped('supplier')], [1500, 2, []]);
});
test('route: stops in one field, in order, with their radius; a broken field changes nothing', function () use ($tok, $c) {
    $send = fn($id, $stops) => web('admin/route/routes.php', ['_csrf' => $tok, 'action' => 'route_save', 'id' => $id, 'name' => 'Surandai', 'active' => 1, 'stops' => $stops]);
    $send(0, json_encode([[$c['DELTA'], ''], [$c['ALPHA'], '150']]));
    $rid = (int) scalar("SELECT id FROM routes WHERE name = 'Surandai'");
    $now = fn() => array_map(fn($r) => [(int) $r['customer_id'], $r['radius_m']], all("SELECT customer_id, radius_m FROM route_customers WHERE route_id = ? ORDER BY seq", [$rid]));
    eq($now(), [[$c['DELTA'], null], [$c['ALPHA'], 150]]);
    $send($rid, '[[1,');
    eq(count($now()), 2, 'after a broken field');
});
test('only who may manage logins / routes gets the lists', function () use (&$jar) {
    $jar = [];
    foreach (['user=1', 'route=1'] as $q) eq(json_decode(web("admin/api/assign_list.php?$q"), true)['ok'] ?? false, false, $q);
});

echo "\n$pass passed, $fail failed\n";
if (in_array('--keep', $argv, true)) { $f = sys_get_temp_dir() . '/vendhan_ab_stop'; echo "http://127.0.0.1:$port/admin/login.php  owner / pass1234, login $ravi — touch $f to stop\n"; for ($i = 0; $i < 600 && !is_file($f); $i++) sleep(1); @unlink($f); }
exit($fail ? 1 : 0);
