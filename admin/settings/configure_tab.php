<?php
/** Settings → Configure (part of index.php). Values come by assets/js/configure.js from configure.php. */
if (!function_exists('licence_manager_allowed') || !licence_manager_allowed()) { http_response_code(404); exit; }
require_once APP_ROOT . '/includes/site_config.php';
$cfgPage = ['url' => url('admin/settings/configure.php'), 'csrf' => csrf_token(), 'sections' => []];
foreach (CFG_KEYS as $k => [$title, $icon, $help, $keys]) {
    if (!VOICE_ON) $keys = array_filter($keys, fn($n) => !str_starts_with($n, 'VOICE_'), ARRAY_FILTER_USE_KEY);   // includes/licence.php
    $cfgPage['sections'][] = ['id' => $k, 'title' => $title, 'icon' => $icon, 'help' => $help,
        'keys' => array_map(fn($n, $x) => ['key' => $n, 'label' => $x[0], 'type' => $x[1], 'help' => $x[2]], array_keys($keys), $keys)];
}
?>
  <div class="tab-pane fade<?= $first === 'tcfg' ? ' show active' : '' ?>" id="tcfg" style="max-width:820px">
    <style>
      #tcfg [hidden] { display: none !important; }
      #tcfg .cfg-sec > summary { display: flex; align-items: center; gap: .65rem; padding: .85rem 1rem; cursor: pointer; list-style: none; font-weight: 600; }
      #tcfg .cfg-sec > summary::-webkit-details-marker { display: none; }
      #tcfg .cfg-pm { width: 1.6rem; height: 1.6rem; flex: none; display: grid; place-items: center; border: 1px solid var(--bs-border-color); border-radius: .35rem; color: var(--bs-primary); }
      #tcfg .cfg-sec .bi-dash-lg, #tcfg .cfg-sec[open] .bi-plus-lg.pm { display: none; } #tcfg .cfg-sec[open] .bi-dash-lg.pm { display: block; }
      #tcfg .cfg-row .bi-dash-lg { display: inline-block; }
      #tcfg .cfg-row { padding: .75rem 0; border-top: 1px solid var(--bs-border-color); }
      #tcfg .cfg-row code { font-size: .75rem; color: var(--bs-secondary-color); overflow-wrap: anywhere; }
      #tcfg .cfg-row.gone .input-group, #tcfg .cfg-row.gone .form-text { opacity: .45; }
      #tcfg .cfg-cmd { overflow-wrap: anywhere; }
    </style>
    <div class="card mb-3"><div class="card-body">
      <h6 class="mb-1"><i class="bi bi-sliders2"></i> Configure all websites</h6>
      <p class="text-muted small mb-3">Keys, email, passwords, SSH and FTP of every server. Only the <strong><?= e(LICENCE_ADMIN_USER) ?></strong> login sees this tab; the other websites do not have it.</p>
      <label class="form-label" for="cfgSite">Server</label>
      <div class="d-flex flex-wrap gap-2">
        <select class="form-select flex-grow-1 w-auto" id="cfgSite"></select>
        <button type="button" class="btn btn-outline-primary" id="cfgAdd"><i class="bi bi-plus-lg"></i> Add server</button>
        <button type="button" class="btn btn-outline-danger" id="cfgRemove" hidden><i class="bi bi-dash-lg"></i> Remove server</button>
      </div>
      <form class="row g-2 align-items-end mt-2" id="cfgUnlock" hidden>
        <div class="col-sm"><label class="form-label" for="cfgPw">Your password</label>
          <input type="password" class="form-control" id="cfgPw" autocomplete="current-password" required>
          </div>
        <div class="col-sm-auto"><button class="btn btn-primary"><i class="bi bi-unlock"></i> Unlock for 10 minutes</button></div>
        <div class="form-text">The password you sign in with. Until then you can look, but not change anything or see a secret.</div>
      </form>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-3" id="cfgOpen" hidden>
        <span class="text-success"><i class="bi bi-unlock"></i> Unlocked — <span id="cfgLeft"></span></span>
        <button type="button" class="btn btn-sm btn-light" id="cfgLock">Lock now</button></div>
    </div></div>
    <div class="alert py-2" id="cfgMsg" role="status" hidden></div>
    <div id="cfgBody"></div>
  </div>
  <script type="application/json" id="cfgData"><?= json_encode($cfgPage, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
  <script src="<?= url('assets/js/configure.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/configure.js') ?>" defer></script>
