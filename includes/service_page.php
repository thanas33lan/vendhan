<?php
/** The frame of the customer's service and warranty pages (track-service.php, service-request.php): the shop website's look, menu and footer. */
require_once __DIR__ . '/functions.php';

/** Opens the page or answers "not found": only a shop that takes in phones for service or warranty claims has it. */
function service_page_start(): void
{
    require_once __DIR__ . '/error_page.php';
    $gone = fn() => error_page(404, 'Page not found', 'This page does not exist. Check the address, or go to the home page.', [['Go to the home page', BASE_URL, true]], 'search');
    if (multi_company() && TENANT === '') $gone();
    foreach (['site', 'captcha', 'licence', 'service_jobs'] as $f) require_once __DIR__ . "/$f.php";
    licence_guard();
    lang_start();
    try { $on = service_on(); } catch (Throwable $e) { $on = false; }
    if (!$on) $gone();
    service_kind(defined('SERVICE_PAGE') ? SERVICE_PAGE : 'phone');   // the address says which kind; a shop with one kind shows that one on both
}

function service_page_top(string $title, string $about, string $at, bool $index): void
{
    $T = site_content()['theme']; $phone = trim((string) setting('company_phone', ''));
    $css = APP_ROOT . '/assets/site/service.css'; ?>
<!doctype html>
<html lang="en" data-theme="<?= $T['mode'] === 'dark' ? 'dark' : 'light' ?>"<?= empty($T['animations']) ? ' class="no-anim"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title . ' | ' . company_name()) ?></title>
<meta name="description" content="<?= e($about) ?>">
<?php if (!$index): ?><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><?php endif; ?>
<?= favicon_tags() ?>
<?= site_theme_head() ?>
<link href="<?= e(url('assets/site/service.css') . '?v=' . filemtime($css)) ?>" rel="stylesheet">
<?= lang_head() ?>
</head>
<body class="svc">
<nav class="nav" aria-label="Main"><div class="wrap">
  <?= site_brand_html(url('')) ?>
  <ul class="menu" id="menu">
    <li><a href="<?= url('') ?>">Home</a></li>
    <?php $here = $at === 'request' ? service_request_page() : (count(service_kinds()) > 1 ? 'track-service.php' : service_track_page());
    $S = site_content()['sections']['contact'] ?? []; echo service_support_html(!empty($S['on']) ? url('') . '#contact' : '', $here); ?>
  </ul>
  <div class="nav-actions">
    <?php if (!empty($T['toggle'])): ?><button class="icon-btn" type="button" id="themeBtn" aria-label="Switch light / dark"><i class="bi bi-moon-stars-fill"></i></button><?php endif; ?>
    <?php if ($phone !== ''): ?><a class="btn btn-p btn-sm nav-call" href="tel:+<?= e(site_phone_digits($phone)) ?>"><i class="bi bi-telephone-fill"></i><?= e($phone) ?></a><?php endif; ?>
    <button class="icon-btn burger" type="button" id="burger" aria-label="Menu" aria-controls="menu" aria-expanded="false"><i class="bi bi-list"></i></button>
  </div>
</div></nav>
<main class="svc-main"><div class="wrap">
<?php
}

/** The shop's address and phone, for a question about the service. */
function service_shop_card(): string
{
    $phone = trim((string) setting('company_phone', '')); $addr = trim((string) setting('company_address', '')); $mail = trim((string) setting('company_email', ''));
    $wa = site_phone_digits(trim((string) site_content()['contact']['whatsapp']) ?: $phone);
    return '<aside class="info-card svc-shop"><h2>' . e(company_name()) . '</h2>'
        . ($addr !== '' ? '<div class="info-row"><i class="bi bi-geo-alt"></i><div><small>Address</small><span>' . nl2br(e($addr)) . '</span></div></div>' : '')
        . ($phone !== '' ? '<div class="info-row"><i class="bi bi-telephone"></i><div><small>Phone</small><a href="tel:+' . e(site_phone_digits($phone)) . '">' . e($phone) . '</a></div></div>' : '')
        . ($wa !== '' ? '<div class="info-row"><i class="bi bi-whatsapp"></i><div><small>WhatsApp</small><a href="https://wa.me/' . e($wa) . '" target="_blank" rel="noopener">Send a message</a></div></div>' : '')
        . ($mail !== '' ? '<div class="info-row"><i class="bi bi-envelope"></i><div><small>Email</small><a href="mailto:' . e($mail) . '">' . e($mail) . '</a></div></div>' : '') . '</aside>';
}

function service_page_end(): void
{ ?>
</div></main>
<footer class="foot svc-foot"><div class="wrap"><div class="foot-bottom">
  <span>&copy; <?= date('Y') ?> <?= e(company_name()) ?>. All rights reserved.</span>
  <span class="foot-links"><a href="<?= url('') ?>">Home</a><?= vendor_credit('<span>&copy; ' . date('Y') . ' ' . VENDOR_NAME . '</span>', 'credit') ?></span>
</div></div></footer>
<script src="<?= url('assets/site/site.js') . '?v=' . filemtime(APP_ROOT . '/assets/site/site.js') ?>" defer></script>
</body>
</html>
<?php
}
