<?php
/**
 * The Billora app's Settings — the same as the website's Settings page (admin/settings/index.php), app 1.39+:
 *
 *   licence / licence_activate         Licence: edition, trial left, enter a key (admin; anyone signed in while locked)
 *   settings_tabs                      which sections this login may open (same privileges as the website's tabs)
 *   company (mobile.php) + company_full / company_save_full / company_image / company_image_remove
 *                                      Company & Invoice: every field, features, words, bill design, UPI, logo / signature / QR
 *   msg_templates / msg_templates_save WhatsApp messages
 *   exp_cats / exp_cat_add / exp_cat_del  Expense categories
 *   roles / role / role_set            Roles & privileges: the switches of each role, website and app side (app 1.49)
 *   users / user_save / user_toggle / user_pw / user_lock / user_photo
 *                                      Users: add, edit, role, enable / disable, password, app lock, photo.
 *                                      Changing what a role may do (Roles & privileges) stays on the website: the app opens it.
 * Languages: includes/lang_world.php (lang_* actions).
 *
 * Each function answers with out() / fail() from admin/api/mobile.php, or returns when the action is not its own.
 */

/** Licence actions — called before the licence lock, so a locked shop can be activated from the app. */
function mobile_licence_action(string $a, array $U): void
{
    if ($a !== 'licence' && $a !== 'licence_activate') return;
    require_once APP_ROOT . '/includes/terms.php';
    $S = licence_state();
    $mayActivate = $S['status'] !== 'server' && ($S['locked'] || is_admin());
    if ($a === 'licence_activate') {
        if (!$mayActivate) fail($S['status'] === 'server' ? 'This copy is the licence server.' : 'Only the admin can change the licence.', 403);
        $typed = trim((string) in('key'));
        if (!in('agree')) fail('Please tick that you agree to the Terms & Conditions.');
        $parsed = licence_key_parse($typed);
        if (!$parsed) fail('This is not a valid licence key — check it for a typo. A key starts with VPRO-, VENT- or VPRM- (copy and paste it if you can).');
        [$good, $m] = licence_activate($typed, (string) $parsed['edition']);
        if (!$good) fail($m);
        terms_record('activate', (string) ($U['username'] ?? ''));
        out(['ok' => true, 'message' => $m, 'licence' => mobile_licence_info(true)] + session_info($U));
    }
    out(['ok' => true, 'licence' => mobile_licence_info($mayActivate)]);
}

/** The Licence page of the app: what this copy runs and what can be bought. */
function mobile_licence_info(bool $mayActivate): array
{
    $S = licence_state(true);
    $key = (string) ($S['key'] ?? '');
    $eds = [];
    foreach (PAID_EDITIONS as $e) $eds[] = ['code' => $e, 'label' => EDITIONS[$e][0], 'desc' => EDITIONS[$e][1], 'prefix' => EDITIONS[$e][3],
                                            'points' => EDITION_HIGHLIGHTS[$e] ?? []];
    return [
        'status' => $S['status'], 'edition' => $S['edition'], 'label' => edition_label($S['edition']), 'locked' => (bool) $S['locked'],
        'key' => $key !== '' ? substr($key, 0, 5) . '…' . substr($key, -5) : '',
        'since' => $S['since'] ? date('d-M-Y', strtotime((string) $S['since'])) : '',
        'left' => in_array($S['status'], ['demo', 'expired'], true) ? demo_left_text($S) : '',
        'trial' => isset($S['left_days']),
        'can_activate' => $mayActivate, 'editions' => $eds,
        'terms_url' => self_base() . 'terms.php', 'web_url' => self_base() . 'activate.php',
    ];
}

/** The sections of Settings this login may open (website tabs). */
function mobile_settings_tabs(): array
{
    return ['company' => can('settings.company'), 'messages' => can('settings.messages'), 'categories' => can('settings.categories'),
            'language' => can('settings.language'), 'users' => can('settings.users'), 'licence' => is_admin() && !licence_is_server(),
            'roles_web' => edition_has('privileges') ? self_base() . 'admin/settings/roles.php' : null];
}

