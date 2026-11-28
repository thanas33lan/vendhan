<?php
/**
 * Licensing: Demo, Professional and Enterprise editions.
 *
 *   Demo          the default. Works for DEMO_MINUTES after it starts, then every page shows "Site under construction —
 *                 licence invalid". Professional's limits plus a few more (EDITION_DENY), only the first 2 bills and
 *                 2 quotations, 1 login, and — on a copy set up as Demo by the installer — everything entered is
 *                 removed at the end of each day (demo_wipe_if_due()).
 *   Professional  needs a Professional licence key. No roles & privileges, no GST Monthly / Stock / Purchase /
 *                 Expenses / Customer reports, no bill-photo purchase entry, no offers, up to 3 logins.
 *   Enterprise    needs an Enterprise licence key. Everything.
 *
 * Keys are made on the licence server (the copy whose config/local.php holds LICENCE_SIGN_SECRET; the
 * "vendhan" login opens admin/licence/). A key is for one edition (VPRO-… / VENT-…) and works for ONE company:
 * the first copy that activates it uses it up. Activating asks the server (licence_api.php), which answers with a
 * licence token signed by its secret key; every copy checks that signature with LICENCE_PUBLIC_KEY, so editing the
 * database cannot turn a copy into Enterprise. The licence server itself is always Enterprise.
 *
 * Edition limits run through can() (includes/auth.php): a privilege the edition does not have is off for every
 * role, its menu entry hides and its page shows an "upgrade" card instead of "ask the admin".
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

/** Public half of the licence server's signing key (base64, Ed25519). Its secret half is LICENCE_SIGN_SECRET. */
const LICENCE_PUBLIC_KEY = '1NZQZqpoUYHD6gjd/MxUpeYYWAX+B7/A56m7C5mOb0w=';
/** The login that may open the licence manager (admin/licence/) on the licence server. */
const LICENCE_ADMIN_USER = 'vendhan';
/** How long a Demo works before it locks. */
const DEMO_MINUTES = 60;

/** [label, one line, icon, key prefix] */
const EDITIONS = [
    'demo'         => ['Demo',         'Try every everyday screen for an hour — no key needed', 'bi-rocket-takeoff', ''],
    'professional' => ['Professional', 'Everything a single shop needs to bill and keep stock', 'bi-briefcase',      'VPRO'],
    'enterprise'   => ['Enterprise',   'Every feature: privileges, GST & stock reports, more',  'bi-gem',            'VENT'],
];

/** Privileges an edition does not have (off for every role, whatever Settings → Roles says). Enterprise: none. */
const EDITION_DENY = [
    'professional' => ['reports.gst', 'reports.stock', 'reports.purchases', 'reports.expenses', 'reports.customers',
                       'purchases.scan', 'stock.offers'],
    'demo'         => ['reports.gst', 'reports.stock', 'reports.purchases', 'reports.expenses', 'reports.customers',
                       'purchases.scan', 'stock.offers',
                       'reports.sales', 'reports.export', 'items.import', 'site.manage', 'daybills.view', 'daybills.close',
                       'purchases.return', 'purchases.returns_view', 'suppliers.goods', 'stock.free', 'stock.waste',
                       'reminders.send', 'settings.messages', 'settings.language'],
];
/** Features that are not a privilege. 'privileges' = Settings → Roles & privileges (custom roles, switches). */
const EDITION_FEATURES_OFF = ['professional' => ['privileges'], 'demo' => ['privileges']];
/** Counted limits: how many rows a table may have (bills, quotations) and how many logins. Missing = no limit. */
const EDITION_LIMITS = [
    'professional' => ['users' => 3],
    'demo'         => ['invoices' => 2, 'quotations' => 2, 'users' => 1],
];
/** What each edition card lists in the installer and on the licence page: [text, included?] */
const EDITION_POINTS = [
    'demo' => [['Quick Bill, bills & quotations (first 2 each)', true], ['Stock, purchases, customers, suppliers', true],
               ['Business summary report', true], ['Works for 1 hour', true], ['Data is cleared every night', true],
               ['Reports downloads, Sales report, website', false], ['Day bills, returns, free & wastage', false]],
    'professional' => [['Unlimited bills & quotations', true], ['Stock, purchases, day bills, returns', true],
               ['Business summary & Sales report', true], ['WhatsApp reminders, website, downloads', true], ['Up to 3 logins', true],
               ['Roles & privileges', false], ['GST Monthly, Stock, Purchase, Expense & Customer reports', false], ['Bill-photo purchase entry, offers', false]],
    'enterprise' => [['Everything in Professional', true], ['Roles & privileges for your staff', true],
               ['GST Monthly for the accountant', true], ['Stock, Purchase, Expense & Customer reports', true],
               ['Purchase entry from a bill photo', true], ['Offers (buy N get M free)', true], ['Unlimited logins', true]],
];

