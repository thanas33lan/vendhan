<?php
/**
 * Sales returns (credit notes): goods a customer brings back.
 *
 *   - From a bill (?invoice_id=): each line can come back up to what was sold minus what already came back, at the
 *     bill's own rate after its discounts (line discount and the bill's extra discount), with the bill's GST split.
 *   - Without a bill: pick products at their selling price; interstate when the customer's state is not ours.
 *
 * What it does:
 *   stock      the goods come back in (type sale_return), unless "damaged — not back in stock" is chosen
 *   account    the credit note total is taken off the customer's due (customer_balance, ledger, bill status) …
 *   refund     … or, with a refund mode (Cash, UPI …), the money is paid back: a negative customer_payments row, so the
 *              customer's balance does not change. A walk-in customer (no account) is always refunded.
 *   GST        credit notes of GST bills reduce output tax in their month (GST Monthly / GSTR-1 "credit notes").
 *
 * Tables credit_notes / credit_note_items (migration V035). Until it is applied every function here is a no-op and
 * the pages say "update the database".
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/stock_ops.php';
require_once __DIR__ . '/serials.php';

const CREDIT_REASONS = ['Damaged', 'Wrong item given', 'Not needed / changed mind', 'Excess quantity', 'Quality not good', 'Rate difference', 'Other'];

/** Has the database got the credit note tables (migration V035)? */
function credit_notes_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'credit_notes'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function next_credit_note_no(): string { return next_doc_no('credit_notes', 'note_no', 'CN'); }

/** Total of credit notes against a bill (what came back on it). */
function invoice_credited(int $invoiceId): float
{
    if (!credit_notes_ready()) return 0.0;
    return round((float) scalar("SELECT COALESCE(SUM(total), 0) FROM credit_notes WHERE invoice_id = ? AND refund_mode IS NULL", [$invoiceId]), 2);
}

/** Credit notes of a customer that reduce their due (all of them — a refund is balanced by its own payment row). */
function customer_credited(int $customerId, ?string $before = null): float
{
    if (!credit_notes_ready()) return 0.0;
    return round((float) ($before === null
        ? scalar("SELECT COALESCE(SUM(total), 0) FROM credit_notes WHERE customer_id = ?", [$customerId])
        : scalar("SELECT COALESCE(SUM(total), 0) FROM credit_notes WHERE customer_id = ? AND note_date < ?", [$customerId, $before])), 2);
}

/**
 * Lines of a bill with how many were sold, already came back and can still come back, and the price per unit
 * (before GST) after the line discount and the bill's share of the extra discount.
 */
