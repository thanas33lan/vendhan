<?php
/** For tests/service_jobs.php and tests/warranty.php ($testDb, $port): a copy of the website on PHP's own server with a throwaway database, a shop with a customer and a supplier, app() and web() to call it. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', $testDb);
$tmp = sys_get_temp_dir() . '/vendhan_svc_' . $port . '_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills'); define('BILL_STORAGE_DIR', $tmp . '/pbills'); define('MAIL_LOG_FILE', $tmp . '/mail'); define('CLEAN_URLS', false);
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS ' . $testDb);
$root->exec("CREATE DATABASE $testDb CHARACTER SET utf8mb4");
$root->exec("USE $testDb");
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/party_labels.php';
require_once __DIR__ . '/../includes/wa_messages.php';
require_once __DIR__ . '/../includes/find.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', '$testDb'); define('CLEAN_URLS', false); define('ANTHROPIC_API_KEY', ''); define('MAIL_LOG_FILE', " . var_export("$tmp/mail", true)
    . "); define('INVOICE_PDF_DIR', " . var_export("$tmp/bills", true) . "); define('BILL_STORAGE_DIR', " . var_export("$tmp/pbills", true) . ');');
mkdir("$tmp/site"); mkdir("$tmp/pbills"); mkdir("$tmp/sess", 0700);
foreach (['admin', 'includes', 'config', 'lang', 'assets/js', 'assets/css', 'assets/img', 'assets/site'] as $d) {
    $from = dirname(__DIR__) . "/$d"; @mkdir("$tmp/site/$d", 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $to = "$tmp/site/$d" . substr((string) $f, strlen($from));
        if ($f->isDir()) @mkdir($to); elseif ($f->isReadable()) copy((string) $f, $to);
    }
}
foreach (['index.php', 'track-service.php', 'service-request.php', 'track-warranty.php', 'warranty-request.php', 'captcha.php'] as $f) copy(dirname(__DIR__) . "/$f", "$tmp/site/$f");
foreach (['vendor', 'assets/hope-ui', 'assets/vendor', 'mobile'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$tmp/site/$l");
$lic = file_get_contents("$tmp/site/includes/licence.php");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
$srv = proc_open([PHP_BINARY, '-d', "session.save_path=$tmp/sess", '-d', "auto_prepend_file=$tmp/pre.php", '-d', 'upload_max_filesize=6M', '-d', 'post_max_size=12M', '-S', "127.0.0.1:$port", '-t', "$tmp/site"],
    [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp, $testDb) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS ' . $testDb);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$sid = insert('users', ['name' => 'Staff', 'username' => 'staff1', 'password_hash' => 'x', 'role' => 'staff', 'party_scope' => 1]);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
insert('mobile_tokens', ['user_id' => $uid, 'token_hash' => hash('sha256', 'tok')]);
insert('mobile_tokens', ['user_id' => $sid, 'token_hash' => hash('sha256', 'stok')]);
foreach (['company_name' => 'Happy Mobiles', 'company_phone' => '9876500000', 'company_email' => 'shop@example.com', 'company_address' => "12 Main Road\nMadurai", 'company_state_code' => '33'] as $k => $v) save_setting($k, $v);
$cust = insert('customers', ['name' => 'Ravi Kumar', 'phone' => '98765 43210', 'opening_balance' => 1500]);
$sup = insert('suppliers', ['name' => 'Cell Agency', 'phone' => '9000000001', 'opening_balance' => 700]);
insert('items', ['name' => 'CHARGER', 'part_number' => 'C1', 'unit' => 'pcs', 'stock_qty' => 5, 'sale_price' => 100, 'gst_rate' => 18]);
$imei = fn(bool $on) => save_setting('serials_imei', $on ? '1' : '0');

function app(string $a, array $body = [], string $tok = 'tok'): array
{
    global $port;
    $r = file_get_contents("http://127.0.0.1:$port/admin/api/mobile.php?a=$a", false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-Auth-Token: $tok\r\n", 'content' => json_encode($body)]]));
    return json_decode((string) $r, true) ?? ['ok' => false, 'error' => 'NOT JSON: ' . substr((string) $r, 0, 400)];
}
$cookie = 'VBS' . substr(md5("$tmp/site"), 0, 10);
$login = fn(string $s, int $u) => file_put_contents("$tmp/sess/sess_$s", 'uid|' . serialize($u) . 'db|' . serialize(session_db_key()) . 'csrf|' . serialize('tk'));
$login('owner', $uid);
/** [status, body, last address]. $as '' = a visitor. */
function web(string $path, ?array $post = null, string $as = '', array $head = []): array
{
    global $port, $cookie;
    $c = curl_init(str_starts_with($path, 'http') ? $path : "http://127.0.0.1:$port/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => $head] + ($as !== '' ? [CURLOPT_COOKIE => "$cookie=$as"] : []));
    if ($post !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $post + ['_csrf' => 'tk']);
    $r = (string) curl_exec($c);
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $r, curl_getinfo($c, CURLINFO_EFFECTIVE_URL)];
}
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    $c = &settings_cache(); $c = array_column(all("SELECT k, v FROM settings"), 'v', 'k');
    try { $fn(); echo "  ok   $name\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $name\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception("$m: expected " . var_export($b, true) . ', got ' . var_export($a, true)); }
function yes($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
$good = function (array $r): array { if (empty($r['ok'])) throw new Exception('API: ' . ($r['error'] ?? '?')); return $r; };
$mails = function (): array { $t = (string) @file_get_contents(MAIL_LOG_FILE); @unlink(MAIL_LOG_FILE); return array_values(array_filter(array_map('trim', explode("\n----\n", $t)))); };
/** A captcha the test server accepts: [token, answer]. */
$captcha = function () use ($tmp): array {
    $key = hash('sha256', 'billora-captcha|' . DB_PASS . '|' . DB_NAME . '|' . DB_USER . '|' . "$tmp/site", true);
    $p = bin2hex(random_bytes(12)) . '.' . (time() + 200);
    return ['captcha_token' => $p . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', "$p|ABCDE", $key, true)), '+/', '-_'), '='), 'captcha' => 'abcde'];
};
$pic = function (string $f, int $w = 300) use ($tmp): string { $im = imagecreatetruecolor($w, $w); imagefill($im, 0, 0, imagecolorallocate($im, 200, 90, 30)); imagejpeg($im, "$tmp/$f"); return "$tmp/$f"; };
$mp4 = function (string $f, int $size = 5000) use ($tmp): string { file_put_contents("$tmp/$f", "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat('v', $size)); return "$tmp/$f"; };
/** The customer's own link of a job, as this server signs it. */
function track_link(int $id): string { return strstr((string) app('svc_get', ['id' => $id])['job']['link'], 'track-'); }
