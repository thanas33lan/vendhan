<?php
/**
 * Multi-company copy (billora.codewemedia.com): the one-page product website shown at the root, before a company is
 * chosen. Explains the website and the Android app in detail, then Sign in (signin.php) / Start free trial (register.php).
 * Included from index.php; works on its own too.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/licence.php';
require_once __DIR__ . '/includes/ai.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/site_questions.php';   // visitors' questions: asked here, answered on the licence server
if (!multi_company()) { header('Location: ' . BASE_URL, true, 302); exit; }

$days   = trial_days();
$apk    = app_apk_url() ?? 'https://codewemedia.com/downloads/billora';
$wa     = 'https://wa.me/919943734726?text=' . rawurlencode('Hello CodeWeMedia, I have a question about Billora.');
$host   = preg_replace('#^https?://#', '', rtrim((isset($_SERVER['HTTP_HOST']) ? 'https://' . $_SERVER['HTTP_HOST'] : '') . BASE_URL, '/'));
$signin = url('signin.php');
$signup = url('register.php');
$css    = url('assets/css/landing.css') . '?v=' . @filemtime(APP_ROOT . '/assets/css/landing.css');
$logo   = url('assets/img/logo-default.png');
$logoS  = url('assets/img/billora-mark.webp') . '?v=1';   // header: transparent
$img    = fn(string $n) => url('assets/img/landing/' . $n . '.webp') . '?v=' . @filemtime(APP_ROOT . '/assets/img/landing/' . $n . '.webp');   // real screens, sample shop
$ic     = fn(string $n) => '<i class="bi bi-' . $n . '"></i>';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
$origin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$self   = $origin . BASE_URL;
$ogImg  = $origin . url('assets/img/og-billora.jpg');
$faqs   = [
    ['Do I need to install anything on my computer?', 'No. The website works in any browser — Chrome, Edge, Safari. The Android app is a free download.'],
    ['Can I use it on the phone and the computer at the same time?', 'Yes. Both sign in to the same company, so a bill made on the phone is on the website straight away.'],
    ['Is my data safe? Can other shops see it?', 'Every company is kept separate and only your own users can sign in to it. Everything is backed up every night.'],
    ['What happens after the ' . $days . '-day trial?', 'The website and the app ask for a licence key. Enter it and carry on — nothing you made during the trial is lost.'],
    ['Can I add my staff?', 'Yes. Add users under Settings → Users and choose what each one may see and change, separately for the website and the app.'],
    ['Does it work in Tamil?', 'Yes. The screens, bills, receipts, statements and due reminders work in English and தமிழ். More languages can be switched on in Settings → Languages.'],
    ['Can I find a battery by its serial number?', 'Yes. Scan the QR or type the number in Stock. Billora shows the product and whether that unit is in stock or sold, once its number was entered on a purchase or a bill.'],
    ['I forgot my company address.', 'Use Sign in and enter your email — we send you the sign-in links of your company.'],
];
$asked = [];
try { $asked = site_questions_public(db()); } catch (Throwable $e) { /* the page works without them */ }
$ld = ['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'Organization', '@id' => 'https://codewemedia.com/#org', 'name' => 'CodeWeMedia', 'url' => 'https://codewemedia.com/',
     'logo' => $origin . $logo],
    ['@type' => 'SoftwareApplication', 'name' => 'Billora', 'url' => $self, 'image' => $ogImg,
     'applicationCategory' => 'BusinessApplication', 'applicationSubCategory' => 'GST billing and invoicing',
     'operatingSystem' => 'Web browser, Android', 'downloadUrl' => $apk, 'inLanguage' => ['en', 'ta'],
     'description' => 'GST billing and invoicing software for Indian shops: GST and cash bills, stock, customers, suppliers, payments, GST reports, on the web and the Android app.',
     'featureList' => ['GST invoices with CGST, SGST and IGST', 'Stock and low-stock alerts', 'Customer and supplier ledgers', 'Payments and dues', 'GSTR-1, GSTR-3B and HSN summary', 'Bills on WhatsApp', 'Supplier order sheets from low stock', 'Serial number and QR search', 'Route collection with live map', 'Roles with separate website and app rights', 'AI reading of supplier bills', 'Voice assistant in Tamil and English', 'Android app'],
     'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'INR', 'description' => 'Free ' . $days . '-day trial'],
     'publisher' => ['@id' => 'https://codewemedia.com/#org']],
    ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]],
        array_merge($faqs, array_map(fn($q) => [$q['question'], $q['answer']], $asked)))],
]];
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Billora — GST Billing &amp; Invoicing Software for Shops | Web + Android App</title>
<meta name="description" content="Billora is GST billing and invoicing software for Indian retailers and wholesalers. Create GST invoices, manage stock, customers, suppliers, payments and GST reports (GSTR-1, GSTR-3B) on the web and the Android app. Free <?= $days ?>-day trial.">
<meta name="keywords" content="GST billing software, GST invoice app, billing software for shops, invoice software India, inventory management software, stock management app, retail billing software, wholesale billing software, GSTR-1 report, GSTR-3B, Android billing app, WhatsApp invoice, cloud billing software, small business billing software, wholesale and retail billing, Billora, CodeWeMedia">
<meta name="author" content="CodeWeMedia">
<meta name="robots" content="index, follow, max-image-preview:large">
<meta name="application-name" content="Billora">
<meta name="theme-color" content="#1c3bb8">
<meta name="format-detection" content="telephone=no">
<link rel="canonical" href="<?= e($self) ?>">
<!-- Open Graph / WhatsApp / Facebook / LinkedIn -->
<meta property="og:type" content="website">
<meta property="og:site_name" content="Billora by CodeWeMedia">
<meta property="og:locale" content="en_IN">
<meta property="og:url" content="<?= e($self) ?>">
<meta property="og:title" content="Billora — GST Billing &amp; Invoicing Software for Shops">
<meta property="og:description" content="GST invoices, stock, customer dues, payments and GST reports — on the web and the Android app. Start your free <?= $days ?>-day trial.">
<meta property="og:image" content="<?= e($ogImg) ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="Billora — GST billing app for shops">
<!-- Twitter / X -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Billora — GST Billing &amp; Invoicing Software for Shops">
<meta name="twitter:description" content="GST invoices, stock, dues, payments and GST reports on the web and Android. Free <?= $days ?>-day trial.">
<meta name="twitter:image" content="<?= e($ogImg) ?>">
<!-- icons -->
<link rel="icon" type="image/png" sizes="32x32" href="<?= url('assets/img/favicon-32.png') ?>">
<link rel="icon" type="image/png" sizes="192x192" href="<?= url('assets/img/favicon-192.png') ?>">
<link rel="apple-touch-icon" href="<?= url('assets/img/apple-touch-icon.png') ?>">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anek+Latin:wdth,wght@75..125,400..800&family=Anek+Tamil:wght@400..700&family=Kalam:wght@400;700&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= $css ?>" rel="stylesheet">
</head><body>

