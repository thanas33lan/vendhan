<?php
/**
 * Page frame of the online shop pages (shop.php, product.php, cart.php, checkout.php, order.php): the website's own
 * look — theme colours, light / dark, nav bar, footer with "Staff login" — so the shop is part of the website.
 * Styles: assets/site/site.css (website) + assets/site/shop.css (shop).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';          // session (the cart lives in it) + licence guard
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/site.php';
require_once __DIR__ . '/shop.php';
lang_start();

/** Shop closed / not set up: the visitor goes to the website. */
function shop_guard(): void
{
    if (multi_company() && TENANT === '') redirect('');
    try { $ready = (int) scalar("SELECT COUNT(*) FROM users") > 0; } catch (Throwable $e) { $ready = false; }
    if (!$ready || !shop_on()) redirect('');
}

/** Contact details the frame needs. */
function shop_contact(): array
{
    $S = site_content();
    $phone = trim((string) setting('company_phone', ''));
    $wa = site_phone_digits(trim((string) $S['contact']['whatsapp']) ?: $phone);
    $show = preg_match('/^\+?91?(\d{5})(\d{5})$/', preg_replace('/[^\d+]/', '', $phone), $m) ? '+91 ' . $m[1] . ' ' . $m[2] : $phone;
    return ['phone' => $phone, 'phoneShow' => $show, 'tel' => $phone !== '' ? 'tel:+' . site_phone_digits($phone) : '', 'wa' => $wa,
            'email' => trim((string) setting('company_email', '')), 'address' => trim((string) setting('company_address', ''))];
}

/** WhatsApp link to the shop with a message ('' when the shop has no number). */
function shop_wa(string $msg = ''): string
{
    $n = shop_contact()['wa'];
    return $n !== '' ? 'https://wa.me/' . $n . ($msg !== '' ? '?text=' . rawurlencode($msg) : '') : '';
}

function shop_page_start(string $title, string $description = '', string $active = 'shop', array $extraHead = []): void
{
    $S = site_content(); $T = $S['theme'];
    $mode = in_array($T['mode'], ['light', 'dark', 'auto'], true) ? $T['mode'] : 'auto';
    $c = shop_contact();
    $count = shop_cart_count();
    $full = $title . ' · ' . company_name();
    ?>
<!doctype html>
<html lang="en" data-theme="<?= $mode === 'dark' ? 'dark' : 'light' ?>"<?= empty($T['animations']) ? ' class="no-anim"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($full) ?></title>
<?php if ($description !== ''): ?><meta name="description" content="<?= e(mb_substr($description, 0, 300)) ?>"><?php endif; ?>
<meta property="og:title" content="<?= e($full) ?>">
<?= implode("\n", $extraHead) ?>
<?= favicon_tags() ?>
<?= site_theme_head() ?>
<?= lang_head() ?>
<link rel="stylesheet" href="<?= url('assets/site/shop.css') . '?v=' . filemtime(APP_ROOT . '/assets/site/shop.css') ?>">
</head>
<body class="shop-page">
<div class="progress" aria-hidden="true"></div>
<nav class="nav scrolled" aria-label="Main">
  <div class="wrap">
    <?= site_brand_html(url('')) ?>
    <ul class="menu" id="menu">
      <li><a href="<?= url('') ?>">Home</a></li>
      <li><a href="<?= url('shop.php') ?>"<?= $active === 'shop' ? ' class="active"' : '' ?>>Shop</a></li>
      <li><a href="<?= url('') ?>#contact">Contact</a></li>
    </ul>
    <div class="nav-actions">
      <?= lang_switch_html('site-lang') ?>
      <?php if (!empty($T['toggle'])): ?><button class="icon-btn" type="button" id="themeBtn" aria-label="Switch light / dark"><i class="bi bi-moon-stars-fill"></i></button><?php endif; ?>
      <a class="icon-btn cart-btn<?= $active === 'cart' ? ' on' : '' ?>" href="<?= url('cart.php') ?>" aria-label="Cart (<?= $count ?>)"><i class="bi bi-cart3"></i><?php if ($count): ?><b><?= $count > 99 ? '99+' : $count ?></b><?php endif; ?></a>
      <?php if ($c['tel']): ?><a class="btn btn-p btn-sm nav-call" href="<?= e($c['tel']) ?>"><i class="bi bi-telephone-fill"></i><?= e($c['phoneShow']) ?></a><?php endif; ?>
      <button class="icon-btn burger" type="button" id="burger" aria-label="Menu" aria-controls="menu" aria-expanded="false"><i class="bi bi-list"></i></button>
    </div>
  </div>
</nav>
<main class="shop-main"><div class="wrap">
<?php
}

