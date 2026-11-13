<?php
/**
 * One-time: turn an existing DIRECT CUSTOMERS GST bill into the day bill of its date.
 * The bill becomes receipt <no>A and <no> becomes that day's (open) day bill; later direct sales that day join as B, C …
 *
 *   php tools/convert_to_day_bill.php VEN2026-27/26            (live DB)
 *   php tools/convert_to_day_bill.php VEN2026-27/26 --db=NAME  (rehearse on a copy)
 */
foreach ($argv as $a) if (str_starts_with($a, '--db=')) define('DB_NAME', substr($a, 5));
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/day_bill.php';

$no = $argv[1] ?? '';
$inv = one("SELECT * FROM invoices WHERE invoice_no = ?", [$no]);
if (!$inv) { fwrite(STDERR, "Bill $no not found\n"); exit(1); }
if ($inv['day_bill_id']) { fwrite(STDERR, "$no is already a receipt of a day bill\n"); exit(1); }
if ((int) $inv['customer_id'] !== direct_customer_id() || $inv['invoice_type'] !== 'gst') { fwrite(STDERR, "$no is not a GST bill for DIRECT CUSTOMERS\n"); exit(1); }
if (scalar("SELECT 1 FROM day_bills WHERE bill_date = ? AND status = 'open'", [$inv['invoice_date']])) { fwrite(STDERR, "There is already an open day bill for {$inv['invoice_date']}\n"); exit(1); }

$pdo = db();
$pdo->beginTransaction();
try {
    $dayId = insert('day_bills', ['invoice_no' => $no, 'bill_date' => $inv['invoice_date'], 'status' => 'open', 'next_seq' => 2, 'created_by' => $inv['created_by']]);
    // free the plain number first (invoice_no is UNIQUE in both tables only per table, but keep it clean)
    $rno = $no . receipt_suffix(1);
    q("UPDATE invoices SET invoice_no = ?, day_bill_id = ? WHERE id = ?", [$rno, $dayId, $inv['id']]);
    q("UPDATE stock_movements SET note = REPLACE(note, ?, ?) WHERE ref_type = 'invoice' AND ref_id = ?", ["Bill $no", "Bill $rno", $inv['id']]);
    q("UPDATE customer_payments SET note = REPLACE(note, ?, ?) WHERE invoice_id = ?", ["Against $no", "Against $rno", $inv['id']]);
    q("UPDATE service_reminders SET note = REPLACE(note, ?, ?) WHERE invoice_id = ?", ["bill $no", "bill $rno", $inv['id']]);
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    throw $e;
}
@unlink(invoice_pdf_path($inv));   // the old GST bill PDF of $no; the day bill PDF takes its place when the day is closed
echo "$no is now the open day bill of {$inv['invoice_date']}; the sale is receipt $rno.\n";
