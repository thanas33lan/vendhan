<?php
// robots.txt (via .htaccess): the public pages may be indexed, the billing software itself not.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/seo.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
$b = BASE_URL;
echo "User-agent: *\nAllow: {$b}\n";
foreach (['admin/', 'api/', 'bills/', 'config/', 'includes/', 'tools/', 'vendor/', 'share.php', 'install.php', 'activate.php', 'captcha.php', 'licence_api.php', 'licence_chat.php', 'licence_notify.php'] as $p) echo "Disallow: {$b}{$p}\n";
echo "\nSitemap: " . site_origin() . $b . "sitemap.xml\n";