function shop_page_end(): void
{
    $S = site_content();
    $c = shop_contact();
    $shop = company_name();
    $x = fn($v) => e(site_text(__((string) $v)));
    ?>
</div></main>
<footer class="foot">
  <svg class="foot-gear" viewBox="0 0 300 300" aria-hidden="true"><path class="spin" d="<?= site_gear_path(150, 150, 140, 118, 16) ?>"/></svg>
  <div class="wrap">
    <div class="foot-grid">
      <div>
        <?= site_brand_html(url('')) ?>
        <p><?= $x($S['footer']['about']) ?></p>
      </div>
      <div>
        <h4>Shop</h4>
        <ul>
          <li><a href="<?= url('shop.php') ?>">All products</a></li>
          <li><a href="<?= url('cart.php') ?>">Cart</a></li>
          <li><a href="<?= url('') ?>">Home</a></li>
        </ul>
      </div>
      <div>
        <h4>Get in touch</h4>
        <ul>
          <?php if ($c['phone']): ?><li><a href="<?= e($c['tel']) ?>"><i class="bi bi-telephone me-1"></i> <?= e($c['phoneShow']) ?></a></li><?php endif; ?>
          <?php if ($c['wa']): ?><li><a href="<?= e(shop_wa()) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a></li><?php endif; ?>
          <?php if ($c['email']): ?><li><a href="mailto:<?= e($c['email']) ?>"><i class="bi bi-envelope"></i> <?= e($c['email']) ?></a></li><?php endif; ?>
          <?php if ($c['address']): ?><li><i class="bi bi-geo-alt"></i> <?= e($c['address']) ?></li><?php endif; ?>
        </ul>
      </div>
    </div>
    <div class="foot-bottom">
      <span>&copy; <?= date('Y') ?> <?= e($shop) ?>. All rights reserved.</span>
      <span class="foot-links">
        <?php if (!empty($S['footer']['login_link'])): ?><a href="<?= url('admin/login.php') ?>"><i class="bi bi-lock"></i> Staff login</a><?php endif; ?>
        <?= vendor_credit('<span>&copy; ' . date('Y') . ' ' . VENDOR_NAME . '</span>
          <span class="credit-logo">
            <span class="mono" role="img" aria-label="' . VENDOR_NAME . '" style="--cwm:url(\'' . url('assets/img/codewemedia-mono.png') . '\')"></span>
            <img class="color" src="' . url('assets/img/codewemedia.png') . '" alt="" aria-hidden="true">
          </span>', 'credit') ?>
      </span>
    </div>
  </div>
</footer>
<div class="fab">
  <button class="top" type="button" aria-label="Back to top"><i class="bi bi-arrow-up"></i></button>
  <?php if ($c['wa']): ?><a href="<?= e(shop_wa(__(site_wa_hello()))) ?>" target="_blank" rel="noopener" aria-label="Chat on WhatsApp"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
</div>
<script src="<?= url('assets/site/site.js') . '?v=' . filemtime(APP_ROOT . '/assets/site/site.js') ?>" defer></script>
<script src="<?= url('assets/site/shop.js') . '?v=' . filemtime(APP_ROOT . '/assets/site/shop.js') ?>" defer></script>
</body>
</html>
<?php
}

/** A product card for the catalogue. */
function shop_card(array $it, array $photos, array $o): string
{
    $price = shop_price($it);
    [$ok] = shop_orderable($it, $o);
    $p = $photos[0] ?? null;
    $img = $p ? shop_img_url($p['file']) : '';
    $href = shop_product_url($it);
    $h = '<article class="sp-card">'
       . '<a class="sp-ph" href="' . e($href) . '">'
       . ($img ? '<img src="' . e($img) . '" alt="' . e($it['name']) . '" loading="lazy">' : '<span class="sp-noimg"><i class="bi bi-image"></i></span>')
       . ($p && $p['source'] === 'free' ? '<span class="sp-rep" title="Representative picture">Ref. picture</span>' : '')
       . ((float) $it['stock_qty'] > 0 ? '' : '<span class="sp-out">Out of stock</span>')
       . '</a><div class="sp-body">'
       . ($it['brand'] ? '<span class="sp-brand">' . e($it['brand']) . '</span>' : '')
       . '<h3><a href="' . e($href) . '">' . e($it['name']) . '</a></h3>'
       . '<small class="sp-pn">' . e($it['part_number']) . ($it['mfr_part_no'] ? ' · ' . e($it['mfr_part_no']) : '') . '</small>'
       . '<div class="sp-foot"><span class="sp-price">₹' . e(money($price)) . '</span>';
    if ($ok) {
        $h .= '<form method="post" action="' . e(url('cart.php')) . '" class="sp-add">' . csrf_field()
            . '<input type="hidden" name="action" value="add"><input type="hidden" name="item_id" value="' . (int) $it['id'] . '"><input type="hidden" name="qty" value="1">'
            . '<button class="btn btn-p btn-sm" aria-label="Add ' . e($it['name']) . ' to cart"><i class="bi bi-cart-plus"></i>Add</button></form>';
    } elseif ($wa = shop_wa('Hi, is ' . $it['name'] . ' (' . $it['part_number'] . ') available?')) {
        $h .= '<a class="btn btn-ghost btn-sm" href="' . e($wa) . '" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i>Ask</a>';
    }
    return $h . '</div></div></article>';
}
