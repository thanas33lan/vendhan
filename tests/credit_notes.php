<?php
/**
 * Tests for sales returns (credit notes): stock back, customer due, bill status, refunds, GST split, limits, delete.
 * Uses the throwaway database `vendhan_test` (re-created on every run, dropped at the end). Never touches the live database.
 *
 *   php tests/credit_notes.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test');
define('ANTHROPIC_API_KEY', '');
define('INVOICE_PDF_DIR', sys_get_temp_dir() . '/vendhan_test_bills_' . getmypid());
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test');
$root->exec('CREATE DATABASE vendhan_test CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/customer_ledger.php';
require_once __DIR__ . '/../includes/credit_notes.php';
require_once __DIR__ . '/../includes/invoice_calc.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }
function stock(int $id): float { return (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$id]); }

$_SESSION['uid'] = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['db'] = session_db_key();
q("INSERT INTO settings (k, v) VALUES ('company_state_code', '33') ON DUPLICATE KEY UPDATE v = '33'");

$cid = insert('customers', ['name' => 'RAVI MOTORS', 'phone' => '9000000001', 'state_code' => '33', 'opening_balance' => 0, 'active' => 1]);
$i1 = create_item(['name' => 'BRAKE PAD', 'brand' => 'TVS', 'category' => 'BRAKE', 'purchase_price' => 200, 'sale_price' => 500, 'gst_rate' => 18, 'stock_qty' => 10, 'hsn_code' => '8708']);
$i2 = create_item(['name' => 'OIL FILTER', 'brand' => 'BOSCH', 'category' => 'FILTER', 'purchase_price' => 50, 'sale_price' => 100, 'gst_rate' => 18, 'stock_qty' => 10]);

/** A GST bill made with the real bill maths: 4 brake pads @500, 2 filters @100, ₹100 extra discount. */
function make_bill(int $cid, int $i1, int $i2, float $paid = 0, int $inter = 0): int
{
    [$lines, $T] = compute_bill([
        ['item_id' => $i1, 'pn' => '', 'desc' => 'BRAKE PAD', 'hsn' => '8708', 'qty' => 4, 'rate' => 500, 'disc' => 0, 'gst' => 18],
        ['item_id' => $i2, 'pn' => '', 'desc' => 'OIL FILTER', 'hsn' => '', 'qty' => 2, 'rate' => 100, 'disc' => 0, 'gst' => 18],
    ], 'gst', false, (bool) $inter, 100);
    static $n = 0; $n++;
    $id = insert('invoices', ['invoice_no' => "T/$n", 'invoice_type' => 'gst', 'invoice_date' => '2026-11-10', 'customer_id' => $cid,
                              'customer_name' => 'RAVI MOTORS', 'is_interstate' => $inter, 'paid_amount' => $paid, 'status' => 'unpaid'] + $T);
    foreach ($lines as $l) { insert('invoice_items', bill_line_row($id, $l, 'gst')); move_stock($l['item_id'], -$l['qty'], 'sale', 'invoice', $id); }
    refresh_invoice_status($id);
    return $id;
}

$inv = make_bill($cid, $i1, $i2);
$total = (float) scalar("SELECT total FROM invoices WHERE id = ?", [$inv]);   // 2200 - 100 = 2100 taxable, + 18 % = 2478

test('bill: 2478 due, stock 6 / 8', function () use ($cid, $total, $i1, $i2) {
    eq($total, 2478.0, 'bill total');
    eq(customer_balance($cid), 2478.0);
    eq(stock($i1), 6.0); eq(stock($i2), 8.0);
});

test('returnable lines carry the rate after the bill discount', function () use ($inv) {
    $L = invoice_returnable($inv);
    eq(count($L), 2);
    eq($L[0]['can_return'], 4.0);
    // 2000 taxable × (2100 / 2200) / 4 = 477.2727
    eq(round($L[0]['unit_rate'], 2), 477.27, 'unit rate');
});

$cn1 = 0;
test('return 1 brake pad against the bill: stock back, due down, CGST/SGST split', function () use ($inv, $cid, $i1, &$cn1) {
    $L = invoice_returnable($inv);
    $cn1 = create_credit_note(['invoice_id' => $inv, 'note_date' => '2026-11-12', 'reason' => 'Damaged',
                               'lines' => [['invoice_item_id' => $L[0]['id'], 'qty' => 1, 'rate' => $L[0]['unit_rate']]]], 1);
    $n = one("SELECT * FROM credit_notes WHERE id = ?", [$cn1]);
    ok(preg_match('#^CN/\d{2}-\d{2}/0001$#', $n['note_no']) === 1, $n['note_no']);
    eq((float) $n['taxable_value'], 477.27);
    eq((float) $n['cgst'], 42.95); eq((float) $n['sgst'], 42.95); eq((float) $n['igst'], 0.0);
    eq((float) $n['total'], 563.0, 'rounded total');
    eq(stock($i1), 7.0, 'stock back');
    eq(customer_balance($cid), 2478.0 - 563.0, 'balance');
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'partial', 'bill partly settled');
    eq(invoice_credited($inv), 563.0);
});

test('cannot return more than was sold (minus already returned)', function () use ($inv) {
    $L = invoice_returnable($inv);
    eq($L[0]['can_return'], 3.0);
    $before = (int) scalar("SELECT COUNT(*) FROM credit_notes");
    try { create_credit_note(['invoice_id' => $inv, 'lines' => [['invoice_item_id' => $L[0]['id'], 'qty' => 4]]], 1); throw new Exception('no error'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'only 3'), $e->getMessage()); }
    eq((int) scalar("SELECT COUNT(*) FROM credit_notes"), $before, 'nothing saved');
});