<header class="nav" id="top">
  <div class="wrap navin">
    <a class="logo" href="#top"><img src="<?= $logoS ?>" alt="" width="44" height="43"><b>Billora</b></a>
    <nav class="links" id="links" aria-label="Page">
      <a href="#new">What's new</a><a href="#ai">AI</a><a href="#features">All features</a><a href="#app">Mobile app</a><a href="#how">Get started</a><a href="#editions">Editions</a><a href="#faq">FAQ</a><a class="inphone" href="<?= $signin ?>">Sign in</a>
    </nav>
    <div class="navbtn">
      <a class="btn line" href="<?= $signin ?>">Sign in</a>
      <a class="btn" href="<?= $signup ?>">Sign up free</a>
      <button class="menu" type="button" aria-label="Menu" aria-controls="links" aria-expanded="false" onclick="this.setAttribute('aria-expanded', document.body.classList.toggle('open'))"><?= $ic('list') ?></button>
    </div>
  </div>
</header>

<main>
<!-- ================================================================ hero -->
<section class="hero">
  <div class="wrap heroin">
    <div class="herotxt">
      <h1>The bill book that bills, collects and reorders.</h1>
      <p class="lead">Billora is GST billing for Indian shops. Make the bill, send it on WhatsApp, see who owes you and what is running out — on the counter computer and on your phone, always the same data.</p>
      <div class="cta">
        <a class="btn big sun" href="<?= $signup ?>">Start free for <?= $days ?> days</a>
        <a class="btn big line" href="<?= $apk ?>"><?= $ic('android2') ?> Get the Android app</a>
      </div>
      <p class="fine">No card needed. Works in English and <span lang="ta">தமிழ்</span>.</p>
    </div>
    <div class="heroart">
      <div class="screen"><img src="<?= $img('web-dashboard') ?>" width="1280" height="817" alt="Billora on the computer: the dashboard with sales, collections, dues and low stock"></div>
      <div class="phone"><img src="<?= $img('app-home') ?>" width="560" height="1148" alt="Billora on the phone: today's reminders, GST bill and cash bill buttons, this month's sales"></div>
    </div>
  </div>