// ---------------------------------------------------------------- the edition of this copy

/** Is this copy the licence server (holds the secret that matches LICENCE_PUBLIC_KEY)? */
function licence_is_server(): bool
{
    static $yes = null;
    if ($yes === null) {
        $yes = false;
        if (defined('LICENCE_SIGN_SECRET') && LICENCE_SIGN_SECRET !== '' && function_exists('sodium_crypto_sign_publickey_from_secretkey')) {
            $sec = base64_decode((string) LICENCE_SIGN_SECRET, true);
            try {
                $yes = $sec !== false && strlen($sec) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                    && hash_equals(base64_decode(LICENCE_PUBLIC_KEY), sodium_crypto_sign_publickey_from_secretkey($sec));
            } catch (Throwable $e) { $yes = false; }
        }
    }
    return $yes;
}

/** This copy's own id (made once, kept in settings). A licence token is valid only for the copy it was issued to. */
function install_id(): string
{
    $id = (string) setting('install_id', '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        $id = bin2hex(random_bytes(16));
        save_setting('install_id', $id);
    }
    return $id;
}

function b64url_enc(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64url_dec(string $s): string|false { return base64_decode(strtr($s, '-_', '+/'), true); }

/**
 * Check a licence token: signed by the licence server, for this copy, for a paid edition.
 * Returns its payload (k key, e edition, c company, i install id, t issued at) or null.
 */
function licence_verify_token(string $token, string $installId, string $publicKey = LICENCE_PUBLIC_KEY): ?array
{
    $parts = explode('.', trim($token));
    if (count($parts) !== 2) return null;
    [$body, $sig] = [b64url_dec($parts[0]), b64url_dec($parts[1])];
    $pub = base64_decode($publicKey, true);
    if ($body === false || $sig === false || $pub === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) return null;
    try { if (!sodium_crypto_sign_verify_detached($sig, $body, $pub)) return null; } catch (Throwable $e) { return null; }
    $p = json_decode($body, true);
    if (!is_array($p) || ($p['i'] ?? '') !== $installId || !in_array($p['e'] ?? '', ['professional', 'enterprise'], true)) return null;
    return $p;
}

/**
 * Where this copy stands:
 *   edition   demo | professional | enterprise
 *   status    server (the licence server) | active (valid licence) | demo (demo running) | expired (demo time over)
 *             | invalid (a licence is saved but does not check out) | setup (no database / no login yet)
 *   locked    true = every page shows "Site under construction — licence invalid"
 *   left      demo minutes left; key, company, since — of an active licence
 */
function licence_state(bool $fresh = false): array
{
    static $st = null;
    if ($st !== null && !$fresh) return $st;
    if (licence_is_server()) return $st = ['edition' => 'enterprise', 'status' => 'server', 'locked' => false, 'left' => null, 'key' => '', 'company' => company_name(), 'since' => ''];
    $st = ['edition' => 'demo', 'status' => 'setup', 'locked' => false, 'left' => DEMO_MINUTES, 'key' => '', 'company' => '', 'since' => ''];
    try {
        if ((int) scalar("SELECT COUNT(*) FROM users") === 0) return $st;   // setup wizard still running
        $token = (string) setting('licence_token', '');
        if ($token !== '') {
            $p = licence_verify_token($token, install_id());
            if ($p) return $st = ['edition' => $p['e'], 'status' => 'active', 'locked' => false, 'left' => null,
                                  'key' => (string) $p['k'], 'company' => (string) ($p['c'] ?? ''), 'since' => (string) setting('licence_activated_at', '')];
            return $st = ['status' => 'invalid', 'locked' => true, 'left' => 0, 'key' => (string) setting('licence_key', '')] + $st;
        }
        $start = strtotime((string) setting('demo_started_at', ''));
        if (!$start) { save_setting('demo_started_at', date('Y-m-d H:i:s')); $start = time(); }
        $left = (int) ceil(DEMO_MINUTES - (time() - $start) / 60);
        $st['status'] = $left > 0 ? 'demo' : 'expired';
        $st['locked'] = $left <= 0;
        $st['left'] = max(0, $left);
    } catch (PDOException $e) {
        // no database / tables yet: the setup wizard handles it
    }
    return $st;
}

function edition(): string { return licence_state()['edition']; }
function edition_label(?string $ed = null): string { return EDITIONS[$ed ?? edition()][0]; }
function is_demo(): bool { return edition() === 'demo'; }

/** Is this privilege missing from the edition (not the role)? */
function edition_denies(string $perm): bool
{
    return in_array($perm, EDITION_DENY[edition()] ?? [], true);
}

/** Does the edition have this non-privilege feature ('privileges')? */
function edition_has(string $feature): bool
{
    return !in_array($feature, EDITION_FEATURES_OFF[edition()] ?? [], true);
}

/** The edition's limit for 'invoices' / 'quotations' / 'users', or null = no limit. */
function edition_limit(string $what): ?int
{
    return EDITION_LIMITS[edition()][$what] ?? null;
}

/**
 * Message when one more bill / quotation / login would go over the edition's limit, else null.
 * $what: invoices | quotations | users
 */
function edition_limit_msg(string $what): ?string
{
    $max = edition_limit($what);
    if ($max === null) return null;
    $n = (int) scalar($what === 'users' ? "SELECT COUNT(*) FROM users WHERE active = 1" : "SELECT COUNT(*) FROM `$what`");
    if ($n < $max) return null;
    $name = ['invoices' => 'bills', 'quotations' => 'quotations', 'users' => 'logins'][$what];
    return 'The ' . e(edition_label()) . ' edition allows only ' . $max . ' ' . ($max === 1 ? rtrim($name, 's') : $name)
         . '. <a href="' . e(url('activate.php')) . '">Enter a licence key</a> to unlock more.';
}

/** Upgrade card shown instead of a page the edition does not have. */
function edition_upgrade_html(string $what, ?string $perm = null): string
{
    // the cheapest edition that has it: Professional lacks it too (or it is a feature like privileges) → Enterprise
    $need = edition() === 'professional' || $perm === null || in_array($perm, EDITION_DENY['professional'], true) ? 'Enterprise' : 'Professional or Enterprise';
    return '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5">'
         . '<div class="na-ico lic-ico"><i class="bi bi-gem"></i></div>'
         . '<h4 class="mt-3 mb-1">Not in the ' . e(edition_label()) . ' edition</h4>'
         . '<p class="text-muted mb-1"><strong>' . e($what) . '</strong> comes with the ' . $need . ' edition.</p>'
         . '<p class="text-muted small mb-4">Get a licence key from your software provider and enter it to unlock it at once — your data stays as it is.</p>'
         . '<a class="btn btn-primary" href="' . e(url('activate.php')) . '"><i class="bi bi-key"></i> Enter licence key</a> '
         . '<a class="btn btn-light" href="' . e(url(home_path())) . '">Go back</a>'
         . '</div></div>';
}

/** Stop the page here unless the edition has $feature. */
function need_feature(string $feature, string $label): void
{
    if (edition_has($feature)) return;
    http_response_code(403);
    if (defined('LAYOUT_OPEN')) { echo edition_upgrade_html($label); require __DIR__ . '/footer.php'; exit; }
    exit($label . ' is not in the ' . edition_label() . ' edition.');
}

/** Short text for the top bar: "Demo version · 42 min left". */
function demo_badge_text(): string
{
    $s = licence_state();
    return 'Demo version' . ($s['left'] !== null ? ' · ' . $s['left'] . ' min left' : '');
}

// ---------------------------------------------------------------- lock + nightly demo clean-up

/**
 * Runs on every request (includes/auth.php, index.php). Clears a Demo's data once a day and, when the demo time
 * is over or the licence does not check out, answers every page with "Site under construction — licence invalid".
 * Pages that must stay open (installer, licence page, licence API) define LICENCE_NO_GUARD first.
 */
function licence_guard(): void
{
    if (PHP_SAPI === 'cli' || defined('LICENCE_NO_GUARD')) return;
    static $done = false;
    if ($done) return;
    $done = true;
    $s = licence_state();
    if ($s['status'] === 'setup') return;
    if ($s['edition'] === 'demo') demo_wipe_if_due();
    if ($s['locked']) licence_lock_page($s);
}

/** Tables kept by the nightly Demo clean-up (logins, settings, roles); every other table is emptied. */
const DEMO_KEEP_TABLES = ['schema_migrations', 'users', 'settings', 'permissions', 'roles', 'role_permissions', 'expense_categories', 'licence_keys'];

/**
 * A Demo copy (chosen in the installer: setting demo_wipe = 1) is emptied once a day: every bill, product, customer …
 * entered that day is removed. Never on a copy that was licensed once (activation clears demo_wipe) or on the server.
 * Returns how many tables were emptied.
 */
function demo_wipe_if_due(bool $force = false): int
{
    if (licence_is_server() || setting('demo_wipe') !== '1' || setting('licence_token', '') !== '') return 0;
    if (!$force && setting('demo_wiped_on') === today()) return 0;
    if (!(int) scalar("SELECT GET_LOCK(?, 0)", ['demo_wipe_' . DB_NAME])) return 0;   // another request is doing it
    try {
        save_setting('demo_wiped_on', today());
        $tables = array_column(all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"), 't');
        $n = 0;
        q("SET FOREIGN_KEY_CHECKS = 0");
        foreach ($tables as $t) {
            if (in_array($t, DEMO_KEEP_TABLES, true)) continue;
            db()->exec("TRUNCATE TABLE `" . str_replace('`', '', $t) . "`");
            $n++;
        }
        q("SET FOREIGN_KEY_CHECKS = 1");
        return $n;
    } finally {
        q("SELECT RELEASE_LOCK(?)", ['demo_wipe_' . DB_NAME]);
    }
}

/** The "Site under construction — licence invalid" answer, for every page while locked. */
function licence_lock_page(array $s): never
{
    http_response_code(503);
    header('Retry-After: 3600');
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (str_contains($accept, 'application/json') || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
        header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => 'Licence invalid — enter a licence key at ' . url('activate.php')]));
    }
    $why = $s['status'] === 'expired' ? 'The demo period of ' . DEMO_MINUTES . ' minutes is over.' : 'The licence of this copy is not valid.';
    $shop = company_name();
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Site under construction · <?= e($shop) ?></title><meta name="robots" content="noindex">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
  :root { --bg: #0f172a; --card: rgba(255,255,255,.06); --line: rgba(255,255,255,.12); --txt: #e2e8f0; --mut: #94a3b8; --acc: #f59e0b; --brand: #3a57e8; }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; color: var(--txt); background: var(--bg);
         font: 15px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; overflow: hidden; }
  body::before, body::after { content: ""; position: fixed; width: 60vmax; height: 60vmax; border-radius: 50%; filter: blur(90px); opacity: .35; z-index: -1; }
  body::before { background: var(--brand); top: -25vmax; left: -20vmax; } body::after { background: var(--acc); bottom: -30vmax; right: -20vmax; opacity: .22; }
  .box { width: 100%; max-width: 520px; text-align: center; background: var(--card); border: 1px solid var(--line); border-radius: 22px; padding: 40px 28px; backdrop-filter: blur(12px); }
  .ico { width: 88px; height: 88px; margin: 0 auto 18px; border-radius: 24px; display: grid; place-items: center; font-size: 42px; color: #111;
         background: repeating-linear-gradient(-45deg, var(--acc) 0 14px, #fbbf24 14px 28px); box-shadow: 0 10px 40px rgba(245,158,11,.35); animation: bob 3s ease-in-out infinite; }
  @keyframes bob { 50% { transform: translateY(-6px) rotate(-3deg); } }
  h1 { margin: 0 0 6px; font-size: 1.7rem; letter-spacing: -.01em; } .shop { color: var(--mut); margin-bottom: 22px; }
  .why { display: inline-flex; gap: 8px; align-items: center; padding: 8px 14px; border-radius: 999px; background: rgba(239,68,68,.14); color: #fca5a5; font-weight: 600; font-size: .9rem; }
  p { color: var(--mut); margin: 16px 0 0; } a.btn { display: inline-flex; gap: 8px; align-items: center; margin-top: 26px; padding: 11px 22px; border-radius: 12px;
       background: var(--brand); color: #fff; text-decoration: none; font-weight: 600; } a.btn:hover { filter: brightness(1.1); }
  @media (prefers-reduced-motion: reduce) { .ico { animation: none; } }
</style></head>
<body><main class="box">
  <div class="ico"><i class="bi bi-cone-striped"></i></div>
  <h1>Site under construction</h1>
  <div class="shop"><?= e($shop) ?></div>
  <div class="why"><i class="bi bi-shield-exclamation"></i> Licence invalid</div>
  <p><?= e($why) ?> Please check back soon.</p>
  <a class="btn" href="<?= e(url('activate.php')) ?>"><i class="bi bi-key"></i> Owner? Enter licence key</a>
</main></body></html>
<?php
    exit;
}

// ---------------------------------------------------------------- licence keys (format) and activation (client side)

// Key layout:  VPRO-RRRRR-RRRRR-RRRRR-RRRRR-AAAAA-…-AAAAC
//   VPRO / VENT  edition
//   R × 20       random (100 bits) — this part identifies the key on the server ("core" key, VPRO-RRRRR-…-RRRRR)
//   A …          the licence server's address, Crockford base32 of "s"/"h" (https/http) + host/path
//   C            check character over everything before it, so a typo is caught before asking any server
// Keys without the address part (only the core) still work through LICENCE_SERVER_URL.
const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

function crock32_enc(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) if ($chunk !== '') $out .= CROCKFORD[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function crock32_dec(string $s): ?string
{
    $bits = '';
    foreach (str_split($s) as $c) {
        $i = strpos(CROCKFORD, $c);
        if ($i === false) return null;
        $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) $out .= chr(bindec(substr($bits, $i, 8)));
    return $out;
}

function licence_key_check_char(string $raw): string
{
    return CROCKFORD[crc32($raw) % 32];
}

/** "https://licence.example.com/vendhan/" → "slicence.example.com/vendhan"; '' when not an http(s) address. */
function licence_addr_pack(string $url): string
{
    if (!preg_match('#^(https?)://([A-Za-z0-9.\-]+(?::\d{1,5})?)(/[A-Za-z0-9._~\-/]*)?$#', trim($url), $m)) return '';
    return ($m[1] === 'https' ? 's' : 'h') . strtolower($m[2]) . rtrim($m[3] ?? '', '/');
}

/** Reverse of licence_addr_pack(): the app's base address with a trailing "/" (its licence_api.php is under it). */
function licence_addr_unpack(string $packed): ?string
{
    if (!preg_match('#^([sh])([a-z0-9.\-]+(?::\d{1,5})?)(/[A-Za-z0-9._~\-/]*)?$#', $packed, $m)) return null;
    return ($m[1] === 's' ? 'https' : 'http') . '://' . $m[2] . rtrim($m[3] ?? '', '/') . '/';
}

/** A full key from its core and the licence server's address (always the same for the same pair). */
function licence_key_full(string $core, ?string $serverAddr): string
{
    $raw = str_replace('-', '', $core);
    $packed = $serverAddr ? licence_addr_pack($serverAddr) : '';
    if ($packed === '') return $core;
    $raw .= crock32_enc($packed);
    $raw .= licence_key_check_char($raw);
    return substr($raw, 0, 4) . '-' . implode('-', str_split(substr($raw, 4), 5));
}

/**
 * Read a typed key (any case, spaces / dashes anywhere, O→0, I/L→1). Returns
 * ['core' => VPRO-…, 'edition' => professional|enterprise, 'server' => base address or null] or null when it is not a key
 * (or a typo broke its check character).
 */
function licence_key_parse(string $typed): ?array
{
    $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed));
    $k = substr($k, 0, 4) . strtr(substr($k, 4), ['O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V']);   // letters easily misread
    if (!preg_match('/^(VPRO|VENT)([0-9A-HJKMNP-TV-Z]{20})([0-9A-HJKMNP-TV-Z]*)$/', $k, $m)) return null;
    $core = $m[1] . '-' . implode('-', str_split($m[2], 5));
    $edition = $m[1] === 'VPRO' ? 'professional' : 'enterprise';
    if ($m[3] === '') return ['core' => $core, 'edition' => $edition, 'server' => null];
    if (strlen($m[3]) < 3 || licence_key_check_char($m[1] . $m[2] . substr($m[3], 0, -1)) !== substr($m[3], -1)) return null;
    $server = licence_addr_unpack((string) crock32_dec(substr($m[3], 0, -1)));
    return $server ? ['core' => $core, 'edition' => $edition, 'server' => $server] : null;
}

/** The core key (VPRO-RRRRR-RRRRR-RRRRR-RRRRR) of what was typed, or '' when it cannot be a key. */
function licence_key_normalise(string $key): string
{
    return licence_key_parse($key)['core'] ?? '';
}

/** Edition a key is for, from its prefix (VPRO → professional), or null. */
function licence_key_edition(string $key): ?string
{
    foreach (EDITIONS as $ed => $info) if ($info[3] !== '' && str_starts_with($key, $info[3] . '-')) return $ed;
    return null;
}

/** Licence server API for a parsed key: the address inside the key, else LICENCE_SERVER_URL from config. */
function licence_server_url(?array $parsedKey = null): string
{
    if (!empty($parsedKey['server'])) return $parsedKey['server'] . 'licence_api.php';
    return defined('LICENCE_SERVER_URL') ? trim((string) LICENCE_SERVER_URL) : '';
}

/** POST to the licence server at $u; returns its JSON answer or ['ok' => false, 'error' => …]. */
function licence_server_call(string $u, array $req): array
{
    if ($u === '') return ['ok' => false, 'error' => 'This key has no licence server address in it. Ask your software provider for a new key.'];
    $body = http_build_query($req);
    if (function_exists('curl_init')) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
                                CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_FOLLOWLOCATION => true]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
    } else {
        $raw = @file_get_contents($u, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 20, 'ignore_errors' => true,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n", 'content' => $body]]));
        $err = $raw === false ? 'no answer' : '';
    }
    if ($raw === false || $raw === '') return ['ok' => false, 'error' => 'Could not reach the licence server (' . ($err ?: 'no answer') . '). Check the internet connection and try again.'];
    $j = json_decode((string) $raw, true);
    return is_array($j) ? $j : ['ok' => false, 'error' => 'The licence server gave an answer this copy does not understand.'];
}

/**
 * Activate a key on this copy for $edition. On success the signed token is saved and the copy becomes that edition
 * straight away. Returns [ok, message].
 */
function licence_activate(string $typedKey, string $edition): array
{
    if (licence_is_server()) return [false, 'This copy is the licence server — it is always Enterprise.'];
    if (!in_array($edition, ['professional', 'enterprise'], true)) return [false, 'Choose Professional or Enterprise.'];
    $parsed = licence_key_parse($typedKey);
    if (!$parsed) return [false, 'This is not a valid licence key — check it for a typo. A key starts with ' . EDITIONS[$edition][3] . '- (copy and paste it if you can).'];
    $key = $parsed['core'];
    $kEd = $parsed['edition'];
    if ($kEd !== $edition) return [false, 'This key is for the ' . edition_label($kEd) . ' edition, not ' . edition_label($edition) . '. Choose ' . edition_label($kEd) . ' or use a ' . edition_label($edition) . ' key.'];
    $req = ['action' => 'activate', 'key' => $key, 'edition' => $edition, 'install_id' => install_id(), 'company' => company_name(),
            'gstin' => (string) setting('company_gstin', ''), 'phone' => (string) setting('company_phone', ''),
            'host' => (string) ($_SERVER['HTTP_HOST'] ?? gethostname()), 'app_url' => (string) ($_SERVER['HTTP_HOST'] ?? '') . BASE_URL];
    $r = licence_server_call(licence_server_url($parsed), $req);
    if (empty($r['ok'])) return [false, (string) ($r['error'] ?? 'The key was not accepted.')];
    $p = licence_verify_token((string) ($r['token'] ?? ''), install_id());
    if (!$p || $p['e'] !== $edition || $p['k'] !== $key) return [false, 'The licence server answered, but its licence does not check out. Ask your software provider.'];
    save_setting('licence_token', (string) $r['token']);
    save_setting('licence_key', licence_key_full($key, $parsed['server']));
    save_setting('licence_edition', $edition);
    save_setting('licence_activated_at', date('Y-m-d H:i:s'));
    save_setting('demo_wipe', '0');   // a copy that was licensed once is never cleared at night
    licence_state(true);
    return [true, edition_label($edition) . ' edition is on. Thank you!'];
}

// ---------------------------------------------------------------- licence server (only where LICENCE_SIGN_SECRET is)

/** Is the signed-in user allowed into the licence manager? */
function licence_manager_allowed(): bool
{
    $u = current_user();
    return licence_is_server() && $u && strtolower((string) $u['username']) === LICENCE_ADMIN_USER;
}

/** The address customer copies reach this licence server at (Licence Keys page; saved in settings). */
function licence_server_addr(): string
{
    $a = (string) setting('licence_server_addr', '');
    if ($a !== '') return $a;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;
}

/** A new random core key for an edition: VPRO-XXXXX-XXXXX-XXXXX-XXXXX (Crockford base32, 100 bits). */
function licence_key_new(string $edition): string
{
    $abc = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $s = '';
    for ($i = 0; $i < 20; $i++) $s .= $abc[random_int(0, 31)];
    return EDITIONS[$edition][3] . '-' . implode('-', str_split($s, 5));
}

/** Signed licence token for a copy (server only). */
function licence_sign(array $payload): string
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $sig = sodium_crypto_sign_detached($body, base64_decode((string) LICENCE_SIGN_SECRET));
    return b64url_enc($body) . '.' . b64url_enc($sig);
}