test('return date before the bill date is refused', function () use ($inv) {
    $L = invoice_returnable($inv);
    try { create_credit_note(['invoice_id' => $inv, 'note_date' => '2026-11-01', 'lines' => [['invoice_item_id' => $L[1]['id'], 'qty' => 1]]], 1); throw new Exception('no error'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'before the bill date'), $e->getMessage()); }
});

test('ledger shows the credit note as a credit; opening of a later period counts it', function () use ($cid) {
    $L = customer_ledger($cid, '', '');
    $c = array_values(array_filter($L['rows'], fn($r) => $r['type'] === 'credit_note'));
    eq(count($c), 1); eq($c[0]['credit'], 563.0);
    ok(str_contains($c[0]['particulars'], 'BRAKE PAD'), $c[0]['particulars']);
    eq($L['closing'], 1915.0);
    eq(customer_ledger($cid, '2026-11-13', '')['opening'], 1915.0);
    $t = customer_timeline($cid, '2026-11-12', '2026-11-12');
    eq($t['events'][0]['kind'], 'received');
    ok(str_starts_with($t['events'][0]['note'], 'Returned:'), $t['events'][0]['note']);
});

test('refund: money paid back, balance unchanged, refund row made', function () use ($inv, $cid, $i2) {
    $bal = customer_balance($cid);
    $L = invoice_returnable($inv);
    $id = create_credit_note(['invoice_id' => $inv, 'note_date' => '2026-11-12', 'refund_mode' => 'UPI',
                              'lines' => [['invoice_item_id' => $L[1]['id'], 'qty' => 2, 'rate' => $L[1]['unit_rate']]]], 1);
    $n = one("SELECT * FROM credit_notes WHERE id = ?", [$id]);
    eq($n['refund_mode'], 'UPI');
    eq((float) scalar("SELECT amount FROM customer_payments WHERE id = ?", [$n['refund_payment_id']]), -(float) $n['total']);
    eq(customer_balance($cid), $bal, 'balance unchanged');
    eq(stock($i2), 10.0, 'filters back');
    eq(invoice_credited($inv), 563.0, 'refunded note does not settle the bill');
    delete_credit_note($id);
    eq((int) scalar("SELECT COUNT(*) FROM customer_payments WHERE id = ?", [$n['refund_payment_id']]), 0, 'refund removed');
    eq(stock($i2), 8.0, 'filters out again');
    eq(customer_balance($cid), $bal);
});

test('damaged goods: not back in stock', function () use ($inv, $i1) {
    $L = invoice_returnable($inv);
    $id = create_credit_note(['invoice_id' => $inv, 'restock' => false, 'lines' => [['invoice_item_id' => $L[0]['id'], 'qty' => 1]]], 1);
    eq(stock($i1), 7.0, 'stock unchanged');
    delete_credit_note($id);
    eq(stock($i1), 7.0, 'delete does not touch stock either');
});

test('interstate bill: IGST', function () use ($cid, $i1, $i2) {
    $b = make_bill($cid, $i1, $i2, 0, 1);
    $L = invoice_returnable($b);
    $id = create_credit_note(['invoice_id' => $b, 'lines' => [['invoice_item_id' => $L[1]['id'], 'qty' => 1]]], 1);
    $n = one("SELECT * FROM credit_notes WHERE id = ?", [$id]);
    eq((float) $n['cgst'], 0.0); ok((float) $n['igst'] > 0, 'igst');
});

test('without a bill: walk-in is always refunded in cash, priced from the line', function () use ($i2) {
    $id = create_credit_note(['customer_name' => '', 'lines' => [['item_id' => $i2, 'qty' => 1, 'rate' => 100, 'gst' => 18]]], 1);
    $n = one("SELECT * FROM credit_notes WHERE id = ?", [$id]);
    eq($n['customer_name'], 'Walk-in customer'); eq($n['refund_mode'], 'Cash'); eq((float) $n['total'], 118.0);
    eq($n['refund_payment_id'], null, 'no account, no payment row');
});

test('paid bill fully returned → bill stays paid; delete brings the due back', function () use ($cid, $i1, $i2, $cn1, $inv) {
    $b = make_bill($cid, $i1, $i2, 2478);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$b]), 'paid');
    delete_credit_note($cn1);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'unpaid', 'first bill unpaid again');
    eq(invoice_returnable($inv)[0]['can_return'], 4.0);
});

test('customer search SQL balance matches customer_balance()', function () use ($cid) {
    $q = "SELECT ROUND(c.opening_balance + COALESCE((SELECT SUM(total - paid_amount) FROM invoices WHERE customer_id = c.id),0)
           - COALESCE((SELECT SUM(amount) FROM customer_payments WHERE customer_id = c.id),0) - COALESCE(cn.cn, 0), 2)
          FROM customers c " . credit_notes_join_sql() . " WHERE c.id = ?";
    eq((float) scalar($q, [$cid]), customer_balance($cid));
});

echo "\n$pass passed, $fail failed\n";
$root->exec('DROP DATABASE IF EXISTS vendhan_test');   // nothing left on this machine
exit($fail ? 1 : 0);
