<?php
$PAGE_TITLE = 'Settings';
$NAV = 'settings';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/login_directory.php';   // users' sign-in email (V046)
require_once __DIR__ . '/../../includes/owner_messages.php';    // users' photos (V056): users_photo_ready, review_logo_thumb
require_once __DIR__ . '/../../includes/user_profile.php';      // V058: app lock per login, profile / ID card
// page: privilege settings.view (checked by header.php); each tab / action has its own privilege
const SETTINGS_TABS = ['tc' => 'settings.company', 'tm' => 'settings.messages', 'tcat' => 'settings.categories', 'tl' => 'settings.language', 'tu' => 'settings.users'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    need(match ($act) {
        'company', 'signature_remove', 'payqr_remove', 'logo_remove' => 'settings.company',
        'messages' => 'settings.messages',
        'cat_add', 'cat_del' => 'settings.categories',
        'lang_default', 'lang_site', 'lang_custom' => 'settings.language',
        default => 'settings.users',
    });
    if (in_array($act, ['lang_default', 'lang_site', 'lang_custom'], true)) {
        require_once APP_ROOT . '/includes/site.php';
        if ($act === 'lang_default') {
            save_setting('default_lang', isset(LANGS[post('default_lang')]) ? post('default_lang') : 'en');
            flash('Language saved.');
        } else {
            // the shop's own phrases: website text (one box per text) or the free list ("English = Tamil" per line)
            $custom = lang_custom();
            $siteKeys = site_texts();
            if ($act === 'lang_site') {
                $en = (array) ($_POST['en'] ?? []); $ta = (array) ($_POST['ta'] ?? []);
                $builtin = lang_file_phrases();
                foreach ($en as $i => $k) {
                    $k = lang_key((string) $k);
                    if ($k === '' || !in_array($k, $siteKeys, true)) continue;
                    $v = trim(str_replace(["\r", "\n"], ' ', (string) ($ta[$i] ?? '')));
                    if ($v === '' || $v === ($builtin[$k] ?? null)) unset($custom[$k]); else $custom[$k] = mb_substr($v, 0, 2000);
                }
            } else {
                foreach (array_keys($custom) as $k) if (!in_array($k, $siteKeys, true)) unset($custom[$k]);   // the list replaces the old list
                foreach (preg_split('/\R/', (string) post('phrases')) as $line) {
                    if (!str_contains($line, '=')) continue;
                    [$k, $v] = array_map('trim', explode('=', $line, 2));
                    $k = lang_key($k);
                    if ($k !== '' && $v !== '') $custom[$k] = mb_substr($v, 0, 2000);
                }
            }
            ksort($custom);
            save_setting('lang_custom_ta', json_encode($custom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            flash('Tamil text saved.');
        }
        redirect('admin/settings/index.php#tl');
    }
    if ($act === 'company') {
        foreach (['company_name', 'company_address', 'company_phone', 'company_gstin', 'company_state', 'company_state_code',
                  'country_code', 'invoice_prefix', 'quote_prefix', 'invoice_terms', 'bank_details', 'company_email', 'company_tagline'] as $k) {
            save_setting($k, trim(post($k)));
        }
        save_setting('invoice_layout', post('invoice_layout') === 'tally' ? 'tally' : 'modern');   // bill design
        save_setting('invoice_declaration', trim(post('invoice_declaration')));
        save_setting('bill_lang', post('bill_lang') === 'ta' ? 'ta' : 'en');   // PDF bills in Tamil (includes/pdf_lang.php)
        save_setting('send_lang_ask', post('send_lang_ask') ? '1' : '0');      // Send → ask English / தமிழ் (includes/send_lang.php)
        if (serials_ready()) save_setting('serials_all_lines', post('serials_all_lines') ? '1' : '0');   // serial box on every product line
        save_setting('pdf_settings_ts', (string) time());   // invoice PDFs get rebuilt with the new details
        if (post('features_form')) {   // Features: switches + words (includes/business.php); the old kind of shop only gave the defaults
            foreach (array_keys(BIZ_FEATURES) as $fk) save_setting('feat_' . $fk, post('feat_' . $fk) ? '1' : '0');
            foreach (BIZ_WORD_CHOICES as $set => $choices) if (isset($choices[(string) post($set)])) save_setting($set, (string) post($set));
        }
        $msg = 'Company settings saved.';
        $type = 'success';
        // UPI pay QR on bills
        require_once APP_ROOT . '/includes/upi.php';
        $upi = preg_replace('/\s+/', '', (string) post('upi_id'));
        if ($upi === '' || preg_match(UPI_ID_PATTERN, $upi)) {
            save_setting('upi_id', $upi);
        } else {
            $msg = 'Settings saved, but the UPI ID "' . $upi . '" does not look right (it should be like name@okaxis) — not changed.'; $type = 'danger';
        }
        save_setting('upi_name', trim(post('upi_name')));
        $pq = $_FILES['company_payqr'] ?? null;
        if ($pq && ($pq['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $err = save_upload_as_png($pq, PAYQR_FILE, 900);
            if ($err === null) { save_setting('company_payqr', PAYQR_FILE); $msg = 'Company settings and payment QR saved.'; }
            else { $msg = 'Settings saved, but the payment QR was not: ' . $err . '.'; $type = 'danger'; }
        }
        $up = $_FILES['company_logo'] ?? null;
        if ($up && is_uploaded_file($up['tmp_name'] ?? '') && ($up['error'] ?? 1) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($up['name'], PATHINFO_EXTENSION));
            if (!isset(LOGO_TYPES[$ext])) {
                $msg = 'Logo not saved — use a PNG, JPG, WEBP or GIF image.'; $type = 'danger';
            } elseif ($up['size'] > 2 * 1024 * 1024) {
                $msg = 'Logo not saved — file is over 2 MB.'; $type = 'danger';
            } elseif (@getimagesize($up['tmp_name']) === false) {
                $msg = 'Logo not saved — that file is not a valid image.'; $type = 'danger';
            } else {
                $canonical = LOGO_TYPES[$ext];
                delete_company_logo();
                $dest = UPLOADS_REL . '/logo.' . $canonical;
                if (move_uploaded_file($up['tmp_name'], APP_ROOT . '/' . $dest)) {
                    @chmod(APP_ROOT . '/' . $dest, 0644);
                    save_setting('company_logo', $dest);
                    $msg = 'Company settings and logo saved.';
                } else {
                    $msg = 'Settings saved, but the logo could not be written (is assets/uploads writable?).';
                    $type = 'danger';
                }
            }
        } elseif ($up && ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && ($up['error'] ?? 0) !== UPLOAD_ERR_OK) {
            $msg = 'Settings saved, but the logo upload failed (code ' . (int) $up['error'] . ').'; $type = 'danger';
        }
        $sg = $_FILES['company_signature'] ?? null;
        if ($sg && is_uploaded_file($sg['tmp_name'] ?? '') && ($sg['error'] ?? 1) === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($sg['name'], PATHINFO_EXTENSION));
            if (!isset(LOGO_TYPES[$ext]) || $sg['size'] > 2 * 1024 * 1024 || @getimagesize($sg['tmp_name']) === false) {
                $msg = 'Signature not saved — use a PNG/JPG image under 2 MB.'; $type = 'danger';
            } else {
                $old = (string) setting('company_signature', '');
                $dest = UPLOADS_REL . '/signature.' . LOGO_TYPES[$ext];
                if ($old !== '' && $old !== $dest) @unlink(APP_ROOT . '/' . $old);
                if (move_uploaded_file($sg['tmp_name'], APP_ROOT . '/' . $dest)) {
                    @chmod(APP_ROOT . '/' . $dest, 0644);
                    save_setting('company_signature', $dest);
                } else {
                    $msg = 'Settings saved, but the signature could not be written (is assets/uploads writable?).'; $type = 'danger';
                }
            }
        }
        flash($msg, $type);
    } elseif ($act === 'signature_remove') {
        $old = (string) setting('company_signature', '');
        if ($old !== '') @unlink(APP_ROOT . '/' . $old);
        save_setting('company_signature', '');
        flash('Signature removed.');
    } elseif ($act === 'payqr_remove') {
        @unlink(APP_ROOT . '/' . UPLOADS_REL . '/payqr.png');
        save_setting('company_payqr', '');
        save_setting('pdf_settings_ts', (string) time());
        flash('Payment QR removed.');
    } elseif ($act === 'logo_remove') {
        delete_company_logo();
        flash('Logo removed.');
    } elseif ($act === 'messages') {
        foreach (['service_msg_oil', 'service_msg_battery', 'service_msg_tyre', 'service_msg_general', 'due_msg', 'due_msg_ta'] as $k) {
            save_setting($k, trim(post($k)));
        }
        flash('Message templates saved.');
    } elseif ($act === 'cat_add' && trim(post('name')) !== '') {
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [trim(post('name'))]);
        flash('Category added.');
    } elseif ($act === 'cat_del') {
        q("DELETE FROM expense_categories WHERE id = ?", [(int) post('id')]);
        flash('Category removed.');
    } elseif ($act === 'user_add') {
        $un = trim(post('username'));
        $em = users_email_ready() ? login_email_norm((string) post('email')) : '';
        if ($lim = edition_limit_msg('users')) { flash($lim, 'danger'); redirect('admin/settings/index.php#tu'); }   // edition's number of logins
        if ($why = login_email_problem($em)) { flash(e($why), 'danger'); redirect('admin/settings/index.php#tu'); }
        if (strlen($un) >= 3 && strlen(post('password')) >= 4 && !one("SELECT id FROM users WHERE username = ?", [$un])) {
            $role = scalar("SELECT slug FROM roles WHERE slug = ?", [post('role')]) ?: 'staff';
            insert('users', ['name' => trim(post('name')) ?: $un, 'username' => $un,
                'password_hash' => password_hash(post('password'), PASSWORD_DEFAULT), 'role' => $role] + ($em !== '' ? ['email' => $em] : []));
            if ($em !== '') login_dir_sync($em);
            flash('User created.');
        } else flash('Invalid or duplicate username / short password.', 'danger');
    } elseif ($act === 'user_email' && users_email_ready()) {   // V046: sign in with this email (the app finds the shop from it)
        $id = (int) post('id');
        $old = (string) scalar("SELECT email FROM users WHERE id = ?", [$id]);
        $em = login_email_norm((string) post('email'));
        if ($why = login_email_problem($em, $id)) flash(e($why), 'danger');
        else {
            q("UPDATE users SET email = ? WHERE id = ?", [$em !== '' ? $em : null, $id]);
            if ($old !== '' && $old !== $em) login_dir_sync($old);
            if ($em !== '') login_dir_sync($em);
            flash($em !== '' ? 'Email saved — this login can sign in with ' . e($em) . '.' : 'Email removed.');
        }
    } elseif ($act === 'user_parties' && party_scope_ready()) {   // V047: login limited to its own customers / suppliers
        $id = (int) post('id');
        $u2 = one("SELECT id, role, name FROM users WHERE id = ?", [$id]);
        if (!$u2 || $u2['role'] === 'admin') flash('The owner (Admin) always sees everything.', 'danger');
        else {
            q("UPDATE users SET party_scope = ? WHERE id = ?", [post('party_scope') ? 1 : 0, $id]);
            party_set_for_user($id, 'customer', (array) ($_POST['customers'] ?? []));
            party_set_for_user($id, 'supplier', (array) ($_POST['suppliers'] ?? []));
            flash(post('party_scope') ? e($u2['name']) . ' now sees only ' . count(party_ids('customer', $id)) . ' customer(s) and ' . count(party_ids('supplier', $id)) . ' supplier(s).' : e($u2['name']) . ' sees all customers and suppliers.');
        }
    } elseif ($act === 'user_toggle') {
        q("UPDATE users SET active = 1 - active WHERE id = ? AND id <> ?", [(int) post('id'), $U['id']]);
        if (users_email_ready() && ($em = (string) scalar("SELECT email FROM users WHERE id = ?", [(int) post('id')])) !== '') login_dir_sync($em);
        flash('User updated.');
    } elseif ($act === 'user_role') {
        $role = scalar("SELECT slug FROM roles WHERE slug = ?", [post('role')]);
        if ($role && (int) post('id') !== (int) $U['id']) {   // you cannot change your own role (no locking yourself out)
            q("UPDATE users SET role = ? WHERE id = ?", [$role, (int) post('id')]);
            flash('Role changed.');
        } else flash('You cannot change your own role.', 'danger');
    } elseif (($act === 'user_photo' || $act === 'user_photo_del') && users_photo_ready()) {   // V056: the login's photo (app lock screen, reviews)
        $id = (int) post('id');
        if ($act === 'user_photo_del') { q("UPDATE users SET photo = NULL WHERE id = ?", [$id]); flash('Photo removed.'); }
        else {
            $f = $_FILES['photo'] ?? null;
            $small = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && filesize($f['tmp_name']) <= 15 * 1048576)
                ? review_logo_thumb((string) file_get_contents($f['tmp_name']), 256) : null;
            if ($small === null) flash('Choose a photo (JPG, PNG or WebP).', 'danger');
            else { q("UPDATE users SET photo = ? WHERE id = ?", [$small, $id]); flash('Photo saved — it shows on the app\'s lock screen and on this login\'s reviews.'); }
        }
    } elseif (($act === 'user_lock' || $act === 'user_lock_reset') && profile_ready()) {   // V058: the app lock of a login (read by the app on its next call)
        $id = (int) post('id');
        if ($act === 'user_lock_reset') { applock_reset($id); flash('PIN reset — that login\'s phones ask for the password and a new PIN next time.'); }
        else { applock_save($id, (bool) post('required'), (bool) post('bio')); flash('App lock saved.'); }
    } elseif ($act === 'user_pw') {
        if (strlen(post('password')) >= 4) {
            q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash(post('password'), PASSWORD_DEFAULT), (int) post('id')]);
            flash('Password reset.');
        } else flash('Password too short.', 'danger');
    }
    // back to the same tab
    redirect('admin/settings/index.php#' . match (true) { str_starts_with((string) $act, 'user_') => 'tu', str_starts_with((string) $act, 'cat_') => 'tcat', $act === 'messages' => 'tm', default => 'tc' });
}
$tabs = array_filter(SETTINGS_TABS, 'can');

