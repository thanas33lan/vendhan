<?php
/**
 * Tests for V063 route collection, phase 3 (includes/route_collection.php money section): verify makes exactly one payment
 * (the ledger due drops), reject never touches the ledger, needs correction → edit → awaiting, a cheque gets its pending
 * cheque row, cash + UPI from one customer in both lists, level 1 = level 2 = sum of level 3, cash in hand after handovers,
 * overdue days from the bill date, and a route user seeing only their own money.
 * Throwaway database `vendhan_test_rc`, dropped at the end.   php tests/route_collections.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_rc');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_rc');
$root->exec('CREATE DATABASE vendhan_test_rc CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_rc');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(fn() => $root->exec('DROP DATABASE IF EXISTS vendhan_test_rc'));   // leave nothing behind

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/collections.php';
require_once __DIR__ . '/../includes/route_visits.php';
require_once __DIR__ . '/../includes/customer_ledger.php';
require_once __DIR__ . '/../includes/books.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function throws(callable $fn, string $like = ''): Throwable
{
    try { $fn(); } catch (Throwable $e) { if ($like !== '' && stripos($e->getMessage(), $like) === false) throw new Exception("wrong error: " . $e->getMessage()); return $e; }
    throw new Exception('expected an error' . ($like ? " ($like)" : ''));
}
function login_as(int $uid): array { $_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key(); current_user(true); role_denied('*'); route_role_slugs(true); party_ids_reset(); return current_user(); }
function jpeg(): array { $im = imagecreatetruecolor(40, 30); imagefill($im, 0, 0, imagecolorallocate($im, 50, 160, 50)); ob_start(); imagejpeg($im); return ['data' => 'data:image/jpeg;base64,' . base64_encode(ob_get_clean())]; }
function pays(int $cid): int { return (int) scalar("SELECT COUNT(*) FROM customer_payments WHERE customer_id = ?", [$cid]); }

$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$roleId = insert('roles', ['slug' => 'field', 'name' => 'Field staff']);
$ravi = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'field']);
$sam = insert('users', ['name' => 'Sam', 'username' => 'sam', 'password_hash' => 'x', 'role' => 'field']);
$cA = insert('customers', ['name' => 'ALPHA', 'active' => 1, 'phone' => '9876543210']);
$cB = insert('customers', ['name' => 'BETA', 'active' => 1]);
$cS = insert('customers', ['name' => 'SAMS', 'active' => 1]);
insert('invoices', ['invoice_no' => 'B1', 'invoice_date' => date('Y-m-d', strtotime('-20 days')), 'customer_id' => $cA, 'customer_name' => 'ALPHA', 'total' => 5000]);
insert('invoices', ['invoice_no' => 'B2', 'invoice_date' => date('Y-m-d', strtotime('-3 days')), 'customer_id' => $cB, 'customer_name' => 'BETA', 'total' => 2000]);
insert('invoices', ['invoice_no' => 'B3', 'invoice_date' => today(), 'customer_id' => $cS, 'customer_name' => 'SAMS', 'total' => 900]);
$rRavi = insert('routes', ['name' => 'Surandai']); $rSam = insert('routes', ['name' => 'Alangulam']);
route_save_customers($rRavi, [[$cA, null], [$cB, null]]);
route_save_customers($rSam, [[$cS, null]]);
for ($d = 1; $d <= 7; $d++) { insert('route_schedule', ['user_id' => $ravi, 'weekday' => $d, 'route_id' => $rRavi]); insert('route_schedule', ['user_id' => $sam, 'weekday' => $d, 'route_id' => $rSam]); }
route_role_apply($roleId, true);

$C = [];   // collections made below
$col = function (int $uid, int $cid, string $mode, float $amt, array $x = []) use (&$C): array {
    $c = rv_collect(login_as($uid), ['customer_id' => $cid, 'mode' => $mode, 'amount' => $amt, 'client_uuid' => 'c-' . bin2hex(random_bytes(5))] + $x, jpeg());
    return $C[] = $c;
};

test('V063 is ready', function () { ok(rc_money_ready()); ok(rv_ready()); });

test('verify makes exactly one payment and the due drops; verifying twice is refused', function () use ($col, $ravi, $owner, $cA) {
    $c = $col($ravi, $cA, 'cash', 1500);
    eq(customer_balance($cA), 5000.0, 'awaiting: not in the ledger');
    login_as($owner);
    $pid = rc_verify($c['id'], $owner);
    eq(pays($cA), 1);
    eq(customer_balance($cA), 3500.0, 'due after verify');
    $p = one("SELECT * FROM customer_payments WHERE id = ?", [$pid]);
    eq($p['mode'], 'Cash'); eq((int) $p['created_by'], $ravi, 'created by the route user'); eq($p['paid_on'], today());
    eq(one("SELECT status, payment_id FROM route_collections WHERE id = ?", [$c['id']]), ['status' => 'verified', 'payment_id' => $pid]);
    throws(fn() => rc_verify($c['id'], $owner), 'only awaiting');
    eq(pays($cA), 1, 'still one payment');
    throws(fn() => rv_collect(login_as($ravi), ['mode' => 'cash', 'amount' => 1], null, null, $c['id']), 'only the admin');
    ok(rc_receipt($pid)['wa'] !== '', 'receipt on WhatsApp');
});

test('reject never touches the ledger; needs correction → edit → awaiting; cancel', function () use ($col, $ravi, $owner, $cB) {
    $c = $col($ravi, $cB, 'upi', 700, ['ref_no' => 'UPI1']);
    $other = (int) scalar("SELECT id FROM route_reasons WHERE type = 'reject' AND label = 'Other'");
    login_as($owner);
    throws(fn() => rc_reject($c['id'], $other, '', $owner), 'note');
    rc_reject($c['id'], $other, 'Wrong reference', $owner);
    eq(pays($cB), 0); eq(customer_balance($cB), 2000.0);
    $r = rv_collection_row(rv_collection(login_as($ravi), $c['id']));
    eq($r['status'], 'needs_correction'); eq($r['reject_note'], 'Wrong reference'); ok($r['editable']);
    $e = rv_collect(login_as($ravi), ['mode' => 'upi', 'amount' => 700, 'ref_no' => 'UPI1-FIXED'], null, null, $c['id']);
    eq($e['status'], 'awaiting', 'sent again');
    $d = $col($ravi, $cB, 'cash', 50);
    rc_cancel($d['id'], $owner);
    eq(rc_get($d['id'])['status'], 'cancelled');
    eq(pays($cB), 0);
});

test('a cheque verified gets its pending cheque row', function () use ($col, $ravi, $owner, $cB) {
    $c = $col($ravi, $cB, 'cheque', 300, ['cheque_no' => '123456', 'cheque_date' => today(), 'cheque_bank' => 'SBI']);
    login_as($owner);
    $pid = rc_verify($c['id'], $owner);
    $ch = one("SELECT * FROM cheques WHERE source = 'customer_payment' AND source_id = ?", [$pid]);
    ok($ch, 'cheque row');
    eq([$ch['status'], $ch['cheque_no'], $ch['bank_name']], ['pending', '123456', 'SBI']);
    eq(one("SELECT mode FROM customer_payments WHERE id = ?", [$pid])['mode'], 'Cheque');
});

test('cash + UPI from one customer: in both lists with the right parts and the "also paid" note', function () use ($col, $ravi, $owner, $cA) {
    $u = $col($ravi, $cA, 'upi', 400, ['ref_no' => 'U2']);
    $cash = rc_level_customers($ravi, today(), today(), 'cash');
    $onl = rc_level_customers($ravi, today(), today(), 'online');
    $a = array_values(array_filter($cash, fn($r) => $r['customer_id'] === $cA))[0];
    $b = array_values(array_filter($onl, fn($r) => $r['customer_id'] === $cA))[0];
    eq($a['collected'], 1500.0); eq($a['also'], 400.0);
    eq($b['collected'], 400.0); eq($b['also'], 1500.0);
    eq($b['remaining'], 3100.0, 'remaining = due 3500 − 400 awaiting');
    eq($b['due_before'], 5000.0, 'due before today\'s collections');
    eq($a['days'], 20, 'days from the bill date'); ok($a['overdue'], 'over 15 days: red');
    ok($b['awaiting'], 'UPI part still awaiting');
});

test('level 1 total = level 2 total = sum of level 3', function () use ($col, $sam, $ravi, $cS) {
    $col($sam, $cS, 'cash', 250);
    $L1 = rc_level_users(today(), today());
    $r1 = array_values(array_filter($L1, fn($u) => $u['user_id'] === $ravi))[0];
    $L2 = rc_level_user($ravi, today(), today());
    $L3 = array_sum(array_column(rc_level_customers($ravi, today(), today(), 'cash'), 'collected')) + array_sum(array_column(rc_level_customers($ravi, today(), today(), 'online'), 'collected'));
    eq($r1['total'], $L2['total']); eq(round($L3, 2), $L2['total']);
    eq($L2['total'], 1500 + 700 + 300 + 400, 'cancelled not counted');
    eq([$L2['cash'], $L2['upi'], $L2['cheque']], [1500.0, 1100.0, 300.0]);
    eq($L2['verified'], 1800.0); eq($L2['awaiting'], 1100.0);
    eq($L1[0]['user_id'], $ravi, 'sorted by total, top first');
    eq(rc_level_users(today(), today(), 'name')[0]['name'], 'Ravi');
});

test('cash in hand = collected − received handovers; short keeps the difference; daily report balances', function () use ($ravi, $owner, $sam) {
    $U = login_as($ravi);
    eq(rc_cash_in_hand($ravi), 1500.0);
    throws(fn() => rc_handover($U, 2000, '', 'h-0001-aaaa'), 'more than the cash in hand');
    $h = rc_handover($U, 1000, 'to office', 'h-0002-aaaa');
    eq(rc_handover($U, 1000, '', 'h-0002-aaaa')['id'], $h['id'], 'a retry returns the same');
    eq(rc_cash_in_hand($ravi), 1500.0, 'pending: still in hand');
    throws(fn() => rc_handover($U, 600, '', 'h-0003-aaaa'), 'more than the cash in hand');
    rc_handover_confirm($h['id'], 'short', 900, 'counted 900', $owner);
    eq(rc_cash_in_hand($ravi), 600.0);
    throws(fn() => rc_handover_confirm($h['id'], 'received', null, '', $owner), 'already');
    $d = rc_cash_days($ravi, date('Y-m-d', strtotime('-1 day')), today());
    eq($d[1], ['date' => today(), 'opening' => 0.0, 'collected' => 1500.0, 'handed' => 900.0, 'closing' => 600.0]);
    throws(fn() => rc_handover(login_as($owner), 10, ''), 'Only route');
    eq(rc_cash_in_hand($sam), 250.0);
});

test('a route user sees only their own money (API: own totals, own lists)', function () use ($sam, $ravi, $cA) {
    $U = login_as($sam);
    $L = rc_level_user((int) $U['id'], today(), today());
    eq($L['total'], 250.0);
    eq(rc_level_customers((int) $U['id'], today(), today(), 'cash')[0]['name'], 'SAMS');
    throws(fn() => rv_collection($U, (int) scalar("SELECT id FROM route_collections WHERE user_id = ? LIMIT 1", [$ravi])), 'not found');
    eq(rv_collection_picture($U, (int) scalar("SELECT id FROM route_collections WHERE user_id = ? LIMIT 1", [$ravi]), 'proof'), null, 'not another user\'s proof');
});

test('the shared receive: website / app payments go through customer_payment_receive', function () use ($cA, $owner) {
    $before = customer_balance($cA);
    $pid = customer_payment_receive($cA, 100, 'UPI', today(), null, 'x', $owner, '10:30:00');
    eq(customer_balance($cA), $before - 100);
    eq(one("SELECT created_at FROM customer_payments WHERE id = ?", [$pid])['created_at'], today() . ' 10:30:00');
});

test('Collect page of a route shop: who, when and where; money not verified yet stays out of the total', function () use ($col, $ravi, $owner, $cA) {
    login_as($owner);
    $was = collections_list(today(), today());
    $visit = insert('visits', ['client_uuid' => 'v-place', 'user_id' => $ravi, 'customer_id' => $cA, 'in_at' => today() . ' 09:00:00', 'in_lat' => 8.9101, 'in_lng' => 77.4202, 'out_at' => today() . ' 09:20:00']);
    $id = insert('route_collections', ['client_uuid' => 'c-place', 'user_id' => $ravi, 'customer_id' => $cA, 'visit_id' => $visit, 'mode' => 'cash', 'amount' => 120, 'collected_at' => today() . ' 09:10:00']);
    $w = collections_list(today(), today());
    eq([$w['route'], $w['total'], $w['awaiting']['total'] - $was['awaiting']['total'], $w['awaiting']['count'] - $was['awaiting']['count']], [true, $was['total'], 120.0, 1], 'awaiting: apart');
    $x = array_values(array_filter($w['awaiting']['rows'], fn($r) => $r['id'] === $id))[0];
    eq([$x['by'], $x['time'], $x['place'], $x['status']], ['Ravi', '09:10', ['lat' => 8.9101, 'lng' => 77.4202], 'awaiting']);
    $pid = rc_verify($id, $owner);
    $v = collections_list(today(), today());
    eq([$v['total'] - $was['total'], $v['awaiting']['count']], [120.0, $was['awaiting']['count']], 'verified: in the total, once');
    $x = array_values(array_filter($v['rows'], fn($r) => $r['src'] === 'pay' && $r['id'] === $pid))[0];
    eq([$x['by'], $x['time'], $x['place'], $x['status']], ['Ravi', '09:10', ['lat' => 8.9101, 'lng' => 77.4202], 'verified']);
    eq($v['total'], tile_report('collected', today(), today())['total'], 'the same as Home');
});

echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
