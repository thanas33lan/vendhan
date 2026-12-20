<?php
/**
 * Tests for the Professional-edition modules: GST returns (GSTR-1 / 3B), cash & bank books, cheques, purchase orders,
 * godowns & transfers, delivery challan stock, and the edition switches.
 * Throwaway database `vendhan_test` (re-created each run, dropped at the end). Never touches the live database.
 *
 *   php tests/mybillbook.php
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
require_once __DIR__ . '/../includes/invoice_calc.php';
require_once __DIR__ . '/../includes/gstr.php';
require_once __DIR__ . '/../includes/books.php';
require_once __DIR__ . '/../includes/purchase.php';
require_once __DIR__ . '/../includes/purchase_orders.php';
require_once __DIR__ . '/../includes/godowns.php';
require_once __DIR__ . '/../includes/sales_docs.php';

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
foreach (['company_state_code' => '33', 'company_gstin' => '33ABCDE1234F1Z5'] as $k => $v) save_setting($k, $v);

$reg = insert('customers', ['name' => 'RAVI MOTORS', 'gstin' => '33AAAAA0000A1Z5', 'state_code' => '33', 'active' => 1]);
$ker = insert('customers', ['name' => 'KERALA BUYER', 'state_code' => '32', 'active' => 1]);
$sup = insert('suppliers', ['name' => 'ABC', 'gstin' => '33BBBBB0000B1Z5', 'state_code' => '33', 'active' => 1]);
$i1 = create_item(['name' => 'BRAKE PAD', 'brand' => 'TVS', 'category' => 'BRAKE', 'purchase_price' => 200, 'sale_price' => 500, 'gst_rate' => 18, 'stock_qty' => 0, 'hsn_code' => '8708']);
$i2 = create_item(['name' => 'OIL', 'brand' => 'CASTROL', 'category' => 'OIL', 'purchase_price' => 50, 'sale_price' => 100, 'gst_rate' => 28, 'stock_qty' => 0, 'hsn_code' => '2710', 'unit' => 'Ltr']);
move_stock($i1, 100, 'opening'); move_stock($i2, 100, 'opening');

function bill(string $no, ?int $cid, string $name, array $lines, bool $inter, float $extra = 0, float $paid = 0, string $mode = 'Cash', string $date = '2026-11-10'): int
{
    [$L, $T] = compute_bill($lines, 'gst', false, $inter, $extra);
    $id = insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'gst', 'invoice_date' => $date, 'customer_id' => $cid, 'customer_name' => $name,
                              'is_interstate' => (int) $inter, 'paid_amount' => $paid, 'payment_mode' => $mode, 'status' => 'unpaid'] + $T);
    foreach ($L as $l) { insert('invoice_items', bill_line_row($id, $l, 'gst')); move_stock($l['item_id'], -$l['qty'], 'sale', 'invoice', $id); }
    return $id;
}
$ln = fn($item, $qty, $rate, $gst) => ['item_id' => $item, 'pn' => '', 'desc' => $item === $GLOBALS['i1'] ? 'BRAKE PAD' : 'OIL', 'hsn' => $item === $GLOBALS['i1'] ? '8708' : '2710', 'qty' => $qty, 'rate' => $rate, 'disc' => 0, 'gst' => $gst];
$b1 = bill('T/1', $reg, 'RAVI MOTORS', [$ln($i1, 2, 500, 18), $ln($i2, 1, 100, 28)], false, 100);          // B2B, two rates, extra discount
$b2 = bill('T/2', $ker, 'KERALA BUYER', [$ln($i1, 300, 500, 18)], true);                                     // B2C large (other state, > 1 lakh)
$b3 = bill('T/3', null, 'Walk-in', [$ln($i2, 2, 100, 28)], false, 0, 256, 'UPI');                           // B2C small, paid by UPI
$M = gst_month('2026-11');

test('GSTR-1: every bill lands in exactly one section, totals = sales register', function () use ($M) {
    $G = gstr1_data($M);
    eq(count($G['b2b']), 2, 'B2B one row per rate'); eq(count($G['b2cl']), 1, 'B2CL'); eq(count($G['b2cs']), 1, 'B2CS');
    $sum = fn($k) => round(array_sum(array_column($G['b2b'], $k)) + array_sum(array_column($G['b2cl'], $k)) + array_sum(array_column($G['b2cs'], $k)), 2);
    $R = gst_totals(gst_sales_register($M['from'], $M['to']));
    foreach (['taxable', 'cgst', 'sgst', 'igst'] as $k) eq($sum($k), $R[$k], $k);
    eq($G['b2cl'][0]['pos'], '32', 'B2CL place of supply = Kerala');
});

test('GSTR-1: B2B bill discount spread over its rates', function () use ($M, $b1) {
    $G = gstr1_data($M);
    $tax = round(array_sum(array_column($G['b2b'], 'taxable')), 2);
    eq($tax, (float) scalar("SELECT taxable_value FROM invoices WHERE id = ?", [$b1]));
});

test('GSTR-1: HSN B2B / B2C split and UQC', function () use ($M) {
    $G = gstr1_data($M);
    eq(count($G['hsn']['b2b']), 2); ok(count($G['hsn']['b2c']) >= 2, 'b2c hsn rows');
    $oil = array_values(array_filter($G['hsn']['b2c'], fn($h) => $h['hsn'] === '2710'))[0];
    eq($oil['uqc'], 'LTR');
});

test('GSTR-1 ZIP has the offline-tool files', function () use ($M) {
    $tmp = tempnam(sys_get_temp_dir(), 'z'); file_put_contents($tmp, gstr1_zip(gstr1_data($M)));
    $z = new ZipArchive(); $z->open($tmp);
    $names = []; for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i);
    foreach (['b2b.csv', 'b2cl.csv', 'b2cs.csv', 'cdnr.csv', 'cdnur.csv', 'hsn(b2b).csv', 'hsn(b2c).csv', 'docs.csv'] as $f) ok(in_array($f, $names, true), "has $f");
    ok(str_contains($z->getFromName('hsn(b2c).csv'), 'LTR-LITRES'), 'UQC with name');
    $z->close(); @unlink($tmp);
});

test('credit notes: CDNR for a GSTIN customer, B2CS netted for walk-in; 3B output reduced', function () use ($M, $b1, $b3) {
    $before = gstr3b_data($M)['out'];
    $L1 = invoice_returnable($b1); $L3 = invoice_returnable($b3);
    create_credit_note(['invoice_id' => $b1, 'note_date' => '2026-11-20', 'lines' => [['invoice_item_id' => $L1[0]['id'], 'qty' => 1]]], 1);
    create_credit_note(['invoice_id' => $b3, 'note_date' => '2026-11-20', 'lines' => [['invoice_item_id' => $L3[0]['id'], 'qty' => 1]]], 1);
    $G = gstr1_data($M);
    eq(count($G['cdnr']), 1, 'cdnr'); eq(count($G['cdnur']), 0, 'cdnur');
    $cn = gst_totals($G['cn']);
    $after = gstr3b_data($M)['out'];
    eq(round($before['taxable'] - $after['taxable'], 2), $cn['taxable'], '3B taxable down by the notes');
    eq(round($before['cgst'] + $before['sgst'] - $after['cgst'] - $after['sgst'], 2), round($cn['cgst'] + $cn['sgst'], 2), '3B tax down');
});

test('GSTR-3B: ITC set-off, cash = liability − credit', function () use ($M, $sup, $i1) {
    in_tx(fn() => create_purchase(['supplier_id' => $sup, 'bill_no' => 'P1', 'bill_date' => '2026-11-05', 'lines' => [['item_id' => $i1, 'pn' => '', 'name' => 'BRAKE PAD', 'qty' => 10, 'rate' => 200, 'gst' => 18]]], 1, false));
    $B = gstr3b_data($M);
    eq($B['itc']['cgst'], 180.0); eq($B['itc']['sgst'], 180.0);
    foreach (['igst', 'cgst', 'sgst'] as $k) eq(round($B['cash'][$k] + $B['used']['igst'][$k] + $B['used']['cgst'][$k] + $B['used']['sgst'][$k], 2), round(max(0, $B['out'][$k]), 2), "$k paid");
    eq(array_sum($B['carry']), 0.0, 'all credit used (liability is bigger)');
});

test('books: cash from bills / expenses, UPI to the default bank, transfers, opening', function () {
    save_setting('cash_opening_balance', '1000'); save_setting('cash_opening_date', '2026-11-01');
    $bank = insert('bank_accounts', ['name' => 'SBI', 'modes' => 'UPI', 'opening_balance' => 5000, 'opening_date' => '2026-11-01', 'is_default' => 1]);
    insert('expenses', ['category' => 'Rent', 'amount' => 300, 'spent_on' => '2026-11-11', 'mode' => 'Cash']);
    insert('money_transfers', ['entry_date' => '2026-11-12', 'from_acc' => 0, 'to_acc' => $bank, 'amount' => 500]);
    $C = book_rows(0, '2026-11-01', '2026-11-30');
    eq($C['closing'], 1000.0 - 300 - 500 - 128, 'cash (the walk-in sales return above was refunded in cash: 1 oil = 128)');
    $B = book_rows($bank, '2026-11-01', '2026-11-30');
    eq($B['closing'], 5000.0 + 256 + 500, 'bank');
    eq(book_rows(0, '2026-11-12', '2026-11-30')['opening'], 700.0, 'opening carries forward');
});

test('books: adjustments, returns, discounts and set off entries are not money', function () use ($reg, $sup) {
    $bank = (int) scalar("SELECT id FROM bank_accounts LIMIT 1");
    $sum = function () { $e = money_events('2026-11-01', '2026-11-30'); return [array_sum(array_column($e, 'in')), array_sum(array_column($e, 'out'))]; };
    $close = fn() => [book_rows(0, '2026-11-01', '2026-11-30')['closing'], book_rows($bank, '2026-11-01', '2026-11-30')['closing']];
    $books = $close(); $money = $sum();
    $ids = [];
    foreach (['Adjustment', 'Purchase Return', 'Set off'] as $m) $ids['supplier_payments'][] = insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 70, 'mode' => $m, 'paid_on' => '2026-11-14']);
    foreach (['Sales Return', 'Discount'] as $m) $ids['customer_payments'][] = insert('customer_payments', ['customer_id' => $reg, 'amount' => 30, 'mode' => $m, 'paid_on' => '2026-11-14']);
    eq($close(), $books, 'cash and bank books unchanged');
    eq($sum(), $money, 'day book money in / out unchanged');
    $adj = array_values(array_filter(money_events('2026-11-14', '2026-11-14'), fn($e) => $e['mode'] === 'Adjustment'));
    eq([count($adj), $adj[0]['label'], $adj[0]['doc']], [1, 'Adjustment (no money)', 70.0], 'still listed, with its amount');
    $sp = insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 25, 'mode' => 'Bank Transfer', 'paid_on' => '2026-11-14']);
    eq($close(), [$books[0], $books[1] - 25], 'a real bank payment still counts');
    q("DELETE FROM supplier_payments WHERE id = ?", [$sp]);
    foreach ($ids as $t => $l) foreach ($l as $id) q("DELETE FROM $t WHERE id = ?", [$id]);
});

test('cheques: pending is not in the bank, cleared is, bounced reverses the customer payment', function () use ($reg) {
    $bank = (int) scalar("SELECT id FROM bank_accounts LIMIT 1");
    $pid = insert('customer_payments', ['customer_id' => $reg, 'amount' => 400, 'mode' => 'Cheque', 'paid_on' => '2026-11-15']);
    $base = book_rows($bank, '2026-11-01', '2026-11-30')['closing'];
    $due = customer_balance($reg);
    eq(count(cheque_register('pending')), 1);
    cheque_set_status('customer_payment', $pid, 'cleared', ['date' => '2026-11-18', 'cheque_no' => '123'], 1);
    eq(book_rows($bank, '2026-11-01', '2026-11-30')['closing'], $base + 400, 'cleared counts');
    cheque_set_status('customer_payment', $pid, 'bounced', ['date' => '2026-11-19'], 1);
    eq(book_rows($bank, '2026-11-01', '2026-11-30')['closing'], $base, 'bounced leaves the bank');
    eq(customer_balance($reg), $due + 400, 'customer owes it again');
    cheque_set_status('customer_payment', $pid, 'pending', [], 1);
    eq(customer_balance($reg), $due, 'reversal removed');
});

test('cheques use the account with "Cheque" ticked, unless the cheque names another', function () use ($sup) {
    $main = (int) scalar("SELECT id FROM bank_accounts WHERE is_default = 1");
    $cca = insert('bank_accounts', ['name' => 'CCA', 'modes' => 'Cheque', 'opening_balance' => 1000, 'opening_date' => '2026-11-01', 'active' => 1]);
    $close = fn(int $a) => book_rows($a, '2026-11-01', '2026-11-30')['closing'];
    $was = $close($main);
    $pid = insert('supplier_payments', ['supplier_id' => $sup, 'amount' => 300, 'mode' => 'Cheque', 'paid_on' => '2026-11-20']);
    cheque_set_status('supplier_payment', $pid, 'cleared', ['date' => '2026-11-21'], 1);
    eq([$close($main), $close($cca)], [$was, 700.0], 'out of the CCA');
    cheque_set_status('supplier_payment', $pid, 'cleared', ['date' => '2026-11-21', 'bank_account_id' => $main], 1);
    eq([$close($main), $close($cca)], [$was - 300, 1000.0], 'the account on the cheque wins');
    cheque_set_status('supplier_payment', $pid, 'cleared', ['date' => '2026-11-21'], 1);
    update('bank_accounts', ['active' => 0], 'id = :id', ['id' => $cca]);
    eq($close($main), $was - 300, 'closed CCA: the default bank');
    q("DELETE FROM cheques WHERE source = 'supplier_payment' AND source_id = ?", [$pid]);
    q("DELETE FROM supplier_payments WHERE id = ?", [$pid]);
    q("DELETE FROM bank_accounts WHERE id = ?", [$cca]);
});

test('purchase order: partial then full receipt', function () use ($sup, $i1, $i2) {
    $po = save_purchase_order(['supplier_id' => $sup, 'lines' => [['item_id' => $i1, 'qty' => 10, 'rate' => 200, 'gst' => 18], ['item_id' => $i2, 'qty' => 4, 'rate' => 50, 'gst' => 28]]], 1);
    eq((float) scalar("SELECT total FROM purchase_orders WHERE id = ?", [$po]), 2616.0);
    $p1 = in_tx(fn() => create_purchase(['supplier_id' => $sup, 'bill_date' => today(), 'lines' => [['item_id' => $i1, 'pn' => '', 'name' => 'BRAKE PAD', 'qty' => 6, 'rate' => 200, 'gst' => 18]]], 1, false));
    po_receive($po, $p1);
    eq(scalar("SELECT status FROM purchase_orders WHERE id = ?", [$po]), 'partial');
    eq(count(po_pending_lines($po)), 2);
    $p2 = in_tx(fn() => create_purchase(['supplier_id' => $sup, 'bill_date' => today(), 'lines' => [['item_id' => $i1, 'pn' => '', 'name' => 'BRAKE PAD', 'qty' => 4, 'rate' => 200, 'gst' => 18],
                                                                                    ['item_id' => $i2, 'pn' => '', 'name' => 'OIL', 'qty' => 5, 'rate' => 50, 'gst' => 28]]], 1, false));
    po_receive($po, $p2);
    eq(scalar("SELECT status FROM purchase_orders WHERE id = ?", [$po]), 'received');
    try { save_purchase_order(['supplier_id' => $sup, 'lines' => [['item_id' => $i1, 'qty' => 1]]], 1, $po); throw new Exception('no error'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'open order'), $e->getMessage()); }
});

test('godowns: main = total − others, transfers keep the total, working godown sells from itself', function () use ($i1) {
    move_stock($i1, 500, 'opening');   // the B2CL bill sold more than the opening stock
    $back = insert('godowns', ['name' => 'Back']);
    $main = godown_main_id();
    $total = stock($i1);
    create_stock_transfer($main, $back, today(), [['item_id' => $i1, 'qty' => 5]], null, 1);
    eq(stock($i1), $total, 'total unchanged'); eq(godown_qty($i1, $back), 5.0); eq(godown_qty($i1, $main), $total - 5);
    $_SESSION['godown'] = $back;
    move_stock($i1, -2, 'sale', 'invoice', 0);
    eq(godown_qty($i1, $back), 3.0, 'sold from the back godown'); eq(godown_qty($i1, $main), $total - 5, 'main untouched');
    unset($_SESSION['godown']);
    try { create_stock_transfer($back, $main, today(), [['item_id' => $i1, 'qty' => 4]], null, 1); throw new Exception('no error'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'only 3'), $e->getMessage()); }
    $t = (int) scalar("SELECT id FROM stock_transfers ORDER BY id DESC LIMIT 1");
    delete_stock_transfer($t);
    eq(godown_qty($i1, $back), -2.0, 'transfer undone (the sale stays)');
});

test('delivery challan stock: out on save, back on cancel', function () use ($i2) {
    $s = stock($i2);
    $id = insert('quotations', ['quote_no' => next_sales_doc_no('challan'), 'doc_kind' => 'challan', 'customer_name' => 'X', 'quote_date' => today()]);
    insert('quotation_items', ['quotation_id' => $id, 'item_id' => $i2, 'description' => 'OIL', 'qty' => 3, 'rate' => 100]);
    challan_stock($id, 1, 'Delivery challan'); eq(stock($i2), $s - 3);
    challan_stock($id, -1, 'cancelled'); eq(stock($i2), $s);
    ok(str_starts_with(next_sales_doc_no('proforma'), 'PI/'), 'proforma series');
});

test('editions: GST reports + new modules in Professional; Enterprise-only stays off', function () {
    foreach (['reports.gst', 'creditnotes.create', 'books.view', 'reports.pnl', 'reports.daybook', 'purchases.orders', 'stock.godowns'] as $p)
        ok(!in_array($p, EDITION_DENY['professional'], true), "$p in Professional");
    foreach (['reports.stock', 'purchases.scan', 'stock.offers'] as $p) ok(in_array($p, EDITION_DENY['professional'], true), "$p still Enterprise");
    ok(in_array('reports.gst', EDITION_DENY['demo'], true), 'Demo has no GST');
});

echo "\n$pass passed, $fail failed\n";
$root->exec('DROP DATABASE IF EXISTS vendhan_test');
exit($fail ? 1 : 0);