$s = fn($k, $d = '') => e(setting($k, $d));
$cats = all("SELECT * FROM expense_categories ORDER BY name");
$users = all("SELECT * FROM users ORDER BY id");
$PS = party_scope_ready();   // V047: map logins to their customers / suppliers
$psCust = $PS ? all("SELECT id, name, phone FROM customers WHERE active = 1 ORDER BY name") : [];
$psSup = $PS ? all("SELECT id, name FROM suppliers WHERE active = 1 ORDER BY name") : [];
$roles = all("SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role = r.slug) AS n FROM roles r ORDER BY r.is_system DESC, r.name");
$roleName = array_column($roles, 'name', 'slug');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><h4 class="mb-0">Settings</h4>
  <a class="btn btn-outline-primary" href="<?= url('admin/settings/ai_usage.php') ?>"><i class="bi bi-stars"></i> AI usage</a></div>
<?php if (is_admin()): $LS = licence_state(); /* edition + licence of this copy */ ?>
<a class="lic-strip lic-<?= e($LS['edition']) ?> mb-3" href="<?= url('activate.php') ?>">
  <span class="lic-strip-ico"><i class="bi <?= EDITIONS[$LS['edition']][2] ?>"></i></span>
  <span class="flex-grow-1"><span class="fw-semibold d-block"><?= e(edition_label()) ?> edition<?= $LS['status'] === 'server' ? ' · licence server' : '' ?></span>
    <span class="small text-muted"><?= match ($LS['status']) {
        'server' => 'This copy makes the licence keys for every other copy.',
        'active' => 'Licence ' . e(substr($LS['key'], 0, 5) . '…' . substr($LS['key'], -5)) . ($LS['since'] ? ' · since ' . date('d-M-Y', strtotime($LS['since'])) : ''),
        default  => e(demo_badge_text()) . ' — enter a licence key for Professional, Enterprise or Premium.',
    } ?></span></span>
  <span class="btn btn-sm <?= $LS['status'] === 'demo' ? 'btn-primary' : 'btn-light' ?>"><i class="bi bi-key"></i> <?= $LS['edition'] === 'premium' ? 'Licence' : 'Upgrade' ?></span>
