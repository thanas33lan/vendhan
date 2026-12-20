<?php
/**
 * App 1.67: bank messages (includes/bank_messages.php, V069): matched to customers, suppliers, loans and expenses, saved once,
 * remembered for the next message. Throwaway database `vendhan_test_bank`, dropped at the end.
 *   php tests/bank_messages.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_bank');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
// a copy of the code with every edition feature on (as in tests/app_home.php): the Demo edition has no expenses and no loans
$tmp = sys_get_temp_dir() . '/vendhan_bank_' . getmypid();
foreach (['', '/includes', '/config', '/config/migrations'] as $p) mkdir($tmp . $p, 0700);
foreach (['includes', 'config', 'config/migrations'] as $p) foreach (glob(dirname(__DIR__) . "/$p/*") as $f) if (is_file($f) && is_readable($f)) copy($f, "$tmp/$p/" . basename($f));
$lic = file_get_contents("$tmp/includes/licence.php");
file_put_contents("$tmp/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
require "$tmp/config/config.php";
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_bank');
$root->exec('CREATE DATABASE vendhan_test_bank CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_bank');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(function () use ($root, $tmp) {
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_bank');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
require_once "$tmp/includes/auth.php";
require_once "$tmp/includes/functions.php";
require_once "$tmp/includes/bank_messages.php";

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function refused(callable $fn, string $has): void { try { $fn(); } catch (RuntimeException $e) { if (!str_contains($e->getMessage(), $has)) throw new Exception('other message: ' . $e->getMessage()); return; } throw new Exception("not refused ($has)"); }
$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$d = fn(int $n) => date('Y-m-d', strtotime(today() . " $n days"));
$msg = fn(string $kind, $amt, string $who, string $ref, int $day = 0) => bank_message_clean(['kind' => $kind, 'amount' => $amt, 'who' => $who, 'ref' => $ref, 'acc' => '0007', 'at' => strtotime($d($day) . ' 10:00') * 1000]);
$save = fn(array $m, string $src, string $cat = '') => bank_message_save($m, $src, '', $cat, $uid);
$A = insert('suppliers', ['name' => 'Mani Auto Parts']); $B = insert('suppliers', ['name' => 'New Tyres']);
$C = insert('customers', ['name' => 'Ravi Motors']);

test('cheque: the number finds the right one of several ₹5000 cheques, and it clears on that day', function () use ($A, $B, $msg, $save, $d, $uid) {
    $p1 = insert('supplier_payments', ['supplier_id' => $A, 'amount' => 5000, 'mode' => 'Cheque', 'paid_on' => $d(-9)]);
    $p2 = insert('supplier_payments', ['supplier_id' => $B, 'amount' => 5000, 'mode' => 'Cheque', 'paid_on' => $d(-1)]);
    cheque_set_status('supplier_payment', $p1, 'pending', ['cheque_no' => '072010048'], $uid);
    $m = $msg('cheque', 5000, 'MANI P', '72010048'); $L = bank_message_look($m);
    eq($L['found'][0]['src'], "supplier_payments:$p1"); eq($L['found'][0]['sure'], true); eq(count($L['found']), 2);
    $n = scalar("SELECT COUNT(*) FROM supplier_payments");
    eq($save($m, "supplier_payments:$p1")['what'], 'cleared');
    eq(scalar("SELECT COUNT(*) FROM supplier_payments"), $n, 'no second payment');
    eq(one("SELECT status, status_date, cheque_no FROM cheques WHERE source_id = ?", [$p1]), ['status' => 'cleared', 'status_date' => today(), 'cheque_no' => '072010048']);
    eq(bank_message_look($m)['done'], true); refused(fn() => $save($m, "supplier_payments:$p2"), 'already saved');
});
test('cheque: no number known → nothing is sure, but the supplier of last time comes first', function () use ($A, $msg, $d) {
    insert('supplier_payments', ['supplier_id' => $A, 'amount' => 5000, 'mode' => 'Cheque', 'paid_on' => $d(-20)]);
    $L = bank_message_look($msg('cheque', 5000, 'MANI P', '72010049'));
    eq($L['last'], ['type' => 'supplier', 'id' => $A, 'name' => 'Mani Auto Parts']); eq($L['found'][0]['party'], $A); eq($L['found'][0]['sure'], false); eq(count($L['found']), 2);
});
test('cheque reminder: settled into the ledger once and cleared; another cheque number is not offered', function () use ($B, $msg, $save, $d, $uid) {
    $t = task_reminder_save(['kind' => 'cheque', 'party' => "s:$B", 'amount' => 7000, 'cheque_no' => '111222', 'due_date' => $d(0)], 0, $uid);
    eq(bank_message_look($msg('cheque', 7000, 'X', '999999'))['found'], []);
    $m = $msg('cheque', 7000, 'NEW TYRES', '111222'); $r = $save($m, "task:$t");
    eq($r['what'], 'cleared'); eq(scalar("SELECT status FROM task_reminders WHERE id = ?", [$t]), 'done');
    eq(scalar("SELECT COUNT(*) FROM supplier_payments WHERE supplier_id = ? AND amount = 7000", [$B]), 1); eq(scalar("SELECT status FROM cheques WHERE source_id = ?", [$r['source_id']]), 'cleared');
});
test('money out: supplier chosen once, picked by itself next time; a hand-typed payment is linked, not doubled', function () use ($B, $msg, $save) {
    $m = $msg('out', 1800, 'NEW T', '635054923000'); eq(bank_message_look($m)['last'], null);
    $r = $save($m, "supplier:$B"); eq($r['party'], 'New Tyres');
    eq(one("SELECT amount, mode, note FROM supplier_payments WHERE id = ?", [$r['source_id']]), ['amount' => '1800.00', 'mode' => 'Bank', 'note' => 'Bank · NEW T · Ref 635054923000']);
    $m2 = $msg('out', 950, 'New T', '635054923001'); eq(bank_message_look($m2)['last']['id'], $B);
    $h = insert('supplier_payments', ['supplier_id' => $B, 'amount' => 950, 'mode' => 'UPI', 'paid_on' => today()]);
    eq(bank_message_look($m2)['found'][0]['src'], "supplier_payments:$h"); eq($save($m2, "supplier_payments:$h")['what'], 'linked');
    eq(scalar("SELECT COUNT(*) FROM supplier_payments WHERE amount = 950"), 1);
    eq(scalar("SELECT note FROM supplier_payments WHERE id = ?", [$h]), 'Ref 635054923001', 'the typed payment gets the reference number');
    eq(bank_message_look($msg('out', 950, 'NEW T', '635054923002'))['found'], [], 'a linked one is not offered again');
});
test('money out: expense with its category, remembered', function () use ($msg, $save) {
    refused(fn() => $save($msg('out', 120, 'RAJ', '225700202000'), 'expense'), 'category');
    $r = $save($msg('out', 120, 'RAJ', '225700202000'), 'expense', 'Transport');
    eq(one("SELECT category, amount, paid_to, mode FROM expenses WHERE id = ?", [$r['source_id']]), ['category' => 'Transport', 'amount' => '120.00', 'paid_to' => 'RAJ', 'mode' => 'Bank Transfer']);
    eq(bank_message_look($msg('out', 90, 'RAJ', '225700202001'))['last'], ['type' => 'expense', 'id' => 0, 'name' => 'Transport']);
});
test('loan due: offered when an instalment of this amount is due; needs a bank account; goes down', function () use ($msg, $save, $d, $uid) {
    $l = loan_save(['lender' => 'Kumar Finance', 'principal' => 10000, 'repay_total' => 10000, 'emi_amount' => 1000, 'emi_every' => 'week', 'first_emi' => $d(0), 'taken_on' => $d(-7)], $uid);
    $m = $msg('out', 1000, 'KUMAR', '300000000001'); $L = bank_message_look($m);
    eq([$L['found'][0]['src'], $L['found'][0]['label']], ["loan:$l", 'loan due']);
    $l2 = loan_save(['lender' => 'Upi Finance', 'principal' => 2000, 'repay_total' => 2000, 'emi_amount' => 500, 'emi_every' => 'week', 'first_emi' => $d(0), 'taken_on' => $d(-7), 'into_acc' => -1], $uid); $cash = cash_book(today())['closing'];
    $save($msg('out', 500, 'UPIFIN', '300000000077'), "loan:$l2"); eq(scalar("SELECT from_acc FROM money_transfers WHERE loan_id = ? AND to_acc IS NULL", [$l2]), -1, 'no bank account yet: Bank / UPI'); eq(cash_book(today())['closing'], $cash, 'cash is not touched');
    $GLOBALS['bank'] = insert('bank_accounts', ['name' => 'Union Bank', 'account_no' => '123450007', 'opening_balance' => 0, 'opening_date' => $d(-30), 'modes' => 'UPI,Bank Transfer,Cheque', 'is_default' => 1]);
    $bk = array_filter(money_events($d(-30), today(), false), fn($e) => $e['kind'] === 'transfer' && str_contains($e['ref'], 'Upi Finance')); eq(array_unique(array_map(fn($e) => (int) ($e['from_acc'] ?? $e['to_acc']), array_values($bk))), [(int) $GLOBALS['bank']], 'the bank added later has that loan');
    refused(fn() => loan_pay($l2, -1, 500, $uid), 'Choose cash or a bank');
    eq($save($m, "loan:$l")['what'], 'paid');
    eq(one("SELECT from_acc, amount FROM money_transfers WHERE loan_id = ? AND to_acc IS NULL", [$l]), ['from_acc' => $GLOBALS['bank'], 'amount' => '1000.00']);
    $s = loan_status(one("SELECT * FROM loans WHERE id = ?", [$l])); eq($s['left'], 9000); eq(bank_message_look($msg('out', 500, 'KUMAR', '300000000002'))['last']['type'], 'loan');
});
test('money in: customer payment; loan taken is linked to the loan entered for it', function () use ($C, $msg, $save, $d, $uid) {
    $b = customer_balance($C); $r = $save($msg('in', 3000, '', '279300193000'), "customer:$C"); eq(customer_balance($C), $b - 3000); eq($r['party'], 'Ravi Motors');
    $m = $msg('in', 50000, 'ANAND', '400000000001');
    $l = loan_save(['lender' => 'Anand', 'principal' => 50000, 'repay_total' => 50000, 'emi_amount' => 5000, 'emi_every' => 'month', 'first_emi' => $d(30), 'taken_on' => $d(0), 'into_acc' => $GLOBALS['bank']], $uid);
    $f = bank_message_look($m)['found'][0]; eq([$f['type'], $f['party'], $f['label']], ['loan', $l, 'loan taken']);
    eq($save($m, $f['src'])['what'], 'linked'); eq(scalar("SELECT COUNT(*) FROM money_transfers WHERE loan_id = ?", [$l]), 1);
    refused(fn() => $save($msg('in', 10, 'Z', '400000000009'), 'supplier:1'), 'Choose whose');
});
test('not the shop\'s: remembered, nothing in the books; the UPI company\'s daily money is recognised', function () use ($msg, $save) {
    $m = $msg('in', 766, 'GOOGLE INDIA DIGITAL', ''); eq(bank_message_look($m)['upi_company'], true); $n = scalar("SELECT COUNT(*) FROM customer_payments");
    eq($save($m, 'ignore')['what'], 'ignored'); eq(scalar("SELECT COUNT(*) FROM customer_payments"), $n);
    eq(bank_message_look($msg('in', 900, 'GOOGLE INDIA DIGITAL', '', -1))['ignore'], true);
});
test('a deleted payment lets the message be answered again', function () use ($C, $msg, $save) {
    $m = $msg('in', 444, 'SELVAM', '500000000001'); $r = $save($m, "customer:$C"); q("DELETE FROM customer_payments WHERE id = ?", [$r['source_id']]);
    eq(bank_message_look($m)['done'], false); $save($m, "customer:$C"); eq(scalar("SELECT COUNT(*) FROM customer_payments WHERE amount = 444"), 1);
});
test('the log has the names', function () { $l = bank_message_log(); eq($l[0]['party'], 'Ravi Motors'); eq(count(array_filter($l, fn($r) => $r['party'] === 'Kumar Finance')), 1); });
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
