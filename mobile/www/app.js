/* Billora mobile app — one page, hash routes. Talks to the shop's own website: <shop>/admin/api/mobile.php
 * Saved per phone (localStorage): the shops signed in to (address, token, name, logo, edition, privileges) and the look. */
'use strict';
const APP_NAME = 'Billora';
const APP_VERSION = '1.3.2';
const $ = (s, el = document) => el.querySelector(s);
const app = $('#app');

// ------------------------------------------------------------------ storage
const store = {
  get(k, d) { try { const v = localStorage.getItem('bm.' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
  set(k, v) { try { localStorage.setItem('bm.' + k, JSON.stringify(v)); } catch (e) { /* private mode: works until closed */ } },
};
let shops = store.get('shops', []);          // [{base, token, shop:{name,logo,…}, user, edition, perms, themes}]
let cur = store.get('cur', 0);
const S = () => shops[cur] || null;
function saveShops() { store.set('shops', shops); store.set('cur', cur); }
const can = p => !!(S() && S().perms && S().perms[p]);

// ------------------------------------------------------------------ helpers
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const inr = (n, dp = 0) => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: dp, maximumFractionDigits: 2 });
const inr2 = n => inr(n, Math.abs(n % 1) > 0.004 ? 2 : 0);
function short(n) {
  const a = Math.abs(n), s = n < 0 ? '-' : '';
  if (a >= 1e7) return s + '₹' + +(a / 1e7).toFixed(1) + 'Cr';
  if (a >= 1e5) return s + '₹' + +(a / 1e5).toFixed(1) + 'L';
  if (a >= 1e3) return s + '₹' + +(a / 1e3).toFixed(1) + 'K';
  return s + '₹' + Math.round(a);
}
const qty = n => String(+Number(n).toFixed(3));
const ymd = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const dmy = s => { if (!s) return ''; const [y, m, d] = s.split('-'); return `${d}-${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+m - 1]}-${y.slice(2)}`; };
const initials = n => (String(n || '?').trim().match(/\S+/g) || ['?']).slice(0, 2).map(w => w[0]).join('').toUpperCase();
function toast(msg) { const t = $('#toast'); t.textContent = msg; t.classList.add('show'); clearTimeout(toast.t); toast.t = setTimeout(() => t.classList.remove('show'), 2600); }
const debounce = (fn, ms = 300) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

const ICONS = {
  home: '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
  users: '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M16 4a4 4 0 010 8M22 21c0-3-2-5-4-5.6"/>',
  box: '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
  truck: '<path d="M1 6h13v10H1z"/><path d="M14 9h4l3 3v4h-7"/><circle cx="5.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z"/>',
  back: '<path d="M15 18l-6-6 6-6"/>', search: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>', plus: '<path d="M12 5v14M5 12h14"/>',
  refresh: '<path d="M21 12a9 9 0 11-3-6.7L21 8"/><path d="M21 3v5h-5"/>', phone: '<path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6A19.8 19.8 0 012.1 4.2 2 2 0 014.1 2h3a2 2 0 012 1.7c.1 1 .4 1.9.7 2.8a2 2 0 01-.5 2.1L8 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.4c.9.3 1.8.6 2.8.7a2 2 0 011.7 2z"/>',
  chat: '<path d="M21 11.5a8.4 8.4 0 01-12.5 7.4L3 21l2.1-5.4A8.4 8.4 0 1121 11.5z"/>', cash: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
  edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 013 3L7 19l-4 1 1-4z"/>', file: '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M9 13h6M9 17h6"/>',
  lock: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/>', logout: '<path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
  check: '<path d="M20 6L9 17l-5-5"/>', alert: '<path d="M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
  bill: '<path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h4"/>',
  minus: '<path d="M5 12h14"/>', trash: '<path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>',
  x: '<circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>', shop: '<path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 01-6 0 3 3 0 01-6 0 3 3 0 01-6 0z"/><path d="M5 13v8h14v-8"/>',
};
const ic = (n, cls = '') => `<svg class="i ${cls}" viewBox="0 0 24 24" aria-hidden="true">${ICONS[n] || ''}</svg>`;

// ------------------------------------------------------------------ look (per phone)
const ACCENTS = { blue: '#2563eb', violet: '#7c3aed', teal: '#0d9488', green: '#16a34a', orange: '#ea580c', rose: '#e11d48' };
let look = store.get('look', { mode: 'auto', accent: 'blue', bg: 'illustrated' });
function doodles(hex) {   // the "illustrated" background: light line drawings of parts, boxes, bills and charts
  const c = encodeURIComponent(hex);
  const svg = `<svg xmlns='http://www.w3.org/2000/svg' width='220' height='220' viewBox='0 0 220 220' fill='none' stroke='${c}' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round' opacity='0.13'>`
    + `<circle cx='38' cy='40' r='12'/><circle cx='38' cy='40' r='4'/><path d='M38 22v-4M38 62v-4M20 40h-4M60 40h-4M25 27l-3-3M54 56l-3-3M25 53l-3 3M54 24l-3 3'/>`
    + `<path d='M150 24l22 12-22 12-22-12z M128 36v22l22 12 22-12V36 M150 48v22'/>`
    + `<rect x='96' y='96' width='34' height='44' rx='4'/><path d='M104 108h18M104 116h18M104 124h10'/>`
    + `<path d='M20 190v-26M32 190v-38M44 190v-18M56 190v-30' />`
    + `<path d='M170 150l14 14M166 154a8 8 0 1 1 8-8l-4 4 4 4z'/><circle cx='190' cy='196' r='6'/><path d='M180 196h-14'/>`
    + `<path d='M70 70h.01M200 90h.01M110 200h.01M10 110h.01' stroke-width='3'/></svg>`;
  return `url("data:image/svg+xml,${svg}")`;
}
function applyLook() {
  const s = S();
  const themed = !s || s.themes !== false;   // the edition decides (Demo: default look only)
  const L = themed ? look : { mode: look.mode, accent: 'blue', bg: 'plain' };
  const hex = ACCENTS[L.accent] || ACCENTS.blue;
  const dark = L.mode === 'dark' || (L.mode === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
  const root = document.documentElement;
  root.classList.toggle('dark', dark);
  root.style.setProperty('--brand', hex);
  root.style.setProperty('--brand-rgb', [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16)).join(', '));
  document.body.classList.toggle('bg-soft', L.bg === 'soft');
  document.body.style.backgroundImage = L.bg === 'illustrated' ? doodles(dark ? '#ffffff' : hex) : '';
  $('meta[name=theme-color]').content = dark ? '#111214' : '#f3f5f9';
}
matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', applyLook);

// ------------------------------------------------------------------ loading
let loading = 0;
/** Thin bar at the top while the app waits for the shop's website. */
function loadBar(d) { loading = Math.max(0, loading + d); document.body.classList.toggle('loading', loading > 0); }
/** A button that shows a spinner (and can't be pressed twice) while its work runs. */
function busy(btn, on, text) {
  if (!btn) return;
  if (on) { btn.dataset.html = btn.innerHTML; btn.disabled = true; btn.classList.add('busy'); btn.innerHTML = `<span class="bspin"></span>${esc(text || btn.textContent.trim())}`; }
  else { btn.disabled = false; btn.classList.remove('busy'); if (btn.dataset.html !== undefined) btn.innerHTML = btn.dataset.html; }
}

// ------------------------------------------------------------------ API
const apiUrl = (base, a) => base + 'admin/api/mobile.php?a=' + a;
async function call(base, a, body, token, params) {
  let url = apiUrl(base, a);
  if (params) for (const [k, v] of Object.entries(params)) if (v !== undefined && v !== null && v !== '') url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(v);
  const opt = { method: body ? 'POST' : 'GET', headers: { Accept: 'application/json' } };
  if (token) opt.headers['X-Auth-Token'] = token;
  if (body) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
  let res, data;
  loadBar(1);
  try {
    try { res = await fetch(url, opt); } catch (e) { throw new Error('No connection to the shop. Check the internet and the shop address.'); }
    try { data = await res.json(); } catch (e) { throw new Error(res.status === 404 ? 'This address is not a billing shop (or its software is too old).' : 'The shop did not answer properly (' + res.status + ').'); }
  } finally { loadBar(-1); }
  if (res.status === 401 && token) { signedOut(data.error); throw new Error(data.error || 'Please sign in again.'); }
  if (!res.ok || data.ok === false) throw new Error(data.error || 'Something went wrong (' + res.status + ').');
  return data;
}
const api = (a, params) => call(S().base, a, null, S().token, params);
const post = (a, body) => call(S().base, a, body, S().token);
function signedOut(msg) {
  if (!S()) return;
  S().token = null; saveShops();
  if (msg) toast(msg);
  go('#/login');
}
/** "phoenix.example.com" -> "https://phoenix.example.com/"; keeps a sub-folder and an explicit http:// */
function normaliseBase(s) {
  s = s.trim().replace(/\s+/g, '');
  if (!s) return '';
  if (!/^https?:\/\//i.test(s)) s = 'https://' + s;
  s = s.replace(/\/admin\/.*$/i, '/').replace(/\/(index\.php)?$/i, '');
  return s + '/';
}
async function refreshMe() {   // privileges / edition / name may have changed on the web
  try { const r = await api('me'); Object.assign(S(), { shop: r.shop, user: r.user, edition: r.edition, perms: r.perms, themes: r.themes }); saveShops(); applyLook(); } catch (e) { /* offline: keep */ }
}

// ------------------------------------------------------------------ page frame
const TABS = [
  ['home', 'Home', 'home', () => true],
  ['bills', 'Billing', 'bill', () => can('bills.create') || can('bills.view')],
  ['customers', 'Customers', 'users', () => can('customers.view')],
  ['stock', 'Stock', 'box', () => can('items.view')],
  ['purchases', 'Purchases', 'truck', () => can('purchases.view') || can('suppliers.view')],
];
/** The shop's own logo, else the built-in one (img/logo.png) until the shop uploads theirs on the website or in Settings. */
function logoHtml(shop, cls = 'logo') {
  return `<img class="${cls}" src="${esc(shop && shop.logo ? shop.logo : 'img/logo.png')}" alt="" onerror="this.onerror=null;this.src='img/logo.png'">`;
}
const VENDOR_URL = 'https://codewemedia.com';
const creditHtml = () => `<p class="credit">Software by <a href="${VENDOR_URL}" target="_blank" rel="noopener">CodeWeMedia</a></p>`;
function frame(tab, { title, sub, back, action } = {}) {
  const s = S();
  const head = back
    ? `<button class="icon-btn" onclick="appBack()" aria-label="Back">${ic('back')}</button><h1>${esc(title)}${sub ? `<span class="sub">${esc(sub)}</span>` : ''}</h1>`
    : `${logoHtml(s.shop)}<h1>${esc(title || s.shop.name)}<span class="sub">${esc(sub ?? s.user.name + ' · ' + s.edition.label + (s.edition.demo_left != null ? ' · ' + s.edition.demo_left + ' min left' : ''))}</span></h1>`;
  const gear = back || tab === 'settings' ? '' : `<a class="icon-btn" href="#/settings" aria-label="Settings">${ic('gear')}</a>`;
  app.innerHTML = `<header class="top">${head}${action || ''}${gear}</header><main id="main"><div class="spin"></div></main>
    <nav class="tabs">${TABS.filter(t => t[3]()).map(t => `<a href="#/${t[0]}" class="${t[0] === tab ? 'on' : ''}">${ic(t[2])}${t[1]}</a>`).join('')}</nav>`;
  return $('#main');
}
function showError(main, e, retry) {
  main.innerHTML = `<div class="card empty">${ic('alert')}<p>${esc(e.message)}</p>${retry ? '<button class="btn light" id="retry">Try again</button>' : ''}</div>`;
  if (retry) $('#retry').onclick = retry;
}
async function openPdf(w, id, from, to, btn, fmt) {
  busy(btn, true, 'Opening…');
  try {
    toast('Opening PDF…');
    const r = await post('pdf_link', { w, id, from, to, fmt });
    window.open(r.url, '_system');   // the phone's browser / PDF viewer
  } catch (e) { toast(e.message); }
  finally { busy(btn, false); }
}

/** Bill or receipt PDF to WhatsApp: the app attaches the file (customer's chat when their number is known). */
async function shareBill(id, fmt, btn) {
  busy(btn, true, 'Preparing…');
  try {
    const r = await post('bill_share', { id, fmt });
    if (window.BilloraNative) { window.BilloraNative.sharePdf(r.url, r.file, r.text, r.phone || ''); toast('Opening WhatsApp…'); }
    else window.open('https://wa.me/' + (r.phone || '') + '?text=' + encodeURIComponent(r.text + '\n' + r.url), '_system');   // browser: link instead of file
  } catch (e) { toast(e.message); }
  setTimeout(() => busy(btn, false), 1200);
}
window.shareDone = (ok, msg) => { if (!ok) toast(msg || 'Could not share the PDF'); };
// ------------------------------------------------------------------ bottom sheet
function sheet(html, onMount) {
  const sh = $('#sheet'), card = $('.sheet-card', sh);
  card.innerHTML = '<div class="grab"></div>' + html;
  sh.hidden = false;
  history.pushState({ sheet: 1 }, '');   // the phone's back button closes the sheet
  onMount && onMount(card);
  const f = card.querySelector('input:not([type=hidden]):not([readonly])'); if (f && !f.dataset.nofocus) setTimeout(() => f.focus(), 250);
  return card;
}
/** Hides the sheet; when it also has to step back in history, resolves after that step (so a following hash change is not undone). */
function closeSheet(fromPop) {
  const sh = $('#sheet');
  if (sh.hidden) return Promise.resolve();
  sh.hidden = true;
  if (fromPop || !(history.state && history.state.sheet)) return Promise.resolve();
  return new Promise(ok => { addEventListener('popstate', () => setTimeout(ok), { once: true }); history.back(); });
}
$('#sheet').addEventListener('click', e => { if (e.target.closest('[data-close]')) closeSheet(); });
addEventListener('popstate', () => closeSheet(true));

/** Wires a form in a sheet: collects named fields, posts, shows the error inside. */
function sheetForm(card, action, done, extra) {
  const form = $('form', card);
  form.onsubmit = async ev => {
    ev.preventDefault();
    const body = Object.fromEntries(new FormData(form).entries());
    Object.assign(body, extra ? extra(form) : {});
    const btn = $('button[type=submit]', form); busy(btn, true, 'Saving…');
    try { const r = await post(action, body); await closeSheet(); done(r); }
    catch (e) { $('.err', form)?.remove(); form.insertAdjacentHTML('afterbegin', `<div class="err">${esc(e.message)}</div>`); busy(btn, false); }
  };
}
function chipGroup(name, opts, val) {
  return `<input type="hidden" name="${name}" value="${esc(val)}"><div class="chips" data-chips="${name}">`
    + opts.map(([v, l]) => `<button type="button" class="chip ${v === val ? 'on' : ''}" data-v="${esc(v)}">${esc(l)}</button>`).join('') + '</div>';
}
function wireChips(el, onChange) {
  el.querySelectorAll('[data-chips]').forEach(g => g.addEventListener('click', e => {
    const b = e.target.closest('.chip'); if (!b) return;
    g.querySelectorAll('.chip').forEach(c => c.classList.toggle('on', c === b));
    const h = el.querySelector(`input[name="${g.dataset.chips}"]`); if (h) h.value = b.dataset.v;
    onChange && onChange(g.dataset.chips, b.dataset.v);
  }));
}

// ------------------------------------------------------------------ charts (one series each, accent colour; tap a bar for its value)
function barChart(points, label) {
  const W = 320, H = 150, top = 18, bot = 22, n = points.length, max = Math.max(1, ...points.map(p => p.v));
  const nice = (() => { const p = Math.pow(10, Math.floor(Math.log10(max))); return Math.ceil(max / p * 2) / 2 * p; })();
  const slot = W / n, bw = Math.min(30, slot * 0.56), ch = H - top - bot;
  let g = '';
  for (let i = 0; i <= 2; i++) { const y = top + ch - ch * i / 2; g += `<line class="grid" x1="0" x2="${W}" y1="${y}" y2="${y}"/>` + (i ? `<text class="ax" x="0" y="${y - 4}">${short(nice * i / 2)}</text>` : ''); }
  points.forEach((p, i) => {
    const h = Math.max(p.v > 0 ? 3 : 0, ch * p.v / nice), x = slot * i + (slot - bw) / 2, y = top + ch - h, r = Math.min(4, h);
    const last = i === n - 1;
    g += h ? `<path class="bar ${last ? '' : ''}" d="M${x},${top + ch} V${y + r} q0,-${r} ${r},-${r} h${bw - 2 * r} q${r},0 ${r},${r} V${top + ch} Z"/>` : '';
    g += `<text class="ax" x="${x + bw / 2}" y="${H - 6}" text-anchor="middle">${esc(p.m)}</text>`;
    if (last && p.v > 0) g += `<text class="val" x="${x + bw / 2}" y="${y - 5}" text-anchor="middle">${short(p.v)}</text>`;
    g += `<rect class="hit" data-i="${i}" x="${slot * i}" y="0" width="${slot}" height="${H}"/>`;
  });
  const id = 'c' + Math.random().toString(36).slice(2, 8);
  setTimeout(() => {
    const svg = document.getElementById(id); if (!svg) return;
    const cap = svg.previousElementSibling;
    const show = i => { cap.innerHTML = `<b>${esc(points[i].m)}</b> · ${esc(label)} ${inr(points[i].v)}`; svg.querySelectorAll('.bar').forEach((b, j) => b.classList.toggle('dim', j !== i)); };
    svg.addEventListener('click', e => { const r = e.target.closest('.hit'); if (r) show(+r.dataset.i); });
  });
  return `<div class="chart-cap">Tap a bar to see its amount</div><svg id="${id}" class="chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(label)} by month">${g}</svg>`;
}
function hbars(rows, href) {
  const max = Math.max(1, ...rows.map(r => r.v));
  return rows.map(r => `<a class="hb" href="${href(r)}"><span class="n">${esc(r.name)}</span><span class="v">${inr(r.v)}</span>
    <span class="track"><span class="fill" style="width:${Math.max(2, r.v / max * 100)}%;display:block"></span></span></a>`).join('');
}
const STOCK_STATES = [['ok', 'In stock', 'var(--good)', 'check'], ['low', 'Running low', 'var(--warn)', 'alert'], ['out', 'Out of stock', 'var(--bad)', 'x']];
function stockBlock(c) {
  const tot = Math.max(1, c.ok + c.low + c.out);
  return `<div class="seg" role="img" aria-label="${c.ok} in stock, ${c.low} low, ${c.out} out">${STOCK_STATES.map(([k, , col]) => c[k] ? `<i style="width:${c[k] / tot * 100}%;background:${col}"></i>` : '').join('')}</div>
    <div class="legend3">${STOCK_STATES.map(([k, l, col]) => `<a href="#/stock/${k}"><span class="k"><i style="background:${col}"></i>${l}</span><span class="c num">${c[k]}</span></a>`).join('')}</div>`;
}

// ------------------------------------------------------------------ screens
const routes = {};

routes.login = () => {
  const known = shops.filter(s => s.token);
  const last = S();
  app.innerHTML = `<div class="login">
    <div class="brandmark"><img src="img/logo.png" alt=""><b>${APP_NAME}</b></div>
    <h1>Sign in</h1><p class="lead">Your shop's website, username and password.</p>
    ${known.length ? `<div class="shops">${shops.map((s, i) => s.token ? `<button class="shop-pill" data-i="${i}">${logoHtml(s.shop)}${esc(s.shop.name)}</button>` : '').join('')}</div>` : ''}
    <form id="lf" autocomplete="on">
      <label class="field"><span>Shop website</span><input name="site" inputmode="url" autocapitalize="off" autocorrect="off" placeholder="yourshop.com" required value="${esc(last ? last.base.replace(/^https:\/\//, '').replace(/\/$/, '') : '')}"></label>
      <label class="field"><span>Username</span><input name="username" autocapitalize="off" autocorrect="off" autocomplete="username" required value="${esc(last?.user?.username || '')}"></label>
      <label class="field"><span>Password</span><input name="password" type="password" autocomplete="current-password" required></label>
      <button class="btn" type="submit">Sign in</button>
    </form>
    ${creditHtml()}<p class="small muted" style="text-align:center;margin:0">Version ${APP_VERSION}</p></div>`;
  app.querySelectorAll('.shop-pill').forEach(b => b.onclick = () => { cur = +b.dataset.i; saveShops(); applyLook(); go('#/home'); });
  const f = $('#lf');
  if (last) f.password.focus();
  f.onsubmit = async e => {
    e.preventDefault();
    $('.err', f)?.remove();
    const btn = $('button', f); busy(btn, true, 'Signing in…');
    const base = normaliseBase(f.site.value);
    try {
      const r = await call(base, 'login', { username: f.username.value.trim(), password: f.password.value, device: navigator.userAgent.slice(0, 100) });
      const entry = { base, token: r.token, shop: r.shop, user: r.user, edition: r.edition, perms: r.perms, themes: r.themes };
      const i = shops.findIndex(s => s.base === base && s.user?.username === r.user.username);
      if (i >= 0) { shops[i] = entry; cur = i; } else { shops.push(entry); cur = shops.length - 1; }
      saveShops(); applyLook();
      go('#/home');
    } catch (err) {
      f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`);
      busy(btn, false);
    }
  };
};

routes.home = async () => {
  const main = frame('home', { action: `<button class="icon-btn" id="rf" aria-label="Refresh">${ic('refresh')}</button>` });
  $('#rf').onclick = () => { $('#rf').classList.add('turning'); routes.home(); };
  let d;
  try { d = await api('dashboard'); } catch (e) { return showError(main, e, routes.home); }
  const hr = new Date().getHours();
  let h = `<p class="muted small" style="margin:4px 0 0">Good ${hr < 12 ? 'morning' : hr < 17 ? 'afternoon' : 'evening'}, ${esc(S().user.name)} · ${dmy(d.today)}</p>`;
  if (can('bills.create')) h += `<div class="btns quick"><a class="btn light" href="#/bill/gst">${ic('bill')}GST bill</a><a class="btn light" href="#/bill/cash">${ic('cash')}Cash bill</a></div>`;
  h += '<div class="tiles">';
  if (d.sales) h += `<div class="tile hero"><div class="l">Today's sales</div><div class="v">${inr(d.sales.today)}</div><div class="s">${d.sales.bills_today} bill${d.sales.bills_today === 1 ? '' : 's'} today · ${inr(d.sales.month)} this month</div></div>`;
  if (d.pending) h += `<a class="tile" href="#/customers/due"><div class="l">Pending dues</div><div class="v due">${short(d.pending.total)}</div><div class="s">${d.pending.customers} customers</div></a>`;
  if (d.purchases) h += `<a class="tile" href="#/purchases"><div class="l">Purchases this month</div><div class="v">${short(d.purchases.month)}</div><div class="s">from suppliers</div></a>`;
  if (d.stock) h += `<a class="tile" href="#/stock/low"><div class="l">Running low</div><div class="v" style="color:#b07800">${d.stock.low}</div><div class="s">products</div></a>
                     <a class="tile" href="#/stock/out"><div class="l">Out of stock</div><div class="v" style="color:var(--bad)">${d.stock.out}</div><div class="s">products</div></a>`;
  h += '</div>';
  if (d.sales) h += `<div class="card"><h2>Sales · last 6 months</h2>${barChart(d.sales.chart, 'Sales')}</div>`;
  if (d.pending) h += `<div class="card"><h2>Pending dues <a class="more" href="#/customers/due">All</a></h2>${d.pending.top.length ? hbars(d.pending.top, r => '#/customer/' + r.id) : '<div class="empty">No pending dues 🎉</div>'}</div>`;
  if (d.purchases) h += `<div class="card"><h2>Purchases · last 6 months <a class="more" href="#/purchases">Suppliers</a></h2>${barChart(d.purchases.chart, 'Purchases')}
      ${d.purchases.suppliers.length ? `<h2 style="margin-top:14px">Top suppliers</h2>${hbars(d.purchases.suppliers, r => '#/supplier/' + r.id)}` : ''}</div>`;
  if (d.stock) h += `<div class="card"><h2>Stock · ${d.stock.total} products <a class="more" href="#/stock">Open</a></h2>${stockBlock(d.stock)}</div>`;
  main.innerHTML = h;
};

// ---------- customers
routes.customers = async (arg) => {
  const main = frame('customers', { title: 'Customers', sub: '' });
  let sort = arg === 'due' ? 'due' : 'name', q = '';
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="Name, phone or vehicle"></div>
    <div class="chips">${chipGroup('sort', [['name', 'A – Z'], ['due', 'Highest due']], sort)}</div><div id="res"><div class="spin"></div></div>
    ${can('customers.create') ? `<button class="fab" id="add" aria-label="Add customer">${ic('plus')}</button>` : ''}`;
  wireChips(main, (k, v) => { sort = v; load(); });
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('customers', { q, sort });
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(c => `<a class="row" href="#/customer/${c.id}"><span class="av">${esc(initials(c.name))}</span>
        <span class="grow"><div class="t">${esc(c.name)}</div><div class="d">${esc(c.phone || '')}${c.last_bill ? ' · last bill ' + dmy(c.last_bill) : ''}</div></span>
        <span class="right"><div class="b num ${c.balance > 0.5 ? 'due' : c.balance < -0.5 ? 'adv' : 'muted'}">${Math.abs(c.balance) > 0.5 ? inr(Math.abs(c.balance)) : '—'}</div>
        <div class="d">${c.balance > 0.5 ? 'due' : c.balance < -0.5 ? 'advance' : 'settled'}</div></span></a>`).join('')}</div>` : '<div class="card empty">No customers found</div>';
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#add')) $('#add').onclick = () => customerForm(null);
  load();
};

function customerForm(c) {
  const card = sheet(`<h3>${c ? 'Edit customer' : 'New customer'}</h3><form>
    <label class="field"><span>Name</span><input name="name" required value="${esc(c?.name || '')}"></label>
    <label class="field"><span>Phone</span><input name="phone" inputmode="tel" value="${esc(c?.phone || '')}"></label>
    <div class="field"><span>Type</span>${chipGroup('type', [['retail', 'Retail'], ['dealer', 'Dealer / Wholesale']], c?.type || 'retail')}</div>
    <label class="field"><span>GSTIN (optional)</span><input name="gstin" autocapitalize="characters" value="${esc(c?.gstin || '')}"></label>
    <label class="field"><span>Address</span><textarea name="address" rows="2">${esc(c?.address || '')}</textarea></label>
    <label class="field"><span>Opening balance (old dues before this software)</span><input name="opening_balance" inputmode="decimal" value="${c ? esc(c.opening_balance) : ''}" placeholder="0"></label>
    <button class="btn" type="submit">Save</button></form>`);
  wireChips(card);
  sheetForm(card, 'customer_save', r => { toast('Customer saved'); c ? routes.customer(String(c.id)) : (location.hash = '#/customer/' + r.id); }, () => (c ? { id: c.id } : {}));
}

function periodRange(p) {
  const n = new Date(), y = n.getFullYear(), m = n.getMonth();
  if (p === 'month') return [ymd(new Date(y, m, 1)), ''];
  if (p === 'last') return [ymd(new Date(y, m - 1, 1)), ymd(new Date(y, m, 0))];
  if (p === 'fy') return [ymd(new Date(m >= 3 ? y : y - 1, 3, 1)), ''];
  return ['', ''];
}

routes.customer = async (id, tabArg) => {
  const main = frame('customers', { back: true, title: 'Customer' });
  let r;
  try { r = await api('customer', { id }); } catch (e) { return showError(main, e, () => routes.customer(id)); }
  const c = r.customer, s = S();
  $('.top h1').innerHTML = esc(c.name) + `<span class="sub">${esc(c.phone || (c.type === 'dealer' ? 'Dealer' : 'Retail'))}</span>`;
  const msg = c.balance > 0.5 ? `Dear ${c.name}, your pending balance with ${s.shop.name} is ${inr2(c.balance)}. Kindly pay at the earliest. Thank you.` : `Hello ${c.name}, greetings from ${s.shop.name}.`;
  let tab = tabArg === 'ledger' || !can('bills.view') ? 'ledger' : 'bills', period = 'fy';
  main.innerHTML = `<div class="tile hero" style="margin-top:8px"><div class="l">${c.balance < -0.5 ? 'Advance with us' : 'Balance due'}</div>
      <div class="v">${inr2(Math.abs(c.balance))}</div><div class="s">${c.bills} bill${c.bills === 1 ? '' : 's'}${c.gstin ? ' · GSTIN ' + esc(c.gstin) : ''}</div></div>
    <div class="btns">
      ${c.phone ? `<a class="btn light" href="tel:${esc(c.phone)}">${ic('phone')}Call</a>` : ''}
      ${c.wa ? `<a class="btn light" href="${esc(c.wa + encodeURIComponent(msg))}" target="_blank">${ic('chat')}WhatsApp</a>` : ''}
      ${can('customers.edit') ? `<button class="btn light" id="ed">${ic('edit')}Edit</button>` : ''}
    </div>
    ${can('payments.receive') ? `<button class="btn" id="pay" style="margin-top:8px">${ic('cash')}Receive payment</button>` : ''}
    <div class="chips" style="margin-top:14px">${chipGroup('tab', [...(can('bills.view') ? [['bills', 'Bills']] : []), ['ledger', 'Ledger']], tab)}</div>
    <div id="pane"></div>`;
  wireChips(main, (k, v) => { if (k === 'tab') { tab = v; pane(); } });
  if ($('#ed')) $('#ed').onclick = () => customerForm(c);
  if ($('#pay')) $('#pay').onclick = () => paymentForm(c, r.bills);
  const pane = async () => {
    const el = $('#pane');
    if (tab === 'bills') {
      el.innerHTML = r.bills.length ? `<div class="list">${r.bills.map(b => `<button class="row" data-bill="${b.id}"><span class="grow"><div class="t">${esc(b.invoice_no)}</div><div class="d">${dmy(b.invoice_date)}</div></span>
        <span class="right"><div class="b num">${inr2(b.total)}</div>${b.due > 0.5 ? `<span class="badge out">due ${inr2(b.due)}</span>` : '<span class="badge ok">paid</span>'}</span></button>`).join('')}</div>
        <p class="small muted" style="text-align:center">Tap a bill to see its details, PDF and WhatsApp</p>` : '<div class="card empty">No bills yet</div>';
      el.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => go('#/billview/' + b.dataset.bill));
      return;
    }
    el.innerHTML = `<div class="chips">${chipGroup('period', [['month', 'This month'], ['last', 'Last month'], ['fy', 'This year'], ['all', 'All']], period)}</div><div id="lg"><div class="spin"></div></div>`;
    wireChips(el, (k, v) => { period = v; ledger(); });
    const ledger = async () => {
      const lg = $('#lg'), [from, to] = periodRange(period);
      try {
        const L = await api('ledger', { id, from, to });
        const amt = r2 => r2.debit ? `<div class="b num due">+${inr2(r2.debit)}</div>` : `<div class="b num adv">−${inr2(r2.credit)}</div>`;
        lg.innerHTML = `<div class="list ledger">
          <div class="row sum"><span class="grow">Opening balance${from ? ' · ' + dmy(from) : ''}</span><span class="num">${inr2(L.opening)}</span></div>
          ${L.rows.map(x => `<${x.invoice_id && x.type === 'bill' ? `button data-bill="${x.invoice_id}"` : 'div'} class="row"><span class="grow"><div class="t" style="white-space:normal">${esc(x.text)}</div>
            <div class="d">${dmy(x.date)}${x.ref ? ' · ' + esc(x.ref) : ''}</div></span><span class="amt">${amt(x)}<div class="bal">bal ${inr2(x.balance)}</div></span></${x.invoice_id && x.type === 'bill' ? 'button' : 'div'}>`).join('')
            || '<div class="row muted">No entries in this period</div>'}
          <div class="row sum"><span class="grow">Bills ${inr2(L.debit)} · Received ${inr2(L.credit)}</span></div>
          <div class="row sum"><span class="grow">Closing balance</span><span class="num ${L.closing > 0.5 ? 'due' : ''}">${inr2(L.closing)}</span></div></div>
          <button class="btn light" id="stmt">${ic('file')}Statement PDF</button>`;
        lg.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => can('bills.view') && go('#/billview/' + b.dataset.bill));
        $('#stmt').onclick = e => openPdf('stmt', +id, from, to, e.currentTarget);
      } catch (e) { showError(lg, e, ledger); }
    };
    ledger();
  };
  pane();
};

function paymentForm(c, bills) {
  const open = bills.filter(b => b.due > 0.5);
  const card = sheet(`<h3>Receive payment</h3><p class="muted small" style="margin:-8px 0 14px">${esc(c.name)} · due ${inr2(Math.max(0, c.balance))}</p><form>
    <label class="field"><span>Amount received</span><input name="amount" inputmode="decimal" required placeholder="₹" value="${c.balance > 0.5 ? c.balance : ''}"></label>
    <div class="field"><span>Paid by</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Card', 'Card'], ['Bank', 'Bank'], ['Cheque', 'Cheque']], 'Cash')}</div>
    ${open.length ? `<label class="field"><span>Against bill</span><select name="invoice_id"><option value="">On account (no single bill)</option>
      ${open.map(b => `<option value="${b.id}">${esc(b.invoice_no)} · ${dmy(b.invoice_date)} · due ${inr2(b.due)}</option>`).join('')}</select></label>` : ''}
    <label class="field"><span>Date</span><input name="paid_on" type="date" value="${ymd(new Date())}" data-nofocus="1"></label>
    <label class="field"><span>Note (optional)</span><input name="note"></label>
    <button class="btn" type="submit">Save payment</button></form>`);
  wireChips(card);
  sheetForm(card, 'payment', r => { toast('Payment saved · balance ' + inr2(r.balance)); routes.customer(String(c.id)); }, () => ({ customer_id: c.id }));
}

// ---------- stock
routes.stock = async (f) => {
  const main = frame('stock', { title: 'Stock', sub: '' });
  let filter = ['ok', 'low', 'out'].includes(f) ? f : '', q = '';
  main.innerHTML = `<div id="cnt"></div><div class="search">${ic('search')}<input id="q" type="search" placeholder="Product, part no. or brand"></div><div id="res"><div class="spin"></div></div>`;
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('stock', { f: filter, q });
      const c = r.counts;
      $('#cnt').innerHTML = `<div class="tiles" style="grid-template-columns:repeat(4,1fr);gap:8px">${[['', 'All', c.total, 'var(--text)'], ['ok', 'In stock', c.ok, 'var(--good)'], ['low', 'Low', c.low, '#b07800'], ['out', 'Out', c.out, 'var(--bad)']]
        .map(([k, l, v, col]) => `<button class="tile" data-f="${k}" style="border:0;text-align:left;${filter === k ? 'box-shadow:0 0 0 2px var(--brand)' : ''}"><div class="l">${l}</div><div class="v" style="font-size:18px;color:${col}">${v}</div></button>`).join('')}</div>`;
      $('#cnt').querySelectorAll('[data-f]').forEach(b => b.onclick = () => { filter = b.dataset.f; load(); });
      const st = { ok: ['ok', 'In stock'], low: ['low', 'Low'], out: ['out', 'Out'] };
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map((it, i) => `<button class="row" data-i="${i}"><span class="grow"><div class="t">${esc(it.name)}</div>
        <div class="d">${esc([it.part, it.brand, it.rack ? 'Rack ' + it.rack : ''].filter(Boolean).join(' · '))}</div></span>
        <span class="right"><div class="b num">${qty(it.qty)} <span class="small muted">${esc(it.unit)}</span></div><span class="badge ${st[it.state][0]}">${st[it.state][1]}${it.low_at > 0 ? ' · alert ' + qty(it.low_at) : ''}</span></span></button>`).join('')}</div>
        ${r.rows.length >= 300 ? '<p class="small muted" style="text-align:center">First 300 shown — search to find more</p>' : ''}` : '<div class="card empty">Nothing here</div>';
      res.querySelectorAll('[data-i]').forEach(b => b.onclick = () => itemSheet(r.rows[+b.dataset.i], load));
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  load();
};

function itemSheet(it, reload) {
  const card = sheet(`<h3>${esc(it.name)}</h3>
    <div class="kv"><span>Part no.</span><span>${esc(it.part || '—')}</span></div>
    ${it.brand ? `<div class="kv"><span>Brand</span><span>${esc(it.brand)}</span></div>` : ''}
    <div class="kv"><span>In stock</span><span class="b">${qty(it.qty)} ${esc(it.unit)}</span></div>
    <div class="kv"><span>Selling price (with GST)</span><span>${inr2(it.price)}</span></div>
    ${it.cost !== null && it.cost !== undefined ? `<div class="kv"><span>Purchase price (with GST)</span><span>${inr2(it.cost)}</span></div>` : ''}
    ${it.mrp > 0 ? `<div class="kv"><span>MRP</span><span>${inr2(it.mrp)}</span></div>` : ''}
    ${it.rack ? `<div class="kv"><span>Rack</span><span>${esc(it.rack)}</span></div>` : ''}
    ${can('items.adjust') ? `<form id="adj" style="margin-top:16px"><div class="field"><span>Change stock</span>${chipGroup('mode', [['in', 'Add +'], ['out', 'Remove −'], ['set', 'Set count']], 'in')}</div>
      <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" required data-nofocus="1"></label>
      <label class="field"><span>Reason (optional)</span><input name="note" placeholder="Damaged, counted again…"></label>
      <button class="btn" type="submit">Update stock</button></form>` : ''}
    ${can('items.edit') ? `<form id="prc" style="margin-top:16px"><div style="display:grid;grid-template-columns:${it.cost != null ? '1fr 1fr' : '1fr'};gap:10px">
        <label class="field"><span>Selling price (with GST)</span><input name="sale" inputmode="decimal" value="${it.price}" required data-nofocus="1"></label>
        ${it.cost != null ? `<label class="field"><span>Purchase price (with GST)</span><input name="purchase" inputmode="decimal" value="${it.cost}" data-nofocus="1"></label>` : ''}</div>
      <button class="btn light" type="submit">${ic('edit')}Save prices</button></form>` : ''}
    ${can('items.edit') ? `<form id="lvl" style="margin-top:16px"><label class="field"><span>Alert me when stock falls to</span><input name="level" inputmode="decimal" value="${qty(it.low_at)}" data-nofocus="1"></label>
      <button class="btn light" type="submit">Save alert level</button></form>` : ''}`);
  wireChips(card);
  const wire = (sel, action, msg) => {
    const f = $(sel, card); if (!f) return;
    f.onsubmit = async e => {
      e.preventDefault();
      const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
      try { const r = await post(action, { item_id: it.id, ...Object.fromEntries(new FormData(f).entries()) }); await closeSheet(); toast(msg(r)); reload(); }
      catch (err) { $('.err', f)?.remove(); f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`); busy(btn, false); }
    };
  };
  wire('#adj', 'stock_adjust', r => 'Stock now ' + qty(r.qty) + ' ' + it.unit);
  wire('#lvl', 'low_level', () => 'Alert level saved');
  wire('#prc', 'item_prices', r => 'Prices saved · selling ' + inr2(r.price) + (r.cost != null ? ' · purchase ' + inr2(r.cost) : ''));
}

