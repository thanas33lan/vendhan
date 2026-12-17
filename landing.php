<?php
/**
 * Multi-company copy, the root of billora.codewemedia.com: getting in. A flow chart (new / have an account / staff),
 * sign-up step by step, the app, the first day and help with problems. What Billora does is on product_page.php
 * (codewemedia.com/billora): keep the two pages different. Included from index.php; works on its own too.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/licence.php';
require_once __DIR__ . '/includes/companies.php';
require_once __DIR__ . '/includes/public_page.php';
if (!multi_company()) { header('Location: ' . BASE_URL, true, 302); exit; }

$days   = trial_days();
$apk    = app_apk_url() ?? 'https://codewemedia.com/downloads/billora';
$wa     = support_whatsapp('Hello CodeWeMedia, I need help to sign in to Billora.');
$host   = preg_replace('#^https?://#', '', rtrim(company_url(''), '/'));
$signin = url('signin.php');
$signup = url('register.php');
$mins   = SIGNUP_CODE_MINUTES;
$wire   = '<i class="wire" aria-hidden="true"></i>';
$node   = fn(string $href, string $t, string $d) => '<a class="node" href="' . e($href) . '"><b>' . $t . '</b><span>' . $d . '</span></a>';
$lane   = fn(string $cls, string $h, array $nodes) => '<section class="lane way ' . $cls . '"><i class="wire up" aria-hidden="true"></i><h3>' . $h . '</h3>'
    . implode('', array_map(fn($n) => $wire . $n, $nodes)) . '<i class="wire down" aria-hidden="true"></i></section>';

echo pub_head('Get started with Billora | Sign up, sign in, install the app', ['path' => '',
    'keywords' => 'Billora sign up, Billora login, Billora app download',
    'description' => "Open your shop on Billora in four steps, sign in with your email, or install the Android app. Clear instructions and a free $days-day trial."], '', pub_manifest());
echo pub_header(['#flow' => 'Find your way', '#signup' => 'Sign-up steps', '#app' => 'Install the app', '#first' => 'First day', '#learn' => 'Lessons', '#help' => 'Help', PRODUCT_PAGE_URL => 'About Billora'],
    '<a class="btn line small" href="' . $signin . '">Sign in</a><a class="btn grad small hide" href="' . $signup . '">Open a shop</a>');
?>
<main id="main">
<section class="wrap hero">
  <div>
    <p class="eyebrow">Billora accounts</p>
    <h1>Your shop<br><span>opens here.</span></h1>
    <p class="lead">New to Billora? Open your shop in four short steps. Already with us? Your email is enough to find it.</p>
    <div class="acts2"><a class="btn grad" href="<?= $signup ?>">Open a new shop <?= pub_ic('arrow-right') ?></a><a class="btn line" href="#flow">Show me the way <?= pub_ic('arrow-down') ?></a></div>
    <p class="fine">Free for <?= $days ?> days. No card and nothing to install on the computer.</p>
    <?= pub_save_buttons() ?>
  </div>
  <div class="stage entry">
    <div class="door">
      <h2>Sign in</h2><p>Enter your email and we find your shop.</p>
      <form method="post" action="<?= $signin ?>">
        <label class="f"><span>Email</span><input type="email" name="q" autocomplete="username" autocapitalize="none" placeholder="you@example.com" required></label>
        <button class="btn" type="submit">Next <?= pub_ic('arrow-right') ?></button>
      </form>
      <p class="alt2"><a class="tlink" href="<?= $signin ?>?by=shop">Sign in with shop address and username</a></p>
      <div class="or">New to Billora</div>
      <a class="btn line" href="<?= $signup ?>">Open a new shop</a>
    </div>
  </div>
</section>

<section class="band sky" id="flow"><div class="wrap">
  <div class="head"><div><p class="eyebrow">Find your way</p><h2>Three ways in.<br><span>Pick yours.</span></h2></div><p>Start at the top and follow the line that fits you. Every box opens the right page.</p></div>
  <div class="flow">
    <div class="node q"><b>Do you have a Billora login?</b><span>A login is your email or username, with a password.</span></div>
    <i class="wire side" aria-hidden="true"></i>
    <div class="lanes">
      <?= $lane('new', 'No, I am new', [
        $node($signup, 'Fill in your shop details', 'Shop name, mobile, email, and a password you choose'),
        $node('#code', 'Get a code by email', 'Six digits, good for ' . $mins . ' minutes'),
        $node('#code', 'Enter the code', 'Your shop opens and the free trial starts')]) ?>
      <?= $lane('', 'Yes, I know my email', [
        $node($signin, 'Enter your email', 'The one you signed up with, or the one your shop saved for you'),
        $node($signin, 'See your shop name', 'Billora finds the shop for you. Check it is yours'),
        $node($signin, 'Enter your password', 'With the letters shown in the picture')]) ?>
      <?= $lane('', 'My shop gave me a username', [
        $node('#help', 'Ask for the shop address', 'It looks like ' . e($host) . '/yourshop'),
        $node($signin . '?by=shop', 'Enter the shop address', 'Choose “Sign in with shop address”'),
        $node($signin . '?by=shop', 'Enter username and password', 'Both come from the shop owner')]) ?>
    </div>
    <i class="wire side" aria-hidden="true"></i>
    <div class="node in"><b>You are in your shop</b><span>Same login and same data, wherever you open it</span></div>
    <i class="wire" aria-hidden="true"></i>
    <div class="lanes out">
      <section class="lane"><i class="wire up" aria-hidden="true"></i><?= $node($signin, 'On the computer', 'Open your shop address in any browser') ?><i class="wire down" aria-hidden="true"></i></section>
      <section class="lane"><i class="wire up" aria-hidden="true"></i><?= $node('#app', 'On the phone', 'Install the Android app and sign in') ?><i class="wire down" aria-hidden="true"></i></section>
    </div>
    <i class="wire" aria-hidden="true"></i>
    <a class="node q" href="#first"><b>Make your first bill</b><span>Four things to do on the first day</span></a>
  </div>
</div></section>

<section class="band" id="signup"><div class="wrap">
  <div class="head"><div><p class="eyebrow">Sign-up, step by step</p><h2>Four steps<br><span>to your own shop.</span></h2></div><p>Keep your phone near you and your email open. Your GSTIN helps, but you can add it later.</p></div>
  <ol class="steps">
    <li><div><h3>Tell us about the shop</h3><p>Open the <a class="tlink" href="<?= $signup ?>">sign-up page</a> and fill in one form. The <a class="tlink" href="#fields">list below</a> explains every box.</p>
        <ul class="ticks"><li>Use the name you want printed on your bills</li><li>Use an email you can open now</li><li>Write down the username and password you choose</li></ul></div>
      <div class="mock" aria-hidden="true"><div><dl><dt>Company / shop name</dt><dd>Kaveri Auto Spares</dd><dt>Your address</dt><dd><?= e($host) ?>/kaveri</dd><dt>Email</dt><dd>meena@example.com</dd></dl></div></div></li>
    <li id="code"><div><h3>Enter the code we email you</h3><p>The email arrives within a minute or two. Type its six digits on the page that is already open.</p>
        <ul class="ticks"><li>The code works for <?= $mins ?> minutes</li><li>Not there? Look in Spam or Promotions</li><li>Still nothing? Press “Send a new code”</li></ul></div>
      <div class="mock" aria-hidden="true"><div><b>Check your email</b><div class="digits"><i>4</i><i>0</i><i>7</i><i>1</i><i>9</i><i>2</i></div><span>Sent to meena@example.com</span></div></div></li>
    <li><div><h3>Keep your shop address</h3><p>Your shop now has an address of its own. We also email it to you with your username.</p>
        <ul class="ticks"><li>Save the address as a bookmark on the counter computer</li><li>Give it to staff who sign in with a username</li></ul></div>
      <div class="mock" aria-hidden="true"><div><dl><dt>Shop address</dt><dd><?= e($host) ?>/kaveri</dd><dt>Username</dt><dd>meena</dd><dt>Free trial</dt><dd><?= $days ?> days, every feature open</dd></dl></div></div></li>
    <li><div><h3>Sign in</h3><p>On the computer, enter your email, check the shop name and type your password. On the phone, do the same in the app.</p>
        <div class="acts2"><a class="btn grad" href="<?= $signup ?>">Begin step 1 <?= pub_ic('arrow-right') ?></a></div></div>
      <div class="mock" aria-hidden="true"><div><dl><dt>Signing in to</dt><dd>Kaveri Auto Spares</dd><dt>Password</dt><dd>••••••••</dd></dl></div></div></li>
  </ol>
</div></section>

<section class="band sky" id="fields"><div class="wrap">
  <div class="head"><div><p class="eyebrow">The sign-up form</p><h2>What to type<br><span>in each box.</span></h2></div><p>Most of this can be changed later in Settings. The shop address cannot, so choose it with care.</p></div>
  <dl class="fields">
    <?php foreach ([
      ['Company / shop name', 'As it should appear on bills. You can change it later.'],
      ['Shop address', '3 to 20 small letters or numbers, no spaces. Leave it empty and we make one from the shop name.'],
      ['Your name', 'The owner, or the person who will look after the account.'],
      ['Mobile', 'A 10-digit number we can call if you need help.'],
      ['Email', 'The code goes here, and you will sign in with it. One email belongs to one shop.'],
      ['State', 'Decides CGST and SGST, or IGST, on your bills.'],
      ['GSTIN', 'Optional. 15 characters, from your GST certificate.'],
      ['Username', 'A short name without spaces, for example meena.'],
      ['Password', 'At least 6 characters. Choose one you do not use elsewhere.'],
      ['Letters in the picture', 'Shows that a person is signing up. Capital or small letters both work.'],
    ] as [$t, $d]): ?><div><dt><?= $t ?></dt><dd><?= $d ?></dd></div><?php endforeach; ?>
  </dl>
</div></section>

<section class="band navy" id="app"><div class="wrap appgrid">
  <div class="phone"><img src="<?= pub_img('app-home') ?>" width="560" height="1148" alt="The Billora app after signing in, sample shop" loading="lazy"></div>
  <div><p class="eyebrow">Android app</p><h2>Put the shop<br><span>on your phone.</span></h2>
    <ol>
      <li><b>Download it</b><span>Open this page on the phone and press the button below. The app comes from us, not from the Play Store.</span></li>
      <li><b>Allow the install</b><span>Android may ask about apps from this source. Open Settings there, allow your browser, and go back.</span></li>
      <li><b>Open Billora and sign in</b><span>Email, shop name, password: the same as on the website.</span></li>
      <li><b>Set your app lock</b><span>A 4-digit PIN or your fingerprint keeps the shop private if someone picks up the phone.</span></li>
    </ol>
    <div class="acts2"><a class="btn grad" href="<?= e($apk) ?>"><?= pub_ic('android2') ?> Download for Android</a></div>
    <p class="fine" style="margin-top:14px">Free. Needs Android 7 or newer. On an iPhone, use your shop address in Safari.</p></div>
</div></section>

<section class="band" id="first"><div class="wrap">
  <div class="head"><div><p class="eyebrow">You are in. What now?</p><h2>Your first day,<br><span>in this order.</span></h2></div><p>You can make a bill after the second one. The rest can wait until the shop is quiet.</p></div>
  <ol class="first">
    <?php foreach ([
      ['shop', 'Set up the bill', 'Add your logo, address, UPI ID and the way your bill numbers should look.', 'Settings'],
      ['box-seam', 'Add a few products', 'Type ten that you sell every day. Bring the rest later from Excel.', 'Stock'],
      ['receipt', 'Make a test bill', 'Bill one product to yourself and send it to your own WhatsApp.', 'Quick Bill'],
      ['person-plus', 'Add your staff', 'Give each person a login and choose what they may open.', 'Settings, then Users'],
    ] as [$i, $t, $d, $w]): ?><li><?= pub_ic($i) ?><h3><?= $t ?></h3><p><?= $d ?></p><small>Find it in: <?= $w ?></small></li><?php endforeach; ?>
  </ol>
</div></section>

<section class="band sky" id="learn"><div class="wrap learn">
  <div><p class="eyebrow">New to the app?</p><h2>Let the app<br><span>teach you.</span></h2>
    <p class="lead">Open the menu at the top right of the app and tap <b>How to use</b>. Choose a lesson. The app opens the real screen, points at the button and tells you what it does.</p>
    <dl class="lessons">
      <?php foreach ([
        ['Find your way', 'What is where on the first screen'], ['Make a bill', 'From choosing the product to sending the bill'],
        ['Collect money', 'When a customer pays an old balance'], ['Reminders', 'Cheques, payments and to-dos'],
        ['Products and stock', 'Add a product and see what is left'], ['Customers', 'Save a customer and see the balance'],
        ['Enter a purchase', 'When goods come from a supplier'], ['See how the shop is doing', 'Sales, dues and expenses'],
      ] as [$t, $d]): ?><div><dt><?= $t ?></dt><dd><?= $d ?></dd></div><?php endforeach; ?>
    </dl>
    <p class="fine">You cannot break anything: nothing is saved during a lesson. Each person sees the lessons for the work their login may do.</p></div>
  <div class="phone"><img src="<?= pub_img('app-lesson') ?>" width="560" height="1148" alt="A lesson in the Billora app: the Collect button is lit, with a short explanation below it" loading="lazy"></div>
</div></section>

<section class="band tint" id="help"><div class="wrap faq">
  <div class="side"><p class="eyebrow">Help</p><h2>Cannot <span>get in?</span></h2><p>Find your problem here. If it is not listed, send us a message and we will help you in.</p>
    <a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener"><?= pub_ic('whatsapp') ?> Message us on WhatsApp</a></div>
  <div class="qs">
    <?php foreach ([
      ['The code did not arrive', 'Wait two minutes, then look in Spam and Promotions. Check that the email on the page is spelled correctly. Press “Send a new code”, or “Change details” to correct the email.'],
      ['The code is not accepted', 'Use the newest email, because a new code cancels the old one. A code works for ' . $mins . ' minutes and allows ' . SIGNUP_CODE_TRIES . ' tries.'],
      ['My shop is not found by email', 'Try the email you used to sign up. Staff logins may have no email: use the shop address and username given by the owner.'],
      ['I forgot my shop address', 'Enter your email on the sign-in page. You will see your shop and do not need the address.'],
      ['I forgot my password', 'Ask the shop admin to set a new one: Settings, then Users, then Reset password. If you are the only admin, message us on WhatsApp from the mobile number you signed up with.'],
      ['“This email already signs in to another shop”', 'One email belongs to one shop. Sign in to that shop, or use a different email for the new one.'],
      ['The letters in the picture are hard to read', 'Press the round arrow beside the picture for a new one. Each picture works once.'],
      ['My phone will not install the app', 'Check that it has Android 7 or newer and some free space. When Android asks, allow your browser to install apps, then open the downloaded file again.'],
      ['My free trial is over', 'Your data is safe. Choose an edition, enter the licence key we give you, and carry on from where you stopped.'],
    ] as [$q, $a]): ?><details><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details><?php endforeach; ?>
  </div>
</div></section>

<section class="band navy"><div class="wrap end">
  <div><h2>Ready?<br><span>Open the shutter.</span></h2><p>One form, one code, and your shop is open.</p></div>
  <div class="acts2"><a class="btn grad" href="<?= $signup ?>">Open a new shop <?= pub_ic('arrow-right') ?></a><a class="btn ghost" href="<?= $signin ?>">Sign in</a></div>
</div></section>
</main>
<?= pub_footer([PRODUCT_PAGE_URL => 'About Billora', $signin => 'Sign in', $signup => 'Open a shop', $apk => 'Android app', url('terms.php') => 'Terms', $wa => 'WhatsApp']) ?>
</body></html>