</a>
<?php endif; ?>
<?php $first = array_key_first($tabs); $tabLbl = ['tc' => 'Company &amp; Invoice', 'tm' => 'WhatsApp Messages', 'tcat' => 'Expense Categories', 'tl' => 'Language', 'tu' => 'Users &amp; Roles']; ?>
<ul class="nav nav-tabs mb-3" role="tablist">
  <?php foreach ($tabs as $t => $_): ?>
  <li class="nav-item"><button class="nav-link<?= $t === $first ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#<?= $t ?>"><?= $tabLbl[$t] ?></button></li>
  <?php endforeach; ?>
</ul>
<?php if (!$tabs): ?><div class="alert alert-light border">Your role can open Settings but none of its sections. Ask the admin.</div><?php endif; ?>
<div class="tab-content">
  <?php if (isset($tabs['tc'])): ?>
  <div class="tab-pane fade<?= $first === 'tc' ? ' show active' : '' ?>" id="tc">
    <form method="post" enctype="multipart/form-data" class="card" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="company">
      <div class="row g-3">
        <div class="col-12">
          <label class="form-label">Shop Logo <span class="fw-normal text-muted">— printed on invoices, quotations &amp; reports</span></label>
          <div class="d-flex align-items-center gap-3 flex-wrap">
            <?php if ($logoUrl = company_logo_url()): ?>
              <img src="<?= e($logoUrl) ?>" alt="logo" style="height:56px;max-width:190px;object-fit:contain;border:1px solid #e5e7eb;border-radius:6px;padding:4px;background:#fff">
            <?php else: ?>
              <span class="badge bg-secondary">No logo</span>
            <?php endif; ?>
            <input type="file" class="form-control" name="company_logo" accept="image/png,image/jpeg,image/webp,image/gif" style="max-width:320px"
              data-crop="free" data-crop-title="Crop shop logo">
          </div>
          <div class="form-text">PNG (transparent) or JPG recommended. Max 2 MB. You can crop it after choosing. Saved when you press <strong>Save</strong>.</div>
        </div>
        <div class="col-12">
          <label class="form-label">Authorised Signature <span class="fw-normal text-muted">— printed on the GST invoice PDF</span></label>
          <div class="d-flex align-items-center gap-3 flex-wrap">
            <?php $sigRel = (string) setting('company_signature', ''); if ($sigRel !== '' && is_file(APP_ROOT . '/' . $sigRel)): ?>
              <img src="<?= e(url($sigRel) . '?v=' . filemtime(APP_ROOT . '/' . $sigRel)) ?>" alt="signature" style="height:48px;max-width:160px;object-fit:contain;border:1px solid #e5e7eb;border-radius:6px;padding:4px;background:#fff">
            <?php else: ?>
              <span class="badge bg-secondary">No signature</span>
            <?php endif; ?>
            <input type="file" class="form-control" name="company_signature" accept="image/png,image/jpeg" style="max-width:320px"
              data-crop="free" data-crop-title="Crop signature">
          </div>
          <div class="form-text">Transparent PNG works best.</div>
        </div>
        <div class="col-12"><label class="form-label">Features <span class="fw-normal text-muted">(turn on what your business needs)</span></label>
          <input type="hidden" name="features_form" value="1">
          <div class="row g-2">
          <?php foreach (BIZ_FEATURES as $fk => [$flbl, $fhelp]): ?>
            <div class="col-md-4"><div class="form-check form-switch border rounded-3 p-2 ps-5 h-100">
              <input class="form-check-input" type="checkbox" role="switch" name="feat_<?= $fk ?>" id="feat_<?= $fk ?>" value="1" <?= feature_on($fk) ? 'checked' : '' ?>>
              <label class="form-check-label fw-semibold" for="feat_<?= $fk ?>"><?= e($flbl) ?></label>
              <div class="small text-muted"><?= e($fhelp) ?></div></div></div>
          <?php endforeach; ?>
          </div>
          <div class="row g-2 mt-1">
            <div class="col-md-4"><label class="form-label small mb-1">Call the item code</label><select class="form-select form-select-sm" name="word_code">
              <?php foreach (BIZ_WORD_CHOICES['word_code'] as $wk => $ww): ?><option value="<?= $wk ?>" <?= biz_word_choice('word_code') === $wk ? 'selected' : '' ?>><?= e($ww[0]) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label small mb-1">Call the bulk-buyer price</label><select class="form-select form-select-sm" name="word_dealer">
              <?php foreach (BIZ_WORD_CHOICES['word_dealer'] as $wk => $ww): ?><option value="<?= $wk ?>" <?= biz_word_choice('word_dealer') === $wk ? 'selected' : '' ?>><?= e($ww[2]) ?> (<?= e($ww[1]) ?>)</option><?php endforeach; ?></select></div>
          </div>
          <div class="form-text">Only changes what is shown and asked on screen — no data is removed. Turning a feature off hides it; turning it on again shows everything that was saved.</div></div>
        <div class="col-md-6"><label class="form-label">Company Name</label><input class="form-control" name="company_name" value="<?= $s('company_name') ?>"></div>
        <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="company_phone" value="<?= $s('company_phone') ?>"></div>
        <div class="col-md-3"><label class="form-label">GSTIN</label><input class="form-control" name="company_gstin" value="<?= $s('company_gstin') ?>"></div>
        <div class="col-md-6"><label class="form-label">Tagline <span class="fw-normal text-muted">(under the name on the invoice)</span></label><input class="form-control" name="company_tagline" value="<?= $s('company_tagline') ?>"></div>
        <div class="col-md-6"><label class="form-label">Email</label><input type="email" class="form-control" name="company_email" value="<?= $s('company_email') ?>"></div>
        <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="company_address" rows="2"><?= $s('company_address') ?></textarea></div>
        <div class="col-md-4"><label class="form-label">State</label><input class="form-control" name="company_state" value="<?= $s('company_state') ?>"></div>
        <div class="col-md-2"><label class="form-label">State Code</label><input class="form-control" name="company_state_code" value="<?= $s('company_state_code') ?>"></div>
        <div class="col-md-2"><label class="form-label">Country Code</label><input class="form-control" name="country_code" value="<?= $s('country_code', '91') ?>"></div>
        <div class="col-md-2"><label class="form-label">Invoice Prefix</label><input class="form-control" name="invoice_prefix" value="<?= $s('invoice_prefix') ?>"><div class="form-text">GST bills: <?= $s('invoice_prefix') ?><?= e(fin_year_full(today())) ?>/1, /2 …</div></div>
        <div class="col-md-2"><label class="form-label">Quote Prefix</label><input class="form-control" name="quote_prefix" value="<?= $s('quote_prefix') ?>"></div>
