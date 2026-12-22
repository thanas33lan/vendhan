<?php
/**
 * My profile — every login changes its own photo (V056) and, after V058, its name, date of birth, blood group, phone,
 * address and emergency contact. Each login gets an ID number (<CODE>-<year>-<nnnn>) and a printable ID card with a
 * QR (?card=1). A new photo replaces the old one; it is made small (256 px WebP) and nothing else of the file is kept.
 * Admins change anyone's photo in Settings → Users.
 */
require_once __DIR__ . '/../includes/user_profile.php';

if (isset($_GET['card'])) {   // the ID card on its own page, ready to print (front + back, bank-card size)
    require_once __DIR__ . '/../includes/auth.php';
    require_once __DIR__ . '/../includes/functions.php';
    require_once __DIR__ . '/../includes/upi.php';
    require_once __DIR__ . '/../includes/owner_messages.php';
    $U = require_login();
    $P = profile_get((int) $U['id']);
    $logo = company_logo_url();
    $photo = users_photo_ready() ? user_photo_bytes((int) $U['id']) : null;
    $role = (string) (scalar("SELECT name FROM roles WHERE slug = ?", [$U['role']]) ?: ucfirst((string) $U['role']));
    $qr = qr_png_data_uri("ID: {$P['id_no']}\nName: {$U['name']}\n" . company_name() . ($P['blood_group'] ? "\nBlood: {$P['blood_group']}" : ''), 5);
    $phone = (string) setting('company_phone', '');
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>ID card · <?= e($U['name']) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  @page { size: A4; margin: 15mm; }
  body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; margin: 0; padding: 24px; background: #eef2f7; color: #0f172a; }
  .bar { text-align: center; margin-bottom: 18px; } .bar button { font: inherit; padding: 8px 18px; border-radius: 10px; border: 0; background: #1d4ed8; color: #fff; cursor: pointer; }
  .cards { display: flex; gap: 18px; flex-wrap: wrap; justify-content: center; }
  .idc { width: 85.6mm; height: 54mm; border-radius: 3.5mm; overflow: hidden; position: relative; box-shadow: 0 6px 24px rgba(15, 23, 42, .18); background: #fff;
    -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .front .top { height: 15mm; background: linear-gradient(120deg, #0f172a, #1d4ed8); display: flex; align-items: center; gap: 2.5mm; padding: 0 4mm; color: #fff; }
  .front .top img { height: 9mm; width: 9mm; object-fit: contain; background: #fff; border-radius: 2mm; padding: .6mm; }
  .front .top b { font-size: 3.4mm; line-height: 1.15; } .front .top small { display: block; font-size: 2.3mm; opacity: .8; letter-spacing: .3mm; }
  .front .body { display: flex; gap: 4mm; padding: 3.5mm 4mm; }
  .pic { width: 21mm; height: 25mm; border-radius: 2mm; overflow: hidden; background: linear-gradient(135deg, #2563eb, #7c3aed); color: #fff; display: grid; place-items: center;
    font-size: 10mm; font-weight: 700; flex: none; border: .5mm solid #e2e8f0; }
  .pic img { width: 100%; height: 100%; object-fit: cover; }
  .who { min-width: 0; } .who .n { font-size: 4.2mm; font-weight: 800; line-height: 1.15; } .who .r { font-size: 2.8mm; color: #475569; margin: .6mm 0 2mm; }
  .kv { font-size: 2.6mm; line-height: 1.5; } .kv span { color: #64748b; display: inline-block; width: 13mm; }
  .idno { position: absolute; left: 0; right: 0; bottom: 0; height: 6mm; background: #f1f5f9; display: flex; align-items: center; justify-content: space-between; padding: 0 4mm;
    font-size: 2.7mm; font-weight: 700; letter-spacing: .25mm; } .blood { color: #dc2626; }
  .back { padding: 4mm; box-sizing: border-box; display: flex; gap: 4mm; }
  .back .qr { width: 24mm; flex: none; text-align: center; font-size: 2.2mm; color: #64748b; } .back .qr img { width: 24mm; height: 24mm; image-rendering: pixelated; }
  .back .kv { font-size: 2.6mm; } .back .kv div { margin-bottom: 1.2mm; } .back .kv b { display: block; color: #64748b; font-size: 2.2mm; font-weight: 600; text-transform: uppercase; letter-spacing: .2mm; }
  .back .found { position: absolute; left: 4mm; right: 4mm; bottom: 3mm; font-size: 2.2mm; color: #475569; border-top: .3mm solid #e2e8f0; padding-top: 1.5mm; }
  @media print { body { background: #fff; padding: 0; } .bar { display: none; } .idc { box-shadow: none; border: .2mm solid #cbd5e1; } }
</style></head><body>
<div class="bar"><button onclick="print()">🖨 Print ID card</button></div>
<div class="cards">
  <div class="idc front">
    <div class="top"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php endif; ?><div><b><?= e(company_name()) ?></b><small>STAFF IDENTITY CARD</small></div></div>
    <div class="body">
      <div class="pic"><?php if ($photo): ?><img src="data:image/webp;base64,<?= base64_encode($photo) ?>" alt=""><?php else: ?><?= e(mb_strtoupper(mb_substr(trim((string) $U['name']) ?: '?', 0, 1))) ?><?php endif; ?></div>
      <div class="who"><div class="n"><?= e($U['name']) ?></div><div class="r"><?= e($role) ?></div>
        <div class="kv"><?php if ($P['dob']): ?><div><span>Born</span><?= e(date('d-M-Y', strtotime($P['dob']))) ?></div><?php endif; ?>
          <?php if ($P['phone']): ?><div><span>Phone</span><?= e($P['phone']) ?></div><?php endif; ?></div></div>
    </div>
    <div class="idno"><span>ID <?= e($P['id_no'] ?: '—') ?></span><?php if ($P['blood_group']): ?><span class="blood">🩸 <?= e($P['blood_group']) ?></span><?php endif; ?></div>
  </div>
  <div class="idc back">
    <div class="qr"><img src="<?= e($qr) ?>" alt="QR"><div><?= e($P['id_no']) ?></div></div>
    <div class="kv">
      <?php if ($P['emergency_contact']): ?><div><b>Emergency contact</b><?= e($P['emergency_contact']) ?></div><?php endif; ?>
      <?php if ($P['address']): ?><div><b>Address</b><?= e($P['address']) ?></div><?php endif; ?>
      <?php if ($P['blood_group']): ?><div><b>Blood group</b><?= e($P['blood_group']) ?></div><?php endif; ?>
    </div>
    <div class="found">If found, please return to <b><?= e(company_name()) ?></b><?= $phone ? ' · ' . e($phone) : '' ?></div>
  </div>
</div>
</body></html><?php
    exit;
}

$PAGE_TITLE = 'My profile';
require_once __DIR__ . '/../includes/header.php';
require_once APP_ROOT . '/includes/owner_messages.php';

require_once APP_ROOT . '/includes/start_page.php';

$ready = users_photo_ready();
require_once APP_ROOT . '/includes/signins.php';   // where I am signed in
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if (signins_handle_post((int) $U['id'], true)) redirect('admin/profile.php#signins');
    if ($act === 'profile') {
        try { profile_save((int) $U['id'], $_POST); flash('Profile saved.'); }
        catch (RuntimeException $e) { flash($e->getMessage(), 'danger'); }
    } elseif ($act === 'start_page') { start_page_save((string) post('start_page'), (int) $U['id']); flash('Start page saved. It opens the next time you sign in.'); }
    elseif ($ready && $act === 'remove') { q("UPDATE users SET photo = NULL WHERE id = ?", [$U['id']]); flash('Photo removed.'); }
    elseif ($ready) {
        $f = $_FILES['photo'] ?? null;
        $small = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && filesize($f['tmp_name']) <= 15 * 1048576)
            ? review_logo_thumb((string) file_get_contents($f['tmp_name']), 256, true) : null;
        if ($small === null) flash('Choose a photo (JPG, PNG or WebP, up to 15 MB).', 'danger');
        else { q("UPDATE users SET photo = ? WHERE id = ?", [$small, $U['id']]); flash('Photo saved — it replaced the old one.'); }
    }
    redirect('admin/profile.php');
}
$photo = $ready ? user_photo_bytes((int) $U['id']) : null;
$me = one("SELECT name FROM users WHERE id = ?", [$U['id']]);
$P = profile_get((int) $U['id']);
$pr = profile_ready();
?>
<script src="<?= url('assets/js/photo_crop.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/photo_crop.js') ?>"></script>
<div class="row justify-content-center g-3"><div class="col-md-5 col-lg-4">
  <div class="card h-100"><div class="card-body text-center p-4">
    <?php if (!$ready): ?><div class="alert alert-warning text-start">Photos need the database update (V056).</div><?php endif; ?>
    <div class="profile-pic mx-auto mb-3"><?php if ($photo): ?><img src="<?= e(url('admin/settings/user_photo.php')) ?>?id=<?= (int) $U['id'] ?>&v=<?= substr(md5($photo), 0, 8) ?>" alt="My photo"><?php else: ?><span><?= e(mb_strtoupper(mb_substr(trim((string) $me['name']) ?: '?', 0, 1))) ?></span><?php endif; ?></div>
    <h4 class="mb-0"><?= e($me['name']) ?></h4>
    <div class="text-muted small mb-1"><?= e($U['username']) ?> · <?= e($ROLE_NAME ?? $U['role']) ?></div>
    <?php if ($pr && $P['id_no']): ?><div class="mb-3"><span class="badge bg-primary fs-6">ID <?= e($P['id_no']) ?></span><?php if ($P['blood_group']): ?> <span class="badge bg-danger fs-6">🩸 <?= e($P['blood_group']) ?></span><?php endif; ?></div><?php endif; ?>
    <?php if ($ready): ?>
    <form method="post" enctype="multipart/form-data" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="upload">
      <label class="btn btn-primary"><i class="bi bi-camera"></i> <?= $photo ? 'Change photo' : 'Add a photo' ?><input type="file" name="photo" accept="image/*" hidden data-square></label></form>
    <?php if ($photo): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><button class="btn btn-outline-secondary" onclick="return confirm('Remove your photo?')"><i class="bi bi-trash"></i> Remove</button></form><?php endif; ?>
    <?php endif; ?>
    <?php if ($pr): ?><div class="mt-3"><a class="btn btn-outline-primary" href="<?= e(url('admin/profile.php')) ?>?card=1" target="_blank" rel="noopener"><i class="bi bi-person-badge"></i> ID card · print</a></div><?php endif; ?>
    <p class="small text-muted mt-3 mb-0">You crop the photo to a square before it is saved. A new photo replaces the old one. It is made small and nothing else of the picture is kept. It shows on the Billora app's lock screen, here at the top, on your ID card and on your reviews.</p>
  </div></div>
</div>
<div class="col-md-7 col-lg-5">
  <div class="card h-100"><div class="card-body p-4">
    <h5 class="mb-3"><i class="bi bi-person-vcard"></i> My details</h5>
    <?php if (!$pr): ?><div class="alert alert-warning small">Date of birth, blood group and the ID card need the database update (V058). Your name can be changed now.</div><?php endif; ?>
    <form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="profile">
      <div class="col-12"><label class="form-label">Name</label><input class="form-control" name="name" required maxlength="100" value="<?= e($me['name']) ?>"></div>
      <?php if ($pr): ?>
      <div class="col-sm-6"><label class="form-label">Date of birth</label><input class="form-control" type="date" name="dob" value="<?= e($P['dob']) ?>" max="<?= date('Y-m-d') ?>"></div>
      <div class="col-sm-6"><label class="form-label">Blood group</label><select class="form-select" name="blood_group"><option value="">—</option>
        <?php foreach (BLOOD_GROUPS as $g): ?><option <?= $P['blood_group'] === $g ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-6"><label class="form-label">Phone</label><input class="form-control" name="phone" inputmode="tel" maxlength="15" value="<?= e($P['phone']) ?>"></div>
      <div class="col-sm-6"><label class="form-label">Emergency contact <small class="text-muted">(name · phone)</small></label><input class="form-control" name="emergency_contact" maxlength="120" value="<?= e($P['emergency_contact']) ?>"></div>
      <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2" maxlength="255"><?= e($P['address']) ?></textarea></div>
      <?php endif; ?>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check2"></i> Save</button></div>
    </form>
  </div></div>
</div>
<?php if (!is_route_user()): /* where this login starts after signing in (includes/start_page.php) */ ?>
<div class="col-md-12 col-lg-9">
  <div class="card"><div class="card-body p-4">
    <form method="post" class="d-flex flex-wrap align-items-center gap-3 m-0"><?= csrf_field() ?><input type="hidden" name="action" value="start_page">
      <div class="me-auto"><h5 class="mb-1"><i class="bi bi-house-door"></i> Start page</h5>
        <p class="small text-muted mb-0">The page that opens after you sign in on the website.</p></div>
      <?php $sd = start_page_key(); ?>
      <select class="form-select w-auto" name="start_page" aria-label="Start page" onchange="this.form.submit()"><?= start_page_options(start_page_key((int) $U['id']), $sd !== '' && start_page_allowed($sd) ? 'As the shop' : 'Automatic', true) ?></select>
      <noscript><button class="btn btn-primary">Save</button></noscript>
    </form>
  </div></div>
</div>
<?php endif; ?>
<div class="col-md-12 col-lg-9" id="signins">
  <div class="card"><div class="card-body p-4">
    <h5 class="mb-1"><i class="bi bi-shield-check"></i> Where you are signed in</h5>
    <p class="small text-muted mb-3">If you see a browser you do not know, sign it out and get a new password (Forgot password on the sign-in page, or ask your admin).</p>
    <?= signins_html((int) $U['id'], true) ?>
  </div></div>
</div>
<?php if (count(langs_menu()) > 1): /* the language of the screens — moved here from the top bar */ ?>
<div class="col-md-12 col-lg-9">
  <div class="card"><div class="card-body p-4 d-flex flex-wrap align-items-center gap-3">
    <div class="me-auto"><h5 class="mb-1"><i class="bi bi-translate"></i> Language</h5>
      <p class="small text-muted mb-0">The language of the screens in this browser. The shop's default language is set by the admin in Settings → Languages.</p></div>
    <?= lang_switch_html('nav-lang') ?>
  </div></div>
</div>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
