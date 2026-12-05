<?php
/** Online shop: the buyer's own order page (order.php?no=W00001&t=<token>) — status, items, total. */
require_once __DIR__ . '/includes/shop_layout.php';
if (!shop_ready()) redirect('');

$no = (string) get('no'); $t = (string) get('t');
$order = preg_match('/^W\d{5,}$/', $no) && preg_match('/^[0-9a-f]{32}$/', $t) ? one("SELECT * FROM web_orders WHERE order_no = ?", [$no]) : null;
if (!$order || !hash_equals((string) $order['token'], $t)) {
    http_response_code(404);
    shop_page_start('Order not found', '', 'cart', ['<meta name="robots" content="noindex">']);
    echo '<div class="sp-empty"><i class="bi bi-receipt"></i><h3>Order not found</h3><p>Open the link you got after ordering, or call us.</p></div>';
    shop_page_end();
    exit;
}
$lines = all("SELECT * FROM web_order_items WHERE order_id = ? ORDER BY id", [$order['id']]);
$steps = ['new' => 'Order received', 'confirmed' => 'Confirmed', 'packed' => 'Packed', 'shipped' => 'On the way', 'delivered' => 'Delivered'];
$keys = array_keys($steps);
$at = array_search($order['status'], $keys, true);
$link = shop_abs_url('order.php?no=' . $order['order_no'] . '&t=' . $order['token']);
$waText = 'Hi, I placed order ' . $order['order_no'] . ' on your website (₹' . money($order['total']) . ', cash on delivery). ' . $link;
shop_page_start('Order ' . $order['order_no'], '', 'cart', ['<meta name="robots" content="noindex">']);
?>
<?php if (get('new')): ?>
<div class="order-done">
  <i class="bi bi-check-circle-fill"></i>
  <h1>Thank you, <?= e($order['name']) ?>!</h1>
  <p>Your order <b><?= e($order['order_no']) ?></b> is placed. We will call <b><?= e($order['phone']) ?></b> to confirm it. Keep this page's link to check your order.</p>
  <?php if ($wa = shop_wa($waText)): ?><a class="btn btn-wa" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i>Send the order on WhatsApp</a><?php endif; ?>
</div>
<?php else: ?>
<h1 class="sp-title">Order <?= e($order['order_no']) ?></h1>
<?php endif; ?>

<?php if ($order['status'] === 'cancelled'): ?>
<div class="sp-note warn"><i class="bi bi-x-circle"></i> This order was cancelled. Call us if you have a question.</div>
<?php else: ?>
<ol class="order-steps">
  <?php foreach ($steps as $k => $label): $i = array_search($k, $keys, true); ?>
  <li class="<?= $i < $at ? 'done' : ($i === $at ? 'now' : '') ?>"><span><?= $i < $at || $k === 'delivered' && $i === $at ? '<i class="bi bi-check-lg"></i>' : $i + 1 ?></span><?= $label ?></li>
  <?php endforeach; ?>
</ol>
<?php endif; ?>

<div class="cart-layout">
  <div class="form-card">
    <h3>Items</h3>
    <?php foreach ($lines as $l): ?><div class="co-line"><span><?= e($l['name']) ?> <small><?= e((string) $l['part_number']) ?> · ₹<?= e(money($l['rate'])) ?> × <?= e(qty_fmt($l['qty'])) ?></small></span><b>₹<?= e(money($l['amount'])) ?></b></div><?php endforeach; ?>
    <hr>
    <div class="co-line"><span>Delivery</span><b><?= $order['delivery_charge'] > 0 ? '₹' . e(money($order['delivery_charge'])) : 'Free' ?></b></div>
    <div class="co-line tot"><span>Total · cash on delivery</span><b>₹<?= e(money($order['total'])) ?></b></div>
  </div>
  <aside class="cart-sum">
    <h3>Delivery to</h3>
    <p><b><?= e($order['name']) ?></b><br><?= e($order['phone']) ?><br><?= nl2br(e($order['address'])) ?><?= $order['city'] ? '<br>' . e($order['city']) : '' ?><?= $order['pincode'] ? ' – ' . e($order['pincode']) : '' ?></p>
    <p class="muted small">Ordered <?= e(date('d M Y, g:i A', strtotime($order['created_at']))) ?></p>
    <a class="btn btn-ghost btn-sm w-100" href="<?= url('shop.php') ?>">Shop more</a>
  </aside>
</div>
<?php shop_page_end();
