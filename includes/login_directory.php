<?php
/**
 * Sign in with an email address (users.email, migration V046) — the app no longer needs the shop's address first.
 *
 * The DIRECTORY is the multi-company copy at LOGIN_DIRECTORY_URL (billora.codewemedia.com): its central table
 * login_directory (one database, not per company: it is in no schema file, so tenant_sql() never prefixes it) says
 * which shop each email signs in to. find.php serves it:
 *   ?a=find&email=…   → the shop(s) of that email (the app's first sign-in step; limited per address)
 *   POST a=sync       → a shop says "check this email at my site": the directory ASKS that site (?a=has) and lists or
 *                       unlists it — so nobody can list an email at a site that does not have it. Only sites on
 *                       LOGIN_DIRECTORY_HOSTS are listed.
 *   ?a=taken          → is the email already used by another shop? (emails are unique across all shops)
 * Every copy (and every company) answers ?a=has&email=… for itself.
 * Billora companies write the directory directly (same database). The password is always checked by the shop itself.
 */

function users_email_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { scalar("SELECT email FROM users LIMIT 1"); $ok[$k] = true; } catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

function login_email_norm(string $email): string
{
    return strtolower(trim($email));
}

/** Active user for a sign-in name: the username, or (with an @) the email. */
function user_for_login(string $login): ?array
{
    $login = trim($login);
    if ($login === '') return null;
    $u = one("SELECT * FROM users WHERE username = ? AND active = 1", [$login]);
    if (!$u && str_contains($login, '@') && users_email_ready()) $u = one("SELECT * FROM users WHERE email = ? AND active = 1", [login_email_norm($login)]);
    return $u ?: null;
}

/** This copy (or company) is where the directory lives. */
function login_dir_is_here(): bool
{
    return function_exists('multi_company') && multi_company();
}

/** The central table (only on the directory copy). */
function login_dir_table(): void
{
    static $done = false;
    if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS login_directory (
        email VARCHAR(150) NOT NULL PRIMARY KEY,
        site VARCHAR(200) NOT NULL,
        shop VARCHAR(150) NULL DEFAULT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY (site)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db()->exec("CREATE TABLE IF NOT EXISTS login_find_hits (ip VARCHAR(45) NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (ip, at)) ENGINE=InnoDB");
    $done = true;
}

/** Public address of this shop: https://host/ (a company: https://host/<code>/). */
function login_dir_site_base(): string
{
    if (PHP_SAPI === 'cli') {
        if (function_exists('tenant') && tenant() !== '') return rtrim(LOGIN_DIRECTORY_URL, '/') . '/' . tenant() . '/';
        return defined('SITE_URL') ? rtrim(SITE_URL, '/') . '/' : '';
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) . BASE_URL;
}

/** May the directory list shops of this address? */
function login_dir_host_ok(string $site): bool
{
    $p = parse_url($site);
    if (($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return false;
    $h = strtolower($p['host']);
    foreach (array_filter(array_map('trim', explode(',', strtolower((string) LOGIN_DIRECTORY_HOSTS)))) as $ok) {
        if ($h === $ok || str_ends_with($h, '.' . $ok)) return true;
    }
    return false;
}

/** JSON from another server (GET with $q, or POST $post). null = no answer. */
function login_dir_http(string $url, array $q = [], ?array $post = null, int $timeout = 6): ?array
{
    if ($q) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($q);
    if ($post !== null) {
        require_once __DIR__ . '/licence.php';
        [$raw] = licence_http($url, $post, $timeout);
    } else {
        $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true, 'header' => "Accept: application/json\r\n"]]));
    }
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) ? $j : null;
}

