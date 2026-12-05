<?php
/**
 * Public one-page website of the shop. No login. Content, theme and pictures are managed in Admin → Website
 * (admin/site/index.php); shop name, logo, phone, email, address and GSTIN come from Settings → Company.
 * The billing software itself is at admin/ (sign in via login.php).
 */
require_once __DIR__ . '/includes/functions.php';
if (multi_company() && TENANT === '') {   // many companies on this copy: the root is the product page (landing.php)
    // the same folder can also be the provider's product page under another address (codewemedia.com/billora/):
    // PRODUCT_PAGE_HOSTS in config/local.php lists those hosts; they get index.html (deployed from the codewemedia repo)
    $pp = defined('PRODUCT_PAGE_HOSTS') ? array_filter(array_map('trim', explode(',', strtolower((string) PRODUCT_PAGE_HOSTS)))) : [];
    if ($pp && in_array(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), $pp, true) && is_file(__DIR__ . '/index.html')) {
        header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/index.html'); exit;
    }
    require __DIR__ . '/landing.php';
    exit;
}
require_once __DIR__ . '/includes/site.php';
require_once __DIR__ . '/includes/shop.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/licence.php';
licence_guard();   // demo time over / licence invalid: "Site under construction"
lang_start();   // Tamil / English (includes/lang.php)

// brand-new install (no database / no login yet): run the setup wizard first
try { $needSetup = (int) scalar("SELECT COUNT(*) FROM users") === 0; } catch (Throwable $e) { $needSetup = true; }
if ($needSetup) redirect('install.php');

$S = site_content();
$T = $S['theme'];
$SHOP = shop_on();   // online shop (shop.php …, migration V050): menu link, cart, "Browse" goes to the shop
$shop     = company_name();
$phone    = trim((string) setting('company_phone', ''));
$email    = trim((string) setting('company_email', ''));
$address  = trim((string) setting('company_address', ''));
$gstin    = trim((string) setting('company_gstin', ''));
$telHref  = $phone !== '' ? 'tel:+' . site_phone_digits($phone) : '';
$waNumber = site_phone_digits(trim((string) $S['contact']['whatsapp']) ?: $phone);
$wa       = fn(string $msg = '') => $waNumber !== '' ? 'https://wa.me/' . $waNumber . ($msg !== '' ? '?text=' . rawurlencode($msg) : '') : '#contact';
$phoneShow = preg_match('/^\+?91?(\d{5})(\d{5})$/', preg_replace('/[^\d+]/', '', $phone), $m) ? '+91 ' . $m[1] . ' ' . $m[2] : $phone;

$mode = in_array($T['mode'], ['light', 'dark', 'auto'], true) ? $T['mode'] : 'auto';
$on  = fn(string $k) => !empty($S['sections'][$k]['on']);
$title = trim((string) $S['seo']['title']) ?: site_default_title();
$x = fn($v) => e(site_text(__((string) $v)));    // translate + escape + live numbers ({parts} …)

// menu: only sections that are switched on and have a heading
$MENU = ['products' => 'Products', 'services' => 'Why us', 'about' => 'About', 'gallery' => 'Gallery', 'testimonials' => 'Reviews', 'contact' => 'Contact'];
$menu = array_filter($MENU, fn($k) => $on($k), ARRAY_FILTER_USE_KEY);
uksort($menu, fn($a, $b) => array_search($a, $S['order'], true) <=> array_search($b, $S['order'], true));

