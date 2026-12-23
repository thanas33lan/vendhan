<?php
/**
 * Settings → Configure (licence server, owner login only): the config/local.php of every site on this hosting account and
 * the SSH / FTP details of each server, from one place. Endpoint: admin/settings/configure.php, page: configure_tab.php.
 *
 * Safety: secrets go to the browser only one at a time, after the login password was typed again (cfg_unlocked()).
 * Before each change the old file is copied to CONFIGURE_DIR (outside the website); the new one is checked (PHP syntax,
 * every other key unchanged, database sign-in when DB_* changes) and swapped in one step, or nothing is written.
 * SSH / FTP details: CONFIGURE_DIR/servers.enc, encrypted with a key made from LICENCE_SIGN_SECRET.
 */
require_once __DIR__ . '/licence.php';

/** Sections → keys: [label, type, help]. Types: text secret int bool url host email path env(choice) lock. */
const CFG_KEYS = [
    'mail' => ['Email', 'bi-envelope', 'Sign-up codes and welcome emails. Set the SMTP lines so the mail leaves from a real mailbox and stays out of Spam.', [
        'MAIL_FROM' => ['Sender address', 'email', 'Example: no-reply@codewemedia.com'],
        'MAIL_FROM_NAME' => ['Sender name', 'text', 'The name people see, example: Billora'],
        'MAIL_SMTP_HOST' => ['Mail server', 'host', 'Hostinger: smtp.hostinger.com · Zoho: smtp.zeptomail.in'],
        'MAIL_SMTP_PORT' => ['Mail server port', 'int', '465 (SSL) or 587 (STARTTLS)'],
        'MAIL_SMTP_USER' => ['Mail user name', 'text', 'The full mailbox address; for Zoho: emailapikey'],
        'MAIL_SMTP_PASS' => ['Mail password', 'secret', 'Password of the mailbox; for Zoho the password on the agent\'s SMTP page'],
        'MAIL_LOG_FILE' => ['Test: write emails to a file', 'path', 'For testing only: emails are written to this file and NOT sent. Keep it empty on a real site.'],
    ]],
    'db' => ['Database', 'bi-database', 'The site stops working with wrong values here, so the new values are tried first and refused when the database does not open.', [
        'DB_HOST' => ['Host', 'host', 'Usually localhost'],
        'DB_PORT' => ['Port', 'int', 'Usually 3306'],
        'DB_NAME' => ['Database name', 'text', ''],
        'DB_USER' => ['Database user', 'text', ''],
        'DB_PASS' => ['Database password', 'secret', ''],
    ]],
    'ai' => ['AI — bill reading, language', 'bi-stars', 'Anthropic (Claude). Used to read bill photos and to translate.', [
        'ANTHROPIC_API_KEY' => ['Anthropic API key', 'secret', 'From console.anthropic.com'],
        'BILL_OCR_MODEL' => ['Model that reads bills', 'text', 'Example: claude-haiku-5-5'],
        'VOICE_AI_MODEL' => ['Model for voice', 'text', ''],
        'LANG_AI_MODEL' => ['Model for translations', 'text', ''],
        'VOICE_USE_AI' => ['Use the AI for voice', 'bool', 'Off: only the free reader'],
        'SUPPORT_AI_MODEL' => ['Model for the support chat', 'text', 'Example: claude-haiku-5-5 (Vendhan only)'],
        'AI_MONTHLY_LIMIT' => ['Monthly limit', 'int', 'Most AI requests in a month'],
        'AI_USD_INR' => ['Rupees for one dollar', 'int', 'To show the AI cost in ₹'],
    ]],
    'tts' => ['Voice for videos (Sarvam AI)', 'bi-megaphone', 'Tamil voice of the How to use videos (tools/videos). Key: dashboard.sarvam.ai → API keys. Billed per character spoken.', [
        'SARVAM_API_KEY' => ['Sarvam API key', 'secret', 'Starts with sk_'],
        'SARVAM_TTS_MODEL' => ['Voice model', 'text', 'Example: bulbul:v4-flash'],
        'SARVAM_TTS_SPEAKER' => ['Speaker', 'text', 'Must match the model, example: vijay_ta_narration'],
    ]],
    'gst' => ['GSTIN search (Cashfree)', 'bi-search', 'Fills a supplier from the GSTIN. Keys: Cashfree → Secure ID → Developers → API keys.', [
        'CASHFREE_CLIENT_ID' => ['Client ID', 'secret', ''],
        'CASHFREE_CLIENT_SECRET' => ['Client secret', 'secret', ''],
        'CASHFREE_ENV' => ['Mode', 'env', ''],
        'CASHFREE_PUBLIC_KEY' => ['Public key file', 'path', 'Only when 2FA by public key is on'],
    ]],
    'app' => ['App and notifications', 'bi-phone', 'The Android app and its phone notifications.', [
        'FIREBASE_SA_FILE' => ['Firebase key file', 'path', 'Place of the key file on the server, outside the website folder'],
        'APP_DOWNLOAD_URL' => ['App download link', 'url', ''],
        'APP_LATEST_INFO_URL' => ['Latest version address', 'url', ''],
    ]],
    'lic' => ['Licence and support', 'bi-key', 'How a site reaches the licence server.', [
        'LICENCE_SERVER_URL' => ['Licence server address', 'url', ''],
        'SUPPORT_SERVER_URL' => ['Support chat address', 'url', 'Empty turns the support chat off'],
        'LICENCE_SIGN_SECRET' => ['Licence signing secret', 'lock', 'Only on vendhan. A change would stop every licence, so it is never shown or changed here.'],
    ]],
    'multi' => ['Many companies (billora)', 'bi-buildings', 'Only for billora.codewemedia.com.', [
        'MULTI_COMPANY' => ['Many companies on this site', 'lock', 'Fixed when the site was made; a change would hide all its companies.'],
        'TRIAL_DAYS' => ['Free trial days', 'int', ''],
        'PRODUCT_PAGE_HOSTS' => ['Product page addresses', 'text', 'With commas between them'],
        'COMPANY_HOST' => ['Address of the companies', 'host', ''],
    ]],
    'bl' => ['Link from vendhan to billora', 'bi-link-45deg', 'Only for vendhan: lets Licence → Customers show the Billora companies.', [
        'BILLORA_DB_HOST' => ['Billora database host', 'host', ''],
        'BILLORA_DB_NAME' => ['Billora database name', 'text', ''],
        'BILLORA_DB_USER' => ['Billora database user', 'text', ''],
        'BILLORA_DB_PASS' => ['Billora database password', 'secret', ''],
        'BILLORA_URL' => ['Billora address', 'url', ''],
        'BILLORA_DIR' => ['Billora folder', 'path', ''],
        'BILLORA_BILL_STORAGE_BASE' => ['Billora bill photos folder', 'path', ''],
        'BILLORA_TRIAL_DAYS' => ['Billora trial days', 'int', ''],
    ]],
    'files' => ['Files and backup', 'bi-hdd', 'Folders outside the website. A new folder must exist on the server first; old files are not moved.', [
        'BACKUP_DIR' => ['Backup folder', 'path', ''],
        'BACKUP_KEEP_DAYS' => ['Keep daily backups (days)', 'int', ''],
        'BACKUP_KEEP_MONTHS' => ['Keep monthly backups (months)', 'int', ''],
        'BILL_STORAGE_DIR' => ['Bill photos folder', 'path', ''],
        'BILL_STORAGE_BASE' => ['Bill photos folder (many companies)', 'path', ''],
        'LANG_PACK_DIR' => ['Language files folder', 'path', ''],
        'INVOICE_PDF_DIR' => ['Bill PDFs folder', 'path', 'Where shared bill PDFs are kept. Empty: the bills folder of the website'],
        'CONFIGURE_DIR' => ['Folder of this Configure page', 'lock', 'Holds the old copies of these files and the SSH / FTP details. A change would lose them, so it is never changed here.'],
    ]],
    'site' => ['Website and sign-in', 'bi-globe', '', [
        'SITE_URL' => ['Website address', 'url', ''],
        'CLEAN_URLS' => ['Addresses without .php', 'bool', ''],
        'SESSION_IDLE_HOURS' => ['Sign out after (hours unused)', 'int', 'Website only, the app stays signed in. Empty: 8'],
        'VENDHAN_BASE_URL' => ['Path of the pages', 'text', 'Leave empty: found by itself. Only when links point to the wrong folder, example: /vendhan/'],
        'LOGIN_DIRECTORY_URL' => ['Find-my-shop address', 'url', 'Where the app looks up a shop by email'],
        'LOGIN_DIRECTORY_HOSTS' => ['Find-my-shop: allowed domains', 'text', 'With commas between them'],
    ]],
];

