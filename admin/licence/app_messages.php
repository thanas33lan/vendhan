<?php
/**
 * App Messages — the owner (licence manager on the licence server): every company with its app users (online / last
 * seen), and a message to companies — text, a photo or a file (includes/owner_messages.php). The owner never picks a
 * single user: a company message goes to the company's admins; a main message and an app update reach every user.
 * Each company's admin sends to its own users from admin/messages.
 * Drafts: notices made by themselves (a new app release found on the download place, or tools/release_notice.php
 * after a deploy) wait at the top — edit, Approve & send, or Delete. Nothing automatic goes out without the owner.
 * Shops report their users when they sync (once a minute while in use, or at once after "Refresh shops").
 */
$PAGE_TITLE = 'App Messages';
$NAV = 'app_messages';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/owner_messages.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">App Messages</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
if (!owner_ready() || !appmsg_ready()) {
    echo '<div class="alert alert-warning">This page needs the database update (V054).</div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}

owner_release_check();   // a new app on the download place → its "is ready" draft (at most every 30 minutes)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'draft_delete') {
        owner_draft_delete((int) post('id'));
        flash('Draft deleted — nothing was sent.');
        redirect('admin/licence/app_messages.php');
    }
    if (post('action') === 'draft_send') {
        @set_time_limit(180);
        try {
            $kind = (string) post('kind');
            $shopIds = post('to_all') ? owner_all_shop_ids() : array_map('intval', array_filter((array) ($_POST['to'] ?? []), 'is_numeric'));
            $reached = owner_draft_approve((int) post('id'), (string) post('title'), (string) post('body'), $kind === 'update' ? 'update' : 'message',
                                           $shopIds, $kind === 'company' ? 'admins' : 'all', appmsg_file_from_upload($_FILES['file'] ?? null));
            $n = count($shopIds);
            flash("Approved and sent to $n compan" . ($n === 1 ? 'y' : 'ies') . " — $reached took it at once; the others get it when they come online.");
            redirect('admin/licence/app_messages.php?status=' . (int) post('id'));
        } catch (RuntimeException $e) {
            flash($e->getMessage(), 'danger');
            redirect('admin/licence/app_messages.php');
        }
    }
    if (post('action') === 'refresh') {
        @set_time_limit(120);
        $n = owner_poke();
        flash("Asked the shops to report — $n answered now. The list below is what they reported.");
        redirect('admin/licence/app_messages.php');
    }
    if (post('action') === 'send') {
        @set_time_limit(180);
        try {
            $file = appmsg_file_from_upload($_FILES['file'] ?? null);
            // to[] = companies (support thread ids; 0 = this site). kind: company = its admins · main = every user · update = every user
            $shopIds = array_map('intval', array_filter((array) ($_POST['to'] ?? []), 'is_numeric'));
            $kind = (string) post('kind');
            [$id, $reached] = owner_send((string) post('title'), (string) post('body'), $file, $shopIds, $kind === 'company' ? 'admins' : 'all',
                                         (int) $U['id'], $kind === 'update' ? 'update' : 'message');
            $shopsN = count($shopIds); $away = count(array_filter($shopIds));
            flash("Sent to $shopsN compan" . ($shopsN === 1 ? 'y' : 'ies') . ($away ? " — $reached took it at once; the others get it when they come online." : '.'));
            redirect('admin/licence/app_messages.php?status=' . $id);
        } catch (RuntimeException $e) {
            flash($e->getMessage(), 'danger');
        }
    }
}

