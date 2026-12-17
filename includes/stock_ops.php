<?php
/**
 * Stock control besides buying and selling:
 *   - purchase returns  (goods sent back to a supplier — debit note)        purchase_returns / _items
 *   - supplier goods    (a supplier takes stock from us; off what we owe)  supplier_goods / _items
 *   - free goods        (offers 10 + 1, samples, gifts — which shop, why) stock_issues kind 'free'
 *   - wastage           (expired, damaged, insects … — why)                stock_issues kind 'waste'
 *   - offers            (buy N get M free, applied when a bill is saved)   offers
 *   - supplier ledger   (statement: purchases, payments, returns, goods taken, running balance)
 * Every function that writes runs in its own transaction unless the caller already opened one.
 */
require_once __DIR__ . '/functions.php';

/** Run $fn in a transaction (joins the caller's transaction if one is open). */
function in_tx(callable $fn)
{
    $pdo = db();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try { $r = $fn(); $pdo->commit(); return $r; }
    catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}

/** "TURMERIC 50 GM ×10, CHILLI ×2" for a list of [description, qty] rows. */
function lines_summary(array $rows, int $max = 2): string
{
    $parts = [];
    foreach (array_slice($rows, 0, $max) as $l) {
        $q = qty_fmt($l['qty']);
        $parts[] = $l['description'] . ($q !== '1' ? ' ×' . $q : '');
    }
    if (count($rows) > $max) $parts[] = '+' . (count($rows) - $max) . ' more';
    return implode(', ', $parts);
}

/* ================================================================ purchase returns */

function next_return_no(): string { return next_doc_no('purchase_returns', 'return_no', 'PR'); }

