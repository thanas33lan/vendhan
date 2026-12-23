/* Chat between a shop and its software provider (licence page of a customer copy, Licence Keys page of the server).
 *   const chat = LicenceChat(box, { url, csrf, onData, emptyText, placeholder });   chat.stop() ends the polling,
 *   chat.reset() empties the box and loads again from the start.
 * The endpoint answers  GET  url + '&action=list&after=<id>' → {ok, messages:[{id, mine, ai, who, body, time, day, file:{name,type,size,url}}], seen}
 *                       POST action=send, body, file, _csrf   → {ok} | {ok:false, error}
 * New messages are fetched every 4 s while the page is visible (every 20 s in a background tab). Photos show in the
 * chat; a photo can also be pasted (Ctrl+V) or dropped on the box. Enter sends, Shift+Enter makes a new line. */
(function () {
  const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];
  const MAX = 5 * 1024 * 1024;
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const size = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
  const sep = url => url + (url.includes('?') ? '&' : '?');

  window.LicenceChat = function (box, opt) {
    box.classList.add('lchat');
    box.innerHTML =
      '<div class="lchat-list" aria-live="polite"><div class="lchat-empty">' + esc(opt.emptyText || 'No messages yet.') + '</div></div>' +
      '<div class="lchat-err d-none"></div>' +
      '<div class="lchat-file d-none"><i class="bi bi-paperclip"></i><span></span><button type="button" class="btn btn-sm btn-link p-0" aria-label="Remove file"><i class="bi bi-x-lg"></i></button></div>' +
      '<div class="lchat-lang d-none" role="group" aria-label="Language of the answers"><span>Reply in</span>' +   // only while the AI assistant answers (r.ai)
        '<button type="button" data-lang="en" translate="no">English</button><button type="button" data-lang="ta" translate="no" lang="ta">தமிழ்</button></div>' +
      '<form class="lchat-form">' +
        '<label class="btn btn-light lchat-attach" title="Add a photo or PDF (up to 5 MB)"><i class="bi bi-image"></i>' +
          '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" hidden></label>' +
        '<textarea class="form-control" rows="1" maxlength="4000" placeholder="' + esc(opt.placeholder || 'Type a message…') + '"></textarea>' +
        '<button class="btn btn-primary lchat-send" title="Send (Enter)"><i class="bi bi-send-fill"></i></button>' +
      '</form>';
    const list = box.querySelector('.lchat-list'), form = box.querySelector('form'), ta = form.querySelector('textarea');
    const fileIn = form.querySelector('input[type=file]'), chip = box.querySelector('.lchat-file'), errBox = box.querySelector('.lchat-err');
    const sendBtn = form.querySelector('.lchat-send');
    let last = 0, seen = 0, file = null, timer = null, busy = false, stopped = false, lastDay = '';

    // the language the AI assistant answers in: chosen here, remembered in this browser; none = the language you write in
    const langBox = box.querySelector('.lchat-lang');
    let lang = ''; try { lang = localStorage.getItem('lchat.lang') || ''; } catch (e) {}
    const showLang = () => langBox.querySelectorAll('button').forEach(b => { b.classList.toggle('active', b.dataset.lang === lang); b.setAttribute('aria-pressed', b.dataset.lang === lang); });
    langBox.addEventListener('click', ev => {
      const b = ev.target.closest('button'); if (!b) return;
      lang = lang === b.dataset.lang ? '' : b.dataset.lang;   // a second click takes the choice back
      try { localStorage.setItem('lchat.lang', lang); } catch (e) {}
      showLang(); ta.focus();
    });
    showLang();

    const err = msg => { errBox.textContent = msg || ''; errBox.classList.toggle('d-none', !msg); };
    const setFile = f => {
      if (f && !TYPES.includes(f.type)) { err('Send a photo (JPG, PNG, WEBP, GIF) or a PDF.'); return; }
      if (f && f.size > MAX) { err('The file is too big — up to 5 MB.'); return; }
      err(''); file = f || null;
      chip.classList.toggle('d-none', !file);
      chip.querySelector('span').textContent = file ? (file.name || 'photo') + ' · ' + size(file.size) : '';
      if (!file) fileIn.value = '';
    };
    const grow = () => { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; };

    function bubble(m) {
      let f = '';
      if (m.file) {
        f = m.file.type.startsWith('image/')
          ? '<a class="lchat-img" href="' + esc(m.file.url) + '" target="_blank" rel="noopener"><img src="' + esc(m.file.url) + '" alt="' + esc(m.file.name) + '" loading="lazy"></a>'
          : '<a class="lchat-doc" href="' + esc(m.file.url) + '" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf-fill"></i><span>' + esc(m.file.name) + '<small>' + size(m.file.size) + '</small></span></a>';
      }
      const day = m.day !== lastDay ? '<div class="lchat-day"><span>' + esc(m.day.split('-').reverse().join('-')) + '</span></div>' : '';
      lastDay = m.day;
      return day + '<div class="lchat-msg ' + (m.mine ? 'mine' : 'theirs') + '" data-id="' + m.id + '">' +
        (m.mine && !m.ai ? '' : '<div class="lchat-who">' + esc(m.who) + '</div>') + f +
        (m.body ? '<div class="lchat-body">' + esc(m.body) + '</div>' : '') +
        '<div class="lchat-time">' + esc(m.time) + (m.mine ? ' <i class="bi bi-check2' + (m.id <= seen ? '-all' : '') + '" title="' + (m.id <= seen ? 'Read' : 'Sent') + '"></i>' : '') + '</div></div>';
    }
    function markSeen() {
      list.querySelectorAll('.lchat-msg.mine .bi-check2').forEach(i => {
        if (+i.closest('.lchat-msg').dataset.id <= seen) { i.className = 'bi bi-check2-all'; i.title = 'Read'; }
      });
    }

    async function load() {
      if (busy || stopped) return;
      busy = true;
      try {
        const r = await fetch(sep(opt.url) + 'action=list&after=' + last, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(x => x.json());
        if (!r.ok) { err(r.error || 'Could not load the messages.'); return; }
        err('');
        const near = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
        if (r.messages && r.messages.length) {
          list.querySelector('.lchat-empty')?.remove();
          list.insertAdjacentHTML('beforeend', r.messages.map(bubble).join(''));
          last = r.messages[r.messages.length - 1].id;
          if (near || r.messages.some(m => m.mine)) list.scrollTop = list.scrollHeight;
        }
        langBox.classList.toggle('d-none', !r.ai);
        if (r.seen && r.seen !== seen) { seen = r.seen; markSeen(); }
        if (opt.onData) opt.onData(r);
      } catch (e) {
        err('No connection right now — trying again…');
      } finally { busy = false; }
    }
    function schedule() {
      clearTimeout(timer);
      if (stopped) return;
      timer = setTimeout(() => load().finally(schedule), document.hidden ? 20000 : 4000);
    }

    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      const body = ta.value.trim();
      if (!body && !file) { ta.focus(); return; }
      const fd = new FormData();
      fd.append('action', 'send'); fd.append('_csrf', opt.csrf); fd.append('body', body); fd.append('lang', lang);
      if (file) fd.append('file', file, file.name || 'photo.png');
      sendBtn.disabled = true;
      try {
        const r = await fetch(opt.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(x => x.json());
        if (!r.ok) { err(r.error || 'The message was not sent.'); return; }
        ta.value = ''; grow(); setFile(null);
        await load();
      } catch (e) { err('The message was not sent — check the connection and try again.'); }
      finally { sendBtn.disabled = false; ta.focus(); }
    });
    ta.addEventListener('keydown', ev => { if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); form.requestSubmit(); } });
    ta.addEventListener('input', grow);
    ta.addEventListener('paste', ev => {
      const it = [...(ev.clipboardData?.items || [])].find(i => i.kind === 'file' && TYPES.includes(i.type));
      if (it) { ev.preventDefault(); setFile(it.getAsFile()); }
    });
    fileIn.addEventListener('change', () => setFile(fileIn.files[0]));
    chip.querySelector('button').addEventListener('click', () => setFile(null));
    box.addEventListener('dragover', ev => { ev.preventDefault(); box.classList.add('drag'); });
    box.addEventListener('dragleave', () => box.classList.remove('drag'));
    box.addEventListener('drop', ev => { ev.preventDefault(); box.classList.remove('drag'); if (ev.dataTransfer.files[0]) setFile(ev.dataTransfer.files[0]); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load().finally(schedule); });

    load().finally(schedule);
    // start over from nothing (after the shop cleared its history)
    function reset() {
      last = 0; seen = 0; lastDay = '';
      list.innerHTML = '<div class="lchat-empty">' + esc(opt.emptyText || 'No messages yet.') + '</div>';
      return load();
    }
    return { stop() { stopped = true; clearTimeout(timer); }, reload: load, reset };
  };
})();
