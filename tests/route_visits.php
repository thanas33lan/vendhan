<?php
/**
 * Tests for V062 route collection, phase 2 (includes/route_visits.php): Start / End Day, check-in radius and selfie,
 * check-out reasons, collections (proof, edit until verified, never in the ledger), quotations (MRP − %, no purchase price,
 * voice / photo), duplicate client_uuid, and one route user never reaching another's data.
 * Throwaway database `vendhan_test_rv`, dropped at the end.   php tests/route_visits.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_rv');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_rv');
$root->exec('CREATE DATABASE vendhan_test_rv CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_rv');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/route_visits.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
/** The call must fail; returns the exception (RouteAsk carries ->ask). */
function throws(callable $fn, string $like = ''): Throwable
{
    try { $fn(); } catch (Throwable $e) { if ($like !== '' && stripos($e->getMessage(), $like) === false) throw new Exception("wrong error: " . $e->getMessage()); return $e; }
    throw new Exception('expected an error' . ($like ? " ($like)" : ''));
}
function login_as(int $uid): array { $_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key(); current_user(true); role_denied('*'); route_role_slugs(true); party_ids_reset(); return current_user(); }
function jpeg(): string { $im = imagecreatetruecolor(40, 30); imagefill($im, 0, 0, imagecolorallocate($im, 200, 50, 50)); ob_start(); imagejpeg($im); return 'data:image/jpeg;base64,' . base64_encode(ob_get_clean()); }
const VOICE = 'data:audio/webm;codecs=opus;base64,GkXfo0AgQoaBAUL3gQFC8oEEQvOBCEKChHdlYm1Ch4EEQoWBAhhTgGcB';

// shop: a route role, two route users on two routes, customers with / without locations, a bill that makes a due
$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$staff = insert('users', ['name' => 'Counter', 'username' => 'counter', 'password_hash' => 'x', 'role' => 'staff']);
$roleId = insert('roles', ['slug' => 'field', 'name' => 'Field staff']);
$ravi = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'field']);
$sam = insert('users', ['name' => 'Sam', 'username' => 'sam', 'password_hash' => 'x', 'role' => 'field']);
$shop = [8.9700, 77.4200];   // ALPHA's shop
$cA = insert('customers', ['name' => 'ALPHA', 'active' => 1, 'phone' => '9876543210', 'latitude' => $shop[0], 'longitude' => $shop[1]]);
$cB = insert('customers', ['name' => 'BETA', 'active' => 1, 'latitude' => 8.9800, 'longitude' => 77.4300]);
$cN = insert('customers', ['name' => 'NOLOC', 'active' => 1]);
$cS = insert('customers', ['name' => 'SAMS', 'active' => 1, 'latitude' => 9.1, 'longitude' => 77.5]);
insert('invoices', ['invoice_no' => 'B1', 'invoice_date' => date('Y-m-d', strtotime('-20 days')), 'customer_id' => $cA, 'customer_name' => 'ALPHA', 'total' => 5000]);
$rRavi = insert('routes', ['name' => 'Surandai']);
$rSam = insert('routes', ['name' => 'Alangulam']);
route_save_customers($rRavi, [[$cB, null], [$cA, 60], [$cN, null]]);
route_save_customers($rSam, [[$cS, null]]);
for ($d = 1; $d <= 7; $d++) { insert('route_schedule', ['user_id' => $ravi, 'weekday' => $d, 'route_id' => $rRavi]); insert('route_schedule', ['user_id' => $sam, 'weekday' => $d, 'route_id' => $rSam]); }
route_role_apply($roleId, true);
$item = insert('items', ['part_number' => 'P1', 'name' => 'Brake shoe', 'brand' => 'TVS', 'gst_rate' => 18, 'mrp' => 450, 'purchase_price' => 123.4567,
                         'sale_price' => 350, 'dealer_price' => 300, 'active' => 1]);
route_discount_set($cA, '', 0, 12);   // ALPHA: 12 % off the MRP

