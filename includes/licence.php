<?php
/**
 * Licensing: Demo, Professional and Enterprise editions.
 *
 *   Demo          the default. Works for DEMO_MINUTES after it starts, then every page shows "Site under construction —
 *                 licence invalid". Professional's limits plus a few more (EDITION_DENY), only the first 2 bills and
 *                 2 quotations, 1 login, and — on a copy set up as Demo by the installer — everything entered is
 *                 removed at the end of each day (demo_wipe_if_due()).
 *   Professional  needs a Professional licence key. Everything a shop bills with (also sales returns, delivery
 *                 challans, proforma invoices, purchase orders, cash & bank, cheques, GST Monthly, GSTR-1 / 3B, day
 *                 book, profit & loss, godowns). No roles & privileges, no Stock / Purchase / Expenses / Customer
 *                 reports, no bill-photo purchase entry, no offers, no group quotations, up to 3 logins.
 *   Enterprise    needs an Enterprise licence key. Everything.
 *
 * Keys are made on the licence server (the copy whose config/local.php holds LICENCE_SIGN_SECRET; the
 * "vendhan" login opens admin/licence/). A key is for one edition (VPRO-… / VENT-… / VPRM-…) and works for ONE company:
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
/** A licensed copy asks the licence server whether its key is still good at most this often (seconds) — on page loads. */
const LICENCE_CHECK_EVERY = 600;
/** … and open pages every minute (admin/api/licence_ping.php) — the fallback when the server cannot reach this copy. */
const LICENCE_PING_EVERY = 60;
/** Open pages look at this copy's own licence state this often (seconds; cheap — no call to the licence server). When the
 *  provider cancels / restores a key the server tells the copy at once (licence_notify.php), so pages react within seconds. */
const LICENCE_PAGE_PING = 5;
/** Chat uploads: photos and PDFs up to 5 MB. */
const LICENCE_CHAT_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'];
const LICENCE_CHAT_MAX = 5 * 1024 * 1024;

/** [label, one line, icon, key prefix] */
const EDITIONS = [
    'demo'         => ['Demo',         'Try every everyday screen for an hour — no key needed', 'bi-rocket-takeoff', ''],
    'professional' => ['Professional', 'Billing, GST returns, returns, challans, cash & bank — for a single shop', 'bi-briefcase', 'VPRO'],
    'enterprise'   => ['Enterprise',   'Every feature: privileges, GST & stock reports, more',  'bi-gem',            'VENT'],
    'premium'      => ['Premium',      'Enterprise + posters, AI look and the finest designs', 'bi-stars', 'VPRM'],
];
/** Editions sold with a licence key (Demo needs none), lowest first. The licence server itself runs the top one. */
const PAID_EDITIONS = ['professional', 'enterprise', 'premium'];

/** Privileges an edition does not have (off for every role, whatever Settings → Roles says). Enterprise: none. */
const EDITION_DENY = [
    // GST Monthly / GST returns are in Professional (since V037, to match the billing apps shops compare us with)
    'professional' => ['reports.stock', 'reports.purchases', 'reports.expenses', 'reports.customers',
                       'purchases.scan', 'stock.offers'],
    'demo'         => ['reports.gst', 'reports.stock', 'reports.purchases', 'reports.expenses', 'reports.customers',
                       'purchases.scan', 'stock.offers', 'reports.pnl', 'reports.daybook', 'books.view', 'books.manage',
                       'reports.sales', 'reports.export', 'items.import', 'site.manage', 'daybills.view', 'daybills.close',
                       'purchases.return', 'purchases.returns_view', 'suppliers.goods', 'stock.free', 'stock.waste',
                       'reminders.send', 'settings.messages', 'settings.language',
                       'expenses.view', 'expenses.add', 'expenses.delete'],
];
/** Features that are not a privilege. 'privileges' = Settings → Roles & privileges (custom roles, switches);
 *  'themes' = the Modern style (dark mode, colours, animations) — Demo stays Classic;
 *  'shortcuts' = keyboard shortcuts (G / N + letter, Ctrl+K, /, ?, Ctrl+B) and their hints;
 *  'group_quotes' = Group Quotations (one price list for several customers) — Enterprise and Premium;
 *  'templates' = the five bill / receipt / WhatsApp designs, changing the app's menu, own background picture — Enterprise and Premium;
 *  'posters' = posters, status pictures and flex banners of a product + the Premium designs — Premium only;
 *  'voice' = voice control (speak commands, bills, questions) and 'ai' = the AI model behind it — Premium only;
 *  switched off everywhere for now, see VOICE_ON. */
/**
 * Voice control, app and website. false = off in every edition, also on the licence server: no button, no page script, no
 * mention on the edition cards. true brings it back; the texts about it are in git (before app 1.64: EDITION_POINTS here,
 * product_page.php). The recorded orders of route collection are something else and stay.
 */
const VOICE_ON = false;
const EDITION_FEATURES_OFF = ['enterprise'   => ['voice', 'ai', 'calc_photo', 'posters'],
                              'professional' => ['privileges', 'group_quotes', 'voice', 'ai', 'calc_photo', 'templates', 'posters'],
                              'demo'         => ['privileges', 'themes', 'shortcuts', 'group_quotes', 'voice', 'ai', 'calc_photo', 'app_messages', 'templates', 'posters']];
/**
 * Features the owner can switch on / off per edition (licence server → Edition Features, admin/licence/editions.php).
 * The defaults are EDITION_FEATURES_OFF above; the owner's choices go to every copy with its licence check / message
 * sync (setting edition_switches) and win over the defaults. 'calc_photo' = the app calculator's "Check a photo" (AI);
 * 'app_messages' = the admin sends messages to the shop's users.
 */
const EDITION_SWITCHES = ['calc_photo' => 'Calculator: check a photo with AI (app)', 'voice' => 'Voice assistant',
    'app_messages' => 'Admin sends messages to users (app + website)', 'group_quotes' => 'Group quotations',
    'templates' => 'Bill, receipt and WhatsApp designs, own app menu and background', 'posters' => 'Posters, status pictures and flex banners + Premium designs',
    'privileges' => 'Roles & privileges', 'themes' => 'Modern theme (dark mode, colours)', 'shortcuts' => 'Keyboard shortcuts'];