function invoice_returnable(int $invoiceId): array
{
    $inv = one("SELECT * FROM invoices WHERE id = ?", [$invoiceId]);
    if (!$inv) return [];
    $rows = all("SELECT ii.*, i.unit, i.stock_qty, i.has_serial FROM invoice_items ii LEFT JOIN items i ON i.id = ii.item_id
                 WHERE ii.invoice_id = ? ORDER BY ii.id", [$invoiceId]);
    $lineTaxable = array_sum(array_map(fn($r) => (float) $r['taxable_amount'], $rows));
    // the bill's extra discount lowered the taxable value of every line in proportion
    $factor = $lineTaxable > 0 ? min(1, max(0, (float) $inv['taxable_value'] / $lineTaxable)) : 1;
    foreach ($rows as &$r) {
        $r['returned'] = credit_notes_ready()
            ? (float) scalar("SELECT COALESCE(SUM(qty), 0) FROM credit_note_items WHERE invoice_item_id = ?", [$r['id']]) : 0.0;
        $r['can_return'] = max(0, round((float) $r['qty'] - $r['returned'], 3));
        $r['unit_rate'] = (float) $r['qty'] > 0 ? round((float) $r['taxable_amount'] * $factor / (float) $r['qty'], 4) : 0.0;
    }
    unset($r);
    return $rows;
}

/**
 * Save a credit note. $d: invoice_id (or customer_id / customer_name / customer_phone), note_date, reason, note,
 * restock (bool), refund_mode ('' = take off the customer's due), lines => [[invoice_item_id?, item_id?, qty, rate
 * (before GST), gst, serials?], …]. $warn receives notes (serials). Returns the new id.
 */
function create_credit_note(array $d, int $userId, array &$warn = []): int
{
    if (!credit_notes_ready()) throw new RuntimeException('Sales returns need the database update (migration V035). Ask your software provider.');
    $invId = (int) ($d['invoice_id'] ?? 0) ?: null;
    $inv = $invId ? one("SELECT * FROM invoices WHERE id = ?", [$invId]) : null;
    if ($invId && !$inv) throw new RuntimeException('Bill not found.');

    $custId = $inv ? ((int) $inv['customer_id'] ?: null) : ((int) ($d['customer_id'] ?? 0) ?: null);
    $cust = $custId ? one("SELECT * FROM customers WHERE id = ?", [$custId]) : null;
    if ($custId && !$cust) throw new RuntimeException('Customer not found.');
    $name = $inv ? (string) $inv['customer_name'] : ($cust ? (string) $cust['name'] : trim((string) ($d['customer_name'] ?? '')));
    $phone = $inv ? (string) $inv['customer_phone'] : ($cust ? (string) $cust['phone'] : trim((string) ($d['customer_phone'] ?? '')));
    if ($name === '') $name = 'Walk-in customer';

    $type = $inv ? $inv['invoice_type'] : (($d['note_type'] ?? 'gst') === 'non_gst' ? 'non_gst' : 'gst');
    if ($inv) $inter = (int) $inv['is_interstate'];
    else {
        $ours = (string) setting('company_state_code', '');
        if ($ours === '' && preg_match('/^\d{2}/', (string) setting('company_gstin', ''), $m)) $ours = $m[0];
        $theirs = $cust ? (string) ($cust['state_code'] ?: substr((string) $cust['gstin'], 0, 2)) : '';
        $inter = $ours !== '' && preg_match('/^\d{2}$/', $theirs) && $theirs !== $ours ? 1 : 0;
    }

    $refund = trim((string) ($d['refund_mode'] ?? ''));
    if (!$custId && $refund === '') $refund = 'Cash';   // no account to put it in: the money is given back
    $refund = $refund === '' ? null : mb_substr($refund, 0, 20);

    $left = $inv ? array_column(invoice_returnable((int) $invId), null, 'id') : [];
    $lines = [];
    foreach ((array) ($d['lines'] ?? []) as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 3);
        if ($qty <= 0) continue;
        $iiId = (int) ($l['invoice_item_id'] ?? 0) ?: null;
        if ($inv) {
            $bl = $left[$iiId] ?? null;
            if (!$bl) throw new RuntimeException('That line is not on this bill.');
            if ($qty > (float) $bl['can_return'] + 0.0005) {
                throw new RuntimeException('"' . $bl['description'] . '": only ' . qty_fmt($bl['can_return']) . ' can come back (sold '
                    . qty_fmt($bl['qty']) . ', already returned ' . qty_fmt($bl['returned']) . ').');
            }
            $lines[] = ['ii' => $iiId, 'item_id' => $bl['item_id'] ? (int) $bl['item_id'] : null, 'pn' => $bl['part_number'],
                        'desc' => $bl['description'], 'hsn' => $bl['hsn_code'], 'qty' => $qty,
                        'rate' => max(0, round((float) ($l['rate'] ?? $bl['unit_rate']), 4)),
                        'gst' => $type === 'gst' ? (float) $bl['gst_rate'] : 0.0, 'serials' => serials_parse($l['serials'] ?? '')];
        } else {
            $item = one("SELECT id, part_number, name, hsn_code, gst_rate FROM items WHERE id = ?", [(int) ($l['item_id'] ?? 0)]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $lines[] = ['ii' => null, 'item_id' => (int) $item['id'], 'pn' => $item['part_number'], 'desc' => $item['name'],
                        'hsn' => $item['hsn_code'], 'qty' => $qty, 'rate' => max(0, round((float) ($l['rate'] ?? 0), 4)),
                        'gst' => $type === 'gst' ? max(0, (float) ($l['gst'] ?? $item['gst_rate'])) : 0.0,
                        'serials' => serials_parse($l['serials'] ?? '')];
        }
    }
    if (!$lines) throw new RuntimeException('Enter how many came back for at least one product.');
    $restock = !array_key_exists('restock', $d) || !empty($d['restock']);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['note_date'] ?? '')) ? $d['note_date'] : today();
    if ($inv && $date < $inv['invoice_date']) throw new RuntimeException('The return date cannot be before the bill date (' . date('d-M-Y', strtotime($inv['invoice_date'])) . ').');

    return in_tx(function () use ($d, $inv, $invId, $custId, $name, $phone, $type, $inter, $refund, $lines, $restock, $date, $userId, &$warn) {
        $no = next_credit_note_no();
        $id = insert('credit_notes', [
            'note_no' => $no, 'note_type' => $type, 'invoice_id' => $invId, 'customer_id' => $custId,
            'customer_name' => mb_substr($name, 0, 150), 'customer_phone' => mb_substr($phone, 0, 20) ?: null,
            'note_date' => $date, 'is_interstate' => $inter, 'restock' => $restock ? 1 : 0, 'refund_mode' => $refund,
            'reason' => mb_substr(trim((string) ($d['reason'] ?? '')), 0, 60) ?: null,
            'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'created_by' => $userId,
        ]);
        $T = ['taxable_value' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0];
        foreach ($lines as $l) {
            $ta = round($l['qty'] * $l['rate'], 2);
            $tax = $ta * $l['gst'] / 100;
            $row = ['taxable_amount' => $ta, 'cgst' => $inter ? 0 : round($tax / 2, 2), 'sgst' => $inter ? 0 : round($tax / 2, 2),
                    'igst' => $inter ? round($tax, 2) : 0];
            $row['amount'] = round($ta + $row['cgst'] + $row['sgst'] + $row['igst'], 2);
            insert('credit_note_items', [
                'credit_note_id' => $id, 'invoice_item_id' => $l['ii'], 'item_id' => $l['item_id'], 'part_number' => $l['pn'] ?: null,
                'description' => mb_substr((string) $l['desc'], 0, 200), 'hsn_code' => $l['hsn'] ?: null, 'qty' => $l['qty'],
                'rate' => $l['rate'], 'gst_rate' => $l['gst'], 'serials' => $l['serials'] ? serials_text($l['serials']) : null,
            ] + $row);
            foreach ($T as $k => $v) $T[$k] = $v + $row[$k === 'taxable_value' ? 'taxable_amount' : $k];
            if ($l['item_id'] && $restock) {
                move_stock($l['item_id'], $l['qty'], 'sale_return', 'credit_note', $id, 'Sales return ' . $no . ($inv ? ' (bill ' . $inv['invoice_no'] . ')' : ''));
                $warn = array_merge($warn, credit_serials_back($l['item_id'], $l['serials']));
            }
        }
        $raw = round($T['taxable_value'], 2) + round($T['cgst'], 2) + round($T['sgst'], 2) + round($T['igst'], 2);
        $total = round($raw);
        $payId = null;
        if ($refund !== null && $custId) {
            // money given back: recorded as money paid to the customer, so their balance stays the same
            $payId = insert('customer_payments', ['customer_id' => $custId, 'invoice_id' => null, 'amount' => -$total, 'mode' => $refund,
                                                  'paid_on' => $date, 'note' => 'Refund for sales return ' . $no, 'created_by' => $userId]);
        }
        q("UPDATE credit_notes SET taxable_value = ?, cgst = ?, sgst = ?, igst = ?, round_off = ?, total = ?, refund_payment_id = ? WHERE id = ?",
          [round($T['taxable_value'], 2), round($T['cgst'], 2), round($T['sgst'], 2), round($T['igst'], 2), round($total - $raw, 2), $total, $payId, $id]);
        if ($invId) refresh_invoice_status((int) $invId);
        return $id;
    });
}

