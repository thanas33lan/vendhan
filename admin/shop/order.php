<?php
/**
 * Online shop: one order. Status (confirm → pack → on the way → delivered, or cancel), staff note, and the bill:
 * "Open in Quick Bill" puts the order's lines and customer into Quick Bill (its saved draft) — the bill is then made
 * there as always; afterwards the bill is linked to the order here (its number, or one of the suggested bills).
 */
$PAGE_TITLE = 'Online Order';
$NAV = 'shoporders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/shop.php';
need('shop.orders');
if (!shop_ready()) redirect('admin/shop/orders.php');

$id = (int) get('id');
$order = $id ? one("SELECT * FROM web_orders WHERE id = ?", [$id]) : null;
if (!$order) { flash('Order not found', 'danger'); redirect('admin/shop/orders.php'); }
$back = 'admin/shop/order.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string) post('action');
    if ($act === 'status' && array_key_exists(post('status'), SHOP_STATUSES)) {
        q("UPDATE web_orders SET status = ? WHERE id = ?", [post('status'), $id]);
        flash('Order ' . $order['order_no'] . ': ' . SHOP_STATUSES[post('status')][0] . '.');
    } elseif ($act === 'note') {
        q("UPDATE web_orders SET staff_note = ? WHERE id = ?", [mb_substr(trim((string) post('staff_note')), 0, 500) ?: null, $id]);
        flash('Note saved.');
    } elseif ($act === 'link') {
        $no = trim((string) post('invoice_no'));
        $inv = (int) post('invoice_id') ? one("SELECT id, invoice_no, customer_id FROM invoices WHERE id = ?", [(int) post('invoice_id')])
                                        : ($no !== '' ? one("SELECT id, invoice_no, customer_id FROM invoices WHERE invoice_no = ?", [$no]) : null);
        if (!$inv) flash('No bill with that number.', 'danger');
        else {
            q("UPDATE web_orders SET invoice_id = ?, customer_id = COALESCE(?, customer_id), status = IF(status = 'new', 'confirmed', status) WHERE id = ?", [$inv['id'], $inv['customer_id'], $id]);
            flash('Bill ' . $inv['invoice_no'] . ' linked to order ' . $order['order_no'] . '.');
        }
    } elseif ($act === 'unlink') {
        q("UPDATE web_orders SET invoice_id = NULL WHERE id = ?", [$id]);
        flash('Bill unlinked from the order.', 'info');
    }
    redirect($back);
}