/** Keys whose empty value means "the built-in choice": clearing one removes it from the file (define('X', '') would break the site). */
const CFG_EMPTY_REMOVES = ['INVOICE_PDF_DIR', 'VENDHAN_BASE_URL', 'SESSION_IDLE_HOURS'];

/** [$raw, $del]: a key of CFG_EMPTY_REMOVES sent empty moves from the values to the keys to remove. */
function cfg_cleared(array $raw, array $del): array
{
    foreach ($raw as $k => $v) if (in_array((string) $k, CFG_EMPTY_REMOVES, true) && is_string($v) && trim($v) === '') { unset($raw[$k]); $del[] = (string) $k; }
    return [$raw, $del];
}

function cfg_key(string $k): ?array
{
    foreach (CFG_KEYS as $s) if (isset($s[3][$k])) return $s[3][$k];
    return null;
}

/** A key nobody described: hidden when its name looks like a secret. */
function cfg_type(string $k): string
{
    return cfg_key($k)[1] ?? (preg_match('/PASS|SECRET|TOKEN|KEY|PIN|AUTH|SALT|DSN/', $k) ? 'secret' : 'text');
}

// ---------------------------------------------------------------- sites
/** The Billora sites beside this one: id (folder) => ['label', 'dir', 'file']. */
function cfg_sites(): array
{
    $base = dirname(APP_ROOT);
    $dom = preg_match('~/domains/([a-z0-9.-]+)/public_html$~i', $base, $m) ? '.' . $m[1] : '';
    $out = [];
    foreach (array_unique([APP_ROOT, ...(@glob($base . '/*', GLOB_ONLYDIR) ?: [])]) as $d) {
        if (!@is_file("$d/config/local.php") || !@is_file("$d/includes/licence.php")) continue;
        $out[basename($d)] = ['label' => basename($d) . $dom, 'dir' => $d, 'file' => "$d/config/local.php"];
    }
    return $out;
}