test('V062 is ready; only route users may use the field actions', function () use ($staff, $ravi) {
    ok(rv_ready());
    throws(fn() => rv_today(login_as($staff)), 'Only for route collection logins');
    ok(is_array(rv_today(login_as($ravi))));
});

test('Today before Start Day lists the route in order; check-in is refused until the day starts', function () use ($ravi, $cA, $cB, $cN, $shop) {
    $U = login_as($ravi);
    $t = rv_today($U);
    eq($t['day'], null);
    eq(array_column($t['stops'], 'customer_id'), [$cB, $cA, $cN], 'route order');
    eq($t['stops'][1]['due']['due'], 5000.0, 'due badge');
    eq($t['stops'][1]['due']['days'], 20, 'overdue days from the bill date');
    ok($t['stops'][1]['due']['overdue'], 'over 15 days is overdue');
    throws(fn() => rv_checkin($U, $cA, $shop[0], $shop[1], 5, jpeg(), 'v-early-0001'), 'Start your day first');
});

test('Start Day makes the stops; leave and "no route" are refused', function () use ($ravi, $sam, $cA, $owner) {
    $U = login_as($ravi);
    rv_day_start($U, 8.97, 77.42);
    $t = rv_today($U);
    ok($t['day'] && !$t['day']['ended_at']);
    eq(count($t['stops']), 3);
    ok($t['stops'][0]['stop_id'] > 0, 'stops saved');
    insert('route_schedule_overrides', ['user_id' => $sam, 'day' => today(), 'absent' => 1]);
    throws(fn() => rv_day_start(login_as($sam)), 'leave');
    q("DELETE FROM route_schedule_overrides WHERE user_id = ?", [$sam]);
});

test('check-in: radius checked on the server, no location → save it first, selfie needed', function () use ($ravi, $cA, $cN, $shop) {
    $U = login_as($ravi);
    $far = throws(fn() => rv_checkin($U, $cA, $shop[0] + 0.001, $shop[1], 5, jpeg(), 'v-far-00001'));   // ~111 m away, radius 60 m
    ok($far instanceof RouteAsk && $far->ask === 'far', 'too far');
    eq($far->data['radius_m'], 60, 'the route\'s own radius for this customer');
    $noloc = throws(fn() => rv_checkin($U, $cN, $shop[0], $shop[1], 5, jpeg(), 'v-noloc-001'));
    ok($noloc instanceof RouteAsk && $noloc->ask === 'location');
    rv_save_location($U, $cN, 8.9500, 77.4000);
    throws(fn() => rv_save_location($U, $cN, 8.9, 77.4), 'already has a location');
    throws(fn() => rv_checkin($U, $cA, $shop[0], $shop[1], 5, '', 'v-noselfie1'), 'selfie');
    $v = rv_checkin($U, $cA, $shop[0] + 0.0003, $shop[1], 5, jpeg(), 'v-alpha-0001');   // ~33 m
    ok($v['id'] > 0 && $v['distance_m'] >= 30 && $v['distance_m'] <= 36, 'inside the radius');
    eq((string) scalar("SELECT status FROM route_stops WHERE customer_id = ?", [$cA]), 'checked_in');
    eq((string) scalar("SELECT kind FROM route_files WHERE id = (SELECT selfie_id FROM visits WHERE id = ?)", [$v['id']]), 'selfie');
});

test('the same client_uuid again returns the same visit (no duplicate)', function () use ($ravi, $cA, $shop) {
    $U = login_as($ravi);
    $a = (int) scalar("SELECT id FROM visits WHERE client_uuid = 'v-alpha-0001'");
    $again = rv_checkin($U, $cA, $shop[0], $shop[1], 5, jpeg(), 'v-alpha-0001');
    eq($again['id'], $a);
    eq((int) scalar("SELECT COUNT(*) FROM visits"), 1);
});

