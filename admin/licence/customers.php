<?php
/**
 * Customers — licence manager only (licence server + LICENCE_ADMIN_USER), read-only overview in two tabs:
 *   Licence shops: every shop that wrote to us from its copy (support_threads = asking for a key / help) and every
 *                  licence key that a company activated (licence_keys, status used / cancelled after use).
 *   Billora:       companies registered on the multi-company copy (billora.codewemedia.com) with trial / licence state
 *                  and activity, plus sign-ups still waiting for their email code. Read from that copy's database:
 *                  BILLORA_DB_NAME, BILLORA_DB_USER, BILLORA_DB_PASS (BILLORA_DB_HOST, BILLORA_URL) in config/local.php.
 *                  Extend trial: 1 to 90 more days for a company without a licence key (billora_trial_extend()).
 *                  Delete a company (type its code to confirm): its tables + companies row are first saved to
 *                  BACKUP_DIR/billora-deleted/<code>_<time>.sql.gz, then dropped; its folders (BILLORA_DIR assets/uploads/c/<code>,
 *                  bills/c/<code>, BILLORA_BILL_STORAGE_BASE/c/<code>) are moved next to that backup, not deleted.
 *                  Sign-ups waiting for their email code can be deleted one by one, or all expired ones at once.
 */
$PAGE_TITLE = 'Licence Customers';
$NAV = 'licence_customers';
require_once __DIR__ . '/../../includes/header.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Licence Customers</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

require_once APP_ROOT . '/includes/billora_db.php';   // billora_pdo(), billora_db_cfg()