// ---------------------------------------------------------------- reading and changing a local.php
/**
 * The define()s of a PHP file: key => list of ['value', 'plain', 'from', 'to' (the value), 'start', 'end' (the statement)].
 * plain = a simple value in a simple statement at the top level; anything else is "written by hand" and left alone.
 */
function cfg_parse(string $src): array
{
    $t = PhpToken::tokenize($src, TOKEN_PARSE);
    $skip = fn(PhpToken $x) => $x->isIgnorable() && $x->id !== T_OPEN_TAG;
    $next = function (int $i) use ($t, $skip): int { do { $i++; } while (isset($t[$i]) && $skip($t[$i])); return $i; };
    $out = []; $depth = 0; $first = null;   // $first: first token of the running statement
    foreach ($t as $i => $x) {
        if ($x->text === '{' || $x->id === T_CURLY_OPEN || $x->id === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; $first = null; continue; }
        if ($x->text === '}') { $depth--; $first = null; continue; }
        if ($x->text === ';' || $x->id === T_OPEN_TAG) { $first = null; continue; }
        if ($skip($x)) continue;
        $first ??= $i;
        if (!$x->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || strtolower(ltrim($x->text, '\\')) !== 'define') continue;
        $a = $next($i); $b = $next($a); $c = $next($b);
        if (($t[$a]->text ?? '') !== '(' || ($t[$b]->id ?? 0) !== T_CONSTANT_ENCAPSED_STRING || ($t[$c]->text ?? '') !== ',') continue;
        $key = substr($t[$b]->text, 1, -1);
        $v = []; $p = 0; $j = $next($c);
        for (; isset($t[$j]); $j = $next($j)) {
            if ($p === 0 && ($t[$j]->text === ')' || $t[$j]->text === ',')) break;
            if (in_array($t[$j]->text, ['(', '['], true)) $p++;
            if (in_array($t[$j]->text, [')', ']'], true)) $p--;
            $v[] = $t[$j];
        }
        $end = $next($j);
        $before = '';
        for ($k = $first; $k < $i; $k++) if (!$skip($t[$k])) $before .= $t[$k]->text;
        $guard = preg_match('/^\\\\?defined\(([\'"])' . preg_quote($key, '/') . '\1\)(\|\||or)$/i', $before);
        [$val, $isPlain] = count($v) === 1 ? cfg_literal($v[0]) : [null, false];
        $isPlain = $isPlain && $depth === 0 && ($before === '' || $guard) && ($t[$j]->text ?? '') === ')' && ($t[$end]->text ?? '') === ';';
        $out[$key][] = ['value' => $isPlain ? $val : null, 'plain' => $isPlain,
            'from' => $v ? $v[0]->pos : 0, 'to' => $v ? end($v)->pos + strlen(end($v)->text) : 0,
            'start' => $t[$first]->pos, 'end' => isset($t[$end]) ? $t[$end]->pos + 1 : 0];
    }
    return $out;
}

