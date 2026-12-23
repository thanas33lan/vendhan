<?php
/**
 * Support Inbox — licence server only, for the licence manager login. Every customer copy (all editions, also Demo)
 * can message the software provider from its chat button; the conversations land here. Left: shops (unread first in
 * time order, search, unread filter); right: the conversation with the shop's details. New messages also pop up on
 * every page (assets/js/support.js); replies reach the shop within seconds (licence_notify.php).
 */
$PAGE_TITLE = 'Support Inbox';
$NAV = 'support';
require_once __DIR__ . '/../../includes/header.php';

if (!licence_manager_allowed()) {
    http_response_code(403);
    echo '<div class="no-access card mx-auto my-4"><div class="card-body text-center p-4 p-md-5"><div class="na-ico"><i class="bi bi-shield-lock"></i></div>'
       . '<h4 class="mt-3 mb-1">Support Inbox</h4><p class="text-muted mb-0">Only the <strong>' . e(LICENCE_ADMIN_USER) . '</strong> login on the licence server can open this page.</p></div></div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
if (!support_ready()): ?>
  <div class="alert alert-warning"><i class="bi bi-database-exclamation"></i> The Support Inbox needs a database update: run <code>php tools/migrate.php</code> on this server, then open this page again.</div>
<?php require __DIR__ . '/../../includes/footer.php'; exit; endif;
$open = (int) get('thread') ?: (get('key') ? support_thread_for_key((int) get('key')) : 0);   // ?key= from the Licence Keys page
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0">Support Inbox</h4><div class="small text-muted">Messages from every shop using the software — Demo, Professional and Enterprise</div></div>
  <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="supNotifyBtn"><i class="bi bi-bell"></i> Turn on desktop alerts</button>
</div>

<div class="inbox<?= $open ? ' has-open' : '' ?>" id="inbox">
  <aside class="inbox-side">
    <div class="inbox-tools">
      <div class="inbox-search"><i class="bi bi-search"></i><input type="search" id="inboxQ" placeholder="Search shop, phone, key…" aria-label="Search conversations"></div>
      <div class="inbox-tabs" role="tablist">
        <button type="button" class="active" data-filter="all">All</button>
        <button type="button" data-filter="needs">Needs you <span class="inbox-tab-n" id="inboxNeedsN"></span></button>
        <button type="button" data-filter="unread">Unread <span class="inbox-tab-n" id="inboxUnreadN"></span></button>
      </div>
    </div>
    <div class="inbox-list" id="inboxList" role="list"><div class="inbox-empty"><span class="spinner-border spinner-border-sm"></span> Loading…</div></div>
  </aside>
  <section class="inbox-main">
    <div class="inbox-none" id="inboxNone">
      <div class="inbox-none-ico"><i class="bi bi-chat-square-heart"></i></div>
      <h5 class="mb-1">Pick a conversation</h5>
      <p class="text-muted small mb-0">When a shop writes, it shows up on the left — with a sound and a notice on any page you have open.</p>
    </div>
    <div class="inbox-conv d-none" id="inboxConv">
      <header class="inbox-head">
        <button type="button" class="btn btn-light btn-sm inbox-back" id="inboxBack" aria-label="Back to the list"><i class="bi bi-arrow-left"></i></button>
        <span class="inbox-avatar" id="convAvatar"></span>
        <div class="inbox-who"><div class="inbox-name"><strong id="convName"></strong> <span id="convEd"></span></div><div class="inbox-meta" id="convMeta"></div></div>
        <div class="inbox-acts" id="convActs"></div>
      </header>
      <div class="inbox-chat" id="convChat"></div>
    </div>
  </section>
</div>

<script src="<?= url('assets/js/licence_chat.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/licence_chat.js') ?>"></script>
<script>
(() => {
  const CHAT = <?= json_encode(url('admin/licence/chat.php')) ?>, CSRF = <?= json_encode(csrf_token()) ?>, KEYS = <?= json_encode(url('admin/licence/index.php')) ?>;
  const ED = { demo: ['Demo', 'ed-b-demo'], professional: ['Professional', 'ed-b-pro'], enterprise: ['Enterprise', 'ed-b-ent'], premium: ['Premium', 'ed-b-prm'] };
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const initials = s => (String(s).match(/\b\w/g) || ['?']).slice(0, 2).join('').toUpperCase();
  const hue = s => [...String(s)].reduce((h, c) => (h * 31 + c.charCodeAt(0)) % 360, 7);
  const box = document.getElementById('inbox'), list = document.getElementById('inboxList'), q = document.getElementById('inboxQ');
  let threads = [], filter = 'all', current = <?= $open ?: 0 ?>, chat = null;

  const edBadge = ed => { const [l, c] = ED[ed] || ED.demo; return '<span class="ed-b ' + c + '">' + l + '</span>'; };
  const avatar = t => '<span class="inbox-avatar" style="--h:' + hue(t.company) + '">' + esc(initials(t.company)) + (t.online ? '<i class="dot" title="Online"></i>' : '') + '</span>';

  function renderList() {
    const s = q.value.trim().toLowerCase();
    const rows = threads.filter(t => (filter === 'all' || (filter === 'needs' ? t.needs : t.unread)) && (!s || [t.company, t.contact, t.phone, t.key, t.site].join(' ').toLowerCase().includes(s)));
    const n = threads.reduce((a, t) => a + t.unread, 0);
    document.getElementById('inboxUnreadN').textContent = n || '';
    document.getElementById('inboxNeedsN').textContent = threads.filter(t => t.needs).length || '';
    list.innerHTML = rows.length ? rows.map(t =>
      '<button type="button" role="listitem" class="inbox-item' + (t.id === current ? ' active' : '') + (t.unread ? ' unread' : '') + '" data-id="' + t.id + '">' + avatar(t) +
        '<span class="inbox-item-txt"><span class="inbox-item-top"><strong>' + esc(t.company) + '</strong><small>' + esc(t.last) + '</small></span>' +
        '<span class="inbox-item-bot"><span class="inbox-prev">' + esc(t.preview) + '</span>' + (t.unread ? '<span class="inbox-n">' + t.unread + '</span>' : '') + '</span>' +
        '<span class="inbox-item-tags">' + (t.needs ? '<span class="ed-b ed-b-off">Needs you</span>' : '') + edBadge(t.edition) + (t.key_status === 'revoked' ? '<span class="ed-b ed-b-off">Cancelled</span>' : '') + (t.contact ? '<small>' + esc(t.contact.split(' · ').pop()) + '</small>' : '') + '</span>' +
        '</span></button>').join('')
      : '<div class="inbox-empty">' + (threads.length ? 'No conversation matches.' : 'No messages yet. Shops write from the chat button in their software.') + '</div>';
  }
  function head(t) {
    const av = document.getElementById('convAvatar');
    av.style.setProperty('--h', hue(t.company)); av.innerHTML = esc(initials(t.company)) + (t.online ? '<i class="dot"></i>' : '');
    document.getElementById('convName').textContent = t.company;
    document.getElementById('convEd').innerHTML = edBadge(t.edition) + (t.key_status === 'revoked' ? ' <span class="ed-b ed-b-off">Cancelled</span>' : '');
    const meta = [];
    if (t.contact) meta.push('<i class="bi bi-person"></i> ' + esc(t.contact.split(' · ').pop()));
    if (t.phone) meta.push('<a href="tel:' + esc(t.phone.replace(/\s+/g, '')) + '"><i class="bi bi-telephone"></i> ' + esc(t.phone) + '</a>');
    meta.push(t.online ? '<span class="text-success"><i class="bi bi-circle-fill" style="font-size:.5rem"></i> online now</span>' : (t.seen ? '<span><i class="bi bi-clock"></i> seen ' + esc(t.seen) + '</span>' : ''));
    if (t.cleared) meta.push('<span class="text-warning" title="They no longer see the messages before this; you still do"><i class="bi bi-eraser"></i> shop cleared its chat ' + esc(t.cleared) + '</span>');
    document.getElementById('convMeta').innerHTML = meta.filter(Boolean).join('<span class="sep">·</span>');
    const acts = [];
    if (t.site) acts.push('<a class="btn btn-light btn-sm" href="' + esc(t.site) + '" target="_blank" rel="noopener" title="Open their site"><i class="bi bi-box-arrow-up-right"></i><span class="d-none d-lg-inline"> Site</span></a>');
    if (t.key) acts.push('<a class="btn btn-light btn-sm" href="' + KEYS + '?q=' + encodeURIComponent(t.key) + '" title="Licence key ' + esc(t.key) + '"><i class="bi bi-key"></i><span class="d-none d-lg-inline"> Key</span></a>');
    if (t.phone) acts.push('<a class="btn btn-light btn-sm" href="https://wa.me/' + esc(t.phone.replace(/\D/g, '').replace(/^(\d{10})$/, '91$1')) + '" target="_blank" rel="noopener" title="WhatsApp"><i class="bi bi-whatsapp"></i></a>');
    if (t.ai !== null) acts.push('<button type="button" class="btn btn-light btn-sm' + (t.ai ? ' text-success' : ' text-muted') + '" data-ai-thread title="' + (t.ai ? 'The AI assistant answers this shop. Click to answer it only yourself' : 'Only you answer this shop. Click to let the AI assistant answer') + '"><i class="bi bi-robot"></i> ' + (t.ai ? 'AI on' : 'AI off') + '</button>');
    acts.push('<button type="button" class="btn btn-light btn-sm text-danger" data-del-thread title="Delete this conversation for good"><i class="bi bi-trash3"></i></button>');
    document.getElementById('convActs').innerHTML = acts.join('');
  }
  function openThread(id, push = true) {
    const t = threads.find(x => x.id === id);
    if (!t) return;
    current = id; window.SUPPORT_INBOX_THREAD = id;
    document.getElementById('inboxNone').classList.add('d-none');
    document.getElementById('inboxConv').classList.remove('d-none');
    box.classList.add('has-open');
    head(t);
    if (chat) chat.stop();
    chat = LicenceChat(document.getElementById('convChat'), { url: CHAT + '?thread=' + id, csrf: CSRF,
      emptyText: 'No messages yet — write first.', placeholder: 'Reply to ' + t.company + '…' });
    t.unread = 0; renderList();
    if (push) history.replaceState(null, '', '?thread=' + id);
    setTimeout(() => document.querySelector('#convChat textarea')?.focus(), 60);
  }

  window.onSupportThreads = r => {   // assets/js/support.js polls every few seconds
    const before = JSON.stringify(threads.map(t => [t.id, t.unread, t.last, t.needs]));
    threads = r.threads;
    if (current) { const t = threads.find(x => x.id === current); if (t) { t.unread = 0; head(t); } }
    if (JSON.stringify(threads.map(t => [t.id, t.unread, t.last, t.needs])) !== before) renderList();
  };
  fetch(CHAT + '?action=threads&include=' + current, { headers: { Accept: 'application/json' } }).then(r => r.json()).then(r => {
    if (!r.ok) { list.innerHTML = '<div class="inbox-empty text-danger">' + esc(r.error || 'Could not load.') + '</div>'; return; }
    threads = r.threads; renderList();
    if (current) openThread(current, false);
  });

  // the AI assistant for this shop: on / off
  document.getElementById('convActs').addEventListener('click', ev => {
    const t = threads.find(x => x.id === current);
    if (!ev.target.closest('[data-ai-thread]') || !t) return;
    const fd = new FormData(); fd.append('action', 'ai'); fd.append('thread', current); fd.append('on', t.ai ? '0' : '1'); fd.append('_csrf', CSRF);
    fetch(CHAT, { method: 'POST', body: fd, headers: { Accept: 'application/json' } }).then(r => r.json()).then(r => {
      if (!r.ok) { alert(r.error || 'Could not change it.'); return; }
      t.ai = r.ai; head(t);
    }).catch(() => alert('Could not change it — check the connection.'));
  });
  // delete the whole conversation (every message and photo, for both sides)
  document.getElementById('convActs').addEventListener('click', ev => {
    if (!ev.target.closest('[data-del-thread]') || !current) return;
    const t = threads.find(x => x.id === current);
    if (!confirm('Delete the whole conversation with ' + (t ? t.company : 'this shop') + '?\n\nEvery message, photo and file is removed for good — for you and for the shop. This cannot be undone.')) return;
    const fd = new FormData(); fd.append('action', 'delete'); fd.append('thread', current); fd.append('_csrf', CSRF);
    fetch(CHAT, { method: 'POST', body: fd, headers: { Accept: 'application/json' } }).then(r => r.json()).then(r => {
      if (!r.ok) { alert(r.error || 'Could not delete.'); return; }
      threads = threads.filter(x => x.id !== current);
      document.getElementById('inboxBack').click();
    });
  });
  list.addEventListener('click', ev => { const b = ev.target.closest('.inbox-item'); if (b) openThread(+b.dataset.id); });
  q.addEventListener('input', renderList);
  document.querySelectorAll('[data-filter]').forEach(b => b.addEventListener('click', () => {
    filter = b.dataset.filter; document.querySelectorAll('[data-filter]').forEach(x => x.classList.toggle('active', x === b)); renderList();
  }));
  document.getElementById('inboxBack').addEventListener('click', () => {
    box.classList.remove('has-open'); current = 0; window.SUPPORT_INBOX_THREAD = 0; if (chat) { chat.stop(); chat = null; }
    document.getElementById('inboxConv').classList.add('d-none'); document.getElementById('inboxNone').classList.remove('d-none');
    history.replaceState(null, '', location.pathname); renderList();
  });

  // desktop alerts (a notice outside the browser when a shop writes while this tab is in the background)
  const nb = document.getElementById('supNotifyBtn');
  if (window.Notification && Notification.permission === 'default') {
    nb.classList.remove('d-none');
    nb.addEventListener('click', () => Notification.requestPermission().then(p => { if (p !== 'default') nb.classList.add('d-none'); }));
  }
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