/** Lines of a purchase with how much was bought (incl. free), already returned, and can still go back. */
function purchase_returnable(int $purchaseId): array
{
    $rows = all("SELECT pi.*, i.unit, i.stock_qty,
                        COALESCE((SELECT SUM(ri.qty) FROM purchase_return_items ri WHERE ri.purchase_item_id = pi.id), 0) AS returned
                 FROM purchase_items pi LEFT JOIN items i ON i.id = pi.item_id WHERE pi.purchase_id = ? ORDER BY pi.id", [$purchaseId]);
    foreach ($rows as &$r) {
        $r['can_return'] = max(0, round((float) $r['qty'] + (float) $r['free_qty'] - (float) $r['returned'], 3));
    }
    return $rows;
}

/**
 * Save a purchase return. $r: supplier_id, purchase_id (or null), return_date, reason, note,
 * lines => [[item_id, purchase_item_id?, qty, rate (before GST), gst, serials?], …]. Returns the new id.
 * $warn receives serial-number notes (a serial that was not in stock — saved anyway).
 */
function create_purchase_return(array $r, int $userId, array &$warn = []): int
{
    $sid = (int) ($r['supplier_id'] ?? 0);
    $pid = (int) ($r['purchase_id'] ?? 0) ?: null;
    if ($pid) {
        $p = one("SELECT id, supplier_id, bill_no FROM purchases WHERE id = ?", [$pid]);
        if (!$p) throw new RuntimeException('Purchase not found.');
        $sid = (int) $p['supplier_id'];
    }
    if (!$sid || !scalar("SELECT 1 FROM suppliers WHERE id = ?", [$sid])) throw new RuntimeException('Choose the supplier.');
    $lines = [];
    foreach ((array) ($r['lines'] ?? []) as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 3);
        if ((int) ($l['item_id'] ?? 0) <= 0 || $qty <= 0) continue;
        $lines[] = ['item_id' => (int) $l['item_id'], 'pi' => (int) ($l['purchase_item_id'] ?? 0) ?: null, 'qty' => $qty,
                    'rate' => max(0, round((float) ($l['rate'] ?? 0), 2)), 'gst' => max(0, (float) ($l['gst'] ?? 0)),
                    'serials' => serials_returns_ready() ? serials_parse($l['serials'] ?? '') : []];   // battery … units sent back
    }
    if (!$lines) throw new RuntimeException('Enter the quantity going back for at least one product.');

    return in_tx(function () use ($r, $sid, $pid, $lines, $userId, &$warn) {
        $left = $pid ? array_column(purchase_returnable($pid), null, 'id') : [];
        $no = next_return_no();
        $rid = insert('purchase_returns', [
            'return_no' => $no, 'supplier_id' => $sid, 'purchase_id' => $pid,
            'return_date' => ($r['return_date'] ?? '') ?: today(),
            'reason' => mb_substr(trim((string) ($r['reason'] ?? '')), 0, 60) ?: null,
            'note' => mb_substr(trim((string) ($r['note'] ?? '')), 0, 255) ?: null, 'created_by' => $userId,
        ]);
        $sub = $gst = 0.0;
        foreach ($lines as $l) {
            $item = one("SELECT id, part_number, name FROM items WHERE id = ?", [$l['item_id']]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $desc = $item['name'];
            if ($l['pi']) {
                $pl = $left[$l['pi']] ?? null;
                if (!$pl || (int) $pl['item_id'] !== $l['item_id']) throw new RuntimeException('That line is not on this purchase bill.');
                if ($l['qty'] > (float) $pl['can_return'] + 0.0005) {
                    throw new RuntimeException('"' . $pl['description'] . '": only ' . qty_fmt($pl['can_return']) . ' can go back (bought '
                        . qty_fmt((float) $pl['qty'] + (float) $pl['free_qty']) . ', already returned ' . qty_fmt($pl['returned']) . ').');
                }
                $desc = $pl['description'] ?: $desc;
            }
            $amt = round($l['qty'] * $l['rate'], 2);
            $sub += $amt; $gst += $amt * $l['gst'] / 100;
            insert('purchase_return_items', [
                'return_id' => $rid, 'purchase_item_id' => $l['pi'], 'item_id' => $item['id'], 'part_number' => $item['part_number'],
                'description' => $desc, 'qty' => $l['qty'], 'rate' => $l['rate'], 'gst_rate' => $l['gst'], 'amount' => $amt,
            ] + ($l['serials'] ? ['serials' => serials_text($l['serials'])] : []));
            $warn = array_merge($warn, serials_returned((int) $item['id'], $l['serials'], $rid));
            move_stock((int) $item['id'], -$l['qty'], 'purchase_return', 'purchase_return', $rid, 'Returned to supplier ' . $no);
        }
        q("UPDATE purchase_returns SET subtotal = ?, gst_amount = ?, total = ? WHERE id = ?",
          [round($sub, 2), round($gst, 2), round(round($sub, 2) + round($gst, 2), 2), $rid]);
        return $rid;
    });
}

/** Delete a purchase return: its goods come back into stock and the supplier due goes back up. */
function delete_purchase_return(int $id): array
{
    $r = one("SELECT * FROM purchase_returns WHERE id = ?", [$id]);
    if (!$r) throw new RuntimeException('Return not found.');
    in_tx(function () use ($id, $r) {
        foreach (all("SELECT item_id, qty FROM purchase_return_items WHERE return_id = ?", [$id]) as $l) {
            move_stock((int) $l['item_id'], (float) $l['qty'], 'adjustment', 'purchase_return', $id, 'Return ' . $r['return_no'] . ' deleted');
        }
        serials_release_return($id);   // battery … serials back in stock
        q("DELETE FROM purchase_return_items WHERE return_id = ?", [$id]);
        q("DELETE FROM purchase_returns WHERE id = ?", [$id]);
    });
    return $r;
}

/* ================================================================ goods a supplier takes from us */

function next_supplier_goods_no(): string { return next_doc_no('supplier_goods', 'entry_no', 'SG'); }

/** Supplier takes products from our stock. $lines: [[item_id, qty, rate], …] (rate = agreed final price). Returns id. */
function create_supplier_goods(int $supplierId, string $date, array $lines, ?string $note, int $userId): int
{
    $s = one("SELECT id, name FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) throw new RuntimeException('Supplier not found.');
    $clean = [];
    foreach ($lines as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 3);
        if ((int) ($l['item_id'] ?? 0) <= 0 || $qty <= 0) continue;
        if ((float) ($l['rate'] ?? 0) < 0) throw new RuntimeException('Rate cannot be negative.');
        $clean[] = ['item_id' => (int) $l['item_id'], 'qty' => $qty, 'rate' => round((float) ($l['rate'] ?? 0), 2)];
    }
    if (!$clean) throw new RuntimeException('Add at least one product with a quantity.');
    return in_tx(function () use ($s, $date, $clean, $note, $userId) {
        $no = next_supplier_goods_no();
        $gid = insert('supplier_goods', ['supplier_id' => $s['id'], 'entry_no' => $no, 'entry_date' => $date ?: today(),
                                          'note' => trim((string) $note) ?: null, 'created_by' => $userId]);
        $total = 0.0;
        foreach ($clean as $l) {
            $item = one("SELECT id, part_number, name FROM items WHERE id = ?", [$l['item_id']]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $amt = round($l['qty'] * $l['rate'], 2);
            $total += $amt;
            insert('supplier_goods_items', ['goods_id' => $gid, 'item_id' => $item['id'], 'part_number' => $item['part_number'],
                'description' => $item['name'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'amount' => $amt]);
            move_stock((int) $item['id'], -$l['qty'], 'sale', 'supplier_goods', $gid, "Taken by supplier {$s['name']} ($no)");
        }
        q("UPDATE supplier_goods SET total = ? WHERE id = ?", [round($total, 2), $gid]);
        return $gid;
    });
}

function delete_supplier_goods(int $id): array
{
    $g = one("SELECT * FROM supplier_goods WHERE id = ?", [$id]);
    if (!$g) throw new RuntimeException('Entry not found.');
    in_tx(function () use ($id, $g) {
        foreach (all("SELECT item_id, qty FROM supplier_goods_items WHERE goods_id = ?", [$id]) as $l) {
            move_stock((int) $l['item_id'], (float) $l['qty'], 'adjustment', 'supplier_goods', $id, 'Entry ' . $g['entry_no'] . ' deleted');
        }
        q("DELETE FROM supplier_goods_items WHERE goods_id = ?", [$id]);
        q("DELETE FROM supplier_goods WHERE id = ?", [$id]);
    });
    return $g;
}

/* ================================================================ free goods & wastage */

const ISSUE_KINDS = ['free' => ['Free Goods', 'FR', 'bi-gift', 'free'], 'waste' => ['Wastage', 'WS', 'bi-trash3', 'waste']];

/**
 * Take stock out without a sale. $kind 'free' | 'waste'.
 * $d: issue_date, reason, note, customer_id (free), invoice_id (free with a bill), offer_id; lines => [[item_id, qty], …].
 * Valued at the product's purchase price (before GST). Returns the id.
 */
function create_stock_issue(string $kind, array $d, int $userId): int
{
    if (!isset(ISSUE_KINDS[$kind])) throw new RuntimeException('Unknown entry type.');
    $reason = mb_substr(trim((string) ($d['reason'] ?? '')), 0, 60);
    if ($reason === '') throw new RuntimeException($kind === 'free' ? 'Choose why it was given free.' : 'Choose why it was wasted.');
    $qtys = [];
    foreach ((array) ($d['lines'] ?? []) as $l) {
        $q = round((float) ($l['qty'] ?? 0), 3);
        if ((int) ($l['item_id'] ?? 0) > 0 && $q > 0) $qtys[] = [(int) $l['item_id'], $q];
    }
    if (!$qtys) throw new RuntimeException('Add at least one product with a quantity.');
    $cid = (int) ($d['customer_id'] ?? 0) ?: null;
    if ($cid && !scalar("SELECT 1 FROM customers WHERE id = ?", [$cid])) throw new RuntimeException('Customer not found.');

    return in_tx(function () use ($kind, $d, $reason, $qtys, $cid, $userId) {
        [$label, $prefix] = ISSUE_KINDS[$kind];
        $no = next_doc_no('stock_issues', 'issue_no', $prefix);
        $who = $cid ? (string) scalar("SELECT name FROM customers WHERE id = ?", [$cid]) : '';
        $id = insert('stock_issues', [
            'issue_no' => $no, 'kind' => $kind, 'issue_date' => ($d['issue_date'] ?? '') ?: today(),
            'customer_id' => $kind === 'free' ? $cid : null,
            'invoice_id' => (int) ($d['invoice_id'] ?? 0) ?: null, 'offer_id' => (int) ($d['offer_id'] ?? 0) ?: null,
            'reason' => $reason, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'created_by' => $userId,
        ]);
        $cost = 0.0;
        foreach ($qtys as [$itemId, $q]) {
            $item = one("SELECT id, part_number, name, purchase_price FROM items WHERE id = ?", [$itemId]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $c = round($q * (float) $item['purchase_price'], 2);
            $cost += $c;
            insert('stock_issue_items', ['issue_id' => $id, 'item_id' => $item['id'], 'part_number' => $item['part_number'],
                'description' => $item['name'], 'qty' => $q, 'cost_rate' => round((float) $item['purchase_price'], 2), 'cost' => $c]);
            move_stock((int) $item['id'], -$q, $kind, 'stock_issue', $id, $label . ' ' . $no . ' – ' . $reason . ($who !== '' ? ' – ' . $who : ''));
        }
        q("UPDATE stock_issues SET total_cost = ? WHERE id = ?", [round($cost, 2), $id]);
        return $id;
    });
}

/** Delete a free / wastage entry: its stock comes back. */
function delete_stock_issue(int $id): array
{
    $s = one("SELECT * FROM stock_issues WHERE id = ?", [$id]);
    if (!$s) throw new RuntimeException('Entry not found.');
    in_tx(function () use ($id, $s) {
        foreach (all("SELECT item_id, qty FROM stock_issue_items WHERE issue_id = ?", [$id]) as $l) {
            move_stock((int) $l['item_id'], (float) $l['qty'], 'adjustment', 'stock_issue', $id, $s['issue_no'] . ' deleted');
        }
        q("DELETE FROM stock_issue_items WHERE issue_id = ?", [$id]);
        q("DELETE FROM stock_issues WHERE id = ?", [$id]);
    });
    return $s;
}

/** Free goods given with a bill (for the bill page / PDF). */
function invoice_free_lines(int $invoiceId): array
{
    return all("SELECT si.description, si.qty, si.item_id, s.reason, s.issue_no, o.name AS offer_name
                FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id LEFT JOIN offers o ON o.id = s.offer_id
                WHERE s.invoice_id = ? AND s.kind = 'free' ORDER BY si.id", [$invoiceId]);
}

/** Bill cancelled: the free goods given with it come back into stock too. */
function remove_invoice_free(int $invoiceId, bool $offersOnly = false): int
{
    $n = 0;
    foreach (all("SELECT id FROM stock_issues WHERE invoice_id = ? AND kind = 'free'" . ($offersOnly ? ' AND offer_id IS NOT NULL' : ''), [$invoiceId]) as $s) {
        delete_stock_issue((int) $s['id']);
        $n++;
    }
    return $n;
}

/* ================================================================ offers (buy N get M free) */

/** Offers running on $date for this customer type ('retail' | 'dealer'), keyed by the product bought. */
function active_offers(string $date, ?string $customerType = null): array
{
    $rows = all("SELECT o.*, i.name AS item_name, COALESCE(fi.name, i.name) AS free_name
                 FROM offers o JOIN items i ON i.id = o.item_id LEFT JOIN items fi ON fi.id = o.free_item_id
                 WHERE o.active = 1 AND (o.valid_from IS NULL OR o.valid_from <= ?) AND (o.valid_to IS NULL OR o.valid_to >= ?)
                 ORDER BY o.buy_qty DESC, o.id", [$date, $date]);
    $out = [];
    foreach ($rows as $o) {
        if ($customerType && $o['customer_type'] !== 'all' && $o['customer_type'] !== $customerType) continue;
        $out[(int) $o['item_id']][] = $o;
    }
    return $out;
}

/**
 * Free goods a bill earns. $qtyByItem: [item_id => qty bought]. Uses the best (largest buy qty) offer that applies.
 * Returns [[offer row, free item id, free qty], …].
 */
function offers_earned(array $qtyByItem, string $date, ?string $customerType): array
{
    $offers = active_offers($date, $customerType);
    $out = [];
    foreach ($qtyByItem as $itemId => $q) {
        foreach ($offers[(int) $itemId] ?? [] as $o) {
            $times = floor(((float) $q + 0.0005) / (float) $o['buy_qty']);
            if ($times < 1) continue;
            $out[] = [$o, (int) ($o['free_item_id'] ?: $o['item_id']), round($times * (float) $o['free_qty'], 3)];
            break;
        }
    }
    return $out;
}

/**
 * Give the free goods a saved bill earns (one free entry per offer, linked to the bill and the customer).
 * Earlier offer entries of the bill are removed first, so this is safe to call again after the bill is edited.
 * Returns the [description, qty] given.
 */
function apply_bill_offers(int $invoiceId, int $userId): array
{
    $inv = one("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_id, c.customer_type
                FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.id = ?", [$invoiceId]);
    if (!$inv) return [];
    remove_invoice_free($invoiceId, true);
    $qty = [];
    foreach (all("SELECT item_id, qty FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL", [$invoiceId]) as $l) {
        $qty[(int) $l['item_id']] = ($qty[(int) $l['item_id']] ?? 0) + (float) $l['qty'];
    }
    $given = [];
    foreach (offers_earned($qty, $inv['invoice_date'], $inv['customer_type'] ?: 'retail') as [$o, $freeItem, $fq]) {
        create_stock_issue('free', [
            'issue_date' => $inv['invoice_date'], 'customer_id' => $inv['customer_id'], 'invoice_id' => $invoiceId, 'offer_id' => $o['id'],
            'reason' => FREE_REASONS[0], 'note' => $o['name'] . ' · bill ' . $inv['invoice_no'], 'lines' => [['item_id' => $freeItem, 'qty' => $fq]],
        ], $userId);
        $given[] = [$o['free_name'], $fq];
    }
    return $given;
}

/** "Buy 10 get 1 free" */
function offer_text(array $o): string
{
    $same = !$o['free_item_id'] || (int) $o['free_item_id'] === (int) $o['item_id'];
    return 'Buy ' . qty_fmt($o['buy_qty']) . ' get ' . qty_fmt($o['free_qty']) . ($same ? '' : ' × ' . $o['free_name']) . ' free';
}

/* ================================================================ supplier ledger / statement */

/**
 * Supplier statement for a date range. Balance = what we owe the supplier (Cr = we owe, Dr = they owe us / advance).
 * Credit (we owe more): purchases, money the supplier paid us.  Debit (we owe less): payments, purchase returns, goods they took.
 */
function supplier_ledger(int $supplierId, string $from, string $to): array
{
    $s = one("SELECT * FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) throw new RuntimeException("Supplier $supplierId not found");
    $f = $from ?: '1000-01-01';
    $t = $to ?: '9999-12-31';
    $opening = (float) $s['opening_balance'];
    if ($from) {
        $P = [$supplierId, $from];
        $opening += (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = ? AND bill_date < ?", $P)
                  - (float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = ? AND paid_on < ?", $P)
                  - (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE supplier_id = ? AND return_date < ?", $P)
                  - (float) scalar("SELECT COALESCE(SUM(total),0) FROM supplier_goods WHERE supplier_id = ? AND entry_date < ?", $P);
    }
    $rows = [];
    $P = [$supplierId, $f, $t];
    foreach (all("SELECT * FROM purchases WHERE supplier_id = ? AND bill_date BETWEEN ? AND ?", $P) as $p) {
        $lines = all("SELECT description, qty FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$p['id']]);
        $rows[] = ['date' => $p['bill_date'], 'k' => 0, 'id' => (int) $p['id'], 'type' => 'purchase', 'ref' => $p['bill_no'] ?: '#' . $p['id'],
                   'particulars' => 'Purchase – ' . lines_summary($lines), 'full' => lines_summary($lines, 200), 'debit' => 0.0, 'credit' => (float) $p['total']];
    }
    foreach (all("SELECT sp.*, p.bill_no FROM supplier_payments sp LEFT JOIN purchases p ON p.id = sp.purchase_id
                  WHERE sp.supplier_id = ? AND sp.paid_on BETWEEN ? AND ?", $P) as $p) {
        $amt = (float) $p['amount'];
        $part = ($amt < 0 ? 'Received from supplier' : 'Payment made') . ($p['mode'] ? ' (' . $p['mode'] . ')' : '')
              . ($p['bill_no'] ? ' – against bill ' . $p['bill_no'] : '') . ($p['note'] && $p['note'] !== 'Paid with purchase entry' ? ' – ' . $p['note'] : '');
        $rows[] = ['date' => $p['paid_on'], 'k' => 1, 'id' => (int) $p['id'], 'type' => 'payment', 'ref' => $p['bill_no'] ?: '',
                   'particulars' => $part, 'debit' => $amt > 0 ? $amt : 0.0, 'credit' => $amt < 0 ? -$amt : 0.0, 'mode' => $p['mode']];
    }
    foreach (all("SELECT r.*, p.bill_no FROM purchase_returns r LEFT JOIN purchases p ON p.id = r.purchase_id
                  WHERE r.supplier_id = ? AND r.return_date BETWEEN ? AND ?", $P) as $r) {
        $lines = all("SELECT description, qty FROM purchase_return_items WHERE return_id = ? ORDER BY id", [$r['id']]);
        $rows[] = ['date' => $r['return_date'], 'k' => 2, 'id' => (int) $r['id'], 'type' => 'return', 'ref' => $r['return_no'],
                   'full' => lines_summary($lines, 200), 'particulars' => 'Goods returned' . ($r['bill_no'] ? ' (bill ' . $r['bill_no'] . ')' : '') . ' – ' . lines_summary($lines)
                                  . ($r['reason'] ? ' – ' . $r['reason'] : ''), 'debit' => (float) $r['total'], 'credit' => 0.0];
    }
    foreach (all("SELECT * FROM supplier_goods WHERE supplier_id = ? AND entry_date BETWEEN ? AND ?", $P) as $g) {
        $lines = all("SELECT description, qty FROM supplier_goods_items WHERE goods_id = ? ORDER BY id", [$g['id']]);
        $rows[] = ['date' => $g['entry_date'], 'k' => 3, 'id' => (int) $g['id'], 'type' => 'goods', 'ref' => $g['entry_no'],
                   'full' => lines_summary($lines, 200), 'particulars' => 'Goods taken by supplier – ' . lines_summary($lines) . ($g['note'] ? ' (' . $g['note'] . ')' : ''),
                   'debit' => (float) $g['total'], 'credit' => 0.0];
    }
    usort($rows, fn($a, $b) => [$a['date'], $a['k'], $a['id']] <=> [$b['date'], $b['k'], $b['id']]);
    $bal = $opening; $dr = $cr = 0.0;
    foreach ($rows as &$r) {
        $bal += $r['credit'] - $r['debit'];
        $r['balance'] = round($bal, 2);
        $dr += $r['debit']; $cr += $r['credit'];
    }
    unset($r);
    return ['supplier' => $s, 'from' => $from, 'to' => $to, 'opening' => round($opening, 2), 'rows' => $rows,
            'debit' => round($dr, 2), 'credit' => round($cr, 2), 'closing' => round($bal, 2)];
}

/* ================================================================ supplier payment receipt / purchase bill slip */

/** Supplier's phone as a WhatsApp number (91 + 10 digits), '' when there is none. */
function supplier_wa(string $phone): string
{
    $wa = preg_replace('/\D+/', '', $phone);
    if (strlen($wa) === 10) $wa = '91' . $wa;
    return strlen($wa) >= 11 ? $wa : '';
}

/**
 * One supplier payment as a receipt (website admin/suppliers/receipt.php and the app's picture): what we owed before it,
 * the amount, what we owe after it (the statement's running balance at its row). in = money the supplier paid us.
 * Balance: + = we owe the supplier, - = they owe us.
 */
function supplier_payment_slip(int $payId): ?array
{
    $p = one("SELECT sp.*, s.name supplier, s.phone, pu.bill_no FROM supplier_payments sp JOIN suppliers s ON s.id = sp.supplier_id
              LEFT JOIN purchases pu ON pu.id = sp.purchase_id WHERE sp.id = ?", [$payId]);
    if (!$p) return null;
    $after = null;
    foreach (supplier_ledger((int) $p['supplier_id'], '', '')['rows'] as $r) if ($r['type'] === 'payment' && $r['id'] === (int) $p['id']) { $after = round((float) $r['balance'], 2); break; }
    $after = $after ?? supplier_balance((int) $p['supplier_id']);
    $amt = round((float) $p['amount'], 2);
    $time = $p['created_at'] && substr((string) $p['created_at'], 0, 10) === $p['paid_on'] ? date('h:i A', strtotime($p['created_at'])) : '';
    return ['id' => (int) $p['id'], 'no' => 'SP-' . $p['id'], 'date' => $p['paid_on'], 'time' => $time, 'amount' => abs($amt), 'in' => $amt < 0,
            'mode' => (string) $p['mode'], 'bill_no' => (string) ($p['bill_no'] ?? ''), 'purchase_id' => $p['purchase_id'] ? (int) $p['purchase_id'] : null,
            'note' => $p['note'] === 'Paid with purchase entry' ? '' : (string) $p['note'], 'note_raw' => (string) $p['note'],
            'supplier_id' => (int) $p['supplier_id'], 'supplier' => $p['supplier'], 'phone' => (string) $p['phone'], 'wa' => supplier_wa((string) $p['phone']),
            'before' => round($after + $amt, 2), 'balance' => round($after, 2)];
}

/** WhatsApp text of a supplier payment receipt (English / Tamil). */
function supplier_payment_slip_text(array $sl, string $shop, string $lang = 'en'): string
{
    $rs = fn($n) => 'Rs. ' . money(abs($n));
    $ta = $lang === 'ta';
    $bal = fn($n) => $n > 0.5 ? ($ta ? 'நாங்கள் தர வேண்டியது: ' : 'balance payable to you: ') . $rs($n)
        : ($n < -0.5 ? ($ta ? 'நீங்கள் தர வேண்டியது: ' : 'balance you owe us: ') . $rs($n) : ($ta ? 'கணக்கு முடிந்தது ✓' : 'account settled ✓'));
    $when = date('d-M-Y', strtotime($sl['date'])) . ($sl['time'] ? ' ' . $sl['time'] : '');
    if ($ta) return implode("\n", ['அன்புள்ள ' . $sl['supplier'] . ',', $shop . ' — ' . ($sl['in'] ? 'பணம் பெற்ற ரசீது ' : 'பணம் செலுத்திய ரசீது ') . $sl['no'], $when,
        'முந்தைய ' . $bal($sl['before']), ($sl['in'] ? 'பெற்றது: ' : 'செலுத்தியது: ') . $rs($sl['amount']) . ' (' . $sl['mode'] . ')' . ($sl['bill_no'] ? ' — பில் ' . $sl['bill_no'] : ''),
        'இப்போது ' . $bal($sl['balance']), 'நன்றி!']);
    if ($lang !== 'en') {   // any other language: the same lines from the language's words (includes/lang_world.php)
        $T = fn($en, $v = []) => lang_doc_tr($lang, $en, $v);
        $b = fn($n) => $n > 0.5 ? $T('Balance payable to you: {amount}', ['amount' => $rs($n)]) : ($n < -0.5 ? $T('Balance you owe us: {amount}', ['amount' => $rs($n)]) : $T('Account settled ✓'));
        return implode("\n", [$T('Dear {name},', ['name' => $sl['supplier']]), $T($sl['in'] ? '{shop} — receipt {no}' : '{shop} — payment receipt {no}', ['shop' => $shop, 'no' => $sl['no']]), $when,
            $T('Before: {balance}', ['balance' => $b($sl['before'])]),
            $T($sl['in'] ? 'Received: {amount} ({mode})' : 'Paid: {amount} ({mode})', ['amount' => $rs($sl['amount']), 'mode' => $T($sl['mode'])]) . ($sl['bill_no'] ? ' ' . $T('against bill {no}', ['no' => $sl['bill_no']]) : ''),
            $T('Now: {balance}', ['balance' => $b($sl['balance'])]), $T('Thank you!')]);
    }
    return implode("\n", ['Dear ' . $sl['supplier'] . ',', $shop . ' — ' . ($sl['in'] ? 'receipt ' : 'payment receipt ') . $sl['no'], $when,
        'Old ' . $bal($sl['before']), ($sl['in'] ? 'Received: ' : 'Paid: ') . $rs($sl['amount']) . ' (' . $sl['mode'] . ')' . ($sl['bill_no'] ? ' against bill ' . $sl['bill_no'] : ''),
        'Now ' . $bal($sl['balance']), 'Thank you!']);
}

/**
 * One purchase bill as a small slip (website admin/purchases/receipt.php and the app's picture): lines, totals,
 * paid, returned, due on this bill, and what we owe the supplier on all bills now.
 */
function purchase_slip(int $pid): ?array
{
    $p = one("SELECT p.*, s.name supplier, s.phone, s.gstin FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$pid]);
    if (!$p) return null;
    $returned = round((float) scalar("SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE purchase_id = ?", [$pid]), 2);
    $lines = all("SELECT pi.*, i.name item_name, i.unit, i.hsn_code FROM purchase_items pi LEFT JOIN items i ON i.id = pi.item_id WHERE pi.purchase_id = ? ORDER BY pi.id", [$pid]);
    return ['id' => (int) $p['id'], 'bill_no' => (string) ($p['bill_no'] ?: '#' . $p['id']), 'date' => $p['bill_date'],
            'supplier_id' => (int) $p['supplier_id'], 'supplier' => $p['supplier'], 'phone' => (string) $p['phone'], 'gstin' => (string) $p['gstin'],
            'wa' => supplier_wa((string) $p['phone']),
            'lines' => array_map(fn($l) => ['name' => (string) ($l['item_name'] ?: $l['description']), 'hsn' => (string) ($l['hsn_code'] ?? ''),
                'qty' => round((float) $l['qty'], 3), 'free' => round((float) $l['free_qty'], 3), 'unit' => (string) ($l['unit'] ?? ''),
                'rate' => round((float) $l['rate'], 2), 'gst' => round((float) $l['gst_rate'], 2), 'amount' => round((float) $l['amount'], 2)], $lines),
            'subtotal' => round((float) $p['subtotal'], 2), 'gst' => round((float) $p['gst_amount'], 2), 'other' => round((float) $p['other_charges'], 2),
            'total' => round((float) $p['total'], 2), 'paid' => round((float) $p['paid_amount'], 2), 'returned' => $returned,
            'due' => round((float) $p['total'] - (float) $p['paid_amount'] - $returned, 2), 'balance' => supplier_balance((int) $p['supplier_id']),
            'notes' => (string) ($p['notes'] ?? '')];
}

/** Supplier balance text: "1,234.50 Cr" = we owe them, "Dr" = they owe us. */
function crdr($n): string
{
    return money(abs($n)) . (abs($n) < 0.005 ? '' : ($n > 0 ? ' Cr' : ' Dr'));
}

function supplier_statement_pdf_name(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $d = fn($x) => strtolower(date('d_M_Y', strtotime($x)));
    $span = $L['from'] ? $d($L['from']) . '_to_' . $d($L['to'] ?: today()) : 'upto_' . $d($L['to'] ?: today());
    return pdf_slug($L['supplier']['name']) . '_supplier_statement_' . $span . '.pdf';
}

function supplier_statement_pdf_bytes(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $s = $L['supplier'];
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $period = !$L['from'] && !$L['to'] ? 'All transactions up to ' . $d(today()) : ($L['from'] ? $d($L['from']) : 'Start') . '  to  ' . $d($L['to'] ?: today());
    $sum = fn($type) => array_sum(array_map(fn($r) => $r['type'] === $type ? $r['credit'] + $r['debit'] : 0, $L['rows']));
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; } td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .muted { color: #6b7280; }
  .co { font-size: 16pt; font-weight: bold; color: #14532d; }
  .doc-title { background: #14532d; color: #fff; font-size: 11pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0; }
  .accent { height: 3pt; background: #16a34a; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .sum td { border: 0.75pt solid #cbd5e1; padding: 5pt 7pt; width: 20%; } .sum .v { font-size: 9.5pt; font-weight: bold; margin-top: 2pt; }
  .led { margin-top: 10pt; } .led thead { display: table-header-group; }
  .led th { background: #14532d; color: #fff; font-size: 7pt; padding: 5pt 4pt; text-align: left; } .led th.r { text-align: right; }
  .led td { padding: 4pt 4pt; border-bottom: 0.5pt solid #e5e7eb; font-size: 7.8pt; }
  .led tr.alt td { background: #f7faf8; }
  .led tr.ob td, .led tfoot td { background: #ecf6ef; font-weight: bold; }
  .led tfoot td { border-top: 1pt solid #14532d; border-bottom: 1pt solid #14532d; padding: 5pt 4pt; }
  .dr { color: #15803d; } .cr { color: #b91c1c; }
</style></head>
<body>
  <table><tr>
    <td style="width:62pt; vertical-align:middle"><?php if ($logo): ?><img src="<?= $logo ?>" style="width:56pt"><?php endif; ?></td>
    <td style="padding-left:6pt; vertical-align:middle">
      <div class="co"><?= e(strtoupper(company_name())) ?></div>
      <div style="font-size:7.6pt; color:#374151"><?= e($addr) ?><br><?= e(setting('company_phone', '')) ?>
        <?php if (setting('company_gstin')): ?><br><b>GSTIN: <?= e(setting('company_gstin')) ?></b><?php endif; ?></div>
    </td>
    <td style="width:170pt; vertical-align:middle">
      <div class="doc-title">SUPPLIER STATEMENT</div>
      <div style="text-align:center; font-size:7.4pt; padding-top:4pt"><?= e($period) ?></div>
    </td>
  </tr></table>
  <div class="accent"></div>
  <table><tr>
    <td style="width:55%; padding-right:6pt"><div class="box">
      <div class="lbl">Supplier</div>
      <div class="b" style="font-size:9.5pt; margin-top:2pt"><?= e(strtoupper($s['name'])) ?></div>
      <?php if (trim((string) $s['address']) !== ''): ?><div><?= nl2br(e(trim($s['address']))) ?></div><?php endif; ?>
      <?php if ($s['phone']): ?><div>Ph: <?= e($s['phone']) ?></div><?php endif; ?>
      <?php if ($s['gstin']): ?><div>GSTIN: <b><?= e($s['gstin']) ?></b></div><?php endif; ?>
    </div></td>
    <td><div class="box">
      <div class="lbl">Statement Date</div><div class="b" style="margin-top:2pt"><?= $d(today()) ?></div>
      <div class="lbl" style="margin-top:5pt">Balance as on <?= $d($L['to'] && $L['to'] < today() ? $L['to'] : today()) ?></div>
      <div class="b <?= $L['closing'] > 0.005 ? 'cr' : 'dr' ?>" style="font-size:12pt; margin-top:2pt">Rs. <?= crdr($L['closing']) ?></div>
      <div class="muted" style="font-size:6.8pt"><?= $L['closing'] > 0.005 ? 'payable to supplier' : ($L['closing'] < -0.005 ? 'receivable from supplier' : 'settled') ?></div>
    </div></td>
  </tr></table>
  <table class="sum" style="margin-top:8pt"><tr>
    <td><div class="lbl">Opening</div><div class="v"><?= crdr($L['opening']) ?></div></td>
    <td><div class="lbl">Purchases</div><div class="v"><?= money($sum('purchase')) ?></div></td>
    <td><div class="lbl">Paid (net)</div><div class="v"><?= money(array_sum(array_map(fn($r) => $r['type'] === 'payment' ? $r['debit'] - $r['credit'] : 0, $L['rows']))) ?></div></td>
    <td><div class="lbl">Returns + goods taken</div><div class="v"><?= money($sum('return') + $sum('goods')) ?></div></td>
    <td><div class="lbl">Closing</div><div class="v"><?= crdr($L['closing']) ?></div></td>
  </tr></table>
  <table class="led">
    <thead><tr><th style="width:52pt">Date</th><th>Particulars</th><th style="width:80pt">Ref.</th>
      <th class="r" style="width:60pt">Debit</th><th class="r" style="width:60pt">Credit</th><th class="r" style="width:74pt">Balance</th></tr></thead>
    <tbody>
      <tr class="ob"><td><?= $L['from'] ? $d($L['from']) : '' ?></td><td colspan="4">Opening Balance</td><td class="r"><?= crdr($L['opening']) ?></td></tr>
      <?php foreach ($L['rows'] as $n => $r): ?>
      <tr class="<?= $n % 2 ? 'alt' : '' ?>"><td><?= $d($r['date']) ?></td><td><?= e($r['particulars']) ?></td><td><?= e($r['ref']) ?></td>
        <td class="r"><?= $r['debit'] ? money($r['debit']) : '' ?></td><td class="r"><?= $r['credit'] ? money($r['credit']) : '' ?></td><td class="r"><?= crdr($r['balance']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$L['rows']): ?><tr><td colspan="6" class="muted" style="text-align:center; padding:10pt">No transactions in this period</td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr><td colspan="3">Total &nbsp;/&nbsp; Closing Balance</td><td class="r"><?= money($L['debit']) ?></td><td class="r"><?= money($L['credit']) ?></td><td class="r"><?= crdr($L['closing']) ?></td></tr></tfoot>
  </table>
  <div style="margin-top:10pt; font-size:6.8pt; color:#6b7280">Cr = amount payable to the supplier · Dr = advance / receivable from the supplier.
    Debit = payments, goods returned, goods taken by the supplier · Credit = purchases, money received from the supplier. Computer generated statement.</div>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/* ================================================================ goods taken by supplier: PDF (goods note) */

function supplier_goods_pdf_name(array $g): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    return pdf_slug($g['supplier_name'] . '_' . $g['entry_no']) . '_goods_note.pdf';
}

/** Entry + supplier + lines + money received for it, for the PDF. */
function supplier_goods_doc(int $id): ?array
{
    $g = one("SELECT g.*, s.name AS supplier_name, s.phone, s.gstin, s.address, s.state_code, u.name AS made_by
              FROM supplier_goods g JOIN suppliers s ON s.id = g.supplier_id LEFT JOIN users u ON u.id = g.created_by WHERE g.id = ?", [$id]);
    if (!$g) return null;
    $g['lines'] = all("SELECT * FROM supplier_goods_items WHERE goods_id = ? ORDER BY id", [$id]);
    // "Received now" on the goods form is saved as money received from the supplier with this note
    $g['received'] = -(float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = ? AND amount < 0 AND note = ?",
                                     [$g['supplier_id'], 'Paid for goods ' . $g['entry_no']]);
    return $g;
}

/** Goods note PDF: what the supplier took from our stock, at what rate, and how it was settled. */
function supplier_goods_pdf_bytes(array $g): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $qty = fn($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.');
    $total = (float) $g['total'];
    $rest = round($total - $g['received'], 2);
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8.4pt; color: #1f2937; margin: 0; line-height: 1.4; }
  table { border-collapse: collapse; width: 100%; } td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; } .muted { color: #6b7280; }
  .co { font-size: 16pt; font-weight: bold; color: #14532d; }
  .doc-title { background: #14532d; color: #fff; font-size: 11pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0; }
  .accent { height: 3pt; background: #16a34a; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .lines { margin-top: 10pt; } .lines thead { display: table-header-group; }
  .lines th { background: #14532d; color: #fff; font-size: 7.2pt; padding: 5pt 5pt; text-align: left; } .lines th.r { text-align: right; } .lines th.c { text-align: center; }
  .lines td { padding: 5pt 5pt; border-bottom: 0.5pt solid #e5e7eb; }
  .lines tr.alt td { background: #f7faf8; }
  .tot td { padding: 4pt 6pt; } .tot .big td { background: #ecf6ef; font-weight: bold; font-size: 10pt; border-top: 1pt solid #14532d; border-bottom: 1pt solid #14532d; }
  .sign { margin-top: 46pt; } .sign td { width: 50%; padding: 0 10pt; text-align: center; } .sign .ln { border-top: 0.75pt solid #6b7280; padding-top: 4pt; font-size: 7.4pt; color: #374151; }
</style></head>
<body>
  <table><tr>
    <td style="width:62pt; vertical-align:middle"><?php if ($logo): ?><img src="<?= $logo ?>" style="width:56pt"><?php endif; ?></td>
    <td style="padding-left:6pt; vertical-align:middle">
      <div class="co"><?= e(strtoupper(company_name())) ?></div>
      <div style="font-size:7.6pt; color:#374151"><?= e($addr) ?><br><?= e(setting('company_phone', '')) ?>
        <?php if (setting('company_gstin')): ?><br><b>GSTIN: <?= e(setting('company_gstin')) ?></b><?php endif; ?></div>
    </td>
    <td style="width:170pt; vertical-align:middle">
      <div class="doc-title">GOODS NOTE</div>
      <div style="text-align:center; font-size:7.4pt; padding-top:4pt">Goods taken by supplier</div>
    </td>
  </tr></table>
  <div class="accent"></div>
  <table><tr>
    <td style="width:58%; padding-right:6pt"><div class="box">
      <div class="lbl">Taken by (supplier)</div>
      <div class="b" style="font-size:9.5pt; margin-top:2pt"><?= e(strtoupper($g['supplier_name'])) ?></div>
      <?php if (trim((string) $g['address']) !== ''): ?><div><?= nl2br(e(trim($g['address']))) ?></div><?php endif; ?>
      <?php if ($g['phone']): ?><div>Ph: <?= e($g['phone']) ?></div><?php endif; ?>
      <?php if ($g['gstin']): ?><div>GSTIN: <b><?= e($g['gstin']) ?></b></div><?php endif; ?>
    </div></td>
    <td><div class="box">
      <table><tr><td><div class="lbl">Entry No.</div><div class="b" style="font-size:10pt; margin-top:2pt"><?= e($g['entry_no']) ?></div></td>
        <td class="r"><div class="lbl">Date</div><div class="b" style="margin-top:2pt"><?= $d($g['entry_date']) ?></div></td></tr></table>
      <?php if ($g['note']): ?><div class="lbl" style="margin-top:6pt">Note</div><div><?= e($g['note']) ?></div><?php endif; ?>
    </div></td>
  </tr></table>

  <table class="lines">
    <thead><tr><th style="width:22pt" class="c">#</th><th style="width:80pt">Part No.</th><th>Description</th>
      <th class="r" style="width:50pt">Qty</th><th class="r" style="width:66pt">Rate</th><th class="r" style="width:74pt">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($g['lines'] as $n => $l): ?>
      <tr class="<?= $n % 2 ? 'alt' : '' ?>"><td class="c"><?= $n + 1 ?></td><td><?= e($l['part_number']) ?></td><td><?= e($l['description']) ?></td>
        <td class="r"><?= $qty($l['qty']) ?></td><td class="r"><?= money($l['rate']) ?></td><td class="r"><?= money($l['amount']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <table style="margin-top:8pt"><tr>
    <td style="width:55%; padding-right:10pt">
      <div class="lbl">Amount in words</div>
      <div style="margin-top:2pt"><?= e(amount_words($total)) ?></div>
      <div class="muted" style="margin-top:8pt; font-size:7pt">Rates are the agreed final prices. The goods left our stock on <?= $d($g['entry_date']) ?>;
        the amount is taken off what we owe the supplier and shows in the supplier statement.</div>
    </td>
    <td><table class="tot">
      <tr><td>Items</td><td class="r"><?= count($g['lines']) ?> · qty <?= $qty(array_sum(array_column($g['lines'], 'qty'))) ?></td></tr>
      <tr class="big"><td>Total</td><td class="r">Rs. <?= money($total) ?></td></tr>
      <?php if ($g['received'] > 0.005): ?>
      <tr><td>Received now</td><td class="r">Rs. <?= money($g['received']) ?></td></tr>
      <?php endif; ?>
      <tr><td><?= $g['received'] > 0.005 ? 'Balance — set against our dues' : 'Set against our dues' ?></td><td class="r b">Rs. <?= money(max(0, $rest)) ?></td></tr>
    </table></td>
  </tr></table>

  <table class="sign"><tr>
    <td><div class="ln">Received the above goods — <?= e($g['supplier_name']) ?></div></td>
    <td><div class="ln">For <?= e(company_name()) ?> — authorised signatory</div></td>
  </tr></table>
  <div style="margin-top:18pt; font-size:6.8pt; color:#6b7280">Computer generated goods note<?= $g['made_by'] ? ' · entered by ' . e($g['made_by']) : '' ?> · printed <?= $d(today()) ?>.</div>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/**
 * Buttons for the frozen last column of a supplier statement row: goods taken by the supplier → its own goods note PDF
 * (open / download), purchase → open the bill, return → open the debit note. '' for rows without a document.
 */
function supplier_row_actions(string $type, int $id, string $edit = ''): string
{
    $b = fn(string $href, string $icon, string $title, bool $blank = false) => '<a class="btn btn-sm btn-icon btn-outline-secondary" href="' . e(url($href)) . '" title="' . $title . '"'
        . ($blank ? ' target="_blank"' : '') . '><i class="bi ' . $icon . '"></i></a>';
    return match ($type) {
        'goods'    => $b('admin/suppliers/goods_pdf.php?id=' . $id, 'bi-file-earmark-pdf', 'Goods note PDF', true) . ' ' . $b('admin/suppliers/goods_pdf.php?id=' . $id . '&dl=1', 'bi-download', 'Download goods note PDF'),
        'purchase' => $b('admin/purchases/view.php?id=' . $id, 'bi-eye', 'Open purchase bill'),
        'return'   => $b('admin/purchases/return.php?id=' . $id, 'bi-eye', 'Open debit note'),
        // a payment: its receipt, and Delete (same as the Payments tab; handled by admin/suppliers/view.php action=del_pay)
        'payment'  => $b('admin/suppliers/receipt.php?id=' . $id, 'bi-receipt', 'Receipt: old balance, paid, balance now', true) . $edit
            . (can('payments.delete') ? ' <form method="post" class="d-inline" action="' . e(url('admin/suppliers/view.php?id=' . (int) scalar("SELECT supplier_id FROM supplier_payments WHERE id = ?", [$id]))) . '" onsubmit="return confirm(\'Delete this payment entry?\')">' . csrf_field()
               . '<input type="hidden" name="action" value="del_pay"><input type="hidden" name="pid" value="' . $id . '"><input type="hidden" name="back" value="statement">'
               . '<button class="btn btn-sm btn-icon btn-outline-danger" title="Delete this payment"><i class="bi bi-trash"></i></button></form>' : ''),
        default    => '',
    };
}