/** Delete one billora company: backup → drop tables → forget it → move its folders to the backup. Returns a message. */
function billora_company_delete(PDO $bdb, string $code): string
{
    require_once APP_ROOT . '/includes/backup.php';
    if (!preg_match('/^[a-z0-9]{3,20}$/', $code)) throw new RuntimeException('Bad company code.');
    $st = $bdb->prepare("SELECT * FROM companies WHERE code = ?"); $st->execute([$code]);
    $row = $st->fetch();
    if (!$row) throw new RuntimeException("No company with the code \"$code\".");
    $stamp = date('Y-m-d_His');
    $dir = rtrim(BACKUP_DIR, '/') . '/billora-deleted';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException("Cannot make the backup folder $dir — nothing was deleted.");
    // 1. backup: the company's tables + its companies row (restore = gunzip -c file | mysql … billora database)
    $cols = implode(', ', array_map(fn($c) => '`' . str_replace('`', '', $c) . '`', array_keys($row)));
    $vals = implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $bdb->quote((string) $v), $row));
    $file = "$dir/{$code}_$stamp.sql.gz";
    backup_dump_php($file, billora_db_cfg(), 'c_' . $code . '_', "-- the company's row\nREPLACE INTO `companies` ($cols) VALUES ($vals);");
    clearstatcache();
    if (!is_file($file) || filesize($file) < 200) throw new RuntimeException('The backup could not be made — nothing was deleted.');
    // 2. drop its tables, forget the company and its sign-ups (the code can be registered again)
    $like = 'c\\_' . $code . '\\_%';
    $t = $bdb->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ?"); $t->execute([$like]);
    $tables = $t->fetchAll(PDO::FETCH_COLUMN);
    $bdb->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach ($tables as $tn) $bdb->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', $tn) . '`');
    $bdb->exec("SET FOREIGN_KEY_CHECKS = 1");
    $bdb->prepare("DELETE FROM companies WHERE code = ?")->execute([$code]);
    try { $bdb->prepare("DELETE FROM company_signups WHERE code = ?")->execute([$code]); } catch (PDOException $e) { /* no sign-ups table */ }
    // 3. its folders: moved next to the backup (bill PDFs, logo / uploads, bill photos)
    $moved = 0;
    $from = [];
    if (defined('BILLORA_DIR') && BILLORA_DIR !== '') {
        $from['uploads'] = rtrim(BILLORA_DIR, '/') . '/assets/uploads/c/' . $code;
        $from['bills'] = rtrim(BILLORA_DIR, '/') . '/bills/c/' . $code;
    }
    if (defined('BILLORA_BILL_STORAGE_BASE') && BILLORA_BILL_STORAGE_BASE !== '') $from['bill-photos'] = rtrim(BILLORA_BILL_STORAGE_BASE, '/') . '/c/' . $code;
    foreach ($from as $name => $src) {
        if (!is_dir($src)) continue;
        $to = "$dir/{$code}_$stamp/$name";
        @mkdir(dirname($to), 0700, true);
        if (@rename($src, $to)) $moved++;
    }
    return '<strong>' . e($row['name']) . '</strong> (/' . e($code) . ') deleted: ' . count($tables) . ' tables removed'
         . ($moved ? ", $moved folder" . ($moved > 1 ? 's' : '') . ' moved to the backup' : '')
         . '. Backup: <code>' . e($file) . '</code>';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post('action'), ['delete_signup', 'delete_expired_signups'], true)) {
    // a sign-up that never got its email code: only the waiting row goes (nothing else was made for it)
    if (!($bdb = billora_pdo($err))) flash($err, 'danger');
    else {
        try {
            if (post('action') === 'delete_signup') {
                $st = $bdb->prepare("DELETE FROM company_signups WHERE id = ? AND done_at IS NULL"); $st->execute([(int) post('id')]);
                flash($st->rowCount() ? 'Sign-up deleted.' : 'That sign-up was already gone (or finished meanwhile).', $st->rowCount() ? 'success' : 'warning');
            } else {
                $n = $bdb->exec("DELETE FROM company_signups WHERE done_at IS NULL AND expires_at < NOW()");
                flash($n ? "$n expired sign-up" . ($n > 1 ? 's' : '') . ' deleted.' : 'No expired sign-ups.', $n ? 'success' : 'info');
            }
        } catch (Throwable $e) { flash('Not deleted: ' . e($e->getMessage()), 'danger'); }
    }
    redirect('admin/licence/customers.php?tab=billora');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_thread') {   // remove a shop from "Asked for a licence / wrote to us"
    $t = one("SELECT id, company, app_url FROM support_threads WHERE id = ?", [(int) post('id')]);
    if ($t) { support_thread_delete((int) $t['id']); flash('Removed ' . e($t['company'] ?: 'the shop') . ' and its messages.', 'success'); }
    redirect('admin/licence/customers.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'extend_trial') {   // more days for a company without a licence key
    if (!($bdb = billora_pdo($err))) flash($err, 'danger');
    else {
        try {
            $code = strtolower(trim((string) post('code')));
            $end = billora_trial_extend($bdb, $code, (int) post('days'));
            flash('Trial of <strong>/' . e($code) . '</strong> extended: it now ends on ' . date('d-M-Y, g:i A', $end) . '.', 'success');
        } catch (Throwable $e) { flash('Trial not extended: ' . e($e->getMessage()), 'danger'); }
    }
    redirect('admin/licence/customers.php?tab=billora');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete_company') {
    $code = strtolower(trim((string) post('code')));
    if ($code === '' || strtolower(trim((string) post('confirm_code'))) !== $code) {
        flash('Not deleted — the code you typed did not match.', 'warning');
    } elseif (!($bdb = billora_pdo($err))) {
        flash($err, 'danger');
    } else {
        try { flash(billora_company_delete($bdb, $code), 'success'); }
        catch (Throwable $e) { flash('Not deleted: ' . e($e->getMessage()), 'danger'); }
    }
    redirect('admin/licence/customers.php?tab=billora');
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
    if (!($bdb = billora_pdo($bErr))) {
        // $bErr says why
    } else {
        try {
            $has = fn(string $t) => (bool) $bdb->query("SHOW TABLES LIKE " . $bdb->quote($t))->fetchColumn();
            if ($has('companies')) {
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
                        $c['ends'] = $start + billora_trial_days() * 86400;
                        $c['left'] = max(0, (int) ceil(($c['ends'] - time()) / 86400));
                        $c['state'] = ($s['licence_revoked'] ?? '') !== '' ? 'cancelled' : ($c['left'] > 0 ? 'trial' : 'expired');
                    }
                    $companies[] = $c;
                }
            }
            if ($has('company_signups')) {
                $pending = $bdb->query("SELECT id, email, code, data, sent_at, expires_at, tries, ip FROM company_signups WHERE done_at IS NULL ORDER BY id DESC LIMIT 100")->fetchAll();
            }
        } catch (Throwable $e) {
            $bErr = 'Could not read the billora database: ' . $e->getMessage();
        }
    }
}
$count = fn(array $rows, string $state) => count(array_filter($rows, fn($c) => ($c['state'] ?? '') === $state));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0">Licence Customers</h4><div class="small text-muted">Who asked for a licence, who activated one, and who registered on Billora</div></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= url('admin/licence/index.php') ?>"><i class="bi bi-key"></i> Licence Keys</a>
    <a class="btn btn-outline-primary" href="<?= url('admin/licence/messages.php') ?>"><i class="bi bi-chat-dots"></i> Support Inbox</a></div>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'shops' ? 'active' : '' ?>" href="<?= url('admin/licence/customers.php') ?>"><i class="bi bi-shop"></i> Licence shops</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'billora' ? 'active' : '' ?>" href="<?= url('admin/licence/customers.php?tab=billora') ?>"><i class="bi bi-buildings"></i> Billora companies</a></li>
  <li class="nav-item"><a class="nav-link" href="<?= url('admin/licence/ai.php') ?>"><i class="bi bi-stars"></i> AI usage</a></li>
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
      <td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" title="Open the chat" href="<?= url('admin/licence/messages.php?thread=' . $t['id']) ?>"><i class="bi bi-chat-dots"></i></a>
        <form method="post" class="d-inline m-0" onsubmit="return confirm('Remove <?= e(addslashes($t['company'] ?: 'this shop')) ?> (<?= e(addslashes(preg_replace('#^https?://|/$#', '', (string) $t['app_url']))) ?>) and all its messages?<?= $t['kid'] ? '\n\nIts licence key stays as it is.' : '' ?>\n\nIf the shop writes again it shows up again.');">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_thread"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
          <button class="btn btn-sm btn-outline-danger" title="Remove"><i class="bi bi-trash"></i></button></form></td>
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
  <thead><tr><th>Company</th><th>GSTIN</th><th>Phone</th><th>Site</th><th>Edition</th><th>Key</th><th>Made for</th><th>Activated</th><th>Status</th></tr></thead>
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
  <thead><tr><th>Company</th><th>Owner</th><th>Email</th><th>Type</th><th>Registered</th><th>Trial / licence</th><th class="text-end">Bills</th><th class="text-end">Products</th><th class="text-end">Users</th><th>Last bill</th><th>App last used</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($companies as $c): ?>
    <tr class="<?= $c['status'] !== 'active' ? 'text-muted' : '' ?>">
      <td><strong><?= e($c['name']) ?></strong><br><a class="small" href="<?= e($bUrl . $c['code'] . '/admin/login') ?>" target="_blank" rel="noopener">/<?= e($c['code']) ?></a>
        <?= $c['status'] !== 'active' ? ' <span class="badge bg-soft-secondary text-secondary">Closed</span>' : '' ?></td>
      <td><?= e($c['owner_name']) ?><br><small><?= $tel($c['phone']) ?></small></td>
      <td class="small"><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></td>
      <td class="small"><?= e(BUSINESS_LABELS[$c['business_type']] ?? $c['business_type']) ?></td>
      <td class="small text-nowrap"><?= $when($c['created_at']) ?></td>
      <td class="text-nowrap"><?php
        if (!empty($c['broken'])) echo '<span class="badge bg-soft-danger text-danger">Tables missing</span>';
        elseif ($c['state'] === 'licensed') echo $edBadge($c['edition']) . '<br><small class="text-muted">since ' . e($when($c['since'] ?: null)) . '</small>';
        elseif ($c['state'] === 'trial') echo '<span class="badge bg-soft-info text-info">Trial · ' . $c['left'] . ' day' . ($c['left'] === 1 ? '' : 's') . ' left</span>';
        elseif ($c['state'] === 'cancelled') echo '<span class="badge bg-soft-danger text-danger">Licence cancelled</span>';
        else echo '<span class="badge bg-soft-warning text-warning">Trial over</span>';
        if (empty($c['broken']) && in_array($c['state'], ['trial', 'expired'], true)): ?><br><small class="text-muted"><?= $c['state'] === 'trial' ? 'ends' : 'ended' ?> <?= date('d-M-Y, g:i A', $c['ends']) ?></small>
        <form method="post" class="d-flex align-items-center gap-1 mt-1 mb-0"><?= csrf_field() ?><input type="hidden" name="action" value="extend_trial"><input type="hidden" name="code" value="<?= e($c['code']) ?>">
          <input class="form-control form-control-sm" style="width:64px" type="number" name="days" value="7" min="1" max="90" required aria-label="Days to add to the trial of <?= e($c['name']) ?>"><span class="small">days</span>
          <button class="btn btn-sm btn-outline-primary text-nowrap" title="Counted from the end of the trial, or from now when it is over">Extend trial</button></form><?php endif; ?></td>
      <td class="text-end"><?= (int) ($c['bills'] ?? 0) ?></td>
      <td class="text-end"><?= (int) ($c['items'] ?? 0) ?></td>
      <td class="text-end"><?= (int) ($c['users'] ?? 0) ?></td>
      <td class="small text-nowrap"><?= $when($c['last_bill'] ?? null) ?></td>
      <td class="small text-nowrap"><?= $ago($c['last_app'] ?? null) ?></td>
      <td><form method="post" class="m-0" onsubmit="var t = prompt('Delete <?= e(addslashes($c['name'])) ?> for ever?\n\nIts bills, products, customers and users are removed (a backup is kept on the server).\n\nType the company code  <?= e($c['code']) ?>  to confirm:'); if (t === null) return false; this.confirm_code.value = t; return true;">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_company"><input type="hidden" name="code" value="<?= e($c['code']) ?>"><input type="hidden" name="confirm_code" value="">
        <button class="btn btn-sm btn-outline-danger" title="Delete this company"><i class="bi bi-trash"></i></button></form></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>

<div class="card"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-envelope"></i> Started but not finished (waiting for the email code)</strong>
  <span class="d-flex align-items-center gap-2"><?php if ($nExp = count(array_filter($pending, fn($p) => strtotime($p['expires_at']) < time()))): ?>
    <form method="post" class="m-0" onsubmit="return confirm('Delete the <?= $nExp ?> expired sign-up(s)? Their codes can no longer be used anyway.');"><?= csrf_field() ?><input type="hidden" name="action" value="delete_expired_signups">
      <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Delete all expired (<?= $nExp ?>)</button></form><?php endif; ?>
  <span class="badge bg-soft-secondary text-secondary"><?= count($pending) ?></span></span></div>
<?php if (!$pending): ?>
  <div class="card-body text-muted">Nobody is half-way through registering.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Company</th><th>Owner</th><th>Email</th><th>Mobile</th><th>Code asked</th><th>Code sent</th><th>Code expires</th><th class="text-center">Wrong tries</th><th></th></tr></thead>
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
      <td><form method="post" class="m-0" onsubmit="return confirm('Delete the sign-up of <?= e(addslashes($d['company_name'] ?? $p['email'])) ?>? If they still want to register, they start again.');">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_signup"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
        <button class="btn btn-sm btn-outline-danger" title="Delete this sign-up"><i class="bi bi-trash"></i></button></form></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>
<?php endif; ?>

<?php endif; ?>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
