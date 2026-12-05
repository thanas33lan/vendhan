<?php
/**
 * Online shop: all products with a price, searchable, filtered by brand / category. Prices are the MRP (incl. GST).
 * See includes/shop.php.
 */
require_once __DIR__ . '/includes/shop_layout.php';
shop_guard();

$o = shop_opts();
$q = mb_substr(trim((string) get('q')), 0, 80);
$brand = mb_substr(trim((string) get('brand')), 0, 100);
$cat = mb_substr(trim((string) get('cat')), 0, 100);
$sort = in_array(get('sort'), ['new', 'low', 'high', 'name'], true) ? get('sort') : '';
$page = max(1, (int) get('p'));

$where = [shop_where($o)]; $p = [];
if ($q !== '') {
    foreach (array_slice(preg_split('/\s+/', $q), 0, 6) as $n => $w) {
        $where[] = "(i.name LIKE :w$n OR i.part_number LIKE :p$n OR i.mfr_part_no LIKE :m$n OR i.brand LIKE :b$n OR i.category LIKE :c$n)";
        $like = '%' . addcslashes($w, '%_\\') . '%';
        $p += ["w$n" => $like, "p$n" => $like, "m$n" => $like, "b$n" => $like, "c$n" => $like];
    }
}
$base = $where; $baseP = $p;   // filters list: counts within the search, before brand / category
if ($brand !== '') { $where[] = 'i.brand = :brand'; $p['brand'] = $brand; }
if ($cat !== '') { $where[] = 'i.category = :cat'; $p['cat'] = $cat; }
$W = implode(' AND ', $where);
$priceSql = "(CASE WHEN i.mrp > 0 THEN i.mrp ELSE i.sale_price * (1 + i.gst_rate / 100) END)";
$order = match ($sort) {
    'low' => "$priceSql ASC, i.name", 'high' => "$priceSql DESC, i.name", 'name' => 'i.name, i.id', 'new' => 'i.id DESC',
    default => "(i.stock_qty > 0) DESC, (SELECT COUNT(*) FROM item_images im WHERE im.item_id = i.id) > 0 DESC, i.name, i.id",
};
$total = (int) scalar("SELECT COUNT(*) FROM items i WHERE $W", $p);
$pages = max(1, (int) ceil($total / SHOP_PER_PAGE));
$page = min($page, $pages);
$items = all("SELECT i.* FROM items i WHERE $W ORDER BY $order LIMIT " . SHOP_PER_PAGE . " OFFSET " . (($page - 1) * SHOP_PER_PAGE), $p);
$photos = shop_images(array_column($items, 'id'));

$BW = implode(' AND ', $base);
$brands = all("SELECT i.brand AS v, COUNT(*) n FROM items i WHERE $BW AND i.brand IS NOT NULL AND i.brand <> '' GROUP BY i.brand ORDER BY i.brand", $baseP);
$cats = all("SELECT i.category AS v, COUNT(*) n FROM items i WHERE $BW AND i.category IS NOT NULL AND i.category <> '' GROUP BY i.category ORDER BY i.category", $baseP);

$link = function (array $change) use ($q, $brand, $cat, $sort): string {
    $a = array_filter(array_merge(['q' => $q, 'brand' => $brand, 'cat' => $cat, 'sort' => $sort], $change), fn($v) => $v !== '' && $v !== null && $v !== 1);
    return url('shop.php' . ($a ? '?' . http_build_query($a) : ''));
};
$title = $cat !== '' ? $cat : ($brand !== '' ? $brand : (business_type() === 'spares' ? 'Spare parts' : 'Products'));
$heading = $q !== '' ? 'Results for “' . $q . '”' : $title;
$canon = $page === 1 && $q === '' ? [] : ['<meta name="robots" content="noindex,follow">'];
shop_page_start($heading, 'Buy ' . strtolower($title) . ' online from ' . company_name() . '. Cash on delivery.', 'shop', $canon);
?>
<?php if (get('added')): ?><div class="sp-note ok"><i class="bi bi-check-circle-fill"></i> Added to cart. <a href="<?= url('cart.php') ?>">View cart →</a></div><?php endif; ?>
<div class="sp-head">
  <div>
    <h1><?= e($heading) ?></h1>
    <p class="muted"><?= number_format($total) ?> product<?= $total === 1 ? '' : 's' ?> · Prices are MRP incl. GST · <i class="bi bi-cash-coin"></i> Cash on delivery<?= $o['area'] !== '' ? ' · ' . e($o['area']) : '' ?></p>
  </div>
  <form class="sp-search" method="get" action="<?= url('shop.php') ?>" role="search">
    <i class="bi bi-search"></i>
    <input name="q" value="<?= e($q) ?>" placeholder="Search name, part number, brand…" aria-label="Search products">
    <?php if ($brand !== ''): ?><input type="hidden" name="brand" value="<?= e($brand) ?>"><?php endif; ?>
    <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
    <button class="btn btn-p btn-sm">Search</button>
  </form>
