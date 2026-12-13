<?php
/**
 * Tests for signing in with an email (includes/login_directory.php, V046) on a many-company copy that is also the
 * directory, and for clean addresses (url() without ".php").
 * Throwaway database `vendhan_test_le`, dropped at the end.   php tests/login_email.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_le');
define('MULTI_COMPANY', true);
$mailLog = sys_get_temp_dir() . '/vendhan_test_le_mail_' . getmypid() . '.txt';
define('MAIL_LOG_FILE', $mailLog);
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_SERVER['HTTP_HOST'] = 'billora.example.com';
$_SERVER['HTTPS'] = 'on';
define('LOGIN_DIRECTORY_HOSTS', 'example.com');
define('LOGIN_DIRECTORY_URL', 'https://billora.example.com/' . basename(dirname(__DIR__)) . '/');   // this test copy is the directory
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_le');
$root->exec('CREATE DATABASE vendhan_test_le CHARACTER SET utf8mb4');
require_once __DIR__ . '/../includes/companies.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/captcha.php';
require_once __DIR__ . '/../includes/login_directory.php';
$made = [];

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
    tenant_use_none('');
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function last_otp(): string { global $mailLog; preg_match_all('/^\s+(\d{6})$/m', (string) @file_get_contents($mailLog), $m); return (string) end($m[1]); }
function cap(): array { $c = captcha_new($a); return ['captcha_token' => $c['token'], 'captcha' => $a]; }
function signup(string $name, string $code, string $email, string $user): array
{
    global $made;
    $r = signup_start(['company_name' => $name, 'owner_name' => 'Owner ' . $code, 'email' => $email, 'phone' => '9876543210', 'code' => $code,
        'username' => $user, 'password' => 'secret123', 'business_type' => 'general', 'state_code' => '33', 'gstin' => ''] + cap());
    if (!$r['ok']) return $r;
    $made[] = $code;
    return signup_verify($r['token'], last_otp());
}
$site = fn(string $code) => LOGIN_DIRECTORY_URL . $code . '/';

test('register Acme: the owner login gets the email and is listed for Acme', function () use ($site) {
    $r = signup('Acme Traders', 'acme', 'Owner@Acme.test', 'acmeboss');
    ok(!empty($r['ok']), 'sign-up: ' . json_encode($r));
    tenant_use('acme');
    eq(scalar("SELECT email FROM users WHERE username = 'acmeboss'"), 'owner@acme.test');
    tenant_use_none('');
    eq(login_dir_find('owner@acme.test'), [['base' => $site('acme'), 'name' => 'Acme Traders']]);
});

test('the same email cannot register a second company', function () use ($site) {
    $r = signup_start(['company_name' => 'Copy', 'owner_name' => 'X', 'email' => 'owner@acme.test', 'phone' => '9876543210', 'code' => 'copycat',
        'username' => 'copy', 'password' => 'secret123', 'business_type' => 'general', 'state_code' => '33', 'gstin' => ''] + cap());
    ok(!$r['ok'] && str_contains($r['errors']['email'] ?? '', 'Acme Traders'), json_encode($r));
});

test('sign in with the email (any case) or the username; wrong password refused', function () {
    tenant_use('acme');
    eq(user_for_login('OWNER@acme.test')['username'], 'acmeboss');
    eq(user_for_login('acmeboss')['username'], 'acmeboss');
    ok(user_for_login('nobody@acme.test') === null);
    ok(@login_attempt('owner@acme.test', 'secret123'), 'email + password');   // @: no session in the command line
    ok(!@login_attempt('owner@acme.test', 'wrong'), 'wrong password');
});

test('Beta: another shop\'s email is refused, a free one is listed, a disabled login is unlisted', function () use ($site) {
    $r = signup('Beta Stores', 'beta', 'boss@beta.test', 'betaboss');
    ok(!empty($r['ok']), json_encode($r));
    eq(login_dir_find('boss@beta.test')[0]['base'], $site('beta'));
    tenant_use('beta');
    $_SERVER['HTTP_HOST'] = 'billora.example.com';
    $why = login_dir_taken_here('owner@acme.test', $site('beta'));
    eq($why, 'Acme Traders');
    $sid = insert('users', ['name' => 'Staff', 'username' => 'staff1', 'password_hash' => password_hash('pw1234', PASSWORD_DEFAULT), 'role' => 'staff', 'email' => 'staff@beta.test']);
    ok(str_contains(login_email_problem('staff@beta.test'), 'Another login'), 'same shop duplicate');
    tenant_use_none('');
    login_dir_check('staff@beta.test', $site('beta'));
    eq(login_dir_find('staff@beta.test')[0]['base'], $site('beta'));
    tenant_use('beta');
    q("UPDATE users SET active = 0 WHERE id = ?", [$sid]);
    tenant_use_none('');
    login_dir_check('staff@beta.test', $site('beta'));
    eq(login_dir_find('staff@beta.test'), []);
});

test('a shop cannot take an email listed for another shop that still has it', function () use ($site) {
    $r = login_dir_check('owner@acme.test', $site('beta'));
    ok(!$r['listed'], 'beta does not have it: nothing listed');
    eq(login_dir_find('owner@acme.test')[0]['base'], $site('acme'));
});

test('sites outside LOGIN_DIRECTORY_HOSTS or without https are not listed', function () {
    ok(!login_dir_check('x@y.test', 'https://evil.test/')['ok']);
    ok(!login_dir_check('x@y.test', 'http://shop.example.com/')['ok']);
    ok(login_dir_host_ok('https://vendhan.example.com/'));
});

test('the directory root has no logins of its own', function () {
    ok(login_dir_has_here('owner@acme.test') === null);
});

test('clean addresses: pages lose .php, endpoints keep it', function () {
    eq(clean_path('admin/login.php'), 'admin/login');
    eq(clean_path('admin/index.php#tu'), 'admin/#tu');
    eq(clean_path('admin/customers/view.php?id=3&x=a.php'), 'admin/customers/view?id=3&x=a.php');
    eq(clean_path('index.php'), '');
    eq(clean_path('admin/api/mobile.php?a=x'), 'admin/api/mobile.php?a=x');
    eq(clean_path('captcha.php'), 'captcha.php');
    eq(clean_path('find.php?a=has'), 'find.php?a=has');
    eq(clean_path('assets/x.js'), 'assets/x.js');
});

test('new sign-in email: the first device is only remembered, a new one is told, a known one is not', function () use ($made) {
    require_once __DIR__ . '/../includes/signin_notice.php';
    tenant_use($made[0]);
    eq(signin_is_new(901, 'web:a'), false); eq(signin_is_new(901, 'web:a'), false); eq(signin_is_new(901, 'web:b'), true); eq(signin_is_new(901, 'web:b'), false); eq(signin_is_new(901, 'web:a'), false);
    eq(signin_is_new(902, 'app:X'), false);                      // another login has its own list
    eq(signin_is_new(903, 'app:SM-1', ['app:SM-2']), true);      // signed in on another phone before this was added
    for ($i = 0; $i < 30; $i++) signin_is_new(904, "web:$i");
    eq(count(json_decode(setting('signin_dev_904'), true)), 20);
});
test('device names', function () {
    $wv = fn($v) => "Mozilla/5.0 (Linux; Android 14; SM-A155F Build/UP1A.231005.007; wv) AppleWebKit/537.36 Chrome/$v";
    eq(signin_phone_model($wv('120.0')), 'SM-A155F'); eq(signin_phone_model($wv('143.0')), 'SM-A155F'); eq(signin_phone_model(''), 'Phone');
    eq(signin_phone_model(substr($wv('1'), 0, 60)), 'SM-A155F');
    eq(signin_browser_name('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36'), 'Chrome on Windows');
    ok(signin_mail('a@example.com', 'Ravi', 'R & Sons', '13 Dec 2026, 12:30 PM', 'Chrome on Windows')); global $mailLog;
    ok(str_contains((string) file_get_contents($mailLog), 'New sign-in to R & Sons'));
    eq(signin_mail_ready(['email' => '']), false);
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_le');
@unlink($mailLog);
foreach ($made as $c) foreach (['assets/uploads/c/' . $c, 'bills/c/' . $c] as $dir) @rmdir(APP_ROOT . '/' . $dir);
foreach (['assets/uploads/c', 'bills/c'] as $dir) @rmdir(APP_ROOT . '/' . $dir);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