// ---------- purchases (suppliers → purchase bills → lines)
routes.purchases = async () => {
  const main = frame('purchases', { title: 'Purchases', sub: 'Suppliers' });
  let sort = 'bought', q = '';
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="Supplier name, phone or GSTIN"></div>
    <div class="chips">${chipGroup('sort', [['bought', 'Most bought'], ['due', 'We owe most'], ['name', 'A – Z']], sort)}</div><div id="res"><div class="spin"></div></div>`;
  wireChips(main, (k, v) => { sort = v; load(); });
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('suppliers', { q, sort });
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(s => `<a class="row" href="#/supplier/${s.id}"><span class="av">${esc(initials(s.name))}</span>
        <span class="grow"><div class="t">${esc(s.name)}</div><div class="d">${s.bills} bill${s.bills === 1 ? '' : 's'} · ${inr(s.purchased)}${s.last_bill ? ' · last ' + dmy(s.last_bill) : ''}</div></span>
        <span class="right"><div class="b num ${s.balance > 0.5 ? 'due' : 'muted'}">${s.balance > 0.5 ? inr(s.balance) : '—'}</div><div class="d">${s.balance > 0.5 ? 'to pay' : 'settled'}</div></span></a>`).join('')}</div>`
        : '<div class="card empty">No suppliers found</div>';
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  load();
};

