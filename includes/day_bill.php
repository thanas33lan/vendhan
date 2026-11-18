<?php
/**
 * Day bills for DIRECT CUSTOMERS (retail walk-ins).
 *
 * Every GST sale to the "DIRECT CUSTOMERS" customer is a RECEIPT numbered from that day's bill number with a letter:
 * VEN2026-27/26A, 26B, 26C … (after Z: AA, AB …). The plain number VEN2026-27/26 is reserved for the DAY BILL —
 * one GST tax invoice that merges every receipt of the day. Bills for other customers meanwhile take the next number (27 …).
 *
 * A day bill is "open" while receipts are added. It is closed with the "Close day" button, or automatically the first
 * time a bill is made on a later date. A direct sale after closing starts a new day bill (new number) for that date.
 *
 * Receipts are ordinary rows in `invoices` (with day_bill_id), so stock, payments, sales and GST reports count them as
 * usual; the day bill itself (`day_bills`) is the merged printout of those rows — it is never counted twice.
 *
 * Customers marked "day bill" (customers.day_bill, only without a GSTIN) are billed the same way: their GST bills become
 * receipts of the day bill, but the receipt keeps the customer's own id and name, so its dues and payments show on that
 * customer's ledger. The merged day bill still prints as DIRECT CUSTOMERS (B2C).
 */

require_once APP_ROOT . '/includes/invoice_pdf.php';

/** Customer id of "DIRECT CUSTOMERS" (setting direct_customer_id, else found by name), or 0. */
function direct_customer_id(): int
{
    $id = (int) setting('direct_customer_id', 0);
    if ($id && scalar("SELECT 1 FROM customers WHERE id = ?", [$id])) return $id;
    return (int) scalar("SELECT id FROM customers WHERE UPPER(TRIM(name)) = 'DIRECT CUSTOMERS' ORDER BY id LIMIT 1");
}

/** A GST sale that becomes a receipt of the day bill: DIRECT CUSTOMERS, or a customer marked "day bill" (no GSTIN). */
function is_direct_sale(?int $customerId, string $invoiceType): bool
{
    if ($invoiceType !== 'gst' || !$customerId) return false;
    if ($customerId === direct_customer_id()) return true;
    return (bool) scalar("SELECT 1 FROM customers WHERE id = ? AND day_bill = 1 AND (gstin IS NULL OR TRIM(gstin) = '')", [$customerId]);
}

/** 1 -> A, 26 -> Z, 27 -> AA, 28 -> AB … */
function receipt_suffix(int $n): string
{
    $s = '';
    for (; $n > 0; $n = intdiv($n - 1, 26)) $s = chr(65 + ($n - 1) % 26) . $s;
    return $s;
}

/**
 * Open day bill for $date (locked for this transaction), creating it — and so reserving the next GST bill number —
 * when there is none. Call inside a transaction.
 */
function open_day_bill(string $date, int $userId = null): array
{
    $db = one("SELECT * FROM day_bills WHERE bill_date = ? AND status = 'open' ORDER BY id DESC LIMIT 1 FOR UPDATE", [$date]);
    if ($db) return $db;
    $no = next_invoice_no(setting('invoice_prefix', 'VEN'), $date);
    $id = insert('day_bills', ['invoice_no' => $no, 'bill_date' => $date, 'status' => 'open', 'next_seq' => 1, 'created_by' => $userId]);
    return one("SELECT * FROM day_bills WHERE id = ? FOR UPDATE", [$id]);
}

/** Take the next receipt number of an open day bill: VEN2026-27/26A, 26B … */
function next_receipt_no(array $dayBill): string
{
    $seq = (int) scalar("SELECT next_seq FROM day_bills WHERE id = ? FOR UPDATE", [$dayBill['id']]);
    q("UPDATE day_bills SET next_seq = next_seq + 1 WHERE id = ?", [$dayBill['id']]);
    return $dayBill['invoice_no'] . receipt_suffix($seq);
}

/** Close open day bills dated before $today (the "forgot to close" catch-up). Returns how many were closed. */
function close_stale_day_bills(string $today, int $userId = null): int
{
    $n = 0;
    foreach (all("SELECT id FROM day_bills WHERE status = 'open' AND bill_date < ?", [$today]) as $d) {
        close_day_bill((int) $d['id'], $userId, true);
        $n++;
    }
    return $n;
}

/** Close a day bill: no more receipts join it; its GST invoice PDF is saved. A day with no receipts left is 'void'. */
function close_day_bill(int $id, int $userId = null, bool $auto = false): string
{
    $db = one("SELECT * FROM day_bills WHERE id = ?", [$id]);
    if (!$db || $db['status'] !== 'open') return $db['status'] ?? 'missing';
    $count = (int) scalar("SELECT COUNT(*) FROM invoices WHERE day_bill_id = ?", [$id]);
    $status = $count ? 'closed' : 'void';
    q("UPDATE day_bills SET status = ?, closed_at = NOW(), closed_by = ?, auto_closed = ? WHERE id = ? AND status = 'open'",
        [$status, $userId, $auto ? 1 : 0, $id]);
    if ($status === 'closed') {
        try { save_day_bill_pdf($id); } catch (Throwable $e) { error_log('Day bill PDF save failed: ' . $e->getMessage()); }
    }
    return $status;
}