/**
 * Server side of an activation. A new key becomes "used" by this company and copy; a used key only works again for the
 * very copy that used it (e.g. it asks twice). Returns the API answer: ['ok' => true, 'token' => …] or ['ok' => false, 'error' => …].
 */
function licence_server_activate(array $req): array
{
    if (!licence_is_server()) return ['ok' => false, 'error' => 'This is not the licence server.'];
    $key = licence_key_normalise((string) ($req['key'] ?? ''));
    $edition = (string) ($req['edition'] ?? '');
    $iid = (string) ($req['install_id'] ?? '');
    $company = mb_substr(trim((string) ($req['company'] ?? '')), 0, 150);
    if ($key === '' || !preg_match('/^[a-f0-9]{32}$/', $iid)) return ['ok' => false, 'error' => 'This licence key is not valid.'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $k = one("SELECT * FROM licence_keys WHERE licence_key = ? FOR UPDATE", [$key]);
        $fail = match (true) {
            !$k => 'This licence key is not valid. Check it, or ask your software provider.',
            $k['status'] === 'revoked' => 'This licence key has been cancelled. Ask your software provider for a new one.',
            $k['edition'] !== $edition => 'This key is for the ' . edition_label($k['edition']) . ' edition, not ' . edition_label(isset(EDITIONS[$edition]) ? $edition : 'demo') . '.',
            $k['status'] === 'used' && $k['used_install_id'] !== $iid => 'This licence key was already used by ' . ($k['used_company'] ?: 'another company') . '. Each key works for one company only.',
            default => null,
        };
        if ($fail) {
            if ($k) q("UPDATE licence_keys SET last_try_at = NOW(), last_try_company = ? WHERE id = ?", [$company ?: null, $k['id']]);
            $pdo->commit();
            return ['ok' => false, 'error' => $fail];
        }
        if ($k['status'] === 'new') {
            q("UPDATE licence_keys SET status = 'used', used_at = NOW(), used_company = ?, used_gstin = ?, used_phone = ?, used_install_id = ?, used_host = ?, used_ip = ? WHERE id = ?",
              [$company ?: null, mb_substr(trim((string) ($req['gstin'] ?? '')), 0, 20) ?: null, mb_substr(trim((string) ($req['phone'] ?? '')), 0, 30) ?: null,
               $iid, mb_substr((string) ($req['app_url'] ?? $req['host'] ?? ''), 0, 190) ?: null, mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null, $k['id']]);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'error' => 'The licence server is not ready (database). Ask your software provider.'];
    }
    return ['ok' => true, 'edition' => $edition,
            'token' => licence_sign(['k' => $key, 'e' => $edition, 'c' => $company, 'i' => $iid, 't' => time()])];
}