/* ------------------------------------------------------------------ sections */
function sec_hero(array $S, callable $x, callable $wa, string $telHref): void
{
    $h = $S['hero']; $img = site_img($h['image']);
    $gearBig = site_gear_path(280, 280, 196, 172, 24); $gearSmall = site_gear_path(452, 116, 78, 64, 12); $gearTiny = site_gear_path(120, 450, 58, 47, 10);
    ?>
<header class="hero" id="home">
  <span class="blob b1"></span><span class="blob b2"></span>
  <div class="wrap">
    <div>
      <?php if (trim($h['badge']) !== ''): ?><span class="badge rv"><b>NEW</b><?= $x($h['badge']) ?></span><?php endif; ?>
      <h1 class="rv" style="--d:1"><?= $x($h['title']) ?> <span class="grad"><?= $x($h['highlight']) ?></span></h1>
      <p class="lead rv" style="--d:2"><?= $x($h['subtitle']) ?></p>
      <div class="hero-cta rv" style="--d:3">
        <?php if ($telHref && trim($h['btn1']) !== ''): ?><a class="btn btn-p" href="<?= e($telHref) ?>"><i class="bi bi-telephone-fill"></i><?= $x($h['btn1']) ?></a><?php endif; ?>
        <?php if (trim($h['btn2']) !== ''): ?><a class="btn btn-wa" href="<?= e($wa(__(site_wa_hello()))) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i><?= $x($h['btn2']) ?></a><?php endif; ?>
        <a class="btn btn-ghost" href="<?= $GLOBALS['SHOP'] ? url('shop.php') : '#products' ?>"><i class="bi bi-<?= $GLOBALS['SHOP'] ? 'cart3' : 'grid' ?>"></i><?= $GLOBALS['SHOP'] ? (business_type() === 'spares' ? 'Shop parts online' : 'Shop online') : (business_type() === 'spares' ? 'Browse parts' : 'Browse products') ?></a>
      </div>
      <?php if ($chips = site_lines($h['chips'])): ?>
      <div class="chips rv" style="--d:4"><?php foreach ($chips as $c): ?><span><i class="bi bi-check-circle-fill"></i><?= $x($c) ?></span><?php endforeach; ?></div>
      <?php endif; ?>
    </div>
    <div class="hero-art rv" style="--d:2">
      <?php $st = $S['stats']['items'][0] ?? null; if ($st): ?>
      <div class="float-card f1"><i class="bi <?= e($st['icon']) ?>"></i><div><b><?= $x($st['value']) ?></b><small><?= $x($st['label']) ?></small></div></div>
      <?php endif; ?>
      <?php if (business_type() === 'grocery'): ?>
      <div class="float-card f2"><i class="bi bi-patch-check"></i><div><b>Fresh stock</b><small>Packed &amp; loose, best rates</small></div></div>
      <?php elseif (business_type() === 'general'): ?>
      <div class="float-card f2"><i class="bi bi-patch-check"></i><div><b>Genuine</b><small>Trusted brands, fair prices</small></div></div>
      <?php else: ?>
      <div class="float-card f2"><i class="bi bi-shield-check"></i><div><b>Genuine</b><small>OEM quality parts</small></div></div>
      <?php endif; ?>
      <?php if ($img): ?>
        <div class="hero-photo"><img src="<?= e($img) ?>" alt="<?= $x($h['title'] . ' ' . $h['highlight']) ?>" fetchpriority="high"></div>
      <?php elseif (business_type() === 'grocery'): ?>
      <svg viewBox="0 0 560 560" role="img" aria-label="Grocery basket with rice, oil, dal and masala">
        <defs>
          <linearGradient id="gp" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="var(--p)"/><stop offset="1" stop-color="var(--s)"/></linearGradient>
          <radialGradient id="gg"><stop offset="0" stop-color="var(--p)" stop-opacity=".5"/><stop offset="1" stop-color="var(--p)" stop-opacity="0"/></radialGradient>
          <linearGradient id="gb" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#c2853d"/><stop offset="1" stop-color="#7c4a1a"/></linearGradient>
          <linearGradient id="gsh" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#000" stop-opacity=".18"/><stop offset=".5" stop-color="#fff" stop-opacity=".14"/><stop offset="1" stop-color="#000" stop-opacity=".2"/></linearGradient>
          <filter id="gs" x="-30%" y="-30%" width="160%" height="160%"><feDropShadow dx="0" dy="18" stdDeviation="16" flood-color="#000" flood-opacity=".3"/></filter>
        </defs>
        <style>.gfl{animation:gfl 4.5s ease-in-out infinite}.gfl.d2{animation-delay:-1.5s}.gfl.d3{animation-delay:-3s}@keyframes gfl{50%{transform:translateY(-10px)}}
          .no-anim .gfl{animation:none}@media (prefers-reduced-motion:reduce){.gfl{animation:none}}</style>
        <circle cx="280" cy="280" r="250" fill="url(#gg)"/>
        <g class="orbit"><circle cx="280" cy="280" r="262" fill="none" stroke="url(#gp)" stroke-width="1.5" stroke-dasharray="4 14" opacity=".7"/><circle cx="280" cy="18" r="7" fill="var(--p)"/><circle cx="542" cy="280" r="5" fill="var(--s)"/></g>
        <g filter="url(#gs)">
          <!-- rice sack -->
          <g class="gfl"><path d="M150 150 Q205 130 260 150 L270 330 Q205 352 140 330Z" fill="#d6b47a"/><path d="M150 150 Q205 130 260 150 L270 330 Q205 352 140 330Z" fill="url(#gsh)"/>
            <path d="M152 152 Q205 172 258 152 Q205 120 152 152z" fill="#fffbeb"/><rect x="166" y="210" width="80" height="44" rx="8" fill="#fff8e7"/>
            <text x="206" y="240" font-family="Poppins,Arial" font-weight="800" font-size="22" fill="#7c2d12" text-anchor="middle">RICE</text></g>
          <!-- oil bottle -->
          <g class="gfl d2"><rect x="300" y="96" width="30" height="20" rx="5" fill="#b91c1c"/><path d="M302 116h26v18q44 8 44 28v150q0 10-10 10h-94q-10 0-10-10V162q0-20 44-28z" fill="#facc15" opacity=".95"/>
            <path d="M302 116h26v18q44 8 44 28v150q0 10-10 10h-94q-10 0-10-10V162q0-20 44-28z" fill="url(#gsh)"/><rect x="268" y="220" width="94" height="52" rx="8" fill="#b91c1c"/>
            <text x="315" y="254" font-family="Poppins,Arial" font-weight="800" font-size="22" fill="#fff" text-anchor="middle">OIL</text></g>
          <!-- masala packets -->
          <g class="gfl d3"><g transform="rotate(8 420 230)"><path d="M380 160l8-8h64l8 8v150h-80z" fill="#ef4444"/><path d="M380 160l8-8h64l8 8v150h-80z" fill="url(#gsh)"/><rect x="386" y="222" width="68" height="34" rx="6" fill="#7f1d1d"/>
            <text x="420" y="245" font-family="Poppins,Arial" font-weight="800" font-size="13" fill="#fff" text-anchor="middle">MASALA</text><circle cx="420" cy="190" r="14" fill="#fff" opacity=".85"/><circle cx="420" cy="190" r="8" fill="#7f1d1d"/></g></g>
          <!-- basket -->
          <path d="M96 300h368l-34 170q-4 20-24 20H154q-20 0-24-20z" fill="url(#gb)"/>
          <g stroke="#5b3410" stroke-width="5" opacity=".55"><path d="M118 340h324M124 380h312M132 420h296M140 460h280"/><path d="M170 300l12 190M230 300l6 190M290 300v190M350 300l-6 190M410 300l-12 190"/></g>
          <rect x="84" y="286" width="392" height="28" rx="14" fill="#a8662a"/><rect x="84" y="286" width="392" height="28" rx="14" fill="url(#gsh)"/>
          <path d="M120 290 Q280 60 440 290" fill="none" stroke="#a8662a" stroke-width="14" stroke-linecap="round" opacity=".9"/>
          <!-- leaves + grains -->
          <path d="M96 292c-6-34 18-58 50-60-2 32-22 56-50 60z" fill="#22c55e"/><path d="M470 292c6-34-18-58-50-60 2 32 22 56 50 60z" fill="#16a34a"/>
          <g fill="#fde68a"><ellipse cx="200" cy="505" rx="6" ry="3.5"/><ellipse cx="226" cy="512" rx="6" ry="3.5" transform="rotate(30 226 512)"/><ellipse cx="350" cy="508" rx="6" ry="3.5" transform="rotate(-20 350 508)"/><ellipse cx="372" cy="514" rx="6" ry="3.5"/></g>
        </g>
      </svg>
      <?php else: ?>
      <svg viewBox="0 0 560 560" role="img" aria-label="Engine gears and piston illustration">
        <defs>
          <linearGradient id="hm" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#f4f7fb"/><stop offset=".5" stop-color="#a3aebf"/><stop offset="1" stop-color="#4a5468"/></linearGradient>
          <linearGradient id="hp" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="var(--p)"/><stop offset="1" stop-color="var(--s)"/></linearGradient>
          <linearGradient id="hd" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--art-g1)"/><stop offset="1" stop-color="var(--art-g2)"/></linearGradient>
          <radialGradient id="hg"><stop offset="0" stop-color="var(--p)" stop-opacity=".55"/><stop offset="1" stop-color="var(--p)" stop-opacity="0"/></radialGradient>
          <filter id="hs" x="-30%" y="-30%" width="160%" height="160%"><feDropShadow dx="0" dy="18" stdDeviation="16" flood-color="#000" flood-opacity=".35"/></filter>
        </defs>
        <circle cx="280" cy="280" r="250" fill="url(#hg)"/>
        <g class="orbit"><circle cx="280" cy="280" r="262" fill="none" stroke="url(#hp)" stroke-width="1.5" stroke-dasharray="4 14" opacity=".7"/><circle cx="280" cy="18" r="7" fill="var(--p)"/><circle cx="542" cy="280" r="5" fill="var(--s)"/></g>
        <g filter="url(#hs)">
          <path class="spin" d="<?= $gearBig ?>" fill="url(#hd)"/>
          <circle cx="280" cy="280" r="150" fill="none" stroke="url(#hp)" stroke-width="3" opacity=".8"/>
          <circle cx="280" cy="280" r="138" fill="var(--art-core)"/>
          <path class="spin rev" d="<?= $gearSmall ?>" fill="url(#hp)"/><circle cx="452" cy="116" r="30" fill="var(--art-core)"/><circle cx="452" cy="116" r="13" fill="url(#hm)"/>
          <path class="spin fast" d="<?= $gearTiny ?>" fill="url(#hm)"/><circle cx="120" cy="450" r="22" fill="var(--art-core)"/>
          <!-- cylinder + piston -->
          <rect x="214" y="150" width="132" height="230" rx="14" fill="var(--art-cyl)" stroke="url(#hm)" stroke-width="5"/>
          <g class="piston">
            <rect x="226" y="176" width="108" height="92" rx="12" fill="url(#hm)"/>
            <rect x="226" y="192" width="108" height="5" fill="var(--art-ink)"/><rect x="226" y="204" width="108" height="5" fill="var(--art-ink)"/><rect x="226" y="216" width="108" height="5" fill="var(--p)"/>
            <circle cx="280" cy="242" r="13" fill="var(--art-ink)"/><circle cx="280" cy="242" r="6" fill="url(#hm)"/>
            <path d="M270 246 L290 246 L300 352 L260 352Z" fill="url(#hm)" opacity=".92"/>
            <circle cx="280" cy="356" r="22" fill="url(#hm)"/><circle cx="280" cy="356" r="10" fill="var(--art-ink)"/>
          </g>
          <!-- spark plug + spark -->
          <rect x="270" y="112" width="20" height="42" rx="5" fill="#eef1f6"/><rect x="264" y="140" width="32" height="14" rx="3" fill="url(#hm)"/><rect x="276" y="98" width="8" height="16" rx="3" fill="url(#hm)"/>
          <g class="spark"><path d="M280 160 l-10 14 h8 l-6 14 l16 -18 h-8 l6 -10z" fill="#ffd166"/><circle cx="280" cy="176" r="22" fill="#ffd166" opacity=".25"/></g>
        </g>
      </svg>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php
}

