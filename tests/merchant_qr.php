<?php
/**
 * V073 (app 1.76): merchant QR — UPI money waits in it, is deposited in its bank account, never paid out of; and the closing's guards
 * of 2026-12-23 (days in order, a difference not booked twice, openings over confirmed days).   php tests/merchant_qr.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_qr');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_qr');
$root->exec('CREATE DATABASE vendhan_test_qr CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_qr');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(fn() => $root->exec('DROP DATABASE IF EXISTS vendhan_test_qr'));
$site = sys_get_temp_dir() . '/vendhan_qr_' . getmypid();   // includes/ with every edition feature on
mkdir("$site/includes", 0700, true);
foreach (glob(__DIR__ . '/../includes/*.php') as $f) copy($f, "$site/includes/" . basename($f));
foreach (['config', 'vendor', 'lang', 'assets'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$site/$l");
$lic = str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", file_get_contents("$site/includes/licence.php"), $n);
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
file_put_contents("$site/includes/licence.php", $lic);
register_shutdown_function(function () use ($site) { array_map('unlink', glob("$site/includes/*")); rmdir("$site/includes"); foreach (glob("$site/*") as $l) unlink($l); rmdir($site); });
foreach (['auth', 'functions', 'licence', 'payment_edit', 'customer_ledger', 'cash_day'] as $x) require_once "$site/includes/$x.php";

$pass = 0; $fail = 0;
function test(string $n, callable $f): void { global $pass, $fail; try { $f(); echo "  ok   $n\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $n\n       " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; } }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . json_encode($b) . ', got ' . json_encode($a)); }
function throws(callable $f, string $has): void { try { $f(); } catch (RuntimeException $e) { if (stripos($e->getMessage(), $has) === false) throw new Exception('message: ' . $e->getMessage()); return; } throw new Exception('nothing thrown'); }

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$t = today(); $y = date('Y-m-d', strtotime('-1 day')); $o = date('Y-m-d', strtotime('-5 days'));
save_setting('cash_opening_balance', '300'); save_setting('cash_opening_date', $o);
$cur = insert('bank_accounts', ['name' => 'Current', 'opening_balance' => 1400, 'opening_date' => $o, 'modes' => 'UPI,Card,Bank Transfer', 'is_default' => 1]);
$cca = insert('bank_accounts', ['name' => 'CCA', 'opening_balance' => 210, 'opening_date' => $o, 'modes' => 'Cheque']);
$cus = insert('customers', ['name' => 'RAVI']); $sup = insert('suppliers', ['name' => 'OAKES']);
$in = fn(array $d) => pay_account_input(fn($k) => $d[$k] ?? '');
$b = fn(int $id) => money_balances()[$id];
$bill = fn(string $no, float $amt, string $mode, string $on) => insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'non_gst', 'customer_id' => $cus, 'invoice_date' => $on, 'total' => $amt, 'paid_amount' => $amt, 'payment_mode' => $mode, 'status' => 'paid', 'created_by' => $uid]);
$qr = 0;

test('add a merchant QR linked to the CCA; the link must be an ordinary bank account', function () use (&$qr, $cca, $t, $o) {
    throws(fn() => cash_bank_add('Bad QR', 0, $t, false, -1), 'deposited in');
    $qr = cash_bank_add('G-Pay QR', 0, $o, true, $cca);
    eq(money_qrs(), [['id' => $qr, 'name' => 'G-Pay QR', 'to' => $cca, 'to_name' => 'CCA']]);
    eq(array_column(money_banks(), 'name'), ['Current', 'CCA'], 'not among the bank accounts');
    throws(fn() => cash_bank_add('QR 2', 0, $t, false, $qr), 'deposited in'); throws(fn() => qr_link_check(1, $cca), 'G-Pay QR');
    eq(book_cheque_account(), $cca);
});
test('a collection and a bill by UPI: the QR or the default account, as chosen; not chosen = the default', function () use (&$qr, $cus, $cur, $t, $uid, $in, $b, $bill) {
    $p = customer_payment_receive($cus, 500, 'UPI', $t, null, '', $uid); pay_account_after('customer_payments', $p, 'UPI', $in(['account_id' => $qr]), $uid);
    $p = customer_payment_receive($cus, 40, 'UPI', $t, null, '', $uid); pay_account_after('customer_payments', $p, 'UPI', $in(['account_id' => $cur]), $uid);
    bill_account_set($bill('B1', 250, 'UPI', $t), $in(['account_id' => $qr])); bill_account_set($bill('B2', 10, 'UPI', $t), $in([]));
    eq([$b($qr), $b($cur)], [750, 1450]);
    bill_extra_paid($cus, 120, 100, 'UPI', $t, 'B3', $uid, 0.0, true, $qr); eq($b($qr), 770, 'more than the bill: the same account');
});
test('no money goes out of a QR, no card or cheque goes into it', function () use (&$qr, $cus, $sup, $cur, $cca, $t, $uid, $in, $b) {
    $s = insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 5, 'mode' => 'UPI', 'paid_on' => $t]);
    throws(fn() => pay_account_after('supplier_payments', $s, 'UPI', $in(['account_id' => $qr]), $uid), 'merchant QR'); q("DELETE FROM supplier_payments WHERE id = ?", [$s]);
    $x = insert('expenses', ['category' => 'Tea', 'amount' => 5, 'spent_on' => $t, 'mode' => 'UPI']);
    throws(fn() => pay_account_after('expenses', $x, 'UPI', $in(['account_id' => $qr]), $uid), 'merchant QR'); q("DELETE FROM expenses WHERE id = ?", [$x]);
    throws(fn() => bill_account_for('Card', $in(['account_id' => $qr])), 'merchant QR');
    $p = customer_payment_receive($cus, 7, 'UPI', $t, null, '', $uid, null, $qr); eq($b($qr), 777);
    q("UPDATE customer_payments SET mode = 'Card' WHERE id = ?", [$p]); eq([$b($qr), $b($cur)], [770, 1457], 'changed to card: in the bank'); q("DELETE FROM customer_payments WHERE id = ?", [$p]);
    throws(fn() => money_defaults_save($cur, $qr, $cca), 'merchant QR');
});
test('all UPI money to the QR by default: old entries stay, card stays with the bank, money out stays with the bank', function () use (&$qr, $cus, $cur, $cca, $t, $uid, $b) {
    $was = money_balances(); money_defaults_save($qr, $cur, $cca); eq(money_balances(), $was);
    eq(money_defaults(), ['in' => $qr, 'out' => $cur, 'cheque' => $cca]); eq(book_mode_account('Card'), $cur); eq(book_mode_account('Bank'), $cur); eq(book_mode_account('UPI', null, 'out'), $cur);
    $p = customer_payment_receive($cus, 3, 'UPI', $t, null, '', $uid); eq($b($qr), 773); q("DELETE FROM customer_payments WHERE id = ?", [$p]);
    money_defaults_save($cur, $cur, $cca); eq(money_balances(), $was, 'and back'); eq(money_defaults()['in'], $cur);
    eq(one("SELECT modes, is_default FROM bank_accounts WHERE id = ?", [$cur]), ['modes' => 'UPI,Card,Bank Transfer', 'is_default' => 1]);
});
test('deposit: part, charges, never more than what waits, never twice', function () use (&$qr, $cca, $t, $uid, $b) {
    throws(fn() => qr_settle($qr, 800, $t, 'wait', $uid), 'Only');
    qr_settle($qr, 700, $t, 'wait', $uid); eq([$b($qr), $b($cca)], [70, 910]);
    qr_settle($qr, 68, $t, 'charges', $uid); eq([$b($qr), $b($cca)], [0, 978]);
    throws(fn() => qr_settle($qr, 68, $t, 'wait', $uid), 'Nothing is waiting'); eq(qr_waiting(), []);
    $S = array_column(cash_day_summary($t)['accounts'], 'closing', 'id'); ksort($S); $m = money_balances(); ksort($m); eq($S, $m, 'closing adds up');
});
test('deposited later: yesterday\'s closing does not offer it again', function () use (&$qr, $cus, $cca, $t, $y, $uid) {
    customer_payment_receive($cus, 90, 'UPI', $y, null, '', $uid, null, $qr); eq(qr_waiting($y)[0]['amount'], 90);
    qr_settle($qr, 90, $t, 'wait', $uid); eq(qr_waiting($y), []); throws(fn() => qr_settle($qr, 90, $y, 'wait', $uid), 'Nothing is waiting');
});
test('closing: yesterday first; its QR deposit is in the bank before the bank is compared', function () use (&$qr, $cus, $cca, $t, $y, $uid) {
    throws(fn() => cash_close_check($t), 'first'); cash_close_check($y);
    customer_payment_receive($cus, 60, 'UPI', $y, null, '', $uid, null, $qr);
    $w = book_rows($cca, $y, $y)['closing'];
    qr_settle_all([$qr => ['amount' => '60', 'rest' => 'wait']], $y, $uid);
    eq(cash_bank_diffs($y, [$cca => $w + 60, $qr => 999]), [], 'and the QR itself is never "matched"');
    cash_count($y, 'close', cash_book($y)['closing'], $uid); cash_close_check($t);
});
test('23 Dec: the same bank difference typed for today, then for yesterday, counts once', function () use ($cca, $t, $y, $uid) {
    $now = book_rows($cca, $t, $t)['closing'];
    cash_bank_match($t, [$cca => $now + 1130.56], $uid);
    cash_bank_match($y, [$cca => book_rows($cca, $y, $y)['closing'] + 1130.56], $uid);
    eq(book_rows($cca, $t, $t)['closing'], round($now + 1130.56, 2)); eq((int) scalar("SELECT COUNT(*) FROM money_transfers WHERE note LIKE 'Bank balance matched%'"), 1);
});
test('23 Dec: openings over confirmed days are asked first, and asking changes nothing', function () use ($cur, $cca, $o, $t) {
    $was = money_balances(); $m = cash_openings_ask($o, ['0' => 2162, (string) $cur => 583]);
    eq((bool) preg_match('/already confirmed.*Cash in hand.*becomes/s', (string) $m), true, (string) $m); eq(money_balances(), $was); eq(setting('cash_opening_balance'), '300');
    eq(cash_openings_ask($o, ['0' => 300, (string) $cur => 1400, (string) $cca => 210]), null, 'the same figures'); eq(cash_openings_ask($t, ['0' => 5]), null, 'a date after the confirmed days');
    eq(cash_openings_ask('x', []), null);
});
test('before V073: nothing about a QR, everything else works', function () {
    q("ALTER TABLE bank_accounts DROP COLUMN settles_to");
    $code = 'define("DB_NAME", "vendhan_test_qr"); $_SERVER["DOCUMENT_ROOT"] = "/var/www"; require "includes/auth.php"; require_once "includes/functions.php"; require_once "includes/cash_day.php";
        $i = cash_bank_add("Third", 5, today()); cash_day_summary(today()); echo json_encode([qr_ready(), money_qrs(), qr_waiting(), qr_link_fields(), money_account_info()["qr"], count(money_banks()), $i > 0]);';
    eq(trim((string) shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . PHP_BINARY . ' -r ' . escapeshellarg($code) . ' 2>&1')), '[false,[],[],"",[],4,true]');
    foreach (array_filter(array_map('trim', explode(";\n", preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/../config/migrations/V073__merchant_qr.sql'))))) as $sql) q($sql);
});
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