/** Counted limits: how many rows a table may have (bills, quotations) and how many logins. Missing = no limit. */
const EDITION_LIMITS = [
    'professional' => ['users' => 3],
    'demo'         => ['invoices' => 2, 'quotations' => 2, 'users' => 1],
];
/** What each edition card lists in the installer and on the licence page: [text, included?] */
const EDITION_POINTS = [
    'demo' => [['Quick Bill, bills, stock, purchases & customers', true], ['Works for 1 hour', true], ['Data is cleared every night', true], ['Bills & quotations: first 2 each', true],
               ['1 login', true], ['Chat with your software provider', true], ['Report downloads', false], ['Modern theme & keyboard shortcuts', false],
               ['AI reads supplier bills (photo / PDF)', false], ['AI fills new supplier / customer / product from a photo', false]],
    'professional' => [['Unlimited bills, quotations & proforma invoices', true], ['Sales returns (credit notes), delivery challans', true],
               ['Stock, godowns, purchases, purchase orders, returns', true], ['GST Monthly, GSTR-1 & GSTR-3B files', true],
               ['Cash & bank books, cheques, day book, profit & loss', true],
               ['Business summary & Sales report', true], ['WhatsApp reminders, website, downloads', true], ['Up to 3 logins', true], ['Chat with your software provider', true],
               ['Roles & privileges', false], ['Stock, Purchase, Expense & Customer reports', false], ['Offers (buy N get M free)', false],
               ['AI reads supplier bills (photo / PDF)', false], ['AI fills new supplier / customer / product from a photo', false], ['Group quotations', false]],
    'enterprise' => [['Everything in Professional', true], ['Roles & privileges for your staff', true],
               ['Stock, Purchase, Expense & Customer reports', true],
               ['AI reads supplier bills: photo or PDF → purchase, kept with it', true],
               ['AI fills a new supplier (from their bill), customer (shop board / visiting card) or product (its label) from a photo', true],
               ['5 bill designs, 5 receipt designs, 5 WhatsApp receipt designs', true], ['Choose the app\'s menu: show, hide and arrange; your own background', true],
               ['AI usage page: what each reading cost', true],
               ['Offers (buy N get M free)', true],
               ['Group quotations (one price list, many customers)', true], ['Unlimited logins', true],
               ['Chat with your software provider', true], ['Posters and flex banners', false]],
    'premium' => [['Everything in Enterprise', true],
               ['Calculator checks a photo of a hand-written bill (✓ right / ✗ wrong)', true],
               ['Posters for WhatsApp status, Instagram, Facebook and flex banners', true], ['Premium bill, receipt and WhatsApp designs, AI look of the app', true],
               ['No AI subscription for you — included', true]],
];
/** The short list shown on the product website and the licence page: 4 highlights per edition (full list: EDITION_POINTS). */
const EDITION_HIGHLIGHTS = [
    'demo'         => ['Every everyday screen', '1 hour, no key needed', 'First 2 bills & quotations', 'Chat with us'],
    'professional' => ['Unlimited GST & cash bills', 'Stock, purchases & returns', 'GSTR-1, GSTR-3B & books', 'Up to 3 logins'],
    'enterprise'   => ['Everything in Professional', 'AI reads supplier bills', '5 bill designs, own menu', 'Staff roles & all reports', 'Unlimited logins'],
    'premium'      => ['Everything in Enterprise', 'Posters & flex banners', 'Premium bill & receipt designs', 'AI look of the app', 'AI photo calculator'],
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
    if (!is_array($p) || ($p['i'] ?? '') !== $installId || !in_array($p['e'] ?? '', PAID_EDITIONS, true)) return null;
    return $p;
}

/**
 * Where this copy stands:
 *   edition   demo | professional | enterprise
 *   status    server (the licence server) | active (valid licence) | demo (demo running) | expired (demo time over)
 *             | invalid (a licence is saved but does not check out) | revoked (the provider cancelled the key: reason)
 *             | setup (no database / no login yet)
 *   locked    true = every page shows "Site under construction — licence invalid"
 *   left      demo minutes left; key, company, since — of an active licence
 */
function licence_state(bool $fresh = false): array
{
    static $st = null;
    if ($st !== null && !$fresh) return $st;
    // the licence server (the software provider's own copy, "vendhan" login) has everything: the top edition
    if (licence_is_server()) return $st = ['edition' => 'premium', 'status' => 'server', 'locked' => false, 'left' => null, 'key' => '', 'company' => company_name(), 'since' => ''];
    $st = ['edition' => 'demo', 'status' => 'setup', 'locked' => false, 'left' => DEMO_MINUTES, 'key' => '', 'company' => '', 'since' => ''];
    try {
        if ((int) scalar("SELECT COUNT(*) FROM users") === 0) return $st;   // setup wizard still running
        $token = (string) setting('licence_token', '');
        if ($token !== '') {
            $p = licence_verify_token($token, install_id());
            if ($p) {
                $st = ['edition' => $p['e'], 'status' => 'active', 'locked' => false, 'left' => null,
                       'key' => (string) $p['k'], 'company' => (string) ($p['c'] ?? ''), 'since' => (string) setting('licence_activated_at', '')];
                // cancelled by the software provider (licence_remote_check): locked until they restore it or a new key is entered
                $rv = json_decode((string) setting('licence_revoked', ''), true);
                if (is_array($rv)) $st = ['status' => 'revoked', 'locked' => true, 'reason' => (string) ($rv['reason'] ?? ''), 'revoked_at' => (string) ($rv['at'] ?? '')] + $st;
                return $st;
            }
            return $st = ['status' => 'invalid', 'locked' => true, 'left' => 0, 'key' => (string) setting('licence_key', '')] + $st;
        }
        $start = strtotime((string) setting('demo_started_at', ''));
        if (!$start) { save_setting('demo_started_at', date('Y-m-d H:i:s')); $start = time(); }
        $mins = multi_company() ? trial_days() * 1440 : DEMO_MINUTES;   // a registered company: a free trial of some days
        $left = (int) ceil($mins - (time() - $start) / 60);
        $st['status'] = $left > 0 ? 'demo' : 'expired';
        $st['locked'] = $left <= 0;
        $st['left'] = max(0, $left);
        if (multi_company()) {
            $st['left_days'] = (int) ceil(max(0, $left) / 1440);
            // the mobile app is not limited during the trial (user, 2026-12-03); the website keeps the Demo limits
            if (!$st['locked'] && defined('MOBILE_API')) $st['edition'] = 'premium';
        }
    } catch (PDOException $e) {
        // no database / tables yet: the setup wizard handles it
    }
    return $st;
}

