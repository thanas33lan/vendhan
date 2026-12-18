/*
 * App 1.67 — one list for every drop-down of the app: a <select> opens as a sheet with a search box, big rows and the chosen
 * one ticked, instead of Android's grey list. Nothing to do per drop-down: the <select> stays in its form and fires "change".
 *   pickBox({ title, items: [{v, t, d, g}], value, onPick(v, item) })      or  load: async q => items  (searched by the server)
 * Fields with suggestions (<input list=…>) get the same kind of list under them.
 */
const pickFold = s => String(s).toLowerCase().normalize('NFC').replace(/\s+/g, ' ').trim();
/** Every typed word must be somewhere in the row; names that start with the text come first. */
function pickFind(items, q) {
  const w = pickFold(q).split(' ').filter(Boolean); if (!w.length) return items;
  const digits = q.replace(/\D/g, ''), hit = [];
  for (const it of items) {
    const n = pickFold(it.t), all = n + ' ' + pickFold(it.d || ''), num = digits.length > 2 && !/[^\d\s+-]/.test(q) && String(it.d || it.t).replace(/\D/g, '').includes(digits);
    if (num || w.every(x => all.includes(x))) hit.push([n.startsWith(w[0]) ? 0 : n.split(' ').some(p => p.startsWith(w[0])) ? 1 : 2, hit.length, it]);
  }
  return hit.sort((a, b) => a[0] - b[0] || a[1] - b[1]).map(x => x[2]);
}
function pickBox({ title = '', items = null, load = null, value = null, onPick, search, place = 'Type to search' }) {
  const d = document.createElement('dialog'); d.className = 'pick';
  const find = search ?? (!!load || items.length > 6), MAX = 150; let seq = 0, shown = [];
  d.innerHTML = `<div class="pick-c${find ? ' find' : ''}"><div class="pick-h"><h3></h3><button type="button" class="pick-x" aria-label="Close">${ic('x')}</button></div>
    ${find ? `<div class="pick-s">${ic('search')}<input type="search" placeholder="${esc(place)}" aria-label="${esc(place)}" autocomplete="off" autocapitalize="off" enterkeyhint="search"></div>` : ''}<div class="pick-l" role="listbox"></div></div>`;
  $('h3', d).textContent = title;
  const list = $('.pick-l', d), inp = $('input', d);
  const close = () => { if (!d.isConnected) return; window.pickCancel = null; d.close(); d.remove(); };
  const draw = (rows, q) => {
    shown = rows; let g = null;
    list.innerHTML = rows.slice(0, MAX).map((x, i) => `${!q && x.g && x.g !== g ? `<div class="pick-g">${esc(g = x.g)}</div>` : ''}<button type="button" class="pick-r ${String(x.v) === String(value) ? 'on' : ''}" role="option" aria-selected="${String(x.v) === String(value)}" data-i="${i}" ${x.off ? 'disabled' : ''}>
        <span class="grow"><b translate="no">${esc(x.t)}</b>${x.d || (q && x.g) ? `<small translate="no">${esc([x.d, q && x.g].filter(Boolean).join(' · '))}</small>` : ''}</span>${x.r ? `<em>${esc(x.r)}</em>` : ''}${String(x.v) === String(value) ? ic('check') : ''}</button>`).join('')
      + (rows.length > MAX ? '<p class="pick-n">Type more letters to see the rest</p>' : rows.length ? '' : '<p class="pick-n">Nothing found</p>');
  };
  const run = async () => {
    const q = inp ? inp.value.trim() : '', me = ++seq;
    if (!load) return draw(pickFind(items, q), q);
    try { const r = await load(q); if (me === seq && d.isConnected) draw(r, q); } catch (e) { if (me === seq) { shown = []; list.innerHTML = `<p class="pick-n">${esc(e.message)}</p>`; } }
  };
  list.onclick = e => { const b = e.target.closest('[data-i]'); if (!b) return; const x = shown[+b.dataset.i]; close(); onPick(x.v, x); };
  $('.pick-x', d).onclick = close;
  d.addEventListener('click', e => { e.stopPropagation(); if (e.target === d) close(); });
  d.addEventListener('cancel', e => { e.preventDefault(); close(); });
  d.addEventListener('keydown', e => {
    e.stopPropagation(); if (e.target !== inp) return;
    if (e.key === 'Enter') { e.preventDefault(); const b = $('[data-i]:not([disabled])', list); if (b && inp.value.trim()) b.click(); else inp.blur(); }
    if (e.key === 'ArrowDown') { e.preventDefault(); const b = $('[data-i]', list); if (b) b.focus(); }
  });
  if (inp) { inp.oninput = load ? debounce(run, 250) : run; list.addEventListener('touchstart', () => inp.blur(), { passive: true }); }   // scrolling the list puts the keyboard away
  if (load) list.innerHTML = '<div class="spin"></div>';
  run(); document.body.appendChild(d); window.pickCancel = close; d.showModal();
  if (inp && (load || items.length > 12)) inp.focus(); else { d.tabIndex = -1; d.focus(); }
  const on = $('.pick-r.on', list); if (on) on.scrollIntoView({ block: 'center' });
}

