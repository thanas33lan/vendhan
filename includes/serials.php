<?php
/**
 * Serial numbers — products where every unit has its own number (batteries, inverters …), switched on per product
 * (items.has_serial, V031). The serials typed on a purchase / bill line are kept on the line (purchase_items.serials,
 * invoice_items.serials — printed under the product name) and in item_serials, the register of every unit:
 *   in_stock  bought on purchase_id (or typed on a bill that was later cancelled / edited out)
 *   sold      on invoice_id (sold_on); a serial never purchased is added straight as sold
 *   returned  sent back to the supplier on purchase return return_id (V032)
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

/**
 * Serial-number box on EVERY product line (purchase, bill photo, bill, Quick Bill, returns), not only on products
 * with "Has serial numbers" — Settings → Company & Invoice (serials_all_lines). Default: on, off for grocery shops.
 */
function serials_all_lines(): bool
{
    return serials_ready() && setting('serials_all_lines', function_exists('business_type') && business_type() !== 'spares' ? '0' : '1') === '1';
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

/** Are serials on purchase returns there (V032)? */
function serials_returns_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT return_id FROM item_serials LIMIT 1"); scalar("SELECT serials FROM purchase_return_items LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/** Purchase: the units of a product came in — into stock, from this purchase. */
function serials_purchased(int $itemId, array $serials, int $purchaseId): void
{
    if (!serials_ready() || !$serials) return;
    foreach ($serials as $s) {
        $row = one("SELECT id FROM item_serials WHERE item_id = ? AND serial = ?", [$itemId, $s]);
        if ($row) q("UPDATE item_serials SET status = 'in_stock', purchase_id = ?, invoice_id = NULL, sold_on = NULL" . (serials_returns_ready() ? ', return_id = NULL' : '') . " WHERE id = ?", [$purchaseId, $row['id']]);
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
        if ($row['status'] === 'returned') $warn[] = "$s was returned to the supplier";
        q("UPDATE item_serials SET status = 'sold', invoice_id = ?, sold_on = ? WHERE id = ?", [$invoiceId, $date, $row['id']]);
    }
    return $warn;
}

/** Bill cancelled / about to be saved again: its serials go back to stock (or away, when they never came from a purchase). */
function serials_release_invoice(int $invoiceId): void
{
    if (!serials_ready()) return;
    q("DELETE FROM item_serials WHERE invoice_id = ? AND purchase_id IS NULL", [$invoiceId]);
    // a unit sent back to the supplier and then billed by mistake goes back to "returned", not into stock
    q("UPDATE item_serials SET status = " . (serials_returns_ready() ? "IF(return_id IS NULL, 'in_stock', 'returned')" : "'in_stock'") . ", invoice_id = NULL, sold_on = NULL WHERE invoice_id = ?", [$invoiceId]);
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

/** Serials of a product in stock (the pickers on bills and returns), oldest first; $purchaseId: only from that purchase. */
function serials_in_stock(int $itemId, string $q = '', int $limit = 300, int $purchaseId = 0): array
{
    if (!serials_ready()) return [];
    $w = ''; $p = [$itemId];
    if ($q !== '') { $w .= " AND serial LIKE ?"; $p[] = '%' . $q . '%'; }
    if ($purchaseId > 0) { $w .= " AND purchase_id = ?"; $p[] = $purchaseId; }
    return array_column(all("SELECT serial FROM item_serials WHERE item_id = ? AND status = 'in_stock'$w ORDER BY id LIMIT " . (int) $limit, $p), 'serial');
}

/**
 * Purchase return: the units went back to the supplier. Returns warnings (never blocks): serials not in stock
 * (never entered, sold, or already returned) — still recorded as returned on this return.
 */
function serials_returned(int $itemId, array $serials, int $returnId): array
{
    if (!serials_returns_ready() || !$serials) return [];
    $warn = [];
    foreach ($serials as $s) {
        $row = one("SELECT id, status FROM item_serials WHERE item_id = ? AND serial = ?", [$itemId, $s]);
        if (!$row) {
            insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'returned', 'return_id' => $returnId]);
            $warn[] = "$s was not in stock (never entered on a purchase)";
            continue;
        }
        if ($row['status'] !== 'in_stock') $warn[] = "$s was " . ($row['status'] === 'sold' ? 'already sold' : 'already returned');
        q("UPDATE item_serials SET status = 'returned', return_id = ? WHERE id = ?", [$returnId, $row['id']]);
    }
    return $warn;
}

/** Purchase return deleted: its serials come back into stock (away, when they were only ever on this return). */
function serials_release_return(int $returnId): void
{
    if (!serials_returns_ready()) return;
    q("DELETE FROM item_serials WHERE return_id = ? AND purchase_id IS NULL AND invoice_id IS NULL", [$returnId]);
    q("UPDATE item_serials SET status = IF(invoice_id IS NULL, 'in_stock', 'sold'), return_id = NULL WHERE return_id = ?", [$returnId]);
}

/** Small text under a product name on bills / PDFs: "S/N: A1, A2". '' when none. */
function serials_note(?string $text, string $prefix = 'S/N: '): string
{
    $s = serials_parse($text);
    return $s ? $prefix . implode(', ', $s) : '';
}
