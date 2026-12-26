<?php
$PAGE_TITLE = 'Settings';
$NAV = 'settings';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/login_directory.php';   // users' sign-in email (V046)
require_once __DIR__ . '/../../includes/owner_messages.php';    // users' photos (V056): users_photo_ready, review_logo_thumb
require_once __DIR__ . '/../../includes/start_page.php';        // the page a login opens after signing in
require_once __DIR__ . '/../../includes/user_profile.php';      // V058: app lock per login, profile / ID card
// page: privilege settings.view (checked by header.php); each tab / action has its own privilege
const SETTINGS_TABS = ['tc' => 'settings.company', 'tapp' => 'settings.company', 'tm' => 'settings.messages', 'tcat' => 'settings.categories', 'tl' => 'settings.language', 'tu' => 'settings.users', 'troute' => 'route.settings'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    need(match ($act) {
        'company', 'signature_remove', 'payqr_remove', 'logo_remove', 'app_settings' => 'settings.company',
        'messages' => 'settings.messages',
        'route_settings' => 'route.settings',
        'cat_add', 'cat_del' => 'settings.categories',
        'lang_default', 'lang_site', 'lang_custom', 'lang_on', 'lang_build' => 'settings.language',
        default => 'settings.users',
    });
    if ($act === 'lang_build') {   // one step of making a language's words (the page calls it again until done)
        while (ob_get_level()) ob_end_clean();   // the layout is already in the buffer (includes/header.php)
        header('Content-Type: application/json; charset=utf-8');
        @set_time_limit(120);
        $r = lang_pack_step((string) post('code'));
        exit(json_encode(['ok' => empty($r['error'])] + $r, JSON_UNESCAPED_UNICODE));
    }
    if (in_array($act, ['lang_default', 'lang_site', 'lang_custom', 'lang_on'], true)) {
        require_once APP_ROOT . '/includes/site.php';
        $wc = (string) post('code');   // the language whose words are changed
        if ($act === 'lang_on') {   // the shop's languages: add / remove one
            $on = langs_on();
            $c = (string) post('lang');
            if (post('do') === 'add' && lang_known($c) && $c !== 'en') $on[] = $c;
            if (post('do') === 'remove') $on = array_values(array_diff($on, [$c]));
            langs_on_save($on);
            flash(post('do') === 'add' ? e(lang_name($c)) . ' added — its words are being made below.' : e(lang_name($c)) . ' removed (its words are kept on the server).');
            redirect('admin/settings/index.php' . (post('do') === 'add' ? '?build=' . rawurlencode($c) : '') . '#tl');
        } elseif ($act === 'lang_default') {
            save_setting('default_lang', isset(langs_menu()[post('default_lang')]) ? post('default_lang') : 'en');
            langs_main_save([(string) post('main1'), (string) post('main2')]);   // the two languages shown as buttons everywhere
            flash('Languages saved.');
        } elseif (!lang_known($wc) || $wc === 'en') {
            flash('Choose a language.', 'danger');
        } else {
            // the shop's own phrases: website text (one box per text) or the free list ("English = translation" per line)
            $custom = lang_custom($wc);
            $siteKeys = site_texts();
            if ($act === 'lang_site') {
                $en = (array) ($_POST['en'] ?? []); $ta = (array) ($_POST['ta'] ?? []);
                $builtin = $wc === 'ta' ? lang_file_phrases() + lang_pack('ta') : lang_pack($wc);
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
            save_setting(lang_custom_key($wc), json_encode($custom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            flash(e(lang_name($wc)) . ' words saved.');
        }
        redirect('admin/settings/index.php' . ($wc !== '' ? '?words=' . rawurlencode($wc) : '') . '#tl');
    }
    if ($act === 'app_settings') {   // the App tab: what the Billora app shows (read by the app on its next refresh)
        save_setting('gst_on', post('gst_on') ? '1' : '0');   // GST billing (app + new bills on the website): off = cash bills only
        flash('App settings saved — phones pick them up the next time the app is opened.');
        redirect('admin/settings/index.php#tapp');
    }
    if ($act === 'route_settings' && route_ready()) {   // V061: Settings → Route collection
        $errs = [];
        foreach (ROUTE_SETTINGS as $k => [$label, $def]) {
            $v = trim((string) post($k, $def));
            if ($k === 'route_auto_end') { if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) { $errs[] = $label; continue; } }
            elseif ($k === 'route_rank_weights') {
                $w = array_map('intval', array_map('trim', explode(',', $v)));
                if (count($w) !== 4 || min($w) < 0 || array_sum($w) !== 100) { $errs[] = __('Rank weights must be four numbers that add up to 100'); continue; }
                $v = implode(',', $w);
            } else { if (!ctype_digit($v) || (int) $v < 1) { $errs[] = $label; continue; } }
            save_setting($k, $v);
        }
        if (rc_money_ready()) save_setting('route_receipt_auto', post('route_receipt_auto') ? '1' : '0');   // V063
        flash($errs ? __('Saved, except: {list}', ['list' => e(implode(' · ', $errs))]) : __('Route collection settings saved.'), $errs ? 'warning' : 'success');
        redirect('admin/settings/index.php#troute');
    }
    if ($act === 'company') {
        foreach (['company_name', 'company_address', 'company_phone', 'company_gstin', 'company_state', 'company_state_code',
                  'country_code', 'invoice_prefix', 'quote_prefix', 'invoice_terms', 'bank_details', 'company_email', 'company_tagline'] as $k) {
            save_setting($k, trim(post($k)));
        }
        require_once APP_ROOT . '/includes/doc_designs.php';
        foreach (['bill', 'receipt', 'wa'] as $dk) if ((string) post('design_' . $dk) !== '') design_save($dk, (string) post('design_' . $dk));   // Designs
        save_setting('invoice_declaration', trim(post('invoice_declaration')));
        save_setting('bill_lang', lang_customer_ok((string) post('bill_lang')));   // PDF bills in the shop's language (includes/pdf_lang.php)
        save_setting('send_lang_ask', post('send_lang_ask') ? '1' : '0');      // Send → ask English / தமிழ் (includes/send_lang.php)
        if (serials_ready()) save_setting('serials_all_lines', post('serials_all_lines') ? '1' : '0');   // serial box on every product line
        if (post('warranty_shown')) save_setting('warranty_on', post('warranty_on') ? '1' : '0');   // warranty claims and their customer pages (V075)
        if (serials_ready()) save_setting('serials_imei', post('serials_imei') ? '1' : '0');   // mobile phone shop: serial / IMEI numbers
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
        if (isset($_POST['upi_ids']) && ($badU = upi_ids_save((string) post('upi_ids')))) { $msg = 'Settings saved, but these UPI IDs do not look right: ' . implode(', ', $badU) . '.'; $type = 'danger'; }
        if (isset($_POST['payqr_amount'])) save_setting('payqr_amount', post('payqr_amount') === '1' ? '1' : '0');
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
        require_once APP_ROOT . '/includes/send_lang.php';
        foreach (array_merge(['service_msg_oil', 'service_msg_battery', 'service_msg_tyre', 'service_msg_general', 'due_msg'], array_keys(lang_due_msg_keys())) as $k) {
            if (isset($_POST[$k])) save_setting($k, trim(post($k)));   // service texts are not on the page while vehicles are off
        }
        require_once APP_ROOT . '/includes/wa_messages.php';
        if (is_array($_POST['wm'] ?? null)) wa_msg_save($_POST['wm']);   // each message on / off, its parts, own line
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
        $why = match (true) {
            !preg_match('/^[A-Za-z0-9._@-]{3,50}$/', $un) => 'Username: 3 to 50 letters or numbers (. _ - @ allowed), no spaces.',
            (bool) one("SELECT id FROM users WHERE username = ?", [$un]) => 'Username "' . $un . '" is already taken — choose another.',
            mb_strlen(trim(post('name'))) > 100 => 'Name is too long — 100 characters at most.',
            default => password_problem((string) post('password'), $un),
        };
        if ($why === null) {
            $role = scalar("SELECT slug FROM roles WHERE slug = ?", [post('role')]) ?: 'staff';
            $newId = insert('users', ['name' => trim(post('name')) ?: $un, 'username' => $un,
                'password_hash' => password_hash(post('password'), PASSWORD_DEFAULT), 'role' => $role] + ($em !== '' ? ['email' => $em] : []));
            route_user_assigned($newId);   // V061: a route role sees only its routes' customers
            if ($em !== '') login_dir_sync($em);
            flash('User created.');
        } else flash(e($why), 'danger');
    } elseif ($act === 'user_edit') {   // Action → Edit: name, username, email and role in one go (nothing is saved when one of them is wrong)
        $id = (int) post('id');
        $old = one("SELECT * FROM users WHERE id = ?", [$id]);
        $name = mb_substr(trim((string) post('name')), 0, 100); $un = mb_substr(trim((string) post('username')), 0, 50);
        $em = users_email_ready() ? login_email_norm((string) post('email')) : '';
        $role = $id === (int) $U['id'] ? null : scalar("SELECT slug FROM roles WHERE slug = ?", [post('role')]);   // your own role stays
        $why = !$old ? 'Login not found.' : ($name === '' ? 'Enter the name.' : (strlen($un) < 3 ? 'The username needs at least 3 letters.'
             : (one("SELECT id FROM users WHERE username = ? AND id <> ?", [$un, $id]) ? 'That username is taken — choose another.' : (users_email_ready() ? login_email_problem($em, $id) : null))));
        if ($why) flash(e($why), 'danger');
        else {
            $set = ['name' => $name, 'username' => $un] + (users_email_ready() ? ['email' => $em !== '' ? $em : null] : []) + ($role ? ['role' => $role] : []);
            update('users', $set, 'id = :id', ['id' => $id]);
            if (isset($_POST['start_page'])) start_page_save((string) post('start_page'), $id);
            if ($role && $role !== $old['role']) route_user_assigned($id);   // V061: a route role sees only its routes' customers
            if (users_email_ready() && $em !== (string) $old['email']) { if ((string) $old['email'] !== '') login_dir_sync((string) $old['email']); if ($em !== '') login_dir_sync($em); }
            flash('Login saved.');
        }
    } elseif ($act === 'start_page') {   // the whole shop's start page after signing in
        start_page_save((string) post('start_page'));
        flash('Start page saved. Logins with their own choice keep it.');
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
            $routeUser = is_route_user($u2);   // V061: customers come from the routes; always limited
            q("UPDATE users SET party_scope = ? WHERE id = ?", [post('party_scope') || $routeUser ? 1 : 0, $id]);
            // ids come as one field each ("3,8,12"); a field that was not sent leaves that list as it is
            require_once APP_ROOT . '/includes/assign_list.php';
            if (!$routeUser && isset($_POST['customers'])) party_set_for_user($id, 'customer', assign_ids($_POST['customers']));
            if (isset($_POST['suppliers'])) party_set_for_user($id, 'supplier', assign_ids($_POST['suppliers']));
            if (item_scope_ready()) item_scope_set($id, (bool) post('item_scope'), isset($_POST['items']) ? assign_ids($_POST['items']) : null);   // V060: own products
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
            route_user_assigned((int) post('id'));   // V061: a route role sees only its routes' customers
            flash('Role changed.');
        } else flash('You cannot change your own role.', 'danger');
    } elseif (($act === 'user_photo' || $act === 'user_photo_del') && users_photo_ready()) {   // V056: the login's photo (app lock screen, reviews)
        $id = (int) post('id');
        if ($act === 'user_photo_del') { q("UPDATE users SET photo = NULL WHERE id = ?", [$id]); flash('Photo removed.'); }
        else {
            $f = $_FILES['photo'] ?? null;
            $small = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && filesize($f['tmp_name']) <= 15 * 1048576)
                ? review_logo_thumb((string) file_get_contents($f['tmp_name']), 256, true) : null;
            if ($small === null) flash('Choose a photo (JPG, PNG or WebP).', 'danger');
            else { q("UPDATE users SET photo = ? WHERE id = ?", [$small, $id]); flash('Photo saved — it shows on the app\'s lock screen and on this login\'s reviews.'); }
        }
    } elseif (($act === 'user_lock' || $act === 'user_lock_reset') && profile_ready()) {   // V058: the app lock of a login (read by the app on its next call)
        $id = (int) post('id');
        if ($act === 'user_lock_reset') { applock_reset($id); flash('PIN reset — that login\'s phones ask for the password and a new PIN next time.'); }
        else { applock_save($id, (bool) post('required'), (bool) post('bio')); flash('App lock saved.'); }
    } elseif ($act === 'user_pw') {
        $pu = one("SELECT id, username FROM users WHERE id = ?", [(int) post('id')]);
        if (!$pu) flash('That login was not found.', 'danger');
        elseif ($why = password_problem((string) post('password'), (string) $pu['username'])) flash(e($why), 'danger');
        else {
            q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash(post('password'), PASSWORD_DEFAULT), (int) $pu['id']]);
            user_sign_out_browsers((int) $pu['id']);   // browsers with the old password are signed out; the app on phones stays signed in
            flash('Password reset. ' . e($pu['username']) . ' is signed out of the website on every browser and signs in there with the new password. The app on phones stays signed in.');
        }
    }
    // back to the same tab
    redirect('admin/settings/index.php#' . match (true) { str_starts_with((string) $act, 'user_') => 'tu', str_starts_with((string) $act, 'cat_') => 'tcat', $act === 'messages' => 'tm', default => 'tc' });
}
$tabs = array_filter(SETTINGS_TABS, 'can');
if (!route_ready()) unset($tabs['troute']);   // until migration V061
if (licence_manager_allowed()) $tabs['tcfg'] = true;   // Configure: every site's config, SSH and FTP (owner on the licence server only)

