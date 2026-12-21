/*
 * Supplier panel on the purchase pages: shows the chosen supplier's trade name, legal name, GSTIN, state, address,
 * phones, what we owe, the last purchase and CGST + SGST / IGST; "Edit details" and "+ New supplier" save the
 * supplier without leaving the purchase, with a GST search that fills the details from the GSTIN.
 * Server side: admin/api/supplier_card.php (details, save) and admin/api/gstin.php (GST records).
 *
 *   SupplierCard({select, host, api, gstApi, token, states, billNo?, addBtn?, canCreate, canEdit, skip?: v => bool, self?: id of the purchase being edited})
 */
(function () {
  const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const norm = g => String(g || '').toUpperCase().replace(/[^0-9A-Z]/g, '');
  const validGstin = g => {   // same check as gstin_valid() in PHP
    if (!/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/.test(g) || g.slice(0, 2) === '00') return false;
    const ch = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'; let sum = 0;
    for (let i = 0; i < 14; i++) { const p = ch.indexOf(g[i]) * (i % 2 ? 2 : 1); sum += Math.floor(p / 36) + p % 36; }
    return g[14] === ch[(36 - sum % 36) % 36];
  };
  const inr = n => '₹' + (typeof money === 'function' ? money(Math.abs(n)) : Math.abs(n).toFixed(2));

  if (!document.getElementById('supCardCss')) {
    const st = document.createElement('style'); st.id = 'supCardCss';
    st.textContent = `.sup-card{border:1px solid #dbe3ee;border-radius:.6rem;background:#f8fafc;padding:.75rem 1rem}
      .sup-card .sc-gstin{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;letter-spacing:.04em}
      .sup-card .sc-lbl{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;color:#64748b}
      .sup-card .gst-filled{background:#ecfdf3!important;border-color:#6cc895!important;color:#14532d!important}
      .sup-card .sc-gin{text-transform:uppercase;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
      html.dark .sup-card{background:var(--surface-2,#1a2238);border-color:var(--line,#2b3450);color:var(--bs-body-color,#e5e9f2)}
      html.dark .sup-card .sc-lbl{color:#94a3b8}
      html.dark .sup-card .text-muted{color:#9aa6bd!important}
      html.dark .sup-card .gst-filled{background:#0f2e1f!important;border-color:#2f8f5b!important;color:#b7f0cd!important}
      html.dark .sup-card .badge.bg-info-subtle{background:#0e3a4a!important;color:#8fdcf3!important;border-color:#1f6b82!important}
      html.dark .sup-card .badge.bg-warning-subtle{background:#3d2e08!important;color:#fcd877!important;border-color:#7a5c12!important}
      html.dark .sup-card .text-warning-emphasis{color:#fbbf24!important}`;
    document.head.appendChild(st);
  }

  window.SupplierCard = function (o) {
    const sel = o.select, host = o.host;
    let cur = null, busy = false;

    async function getJson(url, opts) {
      try { const r = await fetch(url, Object.assign({credentials: 'same-origin'}, opts || {})); return await r.json(); }
      catch (e) { return {ok: false, error: 'Could not reach the server. Try again.'}; }
    }
    const post = (url, fields) => { const fd = new FormData(); fd.append('_csrf', o.token); Object.entries(fields).forEach(([k, v]) => fd.append(k, v ?? '')); return getJson(url, {method: 'POST', body: fd}); };

    // ---------------------------------------------------------------- the details card
    function render(s, sameBill) {
      cur = s;
      const owe = s.balance > 0.005 ? `<span class="text-danger fw-semibold">You owe ${inr(s.balance)}</span>`
        : s.balance < -0.005 ? `<span class="text-success fw-semibold">They owe you ${inr(s.balance)}</span>` : '<span class="text-muted">Nothing due</span>';
      const tax = s.tax === 'intra' ? `<span class="badge bg-info-subtle text-info-emphasis border" title="Supplier in your state (${esc(s.own_state)})">CGST + SGST</span>`
        : s.tax === 'inter' ? `<span class="badge bg-warning-subtle text-warning-emphasis border" title="Supplier outside your state (${esc(s.own_state)})">IGST — other state</span>` : '';
      const gst = s.gstin
        ? `<span class="sc-gstin fw-semibold">${esc(s.gstin)}</span> ${s.gstin_ok ? '' : '<span class="badge bg-danger">check GSTIN</span>'}`
        : '<span class="text-danger"><i class="bi bi-exclamation-triangle"></i> No GSTIN — no input tax credit on this bill</span>';
      const missing = [!s.gstin && 'GSTIN', !s.legal_name && s.gstin && 'legal name', !s.address && 'address', !s.phone && 'phone'].filter(Boolean);
      const canGst = o.canEdit && s.gstin && validGstin(s.gstin) && (!s.legal_name || !s.address);
      host.innerHTML = `<div class="sup-card">
        <div class="d-flex flex-wrap justify-content-between gap-2">
          <div><div class="fw-semibold fs-6">${esc(s.name)} ${s.active ? '' : '<span class="badge bg-secondary">inactive</span>'}</div>
            ${s.legal_name ? `<div class="small text-muted">Legal name: ${esc(s.legal_name)}</div>` : ''}</div>
          <div class="text-end small">${owe}<div class="text-muted">${s.purchases} purchase${s.purchases === 1 ? '' : 's'}${s.last ? ` · last <a href="${esc(s.last.url)}" target="_blank">${esc(s.last.bill_no || '#' + s.last.id)}</a> on ${esc(s.last.date)} (${inr(s.last.total)})` : ''}</div></div>
        </div>
        <div class="row g-2 mt-1 small">
          <div class="col-md-5"><div class="sc-lbl">GSTIN</div>${gst}</div>
          <div class="col-md-3"><div class="sc-lbl">State</div>${s.state_code ? esc(s.state || '') + ' (' + esc(s.state_code) + ')' : '<span class="text-muted">—</span>'} ${tax}</div>
          <div class="col-md-4"><div class="sc-lbl">Phone</div>${esc([s.phone, s.phone2].filter(Boolean).join(' / ')) || '<span class="text-muted">—</span>'}</div>
          <div class="col-12"><div class="sc-lbl">Address</div>${esc(s.address) || '<span class="text-muted">—</span>'}</div>
        </div>
        ${missing.length ? `<div class="small text-warning-emphasis mt-1"><i class="bi bi-info-circle"></i> Missing: ${missing.join(', ')}.</div>` : ''}
        <div class="d-flex flex-wrap gap-2 mt-2">
          ${o.canEdit ? '<button type="button" class="btn btn-sm btn-outline-primary" data-act="edit"><i class="bi bi-pencil"></i> Edit details</button>' : ''}
          ${canGst ? '<button type="button" class="btn btn-sm btn-outline-success" data-act="gst"><i class="bi bi-search"></i> Fill from GST records</button>' : ''}
          <a class="btn btn-sm btn-light" href="${esc(s.urls.ledger)}" target="_blank"><i class="bi bi-journal-text"></i> Ledger</a>
          ${o.canEdit ? `<a class="btn btn-sm btn-light" href="${esc(s.urls.edit)}" target="_blank" title="Opening balance, old records, logins"><i class="bi bi-box-arrow-up-right"></i> Full supplier page</a>` : ''}
        </div></div>`;
      host.querySelector('[data-act=edit]')?.addEventListener('click', () => editor(s));
      host.querySelector('[data-act=gst]')?.addEventListener('click', () => editor(s, true));
      showSameBill(sameBill || []);
    }

    async function load(id) {
      if (!id || !/^\d+$/.test(String(id)) || (o.skip && o.skip(id))) { cur = null; host.innerHTML = ''; showSameBill([]); return; }
      host.innerHTML = '<div class="small text-muted"><span class="spinner-border spinner-border-sm"></span> Loading the supplier…</div>';
      const d = await getJson(o.api + '?id=' + encodeURIComponent(id) + (o.billNo ? '&bill_no=' + encodeURIComponent(o.billNo.value) : ''));
      if (String(sel.value) !== String(id)) return;   // picked another one meanwhile
      if (!d.ok) { host.innerHTML = `<div class="small text-danger">${esc(d.error)}</div>`; return; }
      render(d.supplier, d.same_bill);
    }

    // ---------------------------------------------------------------- the same bill number entered before?
    let billMsg = null;
    function showSameBill(list) {
      if (!o.billNo) return;
      if (o.self) list = list.filter(b => b.id !== o.self);   // editing a saved bill: it is not a repeat of itself
      if (!billMsg) { billMsg = document.createElement('div'); billMsg.className = 'small mt-1'; o.billNo.insertAdjacentElement('afterend', billMsg); }
      billMsg.innerHTML = list.length ? '<span class="text-danger"><i class="bi bi-exclamation-triangle"></i> Already entered for this supplier: '
        + list.map(b => `<a href="${esc(b.url)}" target="_blank">${esc(b.bill_no)}</a> on ${esc(b.date)} (${inr(b.total)})`).join(', ') + '</span>' : '';
    }
    if (o.billNo) {
      let t = null;
      o.billNo.addEventListener('input', () => {
        clearTimeout(t);
        t = setTimeout(async () => {
          if (!cur || !o.billNo.value.trim()) { showSameBill([]); return; }
          const d = await getJson(o.api + '?id=' + cur.id + '&bill_no=' + encodeURIComponent(o.billNo.value));
          if (d.ok) showSameBill(d.same_bill);
        }, 400);
      });
    }

    // ---------------------------------------------------------------- add / edit, with the GST search
    function editor(s, searchNow) {
      const isNew = !s; s = s || {};
      const box = document.createElement('div');
      box.className = 'sup-card';
      box.innerHTML = `<div class="fw-semibold mb-2">${isNew ? '<i class="bi bi-person-plus"></i> New supplier' : '<i class="bi bi-pencil"></i> Supplier details'}</div>
        <div class="row g-2">
          <div class="col-md-6"><label class="form-label small mb-0">GSTIN</label>
            <div class="input-group input-group-sm"><input class="form-control sc-gin" data-f="gstin" maxlength="20" autocomplete="off" placeholder="15-character GST number" value="${esc(s.gstin)}">
              <button type="button" class="btn btn-outline-primary" data-act="search"><i class="bi bi-search"></i> Search GST</button></div>
            <div class="small mt-1" data-msg></div></div>
          <div class="col-md-2"><label class="form-label small mb-0">State code</label><input class="form-control form-control-sm" data-f="state_code" maxlength="2" value="${esc(s.state_code)}"></div>
          <div class="col-md-4 d-flex align-items-end small text-muted" data-state></div>
          <div class="col-md-6"><label class="form-label small mb-0 required">Trade name</label><input class="form-control form-control-sm" data-f="name" maxlength="150" value="${esc(s.name)}"></div>
          <div class="col-md-6"><label class="form-label small mb-0">Legal name</label><input class="form-control form-control-sm" data-f="legal_name" maxlength="200" value="${esc(s.legal_name)}" placeholder="As per the GST registration"></div>
          <div class="col-12"><label class="form-label small mb-0">Address</label><textarea class="form-control form-control-sm" data-f="address" rows="2" maxlength="400">${esc(s.address)}</textarea></div>
          <div class="col-md-6"><label class="form-label small mb-0">Phone</label><input class="form-control form-control-sm" data-f="phone" maxlength="20" value="${esc(s.phone)}"></div>
          <div class="col-md-6"><label class="form-label small mb-0">Second phone</label><input class="form-control form-control-sm" data-f="phone2" maxlength="20" value="${esc(s.phone2)}"></div>
        </div>
        <div class="small text-danger mt-2" data-err></div>
        <div class="d-flex gap-2 mt-2"><button type="button" class="btn btn-sm btn-primary" data-act="save"><i class="bi bi-check-lg"></i> ${isNew ? 'Add supplier' : 'Save details'}</button>
          <button type="button" class="btn btn-sm btn-light" data-act="cancel">Cancel</button></div>`;
      host.innerHTML = ''; host.appendChild(box);
      const f = k => box.querySelector(`[data-f=${k}]`), msg = box.querySelector('[data-msg]'), err = box.querySelector('[data-err]');
      const stateName = () => { const c = f('state_code').value.trim().padStart(2, '0'); box.querySelector('[data-state]').textContent = f('state_code').value.trim() && o.states[c] ? o.states[c] : ''; };
      f('state_code').addEventListener('input', stateName); stateName();
      box.querySelectorAll('[data-f]').forEach(el => el.addEventListener('input', () => el.classList.remove('gst-filled')));
      box.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.tagName !== 'TEXTAREA') { e.preventDefault(); if (e.target === f('gstin')) search(); } });   // never submits the purchase
      const fill = (k, v) => { if (!v) return; f(k).value = v; f(k).classList.add('gst-filled'); };

      let lastG = '';
      async function search() {
        const g = norm(f('gstin').value);
        if (!validGstin(g)) { msg.innerHTML = '<span class="text-danger">' + (g.length === 15 ? 'This GSTIN\'s check character is wrong.' : 'A GSTIN has 15 characters (' + g.length + ' typed).') + '</span>'; return; }
        if (busy) return; busy = true; lastG = g;
        msg.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm"></span> Searching the GST records…</span>';
        const d = await post(o.gstApi, {gstin: g, id: s.id || 0}); busy = false;
        fill('gstin', g); fill('state_code', g.slice(0, 2)); stateName();
        const ex = d.existing ? ` <span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Already saved as <a href="#" data-pick="${d.existing.id}">${esc(d.existing.name)}</a>.</span>` : '';
        if (!d.ok) { msg.innerHTML = '<span class="text-danger">' + esc(d.error) + '</span>' + ex; }
        else {
          if (isNew || !f('name').value.trim()) fill('name', d.trade_name);   // editing: the name you know them by stays (button below to take the GST one)
          fill('legal_name', d.legal_name); fill('address', d.address);
          const st = d.status ? ` <span class="badge ${/^active$/i.test(d.status) ? 'bg-success' : 'bg-danger'}">${esc(d.status)}</span>` : '';
          msg.innerHTML = `<span class="text-success"><i class="bi bi-check-circle"></i> Filled from GST records${st}</span>`
            + (!isNew && d.trade_name && f('name').value !== d.trade_name ? ` <button type="button" class="btn btn-link btn-sm p-0" data-act="trade">Use GST trade name "${esc(d.trade_name)}"</button>` : '')
            + (d.status && !/^active$/i.test(d.status) ? '<div class="text-danger fw-semibold">This GSTIN is not active — check with the supplier before buying on GST.</div>' : '') + ex;
          msg.querySelector('[data-act=trade]')?.addEventListener('click', () => fill('name', d.trade_name));
        }
        msg.querySelector('[data-pick]')?.addEventListener('click', e => { e.preventDefault(); choose(d.existing.id); });
      }
      box.querySelector('[data-act=search]').addEventListener('click', search);
      f('gstin').addEventListener('input', () => {
        const g = norm(f('gstin').value); msg.innerHTML = '';
        if (/^\d{2}/.test(g)) { f('state_code').value = g.slice(0, 2); stateName(); }
        if (isNew && validGstin(g) && g !== lastG) search();   // a full GSTIN typed / pasted: search at once
      });
      box.querySelector('[data-act=cancel]').addEventListener('click', () => { isNew ? (sel.value ? load(sel.value) : host.innerHTML = '') : render(s); });
      box.querySelector('[data-act=save]').addEventListener('click', async e => {
        const btn = e.currentTarget; if (btn.disabled) return; btn.disabled = true; err.textContent = '';
        const fields = {id: s.id || 0}; box.querySelectorAll('[data-f]').forEach(el => fields[el.dataset.f] = el.value);
        const d = await post(o.api, fields); btn.disabled = false;
        if (!d.ok) { err.textContent = d.error; return; }
        if (d.created) {
          const ts = sel.tomselect, label = d.supplier.name + (d.supplier.gstin ? ' · ' + d.supplier.gstin : '');
          if (ts) { ts.addOption({value: String(d.supplier.id), text: label}); ts.refreshOptions(false); }
          else { const op = new Option(label, d.supplier.id); sel.add(op); }
        } else {
          const ts = sel.tomselect;
          const label = d.supplier.name + (d.supplier.gstin ? ' · ' + d.supplier.gstin : '');
          if (ts && ts.options[String(d.supplier.id)]) ts.updateOption(String(d.supplier.id), {value: String(d.supplier.id), text: label});
          else { const op = [...sel.options].find(x => x.value === String(d.supplier.id)); if (op) op.text = label; }
        }
        choose(d.supplier.id, true);
        render(d.supplier);
        const ok = document.createElement('div'); ok.className = 'small text-success mt-1';
        ok.innerHTML = '<i class="bi bi-check"></i> ' + (d.created ? 'Supplier added and chosen for this purchase.' : 'Supplier details saved.');
        host.firstElementChild.appendChild(ok);
      });
      if (searchNow) search(); else (isNew ? f('gstin') : f('name')).focus();
    }

    function choose(id, quiet) {
      const v = String(id), ts = sel.tomselect;
      if (ts) ts.setValue(v, !!quiet); else sel.value = v;
      if (quiet) return;
      if (!ts) sel.dispatchEvent(new Event('change'));
    }

    sel.addEventListener('change', () => load(sel.value));
    if (o.addBtn) {
      if (!o.canCreate) o.addBtn.classList.add('d-none');
      o.addBtn.addEventListener('click', e => { e.preventDefault(); editor(null); });
    }
    if (sel.value) load(sel.value);
    return {reload: () => load(sel.value), add: () => editor(null)};
  };
})();
