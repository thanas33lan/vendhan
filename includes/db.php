<?php
require_once __DIR__ . '/../config/config.php';
if (PHP_SAPI !== 'cli' && !headers_sent()) header_remove('X-Powered-By');   // do not tell the world the PHP version

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
        $cls = multi_company() ? TenantPDO::class : PDO::class;   // many companies, one database: see includes/tenant.php
        $pdo = new $cls($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // The database clock (NOW(), CURDATE(), DEFAULT CURRENT_TIMESTAMP) must be the app's clock (Asia/Kolkata,
        // config.php). Hosts such as Hostinger run MySQL in UTC: without this, times were 5½ h behind — "last seen
        // 5 h ago" for a shop that is online, chat times, and "today" changing at 5:30 AM.
        $pdo->exec("SET time_zone = " . $pdo->quote(date('P')));
        if (multi_company() && TENANT !== '' && PHP_SAPI !== 'cli') company_check($pdo);
    }
    return $pdo;
}

/** A web request for /<code>/…: that company must exist and be active, else "not found" / "closed". */
function company_check(PDO $pdo): void
{
    try {
        $st = $pdo->prepare("SELECT status FROM companies WHERE code = ?");
        $st->execute([TENANT]);
        $status = $st->fetchColumn();
    } catch (PDOException $e) { $status = false; }
    if ($status === 'active') return;
    http_response_code(404);
    $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    if ($json) { header('Content-Type: application/json'); exit(json_encode(['ok' => false, 'error' => $status === false ? 'No company with this address. Check the code after the /.' : 'This company is closed. Contact your software provider.'])); }
    require_once __DIR__ . '/error_page.php';
    $site = substr(BASE_URL, 0, -strlen(TENANT) - 1);
    if ($status === false) error_page(404, 'No company at this address', 'Check the company code after the “/” in the address. Your sign-in email can also find it.',
        [['Find your company', $site . 'signin', true], ['Register your business', $site . 'register'], ['Go to the home page', $site]], 'shop');
    error_page(403, 'This company is closed', 'Its billing is not available any more. If it is yours, contact your software provider to open it again.',
        [['Find your company', $site . 'signin', true], ['Go to the home page', $site]], 'shop');
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = [])
{
    return q($sql, $params)->fetch() ?: null;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function scalar(string $sql, array $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $ph   = array_map(fn($c) => ':' . $c, $cols);
    q("INSERT INTO `$table` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $ph) . ")", $data);
    return (int) db()->lastInsertId();
}

function update(string $table, array $data, string $where, array $whereParams = []): void
{
    $set = implode(', ', array_map(fn($c) => "`$c` = :s_$c", array_keys($data)));
    $params = [];
    foreach ($data as $k => $v) {
        $params["s_$k"] = $v;
    }
    q("UPDATE `$table` SET $set WHERE $where", $params + $whereParams);
}

/** All settings, loaded once per request; save_setting() keeps it up to date. */
function &settings_cache(bool $reset = false): array
{
    static $cache = null;
    if ($reset) { $cache = null; $none = []; return $none; }   // another company (includes/tenant.php): load again on next use
    if ($cache === null) {
        $cache = [];
        foreach (all("SELECT k, v FROM settings") as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    return $cache;
}

function setting(string $key, $default = null)
{
    $cache = &settings_cache();
    return array_key_exists($key, $cache) ? $cache[$key] : $default;
}

function save_setting(string $key, $value): void
{
    q("INSERT INTO settings (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = :v2",
        ['k' => $key, 'v' => $value, 'v2' => $value]);
    $cache = &settings_cache();
    $cache[$key] = (string) $value;
}
