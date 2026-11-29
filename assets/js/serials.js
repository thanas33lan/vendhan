/* Serial-number box under a product line (purchase, bill, Quick Bill) — for products with "Has serial numbers".
 *   const box = SerialBox(host, { mode: 'sale' | 'return' | 'purchase', itemId, purchaseId?, value: 'A1\nA2', qty: () => 4, onChange: text => … });
 *   (sale / return: the serials in stock are offered — return: only those from purchaseId when given)
 *   box.refresh()  — after the quantity changed (the counter "2 / 4")
 * Type or scan a serial and press Enter (barcode scanners send Enter); a comma also separates; pasting a list adds
 * them all. On a bill the serials of this product in stock are offered (admin/api/item_serials.php); one that is
 * not in stock is allowed but shown amber. Serials are optional — nothing here blocks saving. */
(function () {
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const stockCache = {};   // item id → Promise of serials in stock

  window.SerialBox = function (host, opt) {
    const picks = opt.mode === 'sale' || opt.mode === 'return';   // offer the serials in stock
    host.innerHTML =
      '<div class="sn-box"><span class="sn-tag" title="Serial numbers of these units">S/N</span><span class="sn-chips"></span>' +
      '<input class="sn-in" autocomplete="off" spellcheck="false" placeholder="' + (picks ? 'Scan / type or pick serial no.' : 'Scan / type serial no., Enter') + '">' +
      '<span class="sn-count"></span><div class="sn-drop d-none"></div></div>';
    const box = host.querySelector('.sn-box'), chipsEl = box.querySelector('.sn-chips'), inp = box.querySelector('.sn-in');
    const countEl = box.querySelector('.sn-count'), drop = box.querySelector('.sn-drop');
    let list = String(opt.value || '').split(/[\r\n,;]+/).map(s => s.trim()).filter(Boolean);
    let stock = null;   // serials in stock (sale mode), once loaded

    const key = s => s.toUpperCase();
    const emit = () => opt.onChange && opt.onChange(list.join('\n'));
    function paint() {
      chipsEl.innerHTML = list.map((s, i) => {
        const warn = picks && stock && !stock.some(x => key(x) === key(s));
        return '<span class="sn-chip' + (warn ? ' warn' : '') + '"' + (warn ? ' title="Not in stock — never entered on a purchase, or already sold"' : '') + '>' +
          (warn ? '<i class="bi bi-exclamation-triangle-fill"></i> ' : '') + esc(s) + '<button type="button" data-i="' + i + '" aria-label="Remove ' + esc(s) + '">×</button></span>';
      }).join('');
      refresh();
    }
    function refresh() {
      const q = opt.qty ? Math.round(+opt.qty() || 0) : 0;
      countEl.textContent = q ? list.length + ' / ' + q : (list.length ? String(list.length) : '');
      countEl.className = 'sn-count' + (q && list.length === q ? ' ok' : (q && list.length > q ? ' over' : ''));
      countEl.title = q && list.length > q ? 'More serial numbers than the quantity' : (q && list.length < q ? (q - list.length) + ' more to enter (optional)' : '');
    }
    function add(text) {
      let added = false;
      String(text).split(/[\r\n,;\t]+/).map(s => s.trim().replace(/\s+/g, ' ').slice(0, 80)).filter(Boolean).forEach(s => {
        if (!list.some(x => key(x) === key(s))) { list.push(s); added = true; }
      });
      if (added) { paint(); emit(); }
      inp.value = ''; showDrop();
    }
    function loadStock() {
      if (!picks || !opt.itemId) return Promise.resolve([]);
      const ck = opt.itemId + ':' + (opt.purchaseId || 0);
      stockCache[ck] ??= fetch(BASE_URL + 'admin/api/item_serials.php?item_id=' + encodeURIComponent(opt.itemId) + (opt.purchaseId ? '&purchase_id=' + encodeURIComponent(opt.purchaseId) : ''),
                               { headers: { Accept: 'application/json' } })
        .then(r => r.json()).then(r => (r && r.serials) || []).catch(() => []);
      return stockCache[ck].then(s => { stock = s; return s; });
    }
    function showDrop() {
      if (!picks || !stock || document.activeElement !== inp) { drop.classList.add('d-none'); return; }
      const q = key(inp.value.trim());
      const rows = stock.filter(s => !list.some(x => key(x) === key(s)) && (!q || key(s).includes(q))).slice(0, 8);
      drop.innerHTML = rows.length ? '<div class="sn-drop-h">In stock' + (opt.purchaseId ? ' — from this bill' : '') + '</div>' + rows.map(s => '<button type="button" class="sn-opt">' + esc(s) + '</button>').join('')
        : (stock.length ? '' : '<div class="sn-drop-h">No serials in stock for this product — type the serial</div>');
      drop.classList.toggle('d-none', !drop.innerHTML);
      if (drop.innerHTML) {   // float above the bill table (its scroll box would cut the list off)
        const r = box.getBoundingClientRect(), below = window.innerHeight - r.bottom;
        drop.style.left = r.left + 'px'; drop.style.minWidth = Math.max(220, r.width) + 'px';
        if (below < 230 && r.top > below) { drop.style.top = ''; drop.style.bottom = (window.innerHeight - r.top + 2) + 'px'; }
        else { drop.style.bottom = ''; drop.style.top = (r.bottom + 2) + 'px'; }
      }
    }
    window.addEventListener('scroll', ev => { if (ev.target !== drop) drop.classList.add('d-none'); }, { passive: true, capture: true });   // the page moved: close

    inp.addEventListener('keydown', ev => {
      if (ev.key === 'Enter' || ev.key === ',') { ev.preventDefault(); ev.stopPropagation(); if (inp.value.trim()) add(inp.value); }
      else if (ev.key === 'Backspace' && !inp.value && list.length) { list.pop(); paint(); emit(); }
      else if (ev.key === 'Escape') drop.classList.add('d-none');
    });
    inp.addEventListener('paste', ev => {
      const t = (ev.clipboardData || window.clipboardData).getData('text');
      if (/[\r\n,;\t]/.test(t)) { ev.preventDefault(); add(t); }
    });
    inp.addEventListener('input', showDrop);
    inp.addEventListener('focus', () => loadStock().then(() => { paint(); showDrop(); }));
    inp.addEventListener('blur', () => setTimeout(() => { if (inp.value.trim()) add(inp.value); drop.classList.add('d-none'); }, 150));
    drop.addEventListener('mousedown', ev => { const b = ev.target.closest('.sn-opt'); if (b) { ev.preventDefault(); add(b.textContent); inp.focus(); } });
    chipsEl.addEventListener('click', ev => { const b = ev.target.closest('button[data-i]'); if (b) { list.splice(+b.dataset.i, 1); paint(); emit(); inp.focus(); } });
    box.addEventListener('click', ev => { if (ev.target === box || ev.target === chipsEl) inp.focus(); });

    paint();
    if (picks && list.length) loadStock().then(paint);   // saved bill: mark serials that are not in stock
    return { refresh, get: () => list.join('\n') };
  };
})();