<?php require_once APP_ROOT . '/includes/invoice_pdf.php'; $lay = invoice_layout(); ?>
        <div class="col-12"><label class="form-label">Bill design (GST invoice PDF)</label>
          <div class="biz-pick">
            <input type="radio" class="btn-check" name="invoice_layout" id="layTally" value="tally" <?= $lay === 'tally' ? 'checked' : '' ?>>
            <label class="biz-card biz-grocery" for="layTally"><i class="bi bi-table"></i><strong>Classic (Tally style)</strong><small>Ruled table — Sl No, Description of Goods, HSN, GST Rate, Quantity, Rate incl. tax, Rate, per, Amount; discount, CGST, SGST and round off inside the table; HSN tax summary; declaration and bank details.</small></label>
            <input type="radio" class="btn-check" name="invoice_layout" id="layModern" value="modern" <?= $lay === 'modern' ? 'checked' : '' ?>>
            <label class="biz-card biz-spares" for="layModern"><i class="bi bi-palette"></i><strong>Modern (blue)</strong><small>Coloured header, boxes for buyer and details, GST table and totals box.</small></label>
          </div>
          <div class="form-text">Saved bills are re-made in the new design the next time they are opened.</div></div>
        <div class="col-md-6"><label class="form-label">Language for customers (bills, receipts, statements, WhatsApp messages)</label>
          <select class="form-select" name="bill_lang">
            <option value="en" <?= bill_lang() === 'en' ? 'selected' : '' ?>>English</option>
            <option value="ta" <?= bill_lang() === 'ta' ? 'selected' : '' ?> translate="no">தமிழ் (Tamil)</option>
          </select>
          <div class="form-check form-switch mt-2"><input type="checkbox" class="form-check-input" role="switch" name="send_lang_ask" id="sendLangAsk" <?= setting('send_lang_ask', '1') !== '0' ? 'checked' : '' ?>>
            <label class="form-check-label" for="sendLangAsk">Ask English / தமிழ் every time I send something to a customer</label></div>
          <div class="form-text">Saved and printed bills use this language. When sending (WhatsApp bill, receipt picture, statement, due reminder) you can pick the other one for that customer — the Billora app follows the same setting. Labels, totals and amount in words in Tamil. Customer and product names print as typed. Your own Declaration / Terms print as typed — type them in Tamil if you want.</div></div>
        <?php if (serials_ready()): ?>
        <div class="col-12"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="serials_all_lines" id="snAll" <?= serials_all_lines() ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="snAll"><i class="bi bi-upc-scan"></i> Serial number box on every product line</label>
          <div class="form-text">Purchases, bill photos, bills, Quick Bill and purchase returns show the S/N box under every product (optional to fill). Off: only products with "Has serial numbers".</div></div></div>
        <?php endif; ?>
        <div class="col-12"><label class="form-label">Declaration <span class="fw-normal text-muted">(Classic design)</span></label>
          <input class="form-control" name="invoice_declaration" value="<?= $s('invoice_declaration') ?>" placeholder="We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct."></div>
        <div class="col-12"><label class="form-label">Invoice Terms &amp; Conditions</label><textarea class="form-control" name="invoice_terms" rows="2"><?= $s('invoice_terms') ?></textarea></div>
        <div class="col-12"><label class="form-label">Bank Details (shown on invoice)</label><textarea class="form-control" name="bank_details" rows="2"><?= $s('bank_details') ?></textarea></div>
        <div class="col-12"><hr class="my-1"><h6 class="mb-0"><i class="bi bi-qr-code"></i> UPI Scan &amp; Pay <span class="fw-normal text-muted small">— GPay / PhonePe / Paytm QR printed on bills with the amount due</span></h6></div>
        <div class="col-12">
          <label class="form-label">Payment QR Image <span class="fw-normal text-muted">— the QR from your GPay / PhonePe / bank app</span></label>
          <div class="d-flex align-items-center gap-3 flex-wrap">
            <?php require_once APP_ROOT . '/includes/upi.php'; if ($pqUrl = payqr_url()): ?>
              <img src="<?= e($pqUrl) ?>" alt="payment QR" style="width:110px;height:110px;object-fit:contain;border:1px solid #e5e7eb;border-radius:6px;background:#fff">
            <?php else: ?>
              <span class="badge bg-secondary">No QR image</span>
            <?php endif; ?>
            <input type="file" class="form-control" name="company_payqr" accept="image/png,image/jpeg,image/webp" style="max-width:320px"
              data-crop="1" data-crop-title="Crop payment QR — keep only the square code">
          </div>
          <div class="form-text">Take a screenshot of the QR in GPay (Profile → your QR code), choose it here and crop to just the square code.
            When a QR image is uploaded, bills print <strong>this</strong> QR and the amount due next to it (the customer types the amount).</div>
        </div>
        <div class="col-md-5"><label class="form-label">UPI ID</label><input class="form-control" name="upi_id" id="upiId" value="<?= $s('upi_id') ?>" placeholder="e.g. shopname@okaxis" autocomplete="off">
          <div class="form-text">Printed under the QR. Without a QR image, a QR is made from this ID with the amount filled in.</div></div>
        <div class="col-md-4"><label class="form-label">Payee Name <span class="fw-normal text-muted">(optional)</span></label><input class="form-control" name="upi_name" value="<?= $s('upi_name') ?>" placeholder="<?= e(company_name()) ?>">
          <div class="form-text">Name shown in the customer's UPI app.</div></div>
        <div class="col-md-3 text-center">
          <?php if (payqr_abs()): ?>
            <span class="badge bg-success mt-4">Bills use the uploaded QR</span>
          <?php elseif (upi_id() !== ''): ?>
            <img src="<?= e(qr_png_data_uri(upi_pay_uri(1, 'Test payment'), 4)) ?>" alt="UPI QR" style="width:110px;height:110px;border:1px solid #e5e7eb;border-radius:6px">
            <div class="form-text">Generated test QR for ₹1. If GPay refuses it, upload your own QR image above.</div>
          <?php else: ?><span class="badge bg-secondary mt-4">No QR on bills</span><?php endif; ?>
        </div>
      </div>
      <hr><button class="btn btn-primary">Save</button>
    </div></form>
    <?php if ((string) setting('company_signature', '') !== ''): ?>
    <form method="post" class="mt-2 d-inline-block" onsubmit="return confirm('Remove the signature?')">
      <?= csrf_field() ?><input type="hidden" name="action" value="signature_remove">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Remove signature</button>
    </form>
    <?php endif; ?>
    <?php if (payqr_abs()): ?>
    <form method="post" class="mt-2 d-inline-block" onsubmit="return confirm('Remove the payment QR image? Bills will use the QR made from the UPI ID, or none.')">
      <?= csrf_field() ?><input type="hidden" name="action" value="payqr_remove">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Remove payment QR</button>
    </form>
    <?php endif; ?>
    <?php if (company_logo_url()): ?>
    <form method="post" class="mt-2" onsubmit="return confirm('Remove the shop logo?')">
      <?= csrf_field() ?><input type="hidden" name="action" value="logo_remove">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Remove logo</button>
    </form>
    <?php endif; ?>
  </div>

  <?php endif; ?>
