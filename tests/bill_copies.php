<?php
/**
 * A GST bill keeps its GST (TAX INVOICE) in every copy admin/invoices/pdf.php makes: QR switch off, another language.
 * Runs the website on PHP's own server against a throwaway database (dropped at the end). Needs pdftotext (poppler).
 *
 *   php tests/bill_copies.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_bc');
$tmp = sys_get_temp_dir() . '/vendhan_bc_' . getmypid();
mkdir($tmp, 0700);
define('INVOICE_PDF_DIR', $tmp . '/bills');
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_bc');
$root->exec('CREATE DATABASE vendhan_test_bc CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_bc');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

file_put_contents("$tmp/pre.php", "<?php define('DB_NAME', 'vendhan_test_bc'); define('INVOICE_PDF_DIR', " . var_export($tmp . '/bills', true) . "); define('ANTHROPIC_API_KEY', '');");
// a copy of the code with every edition feature on: the Demo edition allows only 2 bills (everything else as it is)
mkdir("$tmp/site");
foreach (['admin', 'includes', 'config', 'lang', 'assets/js', 'assets/css', 'assets/img'] as $d) {
    $from = dirname(__DIR__) . "/$d";
    @mkdir("$tmp/site/$d", 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $to = "$tmp/site/$d" . substr((string) $f, strlen($from));
        if ($f->isDir()) mkdir($to); elseif ($f->isReadable()) copy((string) $f, $to);
    }
}
foreach (['vendor', 'assets/hope-ui', 'assets/vendor', 'assets/site', 'mobile'] as $l) if (file_exists(dirname(__DIR__) . "/$l")) symlink(dirname(__DIR__) . "/$l", "$tmp/site/$l");
$lic = file_get_contents("$tmp/site/includes/licence.php");
file_put_contents("$tmp/site/includes/licence.php", str_replace("function edition(): string { return licence_state()['edition']; }", "function edition(): string { return 'premium'; }", $lic, $n));
if ($n !== 1) exit("edition() was not found in includes/licence.php\n");
// the temporary copy signs in without the picture captcha
$cap = preg_replace('/^(function captcha_check\([^)]*\)[^{]*\{)/m', '$1 return true;', file_get_contents("$tmp/site/includes/captcha.php"), 1, $n);
if ($n !== 1) exit("captcha_check() was not found in includes/captcha.php\n");
file_put_contents("$tmp/site/includes/captcha.php", $cap);
$port = 8973;
$srv = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", '-S', "127.0.0.1:$port", '-t', "$tmp/site"], [['pipe', 'r'], ['file', "$tmp/log", 'w'], ['file', "$tmp/log", 'a']], $pipes);
register_shutdown_function(function () use (&$srv, $root, $tmp) {
    if ($srv) proc_terminate($srv);
    $root->exec('DROP DATABASE IF EXISTS vendhan_test_bc');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() && !$f->isLink() ? rmdir($f) : unlink($f);
    rmdir($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

$uid = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash('pass1234', PASSWORD_DEFAULT), 'role' => 'admin']);
$_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key();
$cust = insert('customers', ['name' => 'PITCHAI', 'gstin' => '33ABCDE1234F1Z5', 'state_code' => '33']);
foreach (['gst' => 'VEN2026-27/48', 'non_gst' => 'VEN/C/26-27/0029'] as $type => $no) {
    $g = $type === 'gst' ? 9 : 0;
    $bill[$type] = insert('invoices', ['invoice_no' => $no, 'invoice_type' => $type, 'customer_id' => $cust, 'customer_name' => 'PITCHAI', 'invoice_date' => '2026-12-11',
        'subtotal' => 100, 'taxable_value' => 100, 'cgst' => $g, 'sgst' => $g, 'total' => 100 + 2 * $g]);
    insert('invoice_items', ['invoice_id' => $bill[$type], 'description' => 'BRAKE PAD', 'qty' => 1, 'rate' => 100, 'gst_rate' => 2 * $g, 'taxable_amount' => 100, 'cgst' => $g, 'sgst' => $g, 'amount' => 100 + 2 * $g]);
}

$jar = [];
/** A page of the website as the signed-in owner. $post = form fields. */
function web(string $path, ?array $post = null): string
{
    global $port, $jar;
    $r = file_get_contents("http://127.0.0.1:$port/$path", false, stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nCookie: " . implode('; ', array_map(fn($k) => "$k={$jar[$k]}", array_keys($jar))) . "\r\n", 'content' => http_build_query($post ?? [])]]));
    foreach ($http_response_header as $h) if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $h, $m)) $jar[$m[1]] = $m[2];
    return (string) $r;
}
function csrf(string $html): string { return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) ? $m[1] : ''; }
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; } catch (Throwable $e) { echo "  FAIL $name\n       " . $e->getMessage() . ' @' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception("$m: expected " . substr(var_export($b, true), 0, 300) . ', got ' . substr(var_export($a, true), 0, 300)); }
/** Text of a bill's PDF (poppler's pdftotext). */
function pdf_text(string $q): string
{
    global $tmp;
    file_put_contents("$tmp/t.pdf", web("admin/invoices/pdf.php?$q"));
    return (string) shell_exec('pdftotext -layout ' . escapeshellarg("$tmp/t.pdf") . ' - 2>/dev/null');
}
function title(string $text): string { return preg_match('/(TAX)\s+(INVOICE)|(CASH)\s+(BILL)/i', $text, $m) ? strtoupper(preg_replace('/\s+/', ' ', $m[0])) : 'no title: ' . substr($text, 0, 200); }

web('admin/login.php', ['_csrf' => csrf(web('admin/login.php')), 'username' => 'owner', 'password' => 'pass1234']);

save_setting('langs_on', '["ta"]');   // the shop offers Tamil too
// the QR switch off, and Send in another language than the shop's, are the same bill — only nogst=1 leaves the GST out
foreach (['' => 'A4', '&fmt=receipt' => 'receipt'] as $fmt => $name) {
    foreach (['' => 'as saved', '&noqr=1' => 'QR off', '&lang=en' => 'English copy', '&lang=en&noqr=1' => 'English, QR off'] as $x => $how) {
        test("GST bill, $name, $how: TAX INVOICE", function () use ($bill, $fmt, $x) {
            save_setting('bill_lang', $x !== '' && str_contains($x, 'lang') ? 'ta' : 'en');
            eq(title(pdf_text("id={$bill['gst']}$fmt$x")), 'TAX INVOICE');
        });
    }
    test("GST bill, $name, Without GST: CASH BILL", fn() => eq(title(pdf_text("id={$bill['gst']}$fmt&nogst=1&lang=en")), 'CASH BILL'));
    test("cash bill, $name, QR off: CASH BILL", fn() => eq(title(pdf_text("id={$bill['non_gst']}$fmt&noqr=1&lang=en")), 'CASH BILL'));
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
