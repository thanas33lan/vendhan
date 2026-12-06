<?php
/**
 * Register a new company on a multi-company copy (MULTI_COMPANY — includes/tenant.php, includes/companies.php).
 *   1. Form: company, owner, email, mobile, state, GSTIN (optional), what the shop sells, company code (its address),
 *      username and password → a 6-digit code is emailed.
 *   2. The code → the company is made with a free trial (TRIAL_DAYS) and the owner signs in at /<code>/admin/login.
 * The mobile app uses the same steps as JSON: register.php?api=start | verify | resend | pending | check (POST JSON, any origin).
 */
require_once __DIR__ . '/config/config.php';
if (!multi_company()) { require_once __DIR__ . '/includes/error_page.php'; error_page(404, 'Page not found', 'Registering a new business is not offered on this site.', [['Sign in', BASE_URL . 'admin/login', true], ['Go to the home page', BASE_URL]]); }
require_once __DIR__ . '/includes/companies.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/auth_scene.php';
require_once __DIR__ . '/includes/terms.php';
require_once __DIR__ . '/includes/invoice_pdf.php';   // GST_STATES

// ------------------------------------------------------------------ JSON for the mobile app
if (isset($_GET['api'])) {
    header('Access-Control-Allow-Origin: *');   // no cookie is used: nothing to protect from other sites
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $in = json_decode((string) file_get_contents('php://input'), true) ?: $_POST;
    try {
        $r = match ((string) $_GET['api']) {
            'start'  => signup_start($in),
            'verify' => (function () use ($in) {
                $r = signup_verify((string) ($in['token'] ?? ''), (string) ($in['otp'] ?? ''));
                // the app signs in to the new company at once: the email code already proved a person, so hand it a
                // solved one-time captcha for that sign-in (good for CAPTCHA_TTL seconds, once)
                if ($r['ok']) { $c = captcha_new($ans); $r['captcha_token'] = $c['token']; $r['captcha'] = $ans; }
                return $r;
            })(),
            'resend' => signup_resend((string) ($in['token'] ?? '')),
            // the app was closed while the person looked for the code: is that registration still waiting?
            'pending' => ($p = signup_get((string) ($in['token'] ?? ''))) ? ['ok' => true, 'email' => $p['email'], 'username' => json_decode($p['data'], true)['username'] ?? ''] : ['ok' => false, 'error' => 'This registration has expired. Please fill in the form again.'],
            'check'  => (function () use ($in) {
                $c = strtolower(trim((string) ($in['code'] ?? $_GET['code'] ?? '')));
                $name = (string) ($in['company_name'] ?? $_GET['name'] ?? '');
                $em = (string) ($in['email'] ?? $_GET['email'] ?? '');
                return ['ok' => true, 'problem' => $c !== '' ? company_code_problem($c, $em) : null, 'suggest' => $name !== '' ? company_code_suggest($name) : null];
            })(),
            'states' => ['ok' => true, 'states' => GST_STATES, 'business' => array_map(fn($b) => $b[0], BUSINESS_TYPES),   // only "Any business" now (apps up to 1.10 show it as one chip) 'trial_days' => trial_days(),
                         'host' => preg_replace('#^https?://#', '', rtrim(company_url(''), '/'))],
            default  => ['ok' => false, 'error' => 'Unknown request'],
        };
    } catch (Throwable $e) {
        error_log('register api: ' . $e->getMessage());
        $r = ['ok' => false, 'error' => 'Something went wrong on the server. Please try again.'];
    }
    if (!$r['ok'] && !isset($r['error']) && isset($r['errors'])) $r['error'] = reset($r['errors']);
    http_response_code($r['ok'] ? 200 : 422);
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ------------------------------------------------------------------ website form
session_name('BRG' . substr(md5(APP_ROOT), 0, 8));
session_set_cookie_params(['path' => BASE_URL, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
$_SESSION['rcsrf'] ??= bin2hex(random_bytes(16));
$step = 'form'; $errors = []; $f = $_POST; $done = null; $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['rcsrf'], (string) ($_POST['_csrf'] ?? ''))) { $errors['_'] = 'The page was open too long. Please try again.'; }
    else switch ($_POST['do'] ?? '') {
        case 'start':
            $r = signup_start($_POST);
            if ($r['ok']) { $_SESSION['signup'] = $r['token']; $_SESSION['signup_email'] = $r['email']; $step = 'code'; }
            else $errors = $r['errors'];
            break;
        case 'verify':
            $r = signup_verify((string) ($_SESSION['signup'] ?? ''), (string) ($_POST['otp'] ?? ''));
            if ($r['ok']) { unset($_SESSION['signup']); $done = $r; $step = 'done'; }
            else { $errors['otp'] = $r['error']; $step = signup_get((string) ($_SESSION['signup'] ?? '')) ? 'code' : 'form'; }
            break;
        case 'resend':
            $r = signup_resend((string) ($_SESSION['signup'] ?? ''));
            $step = 'code';
            if ($r['ok']) $msg = 'A new code is on its way.'; else $errors['otp'] = $r['error'];
            break;
    }
}
$v = fn(string $k, string $d = '') => htmlspecialchars((string) ($f[$k] ?? $d));
$bad = fn(string $k) => isset($errors[$k]) ? ' bad' : '';
$err = fn(string $k) => isset($errors[$k]) ? '<small class="er">' . htmlspecialchars($errors[$k]) . '</small>' : '';
$host = preg_replace('#^https?://#', '', rtrim(company_url(''), '/'));
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Register your business — free <?= trial_days() ?>-day trial · <?= e(APP_NAME) ?> GST Billing</title>
<?= seo_head(['title' => 'Register your business — free ' . trial_days() . '-day trial · ' . APP_NAME . ' GST Billing', 'path' => 'register.php', 'icons' => true,
    'keywords' => 'free GST billing software trial, register billing software, create GST invoice account, free invoice app sign up',
    'description' => 'Create your ' . APP_NAME . ' account in two minutes: GST invoices, stock, customers, payments and GST reports on the web and the Android app. Free for ' . trial_days() . ' days, no card needed.']) ?>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= url('assets/css/company.css') . '?v=' . @filemtime(APP_ROOT . '/assets/css/company.css') ?>" rel="stylesheet">