</section>

<!-- ================================================================ what's new: the yellow copy -->
<section class="copy yellow" id="new">
  <div class="wrap">
    <div class="head"><h2>New in Billora</h2>
      <p>Four big additions from December 2026, and everything else we added on the way. All of it is in the app and on the website today.</p></div>
    <div class="news">
      <?php foreach ([
        ['app-scan', 'Scan a battery, see its product', 'Point the phone at the QR or serial number. Billora shows the product, when you bought that unit and from whom — or the bill it was sold on. Handy at the counter and for warranty.', 'Stock and billing, app and website'],
        ['app-order', 'Order sheets for suppliers', 'Low and sold-out products, sorted by supplier, with a suggested quantity from your last 30 days of sales. Tick, change the numbers, send one PDF.', 'Professional and up'],
        ['app-route', 'Route collection', 'Your collection staff start the day, see their customers in visiting order with the dues, check in at the shop and record the money. You check it on a live map and at cash handover.', 'Works without internet too'],
        ['app-roles', 'Separate rights for website and app', 'Decide what each role may open and do, with one switch for the website and another for the app. Changes reach a phone that is already open.', 'Enterprise and Premium'],
      ] as [$im, $t, $d, $n]): ?>
      <article><div class="shot"><img src="<?= $img($im) ?>" width="560" height="1148" alt="<?= e($t) ?> — app screen" loading="lazy"></div>
        <h3><?= $t ?></h3><p><?= $d ?></p><small><?= $n ?></small></article>
      <?php endforeach; ?>
    </div>

    <h3 class="also">Also new</h3>
    <dl class="ledger">
      <?php foreach ([
        ['Choose your start page', 'After signing in, open on the dashboard, Quick Bill, stock or any page you like. Each person can have their own.'],
        ['Bill from a hand-written list', 'Photograph a chit or a WhatsApp order; the products are matched and put on the bill.'],
        ['Edit a bill on the phone', 'Items, discount, payment, customer and date. Stock and dues follow.'],
        ['Returns on the phone', 'Sales and purchase returns by line, back into stock or marked damaged.'],
        ['Day-end cash check', 'Count the drawer, compare it with the books, and explain every difference.'],
        ['Extra money goes to old dues', 'A customer pays more than the bill? The rest comes off the old balance by itself.'],
        ['Drafts keep themselves', 'A bill or order you left half-way is still there when you come back.'],
        ['Discount by percent', 'Type 10 on a product row for 10 % off. Bill discounts too.'],
        ['Loans and instalments', 'Loans taken or given, and big supplier bills paid in weekly parts.'],
        ['App lock', 'A 4-digit PIN or your fingerprint. The admin decides who must use it.'],
        ['Barcode labels and scanning', 'Print labels, then scan products straight onto a bill.'],
        ['Bluetooth receipt printer', 'Print a receipt from the phone, anywhere.'],
        ['Morning and evening summary', 'What to collect and pay in the morning; what came in at closing time.'],
        ['Staff photo and ID card', 'Each login has a profile and an ID card ready to print.'],
        ['Reports you can open up', 'Tap a bar to see the bills, the customers and the products behind it.'],
        ['Updates without fuss', 'The app shows the download, then Install — now or later.'],
      ] as [$t, $d]): ?><div><dt><?= $t ?></dt><dd><?= $d ?></dd></div><?php endforeach; ?>
    </dl>
  </div>
