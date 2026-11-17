<?php
/**
 * Public one-page website (index.php) and its manager (admin/site/index.php).
 *
 * Everything the website shows lives in ONE settings row, `site_content` (JSON). site_content() merges it over
 * site_defaults(), so a fresh shop gets a complete, good-looking page and any field the admin never touched keeps
 * its default. Shop name, logo, phone, email, address and GSTIN are NOT stored here — they always come from
 * Settings → Company, so the website and the bills can never disagree.
 *
 * Images: a value is a path relative to the app folder — the built-in artwork in assets/site/img/*.svg, or an upload
 * in assets/uploads/site/ (re-encoded to WEBP by site_save_image(); never served as uploaded).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const SITE_UPLOAD_DIR = 'assets/uploads/site';
const SITE_ART_DIR    = 'assets/site/img';

/** Sections of the page in their default order: key => [admin label, icon]. */
const SITE_SECTIONS = [
    'hero'         => ['Hero banner',        'bi-stars'],
    'stats'        => ['Numbers strip',      'bi-123'],
    'products'     => ['Products',           'bi-box-seam'],
    'services'     => ['Why choose us',      'bi-patch-check'],
    'brands'       => ['Brands',             'bi-award'],
    'about'        => ['About the shop',     'bi-shop'],
    'gallery'      => ['Gallery',            'bi-images'],
    'testimonials' => ['Customer reviews',   'bi-chat-quote'],
    'cta'          => ['Call-to-action band','bi-megaphone'],
    'contact'      => ['Contact & enquiry',  'bi-geo-alt'],
];

/** Colour presets offered in the manager: name => [primary, secondary]. */
const SITE_PRESETS = [
    'Racing Orange' => ['#ff6a00', '#2563eb'],
    'Royal Blue'    => ['#2563eb', '#f59e0b'],
    'Crimson'       => ['#e11d48', '#0ea5e9'],
    'Emerald'       => ['#059669', '#f97316'],
    'Violet'        => ['#7c3aed', '#14b8a6'],
    'Gold & Steel'  => ['#d4a017', '#475569'],
];

const SITE_FONTS = ['Poppins', 'Outfit', 'Rajdhani', 'Exo 2', 'Montserrat', 'Inter'];

/** Bootstrap-icon names the admin can pick for feature cards and numbers. */
const SITE_ICONS = ['bi-patch-check', 'bi-truck', 'bi-tools', 'bi-shield-check', 'bi-lightning-charge', 'bi-cash-coin',
    'bi-clock-history', 'bi-headset', 'bi-box-seam', 'bi-award', 'bi-people', 'bi-gear-wide-connected', 'bi-speedometer2',
    'bi-star', 'bi-whatsapp', 'bi-geo-alt', 'bi-wrench-adjustable', 'bi-fuel-pump', 'bi-battery-charging', 'bi-calendar-check',
    'bi-hand-thumbs-up', 'bi-currency-rupee', 'bi-gem', 'bi-heart'];

