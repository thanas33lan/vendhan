<?php
/**
 * Tests for V061 route collection, phase 1 (includes/route_collection.php): the route line collection role, route users'
 * customers from their routes + schedule, the route of a date, discount precedence, the new date presets.
 * Throwaway database `vendhan_test_rs`, dropped at the end.   php tests/route_setup.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_rs');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_rs');
$root->exec('CREATE DATABASE vendhan_test_rs CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_rs');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function login_as(int $uid): void { $_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key(); current_user(true); role_denied('*'); route_role_slugs(true); party_ids_reset(); }
function ids(array $rows, string $col = 'id'): array { return array_map('intval', array_column($rows, $col)); }

$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$staff = insert('users', ['name' => 'Counter', 'username' => 'counter', 'password_hash' => 'x', 'role' => 'staff']);
$roleId = insert('roles', ['slug' => 'field', 'name' => 'Field staff']);
$ravi = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'field']);
$c = [];
foreach (['ALPHA', 'BETA', 'GAMMA', 'DELTA', 'EPSILON'] as $n) $c[] = insert('customers', ['name' => $n, 'active' => 1]);
$sup = insert('suppliers', ['name' => 'SUP', 'active' => 1]);
$rA = insert('routes', ['name' => 'Surandai']);
$rB = insert('routes', ['name' => 'Alangulam']);
$rC = insert('routes', ['name' => 'Old route']);
$cust = fn() => ids(all("SELECT id FROM customers WHERE " . party_sql('customer', 'id') . " ORDER BY id"));

test('V061 is ready on a fresh install; settings have their defaults', function () {
    ok(route_ready());
    eq(route_setting('route_radius_m'), '100');
    eq(route_setting('route_rank_weights'), '40,25,20,15');
    eq((int) scalar("SELECT COUNT(*) FROM route_reasons WHERE type = 'nocollect' AND active = 1"), 7);
    eq((int) scalar("SELECT asks_date FROM route_reasons WHERE label = 'Promised to pay on date'"), 1);
});

test('before the flag the role has every privilege', function () use ($ravi) {
    login_as($ravi);
    ok(!is_route_user() && can('bills.create') && can('purchases.view'));
});

test('route role flag: billing, deletes, stock, purchases, settings, reports, cost off; statements, bills, quotations on', function () use ($ravi, $staff, $roleId) {
    route_role_apply($roleId, true);
    login_as($ravi);
    ok(is_route_user(), 'is a route user');
    foreach (['bills.quick', 'bills.create', 'bills.edit', 'bills.delete', 'payments.delete', 'items.adjust', 'items.view', 'stock.free', 'purchases.view',
              'suppliers.view', 'expenses.view', 'settings.view', 'reports.view', 'reports.gst', 'dashboard.view', 'items.cost', 'route.routes', 'route.settings'] as $p)
        ok(!can($p), "$p must be off");
    foreach (ROUTE_ROLE_ALLOW as $p) ok(can($p), "$p must be on");
    eq((int) scalar("SELECT allowed FROM role_permissions WHERE role_id = ? AND perm = 'bills.create'", [$roleId]), 0, 'switch saved off');
    login_as($staff);
    ok(can('bills.create'), 'other roles untouched');
    ok(!can('route.routes'), 'a role without Settings starts without the route pages (V061)');
});

test('a blocked privilege switched back on, or added by a later update, stays off for the route role', function () use ($ravi, $roleId) {
    q("UPDATE role_permissions SET allowed = 1 WHERE role_id = ? AND perm = 'bills.create'", [$roleId]);
    q("INSERT INTO permissions (perm, module, module_label, label) VALUES ('future.thing', 'x', 'X', 'Future')");
    login_as($ravi);
    ok(!can('bills.create'), 'switched on again');
    ok(!can('future.thing'), 'new privilege');
});

test('route users always have party_scope; the Admin role cannot be a route role', function () use ($ravi) {
    eq((int) scalar("SELECT party_scope FROM users WHERE id = ?", [$ravi]), 1);
    q("UPDATE users SET party_scope = 0 WHERE id = ?", [$ravi]);
    login_as($ravi);
    ok(party_scoped(), 'forced even with the switch off');
    q("UPDATE users SET party_scope = 1 WHERE id = ?", [$ravi]);
    try { route_role_apply((int) scalar("SELECT id FROM roles WHERE slug = 'admin'"), true); throw new Exception('accepted'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Admin')); }
});

test('route user sees only the customers of their routes (schedule + future one-day change); suppliers kept', function () use ($ravi, $c, $rA, $rB, $rC, $sup, $cust) {
    party_set_for_user($ravi, 'supplier', [$sup]);
    route_save_customers($rA, [[$c[1], null], [$c[0], '150'], [$c[0], null]]);   // order kept, duplicate dropped
    route_save_customers($rB, [[$c[2], null]]);
    route_save_customers($rC, [[$c[3], null]]);
    eq(ids(all("SELECT customer_id FROM route_customers WHERE route_id = ? ORDER BY seq", [$rA]), 'customer_id'), [$c[1], $c[0]]);
    eq((int) scalar("SELECT radius_m FROM route_customers WHERE route_id = ? AND customer_id = ?", [$rA, $c[0]]), 150);
    q("INSERT INTO route_schedule (user_id, weekday, route_id) VALUES (?, 1, ?), (?, 2, ?)", [$ravi, $rA, $ravi, $rA]);
    q("INSERT INTO route_schedule_overrides (user_id, day, route_id) VALUES (?, ?, ?)", [$ravi, date('Y-m-d', strtotime('+3 days')), $rB]);
    q("INSERT INTO route_schedule_overrides (user_id, day, route_id) VALUES (?, ?, ?)", [$ravi, date('Y-m-d', strtotime('-3 days')), $rC]);   // passed
    eq(route_sync_parties($ravi), 3);
    login_as($ravi);
    eq($cust(), [$c[0], $c[1], $c[2]]);
    ok(party_allowed('supplier', $sup), 'supplier mapping kept');
    ok(!party_allowed('customer', $c[4]));
});

test('a route switched off or edited re-maps its users', function () use ($ravi, $c, $rA, $rB, $cust) {
    q("UPDATE routes SET active = 0 WHERE id = ?", [$rA]);
    route_sync_route($rA);
    login_as($ravi);
    eq($cust(), [$c[2]]);
    q("UPDATE routes SET active = 1 WHERE id = ?", [$rA]);
    route_save_customers($rA, [[$c[4], null]]);
    login_as($ravi);
    eq($cust(), [$c[2], $c[4]]);
});

test('giving a login the route role (Settings → Users) maps it at once; other logins are not touched', function () use ($staff, $c, $rB) {
    q("INSERT INTO route_schedule (user_id, weekday, route_id) VALUES (?, 3, ?)", [$staff, $rB]);
    eq(route_sync_parties($staff), 0, 'staff is not a route user');
    q("UPDATE users SET role = 'field' WHERE id = ?", [$staff]);
    route_role_slugs(true);
    route_user_assigned($staff);
    eq((int) scalar("SELECT party_scope FROM users WHERE id = ?", [$staff]), 1);
    eq(array_keys(party_ids('customer', $staff)), [$c[2]]);
    q("UPDATE users SET role = 'staff', party_scope = 0 WHERE id = ?", [$staff]);
    q("DELETE FROM route_schedule WHERE user_id = ?", [$staff]);
});

test('route of a date: weekly schedule, one-day route change, leave, nothing planned', function () use ($ravi, $rA, $rB) {
    $mon = date('Y-m-d', strtotime('monday next week +14 days'));   // clear of the +3 days change above
    $tue = date('Y-m-d', strtotime($mon . ' +1 day'));
    $wed = date('Y-m-d', strtotime($mon . ' +2 days'));
    $r = route_for_date($ravi, $mon);
    eq([$r['route_id'], $r['source'], $r['absent']], [$rA, 'weekly', false]);
    q("INSERT INTO route_schedule_overrides (user_id, day, route_id) VALUES (?, ?, ?)", [$ravi, $mon, $rB]);
    $r = route_for_date($ravi, $mon);
    eq([$r['route_id'], $r['name'], $r['source']], [$rB, 'Alangulam', 'override']);
    q("INSERT INTO route_schedule_overrides (user_id, day, absent) VALUES (?, ?, 1)", [$ravi, $tue]);
    $r = route_for_date($ravi, $tue);
    eq([$r['route_id'], $r['absent']], [null, true]);
    eq(route_for_date($ravi, $wed), null);
    q("UPDATE routes SET active = 0 WHERE id = ?", [$rA]);
    eq(route_for_date($ravi, date('Y-m-d', strtotime($mon . ' +7 days'))), null, 'inactive route = nothing planned');
    q("UPDATE routes SET active = 1 WHERE id = ?", [$rA]);
});

test('discount precedence: product > brand > customer > product dealer price; percent only', function () use ($c) {
    // MRP 118 incl. GST 18 %, dealer price 80 before GST = 94.40 → 20 % below MRP
    $i1 = insert('items', ['part_number' => 'T1', 'name' => 'Spark plug', 'brand' => 'Bosch', 'gst_rate' => 18, 'mrp' => 118, 'dealer_price' => 80, 'sale_price' => 90]);
    $i2 = insert('items', ['part_number' => 'T2', 'name' => 'Filter', 'brand' => 'Mann', 'gst_rate' => 18, 'mrp' => 200, 'dealer_price' => 0, 'sale_price' => 150]);
    eq(route_discount_pct($c[0], $i1), 20.0, 'dealer price');
    eq(route_discount_rule($c[0], $i1)['from'], 'dealer');
    eq(route_discount_pct($c[0], $i2), 0.0, 'no dealer price, no rule');
    route_discount_set($c[0], '', 0, 10);
    eq(route_discount_pct($c[0], $i1), 10.0, 'customer');
    eq(route_discount_pct($c[0], $i2), 10.0, 'customer, other brand');
    route_discount_set($c[0], 'BOSCH', 0, 12);
    eq(route_discount_pct($c[0], $i1), 12.0, 'brand (any case)');
    eq(route_discount_pct($c[0], $i2), 10.0);
    route_discount_set($c[0], 'ignored', $i1, 15);
    eq(route_discount_pct($c[0], $i1), 15.0, 'product');
    eq(route_discount_rule($c[0], $i1)['from'], 'item');
    eq(route_discount_pct($c[1], $i1), 20.0, 'other customer: dealer price');
    eq(route_discount_rate(118, 20), 94.4);
    route_discount_set($c[0], '', $i1, null);
    eq(route_discount_pct($c[0], $i1), 12.0, 'product rule removed');
    try { route_discount_set($c[0], '', 0, 120); throw new Exception('accepted'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), '100')); }
});

test('date presets: yesterday, this week (Mon → today), last month', function () {
    $t = today();
    $y = date('Y-m-d', strtotime($t . ' -1 day'));
    eq(date_preset('yesterday'), [$y, $y]);
    $w = date_preset('week');
    eq(date('N', strtotime($w[0])), '1', 'starts on Monday');
    eq($w[1], $t);
    ok($w[0] <= $t && strtotime($t) - strtotime($w[0]) < 7 * 86400);
    $first = new DateTime(date('Y-m-01', strtotime($t)));
    $first->modify('-1 month');
    eq(date_preset('last_month'), [$first->format('Y-m-01'), $first->format('Y-m-t')]);
    eq(date_preset('today'), [$t, $t]);
    eq(date_preset('7d')[0], date('Y-m-d', strtotime('-6 days')), 'old presets unchanged');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_rs');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
