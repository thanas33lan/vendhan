<?php
/**
 * Tests for editions & licensing (includes/licence.php). Throwaway database `vendhan_test_lic`, re-created each run.
 *
 *   php tests/licence.php
 *
 * Runs twice: as a CUSTOMER copy (LICENCE_SIGN_SECRET forced empty — demo, lock, limits, nightly clean-up) and, in a
 * child process, as the LICENCE SERVER (config/local.php's secret — making keys, activating, one company per key).
 * The server run hands a real signed token back to the customer run, which must then be Professional.
 * Skipped server part when this machine is not the licence server.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$asServer = in_array('--server', $argv, true);

define('DB_NAME', 'vendhan_test_lic');
if (!$asServer) define('LICENCE_SIGN_SECRET', '');   // a customer copy
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';

if (!$asServer) {
    $root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_lic');
    $root->exec('CREATE DATABASE vendhan_test_lic CHARACTER SET utf8mb4');
    $root->exec('USE vendhan_test_lic');
    $root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
    $root = null;
}
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
function eq($a, $b, string $m = ''): void { if ($a !== $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }

// ================================================================= licence server (child process)
if ($asServer) {
    $iid = $argv[2] ?? str_repeat('a', 32);
    $out = ['token' => null];
    test('this machine is the licence server', fn() => ok(licence_is_server()) || eq(edition(), 'premium'));
    test('server is always the top edition (Premium: vendhan login has everything), never locked', function () {
        $s = licence_state(true); eq($s['edition'], 'premium'); eq($s['status'], 'server'); eq($s['locked'], false);
        eq(edition_has('voice'), VOICE_ON, 'voice control follows its one switch'); ok(edition_has('ai') && edition_has('privileges') && edition_has('group_quotes'), 'every feature on the server');
    });
    $pro = licence_key_new('professional'); $ent = licence_key_new('enterprise'); $rev = licence_key_new('professional');
    foreach ([[$pro, 'professional'], [$ent, 'enterprise'], [$rev, 'professional']] as [$k, $ed]) insert('licence_keys', ['licence_key' => $k, 'edition' => $ed]);
    q("UPDATE licence_keys SET status = 'revoked' WHERE licence_key = ?", [$rev]);
    $req = fn($k, $ed, $id, $co = 'Sri Murugan Stores') => ['key' => $k, 'edition' => $ed, 'install_id' => $id, 'company' => $co, 'gstin' => '33ABCDE1234F1Z5'];

    test('key format: VPRO-XXXXX-XXXXX-XXXXX-XXXXX, edition from prefix', function () use ($pro, $ent) {
        ok(preg_match('/^VPRO(-[0-9A-HJKMNP-TV-Z]{5}){4}$/', $pro) === 1, $pro); eq(licence_key_edition($pro), 'professional'); eq(licence_key_edition($ent), 'enterprise');
        $prm = licence_key_new('premium'); ok(str_starts_with($prm, 'VPRM-'), $prm); eq(licence_key_edition($prm), 'premium');
        eq(licence_key_parse(licence_key_full($prm, 'https://x.example.com/'))['edition'], 'premium');
        eq(licence_key_normalise(strtolower(str_replace('-', ' ', $pro))), $pro, 'typed in lower case with spaces');
    });
    test('wrong edition is refused and the key stays unused', function () use ($req, $ent, $iid) {
        $r = licence_server_activate($req($ent, 'professional', $iid)); eq($r['ok'], false); ok(str_contains($r['error'], 'Enterprise'), $r['error']);
        eq(scalar("SELECT status FROM licence_keys WHERE licence_key = ?", [$ent]), 'new');
    });
    test('cancelled key is refused', function () use ($req, $rev, $iid) { $r = licence_server_activate($req($rev, 'professional', $iid)); eq($r['ok'], false); ok(str_contains($r['error'], 'cancelled'), $r['error']); });
    test('unknown key is refused', function () use ($req, $iid) { eq(licence_server_activate($req(licence_key_new('professional'), 'professional', $iid))['ok'], false); });
    test('new key activates: used by that company, signed token for that copy', function () use ($req, $pro, $iid, &$out) {
        $r = licence_server_activate($req($pro, 'professional', $iid)); eq($r['ok'], true, $r['error'] ?? '');
        $p = licence_verify_token($r['token'], $iid); ok($p !== null, 'token verifies'); eq($p['e'], 'professional'); eq($p['k'], $pro); eq($p['c'], 'Sri Murugan Stores');
        eq(licence_verify_token($r['token'], str_repeat('b', 32)), null, 'not valid for another copy');
        $k = one("SELECT * FROM licence_keys WHERE licence_key = ?", [$pro]); eq($k['status'], 'used'); eq($k['used_company'], 'Sri Murugan Stores'); eq($k['used_install_id'], $iid);
        $out['token'] = $r['token']; $out['key'] = $pro;
    });
    test('same copy may ask again (e.g. retry) and gets a licence', function () use ($req, $pro, $iid) { eq(licence_server_activate($req($pro, 'professional', $iid))['ok'], true); });
    test('used key is refused for another company', function () use ($req, $pro) {
        $r = licence_server_activate($req($pro, 'professional', str_repeat('c', 32), 'Other Shop')); eq($r['ok'], false);
        ok(str_contains($r['error'], 'already used by Sri Murugan Stores'), $r['error']);
        eq(scalar("SELECT last_try_company FROM licence_keys WHERE licence_key = ?", [$pro]), 'Other Shop');
    });
    test('tampered token does not verify', function () use (&$out, $iid) {
        [$b, $s] = explode('.', $out['token']); $p = json_decode(b64url_dec($b), true); $p['e'] = 'enterprise';
        eq(licence_verify_token(b64url_enc(json_encode($p)) . '.' . $s, $iid), null);
    });
    fwrite(STDERR, 'TOKEN=' . json_encode($out) . "\n");
    echo "  server: $pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}

// ================================================================= customer copy
echo "Customer copy\n";
$admin = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION = ['uid' => $admin, 'db' => session_db_key()];
save_setting('company_name', 'Sri Murugan Stores');

test('not the licence server', fn() => eq(licence_is_server(), false));
test('no licence = Demo, clock starts, not locked', function () {
    $s = licence_state(true); eq($s['edition'], 'demo'); eq($s['status'], 'demo'); eq($s['locked'], false); eq($s['left'], DEMO_MINUTES);
    ok(setting('demo_started_at') !== null, 'demo_started_at saved');
});
test('Demo: edition privileges off for the admin too, the rest on', function () {
    foreach (['reports.gst', 'reports.stock', 'reports.sales', 'purchases.scan', 'site.manage', 'reports.export'] as $p) eq(can($p), false, $p);
    foreach (['bills.create', 'quotes.create', 'items.view', 'reports.view', 'settings.users'] as $p) eq(can($p), true, $p);
    eq(edition_has('privileges'), false); eq(edition_has('voice'), false, 'no voice in Demo');
    ok(str_contains(no_access_html('reports.gst'), 'Not in the Demo edition'), 'upgrade card, not "ask the admin"');
});
test('Demo: only 2 bills and 2 quotations, 1 login', function () {
    eq(edition_limit_msg('invoices'), null);
    insert('invoices', ['invoice_no' => 'D/1', 'invoice_date' => today(), 'customer_name' => 'x']);
    eq(edition_limit_msg('invoices'), null);
    insert('invoices', ['invoice_no' => 'D/2', 'invoice_date' => today(), 'customer_name' => 'x']);
    ok(str_contains((string) edition_limit_msg('invoices'), 'only 2 bills'), (string) edition_limit_msg('invoices'));
    insert('quotations', ['quote_no' => 'Q/1', 'quote_date' => today(), 'customer_name' => 'x']);
    insert('quotations', ['quote_no' => 'Q/2', 'quote_date' => today(), 'customer_name' => 'x']);
    ok(edition_limit_msg('quotations') !== null);
    ok(str_contains((string) edition_limit_msg('users'), 'only 1 login'));
});
test('top bar says "Demo version" instead of "Today"', function () {
    require_once __DIR__ . '/../includes/reminder_ticker.php';
    $h = reminder_ticker_html(); ok(str_contains($h, 'Demo version'), 'demo label'); ok(!str_contains($h, '</i> Today'), 'no Today');
});
test('nightly clean-up: only on a copy installed as Demo, once a day, keeps logins & settings', function () {
    eq(demo_wipe_if_due(), 0, 'no demo_wipe flag (existing copy): never cleared');
    save_setting('demo_wipe', '1'); save_setting('demo_wiped_on', today());
    eq(demo_wipe_if_due(), 0, 'already done today');
    save_setting('demo_wiped_on', date('Y-m-d', strtotime('-1 day')));
    ok(demo_wipe_if_due() > 10, 'tables emptied');
    eq((int) scalar("SELECT COUNT(*) FROM invoices"), 0); eq((int) scalar("SELECT COUNT(*) FROM quotations"), 0);
    eq((int) scalar("SELECT COUNT(*) FROM users"), 1, 'login kept'); eq(setting('company_name'), 'Sri Murugan Stores', 'settings kept');
    ok((int) scalar("SELECT COUNT(*) FROM permissions") > 10, 'privilege list kept');
    eq(setting('demo_wiped_on'), today()); eq(demo_wipe_if_due(), 0, 'not twice a day');
    eq(edition_limit_msg('invoices'), null, 'two new bills allowed after the clean-up');
});
test('Demo time over: locked ("Site under construction")', function () {
    save_setting('demo_started_at', date('Y-m-d H:i:s', time() - (DEMO_MINUTES + 1) * 60));
    $s = licence_state(true); eq($s['status'], 'expired'); eq($s['locked'], true); eq($s['left'], 0);
});
test('key typed for the wrong edition is refused before asking the server', function () {
    [$good, $m] = licence_activate('VENT-' . substr(licence_key_new('professional'), 5), 'professional');
    eq($good, false); ok(str_contains($m, 'Enterprise edition'), $m);
    [$good, $m] = licence_activate('hello', 'professional'); eq($good, false); ok(str_contains($m, 'not a valid licence key'), $m);
});
test('a token from someone else (forged with another key) = licence invalid, locked, never cleared', function () {
    $kp = sodium_crypto_sign_keypair(); $body = json_encode(['k' => 'VPRO-X', 'e' => 'enterprise', 'c' => 'x', 'i' => install_id(), 't' => time()]);
    save_setting('licence_token', b64url_enc($body) . '.' . b64url_enc(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($kp))));
    $s = licence_state(true); eq($s['status'], 'invalid'); eq($s['edition'], 'demo'); eq($s['locked'], true);
    eq(demo_wipe_if_due(true), 0, 'a copy with a licence saved is never cleared');
    save_setting('licence_token', '');
});

test('key carries the licence server address; typos are caught', function () {
    $core = licence_key_new('enterprise');
    foreach (['https://billing.vendhan.in/', 'http://203.0.113.7:8080/vendhan/', 'https://shop.example.co.in/apps/billing/'] as $addr) {
        $full = licence_key_full($core, $addr);
        ok(str_starts_with($full, $core . '-'), 'core first: ' . $full);
        $p = licence_key_parse($full); ok($p !== null, 'parses: ' . $full);
        eq($p['core'], $core); eq($p['edition'], 'enterprise'); eq($p['server'], $addr);
        eq(licence_server_url($p), $addr . 'licence_api.php');
        eq(licence_key_parse(strtolower(str_replace('-', ' ', $full)))['server'], $addr, 'typed in lower case with spaces');
        $bad = $full; $i = strlen($bad) - 3; $bad[$i] = $bad[$i] === 'A' ? 'B' : 'A';
        eq(licence_key_parse($bad), null, 'one wrong character is refused: ' . $bad);
    }
    eq(licence_key_parse($core)['server'], null, 'core-only key: no address (falls back to LICENCE_SERVER_URL)');
    eq(licence_key_full($core, null), $core);
    eq(licence_addr_pack('ftp://x.com/'), '', 'only http(s)');
});
test('full key: wrong edition is refused before asking the server', function () {
    $full = licence_key_full(licence_key_new('professional'), 'https://billing.vendhan.in/');
    [$good, $m] = licence_activate($full, 'enterprise'); eq($good, false); ok(str_contains($m, 'Professional edition'), $m);
});

// ---- a real licence from the licence server (child process) makes this copy Professional
$secretFile = (string) @file_get_contents(__DIR__ . '/../config/local.php');
if (!str_contains($secretFile, 'LICENCE_SIGN_SECRET')) {
    echo "  skip licence server tests (this machine is not the licence server)\n";
} else {
    echo "Licence server\n";
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --server ' . escapeshellarg(install_id());
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $so = stream_get_contents($pipes[1]); $se = stream_get_contents($pipes[2]); $code = proc_close($p);
    echo $so;
    if ($code) { $fail++; echo "  FAIL server run\n$se"; }
    preg_match('/^TOKEN=(.*)$/m', $se, $m); $got = json_decode($m[1] ?? 'null', true);
    echo "Customer copy with the licence\n";
    test('licence from the server: Professional, unlocked, its limits', function () use ($got) {
        ok(!empty($got['token']), 'server gave a token');
        save_setting('licence_token', $got['token']); save_setting('licence_key', $got['key']);
        $s = licence_state(true); eq($s['status'], 'active'); eq($s['edition'], 'professional'); eq($s['locked'], false); eq($s['key'], $got['key']);
        eq(can('reports.sales'), true); eq(can('site.manage'), true); eq(can('reports.gst'), false); eq(can('reports.stock'), false);
        eq(edition_limit('invoices'), null); eq(edition_limit('users'), 3); eq(edition_has('privileges'), false); eq(edition_has('voice'), false, 'voice is Premium only');
        eq(demo_wipe_if_due(true), 0, 'licensed copy never cleared');
    });
    test('the same licence copied to another copy (other install id) is invalid', function () {
        save_setting('install_id', str_repeat('d', 32)); $s = licence_state(true); eq($s['status'], 'invalid'); eq($s['locked'], true);
    });
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
