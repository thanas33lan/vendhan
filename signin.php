<?php
/**
 * Multi-company copy: find your company. A company code opens its sign-in page; an email address gets the
 * sign-in links of every company registered with it (the page never says whether an address is registered).
 */
require_once __DIR__ . '/config/config.php';
if (!multi_company()) { header('Location: ' . BASE_URL . 'admin/login', true, 302); exit; }
require_once __DIR__ . '/includes/companies.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/auth_scene.php';

$q = strtolower(trim((string) ($_POST['q'] ?? $_GET['q'] ?? '')));
$sent = false; $error = '';
if ($q !== '') {
    companies_ready();
    if (str_contains($q, '@')) {
        // one email per address and browser every 2 minutes
        $key = 'signin_mail_' . md5($q . client_ip());
        session_name('BRG' . substr(md5(APP_ROOT), 0, 8));
        session_set_cookie_params(['path' => BASE_URL, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
        if (($_SESSION[$key] ?? 0) > time() - 120) $sent = true;
        else { companies_mail_links($q); $_SESSION[$key] = time(); $sent = true; }
    } else {
        $code = preg_replace('#^.*/#', '', rtrim($q, '/'));   // a pasted address works too
        if (scalar("SELECT 1 FROM companies WHERE code = ? AND status = 'active'", [$code])) {
            header('Location: ' . BASE_URL . $code . '/admin/login', true, 302);
            exit;
        }
        $error = 'No company with the code "' . $code . '". Check it, or enter your email to get your links.';
    }
}
$host = preg_replace('#^https?://#', '', rtrim(company_url(''), '/'));
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in to your company · <?= e(APP_NAME) ?> GST Billing</title>
<?= seo_head(['title' => 'Sign in to your company · ' . APP_NAME . ' GST Billing', 'path' => 'signin.php', 'icons' => true, 'index' => false,
    'keywords' => APP_NAME . ' login, billing software login, GST billing sign in',
    'description' => 'Sign in to your ' . APP_NAME . ' company with its company code, or get your sign-in links by email. GST billing, stock and payments on the web and the Android app.']) ?>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= url('assets/css/company.css') . '?v=' . @filemtime(APP_ROOT . '/assets/css/company.css') ?>" rel="stylesheet">
</head><body class="auth-body">
<div class="auth">
<?= auth_scene_html('signin') ?>
<main class="cbox">
  <a class="brand" href="<?= url('') ?>"><img src="<?= url('assets/img/logo-default.png') ?>" alt=""><b><?= e(APP_NAME) ?></b></a>
  <h1>Sign in to your company</h1>
  <p class="sub">Enter your company code (the part after <b><?= e($host) ?>/</b>) — or your email and we send you the links.</p>
  <?php if ($sent): ?><div class="note">If <b><?= e($q) ?></b> has a company with us, its sign-in links are on the way. Look in Spam too.</div><?php endif; ?>
  <form method="post">
    <label class="f"><span>Company code or email</span><input class="<?= $error ? 'bad' : '' ?>" name="q" value="<?= e($sent ? '' : $q) ?>" autocapitalize="none" required autofocus>
      <?= $error ? '<small class="er">' . e($error) . '</small>' : '' ?></label>
    <button class="btn" type="submit"><i class="bi bi-arrow-right-circle"></i> Continue</button>
  </form>
  <p class="alt">New here? <a href="<?= url('register.php') ?>">Register your business</a> — free for <?= trial_days() ?> days.</p>
  <?= vendor_credit_line() ?>
</main>
</div>
</body></html>