$s = fn($k, $d = '') => e(setting($k, $d));
$cats = all("SELECT * FROM expense_categories ORDER BY name");
$users = all("SELECT * FROM users ORDER BY id");
$PS = party_scope_ready();   // V047: map logins to their customers / suppliers
$IS = item_scope_ready();   // V060: also their own products
$roles = all("SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role = r.slug) AS n FROM roles r ORDER BY r.is_system DESC, r.name");
$roleName = array_column($roles, 'name', 'slug');
$roleId = array_column($roles, 'id', 'slug');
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
<?php $first = array_key_first($tabs); $tabLbl = ['tc' => 'Company &amp; Invoice', 'tapp' => '<i class="bi bi-phone"></i> App', 'tm' => 'WhatsApp Messages', 'tcat' => 'Expense Categories', 'tl' => 'Language', 'tu' => 'Users &amp; Roles', 'troute' => '<i class="bi bi-signpost-split"></i> Route collection', 'tcfg' => '<i class="bi bi-sliders2"></i> Configure']; ?>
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
<?php require_once APP_ROOT . '/includes/doc_designs.php';
      foreach (['bill' => ['Bill design (GST invoice PDF)', 'Saved bills are re-made in the new design the next time they are opened.'],
                'receipt' => ['Receipt design (80 mm)', 'For the receipt PDF and printing from the browser. A Bluetooth printer in the app prints the ordinary receipt.'],
                'wa' => ['WhatsApp receipt picture', 'The picture the app sends for a bill or a payment. It can also be changed while sending.']] as $dk => [$dt, $dh]): ?>
        <div class="col-12"><label class="form-label"><?= e($dt) ?></label>
          <div class="dz-row">
            <?php foreach (design_list($dk) as $dz): ?>
            <input type="radio" class="btn-check" name="design_<?= $dk ?>" id="dz-<?= $dk . '-' . $dz['key'] ?>" value="<?= $dz['key'] ?>" <?= $dz['on'] ? 'checked' : '' ?> <?= $dz['locked'] ? 'disabled' : '' ?>>
            <label class="dz <?= $dz['locked'] ? 'is-locked' : '' ?>" for="dz-<?= $dk . '-' . $dz['key'] ?>" title="<?= e($dz['about']) ?>"><?php if ($dz['img']): ?><img src="<?= e($dz['img']) ?>" alt="" loading="lazy"><?php endif; ?>
              <strong><?= e($dz['name']) ?></strong><?php if ($dz['locked']): ?><small class="dz-l"><i class="bi bi-lock-fill"></i> <?= $dz['level'] > 1 ? 'Premium' : 'Enterprise' ?></small><?php else: ?><small><?= e($dz['about']) ?></small><?php endif; ?></label>
            <?php endforeach; ?>
          </div>
          <div class="form-text"><?= e($dh) ?></div></div>
