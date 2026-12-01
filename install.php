<?php
/**
 * First-time setup wizard.
 *   0. Database   — MySQL host / database name / login. Checks the login, creates the (empty) database when missing
 *                   and writes config/local.php (or shows its text to paste when the web server may not write it).
 *                   Shown on a new install (no config/local.php), whenever the saved login does not work (wrong
 *                   password, database missing, server not answering …) so it can be corrected here, and on request
 *                   ("Change" link). Changing the database of a shop that is already set up needs that shop's admin login.
 *   1. Your shop   — company name, phone, address, state, GSTIN, invoice prefix (saved to settings)
 *   2. Edition     — Demo (no key: 1 hour, limited, data cleared every night), Professional or Enterprise (licence
 *                    key, checked with the licence server — includes/licence.php). The licence server skips it.
 *   3. Your login  — the owner's (admin) account: role "admin" = every privilege
 *   4. Done        — go to Sign In (username filled in); after signing in the app opens Quick Bill.
 * While no user exists every load creates any missing tables from config/schema.sql (empty, plus the built-in roles
 * and privileges) and marks all migrations as applied. Once a user exists the wizard is closed: it only says
 * "already set up", shows which database it uses, and changes nothing.
 */
define('LICENCE_NO_GUARD', true);   // the wizard stays open whatever the licence says
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$err = null; $errors = []; $dbNote = null; $pasteConfig = null; $connErr = null;
$localFile = __DIR__ . '/config/local.php';
$hasConfig = is_file($localFile) || getenv('DB_USER') !== false;

// ---- what the server needs
$reqs = [
    ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1', '>='), 'This server has PHP ' . PHP_VERSION . '.'],
    ['PHP MySQL driver (pdo_mysql)', extension_loaded('pdo_mysql'), 'Install it, e.g. sudo apt install php-mysql'],
    ['PHP mbstring', extension_loaded('mbstring'), 'sudo apt install php-mbstring'],
    ['PHP GD (images)', extension_loaded('gd'), 'sudo apt install php-gd'],
    ['Libraries (vendor folder)', is_file(__DIR__ . '/vendor/autoload.php'), 'Run: composer install --no-dev'],
    ['PHP sodium (licence check)', function_exists('sodium_crypto_sign_verify_detached'), 'Turn on the "sodium" extension in the PHP settings of your hosting panel'],
    ['PHP zlib', function_exists('gzopen'), 'Turn on the "zlib" extension in the PHP settings of your hosting panel'],
];
$reqFail = array_filter($reqs, fn($r) => !$r[1]);
if (!$reqFail) require_once __DIR__ . '/includes/invoice_pdf.php';   // GST_STATES
require_once __DIR__ . '/includes/migrate.php';                      // sql_statements(), migrations_*()

/** A MySQL connection error as [form field, message a shop owner understands]. */
function db_error(PDOException $e, string $name, string $host, int $port): array
{
    $code = (int) ($e->errorInfo[1] ?? 0) ?: (int) $e->getCode();
    if ($code === 1045) {
        // MySQL's own words say which login was refused and from where — show them, plus the usual fix on shared hosting
        $why = preg_replace('/^SQLSTATE\[[^\]]*\]\s*\[\d+\]\s*/', '', $e->getMessage());
        $tip = $host !== 'localhost' && $host !== '127.0.0.1' ? ' On shared hosting (Hostinger …) the server must be "localhost".'
             : ' Check the user name and password in your hosting panel (copy them exactly, no spaces).';
        return ['db_pass', 'The database server refused this login: ' . $why . '.' . $tip];
    }
    if ($code === 1049) return ['db_name', "Database \"$name\" does not exist yet. Press Save — it is created for you."];
    if ($code === 1044 || $code === 1142) return ['db_name', "This MySQL user may not create or use \"$name\". Create the database in your hosting panel (and give this user access), then try again."];
    if (in_array($code, [2002, 2005, 2006], true) || str_contains($e->getMessage(), 'getaddrinfo')) return ['db_host', "No MySQL server answers at $host:$port."];
    return ['db_host', 'MySQL error: ' . $e->getMessage()];
}

// ---- the database in the saved settings: does it answer, and is a shop already set up in it?
$users = 0;
if ($hasConfig && !$reqFail) {
    try {
        $hasUsersTable = (bool) scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'");
        $users = $hasUsersTable ? (int) scalar("SELECT COUNT(*) FROM users") : 0;
    } catch (PDOException $e) {
        $connErr = db_error($e, DB_NAME, DB_HOST, (int) DB_PORT);
    }
}
$setUp = $users > 0;
// changing the database of a set-up shop needs its admin: signed in as admin, or the admin login typed in the form
$adminSignedIn = $setUp && is_admin();
// the database form: new install, saved login does not work, or asked for
$dbStep = !$reqFail && (!$hasConfig || $connErr !== null || get('db') === 'edit' || post('step') === '0');

