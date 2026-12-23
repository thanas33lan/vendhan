<?php
/**
 * AI usage — licence manager only (licence server + LICENCE_ADMIN_USER). What the AI costs, per company, and the
 * switches to turn it off: for everyone, for this site, for one licence shop, for Billora (all or one company), and
 * each Billora company's monthly limit. Numbers only — no bill, photo or text of any shop is read or shown here.
 *   This site        ai_log rows without install_id
 *   Licence shops    ai_log rows with install_id (voice through this server) + ai_remote_usage (what a copy reported
 *                    about bill reading on its own key) — names from support_threads / licence_keys
 *   Billora          each company's own c_<code>_ai_log in the billora database (counts and costs only), company_ai rules
 */
$PAGE_TITLE = 'AI usage';
$NAV = 'licence_customers';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/support_ai.php';
require_once APP_ROOT . '/includes/billora_db.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">AI usage</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

$thisM = date('Y-m'); $lastM = date('Y-m', strtotime('first day of -1 month'));
$bdb = billora_pdo($bErr);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $on = post('on') === '1';
    try {
        switch (post('action')) {
            case 'all':      // every other copy and every Billora company
                save_setting('ai_off_all', $on ? '' : '1');
                if ($bdb) { ai_company_table($bdb); $bdb->prepare("INSERT INTO company_ai (code, ai_off) VALUES ('*', ?) ON DUPLICATE KEY UPDATE ai_off = VALUES(ai_off)")->execute([$on ? 0 : 1]); }
                flash($on ? 'AI switched ON for all companies (those switched off one by one stay off).' : 'AI switched OFF for all other companies. Licence shops learn it within about 10 minutes.', $on ? 'success' : 'warning');
                break;
            case 'self':
                save_setting('ai_off_self', $on ? '' : '1');
                flash('AI ' . ($on ? 'switched ON' : 'switched OFF') . ' for this site.', $on ? 'success' : 'warning');
                break;
            case 'support_ai':        // the assistant in the support chat
                if (!support_ai_ready()) throw new RuntimeException('run the database update (V074) first.');
                save_setting('support_ai_on', $on ? '1' : '');
                flash('The AI assistant ' . ($on ? 'now answers the support chat.' : 'is switched off. Messages wait for you.'), $on ? 'success' : 'warning');
                break;
            case 'support_ai_save':
                if (!is_numeric(post('limit')) || (float) post('limit') < 0 || (float) post('limit') > 100000) throw new RuntimeException('type the monthly limit in rupees.');
                save_setting('support_ai_limit', (string) round((float) post('limit')));
                save_setting('support_ai_notes', mb_substr(trim(str_replace("\r\n", "\n", (string) post('notes'))), 0, 6000));
                flash('Saved.');
                break;
            case 'copy':
                $iid = (string) post('install_id');
                if (!preg_match('/^[a-f0-9]{32}$/', $iid)) throw new RuntimeException('Unknown shop.');
                if ($on) q("DELETE FROM ai_blocked WHERE install_id = ?", [$iid]); else q("INSERT IGNORE INTO ai_blocked (install_id) VALUES (?)", [$iid]);
                flash('AI ' . ($on ? 'switched ON' : 'switched OFF') . ' for ' . e(post('name')) . ($on ? '.' : '. The shop learns it within about 10 minutes.'), $on ? 'success' : 'warning');
                break;
            case 'billora':
            case 'billora_limit':
                if (!$bdb) throw new RuntimeException($bErr);
                $code = post('code') === 'all' && post('action') === 'billora' ? '*' : (string) post('code');   // '*' = every Billora company
                if ($code !== '*' && !preg_match('/^[a-z0-9]{3,20}$/', $code)) throw new RuntimeException('Unknown company.');
                ai_company_table($bdb);
                if (post('action') === 'billora') {
                    $bdb->prepare("INSERT INTO company_ai (code, ai_off) VALUES (?, ?) ON DUPLICATE KEY UPDATE ai_off = VALUES(ai_off)")->execute([$code, $on ? 0 : 1]);
                    flash('AI ' . ($on ? 'switched ON' : 'switched OFF') . ' for ' . ($code === '*' ? 'all Billora companies' : '/' . e($code)) . '.', $on ? 'success' : 'warning');
                } else {
                    $lim = trim((string) post('limit'));
                    $val = $lim === '' ? null : max(0, min(100000, (int) $lim));
                    $bdb->prepare("INSERT INTO company_ai (code, monthly_limit) VALUES (?, ?) ON DUPLICATE KEY UPDATE monthly_limit = VALUES(monthly_limit)")->execute([$code, $val]);
                    flash('Monthly limit of /' . e($code) . ': ' . ($val === null ? 'the standard ' . AI_MONTHLY_LIMIT : $val) . ' AI readings.');
                }
                break;
        }
    } catch (Throwable $e) { flash('Not changed: ' . e($e->getMessage()), 'danger'); }
    redirect('admin/licence/ai.php');
}

