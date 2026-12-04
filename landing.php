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
    ['Can I add my staff?', 'Yes. Add users under Settings → Users and choose what each one may see and change.'],
    ['Does it work in Tamil?', 'Bills, receipts, statements and due reminders can be sent in English or தமிழ் — you choose each time or set a default.'],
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
     'featureList' => ['GST invoices with CGST, SGST and IGST', 'Stock and low-stock alerts', 'Customer and supplier ledgers', 'Payments and dues', 'GSTR-1, GSTR-3B and HSN summary', 'Bills on WhatsApp', 'Android app'],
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
<meta name="theme-color" content="#1d4ed8">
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
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= $css ?>" rel="stylesheet">
</head><body>

<header class="nav" id="top">
  <div class="wrap navin">
    <a class="logo" href="#top"><img src="<?= $logo ?>" alt="Billora logo" width="36" height="36"><b>Billora</b></a>
    <nav class="links" id="links">
      <a href="#features">Features</a><a href="#web">Website</a><a href="#app">Mobile app</a>
      <a href="#how">How it works</a><a href="#editions">Editions</a><a href="#trial">Free trial</a><a href="#faq">FAQ</a>
    </nav>
    <div class="navbtn">
      <a class="btn ghost" href="<?= $signin ?>">Sign in</a>
      <a class="btn" href="<?= $signup ?>">Sign up free</a>
      <button class="menu" type="button" aria-label="Menu" onclick="document.body.classList.toggle('open')"><?= $ic('list') ?></button>
    </div>
  </div>
</header>

<!-- ================================================================ hero -->
<section class="hero">
  <div class="wrap heroin">
    <div class="herotxt">
      <span class="pill"><?= $ic('stars') ?> Smart billing app for Indian retailers</span>
      <h1>GST billing on the <span>web</span> and on your <span>mobile</span>.</h1>
      <p class="lead">Create GST invoices, manage items, track payments and grow your business — from the counter computer
        or from your phone. One account, the same data everywhere.</p>
      <div class="cta">
        <a class="btn big" href="<?= $signup ?>"><?= $ic('rocket-takeoff') ?> Start free — <?= $days ?> days</a>
        <a class="btn big ghost" href="<?= $signin ?>"><?= $ic('box-arrow-in-right') ?> Sign in</a>
      </div>
      <ul class="ticks">
        <li><?= $ic('check-circle-fill') ?> No card needed</li>
        <li><?= $ic('check-circle-fill') ?> Website + Android app</li>
        <li><?= $ic('check-circle-fill') ?> English &amp; தமிழ்</li>
      </ul>
    </div>

    <div class="heroart" aria-hidden="true">
      <div class="phone">
        <div class="notch"></div>
        <div class="scr">
          <div class="pbar"><?= $ic('list') ?><b>New Invoice</b><?= $ic('three-dots-vertical') ?></div>
          <div class="phead">
            <div><small>Customer</small><b>ABC Traders <?= $ic('chevron-down') ?></b></div>
            <div><small>Invoice No.</small><b>INV-10045</b><small>Date</small><b>31 May 2026 <?= $ic('calendar3') ?></b></div>
          </div>
          <table class="ptab">
            <tr><th>#</th><th>Item</th><th>Qty</th><th>Rate</th><th>Amount</th></tr>
            <tr><td>1</td><td>Product A</td><td>2</td><td>1,000.00</td><td>2,000.00</td></tr>
            <tr><td>2</td><td>Product B</td><td>1</td><td>1,500.00</td><td>1,500.00</td></tr>
            <tr><td>3</td><td>Service C</td><td>1</td><td>800.00</td><td>800.00</td></tr>
          </table>
          <div class="padd">+ Add product</div>
          <div class="ptot">
            <p><span>Sub Total</span><span>₹ 4,300.00</span></p>
            <p><span>CGST (9%)</span><span>₹ 387.00</span></p>
            <p><span>SGST (9%)</span><span>₹ 387.00</span></p>
            <p class="g"><span>Total Amount</span><span>₹ 5,074.00</span></p>
          </div>
          <div class="pbtns"><span class="o"><?= $ic('file-earmark') ?> Save draft</span><span><?= $ic('send') ?> Save &amp; Send</span></div>
          <div class="ptabs"><span><?= $ic('house') ?>Home</span><span class="on"><?= $ic('receipt') ?>Billing</span><span><?= $ic('box-seam') ?>Stock</span><span><?= $ic('people') ?>Customers</span><span><?= $ic('cart') ?>Purchases</span></div>
        </div>
      </div>
      <div class="receipt">
        <span class="okbadge"><?= $ic('check-lg') ?></span>
        <h4>TAX INVOICE</h4><small>INV-10045</small>
        <p class="to"><b>ABC Traders</b><br>Coimbatore, Tamil Nadu</p>
        <p><span>Product A × 2</span><span>₹ 2,000.00</span></p>
        <p><span>Product B × 1</span><span>₹ 1,500.00</span></p>
        <p><span>Service C × 1</span><span>₹ 800.00</span></p>
        <p class="t"><span>Total</span><span>₹ 5,074.00</span></p>
        <em>Thank you! Visit again.</em>
      </div>
      <div class="float wa"><?= $ic('whatsapp') ?> Bill sent on WhatsApp</div>
      <div class="float cloud"><?= $ic('cloud-check') ?> Synced</div>
    </div>
  </div>
  <p class="wrap sample">App preview · sample data</p>