/** Edition cards (installer and licence page). $current: edition to pre-select; $keys: show the key box. */
function edition_cards_html(string $current, string $typedKey = '', ?string $error = null): string
{
    ob_start(); ?>
    <div class="ed-pick" data-ed-pick>
      <?php foreach (EDITIONS as $ed => [$label, $line, $icon, $prefix]): ?>
        <input type="radio" class="btn-check" name="edition" id="ed_<?= $ed ?>" value="<?= $ed ?>" <?= $current === $ed ? 'checked' : '' ?>>
        <label class="ed-card ed-<?= $ed ?>" for="ed_<?= $ed ?>">
          <?php if ($ed === 'enterprise'): ?><span class="ed-ribbon">Best</span><?php endif; ?>
          <span class="ed-head"><span class="ed-ico"><i class="bi <?= $icon ?>"></i></span><span class="ed-check"><i class="bi bi-check-lg"></i></span></span>
          <strong class="ed-name"><?= e($label) ?></strong>
          <small class="ed-line"><?= e($line) ?></small>
          <span class="ed-tag"><?= $prefix ? '<i class="bi bi-key"></i> Licence key' : '<i class="bi bi-clock"></i> ' . DEMO_MINUTES . ' minutes · free' ?></span>
          <ul class="ed-points">
            <?php foreach (EDITION_POINTS[$ed] as [$t, $yes]): ?><li class="<?= $yes ? '' : 'no' ?>"><i class="bi <?= $yes ? 'bi-check-circle-fill' : 'bi-dash-circle' ?>"></i><?= e($t) ?></li><?php endforeach; ?>
          </ul>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="ed-key<?= $current === 'demo' ? ' d-none' : '' ?>" data-ed-key>
      <label class="form-label fw-semibold" for="licKey"><i class="bi bi-key"></i> Licence key for <span data-ed-name><?= e(edition_label($current === 'demo' ? 'professional' : $current)) ?></span></label>
      <input class="form-control form-control-lg font-monospace text-uppercase ed-key-input<?= $error ? ' is-invalid' : '' ?>" id="licKey" name="licence_key"
             value="<?= e($typedKey) ?>" placeholder="<?= EDITIONS[$current === 'demo' ? 'professional' : $current][3] ?>-XXXXX-XXXXX-… (paste the whole key)" autocomplete="off" spellcheck="false" maxlength="160">
      <?php if ($error): ?><div class="invalid-feedback d-block"><?= e($error) ?></div><?php endif; ?>
      <div class="form-text">Paste the whole key — it also tells this copy where the licence server is. Each key works for one company only and only for its edition.</div>
    </div>
    <script>
    (() => {
      const box = document.querySelector('[data-ed-pick]'); if (!box) return;
      const key = document.querySelector('[data-ed-key]'), inp = document.getElementById('licKey'), nm = document.querySelector('[data-ed-name]');
      const PFX = <?= json_encode(array_map(fn($x) => $x[3], EDITIONS)) ?>, LBL = <?= json_encode(array_map(fn($x) => $x[0], EDITIONS)) ?>;
      const sync = () => { const ed = (box.querySelector('input:checked') || {}).value || 'demo';
        key.classList.toggle('d-none', ed === 'demo'); if (ed !== 'demo') { nm.textContent = LBL[ed]; inp.placeholder = PFX[ed] + '-XXXXX-XXXXX-… (paste the whole key)'; }
        document.querySelectorAll('[data-ed-submit]').forEach(b => b.innerHTML = ed === 'demo' ? b.dataset.demo : b.dataset.key); };
      box.addEventListener('change', () => { sync(); if (!key.classList.contains('d-none')) inp.focus(); });
      inp.addEventListener('input', () => {   // type it any way: groups of 5 appear by themselves
        const raw = inp.value.toUpperCase().replace(/[^A-Z0-9]/g, ''); if (raw.length < 4) return;
        const g = raw.slice(4).match(/.{1,5}/g) || []; inp.value = raw.slice(0, 4) + (g.length ? '-' + g.join('-') : '');
        const p = raw.slice(0, 4), ed = Object.keys(PFX).find(k => PFX[k] === p); if (ed && !box.querySelector('#ed_' + ed).checked) { box.querySelector('#ed_' + ed).checked = true; sync(); }
      });
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', sync); else sync();   // the submit button comes after this script
    })();
    </script>
    <?php return (string) ob_get_clean();
}
