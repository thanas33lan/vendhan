<?php
/**
 * App 1.56: settling a reminder into the ledger, changing its date, reports behind the Home tiles (with Excel / PDF files),
 * quotations / proformas / challans from the Bill button, sorting, the product page with serial numbers, limited logins.
 * Runs admin/api/mobile.php on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/app_home.php            (--keep: sample data and a running server for a look in the browser)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_home');
$tmp = sys_get_temp_dir() . '/vendhan_home_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_home');
$root->exec('CREATE DATABASE vendhan_test_home CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_home');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tile_reports.php';
require_once __DIR__ . '/../includes/delete_requests.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_home'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', ''); define('BILL_STORAGE_DIR', " . var_export("$tmp/pbills", true) . ');'); mkdir("$tmp/pbills", 0700);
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
$port = 8973;
mkdir("$tmp/sess", 0700);
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_home');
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
function app(string $a, array $body = [], string $tok = 'tok'): array
{
    global $port;
    $r = file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?a=$a", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Auth-Token: $tok\r\n", 'content' => json_encode($body)]]));
    return json_decode((string) $r, true) ?? ['ok' => false, 'error' => 'NOT JSON: ' . substr((string) $r, 0, 400)];
}
$cookie = 'VBS' . substr(md5("$tmp/site"), 0, 10);   // includes/auth.php names the cookie after the folder
$login = fn(string $s, int $u) => file_put_contents("$tmp/sess/sess_$s", 'uid|' . serialize($u) . 'db|' . serialize(session_db_key()) . 'csrf|' . serialize('tk'));
$login('owner', $uid);
/** A website page as a signed-in user: [status, body, last address]. */
function web(string $path, ?array $post = null, string $as = 'owner'): array
{
    global $port, $cookie;
    $c = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "$cookie=$as", CURLOPT_FOLLOWLOCATION => true]);
    if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $post + ['_csrf' => 'tk']);
    $r = (string) curl_exec($c);
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $r, curl_getinfo($c, CURLINFO_EFFECTIVE_URL)];
}
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $name\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception("$m: expected " . var_export($b, true) . ', got ' . var_export($a, true)); }
function has_ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
$good = function (array $r): array { if (empty($r['ok'])) throw new Exception('API: ' . ($r['error'] ?? '?')); return $r; };
$bill = fn(array $x = []) => $x + ['type' => 'gst', 'customer_id' => $cust, 'mode' => 'Cash', 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 118, 'disc' => 0]]];
$date = fn(int $id) => scalar("SELECT invoice_date FROM invoices WHERE id = ?", [$id]);
$yday = date('Y-m-d', strtotime('-1 day')); $tomorrow = date('Y-m-d', strtotime('+1 day'));
$fy = substr(fin_year_full(today()), 0, 4) . '-04-01';                       // first day of this financial year
$sameFy = $yday >= $fy;                                                    // (false only on 1 April)


$rem = fn(array $x) => insert('task_reminders', $x + ['kind' => 'payment', 'title' => 'Collect payment', 'due_date' => today(), 'repeat_every' => 'none', 'created_by' => $uid]);
$row = fn(int $id) => one("SELECT * FROM task_reminders WHERE id = ?", [$id]);
$old = fn(string $name, float $ob, string $t = 'customers') => insert($t, ['name' => $name, 'opening_balance' => $ob]);
$bal = fn(int $c) => round(customer_balance($c), 2);

test('reminder done with the money: ledger entry, receipt, closed; a second tap is refused', function () use ($good, $rem, $row, $old, $bal) {
    $c = $old('Valli Stores', 1060); $id = $rem(['customer_id' => $c, 'amount' => 1060]);
    $r = $good(app('task_settle', ['id' => $id, 'amount' => 1060, 'mode' => 'UPI', 'seen' => today()]));
    eq([$r['balance'], $r['next'], $r['slip']['mode'], $r['slip']['amount'], $row($id)['status']], [0, null, 'UPI', 1060, 'done']);
    eq(app('task_settle', ['id' => $id, 'amount' => 1060])['ok'], false, 'twice');
    eq((int) scalar("SELECT COUNT(*) FROM customer_payments WHERE customer_id = ?", [$c]), 1, 'one entry');
});
test('part payment with a date for the rest', function () use ($good, $rem, $row, $old, $bal, $tomorrow) {
    $c = $old('Iyyappan', 2495); $id = $rem(['customer_id' => $c, 'amount' => 2495]);
    $r = $good(app('task_settle', ['id' => $id, 'amount' => 1000, 'mode' => 'Cash', 'next_date' => $tomorrow]));
    eq([$row($id)['status'], $row($id)['due_date'], (float) $row($id)['amount'], $bal($c)], ['open', $tomorrow, 1495, 1495]);
});
test('repeating reminder: next date, never more than is owed, closed when nothing is owed; stale screen refused', function () use ($good, $rem, $row, $old) {
    $c = $old('Mani', 1200); $id = $rem(['customer_id' => $c, 'amount' => 500, 'repeat_every' => 'week']);
    $good(app('task_settle', ['id' => $id, 'amount' => 500, 'seen' => today()])); eq([(float) $row($id)['amount'], $row($id)['due_date']], [500, date('Y-m-d', strtotime('+7 days'))]);
    eq(app('task_settle', ['id' => $id, 'amount' => 500, 'seen' => today()])['ok'], false, 'stale');
    $good(app('task_settle', ['id' => $id, 'amount' => 500])); eq((float) $row($id)['amount'], 200, 'only the rest');
    $good(app('task_settle', ['id' => $id, 'amount' => 200])); eq($row($id)['status'], 'done', 'settled');
});
test('supplier cheque every month: paid into the supplier ledger, stays for next month', function () use ($good, $rem, $row, $sup) {
    $id = $rem(['kind' => 'cheque', 'supplier_id' => $sup, 'amount' => 5000, 'cheque_no' => '123', 'repeat_every' => 'month']);
    $r = $good(app('task_settle', ['id' => $id, 'amount' => 5000, 'mode' => 'Cheque']));
    eq([$r['kind'], $row($id)['status'], (float) $row($id)['amount'], $row($id)['due_date'] > today()], ['supplier', 'open', 5000, true]);
    eq(scalar("SELECT note FROM supplier_payments WHERE supplier_id = ? ORDER BY id DESC", [$sup]), 'Cheque 123');
});
test('change due date; bad input; a to-do has no money', function () use ($good, $rem, $row, $cust, $tomorrow, $yday) {
    $id = $rem(['customer_id' => $cust, 'amount' => 10]);
    $good(app('task_move', ['id' => $id, 'date' => $tomorrow])); eq($row($id)['due_date'], $tomorrow);
    eq(app('task_move', ['id' => $id, 'date' => $yday])['ok'], false, 'past');
    eq(app('task_settle', ['id' => $id, 'amount' => 0])['ok'], false, 'zero'); eq(app('task_settle', ['id' => $id, 'amount' => 5, 'paid_on' => $tomorrow])['ok'], false, 'future');
    eq(app('task_settle', ['id' => $rem(['kind' => 'task', 'title' => 'Order oil']), 'amount' => 5])['ok'], false, 'to-do');
    eq($row($id)['status'], 'open', 'still open');
});
test('a loan instalment is not settled or moved here', function () use ($rem, $sup) {
    $id = $rem(['title' => 'EMI', 'supplier_id' => $sup, 'amount' => 100]);
    insert('loans', ['lender' => 'Bank', 'principal' => 1000, 'emi_amount' => 100, 'reminder_id' => $id, 'active' => 1, 'taken_on' => today(), 'first_emi' => today()]);
    eq(app('task_settle', ['id' => $id, 'amount' => 100])['ok'], false); eq(app('task_move', ['id' => $id, 'date' => date('Y-m-d', strtotime('+3 days'))])['ok'], false);
    eq((bool) array_column(app('tasks')['rows'], 'loan', 'id')[$id], true, 'the app knows');
});

test('reports: each kind adds up to the Home tile, with Excel and PDF', function () use ($good, $bill, $cust, $sup, $item, $port) {
    q("UPDATE items SET purchase_price = 60 WHERE id = ?", [$item]);
    $good(app('bill_save', $bill(['lines' => [['item_id' => $item, 'qty' => 2, 'rate' => 118, 'disc' => 0]]])));
    $good(app('bill_save', $bill(['type' => 'non_gst', 'mode' => 'Credit'])));
    insert('expenses', ['category' => 'Tea', 'amount' => 45, 'spent_on' => today()]);
    insert('purchases', ['supplier_id' => $sup, 'bill_no' => 'P1', 'bill_date' => today(), 'total' => 590, 'subtotal' => 500, 'gst_amount' => 90]);
    $d = $good(app('dashboard', ['from' => date('Y-m-01'), 'to' => today()])); $s = $d['range']['sales'];
    $want = ['sales' => $s['total'], 'collected' => $s['collected'], 'profit' => $s['profit'], 'gst' => $s['gst'], 'purchases' => $d['range']['purchases']['total'], 'expenses' => $d['range']['expenses']['total'], 'dues' => $d['pending']['total'],
             'stock' => $d['stock']['total'], 'low' => $d['stock']['low'], 'out' => $d['stock']['out']];
    foreach (['ONE', 'TWO', 'THREE'] as $x) insert('items', ['name' => "IN STOCK $x", 'part_number' => "IS$x", 'stock_qty' => 5]);
    $want['stock'] += 3;
    eq(array_column($good(app('tile_report', ['kind' => 'stock']))['cards'], 1), [$d['stock']['ok'] + 3, $d['stock']['low'], $d['stock']['out']], 'stock cards count products');
    eq($good(app('me'))['tiles'], array_keys(TILE_KINDS), 'all for the owner');
    foreach ($want as $k => $v) {
        $r = $good(app('tile_report', ['kind' => $k, 'from' => date('Y-m-01'), 'to' => today()]));
        eq($r['total'], $v, $k);
        if ($r['dated']) eq(round(array_sum($r['trend']), 2), $v, "$k chart");
        if (!in_array($k, ['stock'], true)) eq($k === 'low' || $k === 'out' ? count($r['rows']) : round(array_sum(array_column($r['rows'], 'v')), 2), $v, "$k rows");
        foreach (['xlsx' => 'PK', 'pdf' => '%PDF'] as $f => $magic) {
            $x = $good(app('tile_file', ['kind' => $k, 'from' => date('Y-m-01'), 'to' => today(), 'fmt' => $f]));
            $b = file_get_contents($x['url']); eq(substr($b, 0, strlen($magic)), $magic, "$k $f " . substr($b, 0, 200));
            if ($f === 'xlsx') { $t = tempnam(sys_get_temp_dir(), 'x'); file_put_contents($t, $b); $z = new ZipArchive(); $z->open($t); foreach (['xl/worksheets/sheet1.xml', 'xl/styles.xml', 'xl/workbook.xml'] as $n) eq((bool) simplexml_load_string($z->getFromName($n)), true, "$k $n"); $z->close(); unlink($t); }
        }
    }
    eq(str_contains((string) @file_get_contents(str_replace('r=out', 'r=profit', $x['url']), false, stream_context_create(['http' => ['ignore_errors' => true]])), '%PDF'), false, 'a changed link is refused');
});
test('the period before: same days last month, or as many days before', function () {
    eq(tile_prev_period('2026-12-01', '2026-12-15'), ['2026-11-01', '2026-11-15']); eq(tile_prev_period('2026-03-01', '2026-03-31'), ['2026-02-01', '2026-02-28']);
    eq(tile_prev_period('2026-12-09', '2026-12-15'), ['2026-12-02', '2026-12-08']); eq(tile_prev_period('2026-02-01', '2026-02-28'), ['2026-01-01', '2026-01-31']);
});

