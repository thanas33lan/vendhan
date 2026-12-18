<?php
/**
 * codewemedia.com/billora: what Billora does, for someone who does not know it yet. Included from index.php when the
 * host is one of product_page_host() (includes/public_page.php). Signing up and in happens at billora.codewemedia.com
 * (landing.php), which has its own content: keep the two pages different.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/licence.php';
require_once __DIR__ . '/includes/ai.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/site_questions.php';   // visitors' questions: asked here, answered on the licence server
require_once __DIR__ . '/includes/public_page.php';

$days   = trial_days();
$apk    = app_apk_url() ?? 'https://codewemedia.com/downloads/billora';
$wa     = support_whatsapp('Hello CodeWeMedia, I have a question about Billora.');
$signin = app_site_url('signin.php');
$signup = app_site_url('register.php');
$start  = app_site_url();
$faqs   = [
    ['Which shops use Billora?', 'Any shop that sells goods and gives a bill: auto spares, batteries, tyres, hardware, electricals, lubricants, retail and wholesale.'],
    ['My staff are new to computers. Can they use it?', 'Yes. The Android app has short lessons, in English and Tamil, that point at each button on the real screen. Nothing is saved during a lesson.'],
    ['Can I bill without a GST number?', 'Yes. Make cash bills, and add your GSTIN later in Settings when you have one.'],
    ['Can two people bill at the same time?', 'Yes. Each person has a login, and the stock is shared, so both see the same quantity.'],
    ['What will my auditor get?', 'A monthly GST register with the bills, the HSN summary, and the GSTR-1 and GSTR-3B figures, as PDF or Excel.'],
    ['What does it cost after the trial?', 'You choose an edition and enter its licence key. Ask us for the price on WhatsApp. Everything you entered during the trial stays.'],
    ['Is there an iPhone app?', 'Not now. On an iPhone, open your shop address in Safari. The app is for Android 7 or newer.'],
    ['Who can see my sales?', 'Only the people you give a login to, and only the parts their role allows. Every shop is kept separate and backed up each night.'],
];
$asked = [];
try { $asked = site_questions_public(db()); } catch (Throwable $e) { /* the page works without them */ }
$ld = ['@context' => 'https://schema.org', '@graph' => [
    ['@type' => 'Organization', '@id' => 'https://codewemedia.com/#org', 'name' => 'CodeWeMedia', 'url' => 'https://codewemedia.com/'],
    ['@type' => 'SoftwareApplication', 'name' => 'Billora', 'url' => PRODUCT_PAGE_URL, 'image' => site_origin() . url('assets/img/og-billora.jpg'),
     'applicationCategory' => 'BusinessApplication', 'applicationSubCategory' => 'GST billing and invoicing',
     'operatingSystem' => 'Web browser, Android', 'downloadUrl' => $apk, 'inLanguage' => ['en', 'ta'],
     'description' => 'GST billing for Indian shops: bills, stock, customer dues, purchases and GST reports on the web and Android.',
     'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'INR', 'description' => 'Free ' . $days . '-day trial'],
     'publisher' => ['@id' => 'https://codewemedia.com/#org']],
    ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]],
        array_merge($faqs, array_map(fn($q) => [$q['question'], $q['answer']], $asked)))],
]];
echo pub_head('Billora | GST billing software for shops, web and Android', ['path' => '',
    'keywords' => 'Billora, GST billing software for shops',
    'description' => "GST billing for Indian shops. Bill at the counter, collect dues on the road, reorder before you run out and hand the month to your auditor. Free for $days days."],
    '', '<link href="https://fonts.googleapis.com/css2?family=Kalam&display=swap" rel="stylesheet"><script type="application/ld+json">' . json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . "</script>\n");
echo pub_header(['#day' => 'A shop day', '#ai' => 'AI', '#features' => 'Features', '#screens' => 'The app', '#new' => "What's new", '#editions' => 'Editions', '#faq' => 'Questions'],
    '<a class="btn line small hide" href="' . e($signin) . '">Sign in</a><a class="btn grad small" href="' . e($signup) . '">Start free</a>');