function cfg_literal(PhpToken $x): array
{
    $s = $x->text;
    if ($x->id === T_LNUMBER && ctype_digit($s) && ($s === '0' || $s[0] !== '0')) return [(int) $s, true];
    if ($x->id === T_STRING && in_array(strtolower($s), ['true', 'false'], true)) return [strtolower($s) === 'true', true];
    if ($x->id !== T_CONSTANT_ENCAPSED_STRING) return [null, false];
    $in = substr($s, 1, -1);
    if ($s[0] === "'") return [preg_replace("/\\\\([\\\\'])/", '$1', $in), true];
    return str_contains($in, '\\') ? [null, false] : [$in, true];
}

/** The new text of a local.php: $set key => value, $del list of keys. Throws when it cannot be done safely. */
function cfg_change(string $src, array $set, array $del): string
{
    $old = cfg_parse($src);
    $new = $src;
    foreach ($del as $k) {
        while ($hit = cfg_parse($new)[$k][0] ?? null) {
            if (!$hit['plain']) throw new RuntimeException("$k is written by hand in the file — change it there.");
            $tail = substr($new, $hit['end']);
            if (preg_match('~^[ \t]*(//[^\n]*)?(\r?\n|$)~', $tail, $m)) $tail = substr($tail, strlen($m[0]));
            $new = substr($new, 0, $hit['start']) . $tail;
        }
    }
    foreach ($set as $k => $v) {
        $code = var_export($v, true);
        if ($hit = cfg_parse($new)[$k][0] ?? null) {
            if (!$hit['plain']) throw new RuntimeException("$k is written by hand in the file — change it there.");
            $new = substr($new, 0, $hit['from']) . $code . substr($new, $hit['to']);
            continue;
        }
        $line = "defined('$k') || define('$k', $code);\n";
        $end = null;   // a closing PHP tag at the end of the file: the line goes before it
        foreach (PhpToken::tokenize($new) as $x) $end = $x->id === T_CLOSE_TAG ? $x->pos : ($x->id === T_OPEN_TAG ? null : $end);
        $new = $end === null ? rtrim($new) . "\n" . $line : rtrim(substr($new, 0, $end)) . "\n" . $line . substr($new, $end);
    }
    // the result must hold exactly what was asked, everything else as it was
    $want = [];
    foreach ($old as $k => $hits) if (!in_array($k, $del, true)) $want[$k] = [$hits[0]['plain'], $hits[0]['value']];
    foreach ($set as $k => $v) $want[$k] = [true, $v];
    $got = array_map(fn($hits) => [$hits[0]['plain'], $hits[0]['value']], cfg_parse($new));
    ksort($want); ksort($got);
    if ($want !== $got) throw new RuntimeException('The new file did not pass the check, so nothing was changed.');
    return $new;
}