/** Delete a credit note: the goods go out of stock again, the refund (if any) is removed, the bill's due comes back. */
function delete_credit_note(int $id): array
{
    $cn = one("SELECT * FROM credit_notes WHERE id = ?", [$id]);
    if (!$cn) throw new RuntimeException('Credit note not found.');
    in_tx(function () use ($id, $cn) {
        foreach (all("SELECT item_id, qty, serials FROM credit_note_items WHERE credit_note_id = ? AND item_id IS NOT NULL", [$id]) as $l) {
            if ($cn['restock']) {
                move_stock((int) $l['item_id'], -(float) $l['qty'], 'adjustment', 'credit_note', $id, 'Sales return ' . $cn['note_no'] . ' deleted');
                credit_serials_resold((int) $l['item_id'], serials_parse($l['serials']), $cn['invoice_id'] ? (int) $cn['invoice_id'] : null, $cn['note_date']);
            }
        }
        if ($cn['refund_payment_id']) q("DELETE FROM customer_payments WHERE id = ?", [$cn['refund_payment_id']]);
        q("DELETE FROM credit_note_items WHERE credit_note_id = ?", [$id]);
        q("DELETE FROM credit_notes WHERE id = ?", [$id]);
        if ($cn['invoice_id']) refresh_invoice_status((int) $cn['invoice_id']);
    });
    return $cn;
}

