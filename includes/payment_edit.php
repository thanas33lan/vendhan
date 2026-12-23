<?php
/**
 * Change a saved payment (app 1.14+): a customer's received / paid-out amount (customer_payments) or a supplier payment
 * (supplier_payments) — amount, mode, date, note and the bill it is against. The direction (received / paid out) stays.
 * Bills and purchases it was or is now against are put right (status, paid amount). Privilege payments.edit
 * (migration V048, off for Staff); before V048 the "Delete received / paid amounts" privilege decides.
 * Money taken while billing ("Paid at billing" in the ledger) is on the bill itself: bill_paid_info / bill_paid_update.
 */

require_once __DIR__ . '/customer_ledger.php';
require_once __DIR__ . '/books.php';   // the account of a payment (V072)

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
        if (isset($d['acc'])) pay_account_after('customer_payments', $id, $mode, $d['acc'], (int) (current_user()['id'] ?? 0), true);
        foreach (array_unique(array_filter([(int) $p['invoice_id'], (int) $inv])) as $bid) {
            refresh_invoice_status($bid);
            q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$bid]);   // the saved bill PDF is rebuilt with the new due
        }
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    return one("SELECT * FROM customer_payments WHERE id = ?", [$id]);
}

/** The "Paid at billing" entry of a bill, for its edit form; 'locked' = why it can't be changed. Null when there is no such bill of a customer. */
function bill_paid_info(int $invId): ?array
{
    $i = one("SELECT i.*, c.name cname FROM invoices i JOIN customers c ON c.id = i.customer_id WHERE i.id = ?", [$invId]);
    if (!$i) return null;
    require_once __DIR__ . '/credit_notes.php';
    require_once __DIR__ . '/day_bill.php';
    $cid = (int) $i['customer_id']; $paid = round((float) $i['paid_amount'], 2);
    $later = round((float) scalar("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE invoice_id = ?", [$invId]), 2);
    $room = round((float) $i['total'] - $later - invoice_credited($invId), 2);   // the most this bill can take
    $direct = $cid === direct_customer_id();
    $locked = !empty($i['account_only']) ? 'This entry came from the old credit book — change it on the website.'
        : ($direct ? 'This is a walk-in receipt of the day bill — edit the bill to change it.' : '');
    return ['id' => (int) $i['id'], 'no' => $i['invoice_no'], 'date' => $i['invoice_date'], 'customer_id' => $cid, 'customer' => $i['cname'], 'total' => (float) $i['total'],
            'later' => $later, 'paid' => $paid, 'mode' => payment_mode_of_bill($i['payment_mode']), 'acc' => (int) book_pay_account($i['payment_mode'], $i['account_id'] ?? 0), 'max' => max($paid, $room), 'locked' => $locked,
            'old' => $direct ? 0.0 : max(0.0, round(customer_balance($cid) - ($room - $paid), 2))];   // dues not counting this bill
}

/**
 * Change what was paid at billing: ['amount', 'mode', 'for' => bill | old]. 'old' = it was money for the old dues: it becomes a
 * payment on account of that day (as far as there are old dues), the rest stays on the bill. Returns a message.
 */
function bill_paid_update(int $invId, array $d, int $by): string
{
    $I = bill_paid_info($invId);
    if (!$I) throw new RuntimeException('Bill not found.');
    if ($I['locked']) throw new RuntimeException($I['locked']);
    $raw = str_replace(',', '', trim((string) ($d['amount'] ?? '')));
    if (!is_numeric($raw) || (float) $raw < 0) throw new RuntimeException('Enter the amount. 0 = nothing was paid at billing.');
    $amt = round((float) $raw, 2);
    $mode = in_array($d['mode'] ?? '', ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? $d['mode'] : $I['mode'];
    $old = 0.0;
    if (($d['for'] ?? '') === 'old' && $amt > 0) {
        $old = round(min($amt, $I['old']), 2);
        if ($old < 0.01) throw new RuntimeException('This customer has no old dues other than this bill.');
    }
    $paid = round($amt - $old, 2);
    if ($paid > $I['max'] + 0.005) throw new RuntimeException('Bill ' . $I['no'] . ' can take only ' . inr($I['max']) . '. Enter the rest with Receive payment.');
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$invId]);
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q("UPDATE invoices SET paid_amount = ?, payment_mode = ?, updated_at = NOW() WHERE id = ?", [$paid, $paid < 0.01 ? 'Credit' : ($mode === 'Bank' ? 'Bank Transfer' : $mode), $invId]);
        if (isset($d['acc'])) bill_account_set($invId, $d['acc']);
        if ($old > 0) customer_payment_receive($I['customer_id'], $old, $mode, $I['date'], null, 'Old dues, paid with bill ' . $I['no'], $by, substr((string) $inv['created_at'], 11) ?: null, isset($d['acc']) ? bill_account_for($mode, $d['acc']) : 0);
        refresh_invoice_status($invId);
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    try {   // the saved PDFs show what was paid
        require_once __DIR__ . '/invoice_pdf.php';
        delete_invoice_pdf($inv);
        $db = $inv['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$inv['day_bill_id']]) : null;
        if ($db && $db['status'] === 'closed') save_day_bill_pdf((int) $db['id']);
    } catch (Throwable $e) { /* made on first open */ }
    return $old > 0 ? inr($old) . ' was taken to the old dues.' : 'Paid at billing is now ' . inr($paid) . '.';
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
        if (isset($d['acc'])) pay_account_after('supplier_payments', $id, $mode, $d['acc'], (int) (current_user()['id'] ?? 0), true);
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    return one("SELECT * FROM supplier_payments WHERE id = ?", [$id]);
}
