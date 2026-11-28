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

try { $needSetup = (int) scalar("SELECT COUNT(*) FROM users") === 0; } catch (Throwable $e) { $needSetup = true; }
if ($needSetup) redirect('install.php');

$S = licence_state();
if (!$S['locked']) {
    if (!current_user()) redirect('admin/login.php');
    if (!is_admin()) { http_response_code(403); exit('Only the admin can change the licence.'); }
}

$error = null; $ok = null;
$pick = $S['edition'] === 'demo' ? 'professional' : ($S['edition'] === 'professional' ? 'enterprise' : 'enterprise');
$typed = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $S['status'] !== 'server') {
    check_csrf();
    $pick = isset(EDITIONS[post('edition')]) ? post('edition') : 'professional';
    $typed = trim((string) post('licence_key'));
    if ($pick === 'demo') $error = 'Choose Professional or Enterprise and enter its licence key.';
    else {
        [$good, $m] = licence_activate($typed, $pick);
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
    'demo'    => ['Demo version', $S['left'] . ' minute' . ($S['left'] === 1 ? '' : 's') . ' left. Enter a licence key to keep working without limits.', 'warning', 'bi-hourglass-split'],
    'expired' => ['Demo is over', 'The ' . DEMO_MINUTES . '-minute demo has ended, so the site shows "under construction". Enter a licence key to open it again.', 'danger', 'bi-hourglass-bottom'],
    default   => ['Licence invalid', 'The saved licence does not belong to this copy. Enter your licence key again.', 'danger', 'bi-shield-exclamation'],
};
?>
<!doctype html>
<html lang="en" dir="ltr">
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
    <?php if (current_user()): ?><a class="btn btn-light btn-sm ms-auto" href="<?= url(home_path()) ?>"><i class="bi bi-arrow-left"></i> Back to billing</a><?php endif; ?>
  </div>

  <?php foreach ($flash as $f): ?><div class="alert alert-<?= e($f['type']) ?>"><?= $f['msg'] ?></div><?php endforeach; ?>

  <div class="lic-status lic-status-<?= $statusTxt[2] ?> mb-3">
    <span class="lic-status-ico"><i class="bi <?= $statusTxt[3] ?>"></i></span>
    <div class="flex-grow-1"><div class="fw-bold"><?= e($statusTxt[0]) ?></div><div class="small"><?= e($statusTxt[1]) ?></div></div>
    <?php if ($S['status'] === 'demo'): $pct = max(3, (int) round(100 * $S['left'] / DEMO_MINUTES)); ?>
      <div class="lic-timer" style="--p:<?= $pct ?>"><span><?= (int) $S['left'] ?><small>min</small></span></div>
    <?php endif; ?>
  </div>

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
    <h4 class="mb-1"><?= $S['status'] === 'active' ? 'Change edition' : 'Choose your edition' ?></h4>
    <p class="text-muted mb-4">Pick the edition your licence key is for, type the key and press <strong>Activate</strong>.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?>
      <?= edition_cards_html($pick, $typed, $error) ?>
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4">
        <span class="small text-muted"><i class="bi bi-shield-lock"></i> One key = one company. A used key cannot be used again.</span>
        <button class="btn btn-primary btn-lg px-4" data-ed-submit data-key="Activate <i class='bi bi-key'></i>" data-demo="Choose an edition">Activate <i class="bi bi-key"></i></button>
      </div>
    </form>
  <?php endif; ?>
  </div></div>
</main>
</body>
</html>
