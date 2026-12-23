<?php
/**
 * Tests for app 1.39: world languages (includes/lang_world.php, lang.php, pdf / message texts) and logins limited to their
 * own products (V060, includes/party_scope.php). Throwaway database `vendhan_test_sl` and a temp folder for language
 * packs, both removed at the end. Makes no AI or network calls (the packs are written by the test).
 *
 *   php tests/settings_lang.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_sl');
define('ANTHROPIC_API_KEY', '');
define('LICENCE_SIGN_SECRET', '');
$packs = sys_get_temp_dir() . '/vendhan_test_packs_' . getmypid();
define('LANG_PACK_DIR', $packs);
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_sl');
$root->exec('CREATE DATABASE vendhan_test_sl CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_sl');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/customer_ledger.php';
require_once __DIR__ . '/../includes/stock_ops.php';
require_once __DIR__ . '/../includes/wa_messages.php';
require_once __DIR__ . '/../includes/invoice_pdf.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function login_as(int $uid): void { $_SESSION['uid'] = $uid; $_SESSION['db'] = session_db_key(); current_user(true); party_ids_reset(); }

$owner = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$staff = insert('users', ['name' => 'Ravi', 'username' => 'ravi', 'password_hash' => 'x', 'role' => 'staff']);

// ---------------------------------------------------------------- languages
test('a new shop starts with English only; an older shop that never chose keeps English + Tamil', function () {
    eq(array_keys(langs_menu()), ['en'], 'config/schema.sql seeds langs_on = []');
    q("DELETE FROM settings WHERE k = 'langs_on'"); $c = &settings_cache(); unset($c['langs_on']); $GLOBALS['__langs_on'] = [];
    eq(array_keys(langs_menu()), ['en', 'ta']);
    eq(bill_lang_setting(), 'en');
});

test('no language switch on the pages: the shop\'s default counts, not a choice an older visit left in the browser', function () {
    foreach (['index.php', 'admin/login.php', 'admin/forgot.php', 'admin/profile.php', 'includes/header.php'] as $f) ok(!str_contains(file_get_contents(dirname(__DIR__) . "/$f"), 'lang_switch'), $f);
    $run = fn(string $def) => trim((string) shell_exec('cd ' . escapeshellarg(dirname(__DIR__)) . ' && ' . PHP_BINARY . ' -r ' . escapeshellarg('define("DB_NAME", ' . var_export(DB_NAME, true) . '); $_COOKIE["vlang"] = "ta"; require "includes/functions.php"; save_setting("default_lang", "' . $def . '"); echo lang();') . ' 2>&1'));
    eq($run('ta'), 'ta'); eq($run('en'), 'en', 'an old Tamil choice does not stay');
});

test('main languages: buttons for up to two, the rest in a list; none chosen = only the list', function () {
    langs_on_save(['ta', 'hi', 'te']);
    eq(langs_main(), [], 'none chosen');
    langs_main_save(['ta', 'en', 'hi', 'xx']);
    eq(langs_main(), ['ta', 'en'], 'two at most, only the shop\'s languages');
    $p = lang_pick_split();
    eq(array_keys($p['main']), ['ta', 'en']); eq(array_keys($p['more']), ['hi', 'te']);
    $links = wa_lang_links_html(fn($l) => 'https://wa.me/1?text=' . $l);
    eq(substr_count($links, 'class="wa"'), 2); ok(str_contains($links, 'text=hi') && str_contains($links, '<select class="wa-more"'), $links);
    ok(str_contains(send_lang_js(), '"main":["ta","en"]'), 'the Send box gets them');
    $app = send_lang_info(true);
    eq($app['main'], ['ta', 'en'], 'the app gets them too');
    eq($app['langs'][2], ['code' => 'hi', 'name' => 'हिन्दी', 'en' => 'Hindi'], 'with English names to search');
    eq(lang_session_info()['main'], ['ta', 'en']);
    langs_on_save(['hi', 'te']);
    eq(langs_main(), ['en'], 'a removed language drops out of the main ones');
    save_setting('langs_main', '[]');
});

test('the shop picks its languages; defaults outside them fall back to English', function () {
    save_setting('bill_lang', 'ta'); save_setting('default_lang', 'ta');
    langs_on_save(['hi', 'xx', 'en', 'hi']);   // unknown and duplicates dropped, English is always there
    eq(json_decode((string) setting('langs_on'), true), ['hi']);
    eq(array_keys(langs_menu_fresh()), ['en', 'hi']);
    eq((string) setting('bill_lang'), 'en', 'Tamil bills were switched off with Tamil');
    eq((string) setting('default_lang'), 'en');
});

test('pack words: missing list, status, dictionary with the shop\'s own words on top', function () {
    $src = lang_source_phrases();
    ok(in_array('Quick Bill', $src, true), 'screen texts (ta.txt) are in the list');
    ok(in_array('Rupees {words} Only', $src, true), 'customer texts are in the list');
    ok(count($src) > 2500, 'app texts (lang/app.txt) are in the list too: ' . count($src));
    eq(lang_pack_status('hi')['done'], 0);
    ok(lang_pack_save('hi', ['Quick Bill' => 'त्वरित बिल', 'Bill {no} saved.' => 'बिल {no} सहेजा गया।', 'Rupees {words} Only' => 'रुपये {words} मात्र',
        'Customer' => 'ग्राहक', 'Dear {name},' => 'प्रिय {name},', 'Thank you!' => 'धन्यवाद!', 'Received: {amount} ({mode})' => 'प्राप्त: {amount} ({mode})', 'Cash' => 'नकद']));
    lang_pack_static_reset('hi');
    eq(lang_lookup_in('hi', 'Quick Bill'), 'त्वरित बिल');
    eq(lang_lookup_in('hi', 'Bill VEN/12 saved.'), 'बिल VEN/12 सहेजा गया।', 'patterns keep the values');
    save_setting(lang_custom_key('hi'), json_encode(['Quick Bill' => 'झटपट बिल']));
    eq(lang_dict('hi', )['d']['Quick Bill'] ?? null, 'त्वरित बिल', 'dictionary is kept for the request');
    eq(lang_custom('hi')['Quick Bill'], 'झटपट बिल');
});

test('Tamil keeps lang/ta.txt first and its own setting name', function () {
    eq(lang_custom_key('ta'), 'lang_custom_ta');
    eq(lang_custom_key('zh-TW'), 'lang_custom_zh_TW');
    ok(lang_lookup_in('ta', 'Quick Bill') !== null, 'Tamil words from ta.txt');
});

test('customer messages in Hindi: due reminder, bill message, payment receipt', function () {
    langs_on_save(['hi', 'ta']);
    eq(send_lang('hi'), 'hi'); eq(send_lang('fr'), send_lang_default(), 'a language the shop does not use');
    $m = due_message('Ravi', 1500, 'hi');
    ok(str_contains($m, 'Ravi') && str_contains($m, '1,500'), $m);
    save_setting('due_msg_hi', 'नमस्ते {name}, बकाया {amount}');
    eq(due_message('Ravi', 1500, 'hi'), 'नमस्ते Ravi, बकाया 1,500');
    $inv = one("SELECT * FROM invoices WHERE id = ?", [insert('invoices', ['invoice_no' => 'VEN/1', 'invoice_date' => '2026-12-08', 'customer_name' => '', 'total' => 500])]);
    ok(str_contains(bill_wa_text($inv, 'hi'), 'VEN/1') && str_contains(bill_wa_text($inv, 'ta'), 'VEN/1'), 'placeholders filled');
    $sl = ['customer' => 'Ravi', 'no' => 'R-1', 'date' => '2026-12-08', 'time' => '', 'before' => 600, 'amount' => 500, 'mode' => 'Cash', 'refund' => false, 'bill_no' => '', 'balance' => 100];
    $t = customer_payment_slip_text($sl, 'Shop', 'hi');
    ok(str_contains($t, 'प्रिय Ravi,') && str_contains($t, 'प्राप्त: Rs. 500 (नकद)') && str_contains($t, 'धन्यवाद!'), $t);
    ok(str_contains(customer_payment_slip_text($sl, 'Shop', 'en'), 'Dear Ravi,'), 'English as before');
});

test('amount in words in the bill language', function () {
    $GLOBALS['BILL_LANG_FORCE'] = 'hi';
    $w = amount_words_rupees(1250);
    ok(str_starts_with($w, 'रुपये ') && str_ends_with($w, ' मात्र'), $w);
    $GLOBALS['BILL_LANG_FORCE'] = 'en';
    eq(amount_words_rupees(10), 'Rupees Ten Only');
    unset($GLOBALS['BILL_LANG_FORCE']);
    ok(pdf_needs_picture('नमस्ते') && pdf_needs_picture('தமிழ்') && pdf_needs_picture('مرحبا'), 'Indic / Tamil / Arabic drawn as pictures');
    ok(!pdf_needs_picture('Grüße Ελλάδα Привет 123'), 'Latin, Greek, Cyrillic as text');
});

test('bill language picked for one send must be one of the shop\'s', function () {
    ok(bill_lang_force('hi') === (bill_lang_setting() !== 'hi')); eq(bill_lang(), 'hi');
    bill_lang_force('de'); eq(bill_lang(), bill_lang_setting(), 'German is not used by the shop');
    bill_lang_force(null);
});

// ---------------------------------------------------------------- products of a limited login (V060)
$i1 = create_item(['name' => 'BATTERY A', 'unit' => 'NOS', 'gst_rate' => 18, 'sale_price' => 100, 'active' => 1]);
$i2 = create_item(['name' => 'BATTERY B', 'unit' => 'NOS', 'gst_rate' => 18, 'sale_price' => 100, 'active' => 1]);
$items = fn() => array_map('intval', array_column(all("SELECT id FROM items WHERE " . item_sql('id') . " ORDER BY id"), 'id'));

test('not limited: every product', function () use ($staff, $items, $i1, $i2) {
    login_as($staff);
    ok(!item_scoped()); eq($items(), [$i1, $i2]); ok(item_allowed($i2));
});

test('limited to own products: only mapped ones, new ones become theirs', function () use ($staff, $owner, $items, $i1, $i2) {
    item_scope_set($staff, true, [$i1]);
    login_as($staff);
    ok(item_scoped()); eq($items(), [$i1]); ok(!item_allowed($i2));
    $i3 = create_item(['name' => 'OWN ONE', 'unit' => 'NOS', 'gst_rate' => 18, 'sale_price' => 10, 'active' => 1]);
    party_ids_reset();
    eq($items(), [$i1, $i3], 'a product they add is theirs');
    login_as($owner);
    ok(!item_scoped(), 'the owner is never limited'); eq(count($items()), 3);
    item_scope_set($staff, false);
    login_as($staff); ok(!item_scoped(), 'switched off again');
});

test('limited with no products mapped sees none', function () use ($staff, $items) {
    item_scope_set($staff, true, []);
    login_as($staff); eq($items(), []); eq(item_sql('id'), '0=1');
    item_scope_set($staff, false);
});

// ---------------------------------------------------------------- clean up (no shop data left on this machine)
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_sl');
foreach (glob($packs . '/*') ?: [] as $f) @unlink($f);
@rmdir($packs);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
