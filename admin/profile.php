<?php
/**
 * My profile — every login can change its own photo here (V056). A new photo replaces the old one; it is made small
 * (256 px WebP) and nothing else of the file is kept (no location or camera data). It shows on the app's lock screen,
 * in the top bar and on this login's reviews. Admins can change anyone's photo in Settings → Users.
 */
$PAGE_TITLE = 'My profile';
require_once __DIR__ . '/../includes/header.php';
require_once APP_ROOT . '/includes/owner_messages.php';

$ready = users_photo_ready();
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'remove') { q("UPDATE users SET photo = NULL WHERE id = ?", [$U['id']]); flash('Photo removed.'); }
    else {
        $f = $_FILES['photo'] ?? null;
        $small = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && filesize($f['tmp_name']) <= 15 * 1048576)
            ? review_logo_thumb((string) file_get_contents($f['tmp_name']), 256) : null;
        if ($small === null) flash('Choose a photo (JPG, PNG or WebP, up to 15 MB).', 'danger');
        else { q("UPDATE users SET photo = ? WHERE id = ?", [$small, $U['id']]); flash('Photo saved — it replaced the old one.'); }
    }
    redirect('admin/profile.php');
}
$photo = $ready ? user_photo_bytes((int) $U['id']) : null;
?>
<div class="row justify-content-center"><div class="col-md-7 col-lg-5">
  <div class="card"><div class="card-body text-center p-4">
    <?php if (!$ready): ?><div class="alert alert-warning text-start">Photos need the database update (V056).</div><?php endif; ?>
    <div class="profile-pic mx-auto mb-3"><?php if ($photo): ?><img src="<?= e(url('admin/settings/user_photo.php')) ?>?id=<?= (int) $U['id'] ?>&v=<?= substr(md5($photo), 0, 8) ?>" alt="My photo"><?php else: ?><span><?= e(mb_strtoupper(mb_substr(trim((string) $U['name']) ?: '?', 0, 1))) ?></span><?php endif; ?></div>
    <h4 class="mb-0"><?= e($U['name']) ?></h4>
    <div class="text-muted small mb-3"><?= e($U['username']) ?> · <?= e($ROLE_NAME ?? $U['role']) ?></div>
    <?php if ($ready): ?>
    <form method="post" enctype="multipart/form-data" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="upload">
      <label class="btn btn-primary"><i class="bi bi-camera"></i> <?= $photo ? 'Change photo' : 'Add a photo' ?><input type="file" name="photo" accept="image/*" hidden onchange="this.form.submit()"></label></form>
    <?php if ($photo): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><button class="btn btn-outline-secondary" onclick="return confirm('Remove your photo?')"><i class="bi bi-trash"></i> Remove</button></form><?php endif; ?>
    <p class="small text-muted mt-3 mb-0">A new photo replaces the old one. It is made small and nothing else of the picture is kept. It shows on the Billora app's lock screen, here at the top and on your reviews.</p>
    <?php endif; ?>
  </div></div>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
