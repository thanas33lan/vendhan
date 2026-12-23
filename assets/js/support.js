/* Support chat around the app (includes/header.php sets window.SUPPORT_CFG).
 *   Customer copy (mode 'client'): a chat button on every page (bottom right) opens a panel to message the software
 *     provider (assets/js/licence_chat.js → licence_chat.php). Its badge counts unread replies; a new reply also pops
 *     up a small notice. The count comes from admin/api/licence_ping.php (asked by the page every few seconds).
 *   Licence server (mode 'server'): watches for new messages from customers on every page — badge on the Support
 *     Inbox menu item, a notice with a short sound, and a desktop notification when allowed. */
(function () {
  const cfg = window.SUPPORT_CFG;
  if (!cfg) return;
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const store = { get(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }, set(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} } };

  // ---------------------------------------------------------------- notice (toast) + sound
  // Browsers only play sound after the person has clicked / typed on the page: one audio context, unlocked by the
  // first click or key press (any page), then reused for every new-message tone.
  let actx = null;
  function unlockAudio() {
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)();
      if (actx.state === 'suspended') actx.resume();
    } catch (e) {}
  }
  ['pointerdown', 'keydown', 'touchstart'].forEach(t => document.addEventListener(t, unlockAudio, { capture: true, passive: true }));
  function beep() {
    unlockAudio();
    if (!actx || actx.state !== 'running') return;   // not allowed yet (no click on this page so far) — the notice still shows
    try {
      const t = actx.currentTime, g = actx.createGain();
      g.connect(actx.destination);
      g.gain.setValueAtTime(.0001, t);
      [[880, 0], [1320, .16]].forEach(([f, d]) => {   // two short notes: "ding-dong"
        const o = actx.createOscillator();
        o.type = 'sine'; o.frequency.setValueAtTime(f, t + d); o.connect(g); o.start(t + d); o.stop(t + d + .22);
      });
      g.gain.exponentialRampToValueAtTime(.35, t + .02); g.gain.exponentialRampToValueAtTime(.12, t + .15);
      g.gain.exponentialRampToValueAtTime(.35, t + .18); g.gain.exponentialRampToValueAtTime(.0001, t + .45);
    } catch (e) {}
  }
  function toast(title, text, onClick) {
    let wrap = document.querySelector('.sup-toasts');
    if (!wrap) { wrap = document.createElement('div'); wrap.className = 'sup-toasts'; wrap.setAttribute('aria-live', 'polite'); document.body.appendChild(wrap); }
    const t = document.createElement('button');
    t.type = 'button'; t.className = 'sup-toast';
    t.innerHTML = '<span class="sup-toast-ico"><i class="bi bi-chat-dots-fill"></i></span><span class="sup-toast-txt"><strong>' + esc(title) + '</strong><span>' + esc(text) + '</span></span><i class="bi bi-x-lg sup-toast-x" aria-label="Close"></i>';
    t.addEventListener('click', ev => { t.remove(); if (!ev.target.classList.contains('sup-toast-x') && onClick) onClick(); });
    wrap.appendChild(t);
    setTimeout(() => t.classList.add('out'), 9000);
    setTimeout(() => t.remove(), 9600);
  }
  let baseTitle = document.title, flashTimer = null;
  function flashTitle(n) {
    clearInterval(flashTimer);
    if (!n) { document.title = baseTitle; return; }
    let on = false;
    flashTimer = setInterval(() => { document.title = (on = !on) ? '(' + n + ') New message' : baseTitle; if (!document.hidden) { clearInterval(flashTimer); document.title = baseTitle; } }, 1200);
  }

  // ---------------------------------------------------------------- customer copy: chat button + panel
  if (cfg.mode === 'client') {
    const fab = document.createElement('div');
    fab.className = 'sup-fab';
    fab.innerHTML =
      '<div class="sup-panel" role="dialog" aria-label="Chat with your software provider" hidden>' +
        '<div class="sup-head"><span class="sup-avatar"><i class="bi bi-headset"></i></span>' +
          '<span class="sup-title"><strong>Support</strong><small class="sup-status"><i></i><span>Your software provider</span></small></span>' +
          '<button type="button" class="sup-clear" aria-label="Clear chat" title="Clear chat history"><i class="bi bi-trash3"></i></button>' +
          '<button type="button" class="sup-close" aria-label="Close"><i class="bi bi-chevron-down"></i></button></div>' +
        '<div class="sup-body"></div>' +
      '</div>' +
      '<button type="button" class="sup-btn" aria-label="Chat with your software provider" title="Chat with your software provider">' +
        '<i class="bi bi-chat-dots-fill"></i><span class="sup-badge d-none">0</span></button>';
    document.body.appendChild(fab);
    const panel = fab.querySelector('.sup-panel'), btn = fab.querySelector('.sup-btn'), badge = fab.querySelector('.sup-badge');
    let chat = null, unread = 0, loaded = false;

    const setUnread = n => {
      n = +n || 0;
      if (n > unread && !(panel && !panel.hidden)) {   // a new reply while the panel is closed
        beep(); flashTitle(n);
        toast('Software provider', 'New reply — tap to read', () => open());
      }
      unread = n;
      badge.textContent = n; badge.classList.toggle('d-none', !n);
      document.querySelectorAll('#licMsgNav .lic-msg-badge').forEach(b => { b.textContent = n; b.classList.toggle('d-none', !n); });
    };
    function open() {
      panel.hidden = false; fab.classList.add('open');
      if (!chat) chat = LicenceChat(fab.querySelector('.sup-body'), { url: cfg.chatUrl, csrf: cfg.csrf,
        emptyText: 'Hi! 👋 Ask anything about the software, your licence or payments. You can add a photo, paste a screenshot (Ctrl+V) or attach a PDF.',
        placeholder: 'Write a message…', onData: r => {
          if (r.changed) location.reload();
          if (r.provider) setProvider(r.provider);
          if (loaded && (r.messages || []).some(m => !m.mine)) beep();   // a reply while the chat is open
          loaded = true;
        } });
      else chat.reload();
      setUnread(0); unread = 0; flashTitle(0);
      setTimeout(() => panel.querySelector('textarea')?.focus(), 50);
    }
    function close() { panel.hidden = true; fab.classList.remove('open'); }
    // is the software provider online? [online, label] from the server (ping every few seconds, chat every 4 s)
    function setProvider(p) {
      const [on, label] = Array.isArray(p) ? p : [false, ''];
      const st = fab.querySelector('.sup-status');
      st.classList.toggle('on', !!on);
      st.querySelector('span').textContent = on ? (label || 'Online now') : (label ? 'Away · ' + label.replace(/^Last seen/, 'last seen') : 'Usually answers within the day');
      btn.classList.toggle('provider-on', !!on);
    }
    btn.addEventListener('click', () => (panel.hidden ? open() : close()));
    fab.querySelector('.sup-close').addEventListener('click', close);
    fab.querySelector('.sup-clear').addEventListener('click', () => {
      if (!confirm('Clear your chat history?\n\nThe messages disappear from this screen. Your software provider still has them.')) return;
      const fd = new FormData(); fd.append('action', 'clear'); fd.append('_csrf', cfg.csrf);
      fetch(cfg.chatUrl, { method: 'POST', body: fd, headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(r => r.json()).then(r => {
        if (!r.ok) { alert(r.error || 'Could not clear the chat.'); return; }
        setUnread(0);
        if (chat) chat.reset();
      }).catch(() => alert('Could not clear the chat — check the connection.'));
    });
    document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && !panel.hidden) close(); });
    document.querySelectorAll('[data-support-open]').forEach(a => a.addEventListener('click', ev => { ev.preventDefault(); open(); }));
    if (location.hash === '#support') open();
    unread = +cfg.unread || 0; setUnread(unread); setProvider(cfg.provider);
    window.SupportChat = { setUnread, open, setProvider };
    return;
  }

  // ---------------------------------------------------------------- licence server: watch for new customer messages
  if (cfg.mode === 'server') {
    let lastId = +(store.get('sup.lastId') || cfg.lastId || 0);
    const badges = () => document.querySelectorAll('[data-lic-unread-nav]');
    // "Today" bar: one notice for new messages from shops — one shop at a time (fades to the next every 5 s),
    // the shop's unread count, a click opens its conversation. Hidden when everything is read.
    const news = document.querySelector('[data-sup-news]');
    let newsItems = [], newsAt = 0, newsTimer = null;
    function showNews(i) {
      if (!news || !newsItems.length) return;
      const m = newsItems[i % newsItems.length];
      news.classList.add('swap');
      setTimeout(() => {
        news.href = cfg.inboxUrl + '?thread=' + m.thread;
        news.querySelector('[data-n]').textContent = m.n;
        news.querySelector('[data-co]').textContent = m.company;
        news.querySelector('[data-pv]').textContent = m.preview;
        const more = news.querySelector('[data-more]');
        more.textContent = newsItems.length > 1 ? (i % newsItems.length + 1) + '/' + newsItems.length : '';
        more.classList.toggle('d-none', newsItems.length < 2);
        news.classList.remove('swap');
      }, newsItems.length > 1 ? 180 : 0);
    }
    function ticker(items) {
      if (!news) return;
      const changed = JSON.stringify(items) !== JSON.stringify(newsItems);
      newsItems = items;
      news.classList.toggle('d-none', !items.length);
      const empty = document.querySelector('.rem-ticker-empty');
      if (empty) empty.classList.toggle('d-none', !!items.length);
      if (changed) { newsAt = 0; showNews(0); if (items.length) { news.classList.remove('ping'); void news.offsetWidth; news.classList.add('ping'); } }
      clearInterval(newsTimer);
      if (items.length > 1) newsTimer = setInterval(() => { if (!news.matches(':hover')) showNews(++newsAt); }, 5000);
    }
    if (news) { try { ticker(JSON.parse(news.dataset.items || '[]')); } catch (e) {} }
    function poll() {
      fetch(cfg.threadsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(r => r.json()).then(r => {
        if (!r.ok) return;
        badges().forEach(b => { b.textContent = r.unread; b.classList.toggle('d-none', !r.unread); });
        if (r.latest && r.latest.id > lastId) {
          const m = r.latest, here = window.SUPPORT_INBOX_THREAD && +window.SUPPORT_INBOX_THREAD === +m.thread;
          if (!here) {
            beep(); flashTitle(r.unread);
            const go = () => { location.href = cfg.inboxUrl + '?thread=' + m.thread; };
            toast(m.company || 'Customer', m.preview || 'New message', go);
            if (window.Notification && Notification.permission === 'granted' && document.hidden) {
              try { const n = new Notification('💬 ' + (m.company || 'Customer'), { body: m.preview || 'New message', tag: 'sup-' + m.thread }); n.onclick = () => { window.focus(); go(); }; } catch (e) {}
            }
          }
          lastId = m.id; store.set('sup.lastId', String(lastId));
        }
        if (r.ticker) ticker(r.ticker);
        if (window.onSupportThreads) window.onSupportThreads(r);
      }).catch(() => {});
    }
    if (!store.get('sup.lastId')) store.set('sup.lastId', String(lastId));   // only messages that arrive from now on pop up
    setTimeout(poll, 1200);
    setInterval(() => { if (!document.hidden) poll(); }, 6000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { poll(); flashTitle(0); } });
  }
})();