<?php if (isset($tabs['tm'])): ?>
  <div class="tab-pane fade<?= $first === 'tm' ? ' show active' : '' ?>" id="tm">
    <form method="post" class="card" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="messages">
      <p class="text-muted small">Placeholders: <code>{name}</code> <code>{vehicle}</code> <code>{due}</code> <code>{company}</code> <code>{phone}</code> <code>{amount}</code></p>
      <div<?= feature_on('vehicles') ? '' : ' class="d-none"' ?>><!-- service reminder texts: kept (and saved) even while the vehicles switch is off -->
      <div class="mb-3"><label class="form-label">Engine Oil reminder</label><textarea class="form-control" name="service_msg_oil" rows="2"><?= $s('service_msg_oil') ?></textarea></div>
      <div class="mb-3"><label class="form-label">Battery reminder</label><textarea class="form-control" name="service_msg_battery" rows="2"><?= $s('service_msg_battery') ?></textarea></div>
      <div class="mb-3"><label class="form-label">Tyre reminder</label><textarea class="form-control" name="service_msg_tyre" rows="2"><?= $s('service_msg_tyre') ?></textarea></div>
      <div class="mb-3"><label class="form-label">General service reminder</label><textarea class="form-control" name="service_msg_general" rows="2"><?= $s('service_msg_general') ?></textarea></div>
      </div>
      <div class="mb-3"><label class="form-label">Payment due reminder</label><textarea class="form-control" name="due_msg" rows="2"><?= $s('due_msg') ?></textarea></div>
      <div class="mb-3"><label class="form-label" translate="no">Payment due reminder — தமிழ்</label><textarea class="form-control" name="due_msg_ta" rows="2" translate="no" placeholder="<?= e(DUE_MSG_TA) ?>"><?= $s('due_msg_ta') ?></textarea>
        <div class="form-text">Sent when you pick தமிழ். Empty = the text shown in grey.</div></div>
      <button class="btn btn-primary">Save</button>
    </div></form>
  </div>

  <?php endif; ?>