/** The look of the app by edition (app 1.63): menu float | side | ai, may the person change it, the WhatsApp design, posters. */
function mobile_ui_info(): array
{
    require_once APP_ROOT . '/includes/doc_designs.php';
    $lvl = design_level();
    return ['menu' => $lvl >= 2 ? 'ai' : ($lvl === 1 ? 'side' : 'float'), 'change' => $lvl >= 1, 'level' => $lvl, 'posters' => $lvl >= 2 && can('items.view'), 'wa' => design_of('wa')];
}

/** A picture sent by the app (data URL) → bytes, after the usual checks. */
function mobile_settings_image_bytes(string $data, int $maxBytes = 5242880): string
{
    if (!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#s', $data, $m)) fail('Choose a PNG or JPG picture.');
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || $bytes === '' || strlen($bytes) > $maxBytes) fail('The picture must be under ' . round($maxBytes / 1048576) . ' MB.');
    if (@getimagesizefromstring($bytes) === false) fail('That file is not a picture.');
    return $bytes;
}

/** Bytes of any picture → a clean PNG at $destRel (re-drawn, at most $maxPx on the long side). Null = saved, else why not. */
function mobile_settings_png(string $bytes, string $destRel, int $maxPx): ?string
{
    $src = @imagecreatefromstring($bytes);
    if (!$src) return 'That file is not a readable picture.';
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $tmp = APP_ROOT . '/' . $destRel . '.tmp';
    if (!@imagepng($dst, $tmp, 6) || !@rename($tmp, APP_ROOT . '/' . $destRel)) { @unlink($tmp); return 'The picture could not be saved on the server (assets/uploads not writable).'; }
    @chmod(APP_ROOT . '/' . $destRel, 0644);
    return null;
}

/** Everything of Settings → Company & Invoice. */
function mobile_company_full(): array
{
    require_once APP_ROOT . '/includes/upi.php';
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $s = fn($k, $d = '') => (string) setting($k, $d);
    $sig = $s('company_signature');
    $fields = [];
    foreach (['company_name', 'company_tagline', 'company_address', 'company_phone', 'company_email', 'company_gstin', 'company_state',
              'company_state_code', 'country_code', 'invoice_prefix', 'quote_prefix', 'invoice_declaration', 'invoice_terms', 'bank_details',
              'upi_id', 'upi_name'] as $k) $fields[$k] = $s($k, $k === 'country_code' ? '91' : '');
    $fields['company_name'] = company_name();
    $feats = [];
    foreach (BIZ_FEATURES as $fk => [$lbl, $help]) $feats[] = ['key' => $fk, 'label' => $lbl, 'help' => $help, 'on' => feature_on($fk)];
    $words = [];
    foreach (BIZ_WORD_CHOICES as $set => $choices) {
        $words[] = ['key' => $set, 'label' => $set === 'word_code' ? 'Call the item code' : 'Call the bulk-buyer price', 'value' => biz_word_choice($set),
                    'choices' => array_map(fn($k, $w) => ['key' => $k, 'label' => $set === 'word_code' ? $w[0] : $w[2] . ' (' . $w[1] . ')'], array_keys($choices), $choices)];
    }
    return [
        'fields' => $fields, 'features' => $feats, 'words' => $words,
        'layout' => invoice_layout(), 'bill_lang' => bill_lang_setting(), 'send_lang_ask' => send_lang_ask(),
        'serials' => serials_ready() ? serials_all_lines() : null,
        'imei' => serials_ready() ? serials_imei() : null,   // app 1.74: mobile phone shop
        'warranty' => function_exists('service_ready') && service_ready() ? warranty_on() : null,   // app 1.79: warranty claims (V075)
        'prefix_example' => $fields['invoice_prefix'] . fin_year_full(today()) . '/1',
        'logo' => abs_url(company_logo_url()),
        'signature' => $sig !== '' && is_file(APP_ROOT . '/' . $sig) ? abs_url(url($sig) . '?v=' . filemtime(APP_ROOT . '/' . $sig)) : null,
        'payqr' => abs_url(payqr_url()), 'payqr_amount' => payqr_abs() && !payqr_as_picture(),   // app 1.62: the amount is put in it
        'upi_qr' => !payqr_abs() && upi_id() !== '' ? qr_png_data_uri(upi_pay_uri(1, 'Test payment'), 4) : null,
        'langs' => function_exists('lang_customer_choices') ? lang_customer_choices() : [['code' => 'en', 'name' => 'English'], ['code' => 'ta', 'name' => 'தமிழ்']],
    ];
}

