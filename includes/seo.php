<?php
/**
 * Search / share tags for the public pages (register.php, signin.php, admin/login.php): description, keywords,
 * canonical, Open Graph (WhatsApp, Facebook, LinkedIn), Twitter card, icons. landing.php keeps its own full set.
 * Also robots.txt and sitemap.xml (robots.php, sitemap.php via .htaccess).
 */

/** This site's address, e.g. https://billora.codewemedia.com (no slash at the end). */
function site_origin(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
}

/** Words search engines may use for the billing software pages. */
const SEO_KEYWORDS = 'GST billing software, GST invoice app, billing software for shops, invoice software India, inventory management software, '
    . 'stock management app, retail billing software, wholesale billing software, GSTR-1 report, GSTR-3B, Android billing app, WhatsApp invoice, '
    . 'cloud billing software, small business billing software, wholesale and retail billing';

/**
 * The head tags. $o: title, description, path (this page, e.g. 'register.php'), image (absolute URL; default the product picture),
 * index (false = noindex), keywords (extra words, added in front), brand (true = name CodeWeMedia as author / publisher).
 */
function seo_head(array $o): string
{
    $origin = site_origin();
    $url = $origin . BASE_URL . (function_exists('clean_path') ? clean_path(ltrim((string) ($o['path'] ?? ''), '/')) : ltrim((string) ($o['path'] ?? ''), '/'));
    $img = $o['image'] ?? $origin . url('assets/img/og-billora.jpg');
    $title = (string) $o['title']; $desc = (string) $o['description'];
    $brand = $o['brand'] ?? true;
    $kw = trim(($o['keywords'] ?? '') . ', ' . SEO_KEYWORDS . ', ' . APP_NAME . ($brand ? ', CodeWeMedia' : ''), ', ');
    $t = [
        '<meta name="description" content="' . e($desc) . '">',
        '<meta name="keywords" content="' . e($kw) . '">',
        $brand ? '<meta name="author" content="CodeWeMedia">' : '',
        '<meta name="robots" content="' . (($o['index'] ?? true) ? 'index, follow, max-image-preview:large' : 'noindex, follow') . '">',
        '<meta name="application-name" content="' . e(APP_NAME) . '">',
        '<meta name="theme-color" content="#1d4ed8">',
        '<meta name="format-detection" content="telephone=no">',
        '<link rel="canonical" href="' . e($url) . '">',
        '<meta property="og:type" content="website">',
        '<meta property="og:site_name" content="' . e(APP_NAME . ($brand ? ' by CodeWeMedia' : '')) . '">',
        '<meta property="og:locale" content="en_IN">',
        '<meta property="og:url" content="' . e($url) . '">',
        '<meta property="og:title" content="' . e($title) . '">',
        '<meta property="og:description" content="' . e($desc) . '">',
        '<meta property="og:image" content="' . e($img) . '">',
        '<meta property="og:image:alt" content="' . e($title) . '">',
        '<meta name="twitter:card" content="summary_large_image">',
        '<meta name="twitter:title" content="' . e($title) . '">',
        '<meta name="twitter:description" content="' . e($desc) . '">',
        '<meta name="twitter:image" content="' . e($img) . '">',
    ];
    if (!empty($o['icons'])) {
        $t[] = '<link rel="icon" type="image/png" sizes="32x32" href="' . url('assets/img/favicon-32.png') . '">';
        $t[] = '<link rel="icon" type="image/png" sizes="192x192" href="' . url('assets/img/favicon-192.png') . '">';
        $t[] = '<link rel="apple-touch-icon" href="' . url('assets/img/apple-touch-icon.png') . '">';
    }
    return implode("\n", array_filter($t)) . "\n";
}
