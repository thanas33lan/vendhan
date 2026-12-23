<?php
/**
 * 2026-12-21: the day's closing on the website (Cash & Bank → Day closing) and in the app (API cash_day): summary, confirm with the
 * counted cash, a difference explained first, the top-bar alert. Runs the site on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/day_closing.php           (--keep: leave the server running; touch /tmp/vendhan_day_stop ends it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_day');
$tmp = sys_get_temp_dir() . '/vendhan_day_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_day');
$root->exec('CREATE DATABASE vendhan_test_day CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_day');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cash_day.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_day'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
$port = 8982;
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_day');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
foreach (['company_state_code' => '33', 'company_gstin' => '33ABCDE1234F1Z5', 'invoice_prefix' => 'VEN'] as $k => $v) save_setting($k, $v);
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

$y = date('Y-m-d', strtotime('-1 day')); $t = today();
save_setting('cash_opening_balance', '1000'); save_setting('cash_opening_date', date('Y-m-d', strtotime('-10 days')));
$bank = insert('bank_accounts', ['name' => 'Current account', 'opening_balance' => 5000, 'opening_date' => date('Y-m-d', strtotime('-10 days')), 'modes' => 'UPI,Bank Transfer', 'is_default' => 1]);
$cust = insert('customers', ['name' => 'Ravi Motors']); $sup = insert('suppliers', ['name' => 'Ganesh Agency']);
insert('invoices', ['invoice_no' => 'Y-1', 'invoice_type' => 'non_gst', 'customer_id' => $cust, 'customer_name' => 'Ravi Motors', 'invoice_date' => $y, 'total' => 900, 'paid_amount' => 900, 'payment_mode' => 'Cash', 'status' => 'paid', 'created_by' => $uid]);
insert('invoices', ['invoice_no' => 'Y-2', 'invoice_type' => 'non_gst', 'customer_id' => $cust, 'customer_name' => 'Ravi Motors', 'invoice_date' => $y, 'total' => 1200, 'paid_amount' => 1000, 'payment_mode' => 'UPI', 'status' => 'partial', 'created_by' => $uid]);
insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 300, 'mode' => 'Cash', 'paid_on' => $y, 'created_by' => $uid]);
insert('expenses', ['category' => 'Tea', 'amount' => 50, 'spent_on' => $y, 'mode' => 'Cash', 'created_by' => $uid]);
$books = 1000 + 900 - 300 - 50;   // 1550

echo "The day's closing\n";
test('app: cash_day gives the summary and asks to confirm yesterday', function () use ($good, $y, $books) {
    $r = $good(app('cash_day', ['day' => $y]));
    eq([$r['summary']['closing']['cash'], $r['summary']['bills_total']['credit'], $r['summary']['bills_total']['bank'], $r['state']['auto_on']], [$books, 200, 1000, today()], 'summary');
    eq($r['pending'], [$y], 'pending');
    eq(str_contains((string) $good(app('notes_poll'))['cash_alert'], 'Confirm the closing'), true, 'app alert');
});
test('website: the Day closing tab, the alert on top, a count that differs asks why', function () use ($y, $books) {
    [$c, $h] = web('admin/books/index.php?tab=day&day=' . $y);
    eq([$c, str_contains($h, 'Confirm the closing'), str_contains($h, 'Y-2'), str_contains($h, 'Paid to suppliers'), str_contains($h, 'Ganesh Agency'), str_contains($h, 'Expenses'), (bool) preg_match('/Warning:|Fatal error|Notice:|Deprecated:/', $h)],
       [200, true, true, true, true, true, false], 'page');
    eq(str_contains($h, 'tab=day&amp;day=' . $y) || str_contains($h, 'tab=day&day=' . $y), true, 'top-bar alert');
    [$c, $h] = web('admin/books/index.php?tab=day&day=' . $y, ['action' => 'day_close', 'day' => $y, 'counted' => $books - 20]);
    eq([$c, str_contains($h, 'Cash is less'), (bool) cash_day_row($y)], [200, true, false], 'difference');
    [$c, $h] = web('admin/books/index.php?tab=day&day=' . $y, ['action' => 'day_adjust', 'day' => $y, 'counted' => $books - 20, 'dir' => 'out', 'kind' => 'expense', 'amount' => 20, 'category' => 'Transport']);
    $r = cash_day_row($y);
    eq([$c, (bool) $r['closed_at'], (float) $r['closing'], (int) $r['closed_by'], str_contains($h, 'Closing confirmed')], [200, true, $books - 20, $GLOBALS['uid'], true], 'confirmed after the reason');
    eq(cash_pending(), [], 'nothing waits');
});
test('website: other tabs still fine; today shows the opening as yesterday\'s confirmed closing', function () {
    [$c, $h] = web('admin/books/index.php?tab=day');
    eq([$c, str_contains($h, 'confirmed by Owner'), (bool) preg_match('/Warning:|Fatal error|Notice:/', $h)], [200, true, false]);
    foreach (['overview', 'book', 'entries', 'cheques', 'accounts'] as $tb) eq(web('admin/books/index.php?tab=' . $tb)[0], 200, $tb);
    eq(web('admin/index.php')[0], 200, 'dashboard');
});
test('website: bank amount differs → asked first, then booked; opening balances of cash and every bank', function () use ($bank) {
    $t = today(); $books = book_rows($bank, $t, $t)['closing']; $cash = cash_book($t)['closing'];
    [$c, $h] = web('admin/books/index.php?tab=day', ['action' => 'day_close', 'day' => $t, 'counted' => $cash, "bank[$bank]" => $books - 40]);
    eq([$c, str_contains($h, 'The bank differs from the books'), (bool) (cash_day_row($t)['closed_by'] ?? 0)], [200, true, false], 'asked');
    [$c, $h] = web('admin/books/index.php?tab=day', ['action' => 'day_close', 'day' => $t, 'counted' => $cash, "bank[$bank]" => $books - 40, 'fix_banks' => 1]);
    eq([book_rows($bank, $t, $t)['closing'], (bool) cash_day_row($t)['closed_by']], [$books - 40, true], 'booked + confirmed');
    $o = date('Y-m-d', strtotime('-1 day'));
    [$c, $h] = web('admin/books/index.php?tab=day', ['action' => 'openings', 'open_date' => $o, 'open[0]' => 2000, "open[$bank]" => 1400]);   // confirmed days would change: asked first
    eq([$c, str_contains($h, 'Not saved yet'), str_contains($h, 'Save them anyway'), (float) scalar("SELECT opening_balance FROM bank_accounts WHERE id = ?", [$bank])], [200, true, true, 5000.0], 'openings asked');
    [$c, $h] = web('admin/books/index.php?tab=day', ['action' => 'openings', 'sure' => 1, 'open_date' => $o, 'open[0]' => 2000, "open[$bank]" => 1400]);
    eq([$c, str_contains($h, 'Opening balances saved'), (float) scalar("SELECT opening_balance FROM bank_accounts WHERE id = ?", [$bank]), scalar("SELECT v FROM settings WHERE k = 'cash_opening_date'")], [200, true, 1400.0, $o]);
});
test('app: openings and a bank difference through the API', function () use ($good, $bank) {
    $t = today();
    $r = app('cash_openings', ['date' => $t, 'amounts' => ['0' => 500, (string) $bank => 300]]); eq([$r['ok'], $r['ask'] ?? false], [false, true], 'asked first');
    eq($good(app('cash_openings', ['date' => $t, 'sure' => 1, 'amounts' => ['0' => 500, (string) $bank => 300]]))['total'], 800, 'openings');
    $D = $good(app('cash_day')); eq(array_column($D['openings'], 'amount'), [500, 300]);
    $cash = $D['book']['closing']; $bk = book_rows($bank, $t, $t)['closing'];
    $r = $good(app('cash_count', ['day' => $t, 'what' => 'close', 'counted' => $cash, 'banks' => [(string) $bank => $bk + 25]])); eq(count($r['bank_diffs'] ?? []), 1, 'asked');
    $good(app('cash_count', ['day' => $t, 'what' => 'close', 'counted' => $cash, 'banks' => [(string) $bank => $bk + 25], 'fix_banks' => 1]));
    eq(book_rows($bank, $t, $t)['closing'], $bk + 25, 'booked');
});
test('add a bank account: website (Day closing) and app; a name used twice is refused', function () use ($good) {
    [$c, $h] = web('admin/books/index.php?tab=day', ['action' => 'bank_add', 'name' => 'Indian Bank OD', 'opening' => '-2500', 'open_date' => today(), 'cheques' => 1]);
    $b = one("SELECT * FROM bank_accounts WHERE name = 'Indian Bank OD'");
    eq([$c, str_contains($h, 'Bank account added'), (float) $b['opening_balance'], $b['modes'], (int) $b['is_default']], [200, true, -2500.0, 'Cheque', 0]);
    eq(str_contains($h, 'Indian Bank OD'), true, 'in the opening list');
    $id = $good(app('bank_add', ['name' => 'SBI savings', 'opening' => 700, 'date' => today()]))['id'];
    eq(in_array('SBI savings', array_column($good(app('cash_day'))['openings'], 'name'), true), true, 'app sees it'); ok_id($id);
    eq(app('bank_add', ['name' => 'SBI savings'])['ok'] ?? null, false, 'twice');
});
test('merchant QR: added on the website, asked on a bill, deposited at the closing (app) and by the button (website)', function () use ($good, $bank, $cust) {
    global $uid; $t = today();
    [$c, $h] = web('admin/books/index.php?tab=accounts', ['action' => 'account', 'id' => 0, 'name' => 'G-Pay QR', 'is_qr' => 1, 'settles_to' => $bank, 'opening_balance' => 0, 'opening_date' => $t, 'active' => 1]);
    $q = one("SELECT * FROM bank_accounts WHERE name = 'G-Pay QR'"); $qid = (int) ($q['id'] ?? 0);
    eq([$c, (int) ($q['settles_to'] ?? 0), $q['modes'] ?? null, (int) ($q['is_default'] ?? 9), str_contains($h, 'Merchant QR →')], [200, $bank, null, 0, true], 'added');
    eq(array_column($good(app('me'))['accounts']['qr'], 'name'), ['G-Pay QR'], 'app login');
    $item = insert('items', ['name' => 'Chain', 'unit' => 'NOS', 'sale_price' => 100, 'stock_qty' => 50, 'gst_rate' => 0]);
    $B = ['type' => 'non_gst', 'customer_id' => $cust, 'mode' => 'UPI', 'lines' => [['item_id' => $item, 'qty' => 2, 'rate' => 100, 'disc' => 0]], 'extra_discount' => 0, 'paid' => 200, 'paid_for' => 'bill'];
    $id = $good(app('bill_save', $B + ['account_id' => $qid]))['id']; eq((int) scalar("SELECT account_id FROM invoices WHERE id = ?", [$id]), $qid, 'bill into the QR');
    $E = $good(app('bill_edit', ['id' => $id]))['bill']; eq($E['acc'], $qid, 'edit form');
    $good(app('bill_update', ['id' => $id, 'mode' => 'UPI', 'paid' => 200, 'lines' => [['item_id' => $item, 'desc' => 'Chain', 'gst' => 0, 'qty' => 2, 'rate' => 100, 'disc' => 0]]])); eq((int) scalar("SELECT account_id FROM invoices WHERE id = ?", [$id]), $qid, 'an older app keeps it');
    $good(app('payment', ['customer_id' => $cust, 'amount' => 50, 'mode' => 'UPI', 'account_id' => $qid]));
    $D = $good(app('cash_day')); eq([$D['qr_wait'][0]['amount'] ?? 0, in_array('G-Pay QR', array_column($D['banks'], 'name'), true)], [250, false], 'waiting');
    foreach (['overview', 'day', 'accounts', 'cheques', 'entries'] as $tb) { [$c, $h] = web('admin/books/index.php?tab=' . $tb); eq([$c, (bool) preg_match('/Warning:|Fatal error|Notice:|Deprecated:/', $h)], [200, false], $tb); }
    foreach (['admin/invoices/quick.php', 'admin/invoices/edit.php', 'admin/invoices/edit.php?id=' . $id] as $pg) { [$c, $h] = web($pg); eq([$c, str_contains($h, 'G-Pay QR'), (bool) preg_match('/Warning:|Fatal error|Notice:|Deprecated:/', $h)], [200, true, false], $pg); }
    $bk = book_rows($bank, $t, $t)['closing']; $x = ['day' => $t, 'what' => 'close', 'counted' => $D['book']['closing'], 'qr' => [(string) $qid => ['amount' => '100', 'rest' => 'wait']]];
    $r = $good(app('cash_count', $x + ['banks' => [(string) $bank => $bk]])); eq([$r['bank_diffs'][0]['diff'] ?? 0, book_rows($bank, $t, $t)['closing']], [-100, $bk], 'a bank figure without it: asked, nothing saved');
    $good(app('cash_count', $x + ['banks' => [(string) $bank => $bk + 100]])); eq([book_rows($bank, $t, $t)['closing'], qr_waiting()[0]['amount']], [$bk + 100, 150], 'deposited');
    [$c, $h] = web('admin/books/index.php?tab=overview', ['action' => 'qr_settle', 'id' => $qid, 'amount' => 148, 'on' => $t, 'rest' => 'charges']);
    eq([$c, book_rows($bank, $t, $t)['closing'], qr_waiting()], [200, $bk + 248, []], 'website button, 2 charges');
    eq(app('qr_settle', ['id' => $qid, 'amount' => 5])['ok'], false, 'nothing left');
});
function ok_id($id): void { if (!$id) throw new Exception('no id'); }
if (in_array('--keep', $argv, true)) { echo "kept on $port\n"; while (!file_exists('/tmp/vendhan_day_stop')) sleep(1); @unlink('/tmp/vendhan_day_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
