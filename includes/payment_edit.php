<?php
/**
 * Change a saved payment (app 1.14+): a customer's received / paid-out amount (customer_payments) or a supplier payment
 * (supplier_payments) — amount, mode, date, note and the bill it is against. The direction (received / paid out) stays.
 * Bills and purchases it was or is now against are put right (status, paid amount). Privilege payments.edit
 * (migration V048, off for Staff); before V048 the "Delete received / paid amounts" privilege decides.
 */

function payments_can_edit(): bool
{
    static $known = null;
    if ($known === null) { try { $known = (bool) scalar("SELECT 1 FROM permissions WHERE perm = 'payments.edit'"); } catch (Throwable $e) { $known = false; } }
    return $known ? can('payments.edit') : can('payments.delete');
}

/** Why this customer payment can't be changed here, or ''. */
function customer_payment_locked(array $p): string
{
    require_once __DIR__ . '/credit_notes.php';
    if (credit_notes_ready() && ($cn = scalar("SELECT note_no FROM credit_notes WHERE refund_payment_id = ?", [$p['id']])))
        return 'This is the refund of sales return ' . $cn . ' — change that return instead.';
    if (!empty($p['account_only'])) return 'This entry came from the old credit book — change it on the website.';
    return '';
}

/** Why this supplier payment can't be changed here, or ''. */
function supplier_payment_locked(array $p): string
{
    if ($p['note'] === 'Paid with purchase entry') return 'This was paid with the purchase bill — edit the purchase to change it.';
    return '';
}

function payment_clean_input(array $d): array
{
    $amt = round((float) str_replace(',', '', (string) ($d['amount'] ?? '')), 2);
    if ($amt <= 0) throw new RuntimeException('Enter the amount.');
    $on = (string) ($d['paid_on'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !strtotime($on)) throw new RuntimeException('Pick the date.');
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    $mode = in_array($d['mode'] ?? '', ['Cash', 'UPI', 'Card', 'Bank', 'Cheque', 'Bank Transfer'], true) ? $d['mode'] : 'Cash';
    return [$amt, $on, $mode, mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
}

/** Change a customer payment. Returns the saved row. Throws RuntimeException with a message for the user. */
function customer_payment_update(int $id, array $d): array
{
    $p = one("SELECT * FROM customer_payments WHERE id = ?", [$id]);
    if (!$p) throw new RuntimeException('Payment not found.');
    if ($why = customer_payment_locked($p)) throw new RuntimeException($why);
    [$amt, $on, $mode, $note] = payment_clean_input($d);
    $out = (float) $p['amount'] < 0;   // money paid TO the customer stays a payment out
    $inv = $out ? null : ((int) ($d['invoice_id'] ?? 0) ?: null);
    if ($inv && !one("SELECT id FROM invoices WHERE id = ? AND customer_id = ?", [$inv, $p['customer_id']])) $inv = null;
    $time = substr((string) $p['created_at'], 11) ?: date('H:i:s');   // keep the time of day it was taken
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        update('customer_payments', ['amount' => $out ? -$amt : $amt, 'mode' => $mode, 'paid_on' => $on, 'note' => $note, 'invoice_id' => $inv,
                                     'created_at' => $on . ' ' . $time], 'id = :id', ['id' => $id]);
        foreach (array_unique(array_filter([(int) $p['invoice_id'], (int) $inv])) as $bid) {
            refresh_invoice_status($bid);
            q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$bid]);   // the saved bill PDF is rebuilt with the new due
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    return one("SELECT * FROM customer_payments WHERE id = ?", [$id]);
}

/** Change a supplier payment. Returns the saved row. */
function supplier_payment_update(int $id, array $d): array
{
    $p = one("SELECT * FROM supplier_payments WHERE id = ?", [$id]);
    if (!$p) throw new RuntimeException('Payment not found.');
    if ($why = supplier_payment_locked($p)) throw new RuntimeException($why);
    [$amt, $on, $mode, $note] = payment_clean_input($d);
    $in = (float) $p['amount'] < 0;   // money the supplier gave us stays money in (never against a bill)
    $pur = $in ? null : ((int) ($d['purchase_id'] ?? 0) ?: null);
    if ($pur && !one("SELECT id FROM purchases WHERE id = ? AND supplier_id = ?", [$pur, $p['supplier_id']])) $pur = null;
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        if ($p['purchase_id'] && (float) $p['amount'] > 0) q("UPDATE purchases SET paid_amount = GREATEST(0, paid_amount - ?) WHERE id = ?", [$p['amount'], $p['purchase_id']]);
        update('supplier_payments', ['amount' => $in ? -$amt : $amt, 'mode' => $mode, 'paid_on' => $on, 'note' => $note, 'purchase_id' => $pur], 'id = :id', ['id' => $id]);
        if ($pur) q("UPDATE purchases SET paid_amount = paid_amount + ? WHERE id = ?", [$amt, $pur]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    return one("SELECT * FROM supplier_payments WHERE id = ?", [$id]);
}