<?php endforeach; ?>
        <div class="col-md-6"><label class="form-label">Language for customers (bills, receipts, statements, WhatsApp messages)</label>
          <select class="form-select js-search" name="bill_lang" translate="no">
            <?php foreach (langs_menu() as $lc => $ln): ?><option value="<?= e($lc) ?>" <?= bill_lang() === $lc ? 'selected' : '' ?>><?= e($ln) ?><?= $lc !== 'en' ? ' (' . e(lang_name_en($lc)) . ')' : '' ?></option><?php endforeach; ?>
          </select>
          <div class="form-check form-switch mt-2"><input type="checkbox" class="form-check-input" role="switch" name="send_lang_ask" id="sendLangAsk" <?= setting('send_lang_ask', '1') !== '0' ? 'checked' : '' ?>>
            <label class="form-check-label" for="sendLangAsk">Ask the language every time I send something to a customer</label></div>
          <div class="form-text">Saved and printed bills use this language. When sending (WhatsApp bill, receipt picture, statement, due reminder) you can pick another of your languages for that customer — the Billora app follows the same setting. Labels, totals and amount in words in that language. Customer and product names print as typed. Your own Declaration / Terms print as typed — type them in your language if you want. Add languages in Settings → Language.</div></div>
        <?php if (serials_ready()): ?>
        <div class="col-12"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="serials_all_lines" id="snAll" <?= serials_all_lines() ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="snAll"><i class="bi bi-upc-scan"></i> Serial number box on every product line</label>
          <div class="form-text">Purchases, bill photos, bills, Quick Bill and purchase returns show the S/N box under every product (optional to fill). Off: only products with "Has serial numbers".</div></div></div>
        <div class="col-12"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="serials_imei" id="snImei" <?= serials_imei() ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="snImei"><i class="bi bi-phone"></i> Mobile phones: IMEI numbers</label>
          <div class="form-text">For a mobile phone shop. Serial numbers are called "Serial / IMEI numbers" everywhere (website and app), bills print "IMEI:", and a photo of the phone box or label finds the IMEI numbers (15 digits, check digit tested) for you to confirm before they are added.</div></div></div>
        <?php require_once __DIR__ . '/../../includes/service_jobs.php'; if (service_ready()): ?>
        <div class="col-12"><input type="hidden" name="warranty_shown" value="1"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="warranty_on" id="warOn" <?= warranty_on() ? 'checked' : '' ?>>
          <label class="form-check-label fw-semibold" for="warOn"><i class="bi bi-shield-check"></i> Warranty claims</label>
          <div class="form-text">Take in products under warranty, note which serial number went to the company or distributor and what came back. Your website gets two pages for customers: claim a warranty, and track it with a code. Set the warranty months on each product (Edit product).</div></div></div>
        <?php endif; ?>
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
            Billora reads it and prints the same QR with the amount due already in it.</div>
          <?php if (payqr_abs() && payqr_uri() !== ''): ?><div class="form-check form-switch mt-2"><input type="hidden" name="payqr_amount" value="0">
            <input class="form-check-input" type="checkbox" role="switch" name="payqr_amount" value="1" id="payqrAmt" <?= setting('payqr_amount', '1') !== '0' ? 'checked' : '' ?>>
            <label class="form-check-label" for="payqrAmt">Put the amount in the QR on bills and reminders</label>
            <div class="form-text">Off: bills print the picture as it is and the customer types the amount.</div></div><?php endif; ?>
        </div>
        <div class="col-md-5"><label class="form-label">UPI ID</label><input class="form-control" name="upi_id" id="upiId" value="<?= $s('upi_id') ?>" placeholder="e.g. shopname@okaxis" autocomplete="off">
          <div class="form-text">Used when there is no QR image: a QR is made from this ID with the amount filled in.</div></div>
        <div class="col-md-4"><label class="form-label">Payee Name <span class="fw-normal text-muted">(optional)</span></label><input class="form-control" name="upi_name" value="<?= $s('upi_name') ?>" placeholder="<?= e(company_name()) ?>">
          <div class="form-text">Name shown in the customer's UPI app.</div></div>
        <div class="col-md-9 order-last"><label class="form-label">Other UPI IDs <span class="fw-normal text-muted">(optional, one per line)</span></label><textarea class="form-control" name="upi_ids" rows="2" placeholder="shop2@okbizaxis"><?= $s('upi_ids') ?></textarea>
          <div class="form-text">When a QR is sent from the app, it asks which UPI ID gets the money.</div></div>
        <div class="col-md-3 text-center">
          <?php if (payqr_abs()): ?>
            <?php if (payqr_as_picture()): ?><span class="badge bg-success mt-4">Bills use the uploaded QR</span>
            <?php else: ?><img src="<?= e(qr_png_data_uri(upi_pay_uri(1, 'Test payment'), 4)) ?>" alt="UPI QR" style="width:110px;height:110px;border:1px solid #e5e7eb;border-radius:6px">
            <div class="form-text">Your QR with ₹1 in it. Scan it with another phone to try.</div><?php endif; ?>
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
<?php if (isset($tabs['tapp'])): ?>
  <div class="tab-pane fade<?= $first === 'tapp' ? ' show active' : '' ?>" id="tapp">
    <form method="post" class="card mb-3" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="app_settings">
      <h6 class="mb-1"><i class="bi bi-phone"></i> Billora app</h6>
      <p class="text-muted small mb-3">What the app shows on every phone of this shop. Phones pick up a change the next time the app is opened.</p>
      <div class="form-check form-switch"><input type="checkbox" class="form-check-input" role="switch" name="gst_on" id="gstOn" <?= gst_on() ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="gstOn">GST billing</label></div>
      <div class="form-text mt-0 mb-3">Off: the app makes cash bills only — no GST bill, no HSN codes and no GST rates on its screens — and new bills on the website are cash bills. Bills already saved stay as they are.</div>
      <button class="btn btn-primary">Save</button>
    </div></form>
    <div class="card" style="max-width:820px"><div class="card-body">
      <h6 class="mb-1">Get the app</h6>
      <p class="text-muted small mb-2">Android: download and install Billora, then sign in with this shop's website address, your username and password.</p>
      <a class="btn btn-outline-primary btn-sm" href="https://codewemedia.com/downloads/billora" target="_blank" rel="noopener"><i class="bi bi-download"></i> Download Billora for Android</a>
      <p class="text-muted small mb-0 mt-3">App lock (PIN / fingerprint) for each login: <?= isset($tabs['tu']) ? '<a href="#tu" onclick="bootstrap.Tab.getOrCreateInstance(document.querySelector(\'[data-bs-target=&quot;#tu&quot;]\')).show();return false">Users &amp; Roles</a>' : 'Users &amp; Roles' ?> → the login → App lock.</p>
    </div></div>
  </div>
