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
    ok(str_contains(customer_payment_slip_text($b, 'Shop', 'en'), 'Now advance with us: Rs. 50.00'));
});

test('a wrong reminder time is refused', function () {
    try { task_reminder_save(['kind' => 'task', 'title' => 'x', 'due_date' => today(), 'due_time' => '25:99'], 0, 1); throw new Exception('accepted'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'time')); }
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_ps');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
