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
        $lines[] = ['item' => $item, 'qty' => $qty, 'rate' => max(0, round((float) ($l['rate'] ?? 0), 4)), 'gst' => max(0, (float) ($l['gst'] ?? 0))];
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
            $raw = $l['qty'] * $l['rate']; $amt = round($raw, 2);
            $sub += $raw; $gst += $raw * $l['gst'] / 100;   // not rounded line by line: a rate typed with GST comes to its exact total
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
    require_once __DIR__ . '/wa_messages.php';   // what is in it: Settings → WhatsApp messages → Purchase order
    $items = '';
    foreach (all("SELECT * FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id]) as $n => $l)
        $items .= "\n" . ($n + 1) . '. ' . $l['description'] . ($l['part_number'] ? ' (' . $l['part_number'] . ')' : '') . ' — ' . qty_fmt($l['qty']);
    return wa_msg_text('order', [['', "Purchase order {$po['po_no']} from " . company_name()], ['date', 'Date: ' . date('d-M-Y', strtotime($po['po_date']))
        . ($po['expected_date'] ? "\nPlease send by: " . date('d-M-Y', strtotime($po['expected_date'])) : '')], ['', $items],
        ['note', $po['notes'] ? "\nNote: " . $po['notes'] : null], ['thanks', "\nThank you."]]);
}


/**
 * Add products to an open order of the same supplier (Order sheets → "Add to PO…"): a product already on it gets more quantity
 * and keeps its rate. Lines as for save_purchase_order().
 */
function po_add_lines(int $id, int $supplierId, array $lines, int $userId): int
{
    return in_tx(function () use ($id, $supplierId, $lines, $userId) {
        $po = one("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE", [$id]);
        if (!$po || $po['status'] !== 'open' || (int) $po['supplier_id'] !== $supplierId) throw new RuntimeException('That order is not open any more. Make a new one.');
        $all = [];
        foreach (all("SELECT item_id, qty, rate, gst_rate AS gst FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id]) as $l) {
            if (isset($all[(int) $l['item_id']])) $all[(int) $l['item_id']]['qty'] += (float) $l['qty']; else $all[(int) $l['item_id']] = $l;
        }
        $new = 0;
        foreach ($lines as $l) {
            $iid = (int) ($l['item_id'] ?? 0); $qty = (float) ($l['qty'] ?? 0);
            if (!$iid || $qty <= 0) continue;
            if (isset($all[$iid])) $all[$iid]['qty'] += $qty; else $all[$iid] = $l;
            $new++;
        }
        if (!$new) throw new RuntimeException('Add at least one product with a quantity.');
        return save_purchase_order(['supplier_id' => $supplierId, 'po_date' => $po['po_date'], 'expected_date' => $po['expected_date'], 'notes' => $po['notes'], 'lines' => array_values($all)], $userId, $id);
    });
}

/**
 * Products to order: at / below their reorder level, or sold out (only products that were ever stocked), by their usual supplier
 * (the product's own, else the one it was last bought from): [supplier id (0 = none) => rows], what sold last first.
 * suggest = up to twice the reorder level (no level: the last purchase quantity), or 30 days of sales + the level when that is
 * more, less what is in stock and already on order.
 */
function reorder_rows(): array
{
    $rows = all("SELECT i.id, i.part_number, i.mfr_part_no, i.brand, i.name, i.unit, i.stock_qty, i.reorder_level, i.purchase_price, i.gst_rate,
            COALESCE(i.supplier_id, (SELECT p.supplier_id FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                                     WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1)) AS sup_id,
            (SELECT pi.qty FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id WHERE pi.item_id = i.id ORDER BY p.bill_date DESC, p.id DESC LIMIT 1) AS last_qty,
            (SELECT COALESCE(SUM(oi.qty - oi.received_qty), 0) FROM purchase_order_items oi JOIN purchase_orders o ON o.id = oi.order_id
              WHERE oi.item_id = i.id AND o.status IN ('open', 'partial') AND oi.qty > oi.received_qty) AS on_order
        FROM items i
        WHERE i.active = 1 AND i.stock_qty <= i.reorder_level AND " . item_sql('i.id') . "
          AND (i.reorder_level > 0 OR EXISTS (SELECT 1 FROM stock_movements sm WHERE sm.item_id = i.id))
        ORDER BY i.name");
    $since = date('Y-m-d', strtotime('-30 days'));
    $sold = [];
    foreach (all("SELECT ii.item_id, MAX(v.invoice_date) last, SUM(CASE WHEN v.invoice_date >= ? THEN ii.qty ELSE 0 END) q
                  FROM invoice_items ii JOIN invoices v ON v.id = ii.invoice_id WHERE v.account_only = 0 AND ii.item_id IS NOT NULL GROUP BY ii.item_id", [$since]) as $s) $sold[(int) $s['item_id']] = $s;
    $out = [];
    foreach ($rows as $r) {
        $stock = (float) $r['stock_qty']; $lvl = (float) $r['reorder_level'];
        $r['sold30'] = (float) ($sold[(int) $r['id']]['q'] ?? 0);
        $r['last_sold'] = $sold[(int) $r['id']]['last'] ?? null;
        $want = max($lvl > 0 ? 2 * $lvl - $stock : max(1, (float) $r['last_qty']), $r['sold30'] + $lvl - $stock);
        $r['suggest'] = max(0, ceil(round($want - (float) $r['on_order'], 3)));
        $sid = (int) $r['sup_id'];
        if ($sid && !party_allowed('supplier', $sid)) continue;
        $out[$sid][] = $r;
    }
    foreach ($out as &$g) usort($g, fn($a, $b) => strcmp((string) $b['last_sold'], (string) $a['last_sold']));
    return $out;
}

/** File name of an order's PDF: order_sheet_<supplier>_<PO no>.pdf */
function po_pdf_name(array $po): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    return 'order_sheet_' . pdf_slug((string) $po['sup']) . '_' . pdf_slug((string) $po['po_no']) . '.pdf';
}

/** The order sheet for the supplier as a PDF. $rates = also rate, GST and the order value. The supplier's own part number is shown when the product has one. */
function po_pdf_bytes(array $po, bool $rates): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';   // dompdf + pdf_image_uri(), pdf_text()
    $lines = all("SELECT l.*, i.mfr_part_no, i.brand, i.unit FROM purchase_order_items l LEFT JOIN items i ON i.id = l.item_id WHERE l.order_id = ? ORDER BY l.id", [$po['id']]);
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $contact = implode('  |  ', array_filter([setting('company_phone', '') ? 'Ph: ' . setting('company_phone', '') : '', (string) setting('company_email', '')]));
    $d = fn($x) => date('d-M-Y', strtotime($x));
    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; }
  td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .navy { color: #1e3a8a; } .muted { color: #6b7280; }
  .doc-title { background: #1e3a8a; color: #fff; font-size: 12pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0; }
  .accent { height: 3pt; background: #2b8fcb; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .kv td { padding: 1.5pt 0; }
  .li { margin-top: 10pt; }
  .li thead { display: table-header-group; }
  .li tr { page-break-inside: avoid; }
  .li th { background: #1e3a8a; color: #fff; font-size: 7.4pt; padding: 5pt 5pt; text-align: left; }
  .li th.r { text-align: right; }
  .li td { padding: 5pt 5pt; border-bottom: 0.5pt solid #d8dee8; font-size: 8.6pt; }
  .li tr.alt td { background: #f8fafc; }
  .li .q { font-size: 10pt; font-weight: bold; }
  .sum td { padding: 2.5pt 5pt; }
</style></head>
<body>
  <table><tr>
    <?php if ($logo): ?><td style="width:62pt; vertical-align:middle"><img src="<?= $logo ?>" style="width:56pt"></td><?php endif; ?>
    <td style="vertical-align:middle">
      <div class="navy b" style="font-size:15pt"><?= pdf_text(company_name(), 15, true, '#1e3a8a') ?></div>
      <div style="font-size:7.6pt; color:#374151"><?= pdf_text($addr, 7.6) ?><?= $contact !== '' ? '<br>' . e($contact) : '' ?>
        <?php if (setting('company_gstin')): ?><br><b class="navy">GSTIN: <?= e(setting('company_gstin')) ?></b><?php endif; ?></div></td>
    <td style="width:150pt; vertical-align:middle"><div class="doc-title">ORDER SHEET</div></td>
  </tr></table>
  <div class="accent"></div>
  <table><tr>
    <td style="width:58%; padding-right:8pt"><div class="box"><div class="lbl">To (supplier)</div>
      <div class="b" style="font-size:10pt; margin-top:2pt"><?= pdf_text((string) $po['sup'], 10, true) ?></div>
      <?php if ($po['address']): ?><div><?= pdf_text(trim(preg_replace('/\s*\n\s*/', ', ', (string) $po['address'])), 8) ?></div><?php endif; ?>
      <?php if ($ph = supplier_phones($po)): ?><div>Ph: <?= e($ph) ?></div><?php endif; ?>
      <?php if ($po['gstin']): ?><div>GSTIN: <?= e($po['gstin']) ?></div><?php endif; ?></div></td>
    <td><div class="box"><table class="kv">
      <tr><td class="muted">Order no.</td><td class="r b"><?= e($po['po_no']) ?></td></tr>
      <tr><td class="muted">Order date</td><td class="r b"><?= $d($po['po_date']) ?></td></tr>
      <?php if ($po['expected_date']): ?><tr><td class="muted">Deliver by</td><td class="r b"><?= $d($po['expected_date']) ?></td></tr><?php endif; ?>
      <tr><td class="muted">Products</td><td class="r b"><?= count($lines) ?></td></tr></table></div></td>
  </tr></table>
  <?php if ($po['status'] === 'cancelled'): ?><div class="b" style="color:#b91c1c; font-size:11pt; margin-top:8pt">CANCELLED</div><?php endif; ?>
  <table class="li">
    <thead><tr><th style="width:20pt">#</th><th>Product</th><th style="width:88pt">Part no.</th><th class="r" style="width:48pt">Qty</th><th style="width:38pt">Unit</th>
      <?php if ($rates): ?><th class="r" style="width:60pt">Rate with GST</th><th class="r" style="width:32pt">GST%</th><th class="r" style="width:62pt">Amount</th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($lines as $n => $l): ?>
      <tr<?= $n % 2 ? ' class="alt"' : '' ?>><td class="muted"><?= $n + 1 ?></td>
        <td><?= pdf_text((string) $l['description'], 8.6) ?><?php if (trim((string) $l['brand']) !== ''): ?><div class="muted" style="font-size:7pt"><?= pdf_text((string) $l['brand'], 7, false, '#6b7280') ?></div><?php endif; ?></td>
        <td style="font-size:7.6pt"><?= e(trim((string) $l['mfr_part_no']) ?: (string) $l['part_number']) ?></td>
        <td class="r q"><?= e(qty_fmt($l['qty'])) ?></td><td><?= e($l['unit'] ?? '') ?></td>
        <?php if ($rates): ?><td class="r"><?= money(with_gst($l['rate'], $l['gst_rate'])) ?></td><td class="r"><?= e(qty_fmt($l['gst_rate'])) ?></td><td class="r"><?= money(with_gst($l['amount'], $l['gst_rate'])) ?></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody>
  </table>
  <table style="margin-top:10pt; page-break-inside:avoid"><tr>
    <td style="padding-right:10pt"><?php if ($po['notes']): ?><div class="box"><div class="lbl">Note</div><?= pdf_text((string) $po['notes'], 8) ?></div><?php endif; ?></td>
    <td style="width:200pt">
      <?php if ($rates): ?><table class="sum"><tr><td>Value before GST</td><td class="r"><?= money($po['subtotal']) ?></td></tr><tr><td>GST</td><td class="r"><?= money($po['gst_amount']) ?></td></tr>
        <tr><td class="b navy" style="border-top:1pt solid #1e3a8a">Order value</td><td class="r b navy" style="border-top:1pt solid #1e3a8a">₹ <?= money($po['total']) ?></td></tr></table><?php endif; ?>
      <div class="r" style="margin-top:14pt">For <?= pdf_text(company_name(), 8, true) ?></div><div class="r muted" style="margin-top:30pt">Authorised Signatory</div></td>
  </tr></table>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/**
 * Make an order sheet from ticked products (website and app): a new order for $sid, or more on its open order $orderId.
 * $lines: [[id, qty, rate (before GST; only used when this login may see cost)], …]. Returns the order id.
 */
function order_sheet_save(int $sid, int $orderId, array $lines, int $userId): int
{
    $cost = can('items.cost');
    $ids = array_filter(array_map(fn($l) => (int) ($l['id'] ?? 0), $lines));
    $items = [];
    if ($ids) foreach (all("SELECT id, gst_rate, purchase_price FROM items WHERE " . item_sql('id') . " AND id IN (" . implode(',', $ids) . ")") as $r) $items[(int) $r['id']] = $r;
    $out = [];
    foreach ($lines as $l) {
        $it = $items[(int) ($l['id'] ?? 0)] ?? null;
        if ($it) $out[] = ['item_id' => (int) $it['id'], 'qty' => num($l['qty'] ?? 0), 'rate' => $cost && isset($l['rate']) ? num($l['rate']) : (float) $it['purchase_price'], 'gst' => (float) $it['gst_rate']];
    }
    return $orderId ? po_add_lines($orderId, $sid, $out, $userId) : save_purchase_order(['supplier_id' => $sid, 'po_date' => today(), 'lines' => $out], $userId);
}

/** The message that goes with the order sheet PDF. */
function po_send_text(array $po, int $products): string
{
    require_once __DIR__ . '/wa_messages.php';
    return wa_msg_text('order', [['', 'Order ' . $po['po_no'] . ' from ' . company_name() . ' (' . $products . ' products). Please see the order sheet attached.']]);
}