test('quotation, proforma, challan: exact totals, discount kept, one per tap, stock, convert to a bill once', function () use ($good, $item, $cust) {
    $st = fn() => (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$item]); $was = $st();
    $ln = [['item_id' => $item, 'qty' => 7, 'rate' => 100, 'disc' => 0], ['item_id' => $item, 'qty' => 3, 'rate' => 33.33, 'disc' => 9.99]];   // 700 + 90 = 790
    foreach (['quote' => 'QT', 'proforma' => 'PI', 'challan' => 'DC'] as $k => $pre) {
        $b = ['kind' => $k, 'customer_id' => $cust, 'lines' => $ln, 'extra_discount' => 40, 'uuid' => "abcdefghij-$k"];
        $r = $good(app('doc_save', $b)); eq([$r['total'], str_starts_with($r['no'], $pre)], [750, true], $k);
        eq($good(app('doc_save', $b))['id'], $r['id'], 'retry makes no second one');
        $q = one("SELECT * FROM quotations WHERE id = ?", [$r['id']]); eq(round($q['subtotal'] - $q['discount'] + $q['gst_amount'], 2), 750, "$k adds up");
        eq($st(), $was - ($k === 'challan' ? 10 : 0), "$k stock");
        eq(substr(file_get_contents($good(app('doc_share', ['id' => $r['id']]))['url']), 0, 4), '%PDF', 'pdf');
        eq(array_sum(array_column($good(app('doc', ['id' => $r['id']]))['lines'], 'amount')), 750, 'lines');
        $c = $good(app('doc_convert', ['id' => $r['id']])); eq((float) scalar("SELECT total FROM invoices WHERE id = ?", [$c['id']]), 750, "$k billed"); eq($st(), $was - 10, "$k stock after the bill");
        eq(app('doc_convert', ['id' => $r['id']])['ok'], false, 'not twice'); $was = $st();
    }
    eq(count($good(app('docs', ['kind' => 'quote']))['rows']), 1, 'list by kind'); eq(count($good(app('docs'))['rows']), 3, 'all');
});