/** Free trial of a company registered on a multi-company copy: TRIAL_DAYS (local.php), else 14 days. */
function trial_days(): int { return defined('TRIAL_DAYS') ? max(1, (int) TRIAL_DAYS) : 14; }

/** "3 days" / "1 day" / "42 minutes" left of the trial or demo. */
function demo_left_text(?array $s = null): string
{
    $s ??= licence_state();
    if (isset($s['left_days'])) return $s['left_days'] . ' day' . ($s['left_days'] === 1 ? '' : 's');
    return $s['left'] . ' minute' . ($s['left'] === 1 ? '' : 's');
}

function edition(): string { return licence_state()['edition']; }
function edition_label(?string $ed = null): string { return EDITIONS[$ed ?? edition()][0]; }
function is_demo(): bool { return edition() === 'demo'; }

/** Is this privilege missing from the edition (not the role)? */
function edition_denies(string $perm): bool
{
    // a Billora company on its free trial may try AI bill reading (its monthly AI limit applies — includes/ai.php)
    if ($perm === 'purchases.scan' && multi_company() && licence_state()['status'] === 'demo' && !licence_state()['locked']) return false;
    return in_array($perm, EDITION_DENY[edition()] ?? [], true);
}

/** Does the edition have this non-privilege feature ('privileges')? */
function edition_has(string $feature): bool
{
    if ($feature === 'voice' && !VOICE_ON) return false;
    $o = licence_is_server() ? [] : edition_switches();   // the owner's own site always has everything
    if (isset($o[$feature][edition()])) return (bool) $o[$feature][edition()];   // the owner switched it (licence server)
    return !in_array($feature, EDITION_FEATURES_OFF[edition()] ?? [], true);
}

/** The owner's switches: [feature => [edition => bool]] (only features in EDITION_SWITCHES). */
function edition_switches(): array
{
    static $cache = null, $raw = null;
    try { $now = (string) setting('edition_switches', ''); } catch (Throwable $e) { $now = ''; }
    if ($cache !== null && $raw === $now) return $cache;
    $raw = $now;
    $j = json_decode($now, true);
    $cache = [];
    if (is_array($j)) foreach ($j as $f => $eds) {
        if (!isset(EDITION_SWITCHES[$f]) || !is_array($eds)) continue;
        foreach ($eds as $ed => $on) if (isset(EDITIONS[$ed])) $cache[$f][$ed] = (bool) $on;
    }
    return $cache;
}

/** Copy: take the owner's switches from a licence-server answer (check / owner_sync). */
function edition_switches_apply(array $r): void
{
    if (!isset($r['features']) || !is_array($r['features']) || licence_is_server()) return;
    $v = json_encode($r['features']);
    if ((string) setting('edition_switches', '') !== $v) save_setting('edition_switches', $v);
}

/** Licence server: what to tell copies ([] when the owner changed nothing). */
function edition_switches_out(): array
{
    return edition_switches();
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
    // the cheapest edition that has it
    $need = in_array($what, ['Voice control', 'AI'], true) ? 'Premium'
        : (edition() === 'professional' || $perm === null || in_array($perm, EDITION_DENY['professional'], true) ? 'Enterprise or Premium' : 'Professional, Enterprise or Premium');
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
    if (isset($s['left_days'])) return 'Free trial · ' . demo_left_text($s) . ' left';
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
    elseif (licence_remote_check(LICENCE_CHECK_EVERY)) $s = licence_state(true);   // the key may have been cancelled / restored
    if ($s['status'] === 'revoked') {
        // the shop's admin signs in and talks to the provider on the licence page; every other page goes there
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        if (str_ends_with($script, '/admin/login.php') || str_ends_with($script, '/admin/forgot.php') || str_ends_with($script, '/admin/logout.php')) return;
        // signed-in staff go to the licence page; visitors of the public site just see "under construction"
        if (function_exists('current_user') && current_user() && !str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') && !str_contains($script, '/api/')) {
            header('Location: ' . url('activate.php'), true, 302);
            exit;
        }
    }
    if ($s['locked']) licence_lock_page($s);
}

/** Tables kept by the nightly Demo clean-up (logins, settings, roles); every other table is emptied. */
const DEMO_KEEP_TABLES = ['schema_migrations', 'users', 'settings', 'permissions', 'roles', 'role_permissions', 'expense_categories', 'licence_keys', 'licence_messages'];

/**
 * A Demo copy (chosen in the installer: setting demo_wipe = 1) is emptied once a day: every bill, product, customer …
 * entered that day is removed. Never on a copy that was licensed once (activation clears demo_wipe) or on the server.
 * Returns how many tables were emptied.
 */
function demo_wipe_if_due(bool $force = false): int
{
    if (multi_company() || licence_is_server() || setting('demo_wipe') !== '1' || setting('licence_token', '') !== '') return 0;   // never on a shared database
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
        $act = licence_self_url() . 'activate.php';
        exit(json_encode(['ok' => false, 'locked' => true, 'activate_url' => $act,
            'error' => ($s['status'] === 'expired' && multi_company() ? 'Your free trial is over.' : 'Licence invalid.') . ' Enter a licence key on the website: ' . $act]));
    }
    $why = match ($s['status']) {
        'expired' => multi_company() ? 'The free trial is over.' : 'The demo period of ' . DEMO_MINUTES . ' minutes is over.',
        'revoked' => 'The licence of this copy has been cancelled.',
        default   => 'The licence of this copy is not valid.',
    };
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
  <?= function_exists('vendor_credit_line') ? vendor_credit_line() : '' ?>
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
    if (!preg_match('/^(VPRO|VENT|VPRM)([0-9A-HJKMNP-TV-Z]{20})([0-9A-HJKMNP-TV-Z]*)$/', $k, $m)) return null;
    $core = $m[1] . '-' . implode('-', str_split($m[2], 5));
    $edition = ['VPRO' => 'professional', 'VENT' => 'enterprise', 'VPRM' => 'premium'][$m[1]];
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

