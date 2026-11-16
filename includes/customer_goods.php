<?php
/**
 * Goods a customer gives the shop (the shop buys material from them).
 * Items go into stock; the total is credited to the customer's account (customer_balance(), customer_ledger()).
 * Not a supplier purchase, so it stays out of the GST purchase register.
 */
require_once __DIR__ . '/functions.php';

/** Next entry number: GR/<FY>/0001 */
function next_goods_no(): string
{
    return next_doc_no('customer_goods', 'entry_no', 'GR');
}

/**
 * Save one goods entry with its lines and stock-in movements. Runs its own transaction.
 * $lines: [['item_id' => int, 'qty' => float, 'rate' => float], ...]
 */
function create_customer_goods(int $customerId, string $date, array $lines, ?string $note, int $userId): int
{
    $c = one("SELECT id, name FROM customers WHERE id = ?", [$customerId]);
    if (!$c) throw new RuntimeException('Customer not found.');
    $clean = customer_goods_clean_lines($lines);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $no = next_goods_no();
        $gid = (int) insert('customer_goods', [
            'customer_id' => $customerId, 'entry_no' => $no, 'entry_date' => $date ?: today(),
            'total' => 0, 'note' => trim((string) $note) ?: null, 'created_by' => $userId,
        ]);
        $total = 0.0;
        foreach ($clean as $l) {
            $item = one("SELECT id, part_number, name FROM items WHERE id = ?", [$l['item_id']]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $amt = round($l['qty'] * $l['rate'], 2);
            $total += $amt;
            insert('customer_goods_items', [
                'goods_id' => $gid, 'item_id' => $item['id'], 'part_number' => $item['part_number'],
                'description' => $item['name'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'amount' => $amt,
            ]);
            move_stock((int) $item['id'], $l['qty'], 'purchase', 'customer_goods', $gid, "Goods from customer {$c['name']} ($no)");
        }
        q("UPDATE customer_goods SET total = ? WHERE id = ?", [round($total, 2), $gid]);
        $pdo->commit();
        return $gid;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Valid lines only (product chosen, qty > 0); throws when none are left. */
function customer_goods_clean_lines(array $lines): array
{
    $clean = [];
    foreach ($lines as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 2);
        $rate = round((float) ($l['rate'] ?? 0), 2);
        if ((int) ($l['item_id'] ?? 0) <= 0 || $qty <= 0) continue;
        if ($rate < 0) throw new RuntimeException('Rate cannot be negative.');
        $clean[] = ['item_id' => (int) $l['item_id'], 'qty' => $qty, 'rate' => $rate];
    }
    if (!$clean) throw new RuntimeException('Add at least one product with a quantity.');
    return $clean;
}

/**
 * Edit a goods entry: new date / note / lines. Entry no. and customer stay the same.
 * Stock moves only by the difference per product (qty 2 -> 3 = one +1 movement; removed product = taken back out).
 */
function update_customer_goods(int $goodsId, string $date, array $lines, ?string $note): void
{
    $g = one("SELECT * FROM customer_goods WHERE id = ?", [$goodsId]);
    if (!$g) throw new RuntimeException('Goods entry not found.');
    $clean = customer_goods_clean_lines($lines);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $old = [];
        foreach (all("SELECT item_id, qty FROM customer_goods_items WHERE goods_id = ?", [$goodsId]) as $l) {
            $old[(int) $l['item_id']] = ($old[(int) $l['item_id']] ?? 0) + (float) $l['qty'];
        }
        q("DELETE FROM customer_goods_items WHERE goods_id = ?", [$goodsId]);
        $new = [];
        $total = 0.0;
        foreach ($clean as $l) {
            $item = one("SELECT id, part_number, name FROM items WHERE id = ?", [$l['item_id']]);
            if (!$item) throw new RuntimeException('A chosen product no longer exists.');
            $amt = round($l['qty'] * $l['rate'], 2);
            $total += $amt;
            insert('customer_goods_items', [
                'goods_id' => $goodsId, 'item_id' => $item['id'], 'part_number' => $item['part_number'],
                'description' => $item['name'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'amount' => $amt,
            ]);
            $new[(int) $item['id']] = ($new[(int) $item['id']] ?? 0) + $l['qty'];
        }
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $itemId) {
            $diff = round(($new[$itemId] ?? 0) - ($old[$itemId] ?? 0), 2);
            if (abs($diff) < 0.001) continue;
            move_stock($itemId, $diff, $diff > 0 ? 'purchase' : 'adjustment', 'customer_goods', $goodsId, 'Goods entry ' . $g['entry_no'] . ' edited');
        }
        q("UPDATE customer_goods SET entry_date = ?, note = ?, total = ? WHERE id = ?",
          [$date ?: $g['entry_date'], trim((string) $note) ?: null, round($total, 2), $goodsId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Delete a goods entry: takes its items back out of stock and removes the credit from the customer's account. */
function delete_customer_goods(int $goodsId): array
{
    $g = one("SELECT * FROM customer_goods WHERE id = ?", [$goodsId]);
    if (!$g) throw new RuntimeException('Goods entry not found.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach (all("SELECT item_id, qty FROM customer_goods_items WHERE goods_id = ?", [$goodsId]) as $l) {
            move_stock((int) $l['item_id'], -(float) $l['qty'], 'adjustment', 'customer_goods', $goodsId, 'Goods entry ' . $g['entry_no'] . ' deleted');
        }
        q("DELETE FROM customer_goods_items WHERE goods_id = ?", [$goodsId]);
        q("DELETE FROM customer_goods WHERE id = ?", [$goodsId]);
        $pdo->commit();
        return $g;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** "EXIDE 35AH ×2, SCRAP ×1" — short description of an entry's items for ledgers / statements. */
function customer_goods_summary(int $goodsId): string
{
    $parts = [];
    foreach (all("SELECT description, qty FROM customer_goods_items WHERE goods_id = ? ORDER BY id", [$goodsId]) as $l) {
        $q = rtrim(rtrim(number_format((float) $l['qty'], 2, '.', ''), '0'), '.');
        $parts[] = $l['description'] . ($q !== '1' ? ' ×' . $q : '');
    }
    return implode(', ', $parts);
}
