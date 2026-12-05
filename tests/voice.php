<?php
/**
 * Tests for the voice assistant's reader and practice (includes/voice.php): supplier balance, "not found" flags,
 * practice examples that read back to the same product / customer / supplier. No AI calls.
 * Throwaway database `vendhan_test_voice`, re-created each run and dropped at the end.   php tests/voice.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_voice');
define('VOICE_USE_AI', false);
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_voice');
$root->exec('CREATE DATABASE vendhan_test_voice CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_voice');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
register_shutdown_function(fn() => $root->exec('DROP DATABASE IF EXISTS vendhan_test_voice'));   // leave nothing behind
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/voice.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }
$ask = fn(string $t, string $lang = 'en-IN') => voice_resolve(voice_parse_local($t, $lang), $lang === 'ta-IN');

$items = [];
foreach (['Amaron 35Ah Battery', 'Exide Mileage 45Ah Battery', 'Castrol Engine Oil 1L', 'Bosch Spark Plug', 'Brake Shoe Splendor', 'Clutch Cable Pulsar'] as $n)
    $items[$n] = insert('items', ['part_number' => 'P' . (count($items) + 1), 'name' => $n, 'sale_price' => 1000, 'gst_rate' => 18, 'stock_qty' => 5, 'unit' => 'pcs']);
$ravi = insert('customers', ['name' => 'Ravi Motors', 'opening_balance' => 1500]);
insert('customers', ['name' => 'Kumar Auto Works', 'opening_balance' => 0]);
insert('customers', ['name' => 'Selvam Garage', 'opening_balance' => 0]);
$sri = insert('suppliers', ['name' => 'Sri Murugan Traders', 'opening_balance' => 2500]);
insert('suppliers', ['name' => 'Lakshmi Agencies', 'opening_balance' => 0]);

test('supplier balance: "supplier sri murugan balance"', function () use ($ask, $sri) {
    $r = $ask('supplier sri murugan balance');
    eq($r['do'], 'answer'); eq($r['supplier_id'] ?? null, $sri); ok(str_contains($r['say'], 'we owe ₹2,500.00'), $r['say']);
});
test('supplier balance: "how much do we owe lakshmi agencies"', function () use ($ask) {
    $r = $ask('how much do we owe lakshmi agencies'); ok(!empty($r['supplier_id']), json_encode($r)); ok(str_contains($r['say'], 'nothing due'), $r['say']);
});
test('supplier balance in Tamil', function () use ($ask, $sri) { eq($ask('சப்ளையர் Sri Murugan பாக்கி', 'ta-IN')['supplier_id'] ?? null, $sri); });
test('a name that is only a supplier: "<name> balance" finds the supplier', function () use ($ask, $sri) { eq($ask('sri murugan traders balance')['supplier_id'] ?? null, $sri); });
test('customer balance still works', function () use ($ask, $ravi) { $r = $ask('ravi balance'); eq($r['customer_id'] ?? null, $ravi); ok(empty($r['miss'])); });
test('not found / not understood are marked miss', function () use ($ask) {
    ok(!empty($ask('zzqx balance')['miss']), 'customer');
    ok(!empty($ask('supplier zzqx balance')['miss']), 'supplier');
    ok(!empty($ask('qqqq stock')['miss']), 'item');
    $g = $ask('xyzzy plugh'); ok(!empty($g['miss']), 'gibberish ' . json_encode($g));
});
test('practice examples read back to the same row', function () {
    for ($round = 0; $round < 3; $round++) {
        $ex = voice_practice_examples(4);
        eq(count($ex['items']), 4, 'items'); eq(count($ex['customers']), 3, 'customers'); eq(count($ex['suppliers']), 2, 'suppliers');
        foreach ($ex['items'] as $e) eq((int) voice_find_item($e['say'])['id'], $e['id'], 'item ' . $e['say']);
        foreach ($ex['customers'] as $e) eq((int) voice_find_customer($e['say'])['id'], $e['id'], 'customer ' . $e['say']);
        foreach ($ex['suppliers'] as $e) eq((int) voice_find_supplier($e['say'])['id'], $e['id'], 'supplier ' . $e['say']);
        foreach (['items', 'customers', 'suppliers'] as $k) foreach ($ex[$k] as $e) ok(mb_strlen($e['say']) <= mb_strlen($e['name']));
    }
});
test('practice sentences (English) do what the lesson expects', function () use ($ask, $ravi) {
    foreach (voice_practice_examples(4)['items'] as $e) {
        $r = $ask("2 {$e['say']}"); eq($r['do'], 'bill'); eq((int) $r['lines'][0]['item']['id'], $e['id'], "2 {$e['say']}"); eq($r['lines'][0]['qty'], 2);
        $r = $ask("3 {$e['say']} for ravi cash"); eq((int) $r['lines'][0]['item']['id'], $e['id']); eq((int) $r['customer']['id'], $ravi); eq($r['payment'], 'Cash');
        eq((int) ($ask("{$e['say']} stock")['item']['id'] ?? 0), $e['id'], "{$e['say']} stock");
        eq((int) ($ask("{$e['say']} price")['item']['id'] ?? 0), $e['id'], "{$e['say']} price");
    }
    $r = $ask('1 amaron and 2 castrol'); eq(count($r['lines']), 2);
    foreach (['open stock' => 'items', 'open purchases' => 'purchases', 'open customers' => 'customers', 'open expenses' => 'expenses', 'open bills' => 'invoices', 'open reminders' => 'reminders'] as $t => $p)
        eq(voice_parse_local($t)['page'], $p, $t);
    ok(str_contains($ask("today's sales")['say'], "Today's sales"));
});
test('practice sentences (Tamil) do what the lesson expects', function () use ($ask, $ravi) {
    $r = $ask('ravi க்கு 3 amaron கேஷ்', 'ta-IN'); eq((int) $r['customer']['id'], $ravi); eq($r['payment'], 'Cash'); eq($r['lines'][0]['qty'], 3);
    foreach (['ஸ்டாக் திற' => 'items', 'கொள்முதல் திற' => 'purchases', 'வாடிக்கையாளர் திற' => 'customers', 'செலவு திற' => 'expenses', 'பில்கள் திற' => 'invoices', 'நினைவூட்டல் திற' => 'reminders'] as $t => $p)
        eq(voice_parse_local($t, 'ta-IN')['page'], $p, $t);
    eq(voice_parse_local('இன்றைய விற்பனை', 'ta-IN')['question'], 'sales_today');
    eq(voice_parse_local('amaron விலை', 'ta-IN')['question'], 'price');
    eq(voice_parse_local('amaron ஸ்டாக்', 'ta-IN')['question'], 'stock');
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