$lines = all("SELECT wi.*, i.stock_qty, i.active FROM web_order_items wi LEFT JOIN items i ON i.id = wi.item_id WHERE wi.order_id = ? ORDER BY wi.id", [$id]);
$cust = $order['customer_id'] ? one("SELECT id, name, phone FROM customers WHERE id = ?", [$order['customer_id']]) : null;
$inv = $order['invoice_id'] ? one("SELECT id, invoice_no, total, invoice_date FROM invoices WHERE id = ?", [$order['invoice_id']]) : null;
// bills that may be this order's: same phone (or customer), made since the order
$suggest = $inv ? [] : all("SELECT id, invoice_no, total, invoice_date, customer_name FROM invoices
    WHERE invoice_date >= ? AND (RIGHT(REGEXP_REPLACE(COALESCE(customer_phone,''), '[^0-9]', ''), 10) = ? OR customer_id = ?)
      AND id NOT IN (SELECT invoice_id FROM web_orders WHERE invoice_id IS NOT NULL)
    ORDER BY id DESC LIMIT 5", [substr((string) $order['created_at'], 0, 10), (string) $order['phone'], (int) $order['customer_id']]);

// Quick Bill draft: the same line shape Quick Bill keeps (admin/invoices/quick.php, localStorage vendhan.quickDraft)
$itemRows = array_column(all("SELECT id, part_number, mfr_part_no, barcode, name, base_name, pack_size, group_id, brand, category, hsn_code, unit, gst_rate, price_includes_gst,
                                     sale_price, dealer_price, mrp, purchase_price, stock_qty, " . (function_exists('serials_ready') && serials_ready() ? 'has_serial' : '0 AS has_serial') . "
                              FROM items WHERE id IN (" . (implode(',', array_filter(array_map('intval', array_column($lines, 'item_id')))) ?: '0') . ")"), null, 'id');
$draftLines = [];
foreach ($lines as $l) {
    $r = $itemRows[(int) $l['item_id']] ?? null;
    if (!$r) continue;
    $draftLines[] = ['item_id' => (int) $r['id'], 'pn' => $r['part_number'], 'name' => $r['name'], 'hsn' => (string) $r['hsn_code'], 'gst' => (float) $r['gst_rate'],
                     'stock' => (float) $r['stock_qty'], 'unit' => (string) $r['unit'], 'item' => $r, 'qty' => (float) $l['qty'],
                     'rateIncl' => (float) $l['rate'], 'ptype' => 'retail', 'auto' => false, 'setPrice' => false];
}
$missing = count($lines) - count($draftLines);
$flow = ['new' => 'confirmed', 'confirmed' => 'packed', 'packed' => 'shipped', 'shipped' => 'delivered'];
$next = $flow[$order['status']] ?? null;
?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><a class="text-muted" href="<?= url('admin/shop/orders.php') ?>"><i class="bi bi-arrow-left"></i></a> Order <?= e($order['order_no']) ?> <?= shop_status_badge($order['status']) ?></h4>
  <div class="d-flex flex-wrap gap-2">
    <?php if ($next): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="<?= $next ?>">
      <button class="btn btn-success"><i class="bi <?= SHOP_STATUSES[$next][2] ?>"></i> Mark <?= e(strtolower(SHOP_STATUSES[$next][0])) ?></button></form>
    <?php endif; ?>
    <div class="dropdown">
      <button class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown">Status</button>
      <form method="post" class="dropdown-menu dropdown-menu-end"><?= csrf_field() ?><input type="hidden" name="action" value="status">
        <?php foreach (SHOP_STATUSES as $k => [$label, , $icon]): ?>
        <button class="dropdown-item<?= $k === $order['status'] ? ' active' : '' ?>" name="status" value="<?= $k ?>"<?= $k === 'cancelled' ? ' onclick="return confirm(\'Cancel this order?\')"' : '' ?>><i class="bi <?= $icon ?>"></i> <?= e($label) ?></button>
        <?php endforeach; ?>
      </form>
    </div>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-8">
    <div class="card mb-3">
      <div class="table-responsive">
        <table class="table table-sm mb-0">
          <thead><tr><th><?= biz('code') ?></th><th>Product</th><th class="num">Qty</th><th class="num">Rate (MRP)</th><th class="num">Amount</th><th class="num">In stock now</th></tr></thead>
          <tbody>
          <?php foreach ($lines as $l): ?>
            <tr>
              <td><?= e((string) $l['part_number']) ?></td>
              <td><?= $l['item_id'] ? '<a href="' . url('admin/items/edit.php?id=' . $l['item_id']) . '">' . e($l['name']) . '</a>' : e($l['name']) ?></td>
              <td class="num"><?= qty_fmt($l['qty']) ?></td>
              <td class="num"><?= money($l['rate']) ?></td>
              <td class="num"><?= money($l['amount']) ?></td>
              <td class="num<?= $l['item_id'] && (float) $l['stock_qty'] < (float) $l['qty'] ? ' text-danger fw-semibold' : '' ?>"><?= $l['item_id'] && $l['stock_qty'] !== null ? qty_fmt($l['stock_qty']) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr><td colspan="4" class="text-end">Items</td><td class="num"><?= money($order['items_total']) ?></td><td></td></tr>
            <tr><td colspan="4" class="text-end">Delivery</td><td class="num"><?= money($order['delivery_charge']) ?></td><td></td></tr>
            <tr class="fw-bold"><td colspan="4" class="text-end">Total (cash on delivery)</td><td class="num"><?= money($order['total']) ?></td><td></td></tr>
          </tfoot>
        </table>
      </div>
    </div>

    <div class="card"><div class="card-body">
      <h6 class="mb-2"><i class="bi bi-receipt"></i> Bill</h6>
      <?php if ($inv): ?>
        <p class="mb-2">Bill <a class="fw-semibold" href="<?= url('admin/invoices/view.php?id=' . $inv['id']) ?>"><?= e($inv['invoice_no']) ?></a> · ₹<?= money($inv['total']) ?> · <?= e(date('d-M-Y', strtotime($inv['invoice_date']))) ?></p>
        <form method="post" onsubmit="return confirm('Unlink this bill from the order? The bill itself stays.')"><?= csrf_field() ?><input type="hidden" name="action" value="unlink"><button class="btn btn-sm btn-outline-secondary">Unlink bill</button></form>
      <?php else: ?>
        <?php if (can('bills.quick') && $draftLines): ?>
        <p class="text-muted small mb-2">1. Open the order in Quick Bill — the products, quantities and MRP rates (incl. GST) are filled in<?= $cust ? ', with the customer ' . e($cust['name']) : ', with the buyer as a new customer' ?>. Check and save the bill there.
          <?= $order['delivery_charge'] > 0 ? '<br><b>Delivery charge ₹' . money($order['delivery_charge']) . '</b> is not a product — add it on the bill if you charge it.' : '' ?>
          <?= $missing ? '<br><span class="text-danger">' . $missing . ' line(s) are products that no longer exist — add them by hand.</span>' : '' ?></p>
        <button class="btn btn-primary mb-3" type="button" id="toQuick"><i class="bi bi-lightning-charge"></i> Open in Quick Bill</button>
        <?php endif; ?>
        <p class="text-muted small mb-2">2. Link the bill to this order:</p>
        <?php foreach ($suggest as $s): ?>
        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="invoice_id" value="<?= (int) $s['id'] ?>">
          <button class="btn btn-sm btn-outline-success mb-1"><i class="bi bi-link-45deg"></i> <?= e($s['invoice_no']) ?> · ₹<?= money($s['total']) ?> · <?= e($s['customer_name']) ?></button></form>
        <?php endforeach; ?>
        <form method="post" class="d-flex gap-2 mt-1" style="max-width:420px"><?= csrf_field() ?><input type="hidden" name="action" value="link">
          <input class="form-control form-control-sm" name="invoice_no" placeholder="Bill number" required><button class="btn btn-sm btn-outline-primary text-nowrap">Link bill</button></form>
      <?php endif; ?>
    </div></div>
  </div>

  <div class="col-lg-4">
    <div class="card mb-3"><div class="card-body">
      <h6 class="mb-2"><i class="bi bi-person"></i> Buyer</h6>
      <p class="mb-1 fw-semibold"><?= e($order['name']) ?></p>
      <p class="mb-1"><a href="tel:<?= e($order['phone']) ?>"><i class="bi bi-telephone"></i> <?= e($order['phone']) ?></a>
        · <a href="https://wa.me/91<?= e($order['phone']) ?>?text=<?= rawurlencode('Hi ' . $order['name'] . ', about your order ' . $order['order_no'] . ' from ' . company_name() . ': ') ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a></p>
      <?php if ($order['email']): ?><p class="mb-1"><i class="bi bi-envelope"></i> <?= e($order['email']) ?></p><?php endif; ?>
      <p class="mb-1"><i class="bi bi-geo-alt"></i> <?= nl2br(e($order['address'])) ?><?= $order['city'] ? ', ' . e($order['city']) : '' ?><?= $order['pincode'] ? ' – ' . e($order['pincode']) : '' ?></p>
      <?php if ($order['vehicle']): ?><p class="mb-1"><i class="bi bi-car-front"></i> <?= e($order['vehicle']) ?></p><?php endif; ?>
      <?php if ($order['note']): ?><div class="alert alert-info py-1 px-2 small mt-2 mb-1"><b>Buyer's note:</b> <?= e($order['note']) ?></div><?php endif; ?>
      <p class="small text-muted mb-0 mt-2">Ordered <?= e(date('d-M-Y g:i A', strtotime($order['created_at']))) ?>
        · <?= $cust ? 'Existing customer: <a href="' . url('admin/customers/view.php?id=' . $cust['id']) . '">' . e($cust['name']) . '</a>' : 'New buyer (not a saved customer)' ?></p>
    </div></div>
    <div class="card"><div class="card-body">
      <h6 class="mb-2"><i class="bi bi-sticky"></i> Staff note</h6>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="note">
        <textarea class="form-control form-control-sm mb-2" name="staff_note" rows="3" maxlength="500" placeholder="e.g. called, will deliver tomorrow"><?= e((string) $order['staff_note']) ?></textarea>
        <button class="btn btn-sm btn-outline-primary">Save note</button></form>
    </div></div>
  </div>
</div>

<?php if (!$inv && can('bills.quick') && $draftLines): ?>
<script>
document.getElementById('toQuick').addEventListener('click', async () => {
  const KEY = 'vendhan.quickDraft';
  try {
    const old = JSON.parse(localStorage.getItem(KEY) || 'null');
    if (old && old.lines && old.lines.length && !confirm('Quick Bill has an unsaved bill (' + old.lines.length + ' line(s)). Replace it with this order?')) return;
  } catch (e) {}
  // Quick Bill keeps rates in the mode of its "Rates include GST" switch (on unless switched off)
  let incl = true; try { incl = localStorage.getItem('vendhan.billInclGst') !== '0'; } catch (e) {}
  const lines = <?= json_encode($draftLines, JSON_HEX_TAG | JSON_HEX_AMP) ?>.map(l => {
    const rate = incl ? l.rateIncl : Math.round(l.rateIncl / (1 + l.gst / 100) * 100) / 100;
    const { rateIncl, ...rest } = l; return { ...rest, rate };
  });
  let cust = null;
  const custId = <?= json_encode($cust ? (int) $cust['id'] : null) ?>;
  if (custId) { try { cust = await (await fetch(<?= json_encode(url('admin/api/customer_search.php')) ?> + '?id=' + custId)).json(); } catch (e) {} }
  const draft = { cust, newCust: { name: <?= json_encode($order['name']) ?>, phone: <?= json_encode($order['phone']) ?> }, type: 'gst', lines,
                  extra: 0, mode: 'Cash', paid: null, ptype: null, note: '' };
  localStorage.setItem(KEY, JSON.stringify(draft));
  location.href = <?= json_encode(url('admin/invoices/quick.php')) ?>;
});
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
