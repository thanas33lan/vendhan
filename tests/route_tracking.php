<?php
/**
 * Tests for V064 route collection, phase 4 (includes/route_tracking.php): km ignores bad-accuracy jumps, idle stops,
 * the geofence auto check-out, duplicate GPS uploads ignored by client_uuid, the phone's time for offline uploads,
 * rank maths on a fixed data set (tie, absent days), auto End Day, and a route user never reaching another's rank.
 * Throwaway database `vendhan_test_rt`, dropped at the end.   php tests/route_tracking.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_rt');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_rt');
$root->exec('CREATE DATABASE vendhan_test_rt CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_rt');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(fn() => $root->exec('DROP DATABASE IF EXISTS vendhan_test_rt'));   // leave nothing behind

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/route_tracking.php';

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
function jpeg(): string { $im = imagecreatetruecolor(40, 30); imagefill($im, 0, 0, imagecolorallocate($im, 50, 50, 160)); ob_start(); imagejpeg($im); return 'data:image/jpeg;base64,' . base64_encode(ob_get_clean()); }
/** A point $m metres north of (lat, lng) at $at. */
function pt(string $at, float $lat, float $lng, float $north = 0, ?int $acc = 10): array { return ['at' => $at, 'lat' => $lat + $north / 111195, 'lng' => $lng, 'accuracy_m' => $acc]; }

$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$roleId = insert('roles', ['slug' => 'field', 'name' => 'Field staff']);
$ravi = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'field']);
$sam = insert('users', ['name' => 'Sam', 'username' => 'sam', 'password_hash' => 'x', 'role' => 'field']);
$shop = [8.9700, 77.4200];
$cA = insert('customers', ['name' => 'ALPHA', 'active' => 1, 'latitude' => $shop[0], 'longitude' => $shop[1]]);
$cS = insert('customers', ['name' => 'SAMS', 'active' => 1, 'latitude' => 9.1, 'longitude' => 77.5]);
$rRavi = insert('routes', ['name' => 'Surandai']); $rSam = insert('routes', ['name' => 'Alangulam']);
route_save_customers($rRavi, [[$cA, null]]);
route_save_customers($rSam, [[$cS, null]]);
for ($d = 1; $d <= 7; $d++) { insert('route_schedule', ['user_id' => $ravi, 'weekday' => $d, 'route_id' => $rRavi]); insert('route_schedule', ['user_id' => $sam, 'weekday' => $d, 'route_id' => $rSam]); }
route_role_apply($roleId, true);
save_setting('route_auto_end', '23:59');   // today's day stays open during the tests

test('V064 is ready', function () { ok(rt_ready()); });

test('km ignores bad-accuracy points and impossible jumps', function () use ($shop) {
    $d = '2026-12-01 10:';
    $P = [pt($d . '00:00', $shop[0], $shop[1]), pt($d . '02:00', $shop[0], $shop[1], 500), pt($d . '04:00', $shop[0], $shop[1], 30000, 900),   // 900 m accuracy: skipped
          pt($d . '05:00', $shop[0], $shop[1], 60000), pt($d . '06:00', $shop[0], $shop[1], 1000)];                                             // 59 km in 1 min: a jump
    eq(rt_km($P), 1.0);
    eq(rt_km([]), 0.0);
});

test('idle stops: within 100 m for at least the setting', function () use ($shop) {
    $d = '2026-12-01 11:';
    $P = [pt($d . '00:00', $shop[0], $shop[1]), pt($d . '05:00', $shop[0], $shop[1], 30), pt($d . '12:00', $shop[0], $shop[1], 50),
          pt($d . '14:00', $shop[0], $shop[1], 2000), pt($d . '16:00', $shop[0], $shop[1], 2010)];
    $I = rt_idle($P, 10);
    eq(count($I), 1); eq($I[0]['minutes'], 12); eq($I[0]['to'], $d . '12:00');
    eq(rt_idle($P, 15), []);
});

test('geofence decision: away > 250 m for 3 min, broken by a point back near the shop', function () use ($shop) {
    $d = '2026-12-01 12:';
    $near = pt($d . '00:00', $shop[0], $shop[1], 20);
    $a1 = pt($d . '01:00', $shop[0], $shop[1], 400); $a2 = pt($d . '02:30', $shop[0], $shop[1], 500); $a3 = pt($d . '04:00', $shop[0], $shop[1], 600);
    eq(rt_geofence_due([$near, $a1, $a2], $shop[0], $shop[1], 250, 3), null, 'only 1.5 min away');
    eq(rt_geofence_due([$near, $a1, $a2, $a3], $shop[0], $shop[1], 250, 3)['at'], $d . '01:00', 'first away point');
    eq(rt_geofence_due([$a1, $a2, pt($d . '03:00', $shop[0], $shop[1], 10), $a3], $shop[0], $shop[1], 250, 3), null, 'came back: run broken');
    eq(rt_geofence_due([$near, $a1, pt($d . '03:00', $shop[0], $shop[1], 5000, 500), pt($d . '04:30', $shop[0], $shop[1], 30)], $shop[0], $shop[1], 250, 3), null, 'bad fix ignored');
});

