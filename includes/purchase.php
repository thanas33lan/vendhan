<?php
/**
 * Purchase saving, shared by manual entry (purchases/edit.php) and photo-based
 * bill entry (purchases/scan_review.php).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/serials.php';

/** Totals the way the purchase screen computes them: GST is added on top of qty × rate; a discount on the whole bill (with GST) comes off both. */
function purchase_totals(array $lines, float $other, float $discount = 0): array
{
    $subtotal = $gst = 0.0;
    foreach ($lines as $l) {
        $amt = (float) $l['qty'] * (float) $l['rate'];
        $subtotal += $amt;
        $gst += $amt * (float) $l['gst'] / 100;
    }
    if ($discount > 0 && $subtotal + $gst > 0) {
        $total = round($subtotal + $gst + $other - $discount, 2);
        $net = round($subtotal * (1 - $discount / ($subtotal + $gst)), 2);
        return ['subtotal' => $net, 'gst' => round($total - round($other, 2) - $net, 2), 'other' => round($other, 2), 'total' => $total];
    }
    return [
        'subtotal' => round($subtotal, 2),
        'gst'      => round($gst, 2),
        'other'    => round($other, 2),
        'total'    => round($subtotal + $gst + $other, 2),
    ];
}

/**
 * The rates of a saved purchase with 4 decimals, for editing it. Lines keep 2 decimals (721 with 18% GST = 611.0169 is kept as
 * 611.02), so saving them again would move the bill total by a few paise. Tried in turn: the rates as kept, worked back from the
 * line amounts, worked back from the price with GST — the first that gives the saved total is right, else the nearest.
 * $lines = purchase_items rows of purchase $p; returns the rates in the same order.
 */
function purchase_exact_rates(array $p, array $lines): array
{
    $kept = array_map(fn($l) => (float) $l['rate'], $lines);
    $same = fn(float $new, array $l) => abs(round($new, 2) - (float) $l['rate']) < 0.005 ? round($new, 4) : (float) $l['rate'];
    $tries = [$kept,
        array_map(fn($l) => (float) $l['qty'] > 0 ? $same((float) $l['amount'] / (float) $l['qty'], $l) : (float) $l['rate'], $lines),
        array_map(fn($l) => $same(round((float) $l['rate'] * (1 + $l['gst_rate'] / 100), 2) / (1 + $l['gst_rate'] / 100), $l), $lines)];
    $best = $kept; $off = INF;
    foreach ($tries as $rates) {
        $t = purchase_totals(array_map(fn($l, $r) => ['qty' => $l['qty'], 'rate' => $r, 'gst' => $l['gst_rate']], $lines, $rates), (float) $p['other_charges']);
        $d = abs($t['total'] - (float) $p['total']);
        if ($d < $off - 0.001) { $best = $rates; $off = $d; }
    }
    return $off > 1 ? $kept : $best;   // further off: not paise, but a discount on the bill (purchase_discount)
}

/**
 * Discount on the whole bill, with GST: bills brought in from the old software have it in their total only, not in the lines.
 * Worked out from the saved bill, so it needs no column; up to ₹1 is rounding, not a discount.
 */