/**
 * POST to $u. $req may hold a CURLFile (an upload, sent as multipart — needs curl). Returns [body|false, content type, error].
 */
function licence_http(string $u, array $req, int $timeout = 20): array
{
    $multipart = (bool) array_filter($req, fn($v) => $v instanceof CURLFile);
    if (function_exists('curl_init')) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $multipart ? $req : http_build_query($req), CURLOPT_RETURNTRANSFER => true,
                                CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(8, $timeout), CURLOPT_FOLLOWLOCATION => true]);
        $raw = curl_exec($ch);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$raw, $type, $err];
    }
    if ($multipart) return [false, '', 'sending files needs the PHP curl extension'];
    $raw = @file_get_contents($u, false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($req)]]));
    $type = '';
    foreach ($http_response_header ?? [] as $h) if (stripos($h, 'Content-Type:') === 0) $type = trim(substr($h, 13));
    return [$raw, $type, $raw === false ? 'no answer' : ''];
}

/** POST to the licence server at $u; returns its JSON answer or ['ok' => false, 'error' => …]. */
function licence_server_call(string $u, array $req, int $timeout = 20): array
{
    if ($u === '') return ['ok' => false, 'error' => 'This key has no licence server address in it. Ask your software provider for a new key.'];
    [$raw, , $err] = licence_http($u, $req, $timeout);
    if ($raw === false || $raw === '') return ['ok' => false, 'offline' => true, 'error' => 'Could not reach the licence server (' . ($err ?: 'no answer') . '). Check the internet connection and try again.'];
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
    if (!in_array($edition, PAID_EDITIONS, true)) return [false, 'Choose Professional, Enterprise or Premium.'];
    $parsed = licence_key_parse($typedKey);
    if (!$parsed) return [false, 'This is not a valid licence key — check it for a typo. A key starts with ' . EDITIONS[$edition][3] . '- (copy and paste it if you can).'];
    $key = $parsed['core'];
    $kEd = $parsed['edition'];
    if ($kEd !== $edition) return [false, 'This key is for the ' . edition_label($kEd) . ' edition, not ' . edition_label($edition) . '. Choose ' . edition_label($kEd) . ' or use a ' . edition_label($edition) . ' key.'];
    $req = ['action' => 'activate', 'key' => $key, 'edition' => $edition, 'install_id' => install_id(), 'company' => company_name(),
            'gstin' => (string) setting('company_gstin', ''), 'phone' => (string) setting('company_phone', ''),
            'host' => (string) ($_SERVER['HTTP_HOST'] ?? gethostname()), 'app_url' => licence_self_url()];
    $r = licence_server_call(licence_server_url($parsed), $req);
    if (empty($r['ok'])) return [false, (string) ($r['error'] ?? 'The key was not accepted.')];
    $p = licence_verify_token((string) ($r['token'] ?? ''), install_id());
    if (!$p || $p['e'] !== $edition || $p['k'] !== $key) return [false, 'The licence server answered, but its licence does not check out. Ask your software provider.'];
    save_setting('licence_token', (string) $r['token']);
    save_setting('licence_key', licence_key_full($key, $parsed['server']));
    save_setting('licence_edition', $edition);
    save_setting('licence_activated_at', date('Y-m-d H:i:s'));
    save_setting('demo_wipe', '0');   // a copy that was licensed once is never cleared at night
    save_setting('licence_revoked', '');   // a new key ends a cancellation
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
          <?php if ($ed === 'premium'): ?><span class="ed-ribbon">Best</span><?php elseif ($ed === 'enterprise'): ?><span class="ed-ribbon ed-ribbon-pop">Popular</span><?php endif; ?>
          <span class="ed-head"><span class="ed-ico"><i class="bi <?= $icon ?>"></i></span><span class="ed-check"><i class="bi bi-check-lg"></i></span></span>
          <strong class="ed-name"><?= e($label) ?></strong>
          <small class="ed-line"><?= e($line) ?></small>
          <span class="ed-tag"><?= $prefix ? '<i class="bi bi-key"></i> Licence key' : '<i class="bi bi-clock"></i> ' . DEMO_MINUTES . ' minutes · free' ?></span>
          <ul class="ed-points">
            <?php foreach (EDITION_HIGHLIGHTS[$ed] as $t): ?><li><i class="bi bi-check-circle-fill"></i><?= e($t) ?></li><?php endforeach; ?>
          </ul>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="ed-key<?= $current === 'demo' ? ' d-none' : '' ?>" data-ed-key>
      <label class="form-label fw-semibold" for="licKey"><i class="bi bi-key"></i> Licence key for <span data-ed-name><?= e(edition_label($current === 'demo' ? 'professional' : $current)) ?></span></label>
      <div class="input-group input-group-lg">
        <input class="form-control font-monospace text-uppercase ed-key-input<?= $error ? ' is-invalid' : '' ?>" id="licKey" name="licence_key"
               value="<?= e($typedKey) ?>" placeholder="<?= EDITIONS[$current === 'demo' ? 'professional' : $current][3] ?>-XXXXX-XXXXX-… (paste the whole key)" autocomplete="off" spellcheck="false" maxlength="160">
        <button type="button" class="btn btn-outline-primary" data-key-paste title="Paste the key you copied" aria-label="Paste licence key"><i class="bi bi-clipboard"></i> Paste</button>
      </div>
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
      // Paste button: reads the clipboard (works on https:// and localhost; elsewhere the browser does not allow it → Ctrl+V hint)
      const pb = document.querySelector('[data-key-paste]');
      if (pb) pb.addEventListener('click', async () => {
        const hint = () => { inp.focus(); inp.select(); pb.innerHTML = '<i class="bi bi-keyboard"></i> Press Ctrl+V'; setTimeout(() => { pb.innerHTML = '<i class="bi bi-clipboard"></i> Paste'; }, 2500); };
        if (!navigator.clipboard || !navigator.clipboard.readText) return hint();
        try {
          const txt = (await navigator.clipboard.readText()).trim();
          if (!txt) return hint();
          inp.value = txt; inp.dispatchEvent(new Event('input', { bubbles: true })); inp.focus();
          pb.innerHTML = '<i class="bi bi-clipboard-check"></i> Pasted'; setTimeout(() => { pb.innerHTML = '<i class="bi bi-clipboard"></i> Paste'; }, 1500);
        } catch (e) { hint(); }
      });
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', sync); else sync();   // the submit button comes after this script
    })();
    </script>
    <?php return (string) ob_get_clean();
}