<?php endif; ?>
<?php if (isset($tabs['tcfg'])) require __DIR__ . '/configure_tab.php'; ?>
<?php if (isset($tabs['troute'])): ?>
  <div class="tab-pane fade<?= $first === 'troute' ? ' show active' : '' ?>" id="troute">
    <form method="post" class="card" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="route_settings">
      <h6 class="mb-1"><i class="bi bi-signpost-split"></i> Route collection</h6>
      <p class="text-muted small mb-3">How the app works for route users: check-in, check-out, tracking and rank. Phones pick up a change the next time the app is opened.</p>
      <div class="row g-3">
        <?php foreach (ROUTE_SETTINGS as $k => [$label, $def, $unit]): $isTime = $k === 'route_auto_end'; $isW = $k === 'route_rank_weights'; ?>
        <div class="<?= $isW ? 'col-12' : 'col-sm-6' ?>"><label class="form-label small mb-1" for="rs_<?= $k ?>"><?= e($label) ?></label>
          <div class="input-group input-group-sm">
            <input class="form-control" id="rs_<?= $k ?>" name="<?= $k ?>" value="<?= e(route_setting($k)) ?>" required
              <?= $isTime ? 'type="time"' : ($isW ? 'pattern="\\d+,\\d+,\\d+,\\d+" inputmode="numeric"' : 'type="number" min="1" step="1" inputmode="numeric"') ?>>
            <?php if ($unit): ?><span class="input-group-text"><?= e($unit) ?></span><?php endif; ?>
          </div>
          <?php if ($isW): ?><div class="form-text">Four numbers that add up to 100. Default <?= e($def) ?>.</div><?php endif; ?></div>
        <?php endforeach; ?>
      </div>
      <?php if (rc_money_ready()): ?>
      <div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" role="switch" id="rs_receipt" name="route_receipt_auto" value="1"<?= setting('route_receipt_auto', '1') === '1' ? ' checked' : '' ?>>
        <label class="form-check-label" for="rs_receipt">Open the WhatsApp receipt as soon as a collection is verified</label>
        <div class="form-text">Off: a "Send receipt" button appears after verifying, to send with one tap.</div></div>
      <?php endif; ?>
      <button class="btn btn-primary mt-3">Save</button>
    </div></form>
  </div>