/** A typed value → what goes into the file. Throws with a message for the owner. */
function cfg_clean(string $key, string $raw): string|int|bool
{
    $type = cfg_type($key); $label = cfg_key($key)[0] ?? $key;
    $v = $type === 'secret' ? $raw : trim($raw);
    $bad = fn(string $why) => throw new InvalidArgumentException("$label: $why");
    if (preg_match('/[\x00-\x1F\x7F]/', $v) || !mb_check_encoding($v, 'UTF-8')) $bad('this has characters that cannot be saved.');
    if (strlen($v) > 4000) $bad('this is too long.');
    switch ($type) {
        case 'lock': $bad('cannot be changed here.');
        case 'int': if (!preg_match('/^\d{1,9}$/', $v)) $bad('type a number.'); return (int) $v;
        case 'bool': return $v === '1';
        case 'env': if (!in_array($v, ['production', 'sandbox'], true)) $bad('choose production or sandbox.'); return $v;
    }
    if ($v === '') return '';
    if ($type === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $bad('type a full email address.');
    if ($type === 'url' && !preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/\S*)?$~i', $v)) $bad('type an address that starts with https://');
    if ($type === 'host' && !preg_match('/^[a-z0-9.-]+$/i', $v)) $bad('type only the server name, without https://');
    if ($type === 'path' && !preg_match('~^/[^\s]*$~', $v)) $bad('type the full place on the server, starting with /');
    return $v;
}

/** What the browser gets for one site: never a secret's value. */
function cfg_view(string $file): array
{
    $src = @file_get_contents($file);
    if ($src === false) throw new RuntimeException('The config file of this site cannot be read from here.');
    $out = [];
    foreach (cfg_parse($src) as $k => [$h]) {
        $type = cfg_type($k);
        $out[$k] = ['type' => $type, 'plain' => $h['plain'], 'filled' => !$h['plain'] || $h['value'] !== '',
                    'value' => $h['plain'] && !in_array($type, ['secret', 'lock'], true) ? (is_bool($h['value']) ? ($h['value'] ? '1' : '0') : (string) $h['value']) : null];
    }
    return $out;
}

/** Saves changes into a site's local.php; returns the names of the changed keys. */
function cfg_save(string $site, array $raw, array $del): array
{
    $file = realpath(cfg_sites()[$site]['file'] ?? '') ?: throw new InvalidArgumentException('Choose a website.');
    return cfg_locked(function () use ($site, $file, $raw, $del) {
        $src = (string) file_get_contents($file);
        $now = cfg_parse($src);
        [$raw, $del] = cfg_cleared($raw, $del);
        $set = [];
        foreach ($raw as $k => $v) {
            $k = (string) $k;
            if (!preg_match('/^[A-Z][A-Z0-9_]{2,59}$/', $k) || !is_string($v)) throw new InvalidArgumentException('A key name has only CAPITAL letters, numbers and _');
            $v = cfg_clean($k, $v);
            if (!isset($now[$k]) || !$now[$k][0]['plain'] || $now[$k][0]['value'] !== $v) $set[$k] = $v;
        }
        $del = array_values(array_unique(array_filter($del, fn($k) => is_string($k) && isset($now[$k]))));
        foreach ($del as $k) {
            if (cfg_type($k) === 'lock') throw new InvalidArgumentException("$k cannot be removed here.");
            if (in_array($k, ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'], true)) throw new InvalidArgumentException("$k is needed, so it cannot be removed.");
        }
        if (!$set && !$del) return [];
        $new = cfg_change($src, $set, $del);
        $names = [...array_keys($set), ...$del];
        foreach (['DB_', 'BILLORA_DB_'] as $p) {
            if (!preg_grep('/^' . $p . '/', $names)) continue;
            $c = array_map(fn($h) => $h[0]['value'], cfg_parse($new));
            if (($c[$p . 'NAME'] ?? '') !== '' && ($err = cfg_db_error($c, $p))) throw new RuntimeException("The database does not open with these values, so nothing was changed. $err");
        }
        $bak = cfg_dir() . '/local.php.' . $site . '.' . date('Ymd_His') . '.' . bin2hex(random_bytes(2));
        if (file_put_contents($bak, $src) !== strlen($src)) throw new RuntimeException('The old file could not be copied, so nothing was changed.');
        chmod($bak, 0600);
        $tmp = $file . '.new.php';   // .php: never shown as text, and config/ is closed to visitors
        $mode = fileperms($file) & 0777;
        if (@file_put_contents($tmp, $new) !== strlen($new) || !chmod($tmp, $mode) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('The config file of this site cannot be written from here. Nothing was changed.');
        }
        if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
        $all = glob(cfg_dir() . "/local.php.$site.*") ?: [];
        foreach (array_slice($all, 0, -20) as $old) @unlink($old);   // the last 20 of each site
        cfg_log($site, implode(', ', $names));
        return $names;
    });
}

function cfg_db_error(array $c, string $p): string
{
    try {
        new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', ($c[$p . 'HOST'] ?? '') ?: 'localhost', $c['DB_PORT'] ?? 3306, $c[$p . 'NAME']),
            $c[$p . 'USER'] ?? '', $c[$p . 'PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        return '';
    } catch (PDOException $e) { return match ((int) $e->getCode()) { 1045, 1044 => 'The user or password is wrong.', 1049 => 'There is no database with that name.', default => 'The database server does not answer.' }; }
}

// ---------------------------------------------------------------- private folder, change list, lock, password
function cfg_dir(): string
{
    $d = defined('CONFIGURE_DIR') ? CONFIGURE_DIR : (defined('BILL_STORAGE_DIR') && BILL_STORAGE_DIR !== '' ? dirname(BILL_STORAGE_DIR) . '/configure' : '');
    if ($d === '' || (!is_dir($d) && !@mkdir($d, 0700, true)) || !is_writable($d)) throw new RuntimeException('The private folder for Configure cannot be written. Set CONFIGURE_DIR in this site\'s config/local.php.');
    if (str_starts_with(realpath($d) . '/', realpath(APP_ROOT) . '/')) throw new RuntimeException('CONFIGURE_DIR must be outside the website folder.');
    return $d;
}

function cfg_locked(callable $fn): mixed
{
    $h = fopen(cfg_dir() . '/lock', 'c');
    flock($h, LOCK_EX);
    try { return $fn(); } finally { flock($h, LOCK_UN); fclose($h); }
}

/** Who changed what — names only, never a value. */
function cfg_log(string $site, string $what): void
{
    $f = cfg_dir() . '/changes.log';
    file_put_contents($f, json_encode([date('Y-m-d H:i:s'), $site, $what, (string) ($_SERVER['REMOTE_ADDR'] ?? '')], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    chmod($f, 0600);
}

function cfg_changes(int $n = 10): array
{
    $l = @file(cfg_dir() . '/changes.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return array_reverse(array_map(fn($x) => json_decode($x, true), array_slice($l, -$n)));
}

const CFG_UNLOCK_SECONDS = 600;

function cfg_unlocked(): bool
{
    $s = $_SESSION['cfg_unlock'] ?? null;
    return $s && $s[0] === (int) current_user()['id'] && time() - $s[1] < CFG_UNLOCK_SECONDS;
}

/** The login password again: opens secrets and saving for 10 minutes. 5 wrong tries: wait 15 minutes. */
function cfg_unlock(string $password): void
{
    cfg_locked(function () use ($password) {
        $f = cfg_dir() . '/tries.json';
        $tries = array_filter(json_decode((string) @file_get_contents($f), true) ?: [], fn($t) => time() - $t < 900);
        if (count($tries) >= 5) throw new RuntimeException('Too many wrong passwords. Wait 15 minutes.');
        $u = current_user();
        if (!password_verify($password, (string) scalar("SELECT password_hash FROM users WHERE id = ?", [$u['id']]))) {
            file_put_contents($f, json_encode([...array_values($tries), time()]));
            cfg_log('—', 'wrong password');
            throw new RuntimeException('That is not the password of this login.');
        }
        @unlink($f);
        $_SESSION['cfg_unlock'] = [(int) $u['id'], time()];
    });
}

// ---------------------------------------------------------------- SSH / FTP details
const CFG_ACCESS = ['ssh' => 22, 'ftp' => 21];   // usual ports

function cfg_crypt_key(): string
{
    return sodium_crypto_generichash('billora-configure|' . LICENCE_SIGN_SECRET, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

/** ['vendhan' => ['ssh' => [host, port, user, folder, pass], 'ftp' => […]], …]; servers added by hand have 'label'. */
function cfg_servers(): array
{
    $b = @file_get_contents(cfg_dir() . '/servers.enc');
    if ($b === false || $b === '') return [];
    $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    $j = sodium_crypto_secretbox_open(substr($b, $n), substr($b, 0, $n), cfg_crypt_key());
    if ($j === false) throw new RuntimeException('The saved SSH and FTP details cannot be opened (the licence secret was changed).');
    return json_decode($j, true) ?: [];
}

function cfg_servers_write(array $all): void
{
    $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $f = cfg_dir() . '/servers.enc';
    $b = $n . sodium_crypto_secretbox(json_encode($all, JSON_THROW_ON_ERROR), $n, cfg_crypt_key());
    if (file_put_contents("$f.tmp", $b) !== strlen($b) || !chmod("$f.tmp", 0600) || !rename("$f.tmp", $f)) throw new RuntimeException('The details could not be saved.');
}

/** Saves (or with $in = null removes) the SSH or FTP details of the given servers. An empty password keeps the saved one. */
function cfg_access_save(array $ids, string $kind, ?array $in): void
{
    if (!isset(CFG_ACCESS[$kind])) throw new InvalidArgumentException('SSH or FTP?');
    if ($in !== null) {
        $in = array_map(fn($v) => is_string($v) ? $v : '', $in) + ['host' => '', 'port' => '', 'user' => '', 'folder' => '', 'pass' => ''];
        foreach ($in as $k => $v) if (preg_match('/[\x00-\x1F\x7F]/', $v) || strlen($v) > 500) throw new InvalidArgumentException('One of the boxes has characters that cannot be saved.');
        if (!preg_match('/^[a-z0-9][a-z0-9.:-]*$/i', trim($in['host']))) throw new InvalidArgumentException('Type the host (server name or IP number).');
        if (!preg_match('/^[a-z0-9_][a-z0-9_.@-]*$/i', trim($in['user']))) throw new InvalidArgumentException('Type the user name.');
        $port = trim($in['port']) === '' ? CFG_ACCESS[$kind] : (int) $in['port'];
        if ($port < 1 || $port > 65535) throw new InvalidArgumentException('The port is a number from 1 to 65535.');
    }
    cfg_locked(function () use ($ids, $kind, $in, &$port) {
        $all = cfg_servers();
        foreach ($ids as $id) {
            if (!isset(cfg_sites()[$id]) && !isset($all[$id])) throw new InvalidArgumentException('Choose a server.');
            if ($in === null) { unset($all[$id][$kind]); if (empty($all[$id])) unset($all[$id]); continue; }
            $all[$id][$kind] = ['host' => trim($in['host']), 'port' => $port, 'user' => trim($in['user']), 'folder' => trim($in['folder']),
                                'pass' => $in['pass'] !== '' ? $in['pass'] : (string) ($all[$id][$kind]['pass'] ?? '')];
        }
        cfg_servers_write($all);
        cfg_log(implode(', ', $ids), strtoupper($kind) . ($in === null ? ' removed' : ' saved'));
    });
}

/** "+ Add a server" / "− Remove": a server without a Billora site here (SSH and FTP details only). */
function cfg_server_add(string $label): string
{
    $label = strtolower(trim($label));
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,80}$/', $label)) throw new InvalidArgumentException('Type the server\'s address, example: codewemedia.com');
    return cfg_locked(function () use ($label) {
        $all = cfg_servers(); $id = 'x-' . $label;
        if (isset($all[$id]) || in_array($label, array_column(cfg_sites(), 'label'), true)) throw new InvalidArgumentException('This server is already in the list.');
        $all[$id] = ['label' => $label];
        cfg_servers_write($all); cfg_log($id, 'server added');
        return $id;
    });
}

function cfg_server_remove(string $id): void
{
    cfg_locked(function () use ($id) {
        $all = cfg_servers();
        if (!isset($all[$id]['label'])) throw new InvalidArgumentException('This server cannot be removed.');
        unset($all[$id]);
        cfg_servers_write($all); cfg_log($id, 'server removed');
    });
}