</section>

<!-- ================================================================ features -->
<section class="sec" id="features">
  <div class="wrap">
    <div class="head"><span class="kick">What Billora does</span><h2>Everything your counter needs.</h2>
      <p>Sell, collect, restock and file GST — without spreadsheets or a notebook.</p></div>
    <div class="grid six">
      <?php foreach ([
        ['file-earmark-text', 'Create GST invoices', 'Professional GST and cash bills in seconds. CGST + SGST or IGST worked out from the customer’s state; your GSTIN, logo and HSN on every bill.'],
        ['box-seam', 'Manage items', 'Products with part numbers or pack sizes, purchase and sale prices, GST rate and HSN. Stock moves with every sale and purchase.'],
        ['people', 'Manage customers', 'Find anyone by name, phone or vehicle number. Full ledger, bills, receipts and dues of each customer in one place.'],
        ['credit-card-2-front', 'Track payments', 'Cash, UPI, card, bank transfer, cheque or credit. Record part payments and see who owes what at a glance.'],
        ['bar-chart-line', 'Business reports', 'Sales, purchases, expenses, profit & loss, day book and best-selling items — for any month or year.'],
        ['cloud-check', 'Cloud sync', 'Your data lives safely online with daily backups. Bill on the phone, see it on the computer the same moment.'],
      ] as [$i, $t, $d]): ?>
        <div class="card"><span class="ico"><?= $ic($i) ?></span><h3><?= $t ?></h3><p><?= $d ?></p></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ================================================================ website -->
