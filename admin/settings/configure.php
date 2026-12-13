<?php
/** Settings → Configure: the JSON endpoint (includes/site_config.php). Owner login on the licence server only, POST only. */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();
if (!licence_manager_allowed() || $_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(404); exit; }
check_csrf();
require_once APP_ROOT . '/includes/site_config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$act = (string) post('a'); $id = (string) post('site');
$in = json_decode((string) post('data'), true) ?: [];
try {
    if (!in_array($act, ['list', 'load', 'unlock', 'lock'], true) && !cfg_unlocked()) { echo json_encode(['ok' => false, 'locked' => true, 'error' => 'Type your password first.']); exit; }
    $r = match ($act) {
        'list' => ['servers' => cfg_server_list()],
        'load' => cfg_load($id),
        'unlock' => (function () { cfg_unlock((string) post('password')); return ['seconds' => CFG_UNLOCK_SECONDS]; })(),
        'lock' => (function () { unset($_SESSION['cfg_unlock']); return []; })(),
        'save' => ['changed' => cfg_save($id, (array) ($in['set'] ?? []), (array) ($in['del'] ?? []))],
        'reveal' => ['value' => cfg_reveal($id, (string) post('key'))],
        'testmail' => cfg_testmail($id, trim((string) post('to'))),
        'access' => (function () use ($id, $in) { cfg_access_save(!empty($in['all']) ? array_keys(cfg_sites()) : [$id], (string) post('kind'), empty($in['remove']) ? (array) ($in['v'] ?? []) : null); return []; })(),
        'add' => ['id' => cfg_server_add((string) post('label')), 'servers' => cfg_server_list()],
        'remove' => (function () use ($id) { cfg_server_remove($id); return ['servers' => cfg_server_list()]; })(),
        default => throw new InvalidArgumentException('Unknown request.'),
    };
    echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException | RuntimeException $e) {
    echo json_encode(['ok' => false, 'error' => $e instanceof PDOException ? 'The database did not answer.' : $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {   // no details: a message could carry part of a config file
    error_log('configure: ' . get_class($e) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    echo json_encode(['ok' => false, 'error' => $e instanceof ParseError ? 'The config file of this site has a mistake in it — correct it on the server first.' : 'This did not work. Nothing was changed.']);
}

function cfg_server_list(): array
{
    $l = array_map(fn($s) => $s['label'], cfg_sites());
    foreach (cfg_servers() as $k => $s) if (isset($s['label'])) $l[$k] = $s['label'];
    return array_map(fn($k, $v) => ['id' => (string) $k, 'label' => $v, 'own' => str_starts_with((string) $k, 'x-')], array_keys($l), $l);
}

function cfg_load(string $id): array
{
    $site = cfg_sites()[$id] ?? null; $saved = cfg_servers()[$id] ?? null;
    if (!$site && !$saved) throw new InvalidArgumentException('Choose a server.');
    $acc = [];
    foreach (CFG_ACCESS as $k => $port) {
        $a = $saved[$k] ?? null;
        $acc[$k] = $a ? ['host' => $a['host'], 'port' => $a['port'], 'user' => $a['user'], 'folder' => $a['folder'], 'has_pass' => $a['pass'] !== ''] : null;
    }
    return ['site' => (bool) $site, 'keys' => $site ? (object) cfg_view($site['file']) : null, 'access' => $acc, 'folder' => $site['dir'] ?? '',
            'unlocked' => cfg_unlocked() ? CFG_UNLOCK_SECONDS - (time() - $_SESSION['cfg_unlock'][1]) : 0, 'changes' => cfg_changes()];
}

/** One secret, after the password: a config key, or the ssh: / ftp: password. */
function cfg_reveal(string $id, string $key): string
{
    if (in_array($key, ['ssh:', 'ftp:'], true)) $v = cfg_servers()[$id][rtrim($key, ':')]['pass'] ?? null;
    else {
        $file = cfg_sites()[$id]['file'] ?? throw new InvalidArgumentException('Choose a website.');
        $v = cfg_type($key) === 'lock' ? null : (cfg_parse((string) file_get_contents($file))[$key][0]['value'] ?? null);
    }
    if ($v === null) throw new InvalidArgumentException('This cannot be shown here.');
    cfg_log($id, "$key shown");
    return (string) $v;
}

/** A test email with the chosen site's own mail lines. */
function cfg_testmail(string $id, string $to): array
{
    $site = cfg_sites()[$id] ?? throw new InvalidArgumentException('Choose a website.');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Type the email address that gets the test.');
    require_once APP_ROOT . '/includes/mailer.php';
    $c = array_map(fn($h) => $h[0]['value'], cfg_parse((string) file_get_contents($site['file'])));
    $c = array_filter($c, fn($k) => str_starts_with($k, 'MAIL_'), ARRAY_FILTER_USE_KEY);
    $smtp = ($c['MAIL_SMTP_HOST'] ?? '') !== '';
    $c += ['MAIL_FROM' => 'no-reply@' . $site['label'], 'MAIL_FROM_NAME' => 'Billora', 'MAIL_SMTP_HOST' => ''];
    cfg_log($id, 'test email');
    $err = '';
    require_once APP_ROOT . '/includes/companies.php';   // the design of every email
    $t = "This is a test email from {$site['label']}."; $t2 = 'If you can read it in the Inbox (not in Spam), the email settings are right.';
    $why = 'You get this email because the owner sent a test to this address.';
    $ok = send_mail($to, 'Test email from ' . $site['label'], "$t\n\n$t2\n\n" . mail_foot_text($why),
        mail_page('Email works', $t, mail_p($t) . mail_p($t2) . mail_facts(['Website' => $site['label'], 'Sender' => $c['MAIL_FROM'], 'Mail server' => $smtp ? $c['MAIL_SMTP_HOST'] : 'None set — can land in Spam']), $why), $c, $err);
    if (!$ok) throw new RuntimeException('The test email was not sent. ' . ($err !== '' ? mb_substr($err, 0, 200) : 'The server refused it.'));
    return ['smtp' => $smtp];
}