// ---- step 0: save the database login
if ($dbStep && $_SERVER['REQUEST_METHOD'] === 'POST' && post('step') === '0') {
    check_csrf();
    $c = ['host' => trim((string) post('db_host')) ?: 'localhost', 'port' => (int) post('db_port') ?: 3306,
          'name' => trim((string) post('db_name')), 'user' => trim((string) post('db_user')), 'pass' => (string) post('db_pass')];
    if ($c['pass'] === '' && $hasConfig && !post('db_pass_none')) $c['pass'] = (string) DB_PASS;   // empty = keep the saved password
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $c['name'])) $errors['db_name'] = 'Use letters, numbers and _ only, e.g. billing.';
    if ($c['user'] === '') $errors['db_user'] = 'Enter the MySQL username.';
    if (!preg_match('/^[A-Za-z0-9.\-_:\[\]]{1,255}$/', $c['host'])) $errors['db_host'] = 'Enter a host name, e.g. localhost.';
    if ($setUp && !$adminSignedIn) {
        $au = one("SELECT * FROM users WHERE username = ? AND active = 1 AND role = 'admin'", [trim((string) post('admin_user'))]);
        if (!$au || !password_verify((string) post('admin_pass'), $au['password_hash'])) {
            $errors['admin_pass'] = 'This is not an admin login of the shop in the current database.';
        }
    }
    if (!$errors) {
        try {
            $connect = fn(string $h) => new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $h, $c['port']), $c['user'], $c['pass'],
                                                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            try {
                $pdo = $connect($c['host']);
            } catch (PDOException $first) {
                // shared hosting (Hostinger …) gives an outside address like srv1672.hstgr.io, but the site itself must use
                // localhost: try that before giving up, and keep it when it works
                if (in_array(strtolower($c['host']), ['localhost', '127.0.0.1'], true)) throw $first;
                try { $pdo = $connect('localhost'); $c['host'] = 'localhost'; } catch (PDOException $second) { throw $first; }
            }
            $exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = " . $pdo->quote($c['name']))->fetchColumn();
            if (!$exists) {
                $pdo->exec("CREATE DATABASE `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } else {
                // an existing database must be empty or already ours — never mix our tables into another app's database
                $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($c['name']))->fetchColumn();
                $ours = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($c['name']) . " AND table_name IN ('invoices','items','settings')")->fetchColumn();
                if ($tables > 0 && $ours < 3) $errors['db_name'] = "Database \"{$c['name']}\" already has other tables (another program's). Use a new name (it will be created) or an empty database.";
                else $pdo->exec("USE `{$c['name']}`");   // checks this login may use it
            }
        } catch (PDOException $e) {
            [$f, $m] = db_error($e, $c['name'], $c['host'], $c['port']);
            $errors[$f] = $m;
        }
    }
    if (!$errors) {
        // keep everything else in an existing config/local.php (backups, API key …); only the DB_* lines change
        $text = is_file($localFile) ? (string) file_get_contents($localFile) : (string) @file_get_contents(__DIR__ . '/config/local.sample.php');
        foreach (['DB_HOST' => $c['host'], 'DB_PORT' => $c['port'], 'DB_NAME' => $c['name'], 'DB_USER' => $c['user'], 'DB_PASS' => $c['pass']] as $k => $v) {
            $line = "defined('$k') || define('$k', " . var_export($v, true) . ");" . ($k === 'DB_NAME' ? "   // keep \"defined() ||\": the tests use their own database" : '');
            $text = preg_replace("/^\s*defined\('$k'\).*$/m", str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $text, 1, $n);
            if (!$n) $text = rtrim($text) . "\n$line\n";
        }
        $text = preg_replace('/^\/\/ Copy to config\/local\.php and fill in\./m', '// Written by the setup wizard on ' . date('d-M-Y h:i A') . '.', $text, 1);
        $new = !is_file($localFile);
        if (@file_put_contents($localFile, $text, LOCK_EX) !== false) {
            if ($new) @chmod($localFile, 0640);
            if (function_exists('opcache_invalidate')) @opcache_invalidate($localFile, true);   // next request must read the new login
            unset($_SESSION['uid']);
            redirect('install.php');   // next load uses the new login and creates the tables
        }
        $pasteConfig = $text;   // web server may not write config/: show the file to save by hand
    }
} elseif ($connErr && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $errors[$connErr[0]] = $connErr[1];   // show what is wrong with the saved login next to its field
}