<?php endif; ?>
<?php if (isset($tabs['tm'])): ?>
  <div class="tab-pane fade<?= $first === 'tm' ? ' show active' : '' ?>" id="tm">
    <form method="post" style="max-width:1080px"><?= csrf_field() ?><input type="hidden" name="action" value="messages">
      <?php require_once APP_ROOT . '/includes/wa_messages.php'; ?>
      <p class="text-muted">Choose what is sent on WhatsApp. Open a message, tick Share with text, and choose what to write in it.</p>
      <div class="form-check form-switch mb-3"><input type="hidden" name="wm[zeros]" value="0"><input class="form-check-input" type="checkbox" role="switch" name="wm[zeros]" value="1" id="wm_zeros" <?= wa_zeros() ? 'checked' : '' ?>><label class="form-check-label" for="wm_zeros">Write .00 after amounts</label> <span class="text-muted small">Off: 2,500 · On: 2,500.00</span></div>
      <div class="form-check form-switch mb-3"><input type="hidden" name="wm[direct]" value="0"><input class="form-check-input" type="checkbox" role="switch" name="wm[direct]" value="1" id="wm_direct" <?= wa_direct() ? 'checked' : '' ?>><label class="form-check-label" for="wm_direct">App: open the customer's chat</label> <span class="text-muted small">For bills and payment receipts. Off: you choose the contact in WhatsApp.</span></div>
      <?php require_once APP_ROOT . '/includes/send_lang.php'; $wmForm = wa_msg_form(); ?>
      <ul class="nav nav-pills flex-wrap gap-1 mb-3" id="wmTabs" role="tablist"><?php foreach ($wmForm as $i => $k): ?>
        <li class="nav-item" role="presentation"><button type="button" class="nav-link py-1 px-3<?= $i ? '' : ' active' ?>" role="tab" data-bs-toggle="pill" data-bs-target="#wmp_<?= $k['key'] ?>"><?= e($k['title']) ?><i class="bi bi-slash-circle ms-1 small js-wmno<?= $k['on'] ? ' d-none' : '' ?>" title="Without text"></i></button></li>
      <?php endforeach; ?></ul>
      <div class="tab-content">
      <?php foreach ($wmForm as $i => $k): $n = 'wm[' . $k['key'] . ']'; ?>
        <div class="tab-pane<?= $i ? '' : ' show active' ?>" id="wmp_<?= $k['key'] ?>" role="tabpanel"><div class="card mb-3"><div class="card-body">
          <h6 class="mb-0"><?= e($k['title']) ?></h6><div class="small text-muted mb-2"><?= e($k['about']) ?></div>
          <div class="form-check"><input type="hidden" name="<?= $n ?>[on]" value="0"><input class="form-check-input js-wm" type="checkbox" name="<?= $n ?>[on]" value="1" id="wm_<?= $k['key'] ?>" <?= $k['on'] ? 'checked' : '' ?>>
            <label class="form-check-label fw-semibold" for="wm_<?= $k['key'] ?>">Share with text</label></div>
          <p class="small text-muted mt-2 mb-0 js-wmoff<?= $k['on'] ? ' d-none' : '' ?>">Off: the picture or PDF goes alone, without a text.</p>
          <div class="js-wmbody<?= $k['on'] ? '' : ' d-none' ?>"><div class="row g-3 mt-0">
            <div class="col-lg-7">
            <?php if ($k['parts']): ?><div class="small fw-semibold mb-1">What to write in it</div>
            <div class="row row-cols-sm-2 g-1 mb-3"><?php foreach ($k['parts'] as $p): $pid = 'wm_' . $k['key'] . '_' . $p['key']; ?>
              <div class="col"><div class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= $n ?>[p][<?= $p['key'] ?>]" value="1" id="<?= $pid ?>" <?= $p['on'] ? 'checked' : '' ?>><label class="form-check-label" for="<?= $pid ?>"><?= e($p['label']) ?></label></div></div>
            <?php endforeach; ?></div><?php endif; ?>
            <?php if ($k['key'] === 'reminder' || $k['key'] === 'service'): ?>
              <p class="text-muted small mb-2">Placeholders: <code>{name}</code> <?php if ($k['key'] === 'service'): ?><code>{vehicle}</code> <code>{due}</code> <?php else: ?><code>{amount}</code> <?php endif; ?><code>{company}</code> <code>{phone}</code></p>
            <?php endif; ?>
            <?php if ($k['key'] === 'service') foreach (['oil' => 'Engine Oil reminder', 'battery' => 'Battery reminder', 'tyre' => 'Tyre reminder', 'general' => 'General service reminder'] as $sk => $sl): ?>
              <div class="mb-3"><label class="form-label"><?= $sl ?></label><textarea class="form-control" name="service_msg_<?= $sk ?>" rows="2"><?= $s('service_msg_' . $sk) ?></textarea></div>
            <?php endforeach; ?>
            <?php if ($k['key'] === 'reminder'): ?>
              <div class="mb-3"><label class="form-label">Payment due reminder</label><textarea class="form-control" name="due_msg" rows="2"><?= $s('due_msg') ?></textarea></div>
              <?php foreach (lang_due_msg_keys() as $dk => [$dl, $dph]): ?>
              <div class="mb-3"><label class="form-label" translate="no"><?= e($dl) ?></label><textarea class="form-control" name="<?= e($dk) ?>" rows="2" translate="no" placeholder="<?= e($dph) ?>"><?= $s($dk) ?></textarea>
                <div class="form-text">Sent when you pick this language. Empty = the text shown in grey.</div></div>
              <?php endforeach; ?>
            <?php endif; ?>
            <label class="form-label small mb-1" for="wmf_<?= $k['key'] ?>">Your own line at the end (optional)</label>
            <textarea class="form-control form-control-sm" rows="2" maxlength="500" name="<?= $n ?>[foot]" id="wmf_<?= $k['key'] ?>" translate="no"><?= e($k['foot']) ?></textarea>
            </div>
            <div class="col-lg-5"><div class="small fw-semibold mb-1">Example, as saved</div><pre class="border rounded p-2 mb-0 small" style="white-space:pre-wrap;font-family:inherit" translate="no"><?= e($k['sample']) ?></pre></div>
          </div></div>
        </div></div></div>
      <?php endforeach; ?>
      </div>
      <button class="btn btn-primary">Save</button>
      <script>
      document.querySelectorAll('.js-wm').forEach(c => c.addEventListener('change', () => {
        const b = c.closest('.card-body'), t = document.querySelector('#wmTabs [data-bs-target="#' + c.closest('.tab-pane').id + '"]');
        b.querySelector('.js-wmbody').classList.toggle('d-none', !c.checked); b.querySelector('.js-wmoff').classList.toggle('d-none', c.checked); t.querySelector('.js-wmno').classList.toggle('d-none', c.checked);
      }));
      // after Save: the same message is open again
      document.querySelectorAll('#wmTabs button').forEach(b => b.addEventListener('shown.bs.tab', () => sessionStorage.setItem('wmTab', b.dataset.bsTarget)));
      window.addEventListener('load', () => { const b = document.querySelector('#wmTabs [data-bs-target="' + (sessionStorage.getItem('wmTab') || '#') + '"]'); if (b) bootstrap.Tab.getOrCreateInstance(b).show(); });
      </script>
    </form>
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
  $langsOn = langs_on();
  $wc = (string) (get('words') ?: ($langsOn[0] ?? ''));          // the language whose own words are shown
  if (!in_array($wc, $langsOn, true)) $wc = $langsOn[0] ?? '';
  $langCustom = $wc !== '' ? lang_custom($wc) : []; $langBuiltin = $wc === 'ta' ? lang_file_phrases() + lang_pack('ta') : ($wc !== '' ? lang_pack($wc) : []);
  $siteTexts = site_texts();
  $otherCustom = array_diff_key($langCustom, array_flip($siteTexts));
  $siteMissing = count(array_filter($siteTexts, fn($k) => !isset($langCustom[$k]) && !isset($langBuiltin[$k])));
  $buildNow = (string) get('build'); ?>
  <div class="tab-pane fade<?= $first === 'tl' ? ' show active' : '' ?>" id="tl">
    <div class="card mb-3" style="max-width:820px"><div class="card-body">
      <h6 class="mb-1">Your languages</h6>
      <p class="text-muted small mb-2">The website, the admin, the Billora app and what you send to customers (bills, receipts, statements, WhatsApp) can be in any of these.
        English is always there. A new language gets its words from the AI once (a minute or two) — you can change any word below.</p>
      <div class="list-group mb-3" id="langList">
        <div class="list-group-item d-flex align-items-center gap-2"><span class="fw-semibold flex-grow-1" translate="no">English</span><span class="badge bg-light text-dark border">always</span></div>
        <?php foreach ($langsOn as $lc): $st = lang_pack_status($lc); ?>
        <div class="list-group-item d-flex flex-wrap align-items-center gap-2" data-lang-row="<?= e($lc) ?>">
          <span class="fw-semibold" translate="no"><?= e(lang_name($lc)) ?></span><span class="text-muted small"><?= e(lang_name_en($lc)) ?></span>
          <span class="flex-grow-1"></span>
          <span class="small lang-pct <?= $st['ready'] ? 'text-success' : 'text-warning' ?>"><?= $st['ready'] ? '<i class="bi bi-check-circle"></i> ready' : $st['pct'] . '% of the words' ?></span>
          <?php if (!$st['ready']): ?><button type="button" class="btn btn-sm btn-primary" data-lang-build="<?= e($lc) ?>"><i class="bi bi-stars"></i> Make the words</button><?php endif; ?>
          <form method="post" class="m-0" onsubmit="return confirm('Remove <?= e(addslashes(lang_name_en($lc))) ?> from your languages?')"><?= csrf_field() ?><input type="hidden" name="action" value="lang_on"><input type="hidden" name="do" value="remove"><input type="hidden" name="lang" value="<?= e($lc) ?>">
            <button class="btn btn-sm btn-outline-danger" title="Remove"><i class="bi bi-x"></i></button></form>
          <div class="progress w-100 d-none" style="height:6px"><div class="progress-bar" style="width:<?= $st['pct'] ?>%"></div></div>
        </div>
        <?php endforeach; ?>
      </div>
      <form method="post" class="d-flex flex-wrap gap-2 align-items-center"><?= csrf_field() ?><input type="hidden" name="action" value="lang_on"><input type="hidden" name="do" value="add">
        <select class="form-select js-search" name="lang" style="max-width:320px" data-placeholder="Add a language…" translate="no" required>
          <option value=""></option>
          <?php foreach (WORLD_LANGS as $lc => [$len, $lown]): if ($lc === 'en' || in_array($lc, $langsOn, true)) continue; ?>
          <option value="<?= e($lc) ?>"><?= e($lown) ?> — <?= e($len) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-primary"><i class="bi bi-plus-lg"></i> Add language</button>
      </form>
    </div></div>

    <?php if (count(langs_menu()) > 1): $lm = langs_main(); $dl = (string) setting('default_lang', 'en'); ?>
    <form method="post" class="card mb-3" style="max-width:820px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_default">
      <h6 class="mb-1">Main languages</h6>
      <p class="text-muted small mb-2">Up to two languages shown as buttons wherever a language is chosen: Send on WhatsApp,
        receipts and due reminders. Your other languages are in a search list next to them.
        With none chosen, only the search list shows.</p>
      <div class="row g-2 mb-3" translate="no">
        <?php foreach (['main1' => 'First', 'main2' => 'Second'] as $nm => $lb): $sel = $lm[$nm === 'main1' ? 0 : 1] ?? ''; ?>
        <div class="col-sm-5"><label class="form-label small mb-1" translate="yes"><?= $lb ?> main language</label>
          <select class="form-select js-search" name="<?= $nm ?>" data-placeholder="None">
            <option value="">— None —</option>
            <?php foreach (langs_menu() as $k => $label): ?><option value="<?= e($k) ?>" <?= $sel === $k ? 'selected' : '' ?>><?= e($label) ?><?= $k !== 'en' ? ' — ' . e(lang_name_en($k)) : '' ?></option><?php endforeach; ?>
          </select></div>
        <?php endforeach; ?>
      </div>
      <h6 class="mb-1">Default language</h6>
      <p class="text-muted small mb-2">The language of the website and the admin, and of the app until someone picks another one on their phone.</p>
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <select class="form-select js-search" name="default_lang" style="max-width:320px" translate="no">
          <?php foreach (langs_menu() as $k => $label): ?><option value="<?= e($k) ?>" <?= $dl === $k ? 'selected' : '' ?>><?= e($label) ?><?= $k !== 'en' ? ' — ' . e(lang_name_en($k)) : '' ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-primary">Save</button>
      </div>
    </div></form>
    <?php endif; ?>

    <?php if ($wc !== ''): ?>
    <?php if (count($langsOn) > 1): ?>
    <div class="mb-2 d-flex flex-wrap gap-1 align-items-center"><span class="small text-muted me-1">Change the words of:</span>
      <?php foreach ($langsOn as $lc): ?><a class="btn btn-sm <?= $lc === $wc ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= url('admin/settings/index.php?words=' . rawurlencode($lc)) ?>#tl" translate="no"><?= e(lang_name($lc)) ?></a><?php endforeach; ?></div>
    <?php endif; ?>
    <form method="post" class="card mb-3" style="max-width:1100px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_site"><input type="hidden" name="code" value="<?= e($wc) ?>">
      <h6 class="mb-1">Your website's text in <span translate="no"><?= e(lang_name($wc)) ?></span></h6>
      <p class="text-muted small mb-2">Every text of your website (Admin → Website). Texts you wrote yourself need your words — until then they show in English.
        Empty = use the built-in words / English.
        <?php if ($siteMissing): ?><span class="badge bg-warning text-dark"><?= $siteMissing ?> without <?= e(lang_name_en($wc)) ?></span><?php endif; ?></p>
      <div class="table-responsive"><table class="table table-sm align-middle mb-2">
        <thead><tr><th style="width:45%">English</th><th translate="no"><?= e(lang_name($wc)) ?></th></tr></thead>
        <tbody>
        <?php foreach ($siteTexts as $i => $k): $have = $langCustom[$k] ?? ''; $base = $langBuiltin[$k] ?? ''; ?>
          <tr<?= $have === '' && $base === '' ? ' class="table-warning"' : '' ?>>
            <td class="small" style="white-space:normal;min-width:220px" translate="no"><?= e($k) ?><input type="hidden" name="en[<?= $i ?>]" value="<?= e($k) ?>"></td>
            <td style="min-width:260px"><?php $long = mb_strlen($k) > 70; ?>
              <<?= $long ? 'textarea rows="2"' : 'input' ?> class="form-control form-control-sm" name="ta[<?= $i ?>]" lang="<?= e($wc) ?>" dir="<?= e(lang_dir($wc)) ?>" translate="no" placeholder="<?= e($base) ?>"<?= $long ? '>' . e($have) . '</textarea>' : ' value="' . e($have) . '">' ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <button class="btn btn-primary">Save website <span translate="no"><?= e(lang_name($wc)) ?></span></button>
    </div></form>

    <form method="post" class="card" style="max-width:1100px"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="lang_custom"><input type="hidden" name="code" value="<?= e($wc) ?>">
      <h6 class="mb-1">Change or add <span translate="no"><?= e(lang_name($wc)) ?></span> words (admin, app and website)</h6>
      <p class="text-muted small mb-2">One per line: <code>English = <?= e(lang_name($wc)) ?></code>. The English must be the whole text exactly as it shows on the screen in English
        (e.g. <code>Quick Bill = <?= e($langBuiltin['Quick Bill'] ?? '…') ?></code>). Your lines win over the built-in words (<?= count($langBuiltin) ?> phrases).
        A line with <code>{x}</code> matches any text there: <code>Bill {no} saved. = …</code></p>
      <textarea class="form-control font-monospace" name="phrases" rows="8" lang="<?= e($wc) ?>" translate="no" placeholder="Quick Bill = <?= e($langBuiltin['Quick Bill'] ?? '') ?>"><?php foreach ($otherCustom as $k => $v) echo e($k . ' = ' . $v) . "\n"; ?></textarea>
      <button class="btn btn-primary mt-2">Save words</button>
    </div></form>
    <?php endif; ?>
  </div>
