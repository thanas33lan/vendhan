<?php
/**
 * Customers — licence manager only (licence server + LICENCE_ADMIN_USER), read-only overview in two tabs:
 *   Licence shops: every shop that wrote to us from its copy (support_threads = asking for a key / help) and every
 *                  licence key that a company activated (licence_keys, status used / cancelled after use).
 *   Billora:       companies registered on the multi-company copy (billora.codewemedia.com) with trial / licence state
 *                  and activity, plus sign-ups still waiting for their email code. Read from that copy's database:
 *                  BILLORA_DB_NAME, BILLORA_DB_USER, BILLORA_DB_PASS (BILLORA_DB_HOST, BILLORA_URL) in config/local.php.
 */
$PAGE_TITLE = 'Customers';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Customers</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

$tab = get('tab') === 'billora' ? 'billora' : 'shops';
$when = fn(?string $t) => $t ? date('d-M-Y H:i', strtotime($t)) : '—';
$ago = function (?string $t): string {
    if (!$t) return '—';
    $m = (int) floor((time() - strtotime($t)) / 60);
    return $m < 2 ? '<span class="text-success">online now</span>' : ($m < 60 ? "$m min ago" : ($m < 1440 ? floor($m / 60) . ' h ago' : floor($m / 1440) . ' days ago'));
};
$edBadge = function (?string $ed): string {
    $ed = (string) $ed;
    if (!isset(EDITIONS[$ed])) return '<span class="badge bg-soft-secondary text-secondary">' . e($ed !== '' ? ucfirst($ed) : 'Demo') . '</span>';
    return '<span class="badge ' . ($ed === 'premium' ? 'bg-soft-warning text-warning' : ($ed === 'enterprise' ? 'bg-soft-primary text-primary' : 'bg-soft-info text-info')) . '"><i class="bi ' . EDITIONS[$ed][2] . '"></i> ' . e(edition_label($ed)) . '</span>';
};
$host = fn(?string $u) => $u ? '<a href="' . e($u) . '" target="_blank" rel="noopener">' . e(preg_replace('#^https?://|/$#', '', $u)) . '</a>' : '—';
$tel = fn(?string $p) => $p ? '<a href="tel:' . e(preg_replace('/[^\d+]/', '', $p)) . '">' . e($p) . '</a>' : '—';