</section>

<!-- ================================================================ AI: the pink copy -->
<section class="copy pink" id="ai">
  <div class="wrap aiin">
    <div class="aiart" aria-hidden="true">
      <div class="chit"><b>Selvam Garage</b><span>Engine oil – 4</span><span>Brake shoe pulsar – 2</span><span>H4 bulb – 1</span></div>
      <div class="slip"><p><span>Engine Oil 20W-40 1L × 4</span><b>₹1,560</b></p><p><span>Brake Shoe Pulsar 150 × 2</span><b>₹480</b></p><p><span>Halogen Bulb H4 × 1</span><b>₹160</b></p><p class="t"><span>Total with GST</span><b>₹2,200</b></p></div>
      <p class="say"><?= $ic('mic-fill') ?> “2 Amaron 35Ah for Ravi, UPI”</p>
    </div>
    <div>
      <h2>Show it or say it. The bill fills itself.</h2>
      <p class="lead2">Billora's AI reads paper, photos and your voice. You check what it read, then save.</p>
      <dl class="ledger one">
        <?php foreach ([
          ['Reads supplier bills', 'Photo or PDF: supplier, bill number, every line, serial numbers, GST and total, ready as a purchase.', 'Enterprise'],
          ['Reads hand-written lists', 'A customer\'s chit or estimate becomes bill lines from your own products.', 'Enterprise'],
          ['Remembers your products', 'Pick your product once for a supplier\'s wording; the next bill picks it by itself.', 'Enterprise'],
          ['Catches a bill entered twice', 'It compares every line, the total and the old balance with the saved bill.', 'Enterprise'],
          ['New party from a photo', 'A visiting card or shop board becomes a customer; a bill becomes a supplier.', 'Enterprise'],
          ['Voice assistant', 'Speak a whole bill, or ask for stock, a price, dues or today\'s sales, in Tamil or English.', 'Premium'],
          ['Photo calculator', 'Photograph a hand-written sum; each line and the total are checked.', 'Premium'],
        ] as [$t, $d, $ed]): ?><div><dt><?= $t ?> <em><?= $ed ?></em></dt><dd><?= $d ?></dd></div><?php endforeach; ?>
      </dl>
      <p class="fine">Your photos and words are read only to give you the answer. AI can make mistakes, so Billora always shows what it read before you save.</p>
    </div>
  </div>
</section>