<script>
// "Make the words": one step at a time until the language is ready (includes/lang_world.php lang_pack_step)
(function () {
  const csrf = document.querySelector('#tl input[name="_csrf"], #tl input[name="csrf"]');
  async function build(code, btn) {
    const row = document.querySelector('[data-lang-row="' + code + '"]'); if (!row) return;
    const bar = row.querySelector('.progress'), pct = row.querySelector('.lang-pct');
    if (btn) btn.disabled = true; bar.classList.remove('d-none');
    for (let tries = 0; tries < 200; tries++) {
      const fd = new FormData(); fd.append('action', 'lang_build'); fd.append('code', code); if (csrf) fd.append(csrf.name, csrf.value);
      let r;
      try { r = await (await fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })).json(); }
      catch (e) { r = { ok: false, error: 'No answer from the server' }; }
      if (r.pct !== undefined) { bar.firstElementChild.style.width = r.pct + '%'; pct.textContent = r.ready ? 'ready' : r.pct + '% of the words'; }
      if (r.ready) { pct.className = 'small lang-pct text-success'; pct.innerHTML = '<i class="bi bi-check-circle"></i> ready'; if (btn) btn.remove(); bar.classList.add('d-none'); return; }
      if (!r.ok) { pct.textContent = (r.error || 'Stopped') + ' — press again'; if (btn) btn.disabled = false; return; }
    }
  }
  document.querySelectorAll('[data-lang-build]').forEach(b => b.addEventListener('click', () => build(b.dataset.langBuild, b)));
  const now = <?= json_encode($buildNow) ?>;
  if (now) { const b = document.querySelector('[data-lang-build="' + now + '"]'); if (b) build(now, b); }
})();
</script>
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
          <div class="col-12"><label class="form-label">Full Name</label><input class="form-control" name="name" maxlength="100"></div>
          <div class="col-12"><label class="form-label">Username</label><input class="form-control" name="username" required minlength="3" maxlength="50" pattern="[A-Za-z0-9._@\-]{3,50}" title="3 to 50 letters or numbers (. _ - @ allowed), no spaces" autocomplete="off"></div>
          <?php if (users_email_ready()): ?><div class="col-12"><label class="form-label">Email <small class="text-muted">(optional — sign in with it, also in the app)</small></label><input class="form-control" type="email" name="email" autocomplete="off"></div><?php endif; ?>
          <div class="col-7"><label class="form-label">Password</label><input class="form-control" name="password" required minlength="<?= PW_MIN ?>" maxlength="200" autocomplete="new-password"><div class="form-text">At least <?= PW_MIN ?> characters.</div></div>
          <div class="col-5"><label class="form-label">Role</label><select class="form-select" name="role">
            <?php foreach ($roles as $ro): ?><option value="<?= e($ro['slug']) ?>" <?= $ro['slug'] === 'staff' ? 'selected' : '' ?>><?= e($ro['name']) ?></option><?php endforeach; ?></select></div>
          <div class="col-12"><button class="btn btn-primary w-100">Create</button></div>
        </form>
      </div></div>
      <div class="card mt-3"><div class="card-header"><i class="bi bi-house-door"></i> Start page after signing in</div><div class="card-body">
        <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="start_page">
          <label class="form-label" for="spAll">For every login</label>
          <div class="d-flex gap-2"><select class="form-select" id="spAll" name="start_page"><?= start_page_options(start_page_key(), 'Automatic (first page the role may open)') ?></select><button class="btn btn-primary text-nowrap flex-shrink-0">Save</button></div>
          <small class="text-muted d-block mt-2">One login can start somewhere else: Action → Edit, or each person in My profile.</small>
        </form></div></div></div>
      <div class="col-md-7"><div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Name</th><th>Username<?= users_email_ready() ? ' / email' : '' ?></th><th>Role</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td class="text-nowrap"><?php if (users_photo_ready()): /* V056: photo — tap it to choose a new one */ ?>
              <form method="post" enctype="multipart/form-data" class="d-inline-block align-middle me-1 m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_photo"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                <label class="user-pic" title="<?= !empty($u['photo']) ? 'Change the photo' : 'Add a photo' ?>">
                  <?php if (!empty($u['photo'])): ?><img src="<?= e(url('admin/settings/user_photo.php')) ?>?id=<?= $u['id'] ?>&v=<?= substr(md5((string) $u['photo']), 0, 8) ?>" alt=""><?php else: ?><span><?= e(mb_strtoupper(mb_substr(trim((string) $u['name']) ?: '?', 0, 1))) ?></span><i class="bi bi-camera-fill"></i><?php endif; ?>
                  <input type="file" name="photo" accept="image/*" hidden data-square></label></form><?php endif; ?>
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
                </select></form><?php endif; ?>
              <?php if ($PS && $u['role'] !== 'admin' && ($u['party_scope'] || !empty($u['item_scope']))): ?><a href="#" class="small text-nowrap" data-scope-user="<?= $u['id'] ?>" title="Customers, suppliers and products this login sees"><i class="bi bi-people"></i>
                <?= $u['party_scope'] ? count(party_ids('customer', (int) $u['id'])) . ' cust · ' . count(party_ids('supplier', (int) $u['id'])) . ' sup' : '' ?><?= !empty($u['item_scope']) ? ($u['party_scope'] ? ' · ' : '') . count(party_ids('item', (int) $u['id'])) . ' prod' : '' ?></a><?php endif; ?></td>
            <td><?= $u['active'] ? '<span class="text-success">active</span>' : '<span class="text-muted">disabled</span>' ?></td>
            <td class="text-end">
              <?php $lk = profile_ready() ? applock_policy((int) $u['id']) : null; $me = $u['id'] == $U['id'];
                    $UD = ['id' => (int) $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'email' => (string) ($u['email'] ?? ''), 'role' => $u['role'], 'me' => $me, 'start_page' => start_page_key((int) $u['id']),
                           'required' => (bool) ($lk['required'] ?? true), 'bio' => (bool) ($lk['bio'] ?? true), 'reset' => !empty($lk['reset']) ? date('d-M-Y h:i A', $lk['reset']) : '']; ?>
              <div class="dropdown" data-user="<?= e(json_encode($UD, JSON_UNESCAPED_UNICODE)) ?>">
                <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle text-nowrap" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">Action</button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li><button type="button" class="dropdown-item" data-user-open="edit"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                  <li><button type="button" class="dropdown-item" data-user-open="pw"><i class="bi bi-key me-2"></i>Reset password</button></li>
                  <li><a class="dropdown-item" href="<?= e(url('admin/settings/signins.php?id=' . (int) $u['id'])) ?>"><i class="bi bi-shield-check me-2"></i>Where signed in</a></li>
                  <?php if ($lk): ?><li><button type="button" class="dropdown-item" data-user-open="lock"><i class="bi bi-<?= $lk['required'] ? 'lock' : 'unlock' ?> me-2"></i>App lock</button></li><?php endif; ?>
                  <?php if ($PS && $u['role'] !== 'admin'): ?><li><button type="button" class="dropdown-item" data-scope-user="<?= $u['id'] ?>"><i class="bi bi-people me-2"></i>Customers, suppliers &amp; products</button></li><?php endif; ?>
                  <?php if (edition_has('privileges') && isset($roleId[$u['role']])): ?><li><a class="dropdown-item" href="<?= url('admin/settings/roles.php?role=' . $roleId[$u['role']]) ?>"><i class="bi bi-shield-lock me-2"></i>What this role may do</a></li><?php endif; ?>
                  <?php if (!$me): ?><li><hr class="dropdown-divider"></li>
                  <li><form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_toggle"><input type="hidden" name="id" value="<?= $u['id'] ?>">
                    <button class="dropdown-item <?= $u['active'] ? 'text-danger' : 'text-success' ?>"><i class="bi bi-<?= $u['active'] ? 'slash-circle' : 'check-circle' ?> me-2"></i><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form></li><?php endif; ?>
                </ul>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div></div></div>
    </div>
  </div>