</div>

<div class="sp-layout">
  <aside class="sp-filters">
    <details open>
      <summary>Sort</summary>
      <ul>
        <?php foreach (['' => 'Best match', 'low' => 'Price: low to high', 'high' => 'Price: high to low', 'name' => 'Name A–Z', 'new' => 'Newest'] as $k => $l): ?>
        <li><a href="<?= e($link(['sort' => $k, 'p' => null])) ?>"<?= $sort === $k ? ' class="on"' : '' ?>><?= $l ?></a></li>
        <?php endforeach; ?>
      </ul>
    </details>
    <?php if ($cats): ?>
    <details<?= count($cats) <= 30 || $cat !== '' ? ' open' : '' ?>>
      <summary>Category</summary>
      <ul class="sp-scroll">
        <?php if ($cat !== ''): ?><li><a href="<?= e($link(['cat' => '', 'p' => null])) ?>"><i class="bi bi-x"></i> All categories</a></li><?php endif; ?>
        <?php foreach ($cats as $c): ?><li><a href="<?= e($link(['cat' => $c['v'], 'p' => null])) ?>"<?= $cat === $c['v'] ? ' class="on"' : '' ?>><?= e($c['v']) ?> <small><?= (int) $c['n'] ?></small></a></li><?php endforeach; ?>
      </ul>
    </details>
    <?php endif; ?>
    <?php if ($brands): ?>
    <details<?= count($brands) <= 30 || $brand !== '' ? ' open' : '' ?>>
      <summary>Brand</summary>
      <ul class="sp-scroll">
        <?php if ($brand !== ''): ?><li><a href="<?= e($link(['brand' => '', 'p' => null])) ?>"><i class="bi bi-x"></i> All brands</a></li><?php endif; ?>
        <?php foreach ($brands as $b): ?><li><a href="<?= e($link(['brand' => $b['v'], 'p' => null])) ?>"<?= $brand === $b['v'] ? ' class="on"' : '' ?>><?= e($b['v']) ?> <small><?= (int) $b['n'] ?></small></a></li><?php endforeach; ?>
      </ul>
    </details>
    <?php endif; ?>
  </aside>

  <section>
    <?php if (!$items): ?>
    <div class="sp-empty"><i class="bi bi-search"></i><h3>Nothing found</h3>
      <p>Try other words, or ask us — we may have it in the shop.</p>
      <?php if ($wa = shop_wa('Hi, I need ' . ($q !== '' ? $q : 'a part') . '. Is it available?')): ?><a class="btn btn-wa" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i>Ask on WhatsApp</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="sp-grid">
      <?php foreach ($items as $it) echo shop_card($it, $photos[(int) $it['id']] ?? [], $o); ?>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="sp-pages" aria-label="Pages">
      <?php if ($page > 1): ?><a href="<?= e($link(['p' => $page - 1])) ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
      <?php
        $show = array_unique(array_filter([1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages], fn($n) => $n >= 1 && $n <= $pages));
        sort($show); $prev = 0;
        foreach ($show as $n): if ($n - $prev > 1): ?><span>…</span><?php endif; $prev = $n; ?>
        <a href="<?= e($link(['p' => $n])) ?>"<?= $n === $page ? ' class="on" aria-current="page"' : '' ?>><?= $n ?></a>
      <?php endforeach; ?>
      <?php if ($page < $pages): ?><a href="<?= e($link(['p' => $page + 1])) ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
    </nav>
    <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php shop_page_end();