$shops = owner_shops();
$ago = function (?int $s): string {
    if ($s === null) return 'never';
    $m = intdiv($s, 60);
    return $m < 2 ? 'just now' : ($m < 60 ? "$m min ago" : ($m < 1440 ? intdiv($m, 60) . ' h ago' : intdiv($m, 1440) . ' d ago'));
};
$when = fn(?string $t) => $t ? date('d-M h:i A', strtotime($t)) : '';
$online = 0; $apps = 0;
foreach ($shops as $s) foreach ($s['users'] as $u) { $online += $u['online'] ? 1 : 0; $apps += $u['has_app'] ? 1 : 0; }
?>
<style>
.shop-box { border:1px solid var(--bs-border-color); border-radius:.6rem; margin-bottom:.6rem; }
.shop-box > .head { display:flex; gap:.5rem; align-items:center; padding:.55rem .75rem; background: rgba(var(--bs-primary-rgb), .05); border-radius:.6rem .6rem 0 0; }
.shop-box .u { display:flex; gap:.5rem; align-items:center; padding:.3rem .75rem .3rem 2.4rem; border-top:1px solid var(--bs-border-color); }
.shop-box details > summary { padding:.3rem .75rem .3rem 2.4rem; cursor:pointer; color: var(--bs-secondary-color); font-size:.85rem; }
.dot { display:inline-block; width:.55rem; height:.55rem; border-radius:50%; background:#adb5bd; margin-right:.3rem; }
.dot.on { background:#16a34a; box-shadow:0 0 0 3px rgba(22,163,74,.18); }
.who-scroll { max-height: 70vh; overflow:auto; }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-broadcast"></i> App Messages <span class="text-muted fs-6">· <?= count($shops) ?> shops · <?= $apps ?> with the app · <span class="text-success"><?= $online ?> online now</span></span></h4>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="refresh"><button class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-repeat"></i> Refresh shops</button></form>
</div>
<?php if (!fcm_ready()): ?><div class="alert alert-warning small">Phone notifications are not set up on this site (FIREBASE_SA_FILE). Messages still arrive when the app or website is opened.</div><?php endif; ?>

<?php foreach (owner_drafts() as $d): ?>
<form method="post" enctype="multipart/form-data" class="card mb-3 border-warning draft-card">
  <?= csrf_field() ?><input type="hidden" name="action" value="draft_send"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
  <div class="card-header bg-warning-subtle d-flex flex-wrap gap-2 align-items-center">
    <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split"></i> Waiting for your approval</span>
    <b><?= str_starts_with((string) $d['source'], 'release:') ? 'New app release' : (str_starts_with((string) $d['source'], 'deploy:') ? 'Website update' : 'Automatic notice') ?></b>
    <span class="small text-muted ms-auto">made <?= e($when($d['created_at'])) ?> · nothing is sent until you approve</span>
  </div>
  <div class="card-body row g-3">
    <div class="col-lg-7">
      <label class="form-label">Title</label><input class="form-control mb-2" name="title" maxlength="150" value="<?= e((string) $d['title']) ?>">
      <label class="form-label">Message</label><textarea class="form-control mb-2" name="body" rows="7" maxlength="5000"><?= e((string) $d['body']) ?></textarea>
      <label class="form-label small">Add a photo or file <span class="text-muted">(optional, up to 8 MB)</span></label>
      <input class="form-control form-control-sm" type="file" name="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip">
    </div>
    <div class="col-lg-5">
      <b class="d-block mb-1">Who in the company sees it</b>
      <label class="d-block"><input type="radio" name="kind" value="company" <?= $d['kind'] !== 'update' && $d['audience'] === 'admins' ? 'checked' : '' ?>> Message to the company <span class="small text-muted">— admins</span></label>
      <label class="d-block"><input type="radio" name="kind" value="main" <?= $d['kind'] !== 'update' && $d['audience'] !== 'admins' ? 'checked' : '' ?>> Main message <span class="small text-muted">— every user</span></label>
      <label class="d-block mb-3"><input type="radio" name="kind" value="update" <?= $d['kind'] === 'update' ? 'checked' : '' ?>> App update notice <span class="small text-muted">— every user</span></label>
      <b class="d-block mb-1">Companies</b>
      <label class="d-block"><input type="checkbox" name="to_all" value="1" checked class="to-all"> All companies (<?= count($shops) ?>)</label>
      <details class="small mt-1"><summary>Only some companies…</summary>
        <div class="mt-1" style="max-height:180px;overflow:auto"><?php foreach ($shops as $s): ?>
          <label class="d-block"><input type="checkbox" name="to[]" value="<?= $s['id'] ?>" class="to-one"> <?= e($s['company']) ?></label><?php endforeach; ?></div>
      </details>
      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-success"><i class="bi bi-send-check"></i> Approve &amp; send</button>
        <button class="btn btn-outline-danger" name="action" value="draft_delete" formnovalidate onclick="return confirm('Delete this draft? Nothing will be sent.')"><i class="bi bi-trash"></i> Delete</button>
      </div>
    </div>
  </div>
</form>
<?php endforeach; ?>

<?php if ($st = (int) get('status')): ?>
<div class="card mb-3"><div class="card-body">
  <h6>Who got message #<?= $st ?></h6>
  <table class="table table-sm mb-0"><thead><tr><th>Shop</th><th>User</th><th>Delivered</th><th>Read</th></tr></thead><tbody>
  <?php foreach (owner_status($st) as $r): ?><tr><td><?= e($r['shop']) ?></td><td><?= e($r['name']) ?></td>
    <td><?= $r['delivered_at'] ? '✓ ' . e($when($r['delivered_at'])) : '<span class="text-muted">—</span>' ?></td>
    <td><?= $r['read_at'] ? '<span class="text-success">✓✓ ' . e($when($r['read_at'])) . '</span>' : '<span class="text-muted">—</span>' ?></td></tr><?php endforeach; ?>
  </tbody></table>
</div></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="row g-3">
  <?= csrf_field() ?><input type="hidden" name="action" value="send">
  <div class="col-xl-6"><div class="card h-100"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-2"><b>To</b>
      <span><a href="#" id="selAll" class="small me-2">All shops</a><a href="#" id="selNone" class="small">None</a></span></div>
    <div class="who-scroll">
    <?php foreach ($shops as $s): ?>
      <?php $on = count(array_filter($s['users'], fn($u) => $u['online'])); ?>
      <div class="shop-box"><label class="head">
        <input class="form-check-input m-0 shop" type="checkbox" name="to[]" value="<?= $s['id'] ?>">
        <span class="flex-grow-1"><b><?= e($s['company']) ?></b> <span class="small text-muted"><?= e(preg_replace('#^https?://#', '', $s['app_url'])) ?></span>
          <span class="d-block small text-muted"><?= count($s['users']) ?> user<?= count($s['users']) === 1 ? '' : 's' ?><?= $on ? ' · <span class="text-success">' . $on . ' online</span>' : '' ?><?= $s['id'] ? ' · reported ' . e($ago($s['reported'])) : '' ?></span></span></label>
        <?php if ($s['users']): ?><details><summary>Users and who is online</summary>
        <?php foreach ($s['users'] as $u): ?>
          <div class="u"><span class="flex-grow-1"><?= e($u['name']) ?> <span class="small text-muted"><?= e($u['role']) ?></span></span>
            <span class="small <?= $u['online'] ? 'text-success' : 'text-muted' ?>"><span class="dot <?= $u['online'] ? 'on' : '' ?>"></span><?= e($u['presence']) ?><?= $u['has_app'] && !$u['push_on'] ? ' · 🔕' : '' ?><?= $u['app_version'] ? ' · ' . e($u['app_version']) : '' ?></span></div>
        <?php endforeach; ?></details><?php endif; ?>
      </div>
    <?php endforeach; ?>
    </div>
    <p class="small text-muted mt-2 mb-0">Tick the companies. Each company's admin sends to its own users from their Messages page. 🔕 = the phone does not allow notifications.</p>
  </div></div></div>
  <div class="col-xl-6"><div class="card h-100"><div class="card-body">
    <b class="d-block mb-1">Who in the company sees it</b>
    <div class="mb-3">
      <label class="d-block"><input type="radio" name="kind" value="company" checked> Message to the company <span class="small text-muted">— its admins only</span></label>
      <label class="d-block"><input type="radio" name="kind" value="main"> Main message <span class="small text-muted">— every user, on the app and the website</span></label>
      <label class="d-block"><input type="radio" name="kind" value="update"> App update notice <span class="small text-muted">— every user</span></label>
    </div>
    <label class="form-label">Title</label><input class="form-control mb-3" name="title" maxlength="150" placeholder="e.g. New in Billora 1.28">
    <label class="form-label">Message</label><textarea class="form-control mb-3" name="body" rows="7" maxlength="5000"></textarea>
    <label class="form-label">Photo or file <span class="small text-muted">(up to 8 MB)</span></label>
    <input class="form-control mb-3" type="file" name="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip">
    <button class="btn btn-primary"><i class="bi bi-send"></i> Send</button>
  </div></div></div>
</form>

<div class="card mt-3"><div class="card-body p-0"><table class="table mb-0 align-middle"><thead><tr><th>Sent</th><th>Message</th><th class="text-center">Shops</th><th class="text-center">✓ Delivered</th><th class="text-center">✓✓ Read</th></tr></thead><tbody>
<?php $rows = owner_sent(50); if (!$rows): ?><tr><td colspan="5" class="text-center text-muted p-4">Nothing sent yet.</td></tr><?php endif; ?>
<?php foreach ($rows as $r): ?>
  <tr><td class="small"><?= e($when($r['created_at'])) ?></td>
    <td><a href="?status=<?= $r['id'] ?>"><?= e($r['title'] ?: mb_strimwidth((string) $r['body'], 0, 60, '…') ?: ($r['file_name'] ?: 'Message')) ?></a><?= $r['kind'] === 'update' ? ' <span class="badge bg-info">update</span>' : '' ?><?= $r['file_name'] ? ' <i class="bi bi-paperclip text-muted"></i>' : '' ?></td>
    <td class="text-center"><?= $r['fetched'] ?>/<?= $r['shops'] ?><?= $r['local_users'] ? ' + this site' : '' ?></td>
    <td class="text-center"><?= $r['delivered'] ?></td><td class="text-center text-success"><?= $r['seen'] ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const all = () => [...document.querySelectorAll('input.shop')];
  document.getElementById('selAll').onclick = e => { e.preventDefault(); all().forEach(b => b.checked = true); };
  document.getElementById('selNone').onclick = e => { e.preventDefault(); all().forEach(b => b.checked = false); };
  // a draft: ticking single companies turns "All companies" off, and back
  document.querySelectorAll('.draft-card').forEach(f => {
    const allBox = f.querySelector('.to-all'), ones = [...f.querySelectorAll('.to-one')];
    ones.forEach(b => b.onchange = () => { allBox.checked = !ones.some(x => x.checked); });
    allBox.onchange = () => { if (allBox.checked) ones.forEach(x => x.checked = false); };
  });
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
