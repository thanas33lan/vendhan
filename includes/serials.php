<?php
/**
 * Serial numbers — products where every unit has its own number (batteries, inverters …), switched on per product
 * (items.has_serial, V031). The serials typed on a purchase / bill line are kept on the line (purchase_items.serials,
 * invoice_items.serials — printed under the product name) and in item_serials, the register of every unit:
 *   in_stock  bought on purchase_id (or typed on a bill that was later cancelled / edited out)
 *   sold      on invoice_id (sold_on); a serial never purchased is added straight as sold
 * Serials are optional (the shop's choice): nothing here ever blocks saving a purchase or a bill.
 */
require_once __DIR__ . '/db.php';

/** Is the serial-number update (V031) on this database? */
function serials_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT 1 FROM item_serials LIMIT 1"); scalar("SELECT has_serial FROM items LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/** Serials as typed / scanned → clean unique list (one per line, comma or semicolon also separate; at most 80 characters each). */
function serials_parse(?string $text): array
{
    $out = [];
    foreach (preg_split('/[\r\n,;]+/', (string) $text) as $s) {
        $s = mb_substr(trim(preg_replace('/\s+/', ' ', $s)), 0, 80);
        if ($s !== '' && !in_array(mb_strtoupper($s), array_map('mb_strtoupper', $out), true)) $out[] = $s;
    }
    return $out;
}

/** The stored form of a line's serials (one per line), or null. */
function serials_text(array $serials): ?string
{
    return $serials ? implode("\n", $serials) : null;
}

/** Purchase: the units of a product came in — into stock, from this purchase. */
function serials_purchased(int $itemId, array $serials, int $purchaseId): void
{
    if (!serials_ready() || !$serials) return;
    foreach ($serials as $s) {
        $row = one("SELECT id FROM item_serials WHERE item_id = ? AND serial = ?", [$itemId, $s]);
        if ($row) q("UPDATE item_serials SET status = 'in_stock', purchase_id = ?, invoice_id = NULL, sold_on = NULL WHERE id = ?", [$purchaseId, $row['id']]);
        else insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'in_stock', 'purchase_id' => $purchaseId]);
    }
}

/**
 * Bill: the units went out on this bill. Returns warnings (never blocks): serials that were not in stock — never
 * purchased (added as sold) or already sold on another bill (moved to this one).
 */
function serials_sold(int $itemId, array $serials, int $invoiceId, string $date): array
{
    if (!serials_ready() || !$serials) return [];
    $warn = [];
    foreach ($serials as $s) {
        $row = one("SELECT s.id, s.status, s.invoice_id, i.invoice_no FROM item_serials s LEFT JOIN invoices i ON i.id = s.invoice_id
                    WHERE s.item_id = ? AND s.serial = ?", [$itemId, $s]);
        if (!$row) {
            insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'sold', 'invoice_id' => $invoiceId, 'sold_on' => $date]);
            $warn[] = "$s was not in stock (never entered on a purchase)";
            continue;
        }
        if ($row['status'] === 'sold' && (int) $row['invoice_id'] !== $invoiceId)
            $warn[] = "$s was already sold" . ($row['invoice_no'] ? ' on bill ' . $row['invoice_no'] : '');
        q("UPDATE item_serials SET status = 'sold', invoice_id = ?, sold_on = ? WHERE id = ?", [$invoiceId, $date, $row['id']]);
    }
    return $warn;
}

/** Bill cancelled / about to be saved again: its serials go back to stock (or away, when they never came from a purchase). */
function serials_release_invoice(int $invoiceId): void
{
    if (!serials_ready()) return;
    q("DELETE FROM item_serials WHERE invoice_id = ? AND purchase_id IS NULL", [$invoiceId]);
    q("UPDATE item_serials SET status = 'in_stock', invoice_id = NULL, sold_on = NULL WHERE invoice_id = ?", [$invoiceId]);
}

/** All serial lines of a saved bill → the register (after its lines are written). Returns warnings. */
function serials_sell_invoice(int $invoiceId, string $date): array
{
    if (!serials_ready()) return [];
    $warn = [];
    foreach (all("SELECT item_id, serials FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL AND serials IS NOT NULL", [$invoiceId]) as $li)
        $warn = array_merge($warn, serials_sold((int) $li['item_id'], serials_parse($li['serials']), $invoiceId, $date));
    return $warn;
}

/** Serials of a product in stock (for the bill's picker), oldest purchase first. */
function serials_in_stock(int $itemId, string $q = '', int $limit = 300): array
{
    if (!serials_ready()) return [];
    $w = $q !== '' ? " AND serial LIKE ?" : '';
    return array_column(all("SELECT serial FROM item_serials WHERE item_id = ? AND status = 'in_stock'$w ORDER BY id LIMIT " . (int) $limit,
                            $q !== '' ? [$itemId, '%' . $q . '%'] : [$itemId]), 'serial');
}

/** Small text under a product name on bills / PDFs: "S/N: A1, A2". '' when none. */
function serials_note(?string $text, string $prefix = 'S/N: '): string
{
    $s = serials_parse($text);
    return $s ? $prefix . implode(', ', $s) : '';
}