</head><body class="auth-body">
<div class="auth">
<?= auth_scene_html('register') ?>
<main class="cbox">
  <a class="brand" href="<?= url('') ?>"><img src="<?= url('assets/img/logo-default.png') ?>" alt=""><b><?= e(APP_NAME) ?></b></a>
<?php if ($step === 'done'): ?>
  <div class="ok-ico"><i class="bi bi-check2-circle"></i></div>
  <h1><?= e($done['name']) ?> is ready</h1>
  <p class="sub">Your free trial of <?= trial_days() ?> days has started. We have emailed these details to you too.</p>
  <div class="facts">
    <div><span>Website</span><b><?= e(preg_replace('#^https?://#', '', $done['url'])) ?></b></div>
    <div><span>Mobile app · shop website</span><b><?= e($done['app_site']) ?></b></div>
    <div><span>Username</span><b><?= e($done['username']) ?></b></div>
  </div>
  <a class="btn" href="<?= e($done['url']) ?>?u=<?= urlencode($done['username']) ?>"><i class="bi bi-box-arrow-in-right"></i> Sign in now</a>
<?php elseif ($step === 'code'): ?>
  <h1>Check your email</h1>
  <p class="sub">We sent a 6-digit code to <b><?= e($_SESSION['signup_email'] ?? '') ?></b>. It works for <?= SIGNUP_CODE_MINUTES ?> minutes. Look in Spam too.</p>
  <?php if ($msg): ?><div class="note"><?= e($msg) ?></div><?php endif; ?>
  <form method="post"><input type="hidden" name="_csrf" value="<?= $_SESSION['rcsrf'] ?>"><input type="hidden" name="do" value="verify">
    <label class="f"><span>Code</span><input class="otp<?= $bad('otp') ?>" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus><?= $err('otp') ?></label>
    <button class="btn" type="submit"><i class="bi bi-shield-check"></i> Verify and create my company</button>
  </form>
  <form method="post" class="alt"><input type="hidden" name="_csrf" value="<?= $_SESSION['rcsrf'] ?>"><input type="hidden" name="do" value="resend">
    <button type="submit" class="link">Send a new code</button> · <a href="<?= url('register.php') ?>">Change details</a></form>