<!-- ================================================================ everything: the white copy -->
<section class="copy white" id="features">
  <div class="wrap">
    <div class="head"><h2>Everything in the book</h2><p>One account covers the counter, the store room, the road and the auditor.</p></div>
    <div class="index">
      <?php foreach ([
        ['Sell', ['GST bills with CGST + SGST or IGST', 'Cash bills and Quick Bill for the counter', 'Quotations, proforma and delivery challans', 'One price list for several customers', 'Sales returns and credit notes', 'A4 or 2 / 3 inch receipt, UPI QR on the bill']],
        ['Collect', ['Ledger, dues and statement for each customer', 'Due reminders on WhatsApp', 'Part payments, advances, cheques', 'Receipt as a picture in the customer\'s chat', 'Route collection with live map', 'Cash handover and verification']],
        ['Buy', ['Purchases from a bill photo or by hand', 'Order sheets and purchase orders', 'Purchase returns', 'Supplier dues and payments', 'Supplier\'s bill kept with the purchase', 'Alert when a supplier\'s price changes']],
        ['Stock', ['Stock moves with every bill and purchase', 'Low-stock alerts and reorder levels', 'Serial numbers for batteries and inverters', 'Barcode labels and product photos', 'Several godowns', 'Offers, free goods and wastage']],
        ['Money', ['Cash and bank accounts', 'Expenses by category', 'Day book and profit &amp; loss', 'Cheques given and received', 'Loans and instalments', 'Day-end cash check']],
        ['GST and reports', ['GSTR-1 and GSTR-3B summary', 'HSN summary', 'Monthly GST register for your auditor', 'Sales, purchase, customer and stock reports', 'Charts that open to the bills behind them', 'Download as PDF or Excel']],
        ['Staff', ['A login for each person', 'Roles, with separate website and app rights', 'Logins limited to their own customers', 'A start page for each login', 'Messages to your staff in the app', 'Photo, profile and ID card']],
        ['Your shop', ['Your logo, signature and bill number style', 'Bills in English, <span lang="ta">தமிழ்</span> and more languages', 'A free one-page website for the shop', 'Import products from Excel / CSV', 'Backed up every night', 'Help by chat and WhatsApp']],
      ] as [$g, $ls]): ?><section><h3><?= $g ?></h3><ul><?php foreach ($ls as $l): ?><li><?= $l ?></li><?php endforeach; ?></ul></section><?php endforeach; ?>
    </div>
    <p class="fine">Some of these need a certain edition — see <a href="#editions">Editions</a>. The free trial opens all of them.</p>
  </div>
</section>

<!-- ================================================================ website + app -->
<section class="copy blue" id="app">
  <div class="wrap">
    <div class="head"><h2>Same shop on the computer and the phone</h2><p>A bill made on the phone is on the counter screen straight away. Sign in with one login on both.</p></div>
    <div class="both">
      <figure id="web"><div class="screen"><img src="<?= $img('web-quick') ?>" width="1280" height="817" alt="Quick Bill on the website" loading="lazy"></div>
        <figcaption><h3>On the website</h3><p>Open <b><?= e($host) ?>/yourshop</b> in any browser. Quick Bill works from the keyboard: F2 to search, F4 for the customer, Ctrl + Enter to save.</p><a class="btn line" href="<?= $signin ?>">Sign in</a></figcaption></figure>
      <figure><div class="pair"><div class="phone"><img src="<?= $img('app-bill') ?>" width="560" height="1148" alt="A saved GST bill in the app" loading="lazy"></div><div class="phone"><img src="<?= $img('app-reports') ?>" width="560" height="1148" alt="Reports in the app" loading="lazy"></div></div>
        <figcaption><h3>In the Android app</h3><p>Bill at the counter, collect at the customer's door, check stock from home. Scan, speak, share on WhatsApp.</p><a class="btn sun" href="<?= $apk ?>"><?= $ic('android2') ?> Download for Android</a> <small>Free · Android 7 or newer</small></figcaption></figure>
    </div>
    <p class="fine">Screens show a sample shop.</p>
  </div>
</section>

<!-- ================================================================ get started -->
<section class="copy white" id="how">
  <div class="wrap">
    <div class="head"><h2>From sign-up to your first bill</h2><p>Nothing to install on the computer. Most of the time goes into adding your products.</p></div>
    <ol class="guide">
      <?php foreach ([
        ['Register your business', 'Shop name, mobile, email, state and GSTIN if you have one. Choose a username and password.', 'Your shop gets its own address: <b>' . e($host) . '/yourshop</b>'],
        ['Confirm the email code', 'Type the 6-digit code we send. The ' . $days . '-day trial starts with every feature open.', 'No email? Look in Spam, or ask for a new code.'],
        ['Install the app', 'Download the Android app and sign in with the same login.', 'Staff get their own login in Settings → Users.'],
        ['Set up your shop', 'Add your logo, address, UPI details and bill number style.', 'Print on A4 or a 2 / 3 inch receipt printer.'],
        ['Add your products', 'Type them, import from Excel / CSV, or scan your first supplier bills.', 'Set a low-stock level and Billora tells you what to reorder.'],
        ['Make your first bill', 'Search, scan or speak the products, take the payment, then Save &amp; Send.', 'The customer gets the PDF on WhatsApp.'],
      ] as [$t, $d, $tip]): ?><li><h3><?= $t ?></h3><p><?= $d ?></p><small><?= $tip ?></small></li><?php endforeach; ?>
    </ol>
  </div>
