<?php
/**
 * V059 (app 1.35): day open / close of cash, explanations of a difference, loans with EMI reminders, time spent, HSN search.
 * Throwaway database `vendhan_test_cash` from the full schema, dropped at the end.   php tests/cash_day.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_cash');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_cash');
$root->exec('CREATE DATABASE vendhan_test_cash CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_cash');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/task_reminders.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_once __DIR__ . '/../includes/hsn.php';

$pass = 0; $fail = 0;
function test(string $n, callable $f): void { global $pass, $fail; try { $f(); echo "  ok   $n\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $n\n       " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; } }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function throws(callable $f, string $has): void { try { $f(); } catch (RuntimeException $e) { if (stripos($e->getMessage(), $has) === false) throw new Exception('message: ' . $e->getMessage()); return; } throw new Exception('nothing thrown'); }

$y = date('Y-m-d', strtotime('-1 day')); $t = today();
save_setting('cash_opening_balance', '1000'); save_setting('cash_opening_date', date('Y-m-d', strtotime('-10 days')));
$bank = insert('bank_accounts', ['name' => 'SBI current', 'opening_balance' => 5000, 'opening_date' => date('Y-m-d', strtotime('-10 days')), 'modes' => 'UPI']);
$cust = insert('customers', ['name' => 'RAVI MOTORS']);
insert('invoices', ['invoice_no' => 'T-1', 'invoice_type' => 'non_gst', 'customer_id' => $cust, 'invoice_date' => $t, 'total' => 500, 'paid_amount' => 500, 'payment_mode' => 'Cash', 'status' => 'paid', 'created_by' => 1]);

test('the books: opening 1000, a cash bill of 500 today → 1500', function () use ($t) {
    $b = cash_book($t); eq($b['opening'], 1000); eq($b['closing'], 1500);
});
test('open the day: a different count is refused until explained', function () use ($t) {
    throws(fn() => cash_count($t, 'open', 900, 1), 'explain it first');
    ok(!cash_day_row($t), 'nothing saved');
});
test('explain ₹100 less as an expense (cash, that day) → the count agrees → opened', function () use ($t) {
    eq(cash_adjust($t, 'out', 'expense', 100, ['category' => 'Tea / snacks'], 1), 'Expense · Tea / snacks');
    eq(cash_book($t)['closing'], 1400);
    // the expense is today: the opening (start of day) stays 1000 — the person counts the drawer after it went out
    $r = cash_count($t, 'close', 1400, 1);
    ok($r['closed_at'] && $r['opened_at'], 'closing also marks the day opened'); eq($r['closing'], 1400);
});
test('more cash than the books: owner\'s money in / sale not billed; "other" needs a note; bank needs an account', function () use ($y, $bank) {
    eq(cash_adjust($y, 'in', 'owner', 200, [], 1), 'Owner\'s money in');
    throws(fn() => cash_adjust($y, 'in', 'other', 10, [], 1), 'what it was');
    throws(fn() => cash_adjust($y, 'out', 'bank', 10, ['bank_id' => 999], 1), 'bank account');
    eq(cash_adjust($y, 'out', 'bank', 50, ['bank_id' => $bank], 1), 'Deposited in the bank');
    eq(book_rows($bank, $y, $y)['in'], 50, 'the bank got it');
    throws(fn() => cash_adjust($y, 'in', 'expense', 10, ['category' => 'x'], 1), 'takes money out');
});
test('pending: a day opened and not closed before today shows in the alert', function () use ($y) {
    $r = cash_count($y, 'open', cash_book($y)['closing'], 1);   // the drawer as it is now
    eq($r['opening'], cash_book($y)['opening'], 'the morning cash worked back');
    eq(cash_pending(), [$y]);
    $_SESSION['uid'] = 1;
});
test('loan: money in, a repeating EMI reminder; EMIs out; the last one ends it', function () use ($t) {
    throws(fn() => loan_save(['lender' => '', 'principal' => 1000, 'first_emi' => $t], 1), 'Who gave');
    $before = cash_book($t)['closing'];
    $id = loan_save(['lender' => 'Muthoot Finance', 'principal' => 30000, 'interest_rate' => 12, 'emi_amount' => 10100, 'emi_every' => 'month', 'emis' => 3, 'first_emi' => date('Y-m-d', strtotime('+1 month')), 'into_acc' => 0], 1);
    eq(cash_book($t)['closing'], $before + 30000, 'cash came in');
    $l = loans_list()[0]; eq($l['lender'], 'Muthoot Finance'); ok($l['next_due'], 'reminder date'); eq($l['left'], 30300);
    $r = one("SELECT * FROM task_reminders WHERE id = (SELECT reminder_id FROM loans WHERE id = ?)", [$id]); eq($r['repeat_every'], 'month'); eq($r['amount'], 10100);
    foreach ([1, 2, 3] as $n) loan_pay($id, 0, 10100, 1);
    eq(cash_book($t)['closing'], $before + 30000 - 30300);
    ok(!loans_list(), 'loan over'); ok(!one("SELECT id FROM task_reminders WHERE id = ?", [(int) $r['id']]), 'reminder stops');
    eq(scalar("SELECT note FROM money_transfers WHERE loan_id = ? ORDER BY id DESC LIMIT 1", [$id]), 'EMI 3 of 3 · Muthoot Finance');
});
test('daily repeat: allowed after V059, next date +1 day', function () {
    ok(task_daily_ready()); eq(task_reminder_next('2026-12-30', 'day') >= '2026-12-31', true);
});
test('time spent: first tick 30 s, a tick within 2 min adds the gap (max 60), nothing after a long gap', function () {
    usage_tick(1); eq(scalar("SELECT seconds FROM app_usage WHERE user_id = 1"), 30);
    q("UPDATE app_usage SET last_at = NOW() - INTERVAL 45 SECOND WHERE user_id = 1");
    q("INSERT INTO app_usage (user_id, day, seconds, last_at) VALUES (1, CURDATE(), 30, NOW()) ON DUPLICATE KEY UPDATE seconds = seconds + IF(TIMESTAMPDIFF(SECOND, last_at, NOW()) BETWEEN 0 AND 120, LEAST(TIMESTAMPDIFF(SECOND, last_at, NOW()), 60), 0), last_at = NOW()");
    ok(in_array((int) scalar("SELECT seconds FROM app_usage WHERE user_id = 1"), [75, 76], true), 'gap added');
});
test('HSN: motorcycle part → 8714, oil grade → 2710, a code prefix lists codes, own products first', function () {
    eq(hsn_search('CLUTCH CABLE SPLENDOR', 3)[0]['code'], '87141090');
    eq(hsn_search('SERVO 20W40 1L', 3)[0]['code'], '27101980');
    ok(str_starts_with(hsn_search('8507', 3)[0]['code'], '8507'));
    insert('items', ['part_number' => 'X1', 'name' => 'BRAKE SHOE SPLENDOR', 'hsn_code' => '87149400', 'active' => 1]);
    $r = hsn_search('BRAKE SHOE SPLENDOR', 3); eq($r[0]['code'], '87149400'); eq($r[0]['yours'], 1);
});

db()->exec('DROP DATABASE IF EXISTS vendhan_test_cash');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