?>
<main id="main">
<section class="wrap hero">
  <div>
    <p class="eyebrow">GST billing for shops</p>
    <h1>Bill faster.<br><span>Collect sooner.</span></h1>
    <p class="lead">Billora looks after the counter, the stock room and the money customers owe you. Use it on the shop computer, your Android phone, or both.</p>
    <div class="acts2"><a class="btn grad" href="<?= e($signup) ?>">Start free for <?= $days ?> days <?= pub_ic('arrow-right') ?></a><a class="btn line" href="<?= e($apk) ?>"><?= pub_ic('android2') ?> Download the app</a></div>
    <p class="fine">No card needed. Not sure where to begin? <a class="tlink" href="<?= e($start) ?>">See how to get started</a></p>
  </div>
  <div class="stage">
    <div class="window"><p>Billora on the shop computer</p><img src="<?= pub_img('web-dashboard') ?>" width="1280" height="817" alt="Billora dashboard: sales, collections, dues and today's reminders of a sample shop"></div>
    <div class="phone"><img src="<?= pub_img('app-home') ?>" width="560" height="1148" alt="Billora app home screen: this month's sales, the Collect and Bill buttons, and today's reminders"></div>
  </div>
</section>

<section class="band sky"><div class="wrap say">
  <h2>Save one bill and the stock, the customer's balance and the GST figures <span>are already right.</span></h2>
  <p>No second notebook for credit. No counting shelves to know what to order. No typing the month again for the auditor.</p>
</div></section>

<section class="band" id="day"><div class="wrap">
  <div class="head"><div><p class="eyebrow">A shop day with Billora</p><h2>From shutter up<br><span>to shutter down.</span></h2></div><p>What the app does for you at each part of the day. The screens are from a sample shop.</p></div>
  <ol class="day">
    <?php foreach ([
      ['Opening', 'Know whom to call first', 'A morning summary lists the cheques due today, the payments to make and the customers who should pay.', 'app-home', 'Morning reminders in the app'],
      ['At the counter', 'Bill before the next customer asks', 'Search or scan the product, choose cash, UPI, card or credit, and save. The bill goes to WhatsApp as a PDF, or to your A4 or receipt printer.', 'app-bill', 'A saved GST bill'],
      ['Afternoon', 'Order what is really selling', 'Products running low are grouped by supplier, with a quantity worked out from the last 30 days. Send the order as one PDF.', 'app-order', 'Order sheet for a supplier'],
      ['On the road', 'Collect with a plan', 'Your collection person sees each customer, the amount due and the best order to visit. Money taken is entered at the door, even without internet.', 'app-route', "Today's collection route"],
      ['Closing', 'Count once and go home', 'Compare the drawer with the books, note any difference, and see what the day sold and collected.', 'app-reports', 'Sales report for the month'],
    ] as [$w, $t, $d, $im, $alt]): ?>
    <li><time><?= $w ?></time><h3><?= $t ?></h3><p><?= $d ?></p><div class="crop"><img src="<?= pub_img($im) ?>" width="560" height="1148" alt="<?= e($alt) ?>" loading="lazy"></div></li>
    <?php endforeach; ?>
  </ol>
</div></section>

<section class="band navy" id="ai"><div class="wrap">
  <div class="head"><div><p class="eyebrow">AI that types for you</p><h2>Paper goes in.<br><span>A bill comes out.</span></h2></div><p>Take a photo. Billora fills in the lines and waits for you to check them before anything is saved.</p></div>
  <div class="chit" aria-label="Example: a hand-written list becomes a bill">
    <div class="paper"><b>Anand Two Wheelers</b><span>Fork oil 175 ml, 6</span><span>Clutch cable Activa, 3</span><span>Tyre 100/90-17, 1</span></div>
    <?= pub_ic('arrow-right') ?>
    <div class="read"><p><span>Fork Oil 175 ml × 6</span><b>₹690</b></p><p><span>Clutch Cable Activa × 3</span><b>₹540</b></p><p><span>Tyre 100/90-17 × 1</span><b>₹2,350</b></p><p><span>Total with GST</span><b>₹3,580</b></p></div>
  </div>
  <dl class="rows">
    <?php foreach ([
      ['Supplier bill to purchase', 'Enterprise', 'A photo or PDF becomes a purchase with the items, serial numbers and GST filled in.'],
      ["A customer's list to a bill", 'Enterprise', 'Hand-written or sent on WhatsApp, matched to the products you already stock.'],
      ['Same bill twice? You are told', 'Enterprise', 'A supplier bill that was entered before is caught by its lines and total.'],
      ['Card or name board to contact', 'Enterprise', 'Photograph it, and the new customer or supplier is filled in.'],
      ['Check a hand-written total', 'Premium', 'Photograph the sum. Each line and the answer are worked out again.'],
    ] as [$t, $ed, $d]): ?><div><dt><?= $t ?></dt><dd class="tag"><?= $ed ?></dd><dd><?= $d ?></dd></div><?php endforeach; ?>
  </dl>
  <p class="fine" style="margin-top:22px">AI can misread. That is why the result is always shown to you first. Up to <?= AI_MONTHLY_LIMIT ?> supplier bills a month are included.</p>