test('sorting and the bills list', function () use ($good) {
    $n = fn($a, $s) => array_column($good(app($a, ['sort' => $s]))['rows'], 'name');
    foreach (['customers', 'suppliers', 'stock'] as $a) { $x = $n($a, 'az'); $y = $x; natcasesort($y); eq($x, array_values($y), "$a A-Z"); foreach (['recent', 'new', 'due', 'most', 'qty'] as $s) eq(count($n($a, $s)), count($x), "$a $s"); }
    $t = array_column($good(app('bills', ['sort' => 'amount']))['rows'], 'total'); $u = $t; rsort($u); eq($t, $u, 'amount');
    foreach ($good(app('bills', ['show' => 'unpaid']))['rows'] as $b) eq($b['status'] !== 'paid', true); eq(count($good(app('bills', ['q' => 'no such']))['rows']), 0);
});
test('Collect: customers of the latest bills and payments first, then the highest due', function () use ($good) {
    $c = fn($n, $ob) => insert('customers', ['name' => $n, 'opening_balance' => $ob, 'created_at' => '2025-01-01 10:00:00']);
    $big = $c('Rc Big', 900000); $billed = $c('Rc Billed', 10); $paid = $c('Rc Paid', 500); $import = $c('Rc Import', 20);
    $inv = fn($cid, $no, $at, $x = []) => insert('invoices', $x + ['invoice_no' => $no, 'customer_id' => $cid, 'invoice_date' => date('Y-m-d'), 'total' => 5, 'created_at' => date('Y-m-d H:i:s', time() + $at)]);
    $B = $inv($billed, 'RC-1', 60); $P = insert('customer_payments', ['customer_id' => $paid, 'amount' => 500, 'paid_on' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s', time() + 120)]);
    $D = $inv(direct_id(), 'RC-2', 180); $I = $inv($import, 'RC-3', 240, ['account_only' => 1]);
    $ids = fn($p) => array_column($good(app('customers', $p))['rows'], 'id');
    $due = $ids(['sort' => 'due', 'latest' => 1]); eq(array_slice($due, 0, 2), [$paid, $billed], 'latest first, a settled one too'); eq(count($due), count(array_unique($due)), 'nobody twice');
    eq(array_search($big, $due) < array_search($import, $due), true, 'then the highest due');
    $r = $ids(['sort' => 'recent']); eq(array_search($paid, $r) < array_search($billed, $r), true, 'recent: the last entered on top');
    eq($ids(['sort' => 'due', 'q' => 'Rc '])[0], $big, 'a search stays highest due');
    $list = $ids(['sort' => 'due']); eq($list[0] === $paid || $list[0] === $billed, false, 'Customers → Highest due: the latest are not put first');
    eq(array_search($big, $list) < array_search($billed, $list), true, 'Customers → Highest due: the highest balance first');
    q("DELETE FROM invoices WHERE id IN ($B, $D, $I)"); q("DELETE FROM customer_payments WHERE id = $P"); q("DELETE FROM customers WHERE id IN ($big, $billed, $paid, $import)");
});
test('product page: its serial numbers in stock', function () use ($good) {
    $i = insert('items', ['name' => 'BATTERY', 'part_number' => 'BT1', 'stock_qty' => 2, 'has_serial' => 1, 'sale_price' => 100, 'gst_rate' => 28]);
    foreach (['A1', 'A2'] as $s) insert('item_serials', ['item_id' => $i, 'serial' => $s]); insert('item_serials', ['item_id' => $i, 'serial' => 'OLD', 'status' => 'sold']);
    $r = $good(app('item_view', ['id' => $i])); eq([array_column($r['serials'], 'sn'), $r['item']['price'], $r['item']['serial']], [['A1', 'A2'], 128, true]);
});

test('a limited login: only its own figures, and only what the role allows', function () use ($good, $bill, $rem, $old) {
    $role = (int) scalar("SELECT id FROM roles WHERE slug = 'staff'") ?: insert('roles', ['slug' => 'staff', 'name' => 'Staff']);
    $u = insert('users', ['name' => 'Field', 'username' => 'field', 'password_hash' => 'x', 'role' => 'staff', 'party_scope' => 1]);
    insert('mobile_tokens', ['user_id' => $u, 'token_hash' => hash('sha256', 'tok2')]);
    $mine = $old('Mine', 300); $other = $old('Other', 900); insert('user_parties', ['user_id' => $u, 'party_type' => 'customer', 'party_id' => $mine]);
    foreach (['mobile.use', 'mobile.reports', 'dashboard.view', 'bills.view', 'bills.create', 'customers.view', 'payments.receive', 'reminders.view', 'quotes.view', 'quotes.create'] as $p) q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE allowed = 1", [$role, $p]);
    foreach (['items.cost', 'quotes.convert', 'purchases.view', 'expenses.view'] as $p) q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE allowed = 0", [$role, $p]);
    $good(app('bill_save', $bill(['customer_id' => $mine]), 'tok2'));
    $d = $good(app('dashboard', [], 'tok2')); eq($d['range']['sales']['total'], 118, 'only its customers on Home');
    $r = $good(app('tile_report', ['kind' => 'sales'], 'tok2')); eq($r['total'], 118, 'report');
    eq(array_column($good(app('tile_report', ['kind' => 'dues'], 'tok2'))['rows'], 'name'), ['Mine'], 'dues');
    foreach (['profit', 'purchases', 'expenses'] as $k) eq([app('tile_report', ['kind' => $k], 'tok2')['ok'], app('tile_file', ['kind' => $k], 'tok2')['ok']], [false, false], $k);
    eq(app('task_settle', ['id' => $rem(['customer_id' => $other, 'amount' => 900]), 'amount' => 900], 'tok2')['ok'], false, 'another login\'s customer');
    $q = app('docs', [], 'tok'); eq(app('doc', ['id' => $q['rows'][0]['id']], 'tok2')['ok'], false, 'another\'s quotation');
    eq($good(app('me', [], 'tok2'))['docs'], ['quote', 'proforma', 'challan']);
    q("UPDATE role_permissions SET allowed = 0 WHERE role_id = ? AND perm = 'quotes.create'", [$role]); eq([$good(app('me', [], 'tok2'))['docs'], app('doc_save', ['kind' => 'quote'], 'tok2')['ok']], [[], false], 'switched off in the role');
});

test('a later payment counts as paid in the bills list and the sales report', function () use ($good, $bill, $cust) {
    $b = $good(app('bill_save', $bill(['mode' => 'Credit', 'paid' => 0])));
    insert('customer_payments', ['customer_id' => $cust, 'invoice_id' => $b['id'], 'amount' => 18, 'mode' => 'Cash', 'paid_on' => today()]); refresh_invoice_status($b['id']);
    $x = array_values(array_filter($good(app('bills'))['rows'], fn($r) => $r['id'] === $b['id']))[0]; eq([$x['total'], $x['paid']], [118, 18], 'list');
    $x = array_values(array_filter($good(app('tile_report', ['kind' => 'sales']))['rows'], fn($r) => $r['go'][1] === $b['id']))[0]; eq($x['paid'], 18, 'report');
});
test('website: the new pages open', function () use ($good, $bill, $cust, $sup, $item, $rem) {
    $b = $good(app('bill_save', $bill(['mode' => 'Credit', 'paid' => 0]))); $paid = $good(app('bill_save', $bill()));
    $sn = (int) scalar("SELECT id FROM items WHERE has_serial = 1"); $rem(['customer_id' => $cust, 'amount' => 50]);
    $P = ['admin/index.php', 'admin/customers/collect.php', "admin/customers/view.php?id=$cust", "admin/suppliers/view.php?id=$sup", "admin/invoices/view.php?id={$b['id']}", "admin/invoices/view.php?id={$paid['id']}",
          "admin/items/view.php?id=$item", "admin/items/view.php?id=$sn", 'admin/reminders/index.php?tab=todo', 'admin/invoices/edit.php?type=cash', 'admin/quotations/edit.php?kind=proforma'];
    foreach (array_keys(TILE_KINDS) as $k) foreach (['', '&from=&to=', '&from=2020-01-01&to=2020-01-01'] as $q) $P[] = "admin/reports/tile.php?kind=$k$q";
    foreach (['customers', 'suppliers', 'items', 'invoices', 'purchases', 'expenses'] as $l) foreach (['', 'new', 'name', 'due', 'old', 'amount', 'low', 'high', 'x'] as $o) $P[] = "admin/$l/index.php?sort=$o";
    foreach ($P as $p) { [$c, $h] = web($p); eq([$c, preg_match('/(Fatal error|Warning<|Notice<|Deprecated<|Uncaught|Warning:)/', $h, $m), $m[0] ?? ''], [200, 0, ''], $p); }
    [, $h] = web("admin/items/view.php?id=$sn"); eq([str_contains($h, '>A1<'), str_contains($h, '>OLD<')], [true, false], 'serial numbers');
    [, $h] = web("admin/invoices/view.php?id={$b['id']}"); eq(str_contains($h, '#paySheet'), true, 'collect'); [, $h] = web("admin/invoices/view.php?id={$paid['id']}"); eq(str_contains($h, '#paySheet'), false, 'paid');
    eq(substr(web('admin/reports/tile.php?kind=sales&dl=pdf')[1], 0, 4), '%PDF', 'pdf'); eq(substr(web('admin/reports/tile.php?kind=sales&dl=xlsx')[1], 0, 2), 'PK', 'excel');
});
test('website: Done puts the money in the ledger, Change date moves it', function () use ($cust, $sup, $rem) {
    $id = $rem(['customer_id' => $cust, 'amount' => 50]); $r = one("SELECT * FROM task_reminders WHERE id = ?", [$id]); $was = customer_balance($cust);
    $f = ['action' => 'task_settle', 'id' => $id, 'seen' => $r['due_date'], 'amount' => '20', 'mode' => 'UPI', 'paid_on' => today(), 'note' => '', 'next_date' => date('Y-m-d', strtotime('+5 days')), 'back' => 'dash'];
    [, $h, $u] = web('admin/reminders/index.php?tab=todo', $f); eq([str_contains($h, 'customers/receipt?id='), str_ends_with($u, '/admin/')], [true, true], 'receipt, back on the dashboard');
    $n = one("SELECT * FROM task_reminders WHERE id = ?", [$id]); eq([round($was - customer_balance($cust), 2), (float) $n['amount'], $n['due_date'], $n['status']], [20, 30, $f['next_date'], 'open'], 'part');
    web('admin/reminders/index.php?tab=todo', $f); eq(round($was - customer_balance($cust), 2), 20, 'not twice');
    $d = date('Y-m-d', strtotime('+9 days')); web('admin/reminders/index.php?tab=todo', ['action' => 'task_move', 'id' => $id, 'date' => $d]); eq(scalar("SELECT due_date FROM task_reminders WHERE id = ?", [$id]), $d, 'moved');
    $id = $rem(['supplier_id' => $sup, 'amount' => 70]); $was = supplier_balance($sup);
    web('admin/reminders/index.php?tab=todo', ['action' => 'task_settle', 'id' => $id, 'seen' => scalar("SELECT due_date FROM task_reminders WHERE id = ?", [$id]), 'amount' => '70', 'mode' => 'Cash']);
    eq([round($was - supplier_balance($sup), 2), scalar("SELECT status FROM task_reminders WHERE id = ?", [$id])], [70, 'done'], 'supplier');
});
test('profit: a cash bill (no GST) counts the cost with GST, a GST bill before GST (Servo: bought 4,985, sold 5,200)', function () use ($good, $cust) {
    foreach (['gst' => 182.20, 'non_gst' => 215.00] as $type => $want) {
        $i = insert('items', ['name' => "SERVO $type", 'part_number' => "SV-$type", 'gst_rate' => 18, 'stock_qty' => 1, 'purchase_price' => 4224.58, 'sale_price' => 4406.7797]);
        $was = $good(app('dashboard', ['from' => today(), 'to' => today()]))['range']['sales']['profit']; $sum = tile_report('profit', today(), today())['total'];
        $good(app('bill_save', ['type' => $type, 'customer_id' => $cust, 'mode' => 'Cash', 'lines' => [['item_id' => $i, 'qty' => 1, 'rate' => 5200, 'disc' => 0]]]));
        $R = tile_report('profit', today(), today()); $row = array_values(array_filter($R['rows'], fn($r) => $r['name'] === "SERVO $type"))[0];
        eq($row['v'], $want, "$type report"); eq(round($R['total'] - $sum, 2), $want, "$type total");
        eq(round($good(app('dashboard', ['from' => today(), 'to' => today()]))['range']['sales']['profit'] - $was, 2), $want, "$type Home");
    }
    foreach (['admin/reports/index.php', 'admin/reports/sales.php'] as $u) { [$st, $h] = web("$u?range=today"); eq($st, 200); has_ok(str_contains($h, '215.00') && str_contains($h, '182.20'), $u); }
});
test('website: edit a saved purchase — exact total, serial numbers, later payment kept, errors keep what was typed', function () use ($good, $sup) {
    $i = insert('items', ['name' => 'EDIT BATTERY', 'part_number' => 'EB1', 'gst_rate' => 18, 'has_serial' => 1]); $j = insert('items', ['name' => 'EDIT PAD', 'part_number' => 'EP1', 'gst_rate' => 18]);
    $id = $good(app('purchase_save', ['supplier_id' => $sup, 'bill_no' => 'WE-1', 'mode' => 'Bank', 'paid' => 100, 'lines' => [['item_id' => $i, 'qty' => 3, 'rate' => 611.0169, 'gst' => 18, 'serials' => "W1\nW2\nW3"], ['item_id' => $j, 'qty' => 2, 'rate' => 50, 'gst' => 18]]]))['id'];
    insert('supplier_payments', ['supplier_id' => $sup, 'purchase_id' => $id, 'amount' => 70, 'mode' => 'UPI', 'paid_on' => today()]); q("UPDATE purchases SET paid_amount = 170 WHERE id = ?", [$id]);
    $P = fn() => one("SELECT * FROM purchases WHERE id = ?", [$id]); $was = $P(); $bal = supplier_balance($sup);
    has_ok(str_contains(web("admin/purchases/view.php?id=$id")[1], "purchases/edit?id=$id") || str_contains(web("admin/purchases/view.php?id=$id")[1], "purchases/edit.php?id=$id"), 'Edit button');
    $form = function () use ($id) {   // what the page would post back untouched
        [$c, $h] = web("admin/purchases/edit.php?id=$id"); eq($c, 200); has_ok(!preg_match('/Fatal error|Warning<|Uncaught/', $h) && str_contains($h, 'Edit Purchase'), 'page');
        has_ok((bool) preg_match('~<script>.*?^(\[\{.*\}\])\.forEach\(addRow\);$~ms', $h, $m), 'rows'); $L = json_decode($m[1], true); preg_match('/name="stamp" value="(\w+)"/', $h, $s);
        preg_match('/name="paid_amount" value="([^"]*)"/', $h, $pa); has_ok(str_contains($h, '<option selected>Bank</option>'), 'mode kept');
        $f = ['stamp' => $s[1], 'bill_no' => 'WE-1', 'bill_date' => today(), 'other_charges' => '0', 'paid_amount' => $pa[1], 'pay_mode' => 'Bank', 'notes' => 'checked'];
        foreach ($L as $k => $l) foreach (['item_id' => 'iid', 'pn' => 'pn', 'name' => 'nm', 'qty' => 'qty', 'free' => 'free', 'rate' => 'rate', 'gst' => 'gst', 'serials' => 'sn', 'batch' => 'batch', 'expiry' => 'expiry'] as $a => $b) $f["{$a}[$k]"] = (string) $l[$b];
        return [$f, $L];
    };
    [$f, $L] = $form(); eq([count($L), $L[0]['qty'], $L[0]['sn']], [2, 3, "W1\nW2\nW3"], 'one line per product');
    web("admin/purchases/edit.php?id=$id", $f); $n = $P();
    eq([$n['total'], $n['paid_amount'], $n['notes'], supplier_balance($sup)], [$was['total'], 170, 'checked', $bal], 'saved untouched: nothing moves');
    [$f2] = $form(); $f3 = $f2; $f3['qty[1]'] = '5'; $f3['serials[0]'] = "W1\nW2\nX3"; $f3 += ['pn[2]' => 'BRANDNEW1', 'name[2]' => 'BRAND NEW', 'qty[2]' => '1', 'rate[2]' => '10', 'gst[2]' => '18', 'serials[2]' => ''];
    web("admin/purchases/edit.php?id=$id", $f3); $n = $P();
    eq(round($n['total'] - $was['total'], 2), 188.8, 'total'); eq([(float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$j]), (float) scalar("SELECT stock_qty FROM items WHERE name = 'BRAND NEW'")], [5, 1], 'stock');
    eq(array_column(all("SELECT serial FROM item_serials WHERE purchase_id = ? ORDER BY serial", [$id]), 'serial'), ['W1', 'W2', 'X3'], 'serials'); eq($n['paid_amount'], 170, 'later payment kept');
    [, $h] = web("admin/purchases/edit.php?id=$id", $f2); has_ok(str_contains($h, 'changed somewhere else') && $P()['total'] == $n['total'], 'old page refused');
    q("UPDATE items SET stock_qty = 1 WHERE id = ?", [$j]); [$f4] = $form(); $f4['qty[1]'] = '2'; $f4['bill_no'] = 'TYPED-9';
    [, $h] = web("admin/purchases/edit.php?id=$id", $f4); has_ok(str_contains($h, 'left in stock') && str_contains($h, 'TYPED-9') && str_contains($h, 'W1\\nW2\\nX3'), 'error keeps what was typed'); eq($P()['bill_no'], 'WE-1');
    $x = app('purchase', ['id' => $id])['purchase']; $good(app('purchase_update', ['id' => $id, 'bill_no' => 'WE-1', 'paid' => $x['paid_now'], 'mode' => 'Bank', 'lines' => array_map(fn($l) => ['item_id' => $l['item_id'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'gst' => $l['gst'], 'serials' => $l['serials']], app('purchase', ['id' => $id])['lines'])]));
    eq([$P()['paid_amount'], $P()['total']], [170, $n['total']], 'the app keeps the later payment too');
    // a bill from the old software: its discount is in the total only (lines 1000 with GST, bill 930)
    $o = insert('purchases', ['supplier_id' => $sup, 'bill_no' => 'OLD-1', 'bill_date' => today(), 'subtotal' => 788.14, 'gst_amount' => 141.86, 'total' => 930, 'paid_amount' => 930]);
    insert('purchase_items', ['purchase_id' => $o, 'item_id' => $j, 'part_number' => 'EP1', 'description' => 'EDIT PAD', 'qty' => 1, 'rate' => 847.46, 'gst_rate' => 18, 'amount' => 847.46]);
    $O = fn() => array_map('floatval', array_values(one("SELECT subtotal, gst_amount, total, paid_amount FROM purchases WHERE id = ?", [$o]))); $oBal = supplier_balance($sup);
    $of = function (array $x = []) use ($o, $j) {
        [, $h] = web("admin/purchases/edit.php?id=$o"); has_ok((bool) preg_match('/name="discount" value="([^"]*)"/', $h, $d), 'discount shown'); preg_match('/name="stamp" value="(\w+)"/', $h, $s);
        web("admin/purchases/edit.php?id=$o", $x + ['stamp' => $s[1], 'bill_no' => 'OLD-1', 'bill_date' => today(), 'other_charges' => '0', 'discount' => $d[1], 'paid_amount' => '0', 'pay_mode' => 'Cash', 'notes' => '', 'item_id[0]' => (string) $j,
            'pn[0]' => 'EP1', 'name[0]' => 'EDIT PAD', 'qty[0]' => '1', 'free[0]' => '0', 'rate[0]' => '847.46', 'gst[0]' => '18', 'serials[0]' => '']);
        return (float) $d[1];
    };
    $oa = fn(float $q) => $good(app('purchase_update', ['id' => $o, 'bill_no' => 'OLD-1', 'paid' => 0, 'mode' => 'Cash', 'lines' => [['item_id' => $j, 'qty' => $q, 'rate' => 847.46, 'gst' => 18]]]));
    eq($of(), 70, 'discount'); eq($O(), [788.14, 141.86, 930, 930], 'old bill saved untouched on the website'); eq(supplier_balance($sup), $oBal, 'balance');
    $oa(1); eq($O(), [788.14, 141.86, 930, 930], 'old bill saved untouched in the app');
    q("UPDATE purchases SET subtotal = 780.14, gst_amount = 149.86 WHERE id = ?", [$o]); $of(); eq($O(), [780.14, 149.86, 930, 930], 'before GST / GST as the old software had them');
    $oa(2); eq($O()[2], 1930.01, 'one more unit: the discount stays'); $of(['discount' => '30']); eq($O()[2], 970, 'discount changed'); $of(['discount' => '5000']); eq($O()[2], 970, 'too much discount refused');
    $of(['discount' => '0']); eq($O()[2], 1000, 'discount taken off');
    has_ok(!str_contains(web("admin/purchases/edit.php?id=$id")[1], 'name="discount"'), 'no discount line on other bills');
    insert('purchase_returns', ['return_no' => 'PR-T1', 'supplier_id' => $sup, 'purchase_id' => $id, 'return_date' => today()]);
    [, $h, $u] = web("admin/purchases/edit.php?id=$id"); has_ok(str_contains($u, 'purchases/view') && str_contains($h, 'returned to the supplier') && !str_contains($h, 'bi-pencil"></i> Edit</a>'), 'locked');
    has_ok(str_contains(web('admin/purchases/edit.php')[1], 'New Purchase Entry'), 'new purchase as before');
});
test('delete request for a purchase: refused at once when it can\'t be deleted; else the website shows Delete for good', function () use ($good, $sup) {
    $i = insert('items', ['name' => 'WRONG HORN', 'part_number' => 'WH1', 'gst_rate' => 18]);
    $id = $good(app('purchase_save', ['supplier_id' => $sup, 'lines' => [['item_id' => $i, 'qty' => 2, 'rate' => 100, 'gst' => 18, 'serials' => 'WH-1']]]))['id'];
    q("UPDATE items SET stock_qty = 1 WHERE id = ?", [$i]);
    $r = app('delete_request', ['kind' => 'purchase', 'id' => $id]);
    has_ok(!$r['ok'] && str_contains($r['error'], 'WRONG HORN: 2 on this bill, 1 left'), json_encode($r));
    delreq_create('purchase', $id, 1);   // an older request still waiting
    [$st, $h] = web('admin/deletions/index.php'); eq($st, 200); has_ok(str_contains($h, 'Open the bill') && str_contains($h, 'Close request') && !str_contains($h, 'Delete for good</button>'), 'blocked page');
    delreq_cancel('purchase', $id);
    q("UPDATE items SET stock_qty = 2 WHERE id = ?", [$i]);
    $good(app('delete_request', ['kind' => 'purchase', 'id' => $id, 'reason' => 'Entered wrongly']));
    [, $h] = web('admin/deletions/index.php'); has_ok(str_contains($h, 'Delete for good</button>') && str_contains($h, 'Keep it'), 'deletable page');
    $req = delreq_pending('purchase', $id)['id'];
    web('admin/deletions/index.php', ['id' => $req, 'action' => 'confirm']);
    eq((int) scalar("SELECT COUNT(*) FROM purchases WHERE id = ?", [$id]), 0, 'deleted'); eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i]), 0.0);
});
test('app 1.58: a To-do with a customer takes the payment too; the number to call comes with it', function () use ($good, $rem, $row, $bal) {
    $c = insert('customers', ['name' => 'Aravind', 'phone' => '98765 43210', 'whatsapp' => '9000000001', 'opening_balance' => 1060]);
    $s = insert('suppliers', ['name' => 'Velan Traders', 'phone' => '9123456780', 'opening_balance' => 800]);
    $id = $rem(['kind' => 'task', 'customer_id' => $c, 'amount' => 1060, 'repeat_every' => 'day']); $si = $rem(['supplier_id' => $s, 'amount' => 800]); $none = $rem(['kind' => 'task', 'title' => 'Order oil']);
    $ph = array_column($good(app('tasks'))['rows'], 'phone', 'id'); eq([$ph[$id], $ph[$si], $ph[$none]], ['98765 43210', '9123456780', '']);
    eq(array_column($good(app('brief'))['collect']['top'], 'call', 'id')[$c] ?? '98765 43210', '98765 43210');
    $good(app('task_settle', ['id' => $id, 'amount' => 1060, 'mode' => 'Cash', 'seen' => today()])); eq([$bal($c), $row($id)['status']], [0, 'done']);
});
test('app 1.58: the three prices at once; a price left as it was is not written again', function () use ($good) {
    $i = insert('items', ['name' => 'PRICE PAD', 'part_number' => 'PP1', 'gst_rate' => 18, 'sale_price' => 84.75, 'purchase_price' => 61.23, 'mrp' => 120]);
    $P = fn() => array_map('floatval', array_values(one("SELECT sale_price, purchase_price, mrp FROM items WHERE id = ?", [$i]))); $log = fn() => array_column(all("SELECT field FROM item_price_changes WHERE item_id = ? ORDER BY id", [$i]), 'field');
    $v = $good(app('item_view', ['id' => $i]))['item']; $was = $P();
    $set = fn(array $x) => $good(app('item_prices', $x + ['item_id' => $i, 'sale' => $v['price'], 'purchase' => $v['cost'], 'mrp' => $v['mrp']]));
    $set([]); eq([$P(), $log()], [$was, []], 'untouched');
    eq($set(['mrp' => '150'])['mrp'], 150); eq([$P(), $log()], [[$was[0], $was[1], 150], ['mrp']], 'only the MRP');
    $set(['sale' => '118', 'purchase' => '59', 'mrp' => '']); eq($P(), [100, 50, 0], 'all three');
    $good(app('item_prices', ['item_id' => $i, 'sale' => 236])); eq($P(), [200, 50, 0], 'an older app: no MRP sent');
    eq(app('item_prices', ['item_id' => $i])['ok'], false);
});
test('app 1.58: a PDF with a bill: new bill, later, signed link, website', function () use ($good, $bill, $port) {
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF"; $d = 'data:application/pdf;base64,' . base64_encode($pdf);
    $id = $good(app('bill_save', $bill(['paid' => 118, 'photos' => [['data' => $d, 'name' => 'order list.pdf']]])))['id'];
    $r = $good(app('bill', ['id' => $id])); $p = $r['photos'][0]; eq([count($r['photos']), $p['pdf'], $p['name'], $r['photo_rights']['pdf_max'] > 1e6], [1, true, 'order list.pdf', true]);
    eq(count($good(app('bill_photo_add', ['id' => $id, 'photo' => $d, 'name' => 'x.pdf']))['photos']), 2);
    $u = $good(app('bill_photo', ['photo_id' => $p['id']]))['url']; $q = (string) parse_url($u, PHP_URL_QUERY);
    eq(file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?$q"), $pdf, 'signed link');
    has_ok(!str_contains((string) @file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?" . str_replace('id=' . $p['id'], 'id=' . ($p['id'] + 1), $q)), '%PDF'), 'the link opens only its own file');
    [$st, $b] = web('admin/invoices/photo.php?id=' . $p['id']); eq([$st, $b], [200, $pdf]);
    $t = tempnam(sys_get_temp_dir(), 'bpdf'); file_put_contents($t, $pdf);
    web("admin/invoices/view.php?id=$id", ['action' => 'photo_add', 'bill_photos[0]' => new CURLFile($t, 'application/pdf', 'from-web.pdf')]); unlink($t); [, $h] = web("admin/invoices/view.php?id=$id");
    foreach (['from-web.pdf', 'bi-file-earmark-pdf', 'data-pdf="'] as $x) has_ok(str_contains($h, $x), "bill page: $x");
});
test('website dashboard: payment and bill buttons, figures and reminders; the name on a reminder opens the customer / supplier', function () use ($rem) {
    $c = insert('customers', ['name' => 'Link Motors']); $s = insert('suppliers', ['name' => 'Link Agency']);
    $rem(['customer_id' => $c, 'amount' => 10, 'due_date' => '2020-01-01']); $rem(['supplier_id' => $s, 'amount' => 10, 'due_date' => '2020-01-01']);
    [$st, $h] = web('admin/index.php'); eq($st, 200);
    $at = fn(string $x) => strpos($h, $x) ?: throw new Exception("$x is missing");
    has_ok($at('Receive payment') < $at('class="card dk ') && $at('class="card dk ') < $at('id="dashTasks"'), 'order on the dashboard');
    foreach (['ua-trow', 'dash-rem', 'ua-gb', 'dash-go'] as $x) has_ok(!str_contains($h, $x), "app look on the website: $x");
    preg_match_all('/data-ua-task="([^"]+)"/', $h, $m); $link = array_column(array_map(fn($x) => json_decode(html_entity_decode($x), true), $m[1]), 'link', 'party');
    has_ok(str_contains($link['Link Motors'] ?? '', "customers/view?id=$c") && str_contains($link['Link Agency'] ?? '', "suppliers/view?id=$s"), json_encode($link));
});
test('1.62: a pay QR with the typed amount, app and website; not for another customer or without a UPI ID', function () use ($good, $cust) {
    save_setting('upi_id', ''); eq(app('me')['upi'], false); has_ok(empty(app('pay_qr', ['customer_id' => $cust, 'amount' => 850])['ok']), 'no UPI ID');
    save_setting('upi_id', 'shop@okaxis'); eq($good(app('me'))['upi'], true); $was = customer_balance($cust);
    $u = $good(app('pay_qr', ['customer_id' => $cust, 'amount' => '850.5']))['upi']; has_ok(str_contains($u['uri'], 'pa=shop@okaxis') && str_contains($u['uri'], '&am=850.50&') && str_starts_with($u['qr'], 'data:image/png'), $u['uri']);
    foreach ([0, -5, 'abc'] as $bad) has_ok(empty(app('pay_qr', ['customer_id' => $cust, 'amount' => $bad])['ok']), "amount $bad");
    has_ok(empty(app('pay_qr', ['customer_id' => 999999, 'amount' => 10])['ok']), 'no such customer');
    $w = json_decode(web("admin/customers/pay_qr.php?id=$cust&amount=850")[1], true); has_ok($w['ok'] && str_contains($w['uri'], '&am=850.00&'), 'website');
    has_ok(str_contains(web("admin/customers/view.php?id=$cust")[1], 'id="payQr"'), 'payment form'); eq(customer_balance($cust), $was, 'showing a QR saves nothing');
    eq(web('admin/settings/index.php')[0], 200);
    // sending a QR asks which UPI ID: only the shop's own, added by a login that may change the company
    has_ok(empty(app('pay_qr', ['customer_id' => $cust, 'amount' => 10, 'vpa' => 'thief@okaxis'])['ok']), 'an ID that is not saved');
    has_ok(empty(app('upi_add', ['vpa' => 'junk'])['ok'])); eq($good(app('upi_add', ['vpa' => 'shop2@okbizaxis']))['ids'], ['shop@okaxis', 'shop2@okbizaxis']);
    $x = $good(app('pay_qr', ['customer_id' => $cust, 'amount' => 10, 'vpa' => 'shop2@okbizaxis'])); eq([$x['upi']['vpa'], $x['ids'][0], $x['can_add']], ['shop2@okbizaxis', 'shop@okaxis', true]); has_ok(str_contains($x['upi']['uri'], 'pa=shop2@okbizaxis&'));
    save_setting('upi_ids', '');
});
test('app 1.65: Send reminder on WhatsApp — the shop\'s own due text to the customer\'s WhatsApp number', function () use ($good) {
    save_setting('due_msg', 'Dear {name}, {company} reminds you: Rs.{amount} is due.');
    $c = insert('customers', ['name' => 'Kavin', 'phone' => '98765 11111', 'whatsapp' => '9000000002', 'opening_balance' => 450]);
    $r = $good(app('due_text', ['id' => $c, 'lang' => 'en']));
    has_ok(str_starts_with($r['text'], 'Dear Kavin, ') && str_contains($r['text'], 'Rs.450 is due'), $r['text']);
    has_ok(str_starts_with($r['wa'], 'https://wa.me/919000000002'), $r['wa']);
    $n = insert('customers', ['name' => 'No Phone', 'phone' => '', 'opening_balance' => 10]);
    has_ok(empty(app('due_text', ['id' => $n])['ok']), 'no phone number');
    has_ok(empty(app('due_text', ['id' => 999999])['ok']), 'no such customer');
});
test('app 1.59: every text of the lessons has Tamil', function () {
    $ta = []; foreach (file(__DIR__ . '/../lang/ta.txt') as $l) if ($l[0] !== '#' && str_contains($l, "\t")) $ta[explode("\t", $l)[0]] = 1;
    preg_match_all("/\\b[td]: '([^']+)'/", file_get_contents(__DIR__ . '/../mobile/www/learn.js'), $m);
    has_ok(count($m[1]) > 60); eq(array_values(array_filter($m[1], fn($x) => !isset($ta[$x]))), []);
});
test('website: a limited login', function () use ($login, $rem, $cust) {
    $u = (int) scalar("SELECT id FROM users WHERE username = 'field'"); $login('field', $u); $id = $rem(['customer_id' => $cust, 'amount' => 50]); $was = customer_balance($cust);
    web('admin/reminders/index.php?tab=todo', ['action' => 'task_settle', 'id' => $id, 'amount' => '50', 'mode' => 'Cash'], 'field'); web('admin/reminders/index.php?tab=todo', ['action' => 'task_move', 'id' => $id, 'date' => date('Y-m-d', strtotime('+3 days'))], 'field');
    eq([customer_balance($cust), scalar("SELECT status FROM task_reminders WHERE id = ?", [$id])], [$was, 'open'], 'another customer');
    eq(web('admin/reports/tile.php?kind=sales', null, 'field')[0], 403, 'shop-wide report'); eq(web('admin/reports/tile.php?kind=sales&dl=pdf', null, 'field')[0], 403, 'its file');
    // a login that may look at products but not edit them cannot remove a photo
    $pi = insert('items', ['part_number' => 'PHX', 'name' => 'PHOTO GUARD']); $ph = insert('item_images', ['item_id' => $pi, 'file' => 'x.webp', 'sort' => 0]);
    $role = (int) scalar("SELECT id FROM roles WHERE slug = 'staff'");
    foreach (['items.view' => 1, 'items.edit' => 0] as $p => $on) q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)", [$role, $p, $on]);
    $gone = fn() => !scalar("SELECT 1 FROM item_images WHERE id = ?", [$ph]); $del = ['photo_action' => 'del', 'photo_id' => $ph];
    has_ok(str_contains(web("admin/items/view.php?id=$pi", null, 'field')[1], 'PHOTO GUARD'), 'may look'); web("admin/items/view.php?id=$pi", $del, 'field'); eq($gone(), false, 'photo kept');
    web("admin/items/view.php?id=$pi", $del); eq($gone(), true, 'the owner may remove it'); q("DELETE FROM items WHERE id = ?", [$pi]);
    [, $h] = web('admin/customers/collect.php', null, 'field'); eq([str_contains($h, 'Mine'), str_contains($h, 'Ravi Motors')], [true, false], 'only its customers to collect from');
    $w = json_decode(web("admin/customers/pay_qr.php?id=$cust&amount=850", null, 'field')[1], true); has_ok(empty($w['ok']), 'no QR for another customer');
});

test('website: Delete on a customer, supplier, product, purchase and quotation; a hidden one comes back', function () use ($login) {
    $n = fn(string $t, int $id) => (int) scalar("SELECT COUNT(*) FROM $t WHERE id = ?", [$id]); $go = ['action' => 'delete_record', 'reason' => 'typed twice'];
    foreach (['customer' => 'customers', 'supplier' => 'suppliers', 'item' => 'items'] as $k => $t) {
        $id = insert($t, ['name' => 'GONER'] + ($k === 'item' ? ['part_number' => 'GN1'] : [])); $page = "admin/$t/view.php?id=$id";
        [$c, $h] = web($page); eq([$c, str_contains($h, '#delSheet'), str_contains($h, 'Not used anywhere')], [200, true, true], $k); has_ok(!preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>/', $h), "$k: PHP message");
        [, $h] = web($page, $go); eq($n($t, $id), 0, $k); has_ok(str_contains($h, 'Deleted for good'), "$k: told");
        $id = insert($t, ['name' => 'HIDEME'] + ($k === 'item' ? ['part_number' => 'HD1', 'stock_qty' => 3] : ['opening_balance' => 50])); $page = "admin/$t/view.php?id=$id";
        [, $h] = web($page, $go); eq((int) scalar("SELECT active FROM $t WHERE id = ?", [$id]), 0, "$k hidden"); $lh = web("admin/$t/index.php")[1];
        if ($k === 'item') has_ok(!str_contains($lh, 'HIDEME'), "$k: out of the list");
        else has_ok(str_contains($lh, 'HIDEME') && str_contains($lh, '>Hidden</span>'), "$k: its balance is not settled, so it stays listed as Hidden");
        has_ok(str_contains(web("admin/$t/index.php?filter=" . ($k === 'item' ? 'inactive' : 'hidden'))[1], 'HIDEME'), "$k: under Hidden"); has_ok(str_contains(web("admin/$t/index.php?q=HIDEME")[1], 'HIDEME'), "$k: found by searching");
        has_ok(str_contains(web($page)[1], 'Show again'), $k); web($page, ['action' => 'show_record']); eq((int) scalar("SELECT active FROM $t WHERE id = ?", [$id]), 1, "$k back"); q("DELETE FROM $t WHERE id = ?", [$id]);
    }
    $s = insert('suppliers', ['name' => 'BUYFROM']); $p = insert('purchases', ['supplier_id' => $s, 'bill_no' => 'PX1', 'bill_date' => today(), 'total' => 10]);
    has_ok(str_contains(web("admin/purchases/view.php?id=$p")[1], 'Yes, delete'), 'purchase'); web("admin/purchases/view.php?id=$p", $go); eq($n('purchases', $p), 0, 'purchase');
    $qn = insert('quotations', ['quote_no' => 'QX1', 'quote_date' => today(), 'customer_name' => 'C', 'total' => 10]);
    has_ok(str_contains(web("admin/quotations/view.php?id=$qn")[1], 'Yes, delete'), 'quotation'); web("admin/quotations/view.php?id=$qn", $go); eq($n('quotations', $qn), 0, 'quotation');
    // a login without the right: no button, and a forged form changes nothing
    $role = (int) scalar("SELECT id FROM roles WHERE slug = 'staff'"); $set = fn(string $perm, int $on) => q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE allowed = VALUES(allowed)", [$role, $perm, $on]);
    $u = insert('users', ['name' => 'Clerk', 'username' => 'clerk', 'password_hash' => 'x', 'role' => 'staff']); $login('clerk', $u);
    $c = insert('customers', ['name' => 'SAFE']); $set('customers.view', 1); $set('customers.edit', 0);
    eq(str_contains(web("admin/customers/view.php?id=$c", null, 'clerk')[1], '#delSheet'), false, 'no button'); web("admin/customers/view.php?id=$c", $go, 'clerk'); eq($n('customers', $c), 1, 'kept');
    // a purchase by a login that may not confirm deletes: it only asks
    $p = insert('purchases', ['supplier_id' => $s, 'bill_no' => 'PX2', 'bill_date' => today(), 'total' => 10]); $set('purchases.view', 1); $set('purchases.delete', 1); $set('deletions.review', 0);
    web("admin/purchases/view.php?id=$p", $go, 'clerk'); eq([$n('purchases', $p), delreq_pending('purchase', $p)['via'] ?? ''], [1, 'web'], 'asked'); delreq_cancel('purchase', $p); q("DELETE FROM purchases WHERE id = ?", [$p]); q("DELETE FROM customers WHERE id = ?", [$c]); q("DELETE FROM suppliers WHERE id = ?", [$s]);
});
test('a bill is cancelled on the website and in the app by the same rules', function () use ($cust, $item) {
    $was = (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$item]);
    foreach (['web', 'app'] as $how) {
        $b = insert('invoices', ['invoice_no' => "CX/$how", 'invoice_type' => 'cash', 'invoice_date' => today(), 'customer_id' => $cust, 'customer_name' => 'Ravi Motors', 'total' => 100, 'created_by' => 1]);
        insert('invoice_items', ['invoice_id' => $b, 'item_id' => $item, 'description' => 'BRAKE PAD', 'qty' => 2, 'rate' => 50, 'amount' => 100]); move_stock($item, -2, 'sale', 'invoice', $b, 'Bill');
        if ($how === 'web') web("admin/invoices/view.php?id=$b", ['action' => 'delete']);
        else { $r = app('bill', ['id' => $b]); eq($r['del']['direct'] ?? null, true); eq(app('delete_plan', ['kind' => 'bill', 'id' => $b])['do'], 'delete'); eq(app('delete_now', ['kind' => 'bill', 'id' => $b])['done'] ?? '', 'deleted'); }
        eq([(int) scalar("SELECT COUNT(*) FROM invoices WHERE id = ?", [$b]), (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$item])], [0, $was], $how);
    }
    has_ok(empty(app('delete_now', ['kind' => 'quote', 'id' => 1])['ok']), 'a quotation: not from the app');
});
test('reminders page: filters by date and by type', function () use ($rem, $cust, $sup) {
    $c = (int) insert('customers', ['name' => 'Filter Motors', 'opening_balance' => 900]);
    $ids = ['collect' => $rem(['customer_id' => $c, 'amount' => 900, 'due_date' => date('Y-m-d', strtotime('-2 days'))]), 'cheque' => $rem(['kind' => 'cheque', 'supplier_id' => $sup, 'amount' => 5000, 'title' => 'Cheque given', 'due_date' => date('Y-m-d', strtotime('+5 days'))]),
            'pay' => $rem(['supplier_id' => $sup, 'amount' => 70, 'title' => 'Pay']), 'todo' => $rem(['kind' => 'task', 'title' => 'Order oil', 'due_date' => date('Y-m-d', strtotime('+20 days'))])];
    [$st, $h] = web('admin/reminders/index.php?tab=todo'); eq($st, 200);
    foreach (['when:late', 'when:today', 'when:week', 'when:later', 'type:collect', 'type:pay', 'type:cheque', 'type:todo'] as $f) has_ok(str_contains($h, 'data-f="' . $f . '"'), $f);
    foreach (['when:late', 'when:today', 'when:week', 'type:cheque'] as $f) has_ok(str_contains($h, 'data-rm-pick="' . $f . '"'), "tile $f");
    foreach (['collect" data-days="-2" data-amt="900', 'cheque" data-days="5" data-amt="5000', 'todo" data-days="20"'] as $x) has_ok(str_contains($h, 'data-type="' . $x), $x);
    $t = array_column(app('tasks')['rows'], 'type', 'id'); foreach ($ids as $k => $i) eq($t[$i], $k);
    q("DELETE FROM task_reminders WHERE id IN (" . implode(',', $ids) . ")"); q("DELETE FROM customers WHERE id = ?", [$c]);
});

test('app 1.69: money on account settles the oldest bills, so a customer who owes nothing has no unpaid bill', function () use ($good, $item, $direct) {
    $c = (int) insert('customers', ['name' => 'On Account Motors', 'opening_balance' => 0]);
    $bill = fn(int $cid, string $d, float $t, float $paid = 0, string $no = '') => (int) insert('invoices', ['invoice_no' => $no ?: 'OA-' . $cid . '-' . $d, 'invoice_type' => 'non_gst', 'customer_id' => $cid, 'customer_name' => 'x', 'invoice_date' => $d,
        'subtotal' => $t, 'taxable_value' => $t, 'total' => $t, 'paid_amount' => $paid, 'payment_mode' => 'Credit', 'status' => $paid > 0 ? 'partial' : 'unpaid']);
    $day = fn(int $n) => date('Y-m-d', strtotime("-$n days"));
    $old = $bill($c, $day(45), 370); $new = $bill($c, $day(5), 200, 50);
    eq([bill_with_due(one('SELECT * FROM invoices WHERE id = ?', [$old]))['status'], customer_balance($c)], ['unpaid', 520.0], 'nothing paid yet');
    $row = fn(string $a) => array_values(array_filter(app($a, ['q' => 'On Account'])['rows'], fn($r) => $r['id'] === $c))[0];
    eq([$row('customers')['balance'], $row('customers')['due_days']], [520, 45], 'due and days in the search');
    $good(app('payment', ['customer_id' => $c, 'amount' => 370, 'mode' => 'Cash']));
    $r = app('bill', ['id' => $old])['bill']; eq([$r['status'], $r['due'], $r['paid'], $r['on_account'], $r['party_id']], ['paid', 0, 370, 370, $c], 'the old bill');
    $r = app('bill', ['id' => $new])['bill']; eq([$r['status'], $r['due'], $r['paid']], ['partial', 150, 50], 'the newer bill'); eq($row('customers')['due_days'], 5, 'days of the newer one');
    $d = []; foreach (app('customer', ['id' => $c])['bills'] as $b) $d[$b['id']] = $b['due']; eq([$d[$old], $d[$new]], [0, 150], 'bills of the customer');
    $ids = fn(array $p) => array_column(app('bills', $p + ['q' => 'OA-'])['rows'], 'id'); eq($ids(['show' => 'unpaid']), [$new], 'unpaid only'); eq($ids(['sort' => 'due'])[0], $new, 'highest due');
    $good(app('payment', ['customer_id' => $c, 'amount' => 150, 'mode' => 'Cash'])); eq($ids(['show' => 'unpaid']), [], 'all settled');
    eq([app('bill', ['id' => $new])['bill']['due'], app('bill', ['id' => $new])['upi'], $row('customers')['due_days']], [0, null, null]);
    [$st, $h] = web("admin/invoices/view.php?id=$new"); eq($st, 200); has_ok(str_contains($h, 'Paid in full') && str_contains($h, 'Of this, paid on account'), 'website bill');
    foreach (['admin/invoices/index.php?range=all&status=paid' => 1, 'admin/invoices/index.php?range=all&status=unpaid' => 0, 'admin/reports/sales.php?range=all&status=paid' => 1] as $p => $there) { [$st, $h] = web($p . '&from=' . $day(60) . '&to=' . $day(0)); eq([$st, str_contains($h, 'OA-' . $c)], [200, (bool) $there], $p); }
    eq(scalar('SELECT status FROM invoices WHERE id = ?', [$old]), 'unpaid', 'nothing is rewritten');
    // the direct customers' account: a bill there is settled the same way, and its name opens the account
    $b = $bill($direct, $day(0), 370, 0, 'OA-direct'); $was = customer_balance($direct); $good(app('payment', ['customer_id' => $direct, 'amount' => max(370, $was), 'mode' => 'Cash']));
    $r = app('bill', ['id' => $b])['bill']; eq([$r['status'], $r['due'], $r['customer_id'], $r['party_id']], ['paid', 0, null, $direct]);
});
test('app 1.69: suppliers with what we owe and the days; prices in every product search; dealer price in the app', function () use ($good, $item, $sup) {
    $s = (int) insert('suppliers', ['name' => 'Days Agency']); insert('purchases', ['supplier_id' => $s, 'bill_no' => 'D1', 'bill_date' => date('Y-m-d', strtotime('-12 days')), 'subtotal' => 900, 'total' => 900]);
    $r = app('suppliers', ['q' => 'Days'])['rows'][0]; eq([$r['balance'], $r['due_days']], [900, 12]); $f = app('find', ['q' => 'Days'])['suppliers'][0]; eq([$f['balance'], $f['due_days']], [900, 12]);
    foreach (['admin/suppliers/index.php', 'admin/customers/index.php', 'admin/customers/collect.php', 'admin/purchases/edit.php', 'admin/purchases/order.php', 'admin/purchases/return.php', 'admin/purchases/reorder.php', 'admin/invoices/edit.php', 'admin/invoices/credit_note.php', 'admin/invoices/quick.php', 'admin/invoices/day_bills.php', 'admin/quotations/edit.php', 'admin/stock/issues.php', 'admin/items/edit.php', 'admin/items/product.php', 'admin/index.php', 'admin/reports/sales.php'] as $p) {
        [$st, $h] = web($p); eq($st, 200, $p); has_ok(!preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)/', $h), "$p: " . substr(strip_tags((string) strstr($h, '<b>')), 0, 200)); }
    has_ok(str_contains(web('admin/purchases/edit.php')[1], '12 days'), 'due in the supplier list of a purchase');
    $good(app('item_prices', ['item_id' => $item, 'sale' => 118, 'purchase' => 59, 'dealer' => 94.4]));
    $v = app('item_view', ['id' => $item])['item']; eq([$v['price'], $v['cost'], $v['dealer']], [118, 59, 94.4]); eq((float) scalar('SELECT dealer_price FROM items WHERE id = ?', [$item]), 80.0, 'kept before GST');
    foreach (['stock' => 'cost', 'bill_items' => 'cost', 'purchase_items' => 'rate'] as $a => $k) { $r = app($a, ['q' => 'BRAKE PAD'])['rows'][0]; eq([$r['price'], $r['dealer'], $r[$k]], [118, 94.4, $k === 'rate' ? 50 : 59], $a); }
    $f = app('find', ['q' => 'BRAKE PAD'])['items'][0]; eq([$f['price'], $f['dealer'], $f['cost']], [118, 94.4, 59]);
    $n = app('item_save', ['name' => 'DEALER TEST', 'gst' => 18, 'unit' => 'pcs', 'sale' => 236, 'dealer' => 118, 'purchase' => 59]); $good($n); $g = app('item_get', ['id' => $n['item']['id']])['item']; eq([$g['sale'], $g['dealer']], [236, 118], 'new product');
    $good(app('item_update', ['id' => $g['id'], 'name' => 'DEALER TEST', 'gst' => 18, 'unit' => 'pcs', 'sale' => 236, 'dealer' => ''])); eq(app('item_get', ['id' => $g['id']])['item']['dealer'], 0, 'emptied');
    $good(app('item_update', ['id' => $g['id'], 'name' => 'DEALER TEST', 'gst' => 18, 'unit' => 'pcs', 'sale' => 236]));
});

test('app 1.69: money from a bank message is settled with a new bill: once, the rest stays in the account', function () use ($good, $item, $direct) {
    $c = (int) insert('customers', ['name' => 'Bank Bill Motors']); $at = time() * 1000; $n = fn() => (int) scalar('SELECT COUNT(*) FROM invoices');
    $msg = fn(string $ref, float $amt) => ['kind' => 'in', 'amount' => $amt, 'who' => 'SELVAM', 'ref' => $ref, 'acc' => '0007', 'at' => $at, 'k' => $ref, 'upi' => true];
    $save = fn(array $x) => app('bill_save', $x + ['type' => 'non_gst', 'mode' => 'UPI', 'keep_extra' => 1, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 100, 'disc' => 0]]]);
    $r = $save(['customer_id' => $c, 'paid' => 150, 'bank_msg' => $msg('900000000001', 150)]); $good($r);
    eq([$r['paid'], $r['balance'], $r['bank_saved']], [100, -50, true], json_encode($r)); eq(customer_balance($c), -50.0, 'advance kept');
    $was = $n(); $x = $save(['customer_id' => $c, 'paid' => 150, 'bank_msg' => $msg('900000000001', 150)]); eq([$x['ok'], $n()], [false, $was], 'the same message again: no second bill');
    $look = app('bank_look', ['rows' => [$msg('900000000001', 150), $msg('900000000002', 60)]]); eq(array_column($look['rows'], 'done'), [true, false]); eq($look['rows'][1]['last']['id'], $c, 'the same name next time');
    $r = $save(['paid' => 60, 'bank_msg' => $msg('900000000003', 60)]); $good($r); eq([$r['paid'], $r['total'], $r['bank_saved']], [60, 100, true], 'walk-in, part paid');
    eq(app('bank_log')['rows'][0]['party'], 'Bill ' . $r['no']);
    $was = $n(); eq($save(['customer_id' => $c, 'paid' => 5, 'bank_msg' => ['kind' => 'out'] + $msg('900000000004', 5)])['ok'], false, 'money that went out'); eq($n(), $was, 'rolled back');
    $r = $save(['customer_id' => $c, 'paid' => 100]); $good($r); eq($r['bank_saved'], false, 'an ordinary bill');
    $k = (int) insert('customers', ['name' => 'Cash Over']); $good(app('bill_save', ['type' => 'non_gst', 'mode' => 'Cash', 'customer_id' => $k, 'paid' => 150, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 100, 'disc' => 0]]])); eq(customer_balance($k), 0.0, 'cash over: change is given back, as before');
});

