<?php
/**
 * Tests for many companies on one copy and one database (includes/tenant.php, includes/companies.php):
 * table renaming, registration with an emailed code, two companies that never see each other's data, the free trial.
 * Throwaway database `vendhan_test_mc`, dropped at the end.   php tests/companies.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_mc');
define('MULTI_COMPANY', true);
$mailLog = sys_get_temp_dir() . '/vendhan_test_mc_mail_' . getmypid() . '.txt';
define('MAIL_LOG_FILE', $mailLog);
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_HOST'] = 'billora.example.com';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_mc');
$root->exec('CREATE DATABASE vendhan_test_mc CHARACTER SET utf8mb4');
require_once __DIR__ . '/../includes/companies.php';
require_once __DIR__ . '/../includes/auth.php';   // session_db_key()
$made = [];   // folders made for the test companies (removed at the end)

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function last_otp(): string
{
    global $mailLog;
    preg_match_all('/^\s+(\d{6})$/m', (string) @file_get_contents($mailLog), $m);
    return (string) end($m[1]);
}
function cap(): array { $c = captcha_new($a); return ['captcha_token' => $c['token'], 'captcha' => strtolower($a)]; }
function signup(string $name, string $code, string $email, string $user): array
{
    $r = signup_start(['company_name' => $name, 'owner_name' => 'Owner ' . $code, 'email' => $email, 'phone' => '9876543210', 'code' => $code,
        'username' => $user, 'password' => 'secret123', 'business_type' => 'spares', 'state_code' => '33', 'gstin' => ''] + cap());
    if (!$r['ok']) throw new Exception('signup_start: ' . json_encode($r['errors']));
    return [$r, signup_verify($r['token'], last_otp())];
}

// ---------------------------------------------------------------- SQL renaming
test('renames company tables, keeps strings, columns, aliases and comments', function () {
    tenant('acme');
    eq(tenant_sql("SELECT i.name, items.qty FROM items i JOIN `invoice_items` ii ON ii.item_id = i.id WHERE i.name = 'items' -- items\n"),
       "SELECT i.name, c_acme_items.qty FROM c_acme_items i JOIN `c_acme_invoice_items` ii ON ii.item_id = i.id WHERE i.name = 'items' -- items\n");
    eq(tenant_sql("INSERT INTO settings (k, v) VALUES ('users', \"roles\") ON DUPLICATE KEY UPDATE v = VALUES(v)"),
       "INSERT INTO c_acme_settings (k, v) VALUES ('users', \"roles\") ON DUPLICATE KEY UPDATE v = VALUES(v)");
    eq(tenant_sql("SHOW TABLES LIKE 'godowns'"), "SHOW TABLES LIKE 'c_acme_godowns'");
    eq(tenant_sql("SHOW COLUMNS FROM invoices LIKE 'gst_period'"), "SHOW COLUMNS FROM c_acme_invoices LIKE 'gst_period'");
    eq(tenant_sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"), "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()");
    eq(tenant_sql("CONSTRAINT fk_licence_msg_key FOREIGN KEY (key_id) REFERENCES licence_keys(id)"),
       "CONSTRAINT c_acme_fk_licence_msg_key FOREIGN KEY (key_id) REFERENCES c_acme_licence_keys(id)");
    eq(tenant_sql("SELECT 'it''s' AS a, 'a\\'b' AS b, 1e3 FROM users /* users */"), "SELECT 'it''s' AS a, 'a\\'b' AS b, 1e3 FROM c_acme_users /* users */");
    eq(tenant_sql("SELECT * FROM companies WHERE code = ?"), "SELECT * FROM companies WHERE code = ?", 'central table untouched');
    tenant('');
});
test('without a company, a company table cannot be used', function () {
    $threw = false;
    try { tenant_sql('SELECT * FROM items'); } catch (RuntimeException $e) { $threw = true; }
    ok($threw, 'must throw');
});

