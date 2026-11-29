<?php
/**
 * Purchase saving, shared by manual entry (purchases/edit.php) and photo-based
 * bill entry (purchases/scan_review.php).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/serials.php';

/** Totals the way the purchase screen computes them: GST is added on top of qty × rate. */
function purchase_totals(array $lines, float $other): array
{
    $subtotal = $gst = 0.0;
    foreach ($lines as $l) {
        $amt = (float) $l['qty'] * (float) $l['rate'];
        $subtotal += $amt;
        $gst += $amt * (float) $l['gst'] / 100;
    }
    return [
        'subtotal' => round($subtotal, 2),
        'gst'      => round($gst, 2),
        'other'    => round($other, 2),
        'total'    => round($subtotal + $gst + $other, 2),
    ];
}

/**
 * Write a purchase, its lines, stock movements and the up-front payment.
 * MUST be called inside a transaction; the caller commits or rolls back.
 *
 * $p keys: supplier_id, bill_no, bill_date, other_charges, paid_amount, pay_mode, notes,
 *          lines => [[pn, name, hsn, qty, rate, gst, sell, mrp, item_id?, new_item?, serials?], ...]
 *          serials: the units' serial numbers as typed (one per line) — into the serial register (includes/serials.php)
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
            $itemId = create_item([
                'mfr_part_no' => ($l['pn'] ?? '') !== '' ? $l['pn'] : null, 'name' => $l['name'],
                'hsn_code' => ($l['hsn'] ?? '') ?: null, 'gst_rate' => $l['gst'] ?: biz_default_gst(),
                'purchase_price' => $l['rate'], 'sale_price' => $l['sell'] ?? 0, 'mrp' => $l['mrp'] ?? 0,
                'stock_qty' => 0, 'unit' => is_grocery() ? 'Pkt' : 'Nos',
            ]);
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
        insert('purchase_items', ($sn ? ['serials' => serials_text($sn)] : []) + [
            'purchase_id' => $purchaseId, 'item_id' => $itemId, 'part_number' => $partNo,
            'description' => $l['name'], 'qty' => $l['qty'], 'free_qty' => $free, 'rate' => $l['rate'],
            'gst_rate' => $l['gst'], 'amount' => round($l['qty'] * $l['rate'], 2),
            'batch_no' => trim((string) ($l['batch'] ?? '')) ?: null,
            'expiry_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) && strtotime($exp) ? $exp : null,
        ]);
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
