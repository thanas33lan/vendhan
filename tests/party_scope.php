<?php
/**
 * Tests for V047: logins limited to their own customers / suppliers (includes/party_scope.php), the customer payment
 * receipt (old balance → received → balance now) and reminder times.
 * Throwaway database `vendhan_test_ps`, dropped at the end.   php tests/party_scope.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_ps');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_ps');
$root->exec('CREATE DATABASE vendhan_test_ps CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_ps');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/customer_ledger.php';
require_once __DIR__ . '/../includes/daily_brief.php';
require_once __DIR__ . '/../includes/task_reminders.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function login_as(int $uid): void { $_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key(); current_user(true); party_ids_reset(); }

$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$staff = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'staff']);
$c1 = insert('customers', ['name' => 'ALPHA', 'opening_balance' => 0, 'active' => 1]);
$c2 = insert('customers', ['name' => 'BETA', 'opening_balance' => 500, 'active' => 1]);
$s1 = insert('suppliers', ['name' => 'SUP ONE', 'active' => 1]);
$s2 = insert('suppliers', ['name' => 'SUP TWO', 'active' => 1]);
$cust = fn() => array_map('intval', array_column(all("SELECT id FROM customers WHERE " . party_sql('customer', 'id') . " ORDER BY id"), 'id'));

test('a login that is not limited sees everything', function () use ($staff, $cust, $c1, $c2) {
    login_as($staff);
    ok(!party_scoped());
    eq($cust(), [$c1, $c2]);
    ok(party_allowed('customer', $c2));
});

test('limited with nothing mapped: empty lists', function () use ($staff, $cust) {
    q("UPDATE users SET party_scope = 1 WHERE id = ?", [$staff]);
    login_as($staff);
    ok(party_scoped());
    eq($cust(), []);
    eq(party_sql('supplier', 'id'), '0=1');
});

test('mapped customers / suppliers only; balances and reminders follow', function () use ($staff, $cust, $c1, $c2, $s1) {
    party_set_for_user($staff, 'customer', [$c1]);
    party_set_for_user($staff, 'supplier', [$s1]);
    login_as($staff);
    eq($cust(), [$c1]);
    ok(party_allowed('supplier', $s1) && !party_allowed('customer', $c2));
    eq(array_map('intval', array_column(all("SELECT id FROM (" . customers_sql() . " WHERE c.active = 1) x"), 'id')), [$c1]);
    eq(count(all("SELECT id FROM (" . suppliers_sql() . " WHERE s.active = 1) x")), 1);
    $t1 = task_reminder_save(['kind' => 'payment', 'party' => 'c:' . $c1, 'due_date' => today(), 'due_time' => '10:30'], 0, 1);
    $t2 = task_reminder_save(['kind' => 'payment', 'party' => 'c:' . $c2, 'due_date' => today()], 0, 1);
    eq(array_map('intval', array_column(task_reminders_open(), 'id')), [$t1]);
    eq(task_reminders_open()[0]['due_time'], '10:30');
    ok(str_contains(task_reminders_open()[0]['when'], '10:30 AM'));
});

test('bills: own customers + walk-in bills made by the login', function () use ($staff, $owner, $c1, $c2) {
    $b1 = insert('invoices', ['invoice_no' => 'T/1', 'invoice_date' => today(), 'customer_id' => $c1, 'customer_name' => 'ALPHA', 'total' => 100, 'created_by' => $owner]);
    $b2 = insert('invoices', ['invoice_no' => 'T/2', 'invoice_date' => today(), 'customer_id' => $c2, 'customer_name' => 'BETA', 'total' => 100, 'created_by' => $owner]);
    $b3 = insert('invoices', ['invoice_no' => 'T/3', 'invoice_date' => today(), 'customer_id' => null, 'customer_name' => 'Walk-in', 'total' => 50, 'created_by' => $staff]);
    login_as($staff);
    eq(array_map('intval', array_column(all("SELECT id FROM invoices WHERE " . party_bill_sql() . " ORDER BY id"), 'id')), [$b1, $b3]);
});

test('what a limited login adds is mapped to it; the owner is never limited', function () use ($staff, $owner, $cust) {
    login_as($staff);
    $c3 = insert('customers', ['name' => 'GAMMA', 'active' => 1]);
    party_map_new('customer', $c3);
    ok(in_array($c3, $cust(), true));
    q("UPDATE users SET party_scope = 1 WHERE id = ?", [$owner]);
    login_as($owner);
    ok(!party_scoped(), 'admin role ignores the switch');
    eq(count($cust()), 3);
    q("UPDATE users SET party_scope = 0 WHERE id = ?", [$owner]);
});

test('party form: logins that see a party', function () use ($staff, $c2) {
    party_set_users('customer', $c2, [$staff]);
    eq(party_users_of('customer', $c2), [$staff]);
    party_set_users('customer', $c2, []);
    eq(party_users_of('customer', $c2), []);
});

test('payment receipt: old balance, received, balance now (running balance at that payment)', function () use ($owner, $c2) {
    login_as($owner);
    // BETA: opening 500 + bill T/2 100 = 600 owed
    $p1 = insert('customer_payments', ['customer_id' => $c2, 'amount' => 250, 'mode' => 'Cash', 'paid_on' => today(), 'created_by' => $owner, 'created_at' => today() . ' 09:15:00']);
    $p2 = insert('customer_payments', ['customer_id' => $c2, 'amount' => 400, 'mode' => 'UPI', 'paid_on' => today(), 'created_by' => $owner, 'created_at' => today() . ' 11:00:00']);
    $a = customer_payment_slip($p1); $b = customer_payment_slip($p2);
    eq([$a['before'], $a['amount'], $a['balance']], [600, 250, 350]);
    eq([$b['before'], $b['amount'], $b['balance']], [350, 400, -50]);   // 50 advance after the second payment
    eq($a['time'], '09:15 AM');
    ok(str_contains(customer_payment_slip_text($b, 'Shop', 'en'), 'Now advance with us: Rs. 50'));
});

test('a wrong reminder time is refused', function () {
    try { task_reminder_save(['kind' => 'task', 'title' => 'x', 'due_date' => today(), 'due_time' => '25:99'], 0, 1); throw new Exception('accepted'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'time')); }
});

test('payment delete requests (app): customer payment → bill due again; supplier payment → purchase paid back; keep leaves it', function () use ($owner, $c1, $s1) {
    require_once APP_ROOT . '/includes/delete_requests.php';
    login_as($owner);
    $inv = insert('invoices', ['invoice_no' => 'T/9', 'invoice_date' => today(), 'customer_id' => $c1, 'customer_name' => 'ALPHA', 'total' => 200, 'paid_amount' => 0, 'status' => 'unpaid', 'created_by' => $owner]);
    $cp = insert('customer_payments', ['customer_id' => $c1, 'invoice_id' => $inv, 'amount' => 200, 'mode' => 'Cash', 'paid_on' => today(), 'created_by' => $owner]);
    refresh_invoice_status($inv);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'paid');
    ok(str_contains(delreq_label('cpay', delreq_record('cpay', $cp)), 'Received from ALPHA'));
    eq(delreq_plan('cpay', $cp)['do'], 'delete');
    $r1 = delreq_create('cpay', $cp, $owner, 'typed twice');
    ok(isset(delreq_pending_ids('cpay')[$cp]));
    delreq_review($r1, 'confirm', $owner);
    ok(!one("SELECT id FROM customer_payments WHERE id = ?", [$cp]), 'payment deleted');
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'unpaid');

    $pu = insert('purchases', ['supplier_id' => $s1, 'bill_no' => 'P1', 'bill_date' => today(), 'total' => 500, 'paid_amount' => 300, 'created_by' => $owner]);
    $sp = insert('supplier_payments', ['supplier_id' => $s1, 'purchase_id' => $pu, 'amount' => 300, 'mode' => 'Cash', 'paid_on' => today(), 'created_by' => $owner]);
    $r2 = delreq_create('spay', $sp, $owner);
    delreq_review($r2, 'keep', $owner);
    ok((bool) one("SELECT id FROM supplier_payments WHERE id = ?", [$sp]), 'kept');
    delreq_review(delreq_create('spay', $sp, $owner), 'confirm', $owner);
    ok(!one("SELECT id FROM supplier_payments WHERE id = ?", [$sp]), 'deleted');
    eq((float) scalar("SELECT paid_amount FROM purchases WHERE id = ?", [$pu]), 0.0);
});

test('edit a payment: customer bill status follows; supplier purchase paid amounts move; purchase-entry payment locked', function () use ($owner, $c1, $s1) {
    require_once APP_ROOT . '/includes/payment_edit.php';
    login_as($owner);
    ok(payments_can_edit(), 'owner may edit');
    $b1 = insert('invoices', ['invoice_no' => 'E/1', 'invoice_date' => today(), 'customer_id' => $c1, 'customer_name' => 'ALPHA', 'total' => 300, 'status' => 'unpaid', 'created_by' => $owner]);
    $b2 = insert('invoices', ['invoice_no' => 'E/2', 'invoice_date' => today(), 'customer_id' => $c1, 'customer_name' => 'ALPHA', 'total' => 100, 'status' => 'unpaid', 'created_by' => $owner]);
    $cp = insert('customer_payments', ['customer_id' => $c1, 'invoice_id' => $b1, 'amount' => 300, 'mode' => 'Cash', 'paid_on' => today(), 'created_by' => $owner, 'created_at' => today() . ' 10:20:00']);
    refresh_invoice_status($b1);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$b1]), 'paid');
    $yday = date('Y-m-d', strtotime('-1 day'));
    $r = customer_payment_update($cp, ['amount' => '100', 'mode' => 'UPI', 'paid_on' => $yday, 'note' => 'fixed', 'invoice_id' => $b2]);
    eq([(float) $r['amount'], $r['mode'], $r['paid_on'], (int) $r['invoice_id'], substr($r['created_at'], 11)], [100.0, 'UPI', $yday, $b2, '10:20:00']);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$b1]), 'unpaid');
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$b2]), 'paid');
    try { customer_payment_update($cp, ['amount' => '0', 'paid_on' => today()]); throw new Exception('zero accepted'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'amount')); }

    $p1 = insert('purchases', ['supplier_id' => $s1, 'bill_no' => 'Q1', 'bill_date' => today(), 'total' => 500, 'paid_amount' => 200, 'created_by' => $owner]);
    $p2 = insert('purchases', ['supplier_id' => $s1, 'bill_no' => 'Q2', 'bill_date' => today(), 'total' => 500, 'paid_amount' => 0, 'created_by' => $owner]);
    $sp = insert('supplier_payments', ['supplier_id' => $s1, 'purchase_id' => $p1, 'amount' => 200, 'mode' => 'Cash', 'paid_on' => today(), 'created_by' => $owner]);
    supplier_payment_update($sp, ['amount' => '250', 'mode' => 'Bank', 'paid_on' => today(), 'purchase_id' => $p2]);
    eq([(float) scalar("SELECT paid_amount FROM purchases WHERE id = ?", [$p1]), (float) scalar("SELECT paid_amount FROM purchases WHERE id = ?", [$p2])], [0.0, 250.0]);
    $pe = insert('supplier_payments', ['supplier_id' => $s1, 'purchase_id' => $p1, 'amount' => 50, 'mode' => 'Cash', 'paid_on' => today(), 'note' => 'Paid with purchase entry']);
    try { supplier_payment_update($pe, ['amount' => '60', 'paid_on' => today()]); throw new Exception('locked accepted'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'purchase')); }
});

test('one search (app 1.64): due + last bill, we owe + last purchase, stock; privileges and own parties only', function () use ($owner, $staff, $c1, $c2, $s1) {
    require_once __DIR__ . '/../includes/find.php';
    login_as($owner);
    $d = date('Y-m-d', strtotime('-5 days'));
    insert('invoices', ['invoice_no' => 'F-901', 'invoice_type' => 'non_gst', 'invoice_date' => $d, 'customer_id' => $c2, 'customer_name' => 'BETA', 'total' => 850, 'status' => 'unpaid']);
    insert('purchases', ['supplier_id' => $s1, 'bill_no' => 'FP1', 'bill_date' => date('Y-m-d', strtotime('+1 day')), 'total' => 300]);
    insert('items', ['name' => '50 GM TURMERIC_POWDER', 'unit' => 'NOS', 'stock_qty' => 7, 'sale_price' => 100, 'gst_rate' => 5, 'active' => 1]);
    $r = find_all('bet');
    eq(count($r['customers']), 1); $c = $r['customers'][0];
    eq($c['name'], 'BETA'); eq($c['balance'], customer_balance($c2)); eq($c['last_bill'], (string) scalar("SELECT MAX(invoice_date) FROM invoices WHERE customer_id = ?", [$c2])); ok($c['last_total'] !== null);
    $s = find_all('sup one')['suppliers'][0]; eq($s['balance'], supplier_balance($s1)); eq($s['last_no'], 'FP1'); eq($s['last_total'], 300);
    $i = find_all('turmeric 50')['items'][0]; eq($i['qty'], 7); eq($i['price'], 105);
    eq(find_all('%%')['customers'], [], 'a % is only a %'); eq(find_all('b')['customers'], [], 'two letters first');
    $b = find_all('F-901')['bills'][0]; eq([$b['customer'], $b['due'], $b['date']], ['BETA', round(min(850, customer_balance($c2) - 100), 2), $d]);   // app 1.69: money on account counts; 100 is the newer bill
    login_as($staff); ok(party_scoped());
    party_set_for_user($staff, 'customer', [$c1]); login_as($staff);
    eq(find_all('beta')['customers'], [], 'not their customer'); eq(find_all('F-901')['bills'], [], 'nor the bill'); eq(count(find_all('alpha')['customers']), 1);
});

test('days ago', function () {
    $d = fn($n) => date('Y-m-d', strtotime(today() . " $n days"));
    eq([days_ago($d('-0')), days_ago($d('-1')), days_ago($d('-12')), days_ago($d('+1')), days_ago($d('+3')), days_ago(null)], ['today', 'yesterday', '12 days ago', 'tomorrow', 'in 3 days', '']);
    ok(str_contains(date_ago($d('-12')), '12 days ago')); eq(date_ago(null, '—'), '—');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_ps');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
