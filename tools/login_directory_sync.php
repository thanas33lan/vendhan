<?php
/**
 * Fill the sign-in email directory (includes/login_directory.php) once, after migration V046 — and whenever it needs
 * a refresh. Safe to run again.
 *
 *   Billora (many companies):  php tools/login_directory_sync.php
 *       every active company: the owner login gets the email it signed up with (when free), then every login with an
 *       email is listed in the directory.
 *   A single shop:             php tools/login_directory_sync.php --site=https://vendhan.codewemedia.com/
 *       lists every login with an email at the directory (LOGIN_DIRECTORY_URL), which checks it with this site.
 *   Set one login's email:     … --set-email=<username>:<email>   (refused when another login or shop uses it)
 */
if (PHP_SAPI !== 'cli') exit("Run from the command line.\n");
$site = '';
$set = '';
foreach ($argv as $a) {
    if (str_starts_with($a, '--site=')) $site = rtrim(substr($a, 7), '/') . '/';
    if (str_starts_with($a, '--set-email=')) $set = substr($a, 12);
}
if ($site !== '') define('SITE_URL', $site);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/login_directory.php';

/** --set-email for the current shop / company. */
function sync_set_email(string $set): void
{
    [$un, $em] = array_pad(explode(':', $set, 2), 2, '');
    $em = login_email_norm($em);
    $u = one("SELECT id, email FROM users WHERE username = ?", [trim($un)]);
    if (!$u) { echo "  no login '$un'\n"; return; }
    if ($why = login_email_problem($em, (int) $u['id'])) { echo "  not set: $why\n"; return; }
    q("UPDATE users SET email = ? WHERE id = ?", [$em, $u['id']]);
    if ($u['email'] && $u['email'] !== $em) login_dir_sync($u['email']);
    echo "  $un → $em\n";
}

/** List every active login with an email. */
function sync_list(): void
{
    foreach (all("SELECT username, email FROM users WHERE email IS NOT NULL AND email <> '' AND active = 1 ORDER BY id") as $u) {
        login_dir_sync($u['email']);
        echo "  {$u['username']} <{$u['email']}>\n";
    }
}

if (multi_company()) {
    require_once __DIR__ . '/../includes/companies.php';
    $only = defined('TENANT') ? TENANT : '';
    foreach (all("SELECT code, email FROM companies WHERE status = 'active'" . ($only !== '' ? ' AND code = ?' : '') . " ORDER BY id", $only !== '' ? [$only] : []) as $c) {
        tenant_use($c['code']);
        echo $c['code'] . "\n";
        if (!users_email_ready()) { echo "  run the migration first (V046)\n"; continue; }
        if ($set !== '') { sync_set_email($set); continue; }
        $owner = one("SELECT id, username, email FROM users WHERE role = 'admin' AND active = 1 ORDER BY id LIMIT 1");
        $em = login_email_norm((string) $c['email']);
        if ($owner && !$owner['email'] && filter_var($em, FILTER_VALIDATE_EMAIL)) {
            if ($why = login_email_problem($em, (int) $owner['id'])) echo "  owner email not set: $why\n";
            else q("UPDATE users SET email = ? WHERE id = ?", [$em, $owner['id']]);
        }
        sync_list();
    }
    exit(0);
}

if ($site === '') exit("Give this site's address: --site=https://yourshop.example.com/\n");
if (!users_email_ready()) exit("Run the migration first (V046).\n");
if ($set !== '') sync_set_email($set);
sync_list();