test('app 1.69: a bill is shared with its photos and PDFs when asked', function () use ($good, $item, $cust) {
    $im = imagecreatetruecolor(40, 30); ob_start(); imagejpeg($im); $jpg = base64_encode(ob_get_clean());
    $r = app('bill_save', ['type' => 'non_gst', 'mode' => 'Cash', 'customer_id' => $cust, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 10, 'disc' => 0]],
        'photos' => ['data:image/jpeg;base64,' . $jpg, ['data' => 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"), 'name' => 'card.pdf']]]); $good($r);
    $f = app('bill_share', ['id' => $r['id'], 'fmt' => 'receipt', 'lang' => 'en'])['files']; eq(array_column($f, 'mime'), ['image/jpeg', 'application/pdf']);
    eq([substr(file_get_contents($f[0]['url']), 0, 2), substr(file_get_contents($f[1]['url']), 0, 5)], ["\xFF\xD8", '%PDF-'], 'the files themselves');
    has_ok(!str_starts_with((string) @file_get_contents(str_replace('sig=', 'sig=0', $f[0]['url'])), "\xFF\xD8"), 'not without the signature');
    [$st, $h] = web('admin/invoices/view.php?id=' . $r['id']); eq($st, 200); has_ok(preg_match('/const BILL_ATT = (\[.*?\]);/', $h, $m) && count(json_decode($m[1], true)) === 2, 'website: asks too');
    $x = app('bill_save', ['type' => 'non_gst', 'mode' => 'Cash', 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 10, 'disc' => 0]]]); eq(app('bill_share', ['id' => $x['id']])['files'], [], 'nothing kept: nothing to ask');
});

