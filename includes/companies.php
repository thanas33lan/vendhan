<?php
/**
 * Companies of a multi-company copy (includes/tenant.php): registration with an emailed code, setting up a company's
 * tables, finding a company. Also shop_fresh_tables(), the fresh-shop set-up shared with the installer.
 *
 * Central tables (no company prefix — tenant_sql() never renames them):
 *   companies         one row per registered company: code (its address and table prefix), name, owner, email, status
 *   company_signups   registrations waiting for the emailed code (expire after SIGNUP_CODE_MINUTES)
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/migrate.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/mail_design.php';
require_once __DIR__ . '/licence.php';   // trial_days()
require_once __DIR__ . '/captcha.php';

const SIGNUP_CODE_MINUTES = 30;
const SIGNUP_CODE_TRIES = 5;
const SIGNUP_PER_IP_HOUR = 6;

/** Fresh shop in the current database (or company): every table, roles, privileges, the default settings. */
function shop_fresh_tables(): void
{
    foreach (sql_statements((string) file_get_contents(APP_ROOT . '/config/schema.sql')) as $i => $stmt) {
        try { db()->exec($stmt); }
        catch (PDOException $e) { throw new RuntimeException('Creating the tables failed (config/schema.sql, statement ' . ($i + 1) . '): ' . $e->getMessage()); }
    }
    if (!migrations_applied()) migrations_baseline();   // schema.sql already contains every migration
    $defaults = [
        'company_name' => 'My Auto Spares', 'company_address' => '', 'company_phone' => '', 'company_gstin' => '',
        'company_state' => 'Tamil Nadu', 'company_state_code' => '33', 'country_code' => '91',
        'invoice_prefix' => 'INV', 'quote_prefix' => 'QT',
        'invoice_terms' => 'Goods once sold will not be taken back. Warranty as per manufacturer.',
        'bank_details' => '', 'low_stock_only_active' => '1',
        'service_msg_oil'     => "Hello {name}, your vehicle {vehicle} is due for an ENGINE OIL change on {due}. Please visit {company}. Call {phone}.",
        'service_msg_battery' => "Hello {name}, the BATTERY on your vehicle {vehicle} is due for a check-up around {due}. Visit {company} for a free test. Call {phone}.",
        'service_msg_tyre'    => "Hello {name}, TYRE rotation / check for your vehicle {vehicle} is due on {due}. Visit {company}. Call {phone}.",
        'service_msg_general' => "Hello {name}, your vehicle {vehicle} is due for service on {due}. Please visit {company}. Call {phone}.",
        'due_msg'             => "Hello {name}, this is a gentle reminder from {company}. Your pending balance is Rs.{amount}. Kindly clear it at your convenience. Thank you!",
    ];
    foreach ($defaults as $k => $v) q("INSERT IGNORE INTO settings (k, v) VALUES (?, ?)", [$k, $v]);
    foreach (['Rent', 'Salary', 'Electricity', 'Transport', 'Tea / Food', 'Stationery', 'Repairs', 'Misc'] as $cat) {
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$cat]);
    }
}

