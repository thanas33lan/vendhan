<?php
/**
 * Tests for goods received from a customer, money paid to a customer and deleting received amounts.
 * Uses the throwaway database `vendhan_test` (re-created on every run). Never touches the live `vendhan` database.
 *
 *   php tests/customer_goods.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test');
define('ANTHROPIC_API_KEY', '');
define('INVOICE_PDF_DIR', sys_get_temp_dir() . '/vendhan_test_bills_' . getmypid());   // never the live bills/ folder
$_SERVER['DOCUMENT_ROOT'] = '/var/www';
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test');
$root->exec('CREATE DATABASE vendhan_test CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/customer_ledger.php';
require __DIR__ . '/../includes/purchase.php';

$pass = 0; $fail = 0;
function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function ok($c, string $msg = 'assertion failed'): void { if (!$c) throw new Exception($msg); }

// signed in as the owner (privileges are checked with can())
$_SESSION['uid'] = insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => 'x', 'role' => 'admin']);
$_SESSION['db'] = session_db_key();

$cid = insert('customers', ['name' => 'TEST CUSTOMER', 'phone' => '9000000001', 'opening_balance' => 0, 'active' => 1]);
$i1 = create_item(['name' => 'OLD BATTERY', 'brand' => 'EXIDE', 'category' => 'BATTERY', 'purchase_price' => 500, 'sale_price' => 800, 'gst_rate' => 18, 'stock_qty' => 0]);
$i2 = create_item(['name' => 'SCRAP TYRE', 'brand' => 'MRF', 'category' => 'TYRE', 'purchase_price' => 100, 'sale_price' => 0, 'gst_rate' => 18, 'stock_qty' => 3]);
$inv = insert('invoices', ['invoice_no' => 'T/1', 'invoice_type' => 'gst', 'invoice_date' => '2026-11-10', 'customer_id' => $cid, 'customer_name' => 'TEST CUSTOMER',
                           'subtotal' => 2000, 'total' => 2000, 'paid_amount' => 0, 'status' => 'unpaid']);

test('bill makes the customer owe 2000', fn() => eq(customer_balance($cid), 2000.0));

$gid = 0;
test('goods from customer: stock goes up, balance goes down', function () use ($cid, $i1, $i2, &$gid) {
    $gid = create_customer_goods($cid, '2026-11-12', [['item_id' => $i1, 'qty' => 2, 'rate' => 450], ['item_id' => $i2, 'qty' => 1, 'rate' => 50]], 'exchange', 1);
    $g = one("SELECT * FROM customer_goods WHERE id = ?", [$gid]);
    eq((float) $g['total'], 950.0, 'total');
    ok(preg_match('#^GR/\d{2}-\d{2}/0001$#', $g['entry_no']) === 1, 'entry no ' . $g['entry_no']);
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i1]), 2.0, 'battery stock');
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i2]), 4.0, 'tyre stock');
    eq(customer_balance($cid), 1050.0, 'balance');
    eq((int) scalar("SELECT COUNT(*) FROM stock_movements WHERE ref_type = 'customer_goods' AND ref_id = ?", [$gid]), 2, 'movements');
});

test('second entry gets the next number', function () use ($cid, $i2) {
    $g2 = create_customer_goods($cid, '2026-11-13', [['item_id' => $i2, 'qty' => 1, 'rate' => 0]], null, 1);
    ok(str_ends_with((string) scalar("SELECT entry_no FROM customer_goods WHERE id = ?", [$g2]), '/0002'));
    delete_customer_goods($g2);
});

test('empty / zero-qty entry is refused and nothing is saved', function () use ($cid, $i1) {
    $before = (int) scalar("SELECT COUNT(*) FROM customer_goods");
    try { create_customer_goods($cid, '2026-11-12', [['item_id' => $i1, 'qty' => 0, 'rate' => 10]], null, 1); throw new Exception('no error'); }
    catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'at least one'), $e->getMessage()); }
    eq((int) scalar("SELECT COUNT(*) FROM customer_goods"), $before);
});

test('statement shows the goods as a credit with the items', function () use ($cid) {
    $L = customer_ledger($cid, '', '');
    $g = array_values(array_filter($L['rows'], fn($r) => $r['type'] === 'goods'));
    eq(count($g), 1);
    eq($g[0]['credit'], 950.0);
    ok(str_contains($g[0]['particulars'], 'OLD BATTERY ×2') && str_contains($g[0]['particulars'], 'SCRAP TYRE'), $g[0]['particulars']);
    eq($L['closing'], 1050.0, 'closing');
    // opening balance of a later period counts the goods
    eq(customer_ledger($cid, '2026-11-13', '')['opening'], 1050.0, 'opening after goods');
});

test('statement PDF builds with goods rows', function () use ($cid) {
    $pdf = customer_statement_pdf_bytes(customer_ledger($cid, '', ''));
    ok(str_starts_with($pdf, '%PDF'), 'not a pdf');
});

test('timeline (WhatsApp image) lists goods as received', function () use ($cid) {
    $t = customer_timeline($cid, '2026-11-12', '2026-11-12');
    eq(count($t['events']), 1);
    eq($t['events'][0]['kind'], 'received');
    ok(str_starts_with($t['events'][0]['note'], 'Goods:'), $t['events'][0]['note']);
});

test('money paid to the customer is a debit', function () use ($cid) {
    insert('customer_payments', ['customer_id' => $cid, 'amount' => -300, 'mode' => 'Cash', 'paid_on' => '2026-11-14', 'created_by' => 1]);
    eq(customer_balance($cid), 1350.0);
    $L = customer_ledger($cid, '', '');
    $p = array_values(array_filter($L['rows'], fn($r) => $r['type'] === 'payment'));
    eq($p[0]['debit'], 300.0);
    ok(str_starts_with($p[0]['particulars'], 'Paid to customer'), $p[0]['particulars']);
});

test('deleting a received amount restores the bill status and balance', function () use ($cid, $inv) {
    $pid = insert('customer_payments', ['customer_id' => $cid, 'invoice_id' => $inv, 'amount' => 2000, 'mode' => 'UPI', 'paid_on' => '2026-11-15', 'created_by' => 1]);
    refresh_invoice_status($inv);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'paid');
    q("DELETE FROM customer_payments WHERE id = ?", [$pid]);   // same steps as customers/view.php action=delete_payment
    refresh_invoice_status($inv);
    eq(scalar("SELECT status FROM invoices WHERE id = ?", [$inv]), 'unpaid');
    eq(customer_balance($cid), 1350.0);
});

test('editing a goods entry moves stock only by the difference and updates the credit', function () use ($cid, &$gid, $i1, $i2) {
    $movesBefore = (int) scalar("SELECT COUNT(*) FROM stock_movements");
    // battery 2 -> 3 at a new rate, tyre removed, new date + note
    update_customer_goods($gid, '2026-11-11', [['item_id' => $i1, 'qty' => 3, 'rate' => 400]], 'edited');
    $g = one("SELECT * FROM customer_goods WHERE id = ?", [$gid]);
    eq((float) $g['total'], 1200.0, 'total');
    eq($g['entry_date'], '2026-11-11', 'date');
    eq($g['note'], 'edited', 'note');
    ok(str_ends_with($g['entry_no'], '/0001'), 'entry no kept');
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i1]), 3.0, 'battery stock');
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i2]), 3.0, 'tyre back out');
    eq((int) scalar("SELECT COUNT(*) FROM stock_movements") - $movesBefore, 2, 'one movement per changed product');
    eq((int) scalar("SELECT COUNT(*) FROM customer_goods_items WHERE goods_id = ?", [$gid]), 1, 'lines');
    eq(customer_balance($cid), 1350.0 + 950.0 - 1200.0, 'balance');   // was 1350 with 950 goods credit
    // same lines again -> no stock movement
    $m = (int) scalar("SELECT COUNT(*) FROM stock_movements");
    update_customer_goods($gid, '2026-11-11', [['item_id' => $i1, 'qty' => 3, 'rate' => 400]], 'edited');
    eq((int) scalar("SELECT COUNT(*) FROM stock_movements"), $m, 'no-change edit moves nothing');
    // empty edit refused, entry unchanged
    try { update_customer_goods($gid, '2026-11-11', [], null); throw new Exception('no error'); } catch (RuntimeException $e) {}
    eq((float) scalar("SELECT total FROM customer_goods WHERE id = ?", [$gid]), 1200.0, 'unchanged after refused edit');
});

test('deleting a goods entry takes the stock back out and removes the credit', function () use ($cid, &$gid, $i1, $i2) {
    delete_customer_goods($gid);
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i1]), 0.0);
    eq((float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$i2]), 3.0);
    eq((int) scalar("SELECT COUNT(*) FROM customer_goods_items WHERE goods_id = ?", [$gid]), 0);
    eq(customer_balance($cid), 2300.0);
});

test('save as new price from a bill line (incl. GST / before GST, retail / dealer)', function () use ($i1) {
    // typed 590 incl. 18% GST -> stored 500 before GST
    $r = save_item_price_from_bill($i1, 'retail', 590, true);
    eq(round((float) scalar("SELECT sale_price FROM items WHERE id = ?", [$i1]), 2), 500.0, 'retail before GST');
    eq($r[2], 590.0, 'reported incl. GST');
    // typed before GST (Rates incl. GST off) -> stored as typed
    save_item_price_from_bill($i1, 'dealer', 450, false);
    eq((float) scalar("SELECT dealer_price FROM items WHERE id = ?", [$i1]), 450.0, 'dealer');
    eq((float) scalar("SELECT sale_price FROM items WHERE id = ?", [$i1]), 500.0, 'retail untouched');
    ok(save_item_price_from_bill($i1, 'retail', 590, true) === null, 'same price -> no change');
    ok(save_item_price_from_bill($i1, 'retail', 0, true) === null, 'zero ignored');
});

test('supplier purchase with a new price leaves an unseen notification', function () use ($i1) {
    $sup = insert('suppliers', ['name' => 'TEST SUPPLIER', 'active' => 1]);
    q("UPDATE items SET purchase_price = 300, sale_price = 400 WHERE id = ?", [$i1]);
    q("DELETE FROM item_price_changes");
    $buy = fn($rate, $sell = 0) => (function () use ($sup, $i1, $rate, $sell) {
        db()->beginTransaction();
        $pid = create_purchase(['supplier_id' => $sup, 'bill_no' => 'S-' . $rate, 'bill_date' => '2026-11-16',
            'lines' => [['pn' => 'x', 'name' => 'OLD BATTERY', 'qty' => 1, 'rate' => $rate, 'gst' => 18, 'sell' => $sell, 'item_id' => $i1]]], 1, false);
        db()->commit();
        return $pid;
    })();
    $buy(300);   // same price: nothing to tell
    eq(count(unseen_price_changes()), 0, 'same price');
    $pid = $buy(320, 450);
    $u = unseen_price_changes($i1);
    eq(count($u), 2, 'purchase + retail changed');
    $f = array_column($u, null, 'field');
    eq((float) $f['purchase_price']['old_value'], 300.0); eq((float) $f['purchase_price']['new_value'], 320.0);
    eq((int) $f['purchase_price']['ref_id'], $pid); eq($f['purchase_price']['supplier_name'], 'TEST SUPPLIER');
    $h = price_alert_html($i1);
    ok(str_contains($h, 'New price from supplier') && str_contains($h, 'TEST SUPPLIER') && str_contains($h, '+6.7%'), 'alert html');
    ok(str_contains(price_alert_html(), '1 product got a new price'), 'list banner');
    eq(price_alert_html(999999), '', 'other product: no alert');
    q("UPDATE item_price_changes SET seen_at = NOW() WHERE item_id = ?", [$i1]);   // = items/price_seen.php
    eq(price_alert_html($i1), '', 'seen -> gone');
});

test('price saved from a bill is logged in history but not as a notification', function () use ($i1) {
    save_item_price_from_bill($i1, 'retail', 600, false, 77);
    $c = one("SELECT * FROM item_price_changes ORDER BY id DESC LIMIT 1");
    eq($c['source'], 'bill'); eq((int) $c['ref_id'], 77); ok($c['seen_at'] !== null, 'seen');
    eq(count(unseen_price_changes()), 0);
});

test('roles: every privilege allowed unless switched off; staff keeps the old admin-only limits', function () {
    $staff = (int) scalar("SELECT id FROM roles WHERE slug = 'staff'");
    ok($staff > 0, 'staff role seeded');
    // every privilege the code checks must be in the catalogue (the count grows with each new module, so no fixed number)
    foreach (['bills.edit', 'site.manage', 'stock.free', 'creditnotes.create', 'books.view', 'purchases.orders', 'stock.godowns', 'reports.pnl'] as $perm)
        ok(scalar("SELECT 1 FROM permissions WHERE perm = ?", [$perm]), "catalogue has $perm");
    ok(isset(role_denied('staff')['bills.delete']) && isset(role_denied('staff')['bills.edit']) && isset(role_denied('staff')['settings.view']), 'staff limits');
    ok(!isset(role_denied('staff')['bills.quick']), 'staff can bill');
    ok(isset(role_denied('staff')['site.manage']), 'staff may not change the website');
    eq(page_perm('admin/site/index.php'), 'site.manage');
    eq(page_perm('admin/index.php'), 'dashboard.view');
    eq(role_denied('admin'), [], 'admin: everything');
    // a new role: nothing stored = everything allowed
    $rid = insert('roles', ['slug' => 'cashier', 'name' => 'Cashier']);
    eq(role_denied('cashier'), [], 'new role allowed');
});

test('roles: switching off works, admin can never lose "Users, roles & privileges"', function () {
    $admin = (int) scalar("SELECT id FROM roles WHERE slug = 'admin'");
    q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, 'bills.delete', 0), (?, 'settings.users', 0)", [$admin, $admin]);
    eq(role_denied('admin', true), ['bills.delete' => true], 'bills.delete off, settings.users stays on');
    ok(!can('bills.delete') && can('settings.users') && can('bills.quick'), 'can() for the signed-in admin');
    q("DELETE FROM role_permissions WHERE role_id = ?", [$admin]);
    role_denied('admin', true);
    ok(can('bills.delete'), 'allowed again');
});

test('page privileges: each page maps to its privilege', function () {
    eq(page_perm('admin/invoices/view.php'), 'bills.view');
    eq(page_perm('admin/invoices/pdf.php'), 'bills.view');
    eq(page_perm('admin/items/adjust.php'), 'items.adjust');
    eq(page_perm('admin/settings/roles.php'), 'settings.users');
    eq(page_perm('admin/reports/gst_export.php'), 'reports.gst');
    ok(page_perm('admin/api/item_search.php') === null, 'helpers need only a login');
});

test('editing a customer updates name / phone on their bills and quotations that still show the old ones', function () {
    require_once __DIR__ . '/../includes/customer_sync.php';
    $cid = insert('customers', ['name' => 'Sankili', 'phone' => '+9177708994810', 'opening_balance' => 0, 'active' => 1]);
    $mk = fn($no, $name, $phone) => insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'gst', 'invoice_date' => '2026-11-15', 'customer_id' => $cid,
        'customer_name' => $name, 'customer_phone' => $phone, 'subtotal' => 10, 'total' => 10, 'paid_amount' => 10, 'status' => 'paid']);
    $b1 = $mk('S/1', 'Sankili', '+9177708994810');          // follows the customer
    $b2 = $mk('S/2', 'SANKILI', null);                       // old upper-case copy, no phone
    $b3 = $mk('S/3', 'Other Buyer', '9000000009');           // deliberately another name: untouched
    $q1 = insert('quotations', ['quote_no' => 'SQ/1', 'quote_date' => '2026-11-15', 'customer_id' => $cid, 'customer_name' => 'Sankili', 'customer_phone' => '+9177708994810']);
    // a saved PDF of a followed bill is removed (rebuilt on demand)
    require_once __DIR__ . '/../includes/invoice_pdf.php';
    $pdf = invoice_pdf_path(one("SELECT * FROM invoices WHERE id = ?", [$b1]));
    @mkdir(dirname($pdf), 0777, true); file_put_contents($pdf, 'x');

    $old = one("SELECT * FROM customers WHERE id = ?", [$cid]);
    $new = ['name' => 'Sankili Motors', 'phone' => '+917708994810'];
    update('customers', $new, 'id = :id', ['id' => $cid]);
    eq(sync_customer_to_bills($cid, $old, $new), ['bills' => 2, 'quotes' => 1]);
    $r = fn($id) => one("SELECT customer_name n, customer_phone p FROM invoices WHERE id = ?", [$id]);
    eq($r($b1), ['n' => 'Sankili Motors', 'p' => '+917708994810']);
    eq($r($b2), ['n' => 'Sankili Motors', 'p' => '+917708994810']);
    eq($r($b3), ['n' => 'Other Buyer', 'p' => '9000000009']);
    eq(one("SELECT customer_name n, customer_phone p FROM quotations WHERE id = ?", [$q1]), ['n' => 'Sankili Motors', 'p' => '+917708994810']);
    ok(!is_file($pdf), 'old saved PDF removed');
    eq(sync_customer_to_bills($cid, $new, $new), ['bills' => 0, 'quotes' => 0], 'nothing changed = nothing touched');
});

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