/** Returned units (battery …) are back in stock. Returns warnings for serials that were not sold. */
function credit_serials_back(int $itemId, array $serials): array
{
    if (!serials_ready() || !$serials) return [];
    $warn = [];
    foreach ($serials as $s) {
        $s = serials_current($itemId, $s);   // replaced under warranty: the new unit comes back
        $row = one("SELECT id, status FROM item_serials WHERE item_id = ? AND serial = ?", [$itemId, $s]);
        if (!$row) { insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'in_stock']); $warn[] = "$s was never sold (added to stock)"; continue; }
        if ($row['status'] !== 'sold') $warn[] = "$s was not sold";
        q("UPDATE item_serials SET status = 'in_stock', invoice_id = NULL, sold_on = NULL WHERE id = ?", [$row['id']]);
    }
    return $warn;
}

/** Credit note deleted: its units count as sold again (on the bill they came back from). */
function credit_serials_resold(int $itemId, array $serials, ?int $invoiceId, string $date): void
{
    if (!serials_ready()) return;
    foreach ($serials as $s) q("UPDATE item_serials SET status = 'sold', invoice_id = ?, sold_on = ? WHERE item_id = ? AND serial = ? AND status = 'in_stock'",
                               [$invoiceId, $date, $itemId, serials_current($itemId, $s)]);
}

/** Credit notes of a bill, newest first (for the bill page). */
function invoice_credit_notes(int $invoiceId): array
{
    return credit_notes_ready() ? all("SELECT * FROM credit_notes WHERE invoice_id = ? ORDER BY id DESC", [$invoiceId]) : [];
}

/** "TURMERIC ×2, CHILLI" for a credit note. */
function credit_note_summary(int $id): string
{
    return lines_summary(all("SELECT description, qty FROM credit_note_items WHERE credit_note_id = ? ORDER BY id", [$id]));
}

/** LEFT JOIN giving `<alias>.cn` = credit note total per customer (0 rows before migration V035), for balance queries. */
function credit_notes_join_sql(string $alias = 'cn', string $on = 'c.id'): string
{
    return credit_notes_ready()
        ? "LEFT JOIN (SELECT customer_id, SUM(total) cn FROM credit_notes WHERE customer_id IS NOT NULL GROUP BY customer_id) $alias ON $alias.customer_id = $on"
        : "LEFT JOIN (SELECT NULL customer_id, 0 cn) $alias ON 1 = 0";
}