// ------------------------------------------------------------------ figures
$blank = fn() => ['uses' => 0, 'usd' => 0.0, 'bill_read' => 0, 'voice' => 0];
$add = function (array &$row, string $m, string $f, int $n, float $usd) use ($thisM, $lastM) {
    $k = $m === $thisM ? 'now' : ($m === $lastM ? 'last' : null);
    if (!$k) return;
    $row[$k]['uses'] += $n; $row[$k]['usd'] += $usd;
    if (isset($row[$k][$f])) $row[$k][$f] += $n;
};
$ready = ai_log_ready();
$from = $lastM . '-01';

// this site
$self = ['now' => $blank(), 'last' => $blank()];
if ($ready) foreach (all("SELECT DATE_FORMAT(created_at, '%Y-%m') m, feature, COUNT(*) n, SUM(cost_usd) c FROM ai_log WHERE install_id IS NULL AND created_at >= ? GROUP BY m, feature", [$from]) as $r)
    $add($self, $r['m'], $r['feature'], (int) $r['n'], (float) $r['c']);

// licence shops (other copies)
$copies = [];
$copy = function (string $iid) use (&$copies, $blank): void {
    if (!isset($copies[$iid])) $copies[$iid] = ['iid' => $iid, 'name' => '', 'url' => '', 'now' => $blank(), 'last' => $blank()];
};
if ($ready) {
    foreach (all("SELECT install_id, MAX(company) company, DATE_FORMAT(created_at, '%Y-%m') m, feature, COUNT(*) n, SUM(cost_usd) c FROM ai_log
                  WHERE install_id IS NOT NULL AND created_at >= ? GROUP BY install_id, m, feature", [$from]) as $r) {
        $copy($r['install_id']); $copies[$r['install_id']]['name'] = $copies[$r['install_id']]['name'] ?: (string) $r['company'];
        $add($copies[$r['install_id']], $r['m'], $r['feature'], (int) $r['n'], (float) $r['c']);
    }
    try {
        foreach (all("SELECT * FROM ai_remote_usage WHERE month >= ?", [$lastM]) as $r) {
            $copy($r['install_id']);
            $copies[$r['install_id']]['name'] = $copies[$r['install_id']]['name'] ?: (string) $r['company'];
            $copies[$r['install_id']]['url'] = $copies[$r['install_id']]['url'] ?: (string) $r['app_url'];
            $add($copies[$r['install_id']], $r['month'], $r['feature'], (int) $r['uses'], (float) $r['cost_usd']);
        }
    } catch (PDOException $e) {}
    // licensed shops without any use yet still get a switch
    try { foreach (all("SELECT used_install_id iid FROM licence_keys WHERE used_install_id IS NOT NULL AND status <> 'revoked'") as $r) if (preg_match('/^[a-f0-9]{32}$/', (string) $r['iid'])) $copy($r['iid']); } catch (PDOException $e) {}
    if ($copies) {
        $in = implode(',', array_map(fn($i) => db()->quote($i), array_keys($copies)));
        try { foreach (all("SELECT install_id, company, app_url FROM support_threads WHERE install_id IN ($in)") as $t) {
            $copies[$t['install_id']]['name'] = $copies[$t['install_id']]['name'] ?: (string) $t['company'];
            $copies[$t['install_id']]['url'] = $copies[$t['install_id']]['url'] ?: (string) $t['app_url']; } } catch (PDOException $e) {}
        try { foreach (all("SELECT used_install_id, used_company, used_host FROM licence_keys WHERE used_install_id IN ($in)") as $k) {
            $copies[$k['used_install_id']]['name'] = $copies[$k['used_install_id']]['name'] ?: (string) $k['used_company'];
            $copies[$k['used_install_id']]['url'] = $copies[$k['used_install_id']]['url'] ?: (string) $k['used_host']; } } catch (PDOException $e) {}
        $blocked = [];
        try { $blocked = array_flip(array_column(all("SELECT install_id FROM ai_blocked"), 'install_id')); } catch (PDOException $e) {}
        foreach ($copies as $iid => &$c) $c['off'] = isset($blocked[$iid]);
        unset($c);
    }
    uasort($copies, fn($a, $b) => [$b['now']['usd'], $b['last']['usd']] <=> [$a['now']['usd'], $a['last']['usd']]);
}

// billora companies
$bill = []; $bAllOff = false;
if ($bdb) {
    try {
        ai_company_table($bdb);
        $rules = [];
        foreach ($bdb->query("SELECT * FROM company_ai")->fetchAll() as $r) $rules[$r['code']] = $r;
        $bAllOff = !empty($rules['*']['ai_off']);
        $has = fn(string $t) => (bool) $bdb->query("SHOW TABLES LIKE " . $bdb->quote($t))->fetchColumn();
        if ($has('companies')) foreach ($bdb->query("SELECT code, name, status FROM companies ORDER BY name")->fetchAll() as $co) {
            if (!preg_match('/^[a-z0-9]{3,20}$/', $co['code'])) continue;
            $row = ['code' => $co['code'], 'name' => $co['name'], 'closed' => $co['status'] !== 'active', 'now' => $blank(), 'last' => $blank(),
                    'off' => !empty($rules[$co['code']]['ai_off']), 'limit' => $rules[$co['code']]['monthly_limit'] ?? null];
            $t = 'c_' . $co['code'] . '_ai_log';
            if ($has($t)) {   // counts and costs only
                $st = $bdb->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') m, feature, COUNT(*) n, SUM(cost_usd) c FROM `$t` WHERE install_id IS NULL AND created_at >= ? GROUP BY m, feature");
                $st->execute([$from]);
                foreach ($st->fetchAll() as $r) $add($row, $r['m'], $r['feature'], (int) $r['n'], (float) $r['c']);
            }
            $bill[] = $row;
        }
        usort($bill, fn($a, $b) => [$b['now']['usd'], $a['name']] <=> [$a['now']['usd'], $b['name']]);
    } catch (Throwable $e) { $bErr = 'Could not read the billora database: ' . $e->getMessage(); $bdb = null; }
}

$grand = ['now' => $self['now']['usd'], 'last' => $self['last']['usd'], 'n' => $self['now']['uses']];
foreach (array_merge(array_values($copies), $bill) as $r) { $grand['now'] += $r['now']['usd']; $grand['last'] += $r['last']['usd']; $grand['n'] += $r['now']['uses']; }
$allOff = setting('ai_off_all', '') === '1';

$switch = function (string $action, bool $isOn, array $hidden = [], string $title = '') : string {
    $h = csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="on" value="' . ($isOn ? '0' : '1') . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return '<form method="post" class="m-0 d-inline">' . $h . '<button class="btn btn-sm ' . ($isOn ? 'btn-success' : 'btn-outline-danger') . '" title="' . e($title ?: ($isOn ? 'Click to switch the AI off' : 'Click to switch the AI on')) . '">'
         . '<i class="bi bi-' . ($isOn ? 'toggle-on' : 'toggle-off') . '"></i> ' . ($isOn ? 'On' : 'Off') . '</button></form>';
};
$cell = fn(array $p) => '<div class="fw-semibold">' . ai_money($p['usd']) . '</div><div class="small text-muted">' . $p['bill_read'] . ' bill' . ($p['bill_read'] === 1 ? '' : 's')
    . ($p['voice'] ? ' · ' . $p['voice'] . ' voice' : '') . '</div>';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-stars"></i> AI usage</h4>
    <div class="small text-muted">What the AI costs, per company — numbers only. Nobody's bills, photos or text are read or shown here.</div></div>
  <div class="d-flex gap-2"><a class="btn btn-outline-primary" href="<?= url('admin/licence/customers.php') ?>"><i class="bi bi-person-badge"></i> Licence Customers</a></div>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link" href="<?= url('admin/licence/customers.php') ?>"><i class="bi bi-shop"></i> Licence shops</a></li>
  <li class="nav-item"><a class="nav-link" href="<?= url('admin/licence/customers.php?tab=billora') ?>"><i class="bi bi-buildings"></i> Billora companies</a></li>
  <li class="nav-item"><a class="nav-link active" href="<?= url('admin/licence/ai.php') ?>"><i class="bi bi-stars"></i> AI usage</a></li>
</ul>

<?php if (!$ready): ?>
  <div class="alert alert-warning">The AI usage tables are not there yet — run the database update (V049) on this site.</div>
<?php else: ?>

<div class="row g-2 mb-3">
  <div class="col-sm-6 col-lg-3"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted">All companies · <?= date('M Y') ?></div>
    <div class="fs-4 fw-semibold"><?= ai_money($grand['now']) ?></div><div class="small text-muted"><?= $grand['n'] ?> AI answers · $<?= number_format($grand['now'], 2) ?></div></div></div></div>
  <div class="col-sm-6 col-lg-3"><div class="card h-100"><div class="card-body py-2"><div class="small text-muted">All companies · <?= date('M Y', strtotime($lastM . '-01')) ?></div>
    <div class="fs-4 fw-semibold"><?= ai_money($grand['last']) ?></div><div class="small text-muted">$<?= number_format($grand['last'], 2) ?></div></div></div></div>
  <div class="col-lg-6"><div class="card h-100 <?= $allOff ? 'border-danger' : '' ?>"><div class="card-body py-2 d-flex justify-content-between align-items-center gap-2">
    <div><div class="fw-semibold">AI for all other companies</div>
      <div class="small text-muted"><?= $allOff ? 'Off — no licence shop or Billora company can use the AI.' : 'On — each company can still be switched off on its own below.' ?></div></div>
    <?= $switch('all', !$allOff) ?></div></div></div>
</div>

<?php $sOff = support_ai_why_off(); [$sN, $sInr] = support_ai_month(); $sErr = (string) setting('support_ai_error', ''); ?>
<div class="card mb-3"><div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2"><strong><i class="bi bi-robot"></i> AI assistant in the support chat</strong><?= $switch('support_ai', setting('support_ai_on', '') === '1') ?></div>
<div class="card-body">
  <p class="mb-2">Answers the shops that write to you, day and night. What it does not know, and everything about payments, licences and complaints, it passes to you (Support Inbox → Needs you). While you are chatting with a shop it keeps quiet for <?= SUPPORT_AI_QUIET_MIN ?> minutes.</p>
  <p class="mb-3"><strong><?= '₹' . number_format($sInr, 2) ?></strong> of ₹<?= number_format(support_ai_limit()) ?> used in <?= date('F') ?>, <?= $sN ?> answer<?= $sN === 1 ? '' : 's' ?>.
    <?php if ($sOff !== null): ?><span class="text-muted">Not answering now: <?= e(lcfirst($sOff)) ?></span><?php endif; ?></p>
  <?php if ($sErr !== ''): ?><div class="alert alert-warning py-2">The last answer failed: <?= e($sErr) ?> The message waits for you in the Support Inbox.</div><?php endif; ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="support_ai_save">
    <label class="form-label" for="saLimit">Monthly limit (₹)</label>
    <input type="number" min="0" max="100000" step="1" required name="limit" id="saLimit" class="form-control mb-1" style="max-width:160px" value="<?= (int) support_ai_limit() ?>">
    <div class="form-text mb-3">At the limit it stops until the 1st. Messages then wait for you.</div>
    <label class="form-label" for="saNotes">What the assistant should also know</label>
    <textarea name="notes" id="saNotes" class="form-control mb-1" rows="4" maxlength="6000" placeholder="Example: Support is open 10 am to 7 pm, Monday to Saturday."><?= e((string) setting('support_ai_notes', '')) ?></textarea>
    <div class="form-text mb-3">It may tell any shop what you write here, so no passwords or private matters.</div>
    <button class="btn btn-primary btn-sm">Save</button></form>
</div></div>

<div class="card mb-3"><div class="card-header"><strong><i class="bi bi-house"></i> This site</strong></div>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Site</th><th><?= date('M Y') ?></th><th><?= date('M Y', strtotime($lastM . '-01')) ?></th><th>AI</th></tr></thead>
  <tbody><tr><td><strong><?= e(company_name()) ?></strong><br><a class="small" href="<?= url('admin/settings/ai_usage.php') ?>">every answer</a></td>
    <td><?= $cell($self['now']) ?></td><td><?= $cell($self['last']) ?></td><td><?= $switch('self', setting('ai_off_self', '') !== '1') ?></td></tr></tbody>
</table></div></div>

<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-shop"></i> Licence shops</strong><span class="badge bg-soft-primary text-primary"><?= count($copies) ?></span></div>
<?php if (!$copies): ?>
  <div class="card-body text-muted">No licence shop has used the AI yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Shop</th><th><?= date('M Y') ?></th><th><?= date('M Y', strtotime($lastM . '-01')) ?></th><th>AI</th></tr></thead>
  <tbody>
  <?php foreach ($copies as $c): ?>
    <tr class="<?= $c['off'] || $allOff ? 'table-light' : '' ?>">
      <td><strong><?= e($c['name'] ?: 'Shop ' . substr($c['iid'], 0, 6)) ?></strong><?php if ($c['url']): ?><br><a class="small" href="<?= e($c['url']) ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https?://|/$#', '', $c['url'])) ?></a><?php endif; ?></td>
      <td><?= $cell($c['now']) ?></td><td><?= $cell($c['last']) ?></td>
      <td><?= $switch('copy', !$c['off'], ['install_id' => $c['iid'], 'name' => $c['name'] ?: 'this shop']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>

<div class="card"><div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2"><strong><i class="bi bi-buildings"></i> Billora companies</strong>
  <?php if ($bdb): ?><span class="d-flex align-items-center gap-2 small text-muted">All Billora companies <?= $switch('billora', !$bAllOff, ['code' => 'all'], '') ?></span><?php endif; ?></div>
<?php if (!$bdb): ?>
  <div class="card-body text-muted"><?= e($bErr) ?></div>
<?php elseif (!$bill): ?>
  <div class="card-body text-muted">No Billora company yet.</div>
<?php else: ?>
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Company</th><th><?= date('M Y') ?></th><th><?= date('M Y', strtotime($lastM . '-01')) ?></th><th>Monthly limit</th><th>AI</th></tr></thead>
  <tbody>
  <?php foreach ($bill as $c): $lim = $c['limit'] === null ? AI_MONTHLY_LIMIT : (int) $c['limit']; ?>
    <tr class="<?= $c['off'] || $bAllOff || $allOff ? 'table-light' : '' ?>">
      <td><strong><?= e($c['name']) ?></strong> <span class="small text-muted">/<?= e($c['code']) ?></span><?= $c['closed'] ? ' <span class="badge bg-soft-secondary text-secondary">Closed</span>' : '' ?></td>
      <td><?= $cell($c['now']) ?><?php if ($c['now']['uses'] >= $lim): ?><span class="badge bg-soft-warning text-warning">limit reached</span><?php endif; ?></td>
      <td><?= $cell($c['last']) ?></td>
      <td><form method="post" class="d-flex gap-1 m-0" style="max-width:170px"><?= csrf_field() ?><input type="hidden" name="action" value="billora_limit"><input type="hidden" name="code" value="<?= e($c['code']) ?>">
        <input type="number" min="0" name="limit" class="form-control form-control-sm" value="<?= $c['limit'] === null ? '' : (int) $c['limit'] ?>" placeholder="<?= AI_MONTHLY_LIMIT ?>" title="AI readings a month (empty = <?= AI_MONTHLY_LIMIT ?>)">
        <button class="btn btn-sm btn-outline-primary" title="Save"><i class="bi bi-check-lg"></i></button></form>
        <div class="small text-muted"><?= $c['now']['uses'] ?> of <?= $lim ?> used</div></td>
      <td><?= $switch('billora', !$c['off'], ['code' => $c['code']]) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
