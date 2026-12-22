<?php
/**
 * App 1.75 (V072): the account of a payment, default accounts (older entries stay where they are), transfers, a cheque the bank passed
 * with the money moved in to cover it, on the server and through admin/api/mobile.php.   php tests/money_accounts.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_accounts');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_accounts');
$root->exec('CREATE DATABASE vendhan_test_accounts CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_accounts');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(fn() => $root->exec('DROP DATABASE IF EXISTS vendhan_test_accounts'));
// a copy of includes/ with every edition feature on (the Demo edition has no Cash & Bank)
$site = sys_get_temp_dir() . '/vendhan_accounts_' . getmypid();
mkdir("$site/includes", 0700, true);
foreach (glob(__DIR__ . '/../includes/*.php') as $f) copy($f, "$site/includes/" . basename($f));
foreach (['config', 'vendor', 'lang', 'assets'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$site/$l");
$lic = str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", file_get_contents("$site/includes/licence.php"), $n);
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
file_put_contents("$site/includes/licence.php", $lic);
register_shutdown_function(function () use ($site) { array_map('unlink', glob("$site/includes/*")); rmdir("$site/includes"); foreach (glob("$site/*") as $l) unlink($l); rmdir($site); });
require_once "$site/includes/auth.php";
require_once "$site/includes/functions.php";
require_once "$site/includes/licence.php";
require_once "$site/includes/task_reminders.php";
require_once "$site/includes/payment_edit.php";
require_once "$site/includes/cash_day.php";

$pass = 0; $fail = 0;
function test(string $n, callable $f): void { global $pass, $fail; try { $f(); echo "  ok   $n\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $n\n       " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; } }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . json_encode($b) . ', got ' . json_encode($a)); }
function throws(callable $f, string $has): void { try { $f(); } catch (RuntimeException $e) { if (stripos($e->getMessage(), $has) === false) throw new Exception('message: ' . $e->getMessage()); return; } throw new Exception('nothing thrown'); }

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$t = today(); $o = date('Y-m-d', strtotime('-5 days'));
save_setting('cash_opening_balance', '3000'); save_setting('cash_opening_date', $o);
$cur = insert('bank_accounts', ['name' => 'Current', 'opening_balance' => 6000, 'opening_date' => $o, 'modes' => 'UPI,Card,Bank Transfer', 'is_default' => 1]);
$cca = insert('bank_accounts', ['name' => 'CCA', 'opening_balance' => 210, 'opening_date' => $o, 'modes' => 'Cheque']);
$sup = insert('suppliers', ['name' => 'OAKES']); $cus = insert('customers', ['name' => 'RAVI']);
$in = fn(array $d) => pay_account_input(fn($k) => $d[$k] ?? '');
$bal = function () { $b = money_balances(); ksort($b); return array_values($b); };   // cash, Current, CCA
if (!can('books.manage')) exit("the test login may not manage the books\n");

test('the reminder of a cheque: from CCA, passed today, short → 4,500 from Current and 500 cash, all in one step', function () use ($sup, $cca, $cur, $t, $uid, $in, $bal) {
    $r = insert('task_reminders', ['kind' => 'payment', 'title' => 'Cheque given', 'supplier_id' => $sup, 'amount' => 5000, 'due_date' => $t, 'note' => '72010049', 'status' => 'open', 'repeat_every' => 'none']);
    $s = task_reminder_settle($r, ['amount' => 5000, 'mode' => 'Cheque', 'paid_on' => $t, 'acc' => $in(['account_id' => $cca, 'passed' => '1', 'passed_on' => $t, 'topup' => json_encode([$cur => 4500, '0' => 500])])], $uid);
    $c = one("SELECT * FROM cheques WHERE source = 'supplier_payment' AND source_id = ?", [$s['pay_id']]);
    eq([$c['status'], $c['cheque_no'], $c['bank_account_id'], $c['status_date']], ['cleared', '72010049', $cca, $t]);
    eq($bal(), [2500, 1500, 210]); eq(supplier_balance($sup), -5000);
});
test('not passed yet: pending with its account, balances unchanged; passed later from the list; not twice', function () use ($sup, $cca, $t, $uid, $in, $bal) {
    $id = insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 100, 'mode' => 'Cheque', 'paid_on' => $t, 'note' => 'Cheque 123456']);
    pay_account_after('supplier_payments', $id, 'Cheque', $in(['account_id' => $cca, 'passed' => '0']), $uid);
    eq($bal(), [2500, 1500, 210]); eq(cheque_register('pending')[0]['cheque']['bank_account_id'], $cca);
    throws(fn() => cheque_pass('supplier_payment', $id, $cca, date('Y-m-d', strtotime('-1 day')), [], $uid), 'before that');
    cheque_pass('supplier_payment', $id, $cca, $t, ['out' => 50], $uid);
    eq($bal(), [2500, 1500, 160]); throws(fn() => cheque_pass('supplier_payment', $id, $cca, $t, [], $uid), 'already');
});
test('a wrong top-up saves nothing: the reminder stays open, no payment', function () use ($sup, $cca, $t, $uid, $in, $bal) {
    $r = insert('task_reminders', ['kind' => 'cheque', 'title' => 'Cheque given', 'supplier_id' => $sup, 'amount' => 10, 'due_date' => $t, 'status' => 'open', 'repeat_every' => 'none']);
    $n = scalar("SELECT COUNT(*) FROM supplier_payments");
    throws(fn() => task_reminder_settle($r, ['amount' => 10, 'mode' => 'Cheque', 'paid_on' => $t, 'acc' => $in(['account_id' => $cca, 'passed' => '1', 'topup' => json_encode([99 => 5])])], $uid), 'your accounts');
    eq(scalar("SELECT COUNT(*) FROM supplier_payments"), $n); eq(scalar("SELECT status FROM task_reminders WHERE id = ?", [$r]), 'open'); eq($bal(), [2500, 1500, 160]);
});
test('an expense by UPI from the CCA; changed to cash it leaves cash, whatever account is saved', function () use ($cca, $t, $uid, $in, $bal) {
    $id = insert('expenses', ['category' => 'Tea', 'amount' => 60, 'spent_on' => $t, 'mode' => 'UPI']);
    pay_account_after('expenses', $id, 'UPI', $in(['account_id' => $cca]), $uid); eq($bal(), [2500, 1500, 100]);
    q("UPDATE expenses SET mode = 'Cash' WHERE id = ?", [$id]); eq($bal(), [2440, 1500, 160]); q("DELETE FROM expenses WHERE id = ?", [$id]);
});
test('a form without the account (older app): by the payment mode', function () use ($cus, $t, $uid, $in, $bal) {
    $id = customer_payment_receive($cus, 40, 'UPI', $t, null, '', $uid); pay_account_after('customer_payments', $id, 'UPI', $in([]), $uid);
    eq(scalar("SELECT account_id FROM customer_payments WHERE id = ?", [$id]), null); eq($bal(), [2500, 1540, 160]);
});
test('editing a payment: another account, then its form shows it', function () use ($cus, $cca, $t, $uid, $in, $bal) {
    $id = customer_payment_receive($cus, 10, 'UPI', $t, null, '', $uid);
    $p = customer_payment_update($id, ['amount' => 10, 'mode' => 'UPI', 'paid_on' => $t, 'acc' => $in(['account_id' => $cca])]);
    eq(pay_account_of('customer_payments', $p), $cca); eq($bal(), [2500, 1540, 170]);
    $p = customer_payment_update($id, ['amount' => 10, 'mode' => 'UPI', 'paid_on' => $t]); eq($p['account_id'], $cca, 'an older app keeps it');
    q("DELETE FROM customer_payments WHERE id = ?", [$id]);
});
test('a transfer moves only the balances; bad ones are refused', function () use ($cur, $cca, $t, $uid, $bal) {
    money_transfer_save($cur, $cca, 40, $t, 'x', $uid); eq($bal(), [2500, 1500, 200]);
    throws(fn() => money_transfer_save($cur, $cur, 5, $t, '', $uid), 'different'); throws(fn() => money_transfer_save(0, 77, 5, $t, '', $uid), 'your accounts');
    throws(fn() => money_transfer_save(0, $cur, 0, $t, '', $uid), 'amount'); throws(fn() => money_transfer_save(0, $cur, 5, date('Y-m-d', strtotime('+2 days')), '', $uid), 'future');
});
test('new defaults: older entries stay in their account, new ones follow', function () use ($cus, $sup, $cur, $cca, $t, $o, $uid, $bal) {
    $inv = insert('invoices', ['invoice_no' => 'A1', 'invoice_type' => 'non_gst', 'customer_id' => $cus, 'invoice_date' => $t, 'total' => 70, 'paid_amount' => 70, 'payment_mode' => 'UPI', 'status' => 'paid', 'created_by' => $uid]);
    q("UPDATE invoices SET updated_at = '2026-01-01 00:00:00' WHERE id = ?", [$inv]);
    insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 30, 'mode' => 'UPI', 'paid_on' => $t]); insert('expenses', ['category' => 'Tea', 'amount' => 5, 'spent_on' => $t, 'mode' => 'Card']);
    $was = $bal(); eq($was, [2500, 1535, 200]);
    money_defaults_save($cur, $cca, $cca); eq($bal(), $was, 'out'); eq(money_defaults(), ['in' => $cur, 'out' => $cca, 'cheque' => $cca]);
    insert('expenses', ['category' => 'Tea', 'amount' => 20, 'spent_on' => $t, 'mode' => 'UPI']); eq($bal(), [2500, 1535, 180]);
    $was = $bal(); money_defaults_save($cca, $cur, $cur); eq($bal(), $was, 'all three'); eq(money_defaults(), ['in' => $cca, 'out' => $cur, 'cheque' => $cur]);
    eq(scalar("SELECT updated_at FROM invoices WHERE id = ?", [$inv]), '2026-01-01 00:00:00', 'the bill PDF is not made again');
    insert('customer_payments', ['customer_id' => $cus, 'amount' => 3, 'mode' => 'UPI', 'paid_on' => $t]); eq($bal(), [2500, 1535, 183]);
    throws(fn() => money_defaults_save(0, $cur, $cur), 'bank accounts');
});
test('a supplier instalment paid from the account chosen, whatever the defaults', function () use ($sup, $cca, $t, $uid, $bal) {
    $l = insert('loans', ['lender' => 'OAKES', 'principal' => 100, 'emi_amount' => 10, 'emi_every' => 'month', 'first_emi' => $t, 'taken_on' => $t, 'into_acc' => 0, 'kind' => 'supplier', 'supplier_id' => $sup, 'active' => 1]);
    $b = $bal(); loan_pay($l, $cca, 10, $uid); eq($bal(), [$b[0], $b[1], $b[2] - 10]);
});
test('the day\'s closing adds up to the same balances', function () use ($t, $bal) {
    $S = cash_day_summary($t); $x = array_column($S['accounts'], 'closing', 'id'); ksort($x); eq(array_values($x), $bal());
});
test('before V072: everything as it was, no account choice', function () {
    $code = 'define("DB_NAME", "vendhan_test_accounts"); $_SERVER["DOCUMENT_ROOT"] = "/var/www"; require "includes/auth.php"; require_once "includes/functions.php"; require_once "includes/cash_day.php"; require_once "includes/payment_edit.php";
        $i = customer_payment_receive(1, 9, "UPI", today(), null, "", 1); pay_account_after("customer_payments", $i, "UPI", pay_account_input(fn($k) => $k === "account_id" ? "2" : ""), 1);
        cash_day_summary(today()); echo json_encode([pay_accounts_ready(), money_account_info(), pay_account_html("in"), count(money_balances())]);';
    foreach (['customer_payments', 'supplier_payments', 'credit_notes', 'invoices', 'expenses'] as $x) q("ALTER TABLE $x DROP COLUMN account_id");
    eq(trim((string) shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . PHP_BINARY . ' -r ' . escapeshellarg($code) . ' 2>&1')), '[false,null,"",3]');
    foreach (array_filter(array_map('trim', explode(";\n", preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/../config/migrations/V072__payment_accounts.sql'))))) as $sql) q($sql);
});
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