routes.supplier = async (id) => {
  const main = frame('purchases', { back: true, title: 'Supplier' });
  let r;
  try { r = await api('supplier', { id }); } catch (e) { return showError(main, e, () => routes.supplier(id)); }
  const s = r.supplier;
  $('.top h1').innerHTML = esc(s.name) + `<span class="sub">${esc(s.phone || s.gstin || '')}</span>`;
  main.innerHTML = `<div class="tiles"><div class="tile"><div class="l">We owe</div><div class="v ${s.balance > 0.5 ? 'due' : ''}">${inr(s.balance)}</div></div>
      <div class="tile"><div class="l">Bought in all</div><div class="v">${short(s.purchased)}</div><div class="s">${s.bills} bills</div></div></div>
    ${s.phone ? `<div class="btns"><a class="btn light" href="tel:${esc(s.phone)}">${ic('phone')}Call</a></div>` : ''}
    <div class="card" style="padding-bottom:4px"><h2>Purchases · last 6 months</h2>${barChart(lastSix(r.purchases), 'Purchases')}</div>
    ${r.purchases.length ? `<div class="list">${r.purchases.map(p => `<a class="row" href="#/purchase/${p.id}"><span class="grow"><div class="t">${esc(p.bill_no || 'No bill no.')}</div><div class="d">${dmy(p.date)} · ${p.lines} item${p.lines === 1 ? '' : 's'}</div></span>
      <span class="b num">${inr2(p.total)}</span></a>`).join('')}</div>` : '<div class="card empty">No purchases yet</div>'}`;
};
function lastSix(list) {
  const n = new Date(), out = [];
  for (let i = 5; i >= 0; i--) { const d = new Date(n.getFullYear(), n.getMonth() - i, 1); out.push({ k: ymd(d).slice(0, 7), m: d.toLocaleString('en', { month: 'short' }), v: 0 }); }
  list.forEach(p => { const o = out.find(x => x.k === p.date.slice(0, 7)); if (o) o.v += p.total; });
  return out;
}

