<?php
// sitemap.xml (via .htaccess): the public pages of this copy.
//   many companies (billora): the product page + free-trial sign-up   ·   one shop: the shop's website home page
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/seo.php';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$root = site_origin() . BASE_URL;
$day = fn(string $f) => date('Y-m-d', (int) @filemtime(__DIR__ . '/' . $f) ?: time());
$pages = [[$root, $day(multi_company() ? 'landing.php' : 'index.php'), 'weekly', '1.0']];
if (multi_company()) $pages[] = [$root . 'register', $day('register.php'), 'monthly', '0.8'];
// one shop with the online shop open (V050): the catalogue and every product page
if (!multi_company()) {
    try {
        require_once __DIR__ . '/includes/shop.php';
        if (shop_on()) {
            $pages[] = [$root . 'shop', date('Y-m-d'), 'daily', '0.9'];
            foreach (all("SELECT i.id, i.name, DATE(i.updated_at) AS d FROM items i WHERE " . shop_where() . " ORDER BY i.id LIMIT 45000") as $it) {
                $pages[] = [site_origin() . shop_product_url($it), $it['d'], 'weekly', '0.6'];
            }
        }
    } catch (Throwable $e) { /* sitemap without the shop */ }
}
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as [$u, $d, $f, $p]) echo "  <url><loc>" . htmlspecialchars($u, ENT_XML1) . "</loc><lastmod>$d</lastmod><changefreq>$f</changefreq><priority>$p</priority></url>\n";
echo "</urlset>\n";