function purchase_discount(array $p): float
{
    $rows = all("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$p['id']]);
    if (!$rows) return 0.0;
    $t = purchase_totals(array_map(fn($l, $r) => ['qty' => $l['qty'], 'rate' => $r, 'gst' => $l['gst_rate']], $rows, purchase_exact_rates($p, $rows)), (float) $p['other_charges']);
    $d = round($t['total'] - (float) $p['total'], 2);
    return $d > 1 ? $d : 0.0;
}

/**
 * Write a purchase, its lines, stock movements and the up-front payment.
 * MUST be called inside a transaction; the caller commits or rolls back.
 *
 * $p keys: supplier_id, bill_no, bill_date, other_charges, paid_amount, pay_mode, notes,
 *          lines => [[pn, name, hsn, qty, rate, gst, sell, mrp, item_id?, new_item?, serials?], ...]
 *          serials: the units' serial numbers as typed (one per line) — into the serial register (includes/serials.php);
 *          a line with serials is saved as one row per unit (qty 1, its serial); has_serial (0 / 1, optional) sets the
 *          product's "Has serial numbers" — without it, serials on the line switch it on
 * $autoCreateItems: true = old manual behaviour (unknown part number => new item).
 *   false = each line must carry item_id or new_item=true (photo flow: no silent creation).
 */
function create_purchase(array $p, int $userId, bool $autoCreateItems = true): int
{
    $pdo = db();
    if (!$pdo->inTransaction()) {
        throw new LogicException('create_purchase() must run inside a transaction.');
    }
    $t = purchase_totals($p['lines'], (float) ($p['other_charges'] ?? 0));
    $paid = max(0, min((float) ($p['paid_amount'] ?? 0), $t['total']));
    $billNo = trim((string) ($p['bill_no'] ?? ''));
    $billDate = ($p['bill_date'] ?? '') ?: today();

    $purchaseId = insert('purchases', [
        'supplier_id'   => (int) $p['supplier_id'],
        'bill_no'       => $billNo !== '' ? $billNo : null,
        'bill_date'     => $billDate,
        'subtotal'      => $t['subtotal'],
        'gst_amount'    => $t['gst'],
        'other_charges' => $t['other'],
        'total'         => $t['total'],
        'paid_amount'   => $paid,
        'notes'         => trim((string) ($p['notes'] ?? '')) ?: null,
        'created_by'    => $userId,
    ]);

    foreach ($p['lines'] as $l) {
        $itemId = null;
        if (!empty($l['item_id'])) {
            $item = one("SELECT * FROM items WHERE id = ?", [(int) $l['item_id']]);
            if (!$item) throw new RuntimeException('Chosen item for "' . $l['pn'] . '" no longer exists.');
            $itemId = (int) $item['id'];
        } elseif (!empty($l['new_item']) || $autoCreateItems) {
            $item = find_item_by_pn((string) $l['pn']);
            if ($item && !empty($l['new_item']) && !$autoCreateItems) {
                throw new RuntimeException('Part number "' . $l['pn'] . '" already exists — choose the existing item instead of creating a new one.');
            }
            $itemId = $item ? (int) $item['id'] : null;
        } else {
            throw new RuntimeException('Line "' . $l['pn'] . '" has no item chosen.');
        }

        if ($itemId === null) {
            $itemId = purchase_new_item($l);
        } else {
            $upd = ['purchase_price' => $l['rate']];
            if (($l['sell'] ?? 0) > 0) $upd['sale_price'] = $l['sell'];
            if (($l['mrp'] ?? 0) > 0)  $upd['mrp'] = $l['mrp'];
            if (($l['hsn'] ?? '') !== '') $upd['hsn_code'] = $l['hsn'];
            update('items', $upd, 'id = :id', ['id' => $itemId]);
            // the product page / Stock list show these as "new price from supplier" until marked seen
            log_price_changes($itemId, $item, array_intersect_key($upd, PRICE_FIELDS), 'purchase', $purchaseId, (int) $p['supplier_id']);
        }
        $partNo = (string) scalar("SELECT part_number FROM items WHERE id = ?", [$itemId]);
        $free = max(0, round((float) ($l['free'] ?? 0), 3));   // free from the supplier (10 + 1): into stock, not charged
        $exp = (string) ($l['expiry'] ?? '');
        $sn = serials_ready() ? serials_parse($l['serials'] ?? '') : [];
        if (serials_ready()) {   // "Has serial numbers" on the product, for the next bill / purchase: as asked on the line, else on when serials came
            $flag = array_key_exists('has_serial', $l) && $l['has_serial'] !== '' && $l['has_serial'] !== null ? (int) (bool) $l['has_serial'] : ($sn ? 1 : null);
            if ($flag !== null) q("UPDATE items SET has_serial = ? WHERE id = ?", [$flag, $itemId]);
        }
        $rows = purchase_unit_rows((float) $l['qty'], $free, $sn);
        foreach ($rows as [$rq, $rf, $rsn]) {
            insert('purchase_items', ($rsn ? ['serials' => serials_text($rsn)] : []) + [
                'purchase_id' => $purchaseId, 'item_id' => $itemId, 'part_number' => $partNo,
                'description' => $l['name'], 'qty' => $rq, 'free_qty' => $rf, 'rate' => $l['rate'],
                'gst_rate' => $l['gst'], 'amount' => round($rq * $l['rate'], 2),
                'batch_no' => trim((string) ($l['batch'] ?? '')) ?: null,
                'expiry_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) && strtotime($exp) ? $exp : null,
            ]);
        }
        serials_purchased($itemId, $sn, $purchaseId);
        move_stock($itemId, (float) $l['qty'] + $free, 'purchase', 'purchase', $purchaseId,
            'Purchase ' . ($billNo !== '' ? $billNo : '#' . $purchaseId) . ($free > 0 ? ' (incl. ' . qty_fmt($free) . ' free)' : ''));
    }

    if ($paid > 0) {
        insert('supplier_payments', [
            'supplier_id' => (int) $p['supplier_id'], 'purchase_id' => $purchaseId, 'amount' => $paid,
            'mode' => ($p['pay_mode'] ?? '') ?: 'Cash', 'paid_on' => $billDate,
            'note' => 'Paid with purchase entry', 'created_by' => $userId,
        ]);
    }
    return $purchaseId;
}

/** Bill numbers compared ignoring case, spaces and punctuation ("INV-0042" == "inv 0042"). */
function normalize_bill_no(?string $s): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $s));
}

