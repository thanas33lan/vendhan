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
require_once __DIR__ . '/includes/public_page.php';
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
} elseif (isset($_GET['t'])) {   // the button in the email: that registration's code page (the code comes after the #)
    if ($w = signup_get((string) $_GET['t'])) { $_SESSION['signup'] = $w['token']; $_SESSION['signup_email'] = $w['email']; $step = 'code'; }
    else $errors['_'] = 'This code was already used or is too old. If your shop is open, sign in. If not, fill in the form again.';
}
$v = fn(string $k, string $d = '') => htmlspecialchars((string) ($f[$k] ?? $d));
$bad = fn(string $k) => isset($errors[$k]) ? ' bad' : '';
$err = fn(string $k) => isset($errors[$k]) ? '<small class="er">' . htmlspecialchars($errors[$k]) . '</small>' : '';
$host = preg_replace('#^https?://#', '', rtrim(company_url(''), '/'));
$at = ['form' => 1, 'code' => 2, 'done' => 3][$step];
$cls = fn(int $n) => $n < $at ? 'past' : ($n === $at ? 'on' : '');
$csrf = '<input type="hidden" name="_csrf" value="' . $_SESSION['rcsrf'] . '">';
echo pub_head('Open your shop, free for ' . trial_days() . ' days | ' . APP_NAME, ['path' => 'register.php',
    'keywords' => 'free GST billing software trial, register billing software, create GST invoice account',
    'description' => 'Sign up for ' . APP_NAME . ': fill in your shop details, enter the code we email you, and start billing. Free for ' . trial_days() . ' days, no card needed.']);
echo pub_header([], '<a class="btn line small" href="' . url('signin.php') . '">Sign in</a>');
?>
<div class="auth">
<main id="main">
  <ol class="prog" aria-label="Sign-up progress"><?php foreach (['Shop details', 'Email code', 'Shop is ready'] as $i => $t): ?><li class="<?= $cls($i + 1) ?>"<?= $i + 1 === $at ? ' aria-current="step"' : '' ?>><?= $t ?></li><?php endforeach; ?></ol>
<?php if ($step === 'done'): ?>
  <div class="okico"><i class="bi bi-check-circle" aria-hidden="true"></i></div>
  <h1><?= e($done['name']) ?> is ready</h1>
  <p class="sub">Your free trial of <?= trial_days() ?> days has started. These details are in your email too.</p>
  <div class="facts">
    <div><span>Sign-in page</span><b><?= e(preg_replace('#^https?://#', '', $done['url'])) ?></b></div>
    <div><span>Shop address, for the app</span><b><?= e($done['app_site']) ?></b></div>
    <div><span>Username</span><b><?= e($done['username']) ?></b></div>
  </div>
  <a class="btn grad" href="<?= e($done['url']) ?>?u=<?= urlencode($done['username']) ?>">Sign in to my shop <?= pub_ic('arrow-right') ?></a>
