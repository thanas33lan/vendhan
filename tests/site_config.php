<?php
/** Tests for Settings → Configure (includes/site_config.php): files in a temp folder only, no database.  php tests/site_config.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/vendhan_cfg_' . getmypid();
mkdir("$tmp/store", 0700, true);
define('CONFIGURE_DIR', "$tmp/store");
define('LICENCE_SIGN_SECRET', base64_encode(str_repeat('k', 64)));
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
require __DIR__ . '/../includes/site_config.php';
$pass = $fail = 0;
function test(string $n, callable $f): void { global $pass, $fail; try { $f(); echo "  ok   $n\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $n\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; } }
function eq($a, $b): void { if ($a !== $b) throw new Exception('expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function throws(callable $f, string $part): void { try { $f(); } catch (Throwable $e) { if (!str_contains($e->getMessage(), $part)) throw new Exception('other message: ' . $e->getMessage()); return; } throw new Exception("no error: $part"); }
$vals = fn(string $s) => array_map(fn($h) => $h[0]['value'], cfg_parse($s));
/** What PHP itself makes of the file. */
$run = function (string $s, string $k) use ($tmp) { file_put_contents("$tmp/r.php", $s . (str_ends_with(trim($s), '?>') ? '<?php ' : '') . "\necho json_encode($k);"); return json_decode((string) shell_exec(PHP_BINARY . ' ' . escapeshellarg("$tmp/r.php")), true); };

$src = <<<'P'
<?php
// defined('MAIL_FROM') || define('MAIL_FROM', 'old@example.com');
defined('DB_NAME') || define('DB_NAME', 'shop');   // keep "defined() ||"; tests
defined('DB_PASS') || define('DB_PASS', 'it\'s \\ $x; ) //');
define("ANTHROPIC_API_KEY", "abc"); defined('TRIAL_DAYS') || define('TRIAL_DAYS', 14);
if (PHP_SAPI === 'cli') { define('CLI_ONLY', 'x'); }
define('FIREBASE_SA_FILE', __DIR__ . '/a.json');
defined('MULTI_COMPANY') || define('MULTI_COMPANY', true);
P;

