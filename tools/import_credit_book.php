<?php
/**
 * Import a customer's credit book (Excel export: Date | Notes | Payment | Credit | Balance) onto a NEW customer's account.
 * See includes/credit_book.php for what is created.
 *
 *   php tools/import_credit_book.php --file=bills/bala.xlsx [--name="…"] [--phone=…] [--address="…"] [--day-bill] [--dry-run]
 *
 * --name / --phone default to the "Customer:" / "Mobile:" lines of the sheet.
 * --day-bill marks the customer "Bill under DIRECT CUSTOMERS day bill" for future GST bills.
 */
if (PHP_SAPI !== 'cli') exit("CLI only\n");
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/credit_book.php';

$o = getopt('', ['file:', 'name:', 'phone:', 'address:', 'day-bill', 'dry-run']);
if (empty($o['file'])) { fwrite(STDERR, "Usage: php tools/import_credit_book.php --file=book.xlsx [--name=] [--phone=] [--address=] [--day-bill] [--dry-run]\n"); exit(2); }

try {
    $book = credit_book_read($o['file']);
    $name = trim($o['name'] ?? $book['name']);
    $phone = preg_replace('/\D+/', '', $o['phone'] ?? $book['mobile']);
    if ($name === '') throw new CreditBookError('No customer name in the sheet — pass --name');
    $cust = ['name' => $name, 'phone' => $phone ?: null, 'whatsapp' => $phone ?: null, 'customer_type' => 'retail',
             'day_bill' => isset($o['day-bill']) ? 1 : 0, 'address' => trim($o['address'] ?? '') ?: null];
    $first = $book['entries'][0]['date']; $last = end($book['entries'])['date'];
    printf("Sheet: %s, %s · %d entries %s → %s · balance owed %.2f\n", $name, $phone ?: '-', count($book['entries']), $first, $last, $book['balance']);
    $s = credit_book_import($book, $cust, 1, isset($o['dry-run']), basename($o['file']));
    printf("%s customer #%d: %d receipts (%d lines, ₹%.2f) · %d payments (%d rows, ₹%.2f) · balance ₹%.2f · %d receipts still due\n",
        isset($o['dry-run']) ? 'DRY RUN — would create' : 'Created', $s['customer_id'], $s['receipts'], $s['lines'], $s['sales'],
        $s['payments'], $s['payment_rows'], $s['received'], $s['balance'], $s['unpaid_receipts']);
} catch (CreditBookError $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
