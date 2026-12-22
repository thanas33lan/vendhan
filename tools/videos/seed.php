<?php
/**
 * How to use videos: a throwaway database with made-up shop data for the recordings (tools/videos/README.md).
 * php tools/videos/seed.php <site copy root> <database name>   — never the shop's own database.
 */
[$root, $db] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!is_file("$root/config/config.php") || !preg_match('/^vendhan_video\w*$/', $db)) { fwrite(STDERR, "usage: seed.php <site copy> vendhan_video…\n"); exit(1); }
define('DB_NAME', $db);
$_SERVER['DOCUMENT_ROOT'] = $root;
require "$root/config/config.php";
$r = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r->exec("DROP DATABASE IF EXISTS `$db`"); $r->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4"); $r->exec("USE `$db`");
$r->exec(file_get_contents("$root/config/schema.sql"));
require "$root/includes/functions.php";

save_setting('company_name', 'Demo Auto Spares');
save_setting('company_address', "12 Main Road\nMadurai 625001");
$pw = getenv('VIDEO_PW') ?: bin2hex(random_bytes(8));   // record.js signs the app in with it (test database only)
insert('users', ['name' => 'Owner', 'username' => 'owner', 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
insert('users', ['name' => 'Karthik', 'username' => 'karthik', 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'role' => 'staff']);

$cust = [];
foreach ([['Ravi Motors', '9876543210'], ['Kumar Auto Works', '9876501234'], ['Selvam Two Wheelers', '9840012345'], ['Anbu Garage', '9790011223'], ['Lakshmi Service Centre', '9894455667']] as [$n, $p])
    $cust[] = insert('customers', ['name' => $n, 'phone' => $p]);
$sup = [];
foreach ([['Sri Ganesh Traders', '9123456780'], ['Velan Distributors', '9442211334']] as [$n, $p]) $sup[] = insert('suppliers', ['name' => $n, 'phone' => $p]);

$items = [];
foreach ([['BRAKE SHOE SPLENDOR', 'HERO', 'BRAKE', 180, 260, 40], ['CLUTCH PLATE PULSAR 150', 'BAJAJ', 'CLUTCH', 420, 590, 12], ['ENGINE OIL 1L 20W40', 'CASTROL', 'OIL', 310, 395, 60],
          ['SPARK PLUG ACTIVA', 'NGK', 'ENGINE', 95, 140, 3], ['CHAIN SPROCKET KIT SHINE', 'ROLON', 'TRANSMISSION', 780, 1050, 8], ['AIR FILTER APACHE', 'TVS', 'FILTER', 120, 175, 0]] as $n => [$name, $brand, $cat, $buy, $sale, $qty])
    $items[] = [insert('items', ['part_number' => 'DEM' . str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT), 'item_no' => $n + 1, 'name' => $name, 'brand' => $brand, 'category' => $cat, 'hsn_code' => '87141090',
        'gst_rate' => 18, 'purchase_price' => $buy, 'sale_price' => $sale, 'stock_qty' => $qty, 'reorder_level' => 5, 'supplier_id' => $sup[$n % 2]]), $name, $sale];

// a few bills over the last days: some paid, some on credit (balances to collect)
$no = 100;
foreach ([[0, 0, 4, 1.0], [1, 1, 2, 0], [2, 2, 3, 0.5], [3, 0, 6, 0], [4, 4, 1, 0.4], [0, 3, 2, 0], [2, 1, 1, 1.0]] as $d => [$ci, $ii, $qty, $paidPart]) {
    [$iid, $name, $rate] = $items[$ii];
    $tax = $qty * $rate; $g = round($tax * 0.09, 2); $tot = round($tax + 2 * $g);
    $paid = round($tot * $paidPart);
    $inv = insert('invoices', ['invoice_no' => '2026-27/' . (++$no), 'invoice_type' => 'gst', 'customer_id' => $cust[$ci], 'customer_name' => scalar('SELECT name FROM customers WHERE id = ?', [$cust[$ci]]),
        'invoice_date' => date('Y-m-d', strtotime('-' . (6 - $d) . ' days')), 'subtotal' => $tax, 'taxable_value' => $tax, 'cgst' => $g, 'sgst' => $g, 'round_off' => round($tot - $tax - 2 * $g, 2),
        'total' => $tot, 'paid_amount' => $paid, 'payment_mode' => $paid ? 'UPI' : 'Credit', 'status' => $paid >= $tot ? 'paid' : ($paid ? 'partial' : 'unpaid'), 'created_by' => 1]);
    insert('invoice_items', ['invoice_id' => $inv, 'item_id' => $iid, 'part_number' => 'DEM' . str_pad((string) ($ii + 1), 4, '0', STR_PAD_LEFT), 'description' => $name, 'hsn_code' => '87141090',
        'qty' => $qty, 'rate' => $rate, 'gst_rate' => 18, 'taxable_amount' => $tax, 'cgst' => $g, 'sgst' => $g, 'amount' => $tot]);
}
// reminders: a cheque to collect, a payment to make, a to-do
insert('task_reminders', ['kind' => 'cheque', 'title' => 'Cheque to collect', 'customer_id' => $cust[1], 'amount' => 2950, 'cheque_no' => '004512', 'bank_name' => 'Indian Bank', 'due_date' => date('Y-m-d'), 'created_by' => 1]);
insert('task_reminders', ['kind' => 'payment', 'title' => 'Pay supplier', 'supplier_id' => $sup[0], 'amount' => 8400, 'due_date' => date('Y-m-d', strtotime('+1 day')), 'created_by' => 1]);
insert('task_reminders', ['kind' => 'task', 'title' => 'Order engine oil', 'due_date' => date('Y-m-d'), 'created_by' => 1]);
echo "seeded $db\n";