/**
 * Existing purchases that look like the same supplier bill:
 * same supplier + same (normalised) bill number, or same supplier + date + total when no number.
 */
function find_duplicate_purchases(int $supplierId, ?string $billNo, ?string $billDate = null, ?float $total = null): array
{
    if ($supplierId <= 0) return [];
    $norm = normalize_bill_no($billNo);
    $rows = all("SELECT id, bill_no, bill_date, total FROM purchases WHERE supplier_id = ? ORDER BY id DESC LIMIT 500", [$supplierId]);
    $out = [];
    foreach ($rows as $r) {
        if ($norm !== '' && normalize_bill_no($r['bill_no']) === $norm) {
            $out[] = $r + ['reason' => 'same bill number'];
        } elseif ($billDate && $total !== null && $total > 0 && $r['bill_date'] === $billDate && abs((float) $r['total'] - $total) < 1) {
            $out[] = $r + ['reason' => 'same date and total'];
        }
    }
    return $out;
}

/**
 * Why a saved purchase may not be edited / deleted (null = it may). Returns and purchase orders keep their own records
 * of this bill's quantities, so those bills stay as they are.
 */
function purchase_locked_reason(int $id): ?string
{
    $has = function (string $table, string $where) use ($id): bool {
        try { return (bool) scalar("SELECT 1 FROM `$table` WHERE $where LIMIT 1", [$id]); } catch (PDOException $e) { return false; }   // table not there yet
    };
    if ($has('purchase_returns', 'purchase_id = ?')) return 'Goods from this bill were returned to the supplier. Delete the return first.';
    if ($has('purchase_orders', 'last_purchase_id = ?')) return 'This bill received a purchase order, so it can\'t be changed.';
    return null;
}

/**
 * Products of this purchase that were already sold or used: their stock now is less than what this bill brought in,
 * so taking the bill out would leave the shop with stock it doesn't have. [] = none.
 */