// ---------------------------------------------------------------- cancelled keys + support chat with the software provider
// Customer copy: licence_remote_check() asks the server (action=check) whether its key is still good and whether the
// provider wrote — on page loads every LICENCE_CHECK_EVERY seconds, from open pages every LICENCE_PING_EVERY
// (admin/api/licence_ping.php); the server also pushes a cancel / restore / reply at once (licence_notify.php).
// Only an explicit "revoked" for this very copy locks it: no internet, a slow server or a key the server does not
// know changes nothing.
// Support chat: EVERY copy (all editions, also Demo without a key) can message the provider — the floating chat
// button on every page and the licence page (licence_chat.php → the server). A copy proves who it is with its install
// id + a secret it made itself (setting support_secret); a licensed copy may also prove it with its key.
// Licence server: conversations in support_threads (V029), messages in licence_messages (V028), files in the
// database; the provider answers in Support Inbox (admin/licence/messages.php).

/** This copy's own licence, for talking to the licence server: [api url, core key, install id], or null. */
function licence_client_auth(): ?array
{
    if (licence_is_server() || (string) setting('licence_token', '') === '') return null;
    $p = licence_key_parse((string) setting('licence_key', ''));
    $u = $p ? licence_server_url($p) : '';
    return $u !== '' ? [$u, $p['core'], install_id()] : null;
}