<?php if (isset($tabs['tcat'])): ?>
  <div class="tab-pane fade<?= $first === 'tcat' ? ' show active' : '' ?>" id="tcat">
    <div class="card" style="max-width:480px"><div class="card-body">
      <form method="post" class="row g-2 mb-3"><?= csrf_field() ?><input type="hidden" name="action" value="cat_add">
        <div class="col"><input class="form-control" name="name" placeholder="New category" required></div>
        <div class="col-auto"><button class="btn btn-primary">Add</button></div>
      </form>
      <ul class="list-group">
        <?php foreach ($cats as $c): ?>
          <li class="list-group-item d-flex justify-content-between align-items-center"><?= e($c['name']) ?>
            <form method="post" onsubmit="return confirm('Remove?')"><?= csrf_field() ?><input type="hidden" name="action" value="cat_del"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-x"></i></button></form>
          </li>
        <?php endforeach; ?>
      </ul>
    </div></div>
  </div>

  <?php endif; ?>
<?php if (isset($tabs['tl'])):
  require_once APP_ROOT . '/includes/site.php';
  $langCustom = lang_custom(); $langBuiltin = lang_file_phrases(); $siteTexts = site_texts();
  $otherCustom = array_diff_key($langCustom, array_flip($siteTexts));
  $siteMissing = count(array_filter($siteTexts, fn($k) => !isset($langCustom[$k]) && !isset($langBuiltin[$k]))); ?>
  <div class="tab-pane fade<?= $first === 'tl' ? ' show active' : '' ?>" id="tl">
    <form method="post" class="card mb-3" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_default">
      <h6 class="mb-1">Default language</h6>
      <p class="text-muted small mb-2">Used for the website and the admin until a visitor picks a language with the <span translate="no">தமிழ் | EN</span> switch (each browser remembers its own choice).</p>
      <div class="d-flex flex-wrap gap-3 align-items-center">
        <?php foreach (LANGS as $k => $label): ?>
        <div class="form-check mb-0"><input class="form-check-input" type="radio" name="default_lang" id="dl<?= $k ?>" value="<?= $k ?>" <?= setting('default_lang', 'en') === $k ? 'checked' : '' ?>>
          <label class="form-check-label" for="dl<?= $k ?>" translate="no"><?= e($label) ?></label></div>
        <?php endforeach; ?>
        <button class="btn btn-primary btn-sm">Save</button>
      </div>
    </div></form>

    <form method="post" class="card mb-3" style="max-width:1100px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_site">
      <h6 class="mb-1">Your website's text in Tamil</h6>
      <p class="text-muted small mb-2">Every text of your website (Admin → Website). The ready-made texts already have Tamil; texts you wrote yourself need yours —
        until then they show in English. Empty = use the built-in Tamil / English.
        <?php if ($siteMissing): ?><span class="badge bg-warning text-dark"><?= $siteMissing ?> without Tamil</span><?php endif; ?></p>
      <div class="table-responsive"><table class="table table-sm align-middle mb-2">
        <thead><tr><th style="width:45%">English</th><th translate="no">தமிழ்</th></tr></thead>
        <tbody>
        <?php foreach ($siteTexts as $i => $k): $have = $langCustom[$k] ?? ''; $base = $langBuiltin[$k] ?? ''; ?>
          <tr<?= $have === '' && $base === '' ? ' class="table-warning"' : '' ?>>
            <td class="small" style="white-space:normal;min-width:220px" translate="no"><?= e($k) ?><input type="hidden" name="en[<?= $i ?>]" value="<?= e($k) ?>"></td>
            <td style="min-width:260px"><?php $long = mb_strlen($k) > 70; ?>
              <<?= $long ? 'textarea rows="2"' : 'input' ?> class="form-control form-control-sm" name="ta[<?= $i ?>]" lang="ta" translate="no" placeholder="<?= e($base) ?>"<?= $long ? '>' . e($have) . '</textarea>' : ' value="' . e($have) . '">' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <button class="btn btn-primary">Save website Tamil</button>
    </div></form>

    <form method="post" class="card" style="max-width:1100px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_custom">
      <h6 class="mb-1">Change or add Tamil words (admin and website)</h6>
      <p class="text-muted small mb-2">One per line: <code>English = தமிழ்</code>. The English must be the whole text exactly as it shows on the screen in English
        (e.g. <code>Quick Bill = விரைவு பில்</code>). Your lines win over the built-in Tamil (<?= count($langBuiltin) ?> phrases in <code>lang/ta.txt</code>).
        A line with <code>{x}</code> matches any text there: <code>Bill {no} saved. = பில் {no} சேமிக்கப்பட்டது.</code></p>
      <textarea class="form-control font-monospace" name="phrases" rows="8" lang="ta" translate="no" placeholder="Quick Bill = விரைவு பில்"><?php foreach ($otherCustom as $k => $v) echo e($k . ' = ' . $v) . "\n"; ?></textarea>
      <button class="btn btn-primary mt-2">Save words</button>
    </div></form>
  </div>