/** The central tables (made on first use). */
function companies_ready(): void
{
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS companies (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(20) NOT NULL UNIQUE,
        name VARCHAR(150) NOT NULL,
        owner_name VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL,
        phone VARCHAR(20) NOT NULL,
        business_type VARCHAR(20) NOT NULL DEFAULT 'spares',
        status ENUM('active','closed') NOT NULL DEFAULT 'active',
        signup_ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS company_signups (
        id INT AUTO_INCREMENT PRIMARY KEY,
        token CHAR(32) NOT NULL UNIQUE,
        email VARCHAR(150) NOT NULL,
        code VARCHAR(20) NOT NULL,
        data JSON NOT NULL,
        otp_hash VARCHAR(255) NOT NULL,
        tries TINYINT NOT NULL DEFAULT 0,
        sent_at DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        done_at DATETIME NULL,
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY (email), KEY (ip, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

/** "Sri Murugan Stores" → "srimurugan" (a free code, maybe with a number). */
function company_code_suggest(string $name): string
{
    $base = substr(preg_replace('/[^a-z0-9]/', '', strtolower($name)), 0, 16);
    if (strlen($base) < 3) $base = 'shop' . $base;
    $c = $base;
    for ($i = 2; company_code_problem($c) !== null && $i < 500; $i++) $c = substr($base, 0, 16) . $i;
    return $c;
}

/** Why this code cannot be used, or null. $email: a waiting registration of this code by the same email doesn't count (they start again). */
function company_code_problem(string $code, string $email = ''): ?string
{
    if (!preg_match(TENANT_CODE_RE, $code)) return 'Use 3–20 small letters or numbers, no spaces.';
    if (in_array($code, TENANT_RESERVED, true)) return 'This code is reserved. Choose another.';
    companies_ready();
    if (scalar("SELECT 1 FROM companies WHERE code = ?", [$code])) return 'This code is taken. Choose another.';
    if (scalar("SELECT 1 FROM company_signups WHERE code = ? AND email <> ? AND done_at IS NULL AND expires_at > NOW()", [$code, strtolower(trim($email))])) return 'Someone is registering this code right now. Choose another.';
    return null;
}

function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }

/** Address of a company's pages: https://billora.example.com/<code>/ */
function company_url(string $code, string $path = ''): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? (defined('COMPANY_HOST') ? COMPANY_HOST : 'localhost'));
    return ($https || PHP_SAPI === 'cli' ? 'https' : 'http') . '://' . $host . BASE_URL . $code . '/' . ltrim($path, '/');
}

/**
 * Step 1: check the form, keep it waiting and email a 6-digit code.
 * Returns ['ok' => true, 'token' => …, 'email' => …] or ['ok' => false, 'errors' => [field => message]].
 */
function signup_start(array $in): array
{
    companies_ready();
    $f = [];
    foreach (['company_name', 'owner_name', 'email', 'phone', 'code', 'username', 'password', 'business_type', 'state_code', 'gstin'] as $k) {
        $f[$k] = trim((string) ($in[$k] ?? ''));
    }
    $f['email'] = strtolower($f['email']);
    $f['code'] = strtolower($f['code']);
    $f['gstin'] = strtoupper(str_replace(' ', '', $f['gstin']));
    $f['phone'] = preg_replace('/[^\d+]/', '', $f['phone']);
    $err = [];
    if ($f['company_name'] === '' || mb_strlen($f['company_name']) > 150) $err['company_name'] = 'Enter your company or shop name.';
    if ($f['owner_name'] === '' || mb_strlen($f['owner_name']) > 100) $err['owner_name'] = 'Enter your name.';
    if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $err['email'] = 'Enter a working email address — the code is sent there.';
    else {   // one email signs in to one shop (includes/login_directory.php)
        require_once __DIR__ . '/login_directory.php';
        try { if ($other = login_dir_taken_here($f['email'], '')) $err['email'] = 'This email already signs in to ' . $other . '. Use another email, or sign in there.'; }
        catch (Throwable $e) { /* directory trouble: don't stop the sign-up */ }
    }
    if (!preg_match('/^\+?\d{10,13}$/', $f['phone'])) $err['phone'] = 'Enter a 10-digit mobile number.';
    if ($f['code'] === '') $f['code'] = company_code_suggest($f['company_name']);
    if ($p = company_code_problem($f['code'], $f['email'])) $err['code'] = $p;
    if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $f['username'])) $err['username'] = '3–30 letters or numbers, no spaces.';
    if (strlen($f['password']) < 6) $err['password'] = 'Use at least 6 characters.';
    $f['business_type'] = 'general';   // one software for every business (older apps may still send spares / grocery)
    require_once __DIR__ . '/invoice_pdf.php';   // GST_STATES
    if (!isset(GST_STATES[$f['state_code']])) $err['state_code'] = 'Choose your state.';
    if ($f['gstin'] !== '') {
        if (!preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/', $f['gstin'])) $err['gstin'] = 'GSTIN has 15 characters, like 33ABCDE1234F1Z5.';
        elseif (substr($f['gstin'], 0, 2) !== $f['state_code']) $err['gstin'] = 'This GSTIN belongs to state code ' . substr($f['gstin'], 0, 2) . ' — check the state.';
    }
    // Terms & Conditions: the website and app 1.28+ send "agree" (older apps cannot show the tick, so they are not asked)
    if (array_key_exists('agree', $in) && empty($in['agree'])) $err['agree'] = 'Please tick that you agree to the Terms & Conditions.';
    if (!captcha_check((string) ($in['captcha_token'] ?? ''), (string) ($in['captcha'] ?? ''))) {
        $err['captcha'] = isset($in['captcha_token']) ? 'The letters did not match. Type the new picture.' : 'Please update the Billora app to register (version 1.8 or newer).';
    }
    if ($err) return ['ok' => false, 'errors' => $err];
    if ((int) scalar("SELECT COUNT(*) FROM company_signups WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR", [client_ip()]) >= SIGNUP_PER_IP_HOUR) {
        return ['ok' => false, 'errors' => ['_' => 'Too many registrations from this network. Try again in an hour.']];
    }
    // starting again (e.g. the app was closed while they looked for the code): the older waiting one of this email + code goes
    q("DELETE FROM company_signups WHERE email = ? AND code = ? AND done_at IS NULL", [$f['email'], $f['code']]);
    $otp = (string) random_int(100000, 999999);
    $token = bin2hex(random_bytes(16));
    $data = $f; $data['password'] = password_hash($f['password'], PASSWORD_DEFAULT);
    if (!empty($in['agree'])) { require_once __DIR__ . '/terms.php'; $data['terms'] = TERMS_VERSION; $data['terms_at'] = date('Y-m-d H:i:s'); }
    insert('company_signups', ['token' => $token, 'email' => $f['email'], 'code' => $f['code'], 'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
        'otp_hash' => password_hash($otp, PASSWORD_DEFAULT), 'sent_at' => date('Y-m-d H:i:s'),
        'expires_at' => date('Y-m-d H:i:s', time() + SIGNUP_CODE_MINUTES * 60), 'ip' => client_ip()]);
    if (!signup_mail($f['email'], $f['owner_name'], $f['company_name'], $otp, $token)) {
        q("DELETE FROM company_signups WHERE token = ?", [$token]);
        return ['ok' => false, 'errors' => ['email' => 'The code could not be emailed. Check the address or try again later.']];
    }
    return ['ok' => true, 'token' => $token, 'email' => $f['email'], 'code' => $f['code']];
}

