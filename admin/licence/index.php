<?php
/**
 * Licence manager — only on the licence server (config/local.php holds LICENCE_SIGN_SECRET) and only for the
 * "vendhan" login (LICENCE_ADMIN_USER). Make licence keys for Professional / Enterprise, see which company used
 * each key, cancel unused ones, and share the "latest key" links. Keys live in table licence_keys (V023).
 * Customer copies activate a key through licence_api.php; see includes/licence.php.
 */
$PAGE_TITLE = 'Licence Keys';
$NAV = 'licence';
require_once __DIR__ . '/../../includes/header.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Licence manager</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

$ready = true;   // tables V023 (licence_keys) + V024 (server_addr: the address encoded in each key)
try { scalar("SELECT server_addr FROM licence_keys LIMIT 1"); } catch (PDOException $e) { $ready = false; }
$chatReady = $ready && licence_chat_ready();   // V028: cancel used keys with a reason, chat with customers

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if ($act === 'make') {
        $ed = in_array(post('edition'), ['professional', 'enterprise'], true) ? post('edition') : 'professional';
        $n = max(1, min(50, (int) post('count')));
        $made = [];
        for ($i = 0; $i < $n; $i++) {
            do { $k = licence_key_new($ed); } while (scalar("SELECT 1 FROM licence_keys WHERE licence_key = ?", [$k]));
            insert('licence_keys', ['licence_key' => $k, 'edition' => $ed, 'server_addr' => licence_server_addr(), 'for_name' => mb_substr(trim((string) post('for_name')), 0, 150) ?: null,
                                    'for_phone' => mb_substr(trim((string) post('for_phone')), 0, 30) ?: null,
                                    'note' => mb_substr(trim((string) post('note')), 0, 255) ?: null, 'created_by' => $U['id']]);
            $made[] = licence_key_full($k, licence_server_addr());
        }
        $_SESSION['lk_made'] = $made;
        flash(count($made) . ' ' . edition_label($ed) . ' key' . (count($made) > 1 ? 's' : '') . ' made. Copy and send ' . (count($made) > 1 ? 'them' : 'it') . ' to the customer.');
    } elseif ($act === 'revoke') {
        $k = one("SELECT * FROM licence_keys WHERE id = ?", [(int) post('id')]);
        if ($k && $k['status'] !== 'revoked') {
            if ($chatReady) q("UPDATE licence_keys SET status = 'revoked', revoked_at = NOW(), revoked_reason = ? WHERE id = ?", [mb_substr(trim((string) post('reason')), 0, 255) ?: null, $k['id']]);
            else q("UPDATE licence_keys SET status = 'revoked' WHERE id = ?", [$k['id']]);
            $who = e($k['used_company'] ?: 'The customer');
            $now = $k['status'] === 'used' ? licence_notify_client($k) : null;   // tell their copy at once
            flash($k['status'] === 'used'
                ? 'Key cancelled. ' . ($now === 'revoked' ? '<strong>' . $who . '\'s copy is closed now</strong> — it shows its licence page'
                                                          : $who . '\'s copy could not be reached just now; it closes within about a minute while it is open (or on its next page) and shows its licence page')
                  . ($chatReady ? ', where they can message you.' : '. (The reason and messages need the database update — run php tools/migrate.php.)')
                : 'Key cancelled — it can no longer be activated.', 'warning');
        }
    } elseif ($act === 'restore') {
        q("UPDATE licence_keys SET status = IF(used_install_id IS NULL, 'new', 'used') WHERE id = ? AND status = 'revoked'", [(int) post('id')]);
        if ($chatReady) q("UPDATE licence_keys SET revoked_at = NULL, revoked_reason = NULL WHERE id = ? AND status <> 'revoked'", [(int) post('id')]);
        $k = one("SELECT * FROM licence_keys WHERE id = ?", [(int) post('id')]);
        $now = $k && $k['status'] === 'used' ? licence_notify_client($k) : null;
        flash($now === 'active' ? 'Key restored — <strong>' . e($k['used_company'] ?: 'the customer') . '\'s copy is open again now</strong>.'
                                : 'Key restored. A copy that uses it opens again within about a minute.');
    } elseif ($act === 'delete') {
        q("DELETE FROM licence_keys WHERE id = ? AND status <> 'used'", [(int) post('id')]);
        flash('Key deleted.');
    } elseif ($act === 'server_addr') {
        $a = trim((string) post('server_addr'));
        if ($a !== '' && !str_ends_with($a, '/')) $a .= '/';
        if (licence_addr_pack($a) === '') flash('Enter the address like https://billing.example.com/vendhan/ (the folder that has licence_api.php).', 'danger');
        else { save_setting('licence_server_addr', $a); flash('Licence server address saved. New keys carry it; keys made before keep the address they were made with.'); }
    } elseif ($act === 'link_secret') {
        save_setting('licence_latest_secret', bin2hex(random_bytes(16)));
        flash('New "latest key" links made — the old links no longer work.');
    }
    redirect('admin/licence/index.php?' . http_build_query(array_filter(['ed' => get('ed'), 'st' => get('st'), 'q' => get('q')])));
}

