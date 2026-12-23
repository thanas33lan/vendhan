<?php
// Billing software - configuration

// Database login, secrets and machine-specific paths live in config/local.php (NOT in git — copy
// config/local.sample.php). Any value can also come from an environment variable of the same name.
if (is_file(__DIR__ . '/local.php')) {
    require_once __DIR__ . '/local.php';
}
// Many companies on one copy (billora.codewemedia.com): MULTI_COMPANY in local.php — see includes/tenant.php.
require_once dirname(__DIR__) . '/includes/tenant.php';
define('TENANT', tenant_detect());
if (TENANT !== '') {   // each company's files in their own folders
    defined('INVOICE_PDF_DIR') || define('INVOICE_PDF_DIR', dirname(__DIR__) . '/bills/c/' . TENANT);
    defined('BILL_STORAGE_DIR') || define('BILL_STORAGE_DIR', rtrim(defined('BILL_STORAGE_BASE') ? BILL_STORAGE_BASE : '/var/lib/vendhan/bills', '/') . '/c/' . TENANT);
}
/** Uploaded logo, signature, QR and website pictures: relative to the app folder (and to BASE_URL). */
define('UPLOADS_REL', TENANT !== '' ? 'assets/uploads/c/' . TENANT : 'assets/uploads');

foreach ([
    'DB_HOST' => 'localhost', 'DB_PORT' => 3306, 'DB_NAME' => 'billing',   // tests define DB_NAME first; the installer writes the real one to config/local.php
    'DB_USER' => 'root', 'DB_PASS' => '',
    'BACKUP_DIR' => (getenv('HOME') ?: '/var/backups') . '/vendhan-backups',   // daily DB dumps (tools/backup.php)
    'BACKUP_KEEP_DAYS' => 30, 'BACKUP_KEEP_MONTHS' => 12,
] as $k => $def) {
    if (!defined($k)) {
        $env = getenv($k);
        define($k, $env !== false && $env !== '' ? (is_int($def) ? (int) $env : $env) : $def);
    }
}

// Filesystem root of the app (folder containing this config/ dir's parent).
define('APP_ROOT', dirname(__DIR__));

// Derive the URL path the app is served from by comparing against DOCUMENT_ROOT.
// Works whether Apache points a vhost straight at APP_ROOT (=> "/") or serves it
// as a sub-folder of a wider docroot (=> "/vendhan/"). Override by defining
// VENDHAN_BASE_URL before this file loads if your setup is unusual.
if (defined('VENDHAN_BASE_URL') && trim((string) VENDHAN_BASE_URL) !== '') {   // empty: found by itself, as below
    define('BASE_URL', rtrim(VENDHAN_BASE_URL, '/') . '/');
} else {
    $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
    $appRoot = str_replace('\\', '/', APP_ROOT);
    if ($docRoot && str_starts_with($appRoot, $docRoot)) {
        $sub = trim(substr($appRoot, strlen($docRoot)), '/');
        $base = $sub === '' ? '/' : '/' . $sub . '/';
    } else {
        // Last resort: assume folder name under web root.
        $base = '/' . basename($appRoot) . '/';
    }
    define('BASE_URL', $base . (TENANT !== '' && PHP_SAPI !== 'cli' ? TENANT . '/' : ''));   // a company's pages live under /<code>/
    unset($base);
}
tenant_gate();   // multi-company copy, no company in the address: only the landing / register / sign-in pages

define('APP_NAME', 'Billora');   // only until the shop name is set (installer / Settings) — no brand name on a new site

date_default_timezone_set('Asia/Kolkata');

// LICENCE_SERVER_URL: address of the licence server (its licence_api.php). Customer copies send licence keys
// there to activate Professional / Enterprise. Not needed on the licence server itself.
// SUPPORT_SERVER_URL: where every copy (also Demo, without a key) messages the software provider — the licence
// server's folder. A licensed copy uses the server written in its key instead. '' = no support chat.
foreach (['ANTHROPIC_API_KEY' => '', 'BILL_STORAGE_DIR' => '/var/lib/vendhan/bills', 'BILL_OCR_MODEL' => 'claude-haiku-5-5',
          'LICENCE_SERVER_URL' => '', 'SUPPORT_SERVER_URL' => 'https://vendhan.codewemedia.com/',
          // LOGIN_DIRECTORY_URL: the copy that knows which shop each sign-in email belongs to (includes/login_directory.php);
          // LOGIN_DIRECTORY_HOSTS: the only hosts (and their sub-domains) it lists shops of
          'LOGIN_DIRECTORY_URL' => 'https://billora.codewemedia.com/', 'LOGIN_DIRECTORY_HOSTS' => 'codewemedia.com',
          // FIREBASE_SA_FILE: the Firebase service-account key (JSON) for phone notifications — outside the website, never in git
          'FIREBASE_SA_FILE' => '',
          // GSTIN search on the supplier form (includes/gstin_lookup.php): Cashfree Verification API keys — '' = no search.
          // CASHFREE_ENV: production | sandbox. CASHFREE_PUBLIC_KEY: path to the PEM key, only if 2FA public key is on.
          'CASHFREE_CLIENT_ID' => '', 'CASHFREE_CLIENT_SECRET' => '', 'CASHFREE_ENV' => 'production', 'CASHFREE_PUBLIC_KEY' => ''] as $k => $def) {
    if (!defined($k)) {
        $env = getenv($k);
        define($k, $env !== false && $env !== '' ? $env : $def);
    }
}
