<?php
/** Online shop: delivery details → order (cash on delivery). The buyer then sees order.php?no=…&t=… */
require_once __DIR__ . '/includes/shop_layout.php';
require_once __DIR__ . '/includes/captcha.php';
shop_guard();

$o = shop_opts();
$form = ['name' => '', 'phone' => '', 'email' => '', 'address' => '', 'city' => '', 'pincode' => '', 'vehicle' => '', 'note' => ''];
$err = []; $fail = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    [$data, $err] = shop_order_form($_POST);
    $form = array_merge($form, array_map(fn($v) => (string) $v, array_intersect_key($_POST, $form)));
    if (trim((string) post('website')) !== '') { redirect('shop.php'); }   // a bot filled the hidden field
    if (!captcha_check((string) post('captcha_token'), (string) post('captcha'))) $err['captcha'] = 'The letters did not match — type the new picture.';
    if (!$err) {
        try {
            $order = shop_place_order($data, shop_cart());
            $_SESSION['shop_cart'] = [];
            $_SESSION['shop_last_order'] = [$order['order_no'], $order['token']];
            shop_notify($order);
            redirect('order.php?no=' . $order['order_no'] . '&t=' . $order['token'] . '&new=1');
        } catch (RuntimeException $e) {
            $fail = $e->getMessage();
        } catch (Throwable $e) {
            error_log('checkout: ' . $e->getMessage());
            $fail = 'Sorry, the order could not be saved. Please try again, or call us.';
        }
    }
}

[$lines, $problems] = shop_cart_lines();
if (!$lines && $_SERVER['REQUEST_METHOD'] !== 'POST') redirect('cart.php');
[$itemsTotal, $del, $total] = shop_totals($lines, $o);
$f = fn($k) => e($form[$k]);
$bad = fn($k) => isset($err[$k]) ? ' class="bad"' : '';
$msg = fn($k) => isset($err[$k]) ? '<small class="er">' . e($err[$k]) . '</small>' : '';
shop_page_start('Place order', '', 'cart', ['<meta name="robots" content="noindex">']);
?>
<h1 class="sp-title">Delivery details</h1>
<?php foreach ($problems as $pr): ?><div class="sp-note warn"><i class="bi bi-exclamation-triangle"></i> <?= e($pr) ?></div><?php endforeach; ?>
<?php if ($fail !== ''): ?><div class="sp-note warn"><i class="bi bi-exclamation-triangle"></i> <?= e($fail) ?> <a href="<?= url('cart.php') ?>">Open cart</a></div><?php endif; ?>
<?php if (!$lines): ?>
<div class="sp-empty"><i class="bi bi-cart3"></i><h3>Your cart is empty</h3><p><a class="btn btn-p" href="<?= url('shop.php') ?>">Shop now</a></p></div>
<?php else: ?>
<div class="cart-layout">
  <form method="post" class="form-card co-form" novalidate>
    <?= csrf_field() ?>
    <input type="text" name="website" value="" tabindex="-1" autocomplete="off" class="hp" aria-hidden="true">
    <div class="field-row">
      <div class="field"><label for="coName">Name *</label><input id="coName" name="name" value="<?= $f('name') ?>" required maxlength="150" autocomplete="name"<?= $bad('name') ?>><?= $msg('name') ?></div>
      <div class="field"><label for="coPhone">Mobile number *</label><input id="coPhone" name="phone" value="<?= $f('phone') ?>" required inputmode="tel" maxlength="16" autocomplete="tel" placeholder="10 digits"<?= $bad('phone') ?>><?= $msg('phone') ?></div>
    </div>
    <div class="field"><label for="coAddr">Delivery address *</label><textarea id="coAddr" name="address" rows="3" required maxlength="400" autocomplete="street-address" placeholder="Door no., street, area, landmark"<?= $bad('address') ?>><?= $f('address') ?></textarea><?= $msg('address') ?></div>
    <div class="field-row">
      <div class="field"><label for="coCity">Town / city</label><input id="coCity" name="city" value="<?= $f('city') ?>" maxlength="80" autocomplete="address-level2"></div>
      <div class="field"><label for="coPin">PIN code</label><input id="coPin" name="pincode" value="<?= $f('pincode') ?>" inputmode="numeric" maxlength="6" autocomplete="postal-code"<?= $bad('pincode') ?>><?= $msg('pincode') ?></div>
    </div>
    <div class="field-row">
      <div class="field"><label for="coVeh">Vehicle (model / year)</label><input id="coVeh" name="vehicle" value="<?= $f('vehicle') ?>" maxlength="80" placeholder="optional — we check the part fits"></div>
      <div class="field"><label for="coMail">Email</label><input id="coMail" name="email" type="email" value="<?= $f('email') ?>" maxlength="150" autocomplete="email" placeholder="optional"<?= $bad('email') ?>><?= $msg('email') ?></div>
    </div>
    <div class="field"><label for="coNote">Note for the shop</label><textarea id="coNote" name="note" rows="2" maxlength="500" placeholder="optional"><?= $f('note') ?></textarea></div>
    <div class="co-pay"><i class="bi bi-cash-coin"></i><div><b>Cash on delivery</b><small>Pay in cash (or UPI) when the parts reach you. We call you to confirm the order first.</small></div></div>
    <?= captcha_html($err['captcha'] ?? '', 'field') ?>
    <button class="btn btn-p w-100"><i class="bi bi-bag-check"></i>Place order · ₹<?= e(money($total)) ?></button>
  </form>
  <aside class="cart-sum">
    <h3>Your order</h3>
    <?php foreach ($lines as $l): ?><div class="co-line"><span><?= e($l['name']) ?> <small>× <?= (int) $l['qty'] ?></small></span><b>₹<?= e(money($l['amount'])) ?></b></div><?php endforeach; ?>
    <hr>
    <div><span>Items</span><b>₹<?= e(money($itemsTotal)) ?></b></div>
    <div><span>Delivery</span><b><?= $del > 0 ? '₹' . e(money($del)) : 'Free' ?></b></div>
    <div class="tot"><span>Total</span><b>₹<?= e(money($total)) ?></b></div>
    <a class="btn btn-ghost btn-sm w-100" href="<?= url('cart.php') ?>">Change cart</a>
  </aside>
</div>
<?php endif; ?>
<?php shop_page_end();