function purchase_used_items(int $id): array
{
    $used = [];
    foreach (all("SELECT pi.item_id, i.name, i.stock_qty, SUM(pi.qty + pi.free_qty) q FROM purchase_items pi JOIN items i ON i.id = pi.item_id
                  WHERE pi.purchase_id = ? GROUP BY pi.item_id, i.name, i.stock_qty", [$id]) as $r) {
        if ((float) $r['stock_qty'] + 0.0005 < (float) $r['q']) $used[] = $r['name'] . ': ' . qty_fmt($r['q']) . ' on this bill, ' . qty_fmt($r['stock_qty']) . ' left';
    }
    return $used;
}

/** A product first seen on a purchase line: made from what the line says. Returns its id. */
function purchase_new_item(array $l): int
{
    return create_item([
        'mfr_part_no' => ($l['pn'] ?? '') !== '' ? $l['pn'] : null, 'name' => $l['name'],
        'hsn_code' => ($l['hsn'] ?? '') ?: null, 'gst_rate' => $l['gst'] ?: biz_default_gst(),
        'purchase_price' => $l['rate'], 'sale_price' => $l['sell'] ?? 0, 'mrp' => $l['mrp'] ?? 0,
        'stock_qty' => 0, 'unit' => biz_default_unit(), 'price_includes_gst' => 1,   // its prices are shown and typed with GST
    ]);
}

/** What was paid with the bill itself, and how: ['amount', 'mode', 'later' => paid against the bill afterwards]. */
function purchase_paid_parts(array $p): array
{
    $pay = one("SELECT amount, mode FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry' ORDER BY id LIMIT 1", [$p['id']]);
    $now = $pay ? (float) $pay['amount'] : 0.0;
    return ['amount' => $now, 'mode' => $pay['mode'] ?? 'Cash', 'later' => max(0.0, round((float) $p['paid_amount'] - $now, 2))];
}

/** Changes when anything on the saved bill changes: an edit page opened before that must not overwrite it. */
function purchase_stamp(int $id): string
{
    return md5(json_encode([one("SELECT bill_no, bill_date, total, other_charges, notes FROM purchases WHERE id = ?", [$id]),
                            all("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$id])]));
}

/**
 * Lines of a saved purchase for the website's edit page: rates exact (saving must not move the total), and units kept one per
 * row with their serial number back on one line. Keys = the classes of the row's boxes in admin/purchases/edit.php.
 */
function purchase_edit_lines(array $p): array
{
    $rows = all("SELECT pi.*, i.name item_name, i.part_number item_pn, i.hsn_code" . (serials_ready() ? ', i.has_serial' : ', 0 has_serial') . "
                 FROM purchase_items pi LEFT JOIN items i ON i.id = pi.item_id WHERE pi.purchase_id = ? ORDER BY pi.id", [$p['id']]);
    $rates = purchase_exact_rates($p, $rows);
    $out = [];
    foreach ($rows as $k => $r) {
        $sn = trim((string) ($r['serials'] ?? ''));
        $l = ['iid' => (int) $r['item_id'], 'pn' => (string) ($r['item_pn'] ?? $r['part_number']), 'nm' => (string) ($r['item_name'] ?? $r['description']), 'hsn' => (string) $r['hsn_code'],
              'qty' => (float) $r['qty'], 'free' => (float) $r['free_qty'], 'batch' => (string) $r['batch_no'], 'expiry' => (string) $r['expiry_date'],
              'rate' => $rates[$k], 'gst' => (float) $r['gst_rate'], 'sn' => $sn, 'must' => (int) $r['has_serial']];
        $last = count($out) - 1;
        $same = fn(array $a) => [$a['iid'], $a['rate'], $a['gst'], $a['batch'], $a['expiry']];
        if ($last >= 0 && $out[$last]['sn'] !== '' && $same($out[$last]) === $same($l)) {
            $out[$last]['qty'] += $l['qty']; $out[$last]['free'] += $l['free'];
            if ($sn !== '') $out[$last]['sn'] .= "\n" . $sn;
        } else $out[] = $l;
    }
    return $out;
}

/**
 * A purchase line as it is kept: one row per unit with its serial (like a bill that lists each battery); units without a
 * serial stay on one row. Returns [[qty, free, serials], …].
 */
function purchase_unit_rows(float $qty, float $free, array $sn): array
{
    if (!$sn || abs($qty - round($qty)) >= 0.0005 || $qty <= 1) return [[$qty, $free, $sn]];
    $rows = [];
    $k = (int) min(count($sn), round($qty));
    foreach (array_slice($sn, 0, $k) as $one) $rows[] = [1, 0, [$one]];
    $extra = array_slice($sn, $k);   // more serials than units: kept on the last row
    if ($extra) $rows[$k - 1][2] = array_merge($rows[$k - 1][2], $extra);
    $left = round($qty - $k, 3);
    if ($left > 0) $rows[] = [$left, $free, []]; else $rows[$k - 1][1] = $free;
    return $rows;
}

/**
 * The serial numbers of an edited purchase, in the register: new ones come into stock with this bill, ones taken off leave it.
 * A number already sold stays sold, and can't be taken off. $want / $had = [item id => serials] on the lines now / before.
 */
function purchase_sync_serials(int $id, array $want, array $had): void
{
    if (!serials_ready()) return;
    $up = fn(array $l) => array_map(fn($s) => mb_strtoupper((string) $s), $l);
    $reg = [];
    foreach (all("SELECT s.id, s.item_id, s.serial, s.status, i.name FROM item_serials s JOIN items i ON i.id = s.item_id WHERE s.purchase_id = ?", [$id]) as $r) {
        $reg[(int) $r['item_id']][] = $r['serial'];
        if (in_array(mb_strtoupper($r['serial']), $up($want[(int) $r['item_id']] ?? []), true)) continue;
        if ($r['status'] !== 'in_stock') throw new RuntimeException($r['name'] . ': serial number ' . $r['serial'] . ' is already ' . ($r['status'] === 'sold' ? 'sold' : 'returned') . ', so it stays on this bill.');
        q("DELETE FROM item_serials WHERE id = ?", [$r['id']]);
    }
    foreach ($want as $iid => $list) {
        $known = $up(array_merge($reg[$iid] ?? [], $had[$iid] ?? []));
        foreach ($list as $sn) {
            if (in_array(mb_strtoupper($sn), $known, true)) continue;
            $row = one("SELECT id, status, purchase_id FROM item_serials WHERE item_id = ? AND serial = ?", [$iid, $sn]);
            if (!$row || $row['status'] === 'returned') serials_purchased($iid, [$sn], $id);
            elseif ($row['purchase_id'] === null) q("UPDATE item_serials SET purchase_id = ? WHERE id = ?", [$id, $row['id']]);   // typed on the product or a bill before: sold stays sold
            else throw new RuntimeException('Serial number ' . $sn . ' is already on another purchase.');
        }
    }
}

/** Why this purchase may not be deleted (locked, or its goods already sold / used); null = it may. */
function purchase_delete_blocked(int $id): ?string
{
    if ($why = purchase_locked_reason($id)) return $why;
    if (serials_ready() && ($gone = one("SELECT s.serial, s.status, i.name FROM item_serials s JOIN items i ON i.id = s.item_id WHERE s.purchase_id = ? AND s.status <> 'in_stock' LIMIT 1", [$id])))
        return $gone['name'] . ': serial number ' . $gone['serial'] . ' is already ' . ($gone['status'] === 'sold' ? 'sold' : 'returned') . ', so the bill can\'t be deleted. Edit it instead.';
    $used = purchase_used_items($id);
    if (!$used) return null;
    return 'Some goods from this bill are already sold or used (' . implode('; ', array_slice($used, 0, 3)) . (count($used) > 3 ? ' …' : '')
         . '), so it can\'t be deleted. Edit it instead.';
}

/** Quantity (bought + free) per product on a purchase. */
function purchase_qty_by_item(int $id): array
{
    $out = [];
    foreach (all("SELECT item_id, SUM(qty + free_qty) q FROM purchase_items WHERE purchase_id = ? GROUP BY item_id", [$id]) as $r) $out[(int) $r['item_id']] = (float) $r['q'];
    return $out;
}

/**
 * Change a saved purchase: bill no., date, lines (qty, free, rate before GST, GST %), other charges and the amount paid
 * with the bill. Supplier stays. Stock moves only by the difference per product. MUST run inside a transaction.
 * $p keys as create_purchase(); each line needs item_id. Serials: 'serials' on a line; a line without that key (apps before
 * 1.57) keeps the ones the product has on this bill. Batch and expiry stay with the product unless the line has 'batch' /
 * 'expiry' (website). paid_amount = paid with the bill itself; payments made against the bill later are kept on top of it.
 */
function update_purchase(int $id, array $p, int $userId): void
{
    if (!db()->inTransaction()) throw new LogicException('update_purchase() must run inside a transaction.');
    $old = one("SELECT * FROM purchases WHERE id = ? FOR UPDATE", [$id]);
    if (!$old) throw new RuntimeException('Purchase not found.');
    if ($why = purchase_locked_reason($id)) throw new RuntimeException($why);
    if (!$p['lines']) throw new RuntimeException('Add at least one product.');

    $billNo = trim((string) ($p['bill_no'] ?? ''));
    $label = 'Purchase ' . ($billNo !== '' ? $billNo : '#' . $id) . ' edited';
    $oldPaid = purchase_paid_parts($old);
    $oldDiscount = purchase_discount($old);
    $oldTotals = purchase_totals(purchase_edit_lines($old), (float) $old['other_charges'], $oldDiscount);
    $discount = max(0, round((float) ($p['discount'] ?? $oldDiscount), 2));   // not sent (the app): stays as it is
    $before = purchase_qty_by_item($id);
    $oldRates = [];
    foreach (all("SELECT item_id, rate FROM purchase_items WHERE purchase_id = ?", [$id]) as $r) $oldRates[(int) $r['item_id']] = (float) $r['rate'];

    $had = $batch = $lastLine = $want = [];
    foreach (all("SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$id]) as $r) {
        $had[(int) $r['item_id']] = array_merge($had[(int) $r['item_id']] ?? [], serials_parse($r['serials'] ?? ''));
        if ($r['batch_no'] || $r['expiry_date']) $batch[(int) $r['item_id']][] = [$r['batch_no'], $r['expiry_date']];
    }
    foreach ($p['lines'] as $k => $l) $lastLine[(int) $l['item_id']] = $k;
    $keep = $had;

    q("DELETE FROM purchase_items WHERE purchase_id = ?", [$id]);
    $after = [];
    foreach ($p['lines'] as $k => $l) {
        $item = one("SELECT * FROM items WHERE id = ?", [(int) $l['item_id']]);
        if (!$item) throw new RuntimeException('A product on this bill no longer exists.');
        $iid = (int) $item['id'];
        $free = max(0, round((float) ($l['free'] ?? 0), 3));
        if (isset($l['serials'])) $sn = serials_ready() ? serials_parse($l['serials']) : [];
        else { $keep[$iid] ??= []; $sn = array_splice($keep[$iid], 0, $lastLine[$iid] === $k ? null : (int) $l['qty']); }
        $want[$iid] = array_merge($want[$iid] ?? [], $sn);
        if (serials_ready() && (isset($l['has_serial']) || $sn)) q("UPDATE items SET has_serial = ? WHERE id = ?", [isset($l['has_serial']) ? (int) (bool) $l['has_serial'] : 1, $iid]);
        $b = isset($batch[$iid]) ? (count($batch[$iid]) > 1 ? array_shift($batch[$iid]) : $batch[$iid][0]) : [null, null];
        if (array_key_exists('batch', $l)) $b = [trim((string) $l['batch']) ?: null, preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($l['expiry'] ?? '')) && strtotime($l['expiry']) ? $l['expiry'] : null];
        foreach (purchase_unit_rows((float) $l['qty'], $free, $sn) as [$rq, $rf, $rsn]) {
            insert('purchase_items', ($rsn ? ['serials' => serials_text($rsn)] : []) + ['purchase_id' => $id, 'item_id' => $iid, 'part_number' => $item['part_number'],
                'description' => $item['name'], 'qty' => $rq, 'free_qty' => $rf, 'rate' => $l['rate'], 'gst_rate' => $l['gst'], 'amount' => round($rq * $l['rate'], 2),
                'batch_no' => $b[0], 'expiry_date' => $b[1]]);
        }
        $after[$iid] = ($after[$iid] ?? 0) + (float) $l['qty'] + $free;
        $newer = scalar("SELECT 1 FROM purchase_items pi JOIN purchases pu ON pu.id = pi.purchase_id WHERE pi.item_id = ? AND pu.id <> ?
                         AND (pu.bill_date > ? OR (pu.bill_date = ? AND pu.id > ?)) LIMIT 1", [$iid, $id, $old['bill_date'], $old['bill_date'], $id]);
        if (!$newer && (!isset($oldRates[$iid]) || abs($oldRates[$iid] - (float) $l['rate']) > 0.004)) {   // new buy price, unless a later bill set it
            update('items', ['purchase_price' => $l['rate']], 'id = :id', ['id' => $iid]);
            log_price_changes($iid, $item, ['purchase_price' => $l['rate']], 'purchase', $id, (int) $old['supplier_id']);
        }
    }
    foreach (array_keys($before + $after) as $iid) {   // can't take out more than is still in the shop
        $diff = round(($after[$iid] ?? 0) - ($before[$iid] ?? 0), 3);
        if ($diff < 0) {
            $it = one("SELECT name, stock_qty FROM items WHERE id = ?", [$iid]);
            if ($it && (float) $it['stock_qty'] + $diff < -0.0005) {
                throw new RuntimeException($it['name'] . ': only ' . qty_fmt($it['stock_qty']) . ' left in stock (the rest is sold or used), so it can go down by '
                    . qty_fmt(max(0, (float) $it['stock_qty'])) . ' at most.');
            }
        }
        if (abs($diff) > 0.0005) move_stock($iid, $diff, $diff > 0 ? 'purchase' : 'adjustment', 'purchase', $id, $label);
    }

    purchase_sync_serials($id, $want, $had);

    $t = purchase_totals($p['lines'], (float) ($p['other_charges'] ?? $old['other_charges']), $discount);
    if ($discount > 0 && $t['total'] < 0) throw new RuntimeException('The discount on this bill (₹' . money($discount) . ') is more than the bill itself.');
    // amounts untouched: before GST / GST stay as the old software had them (it took the discount off per line, GST rates differ)
    if ($discount > 0 && $t == $oldTotals) $t = ['subtotal' => (float) $old['subtotal'], 'gst' => (float) $old['gst_amount']] + $t;
    $paid = max(0, min((float) ($p['paid_amount'] ?? $oldPaid['amount']), $t['total']));
    $billDate = ($p['bill_date'] ?? '') ?: $old['bill_date'];
    update('purchases', ['bill_no' => $billNo !== '' ? $billNo : null, 'bill_date' => $billDate, 'subtotal' => $t['subtotal'], 'gst_amount' => $t['gst'],
        'other_charges' => $t['other'], 'total' => $t['total'], 'paid_amount' => round($paid + $oldPaid['later'], 2)]
        + (array_key_exists('notes', $p) ? ['notes' => trim((string) $p['notes']) ?: null] : []), 'id = :id', ['id' => $id]);

    // the payment made with the bill follows the new amount (later payments to the supplier stay as they are)
    $pay = one("SELECT id FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry' ORDER BY id LIMIT 1", [$id]);
    if ($paid > 0 && $pay) update('supplier_payments', ['amount' => $paid, 'mode' => ($p['pay_mode'] ?? '') ?: 'Cash', 'paid_on' => $billDate], 'id = :id', ['id' => $pay['id']]);
    elseif ($paid > 0) insert('supplier_payments', ['supplier_id' => (int) $old['supplier_id'], 'purchase_id' => $id, 'amount' => $paid,
        'mode' => ($p['pay_mode'] ?? '') ?: 'Cash', 'paid_on' => $billDate, 'note' => 'Paid with purchase entry', 'created_by' => $userId]);
    elseif ($pay) { q("DELETE FROM supplier_payments WHERE id = ?", [$pay['id']]); require_once __DIR__ . '/payment_files.php'; payment_files_drop('supplier'); }
}

/**
 * Delete a saved purchase: its stock goes back out, the payment made with it goes, later payments stay with the supplier
 * (on account). MUST run inside a transaction. Returns the bill's label for messages.
 */
function delete_purchase(int $id): string
{
    if (!db()->inTransaction()) throw new LogicException('delete_purchase() must run inside a transaction.');
    $p = one("SELECT * FROM purchases WHERE id = ? FOR UPDATE", [$id]);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if ($why = purchase_delete_blocked($id)) throw new RuntimeException($why);
    $label = 'Purchase ' . ($p['bill_no'] ?: '#' . $id);
    foreach (purchase_qty_by_item($id) as $iid => $q) {
        if (abs($q) > 0.0005) move_stock($iid, -$q, 'adjustment', 'purchase', $id, $label . ' deleted');
    }
    if (serials_ready()) q("DELETE FROM item_serials WHERE purchase_id = ? AND status = 'in_stock'", [$id]);   // these units leave the shop with the bill; sold ones stopped it above
    q("DELETE FROM purchase_items WHERE purchase_id = ?", [$id]);
    q("DELETE FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry'", [$id]);
    require_once __DIR__ . '/payment_files.php'; payment_files_drop('supplier');   // its photos go too
    q("UPDATE supplier_payments SET purchase_id = NULL WHERE purchase_id = ?", [$id]);
    try { q("UPDATE purchase_bill_drafts SET status = 'discarded', purchase_id = NULL WHERE purchase_id = ?", [$id]); } catch (PDOException $e) { /* no bill photos here */ }
    q("DELETE FROM purchases WHERE id = ?", [$id]);
    return $label;
}