routes.purchase = async (id) => {
  const main = frame('purchases', { back: true, title: 'Purchase bill' });
  let r;
  try { r = await api('purchase', { id }); } catch (e) { return showError(main, e, () => routes.purchase(id)); }
  const p = r.purchase;
  $('.top h1').innerHTML = esc(p.bill_no || 'Purchase') + `<span class="sub">${esc(p.supplier)} · ${dmy(p.date)}</span>`;
  main.innerHTML = `<div class="list">${r.lines.map(l => `<div class="row"><span class="grow"><div class="t" style="white-space:normal">${esc(l.name)}</div>
      <div class="d">${esc(l.part || '')}${l.part ? ' · ' : ''}${qty(l.qty)} ${esc(l.unit || '')}${l.free > 0 ? ' + ' + qty(l.free) + ' free' : ''}${l.rate !== null ? ' × ' + inr2(l.rate) : ''} · GST ${+l.gst}%</div></span>
      ${l.amount !== null ? `<span class="b num">${inr2(l.amount)}</span>` : ''}</div>`).join('') || '<div class="row muted">No lines</div>'}</div>
    <div class="card">${p.subtotal ? `<div class="kv"><span>Before GST</span><span>${inr2(p.subtotal)}</span></div><div class="kv"><span>GST</span><span>${inr2(p.gst)}</span></div>` : ''}
      ${p.other ? `<div class="kv"><span>Other charges</span><span>${inr2(p.other)}</span></div>` : ''}<div class="kv b"><span>Total</span><span>${inr2(p.total)}</span></div>
      ${p.notes ? `<p class="small muted">${esc(p.notes)}</p>` : ''}</div>
    <a class="btn light" href="#/supplier/${p.supplier_id}">All bills of ${esc(p.supplier)}</a>`;
};

