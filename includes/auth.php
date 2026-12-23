<?php
require_once __DIR__ . '/db.php';

// The mobile app's API (admin/api/mobile.php) signs in with a token, never a cookie: no session there.
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli' && !defined('MOBILE_API')) {
    // One cookie per copy of the app: two copies on the same server (e.g. a test copy next to the shop's) must never
    // share a login. The cookie is limited to this copy's folder and named after it.
    session_name('VBS' . substr(md5(APP_ROOT . TENANT), 0, 10));   // each company of a multi-company copy: its own cookie
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    session_set_cookie_params(['path' => BASE_URL, 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);   // https: the cookie never goes over plain http
    ini_set('session.use_strict_mode', '1');   // a session id the server did not make is never accepted
    session_start();
}

// Edition (Demo / Professional / Enterprise) and the licence lock — every page that loads this file is guarded.
require_once __DIR__ . '/licence.php';
licence_guard();
require_once __DIR__ . '/route_collection.php';   // V061: route line collection roles (role_denied() below)

defined('SESSION_IDLE_HOURS') || define('SESSION_IDLE_HOURS', 8);   // website: signed out after this many hours without opening a page (config/local.php may change it)

/** Which database a login belongs to: a session made on one database is not valid after switching to another. */
function session_db_key(): string
{
    return DB_HOST . ':' . DB_PORT . '/' . DB_NAME . (tenant_prefix() !== '' ? '/' . tenant_prefix() : '');
}

function current_user(bool $reset = false): ?array
{
    static $u = null;
    if ($reset) { $u = null; return null; }
    if (empty($_SESSION['uid'])) {
        return null;
    }
    if (($_SESSION['db'] ?? '') !== session_db_key()) {
        unset($_SESSION['uid']);
        return null;
    }
    if (!defined('MOBILE_API') && (int) ($_SESSION['at'] ?? 0) < (int) setting('pw_reset_at_' . (int) $_SESSION['uid'], 0)) {   // the password was reset by OTP after this sign-in
        unset($_SESSION['uid']);
        return null;
    }
    if (!defined('MOBILE_API')) {   // signed out after a long time without use (a shop computer left open)
        $seen = (int) ($_SESSION['seen'] ?? 0);
        if ($seen && $seen < time() - max(1, (int) SESSION_IDLE_HOURS) * 3600) { unset($_SESSION['uid']); return null; }
        if ($seen < time() - 60) $_SESSION['seen'] = time();   // a session from before this change starts counting now
        require_once __DIR__ . '/signins.php';
        if (!web_session_touch((int) $_SESSION['uid'])) { unset($_SESSION['uid']); return null; }   // signed out from "Where you are signed in"
    }
    if ($u === null) {
        $u = one("SELECT * FROM users WHERE id = ? AND active = 1", [$_SESSION['uid']]);
    }
    return $u ?: null;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        header('Location: ' . BASE_URL . 'admin/login');
        exit;
    }
    return $u;
}

/** The Admin role (owner). Privileges are checked with can(); this is only "is this the owner role". */
function is_admin(): bool
{
    $u = current_user();
    return $u && $u['role'] === 'admin';
}

// ---------------------------------------------------------------- roles & privileges
// Catalogue in table `permissions`, per-role switches in `role_permissions` (no row = allowed).

/** Privileges that can never be switched off for a role: Admin always keeps "Users, roles & privileges". */
/** Forget the cached user and role rights — after switching company (tenant_use) in one run. */
function auth_reset(): void
{
    current_user(true);
    role_denied('*');
}

const LOCKED_PERMS = ['admin' => ['settings.users']];

/** Denied privileges of a role, as [perm => true]. */
function role_denied(string $roleSlug, bool $fresh = false): array
{
    static $cache = [];
    if ($roleSlug === '*') { $cache = []; return []; }   // auth_reset(): forget every role
    if ($fresh || !isset($cache[$roleSlug])) {
        $cache[$roleSlug] = [];
        try {
            foreach (all("SELECT rp.perm FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.slug = ? AND rp.allowed = 0", [$roleSlug]) as $r) {
                $cache[$roleSlug][$r['perm']] = true;
            }
        } catch (PDOException $e) {
            // roles tables not there yet (database not updated): old rule, admin = everything, staff = no admin-only actions
            if ($roleSlug !== 'admin') $cache[$roleSlug] = array_fill_keys(['bills.delete', 'payments.delete', 'goods.edit', 'goods.delete',
                'expenses.delete', 'settings.view', 'settings.company', 'settings.messages', 'settings.categories', 'settings.users'], true);
        }
        // V067: on requests of the mobile app also what is switched off for the app alone (includes/role_privileges.php)
        if (defined('MOBILE_API')) {
            try {
                foreach (all("SELECT rp.perm FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.slug = ? AND rp.app_allowed = 0", [$roleSlug]) as $r) $cache[$roleSlug][$r['perm']] = true;
            } catch (PDOException $e) {}   // before V067: the app follows the website
        }
        // a route line collection role (V061) never has anything outside ROUTE_ROLE_ALLOW, even when a switch is turned back on
        try { foreach (route_role_forced_denials($roleSlug) as $p) $cache[$roleSlug][$p] = true; } catch (PDOException $e) {}
        foreach (LOCKED_PERMS[$roleSlug] ?? [] as $p) unset($cache[$roleSlug][$p]);
    }
    return $cache[$roleSlug];
}

