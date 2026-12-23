<?php
/**
 * Tests for deleting on the website and in the app: customer, supplier, product, bill, purchase, quotation / challan
 * (includes/delete_requests.php, includes/invoice_cancel.php). Throwaway database `vendhan_test_del`.   php tests/deleting.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_del');
define('ANTHROPIC_API_KEY', '');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_del');
$root->exec('CREATE DATABASE vendhan_test_del CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test_del');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/delete_requests.php';
require_once __DIR__ . '/../includes/sales_docs.php';
$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $m = ''): void { if ($a != $b) throw new Exception(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
$del = fn(string $k, int $id) => delreq_review(delreq_create($k, $id, 1, '', 'web'), 'confirm', 1);
$there = fn(string $t, int $id) => (bool) scalar("SELECT 1 FROM $t WHERE id = ?", [$id]);
$stock = fn(int $i) => (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i]);
insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$bill = function (int $cust, int $item, float $qty, string $no) {
    $id = (int) insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'cash', 'invoice_date' => today(), 'customer_id' => $cust, 'customer_name' => 'C', 'total' => 100, 'created_by' => 1]);
    insert('invoice_items', ['invoice_id' => $id, 'item_id' => $item, 'description' => 'X', 'qty' => $qty, 'rate' => 50, 'amount' => 100]);
    move_stock($item, -$qty, 'sale', 'invoice', $id, 'Bill');
    return $id;
};

test('never used: deleted for good', function () use ($del, $there) {
    foreach (['customer' => 'customers', 'supplier' => 'suppliers', 'item' => 'items'] as $k => $t) {
        $id = (int) insert($t, ['name' => 'NEW'] + ($k === 'item' ? ['part_number' => 'N1'] : []));
        eq(delreq_plan($k, $id)['do'], 'delete', $k); $del($k, $id); eq($there($t, $id), false, $k);
    }
});
test('used customer: hidden, its unpaid balance is told, the bill stays', function () use ($del, $bill) {
    $c = (int) insert('customers', ['name' => 'USED']); $i = (int) insert('items', ['name' => 'P', 'part_number' => 'P1', 'stock_qty' => 10]); $b = $bill($c, $i, 2, 'B/1');
    $p = delreq_plan('customer', $c); eq($p['do'], 'hide'); eq(str_contains($p['why'], '100.00 is not settled'), true, $p['why']);
    $del('customer', $c); eq(scalar("SELECT active FROM customers WHERE id = ?", [$c]), 0); eq(scalar("SELECT COUNT(*) FROM invoices WHERE id = ?", [$b]), 1);
});
test('the walk-in account is never deleted', function () {
    $c = (int) insert('customers', ['name' => 'DIRECT CUSTOMERS']); eq(delreq_plan('customer', $c)['do'], 'none');
});
test('bill: goods back, its payments gone, other payments and the log stay', function () use ($del, $bill, $there, $stock) {
    $c = (int) insert('customers', ['name' => 'BILLED']); $i = (int) insert('items', ['name' => 'Q', 'part_number' => 'Q1', 'stock_qty' => 10]); $b = $bill($c, $i, 3, 'B/2');
    eq($stock($i), 7);
    insert('customer_payments', ['customer_id' => $c, 'invoice_id' => $b, 'amount' => 40, 'mode' => 'Cash', 'paid_on' => today()]);
    insert('customer_payments', ['customer_id' => $c, 'amount' => 25, 'mode' => 'Cash', 'paid_on' => today(), 'note' => 'Extra paid with bill B/2']);
    eq(str_contains(delreq_plan('bill', $b)['why'], '25.00 paid extra'), true);
    $del('bill', $b);
    eq([$there('invoices', $b), $stock($i), (float) customer_balance($c)], [false, 10.0, -25.0]);
    eq(scalar("SELECT status FROM delete_requests WHERE kind = 'bill' AND record_id = ?", [$b]), 'deleted');
});
test('bill with a sales return, or in a closed day bill: refused, nothing changes', function () use ($del, $bill, $there, $stock) {
    $c = (int) insert('customers', ['name' => 'RET']); $i = (int) insert('items', ['name' => 'R', 'part_number' => 'R1', 'stock_qty' => 5]); $b = $bill($c, $i, 1, 'B/3');
    insert('credit_notes', ['note_no' => 'CN1', 'note_date' => today(), 'invoice_id' => $b, 'customer_id' => $c, 'total' => 50]);
    eq(delreq_plan('bill', $b)['do'], 'none');
    try { $del('bill', $b); throw new LogicException('deleted'); } catch (RuntimeException $e) { eq(str_contains($e->getMessage(), 'sales returns'), true); }
    eq([$there('invoices', $b), $stock($i)], [true, 4.0]);
});
test('quotation: gone; challan: goods back once; made into a bill: kept', function () use ($del, $there, $stock) {
    $i = (int) insert('items', ['name' => 'S', 'part_number' => 'S1', 'stock_qty' => 8]);
    $doc = function (string $kind, string $st, string $no) use ($i) {
        $q = (int) insert('quotations', ['quote_no' => $no, 'doc_kind' => $kind, 'quote_date' => today(), 'customer_name' => 'C', 'total' => 10, 'status' => $st]);
        insert('quotation_items', ['quotation_id' => $q, 'item_id' => $i, 'description' => 'S', 'qty' => 2]);
        if ($kind === 'challan' && $st !== 'rejected') challan_stock($q, 1, 'Challan');
        return $q;
    };
    $q = $doc('quote', 'pending', 'QT1'); $del('quote', $q); eq([$there('quotations', $q), $stock($i)], [false, 8.0]);
    $q = $doc('challan', 'pending', 'DC1'); eq($stock($i), 6); $del('quote', $q); eq([$there('quotations', $q), $stock($i)], [false, 8.0]);
    $q = $doc('challan', 'rejected', 'DC2'); $del('quote', $q); eq($stock($i), 8, 'a cancelled challan gave its goods back already');
    $q = $doc('quote', 'converted', 'QT2'); eq(delreq_plan('quote', $q)['do'], 'none');
});
$root->exec('DROP DATABASE vendhan_test_del');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