<section class="sec alt" id="web">
  <div class="wrap split">
    <div>
      <span class="kick"><?= $ic('display') ?> On the website</span>
      <h2>The full back office, in any browser.</h2>
      <p class="lead2">Open <b><?= e($host) ?>/<em>yourshop</em></b> on the counter computer, laptop or tablet.
        Everything from the first quotation to the GST return.</p>
      <div class="blist">
        <?php foreach ([
          ['receipt', 'Billing', 'GST bills, cash bills and quick counter bills, quotations, delivery challans, credit notes and sales returns. A4 or thermal printing, PDF download.'],
          ['cart-check', 'Purchases', 'Supplier bills, purchase orders and purchase returns. Take a photo of a supplier bill and Billora reads the items for you.'],
          ['boxes', 'Stock', 'Live stock, low-stock alerts, adjustments, stock issues, several godowns, offers, and import of items from Excel / CSV.'],
          ['person-vcard', 'Customers &amp; suppliers', 'Ledgers, dues, statements, due reminders on WhatsApp, and money you owe each supplier.'],
          ['bank', 'Cash, bank &amp; books', 'Cash and bank accounts, cheques given and received, expenses, day book and profit &amp; loss.'],
          ['clipboard2-data', 'GST reports', 'GSTR-1, GSTR-3B summary and HSN summary, monthly GST register and export for your auditor.'],
          ['bell', 'Reminders', 'Cheque, payment and to-do reminders, plus a morning summary of what to collect and what to pay.'],
          ['globe2', 'Your shop website', 'A free one-page website for your shop with your logo, products, offers and a WhatsApp button.'],
          ['shield-lock', 'Users &amp; roles', 'Add staff with their own login and decide what each one can see and change.'],
        ] as [$i, $t, $d]): ?>
          <div class="feat"><span><?= $ic($i) ?></span><div><b><?= $t ?></b><p><?= $d ?></p></div></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="browser" aria-hidden="true">
      <div class="bbar"><i></i><i></i><i></i><span><?= e($host) ?>/yourshop/admin</span></div>
      <div class="bbody">
        <aside><b>Billora</b><span class="on">Dashboard</span><span>Billing</span><span>Purchases</span><span>Stock</span><span>Customers</span><span>Suppliers</span><span>Cash &amp; Bank</span><span>Reports</span><span>Settings</span></aside>
        <main>
          <div class="kpis"><div><small>This month</small><b>₹4,86,250</b><em>↗ 14%</em></div><div><small>To collect</small><b>₹38,400</b></div><div><small>Low stock</small><b>7 items</b></div></div>
          <div class="chart"><?php foreach ([38, 52, 44, 66, 58, 74, 62, 88, 70, 92, 80, 96] as $h): ?><i style="height:<?= $h ?>%"></i><?php endforeach; ?></div>
          <div class="rows"><p><span>INV-1048 · Murugan Motors</span><b>₹12,480</b><em class="pd">Paid</em></p><p><span>INV-1047 · Selvam Garage</span><b>₹6,920</b><em class="du">Due</em></p><p><span>CB-311 · Walk-in</span><b>₹1,150</b><em class="pd">Paid</em></p></div>
        </main>
      </div>
    </div>
  </div>
</section>

<!-- ================================================================ app -->
<section class="sec" id="app">
  <div class="wrap split rev">
    <div class="appshots" aria-hidden="true">
      <div class="mini"><div class="mt"><?= $ic('house') ?> Home</div>
        <div class="mk"><small>Sales · this month</small><b>₹4,86,250</b></div>
        <div class="mbars"><?php foreach ([40, 65, 50, 80, 60, 90, 75] as $h): ?><i style="height:<?= $h ?>%"></i><?php endforeach; ?></div>
        <div class="ml"><span>To collect</span><b>₹38,400</b></div><div class="ml"><span>To pay</span><b>₹21,900</b></div><div class="ml"><span>Low stock</span><b>7</b></div>
      </div>
      <div class="mini b"><div class="mt"><?= $ic('bell') ?> Good morning!</div>
        <div class="nt"><b>Cheque · Sri Balaji Agencies</b><small>₹25,000 due today</small></div>
        <div class="nt"><b>Collect · Selvam Garage</b><small>₹6,920 · 32 days</small></div>
        <div class="nt"><b>Pay · KM Distributors</b><small>₹14,200</small></div>
      </div>
    </div>
    <div>
      <span class="kick"><?= $ic('phone') ?> In the mobile app</span>
      <h2>Your shop in your pocket.</h2>
      <p class="lead2">The Billora Android app signs in to the same company — bill at the counter, collect at the
        customer’s door, check stock from home.</p>
      <div class="blist">
        <?php foreach ([
          ['speedometer2', 'Dashboard', 'Sales, dues, purchases, top suppliers and stock as charts — today, this month or any period.'],
          ['receipt-cutoff', 'Invoice-style billing', 'GST and cash bills laid out like the printed invoice. Save a draft and finish later, or Save &amp; Send in one tap.'],
          ['whatsapp', 'Send on WhatsApp', 'Bills as PDF, receipts and customer statements as pictures, straight into the customer’s chat — in English or தமிழ்.'],
          ['cash-coin', 'Receive payments', 'Record a payment against a bill, see the balance, send the receipt.'],
          ['box-seam', 'Stock &amp; products', 'Add products, change prices, adjust stock, set low-stock levels.'],
          ['truck', 'Purchases &amp; suppliers', 'Add suppliers and purchase bills, see what you owe.'],
          ['alarm', 'Morning notification', 'Every morning: cheques due, customers to collect from, suppliers to pay.'],
          ['palette', 'Your look', 'Light or dark mode, accent colours and backgrounds; your logo on every bill.'],
        ] as [$i, $t, $d]): ?>
          <div class="feat"><span><?= $ic($i) ?></span><div><b><?= $t ?></b><p><?= $d ?></p></div></div>
        <?php endforeach; ?>
      </div>
      <div class="cta">
        <a class="btn" href="<?= $apk ?>"><?= $ic('android2') ?> Download for Android</a>
        <span class="muted small">Free · about 5 MB · Android 7 or newer</span>
      </div>
    </div>
  </div>