/** May the signed-in user do this? Every privilege is allowed unless switched off for the user's role. */
function can(string $perm): bool
{
    $u = current_user();
    return $u !== null && !edition_denies($perm) && !isset(role_denied((string) $u['role'])[$perm]);
}

/** Label of a privilege for messages ("Cancel / delete bills"). */
function perm_label(string $perm): string
{
    try { return (string) (scalar("SELECT label FROM permissions WHERE perm = ?", [$perm]) ?: $perm); } catch (PDOException $e) { return $perm; }
}

/**
 * Stop here unless the user has $perm. Inside a page (layout already started) it shows a friendly "No access" card;
 * JSON / file endpoints get a plain 403.
 */
function need(string $perm): void
{
    if (can($perm)) return;
    http_response_code(403);
    if (defined('LAYOUT_OPEN')) {
        echo no_access_html($perm);
        require __DIR__ . '/footer.php';
        exit;
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (str_contains($accept, 'application/json') || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
        header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => edition_denies($perm) ? perm_label($perm) . ' is not in the ' . edition_label() . ' edition.'
                                                                           : 'You are not allowed to: ' . perm_label($perm) . '. Ask the admin.']));
    }
    require_once __DIR__ . '/error_page.php';
    error_page(403, edition_denies($perm) ? 'Not in your edition' : 'Not allowed',
        edition_denies($perm) ? perm_label($perm) . ' is not in the ' . edition_label() . ' edition.' : perm_label($perm) . ' is not allowed for your login. Ask the admin to allow it for your role.',
        [['Go back', 'back', true], ['Dashboard', BASE_URL . 'admin/']], 'lock');
}

/** The privilege that opens this PHP page (permissions.pages), or null when the page has no page-level privilege. */
function page_perm(string $relPath): ?string
{
    try {
        $p = scalar("SELECT perm FROM permissions WHERE FIND_IN_SET(?, REPLACE(pages, ' ', '')) ORDER BY sort LIMIT 1", [$relPath]);
        return $p ? (string) $p : null;
    } catch (PDOException $e) { return null; }
}

/** Current script relative to the app folder, e.g. "admin/invoices/view.php". */
function current_page_path(): string
{
    $f = str_replace('\\', '/', realpath($_SERVER['SCRIPT_FILENAME'] ?? '') ?: '');
    $root = str_replace('\\', '/', APP_ROOT) . '/';
    return str_starts_with($f, $root) ? substr($f, strlen($root)) : '';
}

/** Endpoints that do not load the layout (PDFs, images, small POST handlers): check their page privilege. */
function need_page(): void
{
    if ($p = page_perm(current_page_path())) need($p);
}

/** First page this user may open (after sign-in, and the "Go back" of the no-access card). */
function home_path(): string
{
    if (function_exists('is_route_user') && is_route_user()) {   // a route user starts at My Route (V062)
        require_once __DIR__ . '/route_visits.php';
        if (rv_ready()) return 'admin/route/my.php';
    }
    require_once __DIR__ . '/start_page.php';   // chosen in My profile / Settings → Users
    if (($u = current_user()) && ($p = start_page_path((int) $u['id']))) return $p;
    foreach (['bills.quick' => 'admin/invoices/quick.php', 'dashboard.view' => 'admin/index.php', 'bills.view' => 'admin/invoices/index.php',
              'customers.view' => 'admin/customers/index.php', 'items.view' => 'admin/items/index.php', 'quotes.view' => 'admin/quotations/index.php',
              'purchases.view' => 'admin/purchases/index.php', 'reports.view' => 'admin/reports/index.php', 'settings.view' => 'admin/settings/index.php'] as $p => $path) {
        if (can($p)) return $path;
    }
    return 'admin/logout.php';
}