/** Receipts of a day bill, oldest first. */
function day_bill_receipts(int $id): array
{
    return all("SELECT * FROM invoices WHERE day_bill_id = ? ORDER BY id", [$id]);
}

/**
 * [invoice-like row, merged lines, customer] for printing a day bill with the GST invoice template.
 * Lines of the same item at the same rate / GST % / HSN are merged (quantities and amounts added up).
 */
function day_bill_pdf_data(int $id): array
{
    $db = one("SELECT * FROM day_bills WHERE id = ?", [$id]);
    if (!$db) throw new RuntimeException("Day bill $id not found");
    $rec = day_bill_receipts($id);
    $sum = fn($k) => round(array_sum(array_map(fn($r) => (float) $r[$k], $rec)), 2);
    $cust = direct_customer_id() ? one("SELECT * FROM customers WHERE id = ?", [direct_customer_id()]) : null;
    $nos = array_column($rec, 'invoice_no');
    $first = $nos ? substr($nos[0], strlen($db['invoice_no'])) : '';
    $last  = $nos ? substr(end($nos), strlen($db['invoice_no'])) : '';
    $inv = [
        'id' => 0, 'invoice_no' => $db['invoice_no'], 'invoice_type' => 'gst', 'invoice_date' => $db['bill_date'], 'order_date' => null,
        'customer_id' => $cust['id'] ?? null, 'customer_name' => $cust['name'] ?? 'DIRECT CUSTOMERS', 'customer_phone' => null,
        'is_interstate' => 0, 'prices_include_gst' => 0,
        'subtotal' => $sum('subtotal'), 'discount' => $sum('discount'), 'taxable_value' => $sum('taxable_value'),
        'cgst' => $sum('cgst'), 'sgst' => $sum('sgst'), 'igst' => $sum('igst'), 'round_off' => $sum('round_off'), 'total' => $sum('total'),
        // dues of a receipt are tracked on that customer's ledger, so the merged B2C bill shows no balance
        'paid_amount' => $sum('total'), 'payment_mode' => '', 'status' => 'paid',
        'notes' => count($rec) . ' receipt' . (count($rec) === 1 ? '' : 's') . ($nos ? ' (' . $db['invoice_no'] . $first . ($last !== $first ? ' – ' . $last : '') . ')' : '')
                 . ' to direct customers on ' . date('d-M-Y', strtotime($db['bill_date'])) . '.'
                 . ($db['status'] === 'open' ? ' PROVISIONAL — the day is still open.' : ''),
        'created_at' => $db['created_at'], '_day_bill' => true,
    ];
    $lines = all("SELECT ii.*, i.unit FROM invoice_items ii JOIN invoices v ON v.id = ii.invoice_id LEFT JOIN items i ON i.id = ii.item_id
                  WHERE v.day_bill_id = ? ORDER BY ii.id", [$id]);
    $merged = [];
    foreach ($lines as $l) {
        $k = implode('|', [$l['item_id'] ?? '', $l['description'], $l['hsn_code'] ?? '', (string) round((float) $l['rate'], 2), (string) (float) $l['gst_rate']]);
        if (!isset($merged[$k])) { $merged[$k] = $l; continue; }
        foreach (['qty', 'discount', 'taxable_amount', 'cgst', 'sgst', 'igst', 'amount'] as $f) $merged[$k][$f] = round($merged[$k][$f] + $l[$f], $f === 'qty' ? 3 : 2);
    }
    return [$inv, array_values($merged), $cust];
}

function day_bill_pdf_path(int $id): string
{
    [$inv] = day_bill_pdf_data($id);
    return invoice_pdf_path($inv);
}

function save_day_bill_pdf(int $id): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $data = day_bill_pdf_data($id);
    $path = invoice_pdf_path($data[0]);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException("Cannot create folder $dir");
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, invoice_pdf_bytes_for($data)) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $path");
    }
    @chmod($path, 0664);
    return $path;
}

/**
 * [path, bytes] of a day bill's GST bill PDF. A closed day bill's saved file is reused (rebuilt if the template or
 * company settings changed); an open day is built on the fly as a provisional preview and never saved.
 */
function day_bill_pdf_bytes(int $id): array
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $db = one("SELECT * FROM day_bills WHERE id = ?", [$id]);
    $path = day_bill_pdf_path($id);
    if ($db['status'] !== 'closed') return [$path, invoice_pdf_bytes_for(day_bill_pdf_data($id))];
    try {
        $fresh = is_file($path) && filemtime($path) >= filemtime(APP_ROOT . '/includes/invoice_pdf.php')
            && filemtime($path) >= (int) setting('pdf_settings_ts', 0);
        if (!$fresh) $path = save_day_bill_pdf($id);
        return [$path, file_get_contents($path)];
    } catch (Throwable $e) {
        error_log('Day bill PDF save failed: ' . $e->getMessage());
        return [$path, invoice_pdf_bytes_for(day_bill_pdf_data($id))];
    }
}