test('a scanned code on a bill: the barcode or the maker\'s part number finds the one product', function () {
    $a = insert('items', ['name' => 'OIL FILTER X', 'part_number' => 'OFX1', 'unit' => 'pcs', 'stock_qty' => 5, 'sale_price' => 50, 'gst_rate' => 18, 'barcode' => '8901234567894']);
    $b = insert('items', ['name' => 'AIR FILTER Y', 'part_number' => 'AFY1', 'unit' => 'pcs', 'stock_qty' => 5, 'sale_price' => 70, 'gst_rate' => 18, 'mfr_part_no' => 'MK-77-201']);
    $ids = fn(string $q) => array_column(app('bill_items', ['q' => $q])['rows'], 'id');
    eq($ids('8901234567894'), [$a]); eq($ids('MK-77-201'), [$b]); eq($ids('0000000000'), []);
});

test('bills by bill date, purchases by purchase date; one-tap periods on every report page', function () use ($good, $item, $sup) {
    $d = fn(int $n) => date('Y-m-d', strtotime("-$n days"));
    $b = $good(app('bill_save', ['type' => 'non_gst', 'mode' => 'Cash', 'date' => $d(40), 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 10, 'disc' => 0]]]))['id'];
    q('UPDATE invoices SET invoice_date = ? WHERE id = ?', [$d(40), $b]);
    $ids = fn(string $a, array $p) => array_column($good(app($a, $p))['rows'], 'id');
    eq($ids('bills', ['from' => $d(40), 'to' => $d(40)]), [(int) $b]); eq(in_array((int) $b, $ids('bills', ['from' => $d(6), 'to' => $d(0)]), true), false); eq(in_array((int) $b, $ids('bills', []), true), true, 'all dates');
    $p = $good(app('purchase_save', ['supplier_id' => $sup, 'bill_no' => 'DT-9', 'bill_date' => $d(41), 'mode' => 'Cash', 'paid' => 0, 'lines' => [['item_id' => $item, 'qty' => 1, 'rate' => 10, 'gst' => 18]]]))['id'];
    eq($ids('purchases', ['from' => $d(41), 'to' => $d(41)]), [(int) $p]); eq($ids('purchases', ['from' => $d(41), 'to' => $d(0), 'q' => 'DT-9']), [(int) $p]); eq($ids('purchases', ['from' => $d(45), 'to' => $d(42)]), []);
    [$f, $t] = date_preset('last_fy'); eq([substr($f, 4), substr($t, 4), (int) $t - (int) $f], ['-04-01', '-03-31', 1]); eq([substr(date_preset('quarter')[0], 8), date_preset('quarter')[1]], ['01', today()]);
    foreach (['reports/sales', 'reports/purchases', 'reports/customers', 'reports/expenses', 'reports/daybook', 'reports/index', 'reports/pnl', 'reports/tile', 'stock/report'] as $pg) {
        [$st, $h] = web("admin/$pg.php?from=$f&to=$t" . ($pg === 'stock/report' ? '&tab=spend' : '')); eq([$st, substr_count($h, 'Last financial year</a>'), str_contains($h, 'class="on" href="?from=' . $f), str_contains($h, 'Fatal')], [200, 1, true, false], $pg);
    }
});

