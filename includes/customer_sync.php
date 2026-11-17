<?php
/**
 * Keep bills in step with the customer record.
 *
 * Bills and quotations store a copy of the customer's name and phone (invoices.customer_name / customer_phone) taken
 * when they were made. When a customer's name or phone is edited, sync_customer_to_bills() carries the change into the
 * bills and quotations that still show the customer's PREVIOUS name (compared without case). A bill deliberately saved
 * under a different name for that customer is left alone. Phone: updated where the bill had the old phone or none.
 *
 * Saved bill PDFs of updated bills are deleted (their file name contains the customer name); invoice_pdf_saved()
 * rebuilds them the next time the bill is opened, printed or shared. The bill's updated_at moves forward on its own.
 */
require_once __DIR__ . '/db.php';

/** @return array{bills:int, quotes:int} how many bills / quotations were updated */
function sync_customer_to_bills(int $customerId, array $old, array $new): array
{
    $oldName = trim((string) ($old['name'] ?? ''));
    $newName = trim((string) ($new['name'] ?? ''));
    $oldPhone = trim((string) ($old['phone'] ?? ''));
    $newPhone = trim((string) ($new['phone'] ?? ''));
    $out = ['bills' => 0, 'quotes' => 0];
    if ($newName === '' || ($oldName === $newName && $oldPhone === $newPhone)) return $out;

    $follows = fn(array $r) => strcasecmp(trim((string) $r['customer_name']), $oldName) === 0
                            || strcasecmp(trim((string) $r['customer_name']), $newName) === 0;
    $phoneFor = function (array $r) use ($oldPhone, $newPhone): ?string {
        $p = trim((string) $r['customer_phone']);
        return ($p === '' || $p === $oldPhone) ? ($newPhone !== '' ? $newPhone : null) : $p;
    };

    foreach (all("SELECT * FROM invoices WHERE customer_id = ?", [$customerId]) as $inv) {
        if (!$follows($inv)) continue;
        $phone = $phoneFor($inv);
        if ($inv['customer_name'] === $newName && (string) $inv['customer_phone'] === (string) $phone) continue;
        delete_saved_bill_pdfs($inv);
        q("UPDATE invoices SET customer_name = ?, customer_phone = ? WHERE id = ?", [$newName, $phone, $inv['id']]);
        $out['bills']++;
    }
    // merged day bills print the DIRECT CUSTOMERS record's name: clear their saved PDFs (file names hold the old name)
    require_once __DIR__ . '/day_bill.php';
    $isDirect = strcasecmp($oldName, 'DIRECT CUSTOMERS') === 0 && !(int) setting('direct_customer_id', 0);
    if ($isDirect) save_setting('direct_customer_id', $customerId);   // found by name until now: keep day bills on this customer after a rename
    if ($oldName !== $newName && ($isDirect || $customerId === (int) direct_customer_id())) {
        require_once __DIR__ . '/invoice_pdf.php';
        foreach (all("SELECT invoice_no, bill_date FROM day_bills WHERE status = 'closed'") as $db) {
            foreach ([$oldName, $newName] as $nm) {
                $f = invoice_pdf_path(['customer_name' => $nm, 'invoice_date' => $db['bill_date'], 'invoice_no' => $db['invoice_no']]);
                if (is_file($f)) @unlink($f);
            }
        }
    }
    foreach (all("SELECT * FROM quotations WHERE customer_id = ?", [$customerId]) as $qt) {
        if (!$follows($qt)) continue;
        $phone = $phoneFor($qt);
        if ($qt['customer_name'] === $newName && (string) $qt['customer_phone'] === (string) $phone) continue;
        q("UPDATE quotations SET customer_name = ?, customer_phone = ? WHERE id = ?", [$newName, $phone, $qt['id']]);
        $out['quotes']++;
    }
    return $out;
}

/** Remove a bill's saved A4 PDF and receipt PDF (they are rebuilt on demand). */
function delete_saved_bill_pdfs(array $inv): void
{
    require_once __DIR__ . '/invoice_pdf.php';
    require_once __DIR__ . '/receipt_pdf.php';
    foreach ([invoice_pdf_path($inv), receipt_pdf_path($inv)] as $f) {
        if (is_file($f)) @unlink($f);
    }
}
