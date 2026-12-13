<?php
/**
 * Many companies on one copy and ONE database (billora.codewemedia.com): turned on by
 *   define('MULTI_COMPANY', true);   in config/local.php.
 * Off (the default) = one company per copy, exactly as before — nothing here changes anything.
 *
 * How a company is chosen
 *   web  https://<host>/<code>/admin/…  → company <code>. The web server maps /<code>/x to x (.htaccess);
 *        REQUEST_URI still starts with /<code>/, so BASE_URL becomes /<code>/ and every link, cookie and PDF link
 *        stays inside that company. The mobile app's "shop website" is simply <host>/<code>.
 *   cli  BILLORA_COMPANY=<code> php tools/…   or   --company=<code>
 *
 * How the data is kept apart
 *   Every company has its own copy of every table, named c_<code>_<table> (c_acme_items, c_acme_invoices, …).
 *   The code keeps writing plain table names: TenantPDO rewrites them in every SQL statement (tenant_sql()), so no
 *   query can reach another company's tables. Without a company only the central tables (companies,
 *   company_signups — includes/companies.php) can be used; any company table throws.
 *   Files: uploads in assets/uploads/c/<code>/, bill PDFs in bills/c/<code>/, bill photos in BILL_STORAGE_DIR/c/<code>/.
 */

/** Company codes: 3–20 lower-case letters / digits (they are part of table names and addresses). */
const TENANT_CODE_RE = '/^[a-z0-9]{3,20}$/';
/** Codes nobody can register: real folders and files of the app, and words that would confuse. */
const TENANT_RESERVED = ['admin', 'api', 'app', 'assets', 'bills', 'config', 'downloads', 'includes', 'lang', 'mobile', 'tests',
    'tools', 'vendor', 'billora', 'www', 'mail', 'ftp', 'login', 'logout', 'register', 'signin', 'signup', 'terms', 'support', 'help', 'demo',
    'test', 'root', 'system', 'codewemedia', 'licence', 'license', 'share', 'install', 'activate', 'index', 'static', 'cdn', 'img', 'landing', 'captcha', 'robots', 'sitemap', 'find', 'copy'];

function multi_company(): bool { return defined('MULTI_COMPANY') && MULTI_COMPANY; }

/** The company code asked for by this request ('' = none). Read before config.php defines BASE_URL. */
function tenant_detect(): string
{
    if (!multi_company()) return '';
    if (PHP_SAPI === 'cli') {
        foreach ($GLOBALS['argv'] ?? [] as $a) if (str_starts_with($a, '--company=')) return strtolower(substr($a, 10));
        return strtolower((string) getenv('BILLORA_COMPANY'));
    }
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    // the app's own folder inside the web root ('' when the subdomain points straight at it)
    $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
    $appRoot = str_replace('\\', '/', dirname(__DIR__));
    $sub = $docRoot && str_starts_with($appRoot, $docRoot) ? trim(substr($appRoot, strlen($docRoot)), '/') : '';
    if ($sub !== '' && str_starts_with(ltrim($path, '/'), $sub . '/')) $path = substr(ltrim($path, '/'), strlen($sub));
    $first = strtolower(explode('/', ltrim($path, '/'))[0] ?? '');
    return preg_match(TENANT_CODE_RE, $first) && !in_array($first, TENANT_RESERVED, true) ? $first : '';
}

/** Current company code ('' = none). tenant_use() switches it (CLI loops over companies). */
function tenant(?string $set = null): string
{
    static $code = null;
    if ($set !== null) { $code = $set; tenant_sql('', true); }
    if ($code === null) $code = defined('TENANT') ? TENANT : '';
    return $code;
}

/** Table prefix of the current company: 'c_acme_' — '' when multi-company mode is off. */
function tenant_prefix(): string
{
    return multi_company() && tenant() !== '' ? 'c_' . tenant() . '_' : '';
}

/** Use another company for the rest of this run (CLI tools). Settings / user caches of the old one must not be reused. */
function tenant_use(string $code): void
{
    if (!preg_match(TENANT_CODE_RE, $code)) throw new InvalidArgumentException("Bad company code '$code'");
    tenant($code);
    settings_cache(true);
    if (function_exists('auth_reset')) auth_reset();   // the user and role rights cached so far belong to the last company
}