test('Collect page: the money of a day by mode, with bills and old balance apart, the same total as Home', function () use ($good, $item, $uid) {
    $d = date('Y-m-d', strtotime('-70 days')); $p = date('Y-m-d', strtotime('-71 days'));   // days no other test uses
    $c = insert('customers', ['name' => 'Kumar Garage', 'opening_balance' => 5000]);
    $b = $good(app('bill_save', ['type' => 'non_gst', 'mode' => 'UPI', 'customer_id' => $c, 'date' => $d, 'lines' => [['item_id' => $item, 'qty' => 2, 'rate' => 100, 'disc' => 0]]]))['id'];
    q('UPDATE invoices SET invoice_date = ? WHERE id = ?', [$d, $b]);
    foreach ([[300, 'Cash', $d], [150, 'UPI', $d], [100, 'Cash', $p]] as [$v, $m, $on]) $good(app('payment', ['customer_id' => $c, 'amount' => $v, 'mode' => $m, 'paid_on' => $on]));
    insert('customer_payments', ['customer_id' => $c, 'amount' => 999, 'mode' => 'Cash', 'paid_on' => $d, 'account_only' => 1]);   // an imported credit book is not a collection
    insert('customer_payments', ['customer_id' => $c, 'amount' => -50, 'mode' => 'Cash', 'paid_on' => $d]);                        // a refund neither
    $r = $good(app('collections', ['from' => $d, 'to' => $d]));
    eq([$r['total'], $r['count'], $r['on_bills'], $r['old_dues'], $r['prev']['from'], $r['prev']['total'], $r['route'], $r['awaiting']], [650, 3, 200, 450, $p, 100, false, null]);
    eq(array_column($r['modes'], 'v', 'name'), ['UPI' => 350, 'Cash' => 300]);
    eq(array_slice(array_column($good(app('tile_report', ['kind' => 'collected', 'from' => $d, 'to' => $d]))['cols'], 0), -1), ['v'], 'the app takes the last column as the amount');
    eq($r['total'], $good(app('tile_report', ['kind' => 'collected', 'from' => $d, 'to' => $d]))['total'], 'the same as the report behind the Home figure');
    has_ok(!isset($r['rows'][0]['by']) && !isset($r['rows'][0]['place']), 'a normal shop: not who, not where');
    $t = array_column($r['rows'], 'time', 'src'); has_ok(preg_match('/^\d\d:\d\d$/', (string) $t['pay']) === 1, 'with the time'); eq($t['bill'], null, 'a bill entered on another day: no time');
    $u = $good(app('collections', ['from' => $d, 'to' => $d, 'mode' => 'UPI'])); eq([count($u['rows']), $u['total']], [2, 650], 'one mode: only the list changes');
    eq($good(app('me'))['collections'], true);
    [$st, $h] = web("admin/reports/tile.php?kind=collected&from=$d&to=$d"); eq([$st, str_contains($h, 'Kumar Garage'), str_contains($h, '<th>Time</th>')], [200, true, true], 'website');
});
test('Collect page: a login without the reports sees only the money it took', function () use ($good, $uid) {
    $d = date('Y-m-d', strtotime('-72 days')); $c = insert('customers', ['name' => 'Mani']);
    $role = insert('roles', ['slug' => 'counter', 'name' => 'Counter']);
    foreach (['dashboard.view', 'bills.view'] as $x) insert('role_permissions', ['role_id' => $role, 'perm' => $x, 'allowed' => 0]);
    $u = insert('users', ['name' => 'Counter', 'username' => 'counter', 'password_hash' => 'x', 'role' => 'counter']);
    insert('mobile_tokens', ['user_id' => $u, 'token_hash' => hash('sha256', 'ctok')]);
    foreach ([[$uid, 700], [$u, 40]] as [$by, $v]) insert('customer_payments', ['customer_id' => $c, 'amount' => $v, 'mode' => 'Cash', 'paid_on' => $d, 'created_by' => $by]);
    $r = app('collections', ['from' => $d, 'to' => $d], 'ctok'); $good($r);
    eq([$r['own'], $r['total'], count($r['rows'])], [true, 40, 1]);
});