/** Settings actions of the app; returns when $a is not one of them. */
function mobile_settings_action(string $a, array $U): void
{
    switch ($a) {
    case 'settings_tabs':
        out(['ok' => true, 'tabs' => mobile_settings_tabs()]);

    // ------------------------------------------------------------------ Company & Invoice
    case 'company_full':
        mobile_need('settings.company');
        out(['ok' => true, 'company' => mobile_company_full()]);

    case 'company_save_full':
        mobile_need('settings.company');
        require_once APP_ROOT . '/includes/upi.php';
        if (trim((string) in('company_name')) === '') fail('Enter the shop name.');
        foreach (['company_name', 'company_address', 'company_phone', 'company_gstin', 'company_state', 'company_state_code', 'country_code',
                  'invoice_prefix', 'quote_prefix', 'invoice_terms', 'bank_details', 'company_email', 'company_tagline', 'invoice_declaration', 'upi_name'] as $k) {
            if (in($k, null) !== null) save_setting($k, mb_substr(trim((string) in($k)), 0, 2000));
        }
        if (in('invoice_layout', null) !== null) { require_once APP_ROOT . '/includes/doc_designs.php'; design_save('bill', (string) in('invoice_layout')); }
        if (in('bill_lang', null) !== null) save_setting('bill_lang', function_exists('lang_customer_ok') ? lang_customer_ok((string) in('bill_lang')) : (in('bill_lang') === 'ta' ? 'ta' : 'en'));
        if (in('send_lang_ask', null) !== null) save_setting('send_lang_ask', in('send_lang_ask') ? '1' : '0');
        if (in('serials_all_lines', null) !== null && serials_ready()) save_setting('serials_all_lines', in('serials_all_lines') ? '1' : '0');
        if (in('warranty_on', null) !== null && serials_ready()) save_setting('warranty_on', in('warranty_on') ? '1' : '0');   // app 1.79
        if (in('serials_imei', null) !== null && serials_ready()) save_setting('serials_imei', in('serials_imei') ? '1' : '0');
        $feats = in('features', null);
        if (is_array($feats)) foreach (array_keys(BIZ_FEATURES) as $fk) save_setting('feat_' . $fk, !empty($feats[$fk]) ? '1' : '0');
        $words = in('words', null);
        if (is_array($words)) foreach (BIZ_WORD_CHOICES as $set => $choices) if (isset($choices[(string) ($words[$set] ?? '')])) save_setting($set, (string) $words[$set]);
        $warn = '';
        if (in('upi_id', null) !== null) {
            $upi = preg_replace('/\s+/', '', (string) in('upi_id'));
            if ($upi === '' || preg_match(UPI_ID_PATTERN, $upi)) save_setting('upi_id', $upi);
            else $warn = 'Saved, but the UPI ID "' . $upi . '" does not look right (it should be like name@okaxis) — not changed.';
        }
        save_setting('pdf_settings_ts', (string) time());   // invoice PDFs get rebuilt with the new details
        out(['ok' => true, 'warn' => $warn, 'shop' => shop_info(), 'company' => mobile_company_full(),
             'send_lang' => send_lang_info(true)] + (function_exists('lang_session_info') ? ['langs' => lang_session_info()] : []));

    case 'company_image':          // kind = logo | signature | payqr, image = data URL (the app crops it first)
    case 'company_image_remove':
        mobile_need('settings.company');
        require_once APP_ROOT . '/includes/upi.php';
        $kind = (string) in('kind');
        if (!in_array($kind, ['logo', 'signature', 'payqr'], true)) fail('Unknown picture.');
        if ($a === 'company_image_remove') {
            if ($kind === 'logo') delete_company_logo();
            if ($kind === 'signature') { $old = (string) setting('company_signature', ''); if ($old !== '') @unlink(APP_ROOT . '/' . $old); save_setting('company_signature', ''); }
            if ($kind === 'payqr') { @unlink(APP_ROOT . '/' . PAYQR_FILE); save_setting('company_payqr', ''); }
        } else {
            $bytes = mobile_settings_image_bytes((string) in('image'), $kind === 'payqr' ? 5242880 : 2097152);
            if ($kind === 'logo') {
                delete_company_logo();
                $dest = UPLOADS_REL . '/logo.png';
                if ($why = mobile_settings_png($bytes, $dest, 800)) fail($why, 500);
                save_setting('company_logo', $dest);
            } elseif ($kind === 'signature') {
                $old = (string) setting('company_signature', '');
                $dest = UPLOADS_REL . '/signature.png';
                if ($old !== '' && $old !== $dest) @unlink(APP_ROOT . '/' . $old);
                if ($why = mobile_settings_png($bytes, $dest, 800)) fail($why, 500);
                save_setting('company_signature', $dest);
            } else {
                if ($why = mobile_settings_png($bytes, PAYQR_FILE, 900)) fail($why, 500);
                save_setting('company_payqr', PAYQR_FILE);
            }
        }
        save_setting('pdf_settings_ts', (string) time());
        out(['ok' => true, 'shop' => shop_info(), 'company' => mobile_company_full()]);

    // ------------------------------------------------------------------ Designs (app 1.63): bill, receipt, WhatsApp picture
    case 'designs':
    case 'designs_save':
        mobile_need('settings.company');
        require_once APP_ROOT . '/includes/doc_designs.php';
        if ($a === 'designs_save' && !design_save((string) in('kind'), (string) in('key'))) fail('This design comes with a higher edition.', 403);
        $list = fn($k) => array_map(fn($d) => ['img' => $d['img'] !== '' ? abs_url($d['img']) : ''] + $d, design_list($k));
        out(['ok' => true, 'level' => design_level(), 'bill' => $list('bill'), 'receipt' => $list('receipt'), 'wa' => $list('wa'), 'ui' => mobile_ui_info()]);

    // ------------------------------------------------------------------ WhatsApp messages
    case 'msg_templates':
    case 'msg_templates_save':
        mobile_need('settings.messages');
        $keys = ['service_msg_oil' => 'Engine Oil reminder', 'service_msg_battery' => 'Battery reminder', 'service_msg_tyre' => 'Tyre reminder',
                 'service_msg_general' => 'General service reminder', 'due_msg' => 'Payment due reminder'];
        $vehicleKeys = ['service_msg_oil', 'service_msg_battery', 'service_msg_tyre', 'service_msg_general'];
        $langMsgs = function_exists('lang_due_msg_keys') ? lang_due_msg_keys() : ['due_msg_ta' => ['Payment due reminder — தமிழ்', DUE_MSG_TA]];
        if ($a === 'msg_templates_save') {
            foreach (array_merge(array_keys($keys), array_keys($langMsgs)) as $k) if (in($k, null) !== null) save_setting($k, mb_substr(trim((string) in($k)), 0, 2000));
            if (is_array(in('wm', null))) wa_msg_save(in('wm'));   // app 1.68: each message on / off, its parts, own line
        }
        $list = [];
        foreach ($keys as $k => $label) $list[] = ['key' => $k, 'label' => $label, 'value' => (string) setting($k, ''), 'hint' => '',
                                                    'hidden' => in_array($k, $vehicleKeys, true) && !feature_on('vehicles')];
        foreach ($langMsgs as $k => [$label, $hint]) $list[] = ['key' => $k, 'label' => $label, 'value' => (string) setting($k, ''), 'hint' => $hint, 'hidden' => false];
        out(['ok' => true, 'saved' => $a === 'msg_templates_save', 'placeholders' => ['{name}', '{vehicle}', '{due}', '{company}', '{phone}', '{amount}'], 'messages' => $list,
             'kinds' => wa_msg_form(), 'wa_msg' => wa_msg_all()]);

    // ------------------------------------------------------------------ Expense categories
    case 'exp_cats':
    case 'exp_cat_add':
    case 'exp_cat_del':
        mobile_need('settings.categories');
        if ($a === 'exp_cat_add') {
            $n = mb_substr(trim((string) in('name')), 0, 100);
            if ($n === '') fail('Type the category name.');
            q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$n]);
        }
        if ($a === 'exp_cat_del') q("DELETE FROM expense_categories WHERE id = ?", [(int) in('id')]);
        out(['ok' => true, 'categories' => array_map(fn($c) => ['id' => (int) $c['id'], 'name' => $c['name']], all("SELECT id, name FROM expense_categories ORDER BY name"))]);

    // ------------------------------------------------------------------ Languages (includes/lang_world.php)
    case 'lang_dict':   // the words of a language for the app's screens (the app keeps them; v changes when they change)
        $code = (string) in('code');
        if ($code === 'en' || !isset(langs_menu()[$code])) out(['ok' => true, 'code' => 'en', 'v' => 'en', 'd' => [], 'p' => []]);
        $D = lang_dict($code);
        $p = array_map(fn($x) => [preg_replace_callback('~\{(\w+)\}|(\s+)|([.*+?^$()|\[\]\\/{}])~', fn($m) => ($m[1] ?? '') !== '' ? '(.+?)' : ((($m[2] ?? '') !== '') ? '\s+' : '\\' . $m[3]), $x[3]), $x[1], $x[2]], $D['p']);
        out(['ok' => true, 'code' => $code, 'dir' => lang_dir($code), 'name' => lang_name($code), 'v' => lang_dict_version($code), 'd' => (object) $D['d'], 'p' => $p]);

    case 'lang_info':   // Settings → Language: the shop's languages, every language there is, how far each pack is
        out(['ok' => true] + mobile_lang_info());

    case 'lang_set':    // the shop's languages and its default (website, admin, app): langs = [codes]
        mobile_need('settings.language');
        $langs = in('langs', null);
        if (is_array($langs)) langs_on_save($langs);
        $def = (string) in('default_lang', '');
        if ($def !== '' && isset(langs_menu_fresh()[$def])) save_setting('default_lang', $def);
        $main = in('main', null);   // up to two main languages: buttons wherever a language is picked
        if (is_array($main)) langs_main_save($main);
        out(['ok' => true] + mobile_lang_info() + ['langs' => lang_session_info(), 'send_lang' => send_lang_info(can('settings.company'))]);

    case 'lang_build':  // one step of making a language's words (call again until ready)
        mobile_need('settings.language');
        $r = lang_pack_step((string) in('code'));
        if (!empty($r['error'])) out(['ok' => false, 'error' => $r['error'], 'status' => $r], 200);
        out(['ok' => true, 'status' => $r]);

    case 'lang_words':      // the shop's own words of a language: "English = translation" per line
    case 'lang_words_save':
        mobile_need('settings.language');
        $code = (string) in('code');
        if ($code === 'en' || !lang_known($code)) fail('Choose a language.');
        if ($a === 'lang_words_save') {
            $custom = [];
            foreach (preg_split('/\R/', (string) in('text')) as $line) {
                if (!str_contains($line, '=')) continue;
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                $k = lang_key($k);
                if ($k !== '' && $v !== '') $custom[$k] = mb_substr($v, 0, 2000);
            }
            ksort($custom);
            save_setting(lang_custom_key($code), json_encode($custom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $text = '';
        foreach (lang_custom($code) as $k => $v) $text .= $k . ' = ' . $v . "\n";
        out(['ok' => true, 'code' => $code, 'text' => $text, 'saved' => $a === 'lang_words_save']);

    // ------------------------------------------------------------------ Users
    case 'users':
        mobile_need('settings.users');
        out(mobile_users_list($U));

    // ------------------------------------------------------------------ Roles & privileges (app 1.49; the website's page = admin/settings/roles.php)
    case 'roles':
    case 'role':        // the switches of one role
    case 'role_set':    // {id, perms: [...], side: web | app, on}
        mobile_need('settings.users');
        if (!edition_has('privileges')) fail('Roles & privileges is not in the ' . edition_label() . ' edition.', 403);
        require_once APP_ROOT . '/includes/role_privileges.php';
        if ($a === 'roles') out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'users' => (int) $r['n'], 'route' => is_route_role($r['slug'])],
            all("SELECT r.id, r.slug, r.name, (SELECT COUNT(*) FROM users u WHERE u.role = r.slug) n FROM roles r ORDER BY r.is_system DESC, r.name"))]);
        $role = one("SELECT * FROM roles WHERE id = ?", [(int) in('id')]);
        if (!$role) fail('Role not found.', 404);
        if ($a === 'role_set') {
            try { $n = role_perms_set($role, (array) in('perms', []), (bool) in('on'), in('side') === 'app' ? 'app' : 'web'); }
            catch (PDOException $e) { throw $e; }
            catch (RuntimeException $e) { fail($e->getMessage()); }
            if (!$n) fail('This one cannot be changed for this role.');
            out(['ok' => true]);
        }
        $off = array_fill_keys(array_column(all("SELECT perm FROM role_permissions WHERE role_id = ? AND allowed = 0", [$role['id']]), 'perm'), true);
        $appOff = role_app_off((int) $role['id']);
        $forced = array_fill_keys(route_role_forced_denials($role['slug']), true);
        $keep = LOCKED_PERMS[$role['slug']] ?? [];
        $mods = [];
        foreach (perms_shown() as $p) {
            $k = $p['perm']; $lock = in_array($k, $keep, true) ? 'on' : (isset($forced[$k]) ? 'off' : '');
            $mods[$p['module']] ??= ['label' => $p['module_label'], 'perms' => []];
            $mods[$p['module']]['perms'][] = ['perm' => $k, 'label' => $p['label'], 'desc' => (string) $p['description'], 'lock' => $lock,
                'web' => $lock === 'on' || ($lock === '' && !isset($off[$k])), 'app' => in_array($k, APP_PERMS, true) ? $lock === 'on' || !isset($appOff[$k]) : null];
        }
        out(['ok' => true, 'role' => ['id' => (int) $role['id'], 'name' => $role['name'], 'route' => is_route_role($role['slug'])], 'app_ready' => app_perms_ready(), 'modules' => array_values($mods)]);

    case 'user_save':   // new login (no id) or change one: name, email, role; a new login also needs username + password
        mobile_need('settings.users');
        require_once APP_ROOT . '/includes/login_directory.php';
        $id = (int) in('id');
        $name = mb_substr(trim((string) in('name')), 0, 100);
        $em = users_email_ready() ? login_email_norm((string) in('email')) : '';
        $role = (string) in('role');
        if ($role !== '' && !scalar("SELECT slug FROM roles WHERE slug = ?", [$role])) fail('Choose a role.');
        if ($why = login_email_problem($em, $id)) fail($why);
        if (!$id) {
            if ($lim = edition_limit_msg('users')) fail(strip_tags($lim));
            $un = trim((string) in('username'));
            if (strlen($un) < 3) fail('The username needs at least 3 letters.');
            if (!preg_match('/^[A-Za-z0-9._@-]{3,50}$/', $un)) fail('Username: 3 to 50 letters or numbers (. _ - @ allowed), no spaces.');
            if ($why = password_problem((string) in('password'), $un)) fail($why);
            if (one("SELECT id FROM users WHERE username = ?", [$un])) fail('That username is taken — choose another.');
            $id = insert('users', ['name' => $name ?: $un, 'username' => $un, 'password_hash' => password_hash((string) in('password'), PASSWORD_DEFAULT),
                                   'role' => $role ?: 'staff'] + ($em !== '' ? ['email' => $em] : []));
            if ($em !== '') login_dir_sync($em);
            out(['message' => 'Login ' . $un . ' created.'] + mobile_users_list($U));
        }
        $old = one("SELECT * FROM users WHERE id = ?", [$id]);
        if (!$old) fail('Login not found.', 404);
        if ($name !== '') q("UPDATE users SET name = ? WHERE id = ?", [$name, $id]);
        if ($role !== '' && $role !== $old['role']) {
            if ($id === (int) $U['id']) fail('You cannot change your own role.');
            q("UPDATE users SET role = ? WHERE id = ?", [$role, $id]);
        }
        if (users_email_ready() && in('email', null) !== null && $em !== (string) ($old['email'] ?? '')) {
            q("UPDATE users SET email = ? WHERE id = ?", [$em !== '' ? $em : null, $id]);
            if ((string) ($old['email'] ?? '') !== '') login_dir_sync((string) $old['email']);
            if ($em !== '') login_dir_sync($em);
        }
        out(['message' => 'Saved.'] + mobile_users_list($U));

    case 'user_toggle':
        mobile_need('settings.users');
        require_once APP_ROOT . '/includes/login_directory.php';
        if ((int) in('id') === (int) $U['id']) fail('You cannot switch off your own login.');
        q("UPDATE users SET active = 1 - active WHERE id = ?", [(int) in('id')]);
        if (users_email_ready() && ($em = (string) scalar("SELECT email FROM users WHERE id = ?", [(int) in('id')])) !== '') login_dir_sync($em);
        out(['message' => 'Saved.'] + mobile_users_list($U));

    case 'user_pw':
        mobile_need('settings.users');
        $pu = one("SELECT id, username FROM users WHERE id = ?", [(int) in('id')]);
        if (!$pu) fail('Login not found.', 404);
        if ($why = password_problem((string) in('password'), (string) $pu['username'])) fail($why);
        q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash((string) in('password'), PASSWORD_DEFAULT), (int) $pu['id']]);
        user_sign_out_browsers((int) $pu['id']);   // website browsers with the old password are signed out; the app on phones stays signed in
        out(['message' => 'Password changed. ' . $pu['username'] . ' signs in to the website with the new password; the app on phones stays signed in.'] + mobile_users_list($U));

    case 'user_lock':   // app lock of a login: required, fingerprint allowed; reset=1 asks their phones for the password and a new PIN
        mobile_need('settings.users');
        if (!profile_ready()) fail('The website needs its database update first (V058).');
        $id = (int) in('id');
        if (in('reset')) applock_reset($id); else applock_save($id, (bool) in('required'), (bool) in('bio'));
        out(['message' => in('reset') ? 'PIN reset — their phones ask for the password and a new PIN next time.' : 'App lock saved.'] + mobile_users_list($U));

    case 'user_scope':        // the customers, suppliers (V047) and products (V060) a login sees
    case 'user_scope_save':   // on = only their own; customer / supplier / item = [ids]
        mobile_need('settings.users');
        if (!party_scope_ready()) fail('The website needs its database update first (V047).');
        $id = (int) in('id');
        $u2 = one("SELECT * FROM users WHERE id = ?", [$id]);
        if (!$u2) fail('Login not found.', 404);
        if ($u2['role'] === 'admin') fail('The owner (Admin) always sees everything.');
        if ($a === 'user_scope_save') {
            $on = (bool) in('on');
            q("UPDATE users SET party_scope = ? WHERE id = ?", [$on ? 1 : 0, $id]);
            party_set_for_user($id, 'customer', (array) in('customer', []));
            party_set_for_user($id, 'supplier', (array) in('supplier', []));
            if (item_scope_ready()) item_scope_set($id, $on, (array) in('item', []));
            party_ids_reset();
            out(['message' => $on ? $u2['name'] . ' now sees only their own customers, suppliers' . (item_scope_ready() ? ' and products' : '') . '.' : $u2['name'] . ' sees everything.'] + mobile_users_list($U));
        }
        $kinds = [['type' => 'customer', 'label' => 'Customers', 'rows' => all("SELECT id, name, phone sub FROM customers WHERE active = 1 ORDER BY name")],
                  ['type' => 'supplier', 'label' => 'Suppliers', 'rows' => all("SELECT id, name, phone sub FROM suppliers WHERE active = 1 ORDER BY name")]];
        if (item_scope_ready()) $kinds[] = ['type' => 'item', 'label' => 'Products', 'rows' => all("SELECT id, name, part_number sub FROM items WHERE active = 1 ORDER BY name LIMIT 5000")];
        foreach ($kinds as &$k) {
            $mine = party_ids($k['type'], $id);
            $k['items'] = array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'sub' => (string) ($r['sub'] ?? ''), 'sel' => isset($mine[(int) $r['id']])], $k['rows']);
            unset($k['rows']);
        }
        unset($k);
        out(['ok' => true, 'on' => !empty($u2['party_scope']) || !empty($u2['item_scope']), 'kinds' => $kinds]);

    case 'user_photo':   // photo of a login (data URL), remove=1 takes it away
        mobile_need('settings.users');
        require_once APP_ROOT . '/includes/owner_messages.php';
        if (!users_photo_ready()) fail('The website needs its database update first (V056).');
        $id = (int) in('id');
        if (in('remove')) q("UPDATE users SET photo = NULL WHERE id = ?", [$id]);
        else {
            $small = review_logo_thumb(mobile_settings_image_bytes((string) in('photo'), 15 * 1048576), 256, true);
            if ($small === null) fail('Choose a photo (JPG, PNG or WebP).');
            q("UPDATE users SET photo = ? WHERE id = ?", [$small, $id]);
        }
        out(['message' => in('remove') ? 'Photo removed.' : 'Photo saved.'] + mobile_users_list($U));
    }
}