/** Every table of a company (from config/schema.sql and the migrations), cached for the request. */
function tenant_tables(): array
{
    static $t = null;
    if ($t !== null) return $t;
    $files = array_merge([dirname(__DIR__) . '/config/schema.sql'], glob(dirname(__DIR__) . '/config/migrations/V*.sql') ?: []);
    $t = [];
    foreach ($files as $f) {
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z_][a-z0-9_]*)`?/i', (string) file_get_contents($f), $m)) {
            foreach ($m[1] as $n) $t[strtolower($n)] = true;
        }
    }
    return $t;
}

/**
 * The same SQL with every company table renamed to the current company's (items → c_acme_items).
 * Strings, comments and column names stay as they are; a name after a dot (db.table, alias.column) is left alone.
 * "SHOW TABLES LIKE 'x'" is the one place a table name sits inside a string. Cached per statement.
 */
function tenant_sql(string $sql, bool $reset = false): string
{
    static $cache = [];
    if ($reset) { $cache = []; return ''; }
    if (!multi_company()) return $sql;
    if (isset($cache[$sql])) return $cache[$sql];
    $tables = tenant_tables();
    $prefix = tenant_prefix();
    $out = ''; $n = strlen($sql); $i = 0; $prev = '';   // $prev: last non-space character written
    $need = function (string $name) use ($prefix): string {
        if ($prefix === '') throw new RuntimeException("No company chosen — table '$name' belongs to a company.");
        return $prefix . $name;
    };
    while ($i < $n) {
        $c = $sql[$i];
        if ($c === "'" || $c === '"') {                                   // string literal
            $j = $i + 1;
            while ($j < $n && $sql[$j] !== $c) $j += $sql[$j] === '\\' ? 2 : 1;
            $lit = substr($sql, $i, $j - $i + 1);
            if (preg_match('/SHOW\s+TABLES\s+LIKE\s*$/i', $out) && isset($tables[strtolower(substr($lit, 1, -1))])) {
                $lit = $c . $need(strtolower(substr($lit, 1, -1))) . $c;
            }
            $out .= $lit; $prev = $c; $i = $j + 1; continue;
        }
        if ($c === '-' && ($sql[$i + 1] ?? '') === '-' || $c === '#') {      // line comment
            $j = strpos($sql, "\n", $i); $j = $j === false ? $n : $j;
            $out .= substr($sql, $i, $j - $i); $i = $j; continue;
        }
        if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {                  // block comment
            $j = strpos($sql, '*/', $i + 2); $j = $j === false ? $n : $j + 2;
            $out .= substr($sql, $i, $j - $i); $i = $j; continue;
        }
        if ($c === '`') {                                                  // quoted name
            $j = strpos($sql, '`', $i + 1); $j = $j === false ? $n : $j;
            $name = substr($sql, $i + 1, $j - $i - 1);
            $out .= $prev !== '.' && isset($tables[strtolower($name)]) ? '`' . $need(strtolower($name)) . '`' : '`' . $name . '`';
            $prev = '`'; $i = $j + 1; continue;
        }
        if (ctype_alpha($c) || $c === '_') {                               // word
            $j = $i + 1;
            while ($j < $n && (ctype_alnum($sql[$j]) || $sql[$j] === '_' || $sql[$j] === '$')) $j++;
            $w = substr($sql, $i, $j - $i);
            if (preg_match('/\bCONSTRAINT\s+$/i', $out) && strcasecmp($w, 'FOREIGN') && strcasecmp($w, 'CHECK')) $w = $need($w);   // constraint names are per database
            elseif ($prev !== '.' && $prev !== '@' && isset($tables[strtolower($w)]) && !ctype_upper($w[0])) $w = $need(strtolower($w));
            $out .= $w;
            $prev = $w[strlen($w) - 1]; $i = $j; continue;
        }
        if (ctype_digit($c)) {                                             // number (12e3, 0x1f …) — never a name
            $j = $i + 1;
            while ($j < $n && (ctype_alnum($sql[$j]) || $sql[$j] === '.')) $j++;
            $out .= substr($sql, $i, $j - $i); $prev = $sql[$j - 1]; $i = $j; continue;
        }
        $out .= $c;
        if (!ctype_space($c)) $prev = $c;
        $i++;
    }
    if (count($cache) > 2000) $cache = [];
    return $cache[$sql] = $out;
}

/** PDO that renames company tables in every statement (multi-company mode only). */
class TenantPDO extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(tenant_sql($query), $options); }
    public function exec(string $statement): int|false { return parent::exec(tenant_sql($statement)); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $fetchMode === null ? parent::query(tenant_sql($query)) : parent::query(tenant_sql($query), $fetchMode, ...$fetchModeArgs);
    }
}

/**
 * Web request without a company on a multi-company copy: only the central pages may run
 * (the landing page, register, sign-in, app.php = app download link, robots.txt / sitemap.xml, site_ask.php = FAQ questions,
 * find.php = the sign-in email directory). Everything else is "not found".
 */
function tenant_gate(): void
{
    if (!multi_company() || PHP_SAPI === 'cli' || tenant() !== '') return;
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = basename(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    $root = trim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/\\') === trim(rtrim(BASE_URL, '/'), '/');
    if ($root && in_array($script, ['index.php', 'register.php', 'signin.php', 'terms.php', 'captcha.php', 'app.php', 'robots.php', 'sitemap.php', 'site_ask.php', 'find.php', 'copy.php', '404.php'], true)) return;
    require_once __DIR__ . '/error_page.php';
    error_page(404, 'Page not found', 'This address has no page. Your company’s pages are at its own address — find it with your company code or email.',
        [['Sign in to your company', BASE_URL . 'signin', true], ['Register your business', BASE_URL . 'register'], ['Go to the home page', BASE_URL]]);
}