// ------------------------------------------------------------------ tab 1: licence shops (this database)
$threads = $keys = [];
if ($tab === 'shops') {
    $supReady = support_ready();
    if ($supReady) {
        $threads = all("SELECT t.*, k.id kid, k.licence_key, k.edition ked, k.status kst,
              (SELECT COUNT(*) FROM licence_messages m WHERE m.thread_id = t.id AND m.sender = 'customer') n_in,
              (SELECT COUNT(*) FROM licence_messages m WHERE m.thread_id = t.id AND m.sender = 'admin') n_out,
              (SELECT COUNT(*) FROM licence_messages m WHERE m.thread_id = t.id AND m.sender = 'customer' AND m.read_at IS NULL) unread,
              (SELECT body FROM licence_messages m WHERE m.thread_id = t.id AND m.sender = 'customer' ORDER BY m.id DESC LIMIT 1) last_body,
              (SELECT MAX(created_at) FROM licence_messages m WHERE m.thread_id = t.id) last_at
            FROM support_threads t LEFT JOIN licence_keys k ON k.id = t.key_id
            ORDER BY (last_at IS NULL), last_at DESC, t.id DESC");
    }
    try { $keys = all("SELECT * FROM licence_keys WHERE used_at IS NOT NULL ORDER BY used_at DESC"); } catch (PDOException $e) { $keys = []; }
}

// ------------------------------------------------------------------ tab 2: billora companies (its own database)
$bErr = ''; $companies = $pending = [];
$bUrl = rtrim(defined('BILLORA_URL') ? BILLORA_URL : 'https://billora.codewemedia.com/', '/') . '/';
if ($tab === 'billora') {
    if (!defined('BILLORA_DB_NAME') || BILLORA_DB_NAME === '') {
        $bErr = 'Add BILLORA_DB_NAME, BILLORA_DB_USER and BILLORA_DB_PASS (the billora copy\'s database) to config/local.php of this site.';
    } else {
        try {
            $bdb = new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', defined('BILLORA_DB_HOST') ? BILLORA_DB_HOST : 'localhost', BILLORA_DB_NAME),
                           defined('BILLORA_DB_USER') ? BILLORA_DB_USER : '', defined('BILLORA_DB_PASS') ? BILLORA_DB_PASS : '',
                           [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $has = fn(string $t) => (bool) $bdb->query("SHOW TABLES LIKE " . $bdb->quote($t))->fetchColumn();
            if ($has('companies')) {
                $trialDays = max(1, (int) (defined('BILLORA_TRIAL_DAYS') ? BILLORA_TRIAL_DAYS : 14));
                foreach ($bdb->query("SELECT * FROM companies ORDER BY id DESC")->fetchAll() as $c) {
                    if (!preg_match('/^[a-z0-9]{3,20}$/', $c['code'])) continue;
                    $p = 'c_' . $c['code'] . '_';
                    $s = [];
                    try {
                        $st = $bdb->query("SELECT k, v FROM `{$p}settings` WHERE k IN ('demo_started_at','licence_token','licence_edition','licence_activated_at','licence_revoked')");
                        foreach ($st->fetchAll() as $r) $s[$r['k']] = (string) $r['v'];
                        $c['bills'] = (int) $bdb->query("SELECT COUNT(*) FROM `{$p}invoices`")->fetchColumn();
                        $c['last_bill'] = $bdb->query("SELECT MAX(created_at) FROM `{$p}invoices`")->fetchColumn() ?: null;
                        $c['items'] = (int) $bdb->query("SELECT COUNT(*) FROM `{$p}items`")->fetchColumn();
                        $c['users'] = (int) $bdb->query("SELECT COUNT(*) FROM `{$p}users` WHERE active = 1")->fetchColumn();
                        try { $c['last_app'] = $bdb->query("SELECT MAX(last_used_at) FROM `{$p}mobile_tokens`")->fetchColumn() ?: null; } catch (PDOException $e) { $c['last_app'] = null; }
                    } catch (PDOException $e) { $c['broken'] = true; }
                    if (($s['licence_token'] ?? '') !== '' && ($s['licence_revoked'] ?? '') === '') {
                        $c['state'] = 'licensed'; $c['edition'] = $s['licence_edition'] ?? ''; $c['since'] = $s['licence_activated_at'] ?? '';
                    } else {
                        $start = strtotime($s['demo_started_at'] ?? '') ?: strtotime($c['created_at']);
                        $c['left'] = max(0, $trialDays - (int) floor((time() - $start) / 86400));
                        $c['state'] = ($s['licence_revoked'] ?? '') !== '' ? 'cancelled' : ($c['left'] > 0 ? 'trial' : 'expired');
                    }
                    $companies[] = $c;
                }
            }
            if ($has('company_signups')) {
                $pending = $bdb->query("SELECT email, code, data, sent_at, expires_at, tries, ip FROM company_signups WHERE done_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll();
            }
        } catch (Throwable $e) {
            $bErr = 'Could not read the billora database: ' . $e->getMessage();
        }
    }
}
$count = fn(array $rows, string $state) => count(array_filter($rows, fn($c) => ($c['state'] ?? '') === $state));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0">Customers</h4><div class="small text-muted">Who asked for a licence, who activated one, and who registered on Billora</div></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= url('admin/licence/index.php') ?>"><i class="bi bi-key"></i> Licence Keys</a>
    <a class="btn btn-outline-primary" href="<?= url('admin/licence/messages.php') ?>"><i class="bi bi-chat-dots"></i> Support Inbox</a></div>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'shops' ? 'active' : '' ?>" href="<?= url('admin/licence/customers.php') ?>"><i class="bi bi-shop"></i> Licence shops</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'billora' ? 'active' : '' ?>" href="<?= url('admin/licence/customers.php?tab=billora') ?>"><i class="bi bi-buildings"></i> Billora companies</a></li>
</ul>

<?php if ($tab === 'shops'): ?>

<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-chat-square-text"></i> Asked for a licence / wrote to us</strong><span class="badge bg-soft-primary text-primary"><?= count($threads) ?></span></div>
<?php if (!$threads): ?>
  <div class="card-body text-muted">No shop has written to us yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Shop</th><th>Contact</th><th>Site</th><th>Edition</th><th>Key</th><th class="text-center">Messages</th><th>Last message</th><th>First contact</th><th>Last seen</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($threads as $t): ?>
    <tr>
      <td><strong><?= e($t['company'] ?: '—') ?></strong></td>
      <td><?= e(preg_replace('/^.*·\s*/', '', (string) $t['contact']) ?: '—') ?><br><small><?= $tel($t['phone']) ?></small></td>
      <td><?= $host($t['app_url']) ?></td>
      <td><?= $edBadge($t['ked'] ?: $t['edition']) ?></td>
      <td><?php if ($t['kid']): ?><code class="small"><?= e(substr((string) $t['licence_key'], 0, 10)) ?>…</code><br>
            <?= ['new' => '<span class="badge bg-soft-success text-success">Given</span>', 'used' => '<span class="badge bg-soft-secondary text-secondary">Activated</span>', 'revoked' => '<span class="badge bg-soft-danger text-danger">Cancelled</span>'][$t['kst']] ?? '' ?>
          <?php else: ?><span class="badge bg-soft-warning text-warning">No key yet</span><?php endif; ?></td>
      <td class="text-center text-nowrap"><?= (int) $t['n_in'] ?> in · <?= (int) $t['n_out'] ?> out<?php if ($t['unread']): ?><br><span class="badge bg-danger"><?= (int) $t['unread'] ?> unread</span><?php endif; ?></td>
      <td style="max-width:240px"><span class="small text-muted d-inline-block text-truncate" style="max-width:240px"><?= e(mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string) $t['last_body'])), 0, 80, '…')) ?: '—' ?></span><br><small><?= $when($t['last_at']) ?></small></td>
      <td class="small text-nowrap"><?= $when($t['created_at']) ?></td>
      <td class="small text-nowrap"><?= $ago($t['last_seen_at']) ?></td>
      <td><a class="btn btn-sm btn-outline-primary" title="Open the chat" href="<?= url('admin/licence/messages.php?thread=' . $t['id']) ?>"><i class="bi bi-chat-dots"></i></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-patch-check"></i> Registered with a licence key</strong><span class="badge bg-soft-primary text-primary"><?= count($keys) ?></span></div>