function sec_stats(array $S, callable $x): void
{
    $items = array_filter($S['stats']['items'], fn($i) => trim((string) ($i['value'] ?? '')) !== '');
    if (!$items) return; ?>
<section class="stats"><div class="wrap"><div class="stats-grid">
  <?php foreach (array_values($items) as $n => $i): ?>
  <div class="stat rv" style="--d:<?= $n ?>"><i class="bi <?= e($i['icon'] ?: 'bi-star') ?>"></i><div><b data-count><?= $x($i['value']) ?></b><span><?= $x($i['label']) ?></span></div></div>
  <?php endforeach; ?>
</div></div></section>
<?php
}

function sec_head(array $sec, callable $x): void
{ ?>
  <div class="sec-head">
    <?php if (trim((string) ($sec['kicker'] ?? '')) !== ''): ?><span class="kicker rv"><?= $x($sec['kicker']) ?></span><?php endif; ?>
    <h2 class="rv" style="--d:1"><?= $x($sec['title'] ?? '') ?></h2>
    <?php if (trim((string) ($sec['subtitle'] ?? '')) !== ''): ?><p class="rv" style="--d:2"><?= $x($sec['subtitle']) ?></p><?php endif; ?>
  </div>
<?php
}

function sec_products(array $S, callable $x, callable $wa): void
{
    $P = $S['products']; ?>
<section class="sec" id="products"><div class="wrap">
  <?php sec_head($P, $x); ?>
  <div class="products">
    <?php foreach ($P['items'] as $n => $it): ?>
    <article class="product rv" style="--d:<?= $n % 4 ?>">
      <div class="ph">
        <?= site_picture($it['image'] ?? '', site_text($it['title'])) ?>
        <?php if (trim((string) ($it['tag'] ?? '')) !== ''): ?><span class="tag"><?= $x($it['tag']) ?></span><?php endif; ?>
      </div>
      <div class="body">
        <h3><?= $x($it['title']) ?></h3>
        <p><?= $x($it['text']) ?></p>
        <a class="ask" href="<?= e($wa('Hi, I need ' . site_text($it['title']) . '. Is it available?')) ?>" target="_blank" rel="noopener">Ask price <i class="bi bi-arrow-right"></i></a>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php if ($GLOBALS['SHOP']): ?><p class="rv" style="text-align:center;margin-top:34px"><a class="btn btn-p" href="<?= url('shop.php') ?>"><i class="bi bi-cart3"></i>See all products &amp; order online</a></p><?php endif; ?>
</div></section>
<?php
}