// ---------------------------------------------------------------- captcha
test('captcha: right answer once (any case), not twice; wrong, forged and expired refused', function () {
    $c = captcha_new($a);
    ok(str_starts_with($c['image'], 'data:image/png;base64,') && strlen($c['image']) > 1000, 'png picture');
    ok(strlen($a) === CAPTCHA_LEN && !preg_match('/[01OIL]/', $a), 'answer letters');
    ok(!str_contains($c['token'], $a), 'answer not in the token');
    ok(captcha_check($c['token'], ' ' . strtolower($a) . ' '), 'right answer');
    ok(!captcha_check($c['token'], $a), 'second use refused');
    $c = captcha_new($a);
    ok(!captcha_check($c['token'], $a === 'AAAAA' ? 'BBBBB' : 'AAAAA'), 'wrong answer');
    ok(!captcha_check($c['token'], $a), 'a wrong try uses the picture up');
    $c = captcha_new($a);
    [$n, , $sig] = explode('.', $c['token']);
    ok(!captcha_check($n . '.' . (time() + 9999) . '.' . $sig, $a), 'changed expiry refused');
    ok(!captcha_check($n . '.' . (time() - 1) . '.' . $sig, $a), 'expired refused');
    ok(!captcha_check('', ''), 'empty refused');
});
test('sign-up without the captcha is refused', function () {
    $r = signup_start(['company_name' => 'Zeta', 'owner_name' => 'Z', 'email' => 'z@example.com', 'phone' => '9876543210', 'code' => 'zeta',
        'username' => 'zed', 'password' => 'secret123', 'state_code' => '33']);
    ok(!$r['ok'] && isset($r['errors']['captcha']), json_encode($r));
    $r = signup_start(['company_name' => 'Zeta', 'owner_name' => 'Z', 'email' => 'z@example.com', 'phone' => '9876543210', 'code' => 'zeta',
        'username' => 'zed', 'password' => 'secret123', 'state_code' => '33', 'captcha_token' => captcha_new()['token'], 'captcha' => 'XXXXX']);
    ok(!$r['ok'] && str_contains($r['errors']['captcha'], 'did not match'), json_encode($r));
});