<?php if (!$keys): ?>
  <div class="card-body text-muted">No key has been activated yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Company</th><th>GSTIN</th><th>Phone</th><th>Site</th><th>Edition</th><th>Key</th><th>Made for</th><th>Made</th><th>Activated</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($keys as $k): ?>
    <tr>
      <td><strong><?= e($k['used_company'] ?: '—') ?></strong></td>
      <td class="small"><?= e($k['used_gstin'] ?: '—') ?></td>
      <td class="small"><?= $tel($k['used_phone']) ?></td>
      <td class="small"><?= $host($k['used_host']) ?></td>
      <td><?= $edBadge($k['edition']) ?></td>
      <td><code class="small"><?= e(substr((string) $k['licence_key'], 0, 10)) ?>…</code></td>
      <td class="small"><?= e($k['for_name'] ?: '—') ?></td>
      <td class="small text-nowrap"><?= $when($k['created_at']) ?></td>
      <td class="small text-nowrap"><?= $when($k['used_at']) ?></td>
      <td><?= $k['status'] === 'revoked' ? '<span class="badge bg-soft-danger text-danger">Cancelled</span>' : '<span class="badge bg-soft-success text-success">Active</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>

<?php else: ?>

<?php if ($bErr): ?>
  <div class="alert alert-warning"><i class="bi bi-database-exclamation"></i> <?= e($bErr) ?></div>
<?php else: ?>
<div class="row g-2 mb-3">
  <?php foreach ([['Registered', count($companies), 'bi-buildings', 'primary'], ['On free trial', $count($companies, 'trial'), 'bi-hourglass-split', 'info'],
                  ['Trial over', $count($companies, 'expired'), 'bi-hourglass-bottom', 'warning'], ['Licensed', $count($companies, 'licensed'), 'bi-patch-check', 'success'],
                  ['Waiting for email code', count($pending), 'bi-envelope', 'secondary']] as [$l, $n, $i, $c]): ?>
    <div class="col-6 col-md"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted"><i class="bi <?= $i ?> text-<?= $c ?>"></i> <?= $l ?></div><div class="fs-4 fw-semibold"><?= $n ?></div></div></div></div>
  <?php endforeach; ?>