<?php endif; ?>
</div>
<?php if (isset($tabs['tu'])): /* Action menu of a login: one window each for Edit, password and app lock, filled from the row (data-user) */ ?>
<div class="modal fade" id="userEdit" tabindex="-1" aria-labelledby="userEditT"><div class="modal-dialog"><form method="post" class="modal-content"><?= csrf_field() ?><input type="hidden" name="action" value="user_edit"><input type="hidden" name="id">
  <div class="modal-header py-2"><h6 class="modal-title" id="userEditT"><i class="bi bi-pencil"></i> Edit login</h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body row g-3">
    <div class="col-12"><label class="form-label" for="ueName">Full Name</label><input class="form-control" id="ueName" name="name" maxlength="100" required></div>
    <div class="col-12"><label class="form-label" for="ueUser">Username</label><input class="form-control" id="ueUser" name="username" minlength="3" maxlength="50" autocomplete="off" required><small class="text-muted">They sign in with this — tell them when you change it.</small></div>
    <?php if (users_email_ready()): ?><div class="col-12"><label class="form-label" for="ueMail">Email <small class="text-muted">(optional — sign in with it, also in the app)</small></label><input class="form-control" type="email" id="ueMail" name="email" autocomplete="off"></div><?php endif; ?>
    <div class="col-12"><label class="form-label" for="ueRole">Role</label><select class="form-select" id="ueRole" name="role"><?php foreach ($roles as $ro): ?><option value="<?= e($ro['slug']) ?>"><?= e($ro['name']) ?></option><?php endforeach; ?></select>
      <small class="text-muted" data-me hidden>You cannot change your own role.</small></div>
    <div class="col-12"><label class="form-label" for="ueStart">Start page <small class="text-muted">(after signing in on the website)</small></label><select class="form-select" id="ueStart" name="start_page"><?= start_page_options('', 'As the shop') ?></select>
      <small class="text-muted">A page the role may not open is skipped. Route users always start at My Route.</small></div>
  </div>
  <div class="modal-footer py-2"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-check2"></i> Save</button></div></form></div></div>
<div class="modal fade" id="userPw" tabindex="-1" aria-labelledby="userPwT"><div class="modal-dialog modal-sm"><form method="post" class="modal-content"><?= csrf_field() ?><input type="hidden" name="action" value="user_pw"><input type="hidden" name="id">
  <div class="modal-header py-2"><h6 class="modal-title" id="userPwT"><i class="bi bi-key"></i> <span data-user-name translate="no"></span></h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><label class="form-label" for="upPw">New password</label><input class="form-control" id="upPw" name="password" minlength="<?= PW_MIN ?>" autocomplete="new-password" required></div>
  <div class="modal-footer py-2"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Set password</button></div></form></div></div>