/** A copy opened on this computer (127.0.0.1 / localhost — a developer's test): it never reports to the provider. */
function licence_local_copy(): bool
{
    $h = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return in_array($h, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || str_ends_with($h, '.localhost');
}

/** Where this copy messages its software provider (licence_api.php), or '' — none set, this is the server itself, or a local test copy. */
function support_api_url(): string
{
    if (licence_is_server() || licence_local_copy()) return '';
    $p = licence_key_parse((string) setting('licence_key', ''));
    if ($p && $p['server']) return $p['server'] . 'licence_api.php';
    $u = defined('SUPPORT_SERVER_URL') ? trim((string) SUPPORT_SERVER_URL) : '';
    if ($u === '') return '';
    return rtrim($u, '/') . '/licence_api.php';
}

/** This copy's support secret (made once; only its hash is kept on the server). */
function support_secret(): string
{
    $s = (string) setting('support_secret', '');
    if (!preg_match('/^[a-f0-9]{64}$/', $s)) { $s = bin2hex(random_bytes(32)); save_setting('support_secret', $s); }
    return $s;
}

/** What this copy tells the server about itself with every support / licence call. */
function support_auth_fields(): array
{
    $f = ['install_id' => install_id(), 'secret' => support_secret(), 'company' => company_name(), 'edition' => edition(),
          'phone' => (string) setting('company_phone', '')];
    if (!empty($_SERVER['HTTP_HOST'])) $f['app_url'] = licence_self_url();   // lets the server tell this copy at once
    if ($a = licence_client_auth()) $f['key'] = $a[1];
    return $f;
}

/** Apply a server answer (check / chat_list) to this copy: cancelled or not, unread messages. True when that changed. */
function licence_apply_status(array $r): bool
{
    if (empty($r['ok']) || !isset($r['status'])) return false;
    require_once __DIR__ . '/ai.php';
    ai_apply_server_answer($r);   // the provider switched the AI off / on for this copy
    edition_switches_apply($r);   // the owner's per-edition feature switches (app 1.28)
    if (isset($r['unread'])) save_setting('licence_chat_unread', (string) max(0, (int) $r['unread']));
    if (array_key_exists('provider_ago', $r))   // when the provider was last online (kept as this copy's own clock time)
        save_setting('provider_seen_at', $r['provider_ago'] === null ? '0' : (string) (time() - max(0, (int) $r['provider_ago'])));
    if (array_key_exists('ai_chat', $r) && (string) setting('provider_ai', '') !== ($r['ai_chat'] ? '1' : '')) save_setting('provider_ai', $r['ai_chat'] ? '1' : '');   // the provider's AI assistant answers the chat
    if (licence_client_auth() === null) return false;   // no licence: nothing to cancel / restore
    $before = (string) setting('licence_revoked', '');
    $after = match ($r['status']) {
        'revoked' => (string) json_encode(['reason' => mb_substr((string) ($r['reason'] ?? ''), 0, 255), 'at' => (string) ($r['revoked_at'] ?? '')], JSON_UNESCAPED_UNICODE),
        'active'  => '',
        default   => $before,   // 'unknown': the server does not know this copy's key — leave it as it is
    };
    if ($after === $before) return false;
    save_setting('licence_revoked', $after);
    return true;
}

/**
 * Ask the licence server about this copy (key still good? new messages?), at most every $maxAge seconds.
 * A Demo copy only asks once it has written to the provider. True when the copy's licence state changed.
 */
function licence_remote_check(int $maxAge = LICENCE_CHECK_EVERY): bool
{
    try {
        $u = support_api_url();
        require_once __DIR__ . '/ai.php';
        // a copy that uses the AI on its own key also checks in: it reports its AI use and learns the provider's switch
        if ($u === '' || (licence_client_auth() === null && setting('support_thread', '') !== '1' && !ai_reports_usage())) return false;
        if ($maxAge > 0 && time() - (int) setting('licence_checked_at', '0') < $maxAge) return false;
        save_setting('licence_checked_at', (string) time());   // also when there is no answer: try again later, not on every page
        return licence_apply_status(licence_server_call($u, ['action' => 'check'] + support_auth_fields()
                                                        + (ai_reports_usage() ? ['ai_usage' => ai_usage_report()] : []), 6));
    } catch (Throwable $e) {
        return false;   // never stop the shop because of the check
    }
}

/** Support chat call from this copy to the provider's server (chat_list / chat_send). */
function licence_client_chat(string $action, array $fields = [], int $timeout = 15): array
{
    $u = support_api_url();
    if ($u === '') return ['ok' => false, 'error' => 'Messages to the software provider are not set up on this copy.'];
    $r = licence_server_call($u, ['action' => $action] + $fields + support_auth_fields(), $timeout);
    if ($action === 'chat_send' && !empty($r['ok'])) save_setting('support_thread', '1');
    if ($action === 'chat_list' && licence_apply_status($r)) { $r['changed'] = true; licence_state(true); }
    return $r;
}

/** Is the chat table there (V028)? */
function licence_chat_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT 1 FROM licence_messages LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/** Are support conversations there (V029)? */
function support_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT 1 FROM support_threads LIMIT 1"); scalar("SELECT thread_id FROM licence_messages LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/** Server: conversations with unread customer messages, for the "Today" ticker — [thread, company, preview, n]. */
function support_ticker_items(int $limit = 15): array
{
    if (!support_ready()) return [];
    $out = [];
    foreach (all("SELECT t.id, t.company, COUNT(*) n, MAX(m.id) last_id FROM licence_messages m JOIN support_threads t ON t.id = m.thread_id
                  WHERE m.sender = 'customer' AND m.read_at IS NULL GROUP BY t.id, t.company ORDER BY last_id DESC LIMIT " . (int) $limit) as $r) {
        $m = one("SELECT body, file_name FROM licence_messages WHERE id = ?", [$r['last_id']]);
        $pv = ($m['body'] ?? '') !== '' ? mb_strimwidth(preg_replace('/\s+/', ' ', (string) $m['body']), 0, 70, '…') : '📎 ' . ($m['file_name'] ?? 'file');
        $out[] = ['thread' => (int) $r['id'], 'company' => (string) ($r['company'] ?: 'Customer'), 'preview' => $pv, 'n' => (int) $r['n']];
    }
    return $out;
}

/** Server: the provider is here (a page of the licence server is open) — kept at most every 30 s. */
function support_provider_touch(): void
{
    if (time() - (int) setting('support_provider_seen', '0') >= 30) save_setting('support_provider_seen', (string) time());
}

/** Server: seconds since the provider was last here, or null (never). Sent to shops with every check / chat answer. */
function support_provider_ago(): ?int
{
    $t = (int) setting('support_provider_seen', '0');
    return $t ? max(0, time() - $t) : null;
}

/** "Online" / "seen 5 min ago" … from seconds ago (null = unknown). [online?, label] */
function presence_label(?int $ago): array
{
    if ($ago === null) return [false, ''];
    $m = intdiv($ago, 60);
    if ($m < 2) return [true, 'Online now'];
    return [false, 'Last seen ' . ($m < 60 ? "$m min ago" : ($m < 1440 ? intdiv($m, 60) . ' h ago' : date('d-M h:i A', time() - $ago)))];
}

/** Customer copy: is the software provider online? From the last server answer (provider_seen_at). [online?, label] */
function support_provider_status(): array
{
    $at = (int) setting('provider_seen_at', '0');
    [$on, $label] = presence_label($at ? max(0, time() - $at) : null);
    return !$on && setting('provider_ai', '') === '1' ? [true, (lang() === 'ta' ? 'யாழ் (AI) 24×7 பதில் அளிக்கும்' : 'Yazh (AI) answers 24×7')] : [$on, $label];
}

/** Can a shop clear its own chat history (V030)? */
function support_clear_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { scalar("SELECT client_cleared_id FROM support_threads LIMIT 1"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/** Server: the shop clears its chat history — hidden on its side from now on; the provider still sees it all. */
function support_client_clear(array $t): void
{
    q("UPDATE support_threads SET client_cleared_id = (SELECT COALESCE(MAX(id), 0) FROM licence_messages WHERE thread_id = ?), client_cleared_at = NOW() WHERE id = ?",
      [$t['id'], $t['id']]);
    q("UPDATE licence_messages SET read_at = COALESCE(read_at, NOW()) WHERE thread_id = ? AND sender = 'admin'", [$t['id']]);   // nothing left unread for the shop
}

/** Server: the provider deletes a whole conversation — every message and file, for both sides. */
function support_thread_delete(int $threadId): void
{
    foreach (['owner_message_to', 'owner_message_status', 'owner_app_users'] as $t) {   // App Messages to that shop, its app users
        try { q("DELETE FROM `$t` WHERE thread_id = ?", [$threadId]); } catch (PDOException $e) { /* table not on this database */ }
    }
    q("DELETE FROM licence_messages WHERE thread_id = ?", [$threadId]);
    q("DELETE FROM support_threads WHERE id = ?", [$threadId]);
}

/** Server: the key a customer copy speaks for — it must be used by that very copy (key + install id). */
function licence_server_key_of(array $req): ?array
{
    $key = licence_key_normalise((string) ($req['key'] ?? ''));
    $iid = (string) ($req['install_id'] ?? '');
    if ($key === '' || !preg_match('/^[a-f0-9]{32}$/', $iid)) return null;
    $k = one("SELECT * FROM licence_keys WHERE licence_key = ?", [$key]);
    return $k && !empty($k['used_install_id']) && hash_equals((string) $k['used_install_id'], $iid) ? $k : null;
}

/**
 * Server: the conversation of the copy asking. It proves itself with its install id + secret, or (a licensed copy) with
 * its key. $create: start one when there is none (sending the first message). The copy's details are refreshed.
 */
function support_thread_of(array $req, bool $create = false): ?array
{
    if (!support_ready()) return null;
    $iid = (string) ($req['install_id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $iid)) return null;
    $secret = (string) ($req['secret'] ?? '');
    $hash = preg_match('/^[a-f0-9]{64}$/', $secret) ? hash('sha256', $secret) : null;
    $k = licence_server_key_of($req);
    $ip = mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null;
    $t = one("SELECT * FROM support_threads WHERE install_id = ?", [$iid]);
    if ($t) {
        $okSecret = $hash && $t['secret_hash'] && hash_equals((string) $t['secret_hash'], $hash);
        if (!$okSecret && !$k) return null;   // not that copy
        if (!$t['secret_hash'] && $hash) q("UPDATE support_threads SET secret_hash = ? WHERE id = ?", [$hash, $t['id']]);   // key proved it: keep its secret
    } else {
        if (!$create || !$hash) return null;
        if ((int) scalar("SELECT COUNT(*) FROM support_threads WHERE last_ip = ? AND created_at > NOW() - INTERVAL 1 HOUR", [$ip]) >= 10) return null;   // flood guard
        insert('support_threads', ['install_id' => $iid, 'secret_hash' => $hash, 'last_ip' => $ip]);
        $t = one("SELECT * FROM support_threads WHERE install_id = ?", [$iid]);
    }
    $app = mb_substr(trim((string) ($req['app_url'] ?? '')), 0, 190);
    $set = ['company' => mb_substr(trim((string) ($req['company'] ?? '')), 0, 150) ?: $t['company'],
            'phone' => mb_substr(trim((string) ($req['phone'] ?? '')), 0, 30) ?: $t['phone'],
            'app_url' => preg_match('#^https?://[^\s/]+/#', $app) ? $app : $t['app_url'],
            'edition' => $k ? $k['edition'] : (isset(EDITIONS[$req['edition'] ?? '']) ? $req['edition'] : $t['edition']),
            'key_id' => $k ? $k['id'] : $t['key_id'], 'last_ip' => $ip];
    if (!empty($req['name'])) $set['contact'] = mb_substr(trim((string) $req['name']), 0, 100);
    q("UPDATE support_threads SET company = ?, phone = ?, app_url = ?, edition = ?, key_id = ?, last_ip = ?, contact = COALESCE(?, contact), last_seen_at = NOW() WHERE id = ?",
      [$set['company'], $set['phone'], $set['app_url'], $set['edition'], $set['key_id'], $set['last_ip'], $set['contact'] ?? null, $t['id']]);
    return array_merge($t, $set);
}

/** Server: the conversation of the copy that uses licence key $keyId — started when there is none yet, so the provider
 *  can write first. 0 when the key is not in use. */
function support_thread_for_key(int $keyId): int
{
    if (!support_ready()) return 0;
    $tid = (int) scalar("SELECT id FROM support_threads WHERE key_id = ? ORDER BY id DESC LIMIT 1", [$keyId]);
    if ($tid) return $tid;
    $k = one("SELECT * FROM licence_keys WHERE id = ? AND used_install_id IS NOT NULL", [$keyId]);
    if (!$k) return 0;
    q("INSERT IGNORE INTO support_threads (install_id, key_id, company, app_url, edition) VALUES (?, ?, ?, ?, ?)",
      [$k['used_install_id'], $k['id'], $k['used_company'], $k['used_host'], $k['edition']]);
    q("UPDATE support_threads SET key_id = ? WHERE install_id = ? AND key_id IS NULL", [$k['id'], $k['used_install_id']]);
    return (int) scalar("SELECT id FROM support_threads WHERE install_id = ?", [$k['used_install_id']]);
}

/** Server: unread messages for one side ('admin' = written by customers, waiting for the provider). */
function licence_unread(string $forSide, ?int $threadId = null): int
{
    if (!support_ready()) return 0;
    $from = $forSide === 'admin' ? 'customer' : 'admin';
    return (int) scalar("SELECT COUNT(*) FROM licence_messages WHERE sender = ? AND read_at IS NULL AND thread_id IS NOT NULL"
                      . ($threadId ? " AND thread_id = " . (int) $threadId : ''), [$from]);
}

/** Server answer to action=check: the key's state (only for the copy that uses it) and unread replies. */
function licence_server_check(array $req): array
{
    $k = licence_server_key_of($req);
    if ($k) {
        if (licence_chat_ready()) q("UPDATE licence_keys SET last_seen_at = NOW() WHERE id = ?", [$k['id']]);
        $app = mb_substr(trim((string) ($req['app_url'] ?? '')), 0, 190);   // where the copy runs now (it may have moved)
        if (preg_match('#^https?://[^\s/]+/#', $app) && $app !== (string) $k['used_host']) q("UPDATE licence_keys SET used_host = ? WHERE id = ?", [$app, $k['id']]);
    }
    require_once __DIR__ . '/support_ai.php';
    $t = support_thread_of($req, isset($req['ai_usage']));   // a copy reporting its AI use is made known (numbers only)
    ai_server_store_report($req, $t ?: ($k ? ['company' => $k['used_company'], 'app_url' => $k['used_host']] : null));
    $iid = (string) ($req['install_id'] ?? '');
    return ['ok' => true, 'features' => edition_switches_out(), 'ai_off' => ($t || $k) && preg_match('/^[a-f0-9]{32}$/', $iid) && ai_server_off_for($iid), 'status' => !$k ? 'unknown' : ($k['status'] === 'revoked' ? 'revoked' : 'active'), 'reason' => (string) ($k['revoked_reason'] ?? ''),
            'revoked_at' => (string) ($k['revoked_at'] ?? ''), 'unread' => $t ? licence_unread('customer', (int) $t['id']) : 0,
            'provider_ago' => support_provider_ago(), 'ai_chat' => support_ai_working() && !($t && !empty($t['ai_off']))];
}

/**
 * Messages of one conversation after id $after, as seen by $viewer ('customer' | 'admin'); the other side's
 * messages become read. 'seen' = the newest of the viewer's own messages the other side has read.
 */
function licence_messages_list(int $threadId, string $viewer, int $after): array
{
    q("UPDATE licence_messages SET read_at = NOW() WHERE thread_id = ? AND sender <> ? AND read_at IS NULL", [$threadId, $viewer]);
    if ($viewer === 'customer' && support_clear_ready())   // the shop cleared its history: start after that
        $after = max($after, (int) scalar("SELECT client_cleared_id FROM support_threads WHERE id = ?", [$threadId]));
    $out = [];
    require_once __DIR__ . '/support_ai.php';
    $aiCol = support_ai_ready() ? 'ai' : '0 AS ai';   // V074
    foreach (all("SELECT id, sender, sender_name, body, file_name, file_type, file_size, created_at, $aiCol FROM licence_messages
                  WHERE thread_id = ? AND id > ? ORDER BY id LIMIT 500", [$threadId, $after]) as $m) {
        $out[] = ['id' => (int) $m['id'], 'mine' => $m['sender'] === $viewer, 'from' => $m['sender'],
                  'ai' => (int) $m['ai'],
                  'who' => (int) $m['ai'] ? support_ai_label((string) $m['body']) . ($viewer === 'admin' && (int) $m['ai'] === 2 ? ' · passed to you' : '') : ($m['sender'] === 'admin' ? ($viewer === 'admin' ? ((string) $m['sender_name'] ?: 'You') : 'Software provider') : ((string) $m['sender_name'] ?: 'Shop')),
                  'body' => (string) ($m['body'] ?? ''), 'time' => date('d-M h:i A', strtotime($m['created_at'])), 'day' => substr($m['created_at'], 0, 10),
                  'file' => $m['file_name'] !== null ? ['name' => $m['file_name'], 'type' => $m['file_type'], 'size' => (int) $m['file_size']] : null];
    }
    $seen = (int) scalar("SELECT COALESCE(MAX(id), 0) FROM licence_messages WHERE thread_id = ? AND sender = ? AND read_at IS NOT NULL", [$threadId, $viewer]);
    return ['messages' => $out, 'seen' => $seen];
}

/** Check an uploaded chat file ($_FILES entry). Returns [mime, error]. */
function licence_chat_file_check(?array $f): array
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) && !is_file($f['tmp_name'])) return [null, 'The file did not upload — try again.'];
    if ($f['size'] > LICENCE_CHAT_MAX) return [null, 'The file is too big — up to ' . (LICENCE_CHAT_MAX >> 20) . ' MB.'];
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(LICENCE_CHAT_TYPES[$mime])) return [null, 'Send a photo (JPG, PNG, WEBP, GIF) or a PDF.'];
    return [$mime, null];
}

/** Save a chat message (server). $file: a $_FILES entry or null. Returns [ok, error or new id]. */
function licence_message_add(int $threadId, string $sender, ?string $name, string $body, ?array $file): array
{
    if (!support_ready()) return [false, 'Messages are not ready on the software provider\'s server yet (database update).'];
    $body = trim(mb_substr(str_replace("\r\n", "\n", $body), 0, 4000));
    [$mime, $err] = licence_chat_file_check($file);
    if ($err) return [false, $err];
    if ($body === '' && !$mime) return [false, 'Type a message or add a photo.'];
    if ($sender === 'customer' && (int) scalar("SELECT COUNT(*) FROM licence_messages WHERE thread_id = ? AND sender = 'customer' AND created_at > NOW() - INTERVAL 1 MINUTE", [$threadId]) >= 20)
        return [false, 'Too many messages in a minute — wait a moment.'];
    $fname = null;
    if ($mime) {
        $fname = preg_replace('/[^\w.\- ()]+/u', '_', basename((string) $file['name'])) ?: 'file';
        $fname = mb_substr(pathinfo($fname, PATHINFO_FILENAME), 0, 150) . '.' . LICENCE_CHAT_TYPES[$mime];
    }
    $st = db()->prepare("INSERT INTO licence_messages (thread_id, sender, sender_name, body, file_name, file_type, file_size, file_data) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $st->bindValue(1, $threadId, PDO::PARAM_INT); $st->bindValue(2, $sender); $st->bindValue(3, $name !== null ? mb_substr($name, 0, 100) : null);
    $st->bindValue(4, $body !== '' ? $body : null); $st->bindValue(5, $fname); $st->bindValue(6, $mime); $st->bindValue(7, $mime ? (int) $file['size'] : null, $mime ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $st->bindValue(8, $mime ? file_get_contents($file['tmp_name']) : null, $mime ? PDO::PARAM_LOB : PDO::PARAM_NULL);
    $st->execute();
    return [true, (int) db()->lastInsertId()];
}

/** Send a stored chat file to the browser (server side; the caller has checked who may see it). */
function licence_message_file_out(int $threadId, int $id): never
{
    $m = support_ready() ? one("SELECT file_name, file_type, file_data FROM licence_messages WHERE id = ? AND thread_id = ? AND file_name IS NOT NULL", [$id, $threadId]) : null;
    licence_file_send($m ? (string) $m['file_data'] : null, $m['file_type'] ?? '', $m['file_name'] ?? '');
}

/** Output a chat file safely: only the allowed types, never sniffed, PDFs and photos open in the browser. */
function licence_file_send(?string $data, string $type, string $name): never
{
    if ($data === null || !isset(LICENCE_CHAT_TYPES[$type])) { http_response_code(404); header('Content-Type: text/plain'); exit('File not found.'); }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . $type);
    header('Content-Length: ' . strlen($data));
    header('X-Content-Type-Options: nosniff');
    if (str_starts_with($type, 'image/')) header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");
    header('Cache-Control: private, max-age=86400');
    header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
    echo $data;
    exit;
}

/** This copy's own address, e.g. https://shop.example.com/billing/ (sent to the licence server). */
function licence_self_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;
}

/**
 * Server: tell a copy to ask this server now — after Cancel / Restore of its key, or a reply in its conversation.
 * $appUrl: where the copy runs (with or without http(s)://). The copy does not trust this call: it asks this server
 * again (licence_notify.php → action=check). Returns the copy's licence state after that ('revoked' / 'active'),
 * or null when the copy could not be reached (it then notices within about a minute).
 */
function licence_notify_copy(string $appUrl, string $installId, int $timeout = 5, array $extra = []): ?string
{
    $appUrl = trim($appUrl);
    if ($appUrl === '' || !preg_match('/^[a-f0-9]{32}$/', $installId)) return null;
    $bases = preg_match('#^https?://#', $appUrl) ? [$appUrl] : ['https://' . $appUrl, 'http://' . $appUrl];
    foreach ($bases as $b) {
        if (!str_ends_with($b, '/')) $b .= '/';
        [$raw] = licence_http($b . 'licence_notify.php', ['install_id' => $installId] + $extra, $timeout);   // what=owner: fetch the provider's messages
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($j) && !empty($j['ok'])) return (string) ($j['status'] ?? '') ?: null;
    }
    return null;
}

/** Server: tell the copy that uses key $k to check its licence now (after Cancel / Restore). */
function licence_notify_client(array $k): ?string
{
    return empty($k['used_install_id']) ? null : licence_notify_copy((string) ($k['used_host'] ?? ''), (string) $k['used_install_id']);
}

