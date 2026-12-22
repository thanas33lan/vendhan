<?php
/**
 * Settings → Users → Action → Where signed in: the browsers and phones of one login (includes/signins.php).
 * The admin can sign its browsers out; the app on phones is only listed, never signed out from here.
 */
$PAGE_TITLE = 'Where signed in';
$NAV = 'settings';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/signins.php';
need('settings.users');

$id = (int) get('id');
$who = one("SELECT id, name, username, active FROM users WHERE id = ?", [$id]);
if (!$who) { flash('That login was not found.', 'danger'); redirect('admin/settings/index.php#tu'); }
$own = (int) $who['id'] === (int) $U['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    signins_handle_post((int) $who['id'], $own);
    redirect('admin/settings/signins.php?id=' . (int) $who['id']);
}
?>
<div class="row justify-content-center"><div class="col-lg-10">
  <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('admin/settings/index.php')) ?>#tu"><i class="bi bi-arrow-left"></i> Users</a>
    <h4 class="mb-0 me-auto">Where <?= e($who['name']) ?> is signed in <small class="text-muted fs-6">(<?= e($who['username']) ?>)</small></h4>
    <?php if (!$who['active']): ?><span class="badge bg-secondary">Login switched off</span><?php endif; ?>
  </div>
  <div class="card"><div class="card-body p-4">
    <?= signins_html((int) $who['id'], $own) ?>
  </div></div>
</div></div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
