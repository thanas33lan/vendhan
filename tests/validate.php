<?php
/**
 * Tests for the field checks (includes/validate.php) and the sign-in safety (includes/auth.php: wrong-password limit,
 * sign out everywhere). Throwaway database `vendhan_test_validate`, re-created each run and dropped at the end.
 *   php tests/validate.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_validate');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_validate');
$root->exec('CREATE DATABASE vendhan_test_validate CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_validate');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/supplier_card.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a !== $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
$good = fn(array $r) => $r[1] === null;

test('phone: mobile numbers in any common writing', function () {
    foreach (['9876543210', '98765 43210', '+91 98765-43210', '919876543210', '09876543210'] as $p) eq(v_phone($p)[0], '9876543210', $p);
    eq(v_phone('')[0], null); eq(v_phone('  ')[1], null, 'empty is fine');
});
test('phone: landlines with STD code, not for WhatsApp', function () {
    ok(v_phone('0452 2345678')[1] === null); eq(v_phone('0452-2345678')[0], '04522345678');
    ok(v_phone('0452 2345678', 'WhatsApp', true)[1] !== null, 'WhatsApp must be a mobile');
});
test('phone: wrong ones say why', function () {
    foreach (['12345', '98765432101234', 'abc9876543210', '1234567890', '0000000000'] as $p) ok(v_phone($p)[1] !== null, $p);
    ok(str_contains((string) v_phone('12345', 'Phone')[1], '10-digit'));
});
test('GSTIN: real ones pass (any case, spaces)', function () {
    eq(v_gstin('29AAICP2912R1ZR')[0], '29AAICP2912R1ZR'); eq(v_gstin(' 27aapfu0939f1zv ')[0], '27AAPFU0939F1ZV');
    eq(v_gstin('')[0], null);
});
test('GSTIN: wrong length / pattern / check letter / state are refused', function () {
    ok(str_contains((string) v_gstin('29AAICP2912R1Z')[1], '15 characters'));
    ok(v_gstin('27AAPFU0939F1ZW')[1] !== null, 'check character');
    ok(v_gstin('ABCDEFGHIJKLMNO')[1] !== null, 'pattern');
});
test('state code: 2 digits, must match the GSTIN', function () {
    eq(v_state('7')[0], '07'); eq(v_state('33')[1], null); ok(v_state('45')[1] !== null); ok(v_state('ab')[1] !== null);
    eq(v_state('', '29AAICP2912R1ZR')[0], '29', 'taken from the GSTIN');
    ok(str_contains((string) v_state('33', '29AAICP2912R1ZR')[1], 'does not match'));
});
test('email / PIN code', function () {
    eq(v_email(' Shop@Example.COM ')[0], 'shop@example.com'); ok(v_email('shop@')[1] !== null);
    eq(v_pincode('625 001')[0], '625001'); ok(v_pincode('012345')[1] !== null); ok(v_pincode('62500')[1] !== null);
});
test('text: required and length', function () {
    ok(str_contains((string) v_text('', 'Name', 10, true)[1], 'required')); eq(v_text('', 'Name', 10)[0], null);
    ok(str_contains((string) v_text(str_repeat('அ', 11), 'Name', 10)[1], 'too long'), 'counts letters, not bytes');
    eq(v_text(str_repeat('அ', 10), 'Name', 10)[1], null);
});
test('amounts: commas and ₹ fine; minus, words and huge refused', function () {
    eq(v_amount('1,250.50', 'Amount')[0], 1250.5); eq(v_amount('₹ 99', 'Amount')[0], 99.0); eq(v_amount('', 'Amount')[0], 0.0);
    ok(v_amount('-5', 'Amount')[1] !== null); ok(v_amount('abc', 'Amount')[1] !== null); ok(v_amount('99999999999', 'Amount')[1] !== null);
    eq(v_amount('-500', 'Opening balance', -1e8, 1e8)[1], null, 'a minus balance where allowed');
});
test('GST rates', function () {
    foreach (['0', '5', '18', '18.00', '28', '40', '0.25'] as $r) ok(gst_rate_ok($r), $r);
    foreach (['17', '100', 'x', '-5'] as $r) ok(!gst_rate_ok($r), $r);
    ok(v_gst_rate('13')[1] !== null);
});
test('dates: real, not future, not too old', function () {
    eq(v_date(today())[1], null); ok(v_date('2026-02-30')[1] !== null, 'no 30 Feb'); ok(v_date('22-12-2026')[1] !== null);
    ok(str_contains((string) v_date(date('Y-m-d', strtotime('+3 days')))[1], 'future'));
    eq(v_date(date('Y-m-d', strtotime('+3 days')), 'Due', true)[1], null, 'future allowed when asked');
    ok(str_contains((string) v_date('2001-01-01', 'Date', false, 2)[1], 'years ago'));
});
test('passwords: 8+, not the username, not a common one', function () {
    ok(password_problem('abc12') !== null); ok(password_problem('ravi1234', 'RAVI1234') !== null);
    ok(password_problem('12345678') !== null); ok(password_problem('aaaaaaaa') !== null);
    eq(password_problem('Shop@2026', 'ravi'), null); eq(PW_MIN, 8);
});
test('Checks: collects one message per box, escapes in the alert', function () {
    $_SESSION = [];
    $V = new Checks; $V->take(v_phone('123'), 'phone'); $V->take(v_text('', 'Name', 5, true), 'name'); $V->add('phone', 'second message ignored');
    eq(count($V->errors), 2); ok(!$V->ok()); $V->flash();
    $f = flash(); eq(count($f), 1); eq($f[0]['type'], 'danger'); ok(str_contains($f[0]['msg'], 'Please fix 2 things'));
    $V = new Checks; $V->add('x', '<script>alert(1)</script>'); $V->flash(); ok(!str_contains(flash()[0]['msg'], '<script>'), 'escaped');
    ok(str_contains(form_errors_js(), 'is-invalid'), 'boxes marked red');
});
test('flash_html: unknown type becomes info, role for errors', function () {
    $h = flash_html([['msg' => 'x', 'type' => '"><b>'], ['msg' => 'y', 'type' => 'danger']]);
    ok(!str_contains($h, '"><b>')); ok(str_contains($h, 'alert-info')); ok(str_contains($h, 'role="alert"'));
});
test('supplier quick save: bad phone / GSTIN / state refused, good saved clean', function () {
    eq(supplier_quick_save(['name' => 'A', 'phone' => '123'])[0], 0);
    eq(supplier_quick_save(['name' => 'A', 'gstin' => '27AAPFU0939F1ZW'])[0], 0);
    eq(supplier_quick_save(['name' => 'A', 'gstin' => '29AAICP2912R1ZR', 'state_code' => '33'])[0], 0);
    [$id, $err] = supplier_quick_save(['name' => 'Good Supplier', 'phone' => '+91 98765 43210', 'gstin' => '29aaicp2912r1zr']);
    eq($err, null); $s = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
    eq($s['phone'], '9876543210'); eq($s['gstin'], '29AAICP2912R1ZR'); eq($s['state_code'], '29');
});
test('wrong passwords: blocked after the limit, a good sign-in clears it', function () {
    $_SERVER['REMOTE_ADDR'] = '10.9.8.7';
    insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => password_hash('Shop@2026', PASSWORD_DEFAULT), 'role' => 'admin']);
    eq(login_blocked('ravi'), 0);
    for ($i = 0; $i < WEB_FAILS_USER; $i++) ok(!@login_attempt('ravi', 'wrong' . $i));
    eq(login_blocked('ravi'), WEB_FAILS_MINUTES, 'blocked');
    eq(login_blocked('someone_else'), 0, 'other usernames are not blocked');
    q("DELETE FROM mobile_login_fails");
    ok(@login_attempt('ravi', 'Shop@2026')); eq(login_blocked('ravi'), 0);
});
test('sign out everywhere: phones deleted (but the one keeping), old sessions dropped', function () {
    $uid = (int) scalar("SELECT id FROM users WHERE username = 'ravi'");
    $t1 = insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => str_repeat('a', 64)]);
    insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => str_repeat('b', 64)]);
    $_SESSION = ['uid' => $uid, 'db' => session_db_key(), 'at' => time() - 100, 'seen' => time()];
    current_user(true);
    user_sign_out_everywhere($uid, $t1);
    eq((int) scalar("SELECT COUNT(*) FROM mobile_tokens WHERE user_id = ?", [$uid]), 1, 'only the kept phone');
    $_SESSION = ['uid' => $uid, 'db' => session_db_key(), 'at' => time() - 100, 'seen' => time()];
    current_user(true); eq(current_user(), null, 'a browser signed in before the reset is signed out');
});
test('idle for longer than SESSION_IDLE_HOURS: signed out', function () {
    $uid = (int) scalar("SELECT id FROM users WHERE username = 'ravi'");
    $_SESSION = ['uid' => $uid, 'db' => session_db_key(), 'at' => time() + 5, 'seen' => time() - SESSION_IDLE_HOURS * 3600 - 10];
    current_user(true); eq(current_user(), null);
    $_SESSION = ['uid' => $uid, 'db' => session_db_key(), 'at' => time() + 5, 'seen' => time() - 600];
    current_user(true); ok(current_user() !== null, 'recently used: still signed in');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_validate');   // no shop-like data stays on this laptop
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