function site_defaults(): array
{
    $a = SITE_ART_DIR . '/';
    return [
        'theme' => [
            'mode' => 'auto',          // light | dark | auto (follows the visitor's phone/computer)
            'toggle' => 1,             // visitors may switch light/dark
            'primary' => '#ff6a00',
            'secondary' => '#2563eb',
            'font' => 'Poppins',
            'radius' => 18,
            'animations' => 1,
        ],
        'seo' => [
            'title' => '',             // empty = "<shop name> · Genuine Spare Parts"
            'description' => 'Genuine two-wheeler, car and commercial-vehicle spare parts, lubricants, filters, batteries and accessories — at the right price, ready on the shelf.',
        ],
        'sections' => array_map(fn() => ['on' => 1], SITE_SECTIONS),
        'order' => array_keys(SITE_SECTIONS),
        'hero' => [
            'badge' => 'Genuine parts · Trusted since years',
            'title' => 'Every part your',
            'highlight' => 'vehicle needs.',
            'subtitle' => 'Engine, brakes, electricals, filters, lubricants and more — genuine spares from top brands, on the shelf and ready to fit. Walk in, call or WhatsApp us.',
            'btn1' => 'Call now',
            'btn2' => 'WhatsApp us',
            'image' => '',             // empty = animated built-in artwork
            'chips' => "Genuine parts\nBest dealer prices\nFast doorstep delivery",
        ],
        'stats' => [
            'items' => [
                ['value' => '{parts}+', 'label' => 'Parts in stock',     'icon' => 'bi-box-seam'],
                ['value' => '{brands}+', 'label' => 'Trusted brands',    'icon' => 'bi-award'],
                ['value' => '1000+',    'label' => 'Happy customers',    'icon' => 'bi-people'],
                ['value' => '7 days',   'label' => 'Open every week',    'icon' => 'bi-calendar-check'],
            ],
        ],
        'products' => [
            'kicker' => 'What we sell',
            'title' => 'Spare parts for every ride',
            'subtitle' => 'From daily commuters to heavy commercial vehicles — find the right part, the first time.',
            'items' => [
                ['title' => 'Engine Parts',      'tag' => 'Pistons · Rings · Gaskets', 'text' => 'Pistons, rings, valves, gasket kits, timing parts and complete engine overhaul kits.', 'image' => $a . 'engine.svg'],
                ['title' => 'Brakes & Clutch',   'tag' => 'Stop safe',                 'text' => 'Brake shoes, pads, discs, cables and clutch plates for sure, smooth stopping.', 'image' => $a . 'brakes.svg'],
                ['title' => 'Electricals',       'tag' => 'Spark · Wiring · CDI',      'text' => 'Spark plugs, CDI units, relays, switches, horns and wiring harnesses.', 'image' => $a . 'electrical.svg'],
                ['title' => 'Batteries',         'tag' => 'Warranty backed',           'text' => 'Long-life batteries for bikes, cars and tractors with genuine warranty.', 'image' => $a . 'battery.svg'],
                ['title' => 'Oils & Lubricants', 'tag' => 'Engine · Gear · Grease',    'text' => 'Engine oils, gear oils, coolants and greases from the brands mechanics trust.', 'image' => $a . 'lubricants.svg'],
                ['title' => 'Filters',           'tag' => 'Oil · Air · Fuel',          'text' => 'Oil, air and fuel filters for two-wheelers, LCV and HCV — keep engines clean.', 'image' => $a . 'filters.svg'],
                ['title' => 'Bearings',          'tag' => 'Wheel · Engine',            'text' => 'Ball and roller bearings, wheel bearing kits and seals for a smooth, silent ride.', 'image' => $a . 'bearings.svg'],
                ['title' => 'Suspension',        'tag' => 'Shocks · Bushes',           'text' => 'Shock absorbers, fork parts, bushes and steering parts for a comfortable ride.', 'image' => $a . 'suspension.svg'],
            ],
        ],
        'services' => [
            'kicker' => 'Why choose us',
            'title' => 'The parts shop mechanics recommend',
            'subtitle' => 'Honest prices, genuine stock and people who know their parts.',
            'items' => [
                ['icon' => 'bi-patch-check',      'title' => '100% Genuine',        'text' => 'Only original and OEM-grade parts from authorised distributors.'],
                ['icon' => 'bi-cash-coin',        'title' => 'Best Prices',         'text' => 'Fair retail prices and special rates for dealers and garages.'],
                ['icon' => 'bi-lightning-charge', 'title' => 'Ready Stock',         'text' => 'Thousands of parts on the shelf — no waiting for orders.'],
                ['icon' => 'bi-tools',            'title' => 'Expert Advice',       'text' => 'Tell us your vehicle and we find the exact matching part.'],
                ['icon' => 'bi-truck',            'title' => 'Quick Delivery',      'text' => 'Fast delivery to garages and workshops around town.'],
                ['icon' => 'bi-receipt',          'title' => 'Proper GST Bills',    'text' => 'Every sale with a proper GST invoice for your accounts.'],
            ],
        ],
        'brands' => [
            'kicker' => 'Brands we stock',
            'title' => 'Trusted names, genuine parts',
            'list' => "TVS\nMahindra\nCastrol\nSKF\nGreaves\nElofic\nVeedol\nTata\nMack\nNexton\nBosch\nMinda",
        ],
        'about' => [
            'kicker' => 'About us',
            'title' => 'Your neighbourhood spare parts experts',
            'text' => "We are a family-run auto spares shop serving riders, drivers, mechanics and fleet owners. Our counter is stocked with genuine parts for two-wheelers, cars, tractors and commercial vehicles.\n\nWhether you need one spark plug or a full engine kit, we help you pick the right part at the right price — with a proper bill every time.",
            'points' => "Genuine parts from authorised distributors\nSpecial dealer and garage pricing\nGST invoice with every sale\nUPI, cash and credit for regular customers",
            'image' => $a . 'about.svg',
            'badge_value' => '{parts}+',
            'badge_label' => 'parts on our shelves',
        ],
        'gallery' => [
            'kicker' => 'Gallery',
            'title' => 'Inside our store',
            'subtitle' => 'A look at the racks, the parts and the work we love.',
            'items' => [
                ['image' => $a . 'shelves.svg',   'caption' => 'Well-stocked racks'],
                ['image' => $a . 'wheel.svg',     'caption' => 'Wheels & tyres'],
                ['image' => $a . 'gears.svg',     'caption' => 'Transmission parts'],
                ['image' => $a . 'headlight.svg', 'caption' => 'Lighting'],
                ['image' => $a . 'chain.svg',     'caption' => 'Chain & sprocket kits'],
                ['image' => $a . 'tools.svg',     'caption' => 'Workshop support'],
            ],
        ],
        'testimonials' => [
            'kicker' => 'Reviews',
            'title' => 'What our customers say',
            'items' => [
                ['name' => 'Murugan',    'place' => 'Mechanic, Tenkasi', 'rating' => 5, 'text' => 'Every part I need is available here. Genuine stock and the dealer price helps my garage a lot.'],
                ['name' => 'Karthik S.', 'place' => 'Bike owner',        'rating' => 5, 'text' => 'They found the exact brake shoe for my old bike in two minutes. Very helpful people.'],
                ['name' => 'Selvi Transports', 'place' => 'Fleet owner', 'rating' => 5, 'text' => 'Filters and oils for our lorries always in stock, with proper GST bills. Reliable shop.'],
            ],
        ],
        'cta' => [
            'title' => 'Need a part today?',
            'text' => 'Send us the part name or a photo on WhatsApp — we check stock and reply with the price right away.',
            'button' => 'Ask on WhatsApp',
        ],
        'contact' => [
            'kicker' => 'Visit us',
            'title' => 'Come to the shop or send an enquiry',
            'hours' => "Mon – Sat: 9:00 AM – 9:00 PM\nSunday: 9:00 AM – 1:00 PM",
            'whatsapp' => '',          // empty = company phone
            'map' => 1,
            'map_query' => '',         // empty = company address
            'show_gstin' => 1,
            'form' => 1,               // enquiry form (sends to WhatsApp)
        ],
        'footer' => [
            'about' => 'Genuine spare parts, lubricants and accessories for every vehicle — with honest prices and expert help.',
            'login_link' => 1,
        ],
    ];
}

