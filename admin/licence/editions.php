<?php
/**
 * Edition Features — the owner switches features on / off for each edition (licence server only). The choices go to
 * every copy with its next licence check (about every 10 minutes) or message sync (at once after "Send to shops now");
 * a copy that never checks in keeps the built-in defaults (EDITION_FEATURES_OFF). The owner's own site always has all.
 */
$PAGE_TITLE = 'Edition Features';
$NAV = 'editions';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/owner_messages.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Edition Features</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
$eds = array_keys(EDITIONS);
$default = fn(string $f, string $ed) => !in_array($f, EDITION_FEATURES_OFF[$ed] ?? [], true);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $out = [];
    if (post('action') !== 'reset') {
        if (!VOICE_ON && isset(edition_switches()['voice'])) $out['voice'] = edition_switches()['voice'];   // kept for when voice control comes back
        foreach (EDITION_SWITCHES as $f => $label) foreach ($eds as $ed) {
            if ($f === 'voice' && !VOICE_ON) continue;
            $on = !empty($_POST['f'][$f][$ed]);
            if ($on !== $default($f, $ed)) $out[$f][$ed] = $on;   // keep only what differs from the default
        }
    }
    save_setting('edition_switches', $out ? json_encode($out) : '');
    $n = post('push') ? owner_poke() : 0;
    flash(post('action') === 'reset' ? 'Back to the built-in defaults.' : 'Saved.' . (post('push') ? " $n shop(s) took it at once; the others within about 10 minutes." : ' Shops take it within about 10 minutes.'));
    redirect('admin/licence/editions.php');
}
$o = edition_switches();
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-toggles"></i> Edition Features</h4>
</div>
<form method="post" class="card"><div class="card-body">
  <?= csrf_field() ?>
  <p class="text-muted small">Tick what each edition gets. <span class="badge bg-warning text-dark">changed</span> = different from the built-in default. Your own site (<?= e(company_name()) ?>) always has everything.</p>
  <div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Feature</th><?php foreach ($eds as $ed): ?><th class="text-center"><?= e(edition_label($ed)) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach (EDITION_SWITCHES as $f => $label): if ($f === 'voice' && !VOICE_ON) continue; ?>
      <tr><td><?= e($label) ?></td>
      <?php foreach ($eds as $ed): $on = $o[$f][$ed] ?? $default($f, $ed); ?>
        <td class="text-center"><input class="form-check-input" type="checkbox" name="f[<?= e($f) ?>][<?= e($ed) ?>]" value="1" <?= $on ? 'checked' : '' ?>>
          <?php if (isset($o[$f][$ed])): ?><span class="badge bg-warning text-dark ms-1">changed</span><?php endif; ?></td>
      <?php endforeach; ?></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="push" value="1" checked> Send to shops now (shops that are online take it at once)</label>
  <div class="d-flex gap-2"><button class="btn btn-primary" name="action" value="save"><i class="bi bi-check-lg"></i> Save</button>
    <button class="btn btn-outline-secondary" name="action" value="reset" onclick="return confirm('Go back to the built-in defaults for every edition?')">Reset to defaults</button></div>
</div></form>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