/** The code. The button opens register.php with the code filled in and a Copy button (an email itself cannot copy);
 *  the code is after the #, so it is in no server log. */
function signup_mail(string $email, string $owner, string $company, string $otp, string $token): bool
{
    $app = APP_NAME; $mins = SIGNUP_CODE_MINUTES;
    $link = mail_site('register?t=' . $token . '#' . $otp);
    $why = "You get this email because someone entered this address to open a shop on $app. If it was not you, ignore it: no shop is opened without the code.";
    $steps = ['Enter the OTP' => 'Type it on the sign-up page, or press the button above and it is filled in for you.', 'Your shop opens' => 'You get your own shop address and a welcome email with your username.', 'Sign in' => 'Use your email and the password you chose, on the website or in the Android app.'];
    // "OTP", "verification code" and the number in one plain sentence near the top: Gmail and phones then offer their own "Copy code"
    $line = ["The OTP to verify your email on $app is ", ". It is valid for $mins minutes and can be used only once."];
    $never = "Never share this OTP with anyone. $app and " . VENDOR_NAME . ' will not ask you for it by phone, email or WhatsApp.';
    $private = 'This email is meant only for the person it is addressed to. If it reached you by mistake, please delete it and tell us at ' . VENDOR_EMAIL . '.';
    return send_mail($email, "OTP verification code for your $app account",
        "Hello $owner,\n\n{$line[0]}$otp{$line[1]}\n\nOTP to open $company:\n\n    $otp\n\nOr open this page, where the OTP is filled in:\n$link\n\n" . mail_steps_text('What happens next', $steps) . "\n$never\n\n$private\n\n" . mail_foot_text($why),
        mail_page('OTP verification', "{$line[0]}$otp{$line[1]}", mail_p("Hello $owner,") . mail_p($line[0], $otp, $line[1])
            . mail_code($otp) . mail_button($link, 'Copy or use this OTP') . mail_p($never) . mail_steps('What happens next', $steps) . mail_p($private), $why));
}

