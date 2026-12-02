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

$root->exec('DROP DATABASE IF EXISTS vendhan_test_tasks');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