</section>

<!-- ================================================================ how -->
<section class="sec alt" id="how">
  <div class="wrap">
    <div class="head"><span class="kick">How it works</span><h2>Billing in three minutes.</h2>
      <p>No installation, no server, no waiting for anyone to set it up.</p></div>
    <div class="grid three steps">
      <div class="card"><em>01</em><h3>Register</h3><p>Fill in your business name, owner, mobile, email and GSTIN — on this website or in the app. Confirm with the 6-digit code we email you.</p></div>
      <div class="card"><em>02</em><h3>Get your address</h3><p>Your company gets its own address <b><?= e($host) ?>/<em>yourshop</em></b>. Only your company’s users can see its data.</p></div>
      <div class="card"><em>03</em><h3>Bill everywhere</h3><p>Sign in on the website and in the app with the same username and password. Add your products and make the first bill.</p></div>
    </div>
    <div class="cta center"><a class="btn big" href="<?= $signup ?>"><?= $ic('person-plus') ?> Register my business</a></div>
  </div>
</section>

<!-- ================================================================ editions (same lists as the activate page: EDITION_POINTS) -->
<section class="sec alt" id="editions">
  <div class="wrap">
    <div class="head"><span class="kick"><?= $ic('stars') ?> Editions</span><h2>Pick the edition that fits your shop.</h2>
      <p>Every edition runs on the web and the Android app. The free trial opens everything, so you can try AI bill reading and the voice assistant before you choose.</p></div>
    <div class="eds">
      <?php foreach (EDITIONS as $ek => [$eName, $eLine, $eIcon]): ?>
      <div class="ed ed-<?= $ek ?>">
        <?php if ($ek === 'enterprise'): ?><span class="ed-tag">Most popular</span><?php elseif ($ek === 'premium'): ?><span class="ed-tag ai"><?= $ic('mic-fill') ?> Voice + AI</span><?php endif; ?>
        <span class="ico"><i class="bi <?= e($eIcon) ?>"></i></span>
        <h3><?= e($eName) ?></h3>
        <p class="ed-line"><?= e($eLine) ?></p>
        <ul>
          <?php foreach (EDITION_POINTS[$ek] as [$t, $yes]): ?>
          <li class="<?= $yes ? '' : 'no' ?>"><i class="bi <?= $yes ? 'bi-check-circle-fill' : 'bi-dash-circle' ?>"></i><?= e($t) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </div>
    <p class="muted small ed-note"><?= $ic('info-circle') ?> AI bill reading on Billora: up to <?= AI_MONTHLY_LIMIT ?> supplier bills a month are included. Your bills are read only to fill in your purchase — nobody else sees them.</p>
  </div>