test('check-out: due > 0 and nothing collected → no-collection reason; promise date asked; "Other" needs a note', function () use ($ravi) {
    $U = login_as($ravi);
    $vid = (int) scalar("SELECT id FROM visits WHERE client_uuid = 'v-alpha-0001'");
    $e = throws(fn() => rv_checkout($U, $vid, []));
    ok($e instanceof RouteAsk && $e->ask === 'reason' && $e->data['type'] === 'nocollect');
    ok(scalar("SELECT out_at FROM visits WHERE id = ?", [$vid]) === null, 'still checked in');
    $promise = (int) scalar("SELECT id FROM route_reasons WHERE label = 'Promised to pay on date'");
    throws(fn() => rv_checkout($U, $vid, ['nocollect_reason' => $promise]), 'promised');
    $other = (int) scalar("SELECT id FROM route_reasons WHERE type = 'nocollect' AND label = 'Other'");
    throws(fn() => rv_checkout($U, $vid, ['nocollect_reason' => $other]), 'note');
    $v = rv_checkout($U, $vid, ['nocollect_reason' => $promise, 'promise_date' => date('Y-m-d', strtotime('+3 days')), 'nocollect_note' => 'Friday']);
    ok($v['out_at'] !== null);
    eq((int) scalar("SELECT reasons_done FROM visits WHERE id = ?", [$vid]), 1);
    eq((string) scalar("SELECT status FROM route_stops WHERE customer_id = (SELECT customer_id FROM visits WHERE id = ?)", [$vid]), 'visited');
});