</div></section>

<section class="band" id="features"><div class="wrap">
  <div class="head"><div><p class="eyebrow">Features</p><h2>The whole shop,<br><span>in one place.</span></h2></div><p>The free trial opens all of it. After that, it depends on the <a class="tlink" href="#editions">edition</a> you choose.</p></div>
  <div class="cells">
    <?php foreach ([
      ['receipt', 'Billing', ['GST bills: CGST, SGST, IGST', 'Cash bills without GST', 'Quotations and proforma', 'Delivery challans', 'Returns and credit notes']],
      ['people', 'Customers', ['Balance and full ledger', 'Reminders on WhatsApp', 'Part payment and advance', 'Cheques with dates', 'Own price lists']],
      ['truck', 'Suppliers', ['Purchases and returns', 'Orders and order sheets', 'What you owe, and when', 'The paper bill kept as a photo', 'A warning when a rate goes up']],
      ['box-seam', 'Stock', ['Live quantity and value', 'Low-stock alert per product', 'Battery serial numbers', 'Barcode labels', 'More than one godown']],
      ['wallet2', 'Cash and bank', ['Cash, UPI and bank balance', 'Daily expenses', 'Profit and loss', 'Loans and instalments', 'End-of-day cash count']],
      ['file-earmark-text', 'GST', ['GSTR-1 and GSTR-3B figures', 'HSN-wise totals', 'Month file for the auditor', 'PDF and Excel', 'Place of supply by state']],
      ['person-badge', 'Your team', ['One login for each person', 'Rights for web and app', 'Only their own customers', 'Collection routes on a map', 'ID card with photo']],
      ['shop', 'Your brand', ['Logo and signature on bills', 'Your own bill numbers', 'UPI QR on the bill', 'Bills in English and Tamil', 'A one-page shop website']],
    ] as [$i, $t, $ls]): ?><section><?= pub_ic($i) ?><h3><?= $t ?></h3><ul><?php foreach ($ls as $l): ?><li><?= $l ?></li><?php endforeach; ?></ul></section><?php endforeach; ?>
  </div>
</div></section>

<section class="band navy" id="posters"><div class="wrap appgrid rev">
  <div><p class="eyebrow">Premium edition</p><h2>Tonight's offer,<br><span>ready as a poster.</span></h2>
    <p class="lead">Choose a product. Billora puts its photo, name and price into a finished design. Touch anything to change it, then share.</p>
    <ol>
      <li><b>Say where it goes</b><span>WhatsApp status, Instagram, a Facebook post, cover or profile, a flex banner in feet, or your own width and height.</span></li>
      <li><b>Make it yours</b><span>Eight designs, separate fonts for English and Tamil, your colours, offer badges and more photos.</span></li>
      <li><b>Share it or keep it</b><span>Send it straight to the app you use, save it in the gallery, or keep the design for next week.</span></li>
    </ol></div>
  <div class="phone"><img src="<?= pub_img('app-poster') ?>" width="560" height="1148" alt="Making an Instagram post for a product in the Billora app, with a Tamil ribbon and the price" loading="lazy"></div>
</div></section>