<?php else: ?>
  <h1>Register your business</h1>
  <p class="sub">Billing, GST bills, stock and dues — on the website and the Android app. Free for <?= trial_days() ?> days, no card needed.</p>
  <?php if (isset($errors['_'])): ?><div class="er-box"><?= e($errors['_']) ?></div><?php endif; ?>
  <form method="post" autocomplete="on"><input type="hidden" name="_csrf" value="<?= $_SESSION['rcsrf'] ?>"><input type="hidden" name="do" value="start">
    <label class="f"><span>Company / shop name</span><input class="<?= $bad('company_name') ?>" name="company_name" id="cname" value="<?= $v('company_name') ?>" required><?= $err('company_name') ?></label>
    <label class="f"><span>Company code — your address</span><div class="code<?= $bad('code') ?>"><em><?= e($host) ?>/</em><input name="code" id="ccode" value="<?= $v('code') ?>" pattern="[a-z0-9]{3,20}" autocapitalize="none" placeholder="yourshop"></div>
      <small class="hint" id="chint">3–20 small letters or numbers. Left empty, we make one from the name.</small><?= $err('code') ?></label>
    <div class="two">
      <label class="f"><span>Your name</span><input class="<?= $bad('owner_name') ?>" name="owner_name" value="<?= $v('owner_name') ?>" autocomplete="name" required><?= $err('owner_name') ?></label>
      <label class="f"><span>Mobile</span><input class="<?= $bad('phone') ?>" name="phone" value="<?= $v('phone') ?>" inputmode="tel" autocomplete="tel" placeholder="98765 43210" required><?= $err('phone') ?></label>
    </div>
    <label class="f"><span>Email — the code is sent here</span><input class="<?= $bad('email') ?>" type="email" name="email" value="<?= $v('email') ?>" autocomplete="email" required><?= $err('email') ?></label>
    <div class="two">
      <label class="f"><span>State</span><select class="<?= $bad('state_code') ?>" name="state_code" required>
        <?php foreach (GST_STATES as $c => $n): ?><option value="<?= $c ?>" <?= ($f['state_code'] ?? '33') === (string) $c ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
      </select><?= $err('state_code') ?></label>
      <label class="f"><span>GSTIN (optional)</span><input class="<?= $bad('gstin') ?>" name="gstin" value="<?= $v('gstin') ?>" maxlength="15" autocapitalize="characters"><?= $err('gstin') ?></label>
    </div>
    <div class="two">
      <label class="f"><span>Username</span><input class="<?= $bad('username') ?>" name="username" value="<?= $v('username') ?>" autocapitalize="none" autocomplete="username" required><?= $err('username') ?></label>
      <label class="f"><span>Password</span><input class="<?= $bad('password') ?>" type="password" name="password" minlength="6" autocomplete="new-password" required><?= $err('password') ?></label>
    </div>
    <?= captcha_html($errors['captcha'] ?? '') ?>
    <input type="hidden" name="agree" value="0">
    <?= terms_checkbox_html(!empty($f['agree']), $errors['agree'] ?? null) ?>
    <button class="btn" type="submit"><i class="bi bi-envelope-check"></i> Email me the code</button>
  </form>
  <p class="alt">Already registered? <a href="<?= url('signin.php') ?>">Sign in to your company</a></p>
<?php endif; ?>
  <?= vendor_credit_line() ?>
</main>
</div>
<script>
(function () {
  const n = document.getElementById('cname'), c = document.getElementById('ccode'), h = document.getElementById('chint');
  if (!n || !c) return;
  let typed = c.value !== '', t = 0;
  const check = () => fetch('<?= url('register.php') ?>?api=check&code=' + encodeURIComponent(c.value) + '&name=' + encodeURIComponent(n.value) + '&email=' + encodeURIComponent((document.querySelector('input[name=email]') || {}).value || ''))
    .then(r => r.json()).then(r => {
      if (!typed && r.suggest) { c.value = r.suggest; h.textContent = 'Your address: <?= e($host) ?>/' + r.suggest; h.className = 'hint ok'; return; }
      h.textContent = r.problem || 'Your address: <?= e($host) ?>/' + c.value; h.className = 'hint ' + (r.problem ? 'no' : 'ok');
    }).catch(() => {});
  n.addEventListener('input', () => { if (!typed) { clearTimeout(t); t = setTimeout(check, 400); } });
  c.addEventListener('input', () => { c.value = c.value.toLowerCase().replace(/[^a-z0-9]/g, ''); typed = c.value !== ''; clearTimeout(t); if (typed) t = setTimeout(check, 400); });
})();
</script>
</body></html>