// ---------- settings: company details, look, shops
routes.settings = async () => {
  const main = frame('settings', { back: true, title: 'Settings' });
  const s = S(), themed = s.themes !== false;
  main.innerHTML = `<div class="card" style="display:flex;gap:12px;align-items:center">${logoHtml(s.shop)}<div style="min-width:0"><div class="b">${esc(s.shop.name)}</div>
      <div class="small muted">${esc(s.user.name)} (${esc(s.user.username)}) · <span class="badge ed">${esc(s.edition.label)}</span></div></div></div>
    <div class="card" id="co"><h2>Company details</h2><div class="spin"></div></div>
    <div class="card"><h2>Look of the app</h2>
      <div class="field"><span>Mode</span>${chipGroup('mode', [['auto', 'Auto'], ['light', 'Light'], ['dark', 'Dark']], look.mode)}</div>
      <div class="field"><span>Colour</span><div class="swatches">${Object.entries(ACCENTS).map(([k, v]) => `<button class="sw ${look.accent === k ? 'on' : ''}" data-acc="${k}" style="background:${v}" aria-label="${k}" ${themed ? '' : 'disabled'}></button>`).join('')}</div></div>
      <div class="field"><span>Background</span><div class="bgs">${[['plain', 'Plain'], ['soft', 'Soft glow'], ['illustrated', 'Illustrated']].map(([k, l]) =>
        `<button data-bg="${k}" class="${look.bg === k ? 'on' : ''}" ${themed ? '' : 'disabled'} style="${k === 'illustrated' ? 'background-image:' + doodles(ACCENTS[look.accent] || ACCENTS.blue).replace(/"/g, "'") : k === 'soft' ? 'background-image:radial-gradient(circle at 100% 0, rgba(var(--brand-rgb),.35), transparent 70%)' : ''}">${l}</button>`).join('')}</div></div>
      ${themed ? '' : `<div class="locked">${ic('lock')}Colours and backgrounds come with the Professional edition and above.</div>`}
    </div>
    <div class="card"><h2>Shops on this phone</h2><div class="list" style="box-shadow:none;margin:0">${shops.map((x, i) => `<button class="row" data-shop="${i}" style="padding-left:0;padding-right:0">${logoHtml(x.shop)}
      <span class="grow"><div class="t">${esc(x.shop.name)}</div><div class="d">${esc(x.base.replace(/^https?:\/\//, '').replace(/\/$/, ''))} · ${esc(x.user?.username || '')}${x.token ? '' : ' · signed out'}</div></span>${i === cur ? ic('check') : ''}</button>`).join('')}</div>
      <div class="btns"><a class="btn light" href="#/login" id="addshop">${ic('plus')}Add shop</a><button class="btn light" id="out">${ic('logout')}Sign out</button></div></div>
    ${creditHtml()}<p class="small muted" style="text-align:center;margin:0">Version ${APP_VERSION}</p>`;
  wireChips(main, (k, v) => { if (k === 'mode') { look.mode = v; store.set('look', look); applyLook(); } });
  main.querySelectorAll('[data-acc]').forEach(b => b.onclick = () => { look.accent = b.dataset.acc; store.set('look', look); applyLook(); routes.settings(); });
  main.querySelectorAll('[data-bg]').forEach(b => b.onclick = () => { look.bg = b.dataset.bg; store.set('look', look); applyLook(); routes.settings(); });
  main.querySelectorAll('[data-shop]').forEach(b => b.onclick = () => { cur = +b.dataset.shop; saveShops(); applyLook(); go(S().token ? '#/home' : '#/login'); });
  $('#addshop').onclick = e => { e.preventDefault(); cur = shops.length; saveShops(); go('#/login'); };
  $('#out').onclick = async () => {
    if (!confirm('Sign out of ' + s.shop.name + '?')) return;
    busy($('#out'), true, 'Signing out…');
    try { await post('logout', {}); } catch (e) { /* signed out here anyway */ }
    shops.splice(cur, 1); cur = 0; saveShops(); go('#/login');
  };
  companyCard();
};

async function companyCard() {
  const box = $('#co');
  let r;
  try { r = await api('company'); } catch (e) { return showError(box, e, companyCard); }
  const c = r.company, ro = r.can_edit ? '' : 'readonly';
  const F = (k, l, extra = '') => `<label class="field"><span>${l}</span><input name="${k}" value="${esc(c[k])}" ${ro} ${extra} data-nofocus="1"></label>`;
  box.innerHTML = `<h2>Company details</h2><form id="cf">
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px">${r.logo ? `<img class="logo" src="${esc(r.logo)}" style="width:56px;height:56px" alt="">` : logoHtml(S().shop)}
      ${r.can_edit ? `<label class="btn light" style="width:auto">Change logo<input type="file" accept="image/*" id="logo" hidden></label>` : ''}</div>
    ${F('company_name', 'Shop name', 'required')}${F('company_tagline', 'Tagline')}
    <label class="field"><span>Address</span><textarea name="company_address" rows="3" ${ro}>${esc(c.company_address)}</textarea></label>
    ${F('company_phone', 'Phone', 'inputmode="tel"')}${F('company_email', 'Email', 'inputmode="email" autocapitalize="off"')}${F('company_gstin', 'GSTIN', 'autocapitalize="characters"')}
    <div style="display:grid;grid-template-columns:2fr 1fr;gap:10px">${F('company_state', 'State')}${F('company_state_code', 'State code', 'inputmode="numeric"')}</div>
    ${r.can_edit ? '<button class="btn" type="submit">Save company details</button><p class="small muted">These print on every bill. The change is for the whole shop (website too).</p>' : '<p class="small muted">Only the admin can change these.</p>'}</form>`;
  if (!r.can_edit) return;
  const f = $('#cf');
  f.onsubmit = async e => {
    e.preventDefault();
    const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
    try { const x = await post('company_save', Object.fromEntries(new FormData(f).entries())); S().shop = x.shop; saveShops(); toast('Company details saved'); routes.settings(); }
    catch (err) { toast(err.message); busy(btn, false); }
  };
  $('#logo').onchange = async e => {
    const file = e.target.files[0]; if (!file) return;
    toast('Uploading logo…');
    try {
      const data = await shrink(file, 600);
      const x = await post('logo_save', { image: data });
      S().shop = x.shop; saveShops(); toast('Logo saved'); routes.settings();
    } catch (err) { toast(err.message); }
  };
}
/** Picture -> PNG data URL, at most max px wide/high (keeps uploads small on mobile data). */
function shrink(file, max) {
  return new Promise((ok, bad) => {
    const img = new Image();
    img.onload = () => {
      const k = Math.min(1, max / Math.max(img.width, img.height));
      const cv = document.createElement('canvas'); cv.width = Math.round(img.width * k); cv.height = Math.round(img.height * k);
      cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height);
      URL.revokeObjectURL(img.src); ok(cv.toDataURL('image/png'));
    };
    img.onerror = () => bad(new Error('That file is not a picture.'));
    img.src = URL.createObjectURL(file);
  });
}

// ---------- billing: new GST / cash bill
let leaveGuard = null;   // a screen with unsaved work can hold the back button once (see appBack)
routes.bills = async () => {
  const main = frame('bills', { title: 'Billing', sub: '' });
  main.innerHTML = `${can('bills.create') ? `<div class="newbill">
      <a class="nb gst" href="#/bill/gst">${ic('bill')}<b>GST bill</b><span>Tax invoice with CGST / SGST</span></a>
      <a class="nb cash" href="#/bill/cash">${ic('cash')}<b>Cash bill</b><span>No GST · estimate / cash sale</span></a></div>` : ''}
    <div class="card" style="padding-bottom:4px"><h2>Recent bills</h2><div id="rb"><div class="spin"></div></div></div>`;
  const load = async () => {
    const el = $('#rb');
    try {
      const r = await api('bill_start');
      el.innerHTML = r.recent.length ? `<div class="list" style="box-shadow:none;margin:0 -14px">${r.recent.map(b => `<button class="row" data-bill="${b.id}">
          <span class="grow"><div class="t">${esc(b.no)} <span class="badge ${b.type === 'gst' ? 'ed' : ''}">${b.type === 'gst' ? 'GST' : 'Cash'}</span></div>
          <div class="d">${esc(b.customer)} · ${dmy(b.date)}</div></span>
          <span class="right"><div class="b num">${inr2(b.total)}</div><span class="badge ${b.status === 'paid' ? 'ok' : 'out'}">${b.status}</span></span></button>`).join('')}</div>
        <p class="small muted" style="text-align:center">Tap a bill to see its details, PDF and WhatsApp</p>` : '<div class="empty">No bills yet</div>';
      el.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => go('#/billview/' + b.dataset.bill));
    } catch (e) { showError(el, e, load); }
  };
  load();
};

routes.bill = async (kind) => {
  const type = kind === 'cash' ? 'non_gst' : 'gst';
  const main = frame('bills', { back: true, title: type === 'gst' ? 'New GST bill' : 'New cash bill', sub: dmy(ymd(new Date())) });
  if (!can('bills.create')) return showError(main, new Error('Your login may not make bills. Ask the admin.'));
  let start;
  try { start = await api('bill_start'); } catch (e) { return showError(main, e, () => routes.bill(kind)); }
  const B = { cust: null, lines: [], extra: 0, mode: 'Cash', paid: '', notes: '' };   // cust: {id, name, type, phone} or null = walk-in
  let warnAt = 0;
  leaveGuard = () => {
    if (!B.lines.length || Date.now() - warnAt < 2500) return true;
    warnAt = Date.now(); toast('Press back again to discard this bill'); return false;
  };
  const r2 = n => Math.round(n * 100) / 100;
  const lineAmt = l => Math.max(0, r2(l.qty * l.rate - l.disc));
  const totals = () => {
    const gross = B.lines.reduce((t, l) => t + lineAmt(l), 0), after = Math.max(0, gross - B.extra);
    let gst = 0;
    if (type === 'gst' && gross > 0) gst = B.lines.reduce((t, l) => t + lineAmt(l) - lineAmt(l) / (1 + l.gst / 100), 0) * after / gross;
    const total = Math.round(after);
    return { gross, after, gst, total, round: total - after };
  };
  const custLabel = () => B.cust ? B.cust.name : (type === 'gst' && start.direct_id ? 'Walk-in (day bill)' : 'Walk-in customer');
  const draw = () => {
    const t = totals();
    main.innerHTML = `<button class="card custpick" id="cust">${B.cust ? `<span class="av">${esc(initials(B.cust.name))}</span>` : `<span class="av">${ic('users')}</span>`}
        <span class="grow"><span class="l">Customer</span><b>${esc(custLabel())}</b>${B.cust && B.cust.type === 'dealer' ? '<span class="badge ed">Dealer price</span>' : ''}</span><span class="muted small">Change</span></button>
      <div class="list" id="lines">${B.lines.map((l, i) => `<div class="row bl"><button class="grow" data-edit="${i}" style="all:unset;flex:1;min-width:0">
          <div class="t" style="white-space:normal">${esc(l.name)}</div>
          <div class="d">${inr2(l.rate)}${l.disc ? ' − ' + inr2(l.disc) : ''}${type === 'gst' ? ' · GST ' + (+l.gst) + '%' : ''}${l.stock !== null && l.qty > l.stock ? ' · <span class="due">only ' + qty(l.stock) + ' in stock</span>' : ''}</div></button>
          <span class="right"><div class="b num">${inr2(lineAmt(l))}</div>
          <div class="step"><button data-dec="${i}" aria-label="Less">${ic(l.qty <= 1 ? 'trash' : 'minus')}</button><span class="num">${qty(l.qty)}</span><button data-inc="${i}" aria-label="More">${ic('plus')}</button></div></span></div>`).join('')
        || `<div class="empty">No products yet</div>`}</div>
      <button class="btn light" id="addp">${ic('plus')}Add product</button>
      ${B.lines.length ? `<div class="card">
        <div class="kv"><span>Items (${B.lines.length})</span><span>${inr2(t.gross)}</span></div>
        <label class="kv"><span>Discount on the bill</span><input id="extra" class="mini" inputmode="decimal" placeholder="0" value="${B.extra || ''}"></label>
        ${type === 'gst' ? `<div class="kv"><span>GST included</span><span>${inr2(t.gst)}</span></div>` : ''}
        ${Math.abs(t.round) > 0.004 ? `<div class="kv"><span>Round off</span><span>${(t.round > 0 ? '+' : '−') + inr2(Math.abs(t.round))}</span></div>` : ''}
        <div class="kv total"><span>Total</span><span>${inr(t.total)}</span></div></div>
      <div class="card"><div class="field"><span>Payment</span>${chipGroup('mode', start.modes.map(m => [m, m === 'Bank Transfer' ? 'Bank' : m]), B.mode)}</div>
        ${B.mode === 'Credit' ? `<p class="small muted" style="margin:0">Nothing paid now · ${inr(t.total)} goes to the customer's dues.</p>`
          : `<label class="field" style="margin:0"><span>Amount paid now</span><input id="paid" inputmode="decimal" placeholder="${t.total}" value="${esc(B.paid)}"></label>`}
        <label class="field" style="margin:12px 0 0"><span>Note on the bill (optional)</span><input id="notes" value="${esc(B.notes)}"></label></div>
      <button class="btn big" id="save">${ic('check')}Save bill · ${inr(t.total)}</button>` : ''}`;
    $('#cust').onclick = pickCustomer;
    $('#addp').onclick = pickProduct;
    main.querySelectorAll('[data-inc]').forEach(b => b.onclick = () => { B.lines[+b.dataset.inc].qty++; draw(); });
    main.querySelectorAll('[data-dec]').forEach(b => b.onclick = () => { const l = B.lines[+b.dataset.dec]; if (l.qty <= 1) B.lines.splice(+b.dataset.dec, 1); else l.qty--; draw(); });
    main.querySelectorAll('[data-edit]').forEach(b => b.onclick = () => editLine(+b.dataset.edit));
    wireChips(main, (k, v) => { if (k === 'mode') { B.mode = v; draw(); } });
    const ex = $('#extra'); if (ex) ex.onchange = () => { B.extra = Math.max(0, parseFloat(ex.value) || 0); draw(); };
    const pd = $('#paid'); if (pd) pd.oninput = () => { B.paid = pd.value; };
    const nt = $('#notes'); if (nt) nt.oninput = () => { B.notes = nt.value; };
    const sv = $('#save'); if (sv) sv.onclick = save;
  };
  const addItem = (it, price, q) => {
    const rate = price ?? it.price, l = B.lines.find(x => x.item_id === it.id && x.rate === rate);
    if (l) l.qty += q || 1; else B.lines.push({ item_id: it.id, name: it.name, qty: q || 1, rate, disc: 0, gst: it.gst, stock: it.qty, custom: price != null });
  };
  function pickProduct() {
    const card = sheet(`<h3>Add product</h3><div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="pq" type="search" placeholder="Product, part no., brand or barcode"></div>
      <div id="pr"><div class="spin"></div></div><button class="btn" data-close style="margin-top:12px">Done</button>`);
    let added = 0;
    const load = async q => {
      const el = $('#pr', card);
      try {
        const r = await api('bill_items', { q, ctype: B.cust?.type });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.map((it, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px">
            <span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))}${it.part || it.brand ? ' · ' : ''}<span class="${it.qty <= 0 ? 'due' : ''}">${qty(it.qty)} ${esc(it.unit || '')} in stock</span></div></span>
            <span class="right"><div class="b num">${inr2(it.price)}</div><span class="chg" data-chg="${i}" role="button">${ic('edit', 'sm')}Change price</span></span></button>`).join('')}</div>`
          : '<div class="empty">No product found</div>';
        const counted = () => { added++; $('[data-close].btn', card).textContent = `Done · ${added} added`; draw(); };
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = e => {
          const it = r.rows[+b.dataset.i];
          if (e.target.closest('[data-chg]')) {   // price (and qty) for this sale, then add
            if (b.nextElementSibling?.classList.contains('pricer')) return;
            el.querySelectorAll('.pricer').forEach(x => x.remove());
            const editP = can('items.edit'), costP = editP && it.cost != null;
            b.insertAdjacentHTML('afterend', `<form class="pricer"><label><span>Selling price${type === 'gst' ? ' (with GST)' : ''}</span><input name="p" inputmode="decimal" value="${it.price}"></label>
              <label class="q"><span>Qty</span><input name="q" inputmode="decimal" value="1"></label>
              ${costP ? `<label class="pp"><span>Purchase price (with GST)</span><input name="c" inputmode="decimal" value="${it.cost}"></label>` : ''}
              ${editP ? `<label class="keep"><input type="checkbox" name="keep"> Save as the product's price (next bills too)</label>` : ''}
              <button class="btn" type="submit">${ic('plus', 'sm')}Add</button></form>`);
            const f = b.nextElementSibling; f.p.focus(); f.p.select();
            f.onsubmit = async ev => {
              ev.preventDefault();
              const p = parseFloat(f.p.value), q = parseFloat(f.q.value), c = f.c ? parseFloat(f.c.value) : NaN;
              if (!(p >= 0) || !(q > 0)) { toast('Enter the price and quantity'); return; }
              if (f.c && f.c.value.trim() !== '' && !(c >= 0)) { toast('Enter the purchase price'); return; }
              const keep = f.keep && f.keep.checked, costChanged = f.c && c >= 0 && Math.abs(c - it.cost) > 0.004;
              if (keep || costChanged) {   // the product's own prices change too (website, next bills)
                const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
                try {
                  const x = await post('item_prices', { item_id: it.id, ctype: B.cust?.type, sale: keep ? p : '', purchase: costChanged ? c : '' });
                  it.cost = x.cost; if (keep) it.price = Math.round(p * 100) / 100;
                } catch (e) { toast(e.message); busy(btn, false); return; }
              }
              addItem(it, keep ? null : Math.round(p * 100) / 100, q); f.remove(); counted();
              toast(it.name + ' added at ' + inr2(p) + (keep || costChanged ? ' · product price saved' : ''));
              if (keep) load($('#pq', card).value.trim());
            };
            return;
          }
          addItem(it); b.classList.add('added'); setTimeout(() => b.classList.remove('added'), 600); counted();
        });
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#pq', card).oninput = debounce(e => load(e.target.value.trim()));
    load('');
  }
  function editLine(i) {
    const l = B.lines[i];
    const card = sheet(`<h3>${esc(l.name)}</h3><form>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" value="${qty(l.qty)}" required></label>
        <label class="field"><span>Rate${type === 'gst' ? ' (with GST)' : ''}</span><input name="rate" inputmode="decimal" value="${l.rate}" required></label></div>
      <label class="field"><span>Discount on this line (₹)</span><input name="disc" inputmode="decimal" value="${l.disc || ''}" placeholder="0"></label>
      <button class="btn" type="submit">Update</button>
      <button class="btn light" type="button" id="rm" style="margin-top:8px">${ic('trash')}Remove from bill</button></form>`);
    const f = $('form', card);
    f.onsubmit = async e => {
      e.preventDefault();
      const q2 = parseFloat(f.qty.value), rt = parseFloat(f.rate.value);
      if (!(q2 > 0) || !(rt >= 0)) { toast('Enter the quantity and rate'); return; }
      Object.assign(l, { custom: l.custom || rt !== l.rate, qty: q2, rate: rt, disc: Math.max(0, parseFloat(f.disc.value) || 0) });
      await closeSheet(); draw();
    };
    $('#rm', card).onclick = async () => { B.lines.splice(i, 1); await closeSheet(); draw(); };
  }
  function pickCustomer() {
    const card = sheet(`<h3>Customer</h3><button class="row pickrow" data-walkin>${ic('users')}<span class="grow"><div class="t">Walk-in customer</div>
        <div class="d">${type === 'gst' && start.direct_id ? 'Joins today\'s day bill (direct customers)' : 'No name on the bill'}</div></span></button>
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="cq" type="search" placeholder="Name, phone or vehicle"></div><div id="cr"></div>`);
    $('[data-walkin]', card).onclick = async () => { await setCust(null); };
    const load = async q => {
      const el = $('#cr', card);
      el.innerHTML = '<div class="spin"></div>';
      try {
        const r = await api('customers', { q, sort: 'name' });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.slice(0, 60).map((c, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px"><span class="av">${esc(initials(c.name))}</span>
          <span class="grow"><div class="t">${esc(c.name)}</div><div class="d">${esc(c.phone || '')}${c.type === 'dealer' ? ' · Dealer' : ''}</div></span>
          ${c.balance > 0.5 ? `<span class="small due num">due ${inr(c.balance)}</span>` : ''}</button>`).join('')}</div>` : '<div class="empty">No customer found</div>';
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = () => { const c = r.rows[+b.dataset.i]; setCust({ id: c.id, name: c.name, type: c.type }); });
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#cq', card).oninput = debounce(e => load(e.target.value.trim()));
    if (can('customers.view')) load(''); else $('#cq', card).parentElement.hidden = true;
  }
  async function setCust(c) {
    const was = B.cust?.type || 'retail';
    B.cust = c;
    await closeSheet();
    if (B.lines.length && (c?.type || 'retail') !== was) {   // dealer / retail prices differ: price the bill again
      try {
        const r = await api('bill_items', { ids: B.lines.map(l => l.item_id).join(','), ctype: c?.type });
        r.rows.forEach(it => B.lines.forEach(l => { if (l.item_id === it.id && !l.custom) l.rate = it.price; }));   // a price typed by hand stays
        toast((c?.type === 'dealer' ? 'Dealer' : 'Retail') + ' prices applied');
      } catch (e) { toast(e.message); }
    }
    draw();
  }
  async function save() {
    const t = totals();
    if (B.mode === 'Credit' && !B.cust) { toast('Choose the customer for a credit bill'); return pickCustomer(); }
    const btn = $('#save'); busy(btn, true, 'Saving bill…');
    try {
      const r = await post('bill_save', {
        type, customer_id: B.cust ? B.cust.id : (type === 'gst' && start.direct_id ? start.direct_id : ''),
        lines: B.lines.map(l => ({ item_id: l.item_id, qty: l.qty, rate: l.rate, disc: l.disc })),
        extra_discount: B.extra, mode: B.mode, paid: B.mode === 'Credit' ? 0 : (B.paid === '' ? t.total : B.paid), notes: B.notes,
      });
      leaveGuard = null;
      done(r);
    } catch (e) { toast(e.message); busy(btn, false); }
  }
  function done(r) {
    const due = Math.max(0, r.total - r.paid);
    main.innerHTML = `<div class="card saved">${ic('check', 'big')}<h2>${r.receipt ? 'Receipt' : 'Bill'} ${esc(r.no)} saved</h2>
        <div class="v">${inr(r.total)}</div>
        <div class="sums"><div class="kv"><span>Total paid</span><span>${inr2(r.paid)}</span></div>
          <div class="kv"><span>Pending amount</span><span class="${due > 0.5 ? 'due' : ''}">${inr2(due)}</span></div>
          ${r.balance !== null && r.balance !== undefined ? `<div class="kv b"><span>${r.balance < -0.5 ? 'Advance with us' : 'Balance amount (all bills)'}</span><span class="${r.balance > 0.5 ? 'due' : ''}">${inr2(Math.abs(r.balance))}</span></div>` : ''}</div>
        ${r.notes.map(n => `<div class="err" style="text-align:left">${esc(n)}</div>`).join('')}</div>
      ${can('bills.view') ? `<div class="acts">
        <button class="btn wa" data-a="wa">${ic('chat')}WhatsApp bill</button><button class="btn wa" data-a="wa-r">${ic('chat')}WhatsApp receipt</button>
        <button class="btn light" data-a="open">${ic('file')}Bill PDF</button><button class="btn light" data-a="open-r">${ic('bill')}Receipt</button></div>` : ''}
      ${can('bills.view') ? `<a class="btn light" href="#/billview/${r.id}" style="margin-bottom:8px">${ic('file')}View bill details</a>` : ''}
      <div class="btns"><a class="btn light" href="#/bill/${kind === 'cash' ? 'cash' : 'gst'}" id="again">${ic('plus')}New bill</a><a class="btn light" href="#/bills">Done</a></div>`;
    main.querySelectorAll('[data-a]').forEach(b => b.onclick = () => {
      const a = b.dataset.a, fmt = a.endsWith('-r') ? 'receipt' : '';
      if (a.startsWith('open')) openPdf('bill', r.id, '', '', b, fmt); else shareBill(r.id, fmt, b);
    });
    $('#again').onclick = e => { e.preventDefault(); stack.pop(); go('#/bill/' + (kind === 'cash' ? 'cash' : 'gst')); };
  }
  draw();
};


/** One bill: what was sold, totals, paid / pending, then download the GST bill or the receipt, or send either on WhatsApp. */
routes.billview = async (id) => {
  const main = frame('bills', { back: true, title: 'Bill' });
  if (!can('bills.view')) return showError(main, new Error('Your login may not see bills. Ask the admin.'));
  let r;
  try { r = await api('bill', { id }); } catch (e) { return showError(main, e, () => routes.billview(id)); }
  const b = r.bill, gst = b.type === 'gst';
  const a4 = b.receipt ? 'Receipt (A4)' : gst ? 'GST bill' : 'Cash bill';
  $('.top h1').innerHTML = esc(b.no) + `<span class="sub">${dmy(b.date)} · ${gst ? 'GST bill' : 'Cash bill'}</span>`;
  const st = { paid: ['ok', 'Paid'], partial: ['low', 'Part paid'], unpaid: ['out', 'Unpaid'] }[b.status] || ['', b.status];
  main.innerHTML = `<div class="card" style="margin-top:8px"><div class="billhead"><div style="min-width:0"><div class="small muted">Customer</div>
        <div class="b">${b.customer_id && can('customers.view') ? `<a href="#/customer/${b.customer_id}">${esc(b.customer)}</a>` : esc(b.customer)}</div>
        ${b.phone ? `<div class="small muted">${esc(b.phone)}</div>` : ''}${b.note ? `<div class="small muted">${esc(b.note)}</div>` : ''}</div>
        <div style="text-align:right"><div class="v num">${inr2(b.total)}</div><span class="badge ${st[0]}">${st[1]}</span></div></div></div>
    <div class="small muted" style="margin:14px 2px 6px;font-weight:600">Download</div>
    <div class="dl2"><button class="btn" data-a="open">${ic('file')}${esc(a4)} PDF<small>A4 page</small></button>
      <button class="btn" data-a="open-r">${ic('bill')}Receipt PDF<small>Small slip</small></button></div>
    <div class="dl2"><button class="btn wa" data-a="wa">${ic('chat')}WhatsApp ${esc(gst && !b.receipt ? 'GST bill' : 'bill')}</button>
      <button class="btn wa" data-a="wa-r">${ic('chat')}WhatsApp receipt</button></div>
    <div class="card" style="margin-top:14px"><h2>Items (${r.lines.length})</h2>
      ${r.lines.map(l => `<div class="kv" style="align-items:flex-start"><span style="color:var(--text);min-width:0"><div style="white-space:normal">${esc(l.name)}</div>
        <div class="small muted">${l.hsn && gst ? 'HSN ' + esc(l.hsn) + ' · ' : ''}${qty(l.qty)} ${esc(l.unit || '')} × ${inr2(l.rate)}${l.disc ? ' − ' + inr2(l.disc) : ''}${gst ? ' · GST ' + (+l.gst) + '%' : ''}</div></span>
        <span class="num b">${inr2(l.amount)}</span></div>`).join('') || '<div class="empty">No items</div>'}</div>
    <div class="card">
      ${b.discount ? `<div class="kv"><span>Discount</span><span>−${inr2(b.discount)}</span></div>` : ''}
      ${gst ? `<div class="kv"><span>Taxable value</span><span>${inr2(b.taxable)}</span></div>
        ${b.igst ? `<div class="kv"><span>IGST</span><span>${inr2(b.igst)}</span></div>` : `<div class="kv"><span>CGST</span><span>${inr2(b.cgst)}</span></div><div class="kv"><span>SGST</span><span>${inr2(b.sgst)}</span></div>`}` : ''}
      ${Math.abs(b.round) > 0.004 ? `<div class="kv"><span>Round off</span><span>${(b.round > 0 ? '+' : '−') + inr2(Math.abs(b.round))}</span></div>` : ''}
      <div class="kv total"><span>Total</span><span>${inr2(b.total)}</span></div>
      <div class="kv"><span>Total paid${b.mode && b.mode !== 'Credit' ? ' · ' + esc(b.mode === 'Bank Transfer' ? 'Bank' : b.mode) : ''}</span><span>${inr2(b.paid)}</span></div>
      <div class="kv"><span>Pending amount</span><span class="${b.due > 0.5 ? 'due' : ''}">${inr2(b.due)}</span></div>
      ${b.balance !== null ? `<div class="kv b"><span>${b.balance < -0.5 ? 'Advance with us' : 'Balance amount (all bills)'}</span><span class="${b.balance > 0.5 ? 'due' : ''}">${inr2(Math.abs(b.balance))}</span></div>` : ''}
      ${r.payments.length ? `<h2 style="margin-top:12px">Payments after the bill</h2>${r.payments.map(p => `<div class="kv"><span>${dmy(p.date)} · ${esc(p.mode)}${p.note ? ' · ' + esc(p.note) : ''}</span><span>${inr2(p.amount)}</span></div>`).join('')}` : ''}
      ${b.notes ? `<p class="small muted" style="margin:8px 0 0">${esc(b.notes)}</p>` : ''}</div>`;
  main.querySelectorAll('[data-a]').forEach(x => x.onclick = () => {
    const a = x.dataset.a, fmt = a.endsWith('-r') ? 'receipt' : '';
    if (a.startsWith('open')) openPdf('bill', b.id, '', '', x, fmt); else shareBill(b.id, fmt, x);
  });
};

// ------------------------------------------------------------------ router
// The app keeps its own list of screens; the phone's back button (MainActivity -> appBack) walks it:
// sheet open -> close it · inner screen -> the one before · a tab -> Home · Home -> "press back again to exit".
const ROOT_TABS = ['bills', 'customers', 'stock', 'purchases'];
let stack = [], backing = false, exitAt = 0;
function go(h) { if (location.hash === h) route(); else location.hash = h; }
function route() {
  closeSheet(true);
  leaveGuard = null;
  const h = location.hash || '#/home';
  const [name, a, b] = h.replace(/^#\/?/, '').split('/');
  if (!S() || !S().token) { if (name !== 'login') { location.hash = '#/login'; return; } stack = ['#/login']; backing = false; return routes.login(); }
  if (backing) backing = false;
  else if (name === 'home' || !routes[name]) stack = ['#/home'];
  else if (ROOT_TABS.includes(name)) stack = ['#/home', h];
  else if (stack[stack.length - 1] !== h) stack.push(h);
  const fn = routes[name] || routes.home;
  window.scrollTo(0, 0);
  fn(a, b);
}
/** Called by the Android back button. true = handled here; false = leave the app. */
window.appBack = function () {
  if (!$('#sheet').hidden) { closeSheet(); return true; }
  if (leaveGuard && !leaveGuard()) return true;
  if (stack.length > 1) { stack.pop(); backing = true; go(stack[stack.length - 1]); return true; }
  const name = (location.hash || '#/home').replace(/^#\/?/, '').split('/')[0];
  if (name === 'login') {
    const i = shops.findIndex(x => x.token);
    if (i >= 0) { cur = i; saveShops(); applyLook(); go('#/home'); return true; }
  } else if (name !== 'home' && S() && S().token) { go('#/home'); return true; }
  if (Date.now() - exitAt < 2000) return false;
  exitAt = Date.now(); toast('Press back again to exit'); return true;
};
document.addEventListener('click', e => {
  const a = e.target.closest('a[target=_blank]');
  if (a) { e.preventDefault(); window.open(a.href, '_system'); }
});
addEventListener('hashchange', route);
applyLook();
route();
if (S() && S().token) refreshMe();