// ---------------------------------------------------------------- registration
test('form errors: bad email, short password, reserved code, GSTIN of another state', function () {
    $r = signup_start(['company_name' => 'X', 'owner_name' => 'Y', 'email' => 'nope', 'phone' => '123', 'code' => 'admin',
        'username' => 'a b', 'password' => '123', 'state_code' => '33', 'gstin' => '29ABCDE1234F1Z5']);
    ok(!$r['ok']);
    foreach (['email', 'phone', 'code', 'username', 'password', 'gstin'] as $k) ok(isset($r['errors'][$k]), "error for $k");
});
test('code suggestion from the name', fn() => eq(company_code_suggest('Sri Murugan Stores & Co.'), 'srimuruganstores'));
test('register Acme: code emailed, wrong code refused, right code makes the company', function () use (&$made) {
    $r = signup_start(['company_name' => 'Acme Auto Spares', 'owner_name' => 'Ravi', 'email' => 'Ravi@Example.com', 'phone' => '98765 43210',
        'code' => 'acme', 'username' => 'ravi', 'password' => 'secret123', 'business_type' => 'spares', 'state_code' => '33', 'gstin' => ''] + cap());
    ok($r['ok'], json_encode($r));
    eq($r['email'], 'ravi@example.com');
    ok(strlen(last_otp()) === 6, 'code in the email');
    eq(company_code_problem('acme'), 'Someone is registering this code right now. Choose another.');
    eq(company_code_problem('acme', 'RAVI@example.com '), null, 'same email may start again');
    // the app was closed while Ravi read his email: he fills the form again with the same email + code
    $old = $r['token'];
    ok(signup_get($old) !== null, 'waiting');
    $r = signup_start(['company_name' => 'Acme Auto Spares', 'owner_name' => 'Ravi', 'email' => 'ravi@example.com', 'phone' => '98765 43210',
        'code' => 'acme', 'username' => 'ravi', 'password' => 'secret123', 'business_type' => 'spares', 'state_code' => '33', 'gstin' => ''] + cap());
    ok($r['ok'], 'restart: ' . json_encode($r));
    eq(signup_get($old), null, 'older waiting one replaced');
    eq((int) scalar("SELECT COUNT(*) FROM company_signups WHERE code = 'acme' AND done_at IS NULL"), 1);
    $bad = signup_verify($r['token'], '000000' === last_otp() ? '111111' : '000000');
    ok(!$bad['ok'] && str_contains($bad['error'], 'Wrong code'));
    $good = signup_verify($r['token'], last_otp());
    ok($good['ok'], json_encode($good));
    $made[] = 'acme';
    eq($good['company'], 'acme');
    eq($good['url'], 'https://billora.example.com' . BASE_URL . 'acme/admin/login');
    eq($good['app_site'], 'billora.example.com' . BASE_URL . 'acme');
    ok(!signup_verify($r['token'], last_otp())['ok'], 'second use refused');
    eq(company_code_problem('acme'), 'This code is taken. Choose another.');
    ok(str_contains((string) file_get_contents(MAIL_LOG_FILE), 'is ready on Billora'), 'welcome email');
});
test('Acme has every table, its owner login, settings and a 14-day trial', function () {
    $n = (int) scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'c\\_acme\\_%'");
    eq($n, count(tenant_tables()));
    tenant_use('acme');
    eq(scalar("SELECT username FROM users"), 'ravi');
    ok(password_verify('secret123', (string) scalar("SELECT password_hash FROM users")));
    eq(setting('company_name'), 'Acme Auto Spares');
    eq(setting('invoice_prefix'), 'AAS');
    eq(count(migrations_pending()), 0, 'migrations marked applied');
    $s = licence_state(true);
    eq($s['status'], 'demo'); eq($s['left_days'], 14); ok(!$s['locked']);
    ok(is_dir(APP_ROOT . '/assets/uploads/c/acme') && is_dir(APP_ROOT . '/bills/c/acme'), 'folders');
    tenant_use_none('');
});
test('register Beta; the two companies never see each other', function () use (&$made) {
    [, $v] = signup('Beta Traders', 'beta', 'beta@example.com', 'ravi');   // same username, other company: fine
    ok($v['ok'], json_encode($v));
    $made[] = 'beta';
    tenant_use('acme');
    insert('items', ['name' => 'Brake shoe', 'part_number' => 'BS1', 'sale_price' => 100, 'stock_qty' => 5]);
    save_setting('company_phone', '1111111111');
    eq((int) scalar("SELECT COUNT(*) FROM items"), 1);
    tenant_use('beta');
    eq((int) scalar("SELECT COUNT(*) FROM items"), 0, 'Beta sees no Acme items');
    eq(setting('company_name'), 'Beta Traders');
    ok(setting('company_phone') !== '1111111111', 'settings are per company');
    $kA = (function () { tenant_use('acme'); return session_db_key(); })();
    $kB = (function () { tenant_use('beta'); return session_db_key(); })();
    ok($kA !== $kB, 'a login of one company is not valid in the other');
    tenant_use_none('');
});
test('switching company forgets the signed-in user (no leak between companies in one run)', function () {
    tenant_use('acme');
    $_SESSION = ['uid' => 1, 'db' => session_db_key()];
    eq(current_user()['password_hash'], scalar("SELECT password_hash FROM users WHERE id = 1"));
    tenant_use('beta');
    eq(current_user(), null, 'the acme sign-in is not valid in beta');
    $_SESSION = ['uid' => 1, 'db' => session_db_key()];
    eq(current_user()['password_hash'], scalar("SELECT password_hash FROM users WHERE id = 1"), 'beta user, not the cached acme one');
    $_SESSION = [];
    tenant_use_none('');
});
test('trial over: locked, with the trial message', function () {
    tenant_use('beta');
    save_setting('demo_started_at', date('Y-m-d H:i:s', time() - 15 * 86400));
    $s = licence_state(true);
    eq($s['status'], 'expired'); ok($s['locked']); eq($s['left_days'], 0);
    eq(demo_left_text($s), '0 days');
    tenant_use_none('');
});
test('trial extended by the provider: from now when it is over, else from its end; never with a licence key', function () {
    require_once APP_ROOT . '/includes/billora_db.php';
    $raw = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=vendhan_test_mc;charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $end = billora_trial_extend($raw, 'beta', 7);
    ok(abs($end - time() - 7 * 86400) < 5, 'over: 7 days from now');
    tenant_use('beta'); $s = licence_state(true); eq([$s['status'], $s['locked'], $s['left_days']], ['demo', false, 7]);
    eq(billora_trial_extend($raw, 'beta', 3), $end + 3 * 86400, 'running: added to its end');
    foreach ([['beta', 0], ['beta', 91], ['nosuch', 7], ['bad-code', 7]] as [$c, $d]) { try { billora_trial_extend($raw, $c, $d); $no = false; } catch (RuntimeException $e) { $no = true; } ok($no, "$c $d refused"); }
    tenant_use('beta'); save_setting('licence_token', 'x');
    try { billora_trial_extend($raw, 'beta', 7); $no = false; } catch (RuntimeException $e) { $no = true; } ok($no, 'licensed: refused');
    q("DELETE FROM settings WHERE k = 'licence_token'"); save_setting('demo_started_at', date('Y-m-d H:i:s', time() - 15 * 86400)); licence_state(true);
    tenant_use_none('');
});
test('AI: each company counts its own readings; monthly limit and provider switches', function () {
    require_once APP_ROOT . '/includes/ai.php';
    tenant_use('acme');
    licence_state(true);   // the previous test left beta's (expired) state cached
    ok(edition_denies('purchases.scan') === false, 'a company on its free trial may try bill reading');
    ok(ai_blocked_reason() === null, 'allowed at first');
    for ($i = 0; $i < AI_MONTHLY_LIMIT; $i++) ai_log_use('bill_read', 'claude-haiku-5-5', (object) ['inputTokens' => 5000, 'outputTokens' => 2000]);
    eq(ai_uses_this_month(), AI_MONTHLY_LIMIT);
    ok(str_contains((string) ai_blocked_reason(), 'used up'), 'limit reached');
    eq(ai_limit_state(), [AI_MONTHLY_LIMIT, AI_MONTHLY_LIMIT]);
    tenant_use('beta');
    eq(ai_uses_this_month(), 0, 'beta does not see acme\'s use');
    ok(ai_blocked_reason() === null, 'beta still allowed');
    tenant_use_none('');
    ai_company_table(db());
    q("INSERT INTO company_ai (code, monthly_limit) VALUES ('acme', 100)");
    q("INSERT INTO company_ai (code, ai_off) VALUES ('beta', 1)");
    tenant_use('acme');
    ok(ai_blocked_reason() === null, 'a higher limit set by the provider lets acme go on');
    tenant_use('beta');
    ok(str_contains((string) ai_blocked_reason(), 'switched off'), 'beta switched off by the provider');
    tenant_use_none('');
    q("UPDATE company_ai SET ai_off = 0 WHERE code = 'beta'");
    q("INSERT INTO company_ai (code, ai_off) VALUES ('*', 1)");
    tenant_use('beta');
    ok(str_contains((string) ai_blocked_reason(), 'switched off'), 'all companies switched off');
    tenant_use_none('');
});
test('rate limit: at most 6 registrations an hour from one network', function () {
    $n = (int) scalar("SELECT COUNT(*) FROM company_signups WHERE ip = ?", ['203.0.113.9']);
    for ($i = $n; $i < SIGNUP_PER_IP_HOUR; $i++) q("INSERT INTO company_signups (token, email, code, data, otp_hash, sent_at, expires_at, ip) VALUES (?, 'x@y.z', ?, '{}', '', NOW(), NOW(), ?)", [bin2hex(random_bytes(16)), 'zz' . $i, '203.0.113.9']);
    $r = signup_start(['company_name' => 'Gamma', 'owner_name' => 'G', 'email' => 'g@example.com', 'phone' => '9876543210', 'code' => 'gamma',
        'username' => 'gee', 'password' => 'secret123', 'state_code' => '33'] + cap());
    ok(!$r['ok'] && isset($r['errors']['_']));
});
test('a failed set-up leaves no tables behind', function () {
    $threw = false;
    try { company_create(['code' => 'delta', 'company_name' => 'Delta', 'owner_name' => 'D', 'email' => 'd@x.y', 'phone' => '1', 'state_code' => '99', 'gstin' => '', 'business_type' => 'spares', 'username' => 'd', 'password' => 'x']); }
    catch (Throwable $e) { $threw = true; }
    ok($threw, 'bad state code must fail');
    eq((int) scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'c\\_delta\\_%'"), 0);
    eq((int) scalar("SELECT COUNT(*) FROM companies WHERE code = 'delta'"), 0);
    eq(tenant(), '');
});

$root->exec('DROP DATABASE IF EXISTS vendhan_test_mc');
@unlink($mailLog);
foreach ($made as $c) foreach (['assets/uploads/c/' . $c, 'bills/c/' . $c] as $dir) @rmdir(APP_ROOT . '/' . $dir);
foreach (['assets/uploads/c', 'bills/c'] as $dir) @rmdir(APP_ROOT . '/' . $dir);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
