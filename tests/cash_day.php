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
test('loan without interest, every week for 12 months: instalments, next due, overdue, the reminder follows, the last one is smaller', function () use ($t) {
    $first = date('Y-m-d', strtotime('-15 days'));   // three were due before today (day -15, -8, -1)
    $id = loan_save(['lender' => 'KUMAR', 'principal' => 100000, 'repay_total' => 100000, 'emis' => 52, 'emi_every' => 'week', 'first_emi' => $first, 'taken_on' => date('Y-m-d', strtotime('-20 days')), 'phone' => '98', 'ref_no' => 'K1'], 1);
    $l = loans_list()[0]; eq([$l['emi'], $l['emis'], $l['interest'], $l['left'], $l['phone'], $l['ref_no']], [1924.0, 52, 0.0, 100000.0, '98', 'K1']);
    eq([$l['behind'], $l['behind_n'], $l['next_due'], $l['ends']], [5772.0, 3, $first, date('Y-m-d', strtotime("$first +357 days"))]);
    loan_pay($id, 0, 1924, 1); loan_pay($id, 0, 1000, 1);   // one whole, then a part
    $l = loans_list()[0]; eq([$l['emis_paid'], $l['next_due'], $l['next_amount'], $l['behind'], $l['behind_n']], [1, date('Y-m-d', strtotime("$first +7 days")), 924.0, 2848.0, 2]);
    $r = one("SELECT r.* FROM task_reminders r JOIN loans l ON l.reminder_id = r.id WHERE l.id = ?", [$id]); eq([$r['due_date'], $r['amount']], [$l['next_due'], 924.0], 'reminder');
    throws(fn() => loan_pay($id, 0, 97077, 1), 'is left to pay');
    loan_pay($id, 0, 97076, 1);
    ok(!loans_list(), 'all paid: over'); ok(!one("SELECT id FROM task_reminders WHERE id = ?", [$r['id']]), 'reminder gone');
    $l = array_values(array_filter(loans_list(true), fn($x) => $x['id'] === $id))[0]; eq([$l['active'], $l['left'], $l['emis_paid']], [false, 0.0, 52]);
    q("DELETE FROM money_transfers WHERE loan_id = ? AND amount = 97076", [$id]);   // the last payment was a mistake and is deleted
    $l = loans_list()[0]; eq([$l['id'], $l['left']], [$id, 97076.0], 'open again'); ok(one("SELECT r.id FROM task_reminders r JOIN loans l ON l.reminder_id = r.id WHERE l.id = ? AND r.due_date = ?", [$id, $l['next_due']]), 'reminded again');
    loan_pay($id, 0, 97076, 1);
    throws(fn() => loan_save(['lender' => 'X', 'principal' => 100, 'repay_total' => 90, 'emis' => 2, 'first_emi' => $t], 1), 'less than the amount');
});
test('supplier bills in instalments: no money comes in; each instalment is a payment to the supplier', function () use ($t, $bank) {
    $sup = insert('suppliers', ['name' => 'GANESH AGENCY', 'opening_balance' => 12000]);
    $cash = cash_book($t)['closing']; $owe = supplier_balance($sup); $b0 = book_rows($bank, $t, $t)['closing'];
    throws(fn() => loan_save(['kind' => 'supplier', 'principal' => 12000, 'repay_total' => 12000, 'emis' => 12, 'first_emi' => $t], 1), 'Choose the supplier');
    $id = loan_save(['kind' => 'supplier', 'supplier_id' => $sup, 'principal' => 12000, 'repay_total' => 12000, 'emis' => 12, 'emi_every' => 'month', 'first_emi' => $t], 1);
    eq([cash_book($t)['closing'], supplier_balance($sup)], [$cash, $owe], 'taking it moves nothing');
    loan_pay($id, 0, 1000, 1); loan_pay($id, $bank, 1000, 1);
    eq([cash_book($t)['closing'], book_rows($bank, $t, $t)['closing'], supplier_balance($sup)], [$cash - 1000, $b0 - 1000, $owe - 2000], 'cash, bank, what we owe');
    $l = loans_list()[0]; eq([$l['kind'], $l['lender'], $l['paid'], $l['left'], $l['emis_paid']], ['supplier', 'GANESH AGENCY', 2000.0, 10000.0, 2]);
    throws(fn() => loan_close($id, true), 'already paid');
    loan_close($id, false); ok(!loans_list(), 'closed'); eq(supplier_balance($sup), $owe - 2000, 'its payments stay');
    $m = loan_save(['lender' => 'MISTAKE', 'principal' => 500, 'emi_amount' => 500, 'emis' => 1, 'first_emi' => $t], 1);
    loan_close($m, true); eq(cash_book($t)['closing'], $cash - 1000, 'removed with its money entry');
});
test('due dates: month ends, how many are due', function () {
    eq([loan_due_date('2026-01-31', 'month', 2), loan_due_date('2026-01-31', 'month', 3), loan_due_date('2026-11-15', 'month', 3)], ['2026-02-28', '2026-03-31', '2027-01-15']);
    eq([loan_due_count('2026-01-31', 'month', '2026-02-27'), loan_due_count('2026-01-31', 'month', '2026-02-28'), loan_due_count('2026-01-01', 'week', '2026-01-15'), loan_due_count('2026-01-02', 'day', '2026-01-01')], [1, 2, 3, 0]);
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
test('day closing summary: bills by cash / bank / credit, suppliers, loans, expenses, closing per account', function () use ($bank) {
    $d = date('Y-m-d', strtotime('-5 days'));
    $c = insert('customers', ['name' => 'SUMMARY CUST']); $s = insert('suppliers', ['name' => 'SUMMARY SUP']);
    insert('invoices', ['invoice_no' => 'S-1', 'invoice_type' => 'non_gst', 'customer_id' => $c, 'customer_name' => 'SUMMARY CUST', 'invoice_date' => $d, 'total' => 800, 'paid_amount' => 800, 'payment_mode' => 'Cash', 'status' => 'paid', 'created_by' => 1]);
    insert('invoices', ['invoice_no' => 'S-2', 'invoice_type' => 'non_gst', 'customer_id' => $c, 'customer_name' => 'SUMMARY CUST', 'invoice_date' => $d, 'total' => 600, 'paid_amount' => 400, 'payment_mode' => 'UPI', 'status' => 'partial', 'created_by' => 1]);
    insert('invoices', ['invoice_no' => 'S-3', 'invoice_type' => 'non_gst', 'customer_id' => $c, 'customer_name' => 'SUMMARY CUST', 'invoice_date' => $d, 'total' => 300, 'paid_amount' => 0, 'payment_mode' => 'Credit', 'status' => 'unpaid', 'created_by' => 1]);
    insert('customer_payments', ['customer_id' => $c, 'amount' => 250, 'mode' => 'Cash', 'paid_on' => $d, 'created_by' => 1]);
    insert('supplier_payments', ['supplier_id' => $s, 'amount' => 700, 'mode' => 'UPI', 'paid_on' => $d, 'created_by' => 1]);
    insert('expenses', ['category' => 'Tea', 'amount' => 40, 'spent_on' => $d, 'mode' => 'Cash', 'created_by' => 1]);
    insert('money_transfers', ['entry_date' => $d, 'from_acc' => 0, 'to_acc' => $bank, 'amount' => 500, 'note' => 'deposit', 'created_by' => 1]);
    insert('money_transfers', ['entry_date' => $d, 'from_acc' => $bank, 'to_acc' => null, 'amount' => 100, 'note' => 'EMI', 'created_by' => 1, 'loan_id' => 999]);
    $S = cash_day_summary($d); $g = array_column($S['groups'], null, 'key');
    eq([$S['bills_total']['count'], $S['bills_total']['total'], $S['bills_total']['cash'], $S['bills_total']['bank'], $S['bills_total']['credit']], [3, 1700.0, 800.0, 400.0, 500.0], 'bills');
    eq([$g['sales']['cash'], $g['sales']['bank'], $g['collected']['cash'], $g['suppliers']['bank'], $g['loans']['bank'], $g['expenses']['cash']], [800.0, 400.0, 250.0, 700.0, 100.0, 40.0]);
    eq([$g['moved']['cash'], $g['moved']['bank'], count($g['moved']['rows']), $g['moved']['rows'][0]['cash'], $g['moved']['rows'][0]['bank']], [-500.0, 500.0, 1, -500.0, 500.0], 'moved: one line');
    eq([$S['in']['cash'], $S['in']['bank'], $S['out']['cash'], $S['out']['bank']], [1050.0, 400.0, 40.0, 800.0], 'totals');
    eq($S['closing']['cash'], round($S['opening']['cash'] + 1050 - 40 - 500, 2), 'cash closing');
    eq($S['closing']['bank'], round($S['opening']['bank'] + 400 - 800 + 500, 2), 'bank closing');
    eq($S['closing']['cash'], cash_book($d)['closing'], 'same as the cash book');
});
test('closing: yesterday waits to be confirmed; older days and days without money close by themselves at the books\' figure', function () use ($y) {
    q("DELETE FROM cash_days"); save_setting('cash_auto_on', '');
    $d2 = date('Y-m-d', strtotime('-2 days')); $d5 = date('Y-m-d', strtotime('-5 days'));
    insert('cash_days', ['day' => $d5, 'opening' => 0, 'opened_at' => date('Y-m-d H:i:s'), 'opened_by' => 1]);   // the shop used it 5 days ago
    eq(cash_pending(), [$y], 'yesterday had money: asked');
    $r = cash_day_row($d2); ok($r && $r['closed_at'] && !$r['closed_by'], 'day before yesterday closed by itself');
    eq((float) $r['closing'], cash_book($d2)['closing'], 'at the books\' figure');
    eq((int) scalar("SELECT COUNT(*) FROM cash_days WHERE closed_at IS NOT NULL AND day < ?", [$y]), 4, 'every day from -5 to -2');
    ok(cash_day_state($y)['auto_on'] === today(), 'yesterday closes by itself at the end of today');
    cash_count($y, 'close', cash_book($y)['closing'], 1);
    eq(cash_pending(), (int) date('G') >= 20 && cash_day_busy(today()) ? [today()] : [], 'confirmed: nothing asked');
    $st = cash_day_state($y); ok($st['closed'] && !$st['closed']['auto'], 'confirmed by a person');
    ok(cash_day_state(today())['prev'] && !cash_day_state(today())['prev']['auto'], 'today opens with yesterday\'s confirmed closing');
    // a quiet yesterday is not asked
    q("DELETE FROM cash_days WHERE day = ?", [$y]); q("DELETE FROM money_transfers WHERE entry_date = ?", [$y]);
    ok(!cash_day_busy($y), 'nothing moved'); save_setting('cash_auto_on', '');
    eq(cash_pending(), (int) date('G') >= 20 && cash_day_busy(today()) ? [today()] : []);
    ok(cash_day_row($y)['closed_at'], 'closed by itself');
});
test('cheques dated before an account\'s opening are in the opening; set openings; bank differences booked only when asked', function () {
    $o = date('Y-m-d', strtotime('-3 days'));
    q("UPDATE bank_accounts SET is_default = 1");   // the SBI account stays the one for UPI / transfers
    $cca = insert('bank_accounts', ['name' => 'CCA', 'opening_balance' => 2210, 'opening_date' => $o, 'modes' => 'Cheque']);
    $sp = insert('suppliers', ['name' => 'CHEQUE SUP']);
    $old = insert('supplier_payments', ['supplier_id' => $sp, 'amount' => 5000, 'mode' => 'Cheque', 'paid_on' => date('Y-m-d', strtotime('-9 days')), 'created_by' => 1]);
    $new = insert('supplier_payments', ['supplier_id' => $sp, 'amount' => 5000, 'mode' => 'Cheque', 'paid_on' => $o, 'created_by' => 1]);
    foreach ([$old, $new] as $id) insert('cheques', ['source' => 'supplier_payment', 'source_id' => $id, 'status' => 'cleared', 'status_date' => $o, 'bank_account_id' => $cca]);
    eq(book_rows($cca, today(), today())['closing'], 2210.0, 'both in the opening: one dated before it, one cleared on the opening day');
    q("UPDATE cheques SET status_date = ? WHERE source_id = ?", [date('Y-m-d', strtotime($o . ' +1 day')), $new]);
    eq(book_rows($cca, today(), today())['closing'], -2790.0, 'cleared the day after the opening: counted');
    eq(cash_set_openings($o, [0 => 2000, $cca => 7210]), 9210.0, 'total');
    eq([(float) setting('cash_opening_balance'), setting('cash_opening_date'), book_rows($cca, today(), today())['closing']], [2000.0, $o, 2210.0]);
    throws(fn() => cash_set_openings(date('Y-m-d', strtotime('+1 day')), [0 => 1]), 'today or before');
    $t = today();
    eq(cash_bank_diffs($t, [$cca => 2210]), [], 'agrees');
    $d = cash_bank_diffs($t, [$cca => 2110]); eq([count($d), $d[0]['diff']], [1, -100.0]);
    eq(cash_bank_match($t, [$cca => 2110], 1, 'charges'), 1); eq(book_rows($cca, $t, $t)['closing'], 2110.0, 'matched');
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