<?php endif; ?>
<?php if (isset($tabs['tu'])): ?>
  <div class="tab-pane fade<?= $first === 'tu' ? ' show active' : '' ?>" id="tu">
    <?php if (edition_has('privileges')): ?>
    <a class="roles-banner mb-3" href="<?= url('admin/settings/roles.php') ?>">
      <span class="rb-ico"><i class="bi bi-shield-lock"></i></span>
      <span class="flex-grow-1"><span class="fw-semibold d-block">Roles &amp; privileges</span>
        <span class="small">Choose what each role may open and do — page by page, action by action.
          <?= count($roles) ?> role<?= count($roles) === 1 ? '' : 's' ?>: <?= e(implode(', ', array_column($roles, 'name'))) ?></span></span>
      <span class="btn btn-primary btn-sm">Open <i class="bi bi-arrow-right"></i></span>
    </a>
    <?php else: ?>
    <a class="roles-banner roles-banner-locked mb-3" href="<?= url('activate.php') ?>">
      <span class="rb-ico"><i class="bi bi-gem"></i></span>
      <span class="flex-grow-1"><span class="fw-semibold d-block">Roles &amp; privileges — Enterprise edition</span>
        <span class="small">The <?= e(edition_label()) ?> edition uses the built-in Admin and Staff roles<?= ($ul = edition_limit('users')) ? ' and up to ' . $ul . ' login' . ($ul === 1 ? '' : 's') : '' ?>.
          Upgrade to choose what each role may open and do.</span></span>
      <span class="btn btn-outline-primary btn-sm"><i class="bi bi-key"></i> Upgrade</span>
    </a>
    <?php endif; ?>
    <div class="row g-3">
      <div class="col-md-5"><div class="card"><div class="card-header">Add User</div><div class="card-body">
        <form method="post" class="row g-2"><?= csrf_field() ?><input type="hidden" name="action" value="user_add">
          <div class="col-12"><label class="form-label">Full Name</label><input class="form-control" name="name"></div>
          <div class="col-12"><label class="form-label">Username</label><input class="form-control" name="username" required></div>
          <?php if (users_email_ready()): ?><div class="col-12"><label class="form-label">Email <small class="text-muted">(optional — sign in with it, also in the app)</small></label><input class="form-control" type="email" name="email" autocomplete="off"></div><?php endif; ?>
          <div class="col-7"><label class="form-label">Password</label><input class="form-control" name="password" required></div>
          <div class="col-5"><label class="form-label">Role</label><select class="form-select" name="role">
            <?php foreach ($roles as $ro): ?><option value="<?= e($ro['slug']) ?>" <?= $ro['slug'] === 'staff' ? 'selected' : '' ?>><?= e($ro['name']) ?></option><?php endforeach; ?></select></div>
          <div class="col-12"><button class="btn btn-primary w-100">Create</button></div>
        </form>
      </div></div></div>
      <div class="col-md-7"><div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Name</th><th>Username<?= users_email_ready() ? ' / email' : '' ?></th><th>Role</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td class="text-nowrap"><?php if (users_photo_ready()): /* V056: photo — tap it to choose a new one */ ?>
              <form method="post" enctype="multipart/form-data" class="d-inline-block align-middle me-1 m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_photo"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <label class="user-pic" title="<?= !empty($u['photo']) ? 'Change the photo' : 'Add a photo' ?>">
                  <?php if (!empty($u['photo'])): ?><img src="<?= e(url('admin/settings/user_photo.php')) ?>?id=<?= $u['id'] ?>&v=<?= substr(md5((string) $u['photo']), 0, 8) ?>" alt=""><?php else: ?><span><?= e(mb_strtoupper(mb_substr(trim((string) $u['name']) ?: '?', 0, 1))) ?></span><i class="bi bi-camera-fill"></i><?php endif; ?>
                  <input type="file" name="photo" accept="image/*" hidden onchange="this.form.submit()"></label></form><?php endif; ?>
              <?= e($u['name']) ?>
              <?php if (users_photo_ready() && !empty($u['photo'])): ?><form method="post" class="d-inline m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_photo_del"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="btn btn-link btn-sm p-0 ms-1 text-muted small" title="Remove the photo" onclick="return confirm('Remove this photo?')"><i class="bi bi-x-circle"></i></button></form><?php endif; ?>
            </td><td><?= e($u['username']) ?>
              <?php if (users_email_ready()): ?><br><a href="#" class="small <?= $u['email'] ? '' : 'text-muted' ?>" data-bs-toggle="collapse" data-bs-target="#em<?= $u['id'] ?>" title="Sign in with this email"><i class="bi bi-envelope"></i> <?= $u['email'] ? e($u['email']) : 'add email' ?></a>
              <form method="post" class="collapse mt-1" id="em<?= $u['id'] ?>"><?= csrf_field() ?><input type="hidden" name="action" value="user_email"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <div class="input-group input-group-sm"><input class="form-control" type="email" name="email" value="<?= e($u['email'] ?? '') ?>" placeholder="name@example.com"><button class="btn btn-primary">Save</button></div>
                <small class="text-muted">Leave empty to remove. Each email signs in to one shop only.</small></form><?php endif; ?></td>
            <td><?php if ($u['id'] == $U['id']): ?><span class="badge bg-primary" title="You cannot change your own role"><?= e($roleName[$u['role']] ?? $u['role']) ?></span>
              <?php else: ?><form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_role"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <select class="form-select form-select-sm role-pick" name="role" onchange="this.form.submit()" title="Change role">
                  <?php foreach ($roles as $ro): ?><option value="<?= e($ro['slug']) ?>" <?= $ro['slug'] === $u['role'] ? 'selected' : '' ?>><?= e($ro['name']) ?></option><?php endforeach; ?>
                </select></form><?php endif; ?></td>
            <td><?= $u['active'] ? '<span class="text-success">active</span>' : '<span class="text-muted">disabled</span>' ?></td>
            <td class="text-end text-nowrap">
              <?php if ($u['id'] != $U['id']): ?>
              <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="user_toggle"><input type="hidden" name="id" value="<?= $u['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form>
              <?php endif; ?>
              <button class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#pw<?= $u['id'] ?>">Reset PW</button>
              <?php if (profile_ready()): $lk = applock_policy((int) $u['id']); ?>
              <button class="btn btn-sm <?= $lk['required'] ? 'btn-outline-success' : 'btn-outline-warning' ?>" data-bs-toggle="collapse" data-bs-target="#lk<?= $u['id'] ?>" title="Fingerprint / PIN on this login's phones">
                <i class="bi bi-<?= $lk['required'] ? 'lock' : 'unlock' ?>"></i> App lock</button>
              <div class="collapse mt-2 text-start" id="lk<?= $u['id'] ?>">
                <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_lock"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="required" value="1" id="lkR<?= $u['id'] ?>" <?= $lk['required'] ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="lkR<?= $u['id'] ?>">App lock required <span class="text-muted">(off = they may switch it off in the app)</span></label></div>
                  <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="bio" value="1" id="lkB<?= $u['id'] ?>" <?= $lk['bio'] ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="lkB<?= $u['id'] ?>">May unlock with fingerprint <span class="text-muted">(off = PIN only)</span></label></div>
                  <button class="btn btn-sm btn-primary">Save</button>
                </form>
                <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="user_lock_reset"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Reset the app PIN of <?= e(addslashes($u['name'])) ?>? Their phones ask for the password and a new PIN.')"><i class="bi bi-arrow-counterclockwise"></i> Reset PIN</button>
                  <?php if ($lk['reset']): ?><small class="text-muted d-block">Last reset <?= e(date('d-M-Y h:i A', $lk['reset'])) ?></small><?php endif; ?>
                </form>
              </div>
              <?php endif; ?>
              <?php if ($PS && $u['role'] !== 'admin'): $myC = party_ids('customer', (int) $u['id']); $myS = party_ids('supplier', (int) $u['id']); ?>
              <button class="btn btn-sm <?= $u['party_scope'] ? 'btn-warning' : 'btn-outline-secondary' ?>" data-bs-toggle="collapse" data-bs-target="#ps<?= $u['id'] ?>" title="Customers and suppliers this login sees">
                <i class="bi bi-people"></i> <?= $u['party_scope'] ? count($myC) . ' cust · ' . count($myS) . ' sup' : 'Sees all' ?></button>
              <form method="post" class="collapse mt-2 text-start" id="ps<?= $u['id'] ?>"><?= csrf_field() ?><input type="hidden" name="action" value="user_parties"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="party_scope" value="1" id="psOn<?= $u['id'] ?>" <?= $u['party_scope'] ? 'checked' : '' ?>>
                  <label class="form-check-label small" for="psOn<?= $u['id'] ?>">Only their own customers &amp; suppliers <span class="text-muted">(nothing picked = sees none; what they add becomes theirs)</span></label></div>
                <label class="form-label small mb-0">Customers</label>
                <select class="form-select form-select-sm js-search mb-2" name="customers[]" multiple data-placeholder="Pick customers">
                  <?php foreach ($psCust as $pc): ?><option value="<?= $pc['id'] ?>" <?= isset($myC[(int) $pc['id']]) ? 'selected' : '' ?>><?= e($pc['name']) ?><?= $pc['phone'] ? ' · ' . e($pc['phone']) : '' ?></option><?php endforeach; ?></select>
                <label class="form-label small mb-0 mt-2">Suppliers</label>
                <select class="form-select form-select-sm js-search mb-2" name="suppliers[]" multiple data-placeholder="Pick suppliers">
                  <?php foreach ($psSup as $ps): ?><option value="<?= $ps['id'] ?>" <?= isset($myS[(int) $ps['id']]) ? 'selected' : '' ?>><?= e($ps['name']) ?></option><?php endforeach; ?></select>
                <button class="btn btn-sm btn-primary mt-2">Save</button>
              </form>
              <?php endif; ?>
              <form method="post" class="collapse mt-1" id="pw<?= $u['id'] ?>"><?= csrf_field() ?><input type="hidden" name="action" value="user_pw"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <div class="input-group input-group-sm"><input class="form-control" name="password" placeholder="new password"><button class="btn btn-primary">Set</button></div>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div></div></div>
    </div>
  </div>
