<?php
/**
 * Purchase orders (migration V038): what we ask a supplier to send. Nothing moves until the goods come —
 * "Receive goods" opens the purchase entry filled with what is still to come; saving that purchase calls
 * po_receive(), which adds the received quantities to the order's lines (by product) and sets the status:
 * open → partial → received. A cancelled order cannot be received.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/stock_ops.php';

function purchase_orders_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'purchase_orders'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function next_po_no(): string { return next_doc_no('purchase_orders', 'po_no', 'PO'); }

/**
 * Save an order (new, or $id to change an open one). $d: supplier_id, po_date, expected_date, notes,
 * lines => [[item_id, qty, rate (before GST), gst], …]. Returns the id.
 */
function save_purchase_order(array $d, int $userId, int $id = 0): int
{
    if (!purchase_orders_ready()) throw new RuntimeException('Purchase orders need the database update (migration V038).');
    $sid = (int) ($d['supplier_id'] ?? 0);
    if (!$sid || !scalar("SELECT 1 FROM suppliers WHERE id = ?", [$sid])) throw new RuntimeException('Choose the supplier.');
    $old = $id ? one("SELECT * FROM purchase_orders WHERE id = ?", [$id]) : null;
    if ($id && !$old) throw new RuntimeException('Order not found.');
    if ($old && $old['status'] !== 'open') throw new RuntimeException('Only an open order (nothing received yet) can be changed.');
    $lines = [];
    foreach ((array) ($d['lines'] ?? []) as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 3);
        $item = one("SELECT id, part_number, name FROM items WHERE id = ?", [(int) ($l['item_id'] ?? 0)]);
        if ($qty <= 0 || !$item) continue;
        $lines[] = ['item' => $item, 'qty' => $qty, 'rate' => max(0, round((float) ($l['rate'] ?? 0), 2)), 'gst' => max(0, (float) ($l['gst'] ?? 0))];
    }
    if (!$lines) throw new RuntimeException('Add at least one product with a quantity.');
    $date = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v : null;
    return in_tx(function () use ($d, $sid, $old, $id, $lines, $userId, $date) {
        $head = ['supplier_id' => $sid, 'po_date' => $date($d['po_date'] ?? '') ?: today(), 'expected_date' => $date($d['expected_date'] ?? ''),
                 'notes' => mb_substr(trim((string) ($d['notes'] ?? '')), 0, 400) ?: null];
        if ($old) { update('purchase_orders', $head, 'id = :id', ['id' => $id]); q("DELETE FROM purchase_order_items WHERE order_id = ?", [$id]); }
        else $id = insert('purchase_orders', $head + ['po_no' => next_po_no(), 'created_by' => $userId]);
        $sub = $gst = 0.0;
        foreach ($lines as $l) {
            $amt = round($l['qty'] * $l['rate'], 2);
            $sub += $amt; $gst += $amt * $l['gst'] / 100;
            insert('purchase_order_items', ['order_id' => $id, 'item_id' => $l['item']['id'], 'part_number' => $l['item']['part_number'],
                                            'description' => $l['item']['name'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'gst_rate' => $l['gst'], 'amount' => $amt]);
        }
        q("UPDATE purchase_orders SET subtotal = ?, gst_amount = ?, total = ? WHERE id = ?", [round($sub, 2), round($gst, 2), round($sub + $gst, 2), $id]);
        return $id;
    });
}

/** Lines still to come: qty − received, for the purchase entry. */
function po_pending_lines(int $id): array
{
    return all("SELECT l.*, i.hsn_code, i.sale_price, i.mrp, i.has_serial, GREATEST(0, l.qty - l.received_qty) AS pending
                FROM purchase_order_items l LEFT JOIN items i ON i.id = l.item_id WHERE l.order_id = ? AND l.qty > l.received_qty ORDER BY l.id", [$id]);
}

/** A purchase was saved against the order: add what came (by product) and set the status. */
function po_receive(int $id, int $purchaseId): void
{
    if (!purchase_orders_ready()) return;
    $po = one("SELECT * FROM purchase_orders WHERE id = ?", [$id]);
    if (!$po || $po['status'] === 'cancelled') return;
    $came = [];
    foreach (all("SELECT item_id, SUM(qty + free_qty) q FROM purchase_items WHERE purchase_id = ? GROUP BY item_id", [$purchaseId]) as $r) $came[(int) $r['item_id']] = (float) $r['q'];
    foreach (all("SELECT * FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id]) as $l) {
        $iid = (int) $l['item_id'];
        if (empty($came[$iid])) continue;
        $take = min($came[$iid], max(0, (float) $l['qty'] - (float) $l['received_qty']));
        if ($take <= 0) continue;
        q("UPDATE purchase_order_items SET received_qty = received_qty + ? WHERE id = ?", [$take, $l['id']]);
        $came[$iid] -= $take;
    }
    $left = (float) scalar("SELECT COALESCE(SUM(GREATEST(0, qty - received_qty)), 0) FROM purchase_order_items WHERE order_id = ?", [$id]);
    $got = (float) scalar("SELECT COALESCE(SUM(received_qty), 0) FROM purchase_order_items WHERE order_id = ?", [$id]);
    q("UPDATE purchase_orders SET status = ?, last_purchase_id = ? WHERE id = ?", [$left <= 0.0005 ? 'received' : ($got > 0 ? 'partial' : 'open'), $purchaseId, $id]);
}

/** WhatsApp text of an order for the supplier. */
function po_whatsapp_text(int $id): string
{
    $po = one("SELECT o.*, s.name FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE o.id = ?", [$id]);
    $t = "Purchase order {$po['po_no']} from " . company_name() . "\nDate: " . date('d-M-Y', strtotime($po['po_date']))
       . ($po['expected_date'] ? "\nPlease send by: " . date('d-M-Y', strtotime($po['expected_date'])) : '') . "\n";
    foreach (all("SELECT * FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id]) as $n => $l)
        $t .= "\n" . ($n + 1) . '. ' . $l['description'] . ($l['part_number'] ? ' (' . $l['part_number'] . ')' : '') . ' — ' . qty_fmt($l['qty']);
    if ($po['notes']) $t .= "\n\nNote: " . $po['notes'];
    return $t . "\n\nThank you.";
}
