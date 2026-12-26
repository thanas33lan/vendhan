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

/**
 * Mobile phone shops (Settings → "Mobile phones: IMEI numbers"): serial numbers are called "serial / IMEI numbers" on every
 * screen, printed as "IMEI:" on bills, and a photo is read for IMEI numbers (15 digits) that the person confirms.
 */
function serials_imei(): bool
{
    return serials_ready() && setting('serials_imei', '0') === '1';
}

/** An IMEI: 15 digits, the last one a check digit (Luhn) — the same test as imeiOk() in serial_find.js. */
function imei_ok(string $s): bool
{
    if (!preg_match('/^\d{15}$/', $s)) return false;
    $t = 0;
    for ($i = 0; $i < 15; $i++) { $d = (int) $s[$i]; if ($i % 2) { $d *= 2; if ($d > 9) $d -= 9; } $t += $d; }
    return $t % 10 === 0;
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

/** Warranty dates and units the company gave as new ones (V075)? */
function serials_claims_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT warranty_until FROM item_serials LIMIT 1"); scalar("SELECT 1 FROM service_claims LIMIT 1"); scalar("SELECT warranty_months FROM items LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/**
 * The number a unit has now: the company gave a new one for it under warranty (includes/warranty.php), maybe more than once. The bill keeps
 * the number it was sold with. $invoiceId: only units replaced on this bill.
 */
function serials_current(int $itemId, string $serial, ?int $invoiceId = null): string
{
    if (!serials_claims_ready()) return $serial;
    for ($i = 0; $i < 10; $i++) {
        $n = one("SELECT serial_in FROM service_claims WHERE item_id = ? AND serial_out = ? AND outcome = 'replaced'" . ($invoiceId ? ' AND invoice_id = ' . $invoiceId : '') . " ORDER BY id DESC LIMIT 1", [$itemId, $serial]);
        if (!$n || (string) $n['serial_in'] === '') break;
        $serial = $n['serial_in'];
    }
    return $serial;
}

/** The last day of a warranty of so many months from a date; null = no warranty known. */
function warranty_end(?string $from, $months): ?string
{
    $months = (int) $months;
    if (!$from || $months <= 0) return null;
    [$y, $m, $d] = array_map('intval', explode('-', substr($from, 0, 10)));
    $m += $months; $y += intdiv($m - 1, 12); $m = ($m - 1) % 12 + 1;
    return sprintf('%04d-%02d-%02d', $y, $m, min($d, (int) date('t', mktime(0, 0, 0, $m, 1, $y))));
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
    $claims = serials_claims_ready();
    $until = $claims ? warranty_end($date, scalar("SELECT warranty_months FROM items WHERE id = ?", [$itemId])) : null;
    foreach ($serials as $s) {
        $s = serials_current($itemId, $s, $invoiceId);   // replaced under warranty: the customer has the new unit
        $row = one("SELECT s.id, s.status, s.invoice_id, i.invoice_no FROM item_serials s LEFT JOIN invoices i ON i.id = s.invoice_id
                    WHERE s.item_id = ? AND s.serial = ?", [$itemId, $s]);
        if (!$row) {
            insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'sold', 'invoice_id' => $invoiceId, 'sold_on' => $date] + ($claims ? ['warranty_until' => $until] : []));
            $warn[] = "$s was not in stock (never entered on a purchase)";
            continue;
        }
        if ($row['status'] === 'sold' && (int) $row['invoice_id'] !== $invoiceId)
            $warn[] = "$s was already sold" . ($row['invoice_no'] ? ' on bill ' . $row['invoice_no'] : '');
        if ($row['status'] === 'returned') $warn[] = "$s was returned to the supplier";
        q("UPDATE item_serials SET status = 'sold', invoice_id = ?, sold_on = ? WHERE id = ?", [$invoiceId, $date, $row['id']]);
        if ($claims) q("UPDATE item_serials SET warranty_until = ? WHERE id = ? AND (claim_id IS NULL OR warranty_until IS NULL)", [$until, $row['id']]);
    }
    return $warn;
}