<?php elseif ($step === 'code'): ?>
  <h1>Check your email</h1>
  <p class="sub">We sent a 6-digit code to <b><?= e($_SESSION['signup_email'] ?? '') ?></b>. Keep this page open and type the code here.</p>
  <?php if ($msg): ?><div class="note" role="status"><?= e($msg) ?></div><?php endif; ?>
  <form method="post"><?= $csrf ?><input type="hidden" name="do" value="verify">
    <label class="f"><span>6-digit code</span><input class="otp<?= $bad('otp') ?>" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required autofocus><?= $err('otp') ?: '<small class="hint">It works for ' . SIGNUP_CODE_MINUTES . ' minutes.</small>' ?></label>
    <p class="copyrow" id="copyRow" hidden><button class="btn line small" type="button" id="copyBtn"><?= pub_ic('copy') ?> <span>Copy code</span></button><small class="hint">Signing up in the app? Copy the code and go back to the app.</small></p>
    <button class="btn grad" type="submit">Open my shop <?= pub_ic('arrow-right') ?></button>
  </form>
  <script>(() => {   /* opened from the email: the code is after the # */
    const c = (location.hash.match(/^#(\d{6})$/) || [])[1]; if (!c) return;
    const i = document.querySelector('[name=otp]'), b = document.getElementById('copyBtn');
    i.value = c; document.getElementById('copyRow').hidden = false; document.querySelector('main h1').textContent = 'Your code is filled in'; document.querySelector('main .sub').textContent = 'Press Open my shop to finish.'; history.replaceState(null, '', location.pathname);
    b.onclick = async () => { try { await navigator.clipboard.writeText(i.value); } catch (e) { i.select(); document.execCommand('copy'); } b.querySelector('span').textContent = 'Copied'; };
  })();</script>
  <form method="post" class="alt"><?= $csrf ?><input type="hidden" name="do" value="resend">
    No code? <button type="submit" class="link">Send a new code</button> or <a href="<?= url('register.php') ?>">change details</a></form>
<?php else: ?>
  <h1>Open your shop</h1>
  <p class="sub">One form, about two minutes. Free for <?= trial_days() ?> days, no card needed.</p>
  <?php if ($errors): ?><div class="er-box" role="alert"><?= e($errors['_'] ?? 'Please correct the boxes marked in red. Type your password and the picture letters again.') ?></div><?php endif; ?>
  <form method="post" autocomplete="on"><?= $csrf ?><input type="hidden" name="do" value="start">
    <fieldset><legend>Your shop</legend>
    <label class="f"><span>Company / shop name</span><input class="<?= $bad('company_name') ?>" name="company_name" id="cname" value="<?= $v('company_name') ?>" placeholder="Kaveri Auto Spares" required><?= $err('company_name') ?: '<small class="hint">Printed on your bills. You can change it later.</small>' ?></label>
    <label class="f"><span>Shop address</span><div class="code<?= $bad('code') ?>"><em><?= e($host) ?>/</em><input name="code" id="ccode" value="<?= $v('code') ?>" pattern="[a-z0-9]{3,20}" autocapitalize="none" placeholder="kaveri"></div>
      <small class="hint" id="chint">3 to 20 small letters or numbers. Leave it empty and we make one from the name.</small><?= $err('code') ?></label>
    <div class="two">
      <label class="f"><span>State</span><select class="<?= $bad('state_code') ?>" name="state_code" required>
        <?php foreach (GST_STATES as $c => $n): ?><option value="<?= $c ?>" <?= ($f['state_code'] ?? '33') === (string) $c ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
      </select><?= $err('state_code') ?></label>
      <label class="f"><span>GSTIN <em>(optional)</em></span><input class="<?= $bad('gstin') ?>" name="gstin" value="<?= $v('gstin') ?>" maxlength="15" autocapitalize="characters"><?= $err('gstin') ?: '<small class="hint">You can add it later.</small>' ?></label>
    </div></fieldset>
    <fieldset><legend>About you</legend>
    <div class="two">
      <label class="f"><span>Your name</span><input class="<?= $bad('owner_name') ?>" name="owner_name" value="<?= $v('owner_name') ?>" autocomplete="name" required><?= $err('owner_name') ?></label>
      <label class="f"><span>Mobile</span><input class="<?= $bad('phone') ?>" name="phone" value="<?= $v('phone') ?>" inputmode="tel" autocomplete="tel" placeholder="10-digit number" required><?= $err('phone') ?></label>
    </div>
    <label class="f"><span>Email</span><input class="<?= $bad('email') ?>" type="email" name="email" value="<?= $v('email') ?>" autocomplete="email" required><?= $err('email') ?: '<small class="hint">We send the code here, and you sign in with it. Use one you can open now.</small>' ?></label></fieldset>
    <fieldset><legend>Your login</legend>
    <div class="two">
      <label class="f"><span>Username</span><input class="<?= $bad('username') ?>" name="username" value="<?= $v('username') ?>" autocapitalize="none" autocomplete="username" required><?= $err('username') ?: '<small class="hint">A short name without spaces.</small>' ?></label>
      <label class="f"><span>Password</span><span class="pw"><input class="<?= $bad('password') ?>" type="password" name="password" minlength="6" autocomplete="new-password" required><?= PUB_EYE ?></span><?= $err('password') ?: '<small class="hint">At least 6 characters.</small>' ?></label>
    </div>
    <?= captcha_html($errors['captcha'] ?? '') ?></fieldset>
    <input type="hidden" name="agree" value="0">
    <?= terms_checkbox_html(!empty($f['agree']), $errors['agree'] ?? null) ?>
    <button class="btn grad" type="submit">Email me the code <?= pub_ic('arrow-right') ?></button>
  </form>
  <p class="alt">Already have a shop here? <a href="<?= url('signin.php') ?>">Sign in</a></p>
<?php endif; ?>
</main>
<aside><div>
  <h2><?= ['form' => 'What happens next', 'code' => 'Almost there', 'done' => 'Good first steps'][$step] ?></h2>
<?php if ($step === 'done'): ?>
  <ol class="todo">
    <li><b>Save your shop address</b><span>Bookmark it on the counter computer.</span></li>
    <li><b>Set up the bill</b><span>Logo, address, UPI ID and bill numbers, in Settings.</span></li>
    <li><b>Add a few products</b><span>Ten that you sell every day are enough to start.</span></li>
    <li><b>Make a test bill</b><span>Send it to your own WhatsApp to see how it looks.</span></li>
  </ol>
  <?php if ($apk = app_apk_url()): ?><a class="btn ghost" style="border-color:rgb(255 255 255 / 35%);background:none;color:#fff" href="<?= e($apk) ?>"><?= pub_ic('android2') ?> Download the Android app</a><?php endif; ?>
<?php else: ?>
  <ol class="todo">
    <li class="<?= $cls(1) ?>"><b>Fill in your shop details</b><span>Shop name, mobile, email and a password.</span></li>
    <li class="<?= $cls(2) ?>"><b>Enter the code from your email</b><span>It arrives within a minute or two.</span></li>
    <li><b>Your shop opens</b><span>You get your own shop address and can sign in at once.</span></li>
  </ol>
  <?php if ($step === 'code'): ?>
  <h3>Code not there?</h3>
  <ul class="ticks"><li>Look in Spam and Promotions</li><li>Check the spelling of the email</li><li>Send a new code. The old one then stops working</li></ul>
  <?php else: ?>
  <h3>Keep these ready</h3>
  <ul class="ticks"><li>An email you can open now</li><li>Your mobile number</li><li>Your GSTIN, if you have one</li></ul>
  <?php endif; ?>
<?php endif; ?>
  <h3>Need a hand?</h3>
  <p><a href="<?= url('') ?>#help">Read the help</a> or <a href="<?= e(support_whatsapp('Hello CodeWeMedia, I need help to sign up for Billora.')) ?>" target="_blank" rel="noopener">message us on WhatsApp</a>.</p>
</div></aside>
</div>
<?= pub_footer([url('') => 'Get started', PRODUCT_PAGE_URL => 'About Billora', url('terms.php') => 'Terms']) ?>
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
