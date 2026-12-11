<?php
/**
 * Messages (V054, includes/app_messages.php): the bell in the top bar opens this page.
 *   Inbox  messages to me — from the shop's admin or from the software provider (Billora); the same ones the app shows.
 *   Send   (privilege messages.send) text, a photo or a file to the shop's users, with who is online on the app.
 *   Sent   what this shop sent, with ✓ delivered and ✓✓ read per person.
 * On the licence server the owner also has "All shops" (admin/licence/app_messages.php).
 */
$PAGE_TITLE = 'Messages';
$NAV = 'messages';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/app_messages.php';

if (!appmsg_ready()) {
    echo '<div class="alert alert-warning">Messages need the database update (V054). Ask the administrator to run the update.</div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
$me = (int) $U['id'];
$canSend = can('messages.send') && edition_has('app_messages');
$tab = in_array(get('tab'), ['inbox', 'send', 'sent'], true) && ($canSend || get('tab') === 'inbox') ? get('tab') : 'inbox';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'read_all') {   // Inbox → Mark all as read
    check_csrf();
    $n = appmsg_mark_all_read($me);
    flash($n ? ($n === 1 ? '1 message marked as read.' : $n . ' messages marked as read.') : 'All messages were already read.');
    redirect('admin/messages/index.php?tab=inbox');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'send' && $canSend) {
    try {
        $file = appmsg_file_from_upload($_FILES['file'] ?? null);
        $to = array_map('intval', (array) ($_POST['to'] ?? []));
        $ok = array_column(all("SELECT id FROM users WHERE active = 1"), 'id');
        $to = array_values(array_intersect($to, array_map('intval', $ok)));
        $id = appmsg_create((string) post('title'), (string) post('body'), $file, $to, ['by' => $me, 'name' => (string) ($U['name'] ?: $U['username'])]);
        flash('Message sent to ' . count($to) . ' user' . (count($to) === 1 ? '' : 's') . (fcm_ready() ? '' : ' — they see it when they open the app or the website (phone notifications are not set up on this site).'));
        redirect('admin/messages/index.php?tab=sent&status=' . $id);
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'danger');
        $tab = 'send';
    }
}

