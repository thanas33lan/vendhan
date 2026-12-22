/* Serial-number box under a product line (purchase, bill, Quick Bill) — for products with "Has serial numbers".
 *   const box = SerialBox(host, { mode: 'sale' | 'return' | 'purchase', itemId, purchaseId?, value: 'A1\nA2', qty: () => 4, onChange: text => … });
 *   (sale / return: the serials in stock are offered — return: only those from purchaseId when given)
 *   mode 'purchase' with itemId: the numbers entered on the product itself (no purchase yet) are offered; mode 'item': the product page.
 *   must: the product has serial numbers — box.ask() puts the cursor here, and saving the form asks when some are missing (name: for that question).
 *   Buttons: camera scanner (QR / barcode), photo, gallery. The browser reads the codes (assets/js/zxing, loaded when first used);
 *   a photo without a code goes to admin/api/serial_photo.php, where AI reads the printed number.
 *   box.refresh()  — after the quantity changed (the counter "2 / 4")
 * Type or scan a serial and press Enter (barcode scanners send Enter); a comma also separates; pasting a list adds
 * them all. On a bill the serials of this product in stock are offered (admin/api/item_serials.php); one that is
 * not in stock is allowed but shown amber. Serials are optional — nothing here blocks saving. */
(function () {
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const stockCache = {};   // item id → Promise of serials in stock
  if (window.SN_IMEI && typeof snImeiPage === 'function') snImeiPage(document.body);   // mobile phone shop: "serial / IMEI number" on every screen

  // ---------------------------------------------------------------- reading codes in the browser
  let zx = null;
  const reader = () => zx ??= new Promise((ok, bad) => {
    const s = document.createElement('script'); s.src = BASE_URL + 'assets/js/zxing/reader.js';
    s.onload = () => { ZXingWASM.prepareZXingModule({ overrides: { locateFile: f => BASE_URL + 'assets/js/zxing/' + f } }); ok(ZXingWASM); };
    s.onerror = () => { zx = null; s.remove(); bad(new Error('The scanner could not be loaded. Check the internet connection.')); };
    document.head.appendChild(s);
  });
  const codesIn = async (img, hard) => (await (await reader()).readBarcodes(img, { tryHarder: !!hard, maxNumberOfSymbols: 12 })).filter(r => r.isValid && r.text).map(r => r.text);
  /** A picked photo → JPEG of at most 2400 px. */
  async function smaller(file) {
    const u = URL.createObjectURL(file);
    try {
      const img = new Image(); img.src = u;
      try { await img.decode(); } catch (e) { throw new Error('This photo could not be read'); }
      const k = Math.min(1, 2400 / Math.max(img.naturalWidth, img.naturalHeight)), cv = document.createElement('canvas');
      cv.width = Math.round(img.naturalWidth * k); cv.height = Math.round(img.naturalHeight * k);
      const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(img, 0, 0, cv.width, cv.height);
      return await new Promise(ok => cv.toBlob(ok, 'image/jpeg', 0.88));
    } finally { URL.revokeObjectURL(u); }
  }
  async function printed(blob) {
    const f = new FormData(); f.append('_csrf', CSRF); f.append('photo', blob, 'label.jpg');
    let r; try { r = await (await fetch(BASE_URL + 'admin/api/serial_photo.php', { method: 'POST', body: f, headers: { Accept: 'application/json' } })).json(); }
    catch (e) { throw new Error('The photo could not be sent. Try again, or type the number.'); }
    if (!r.ok) throw new Error(r.error);
    return r.serials;
  }
  /** The camera on the whole screen. onCode(code) → text to show, or null to close. */
  async function camera(onCode) {
    const wrap = document.createElement('div'); wrap.className = 'sn-cam';
    wrap.innerHTML = '<video playsinline muted></video><div class="sn-cam-aim"></div><div class="sn-cam-msg">Hold the QR code or barcode inside the frame</div><button type="button" class="btn btn-light">Done</button>';
    let stream = null, on = true;
    const stop = () => { on = false; stream && stream.getTracks().forEach(t => t.stop()); wrap.remove(); document.removeEventListener('keydown', esc1, true); };
    const esc1 = ev => { if (ev.key === 'Escape') { ev.stopPropagation(); stop(); } };
    const [, s] = await Promise.all([reader(), navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1920 }, height: { ideal: 1080 } } })])
      .catch(e => { throw new Error(e.name === 'NotAllowedError' ? 'Allow the camera for this site to scan.' : e.name === 'NotFoundError' ? 'No camera on this device.' : e.message); });
    stream = s; document.body.appendChild(wrap); document.addEventListener('keydown', esc1, true);
    wrap.querySelector('button').onclick = stop;
    const v = wrap.querySelector('video'), cv = document.createElement('canvas'), g = cv.getContext('2d', { willReadFrequently: true }), seen = {};
    v.srcObject = stream; await v.play().catch(() => {});
    while (on) {
      if (v.videoWidth) {
        cv.width = v.videoWidth; cv.height = v.videoHeight; g.drawImage(v, 0, 0);
        const codes = await codesIn(g.getImageData(0, 0, cv.width, cv.height)).catch(() => []);
        for (const c of codes) {
          if (!on || Date.now() - (seen[c] || 0) < 3000) continue;   // still the same label in front of the camera
          seen[c] = Date.now();
          const t = onCode(c); if (t === null) { stop(); break; }
          wrap.querySelector('.sn-cam-msg').textContent = t;
        }
      }
      await new Promise(ok => setTimeout(ok, 120));
    }
  }

  window.SerialBox = function (host, opt) {
    const picks = opt.mode === 'sale' || opt.mode === 'return';   // offer the serials in stock
    const offers = picks || opt.mode === 'purchase';
    host.innerHTML =
      '<div class="sn-box"><span class="sn-tag" title="Serial numbers of these units">S/N</span><span class="sn-chips"></span>' +
      '<input class="sn-in" autocomplete="off" spellcheck="false" placeholder="' + (picks ? 'Scan / type or pick serial no.' : 'Scan / type serial no., Enter') + '">' +
      '<span class="sn-btns"><button type="button" data-cam title="Scan QR / barcode with the camera" aria-label="Scan QR / barcode with the camera"><i class="bi bi-upc-scan"></i></button>' +
      '<label class="sn-shot" title="Take a photo of the label"><i class="bi bi-camera"></i><input type="file" accept="image/*" capture="environment" hidden></label>' +
      '<label title="Photo from the gallery / computer"><i class="bi bi-image"></i><input type="file" accept="image/*" multiple hidden></label></span>' +
      '<span class="sn-count"></span><div class="sn-drop d-none"></div></div><div class="sn-ask d-none"></div>';
    const box = host.querySelector('.sn-box'), chipsEl = box.querySelector('.sn-chips'), inp = box.querySelector('.sn-in');
    const countEl = box.querySelector('.sn-count'), drop = box.querySelector('.sn-drop');
    let list = String(opt.value || '').split(/[\r\n,;]+/).map(s => s.trim()).filter(Boolean);
    const askEl = host.querySelector('.sn-ask');
    let stock = null;   // serials offered, once loaded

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
      return added;
    }
    function loadStock() {
      if (!offers || !+opt.itemId) { stock = null; return Promise.resolve([]); }
      const ck = opt.itemId + ':' + (opt.purchaseId || 0) + (picks ? '' : ':free');
      stockCache[ck] ??= fetch(BASE_URL + 'admin/api/item_serials.php?item_id=' + encodeURIComponent(opt.itemId) + (opt.purchaseId ? '&purchase_id=' + encodeURIComponent(opt.purchaseId) : '') + (picks ? '' : '&free=1'),
                               { headers: { Accept: 'application/json' } })
        .then(r => r.json()).then(r => (r && r.serials) || []).catch(() => []);
      return stockCache[ck].then(s => { stock = s; return s; });
    }
    function showDrop() {
      if (!offers || !stock || document.activeElement !== inp) { drop.classList.add('d-none'); return; }
      const q = key(inp.value.trim());
      const rows = stock.filter(s => !list.some(x => key(x) === key(s)) && (!q || key(s).includes(q))).slice(0, 8);
      drop.innerHTML = rows.length ? '<div class="sn-drop-h">' + (picks ? 'In stock' + (opt.purchaseId ? ' — from this bill' : '') : 'Added on the product — which came?') + '</div>' + rows.map(s => '<button type="button" class="sn-opt">' + esc(s) + '</button>').join('')
        : (stock.length || !picks ? '' : '<div class="sn-drop-h">No serials in stock for this product — type the serial</div>');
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

    // ---------------------------------------------------------------- scanner, photo, gallery
    const units = () => opt.qty ? Math.ceil(+opt.qty() || 0) : 0;
    const say = t => { askEl.classList.toggle('d-none', !t); askEl.textContent = t || ''; };
    const choose = xs => {   // not clear which one is the serial number
      askEl.classList.remove('d-none');
      askEl.innerHTML = '<span>Which is the serial number?</span> ' + xs.map(x => '<button type="button" class="sn-chip" data-x="' + esc(x) + '">' + esc(x) + '</button>').join(' ');
      askEl.querySelectorAll('[data-x]').forEach(b => b.onclick = () => { add(b.dataset.x); b.remove(); if (!askEl.querySelector('[data-x]')) say(''); });
    };
    /** Mobile phone shop: the IMEI numbers found in the photos, ticked when the check digit is right — added only after "Add". */
    const confirmImei = (ok, check) => {
      const have = new Set(list.map(key)), row = (x, on, note) => '<label class="sn-imei-row"><input type="checkbox" class="form-check-input me-2" value="' + esc(x) + '"' + (on ? ' checked' : '')
        + (have.has(key(x)) ? ' disabled' : '') + '><span class="font-monospace">' + esc(x) + '</span>' + (have.has(key(x)) ? ' <small class="text-muted">already in the list</small>' : note ? ' <small class="text-warning">' + note + '</small>' : '') + '</label>';
      askEl.classList.remove('d-none');
      askEl.innerHTML = '<div class="sn-imei"><div class="fw-semibold mb-1">IMEI numbers in the photo — check them with the phone or box</div>'
        + ok.map(x => row(x, true, '')).join('') + check.map(x => row(x, false, 'check digit does not match — compare it, a digit may be misread')).join('')
        + '<div class="d-flex gap-2 mt-2"><button type="button" class="btn btn-sm btn-primary" data-imei-add>Add ticked IMEI numbers</button><button type="button" class="btn btn-sm btn-light" data-imei-no>Cancel</button></div></div>';
      askEl.querySelector('[data-imei-add]').onclick = () => {
        const xs = [...askEl.querySelectorAll('input:checked:not(:disabled)')].map(i => i.value);
        say(''); if (xs.length) add(xs.join('\n'));
      };
      askEl.querySelector('[data-imei-no]').onclick = () => say('');
    };
    /** → {add: [numbers sure enough to take]} or {ask: [possible numbers]} */
    const judge = (codes, marked = []) => {
      const f = snFind(codes), sure = marked.length ? snSplit([...f.sure, ...marked].join('\n')) : f.sure, all = snSplit([...sure, ...f.maybe].join('\n'));
      const hit = all.map(x => (stock || []).find(y => key(y) === key(x))).filter(Boolean);
      return hit.length ? { add: hit } : sure.length === 1 ? { add: sure } : { ask: all };
    };
    box.querySelector('[data-cam]').onclick = async () => {
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return say('The camera works only on a secure (https) page. Use the photo button, or type the number.');
      say('');
      try {
        await loadStock();
        await camera(c => {
          const r = judge([c]);
          if (!r.add) { if (!r.ask.length) return 'No serial number in this code'; choose(r.ask); return null; }
          const fresh = add(r.add.join('\n')), n = units();
          if (n && list.length >= n) return null;
          return (fresh ? 'Added ' : 'Already in the list: ') + r.add.join(', ') + (n ? ' · ' + list.length + ' / ' + n : '') + ' — next one';
        });
      } catch (e) { say(e.message); }
    };
    box.querySelectorAll('input[type=file]').forEach(fi => fi.addEventListener('change', async () => {
      const files = [...fi.files]; fi.value = ''; if (!files.length) return;
      const ask = [], bad = []; say('Reading the photo…');
      await loadStock();
      if (window.SN_IMEI) {   // mobile phone shop: find the IMEI numbers (barcodes first, else the AI reads the print), then the person confirms
        const ok = [], check = [];
        for (const file of files) {
          try {
            const jpg = await smaller(file), codes = await codesIn(jpg, true).catch(() => []);
            let f = imeiFind(codes);
            if (!f.ok.length) { try { f = imeiFind(codes, await printed(jpg)); } catch (e) { if (!f.check.length) throw e; } }
            if (!f.ok.length && !f.check.length) bad.push('No IMEI number found. Take the photo of the box label or the phone\'s "About phone" screen, closer and in good light, or type the number.');
            ok.push(...f.ok); check.push(...f.check);
          } catch (e) { bad.push(e.message); }
        }
        const u = xs => [...new Set(xs)];
        if (ok.length || check.length) confirmImei(u(ok), u(check).filter(x => !ok.includes(x)));
        else say((files.length > 1 ? bad.length + ' of ' + files.length + ' photos: ' : '') + bad[0]);
        return;
      }
      for (const file of files) {
        try {
          const jpg = await smaller(file);
          let r = judge(await codesIn(jpg, true));
          if (!r.add) {   // no code, or it is not clear: the print on the label
            try { const p = await printed(jpg); if (p.length) r = p.length > 1 ? { ask: snSplit([...p, ...(r.ask || [])].join('\n')) } : judge([], p); }
            catch (e) { if (!r.ask.length) throw e; }
          }
          if (r.add) add(r.add.join('\n')); else if (r.ask.length) ask.push(...r.ask); else bad.push('No serial number found. Take the photo closer and in good light, or type the number.');
        } catch (e) { bad.push(e.message); }
      }
      say(bad.length ? (files.length > 1 ? bad.length + ' of ' + files.length + ' photos: ' : '') + bad[0] : '');
      if (ask.length) choose(snSplit(ask.join('\n')));
    }));
    box._short = () => opt.must && list.length < units() ? (opt.name ? opt.name() : 'a product') + ' (' + list.length + ' of ' + units() + ')' : '';

    paint();
    if (picks && list.length) loadStock().then(paint);   // saved bill: mark serials that are not in stock
    return { refresh, get: () => list.join('\n'), ask: () => { box.classList.remove('sn-hey'); void box.offsetWidth; box.classList.add('sn-hey'); inp.focus(); } };
  };

  /** Products with serial numbers where some are missing: asks once. True = save. */
  window.serialsOk = root => {
    const miss = [...root.querySelectorAll('.sn-box')].map(b => b._short ? b._short() : '').filter(Boolean);
    return !miss.length || confirm('Serial number missing for ' + miss.join(', ') + '.\n\nSave without it?');
  };
  document.addEventListener('submit', ev => {
    if (ev.target.method !== 'post' || serialsOk(ev.target)) return;
    ev.preventDefault(); ev.stopImmediatePropagation();
    const b = [...ev.target.querySelectorAll('.sn-box')].find(x => x._short && x._short()); if (b) b.querySelector('.sn-in').focus();
  }, true);
})();
