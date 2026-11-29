/* Keyboard shortcuts + Ctrl+K page finder.
 *   G then <letter>  → open a menu page   (letters come from $NAV_KEYS in includes/header.php)
 *   N then <letter>  → start something new (New Bill, New Customer, …)
 *   Ctrl+K or /      → page finder: pages, "create" actions, customers and stock items
 *   ?                → finder opened on the full shortcut list
 * Sequences are ignored while typing in a box, so they never clash with billing / search fields. */
(function () {
  const ITEMS = window.VENDHAN_FINDER || [];
  const SEQ_WINDOW = 2000;   // ms allowed between G and the letter
  let pending = null, pendingTimer = null;

  const typing = el => el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const go = href => { window.location.href = href; };

  // ------------------------------------------------------------ G / N sequences
  const seqBadge = document.createElement('div');
  seqBadge.className = 'kbd-seq-badge';
  function showSeq(letter) {
    if (!seqBadge.isConnected) document.body.appendChild(seqBadge);
    const hint = letter === 'G' ? 'go to page…' : 'create new…';
    seqBadge.innerHTML = '<kbd>' + letter + '</kbd> ' + hint + ' <span>' +
      ITEMS.filter(i => i.keys && i.keys[0] === letter).map(i => '<b>' + esc(i.keys.slice(2)) + '</b> ' + esc(i.label.replace(/ \(.*\)$/, ''))).join(' · ') + '</span>';
    seqBadge.classList.add('show');
  }
  function clearSeq() { pending = null; clearTimeout(pendingTimer); seqBadge.classList.remove('show'); }

  const off = document.documentElement.hasAttribute('data-no-shortcuts');   // Demo edition: no keyboard shortcuts

  document.addEventListener('keydown', ev => {
    if (off || ev.defaultPrevented) return;
    // Ctrl/Cmd+K opens the finder everywhere, even inside a text box
    if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && !ev.shiftKey && (ev.key === 'k' || ev.key === 'K')) {
      ev.preventDefault(); clearSeq(); openFinder(''); return;
    }
    if (ev.ctrlKey || ev.metaKey || ev.altKey || typing(ev.target) || document.querySelector('.modal.show, .qb-pop:not(.d-none)')) return;
    if (finder && finder.classList.contains('show')) return;

    const k = ev.key.length === 1 ? ev.key.toUpperCase() : ev.key;
    if (pending) {
      const hit = ITEMS.find(i => i.keys === pending + ' ' + k);
      clearSeq();
      if (hit) { ev.preventDefault(); go(hit.href); }
      return;
    }
    if (k === 'G' || k === 'N') {
      ev.preventDefault(); pending = k; showSeq(k);
      pendingTimer = setTimeout(clearSeq, SEQ_WINDOW);
    } else if (ev.key === '/') {
      ev.preventDefault(); openFinder('');
    } else if (ev.key === '?') {
      ev.preventDefault(); openFinder('', true);
    }
  });

  // ------------------------------------------------------------ finder (Ctrl+K)
  let finder = null, input, list, results = [], active = 0, remoteSeq = 0, remoteTimer = null;

  function build() {
    finder = document.createElement('div');
    finder.className = 'finder';
    finder.setAttribute('role', 'dialog'); finder.setAttribute('aria-modal', 'true'); finder.setAttribute('aria-label', 'Find a page');
    finder.innerHTML =
      '<div class="finder-card">' +
        '<div class="finder-search"><i class="bi bi-search"></i>' +
          '<input type="text" placeholder="Go to page, create new, or find a customer / part…" autocomplete="off" aria-label="Search pages">' +
          '<kbd>Esc</kbd></div>' +
        '<div class="finder-list" role="listbox"></div>' +
        '<div class="finder-foot"><span><kbd>↑</kbd><kbd>↓</kbd> move</span><span><kbd>Enter</kbd> open</span>' +
          (off ? '' : '<span><kbd>G</kbd>+letter go to page</span><span><kbd>N</kbd>+letter new</span><span><kbd>Ctrl</kbd>+<kbd>B</kbd> menu</span>') + '</div>' +
      '</div>';
    document.body.appendChild(finder);
    input = finder.querySelector('input'); list = finder.querySelector('.finder-list');
    finder.addEventListener('mousedown', ev => { if (ev.target === finder) closeFinder(); });
    input.addEventListener('input', () => render(input.value));
    input.addEventListener('keydown', ev => {
      if (ev.key === 'ArrowDown') { ev.preventDefault(); move(1); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); move(-1); }
      else if (ev.key === 'Enter') { ev.preventDefault(); if (results[active]) go(results[active].href); }
      else if (ev.key === 'Escape') { ev.preventDefault(); closeFinder(); }
    });
    list.addEventListener('click', ev => { const r = ev.target.closest('[data-i]'); if (r) go(results[+r.dataset.i].href); });
    list.addEventListener('mousemove', ev => { const r = ev.target.closest('[data-i]'); if (r && +r.dataset.i !== active) { active = +r.dataset.i; paint(); } });
  }

  window.VENDHAN_OPEN_FINDER = q => openFinder(q);   // voice control: "find …"
  function openFinder(q, keysOnly) {
    if (!finder) build();
    finder.classList.add('show');
    document.documentElement.classList.add('finder-open');
    input.value = q || '';
    render(input.value, keysOnly);
    setTimeout(() => input.focus(), 0);
  }
  function closeFinder() {
    finder.classList.remove('show');
    document.documentElement.classList.remove('finder-open');
  }

  function score(item, q) {
    if (!q) return 1;
    const label = item.label.toLowerCase(), hay = (label + ' ' + (item.kw || '') + ' ' + item.group).toLowerCase();
    if (label.startsWith(q)) return 100;
    if (label.split(/\W+/).some(w => w.startsWith(q))) return 80;
    if (hay.includes(q)) return 50;
    // letters in order, e.g. "gstm" → GST Monthly
    let i = 0; for (const ch of label) if (ch === q[i]) i++;
    return i === q.length ? 20 : 0;
  }

  function render(raw, keysOnly) {
    const q = raw.trim().toLowerCase();
    let local = ITEMS.map(it => ({ it, s: score(it, q) })).filter(x => x.s > 0);
    if (keysOnly) local = local.filter(x => x.it.keys);
    if (q) local.sort((a, b) => b.s - a.s);
    results = local.map(x => x.it);
    active = 0; paint();
    clearTimeout(remoteTimer);
    if (q.length >= 2) {
      if (!results.length) list.innerHTML = '<div class="finder-empty">Searching customers &amp; stock…</div>';
      remoteTimer = setTimeout(() => remote(q), 180);
    }
  }

  // customers + stock items from the existing search APIs
  async function remote(q) {
    const my = ++remoteSeq;
    const base = (typeof BASE_URL !== 'undefined' && BASE_URL) || '/';   // BASE_URL is a top-level const in header.php, not a window property
    const get = url => fetch(url, { credentials: 'same-origin' }).then(r => r.ok ? r.json() : []).catch(() => []);
    const [custs, items] = await Promise.all([
      get(base + 'admin/api/customer_search.php?q=' + encodeURIComponent(q)),
      get(base + 'admin/api/item_search.php?q=' + encodeURIComponent(q)),
    ]);
    if (my !== remoteSeq || !finder.classList.contains('show')) return;
    const extra = [];
    (Array.isArray(custs) ? custs : []).slice(0, 6).forEach(c => extra.push({
      group: 'Customers', label: c.name, icon: 'bi-person', href: base + 'admin/customers/view.php?id=' + c.id,
      sub: [c.phone, +c.balance > 0.5 ? 'due ₹' + Math.round(+c.balance).toLocaleString('en-IN') : ''].filter(Boolean).join(' · '),
    }));
    (Array.isArray(items) ? items : []).slice(0, 6).forEach(i => extra.push({
      group: 'Stock items', label: i.name, icon: 'bi-box', href: base + 'admin/items/edit.php?id=' + i.id,
      sub: [i.part_number, i.brand, 'stock ' + (+i.stock_qty)].filter(Boolean).join(' · '),
    }));
    const keepActive = results[active];
    results = results.filter(r => r.group !== 'Customers' && r.group !== 'Stock items').concat(extra);
    active = Math.max(0, results.indexOf(keepActive));
    paint();
  }

  function paint() {
    if (!results.length) { list.innerHTML = '<div class="finder-empty">Nothing found</div>'; return; }
    let html = '', group = '';
    results.forEach((r, i) => {
      if (r.group !== group) { group = r.group; html += '<div class="finder-group">' + esc(group) + '</div>'; }
      const keys = r.keys ? r.keys.split(' ').map(k => '<kbd>' + esc(k) + '</kbd>').join('') : '';
      html += '<a class="finder-item' + (i === active ? ' active' : '') + '" role="option" data-i="' + i + '" href="' + esc(r.href) + '">' +
        '<i class="bi ' + esc(r.icon || 'bi-arrow-right') + '"></i>' +
        '<span class="finder-label">' + esc(r.label) + (r.sub ? '<small>' + esc(r.sub) + '</small>' : '') + '</span>' +
        '<span class="finder-keys">' + keys + '</span></a>';
    });
    list.innerHTML = html;
    const a = list.querySelector('.finder-item.active');
    if (a) a.scrollIntoView({ block: 'nearest' });
  }
  function move(d) { if (!results.length) return; active = (active + d + results.length) % results.length; paint(); }

  document.addEventListener('click', ev => {
    const b = ev.target.closest('[data-finder-open]');
    if (b) { ev.preventDefault(); openFinder(''); }
  });
})();