$open = (int) get('id');
$msg = $open ? appmsg_get($open, $me) : null;
if ($msg) appmsg_mark_read($open, $me);
$when = fn(string $t) => date('d-M-y h:i A', strtotime($t));
?>
<style>
.msg-row { display:flex; gap:.75rem; align-items:flex-start; padding:.75rem 1rem; border-bottom:1px solid var(--bs-border-color); color:inherit; text-decoration:none; }
.msg-row:hover { background: rgba(var(--bs-primary-rgb), .05); }
.msg-row.unread .msg-t { font-weight:700; }
.msg-ico { width:38px; height:38px; border-radius:50%; display:grid; place-items:center; background: rgba(var(--bs-primary-rgb), .12); color: var(--bs-primary); flex:none; }
.msg-pic { padding:0; overflow:hidden; background:#000; } .msg-pic img { width:100%; height:100%; object-fit:cover; display:block; } .msg-app { border-radius:10px; }
.msg-upd { background:#dcfce7; color:#16a34a; }
.msg-let { font-weight:700; color:#fff; background: linear-gradient(135deg, var(--bs-primary), #7c3aed); }
.msg-body { white-space: pre-wrap; }
.msg-photo { max-width:100%; max-height:70vh; border-radius:.5rem; cursor: zoom-in; }
.who-list { max-height: 420px; overflow:auto; }
.dot { display:inline-block; width:.55rem; height:.55rem; border-radius:50%; background:#adb5bd; margin-right:.3rem; }
.dot.on { background:#16a34a; box-shadow:0 0 0 3px rgba(22,163,74,.18); }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-bell"></i> Messages</h4>
  <?php if (licence_manager_allowed()): ?><a class="btn btn-outline-primary btn-sm" href="<?= url('admin/licence/app_messages.php') ?>"><i class="bi bi-broadcast"></i> All shops (owner)</a><?php endif; ?>
</div>
<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'inbox' ? 'active' : '' ?>" href="?tab=inbox">Inbox<?php $un = appmsg_unread($me); if ($un): ?> <span class="badge bg-danger rounded-pill"><?= $un ?></span><?php endif; ?></a></li>
  <?php if ($canSend): ?>
  <li class="nav-item"><a class="nav-link <?= $tab === 'send' ? 'active' : '' ?>" href="?tab=send">Send</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'sent' ? 'active' : '' ?>" href="?tab=sent">Sent</a></li>
  <?php endif; ?>
</ul>

<?php if ($tab === 'inbox'): ?>
  <?php if ($msg): ?>
  <div class="card mb-3"><div class="card-body">
    <a href="?tab=inbox" class="small"><i class="bi bi-arrow-left"></i> All messages</a>
    <h5 class="mt-2 mb-1"><?= e($msg['title'] ?: ($msg['kind'] === 'update' ? 'App update' : 'Message')) ?></h5>
    <div class="small text-muted mb-3">From <?= e($msg['from']) ?> · <?= e($when($msg['at'])) ?></div>
    <?php if ($msg['kind'] === 'update'): ?><img class="msg-photo mb-3" src="<?= url('assets/img/og-billora.jpg') ?>" alt="Billora"><?php endif; ?>
    <?php if ($msg['body'] !== ''): ?><div class="msg-body mb-3"><?= e($msg['body']) ?></div><?php endif; ?>
    <?php if ($msg['kind'] === 'update'): /* an app update notice: the one download place (the app's own Update button does the same) */ ?>
      <a class="btn btn-primary mb-3" href="<?= e(app_apk_url() ?? 'https://codewemedia.com/downloads/billora') ?>" target="_blank" rel="noopener"><i class="bi bi-android2"></i> Download the new app</a>
    <?php endif; ?>
    <?php if ($msg['file']): $fu = url('admin/messages/file.php?id=' . $msg['id']); ?>
      <?php if ($msg['file']['image']): ?><a href="<?= e($fu) ?>" target="_blank"><img class="msg-photo" src="<?= e($fu) ?>" alt="Photo"></a>
      <div class="mt-2"><a class="btn btn-sm btn-outline-secondary" href="<?= e($fu . '&dl=1') ?>"><i class="bi bi-download"></i> Save photo</a></div>
      <?php else: ?>
      <div class="d-flex align-items-center gap-2 p-2 border rounded"><i class="bi bi-file-earmark-text fs-3"></i>
        <div class="flex-grow-1"><b><?= e($msg['file']['name']) ?></b><div class="small text-muted"><?= round($msg['file']['size'] / 1024) ?> KB</div></div>
        <a class="btn btn-sm btn-primary" href="<?= e($fu) ?>" target="_blank">Open</a><a class="btn btn-sm btn-outline-secondary" href="<?= e($fu . '&dl=1') ?>">Save</a></div>
      <?php endif; ?>
    <?php endif; ?>
  </div></div>
  <?php endif; ?>
  <?php if (appmsg_unread($me) > 0): ?>
  <form method="post" class="d-flex justify-content-end mb-2"><?= csrf_field() ?><input type="hidden" name="action" value="read_all">
    <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-check2-all"></i> Mark all as read</button></form>
  <?php endif; ?>
  <div class="card"><div class="card-body p-0">
    <?php $rows = appmsg_inbox($me, 100); if (!$rows): ?>
      <div class="text-center text-muted p-5"><i class="bi bi-bell-slash fs-1"></i><p class="mt-2 mb-0">No messages yet.</p></div>
    <?php endif; foreach ($rows as $r): ?>
      <a class="msg-row <?= $r['read'] ? '' : 'unread' ?>" href="?tab=inbox&id=<?= $r['id'] ?>">
        <?php /* an app update: the update sign; every other message: the message sign (same as the app) */ ?>
        <?php if ($r['kind'] === 'update'): ?><span class="msg-ico msg-upd"><i class="bi bi-download"></i></span>
        <?php else: ?><span class="msg-ico"><i class="bi bi-chat-dots"></i></span><?php endif; ?>
        <span class="flex-grow-1 min-w-0"><span class="msg-t d-block"><?= e($r['title'] ?: mb_strimwidth($r['body'], 0, 60, '…') ?: ($r['file']['name'] ?? 'Message')) ?></span>
          <span class="small text-muted d-block text-truncate"><?= e($r['from']) ?> · <?= e($when($r['at'])) ?><?= $r['title'] && $r['body'] ? ' · ' . e(mb_strimwidth($r['body'], 0, 80, '…')) : '' ?></span></span>
        <?php if (!$r['read']): ?><span class="badge bg-primary">New</span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div></div>

<?php elseif ($tab === 'send'): $users = appmsg_users(); ?>
  <form method="post" enctype="multipart/form-data" class="row g-3">
    <?= csrf_field() ?><input type="hidden" name="action" value="send">
    <div class="col-lg-5"><div class="card h-100"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center mb-2"><b>To</b>
        <span><a href="#" id="selApp" class="small me-2">App users</a><a href="#" id="selAll" class="small me-2">All</a><a href="#" id="selNone" class="small">None</a></span></div>
      <div class="who-list">
      <?php foreach ($users as $u): $pr = appmsg_presence($u); ?>
        <label class="d-flex align-items-center gap-2 py-2 border-bottom">
          <input class="form-check-input m-0 to" type="checkbox" name="to[]" value="<?= $u['id'] ?>" data-app="<?= $u['has_app'] ? 1 : 0 ?>" <?= $u['id'] === $me ? '' : 'checked' ?>>
          <span class="flex-grow-1"><b><?= e($u['name']) ?></b> <span class="small text-muted"><?= e($u['role']) ?></span>
            <span class="d-block small <?= $u['online'] ? 'text-success' : 'text-muted' ?>"><span class="dot <?= $u['online'] ? 'on' : '' ?>"></span><?= e($pr) ?>
              <?= $u['has_app'] && !$u['push_on'] ? ' · <span class="text-warning-emphasis">notifications off</span>' : '' ?><?= $u['app_version'] ? ' · app ' . e($u['app_version']) : '' ?></span></span>
        </label>
      <?php endforeach; ?>
      </div>
      <p class="small text-muted mt-2 mb-0">Online = the app was open in the last 2 minutes. Everyone also sees it under the bell on the website.</p>
    </div></div></div>
    <div class="col-lg-7"><div class="card h-100"><div class="card-body">
      <label class="form-label">Title <span class="text-muted small">(optional)</span></label>
      <input class="form-control mb-3" name="title" maxlength="150" value="<?= e(post('title')) ?>" placeholder="e.g. Stock count on Sunday">
      <label class="form-label">Message</label>
      <textarea class="form-control mb-3" name="body" rows="6" maxlength="5000" placeholder="Write your message"><?= e(post('body')) ?></textarea>
      <label class="form-label">Photo or file <span class="text-muted small">(optional — photo, PDF, Word, Excel; up to 8 MB)</span></label>
      <input class="form-control mb-3" type="file" name="file" accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip">
      <?php if (!fcm_ready()): ?><div class="alert alert-light small">Phone notifications are not set up on this site yet — the app shows the message when it is opened.</div><?php endif; ?>
      <button class="btn btn-primary"><i class="bi bi-send"></i> Send</button>
    </div></div></div>
  </form>
  <script>
  document.addEventListener('DOMContentLoaded', () => {
    const boxes = () => [...document.querySelectorAll('input.to')];
    const set = f => e => { e.preventDefault(); boxes().forEach(b => b.checked = f(b)); };
    document.getElementById('selAll').onclick = set(() => true);
    document.getElementById('selNone').onclick = set(() => false);
    document.getElementById('selApp').onclick = set(b => b.dataset.app === '1');
  });
  </script>

<?php else: $st = (int) get('status'); ?>
  <?php if ($st): $rows = appmsg_status($st); ?>
  <div class="card mb-3"><div class="card-body">
    <h6 class="mb-2">Who got message #<?= $st ?></h6>
    <table class="table table-sm mb-0"><thead><tr><th>User</th><th>Phone notified</th><th>Delivered</th><th>Read</th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?= e($r['name']) ?></td>
      <td><?= $r['pushed_at'] ? e($when($r['pushed_at'])) : '<span class="text-muted">—</span>' ?></td>
      <td><?= $r['delivered_at'] ? '✓ ' . e($when($r['delivered_at'])) : '<span class="text-muted">not yet</span>' ?></td>
      <td><?= $r['read_at'] ? '<span class="text-success">✓✓ ' . e($when($r['read_at'])) . '</span>' : '<span class="text-muted">not yet</span>' ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </div></div>
  <?php endif; ?>
  <div class="card"><div class="card-body p-0"><table class="table mb-0 align-middle"><thead><tr><th>Message</th><th>Sent</th><th class="text-center">To</th><th class="text-center">✓ Delivered</th><th class="text-center">✓✓ Read</th></tr></thead><tbody>
  <?php $rows = appmsg_sent(100); if (!$rows): ?><tr><td colspan="5" class="text-center text-muted p-4">Nothing sent yet.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr><td><a href="?tab=sent&status=<?= $r['id'] ?>"><?= e($r['title'] ?: mb_strimwidth((string) $r['body'], 0, 60, '…') ?: ($r['file_name'] ?: 'Message')) ?></a><?= $r['file_name'] ? ' <i class="bi bi-paperclip text-muted"></i>' : '' ?>
      <div class="small text-muted"><?= e($r['sender'] ?? '') ?></div></td>
      <td class="small"><?= e($when($r['created_at'])) ?></td><td class="text-center"><?= (int) $r['n'] ?></td>
      <td class="text-center"><?= (int) $r['delivered'] ?></td><td class="text-center text-success"><?= (int) $r['seen'] ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