</section>

<!-- ================================================================ trial -->
<section class="sec" id="trial">
  <div class="wrap">
    <div class="trial">
      <div>
        <span class="kick light">Free trial</span>
        <h2><?= $days ?> days free. Everything included.</h2>
        <p>Try the website and the full mobile app with your real shop for <?= $days ?> days. When the trial ends,
          activate with a licence key and keep every bill, customer and product you made.</p>
        <ul class="ticks light">
          <li><?= $ic('check-circle-fill') ?> Your data stays yours</li>
          <li><?= $ic('check-circle-fill') ?> Daily backups</li>
          <li><?= $ic('check-circle-fill') ?> Help on WhatsApp</li>
        </ul>
      </div>
      <div class="trialbtn">
        <a class="btn big white" href="<?= $signup ?>"><?= $ic('rocket-takeoff') ?> Start free trial</a>
        <a class="btn big outline" href="<?= e($wa) ?>" target="_blank" rel="noopener"><?= $ic('whatsapp') ?> Ask about a licence</a>
      </div>
    </div>
  </div>
</section>

<!-- ================================================================ who -->
<section class="sec alt">
  <div class="wrap">
    <div class="head"><span class="kick">Made for</span><h2>Every shop and business.</h2></div>
    <div class="grid three">
      <?php foreach ([
          ['shop', 'Retail shops', 'Counter billing in seconds, cash or GST bills, customer dues and UPI on the bill.'],
          ['truck', 'Wholesale & distributors', 'Wholesale and retail prices, credit customers, purchase orders and supplier dues.'],
          ['tools', 'Hardware & electricals', 'Thousands of items with codes and brands, low-stock alerts and a reorder list.'],
          ['phone', 'Mobiles & electronics', 'Serial / IMEI numbers on bills, warranty notes and quick product search.'],
          ['bag', 'Textiles, footwear & more', 'Sizes and pack sizes as separate stock, offers and free goods.'],
          ['briefcase', 'Services & small businesses', 'Quotations, delivery challans, GST invoices, expenses and payments.'],
      ] as [$i, $t, $d]): ?>
        <div class="card"><span class="ico"><?= $ic($i) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
      <?php endforeach; ?>
    </div>
    <p class="center muted" style="margin-top:18px">Turn on only what you need — pack sizes, batch &amp; expiry, vehicle numbers — in Settings.</p>
  </div>
</section>

<!-- ================================================================ faq -->
<section class="sec" id="faq">
  <div class="wrap narrow">
    <div class="head"><span class="kick">Questions</span><h2>Good to know.</h2></div>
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
<section class="sec final">
  <div class="wrap center">
    <img src="<?= $logo ?>" alt="" class="flogo">
    <h2>Ready to make your first bill?</h2>
    <p>Register in two minutes. Free for <?= $days ?> days.</p>
    <div class="cta center">
      <a class="btn big" href="<?= $signup ?>"><?= $ic('person-plus') ?> Sign up free</a>
      <a class="btn big ghost" href="<?= $signin ?>"><?= $ic('box-arrow-in-right') ?> I have an account</a>
    </div>
  </div>
</section>

<footer class="foot">
  <div class="wrap footin">
    <span><b>Billora</b> by <a href="https://codewemedia.com/" target="_blank" rel="noopener">CodeWeMedia</a></span>
    <span><a href="<?= $signin ?>">Sign in</a> · <a href="<?= $signup ?>">Sign up</a> · <a href="<?= $apk ?>">Android app</a> · <a href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a></span>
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
<script>document.querySelectorAll('#links a').forEach(a => a.addEventListener('click', () => document.body.classList.remove('open')));</script>
</body></html>
