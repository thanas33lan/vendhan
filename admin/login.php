<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/captcha.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/signin_notice.php';
require_once __DIR__ . '/../includes/site.php';   // the login page wears the website's theme (Admin → Website → Theme)
lang_start();

// brand-new install (no tables or no login yet): run the setup wizard first
try { $needSetup = (int) scalar("SELECT COUNT(*) FROM users") === 0; } catch (Throwable $e) { $needSetup = true; }
if ($needSetup) redirect('install.php');
if (current_user()) redirect(home_path());

$error = ''; $capErr = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($wait = login_blocked(trim((string) post('username')))) {
        http_response_code(429);
        $error = 'Too many wrong passwords. For your safety, wait ' . $wait . ' minutes and try again — or use Forgot password.';
    } elseif (!captcha_check((string) post('captcha_token'), (string) post('captcha'))) {
        $capErr = 'The letters did not match. Type the new picture.';
        $error = 'Type the letters in the picture.';
    } elseif (login_attempt(trim(post('username')), post('password'))) {
        signin_note_web(current_user());
        redirect(home_path());
    } else {
        $error = 'Wrong username / email or password.';
    }
}
$theme = site_content()['theme'];
$gear = fn(int $teeth, float $ro, float $ri) => '<svg viewBox="0 0 300 300" aria-hidden="true"><path class="spin" d="' . site_gear_path(150, 150, $ro, $ri, $teeth) . '"/><circle cx="150" cy="150" r="' . round($ri * .45) . '" fill="#000" opacity=".25"/></svg>';
?>
<!doctype html>
<html lang="en" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign In &middot; <?= e(company_name()) ?></title>
<?php // a shop's own sign-in page: not for search engines, but a shared link shows a proper card; no software brand on shop copies
echo seo_head(['title' => 'Sign in · ' . company_name(), 'path' => 'admin/login.php', 'index' => false, 'brand' => multi_company(),
    'image' => setting('company_logo', '') !== '' && is_file(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/')) ? site_origin() . url(ltrim((string) setting('company_logo', ''), '/')) : null,
    'keywords' => company_name() . ' sign in, billing login',
    'description' => 'Sign in to ' . company_name() . ' billing: GST bills, stock, customers, payments and reports.']); ?>
<?= favicon_tags() ?>
<?= site_theme_head() ?>
<?= lang_head() ?>
<link href="<?= url('assets/site/login.css') . '?v=' . filemtime(APP_ROOT . '/assets/site/login.css') ?>" rel="stylesheet">
</head>
<body class="auth">

<main class="auth-left">
  <span class="blob b1"></span><span class="blob b2"></span>
  <div class="auth-top">
    <a href="<?= url('') ?>"><i class="bi bi-arrow-left"></i> Website</a>
    <?= lang_switch_html('site-lang ms-auto') ?>
    <?php if (!empty($theme['toggle'])): ?><button class="icon-btn" type="button" id="themeBtn" aria-label="Switch light / dark"><i class="bi bi-moon-stars-fill"></i></button><?php endif; ?>
  </div>

  <form method="post" class="auth-card" id="loginForm" autocomplete="on">
    <span class="hello"><i class="bi bi-hand-thumbs-up-fill"></i> Welcome back</span>
    <h1>Sign in</h1>
    <p class="sub">Billing, stock and accounts of <?= e(company_name()) ?>.</p>
    <?php if ($error): ?><div class="auth-err" role="alert"><i class="bi bi-exclamation-octagon-fill"></i><?= e($error) ?></div><?php endif; ?>

    <div class="inp">
      <label for="username">Username or email</label>
      <div class="box"><i class="bi bi-person-fill"></i>
        <input type="text" id="username" name="username" value="<?= e(trim((string) ($_POST['username'] ?? get('u')))) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" <?= get('u') ? '' : 'autofocus' ?> required></div>
    </div>
    <div class="inp pw">
      <label for="password">Password</label>
      <div class="box"><i class="bi bi-shield-lock-fill"></i>
        <input type="password" id="password" name="password" autocomplete="current-password" <?= get('u') ? 'autofocus' : '' ?> required>
        <button type="button" class="eye" id="eye" aria-label="Show password" title="Show password"><i class="bi bi-eye"></i></button></div>
      <div class="caps" id="caps"><i class="bi bi-capslock-fill"></i> Caps Lock is on</div>
    </div>
    <?= captcha_html($capErr, 'inp') ?>
    <button type="submit" class="btn btn-p" id="goBtn"><i class="bi bi-arrow-repeat spin-i"></i>Sign in <i class="bi bi-arrow-right go-i"></i></button>
    <?php if (signin_mail_ready(['email' => 'a@example.com'])): ?><p class="auth-alt"><a href="<?= url('admin/forgot.php') ?>">Forgot password?</a></p><?php endif; ?>
    <div class="auth-foot"><i class="bi bi-lock-fill"></i> Staff only &middot; ask the owner for a login</div>
    <?php if ($apk = app_apk_url()): ?>
    <a class="app-get" href="<?= e($apk) ?>" download>
      <i class="bi bi-android2"></i><span><b>Get the Android app</b><small>Billora · bills, dues and stock on your phone</small></span><i class="bi bi-download"></i></a>
    <?php endif; ?>
  </form>
  <?= vendor_credit_line() ?>
</main>

<aside class="auth-right" aria-label="<?= e(company_name()) ?>">
  <div class="auth-gears"><span class="g1"><?= $gear(18, 140, 118) ?></span><span class="g2"><?= $gear(14, 140, 116) ?></span><span class="g3"><?= $gear(10, 140, 112) ?></span></div>
  <div class="showcase">
    <span class="orbit-ring"><i></i><i></i></span><span class="orbit-ring r2"><i></i></span>
    <?= site_brand_html(url(''), '', true) ?>
    <div class="line"></div>
  </div>
</aside>

<script>
(function () {
  var root = document.documentElement, tb = document.getElementById('themeBtn');
  function icon() { if (tb) tb.innerHTML = root.getAttribute('data-theme') === 'dark' ? '<i class="bi bi-sun-fill"></i>' : '<i class="bi bi-moon-stars-fill"></i>'; }
  icon();
  if (tb) tb.addEventListener('click', function () {
    var t = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', t); try { localStorage.setItem('vsite.theme', t); } catch (e) {} icon();
  });
  var pw = document.getElementById('password'), eye = document.getElementById('eye'), caps = document.getElementById('caps');
  eye.addEventListener('click', function () {
    var show = pw.type === 'password'; pw.type = show ? 'text' : 'password';
    eye.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); pw.focus();
  });
  ['keydown', 'keyup'].forEach(function (ev) { pw.addEventListener(ev, function (e) { if (e.getModifierState) caps.classList.toggle('show', e.getModifierState('CapsLock')); }); });
  document.getElementById('loginForm').addEventListener('submit', function () { document.getElementById('goBtn').classList.add('busy'); });
})();
</script>
</body>
</html>