// ---------- every <select>
function pickSelect(s) {
  if (s.disabled || window.pickCancel) return;
  const items = [...s.options].filter(o => !o.hidden).map(o => { const [t, ...d] = o.text.trim().split(' · '); return { v: o.index, t, d: d.join(' · '), g: o.parentElement.tagName === 'OPTGROUP' ? o.parentElement.label : '', off: o.disabled }; });
  const lab = s.closest('.field'), head = lab && lab.querySelector(':scope > span');
  pickBox({ title: head ? head.textContent : s.getAttribute('aria-label') || uiT('Choose'), items, value: s.selectedIndex, onPick: i => {
    if (s.selectedIndex === i) return;
    s.selectedIndex = i; s.dispatchEvent(new Event('input', { bubbles: true })); s.dispatchEvent(new Event('change', { bubbles: true }));
  } });
}
const pickSel = e => { const s = e.target.closest && e.target.closest('select'); return s && !s.multiple && !(s.size > 1) ? s : null; };
document.addEventListener('mousedown', e => { if (pickSel(e)) e.preventDefault(); }, true);   // keeps Android's own list closed
document.addEventListener('click', e => { const s = pickSel(e); if (s) { e.preventDefault(); if (document.activeElement && document.activeElement.blur) document.activeElement.blur(); pickSelect(s); } }, true);
document.addEventListener('keydown', e => { const s = pickSel(e); if (s && ['Enter', ' ', 'ArrowDown', 'ArrowUp'].includes(e.key)) { e.preventDefault(); pickSelect(s); } }, true);

// ---------- fields with suggestions
document.addEventListener('focusin', e => {
  const f = e.target; if (!(f instanceof HTMLInputElement)) return;
  if (f.hasAttribute('list')) { f.dataset.sug = f.getAttribute('list'); f.removeAttribute('list'); f.autocomplete = 'off'; }
  const dl = f.dataset.sug && document.getElementById(f.dataset.sug); if (!dl || f.sugOn) return;
  f.sugOn = true;
  const all = [...dl.options].map(o => ({ v: o.value, t: o.value })).filter(x => x.t), box = document.createElement('div'); box.className = 'sug'; box.setAttribute('translate', 'no');
  let typed = false;
  const draw = () => {
    const rows = pickFind(all, typed ? f.value : '').filter(x => !typed || x.t !== f.value).slice(0, 40); box.hidden = !rows.length;
    box.innerHTML = rows.map(x => `<button type="button" tabindex="-1">${esc(x.t)}</button>`).join('');
  };
  const inp = () => { typed = true; draw(); };
  box.onmousedown = ev => ev.preventDefault();
  box.onclick = ev => { ev.preventDefault(); const b = ev.target.closest('button'); if (!b) return; f.value = b.textContent; f.dispatchEvent(new Event('input', { bubbles: true })); f.dispatchEvent(new Event('change', { bubbles: true })); f.blur(); };
  f.addEventListener('input', inp);
  f.addEventListener('blur', () => { f.removeEventListener('input', inp); box.remove(); f.sugOn = false; }, { once: true });
  draw(); f.insertAdjacentElement('afterend', box);
});