</div>

<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-buildings"></i> Registered companies</strong>
  <a class="small" href="<?= e($bUrl) ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https?://|/$#', '', $bUrl)) ?> <i class="bi bi-box-arrow-up-right"></i></a></div>
<?php if (!$companies): ?>
  <div class="card-body text-muted">No company has registered yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Company</th><th>Owner</th><th>Email</th><th>Type</th><th>Registered</th><th>Trial / licence</th><th class="text-end">Bills</th><th class="text-end">Products</th><th class="text-end">Users</th><th>Last bill</th><th>App last used</th></tr></thead>
  <tbody>
  <?php foreach ($companies as $c): ?>
    <tr class="<?= $c['status'] !== 'active' ? 'text-muted' : '' ?>">
      <td><strong><?= e($c['name']) ?></strong><br><a class="small" href="<?= e($bUrl . $c['code'] . '/admin/login.php') ?>" target="_blank" rel="noopener">/<?= e($c['code']) ?></a>
        <?= $c['status'] !== 'active' ? ' <span class="badge bg-soft-secondary text-secondary">Closed</span>' : '' ?></td>
      <td><?= e($c['owner_name']) ?><br><small><?= $tel($c['phone']) ?></small></td>
      <td class="small"><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></td>
      <td class="small"><?= e(BUSINESS_TYPES[$c['business_type']][0] ?? $c['business_type']) ?></td>
      <td class="small text-nowrap"><?= $when($c['created_at']) ?></td>
      <td class="text-nowrap"><?php
        if (!empty($c['broken'])) echo '<span class="badge bg-soft-danger text-danger">Tables missing</span>';
        elseif ($c['state'] === 'licensed') echo $edBadge($c['edition']) . '<br><small class="text-muted">since ' . e($when($c['since'] ?: null)) . '</small>';
        elseif ($c['state'] === 'trial') echo '<span class="badge bg-soft-info text-info">Trial · ' . $c['left'] . ' day' . ($c['left'] === 1 ? '' : 's') . ' left</span>';
        elseif ($c['state'] === 'cancelled') echo '<span class="badge bg-soft-danger text-danger">Licence cancelled</span>';
        else echo '<span class="badge bg-soft-warning text-warning">Trial over</span>';
      ?></td>
      <td class="text-end"><?= (int) ($c['bills'] ?? 0) ?></td>
      <td class="text-end"><?= (int) ($c['items'] ?? 0) ?></td>
      <td class="text-end"><?= (int) ($c['users'] ?? 0) ?></td>
      <td class="small text-nowrap"><?= $when($c['last_bill'] ?? null) ?></td>
      <td class="small text-nowrap"><?= $ago($c['last_app'] ?? null) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-envelope"></i> Started but not finished (waiting for the email code)</strong><span class="badge bg-soft-secondary text-secondary"><?= count($pending) ?></span></div>
<?php if (!$pending): ?>
  <div class="card-body text-muted">Nobody is half-way through registering.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Company</th><th>Owner</th><th>Email</th><th>Mobile</th><th>Code asked</th><th>Code sent</th><th>Code expires</th><th class="text-center">Wrong tries</th></tr></thead>
  <tbody>
  <?php foreach ($pending as $p): $d = json_decode((string) $p['data'], true) ?: []; ?>
    <tr>
      <td><strong><?= e($d['company_name'] ?? '—') ?></strong></td>
      <td><?= e($d['owner_name'] ?? '—') ?></td>
      <td class="small"><a href="mailto:<?= e($p['email']) ?>"><?= e($p['email']) ?></a></td>
      <td class="small"><?= $tel($d['phone'] ?? null) ?></td>
      <td class="small">/<?= e($p['code']) ?></td>
      <td class="small text-nowrap"><?= $when($p['sent_at']) ?></td>
      <td class="small text-nowrap"><?= strtotime($p['expires_at']) < time() ? '<span class="text-muted">expired</span>' : $when($p['expires_at']) ?></td>
      <td class="text-center"><?= (int) $p['tries'] ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>
<?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