</section>

<!-- ================================================================ editions (short lists, as on the licence page: EDITION_HIGHLIGHTS) -->
<section class="copy yellow" id="editions">
  <div class="wrap">
    <div class="head"><h2>Pick the edition that fits your shop</h2><p>Website and Android app in every edition.</p></div>
    <div class="eds">
      <?php foreach (EDITIONS as $ek => [$eName, $eLine, $eIcon]): ?>
      <div class="ed ed-<?= $ek ?>"><h3><?= e($eName) ?></h3><p><?= e($eLine) ?></p>
        <ul><?php foreach (EDITION_HIGHLIGHTS[$ek] as $t): ?><li><?= e($t) ?></li><?php endforeach; ?></ul></div>
      <?php endforeach; ?>
    </div>
    <p class="fine">AI bill reading: up to <?= AI_MONTHLY_LIMIT ?> supplier bills a month are included. <a href="<?= e($wa) ?>" target="_blank" rel="noopener">Ask about a licence on WhatsApp</a></p>
  </div>
</section>

<!-- ================================================================ reviews (approved on the licence server, testimonials.php) -->
<section class="copy white reviews" id="reviews" hidden>
  <div class="wrap"><div class="head"><h2>Shop owners on Billora</h2><p id="rvAvg"></p></div></div>
  <div class="rvnav" id="rvNav" hidden><button type="button" id="rvPrev" aria-label="Previous review"><?= $ic('chevron-left') ?></button><button type="button" id="rvNext" aria-label="Next review"><?= $ic('chevron-right') ?></button></div>
  <div class="rvtrack" id="rvTrack"><div class="rvrow" id="rvRow"></div></div>
</section>

<!-- ================================================================ faq -->
<section class="copy white" id="faq">
  <div class="wrap narrow">
    <div class="head"><h2>Questions</h2></div>
    <?php foreach ($faqs as [$q, $a]): ?>
      <details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details>
    <?php endforeach; ?>
    <?php foreach ($asked as $q): /* answered on the licence server (Website Questions) */ ?>
      <details class="asked" data-qid="<?= (int) $q['id'] ?>"><summary><span><?= e($q['question']) ?> <em class="qtag"><?= $ic('person') ?> Asked by a customer</em></span></summary>
        <p><?= nl2br(e($q['answer'])) ?></p></details>
    <?php endforeach; ?>
    <div id="askList"></div>

    <form class="ask" id="askForm" novalidate>
      <h3><?= $ic('chat-left-text') ?> Didn't find your question?</h3>
      <p>Type it below and press <b>+</b> to add another. Then the letters in the picture and <b>Ask question</b> — the answer will appear right here.</p>
      <div class="askrow"><input id="askIn" maxlength="<?= SITE_Q_MAX_LEN ?>" autocomplete="off" placeholder="Type your question, e.g. Can I print bills on a thermal printer?">
        <button type="button" class="addq" id="askAdd" title="Add this question" aria-label="Add this question"><?= $ic('plus-lg') ?></button></div>
      <input type="text" name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">
      <?= captcha_html('', 'askcap') ?>
      <div class="askgo"><button class="btn big" id="askBtn" type="submit"><?= $ic('send') ?> Ask question</button><small id="askMsg" role="status"></small></div>
    </form>
  </div>
</section>

<!-- ================================================================ final -->
<section class="copy blue final" id="trial">
  <div class="wrap">
    <h2>Make your first bill today</h2>
    <p><?= $days ?> days free with everything open. When the trial ends, a licence key carries on with every bill, customer and product you made.</p>
    <div class="cta"><a class="btn big sun" href="<?= $signup ?>">Sign up free</a><a class="btn big line" href="<?= $signin ?>">I have an account</a></div>
  </div>
</section>
</main>