function no_access_html(string $perm): string
{
    if (edition_denies($perm)) return edition_upgrade_html(perm_label($perm), $perm);   // the edition, not the role, lacks it
    return '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5">'
         . '<div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
         . '<h4 class="mt-3 mb-1">You don\'t have access to this</h4>'
         . '<p class="text-muted mb-1">Not allowed for your role: <strong>' . e(perm_label($perm)) . '</strong></p>'
         . '<p class="text-muted small mb-4">Ask the admin to allow it in Settings → Users → Roles &amp; privileges.</p>'
         . '<a class="btn btn-primary" href="' . e(url(home_path())) . '"><i class="bi bi-house"></i> Go to my start page</a>'
         . '</div></div>';
}

const WEB_FAILS_USER = 10;     // wrong passwords for one username …
const WEB_FAILS_IP = 30;       // … or from one address …
const WEB_FAILS_MINUTES = 15;  // … in this many minutes: then sign-in waits

/** Keys counted in mobile_login_fails (its "ip" column): the address, and "u:" + a hash of the username. */
function login_fail_keys(string $username): array
{
    return [substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), 'u:' . substr(sha1(strtolower(trim($username))), 0, 40)];
}

/** Minutes to wait when there were too many wrong passwords lately, else 0. */
function login_blocked(string $username): int
{
    try {
        q("DELETE FROM mobile_login_fails WHERE at < NOW() - INTERVAL 1 DAY");
        [$ip, $uk] = login_fail_keys($username);
        $n = fn(string $k) => (int) scalar("SELECT COUNT(*) FROM mobile_login_fails WHERE ip = ? AND at > NOW() - INTERVAL " . WEB_FAILS_MINUTES . " MINUTE", [$k]);
        return ($n($uk) >= WEB_FAILS_USER || ($ip !== '' && $n($ip) >= WEB_FAILS_IP)) ? WEB_FAILS_MINUTES : 0;
    } catch (PDOException $e) { return 0; }   // a copy without the table (before V040): the captcha still slows guessing
}

function login_fail_note(string $username): void
{
    try { foreach (login_fail_keys($username) as $k) if ($k !== '') insert('mobile_login_fails', ['ip' => $k]); } catch (PDOException $e) { }
    usleep(400000);
}

function login_attempt(string $username, string $password): bool
{
    require_once __DIR__ . '/login_directory.php';
    $u = user_for_login($username);   // the username, or the login's email (V046)
    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['uid'] = $u['id'];
        $_SESSION['db'] = session_db_key();
        $_SESSION['at'] = time();
        $_SESSION['seen'] = time();
        unset($_SESSION['wsid'], $_SESSION['wseen']);
        require_once __DIR__ . '/signins.php';
        web_session_touch((int) $u['id'], true);   // listed under "Where you are signed in" (includes/signins.php)
        try { q("DELETE FROM mobile_login_fails WHERE ip = ?", [login_fail_keys($username)[1]]); } catch (PDOException $e) { }
        return true;
    }
    login_fail_note($username);
    return false;
}

function logout(): void
{
    if (!empty($_SESSION['uid']) && !empty($_SESSION['wsid'])) { require_once __DIR__ . '/signins.php'; web_session_forget((int) $_SESSION['uid'], (string) $_SESSION['wsid']); }
    $_SESSION = [];
    session_destroy();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . csrf_token() . '">';
}

function check_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['_csrf'] ?? '')) {
            require_once __DIR__ . '/error_page.php';
            $here = (string) ($_SERVER['REQUEST_URI'] ?? BASE_URL);
            // PHP drops the whole form when it is larger than post_max_size (a big photo / PDF): say so, not "expired"
            $toBytes = fn(string $v): int => (int) $v * match (strtolower(substr(trim($v), -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
            $limit = $toBytes((string) ini_get('post_max_size'));
            if (!$_POST && $limit > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
                error_page(413, 'The file is too large', 'The photo or PDF you chose is larger than this server accepts (' . round($limit / 1048576, 1)
                    . ' MB), so nothing was saved. Choose a smaller file — a photo taken at a lower resolution, or only the bill pages of the PDF.',
                    [['Open the page again', $here, true], ['Go back', 'back']], 'file-earmark-x');
            }
            error_page(419, 'Your session has expired', 'For your safety this form was not saved. Open the page again and repeat the change.',
                [['Open the page again', $here, true], ['Sign in', BASE_URL . 'admin/login'], ['Go back', 'back']], 'clock');
        }
    }
}