<?php if (profile_ready()): ?>
<div class="modal fade" id="userLock" tabindex="-1" aria-labelledby="userLockT"><div class="modal-dialog"><div class="modal-content">
  <div class="modal-header py-2"><h6 class="modal-title" id="userLockT"><i class="bi bi-lock"></i> App lock · <span data-user-name translate="no"></span></h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="user_lock"><input type="hidden" name="id">
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="required" value="1" id="ulReq"><label class="form-check-label" for="ulReq">App lock required <span class="text-muted">(off = they may switch it off in the app)</span></label></div>
      <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="bio" value="1" id="ulBio"><label class="form-check-label" for="ulBio">May unlock with fingerprint <span class="text-muted">(off = PIN only)</span></label></div>
      <button class="btn btn-primary"><i class="bi bi-check2"></i> Save</button></form>
    <hr>
    <form method="post" class="m-0" id="ulReset"><?= csrf_field() ?><input type="hidden" name="action" value="user_lock_reset"><input type="hidden" name="id">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-arrow-counterclockwise"></i> Reset PIN</button> <small class="text-muted" data-reset></small></form>
  </div></div></div></div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const ids = { edit: 'userEdit', pw: 'userPw', lock: 'userLock' };
  document.querySelectorAll('[data-user-open]').forEach(b => b.addEventListener('click', () => {
    const u = JSON.parse(b.closest('[data-user]').dataset.user), el = document.getElementById(ids[b.dataset.userOpen]);
    el.querySelectorAll('input[name=id]').forEach(i => { i.value = u.id; });
    el.querySelectorAll('[data-user-name]').forEach(i => { i.textContent = u.name; });
    const set = (n, v) => { const f = el.querySelector(`[name="${n}"]`); if (f) f.type === 'checkbox' ? f.checked = v : f.value = v; };
    if (b.dataset.userOpen === 'edit') {
      ['name', 'username', 'email', 'role', 'start_page'].forEach(k => set(k, u[k]));
      el.querySelector('[name=role]').disabled = u.me; el.querySelector('[data-me]').hidden = !u.me;
    } else if (b.dataset.userOpen === 'pw') set('password', '');
    else { set('required', u.required); set('bio', u.bio); el.querySelector('[data-reset]').textContent = u.reset ? window.t('Last reset {at}', { at: u.reset }) : ''; }
    bootstrap.Modal.getOrCreateInstance(el).show();
  }));
  document.getElementById('ulReset')?.addEventListener('submit', ev => { if (!confirm(window.t('Reset the app PIN? Their phones ask for the password and a new PIN.'))) ev.preventDefault(); });
});
</script>
<?php endif; ?>
<?php if (isset($tabs['tu']) && $PS): /* what a login sees: one window for every login, two-panel bulk picker (assets/js/dual-pick.js) */ ?>
<div class="modal fade" id="scopeModal" tabindex="-1" aria-labelledby="scopeTitle">
  <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><form method="post" class="modal-content" id="scopeForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="user_parties"><input type="hidden" name="id">
    <div class="modal-header py-2"><h6 class="modal-title" id="scopeTitle"><i class="bi bi-people"></i> What <span id="scopeName" translate="no"></span> sees</h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <div id="scopeLoad" class="text-center p-5"><div class="spinner-border text-primary"></div></div>
      <div id="scopeBody" hidden>
        <div class="alert alert-light border py-2 small" id="scopeRoute" hidden><i class="bi bi-signpost-split"></i> Route user: <strong id="scopeRouteN"></strong> customer(s), set by their routes and
          <?= can('route.schedule') ? '<a href="' . url('admin/route/schedule.php') . '">weekly schedule</a>' : 'weekly schedule' ?>.</div>
        <div class="form-check form-switch" id="scopeOnBox"><input class="form-check-input" type="checkbox" role="switch" name="party_scope" value="1" id="scopeOn">
          <label class="form-check-label small" for="scopeOn">Only their own customers &amp; suppliers <span class="text-muted">(nothing picked = sees none; what they add becomes theirs)</span></label></div>
        <?php if ($IS): ?><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="item_scope" value="1" id="scopeItems">
          <label class="form-check-label small" for="scopeItems">Only their own products too <span class="text-muted">(nothing picked = no products; what they add becomes theirs)</span></label></div><?php endif; ?>
        <ul class="nav nav-tabs mt-3 mb-3" role="tablist">
          <?php foreach (['customer' => 'Customers', 'supplier' => 'Suppliers'] + ($IS ? ['item' => 'Products'] : []) as $k => $lbl): ?>
          <li class="nav-item" role="presentation"><button type="button" class="nav-link" role="tab" data-bs-toggle="tab" data-bs-target="#scope_<?= $k ?>"><?= $lbl ?> <span class="badge text-bg-light" data-n="<?= $k ?>"></span></button></li>
          <?php endforeach; ?>
        </ul>
        <div class="alert alert-warning py-2 small" id="scopeOffNote" hidden><i class="bi bi-exclamation-triangle"></i> The switch above is off, so this login sees everything. The picks are saved but not used until it is on.</div>
        <div class="tab-content">
          <?php foreach (['customer' => 'customers', 'supplier' => 'suppliers'] + ($IS ? ['item' => 'items'] : []) as $k => $field): ?>
          <div class="tab-pane" role="tabpanel" id="scope_<?= $k ?>"><input type="hidden" name="<?= $field ?>" disabled><div data-pick="<?= $k ?>"></div></div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <div class="modal-footer py-2"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
      <button class="btn btn-primary" id="scopeSave" disabled><i class="bi bi-check2"></i> Save</button></div>
  </form></div>
</div>
<script src="<?= url('assets/js/dual-pick.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/dual-pick.js') ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const el = document.getElementById('scopeModal'), form = document.getElementById('scopeForm'), $ = id => document.getElementById(id);
  const modal = bootstrap.Modal.getOrCreateInstance(el), tabBtn = k => el.querySelector(`[data-bs-target="#scope_${k}"]`);
  let open = 0, kind = '';   // open: the login asked for last (a slow answer for another one is dropped)
  const offNote = () => { const on = kind === 'item' ? $('scopeItems').checked : $('scopeOn').checked || !$('scopeRoute').hidden; $('scopeOffNote').hidden = on; };
  form.addEventListener('change', offNote);
  el.querySelectorAll('[data-bs-toggle=tab]').forEach(b => b.addEventListener('shown.bs.tab', () => { kind = b.dataset.bsTarget.slice(7); offNote(); }));
  document.querySelectorAll('[data-scope-user]').forEach(btn => btn.addEventListener('click', async ev => {
    ev.preventDefault();
    const id = open = btn.dataset.scopeUser;
    form.elements.id.value = id; $('scopeName').textContent = ''; $('scopeSave').disabled = true;
    $('scopeBody').hidden = true; $('scopeLoad').hidden = false; $('scopeLoad').innerHTML = '<div class="spinner-border text-primary"></div>';
    modal.show();
    let r;
    try { r = await fetch(<?= json_encode(url('admin/api/assign_list.php')) ?> + '?user=' + id).then(x => x.json()); } catch (e) { r = { ok: false, error: window.t('Could not load the list. Check the connection and try again.') }; }
    if (open !== id) return;
    if (!r.ok) { $('scopeLoad').innerHTML = '<div class="alert alert-danger mb-0"></div>'; $('scopeLoad').firstChild.textContent = r.error; return; }
    $('scopeName').textContent = r.name;
    $('scopeRoute').hidden = !r.route; $('scopeRouteN').textContent = r.route_customers; $('scopeOnBox').hidden = r.route;
    $('scopeOn').checked = r.party_scope; if ($('scopeItems')) $('scopeItems').checked = r.item_scope;
    el.querySelectorAll('[data-pick]').forEach(box => {
      const k = box.dataset.pick, K = r.kinds[k], inp = box.previousElementSibling, n = el.querySelector(`[data-n="${k}"]`);
      tabBtn(k).parentNode.hidden = !K; inp.disabled = !K;
      if (!K) return;
      const set = ids => { inp.value = ids.join(','); n.textContent = ids.length; };
      set(new DualPick(box, { rows: K.rows, chosen: K.chosen, onChange: set }).ids());
    });
    $('scopeLoad').hidden = true; $('scopeBody').hidden = false; $('scopeSave').disabled = false;
    kind = Object.keys(r.kinds)[0]; bootstrap.Tab.getOrCreateInstance(tabBtn(kind)).show(); offNote();
  }));
});
</script>
<?php endif; ?>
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
<script src="<?= url('assets/js/photo_crop.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/photo_crop.js') ?>"></script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
