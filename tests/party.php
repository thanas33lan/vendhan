<?php
/**
 * Tests for "one party, one account" (includes/party.php): a supplier who is also a customer.
 * Throwaway database `vendhan_test_party`, re-created each run.   php tests/party.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_party');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_party');
$root->exec('CREATE DATABASE vendhan_test_party CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_party');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/party.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $m = 'assertion failed'): void { if (!$c) throw new Exception($m); }

$sid = insert('suppliers', ['name' => 'Ayyanar Traders', 'phone' => '9876500001', 'gstin' => '33ABCDE1234F1Z5', 'state_code' => '33', 'opening_balance' => 1000]);
$other = insert('customers', ['name' => 'Someone Else', 'opening_balance' => 0]);

test('db is ready for linking', fn() => ok(party_link_ready()));
test('not linked yet', function () use ($sid) { eq(supplier_customer_id($sid), null); });
test('make a customer from the supplier: same details, linked', function () use ($sid) {
    $cid = party_make_customer($sid);
    $c = one("SELECT * FROM customers WHERE id = ?", [$cid]);
    eq($c['name'], 'Ayyanar Traders'); eq($c['gstin'], '33ABCDE1234F1Z5'); eq($c['customer_type'], 'dealer'); eq($c['legal_name'], 'Ayyanar Traders');
    eq(supplier_customer_id($sid), $cid); eq(customer_supplier_id($cid), $sid);
    eq(party_make_customer($sid), $cid, 'asking again gives the same customer');
});
$cid = supplier_customer_id($sid);
test('a customer cannot be linked to two suppliers', function () use ($cid) {
    $s2 = insert('suppliers', ['name' => 'Other Supplier']);
    try { party_link($s2, $cid); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'already linked'), $e->getMessage()); }
});

// we owe them: opening 1000 + purchase 5000 − paid 2000 − goods given 300 = 3700
// they owe us: bill 1500 − paid at bill 0 − their payment 500 = 1000
$pur = insert('purchases', ['supplier_id' => $sid, 'bill_no' => 'AT/77', 'bill_date' => '2026-11-02', 'total' => 5000]);
insert('supplier_payments', ['supplier_id' => $sid, 'amount' => 2000, 'mode' => 'UPI', 'paid_on' => '2026-11-05']);
insert('supplier_goods', ['supplier_id' => $sid, 'entry_no' => 'SG/1', 'entry_date' => '2026-11-06', 'total' => 300]);
insert('invoices', ['invoice_no' => 'T/1', 'customer_id' => $cid, 'customer_name' => 'Ayyanar Traders', 'invoice_date' => '2026-11-03', 'total' => 1500, 'paid_amount' => 0]);
insert('customer_payments', ['customer_id' => $cid, 'amount' => 500, 'mode' => 'Cash', 'paid_on' => '2026-11-07']);

test('balances: each side and the net', function () use ($cid, $sid) {
    $b = party_balances($cid, $sid);
    eq($b['cust'], 1000.0); eq($b['supp'], 3700.0); eq($b['net'], -2700.0);
    eq(party_net_text($b['net']), '₹2,700.00 we owe them');
});
test('one statement: both sides, running balance ends at the net', function () use ($cid, $sid) {
    $L = party_ledger($cid, $sid, '', '');
    eq($L['opening'], -1000.0, 'supplier opening = we owe them');
    eq(count($L['rows']), 5); eq($L['closing'], -2700.0);
    eq(array_column($L['rows'], 'side'), ['supplier', 'customer', 'supplier', 'supplier', 'customer'], 'date order');
    $pur = $L['rows'][0]; eq($pur['credit'], 5000.0, 'our purchase = they owe us less');
    eq($L['rows'][2]['debit'], 2000.0, 'our payment = debit'); ok(str_contains($L['rows'][2]['particulars'], 'Paid to them'));
    ok(str_contains($L['rows'][3]['particulars'], 'Goods given to them')); eq($L['rows'][3]['debit'], 300.0);
});
test('statement for a period: opening carries everything before it', function () use ($cid, $sid) {
    $L = party_ledger($cid, $sid, '2026-11-05', '2026-11-30');
    eq($L['opening'], -1000.0 - 5000 + 1500, 'opening + purchase − bill'); eq($L['closing'], -2700.0);
});
test('set off: at most the smaller side; both sides drop, net unchanged', function () use ($cid, $sid) {
    eq(party_setoff_max($cid, $sid), 1000.0);
    try { party_setoff($cid, $sid, 1200, '2026-11-08', '', 1); throw new Exception('no error'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'At most'), $e->getMessage()); }
    [$cp, $sp] = party_setoff($cid, $sid, 1000, '2026-11-08', 'Nov', 1);
    $b = party_balances($cid, $sid); eq($b['cust'], 0.0); eq($b['supp'], 2700.0); eq($b['net'], -2700.0);
    $c = one("SELECT * FROM customer_payments WHERE id = ?", [$cp]); eq($c['mode'], 'Set off'); eq($c['account_only'], 1, 'not cash collected');
    eq(one("SELECT mode FROM supplier_payments WHERE id = ?", [$sp])['mode'], 'Set off');
    eq(party_setoff_max($cid, $sid), 0.0);
});
test('unlink keeps every entry, balances separate again', function () use ($cid, $sid) {
    party_unlink($sid); eq(supplier_customer_id($sid), null);
    eq(customer_balance($cid), 0.0); eq(supplier_balance($sid), 2700.0);
    party_link($sid, $cid); eq(supplier_customer_id($sid), $cid);
});
test('make a supplier from a customer', function () use ($other) {
    $s = party_make_supplier($other); eq(customer_supplier_id($other), $s); eq(one("SELECT name FROM suppliers WHERE id = ?", [$s])['name'], 'Someone Else');
});
test('cards render (customer and supplier side)', function () use ($cid, $sid) {
    $_SESSION = ['uid' => insert('users', ['name' => 'A', 'username' => 'a', 'password_hash' => 'x', 'role' => 'admin']), 'db' => session_db_key()];
    ok(str_contains(party_card_html('supplier', $sid), 'Also a customer'));
    ok(str_contains(party_card_html('customer', $cid), 'we owe them'));
    $lone = insert('suppliers', ['name' => 'Lone']); ok(str_contains(party_card_html('supplier', $lone), 'Make a customer too'));
});

test('statement PDF: builds, totals add up to the closing balance, set off cancels out', function () use ($cid, $sid) {
    $L = party_ledger($cid, $sid, '', '');
    $T = party_ledger_totals($L);
    eq($T['sales'], 1500.0); eq($T['purchases'], 5000.0); eq($T['goods_given'], 300.0); eq($T['received'], 500.0); eq($T['paid'], 2000.0); eq($T['setoff'], 1000.0);
    eq(round($L['opening'] + $T['sales'] + $T['goods_given'] - $T['purchases'] - $T['goods_got'] - $T['received'] + $T['paid'], 2), $L['closing'], 'summary adds up');
    $pdf = party_statement_pdf_bytes($L); ok(str_starts_with($pdf, '%PDF'), 'is a PDF'); ok(strlen($pdf) > 5000);
    file_put_contents(sys_get_temp_dir() . '/party_statement_test.pdf', $pdf);
    ok(str_ends_with(party_statement_pdf_name($L), '_account_statement_upto_' . strtolower(date('d_M_Y')) . '.pdf'), party_statement_pdf_name($L));
});

test('WhatsApp message: totals, net balance line, phone', function () use ($cid, $sid) {
    $L = party_ledger($cid, $sid, '', '');
    $m = party_whatsapp_text($L);
    foreach (['Dear Ayyanar Traders,', 'Our sales & goods to you: Rs.1,800.00', 'Our purchases & goods from you: Rs.5,000.00', 'Received from you: Rs.500.00',
              'Paid to you: Rs.2,000.00', 'Set off (sales against purchases): Rs.1,000.00', '*Balance payable to you: Rs.2,700.00*', 'statement PDF is attached'] as $want)
        ok(str_contains($m, $want), "message lacks: $want\n$m");
    eq(party_whatsapp_phone($L), '9876500001', 'customer phone (copied from the supplier)');
});

test('goods note PDF for goods taken by the supplier', function () use ($sid) {
    $i1 = insert('items', ['part_number' => 'BR1', 'name' => 'BRAKE SHOE SPLENDOR', 'stock_qty' => 10, 'purchase_price' => 100, 'gst_rate' => 18]);
    $i2 = insert('items', ['part_number' => 'OL2', 'name' => 'ENGINE OIL 1L', 'stock_qty' => 5, 'purchase_price' => 300, 'gst_rate' => 18]);
    $gid = create_supplier_goods($sid, '2026-11-20', [['item_id' => $i1, 'qty' => 2, 'rate' => 150], ['item_id' => $i2, 'qty' => 1.5, 'rate' => 400]], 'salesman took for Madurai shop', 1);
    $g = one("SELECT * FROM supplier_goods WHERE id = ?", [$gid]);
    insert('supplier_payments', ['supplier_id' => $sid, 'amount' => -500, 'mode' => 'Cash', 'paid_on' => '2026-11-20', 'note' => 'Paid for goods ' . $g['entry_no']]);
    $doc = supplier_goods_doc($gid);
    eq(count($doc['lines']), 2); eq((float) $doc['total'], 900.0); eq($doc['received'], 500.0); eq($doc['supplier_name'], 'Ayyanar Traders');
    $pdf = supplier_goods_pdf_bytes($doc); ok(str_starts_with($pdf, '%PDF'));
    file_put_contents(sys_get_temp_dir() . '/goods_note_test.pdf', $pdf);
    ok(str_ends_with(supplier_goods_pdf_name($doc), '_goods_note.pdf'), supplier_goods_pdf_name($doc));
    eq(supplier_goods_doc(999999), null);
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
