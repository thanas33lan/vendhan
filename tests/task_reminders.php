<?php
/**
 * Tests for own reminders (includes/task_reminders.php, migration V042): cheques / payments / to-dos, once or repeating,
 * shown in the header "Today" strip from N days before. Throwaway database `vendhan_test_tasks`, dropped at the end.
 *   php tests/task_reminders.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_tasks');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_tasks');
$root->exec('CREATE DATABASE vendhan_test_tasks CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_tasks');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/task_reminders.php';
require_once __DIR__ . '/../includes/web_push.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
$d = fn(int $n) => date('Y-m-d', strtotime(today() . " $n days"));

$sid = insert('suppliers', ['name' => 'Thamarai Enterprises', 'phone' => '9876500001']);
$cid = insert('customers', ['name' => 'Ravi', 'phone' => '9876500002']);

test('table is ready', fn() => ok(task_reminders_ready()));
test('cheque given in 2 days, remind 1 day before: not in Today yet, shows tomorrow', function () use ($sid, $d) {
    $id = task_reminder_save(['kind' => 'cheque', 'party' => "s:$sid", 'amount' => '5,000', 'cheque_no' => '123456', 'due_date' => $d(2), 'remind_before' => 1], 0, 1);
    eq(count(task_reminders_open(true)), 0);
    eq(count(task_reminders_open()), 1);
    $r = task_reminders_open()[0];
    eq($r['title'], 'Cheque given'); eq((float) $r['amount'], 5000.0); eq($r['party'], 'Thamarai Enterprises');
    ok(str_contains(task_reminder_text($r), 'to Thamarai Enterprises · No. 123456'), task_reminder_text($r));
    q("UPDATE task_reminders SET due_date = ? WHERE id = ?", [$d(1), $id]);   // a day later: due tomorrow → in Today
    $t = task_reminders_open(true); eq(count($t), 1); eq($t[0]['when'], 'tomorrow');
    eq(task_reminder_done($id), null);
    eq(scalar("SELECT status FROM task_reminders WHERE id = ?", [$id]), 'done');
    eq(count(task_reminders_open(true)), 0);
});
test('weekly payment reminder: done moves it 7 days on', function () use ($sid, $d) {
    $id = task_reminder_save(['kind' => 'payment', 'party' => "s:$sid", 'title' => 'Weekly dues', 'due_date' => today(), 'remind_before' => 0, 'repeat_every' => 'week'], 0, 1);
    eq(count(task_reminders_open(true)), 1);
    eq(task_reminder_done($id), $d(7));
    eq(count(task_reminders_open(true)), 0); eq(scalar("SELECT status FROM task_reminders WHERE id = ?", [$id]), 'open');
});
test('overdue weekly: next date is after today', function () use ($d) {
    $id = task_reminder_save(['kind' => 'task', 'title' => 'Order oil', 'due_date' => $d(-10), 'remind_before' => 0, 'repeat_every' => 'week'], 0, 1);
    $r = task_reminders_open(true); ok(end($r)['days'] === -10 && str_starts_with(end($r)['when'], 'overdue'));
    eq(task_reminder_done($id), $d(4));
});
test('monthly keeps to the month end', function () {
    eq(task_reminder_next('2030-01-31', 'month'), '2030-02-28');
    eq(task_reminder_next('2030-11-15', 'month'), '2030-12-15');
    eq(task_reminder_next('2030-12-15', 'month'), '2031-01-15');
});
test('customer cheque defaults and bad input', function () use ($cid, $d) {
    $id = task_reminder_save(['kind' => 'cheque', 'party' => "c:$cid", 'due_date' => $d(3)], 0, 1);
    eq(one("SELECT title, customer_id FROM task_reminders WHERE id = ?", [$id]), ['title' => 'Cheque to deposit', 'customer_id' => $cid]);
    foreach ([['kind' => 'task', 'due_date' => $d(1)], ['kind' => 'cheque', 'due_date' => 'x'], ['kind' => 'cheque', 'due_date' => $d(1), 'amount' => 'abc']] as $bad) {
        try { task_reminder_save($bad, 0, 1); throw new Exception('accepted ' . json_encode($bad)); } catch (RuntimeException $e) {}
    }
    $ch = task_reminder_save(['kind' => 'task', 'title' => 'x', 'party' => 's:99999', 'due_date' => $d(1), 'cheque_no' => '9'], 0, 1);
    eq(one("SELECT supplier_id, cheque_no FROM task_reminders WHERE id = ?", [$ch]), ['supplier_id' => null, 'cheque_no' => null], 'unknown party / cheque no on a to-do dropped');
});

test('morning brief: collect, pay after 20 days, reminders', function () use ($sid, $cid, $d) {
    $uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin', 'active' => 1]);
    $_SESSION = ['uid' => $uid, 'db' => session_db_key()];
    q("UPDATE customers SET opening_balance = 2500 WHERE id = ?", [$cid]);
    insert('purchases', ['supplier_id' => $sid, 'bill_no' => 'A1', 'bill_date' => $d(-30), 'total' => 10000]);
    insert('purchases', ['supplier_id' => $sid, 'bill_no' => 'A2', 'bill_date' => $d(-5), 'total' => 4000]);
    insert('supplier_payments', ['supplier_id' => $sid, 'amount' => 3000, 'mode' => 'Cash', 'paid_on' => $d(-2)]);
    $o = suppliers_overdue(20);
    eq(count($o), 1); eq($o[0]['due'], 7000.0, 'owed 11000 minus last 20 days 4000'); eq($o[0]['oldest'], $d(-30));
    eq(count(suppliers_overdue(40)), 0, 'nothing older than 40 days');
    task_reminder_save(['kind' => 'task', 'title' => 'Order oil stock', 'due_date' => today(), 'remind_before' => 0], 0, $uid);
    $b = daily_brief();
    eq($b['collect']['count'], 1); eq($b['collect']['total'], 2500.0);
    eq($b['pay']['count'], 1); eq($b['pay']['total'], 7000.0); eq($b['pay']['days'], 20); eq($b['pay']['top'][0]['balance'], 11000.0, 'full balance beside the overdue part');
    ok(!$b['empty']);
    ok((bool) array_filter($b['body'], fn($l) => str_contains($l, 'Pay ₹7,000.00 to 1 supplier')), implode(' | ', $b['body']));
    ok((bool) array_filter($b['body'], fn($l) => str_contains($l, 'Collect ₹2,500.00')), implode(' | ', $b['body']));
    ok((bool) array_filter($b['body'], fn($l) => str_contains($l, 'Order oil stock') && str_contains($l, 'today')), 'due to-do listed');
    save_setting('supplier_due_days', '3'); eq(supplier_due_days(), 3); eq(daily_brief()['pay']['total'], 11000.0);
});
test('web push: VAPID key and ES256 JWT verify', function () {
    [$pub, $pem] = vapid_keys();
    eq(strlen(base64_decode(strtr($pub, '-_', '+/'))), 65); eq(vapid_keys()[0], $pub, 'made once');
    $h = vapid_header('https://fcm.googleapis.com/fcm/send/abc');
    ok(preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(\S+)$/', $h, $m), $h);
    $claims = json_decode(base64_decode(strtr($m[2], '-_', '+/')), true);
    eq($claims['aud'], 'https://fcm.googleapis.com');
    $sig = base64_decode(strtr($m[3], '-_', '+/')); eq(strlen($sig), 64);
    $int = fn($x) => (($x = ltrim($x, "\0")) !== '' && ord($x[0]) > 127 ? "\0" . $x : ($x === '' ? "\0" : $x));
    $r = $int(substr($sig, 0, 32)); $s2 = $int(substr($sig, 32));
    $der = "\x30" . chr(4 + strlen($r) + strlen($s2)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s2)) . $s2;
    $pubPem = openssl_pkey_get_details(openssl_pkey_get_private($pem))['key'];
    eq(openssl_verify($m[1] . '.' . $m[2], $der, $pubPem, OPENSSL_ALGO_SHA256), 1, 'signature verifies');
    web_push_subscribe(1, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz', 'keys' => ['p256dh' => 'p', 'auth' => 'a']], 'test');
    web_push_subscribe(1, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/xyz'], 'test again');
    eq((int) scalar("SELECT COUNT(*) FROM push_subscriptions"), 1, 'same browser = one row');
});

test("a customer's payment reminder for everything they owe follows the balance; a fixed amount stays (Sundar, 18-Dec-2026)", function () use ($d) {
    $bill = fn(int $c, float $t, string $at) => insert('invoices', ['invoice_no' => 'T' . uniqid(), 'invoice_date' => substr($at, 0, 10), 'customer_id' => $c, 'customer_name' => 'S', 'total' => $t, 'paid_amount' => 0, 'status' => 'unpaid', 'created_at' => $at]);
    $amt = fn(int $id) => array_values(array_filter(task_reminders_open(), fn($r) => (int) $r['id'] === $id))[0];
    $c = insert('customers', ['name' => 'Sundar']); $bill($c, 2125, $d(-9) . ' 10:00:00');
    $id = task_reminder_save(['kind' => 'payment', 'party' => "c:$c", 'amount' => '2125', 'due_date' => $d(0), 'repeat_every' => 'day'], 0, 1);
    $old = task_reminder_save(['kind' => 'payment', 'party' => "c:$c", 'amount' => '2125', 'due_date' => $d(0), 'repeat_every' => 'day'], 0, 1);
    $fix = task_reminder_save(['kind' => 'payment', 'party' => "c:$c", 'amount' => '500', 'due_date' => $d(0), 'repeat_every' => 'week'], 0, 1);
    q("UPDATE task_reminders SET whole_due = NULL, created_at = ? WHERE id = ?", [$d(-4) . ' 16:39:43', $old]);   // made before V070
    $bill($c, 1000, date('Y-m-d H:i:s'));
    eq($amt($id)['amount'], 3125); eq($amt($old)['amount'], 3125, 'made before V070'); eq([$amt($fix)['amount'], $amt($fix)['due']], [500, 3125]);
    task_reminder_settle($id, ['amount' => 1125, 'mode' => 'Cash'], 1);
    eq($amt($id)['amount'], 2000, 'after a part payment'); eq($amt($old)['amount'], 2000);
    insert('customer_payments', ['customer_id' => $c, 'amount' => 1990, 'mode' => 'Cash', 'paid_on' => today()]);
    eq($amt($fix)['amount'], 10, 'never more than is owed'); eq($amt($id)['amount'], 10);
});
test('all collected: the reminder closes by itself, a repeating one too; while something is due it stays', function () use ($d, $sid) {
    $c = insert('customers', ['name' => 'Daily Motors', 'opening_balance' => 1000]);
    $mk = fn(array $x) => task_reminder_save($x + ['kind' => 'payment', 'party' => "c:$c", 'amount' => '1000', 'due_date' => $d(0)], 0, 1);
    $ids = [$mk(['repeat_every' => 'day']), $mk(['repeat_every' => 'week', 'amount' => '200']), $mk([]), $mk(['kind' => 'task', 'title' => 'Collect payment', 'repeat_every' => 'day'])];
    $keep = [$mk(['kind' => 'task', 'title' => 'Visit the shop', 'amount' => '']), $mk(['kind' => 'cheque'])];
    $open = fn() => array_column(task_reminders_open(), 'amount', 'id');
    $pay = fn(float $a) => insert('customer_payments', ['customer_id' => $c, 'amount' => $a, 'mode' => 'Cash', 'paid_on' => today()]);
    $pay(700); $o = $open();
    eq(array_map(fn($i) => (float) $o[$i], $ids), [300.0, 200.0, 300.0, 300.0], 'part paid: all stay, for the rest');
    $pay(300); $o = $open();
    foreach ($ids as $i) { ok(!isset($o[$i]), "closed $i"); eq(scalar("SELECT status FROM task_reminders WHERE id = ?", [$i]), 'done'); }
    foreach ($keep as $i) ok(array_key_exists($i, $o), 'a to-do and a cheque stay');
    $n = insert('customers', ['name' => 'New Motors']);   // reminder made before the bill
    $id = task_reminder_save(['kind' => 'payment', 'party' => "c:$n", 'amount' => '500', 'due_date' => $d(0), 'repeat_every' => 'day'], 0, 1);
    ok(array_key_exists($id, $open()), 'nothing owed yet: waits');
    insert('customer_payments', ['customer_id' => $n, 'amount' => 50, 'mode' => 'Cash', 'paid_on' => today()]);
    ok(!array_key_exists($id, $open()), 'paid: closed');
    $s = task_reminder_save(['kind' => 'payment', 'party' => "s:$sid", 'title' => 'Pay', 'due_date' => $d(0), 'repeat_every' => 'day'], 0, 1);
    q("UPDATE suppliers SET opening_balance = opening_balance - ? WHERE id = ?", [supplier_balance($sid), $sid]); ok(array_key_exists($s, $open()), 'supplier reminders are not changed');
});

test('"Cheque given" saved as Payment: Cheques filter, number from the note', function () use ($sid) {
    $id = task_reminder_save(['kind' => 'payment', 'party' => "s:$sid", 'title' => 'Cheque given', 'amount' => '5000', 'note' => '72010049', 'due_date' => today()], 0, 1);
    $r = one("SELECT * FROM task_reminders WHERE id = ?", [$id]);
    ok(task_reminder_type($r) === 'cheque', 'type ' . task_reminder_type($r));
    ok(task_reminder_cheque_no($r) === '72010049', 'no. ' . task_reminder_cheque_no($r));
    ok(task_reminder_cheque_no(['note' => 'paid 5,000.00 on 22/12'] + $r) === '', 'amounts and dates are no cheque number');
    ok(task_reminder_type(['title' => 'Pay', 'kind' => 'payment', 'customer_id' => null] + $r) === 'pay', 'other payments stay To pay');
    $s = task_reminder_settle($id, ['amount' => 5000, 'mode' => 'Cheque'], 1);
    $p = one("SELECT mode, note FROM supplier_payments WHERE id = ?", [$s['pay_id']]);
    ok($p['mode'] === 'Cheque' && $p['note'] === 'Cheque 72010049', json_encode($p));
});
$root->exec('DROP DATABASE IF EXISTS vendhan_test_tasks');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