/** After the code: the shop address, the username and how to start. */
function welcome_mail(string $email, string $owner, string $company, string $code, string $username): bool
{
    $app = APP_NAME; $days = trial_days();
    $login = company_url($code, 'admin/login');
    $addr = preg_replace('#^https?://#', '', rtrim(company_url($code), '/'));
    $why = "You get this email because you opened $company on $app. Keep it: it has your shop address.";
    $steps = ['Sign in' => 'Open your shop address and sign in with your email and password.', 'Fill in your shop details' => 'Settings → Company & Invoice: address, GSTIN, phone, logo and bank details. They are printed on every bill.',
        'Add your products' => 'Type them in, or take a photo of a purchase bill and let Billora read it.', 'Make the first bill' => 'Press Quick Bill, choose the products, then print it or send it on WhatsApp.',
        'Use it on your phone' => 'Install the Android app from codewemedia.com/downloads/billora and sign in with the same email and password.', 'Add your staff' => 'Settings → Users & Roles: give each person a login and choose what they may see.'];
    return send_mail($email, "$company is ready on $app",
        "Hello $owner,\n\n$company is ready. Your free trial runs for $days days with every feature.\n\nSign in: $login\nShop address: $addr\nUsername: $username\n\n" . mail_steps_text('How to start', $steps) . "\nNeed help? Write to " . VENDOR_EMAIL . ' or call ' . VENDOR_PHONE . ".\n\n" . mail_foot_text($why),
        mail_page("$company is ready", "Your shop address, username and first steps are inside. Free for $days days.", mail_p("Hello $owner,") . mail_p("Welcome to $app. Your shop is open, and your free trial runs for $days days with every feature.")
            . mail_facts(['Shop address' => $addr, 'Username' => $username, 'Email' => $email]) . mail_button($login, 'Sign in to my shop')
            . mail_steps('How to start', $steps) . mail_p('Need help? Write to ' . VENDOR_EMAIL . ' or call ' . VENDOR_PHONE . '.'), $why));
}

/** A waiting registration by its token (not finished, not expired), or null. */
function signup_get(string $token): ?array
{
    companies_ready();
    $s = one("SELECT * FROM company_signups WHERE token = ? AND done_at IS NULL AND expires_at > NOW()", [$token]);
    return $s ?: null;
}

/** Send a new code (at most once a minute). */
function signup_resend(string $token): array
{
    $s = signup_get($token);
    if (!$s) return ['ok' => false, 'error' => 'This registration has expired. Please fill in the form again.'];
    if (strtotime($s['sent_at']) > time() - 60) return ['ok' => false, 'error' => 'Please wait a minute before asking for a new code.'];
    $d = json_decode($s['data'], true);
    $otp = (string) random_int(100000, 999999);
    q("UPDATE company_signups SET otp_hash = ?, tries = 0, sent_at = NOW(), expires_at = ? WHERE id = ?",
        [password_hash($otp, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + SIGNUP_CODE_MINUTES * 60), $s['id']]);
    return signup_mail($s['email'], $d['owner_name'], $d['company_name'], $otp, $token) ? ['ok' => true] : ['ok' => false, 'error' => 'The code could not be emailed. Try again later.'];
}

/**
 * Step 2: the emailed code → the company is made (tables, settings, owner login, free trial).
 * Returns ['ok' => true, 'company' => code, 'username' => …, 'url' => …] or ['ok' => false, 'error' => …].
 */
function signup_verify(string $token, string $otp): array
{
    $s = signup_get($token);
    if (!$s) return ['ok' => false, 'error' => 'This registration has expired. Please fill in the form again.'];
    if ($s['tries'] >= SIGNUP_CODE_TRIES) return ['ok' => false, 'error' => 'Too many wrong codes. Ask for a new code.'];
    if (!password_verify(preg_replace('/\D/', '', $otp), $s['otp_hash'])) {
        q("UPDATE company_signups SET tries = tries + 1 WHERE id = ?", [$s['id']]);
        $left = SIGNUP_CODE_TRIES - $s['tries'] - 1;
        return ['ok' => false, 'error' => 'Wrong code.' . ($left > 0 ? " $left tries left." : ' Ask for a new code.')];
    }
    $d = json_decode($s['data'], true);
    if (scalar("SELECT 1 FROM companies WHERE code = ?", [$d['code']])) return ['ok' => false, 'error' => 'This company code was taken meanwhile. Please register again with another code.'];
    // claim the code first: a second click / request cannot make the same company twice
    $n = q("UPDATE company_signups SET done_at = NOW() WHERE id = ? AND done_at IS NULL", [$s['id']])->rowCount();
    if ($n !== 1) return ['ok' => false, 'error' => 'This registration is already finished.'];
    try {
        company_create($d);
    } catch (Throwable $e) {
        error_log('company_create ' . $d['code'] . ': ' . $e->getMessage());
        q("UPDATE company_signups SET done_at = NULL WHERE id = ?", [$s['id']]);
        return ['ok' => false, 'error' => 'Setting up your company failed. Please try again in a minute. (' . $e->getMessage() . ')'];
    }
    welcome_mail($d['email'], $d['owner_name'], $d['company_name'], $d['code'], $d['username']);
    return ['ok' => true, 'company' => $d['code'], 'name' => $d['company_name'], 'username' => $d['username'],
            'url' => company_url($d['code'], 'admin/login'), 'app_site' => preg_replace('#^https?://#', '', rtrim(company_url($d['code']), '/'))];
}