/** Users page of the app: the logins, the roles to pick from, what the edition allows. */
function mobile_users_list(array $U): array
{
    require_once APP_ROOT . '/includes/login_directory.php';
    require_once APP_ROOT . '/includes/owner_messages.php';
    $roles = all("SELECT slug, name FROM roles ORDER BY is_system DESC, name");
    $roleName = array_column($roles, 'name', 'slug');
    $ps = party_scope_ready();
    $list = [];
    foreach (all("SELECT * FROM users ORDER BY id") as $u) {
        $lk = applock_policy((int) $u['id']);
        $list[] = ['id' => (int) $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'email' => (string) ($u['email'] ?? ''),
                   'role' => $u['role'], 'role_name' => $roleName[$u['role']] ?? $u['role'], 'active' => (bool) $u['active'], 'me' => (int) $u['id'] === (int) $U['id'],
                   'photo' => users_photo_ready() && !empty($u['photo']) ? user_photo_data_url((int) $u['id']) : null,
                   'lock' => profile_ready() ? ['required' => $lk['required'], 'bio' => $lk['bio'], 'reset' => $lk['reset'] ? date('d-M-Y h:i A', $lk['reset']) : ''] : null,
                   'scope' => $ps && $u['role'] !== 'admin' && (!empty($u['party_scope']) || !empty($u['item_scope']))];
    }
    $limit = edition_limit('users');
    return ['ok' => true, 'users' => $list, 'roles' => array_map(fn($r) => ['slug' => $r['slug'], 'name' => $r['name']], $roles),
            'email' => users_email_ready(), 'limit' => $limit, 'can_add' => edition_limit_msg('users') === null,
            'roles_web' => edition_has('privileges') ? self_base() . 'admin/settings/roles.php' : null,
            'roles_app' => edition_has('privileges'),   // app 1.49: Roles & privileges in the app
            'users_web' => self_base() . 'admin/settings/index.php#tu', 'upgrade_web' => self_base() . 'activate.php'];
}

/** Settings → Language of the app. */
function mobile_lang_info(): array
{
    $on = langs_on();
    $all = [];
    foreach (WORLD_LANGS as $c => [$en, $own, $dir]) {
        if ($c === 'en') continue;
        $st = in_array($c, $on, true) ? lang_pack_status($c) : null;
        $all[] = ['code' => $c, 'name' => $own, 'en' => $en, 'on' => $st !== null, 'pct' => $st['pct'] ?? null, 'ready' => $st['ready'] ?? null];
    }
    return ['can_edit' => can('settings.language'), 'default_lang' => (string) setting('default_lang', 'en'), 'main' => langs_main(), 'on' => $on, 'all' => $all,
            'ai' => lang_ai_here() || support_api_url() !== '', 'web' => self_base() . 'admin/settings/index.php#tl'];
}