<?php endif; ?>
</div>
<script>
// open the tab named in the address (#tu after a user change, #tcat …)
window.addEventListener('load', () => { const b = location.hash && document.querySelector('.nav-tabs [data-bs-target="' + location.hash + '"]'); if (b) bootstrap.Tab.getOrCreateInstance(b).show(); });
</script>
<!-- Image crop (logo, signature, payment QR): any <input type="file" data-crop> opens this before upload -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.2/cropper.min.js"></script>
<div class="modal fade" id="cropModal" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title" id="cropTitle">Crop image</h6></div>
    <div class="modal-body p-2 preview-well" style="background:#f3f4f6">
      <div style="height:min(60vh,460px)"><img id="cropImg" alt="" style="display:block;max-width:100%"></div>
    </div>
    <div class="modal-footer py-2 justify-content-between">
      <div class="btn-group">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-crop-act="rotL" title="Rotate left"><i class="bi bi-arrow-counterclockwise"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-crop-act="rotR" title="Rotate right"><i class="bi bi-arrow-clockwise"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-crop-act="zoomIn" title="Zoom in"><i class="bi bi-zoom-in"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-crop-act="zoomOut" title="Zoom out"><i class="bi bi-zoom-out"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-crop-act="reset" title="Reset"><i class="bi bi-arrow-repeat"></i></button>
      </div>
      <div>
        <button type="button" class="btn btn-light" data-crop-act="cancel">Cancel</button>
        <button type="button" class="btn btn-outline-primary" data-crop-act="whole">Use whole image</button>
        <button type="button" class="btn btn-primary" data-crop-act="ok"><i class="bi bi-crop"></i> Crop &amp; use</button>
      </div>
    </div>
  </div></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  if (!window.Cropper || !window.bootstrap) return;            // no cropper (offline): plain upload still works
  const modalEl = document.getElementById('cropModal'), img = document.getElementById('cropImg');
  const modal = new bootstrap.Modal(modalEl);
  let cropper = null, input = null, srcUrl = null, done = false;

  const preview = (inp, file) => {                             // small thumbnail of what will be uploaded
    let p = inp.parentNode.querySelector('.crop-preview');
    if (!p) { p = document.createElement('img'); p.className = 'crop-preview'; p.style.cssText = 'height:56px;max-width:160px;object-fit:contain;border:1px dashed #3a57e8;border-radius:6px;padding:2px;background:#fff'; inp.after(p); }
    p.src = URL.createObjectURL(file); p.title = 'Will be uploaded when you press Save';
  };
  const setFile = (inp, file) => { const dt = new DataTransfer(); dt.items.add(file); inp.files = dt.files; preview(inp, file); };

  document.querySelectorAll('input[type=file][data-crop]').forEach(inp => inp.addEventListener('change', () => {
    const f = inp.files && inp.files[0];
    if (!f || !f.type.startsWith('image/')) return;
    input = inp; done = false;
    inp._original = f;
    document.getElementById('cropTitle').textContent = inp.dataset.cropTitle || 'Crop image';
    if (srcUrl) URL.revokeObjectURL(srcUrl);
    srcUrl = URL.createObjectURL(f);
    img.src = srcUrl;
    modal.show();
  }));
  modalEl.addEventListener('shown.bs.modal', () => {
    const square = input.dataset.crop === '1';
    cropper = new Cropper(img, { aspectRatio: square ? 1 : NaN, viewMode: 1, autoCropArea: square ? 0.8 : 1, background: false, responsive: true });
  });
  modalEl.addEventListener('hidden.bs.modal', () => {
    if (cropper) { cropper.destroy(); cropper = null; }
    if (!done && input) { input.value = ''; const p = input.parentNode.querySelector('.crop-preview'); if (p) p.remove(); }
  });
  modalEl.querySelectorAll('[data-crop-act]').forEach(b => b.addEventListener('click', () => {
    const act = b.dataset.cropAct;
    if (act === 'rotL') cropper.rotate(-90);
    else if (act === 'rotR') cropper.rotate(90);
    else if (act === 'zoomIn') cropper.zoom(0.1);
    else if (act === 'zoomOut') cropper.zoom(-0.1);
    else if (act === 'reset') cropper.reset();
    else if (act === 'cancel') modal.hide();
    else if (act === 'whole') { done = true; preview(input, input._original); modal.hide(); }
    else if (act === 'ok') {
      // output = the cropped area at its real size, only scaled down if bigger than max
      const max = input.dataset.crop === '1' ? 900 : 800, d = cropper.getData(true);
      const k = Math.min(1, max / Math.max(d.width, d.height));
      const canvas = cropper.getCroppedCanvas({ width: Math.round(d.width * k), height: Math.round(d.height * k), imageSmoothingQuality: 'high' });
      canvas.toBlob(blob => {
        const name = (input._original.name || 'image').replace(/\.[^.]+$/, '') + '-cropped.png';
        setFile(input, new File([blob], name, { type: 'image/png' }));
        done = true; modal.hide();
      }, 'image/png');
    }
  }));
});
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
