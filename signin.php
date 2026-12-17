<?php
/**
 * Multi-company copy: sign in like the mobile app. 1. The email → the sign-in directory (includes/login_directory.php)
 * says which shop it belongs to. 2. Password + picture letters, posted to that shop's own sign-in page, which checks
 * them (a wrong password shows there). An email no login carries, but a company was registered with: pick the company.
 * Without an email: the shop address opens that shop's sign-in page. Nothing is emailed.
 */
require_once __DIR__ . '/config/config.php';
if (!multi_company()) { header('Location: ' . BASE_URL . 'admin/login', true, 302); exit; }
require_once __DIR__ . '/includes/companies.php';
require_once __DIR__ . '/includes/login_directory.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/public_page.php';

$email = ''; $code = ''; $shop = null; $pick = []; $error = ''; $byShop = isset($_GET['by']);
$q = strtolower(trim((string) ($_POST['q'] ?? '')));
if ($q !== '') {
    companies_ready();
    if (str_contains($q, '@')) {
        $email = $q;
        if (!filter_var($q, FILTER_VALIDATE_EMAIL)) $error = 'This is not a complete email address. Check it and try again.';
        else {
            [$found, $why] = login_dir_lookup($q);
            if ($why === 'many') $error = 'Too many tries. Wait 15 minutes, or sign in with your shop address below.';
            elseif ($found) $shop = $found[0];
            elseif (!($pick = companies_by_email($q))) $error = 'No shop signs in with this email. Check the spelling, or use your shop address below.';
        }
    } else {
        $byShop = true;
        $code = preg_replace('#^.*/#', '', rtrim($q, '/'));   // a pasted address works too
        if (preg_match(TENANT_CODE_RE, $code) && scalar("SELECT 1 FROM companies WHERE code = ? AND status = 'active'", [$code])) {
            header('Location: ' . BASE_URL . $code . '/admin/login', true, 302);
            exit;
        }
        $error = 'No shop has the address “' . $code . '”. Check it with your shop owner.';
    }
}
$root = company_url('');   // ends in "//" for no company
$host = preg_replace('#^https?://#', '', rtrim($root, '/'));
$here = $shop && str_starts_with($shop['base'], rtrim($root, '/') . '/');   // a company of this copy checks our own picture

echo pub_head('Sign in | ' . APP_NAME, ['path' => 'signin.php', 'index' => false, 'keywords' => APP_NAME . ' login, billing software login',
    'description' => 'Sign in to your shop on ' . APP_NAME . ' with your email and password, or with your shop address and username.'], '', pub_manifest());
echo pub_header([], '<a class="btn line small" href="' . url('register.php') . '">Open a shop</a>');
?>
<div class="auth">
<main id="main">
<?php if ($shop): ?>
  <h1>Enter your password</h1>
  <p class="sub">You are signing in as <b><?= e($email) ?></b>.</p>
  <div class="shop"><?= pub_ic('shop') ?><div>Signing in to<b><?= e($shop['name']) ?></b></div><a class="link chg" href="<?= url('signin.php') ?>">Change</a></div>
  <form method="post" action="<?= e($shop['base']) ?>admin/login.php" autocomplete="on">
    <input type="hidden" name="username" value="<?= e($email) ?>" autocomplete="username">
    <label class="f"><span>Password</span><span class="pw"><input type="password" name="password" autocomplete="current-password" required autofocus><?= PUB_EYE ?></span></label>
    <?= captcha_html('', 'f', $here ? '' : $shop['base'] . 'captcha.php') ?>
    <button class="btn grad" type="submit">Sign in <?= pub_ic('arrow-right') ?></button>
  </form>
  <?php if (!$here): ?><script>document.querySelector('.captnew').click(); setTimeout(() => document.querySelector('[name=password]').focus(), 1200);</script><?php endif; ?>
  <form class="alt" method="post" action="<?= e($shop['base']) ?>admin/forgot.php"><input type="hidden" name="username" value="<?= e($email) ?>"><button type="submit" class="link">Forgot password?</button></form>
  <p class="alt">Not your shop? <a href="<?= url('signin.php') ?>">Use another email</a></p>
<?php elseif ($pick): ?>
  <h1>Choose your shop</h1>
  <p class="sub"><b><?= e($email) ?></b> is the contact email of <?= count($pick) === 1 ? 'this shop' : 'these shops' ?>. Open yours and sign in with your username.</p>
  <?php foreach ($pick as $p): ?><a class="shop" href="<?= e($p['base']) ?>admin/login"><?= pub_ic('shop') ?><div><?= e(preg_replace('#^https?://#', '', rtrim($p['base'], '/'))) ?><b><?= e($p['name']) ?></b></div><?= pub_ic('arrow-right') ?></a><?php endforeach; ?>
  <p class="alt"><a href="<?= url('signin.php') ?>">Use another email</a></p>
<?php else: ?>
  <h1>Sign in</h1>
  <p class="sub">Enter your email. We find your shop, then you type your password.</p>
  <?php if ($error): ?><div class="er-box" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= url('signin.php') ?>">
    <label class="f"><span>Email</span><input class="<?= $error && $email !== '' ? 'bad' : '' ?>" type="email" name="q" value="<?= e($email) ?>" autocomplete="username" autocapitalize="none" placeholder="you@example.com" required<?= $byShop ? '' : ' autofocus' ?>></label>
    <button class="btn grad" type="submit">Next <?= pub_ic('arrow-right') ?></button>
  </form>
  <div class="more"><details<?= $byShop || $error ? ' open' : '' ?>><summary>Sign in with shop address and username</summary>
    <form method="post" action="<?= url('signin.php') ?>">
      <label class="f"><span>Shop address</span><div class="code<?= $error && $code !== '' ? ' bad' : '' ?>"><em><?= e($host) ?>/</em><input name="q" value="<?= e($code) ?>" autocapitalize="none" spellcheck="false" placeholder="yourshop" required<?= $byShop ? ' autofocus' : '' ?>></div>
        <small class="hint">Your shop's own page opens. Enter your username and password there.</small></label>
      <button class="btn" type="submit">Open my shop's page</button>
    </form></details></div>
  <p class="alt">New here? <a href="<?= url('register.php') ?>">Open a shop</a>, free for <?= trial_days() ?> days.</p>
  <?= pub_save_buttons() ?>
<?php endif; ?>
</main>
<aside><div>
  <h2>How signing in works</h2>
  <?php $n = $shop ? 3 : ($pick ? 2 : 1); $cls = fn(int $i) => $i < $n ? 'past' : ''; ?>
  <ol class="todo">
    <li class="<?= $cls(1) ?>"><b>Enter your email</b><span>The one you signed up with, or the one your shop saved for you.</span></li>
    <li class="<?= $cls(2) ?>"><b>Check the shop name</b><span>Billora finds your shop and shows it.</span></li>
    <li><b>Type your password</b><span>Add the letters from the picture, and you are in.</span></li>
  </ol>
  <h3>Forgot your password?</h3>
  <p>Enter your email, then press Forgot password. We email you an OTP and you choose a new one. No email on your login? Ask your shop admin to set a new one in Settings, then Users. If you are the only admin, <a href="<?= e(support_whatsapp('Hello CodeWeMedia, I forgot my Billora password.')) ?>" target="_blank" rel="noopener">message us on WhatsApp</a>.</p>
  <h3>No email on your login?</h3>
  <p>Use your shop address and the username your shop gave you.</p>
</div></aside>
</div>
<?= pub_footer([url('') . '#help' => 'Help', PRODUCT_PAGE_URL => 'About Billora', url('terms.php') => 'Terms']) ?>
</body></html>