test('GPS upload: duplicates ignored by uuid, bad points skipped, geofence checks out the open visit', function () use ($ravi, $owner, $cA, $shop) {
    $U = login_as($ravi);
    rv_day_start($U, $shop[0], $shop[1]);
    $v = rv_checkin($U, $cA, $shop[0], $shop[1], 5, jpeg(), 'v-geo-00001');
    $t0 = strtotime(one("SELECT in_at FROM visits WHERE id = ?", [$v['id']])['in_at']);
    $at = fn(int $s) => date('Y-m-d H:i:s', min(time(), $t0 + $s));
    $mk = fn(string $u, int $s, float $north, ?int $acc = 10) => ['uuid' => $u, 'at' => $at($s), 'lat' => $shop[0] + $north / 111195, 'lng' => $shop[1], 'acc' => $acc, 'bat' => 80];
    [$n, $out] = rt_save_points($U, [$mk('g-0000-0001', 0, 5), $mk('g-0000-0001', 0, 5), ['uuid' => 'g-0000-0002', 'at' => 'nonsense', 'lat' => 1, 'lng' => 1],
                                     ['uuid' => 'g-0000-0003', 'at' => date('Y-m-d H:i:s', time() + 3600), 'lat' => 9, 'lng' => 77]]);
    eq($n, 1, 'one saved'); eq($out, null);
    [$n] = rt_save_points($U, [$mk('g-0000-0001', 0, 5)]);
    eq($n, 0, 'a retry saves nothing');
    // back-date the visit so the away run can last 3 minutes before now
    q("UPDATE visits SET in_at = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 600), $v['id']]);
    q("UPDATE gps_points SET at = ? WHERE client_uuid = 'g-0000-0001'", [date('Y-m-d H:i:s', time() - 590)]);
    $ago = fn(int $s) => date('Y-m-d H:i:s', time() - $s);
    [, $out, $duty] = rt_save_points($U, [['uuid' => 'g-0000-0004', 'at' => $ago(300), 'lat' => $shop[0] + 400 / 111195, 'lng' => $shop[1], 'acc' => 15],
                                          ['uuid' => 'g-0000-0005', 'at' => $ago(60), 'lat' => $shop[0] + 900 / 111195, 'lng' => $shop[1], 'acc' => 15]]);
    eq($out, $v['id'], 'auto check-out'); ok($duty, 'still on duty');
    $row = one("SELECT out_mode, out_at, reasons_done FROM visits WHERE id = ?", [$v['id']]);
    eq($row['out_mode'], 'auto'); eq($row['out_at'], scalar("SELECT at FROM gps_points WHERE client_uuid = 'g-0000-0004'"), 'at the first away point'); eq((int) $row['reasons_done'], 1, 'no due, short visit: nothing to ask');
    throws(fn() => rt_save_points(login_as($owner), []), 'Only for route');
});

test('offline upload keeps the phone\'s time (client_at), but not from the future or days ago', function () use ($ravi, $cA) {
    $U = login_as($ravi);
    $GLOBALS['RV_CLIENT_AT'] = date('Y-m-d H:i:s', time() - 1800);
    eq(rv_now(), $GLOBALS['RV_CLIENT_AT']);
    $GLOBALS['RV_CLIENT_AT'] = date('Y-m-d H:i:s', time() + 3600);
    ok(abs(strtotime(rv_now()) - time()) < 5, 'future: now');
    $GLOBALS['RV_CLIENT_AT'] = date('Y-m-d H:i:s', time() - 5 * 86400);
    ok(abs(strtotime(rv_now()) - time()) < 5, 'too old: now');
    $GLOBALS['RV_CLIENT_AT'] = date('Y-m-d H:i:s', time() - 900);
    $c = rv_collect($U, ['customer_id' => $cA, 'mode' => 'cash', 'amount' => 10, 'client_uuid' => 'c-off-00001'], ['data' => jpeg()]);
    eq($c['collected_at'], $GLOBALS['RV_CLIENT_AT']);
    unset($GLOBALS['RV_CLIENT_AT']);
});

test('score maths and weights', function () {
    eq(rt_score(['collection' => 1, 'visits' => 1, 'overdue' => 1, 'proof' => 1], [40, 25, 20, 15]), 100.0);
    eq(rt_score(['collection' => .5, 'visits' => .8, 'overdue' => 0, 'proof' => 1], [40, 25, 20, 15]), 55.0);
    save_setting('route_rank_weights', '10,20,30,40'); eq(rt_weights(), [10, 20, 30, 40]);
    save_setting('route_rank_weights', 'bad'); eq(rt_weights(), [40, 25, 20, 15]);
    save_setting('route_rank_weights', '40,25,20,15');
});

test('rank on a fixed data set: parts, absent days excluded, tie → higher total', function () use ($ravi, $sam, $owner, $cA, $cS) {
    // one closed past day for each: Sam visited 1 of 1, Ravi 1 of 1 (today's open day too)
    $from = date('Y-m-d', strtotime('-10 days')); $to = today();
    insert('invoices', ['invoice_no' => 'OLD-S', 'invoice_date' => date('Y-m-d', strtotime('-40 days')), 'customer_id' => $cS, 'customer_name' => 'SAMS', 'total' => 1000]);
    $U = login_as($sam);
    rv_day_start($U, 9.1, 77.5);
    rv_checkin($U, $cS, 9.1, 77.5, 5, jpeg(), 'v-sam-00001');
    $c = rv_collect($U, ['customer_id' => $cS, 'mode' => 'upi', 'amount' => 400, 'ref_no' => 'R1', 'client_uuid' => 'c-sam-00001'], ['data' => jpeg()]);
    login_as($owner); rc_verify($c['id'], $owner);
    $R = route_rank($from, $to);
    $s = array_values(array_filter($R, fn($r) => $r['user_id'] === $sam))[0];
    eq($s['due_start'], 1000.0); eq($s['parts']['collection'], 0.4);
    eq($s['parts']['visits'], 1.0, 'visited its 1 stop');
    eq($s['overdue_start'], 1000.0); eq($s['overdue_end'], 600.0); eq($s['parts']['overdue'], 0.4);
    eq($s['parts']['proof'], 1.0);
    eq($s['score'], round(.4 * 40 + 1 * 25 + .4 * 20 + 1 * 15, 1));
    $r = array_values(array_filter($R, fn($r) => $r['user_id'] === $ravi))[0];
    eq($r['planned'], 1, 'Ravi: 1 planned stop'); eq($r['visited'], 1);
    // a leave day: no day, no stops — the visit % does not change
    insert('route_schedule_overrides', ['user_id' => $sam, 'day' => date('Y-m-d', strtotime('-2 days')), 'absent' => 1]);
    eq(array_values(array_filter(route_rank($from, $to), fn($x) => $x['user_id'] === $sam))[0]['parts']['visits'], 1.0, 'absent day excluded');
    // tie on score → the higher total first
    $tie = [['score' => 50.0, 'total' => 100.0, 'name' => 'A'], ['score' => 50.0, 'total' => 900.0, 'name' => 'B']];
    usort($tie, fn($a, $b) => [$b['score'], $b['total'], $a['name']] <=> [$a['score'], $a['total'], $b['name']]);
    eq($tie[0]['name'], 'B');
    eq(array_column(route_rank($from, $to), 'rank'), [1, 2]);
});

test('a route user sees only their own rank card; own GPS only', function () use ($sam, $ravi) {
    $me = route_rank(date('Y-m-01'), today(), $sam);
    eq(array_keys($me), ['rank', 'of', 'score', 'parts', 'weights']);
    eq($me['of'], 2);
    ok(!isset($me['name']) && !isset($me['due_start']), 'no other figures');
    $before = (int) scalar("SELECT COUNT(*) FROM gps_points WHERE user_id = ?", [$ravi]);
    rt_save_points(login_as($sam), [['uuid' => 'g-0000-0004', 'at' => date('Y-m-d H:i:s'), 'lat' => 9.1, 'lng' => 77.5]]);   // Ravi's uuid
    eq((int) scalar("SELECT COUNT(*) FROM gps_points WHERE user_id = ?", [$ravi]), $before, 'cannot overwrite another user\'s point');
});

test('auto End Day: today\'s open day ends after the setting; planned stops not visited become missed', function () use ($sam) {
    save_setting('route_auto_end', '00:00');
    rv_close_old_days($sam);
    $d = rv_day($sam, today());
    ok($d['ended_at'], 'ended'); eq((int) $d['auto_ended'], 1);
    eq(scalar("SELECT COUNT(*) FROM route_stops WHERE day_id = ? AND status = 'planned'", [$d['id']]), 0);
    save_setting('route_auto_end', '23:59');
});

echo "\n$pass passed, $fail failed (test database dropped)\n";
exit($fail ? 1 : 0);