if (setting('licence_latest_secret', '') === '') save_setting('licence_latest_secret', bin2hex(random_bytes(16)));
$srvAddr = licence_server_addr();
$srvLocal = (bool) preg_match('#^https?://(localhost|127\.|10\.|192\.168\.|\[?::1)#', $srvAddr);
$latest = fn(string $ed) => $srvAddr . 'licence_api.php?latest=' . $ed . '&t=' . setting('licence_latest_secret');

$made = $_SESSION['lk_made'] ?? []; unset($_SESSION['lk_made']);
$fEd = in_array(get('ed'), ['professional', 'enterprise'], true) ? get('ed') : '';
$fSt = in_array(get('st'), ['new', 'used', 'revoked'], true) ? get('st') : '';
$fQ = trim((string) get('q'));
$rows = []; $stat = ['all' => 0, 'new_professional' => 0, 'new_enterprise' => 0, 'used' => 0, 'revoked' => 0];
if ($ready) {
    foreach (all("SELECT edition, status, COUNT(*) n FROM licence_keys GROUP BY edition, status") as $r) {
        $stat['all'] += $r['n'];
        if ($r['status'] === 'new') $stat['new_' . $r['edition']] += $r['n']; else $stat[$r['status']] += $r['n'];
    }
    $w = []; $p = [];
    if ($fEd) { $w[] = 'k.edition = ?'; $p[] = $fEd; }
    if ($fSt) { $w[] = 'k.status = ?'; $p[] = $fSt; }
    $fCore = licence_key_normalise($fQ);   // a whole key pasted: find it by its core
    if ($fCore !== '') { $w[] = 'k.licence_key = ?'; $p[] = $fCore; }
    elseif ($fQ !== '') { $w[] = '(k.licence_key LIKE ? OR k.for_name LIKE ? OR k.used_company LIKE ? OR k.used_gstin LIKE ? OR k.used_host LIKE ? OR k.note LIKE ?)'; array_push($p, ...array_fill(0, 6, '%' . $fQ . '%')); }
    $rows = all("SELECT k.*, u.name AS maker FROM licence_keys k LEFT JOIN users u ON u.id = k.created_by"
              . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY k.id DESC LIMIT 1000", $p);
}
$threads = [];   // key id => [unread, messages, last message time]
if ($chatReady) foreach (all("SELECT key_id, SUM(sender = 'customer' AND read_at IS NULL) AS unread, COUNT(*) AS n, MAX(created_at) AS last FROM licence_messages GROUP BY key_id") as $t)
    $threads[(int) $t['key_id']] = $t;
$convos = $threads ? all("SELECT k.id, k.licence_key, k.edition, k.status, k.used_company, k.for_name, k.last_seen_at FROM licence_keys k WHERE k.id IN (" . implode(',', array_keys($threads)) . ")") : [];
usort($convos, fn($a, $b) => [(int) $threads[$b['id']]['unread'] > 0, $threads[$b['id']]['last']] <=> [(int) $threads[$a['id']]['unread'] > 0, $threads[$a['id']]['last']]);
$ago = function (?string $t): string {
    if (!$t) return '';
    $m = (int) floor((time() - strtotime($t)) / 60);
    return $m < 2 ? 'online now' : ($m < 60 ? "seen $m min ago" : ($m < 1440 ? 'seen ' . floor($m / 60) . ' h ago' : 'seen ' . date('d-M', strtotime($t))));
};
$edBadge = fn(string $ed) => '<span class="badge ' . ($ed === 'enterprise' ? 'bg-soft-primary text-primary' : 'bg-soft-info text-info') . '"><i class="bi ' . EDITIONS[$ed][2] . '"></i> ' . e(edition_label($ed)) . '</span>';
$stBadge = ['new' => '<span class="badge bg-soft-success text-success">Unused</span>', 'used' => '<span class="badge bg-soft-secondary text-secondary">Used</span>',
            'revoked' => '<span class="badge bg-soft-danger text-danger">Cancelled</span>'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0">Licence Keys</h4><div class="small text-muted">Make keys for customers · one key = one company · this copy is the licence server</div></div>
  <button class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#lkMake" aria-expanded="<?= $ready ? 'true' : 'false' ?>"><i class="bi bi-plus-lg"></i> New key</button>
</div>

<?php if ($ready && !$chatReady): ?>
  <div class="alert alert-info"><i class="bi bi-database-exclamation"></i> A reason when cancelling a key and messages with customers need a database update: run <code>php tools/migrate.php</code> on this server.</div>
<?php endif; ?>
<?php if (!$ready): ?>
  <div class="alert alert-warning"><i class="bi bi-database-exclamation"></i> The licence keys table is not up to date yet. Run <code>php tools/migrate.php</code> on the server (it takes a backup first), then open this page again.</div>
<?php else: ?>

<?php if ($made): ?>
  <div class="card mb-3 border-success"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-2"><strong class="text-success"><i class="bi bi-patch-check-fill"></i> New key<?= count($made) > 1 ? 's' : '' ?></strong>
      <button type="button" class="btn btn-sm btn-outline-success" data-copy="<?= e(implode("\n", $made)) ?>"><i class="bi bi-clipboard"></i> Copy all</button></div>
    <div class="lk-new-keys"><?php foreach ($made as $k): ?><div class="lk-key"><span><?= e($k) ?></span><button type="button" class="btn btn-sm btn-light" data-copy="<?= e($k) ?>" title="Copy"><i class="bi bi-clipboard"></i></button></div><?php endforeach; ?></div>
    <div class="small text-muted mt-2">The customer enters it while installing (Edition step) or on the Licence page of their copy (<code>activate.php</code>).</div>
  </div></div>
<?php endif; ?>

<div class="collapse<?= $made || $stat['all'] ? '' : ' show' ?>" id="lkMake">
  <div class="card mb-3"><div class="card-header"><strong>Make licence keys</strong></div><div class="card-body">
    <form method="post" class="row g-3 align-items-end"><?= csrf_field() ?><input type="hidden" name="action" value="make">
      <div class="col-12"><label class="form-label">Edition</label>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach (['professional', 'enterprise'] as $i => $ed): ?>
            <input type="radio" class="btn-check" name="edition" id="mk_<?= $ed ?>" value="<?= $ed ?>" <?= $i ? '' : 'checked' ?>>
            <label class="btn btn-outline-primary" for="mk_<?= $ed ?>"><i class="bi <?= EDITIONS[$ed][2] ?>"></i> <?= e(edition_label($ed)) ?> <small class="opacity-75">(<?= EDITIONS[$ed][3] ?>-…)</small></label>
          <?php endforeach; ?>
        </div></div>
      <div class="col-md-4"><label class="form-label">For (customer / shop)</label><input class="form-control" name="for_name" maxlength="150" placeholder="e.g. Sri Murugan Stores"></div>
      <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="for_phone" maxlength="30" inputmode="tel"></div>
      <div class="col-md-3"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="paid, invoice no. …"></div>
      <div class="col-md-2"><label class="form-label">How many</label><input class="form-control" type="number" name="count" value="1" min="1" max="50"></div>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-key"></i> Make key</button></div>
    </form>
  </div></div>
</div>

<div class="lk-stats mb-3">
  <div class="lk-stat"><div class="n"><?= $stat['all'] ?></div><div class="l">keys made</div></div>
  <div class="lk-stat"><div class="n text-info"><?= $stat['new_professional'] ?></div><div class="l">unused Professional</div></div>
  <div class="lk-stat"><div class="n text-primary"><?= $stat['new_enterprise'] ?></div><div class="l">unused Enterprise</div></div>
  <div class="lk-stat"><div class="n"><?= $stat['used'] ?></div><div class="l">used by a company</div></div>
  <div class="lk-stat"><div class="n text-danger"><?= $stat['revoked'] ?></div><div class="l">cancelled</div></div>
</div>

<div class="card mb-3"><div class="card-body">
  <div class="row g-3">
    <div class="col-lg-6"><div class="fw-semibold mb-1"><i class="bi bi-hdd-network"></i> Licence server address</div>
      <div class="small text-muted mb-1">Written <strong>inside every new key</strong> — customer copies activate there, nothing to set up on their side.
        Use the address customers' copies can reach (your domain, not localhost).</div>
      <form method="post" class="input-group input-group-sm"><?= csrf_field() ?><input type="hidden" name="action" value="server_addr">
        <input class="form-control lk-url<?= $srvLocal ? ' is-invalid' : '' ?>" name="server_addr" value="<?= e($srvAddr) ?>" placeholder="https://billing.example.com/vendhan/">
        <button class="btn btn-outline-primary"><i class="bi bi-check2"></i> Save</button></form>
      <?php if ($srvLocal): ?><div class="small text-danger mt-1"><i class="bi bi-exclamation-triangle"></i> This is a local address — customer copies on other machines cannot reach it. Enter your public address before making keys.</div><?php endif; ?>
      <div class="small text-muted mt-1">Checked at <span class="lk-url"><?= e($srvAddr) ?>licence_api.php</span></div></div>
    <div class="col-lg-6"><div class="fw-semibold mb-1"><i class="bi bi-link-45deg"></i> Latest key links</div>
      <div class="small text-muted mb-1">Opens the newest unused key of an edition. Private — anyone with the link sees the key.</div>
      <?php foreach (['professional', 'enterprise'] as $ed): ?>
        <div class="input-group input-group-sm mb-1"><span class="input-group-text" style="min-width:104px"><?= e(edition_label($ed)) ?></span><input class="form-control lk-url" value="<?= e($latest($ed)) ?>" readonly>
          <button class="btn btn-outline-secondary" type="button" data-copy="<?= e($latest($ed)) ?>" title="Copy"><i class="bi bi-clipboard"></i></button>
          <a class="btn btn-outline-secondary" href="<?= e($latest($ed)) ?>" target="_blank" title="Open"><i class="bi bi-box-arrow-up-right"></i></a></div>
      <?php endforeach; ?>
      <form method="post" class="d-inline" onsubmit="return confirm('Make new links? The old links stop working.')"><?= csrf_field() ?><input type="hidden" name="action" value="link_secret">
        <button class="btn btn-link btn-sm p-0"><i class="bi bi-arrow-repeat"></i> Make new links</button></form></div>
  </div>
</div></div>

<?php if ($convos): ?>
<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><strong><i class="bi bi-chat-dots"></i> Messages from customers</strong>
  <span class="small text-muted">Newest and unread first</span></div>
  <div class="list-group list-group-flush">
  <?php foreach ($convos as $c): $t = $threads[$c['id']]; ?>
    <button type="button" class="list-group-item list-group-item-action d-flex align-items-center gap-3" data-chat-key="<?= $c['id'] ?>"
            data-chat-title="<?= e(($c['used_company'] ?: $c['for_name'] ?: 'Customer') . ' · ' . $c['licence_key']) ?>">
      <span class="flex-grow-1 text-start"><strong><?= e($c['used_company'] ?: $c['for_name'] ?: 'Customer') ?></strong> <?= $stBadge[$c['status']] ?>
        <br><small class="text-muted"><?= e($c['licence_key']) ?> · <?= (int) $t['n'] ?> message<?= $t['n'] == 1 ? '' : 's' ?> · last <?= date('d-M h:i A', strtotime($t['last'])) ?><?= $c['last_seen_at'] ? ' · ' . e($ago($c['last_seen_at'])) : '' ?></small></span>
      <span class="badge bg-danger rounded-pill<?= $t['unread'] ? '' : ' d-none' ?>" data-unread="<?= $c['id'] ?>"><?= (int) $t['unread'] ?></span>
      <i class="bi bi-chevron-right text-muted"></i>
    </button>
  <?php endforeach; ?>
  </div></div>
<?php endif; ?>

<form class="row g-2 align-items-end mb-2 d-print-none">
  <div class="col-auto"><label class="form-label">Edition</label><select class="form-select" name="ed"><option value="">All</option>
    <?php foreach (['professional', 'enterprise'] as $ed): ?><option value="<?= $ed ?>" <?= $fEd === $ed ? 'selected' : '' ?>><?= e(edition_label($ed)) ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><label class="form-label">Status</label><select class="form-select" name="st"><option value="">All</option>
    <?php foreach (['new' => 'Unused', 'used' => 'Used', 'revoked' => 'Cancelled'] as $k => $l): ?><option value="<?= $k ?>" <?= $fSt === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div class="col-auto"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= e($fQ) ?>" placeholder="key, company, GSTIN, address…" style="width:240px"></div>
  <div class="col-auto"><button class="btn btn-primary"><i class="bi bi-funnel"></i> Apply</button>
    <?php if ($fEd || $fSt || $fQ !== ''): ?><a class="btn btn-outline-secondary" href="<?= url('admin/licence/index.php') ?>" title="Clear"><i class="bi bi-x-lg"></i></a><?php endif; ?></div>
</form>

<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Key</th><th>Edition</th><th>Status</th><th>Made for</th><th>Made</th><th>Used by</th><th>Used on</th><th class="no-export"></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?><tr>
    <?php $full = licence_key_full($r['licence_key'], $r['server_addr']); ?>
    <td><span class="lk-key" title="<?= e($full) ?>"><?= e($r['licence_key']) ?>…</span> <button type="button" class="btn btn-sm btn-link p-0 ms-1" data-copy="<?= e($full) ?>" title="Copy the whole key"><i class="bi bi-clipboard"></i></button>
      <?php if ($r['server_addr']): ?><br><small class="text-muted lk-url"><?= e(preg_replace('#^https?://#', '', rtrim($r['server_addr'], '/'))) ?></small><?php endif; ?></td>
    <td><?= $edBadge($r['edition']) ?></td>
    <td><?= $stBadge[$r['status']] ?></td>
    <td><?= e($r['for_name'] ?? '') ?><?php if ($r['for_phone']): ?><br><small class="text-muted"><?= e($r['for_phone']) ?></small><?php endif; ?><?php if ($r['note']): ?><br><small class="text-muted"><?= e($r['note']) ?></small><?php endif; ?></td>
    <td class="text-nowrap small" data-sort="<?= e($r['created_at']) ?>"><?= date('d-M-Y', strtotime($r['created_at'])) ?><?php if ($r['maker']): ?><br><span class="text-muted"><?= e($r['maker']) ?></span><?php endif; ?></td>
    <td><?php if ($r['used_company'] || $r['used_install_id']): ?><strong><?= e($r['used_company'] ?: '—') ?></strong>
        <?php if ($r['used_gstin']): ?><br><small class="text-muted"><?= e($r['used_gstin']) ?></small><?php endif; ?>
        <?php if ($r['used_host']): ?><br><small class="text-muted"><?= e($r['used_host']) ?></small><?php endif; ?>
        <?php if (!empty($r['last_seen_at'])): ?><br><small class="<?= $ago($r['last_seen_at']) === 'online now' ? 'text-success' : 'text-muted' ?>"><i class="bi bi-broadcast"></i> <?= e($ago($r['last_seen_at'])) ?></small><?php endif; ?>
        <?php if ($r['status'] === 'revoked' && !empty($r['revoked_reason'])): ?><br><small class="text-danger"><i class="bi bi-slash-circle"></i> <?= e($r['revoked_reason']) ?></small><?php endif; ?>
      <?php endif; ?>
      <?php if ($r['last_try_at']): ?><br><small class="text-danger" title="Last refused try"><i class="bi bi-exclamation-triangle"></i> <?= e($r['last_try_company'] ?: 'someone') ?> tried · <?= date('d-M h:i A', strtotime($r['last_try_at'])) ?></small><?php endif; ?></td>
    <td class="text-nowrap small" data-sort="<?= e($r['used_at'] ?? '') ?>"><?= $r['used_at'] ? date('d-M-Y h:i A', strtotime($r['used_at'])) : '' ?></td>
    <td class="text-end text-nowrap">
      <?php if ($chatReady && $r['used_install_id']): $tu = (int) ($threads[$r['id']]['unread'] ?? 0); ?>
        <button type="button" class="btn btn-sm btn-outline-primary position-relative" title="Messages" data-chat-key="<?= $r['id'] ?>"
                data-chat-title="<?= e(($r['used_company'] ?: 'Customer') . ' · ' . $r['licence_key']) ?>"><i class="bi bi-chat-dots"></i>
          <span class="lic-msg-badge<?= $tu ? '' : ' d-none' ?>" data-unread="<?= $r['id'] ?>"><?= $tu ?></span></button>
      <?php endif; ?>
      <?php if ($r['status'] === 'new' || $r['status'] === 'used'): ?>
        <form method="post" class="d-inline" data-revoke="<?= $r['status'] ?>" data-reason="<?= $chatReady ? '1' : '' ?>" data-company="<?= e($r['used_company'] ?? '') ?>"><?= csrf_field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= $r['id'] ?>"><input type="hidden" name="reason" value="">
          <button class="btn btn-sm btn-outline-warning" title="Cancel key"><i class="bi bi-slash-circle"></i></button></form>
      <?php elseif ($r['status'] === 'revoked'): ?>
        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button class="btn btn-sm btn-outline-success" title="Restore key"><i class="bi bi-arrow-counterclockwise"></i></button></form>
      <?php endif; ?>
      <?php if ($r['status'] !== 'used'): ?>
        <form method="post" class="d-inline" onsubmit="return confirm('Delete this key for good?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $r['id'] ?>">
          <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash3"></i></button></form>
      <?php endif; ?>
    </td>
  </tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4"><?= $stat['all'] ? 'No key matches.' : 'No keys yet — press <strong>New key</strong>.' ?></td></tr><?php endif; ?>
  </tbody>
</table></div></div>
<?php endif; ?>

<?php if ($chatReady): ?>
<div class="modal fade" id="lkChat" tabindex="-1" aria-labelledby="lkChatTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-fullscreen-sm-down"><div class="modal-content">
  <div class="modal-header py-2"><h5 class="modal-title" id="lkChatTitle"><i class="bi bi-chat-dots"></i> <span></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body p-2"><div id="lkChatBox"></div></div>
</div></div></div>
<script src="<?= url('assets/js/licence_chat.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/licence_chat.js') ?>"></script>
<script>
(() => {
  const CHAT = <?= json_encode(url('admin/licence/chat.php')) ?>, CSRF = <?= json_encode(csrf_token()) ?>;
  const modal = document.getElementById('lkChat');
  let chat = null;
  document.addEventListener('click', ev => {
    const b = ev.target.closest('[data-chat-key]'); if (!b) return;
    modal.querySelector('.modal-title span').textContent = b.dataset.chatTitle;
    if (chat) chat.stop();
    chat = LicenceChat(document.getElementById('lkChatBox'), { url: CHAT + '?key=' + b.dataset.chatKey, csrf: CSRF,
      emptyText: 'No messages yet. Write to this customer — they see it on their licence page.', placeholder: 'Answer the customer…' });
    document.querySelectorAll('[data-unread="' + b.dataset.chatKey + '"]').forEach(x => x.classList.add('d-none'));
    bootstrap.Modal.getOrCreateInstance(modal).show();
    modal.addEventListener('shown.bs.modal', () => modal.querySelector('textarea')?.focus(), { once: true });
  });
  modal.addEventListener('hidden.bs.modal', () => { if (chat) { chat.stop(); chat = null; } });
  // unread badges stay up to date while the page is open
  setInterval(() => {
    if (document.hidden) return;
    fetch(CHAT + '?action=threads', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(r => {
      if (!r.ok) return;
      r.threads.forEach(t => document.querySelectorAll('[data-unread="' + t.id + '"]').forEach(x => { x.textContent = t.unread; x.classList.toggle('d-none', !t.unread); }));
      const nav = document.querySelector('[data-lic-unread-nav]');
      if (nav) { nav.textContent = r.unread; nav.classList.toggle('d-none', !r.unread); }
      if (r.threads.length > document.querySelectorAll('.list-group [data-chat-key]').length && !modal.classList.contains('show')) location.reload();   // a new customer wrote
    }).catch(() => {});
  }, 10000);
})();
</script>
<?php endif; ?>
<script>
// cancelling a key: ask for the reason (shown to the customer when their key was in use)
document.querySelectorAll('form[data-revoke]').forEach(f => f.addEventListener('submit', ev => {
  if (f.dataset.revoke !== 'used') { if (!confirm('Cancel this key? It can no longer be activated.')) ev.preventDefault(); return; }
  if (!f.dataset.reason) { if (!confirm('Cancel the licence of ' + (f.dataset.company || 'this customer') + '?\nTheir copy closes within about a minute and shows its licence page.')) ev.preventDefault(); return; }
  const r = prompt('Cancel the licence of ' + (f.dataset.company || 'this customer') + '?\nTheir copy closes and shows its licence page, where they can message you.\n\nReason (the customer sees it — optional):', '');
  if (r === null) { ev.preventDefault(); return; }
  f.querySelector('[name=reason]').value = r;
}));
document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', () => {
  const done = () => { const h = b.innerHTML; b.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => b.innerHTML = h, 1200); };
  if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(b.dataset.copy).then(done);
  else { const t = document.createElement('textarea'); t.value = b.dataset.copy; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (e) {} t.remove(); }
}));
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