/** Bill cancelled / about to be saved again: its serials go back to stock (or away, when they never came from a purchase). */
function serials_release_invoice(int $invoiceId): void
{
    if (!serials_ready()) return;
    $claims = serials_claims_ready();   // a new unit from the company stays: it comes into stock
    q("DELETE FROM item_serials WHERE invoice_id = ? AND purchase_id IS NULL" . ($claims ? ' AND claim_id IS NULL' : ''), [$invoiceId]);
    if ($claims) q("UPDATE item_serials SET warranty_until = NULL WHERE invoice_id = ? AND claim_id IS NULL", [$invoiceId]);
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

/**
 * Numbers entered on the product itself (app: New / Edit product): units on the shelf, not from a purchase yet (purchase_id NULL).
 * The stock quantity is not touched. A number already on the register stays as it is. Returns [how many were added, notes].
 */
function serials_add_to_item(int $itemId, array $serials): array
{
    if (!serials_ready()) return [0, []];
    $n = 0; $notes = [];
    foreach ($serials as $s) {
        $row = one("SELECT status FROM item_serials WHERE item_id = ? AND serial = ?", [$itemId, $s]);
        if ($row) { $notes[] = "$s " . ['in_stock' => 'was already added', 'sold' => 'is already sold', 'returned' => 'was returned to the supplier'][$row['status']]; continue; }
        insert('item_serials', ['item_id' => $itemId, 'serial' => $s, 'status' => 'in_stock']);
        $n++;
    }
    return [$n, $notes];
}

/** May this login correct / remove a number in stock? One that came with a purchase is on that bill too, so it needs "edit purchases". */
function serials_can_change(?int $purchaseId): bool
{
    return can('items.edit') && (!$purchaseId || can('purchases.edit'));
}

/**
 * A wrongly entered number of a unit in stock: corrected ($new), or taken off ($new = null). One that came with a purchase is
 * changed on that purchase's line as well, so both always show the same. The stock quantity is not touched.
 * Sold and returned units stay: they are on a bill. Returns the number as saved; throws a readable message.
 */
function serials_change(int $itemId, string $serial, ?string $new = null): string
{
    if (!serials_ready()) throw new RuntimeException('Serial numbers need a website update.');
    if ($new !== null) {
        $L = serials_parse($new);
        if (count($L) !== 1) throw new RuntimeException($L ? 'Enter one serial number only.' : 'Enter the serial number.');
        $new = $L[0];
    }
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $r = one("SELECT s.id, s.serial, s.status, s.purchase_id, i.invoice_no, p.supplier_id FROM item_serials s LEFT JOIN invoices i ON i.id = s.invoice_id LEFT JOIN purchases p ON p.id = s.purchase_id
                  WHERE s.item_id = ? AND s.serial = ? FOR UPDATE", [$itemId, trim($serial)]);
        if (!$r) throw new RuntimeException('This serial number is not on the product any more. Open the product again.');
        if ($r['status'] === 'sold') throw new RuntimeException($r['serial'] . ' is already sold' . ($r['invoice_no'] ? ' on bill ' . $r['invoice_no'] : '') . '. Correct it on the bill.');
        if ($r['status'] !== 'in_stock') throw new RuntimeException($r['serial'] . ' was returned to the supplier, so it stays.');
        $pid = (int) $r['purchase_id'];
        if (!serials_can_change($pid)) throw new RuntimeException('This number came with a purchase, and your login may not edit purchases. Ask the admin.');
        if ($pid && !party_allowed('supplier', (int) $r['supplier_id'])) throw new RuntimeException('This number came with a purchase of another login. Ask the admin.');
        if ($new !== null && one("SELECT id FROM item_serials WHERE item_id = ? AND serial = ? AND id <> ?", [$itemId, $new, $r['id']])) throw new RuntimeException($new . ' is already on this product.');
        if ($pid) {
            $up = mb_strtoupper($r['serial']);
            foreach (all("SELECT id, serials FROM purchase_items WHERE purchase_id = ? AND item_id = ? AND serials IS NOT NULL ORDER BY id", [$pid, $itemId]) as $l) {
                $list = serials_parse($l['serials']); $hit = false;
                foreach ($list as $k => $s) {
                    if (mb_strtoupper($s) !== $up) continue;
                    $hit = true;
                    if ($new === null) unset($list[$k]); else $list[$k] = $new;
                }
                if ($hit) q("UPDATE purchase_items SET serials = ? WHERE id = ?", [serials_text(array_values($list)), $l['id']]);
            }
        }
        if ($new === null) q("DELETE FROM item_serials WHERE id = ?", [$r['id']]);
        else q("UPDATE item_serials SET serial = ? WHERE id = ?", [$new, $r['id']]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) { if ($own) $pdo->rollBack(); throw $e; }
    return $new ?? $r['serial'];
}

/** Small text under a product name on bills / PDFs: "S/N: A1, A2". '' when none. */
function serials_note(?string $text, ?string $prefix = null): string
{
    $prefix ??= serials_imei() ? 'IMEI: ' : 'S/N: ';
    $s = serials_parse($text);
    return $s ? $prefix . implode(', ', $s) : '';
}

/**
 * The serial numbers under a product on bills: one below the other, numbered and set in ("1) A1"); a single one stays "S/N: A1".
 * $from / $n: only a part of a long list (a PDF table row cannot go over two pages, so long lists are printed in several rows).
 */
const SERIALS_PER_ROW = 12;
function serials_html(?string $text, string $style = '', int $from = 0, ?int $n = null): string
{
    $s = serials_parse($text);
    if (!$s) return '';
    $word = serials_imei() ? 'IMEI:' : 'S/N:';
    if (count($s) === 1) return $from ? '' : '<div style="' . $style . '">' . $word . ' ' . e($s[0]) . '</div>';
    $h = $from ? '' : '<div style="' . $style . '">' . $word . '</div>';
    foreach (array_slice($s, $from, $n, true) as $k => $x) $h .= '<div style="padding-left:10pt;' . $style . '">' . ($k + 1) . ') ' . e($x) . '</div>';
    return $h;
}

/**
 * A scanned QR / barcode or a typed number → the units (and so the products) it may mean, best first:
 *   exact    the number itself, also inside a longer QR ("S/N:EAE4447A406565;MFG:11/26", a web address, several lines)
 *   part     typed / scanned only partly (4 letters or more of a number)
 *   similar  never entered here, but the products whose numbers look the same (same length, same start): only a hint
 * $guess = false: only exact. Rows: item_id, serial, status, purchase_id, invoice_id, sold_on, match. Only products this login may see.
 */
function serials_find(string $code, bool $guess = true, int $limit = 20): array
{
    $code = trim($code);
    if (!serials_ready() || mb_strlen($code) < 3) return [];
    $cols = "SELECT s.id, s.item_id, s.serial, s.status, s.purchase_id, s.invoice_id, s.sold_on FROM item_serials s JOIN items i ON i.id = s.item_id AND i.active = 1 WHERE " . item_sql('s.item_id');
    $tag = fn(array $rows, string $m) => array_map(fn($r) => $r + ['match' => $m], $rows);
    $words = serials_code_words($code);
    $rows = all("$cols AND s.serial IN (" . implode(',', array_fill(0, count($words), '?')) . ") ORDER BY s.status = 'in_stock' DESC, CHAR_LENGTH(s.serial) DESC, s.id DESC LIMIT " . (int) $limit, $words);
    if ($rows) return $tag($rows, 'exact');
    if (!$guess || mb_strlen($code) < 4 || !preg_match('/\d/', $code) || (preg_match('/\s/', $code) && !serials_is_qr($code))) return [];   // a product name being typed
    $like = fn(string $s) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    $rows = all("$cols AND s.serial LIKE ? ORDER BY s.status = 'in_stock' DESC, s.id DESC LIMIT " . (int) $limit, ['%' . $like($code) . '%']);
    if ($rows) return $tag($rows, 'part');
    foreach ($words as $w) {   // same batch: EAE4447A4065|99 ~ EAE4447A4065|65
        if (mb_strlen($w) < 8 || !preg_match('/\d/', $w)) continue;
        for ($n = mb_strlen($w) - 1; $n >= max(6, (int) ceil(mb_strlen($w) / 2)); $n--) {
            $ids = all("SELECT MAX(s.id) id FROM item_serials s JOIN items i ON i.id = s.item_id AND i.active = 1 WHERE " . item_sql('s.item_id') . " AND s.serial LIKE ? AND CHAR_LENGTH(s.serial) = ? GROUP BY s.item_id ORDER BY id DESC LIMIT 5",
                       [$like(mb_substr($w, 0, $n)) . '%', mb_strlen($w)]);
            if ($ids) return $tag(all("$cols AND s.id IN (" . implode(',', array_map('intval', array_column($ids, 'id'))) . ") ORDER BY s.id DESC"), 'similar');
        }
    }
    return [];
}

/** The whole code and every word of it that can be a serial number / barcode / part number (at most 12). */
function serials_code_words(string $code): array
{
    $w = [mb_substr(trim($code), 0, 80)];
    foreach (preg_split('~[\s,;|/=&?#:"<>()\[\]{}]+~u', $code) ?: [] as $x) {
        $x = trim($x, " .-_'");
        if (mb_strlen($x) >= 4 && mb_strlen($x) <= 80 && preg_match('/\d/', $x)) $w[] = $x;
    }
    return array_slice(array_values(array_unique($w)), 0, 12);
}

/** Several fields in one code (a QR), not a typed word or name? */
function serials_is_qr(string $code): bool { return (bool) preg_match('~[;|=:/\r\n]~', $code); }

/**
 * Product search of the app and the website: $run(string $or, array $params) does the screen's own query with " OR …" added
 * to its name / code / barcode condition ($or may be ''). The number itself always counts; a part of a number or a number
 * that only looks the same is tried when nothing else was found. Returns [rows, item_id => unit]. The QR's part number / barcode counts too.
 */
function serials_search(string $code, callable $run): array
{
    $units = fn(array $found) => array_reduce($found, function ($o, $r) { $o[(int) $r['item_id']] ??= $r; return $o; }, []);
    $or = fn(array $u) => $u ? ' OR id IN (' . implode(',', array_keys($u)) . ')' : '';
    $u = $units(serials_find($code, false)); $sql = $or($u); $p = [];
    if (serials_is_qr($code) && ($words = array_slice(serials_code_words($code), 1))) {
        $in = implode(',', array_fill(0, count($words), '?'));
        $sql .= " OR barcode IN ($in) OR part_number IN ($in) OR mfr_part_no IN ($in)";
        $p = [...$words, ...$words, ...$words];
    }
    $rows = $run($sql, $p);
    if (!$rows && !$u && ($u = $units(serials_find($code)))) $rows = $run($or($u), []);
    // the scanned unit's product comes first
    if ($u) usort($rows, fn($a, $b) => isset($u[(int) $b['id']]) <=> isset($u[(int) $a['id']]));
    return [$rows, $u];
}

/** A found unit for the screens: {serial, status, match, text}. Bill / supplier only for logins that may open them. */
function serials_unit_info(?array $r): ?array
{
    if (!$r) return null;
    $t = '';
    if ($r['match'] !== 'similar') {
        if ($r['status'] === 'sold') {
            $b = $r['invoice_id'] ? one("SELECT id, invoice_no, invoice_date, customer_name, customer_id FROM invoices WHERE id = ?", [$r['invoice_id']]) : null;
            $see = $b && can('bills.view') && scalar("SELECT 1 FROM invoices WHERE id = ? AND " . party_bill_sql(), [$b['id']]);
            $t = 'Sold' . ($r['sold_on'] ? ' on ' . date('d-m-Y', strtotime($r['sold_on'])) : '') . ($see ? ' · bill ' . $b['invoice_no'] . ' · ' . $b['customer_name'] : '');
        } elseif ($r['status'] === 'returned') {
            $c = serials_claims_ready() ? one("SELECT outcome, serial_in, sent_on FROM service_claims WHERE item_id = ? AND serial_out = ? ORDER BY id DESC LIMIT 1", [$r['item_id'], $r['serial']]) : null;
            $t = !$c ? 'Returned to the supplier' : ($c['outcome'] === 'replaced' ? 'Replaced under warranty, new number ' . $c['serial_in'] : 'Sent to the company on ' . date('d-m-Y', strtotime($c['sent_on'])));
        }
        else $t = 'In stock';
        if ($r['purchase_id'] && can('purchases.view')) {
            $b = one("SELECT p.bill_date, p.supplier_id, s.name FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$r['purchase_id']]);
            if ($b) $t .= ' · bought ' . date('d-m-Y', strtotime($b['bill_date'])) . ($b['name'] && party_allowed('supplier', (int) $b['supplier_id']) ? ' from ' . $b['name'] : '');
        }
    }
    return ['serial' => $r['serial'], 'status' => $r['status'], 'match' => $r['match'], 'text' => $t];
}