<section class="band sky" id="screens"><div class="wrap">
  <div class="head"><div><p class="eyebrow">In the app</p><h2>Made for thumbs,<br><span>not for experts.</span></h2></div><p>Big buttons, plain words and lessons on the real screens. Someone who joins today can bill today.</p></div>
  <ol class="shots">
    <?php foreach ([
      ['app-reminder', 'See who should pay', 'A reminder has the call button and the payment button together.', 'A reminder in the Billora app with the customer name, Collect payment and Call'],
      ['app-collect', 'Take the money', 'The balance is already filled in. Choose cash, UPI or cheque, and save.', 'Receiving a payment from a customer in the Billora app'],
      ['app-premium', 'One search for everything', 'Type a few letters: the customer with the due and last bill, the supplier, the product.', 'The Premium look of the Billora app, with the search button in the middle of the menu'],
      ['app-sales', 'Know your day', 'Tap a figure to see the days, products and bills behind it.', 'Sales report for the month in the Billora app'],
    ] as [$im, $t, $d, $alt]): ?><li><div class="phone"><img src="<?= pub_img($im) ?>" width="560" height="1148" alt="<?= e($alt) ?>" loading="lazy"></div><h3><?= $t ?></h3><p><?= $d ?></p></li><?php endforeach; ?>
  </ol>
</div></section>

<section class="band tint" id="new"><div class="wrap faq">
  <div class="side"><p class="eyebrow">December 2026</p><h2>Just <span>added.</span></h2><p>Updates come to the website by themselves. The app tells you when a new version is ready.</p></div>
  <div class="qs">
    <?php foreach ([
      ['One search for everything', 'Type a few letters in the app or press Ctrl + K on the website. A customer shows the due and the last bill, a supplier shows what you owe, a product shows its price and stock.'],
      ['A new dashboard on the computer', 'Sales, collections and dues next to each other, compared with the days before. Below them are today\'s reminders, the charts and the latest bills.'],
      ['Finish a reminder where you see it', 'Tap a reminder on the first screen of the app, then call the customer or collect the payment. The small arrow opens the rest: send the due reminder on WhatsApp in the shop\'s own words, change the due date, done without payment, edit or cancel.'],
      ['Dates that tell you how long', 'Bills, payments and dues show the date and the days since then, like 16-Nov-2026, 31 days ago.'],
      ['Premium in black and gold', 'The Premium app starts dark, with a gold line under the header. Prefer it light? Choose Light, or let it follow the phone. Choose the gold colour to take it all the way.'],
      ['Menus that fit your shop', 'A floating menu for everyone, a side menu in Enterprise and the AI look in Premium, in the colour you choose and see-through. In Enterprise and Premium the button in the middle adds a bill, a customer, a purchase or a product on those pages. They can also change the menu, hide pages and use their own photo as the background.'],
      ['Your bill, your design', 'Enterprise has five bill designs, and more for receipts and WhatsApp pictures. Premium adds gold, wave and night designs. Standard bills and receipts stay in every edition.'],
      ['Calm, clear screens', 'Figures and menus show at once, without moving effects. Collect and Bill sit right on top of the first screen, and a product without a photo shows its first letters.'],
      ['Posters and flex banners', 'In Premium, turn a product into a poster for WhatsApp status, Instagram, Facebook or the flex printer, in the exact size.'],
      ['This bill, or the old dues?', 'When a customer pays while you make a bill, Billora asks what the money is for, and shows what stays due either way. Entered it wrong? Tap the pencil in the ledger and correct it.'],
      ['Purchase papers in one place', 'Keep the supplier\'s bill as a photo or PDF, and the payment receipt or G-Pay screenshot, while you enter the purchase.'],
      ['Lessons inside the app', 'Open How to use and choose a lesson. The app points at the real button and says what it does, in English or Tamil. Nothing is saved while you learn.'],
      ['A report behind every figure', 'Tap sales, dues or profit on the first screen to see what is behind it. Share it as PDF or Excel.'],
      ['Photos and PDFs kept with the bill', 'Keep the warranty card or the customer\'s order with the bill it belongs to.'],
      ['Find a battery by its QR or serial number', 'Scan it in Stock. You see which product it is, when you bought it and from whom, or the bill you sold it on. A wrong number can be corrected.'],
    ] as $i => [$t, $d]): ?><details<?= $i ? '' : ' open' ?>><summary><?= $t ?></summary><p><?= $d ?></p></details><?php endforeach; ?>
  </div>