test('more than 30 min → delay reason; a collection in the visit means no no-collection question', function () use ($ravi, $cA, $shop) {
    $U = login_as($ravi);
    $v = rv_checkin($U, $cA, $shop[0], $shop[1], 5, jpeg(), 'v-alpha-0002');
    q("UPDATE visits SET in_at = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 45 * 60), $v['id']]);
    rv_collect($U, ['client_uuid' => 'col-in-visit-1', 'customer_id' => $cA, 'visit_id' => $v['id'], 'mode' => 'cash', 'amount' => 500], ['data' => jpeg()]);
    $e = throws(fn() => rv_checkout($U, $v['id'], []));
    ok($e instanceof RouteAsk && $e->data['type'] === 'delay', 'only the delay question');
    $delay = (int) scalar("SELECT id FROM route_reasons WHERE type = 'delay' AND label = 'Order discussion'");
    $out = rv_checkout($U, $v['id'], ['delay_reason' => $delay]);
    ok($out['minutes'] >= 45);
});

test('next check-in closes an open visit automatically; its questions must be answered before checking in again', function () use ($ravi, $cA, $cB, $shop) {
    $U = login_as($ravi);
    $v = rv_checkin($U, $cA, $shop[0], $shop[1], 5, jpeg(), 'v-alpha-0003');   // due, nothing collected → needs a reason
    $e = throws(fn() => rv_checkin($U, $cB, 8.9800, 77.4300, 5, jpeg(), 'v-beta-00001'));
    ok($e instanceof RouteAsk && $e->ask === 'reasons', 'asked first');
    eq((string) scalar("SELECT out_mode FROM visits WHERE id = ?", [$v['id']]), 'auto');
    eq(count(rv_questions($ravi)), 1);
    eq(rv_today($U)['ask'][0]['visit_id'], $v['id'], 'Today shows the question');
    rv_checkout($U, $v['id'], ['nocollect_reason' => (int) scalar("SELECT id FROM route_reasons WHERE label = 'Shop closed'")]);
    eq(count(rv_questions($ravi)), 0);
    $b = rv_checkin($U, $cB, 8.9800, 77.4300, 5, jpeg(), 'v-beta-00001');
    ok($b['id'] > 0);
});

test('collections: proof needed, duplicate uuid → same row, edit until verified, never in the ledger', function () use ($ravi, $cA) {
    $U = login_as($ravi);
    $before = customer_balance($cA);
    throws(fn() => rv_collect($U, ['customer_id' => $cA, 'mode' => 'cash', 'amount' => 100], null), 'photo of the cash');
    throws(fn() => rv_collect($U, ['customer_id' => $cA, 'mode' => 'upi', 'amount' => 100], ['data' => jpeg()]), 'reference');
    throws(fn() => rv_collect($U, ['customer_id' => $cA, 'mode' => 'cheque', 'amount' => 100, 'cheque_no' => '1'], ['data' => jpeg()]), 'cheque');
    $c = rv_collect($U, ['client_uuid' => 'col-upi-0001', 'customer_id' => $cA, 'mode' => 'upi', 'amount' => 1200, 'ref_no' => 'UTR9'], ['data' => jpeg()]);
    $again = rv_collect($U, ['client_uuid' => 'col-upi-0001', 'customer_id' => $cA, 'mode' => 'upi', 'amount' => 1200, 'ref_no' => 'UTR9'], ['data' => jpeg()]);
    eq($again['id'], $c['id'], 'same row');
    eq((int) scalar("SELECT COUNT(*) FROM route_collections WHERE client_uuid = 'col-upi-0001'"), 1);
    eq($c['status'], 'awaiting');
    $e = rv_collect($U, ['mode' => 'upi', 'amount' => 1250, 'ref_no' => 'UTR9X'], null, null, $c['id']);
    eq($e['amount'], 1250.0, 'edited while awaiting');
    ok($e['proof'], 'old proof kept');
    $e = rv_collect_ack($U, $c['id'], ['data' => jpeg()]);
    ok($e['ack'], 'ack photo saved');
    q("UPDATE route_collections SET status = 'needs_correction' WHERE id = ?", [$c['id']]);
    eq(rv_collect($U, ['mode' => 'upi', 'amount' => 1250, 'ref_no' => 'UTR10'], null, null, $c['id'])['status'], 'awaiting', 'fixed → sent again');
    q("UPDATE route_collections SET status = 'verified' WHERE id = ?", [$c['id']]);
    throws(fn() => rv_collect($U, ['mode' => 'upi', 'amount' => 1, 'ref_no' => 'x'], null, null, $c['id']), 'only the admin');
    throws(fn() => rv_collect_ack($U, $c['id'], ['data' => jpeg()]), 'only the admin');
    eq(customer_balance($cA), $before, 'the ledger is untouched');
    eq((int) scalar("SELECT COUNT(*) FROM customer_payments"), 0);
    eq(rv_due($cA)['awaiting'], 500.0, 'awaiting verify shown on the badge (the verified one is not)');
    $ack = rv_ack($U, $c['id']);
    ok(str_contains($ack['text'], 'subject to verification') && $ack['phone'] === '919876543210');
});

test('quotation: MRP − the admin\'s % from the server, no purchase price anywhere, voice + photo, edit until seen', function () use ($ravi, $owner, $cA, $item) {
    $U = login_as($ravi);
    $rows = rv_items($U, $cA, 'brake');
    eq(count($rows), 1);
    eq([$rows[0]['mrp'], $rows[0]['pct'], $rows[0]['rate']], [450.0, 12.0, 396.0], 'MRP 450 − 12 % = 396');
    $json = json_encode($rows);
    ok(!str_contains($json, 'purchase') && !str_contains($json, '123.45'), 'no purchase price in the product search');
    $q = rv_quote_save($U, ['client_uuid' => 'q-0001-abcd', 'customer_id' => $cA, 'items' => [['item_id' => $item, 'qty' => 2, 'rate' => 1]],
                            'voices' => [['data' => VOICE, 'seconds' => 999]], 'photos' => [jpeg()]]);
    eq($q['total'], 792.0, '2 × 396 (a rate sent by the phone is ignored)');
    eq($q['lines'][0]['pct'], 12.0, 'the % is kept as the line discount');
    eq($q['status'], 'taken');
    eq(count($q['files']), 2);
    eq((int) scalar("SELECT seconds FROM quotation_files WHERE kind = 'voice'"), 120, 'voice capped at the setting');
    ok(!str_contains(json_encode($q), '123.45') && !str_contains(json_encode($q), 'purchase'), 'no purchase price in the quotation');
    eq(rv_quote_save($U, ['client_uuid' => 'q-0001-abcd', 'customer_id' => $cA])['id'], $q['id'], 'duplicate uuid');
    eq((int) scalar("SELECT COUNT(*) FROM quotations"), 1);
    $e = rv_quote_save($U, ['id' => $q['id'], 'items' => [['item_id' => $item, 'qty' => 3]], 'remove_files' => [$q['files'][1]['id']]]);
    eq([$e['total'], count($e['files'])], [1188.0, 1], 'edited: 3 × 396, photo removed');
    throws(fn() => rv_quote_save($U, ['client_uuid' => 'q-empty', 'customer_id' => $cA]), 'Add products');
    rv_quote_seen($q['id'], login_as($owner));
    $U = login_as($ravi);
    eq(rv_quote($U, $q['id'])['status'], 'seen');
    throws(fn() => rv_quote_save($U, ['id' => $q['id'], 'items' => [['item_id' => $item, 'qty' => 1]]]), 'already seen');
    rv_quote_seen($q['id'], $U);   // a route user opening it changes nothing
    ok(rv_quote_file($U, $q['files'][0]['id']) !== null, 'own voice file opens');
});

test('route user B cannot reach A\'s customer, visit, collection, quotation or pictures', function () use ($ravi, $sam, $cA, $cS) {
    $vid = (int) scalar("SELECT id FROM visits WHERE user_id = ? ORDER BY id LIMIT 1", [$ravi]);
    $col = (int) scalar("SELECT id FROM route_collections WHERE user_id = ? ORDER BY id LIMIT 1", [$ravi]);
    $qid = (int) scalar("SELECT id FROM quotations LIMIT 1");
    $fid = (int) scalar("SELECT id FROM quotation_files LIMIT 1");
    $S = login_as($sam);
    throws(fn() => rv_customer($S, $cA), 'not one of yours');
    throws(fn() => rv_items($S, $cA, ''), 'not one of yours');
    throws(fn() => rv_visit($S, $vid), 'not found');
    throws(fn() => rv_checkout($S, $vid, []), 'not found');
    throws(fn() => rv_collection($S, $col), 'not found');
    throws(fn() => rv_collect($S, ['mode' => 'cash', 'amount' => 1], null, null, $col), 'not found');
    throws(fn() => rv_ack($S, $col), 'not found');
    throws(fn() => rv_collect($S, ['customer_id' => $cA, 'mode' => 'cash', 'amount' => 5], ['data' => jpeg()]), 'not one of yours');
    throws(fn() => rv_quote($S, $qid), 'not found');
    ok(rv_quote_file($S, $fid) === null, 'quotation file');
    ok(rv_collection_picture($S, $col, 'proof') === null, 'proof photo');
    eq(rv_collections($S, '2000-01-01', today()), [], 'own list is empty');
    eq(rv_quotes($S), [], 'own quotations empty');
    throws(fn() => rv_collect($S, ['client_uuid' => 'col-upi-0001', 'customer_id' => $cS, 'mode' => 'cash', 'amount' => 5], ['data' => jpeg()]), 'not found');
    eq(count(rv_items($S, $cS, '')), 1, 'own customer works');
});

test('End Day: open visit checked out, unvisited stops missed; a day left open closes itself the next day', function () use ($ravi, $sam, $cS, $cN) {
    $U = login_as($ravi);
    rv_day_end($U);
    $t = rv_today($U);
    ok($t['day']['ended_at'] !== null);
    ok($t['open'] === null, 'no open visit');
    eq((string) scalar("SELECT status FROM route_stops WHERE customer_id = ?", [$cN]), 'missed');
    $S = login_as($sam);   // Sam started yesterday and never ended it
    $d = insert('route_days', ['user_id' => $sam, 'day' => date('Y-m-d', strtotime('-1 day')), 'route_id' => null, 'started_at' => date('Y-m-d 09:00:00', strtotime('-1 day'))]);
    insert('route_stops', ['day_id' => $d, 'customer_id' => $cS, 'seq' => 1]);
    rv_today($S);
    $row = one("SELECT * FROM route_days WHERE id = ?", [$d]);
    eq([$row['auto_ended'], substr($row['ended_at'], 11)], [1, '21:00:00'], 'auto End Day at 21:00');
    eq((string) scalar("SELECT status FROM route_stops WHERE day_id = ?", [$d]), 'missed');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_rv');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
