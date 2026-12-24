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

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_xp'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', ''); define('BILL_STORAGE_DIR', " . var_export("$tmp/pbills", true) . ');'); mkdir("$tmp/pbills", 0700);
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
    'app' => fn(?int $c, $paid, $mode = 'Cash', $for = 'bill') => app('bill_save', ['paid_for' => $for, 'type' => 'non_gst', 'customer_id' => $c, 'customer_name' => 'Walk', 'mode' => $mode, 'paid' => $paid, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 1000, 'disc' => 0]]]),
    'website' => fn(?int $c, $paid, $mode = 'Cash', $for = 'bill') => web('admin/invoices/edit.php', ['paid_for' => $for, '_csrf' => $tok, 'after' => 'quick', 'invoice_type' => 'non_gst', 'invoice_date' => today(), 'customer_id' => $c ?: '', 'customer_name' => 'Walk', 'payment_mode' => $mode,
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

foreach ($ways as $w => $bill) test("$w: money for the old dues", function () use ($bill, $new, $last, $pays) {
    foreach ([[2000, 0, 'unpaid', [2000.0], 3000, 'Credit'], [4400, 400, 'partial', [4000.0], 600, 'UPI'], [9000, 1000, 'paid', [4000.0], 0, 'UPI']] as [$given, $onBill, $st, $p, $left, $m]) {
        $c = $new(4000); $bill($c, $given, 'UPI', 'old'); $i = $last();
        eq([(float) $i['paid_amount'], $i['status'], $i['payment_mode'], $pays($c), customer_balance($c)], [$onBill, $st, $m, $p, $left], "given $given");
        eq(scalar("SELECT mode FROM customer_payments WHERE customer_id = ?", [$c]), 'UPI');
    }
    $c = $new(0); $bill($c, 600, 'Cash', 'old'); eq([(float) $last()['paid_amount'], $pays($c)], [600, []], 'no old dues: on the bill');
    $c = $new(4000); $bill($c, 500, 'Credit', 'old'); if (customer_balance($c) != 4500 && customer_balance($c) != 5000) throw new Exception('credit ' . customer_balance($c));
});
test('ledger: paid at billing can be changed (app)', function () use ($ways, $new, $last, $pays) {
    $c = $new(4000); $id = $ways['app']($c, 1000, 'Cash')['id'];
    $L = app('ledger', ['id' => $c]); eq([$L['edit_ok'], count(array_filter($L['rows'], fn($r) => $r['type'] === 'paid_at_bill'))], [true, 1]);
    $b = app('bill_paid', ['id' => $id])['bill']; eq([$b['paid'], $b['max'], $b['old'], $b['mode'], $b['locked']], [1000, 1000, 4000, 'Cash', '']);
    $r = app('bill_paid_update', ['id' => $id, 'amount' => '600', 'mode' => 'Bank', 'for' => 'bill']); $i = $last();
    eq([$r['ok'], $r['balance'], (float) $i['paid_amount'], $i['payment_mode'], $i['status']], [true, 4400, 600, 'Bank Transfer', 'partial']);
    eq(app('bill_paid_update', ['id' => $id, 'amount' => '1500', 'mode' => 'Cash'])['ok'], false, 'more than the bill');
    eq(app('bill_paid_update', ['id' => $id, 'amount' => '', 'mode' => 'Cash'])['ok'], false, 'empty');
    $r = app('bill_paid_update', ['id' => $id, 'amount' => '600', 'mode' => 'UPI', 'for' => 'old']); $i = $last();
    eq([$r['balance'], (float) $i['paid_amount'], $i['status'], $pays($c)], [4400, 0, 'unpaid', [600.0]], 'moved to the old dues: same balance');
    $c2 = $new(0); $id2 = $ways['app']($c2, 400)['id']; eq(app('bill_paid_update', ['id' => $id2, 'amount' => 400, 'for' => 'old'])['ok'], false, 'no old dues');
    q("INSERT INTO customer_payments (customer_id, invoice_id, amount, mode, paid_on) VALUES (?, ?, 500, 'Cash', CURDATE())", [$c2, $id2]);
    eq([app('bill_paid', ['id' => $id2])['bill']['max'], app('bill_paid_update', ['id' => $id2, 'amount' => 600])['ok'], app('bill_paid_update', ['id' => $id2, 'amount' => 500])['balance']], [500, false, 0]);
});
test('ledger: ✎ on the website, customer and supplier', function () use ($ways, $new, $last, $pays) {
    global $tok;
    $c = $new(4000); $ways['website']($c, 1000); $id = (int) $last()['id'];
    $h = web("admin/customers/view.php?id=$c"); eq([substr_count($h, 'data-ua-payedit'), str_contains($h, 'id="uaPayEdit"'), str_contains($h, 'Fatal')], [1, true, false]);
    web("admin/customers/view.php?id=$c", ['_csrf' => $tok, 'action' => 'edit_bill_paid', 'payment_id' => $id, 'amount' => '1,000', 'mode' => 'UPI', 'for' => 'old']);
    eq([(float) $last()['paid_amount'], $pays($c), customer_balance($c)], [0, [1000.0], 4000]);
    $pid = (int) scalar("SELECT id FROM customer_payments WHERE customer_id = ?", [$c]);
    web("admin/customers/view.php?id=$c", ['_csrf' => $tok, 'action' => 'edit_payment', 'payment_id' => $pid, 'amount' => 800, 'mode' => 'Cash', 'paid_on' => today(), 'bill_id' => $id]);
    eq([$pays($c), customer_balance($c), $last()['status']], [[800.0], 4200, 'partial']);
    $o = $new(0); web("admin/customers/view.php?id=$o", ['_csrf' => $tok, 'action' => 'edit_payment', 'payment_id' => $pid, 'amount' => 1, 'mode' => 'Cash', 'paid_on' => today()]);
    eq($pays($c), [800.0], "another customer's page cannot change it");
    $s = insert('suppliers', ['name' => 'Sup']); $sp = insert('supplier_payments', ['supplier_id' => $s, 'amount' => 300, 'mode' => 'Cash', 'paid_on' => today()]);
    $h = web("admin/suppliers/view.php?id=$s"); eq([substr_count($h, 'data-ua-payedit'), str_contains($h, 'id="uaPayEdit"')], [1, true]);
    web("admin/suppliers/view.php?id=$s", ['_csrf' => $tok, 'action' => 'edit_payment', 'payment_id' => $sp, 'amount' => 350, 'mode' => 'UPI', 'paid_on' => today()]);
    eq((float) scalar("SELECT amount FROM supplier_payments WHERE id = ?", [$sp]), 350);
});
test('purchase: payment photo and the supplier\'s bill', function () use ($item) {
    $g = imagecreatetruecolor(800, 1000); ob_start(); imagejpeg($g); $ph = 'data:image/jpeg;base64,' . base64_encode(ob_get_clean());
    $s = insert('suppliers', ['name' => 'Sup 2']);
    $P = ['supplier_id' => $s, 'mode' => 'UPI', 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 100, 'gst' => 0]]];
    $n = fn() => (int) scalar("SELECT COUNT(*) FROM payment_files WHERE kind = 'supplier'");
    $r = app('purchase_save', $P + ['paid' => 40, 'photos' => [$ph]]); eq([$r['ok'], $r['warn'], $n()], [true, '', 1], json_encode($r));
    $r2 = app('purchase_bill_save', ['id' => $r['id'], 'file' => $ph]); eq([$r2['ok'], $r2['bill']['has']], [true, true], json_encode($r2));
    $r2 = app('purchase_bill_save', ['id' => $r['id'], 'file' => $ph, 'add' => 1]); eq([count($r2['bill']['files']), str_starts_with($r2['bill']['files'][0]['thumb'], 'data:image/jpeg')], [2, true], 'app 1.69.1: two files');
    $f = $r2['bill']['files'][0]['id']; eq(str_starts_with((string) app('purchase_bill', ['id' => $r['id'], 'file_id' => $f])['pic'], 'data:image/jpeg'), true);
    eq(array_column(app('purchase_bill_remove', ['id' => $r['id'], 'file_id' => $f])['bill']['files'], 'id'), [$r2['bill']['files'][1]['id']]);
    eq(app('purchase_bill_remove', ['id' => $r['id']])['ok'], true);   // its file goes too
    $u = app('purchase_update', ['id' => $r['id'], 'mode' => 'UPI', 'paid' => 50, 'photos' => [$ph], 'lines' => $P['lines']]); eq([$u['ok'], $n()], [true, 2], json_encode($u));
    app('purchase_update', ['id' => $r['id'], 'mode' => 'UPI', 'paid' => 0, 'lines' => $P['lines']]); eq($n(), 0, 'the payment is gone, its photos too');
    $r = app('purchase_save', $P + ['paid' => 0, 'photos' => [$ph]]); eq([$r['ok'], $n()], [true, 0]);
    $h = web('admin/purchases/edit.php'); eq([str_contains($h, 'name="bill_files[]"'), str_contains($h, 'pay_photos[]'), substr_count($h, 'doc_scan.js'), str_contains($h, 'Fatal')], [true, true, 1, false]);
    $h = web('admin/purchases/view.php?id=' . $r['id']); eq([str_contains($h, 'name="bill_files[]"'), str_contains($h, 'Fatal'), str_contains($h, 'Warning')], [true, false, false]);
});
test('app: sharing a bill or a payment receipt: the customer\'s chat, or no number when switched off', function () use ($ways, $item) {
    $c = insert('customers', ['name' => 'WITH PHONE', 'phone' => '9000000011', 'whatsapp' => '9000000011', 'state_code' => '33', 'opening_balance' => 500]);
    $id = $ways['app']($c, 1500)['id'];
    foreach (['919000000011' => null, '' => 0] as $want => $direct) {
        $want = (string) $want; if ($direct !== null) app('msg_templates_save', ['wm' => ['direct' => 0]]);
    foreach (['', 'receipt'] as $fmt) foreach (['en', 'ta'] as $l) { $r = app('bill_share', ['id' => $id, 'fmt' => $fmt, 'lang' => $l]); eq([$r['ok'], $r['phone'], $r['url'] !== '', $r['text'] !== ''], [true, $want, true, true], json_encode($r)); eq(substr(file_get_contents(preg_replace('~^https?://[^/]+/~', "http://127.0.0.1:{$GLOBALS['port']}/", $r['url'])), 0, 4), '%PDF'); }
    $r = app('customer_slip', ['id' => scalar("SELECT id FROM customer_payments WHERE customer_id = ?", [$c])]); eq([$r['ok'], $r['slip']['wa'], $r['slip']['customer']], [true, $want, 'WITH PHONE'], json_encode($r));
    }
    eq(app('me')['wa_msg']['direct'], false); app('msg_templates_save', ['wm' => ['zeros' => 0]]); eq(app('me')['wa_msg']['direct'], false, 'an older app does not change it');
    app('msg_templates_save', ['wm' => ['direct' => 1]]); eq(app('me')['wa_msg']['direct'], true);
    require_once __DIR__ . '/../includes/wa_messages.php'; save_setting('wa_msgs', ''); foreach (['98765 43210' => '919876543210', '+91 98765 43210' => '919876543210', '09876543210' => '919876543210', '0452 2345678' => '', '4522345678' => '', '' => '', '+94 77 123 4567' => '94771234567'] as $n => $w) eq(wa_chat_phone((string) $n), $w, "number $n");
});
save_setting('langs_on', '["ta"]');
test('WhatsApp: old balance + today\'s bill = subtotal, − collection = balance', function () use ($ways, $new, $item) {
    $txt = fn($id, $l = 'en') => app('bill_share', ['id' => $id, 'fmt' => 'receipt', 'lang' => $l])['text'];
    foreach (['bill', 'old'] as $for) {   // whichever the money was for, the message is the same
        $c = $new(4000); $r = $ways['app']($c, 2000, 'UPI', $for); $t = $txt($r['id']);
        eq([$r['acct']['old'], $r['acct']['sub'], $r['acct']['got'], $r['acct']['balance'], $r['acct']['now']], [4000, 5000, 2000, 3000, 3000], "acct $for");
        eq(str_contains(preg_replace('/ \(RC-[^)]*\)/', '', $t, 1), "Old balance: Rs. 4,000\nToday's bill: Rs. 1,000\n--------------------\nSubtotal: Rs. 5,000\nPaid: - Rs. 2,000\n--------------------\n*Balance: Rs. 3,000*"), true, $t);
        eq(str_contains($txt($r['id'], 'ta'), 'முந்தைய நிலுவை: Rs. 4,000'), true, 'ta');
    }
    $r2 = $ways['app']($c, 500); eq([$r2['acct']['old'], $r2['acct']['got'], $r2['acct']['balance']], [3000, 500, 3500], 'second bill the same day');
    $t = $txt($r['id']); eq([str_contains($t, "\nBalance: Rs. 3,000\n"), str_contains($t, '*Balance today (all bills): Rs. 3,500*')], [true, true], "the first one sent again: $t");
    app('payment', ['customer_id' => $c, 'amount' => 100, 'invoice_id' => $r2['id']]); $a = app('bill', ['id' => $r2['id']])['bill']['acct']; eq([$a['old'], $a['got'], $a['balance'], $a['now']], [3000, 600, 3400, 3400], 'collected later on the bill');
    $c = $new(0); $r = $ways['app']($c, 0, 'Credit'); $t = $txt($r['id']); eq([str_contains($t, 'Old'), str_contains($t, 'Subtotal'), str_contains($t, 'Paid:'), str_contains($t, '*Balance: Rs. 1,000*')], [false, false, false, true], $t);
    $c = $new(-300); $r = $ways['app']($c, 0, 'Credit'); $t = $txt($r['id']); eq([str_contains($t, 'Old advance: - Rs. 300'), str_contains($t, '*Balance: Rs. 700*')], [true, true], $t);
    $ways['app'](null, 1000); $t = $txt($last = (int) scalar("SELECT MAX(id) FROM invoices")); eq([str_contains($t, 'Dear Customer'), str_contains($t, 'This bill due: Rs. 0'), str_contains($t, 'Old')], [true, true, false], $t);
});
test('one message for bill and payment: opening balance, both numbers', function () use ($ways, $item) {   // old 1,500 + bill 2,500 = 4,000, gave 2,000, balance 2,000
    foreach (['bill', 'old'] as $for) {
        $c = insert('customers', ['name' => 'OPENING', 'opening_balance' => 3000]); $r = $ways['app']($c, 2000, 'Cash', $for);   // the test bill is 1,000
        $b = one("SELECT * FROM invoices WHERE id = ?", [$r['id']]); $ids = array_column(all("SELECT id FROM customer_payments WHERE customer_id = ?", [$c]), 'id');
        $want = implode(', ', [...((float) $b['paid_amount'] > 0 ? ['RC-B' . $b['id']] : []), ...array_map(fn($i) => 'RC-' . $i, $ids)]);
        foreach (['en', 'ta'] as $l) {
            $t = app('bill_share', ['id' => $r['id'], 'fmt' => 'receipt', 'lang' => $l])['text']; eq([str_contains($t, "2,000 ($want)\n"), str_contains($t, ' ' . $b['invoice_no'] . ' ')], [true, true], $t);
        }
        eq([$r['acct']['old'], $r['acct']['sub'], $r['acct']['got'], $r['acct']['balance'], $r['acct']['rc']], [3000, 4000, 2000, 2000, $want]);
        $s = app('account_slip', ['type' => 'customer', 'id' => $c, 'from' => today(), 'to' => today()]);
        if ((float) $b['paid_amount'] > 0 && $s['ok']) eq(str_contains(json_encode($s), '"voucher":"RC-B' . $b['id'] . '"'), true, json_encode($s));
    }
    $c = insert('customers', ['name' => 'CREDIT', 'opening_balance' => 10]); $r = $ways['app']($c, 0, 'Credit'); eq($r['acct']['rc'], '');
});
require_once __DIR__ . '/../includes/wa_messages.php';
test('WhatsApp messages: each one on / off, its parts, own line (app and website)', function () use ($ways, $new, $tok) {
    $c = $new(4000); $id = $ways['app']($c, 2000)['id']; $txt = fn() => app('bill_share', ['id' => $id, 'fmt' => 'receipt', 'lang' => 'en'])['text'];
    save_setting('due_msg', 'Hello {name}, please pay Rs.{amount}. {company}'); $f = app('msg_templates'); eq([array_column($f['kinds'], 'key'), min(array_column($f['kinds'], 'on'))], [array_values(array_filter(array_keys(WA_MSGS), fn($k) => !wa_msg_hidden($k))), true], json_encode($f)); eq(array_keys(array_filter(array_column($f['kinds'], 'sample', 'key'), fn($x) => strlen($x) < 20)), [], 'every message has an example');
    $all = fn(string $k) => array_fill_keys(array_column(array_column($f['kinds'], null, 'key')[$k]['parts'], 'key'), 1);
    $r = app('msg_templates_save', ['wm' => ['bill' => ['on' => 1, 'p' => ['old' => 0, 'thanks' => 0] + $all('bill'), 'foot' => 'Open till 9 PM']]]);
    $t = $txt(); eq([str_contains($t, 'Old balance'), str_contains($t, 'Thank you for'), str_contains($t, 'Bill total: Rs. 1,000'), str_ends_with($t, 'Open till 9 PM'), $r['wa_msg']['collection']['on']], [false, false, true, true, true], $t);
    app('msg_templates_save', ['wm' => ['bill' => ['on' => 0, 'p' => $all('bill')]]]); $r = app('bill_share', ['id' => $id, 'lang' => 'en']); eq([$r['ok'], $r['text'], $r['url'] !== ''], [true, '', true], 'off: the file goes alone'); eq(app('me')['wa_msg']['bill']['on'], false, 'session');
    app('msg_templates_save', ['wm' => ['zeros' => 1, 'bill' => ['on' => 1, 'p' => $all('bill')]]]); eq(str_contains($txt(), 'Old balance: Rs. 4,000.00'), true, '.00 switched on');
    $h = web('admin/settings/index.php'); eq([substr_count($h, 'class="form-check-input js-wm"'), str_contains($h, 'Fatal')], [count($f['kinds']), false], 'settings page'); if (getenv('KEEP_HTML')) file_put_contents(getenv('KEEP_HTML'), $h);
    web('admin/settings/index.php', ['_csrf' => $tok, 'action' => 'messages', 'due_msg' => 'Pay {amount}', 'wm' => ['bill' => ['on' => 1, 'p' => $all('bill'), 'foot' => ''], 'collection' => ['on' => 1, 'p' => ['greet' => 1]], 'reminder' => ['on' => 0]]]);
    $m = app('me')['wa_msg']; eq([$m['bill']['on'], $m['collection']['p']['old'], $m['collection']['p']['greet'], $m['statement']['on'], $m['reminder']['on']], [true, false, true, true, false], 'website');
    foreach (["admin/invoices/view.php?id=$id", "admin/customers/view.php?id=$c", 'admin/reminders/index.php'] as $u) eq(preg_match('/Fatal error|Warning: |Uncaught/', web($u)), 0, $u);
    q("UPDATE customers SET phone = '9000000012' WHERE id = ?", [$c]); eq(app('due_text', ['id' => $c, 'lang' => 'en'])['text'], '', 'reminder off');
});
test('product photos: download on the website and in the app', function () use ($tmp) {
    require_once __DIR__ . '/../includes/item_photos.php';
    $i = insert('items', ['part_number' => 'PH1', 'name' => 'PHOTO ITEM', 'stock_qty' => 1]); $none = insert('items', ['part_number' => 'PH2', 'name' => 'NO PHOTO', 'stock_qty' => 1]);
    $f = tempnam(sys_get_temp_dir(), 'xph'); $im = imagecreatetruecolor(60, 40); imagepng($im, $f);
    $up = function () use ($i, $f, $tmp) { eq(item_photo_add($i, $f), null); foreach (item_photos($i) as $x) { @mkdir(dirname("$tmp/site/{$x['file']}"), 0700, true); copy(APP_ROOT . '/' . $x['file'], "$tmp/site/{$x['file']}"); } };   // the test site is a copy
    $up(); $one = web("admin/items/photos.php?id=$i"); $up(); unlink($f);
    eq([getimagesizefromstring($one)['mime'] ?? '', substr(web("admin/items/photos.php?id=$i"), 0, 2), substr(web('admin/items/photos.php'), 0, 2)], ['image/jpeg', 'PK', 'PK']);
    $r = app('item_photo_get', ['id' => $i]); eq([count($r['photos']), $r['photos'][1]['name'], str_starts_with($r['photos'][0]['data'], 'data:image/jpeg;base64,/9j/')], [2, 'PHOTO ITEM (2).jpg', true]);
    $p = item_photos($i)[1]; eq(count(app('item_photo_get', ['id' => $i, 'photo_id' => $p['id']])['photos']), 1); eq(!empty(app('item_photo_get', ['id' => $none])['ok']), false);
    foreach (["admin/items/view.php?id=$i", 'admin/items/index.php'] as $u) { $h = web($u); eq([str_contains($h, 'admin/items/photos'), preg_match('/Fatal error|Warning: |Uncaught/', $h)], [true, 0], $u); }
    item_photos_drop($i);
});
test('WhatsApp messages to suppliers, quotation, credit note, QR: parts and on / off', function () {
    require_once __DIR__ . '/../includes/stock_ops.php';
    $sl = ['supplier' => 'S', 'no' => 'SP-1', 'date' => today(), 'time' => '', 'amount' => 20, 'in' => false, 'mode' => 'Cash', 'bill_no' => '', 'before' => 50, 'balance' => 30];
    $pay = fn() => supplier_payment_slip_text($sl, 'Shop'); $was = setting('wa_msgs', '');
    $set = function (string $k, int $on, array $off = []) { $p = array_fill_keys(array_keys(WA_MSGS[$k][2]), 1); foreach ($off as $o) $p[$o] = 0; wa_msg_save([$k => ['on' => $on, 'p' => $p, 'foot' => '']]); };
    eq(substr_count($pay(), "\n"), 6, $pay());
    $set('supplier', 1, ['old', 'no']); eq([str_contains($pay(), 'Old '), str_contains($pay(), 'SP-1'), str_contains($pay(), 'Now ')], [false, false, true], $pay());
    $set('supplier', 0); eq([$pay(), supplier_payment_slip_text($sl, 'Shop', 'ta')], ['', ''], 'off');
    $q = fn() => quote_wa_text('Ravi', 'quotation', 'Q1', '01-Dec-2026', 100, '08-Dec-2026');
    eq($q(), 'Hello Ravi, please find our quotation Q1 dated 01-Dec-2026 for Rs.100.00 from ' . company_name() . '. Valid till 08-Dec-2026.');
    $set('quote', 1, ['greet', 'total', 'valid']); eq($q(), 'Please find our quotation Q1 dated 01-Dec-2026 from ' . company_name() . '.');
    $cn = ['customer_name' => 'Ravi', 'note_no' => 'C1', 'note_date' => '2026-12-01', 'total' => 5, 'refund_mode' => null];
    eq(credit_wa_text($cn), 'Hello Ravi, credit note C1 dated 01-Dec-2026 for Rs.5.00 from ' . company_name() . ' has been taken off your account.');
    $set('qr', 0); eq(app('me')['wa_msg']['qr']['on'], false, 'the app knows'); save_setting('wa_msgs', $was);
});
test('statement as a ledger: date and balance once a day, a payment split over bills is one line', function () use ($new, $uid) {
    require_once __DIR__ . '/../includes/statement_model.php'; require_once __DIR__ . '/../includes/stock_ops.php'; $c = $new(0);
    $b = fn($d, $n, $t, $p = 0) => insert('invoices', ['invoice_no' => $n, 'invoice_date' => $d, 'customer_id' => $c, 'customer_name' => 'X', 'total' => $t, 'paid_amount' => $p, 'payment_mode' => 'UPI']);
    $i1 = $b('2026-12-01', 'T1', 100); $i2 = $b('2026-12-01', 'T2', 200, 50);
    foreach ([[$i1, 100], [$i2, 60]] as [$i, $a]) insert('customer_payments', ['customer_id' => $c, 'invoice_id' => $i, 'amount' => $a, 'mode' => 'Cash', 'paid_on' => '2026-12-03', 'created_at' => '2026-12-03 10:00:00']);
    insert('customer_payments', ['customer_id' => $c, 'amount' => -10, 'mode' => 'Cash', 'paid_on' => '2026-12-03', 'created_at' => '2026-12-03 11:00:00']);
    $L = customer_ledger($c, '', ''); $R = statement_rows($L);
    eq(array_column($R, 'date'), ['01-Dec-26', '', '', '03-Dec-26', ''], 'dates'); eq(array_column($R, 'balance'), [null, null, 250.0, null, 100.0], 'balances');
    eq([$R[3]['text'], $R[3]['credit'], $R[4]['text'], $R[4]['debit']], ['Received (Cash) Ag. T1, T2', 160, 'Paid (Cash)', 10], 'texts'); eq([array_sum(array_column($R, 'debit')), array_sum(array_column($R, 'credit'))], [$L['debit'], $L['credit']], 'totals');
    eq(substr(customer_statement_pdf_bytes($L), 0, 4), '%PDF'); $s = insert('suppliers', ['name' => 'S']); insert('purchases', ['supplier_id' => $s, 'bill_no' => 'P1', 'bill_date' => '2026-12-01', 'total' => 500]); $SL = supplier_ledger($s, '', '');
    eq(statement_rows($SL)[0]['credit'], 500); eq(substr(supplier_statement_pdf_bytes($SL), 0, 4), '%PDF');
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