function sec_services(array $S, callable $x): void
{
    $F = $S['services']; ?>
<section class="sec alt" id="services"><div class="wrap">
  <?php sec_head($F, $x); ?>
  <div class="features">
    <?php foreach ($F['items'] as $n => $it): ?>
    <div class="feature rv" style="--d:<?= $n % 3 ?>">
      <span class="no"><?= sprintf('%02d', $n + 1) ?></span>
      <div class="ic"><i class="bi <?= e($it['icon'] ?: 'bi-star') ?>"></i></div>
      <h3><?= $x($it['title']) ?></h3>
      <p><?= $x($it['text']) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</div></section>
<?php
}

function sec_brands(array $S, callable $x): void
{
    $B = $S['brands']; $list = site_lines($B['list']);
    if (!$list) return;
    $half = (int) ceil(count($list) / 2);
    $rows = count($list) > 7 ? [array_slice($list, 0, $half), array_slice($list, $half)] : [$list]; ?>
<section class="sec" id="brands"><div class="wrap">
  <?php sec_head($B, $x); ?>
</div>
  <?php foreach ($rows as $row): $row = array_merge($row, $row, $row, $row); ?>
  <div class="marquee" aria-label="Brands"><div class="marquee-track">
    <?php foreach (array_merge($row, $row) as $b): ?><span class="brand-pill"><?= $x($b) ?></span><?php endforeach; ?>
  </div></div>
  <?php endforeach; ?>
</section>
<?php
}