test('website: purchases by supplier, status and search; goods sent back count as settled', function () use ($item) {
    $d = date('Y-m-d', strtotime('-75 days')); $s1 = insert('suppliers', ['name' => 'Filter One']); $s2 = insert('suppliers', ['name' => 'Filter Two']);
    $mk = function (int $s, string $no, float $paid) use ($d, $item) { $id = insert('purchases', ['supplier_id' => $s, 'bill_no' => $no, 'bill_date' => $d, 'subtotal' => 100, 'gst_amount' => 18, 'total' => 118, 'paid_amount' => $paid]);
        insert('purchase_items', ['purchase_id' => $id, 'item_id' => $item, 'description' => $no === 'PF-3' ? 'CHAIN KIT' : 'BRAKE PAD', 'qty' => 1, 'rate' => 100, 'gst_rate' => 18, 'amount' => 100]); return $id; };
    $mk($s1, 'PF-1', 118); $mk($s1, 'PF-2', 50); $mk($s2, 'PF-3', 0); $r4 = $mk($s2, 'PF-4', 0);
    insert('purchase_returns', ['purchase_id' => $r4, 'supplier_id' => $s2, 'return_no' => 'PRF-4', 'return_date' => $d, 'total' => 118]);
    $see = function (string $x) use ($d): array { [$st, $h] = web("admin/purchases/index.php?from=$d&to=$d&$x"); eq([$st, str_contains($h, 'Fatal')], [200, false], $x); preg_match_all('/fw-semibold">(PF-\d)</', $h, $m); sort($m[1]); return $m[1]; };
    eq($see(''), ['PF-1', 'PF-2', 'PF-3', 'PF-4']); eq($see('status=paid'), ['PF-1', 'PF-4'], 'paid'); eq($see('status=partial'), ['PF-2'], 'partial'); eq($see('status=unpaid'), ['PF-3'], 'unpaid');
    eq($see("supplier=$s1"), ['PF-1', 'PF-2'], 'supplier'); eq($see('q=chain'), ['PF-3'], 'a product on the bill'); eq($see('q=PF-2'), ['PF-2']); eq($see('q=filter+two&status=unpaid'), ['PF-3'], 'together'); eq($see('q=zzz'), []);
    foreach (['new', 'old', 'amount', 'due', 'name'] as $o) eq(count($see("sort=$o")), 4, $o);
});

