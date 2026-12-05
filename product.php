<?php
/** Online shop: one product — photos (up to 3), MRP incl. GST, stock, add to cart, more from the same category. */
require_once __DIR__ . '/includes/shop_layout.php';
shop_guard();

$o = shop_opts();
$id = (int) get('id');
$it = $id ? one("SELECT i.* FROM items i WHERE i.id = ? AND " . shop_where($o), [$id]) : null;
if (!$it) {
    http_response_code(404);
    shop_page_start('Product not found');
    echo '<div class="sp-empty"><i class="bi bi-box"></i><h3>This product is not in the shop</h3><p><a class="btn btn-p" href="' . url('shop.php') . '">See all products</a></p></div>';
    shop_page_end();
    exit;
}
$photos = shop_images([$id])[$id] ?? [];
$price = shop_price($it);
[$ok, $max] = shop_orderable($it, $o);
$inStock = (float) $it['stock_qty'] > 0;
$related = $it['category'] ? all("SELECT i.* FROM items i WHERE " . shop_where($o) . " AND i.category = ? AND i.id <> ? ORDER BY (i.stock_qty > 0) DESC, RAND() LIMIT 4", [$it['category'], $id]) : [];
$relPhotos = shop_images(array_column($related, 'id'));
$anyFree = (bool) array_filter($photos, fn($p) => $p['source'] === 'free');

$desc = $it['name'] . ($it['brand'] ? ' by ' . $it['brand'] : '') . ' — ₹' . money($price) . ' (MRP incl. GST). ' . ($inStock ? 'In stock' : 'Out of stock') . ' at ' . company_name() . '. Cash on delivery.';
$head = ['<link rel="canonical" href="' . e(shop_abs_url(ltrim(substr(shop_product_url($it), strlen(BASE_URL)), '/'))) . '">',
         '<meta property="og:type" content="product">'];
if ($photos && ($u = shop_img_url($photos[0]['file']))) $head[] = '<meta property="og:image" content="' . e(shop_abs_url(ltrim(substr(strtok($u, '?'), strlen(BASE_URL)), '/'))) . '">';
$head[] = '<script type="application/ld+json">' . json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'Product', 'name' => $it['name'], 'sku' => $it['part_number'], 'mpn' => $it['mfr_part_no'] ?: null,
    'brand' => $it['brand'] ? ['@type' => 'Brand', 'name' => $it['brand']] : null, 'category' => $it['category'] ?: null,
    'offers' => ['@type' => 'Offer', 'priceCurrency' => 'INR', 'price' => number_format($price, 2, '.', ''),
                 'availability' => 'https://schema.org/' . ($inStock ? 'InStock' : 'OutOfStock'), 'seller' => ['@type' => 'Organization', 'name' => company_name()]],
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';
shop_page_start($it['name'], $desc, 'shop', $head);
?>
<?php if (get('added')): ?><div class="sp-note ok"><i class="bi bi-check-circle-fill"></i> Added to cart. <a href="<?= url('cart.php') ?>">View cart →</a> · <a href="<?= url('checkout.php') ?>">Place order →</a></div><?php endif; ?>
<nav class="sp-crumbs" aria-label="Breadcrumb">
  <a href="<?= url('shop.php') ?>">Shop</a>
  <?php if ($it['category']): ?><i class="bi bi-chevron-right"></i><a href="<?= url('shop.php?cat=' . rawurlencode($it['category'])) ?>"><?= e($it['category']) ?></a><?php endif; ?>
  <i class="bi bi-chevron-right"></i><span><?= e($it['name']) ?></span>
</nav>

