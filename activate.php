<?php
/**
 * Licence page of this copy: which edition it runs (Demo / Professional / Enterprise), how long a Demo has left,
 * and the place to enter a licence key. The key is checked by Vendhan's licence server (includes/licence.php).
 * Open to everyone while the copy is locked (demo over / licence invalid) — a valid key is all it takes; otherwise
 * only the admin may open it.
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/terms.php';

try { $needSetup = (int) scalar("SELECT COUNT(*) FROM users") === 0; } catch (Throwable $e) { $needSetup = true; }
if ($needSetup) redirect('install.php');

$S = licence_state();
if (!$S['locked']) {
    if (!current_user()) redirect('admin/login.php');
    if (!is_admin()) error_page(403, 'Only the admin can do this', 'The licence can only be changed by the admin login.', [['Go back', 'back', true], ['Dashboard', url('admin/')]], 'lock');
}

$error = null; $ok = null;
$pick = $S['edition'] === 'demo' ? 'professional' : ($S['edition'] === 'professional' ? 'enterprise' : 'enterprise');
$typed = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $S['status'] !== 'server') {
    check_csrf();
    $pick = isset(EDITIONS[post('edition')]) ? post('edition') : 'professional';
    $typed = trim((string) post('licence_key'));
    if ($pick === 'demo') $error = 'Choose Professional or Enterprise and enter its licence key.';
    elseif (!post('agree')) $error = 'Please tick that you agree to the Terms & Conditions.';
    else {
        [$good, $m] = licence_activate($typed, $pick);
        if ($good) terms_record('activate', (string) (current_user()['username'] ?? ''));
        if ($good) { flash('<i class="bi bi-patch-check-fill"></i> ' . e($m)); redirect('activate.php?done=1'); }
        $error = $m;
    }
}
$S = licence_state();
$HU = url('assets/hope-ui/');
$done = get('done') === '1' && $S['status'] === 'active';
$flash = flash();
$statusTxt = match ($S['status']) {
    'server'  => ['Licence server', 'This copy makes and checks the licence keys of every other copy. It is always Enterprise.', 'success', 'bi-hdd-network'],
    'active'  => [edition_label() . ' — licensed', 'Licence ' . $S['key'] . ($S['company'] ? ' · ' . $S['company'] : '') . ($S['since'] ? ' · since ' . date('d-M-Y', strtotime($S['since'])) : ''), 'success', 'bi-patch-check-fill'],
    'demo'    => [isset($S['left_days']) ? 'Free trial' : 'Demo version', demo_left_text($S) . ' left. Enter a licence key to keep working without limits.', 'warning', 'bi-hourglass-split'],
    'revoked' => ['Licence cancelled', 'Your software provider has cancelled the licence of this copy' . (!empty($S['revoked_at']) ? ' on ' . date('d-M-Y h:i A', strtotime($S['revoked_at'])) : '')
                   . '. Every page is closed until they restore it or you enter a new key. Message them below.', 'danger', 'bi-shield-x'],
    'expired' => multi_company() ? ['Free trial is over', 'The ' . trial_days() . '-day free trial has ended, so the website and the mobile app are locked. Enter a licence key to open them again — your data is kept.', 'danger', 'bi-hourglass-bottom']
                 : ['Demo is over', 'The ' . DEMO_MINUTES . '-minute demo has ended, so the site shows "under construction". Enter a licence key to open it again.', 'danger', 'bi-hourglass-bottom'],
    default   => ['Licence invalid', 'The saved licence does not belong to this copy. Enter your licence key again.', 'danger', 'bi-shield-exclamation'],
};
?>
<!doctype html>
<html lang="en" dir="ltr"<?= edition_has('themes') ? '' : ' data-lock-style="classic"' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Licence · <?= e(company_name()) ?></title>
<meta name="robots" content="noindex">
<?= favicon_tags() ?>
<link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $HU ?>css/dark.min.css?v=4.0.0">
<link href="<?= url('assets/css/app.css') . '?v=' . filemtime(__DIR__ . '/assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/theme.css') . '?v=' . filemtime(__DIR__ . '/assets/css/theme.css') ?>" rel="stylesheet">
<script src="<?= url('assets/js/theme.js') ?>"></script>
</head>
<body class="setup-body">
<main class="setup-wrap setup-wide">
  <div class="setup-brand"><span class="setup-logo"><i class="bi bi-key"></i></span>
    <div><div class="fw-bold fs-5">Licence &amp; edition</div><div class="text-muted small"><?= e(company_name()) ?></div></div>
    <?php if (current_user() && $S['status'] !== 'revoked'): ?><a class="btn btn-light btn-sm ms-auto" href="<?= url(home_path()) ?>"><i class="bi bi-arrow-left"></i> Back to billing</a><?php endif; ?>
  </div>

  <?php foreach ($flash as $f): ?><div class="alert alert-<?= e($f['type']) ?>"><?= $f['msg'] ?></div><?php endforeach; ?>

  <div class="lic-status lic-status-<?= $statusTxt[2] ?> mb-3">
    <span class="lic-status-ico"><i class="bi <?= $statusTxt[3] ?>"></i></span>
    <div class="flex-grow-1"><div class="fw-bold"><?= e($statusTxt[0]) ?></div><div class="small"><?= e($statusTxt[1]) ?></div>
      <?php if ($S['status'] === 'revoked' && ($S['reason'] ?? '') !== '' && current_user()): /* the reason is for the shop's staff, not visitors */ ?><div class="small mt-1"><strong>Reason:</strong> <?= e($S['reason']) ?></div><?php endif; ?></div>
    <?php if ($S['status'] === 'demo' && isset($S['left_days'])): $pct = max(3, (int) round(100 * $S['left'] / (trial_days() * 1440))); ?>
      <div class="lic-timer" style="--p:<?= $pct ?>"><span><?= (int) $S['left_days'] ?><small><?= $S['left_days'] === 1 ? 'day' : 'days' ?></small></span></div>
    <?php elseif ($S['status'] === 'demo'): $pct = max(3, (int) round(100 * $S['left'] / DEMO_MINUTES)); ?>
      <div class="lic-timer" style="--p:<?= $pct ?>"><span><?= (int) $S['left'] ?><small>min</small></span></div>
    <?php endif; ?>
  </div>

  <?php if ($error): /* also shown under the key box — this one is seen without scrolling down */ ?>
  <div class="alert alert-danger d-flex align-items-start gap-2 mb-3" role="alert">
    <i class="bi bi-exclamation-octagon-fill fs-5"></i>
    <div><div class="fw-bold">Licence key not accepted</div><div class="small"><?= e($error) ?></div></div>
  </div>
  <?php endif; ?>

  <div class="card setup-card"><div class="card-body p-4">
  <?php if ($S['status'] === 'server'): ?>
    <div class="text-center py-3">
      <div class="setup-done-ico"><i class="bi bi-hdd-network"></i></div>
      <h4 class="mt-3 mb-1">Nothing to activate here</h4>
      <p class="text-muted mb-4">Make keys for your customers in the licence manager.</p>
      <?php if (licence_manager_allowed()): ?><a class="btn btn-primary btn-lg px-4" href="<?= url('admin/licence/index.php') ?>"><i class="bi bi-key"></i> Open licence manager</a><?php endif; ?>
    </div>
  <?php elseif ($done): ?>
    <div class="text-center py-3">
      <div class="setup-done-ico"><i class="bi bi-patch-check"></i></div>
      <h4 class="mt-3 mb-1"><?= e(edition_label()) ?> edition is on</h4>
      <p class="text-muted mb-4">Every page of your edition is open now. Your data is just as you left it.</p>
      <a class="btn btn-primary btn-lg px-5" href="<?= url(current_user() ? home_path() : 'admin/login.php') ?>">Continue <i class="bi bi-arrow-right"></i></a>
    </div>
  <?php else: ?>
    <h4 class="mb-1"><?= $S['status'] === 'active' ? 'Change edition' : ($S['status'] === 'revoked' ? 'Enter a new licence key' : 'Choose your edition') ?></h4>
    <p class="text-muted mb-4">Pick the edition your licence key is for, type the key and press <strong>Activate</strong>.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?>
      <?= edition_cards_html($pick, $typed, $error) ?>
      <div class="form-check mt-3">
        <input class="form-check-input" type="checkbox" name="agree" value="1" id="agree" required <?= post('agree') ? 'checked' : '' ?>>
        <label class="form-check-label" for="agree">I have read and agree to the <a href="<?= url('terms.php') ?>" target="_blank" rel="noopener">Terms &amp; Conditions</a> of <?= e(APP_NAME) ?>.</label>
      </div>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4">
        <span class="small text-muted"><i class="bi bi-shield-lock"></i> One key = one company. A used key cannot be used again.</span>
        <button class="btn btn-primary btn-lg px-4" data-ed-submit data-key="Activate <i class='bi bi-key'></i>" data-demo="Choose an edition">Activate <i class="bi bi-key"></i></button>
      </div>
    </form>
  <?php endif; ?>
  </div></div>

  <?php if (support_api_url() !== ''): /* every copy, every edition: talk to the software provider (licence_chat.php → its server) */ ?>
  <div class="card setup-card mt-3" id="chat"><div class="card-body p-4">
    <?php [$provOn, $provLabel] = support_provider_status(); ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
      <h5 class="mb-0"><i class="bi bi-chat-dots"></i> Message your software provider</h5>
      <span class="presence<?= $provOn ? ' on' : '' ?>" id="provPresence"><i></i><span><?= e($provOn ? 'Online now' : ($provLabel !== '' ? 'Away · ' . lcfirst($provLabel) : 'Usually answers within the day')) ?></span></span>
    </div>
    <p class="text-muted small mb-3">Questions about your licence, payment or the software — they answer here. You can add a photo or PDF (up to 5 MB).</p>
    <?php if (current_user()): ?>
      <div id="licChat"></div>
      <script src="<?= url('assets/js/licence_chat.js') . '?v=' . filemtime(__DIR__ . '/assets/js/licence_chat.js') ?>"></script>
      <script>
      LicenceChat(document.getElementById('licChat'), {
        url: <?= json_encode(url('licence_chat.php')) ?>, csrf: <?= json_encode(csrf_token()) ?>,
        emptyText: 'No messages yet. Write to your software provider — the answer shows up here.',
        onData: r => {
          if (r.changed) location.reload();   // the key was cancelled or restored meanwhile
          const p = document.getElementById('provPresence');
          if (p && Array.isArray(r.provider)) { p.classList.toggle('on', !!r.provider[0]);
            p.querySelector('span').textContent = r.provider[0] ? 'Online now' : (r.provider[1] ? 'Away · ' + r.provider[1].replace(/^Last seen/, 'last seen') : 'Usually answers within the day'); }
        }
      });
      if (location.hash === '#chat') document.getElementById('chat').scrollIntoView();
      </script>
    <?php else: ?>
      <a class="btn btn-primary" href="<?= url('admin/login.php') ?>"><i class="bi bi-box-arrow-in-right"></i> Sign in to send a message</a>
    <?php endif; ?>
  </div></div>
  <?php endif; ?>
<?= vendor_credit_line() ?>
</main>
</body>
</html>