</div></section>

<section class="band" id="editions"><div class="wrap">
  <div class="head"><div><p class="eyebrow">Editions</p><h2>Start small.<br><span>Grow into it.</span></h2></div><p>Every edition works on the web and in the Android app. Move up whenever you need more; your data stays.</p></div>
  <div class="eds">
    <?php foreach (EDITIONS as $ek => [$eName, $eLine]): ?>
    <div class="ed ed-<?= $ek ?>"><h3><?= e($eName) ?></h3><p><?= e($eLine) ?></p><ul><?php foreach (EDITION_HIGHLIGHTS[$ek] as $t): ?><li><?= e($t) ?></li><?php endforeach; ?></ul></div>
    <?php endforeach; ?>
  </div>
  <div class="acts2"><a class="btn" href="<?= e($signup) ?>">Try everything free for <?= $days ?> days</a><a class="btn line" href="<?= e($wa) ?>" target="_blank" rel="noopener"><?= pub_ic('whatsapp') ?> Ask for a price</a></div>
</div></section>

<!-- reviews approved on the licence server (testimonials.php); hidden until they load -->
<section class="band sky reviews" id="reviews" hidden>
  <div class="wrap head"><h2>Shop owners <span>on Billora.</span></h2><p id="rvAvg"></p></div>
  <div class="rvnav" id="rvNav" hidden><button type="button" id="rvPrev" aria-label="Previous review"><?= pub_ic('chevron-left') ?></button><button type="button" id="rvNext" aria-label="Next review"><?= pub_ic('chevron-right') ?></button></div>
  <div class="rvtrack" id="rvTrack"><div class="rvrow" id="rvRow"></div></div>
</section>

<section class="band" id="faq"><div class="wrap faq">
  <div class="side"><p class="eyebrow">Questions</p><h2>Before you <span>decide.</span></h2><p>Help with signing up, signing in or installing the app is on the <a class="tlink" href="<?= e($start) ?>#help">getting started page</a>.</p></div>
  <div class="qs">
    <?php foreach ($faqs as [$q, $a]): ?><details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details><?php endforeach; ?>
    <?php foreach ($asked as $q): /* answered on the licence server (Website Questions) */ ?>
      <details class="asked" data-qid="<?= (int) $q['id'] ?>"><summary><span><?= e($q['question']) ?> <em class="qtag"><?= pub_ic('person') ?> Asked by a customer</em></span></summary><p><?= nl2br(e($q['answer'])) ?></p></details>
    <?php endforeach; ?>
    <div id="askList"></div>
    <form class="ask" id="askForm" novalidate>
      <h3>Ask us something else</h3>
      <p>Type a question and press <b>+</b> to add more. Enter the letters in the picture and send. The answer appears in this list.</p>
      <div class="askrow"><input id="askIn" aria-label="Your question" maxlength="<?= SITE_Q_MAX_LEN ?>" autocomplete="off" placeholder="Can I print on a thermal printer?">
        <button type="button" class="addq" id="askAdd" title="Add this question" aria-label="Add this question"><?= pub_ic('plus-lg') ?></button></div>
      <input type="text" name="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true">
      <?= captcha_html('', 'askcap') ?>
      <div class="askgo"><button class="btn" id="askBtn" type="submit">Send question</button><small id="askMsg" role="status"></small></div>
    </form>
  </div>
</div></section>

<section class="band navy"><div class="wrap end">
  <div><h2>Your next bill could be<br><span>on Billora.</span></h2><p>Open your shop now and use every feature for <?= $days ?> days.</p></div>
  <div class="acts2"><a class="btn grad" href="<?= e($signup) ?>">Open my shop <?= pub_ic('arrow-right') ?></a><a class="btn ghost" href="<?= e($signin) ?>">Sign in</a></div>
</div></section>
</main>
<?= pub_footer([$start => 'Get started', $signin => 'Sign in', $apk => 'Android app', app_site_url('terms.php') => 'Terms', $wa => 'WhatsApp']) ?>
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
</body></html>