function sec_about(array $S, callable $x): void
{
    $A = $S['about']; $pic = site_picture($A['image'], site_text($A['title'])); ?>
<section class="sec about alt" id="about"><div class="wrap">
  <div class="about-pic rv">
    <?php if ($pic): ?><div class="art"><?= $pic ?></div><?php endif; ?>
    <?php if (trim((string) $A['badge_value']) !== ''): ?><div class="about-badge"><b data-count><?= $x($A['badge_value']) ?></b><span><?= $x($A['badge_label']) ?></span></div><?php endif; ?>
  </div>
  <div class="txt">
    <span class="kicker rv"><?= $x($A['kicker']) ?></span>
    <h2 class="rv" style="--d:1"><?= $x($A['title']) ?></h2>
    <?php foreach (preg_split('/\R\s*\R/', trim((string) $A['text'])) as $para): if (trim($para) === '') continue; ?>
      <p class="rv" style="--d:2"><?= nl2br($x(trim($para))) ?></p>
    <?php endforeach; ?>
    <?php if ($pts = site_lines($A['points'])): ?>
    <ul class="ticks"><?php foreach ($pts as $n => $pt): ?><li class="rv" style="--d:<?= $n + 2 ?>"><i class="bi bi-check-lg"></i><?= $x($pt) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <a class="btn btn-p rv" href="#contact"><i class="bi bi-geo-alt-fill"></i>Visit the shop</a>
  </div>
</div></section>
<?php
}

