<?php
/**
 * App 1.68: photos and PDFs with a reminder (V071, includes/reminder_files.php) and behind an opening balance (party_files), on the website and
 * in the app. Runs the site on PHP's own server against a throwaway database (dropped at the end).
 *
 *   php tests/reminder_files.php           (--keep: leave the server running; touch /tmp/vendhan_att_stop ends it)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_att');
$tmp = sys_get_temp_dir() . '/vendhan_att_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_att');
$root->exec('CREATE DATABASE vendhan_test_att CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_att');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/reminder_files.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_att'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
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
$port = 8981;
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_att');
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

$pdfBin = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$pdf = 'data:application/pdf;base64,' . base64_encode($pdfBin);
file_put_contents("$tmp/o.pdf", $pdfBin); file_put_contents("$tmp/bad.txt", 'hello');
$get = function (string $u): array { $b = (string) file_get_contents($u, false, stream_context_create(['http' => ['ignore_errors' => true]])); return [$b, implode("\n", $http_response_header)]; };
$local = fn(string $u) => preg_replace('#^https?://[^/]+#', "http://127.0.0.1:$port", $u);
$task = fn(array $x = []) => (int) $good(app('task_save', $x + ['kind' => 'cheque', 'party' => "s:$sup", 'title' => 'Cheque given', 'amount' => 500, 'cheque_no' => '123', 'date' => today(), 'remind_before' => 1, 'repeat' => 'none']))['id'];

echo "Photos and PDFs with reminders and opening balances\n";
$ids = [];
test('app: a cheque reminder with a photo and a PDF', function () use ($good, $task, $url, $pdf, $get, $local, &$ids) {
    $a = $good(app('me'))['att']; eq([$a['task'], $a['opening'], $a['pdf_max'] > 0], [REMINDER_FILES_MAX, PARTY_FILES_PER_PARTY, true], 'session');
    $ids['t'] = $task();
    $good(app('att_add', ['of' => 'task', 'id' => $ids['t'], 'file' => $url])); $r = $good(app('att_add', ['of' => 'task', 'id' => $ids['t'], 'file' => $pdf, 'name' => 'cheque copy.pdf']));
    eq([count($r['files']), isset($r['files'][0]['thumb']), $r['files'][1]['pdf'], $r['files'][1]['name'], $r['rights']['del']], [2, true, true, 'cheque copy.pdf', true], 'list');
    eq(array_column($good(app('tasks'))['rows'], 'files', 'id')[$ids['t']], 2, 'count in the list');
    eq(str_starts_with($good(app('att_view', ['of' => 'task', 'id' => $ids['t'], 'file_id' => $r['files'][0]['id']]))['photo'], 'data:image/jpeg'), true, 'photo');
    [$b, $h] = $get($local($good(app('att_view', ['of' => 'task', 'id' => $ids['t'], 'file_id' => $r['files'][1]['id']]))['url'])); eq([str_starts_with($b, '%PDF-'), stripos($h, 'application/pdf') !== false], [true, true], 'pdf link');
});
test('app: bad file, limit, wrong record refused', function () use ($good, $task, $url, $cust) {
    $t = $task();
    eq(app('att_add', ['of' => 'task', 'id' => $t, 'file' => 'data:image/png;base64,' . base64_encode('<?php x')])['ok'], false, 'not a picture');
    for ($i = 0; $i < REMINDER_FILES_MAX; $i++) $r = $good(app('att_add', ['of' => 'task', 'id' => $t, 'file' => $url]));
    eq(str_contains(app('att_add', ['of' => 'task', 'id' => $t, 'file' => $url])['error'] ?? '', 'At most'), true, 'limit');
    $f = $r['files'][0]['id']; $t2 = $task();
    eq(app('att_view', ['of' => 'task', 'id' => $t2, 'file_id' => $f])['ok'], false, 'file of another reminder');
    $good(app('att_del', ['of' => 'task', 'id' => $t2, 'file_id' => $f])); eq(count(reminder_files($t)), REMINDER_FILES_MAX, 'not removed through another');
    eq(count($good(app('att_del', ['of' => 'task', 'id' => $t, 'file_id' => $f]))['files']), REMINDER_FILES_MAX - 1, 'removed');
    eq(app('att_list', ['of' => 'task', 'id' => 99999])['ok'], false, 'no reminder');
});
test('app: settling a cheque keeps its photo with the payment (the PDF stays with the reminder)', function () use ($good, &$ids) {
    $r = $good(app('task_settle', ['id' => $ids['t'], 'amount' => 500, 'mode' => 'Cheque', 'date' => today()]));
    $p = (int) scalar("SELECT MAX(id) FROM supplier_payments"); eq([$p > 0, count(payment_files('supplier', $p)), count(reminder_files($ids['t']))], [true, 1, 2], 'photo copied');
});
test('app: opening balance of a customer, apart from the shop photo', function () use ($good, $url, $pdf, $get, $local, &$ids) {
    $c = $ids['c'] = (int) $good(app('customer_save', ['name' => 'Old Book Motors', 'type' => 'retail', 'ob_kind' => 'owe', 'opening_balance' => 900]))['id'];
    $good(app('att_add', ['of' => 'opening', 'id' => $c, 'file' => $url])); $r = $good(app('att_add', ['of' => 'opening', 'id' => $c, 'file' => $pdf, 'name' => 'ledger.pdf']));
    $x = $good(app('customer', ['id' => $c]))['customer']; eq([$x['old_files'], (bool) $x['photo'], (float) $x['opening_balance']], [2, false, 900.0], 'customer');
    $good(app('customer_save', ['id' => $c, 'name' => 'Old Book Motors', 'type' => 'retail', 'ob_kind' => 'owe', 'opening_balance' => 900, 'photo' => $url]));
    $x = $good(app('customer', ['id' => $c]))['customer']; eq([$x['old_files'], (bool) $x['photo']], [2, true], 'shop photo is its own');
    $shop = (int) scalar("SELECT id FROM party_files WHERE party_id = ? AND kind = 'shop'", [$c]);
    eq(app('att_view', ['of' => 'opening', 'id' => $c, 'file_id' => $shop])['ok'], false, 'shop photo not through here');
    $good(app('att_del', ['of' => 'opening', 'id' => $c, 'file_id' => $shop])); eq((bool) $good(app('customer', ['id' => $c]))['customer']['photo'], true, 'nor removed');
    [$b] = $get($local($good(app('att_view', ['of' => 'opening', 'id' => $c, 'file_id' => $r['files'][1]['id']]))['url'])); eq(str_starts_with($b, '%PDF-'), true, 'pdf link');
    eq(count($good(app('att_del', ['of' => 'opening', 'id' => $c, 'file_id' => $r['files'][0]['id']]))['files']), 1, 'removed');
});
test('website: reminder form with photo and PDF, viewer, remove, delete', function () use ($tmp, $sup, $pdfBin) {
    $post = ['action' => 'task_save', 'kind' => 'cheque', 'party' => "s:$sup", 'title' => 'Web cheque', 'amount' => '70', 'due_date' => today(), 'remind_before' => 1, 'repeat_every' => 'none'];
    web('admin/reminders/index.php?tab=todo', $post, ['task_files[0]' => "$tmp/p.jpg", 'task_files[1]' => "$tmp/o.pdf", 'task_files[2]' => "$tmp/bad.txt"]);
    $t = (int) scalar("SELECT MAX(id) FROM task_reminders"); $f = reminder_files($t); eq(array_column($f, 'pdf'), [0, 1], 'saved, the text file was not');
    [$c, $h] = web('admin/reminders/index.php?tab=todo'); eq([$c, str_contains($h, 'multipart/form-data'), str_contains($h, 'pf-pdf'), (bool) preg_match('/Warning|Fatal error|Notice:/', $h)], [200, true, true, false], 'list');
    [$c, $h] = web('admin/reminders/file.php?id=' . $f[0]['id'] . '&thumb=1'); eq([$c, substr($h, 0, 2)], [200, "\xFF\xD8"], 'photo'); eq(web('admin/reminders/file.php?id=' . $f[1]['id'])[1], $pdfBin, 'pdf');
    web('admin/reminders/index.php?tab=todo', ['id' => $t, 'remove_file[0]' => $f[0]['id']] + $post); eq(count(reminder_files($t)), 1, 'ticked one removed');
    web('admin/reminders/index.php?tab=todo', ['action' => 'task_delete', 'id' => $t]); eq([(int) scalar("SELECT COUNT(*) FROM task_reminders WHERE id = ?", [$t]), (int) scalar("SELECT COUNT(*) FROM reminder_files WHERE reminder_id = ?", [$t])], [0, 0], 'deleted with its files');
});
test('website: PDF behind an opening balance, customer and supplier', function () use ($tmp, $sup, $pdfBin, $cust) {
    foreach (['customer' => $cust, 'supplier' => $sup] as $k => $id) {
        web("admin/{$k}s/edit.php?id=$id", ['name' => ucfirst($k) . ' One', 'customer_type' => 'retail', 'state_code' => '33', 'opening_balance' => '500', 'ob_kind' => 'owe'], ['opening_files[0]' => "$tmp/o.pdf", 'opening_files[1]' => "$tmp/p.jpg"]);
        $f = party_files($k, $id); eq(array_column($f, 'pdf'), [1, 0], "$k saved"); eq(web('admin/party/file.php?id=' . $f[0]['id'])[1], $pdfBin, "$k pdf");
        foreach (['view', 'edit'] as $p) { [$c, $h] = web("admin/{$k}s/$p.php?id=$id"); eq([$c, str_contains($h, 'pf-pdf'), (bool) preg_match('/Warning:|Fatal error/', $h)], [200, true, false], "$k $p"); }
    }
});
test('a login with fewer rights; before V071 everything else works', function () use ($root, $uid, $url, $good, $task, $cust) {
    $u2 = insert('users', ['name' => 'S', 'username' => 's', 'password_hash' => 'x', 'role' => 'staff']); q("UPDATE mobile_tokens SET user_id = ?", [$u2]);
    q("UPDATE customers SET created_at = NOW() - INTERVAL 1 DAY WHERE id = ?", [$cust]);   // (files of a customer just made may be added without customers.edit)
    foreach (['customers.edit', 'reminders.send'] as $p) q("INSERT INTO role_permissions (role_id, perm, allowed) SELECT id, ?, 0 FROM roles WHERE slug = 'staff' ON DUPLICATE KEY UPDATE allowed = 0", [$p]);
    $t = (int) scalar("SELECT reminder_id FROM reminder_files LIMIT 1"); $f = (int) scalar("SELECT id FROM reminder_files WHERE reminder_id = ?", [$t]);
    eq([app('att_add', ['of' => 'opening', 'id' => $cust, 'file' => $url])['ok'], app('att_add', ['of' => 'task', 'id' => $t, 'file' => $url])['ok'], app('att_del', ['of' => 'task', 'id' => $t, 'file_id' => $f])['ok']], [false, false, false], 'may not change');
    $r = $good(app('att_list', ['of' => 'task', 'id' => $t])); eq([count($r['files']) > 0, $r['rights']['add']], [true, false], 'may look');
    $c = (int) $good(app('customer_save', ['name' => 'Made By Staff', 'type' => 'retail', 'opening_balance' => 10]))['id'];
    $good(app('att_add', ['of' => 'opening', 'id' => $c, 'file' => $url])); $r = $good(app('att_list', ['of' => 'opening', 'id' => $c])); eq([count($r['files']), $r['rights']['del']], [1, false], 'with the customer just made');
    q("UPDATE users SET party_scope = 1 WHERE id = ?", [$u2]);   // limited to its own customers / suppliers: none of these
    eq([app('att_list', ['of' => 'task', 'id' => $t])['ok'] ?? false, app('att_view', ['of' => 'task', 'id' => $t, 'file_id' => $f])['ok'] ?? false, app('att_list', ['of' => 'opening', 'id' => $cust])['ok'] ?? false], [false, false, false], 'limited login');
    q("UPDATE mobile_tokens SET user_id = ?", [$uid]);
    $root->exec('DROP TABLE vendhan_test_att.reminder_files');
    eq($good(app('me'))['att']['task'], 0, 'off'); $t = $task(); eq(app('att_add', ['of' => 'task', 'id' => $t, 'file' => $url])['ok'], false, 'refused');
    $good(app('tasks')); eq(web('admin/reminders/index.php?tab=todo')[0], 200, 'page');
    web('admin/reminders/index.php?tab=todo', ['action' => 'task_delete', 'id' => $t]); eq((int) scalar("SELECT COUNT(*) FROM task_reminders WHERE id = ?", [$t]), 0, 'delete');
});
if (in_array('--keep', $argv, true)) { $root->exec(file_get_contents(__DIR__ . '/../config/migrations/V071__reminder_files.sql')); $t = $task(); app('att_add', ['of' => 'task', 'id' => $t, 'file' => $url]); app('att_add', ['of' => 'task', 'id' => $t, 'file' => $pdf, 'name' => 'cheque.pdf']);
    echo "kept on $port, customer {$ids['c']}\n"; while (!file_exists("$tmp.stop") && !file_exists('/tmp/vendhan_att_stop')) sleep(1); @unlink('/tmp/vendhan_att_stop'); }
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