<div class="pd">
  <div class="pd-gallery">
    <div class="pd-main">
      <?php if ($photos): foreach ($photos as $n => $ph): ?>
        <img src="<?= e(shop_img_url($ph['file'])) ?>" alt="<?= e($it['name'] . ($n ? ' — picture ' . ($n + 1) : '')) ?>" data-n="<?= $n ?>"<?= $n ? ' hidden loading="lazy"' : '' ?>>
      <?php endforeach; else: ?>
        <span class="sp-noimg big"><i class="bi bi-image"></i><small>Photo coming soon</small></span>
      <?php endif; ?>
    </div>
    <?php if (count($photos) > 1): ?>
    <div class="pd-thumbs" role="tablist" aria-label="Pictures">
      <?php foreach ($photos as $n => $ph): ?><button type="button" data-n="<?= $n ?>"<?= $n ? '' : ' class="on"' ?> aria-label="Picture <?= $n + 1 ?>"><img src="<?= e(shop_img_url($ph['file'])) ?>" alt="" loading="lazy"></button><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($anyFree): ?>
    <p class="pd-credit"><i class="bi bi-info-circle"></i> Representative picture<?= count($photos) > 1 ? 's' : '' ?> — the part you get may look different. Check the part number before ordering.
      <?php foreach ($photos as $ph): if ($ph['source'] !== 'free') continue; ?>
        <br><small><?= e($ph['credit']) ?> · <?= e(FREE_LICENCES[$ph['licence']] ?? $ph['licence']) ?><?php if ($ph['source_url']): ?> · <a href="<?= e($ph['source_url']) ?>" target="_blank" rel="noopener nofollow">source</a><?php endif; ?></small>
      <?php endforeach; ?></p>
    <?php endif; ?>
  </div>

  <div class="pd-info">
    <?php if ($it['brand']): ?><a class="sp-brand" href="<?= url('shop.php?brand=' . rawurlencode($it['brand'])) ?>"><?= e($it['brand']) ?></a><?php endif; ?>
    <h1><?= e($it['name']) ?></h1>
    <dl class="pd-meta">
      <div><dt><?= e(biz('code')) ?></dt><dd><?= e($it['part_number']) ?></dd></div>
      <?php if ($it['mfr_part_no']): ?><div><dt>Maker's part no.</dt><dd><?= e($it['mfr_part_no']) ?></dd></div><?php endif; ?>
      <?php if ($it['category']): ?><div><dt>Category</dt><dd><?= e($it['category']) ?></dd></div><?php endif; ?>
      <div><dt>Unit</dt><dd><?= e($it['unit']) ?></dd></div>
    </dl>
    <div class="pd-price">₹<?= e(money($price)) ?> <small>MRP incl. GST</small></div>
    <p class="pd-stock <?= $inStock ? 'in' : 'out' ?>"><i class="bi <?= $inStock ? 'bi-check-circle-fill' : 'bi-x-circle' ?>"></i> <?= $inStock ? 'In stock' : 'Out of stock' ?></p>

    <?php if ($ok): ?>
    <form method="post" action="<?= url('cart.php') ?>" class="pd-buy">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add"><input type="hidden" name="item_id" value="<?= $id ?>"><input type="hidden" name="back" value="product">
      <div class="qty-box"><button type="button" data-step="-1" aria-label="One less">−</button><input name="qty" type="number" value="1" min="1" max="<?= $max ?>" inputmode="numeric" aria-label="Quantity"><button type="button" data-step="1" aria-label="One more">+</button></div>
      <button class="btn btn-p"><i class="bi bi-cart-plus"></i>Add to cart</button>
      <button class="btn btn-ghost" name="buy" value="1"><i class="bi bi-lightning-charge"></i>Buy now</button>
    </form>
    <?php endif; ?>
    <?php if ($wa = shop_wa('Hi, I need ' . $it['name'] . ' (' . $it['part_number'] . '). ' . ($ok ? 'Does it fit my vehicle?' : 'When will it be available?'))): ?>
    <a class="btn btn-wa btn-sm" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i><?= $ok ? 'Ask if it fits my vehicle' : 'Ask when it is available' ?></a>
    <?php endif; ?>
    <ul class="pd-points">
      <li><i class="bi bi-cash-coin"></i> Cash on delivery — pay when you get it</li>
      <li><i class="bi bi-receipt"></i> GST bill with every order</li>
      <?php if ($o['area'] !== ''): ?><li><i class="bi bi-geo-alt"></i> <?= e($o['area']) ?></li><?php endif; ?>
    </ul>
  </div>
</div>

<?php if ($related): ?>
<h2 class="sp-h2">More in <?= e($it['category']) ?></h2>
<div class="sp-grid four"><?php foreach ($related as $r) echo shop_card($r, $relPhotos[(int) $r['id']] ?? [], $o); ?></div>
<?php endif; ?>
<?php shop_page_end();