/** Deep merge: values from $over win; lists (items) from $over replace the default list entirely. */
function site_merge(array $base, array $over): array
{
    foreach ($over as $k => $v) {
        if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !array_is_list($v) && !array_is_list($base[$k])) {
            $base[$k] = site_merge($base[$k], $v);
        } else {
            $base[$k] = $v;
        }
    }
    return $base;
}

/** The website content: saved values over the defaults. */
function site_content(): array
{
    static $c = null;
    if ($c === null) {
        $saved = json_decode((string) setting('site_content', ''), true);
        $c = site_merge(site_defaults(), is_array($saved) ? $saved : []);
        // section order: keep known sections, add any new ones at the end
        $order = array_values(array_filter((array) $c['order'], fn($k) => isset(SITE_SECTIONS[$k])));
        foreach (array_keys(SITE_SECTIONS) as $k) if (!in_array($k, $order, true)) $order[] = $k;
        $c['order'] = $order;
    }
    return $c;
}

/** Save one part of the content (e.g. 'hero') and keep the rest. */
function site_save(string $part, $value): void
{
    $saved = json_decode((string) setting('site_content', ''), true);
    if (!is_array($saved)) $saved = [];
    $saved[$part] = $value;
    save_setting('site_content', json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Forget the saved value of a part (back to the default). */
function site_reset(string $part): void
{
    $saved = json_decode((string) setting('site_content', ''), true);
    if (!is_array($saved)) return;
    unset($saved[$part]);
    save_setting('site_content', json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Is this a path we serve as a website image (built-in artwork or a site upload)? Blocks anything else. */
function site_image_ok(string $rel): bool
{
    if ($rel === '' || str_contains($rel, '..')) return false;
    $ok = str_starts_with($rel, SITE_ART_DIR . '/') || str_starts_with($rel, SITE_UPLOAD_DIR . '/');
    return $ok && preg_match('/\.(svg|webp|png|jpe?g|gif)$/i', $rel) && is_file(APP_ROOT . '/' . $rel);
}

/** Public URL of a website image (cache-busted), or '' when missing. */
function site_img(?string $rel): string
{
    $rel = (string) $rel;
    return site_image_ok($rel) ? url($rel) . '?v=' . filemtime(APP_ROOT . '/' . $rel) : '';
}

/** Built-in artwork files the admin can pick from (relative paths). */
function site_builtin_images(): array
{
    $out = [];
    foreach (glob(APP_ROOT . '/' . SITE_ART_DIR . '/*.svg') ?: [] as $f) $out[] = SITE_ART_DIR . '/' . basename($f);
    sort($out);
    return $out;
}

/**
 * Save an uploaded picture for the website: checked with getimagesize, re-encoded with GD to WEBP (strips anything
 * that is not the picture), scaled to at most $maxPx. Returns [relative path, null] or [null, error].
 */
function site_save_image(array $up, int $maxPx = 1600): array
{
    if (($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if (($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'] ?? '')) return [null, 'upload failed (code ' . (int) ($up['error'] ?? 0) . ')'];
    if ($up['size'] > 8 * 1024 * 1024) return [null, 'picture is over 8 MB'];
    $info = @getimagesize($up['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return [null, 'use a JPG, PNG, WEBP or GIF picture'];
    $src = @imagecreatefromstring(file_get_contents($up['tmp_name']));
    if (!$src) return [null, 'that file is not a readable picture'];
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {          // phone photos: honour rotation
        $o = (int) (@exif_read_data($up['tmp_name'])['Orientation'] ?? 1);
        if ($o === 3) $src = imagerotate($src, 180, 0); elseif ($o === 6) $src = imagerotate($src, -90, 0); elseif ($o === 8) $src = imagerotate($src, 90, 0);
    }
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = APP_ROOT . '/' . SITE_UPLOAD_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'could not create ' . SITE_UPLOAD_DIR . ' (is assets/uploads writable?)'];
    $rel = SITE_UPLOAD_DIR . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.webp';
    if (!@imagewebp($dst, APP_ROOT . '/' . $rel, 82)) return [null, 'could not save the picture'];
    @chmod(APP_ROOT . '/' . $rel, 0644);
    return [$rel, null];
}

/** Delete uploaded site pictures that no saved content uses any more (built-in artwork is never touched). */
function site_cleanup_uploads(): int
{
    $json = (string) setting('site_content', '');
    $n = 0;
    foreach (glob(APP_ROOT . '/' . SITE_UPLOAD_DIR . '/*') ?: [] as $f) {
        $rel = SITE_UPLOAD_DIR . '/' . basename($f);
        if (!str_contains($json, $rel) && filemtime($f) < time() - 60 && @unlink($f)) $n++;
    }
    return $n;
}

/** Live numbers for {parts} {brands} {categories} {customers} {years} in stats / badges. */
function site_tokens(): array
{
    static $t = null;
    if ($t !== null) return $t;
    $round = function (int $n): string {
        if ($n >= 1000) return number_format((int) (floor($n / 100) * 100));
        if ($n >= 100) return (string) (int) (floor($n / 10) * 10);
        return (string) $n;
    };
    try {
        $parts = (int) scalar("SELECT COUNT(*) FROM items WHERE active = 1");
        $brands = (int) scalar("SELECT COUNT(DISTINCT brand) FROM items WHERE active = 1 AND brand <> ''");
        $cats = (int) scalar("SELECT COUNT(DISTINCT category) FROM items WHERE active = 1 AND category <> ''");
        $cust = (int) scalar("SELECT COUNT(*) FROM customers");
        $first = (string) scalar("SELECT MIN(invoice_date) FROM invoices");
    } catch (Throwable $e) {
        $parts = $brands = $cats = $cust = 0; $first = '';
    }
    $years = $first ? max(1, (int) date('Y') - (int) substr($first, 0, 4)) : 1;
    return $t = ['{parts}' => $round($parts), '{brands}' => $round($brands), '{categories}' => $round($cats),
                 '{customers}' => $round($cust), '{years}' => (string) $years];
}

function site_text(?string $s): string
{
    return strtr((string) $s, site_tokens());
}

/** Lines of a textarea as a clean list. */
function site_lines(?string $s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $s)), 'strlen'));
}

/** "#rrggbb" or the fallback. */
function site_color(?string $c, string $fallback): string
{
    return preg_match('/^#[0-9a-f]{6}$/i', (string) $c) ? strtolower($c) : $fallback;
}

/** "r, g, b" of a #rrggbb colour (for rgba() in CSS). */
function site_rgb(string $hex): string
{
    return implode(', ', array_map('hexdec', str_split(ltrim($hex, '#'), 2)));
}

/** Digits for wa.me / tel: from a phone number ("+91 99437 34726" → 919943734726). */
function site_phone_digits(string $phone): string
{
    $p = preg_replace('/\D+/', '', $phone);
    if (strlen($p) === 10) $p = preg_replace('/\D+/', '', (string) setting('country_code', '91')) . $p;
    return $p;
}

/** SVG path of a gear (used by the animated hero artwork). */
function site_gear_path(float $cx, float $cy, float $ro, float $ri, int $teeth): string
{
    $pts = [];
    $step = 2 * M_PI / $teeth;
    for ($i = 0; $i < $teeth; $i++) {
        foreach ([[0, $ri], [0.19, $ri], [0.27, $ro], [0.73, $ro], [0.81, $ri]] as [$f, $r]) {
            $a = ($i + $f) * $step;
            $pts[] = round($cx + $r * cos($a), 1) . ',' . round($cy + $r * sin($a), 1);
        }
    }
    return 'M' . implode(' L', $pts) . 'Z';
}

/**
 * Animated brand block: logo (3D coin turn, shape-hugging colour shadow, light sweep in the logo's shape) + shop name (colour sweep)
 * + slogan (letters rise in). Used in the website nav / footer and on the login page. Styles: assets/site/site.css.
 */
function site_brand_html(string $href = '#home', string $extraClass = '', bool $tag = true): string
{
    $logo = company_logo_url() ?: url('assets/img/logo-mark.svg');
    $slogan = $tag ? trim((string) setting('company_tagline', '')) : '';
    $letters = '';
    foreach (mb_str_split($slogan) as $i => $ch) {
        $letters .= '<span style="--i:' . $i . '">' . ($ch === ' ' ? '&nbsp;' : e($ch)) . '</span>';
    }
    return '<a class="brand ' . e($extraClass) . '" href="' . e($href) . '">'
         . '<span class="logo" style="--logo:url(\'' . e($logo) . '\')"><span class="logo-in"><img src="' . e($logo) . '" alt=""><i class="shine"></i></span></span>'
         . '<span class="brand-txt"><span class="brand-name">' . e(company_name()) . '</span>'
         . ($slogan !== '' ? '<small class="brand-tag" aria-label="' . e($slogan) . '">' . $letters . '</small>' : '')
         . '</span></a>';
}

/** Website theme for a page <head>: mode (+ visitor's own choice), fonts, colour tokens. Shared by index.php and login.php. */
function site_theme_head(): string
{
    $T = site_content()['theme'];
    $p = site_color($T['primary'], '#ff6a00');
    $s = site_color($T['secondary'], '#2563eb');
    $font = in_array($T['font'], SITE_FONTS, true) ? $T['font'] : 'Poppins';
    $mode = in_array($T['mode'], ['light', 'dark', 'auto'], true) ? $T['mode'] : 'auto';
    $css = filemtime(APP_ROOT . '/assets/site/site.css');
    return '<meta name="theme-color" content="' . e($p) . '">' . "\n"
        . '<script>(function () { var mode = ' . json_encode($mode) . ', t = mode;'
        . (!empty($T['toggle']) ? ' try { t = localStorage.getItem("vsite.theme") || mode; } catch (e) {}' : '')
        . ' if (t === "auto") t = matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";'
        . ' document.documentElement.setAttribute("data-theme", t);'
        . (empty($T['animations']) ? ' document.documentElement.classList.add("no-anim");' : '') . ' })();</script>' . "\n"
        . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
        . '<link href="https://fonts.googleapis.com/css2?family=' . e(str_replace(' ', '+', $font)) . ':wght@400;500;600;700;800&amp;display=swap" rel="stylesheet">' . "\n"
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">' . "\n"
        . '<link href="' . e(url('assets/site/site.css') . '?v=' . $css) . '" rel="stylesheet">' . "\n"
        . '<style>:root{--p:' . $p . ';--p-rgb:' . site_rgb($p) . ';--s:' . $s . ';--s-rgb:' . site_rgb($s) . ';--radius:' . max(0, min(32, (int) $T['radius'])) . 'px;'
        . '--font:\'' . e($font) . '\',system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif}</style>' . "\n";
}

/**
 * A website picture. Built-in artwork (assets/site/img/*.svg) is drawn INLINE so its theme hooks (--ink, --ink2, --shade)
 * follow light / dark mode; ids inside are made unique per copy. Uploaded photos are a normal lazy <img>.
 */
function site_picture(?string $rel, string $alt = ''): string
{
    $rel = (string) $rel;
    if (!site_image_ok($rel)) return '';
    if (str_starts_with($rel, SITE_ART_DIR . '/') && str_ends_with($rel, '.svg')) {
        static $n = 0, $cache = [];
        $svg = $cache[$rel] ??= (string) file_get_contents(APP_ROOT . '/' . $rel);
        $px = 'a' . (++$n) . '-';
        $svg = preg_replace(['/\bid="([^"]+)"/', '/url\(#([^)]+)\)/'], ['id="' . $px . '$1"', 'url(#' . $px . '$1)'], $svg);
        return preg_replace('/<svg\b[^>]*>/', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 450" preserveAspectRatio="xMidYMid slice" class="art-svg" role="img" aria-label="' . e($alt) . '">', $svg, 1);
    }
    return '<img src="' . e(site_img($rel)) . '" alt="' . e($alt) . '" loading="lazy">';
}