/** Does this copy / company have an active user with this email? Returns the shop name, or null. */
function login_dir_has_here(string $email): ?string
{
    if (function_exists('multi_company') && multi_company() && tenant() === '') return null;   // the directory's own root has no logins
    if (!users_email_ready() || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
    if (!scalar("SELECT 1 FROM users WHERE email = ? AND active = 1", [login_email_norm($email)])) return null;
    return function_exists('company_name') ? company_name() : 'Shop';
}

// ------------------------------------------------------------------ directory side (billora copy)

/** Shops listed for an email: [['base' => …, 'name' => …]]. */
function login_dir_find(string $email): array
{
    login_dir_table();
    $r = one("SELECT site, shop FROM login_directory WHERE email = ?", [login_email_norm($email)]);
    return $r ? [['base' => $r['site'], 'name' => $r['shop'] ?: $r['site']]] : [];
}

/** login_dir_find() for a person asking (the app through find.php, the website's signin.php): at most 20 in 15 minutes
 *  per address. Returns [shops, '' | 'many' (too many tries)]. */
function login_dir_lookup(string $email): array
{
    login_dir_table();
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    q("DELETE FROM login_find_hits WHERE at < NOW() - INTERVAL 1 DAY");
    if ((int) scalar("SELECT COUNT(*) FROM login_find_hits WHERE ip = ? AND at > NOW() - INTERVAL 15 MINUTE", [$ip]) >= 20) return [[], 'many'];
    q("INSERT INTO login_find_hits (ip) VALUES (?)", [$ip]);
    return [login_dir_find($email), ''];
}

/** Ask $site whether it has $email, then list / unlist it. Returns ['ok' => bool, 'listed' => bool, 'error' => …]. */
function login_dir_check(string $email, string $site): array
{
    $email = login_email_norm($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Not an email address.'];
    $site = rtrim($site, '/') . '/';
    if (!login_dir_host_ok($site)) return ['ok' => false, 'error' => 'This site is not one of ours.'];
    login_dir_table();
    $here = rtrim(LOGIN_DIRECTORY_URL, '/') . '/';
    $shop = null;
    if (str_starts_with($site, $here) && preg_match('~^([a-z0-9]{3,20})/$~', substr($site, strlen($here)), $m)) {   // a company of this copy: no call needed
        $shop = login_dir_company_has($m[1], $email);
    } else {
        $j = login_dir_http($site . 'find.php', ['a' => 'has', 'email' => $email]);
        if ($j === null) return ['ok' => false, 'error' => 'The site did not answer.'];
        $shop = !empty($j['has']) ? (string) ($j['shop'] ?? '') : null;
    }
    $cur = one("SELECT site FROM login_directory WHERE email = ?", [$email]);
    if ($shop === null) {   // not (or no longer) there
        q("DELETE FROM login_directory WHERE email = ? AND site = ?", [$email, $site]);
        return ['ok' => true, 'listed' => false];
    }
    if ($cur && $cur['site'] !== $site) {   // listed for another shop: keep it there while that shop still has it
        $other = login_dir_check_other($email, $cur['site']);
        if ($other) return ['ok' => false, 'listed' => false, 'error' => 'This email already signs in to ' . $other . '.'];
    }
    q("INSERT INTO login_directory (email, site, shop) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE site = VALUES(site), shop = VALUES(shop)", [$email, $site, mb_substr($shop, 0, 150)]);
    return ['ok' => true, 'listed' => true];
}

/** Still at that other site? Its name, or null (then the old listing is dropped). */
function login_dir_check_other(string $email, string $site): ?string
{
    $here = rtrim(LOGIN_DIRECTORY_URL, '/') . '/';
    if (str_starts_with($site, $here) && preg_match('~^([a-z0-9]{3,20})/$~', substr($site, strlen($here)), $m)) $shop = login_dir_company_has($m[1], $email);
    else { $j = login_dir_http($site . 'find.php', ['a' => 'has', 'email' => $email]); $shop = $j === null ? 'another shop' : (!empty($j['has']) ? (string) ($j['shop'] ?? 'another shop') : null); }
    if ($shop === null) q("DELETE FROM login_directory WHERE email = ? AND site = ?", [$email, $site]);
    return $shop;
}

/** Does company $code (on this copy) have the email? Its name or null. */
function login_dir_company_has(string $code, string $email): ?string
{
    if (!scalar("SELECT 1 FROM companies WHERE code = ? AND status = 'active'", [$code])) return null;
    $was = tenant();
    tenant_use($code);
    try { $name = login_dir_has_here($email); }
    finally { function_exists('tenant_use_none') ? tenant_use_none($was) : tenant_use($was); }
    return $name;
}

/** Another shop than $site already uses the email? Its name, or null. */
function login_dir_taken_here(string $email, string $site): ?string
{
    login_dir_table();
    $cur = one("SELECT site FROM login_directory WHERE email = ?", [login_email_norm($email)]);
    if (!$cur || $cur['site'] === rtrim($site, '/') . '/') return null;
    return login_dir_check_other(login_email_norm($email), $cur['site']);
}

// ------------------------------------------------------------------ shop side (every copy / company)

/** After a user's email changed (or the user was switched off): tell the directory. Never stops the save. */
function login_dir_sync(string $email): void
{
    $email = login_email_norm($email);
    if ($email === '') return;
    $site = login_dir_site_base();
    if ($site === '') return;
    try {
        if (login_dir_is_here()) { login_dir_check($email, $site); return; }
        login_dir_http(rtrim(LOGIN_DIRECTORY_URL, '/') . '/find.php', [], ['a' => 'sync', 'email' => $email, 'site' => $site]);
    } catch (Throwable $e) { /* the directory is best effort; signing in with the shop address always works */ }
}

/** Is the email used by another shop? Its name, or null (also null when the directory can't be reached). */
function login_dir_taken(string $email): ?string
{
    $email = login_email_norm($email);
    $site = login_dir_site_base();
    try {
        if (login_dir_is_here()) return login_dir_taken_here($email, $site);
        $j = login_dir_http(rtrim(LOGIN_DIRECTORY_URL, '/') . '/find.php', ['a' => 'taken', 'email' => $email, 'site' => $site]);
        return !empty($j['taken']) ? (string) ($j['shop'] ?? 'another shop') : null;
    } catch (Throwable $e) { return null; }
}

/**
 * Check a user's new email: '' = fine, else the reason. $exceptId = the user being changed.
 */
function login_email_problem(string $email, int $exceptId = 0): string
{
    $email = login_email_norm($email);
    if ($email === '') return '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) return 'Enter a working email address.';
    if (scalar("SELECT 1 FROM users WHERE email = ? AND id <> ?", [$email, $exceptId])) return 'Another login of this shop already uses ' . $email . '.';
    if ($other = login_dir_taken($email)) return $email . ' already signs in to ' . $other . '. Each email can sign in to one shop only.';
    return '';
}
