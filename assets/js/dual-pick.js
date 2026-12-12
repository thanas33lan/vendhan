/* Two-panel bulk picker: left = not assigned, right = assigned. Tick many (Shift + click = a range, "Select all" = every row
 * the search shows), then Add / Remove; double click moves one row. Recently used first.
 *   const p = new DualPick(element, {rows: [{id, name, sub, last, off}], chosen: [ids], ordered: false, onChange: ids => …});
 *   p.ids()   the assigned ids. ordered = keep the order they were added in (a route's stops), otherwise the list's own order.
 * Rows come from admin/api/assign_list.php (includes/assign_list.php). */
(function () {
  'use strict';
  const T = (s, v) => window.t ? window.t(s, v) : Object.entries(v || {}).reduce((x, [k, n]) => x.split('{' + k + '}').join(n), s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const day = d => { const p = d.split('-'); return p[2] + '-' + MON[p[1] - 1] + '-' + p[0]; };
  const STEP = 150;   // rows drawn at a time; more as the list is scrolled

  window.DualPick = class {
    constructor(el, o) {
      this.el = el; this.o = o;
      this.byId = new Map(o.rows.map(r => [r.id, r]));
      this.chosen = new Set(o.chosen.map(Number).filter(id => this.byId.has(id)));
      this.az = [...o.rows].sort((a, b) => a.name.localeCompare(b.name));
      this.sort = 'recent';
      this.side = { l: { q: '', tick: new Set(), shown: STEP, last: null }, r: { q: '', tick: new Set(), shown: STEP, last: null } };
      const panel = (s, title) => `<div class="dp-panel" data-side="${s}">
          <div class="dp-head"><span class="fw-semibold">${esc(title)}</span> <span class="badge text-bg-light dp-n"></span>
            ${s === 'l' ? `<select class="form-select form-select-sm dp-sort" aria-label="${esc(T('Sort'))}"><option value="recent">${esc(T('Recently used first'))}</option><option value="az">${esc(T('Name A–Z'))}</option></select>` : ''}</div>
          <input type="search" class="form-control form-control-sm dp-q" placeholder="${esc(T('Search…'))}" aria-label="${esc(T('Search…'))}" autocomplete="off">
          <label class="dp-all"><input type="checkbox" class="form-check-input"> <span></span></label>
          <div class="dp-list"></div></div>`;
      el.classList.add('dp');
      el.innerHTML = panel('l', T('Not assigned')) +
        `<div class="dp-mid"><button type="button" class="btn btn-primary btn-sm" data-move="l"><span></span> <i class="bi bi-chevron-right"></i></button>
          <button type="button" class="btn btn-outline-danger btn-sm" data-move="r"><i class="bi bi-chevron-left"></i> <span></span></button></div>` + panel('r', T('Assigned'));
      for (const s of ['l', 'r']) {
        const p = this.panel(s), S = this.side[s], list = p.querySelector('.dp-list');
        p.querySelector('.dp-q').addEventListener('input', ev => { S.q = ev.target.value.trim().toLowerCase(); S.shown = STEP; S.tick.clear(); S.last = null; list.scrollTop = 0; this.draw(s); });
        p.querySelector('.dp-q').addEventListener('keydown', ev => { if (ev.key === 'Enter') ev.preventDefault(); });   // not the form
        p.querySelector('.dp-all input').addEventListener('change', ev => { S.tick = new Set(ev.target.checked ? this.list(s).map(r => r.id) : []); this.draw(s); });
        list.addEventListener('scroll', () => { if (list.scrollTop + list.clientHeight > list.scrollHeight - 200 && S.shown < this.list(s).length) { S.shown += STEP; this.draw(s); } });
        list.addEventListener('click', ev => {
          const box = ev.target.closest('input[type=checkbox]'); if (!box) return;
          const id = +box.value, ids = this.list(s).map(r => r.id), a = ids.indexOf(S.last), b = ids.indexOf(id);
          const range = ev.shiftKey && a >= 0 ? ids.slice(Math.min(a, b), Math.max(a, b) + 1) : [id];
          range.forEach(x => box.checked ? S.tick.add(x) : S.tick.delete(x));
          S.last = id;
          list.querySelectorAll('input').forEach(i => { i.checked = S.tick.has(+i.value); });   // keeps the focus where it is
          this.bar(s);
        });
        list.addEventListener('mousedown', ev => { if (ev.shiftKey || ev.detail > 1) ev.preventDefault(); });   // no text selection
        list.addEventListener('dblclick', ev => { const row = ev.target.closest('.dp-row'); if (row) this.move(s, [+row.dataset.id]); });
      }
      el.querySelector('.dp-sort').addEventListener('change', ev => { this.sort = ev.target.value; this.side.l.last = this.side.r.last = null; this.draw('l'); this.draw('r'); });
      el.querySelectorAll('[data-move]').forEach(b => b.addEventListener('click', () => this.move(b.dataset.move, [...this.side[b.dataset.move].tick])));
      this.draw('l'); this.draw('r');
    }
    panel(s) { return this.el.querySelector(`.dp-panel[data-side="${s}"]`); }
    ids() { return [...this.chosen]; }
    /** rows of a side that match its search */
    list(s) {
      const src = s === 'r' && this.o.ordered ? this.ids().map(id => this.byId.get(id)) : this.sort === 'az' ? this.az : this.o.rows;
      const words = this.side[s].q.split(/\s+/).filter(Boolean);
      return src.filter(r => this.chosen.has(r.id) === (s === 'r') && (!words.length || (h => words.every(w => h.includes(w)))((r.name + ' ' + (r.sub || '')).toLowerCase())));
    }
    move(s, ids) {
      if (!ids.length) return;
      const set = new Set(ids);
      // added in the order the list shows them, whatever order they were ticked in
      if (s === 'l') this.list('l').filter(r => set.has(r.id)).forEach(r => this.chosen.add(r.id)); else ids.forEach(id => this.chosen.delete(id));
      for (const k of ['l', 'r']) { this.side[k].tick.clear(); this.side[k].last = null; this.draw(k); }
      if (this.o.onChange) this.o.onChange(this.ids());
    }
    draw(s) {
      const S = this.side[s], rows = this.list(s), box = this.panel(s).querySelector('.dp-list');
      box.innerHTML = rows.slice(0, S.shown).map(r => `<label class="dp-row" data-id="${r.id}"><input type="checkbox" class="form-check-input" value="${r.id}"${S.tick.has(r.id) ? ' checked' : ''}>
          <span class="dp-txt"><span class="dp-name" translate="no">${esc(r.name)}</span>${r.off ? ` <span class="badge text-bg-secondary">${esc(T('off'))}</span>` : ''}${r.sub ? `<span class="dp-sub" translate="no">${esc(r.sub)}</span>` : ''}</span>
          ${r.last ? `<span class="dp-last" title="${esc(T('Last used'))}">${day(r.last)}</span>` : ''}</label>`).join('')
        || `<div class="dp-none">${esc(S.q ? T('No match') : s === 'r' ? T('Nothing assigned yet') : T('Everything is assigned'))}</div>`;
      this.bar(s, rows);
    }
    bar(s, rows = this.list(s)) {
      const S = this.side[s], p = this.panel(s), all = p.querySelector('.dp-all input'), n = S.tick.size;
      p.querySelector('.dp-n').textContent = s === 'r' ? this.chosen.size : this.o.rows.length - this.chosen.size;
      p.querySelector('.dp-all span').textContent = n ? T('{n} selected', { n }) : T('Select all ({n})', { n: rows.length });
      all.checked = n > 0 && n === rows.length; all.indeterminate = n > 0 && n < rows.length; all.disabled = !rows.length;
      const b = this.el.querySelector(`[data-move="${s}"]`);
      b.disabled = !n; b.querySelector('span').textContent = T(s === 'l' ? 'Add' : 'Remove') + (n ? ' (' + n + ')' : '');
    }
  };
})();