function sec_gallery(array $S, callable $x): void
{
    $G = $S['gallery']; ?>
<section class="sec" id="gallery"><div class="wrap">
  <?php sec_head($G, $x); ?>
  <div class="gallery">
    <?php foreach ($G['items'] as $n => $it): if (!($img = site_img($it['image'] ?? ''))) continue; ?>
    <figure class="rv" style="--d:<?= $n % 4 ?>" data-full="<?= e($img) ?>" tabindex="0">
      <?= site_picture($it['image'], site_text($it['caption'] ?? '')) ?>
      <?php if (trim((string) ($it['caption'] ?? '')) !== ''): ?><figcaption><?= $x($it['caption']) ?></figcaption><?php endif; ?>
    </figure>
    <?php endforeach; ?>
  </div>
</div></section>
<?php
}

function sec_testimonials(array $S, callable $x): void
{
    $R = $S['testimonials']; ?>
<section class="sec alt" id="testimonials"><div class="wrap">
  <?php sec_head($R, $x); ?>
  <div class="reviews">
    <?php foreach ($R['items'] as $n => $it): $r = max(1, min(5, (int) ($it['rating'] ?? 5))); ?>
    <figure class="review rv" style="--d:<?= $n % 3 ?>; margin:0">
      <span class="q"><i class="bi bi-quote"></i></span>
      <div class="stars" aria-label="<?= $r ?> out of 5"><?= str_repeat('★', $r) . str_repeat('☆', 5 - $r) ?></div>
      <p><?= $x($it['text']) ?></p>
      <figcaption class="who"><span class="av"><?= e(mb_strtoupper(mb_substr(trim((string) $it['name']), 0, 1))) ?></span><div><b><?= $x($it['name']) ?></b><small><?= $x($it['place']) ?></small></div></figcaption>
    </figure>
    <?php endforeach; ?>
  </div>
</div></section>
<?php
}

function sec_cta(array $S, callable $x, callable $wa): void
{
    $C = $S['cta']; ?>
<section class="sec" id="cta" style="padding-bottom:0"><div class="wrap">
  <div class="cta-band rv">
    <svg class="gear-bg" viewBox="0 0 300 300" aria-hidden="true"><path class="spin" d="<?= site_gear_path(150, 150, 140, 118, 16) ?>" fill="#fff"/></svg>
    <div><h2><?= $x($C['title']) ?></h2><p><?= $x($C['text']) ?></p></div>
    <a class="btn btn-light" href="<?= e($wa(__(site_wa_hello()))) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i><?= $x($C['button']) ?></a>
  </div>
</div></section>
<?php
}

