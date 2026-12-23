<?php
/** Cancel a bill: one set of rules for the website (bill → gear → Cancel Bill) and the app (delete_requests.php, kind 'bill'). */

/** Why this bill cannot be cancelled, or null. */
function invoice_cancel_blocked(array $inv): ?string
{
    if (!empty($inv['account_only'])) return 'This entry is an opening balance, not a bill — it cannot be cancelled.';
    require_once __DIR__ . '/credit_notes.php';
    if (invoice_credit_notes((int) $inv['id'])) return 'This bill has sales returns (credit notes). Delete them first, then cancel the bill.';
    $db = $inv['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;
    if ($db && $db['status'] !== 'open')
        return 'Receipt ' . $inv['invoice_no'] . ' is part of the closed day bill ' . $db['invoice_no'] . ' (a GST invoice already made) — it cannot be cancelled.';
    return null;
}

/** Money paid extra with the bill: it stays on the customer's account when the bill goes. */
function invoice_extra_paid(array $inv): float
{
    return $inv['customer_id'] ? (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE customer_id = ? AND note = ?",
        [$inv['customer_id'], 'Extra paid with bill ' . $inv['invoice_no']]) : 0.0;
}

/**
 * Removes the bill and its payments; the goods come back into stock. Call it inside a transaction, and call
 * invoice_cancel_files() after the commit: the bill's PDF is deleted only then (a rollback cannot bring a file back).
 * A quotation / proforma made into this bill is open again; a challan is cancelled (its goods are back with this bill).
 */
function invoice_cancel(array $inv): void
{
    if ($why = invoice_cancel_blocked($inv)) throw new RuntimeException($why);
    $id = (int) $inv['id'];
    foreach (all("SELECT item_id, qty FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL", [$id]) as $li) {
        move_stock((int) $li['item_id'], (float) $li['qty'], 'sale_return', 'invoice', $id, 'Bill ' . $inv['invoice_no'] . ' cancelled');
    }
    require_once __DIR__ . '/stock_ops.php';
    remove_invoice_free($id);   // free goods given with the bill come back too
    require_once __DIR__ . '/serials.php';
    serials_release_invoice($id);   // battery … serials back in stock
    require_once __DIR__ . '/bill_files.php';
    bill_files_drop($id);           // its photos (warranty card …) go with it
    q("DELETE FROM invoice_items WHERE invoice_id = ?", [$id]);
    q("DELETE FROM customer_payments WHERE invoice_id = ?", [$id]);
    require_once __DIR__ . '/payment_files.php';
    payment_files_drop('customer');
    q("UPDATE quotations SET status = IF(doc_kind = 'challan', 'rejected', 'pending'), converted_invoice_id = NULL WHERE converted_invoice_id = ?", [$id]);
    q("DELETE FROM invoices WHERE id = ?", [$id]);
    invoice_cancel_files($inv);
}

/**
 * With a bill: its PDF is put on the waiting list. Without: the PDFs on the list are deleted (call it after the commit),
 * or, with $forget (after a rollback), the list is only emptied and the files stay.
 */
function invoice_cancel_files(?array $inv = null, bool $forget = false): void
{
    static $wait = [];
    if ($inv !== null) { $wait[] = $inv; return; }
    if (!$forget) {
        require_once __DIR__ . '/invoice_pdf.php';
        foreach ($wait as $w) delete_invoice_pdf($w);
    }
    $wait = [];
}