test('reads every style of line; comments are not keys', function () use ($src, $vals) {
    $v = $vals($src);
    eq(array_keys($v), ['DB_NAME', 'DB_PASS', 'ANTHROPIC_API_KEY', 'TRIAL_DAYS', 'CLI_ONLY', 'FIREBASE_SA_FILE', 'MULTI_COMPANY']);
    eq($v['DB_PASS'], 'it\'s \\ $x; ) //'); eq($v['TRIAL_DAYS'], 14); eq($v['MULTI_COMPANY'], true); eq($v['CLI_ONLY'], null); eq($v['FIREBASE_SA_FILE'], null);
});
test('change, add and remove keep everything else', function () use ($src, $run) {
    $evil = "a'b\\'); system('x'); // \"\$z ?> <?php \\";
    $n = cfg_change($src, ['DB_PASS' => $evil, 'MAIL_SMTP_PORT' => 465, 'ANTHROPIC_API_KEY' => 'new'], ['TRIAL_DAYS']);
    eq($run($n, "[DB_PASS, MAIL_SMTP_PORT, ANTHROPIC_API_KEY, DB_NAME, defined('TRIAL_DAYS'), CLI_ONLY, defined('MAIL_FROM')]"), [$evil, 465, 'new', 'shop', false, 'x', false]);
    eq(str_contains($n, '// keep "defined() ||"; tests'), true);
});
test('a file that ends with a closing tag', function () use ($run) {
    eq($run(cfg_change("<?php\ndefine('A_B', 1);\n?>\n", ['C_D' => 'x'], []), '[A_B, C_D]'), [1, 'x']);
});
test('clearing the pages path, bill PDFs folder or sign-out hours removes the key (back to the built-in choice)', function () {
    eq(cfg_cleared(['VENDHAN_BASE_URL' => ' ', 'INVOICE_PDF_DIR' => '', 'SESSION_IDLE_HOURS' => '', 'SUPPORT_SERVER_URL' => '', 'MAIL_FROM' => 'a@b.in'], ['X_Y']),
        [['SUPPORT_SERVER_URL' => '', 'MAIL_FROM' => 'a@b.in'], ['X_Y', 'VENDHAN_BASE_URL', 'INVOICE_PDF_DIR', 'SESSION_IDLE_HOURS']]);
});
test('removing a key written twice removes both', function () use ($vals) { eq($vals(cfg_change("<?php\ndefine('A_B', 1);\ndefined('A_B') || define('A_B', 2);\ndefine('C_D', 3);", [], ['A_B'])), ['C_D' => 3]); });
test('lines written by hand are refused', function () use ($src) {
    throws(fn() => cfg_change($src, ['FIREBASE_SA_FILE' => '/x'], []), 'by hand');
    throws(fn() => cfg_change($src, [], ['CLI_ONLY']), 'by hand');
});
test('values are checked', function () {
    eq(cfg_clean('MAIL_SMTP_PORT', ' 465 '), 465); eq(cfg_clean('MAIL_SMTP_PASS', ' a b '), ' a b '); eq(cfg_clean('VOICE_USE_AI', '0'), false); eq(cfg_clean('MAIL_SMTP_USER', 'emailapikey'), 'emailapikey');
    throws(fn() => cfg_clean('MAIL_FROM', 'x'), 'email'); throws(fn() => cfg_clean('MAIL_SMTP_HOST', 'ssl://x'), 'server name');
    throws(fn() => cfg_clean('LICENCE_SERVER_URL', 'javascript:1'), 'https'); throws(fn() => cfg_clean('MAIL_FROM_NAME', "a\nb"), 'characters');
    throws(fn() => cfg_clean('LICENCE_SIGN_SECRET', 'x'), 'cannot be changed'); throws(fn() => cfg_clean('BACKUP_DIR', 'x/y'), 'starting with /');
});
test('the browser never gets a secret', function () use ($tmp, $src) {
    file_put_contents("$tmp/local.php", $src . "\ndefine('LICENCE_SIGN_SECRET', 'sig');\ndefine('MY_TOKEN', 'tok');\ndefine('ODD_ONE', 'plain');");
    $v = cfg_view("$tmp/local.php");
    foreach (['DB_PASS', 'ANTHROPIC_API_KEY', 'LICENCE_SIGN_SECRET', 'MY_TOKEN'] as $k) eq([$v[$k]['value'], $v[$k]['filled']], [null, true]);
    eq($v['ODD_ONE']['value'], 'plain'); eq($v['DB_NAME']['value'], 'shop');
});
test('SSH / FTP details: encrypted, an empty password keeps the saved one', function () {
    $id = cfg_server_add('Example.com');
    cfg_access_save([$id], 'ssh', ['host' => '10.0.0.1', 'port' => '', 'user' => 'me', 'folder' => '/x', 'pass' => 'hunter2secret']);
    eq(str_contains((string) file_get_contents(CONFIGURE_DIR . '/servers.enc'), 'hunter2secret'), false);
    cfg_access_save([$id], 'ssh', ['host' => '10.0.0.2', 'port' => '65002', 'user' => 'me', 'folder' => '/x', 'pass' => '']);
    $a = cfg_servers()[$id]['ssh']; eq([$a['host'], $a['port'], $a['pass']], ['10.0.0.2', 65002, 'hunter2secret']);
    throws(fn() => cfg_access_save([$id], 'ssh', ['host' => '-oProxyCommand=x', 'user' => 'me']), 'host');
    throws(fn() => cfg_access_save(['nope'], 'ftp', ['host' => 'a', 'user' => 'me']), 'Choose');
    throws(fn() => cfg_server_add('example.com'), 'already');
    eq(str_contains((string) file_get_contents(CONFIGURE_DIR . '/changes.log'), 'hunter2secret'), false);
    cfg_server_remove($id); eq(cfg_servers(), []);
});
test('every real example line in local.sample.php can be edited', function () {
    $s = preg_replace('~^// (defined\()~m', '$1', (string) file_get_contents(APP_ROOT . '/config/local.sample.php'));
    foreach (cfg_parse($s) as $k => [$h]) if (!$h['plain']) throw new Exception("$k cannot be read");
});
shell_exec('rm -rf ' . escapeshellarg($tmp));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