/** Make the company: its tables (c_<code>_…), settings, owner login and folders. Undone completely when anything fails. */
function company_create(array $d): void
{
    companies_ready();
    $code = $d['code'];
    $was = tenant();
    tenant_use($code);
    try {
        shop_fresh_tables();
        require_once __DIR__ . '/invoice_pdf.php';   // GST_STATES
        $state = GST_STATES[$d['state_code']] ?? throw new InvalidArgumentException('Unknown state code ' . $d['state_code']);
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', initials_of($d['company_name'])), 0, 4)) ?: 'INV';
        foreach (['company_name' => $d['company_name'], 'company_phone' => $d['phone'], 'company_email' => $d['email'],
                  'company_state_code' => $d['state_code'], 'company_state' => $state, 'company_gstin' => $d['gstin'],
                  'invoice_prefix' => strlen($prefix) >= 2 ? $prefix : 'INV', 'business_type' => 'general',
                  'setup_shop_done' => '1', 'setup_edition_done' => '1', 'demo_started_at' => date('Y-m-d H:i:s'),
                  'pdf_settings_ts' => (string) time()] as $k => $v) save_setting($k, (string) $v);
        save_setting('item_code_prefix', substr(strlen($prefix) >= 2 ? $prefix : 'INV', 0, 4));
        if (!empty($d['terms'])) save_setting('terms_accepted', json_encode(['v' => $d['terms'], 'at' => $d['terms_at'] ?? date('Y-m-d H:i:s'), 'where' => 'register', 'who' => $d['username']]));
        apply_business_defaults('general');
        require_once __DIR__ . '/login_directory.php';
        insert('users', ['name' => $d['owner_name'], 'username' => $d['username'], 'password_hash' => $d['password'], 'role' => 'admin']
            + (users_email_ready() && !login_dir_taken_here($d['email'], '') ? ['email' => strtolower($d['email'])] : []));   // the owner signs in with the email too
        foreach (['assets/uploads/c/' . $code, 'bills/c/' . $code] as $dir) if (!is_dir(APP_ROOT . '/' . $dir)) @mkdir(APP_ROOT . '/' . $dir, 0775, true);
        tenant_use_none($was);
        insert('companies', ['code' => $code, 'name' => mb_substr($d['company_name'], 0, 150), 'owner_name' => mb_substr($d['owner_name'], 0, 100),
            'email' => $d['email'], 'phone' => $d['phone'], 'business_type' => 'general', 'signup_ip' => client_ip()]);
        try { login_dir_check($d['email'], company_url($code)); } catch (Throwable $e) { /* listed later by tools/login_directory_sync.php */ }
    } catch (Throwable $e) {
        tenant_use_none($was);
        company_drop_tables($code);
        foreach (['assets/uploads/c/' . $code, 'bills/c/' . $code] as $dir) @rmdir(APP_ROOT . '/' . $dir);   // only if still empty
        throw $e;
    }
}

/** Back to the company before (or none). */
function tenant_use_none(string $was): void
{
    if ($was !== '') { tenant_use($was); return; }
    tenant('');
    settings_cache(true);
}

/** Every table of a company — only for undoing a failed set-up (and tests). */
function company_drop_tables(string $code): int
{
    if (!preg_match(TENANT_CODE_RE, $code)) return 0;
    $like = 'c\\_' . $code . '\\_%';
    $tables = array_column(all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ?", [$like]), 't');
    db()->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach ($tables as $t) db()->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $t) . '`');
    db()->exec("SET FOREIGN_KEY_CHECKS = 1");
    return count($tables);
}

/** "Sri Murugan Stores" → "SMS" */
function initials_of(string $name): string
{
    $out = '';
    foreach (preg_split('/\s+/', trim($name)) as $w) if ($w !== '' && ctype_alpha($w[0])) $out .= $w[0];
    return strtoupper($out);
}

/** Active companies registered with this email: [['base' => address, 'name' => …]] — for signin.php when no login carries the email. */
function companies_by_email(string $email): array
{
    companies_ready();
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [];
    return array_map(fn($r) => ['base' => company_url($r['code']), 'name' => $r['name']],
        all("SELECT code, name FROM companies WHERE email = ? AND status = 'active' ORDER BY id", [$email]));
}