test('app 1.75 + website: from / into which account, cheque passed and covered, transfer, default accounts', function () use ($good, $rem, $row, $uid) {
    $t = today(); $o = date('Y-m-d', strtotime('-3 days'));
    $c1 = insert('bank_accounts', ['name' => 'Current A', 'opening_balance' => 6000, 'opening_date' => $o, 'modes' => 'UPI,Card,Bank Transfer', 'is_default' => 1]);
    $c2 = insert('bank_accounts', ['name' => 'CCA B', 'opening_balance' => 210, 'opening_date' => $o, 'modes' => 'Cheque']);
    $s = insert('suppliers', ['name' => 'Oakes Ltd']); $c = insert('customers', ['name' => 'Kmn Works']);
    $i = $good(app('me'))['accounts']; eq([array_column($i['banks'], 'id'), $i['cheque'], $i['def']['out']['UPI'], $i['manage']], [[$c1, $c2], $c2, $c1, true]);
    $bal = fn() => $good(app('money_balances'))['bal']; $b0 = $bal();
    $id = $rem(['supplier_id' => $s, 'amount' => 5000, 'title' => 'Cheque given', 'note' => '72010049']);
    $r = $good(app('task_settle', ['id' => $id, 'amount' => 5000, 'mode' => 'Cheque', 'seen' => $t, 'account_id' => $c2, 'passed' => '1', 'passed_on' => $t, 'topup' => json_encode([$c1 => 4500, 'out' => 500])]));
    $b = $bal(); eq([$b[$c1] - $b0[$c1], $b[$c2] - $b0[$c2], $row($id)['status'], $r['slip']['edit']['acc']], [-4500, 0, 'done', $c2]);
    $r = $good(app('supplier_payment', ['supplier_id' => $s, 'amount' => 100, 'mode' => 'Cheque', 'account_id' => $c2, 'passed' => '0']));
    $D = $good(app('cash_day')); $q = array_values(array_filter($D['cheques'], fn($x) => $x['id'] === $r['id'])); eq([$q[0]['acc'], $q[0]['out'], $D['defaults']], [$c2, true, ['in' => $c1, 'out' => $c1, 'cheque' => $c2]]);
    $good(app('cheque_pass', ['source' => 'supplier_payment', 'id' => $r['id'], 'account_id' => $c2, 'passed_on' => $t])); eq($bal()[$c2], 110); eq(app('cheque_pass', ['source' => 'supplier_payment', 'id' => $r['id'], 'account_id' => $c2])['ok'], false);
    $good(app('money_transfer', ['from' => 'out', 'to' => $c2, 'amount' => 50, 'on' => $t])); eq($bal()[$c2], 160); eq(app('money_transfer', ['from' => $c2, 'to' => $c2, 'amount' => 50])['ok'], false);
    $good(app('expense_save', ['category' => 'Tea', 'amount' => 10, 'mode' => 'UPI', 'account_id' => $c2])); eq($bal()[$c2], 150);
    $good(app('payment', ['customer_id' => $c, 'amount' => 20, 'mode' => 'UPI', 'account_id' => $c2])); eq($bal()[$c2], 170);
    eq(app('payment', ['customer_id' => $c, 'amount' => 20, 'mode' => 'UPI', 'account_id' => 999])['ok'], false); eq((int) scalar("SELECT COUNT(*) FROM customer_payments WHERE customer_id = ?", [$c]), 1, 'nothing half saved');
    $was = $bal(); eq($good(app('money_defaults_save', ['in' => $c2, 'out' => $c1, 'cheque' => $c2]))['accounts']['def']['in']['UPI'], $c2); eq($bal(), $was);
    foreach (["admin/customers/view.php?id=$c", "admin/suppliers/view.php?id=$s", 'admin/expenses/index.php', 'admin/reminders/index.php?tab=todo'] as $p) { [$code, $h] = web($p); eq($code, 200, $p); has_ok(str_contains($h, 'data-ma=') && !str_contains($h, '<b>Warning'), $p); }
    foreach (['overview', 'day', 'book', 'entries', 'cheques', 'accounts'] as $x) { [$code, $h] = web("admin/books/index.php?tab=$x"); has_ok($code === 200 && !str_contains($h, '<b>Warning') && str_contains($h, $x === 'accounts' ? 'name="def_out"' : 'Cash'), $x); }
    web("admin/suppliers/view.php?id=$s", ['action' => 'pay', 'amount' => 30, 'mode' => 'UPI', 'account_id' => $c2, 'passed' => '0']); eq($bal()[$c2], 140);
    web("admin/expenses/index.php", ['action' => 'add', 'category' => 'Tea', 'amount' => 4, 'spent_on' => $t, 'mode' => 'UPI', 'account_id' => $c2]); eq($bal()[$c2], 136);
    web('admin/books/index.php', ['action' => 'transfer', 'from_acc' => $c1, 'to_acc' => $c2, 'amount' => 14, 'entry_date' => $t]); eq($bal()[$c2], 150);
    $r = $good(app('supplier_payment', ['supplier_id' => $s, 'amount' => 400, 'mode' => 'Cheque', 'account_id' => $c2]));
    [, $h] = web('admin/books/index.php', ['action' => 'cheque', 'source' => 'supplier_payment', 'source_id' => $r['id'], 'status' => 'cleared', 'status_date' => $t, 'bank_account_id' => $c2]); has_ok(str_contains($h, 'is short by') && str_contains($h, 'value="250"'), 'asks where the money came from');
    [$code, $h] = web('admin/api/money_balances.php'); eq(json_decode($h, true)['bal'][$c2], -250);
});

if (in_array('--keep', $argv, true)) { echo "http://127.0.0.1:$port/ token tok, customer $cust, supplier $sup, item $item\n"; for ($i = 0; $i < 600 && !is_file(sys_get_temp_dir() . '/vendhan_home_stop'); $i++) sleep(1); @unlink(sys_get_temp_dir() . '/vendhan_home_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