<footer class="foot">
  <div class="wrap footin">
    <span><b>Billora</b> by <a href="https://codewemedia.com/" target="_blank" rel="noopener">CodeWeMedia</a></span>
    <span><a href="<?= $signin ?>">Sign in</a> · <a href="<?= $signup ?>">Sign up</a> · <a href="<?= $apk ?>">Android app</a> · <a href="<?= url('terms.php') ?>">Terms</a> · <a href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a></span>
  </div>
</footer>
<script>
/* FAQ "Ask a question": + adds the typed question to the list (answer coming soon); Ask question sends them all with the
   captcha. Sent ones stay listed on this browser while the server says they are still waiting (30 days at most). */
(() => {
  const f = document.getElementById('askForm'); if (!f) return;
  const inp = document.getElementById('askIn'), list = document.getElementById('askList'), msg = document.getElementById('askMsg'), btn = document.getElementById('askBtn');
  const KEY = 'billora.askedQ', MAX = <?= SITE_Q_PER_POST ?>, DAY = 864e5;
  const answered = new Set([...document.querySelectorAll('details.asked')].map(d => +d.dataset.qid));
  let sent = []; try { sent = JSON.parse(localStorage.getItem(KEY) || '[]').filter(x => !answered.has(x.id) && Date.now() - x.at < 30 * DAY); } catch (e) {}
  let pending = [];
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const keep = () => { try { localStorage.setItem(KEY, JSON.stringify(sent)); } catch (e) {} };
  const item = (q, note, i) => `<details class="mine"${i !== undefined ? ' open' : ''}><summary><span>${esc(q)} <em class="qtag soon"><i class="bi bi-hourglass-split"></i> Answer coming soon</em></span></summary>
      <p>${note}${i !== undefined ? ` <button type="button" class="qdel" data-i="${i}">Remove</button>` : ''}</p></details>`;
  const draw = () => {
    list.innerHTML = sent.map(x => item(x.q, 'Thank you — we have your question. The answer will be shown here.')).join('')
      + pending.map((q, i) => item(q, 'Not sent yet — type the letters below and press <b>Ask question</b>.', i)).join('');
    list.querySelectorAll('.qdel').forEach(b => b.onclick = () => { pending.splice(+b.dataset.i, 1); draw(); });
  };
  const say = (t, bad) => { msg.textContent = t; msg.className = bad ? 'bad' : 'good'; };
  const add = () => {
    const q = inp.value.trim().replace(/\s+/g, ' ');
    if (!q) return false;
    if (q.length < 8) { say('Please type a little more of the question.', true); return false; }
    if (pending.length >= MAX) { say('At most ' + MAX + ' questions at a time — send these first.', true); return false; }
    if (!pending.includes(q)) pending.push(q);
    inp.value = ''; say(''); draw(); inp.focus(); return true;
  };
  document.getElementById('askAdd').onclick = add;
  inp.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); add(); } });
  f.onsubmit = async e => {
    e.preventDefault();
    if (inp.value.trim()) add();
    if (!pending.length) { say('Type your question first.', true); inp.focus(); return; }
    const cap = f.querySelector('[name=captcha]');
    if (!cap.value.trim()) { say('Type the letters in the picture.', true); cap.focus(); return; }
    btn.disabled = true; say('Sending…');
    let d = {};
    try {
      const r = await fetch(<?= json_encode(url('site_ask.php')) ?>, { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ questions: pending, captcha_token: f.querySelector('[name=captcha_token]').value, captcha: cap.value, website: f.website.value }) });
      d = await r.json();
    } catch (err) { d = { error: 'No connection — please try again.' }; }
    btn.disabled = false;
    if (d.ok) {
      (d.ids || []).forEach((id, i) => sent.push({ id, q: (d.questions || pending)[i], at: Date.now() }));
      pending = []; keep(); draw(); say('Thank you! We will answer soon — the answer will appear here.');
    } else say(d.error || 'Could not send it. Please try again.', true);
    // every try uses the picture up: show a new one
    if (d.captcha) { f.querySelector('.captimg').src = d.captcha.image; f.querySelector('[name=captcha_token]').value = d.captcha.token; cap.value = ''; }
    else f.querySelector('.captnew').click();
  };
  draw();
  // ask which of the sent ones still wait: hidden or deleted on the owner's side → off this list too
  if (sent.length) fetch(<?= json_encode(url('site_ask.php')) ?>, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ waiting: sent.map(x => x.id) }) })
    .then(r => r.json()).then(d => { if (!d.ok || !Array.isArray(d.waiting)) return; const w = new Set(d.waiting); sent = sent.filter(x => w.has(x.id)); keep(); draw(); })
    .catch(() => {});
})();
</script>
<script>
/* reviews from the Billora app, shown only after the owner approved them: the writer's photo, else the shop's logo, else the first letter; name,
   shop · town, the words and the stars. Each review once, standing still; more than 3 → ‹ › move one review left / right */
