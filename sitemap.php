<?php
// sitemap.xml (via .htaccess): the public pages of this copy.
//   many companies (billora): the product page + free-trial sign-up   ·   one shop: the shop's website home page
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_page.php';   // seo.php, product_page_host()
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$root = site_origin() . BASE_URL;
$day = fn(string $f) => date('Y-m-d', (int) @filemtime(__DIR__ . '/' . $f) ?: time());
$pages = [[$root, $day(!multi_company() ? 'index.php' : (product_page_host() ? 'product_page.php' : 'landing.php')), 'weekly', '1.0']];
if (multi_company() && !product_page_host()) $pages[] = [$root . 'register', $day('register.php'), 'monthly', '0.8'];
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as [$u, $d, $f, $p]) echo "  <url><loc>" . htmlspecialchars($u, ENT_XML1) . "</loc><lastmod>$d</lastmod><changefreq>$f</changefreq><priority>$p</priority></url>\n";
echo "</urlset>\n";
