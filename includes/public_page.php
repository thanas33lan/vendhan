<?php
/**
 * Shared parts of Billora's public pages in the codewemedia.com style (assets/css/landing.css): head, header, footer.
 *   product_page.php  codewemedia.com/billora       — what Billora does (features, editions, reviews, questions)
 *   landing.php       billora.codewemedia.com       — getting in (flow chart, sign-up steps, app, help)
 *   register.php, signin.php                        — the forms themselves
 * Both addresses are the same folder on the server; index.php picks the page by the host name.
 */
require_once __DIR__ . '/seo.php';

/** The address of the product page, and of the copy where shops sign up and sign in. */
const PRODUCT_PAGE_URL = 'https://codewemedia.com/billora/';
function app_site_url(string $path = ''): string { return rtrim((string) LOGIN_DIRECTORY_URL, '/') . '/' . clean_path(ltrim($path, '/')); }

/** Is this request for the product page's address? (PRODUCT_PAGE_HOSTS in config/local.php changes the hosts.) */
function product_page_host(): bool
{
    $hosts = defined('PRODUCT_PAGE_HOSTS') ? (string) PRODUCT_PAGE_HOSTS : 'codewemedia.com,www.codewemedia.com';
    return in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), array_filter(array_map('trim', explode(',', strtolower($hosts)))), true);
}

function support_whatsapp(string $text): string { return 'https://wa.me/919943734726?text=' . rawurlencode($text); }

/** Icon / arrow used in buttons. */
function pub_ic(string $n): string { return '<i class="bi bi-' . $n . '" aria-hidden="true"></i>'; }

/** The show / hide button inside <span class="pw"> beside a password box. */
const PUB_EYE = '<button type="button" aria-label="Show password" onclick="var i=this.previousElementSibling,s=i.type===\'password\';i.type=s?\'text\':\'password\';this.setAttribute(\'aria-label\',s?\'Hide password\':\'Show password\');this.firstChild.className=s?\'bi bi-eye-slash\':\'bi bi-eye\'"><i class="bi bi-eye" aria-hidden="true"></i></button>';

/** A real screen of the sample shop. */
function pub_img(string $n): string
{
    $f = 'assets/img/landing/' . $n . '.webp';
    return url($f) . '?v=' . @filemtime(APP_ROOT . '/' . $f);
}

/** <head> up to <body>. $seo: see seo_head(); $extra: more head tags. */
function pub_head(string $title, array $seo, string $bodyClass = '', string $extra = ''): string
{
    $css = fn(string $f) => '<link href="' . url('assets/css/' . $f) . '?v=' . @filemtime(APP_ROOT . '/assets/css/' . $f) . '" rel="stylesheet">';
    return '<!doctype html>' . "\n" . '<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<title>' . e($title) . "</title>\n" . seo_head(['title' => $title, 'icons' => true] + $seo) . $extra
        . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"
        . '<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">' . "\n"
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">' . "\n"
        . $css('landing.css') . "\n</head><body" . ($bodyClass !== '' ? ' class="' . e($bodyClass) . '"' : '') . '>'
        . '<a class="skip" href="#main">Skip to content</a>' . "\n";
}

/** <head> tag that lets browsers install the site (icon on the home screen / in the apps menu); opens the sign-in page. */
function pub_manifest(): string { return '<link rel="manifest" href="' . url('assets/app-manifest.json') . '?v=1">' . "\n"; }

/** "Add bookmark" and "Add to home screen" (assets/js/save_site.js); the page's head needs pub_manifest(). */
function pub_save_buttons(): string
{
    $js = 'assets/js/save_site.js';
    return '<div class="savesite" data-save hidden><button class="btn line small" type="button" data-mark>' . pub_ic('bookmark-star') . ' Add bookmark</button>'
        . '<button class="btn line small" type="button" data-home>' . pub_ic('window-plus') . ' <span>Add to home screen</span></button>'
        . '<dialog class="savedlg" aria-labelledby="saveT"><h2 id="saveT"></h2><ol></ol><p data-note></p><form method="dialog"><button class="btn small">OK</button></form></dialog></div>'
        . '<script src="' . url($js) . '?v=' . @filemtime(APP_ROOT . '/' . $js) . '" defer></script>';
}

/** Sticky header. $links: [href => label]; $actions: the buttons on the right (HTML). */
function pub_header(array $links, string $actions, string $home = ''): string
{
    $l = '';
    foreach ($links as $h => $t) $l .= '<a href="' . e($h) . '">' . e($t) . '</a>';
    return '<header class="top"><div class="wrap topin"><a class="logo" href="' . e($home !== '' ? $home : url('')) . '"><img src="' . url('assets/img/billora-mark.webp') . '?v=1" alt="" width="44" height="43"><span><b>Billora</b><small>by CodeWeMedia</small></span></a>'
        . '<nav class="links" id="links" aria-label="Page">' . $l . '</nav><div class="acts">' . $actions
        . ($links ? '<button class="menu" type="button" aria-label="Menu" aria-controls="links" aria-expanded="false">' . pub_ic('list') . '</button>' : '') . '</div></div></header>'
        . ($links ? "<script>(() => { const m = document.querySelector('.menu'), set = o => { document.body.classList.toggle('open', o); m.setAttribute('aria-expanded', o); };
m.onclick = () => set(!document.body.classList.contains('open')); document.querySelectorAll('#links a').forEach(a => a.addEventListener('click', () => set(false))); })();</script>" : '');
}

function pub_footer(array $links): string
{
    $l = '';
    foreach ($links as $h => $t) $l .= '<a href="' . e($h) . '"' . (str_starts_with($h, 'https://wa.me') ? ' target="_blank" rel="noopener"' : '') . '>' . e($t) . '</a>';
    return '<footer class="foot"><div class="wrap footin"><p><b>Billora</b> is made by <a href="https://codewemedia.com/">CodeWeMedia</a></p><nav aria-label="Footer">' . $l . '</nav></div></footer>';
}
