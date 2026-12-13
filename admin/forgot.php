<?php
/**
 * Forgot password: 1. username or email + picture letters → an OTP goes to the email of that login,
 * 2. the OTP + a new password (includes/password_reset.php). Says the same whether the login exists or not.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/captcha.php';
require_once __DIR__ . '/../includes/site.php';
require_once __DIR__ . '/../includes/password_reset.php';
lang_start();
if (current_user()) redirect(home_path());

$offered = pw_reset_offered();
$do = (string) post('do');
$error = ''; $capErr = ''; $msg = '';
$login = trim((string) post('username'));   // signin.php sends the email along (no "do"): only filled in
$step = 'ask';
if ($offered && $do !== '') {
    check_csrf();
    if ($do === 'send') {
        if (!captcha_check((string) post('captcha_token'), (string) post('captcha'))) $capErr = $error = 'The letters did not match. Type the new picture.';
        elseif ($login !== '') {
            $_SESSION['pw_reset'] = ['login' => $login, 'sent' => time()];
            mail_after_answer(fn() => pw_reset_send($login));
            $step = 'code';
        }
    } elseif (!empty($_SESSION['pw_reset'])) {
        $login = $_SESSION['pw_reset']['login'];
        $step = 'code';
        if ($do === 'resend') {
            if ($_SESSION['pw_reset']['sent'] > time() - 60) $error = 'Please wait a minute before asking for a new OTP.';
            else { $_SESSION['pw_reset']['sent'] = time(); mail_after_answer(fn() => pw_reset_send($login)); $msg = 'A new OTP is on its way. Use the newest one.'; }
        } elseif ($do === 'reset') {
            try {
                if (pw_reset_finish($login, (string) post('otp'), (string) post('password'))) { unset($_SESSION['pw_reset']); session_regenerate_id(true); $step = 'done'; }
                else $error = 'This OTP is wrong, used or too old. Check it, or ask for a new one.';
            } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        }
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
<title>Forgot password &middot; <?= e(company_name()) ?></title>
<meta name="robots" content="noindex">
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

  <div class="auth-card">
  <?php if (!$offered): ?>
    <h1>Forgot password</h1>
    <p class="sub">Ask your shop admin for a new password: Settings, then Users &amp; Roles.</p>
    <p class="auth-alt"><a href="<?= url('admin/login.php') ?>">Back to sign in</a></p>
  <?php elseif ($step === 'done'): ?>
    <h1>Password changed</h1>
    <p class="sub">You are signed out on every phone and computer. Sign in with your new password.</p>
    <a class="btn btn-p" href="<?= url('admin/login.php') ?>">Sign in <i class="bi bi-arrow-right go-i"></i></a>
  <?php elseif ($step === 'code'): ?>
    <h1>Enter the OTP</h1>
    <p class="sub">If <b><?= e($login) ?></b> is a login here with an email address, a 6-digit OTP is on its way to that email. It works for <?= PW_OTP_MINUTES ?> minutes.</p>
    <?php if ($error): ?><div class="auth-err" role="alert"><i class="bi bi-exclamation-octagon-fill"></i><?= e($error) ?></div><?php endif; ?>
    <?php if ($msg): ?><div class="auth-ok" role="status"><?= e($msg) ?></div><?php endif; ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="reset">
      <input type="hidden" name="username" value="<?= e($login) ?>" autocomplete="username">
      <div class="inp"><label for="otp">OTP</label>
        <div class="box"><i class="bi bi-envelope-fill"></i><input type="text" id="otp" name="otp" value="<?= e($do === 'reset' ? (string) post('otp') : '') ?>" inputmode="numeric" autocomplete="one-time-code" maxlength="8" autofocus required></div></div>
      <div class="inp pw"><label for="password">New password</label>
        <div class="box"><i class="bi bi-shield-lock-fill"></i><input type="password" id="password" name="password" minlength="<?= PW_MIN ?>" autocomplete="new-password" required>
          <button type="button" class="eye" id="eye" aria-label="Show password" title="Show password"><i class="bi bi-eye"></i></button></div></div>
      <button type="submit" class="btn btn-p">Change password <i class="bi bi-arrow-right go-i"></i></button>
    </form>
    <form method="post" class="auth-alt"><?= csrf_field() ?><input type="hidden" name="do" value="resend"><button type="submit">Send a new OTP</button> <a href="<?= url('admin/login.php') ?>">Back to sign in</a></form>
    <div class="auth-foot">No email? Look in Spam, or ask your shop admin for a new password.</div>
  <?php else: ?>
    <h1>Forgot password</h1>
    <p class="sub">We send an OTP to the email of your login. Then you choose a new password.</p>
    <?php if ($error): ?><div class="auth-err" role="alert"><i class="bi bi-exclamation-octagon-fill"></i><?= e($error) ?></div><?php endif; ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="send">
      <div class="inp"><label for="username">Username or email</label>
        <div class="box"><i class="bi bi-person-fill"></i><input type="text" id="username" name="username" value="<?= e($login) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="190" required></div></div>
      <?= captcha_html($capErr, 'inp') ?>
      <button type="submit" class="btn btn-p">Send OTP <i class="bi bi-arrow-right go-i"></i></button>
    </form>
    <p class="auth-alt"><a href="<?= url('admin/login.php') ?>">Back to sign in</a></p>
  <?php endif; ?>
  </div>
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
  var pw = document.getElementById('password'), eye = document.getElementById('eye');
  if (eye) eye.addEventListener('click', function () {
    var show = pw.type === 'password'; pw.type = show ? 'text' : 'password';
    eye.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
    eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); pw.focus();
  });
})();
</script>
</body>
</html>
