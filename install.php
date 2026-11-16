<?php
/**
 * First-time setup wizard.
 *   0. Database   — only while config/local.php does not exist: MySQL host / database name / login. Checks the
 *                   login, creates the (empty) database when missing and writes config/local.php (or shows its text
 *                   to paste when the web server may not write it). The tables are then created automatically.
 *   1. Your shop   — company name, phone, address, state, GSTIN, invoice prefix (saved to settings)
 *   2. Your login  — the owner's (admin) account
 *   3. Done        — go to Sign In (username filled in); after signing in the app opens Quick Bill.
 * Every load also creates / verifies the tables. Once a user exists the wizard is closed: it only says
 * "already set up" and changes nothing (company details are then edited under Settings).
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$err = null; $errors = []; $dbNote = null; $pasteConfig = null;
$localFile = __DIR__ . '/config/local.php';

// ---- what the server needs
$reqs = [
    ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1', '>='), 'This server has PHP ' . PHP_VERSION . '.'],
    ['PHP MySQL driver (pdo_mysql)', extension_loaded('pdo_mysql'), 'Install it, e.g. sudo apt install php-mysql'],
    ['PHP mbstring', extension_loaded('mbstring'), 'sudo apt install php-mbstring'],
    ['PHP GD (images)', extension_loaded('gd'), 'sudo apt install php-gd'],
    ['Libraries (vendor folder)', is_file(__DIR__ . '/vendor/autoload.php'), 'Run: composer install --no-dev'],
];
$reqFail = array_filter($reqs, fn($r) => !$r[1]);
if (!$reqFail) require_once __DIR__ . '/includes/invoice_pdf.php';   // GST_STATES

// ---- step 0: database login (only for a brand-new install: no config/local.php and no DB_USER in the environment)
$dbStep = !is_file($localFile) && getenv('DB_USER') === false;
if ($dbStep && !$reqFail && $_SERVER['REQUEST_METHOD'] === 'POST' && post('step') === '0') {
    check_csrf();
    $c = ['host' => trim((string) post('db_host')) ?: 'localhost', 'port' => (int) post('db_port') ?: 3306,
          'name' => trim((string) post('db_name')), 'user' => trim((string) post('db_user')), 'pass' => (string) post('db_pass')];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $c['name'])) $errors['db_name'] = 'Use letters, numbers and _ only, e.g. vendhan.';
    if ($c['user'] === '') $errors['db_user'] = 'Enter the MySQL username.';
    if (!preg_match('/^[A-Za-z0-9.\-_:\[\]]{1,255}$/', $c['host'])) $errors['db_host'] = 'Enter a host name, e.g. localhost.';
    if (!$errors) {
        try {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['pass'],
                           [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            $exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = " . $pdo->quote($c['name']))->fetchColumn();
            if (!$exists) {
                $pdo->exec("CREATE DATABASE `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } else {
                // an existing database must be empty or already ours — never mix our tables into another app's database
                $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($c['name']))->fetchColumn();
                $ours = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $pdo->quote($c['name']) . " AND table_name IN ('invoices','items','settings')")->fetchColumn();
                if ($tables > 0 && $ours < 3) $errors['db_name'] = "Database \"{$c['name']}\" already has other tables. Use a new name (it will be created) or an empty database.";
                else $pdo->exec("USE `{$c['name']}`");   // checks this login may use it
            }
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            if ($code === 1045) $errors['db_pass'] = 'MySQL refused this username / password.';
            elseif ($code === 1044 || $code === 1142) $errors['db_name'] = "This MySQL user may not create or use \"{$c['name']}\". Create the database in your hosting panel (and give this user access), then try again.";
            elseif (in_array($code, [2002, 2005, 2006], true) || str_contains($e->getMessage(), 'getaddrinfo')) $errors['db_host'] = "No MySQL server answers at {$c['host']}:{$c['port']}.";
            else $errors['db_host'] = 'MySQL error: ' . $e->getMessage();
        }
    }
    if (!$errors) {
        $sample = (string) @file_get_contents(__DIR__ . '/config/local.sample.php');
        $set = ['DB_HOST' => $c['host'], 'DB_PORT' => $c['port'], 'DB_NAME' => $c['name'], 'DB_USER' => $c['user'], 'DB_PASS' => $c['pass']];
        foreach ($set as $k => $v) {
            $line = "defined('$k') || define('$k', " . var_export($v, true) . ");" . ($k === 'DB_NAME' ? "   // keep \"defined() ||\": the tests use their own database" : '');
            $sample = preg_replace("/^defined\('$k'\).*$/m", str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $sample, 1, $n);
            if (!$n) $sample .= "\n$line";
        }
        $sample = preg_replace('/^\/\/ Copy to config\/local\.php and fill in\./m', '// Written by the setup wizard on ' . date('d-M-Y h:i A') . '.', $sample, 1);
        if (@file_put_contents($localFile, $sample, LOCK_EX) !== false) {
            @chmod($localFile, 0640);
            redirect('install.php');   // next load uses the new login and creates the tables
        }
        $pasteConfig = $sample;   // web server may not write config/: show the file to save by hand
    }
}

if ($reqFail || $dbStep) {
    $step = 0;
} else try {
    $fresh = !scalar("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'invoices'");
    db()->exec(file_get_contents(__DIR__ . '/config/schema.sql'));
    require_once __DIR__ . '/includes/migrate.php';
    if ($fresh) migrations_baseline();   // schema.sql already contains every migration
    elseif ($pending = migrations_pending()) $dbNote = count($pending) . ' database update(s) pending — run: php tools/migrate.php';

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
    foreach (['Rent', 'Salary', 'Electricity', 'Transport', 'Tea / Food', 'Stationery', 'Repairs', 'Misc'] as $c) {
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$c]);
    }
} catch (Throwable $ex) {
    $err = $ex->getMessage();
}

if (!isset($step)) {
    $hasUser = !$err && (int) scalar("SELECT COUNT(*) FROM users") > 0;
    $shopDone = !$err && setting('setup_shop_done') === '1';
    $step = $hasUser ? 3 : ($shopDone && get('step') !== '1' ? 2 : 1);
}

if ($step > 0 && !$err && !$hasUser && $_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (post('step') === '1') {
        $f = [];
        foreach (['company_name', 'company_phone', 'company_address', 'company_state_code', 'company_gstin', 'company_email', 'invoice_prefix'] as $k) $f[$k] = trim((string) post($k));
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
            save_setting('setup_shop_done', '1');
            save_setting('pdf_settings_ts', (string) time());
            redirect('install.php?step=2');
        }
        $step = 1;
    } elseif (post('step') === '2' && $shopDone) {
        $name = trim((string) post('name')); $un = trim((string) post('username'));
        $pw = (string) post('password'); $pw2 = (string) post('password2');
        if ($name === '') $errors['name'] = 'Enter your name.';
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $un)) $errors['username'] = '3–30 letters or numbers, no spaces.';
        if (strlen($pw) < 6) $errors['password'] = 'Use at least 6 characters.';
        elseif ($pw !== $pw2) $errors['password2'] = 'The two passwords are not the same.';
        if (!$errors) {
            insert('users', ['name' => $name, 'username' => $un, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'role' => 'admin']);
            redirect('install.php?done=' . urlencode($un));
        }
        $step = 2;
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
$steps = [0 => ['Database', 'bi-database'], 1 => ['Your shop', 'bi-shop'], 2 => ['Your login', 'bi-person-lock'], 3 => ['Start billing', 'bi-receipt']];
?>
<!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup · Billing</title>
<link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $HU ?>css/dark.min.css?v=4.0.0">
<link href="<?= url('assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/theme.css') ?>" rel="stylesheet">
<script src="<?= url('assets/js/theme.js') ?>"></script>
</head>
<body class="setup-body">
<main class="setup-wrap">
  <div class="setup-brand"><span class="setup-logo"><i class="bi bi-gear-wide-connected"></i></span>
    <div><div class="fw-bold fs-5">Welcome! Let's set up your billing</div><div class="text-muted small">A few short steps — about two minutes.</div></div></div>

  <ol class="setup-steps">
    <?php foreach ($steps as $n => [$label, $icon]): ?>
      <li class="<?= $n < $step ? 'done' : ($n === $step ? 'now' : '') ?>"><span class="dot"><i class="bi <?= $n < $step ? 'bi-check-lg' : $icon ?>"></i></span><span class="lbl"><small>Step <?= $n + 1 ?></small><?= $label ?></span></li>
    <?php endforeach; ?>
  </ol>

  <div class="card setup-card"><div class="card-body p-4">
  <?php if ($err): ?>
    <h5 class="text-danger"><i class="bi bi-database-x"></i> Cannot reach the database</h5>
    <p class="mb-2">Check the database login in <code>config/local.php</code>, then reload this page.
      (On a brand-new install you can delete that file and reload — the wizard then asks for the database login again.)</p>
    <pre class="small bg-light p-2 rounded mb-0"><?= e($err) ?></pre>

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
      Save the text below as <code><?= e($localFile) ?></code>, then press <strong>Continue</strong>. The tables are created automatically.</p>
    <textarea class="form-control font-monospace small" rows="12" readonly onclick="this.select()"><?= e($pasteConfig) ?></textarea>
    <div class="small text-muted mt-2">It holds the database password: keep it private (e.g. <code>chmod 640</code>). It is never added to git.</div>
    <div class="d-flex justify-content-end mt-3"><a class="btn btn-primary btn-lg px-4" href="<?= url('install.php') ?>">Continue <i class="bi bi-arrow-right"></i></a></div>

  <?php elseif ($step === 0): ?>
    <h4 class="mb-1">Connect your database</h4>
    <p class="text-muted mb-4">Enter the MySQL login from your server or hosting panel. If the database does not exist yet it is created for you,
      with all its tables — empty and ready.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="0">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label">Database name <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('db_name') ?>" name="db_name" value="<?= $val('db_name', 'vendhan') ?>" required autofocus><?= $msg('db_name') ?>
          <div class="form-text">New name = a new, empty database is made.</div></div>
        <div class="col-md-4"><label class="form-label">Server (host)</label>
          <input class="form-control form-control-lg<?= $bad('db_host') ?>" name="db_host" value="<?= $val('db_host', 'localhost') ?>"><?= $msg('db_host') ?></div>
        <div class="col-md-2"><label class="form-label">Port</label>
          <input class="form-control form-control-lg" name="db_port" value="<?= $val('db_port', '3306') ?>" inputmode="numeric"></div>
        <div class="col-md-6"><label class="form-label">MySQL username <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('db_user') ?>" name="db_user" value="<?= $val('db_user') ?>" autocapitalize="none" required><?= $msg('db_user') ?></div>
        <div class="col-md-6"><label class="form-label">MySQL password</label>
          <div class="input-group input-group-lg has-validation"><input type="password" class="form-control<?= $bad('db_pass') ?>" name="db_pass" id="dbPass" autocomplete="new-password">
            <button type="button" class="btn btn-outline-secondary" onclick="const p=document.getElementById('dbPass');p.type=p.type==='password'?'text':'password'" title="Show password"><i class="bi bi-eye"></i></button><?= $msg('db_pass') ?></div></div>
      </div>
      <div class="small text-muted mt-3"><i class="bi bi-shield-lock"></i> Saved only on this server in <code>config/local.php</code> (never in git). This step appears only once, on a new install.</div>
      <div class="d-flex justify-content-end mt-4"><button class="btn btn-primary btn-lg px-4">Connect &amp; create <i class="bi bi-arrow-right"></i></button></div>
    </form>

  <?php elseif ($step === 1): ?>
    <h4 class="mb-1">Tell us about your shop</h4>
    <p class="text-muted mb-4">These details print on every bill. You can change them later in Settings.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="1">
      <div class="row g-3">
        <div class="col-md-8"><label class="form-label">Shop / company name <span class="text-danger">*</span></label>
          <input class="form-control form-control-lg<?= $bad('company_name') ?>" name="company_name" id="cName" value="<?= $val('company_name', $shopDone ? (string) setting('company_name') : '') ?>" placeholder="e.g. Sri Murugan Auto Spares" required autofocus><?= $msg('company_name') ?></div>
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
      <div class="d-flex justify-content-end mt-4"><button class="btn btn-primary btn-lg px-4">Next: your login <i class="bi bi-arrow-right"></i></button></div>
    </form>

  <?php elseif ($step === 2): ?>
    <h4 class="mb-1">Create your login</h4>
    <p class="text-muted mb-4">You'll be the owner (admin) of <strong><?= e(company_name()) ?></strong>. Staff logins can be added later in Settings → Users.</p>
    <form method="post" novalidate autocomplete="off">
      <?= csrf_field() ?><input type="hidden" name="step" value="2">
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
        <a class="btn btn-light btn-lg" href="<?= url('install.php?step=1') ?>"><i class="bi bi-arrow-left"></i> Shop details</a>
        <button class="btn btn-primary btn-lg px-4">Create login <i class="bi bi-check-lg"></i></button>
      </div>
    </form>

  <?php else: $u = (string) get('done'); ?>
    <div class="text-center py-3">
      <div class="setup-done-ico"><i class="bi bi-check-lg"></i></div>
      <h4 class="mt-3 mb-1"><?= $u !== '' ? 'All set!' : 'Already set up' ?></h4>
      <p class="text-muted mb-4"><?= $u !== '' ? 'Sign in and you go straight to <strong>Quick Bill</strong>. No products yet? Just type a product name while billing — we ask its price and stock and save it for next time.'
          : 'This billing software is already set up. Company details can be changed in Settings.' ?></p>
      <a class="btn btn-primary btn-lg px-5" href="<?= url('login.php' . ($u !== '' ? '?u=' . urlencode($u) : '')) ?>">Sign in <i class="bi bi-box-arrow-in-right"></i></a>
      <?php if ($dbNote): ?><div class="alert alert-warning small mt-4 mb-0"><?= e($dbNote) ?></div><?php endif; ?>
    </div>
  <?php endif; ?>
  </div></div>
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