$shopDone = false; $edDone = false; $edPick = 'demo'; $edKey = '';
if ($reqFail || $dbStep) {
    $step = 0;
} else try {
    if (!$setUp) {
        // brand-new (or half-made) database: create every missing table, the built-in roles and the privilege list
        foreach (sql_statements((string) file_get_contents(__DIR__ . '/config/schema.sql')) as $i => $stmt) {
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
    } elseif ($pending = migrations_pending()) {
        $dbNote = count($pending) . ' database update(s) pending — run: php tools/migrate.php';
    }
    $shopDone = setting('setup_shop_done') === '1';
    if (licence_is_server() && $shopDone && setting('setup_edition_done') !== '1') save_setting('setup_edition_done', '1');   // always Enterprise
    $edDone = setting('setup_edition_done') === '1';
} catch (Throwable $ex) {
    $err = $ex->getMessage();
}

if (!isset($step)) $step = $setUp ? 4 : (!$shopDone || get('step') === '1' ? 1 : (!$edDone || get('step') === '2' ? 2 : 3));

if ($step > 0 && !$err && !$setUp && $_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (post('step') === '1') {
        $f = [];
        foreach (['company_name', 'company_phone', 'company_address', 'company_state_code', 'company_gstin', 'company_email', 'invoice_prefix'] as $k) $f[$k] = trim((string) post($k));
        $biz = isset(BUSINESS_TYPES[post('business_type')]) ? post('business_type') : '';
        if ($biz === '') $errors['business_type'] = 'Choose what your shop sells.';
        $f['company_gstin'] = strtoupper(str_replace(' ', '', $f['company_gstin']));
        $f['invoice_prefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $f['invoice_prefix']));
        if ($f['company_name'] === '') $errors['company_name'] = 'Enter your shop name.';
        if (!preg_match('/^\+?[0-9 \-]{10,15}$/', $f['company_phone'])) $errors['company_phone'] = 'Enter a 10-digit phone number.';
        if (!isset(GST_STATES[$f['company_state_code']])) $errors['company_state_code'] = 'Choose your state.';
        if ($f['company_gstin'] !== '') {
            if (!preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/', $f['company_gstin'])) $errors['company_gstin'] = 'GSTIN has 15 characters, like 33ABCDE1234F1Z5.';
            elseif (substr($f['company_gstin'], 0, 2) !== $f['company_state_code']) $errors['company_gstin'] = 'This GSTIN belongs to state code ' . substr($f['company_gstin'], 0, 2) . ' — check the state or the GSTIN.';
        }
        if ($f['company_email'] !== '' && !filter_var($f['company_email'], FILTER_VALIDATE_EMAIL)) $errors['company_email'] = 'This email looks wrong.';
        if ($f['invoice_prefix'] === '' || strlen($f['invoice_prefix']) > 8) $errors['invoice_prefix'] = 'Use 2–8 letters, e.g. ' . (initials($f['company_name']) ?: 'INV') . '.';
        if (!$errors) {
            foreach ($f as $k => $v) save_setting($k, $v);
            save_setting('company_state', GST_STATES[$f['company_state_code']]);
            save_setting('business_type', $biz);
            if (!scalar("SELECT 1 FROM items LIMIT 1")) save_setting('item_code_prefix', substr($f['invoice_prefix'], 0, 4));   // product codes start like the bills
            apply_business_defaults($biz);
            save_setting('setup_shop_done', '1');
            save_setting('pdf_settings_ts', (string) time());
            redirect('install.php?step=2');
        }
        $step = 1;
    } elseif (post('step') === '2' && $shopDone) {
        // edition: Demo needs nothing; Professional / Enterprise activate their key with the licence server now
        $edPick = isset(EDITIONS[post('edition')]) ? post('edition') : 'demo';
        $edKey = trim((string) post('licence_key'));
        if ($edPick === 'demo') {
            if (setting('licence_token', '') === '') {
                save_setting('demo_wipe', '1');                      // a Demo is cleared every night
                save_setting('demo_started_at', date('Y-m-d H:i:s'));
                save_setting('demo_wiped_on', today());              // first clean-up tonight, not now
            }
            save_setting('setup_edition_done', '1');
            redirect('install.php?step=3');
        }
        [$good, $m] = licence_activate($edKey, $edPick);
        if ($good) { save_setting('setup_edition_done', '1'); redirect('install.php?step=3'); }
        $errors['licence_key'] = $m;
        $step = 2;
    } elseif (post('step') === '3' && $shopDone && $edDone) {
        $name = trim((string) post('name')); $un = trim((string) post('username'));
        $pw = (string) post('password'); $pw2 = (string) post('password2');
        if ($name === '') $errors['name'] = 'Enter your name.';
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $un)) $errors['username'] = '3–30 letters or numbers, no spaces.';
        if (strlen($pw) < 6) $errors['password'] = 'Use at least 6 characters.';
        elseif ($pw !== $pw2) $errors['password2'] = 'The two passwords are not the same.';
        if (!$errors) {
            // the owner: role "admin" has every privilege (no row in role_permissions = allowed)
            insert('users', ['name' => $name, 'username' => $un, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
            unset($_SESSION['uid']);
            redirect('install.php?done=' . urlencode($un));
        }
        $step = 3;
    }
}

function initials(string $name): string
{
    $w = preg_split('/[^A-Za-z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY);
    return substr(count($w) > 1 ? implode('', array_map(fn($x) => $x[0], $w)) : ($w[0] ?? ''), 0, 4);
}
$val = fn(string $k, string $d = '') => e($_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post($k) : $d);
$bad = fn(string $k) => isset($errors[$k]) ? ' is-invalid' : '';
$msg = fn(string $k) => isset($errors[$k]) ? '<div class="invalid-feedback">' . e($errors[$k]) . '</div>' : '';
$HU = url('assets/hope-ui/');
$steps = [0 => ['Database', 'bi-database'], 1 => ['Your shop', 'bi-shop'], 2 => ['Edition', 'bi-gem'], 3 => ['Your login', 'bi-person-lock'], 4 => ['Start billing', 'bi-receipt']];
// "Database: vendhan on localhost · Change" — shown under the steps so a wrong database is easy to spot
$dbBar = $hasConfig && !$connErr && !$reqFail && $step > 0
    ? '<div class="setup-dbbar"><i class="bi bi-database-check"></i> Database <strong>' . e(DB_NAME) . '</strong> on ' . e(DB_HOST)
      . ' · <a href="' . e(url('install.php?db=edit')) . '">Change</a></div>'
    : '';
?>
<!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup · Billora</title>
<link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $HU ?>css/dark.min.css?v=4.0.0">
<link href="<?= url('assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/theme.css') ?>" rel="stylesheet">
<script src="<?= url('assets/js/theme.js') ?>"></script>
</head>
<body class="setup-body">
<main class="setup-wrap<?= $step === 2 ? ' setup-wide' : '' ?>">
  <div class="setup-brand"><span class="setup-logo"><i class="bi bi-gear-wide-connected"></i></span>
    <div><div class="fw-bold fs-5">Welcome! Let's set up your billing</div><div class="text-muted small">A few short steps — about two minutes.</div></div></div>

  <ol class="setup-steps">
    <?php foreach ($steps as $n => [$label, $icon]): ?>
      <li class="<?= $n < $step ? 'done' : ($n === $step ? 'now' : '') ?>"><span class="dot"><i class="bi <?= $n < $step ? 'bi-check-lg' : $icon ?>"></i></span><span class="lbl"><small>Step <?= $n + 1 ?></small><?= $label ?></span></li>
    <?php endforeach; ?>
  </ol>
  <?= $dbBar ?>

  <div class="card setup-card"><div class="card-body p-4">
  <?php if ($err): ?>
    <h5 class="text-danger"><i class="bi bi-database-x"></i> The tables could not be created</h5>
    <p class="mb-2">The database answers, but setting it up failed. Check that this MySQL user may create tables in
      <strong><?= e(DB_NAME) ?></strong>, or use another database.</p>
    <pre class="small bg-light p-2 rounded"><?= e($err) ?></pre>
    <div class="d-flex justify-content-between mt-3">
      <a class="btn btn-light" href="<?= url('install.php') ?>"><i class="bi bi-arrow-clockwise"></i> Try again</a>
      <a class="btn btn-primary" href="<?= url('install.php?db=edit') ?>"><i class="bi bi-pencil"></i> Change database settings</a>
    </div>

  <?php elseif ($step === 0 && $reqFail): ?>
    <h4 class="mb-1">This server needs a few things first</h4>
    <p class="text-muted mb-3">Fix the red items, then reload this page.</p>
    <ul class="list-group mb-0">
      <?php foreach ($reqs as [$label, $ok, $fix]): ?>
        <li class="list-group-item d-flex gap-2"><i class="bi <?= $ok ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger' ?>"></i>
          <div><?= e($label) ?><?php if (!$ok): ?><div class="small text-muted"><?= e($fix) ?></div><?php endif; ?></div></li>
      <?php endforeach; ?>
    </ul>

  <?php elseif ($step === 0 && $pasteConfig !== null): ?>
    <h4 class="mb-1"><i class="bi bi-check-circle text-success"></i> Database is ready — one file to save</h4>
    <p class="text-muted">The database login works and the database exists, but the web server is not allowed to write the settings file.
      Save the text below as <code><?= e($localFile) ?></code> (replace everything in it), then press <strong>Continue</strong>. The tables are created automatically.</p>
    <textarea class="form-control font-monospace small" rows="12" readonly onclick="this.select()"><?= e($pasteConfig) ?></textarea>
    <div class="small text-muted mt-2">It holds the database password: keep it private (e.g. <code>chmod 640</code>). It is never added to git.</div>
    <div class="d-flex justify-content-end mt-3"><a class="btn btn-primary btn-lg px-4" href="<?= url('install.php') ?>">Continue <i class="bi bi-arrow-right"></i></a></div>

  <?php elseif ($step === 0): ?>
    <?php if (!$hasConfig): ?>
      <h4 class="mb-1">Connect your database</h4>
      <p class="text-muted mb-4">Enter the MySQL login from your server or hosting panel. If the database does not exist yet it is created for you,
        with all its tables — empty and ready.</p>
    <?php elseif ($connErr && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
      <h4 class="mb-1 text-danger"><i class="bi bi-database-x"></i> Cannot connect to the database</h4>
      <p class="text-muted mb-4">The saved database settings do not work: <strong><?= e($connErr[1]) ?></strong><br>
        Correct them below and press <strong>Save</strong>. A database that does not exist yet is created, with all its tables.</p>
    <?php else: ?>
      <h4 class="mb-1">Change database settings</h4>
      <p class="text-muted mb-4">A new database name gives a new, empty database with all tables. Choosing a database that already has
        this billing software's data opens that shop.</p>
    <?php endif; ?>
    <?php if ($setUp && !$adminSignedIn): ?>
      <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle"></i> This copy is now using database <strong><?= e(DB_NAME) ?></strong>, where the shop
        <strong><?= e(company_name()) ?></strong> is already set up. To move to another database, also enter that shop's
        <strong>admin</strong> username and password (at the bottom).
      </div>
    <?php endif; ?>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="0">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Database name <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('db_name') ?>" name="db_name" value="<?= $val('db_name', $hasConfig ? (string) DB_NAME : 'billing') ?>" required autofocus><?= $msg('db_name') ?>
          <div class="form-text">New name = a new, empty database is made.</div></div>
        <div class="col-md-4"><label class="form-label">Server (host)</label>
          <input class="form-control form-control-lg<?= $bad('db_host') ?>" name="db_host" value="<?= $val('db_host', $hasConfig ? (string) DB_HOST : 'localhost') ?>"><?= $msg('db_host') ?></div>
        <div class="col-md-2"><label class="form-label">Port</label>
          <input class="form-control form-control-lg" name="db_port" value="<?= $val('db_port', $hasConfig ? (string) DB_PORT : '3306') ?>" inputmode="numeric"></div>
        <div class="col-md-6"><label class="form-label">MySQL username <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('db_user') ?>" name="db_user" value="<?= $val('db_user', $hasConfig ? (string) DB_USER : '') ?>" autocapitalize="none" required><?= $msg('db_user') ?></div>
        <div class="col-md-6"><label class="form-label">MySQL password</label>
          <div class="input-group input-group-lg has-validation"><input type="password" class="form-control<?= $bad('db_pass') ?>" name="db_pass" id="dbPass" autocomplete="new-password"<?= $hasConfig ? ' placeholder="(unchanged)"' : '' ?>>
            <button type="button" class="btn btn-outline-secondary" onclick="const p=document.getElementById('dbPass');p.type=p.type==='password'?'text':'password'" title="Show password"><i class="bi bi-eye"></i></button><?= $msg('db_pass') ?></div>
          <?php if ($hasConfig): ?>
            <div class="form-text">Leave empty to keep the saved password.</div>
            <div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="db_pass_none" value="1" id="dbPassNone" <?= post('db_pass_none') ? 'checked' : '' ?>>
              <label class="form-check-label" for="dbPassNone">This MySQL login has no password</label></div>
          <?php endif; ?></div>
        <?php if ($setUp && !$adminSignedIn): ?>
          <div class="col-12"><hr class="my-1"><div class="fw-semibold">Admin login of <?= e(company_name()) ?></div></div>
          <div class="col-md-6"><label class="form-label">Admin username</label>
            <input class="form-control" name="admin_user" value="<?= $val('admin_user') ?>" autocapitalize="none"></div>
          <div class="col-md-6"><label class="form-label">Admin password</label>
            <input type="password" class="form-control<?= $bad('admin_pass') ?>" name="admin_pass" autocomplete="current-password"><?= $msg('admin_pass') ?></div>
        <?php endif; ?>
      </div>
      <div class="small text-muted mt-3"><i class="bi bi-shield-lock"></i> Saved only on this server in <code>config/local.php</code> (never in git).</div>
      <div class="d-flex justify-content-between mt-4">
        <?php if ($hasConfig && !$connErr): ?><a class="btn btn-light btn-lg" href="<?= url('install.php') ?>">Cancel</a><?php else: ?><span></span><?php endif; ?>
        <button class="btn btn-primary btn-lg px-4"><?= $hasConfig ? 'Save' : 'Connect &amp; create' ?> <i class="bi bi-arrow-right"></i></button>
      </div>
    </form>

  <?php elseif ($step === 1): ?>
    <h4 class="mb-1">Tell us about your shop</h4>
    <p class="text-muted mb-4">These details print on every bill. You can change them later in Settings.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="1">
      <label class="form-label">What does your shop sell? <span class="text-danger">*</span></label>
      <div class="biz-pick mb-1<?= $bad('business_type') ? ' is-bad' : '' ?>">
        <?php $bt = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('business_type') : ($shopDone ? business_type() : '');
        foreach (BUSINESS_TYPES as $k => [$lbl, $desc, $icon]): ?>
          <input type="radio" class="btn-check" name="business_type" id="biz_<?= $k ?>" value="<?= $k ?>" <?= $bt === $k ? 'checked' : '' ?> required>
          <label class="biz-card biz-<?= $k ?>" for="biz_<?= $k ?>"><i class="bi <?= $icon ?>"></i><strong><?= e($lbl) ?></strong><small><?= e($desc) ?></small></label>
        <?php endforeach; ?>
      </div>
      <?php if (isset($errors['business_type'])): ?><div class="text-danger small"><?= e($errors['business_type']) ?></div><?php endif; ?>
      <div class="form-text mb-3">Grocery: rice, dal, oil, masala, packed foods, soaps — not vegetables. Words, units, GST and colours are set up for the kind of shop.</div>
      <div class="row g-3">
        <div class="col-md-8"><label class="form-label">Shop / company name <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('company_name') ?>" name="company_name" id="cName" value="<?= $val('company_name', $shopDone ? (string) setting('company_name') : '') ?>" placeholder="e.g. Sri Murugan Stores" required><?= $msg('company_name') ?></div>
        <div class="col-md-4"><label class="form-label">Phone <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('company_phone') ?>" name="company_phone" value="<?= $val('company_phone', (string) setting('company_phone')) ?>" inputmode="tel" placeholder="98765 43210" required><?= $msg('company_phone') ?></div>
        <div class="col-12"><label class="form-label">Address</label>
          <textarea class="form-control" name="company_address" rows="2" placeholder="Door no., street, town, PIN"><?= $val('company_address', (string) setting('company_address')) ?></textarea></div>
        <div class="col-md-6"><label class="form-label">State <span class="text-danger">*</span></label>
          <select class="form-select<?= $bad('company_state_code') ?>" name="company_state_code" id="cState">
            <?php $sc = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) post('company_state_code') : (string) setting('company_state_code', '33');
            foreach (GST_STATES as $code => $st): ?><option value="<?= $code ?>" <?= $code == $sc ? 'selected' : '' ?>><?= e($st) ?> (<?= $code ?>)</option><?php endforeach; ?>
          </select><?= $msg('company_state_code') ?></div>
        <div class="col-md-6"><label class="form-label">GSTIN <span class="text-muted small">(leave empty if not GST registered)</span></label>
          <input class="form-control text-uppercase<?= $bad('company_gstin') ?>" name="company_gstin" id="cGstin" maxlength="15" value="<?= $val('company_gstin', (string) setting('company_gstin')) ?>" placeholder="33ABCDE1234F1Z5"><?= $msg('company_gstin') ?>
          <div class="form-text" id="cGstinHint"></div></div>
        <div class="col-md-6"><label class="form-label">Email <span class="text-muted small">(optional)</span></label>
          <input type="email" class="form-control<?= $bad('company_email') ?>" name="company_email" value="<?= $val('company_email', (string) setting('company_email')) ?>"><?= $msg('company_email') ?></div>
        <div class="col-md-6"><label class="form-label">Bill number starts with</label>
          <input class="form-control text-uppercase<?= $bad('invoice_prefix') ?>" name="invoice_prefix" id="cPrefix" maxlength="8" value="<?= $val('invoice_prefix', $shopDone ? (string) setting('invoice_prefix') : '') ?>" placeholder="INV"><?= $msg('invoice_prefix') ?>
          <div class="form-text">Your first bill will be <strong id="cPrefixEx"></strong></div></div>
      </div>
      <div class="d-flex justify-content-end mt-4"><button class="btn btn-primary btn-lg px-4">Next: choose edition <i class="bi bi-arrow-right"></i></button></div>
    </form>

  <?php elseif ($step === 2): $curEd = $_SERVER['REQUEST_METHOD'] === 'POST' ? $edPick : (setting('licence_token', '') !== '' ? edition() : 'demo'); ?>
    <h4 class="mb-1">Choose your edition</h4>
    <p class="text-muted mb-4">Start with the free <strong>Demo</strong>, or enter the licence key you got from your software provider for
      <strong>Professional</strong> or <strong>Enterprise</strong>. You can upgrade any time later.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="2">
      <?= edition_cards_html($curEd, $edKey, $errors['licence_key'] ?? null) ?>
      <div class="d-flex justify-content-between mt-4">
        <a class="btn btn-light btn-lg" href="<?= url('install.php?step=1') ?>"><i class="bi bi-arrow-left"></i> Shop details</a>
        <button class="btn btn-primary btn-lg px-4" data-ed-submit data-demo="Start the demo <i class='bi bi-arrow-right'></i>" data-key="Activate &amp; continue <i class='bi bi-key'></i>">Continue <i class="bi bi-arrow-right"></i></button>
      </div>
    </form>

  <?php elseif ($step === 3): ?>
    <h4 class="mb-1">Create your login</h4>
    <p class="text-muted mb-4">You'll be the owner (admin) of <strong><?= e(company_name()) ?></strong>. Staff logins can be added later in Settings → Users.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="3">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Your name <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('name') ?>" name="name" value="<?= $val('name') ?>" placeholder="e.g. Ravi Kumar" required autofocus><?= $msg('name') ?></div>
        <div class="col-md-6"><label class="form-label">Username <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('username') ?>" name="username" value="<?= $val('username') ?>" placeholder="e.g. ravi" autocapitalize="none" required><?= $msg('username') ?>
          <div class="form-text">You type this to sign in.</div></div>
        <div class="col-md-6"><label class="form-label">Password <span class="text-danger">*</span></label>
          <div class="input-group input-group-lg has-validation"><input type="password" class="form-control<?= $bad('password') ?>" name="password" id="pw" autocomplete="new-password" required>
            <button type="button" class="btn btn-outline-secondary" id="pwShow" title="Show password"><i class="bi bi-eye"></i></button><?= $msg('password') ?></div>
          <div class="pw-meter mt-2"><span id="pwBar"></span></div><div class="form-text" id="pwHint">At least 6 characters.</div></div>
        <div class="col-md-6"><label class="form-label">Type the password again <span class="text-danger">*</span></label>
          <input type="password" class="form-control form-control-lg<?= $bad('password2') ?>" name="password2" id="pw2" autocomplete="new-password" required><?= $msg('password2') ?>
          <div class="form-text" id="pw2Hint"></div></div>
      </div>
      <div class="d-flex justify-content-between mt-4">
        <a class="btn btn-light btn-lg" href="<?= url('install.php?step=2') ?>"><i class="bi bi-arrow-left"></i> Edition</a>
        <button class="btn btn-primary btn-lg px-4">Create login <i class="bi bi-check-lg"></i></button>
      </div>
    </form>

  <?php else: $u = (string) get('done'); ?>
    <div class="text-center py-3">
      <div class="setup-done-ico"><i class="bi bi-check-lg"></i></div>
      <h4 class="mt-3 mb-1"><?= $u !== '' ? 'All set!' : 'Already set up' ?></h4>
      <div class="mb-3"><a class="badge rounded-pill text-bg-light border text-decoration-none px-3 py-2" href="<?= url('activate.php') ?>"><i class="bi <?= EDITIONS[edition()][2] ?>"></i> <?= e(edition_label()) ?> edition<?= is_demo() ? ' · ' . DEMO_MINUTES . ' minutes, data cleared every night' : '' ?></a></div>
      <?php if ($u !== ''): ?>
        <p class="text-muted mb-4">Sign in and you go straight to <strong>Quick Bill</strong>. No products yet? Just type a product name while billing — we ask its price and stock and save it for next time.</p>
      <?php else: $bills = (int) scalar("SELECT COUNT(*) FROM invoices"); ?>
        <p class="text-muted mb-2">The database <strong><?= e(DB_NAME) ?></strong> already has the shop <strong><?= e(company_name()) ?></strong>
          (<?= $users ?> login<?= $users === 1 ? '' : 's' ?>, <?= $bills ?> bill<?= $bills === 1 ? '' : 's' ?>). Company details can be changed in Settings.</p>
        <p class="small text-muted mb-4">New install but this is not your shop? It is connected to the wrong database —
          <a href="<?= url('install.php?db=edit') ?>">use a different database</a>.</p>
      <?php endif; ?>
      <a class="btn btn-primary btn-lg px-5" href="<?= url('admin/login.php' . ($u !== '' ? '?u=' . urlencode($u) : '')) ?>">Sign in <i class="bi bi-box-arrow-in-right"></i></a>
      <?php if ($dbNote): ?><div class="alert alert-warning small mt-4 mb-0"><?= e($dbNote) ?></div><?php endif; ?>
    </div>
  <?php endif; ?>
  </div></div>
  <?= vendor_credit_line() ?>
</main>
<script>
(() => {
  const $ = id => document.getElementById(id);
  // step 1: suggest the bill prefix from the shop name, check the GSTIN against the state
  const name = $('cName'), pre = $('cPrefix'), ex = $('cPrefixEx'), st = $('cState'), g = $('cGstin');
  if (name) {
    const fy = (() => { const d = new Date(), y = d.getMonth() >= 3 ? d.getFullYear() : d.getFullYear() - 1; return y + '-' + String((y + 1) % 100).padStart(2, '0'); })();
    const ini = s => { const w = s.toUpperCase().split(/[^A-Z0-9]+/).filter(Boolean); return (w.length > 1 ? w.map(x => x[0]).join('') : (w[0] || '')).slice(0, 4); };
    let touched = pre.value !== '';
    pre.addEventListener('input', () => { touched = true; show(); });
    const show = () => { if (!touched) pre.value = ini(name.value); ex.textContent = (pre.value.toUpperCase().replace(/[^A-Z0-9]/g, '') || 'INV') + fy + '/1'; };
    name.addEventListener('input', show); show();
    const chk = () => {
      const v = g.value.toUpperCase().replace(/\s/g, ''), h = $('cGstinHint');
      if (v.length >= 2 && /^\d{2}/.test(v) && st.querySelector(`option[value="${v.slice(0, 2)}"]`) && v.slice(0, 2) !== st.value) st.value = v.slice(0, 2);   // GSTIN starts with the state code
      h.className = 'form-text';
      if (!v) h.textContent = 'Without GSTIN you make cash bills; add it any time in Settings.';
      else if (v.length < 15) h.textContent = (15 - v.length) + ' more character' + (v.length === 14 ? '' : 's');
      else if (/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/.test(v)) { h.textContent = '✓ Looks right'; h.className = 'form-text text-success'; }
      else { h.textContent = 'This does not look like a GSTIN'; h.className = 'form-text text-danger'; }
    };
    g.addEventListener('input', chk); chk();
  }
  // step 2: password strength + match
  const pw = $('pw'), pw2 = $('pw2');
  if (pw) {
    $('pwShow').onclick = () => { const t = pw.type === 'password' ? 'text' : 'password'; pw.type = pw2.type = t; $('pwShow').innerHTML = `<i class="bi bi-eye${t === 'text' ? '-slash' : ''}"></i>`; };
    const meter = () => {
      const v = pw.value; let s = 0;
      if (v.length >= 6) s++; if (v.length >= 10) s++; if (/[0-9]/.test(v) && /[a-z]/i.test(v)) s++; if (/[^a-z0-9]/i.test(v)) s++;
      const lv = [['', 0], ['Weak', 25], ['OK', 50], ['Good', 75], ['Strong', 100]][v ? Math.max(1, s) : 0];
      $('pwBar').style.width = lv[1] + '%'; $('pwBar').dataset.s = s;
      $('pwHint').textContent = v.length < 6 ? 'At least 6 characters.' : lv[0] + ' password';
      $('pw2Hint').textContent = !pw2.value ? '' : pw2.value === v ? '✓ Same' : 'Not the same yet';
      $('pw2Hint').className = 'form-text ' + (!pw2.value ? '' : pw2.value === v ? 'text-success' : 'text-danger');
    };
    pw.addEventListener('input', meter); pw2.addEventListener('input', meter);
  }
})();
</script>
</body>
</html>