function sec_contact(array $S, callable $x, array $c): void
{
    $K = $S['contact'];
    $mapQ = trim((string) $K['map_query']) ?: preg_replace('/\s+/', ' ', $c['address']); ?>
<section class="sec" id="contact"><div class="wrap">
  <?php sec_head($K, $x); ?>
  <div class="contact-grid">
    <div class="info-card rv">
      <?php if ($c['address'] !== ''): ?><div class="info-row"><i class="bi bi-geo-alt-fill"></i><div><small>Address</small><?= nl2br(e($c['address'])) ?></div></div><?php endif; ?>
      <?php if ($c['phone'] !== ''): ?><div class="info-row"><i class="bi bi-telephone-fill"></i><div><small>Phone</small><a href="<?= e($c['tel']) ?>"><?= e($c['phoneShow']) ?></a></div></div><?php endif; ?>
      <?php if ($c['email'] !== ''): ?><div class="info-row"><i class="bi bi-envelope-fill"></i><div><small>Email</small><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></div></div><?php endif; ?>
      <?php if ($hours = site_lines($K['hours'])): ?><div class="info-row"><i class="bi bi-clock-fill"></i><div><small>Opening hours</small><?= implode('<br>', array_map($x, $hours)) ?></div></div><?php endif; ?>
      <?php if (!empty($K['show_gstin']) && $c['gstin'] !== ''): ?><div class="info-row"><i class="bi bi-receipt"></i><div><small>GSTIN</small><?= e($c['gstin']) ?></div></div><?php endif; ?>
      <?php if (!empty($K['map']) && $mapQ !== ''): ?>
      <div class="map"><iframe src="https://www.google.com/maps?q=<?= e(rawurlencode($mapQ)) ?>&amp;output=embed" loading="lazy" referrerpolicy="no-referrer-when-downgrade" title="Map to the shop"></iframe></div>
      <?php endif; ?>
    </div>
    <?php if (!empty($K['form'])): ?>
    <form class="form-card rv" style="--d:1" id="enquiry" data-wa="<?= e($c['wa']) ?>">
      <h3>Send an enquiry</h3>
      <p><?= ['grocery' => 'Send your grocery list — we will reply on WhatsApp with the total and delivery time.', 'spares' => 'Tell us the part and your vehicle — we will reply on WhatsApp with price and availability.', 'general' => 'Tell us what you need — we will reply on WhatsApp with price and availability.'][business_type()] ?></p>
      <div class="field-row">
        <div class="field"><label for="eqName">Your name</label><input id="eqName" name="name" required autocomplete="name" placeholder="Name"></div>
        <div class="field"><label for="eqPhone">Phone</label><input id="eqPhone" name="phone" type="tel" autocomplete="tel" placeholder="Mobile number"></div>
      </div>
      <?php [$vLbl, $vPh] = business_type() === 'spares' ? ['Vehicle', 'e.g. TVS XL100 2019 / Mahindra Bolero'] : ['Shop / area', business_type() === 'grocery' ? 'e.g. Selvam Stores, Surandai' : 'e.g. Main Road, Surandai']; ?>
      <div class="field"><label for="eqVehicle"><?= $vLbl ?></label><input id="eqVehicle" name="vehicle" data-label="<?= $vLbl ?>" placeholder="<?= $vPh ?>"></div>
      <?php [$pLbl, $pData, $pPh] = ['grocery' => ['Your list', 'List', 'e.g. Ponni rice 25 KG ×1, Toor dal 1 KG ×2, Sunflower oil 1 LTR ×3'], 'spares' => ['Part you need', 'Part', 'Part name, part number, or what is the problem'],
                                       'general' => ['What you need', 'Need', 'Product name, quantity, or your question']][business_type()]; ?>
      <div class="field"><label for="eqPart"><?= $pLbl ?></label><textarea id="eqPart" name="part" rows="3" required data-label="<?= $pData ?>" placeholder="<?= $pPh ?>"></textarea></div>
      <?= captcha_html('', 'field') ?>
      <button class="btn btn-wa" type="submit"><i class="bi bi-whatsapp"></i>Send on WhatsApp</button>
    </form>
    <?php endif; ?>
  </div>
</div></section>
<?php
}
?>
<!doctype html>
<html lang="en" data-theme="<?= $mode === 'dark' ? 'dark' : 'light' ?>"<?= empty($T['animations']) ? ' class="no-anim"' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e(site_text($S['seo']['description'])) ?>">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e(site_text($S['seo']['description'])) ?>">
<meta property="og:type" content="website">
<?php if ($ogImg = company_logo_url()): ?><meta property="og:image" content="<?= e($ogImg) ?>"><?php endif; ?>
<?= favicon_tags() ?>
<?= site_theme_head() ?>
<?= lang_head() ?>
<script type="application/ld+json"><?= json_encode(array_filter([
    '@context' => 'https://schema.org', '@type' => 'AutoPartsStore', 'name' => $shop, 'description' => site_text($S['seo']['description']),
    'telephone' => $phone ?: null, 'email' => $email ?: null, 'address' => $address ?: null, 'image' => company_logo_url() ?: null,
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
</head>
<body>
<div class="progress" aria-hidden="true"></div>

<nav class="nav" aria-label="Main">
  <div class="wrap">
    <?= site_brand_html('#home') ?>
    <ul class="menu" id="menu">
      <?php foreach ($menu as $k => $label): ?><li><a href="#<?= $k ?>"><?= $label ?></a></li><?php endforeach; ?>
      <?php if ($SHOP): ?><li><a href="<?= url('shop.php') ?>">Shop</a></li><?php endif; ?>
    </ul>
    <div class="nav-actions">
      <?= lang_switch_html('site-lang') ?>
      <?php if (!empty($T['toggle'])): ?><button class="icon-btn" type="button" id="themeBtn" aria-label="Switch light / dark"><i class="bi bi-moon-stars-fill"></i></button><?php endif; ?>
      <?php if ($SHOP): ?><a class="icon-btn" href="<?= url('cart.php') ?>" aria-label="Cart"><i class="bi bi-cart3"></i></a><?php endif; ?>
      <?php if ($telHref): ?><a class="btn btn-p btn-sm nav-call" href="<?= e($telHref) ?>"><i class="bi bi-telephone-fill"></i><?= e($phoneShow) ?></a><?php endif; ?>
      <button class="icon-btn burger" type="button" id="burger" aria-label="Menu" aria-controls="menu" aria-expanded="false"><i class="bi bi-list"></i></button>
    </div>
  </div>
</nav>

<?php
$contactInfo = ['address' => $address, 'phone' => $phone, 'phoneShow' => $phoneShow, 'tel' => $telHref, 'email' => $email, 'gstin' => $gstin, 'wa' => $waNumber];
foreach ($S['order'] as $k) {
    if (!$on($k)) continue;
    match ($k) {
        'hero' => sec_hero($S, $x, $wa, $telHref),
        'stats' => sec_stats($S, $x),
        'products' => sec_products($S, $x, $wa),
        'services' => sec_services($S, $x),
        'brands' => sec_brands($S, $x),
        'about' => sec_about($S, $x),
        'gallery' => sec_gallery($S, $x),
        'testimonials' => sec_testimonials($S, $x),
        'cta' => sec_cta($S, $x, $wa),
        'contact' => sec_contact($S, $x, $contactInfo),
        default => null,
    };
}
?>

<footer class="foot">
  <svg class="foot-gear" viewBox="0 0 300 300" aria-hidden="true"><path class="spin" d="<?= site_gear_path(150, 150, 140, 118, 16) ?>"/></svg>
  <div class="wrap">
    <div class="foot-grid">
      <div>
        <?= site_brand_html('#home') ?>
        <p><?= $x($S['footer']['about']) ?></p>
      </div>
      <div>
        <h4>Quick links</h4>
        <ul><?php foreach ($menu as $k => $label): ?><li><a href="#<?= $k ?>"><?= $label ?></a></li><?php endforeach; ?>
          <?php if ($SHOP): ?><li><a href="<?= url('shop.php') ?>">Online shop</a></li><?php endif; ?></ul>
      </div>
      <div>
        <h4>Get in touch</h4>
        <ul>
          <?php if ($phone): ?><li><a href="<?= e($telHref) ?>"><i class="bi bi-telephone me-1"></i> <?= e($phoneShow) ?></a></li><?php endif; ?>
          <?php if ($waNumber): ?><li><a href="<?= e($wa()) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp</a></li><?php endif; ?>
          <?php if ($email): ?><li><a href="mailto:<?= e($email) ?>"><i class="bi bi-envelope"></i> <?= e($email) ?></a></li><?php endif; ?>
          <?php if ($address): ?><li><i class="bi bi-geo-alt"></i> <?= e($address) ?></li><?php endif; ?>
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
  <?php if ($waNumber): ?><a href="<?= e($wa(__(site_wa_hello()))) ?>" target="_blank" rel="noopener" aria-label="Chat on WhatsApp"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
</div>
<div class="lightbox" role="dialog" aria-modal="true" aria-label="Picture"><button class="icon-btn" type="button" aria-label="Close"><i class="bi bi-x-lg"></i></button><div><img alt=""><p></p></div></div>

<script src="<?= url('assets/site/site.js') . '?v=' . filemtime(__DIR__ . '/assets/site/site.js') ?>" defer></script>
</body>
</html>