(() => {
  const sec = document.getElementById('reviews');
  fetch(<?= json_encode(rtrim((string) SUPPORT_SERVER_URL, '/') . '/testimonials.php') ?>).then(r => r.json()).then(j => {
    const list = (j && j.reviews) || []; if (!list.length) return;
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const hue = s => [...String(s)].reduce((h, c) => (h * 31 + c.charCodeAt(0)) % 360, 210);
    const pic = (r, n) => /^https:\/\//.test(r.photo || '') ? `<span class="rvav photo"><img src="${esc(r.photo)}" alt="${esc(n)}" loading="lazy"></span>`
      : /^https:\/\//.test(r.logo || '') ? `<span class="rvav logo"><img src="${esc(r.logo)}" alt="${esc(r.shop || n)}" loading="lazy"></span>`
      : `<span class="rvav" style="background:linear-gradient(135deg,hsl(${hue(n)} 75% 55%),hsl(${(hue(n) + 40) % 360} 70% 42%))">${esc(n.trim().charAt(0).toUpperCase())}</span>`;
    const card = r => { const n = r.name || 'Billora user';
      return `<figure class="rv">${pic(r, n)}<b>${esc(n)}</b><small>${esc([r.shop, r.city].filter(Boolean).join(' · '))}</small>
        <p><i class="bi bi-quote"></i> ${esc(r.comment)}</p>
        <div class="st" aria-label="${r.rating} of 5">${'<i class="bi bi-star-fill"></i>'.repeat(r.rating)}${'<i class="bi bi-star"></i>'.repeat(5 - r.rating)}</div></figure>`; };
    const row = document.getElementById('rvRow'), track = document.getElementById('rvTrack');
    row.innerHTML = list.map(card).join('');
    if (j.average) document.getElementById('rvAvg').textContent = '★ ' + j.average + ' out of 5 from ' + j.count + ' review' + (j.count === 1 ? '' : 's');
    sec.hidden = false;
    if (list.length > 3) {
      sec.classList.add('many'); document.getElementById('rvNav').hidden = false;
      const step = () => (row.firstElementChild ? row.firstElementChild.offsetWidth : 300) + 24;
      const go = dir => {
        const end = track.scrollWidth - track.clientWidth - 2;
        if (dir > 0 && track.scrollLeft >= end) return track.scrollTo({ left: 0, behavior: 'smooth' });
        if (dir < 0 && track.scrollLeft <= 2) return track.scrollTo({ left: end + 2, behavior: 'smooth' });
        track.scrollBy({ left: dir * step(), behavior: 'smooth' });
      };
      document.getElementById('rvPrev').onclick = () => go(-1);
      document.getElementById('rvNext').onclick = () => go(1);
    }
    if (location.hash === '#reviews') sec.scrollIntoView();   // the owner's "See on the website" link (the section shows only after loading)
  }).catch(() => {});
})();
</script>
<script>document.querySelectorAll('#links a').forEach(a => a.addEventListener('click', () => { document.body.classList.remove('open'); document.querySelector('.menu').setAttribute('aria-expanded', 'false'); }));</script>
</body></html>
