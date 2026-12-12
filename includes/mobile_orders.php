<?php
/**
 * Order sheets in the Billora app (1.49) — the same rules as admin/purchases/reorder.php and order.php (includes/purchase_orders.php):
 *
 *   os_suppliers              suppliers with low / sold-out products (id 0 = products without a supplier)
 *   os_items {supplier_id}    their products with the suggested quantity, the supplier's open orders; 0: also the suppliers to choose from
 *   os_save {supplier_id, order_id, lines: [{id, qty}]}   a new order, or more on an open one
 *   orders                    the latest orders        order {id}    one order
 *   order_share {id, rates}   the order sheet PDF (signed link), message and phone; rates only for logins that see cost
 */
require_once __DIR__ . '/purchase_orders.php';

function mobile_order_row(int $id): array
{
    $po = one("SELECT o.*, s.name AS sup, s.phone, s.phone2, s.gstin, s.address FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE o.id = ?", [$id]);
    if (!$po) fail('Order not found.', 404);
    party_guard('supplier', (int) $po['supplier_id']);
    return $po;
}

function mobile_orders_action(string $a, array $U): void
{
    if (!in_array($a, ['os_suppliers', 'os_items', 'os_save', 'orders', 'order', 'order_share'], true)) return;
    mobile_need('purchases.orders');
    if (!purchase_orders_ready()) fail('The website needs its database update first (V038).');
    $cost = can('items.cost');
    switch ($a) {
    case 'os_suppliers':
        $names = array_column(all("SELECT id, name FROM suppliers"), 'name', 'id');
        $rows = [];
        foreach (reorder_rows() as $sid => $g) {
            $out = count(array_filter($g, fn($r) => (float) $r['stock_qty'] <= 0));
            $rows[] = ['id' => (int) $sid, 'name' => $sid ? (string) ($names[$sid] ?? '') : '', 'out' => $out, 'low' => count($g) - $out];
        }
        usort($rows, fn($x, $y) => ($x['id'] === 0) <=> ($y['id'] === 0) ?: ($y['out'] + $y['low']) <=> ($x['out'] + $x['low']) ?: strcasecmp($x['name'], $y['name']));
        out(['ok' => true, 'rows' => $rows, 'suppliers' => mobile_order_suppliers()]);

    case 'os_items':
        $sid = (int) in('supplier_id');
        $sup = $sid ? one("SELECT id, name FROM suppliers WHERE id = ?", [$sid]) : null;
        if ($sid && !$sup) fail('Supplier not found.', 404);
        if ($sid) party_guard('supplier', $sid);
        out(['ok' => true, 'supplier' => ['id' => $sid, 'name' => $sup['name'] ?? ''],
             'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => $r['part_number'], 'brand' => $r['brand'], 'unit' => $r['unit'],
                 'stock' => fqty($r['stock_qty']), 'level' => fqty($r['reorder_level']), 'sold' => fqty($r['sold30']), 'last' => $r['last_sold'], 'on_order' => fqty($r['on_order']),
                 'suggest' => fqty($r['suggest'] ?: 1), 'rate' => $cost ? fnum($r['purchase_price']) : null, 'gst' => fnum($r['gst_rate'])], reorder_rows()[$sid] ?? []),
             'open' => $sid ? array_map(fn($o) => ['id' => (int) $o['id'], 'no' => $o['po_no'], 'date' => $o['po_date']],
                 all("SELECT id, po_no, po_date FROM purchase_orders WHERE status = 'open' AND supplier_id = ? ORDER BY id DESC", [$sid])) : [],
             'suppliers' => $sid ? [] : mobile_order_suppliers()]);

    case 'os_save':
        $sid = (int) in('supplier_id');
        if (!$sid) fail('Choose the supplier.');
        party_guard('supplier', $sid);
        try { $id = order_sheet_save($sid, (int) in('order_id'), array_filter((array) in('lines', []), 'is_array'), (int) $U['id']); }
        catch (PDOException $e) { throw $e; }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id, 'no' => scalar("SELECT po_no FROM purchase_orders WHERE id = ?", [$id])]);

    case 'orders':
        $rows = all("SELECT o.id, o.po_no, o.po_date, o.status, o.total, s.name sup, (SELECT COUNT(*) FROM purchase_order_items l WHERE l.order_id = o.id) n
                     FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE " . party_sql('supplier', 'o.supplier_id') . " ORDER BY o.id DESC LIMIT 100");
        out(['ok' => true, 'rows' => array_map(fn($o) => ['id' => (int) $o['id'], 'no' => $o['po_no'], 'date' => $o['po_date'], 'status' => $o['status'], 'sup' => $o['sup'],
            'n' => (int) $o['n'], 'total' => $cost ? fnum($o['total']) : null], $rows)]);

    case 'order':
        $po = mobile_order_row((int) in('id'));
        $lines = all("SELECT l.*, i.unit FROM purchase_order_items l LEFT JOIN items i ON i.id = l.item_id WHERE l.order_id = ? ORDER BY l.id", [$po['id']]);
        out(['ok' => true, 'order' => ['id' => (int) $po['id'], 'no' => $po['po_no'], 'date' => $po['po_date'], 'by' => $po['expected_date'], 'status' => $po['status'], 'notes' => (string) $po['notes'],
            'sup' => ['id' => (int) $po['supplier_id'], 'name' => $po['sup'], 'phone' => (string) ($po['phone'] ?: $po['phone2'])], 'total' => $cost ? fnum($po['total']) : null,
            'lines' => array_map(fn($l) => ['name' => $l['description'], 'part' => (string) $l['part_number'], 'qty' => fqty($l['qty']), 'got' => fqty($l['received_qty']), 'unit' => (string) $l['unit'],
                'rate' => $cost ? fnum($l['rate']) : null, 'gst' => fnum($l['gst_rate'])], $lines)]]);

    case 'order_share':
        $po = mobile_order_row((int) in('id'));
        $rates = (bool) in('rates');
        if ($rates) mobile_need('items.cost');
        $ph = preg_replace('/\D+/', '', (string) ($po['phone'] ?: $po['phone2']));
        out(['ok' => true, 'url' => pdf_url($rates ? 'por' : 'po', (int) $po['id'], (int) $U['tid']), 'file' => po_pdf_name($po),
             'text' => po_send_text($po, (int) scalar("SELECT COUNT(*) FROM purchase_order_items WHERE order_id = ?", [$po['id']])),
             'phone' => strlen($ph) === 10 ? preg_replace('/\D+/', '', (string) setting('country_code', '91')) . $ph : $ph]);
    }
}

/** Suppliers to order from, the last used first. */
function mobile_order_suppliers(): array
{
    return array_map(fn($s) => ['id' => (int) $s['id'], 'name' => $s['name']],
        all("SELECT id, name FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name"));
}
