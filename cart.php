<?php
/** Online shop: the cart (kept in the visitor's session). POST action=add|set|remove. */
require_once __DIR__ . '/includes/shop_layout.php';
shop_guard();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $iid = (int) post('item_id');
    $act = (string) post('action');
    if ($act === 'add' && $iid) {
        $it = one("SELECT i.* FROM items i WHERE i.id = ? AND " . shop_where(), [$iid]);
        [$ok, $max] = $it ? shop_orderable($it) : [false, 0];
        if ($ok) {
            $qty = min($max, (shop_cart()[$iid] ?? 0) + max(1, (int) post('qty', 1)));
            shop_cart_set($iid, $qty);
        }
        if (post('buy')) redirect('checkout.php');
        if (post('back') === 'product' && $it) { header('Location: ' . shop_product_url($it) . '&added=1'); exit; }
        // added from a list: back to the same list (same search / page), with "Added to cart"
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        foreach (['shop.php', 'product.php'] as $pg) {
            $self = shop_abs_url($pg);
            if ($ref !== '' && preg_match('~^' . preg_quote($self, '~') . '([?#]|$)~', $ref)) {
                $ref = rtrim((string) preg_replace('/([?&])added=1(&|$)/', '$1', strtok($ref, '#')), '?&');
                header('Location: ' . $ref . (str_contains($ref, '?') ? '&' : '?') . 'added=1'); exit;
            }
        }
        redirect('cart.php');
    }
    if ($act === 'set') foreach ((array) post('qty', []) as $k => $v) shop_cart_set((int) $k, max(0, (int) $v));
    if ($act === 'remove' && $iid) shop_cart_set($iid, 0);
    redirect('cart.php');
}

[$lines, $problems] = shop_cart_lines();
$o = shop_opts();
[$itemsTotal, $del, $total] = shop_totals($lines, $o);
$photos = shop_images(array_column($lines, 'id'));
shop_page_start('Your cart', '', 'cart', ['<meta name="robots" content="noindex">']);
?>
<h1 class="sp-title">Your cart</h1>
<?php foreach ($problems as $pr): ?><div class="sp-note warn"><i class="bi bi-exclamation-triangle"></i> <?= e($pr) ?></div><?php endforeach; ?>
<?php if (!$lines): ?>
<div class="sp-empty"><i class="bi bi-cart3"></i><h3>Your cart is empty</h3><p><a class="btn btn-p" href="<?= url('shop.php') ?>"><i class="bi bi-grid"></i>Shop now</a></p></div>
<?php else: ?>
<div class="cart-layout">
  <form method="post" class="cart-lines" id="cartForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="set">
    <?php foreach ($lines as $l): $ph = $photos[(int) $l['id']][0] ?? null; ?>
    <div class="cart-line">
      <a class="cl-ph" href="<?= e(shop_product_url($l)) ?>"><?= $ph ? '<img src="' . e(shop_img_url($ph['file'])) . '" alt="" loading="lazy">' : '<span class="sp-noimg"><i class="bi bi-image"></i></span>' ?></a>
      <div class="cl-name"><a href="<?= e(shop_product_url($l)) ?>"><?= e($l['name']) ?></a><small><?= e($l['part_number']) ?> · ₹<?= e(money($l['rate'])) ?> each</small></div>
      <div class="qty-box"><button type="button" data-step="-1" aria-label="One less">−</button><input name="qty[<?= (int) $l['id'] ?>]" type="number" value="<?= (int) $l['qty'] ?>" min="0" max="<?= (int) $l['max'] ?>" inputmode="numeric" aria-label="Quantity" data-autosave><button type="button" data-step="1" aria-label="One more">+</button></div>
      <b class="cl-amt">₹<?= e(money($l['amount'])) ?></b>
      <button class="icon-btn cl-del" name="qty[<?= (int) $l['id'] ?>]" value="0" aria-label="Remove <?= e($l['name']) ?>"><i class="bi bi-trash3"></i></button>
    </div>
    <?php endforeach; ?>
    <noscript><button class="btn btn-ghost btn-sm">Update cart</button></noscript>
  </form>
  <aside class="cart-sum">
    <h3>Order summary</h3>
    <div><span>Items</span><b>₹<?= e(money($itemsTotal)) ?></b></div>
    <div><span>Delivery</span><b><?= $del > 0 ? '₹' . e(money($del)) : 'Free' ?></b></div>
    <?php if ($o['free_above'] > 0 && $itemsTotal < $o['free_above'] && $o['delivery_charge'] > 0): ?><p class="muted small">Free delivery for orders of ₹<?= e(money($o['free_above'])) ?> or more.</p><?php endif; ?>
    <div class="tot"><span>Total</span><b>₹<?= e(money($total)) ?></b></div>
    <p class="muted small">Prices are MRP incl. GST. Pay cash on delivery.</p>
    <?php if ($o['min_order'] > 0 && $itemsTotal < $o['min_order']): ?>
      <div class="sp-note warn">The smallest order is ₹<?= e(money($o['min_order'])) ?>.</div>
    <?php else: ?>
      <a class="btn btn-p w-100" href="<?= url('checkout.php') ?>"><i class="bi bi-bag-check"></i>Place order</a>
    <?php endif; ?>
    <a class="btn btn-ghost btn-sm w-100" href="<?= url('shop.php') ?>">Continue shopping</a>
  </aside>
</div>
<?php endif; ?>
<?php shop_page_end();
