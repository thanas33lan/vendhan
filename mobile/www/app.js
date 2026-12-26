/* Billora mobile app — one page, hash routes. Talks to the shop's own website: <shop>/admin/api/mobile.php
 * Saved per phone (localStorage): the shops signed in to (address, token, name, logo, edition, privileges) and the look. */
'use strict';
const APP_NAME = 'Billora';
const APP_VERSION = '1.79.0';
/** Where new businesses register (a multi-company copy: register.php). Their shop website is then <host>/<code>. */
const REG_BASE = 'https://billora.codewemedia.com/';
const $ = (s, el = document) => el.querySelector(s);
const app = $('#app');

// ------------------------------------------------------------------ storage
const store = {
  get(k, d) { try { const v = localStorage.getItem('bm.' + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
  set(k, v) { try { localStorage.setItem('bm.' + k, JSON.stringify(v)); } catch (e) { /* private mode: works until closed */ } },
};
/** A registration waiting for its emailed code, kept on the phone: Android may close the app while the person reads their
 *  email, and the code screen must come back when they return ({token, email, username, until}; never the password). */
const regPending = () => { const p = store.get('regPending', null); return p && p.token && p.until > Date.now() ? p : null; };
const regLinkHtml = () => `<a class="btn light reg-link" href="#/register">${ic('shop')}${regPending() ? 'Enter the code we emailed you' : 'New business? Register free'}</a>`;
let shops = store.get('shops', []);          // [{base, token, shop:{name,logo,…}, user, edition, perms, themes}]
let cur = store.get('cur', 0);
const S = () => shops[cur] || null;
/** Morning notification on this phone: on / off and the time (MorningBrief.java does the rest). */
let notify = Object.assign({ on: true, time: '09:00' }, store.get('notify', {}));
/** App 1.30: evening closing summary (EveningBrief.java): on / off and the time. */
let evening = Object.assign({ on: true, time: '20:00' }, store.get('evening', {}));
function saveShops() { store.set('shops', shops); store.set('cur', cur); syncBrief(); }
const nativeHas = m => !!(window.BilloraNative && window.BilloraNative[m]);
/** Hands the shops signed in on this phone (address + token) and the time to the native alarm. */
function syncBrief() {
  if (nativeHas('setEveningBrief')) {   // app 1.30: the evening closing summary, same shops
    const [eh, em] = (evening.time || '20:00').split(':').map(Number);
    try { window.BilloraNative.setEveningBrief(JSON.stringify({ on: !!evening.on, hour: eh, minute: em,
      shops: shops.filter(x => x.token).map(x => ({ base: x.base, token: x.token, name: x.shop.name })) })); } catch (e) { /* older app */ }
  }
  if (!nativeHas('setMorningBrief')) return;
  const [hour, minute] = (notify.time || '09:00').split(':').map(Number);
  try {
    window.BilloraNative.setMorningBrief(JSON.stringify({ on: !!notify.on, hour, minute,
      shops: shops.filter(x => x.token).map(x => ({ base: x.base, token: x.token, name: x.shop.name })) }));
  } catch (e) { /* older app: no morning notification */ }
}
const can = p => !!(S() && S().perms && S().perms[p]);
/** The shop's words and switches (Settings → Company → Features on the website). A shop website older than this gives none: the old words. */
const W = k => (S() && S().biz && S().biz.words && S().biz.words[k]) || { code: 'Part no.', dealer: 'Dealer', dealer_price: 'Dealer price', item: 'Item' }[k];
const featOn = f => S() && S().biz ? !!(S().biz.features || {})[f] : f === 'vehicles';
const codeWord = () => W('code').replace(/\.$/, '').toLowerCase();   // "part no", "item code", "sku"

// ------------------------------------------------------------------ app 1.39: any language of the shop (screens, pictures)
// The shop picks its languages on the website or in Settings → Languages; each phone picks the one its screens use
// (else the shop's default). The words come from the shop (?a=lang_dict) and are kept on the phone until they change.
// Texts are swapped on screen as they appear (same idea as the website's assets/js/lang.js); names typed by people stay.
const L10N = { code: 'en', D: {}, P: [], dir: 'ltr' };
const dictMem = {};
const uiLangKey = () => 'uiLang:' + (S() ? S().base : '');
/** The language of this phone's screens for the open shop. */
function uiLang() {
  const s = S(), list = (s && s.langs && s.langs.list) || [];
  const pick = store.get(uiLangKey(), '');
  return list.some(x => x.code === pick) ? pick : (s && s.langs && list.some(x => x.code === s.langs.def) ? s.langs.def : 'en');
}
function dictCompile(c) {
  return { code: c.code, v: c.v, dir: c.dir || 'ltr', D: c.d || {},
    P: (c.p || []).map(p => { try { return [new RegExp('^' + p[0] + '$', 'u'), p[1], p[2]]; } catch (e) { return null; } }).filter(Boolean) };
}
/** Words of one of the shop's languages: from memory, the phone, or the shop (when they changed). null = English / none. */
async function getDict(code, fresh) {
  const s = S(); if (!s || !code || code === 'en') return null;
  const info = ((s.langs && s.langs.list) || []).find(x => x.code === code), key = 'dict:' + s.base + ':' + code;
  if (!fresh && dictMem[key] && (!info || dictMem[key].v === info.v)) return dictMem[key];
  let c = store.get(key, null);
  if (fresh || !c || (info && c.v !== info.v)) {
    try { const r = await api('lang_dict', { code }); c = { v: r.v, code: r.code, d: r.d, p: r.p, dir: r.dir }; store.set(key, c); }
    catch (e) { if (!c) return null; }
  }
  return dictMem[key] = dictCompile(c);
}
const trKey = s => String(s).replace(/\s+/g, ' ').trim();
function lookupIn(L, k) {
  if (!L || !L.D) return null;
  const D = L.D, has = x => Object.prototype.hasOwnProperty.call(D, x);
  if (has(k)) return D[k];
  let m = k.match(/^(.*?[^\s:*…])(\s*(?::|\*|…|\.\.\.|\s→|\s›|:\s*\*)\s*)$/);
  if (m && has(m[1])) return D[m[1]] + m[2];
  m = k.match(/^(\(|\[)(.+)(\)|\])$/);
  if (m && has(m[2])) return m[1] + D[m[2]] + m[3];
  if (k.length > 400 || !/[A-Za-z]/.test(k)) return null;
  for (const [rx, out0, names] of L.P) {
    const r = k.match(rx); if (!r) continue;
    let out = out0;
    names.forEach((n, j) => { const v = r[j + 1], t = lookupIn(L, trKey(v)); out = out.split('{' + n + '}').join(t == null ? v : t); });
    return out;
  }
  return null;
}
/** A text in a language (keeps the spaces around it); null = no words for it. */
function trIn(L, s) {
  if (s == null || !L || L.code === 'en') return null;
  s = String(s); const k = trKey(s);
  if (!k || !/[A-Za-z]/.test(k)) return null;
  const t = lookupIn(L, k);
  return t == null ? null : s.match(/^\s*/)[0] + t + s.match(/\s*$/)[0];
}
/** A text with {names} in the screen's language, then filled: uiT('Bill {no} saved', {no}). */
const fillV = (s, v) => { s = String(s); if (v) for (const n in v) s = s.split('{' + n + '}').join(v[n]); return s; };
const uiT = (s, v) => fillV(trIn(L10N, s) ?? s, v);
const L10N_SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, CODE: 1, PRE: 1, SVG: 1, NOSCRIPT: 1, CANVAS: 1 };
const L10N_ATTRS = ['placeholder', 'title', 'aria-label', 'alt'];
function l10nSkip(el) {
  for (let e = el; e && e.nodeType === 1; e = e.parentNode) if (L10N_SKIP[e.nodeName.toUpperCase()] || e.getAttribute('translate') === 'no' || e.isContentEditable) return true;
  return false;
}
function l10nAttrs(el) { for (const a of L10N_ATTRS) if (el.hasAttribute(a)) { const x = trIn(L10N, el.getAttribute(a)); if (x != null) el.setAttribute(a, x); } }
function l10nWalk(root) {
  if (L10N.code === 'en') return;
  if (root.nodeType === 3) { if (root.parentNode && !l10nSkip(root.parentNode)) { const x = trIn(L10N, root.data); if (x != null) root.data = x; } return; }
  if (root.nodeType !== 1 && root.nodeType !== 11) return;
  if (root.nodeType === 1 && l10nSkip(root)) return;
  if (root.nodeType === 1) l10nAttrs(root);
  const w = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, { acceptNode: n => n.nodeType === 1
    ? (L10N_SKIP[n.nodeName.toUpperCase()] || n.getAttribute('translate') === 'no' ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT) : NodeFilter.FILTER_ACCEPT });
  const texts = []; let n;
  while ((n = w.nextNode())) { if (n.nodeType === 1) l10nAttrs(n); else texts.push(n); }
  for (const t of texts) { const x = trIn(L10N, t.data); if (x != null) t.data = x; }
}
let l10nBusy = false;
const l10nObs = new MutationObserver(list => {
  if (l10nBusy || L10N.code === 'en') return;
  l10nBusy = true;
  try {
    for (const m of list) {
      if (m.type === 'childList') m.addedNodes.forEach(l10nWalk);
      else if (m.type === 'characterData') l10nWalk(m.target);
      else if (m.type === 'attributes' && !l10nSkip(m.target)) l10nAttrs(m.target);
    }
  } finally { l10nObs.takeRecords(); l10nBusy = false; }
});
l10nObs.observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: L10N_ATTRS });
/** Puts the screens in this phone's language (at start, after signing in, switching shop or changing the language). */
function setL10n(L) {
  const was = L10N.code;
  Object.assign(L10N, L || { code: 'en', D: {}, P: [], dir: 'ltr' });
  document.documentElement.lang = L10N.code; document.documentElement.dir = L10N.dir || 'ltr';
  if (L10N.code !== 'en') l10nWalk(document.body);
  return was !== L10N.code;
}
async function applyUiLang(fresh) {
  const code = uiLang();
  if (code === 'en') { if (setL10n(null)) route(); return; }   // English again: draw the page again
  const s = S(), c = s ? store.get('dict:' + s.base + ':' + code, null) : null;
  if (c && !fresh) setL10n(dictCompile(c));                    // what the phone has, at once
  const L = await getDict(code, fresh);
  if (L && uiLang() === code) setL10n(L);
}

// ------------------------------------------------------------------ helpers
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const inr = (n, dp = 0) => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: dp, maximumFractionDigits: 2 });
const inr2 = n => inr(n, Math.abs(n % 1) > 0.004 ? 2 : 0);
/** app 1.69: since how many days a due is open (server: the oldest bill not paid yet); '' when nothing is owed or an older shop website. */
const dueDays = x => x.balance > 0.5 && x.due_days != null ? `<span class="ddays">${x.due_days === 0 ? 'today' : x.due_days === 1 ? '1 day' : x.due_days + ' days'}</span>` : '';
/** app 1.69: selling, dealer and purchase price of a product (with GST) in one line, wherever products are searched. skip = the one already shown beside it. */
const priceLine = (it, skip) => {
  const cost = it.cost ?? (it.rate != null ? wGst(it.rate, it.gst) : null), sale = it.sale ?? it.price;
  const L = [skip !== 'sale' && sale != null && ['Selling', sale], skip !== 'dealer' && it.dealer > 0 && [esc(W('dealer')), it.dealer], skip !== 'cost' && cost != null && ['Purchase', cost]].filter(Boolean);
  return L.length ? `<div class="d prl">${L.map(([l, v]) => `<span><span>${l}</span> <b class="num">${inr2(v)}</b></span>`).join('')}</div>` : '';
};
const wGst = (n, g) => Math.round((n * (1 + (+g || 0) / 100) + Number.EPSILON) * 100) / 100;   // app 1.52: purchase prices are kept before GST, shown with GST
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
/** "today", "yesterday", "12 days ago", "in 3 days" (the same words as days_ago() on the website). */
const agoN = s => { const t = new Date(); return Math.round((Date.UTC(t.getFullYear(), t.getMonth(), t.getDate()) - Date.parse(String(s).slice(0, 10))) / 864e5); };
const agoT = s => { const n = agoN(s); return n === 0 ? 'today' : n === 1 ? 'yesterday' : n > 1 ? `${n} days ago` : n === -1 ? 'tomorrow' : `in ${-n} days`; };
const dago = s => s ? `<span class="dt">${dmy(s)}</span> <span class="ago">${agoT(s)}</span>` : '';   // the · between them comes from .ago
const dagoT = s => s ? dmy(s) + ' (' + uiT(agoT(s)) + ')' : '';   // in a select list: plain text
const lateT = r => r.days < 0 ? (r.days === -1 ? '1 day late' : `${-r.days} days late`) : agoT(r.date);   // a reminder
const initials = n => (String(n || '?').trim().match(/\S+/g) || ['?']).slice(0, 2).map(w => w[0]).join('').toUpperCase();
function toast(msg) { const t = $('#toast'); t.textContent = msg; t.classList.add('show'); clearTimeout(toast.t); toast.t = setTimeout(() => t.classList.remove('show'), 2600); }
const debounce = (fn, ms = 300) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };

const ICONS = {
  mobile: '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M11 18.5h2"/>',
  tool: '<path d="M14.7 6.3a4 4 0 005 5l-9 9a2.1 2.1 0 01-3-3l9-9a4 4 0 01-2-2z"/><path d="M19.7 11.3a4.5 4.5 0 00.9-5L17.5 9.4l-2.9-2.9 3.1-3.1a4.5 4.5 0 00-5.9 5.6"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  bag: '<path d="M5 8h14l1 13H4z"/><path d="M9 8V6a3 3 0 016 0v2"/>',
  play: '<path d="M8 5l11 7-11 7z"/>', help: '<circle cx="12" cy="12" r="9"/><path d="M9.2 9.3a2.9 2.9 0 015.6 1c0 1.9-2.8 2.3-2.8 4M12 17.4v.1"/>',
  wallet: '<path d="M3 7a2 2 0 012-2h12v4"/><path d="M3 7v10a2 2 0 002 2h15V9H5a2 2 0 01-2-2z"/><circle cx="16" cy="14" r="1.3"/>',
  swap: '<path d="M4 8h14M14 4l4 4-4 4"/><path d="M20 16H6M10 12l-4 4 4 4"/>',
  bank: '<path d="M3 10l9-6 9 6"/><path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8"/><path d="M3 20h18"/>',
  expense: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
  qr: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3M21 14v7h-4M17 21v-3"/>',
  undo: '<path d="M9 14L4 9l5-5"/><path d="M4 9h11a5 5 0 010 10h-3"/>',
  finger: '<path d="M12 11v3a8 8 0 01-1.2 4.3"/><path d="M8.5 7.6A5 5 0 0117 11v1.5"/><path d="M7 11a5 5 0 01.4-2"/><path d="M15 15.5a12 12 0 01-1.4 4.5"/><path d="M9 14a11 11 0 01-1.3 3.8"/><path d="M5.2 5.6A9 9 0 0121 11v1"/><path d="M3 13.5V11a9 9 0 01.6-3.2"/><path d="M18.5 16.5c.3-1 .5-2 .5-3.1"/>',
  chart: '<path d="M3 3v18h18"/><path d="M7 15v3M11 11v7M15 7v11M19 12v6"/>',
  idcard: '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="12" r="2.5"/><path d="M13 10h5M13 14h4"/>',
  print: '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6z"/>',
  scan: '<path d="M4 7V4h3M17 4h3v3M20 17v3h-3M7 20H4v-3"/><path d="M7 8v8M10 8v8M13 8v8M16 8v8"/>',
  download: '<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M4 17v3h16v-3"/>',
  copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a1 1 0 01-1-1V4a1 1 0 011-1h10a1 1 0 011 1v1"/>',
  barcode: '<path d="M3 5v14M7 5v14M11 5v14M14 5v14M18 5v14M21 5v14"/>',
  home: '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
  users: '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M16 4a4 4 0 010 8M22 21c0-3-2-5-4-5.6"/>',
  box: '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
  shield: '<path d="M12 3l8 3v6c0 5-3.4 8-8 9-4.6-1-8-4-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
  truck: '<path d="M1 6h13v10H1z"/><path d="M14 9h4l3 3v4h-7"/><circle cx="5.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  gear: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z"/>',
  back: '<path d="M15 18l-6-6 6-6"/>', search: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>', plus: '<path d="M12 5v14M5 12h14"/>',
  refresh: '<path d="M21 12a9 9 0 11-3-6.7L21 8"/><path d="M21 3v5h-5"/>', phone: '<path d="M22 16.9v3a2 2 0 01-2.2 2 19.8 19.8 0 01-8.6-3.1 19.5 19.5 0 01-6-6A19.8 19.8 0 012.1 4.2 2 2 0 014.1 2h3a2 2 0 012 1.7c.1 1 .4 1.9.7 2.8a2 2 0 01-.5 2.1L8 9.9a16 16 0 006 6l1.3-1.3a2 2 0 012.1-.4c.9.3 1.8.6 2.8.7a2 2 0 011.7 2z"/>',
  chat: '<path d="M21 11.5a8.4 8.4 0 01-12.5 7.4L3 21l2.1-5.4A8.4 8.4 0 1121 11.5z"/>', cash: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
  edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 013 3L7 19l-4 1 1-4z"/>', file: '<path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M9 13h6M9 17h6"/>',
  lock: '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/>', logout: '<path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
  check: '<path d="M20 6L9 17l-5-5"/>', alert: '<path d="M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
  bill: '<path d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><path d="M9 7h6M9 11h6M9 15h4"/>',
  minus: '<path d="M5 12h14"/>', close: '<path d="M6 6l12 12M18 6L6 18"/>',
  send: '<path d="M22 2L11 13"/><path d="M22 2l-7 20-4-9-9-4 20-7z"/>', draft: '<path d="M5 3h11l3 3v15H5z"/><path d="M8 3v5h7V3M8 21v-7h8v7"/>', trash: '<path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>',
  x: '<circle cx="12" cy="12" r="9"/><path d="M15 9l-6 6M9 9l6 6"/>', image: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.8"/><path d="M21 15l-5-5L5 21"/>',
  bell: '<path d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 01-3.4 0"/>',
  menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
  rows: '<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>', size: '<path d="M9 3H3v6M3 3l7 7M15 21h6v-6M21 21l-7-7"/>', link: '<path d="M10 13a5 5 0 007.5.5l3-3a5 5 0 00-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 00-7.5-.5l-3 3a5 5 0 007 7l1.7-1.7"/>',
  calc: '<rect x="5" y="2" width="14" height="20" rx="2"/><path d="M8 6h8v4H8zM8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01M16 18h.01"/>',
  star: '<path d="M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z"/>',
  share: '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/>',
  globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 010 18M12 3a14 14 0 000 18"/>',
  mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
  pin: '<path d="M12 22s7-6.2 7-12a7 7 0 10-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="10" r="2.5"/>',
  camera: '<path d="M3 8h4l2-3h6l2 3h4v12H3z"/><circle cx="12" cy="13" r="4"/>',
  mic: '<rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0014 0M12 18v4M8 22h8"/>',
  spark: '<path d="M12 2l2.2 6.3L20 10l-5.8 1.7L12 18l-2.2-6.3L4 10l5.8-1.7z"/><path d="M19 15l.9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9z"/>',
  sortic: '<path d="M7 4v16M7 20l-3-3M7 20l3-3"/><path d="M13 6h8M13 11h6M13 16h4"/>',
  rupee: '<path d="M6 4h12M6 9h12M6 4h4a5 5 0 010 10H6l8 7"/>',
  percent: '<path d="M19 5L5 19"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/>',
  table: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M3 15h18M9 10v10"/>',
  sliders: '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>', cal: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>', shop: '<path d="M3 9l1.5-5h15L21 9"/><path d="M3 9h18v2a3 3 0 01-6 0 3 3 0 01-6 0 3 3 0 01-6 0z"/><path d="M5 13v8h14v-8"/>',
};
const ic = (n, cls = '') => `<svg class="i ${cls}" viewBox="0 0 24 24" aria-hidden="true">${ICONS[n] || ''}</svg>`;

// ------------------------------------------------------------------ look (per phone)
const ACCENTS = { blue: '#2563eb', violet: '#7c3aed', teal: '#0d9488', green: '#16a34a', orange: '#ea580c', rose: '#e11d48', gold: '#96690c' };   // gold (app 1.64): Premium only, see html.gtheme in fresh.css
const accOk = k => k !== 'gold' || alwaysDark();
let look = store.get('look', { mode: 'light', accent: 'blue', bg: 'illustrated', v: 2 });
if (!look.v) { if (look.mode === 'auto') look.mode = 'light'; if (look.pmode === 'dark') look.pmode = 'premium'; look.v = 2; store.set('look', look); }   // app 1.67: light is the default in every edition; System was the old default; Dark of the Premium edition was the blue look, now the mode called Premium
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
/** The Premium edition (gold touches, the Gold colour). App 1.67: light by default like the others; Dark / System may be chosen. */
const alwaysDark = () => !!(S() && S().token && uiInfo().level === 2);
/** Light / system / dark (grey) / premium (deep blue, Premium edition only): Premium keeps its own choice (pmode, default light since 1.67), the other editions look.mode. */
const lookMode = () => alwaysDark() ? (look.pmode || 'light') : look.mode;
const lookModes = () => [['light', 'Light'], ['auto', 'System'], ['dark', 'Dark'], ...(alwaysDark() ? [['premium', 'Premium']] : [])];
const lookModeSet = v => { if (alwaysDark()) look.pmode = v; else look.mode = v; store.set('look', look); applyLook(); };
function applyLook() {
  const s = S();
  const themed = !s || s.themes !== false;   // the edition decides (Demo: default look only)
  let L = themed ? look : { mode: look.mode, accent: 'blue', bg: 'plain' };
  if (!accOk(L.accent)) L = { ...L, accent: 'blue' };
  const hex = ACCENTS[L.accent] || ACCENTS.blue;
  const st = s && s.token ? menuStyle() : 'bar', prem = st === 'ai';
  if (['image', 'glow'].includes(L.bg) && s && !lookFull()) L = { ...L, bg: 'illustrated' };
  const mode = lookMode(), dark = mode === 'dark' || mode === 'premium' || (mode === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches);
  const navy = dark && (mode === 'premium' || (prem && L.accent === 'gold'));   // the deep blue look; the Gold colour builds on it
  const root = document.documentElement;
  root.classList.toggle('navy', navy); root.classList.toggle('dark', dark); root.classList.toggle('prem', prem); root.classList.toggle('gold', alwaysDark()); root.classList.toggle('gtheme', L.accent === 'gold');
  for (const k of ['float', 'side', 'ai', 'bar']) document.body.classList.toggle('s-' + k, k === st);
  if (!menuCfg().auto) document.body.classList.remove('nav-off');
  const covered = bgDraw(L, st);
  root.style.setProperty('--brand', hex);
  root.style.setProperty('--brand-rgb', [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16)).join(', '));
  document.body.classList.toggle('bg-soft', L.bg === 'soft');
  document.body.style.backgroundImage = L.bg === 'illustrated' && !covered ? doodles(dark ? '#ffffff' : hex) : '';
  $('meta[name=theme-color]').content = dark ? (navy ? '#071231' : '#111214') : '#f3f5f9';
  applyUiLang();   // app 1.39: the screens in this phone's language for the open shop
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
  if (data && data.locked && data.activate_url) showLocked(data);   // trial over / licence cancelled: activate on the website
  if (!res.ok || data.ok === false) { const err = new Error(data.error || 'Something went wrong (' + res.status + ').'); err.data = data; err.status = res.status; throw err; }   // app 1.45: err.data.ask (route collection)
  return data;
}
const api = (a, params) => call(S().base, a, null, S().token, params);
const post = (a, body) => call(S().base, a, body, S().token);
/** "Professional" · "Demo version · 42 min left" · "Free trial · 9 days left" (a registered company). */
const edLabel = ed => !ed ? '' : ed.trial_days_left != null ? 'Free trial · ' + ed.trial_days_left + ' day' + (ed.trial_days_left === 1 ? '' : 's') + ' left'
  : ed.label + (ed.demo_left != null ? ' · ' + ed.demo_left + ' min left' : '');
/** Trial over or licence not active: one screen that sends the owner to the website to enter a licence key. */
function showLocked(d) {
  if ($('#lockscr')) return;
  const el = document.createElement('div');
  el.id = 'lockscr'; el.className = 'lockscr';
  el.innerHTML = `<div class="lockbox"><div class="lk-ico">${ic('lock', 'big')}</div><h2>${esc(S()?.shop?.name || APP_NAME)}</h2>
    <p>${esc(d.error || 'The licence is not active.')}</p>
    ${d.can_key ? `<button class="btn" id="lkkey">${ic('check')}Enter licence key</button>` : ''}
    <button class="btn ${d.can_key ? 'light' : ''}" id="lkgo" ${d.can_key ? 'style="margin-top:8px"' : ''}>${ic('lock')}Activate on the website</button>
    <button class="btn light" id="lkre" style="margin-top:8px">${ic('refresh')}I have activated · try again</button>
    ${shops.filter(x => x.token).length > 1 ? '<button class="btn light" id="lksw" style="margin-top:8px">Switch shop</button>' : ''}</div>`;
  document.body.appendChild(el);
  $('#lkgo', el).onclick = () => window.open(d.activate_url, '_system');
  if ($('#lkkey', el)) $('#lkkey', el).onclick = licenceKeySheet;
  $('#lkre', el).onclick = () => { el.remove(); route(); };
  const sw = $('#lksw', el); if (sw) sw.onclick = () => { el.remove(); go('#/settings'); };
}
function signedOut(msg) {
  if (!S()) return;
  S().token = null; saveShops();
  if (msg) toast(msg);
  go('#/login');
}
/** "phoenix.example.com" -> "https://phoenix.example.com/"; keeps a sub-folder and an explicit http:// */
/** Captcha picture from the shop's own server (captcha.php, includes/captcha.php) for sign-in and register forms.
 *  Older shop software has no captcha.php: the box stays hidden and nothing extra is sent. */
const capHtml = () => `<div class="field capbox" hidden><span>Type the letters in the picture</span>
  <div class="caprow"><img class="capimg" alt="Captcha picture"><button type="button" class="capnew" aria-label="New picture">${ic('refresh')}</button></div>
  <input name="captcha" class="capin" autocomplete="off" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="8" placeholder="5 letters"></div>`;
function capWire(f) {
  const box = $('.capbox', f);
  let base = '', tok = null, seq = 0;
  const load = async b => {
    if (b !== undefined) base = b;
    tok = null;
    if (!base) { box.hidden = true; f.captcha.required = false; return; }
    const my = ++seq;
    try {
      const r = await fetch(base + 'captcha.php', { cache: 'no-store', headers: { Accept: 'application/json' } });
      if (!r.ok) throw new Error();
      const d = await r.json();
      if (my !== seq) return;
      tok = d.token; $('.capimg', box).src = d.image; f.captcha.value = '';
      box.hidden = false; f.captcha.required = true;
    } catch (e) { if (my === seq) { box.hidden = true; f.captcha.required = false; } }
  };
  $('.capnew', box).onclick = () => { load(); f.captcha.focus(); };
  return { load, base: () => base, fields: () => tok ? { captcha_token: tok, captcha: f.captcha.value.trim() } : {} };
}
function normaliseBase(s) {
  s = s.trim().replace(/\s+/g, '');
  if (!s) return '';
  if (!/^https?:\/\//i.test(s)) s = 'https://' + s;
  s = s.replace(/\/admin\/.*$/i, '/').replace(/\/(index\.php)?$/i, '');
  return s + '/';
}
async function refreshMe() {   // privileges / edition / name may have changed on the web
  try { const r = await api('me'); Object.assign(S(), { shop: r.shop, user: r.user, edition: r.edition, ui: r.ui || null, pay_photos: r.pay_photos || 0, att: r.att || null, wa_msg: r.wa_msg || null, upi: !!r.upi, accounts: r.accounts || null, perms: r.perms, route: r.route || null, themes: r.themes, send_lang: r.send_lang, biz: r.biz, ai: r.ai || {},
    lock: r.lock || null, profile: r.profile || null, langs: r.langs || null, settings: r.settings || null, gst: r.gst !== false, docs: r.docs, tiles: r.tiles, service: r.service || null, collections: !!r.collections }); saveShops(); applyLook(); applyLockPolicy(); } catch (e) { /* offline: keep */ }
}

// ------------------------------------------------------------------ page frame
/** app 1.45: a route collection login (S().route.on) has only Today · Customers · Collections · Me; no billing, stock, purchases or deletes. */
const isRoute = () => !!(S() && S().route && S().route.on);
const RC_TABS = [['home', 'Today', 'cal', () => true], ['customers', 'Customers', 'users', () => true],
  ['rcCollections', 'Collections', 'wallet', () => true], ['rcMe', 'Me', 'idcard', () => true]];
/** The shop's own logo, else the built-in one (img/logo.png) until the shop uploads theirs on the website or in Settings. */
function logoHtml(shop, cls = 'logo') {
  return `<img class="${cls}" src="${esc(shop && shop.logo ? shop.logo : 'img/logo.png')}" alt="" onerror="this.onerror=null;this.src='img/logo.png'">`;
}
const VENDOR_URL = 'https://codewemedia.com';
const creditHtml = () => `<p class="credit">Software by <a href="${VENDOR_URL}" target="_blank" rel="noopener">CodeWeMedia</a></p>`;
function frame(tab, { title, sub, back, action, home } = {}) {
  const s = S();
  const head = back
    ? `<button class="icon-btn" onclick="appBack()" aria-label="Back">${ic('back')}</button><h1>${esc(title)}${sub ? `<span class="sub">${esc(sub)}</span>` : ''}</h1>`
    : `<a href="#/settings" class="logolink" aria-label="Settings · website">${logoHtml(s.shop)}</a><h1>${esc(title || s.shop.name)}<span class="sub">${esc(sub ?? s.user.name + ' · ' + edLabel(s.edition))}</span></h1>`;
  // Calculator is on top of every screen (app 1.69.2: also in Settings; not on the poster pages, they have their own size calculator). Search (app 1.64) when it is not the middle button of the menu (app 1.66); the mic only while voice control is on (VOICE_ON, website)
  const mic = voiceOk() && !isRoute() && tab !== 'settings' ? `<button class="icon-btn micbtn" onclick="voiceMode()" aria-label="Voice assistant">${ic('mic')}</button>` : '';
  const find = !isRoute() && tab !== 'settings' && !navFinds() ? `<button class="icon-btn" onclick="findOpen()" aria-label="Search">${ic('search')}</button>` : '';
  const calc = `<button class="icon-btn" onclick="calcOpen()" aria-label="Calculator">${ic('calc')}</button>`;
  if (home) return frameHome(tab, head, action);   // app 1.65: the poster pages — Home on top, their own menu below
  // app 1.69: one ☰ on every page (the same side menu); Notifications and How to use are in it. A collection login has no side menu
  const right = !isRoute()
    ? `${action || ''}${find}${mic}${calc}${back || tab === 'settings' ? '' : cashAlertHtml()}<button class="icon-btn" id="hmenu" onclick="menuOpen()" aria-label="Menu">${ic('menu')}${menuBadge()}</button>`
    : `${action || ''}${find}${mic}${calc}${back || tab === 'settings' ? '' : cashAlertHtml() + bellHtml()}`;
  app.innerHTML = `<header class="top">${head}${right}</header><main id="main"><div class="spin"></div></main>
    ${navHtml(tab, back)}`;
  if (/^(#\/?(home)?)?$/.test(location.hash)) pullWire();
  return $('#main');
}
/** Home: pulling the page down from the top loads it again. */
let pulling = false;   // loading after a pull
function pullWire() {
  const GO = 70;
  let x0 = 0, y0 = null, dy = 0, el = null;
  const drop = () => { if (el) el.remove(); el = null; y0 = null; dy = 0; };
  const start = e => { y0 = null; if (!pulling && e.touches.length === 1 && window.scrollY <= 0) { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; const at = e.target; at.addEventListener('touchend', () => { if (!at.isConnected) drop(); }, { once: true }); } };   // the page was drawn again under the finger
  const move = e => {
    if (y0 === null) return;
    if (e.touches.length > 1) return drop();
    const mx = e.touches[0].clientX - x0, my = e.touches[0].clientY - y0;
    if (!el) {   // the first move decides: down = pull; sideways or up = the page's own scrolling
      if (Math.abs(mx) < 8 && Math.abs(my) < 8) return;
      if (my <= 0 || Math.abs(mx) > my || window.scrollY > 0) { y0 = null; return; }
      el = document.createElement('div'); el.id = 'pull'; el.innerHTML = ic('refresh'); document.body.appendChild(el);
    }
    if (e.cancelable) e.preventDefault();
    dy = Math.max(0, Math.min(110, my * .5));
    el.style.transform = `translate(-50%, ${dy}px)`; el.style.opacity = Math.min(1, dy / 40);
    el.classList.toggle('ok', dy >= GO); $('svg', el).style.rotate = dy * 3 + 'deg';
  };
  const end = async () => {
    if (!el || dy < GO) return drop();
    const box = el; el = null; y0 = null; dy = 0; pulling = true;
    box.innerHTML = '<div class="spin sm"></div>'; box.style.transform = `translate(-50%, ${GO}px)`;
    try { notesPoll(); await routes.home(); } finally { pulling = false; box.remove(); }
  };
  for (const t of [$('header.top'), $('#main')]) {
    t.addEventListener('touchstart', start, { passive: true });
    t.addEventListener('touchmove', move, { passive: false });
    t.addEventListener('touchend', end); t.addEventListener('touchcancel', drop);
  }
}
function frameHome(tab, head, action) {
  app.innerHTML = `<header class="top">${head}${action || ''}<a class="icon-btn" href="#/home" aria-label="Home">${ic('home')}</a></header><main id="main"><div class="spin"></div></main>${tab === 'posters' ? posterNav() : ''}`;
  return $('#main');
}
function showError(main, e, retry) {
  main.innerHTML = `<div class="card empty">${ic('alert')}<p>${esc(e.message)}</p>${retry ? '<button class="btn light" id="retry">Try again</button>' : ''}</div>`;
  if (retry) $('#retry').onclick = retry;
}
async function openPdf(w, id, from, to, btn, fmt, lang) {
  busy(btn, true, 'Opening…');
  try {
    toast('Opening PDF…');
    const r = await post('pdf_link', { w, id, from, to, fmt, lang: lang || '' });
    window.open(r.url, '_system');   // the phone's browser / PDF viewer
  } catch (e) { toast(e.message); }
  finally { busy(btn, false); }
}

// ------------------------------------------------------------------ the language of what is sent to customers
/** The shop's language and whether to ask (Settings → Language for customers, same as the website). */
const sendLang = () => Object.assign({ def: 'en', ask: true, can_edit: false }, (S() && S().send_lang) || {});
/** The shop's languages for customers: [[code, name]] (app 1.39: any language; older shop websites: English / தமிழ்). */
const custLangs = () => ((sendLang().langs || [{ code: 'en', name: 'English' }, { code: 'ta', name: 'தமிழ்' }])).map(x => [x.code, x.name]);
/** GST billing on (default) — the website's Settings → Company & invoice. Off: cash bills only, no HSN codes or GST rates (app 1.41). */
const gstOn = () => !S() || S().gst !== false;
/** The shop's main languages (Settings → Languages, up to two): buttons wherever a language is picked; the rest are searched. */
const mainLangs = () => sendLang().main || [];
/** A language's English name (to search "Hindi" as well as हिन्दी). */
const langEn = c => ((sendLang().langs || []).find(x => x.code === c) || ((S() && S().langs && S().langs.list) || []).find(x => x.code === c) || {}).en || '';
/**
 * Language chips: the main languages + "More…", which opens a search of the shop's other languages under the chips.
 * No main languages = only the search ("Choose language…"). Works with wireChips(el, (name, code) => …) like chipGroup.
 */
function langChips(name, list, cur) {
  const main = mainLangs().map(c => list.find(x => x[0] === c)).filter(Boolean);
  const more = list.filter(x => !main.includes(x));
  if (!more.length) return chipGroup(name, main, cur);
  const curMore = more.find(x => x[0] === cur);
  const chip = ([v, l]) => `<button type="button" class="chip ${v === cur ? 'on' : ''}" data-v="${esc(v)}">${esc(l)}</button>`;
  return `<input type="hidden" name="${name}" value="${esc(cur)}"><div class="chips" data-chips="${name}" translate="no">${main.map(chip).join('')}`
    + `<button type="button" class="chip ${curMore ? 'on' : ''}" data-v="${esc(curMore ? cur : '')}" data-more="1">${ic('search', 'sm')}${esc(curMore ? curMore[1] : main.length ? 'More…' : 'Choose language…')}</button></div>`
    + `<div class="lmore" hidden><input type="search" placeholder="Search languages" autocomplete="off" data-nofocus="1"><div class="chips" translate="no">`
    + more.map(([v, l]) => `<button type="button" class="chip ${v === cur ? 'on' : ''}" data-pick="${esc(v)}" data-s="${esc((l + ' ' + langEn(v) + ' ' + v).toLowerCase())}">${esc(l)}</button>`).join('')
    + '</div></div>';
}
// "More…" opens / closes the search; a language picked there becomes the More chip's value and is clicked for wireChips
document.addEventListener('click', e => {
  const m = e.target.closest && e.target.closest('.chip[data-more]');
  if (m && !m._go) {
    e.stopPropagation(); e.preventDefault();
    const p = m.parentNode.nextElementSibling;
    if (p && p.classList.contains('lmore')) { p.hidden = !p.hidden; if (!p.hidden) { const i = $('input', p); i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); i.focus(); } }
    return;
  }
  const k = e.target.closest && e.target.closest('.lmore [data-pick]');
  if (k) {
    const p = k.closest('.lmore'), mm = p.previousElementSibling.querySelector('[data-more]');
    p.querySelectorAll('[data-pick]').forEach(c => c.classList.toggle('on', c === k));
    mm.dataset.v = k.dataset.pick; mm.innerHTML = ic('search', 'sm') + esc(k.textContent); p.hidden = true;
    mm._go = true; mm.click(); mm._go = false;
  }
}, true);
document.addEventListener('input', e => {
  if (!e.target.matches || !e.target.matches('.lmore input')) return;
  const q = e.target.value.trim().toLowerCase();
  e.target.parentNode.querySelectorAll('[data-pick]').forEach(b => { b.hidden = !!q && !b.dataset.s.includes(q); });
});
/** Asks the language unless asking is off or there is one only, then calls cb(code): the main languages as buttons, the others searched. */
function askLang(cb) {
  const L = sendLang(), all = custLangs();
  if (!L.ask || all.length < 2) return cb(L.def);
  const main = mainLangs().map(c => all.find(x => x[0] === c)).filter(Boolean), more = all.filter(x => !main.includes(x));
  const card = sheet(`<h3>${ic('chat')}Send in which language?</h3>
    ${main.length ? `<div class="sheet-acts">${main.map(([k, l]) => `<button class="btn ${k === L.def ? '' : 'light'}" data-lang="${esc(k)}" translate="no">${esc(l)}</button>`).join('')}</div>` : ''}
    ${more.length ? `<label class="field" style="margin-top:${main.length ? 12 : 0}px"><span>${main.length ? 'Another language' : 'Language'}</span>
      <input type="search" id="lq" placeholder="Search languages" autocomplete="off" data-nofocus="1"></label>
      <div class="list" id="ll" style="box-shadow:none;margin:0;max-height:45vh;overflow:auto" translate="no">${[...more.filter(x => x[0] === L.def), ...more.filter(x => x[0] !== L.def)].map(([k, l]) =>
        `<button type="button" class="row" data-lang="${esc(k)}" data-s="${esc((l + ' ' + langEn(k) + ' ' + k).toLowerCase())}" style="width:100%;text-align:left">
          <span class="grow"><div class="t">${esc(l)}</div>${langEn(k) && langEn(k) !== l ? `<div class="d">${esc(langEn(k))}</div>` : ''}</span>${k === L.def ? `<span class="badge">default</span>` : ''}</button>`).join('')}</div>` : ''}
    <p class="small muted" style="text-align:center;margin:10px 0 0">Main languages: Settings → Languages</p>`);
  card.querySelectorAll('[data-lang]').forEach(b => b.onclick = async () => { await closeSheet(); cb(b.dataset.lang); });
  const q = $('#lq', card);
  if (q) q.oninput = () => { const t = q.value.trim().toLowerCase(); card.querySelectorAll('#ll [data-lang]').forEach(b => { b.hidden = !!t && !b.dataset.s.includes(t); }); };
}
/** Words on the receipt / statement pictures and in their WhatsApp text, in Tamil. */
const TA_PIC = {
  'RECEIPT': 'ரசீது', 'TAX INVOICE': 'வரி விலைப்பட்டியல்', 'CASH BILL': 'ரொக்க பில்', 'No: ': 'எண்: ', 'To: ': 'பெறுநர்: ', 'ITEM': 'பொருள்',
  'AMOUNT': 'தொகை', 'Discount': 'தள்ளுபடி', 'Taxable value': 'வரிக்குரிய மதிப்பு', 'Round off': 'முழுமையாக்கல்', 'TOTAL': 'மொத்தம்',
  'Total paid': 'செலுத்தியது', 'Pending amount': 'நிலுவைத் தொகை', 'This bill due': 'இந்த பில் நிலுவை',
  'Previous balance': 'முந்தைய நிலுவை', 'Previous advance': 'முந்தைய முன்பணம்', 'Balance amount (all bills)': 'மொத்த நிலுவை (அனைத்து பில்கள்)',
  'Advance with us': 'எங்களிடம் முன்பணம்', 'Pay by UPI: ': 'UPI மூலம் செலுத்த: ', 'Thank you! Visit again.': 'நன்றி! மீண்டும் வருக.',
  'Generated ': 'உருவாக்கியது ', 'Generated on ': 'உருவாக்கிய நாள் ', 'Ph: ': 'போன்: ', 'Today': 'இன்று', 'Yesterday': 'நேற்று',
  'Account update': 'கணக்கு விவரம்', 'Opening balance': 'தொடக்க நிலுவை', 'No sales or payments in this period': 'இந்தக் காலத்தில் விற்பனை / வரவு இல்லை',
  'SALE': 'விற்பனை', 'RECEIVED': 'வரவு', ' Advance': ' முன்பணம்', ' Due': ' நிலுவை', "Today's sales": 'இன்றைய விற்பனை', 'Sales': 'விற்பனை',
  'Total sales': 'மொத்த விற்பனை', 'New sales': 'புதிய விற்பனை', 'Received': 'வரவு', 'Balance Due': 'செலுத்த வேண்டிய தொகை', 'Balance due': 'செலுத்த வேண்டிய தொகை',
  'No balance due': 'நிலுவை இல்லை', 'No balance due. Thank you!': 'நிலுவை எதுவும் இல்லை. நன்றி!',
  'Kindly pay the balance at the earliest.': 'மீதித் தொகையை விரைவில் செலுத்தவும்.', 'Thank you for your business!': 'உங்கள் வணிகத்திற்கு நன்றி!',
  'CGST': 'CGST', 'SGST': 'SGST', 'IGST': 'IGST', 'GST ': 'GST ',
  "Today's bill": 'இன்றைய பில்', 'This bill': 'இந்த பில்', 'Subtotal': 'கூட்டுத்தொகை', 'Paid': 'செலுத்தியது', 'Balance': 'நிலுவை', 'Balance today (all bills)': 'இன்றைய மொத்த நிலுவை', 'Advance today': 'இன்றைய முன்பணம்',
  'Payment receipt': 'பணம் பெற்ற ரசீது', 'Cash': 'ரொக்கம்', 'Bank': 'வங்கி', 'Cheque': 'காசோலை', 'PAYMENT RECEIPT': 'பணம் பெற்ற ரசீது', 'From: ': 'பெயர்: ', 'Old balance': 'முந்தைய நிலுவை', 'Old advance': 'முந்தைய முன்பணம்',
  'Amount received': 'பெற்ற தொகை', 'Amount refunded': 'திருப்பிய தொகை', 'Paid by': 'செலுத்திய முறை', 'Against bill': 'பில்', 'Note': 'குறிப்பு',
  'Balance now': 'இப்போது நிலுவை', 'Advance now': 'இப்போது முன்பணம்', 'Account': 'கணக்கு', 'Settled ✓': 'முடிந்தது ✓', 'Thank you!': 'நன்றி!',
};
let picLang = 'en';   // language of the picture being drawn
let picL = null;      // app 1.39: its words (any language of the shop; Tamil also has TA_PIC)
const tr = s => picLang === 'en' ? s : picLang === 'ta' ? (TA_PIC[s] ?? trIn(picL, s) ?? s) : (trIn(picL, s) ?? s);
/** A picture text with {names}: trv('Up to {date}', {date}) */
const trv = (en, v) => fillV(picLang === 'en' ? en : (trIn(picL, en) ?? en), v);
async function setPicLang(code) { picLang = code || 'en'; picL = picLang !== 'en' ? await getDict(picLang) : null; }
const picLocale = () => picLang === 'en' ? 'en-IN' : picLang === 'ta' ? 'ta-IN' : picLang;

/** Bill or receipt PDF: the app attaches the file and opens the phone's share menu (WhatsApp, Gmail, Drive, Bluetooth…). */
function shareBill(id, fmt, btn) { askLang(lang => shareBillIn(id, fmt, btn, lang)); }
async function shareBillIn(id, fmt, btn, lang) {
  busy(btn, true, 'Preparing…');
  try {
    const r = await post('bill_share', { id, fmt, lang });
    const att = await attAsk(r.files); if (att === null) return busy(btn, false);
    if (att.length) return shareWith([{ url: r.url, name: r.file, mime: 'application/pdf' }, ...att], r.text, r.phone).finally(() => busy(btn, false));
    if (window.BilloraNative) { window.BilloraNative.sharePdf(r.url, r.file, r.text, r.phone || ''); toast('Opening share…'); }
    else if (navigator.share) { try { await navigator.share({ text: r.text, url: r.url }); } catch (e) { } }   // browser: the link instead of the file
    else window.open('https://wa.me/' + (r.phone || '') + '?text=' + encodeURIComponent(r.text + '\n' + r.url), '_system');
  } catch (e) { toast(e.message); }
  setTimeout(() => busy(btn, false), 1200);
}
/** App 1.69: the bill has photos or PDFs: do they go along? → the files to send, [] = only the bill, null = closed without an answer. */
async function attAsk(files) {
  if (!files || !files.length) return [];
  await closeSheet();
  return new Promise(res => {
    const n = files.length, card = sheet(`<h3>${ic('image')}Send the attachments too?</h3><p class="small muted" style="margin:-6px 0 12px">${n === 1 ? 'This bill has 1 photo or PDF.' : `This bill has ${n} photos or PDFs.`}</p><div class="dl2">
      <button type="button" class="btn wa" data-at="1">${ic('image')}With attachments<small>Bill and all files</small></button>
      <button type="button" class="btn light" data-at="0">${ic('file')}Without<small>Only the bill</small></button></div>`);
    let done = false; const end = v => { if (!done) { done = true; res(v); } };
    card.querySelectorAll('[data-at]').forEach(b => b.onclick = async () => { const v = b.dataset.at === '1' ? files : []; done = true; await closeSheet(); res(v); });
    const gone = setInterval(() => { if (done || !card.isConnected || $('#sheet').hidden) { clearInterval(gone); end(null); } }, 250);   // closed with back or a tap outside
  });
}
/** Several files in one share: {url | data (a data: URL), name, mime}. The first is the bill. */
async function shareWith(files, text, phone) {
  if (nativeHas('shareFiles')) { window.BilloraNative.shareFiles(JSON.stringify(files), text || '', phone || ''); toast('Opening share…'); return; }
  try {
    const F = await Promise.all(files.map(async f => new File([await (await fetch(f.data || f.url)).blob()], f.name, { type: f.mime })));
    if (navigator.canShare && navigator.canShare({ files: F })) return await navigator.share({ files: F, text });
    for (const f of F) { const a = document.createElement('a'); a.href = URL.createObjectURL(f); a.download = f.name; document.body.appendChild(a); a.click(); a.remove(); }
    toast('Files downloaded. Attach them in WhatsApp.');
  } catch (e) { if (e.name !== 'AbortError') toast('Could not share the files'); }
}
window.shareDone = (ok, msg) => { if (!ok) toast(msg || 'Could not share it'); };

// ------------------------------------------------------------------ pictures for WhatsApp (receipt, statement) — drawn on the phone
const PIC_FONT = 'Figtree, system-ui, -apple-system, Roboto, "Noto Sans", "Noto Sans Tamil", "Nirmala UI", sans-serif';
const dlong = s => { const t = dmy(s); return t ? t.slice(0, -2) + s.slice(0, 4) : ''; };   // 02-Dec-2026
/** Digits after the dot in messages and pictures: none for whole rupees, unless the shop wants ".00" (Settings → WhatsApp messages). */
const waDp = n => Number.isInteger(Math.round(Number(n || 0) * 100) / 100) && !((S() && S().wa_msg) || {}).zeros ? 0 : 2;
const picMoney = (n, dp) => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: dp ? waDp(n) : 0, maximumFractionDigits: 2 });
function loadImg(src) { return new Promise(res => { if (!src) return res(null); const i = new Image(); i.onload = () => res(i); i.onerror = () => res(null); i.src = src; }); }
/** A tall scratch canvas + drawing helpers; done(y) crops it to the content and gives a PNG data URL. */
function painter(W, maxH) {
  const SC = Math.min(2, 30000 / maxH);   // stay under the canvas height limit
  const cv = document.createElement('canvas'); cv.width = W * SC; cv.height = maxH * SC;
  const g = cv.getContext('2d'); g.scale(SC, SC);
  const P = {
    g,
    font: (w, px) => { g.font = `${w} ${px}px ${PIC_FONT}`; },
    text: (t, x, y, align = 'left', color = '#1f2937') => { g.fillStyle = color; g.textAlign = align; g.fillText(t, x, y); },
    fit: (t, max) => { t = String(t ?? ''); if (g.measureText(t).width <= max) return t; while (t.length > 1 && g.measureText(t + '…').width > max) t = t.slice(0, -1); return t + '…'; },
    wrap: (t, max, lines = 2) => {
      const out = []; let cur = '';
      for (const w of String(t ?? '').split(/\s+/).filter(Boolean)) {
        const tryS = cur ? cur + ' ' + w : w;
        if (g.measureText(tryS).width <= max) cur = tryS; else { if (cur) out.push(cur); cur = w; }
        if (out.length === lines) break;
      }
      if (out.length < lines && cur) out.push(cur);
      if (out.length === lines && out.join(' ').length < String(t).trim().length) out[lines - 1] = P.fit(out[lines - 1] + '…', max);
      return out.map(l => P.fit(l, max));
    },
    rrect: (x, y, w, h, r, fill, stroke) => {
      g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r);
      g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath();
      if (fill) { g.fillStyle = fill; g.fill(); } if (stroke) { g.strokeStyle = stroke; g.lineWidth = 1.5; g.stroke(); }
    },
    rule: (x1, x2, y, color = P.lineC || '#e5e7eb', dash) => { g.save(); g.strokeStyle = color; g.lineWidth = 1; if (dash) g.setLineDash([5, 4]); g.beginPath(); g.moveTo(x1, y); g.lineTo(x2, y); g.stroke(); g.restore(); },
    done: y => { const out = document.createElement('canvas'); out.width = W * SC; out.height = Math.ceil(y * SC); out.getContext('2d').drawImage(cv, 0, 0); return out.toDataURL('image/png'); },
  };
  return P;
}
const accentHex = () => (S() && S().themes !== false && accOk(look.accent) ? ACCENTS[look.accent] : null) || ACCENTS.blue;

/**
 * app 1.68: a customer's account around one bill (API acct), as rows {l: label, v: amount, c: due | ok, b: bold, rule: a line above}:
 * old balance, today's bill, subtotal, − collection, balance; the balance today when something came after the bill.
 */
function acctRows(a, b) {
  const R = [], old = Math.abs(a.old) > 0.5, got = Math.abs(a.got) > 0.004, m = n => picMoney(Math.abs(n), 2);
  if (old) R.push({ l: a.old < 0 ? 'Old advance' : 'Old balance', v: (a.old < 0 ? '− ' : '') + m(a.old), c: a.old < 0 ? 'ok' : 'due' });
  R.push({ l: b.date === ymd(new Date()) ? "Today's bill" : 'This bill', v: m(a.bill) });
  if (old && got) R.push({ l: 'Subtotal', v: (a.sub < 0 ? '− ' : '') + m(a.sub), rule: true });
  if (got) R.push({ l: 'Paid', v: (a.got < 0 ? '+ ' : '− ') + m(a.got), c: 'ok', mode: b.mode && b.mode !== 'Credit' ? (b.mode === 'Bank Transfer' ? 'Bank' : b.mode) : '', rc: a.rc || '' });
  R.push({ l: a.balance < -0.5 ? 'Advance with us' : 'Balance', v: m(a.balance), c: a.balance > 0.5 ? 'due' : 'ok', b: true, rule: true });
  if (Math.abs(a.now - a.balance) > 0.5) R.push({ l: a.now < -0.5 ? 'Advance today' : 'Balance today (all bills)', v: m(a.now), c: a.now > 0.5 ? 'due' : 'ok', b: true });
  R[R.length - 1].box = true;   // app 1.69: what is owed in the end stands in a border
  return R;
}
const acctHtml = (a, b) => acctRows(a, b).map(r => `<div class="kv ${r.b ? 'b' : ''}${r.box ? ' kvbox ' + r.c : r.rule ? ' akrule' : ''}"><span><span>${r.l}</span>${r.mode ? ' · ' + esc(r.mode) : ''}${r.rc ? ' · ' + esc(r.rc) : ''}</span><span class="${r.c || ''}">${r.v}</span></div>`).join('');

/** The one amount that stands out on a bill / payment receipt (what is owed in the end): large, in a border. Gives the next y. */
function picBoxed(P, X, y, W, l, v, color, C) {
  y += 14; P.rrect(X, y, W - 2 * X, 56, 10, null, color); P.g.lineWidth = 3; P.g.stroke();
  P.font('700', 17); P.text(P.fit(l, W - 2 * X - 210), X + 18, y + 35, 'left', C.ink); P.font('800', 26); P.text(v, W - X - 18, y + 37, 'right', color);
  return y + 58;
}

/** Receipt picture of a bill (data from API "bill" with shop=1): shop, items, totals, paid / pending / balance. */
async function receiptPicture(r) {
  const b = r.bill, shop = r.shop || { name: S().shop.name }, gst = b.type === 'gst', W = 560, C = picSkin(), X = C.x;
  const P = painter(W, 1100 + r.lines.length * 70 + r.payments.length * 26);
  const { font, text, fit, wrap, rule } = P;
  let y = await slipHead(P, gst ? shop : { ...shop, gstin: '' }, W, X, tr(b.receipt ? 'RECEIPT' : gst ? 'TAX INVOICE' : 'CASH BILL'), C);
  y += 28; font('800', 18); text(fit(tr('No: ') + b.no, W - 2 * X - 170), X, y, 'left', C.ink);
  font('400', 14); text(dlong(b.date) + (r.time ? '  ' + r.time : ''), W - X, y, 'right', C.mute);
  y += 22; font('600', 15); text(fit(tr('To: ') + b.customer, W - 2 * X - (b.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (b.phone) { font('400', 14); text(b.phone, W - X, y, 'right', C.mute); }
  if (b.note) { y += 19; font('400', 13); text(fit(b.note, W - 2 * X), X, y, 'left', C.mute); }
  y += 14; rule(X, W - X, y);
  y += 20; font('600', 12); text(tr('ITEM'), X, y, 'left', C.mute); text(tr('AMOUNT'), W - X, y, 'right', C.mute);
  y += 9; rule(X, W - X, y);
  r.lines.forEach(l => {
    font('600', 15);
    for (const t of wrap(l.name, W - 2 * X, 2)) { y += 21; text(t, X, y, 'left', C.ink); }
    y += 20; font('400', 13);
    text(`${qty(l.qty)}${l.unit ? ' ' + l.unit : ''} × ${picMoney(l.rate, 2)}${l.disc ? ' − ' + picMoney(l.disc, 2) : ''}${gst ? '  ·  GST ' + (+l.gst) + '%' : ''}`, X, y, 'left', C.mute);
    font('700', 15); text(picMoney(l.amount, 2), W - X, y, 'right', C.ink);
    y += 10; rule(X, W - X, y, C.faint);
  });
  const kv = (l, v, color = C.ink, bold) => { y += 24; font(bold ? '700' : '400', 15); text(l, X, y, 'left', bold ? C.ink : C.mute); font(bold ? '700' : '600', 15); text(v, W - X, y, 'right', color); };
  y += 4;
  if (b.discount) kv(tr('Discount'), '− ' + picMoney(b.discount, 2));
  if (gst) {
    kv(tr('Taxable value'), picMoney(b.taxable, 2));
    if (b.igst) kv('IGST', picMoney(b.igst, 2)); else { kv('CGST', picMoney(b.cgst, 2)); kv('SGST', picMoney(b.sgst, 2)); }
  }
  if (Math.abs(b.round) > 0.004) kv(tr('Round off'), (b.round > 0 ? '+ ' : '− ') + picMoney(Math.abs(b.round), 2));
  // app 1.69: the bill amount is a plain line; the total balance is the one that stands out
  const boxed = (l, v, color) => { y = picBoxed(P, X, y, W, l, v, color, C); };
  y += 10; rule(X, W - X, y); y += 26; font('700', 17); text(tr('TOTAL'), X, y, 'left', C.ink); text(picMoney(b.total, 2), W - X, y, 'right', C.ink); y += 10; rule(X, W - X, y);
  if (b.acct) {   // app 1.68: old balance, this bill, subtotal, − collection, balance
    const col = { due: C.red, ok: C.green };
    for (const r of acctRows(b.acct, b)) { if (r.box) { boxed(tr(r.l), r.v, col[r.c] || C.ink); continue; } if (r.rule) { y += 12; rule(X, W - X, y); } kv(tr(r.l) + (r.mode ? ' (' + tr(r.mode) + ')' : '') + (r.rc ? ' · ' + r.rc : ''), r.v, col[r.c] || C.ink, r.b); }
  } else {
    kv(tr('Total paid') + (b.mode && b.mode !== 'Credit' && b.paid > 0 ? ' (' + (b.mode === 'Bank Transfer' ? 'Bank' : b.mode) + ')' : ''), picMoney(b.paid, 2), C.green);
    const all = b.balance !== null && b.balance !== undefined;
    if (all) kv(tr('This bill due'), picMoney(b.due, 2), b.due > 0.5 ? C.red : C.ink); else boxed(tr('This bill due'), picMoney(b.due, 2), b.due > 0.5 ? C.red : C.green);
    const prev = b.balance !== null && b.balance !== undefined ? b.balance - b.due : 0;   // an older shop website: the customer's other bills / payments
    if (Math.abs(prev) > 0.5) kv(tr(prev < 0 ? 'Previous advance' : 'Previous balance'), picMoney(Math.abs(prev), 2), prev > 0 ? C.red : C.green);
    if (all) boxed(tr(b.balance < -0.5 ? 'Advance with us' : 'Balance amount (all bills)'), picMoney(Math.abs(b.balance), 2), b.balance > 0.5 ? C.red : C.green);
  }
  y += 16; rule(X, W - X, y, C.dash, true);
  if (b.due > 0.5 && shop.upi) { y += 26; font('600', 14); text(tr('Pay by UPI: ') + shop.upi, W / 2, y, 'center', C.ink); }
  y += 28; font('600', 16); text(tr('Thank you! Visit again.'), W / 2, y, 'center', C.ink);
  y += 20; font('400', 11); text(tr('Generated ') + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}

/** Receipt as a picture: preview, then the share menu. Receipts never go as PDF. */
function receiptImageSheet(id, btn) { askLang(lang => receiptImageIn(id, btn, lang)); }
async function receiptImageIn(id, btn, lang) {
  busy(btn, true, 'Preparing…');
  let r, sh, url, att = [];
  try {
    [r, sh] = await Promise.all([api('bill', { id, shop: 1 }), post('bill_share', { id, fmt: 'receipt', lang })]);
    att = await attAsk(sh.files); if (att === null) return busy(btn, false);
    await setPicLang(lang); url = await receiptPicture(r);
  } catch (e) { toast(e.message); return busy(btn, false); }
  finally { picLang = 'en'; }
  busy(btn, false);
  const file = sh.file.replace(/\.pdf$/i, '') + '.png';
  const card = sheet(`<h3>${lang === 'ta' ? 'ரசீது படம்' : 'Receipt picture'}</h3><img class="pic" src="${url}" alt="Receipt ${esc(r.bill.no)}">${att.length ? `<p class="small muted" style="text-align:center;margin:8px 0 0">${ic('image', 'sm')} <span>${att.length === 1 ? '1 attachment goes with it' : att.length + ' attachments go with it'}</span></p>` : ''}${waChipsHtml()}
    <div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share picture</button>${saveBtn()}</div>`);
  saveWire(card, () => [url, file]);
  waChipsWire(card, async () => { try { await setPicLang(lang); return url = await receiptPicture(r); } finally { picLang = 'en'; } });
  $('#si', card).onclick = () => att.length ? shareWith([{ data: url, name: file, mime: 'image/png' }, ...att], sh.text, sh.phone) : sharePicture(url, file, sh.text, sh.phone);
}

/** Small icon button beside every Share: keeps the picture in the phone's gallery (Pictures / Billora). saveWire gives it the picture. */
const saveBtn = (off = '') => `<button type="button" class="btn light svb" data-save ${off} aria-label="Save to gallery" title="Save to gallery">${ic('download')}</button>`;
function saveWire(el, get) { const b = $('[data-save]', el); if (b) b.onclick = () => { const [url, file] = get() || []; if (url) savePicture(url, file); }; }
function savePicture(dataUrl, file) {
  if (nativeHas('saveImage')) { window.BilloraNative.saveImage(dataUrl, file); return; }
  const a = document.createElement('a'); a.href = dataUrl; a.download = file; document.body.appendChild(a); a.click(); a.remove(); toast('Picture downloaded');
}
/** The small icon beside Share on a bill: its receipt picture straight into the gallery. */
function receiptSave(id, btn) {
  askLang(async lang => {
    busy(btn, true);
    try {
      const r = await api('bill', { id, shop: 1 }); await setPicLang(lang);
      savePicture(await receiptPicture(r), 'bill-' + String(r.bill.no).replace(/[^\w-]+/g, '-') + '.png');
    } catch (e) { toast(e.message); } finally { picLang = 'en'; busy(btn, false); }
  });
}
/** Hands a picture to the phone's share menu (app or browser), else download + wa.me. */
async function sharePicture(dataUrl, file, text, phone) {
  if (window.BilloraNative && window.BilloraNative.shareImage) { window.BilloraNative.shareImage(dataUrl, file, text || '', phone || ''); toast('Opening share…'); return; }
  try {
    const blob = await (await fetch(dataUrl)).blob(), f = new File([blob], file, { type: blob.type || 'image/png' });
    if (navigator.canShare && navigator.canShare({ files: [f] })) { await navigator.share({ files: [f], text }); return; }
  } catch (e) { if (e.name === 'AbortError') return; }
  const a = document.createElement('a'); a.href = dataUrl; a.download = file; document.body.appendChild(a); a.click(); a.remove();
  window.open('https://wa.me/' + (phone || '') + '?text=' + encodeURIComponent(text || ''), '_system');
}

// ---------- statement picture (same as the website's "Send Due Reminder" image): pending, each day's sales / payments, balance
const STMT_MAX_EVENTS = 120;   // long periods: the latest entries; earlier ones go into the pending amount
function stmtCut(t) {
  if (t.events.length <= STMT_MAX_EVENTS) return t;
  let start = t.events.length - STMT_MAX_EVENTS;
  const firstDay = t.events[start].date;
  while (start < t.events.length && t.events[start].date === firstDay && start > 0 && t.events[start - 1].date === firstDay) start++;
  if (start >= t.events.length) start = t.events.length - STMT_MAX_EVENTS;
  const ev = t.events.slice(start), prev = t.events[start - 1];
  const sum = k => Math.round(ev.filter(e => e.kind === k).reduce((a, e) => a + e.amount, 0) * 100) / 100;
  return { ...t, from: ev[0].date, all: false, cut: true, opening: prev.due, events: ev, sales: sum('sale'), received: sum('received') };
}
const stmtOneDay = t => t.from === t.to;
const stmtUpTo = d => picLang === 'ta' ? dlong(d) + ' வரை' : trv('Up to {date}', { date: dlong(d) });
const stmtPeriod = (t, today) => !t.from ? stmtUpTo(t.to) : stmtOneDay(t) ? (t.to === today ? tr('Today') : dlong(t.to)) : picLang === 'ta' ? `${dlong(t.from)} முதல் ${dlong(t.to)} வரை` : trv('{from} to {to}', { from: dlong(t.from), to: dlong(t.to) });
/** app 1.68: one WhatsApp message's switches (session field wa_msg; an older shop website: everything on). */
const waMsg = k => ((S() && S().wa_msg) || {})[k] || { on: true, p: {}, foot: '' };
/** A message from [part, line] pairs; '' when it is switched off. */
const waText = (k, lines) => { const M = waMsg(k); return !M.on ? '' : [...lines.filter(([p]) => !p || M.p[p] !== false).map(x => x[1]), ...(M.foot ? [M.foot] : [])].join('\n').trim(); };
function stmtMessage(d) {
  const t = d.tl, one = stmtOneDay(t), shop = d.shop, m = n => picMoney(n), ta = picLang === 'ta';
  const M = waMsg('statement'), L = [], add = (k, ...x) => { if (M.p[k] !== false) L.push(...x); };   // app 1.68: what is in it = Settings → WhatsApp messages
  if (!M.on) return '';
  add('greet', ta ? `அன்புள்ள ${d.customer},` : trv('Dear {name},', { name: d.customer }));
  add('head', ta ? `${shop.name} — கணக்கு விவரம் (${stmtPeriod(t, d.today)}):` : trv('Account update from {shop} ({period}):', { shop: shop.name, period: stmtPeriod(t, d.today) }), '');
  add('open', `${tr(t.all ? 'Opening balance' : 'Pending amount')}: ${m(t.opening)}`);
  if (t.sales) add('sales', `${tr(one && t.to === d.today ? "Today's sales" : t.all ? 'Total sales' : 'New sales')}: ${m(t.sales)}`);
  if (t.received) add('recv', `${tr('Received')}: ${m(t.received)}`);
  add('bal', t.balance > 0.5 ? `*${tr('Balance due')}: ${m(t.balance)}*` : t.balance < -0.5 ? `${tr('Advance with us')}: ${m(-t.balance)}` : tr('No balance due. Thank you!'));
  if (t.balance > 0.5) { add('ask', '', tr('Kindly pay the balance at the earliest.')); if (shop.upi) add('upi', `UPI: ${shop.upi}`); }
  add('sign', '', `— ${shop.name}${shop.phone ? ', ' + shop.phone : ''}`);
  if (M.foot) L.push(M.foot);
  return L.join('\n').trim();
}
async function statementPicture(d) {
  const t = stmtCut(d.tl), shop = d.shop, W = 720, X = 28, m = n => picMoney(n);
  const C = { ink: '#1f2937', mute: '#6b7280', line: '#e5e7eb', brand: accentHex(), red: '#dc2626', green: '#15803d', greenBg: '#e9f7ef', greenBd: '#bfe5cc',
              orange: '#c2410c', orangeBg: '#fff3ea', orangeBd: '#fbd5b5', bg: '#f4f6fb' };
  const dayLabel = day => {
    if (day === d.today) return tr('Today');
    const y = new Date(d.today + 'T00:00:00Z'); y.setUTCDate(y.getUTCDate() - 1);
    if (day === y.toISOString().slice(0, 10)) return tr('Yesterday');
    return new Date(day + 'T00:00:00').toLocaleDateString(picLocale(), { weekday: 'short' }) + ', ' + dlong(day);
  };
  const maxH = 1400 + t.events.length * 150 + new Set(t.events.map(e => e.date)).size * 60;
  const P = painter(W, maxH), { g, font, text, fit, wrap, rrect } = P;
  const logo = await loadImg(shop.logo);
  g.fillStyle = C.bg; g.fillRect(0, 0, W, maxH);
  g.fillStyle = C.brand; g.fillRect(0, 0, W, 104);
  let hx = X;
  if (logo) { const hh = 64, ww = Math.min(130, logo.width * hh / logo.height); rrect(X - 4, 16, ww + 8, hh + 8, 8, '#fff'); g.drawImage(logo, X, 20, ww, hh); hx = X + ww + 18; }
  font('700', 26); text(fit(shop.name, W - hx - X), hx, 50, 'left', '#fff');
  font('400', 14); text(fit([shop.address, shop.phone && tr('Ph: ') + shop.phone].filter(Boolean).join(' · '), W - hx - X), hx, 78, 'left', 'rgba(255,255,255,.85)');
  let y = 104;
  g.fillStyle = '#fff'; g.fillRect(0, y, W, 70);
  font('700', 21); text(fit(d.customer, W - 2 * X - 220), X, y + 32, 'left', C.ink);
  font('400', 14); text(d.phone ? tr('Ph: ') + d.phone : '', X, y + 54, 'left', C.mute);
  font('600', 15); text(!t.from ? stmtUpTo(t.to) : stmtOneDay(t) ? dlong(t.to) : dlong(t.from) + ' – ' + dlong(t.to), W - X, y + 32, 'right', C.mute);
  font('400', 13); text(tr('Account update'), W - X, y + 54, 'right', C.mute);
  y += 70; g.fillStyle = C.line; g.fillRect(0, y, W, 1);
  y += 18; rrect(X, y, W - 2 * X, 58, 10, '#fff', C.line);
  font('600', 18); text(t.all ? tr('Opening balance') : t.cut ? (picLang === 'ta' ? dlong(t.from) + 'க்கு முன் நிலுவை' : trv('Pending before {date}', { date: dlong(t.from) })) : tr('Pending amount'), X + 18, y + 36, 'left', C.ink);
  font('800', 22); text(m(t.opening), W - X - 18, y + 37, 'right', t.opening > 0.5 ? C.red : C.green);
  y += 58;
  const bw = 400, inner = bw - 36;
  let day = null;
  if (!t.events.length) { y += 44; font('italic 400', 16); text(tr('No sales or payments in this period'), W / 2, y, 'center', C.mute); y += 10; }
  for (const e of t.events) {
    if (e.date !== day) {
      day = e.date; y += 26;
      font('600', 14); const lbl = dayLabel(day), lw = g.measureText(lbl).width + 30;
      rrect(W / 2 - lw / 2, y, lw, 28, 14, '#dfe3ee'); text(lbl, W / 2, y + 19, 'center', '#374151'); y += 28;
    }
    const sale = e.kind === 'sale';
    font('400', 16); const lines = e.note ? wrap(e.note, inner, 2) : [];
    const bh = 58 + lines.length * 22, bx = sale ? W - X - bw : X;
    y += 16;
    rrect(bx, y, bw, bh, 12, sale ? C.orangeBg : C.greenBg, sale ? C.orangeBd : C.greenBd);
    font('800', 26); text((sale ? '↑ ' : '↓ ') + m(e.amount), bx + 18, y + 38, 'left', sale ? C.orange : C.green);
    font('600', 12); text(tr(sale ? 'SALE' : 'RECEIVED'), bx + bw - 16, y + 22, 'right', sale ? C.orange : C.green);
    if (e.time) { font('400', 13); text(e.time, bx + bw - 16, y + 40, 'right', C.mute); }
    font('400', 16); lines.forEach((l, i) => text(l, bx + 18, y + 66 + i * 22, 'left', '#374151'));
    y += bh;
    font('600', 15); text(m(e.due) + tr(e.due < -0.5 ? ' Advance' : ' Due'), sale ? W - X - 6 : X + 6, y + 22, sale ? 'right' : 'left', e.due > 0.5 ? C.mute : C.green);
    y += 28;
  }
  y += 24; rrect(X, y, W - 2 * X, 110, 12, '#fff', C.line);
  const one = stmtOneDay(t), days = t.from ? Math.round((new Date(t.to) - new Date(t.from)) / 864e5) + 1 : 0;
  const salesLbl = one && t.to === d.today ? tr("Today's sales") : one ? tr('Sales') : t.all ? tr('Total sales') : picLang === 'ta' ? 'விற்பனை (' + days + ' நாட்கள்)' : trv('Sales ({days} days)', { days });
  font('500', 18); text(salesLbl, X + 18, y + 40, 'left', C.ink); font('700', 19); text('+ ' + m(t.sales), W - X - 18, y + 40, 'right', C.orange);
  g.fillStyle = C.line; g.fillRect(X + 18, y + 56, W - 2 * X - 36, 1);
  font('500', 18); text(tr('Received'), X + 18, y + 88, 'left', C.ink); font('700', 19); text('− ' + m(t.received), W - X - 18, y + 88, 'right', C.green);
  y += 126;
  const due = t.balance > 0.5, adv = t.balance < -0.5;
  rrect(X, y, W - 2 * X, 84, 12, due ? C.red : C.green);
  font('600', 20); text(tr(due ? 'Balance Due' : adv ? 'Advance with us' : 'No balance due'), X + 22, y + 52, 'left', '#fff');
  font('800', 34); text(m(Math.abs(t.balance)), W - X - 22, y + 55, 'right', '#fff');
  y += 118; font('500', 16);
  text(due ? (shop.upi ? tr('Pay by UPI: ') + shop.upi : tr('Kindly pay the balance at the earliest.')) : tr('Thank you for your business!'), W / 2, y, 'center', '#374151');
  y += 24; font('400', 12); text(tr('Generated on ') + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', '#9ca3af');
  return P.done(y + 22);
}

/** Statement picture for WhatsApp: last 7 days by default, other periods / own dates on top; PDF of the same period below. */
function statementSheet(c) {
  let period = '7', seq = 0, cur = null, lang = sendLang().def;
  const card = sheet(`<h3>Due reminder</h3><p class="small muted" style="margin:-8px 0 10px">A picture of the account to share: pending, each day's sales and payments, balance due.</p>
    <div class="chips">${chipGroup('sp', [['1', 'Today'], ['3', '3 days'], ['7', '7 days'], ['30', '30 days'], ['month', 'This month'], ['last', 'Last month'], ['all', 'All'], ['custom', 'Dates…']], period)}</div>
    ${custLangs().length > 1 ? `<div style="margin-top:6px">${langChips('sl', custLangs(), lang)}</div>` : ''}
    <div class="dates" id="cus" hidden><label class="field"><span>From</span><input type="date" id="f1" data-nofocus="1"></label>
      <label class="field"><span>To</span><input type="date" id="f2" data-nofocus="1" max="${ymd(new Date())}"></label></div>
    <div id="pv" class="pv"><div class="spin"></div></div>
    <div class="sheet-acts"><button class="btn wa" id="si" disabled>${ic('share')}Share picture</button>${saveBtn('disabled')}
    <button class="btn light" id="sp">${ic('file')}Statement PDF (same dates)</button></div>`);
  const range = () => {
    const n = new Date(), t = ymd(n);
    if (/^\d+$/.test(period)) return [ymd(new Date(n.getFullYear(), n.getMonth(), n.getDate() - (+period - 1))), t];
    if (period === 'custom') { const a = $('#f1', card).value, b = $('#f2', card).value || t; return a && a > b ? [b, a] : [a, b]; }
    if (period === 'all') return ['', t];
    const [f, to] = periodRange(period); return [f, to || t];
  };
  const load = async () => {
    const my = ++seq, pv = $('#pv', card), [from, to] = range();
    $('#si', card).disabled = $('[data-save]', card).disabled = true;
    pv.innerHTML = '<div class="spin"></div>';
    try {
      const d = await api('timeline', { id: c.id, from, to });
      await setPicLang(lang); let url, text;
      try { url = await statementPicture(d); text = stmtMessage(d); } finally { picLang = 'en'; }
      if (my !== seq) return;
      cur = { url, d, from, to, text };
      pv.innerHTML = `<img class="pic" src="${url}" alt="Statement">${d.tl.events.length > STMT_MAX_EVENTS ? `<p class="small muted">Long period: the picture shows the latest ${STMT_MAX_EVENTS} entries. The PDF has all.</p>` : ''}`;
      $('#si', card).disabled = $('[data-save]', card).disabled = false;
    } catch (e) { if (my === seq) showError(pv, e, load); }
  };
  wireChips(card, (k, v) => {
    if (k === 'sl') { lang = v; return load(); }
    period = v;
    $('#cus', card).hidden = v !== 'custom';
    if (v === 'custom') { $('#f1', card).value ||= ymd(new Date(Date.now() - 6 * 864e5)); $('#f2', card).value ||= ymd(new Date()); }
    load();
  });
  $('#f1', card).onchange = $('#f2', card).onchange = load;
  const stFile = () => (c.name.replace(/[^A-Za-z0-9]+/g, '_').replace(/^_|_$/g, '').toLowerCase() || 'customer') + '_statement_' + (cur.from || 'all') + '_to_' + cur.to + '.png';
  $('#si', card).onclick = () => { if (cur) sharePicture(cur.url, stFile(), cur.text, cur.d.wa); };
  saveWire(card, () => cur && [cur.url, stFile()]);
  $('#sp', card).onclick = e => { const [from, to] = range(); openPdf('stmt', +c.id, from, period === 'all' ? '' : to, e.currentTarget, '', lang); };
  load();
}
// ------------------------------------------------------------------ bottom sheet
function sheet(html, onMount) {
  const sh = $('#sheet'), card = $('.sheet-card', sh);
  card.innerHTML = '<div class="grab"></div>' + html;
  sh.hidden = false;
  history.pushState({ sheet: 1 }, '');   // the phone's back button closes the sheet
  onMount && onMount(card);
  const f = card.querySelector('input:not([type=hidden]):not([readonly])'); if (f && !f.dataset.nofocus && !tour) setTimeout(() => f.focus(), 250);   // a lesson (learn.js) does not open the keyboard
 
  return card;
}
/** Hides the sheet; when it also has to step back in history, resolves after that step (so a following hash change is not undone). */
function closeSheet(fromPop) {
  const sh = $('#sheet');
  if (sh.hidden) return Promise.resolve();
  sh.hidden = true;
  sh.querySelectorAll('video').forEach(v => v.pause());   // a lesson video (learn.js) stops when the sheet closes
  if (fromPop || !(history.state && history.state.sheet)) return Promise.resolve();
  return new Promise(ok => { addEventListener('popstate', () => setTimeout(ok), { once: true }); history.back(); });
}
$('#sheet').addEventListener('click', e => { if (e.target.closest('[data-close]')) closeSheet(); });
addEventListener('popstate', () => closeSheet(true));

/** Wires a form in a sheet: collects named fields, posts, shows the error inside. */
function sheetForm(card, action, done, extra, files) {   // files: attBox() — sent one by one once the record is saved
  const form = $('form', card);
  form.onsubmit = async ev => {
    ev.preventDefault();
    const body = Object.fromEntries(new FormData(form).entries());
    Object.assign(body, extra ? extra(form) : {});
    const btn = $('button[type=submit]', form); busy(btn, true, 'Saving…');
    try { const r = await post(action, body); balGot = null; if (form.draft) form.draft.saved(); if (files && files.changed()) { busy(btn, true, 'Saving the files…'); await files.save(r.id); } await closeSheet(); done(r); }
    catch (e) { if (form.draft && e.status) form.draft.refused(); $('.err', form)?.remove(); form.insertAdjacentHTML('afterbegin', `<div class="err">${esc(e.message)}</div>`); busy(btn, false); }
  };
}
/** app 1.75: "From / Into account" of a payment form: <div data-acc></div> inside it (money_acc.js). null = nothing to choose (one place for the money, or an older server). */
let balGot = null;   // the balances, asked again after 20 seconds
function accWire(card, opt) {
  const el = $('[data-acc]', card), info = S() && S().accounts;
  if (!el || !info || !window.maPick) return null;
  const load = () => { if (!balGot || Date.now() - balGot.t > 20000) balGot = { t: Date.now(), p: api('money_balances').then(r => r.bal) }; return balGot.p; };
  return maPick(el, info, { load, ...opt });
}
function chipGroup(name, opts, val) {
  return `<input type="hidden" name="${name}" value="${esc(val)}"><div class="chips" data-chips="${name}">`
    + opts.map(([v, l]) => `<button type="button" class="chip ${v === val ? 'on' : ''}" data-v="${esc(v)}">${esc(l)}</button>`).join('') + '</div>';
}
/** App 1.62: tabs on top of their content, in one card: [[key, label, icon, count]]. Wired by wireChips like any choice. */
function tabCard(opts, val) {
  return `<div class="tabcard"><input type="hidden" name="tab" value="${esc(val)}"><div class="tabbar" data-chips="tab" role="tablist">`
    + opts.map(([v, l, i, n]) => `<button type="button" class="chip ${v === val ? 'on' : ''}" data-v="${esc(v)}" role="tab">${ic(i)}<span>${esc(l)}</span>${n ? `<em>${n}</em>` : ''}</button>`).join('') + '</div><div id="pane"></div></div>';
}
/** The chosen chip of a long row is scrolled into sight. */
const chipsShow = el => el.querySelectorAll('.chips .chip.on').forEach(c => { c.parentElement.scrollLeft = c.offsetLeft - c.parentElement.offsetLeft - 60; });
function wireChips(el, onChange) {
  el.querySelectorAll('[data-chips]').forEach(g => g.addEventListener('click', e => {
    const b = e.target.closest('.chip'); if (!b) return;
    g.querySelectorAll('.chip').forEach(c => c.classList.toggle('on', c === b));
    const h = el.querySelector(`input[name="${g.dataset.chips}"]`); if (h) h.value = b.dataset.v;
    onChange && onChange(g.dataset.chips, b.dataset.v);
  }));
}

// ------------------------------------------------------------------ charts (one series each, accent colour; tap a bar for its value)
/** Bars (one series, accent colour) with an optional line on top (e.g. collected). Tap a bar for its values.
 *  opts: { line: [numbers], lineLabel, mark: 'last' | 'max' } */
function barChart(points, label, opts = {}) {
  const W = 320, H = 150, top = 18, bot = 22, n = points.length, line = opts.line || null;
  const max = Math.max(1, ...points.map(p => p.v), ...(line || []));
  const nice = (() => { const p = Math.pow(10, Math.floor(Math.log10(max))); return Math.ceil(max / p * 2) / 2 * p; })();
  const slot = W / Math.max(1, n), bw = Math.max(2, Math.min(30, slot * 0.6)), ch = H - top - bot;
  const step = Math.ceil(n / 7);   // x labels that fit
  const markAt = opts.mark === 'max' ? points.reduce((m, p, i) => p.v > points[m].v ? i : m, 0) : n - 1;
  let g = '';
  for (let i = 0; i <= 2; i++) { const y = top + ch - ch * i / 2; g += `<line class="grid" x1="0" x2="${W}" y1="${y}" y2="${y}"/>` + (i ? `<text class="ax" x="0" y="${y - 4}">${short(nice * i / 2)}</text>` : ''); }
  points.forEach((p, i) => {
    const h = Math.max(p.v > 0 ? 3 : 0, ch * p.v / nice), x = slot * i + (slot - bw) / 2, y = top + ch - h, r = Math.min(4, h, bw / 2);
    g += h ? `<path class="bar" data-i="${i}" d="M${x},${top + ch} V${y + r} q0,-${r} ${r},-${r} h${bw - 2 * r} q${r},0 ${r},${r} V${top + ch} Z"/>` : '';
    if (i % step === 0) g += `<text class="ax" x="${x + bw / 2}" y="${H - 6}" text-anchor="middle">${esc(p.m)}</text>`;
    if (i === markAt && p.v > 0 && !line) g += `<text class="val" x="${Math.min(W - 16, Math.max(16, x + bw / 2))}" y="${y - 5}" text-anchor="middle">${short(p.v)}</text>`;
  });
  if (line) {
    const pts = line.map((v, i) => `${slot * i + slot / 2},${top + ch - ch * v / nice}`).join(' ');
    g += `<polyline class="ln" points="${pts}"/>` + (n <= 14 ? line.map((v, i) => `<circle class="dot" cx="${slot * i + slot / 2}" cy="${top + ch - ch * v / nice}" r="2.6"/>`).join('') : '');
  }
  points.forEach((p, i) => { g += `<rect class="hit" data-i="${i}" x="${slot * i}" y="0" width="${slot}" height="${H}"/>`; });
  const id = 'c' + Math.random().toString(36).slice(2, 8);
  setTimeout(() => {
    const svg = document.getElementById(id); if (!svg) return;
    const cap = svg.previousElementSibling;
    const show = i => {
      cap.innerHTML = `<b>${esc(points[i].m)}</b> · ${esc(label)} ${inr(points[i].v)}` + (line ? ` · ${esc(opts.lineLabel || '')} ${inr(line[i])}` : '');
      svg.querySelectorAll('.bar').forEach(b => b.classList.toggle('dim', +b.dataset.i !== i));
    };
    svg.addEventListener('click', e => { const r = e.target.closest('.hit'); if (!r) return; show(+r.dataset.i); if (opts.tap) opts.tap(+r.dataset.i); });   // app 1.32: Reports open the bar's details
  });
  const legend = line ? `<div class="lg2"><span><i class="sq"></i>${esc(label)}</span><span><i class="ln"></i>${esc(opts.lineLabel || '')}</span></div>` : '';
  return `${legend}<div class="chart-cap">${opts.tap ? 'Tap a bar to see its details' : 'Tap a bar to see its amount'}</div><svg id="${id}" class="chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(label)}">${g}</svg>`;
}
const PIE = ['var(--brand)', '#22c55e', '#f59e0b', '#0ea5e9', '#a855f7', '#ef4444', '#14b8a6', '#64748b'];
/** Ring chart + legend with amounts and shares. rows = [{name, v}] */
function donut(rows, href) {   // href(row) → a link per legend row (app 1.32 Reports)
  rows = rows.filter(r => r.v > 0);
  const tot = rows.reduce((a, r) => a + r.v, 0);
  if (!tot) return '<div class="empty">Nothing in this period</div>';
  const R = 46, C = 2 * Math.PI * R;
  let off = 0, arcs = '';
  rows.forEach((r, i) => {
    const len = C * r.v / tot;
    arcs += `<circle r="${R}" cx="60" cy="60" style="stroke:${PIE[i % PIE.length]}" stroke-dasharray="${Math.max(0, len - (rows.length > 1 ? 1.5 : 0))} ${C}" stroke-dashoffset="${-off}"/>`;
    off += len;
  });
  return `<div class="donut"><svg viewBox="0 0 120 120" role="img" aria-label="Share of total"><g transform="rotate(-90 60 60)">${arcs}</g>
      <text x="60" y="57" text-anchor="middle" class="dt">${short(tot)}</text><text x="60" y="73" text-anchor="middle" class="ds">total</text></svg>
    <div class="dl">${rows.map((r, i) => `<${href ? `a href="${href(r)}"` : 'div'}><i style="background:${PIE[i % PIE.length]}"></i><span class="n">${esc(r.name)}</span><span class="v num">${inr(r.v)}<small>${Math.round(r.v / tot * 100)}%</small></span></${href ? 'a' : 'div'}>`).join('')}</div></div>`;
}
function hbars(rows, href, sub) {
  const max = Math.max(1, ...rows.map(r => r.v));
  return rows.map(r => { const tag = href ? 'a' : 'div';
    return `<${tag} class="hb" ${href ? `href="${href(r)}"` : ''}><span class="n">${esc(r.name)}${sub ? `<small class="muted"> · ${esc(sub(r))}</small>` : ''}</span><span class="v">${inr(r.v)}</span>
    <span class="track"><span class="fill" style="width:${Math.max(2, r.v / max * 100)}%;display:block"></span></span></${tag}>`; }).join('');
}
/** Product picker: rows already in the bill turn green with "✓ In bill · qty"; the last one tapped gets "Last added". */
function markPicked(el, rows, lines, lastId) {
  el.querySelectorAll('[data-i]').forEach(b => {
    const it = rows[+b.dataset.i], q = lines.filter(l => l.item_id === it.id).reduce((t, l) => t + (+l.qty || 0), 0);
    b.classList.toggle('sel', q > 0); b.classList.toggle('last', q > 0 && it.id === lastId);
    let tag = b.querySelector('.inbill');
    if (q > 0) {
      if (!tag) { tag = document.createElement('span'); tag.className = 'inbill'; b.querySelector('.grow').appendChild(tag); }
      tag.innerHTML = ic('check', 'sm') + 'In bill · ' + qty(q) + (it.id === lastId ? ' <em>Last added</em>' : '');
    } else if (tag) tag.remove();
  });
}
const STOCK_STATES = [['ok', 'In stock', 'var(--good)', 'check'], ['low', 'Running low', 'var(--warn)', 'alert'], ['out', 'Out of stock', 'var(--bad)', 'x']];
function stockBlock(c) {
  const tot = Math.max(1, c.ok + c.low + c.out);
  return `<div class="seg" role="img" aria-label="${c.ok} in stock, ${c.low} low, ${c.out} out">${STOCK_STATES.map(([k, , col]) => c[k] ? `<i style="width:${c[k] / tot * 100}%;background:${col}"></i>` : '').join('')}</div>
    <div class="legend3">${STOCK_STATES.map(([k, l, col]) => `<a href="#/stock/${k}"><span class="k"><i style="background:${col}"></i>${l}</span><span class="c num">${c[k]}</span></a>`).join('')}</div>`;
}

// ------------------------------------------------------------------ screens
const routes = {};

/** Signed in: keep the shop on this phone and open it. */
function loginDone(base, r) {
  const entry = { base, token: r.token, shop: r.shop, user: r.user, edition: r.edition, ui: r.ui || null, perms: r.perms, route: r.route || null, themes: r.themes, send_lang: r.send_lang, biz: r.biz, pay_photos: r.pay_photos || 0, att: r.att || null, wa_msg: r.wa_msg || null, ai: r.ai || {},
                  lock: r.lock || null, profile: r.profile || null,   // app 1.32 (V058): app lock set on the website, profile + ID
                  langs: r.langs || null, settings: r.settings || null, gst: r.gst !== false, docs: r.docs, tiles: r.tiles, service: r.service || null, collections: !!r.collections, upi: !!r.upi, accounts: r.accounts || null };   // app 1.39: languages, Settings sections; 1.41: GST billing
  const i = shops.findIndex(s => s.base === base && s.user?.username === r.user.username);
  if (i >= 0) { shops[i] = entry; cur = i; } else { shops.push(entry); cur = shops.length - 1; }
  saveShops(); applyLook();
  go('#/home');
  setTimeout(pushRegister, 1500);   // app 1.28: this shop learns the phone's push address
  if (notify.on && nativeHas('askNotify') && !store.get('notifyAsked', false)) { store.set('notifyAsked', true); setTimeout(() => window.BilloraNative.askNotify(), 1500); }
}
const shopPills = () => shops.some(s => s.token) ? `<div class="shops">${shops.map((s, i) => s.token ? `<button class="shop-pill" data-i="${i}">${logoHtml(s.shop)}${esc(s.shop.name)}</button>` : '').join('')}</div>` : '';
const wirePills = () => app.querySelectorAll('.shop-pill').forEach(b => b.onclick = () => { cur = +b.dataset.i; saveShops(); applyLook(); go('#/home'); });

/**
 * Sign in with email (default): 1. the email → the sign-in directory (REG_BASE find.php) says which shop it belongs to;
 * 2. password + that shop's captcha → the shop checks them. "Shop address" = the older way (website + username).
 */
routes.login = (how) => {
  if (how === 'site' || store.get('loginHow', '') === 'site' && how !== 'email') return loginSite();
  store.set('loginHow', 'email');
  app.innerHTML = `<div class="login">
    <div class="brandmark"><img src="img/logo.png" alt=""><b>${APP_NAME}</b></div>
    <h1>Sign in</h1><p class="lead">Your email and password.</p>
    ${shopPills()}
    <form id="ef" autocomplete="on">
      <label class="field"><span>Email</span><input name="email" type="email" inputmode="email" autocapitalize="off" autocorrect="off" autocomplete="username" required value="${esc(store.get('lastEmail', ''))}"></label>
      <div id="step2" hidden>
        <div class="card found-shop" style="display:flex;gap:10px;align-items:center;padding:10px 12px;margin:0 0 12px"><span class="grow"><div class="small muted">Signing in to</div><b id="shopName"></b></span>
          <button type="button" class="btn light" id="chg" style="width:auto;padding:6px 12px;margin:0">Change</button></div>
        <label class="field"><span>Password</span><input name="password" type="password" autocomplete="current-password"></label>
        ${capHtml()}
      </div>
      <button class="btn" type="submit">Next</button>
    </form>
    <button class="btn light" style="margin-top:8px" id="forgot" hidden>Forgot password?</button>
    <button class="btn light" id="bysite" style="margin-top:8px">${ic('shop')}Sign in with shop address and username</button>
    ${regLinkHtml()}
    ${creditHtml()}<p class="small muted" style="text-align:center;margin:0">Version ${APP_VERSION}</p></div>`;
  wirePills();
  const f = $('#ef'), step2 = $('#step2'), btn = $('button[type=submit]', f);
  const cap = capWire(f);
  let base = '';
  const reset = () => { base = ''; step2.hidden = true; $('#forgot').hidden = true; f.password.required = false; btn.textContent = 'Next'; cap.load(''); };
  f.email.oninput = () => { if (base) reset(); };
  $('#chg').onclick = () => { reset(); f.email.focus(); };
  $('#forgot').onclick = () => forgotPassword(base, $('#shopName').textContent, f.email.value.trim().toLowerCase());
  $('#bysite').onclick = () => { store.set('loginHow', 'site'); loginSite(); };
  f.onsubmit = async e => {
    e.preventDefault();
    $('.err', f)?.remove();
    const email = f.email.value.trim().toLowerCase();
    const err = m => f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(m)}</div>`);
    if (!base) {   // step 1: which shop?
      busy(btn, true, 'Finding your shop…');
      let d;
      loadBar(1);
      try {
        const res = await fetch(REG_BASE + 'find.php?a=find&email=' + encodeURIComponent(email), { headers: { Accept: 'application/json' }, cache: 'no-store' });
        d = await res.json();
      } catch (x) { d = { ok: false, error: 'No connection. Check the internet and try again.' }; }
      finally { loadBar(-1); }
      busy(btn, false);
      if (!d.ok || !d.shops || !d.shops.length) return err(d.error || 'No shop signs in with this email.');
      base = d.shops[0].base;
      $('#shopName').textContent = d.shops[0].name;
      step2.hidden = false; $('#forgot').hidden = false; f.password.required = true; btn.textContent = 'Sign in';
      store.set('lastEmail', email);
      await cap.load(base);
      f.password.focus();
      return;
    }
    if (base !== cap.base()) await cap.load(base);
    busy(btn, true, 'Signing in…');
    try {
      const r = await call(base, 'login', { username: email, password: f.password.value, device: navigator.userAgent.slice(0, 100), ...cap.fields() });
      loginDone(base, r);
    } catch (x) {
      err(x.message);
      busy(btn, false);
      cap.load();   // each picture is good for one try
    }
  };
  if (f.email.value) f.email.focus();
};

function loginSite() {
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
      ${capHtml()}
      <button class="btn" type="submit">Sign in</button>
    </form>
    <button class="btn light" style="margin-top:8px" id="forgot">Forgot password?</button>
    <button class="btn light" id="byemail" style="margin-top:8px">${ic('mail')}Sign in with email</button>
    ${regLinkHtml()}
    <p class="small muted" style="text-align:center;margin:8px 0 14px">Registered with us? Your shop website is <b>${esc(REG_BASE.replace(/^https:\/\//, '').replace(/\/$/, ''))}/yourcode</b></p>
    ${creditHtml()}<p class="small muted" style="text-align:center;margin:0">Version ${APP_VERSION}</p></div>`;
  wirePills();
  $('#byemail').onclick = () => { store.set('loginHow', 'email'); routes.login('email'); };
  const f = $('#lf');
  const cap = capWire(f);
  let ct = 0;
  const siteBase = () => { const v = f.site.value.trim(); return /\.[a-z]{2,}/i.test(v) ? normaliseBase(v) : ''; };
  f.site.oninput = () => { clearTimeout(ct); ct = setTimeout(() => { if (siteBase() !== cap.base()) cap.load(siteBase()); }, 700); };
  cap.load(siteBase());
  $('#forgot').onclick = () => {
    if (!siteBase()) { toast('Type your shop website first'); return f.site.focus(); }
    forgotPassword(siteBase(), f.site.value.trim(), f.username.value.trim());
  };
  if (last) f.password.focus();
  f.onsubmit = async e => {
    e.preventDefault();
    $('.err', f)?.remove();
    const base = normaliseBase(f.site.value);
    if (base !== cap.base()) { await cap.load(base); if (f.captcha.required) { f.insertAdjacentHTML('afterbegin', `<div class="err">Type the letters in the picture.</div>`); f.captcha.focus(); return; } }
    const btn = $('button[type=submit]', f); busy(btn, true, 'Signing in…');
    try {
      const r = await call(base, 'login', { username: f.username.value.trim(), password: f.password.value, device: navigator.userAgent.slice(0, 100), ...cap.fields() });
      loginDone(base, r);
    } catch (err) {
      f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`);
      busy(btn, false);
      cap.load();   // each picture is good for one try
    }
  };
};

/** Forgot password (app 1.53): 1. username or email + picture → an OTP by email, 2. the OTP + a new password. The shop's own server does both. */
function forgotPassword(base, shopName, login) {
  const step1 = () => {
    app.innerHTML = `<div class="login">
      <div class="brandmark"><img src="img/logo.png" alt=""><b>${APP_NAME}</b></div>
      <h1>Forgot password</h1><p class="lead">We send an OTP to the email of your login. Then you choose a new password.</p>
      <form id="ff">
        <div class="card" style="padding:10px 12px;margin:0 0 12px"><div class="small muted">Shop</div><b id="fshop"></b></div>
        <label class="field"><span>Username or email</span><input name="username" autocapitalize="off" autocorrect="off" autocomplete="username" required></label>
        ${capHtml()}
        <button class="btn" type="submit">Send OTP</button>
      </form>
      <button class="btn light" style="margin-top:8px" id="back">Back to sign in</button></div>`;
    $('#fshop').textContent = shopName;
    $('#back').onclick = () => routes.login();
    const f = $('#ff'), cap = capWire(f);
    f.username.value = login;
    cap.load(base);
    f.onsubmit = async e => {
      e.preventDefault(); $('.err', f)?.remove();
      login = f.username.value.trim();
      const btn = $('button[type=submit]', f); busy(btn, true, 'Sending…');
      try { const r = await call(base, 'forgot', { username: login, ...cap.fields() }); step2(r.minutes); }
      catch (x) { f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(x.message)}</div>`); busy(btn, false); cap.load(); }
    };
  };
  const step2 = minutes => {
    app.innerHTML = `<div class="login">
      <div class="brandmark"><img src="img/logo.png" alt=""><b>${APP_NAME}</b></div>
      <h1>Enter the OTP</h1><p class="lead">If this login has an email address, a 6-digit OTP is on its way to it. It works for ${minutes} minutes.</p>
      <form id="ff">
        <div class="card" style="padding:10px 12px;margin:0 0 12px"><div class="small muted">Username or email</div><b id="flogin" style="overflow-wrap:anywhere"></b></div>
        <label class="field"><span>OTP</span><input name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required></label>
        <label class="field"><span>New password</span><input name="password" type="password" minlength="6" autocomplete="new-password" required></label>
        <button class="btn" type="submit">Change password</button>
      </form>
      <button class="btn light" style="margin-top:8px" id="again">Send a new OTP</button>
      <button class="btn light" style="margin-top:8px" id="back">Back to sign in</button>
      <p class="small muted" style="text-align:center">No email? Look in Spam, or ask your shop admin for a new password.</p></div>`;
    $('#flogin').textContent = login;
    $('#back').onclick = () => routes.login();
    $('#again').onclick = step1;
    const f = $('#ff'); f.otp.focus();
    f.onsubmit = async e => {
      e.preventDefault(); $('.err', f)?.remove();
      const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
      try { await call(base, 'forgot_reset', { username: login, otp: f.otp.value, password: f.password.value }); routes.login(); toast('Password changed. Sign in with the new one.'); }
      catch (x) { f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(x.message)}</div>`); busy(btn, false); }
    };
  };
  step1();
}

/** Register a new business (REG_BASE register.php?api=…): form → emailed code → the company is made → signed in. */
routes.register = async () => {
  const R = async (a, body) => {
    let res, data;
    loadBar(1);
    try {
      try { res = await fetch(REG_BASE + 'register.php?api=' + a, { method: body ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: body ? JSON.stringify(body) : undefined }); }
      catch (e) { throw new Error('No connection. Check the internet and try again.'); }
      try { data = await res.json(); } catch (e) { throw new Error('The server did not answer properly (' + res.status + ').'); }
    } finally { loadBar(-1); }
    if (!data.ok) { const er = new Error(data.error || 'Something went wrong.'); er.errors = data.errors || {}; throw er; }
    return data;
  };
  app.innerHTML = `<div class="login"><div class="brandmark"><img src="img/logo.png" alt=""><b>${APP_NAME}</b></div><div id="rg"><div class="spin"></div></div></div>`;
  const box = $('#rg');
  let info;
  try { info = await R('states'); } catch (e) { box.innerHTML = `<div class="err">${esc(e.message)}</div><button class="btn light" onclick="routes.register()">Try again</button><a class="btn light" href="#/login" style="margin-top:8px">Back to sign in</a>`; return; }
  const F = { state_code: '33' };
  const form = () => {
    store.set('regPending', null);
    box.innerHTML = `<h1>Register your business</h1><p class="lead">Billing, GST bills, stock and dues — free for ${info.trial_days} days.</p>
      <form id="rf" autocomplete="on">
        <label class="field"><span>Company / shop name</span><input name="company_name" required value="${esc(F.company_name || '')}"></label>
        <label class="field"><span>Company code — your shop website</span><div class="codebox"><em>${esc(info.host)}/</em><input name="code" autocapitalize="off" autocorrect="off" value="${esc(F.code || '')}" placeholder="yourshop"></div>
          <small class="muted" id="chint">3–20 small letters or numbers</small></label>
        <label class="field"><span>Your name</span><input name="owner_name" autocomplete="name" required value="${esc(F.owner_name || '')}"></label>
        <label class="field"><span>Mobile</span><input name="phone" inputmode="tel" autocomplete="tel" required value="${esc(F.phone || '')}"></label>
        <label class="field"><span>Email — the code is sent here</span><input name="email" type="email" autocomplete="email" autocapitalize="off" required value="${esc(F.email || '')}"></label>
        <label class="field"><span>State</span><select name="state_code">${Object.entries(info.states).map(([c, n]) => `<option value="${c}" ${c === F.state_code ? 'selected' : ''}>${esc(n)}</option>`).join('')}</select></label>
        <label class="field"><span>GSTIN (optional)</span><input name="gstin" maxlength="15" autocapitalize="characters" value="${esc(F.gstin || '')}"></label>
        <label class="field"><span>Username (to sign in)</span><input name="username" autocapitalize="off" autocorrect="off" autocomplete="username" required value="${esc(F.username || '')}"></label>
        <label class="field"><span>Password</span><input name="password" type="password" minlength="6" autocomplete="new-password" required></label>
        ${capHtml()}
        <label class="field agree"><input type="checkbox" name="agree" ${F.agree ? 'checked' : ''}><span>I have read and agree to the <a href="#" id="terms">Terms &amp; Conditions</a></span></label>
        <button class="btn" type="submit">${ic('check')}Email me the code</button>
      </form><a class="btn light" href="#/login" style="margin-top:10px">Back to sign in</a>`;
    const f = $('#rf');
    $('#terms').onclick = e => { e.preventDefault(); window.open(REG_BASE + 'terms', '_system'); };   // app 1.28: the terms open in the phone's browser
    const cap = capWire(f);
    cap.load(REG_BASE);
    wireChips(f, (k, v) => { F[k] = v; });
    let typed = !!F.code, t = 0;
    const hint = $('#chint');
    const check = async () => {
      try {
        const r = await fetch(REG_BASE + 'register.php?api=check&code=' + encodeURIComponent(f.code.value) + '&name=' + encodeURIComponent(f.company_name.value) + '&email=' + encodeURIComponent(f.email.value.trim())).then(x => x.json());
        if (!typed && r.suggest) f.code.value = r.suggest;
        const p = typed ? r.problem : null;
        hint.textContent = p || 'Your shop website: ' + info.host + '/' + f.code.value; hint.className = 'small ' + (p ? 'due' : 'adv');
      } catch (e) { /* the check is only a help */ }
    };
    f.company_name.oninput = () => { if (!typed) { clearTimeout(t); t = setTimeout(check, 450); } };
    f.code.oninput = () => { f.code.value = f.code.value.toLowerCase().replace(/[^a-z0-9]/g, ''); typed = f.code.value !== ''; clearTimeout(t); t = setTimeout(check, 450); };
    f.onsubmit = async e => {
      e.preventDefault();
      f.querySelectorAll('.err').forEach(x => x.remove());
      for (const el of f.elements) if (el.name && el.name !== 'password' && el.name !== 'captcha' && el.name !== 'agree') F[el.name] = el.value.trim();
      F.agree = f.agree.checked ? 1 : 0;
      if (!F.agree) { f.agree.closest('.field').insertAdjacentHTML('beforeend', '<div class="err" style="margin:6px 0 0">Please tick that you agree to the Terms &amp; Conditions.</div>'); f.agree.closest('.field').scrollIntoView({ block: 'center', behavior: 'smooth' }); return; }
      const btn = $('button[type=submit]', f); busy(btn, true, 'Sending the code…');
      try {
        const r = await R('start', { ...F, password: f.password.value, ...cap.fields() });
        F.password = f.password.value;
        store.set('regPending', { token: r.token, email: r.email, username: F.username, until: Date.now() + 29 * 60000 });
        codeStep(r);
      } catch (err) {
        const errs = Object.entries(err.errors || {});
        if (errs.length) errs.forEach(([k, m]) => { const el = f.elements[k]; (el ? el.closest('.field') : f).insertAdjacentHTML(el ? 'beforeend' : 'afterbegin', `<div class="err" style="margin:6px 0 0">${esc(m)}</div>`); });
        else f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`);
        (f.querySelector('.err')?.closest('.field') || f).scrollIntoView({ block: 'center', behavior: 'smooth' });
        busy(btn, false);
        cap.load();   // each picture is good for one try
      }
    };
  };
  const codeStep = st => {
    box.innerHTML = `<h1>Check your email</h1><p class="lead">We sent a 6-digit code to <b>${esc(st.email)}</b>. Look in Spam too.</p>
      <form id="cf"><label class="field"><span>Code</span><input name="otp" class="otpin" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required></label>
        ${F.password ? '' : `<label class="field"><span>Your password (the one you chose for ${esc(st.username || 'your login')})</span><input name="password" type="password" minlength="6" autocomplete="current-password" required></label>`}
        <button class="btn" type="submit">${ic('check')}Verify and create my company</button></form>
      <button class="btn light" id="resend" style="margin-top:10px">Send a new code</button>
      <button class="btn light" id="edit" style="margin-top:8px">Change details</button>`;
    const f = $('#cf'); f.otp.focus();
    $('#edit').onclick = form;
    $('#resend').onclick = async () => { const b = $('#resend'); busy(b, true, 'Sending…'); try { await R('resend', { token: st.token }); const p = regPending(); if (p) store.set('regPending', { ...p, until: Date.now() + 29 * 60000 }); toast('A new code is on its way'); } catch (e) { toast(e.message); } busy(b, false); };
    f.onsubmit = async e => {
      e.preventDefault();
      $('.err', f)?.remove();
      const btn = $('button', f); busy(btn, true, 'Setting up your company…');
      try {
        if (!F.password) F.password = f.password.value;
        const r = await R('verify', { token: st.token, otp: f.otp.value });
        store.set('regPending', null);
        // the company is ready: sign in to it at once
        const base = normaliseBase(r.app_site);
        const lg = await call(base, 'login', { username: r.username, password: F.password, device: navigator.userAgent.slice(0, 100), captcha_token: r.captcha_token, captcha: r.captcha });
        shops.push({ base, token: lg.token, shop: lg.shop, user: lg.user, edition: lg.edition, perms: lg.perms, themes: lg.themes, send_lang: lg.send_lang, biz: lg.biz, pay_photos: lg.pay_photos || 0, att: lg.att || null, wa_msg: lg.wa_msg || null, langs: lg.langs || null, settings: lg.settings || null });
        cur = shops.length - 1; saveShops(); applyLook();
        setTimeout(pushRegister, 1500);
        toast(r.name + ' is ready · free trial started');
        go('#/home');
      } catch (err) {
        if (!regPending()) {   // made, but the sign-in failed (e.g. a mistyped password): sign in by hand
          toast('Your company is ready — please sign in. (' + err.message + ')'); location.hash = '#/login'; return;
        }
        if (/expired|already finished|register again/i.test(err.message)) store.set('regPending', null);
        f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`);
        busy(btn, false);
      }
    };
  };
  // back from the email app (the app may have been closed meanwhile): straight to the code screen
  const p = regPending();
  if (p) {
    try { const w = await R('pending', { token: p.token }); return codeStep({ token: p.token, email: w.email, username: w.username || p.username }); }
    catch (e) { if (!/connection|properly/i.test(e.message)) store.set('regPending', null); else return codeStep(p); }
  }
  form();
};

// Dashboard: period filter (default this month) and charts the user can show / hide (saved on this phone).
const DASH_CHARTS = [
  ['sales', 'Sales trend'], ['collected', 'Sales vs collected'], ['months', 'Sales · last 6 months'], ['modes', 'Payment modes'],
  ['types', 'GST / cash bills'], ['items', 'Top products'], ['customers', 'Top customers'], ['dues', 'Pending dues'],
  ['purchases', 'Purchases'], ['suppliers', 'Top suppliers'], ['expenses', 'Expenses'], ['stock', 'Stock'],
];
const DASH_PERIODS = [['today', 'Today'], ['yday', 'Yesterday'], ['7', 'Last 7 days'], ['week', 'This week'], ['month', 'This month'], ['last', 'Last month'], ['quarter', 'This quarter'], ['fy', 'This financial year'], ['lfy', 'Last financial year'], ['custom', 'Choose dates']];
/** The same periods on Expenses and the ledgers, with All. */
const LIST_PERIODS = [...DASH_PERIODS.filter(p => p[0] !== 'custom' && p[0] !== 'week'), ['all', 'All']];
let dashPeriod = { p: 'month', from: '', to: '' };   // this run of the app only: opens on "This month" every time
function dashRange() {
  const t = ymd(new Date());
  if (dashPeriod.p === 'custom' && dashPeriod.from) return [dashPeriod.from, dashPeriod.to || t];
  const [f, to] = periodRange(dashPeriod.p === 'custom' ? 'month' : dashPeriod.p);
  return [f, to || t];
}
const dashHidden = () => store.get('dashHide', []);

// Home, Collect, the Bill button and the report behind each tile: ui.js (app 1.56)

// ------------------------------------------------------------------ Today: reminders due, money to collect, suppliers to pay (API brief)
const KIND_ICON = { cheque: 'bill', payment: 'cash', task: 'check' };
// ---- app 1.32: Reports — the charts that were on Home, every bar / row / slice opens what is behind it
const repOk = () => can('dashboard.view') && (S().perms && 'mobile.reports' in S().perms ? can('mobile.reports') : true);   // older shop websites: no switch yet
const dashRerun = () => { const h = location.hash || ''; return h.startsWith('#/reports') ? routes.reports() : h.startsWith('#/tile/') ? routes.tile(h.split('/')[2]) : routes.home(); };
const repKeyRange = k => /^\d{4}-\d{2}-\d{2}$/.test(k) ? [k, k] : /^\d{4}-\d{2}$/.test(k) ? [k + '-01', ymd(new Date(+k.slice(0, 4), +k.slice(5, 7), 0))] : dashRange();
routes.reports = async () => {
  const [from, to] = dashRange();
  const plabel = periodLabel(from, to);
  const main = frame('home', { back: true, title: 'Reports', sub: plabel });
  if (!repOk()) return showError(main, new Error('Reports in the app are switched off for your login. Ask the admin.'));
  let d;
  try { d = await api('dashboard', { from, to }); } catch (e) { return showError(main, e, routes.reports); }
  const R = d.range || {}, rs = R.sales, keys = R.keys || [];
  const pts = arr => (R.labels || []).map((m, i) => ({ m, v: arr[i] || 0 }));
  const by = R.by === 'month' ? 'by month' : 'by day';
  const enc = encodeURIComponent;
  let h = periodChips(from, to);
  const card = (title, body, more = '') => `<div class="card"><h2>${title}${more}</h2>${body}</div>`;
  const taps = [];   // charts whose bars open the bills of that day / month
  const bar = (p, label, o, kind) => { const k = taps.length; taps.push(kind); return barChart(p, label, Object.assign({}, o, { tap: keys.length ? i => go(`#/rep/${kind}/${keys[i]}`) : null })).replace('<svg ', `<svg data-tap="${k}" `); };
  if (rs) {
    h += `<div class="tiles"><div class="tile hero"><div class="l">Sales · ${esc(plabel)}</div><div class="v">${inr(rs.total)}</div><div class="s">${rs.bills} bill${rs.bills === 1 ? '' : 's'}${rs.bills ? ' · avg ' + inr(rs.avg) : ''}</div></div></div>`;
    h += card(`Sales <span class="small muted">· ${by}</span>`, bar(pts(rs.trend), 'Sales', { mark: 'max' }, 'bills'));
    h += card(`Sales vs collected <span class="small muted">· ${by}</span>`, bar(pts(rs.trend), 'Sales', { line: rs.collected_trend, lineLabel: 'Collected' }, 'bills'));
    h += card('Top products', rs.items.length ? hbars(rs.items, r => r.id ? '#/rep/item/' + r.id : '#/rep/item/0/' + enc(r.name), r => qty(r.q) + ' sold') : '<div class="empty">No sales in this period</div>');
    if (rs.customers) h += card('Top customers', rs.customers.length ? hbars(rs.customers, r => '#/rep/customer/' + r.id) : '<div class="empty">No customer bills in this period</div>');
    h += card('Payment modes', donut(rs.modes, r => '#/rep/mode/' + enc(r.name)));
    h += card('GST / cash bills', donut(rs.types, r => '#/rep/type/' + (/gst/i.test(r.name) ? 'gst' : 'cash')));
  } else if (d.sales) h += card('Sales · last 6 months', barChart(d.sales.chart, 'Sales'));
  if (d.pending) h += card('Pending dues', d.pending.top.length ? hbars(d.pending.top, r => '#/customer/' + r.id) : '<div class="empty">No pending dues 🎉</div>', ' <a class="more" href="#/customers/due">All</a>');
  if (R.purchases) {
    h += card(`Purchases <span class="small muted">· ${by}</span>`, bar(pts(R.purchases.trend), 'Purchases', { mark: 'max' }, 'pbills'));
    h += card('Top suppliers', R.purchases.suppliers.length ? hbars(R.purchases.suppliers, r => '#/rep/supplier/' + r.id) : '<div class="empty">No purchases in this period</div>');
  }
  if (R.expenses) h += card('Expenses by category', donut(R.expenses.cats, r => '#/rep/exp/' + enc(r.name)));
  if (d.stock) h += card(`Stock · ${d.stock.total} products`, stockBlock(d.stock), ' <a class="more" href="#/stock">Open</a>');
  main.innerHTML = h;
  periodWire(main);
};
routes.rep = async (kind, arg, arg2) => {
  const T = { item: 'Product', customer: 'Customer', supplier: 'Supplier', bills: 'Bills', pbills: 'Purchase bills', mode: 'Payments', type: 'Bills', exp: 'Expenses' };
  const main = frame('home', { back: true, title: T[kind] || 'Report' });
  const day = kind === 'bills' || kind === 'pbills';
  const [from, to] = day ? repKeyRange(arg) : dashRange();
  const per = from === to ? dlong(from) : `${dmy(from)} – ${dmy(to)}`;
  const q = { from, to };
  if (kind === 'item') Object.assign(q, { kind: 'item', id: +arg || 0, name: arg2 ? decodeURIComponent(arg2) : '' });
  else if (kind === 'customer' || kind === 'supplier') Object.assign(q, { kind, id: +arg });
  else if (kind === 'bills') q.kind = 'bills';
  else if (kind === 'pbills') q.kind = 'purchases';
  else if (kind === 'mode') Object.assign(q, { kind: 'bills', mode: decodeURIComponent(arg || '') });
  else if (kind === 'type') Object.assign(q, { kind: 'bills', type: arg });
  else if (kind === 'exp') Object.assign(q, { kind: 'expenses', cat: decodeURIComponent(arg || '') });
  let r;
  try { r = await api('report', q); } catch (e) { return showError(main, e, () => routes.rep(kind, arg, arg2)); }
  const tile = (l, v, s2 = '', cls = '') => `<div class="tile ${cls}"><div class="l">${l}</div><div class="v">${v}</div>${s2 ? `<div class="s">${s2}</div>` : ''}</div>`;
  const listCard = (title, rows) => `<div class="card"><h2>${title}</h2>${rows.length ? `<div class="list flat">${rows.join('')}</div>` : '<div class="empty">Nothing in this period</div>'}</div>`;
  let h = `<p class="muted small" style="margin:4px 2px 10px">${esc(per)}</p>`;
  if (kind === 'item') {
    h = `<div class="card"><div class="b" style="font-size:18px">${esc(r.name)}</div><div class="small muted">${r.code ? esc(r.code) + ' · ' : ''}${esc(per)}</div></div>`
      + `<div class="tiles">${tile('Sold', qty(r.qty) + (r.unit ? ' <small>' + esc(r.unit) + '</small>' : ''), r.bills + ' bill' + (r.bills === 1 ? '' : 's'), 'hero')}${tile('Amount', inr(r.amount), 'avg ' + inr(r.avg) + ' each')}${r.stock !== null ? tile('Stock now', qty(r.stock), r.unit || '') : ''}</div>`
      + listCard(`${ic('users')}Who buys it`, r.buyers.map(b => `<a class="row" href="#/rep/customer/${b.id}"><span class="grow"><div class="t">${esc(b.name)}</div>
          <div class="d">${b.bills} bill${b.bills === 1 ? '' : 's'} · ${qty(b.q)} · <span>last</span> ${dago(b.last)}${b.bills >= 3 ? ' · <b style="color:var(--adv)">regular</b>' : ''}</div></span><b class="num">${inr(b.v)}</b></a>`))
      + listCard(`${ic('truck')}Bought from`, r.suppliers.map(x => `<a class="row" href="#/rep/supplier/${x.id}"><span class="grow"><div class="t">${esc(x.name)}</div>
          <div class="d">${qty(x.q)} bought · <span>last on</span> ${dago(x.last)}</div></span><span style="text-align:right"><b class="num">${inr(x.rate)}</b><div class="small muted">last rate</div></span></a>`));
  } else if (kind === 'customer' || kind === 'supplier') {
    const cu = kind === 'customer';
    h = `<div class="card"><div class="b" style="font-size:18px">${esc(r.name)}</div><div class="small muted">${esc(per)}</div></div>`
      + `<div class="tiles">${tile(cu ? 'Bought from us' : 'We bought', inr(r.amount), r.bills + (cu ? ' bill' : ' purchase') + (r.bills === 1 ? '' : 's'), 'hero')}${r.last ? tile('Last', dmy(r.last), agoT(r.last)) : ''}</div>`
      + listCard(`${ic('box')}${cu ? 'Buys most' : 'Products from them'}`, r.items.map(x => `<a class="row" href="${x.id ? '#/rep/item/' + x.id : '#/rep/item/0/' + encodeURIComponent(x.name)}"><span class="grow"><div class="t">${esc(x.name)}</div>
          <div class="d">${qty(x.q)}${cu ? ' · ' + x.bills + ' bill' + (x.bills === 1 ? '' : 's') : ' · last rate ' + inr(x.rate)}</div></span><b class="num">${inr(x.v)}</b></a>`))
      + `<a class="btn light" href="#/${kind}/${r.id}">${ic(cu ? 'users' : 'truck')}Open ${cu ? 'customer' : 'supplier'}</a>`;
  } else if (kind === 'pbills') {
    h += `<div class="tiles">${tile('Purchases', inr(r.total), r.rows.length + ' bill' + (r.rows.length === 1 ? '' : 's'), 'hero')}</div>`
      + listCard(`${ic('truck')}Purchase bills`, r.rows.map(x => `<a class="row" href="#/purchase/${x.id}"><span class="grow"><div class="t">${esc(x.supplier)}</div><div class="d">${esc(x.no || 'No bill no.')} · ${dago(x.date)}</div></span><b class="num">${inr(x.total)}</b></a>`));
  } else if (kind === 'exp') {
    h += `<div class="tiles">${tile(esc(q.cat || 'Expenses'), inr(r.total), r.rows.length + ' entr' + (r.rows.length === 1 ? 'y' : 'ies'), 'hero')}</div>`
      + listCard(`${ic('expense')}Expenses`, r.rows.map(x => `<div class="row"><span class="grow"><div class="t">${esc(x.note || x.cat)}</div><div class="d">${esc(x.cat)} · ${dmy(x.date)}</div></span><b class="num">${inr(x.amount)}</b></div>`));
  } else {
    const what = kind === 'mode' ? 'Paid by ' + esc(q.mode) : kind === 'type' ? (q.type === 'gst' ? 'GST bills' : 'Cash bills') : 'Sales';
    h += `<div class="tiles">${tile(what, inr(r.total), r.rows.length + ' bill' + (r.rows.length === 1 ? '' : 's'), 'hero')}</div>`
      + listCard(`${ic('bill')}Bills`, r.rows.map(x => `<a class="row" href="#/billview/${x.id}"><span class="grow"><div class="t">${esc(x.customer || 'Walk-in')}</div>
          <div class="d">${esc(x.no)} · ${dago(x.date)}${x.status !== 'paid' && x.total - x.paid > 0.5 ? ' · <span class="due">due ' + inr(x.total - x.paid) + '</span>' : ''}</div></span><b class="num">${inr(x.total)}</b></a>`));
  }
  main.innerHTML = h;
};
routes.reminders = async (arg) => {
  const add = can('reminders.send');
  const main = frame('home', { back: true, title: 'Reminders', sub: 'Cheques, payments, to-dos', action: add ? `<button class="icon-btn" id="tadd" aria-label="New reminder">${ic('plus')}</button>` : '' });
  if (add) $('#tadd').onclick = () => taskForm(null);
  if (add && arg === 'new') { history.replaceState(null, '', '#/reminders'); taskForm(null); }   // app 1.31: + Reminder on Home
  let b, t;
  try { [b, t] = await Promise.all([api('brief'), can('reminders.view') ? api('tasks').catch(e => ({ error: e.message })) : null]); }
  catch (e) { return showError(main, e, routes.reminders); }
  const rows = t && t.rows ? t.rows : [], again = () => routes.reminders();
  if (t && t.rows) syncAlarms(rows);
  const sorts = [['', 'Earliest first'], ['new', 'Newest added'], ['amount', 'Highest amount'], ['az', 'A – Z']];
  const G = [['', 'All', rows], ['late', 'Overdue', rows.filter(r => r.days < 0)], ['today', 'Today', rows.filter(r => r.days === 0)], ['week', 'Next 7 days', rows.filter(r => r.days > 0 && r.days <= 7)], ['later', 'Later', rows.filter(r => r.days > 7)]];
  const items = r => `<div class="rrow ${r.days < 0 ? 'late' : ''}"><button type="button" class="rr-m" data-t="${r.id}"><span class="mi sm ${r.days < 0 ? 'red' : r.kind === 'task' ? 'violet' : 'orange'}">${ic(KIND_ICON[r.kind] || 'bell')}</span><span class="grow"><b>${esc(r.text)}</b>
      <small class="${r.days < 0 ? 'due' : ''}">${dmy(r.date)}${r.time ? ' ' + esc(r.time) : ''} · <span>${lateT(r)}</span>${r.repeat !== 'none' ? ' · every ' + r.repeat : ''}${r.note ? ' · ' + esc(r.note) : ''}${r.files ? ` · ${ic('image', 'sm')} ${r.files}` : ''}</small></span></button>
      ${taskBar(r)}</div>`;
  const typeOf = r => r.type || ({ cheque: 'cheque', payment: 'pay' }[r.kind] || 'todo');   // the type filter, beside the dates
  const TY = [['collect', 'To collect'], ['pay', 'To pay'], ['cheque', 'Cheques'], ['todo', 'To-dos']].map(x => [...x, rows.filter(r => typeOf(r) === x[0]).length]).filter(x => x[2]);
  let f = '', ty = '', q = '', show = 30;
  let h = '';
  if (t && t.error) h += `<div class="err">${esc(t.error)}</div>`;
  if (t && t.rows) h += `<div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Search reminders"></div>${sortBtn('reminders', sorts)}</div>
      <div class="chips" id="rf">${G.filter(g => !g[0] || g[2].length).map(g => `<button class="chip ${g[0] === f ? 'on' : ''}" data-f="${g[0]}">${g[1]} · ${g[2].length}</button>`).join('')}</div>
      ${TY.length > 1 ? `<div class="chips" id="rty">${[['', 'All types', 0], ...TY].map(x => `<button class="chip ${x[0] === ty ? 'on' : ''}" data-ty="${x[0]}">${x[1]}${x[2] ? ' · ' + x[2] : ''}</button>`).join('')}</div>` : ''}<div id="rl"></div>`;
  if (b.collect) h += `<div class="card"><h2>${ic('users')}To collect · ${inr(b.collect.total)} <a class="more" href="${canCollect() ? '#/collect/new' : '#/customers/due'}">All ${b.collect.count}</a></h2>
    ${b.collect.top.length ? `<div class="list flat">${b.collect.top.map(c => `<a class="row" href="#/customer/${c.id}"><span class="grow"><div class="t">${esc(c.name)}</div></span><span class="due b">${inr(c.amount)}</span></a>${dueBtns(c, 'c')}`).join('')}</div>` : '<div class="small muted">No pending dues 🎉</div>'}</div>`;
  if (b.pay) h += `<div class="card"><h2>${ic('truck')}To pay · ${inr(b.pay.total)}</h2><div class="small muted" style="margin:-4px 0 6px">Suppliers with purchases older than ${b.pay.days} days not yet paid</div>
    ${b.pay.top.length ? `<div class="list flat">${b.pay.top.map(x => `<a class="row" href="#/supplier/${x.id}"><span class="grow"><div class="t">${esc(x.name)}</div>${x.oldest ? `<div class="d"><span>since</span> ${dago(x.oldest)}</div>` : ''}${x.balance - x.amount > 0.5 ? `<div class="d">Total due ${inr2(x.balance)}</div>` : ''}</span><span class="due b">${inr(x.amount)}</span></a>${dueBtns(x, 's')}`).join('')}</div>` : '<div class="small muted">Nothing overdue 🎉</div>'}</div>`;
  if (b.service) h += `<div class="card"><div class="row" style="padding:0">${ic('gear')}<span class="grow"><div class="t">${b.service} service reminder${b.service === 1 ? '' : 's'} due</div><div class="d">Send them from the website</div></span></div></div>`;
  main.innerHTML = h || '<div class="card empty">Nothing here for your login.</div>';
  dueWire(main, again);
  if (!$('#rl')) return;
  const draw = () => {
    const so = sortGet('reminders', sorts), L = G.find(g => g[0] === f)[2].filter(r => (!ty || typeOf(r) === ty) && (!q || (r.text + ' ' + (r.note || '')).toLowerCase().includes(q)));
    if (so === 'new') L.sort((a, c) => c.id - a.id); else if (so === 'amount') L.sort((a, c) => (c.amount || 0) - (a.amount || 0)); else if (so === 'az') L.sort((a, c) => a.text.localeCompare(c.text)); else L.sort((a, c) => a.days - c.days || a.id - c.id);
    const el = $('#rl');
    el.innerHTML = L.length ? L.slice(0, show).map(items).join('') + (L.length > show ? `<button class="btn light" id="rmore">Show more · ${L.length - show} left</button>` : '') : `<div class="card empty">${q || ty ? 'Nothing found' : 'Nothing due 🎉'}</div>`;
    const by = id => rows.find(x => x.id === +id);
    if ($('#rmore')) $('#rmore').onclick = () => { show += 50; draw(); };
    el.querySelectorAll('[data-t]').forEach(x => x.onclick = () => taskSheet(by(x.dataset.t), again));
    taskBarWire(el, id => by(id), again);
  };
  main.querySelectorAll('[data-f]').forEach(c => c.onclick = () => { f = c.dataset.f; show = 30; main.querySelectorAll('[data-f]').forEach(x => x.classList.toggle('on', x === c)); draw(); });
  main.querySelectorAll('[data-ty]').forEach(c => c.onclick = () => { ty = c.dataset.ty; show = 30; main.querySelectorAll('[data-ty]').forEach(x => x.classList.toggle('on', x === c)); draw(); });
  $('#q').oninput = debounce(e => { q = e.target.value.trim().toLowerCase(); draw(); }, 200);
  sortWire(main, 'reminders', sorts, draw);
  draw();
};

// ---------- expenses (the website's Expense Tracker): this month / last month / this year, by category, add, delete
routes.expenses = async (arg) => {
  const main = frame('home', { back: true, title: 'Expenses', sub: 'Shop spending', action: can('expenses.add') ? `<button class="icon-btn" id="eadd" aria-label="Add expense">${ic('plus')}</button>` : '' });
  let period = 'month';
  const SORTS = [['', 'Recent first'], ['new', 'Newest added'], ['amount', 'Highest amount'], ['az', 'Category A – Z'], ['old', 'Oldest first']];
  main.innerHTML = `<div class="chips" style="margin-top:8px">${chipGroup('period', LIST_PERIODS, period)}</div><div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Category, paid to or note" data-nofocus="1"></div>${sortBtn('expenses', SORTS)}</div><div id="ex"><div class="spin"></div></div>`;
  wireChips(main, (k, v) => { period = v; load(); }); chipsShow(main);
  let last = null, find = '';
  sortWire(main, 'expenses', SORTS, () => last && draw(last));
  $('#q').oninput = debounce(e => { find = e.target.value.trim().toLowerCase(); if (last) draw(last); }, 200);
  let cats = [];
  const load = async () => {
    const el = $('#ex'), [from, to] = periodRange(period);
    try {
      const r = await api('expenses', { from: from || '2000-01-01', to: to || ymd(new Date()) });
      cats = r.categories; last = r; draw(r);
    } catch (e) { showError(el, e, load); }
  };
  const draw = r => {
      const el = $('#ex'), so = sortGet('expenses', SORTS);
      const rows = r.rows.filter(x => !find || [x.category, x.paid_to, x.note, x.mode].join(' ').toLowerCase().includes(find));
      if (so === 'new') rows.sort((a, b) => b.id - a.id); else if (so === 'amount') rows.sort((a, b) => b.amount - a.amount); else if (so === 'az') rows.sort((a, b) => a.category.localeCompare(b.category)); else if (so === 'old') rows.reverse();
      const max = Math.max(1, ...r.by.map(x => x.v));
      el.innerHTML = `<div class="tile hero" style="margin-top:8px"><div class="l">Spent</div><div class="v">${inr2(r.total)}</div><div class="s">${r.rows.length} entr${r.rows.length === 1 ? 'y' : 'ies'} · ${dmy(r.from)} – ${dmy(r.to)}</div></div>
        ${r.can_add ? `<button class="btn" id="eadd2" style="margin:10px 0">${ic('plus')}Add expense</button>` : ''}
        ${r.by.length ? `<div class="card"><h2>By category</h2>${r.by.map(x => `<div class="kv"><span>${esc(x.name)}</span><span class="b">${inr2(x.v)}</span></div>
          <div style="height:6px;border-radius:4px;background:var(--line);margin:-2px 0 8px"><div style="height:6px;border-radius:4px;background:var(--brand);width:${Math.round(x.v / max * 100)}%"></div></div>`).join('')}</div>` : ''}
        <div class="list">${rows.map(x => `<div class="row"><span class="grow"><div class="t">${esc(x.category)}${x.paid_to ? ' · ' + esc(x.paid_to) : ''}</div>
          <div class="d">${dmy(x.date)} · ${esc(x.mode)}${x.note ? ' · ' + esc(x.note) : ''}${x.by ? ' · by ' + esc(x.by) : ''}</div></span>
          <span class="right"><div class="b num">${inr2(x.amount)}</div>${x.photo ? `<button class="badge" data-eph="${x.id}" style="border:0" aria-label="Receipt photo">${ic('image', 'sm')}</button>` : ''}${r.can_delete ? `<button class="badge out" data-edel="${x.id}" style="border:0">${ic('trash', 'sm')}</button>` : ''}</span></div>`).join('') || '<div class="row muted">No expenses in this period</div>'}</div>`;
      el.querySelectorAll('[data-eph]').forEach(b => b.onclick = async () => {
        try { const p = await api('expense_photo', { id: b.dataset.eph }); sheet(`<h3>Receipt</h3><img class="pic" src="${p.photo}" alt="Receipt photo">`); } catch (e) { toast(e.message); }
      });
      if ($('#eadd2')) $('#eadd2').onclick = () => expenseForm(cats, load);
      el.querySelectorAll('[data-edel]').forEach(b => b.onclick = async () => {
        const x = r.rows.find(y => y.id === +b.dataset.edel);
        if (!await ask(`Delete ${x.category} ${inr2(x.amount)} of ${dmy(x.date)}?`)) return;
        try { await post('expense_delete', { id: x.id }); toast('Expense deleted'); load(); } catch (e) { toast(e.message); }
      });
  };
  if ($('#eadd')) $('#eadd').onclick = () => expenseForm(cats, load);
  await load();
  if (arg === 'add' && can('expenses.add')) expenseForm(cats, load);
};
function expenseForm(cats, done) {
  const common = ['Tea / snacks', 'Transport', 'Salary', 'Rent', 'Electricity', 'Fuel', 'Repairs', 'Stationery'];
  const list = [...new Set([...cats, ...common])];
  const aiOk = !!(S() && S().ai && S().ai.photo) && !(S().ai.off);   // app 1.33: the AI fills the form from the receipt
  const card = sheet(`<h3>Add expense</h3><form>
    ${aiOk ? `<div class="aifill">${ic('spark')}<span class="grow"><b>Fill from a receipt</b><small>Bill, receipt or UPI screenshot · amount, date, paid to</small></span>
      <label class="btn sm">${ic('camera', 'sm')}Photo<input type="file" accept="image/*" capture="environment" hidden data-doc data-ear></label>
      <label class="btn light sm">${ic('image', 'sm')}<input type="file" accept="image/*" hidden data-doc data-ear></label></div>` : ''}
    <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" data-calc required placeholder="₹"></label>
    <label class="field"><span>Category</span><input name="category" list="ecats" required placeholder="Tea, transport, salary…" data-nofocus="1"><datalist id="ecats">${list.map(c => `<option value="${esc(c)}">`).join('')}</datalist></label>
    <div class="chips" style="margin:-4px 0 10px">${cats.slice(0, 6).map(c => `<button type="button" class="chip" data-cat="${esc(c)}">${esc(c)}</button>`).join('')}</div>
    <div class="field"><span>Paid by</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Bank Transfer', 'Bank'], ['Card', 'Card']], 'Cash')}</div>
    <div data-acc></div>
    <label class="field"><span>Date</span><input name="spent_on" type="date" value="${ymd(new Date())}" max="${ymd(new Date())}" data-nofocus="1"></label>
    <label class="field"><span>Paid to (optional)</span><input name="paid_to" maxlength="150" data-nofocus="1"></label>
    <label class="field"><span>Note (optional)</span><input name="note" maxlength="300" data-nofocus="1"></label>
    <div class="field"><span>Receipt photo (optional)</span><input type="hidden" name="photo">
      <div class="btns"><label class="btn light">${ic('camera')}Take photo<input type="file" accept="image/*" capture="environment" hidden data-doc data-erc></label>
        <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" hidden data-doc data-erc></label></div><div id="ercv"></div></div>
    <button class="btn" type="submit">Save expense</button></form>`);
  card.querySelectorAll('[data-erc]').forEach(inp => inp.onchange = async () => {   // app 1.30: kept with the expense (website: Expenses)
    const f = inp.files[0]; inp.value = '';
    if (!f) return;
    try { const d = await shrinkPhoto(f, 1600, 0.8); $('[name=photo]', card).value = d;
      $('#ercv', card).innerHTML = `<img src="${d}" alt="Receipt" style="max-width:140px;border-radius:10px;margin-top:8px;display:block">`; }
    catch (e) { toast('This photo could not be read'); }
  });
  card.querySelectorAll('[data-ear]').forEach(inp => inp.onchange = async () => {   // read the receipt; the photo is kept with the expense too
    const f = inp.files[0]; inp.value = '';
    if (!f) return;
    let d;
    try { d = await shrinkPhoto(f, 1600, 0.82); } catch (e) { return toast('This photo could not be read'); }
    $('[name=photo]', card).value = d;
    $('#ercv', card).innerHTML = `<img src="${d}" alt="Receipt" style="max-width:140px;border-radius:10px;margin-top:8px;display:block">`;
    const box = $('.aifill', card); box.classList.add('busy'); $('small', box).textContent = 'Reading the receipt…';
    try {
      const r = (await post('expense_read', { photo: d })).read, set = (n, v) => { if (v !== '' && v !== null && v !== undefined) $(`[name=${n}]`, card).value = v; };
      set('amount', r.amount); set('category', r.category); set('spent_on', r.date); set('paid_to', r.paid_to); set('note', r.note);
      card.querySelectorAll('[data-cat]').forEach(x => x.classList.toggle('on', x.dataset.cat === r.category));
      if (r.mode) { set('mode', r.mode); card.querySelectorAll('[data-chips="mode"] .chip').forEach(x => x.classList.toggle('on', x.dataset.v === r.mode)); }
      $('form', card).dispatchEvent(new Event('change'));   // the account follows the mode
      $('small', box).textContent = 'Filled in · check it, then Save';
    } catch (e) { $('small', box).textContent = e.message; }
    box.classList.remove('busy');
  });
  wireChips(card);
  card.querySelectorAll('[data-cat]').forEach(b => b.onclick = () => { $('[name=category]', card).value = b.dataset.cat; card.querySelectorAll('[data-cat]').forEach(x => x.classList.toggle('on', x === b)); });
  accWire(card, { dir: 'out' });
  sheetForm(card, 'expense_save', () => { toast('Expense saved'); done(); });
}

/** New / change reminder (sheet). r = a row from API tasks, or null. */
let taskLists = null;   // the suppliers and customers to choose from: asked again after a minute
async function taskForm(r, preset) {
  if (!taskLists || taskLists.base !== S().base || Date.now() - taskLists.at > 60000) { try { taskLists = Object.assign(await api('tasks', { lists: 1 }), { base: S().base, at: Date.now() }); } catch (e) { return toast(e.message); } }
  const v = r || Object.assign({ kind: 'cheque', party_key: '', title: '', amount: null, date: '', time: '', cheque_no: '', bank_name: '', remind_before: 1, repeat: 'none', note: '' }, preset || {});
  const timeOk = !!taskLists.time_ok;   // server with V047: a time of day, the phone rings then
  const opt = (val, label) => `<option value="${val}" ${v.party_key === val ? 'selected' : ''}>${esc(label)}</option>`;
  const dueOf = (x, k) => { const w = imeiShop() ? dueWords(x, k) : ''; return w && ' · ' + w; };   // app 1.79: what is open and since when
  const before = [[0, 'On the day'], [1, '1 day before'], [2, '2 days before'], [3, '3 days before'], [7, '1 week before']];
  const card = sheet(`<h3>${r ? 'Change reminder' : 'New reminder'}</h3><form>
    <input type="hidden" name="id" value="${r ? r.id : 0}">
    <div class="field">${chipGroup('kind', [['cheque', 'Cheque'], ['payment', 'Payment'], ['task', 'To-do']], v.kind)}</div>
    <label class="field"><span>Supplier / customer (optional)</span><select name="party"><option value="">— none —</option>
      <optgroup label="Suppliers">${taskLists.suppliers.map(x => opt('s:' + x.id, x.name + (x.phone ? ' · ' + x.phone : '') + dueOf(x, 'supplier'))).join('')}</optgroup>
      <optgroup label="Customers">${taskLists.customers.map(x => opt('c:' + x.id, x.name + (x.phone ? ' · ' + x.phone : '') + dueOf(x, 'customer'))).join('')}</optgroup></select></label><p class="small b" id="tdue" style="margin:-6px 0 12px" hidden></p>
    <label class="field"><span>What</span><input name="title" maxlength="150" value="${esc(v.title)}" placeholder="Cheque given / Pay weekly dues / Order oil" data-nofocus="1"></label>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
      <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" value="${v.amount ?? ''}"></label>
      <label class="field"><span id="tdl">Date</span><input type="date" name="date" required value="${esc(v.date)}"></label></div>
    ${timeOk ? `<label class="field"><span>Time (optional · the phone rings then)</span><input type="time" name="time" value="${esc(v.time || '')}"></label>` : ''}
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px" id="tchq">
      <label class="field"><span>Cheque no.</span><input name="cheque_no" maxlength="30" value="${esc(v.cheque_no || '')}" inputmode="numeric"></label>
      <label class="field"><span>Bank</span><input name="bank_name" maxlength="80" value="${esc(v.bank_name || '')}"></label></div>
    <label class="field"><span>Remind me</span><select name="remind_before">${before.map(([k, l]) => `<option value="${k}" ${+v.remind_before === k ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
    <div class="field"><span>Repeat</span>${chipGroup('repeat', [['none', 'Once'], ['day', 'Every day'], ['week', 'Every week'], ['month', 'Every month']], v.repeat)}</div>
    <label class="field"><span>Note (optional)</span><input name="note" maxlength="255" value="${esc(v.note || '')}"></label>
    <div data-att></div>
    <p class="small muted" id="thint"></p>
    <button class="btn" type="submit">${ic('bell')}${r ? 'Save' : 'Add reminder'}</button></form>`);
  const f = $('form', card), files = attBox($('[data-att]', card), 'task', r ? r.id : 0, r ? r.files : 0, 'Photo / PDF (optional)', 'The cheque, front and back, a bill …');
  const sync = () => {
    const k = f.kind.value, d = f.date.value;
    $('#tchq', card).style.display = k === 'cheque' ? '' : 'none';
    if (imeiShop()) {
      const [t, id] = f.party.value.split(':'), x = t && (t === 's' ? taskLists.suppliers : taskLists.customers).find(p => p.id === +id), el = $('#tdue', card), w = x ? dueWords(x, t === 's' ? 'supplier' : 'customer') || 'Nothing due' : '';
      el.hidden = !w; el.textContent = w; el.className = 'small b ' + (x && x.balance > 0.5 ? 'due' : x && x.balance < -0.5 ? 'adv' : 'muted');
    }
    $('#tdl', card).textContent = k === 'cheque' ? 'Cheque date' : 'Date';
    if (d) { const x = new Date(d + 'T00:00'); x.setDate(x.getDate() - +f.remind_before.value);
      $('#thint', card).textContent = 'Shows in Today and in the morning notification from ' + dmy(ymd(x)) + ({ week: ', then every week', month: ', then every month' }[f.repeat.value] || '') + '.'; }
    else $('#thint', card).textContent = '';
  };
  wireChips(card, sync); f.addEventListener('input', sync); f.addEventListener('change', sync); sync();
  sheetForm(card, 'task_save', () => {
    toast(r ? 'Saved' : 'Reminder added' + (f.time && f.time.value ? ' · rings ' + dmy(f.date.value) + ' ' + f.time.value : ''));
    if (f.time && f.time.value && nativeHas('askNotify') && !window.BilloraNative.notifyAllowed()) window.BilloraNative.askNotify();
    if (preset && preset.back) go(preset.back); else routes.reminders();
    syncAlarms();
  }, null, files);
}

/** Reminders with a time: the phone rings at that time (native alarm, per shop). Called on start, on Reminders and after a save. */
async function syncAlarms(rows) {
  if (!nativeHas('setAlarms') || !S() || !can('reminders.view')) return;
  try { if (!rows) rows = (await api('tasks')).rows || []; } catch (e) { return; }
  const now = Date.now(), sh = shops[cur];
  const list = rows.filter(r => r.time).map(r => ({ id: r.id, at: new Date(r.date + 'T' + r.time + ':00').getTime(),
    title: (r.kind === 'payment' && r.party_key && r.party_key[0] === 'c' ? 'Collect: ' : '') + r.text, text: S().shop.name + ' · ' + dmy(r.date) + ' ' + r.time,
    open: r.party_key && r.party_key[0] === 'c' ? '#/customer/' + r.party_key.slice(2) : '#/reminders' })).filter(x => x.at > now).slice(0, 40);
  try { window.BilloraNative.setAlarms(sh.base, JSON.stringify(list)); } catch (e) { /* older app shell */ }
}

/** Tapped morning notification: that shop's Reminders. */
window.openFromNotice = o => {
  if (!o) return;
  if ('shared' in o) bankShared = o.shared;   // app 1.69.2: a message shared from the SMS app (bank.js)
  const i = shops.findIndex(x => x.base === o.base && x.token);
  if (i >= 0 && i !== cur) { cur = i; saveShops(); applyLook(); }
  go(o.open || '#/reminders');
};
window.notifyState = ok => { if (!ok) toast('Notifications are blocked for Billora — allow them in the phone\'s settings.'); if ($('#ntf')) routes.settings(setSec); };

function customPeriod() {
  const [f, t] = dashRange();
  const card = sheet(`<h3>Choose dates</h3><form><div class="dates">
      <label class="field"><span>From</span><input type="date" name="from" value="${f}" required data-nofocus="1"></label>
      <label class="field"><span>To</span><input type="date" name="to" value="${t}" max="${ymd(new Date())}" required data-nofocus="1"></label></div>
    <button class="btn" type="submit">Show</button></form>`);
  $('form', card).onsubmit = async e => {
    e.preventDefault();
    let a = e.target.from.value, b = e.target.to.value;
    if (!a || !b) return toast('Choose both dates');
    if (a > b) [a, b] = [b, a];
    dashPeriod = { p: 'custom', from: a, to: b };
    await closeSheet(); dashRerun();
  };
}

function chooseCharts(avail) {
  const hide = dashHidden();
  const list = DASH_CHARTS.filter(([k]) => avail.includes(k));
  const card = sheet(`<h3>Charts on Home</h3><p class="small muted" style="margin:-8px 0 10px">Tick the charts you want to see. Saved on this phone.</p>
    <div class="toggles">${list.map(([k, l]) => `<label><span>${esc(l)}</span><input type="checkbox" value="${k}" ${hide.includes(k) ? '' : 'checked'}></label>`).join('')}</div>
    <div class="btns"><button class="btn light" id="all">Show all</button><button class="btn light" id="none">Hide all</button></div>
    <button class="btn" id="ok" style="margin-top:8px">Done</button>`);
  const boxes = () => [...card.querySelectorAll('.toggles input')];
  $('#all', card).onclick = () => boxes().forEach(x => x.checked = true);
  $('#none', card).onclick = () => boxes().forEach(x => x.checked = false);
  $('#ok', card).onclick = async () => {
    const off = boxes().filter(x => !x.checked).map(x => x.value);
    store.set('dashHide', [...hide.filter(k => !list.some(([x]) => x === k)), ...off]);   // keep choices for charts this login can't see
    await closeSheet(); routes.home();
  };
}

// ---------- customers
routes.customers = async (arg) => {
  const main = frame('customers', { title: 'Customers', sub: '' });
  const SORTS = [['recent', 'Recent first'], ['new', 'Newest added'], ['due', 'Highest due'], ['az', 'A – Z']];
  let sort = arg === 'due' ? 'due' : sortGet('customers', SORTS), q = '';
  const fromPhoto = can('customers.create') && photoFillOn();   // app 1.34: like Bill from a photo — straight to the camera
  main.innerHTML = `${fromPhoto ? `<button class="card fromphoto" id="cphoto">${ic('spark')}<span class="grow"><b>Customer from a photo</b><small>Visiting card, shop board or flex banner · the AI fills name, phone, GSTIN, address</small></span>${ic('camera', 'cam')}</button>` : ''}
    <div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Name, phone${featOn('vehicles') ? ' or vehicle' : ''}"></div>${arg === 'due' ? '' : sortBtn('customers', SORTS)}</div>
    ${canCollect() ? `<a class="linkrow" href="#/collect/new">${ic('rupee')}Collect money${ic('back', 'chev')}</a>` : ''}<div id="res"><div class="spin"></div></div>
    ${can('customers.create') ? `<button class="fab" id="add" aria-label="Add customer">${ic('plus')}</button>` : ''}`;
  sortWire(main, 'customers', SORTS, v => { sort = v; load(); });
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('customers', { q, sort });
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(c => `<a class="row" href="#/customer/${c.id}"><span class="av">${esc(initials(c.name))}</span>
        <span class="grow"><div class="t">${esc(c.name)}</div><div class="d">${[esc(c.phone || ''), c.last_bill ? '<span>last bill</span> ' + dago(c.last_bill) : ''].filter(Boolean).join('<br>')}</div></span>
        <span class="right"><div class="b num ${c.balance > 0.5 ? 'due' : c.balance < -0.5 ? 'adv' : 'muted'}">${Math.abs(c.balance) > 0.5 ? inr(Math.abs(c.balance)) : '—'}</div>
        <div class="d">${c.balance > 0.5 ? 'due' : c.balance < -0.5 ? 'advance' : 'settled'}</div>${dueDays(c)}</span></a>`).join('')}</div>` : '<div class="card empty">No customers found</div>';
      if (q && can('customers.create') && mkNewWanted(r.rows, q)) { res.insertAdjacentHTML('beforeend', mkNewRow('customer', q)); $('[data-mknew]', res).onclick = () => customerForm(null, { name: q }); }
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#add')) $('#add').onclick = () => customerForm(null);
  if ($('#cphoto')) $('#cphoto').onclick = () => { customerForm(null); const cam = $('#sheet [data-pfill][capture]'); if (cam) cam.click(); };
  load();
};

/**
 * app 1.47.1: a search did not find it → "Create new … “what was typed”" at the end of the list (also under results that
 * are not that exact name). The new customer / supplier / product is made and used straight away.
 */
const mkNewRow = (what, q) => `<button class="row pickrow mknew" data-mknew style="margin-top:8px">${ic('plus')}<span class="grow"><div class="t">Create new ${what}${q ? ` “${esc(q)}”` : ''}</div><div class="d">Not in the list — add it${q ? ' with this name' : ''} and use it here</div></span></button>`;
const mkNewWanted = (rows, q) => !rows.length || (!!q && !rows.some(r => String(r.name || '').trim().toLowerCase() === q.trim().toLowerCase()));
/** opt: {name, onSaved({id, name, type})} — from a picker: prefilled name, and the new customer is used there (no jump to its page). */
function customerForm(c, opt = {}) {
  const hasLoc = c && c.lat != null && c.lng != null;
  const card = sheet(`<h3>${c ? 'Edit customer' : 'New customer'}</h3>${c ? '' : photoFillHtml('customer') + contactBtn()}<form>
    <label class="field"><span>Name</span><input name="name" required value="${esc(c?.name || opt.name || '')}"></label>
    <label class="field"><span>Phone</span><input name="phone" inputmode="tel" value="${esc(c?.phone || '')}"></label><div class="dup" id="dup" hidden></div>
    <div class="field"><span>Type</span>${chipGroup('type', [['retail', 'Retail'], ['dealer', W('dealer') === 'Dealer' ? 'Dealer / Wholesale' : W('dealer')]], c?.type || 'retail')}</div>
    <label class="field"><span>GSTIN (optional)</span><input name="gstin" autocapitalize="characters" value="${esc(c?.gstin || '')}"></label>
    <label class="field"><span>Address</span><textarea name="address" rows="2">${esc(c?.address || '')}</textarea></label>
    <div class="field"><span>Shop photo</span><div class="shoppic">
      <img id="spimg" alt="Shop photo" ${c?.photo ? `src="${c.photo}"` : 'hidden'}>
      <div class="btns"><label class="btn light">${ic('camera')}Take photo<input type="file" accept="image/*" capture="environment" hidden data-sp></label>
        <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" hidden data-sp></label>
        <button type="button" class="btn light" id="sprm" ${c?.photo ? '' : 'hidden'}>${ic('trash')}Remove</button></div></div></div>
    ${!c || c.geo_ok ? `<div class="field"><span>Shop location</span>
      <button type="button" class="btn light" id="here">${ic('pin')}Use current location</button>
      <div class="latlng"><input name="latitude" inputmode="decimal" placeholder="Latitude" value="${hasLoc ? c.lat : ''}"><input name="longitude" inputmode="decimal" placeholder="Longitude" value="${hasLoc ? c.lng : ''}"></div>
      <small class="muted" id="geonote">At the customer's shop tap <b>Use current location</b>, or type the latitude and longitude.</small></div>` : ''}
    <div class="field"><span>Opening balance (before this software)</span>${chipGroup('ob_kind', [['owe', 'They owe us'], ['adv', 'Advance (they paid us)']], c && c.opening_balance < 0 ? 'adv' : 'owe')}
      <input name="opening_balance" inputmode="decimal" value="${c && c.opening_balance ? esc(Math.abs(c.opening_balance)) : ''}" placeholder="0" style="margin-top:8px"></div>
    <div data-att></div>
    <button class="btn" type="submit">Save</button></form>`);
  wireChips(card);
  const files = attBox($('[data-att]', card), 'opening', c?.id || 0, c?.old_files || 0, 'Proof of the opening balance (photo / PDF)', 'Old credit book or ledger page. This is not the shop photo.');
  contactTools(card, 'customer', c?.id || 0);
  let photo = '', photoRemove = false;
  const img = $('#spimg', card), rm = $('#sprm', card);
  card.querySelectorAll('[data-sp]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = ''; if (!f) return;
    try { photo = await shrinkPhoto(f); } catch (e) { return toast('This photo could not be read'); }
    img.src = photo; img.hidden = false; rm.hidden = false; photoRemove = false;
  });
  rm.onclick = () => { photo = ''; photoRemove = !!c?.photo; img.hidden = true; img.removeAttribute('src'); rm.hidden = true; };
  if (!c) photoFillWire(card, 'customer', (r, pic) => {
    const f = $('form', card);
    setField(f, 'name', r.name); setField(f, 'phone', r.phone); setField(f, 'gstin', r.gstin);
    setField(f, 'address', [r.owner ? 'Owner: ' + r.owner : '', r.address, r.phone2 ? 'Ph: ' + r.phone2 : '', r.email].filter(Boolean).join(', '));
    if (!photo) { photo = pic; img.src = pic; img.hidden = false; rm.hidden = false; }   // the board / shop front becomes the shop photo (Remove if it's a card)
    f.phone.dispatchEvent(new Event('input'));
  });
  const here = $('#here', card);
  if (here) here.onclick = () => {
    const note = $('#geonote', card), form = $('form', card);
    if (!navigator.geolocation) { note.textContent = 'This phone cannot tell the location — type the latitude and longitude.'; return; }
    busy(here, true, 'Finding location…');
    navigator.geolocation.getCurrentPosition(p => {
      busy(here, false);
      form.latitude.value = p.coords.latitude.toFixed(7); form.longitude.value = p.coords.longitude.toFixed(7);
      note.textContent = 'Location set · accuracy about ' + Math.round(p.coords.accuracy) + ' m. Saved when you tap Save.';
    }, e => {
      busy(here, false);
      note.textContent = (e.code === 1 ? 'Location permission was refused (allow it in the phone settings)' : 'Could not find the location — is GPS on?') + ' · or type the latitude and longitude.';
    }, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
  };
  sheetForm(card, 'customer_save', r => {
      toast(r.warn || 'Customer saved');
      if (!c && opt.onSaved) { const f = $('form', card); return opt.onSaved({ id: r.id, name: f.elements.name.value.trim(), type: f.elements.type ? f.elements.type.value : 'retail' }); }
      c ? routes.customer(String(c.id)) : (location.hash = '#/customer/' + r.id);
    },
    () => ({ ...(c ? { id: c.id } : {}), ...(photo ? { photo } : {}), ...(photoRemove ? { photo_remove: 1 } : {}) }), files);
}
/**
 * "Fill from photo" on the New supplier / customer / product forms (app 1.22, Enterprise / Premium: S().ai.photo).
 * kind: supplier (their bill) · customer (shop board, visiting card) · product (the product / its label).
 * onRead(read, photoDataUrl) fills the form; nothing is saved until the person taps Save.
 */
const photoFillOn = () => !!(S() && S().ai && S().ai.photo && !S().ai.off);
function photoFillHtml(kind) {
  if (!photoFillOn()) return '';
  const what = { supplier: 'their bill', customer: 'shop board / visiting card', product: 'the product or its label' }[kind];
  return `<div class="pfill"><div class="pf-t">${ic('spark')}<span><b>Fill from a photo</b><small>Photo of ${what} — AI fills the form, you check and save</small></span></div>
    <div class="btns"><label class="btn light">${ic('camera')}Take photo<input type="file" accept="image/*" capture="environment" hidden data-pfill></label>
      <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" hidden data-pfill></label></div><div class="pf-msg" hidden></div></div>`;
}
/** app 1.35: likely HSN codes under a product form's HSN box — for its name (or the digits typed); tap to use one. */
function hsnWire(card) {
  const inp = $('[name=hsn]', card), list = $('.hsnlist', card); if (!inp || !list) return;
  let t = null;
  const show = async () => {
    const typed = inp.value.replace(/\D/g, ''), name = ($('[name=name]', card)?.value || '').trim();
    const q = typed.length >= 2 ? typed : name;
    if (!q) { list.hidden = true; return; }
    try {
      const r = await api('hsn', { q, cat: $('[name=category]', card)?.value || '' });
      list.innerHTML = `<small class="muted">${typed.length >= 2 ? 'Codes starting ' + esc(typed) : 'Likely HSN for ' + esc(name)} · tap one, or type your own</small>`
        + (r.rows.length ? r.rows.map(x => `<button type="button" data-h="${esc(x.code)}"><b>${esc(x.code)}</b>${x.yours ? `<span class="badge ok">your products</span>` : ''}<small>${esc(x.desc)}</small></button>`).join('') : '<small class="muted"> · nothing found</small>');
      list.hidden = false;
      list.querySelectorAll('[data-h]').forEach(b => b.onclick = () => { inp.value = b.dataset.h; list.hidden = true; });
    } catch (e) { list.hidden = true; }
  };
  inp.addEventListener('focus', show);
  inp.addEventListener('input', () => { clearTimeout(t); t = setTimeout(show, 300); });
}
function photoFillWire(card, kind, onRead) {
  const msg = $('.pf-msg', card);
  card.querySelectorAll('[data-pfill]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = ''; if (!f) return;
    let photo;
    try { photo = await shrinkPhoto(f, 1600, 0.85); } catch (e) { return toast('This photo could not be read'); }
    const lbl = inp.closest('label'); lbl.classList.add('busy');
    msg.hidden = false; msg.className = 'pf-msg'; msg.innerHTML = '<span class="spin sm"></span> Reading the photo…';
    try {
      const r = await post('photo_read', { kind, photo });
      onRead(r.read, photo);
      const link = r.same && kind !== 'product' ? ` <a href="#/${kind}/${r.same.id}" data-close>Open it</a>` : '';
      msg.className = 'pf-msg ' + (r.same ? 'warn' : 'ok');
      msg.innerHTML = r.same ? `${ic('alert', 'sm')} Already in your list: <b>${esc(r.same.name)}</b>.${link} Or check the details below and save as new.`
        : `${ic('check', 'sm')} Filled in — please check the details, then save.`;
      const a = $('[data-close]', msg); if (a) a.onclick = () => closeSheet();
    } catch (e) { msg.className = 'pf-msg warn'; msg.textContent = e.message; }
    finally { lbl.classList.remove('busy'); }
  });
}
/** Sets a field of a sheet form when the photo gave a value (an empty value never wipes what was typed). */
function setField(form, name, val) { const el = form.elements[name]; if (el && val !== null && val !== undefined && String(val) !== '') el.value = val; }
/** Picks a chip of a chipGroup (adds the choice if it isn't there). */
function setChip(card, name, val) {
  const g = card.querySelector(`[data-chips="${name}"]`), h = card.querySelector(`input[name="${name}"]`);
  if (!g || !h || val === null || val === undefined || val === '') return;
  let b = [...g.querySelectorAll('.chip')].find(c => c.dataset.v.toLowerCase() === String(val).toLowerCase());
  if (!b) { g.insertAdjacentHTML('beforeend', `<button type="button" class="chip" data-v="${esc(String(val))}">${esc(String(val))}</button>`); b = g.lastElementChild; }
  g.querySelectorAll('.chip').forEach(c => c.classList.toggle('on', c === b)); h.value = b.dataset.v;
}
/** A photo from the camera / gallery → JPEG data URL, longest side 1600 px (phone photos are 3–6 MB). */
function shrinkPhoto(f, side = 1600, quality = 0.82) {
  if (/^scan/.test(f.name || '')) side = Math.max(side, 2000);   // a scanned page (scan.js) keeps its small print
  return new Promise((res, rej) => {
    const img = new Image(), u = URL.createObjectURL(f);
    img.onload = () => {
      const k = Math.min(1, side / Math.max(img.width, img.height)), cv = document.createElement('canvas');
      cv.width = Math.round(img.width * k); cv.height = Math.round(img.height * k);
      const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, cv.width, cv.height); g.drawImage(img, 0, 0, cv.width, cv.height);
      URL.revokeObjectURL(u); res(cv.toDataURL('image/jpeg', quality));
    };
    img.onerror = () => { URL.revokeObjectURL(u); rej(new Error('bad image')); };
    img.src = u;
  });
}
/** app 1.58: PDFs with a bill. */
const isPdf = f => f.type === 'application/pdf' || /\.pdf$/i.test(f.name || '');
const readPdf = f => new Promise((res, rej) => { const fr = new FileReader(); fr.onload = () => res(String(fr.result).replace(/^data:[^;,]*/, 'data:application/pdf')); fr.onerror = rej; fr.readAsDataURL(f); });
const pdfTile = (name, attr = '') => `<span class="pdft" ${attr}>${ic('file')}<small>${esc(name || 'PDF')}</small></span>`;
/** A chosen file for a bill → what is sent: a data URL (photo) or {data, name} (PDF); throws a message to show. */
async function billFile(f, rights) {
  if (!isPdf(f)) { try { return await shrinkPhoto(f, 1600, 0.82); } catch (e) { throw new Error('This photo could not be read'); } }
  if (!rights.pdf_max) throw new Error('PDFs need a website update');
  if (f.size > rights.pdf_max) throw new Error('That PDF is too big (up to ' + (rights.pdf_max / 1048576).toFixed(1) + ' MB)');
  try { return { data: await readPdf(f), name: f.name || 'file.pdf' }; } catch (e) { throw new Error('This file could not be read'); }
}
/** Every file chosen in inp (several at once, app 1.69.1), put on list through make(file) until it has max. */
async function takeEach(inp, list, max, make) {
  const files = [...inp.files]; inp.value = '';
  for (const f of files) {
    if (list.length >= max) { toast('At most ' + max + ' files'); break; }
    try { list.push(await make(f)); } catch (e) { toast(e.message); }
  }
}
/** Every file chosen in inp, sent one after the other to a saved record: make(file) → send(it) → the shop's answer. Returns the last answer, null = none saved. */
async function sendEach(inp, room, make, send, done) {
  const files = [...inp.files], lbl = inp.closest('label'); inp.value = ''; if (!files.length) return null;
  let last = null, n = 0, bad = files.length > room ? 'Only ' + room + ' more can be added' : '';
  lbl.classList.add('busy');
  for (const f of files.slice(0, room)) {
    toast(files.length > 1 ? 'Saving ' + (n + 1) + ' / ' + Math.min(files.length, room) + '…' : 'Saving…');
    try { last = await send(await make(f)); n++; } catch (e) { bad = e.message; }
  }
  lbl.classList.remove('busy');
  toast(bad ? (n ? n + ' saved · ' : '') + bad : n > 1 ? n + ' files saved' : done);
  return last;
}
const payPhoto = async f => { try { return await shrinkPhoto(f, 1600, 0.82); } catch (e) { throw new Error('This photo could not be read'); } };
/** Product photos into the phone's gallery: one (photoId) or all of the product. */
async function itemPhotoSave(id, photoId, btn) {
  if (btn) busy(btn, true);
  try { for (const p of (await api('item_photo_get', { id, photo_id: photoId || 0 })).photos) savePicture(p.data, p.name); } catch (e) { toast(e.message); }
  if (btn) busy(btn, false);
}
/**
 * Photo tiles with a + tile until max (product photos). list: [{src, big, id}]; on: {add(dataUrl), del(tile), main(tile), save(tile) optional} — async;
 * tap a photo: see it big, make it the main photo or remove it.
 */
function photoTiles(el, list, max, on) {
  el.innerHTML = list.map((t, i) => `<span class="bph"><img src="${esc(t.src)}" alt="" data-pv="${i}">${i === 0 && list.length > 1 ? '<em class="bph-main">Main</em>' : ''}
      <button type="button" data-prm="${i}" aria-label="Remove">${ic('close')}</button></span>`).join('')
    + (list.length < max ? `<label class="bph bph-add">${ic('camera')}<small>Camera</small><input type="file" accept="image/*" capture="environment" hidden></label>
      <label class="bph bph-add">${ic('image')}<small>Gallery</small><input type="file" accept="image/*" hidden></label>` : '');
  const run = async (fn, t, msg) => { try { await fn(t); } catch (e) { toast(e.message || msg); } };
  el.querySelectorAll('[data-prm]').forEach(b => b.onclick = async () => { if (await ask('Remove this photo?')) run(on.del, list[+b.dataset.prm]); });
  el.querySelectorAll('[data-pv]').forEach(im => im.onclick = () => {
    const i = +im.dataset.pv, t = list[i];
    // over the open form (the sheet keeps what was typed): photo, Make main, Remove, Close
    const v = document.createElement('div'); v.className = 'pview';
    v.innerHTML = `<img src="${esc(t.big || t.src)}" alt="Photo"><div class="pv-btns">
      ${i > 0 ? `<button class="btn light" data-a="main">${ic('check')}Main photo</button>` : ''}
      ${on.save && t.id ? `<button class="btn light" data-a="save">${ic('download')}Download</button>` : ''}
      <button class="btn light" data-a="del" style="color:var(--bad)">${ic('trash')}Remove</button><button class="btn" data-a="x">Close</button></div>`;
    v.onclick = async e => {
      const a = e.target.closest('[data-a]')?.dataset.a;
      if (!a && e.target.tagName === 'IMG') return;
      v.remove();
      if (a === 'save') return run(on.save, t);
      if (a === 'main') run(on.main, t);
      if (a === 'del' && await ask('Remove this photo?')) run(on.del, t);
    };
    document.body.appendChild(v);
  });
  // + tiles: Camera (takes a new photo) and Gallery (picks one from the phone)
  el.querySelectorAll('.bph-add input[type=file]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = ''; if (!f) return;
    let photo;
    try { photo = await shrinkPhoto(f, 1600, 0.82); } catch (e) { return toast('This photo could not be read'); }
    el.querySelectorAll('.bph-add').forEach(l => l.classList.add('busy'));
    await run(on.add, photo, 'The photo was not saved');
    el.querySelectorAll('.bph-add').forEach(l => l.classList.remove('busy'));
  });
}
const mapUrl = (lat, lng) => 'https://www.google.com/maps/search/?api=1&query=' + lat + ',' + lng;

function periodRange(p) {
  const n = new Date(), y = n.getFullYear(), m = n.getMonth();
  if (p === 'today') return [ymd(n), ymd(n)];   // app 1.45: today / yesterday / this week (Monday on)
  if (p === 'yesterday' || p === 'yday') { const d = ymd(new Date(y, m, n.getDate() - 1)); return [d, d]; }
  if (p === 'week') return [ymd(new Date(y, m, n.getDate() - (n.getDay() + 6) % 7)), ''];
  if (p === 'month') return [ymd(new Date(y, m, 1)), ''];
  if (p === 'last') return [ymd(new Date(y, m - 1, 1)), ymd(new Date(y, m, 0))];
  if (p === '7') return [ymd(new Date(y, m, n.getDate() - 6)), ''];
  if (p === 'quarter') return [ymd(new Date(y, m - m % 3, 1)), ''];
  if (p === 'lfy') return [ymd(new Date((m >= 3 ? y : y - 1) - 1, 3, 1)), ymd(new Date(m >= 3 ? y : y - 1, 2, 31))];
  if (p === 'fy') return [ymd(new Date(m >= 3 ? y : y - 1, 3, 1)), ''];
  return ['', ''];
}

routes.customer = async (id, tabArg) => {
  const main = frame('customers', { back: true, title: 'Customer' });
  let r;
  try { r = await api('customer', { id }); } catch (e) { return showError(main, e, () => routes.customer(id)); }
  const c = r.customer, s = S();
  $('.top h1').innerHTML = esc(c.name) + `<span class="sub">${esc(c.phone || (c.type === 'dealer' ? W('dealer') : 'Retail'))}</span>`;
  const msg = c.balance > 0.5 ? `Dear ${c.name}, your pending balance with ${s.shop.name} is ${inr2(c.balance)}. Kindly pay at the earliest. Thank you.` : `Hello ${c.name}, greetings from ${s.shop.name}.`;
  let tab = tabArg === 'ledger' || !can('bills.view') ? 'ledger' : 'bills', period = 'fy';
  main.innerHTML = `${partyHero(c, c.balance > 0.5 ? 'red' : 'green', c.balance < -0.5 ? 'Advance with us' : 'Balance due', c.balance, `${c.bills} bill${c.bills === 1 ? '' : 's'}${c.type === 'dealer' ? ' · ' + esc(W('dealer')) : ''}${r.bills[0] ? '<br><span>last</span> ' + dago(r.bills[0].invoice_date) : ''}`)}
    <div class="card qk">${roundRow([
      c.phone && { ic: 'phone', t: 'Call', tone: 'green', href: 'tel:' + c.phone },
      c.wa && { ic: 'chat', t: 'WhatsApp', tone: 'teal', href: c.wa + encodeURIComponent(msg), blank: true },
      { ic: 'image', t: 'Reminder', tone: 'orange', id: 'stpic' },
      can('reminders.send') && { ic: 'bell', t: 'Due date', tone: 'rose', id: 'duer' },
      can('customers.edit') && { ic: 'edit', t: 'Edit', tone: 'violet', id: 'ed' },
    ])}</div>
    ${isRoute() ? `<div class="btns" style="margin-top:8px"><button class="btn" id="rcin">${ic('pin')}Check in here</button></div>` : ''}
    <div class="mainbar">${can('payments.receive') ? `<button class="btn" id="pay">${ic('rupee')}Receive payment</button>` : ''}
      ${canBillAny() && !isRoute() ? `<button class="btn ${can('payments.receive') ? 'light' : ''}" id="nbill">${ic('bill')}New bill</button>` : ''}${isRoute() ? '' : plusBtn()}</div>
    ${c.photo || c.lat != null ? `<div class="card shopcard">${c.photo ? `<img src="${c.photo}" alt="Shop photo" id="shopimg">` : ''}
      <div class="grow"><b>${ic('pin', 'sm')}Shop</b>${c.lat != null ? `<a class="btn light" href="${mapUrl(c.lat, c.lng)}" target="_blank">${ic('pin')}Open in Maps</a>
        <small class="muted num">${c.lat}, ${c.lng}</small>` : '<small class="muted">No location yet</small>'}</div></div>` : ''}
    ${c.old_files ? `<button type="button" class="card row" id="oldrec">${ic('image')}<span class="grow"><div class="t">Opening balance papers (${c.old_files})</div><div class="d">${inr2(Math.abs(c.opening_balance))} · photos and PDFs of old records</div></span>${ic('back', 'chev')}</button>` : ''}
    ${tabCard([...(can('bills.view') ? [['bills', 'Bills', 'bill', r.bills.length < 50 ? r.bills.length : 0]] : []), ['ledger', 'Ledger', 'wallet']], tab)}${isRoute() || (c.del && c.del.pending) ? delHtml(c.del, 'customer') : ''}`;
  countUps(main);
  delWire(main, 'customer', c.id, 'customer', () => routes.customer(id, tab), () => go('#/customers'));
  wireChips(main, (k, v) => { if (k === 'tab') { tab = v; pane(); } });
  if ($('#ed')) $('#ed').onclick = () => customerForm(c);
  if ($('#shopimg')) $('#shopimg').onclick = () => sheet(`<h3>${esc(c.name)} · shop</h3><img class="pic" src="${c.photo}" alt="Shop photo">`);
  if ($('#oldrec')) $('#oldrec').onclick = () => attShow($('[data-att]', sheet(`<h3>Opening balance papers</h3><p class="small muted" style="margin:-8px 0 12px">${esc(c.name)} · ${inr2(Math.abs(c.opening_balance))}</p><div data-att></div>`)), 'opening', c.id);
  $('#stpic').onclick = () => statementSheet(c);
  if ($('#duer')) $('#duer').onclick = () => { const t = new Date(); t.setDate(t.getDate() + 1);
    taskForm(null, { kind: 'payment', party_key: 'c:' + c.id, title: 'Collect payment', amount: c.balance > 0.5 ? c.balance : null, date: ymd(t), time: '10:00', remind_before: 0, back: '#/customer/' + c.id }); };
  if ($('#pay')) $('#pay').onclick = () => paymentForm(c, r.bills);
  if (openPay === 'cpay' + c.id && $('#pay')) setTimeout(() => $('#pay') && $('#pay').click()); openPay = '';
  if ($('#rcin')) $('#rcin').onclick = e => rcCheckin({ customer_id: c.id, name: c.name, lat: c.lat, lng: c.lng, radius_m: S().route.radius_m }, e.currentTarget);
  const forBill = { id: c.id, name: c.name, type: c.type, state: c.state || '', balance: c.balance };
  if ($('#nbill')) $('#nbill').onclick = () => billChooser(forBill);   // what: by the login's rights
  if ($('#plus')) $('#plus').onclick = () => plusSheet(c.name, [
    ['Account', [
      { ic: 'file', t: 'Statement PDF', tone: 'red', run: () => { const [f, t] = periodRange(period); openPdf('stmt', +id, f, t, $('#plus')); } },
      { ic: 'share', t: 'Statement slip', tone: 'teal', run: () => { const [f, t] = periodRange(period); accountSlipSheet('customer', id, f, t, $('#plus')); } },
      S().upi && can('payments.receive') && { ic: 'qr', t: 'Pay by QR', tone: 'blue', run: () => paymentForm(c, r.bills, null, true) },
      { ic: 'image', t: 'Reminder', tone: 'orange', run: () => statementSheet(c) },
      can('reminders.send') && { ic: 'bell', t: 'Due date', tone: 'rose', run: () => $('#duer').click() },
    ]],
    ['New', [
      ...billKinds().map(([k, i, tone, t]) => ({ ic: i, t, tone, run: () => { billFor = forBill; go('#/bill/' + k); } })),
    ]],
    ['Customer', [
      can('customers.edit') && { ic: 'edit', t: 'Edit', tone: 'violet', run: () => customerForm(c) },
      imeiShop() && { ic: 'barcode', t: 'Barcode label', tone: 'teal', run: () => labelSheet('customer', c.id) },   // app 1.79
      ...(svcEdit() ? svcKinds().map(k => ({ ic: svcIc(k), t: svcW(k).form, tone: 'orange', run: () => svcNew(k, { id: c.id, name: c.name, phone: c.phone || '' }) })) : []),
      c.lat != null && { ic: 'pin', t: 'Open in Maps', tone: 'green', href: mapUrl(c.lat, c.lng), blank: true },
      c.del && !c.del.pending && { ic: 'trash', t: c.del.direct ? 'Delete' : 'Ask to delete', tone: 'red', run: () => delAsk('customer', c.del, c.id, 'customer', () => routes.customer(id, tab), () => go('#/customers')) },
    ]],
  ]);
  const pane = async () => {
    const el = $('#pane');
    if (tab === 'bills') {
      el.innerHTML = r.bills.length ? `<div class="list">${r.bills.map(b => `<button class="row" data-bill="${b.id}"><span class="grow"><div class="t">${esc(b.invoice_no)}</div><div class="d">${dago(b.invoice_date)}</div></span>
        <span class="right"><div class="b num">${inr2(b.total)}</div>${b.due > 0.5 ? `<span class="badge out">due ${inr2(b.due)}</span>` : '<span class="badge ok">paid</span>'}</span></button>`).join('')}</div>
        <p class="small muted tabhint">Tap a bill to see its details, PDF and sharing</p>` : '<div class="card empty">No bills yet</div>';
      el.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => go('#/billview/' + b.dataset.bill));
      return;
    }
    el.innerHTML = `<div class="chips">${chipGroup('period', LIST_PERIODS, period)}</div><div id="lg"><div class="spin"></div></div>`;
    wireChips(el, (k, v) => { period = v; ledger(); }); chipsShow(el);
    const ledger = async () => {
      const lg = $('#lg'), [from, to] = periodRange(period);
      try {
        const L = await api('ledger', { id, from, to });
        const amt = r2 => r2.debit ? `<div class="b num due">+${inr2(r2.debit)}</div>` : `<div class="b num adv">−${inr2(r2.credit)}</div>`;
        lg.innerHTML = `<div class="list ledger">
          <div class="row sum"><span class="grow">Opening balance${from ? ' · ' + dmy(from) : ''}</span><span class="num">${inr2(L.opening)}</span></div>
          ${L.rows.map(x => { const slip = x.type === 'payment' && x.id, tag = x.invoice_id && x.type === 'bill' ? `button data-bill="${x.invoice_id}"` : slip ? `button data-slip="${x.id}"` : 'div';
            return `<${tag} class="row"><span class="grow"><div class="t" style="white-space:normal">${esc(x.text)}</div>
            <div class="d">${dago(x.date)}${x.photos ? ` · ${ic('image', 'sm')} ${x.photos}` : ''}${x.ref ? ' · ' + esc(x.ref) : ''}${slip ? ' · tap for the receipt' : ''}${x.asked ? ' · <span class="due">delete requested</span>' : ''}</div></span><span class="amt">${amt(x)}<div class="bal">bal ${inr2(x.balance)}</div></span>${ledgerActs(!L.edit_ok ? '' : slip ? 'pay:' + x.id : x.type === 'paid_at_bill' ? 'bill:' + x.invoice_id : '', slip && L.del_ok, x.id)}</${tag.split(' ')[0]}>`; }).join('')
            || '<div class="row muted">No entries in this period</div>'}
          <div class="row sum"><span class="grow">Bills ${inr2(L.debit)} · Received ${inr2(L.credit)}</span></div>
          <div class="row sum"><span class="grow">Closing balance</span><span class="num ${L.closing > 0.5 ? 'due' : ''}">${inr2(L.closing)}</span></div></div>
          <div class="btns"><button class="btn light" id="stmt">${ic('file')}Statement PDF</button><button class="btn light" id="stslip">${ic('share')}Statement slip</button></div>`;
        $('#stslip').onclick = e => accountSlipSheet('customer', id, from, to, e.currentTarget);
        ledgerDelWire(lg, 'cpay', () => routes.customer(id, 'ledger'));
        lg.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => can('bills.view') && go('#/billview/' + b.dataset.bill));
        lg.querySelectorAll('[data-slip]').forEach(b => b.onclick = async () => {
          busy(b, true);
          try { const res = await api('customer_slip', { id: b.dataset.slip }); busy(b, false); custSlipSheet(res.slip); } catch (e) { busy(b, false); toast(e.message); }
        });
        $('#stmt').onclick = e => openPdf('stmt', +id, from, to, e.currentTarget);
      } catch (e) { showError(lg, e, ledger); }
    };
    ledger();
  };
  pane();
};

/** after(r): what to do once saved (Collect list), else the customer's ledger and the receipt. */
/** upiPay: true = open on UPI with the QR · {amount, from, done} = money a UPI app told us about (payin.js). */
function paymentForm(c, bills, after, upiPay) {
  const open = bills.filter(b => b.due > 0.5);
  const card = sheet(`<h3>Receive payment</h3><p class="muted small" style="margin:-8px 0 14px">${esc(c.name)} · due ${inr2(Math.max(0, c.balance))}</p><form>
    <label class="field"><span>Amount received</span><input name="amount" inputmode="decimal" required placeholder="₹" value="${upiPay && upiPay.amount ? upiPay.amount : c.balance > 0.5 ? c.balance : ''}"></label>${imeiShop() ? '<div id="rcsum" style="margin:-4px 0 12px"></div>' : ''}
    <div class="field"><span>Paid by</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Card', 'Card'], ['Bank', 'Bank'], ['Cheque', 'Cheque']], upiPay ? 'UPI' : 'Cash')}</div>
    <div data-acc></div>
    <div data-upi></div>
    ${open.length ? `<label class="field"><span>Against bill</span><select name="invoice_id"><option value="">On account (no single bill)</option>
      ${open.map(b => `<option value="${b.id}">${esc(b.invoice_no)} · ${dagoT(b.invoice_date)} · due ${inr2(b.due)}</option>`).join('')}</select></label>` : ''}
    <label class="field"><span>Date</span><input name="paid_on" type="date" value="${ymd(new Date())}" max="${ymd(new Date())}" data-nofocus="1"></label>
    <label class="field"><span>Note (optional)</span><input name="note"></label><div data-payph></div>
    <button class="btn" type="submit">Save payment</button></form>`);
  const qrShow = S().upi && !(upiPay && upiPay.amount) ? payQrWire(card, c, !!upiPay) : () => {};   // app 1.78: the QR only when asked for
  wireChips(card, k => { if (k === 'mode') qrShow(); });
  const photos = payPhotos($('[data-payph]', card));
  accWire(card, { dir: 'in', cheque: true });
  sheetForm(card, 'payment', async r => {
    payWaitDel('c' + c.id); if (upiPay && upiPay.done) upiPay.done(); else if ($('[name=mode]', card).value === 'UPI') await payinSaved($('[name=amount]', card).value);
    toast(r.warn || 'Payment saved · balance ' + inr2(r.balance));
    if (after) return after(r);
    await routes.customer(String(c.id), 'ledger');
    if (r.slip) custSlipSheet(r.slip);   // the receipt: old balance, received, balance now (server 1.13+)
  }, () => ({ customer_id: c.id, ...(photos.length ? { photos } : {}) }));
  if (imeiShop()) {   // app 1.79: what is open, what comes in, what is left
    const f = $('form', card), sum = () => { const got = Math.max(0, parseFloat(f.elements.amount.value) || 0); $('#rcsum', card).innerHTML = moneySum([[c.balance < -0.5 ? 'Advance' : 'Old balance', c.balance], ['Received', -got]], c.balance - got); };
    f.addEventListener('input', sum); f.addEventListener('change', sum); sum(); setTimeout(sum, 50);   // a draft fills the form by itself
  }
  if (upiPay && upiPay.amount) { if (upiPay.from) $('[name=note]', card).value = 'UPI from ' + upiPay.from; return; }
  $('form', card).draft = payDraft(card, 'cpay', c);
  if (upiPay) { setChip(card, 'mode', 'UPI'); $('form', card).dispatchEvent(new Event('change')); }   // asked for the QR: an older draft does not change that
  qrShow();
}
/** A wa.me link or a phone number → digits with the country code. */
const waDigits = w => { const d = String(w || '').replace(/^.*wa\.me\//, '').replace(/\?.*$/, '').replace(/\D/g, ''); return d.length === 10 ? '91' + d : d; };
/** The QR as a picture with shop name and amount, for WhatsApp. wa = a wa.me link or a number. */
async function sendPayQr(u, name, wa, keep = false) {
  const img = await loadImg(u.qr); if (!img) return toast('Could not draw the QR');
  const W = 560, { g, font, text, fit, rrect, done } = painter(W, 760), shop = S().shop.name;
  g.fillStyle = '#ffffff'; g.fillRect(0, 0, W, 760); g.fillStyle = accentHex(); g.fillRect(0, 0, W, 8);
  font(700, 28); text(fit(shop, W - 60), W / 2, 62, 'center', '#111827');
  font(400, 18); text('Scan and pay', W / 2, 94, 'center', '#6b7280');
  rrect(80, 116, 400, 400, 18, '#f3f4f6'); g.imageSmoothingEnabled = false; g.drawImage(img, 92, 128, 376, 376); g.imageSmoothingEnabled = true;
  font(800, 44); text(inr2(u.amount), W / 2, 578, 'center', '#111827');
  font(400, 17); text(fit(u.vpa, W - 60), W / 2, 612, 'center', '#374151');
  text('Google Pay · PhonePe · Paytm · BHIM', W / 2, 644, 'center', '#6b7280');
  if (keep) return savePicture(done(672), 'pay-' + Math.round(u.amount) + '.png');
  sharePicture(done(672), 'pay-' + Math.round(u.amount) + '.png', !store.get('qrText', true) ? '' : waText('qr', [['greet', `Dear ${name},`], ['amount', `Please pay ${inr2(u.amount)} to ${shop}.`], ['how', 'Scan this QR in Google Pay, PhonePe or any UPI app. The amount is filled in.'], ['upi', `UPI ID: ${u.vpa}`], ['thanks', 'Thank you.']]), waDigits(wa));
}

// ---------- stock
/** app 1.51: the unit a scanned / typed serial number belongs to, under its product. similar = never entered, only looks the same. */
const snFound = sn => !sn ? '' : `<div class="d snf ${sn.match === 'similar' ? 'sim' : sn.status === 'in_stock' ? 'ok' : 'gone'}">${ic('barcode', 'sm')}<span>${sn.match === 'similar' ? `Not entered yet — similar to S/N ${esc(sn.serial)}` : `S/N ${esc(sn.serial)} · ${esc(sn.text)}`}</span></div>`;
const scanMiss = code => `<div class="card empty">${ic('scan')}<p>No product for “${esc(code.slice(0, 80))}”.</p><p class="small muted">A serial number is found once it was entered on a purchase or a bill.</p></div>`;
/** app 1.65: the product's photo, or its first letters like a customer (no empty picture). */
const itemPic = it => it.thumb ? `<span class="ithumb"><img src="${esc(it.thumb)}" alt="" loading="lazy"></span>` : `<span class="av">${esc(initials(it.name))}</span>`;
routes.stock = async (f) => {
  const main = frame('stock', { title: 'Stock', sub: '' });
  let filter = ['ok', 'low', 'out'].includes(f) ? f : '', q = stockFind || '', scanned = ''; stockFind = '';
  const SORTS = [['', 'Recent first'], ['new', 'Newest added'], ['az', 'A – Z'], ['qty', 'Most stock'], ['least', 'Least stock'], ['price', 'Highest price']];
  if (stockMem && /^#\/item\//.test(route.from || '') && backFrom) { filter = stockMem.filter; q = stockMem.q; }   // back from a product: the same list
  stockMem = null;
  main.innerHTML = `<div id="cnt"></div><div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Product, ${esc(codeWord())}, brand or serial no." value="${esc(q)}">${nativeHas('scanCode') ? `<button type="button" class="scanbtn" id="qscan" aria-label="Scan barcode">${ic('scan')}</button>` : ''}</div>${sortBtn('stock', SORTS)}</div><div id="res"><div class="spin"></div></div>
    ${can('items.create') ? `<button class="fab" id="addp" aria-label="New product">${ic('plus')}</button>` : ''}`;
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('stock', { f: filter, q, sort: sortGet('stock', SORTS) });
      const c = r.counts;
      $('#cnt').innerHTML = `<div class="tiles" style="grid-template-columns:repeat(4,1fr);gap:8px">${[['', 'All', c.total, 'var(--text)'], ['ok', 'In stock', c.ok, 'var(--good)'], ['low', 'Low', c.low, '#b07800'], ['out', 'Out', c.out, 'var(--bad)']]
        .map(([k, l, v, col]) => `<button class="tile" data-f="${k}" style="border:0;text-align:left;${filter === k ? 'box-shadow:0 0 0 2px var(--brand)' : ''}"><div class="l">${l}</div><div class="v" style="font-size:18px;color:${col}">${v}</div></button>`).join('')}</div>`;
      if (can('purchases.orders') && (filter === 'low' || filter === 'out')) $('#cnt').insertAdjacentHTML('beforeend', `<a class="linkrow" href="#/ordersheets/${filter}" style="margin-top:10px">${ic('bill')}Prepare order sheets${ic('back', 'chev')}</a>`);
      $('#cnt').querySelectorAll('[data-f]').forEach(b => b.onclick = () => { filter = b.dataset.f; load(); });
      const st = { ok: ['ok', 'In stock'], low: ['low', 'Low'], out: ['out', 'Out'] };
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map((it, i) => `<button class="row" data-i="${i}">${itemPic(it)}<span class="grow"><div class="t">${esc(it.name)}</div>
        <div class="d">${esc([it.part, it.brand, it.rack ? 'Rack ' + it.rack : ''].filter(Boolean).join(' · '))}</div>${priceLine(it)}${snFound(it.sn)}</span>
        <span class="right"><div class="b num">${qty(it.qty)} <span class="small muted">${esc(it.unit)}</span></div><span class="badge ${st[it.state][0]}">${st[it.state][1]}${it.low_at > 0 ? ' · alert ' + qty(it.low_at) : ''}</span>${it.del_asked ? '<span class="badge out">delete asked</span>' : ''}</span></button>`).join('')}</div>
        ${r.rows.length >= 300 ? '<p class="small muted" style="text-align:center">First 300 shown — search to find more</p>' : ''}` : q && q === scanned ? scanMiss(q) : '<div class="card empty">Nothing here</div>';
      if (q && q !== scanned && !r.rows.some(x => x.sn) && can('items.create') && mkNewWanted(r.rows, q)) { res.insertAdjacentHTML('beforeend', mkNewRow('product', q)); $('[data-mknew]', res).onclick = () => productForm(it => { q = it.name; $('#q').value = it.name; filter = ''; load(); }, q); }
      res.querySelectorAll('[data-i]').forEach(b => b.onclick = () => {
        const it = r.rows[+b.dataset.i];
        if (srv56()) { stockMem = { q, filter }; itemSn = it.sn ? { id: it.id, sn: it.sn } : null; return go('#/item/' + it.id); }
        itemSheet({ ...r.rows[+b.dataset.i], del_ok: !!r.del_ok, del_direct: !!r.del_direct }, load);
      });
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#qscan')) $('#qscan').onclick = async () => { const code = await scanCode(); if (!code) return; q = scanned = code.trim(); $('#q').value = q; filter = ''; load(); };   // app 1.30
  sortWire(main, 'stock', SORTS, load);
  if (f === 'find') setTimeout(() => $('#q') && $('#q').focus(), 250);   // the "Stock" shortcut on the app icon
  if ($('#addp')) $('#addp').onclick = () => productForm(it => { q = it.name; $('#q').value = it.name; filter = ''; load(); });
  load();
};

// ---------- delete = a request: the record stays until the admin reviews it on the website (delete / hide / keep)
// del (from the server): null = this login may not ask; {pending: null | {at, by, reason}}
function delHtml(del, what) {
  if (!del) return '';
  if (del.direct) return `<button class="btn light" data-delnow style="margin-top:14px;color:var(--bad)">${ic('trash')}Delete this ${esc(what)}</button>`
    + (del.pending ? `<p class="small muted" style="margin:6px 2px 0">An older delete request is waiting on the website; deleting here answers it.</p>` : '');
  if (del.pending) return `<div class="card delreq"><div class="locked" style="margin:0 0 10px;color:var(--bad)">${ic('trash')}<span><b>Delete requested</b> ${del.pending.by ? 'by ' + esc(del.pending.by) + ' ' : ''}${del.pending.at ? 'on ' + dmy(del.pending.at.slice(0, 10)) + ' ' : ''}· waiting for review on the website. Nothing has changed yet.</span></div>
    <button class="btn light" data-delcancel>Cancel the request</button></div>`;
  return `<button class="btn light" data-delask style="margin-top:14px;color:var(--bad)">${ic('trash')}Ask to delete this ${esc(what)}</button>`;
}
/** Delete at once (customer / supplier / product / payment; a used one is hidden instead): asks the server what will happen, then does it. */
async function deleteNowSheet(kind, id, what, done) {
  const card = sheet(`<h3>Delete this ${esc(what)}?</h3><div id="dplan"><div class="spin"></div></div>`);
  let plan;
  try { plan = await api('delete_plan', { kind, id }); } catch (err) { $('#dplan', card).innerHTML = `<div class="err">${esc(err.message)}</div>`; return; }
  const can = plan.do === 'delete' || plan.do === 'hide';
  $('#dplan', card).innerHTML = `<p style="margin:-6px 0 12px">${esc(plan.why)}</p>
    ${can ? `<button class="btn danger" id="yes">${ic('trash')}${plan.do === 'hide' ? 'Hide it' : 'Yes, delete'}</button>` : ''}
    <button class="btn light" data-close style="margin-top:8px">Keep it</button>`;
  if (!can) return;
  $('#yes', card).onclick = async e => {
    busy(e.currentTarget, true, plan.do === 'hide' ? 'Hiding…' : 'Deleting…');
    try { const r = await post('delete_now', { kind, id }); await closeSheet(); toast(r.done === 'hidden' ? 'Hidden · old records keep it' : 'Deleted'); done(r); }
    catch (err) { toast(err.message); busy(e.currentTarget, false); }
  };
}
/** 🗑 inside a ledger row (the row itself opens the receipt): data-ldel = payment id. */
const ledgerDel = (on, id) => on ? `<span class="ldel" role="button" tabindex="0" data-ldel="${id}" aria-label="Delete this payment">${ic('trash')}</span>` : '';
/** ✎ and 🗑 of a ledger row. edit = 'pay:ID' (a payment) or 'bill:ID' (paid at billing); '' = may not. */
const ledgerActs = (edit, del, id) => edit || del ? `<span class="lact">${edit ? `<span class="ldel led" role="button" tabindex="0" data-ledit="${edit}" aria-label="Edit this payment">${ic('edit')}</span>` : ''}${ledgerDel(del, id)}</span>` : '';
function ledgerDelWire(root, kind, reload) {
  root.querySelectorAll('[data-ledit]').forEach(b => b.onclick = async e => {   // app 1.60
    e.stopPropagation(); e.preventDefault();
    const [what, id] = b.dataset.ledit.split(':');
    busy(b, true);
    try {
      if (what === 'bill') { const r = await api('bill_paid', { id }); if (r.bill.locked) toast(r.bill.locked); else billPaidForm(r.bill); }
      else { const r = await api(kind === 'cpay' ? 'customer_slip' : 'supplier_slip', { id }), x = r.slip.edit; if (!x || x.locked) toast(x ? x.locked : 'Your login may not change payments. Ask the admin.'); else payEditForm(kind, r.slip); }
    } catch (err) { toast(err.message); }
    busy(b, false);
  });
  root.querySelectorAll('[data-ldel]').forEach(b => b.onclick = e => { e.stopPropagation(); e.preventDefault(); deleteNowSheet(kind, +b.dataset.ldel, 'payment', reload); });
}
function delWire(root, kind, id, what, reload, gone) {
  const ask = $('[data-delask]', root), cancel = $('[data-delcancel]', root), now = $('[data-delnow]', root);
  if (now) now.onclick = () => deleteNowSheet(kind, id, what, gone || reload);
  if (cancel) cancel.onclick = async e => {
    busy(e.currentTarget, true, 'Cancelling…');
    try { await post('delete_request_cancel', { kind, id }); toast('Request cancelled'); reload(); } catch (err) { toast(err.message); busy(e.currentTarget, false); }
  };
  if (ask) ask.onclick = () => {
    const card = sheet(`<h3>Ask to delete this ${esc(what)}?</h3>
      <p style="margin:-6px 0 12px">Nothing changes now. The admin reviews it on the website: deletes it, or hides it when it is already used on bills or payments, or keeps it.</p>
      <label class="field"><span>Reason (optional)</span><input name="reason" maxlength="250" placeholder="Entered twice, wrong entry…"></label>
      <button class="btn danger" id="yes">${ic('trash')}Send delete request</button><button class="btn light" data-close style="margin-top:8px">Keep it</button>`);
    $('#yes', card).onclick = async e => {
      busy(e.currentTarget, true, 'Sending…');
      try { await post('delete_request', { kind, id, reason: $('[name=reason]', card).value.trim() }); await closeSheet(); toast('Delete request sent · confirm it on the website'); reload(); }
      catch (err) { toast(err.message); busy(e.currentTarget, false); }
    };
  };
}

function itemSheet(it, reload) {
  const card = sheet(`<h3>${esc(it.name)}</h3>
    ${it.photo ? `<img class="iphoto" id="iphoto" src="${esc(it.photo)}" alt="Photo of ${esc(it.name)}">` : ''}
    ${snFound(it.sn)}
    <div class="kv"><span>${esc(W('code'))}</span><span>${esc(it.part || '—')}</span></div>
    ${it.brand ? `<div class="kv"><span>Brand</span><span>${esc(it.brand)}</span></div>` : ''}
    <div class="kv"><span>In stock</span><span class="b">${qty(it.qty)} ${esc(it.unit)}</span></div>
    <div class="kv"><span>Selling price (with GST)</span><span>${inr2(it.price)}</span></div>
    ${it.cost !== null && it.cost !== undefined ? `<div class="kv"><span>Purchase price (with GST)</span><span>${inr2(it.cost)}</span></div>` : ''}
    ${it.dealer > 0 ? `<div class="kv"><span>${esc(W('dealer_price'))}</span><span>${inr2(it.dealer)}</span></div>` : ''}
    ${it.mrp > 0 ? `<div class="kv"><span>MRP</span><span>${inr2(it.mrp)}</span></div>` : ''}
    ${it.rack ? `<div class="kv"><span>Rack</span><span>${esc(it.rack)}</span></div>` : ''}
    ${can('items.edit') ? `<button class="btn light" id="pedit" style="margin-top:12px">${ic('edit')}Edit product · name, brand, GST, prices</button>` : ''}
    ${can('items.create') ? `<button class="btn light" id="pclone2" style="margin-top:8px">${ic('copy')}Copy as new product</button>` : ''}
    <button class="btn light" id="pbar" style="margin-top:8px">${ic('barcode')}Barcode label</button>
    ${can('items.adjust') ? `<form id="adj" style="margin-top:16px"><div class="field"><span>Change stock</span>${chipGroup('mode', [['in', 'Add +'], ['out', 'Remove −'], ['set', 'Set count']], 'in')}</div>
      <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" required data-nofocus="1"></label>
      <label class="field"><span>Reason (optional)</span><input name="note" placeholder="Damaged, counted again…"></label>
      <button class="btn" type="submit">Update stock</button></form>` : ''}
    ${can('items.edit') ? `<form id="prc" style="margin-top:16px"><div style="display:grid;grid-template-columns:${it.cost != null ? '1fr 1fr' : '1fr'};gap:10px">
        <label class="field"><span>Selling price${gstOn() ? ' (with GST)' : ''}</span><input name="sale" inputmode="decimal" data-calc value="${it.price}" required data-nofocus="1"></label>
        ${it.cost != null ? `<label class="field"><span>Purchase price (with GST)</span><input name="purchase" inputmode="decimal" data-calc value="${it.cost}" data-nofocus="1"></label>` : ''}</div>
      <button class="btn light" type="submit">${ic('edit')}Save prices</button></form>` : ''}
    ${can('items.edit') ? `<form id="lvl" style="margin-top:16px"><label class="field"><span>Alert me when stock falls to</span><input name="level" inputmode="decimal" value="${qty(it.low_at)}" data-nofocus="1"></label>
      <button class="btn light" type="submit">Save alert level</button></form>` : ''}
    ${it.del_ok ? delHtml({ pending: it.del_asked ? {} : null, direct: !!it.del_direct }, 'product') : ''}`);
  wireChips(card);
  delWire(card, 'item', it.id, 'product', async () => { await closeSheet(); reload(); });
  if ($('#iphoto', card)) $('#iphoto', card).onclick = () => sheet(`<h3>${esc(it.name)}</h3><img class="pic" src="${esc(it.photo)}" alt="Photo">`);
  if ($('#pedit', card)) $('#pedit', card).onclick = async () => { await closeSheet(); productForm(() => reload(), '', it.id); };
  if ($('#pclone2', card)) $('#pclone2', card).onclick = async () => { await closeSheet(); productForm(() => reload(), '', 0, it.id); };
  $('#pbar', card).onclick = async () => { await closeSheet(); barcodeSheet(it); };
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
  if (!can('purchases.view') && !can('suppliers.view') && can('purchases.orders')) return routes.ordersheets();   // this login only orders
  const main = frame('purchases', { title: 'Purchases', sub: 'Suppliers' });
  const SORTS = [['recent', 'Recent first'], ['new', 'Newest added'], ['due', 'We owe most'], ['most', 'Most bought'], ['az', 'A – Z']];
  let sort = sortGet('suppliers', SORTS), q = '', seq = 0;
  const byDate = can('purchases.view') ? 'Purchase date' : '';   // app 1.69.1: dates chosen on the sort button = the purchase bills of those days
  const newBtns = (can('purchases.create') || can('suppliers.create')) ? `<div class="newbill">
      ${can('purchases.create') ? `<a class="nb gst" href="#/buy">${ic('truck')}<b>New purchase</b><span>Supplier bill · stock in</span></a>` : ''}
      ${can('suppliers.create') ? `<button class="nb cash" id="nsup" style="border:0;text-align:left">${ic('users')}<b>New supplier</b><span>Name, phone, GSTIN</span></button>` : ''}
      ${aiScan() ? `<button class="nb scan" id="scanb" style="border:0;text-align:left">${ic('spark')}<b>Scan bill</b><span>Photo / PDF · AI fills it in</span></button>` : ''}</div>` : '';
  main.innerHTML = `${newBtns}${draftsCard([...(can('purchases.create') ? ['buy'] : []), ...(can('suppliers.pay') ? ['spay'] : []), ...(can('purchases.orders') ? ['osheet'] : [])])}${can('purchases.orders') ? `<a class="linkrow" href="#/ordersheets">${ic('bill')}Order sheets${ic('back', 'chev')}</a>` : ''}${can('purchases.returns_view') ? `<a class="linkrow" href="#/returns/purchase">${ic('undo')}Purchase returns${ic('back', 'chev')}</a>` : ''}<div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Supplier name, phone or GSTIN"></div>${sortBtn('suppliers', SORTS, byDate)}</div><div id="res"><div class="spin"></div></div>`;
  sortWire(main, 'suppliers', SORTS, () => { sort = sortGet('suppliers', SORTS); load(); }, byDate);
  draftsWire(main, () => routes.purchases());
  const load = async () => {
    const res = $('#res'), my = ++seq, [from, to] = byDate ? listRange('suppliers') : ['', ''];
    try {
      if (from) {
        const L = (await api('purchases', { q, sort, from, to })).rows; if (my !== seq || !res.isConnected) return;
        res.innerHTML = listSum(L, 'purchases') + (L.length ? `<div class="list">${L.map(b => `<a class="row" href="#/purchase/${b.id}"><span class="av">${esc(initials(b.supplier))}</span>
          <span class="grow"><div class="t" translate="no">${esc(b.supplier)}</div><div class="d">${b.no ? esc(b.no) + ' · ' : ''}${dago(b.date)}</div></span><span class="right"><div class="b num">${inr2(b.total)}</div>${b.due > 0.5 ? `<div class="d num due">${inr2(b.due)} to pay</div>` : b.due !== undefined ? '<div class="d">paid</div>' : ''}</span></a>`).join('')}</div>` : `<div class="card empty">${q ? 'Nothing found' : 'No purchases on these dates'}</div>`);
        return;
      }
      const r = await api('suppliers', { q, sort }); if (my !== seq || !res.isConnected) return;
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(s => `<a class="row" href="#/supplier/${s.id}"><span class="av">${esc(initials(s.name))}</span>
        <span class="grow"><div class="t">${esc(s.name)}</div><div class="d">${s.bills} bill${s.bills === 1 ? '' : 's'} · ${inr(s.purchased)}${s.last_bill ? '<br><span>last</span> ' + dago(s.last_bill) : ''}</div></span>
        <span class="right"><div class="b num ${s.balance > 0.5 ? 'due' : 'muted'}">${s.balance > 0.5 ? inr(s.balance) : '—'}</div><div class="d">${s.balance > 0.5 ? 'to pay' : 'settled'}</div>${dueDays(s)}</span></a>`).join('')}</div>`
        : '<div class="card empty">No suppliers found</div>';
      if (q && can('suppliers.create') && mkNewWanted(r.rows, q)) { res.insertAdjacentHTML('beforeend', mkNewRow('supplier', q)); $('[data-mknew]', res).onclick = () => supplierForm(x => { toast('Supplier added'); go('#/supplier/' + x.id); }, q); }
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#nsup')) $('#nsup').onclick = () => supplierForm(r => { toast('Supplier added'); go('#/supplier/' + r.id); });
  if ($('#scanb')) $('#scanb').onclick = scanBill;
  load();
};

// ---------- app 1.49: order sheets — low / sold-out products by supplier, how much to order, one PDF per supplier
const OS_SHOW = [['', 'All'], ['low', 'Running low'], ['out', 'Out of stock']];
const OS_SORT = [['last-desc', 'Last sold: newest first'], ['last-asc', 'Last sold: oldest first'], ['sold-desc', 'Sold 30 days: most first'], ['sold-asc', 'Sold 30 days: least first'], ['stock-asc', 'In stock: lowest first'], ['stock-desc', 'In stock: highest first']];
const PO_STATE = { open: ['ed', 'Open'], partial: ['low', 'Part received'], received: ['ok', 'Received'], cancelled: ['out', 'Cancelled'] };
let osShow = '';   // All / Low / Out, kept from the supplier list to the products
routes.ordersheets = async f => {
  if (f === 'low' || f === 'out') osShow = f;
  const main = frame('purchases', { back: true, title: 'Order sheets', sub: 'Low and sold-out products' });
  let r; try { r = await api('os_suppliers'); } catch (e) { return showError(main, e, () => routes.ordersheets()); }
  let q = '';
  main.innerHTML = `<a class="linkrow" href="#/orders">${ic('truck')}Orders made${ic('back', 'chev')}</a>${draftsCard(['osheet'])}
    <div class="search">${ic('search')}<input id="q" type="search" placeholder="Search suppliers…"></div>
    <div class="chips">${chipGroup('show', OS_SHOW, osShow)}</div><div id="res"></div>
    <button class="btn light" id="osany" style="margin-top:10px">${ic('plus')}Order from another supplier</button>`;
  draftsWire(main, () => routes.ordersheets());
  const draw = () => {
    const n = x => osShow === 'low' ? x.low : osShow === 'out' ? x.out : x.low + x.out;
    const rows = r.rows.filter(x => n(x) && (!q || x.name.toLowerCase().includes(q)));
    $('#res').innerHTML = rows.length ? `<div class="list">${rows.map(x => `<a class="row" href="#/ordersheet/${x.id}"><span class="av">${x.id ? esc(initials(x.name)) : '?'}</span>
      <span class="grow"><div class="t">${x.id ? `<span translate="no">${esc(x.name)}</span>` : 'No supplier yet'}</div><div class="d">${[x.out ? `<span class="due">${x.out} out of stock</span>` : '', x.low ? `${x.low} low` : ''].filter(Boolean).join(' · ')}</div></span>
      <span class="chev">›</span></a>`).join('')}</div>` : `<div class="card empty">${q ? 'No supplier found' : 'Nothing to reorder'}</div>`;
  };
  wireChips(main, (k, v) => { osShow = v; draw(); });
  $('#q').oninput = debounce(e => { q = e.target.value.trim().toLowerCase(); draw(); });
  $('#osany').onclick = () => osPickSupplier(r.suppliers, x => go('#/ordersheet/' + x.id));
  draw();
};
/** Choose the supplier to order from: onPick({id, name}) */
function osPickSupplier(list, onPick) {
  const card = sheet(`<h3>Order from</h3><div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="sq" type="search" placeholder="Search suppliers…"></div><div id="sr"></div>`);
  const draw = q => {
    const rows = list.filter(x => !q || x.name.toLowerCase().includes(q)).slice(0, 80);
    $('#sr', card).innerHTML = rows.length ? `<div class="list flat">${rows.map(x => `<button class="row" data-i="${x.id}"><span class="av">${esc(initials(x.name))}</span><span class="grow"><div class="t" translate="no">${esc(x.name)}</div></span></button>`).join('')}</div>` : '<div class="empty">No supplier found</div>';
    card.querySelectorAll('[data-i]').forEach(b => b.onclick = async () => { await closeSheet(); onPick(list.find(x => x.id === +b.dataset.i)); });
  };
  $('#sq', card).oninput = e => draw(e.target.value.trim().toLowerCase());
  draw('');
}
routes.ordersheet = async id => {
  const sid = +id || 0, did = 'osheet' + sid, main = frame('purchases', { back: true, title: 'Order sheet', sub: '' });
  let r; try { r = await api('os_items', { supplier_id: sid }); } catch (e) { return showError(main, e, () => routes.ordersheet(id)); }
  const rows = r.rows, picks = new Map(), was = draftGet(did);   // picks: product id → quantity
  if (was) was.lines.forEach(l => { picks.set(l.id, l.qty); if (!rows.some(x => x.id === l.id)) rows.push({ ...l.it, added: true }); });
  let q = '', sort = store.get('osSort', 'last-desc'), unsure = !!(was && was.unsure), done = false;
  const keep = () => {
    if (done) return;
    if (!picks.size) { draftDel(did); return; }
    draftPut(did, 'osheet', { sup: r.supplier, unsure, lines: [...picks].map(([pid, n]) => ({ id: pid, qty: n, it: rows.find(x => x.id === pid) })) });
  };
  main.innerHTML = `<div class="card os-head"><b translate="no">${r.supplier.id ? esc(r.supplier.name) : ''}</b>${r.supplier.id ? '' : '<b>No supplier yet</b>'}<div class="small muted">Tick the products and set how much to order.</div></div>${draftUnsure(was)}
    <div class="search">${ic('search')}<input id="q" type="search" placeholder="Search in the list…"></div>
    <div class="chips">${chipGroup('show', OS_SHOW, osShow)}</div>
    <div class="os-tools"><select id="osort" aria-label="Sort by">${OS_SORT.map(([k, l]) => `<option value="${k}" ${k === sort ? 'selected' : ''}>${l}</option>`).join('')}</select><button class="btn light" id="osall">Select all</button></div>
    <div id="res"></div><button class="addrow" id="osadd">${ic('plus')}Add another product</button>
    <div class="os-bar"><button class="btn" id="osgo" disabled>${ic('bill')}<span>Make order sheet</span></button></div>`;
  const state = x => x.stock <= 0 ? 'out' : 'low';
  const seen = () => {
    const [key, dir] = sort.split('-'), up = dir === 'asc' ? 1 : -1, w = q.split(/\s+/).filter(Boolean);
    return rows.filter(x => picks.has(x.id) || ((!osShow || (!x.added && state(x) === osShow)) && w.every(t => (x.name + ' ' + (x.part || '') + ' ' + (x.brand || '')).toLowerCase().includes(t))))
      .sort((a, b) => { const x = a[key] ?? '', y = b[key] ?? ''; if (x === '' || y === '') return (x === '') - (y === ''); return up * (key === 'last' ? (x < y ? -1 : x > y ? 1 : 0) : x - y); });
  };
  const bar = () => {
    $('#osgo').disabled = !picks.size; $('#osgo span').textContent = picks.size ? `Make order sheet (${picks.size})` : 'Make order sheet';
    const v = seen(); $('#osall').textContent = v.length && v.every(x => picks.has(x.id)) ? 'Select none' : 'Select all';
  };
  const draw = () => {
    const v = seen();
    $('#res').innerHTML = v.length ? `<div class="list">${v.map(x => `<div class="row os-row${picks.has(x.id) ? ' on' : ''}" data-id="${x.id}"><label class="os-pick"><input type="checkbox" ${picks.has(x.id) ? 'checked' : ''}>
      <span class="grow"><span class="os-name" translate="no">${esc(x.name)}</span><span class="d" translate="no">${esc([x.part, x.brand].filter(Boolean).join(' · '))}</span>
      <span class="d"><span class="${x.stock <= 0 ? 'due' : ''}">${qty(x.stock)} ${esc(x.unit || '')} in stock</span>${x.sold > 0 ? ` · ${qty(x.sold)} sold in 30 days` : ''}</span>
      <span class="d">${[x.last ? '<span>Last sold</span> ' + dago(x.last) : '', x.on_order > 0 ? `<b>${qty(x.on_order)} on order</b>` : '', x.rate != null ? 'Rate ' + inr2(wGst(x.rate, x.gst)) + (x.gst ? ' with GST' : '') : ''].filter(Boolean).join(' · ')}</span></span></label>
      <span class="os-qty"><button type="button" data-d="-1" aria-label="Less">${ic('minus')}</button><input inputmode="decimal" aria-label="Quantity" value="${qty(picks.get(x.id) ?? x.suggest)}"><button type="button" data-d="1" aria-label="More">${ic('plus')}</button></span></div>`).join('')}</div>`
      : '<div class="card empty">Nothing here</div>';
    bar();
  };
  const num = v => parseFloat(String(v).replace(/,/g, '')) || 0;
  const setPick = (row, on, n) => {   // without drawing again: the list must not move under the finger
    const pid = +row.dataset.id, box = $('.os-pick input', row);
    on ? picks.set(pid, n) : picks.delete(pid);
    box.checked = on; row.classList.toggle('on', on); bar(); keep();
  };
  $('#res').addEventListener('change', e => { if (!e.target.matches('.os-pick input')) return; const row = e.target.closest('.os-row'), f = $('.os-qty input', row); if (e.target.checked && num(f.value) <= 0) f.value = 1; setPick(row, e.target.checked, num(f.value)); });
  $('#res').addEventListener('input', e => { if (!e.target.matches('.os-qty input')) return; const n = num(e.target.value); setPick(e.target.closest('.os-row'), n > 0, n); });
  $('#res').addEventListener('click', e => {
    const b = e.target.closest('[data-d]'); if (!b) return;
    const row = b.closest('.os-row'), f = $('.os-qty input', row), n = Math.max(0, num(f.value) + (picks.has(+row.dataset.id) ? +b.dataset.d : 0));   // the first tap takes the suggested quantity
    f.value = qty(n); setPick(row, n > 0, n);
  });
  wireChips(main, (k, v) => { osShow = v; draw(); });
  $('#q').oninput = debounce(e => { q = e.target.value.trim().toLowerCase(); draw(); });
  $('#osort').onchange = e => { sort = e.target.value; store.set('osSort', sort); draw(); };
  $('#osall').onclick = () => { const v = seen(), all = v.every(x => picks.has(x.id)); v.forEach(x => all ? picks.delete(x.id) : picks.has(x.id) || picks.set(x.id, x.suggest)); draw(); keep(); };
  $('#osadd').onclick = () => {
    const card = sheet(`<h3>Add product</h3><div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="pq" type="search" placeholder="Product, ${esc(codeWord())}, brand or barcode"></div><div id="pr"><div class="spin"></div></div><button class="btn" data-close style="margin-top:12px">Done</button>`);
    const load = async t => {
      const el = $('#pr', card);
      try {
        const x = await api('purchase_items', { q: t });
        el.innerHTML = x.rows.length ? `<div class="list flat">${x.rows.map((it, i) => `<button class="row" data-i="${i}"><span class="grow"><div class="t" translate="no">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))} · ${qty(it.qty)} ${esc(it.unit || '')} in stock</div>${priceLine(it)}</span>${picks.has(it.id) ? ic('check') : ''}</button>`).join('')}</div>` : '<div class="empty">No product found</div>';
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = () => {
          const it = x.rows[+b.dataset.i];
          if (!rows.some(y => y.id === it.id)) rows.push({ id: it.id, name: it.name, part: it.part, brand: it.brand, unit: it.unit, stock: it.qty, sold: '', last: '', on_order: 0, suggest: 1, rate: it.rate, gst: it.gst, added: true });
          if (!picks.has(it.id)) { picks.set(it.id, rows.find(y => y.id === it.id).suggest); b.insertAdjacentHTML('beforeend', ic('check')); }
          draw(); keep();
        });
      } catch (e) { showError(el, e, () => load(t)); }
    };
    $('#pq', card).oninput = debounce(e => load(e.target.value.trim()));
    load('');
  };
  const save = async (supplier, order, btn) => {
    busy(btn, true, 'Saving…'); unsure = true; keep();
    try {
      const x = await post('os_save', { supplier_id: supplier, order_id: order, lines: [...picks].map(([pid, n]) => ({ id: pid, qty: n })) });
      done = true; draftDel(did); await closeSheet(); toast('Order sheet made'); stack = stack.filter(h => h !== '#/ordersheet/' + id); go('#/order/' + x.id);
    } catch (e) { if (e.status) { unsure = false; keep(); } toast(e.message); busy(btn, false); }
  };
  $('#osgo').onclick = e => {
    const btn = e.currentTarget;
    if (!sid) return osPickSupplier(r.suppliers, x => save(x.id, 0, btn));
    if (!r.open.length) return save(sid, 0, btn);
    const card = sheet(`<h3>Make order sheet</h3><div class="list flat"><button class="row" data-o="0">${ic('plus')}<span class="grow"><div class="t">New order sheet</div></span></button>
      ${r.open.map(o => `<button class="row" data-o="${o.id}">${ic('bill')}<span class="grow"><div class="t">Add to ${esc(o.no)}</div><div class="d">${dmy(o.date)}</div></span></button>`).join('')}</div>`);
    card.querySelectorAll('[data-o]').forEach(b => b.onclick = async () => { const o = +b.dataset.o; await closeSheet(); save(sid, o, btn); });
  };
  draw();
};
routes.orders = async () => {
  const main = frame('purchases', { back: true, title: 'Orders', sub: 'Order sheets made' });
  let r; try { r = await api('orders'); } catch (e) { return showError(main, e, () => routes.orders()); }
  main.innerHTML = `<a class="linkrow" href="#/ordersheets">${ic('plus')}Prepare order sheets${ic('back', 'chev')}</a>` + (r.rows.length ? `<div class="list">${r.rows.map(o => `<a class="row" href="#/order/${o.id}"><span class="grow"><div class="t" translate="no">${esc(o.sup)}</div>
    <div class="d">${esc(o.no)} · ${dago(o.date)} · ${o.n} item${o.n === 1 ? '' : 's'}</div></span><span class="right">${o.total != null ? `<div class="b num">${inr2(o.total)}</div>` : ''}<span class="badge ${PO_STATE[o.status][0]}">${PO_STATE[o.status][1]}</span></span></a>`).join('')}</div>` : '<div class="card empty">No orders yet</div>');
};
routes.order = async id => {
  const main = frame('purchases', { back: true, title: 'Order', sub: '' });
  let o; try { o = (await api('order', { id })).order; } catch (e) { return showError(main, e, () => routes.order(id)); }
  main.innerHTML = `<div class="card"><div class="os-top"><h2 translate="no">${esc(o.sup.name)}</h2><span class="badge ${PO_STATE[o.status][0]}">${PO_STATE[o.status][1]}</span></div>
      <div class="small muted">${esc(o.no)} · ${dmy(o.date)}</div>${o.by ? `<div class="small muted">Deliver by ${dmy(o.by)}</div>` : ''}${o.notes ? `<p class="small" style="margin:8px 0 0">${esc(o.notes)}</p>` : ''}
      ${o.status === 'cancelled' ? '' : `<button class="btn" id="osend" style="margin-top:12px">${ic('share')}Send PDF</button>${o.total != null ? `<button class="btn light" id="osendr" style="margin-top:8px">${ic('share')}Send PDF with rates</button>` : ''}`}</div>
    <div class="list">${o.lines.map(l => `<div class="row"><span class="grow"><span class="os-name" translate="no">${esc(l.name)}</span><div class="d">${esc([l.part, l.rate != null ? 'Rate ' + inr2(wGst(l.rate, l.gst)) + (l.gst ? ' with GST' : '') : ''].filter(Boolean).join(' · '))}</div></span>
      <span class="right"><div class="b num">${qty(l.qty)} <span class="small muted">${esc(l.unit)}</span></div>${l.got > 0 ? `<div class="d">${qty(l.got)} received</div>` : ''}</span></div>`).join('')}</div>
    ${o.total != null ? `<div class="card btot" style="margin-top:12px"><div class="kv total"><span>Order value</span><b class="num">${inr2(o.total)}</b></div></div>` : ''}`;
  const send = async (rates, btn) => {
    busy(btn, true, 'Preparing…');
    try {
      const x = await post('order_share', { id: o.id, rates });
      if (nativeHas('sharePdf')) { window.BilloraNative.sharePdf(x.url, x.file, x.text, x.phone || ''); toast('Opening share…'); }
      else if (navigator.share) { try { await navigator.share({ text: x.text, url: x.url }); } catch (e) { } }
      else window.open(x.url, '_system');
    } catch (e) { toast(e.message); }
    setTimeout(() => busy(btn, false), 1200);
  };
  if ($('#osend')) $('#osend').onclick = e => send(0, e.currentTarget);
  if ($('#osendr')) $('#osendr').onclick = e => send(1, e.currentTarget);
};

// ---------- app 1.49: Roles & privileges — what each role may do, on the website and in the app
routes.roles = async () => {
  const main = frame('settings', { back: true, title: 'Roles & privileges', sub: '' });
  let r; try { r = await api('roles'); } catch (e) { return showError(main, e, () => routes.roles()); }
  main.innerHTML = `<div class="list">${r.rows.map(x => `<a class="row" href="#/role/${x.id}">${ic('lock')}<span class="grow"><div class="t">${esc(x.name)}</div><div class="d">${x.users} user${x.users === 1 ? '' : 's'}${x.route ? ' · Route collection' : ''}</div></span><span class="chev">›</span></a>`).join('')}</div>
    <p class="small muted">New roles are made on the website: Settings → Roles.</p>`;
};
routes.role = async id => {
  const main = frame('settings', { back: true, title: 'Roles & privileges', sub: '' });
  let r; try { r = await api('role', { id }); } catch (e) { return showError(main, e, () => routes.role(id)); }
  const two = r.app_ready, box = (p, side) => `<span class="rl-sw">${side === 'app' && p.app === null ? '' : `<input type="checkbox" data-side="${side}" aria-label="${esc(p.label)} — ${side === 'app' ? 'App' : 'Website'}" ${p[side] ? 'checked' : ''} ${p.lock || (side === 'app' && !p.web) ? 'disabled' : ''}>`}</span>`;
  main.innerHTML = `<div class="card"><b>${esc(r.role.name)}</b><div class="small muted">${r.role.route ? 'A route collection role: everything outside its work is always off.' : 'Each change is saved at once.'}</div>
      ${two ? '<div class="small muted">App off: not in the app, still on the website. Website off: off in both.</div>' : '<div class="small muted">Separate App switches come with the next database update of the website.</div>'}</div>
    <div class="search">${ic('search')}<input id="q" type="search" placeholder="Find a privilege…"></div>
    <div id="rl">${r.modules.map(m => `<section><div class="rl-h"><span class="mgroup">${esc(m.label)}</span><span>Website</span>${two ? '<span>App</span>' : ''}</div><div class="list">${m.perms.map(p => `<div class="row rl-row" data-p="${esc(p.perm)}" data-n="${esc((m.label + ' ' + p.label + ' ' + p.desc).toLowerCase())}">
      <span class="grow"><b>${esc(p.label)}</b>${p.lock ? `<small>${p.lock === 'on' ? 'Always on for this role' : 'Always off for route collection'}</small>` : p.desc ? `<small>${esc(p.desc)}</small>` : ''}</span>${box(p, 'web')}${two ? box(p, 'app') : ''}</div>`).join('')}</div></section>`).join('')}</div>`;
  $('#q').oninput = debounce(e => {
    const q = e.target.value.trim().toLowerCase();
    main.querySelectorAll('#rl section').forEach(sec => { let any = false; sec.querySelectorAll('.rl-row').forEach(x => { x.hidden = !!q && !x.dataset.n.includes(q); any = any || !x.hidden; }); sec.hidden = !any; });
  });
  $('#rl').addEventListener('change', async e => {
    const b = e.target, row = b.closest('.rl-row'), on = b.checked, app = row.querySelector('[data-side="app"]');
    b.disabled = true;
    try { await post('role_set', { id: r.role.id, perms: [row.dataset.p], side: b.dataset.side, on: on ? 1 : 0 }); toast('Saved'); if (b.dataset.side === 'web' && app) app.disabled = !on; }
    catch (err) { b.checked = !on; toast(err.message); }
    b.disabled = false;
    refreshMe();   // it may be this login's own role
  });
};

/** New supplier (name, phone, GSTIN, address, old dues) — or, with s, edit that supplier (1.36). onSaved({id, name}) */
function supplierForm(onSaved, name = '', s = null) {
  const card = sheet(`<h3>${s ? 'Edit supplier' : 'New supplier'}</h3>${s ? '' : photoFillHtml('supplier') + contactBtn()}<form>
    ${s ? `<input type="hidden" name="id" value="${s.id}">` : ''}
    <label class="field"><span>Name</span><input name="name" required value="${esc(s?.name || name)}"></label>
    <label class="field"><span>Phone</span><input name="phone" inputmode="tel" value="${esc(s?.phone || '')}"></label><div class="dup" id="dup" hidden></div>
    <label class="field"><span>GSTIN (optional)</span><input name="gstin" autocapitalize="characters" value="${esc(s?.gstin || '')}"></label>
    <label class="field"><span>Address (optional)</span><textarea name="address" rows="2">${esc(s?.address || '')}</textarea></label>
    ${s ? '' : `<label class="field"><span>Opening balance (what we owe them from before)</span><input name="opening_balance" inputmode="decimal" placeholder="0"></label>`}
    <button class="btn" type="submit">Save supplier</button></form>`);
  contactTools(card, 'supplier', s ? s.id : 0);
  photoFillWire(card, 'supplier', r => {
    const f = $('form', card);
    setField(f, 'name', r.name); setField(f, 'phone', r.phone); setField(f, 'gstin', r.gstin);
    setField(f, 'address', [r.address, r.phone2 ? 'Ph: ' + r.phone2 : '', r.email].filter(Boolean).join(', '));
    f.phone.dispatchEvent(new Event('input'));   // the "already there?" check
  });
  sheetForm(card, 'supplier_save', onSaved);
}

// ---------- phone contacts → New customer / New supplier (read on the phone only; just the picked name and number are saved)
/** 10-digit Indian mobile from any written form (+91 98400 12345, 098400-12345 …); other numbers come back as digits. */
const phone10 = p => { let d = String(p || '').replace(/\D+/g, ''); if (d.length === 12 && d.startsWith('91')) d = d.slice(2); else if (d.length === 11 && d[0] === '0') d = d.slice(1); return d; };
const contactsOk = () => nativeHas('contacts') || !!(navigator.contacts && navigator.contacts.select);
const contactBtn = () => contactsOk() ? `<button type="button" class="btn light ctbtn" id="fromct">${ic('users')}Pick from contacts</button><div id="ctp" hidden></div>` : '';
let contactsNext = null;
window.contactsState = ok => {
  const f = contactsNext; contactsNext = null;
  if (ok) { if (f) f(); } else toast('Contacts permission was refused — allow it in the phone settings: Apps → Billora → Permissions.');
};
/** In a customer / supplier sheet: the contact search (fills name + phone) and the warning when the number is already saved. */
function contactTools(card, kind, selfId) {
  const form = $('form', card), fld = n => $(`[name="${n}"]`, form), dup = $('#dup', card), panel = $('#ctp', card), btn = $('#fromct', card);
  const other = kind === 'customer' ? 'supplier' : 'customer';
  const check = debounce(async () => {
    const ph = phone10(fld('phone').value);
    if (ph.length !== 10) { dup.hidden = true; return; }
    let r; try { r = await api('phone_check', { phone: ph }); } catch (e) { return; }
    if (phone10(fld('phone').value) !== ph) return;   // changed while asking
    const same = r[kind + 's'].filter(x => x.id !== selfId), oth = r[other + 's'];
    dup.innerHTML = same.map(x => `<div class="dupl">${ic('alert')}<span class="grow">Already a ${kind}: <b>${esc(x.name)}</b></span>
        <button type="button" class="btn light" data-open="${x.id}">Open</button></div>`).join('')
      + oth.map(x => `<div class="dupl info">${ic('users')}<span class="grow">Same number as your ${other} <b>${esc(x.name)}</b></span></div>`).join('');
    dup.hidden = !same.length && !oth.length;
    dup.querySelectorAll('[data-open]').forEach(b => b.onclick = async () => { await closeSheet(); go('#/' + kind + '/' + b.dataset.open); });
  }, 400);
  fld('phone').addEventListener('input', check);
  if (!btn) return;
  const show = on => { form.hidden = on; panel.hidden = !on; btn.hidden = on; };
  const pick = (n, p) => {
    show(false);
    if (n) fld('name').value = n.trim();
    const d = phone10(p); fld('phone').value = d.length === 10 ? d : String(p || '').trim();
    check();
  };
  const open = async () => {
    if (!nativeHas('contacts')) {   // phone browser: its own one-contact picker
      try { const [x] = await navigator.contacts.select(['name', 'tel'], { multiple: false }); if (x) pick((x.name || [])[0] || '', (x.tel || [])[0] || ''); } catch (e) { /* closed */ }
      return;
    }
    if (!window.BilloraNative.contactsAllowed()) { contactsNext = open; window.BilloraNative.askContacts(); return; }
    let list = [];
    try { list = JSON.parse(window.BilloraNative.contacts()); } catch (e) { /* none */ }
    const seen = new Set();   // the same name + number saved twice shows once
    list = list.filter(([n, p]) => { const k = n + '|' + phone10(p); if (seen.has(k)) return false; seen.add(k); return true; });
    panel.innerHTML = `<div class="search">${ic('search')}<input id="ctq" type="search" placeholder="Search ${list.length} contacts · name or number"></div>
      <div id="ctl"></div><button type="button" class="btn light" id="ctback" style="width:100%">${ic('back')}Back to the form</button>`;
    show(true);
    const q = $('#ctq', panel), outEl = $('#ctl', panel);
    const draw = () => {
      const t = q.value.trim().toLowerCase(), d = t.replace(/\D+/g, '');
      const rows = list.filter(([n, p]) => !t || n.toLowerCase().includes(t) || (d.length >= 3 && p.replace(/\D+/g, '').includes(d))).slice(0, 80);
      outEl.innerHTML = rows.length ? `<div class="list ctl">${rows.map(([n, p], i) => `<button type="button" class="row" data-i="${i}"><span class="av">${esc(initials(n || '#'))}</span>
          <span class="grow"><div class="t">${esc(n || p)}</div><div class="d">${esc(p)}</div></span></button>`).join('')}</div>
          ${rows.length >= 80 ? '<p class="small muted" style="text-align:center">Type more of the name to find others</p>' : ''}`
        : `<div class="card empty">${list.length ? 'No contact matches' : 'No contacts with a phone number'}</div>`;
      outEl.querySelectorAll('[data-i]').forEach(b => b.onclick = () => { const [n, p] = rows[+b.dataset.i]; pick(n, p); });
    };
    q.oninput = debounce(draw, 150); draw(); setTimeout(() => q.focus(), 200);
    $('#ctback', panel).onclick = () => show(false);
  };
  btn.onclick = open;
}

/** New product (editId 0): name, brand, category, unit, GST, prices with GST, opening stock. onSaved(item)
 *  Edit product (editId): the same fields without opening stock (stock changes go through "Change stock"), plus rack. */
/** New / Edit product. cloneId: "Copy as new product" — the form starts filled from that product (not its code, barcode or stock). */
async function productForm(onSaved, name = '', editId = 0, cloneId = 0) {
  const pre = name && typeof name === 'object' ? name : null;   // app 1.70.1: from a purchase line — name, HSN, GST, purchase price (with GST), part no.
  if (pre) name = pre.name || '';
  const card = sheet(`<h3>${editId ? 'Edit product' : cloneId ? 'Copy as new product' : 'New product'}</h3><div id="pf"><div class="spin"></div></div>`);
  let m, it = null, src = null;
  try {
    [m, it, src] = await Promise.all([api('item_meta'), editId ? api('item_get', { id: editId }).then(r => r.item) : null,
      cloneId ? api('item_get', { id: cloneId, clone: 1 }).then(r => r.item) : null]);
  } catch (e) { return showError($('#pf', card), e); }
  const v = it || (src ? { ...src, low: src.low || '', purchase: src.purchase ?? '' } : null)
    || { name, brand: '', category: '', unit: m.units[0] || 'Nos', gst: pre && pre.gst !== undefined && pre.gst !== null ? +pre.gst : m.gst, sale: pre && pre.sale > 0 ? pre.sale : '',
         purchase: pre && pre.purchase > 0 ? Math.round(pre.purchase * 100) / 100 : '', mrp: pre && pre.mrp > 0 ? pre.mrp : '', low: '', hsn: pre && pre.hsn ? String(pre.hsn).replace(/\s+/g, '') : '', rack: '', serial: !!(pre && pre.serial) };
  const units = m.units.includes(v.unit) || !v.unit ? m.units : [...m.units, v.unit];
  const rates = m.rates.map(Number).includes(+v.gst) ? m.rates : [...m.rates, +v.gst];
  const dl = (id, list) => `<datalist id="${id}">${list.map(x => `<option value="${esc(x)}">`).join('')}</datalist>`;
  const val = x => x === null || x === undefined || x === 0 && editId === 0 ? '' : esc(String(x));
  if (!editId && !cloneId) $('#pf', card).insertAdjacentHTML('beforebegin', photoFillHtml('product'));
  $('#pf', card).innerHTML = `<form>
    ${!editId ? `<input type="hidden" name="mfr_part_no" value="${esc(pre && pre.part || '')}"><input type="hidden" name="barcode">` : ''}
    ${pre && (pre.hsn || pre.purchase > 0) ? '<p class="small muted" style="margin:-6px 0 10px">Filled from the purchase: ' + [pre.hsn ? 'HSN' : '', pre.purchase > 0 ? 'purchase price' : '', 'GST'].filter(Boolean).join(', ') + '. Type the selling price.</p>' : ''}
    ${it ? `<input type="hidden" name="id" value="${it.id}"><p class="small muted" style="margin:-8px 0 10px">${esc(W('code'))} ${esc(it.part || '—')} · in stock ${qty(it.qty)} ${esc(it.unit || '')}</p>` : ''}
    ${src ? `<input type="hidden" name="clone_of" value="${src.id}"><p class="small muted" style="margin:-8px 0 10px">Copied from ${esc(src.part || '')} · ${esc(src.name)}. Change the name — it gets its own ${esc(W('code'))}; stock starts at what you type below.</p>` : ''}
    <label class="field"><span>Product name</span><input name="name" required value="${esc(v.name)}"></label>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
      <label class="field"><span>Brand</span><input name="brand" list="dlb" value="${esc(v.brand)}" data-nofocus="1">${dl('dlb', m.brands)}</label>
      <label class="field"><span>Category</span><input name="category" list="dlc" value="${esc(v.category)}" data-nofocus="1">${dl('dlc', m.categories)}</label></div>
    <div class="field"><span>Unit</span>${chipGroup('unit', units.map(u => [u, u]), v.unit || units[0] || 'Nos')}</div>
    ${gstOn() ? `<div class="field"><span>GST</span>${chipGroup('gst', rates.map(r => [String(r), r + '%']), String(+v.gst))}</div>` : `<input type="hidden" name="gst" value="${esc(String(+v.gst || 0))}">`}
    <div style="display:grid;grid-template-columns:${m.cost ? '1fr 1fr' : '1fr'};gap:10px">
      <label class="field"><span>Selling price (with GST)</span><input name="sale" inputmode="decimal" data-calc required value="${val(v.sale)}" data-nofocus="1"></label>
      ${m.cost ? `<label class="field"><span>Purchase price${gstOn() ? ' (with GST)' : ''}</span><input name="purchase" inputmode="decimal" data-calc value="${val(v.purchase)}" data-nofocus="1"></label>` : ''}</div>
    ${m.dealer ? `<label class="field"><span><span style="display:inline">${esc(W('dealer_price'))}</span>${gstOn() ? ' <span style="display:inline">(with GST)</span>' : ''}</span><input name="dealer" inputmode="decimal" data-calc placeholder="Same as the selling price" value="${v.dealer > 0 ? esc(String(v.dealer)) : ''}" data-nofocus="1"></label>` : ''}
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px">
      ${it ? `<label class="field"><span>Rack</span><input name="rack" value="${esc(v.rack)}" data-nofocus="1"></label>`
        : '<label class="field"><span>Stock now</span><input name="opening" inputmode="decimal" placeholder="0" data-nofocus="1"></label>'}
      <label class="field"><span>Low alert at</span><input name="low" inputmode="decimal" placeholder="0" value="${val(v.low)}" data-nofocus="1"></label>
      <label class="field"><span>MRP</span><input name="mrp" inputmode="decimal" data-calc placeholder="—" value="${v.mrp > 0 ? esc(String(v.mrp)) : ''}" data-nofocus="1"></label></div>
    ${gstOn() ? `<label class="field"><span>HSN code (optional)</span><input name="hsn" inputmode="numeric" value="${esc(v.hsn)}" data-nofocus="1" autocomplete="off"></label><div class="hsnlist" hidden></div>` : `<input type="hidden" name="hsn" value="${esc(v.hsn || '')}">`}
    ${m.warranty ? `<label class="field"><span>Warranty in months (optional)</span><input name="warranty_months" type="number" min="0" max="600" inputmode="numeric" placeholder="None" value="${v.warranty || ''}" data-nofocus="1"></label>` : ''}
    ${m.serials ? `<div class="field"><span>Has serial numbers (battery, inverter …) — asked when billing</span>${chipGroup('has_serial', [['0', 'No'], ['1', 'Yes']], v.serial ? '1' : '0')}</div>
      <div id="psn" ${v.serial ? '' : 'hidden'}>${editId ? '<div id="psnhave"></div>' : ''}${snBoxHtml('', editId ? 'Add serial numbers — one per line' : 'Serial numbers of the units in stock — one per line')}
        <p class="small muted snq" style="margin:-4px 0 12px"></p></div>` : ''}
    ${m.photo_max ? `<div class="field"><span>Photos · up to ${m.photo_max}, the first is the main photo</span><div class="bphotos ptiles" id="ptiles"></div></div>` : ''}
    <button class="btn" type="submit">${editId ? 'Save changes' : 'Save product'}</button>
    ${editId && can('items.create') ? `<button class="btn light" type="button" id="pclone" style="margin-top:8px">${ic('copy')}Copy as new product</button>` : ''}</form>`;
  wireChips(card, (k, x) => { if (k === 'has_serial') $('#psn', card).hidden = x !== '1'; });
  if (m.serials) {   // app 1.55: the units' numbers on the product itself; billing and purchases then ask which one
    const hint = $('#psn .snq', card), open = $('input[name=opening]', card);
    const say = L => {
      hint.innerHTML = !L.length ? 'Optional. Billing then asks which number is sold.'
        : it ? 'The stock quantity does not change. Use "Change stock" if these units are not counted yet.'
        : (parseFloat(open.value) || 0) === L.length ? 'Stock now matches.'
        : `Stock now is ${qty(parseFloat(open.value) || 0)}. <a href="#" data-setq>Make it ${L.length}</a> — leave it if a purchase will bring them in.`;
      const a = $('[data-setq]', hint); if (a) a.onclick = e => { e.preventDefault(); open.value = L.length; say(L); };
    };
    const sb = snBoxWire(card, { change: say });
    if (open) open.addEventListener('input', () => say(sb.list()));
    if (editId) api('item_serials', { item_id: editId }).then(r => {
      const el = $('#psnhave', card), draw = () => {
        el.innerHTML = r.rows.length ? `<div class="small muted">In stock with a number: ${r.rows.length} of ${qty(it.qty)}</div><div class="chips snpick">${r.rows.map((x, i) => `<span class="chip">${esc(x.sn)}${x.can ?? x.free ? ` <button type="button" class="snx" data-del="${i}" aria-label="Remove">✕</button>` : ''}</span>`).join('')}</div>` : '';
        el.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
          const x = r.rows[+b.dataset.del];
          if (!await ask('Remove serial number ' + x.sn + '?')) return;
          try { await post('item_serial_del', { item_id: editId, serial: x.sn }); r.rows = r.rows.filter(y => y !== x); draw(); toast('Removed ' + x.sn); } catch (e) { toast(e.message); }
        });
      };
      draw();
    }).catch(() => {});
  }
  const pc = $('#pclone', card);
  hsnWire(card);   // app 1.35: likely HSN codes for the name
  if (pc) pc.onclick = async () => { await closeSheet(); productForm(onSaved, '', 0, editId); };
  if (!editId) { const n = $('input[name=name]', card); n.focus(); if (src) n.select(); }
  const tiles = $('#ptiles', card);
  if (editId && tiles) {   // a saved product: each photo is saved / removed at once
    const draw = list => photoTiles(tiles, list.map(p => ({ src: p.thumb, big: p.url, id: p.id })), m.photo_max, {
      add: async photo => { const r = await post('item_photo_add', { id: editId, photo }); toast('Photo saved'); draw(r.photos); },
      del: async t => { const r = await post('item_photo_del', { id: editId, photo_id: t.id }); toast('Photo removed'); draw(r.photos); },
      main: async t => { const r = await post('item_photo_main', { id: editId, photo_id: t.id }); toast('Main photo changed'); draw(r.photos); },
      save: t => itemPhotoSave(editId, t.id) });
    draw(it.photos || []);
  }
  if (editId) sheetForm(card, 'item_update', r => { toast('Saved · ' + r.part + (r.renamed ? ' · name changed on ' + r.renamed + ' old line' + (r.renamed > 1 ? 's' : '') : '') + (r.sn_warn ? ' · S/N ' + r.sn_warn : '')); onSaved(r); });
  else {
    let pics = [], label = '';   // photos taken here, sent with Save (the label photo AI read from comes first)
    const draw = () => tiles && photoTiles(tiles, pics.map(p => ({ src: p, big: p })), m.photo_max, {
      add: async p => { pics.push(p); draw(); },
      del: async t => { pics = pics.filter(p => p !== t.src); if (t.src === label) label = ''; draw(); },
      main: async t => { pics = [t.src, ...pics.filter(p => p !== t.src)]; draw(); } });
    draw();
    if (!cloneId) photoFillWire(card, 'product', (r, p) => {
      const f = $('form', card);
      setField(f, 'name', r.name); setField(f, 'brand', r.brand); setField(f, 'category', r.category); setField(f, 'mrp', r.mrp);
      setField(f, 'hsn', r.hsn); setField(f, 'mfr_part_no', r.part_no); setField(f, 'barcode', r.barcode);
      if (r.mrp && !f.sale.value) f.sale.value = r.mrp;   // selling price starts at the MRP — change it if you sell lower
      if (r.gst !== null) setChip(card, 'gst', String(r.gst));
      if (r.unit && m.units.some(u => u.toLowerCase() === r.unit.toLowerCase())) setChip(card, 'unit', m.units.find(u => u.toLowerCase() === r.unit.toLowerCase()));
      if (label) pics = pics.filter(x => x !== label);   // read again: the new label photo replaces the old one
      label = p; if (pics.length < m.photo_max) pics.unshift(p); draw();
    });
    sheetForm(card, 'item_save', r => { toast(r.item.name + ' added · ' + r.item.part + (r.warn ? ' · photo not kept: ' + r.warn : '')); onSaved(r.item); },
      () => (pics.length ? { photos: pics } : {}));
  }
}

routes.supplier = async (id, tabArg) => {
  const main = frame('purchases', { back: true, title: 'Supplier' });
  let r;
  try { r = await api('supplier', { id }); } catch (e) { return showError(main, e, () => routes.supplier(id, tabArg)); }
  const s = r.supplier;
  let tab = tabArg === 'ledger' ? 'ledger' : 'bills', period = 'fy';
  $('.top h1').innerHTML = esc(s.name) + `<span class="sub">${esc(s.phone || s.gstin || '')}</span>`;
  const remind = () => taskForm(null, { kind: 'payment', party_key: 's:' + s.id, title: 'Pay supplier', amount: s.balance > 0.5 ? s.balance : null, date: dayPlus(1), time: '10:00', remind_before: 0, back: '#/supplier/' + s.id });
  const ph = String(s.phone || '').replace(/\D/g, ''), wa = ph.length >= 10 ? 'https://wa.me/' + (ph.length === 10 ? '91' + ph : ph) : '';
  main.innerHTML = `${partyHero(s, s.balance > 0.5 ? 'orange' : 'green', s.balance < -0.5 ? 'Supplier owes us' : 'We owe', s.balance, `${s.bills} bill${s.bills === 1 ? '' : 's'} · bought ${short(s.purchased)} in all${s.last_bill ? '<br><span>last</span> ' + dago(s.last_bill) : ''}`)}
    <div class="card qk">${roundRow([
      s.phone && { ic: 'phone', t: 'Call', tone: 'green', href: 'tel:' + s.phone },
      wa && { ic: 'chat', t: 'WhatsApp', tone: 'teal', href: wa, blank: true },
      { ic: 'share', t: 'Statement', tone: 'orange', id: 'sstm' },
      can('reminders.send') && { ic: 'bell', t: 'Due date', tone: 'rose', id: 'sdue' },
      can('suppliers.edit') && { ic: 'edit', t: 'Edit', tone: 'violet', id: 'sed' },
    ])}</div>
    <div class="mainbar">${can('suppliers.pay') ? `<button class="btn" id="pay">${ic('rupee')}Pay supplier</button>` : ''}
      ${can('purchases.create') ? `<a class="btn ${can('suppliers.pay') ? 'light' : ''}" href="#/buy/${s.id}">${ic('truck')}New purchase</a>` : ''}${plusBtn()}</div>
    <div class="card" style="padding-bottom:4px"><h2>Purchases · last 6 months</h2>${barChart(lastSix(r.purchases), 'Purchases')}</div>
    ${tabCard([['bills', 'Purchases', 'truck'], ['ledger', 'Ledger', 'wallet']], tab)}${s.del && s.del.pending ? delHtml(s.del, 'supplier') : ''}`;
  countUps(main);
  const slip = () => { const [f, t] = periodRange(period); accountSlipSheet('supplier', id, f, t, $('#plus')); };
  $('#sstm').onclick = slip;
  if ($('#sdue')) $('#sdue').onclick = remind;
  $('#plus').onclick = () => plusSheet(s.name, [
    ['Account', [
      { ic: 'share', t: 'Statement slip', tone: 'teal', run: slip },
      can('reminders.send') && { ic: 'bell', t: 'Due date', tone: 'rose', run: remind },
      can('purchases.orders') && { ic: 'bill', t: 'Order sheet', tone: 'blue', href: '#/ordersheet/' + s.id },
      can('purchases.returns_view') && { ic: 'undo', t: 'Returns', tone: 'orange', href: '#/returns/purchase' },
    ]],
    ['Supplier', [
      can('suppliers.edit') && { ic: 'edit', t: 'Edit', tone: 'violet', run: () => $('#sed').click() },
      imeiShop() && { ic: 'barcode', t: 'Barcode label', tone: 'teal', run: () => labelSheet('supplier', s.id) },   // app 1.79
      s.del && !s.del.pending && { ic: 'trash', t: s.del.direct ? 'Delete' : 'Ask to delete', tone: 'red', run: () => delAsk('supplier', s.del, s.id, 'supplier', () => routes.supplier(id, tab), () => go('#/purchases')) },
    ]],
  ]);
  delWire(main, 'supplier', s.id, 'supplier', () => routes.supplier(id, tab), () => go('#/purchases'));
  if ($('#pay')) $('#pay').onclick = () => supplierPayForm(s, r.open || []);
  if (openPay === 'spay' + s.id && $('#pay')) setTimeout(() => $('#pay') && $('#pay').click()); openPay = '';
  if ($('#sed')) $('#sed').onclick = () => supplierForm(() => { toast('Supplier saved'); routes.supplier(id, tab); }, '', s);
  wireChips(main, (k, v) => { if (k === 'tab') { tab = v; pane(); } });
  const pane = () => {
    const el = $('#pane');
    if (tab === 'bills') {
      el.innerHTML = r.purchases.length ? `<div class="list">${r.purchases.map(p => `<a class="row" href="#/purchase/${p.id}"><span class="grow"><div class="t">${esc(p.bill_no || 'No bill no.')}</div><div class="d">${dago(p.date)} · ${p.lines} item${p.lines === 1 ? '' : 's'}</div></span>
        <span class="b num">${inr2(p.total)}</span></a>`).join('')}</div>` : '<div class="card empty">No purchases yet</div>';
      return;
    }
    el.innerHTML = `<div class="chips">${chipGroup('period', LIST_PERIODS, period)}</div><div id="lg"><div class="spin"></div></div>`;
    wireChips(el, (k, v) => { period = v; ledger(); }); chipsShow(el);
    const ledger = async () => {
      const lg = $('#lg'), [from, to] = periodRange(period);
      lg.innerHTML = '<div class="spin"></div>';
      try {
        const L = await api('supplier_ledger', { id, from, to });
        // credit = a purchase (we owe more); debit = paid, goods returned, goods they took (we owe less)
        const amt = x => x.credit ? `<div class="b num due">+${inr2(x.credit)}</div>` : `<div class="b num adv">−${inr2(x.debit)}</div>`;
        const tap = x => (x.type === 'purchase' && can('purchases.view')) || (x.type === 'payment' && can('suppliers.pay'));
        lg.innerHTML = `<div class="list ledger">
          <div class="row sum"><span class="grow">Opening balance${from ? ' · ' + dmy(from) : ''}</span><span class="num">${inr2(L.opening)}</span></div>
          ${L.rows.map((x, i) => `<${tap(x) ? `button data-i="${i}"` : 'div'} class="row"><span class="grow"><div class="t" style="white-space:normal">${esc(x.text)}</div>
            <div class="d">${dago(x.date)}${x.photos ? ` · ${ic('image', 'sm')} ${x.photos}` : ''}${x.ref ? ' · ' + esc(x.ref) : ''}${x.type === 'payment' && tap(x) ? ' · tap for the receipt' : ''}${x.asked ? ' · <span class="due">delete requested</span>' : ''}</div></span><span class="amt">${amt(x)}<div class="bal">bal ${inr2(x.balance)}</div></span>${ledgerActs(x.type === 'payment' && L.edit_ok ? 'pay:' + x.id : '', x.type === 'payment' && L.del_ok, x.id)}</${tap(x) ? 'button' : 'div'}>`).join('')
            || '<div class="row muted">No entries in this period</div>'}
          <div class="row sum"><span class="grow">Purchases ${inr2(L.credit)} · Paid / returned ${inr2(L.debit)}</span></div>
          <div class="row sum"><span class="grow">${L.closing < -0.5 ? 'Supplier owes us' : 'We owe · closing'}</span><span class="num ${L.closing > 0.5 ? 'due' : ''}">${inr2(Math.abs(L.closing))}</span></div></div>
          <button class="btn light" id="stslip">${ic('share')}Statement slip · this period</button>`;
        $('#stslip').onclick = e => accountSlipSheet('supplier', id, from, to, e.currentTarget);
        ledgerDelWire(lg, 'spay', () => routes.supplier(id, 'ledger'));
        lg.querySelectorAll('[data-i]').forEach(b => b.onclick = async () => {
          const x = L.rows[+b.dataset.i];
          if (x.type === 'purchase') return go('#/purchase/' + x.id);
          busy(b, true);
          try { const res = await api('supplier_slip', { id: x.id }); busy(b, false); slipSheet(res.slip); } catch (e) { busy(b, false); toast(e.message); }
        });
      } catch (e) { showError(lg, e, ledger); }
    };
    ledger();
  };
  pane();
};

/** Pay the supplier (or note money they gave us): amount, mode, against a bill, date, note — then the slip to share. */
/** after(r): what to do once saved (Reminders), else the supplier's ledger and the slip. */
function supplierPayForm(s, open, after) {
  const owe = s.balance;
  const card = sheet(`<h3>Pay supplier</h3><p class="muted small" style="margin:-8px 0 14px">${esc(s.name)} · ${owe < -0.5 ? 'they owe us ' + inr2(-owe) : 'we owe ' + inr2(Math.max(0, owe))}</p><form>
    <div class="field">${chipGroup('direction', [['out', 'We paid them'], ['in', 'They paid us']], 'out')}</div>
    <label class="field"><span id="amtl">Amount paid</span><input name="amount" inputmode="decimal" required placeholder="₹" value="${owe > 0.5 ? owe : ''}"></label>
    <div class="field"><span>Paid by</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Bank', 'Bank'], ['Cheque', 'Cheque'], ['Card', 'Card']], 'Cash')}</div>
    <div data-acc></div>
    ${open.length ? `<label class="field" id="agst"><span>Against bill</span><select name="purchase_id"><option value="">On account (no single bill)</option>
      ${open.map(b => `<option value="${b.id}" data-due="${b.due}">${esc(b.bill_no || 'No bill no.')} · ${dagoT(b.date)} · due ${inr2(b.due)}</option>`).join('')}</select></label>` : ''}
    <label class="field"><span>Date</span><input name="paid_on" type="date" value="${ymd(new Date())}" max="${ymd(new Date())}" data-nofocus="1"></label>
    <label class="field"><span>Note (optional)</span><input name="note" placeholder="Cheque no., UPI ref. …"></label><div data-payph></div>
    <button class="btn" type="submit">Save payment</button></form>`);
  const f = $('form', card), sel = $('select', card);
  wireChips(card, (k, v) => {
    if (k !== 'direction') return;
    $('#amtl', card).textContent = v === 'in' ? 'Amount they gave us' : 'Amount paid';
    const a = $('[name=amount]', f), pre = owe > 0.5 ? String(owe) : '';   // the "we owe" amount is no guess for money they gave
    if (v === 'in' && a.value === pre) a.value = ''; else if (v === 'out' && !a.value) a.value = pre;
    if ($('#agst', card)) { $('#agst', card).hidden = v === 'in'; if (v === 'in') sel.value = ''; }
    $('button[type=submit]', f).textContent = v === 'in' ? 'Save money received' : 'Save payment';
  });
  if (sel) sel.onchange = () => { const o = sel.selectedOptions[0]; if (o && o.dataset.due) $('[name=amount]', f).value = o.dataset.due; };
  const photos = payPhotos($('[data-payph]', card));
  accWire(card, { dir: 'out', cheque: true });
  sheetForm(card, 'supplier_payment', async r => {
    toast(r.warn || (r.slip.in ? 'Received ' : 'Paid ') + inr2(r.slip.amount) + ' · ' + (r.balance < -0.5 ? 'they owe us ' + inr2(-r.balance) : 'we owe ' + inr2(Math.max(0, r.balance))));
    if (after) return after(r);
    await routes.supplier(String(s.id), 'ledger');
    slipSheet(r.slip);
  }, () => ({ supplier_id: s.id, ...(photos.length ? { photos } : {}) }));
  f.draft = payDraft(card, 'spay', s);
}

/** The "payment given / received" picture for the supplier: preview, then the share menu. */
async function slipSheet(sl) {
  let url;
  try { url = await paySlipPicture(sl); } catch (e) { return toast('Could not draw the receipt'); }
  const r2 = n => 'Rs. ' + Math.abs(n).toLocaleString('en-IN', { minimumFractionDigits: waDp(n), maximumFractionDigits: 2 });
  const bal = n => n > 0.5 ? 'balance payable to you: ' + r2(n) : n < -0.5 ? 'balance you owe us: ' + r2(n) : 'account settled ✓';
  const text = waText('supplier', [['greet', `Dear ${sl.supplier},`], ['', `${sl.shop.name} — ${sl.in ? 'receipt' : 'payment receipt'} ${waMsg('supplier').p.no !== false ? sl.no : ''}`.trim()], ['date', dlong(sl.date) + (sl.time ? ' ' + sl.time : '')],
    ['old', sl.before !== undefined ? 'Old ' + bal(sl.before) : ''],
    ['', `${sl.in ? 'Received' : 'Paid'}: ${r2(sl.amount)} (${sl.mode || 'Cash'})${sl.bill_no ? ' against bill ' + sl.bill_no : ''}`], ['bal', 'Now ' + bal(sl.balance)], ['thanks', 'Thank you!']].filter(x => x[1]));
  const card = sheet(`<h3>Payment receipt</h3><img class="pic" src="${url}" alt="Payment receipt ${esc(sl.no)}">
    <div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share receipt</button>${saveBtn()}</div><div data-payph></div>${payEditHtml(sl.edit)}${delHtml(sl.del, 'payment')}`);
  payPhotosCard($('[data-payph]', card), 'supplier', sl.id, sl.photos || [], sl.photo_rights);
  $('#si', card).onclick = () => sharePicture(url, 'payment-' + sl.no + '.png', text, sl.wa);
  saveWire(card, () => [url, 'payment-' + sl.no + '.png']);
  if ($('#pedit', card)) $('#pedit', card).onclick = async () => { await closeSheet(); payEditForm('spay', sl); };
  delWire(card, 'spay', sl.id, 'payment', async () => { await closeSheet(); if (sl.supplier_id) routes.supplier(String(sl.supplier_id), 'ledger'); else route(); });
}

const slipColors = () => picSkin();

/** Supplier payment receipt: old balance → amount paid (or received from them) → balance now. Balance + = we owe the supplier. */
async function paySlipPicture(sl) {
  const shop = sl.shop || { name: S().shop.name }, W = 560, C = slipColors(), X = C.x;
  const P = painter(W, 1000), { font, text, fit, rrect, rule } = P;
  let y = await slipHead(P, shop, W, X, sl.in ? 'RECEIPT FROM SUPPLIER' : 'PAYMENT RECEIPT', C);
  y += 26; font('600', 15); text('No: ' + sl.no, X, y, 'left', C.ink);
  font('400', 14); text(dlong(sl.date) + (sl.time ? ' · ' + sl.time : ''), W - X, y, 'right', C.mute);
  y += 22; font('600', 15); text(fit((sl.in ? 'From: ' : 'Paid to: ') + sl.supplier, W - 2 * X - (sl.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (sl.phone) { font('400', 14); text(sl.phone, W - X, y, 'right', C.mute); }
  const kv = (l, v, color = C.ink, bold) => { y += 26; font(bold ? '700' : '400', 15); text(l, X, y, 'left', bold ? C.ink : C.mute); font(bold ? '700' : '600', 15); text(fit(v, W - 2 * X - 200), W - X, y, 'right', color); };
  const bal = (n, when, bold) => n > 0.5 ? kv(when + ' balance payable', picMoney(n, 2), C.red, bold) : n < -0.5 ? kv(when + ' balance (you owe us)', picMoney(-n, 2), C.green, bold) : kv(when + ' balance', bold ? 'Settled ✓' : picMoney(0, 2), bold ? C.green : C.ink, bold);
  if (sl.before !== undefined) { y += 6; bal(sl.before, 'Old'); y += 14; } else y += 18;   // servers before 1.16 send no old balance
  picBar(P, X, y, W - 2 * X, 64, C);
  font('700', 17); text(sl.in ? 'AMOUNT RECEIVED' : 'AMOUNT PAID', X + 18, y + 39, 'left', C.on);
  font('800', 28); text(picMoney(sl.amount, 2), W - X - 18, y + 42, 'right', C.on);
  y += 66;
  kv('Paid by', sl.mode || 'Cash');
  if (sl.bill_no) kv('Against bill', sl.bill_no);
  if (sl.note) kv('Note', sl.note);
  y += 10; rule(X, W - X, y);
  bal(sl.balance, 'Now', true);
  y += 44; rule(X, X + 200, y, C.mute); rule(W - X - 200, W - X, y, C.mute);
  y += 18; font('400', 13); text('Received by', X + 100, y, 'center', C.mute); text(fit('For ' + shop.name, 200), W - X - 100, y, 'center', C.mute);
  y += 26; font('400', 11); text('Generated ' + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}

/** A purchase bill as a picture: supplier, bill no., each product (qty × rate, GST %, HSN), totals, paid, due, what we owe on all bills. */
async function purchaseSlipPicture(sl) {
  const shop = sl.shop || { name: S().shop.name }, W = 560, C = slipColors(), X = C.x;
  const P = painter(W, 380 + sl.lines.length * 80 + 560), { font, text, fit, wrap, rrect, rule } = P;
  let y = await slipHead(P, shop, W, X, 'PURCHASE BILL', C);
  y += 26; font('600', 15); text(fit('Bill No: ' + sl.bill_no, W - 2 * X - 150), X, y, 'left', C.ink);
  font('400', 14); text(dlong(sl.date), W - X, y, 'right', C.mute);
  y += 22; font('600', 15); text(fit('Supplier: ' + sl.supplier, W - 2 * X - (sl.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (sl.phone) { font('400', 14); text(sl.phone, W - X, y, 'right', C.mute); }
  if (sl.gstin) { y += 19; font('400', 13); text('GSTIN: ' + sl.gstin, X, y, 'left', C.mute); }
  y += 16; rule(X, W - X, y, C.dash);
  y += 18; font('700', 12); text('ITEM', X, y, 'left', C.mute); text('AMOUNT', W - X, y, 'right', C.mute);
  for (const l of sl.lines) {
    font('600', 15);
    const names = wrap(l.name, W - 2 * X - 120, 2);
    names.forEach((n, i) => { y += i ? 19 : 24; text(n, X, y, 'left', C.ink); if (!i) text(picMoney(wGst(l.amount, l.gst), 2), W - X, y, 'right', C.ink); });
    y += 19; font('400', 13);
    text(fit(qty(l.qty) + (l.unit ? ' ' + l.unit : '') + (l.free > 0 ? ' + ' + qty(l.free) + ' free' : '') + ' × ' + picMoney(wGst(l.rate, l.gst), 2) + ' · with GST ' + (+l.gst) + '%' + (l.hsn ? ' · HSN ' + l.hsn : ''), W - 2 * X), X, y, 'left', C.mute);
    y += 10; rule(X, W - X, y, '#e5e7eb', true);
  }
  const kv = (l, v, color = C.ink, bold) => { y += 26; font(bold ? '700' : '400', 15); text(l, X, y, 'left', bold ? C.ink : C.mute); font(bold ? '700' : '600', 15); text(fit(v, W - 2 * X - 220), W - X, y, 'right', color); };
  kv('Before GST', picMoney(sl.subtotal, 2));
  kv('GST', picMoney(sl.gst, 2));
  if (Math.abs(sl.other) >= 0.005) kv(Math.abs(sl.other) < 1 ? 'Round off' : 'Other charges', (sl.other < 0 ? '− ' : '') + picMoney(Math.abs(sl.other), 2));
  y += 16; picBar(P, X, y, W - 2 * X, 64, C);
  font('700', 17); text('BILL TOTAL', X + 18, y + 39, 'left', C.on);
  font('800', 28); text(picMoney(sl.total, 2), W - X - 18, y + 42, 'right', C.on);
  y += 66;
  kv('Paid', picMoney(sl.paid, 2));
  if (sl.returned > 0) kv('Goods returned', picMoney(sl.returned, 2));
  y += 10; rule(X, W - X, y);
  if (sl.due > 0.5) kv('Due on this bill', picMoney(sl.due, 2), C.red, true); else kv('This bill', 'Settled ✓', C.green, true);
  if (sl.balance < -0.5) kv('Supplier owes us (all bills)', picMoney(-sl.balance, 2), C.green); else kv('We owe (all bills)', picMoney(Math.max(0, sl.balance), 2), sl.balance > 0.5 ? C.red : C.ink);
  y += 16; rule(X, W - X, y, C.dash, true);
  y += 22; font('400', 11); text('Generated ' + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}
/** Balance words for a statement slip: customer + = they owe us, supplier + = we owe them. → [label, color key, amount]. */
function acctBal(type, n) {
  if (Math.abs(n) < 0.5) return ['Balance', 'ok', 0];
  if (type === 'customer') return n > 0 ? ['Balance due', 'red', n] : ['Advance with us', 'green', -n];
  return n > 0 ? ['We owe (payable)', 'red', n] : ['Supplier owes us', 'green', -n];
}
/** One account as a receipt-size statement: opening, each entry (+ raises / − lowers the balance) with the running balance, totals, closing. */
/** app 1.68: the statement as a ledger: Date, Voucher, Particulars, Debit, Credit, Balance Dr / Cr; a day's date and balance once. */
async function ledgerPicture(sl) {
  const shop = sl.shop || { name: S().shop.name }, W = 900, C = slipColors(), X = 28, cust = sl.type === 'customer';
  const P = painter(W, 700 + sl.model.length * 64), { font, text, fit, wrap, rule } = P;
  const m = n => Number(n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const bal = n => m(Math.abs(n)) + (Math.abs(n) < 0.005 ? '' : (n > 0) === cust ? ' Dr' : ' Cr');
  const cB = W - X, cC = cB - 150, cD = cC - 120, cT = X + 190, tw = cD - 110 - cT;
  let y = await slipHead(P, shop, W, X, 'ACCOUNT STATEMENT', C);
  y += 28; font('700', 18); text(fit(sl.name, W - 2 * X - 330), X, y, 'left', C.ink);
  font('600', 15); text((sl.from ? dlong(sl.from) : 'Start') + ' to ' + dlong(sl.to), W - X, y, 'right', C.ink);
  if (sl.phone || sl.gstin) { y += 21; font('400', 14); text([sl.phone && 'Ph: ' + sl.phone, sl.gstin && 'GSTIN: ' + sl.gstin].filter(Boolean).join('  ·  '), X, y, 'left', C.mute); }
  y += 16; rule(X, W - X, y, C.ink); y += 23; font('700', 15);
  [['Date', X], ['Voucher', X + 92], ['Particulars', cT]].forEach(([t, x]) => text(t, x, y, 'left', C.ink)); [['Debit', cD], ['Credit', cC], ['Balance', cB]].forEach(([t, x]) => text(t, x, y, 'right', C.ink));
  y += 12; rule(X, W - X, y, C.ink); y += 4;
  if (Math.abs(sl.opening) > 0.004 || sl.from) { y += 24; font('700', 15); text('Opening balance', cT, y, 'left', C.ink); text(bal(sl.opening), cB, y, 'right', C.ink); }
  for (const r of sl.model) {
    y += r.new ? 27 : 22;
    font('600', 14); text(r.date, X, y, 'left', C.ink); font('400', 12.5); text(fit(r.voucher, 92), X + 92, y, 'left', C.mute);
    font('600', 15); if (r.debit) text(m(r.debit), cD, y, 'right', C.ink); if (r.credit) text(m(r.credit), cC, y, 'right', C.green);
    if (r.balance !== null) text(bal(r.balance), cB, y, 'right', C.ink);
    font('400', 14.5); wrap(r.text, tw, 2).forEach((l, i) => { if (i) y += 19; text(l, cT, y, 'left', C.ink); });
  }
  if (!sl.model.length) { y += 30; font('400', 15); text('No entries in this period', W / 2, y, 'center', C.mute); }
  y += 14; rule(X, W - X, y, C.ink); y += 27; font('700', 17); text('Total', cT, y, 'left', C.ink); text(m(sl.debit), cD, y, 'right', C.ink); text(m(sl.credit), cC, y, 'right', C.ink); text(bal(sl.closing), cB, y, 'right', sl.closing > 0.5 ? C.red : C.green);
  y += 14; rule(X, W - X, y, C.ink);
  if (cust && sl.closing > 0.5 && shop.upi) { y += 28; font('600', 15); text('Pay by UPI: ' + shop.upi, W / 2, y, 'center', C.ink); }
  y += 26; font('400', 12); text('Generated ' + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}
async function accountSlipPicture(sl) {
  if (sl.model) return ledgerPicture(sl);   // an older shop website sends rows only: the small slip
  const shop = sl.shop || { name: S().shop.name }, W = 560, C = slipColors(), X = C.x;
  const P = painter(W, 420 + sl.rows.length * 66 + 420), { font, text, fit, wrap, rrect, rule } = P;
  const col = k => k === 'red' ? C.red : k === 'green' ? C.green : C.ink;
  const money = n => (n < -0.004 ? '−' : '') + picMoney(Math.abs(n), 2);
  let y = await slipHead(P, shop, W, X, 'ACCOUNT STATEMENT', C);
  y += 26; font('600', 15); text(fit((sl.type === 'customer' ? 'Customer: ' : 'Supplier: ') + sl.name, W - 2 * X - (sl.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (sl.phone) { font('400', 14); text(sl.phone, W - X, y, 'right', C.mute); }
  if (sl.gstin) { y += 19; font('400', 13); text('GSTIN: ' + sl.gstin, X, y, 'left', C.mute); }
  y += 20; font('400', 13); text('Period: ' + (sl.from ? dlong(sl.from) : 'Start') + ' – ' + dlong(sl.to), X, y, 'left', C.mute);
  const kv = (l, v, color = C.ink, bold) => { y += 26; font(bold ? '700' : '400', 15); text(l, X, y, 'left', bold ? C.ink : C.mute); font(bold ? '700' : '600', 15); text(fit(v, W - 2 * X - 240), W - X, y, 'right', color); };
  const [ol, oc, oa] = acctBal(sl.type, sl.opening);
  y += 4; kv('Opening · ' + ol, picMoney(oa, 2), col(oc));
  y += 12; rule(X, W - X, y, C.dash);
  y += 18; font('700', 12); text('DATE · ENTRY', X, y, 'left', C.mute); text('AMOUNT', W - X - 120, y, 'right', C.mute); text('BALANCE', W - X, y, 'right', C.mute);
  for (const r of sl.rows) {
    font('600', 14);
    const lines = wrap(r.text, W - 2 * X - 250, 2);
    lines.forEach((l, i) => { y += i ? 18 : 23; text(l, X, y, 'left', C.ink); });
    const top = y - (lines.length - 1) * 18;
    font('700', 14); text((r.up ? '+' : '−') + picMoney(r.amount, 2), W - X - 120, top, 'right', r.up ? C.red : C.green);
    font('600', 14); text(money(r.balance), W - X, top, 'right', C.ink);
    y += 18; font('400', 12); text(fit(dmy(r.date) + (r.ref ? ' · ' + r.ref : ''), W - 2 * X - 250), X, y, 'left', C.mute);
    y += 10; rule(X, W - X, y, '#e5e7eb', true);
  }
  if (!sl.rows.length) { y += 26; font('400', 14); text('No entries in this period', W / 2, y, 'center', C.mute); y += 10; }
  kv(sl.up_label, '+' + picMoney(sl.up, 2), C.red);
  kv(sl.down_label, '−' + picMoney(sl.down, 2), C.green);
  const [cl, cc, ca] = acctBal(sl.type, sl.closing);
  y += 16; picBar(P, X, y, W - 2 * X, 64, C);
  font('700', 17); text(ca ? cl.toUpperCase() : 'ACCOUNT SETTLED', X + 18, y + 39, 'left', C.on);
  font('800', 28); text(picMoney(ca, 2), W - X - 18, y + 42, 'right', C.on);
  y += 64 + 26; font('400', 11); text('Generated ' + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}
async function accountSlipSheet(type, id, from, to, btn) {
  busy(btn, true, 'Drawing…');
  let sl, url;
  try { sl = (await api('account_slip', { type, id, from, to })).slip; url = await accountSlipPicture(sl); }
  catch (e) { return toast(e.message || 'Could not draw the statement'); }
  finally { busy(btn, false); }
  const r2 = n => 'Rs. ' + Math.abs(n).toLocaleString('en-IN', { minimumFractionDigits: waDp(n), maximumFractionDigits: 2 });
  const [ol, , oa] = acctBal(sl.type, sl.opening), [cl, , ca] = acctBal(sl.type, sl.closing);
  const lines = [['greet', `Dear ${sl.name},`], ['head', `${sl.shop.name} — account statement`], ['head', (sl.from ? dlong(sl.from) : 'Start') + ' to ' + dlong(sl.to)],
    ['open', 'Opening: ' + (oa ? ol + ' ' + r2(oa) : 'nil')], ['sales', `${sl.up_label}: ${r2(sl.up)}`], ['recv', `${sl.down_label}: ${r2(sl.down)}`],
    ['bal', 'Closing: ' + (ca ? cl + ' ' + r2(ca) : 'account settled ✓')], ['sign', 'Thank you!']];
  const text = sl.type === 'customer' ? waText('statement', lines) : waText('account', lines.map(([k, t]) => [k === 'sales' || k === 'recv' ? 'moves' : k, t]));
  const card = sheet(`<h3>Statement slip</h3><img class="pic" src="${url}" alt="Statement of ${esc(sl.name)}">
    <div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share statement</button>${saveBtn()}</div>`);
  const file = (sl.name.replace(/[^A-Za-z0-9]+/g, '_').replace(/^_|_$/g, '').toLowerCase() || sl.type) + '_statement_' + (sl.from || 'all') + '_to_' + sl.to + '.png';
  $('#si', card).onclick = () => sharePicture(url, file, text, sl.wa);
  saveWire(card, () => [url, file]);
}
async function purchaseSlipSheet(id, btn) {
  busy(btn, true, 'Drawing…');
  let sl, url;
  try { sl = (await api('purchase_slip', { id })).slip; url = await purchaseSlipPicture(sl); }
  catch (e) { return toast(e.message || 'Could not draw the bill'); }
  finally { busy(btn, false); }
  const r2 = n => 'Rs. ' + Math.abs(n).toLocaleString('en-IN', { minimumFractionDigits: waDp(n), maximumFractionDigits: 2 });
  const text = waText('purchase', [['greet', `Dear ${sl.supplier},`], ['', `${sl.shop.name} — purchase bill ${sl.bill_no} dated ${dlong(sl.date)}`],
    ['total', `${sl.lines.length} item${sl.lines.length === 1 ? '' : 's'} · Total ${r2(sl.total)}`], ['paid', 'Paid ' + r2(sl.paid) + (sl.returned > 0 ? ' · Returned ' + r2(sl.returned) : '')],
    ['bal', sl.due > 0.5 ? 'Due on this bill: ' + r2(sl.due) : 'This bill is settled ✓'], ['thanks', 'Thank you!']]);
  const card = sheet(`<h3>Purchase bill</h3><img class="pic" src="${url}" alt="Purchase bill ${esc(sl.bill_no)}">
    <div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share bill</button>${saveBtn()}</div>`);
  const file = 'purchase-' + String(sl.bill_no).replace(/[^\w-]+/g, '-') + '.png';
  $('#si', card).onclick = () => sharePicture(url, file, text, sl.wa);
  saveWire(card, () => [url, file]);
}
/** "Edit payment" under a receipt / slip: edit = null (no right) | {locked, bills, out} from the server. */
function payEditHtml(edit) {
  if (!edit) return '';
  if (edit.locked) return `<div class="locked" style="margin:12px 2px 0">${ic('lock')}${esc(edit.locked)}</div>`;
  return `<button class="btn light" id="pedit" style="margin-top:12px">${ic('edit')}Edit payment</button>`;
}
/** app 1.60: change what was paid at billing — amount, mode, and whether it was for this bill or the old dues. b = API bill_paid. */
function billPaidForm(b) {
  const card = sheet(`<h3>Edit payment</h3><p class="muted small" style="margin:-8px 0 14px"><span translate="no">${esc(b.no)} · ${esc(b.customer)}</span> · <span>Paid at billing</span></p><form>
    <input type="hidden" name="id" value="${b.id}">
    <div class="kv"><span>Bill total</span><span class="num">${inr2(b.total)}</span></div>
    ${b.later > 0 ? `<div class="kv"><span>Collected later</span><span class="num">${inr2(b.later)}</span></div>` : ''}
    <label class="field" style="margin-top:10px"><span>Amount received</span><input name="amount" inputmode="decimal" required value="${b.paid}"></label>
    <div class="field"><span>Paid by</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Card', 'Card'], ['Bank', 'Bank'], ['Cheque', 'Cheque']], b.mode || 'Cash')}</div>
    <div data-acc></div>
    ${b.old > 0.5 ? `<div class="field"><span>This money was for</span>${chipGroup('for', [['bill', 'This bill'], ['old', 'Old dues']], 'bill')}<div class="kv" style="margin-top:6px"><span>Old dues</span><span class="num">${inr2(b.old)}</span></div></div>` : ''}
    <p class="small muted" style="margin:0 0 12px">0 = nothing was paid at billing.</p>
    <button class="btn" type="submit">Save changes</button></form>`);
  wireChips(card);
  accWire(card, { dir: 'in', value: b.acc, saved: true });
  sheetForm(card, 'bill_paid_update', async r => { toast('Payment changed · balance ' + inr2(r.balance)); await routes.customer(String(r.customer_id), 'ledger'); });
}
/**
 * app 1.60: money received with a new bill while the customer has old dues: for which one? ok('bill' | 'old'); closing the sheet = not saved yet.
 * The total balance is the same; what differs is which of them stays open.
 */
function paidForSheet(paid, total, old, ok) {
  const o = Math.min(paid, old), opt = (k, icon, t, billDue, oldDue) => `<button type="button" class="pfor" data-k="${k}"><b>${ic(icon)}<span>${t}</span></b>
      <span class="kv"><span>This bill due</span><span class="num ${billDue > 0.5 ? 'due' : ''}">${inr2(billDue)}</span></span>
      <span class="kv"><span>Old dues left</span><span class="num ${oldDue > 0.5 ? 'due' : ''}">${inr2(oldDue)}</span></span></button>`;
  const onBill = Math.min(paid, total);
  const card = sheet(`<h3>What is this money for?</h3>
    <div class="kv"><span>Amount received</span><span class="num b">${inr2(paid)}</span></div><div class="kv" style="margin-bottom:12px"><span>Old dues</span><span class="num due">${inr2(old)}</span></div>
    ${opt('bill', 'bill', 'This bill', total - onBill, Math.max(0, old - (paid - onBill)))}${opt('old', 'wallet', 'Old dues', total - Math.min(paid - o, total), old - o)}`);
  card.querySelectorAll('[data-k]').forEach(b => b.onclick = async () => { await closeSheet(); ok(b.dataset.k); });
}

/** Change a saved payment: amount, mode, date, bill, note. kind cpay (customer) | spay (supplier); sl = its receipt / slip. */
function payEditForm(kind, sl) {
  const e = sl.edit || { bills: [] }, cust = kind === 'cpay';
  const cur = cust ? sl.invoice_id : sl.purchase_id;
  const modes = [['Cash', 'Cash'], ['UPI', 'UPI'], ['Card', 'Card'], ['Bank', 'Bank'], ['Cheque', 'Cheque']];
  if (!modes.some(m => m[0] === sl.mode) && sl.mode) modes.push([sl.mode, sl.mode]);
  const card = sheet(`<h3>Edit payment</h3><p class="muted small" style="margin:-8px 0 14px">${esc(sl.no)} · ${esc(cust ? sl.customer : sl.supplier)} · ${cust ? (sl.refund ? 'paid to them' : 'received') : (sl.in ? 'they paid us' : 'paid to them')}</p><form>
    <input type="hidden" name="id" value="${sl.id}">
    <label class="field"><span>Amount</span><input name="amount" inputmode="decimal" required value="${sl.amount}"></label>
    <div class="field"><span>Paid by</span>${chipGroup('mode', modes, sl.mode || 'Cash')}</div>
    <div data-acc></div>
    ${e.bills.length ? `<label class="field"><span>Against bill</span><select name="${cust ? 'invoice_id' : 'purchase_id'}"><option value="">On account (no single bill)</option>
      ${e.bills.map(b => `<option value="${b.id}" ${b.id === cur ? 'selected' : ''}>${esc(b.no)} · ${dagoT(b.date)} · due ${inr2(b.due)}</option>`).join('')}</select></label>` : ''}
    <label class="field"><span>Date</span><input name="paid_on" type="date" value="${esc(sl.date)}" max="${ymd(new Date())}" data-nofocus="1"></label>
    <label class="field"><span>Note (optional)</span><input name="note" maxlength="255" value="${esc(cust ? sl.note : (sl.note_raw ?? sl.note) || '')}"></label>
    <button class="btn" type="submit">Save changes</button></form>`);
  wireChips(card);
  accWire(card, { dir: e.out ? 'out' : 'in', value: e.acc, saved: true });
  sheetForm(card, cust ? 'payment_update' : 'supplier_payment_update', async r => {
    toast('Payment changed · ' + (cust ? 'balance ' + inr2(r.balance) : (r.balance < -0.5 ? 'they owe us ' + inr2(-r.balance) : 'we owe ' + inr2(Math.max(0, r.balance)))));
    if (cust) { await routes.customer(String(sl.customer_id), 'ledger'); custSlipSheet(r.slip); }
    else { await routes.supplier(String(sl.supplier_id), 'ledger'); slipSheet(r.slip); }
  });
}

/** Customer payment receipt: the language, then the picture (old balance → received → balance now) and the share menu. */
function custSlipSheet(sl) { askLang(lang => custSlipIn(sl, lang)); }
async function custSlipIn(sl, lang) {
  let url;
  try { await setPicLang(lang); url = await custSlipPicture(sl); } catch (e) { return toast('Could not draw the receipt'); } finally { picLang = 'en'; }
  const r2 = n => 'Rs. ' + Math.abs(n).toLocaleString('en-IN', { minimumFractionDigits: waDp(n), maximumFractionDigits: 2 });
  const ta = lang === 'ta';
  const bal = n => n > 0.5 ? (ta ? 'நிலுவை: ' : 'balance due: ') + r2(n) : n < -0.5 ? (ta ? 'முன்பணம்: ' : 'advance with us: ') + r2(n) : (ta ? 'கணக்கு முடிந்தது ✓' : 'account settled ✓');
  const L = lang !== 'en' && !ta ? await getDict(lang) : null, T = (en, v) => fillV(trIn(L, en) ?? en, v);   // app 1.39: any other language
  const bal2 = n => n > 0.5 ? T('Balance due: {amount}', { amount: r2(n) }) : n < -0.5 ? T('Advance with us: {amount}', { amount: r2(n) }) : T('Account settled ✓');
  const no = waMsg('collection').p.no !== false ? sl.no : '', when = (dlong(sl.date) + ' ' + (sl.time || '')).trim();
  const text = waText('collection', L ? [['greet', T('Dear {name},', { name: sl.customer })], ['', T('{shop} — payment receipt {no}', { shop: sl.shop.name, no }).trim()], ['date', when],
      ['old', T('Before: {balance}', { balance: bal2(sl.before) })], ['', T(sl.refund ? 'Refunded: {amount} ({mode})' : 'Received: {amount} ({mode})', { amount: r2(sl.amount), mode: T(sl.mode) }) + (sl.bill_no ? ' ' + T('against bill {no}', { no: sl.bill_no }) : '')],
      ['bal', '*' + T('Now: {balance}', { balance: bal2(sl.balance) }) + '*'], ['thanks', T('Thank you!')]]
    : ta ? [['greet', `அன்புள்ள ${sl.customer},`], ['', `${sl.shop.name} — பணம் பெற்ற ரசீது ${no}`.trim()], ['date', when], ['old', 'முந்தைய ' + bal(sl.before)], ['', `பெற்றது: ${r2(sl.amount)} (${sl.mode})`], ['bal', '*இப்போது ' + bal(sl.balance) + '*'], ['thanks', 'நன்றி!']]
    : [['greet', `Dear ${sl.customer},`], ['', `${sl.shop.name} — payment receipt ${no}`.trim()], ['date', when], ['old', 'Old ' + bal(sl.before)],
      ['', `${sl.refund ? 'Refunded' : 'Received'}: ${r2(sl.amount)} (${sl.mode})${sl.bill_no ? ' against ' + sl.bill_no : ''}`], ['bal', '*Now ' + bal(sl.balance) + '*'], ['thanks', 'Thank you!']]);
  const card = sheet(`<h3>${ta ? 'பணம் பெற்ற ரசீது' : 'Payment receipt'}</h3><img class="pic" src="${url}" alt="Receipt ${esc(sl.no)}">${waChipsHtml()}
    <div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share receipt</button>${saveBtn()}</div><div data-payph></div>${payEditHtml(sl.edit)}${delHtml(sl.del, 'payment')}`);
  waChipsWire(card, async () => { try { await setPicLang(lang); return url = await custSlipPicture(sl); } finally { picLang = 'en'; } });
  payPhotosCard($('[data-payph]', card), 'customer', sl.id, sl.photos || [], sl.photo_rights);
  $('#si', card).onclick = () => sharePicture(url, 'receipt-' + sl.no + '.png', text, sl.wa);
  saveWire(card, () => [url, 'receipt-' + sl.no + '.png']);
  if ($('#pedit', card)) $('#pedit', card).onclick = async () => { await closeSheet(); payEditForm('cpay', sl); };
  delWire(card, 'cpay', sl.id, 'payment', async () => { await closeSheet(); routes.customer(String(sl.customer_id), 'ledger'); });
}
async function custSlipPicture(sl) {
  const shop = sl.shop || { name: S().shop.name }, W = 560, C = picSkin(), X = C.x;
  const P = painter(W, 1100), { font, text, fit, rule } = P;
  let y = await slipHead(P, shop, W, X, tr('PAYMENT RECEIPT'), C);
  y += 26; font('600', 15); text(tr('No: ') + sl.no, X, y, 'left', C.ink);
  font('400', 14); text(dlong(sl.date) + (sl.time ? ' · ' + sl.time : ''), W - X, y, 'right', C.mute);
  y += 22; font('600', 15); text(fit(tr('From: ') + sl.customer, W - 2 * X - (sl.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (sl.phone) { font('400', 14); text(sl.phone, W - X, y, 'right', C.mute); }
  const kv = (l, v, color = C.ink, bold) => { y += 26; font(bold ? '700' : '400', 15); text(l, X, y, 'left', bold ? C.ink : C.mute); font(bold ? '700' : '600', 15); text(fit(v, W - 2 * X - 170), W - X, y, 'right', color); };
  y += 6;
  if (sl.before > 0.5) kv(tr('Old balance'), picMoney(sl.before, 2), C.red);
  else if (sl.before < -0.5) kv(tr('Old advance'), picMoney(-sl.before, 2), C.green);
  else kv(tr('Old balance'), picMoney(0, 2));
  kv(tr(sl.refund ? 'Amount refunded' : 'Amount received'), (sl.refund ? '+ ' : '− ') + picMoney(sl.amount, 2), sl.refund ? C.ink : C.green);   // a plain line, as on a bill: the balance stands out
  kv(tr('Paid by'), sl.mode || 'Cash');
  if (sl.bill_no) kv(tr('Against bill'), sl.bill_no);
  if (sl.note && sl.note !== 'Against ' + sl.bill_no) kv(tr('Note'), sl.note);
  if (sl.balance > 0.5) y = picBoxed(P, X, y, W, tr('Balance now'), picMoney(sl.balance, 2), C.red, C);
  else if (sl.balance < -0.5) y = picBoxed(P, X, y, W, tr('Advance now'), picMoney(-sl.balance, 2), C.green, C);
  else y = picBoxed(P, X, y, W, tr('Account'), tr('Settled ✓'), C.green, C);
  y += 16; rule(X, W - X, y, C.dash, true);
  y += 28; font('600', 16); text(tr('Thank you!'), W / 2, y, 'center', C.ink);
  y += 20; font('400', 11); text(tr('Generated ') + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}
function lastSix(list) {
  const n = new Date(), out = [];
  for (let i = 5; i >= 0; i--) { const d = new Date(n.getFullYear(), n.getMonth() - i, 1); out.push({ k: ymd(d).slice(0, 7), m: d.toLocaleString('en', { month: 'short' }), v: 0 }); }
  list.forEach(p => { const o = out.find(x => x.k === p.date.slice(0, 7)); if (o) o.v += p.total; });
  return out;
}

routes.posters = id => postersScreen(id);   // app 1.63 (Premium): poster.js
routes.posterpick = size => posterPick(size);
routes.poster = (id, size) => posterScreen(id, size);
routes.purchase = async (id) => {
  const main = frame('purchases', { back: true, title: 'Purchase bill' });
  let r;
  try { r = await api('purchase', { id }); } catch (e) { return showError(main, e, () => routes.purchase(id)); }
  const p = r.purchase;
  if (p.can_edit && !p.locked) $('.top h1').insertAdjacentHTML('afterend', `<a class="icon-btn" href="#/buyedit/${p.id}" aria-label="Edit">${ic('edit')}</a>`);   // app 1.57: also without scrolling
  $('.top h1').innerHTML = esc(p.bill_no || 'Purchase') + `<span class="sub">${esc(p.supplier)} · ${dago(p.date)}</span>`;
  main.innerHTML = `<a class="linkrow" href="#/supplier/${p.supplier_id}">${ic('truck')}<span translate="no">${esc(p.supplier)}</span>${ic('back', 'chev')}</a>
    <div class="list">${r.lines.map(l => `<div class="row"><span class="grow"><div class="t" style="white-space:normal">${esc(l.name)}</div>
      <div class="d">${esc(l.part || '')}${l.part ? ' · ' : ''}${qty(l.qty)} ${esc(l.unit || '')}${l.free > 0 ? ' + ' + qty(l.free) + ' free' : ''}${l.rate !== null ? ' × ' + inr2(wGst(l.rate, l.gst)) + ' · with GST' : ' · GST'} ${+l.gst}%</div>${l.serials ? `<div class="d">S/N: ${esc(l.serials.split('\n').join(', '))}</div>` : ''}</span>
      ${l.amount !== null ? `<span class="b num">${inr2(wGst(l.amount, l.gst))}</span>` : ''}</div>`).join('') || '<div class="row muted">No lines</div>'}</div>
    <div class="card">${p.subtotal ? `<div class="kv"><span>Before GST</span><span>${inr2(p.subtotal)}</span></div><div class="kv"><span>GST</span><span>${inr2(p.gst)}</span></div>` : ''}
      ${p.other ? `<div class="kv"><span>Other charges</span><span>${inr2(p.other)}</span></div>` : ''}<div class="kv b"><span>Total</span><span>${inr2(p.total)}</span></div>
      ${p.notes ? `<p class="small muted">${esc(p.notes)}</p>` : ''}</div>
    ${p.del !== undefined ? `${p.can_edit ? (p.locked ? `<div class="locked" style="margin:0 2px 10px">${ic('lock')}${esc(p.locked)}</div>`
        : `<a class="btn" href="#/buyedit/${p.id}" style="margin:0 0 10px">${ic('edit')}Edit</a>`) : ''}` /* website with delete requests (V045): delete only asks */
    : p.can_edit || p.can_delete ? (p.locked ? `<div class="locked" style="margin:0 2px 10px">${ic('lock')}${esc(p.locked)}</div>`
      : `<div class="btns" style="margin:0 0 10px">${p.can_edit ? `<a class="btn" href="#/buyedit/${p.id}">${ic('edit')}Edit</a>` : ''}
          ${p.can_delete && !p.no_delete ? `<button class="btn danger" id="pdel">${ic('trash')}Delete</button>` : ''}</div>
        ${p.can_delete && p.no_delete ? `<div class="locked" style="margin:-2px 2px 12px">${ic('lock')}${esc(p.no_delete)}</div>` : ''}`) : ''}
    ${p.slip || can('purchases.return') ? `<div class="dl2" style="margin:0 0 10px">${p.slip ? `<button class="btn light" id="pslip">${ic('share')}Share<small>Bill slip</small></button>` : ''}
      ${can('purchases.return') ? `<button class="btn light" id="pret">${ic('undo')}Return<small>To the supplier</small></button>` : ''}</div>` : ''}
    ${p.bill ? '<div id="pbill"></div>' : ''}
    ${delHtml(p.del, 'purchase bill')}`;
  if (p.bill) purchaseBillCard($('#pbill', main), p.id, p.bill);
  if ($('#pslip', main)) $('#pslip', main).onclick = e => purchaseSlipSheet(p.id, e.currentTarget);
  if ($('#pret', main)) $('#pret', main).onclick = () => returnSheet('purchase', p.id, () => routes.purchase(id));
  delWire(main, 'purchase', p.id, 'purchase bill', () => routes.purchase(id));
  if ($('#pdel')) $('#pdel').onclick = () => {
    const card = sheet(`<h3>Delete this purchase?</h3>
      <p style="margin:-6px 0 14px">${esc(p.bill_no || 'Purchase')} · ${esc(p.supplier)} · ${dmy(p.date)} · <b>${inr2(p.total)}</b></p>
      <div class="err" style="text-align:left">Its stock (${r.lines.length} product${r.lines.length === 1 ? '' : 's'}) goes back out${p.paid_now ? ` and the ${inr2(p.paid_now)} paid with it is removed` : ''}. This can't be undone.</div>
      <button class="btn danger" id="yes">${ic('trash')}Yes, delete</button><button class="btn light" data-close style="margin-top:8px">Keep it</button>`);
    $('#yes', card).onclick = async e => {
      busy(e.currentTarget, true, 'Deleting…');
      try {
        const x = await post('purchase_delete', { id: p.id });
        await closeSheet(); toast('Purchase deleted · we owe ' + inr2(x.balance));
        stack.pop();
        const prev = stack[stack.length - 1];
        if (prev === '#/supplier/' + p.supplier_id) { backing = true; go(prev); } else go('#/supplier/' + p.supplier_id);
      } catch (err) { toast(err.message); busy(e.currentTarget, false); }
    };
  };
};
routes.buyedit = id => routes.buy(null, id);
/** Lines of a saved purchase for editing: units kept one per row with their serial number come back as one line. */
function buyLines(rows) {
  const out = [];
  for (const l of rows) {
    const p = out[out.length - 1];
    if (p && p.serials && p.item_id === l.item_id && p.rate === (l.rate || 0) && p.gst === l.gst && (l.serials || l.serial)) {
      p.qty += l.qty; p.free += l.free || 0; if (l.serials) p.serials += '\n' + l.serials;
    } else out.push({ item_id: l.item_id, name: l.name, qty: l.qty, free: l.free || 0, rate: l.rate || 0, gst: l.gst, serials: l.serials || '', serial: !!l.serial });
  }
  return out;
}

/**
 * "Supplier's bill" card of a purchase: the photos and PDFs kept with it (a picture opens in a sheet, a PDF in the phone's viewer),
 * add more (several at once) or remove one. b = API bill block {files: [{id, pdf, thumb}], max, can, max_mb}; an older shop
 * website keeps one file ({has, pdf}): adding replaces it.
 */
/** The supplier's bill: camera, gallery or PDF; many: several at once. attr marks the inputs. */
const buyFileBtns = (attr, many) => `<div class="btns three"><label class="btn light">${ic('camera')}Camera<input type="file" accept="image/*" capture="environment" hidden data-doc ${attr}></label>
  <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" ${many ? 'multiple' : ''} hidden data-doc ${attr}></label>
  <label class="btn light">${ic('file')}PDF<input type="file" accept="application/pdf,.pdf" ${many ? 'multiple' : ''} hidden ${attr}></label></div>`;
/** A chosen bill → data URL; throws a message to show. maxMb = the website's upload limit. */
async function buyFile(f, maxMb) {
  if (!isPdf(f)) { try { return await shrinkPhoto(f, 2400, 0.85); } catch (e) { throw new Error('This photo could not be read'); } }   // bills need small print readable
  const max = (maxMb || 2) * 0.7 * 1048576;   // sent as text (base64): a third bigger on the way
  if (f.size > max) throw new Error('That PDF is too big (up to ' + (max / 1048576).toFixed(1) + ' MB). Take a photo instead.');
  try { return await readPdf(f); } catch (e) { throw new Error('This file could not be read'); }
}
function purchaseBillCard(el, pid, b, changed) {
  const max = b.max || 1, list = b.files || (b.has ? [{ id: 0, pdf: b.pdf }] : []);
  if (!list.length && !b.can) { el.innerHTML = ''; return; }
  const show = nb => { if (changed) changed(nb); purchaseBillCard(el, pid, nb, changed); };
  el.innerHTML = `<div class="card"><h2>${ic('image')}Supplier's bill${list.length > 1 ? ' (' + list.length + ')' : ''}</h2>
    ${list.length ? `<div class="bphotos">${list.map((f, i) => `<span class="bph">${f.thumb ? `<img src="${f.thumb}" alt="Supplier's bill" data-pbv="${i}">` : pdfTile(f.pdf ? 'PDF' : 'Photo', `data-pbv="${i}" role="button"`)}${b.can ? `<button type="button" data-pbd="${i}" aria-label="Remove">${ic('close')}</button>` : ''}</span>`).join('')}</div>`
    : `<p class="small muted" style="margin:0 0 10px">Keep photos or PDFs of the supplier's bill with this purchase.</p>`}
    ${b.can && (list.length < max || max === 1) ? buyFileBtns('data-pb', max > 1) : ''}</div>`;
  el.querySelectorAll('[data-pbv]').forEach(x => x.onclick = async () => {
    const f = list[+x.dataset.pbv];
    try {
      const r = await api('purchase_bill', { id: pid, file_id: f.id, ...(f.pdf ? { pdf: 1 } : {}) });
      if (r.url) window.open(r.url, '_system'); else sheet(`<h3>Supplier's bill</h3><img class="pic" src="${r.pic}" alt="Supplier's bill">`);
    } catch (e) { toast(e.message); }
  });
  el.querySelectorAll('[data-pb]').forEach(inp => inp.onchange = async () => {
    if (max === 1 && list.length && !await ask('Replace the bill kept with this purchase?')) { inp.value = ''; return; }
    const r = await sendEach(inp, max === 1 ? 1 : max - list.length, f => buyFile(f, b.max_mb), file => post('purchase_bill_save', { id: pid, file, add: 1 }), 'Bill saved with the purchase');
    if (r) show(r.bill);
  });
  el.querySelectorAll('[data-pbd]').forEach(x => x.onclick = async () => {
    if (!await ask('Remove this file from the purchase? It is deleted.')) return;
    try { const r = await post('purchase_bill_remove', { id: pid, file_id: list[+x.dataset.pbd].id }); toast('Removed'); show(r.bill || { ...b, has: false, pdf: false }); }
    catch (e) { toast(e.message); }
  });
}

// ---------- settings: company details, look, shops
// app 1.32 (V058): the login's ID card, the same look as the website's printable card
function idCardHtml(s) {
  const P = s.profile || {}, u = s.user || {};
  const av = u.photo && /^data:image\//.test(u.photo) ? `<img src="${u.photo}" alt="">` : `<span>${esc(((u.name || '?').trim().charAt(0) || '?').toUpperCase())}</span>`;
  return `<div class="idc"><div class="idc-top">${s.shop && s.shop.logo ? `<img src="${esc(s.shop.logo)}" alt="">` : ''}<div><b>${esc(s.shop ? s.shop.name : '')}</b><small>STAFF IDENTITY CARD</small></div></div>
    <div class="idc-body"><div class="idc-pic">${av}</div><div class="idc-who"><div class="n">${esc(u.name || '')}</div><div class="r">${esc(u.role || '')}</div>
      ${P.dob ? `<div class="kv"><span>Born</span>${dmy(P.dob)}</div>` : ''}${P.phone ? `<div class="kv"><span>Phone</span>${esc(P.phone)}</div>` : ''}</div></div>
    <div class="idc-no"><span>ID ${esc(P.id_no || '—')}</span>${P.blood_group ? `<span class="bl">🩸 ${esc(P.blood_group)}</span>` : ''}</div></div>`;
}
// app 1.31: the More menu — rows with a round icon, a title and a short line, grouped in cards
let setSec = '';
const SET_SECS = {
  profile: ['My profile', 'Photo, details, ID card'],
  lock: ['App lock', 'Fingerprint and PIN'],
  look: ['Look of the app', 'Light, dark, colour, background'],
  menu: ['Menu', 'Style, show, hide, arrange'],
  designs: ['Bill and receipt designs', 'Bill, receipt, WhatsApp picture'],
  company: ['Company & invoice', 'Details, logo, bill design, UPI'],
  messages: ['WhatsApp messages', 'Reminder texts sent to customers'],
  categories: ['Expense categories', 'Rent, salary, tea…'],
  users: ['Users', 'Logins, roles, what each one sees'],
  licence: ['Licence', 'Edition, trial, licence key'],
  shops: ['Shops on this phone', 'Switch, add or sign out'],
  printer: ['Receipt printer', 'Bluetooth 58 / 80 mm'],
  language: ['Languages', 'This phone, the shop, customers'],
  payin: ['UPI money received', 'Billora reads the payment message'],
  bank: ['Bank messages', 'Money in, money out, cheques'],
  alerts: ['Notifications', 'Morning reminders, evening closing'],
  app: ['Billora app', 'Updates, rate us, version'],
};
function settingsHub() {
  setSec = '';
  const main = frame('settings', { title: 'More', sub: S().shop.name });
  const s = S(), row = (href, icon, tone, t, d, extra = '') => `<a class="mrow" href="${href}"${extra}><span class="mi ${tone}">${ic(icon)}</span>
      <span class="grow"><b>${t}</b><small>${d}</small></span><span class="chev">›</span></a>`;
  const sec = (k, icon, tone) => row('#/settings/' + k, icon, tone, SET_SECS[k][0], SET_SECS[k][1]);
  const group = (title, rows) => rows.filter(Boolean).length ? `${title ? `<div class="mgroup">${title}</div>` : ''}<div class="mcard">${rows.filter(Boolean).join('')}</div>` : '';
  main.innerHTML = `<a class="mme" href="#/settings/profile"><span class="pf-av">${avatarHtml(s.user)}</span><span class="grow"><b>${esc(s.user.name)}</b>
      <small>${esc(s.user.username)} · ${esc(s.user.role || '')} · <span class="badge ed">${esc(edLabel(s.edition))}</span></small></span><span class="chev">›</span></a>
    <div class="mcard look"><div class="mgroup" style="margin:0 0 8px">Appearance</div>${chipGroup('mode', lookModes(), lookMode())}</div>
    ${group('Website', [row('#', 'globe', 'green', 'Shop website', esc(s.base.replace(/^https?:\/\//, '').replace(/\/$/, '')), ' data-web=""'),
      row('#', 'lock', 'blue', 'Website admin login', 'Billing, reports and settings on the web', ' data-web="admin/login"')])}
    ${group('Me', [sec('profile', 'users', 'blue'), sec('lock', 'finger', 'violet'), sec('look', 'sliders', 'teal'), !isRoute() && sec('menu', 'menu', 'orange')])}
    ${group('Money & work', [
      repOk() ? row('#/reports', 'chart', 'blue', 'Reports', 'Sales, products, customers, suppliers — tap for details') : '',
      can('reminders.view') ? row('#/reminders', 'bell', 'orange', 'Reminders', 'Cheques, payments, to-dos') : '',
      can('expenses.view') || can('expenses.add') ? row('#/expenses', 'expense', 'rose', 'Expenses', 'Shop spending, add with a receipt photo') : '',
    ])}
    ${group('Shop', [sec('company', 'shop', 'blue'), setTab('company') && sec('designs', 'file', 'violet'), setTab('messages') ? sec('messages', 'chat', 'green') : '', setTab('categories') ? sec('categories', 'expense', 'rose') : '',
      setTab('users') ? sec('users', 'users', 'violet') : '', setTab('licence') ? sec('licence', 'lock', 'orange') : '', sec('shops', 'globe', 'green')])}
    ${group('Printing & languages', [sec('printer', 'print', 'gray'), sec('language', 'globe', 'teal'), MSG_READING && can('payments.receive') && nativeHas('payList') ? sec('payin', 'qr', 'green') : '', bankHas() ? sec('bank', 'bank', 'blue') : '', sec('alerts', 'bell', 'orange')])}
    ${group('', [isRoute() ? '' : row('#/learn', 'help', 'blue', 'How to use', 'Lessons for beginners, on the real screens'), sec('app', 'star', 'violet'), row('#', 'file', 'gray', 'Privacy & terms', 'How Billora keeps your data', ' id="mterms"'),
      `<button class="mrow" id="mout"><span class="mi red">${ic('logout')}</span><span class="grow"><b>Sign out</b><small>${esc(s.shop.name)}</small></span></button>`])}
    <p class="small muted" style="text-align:center;margin:14px 0 4px">Billora ${APP_VERSION}</p>`;
  wireChips(main, (k, v) => { if (k === 'mode') lookModeSet(v); });
  $('#mterms').onclick = e => { e.preventDefault(); window.open(REG_BASE + 'terms', '_system'); };
  main.querySelectorAll('[data-web]').forEach(a => a.onclick = e => { e.preventDefault(); window.open(s.base + a.dataset.web, '_system'); });   // the phone's browser
  $('#mout').onclick = async () => {
    if (!await ask('Sign out of ' + s.shop.name + '?')) return;
    busy($('#mout'), true, 'Signing out…');
    try { await post('logout', {}); } catch (e) { /* signed out here anyway */ }
    shops.splice(cur, 1); cur = 0; saveShops(); go('#/login');
  };
}
routes.settings = async (sec) => {   // app 1.31: More = a short menu; each row opens its own page (#/settings/<sec>)
  if (!sec || !SET_SECS[sec]) return settingsHub();
  setSec = sec;
  // app 1.39: the website's Settings sections, each its own page (Company & invoice in full for those allowed to change it)
  if (!MSG_READING && (sec === 'bank' || sec === 'payin')) return go('#/settings');   // switched off until the Play Store (bank.js)
  if (SET_PAGES[sec] || (sec === 'company' && setTab('company'))) {
    const pm = frame('settings', { back: true, title: SET_SECS[sec][0], sub: SET_SECS[sec][1] });
    return (sec === 'company' ? companyFullPage : SET_PAGES[sec])(pm);
  }
  const main = frame('settings', { back: true, title: SET_SECS[sec][0], sub: SET_SECS[sec][1] });
  const s = S(), themed = s.themes !== false;
  main.innerHTML = `<div data-sec="profile" class="card" style="display:flex;gap:12px;align-items:center">${logoHtml(s.shop)}<div style="min-width:0"><div class="b">${esc(s.shop.name)}</div>
      <div class="small muted">${esc(s.user.name)} (${esc(s.user.username)}) · <span class="badge ed">${esc(edLabel(s.edition))}</span></div></div></div>
    <div data-sec="profile" class="card" id="prof"><h2>${ic('users')}My profile</h2><div style="display:flex;gap:14px;align-items:center"><span class="pf-av">${avatarHtml(s.user)}</span>
      <div style="min-width:0"><div class="b">${esc(s.user.name)}</div><div class="small muted">Your photo shows on the lock screen, Home and your reviews. A new one replaces the old.</div></div></div>
      <div class="btns" style="margin-top:10px"><label class="btn light">${ic('camera')}Take photo<input type="file" accept="image/*" capture="user" hidden data-myp></label>
        <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" hidden data-myp></label>${s.user.photo ? `<button class="btn light" id="mypdel">${ic('trash')}Remove</button>` : ''}</div></div>
    ${s.profile && s.profile.ready ? `<div data-sec="profile" class="idc-wrap">${idCardHtml(s)}</div>
    <div data-sec="profile" class="card" id="pdet"><h2>${ic('idcard')}My details</h2><form id="pform">
      <label class="field"><span>Name</span><input name="name" required maxlength="100" value="${esc(s.user.name)}" data-nofocus="1"></label>
      <div class="grid2"><label class="field"><span>Date of birth</span><input type="date" name="dob" value="${esc(s.profile.dob)}" max="${ymd(new Date())}" data-nofocus="1"></label>
        <label class="field"><span>Blood group</span><select name="blood_group"><option value="">—</option>${['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'].map(g => `<option ${s.profile.blood_group === g ? 'selected' : ''}>${g}</option>`).join('')}</select></label></div>
      <label class="field"><span>Phone</span><input name="phone" inputmode="tel" maxlength="15" value="${esc(s.profile.phone)}" data-nofocus="1"></label>
      <label class="field"><span>Emergency contact (name · phone)</span><input name="emergency_contact" maxlength="120" value="${esc(s.profile.emergency_contact)}" data-nofocus="1"></label>
      <label class="field"><span>Address</span><textarea name="address" rows="2" maxlength="255">${esc(s.profile.address)}</textarea></label>
      <div class="btns"><button class="btn">${ic('check')}Save</button><button type="button" class="btn light" id="idprint">${ic('print')}Print ID card</button></div></form></div>` : ''}
    <div data-sec="company" class="card"><h2>${ic('globe')}Website</h2><p class="small muted" style="margin:0 0 10px">${esc(s.base.replace(/^https?:\/\//, '').replace(/\/$/, ''))}</p>
      <div class="btns"><button class="btn light" data-web="">${ic('globe')}Shop website</button><button class="btn light" data-web="admin/login">${ic('lock')}Billing on the web</button></div></div>
    <div data-sec="company" class="card" id="co"><h2>Company details</h2><div class="spin"></div></div>
    <div data-sec="look" class="card"><h2>Look of the app</h2>
      <div class="field"><span>Mode</span>${chipGroup('mode', lookModes(), lookMode())}</div>
      <div class="field"><span>Colour</span><div class="swatches">${Object.entries(ACCENTS).filter(([k]) => accOk(k)).map(([k, v]) => `<button class="sw ${look.accent === k ? 'on' : ''}" data-acc="${k}" style="background:${v}" aria-label="${k}" ${themed ? '' : 'disabled'}></button>`).join('')}</div></div>
      ${bgCard(themed)}
      ${themed ? '' : `<div class="locked">${ic('lock')}Colours and backgrounds come with the Professional edition and above.</div>`}
    </div>
    <div data-sec="alerts" class="card" id="ntf"><h2>${ic('bell')}Morning notification</h2>
      ${nativeHas('setMorningBrief') ? `<div class="field">${chipGroup('ntOn', [['1', 'On'], ['0', 'Off']], notify.on ? '1' : '0')}</div>
      <label class="field"><span>Time</span><input type="time" id="ntTime" value="${esc(notify.time)}" data-nofocus="1"></label>
      <p class="small muted" style="margin:0 0 10px">Every day at this time: reminders due (cheques, payments, to-dos), money to collect from customers and suppliers to pay — for every shop signed in on this phone.</p>
      ${notify.on && !window.BilloraNative.notifyAllowed() ? `<div class="err">Notifications are blocked for Billora. <button class="btn light" id="ntAsk" style="margin-top:8px">Allow notifications</button></div>` : ''}
      <button class="btn light" id="ntTry">${ic('bell')}Show it now</button>`
      : '<p class="small muted" style="margin:0">Update the Billora app to get the morning notification.</p>'}</div>
    <div data-sec="alerts" class="card" id="eve"><h2>${ic('cash')}Evening closing summary</h2>
      ${nativeHas('setEveningBrief') ? `<div class="field">${chipGroup('evOn', [['1', 'On'], ['0', 'Off']], evening.on ? '1' : '0')}</div>
      <label class="field"><span>Time</span><input type="time" id="evTime" value="${esc(evening.time)}" data-nofocus="1"></label>
      <p class="small muted" style="margin:0 0 10px">Every evening: today's sales and bills, money collected by cash / UPI / card, expenses, what customers owe and low stock.</p>
      <button class="btn light" id="evTry">${ic('bell')}Show it now</button>` : '<p class="small muted" style="margin:0">Update the Billora app to get the evening summary.</p>'}</div>
    <div data-sec="printer" class="card" id="prt"><h2>${ic('print')}Receipt printer</h2>
      ${nativeHas('printRaw') ? `<p class="small muted" style="margin:0 0 8px">${printer() ? 'Printer: <b>' + esc(printer().name) + '</b>' : 'Pair the Bluetooth printer in the phone\'s Bluetooth settings first, then choose it here.'}</p>
      <div class="field"><span>Paper</span>${chipGroup('paper', [['32', '58 mm'], ['48', '80 mm']], String((printer() || store.get('paper', {})).width || 32))}</div>
      <div class="btns"><button class="btn light" id="prPick">${ic('print')}${printer() ? 'Change printer' : 'Choose printer'}</button>${printer() ? `<button class="btn light" id="prTest">${ic('print')}Test print</button>` : ''}</div>`
      : '<p class="small muted" style="margin:0">Update the Billora app to print on a Bluetooth printer.</p>'}</div>
    <div data-sec="shops" class="card"><h2>Shops on this phone</h2><div class="list" style="box-shadow:none;margin:0">${shops.map((x, i) => `<button class="row" data-shop="${i}" style="padding-left:0;padding-right:0">${logoHtml(x.shop)}
      <span class="grow"><div class="t">${esc(x.shop.name)}</div><div class="d">${esc(x.base.replace(/^https?:\/\//, '').replace(/\/$/, ''))} · ${esc(x.user?.username || '')}${x.token ? '' : ' · signed out'}</div></span>${i === cur ? ic('check') : ''}</button>`).join('')}</div>
      <div class="btns"><a class="btn light" href="#/login" id="addshop">${ic('plus')}Add shop</a><button class="btn light" id="out">${ic('logout')}Sign out</button></div></div>
    <div data-sec="lock" class="card"><h2>${ic('lock')}App lock</h2><p class="small muted" style="margin:-4px 0 10px">Billora asks for your fingerprint or PIN when it opens, and after ${LOCK_AFTER_MIN} minutes away.</p>
      ${lockPolicy().required === false ? `<label class="row" style="padding:6px 0"><span class="grow">${ic('lock')} App lock on</span><input type="checkbox" id="lkon" ${lockGet() && !lockGet().off ? 'checked' : ''}></label>`
        : '<p class="small muted" style="margin:0 0 6px">Your admin keeps the app lock on for your login.</p>'}
      ${lockGet() && lockGet().off ? '' : lockPolicy().bio === false ? '<p class="small muted">Fingerprint unlock is switched off by your admin — PIN only.</p>'
        : bioState() === 'ready' ? `<label class="row" style="padding:6px 0"><span class="grow">${ic('finger')} Unlock with fingerprint</span><input type="checkbox" id="lkbio" ${lockGet()?.bio ? 'checked' : ''}></label>`
        : bioState() === 'none_enrolled' ? '<p class="small muted">Add a fingerprint in the phone\'s Settings to unlock with it.</p>' : ''}
      ${lockGet() && lockGet().off ? '' : `<div class="btns"><button class="btn light" id="lkpin">${ic('lock')}Change PIN</button><button class="btn light" id="lknow">${ic('lock')}Lock now</button></div>`}</div>
    <div data-sec="app" class="card"><h2>${ic('star')}Billora app</h2><div class="btns"><button class="btn light" id="rate">${ic('star')}Rate Billora</button><button class="btn light updchk${updReady() ? ' has' : ''}" id="updchk">${ic('refresh')}Check for update<i class="rdot" aria-label="New version"></i></button></div></div>
    <div data-sec="app">${creditHtml()}<p class="small muted" style="text-align:center;margin:0">Version ${APP_VERSION}</p></div>`;
  main.querySelectorAll('[data-sec]').forEach(c => { if (c.dataset.sec !== sec) c.hidden = true; });
  if ($('#lkpin')) $('#lkpin').onclick = () => lockShow('setup');
  if ($('#lknow')) $('#lknow').onclick = () => lockShow('unlock');
  if ($('#lkon')) $('#lkon').onchange = async e => {   // app 1.32: only when the website allows this login to switch it off
    if (e.target.checked) { store.set('lock', null); lockShow('setup'); setTimeout(() => routes.settings(setSec), 400); return; }
    if (!await ask('Switch off the app lock? Anyone holding this phone can open Billora.')) { e.target.checked = true; return; }
    store.set('lock', { off: true }); toast('App lock off'); routes.settings(setSec);
  };
  if ($('#lkbio')) $('#lkbio').onchange = e => { const L = lockGet(); if (L) { L.bio = e.target.checked; store.set('lock', L); toast(L.bio ? 'Fingerprint on' : 'Fingerprint off — PIN only'); } };
  $('#rate').onclick = reviewSheet;
  updPaint(); if (updStage() >= 0 && updStage() < 100 && !updTimer) updWatch();
  $('#updchk').onclick = () => checkUpdate(true);
  main.querySelectorAll('[data-web]').forEach(b => b.onclick = () => window.open(s.base + b.dataset.web, '_system'));   // the phone's browser
  wireChips(main, (k, v) => {
    if (k === 'mode') lookModeSet(v);
    if (k === 'evOn') { evening.on = v === '1'; store.set('evening', evening); syncBrief(); if (evening.on && nativeHas('askNotify')) window.BilloraNative.askNotify(); toast(evening.on ? 'Evening summary on · ' + evening.time : 'Evening summary off'); }
    if (k === 'paper') { const w = +v; const p = printer(); if (p) store.set('printer', { ...p, width: w }); store.set('paper', { width: w }); toast(w === 48 ? '80 mm paper' : '58 mm paper'); }
    if (k === 'ntOn') { notify.on = v === '1'; store.set('notify', notify); syncBrief(); if (notify.on) window.BilloraNative.askNotify(); toast(notify.on ? 'Morning notification on · ' + notify.time : 'Morning notification off'); }
  });
  if ($('#ntTime')) $('#ntTime').onchange = e => { if (!e.target.value) return; notify.time = e.target.value; store.set('notify', notify); syncBrief(); toast('Every day at ' + notify.time); };
  if ($('#ntAsk')) $('#ntAsk').onclick = () => window.BilloraNative.askNotify();
  if ($('#evTime')) $('#evTime').onchange = e => { if (!e.target.value) return; evening.time = e.target.value; store.set('evening', evening); syncBrief(); toast('Every evening at ' + evening.time); };
  if ($('#evTry')) $('#evTry').onclick = () => { if (!window.BilloraNative.notifyAllowed()) return window.BilloraNative.askNotify(); window.BilloraNative.testEvening(); toast('Getting today\'s closing…'); };
  if ($('#prPick')) $('#prPick').onclick = pickPrinter;
  if ($('#prTest')) $('#prTest').onclick = async e => {
    const btn = e.currentTarget, W = printer().width || 32, x = Esc(W);
    x.align('c').bold(true).size(2).text('Billora').size(0).bold(false).text(S().shop.name).line().text('Test print · ' + (W === 48 ? '80' : '58') + ' mm').text(new Date().toLocaleString('en-IN')).feed(3).cut();
    busy(btn, true, 'Printing…');
    try { await printBytes(x.bytes()); toast('Printed'); } catch (err) { toast(err.message); } finally { busy(btn, false); }
  };
  main.querySelectorAll('[data-myp]').forEach(inp => inp.onchange = async () => {   // app 1.30: my own photo
    const f = inp.files[0]; inp.value = '';
    if (!f) return;
    let photo; try { photo = await photoCrop(f); } catch (e) { return toast('This photo could not be read'); }   // app 1.48: square crop (crop.js)
    if (!photo) return;
    toast('Saving your photo…');
    try { const r = await post('my_photo', { photo }); S().user.photo = r.photo; saveShops(); toast('Photo saved'); routes.settings(sec); } catch (e) { toast(e.message); }
  });
  if ($('#mypdel')) $('#mypdel').onclick = async () => {
    if (!await ask('Remove your photo?')) return;
    try { await post('my_photo', { remove: 1 }); S().user.photo = null; saveShops(); toast('Photo removed'); routes.settings(sec); } catch (e) { toast(e.message); }
  };
  if ($('#pform')) $('#pform').onsubmit = async e => {   // app 1.32 (V058): my details
    e.preventDefault();
    const btn = e.submitter || $('#pform button'); busy(btn, true, 'Saving…');
    try { const r = await post('profile_save', Object.fromEntries(new FormData(e.target).entries())); S().user.name = r.name; S().profile = r.profile; saveShops(); toast('Saved'); routes.settings(setSec); }
    catch (err) { toast(err.message); busy(btn, false); }
  };
  if ($('#idprint')) $('#idprint').onclick = () => window.open(s.base + 'admin/profile.php?card=1', '_system');   // the website's print page (sign in there once)
  if ($('#ntTry')) $('#ntTry').onclick = () => {
    if (!window.BilloraNative.notifyAllowed()) return window.BilloraNative.askNotify();
    window.BilloraNative.testBrief(); toast('Getting today\'s summary…');
  };
  main.querySelectorAll('[data-acc]').forEach(b => b.onclick = () => { look.accent = b.dataset.acc; store.set('look', look); applyLook(); routes.settings(sec); });
  bgWire(main, () => { const y = scrollY; routes.settings(sec); setTimeout(() => scrollTo(0, y), 0); });
  main.querySelectorAll('[data-shop]').forEach(b => b.onclick = () => { cur = +b.dataset.shop; saveShops(); applyLook(); go(S().token ? '#/home' : '#/login'); });
  $('#addshop').onclick = e => { e.preventDefault(); cur = shops.length; saveShops(); go('#/login'); };
  $('#out').onclick = async () => {
    if (!await ask('Sign out of ' + s.shop.name + '?')) return;
    busy($('#out'), true, 'Signing out…');
    try { await post('logout', {}); } catch (e) { /* signed out here anyway */ }
    shops.splice(cur, 1); cur = 0; saveShops(); go('#/login');
  };
  if (sec === 'company') companyCard();
};

// ---------- app 1.39: Settings like the website — Licence, Company & invoice, WhatsApp messages, Expense categories, Users, Languages
const setTab = k => !!(S() && S().settings && S().settings[k]);
/** Camera + gallery buttons for one picture (data-pic = what it is for). */
const picBtns = (k, cap = 'environment') => `<label class="btn light sm">${ic('camera', 'sm')}Camera<input type="file" accept="image/*" capture="${cap}" hidden data-pic="${k}"></label>
  <label class="btn light sm">${ic('image', 'sm')}Gallery<input type="file" accept="image/*" hidden data-pic="${k}"></label>`;
const onOff = (id, on, label, help = '') => `<label class="row setrow"><span class="grow"><b>${label}</b>${help ? `<small class="muted">${help}</small>` : ''}</span><input type="checkbox" id="${id}" ${on ? 'checked' : ''}></label>`;

/** Licence: edition, trial left; the admin enters a key here (also from the lock screen when the trial is over). */
async function licencePage(main) {
  main.innerHTML = '<div class="card"><div class="spin"></div></div>';
  let r; try { r = (await api('licence')).licence; } catch (e) { return showError(main, e, () => licencePage(main)); }
  const st = { server: 'Licence server — makes the keys of every other copy', active: 'Licensed' + (r.key ? ' · ' + r.key : '') + (r.since ? ' · since ' + r.since : ''),
    demo: (r.trial ? 'Free trial' : 'Demo') + ' · ' + r.left + ' left', expired: r.trial ? 'Free trial is over' : 'Demo is over', revoked: 'Licence cancelled by your software provider', invalid: 'Licence invalid — enter the key again' }[r.status] || r.status;
  main.innerHTML = `<div class="card lic ${r.locked ? 'bad' : ''}"><h2>${ic('lock')}${esc(r.label)} edition</h2><p class="small ${r.locked ? '' : 'muted'}" style="margin:0">${esc(st)}</p></div>
    ${r.can_activate ? `<div class="card"><h2>${ic('check')}Enter a licence key</h2><form id="lkf">
      <label class="field"><span>Licence key</span><input name="key" required autocapitalize="characters" autocomplete="off" spellcheck="false" placeholder="VPRO-… / VENT-… / VPRM-…" data-nofocus="1"></label>
      <label class="row setrow"><input type="checkbox" name="agree" value="1" required><span class="grow small">I have read and agree to the <a href="#" id="lkterms">Terms &amp; Conditions</a></span></label>
      <button class="btn" type="submit">${ic('check')}Activate</button></form>
      <p class="small muted" style="margin:10px 0 0">The edition comes from the key. Your data stays as it is.</p></div>` : '<div class="card"><p class="small muted" style="margin:0">Only the admin can change the licence.</p></div>'}
    ${r.status !== 'server' ? `<div class="mgroup">Editions</div>${r.editions.map(e => `<div class="card ed-card ${e.code === r.edition ? 'on' : ''}"><div class="b">${esc(e.label)}${e.code === r.edition ? ' · <span class="badge ed">yours</span>' : ''}</div>
      <p class="small muted" style="margin:2px 0 6px">${esc(e.desc)}</p><ul class="small" style="margin:0;padding-left:18px">${e.points.map(p => `<li>${esc(p)}</li>`).join('')}</ul></div>`).join('')}` : ''}
    <button class="btn light" id="lkweb">${ic('globe')}Open the licence page on the website</button>`;
  $('#lkweb').onclick = () => window.open(r.web_url, '_system');
  if ($('#lkterms')) $('#lkterms').onclick = e => { e.preventDefault(); window.open(r.terms_url, '_system'); };
  if ($('#lkf')) $('#lkf').onsubmit = e => { e.preventDefault(); licenceActivate(e.target, () => licencePage(main)); };
}
async function licenceActivate(f, done) {
  const btn = $('button[type=submit]', f); busy(btn, true, 'Checking the key…');
  try {
    const x = await post('licence_activate', { key: f.key.value.trim(), agree: f.agree.checked ? 1 : 0 });
    Object.assign(S(), { edition: x.edition, perms: x.perms, themes: x.themes, settings: x.settings, ai: x.ai || {}, langs: x.langs || S().langs }); saveShops(); applyLook();
    $('#lockscr')?.remove(); toast(x.message || 'Licence activated'); done && done();
  } catch (err) { $('.err', f)?.remove(); f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`); busy(btn, false); }
}
/** From the lock screen (trial over): the key in a sheet. */
function licenceKeySheet() {
  const card = sheet(`<h3>${ic('lock')}Enter your licence key</h3><form>
    <label class="field"><span>Licence key</span><input name="key" required autocapitalize="characters" autocomplete="off" spellcheck="false" placeholder="VPRO-… / VENT-… / VPRM-…"></label>
    <label class="row setrow"><input type="checkbox" name="agree" value="1" required><span class="grow small">I agree to the Terms &amp; Conditions</span></label>
    <button class="btn" type="submit">${ic('check')}Activate</button></form>`);
  $('#sheet').style.zIndex = 56;   // above the lock screen
  $('form', card).onsubmit = e => { e.preventDefault(); licenceActivate(e.target, async () => { await closeSheet(); route(); }); };
}

/** Company & invoice: everything of the website's tab. */
async function companyFullPage(main) {
  main.innerHTML = '<div class="card"><div class="spin"></div></div>';
  let c; try { c = (await api('company_full')).company; } catch (e) { return showError(main, e, () => companyFullPage(main)); }
  const f = c.fields, F = (k, l, extra = '') => `<label class="field"><span>${l}</span><input name="${k}" value="${esc(f[k])}" ${extra} data-nofocus="1"></label>`,
    T = (k, l, rows = 2, ph = '') => `<label class="field"><span>${l}</span><textarea name="${k}" rows="${rows}" placeholder="${esc(ph)}">${esc(f[k])}</textarea></label>`;
  const pic = (k, label, src, help) => `<div class="pic-set"><div class="b">${label}</div><div class="pic-box">${src ? `<img src="${esc(src)}" alt="">` : `<span class="small muted">None</span>`}</div>
    <div class="btns">${picBtns(k)}${src ? `<button type="button" class="btn light sm" data-picdel="${k}">${ic('trash', 'sm')}Remove</button>` : ''}</div><p class="small muted" style="margin:4px 0 0">${help}</p></div>`;
  main.innerHTML = `<div class="card"><h2>${ic('image')}Logo, signature, payment QR</h2>
      ${pic('logo', 'Shop logo', c.logo, 'Printed on bills, quotations and reports.')}
      ${pic('signature', 'Authorised signature', c.signature, 'Printed on the GST bill. A photo of the signature on white paper works.')}
      ${pic('payqr', 'Payment QR (GPay / PhonePe / bank)', c.payqr, 'A screenshot of your QR, cut to the square code. Bills print it with the amount due.')}</div>
    <form id="cff">
    <div class="card"><h2>${ic('shop')}Shop details</h2>
      ${F('company_name', 'Shop name', 'required')}${F('company_tagline', 'Tagline (under the name on the bill)')}
      ${T('company_address', 'Address', 3)}
      <div class="grid2">${F('company_phone', 'Phone', 'inputmode="tel"')}${F('company_gstin', 'GSTIN', 'autocapitalize="characters"')}</div>
      ${F('company_email', 'Email', 'inputmode="email" autocapitalize="off"')}
      <div class="grid2">${F('company_state', 'State')}${F('company_state_code', 'State code', 'inputmode="numeric"')}</div>
      ${F('country_code', 'Country code (phone)', 'inputmode="numeric"')}</div>
    <div class="card"><h2>${ic('sliders')}Features</h2><p class="small muted" style="margin:-4px 0 8px">Turn on what your business needs. Turning one off only hides it — nothing is removed.</p>
      ${c.features.map(x => onOff('ft_' + x.key, x.on, esc(x.label), esc(x.help))).join('')}
      ${c.words.map(w => `<label class="field"><span>${esc(w.label)}</span><select name="w_${w.key}">${w.choices.map(o => `<option value="${esc(o.key)}" ${o.key === w.value ? 'selected' : ''}>${esc(o.label)}</option>`).join('')}</select></label>`).join('')}</div>
    <div class="card"><h2>${ic('bill')}Bills</h2>
      <div class="grid2">${F('invoice_prefix', 'Bill number prefix')}${F('quote_prefix', 'Quotation prefix')}</div>
      <p class="small muted" style="margin:-6px 0 10px">GST bills: ${esc(c.prefix_example)}, /2 …</p>
      <a class="linkrow" href="#/settings/designs" style="margin:0 0 12px">${ic('file')}<span class="grow">Bill and receipt designs</span>${ic('back', 'chev')}</a>
      <label class="field"><span>Language of bills and messages to customers</span><select name="bill_lang" translate="no">${c.langs.map(l => `<option value="${esc(l.code)}" ${l.code === c.bill_lang ? 'selected' : ''}>${esc(l.name)}</option>`).join('')}</select></label>
      ${onOff('ask', c.send_lang_ask, 'Ask the language every time I send', 'Bill, receipt, statement, due reminder')}
      ${c.serials !== null ? onOff('sn', c.serials, 'Serial number box on every product line', 'Off: only products with "Has serial numbers"') : ''}
      ${c.imei != null ? onOff('imei', c.imei, 'Mobile phones: IMEI numbers', 'Serial numbers are called serial / IMEI; a photo finds the IMEI numbers for you to confirm') : ''}
      ${c.warranty != null ? onOff('war', c.warranty, 'Warranty claims', 'Take in products under warranty, track what went to the company, and let customers claim and track on your website') : ''}
      ${T('invoice_declaration', 'Declaration (Classic design)', 2, 'We declare that this invoice shows the actual price of the goods described and that all particulars are true and correct.')}
      ${T('invoice_terms', 'Terms & conditions')}${T('bank_details', 'Bank details (on the bill)')}</div>
    <div class="card"><h2>${ic('qr')}UPI scan & pay</h2>
      ${F('upi_id', 'UPI ID', 'autocapitalize="off" placeholder="shopname@okaxis"')}${F('upi_name', 'Payee name (optional)')}
      <p class="small muted" style="margin:0">${c.payqr && c.payqr_amount ? 'Bills print your QR with the amount filled in.' : c.payqr ? 'Bills print your uploaded QR.' : c.upi_qr ? 'Without a QR picture, bills print a QR made from this UPI ID with the amount filled in.' : 'No QR on bills yet.'}</p>
      ${c.upi_qr ? `<img src="${esc(c.upi_qr)}" alt="UPI QR" style="width:110px;height:110px;margin-top:8px;border-radius:8px">` : ''}</div>
    <button class="btn" type="submit">${ic('check')}Save</button><p class="small muted">For the whole shop — the website too. Saved bills are made again with the new details.</p></form>`;
  wireChips(main);
  const fm = $('#cff');
  fm.onsubmit = async e => {
    e.preventDefault();
    const btn = $('button[type=submit]', fm), b = {};
    for (const [k, v] of new FormData(fm).entries()) if (!k.startsWith('w_')) b[k] = v;
    b.features = Object.fromEntries(c.features.map(x => [x.key, $('#ft_' + x.key).checked ? 1 : 0]));
    b.words = Object.fromEntries(c.words.map(w => [w.key, fm['w_' + w.key].value]));
    b.send_lang_ask = $('#ask').checked ? 1 : 0;
    if ($('#sn')) b.serials_all_lines = $('#sn').checked ? 1 : 0;
    if ($('#war')) b.warranty_on = $('#war').checked ? 1 : 0;   // app 1.79
    if ($('#imei')) b.serials_imei = $('#imei').checked ? 1 : 0;   // app 1.74
    busy(btn, true, 'Saving…');
    try {
      const x = await post('company_save_full', b);
      Object.assign(S(), { shop: x.shop, send_lang: x.send_lang }); if (x.langs) S().langs = x.langs; saveShops(); refreshMe();
      toast(x.warn || 'Saved'); companyFullPage(main);
    } catch (err) { toast(err.message); busy(btn, false); }
  };
  main.querySelectorAll('[data-pic]').forEach(inp => inp.onchange = async () => {
    const file = inp.files[0]; inp.value = ''; if (!file) return;
    toast('Saving the picture…');
    try { const x = await post('company_image', { kind: inp.dataset.pic, image: await shrink(file, inp.dataset.pic === 'payqr' ? 900 : 800) }); S().shop = x.shop; saveShops(); toast('Saved'); companyFullPage(main); }
    catch (err) { toast(err.message); }
  });
  main.querySelectorAll('[data-picdel]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove this picture?')) return;
    try { const x = await post('company_image_remove', { kind: b.dataset.picdel }); S().shop = x.shop; saveShops(); toast('Removed'); companyFullPage(main); } catch (err) { toast(err.message); }
  });
}

/** WhatsApp messages: the texts of the reminders (same as the website). */
async function msgPage(main, saved) {
  main.innerHTML = '<div class="card"><div class="spin"></div></div>';
  let r; try { r = saved || await api('msg_templates'); } catch (e) { return showError(main, e, () => msgPage(main)); }
  // one tab per message; its texts (reminders) are in their own tab. An older shop website has no 'service' tab: those texts stay with the reminder
  const K = r.kinds || [], has = k => K.some(x => x.key === k), serv = m => m.key.startsWith('service_msg');
  const texts = L => L.length ? `<p class="small muted" style="margin:8px 0 10px">You can use: ${r.placeholders.map(p => `<code>${esc(p)}</code>`).join(' ')}</p>${L.map(m => `<label class="field"><span>${esc(m.label)}</span><textarea name="${esc(m.key)}" rows="3" placeholder="${esc(m.hint)}" translate="no">${esc(m.value)}</textarea>
      ${m.hint ? '<small class="muted">Empty = the text shown in grey.</small>' : ''}</label>`).join('')}` : '';
  const M = r.messages.filter(m => !m.hidden), textsOf = k => k === 'service' ? texts(M.filter(serv)) : k === 'reminder' ? texts(M.filter(m => !serv(m) || !has('service'))) : '';
  let tab = has(msgPage.tab) ? msgPage.tab : K.length ? K[0].key : '';
  const IC = { bill: 'bill', collection: 'rupee', statement: 'wallet', reminder: 'bell', qr: 'qr', supplier: 'rupee', purchase: 'truck', account: 'wallet' };
  main.innerHTML = `<form id="mtf">${K.length ? `<div class="card">${onOff('wmz', r.wa_msg && r.wa_msg.zeros, 'Write .00 after amounts', 'Off: 2,500 · On: 2,500.00')}${r.wa_msg && 'direct' in r.wa_msg ? onOff('wmd', r.wa_msg.direct, "Open the customer's chat", 'For bills and payment receipts. Off: you choose the contact in WhatsApp.') : ''}</div>
    <div class="chips" style="margin-bottom:12px">${K.map(k => `<button type="button" class="chip ${k.key === tab ? 'on' : ''}" data-wmt="${k.key}">${esc(k.title)}</button>`).join('')}</div>` : `<div class="card"><h2>${ic('chat')}Reminder texts</h2>${texts(M)}</div>`}${K.map(k => `<div class="card wmk" data-wmc="${k.key}" ${k.key === tab ? '' : 'hidden'}><h2>${ic(IC[k.key] || 'chat')}<span>${esc(k.title)}</span></h2>
      <label class="row setrow"><span class="grow"><b>Share with text</b><small class="muted">${esc(k.about)}</small></span><input type="checkbox" data-wmon="${k.key}" ${k.on ? 'checked' : ''}></label>
      <div data-wmb="${k.key}" ${k.on ? '' : 'hidden'}>${k.parts.length ? `<div class="field" style="margin-top:8px"><span>What to write in it</span><div class="chips wmp">${k.parts.map(p => `<button type="button" class="chip ${p.on ? 'on' : ''}" data-wmp="${k.key}.${p.key}">${esc(p.label)}</button>`).join('')}</div></div>` : ''}${textsOf(k.key)}
        <label class="field"><span>Your own line at the end (optional)</span><textarea rows="2" maxlength="500" data-wmf="${k.key}" data-nofocus="1" translate="no">${esc(k.foot)}</textarea></label>
        ${k.sample ? `<details class="wms"><summary>See an example</summary><pre translate="no">${esc(k.sample)}</pre></details>` : ''}</div>
      <p class="small muted" data-wmx="${k.key}" ${k.on ? 'hidden' : ''}>Off: the picture or PDF goes alone, without a text.</p></div>`).join('')}
    <button class="btn" type="submit">${ic('check')}Save</button></form>`;
  main.querySelectorAll('[data-wmt]').forEach(b => b.onclick = () => {
    msgPage.tab = b.dataset.wmt;   // still open after Save
    main.querySelectorAll('[data-wmt]').forEach(x => x.classList.toggle('on', x === b)); main.querySelectorAll('[data-wmc]').forEach(x => { x.hidden = x.dataset.wmc !== b.dataset.wmt; });
  });
  main.querySelectorAll('[data-wmp]').forEach(b => b.onclick = () => b.classList.toggle('on'));
  main.querySelectorAll('[data-wmon]').forEach(c => c.onchange = () => { $(`[data-wmb="${c.dataset.wmon}"]`, main).hidden = !c.checked; $(`[data-wmx="${c.dataset.wmon}"]`, main).hidden = c.checked; });
  $('#mtf').onsubmit = async e => {
    e.preventDefault(); const btn = $('button[type=submit]', e.target); busy(btn, true, 'Saving…');
    const wm = { zeros: $('#wmz', main) && $('#wmz', main).checked ? 1 : 0, ...($('#wmd', main) ? { direct: $('#wmd', main).checked ? 1 : 0 } : {}) };
    (r.kinds || []).forEach(k => { wm[k.key] = { on: $(`[data-wmon="${k.key}"]`, main).checked ? 1 : 0, foot: $(`[data-wmf="${k.key}"]`, main).value, p: {} }; });
    main.querySelectorAll('[data-wmp]').forEach(b => { const [k, p] = b.dataset.wmp.split('.'); wm[k].p[p] = b.classList.contains('on') ? 1 : 0; });
    try {
      const x = await post('msg_templates_save', { ...Object.fromEntries(new FormData(e.target).entries()), ...(r.kinds ? { wm } : {}) });
      if (x.wa_msg) { S().wa_msg = x.wa_msg; saveShops(); }
      toast('Messages saved'); msgPage(main, x);
    } catch (err) { toast(err.message); busy(btn, false); }
  };
}

/** Expense categories. */
async function catPage(main, list) {
  if (!list) { main.innerHTML = '<div class="card"><div class="spin"></div></div>'; try { list = (await api('exp_cats')).categories; } catch (e) { return showError(main, e, () => catPage(main)); } }
  main.innerHTML = `<form id="ecf" class="card" style="display:flex;gap:8px;align-items:flex-end"><label class="field" style="flex:1;margin:0"><span>New category</span><input name="name" required maxlength="100" placeholder="Rent, tea, transport…"></label>
      <button class="btn" type="submit" style="width:auto">${ic('plus')}Add</button></form>
    <div class="list">${list.length ? list.map(c => `<div class="row"><span class="grow">${esc(c.name)}</span><button class="icon-btn" data-del="${c.id}" aria-label="Remove">${ic('trash')}</button></div>`).join('') : '<div class="empty">No categories yet.</div>'}</div>`;
  $('#ecf').onsubmit = async e => {
    e.preventDefault();
    try { const x = await post('exp_cat_add', { name: e.target.name.value }); toast('Category added'); catPage(main, x.categories); } catch (err) { toast(err.message); }
  };
  main.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove this category?')) return;
    try { const x = await post('exp_cat_del', { id: +b.dataset.del }); toast('Removed'); catPage(main, x.categories); } catch (err) { toast(err.message); }
  });
}

/** Users: add, edit, role, on / off, password, app lock, photo, their customers & suppliers. What a role may do: on the website. */
async function usersPage(main, data) {
  if (!data) { main.innerHTML = '<div class="card"><div class="spin"></div></div>'; try { data = await api('users'); } catch (e) { return showError(main, e, () => usersPage(main)); } }
  const D = data;
  main.innerHTML = `${D.roles_web ? `<button class="card mrow-card" id="rolesweb">${ic('lock')}<span class="grow"><b>Roles & privileges</b><small>${D.roles_app ? 'What each role may do, on the website and in the app' : 'What each role may open and do — opens on the website'}</small></span><span class="chev">›</span></button>`
      : `<div class="card"><p class="small muted" style="margin:0">Your edition uses the built-in Admin and Staff roles${D.limit ? ' and up to ' + D.limit + ' logins' : ''}. Choosing what each role may do comes with the Enterprise edition.</p></div>`}
    <div class="btns">${D.can_add ? `<button class="btn" id="uadd">${ic('plus')}Add login</button>` : `<div class="err">Your edition allows ${D.limit} logins. <a href="#/settings/licence">Upgrade</a></div>`}</div>
    <div class="list">${D.users.map(u => `<button class="row" data-u="${u.id}"><span class="pf-av sm">${u.photo ? `<img src="${esc(u.photo)}" alt="">` : `<span>${esc((u.name || '?').trim().charAt(0).toUpperCase())}</span>`}</span>
      <span class="grow"><div class="t">${esc(u.name)}${u.me ? ' · you' : ''}</div><div class="d">${esc(u.username)}${u.email ? ' · ' + esc(u.email) : ''} · ${esc(u.role_name)}${u.active ? '' : ' · <b class="bad">off</b>'}${u.scope ? ' · own customers only' : ''}</div></span><span class="chev">›</span></button>`).join('')}</div>`;
  if ($('#rolesweb')) $('#rolesweb').onclick = () => D.roles_app ? go('#/roles') : window.open(D.roles_web, '_system');
  if ($('#uadd')) $('#uadd').onclick = () => userSheet(null, D, main);
  main.querySelectorAll('[data-u]').forEach(b => b.onclick = () => userSheet(D.users.find(u => u.id === +b.dataset.u), D, main));
}
function userSheet(u, D, main) {
  const roleSel = `<label class="field"><span>Role</span><select name="role" ${u && u.me ? 'disabled' : ''}>${D.roles.map(r => `<option value="${esc(r.slug)}" ${(u ? u.role : 'staff') === r.slug ? 'selected' : ''}>${esc(r.name)}</option>`).join('')}</select>
    ${u && u.me ? '<small class="muted">You cannot change your own role.</small>' : ''}</label>`;
  const card = sheet(`<h3>${ic('users')}${u ? esc(u.name) : 'New login'}</h3><form>
    <label class="field"><span>Full name</span><input name="name" maxlength="100" value="${esc(u ? u.name : '')}" data-nofocus="1"></label>
    ${u ? `<p class="small muted" style="margin:-4px 0 10px">Username: <b>${esc(u.username)}</b></p>` : `<label class="field"><span>Username</span><input name="username" required minlength="3" autocapitalize="off" autocomplete="off"></label>
      <label class="field"><span>Password</span><input name="password" required minlength="4" autocomplete="new-password"></label>`}
    ${D.email ? `<label class="field"><span>Email (optional — sign in with it, also in the app)</span><input name="email" type="email" inputmode="email" autocapitalize="off" value="${esc(u ? u.email : '')}"></label>` : ''}
    ${roleSel}
    <button class="btn" type="submit">${ic('check')}${u ? 'Save' : 'Create login'}</button></form>
    ${u ? `<div class="sheet-acts" style="flex-wrap:wrap">
      ${u.me ? '' : `<button class="btn light" id="utog">${u.active ? 'Switch off' : 'Switch on'}</button>`}
      <button class="btn light" id="upw">${ic('lock')}New password</button>
      ${u.role !== 'admin' ? `<button class="btn light" id="uscope">${ic('users')}Customers & suppliers</button>` : ''}
      ${u.lock ? `<button class="btn light" id="ulock">${ic('finger')}App lock</button>` : ''}
      ${picBtns('u', 'user')}${u.photo ? `<button class="btn light" id="uphdel">${ic('trash')}Photo</button>` : ''}</div>` : ''}`);
  const done = (x, msg) => { toast(x.message || msg || 'Saved'); usersPage(main, x); };
  $('form', card).onsubmit = async e => {
    e.preventDefault(); const btn = $('button[type=submit]', e.target), b = Object.fromEntries(new FormData(e.target).entries());
    if (u) b.id = u.id;
    busy(btn, true, 'Saving…');
    try { const x = await post('user_save', b); await closeSheet(); done(x); if (!u) { const nu = x.users.find(z => z.username === b.username); if (nu && nu.role !== 'admin' && await ask('Limit ' + (nu.name || nu.username) + ' to their own customers, suppliers and products?')) userScopeSheet(nu, main); } }
    catch (err) { $('.err', card)?.remove(); $('form', card).insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`); busy(btn, false); }
  };
  if (!u) return;
  if ($('#utog', card)) $('#utog', card).onclick = async () => { if (!await ask((u.active ? 'Switch off' : 'Switch on') + ' ' + u.name + '?')) return; try { const x = await post('user_toggle', { id: u.id }); await closeSheet(); done(x); } catch (err) { toast(err.message); } };
  $('#upw', card).onclick = async () => {
    const pw = await askText('New password for ' + u.name + ' (at least 4 characters):'); if (!pw) return;
    try { const x = await post('user_pw', { id: u.id, password: pw }); await closeSheet(); done(x); } catch (err) { toast(err.message); }
  };
  if ($('#uscope', card)) $('#uscope', card).onclick = async () => { await closeSheet(); userScopeSheet(u, main); };
  if ($('#ulock', card)) $('#ulock', card).onclick = async () => {
    await closeSheet();
    const c2 = sheet(`<h3>${ic('finger')}App lock · ${esc(u.name)}</h3>
      ${onOff('lkreq', u.lock.required, 'App lock required', 'Off = they may switch it off in the app')}
      ${onOff('lkbio2', u.lock.bio, 'May unlock with fingerprint', 'Off = PIN only')}
      <div class="sheet-acts"><button class="btn" id="lksave">${ic('check')}Save</button><button class="btn light" id="lkreset">Reset PIN</button></div>
      ${u.lock.reset ? `<p class="small muted">Last reset ${esc(u.lock.reset)}</p>` : ''}`);
    $('#lksave', c2).onclick = async () => { try { const x = await post('user_lock', { id: u.id, required: $('#lkreq', c2).checked ? 1 : 0, bio: $('#lkbio2', c2).checked ? 1 : 0 }); await closeSheet(); done(x); } catch (err) { toast(err.message); } };
    $('#lkreset', c2).onclick = async () => { if (!await ask('Reset the app PIN of ' + u.name + '? Their phones ask for the password and a new PIN.')) return; try { const x = await post('user_lock', { id: u.id, reset: 1 }); await closeSheet(); done(x); } catch (err) { toast(err.message); } };
  };
  card.querySelectorAll('[data-pic]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = ''; if (!f) return;
    let photo; try { photo = await photoCrop(f); } catch (e) { return toast('This photo could not be read'); }   // app 1.48: square crop (crop.js)
    if (!photo) return;
    try { const x = await post('user_photo', { id: u.id, photo }); await closeSheet(); done(x, 'Photo saved'); } catch (err) { toast(err.message); }
  });
  if ($('#uphdel', card)) $('#uphdel', card).onclick = async () => { if (!await ask('Remove the photo?')) return; try { const x = await post('user_photo', { id: u.id, remove: 1 }); await closeSheet(); done(x); } catch (err) { toast(err.message); } };
}
/** The customers, suppliers and products a login sees (V047 + V060): only them, and what it adds itself. */
async function userScopeSheet(u, main) {
  let r; try { r = await api('user_scope', { id: u.id }); } catch (e) { return toast(e.message); }
  const groups = r.kinds.map(k => `<div class="mgroup">${esc(k.label)} · <span id="cnt_${k.type}">${k.items.filter(x => x.sel).length}</span> picked</div>
    <input type="search" class="scope-find" data-find="${k.type}" placeholder="Search ${esc(k.label.toLowerCase())}…">
    <div class="list scope-list" data-list="${k.type}">${k.items.map(x => `<label class="row" data-n="${esc((x.name + ' ' + (x.sub || '')).toLowerCase())}"><input type="checkbox" value="${x.id}" ${x.sel ? 'checked' : ''}>
      <span class="grow"><div class="t">${esc(x.name)}</div>${x.sub ? `<div class="d">${esc(x.sub)}</div>` : ''}</span></label>`).join('') || '<div class="empty">None yet.</div>'}</div>`).join('');
  const card = sheet(`<h3>${ic('users')}What ${esc(u.name)} sees</h3>
    ${onOff('scon', r.on, 'Only their own', 'Nothing picked = sees none. What they add becomes theirs.')}
    <div id="scbody" ${r.on ? '' : 'hidden'}>${groups}</div>
    <div class="sheet-acts"><button class="btn" id="scsave">${ic('check')}Save</button></div>`);
  $('#scon', card).onchange = e => { $('#scbody', card).hidden = !e.target.checked; };
  card.querySelectorAll('[data-find]').forEach(inp => inp.oninput = () => {
    const q = inp.value.trim().toLowerCase();
    card.querySelectorAll(`[data-list="${inp.dataset.find}"] .row`).forEach(row => { row.hidden = q && !row.dataset.n.includes(q); });
  });
  card.querySelectorAll('.scope-list input').forEach(cb => cb.onchange = () => { const t = cb.closest('[data-list]').dataset.list; $('#cnt_' + t, card).textContent = card.querySelectorAll(`[data-list="${t}"] input:checked`).length; });
  $('#scsave', card).onclick = async () => {
    const b = { id: u.id, on: $('#scon', card).checked ? 1 : 0 };
    for (const k of r.kinds) b[k.type] = [...card.querySelectorAll(`[data-list="${k.type}"] input:checked`)].map(x => +x.value);
    try { const x = await post('user_scope_save', b); await closeSheet(); toast(x.message || 'Saved'); usersPage(main, x); } catch (err) { toast(err.message); }
  };
}

/** Languages: this phone's screens, the shop's languages (made by the AI), the language for customers, own words. */
async function langPage(main) {
  main.innerHTML = '<div class="card"><div class="spin"></div></div>';
  let r; try { r = await api('lang_info'); } catch (e) { return showError(main, e, () => langPage(main)); }
  const s = S(), list = (s.langs && s.langs.list) || [{ code: 'en', name: 'English' }], me = uiLang(), L = sendLang();
  const name = c => (list.find(x => x.code === c) || r.all.find(x => x.code === c) || { name: c }).name;
  main.innerHTML = `<div class="card"><h2>${ic('globe')}This phone's language</h2><p class="small muted" style="margin:-4px 0 8px">The screens of Billora on this phone.</p>
      ${langChips('uiL', list.map(x => [x.code, x.name]), me)}</div>
    <div class="card"><h2>${ic('chat')}Language for customers</h2><p class="small muted" style="margin:-4px 0 8px">Bills, receipts, statements and WhatsApp messages.</p>
      <div class="field">${langChips('slDef', custLangs(), L.def)}</div>
      <div class="field"><span>Ask every time I send</span>${chipGroup('slAsk', [['1', 'Yes'], ['0', 'No']], L.ask ? '1' : '0')}</div>
      ${L.can_edit ? '' : '<p class="small muted" style="margin:0">Only someone allowed to change company settings can change this.</p>'}</div>
    ${r.can_edit ? `<div class="card"><h2>${ic('globe')}The shop's languages</h2>
      <p class="small muted" style="margin:-4px 0 8px">For the website, the admin, the app and customers. English is always there. A new language gets its words from the AI once (a minute or two).</p>
      <div class="list" style="box-shadow:none;margin:0 0 10px">${r.all.filter(x => x.on).map(x => `<div class="row" data-lrow="${esc(x.code)}"><span class="grow"><div class="t" translate="no">${esc(x.name)}</div>
        <div class="d"><span class="lpct">${x.ready ? '✓ ready' : x.pct + '% of the words'}</span>${x.code === r.default_lang ? ' · default' : ''}</div><div class="lbar" hidden><i style="width:${x.pct}%"></i></div></span>
        ${x.ready ? '' : `<button class="btn sm" data-build="${esc(x.code)}" style="width:auto">${ic('spark', 'sm')}Make words</button>`}
        <button class="icon-btn" data-words="${esc(x.code)}" aria-label="Own words">${ic('edit')}</button><button class="icon-btn" data-off="${esc(x.code)}" aria-label="Remove">${ic('trash')}</button></div>`).join('') || '<div class="empty">English only.</div>'}</div>
      <label class="field"><span>Add a language</span><select id="laddsel" translate="no"><option value="">Choose…</option>${r.all.filter(x => !x.on).map(x => `<option value="${esc(x.code)}">${esc(x.name)} — ${esc(x.en)}</option>`).join('')}</select></label>
      ${r.all.some(x => x.on) ? `<div class="field"><span>Main languages — shown as buttons wherever a language is picked (up to two); the others are searched</span>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px" translate="no">${[0, 1].map(i => `<select data-main="${i}"><option value="">— None —</option>${[['en', 'English'], ...r.all.filter(x => x.on).map(x => [x.code, x.name])].map(([c, n]) =>
          `<option value="${esc(c)}" ${(r.main || [])[i] === c ? 'selected' : ''}>${esc(n)}</option>`).join('')}</select>`).join('')}</div></div>` : ''}
      <label class="field"><span>Default language (website, admin, new phones)</span><select id="ldef" translate="no"><option value="en">English</option>${r.all.filter(x => x.on).map(x => `<option value="${esc(x.code)}" ${x.code === r.default_lang ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select></label>
      ${r.ai ? '' : '<p class="small muted">Making the words needs the AI — ask your software provider.</p>'}</div>` : ''}`;
  wireChips(main, async (k, v) => {
    if (k === 'uiL') { store.set(uiLangKey(), v); toast(name(v)); await applyUiLang(true); return langPage(main); }
    if (k !== 'slDef' && k !== 'slAsk') return;
    const def = k === 'slDef' ? v : L.def, ask = k === 'slAsk' ? v === '1' : L.ask;
    if (!L.can_edit) { toast('Not allowed — ask the owner'); return langPage(main); }
    post('send_lang_save', { lang: def, ask: ask ? 1 : 0 }).then(x => { S().send_lang = Object.assign({}, S().send_lang, x.send_lang); saveShops(); toast(name(def) + (ask ? ' · asks every time' : '')); })
      .catch(e => { toast(e.message); langPage(main); });
  });
  const setLangs = async (langs, def, mainL) => {
    const x = await post('lang_set', Object.assign({ langs, default_lang: def }, mainL ? { main: mainL } : {}));
    Object.assign(S(), { langs: x.langs, send_lang: x.send_lang }); saveShops(); return x;
  };
  const on = r.all.filter(x => x.on).map(x => x.code);
  if ($('#laddsel')) $('#laddsel').onchange = async e => {
    const c = e.target.value; if (!c) return;
    try { await setLangs([...on, c]); await langPage(main); build(c); } catch (err) { toast(err.message); }
  };
  if ($('#ldef')) $('#ldef').onchange = async e => { try { await setLangs(on, e.target.value); toast('Default: ' + name(e.target.value)); langPage(main); } catch (err) { toast(err.message); } };
  main.querySelectorAll('[data-main]').forEach(sel => sel.onchange = async () => {
    const pick = [...main.querySelectorAll('[data-main]')].map(x => x.value).filter(Boolean);
    try { await setLangs(on, undefined, pick.length ? [...new Set(pick)] : []); toast(pick.length ? 'Main languages: ' + [...new Set(pick)].map(name).join(', ') : 'No main languages'); langPage(main); } catch (err) { toast(err.message); }
  });
  main.querySelectorAll('[data-off]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove ' + name(b.dataset.off) + ' from the shop\'s languages?')) return;
    try { await setLangs(on.filter(c => c !== b.dataset.off)); applyUiLang(); langPage(main); } catch (err) { toast(err.message); }
  });
  main.querySelectorAll('[data-build]').forEach(b => b.onclick = () => build(b.dataset.build));
  main.querySelectorAll('[data-words]').forEach(b => b.onclick = () => wordsSheet(b.dataset.words, name(b.dataset.words)));
  /** Make a language's words, a batch at a time, with a bar. */
  async function build(code) {
    const row = main.querySelector(`[data-lrow="${code}"]`); if (!row) return;
    const btn = $('[data-build]', row), bar = $('.lbar', row), pct = $('.lpct', row);
    if (btn) busy(btn, true, 'Working…'); bar.hidden = false;
    for (let i = 0; i < 300; i++) {
      let x;
      try { x = await post('lang_build', { code }); } catch (e) { x = { ok: false, error: e.message }; }
      const st = x.status || {};
      if (st.pct !== undefined) { $('i', bar).style.width = st.pct + '%'; pct.textContent = st.ready ? '✓ ready' : st.pct + '% of the words'; }
      if (st.ready) { if (btn) btn.remove(); bar.hidden = true; toast(name(code) + ' is ready'); await refreshMe(); if (uiLang() === code) applyUiLang(true); return; }
      if (x.ok === false) { toast(x.error || 'Stopped — press again'); if (btn) busy(btn, false); return; }
    }
  }
}
/** The shop's own words of a language ("English = word" per line): they win over the AI's. */
async function wordsSheet(code, name) {
  let r; try { r = await api('lang_words', { code }); } catch (e) { return toast(e.message); }
  const card = sheet(`<h3>${ic('edit')}Own words · <span translate="no">${esc(name)}</span></h3>
    <p class="small muted" style="margin:-6px 0 8px">One per line: <code>English = ${esc(name)}</code> — the English exactly as it shows on the screen. Yours win over the AI's words.</p>
    <form><textarea name="text" rows="10" translate="no" style="width:100%;font-family:monospace" placeholder="Quick Bill = …">${esc(r.text)}</textarea>
    <button class="btn" type="submit">${ic('check')}Save</button></form>`);
  $('form', card).onsubmit = async e => {
    e.preventDefault();
    try { await post('lang_words_save', { code, text: e.target.text.value }); await closeSheet(); toast('Words saved'); await refreshMe(); applyUiLang(true); } catch (err) { toast(err.message); }
  };
}
const SET_PAGES = { licence: licencePage, messages: msgPage, categories: catPage, users: usersPage, language: langPage, payin: payinPage, bank: bankPage, menu: menuPage, designs: designsPage };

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
    try { const x = await post('company_save', Object.fromEntries(new FormData(f).entries())); S().shop = x.shop; saveShops(); toast('Company details saved'); routes.settings(setSec); }
    catch (err) { toast(err.message); busy(btn, false); }
  };
  $('#logo').onchange = async e => {
    const file = e.target.files[0]; if (!file) return;
    toast('Uploading logo…');
    try {
      const data = await shrink(file, 600);
      const x = await post('logo_save', { image: data });
      S().shop = x.shop; saveShops(); toast('Logo saved'); routes.settings(setSec);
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
/** app 1.48: unfinished bills, purchases and payments keep themselves on this phone (as many as needed, per shop) until they are
 *  saved or deleted. One list: [{id, kind: gst | non_gst | buy | cpay | spay, at, unsure, …the screen's data}], newest first. */
const draftsKey = () => 'drafts.' + (S()?.base || '');
function draftsAll() {
  const L = store.get(draftsKey(), null) || [];
  let moved = false;
  for (const t of ['gst', 'non_gst']) {   // the single draft per bill type of older apps
    const k = 'draft.' + (S()?.base || '') + '.' + t, d = store.get(k, null);
    if (d && (d.lines?.length || d.pending?.length)) { L.push({ ...d, id: t + 'old', kind: t }); moved = true; }
    if (d) { store.set(draftsKey(), L); try { localStorage.removeItem('bm.' + k); } catch (e) { /* ignore */ } }
  }
  return L.sort((a, b) => b.at - a.at);
}
const draftNew = kind => kind + Date.now().toString(36);
const draftGet = id => draftsAll().find(d => d.id === id) || null;
const draftDel = id => store.set(draftsKey(), draftsAll().filter(d => d.id !== id));
const draftPut = (id, kind, data) => store.set(draftsKey(), [{ ...data, id, kind, at: Date.now() }, ...draftsAll().filter(d => d.id !== id)]);
/** The connection dropped while saving: the shop may have it already. */
const draftUnsure = d => d && d.unsure ? `<p class="warnline">${ic('alert')}The connection dropped while saving this. Check that it is not already saved before you save it again.</p>` : '';
const draftSum = d => d.lines.reduce((t, l) => t + Math.max(0, l.qty * l.rate - l.disc), 0) - (d.extra || 0);
const draftWhen = d => { const t = new Date(d.at); return dmy(ymd(t)) + ' ' + t.toTimeString().slice(0, 5); };
let openPay = '';   // a payment draft was tapped: the customer / supplier screen opens its form ('cpay5')
function draftsCard(kinds) {
  const N = { gst: 'GST bill', non_gst: 'Cash bill', buy: 'Purchase', cpay: 'Payment received', spay: 'Supplier payment', osheet: 'Order sheet', quote: 'Quotation', proforma: 'Proforma invoice', challan: 'Delivery challan' };
  const ds = draftsAll().filter(d => kinds.includes(d.kind));
  const href = d => d.kind === 'osheet' ? '#/ordersheet/' + d.sup.id : d.kind === 'buy' ? '#/buy/d-' + d.id : d.kind === 'cpay' ? '#/customer/' + d.party.id : d.kind === 'spay' ? '#/supplier/' + d.party.id : `#/bill/${d.kind === 'non_gst' ? 'cash' : d.kind}/d-${d.id}`;
  const who = d => d.kind === 'cpay' || d.kind === 'spay' ? d.party.name : d.kind === 'buy' || d.kind === 'osheet' ? (d.sup && d.sup.name ? d.sup.name : 'No supplier yet') : d.cust ? d.cust.name : 'Walk-in';
  const pick = d => (d.pending || d.todo || []).length;
  const info = d => d.kind === 'cpay' || d.kind === 'spay' ? (parseFloat(d.f.amount) > 0 ? inr2(parseFloat(d.f.amount)) : 'No amount yet')
    : d.kind === 'osheet' ? `${d.lines.length} item${d.lines.length === 1 ? '' : 's'}` : `${d.lines.length} item${d.lines.length === 1 ? '' : 's'}${pick(d) ? ' · <span class="due">' + pick(d) + ' to pick</span>' : ''} · ${inr(Math.round(d.kind === 'buy' ? d.total || 0 : draftSum(d)))}`;
  return ds.length ? `<div class="card" style="padding-bottom:4px"><h2>${ic('draft')}Not finished · on this phone</h2><div class="list flat">${ds.map(d => `<div class="row">
      <a class="grow" href="${href(d)}"${d.party ? ` data-dpay="${d.id}"` : ''} style="color:inherit"><div class="t">${N[d.kind]} · ${esc(who(d))}</div>
      <div class="d">${info(d)} · ${draftWhen(d)}${d.unsure ? ' · <span class="due">check if saved</span>' : ''}</div></a>
      <button class="icon-btn" data-drop="${d.id}" aria-label="Delete draft">${ic('trash')}</button></div>`).join('')}</div></div>` : '';
}
function draftsWire(main, again) {
  main.querySelectorAll('[data-drop]').forEach(b => b.onclick = async () => { if (!await ask('Delete this unfinished entry?')) return; draftDel(b.dataset.drop); toast('Draft deleted'); again(); });
  main.querySelectorAll('[data-dpay]').forEach(a => a.addEventListener('click', () => { openPay = a.dataset.dpay; }));
}
/** A payment form (sheet) that keeps itself as a draft from the first change until it is saved: one per customer / supplier. */
function payDraft(card, kind, party, post) {
  const id = kind + party.id, f = $('form', card), was = draftGet(id), today = ymd(new Date());
  let done = false, unsure = !!(was && was.unsure);
  const keep = () => { if (done) return; const v = Object.fromEntries(new FormData(f).entries()); if (v.paid_on === today) v.paid_on = ''; draftPut(id, kind, { party: { id: party.id, name: party.name }, f: v, unsure }); };
  if (was) {
    if (was.f.direction === 'in') card.querySelector('[data-chips="direction"] [data-v="in"]')?.click();   // its labels change too
    if (was.f.mode) setChip(card, 'mode', was.f.mode);
    for (const [k, v] of Object.entries(was.f)) if (f.elements[k] && !['direction', 'mode', 'account_id', 'passed', 'passed_on', 'topup'].includes(k) && (k !== 'paid_on' || v)) f.elements[k].value = v;
    if (f.elements.invoice_id && f.elements.invoice_id.selectedIndex < 0) f.elements.invoice_id.value = '';   // that bill is paid by now
    if (f.elements.purchase_id && f.elements.purchase_id.selectedIndex < 0) f.elements.purchase_id.value = '';
    f.dispatchEvent(new Event('change'));   // the account follows the mode
    f.insertAdjacentHTML('beforebegin', `<div class="card draftnote">${ic('draft')}<span class="grow">Not finished on ${draftWhen(was)}</span><button type="button" class="btn light" data-dclear>Clear</button></div>${draftUnsure(was)}`);
    $('[data-dclear]', card).onclick = async () => { done = true; draftDel(id); await closeSheet(); toast('Draft deleted'); };
  }
  f.addEventListener('input', keep);
  card.querySelectorAll('[data-chips]').forEach(g => g.addEventListener('click', () => setTimeout(keep)));
  const submit = f.onsubmit;
  f.onsubmit = ev => { unsure = true; keep(); return submit(ev); };   // cleared by the two below when the shop answers
  return { saved() { done = true; draftDel(id); }, refused() { unsure = false; keep(); } };
}
// Billing (list of bills, search, sort): billsScreen() in ui.js

routes.bill = async (kind, opt) => {
  const editId = kind === 'edit' ? +opt || 0 : 0;   // app 1.41: #/bill/edit/<id> — a saved bill opened on this screen
  const D = !editId && DOC_LOOK[kind] ? kind : '';   // app 1.56: the same screen makes a quotation, proforma invoice or delivery challan
  if (!editId && !D && kind !== 'cash' && !gstOn()) kind = 'cash';   // GST billing off: cash bills only
  let type = kind === 'cash' || D && !gstOn() ? 'non_gst' : 'gst';
  const DK = D || type, dname = D ? DOC_LOOK[D][2] : '';
  const main = frame('bills', { back: true, title: editId ? 'Edit bill' : D ? 'New ' + dname.toLowerCase() : type === 'gst' ? 'New GST bill' : 'New cash bill', sub: '',
    action: !editId && !D && photoBillOk() ? `<button class="icon-btn" id="fromphoto" aria-label="Bill from a photo">${ic('spark')}</button>` : '' });
  if (D && !(S().docs || []).includes(D)) return showError(main, new Error('Your login may not make this. Ask the admin.'));
  if (!editId && !D && !can('bills.create')) return showError(main, new Error('Your login may not make bills. Ask the admin.'));   // editing: the server decides (bill_edit)
  let start, E = null;
  try { [start, E] = await Promise.all([api('bill_start'), editId ? api('bill_edit', { id: editId }) : null]); } catch (e) { return showError(main, e, () => routes.bill(kind, opt)); }
  const B = { cust: null, lines: [], extra: 0, mode: 'Cash', paid: '', notes: '', pending: [], date: '', cname: '', cphone: '', valid: '', vehicle: '', money: null, acc: 0 };   // cust: {id, name, type, state} or null = walk-in
  if (E) {   // the saved bill: its lines (rates with GST, as typed), discount, payment and customer
    const eb = E.bill; type = eb.type;
    $('.top h1').innerHTML = esc('Edit ' + eb.no) + `<span class="sub">${dmy(eb.date)} · ${type === 'gst' ? (eb.receipt ? 'Day bill receipt' : 'GST bill') : 'Cash bill'}</span>`;
    Object.assign(B, { cust: eb.customer, date: eb.date, extra: +eb.extra || 0, mode: eb.mode || 'Cash', acc: eb.acc || 0, paid: eb.mode === 'Credit' ? '' : String(eb.paid), notes: eb.notes || '',
      lines: E.lines.map(l => ({ item_id: l.item_id, name: l.name, hsn: l.hsn, qty: +l.qty, rate: +l.rate, disc: +l.disc, pct: +l.disc > 0 && l.qty * l.rate > 0 ? +(l.disc / (l.qty * l.rate) * 100).toFixed(2) : null, gst: +l.gst, stock: l.stock, custom: true, serial: !!l.serial, serials: l.serials || '' })) });
  }
  // pending (app 1.33): lines read from a photo that are not matched to a product yet — pick, or skip; kept in the draft
  const photos = [];   // photos saved with the bill (battery warranty card …): data URLs, never in the draft (too big)
  let billAcc = null;   // the account asked for a UPI payment (null = not asked)
  const PR = start.photo_rights;   // null = the shop's server has no bill photos yet
  const today = start.today || ymd(new Date());
  const KEYS = ['cust', 'lines', 'extra', 'mode', 'paid', 'notes', 'pending', 'date', 'cname', 'cphone', 'valid', 'vehicle', 'money', 'acc'];
  const draftId0 = !E && String(opt || '').startsWith('d-') ? opt.slice(2) : '';
  let draftId = draftNew(DK), unsure = false, closed = false;   // app 1.48: an unfinished new bill keeps itself until it is saved or deleted
  const useDraft = id => { const d = draftGet(id); if (!d) return; for (const k of KEYS) if (d[k] !== undefined) B[k] = d[k]; draftId = id; unsure = !!d.unsure; };
  const keep = () => {
    if (E || closed) return;
    if (B.lines.length || B.pending.length) draftPut(draftId, DK, { ...Object.fromEntries(KEYS.map(k => [k, B[k]])), unsure });
    else if (draftGet(draftId)) draftDel(draftId);
  };
  if (draftId0) useDraft(draftId0);
  const F = draftId0 || E ? null : billFor; billFor = null;   // app 1.26: New bill from a customer's screen
  if (F) { B.cust = F; if (!D && F.balance < -0.5) B.mode = 'Credit'; }   // an advance pays this bill (same as choosing the customer)
  const MN = draftId0 || E || D ? null : billMoney; billMoney = null;   // app 1.69: money that came by UPI or bank is settled with this bill
  if (MN) { B.money = MN; B.paid = String(MN.amount); B.mode = (start.modes || []).includes(MN.mode) ? MN.mode : 'UPI'; }
  const V = E ? null : voiceBill; voiceBill = null;   // app 1.18: a bill spoken to the voice assistant
  if (V) {
    if (V.customer) B.cust = V.customer;
    if (V.payment && (start.modes || []).includes(V.payment)) B.mode = V.payment;
  }
  let warnAt = 0;
  leaveGuard = () => {
    if (closed || (!B.lines.length && !B.pending.length) || Date.now() - warnAt < 2500) return true;
    if (!E && !photos.length) { toast('Not finished · kept in Billing until you save or delete it'); return true; }
    warnAt = Date.now(); toast(E ? 'Press back again to leave without saving' : 'Photos are not kept with an unfinished bill · press back again to leave'); return false;
  };
  const r2 = n => Math.round(n * 100) / 100;
  const n2 = v => (+v).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const lineAmt = l => Math.max(0, r2(l.qty * l.rate - l.disc));
  /** app 1.42: a discount given as % on a product — its ₹ follows quantity × rate. */
  const pctDisc = l => { if (l.pct > 0) l.disc = r2(l.qty * l.rate * Math.min(100, l.pct) / 100); };
  /** app 1.44: a discount typed on a product is always percent — 10 = 10 % off qty × rate ("10%" works too), never ₹. */
  const setDisc = (l, raw) => { l.pct = Math.min(100, Math.max(0, parseFloat(String(raw || '')) || 0)) || null; l.disc = 0; pctDisc(l); };
  const discText = l => l.pct ? String(+l.pct) : '';
  const moneyLeft = total => { const d = r2(total - B.money.amount);
    return Math.abs(d) < 0.5 ? 'The bill is fully paid' : d > 0 ? `<span>${inr2(d)}</span> <span>still to pay on this bill</span>` : `<span>${inr2(-d)}</span> <span>${B.cust ? 'more than the bill: kept in the account' : 'more than the bill'}</span>`; };
  const moneyOff = mode => { B.money = null; B.paid = ''; if (!mode) B.mode = 'Cash'; keep(); draw(); };
  const dayBill = () => D ? false : E ? E.bill.receipt : type === 'gst' && !B.cust && !!start.direct_id;   // walk-in GST sale joins today's day bill
  const igst = () => type === 'gst' && !dayBill() && !!B.cust && !!B.cust.state && B.cust.state !== start.state_code;
  const totals = () => {
    const gross = B.lines.reduce((t, l) => t + lineAmt(l), 0), after = Math.max(0, gross - B.extra);
    let gst = 0;
    if (type === 'gst' && gross > 0) gst = r2(B.lines.reduce((t, l) => t + lineAmt(l) - lineAmt(l) / (1 + l.gst / 100), 0) * after / gross);
    const total = Math.round(after);
    return { gross, after, gst, taxable: r2(after - gst), total, round: total - after };
  };
  const custLabel = () => B.cust ? B.cust.name : D ? B.cname || 'Choose or type a name' : (dayBill() ? 'Walk-in (day bill)' : 'Walk-in customer');
  const rates = () => [...new Set(B.lines.map(l => +l.gst))];
  const oldBal = () => { const n = imeiShop() && !E && !D && B.cust && B.cust.id !== start.direct_id ? +B.cust.balance || 0 : 0; return Math.abs(n) > 0.5 ? n : 0; };   // app 1.79: the customer's dues (−: advance) before this bill
  const draw = () => {
    const t = totals(), one = rates().length === 1 ? rates()[0] : null, half = one !== null ? ' (' + (one / 2) + '%)' : '';
    const cg = r2(t.gst / 2), sg = r2(t.gst - cg), dl = !B.lines.length && !B.pending.length && !E ? draftsAll().filter(x => x.kind === DK) : [], d = dl[0];
    keep();
    const lateBill = !E && !D && type === 'gst' && B.date && start.dates?.filed && B.date.slice(0, 7) <= start.dates.filed;
    const canDate = E ? E.bill.date_lock === null : !!start.dates;   // older shop software: no date choice
    const invNo = E ? E.bill.no : D ? 'Given on save' : lateBill ? 'Late bill' : B.date && B.date !== today && type === 'gst' ? 'Given on save' : dayBill() ? 'Day bill receipt' : (start.next_no?.[type] || 'Given on save');
    main.innerHTML = `${d && (d.lines?.length || d.pending?.length) && !B.pending.length ? `<div class="card draftnote">${ic('draft')}<span class="grow">${dl.length > 1 ? dl.length + ' unfinished bills on this phone' : `Not finished · ${draftWhen(d)} · ${d.lines.length} item${d.lines.length === 1 ? '' : 's'}${d.pending?.length ? ' · ' + d.pending.length + ' to pick' : ''} · ${inr(Math.round(draftSum(d)))}`}</span>
        <button class="btn light" id="opendraft">Open</button></div>` : ''}
      <div class="card bhead">
        <button class="bh-cust" id="cust"><span class="l">Customer</span>
          <span class="v">${B.cust ? `<span class="av sm">${esc(initials(B.cust.name))}</span>` : `<span class="av sm">${ic('users')}</span>`}<b>${esc(custLabel())}</b>${ic('back', 'chev')}</span>
          ${B.cust && B.cust.type === 'dealer' ? `<span class="badge ed">${esc(W('dealer_price'))}</span>` : ''}${igst() ? '<span class="badge">Other state · IGST</span>' : ''}</button>
        <div class="bh-no"><span class="l">${D ? 'Number' : type === 'gst' ? 'Invoice No.' : 'Bill No.'}</span><b class="num">${esc(invNo)}</b>${E || D || dayBill() || !start.next_no || (B.date && B.date !== today && type === 'gst') ? '' : '<small class="muted">next number</small>'}</div>
        <label class="bh-date${canDate ? ' pick' : ''}"><span class="l">Date</span><b>${ic('cal', 'sm')}${dmy(B.date || today)}</b>${canDate ? `<input type="date" id="bdate" value="${B.date || today}" max="${today}"${E && E.bill.date_min ? ` min="${E.bill.date_min}"` : ''} aria-label="Bill date">` : ''}</label>
        ${lateBill ? `<p class="small due bh-note">GST for that month is filed: this is saved as a late bill with its own number, reported in ${esc(start.dates.late_month)}.</p>` : ''}
        ${E && E.bill.date_lock ? `<p class="small muted bh-note">${esc(E.bill.date_lock)}</p>` : ''}
      </div>
      ${unsure ? `<div class="card">${draftUnsure({ unsure })}</div>` : ''}
      ${B.money ? `<div class="card paymoney">${ic('rupee')}<span class="grow"><b><span class="num">${inr2(B.money.amount)}</span> <span>received</span>${B.money.from ? ' · <span translate="no">' + esc(B.money.from) + '</span>' : ''}</b><small>${!B.lines.length ? 'Add the products. This money pays the bill.' : moneyLeft(t.total)}</small></span><button type="button" class="pkx" data-mnx aria-label="Make the bill without this money">${ic('x', 'sm')}</button></div>` : ''}
      <div class="card btable">
        <div class="bt-h"><span>#</span><span>Item</span><span>Qty</span><span>Rate (₹)</span><span>Amount (₹)</span><span></span></div>
        ${B.lines.map((l, i) => `<div class="bt-r" data-edit="${i}">
          <span class="n">${i + 1}</span>
          <span class="it"><b>${esc(l.name)}</b><label class="dscw">Disc %<input class="dsc" data-d="${i}" value="${esc(discText(l))}" placeholder="%" inputmode="decimal" autocomplete="off" aria-label="Discount in percent: 10 = 10 % off"></label><small>${l.pct ? '= ₹' + n2(l.disc) + ' off · ' : ''}${type === 'gst' ? 'GST ' + (+l.gst) + '%' : ''}${l.stock !== null && l.qty > l.stock ? ' · <span class="due">only ' + qty(l.stock) + ' in stock</span>' : ''}</small>${snNote(l)}</span>
          <input class="q num" data-q="${i}" inputmode="decimal" value="${qty(l.qty)}" aria-label="Quantity">
          <span class="num">${n2(l.rate)}</span>
          <span class="num b">${n2(lineAmt(l))}</span>
          <button class="rm" data-rm="${i}" aria-label="Remove">${ic('close')}</button></div>`).join('') || '<div class="empty">No items yet</div>'}
        <div class="addrows"><button class="addrow" id="addp">${ic('plus')}Add product</button>${nativeHas('scanCode') ? `<button class="addrow" id="scanp">${ic('scan')}Scan barcode</button>` : ''}</div>
        ${B.lines.length ? '<p class="small muted" style="margin:6px 2px 0">Tap an item to change its rate or discount</p>' : ''}
      </div>
      ${B.pending.length ? `<div class="card pending"><h2>${ic('spark')}From the photo · pick ${B.pending.length} more</h2>
        <p class="small muted" style="margin:-4px 0 8px">Not sure which product these are. Tap the right one, Search, or Skip. In a hurry? Save now — these go into the bill's note to add later.</p>
        ${B.pending.map((p, i) => `<div class="pend"><div class="pt"><b>${esc(p.name)}</b><span class="num">× ${qty(p.qty)}${p.rate != null ? ' @ ' + inr2(p.rate) : ''}</span></div>
          <div class="pc">${p.cands.map(c => `<button class="chip" data-pc="${i}:${c.id}">${esc(c.name)}${c.stock !== null && c.stock <= 0 ? ' <span class="due">· 0 stock</span>' : ''}</button>`).join('')}
            <button class="chip" data-ps="${i}">${ic('search', 'sm')}Search</button><button class="chip skip" data-pk="${i}">Skip</button></div></div>`).join('')}</div>` : ''}
      ${B.lines.length ? `<div class="card btot">
        <div class="kv"><span>Sub Total (${B.lines.length} item${B.lines.length > 1 ? 's' : ''})</span><span class="num">₹ ${n2(t.gross)}</span></div>
        <label class="kv"><span>Discount on the bill</span><input id="extra" class="mini" inputmode="decimal" placeholder="0" value="${B.extra || ''}"></label>
        ${type === 'gst' ? `<div class="kv"><span>Taxable value</span><span class="num">₹ ${n2(t.taxable)}</span></div>
          ${igst() ? `<div class="kv"><span>IGST${one !== null ? ' (' + one + '%)' : ''}</span><span class="num">₹ ${n2(t.gst)}</span></div>`
            : `<div class="kv"><span>CGST${half}</span><span class="num">₹ ${n2(cg)}</span></div><div class="kv"><span>SGST${half}</span><span class="num">₹ ${n2(sg)}</span></div>`}` : ''}
        ${!D && Math.abs(t.round) > 0.004 ? `<div class="kv"><span>Round off</span><span class="num">${(t.round > 0 ? '+ ' : '− ') + n2(Math.abs(t.round))}</span></div>` : ''}
        <div class="kv total"><span>Total Amount</span><span class="num">${D ? inr2(t.after) : inr(t.total)}</span></div>
        ${oldBal() ? `<div class="kv"><span>${oldBal() > 0 ? 'Old balance' : 'Advance'}</span><span class="num ${oldBal() > 0 ? 'due' : 'adv'}">${(oldBal() > 0 ? '+ ' : '− ') + inr2(Math.abs(oldBal()))}</span></div>
          <div class="kv total"><span>Grand total</span><span class="num">${inr2(t.total + oldBal())}</span></div>` : ''}
        ${type === 'gst' ? '<p class="small muted" style="margin:4px 0 0">Rates include GST</p>' : ''}</div>
      ${D ? `<div class="card">${!B.cust ? `<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px"><label class="field"><span>Name</span><input id="cname" maxlength="150" value="${esc(B.cname)}"></label><label class="field"><span>Phone</span><input id="cphone" inputmode="tel" maxlength="20" value="${esc(B.cphone)}"></label></div>` : ''}
        ${D === 'challan' ? (S().shop && S().shop.imei ? '' : `<label class="field"><span>Vehicle no. (optional)</span><input id="vehicle" maxlength="20" autocapitalize="characters" value="${esc(B.vehicle)}"></label>`) : `<label class="field"><span>Valid until</span><input id="valid" type="date" min="${today}" value="${esc(B.valid || dayPlus(15))}"></label>`}
        <label class="field" style="margin:0"><span>Note (optional)</span><input id="notes" value="${esc(B.notes)}"></label>
        <p class="small muted" style="margin:10px 0 0">${D === 'challan' ? 'The goods leave the stock when you save. Make the bill from it later.' : 'The stock does not change. You can make a GST bill from it later.'}</p></div>` : ''}
      <div class="card"${D ? ' hidden' : ''}><div class="field"><span>Payment</span>${chipGroup('mode', start.modes.map(m => [m, m === 'Bank Transfer' ? 'Bank' : m]), B.mode)}</div>
        ${B.mode === 'Credit' ? `<p class="small muted" style="margin:0">${B.cust?.balance < -0.5 ? `Taken from the advance ${inr(-B.cust.balance)}${t.total > -B.cust.balance + 0.5 ? ` · ${inr(t.total + B.cust.balance)} goes to the customer's dues` : ` · ${inr(-B.cust.balance - t.total)} advance left`}.`
          : `Nothing paid now · ${inr(t.total)} goes to the customer's dues.`}</p>`
          : `<label class="field" style="margin:0"><span>${E ? 'Amount paid at billing' : 'Amount paid now'}</span><input id="paid" inputmode="decimal" placeholder="${E ? Math.max(0, t.total - E.bill.later) : t.total}" value="${esc(B.paid)}"></label><div data-mabill hidden></div>`}
        ${imeiShop() && !E && !D && B.cust && B.cust.id !== start.direct_id ? '<div id="paysum" style="margin-top:10px"></div>' : ''}
        ${E && E.bill.later > 0 ? `<p class="small muted" style="margin:6px 0 0">Collected later: ${inr2(E.bill.later)} — stays as it is.</p>` : ''}
        ${D ? '' : `<label class="field" style="margin:12px 0 0"><span>Note on the bill (optional)</span><input id="notes" value="${esc(B.notes)}"></label>`}</div>
      ${PR && PR.add && !E && !D ? `<div class="card"><h2>${ic('image')}${PR.pdf_max ? 'Photos and PDFs' : 'Photos'} with the bill</h2><p class="small muted" style="margin:0 0 8px">e.g. the battery's warranty card — saved with the bill.</p>
        ${photos.length ? `<div class="bphotos">${photos.map((p, i) => `<span class="bph">${p.data ? pdfTile(p.name) : `<img src="${p}" alt="">`}<button data-phrm="${i}" aria-label="Remove">${ic('close')}</button></span>`).join('')}</div>` : ''}
        ${photos.length < PR.max ? `<div class="btns"><label class="btn light">${ic('camera')}${PR.pdf_max ? 'Camera' : 'Take photo'}<input type="file" accept="image/*" capture="environment" hidden data-doc data-bph></label>
          <label class="btn light">${ic('image')}${PR.pdf_max ? 'Gallery' : 'From gallery'}<input type="file" accept="image/*" multiple hidden data-doc data-bph></label>
          ${PR.pdf_max ? `<label class="btn light">${ic('file')}PDF<input type="file" accept="application/pdf,.pdf" multiple hidden data-bph></label>` : ''}</div>` : ''}</div>` : ''}` : ''}
      <div class="billbar">${E ? '' : `<button class="btn light" id="draft"${B.lines.length || B.pending.length ? '' : ' disabled'}>${ic('draft')}Save draft</button>`}
        <button class="btn" id="save"${B.lines.length ? '' : ' disabled'}>${ic('check')}${E ? 'Save changes' : D ? 'Save' : 'Save bill'}</button></div>`;
    $('#cust').onclick = pickCustomer;
    $('#addp').onclick = () => pickProduct();
    if ($('#scanp')) $('#scanp').onclick = () => pickProduct(true);   // the camera opens at once
    if ($('[data-mnx]', main)) $('[data-mnx]', main).onclick = async () => { if (await ask('Make this bill without the money? It stays in the list to be saved later.')) moneyOff(); };
    main.querySelectorAll('[data-pc]').forEach(b => b.onclick = () => { const [i, id] = b.dataset.pc.split(':').map(Number); pendingTake(i, id); });
    main.querySelectorAll('[data-ps]').forEach(b => b.onclick = () => pendingSearch(+b.dataset.ps));
    main.querySelectorAll('[data-pk]').forEach(b => b.onclick = () => { B.pending.splice(+b.dataset.pk, 1); draw(); });
    const od = $('#opendraft'); if (od) od.onclick = () => { if (dl.length > 1) return go('#/bills'); useDraft(d.id); draw(); };
    const bdt = $('#bdate'); if (bdt) { bdt.onclick = () => { try { bdt.showPicker(); } catch (e) { /* opens by itself */ } }; bdt.onchange = () => { const v = bdt.value; if (v > today) toast('The date is in the future'); else B.date = v && (E || v !== today) ? v : E ? E.bill.date : ''; draw(); }; }
    main.querySelectorAll('[data-edit]').forEach(r => r.onclick = e => { if (!e.target.closest('input, label, [data-rm]')) editLine(+r.dataset.edit); });
    main.querySelectorAll('[data-d]').forEach(d => { d.onchange = () => { setDisc(B.lines[+d.dataset.d], d.value); draw(); }; });
    main.querySelectorAll('[data-rm]').forEach(b => b.onclick = () => { B.lines.splice(+b.dataset.rm, 1); draw(); });
    main.querySelectorAll('[data-q]').forEach(q => {
      q.onfocus = () => q.select();
      q.onchange = () => { const v = parseFloat(q.value), l = B.lines[+q.dataset.q]; if (v > 0) { l.qty = v; pctDisc(l); } else toast('Quantity must be more than 0 · use × to remove'); draw(); };
    });
    wireChips(main, (k, v) => { if (k === 'mode') { B.mode = v; if (B.money && (v === 'Cash' || v === 'Credit')) { toast('The money stays in the list to be saved later'); return moneyOff(v); } draw(); } });
    const mb = $('[data-mabill]', main); if (mb && S().accounts) maBill(mb, S().accounts, { mode: () => B.mode, value: B.acc || 0, pick: v => { billAcc = v; if (v) B.acc = v; keep(); } }); else billAcc = null;   // app 1.76: UPI into the merchant QR or the bank account
    const ex = $('#extra'); if (ex) ex.onchange = () => { B.extra = Math.max(0, parseFloat(ex.value) || 0); draw(); };
    const paySum = () => {   // app 1.79: old balance + this bill − received = what is left
      const el = $('#paysum'); if (!el || !B.lines.length) return;
      const got = B.mode === 'Credit' ? 0 : String(B.paid ?? '').trim() === '' ? t.total : Math.max(0, parseFloat(B.paid) || 0), old = oldBal();
      el.innerHTML = moneySum([old ? [old > 0 ? 'Old balance' : 'Advance', old] : null, ['This bill', t.total], B.mode === 'Credit' ? null : ['Received', -got]], old + t.total - got);
    };
    paySum();
    const pd = $('#paid'); if (pd) pd.oninput = () => { B.paid = pd.value; keep(); paySum(); };
    if (D) for (const k of ['cname', 'cphone', 'valid', 'vehicle']) { const el = $('#' + k); if (el) el.oninput = () => { B[k] = el.value; keep(); if (k === 'cname') $('.bh-cust b').textContent = custLabel(); }; }
    const nt = $('#notes'); if (nt) nt.oninput = () => { B.notes = nt.value; keep(); };
    main.querySelectorAll('[data-phrm]').forEach(b => b.onclick = () => { photos.splice(+b.dataset.phrm, 1); draw(); });
    main.querySelectorAll('[data-bph]').forEach(inp => inp.onchange = async () => { await takeEach(inp, photos, PR.max, f => billFile(f, PR)); draw(); });
    if ($('#draft')) $('#draft').onclick = saveDraft;
    $('#save').onclick = save;
  };
  function saveDraft() {
    if (!B.lines.length && !B.pending.length) return;
    keep();
    leaveGuard = null;
    toast('Not finished · kept in Billing until you save or delete it');
    stack.pop(); go('#/bills');
  }
  const addItem = (it, price, q) => {
    const rate = price ?? it.price, l = B.lines.find(x => x.item_id === it.id && x.rate === rate);
    if (l) l.qty += q || 1; else B.lines.push({ item_id: it.id, name: it.name, qty: q || 1, rate, disc: 0, gst: it.gst, stock: it.qty, custom: price != null, serial: !D && !!it.serial, serials: '' });
  };
  /** Serial numbers typed / picked on a line (battery …): one per line, commas too, no repeats. */
  const snList = l => [...new Set(String(l.serials || '').split(/[\n,;]+/).map(x => x.trim()).filter(Boolean))];
  /** app 1.55: which units? — asked for the products just added that have serial numbers (ids: Set of product ids). */
  async function askLines(ids) {
    for (const l of B.lines.filter(x => x.serial && ids.has(x.item_id) && snList(x).length < Math.ceil(x.qty))) {
      const go = await askSerials(l, 'sale', B.lines.flatMap(x => x !== l && x.item_id === l.item_id ? snList(x) : []));
      pctDisc(l); draw();
      if (!go) return;
    }
  }
  const snNote = l => {
    if (!l.serial) return '';
    const n = snList(l), need = Math.ceil(l.qty);
    return n.length ? `<small class="sn${n.length < need ? ' due' : ''}">${ic('barcode', 'sm')}S/N: ${esc(n.join(', '))}${n.length < need ? ` · ${need - n.length} more` : ''}</small>`
      : `<small class="sn due">${ic('barcode', 'sm')}Tap to add serial no.${need > 1 ? ' (' + need + ')' : ''}</small>`;
  };
  function pickProduct(scan) {
    const card = sheet(`<h3>Add product</h3><div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="pq" type="search" placeholder="Product, ${esc(codeWord())}, brand or barcode">${nativeHas('scanCode') ? `<button type="button" class="scanbtn" id="pscan" aria-label="Scan barcode">${ic('scan')}</button>` : ''}</div>
      <div id="pr"><div class="spin"></div></div><button class="btn" data-close style="margin-top:12px">Done</button>`);
    let added = 0, lastId = null, scanned = ''; const picked = new Set();
    $('[data-close].btn', card).onclick = async e => { e.stopPropagation(); await closeSheet(); askLines(picked); };
    const load = async q => {
      const el = $('#pr', card);
      try {
        const r = await api('bill_items', { q, ctype: B.cust?.type });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.map((it, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px">
            <span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))}${it.part || it.brand ? ' · ' : ''}<span class="${it.qty <= 0 ? 'due' : ''}">${qty(it.qty)} ${esc(it.unit || '')} in stock</span></div>${priceLine(it, B.cust?.type === 'dealer' && it.dealer > 0 ? 'dealer' : 'sale')}${snFound(it.sn)}</span>
            <span class="right"><div class="b num">${inr2(it.price)}</div><span class="chg" data-chg="${i}" role="button">${ic('edit', 'sm')}Change price</span></span></button>`).join('')}</div>`
          : '<div class="empty">No product found</div>';
        if (q && q !== scanned && !r.rows.some(x => x.sn) && can('items.create') && mkNewWanted(r.rows, q)) {   // app 1.47.1: make it and put it on the bill
          el.insertAdjacentHTML('beforeend', mkNewRow('product', q));
          $('[data-mknew]', el).onclick = async () => { await closeSheet(); productForm(async it => {
            try { const x = (await api('bill_items', { ids: String(it.id), ctype: B.cust?.type })).rows.find(y => y.id === it.id); if (x) { addItem(x); draw(); await askLines(new Set([x.id])); } } catch (e) { toast(e.message); }
          }, q); };
        }
        const counted = id => { added++; lastId = id; picked.add(id); $('[data-close].btn', card).textContent = `Done · ${added} added`; draw(); markPicked(el, r.rows, B.lines, lastId); };
        markPicked(el, r.rows, B.lines, lastId);
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = e => {
          const it = r.rows[+b.dataset.i];
          if (e.target.closest('[data-chg]')) {   // price (and qty) for this sale, then add
            if (b.nextElementSibling?.classList.contains('pricer')) return;
            el.querySelectorAll('.pricer').forEach(x => x.remove());
            const editP = can('items.edit'), costP = editP && it.cost != null;
            b.insertAdjacentHTML('afterend', `<form class="pricer"><label><span>Selling price${type === 'gst' ? ' (with GST)' : ''}</span><input name="p" inputmode="decimal" data-calc value="${it.price}"></label>
              <label class="q"><span>Qty</span><input name="q" inputmode="decimal" value="1"></label>
              ${costP ? `<label class="pp"><span>Purchase price (with GST)</span><input name="c" inputmode="decimal" data-calc value="${it.cost}"></label>` : ''}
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
              addItem(it, keep ? null : Math.round(p * 100) / 100, q); f.remove(); counted(it.id);
              toast(it.name + ' added at ' + inr2(p) + (keep || costChanged ? ' · product price saved' : ''));
              if (keep) load($('#pq', card).value.trim());
            };
            return;
          }
          const unit = it.sn && it.sn.match === 'exact' && it.sn.status === 'in_stock' ? it.sn.serial : '';   // app 1.51: the scanned battery goes onto the line
          if (unit && B.lines.some(l => l.item_id === it.id && snList(l).includes(unit))) { toast('S/N ' + unit + ' is already on this bill'); return; }
          addItem(it);
          if (unit && !D) { const l = B.lines.find(x => x.item_id === it.id && x.rate === it.price); if (l) { l.serial = true; l.serials = [...snList(l), unit].join('\n'); } }
          b.classList.add('added'); setTimeout(() => b.classList.remove('added'), 600); counted(it.id);
        });
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#pq', card).oninput = debounce(e => load(e.target.value.trim()));
    if ($('#pscan', card)) $('#pscan', card).onclick = async () => {   // app 1.30: scan → one product found = added at once
      const code = await scanCode(); if (!card.isConnected) return;
      if (!code) { if ($('#pr > .spin', card)) load(''); return; }   // camera closed: the list to choose from
      scanned = code.trim(); $('#pq', card).value = scanned; await load(scanned);
      const found = $('#pr', card).querySelectorAll('[data-i]');
      // a unit already sold, or a number that only looks the same, is shown but not put on the bill by itself
      if (found.length === 1 && !found[0].querySelector('.snf.sim, .snf.gone')) found[0].click(); else if (!found.length) toast('No product for ' + scanned);
    };
    if (scan && $('#pscan', card)) $('#pscan', card).click(); else load('');
  }
  function editLine(i) {
    const l = B.lines[i];
    const card = sheet(`<h3>${esc(l.name)}</h3><form>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" value="${qty(l.qty)}" required></label>
        <label class="field"><span>Rate${type === 'gst' ? ' (with GST)' : ''}</span><input name="rate" inputmode="decimal" data-calc value="${l.rate}" required></label></div>
      <label class="field"><span>Discount % on this product — 10 = 10 % off</span><input name="disc" inputmode="decimal" value="${esc(discText(l))}" placeholder="0" autocomplete="off"></label>
      ${l.serial ? `${snBoxHtml(l.serials)}
        <div class="small muted" style="margin:-4px 0 6px">In stock — tap to add</div><div class="chips snpick" id="snpick"><div class="spin"></div></div>` : ''}
      <button class="btn" type="submit">Update</button>
      <button class="btn light" type="button" id="rm" style="margin-top:8px">${ic('trash')}Remove from bill</button></form>`);
    const f = $('form', card);
    f.onsubmit = async e => {
      e.preventDefault();
      const q2 = parseFloat(f.qty.value), rt = parseFloat(f.rate.value);
      if (!(q2 > 0) || !(rt >= 0)) { toast('Enter the quantity and rate'); return; }
      const moved = q2 !== l.qty || rt !== l.rate;
      Object.assign(l, { custom: l.custom || rt !== l.rate, qty: q2, rate: rt });
      if (f.disc.value.trim() !== discText(l)) setDisc(l, f.disc.value); else if (moved) pctDisc(l);   // a saved bill's exact ₹ stays until something changes
      if (f.serials) l.serials = snList({ serials: f.serials.value }).join('\n');
      await closeSheet(); draw();
    };
    let known = [], mark = null;
    const sb = l.serial && snBoxWire(card, { need: () => parseFloat(f.qty.value) || 0, known: () => known, change: () => mark && mark() });
    if (sb) f.qty.addEventListener('input', sb.count);
    if (l.serial) (async () => {   // the product's serials in stock (bought on purchases), not yet on this bill
      const box = $('#snpick', card);
      try {
        const r = await api('serials', { item_id: l.item_id });
        known = r.rows;
        mark = snChips(box, known, sb, B.lines.flatMap(x => x !== l && x.item_id === l.item_id ? snList(x) : []), 'None in stock — scan or type the number.');
      } catch (e) { box.innerHTML = `<span class="small muted">${esc(e.message)}</span>`; }
    })();
    $('#rm', card).onclick = async () => { B.lines.splice(i, 1); await closeSheet(); draw(); };
  }
  function pickCustomer() {
    if (E && E.bill.receipt) return toast('A day-bill receipt keeps its walk-in customer');
    const card = sheet(`<h3>Customer</h3>${E && B.cust ? '' : `<button class="row pickrow" data-walkin>${ic('users')}<span class="grow"><div class="t">Walk-in customer</div>
        <div class="d">${D ? 'Type the name below' : type === 'gst' && start.direct_id ? 'Joins today\'s day bill (direct customers)' : 'No name on the bill'}</div></span></button>`}
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="cq" type="search" placeholder="Name, phone${featOn('vehicles') ? ' or vehicle' : ''}"></div><div id="cr"></div>`);
    if ($('[data-walkin]', card)) $('[data-walkin]', card).onclick = async () => { await setCust(null); };
    const load = async q => {
      const el = $('#cr', card);
      el.innerHTML = '<div class="spin"></div>';
      try {
        const r = await api('customers', { q, sort: 'name' });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.slice(0, 60).map((c, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px"><span class="av">${esc(initials(c.name))}</span>
          <span class="grow"><div class="t">${esc(c.name)}</div><div class="d">${esc(c.phone || '')}${c.type === 'dealer' ? ' · ' + esc(W('dealer')) : ''}</div></span>
          ${c.balance > 0.5 ? `<span class="right"><span class="small due num">due ${inr(c.balance)}</span>${dueDays(c)}</span>` : c.balance < -0.5 ? `<span class="small adv num">advance ${inr(-c.balance)}</span>` : ''}</button>`).join('')}</div>` : '<div class="empty">No customer found</div>';
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = () => { const c = r.rows[+b.dataset.i]; setCust({ id: c.id, name: c.name, type: c.type, state: c.state || '', balance: c.balance }); });
        if (q && can('customers.create') && mkNewWanted(r.rows, q)) {   // app 1.47.1: make the customer and put them on the bill
          el.insertAdjacentHTML('beforeend', mkNewRow('customer', q));
          $('[data-mknew]', el).onclick = async () => { await closeSheet(); customerForm(null, { name: q, onSaved: c => setCust({ id: c.id, name: c.name, type: c.type || 'retail', state: '', balance: 0 }) }); };
        }
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#cq', card).oninput = debounce(e => load(e.target.value.trim()));
    if (can('customers.view')) load(''); else $('#cq', card).parentElement.hidden = true;
  }
  async function setCust(c) {
    const was = B.cust?.type || 'retail';
    B.cust = c;
    await closeSheet();
    if (!D && c && c.balance < -0.5 && B.mode !== 'Credit' && !B.money) { B.mode = 'Credit'; toast('Advance ' + inr(-c.balance) + ' · this bill is taken from it'); }   // not paid in cash again
    if (B.lines.length && (c?.type || 'retail') !== was) {   // dealer / retail prices differ: price the bill again
      try {
        const r = await api('bill_items', { ids: B.lines.map(l => l.item_id).join(','), ctype: c?.type });
        r.rows.forEach(it => B.lines.forEach(l => { if (l.item_id === it.id && !l.custom) l.rate = it.price; }));   // a price typed by hand stays
        toast((c?.type === 'dealer' ? W('dealer') : 'Retail') + ' prices applied');
      } catch (e) { toast(e.message); }
    }
    draw();
  }
  async function save() {
    const t = totals();
    if (D) {
      if (!B.cust && !B.cname.trim()) { toast('Choose the customer or type the name'); return pickCustomer(); }
      const btn = $('#save'); busy(btn, true, 'Saving…');
      unsure = true; keep();
      try {
        const r = await post('doc_save', { kind: D, uuid: draftId, date: B.date, customer_id: B.cust ? B.cust.id : '', customer_name: B.cname, customer_phone: B.cphone, valid_until: B.valid, vehicle_no: B.vehicle, notes: B.notes, extra_discount: B.extra,
          lines: B.lines.map(l => ({ item_id: l.item_id, desc: l.name, qty: l.qty, rate: l.rate, disc: l.disc })) });
        leaveGuard = null; closed = true; draftDel(draftId);
        toast(dname + ' ' + r.no + ' saved'); stack.pop(); go('#/doc/' + r.id);
      } catch (e) { if (e.status) { unsure = false; keep(); } toast(e.message); busy(btn, false); }
      return;
    }
    if (B.mode === 'Credit' && !B.cust) { toast('Choose the customer for a credit bill'); return pickCustomer(); }
    const noSn = B.lines.filter(l => l.serial && snList(l).length < Math.ceil(l.qty));
    if (noSn.length && !await ask('Serial number missing for ' + noSn.map(l => l.name).join(', ') + '.\n\nSave the bill without it? (Tap Cancel, then the product, to add it.)')) return;
    const left = B.pending.map(p => p.name + ' × ' + qty(p.qty)).join(', ');
    if (left && !await ask(B.pending.length + ' line(s) from the photo are not on the bill: ' + left + '.\n\nSave now? They are written in the bill\'s note so you can add them later.')) return;
    const notes = left ? (B.notes ? B.notes + ' · ' : '') + 'To add: ' + left : B.notes;
    const typed = B.paid === '' ? t.total : parseFloat(String(B.paid).replace(/,/g, '')) || 0;
    if (B.money && !B.cust && typed > t.total + 0.009 && !E) {   // a walk-in has no account for the rest
      if (await ask(`${inr2(typed)} came, the bill is ${inr2(t.total)}. Choose the customer and the rest is kept in their account. For a walk-in, make the amount paid ${inr2(t.total)}.`, { ok: 'Choose the customer', no: 'Back' })) pickCustomer();
      return;
    }
    let paidFor = 'bill';
    const now = B.mode === 'Credit' ? 0 : (B.paid === '' ? t.total : Math.max(0, parseFloat(String(B.paid).replace(/,/g, '')) || 0)), old = !E && B.cust && B.cust.id !== start.direct_id ? +B.cust.balance || 0 : 0;
    if (old > 0.5 && now > 0 && now < t.total + old - 0.5) paidFor = await new Promise(ok => paidForSheet(now, t.total, old, ok));   // enough for both: nothing to ask
    const btn = $('#save'); busy(btn, true, 'Saving bill…');
    if (E) {   // app 1.41: the saved bill changes (stock moves by the difference, its PDF is made again)
      try {
        const r = await post('bill_update', { id: E.bill.id, date: B.date, customer_id: B.cust ? B.cust.id : '',
          lines: B.lines.map(l => ({ item_id: l.item_id, desc: l.name, hsn: l.hsn || '', gst: l.gst, qty: l.qty, rate: l.rate, disc: l.disc, serials: l.serials || '' })),
          extra_discount: B.extra, mode: B.mode, paid: B.mode === 'Credit' ? 0 : B.paid, notes: notes.slice(0, 500), ...(billAcc ? { account_id: billAcc } : {}) });
        leaveGuard = null; done(r);
      } catch (e) { toast(e.message); busy(btn, false); }
      return;
    }
    unsure = true; keep();   // until the shop answers
    try {
      const r = await post('bill_save', {
        type, date: B.date, customer_id: B.cust ? B.cust.id : (type === 'gst' && start.direct_id ? start.direct_id : ''),
        lines: B.lines.map(l => ({ item_id: l.item_id, qty: l.qty, rate: l.rate, disc: l.disc, serials: l.serials || '' })),
        extra_discount: B.extra, mode: B.mode, paid: B.mode === 'Credit' ? 0 : (B.paid === '' ? t.total : B.paid), paid_for: paidFor, notes: notes.slice(0, 500), ...(billAcc ? { account_id: billAcc } : {}),
        ...(B.money ? { keep_extra: 1, ...(B.money.bank ? { bank_msg: B.money.bank } : {}) } : {}), photos,
      });
      leaveGuard = null;
      closed = true; draftDel(draftId);
      if (B.money) moneyBillDone(B.money, r);
      done(r);
    } catch (e) { if (e.status) { unsure = false; keep(); } toast(e.message); busy(btn, false); }
  }
  function done(r) {   // the saved page: Share / Print buttons; nothing is shared by itself (asked 2026-12-24)
    const due = Math.max(0, r.total - r.paid);
    main.innerHTML = `<div class="card saved">${ic('check', 'big')}<h2>${r.receipt ? 'Receipt' : 'Bill'} ${esc(r.no)} ${r.edited ? 'updated' : 'saved'}</h2>
        <div class="v">${inr(r.total)}</div>${r.date ? `<p class="small muted" style="margin:2px 0 0">${dmy(r.date)}</p>` : ''}
        <div class="sums">${r.acct ? acctHtml(r.acct, { date: r.date, mode: r.mode || '' }) : `<div class="kv"><span>Total paid</span><span>${inr2(r.paid)}</span></div>
          <div class="kv"><span>This bill due</span><span class="${due > 0.5 ? 'due' : ''}">${inr2(due)}</span></div>
          ${r.balance !== null && r.balance !== undefined && Math.abs(r.balance - due) > 0.5 ? `<div class="kv"><span>${r.balance - due < 0 ? 'Previous advance' : 'Previous balance'}</span><span class="${r.balance - due > 0.5 ? 'due' : ''}">${inr2(Math.abs(r.balance - due))}</span></div>` : ''}
          ${r.balance !== null && r.balance !== undefined ? `<div class="kv b"><span>${r.balance < -0.5 ? 'Advance with us' : 'Balance amount (all bills)'}</span><span class="${r.balance > 0.5 ? 'due' : ''}">${inr2(Math.abs(r.balance))}</span></div>` : ''}`}</div>
        ${r.notes.map(n => `<div class="${/taken to the old/.test(n) ? 'locked' : 'err'}" style="text-align:left">${esc(n)}</div>`).join('')}</div>
      ${can('bills.view') ? `<div class="mainbar"><button class="btn wa" data-a="share">${ic('share')}Share</button>${saveBtn('data-a="save"')}<button class="btn" data-a="print">${ic('print')}Print</button></div>` : ''}
      <div class="card qk">${roundRow([
        can('bills.view') && { ic: 'file', t: 'Open the bill', tone: 'blue', href: '#/billview/' + r.id },
        { ic: 'plus', t: 'New bill', tone: 'violet', id: 'again' },
        (B.cust || r.party_id) && can('customers.view') && { ic: 'users', t: 'Customer', tone: 'teal', href: '#/customer/' + (B.cust ? B.cust.id : r.party_id) },
        menuStyle() === 'side' && { ic: 'home', t: 'Home', tone: 'green', href: '#/home' },
      ])}</div>`;
    main.querySelectorAll('[data-a]').forEach(b => b.onclick = () => b.dataset.a === 'share' ? billShare(r.id, b, r.receipt) : b.dataset.a === 'save' ? receiptSave(r.id, b) : billPrint(r.id, b));
    $('#again').onclick = e => { e.preventDefault(); stack.pop(); go('#/bill/' + (type === 'non_gst' ? 'cash' : 'gst')); };
  }
  /** Products (ids) onto the bill at this customer's price; rate = the rate written / said, or null. */
  async function addByIds(lines) {
    const r = await api('bill_items', { ids: lines.map(l => l.id).join(','), ctype: B.cust && B.cust.type === 'dealer' ? 'dealer' : 'retail' });
    let n = 0;
    for (const l of lines) { const it = r.rows.find(x => x.id === l.id); if (it) { addItem(it, l.rate != null ? +l.rate : null, l.qty || 1); n++; } }
    return n;
  }
  async function pendingTake(i, id) {
    const p = B.pending[i]; if (!p) return;
    try { if (await addByIds([{ id, qty: p.qty, rate: p.rate }])) { B.pending.splice(i, 1); draw(); } else toast('That product is no longer in the list'); }
    catch (e) { toast(e.message); }
  }
  function pendingSearch(i) {   // search our products for one line read from the photo
    const p = B.pending[i]; if (!p) return;
    const card = sheet(`<h3>Which product is it?</h3><p class="small muted" style="margin:-8px 0 8px">On the photo: <b>${esc(p.name)}</b> × ${qty(p.qty)}</p>
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="psq" type="search" value="${esc(p.q.split(' ').slice(0, 2).join(' '))}"></div><div id="psr"><div class="spin"></div></div>`);
    const load = async q => {
      const el = $('#psr', card);
      try {
        const r = await api('bill_items', { q, ctype: B.cust?.type });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.map((it, k) => `<button class="row" data-k="${k}" style="padding-left:2px;padding-right:2px">
            <span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))} · <span class="${it.qty <= 0 ? 'due' : ''}">${qty(it.qty)} in stock</span></div>${priceLine(it)}</span>
            <span class="right"><div class="b num">${inr2(p.rate != null ? p.rate : it.price)}</div></span></button>`).join('')}</div>` : '<div class="empty">No product found · try fewer words</div>';
        el.querySelectorAll('[data-k]').forEach(b => b.onclick = async () => { addItem(r.rows[+b.dataset.k], p.rate, p.qty); B.pending.splice(i, 1); await closeSheet(); draw(); });
        if (can('items.create') && mkNewWanted(r.rows, q)) {   // app 1.47.1: a new product with the photo's name
          el.insertAdjacentHTML('beforeend', mkNewRow('product', p.name));
          $('[data-mknew]', el).onclick = async () => { await closeSheet(); productForm(async it => {
            try { const x = (await api('bill_items', { ids: String(it.id), ctype: B.cust?.type })).rows.find(y => y.id === it.id); if (x) { addItem(x, p.rate, p.qty); B.pending.splice(i, 1); draw(); } } catch (e) { toast(e.message); }
          }, p.name); };
        }
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#psq', card).oninput = debounce(e => load(e.target.value.trim()));
    load($('#psq', card).value.trim());
  }
  function photoBill() {   // app 1.33: an order list / chit / bill photo → lines on this bill (sure matches) + the rest to pick
    const off = S().ai && S().ai.off;
    const card = sheet(`<h3>${ic('spark')}Bill from a photo</h3>
      <p class="small muted" style="margin:0 0 12px">Photo of a hand-written list, a chit, a WhatsApp order or an estimate. The AI reads each line and finds it in your products — you pick the ones it is not sure of. Nothing is saved until you press Save.</p>
      ${off ? `<div class="card empty" style="box-shadow:none;border:1px solid var(--line)">${ic('alert')}<p>${esc(off)}</p></div>` : `
      <div class="btns"><label class="btn">${ic('camera')}Take photo<input type="file" accept="image/*" capture="environment" hidden data-doc data-pb></label>
        <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" hidden data-doc data-pb></label></div>
      <p class="small muted" style="margin:10px 0 0">Flat, in good light, the whole list in the picture.</p>`}`);
    card.querySelectorAll('[data-pb]').forEach(inp => inp.onchange = async () => {
      const f = inp.files[0]; inp.value = '';
      if (!f) return;
      let photo;
      try { photo = await shrinkPhoto(f, 2000, 0.85); } catch (e) { return toast('This photo could not be read'); }
      await closeSheet();
      const ov = document.createElement('div');
      ov.className = 'scanning';
      ov.innerHTML = `<div class="scan-orb"></div><div class="scan-text"><b>Reading the list…</b><span>Finding each line in your products · up to a minute</span></div>`;
      document.body.appendChild(ov);
      try {
        const r = await post('sale_read', { photo });
        if (r.customer && !B.cust) { B.cust = r.customer; if (r.customer.balance < -0.5) B.mode = 'Credit'; }
        const n = r.lines.length ? await addByIds(r.lines) : 0;
        B.pending.push(...r.pending);
        ov.remove(); draw();
        toast(`${n} product${n === 1 ? '' : 's'} added${r.pending.length ? ' · ' + r.pending.length + ' to pick' : ''}${r.customer ? ' · customer ' + r.customer.name : ''}`);
        if (!r.customer && r.customer_text && !B.cust) toast('Customer on the photo: ' + r.customer_text + ' · tap Customer to choose');
      } catch (e) {
        ov.remove();
        sheet(`<h3>Could not read the photo</h3><div class="card empty" style="box-shadow:none">${ic('alert')}<p>${esc(e.message)}</p></div>
          <div class="btns"><button class="btn light" id="pbagain">${ic('camera')}Try again</button><button class="btn light" data-close>Type it in</button></div>`, c => { $('#pbagain', c).onclick = async () => { await closeSheet(); photoBill(); }; });
      }
    });
  }
  const fp = $('#fromphoto'); if (fp) fp.onclick = photoBill;
  draw();
  if (opt === 'photo' && photoBillOk()) photoBill();
  if (V && V.lines && V.lines.length) {   // the spoken products, at this customer's price (or the price that was said)
    try {
      const r = await api('bill_items', { ids: V.lines.map(l => l.id).join(','), ctype: B.cust && B.cust.type === 'dealer' ? 'dealer' : 'retail' });
      for (const l of V.lines) { const it = r.rows.find(x => x.id === l.id); if (it) addItem(it, l.rate != null ? +l.rate : null, l.qty || 1); }
      draw();
    } catch (e) { toast(e.message); }
  }
};

// ------------------------------------------------------------------ voice assistant (app 1.18, Premium)
// The phone listens (MainActivity: Android's speech recogniser, Tamil / English) → the shop's website understands it
// (the free reader first, the AI only as backup) → the app speaks the answer and does it: fill a bill, open a screen.
// App 1.19: it always finishes talking (and pauses) before it opens a screen or listens again; a spoken bill is read back
// and opens only after "yes"; a practice (tutorial) with the shop's own products, customers and suppliers — on first
// use, from the Practice button, and offered after a few commands in a row were not understood.
let voiceBill = null;
let stockMem = null;   // app 1.56: the search and filter to return to after a product
let stockFind = '';   // app 1.28: voice "open <product>" → Stock with that product searched
/** App 1.69: "₹500 received" → make the bill for it. M = {amount, from, mode, bank: the message for the shop | null, k}. cust = its id when known. */
let billMoney = null;
async function moneyBill(M, custId) {
  const K = billKinds().filter(k => k[0] === 'cash' || k[0] === 'gst'); let cust = null;
  if (!K.length) return toast('Your login may not make bills. Ask the admin.');
  if (custId) try { const c = (await api('customer', { id: custId })).customer; cust = { id: c.id, name: c.name, type: c.type, state: c.state || '', balance: c.balance }; } catch (e) { /* chosen on the bill */ }
  const start = k => { store.set('billLast', k); billMoney = M; billFor = cust; go('#/bill/' + k); };
  if (K.length === 1) return start(K[0][0]);
  const card = sheet(`<h3><span>Bill for</span> ${inr2(M.amount)}</h3><div class="bk">${K.map(([k, i, tone, t, s], n) => `<button type="button" class="bkb" style="--d:${n}" data-k="${k}"><span class="mi ${tone}">${ic(i)}</span><span class="grow"><b>${t}</b><small>${s}</small></span></button>`).join('')}</div>`);
  card.querySelectorAll('[data-k]').forEach(b => b.onclick = async () => { await closeSheet(); start(b.dataset.k); });
}
/** The bill is saved: its money is not asked again. An older shop website does not know the bank message: then it keeps waiting. */
function moneyBillDone(M, r) {
  if (M.bank) { if (r.bank_saved) { if (nativeHas('bankDone')) window.BilloraNative.bankDone(M.k); bankAns = {}; } else toast('Bill saved. The bank message is still in the list: choose Not for the shop.'); }
  else if (nativeHas('payDone')) window.BilloraNative.payDone(M.k);
}
let billFor = null;   // app 1.26: the customer a New bill starts with (New bill on the customer screen)
const voiceOk = () => !!(S() && S().ai && S().ai.voice) && nativeHas('listen');
const VOICE_ROUTES = { quick: '#/bill/gst', dashboard: '#/home', invoices: '#/bills', daybills: '#/bills', quotations: '#/bills', items: '#/stock',
  purchases: '#/purchases', new_purchase: '#/buy', returns: '#/purchases', suppliers: '#/purchases', customers: '#/customers',
  expenses: '#/expenses', reminders: '#/reminders', settings: '#/settings' };
const VOICE_END = '(?=[\\s.,!?]|$)';   // \b does not work after Tamil letters
const VOICE_YES = new RegExp('^\\s*(yes|yeah|yep|yup|ok|okay|sure|correct|right|make( it| the bill| bill)?|do it|go ahead|open( it)?|haan|ha|aama|aamaa|sari|seri|podu|ஆமா|ஆமாம்|சரி|போடு|ஓகே|ஓக்கே|எஸ்)' + VOICE_END, 'i');
const VOICE_NO = new RegExp('^\\s*(no|nope|cancel|stop|wrong|not now|later|venda|vendam|venam|illa|illai|வேண்டாம்|வேணாம்|இல்லை|இல்ல|நோ)' + VOICE_END, 'i');
const VOICE_FAILS_BEFORE_HELP = 3;   // misunderstood commands in a row before it offers the practice
function voiceMode() {
  if ($('#vmode')) return;
  let lang = store.get('voiceLang', 'en-IN'), state = 'idle', level = 0, shown = 0, alive = true, heard = '';
  let onHeard = null, afterSay = null, sayTimer = 0, waitTimer = 0, fails = 0, P = null;
  const T = (en, ta) => lang === 'ta-IN' ? ta : en;
  try { window.BilloraNative.setSpeechRate && window.BilloraNative.setSpeechRate(store.get('voiceRate', 0.85)); } catch (e) {}
  const el = document.createElement('div');
  el.id = 'vmode';
  el.innerHTML = `<canvas></canvas>
    <div class="vm-top"><div class="vm-tl"><button class="vm-lang" id="vml">${lang === 'ta-IN' ? 'தமிழ்' : 'English'}</button><button class="vm-lang" id="vmp">Practice</button><button class="vm-lang" id="vmr"></button></div>
      <button class="vm-x" id="vmx" aria-label="Close">${ic('close')}</button></div>
    <div class="vm-mid"><div class="vm-heard" id="vmh"></div><div class="vm-say" id="vms"></div><div class="vm-act" id="vma"></div></div>
    <div class="vm-bot"><div class="vm-state" id="vmst">Tap to speak</div>
      <div class="vm-hint" id="vmhint">“2 Amaron 35Ah for Ravi, UPI” · “Ravi balance” · “today's sales” · “open stock”</div></div>`;
  document.body.appendChild(el);
  const cv = $('canvas', el), g = cv.getContext('2d');
  const fit = () => { const d = window.devicePixelRatio || 1; cv.width = innerWidth * d; cv.height = innerHeight * d; g.setTransform(d, 0, 0, d, 0, 0); };
  fit(); addEventListener('resize', fit);
  // the sphere: points spread evenly over a ball (golden spiral), turning slowly; the voice makes it swell and ripple
  const N = 520, pts = [];
  for (let i = 0; i < N; i++) { const y = 1 - (i / (N - 1)) * 2, r = Math.sqrt(1 - y * y), t = i * 2.39996; pts.push([Math.cos(t) * r, y, Math.sin(t) * r, Math.random()]); }
  const t0 = performance.now();
  const frameFn = now => {
    if (!alive) return;
    const t = (now - t0) / 1000, W = innerWidth, H = innerHeight;
    shown += (level - shown) * 0.18;   // smooth the microphone level
    const busyPulse = state === 'thinking' ? 0.25 + 0.15 * Math.sin(t * 6) : state === 'speaking' ? 0.2 + 0.2 * Math.abs(Math.sin(t * 9)) : 0;
    const e = Math.max(shown, busyPulse);
    g.fillStyle = '#05060d'; g.fillRect(0, 0, W, H);
    // aurora: big soft colour clouds drifting behind
    const blobs = [[0.25, 0.3, '64,94,255'], [0.75, 0.35, '0,200,190'], [0.5, 0.78, '150,70,255'], [0.15, 0.8, '0,140,255']];
    blobs.forEach(([bx, by, c], k) => {
      const x = W * (bx + 0.12 * Math.sin(t * 0.21 + k * 1.7)), y = H * (by + 0.08 * Math.cos(t * 0.17 + k)), r = Math.max(W, H) * (0.42 + 0.06 * Math.sin(t * 0.3 + k) + e * 0.12);
      const gr = g.createRadialGradient(x, y, 0, x, y, r);
      gr.addColorStop(0, `rgba(${c},${0.20 + e * 0.18})`); gr.addColorStop(1, `rgba(${c},0)`);
      g.fillStyle = gr; g.fillRect(0, 0, W, H);
    });
    // the glowing ball of dots
    const cx = W / 2, cy = H * 0.34, R = Math.min(W, H) * (0.2 + e * 0.06), ry = t * 0.35, rx = 0.35 + 0.1 * Math.sin(t * 0.4);
    const cyR = Math.cos(ry), syR = Math.sin(ry), cxR = Math.cos(rx), sxR = Math.sin(rx);
    const glow = g.createRadialGradient(cx, cy, 0, cx, cy, R * 1.6);
    glow.addColorStop(0, `rgba(120,160,255,${0.22 + e * 0.35})`); glow.addColorStop(0.5, `rgba(80,60,255,${0.08 + e * 0.15})`); glow.addColorStop(1, 'rgba(0,0,0,0)');
    g.fillStyle = glow; g.fillRect(cx - R * 2, cy - R * 2, R * 4, R * 4);
    for (const [px, py, pz, ph] of pts) {
      const wob = 1 + e * 0.22 * Math.sin(t * 7 + ph * 12 + py * 5);   // ripples while you talk
      let x = px * cyR - pz * syR, z = px * syR + pz * cyR, y = py * cxR - z * sxR; z = py * sxR + z * cxR;
      const d = (z + 2.2) / 3.2, sx = cx + x * R * wob, sy = cy + y * R * wob;
      g.globalAlpha = Math.max(0.08, d * d) * (0.75 + 0.25 * Math.sin(t * 2 + ph * 6));
      g.fillStyle = z > 0 ? '#bfe3ff' : '#7f8cff';
      g.beginPath(); g.arc(sx, sy, 0.6 + d * 1.5 + e * 1.2, 0, 6.283); g.fill();
    }
    g.globalAlpha = 1;
    requestAnimationFrame(frameFn);
  };
  requestAnimationFrame(frameFn);
  const idleText = () => P ? T('Tap the ball when you are ready', 'தயாரானதும் பந்தைத் தட்டுங்கள்') : T('Tap to speak', 'பேச தட்டுங்கள்');
  const setState = (st, text) => { state = st; $('#vmst', el).textContent = text ?? (st === 'idle' ? idleText() : ''); el.dataset.state = st; };
  const box = () => $('#vma', el);
  const btn = (label, fn, cls = '') => { const b = document.createElement('button'); b.className = 'vm-btn ' + cls; b.textContent = label; b.onclick = e => { e.stopPropagation(); fn(); }; box().appendChild(b); return b; };
  const clearTimers = () => { clearTimeout(sayTimer); clearTimeout(waitTimer); };
  const close = () => {
    alive = false; clearTimers(); removeEventListener('resize', fit);
    try { window.BilloraNative.stopListening(); window.BilloraNative.stopSpeaking(); } catch (e) {}
    window.voiceEvent = null; el.classList.add('out'); setTimeout(() => el.remove(), 250);
  };
  window.voiceClose = close;
  const rates = [[0.85, 'Speed: normal', 'வேகம்: சாதாரணம்'], [0.7, 'Speed: slow', 'வேகம்: மெதுவாக'], [1, 'Speed: fast', 'வேகம்: வேகமாக']];
  const rateLabel = () => { const r = store.get('voiceRate', 0.85), x = rates.find(q => q[0] === r) || rates[0]; $('#vmr', el).textContent = T(x[1], x[2]); };
  if (!nativeHas('setSpeechRate')) $('#vmr', el).hidden = true;
  rateLabel();

  // ---- talking: always finish the sentence, pause, then go on
  const doneSaying = () => {
    if (!alive || state !== 'speaking') return;
    clearTimeout(sayTimer);
    const next = afterSay; afterSay = null;
    setState('idle');
    if (next) waitTimer = setTimeout(() => { if (alive) next(); }, 700);   // a breath before the next thing
  };
  const say = (text, then, display) => {
    clearTimers();
    try { window.BilloraNative.stopListening(); } catch (e) {}
    $('#vms', el).textContent = display ?? text;
    afterSay = then || null;
    if (!text) { state = 'speaking'; return doneSaying(); }
    setState('speaking', T('Speaking… tap to skip', 'பேசுகிறேன்… தவிர்க்க தட்டுங்கள்'));
    window.BilloraNative.speak(text, lang);
    sayTimer = setTimeout(doneSaying, 4000 + text.length * 140);   // in case the phone never says it finished
  };
  const listen = () => {
    if (!alive) return;
    clearTimers();
    heard = ''; $('#vmh', el).textContent = P ? $('#vmh', el).textContent : '';
    try { window.BilloraNative.stopSpeaking(); } catch (e) {}
    if (!window.BilloraNative.voiceAllowed()) { setState('idle', 'Allow the microphone…'); window.voiceState = ok => { if (ok) listen(); else setState('idle', 'Microphone not allowed — allow it in the phone\'s settings'); }; window.BilloraNative.askVoice(); return; }
    setState('listening', T('Listening…', 'கேட்கிறேன்…'));
    window.BilloraNative.listen(lang);
  };
  const listenFor = fn => { onHeard = fn; listen(); };
  const yesNo = (yes, no, other) => t => VOICE_YES.test(t) ? yes() : VOICE_NO.test(t) ? no() : other(t);
  const normal = () => { P = null; box().innerHTML = ''; $('#vmhint', el).hidden = false; onHeard = ask; };
  const hereFrom = () => location.hash.replace(/^#\/?/, '').split('/')[0] || 'home';

  // ---- normal use
  const ask = async text => {
    onHeard = ask; box().innerHTML = '';
    setState('thinking', T('Thinking…', 'யோசிக்கிறேன்…'));
    let r;
    try { r = await post('voice', { text, lang, page: hereFrom(), screen: 1 }); }
    catch (e) { $('#vms', el).textContent = e.message; return setState('idle'); }
    if (!alive) return;
    const missed = !!r.miss || r.do === 'none' || (r.do === 'bill' && !(r.lines || []).length);
    fails = missed ? fails + 1 : 0;
    if (missed && fails >= VOICE_FAILS_BEFORE_HELP) { fails = 0; return offerPractice(r.say); }
    if (r.do === 'bill' && can('bills.create') && (r.lines || []).length) return confirmBill(r);
    if (r.do === 'go') {
      const h = VOICE_ROUTES[r.page];
      if (h) return say(r.say || T('Opening.', 'திறக்கிறேன்.'), () => { close(); go(h); });
      return say(T('That screen is on the website, not in the app.', 'அந்தப் பக்கம் வெப்சைட்டில் மட்டும் உள்ளது.'), listen);
    }
    // app 1.28: the request belongs on another screen — ask first, then go there and do it on that screen
    if (r.do === 'elsewhere') {
      const h = VOICE_ROUTES[r.page];
      if (!h) return say(r.say || '', listen);
      btn(T('Open it', 'திற'), () => goThere());
      const goThere = () => { box().innerHTML = ''; go(h); setTimeout(() => { if (alive) ask(text); }, 900); };
      return say(r.say, () => listenFor(yesNo(goThere, () => { box().innerHTML = ''; say(T('Okay.', 'சரி.'), listen); }, ask)));
    }
    // app 1.28: found on this screen — open it straight away
    if (r.do === 'open') {
      const h = r.supplier_id ? '#/supplier/' + r.supplier_id : r.customer_id ? '#/customer/' + r.customer_id : r.item_id ? '#/stock' : '';
      if (h) { if (r.item_id) stockFind = r.search || ''; return say(r.say || '', () => { close(); go(h); }); }
    }
    if (r.customer_id && can('customers.view')) btn(T('Open customer', 'வாடிக்கையாளர் திற'), () => { close(); go('#/customer/' + r.customer_id); });
    else if (r.supplier_id && (can('suppliers.view') || can('purchases.view'))) btn(T('Open supplier', 'சப்ளையர் திற'), () => { close(); go('#/supplier/' + r.supplier_id); });
    else if (r.item_id && can('items.view')) btn(T('Open stock', 'ஸ்டாக் திற'), () => { close(); go('#/stock'); });
    let tip = '';
    if (missed && fails === VOICE_FAILS_BEFORE_HELP - 1) {
      tip = ' ' + T('Tip: speak a little slowly, and say the product the way it is written in your stock.', 'குறிப்பு: கொஞ்சம் மெதுவாக, ஸ்டாக்கில் உள்ள பெயரைச் சொல்லுங்கள்.');
      btn(T('Practice', 'பயிற்சி'), () => startPractice());
    }
    say((r.say || '') + tip, listen);
  };
  // a spoken bill: read it back, open it only after "yes"
  const confirmBill = r => {
    const c = box(); c.innerHTML = '';
    const card = document.createElement('div'); card.className = 'vm-card';
    card.innerHTML = r.lines.map(l => `<div><b>${esc(qty(l.qty))} ×</b> ${esc(l.name || '')}${l.rate != null ? ' @ ₹' + esc(l.rate) : ''}</div>`).join('')
      + (r.customer ? `<div class="m">${T('Customer', 'வாடிக்கையாளர்')}: ${esc(r.customer.name)}</div>` : '')
      + (r.payment ? `<div class="m">${T('Payment', 'பணம்')}: ${esc(r.payment)}</div>` : '')
      + ((r.missing || []).length ? `<div class="w">${T('Not found', 'கிடைக்கவில்லை')}: ${esc(r.missing.join(', '))}</div>` : '');
    c.appendChild(card);
    const make = () => {
      voiceBill = { lines: r.lines, customer: r.customer, payment: r.payment };
      say(T('Opening the bill.', 'பில் திறக்கிறேன்.'), () => { close(); go('#/bill/gst'); });
    };
    const again = () => { box().innerHTML = ''; say(T('Okay. Say the bill again.', 'சரி. பில்லை மீண்டும் சொல்லுங்கள்.'), () => listenFor(ask)); };
    btn(T('Make bill', 'பில் போடு'), make, 'pri'); btn(T('Say again', 'மீண்டும் சொல்'), again);
    say(`${r.say} ${T('Shall I make the bill? Say yes or no.', 'பில் போடவா? ஆமா அல்லது வேண்டாம் என்று சொல்லுங்கள்.')}`,
        () => listenFor(yesNo(make, again, ask)));
  };
  const offerPractice = lastSay => {
    box().innerHTML = '';
    const no = () => { box().innerHTML = ''; say(T('Okay. Tap the ball and speak when you are ready.', 'சரி. தயாரானதும் பந்தைத் தட்டிப் பேசுங்கள்.')); onHeard = ask; };
    btn(T('Start practice', 'பயிற்சி தொடங்கு'), () => startPractice(), 'pri'); btn(T('No thanks', 'வேண்டாம்'), no);
    say(`${lastSay || ''} ${T('I am finding it hard to understand. Shall I teach you with a short practice? Say yes or no.', 'எனக்குப் புரிவது கடினமாக உள்ளது. ஒரு சிறிய பயிற்சி தரவா? ஆமா அல்லது வேண்டாம் என்று சொல்லுங்கள்.')}`,
        () => listenFor(yesNo(() => startPractice(), no, ask)));
  };

  // ---- practice: lessons with this shop's own products, customers, suppliers (new picks every time)
  const LESSONS = { all: ['All lessons', 'எல்லா பாடங்களும்'], bill: ['Billing', 'பில்'], page: ['Open a screen', 'பக்கம் திறக்க'],
    party: ['Customers & suppliers', 'வாடிக்கையாளர் & சப்ளையர்'], stock: ['Stock & price', 'ஸ்டாக் & விலை'] };
  const shuffle = a => { a = a.slice(); for (let i = a.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [a[i], a[j]] = [a[j], a[i]]; } return a; };
  const PAGES = [['open stock', 'ஸ்டாக் திற', 'items', 'items.view', 'Stock', 'ஸ்டாக்'], ['open purchases', 'கொள்முதல் திற', 'purchases', 'purchases.view', 'Purchases', 'கொள்முதல்'],
    ['open customers', 'வாடிக்கையாளர் திற', 'customers', 'customers.view', 'Customers', 'வாடிக்கையாளர்'], ['open expenses', 'செலவு திற', 'expenses', 'expenses.view', 'Expenses', 'செலவு'],
    ['open bills', 'பில்கள் திற', 'invoices', 'bills.view', 'Bills', 'பில்கள்'], ['open reminders', 'நினைவூட்டல் திற', 'reminders', 'reminders.view', 'Reminders', 'நினைவூட்டல்']];
  const buildSteps = (ex, only) => {
    const it = shuffle(ex.items || []), cu = shuffle(ex.customers || []), su = shuffle(ex.suppliers || []), out = [];
    const want = k => only === 'all' || only === k;
    const has = (r, item, qty) => (r.lines || []).some(l => l.id === item.id && (qty == null || +l.qty === qty));
    if (want('bill') && can('bills.create') && it.length) {
      const a = it[0], b = it[1 % it.length], c2 = it[2 % it.length], d = it[3 % it.length];
      out.push({ title: T('Billing', 'பில்'), teach: T('To add a product to a bill, say the quantity first, then the product name.', 'பில்லில் பொருள் சேர்க்க, முதலில் எண்ணிக்கை, பிறகு பொருளின் பெயர் சொல்லுங்கள்.'),
        line: `2 ${a.say}`, check: r => r.do === 'bill' && has(r, a, 2), want: `2 × ${a.name}` });
      if (cu.length) {
        const k = cu[0];
        out.push({ title: T('Billing — customer and payment', 'பில் — வாடிக்கையாளர், பணம்'),
          teach: T('Add the customer with the word "for", and say how they pay: cash, UPI or credit.', 'வாடிக்கையாளர் பெயருடன் "க்கு" சேர்த்து, முதலில் சொல்லுங்கள். கடைசியில் கேஷ், யுபிஐ அல்லது கடன் சொல்லுங்கள்.'),
          line: T(`3 ${b.say} for ${k.say} cash`, `${k.say}க்கு 3 ${b.say} கேஷ்`),
          check: r => r.do === 'bill' && has(r, b, 3) && r.customer && r.customer.id === k.id && r.payment === 'Cash', want: `3 × ${b.name} · ${k.name} · Cash` });
      } else out.push({ title: T('Billing — payment', 'பில் — பணம்'), teach: T('Say how the customer pays at the end: cash, UPI or credit.', 'கடைசியில் கேஷ், யுபிஐ அல்லது கடன் சொல்லுங்கள்.'),
          line: T(`3 ${b.say} UPI`, `3 ${b.say} யுபிஐ`), check: r => r.do === 'bill' && has(r, b, 3) && r.payment === 'UPI', want: `3 × ${b.name} · UPI` });
      if (it.length > 2 && c2.id !== d.id) out.push({ title: T('Billing — two products', 'பில் — இரண்டு பொருட்கள்'),
          teach: T('For more than one product, join them with "and".', 'ஒன்றுக்கு மேல் பொருட்களை "மற்றும்" சொல்லி இணையுங்கள்.'),
          line: T(`1 ${c2.say} and 2 ${d.say}`, `1 ${c2.say} மற்றும் 2 ${d.say}`), check: r => r.do === 'bill' && has(r, c2) && has(r, d), want: `${c2.name} + ${d.name}` });
    }
    if (want('page')) {
      shuffle(PAGES.filter(p => can(p[3]))).slice(0, 2).forEach((p, i) => out.push({ title: T('Open a screen', 'பக்கம் திறக்க'),
        teach: i ? T('One more screen.', 'இன்னொரு பக்கம்.') : T('To open a screen, say "open" and the screen name.', 'ஒரு பக்கத்தைத் திறக்க, பக்கத்தின் பெயருடன் "திற" சொல்லுங்கள்.'),
        line: T(p[0], p[1]), check: r => r.do === 'go' && r.page === p[2], want: T(p[4], p[5]), good: T(`Correct! That opens ${p[4]}.`, `சரி! அது ${p[5]} பக்கத்தைத் திறக்கும்.`) }));
    }
    if (want('party')) {
      if (cu.length && can('customers.view')) { const k = cu[1 % cu.length];
        out.push({ title: T('Customer balance', 'வாடிக்கையாளர் பாக்கி'), teach: T('To know what a customer owes, say their name and "balance".', 'வாடிக்கையாளர் எவ்வளவு தர வேண்டும் என்று அறிய, பெயருடன் "பாக்கி" சொல்லுங்கள்.'),
          line: T(`${k.say} balance`, `${k.say} பாக்கி`), check: r => r.customer_id === k.id, want: k.name }); }
      if (su.length) { const s = su[0];
        out.push({ title: T('Supplier balance', 'சப்ளையர் பாக்கி'), teach: T('For a supplier, say "supplier", the name, and "balance".', 'சப்ளையருக்கு, "சப்ளையர்", பெயர், பிறகு "பாக்கி" சொல்லுங்கள்.'),
          line: T(`supplier ${s.say} balance`, `சப்ளையர் ${s.say} பாக்கி`), check: r => r.supplier_id === s.id, want: s.name }); }
    }
    if (want('stock')) {
      if (it.length) { const a = it[it.length > 4 ? 4 : 0], b = it[it.length > 5 ? 5 : it.length - 1];
        out.push({ title: T('Stock', 'ஸ்டாக்'), teach: T('To check stock, say the product and "stock".', 'கையிருப்பு அறிய, பொருளின் பெயருடன் "ஸ்டாக்" சொல்லுங்கள்.'),
          line: T(`${a.say} stock`, `${a.say} ஸ்டாக்`), check: r => r.item_id === a.id && /stock|கையிருப்பு/i.test(r.say || ''), want: a.name });
        out.push({ title: T('Price', 'விலை'), teach: T('To check a price, say the product and "price".', 'விலை அறிய, பொருளின் பெயருடன் "விலை" சொல்லுங்கள்.'),
          line: T(`${b.say} price`, `${b.say} விலை`), check: r => r.item_id === b.id && !/stock|கையிருப்பு/i.test(r.say || ''), want: b.name }); }
      out.push({ title: T("Today's sales", 'இன்றைய விற்பனை'), teach: T("To hear today's sales, say: today's sales.", 'இன்றைய விற்பனையை அறிய, "இன்றைய விற்பனை" என்று சொல்லுங்கள்.'),
        line: T("today's sales", 'இன்றைய விற்பனை'), check: r => r.do === 'answer' && !r.miss && /sales|விற்பனை/i.test(r.say || ''), want: T("today's sales", 'இன்றைய விற்பனை') });
    }
    return out;
  };
  const lessonMenu = () => {
    P = null; onHeard = null; clearTimers(); try { window.BilloraNative.stopListening(); window.BilloraNative.stopSpeaking(); } catch (e) {}
    box().innerHTML = ''; $('#vmh', el).textContent = T('Practice', 'பயிற்சி'); $('#vmhint', el).hidden = true;
    Object.entries(LESSONS).forEach(([k, l]) => btn(T(l[0], l[1]), () => startPractice(k), k === 'all' ? 'pri' : ''));
    btn(T('Back', 'பின்செல்'), () => { normal(); $('#vmh', el).textContent = ''; say(T('Tap the ball and speak.', 'பந்தைத் தட்டிப் பேசுங்கள்.')); });
    say(T('Choose a lesson. All lessons is best the first time.', 'ஒரு பாடத்தைத் தேர்ந்தெடுங்கள். முதல் முறை எல்லா பாடங்களும் சிறந்தது.'));
  };
  const startPractice = async (only = 'all') => {
    clearTimers(); try { window.BilloraNative.stopListening(); window.BilloraNative.stopSpeaking(); } catch (e) {}
    onHeard = null; box().innerHTML = ''; $('#vmhint', el).hidden = true; fails = 0;
    setState('thinking', T('Getting your practice ready…', 'பயிற்சி தயாராகிறது…'));
    let ex;
    try { ex = await api('voice_practice'); } catch (e) { $('#vms', el).textContent = e.message; return setState('idle'); }
    if (!alive) return;
    const steps = buildSteps(ex, only);
    if (!steps.length) { normal(); return say(T('There are no products or customers to practise with yet. Add some first.', 'பயிற்சிக்கு பொருட்களோ வாடிக்கையாளர்களோ இல்லை. முதலில் சேர்க்கவும்.')); }
    P = { ex, only, steps, i: 0, tries: 0, silent: 0, right: 0 };
    say(T(`A short practice: ${steps.length} things to say. I will tell you a sentence; after I finish, say it back to me. Nothing is saved and no screen opens.`,
          `சிறிய பயிற்சி: ${steps.length} வாக்கியங்கள். நான் ஒரு வாக்கியம் சொல்வேன்; நான் முடித்த பின் அதைத் திரும்பச் சொல்லுங்கள். எதுவும் சேமிக்கப்படாது.`), runStep);
  };
  const stepCard = s => {
    box().innerHTML = '';
    const card = document.createElement('div'); card.className = 'vm-card practice';
    card.innerHTML = `<div class="m">${T('Say', 'சொல்லுங்கள்')}:</div><div class="line">“${esc(s.line)}”</div>`
      + (P.tries ? `<div class="m">${T('Try', 'முயற்சி')} ${P.tries + 1} / 3</div>` : '');
    box().appendChild(card);
    btn(T('Hear again', 'மீண்டும் கேள்'), () => say(`${T('Say:', 'சொல்லுங்கள்:')} ${s.line}`, () => listenFor(tryStep), s.teach));
    btn(T('Skip', 'தவிர்'), nextStep); btn(T('Stop practice', 'பயிற்சி நிறுத்து'), finishPractice);
  };
  const runStep = () => {
    if (!P) return;
    const s = P.steps[P.i]; P.tries = 0; P.silent = 0;
    $('#vmh', el).textContent = `${T('Lesson', 'பாடம்')} ${P.i + 1} / ${P.steps.length} · ${s.title}`;
    stepCard(s);
    say(`${s.teach} ${T('Now say:', 'இப்போது சொல்லுங்கள்:')} ${s.line}`, () => listenFor(tryStep), s.teach);
  };
  const tryStep = async text => {
    if (!P) return;
    const s = P.steps[P.i];
    if (!text) {   // nothing heard: after twice, wait for a tap instead of asking again and again
      if (++P.silent >= 2) { $('#vms', el).textContent = T('I could not hear you. Tap the ball, then say:', 'கேட்கவில்லை. பந்தைத் தட்டி, சொல்லுங்கள்:') + ' ' + s.line; onHeard = tryStep; return setState('idle'); }
      return say(`${T('I did not hear anything. Say:', 'எதுவும் கேட்கவில்லை. சொல்லுங்கள்:')} ${s.line}`, () => listenFor(tryStep));
    }
    P.silent = 0;
    setState('thinking', T('Checking…', 'சரிபார்க்கிறேன்…'));
    let r;
    try { r = await post('voice', { text, lang, page: 'practice' }); } catch (e) { $('#vms', el).textContent = e.message; onHeard = tryStep; return setState('idle'); }
    if (!alive || !P) return;
    if (s.check(r)) {
      P.right++;
      const praise = shuffle([T('Correct!', 'சரி!'), T('Well done!', 'அருமை!'), T('Perfect!', 'மிகச் சரி!')])[0];
      return say(s.good || `${praise} ${r.say || ''}`, nextStep);
    }
    P.tries++;
    const got = r.say ? T('I understood: ', 'நான் புரிந்தது: ') + r.say + '. ' : '';
    if (P.tries >= 3) return say(`${got}${T("No problem, let's go to the next one. You can practise this again later.", 'பரவாயில்லை, அடுத்ததுக்குப் போவோம். பிறகு மீண்டும் பயிற்சி செய்யலாம்.')}`, nextStep);
    stepCard(s);
    const hint = P.tries === 2 ? T(' Speak slowly and clearly, a little closer to the phone.', ' மெதுவாக, தெளிவாக, போனுக்கு அருகில் பேசுங்கள்.') : '';
    say(`${got}${T('Not quite. I was expecting', 'சரியாக இல்லை. எதிர்பார்த்தது')} ${s.want}.${hint} ${T('Say it again:', 'மீண்டும் சொல்லுங்கள்:')} ${s.line}`, () => listenFor(tryStep),
        `${got}${T('Expected', 'எதிர்பார்த்தது')}: ${s.want}`);
  };
  const nextStep = () => { if (!P) return; P.i++; if (P.i >= P.steps.length) finishPractice(); else runStep(); };
  const finishPractice = () => {
    if (!P) return;
    const { right, steps, only } = P, n = Math.min(steps.length, P.i), weak = right < Math.ceil(steps.length * 0.6);
    store.set('voiceTrained', 1);
    if (n < steps.length) {   // stopped halfway: no score, no nagging
      normal(); $('#vmh', el).textContent = '';
      return say(T('Practice stopped. Tap Practice at the top whenever you want to continue.', 'பயிற்சி நிறுத்தப்பட்டது. மேலே உள்ள பயிற்சியைத் தட்டி எப்போது வேண்டுமானாலும் தொடரலாம்.'));
    }
    P = null; onHeard = null; box().innerHTML = ''; $('#vmh', el).textContent = T('Practice done', 'பயிற்சி முடிந்தது');
    const again = () => startPractice(only), use = () => { normal(); $('#vmh', el).textContent = ''; say(T('Great. Tap the ball and speak whenever you are ready.', 'நல்லது. தயாரானதும் பந்தைத் தட்டிப் பேசுங்கள்.')); };
    btn(T('Practice again', 'மீண்டும் பயிற்சி'), again, weak ? 'pri' : ''); btn(T('Start using voice', 'பயன்படுத்தத் தொடங்கு'), use, weak ? '' : 'pri');
    const score = n ? T(`You got ${right} of ${steps.length} right.`, `${steps.length}-இல் ${right} சரி.`) : '';
    if (weak) say(`${score} ${T('Shall we practise once more with different products and customers? Say yes or no.', 'வேறு பொருட்கள், வாடிக்கையாளர்களுடன் மீண்டும் பயிற்சி செய்யலாமா? ஆமா அல்லது வேண்டாம் சொல்லுங்கள்.')}`,
                  () => listenFor(yesNo(again, use, t => { normal(); ask(t); })));
    else say(`${score} ${T('You are ready. Tap the ball and speak whenever you want.', 'நீங்கள் தயார். எப்போது வேண்டுமானாலும் பந்தைத் தட்டிப் பேசுங்கள்.')}`, () => { normal(); });
  };

  // ---- the phone's events
  window.voiceEvent = ev => {
    if (!alive || !ev) return;
    if (ev.type === 'level') level = ev.v;
    else if (ev.type === 'partial') { heard = ev.text || heard; if (!P) $('#vmh', el).textContent = heard; else $('#vms', el).textContent = '“' + heard + '”'; }
    else if (ev.type === 'end') level = 0;
    else if ((ev.type === 'final' || ev.type === 'error') && state !== 'listening') level = 0;   // late news after it stopped listening: ignore
    else if (ev.type === 'final' || (ev.type === 'error' && ev.code === 'nomatch' && heard)) {
      level = 0; heard = ev.text || heard;
      if (!P) $('#vmh', el).textContent = heard;
      const fn = onHeard || ask;
      if (heard) fn(heard); else if (P) tryStep(''); else setState('idle');
    }
    else if (ev.type === 'error') {
      level = 0;
      if (ev.code === 'nomatch' && onHeard === tryStep) return tryStep('');
      setState('idle', ev.code === 'nomatch' ? T('Didn\'t hear that — tap to speak', 'கேட்கவில்லை — மீண்டும் தட்டுங்கள்') : ev.code === 'network' ? 'No internet for speech — check the connection' : ev.message || idleText());
    }
    else if (ev.type === 'spoken') doneSaying();
  };
  cv.onclick = () => {
    if (state === 'speaking') { try { window.BilloraNative.stopSpeaking(); } catch (e) {} clearTimers(); const next = afterSay; afterSay = null; setState('idle'); if (next) next(); else listen(); }
    else if (state === 'listening') { window.BilloraNative.stopListening(); setState('idle'); }
    else if (state === 'idle') { if (!onHeard) onHeard = ask; listen(); }
  };
  $('#vmst', el).onclick = cv.onclick;
  $('#vmx', el).onclick = close;
  $('#vmp', el).onclick = e => { e.stopPropagation(); lessonMenu(); };
  $('#vmr', el).onclick = e => {
    e.stopPropagation();
    const i = rates.findIndex(q => q[0] === store.get('voiceRate', 0.85)), x = rates[(i + 1) % rates.length];
    store.set('voiceRate', x[0]); window.BilloraNative.setSpeechRate(x[0]); rateLabel();
    say(T('This is how fast I will talk.', 'நான் இந்த வேகத்தில் பேசுவேன்.'));
  };
  $('#vml', el).onclick = e => {
    e.stopPropagation();
    lang = lang === 'ta-IN' ? 'en-IN' : 'ta-IN'; store.set('voiceLang', lang); $('#vml', el).textContent = lang === 'ta-IN' ? 'தமிழ்' : 'English'; rateLabel();
    $('#vmp', el).textContent = T('Practice', 'பயிற்சி');
    if (P) { P.steps = buildSteps(P.ex, P.only); P.i = Math.min(P.i, P.steps.length - 1); runStep(); }
    else if (state === 'listening') listen();
  };
  $('#vmp', el).textContent = T('Practice', 'பயிற்சி');
  // first time: teach before anything else
  if (!store.get('voiceTrained', 0)) {
    $('#vmhint', el).hidden = true;
    const skip = () => { store.set('voiceTrained', 1); normal(); say(T('Okay. Tap the ball and speak.', 'சரி. பந்தைத் தட்டிப் பேசுங்கள்.')); };
    btn(T('Start practice', 'பயிற்சி தொடங்கு'), () => startPractice(), 'pri'); btn(T('Skip', 'தவிர்'), skip);
    say(T('Welcome to the voice assistant. Before you start, a two minute practice with your own products and customers helps a lot. Shall we start? Say yes or no.',
          'குரல் உதவியாளருக்கு வரவேற்பு. தொடங்கும் முன், உங்கள் பொருட்கள், வாடிக்கையாளர்களுடன் இரண்டு நிமிட பயிற்சி உதவும். தொடங்கலாமா? ஆமா அல்லது வேண்டாம் சொல்லுங்கள்.'),
        () => listenFor(yesNo(() => startPractice(), skip, t => { store.set('voiceTrained', 1); normal(); ask(t); })),
        T('New here? A short practice teaches you what to say — with your own products and customers.', 'புதியவரா? உங்கள் பொருட்களுடன் ஒரு சிறிய பயிற்சி.'));
  } else { onHeard = ask; listen(); }
}


/** New purchase (supplier bill): supplier, bill no. and date, products with qty × rate (kept before GST, shown and typed with GST), paid now. Stock goes up on save. */
// ------------------------------------------------------------------ Scan bill (app 1.18): photo / PDF → AI reads it → New purchase, filled in
const aiScan = () => can('purchases.create') && !!(S() && S().ai && S().ai.scan);
const photoBillOk = () => can('bills.create') && !!(S() && S().ai && S().ai.photo);   // app 1.33: Bill from a photo (Enterprise / Premium)
let scanned = null;   // what the AI read, until the New purchase screen takes it
let addToBill = null; // app 1.27: lines read from a bill already entered, to add to it in Edit purchase
function scanBill() {
  const off = S().ai && S().ai.off;
  const card = sheet(`<h3>${ic('spark')}Scan supplier's bill</h3>
    <p class="small muted" style="margin:0 0 12px">The AI reads the supplier, bill number, date and every line, and fills in a New purchase. You check it before saving — nothing is saved until then.</p>
    ${off ? `<div class="card empty" style="box-shadow:none;border:1px solid var(--line)">${ic('alert')}<p>${esc(off)}</p></div>` : `
    <div class="btns"><label class="btn">${ic('camera')}Take photo<input type="file" accept="image/*" capture="environment" hidden data-doc data-sb></label>
      <label class="btn light">${ic('image')}Photo / PDF<input type="file" accept="image/*,application/pdf,.pdf" hidden data-doc data-sb></label></div>
    <p class="small muted" style="margin:10px 0 0">Lay the bill flat, in good light, the whole page in the picture.</p>`}`);
  card.querySelectorAll('[data-sb]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = '';
    if (!f) return;
    let file;
    try {
      if (f.type === 'application/pdf' || /\.pdf$/i.test(f.name)) {
        if (f.size > 5 * 1048576) return toast('That PDF is too big (up to 5 MB). Take a photo instead.');
        file = await new Promise((res, rej) => { const fr = new FileReader(); fr.onload = () => res(String(fr.result).replace(/^data:[^;,]*/, 'data:application/pdf')); fr.onerror = rej; fr.readAsDataURL(f); });
      } else file = await shrinkPhoto(f, 2400, 0.85);
    } catch (e) { return toast('This file could not be read'); }
    await closeSheet();
    const ov = document.createElement('div');
    ov.className = 'scanning';
    ov.innerHTML = `<div class="scan-orb"></div><div class="scan-text"><b>Reading the bill…</b><span>Supplier, date and every line · up to a minute</span></div>`;
    document.body.appendChild(ov);
    try {
      scanned = await post('bill_read', { file });
      ov.remove();
      if (location.hash === '#/buy') route(); else go('#/buy');
    } catch (e) {
      ov.remove();
      sheet(`<h3>Could not read the bill</h3><div class="card empty" style="box-shadow:none">${ic('alert')}<p>${esc(e.message)}</p></div>
        <div class="btns"><button class="btn light" id="sagain">${ic('camera')}Try again</button><a class="btn light" href="#/buy" data-close>Enter by hand</a></div>`, c => { $('#sagain', c).onclick = async () => { await closeSheet(); scanBill(); }; });
    }
  });
}

routes.buy = async (supArg, editId) => {
  const dr = !editId && String(supArg || '').startsWith('d-') ? draftGet(supArg.slice(2)) : null;   // app 1.48: an unfinished purchase opened again
  if (String(supArg || '').startsWith('d-')) supArg = null;
  const main = frame('purchases', { back: true, title: editId ? 'Edit purchase' : 'New purchase', sub: editId ? '' : dmy(ymd(new Date())),
    action: !editId && aiScan() ? `<button class="icon-btn" id="scanhere" aria-label="Scan bill">${ic('spark')}</button>` : '' });
  if ($('#scanhere')) $('#scanhere').onclick = scanBill;
  if (!can('purchases.create')) return showError(main, new Error('Your login may not enter purchases. Ask the admin.'));
  const bfiles = [], payPh = [], bmax = ((S() && S().att) || {}).buy || 1;   // app 1.60: the supplier's bill (app 1.69.1: several photos / PDFs) and the payment's photos, sent with Save (never in the draft: too big)
  const P = { sup: null, billNo: '', date: ymd(new Date()), lines: [], paid: '', mode: 'Cash', bdisc: '', bdtype: 'pct' };   // app 1.47.2: bdisc = discount on the whole bill (% or ₹), before the taxable value
  if (editId) {
    let r;
    try { r = await api('purchase', { id: editId }); } catch (e) { return showError(main, e, () => routes.buy(null, editId)); }
    const x = r.purchase;
    if (!x.can_edit || x.locked) return showError(main, new Error(x.locked || 'Your login may not edit purchases. Ask the admin.'));
    Object.assign(P, { sup: { id: x.supplier_id, name: x.supplier }, billNo: x.bill_no || '', date: x.date, paid: x.paid_now ? String(x.paid_now) : '', mode: x.mode || 'Cash',
      lines: buyLines(r.lines), bill: x.bill });
    $('.top h1').innerHTML = 'Edit purchase' + `<span class="sub">${esc(x.bill_no || '#' + x.id)} · ${esc(x.supplier)}</span>`;
    if (addToBill && addToBill.id === +editId) { P.lines.push(...addToBill.lines); toast(addToBill.lines.length + ' line(s) added — check and Save changes'); }
    addToBill = null;
  }
  if (supArg) { try { const r = await api('supplier', { id: supArg }); P.sup = { id: r.supplier.id, name: r.supplier.name }; } catch (e) { /* choose it below */ } }
  const R = !editId && (dr ? dr.scan : scanned) || null;   // a bill the AI just read: fill the purchase in, the person checks it
  scanned = null;
  if (dr) {
    for (const k of ['sup', 'billNo', 'date', 'lines', 'paid', 'mode', 'bdisc', 'bdtype', 'todo', 'draft']) if (dr[k] !== undefined && (k !== 'date' || dr[k])) P[k] = dr[k];
  } else if (R) {
    Object.assign(P, { sup: R.supplier, billNo: R.bill_no || '', date: R.bill_date || P.date, draft: R.draft_id,
      lines: R.lines.filter(l => l.item_id && !l.saved).map(l => ({ item_id: l.item_id, name: l.name, qty: l.qty || 1, free: 0, rate: l.rate || 0, gst: l.gst, warn: l.warn, bill_name: l.bill_name, memo: l.memo, serials: l.serials || '', serial: l.serial })),
      todo: R.lines.filter(l => !l.item_id && !l.saved) });
    if (R.existing) P.dup = R.existing;   // app 1.27: this bill is already entered — compare, never enter it twice
    else P.lines.push(...R.lines.filter(l => l.saved).map(l => ({ item_id: l.item_id, name: l.name, qty: l.qty || 1, free: 0, rate: l.rate || 0, gst: l.gst, warn: l.warn, bill_name: l.bill_name, serials: l.serials || '', serial: l.serial })));
    $('.top h1').innerHTML = 'Check the scanned bill' + `<span class="sub">${esc(R.bill_no ? 'Bill ' + R.bill_no : 'Read by AI')}</span>`;
  }
  const startLines = R ? '' : JSON.stringify(P.lines);
  let warnAt = 0, unsure = !!(dr && dr.unsure), closed = false;
  const draftId = dr ? dr.id : draftNew('buy');
  const keep = () => {   // app 1.48: an unfinished new purchase keeps itself until it is saved or deleted
    if (editId || closed || P.dup) return;
    if (P.lines.length || (P.todo || []).length) draftPut(draftId, 'buy', { sup: P.sup, billNo: P.billNo, date: !R && P.date === ymd(new Date()) ? '' : P.date, lines: P.lines, paid: P.paid, mode: P.mode,
      bdisc: P.bdisc, bdtype: P.bdtype, todo: P.todo, draft: P.draft, scan: R || undefined, total: totals().total, unsure });
    else if (draftGet(draftId)) draftDel(draftId);
  };
  leaveGuard = () => {
    if (!editId && !P.dup && (P.lines.length || (P.todo || []).length)) { toast('Not finished · kept in Purchases until you save or delete it'); return true; }
    if (P.dup || !P.lines.length || JSON.stringify(P.lines) === startLines || Date.now() - warnAt < 2500) return true;
    warnAt = Date.now(); toast('Press back again to leave without saving'); return false;
  };
  const r2 = n => Math.round(n * 100) / 100, r4 = n => Math.round(n * 10000) / 10000;
  /**
   * app 1.47.2: a line's discount — l.grate = rate before discount, l.disc + l.dtype (pct: % of qty × rate · amt: ₹ off the line);
   * l.rate stays the net rate per unit (what is saved). A ₹ discount is per line, so the net rate follows the quantity.
   */
  const lineOff = (l, q = l.qty, g = l.grate) => (l.dtype === 'amt' ? +l.disc || 0 : q * g * Math.min(+l.disc || 0, 100) / 100);
  const lineNet = l => { if (!(+l.disc > 0) || l.grate == null || !(l.qty > 0)) return; l.rate = r4(Math.max(0, l.qty * l.grate - lineOff(l)) / l.qty); };
  /** The bill's own discount (before the taxable value): its ₹ and the share kept of every line (applied to the rates on save). */
  const billOff = sub => { const d = Math.max(0, parseFloat(P.bdisc) || 0); return r2(Math.min(sub, P.bdtype === 'amt' ? d : sub * Math.min(d, 100) / 100)); };
  const totals = () => {
    P.lines.forEach(lineNet);
    const sub = r2(P.lines.reduce((t, l) => t + l.qty * l.rate, 0)), off = billOff(sub), k = sub > 0 ? (sub - off) / sub : 1;
    const gst = P.lines.reduce((t, l) => t + l.qty * l.rate * k * l.gst / 100, 0);
    return { sub, off, k, taxable: r2(sub - off), gst: r2(gst), total: r2(sub - off + gst) };
  };
  /** The lines to save: the bill discount spread over the net rates (so stock cost, GST and reports carry it). */
  const saveLines = extra => { const t = totals(); return P.lines.map(l => ({ item_id: l.item_id, qty: l.qty, free: l.free, rate: t.off > 0 ? r4(l.rate * t.k) : l.rate, gst: l.gst, bill_name: l.bill_name || '', ...extra(l) })); };
  const scanCard = () => {
    if (!R) return '';
    const t = totals(), diff = R.bill_total !== null ? Math.round((R.bill_total - t.total - (R.other_charges || 0)) * 100) / 100 : null;
    return `<div class="card scanbox"><div class="sb-h">${ic('spark')}<b>Read from the bill — check every line</b></div>
      ${R.duplicate && !P.dup ? `<p class="warnline">${ic('alert')}This supplier's bill ${esc(R.bill_no)} is already entered. <a href="#/purchase/${R.duplicate}">Open it</a></p>` : ''}
      ${!P.sup && R.new_supplier && R.new_supplier.name ? `<p class="small" style="margin:6px 0">Supplier on the bill: <b>${esc(R.new_supplier.name)}</b>${R.new_supplier.gstin ? ' · ' + esc(R.new_supplier.gstin) : ''}</p>
        ${can('suppliers.create') ? `<button class="btn light" id="newsupscan" style="margin-bottom:6px">${ic('plus')}Add ${esc(R.new_supplier.name)} as a new supplier</button>` : ''}` : ''}
      ${P.todo.length ? `<p class="small muted" style="margin:8px 0 6px">${P.todo.length} line${P.todo.length === 1 ? '' : 's'} not matched to your products — pick each one, or add it as new:</p>
        ${P.todo.map((u, i) => `<div class="todo"><div class="grow"><div class="t">${esc(u.bill_name || u.name)}</div><div class="d">${qty(u.qty)} × ${inr2(wGst(u.rate, u.gst))} with GST</div></div>
          <button class="btn light sm" data-tpick="${i}">Pick</button>${can('items.create') ? `<button class="btn light sm" data-tnew="${i}">New</button>` : ''}<button class="icon-btn" data-tskip="${i}" aria-label="Skip">${ic('close')}</button></div>`).join('')}` : ''}
      ${diff !== null && P.lines.length && !P.todo.length ? `<p class="small ${Math.abs(diff) > 1 ? 'due' : 'muted'}" style="margin:8px 0 0">Bill total ${inr2(R.bill_total)} · ${Math.abs(diff) > 1 ? 'differs by ' + inr2(Math.abs(diff)) + ' — check the rates and GST' : 'matches ✓'}</p>` : ''}
      ${R.old_balance ? obBlock(t) : ''}
      ${(R.notes || []).length ? `<p class="small muted" style="margin:8px 0 0">${R.notes.map(esc).join(' · ')}</p>` : ''}</div>`;
  };
  const dupCard = () => {   // the bill read is one already saved: what matches, what differs, what is new — nothing is entered twice
    const d = P.dup, read = R.lines.reduce((a, l) => a + l.qty * l.rate * (1 + l.gst / 100), 0) + (R.other_charges || 0);
    const billTot = R.bill_total !== null ? R.bill_total : r2(read), diff = r2(billTot - d.total), saved = R.lines.filter(l => l.saved);
    const extra = P.lines.length + P.todo.length;
    return `<div class="card scanbox"><div class="sb-h">${ic('check')}<b>Bill ${esc(d.bill_no)} is already entered</b></div>
      <p class="small" style="margin:4px 0 8px">Saved on ${dmy(d.date)} for ${inr2(d.total)}. Nothing is entered twice — check it against the paper bill below.</p>
      <div class="list" style="box-shadow:none;margin:0 0 8px">${saved.map(l => `<div class="row" style="padding-left:2px;padding-right:2px"><span class="grow">
          <div class="t" style="white-space:normal">${esc(l.saved.name)}</div>
          <div class="d">On the bill: ${esc(l.bill_name)} · ${qty(l.qty)} = ${inr2(l.qty * l.rate * (1 + l.gst / 100))}</div>
          ${l.saved.same ? '' : `<div class="d due">Saved: ${qty(l.saved.qty)} = ${inr2(l.saved.amount)} — differs</div>`}</span>
          <span class="${l.saved.same ? 'adv' : 'due'}">${ic(l.saved.same ? 'check' : 'alert', 'sm')}</span></div>`).join('')}</div>
      ${(d.missing || []).length ? `<p class="small due" style="margin:0 0 8px">${ic('alert', 'sm')} In the saved bill but not read on this one: ${d.missing.map(m => esc(m.name) + ' ' + qty(m.qty)).join(', ')}</p>` : ''}
      <div class="kv"><span>Total on the paper bill</span><span>${inr2(billTot)}</span></div>
      <div class="kv"><span>Saved bill ${esc(d.bill_no)}</span><span>${inr2(d.total)}</span></div>
      <p class="small ${Math.abs(diff) > 1 ? 'due' : 'adv'}" style="margin:4px 0 0">${Math.abs(diff) > 1 ? 'Differs by ' + inr2(Math.abs(diff)) + (diff > 0 ? ' — the paper bill is more' : ' — the saved bill is more') : ic('check', 'sm') + ' Totals match'}</p>
      ${extra ? `<p class="small muted" style="margin:10px 0 6px">${extra} line${extra === 1 ? '' : 's'} on the paper bill ${extra === 1 ? 'is' : 'are'} not in the saved bill:</p>
        ${P.lines.map((l, i) => `<div class="todo"><div class="grow"><div class="t">${esc(l.name)}</div><div class="d">${esc(l.bill_name || '')} · ${qty(l.qty)} × ${inr2(wGst(l.rate, l.gst))} with GST</div></div>
          <button class="btn light sm" data-xchg="${i}">Change</button><button class="icon-btn" data-xrm="${i}" aria-label="Leave out">${ic('close')}</button></div>`).join('')}
        ${P.todo.map((u, i) => `<div class="todo"><div class="grow"><div class="t">${esc(u.bill_name || u.name)}</div><div class="d">${qty(u.qty)} × ${inr2(wGst(u.rate, u.gst))} with GST</div></div>
          <button class="btn light sm" data-tpick="${i}">Pick</button>${can('items.create') ? `<button class="btn light sm" data-tnew="${i}">New</button>` : ''}<button class="icon-btn" data-tskip="${i}" aria-label="Skip">${ic('close')}</button></div>`).join('')}
        ${P.lines.length && can('purchases.edit') ? `<button class="btn" id="dupadd" style="margin-top:8px">${ic('plus')}Add ${P.lines.length} line${P.lines.length === 1 ? '' : 's'} to bill ${esc(d.bill_no)}</button>` : ''}` : ''}
      ${R.old_balance ? obBlock({ total: d.total }) : ''}
      <div class="btns" style="margin-top:10px"><a class="btn light" href="#/purchase/${d.id}">${ic('file')}Open bill ${esc(d.bill_no)}</a>
        <button class="btn light" id="dupnew">It is a different bill</button></div></div>`;
  };
  const obBlock = t => {   // the bill: this bill + old balance (O/B) = what the supplier says we owe; our books before this bill
    const bill = R.bill_total !== null ? R.bill_total : t.total, ob = P.ob, diff = ob ? Math.round((R.old_balance - ob.balance) * 100) / 100 : 0;
    return `<div class="obbox"><div class="kv"><span>This bill</span><span>${inr2(bill)}</span></div>
      <div class="kv"><span>Old balance on the bill (O/B)</span><span>${inr2(R.old_balance)}</span></div>
      <div class="kv total"><span>Total on the bill</span><span>${inr2(bill + R.old_balance)}</span></div>
      ${!P.sup ? '<p class="small muted" style="margin:6px 0 0">Choose the supplier to compare the old balance with your books.</p>'
        : !ob ? '<p class="small muted" style="margin:6px 0 0"><span class="spin sm"></span> Checking your books…</p>'
        : Math.abs(diff) <= 1 ? `<p class="small adv" style="margin:6px 0 0">${ic('check', 'sm')} Matches your books: you owed ${esc(P.sup.name)} ${inr2(ob.balance)} before this bill.</p>`
        : `<p class="small due" style="margin:6px 0 0">${ic('alert', 'sm')} Your books say ${inr2(ob.balance)} before this bill — the bill says ${inr2(R.old_balance)} (${diff > 0 ? 'more' : 'less'} by ${inr2(Math.abs(diff))}).</p>
          ${ob.can_set ? `<button class="btn light" id="obset" style="margin-top:6px">${ic('check')}Set the old balance to ${inr2(R.old_balance)}</button>
          <p class="small muted" style="margin:4px 0 0">Changes ${esc(P.sup.name)}'s opening balance so the balance before this bill is ${inr2(R.old_balance)}.${P.dup ? '' : ` After saving this purchase you will owe ${inr2(R.old_balance + t.total)} (less any later payments).`}</p>` : ''}`}</div>`;
  };
  const draw = () => {
    if (P.dup) return drawDup();
    keep();
    const t = totals();
    main.innerHTML = `${unsure ? `<div class="card">${draftUnsure({ unsure })}</div>` : ''}${scanCard()}<button class="card custpick" id="sup" ${editId ? 'disabled' : ''}><span class="av">${P.sup ? esc(initials(P.sup.name)) : ic('truck')}</span>
        <span class="grow"><span class="l">Supplier</span><b>${P.sup ? esc(P.sup.name) : 'Choose supplier'}</b></span>${editId ? '' : '<span class="muted small">Change</span>'}</button>
      <div class="card" style="display:grid;grid-template-columns:1fr 1fr;gap:10px;padding-bottom:2px">
        <label class="field"><span>Supplier bill no.</span><input id="bno" value="${esc(P.billNo)}" placeholder="Optional"></label>
        <label class="field"><span>Bill date</span><input id="bdt" type="date" value="${P.date}" max="${ymd(new Date())}"></label></div>
      <div class="list" id="lines">${P.lines.map((l, i) => `<div class="row bl"><button data-edit="${i}" style="all:unset;flex:1;min-width:0">
          <div class="t" style="white-space:normal">${esc(l.name)}</div>
          <div class="d">${+l.disc > 0 && l.grate != null ? `<s class="muted">${inr2(wGst(l.grate, l.gst))}</s> ` : ''}${inr2(wGst(l.rate, l.gst))} with GST${+l.disc > 0 ? ` · <span class="adv">${l.dtype === 'amt' ? inr2(l.disc) + ' off' : +l.disc + '% off'}</span>` : ''}${l.free ? ' · ' + qty(l.free) + ' free' : ''}${l.warn && l.warn.length ? ' · <span class="due">check</span>' : ''}${l.memo ? ' · <span class="adv">picked last time</span>' : ''}</div>
          ${l.bill_name && l.bill_name.toUpperCase() !== String(l.name).toUpperCase() ? `<div class="d">On the bill: ${esc(l.bill_name)}</div>` : ''}
          ${l.serials ? `<div class="d">S/N: ${esc(l.serials.split('\n').join(', '))}</div>` : (l.serial ? '<div class="d"><span class="due">Tap to add serial no.</span></div>' : '')}</button>
          <span class="right"><button class="b num amt" data-amt="${i}" aria-label="Change the amount">${inr2(l.qty * l.rate * (1 + l.gst / 100))}</button>
          <div class="step"><button data-dec="${i}" aria-label="Less">${ic(l.qty <= 1 ? 'trash' : 'minus')}</button><input class="num" data-pq="${i}" inputmode="decimal" value="${qty(l.qty)}" aria-label="Quantity"><button data-inc="${i}" aria-label="More">${ic('plus')}</button></div></span></div>`).join('')
        || '<div class="empty">No products yet</div>'}</div>
      <button class="btn light" id="addp">${ic('plus')}Add product</button>
      ${P.lines.length ? `<div class="card">
        <div class="kv"><span>Items (${P.lines.length}) before GST</span><span>${inr2(t.sub)}</span></div>
        <div class="kv bdisc"><span>Bill discount</span><span class="bd-in"><input id="bdisc" inputmode="decimal" placeholder="0" value="${esc(P.bdisc)}">${chipGroup('bdtype', [['pct', '%'], ['amt', '₹']], P.bdtype)}</span></div>
        ${t.off > 0 ? `<div class="kv"><span class="muted">Discount</span><span class="adv">− ${inr2(t.off)}</span></div>` : ''}
        <div class="kv"><span>Taxable value</span><span>${inr2(t.taxable)}</span></div>
        <div class="kv"><span>GST</span><span>${inr2(t.gst)}</span></div>
        <div class="kv total"><span>Total</span><span>${inr2(t.total)}</span></div></div>
      <div class="card"><div class="field"><span>Paid to supplier now</span>${chipGroup('mode', [['Cash', 'Cash'], ['UPI', 'UPI'], ['Bank', 'Bank'], ['Cheque', 'Cheque']], P.mode)}</div>
        <label class="field" style="margin:0"><span>Amount paid now (empty = nothing, all goes to dues)</span><input id="paid" inputmode="decimal" placeholder="0" value="${esc(P.paid)}"></label><div data-payph style="margin-top:12px"></div></div>` : ''}
      ${editId ? (P.bill ? '<div id="pbill"></div>' : '') : P.draft && bmax < 2 ? '' : `<div class="card"><h2>${ic('image')}Supplier's bill</h2><p class="small muted" style="margin:0 0 10px">${P.draft ? 'The scanned page is kept with the purchase. Add the other pages here.' : 'Keep photos or PDFs of the supplier\'s bill with this purchase.'}</p>
        ${bfiles.length ? `<div class="bphotos">${bfiles.map((f, i) => `<span class="bph">${f.pdf ? pdfTile(f.name) : `<img src="${f.data}" alt="Supplier's bill">`}<button type="button" data-bfrm="${i}" aria-label="Remove">${ic('close')}</button></span>`).join('')}</div>` : ''}
        ${bfiles.length + (P.draft ? 1 : 0) < bmax ? buyFileBtns('data-bf', bmax > 1) : ''}</div>`}
      ${P.lines.length ? `<button class="btn big" id="save">${ic('check')}${editId ? 'Save changes' : 'Save purchase'} · ${inr2(t.total)}</button>` : ''}`;
    if (!editId) $('#sup').onclick = pickSupplier;
    $('#addp').onclick = pickProduct;
    $('#bno').oninput = e => { P.billNo = e.target.value; keep(); };
    $('#bdt').onchange = e => { P.date = e.target.value || ymd(new Date()); draw(); };
    main.querySelectorAll('[data-inc]').forEach(b => b.onclick = () => { P.lines[+b.dataset.inc].qty++; draw(); });
    main.querySelectorAll('[data-dec]').forEach(b => b.onclick = () => { const l = P.lines[+b.dataset.dec]; if (l.qty <= 1) P.lines.splice(+b.dataset.dec, 1); else l.qty--; draw(); });
    main.querySelectorAll('[data-pq]').forEach(q => {   // type the quantity straight in (e.g. 40) instead of pressing + forty times
      q.onfocus = () => q.select();
      q.onkeydown = e => { if (e.key === 'Enter') q.blur(); };
      q.onchange = () => { const v = parseFloat(q.value), l = P.lines[+q.dataset.pq]; if (v > 0) l.qty = Math.round(v * 1000) / 1000; else toast('Quantity must be more than 0 · use − to remove'); draw(); };
    });
    main.querySelectorAll('[data-edit]').forEach(b => b.onclick = () => editLine(+b.dataset.edit));
    main.querySelectorAll('[data-amt]').forEach(b => b.onclick = () => editLine(+b.dataset.amt, 'amount'));
    wireChips(main, (k, v) => { if (k === 'mode') { P.mode = v; keep(); } if (k === 'bdtype') { P.bdtype = v; draw(); } });
    const bd = $('#bdisc'); if (bd) { bd.onchange = () => { P.bdisc = bd.value.trim(); draw(); }; bd.onkeydown = e => { if (e.key === 'Enter') bd.blur(); }; }
    obWire();
    const pd = $('#paid'); if (pd) pd.oninput = () => { P.paid = pd.value; keep(); };
    payPhotos($('[data-payph]', main), payPh);   // app 1.60: payment receipt or G-Pay screenshot
    if (P.bill && $('#pbill')) purchaseBillCard($('#pbill'), editId, P.bill, b => { P.bill = b; });
    main.querySelectorAll('[data-bf]').forEach(inp => inp.onchange = async () => {   // the website's own limit is checked when it is sent
      await takeEach(inp, bfiles, bmax - (P.draft ? 1 : 0), async f => ({ data: await buyFile(f, 10), name: f.name || '', pdf: isPdf(f) })); draw();
    });
    main.querySelectorAll('[data-bfrm]').forEach(b => b.onclick = () => { bfiles.splice(+b.dataset.bfrm, 1); draw(); });
    const sv = $('#save'); if (sv) sv.onclick = save;
    if (R) {
      const ns = $('#newsupscan'); if (ns) ns.onclick = () => supplierForm(x => { P.sup = { id: x.id, name: x.name }; toast('Supplier added'); draw(); }, R.new_supplier.name);
      main.querySelectorAll('[data-tpick]').forEach(b => b.onclick = () => pickFor(+b.dataset.tpick));
      main.querySelectorAll('[data-tnew]').forEach(b => b.onclick = () => { const u = P.todo[+b.dataset.tnew];
        productForm(it => { takeTodo(+b.dataset.tnew, it); }, u.name); });
      main.querySelectorAll('[data-tskip]').forEach(b => b.onclick = () => { P.todo.splice(+b.dataset.tskip, 1); draw(); });
    }
  };
  function obWire() {   // what we owed this supplier just before this bill (not today: later bills and payments left out)
    const obq = () => P.dup ? { id: P.sup.id, date: P.dup.date, purchase_id: P.dup.id } : { id: P.sup.id, date: P.date };
    const key = P.sup && JSON.stringify(obq());
    if (R && R.old_balance && P.sup && P.obFor !== key) {
      P.obFor = key; P.ob = null;
      api('supplier_ob', obq()).then(x => { P.ob = x; draw(); }).catch(() => {});
    }
    const obs = $('#obset'); if (obs) obs.onclick = async () => {
      busy(obs, true, 'Saving…');
      try { P.ob = await post('supplier_ob', { ...obq(), amount: R.old_balance, set: 1 }); toast('Old balance set to ' + inr2(R.old_balance)); draw(); }
      catch (e) { toast(e.message); busy(obs, false); }
    };
  }
  function drawDup() {
    main.innerHTML = dupCard();
    obWire();
    main.querySelectorAll('[data-tpick]').forEach(b => b.onclick = () => pickFor(+b.dataset.tpick));
    main.querySelectorAll('[data-tnew]').forEach(b => b.onclick = () => { const u = P.todo[+b.dataset.tnew]; productForm(it => { takeTodo(+b.dataset.tnew, it); }, u.name); });
    main.querySelectorAll('[data-tskip]').forEach(b => b.onclick = () => { P.todo.splice(+b.dataset.tskip, 1); draw(); });
    main.querySelectorAll('[data-xrm]').forEach(b => b.onclick = () => { P.lines.splice(+b.dataset.xrm, 1); draw(); });
    main.querySelectorAll('[data-xchg]').forEach(b => b.onclick = () => changeProduct(+b.dataset.xchg));
    $('#dupnew').onclick = () => {   // not the same bill after all (the supplier reused the number): enter it as a new purchase
      const d = P.dup; P.dup = null;
      P.lines.push(...R.lines.filter(l => l.saved).map(l => ({ item_id: l.item_id, name: l.name, qty: l.qty || 1, free: 0, rate: l.rate || 0, gst: l.gst, warn: l.warn, bill_name: l.bill_name, serials: l.serials || '', serial: l.serial })));
      R.duplicate = d.id; P.obFor = null; draw();
    };
    const add = $('#dupadd'); if (add) add.onclick = async () => {   // the saved bill opens in Edit with these lines added; saving there updates it
      if (P.todo.length && !await ask(P.todo.length + ' line(s) are not matched to a product and will be left out. Go on?')) return;
      addToBill = { id: P.dup.id, lines: P.lines.map(l => ({ ...l })) };
      leaveGuard = null; go('#/buyedit/' + P.dup.id);
    };
  }
  function changeProduct(i) {   // a line matched (or remembered) to a product: choose a different one, keeping the bill's quantity and rate
    const l = P.lines[i];
    findProduct(l.bill_name || l.name, async it => { Object.assign(l, { item_id: it.id, name: it.name, memo: false, serial: it.serial ?? (l.serials ? true : undefined) }); await closeSheet(); draw(); });
  }
  function takeTodo(i, it) {   // a line the AI read, now a product of the shop: keep the bill's quantity, rate and GST
    const u = P.todo[i];
    if (!u) return;
    P.todo.splice(i, 1);
    P.lines.push({ item_id: it.id, name: it.name, qty: u.qty || 1, free: 0, rate: u.rate || it.rate || 0, gst: u.gst ?? it.gst, bill_name: u.bill_name || u.name, serials: u.serials || '', serial: it.serial || !!u.serials || u.serial });
    draw();
  }
  function pickFor(i) {
    const u = P.todo[i];
    findProduct(u.bill_name || u.name, async it => { await closeSheet(); takeTodo(i, it); }, u.name,
      { name: u.name || u.bill_name, hsn: u.hsn || '', gst: u.gst, purchase: u.rate > 0 ? wGst(u.rate, u.gst) : 0, part: u.part || '', serial: !!u.serials });
  }
  function findProduct(written, onPick, start, pre) {
    const card = sheet(`<h3>Which product is this?</h3><p class="small muted" style="margin:0 0 8px">On the bill: <b>${esc(written)}</b></p>
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="fq" type="search" value="${esc(String(start || written).split(/\s+/).slice(0, 2).join(' '))}"></div><div id="fr"><div class="spin"></div></div>`);
    const load = async q => {
      const el = $('#fr', card);
      try {
        const r = await api('purchase_items', { q });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.map((it, k) => `<button class="row" data-k="${k}" style="padding-left:2px;padding-right:2px">
          <span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))}</div>${priceLine(it)}</span></button>`).join('')}</div>` : '<div class="empty">No product found — try fewer words</div>';
        el.querySelectorAll('[data-k]').forEach(b => b.onclick = () => onPick(r.rows[+b.dataset.k]));
        if (can('items.create') && mkNewWanted(r.rows, q)) {   // app 1.47.1: a new product with the bill's name, used for this line
          el.insertAdjacentHTML('beforeend', mkNewRow('product', written));
          $('[data-mknew]', el).onclick = async () => { await closeSheet(); productForm(it => onPick({ id: it.id, name: it.name, part: it.part, rate: it.rate, gst: it.gst, serial: !!it.serial }), pre || written); };
        }
      } catch (e) { showError(el, e, () => load(q)); }
    };
    $('#fq', card).oninput = debounce(e => load(e.target.value.trim()));
    load($('#fq', card).value.trim());
  }
  function pickSupplier() {
    const card = sheet(`<h3>Supplier</h3>${can('suppliers.create') ? `<button class="row pickrow" id="newsup">${ic('plus')}<span class="grow"><div class="t">New supplier</div><div class="d">Add one that is not in the list</div></span></button>` : ''}
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="sq" type="search" placeholder="Supplier name, phone or GSTIN"></div><div id="sr"></div>`);
    const load = async q => {
      const el = $('#sr', card);
      el.innerHTML = '<div class="spin"></div>';
      try {
        const r = await api('suppliers', { q, sort: q ? 'name' : 'bought' });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.slice(0, 60).map((x, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px"><span class="av">${esc(initials(x.name))}</span>
          <span class="grow"><div class="t">${esc(x.name)}</div><div class="d">${esc(x.phone || '')}${x.last_bill ? (x.phone ? '<br>' : '') + '<span>last</span> ' + dago(x.last_bill) : ''}</div></span>
          ${x.balance > 0.5 ? `<span class="right"><span class="small due num">owe ${inr(x.balance)}</span>${dueDays(x)}</span>` : ''}</button>`).join('')}</div>` : '<div class="empty">No supplier found</div>';
        if (q && $('#newsup', card) && mkNewWanted(r.rows, q)) { el.insertAdjacentHTML('beforeend', mkNewRow('supplier', q)); $('[data-mknew]', el).onclick = () => $('#newsup', card).click(); }
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = async () => { const x = r.rows[+b.dataset.i]; P.sup = { id: x.id, name: x.name }; await closeSheet(); draw(); });
      } catch (e) { showError(el, e, () => load(q)); }
    };
    if ($('#newsup', card)) $('#newsup', card).onclick = async () => {
      const typed = $('#sq', card).value.trim();
      await closeSheet();
      supplierForm(async x => { P.sup = { id: x.id, name: x.name }; toast('Supplier added'); draw(); }, typed);
    };
    $('#sq', card).oninput = debounce(e => load(e.target.value.trim()));
    load('');
  }
  /** app 1.55: which units came? — asked for the products just added that have serial numbers. */
  async function askLines(ids) {
    for (const l of P.lines.filter(x => x.serial && ids.has(x.item_id) && snSplit(x.serials).length < Math.ceil(x.qty + (x.free || 0)))) {
      const go = await askSerials(l, 'buy', P.lines.flatMap(x => x !== l && x.item_id === l.item_id ? snSplit(x.serials) : []));
      l.serials = snSplit(String(l.serials || '').toUpperCase()).join('\n'); draw();
      if (!go) return;
    }
  }
  function addLine(it, q = 1) {
    const l = P.lines.find(x => x.item_id === it.id);
    if (l) l.qty += q; else P.lines.push({ item_id: it.id, name: it.name, qty: q, free: 0, rate: it.rate ?? 0, gst: it.gst, serial: it.serial });
  }
  function pickProduct() {
    const card = sheet(`<h3>Add product</h3>${can('items.create') ? `<button class="row pickrow" id="newp">${ic('plus')}<span class="grow"><div class="t">New product</div><div class="d">Not in stock yet? Add it here</div></span></button>` : ''}
      <div class="search" style="box-shadow:none;border:1px solid var(--line)">${ic('search')}<input id="pq" type="search" placeholder="Product, ${esc(codeWord())}, brand or barcode"></div>
      <div id="pr"><div class="spin"></div></div><button class="btn" data-close style="margin-top:12px">Done</button>`);
    let added = 0, lastId = null; const picked = new Set();
    $('[data-close].btn', card).onclick = async e => { e.stopPropagation(); await closeSheet(); if (!editId) askLines(picked); };
    const load = async q => {
      const el = $('#pr', card);
      try {
        const r = await api('purchase_items', { q });
        el.innerHTML = r.rows.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.rows.map((it, i) => `<button class="row" data-i="${i}" style="padding-left:2px;padding-right:2px">
            <span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))} · ${qty(it.qty)} ${esc(it.unit || '')} in stock</div>${priceLine(it, 'cost')}${snFound(it.sn)}</span>
            <span class="right">${it.rate !== null ? `<div class="b num">${inr2(wGst(it.rate, it.gst))}</div><div class="d">with GST</div>` : ''}</span></button>`).join('')}</div>`
          : '<div class="empty">No product found</div>';
        if (q && $('#newp', card) && mkNewWanted(r.rows, q)) { el.insertAdjacentHTML('beforeend', mkNewRow('product', q)); $('[data-mknew]', el).onclick = () => $('#newp', card).click(); }
        markPicked(el, r.rows, P.lines, lastId);
        el.querySelectorAll('[data-i]').forEach(b => b.onclick = () => {
          const it = r.rows[+b.dataset.i];
          addLine(it); added++; lastId = it.id; picked.add(it.id); b.classList.add('added'); setTimeout(() => b.classList.remove('added'), 600);
          $('[data-close].btn', card).textContent = `Done · ${added} added`; draw(); markPicked(el, r.rows, P.lines, lastId);
        });
      } catch (e) { showError(el, e, () => load(q)); }
    };
    if ($('#newp', card)) $('#newp', card).onclick = async () => {
      const typed = $('#pq', card).value.trim();
      await closeSheet();
      productForm(it => { addLine(it); draw(); const i = P.lines.findIndex(x => x.item_id === it.id); if (i >= 0) editLine(i); }, typed);
    };
    $('#pq', card).oninput = debounce(e => load(e.target.value.trim()));
    load('');
  }
  function editLine(i, focus) {   // focus 'amount': came from tapping the line's amount — type the amount on the bill, the rate follows
    const l = P.lines[i];
    const amt = x => Math.round(x.qty * x.rate * (1 + x.gst / 100) * 100) / 100;
    const card = sheet(`<h3>${esc(l.name)}</h3><form>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" value="${qty(l.qty)}" required data-nofocus="1"></label>
        <label class="field"><span>Free (no charge)</span><input name="free" inputmode="decimal" value="${l.free || ''}" placeholder="0" data-nofocus="1"></label></div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <label class="field"><span>Rate with GST</span><input name="ratei" inputmode="decimal" data-calc value="${wGst(l.grate ?? l.rate, l.gst) || ''}" data-nofocus="1"></label>
        <label class="field"><span>Rate before GST</span><input name="rate" inputmode="decimal" data-calc value="${(l.grate ?? l.rate) || ''}" required data-nofocus="1"></label></div>
      <div><div class="field"><span>GST</span><select name="gst">${[0, 0.25, 3, 5, 12, 18, 28].map(g => `<option value="${g}" ${+l.gst === g ? 'selected' : ''}>${g}%</option>`).join('')}</select></div></div>
      <div class="field"><span>Discount (optional) — % of qty × rate, or ₹ off this line</span><div class="ld-row"><input name="disc" inputmode="decimal" data-calc value="${+l.disc > 0 ? l.disc : ''}" placeholder="0" data-nofocus="1">${chipGroup('dtype', [['pct', '%'], ['amt', '₹ off']], l.dtype || 'pct')}</div></div>
      <label class="field"><span>Amount with GST (as on the bill)</span><input name="amount" inputmode="decimal" data-calc value="${l.rate ? amt(l) : ''}" data-nofocus="1"></label>
      <p class="small muted" id="amh" style="margin:-4px 0 10px">Type any one — the other two are worked out. Bill without GST (estimate)? Choose GST 0%.</p>
      <div class="field"><span>Has serial numbers? (battery, inverter … — asked on every purchase and bill)</span>${chipGroup('hasn', [['1', 'Yes'], ['0', 'No']], l.serial || l.serials ? '1' : '0')}</div>
      <div id="snf" ${l.serial || l.serials ? '' : 'hidden'}>${snBoxHtml(l.serials)}<div class="small muted snhead" hidden>Added on the product — tap the ones on this purchase</div><div class="chips snpick" data-known></div></div>
      <button class="btn" type="submit">Update</button>
      ${l.bill_name ? `<button class="btn light" type="button" id="chg" style="margin-top:8px">${ic('search')}Different product</button>` : ''}
      <button class="btn light" type="button" id="rm" style="margin-top:8px">${ic('trash')}Remove</button></form>`);
    const f = $('form', card), num = el => parseFloat(el.value);
    let hasSn = l.serial || l.serials ? '1' : '0';
    const dt = () => f.dtype.value === 'amt' ? 'amt' : 'pct', dv = () => Math.max(0, parseFloat(f.disc.value) || 0);
    /** net rate per unit for the typed qty / rate / discount */
    const netFrom = (q2, g) => { const d = dv(); if (!(d > 0) || !(q2 > 0)) return g; return Math.max(0, q2 * g - (dt() === 'amt' ? d : q2 * g * Math.min(d, 100) / 100)) / q2; };
    wireChips(card, (k, v) => {
      if (k === 'hasn') { hasSn = v; $('#snf', card).hidden = v !== '1'; }
      if (k === 'dtype') (last === 'amount' ? fromAmount() : fromRate());
    });
    if ($('#chg', card)) $('#chg', card).onclick = async () => { await closeSheet(); changeProduct(i); };
    const fromAmount = () => {   // amount → rate (2 decimals, as stored), for the quantity and GST chosen
      const a = num(f.amount), q2 = num(f.qty), g = parseFloat(f.gst.value) || 0;
      if (!(a >= 0) || !(q2 > 0)) return;
      const net = a / q2 / (1 + g / 100), d = dv();   // the amount is after the discount: the rate before it is worked back
      const gr = !(d > 0) ? net : dt() === 'amt' ? (net * q2 + d) / q2 : d < 100 ? net / (1 - d / 100) : net;
      const rt = r4(gr);
      f.rate.value = rt; f.ratei.value = wGst(rt, g);
      $('#amh', card).textContent = inr2(wGst(rt, g)) + (d > 0 ? ' each with GST, before the discount' : ' each with GST');
    };
    const fromRate = () => {
      const g = parseFloat(f.gst.value) || 0;
      if (last === 'ratei') f.rate.value = num(f.ratei) >= 0 ? r4(num(f.ratei) / (1 + g / 100)) : ''; else f.ratei.value = num(f.rate) >= 0 ? wGst(num(f.rate), g) : '';
      const q2 = num(f.qty), rt = num(f.rate);
      if (q2 > 0 && rt >= 0) f.amount.value = amt({ qty: q2, rate: r4(netFrom(q2, rt)), gst: g });
      if (dv() > 0 && q2 > 0 && rt >= 0) $('#amh', card).textContent = inr2(wGst(netFrom(q2, rt), g)) + ' each after the discount, with GST';
    };
    f.disc.oninput = () => (last === 'amount' ? fromAmount() : fromRate());
    let last = focus === 'amount' ? 'amount' : 'rate';   // which one the person typed: changing qty / GST keeps that one
    f.amount.oninput = () => { last = 'amount'; fromAmount(); };
    f.rate.oninput = () => { last = 'rate'; fromRate(); };
    f.ratei.oninput = () => { last = 'ratei'; fromRate(); };
    f.qty.oninput = f.gst.onchange = () => (last === 'amount' ? fromAmount() : fromRate());
    setTimeout(() => { const el = focus === 'amount' ? f.amount : f.qty; el.focus(); el.select(); }, 250);
    if (f.serials) {   // app 1.55: scan / photo / gallery, and the numbers already entered on the product
      let known = [], mark = null;
      const sb = snBoxWire(card, { need: () => (parseFloat(f.qty.value) || 0) + (parseFloat(f.free.value) || 0), known: () => known, change: () => mark && mark() });
      f.qty.addEventListener('input', sb.count); f.free.addEventListener('input', sb.count);
      api('item_serials', { item_id: l.item_id }).then(r => {
        known = r.rows.filter(x => x.free).map(x => x.sn);
        $('.snhead', card).hidden = !known.length;
        mark = snChips($('[data-known]', card), known, sb, P.lines.flatMap(x => x !== l && x.item_id === l.item_id ? snSplit(x.serials) : []), '');
      }).catch(() => {});
    }
    f.onsubmit = async e => {
      e.preventDefault();
      if (last === 'amount') fromAmount();
      const q2 = parseFloat(f.qty.value), rt = parseFloat(f.rate.value), d = dv();
      if (!(q2 > 0) || !(rt >= 0)) { toast('Enter the quantity and rate'); return; }
      if (d > 0 && (dt() === 'pct' ? d > 100 : d > q2 * rt + 0.005)) { toast(dt() === 'pct' ? 'The discount cannot be more than 100 %' : 'The discount is more than the line (qty × rate)'); return; }
      Object.assign(l, { qty: q2, grate: rt, disc: d, dtype: dt(), rate: r4(netFrom(q2, rt)), free: Math.max(0, parseFloat(f.free.value) || 0), gst: parseFloat(f.gst.value) || 0 });
      if (f.serials) {
        l.serial = hasSn === '1';
        l.serials = l.serial ? [...new Set(f.serials.value.split(/[\n,;]+/).map(x => x.trim().toUpperCase()).filter(Boolean))].join('\n') : '';
      }
      await closeSheet(); draw();
    };
    $('#rm', card).onclick = async () => { P.lines.splice(i, 1); await closeSheet(); draw(); };
  }
  async function save() {
    if (!P.sup) { toast('Choose the supplier'); return pickSupplier(); }
    const zero = P.lines.find(l => !(l.rate > 0));
    const snCount = l => String(l.serials || '').split('\n').filter(Boolean).length;
    const noSn = editId ? [] : P.lines.filter(l => l.serial && snCount(l) < Math.ceil(l.qty));
    if (!zero && noSn.length && !await ask('Serial numbers missing for ' + noSn.map(l => l.name + ' (' + snCount(l) + ' of ' + qty(l.qty) + ')').join(', ') + '.\n\nSave the purchase without them? (Tap Cancel, then the product, to add them.)')) return;
    if (zero) { toast('Enter the rate of ' + zero.name); return editLine(P.lines.indexOf(zero)); }
    const overSn = editId ? P.lines.find(l => snCount(l) > Math.ceil(l.qty + (+l.free || 0))) : null;   // fewer units now: which number goes?
    if (overSn && !await ask(overSn.name + ': more serial numbers than units. Save anyway? (Tap Cancel, then the product, to remove one.)')) return;
    if (payPh.length && !(parseFloat(String(P.paid).replace(/,/g, '')) > 0)) { toast('Type the amount paid, or remove the payment photo'); return $('#paid').focus(); }
    const btn = $('#save'); busy(btn, true, 'Saving…');
    if (editId) {
      try {
        const r = await post('purchase_update', { ...(payPh.length ? { photos: payPh } : {}), id: editId, bill_no: P.billNo, bill_date: P.date, mode: P.mode, paid: P.paid,
          lines: saveLines(l => ({ serials: l.serials || '', ...(l.serial === undefined ? {} : { has_serial: l.serial ? 1 : 0 }) })) });
        leaveGuard = null;
        toast(r.warn || 'Purchase updated · ' + inr2(r.total) + ' · stock adjusted');
        stack.pop(); backing = true; go('#/purchase/' + editId);
      } catch (e) { toast(e.message); busy(btn, false); }
      return;
    }
    try {
      if (P.todo && P.todo.length && !await ask(P.todo.length + ' line(s) from the bill are not matched to a product and will be left out. Save anyway?')) { busy(btn, false); return; }
      unsure = true; keep();   // until the shop answers
      const r = await post('purchase_save', { ...(payPh.length ? { photos: payPh } : {}), supplier_id: P.sup.id, bill_no: P.billNo, bill_date: P.date, mode: P.mode, paid: P.paid, draft_id: P.draft || 0,
        lines: saveLines(l => ({ serials: l.serials || '', ...(l.serial === undefined ? {} : { has_serial: l.serial ? 1 : 0 }) })) });
      leaveGuard = null;
      closed = true; draftDel(draftId);
      let fileErr = '';
      if (r.warn) toast(r.warn);
      for (const f of bfiles) {   // app 1.60: after the purchase is safe, so a bad file never loses it
        const max = ((r.bill && r.bill.max_mb) || 2) * 1048576;
        if (f.data.length > max) fileErr = 'That file is too big for the website (up to ' + (max * 0.7 / 1048576).toFixed(1) + ' MB)';
        else try { const s = await post('purchase_bill_save', { id: r.id, file: f.data, add: 1 }); r.bill = s.bill; } catch (e) { fileErr = e.message; }
      }
      main.innerHTML = `<div class="card saved">${ic('check', 'big')}<h2>Purchase saved</h2><div class="v">${inr2(r.total)}</div>
          <div class="sums"><div class="kv"><span>Supplier</span><span>${esc(P.sup.name)}</span></div>
            <div class="kv"><span>Paid now</span><span>${inr2(r.paid)}</span></div>
            <div class="kv b"><span>We owe ${esc(P.sup.name)} (all bills)</span><span class="${r.balance > 0.5 ? 'due' : ''}">${inr2(r.balance)}</span></div></div>
          <p class="small muted" style="margin:10px 0 0">Stock is updated for ${P.lines.length} product${P.lines.length === 1 ? '' : 's'}.</p>${fileErr ? `<div class="err" style="text-align:left;margin-top:10px"><b>${bfiles.length > 1 ? 'A file of the supplier\'s bill was not saved' : 'Supplier\'s bill not saved'}</b><br>${esc(fileErr)}</div>` : ''}</div>
        ${r.bill && r.bill.can ? '<div id="pbill"></div>' : ''}
        <div class="card qk">${roundRow([
          can('purchases.view') && { ic: 'file', t: 'Open the purchase', tone: 'blue', href: '#/purchase/' + r.id },
          { ic: 'plus', t: 'New purchase', tone: 'violet', id: 'again' },
          (can('suppliers.view') || can('purchases.view')) && { ic: 'truck', t: 'Supplier', tone: 'orange', href: '#/supplier/' + P.sup.id },
        ])}</div>`;
      if (r.bill && r.bill.can) purchaseBillCard($('#pbill', main), r.id, r.bill);
      $('#again').onclick = e => { e.preventDefault(); stack.pop(); go('#/buy'); };
    } catch (e) { if (e.status && !closed) { unsure = false; keep(); } toast(e.message); busy(btn, false); }
  }
  draw();
  if (!P.sup && !editId && !R && !dr) pickSupplier();
};

/** One bill: what was sold, totals, paid / pending, then download the GST bill or the receipt, or send either on WhatsApp. */
routes.billview = async (id) => {
  const main = frame('bills', { back: true, title: 'Bill' });
  if (!can('bills.view')) return showError(main, new Error('Your login may not see bills. Ask the admin.'));
  let r;
  try { r = await api('bill', { id }); } catch (e) { return showError(main, e, () => routes.billview(id)); }
  const b = r.bill, gst = b.type === 'gst';
  $('.top h1').innerHTML = esc(b.no) + `<span class="sub">${dago(b.date)} · ${gst ? 'GST bill' : 'Cash bill'}</span>`;
  const st = { paid: ['ok', 'Paid'], partial: ['low', 'Part paid'], unpaid: ['out', 'Unpaid'] }[b.status] || ['', b.status];
  const onAcc = b.on_account > 0.5 ? `<div class="kv"><span>Of this, paid on account (no bill chosen)</span><span>${inr2(b.on_account)}</span></div>` : '';   // app 1.69: such money settles the oldest bills first
  const owed = b.due > 0.5 && !!r.can_collect, custId = b.customer_id || b.party_id, cust = custId && can('customers.view');   // app 1.69: party_id = also the account of the direct customers
  main.innerHTML = `<div class="phero ${{ paid: 'green', partial: 'orange', unpaid: 'red' }[b.status] || 'blue'}"><div class="ph-top"><span class="ph-av">${esc(initials(b.customer))}</span><div class="grow"><b>${cust ? `<a class="plink" href="#/customer/${custId}"><span translate="no">${esc(b.customer)}</span>${ic('back', 'chev')}</a>` : esc(b.customer)}</b><small>${esc([b.phone, b.note].filter(Boolean).join(' · '))}</small></div><span class="ph-badge">${st[1]}</span></div>
      <div class="ph-v">${up(b.total)}</div><div class="ph-s">${b.due > 0.5 ? 'Paid ' + inr2(b.paid) + ' · due ' + inr2(b.due) : 'Fully paid'}</div></div>
    <div class="mainbar"><button class="btn wa" id="bshare">${ic('share')}Share</button>${saveBtn()}
      ${owed ? `<button class="btn" id="bcol">${ic('rupee')}Collect ${inr2(b.due)}</button>` : `<button class="btn" id="bprint">${ic('print')}Print</button>`}${plusBtn()}</div>
    <div class="card" style="margin-top:14px"><h2>Items (${r.lines.length})</h2>
      ${r.lines.map(l => `<div class="kv" style="align-items:flex-start"><span style="color:var(--text);min-width:0"><div style="white-space:normal">${esc(l.name)}</div>
        <div class="small muted">${l.hsn && gst ? 'HSN ' + esc(l.hsn) + ' · ' : ''}${qty(l.qty)} ${esc(l.unit || '')} × ${inr2(l.rate)}${l.disc ? ' − ' + inr2(l.disc) : ''}${gst ? ' · GST ' + (+l.gst) + '%' : ''}</div>${l.serials && l.serials.length ? `<div class="small muted">${l.serials.length === 1 ? 'S/N: ' + esc(l.serials[0]) : 'S/N:' + l.serials.map((x, i) => `<div style="padding-left:14px">${i + 1}) ${esc(x)}</div>`).join('')}</div>` : ''}</span>
        <span class="num b" style="flex:none">${inr2(l.amount)}</span></div>`).join('') || '<div class="empty">No items</div>'}</div>
    <div class="card">
      ${b.discount ? `<div class="kv"><span>Discount</span><span>−${inr2(b.discount)}</span></div>` : ''}
      ${gst ? `<div class="kv"><span>Taxable value</span><span>${inr2(b.taxable)}</span></div>
        ${b.igst ? `<div class="kv"><span>IGST</span><span>${inr2(b.igst)}</span></div>` : `<div class="kv"><span>CGST</span><span>${inr2(b.cgst)}</span></div><div class="kv"><span>SGST</span><span>${inr2(b.sgst)}</span></div>`}` : ''}
      ${Math.abs(b.round) > 0.004 ? `<div class="kv"><span>Round off</span><span>${(b.round > 0 ? '+' : '−') + inr2(Math.abs(b.round))}</span></div>` : ''}
      <div class="kv total"><span>Total</span><span>${inr2(b.total)}</span></div>
      ${b.acct ? acctHtml(b.acct, b) + onAcc + `<div class="kv"><span>This bill due</span><span class="${b.due > 0.5 ? 'due' : ''}">${inr2(b.due)}</span></div>` : `<div class="kv"><span>Total paid${b.mode && b.mode !== 'Credit' ? ' · ' + esc(b.mode === 'Bank Transfer' ? 'Bank' : b.mode) : ''}</span><span>${inr2(b.paid)}</span></div>${onAcc}
      <div class="kv"><span>This bill due</span><span class="${b.due > 0.5 ? 'due' : ''}">${inr2(b.due)}</span></div>
      ${b.balance !== null && b.balance !== undefined && Math.abs(b.balance - b.due) > 0.5 ? `<div class="kv"><span>${b.balance - b.due < 0 ? 'Previous advance' : 'Previous balance'}</span><span class="${b.balance - b.due > 0.5 ? 'due' : ''}">${inr2(Math.abs(b.balance - b.due))}</span></div>` : ''}
      ${b.balance !== null ? `<div class="kv b"><span>${b.balance < -0.5 ? 'Advance with us' : 'Balance amount (all bills)'}</span><span class="${b.balance > 0.5 ? 'due' : ''}">${inr2(Math.abs(b.balance))}</span></div>` : ''}`}
      ${r.payments.length ? `<h2 style="margin-top:12px">Payments after the bill</h2>${r.payments.map(p => `<div class="kv"><span>${dago(p.date)} · ${esc(p.mode)}${p.note ? ' · ' + esc(p.note) : ''}</span><span>${inr2(p.amount)}</span></div>`).join('')}` : ''}
      ${b.notes ? `<p class="small muted" style="margin:8px 0 0">${esc(b.notes)}</p>` : ''}</div>
    <div id="bphotos"></div>`;
  $('#bshare', main).onclick = e => billShare(b.id, e.currentTarget, b.receipt);
  $('.mainbar [data-save]', main).onclick = e => receiptSave(b.id, e.currentTarget);
  countUps(main);
  const again = () => routes.billview(id), collect = () => billCollect(b, r.upi, again);
  if ($('#bprint', main)) $('#bprint', main).onclick = e => billPrint(b.id, e.currentTarget);
  if ($('#bcol', main)) $('#bcol', main).onclick = collect;
  $('#plus', main).onclick = () => plusSheet('Bill ' + b.no, [
    ['This bill', [
      { ic: 'print', t: 'Print', tone: 'blue', run: () => billPrint(b.id, $('#plus')) },
      r.can_edit && { ic: 'edit', t: 'Edit bill', tone: 'violet', href: '#/bill/edit/' + b.id },
      can('creditnotes.create') && { ic: 'undo', t: 'Return items', tone: 'orange', run: () => returnSheet('sale', b.id, again) },
      r.photo_rights && r.photo_rights.add && { ic: 'camera', t: r.photo_rights.pdf_max ? 'Photo / PDF' : 'Add photo', tone: 'rose', run: () => { const el = $('#bphotos'); el.scrollIntoView({ behavior: calm() ? 'auto' : 'smooth', block: 'center' }); el.classList.add('flash'); setTimeout(() => el.classList.remove('flash'), 1600); } },
      owed && r.upi && { ic: 'qr', t: 'UPI QR', tone: 'teal', run: () => upiSheet(b, r.upi) },
      r.del && { ic: 'trash', t: 'Cancel bill', tone: 'red', run: () => deleteNowSheet('bill', b.id, 'bill', () => go('#/bills')) },   // app 1.77
    ]],
    ['Customer', [
      cust && { ic: 'wallet', t: 'Ledger', tone: 'blue', href: '#/customer/' + custId + '/ledger' },
      b.phone && { ic: 'phone', t: 'Call', tone: 'green', run: () => { location.href = 'tel:' + b.phone; } },
      b.due > 0.5 && b.customer_id && can('reminders.send') && { ic: 'bell', t: 'Due date', tone: 'orange', run: () => taskForm(null, { kind: 'payment', party_key: 'c:' + b.customer_id, title: 'Bill ' + b.no, amount: b.due, date: dayPlus(1), time: '10:00', remind_before: 0, back: '#/billview/' + b.id }) },
      canBillAny() && { ic: 'plus', t: 'New bill', tone: 'violet', run: () => billChooser() },
    ]],
  ]);
  billPhotosCard($('#bphotos', main), b.id, r.photos || [], r.photo_rights);
};

// ---------- app 1.54: photos with a payment (signed receipt, G-Pay / bank screenshot …), received or given, customer or supplier
/** Camera / Gallery tiles on a payment form; returns the list of data URLs it fills. The shop's server must know them (V068). */
function payPhotos(el, list = []) {   // list: kept by the caller when its form is drawn again
  const max = (S() && S().pay_photos) || 0;
  if (!el || !max) return list;
  const draw = () => {
    el.innerHTML = `<div class="field"><span>Photo (optional)</span><div class="bphotos">${list.map((p, i) => `<span class="bph"><img src="${p}" alt="Payment photo"><button type="button" data-ppr="${i}" aria-label="Remove">${ic('close')}</button></span>`).join('')}
      ${list.length < max ? `<label class="bph bph-add">${ic('camera')}<small>Camera</small><input type="file" accept="image/*" capture="environment" hidden data-doc data-ppa></label>
      <label class="bph bph-add">${ic('image')}<small>Gallery</small><input type="file" accept="image/*" multiple hidden data-doc data-ppa></label>` : ''}</div>
      <p class="small muted" style="margin:4px 0 0">Signed receipt, G-Pay or bank screenshot …</p></div>`;
    el.querySelectorAll('[data-ppr]').forEach(b => b.onclick = () => { list.splice(+b.dataset.ppr, 1); draw(); });
    el.querySelectorAll('[data-ppa]').forEach(inp => inp.onchange = async () => { await takeEach(inp, list, max, payPhoto); draw(); });
  };
  draw();
  return list;
}
/** The photos of a saved payment, under its receipt: see, add, remove. kind customer | supplier */
function payPhotosCard(el, kind, payId, list, rights) {
  if (!el || !rights || (!list.length && !rights.add)) return;
  el.innerHTML = `<div style="margin-top:14px"><b>${ic('image', 'sm')} Payment photos${list.length ? ' (' + list.length + ')' : ''}</b><div class="bphotos" style="margin-top:8px">
    ${list.map(p => `<span class="bph"><img src="${p.thumb}" alt="Payment photo" data-ppv="${p.id}">${rights.del ? `<button type="button" data-ppd="${p.id}" aria-label="Remove">${ic('close')}</button>` : ''}</span>`).join('')}
    ${rights.add && list.length < rights.max ? `<label class="bph bph-add">${ic('camera')}<small>Camera</small><input type="file" accept="image/*" capture="environment" hidden data-doc data-ppn></label>
      <label class="bph bph-add">${ic('image')}<small>Gallery</small><input type="file" accept="image/*" multiple hidden data-doc data-ppn></label>` : ''}</div></div>`;
  const again = r => payPhotosCard(el, kind, payId, r.photos, r.photo_rights);
  el.querySelectorAll('[data-ppv]').forEach(im => im.onclick = async () => {
    try {
      const r = await api('payment_photo', { kind, id: payId, photo_id: im.dataset.ppv }), v = document.createElement('div'); v.className = 'pview';   // over the receipt, which stays open
      v.innerHTML = `<img src="${r.photo}" alt="Payment photo"><div class="pv-btns"><button class="btn light" data-a="s">${ic('share')}Share</button>${saveBtn()}<button class="btn" data-a="x">Close</button></div>`;
      v.onclick = e => { const a = e.target.closest('[data-a]')?.dataset.a; if (a === 's') return sharePicture(r.photo, 'payment-photo.jpg', ''); if (a === 'x' || e.target === v) v.remove(); };
      saveWire(v, () => [r.photo, 'payment-photo-' + im.dataset.ppv + '.jpg']);
      document.body.appendChild(v);
    } catch (e) { toast(e.message); }
  });
  el.querySelectorAll('[data-ppd]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove this photo?')) return;
    try { again(await post('payment_photo_del', { kind, id: payId, photo_id: b.dataset.ppd })); toast('Photo removed'); } catch (e) { toast(e.message); }
  });
  el.querySelectorAll('[data-ppn]').forEach(inp => inp.onchange = async () => {
    const r = await sendEach(inp, rights.max - list.length, payPhoto, photo => post('payment_photo_add', { kind, id: payId, photo }), 'Photo saved with the payment');
    if (r) again(r);
  });
}

// ---------- app 1.68: photos and PDFs with a reminder (of 'task': the cheque …) and behind a customer's opening balance (of 'opening')
const attPics = `<label class="bph bph-add">${ic('camera')}<small>Camera</small><input type="file" accept="image/*" capture="environment" hidden data-doc data-ata></label>
      <label class="bph bph-add">${ic('image')}<small>Gallery</small><input type="file" accept="image/*" hidden data-doc data-ata></label>
      <label class="bph bph-add">${ic('file')}<small>PDF</small><input type="file" accept="application/pdf,.pdf" hidden data-ata></label>`;
/** Opens a saved one: a photo over what is on the screen, a PDF in the phone's viewer. */
async function attOpen(of, id, fileId) {
  try {
    const r = await api('att_view', { of, id, file_id: fileId });
    if (r.url) return window.open(r.url, '_system');
    const v = document.createElement('div'); v.className = 'pview';
    v.innerHTML = `<img src="${r.photo}" alt="Photo"><div class="pv-btns"><button type="button" class="btn light" data-a="s">${ic('share')}Share</button>${saveBtn()}<button type="button" class="btn" data-a="x">Close</button></div>`;
    v.onclick = e => { const a = e.target.closest('[data-a]')?.dataset.a; if (a === 's') return sharePicture(r.photo, 'photo.jpg', ''); if (a === 'x' || e.target === v) v.remove(); };
    saveWire(v, () => [r.photo, 'photo-' + fileId + '.jpg']);
    document.body.appendChild(v);
  } catch (e) { toast(e.message); }
}
/**
 * Camera / Gallery / PDF on a form. have = how many the saved record has (loaded and shown). New ones are kept here and go to the
 * server one by one after the record is saved (sheetForm's files); removed ones are removed then too.
 */
function attBox(el, of, id, have, title, hint) {
  const info = (S() && S().att) || {}, max = info[of] || 0;
  if (!el || !max) return null;
  let saved = [], del = have ? false : true, wait = !!(id && have), fresh = [], drop = [];
  const draw = () => {
    el.innerHTML = `<div class="field"><span>${esc(title)}</span><div class="bphotos">${saved.map(x => `<span class="bph">${x.pdf ? pdfTile(x.name, `data-atv="${x.id}" role="button"`) : `<img src="${x.thumb}" alt="Photo" data-atv="${x.id}">`}${del ? `<button type="button" data-atd="${x.id}" aria-label="Remove">${ic('close')}</button>` : ''}</span>`).join('')}
      ${fresh.map((x, i) => `<span class="bph">${x.data ? pdfTile(x.name) : `<img src="${x}" alt="Photo">`}<button type="button" data-atr="${i}" aria-label="Remove">${ic('close')}</button></span>`).join('')}
      ${!wait && saved.length + fresh.length < max ? attPics : ''}</div>
      <p class="small muted" style="margin:4px 0 0">${wait ? 'Loading…' : esc(hint)}</p></div>`;
    el.querySelectorAll('[data-atv]').forEach(x => x.onclick = () => attOpen(of, id, x.dataset.atv));
    el.querySelectorAll('[data-atd]').forEach(b => b.onclick = () => { drop.push(+b.dataset.atd); saved = saved.filter(x => x.id !== +b.dataset.atd); draw(); });
    el.querySelectorAll('[data-atr]').forEach(b => b.onclick = () => { fresh.splice(+b.dataset.atr, 1); draw(); });
    el.querySelectorAll('[data-ata]').forEach(inp => inp.onchange = async () => {
      const f = inp.files[0]; inp.value = ''; if (!f) return;
      try { fresh.push(await billFile(f, info)); draw(); } catch (e) { toast(e.message); }
    });
  };
  draw();
  if (wait) api('att_list', { of, id }).then(r => { saved = r.files; del = r.rights.del; }, e => toast(e.message)).then(() => { wait = false; draw(); });
  return {
    changed: () => fresh.length + drop.length > 0,
    async save(newId) {
      let bad = '';
      for (const x of drop) try { await post('att_del', { of, id: newId, file_id: x }); } catch (e) { bad = e.message; }
      for (const x of fresh) try { await post('att_add', { of, id: newId, file: x.data || x, name: x.name || '' }); } catch (e) { bad = e.message; }
      if (bad) await tell('Saved, but a file was not: ' + bad);
    },
  };
}
/** The files of a saved record, to look at (reminder sheet, customer page). */
async function attShow(el, of, id) {
  el.innerHTML = '<p class="small muted">Loading…</p>';
  try {
    const r = await api('att_list', { of, id });
    el.innerHTML = `<div class="bphotos">${r.files.map(x => `<span class="bph">${x.pdf ? pdfTile(x.name, `data-atv="${x.id}" role="button"`) : `<img src="${x.thumb}" alt="Photo" data-atv="${x.id}">`}</span>`).join('')}</div>`;
    el.querySelectorAll('[data-atv]').forEach(x => x.onclick = () => attOpen(of, id, x.dataset.atv));
  } catch (e) { el.innerHTML = `<p class="small due">${esc(e.message)}</p>`; }
}

/** Photos kept with a saved bill (battery warranty card …): view, add, remove. rights null = the server has no bill photos yet. */
function billPhotosCard(el, billId, list, rights) {
  if (!rights || (!list.length && !rights.add)) { el.innerHTML = ''; return; }
  el.innerHTML = `<div class="card"><h2>${ic('image')}${rights.pdf_max ? 'Photos and PDFs' : 'Photos'} with the bill${list.length ? ' (' + list.length + ')' : ''}</h2>
    ${list.length ? `<div class="bphotos">${list.map(p => `<span class="bph">${p.pdf ? pdfTile(p.name, `data-phv="${p.id}" role="button"`) : `<img src="${p.thumb}" alt="Bill photo" data-phv="${p.id}">`}${rights.del ? `<button data-phd="${p.id}" aria-label="Remove">${ic('close')}</button>` : ''}</span>`).join('')}</div>`
      : '<p class="small muted" style="margin:0 0 8px">e.g. the battery\'s warranty card.</p>'}
    ${rights.add && list.length < rights.max ? `<div class="btns"><label class="btn light">${ic('camera')}${rights.pdf_max ? 'Camera' : 'Take photo'}<input type="file" accept="image/*" capture="environment" hidden data-doc data-pha></label>
      <label class="btn light">${ic('image')}${rights.pdf_max ? 'Gallery' : 'From gallery'}<input type="file" accept="image/*" multiple hidden data-doc data-pha></label>
      ${rights.pdf_max ? `<label class="btn light">${ic('file')}PDF<input type="file" accept="application/pdf,.pdf" multiple hidden data-pha></label>` : ''}</div>` : ''}</div>`;
  el.querySelectorAll('[data-phv]').forEach(im => im.onclick = async () => {
    try { const r = await api('bill_photo', { photo_id: im.dataset.phv }); if (r.url) return window.open(r.url, '_system'); sheet(`<h3>Bill photo</h3><img class="pic" src="${r.photo}" alt="Bill photo">`); }
    catch (e) { toast(e.message); }
  });
  el.querySelectorAll('[data-phd]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove this file from the bill?')) return;
    try { const r = await post('bill_photo_del', { id: billId, photo_id: b.dataset.phd }); toast('Removed'); billPhotosCard(el, billId, r.photos, rights); }
    catch (e) { toast(e.message); }
  });
  el.querySelectorAll('[data-pha]').forEach(inp => inp.onchange = async () => {
    const r = await sendEach(inp, rights.max - list.length, f => billFile(f, rights), x => post('bill_photo_add', { id: billId, photo: x.data || x, name: x.name || '' }), 'Saved with the bill');
    if (r) billPhotosCard(el, billId, r.photos, rights);
  });
}

// ------------------------------------------------------------------ app 1.35: Cash & Bank — open / close the day's cash, loans with EMI
// Morning: count the drawer; it must agree with the books (the last closing). Night: count again. A difference is explained
// (expense, supplier paid, deposited, owner, bill not entered, customer paid, loan …) and each explanation is booked.
let cashAlert = null;   // header alert until the day's cash is opened / closed (from notes_poll)
const cashAlertHtml = () => cashAlert && can('books.manage') ? `<a class="icon-btn cashalert" href="#/cash" aria-label="${esc(cashAlert)}" title="${esc(cashAlert)}">${ic('wallet')}<span class="cadot"></span></a>` : '';
function setCashAlert(t) {
  cashAlert = t || null;
  document.querySelectorAll('.cashalert').forEach(x => x.remove());
  const top = $('header.top'); if (!top || !cashAlert || !can('books.manage') || /^#\/cash/.test(location.hash)) return;
  const at = top.querySelector('#hmenu') || top.querySelector('.bellbtn');
  at ? at.insertAdjacentHTML('beforebegin', cashAlertHtml()) : top.insertAdjacentHTML('beforeend', cashAlertHtml());
}
const LOAN_EVERY = [['day', 'Every day'], ['week', 'Every week'], ['month', 'Every month']];
routes.cash = async (dayArg) => {
  const main = frame('home', { back: true, title: 'Cash & Bank', sub: dayArg ? dmy(dayArg) : 'Today' });
  if (!can('books.view')) return showError(main, new Error('Your login may not see Cash & Bank. Ask the admin.'));
  let D;
  const load = async () => {
    try { D = await api('cash_day', { day: dayArg || '' }); } catch (e) { return showError(main, e, load); }
    if (!D.ready) { main.innerHTML = `<div class="card empty">${ic('alert')}<p>Cash &amp; Bank needs the shop's database update (V059). Ask your software provider.</p></div>`; return; }
    draw();
  };
  const isToday = () => D.day === D.today;
  const draw = () => {
    const b = D.book, M = D.can_manage;
    const pend = D.pending.filter(d => d !== D.day);
    const Q = D.summary, st = D.state || {}, A = Q ? Q.accounts : [], cashA = A.find(x => x.id === 0), banksA = A.filter(x => x.id !== 0);
    const step = n => { const t = new Date(D.day + 'T00:00'); t.setDate(t.getDate() + n); return ymd(t); };
    const two = (c, k) => `<span class="dcol">${c ? inr2(c) : '—'}</span><span class="dcol">${k ? inr2(k) : '—'}</span>`;
    const grp = g => `<details class="card dgrp" ${g.rows.length <= 6 ? 'open' : ''}><summary><b>${esc(g.title)}</b><span class="grow"></span>${two(g.cash, g.bank)}</summary>
        ${g.rows.map(r => `<div class="drow"><span class="grow">${esc(r.party || r.label)}<small>${esc(r.party ? r.label : '')}${r.ref ? ' · ' + esc(r.ref.slice(0, 40)) : ''}</small></span>${r.cash !== undefined && r.bank !== undefined ? `<b class="dcol">${r.cash ? inr2(r.cash) : '—'}</b><b class="dcol">${r.bank ? inr2(r.bank) : '—'}</b>` : r.acc === 0 ? `<b class="dcol">${inr2(r.amount)}</b><span class="dcol"></span>` : `<span class="dcol"></span><b class="dcol">${inr2(r.amount)}${banksA.length > 1 ? `<small>${esc(r.acc_name)}</small>` : ''}</b>`}</div>`).join('')}</details>`;
    const G = k => (Q ? Q.groups : []).filter(g => g.dir === k), bt = Q && Q.bills_total;
    const prevTxt = st.prev ? `closing of ${dmy(step(-1))} ${st.prev.auto ? '(closed by itself)' : '✓ confirmed' + (st.prev.by ? ' by ' + esc(st.prev.by) : '')}` : `the books on ${dmy(step(-1))}`;
    main.innerHTML = `${pend.length ? `<a class="card cashwarn" href="#/cash/${pend[0]}">${ic('alert')}<span class="grow"><b>Confirm the closing of ${pend.map(dmy).join(', ')}</b><small>Not confirmed by the end of the next day, it closes by itself at the books' figure</small></span>${ic('back', 'chev')}</a>` : ''}
      <div class="dnav"><a class="btn light sm" href="#/cash/${step(-1)}">‹ ${dmy(step(-1))}</a><b>${isToday() ? 'Today' : dlong(D.day)}</b>${isToday() ? '<span></span>' : `<a class="btn light sm" href="${step(1) >= D.today ? '#/cash' : '#/cash/' + step(1)}">${step(1) >= D.today ? 'Today' : dmy(step(1))} ›</a>`}</div>
      ${Q ? `<div class="card cashhero"><div class="l">Closing balance ${isToday() ? 'now' : 'of the day'}</div><div class="v">${inr2(Q.closing.cash + Q.closing.bank)}</div>
        <div class="cgrid"><div><span>Cash</span><b>${inr2(Q.closing.cash)}</b></div><div><span>Bank</span><b>${inr2(Q.closing.bank)}</b></div><div><span>Opening</span><b>${inr2(Q.opening.cash + Q.opening.bank)}</b></div></div>
        <div class="small" style="opacity:.85;margin-top:8px">Opening = ${prevTxt}</div></div>
      <div class="card"><h2>${ic('bank')}Opening → closing${M && D.openings ? `<button class="btn light sm" id="openedit" style="margin-left:auto">${ic('edit')}Opening balances</button>` : ''}</h2><div class="drow dhead"><span class="grow"></span><span class="dcol">Opening</span><span class="dcol">In − Out</span><span class="dcol">Closing</span></div>
        ${A.map(x => `<div class="drow"><span class="grow"><b>${esc(x.name)}</b></span><span class="dcol">${inr2(x.opening)}</span><span class="dcol ${x.in - x.out < 0 ? 'due' : 'ok'}">${x.in - x.out < 0 ? '− ' : '+ '}${inr2(Math.abs(x.in - x.out))}</span><span class="dcol"><b>${inr2(x.closing)}</b></span></div>`).join('')}
        ${M && D.transfer && isToday() ? `<button type="button" class="btn" id="mvadd" style="margin-top:12px">${ic('swap')}Transfer between accounts</button>` : ''}
        ${M && D.openings ? `<div class="btns" style="margin-top:8px"><button type="button" class="btn light" id="bkadd">${ic('plus')}Add bank account</button>${D.defaults ? `<button type="button" class="btn light" id="mvdef">${ic('bank')}Default accounts</button>` : ''}</div>` : ''}</div>
      ${isToday() && M ? (D.qr_wait || []).map((w, i) => `<div class="card"><h2>${ic('qr')}${esc(w.name)}</h2><div class="kv"><span>Waiting to come into ${esc(w.to_name)}</span><b class="num">${inr2(w.amount)}</b></div><button type="button" class="btn light" data-qrdep="${i}" style="margin-top:8px">${ic('check')}Deposited in ${esc(w.to_name)}</button></div>`).join('') : ''}
      ${isToday() && (D.cheques || []).length ? `<div class="card"><h2>${ic('bill')}Cheques to clear · ${D.cheques.length}</h2>${D.cheques.map((c, i) => `<div class="drow"><span class="grow"><b>${esc(c.party)}</b><small>${c.out ? 'given' : 'received'} ${dmy(c.date)}${c.no ? ' · No. ' + esc(c.no) : ''}</small></span><b class="num ${c.out ? 'due' : 'ok'}">${inr2(c.amount)}</b>${M && S().accounts ? `<button type="button" class="btn light sm" data-cqp="${i}">Passed</button>` : ''}</div>`).join('')}
        <p class="small muted" style="margin:8px 0 0">A cheque counts in the bank from the day it passes.</p></div>` : ''}
      <div class="card"><h2>${ic('bill')}Sales · ${bt.count} bill${bt.count === 1 ? '' : 's'} · ${inr2(bt.total)}</h2>
        <div class="dchips"><span>Cash <b>${inr2(bt.cash)}</b></span><span>Bank / UPI <b>${inr2(bt.bank)}</b></span>${bt.cheque ? `<span>Cheque <b>${inr2(bt.cheque)}</b></span>` : ''}<span class="due">Credit <b>${inr2(bt.credit)}</b></span></div>
        ${Q.bills.length ? `<details ${Q.bills.length <= 8 ? 'open' : ''}><summary class="small muted">The bills</summary>${Q.bills.map(x => `<a class="drow" href="#/billview/${x.id}"><span class="grow">${esc(x.no)} · ${esc(x.party)}<small>${esc(x.at)}${x.how ? ' · ' + esc(x.mode) + ' ' + inr2(x.paid) : ''}${x.credit > 0 ? ' · credit ' + inr2(x.credit) : ''}</small></span><b class="num">${inr2(x.total)}</b></a>`).join('')}</details>` : '<p class="small muted" style="margin:0">No bills.</p>'}</div>
      <div class="dsec"><span>Money in</span><span class="grow"></span><span class="dcol">Cash</span><span class="dcol">Bank</span></div>
      ${G('in').map(grp).join('') || '<p class="small muted">Nothing came in.</p>'}
      <div class="card dsub"><b class="grow">Sub total in</b>${two(Q.in.cash, Q.in.bank)}</div>
      <div class="dsec"><span>Money out</span><span class="grow"></span><span class="dcol">Cash</span><span class="dcol">Bank</span></div>
      ${G('out').filter(g => g.key !== 'expenses').map(grp).join('') || '<p class="small muted">Nothing paid to suppliers or loans.</p>'}
      ${G('out').filter(g => g.key === 'expenses').map(grp).join('')}
      <div class="card dsub"><b class="grow">Sub total out</b>${two(Q.out.cash, Q.out.bank)}</div>
      ${G('move').map(grp).join('')}
      <div class="card dsub dclose"><b class="grow">Closing balance</b>${two(Q.closing.cash, Q.closing.bank)}</div>` : ''}
      ${M ? (D.state && D.state.closed && !D.state.closed.auto
          ? `<div class="card cdone">${ic('check')}<span class="grow"><b>Closing confirmed · cash ${inr2(D.state.closed.amount)}</b><small>${D.state.closed.by ? esc(D.state.closed.by) + ' · ' : ''}${esc(dmy(D.state.closed.at.slice(0, 10)))} ${esc(D.state.closed.at.slice(11, 16))}</small></span></div>`
          : `<div class="card cstep">${D.state && D.state.closed ? `<p class="small muted" style="margin:0 0 6px">${ic('lock', 'sm')} Closed by itself at the books' figure (cash ${inr2(D.state.closed.amount)}). You can still count and confirm it.</p>` : ''}<h2>${ic('lock')}Confirm the closing</h2>
            <p class="small muted">Count the cash in the drawer. The books say <b>${inr2(b.closing)}</b>.${banksA.filter(x => x.id > 0 && !x.qr).length ? ' For each bank, type the balance your bank app shows.' : ''}</p>
            <form id="cform"><label class="field"><span>Cash in hand (counted) ₹</span><input name="c" inputmode="decimal" data-calc placeholder="Cash counted ₹" required></label>
              ${(D.qr_wait || []).map((w, i) => `<div data-qrask="${i}"></div>`).join('')}
              ${banksA.filter(x => x.id > 0 && !x.qr).map(x => `<label class="field"><span>${esc(x.name)} ₹ <small class="muted">books ${inr2(x.closing)}</small></span><input data-bank="${x.id}" inputmode="decimal" data-calc value="${x.closing}"></label>`).join('')}
              <button class="btn" style="width:100%">Confirm the closing</button></form>
            ${D.state && D.state.auto_on ? `<p class="small muted" style="margin:8px 0 0">Not confirmed by the end of ${dmy(D.state.auto_on)}, this day closes by itself at the books' figure, and that is the next day's opening.</p>` : ''}</div>`) : ''}
      <div class="card"><h2>Loans &amp; instalments</h2>${(() => {
          const on = D.loans.filter(l => l.active !== false), off = D.loans.filter(l => l.active === false), left = on.reduce((t, l) => t + (l.left || 0), 0), late = on.reduce((t, l) => t + (l.behind || 0), 0);
          return `${on.length > 1 ? `<div class="kv"><span>Still to pay in all</span><b class="num">${inr2(left)}</b></div>${late > 0 ? `<div class="kv"><span>Overdue</span><b class="num due">${inr2(late)}</b></div>` : ''}` : ''}
          ${on.map(l => `<div class="loan"><div class="kv"><button class="loant" data-loan="${l.id}"><b>${esc(l.lender)}</b><small>${l.kind === 'supplier' ? 'Supplier bills ' : ''}${inr(l.principal)} · ${l.rate ? l.rate + '% interest' : 'no interest'} · ${inr2(l.emi)} ${esc((LOAN_EVERY.find(x => x[0] === l.every) || [, ''])[1].toLowerCase())}</small></button>
            ${M ? `<button class="btn light sm" data-emi="${l.id}">Pay</button>` : ''}</div>
          ${l.total ? `<div class="loanbar"><i style="width:${Math.min(100, l.paid / l.total * 100).toFixed(1)}%"></i></div>` : ''}
          <div class="small muted">${l.emis ? `${l.emis_paid} of ${l.emis} paid · ${inr(l.left)} left` : `${l.emis_paid} paid · ${inr(l.paid)}`}${l.next_due ? ` · next <b class="${l.next_due <= D.today ? 'due' : ''}">${dmy(l.next_due)}</b>` : ''}${l.behind > 0 ? ` · <b class="due">${inr(l.behind)} overdue</b>` : ''}</div></div>`).join('')
            || '<p class="small muted" style="margin:0">No loans. Money taken comes into cash or the bank, and every instalment is reminded on time.</p>'}
          ${off.length ? `<details class="small" style="margin-top:8px"><summary class="muted">Finished · ${off.length}</summary>${off.map(l => `<div class="kv"><button class="loant" data-loan="${l.id}"><b>${esc(l.lender)}</b><small>${inr(l.principal)} · ${dmy(l.taken_on)}</small></button><span class="num">${l.settled ? 'closed' : 'paid'} ${inr(l.paid)}</span></div>`).join('')}</details>` : ''}`; })()}
        ${M ? `<button class="btn light" id="loanadd" style="margin-top:8px">${ic('plus')}${D.loan2 ? 'Add loan / instalments' : 'Take a loan'}</button>` : ''}</div>
`;
    const f = $('#cform');
    if (f) f.querySelectorAll('[data-qrask]').forEach(x => maQrAsk(x, D.qr_wait[+x.dataset.qrask]));
    main.querySelectorAll('[data-qrdep]').forEach(x => x.onclick = () => qrDepositForm(D.qr_wait[+x.dataset.qrdep]));
    if (f) f.onsubmit = e => { e.preventDefault(); const c = parseFloat(f.c.value); if (!(c >= 0)) return toast('Enter the cash counted');
      cBanks = {}; f.querySelectorAll('[data-bank]').forEach(i => { if (i.value.trim() !== '') cBanks[i.dataset.bank] = parseFloat(i.value) || 0; });
      cQr = {}; f.querySelectorAll('[name^="qr["]').forEach(i => { const [, id, k] = i.name.match(/^qr\[(\d+)\]\[(\w+)\]$/); (cQr[id] = cQr[id] || {})[k] = i.value; }); count('close', c); };
    const oe = $('#openedit'); if (oe) oe.onclick = openingsForm;
    const ba = $('#bkadd'); if (ba) ba.onclick = bankForm;
    const mv = $('#mvadd'); if (mv) mv.onclick = transferForm;
    const md = $('#mvdef'); if (md) md.onclick = defaultsForm;
    main.querySelectorAll('[data-cqp]').forEach(x => x.onclick = () => chequePassForm(D.cheques[+x.dataset.cqp]));
    main.querySelectorAll('[data-emi]').forEach(x => x.onclick = () => payEmi(D.loans.find(l => l.id === +x.dataset.emi)));
    main.querySelectorAll('[data-loan]').forEach(x => x.onclick = () => loanSheet(D.loans.find(l => l.id === +x.dataset.loan)));
    if (openLoan) { const l = D.loans.find(x => x.id === openLoan); openLoan = 0; if (l) setTimeout(() => loanSheet(l)); }   // app 1.56: from the loan's reminder
    if (bankLoan) { const b = bankLoan; bankLoan = null; if (M) setTimeout(() => loanForm({ principal: b.m.amount, taken_on: b.on, into_acc: b.acc, lender: b.m.who, note: b.m.ref ? 'Ref ' + b.m.ref : '' }, async r => { await bankLoanDone(b, r.id); load(); })); }   // app 1.67: money in that was a loan
    const la = $('#loanadd'); if (la) la.onclick = () => loanForm();
  };
  let cBanks = {}, cQr = {};   // each bank's balance typed at the closing; the merchant QR deposits {id: {amount, rest}}
  /** app 1.76: the QR company deposited the money of a merchant QR in its bank account. */
  function qrDepositForm(w) {
    const card = sheet(`<h3>Merchant QR deposit</h3><p class="muted small" style="margin:-8px 0 14px">${esc(w.name)} · ${inr2(w.amount)} is waiting</p><form>
      <input type="hidden" name="id" value="${w.id}">
      <label class="field"><span>Came into ${esc(w.to_name)} ₹</span><input name="amount" inputmode="decimal" data-calc required value="${w.amount}" data-nofocus="1"></label>
      <label class="field"><span>On</span><input name="on" type="date" value="${D.today}" max="${D.today}" required data-nofocus="1"></label>
      <div class="field"><span>If less came, the rest</span>${chipGroup('rest', [['wait', 'Still to come'], ['charges', 'QR charges']], 'wait')}</div>
      <button class="btn" type="submit">Save deposit</button></form>`);
    wireChips(card);
    sheetForm(card, 'qr_settle', () => { toast('Deposit saved'); load(); });
  }
  /** app 1.75: money moved between own accounts, or from / to outside. Not a sale or an expense. */
  function transferForm() {
    const A = [['0', 'Cash in hand'], ...D.banks.map(b => [String(b.id), b.name]), ...(D.banks.length ? [] : [['-1', 'Bank / UPI']])], bal = D.balances || {};
    const opts = (sel, out) => A.map(([v, l]) => `<option value="${v}" ${v === sel ? 'selected' : ''}>${esc(l)}${v in bal ? ' (' + inr2(bal[v]) + ')' : ''}</option>`).join('') + `<option value="out">${out}</option>`;
    const card = sheet(`<h3>Transfer between accounts</h3><form>
      <label class="field"><span>From</span><select name="from">${opts(A[0][0], 'Outside (own money, loan, G-Pay merchant account …)')}</select></label>
      <label class="field"><span>To</span><select name="to">${opts(A[1][0], 'Outside (owner took, bank charges …)')}</select></label>
      <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" data-calc required placeholder="₹" data-nofocus="1"></label>
      <label class="field"><span>Date</span><input name="on" type="date" value="${D.today}" max="${D.today}" required data-nofocus="1"></label>
      <label class="field"><span>Note (optional)</span><input name="note" maxlength="255" data-nofocus="1"></label>
      <p class="small muted">It is not a sale or an expense: only the balances change.</p>
      <button class="btn" type="submit">Save transfer</button></form>`);
    sheetForm(card, 'money_transfer', () => { toast('Transfer saved'); load(); });
  }
  /** app 1.75: which account money comes into, goes out of, and cheques are from. */
  function defaultsForm() {
    const o = (sel, more = []) => [...D.banks, ...more].map(b => `<option value="${b.id}" ${b.id === sel ? 'selected' : ''}>${esc(b.name)}</option>`).join('');
    const card = sheet(`<h3>Default accounts</h3><form>
      <label class="field"><span>Money received goes into</span><select name="in">${o(D.defaults.in, D.qr || [])}</select></label>
      <label class="field"><span>Money paid out comes from</span><select name="out">${o(D.defaults.out)}</select></label>
      <label class="field"><span>Cheques we give are from</span><select name="cheque">${o(D.defaults.cheque)}</select></label>
      <p class="small muted">For UPI, card and bank payments. Cash is always cash in hand. You can choose another account on every payment. Older entries stay where they are.</p>
      <button class="btn" type="submit">Save default accounts</button></form>`);
    sheetForm(card, 'money_defaults_save', r => { S().accounts = r.accounts; saveShops(); toast('Default accounts saved'); load(); });
  }
  /** app 1.75: the bank passed a cheque of the list; an account that is short asks where the money came from. */
  function chequePassForm(c) {
    const card = sheet(`<h3>Cheque passed</h3><p class="muted small" style="margin:-8px 0 14px">${esc(c.party)} · ${inr2(c.amount)}${c.no ? ' · No. ' + esc(c.no) : ''}</p><form>
      <input type="hidden" name="source" value="${esc(c.source)}"><input type="hidden" name="id" value="${c.id}"><div data-acc></div>
      <button class="btn" type="submit">Save · passed</button></form>`);
    accWire(card, { dir: c.out ? 'out' : 'in', cheque: true, only: true, amount: c.amount, value: c.acc });
    sheetForm(card, 'cheque_pass', () => { toast('Cheque passed · now in the bank'); load(); });
  }
  /** A new bank account: name, its balance on a day. */
  function bankForm() {
    const card = sheet(`<h3>New bank account</h3><form>
      <label class="field"><span>Account name</span><input name="name" required maxlength="100" placeholder="e.g. SBI current account"></label>
      ${D.qr_ok && D.banks.length ? `<div class="field ma" data-ma-isqr><span>Is this a merchant QR (G-Pay, PhonePe, Paytm business)?</span><div class="ma-seg"><button type="button" data-v="0">No, a bank account</button><button type="button" data-v="1">Yes, merchant QR</button></div><input type="hidden" name="is_qr" value="0">
        <div data-onqr hidden><label class="field"><span>Which account is it linked to?</span><select name="settles_to">${D.banks.map(b => `<option value="${b.id}">${esc(b.name)}</option>`).join('')}</select></label>
        <p class="small muted">Customers' QR payments wait here until they are deposited in that account, usually at the end of the day.</p></div></div>` : ''}
      <label class="field"><span>Opening balance ₹</span><input name="opening" inputmode="decimal" data-calc placeholder="0"></label>
      <label class="field"><span>As on</span><input name="date" type="date" value="${D.today}" max="${D.today}" required data-nofocus="1"></label>
      <p class="small muted" data-notqr>The balance your bank shows at the start of that day. Minus for an overdrawn CC account.</p>
      <button class="btn" type="submit">Add bank account</button></form>`);
    const iq = $('[data-ma-isqr]', card); if (iq) maIsQr(iq);
    sheetForm(card, 'bank_add', () => { toast('Bank account added'); refreshMe(); load(); });
  }
  /** app 1.70.1: the opening balance of cash, current account, CC account … as on one date. */
  function openingsForm() {
    const O = D.openings || [], on = (O[0] && O[0].date) || D.today;
    const card = sheet(`<h3>Opening balances</h3><form>
      <label class="field"><span>As on</span><input name="date" type="date" value="${esc(on)}" max="${D.today}" required></label>
      ${O.map(o => `<label class="field"><span>${esc(o.name)} ₹</span><input data-open="${o.id}" inputmode="decimal" data-calc value="${o.amount}"></label>`).join('')}
      <div class="kv total"><span>Total opening</span><b id="osum">${inr2(O.reduce((t, o) => t + o.amount, 0))}</b></div>
      <p class="small muted">Cash, current and CC account as they were at the start of that day. The books of each account start again from it; a cheque dated before it is already in the opening.</p>
      <button class="btn" type="submit">Save opening balances</button></form>`);
    const f = $('form', card), amounts = () => { const a = {}; f.querySelectorAll('[data-open]').forEach(i => a[i.dataset.open] = parseFloat(i.value) || 0); return a; };
    f.addEventListener('input', () => { $('#osum', card).textContent = inr2(Object.values(amounts()).reduce((t, v) => t + v, 0)); });
    f.onsubmit = async e => {
      e.preventDefault(); const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
      try {
        let r; const body = { date: f.date.value, amounts: amounts() };
        try { r = await post('cash_openings', body); }
        catch (err) {   // days already confirmed would change: asked first
          if (!err.data || !err.data.ask) throw err;
          if (!await ask(err.message, { ok: 'Save them anyway', no: 'Back' })) return busy(btn, false);
          r = await post('cash_openings', { ...body, sure: 1 });
        }
        await closeSheet(); toast('Opening balances saved · ' + inr2(r.total)); load(); }
      catch (err) { busy(btn, false); toast(err.message); }
    };
  }
  /** The count against the books: equal → saved; different → explain the difference (each reason is booked), then saved. */
  async function count(what, counted) {
    try { D = await api('cash_day', { day: D.day }); } catch (e) { return toast(e.message); }
    const expected = D.book.closing, diff = Math.round((counted - expected) * 100) / 100;
    if (Math.abs(diff) <= 1) {
      try {
        let r = await post('cash_count', { day: D.day, what, counted, banks: cBanks, qr: cQr });
        if (r.bank_diffs) {   // a bank differs from the books: book the difference (charges, interest, money not entered) only when the person says so
          const ok = await ask('The bank differs from the books\n' + r.bank_diffs.map(d => `${d.name}: books ${inr2(d.books)}, you typed ${inr2(d.typed)} → ${d.diff > 0 ? '+' : '−'}${inr2(Math.abs(d.diff))}`).join('\n')
            + '\n\nIf a payment or cheque is missing, enter it first. Otherwise the difference is booked as a bank entry.', { ok: 'Book it and confirm' });
          if (!ok) return;
          r = await post('cash_count', { day: D.day, what, counted, banks: cBanks, qr: cQr, fix_banks: 1, bank_note: 'confirmed in the app' });
        } toast(what === 'open' ? 'Day opened' : 'Closing confirmed ✓'); setCashAlert(null); notesPoll(); D.pending = r.pending; return load();
      } catch (e) { return toast(e.message); }
    }
    explain(what, counted, diff);
  }
  function explain(what, counted, diff) {
    const dir = diff < 0 ? 'out' : 'in', amt = Math.abs(diff);
    const kinds = dir === 'out'
      ? [['expense', 'Expense'], ['supplier', 'Paid a supplier'], ['bank', 'Deposited in bank'], ['owner', 'Owner took'], ['other', 'Other']]
      : [['sale', 'Bill not entered'], ['customer', 'Customer paid'], ['loan', 'Loan taken'], ['owner', 'Owner\'s money'], ['bank', 'Withdrawn from bank'], ['other', 'Other']];
    const card = sheet(`<h3>${dir === 'out' ? 'Cash is less' : 'Cash is more'} by ${inr2(amt)}</h3>
      <p class="small muted" style="margin:-6px 0 10px">Counted ${inr2(counted)} · the books say ${inr2(counted - diff)}. ${dir === 'out' ? 'Where did it go?' : 'Where did it come from?'} Add each reason with its amount.</p>
      <form><div class="field"><span>Reason</span>${chipGroup('kind', kinds, kinds[0][0])}</div>
        <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" data-calc value="${amt}" required></label>
        <div id="xf"></div><button class="btn" type="submit">Save reason</button></form>`);
    const form = $('form', card), xf = $('#xf', card);
    let who = null;   // the supplier / customer picked
    const extra = k => {
      who = null;
      xf.innerHTML = k === 'expense' ? `<label class="field"><span>Category</span><input name="category" list="xcats" required placeholder="Rent, tea, transport…"><datalist id="xcats">${D.categories.map(c => `<option value="${esc(c)}">`).join('')}</datalist></label>
          <label class="field"><span>Paid to (optional)</span><input name="paid_to"></label>`
        : k === 'bank' ? `<label class="field"><span>Bank account</span><select name="bank_id">${D.banks.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label>${D.banks.length ? '' : '<p class="small due">Add your bank account on the website first (Cash &amp; Bank → Accounts).</p>'}`
        : k === 'supplier' || k === 'customer' ? `<label class="field"><span>${k === 'supplier' ? 'Supplier' : 'Customer'}</span><input id="wq" type="search" placeholder="Search name" autocomplete="off"></label><div id="wl"></div>`
        : k === 'loan' ? '<p class="small muted">Next: the loan details (lender, interest, EMI). The amount comes into cash.</p>'
        : `<label class="field"><span>${k === 'other' ? 'What was it? (required)' : 'Note (optional)'}</span><input name="note" ${k === 'other' ? 'required' : ''}></label>`;
      const wq = $('#wq', card);
      if (wq) {
        const find = debounce(async () => {
          try {
            const r = await api(k === 'supplier' ? 'suppliers' : 'customers', { q: wq.value.trim() });
            $('#wl', card).innerHTML = r.rows.slice(0, 6).map(x => `<button type="button" class="chip" data-w="${x.id}">${esc(x.name)}</button>`).join(' ') || '<small class="muted">Not found</small>';
            card.querySelectorAll('[data-w]').forEach(b => b.onclick = () => { who = +b.dataset.w; card.querySelectorAll('[data-w]').forEach(y => y.classList.toggle('on', y === b)); });
          } catch (e) { toast(e.message); }
        });
        wq.oninput = find; find();
      }
    };
    wireChips(card, (n, v) => { if (n === 'kind') extra(v); });
    extra(kinds[0][0]);
    form.onsubmit = async e => {
      e.preventDefault();
      const k = form.kind.value, a = parseFloat(form.amount.value);
      if (!(a > 0)) return toast('Enter the amount');
      const btn = $('button[type=submit]', form); busy(btn, true, 'Saving…');
      try {
        if (k === 'loan') { await closeSheet(); return loanForm({ principal: a, taken_on: D.day }, () => count(what, counted)); }
        if (k === 'supplier' || k === 'customer') {
          if (!who) { busy(btn, false); return toast('Choose the ' + k); }
          await post(k === 'supplier' ? 'supplier_payment' : 'payment', { [k + '_id']: who, amount: a, mode: 'Cash', paid_on: D.day, note: 'Entered at the cash count',
            ...(k === 'supplier' ? { direction: 'out' } : {}) });
        } else {
          await post('cash_adjust', { day: D.day, dir, kind: k, amount: a, note: form.note?.value || '', category: form.category?.value || '', paid_to: form.paid_to?.value || '', bank_id: form.bank_id?.value || '' });
        }
        await closeSheet(); toast('Saved');
        count(what, counted);   // what is left to explain (or saved when it agrees now)
      } catch (err) { busy(btn, false); toast(err.message); }
    };
  }
  function loanForm(pre = {}, after) {
    if (D.loan2) return loanForm2(pre, after);
    const card = sheet(`<h3>Take a loan</h3><form>
      <label class="field"><span>From (bank, finance or person)</span><input name="lender" required></label>
      <div class="grid2"><label class="field"><span>Loan amount ₹</span><input name="principal" inputmode="decimal" data-calc required value="${pre.principal || ''}"></label>
        <label class="field"><span>Interest % a year</span><input name="interest_rate" inputmode="decimal" placeholder="0"></label></div>
      <div class="grid2"><label class="field"><span>EMI ₹</span><input name="emi_amount" inputmode="decimal" data-calc></label>
        <label class="field"><span>No. of EMIs</span><input name="emis" inputmode="numeric" placeholder="e.g. 12"></label></div>
      <div class="field"><span>EMI is paid</span>${chipGroup('emi_every', LOAN_EVERY, 'month')}</div>
      <label class="field"><span>First EMI on</span><input name="first_emi" type="date" required></label>
      <div class="field"><span>Money came into</span>${chipGroup('into_acc', [['0', 'Cash'], ...D.banks.map(x => [String(x.id), x.name]), ...(D.banks.length ? [] : [['-1', 'Bank / UPI']])], '0')}</div>
      <input type="hidden" name="taken_on" value="${pre.taken_on || D.today}">
      <label class="field"><span>Note (optional)</span><input name="note"></label>
      <p class="small muted">The amount is booked in, and a reminder comes before every EMI.</p>
      <button class="btn" type="submit">Save loan</button></form>`);
    wireChips(card);
    const f = $('form', card), calcEmi = () => {   // EMI from amount, rate and count (monthly reducing balance) — only when empty
      const P = parseFloat(f.principal.value), r = (parseFloat(f.interest_rate.value) || 0) / 100 / ({ day: 365, week: 52, month: 12 }[f.emi_every.value]), n = parseInt(f.emis.value);
      if (!(P > 0 && n > 0) || f.emi_amount.dataset.typed) return;
      f.emi_amount.value = Math.round(r ? P * r / (1 - Math.pow(1 + r, -n)) : P / n);
    };
    ['principal', 'interest_rate', 'emis'].forEach(n => f[n].addEventListener('input', calcEmi));
    card.addEventListener('click', e => { if (e.target.closest('[data-chips="emi_every"]')) setTimeout(calcEmi); });
    f.emi_amount.addEventListener('input', () => { f.emi_amount.dataset.typed = '1'; });
    sheetForm(card, 'loan_save', () => { toast('Loan saved · EMI reminder set'); after ? after() : load(); });
  }
  function payEmi(l) {
    const card = sheet(`<h3>Pay EMI · ${esc(l.lender)}</h3><form><input type="hidden" name="id" value="${l.id}">
      <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" data-calc value="${l.next_amount || l.emi}" required></label>
      ${l.behind > l.next_amount ? `<button type="button" class="chip" id="payall" style="margin:-6px 0 12px">All overdue · ${inr2(l.behind)}</button>` : ''}
      ${l.kind === 'supplier' ? `<p class="small muted" style="margin:-4px 0 12px">Saved as a payment to ${esc(l.lender)}: what you owe them goes down by this amount.</p>` : ''}
      <div class="field"><span>Paid from</span>${chipGroup('acc', [['0', 'Cash'], ...D.banks.map(x => [String(x.id), x.name]), ...(D.banks.length ? [] : [['-1', 'Bank / UPI']])], String(l.into_acc || 0))}</div>
      <label class="field"><span>Date</span><input name="on" type="date" value="${D.today}" max="${D.today}"></label>
      ${D.loan2 ? '<label class="field"><span>Note (optional)</span><input name="note" placeholder="UPI ref., receipt no. …"></label>' : ''}
      <button class="btn" type="submit">Save payment</button></form>`);
    wireChips(card);
    if ($('#payall', card)) $('#payall', card).onclick = () => { $('[name=amount]', card).value = l.behind; };
    sheetForm(card, 'loan_pay', r => { toast('Payment saved' + (r.supplier_balance !== undefined ? ' · we owe ' + inr2(Math.max(0, r.supplier_balance)) : '')); load(); });
  }
  /** app 1.48 (V066): with or without interest, for so many days / weeks / months, or a supplier's bills paid in instalments. */
  function loanForm2(pre, after) {
    const supOk = !after && can('suppliers.pay');   // a cash difference is always money that came in
    const plus = n => { const t = new Date(); t.setDate(t.getDate() + n); return ymd(t); };
    const card = sheet(`<h3>${supOk ? 'Loan or instalments' : 'Loan taken'}</h3><form>
      <div class="field" ${supOk ? '' : 'hidden'}><span>What is it?</span>${chipGroup('kind', [['money', 'Money taken'], ['supplier', 'Supplier bills in instalments']], 'money')}</div>
      <div id="lmoney"><label class="field"><span>From (bank, finance or person)</span><input name="lender" required data-nofocus="1" value="${esc(pre.lender || '')}"></label>
        <div class="grid2"><label class="field"><span>Phone (optional)</span><input name="phone" type="tel" inputmode="tel"></label>
          <label class="field"><span>Loan / account no. (optional)</span><input name="ref_no"></label></div></div>
      <div id="lsup" hidden><input type="hidden" name="supplier_id"><label class="field"><span>Supplier</span><input id="lsq" type="search" placeholder="Search name" autocomplete="off"></label><div id="lsl" class="chips" style="margin:-4px 0 12px"></div>
        <p class="small muted" style="margin:0 0 12px">No money comes in. Each instalment you pay is saved as a payment to this supplier, so what you owe them goes down with it.</p></div>
      <div class="grid2"><label class="field"><span id="lpal">Amount taken ₹</span><input name="principal" inputmode="decimal" data-calc required value="${pre.principal || ''}" data-nofocus="1"></label>
        <label class="field"><span id="ltol">Taken on</span><input name="taken_on" type="date" value="${pre.taken_on || D.today}" max="${D.today}" required></label></div>
      <div class="field"><span>Interest</span>${chipGroup('intr', [['0', 'No interest'], ['1', 'With interest']], '0')}</div>
      <div class="grid2" id="lint" hidden><label class="field"><span>Interest % a year</span><input name="interest_rate" inputmode="decimal" placeholder="0"></label>
        <label class="field"><span>Total to give back ₹</span><input name="repay_total" inputmode="decimal" data-calc></label></div>
      <div class="field"><span>Give back</span>${chipGroup('emi_every', LOAN_EVERY, 'week')}</div>
      <div class="grid2"><label class="field"><span>For how many months</span><input name="months" inputmode="decimal" placeholder="e.g. 12"></label>
        <label class="field"><span>or no. of instalments</span><input name="emis" inputmode="numeric" placeholder="e.g. 52"></label></div>
      <div class="grid2"><label class="field"><span>Each instalment ₹</span><input name="emi_amount" inputmode="decimal" data-calc></label>
        <label class="field"><span>First instalment on</span><input name="first_emi" type="date" required value="${plus(7)}"></label></div>
      <div class="field" id="linto"><span>Money came into</span>${chipGroup('into_acc', [['0', 'Cash'], ...D.banks.map(x => [String(x.id), x.name]), ...(D.banks.length ? [] : [['-1', 'Bank / UPI']])], String(pre.into_acc || 0))}</div>
      <label class="field"><span>Note (optional)</span><input name="note" value="${esc(pre.note || '')}" placeholder="Security given, agreed by …"></label>
      <div class="card loansum" id="lsum" hidden></div>
      <button class="btn" type="submit">Save</button></form>`);
    const f = $('form', card), num = k => parseFloat(f[k].value) || 0, sup = () => f.kind.value === 'supplier';
    const perMonth = { day: 365 / 12, week: 52 / 12, month: 1 }, perYear = { day: 365, week: 52, month: 12 };
    let by = '', totalTyped = false, firstTyped = false;   // by: what the person typed last — months, emis or emi_amount; the others follow
    const calc = () => {
      const P = num('principal'), every = f.emi_every.value, int = f.intr.value === '1';
      let n = by === 'months' ? Math.round(num('months') * perMonth[every]) : by === 'emis' ? Math.round(num('emis')) : 0, e = by === 'emi_amount' ? num('emi_amount') : 0;
      const r = int ? num('interest_rate') / 100 / perYear[every] : 0;
      let total = P;
      if (int) {
        if (totalTyped && num('repay_total') > 0) total = num('repay_total');
        else if (n > 0) total = Math.round((r ? P * r / (1 - Math.pow(1 + r, -n)) : P / n) * n);   // reducing balance, as banks do
        else if (e > 0 && r > 0 && e > P * r) total = Math.round(e * -Math.log(1 - P * r / e) / Math.log(1 + r));
        if (!totalTyped) f.repay_total.value = total > 0 && (n || e) ? total : '';
      }
      if (n > 0 && total > 0) e = Math.ceil(total / n); else if (e > 0 && total > 0) n = Math.ceil(total / e - 1e-9);
      if (n > 0 && e > 0) n = Math.ceil(total / e - 1e-9);
      if (by && by !== 'emi_amount') f.emi_amount.value = e || '';
      if (by && by !== 'emis') f.emis.value = n || '';
      if (by && by !== 'months') f.months.value = n ? +(n / perMonth[every]).toFixed(1) : '';
      const box = $('#lsum', card), ok = P > 0 && n > 0 && e > 0 && f.first_emi.value;
      box.hidden = !ok; if (!ok) return;
      const d = new Date(f.first_emi.value + 'T00:00'), day = d.getDate();
      if (every === 'month') { d.setDate(1); d.setMonth(d.getMonth() + n - 1); d.setDate(Math.min(day, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate())); } else d.setDate(d.getDate() + (n - 1) * (every === 'day' ? 1 : 7));
      const last = Math.round((total - e * (n - 1)) * 100) / 100;
      box.innerHTML = `<div class="kv"><span>${n} instalments of</span><b class="num">${inr2(e)}</b></div>${Math.abs(last - e) > 0.5 ? `<div class="kv"><span>The last one</span><b class="num">${inr2(last)}</b></div>` : ''}
        ${int ? `<div class="kv"><span>Interest in all</span><b class="num">${inr2(Math.max(0, total - P))}</b></div>` : ''}<div class="kv"><span>Total to give back</span><b class="num">${inr2(total)}</b></div>
        <div class="kv"><span>Finishes on</span><b>${dmy(ymd(d))}</b></div>`;
    };
    for (const k of ['months', 'emis', 'emi_amount']) f[k].addEventListener('input', () => { by = k; calc(); });
    f.repay_total.addEventListener('input', () => { totalTyped = f.repay_total.value.trim() !== ''; calc(); });
    for (const k of ['principal', 'interest_rate']) f[k].addEventListener('input', calc);
    f.first_emi.addEventListener('change', () => { firstTyped = true; calc(); });
    let who = 0;
    const find = debounce(async () => {
      try {
        const r = await api('suppliers', { q: $('#lsq', card).value.trim(), sort: 'due' });
        $('#lsl', card).innerHTML = r.rows.slice(0, 6).map(x => `<button type="button" class="chip ${x.id === who ? 'on' : ''}" data-ls="${x.id}" data-due="${x.balance}">${esc(x.name)}${x.balance > 0.5 ? ' · ' + inr(x.balance) + ' ' + dueDays(x) : ''}</button>`).join('') || '<small class="muted">Not found</small>';
        card.querySelectorAll('[data-ls]').forEach(b => b.onclick = () => {
          who = +b.dataset.ls; f.supplier_id.value = who; card.querySelectorAll('[data-ls]').forEach(y => y.classList.toggle('on', y === b));
          if (!f.principal.value && +b.dataset.due > 0.5) { f.principal.value = b.dataset.due; calc(); }   // all we owe them, unless another amount was typed
        });
      } catch (e) { toast(e.message); }
    });
    $('#lsq', card).oninput = find;
    wireChips(card, k => {
      if (k === 'kind') {
        $('#lmoney', card).hidden = $('#linto', card).hidden = sup(); $('#lsup', card).hidden = !sup(); f.lender.required = !sup();
        $('#lpal', card).textContent = sup() ? 'Bills amount ₹' : 'Amount taken ₹'; $('#ltol', card).textContent = sup() ? 'Agreed on' : 'Taken on';
        if (sup()) find();
      }
      if (k === 'intr') $('#lint', card).hidden = f.intr.value !== '1';
      if (k === 'emi_every' && !firstTyped) { const t = new Date(); if (f.emi_every.value === 'month') t.setMonth(t.getMonth() + 1); else t.setDate(t.getDate() + (f.emi_every.value === 'day' ? 1 : 7)); f.first_emi.value = ymd(t); }
      calc();
    });
    sheetForm(card, 'loan_save', r => { toast('Saved · a reminder comes before every instalment'); after ? after(r) : load(); }, () => {
      const int = f.intr.value === '1';
      return { interest_rate: int ? num('interest_rate') : 0, repay_total: int ? num('repay_total') || Math.max(num('principal'), num('emis') * num('emi_amount')) : num('principal') };
    });
    const submit = f.onsubmit;
    f.onsubmit = ev => {
      if (sup() && !f.supplier_id.value) { ev.preventDefault(); return toast('Choose the supplier'); }
      if (!(num('emis') > 0 || num('emi_amount') > 0)) { ev.preventDefault(); return toast('Enter for how many months, or the amount of one instalment'); }
      return submit(ev);
    };
  }
  /** Everything about one loan: what was taken, what is paid, overdue, the payments. */
  function loanSheet(l) {
    const row = (a, b, c = '') => b === '' || b == null ? '' : `<div class="kv"><span>${a}</span><b class="num ${c}">${b}</b></div>`, sup = l.kind === 'supplier';
    const card = sheet(`<h3>${esc(l.lender)}</h3><p class="small muted" style="margin:-8px 0 10px">${sup ? 'Supplier bills in instalments' : 'Loan taken'}${l.active ? '' : l.settled ? ' · closed' : ' · all paid'}</p>
      ${l.total ? `<div class="loanbar"><i style="width:${Math.min(100, l.paid / l.total * 100).toFixed(1)}%"></i></div>` : ''}
      ${l.behind > 0 ? `<p class="warnline">${ic('alert')}${inr2(l.behind)} overdue · ${l.behind_n} instalment${l.behind_n === 1 ? '' : 's'}</p>` : ''}
      ${row('Paid so far', inr2(l.paid))}${row('Still to pay', l.left == null ? '' : inr2(l.left), l.left > 0 ? 'due' : '')}${row('Instalments paid', l.emis ? `${l.emis_paid} of ${l.emis}` : l.emis_paid)}
      ${l.active && l.next_due ? row('Next', `${dmy(l.next_due)} · ${inr2(l.next_amount)}`, l.next_due <= D.today ? 'due' : '') : ''}
      <div class="mgroup" style="margin-top:12px">Details</div>
      ${row(sup ? 'Bills amount' : 'Amount taken', inr2(l.principal))}${row(sup ? 'Agreed on' : 'Taken on', dmy(l.taken_on))}${sup ? '' : row('Money came into', esc(l.into))}
      ${row('Interest', l.rate || l.interest > 0 ? `${l.rate ? l.rate + '% a year' : ''}${l.rate && l.interest > 0 ? ' · ' : ''}${l.interest > 0 ? inr2(l.interest) : ''}` : 'No interest')}${row('Total to give back', l.total == null ? '' : inr2(l.total))}
      ${row('Each instalment', `${inr2(l.emi)} · ${esc((LOAN_EVERY.find(x => x[0] === l.every) || [, ''])[1].toLowerCase())}`)}${row('First instalment', dmy(l.first_emi))}${row('Finishes on', l.ends ? dmy(l.ends) : '')}
      ${row('Loan / account no.', esc(l.ref_no))}${l.phone ? `<div class="kv"><span>Phone</span><a href="tel:${esc(l.phone)}">${esc(l.phone)}</a></div>` : ''}${l.note ? `<div class="kv"><span>Note</span><span style="text-align:right">${esc(l.note)}</span></div>` : ''}
      ${l.payments.length ? `<div class="mgroup" style="margin-top:12px">Payments</div>${l.payments.map(p => row(`${dmy(p.date)} · ${esc(p.from)}`, inr2(p.amount))).join('')}` : ''}
      ${D.can_manage && l.active ? `<div class="sheet-acts" style="margin-top:14px"><button class="btn" id="lpay">${ic('cash')}Pay instalment</button>
        <button class="btn light" id="lend">${ic(l.payments.length ? 'check' : 'trash')}${l.payments.length ? 'Nothing more to pay · close it' : 'Entered by mistake · delete'}</button></div>` : ''}`);
    if ($('#lpay', card)) $('#lpay', card).onclick = async () => { await closeSheet(); payEmi(l); };
    if ($('#lend', card)) $('#lend', card).onclick = async () => {
      if (!await ask(l.payments.length ? `Close this loan? ${l.left > 0 ? inr2(l.left) + ' is still shown as not paid. ' : ''}Its payments stay in the books and the reminders stop.` : 'Delete this loan? Its money entry and reminder are removed too.')) return;
      try { await post('loan_close', { id: l.id, remove: l.payments.length ? 0 : 1 }); await closeSheet(); toast(l.payments.length ? 'Loan closed' : 'Loan deleted'); load(); } catch (e) { toast(e.message); }
    };
  }
  load();
};

// ------------------------------------------------------------------ app 1.35: My stats (tap your photo on Home) — this month by default
routes.me = async () => {
  const main = frame('home', { back: true, title: S().user.name, sub: 'My work' });
  const t = new Date(), y = ymd, first = d => y(new Date(d.getFullYear(), d.getMonth(), 1));
  const P = [['month', 'This month', first(t), y(t)], ['last', 'Last month', first(new Date(t.getFullYear(), t.getMonth() - 1, 1)), y(new Date(t.getFullYear(), t.getMonth(), 0))],
             ['7d', '7 days', y(new Date(t - 6 * 864e5)), y(t)], ['today', 'Today', y(t), y(t)]];
  let per = 'month';
  const hm = s => s == null ? '—' : s < 3600 ? Math.round(s / 60) + ' min' : Math.floor(s / 3600) + ' h ' + Math.round(s % 3600 / 60) + ' min';
  const load = async () => {
    const [, , from, to] = P.find(p => p[0] === per);
    main.innerHTML = `<div class="mehead">${S().user.photo && /^data:image\//.test(S().user.photo) ? `<img src="${S().user.photo}" alt="">` : `<span class="av">${esc(initials(S().user.name))}</span>`}
        <div><b>${esc(S().user.name)}</b><small>${esc(S().user.role || '')}${S().profile?.id_no ? ' · ' + esc(S().profile.id_no) : ''}</small></div><a class="btn light sm" href="#/settings/profile">Profile</a></div>
      <div class="chips">${chipGroup('per', P.map(p => [p[0], p[1]]), per)}</div><div id="ms"><div class="spin"></div></div>`;
    wireChips(main, (k, v) => { per = v; load(); });
    try {
      const r = await api('my_stats', { from, to });
      $('#ms').innerHTML = `<div class="stats4">
          <div class="card st"><span>Time in Billora</span><b>${hm(r.seconds)}</b><small>${r.days != null ? r.days + ' day' + (r.days === 1 ? '' : 's') : 'after the update'}</small></div>
          <div class="card st"><span>Bills made</span><b>${r.bills.n}</b><small>${inr(r.bills.total)}</small></div>
          <div class="card st"><span>Collected</span><b>${inr(r.collected.total)}</b><small>${r.collected.n} time${r.collected.n === 1 ? '' : 's'}</small></div>
          <div class="card st"><span>Of it</span><b class="sm">${inr(r.collected.on_bills)}</b><small>on bills · ${inr(r.collected.payments)} old dues</small></div></div>
        <div class="card"><h2>Top collection · customers</h2>${r.top.length ? r.top.map((c, i) => `<a class="kv" href="${c.id ? '#/customer/' + c.id : '#/me'}" style="color:inherit;text-decoration:none"><span><b>${i + 1}.</b> ${esc(c.name)}<small>${c.times} time${c.times === 1 ? '' : 's'}</small></span><b class="num">${inr(c.amount)}</b></a>`).join('')
          : '<p class="small muted" style="margin:0">No collections in this period.</p>'}</div>
        <p class="small muted" style="text-align:center">${dmy(r.from)} – ${dmy(r.to)} · your own bills and collections</p>`;
    } catch (e) { showError($('#ms'), e, load); }
  };
  load();
};

// ------------------------------------------------------------------ app 1.45: route collection (field staff) — Today · visit · collect · quotation
// Server: includes/mobile_route.php (rc_*), rules in includes/route_visits.php. A route user sees only their own customers and data.
let rcState = null;          // the last rc_today answer (open visit, questions, stops)
let rcReasonList = null;     // reason lists, loaded once
const rcUuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => { const r = Math.random() * 16 | 0; return (c === 'x' ? r : r & 3 | 8).toString(16); }));
const rcDur = m => m < 60 ? m + ' min' : Math.floor(m / 60) + ' h ' + String(m % 60).padStart(2, '0') + ' min';
const rcTime = s => { const d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? '' : d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }); };
const rcKm = m => m >= 1000 ? (m / 1000).toFixed(1) + ' km' : Math.round(m) + ' m';
function rcDist(a, b, c, d) {   // straight-line metres (haversine), as the server measures
  const R = 6371000, r = x => x * Math.PI / 180, dLat = r(c - a), dLng = r(d - b);
  const h = Math.sin(dLat / 2) ** 2 + Math.cos(r(a)) * Math.cos(r(c)) * Math.sin(dLng / 2) ** 2;
  return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)));
}
/** The phone's position: {lat, lng, acc}. */
function rcPos(timeout = 20000) {
  return new Promise((ok, no) => {
    if (!navigator.geolocation) return no(new Error('This phone cannot tell the location.'));
    navigator.geolocation.getCurrentPosition(p => ok({ lat: p.coords.latitude, lng: p.coords.longitude, acc: p.coords.accuracy }),
      e => no(new Error(e.code === 1 ? 'Allow location for Billora (phone Settings → Apps → Billora → Permissions).' : 'Could not find your location — is GPS on?')),
      { enableHighAccuracy: true, timeout, maximumAge: 0 });
  });
}
/** Due badge: red "Due ₹x · 23 d" (darker when overdue) + amber "₹y awaiting". */
function rcDueHtml(d) {
  if (!d) return '';
  let h = d.due > 0.5 ? `<span class="rt-due ${d.overdue ? 'od' : ''}">Due ${inr(d.due)}</span>${d.days != null ? ` <small class="rt-since"><span>since</span> ${dago(dayPlus(-d.days))}</small>` : ''}` : '<span class="rt-paid">No due</span>';
  if (d.awaiting > 0.5) h += ` <span class="rt-aw">${inr(d.awaiting)} awaiting verify</span>`;
  return h;
}
/** Live timers: every .rt-timer[data-min][data-t0] counts on; amber after the delay limit. */
function rcTimers() {
  const lim = (S() && S().route && S().route.delay_min) || 30;
  document.querySelectorAll('.rt-timer[data-min]').forEach(t => {
    const m = +t.dataset.min + Math.floor((Date.now() - +t.dataset.t0) / 60000);
    t.textContent = '⏱ ' + rcDur(m); t.classList.toggle('late', m > lim);
  });
}
setInterval(rcTimers, 20000);
const rcTimerHtml = m => `<span class="rt-timer" data-min="${+m || 0}" data-t0="${Date.now()}">⏱ ${rcDur(+m || 0)}</span>`;

async function rcReasons() {
  if (!rcReasonList) rcReasonList = (await api('rc_reasons')).reasons;
  return rcReasonList;
}
/** One question as a sheet: the reason (dropdown) first, the note second, one Save. Resolves {id, note, date} or null. */
async function rcReasonSheet(type, who) {
  let list;
  try { list = (await rcReasons()).filter(r => r.type === type); } catch (e) { toast(e.message); return null; }
  const title = type === 'delay' ? 'Why did the visit take long?' : 'Why was nothing collected?';
  return new Promise(done => {
    let answered = false;
    const card = sheet(`<h3>${title}</h3>${who ? `<p class="small muted" style="margin:-8px 0 10px">${esc(who)}</p>` : ''}
      <form><label class="field"><span>Reason</span><select name="r" required data-nofocus="1"><option value="">Choose…</option>
        ${list.map(r => `<option value="${r.id}" data-d="${r.asks_date ? 1 : ''}" data-o="${r.other ? 1 : ''}">${esc(r.label)}</option>`).join('')}</select></label>
      <label class="field" id="rdate" hidden><span>Promised to pay on</span><input type="date" name="d" min="${ymd(new Date())}" data-nofocus="1"></label>
      <label class="field"><span id="rnl">Note (optional)</span><input name="n" maxlength="250" autocomplete="off" data-nofocus="1"></label>
      <button class="btn" type="submit">${ic('check')}Save</button></form>`);
    const f = $('form', card);
    f.r.onchange = () => {
      const o = f.r.selectedOptions[0];
      $('#rdate', card).hidden = !o.dataset.d; f.d.required = !!o.dataset.d;
      $('#rnl', card).textContent = o.dataset.o ? 'Note (needed for Other)' : 'Note (optional)'; f.n.required = !!o.dataset.o;
    };
    f.onsubmit = async e => { e.preventDefault(); answered = true; await closeSheet(); done({ id: +f.r.value, note: f.n.value.trim(), date: f.d.value }); };
    addEventListener('popstate', () => setTimeout(() => { if (!answered) done(null); }), { once: true });
  });
}
// ------------------------------------------------------------------ app 1.47: on duty (location), offline queue (route collection)
/** The on-duty location service (DutyService): every few minutes while the day is started, uploaded by the phone itself. */
const duty = {
  has: () => nativeHas('dutyStart') && !!(S().route && S().route.tracking),
  allowed: () => !nativeHas('locAllowed') || window.BilloraNative.locAllowed(),
  on: () => nativeHas('dutyOn') && window.BilloraNative.dutyOn(),
  start: () => { if (duty.has()) window.BilloraNative.dutyStart(S().base, S().token, +(S().route.gps_min || 2), String(S().route.auto_end || '21:00')); },
  stop: () => { if (nativeHas('dutyStop')) window.BilloraNative.dutyStop(); },
  /** Explains, then asks Android for the location. Resolves true when allowed. */
  ask: () => new Promise(res => {
    if (!duty.has() || duty.allowed()) return res(true);
    const card = sheet(`<h3>${ic('pin')}Share your location while on duty</h3>
      <p>From <b>Start Day</b> to <b>End Day</b> the app sends where you are every few minutes to the office, and shows a notification "On duty" while it does.</p>
      <p class="small muted">It is used for your visits, the day's route and km, and your rank. It stops at End Day.</p>
      <div class="sheet-acts"><button class="btn" id="la">${ic('check')}Allow location</button></div>`);
    let done = false;
    const fin = ok => { if (done) return; done = true; window.locState = null; res(ok); };
    window.locState = ok => { closeSheet(); fin(!!ok); };
    $('#la', card).onclick = () => window.BilloraNative.askLoc();
    const mo = new MutationObserver(() => { if ($('#sheet').hidden) { mo.disconnect(); setTimeout(() => fin(duty.allowed()), 300); } });   // closed without choosing
    mo.observe($('#sheet'), { attributes: true, attributeFilter: ['hidden'] });
  }),
  /** The service runs exactly while the day is started (after a phone restart, or a day ended on the website). */
  sync: t => {
    if (!duty.has()) return;
    const started = t && t.day && !t.day.ended_at;
    if (started && !duty.on() && duty.allowed()) duty.start();
    else if (!started && duty.on()) duty.stop();
  },
};

/** Things done with no signal wait here (per shop and login) and upload in order, with the time they were done. */
const rcqKey = () => 'rcq:' + (S() ? S().base + ':' + (S().user && S().user.id) : '');
const rcq = {
  get: () => { try { return JSON.parse(localStorage.getItem(rcqKey())) || []; } catch (e) { return []; } },
  set: q => { try { localStorage.setItem(rcqKey(), JSON.stringify(q)); } catch (e) { toast('The phone storage is full — connect to the internet to upload'); } rcqBadge(); },
};
const rcNowStr = () => { const d = new Date(), p = n => String(n).padStart(2, '0'); return `${ymd(d)} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`; };
const rcOffline = e => !e.status && /No connection/i.test(e.message || '');
/** post() that keeps the call on the phone when there is no signal → {queued: true}. */
async function rcPost(a, body, what) {
  const b = Object.assign({}, body, { client_at: rcNowStr() });
  try { return await post(a, b); }
  catch (e) {
    if (!rcOffline(e)) throw e;
    const q = rcq.get(); q.push({ a, body: b, what: what || a, at: Date.now() }); rcq.set(q);
    return { queued: true };
  }
}
let rcqBusy = false;
async function rcqSync() {
  if (rcqBusy || !S() || !S().token || !rcq.get().length) return rcqBadge();
  rcqBusy = true; let sent = 0;
  try {
    for (let guard = 0; guard < 200; guard++) {
      const q = rcq.get(); if (!q.length) break;
      const it = q[0];
      try { await post(it.a, it.body); sent++; }
      catch (e) {
        if (rcOffline(e)) break;   // still no signal: try later
        toast('Not uploaded: ' + it.what + ' — ' + e.message);   // the shop refused it: it leaves the queue
      }
      const now = rcq.get(); now.shift(); rcq.set(now);
    }
  } finally { rcqBusy = false; rcqBadge(); }
  if (sent) toast(sent + ' saved item' + (sent === 1 ? '' : 's') + ' uploaded');
}
/** "3 waiting to upload" — offline items + GPS points the phone has not sent yet. Tap: try now. */
function rcqBadge() {
  if (!S() || !isRoute()) return;
  const n = rcq.get().length, g = nativeHas('dutyQueued') ? +window.BilloraNative.dutyQueued() || 0 : 0;
  let el = document.getElementById('rcqb');
  if (!n && g < 3) { if (el) el.remove(); return; }
  if (!el) { el = document.createElement('button'); el.id = 'rcqb'; el.className = 'rt-qb'; el.onclick = () => { rcqSync(); toast('Trying to upload…'); }; document.body.appendChild(el); }
  el.textContent = (n ? n + ' waiting to upload' : '') + (n && g >= 3 ? ' · ' : '') + (g >= 3 ? g + ' locations' : '');
}
window.addEventListener('online', () => rcqSync());
setInterval(() => { if (S() && isRoute()) rcqSync(); }, 60000);

/**
 * Check out of a visit, or answer the questions of a visit that was closed automatically. Asks each needed reason in turn.
 * Resolves true when done.
 */
async function rcCheckout(visitId, who, btn) {
  const body = { visit_id: visitId };
  if (btn) busy(btn, true, 'Checking out…');
  try { const p = await rcPos(8000); body.lat = p.lat; body.lng = p.lng; } catch (e) { /* the check-out works without GPS */ }
  if (btn) busy(btn, false);
  for (let i = 0; i < 4; i++) {
    try { await post('rc_checkout', body); return true; }
    catch (e) {
      if (!(e.data && e.data.ask === 'reason')) { toast(rcOffline(e) ? 'No signal — check-out needs the internet. When you leave the shop you are checked out by yourself.' : e.message); return false; }
      const t = e.data.data.type, a = await rcReasonSheet(t, who);
      if (!a) return false;
      body[t + '_reason'] = a.id; body[t + '_note'] = a.note;
      if (t === 'nocollect') body.promise_date = a.date;
    }
  }
  return false;
}
/** Questions left by automatic check-outs: answered one visit after another. */
async function rcAnswer(ask) {
  for (const q of ask || []) {
    if (!await rcCheckout(q.visit_id, q.customer + ' · ' + rcTime(q.in_at) + '–' + rcTime(q.out_at) + (q.mode !== 'manual' ? ' · checked out automatically' : ''))) return false;
  }
  return true;
}
/** A yes / no sheet. */
function rcConfirm(title, text, yes, no = 'Cancel') {
  return new Promise(done => {
    let answered = false;
    const card = sheet(`<h3>${title}</h3><p class="small" style="margin:-4px 0 14px">${text}</p>
      <button class="btn" id="cy">${yes}</button><button class="btn light" id="cn" style="margin-top:8px">${no}</button>`);
    $('#cy', card).onclick = async () => { answered = true; await closeSheet(); done(true); };
    $('#cn', card).onclick = async () => { answered = true; await closeSheet(); done(false); };
    addEventListener('popstate', () => setTimeout(() => { if (!answered) done(false); }), { once: true });
  });
}

/** Front camera, live (no gallery): a selfie with the customer, stamped with the time, GPS and the user's name. */
function rcSelfie(stamp) {
  return new Promise(async done => {
    const ov = document.createElement('div'); ov.className = 'rt-cam';
    ov.innerHTML = `<video playsinline autoplay muted></video><p class="rt-cam-hint">Selfie with the customer · front camera</p>
      <div class="rt-cam-bar"><button class="btn light" data-x>Cancel</button><button class="rt-shutter" data-s aria-label="Take the selfie"></button><span></span></div>`;
    document.body.appendChild(ov);
    let stream = null;
    const end = v => { if (stream) stream.getTracks().forEach(t => t.stop()); ov.remove(); done(v); };
    $('[data-x]', ov).onclick = () => end(null);
    try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 1280 } }, audio: false }); }
    catch (e) { toast(e.name === 'NotAllowedError' ? 'Allow the camera for Billora (phone Settings → Apps → Billora → Permissions)' : 'The camera could not start'); return end(null); }
    const v = $('video', ov); v.srcObject = stream;
    $('[data-s]', ov).onclick = () => {
      if (!v.videoWidth) return;
      const k = Math.min(1, 1080 / Math.max(v.videoWidth, v.videoHeight)), w = Math.round(v.videoWidth * k), h = Math.round(v.videoHeight * k);
      const cv = document.createElement('canvas'); cv.width = w; cv.height = h;
      const g = cv.getContext('2d');
      g.translate(w, 0); g.scale(-1, 1); g.drawImage(v, 0, 0, w, h); g.setTransform(1, 0, 0, 1, 0, 0);   // as seen in the preview
      const fs = Math.max(14, Math.round(w / 32)), lh = fs * 1.35, pad = Math.round(fs * 0.6), bh = stamp.length * lh + pad * 2;
      g.fillStyle = 'rgba(0,0,0,.55)'; g.fillRect(0, h - bh, w, bh);
      g.fillStyle = '#fff'; g.font = `600 ${fs}px sans-serif`; g.textBaseline = 'top';
      stamp.forEach((t, i) => g.fillText(t, pad, h - bh + pad + i * lh));
      end(cv.toDataURL('image/jpeg', 0.82));
    };
  });
}

/**
 * Check in at a customer: another open visit → check out first; questions left → answer; no saved location → save it;
 * GPS distance (the server checks again); live selfie; then the visit screen.
 */
async function rcCheckin(stop, btn) {
  try { rcState = await api('rc_today'); } catch (e) { return toast(e.message); }
  if (!rcState.day || rcState.day.ended_at) return toast('Start your day first (Today → Start Day)');
  const open = rcState.open;
  if (open && open.customer_id === stop.customer_id) return go('#/rcVisit/' + open.id);
  if (open) {
    if (!await rcConfirm('Check out first?', `You are still checked in at <b>${esc(open.customer)}</b>. Check out there before checking in here.`, 'Check out of ' + esc(open.customer))) return;
    if (!await rcCheckout(open.id, open.customer)) return;
  }
  if (rcState.ask && rcState.ask.length && !await rcAnswer(rcState.ask)) return;
  busy(btn, true, 'Finding you…');
  let pos;
  try { pos = await rcPos(); } catch (e) { busy(btn, false); return toast(e.message); }
  busy(btn, false);
  if (stop.lat == null) {
    if (!await rcConfirm('Save the shop\'s location?', `<b>${esc(stop.name)}</b> has no location yet. Stand at the shop and save where you are now (accuracy about ${Math.round(pos.acc)} m). After that only the admin can change it.`, `${ic('pin')}Save location here`)) return;
    try { await post('rc_save_location', { customer_id: stop.customer_id, lat: pos.lat, lng: pos.lng }); stop.lat = pos.lat; stop.lng = pos.lng; toast('Location saved'); }
    catch (e) { return toast(e.message); }
  }
  const dist = rcDist(pos.lat, pos.lng, stop.lat, stop.lng), radius = stop.radius_m || (S().route && S().route.radius_m) || 100;
  if (dist > radius) {
    return sheet(`<h3>Too far from the shop</h3><p class="small">You are about <b>${rcKm(dist)}</b> from <b>${esc(stop.name)}</b>. Check in within ${radius} m of it.</p>
      <a class="btn light" href="https://www.google.com/maps/dir/?api=1&destination=${stop.lat},${stop.lng}" target="_blank">${ic('pin')}Directions</a>`);
  }
  const now = new Date();
  const selfie = await rcSelfie([dmy(ymd(now)) + ' ' + now.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }) + ' · ' + S().user.name,
    'GPS ' + pos.lat.toFixed(5) + ', ' + pos.lng.toFixed(5) + ' ±' + Math.round(pos.acc) + ' m', stop.name]);
  if (!selfie) return;
  const body = { customer_id: stop.customer_id, lat: pos.lat, lng: pos.lng, accuracy: pos.acc, selfie, client_uuid: rcUuid() };
  for (let i = 0; i < 3; i++) {
    try { const r = await post('rc_checkin', body); toast('Checked in at ' + stop.name); return go('#/rcVisit/' + r.visit.id); }
    catch (e) {
      const ask = e.data && e.data.ask;
      if (ask === 'reasons') { if (!await rcAnswer(e.data.data.ask)) return; continue; }
      return toast(e.message);
    }
  }
}

/** Optimized route: nearest-next from where you stand (straight lines, free); Confirm saves the order. */
async function rcOptimize(btn) {
  const stops = (rcState && rcState.stops || []).filter(s => s.status === 'planned');
  const withGeo = stops.filter(s => s.lat != null);
  if (withGeo.length < 2) return toast('Not enough stops with a saved location to order');
  busy(btn, true, 'Finding you…');
  let pos;
  try { pos = await rcPos(); } catch (e) { busy(btn, false); return toast(e.message); }
  busy(btn, false);
  const left = withGeo.slice(), order = [];
  let at = [pos.lat, pos.lng], total = 0;
  while (left.length) {
    let bi = 0, bd = Infinity;
    left.forEach((s, i) => { const d = rcDist(at[0], at[1], s.lat, s.lng); if (d < bd) { bd = d; bi = i; } });
    const s = left.splice(bi, 1)[0]; total += bd; order.push({ s, d: bd }); at = [s.lat, s.lng];
  }
  const noGeo = stops.filter(s => s.lat == null);
  const card = sheet(`<h3>Optimized route</h3><p class="small muted" style="margin:-8px 0 10px">Nearest next from where you are · ≈ ${rcKm(total)} in all (straight lines)</p>
    <div class="list">${order.map((o, i) => `<div class="row"><span class="av">${i + 1}</span><span class="grow"><div class="t">${esc(o.s.name)}</div><div class="d">≈ ${rcKm(o.d)}</div></span></div>`).join('')}
    ${noGeo.map(s => `<div class="row"><span class="av">·</span><span class="grow"><div class="t">${esc(s.name)}</div><div class="d">No location · stays at the end</div></span></div>`).join('')}</div>
    <div class="sheet-acts"><button class="btn" id="oc">${ic('check')}Confirm this order</button>
    <a class="btn light" href="https://www.google.com/maps/dir/?api=1&destination=${order[0].s.lat},${order[0].s.lng}" target="_blank">${ic('pin')}Navigate to the first</a></div>`);
  $('#oc', card).onclick = async e => {
    busy(e.currentTarget, true, 'Saving…');
    const done = (rcState.stops || []).filter(s => s.status !== 'planned').map(s => s.customer_id);
    try { await post('rc_reorder', { order: [...done, ...order.map(o => o.s.customer_id), ...noGeo.map(s => s.customer_id)] }); await closeSheet(); toast('Order saved'); routes.rcToday(); }
    catch (err) { busy(e.currentTarget, false); toast(err.message); }
  };
}

routes.rcToday = async () => {
  const main = frame('home', { title: "Today's plan", sub: dmy(ymd(new Date())) + ' · ' + S().user.name });
  let t;
  let cached = null;
  try { t = rcState = await api('rc_today'); try { localStorage.setItem('rct:' + rcqKey(), JSON.stringify({ at: Date.now(), date: ymd(new Date()), t })); } catch (e) { /* full */ } }
  catch (e) {   // app 1.47: no signal → the plan saved the last time (today's only)
    try { cached = JSON.parse(localStorage.getItem('rct:' + rcqKey())); } catch (x) { cached = null; }
    if (!rcOffline(e) || !cached || cached.date !== ymd(new Date())) return showError(main, e, routes.rcToday);
    t = rcState = cached.t;
  }
  duty.sync(t); rcqSync();
  const started = t.day && !t.day.ended_at, ended = t.day && t.day.ended_at;
  const route = (t.day && t.day.route) || (t.plan && !t.plan.absent ? t.plan.route : '');
  let h = `<div class="card rt-plan"><div class="rt-ph"><span class="grow"><b>${esc(route || (t.plan && t.plan.absent ? 'Leave today' : 'No route today'))}</b>
      <small>${t.summary.stops} stop${t.summary.stops === 1 ? '' : 's'} · ${t.summary.visited} visited · ${inr(t.summary.collected)}</small></span>
      ${started ? `<button class="btn light sm" id="dend">End Day</button>` : ended ? `<button class="btn light sm" id="dstart">Start again</button>`
        : (t.stops.length || t.any_customer) && !(t.plan && t.plan.absent) ? `<button class="btn sm" id="dstart">${ic('check')}Start Day</button>` : ''}</div>
    ${started ? `<small class="muted">Started ${rcTime(t.day.started_at)}</small>` : ended ? `<small class="muted">Ended ${rcTime(t.day.ended_at)}${t.day.auto_ended ? ' (automatically)' : ''}</small>` : ''}
    ${started && t.stops.filter(s => s.status === 'planned' && s.lat != null).length > 1 ? `<button class="btn light" id="opt" style="margin-top:10px">${ic('pin')}Optimized route</button>` : ''}</div>`;
  if (cached) h = `<div class="card rt-off">${ic('alert')}<span>No signal — the plan as it was at ${new Date(cached.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}. Collections and quotations are kept on the phone and upload by themselves.</span></div>` + h;
  if (t.plan && t.plan.absent) h += `<div class="card empty">${ic('cal')}<p>You are on leave today.${t.plan.note ? ' ' + esc(t.plan.note) : ''}</p></div>`;
  else if (!t.stops.length) h += `<div class="card empty">${ic('cal')}<p>${t.any_customer ? 'No route today. You may visit any of your customers: open one in Customers and check in.' : 'No route today. Ask the admin to set your weekly schedule.'}</p></div>`;
  if (t.ask && t.ask.length) h += `<button class="card rt-ask" id="ask">${ic('alert')}<span class="grow"><b>${t.ask.length} visit${t.ask.length === 1 ? '' : 's'} need${t.ask.length === 1 ? 's' : ''} a reason</b><small>Checked out automatically — answer before the next check-in</small></span>${ic('back', 'chev')}</button>`;
  if (t.open) h += `<a class="card rt-open" href="#/rcVisit/${t.open.id}"><span class="grow"><small>Checked in at</small><b>${esc(t.open.customer)}</b></span>${rcTimerHtml(t.open.minutes)}</a>`;
  if (!started && !ended && t.stops.length) h += `<p class="small muted" style="text-align:center;margin:8px 0">Tap <b>Start Day</b> to begin — check-in opens after that.</p>`;
  const card = s => {
    const st = { planned: ['Planned', ''], checked_in: ['Checked in', 'in'], visited: ['Visited', 'ok'], missed: ['Missed', 'miss'] }[s.status] || ['', ''];
    if (s.status === 'visited') return `<a class="card rt-stop done" href="#/customer/${s.customer_id}"><span class="rt-seq">${s.seq}</span><span class="grow"><b>${esc(s.name)}</b>
      <small>✓ Visited ${s.visit ? rcTime(s.visit.in_at) + (s.visit.minutes != null ? ' · ' + rcDur(s.visit.minutes) : '') : ''}</small></span></a>`;
    return `<div class="card rt-stop ${st[1]}"><div class="rt-sh"><span class="rt-seq">${s.seq}</span><span class="grow"><b>${esc(s.name)}</b>
        <small>${esc([s.type === 'dealer' ? W('dealer') : '', s.address].filter(Boolean).join(' · '))}${s.planned ? '' : ' · not planned'}</small></span><span class="rt-st ${st[1]}">${st[0]}</span></div>
      <div class="rt-dues">${rcDueHtml(s.due)}${s.lat == null ? ' <span class="rt-noloc">No location</span>' : ''}</div>
      <div class="rt-acts">${s.lat != null ? `<a class="icon-btn" href="https://www.google.com/maps/dir/?api=1&destination=${s.lat},${s.lng}" target="_blank" aria-label="Map">${ic('pin')}</a>` : ''}
        ${s.phone ? `<a class="icon-btn" href="tel:${esc(s.phone)}" aria-label="Call">${ic('phone')}</a>` : ''}
        <a class="icon-btn" href="#/customer/${s.customer_id}" aria-label="Statement">${ic('file')}</a><span class="grow"></span>
        ${s.status === 'checked_in' && t.open ? `<a class="btn sm" href="#/rcVisit/${t.open.id}">Open visit</a>`
          : `<button class="btn sm" data-in="${s.customer_id}" ${started ? '' : 'disabled'}>Check In →</button>`}</div></div>`;
  };
  const pinned = t.stops.filter(s => s.status === 'checked_in'), rest = t.stops.filter(s => s.status !== 'checked_in');
  h += `<div class="rt-stops">${[...pinned, ...rest.filter(s => s.status !== 'visited'), ...rest.filter(s => s.status === 'visited')].map(card).join('')}</div>`;
  main.innerHTML = h;
  rcTimers();
  if ($('#dstart')) $('#dstart').onclick = async e => {
    const b = e.currentTarget;
    if (!await duty.ask()) return toast('Allow the location to start your day — the office needs it while you are on duty');
    busy(b, true, 'Starting…');
    let p = {};
    try { const x = await rcPos(10000); p = { lat: x.lat, lng: x.lng }; } catch (err) { /* starts without GPS */ }
    try { await post('rc_day_start', p); duty.start(); toast('Day started'); routes.rcToday(); } catch (err) { busy(b, false); toast(err.message); }
  };
  if ($('#dend')) $('#dend').onclick = async e => {
    const left = t.stops.filter(s => s.status === 'planned').length;
    if (!await rcConfirm('End the day?', (t.open ? `You are checked in at <b>${esc(t.open.customer)}</b> — you will be checked out. ` : '') + (left ? `${left} stop${left === 1 ? '' : 's'} not visited will be marked missed.` : 'All stops are done.'), 'End Day')) return;
    let p = {};
    try { const x = await rcPos(8000); p = { lat: x.lat, lng: x.lng }; } catch (err) { /* ends without GPS */ }
    try { await post('rc_day_end', p); duty.stop(); toast('Day ended'); routes.rcToday(); } catch (err) { toast(err.message); }
  };
  if ($('#opt')) $('#opt').onclick = e => rcOptimize(e.currentTarget);
  if ($('#ask')) $('#ask').onclick = async () => { if (await rcAnswer(t.ask)) { toast('Thank you — saved'); routes.rcToday(); } };
  main.querySelectorAll('[data-in]').forEach(b => b.onclick = () => rcCheckin(t.stops.find(s => s.customer_id === +b.dataset.in), b));
};

routes.rcVisit = async (id) => {
  const main = frame('home', { back: true, title: 'Visit' });
  let v;
  try { v = (await api('rc_visit', { id })).visit; } catch (e) { return showError(main, e, () => routes.rcVisit(id)); }
  $('.top h1').innerHTML = esc(v.customer) + `<span class="sub">In ${rcTime(v.in_at)}${v.distance_m != null ? ' · ' + v.distance_m + ' m from the shop' : ''}</span>`;
  const sum = m => v.collections.filter(c => c.mode === m).reduce((a, c) => a + c.amount, 0);
  const did = [...Object.keys({ cash: 1, upi: 1, bank: 1, cheque: 1 }).filter(m => sum(m) > 0).map(m => inr(sum(m)) + ' ' + ({ cash: 'cash', upi: 'UPI', bank: 'bank', cheque: 'cheque' }[m])),
    v.quotes ? v.quotes + ' quotation' + (v.quotes === 1 ? '' : 's') : ''].filter(Boolean);
  const closed = !!v.out_at;
  main.innerHTML = `<div class="card rt-vh"><div class="rt-sh"><span class="grow"><b>${esc(v.customer)}</b><small>${rcDueHtml(v.due)}</small></span>${closed ? `<span class="rt-st ok">Checked out</span>` : rcTimerHtml(v.minutes)}</div></div>
    ${closed ? '' : `<div class="rt-tiles"><button class="rt-tile" id="tcol">${ic('cash')}<b>Collect ₹</b></button><button class="rt-tile" id="tq">${ic('bill')}<b>Quotation</b></button>
      <button class="rt-tile" id="tst">${ic('file')}<b>Statement</b></button></div>`}
    <p class="small muted rt-did">${did.length ? 'Today at this shop: ' + did.join(' · ') : 'Nothing collected or ordered here yet.'}</p>
    <div id="vq"></div><div id="vc"></div>
    <a class="btn light" href="#/customer/${v.customer_id}" style="margin-top:8px">${ic('bill')}Past bills &amp; ledger</a>
    ${closed ? '' : `<div class="rt-bottom"><button class="btn" id="vout">${ic('logout')}Check out</button></div>`}`;
  rcTimers();
  if (v.collections.length) $('#vc').innerHTML = `<h4 class="rt-h">Collected in this visit</h4><div class="list">${v.collections.map(c => `<button class="row" data-c="${c.id}"><span class="grow"><div class="t">${inr2(c.amount)} · ${esc({ cash: 'Cash', upi: 'UPI', bank: 'Bank', cheque: 'Cheque' }[c.mode])}</div></span>${rcStatusHtml(c.status)}</button>`).join('')}</div>`;
  main.querySelectorAll('[data-c]').forEach(b => b.onclick = () => rcCollectionSheet(+b.dataset.c, () => routes.rcVisit(id)));
  if (v.quotes) api('rc_quotes', { customer_id: v.customer_id }).then(r => {
    const el = $('#vq'); if (!el) return;
    const mine = r.rows.filter(q => q.visit_id === v.id);
    el.innerHTML = mine.length ? `<h4 class="rt-h">Quotations</h4><div class="list">${mine.map(q => `<a class="row" href="#/rcQuote/e/${q.id}"><span class="grow"><div class="t">${esc(q.no)} · ${inr2(q.total)}</div>
      <div class="d">${q.lines.length} item${q.lines.length === 1 ? '' : 's'}${q.files.length ? ' · ' + q.files.length + ' voice / photo' : ''}</div></span><span class="rt-st ${q.status === 'taken' ? '' : 'ok'}">${esc(q.status_label)}</span></a>`).join('')}</div>` : '';
  }).catch(() => {});
  if (closed) return;
  $('#tcol').onclick = () => rcCollect({ customer_id: v.customer_id, name: v.customer, visit_id: v.id }, null, () => routes.rcVisit(id));
  $('#tq').onclick = () => go('#/rcQuote/' + v.id);
  $('#tst').onclick = () => statementSheet({ id: v.customer_id, name: v.customer });
  $('#vout').onclick = async e => { if (await rcCheckout(v.id, v.customer, e.currentTarget)) { toast('Checked out of ' + v.customer); go('#/home'); } };
};

const RC_MODES = [['cash', 'Cash'], ['upi', 'UPI'], ['bank', 'Bank'], ['cheque', 'Cheque']];
const rcStatusHtml = s => `<span class="rt-cs ${s}">${esc({ awaiting: 'Awaiting', needs_correction: 'Needs correction', verified: 'Verified', rejected: 'Rejected', cancelled: 'Cancelled' }[s] || s)}</span>`;
/**
 * Collect money: mode, amount, the mode's details and a proof photo (camera; gallery only for UPI / bank screenshots).
 * where = {customer_id, name, visit_id}; old = a collection to change (until verified). Saved as awaiting verification.
 */
function rcCollect(where, old, after) {
  let mode = old ? old.mode : 'cash', proof = '';
  const uuid = rcUuid();   // one per form: a retry after a network error never makes two
  const card = sheet(`<h3>${old ? 'Change collection' : 'Collect from ' + esc(where.name)}</h3>
    <form>${chipGroup('mode', RC_MODES, mode)}
      <label class="field"><span>Amount ₹</span><input name="amount" inputmode="decimal" required value="${old ? old.amount : ''}" autocomplete="off"></label>
      <div id="mf"></div>
      <label class="field"><span>Note (optional)</span><input name="note" maxlength="250" value="${esc(old && old.note || '')}" data-nofocus="1"></label>
      <div class="field"><span id="pl">Proof</span><div class="rt-proof"><img id="pimg" hidden alt="Proof"><span class="rt-pbtns">
        <label class="btn light sm">${ic('camera')}Camera<input type="file" accept="image/*" capture="environment" hidden data-doc data-p></label>
        <label class="btn light sm" id="pgal">${ic('image')}Screenshot<input type="file" accept="image/*" hidden data-doc data-p></label></span></div></div>
      <button class="btn" type="submit">${ic('check')}${old ? 'Save changes' : 'Save · awaiting verification'}</button></form>`);
  const f = $('form', card);
  const fields = () => {
    $('#mf', card).innerHTML = mode === 'upi' || mode === 'bank' ? `<label class="field"><span>${mode === 'upi' ? 'UPI' : 'Bank'} reference no.</span><input name="ref_no" required maxlength="60" value="${esc(old && old.ref_no || '')}" autocomplete="off" data-nofocus="1"></label>`
      : mode === 'cheque' ? `<label class="field"><span>Cheque no.</span><input name="cheque_no" required maxlength="30" value="${esc(old && old.cheque_no || '')}" inputmode="numeric" data-nofocus="1"></label>
        <div class="grid2"><label class="field"><span>Cheque date</span><input type="date" name="cheque_date" required value="${esc(old && old.cheque_date || '')}" data-nofocus="1"></label>
        <label class="field"><span>Bank</span><input name="cheque_bank" required maxlength="80" value="${esc(old && old.cheque_bank || '')}" data-nofocus="1"></label></div>` : '';
    $('#pl', card).textContent = { cash: 'Photo of the cash', upi: 'UPI screenshot', bank: 'Bank transfer screenshot', cheque: 'Photo of the cheque' }[mode] + (old ? ' (only to replace it)' : ' (needed)');
    $('#pgal', card).hidden = !(mode === 'upi' || mode === 'bank');   // cash and cheques: the camera only
  };
  fields();
  wireChips(card, (k, v) => { if (k === 'mode') { mode = v; fields(); } });
  card.querySelectorAll('[data-p]').forEach(inp => inp.onchange = async () => {
    const fl = inp.files[0]; inp.value = ''; if (!fl) return;
    try { proof = await shrinkPhoto(fl, 1600, 0.82); $('#pimg', card).src = proof; $('#pimg', card).hidden = false; } catch (e) { toast('This photo could not be read'); }
  });
  f.onsubmit = async e => {
    e.preventDefault();
    if (!old && !proof) return toast($('#pl', card).textContent.replace(' (needed)', '') + ' is needed');
    const b = $('button[type=submit]', f); busy(b, true, 'Saving…');
    const body = Object.fromEntries(new FormData(f).entries());
    Object.assign(body, old ? { id: old.id } : { client_uuid: uuid, customer_id: where.customer_id, visit_id: where.visit_id || '' }, proof ? { proof } : {});
    try {
      const r = old ? await post('rc_collect_edit', body) : await rcPost('rc_collect', body, 'Collection ' + inr2(+body.amount || 0));
      await closeSheet();
      if (r.queued) { toast('No signal — the collection is kept on the phone and uploads by itself'); after && after(); return; }
      if (old) { toast('Saved'); after && after(); return; }
      rcCollectDone(r.collection, where, after);
    } catch (err) { busy(b, false); $('.err', f)?.remove(); f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`); }
  };
}
/** After saving: share the acknowledgement, a photo of a written one, another payment (cash + UPI in one visit is normal). */
function rcCollectDone(c, where, after) {
  const card = sheet(`<div class="cdone">${ic('check', 'big')}<h3>${inr2(c.amount)} ${esc(c.mode_label)} saved</h3><p class="small muted">Awaiting verification by the office — not in the account yet.</p></div>
    <div class="sheet-acts"><button class="btn wa" id="ash">${ic('share')}Share acknowledgement</button>${saveBtn()}
    <label class="btn light">${ic('camera')}Photo of written ack<input type="file" accept="image/*" capture="environment" hidden data-doc id="ack"></label>
    <button class="btn light" id="more">${ic('plus')}Add another payment</button><button class="btn light" id="dn">Done</button></div>`);
  $('#ash', card).onclick = e => rcShareAck(c.id, e.currentTarget);
  $('[data-save]', card).onclick = e => rcShareAck(c.id, e.currentTarget, true);
  $('#ack', card).onchange = async e => {
    const fl = e.target.files[0]; e.target.value = ''; if (!fl) return;
    try { const ack = await shrinkPhoto(fl, 1600, 0.82); await post('rc_collect_edit', { id: c.id, ack }); toast('Acknowledgement photo saved'); }
    catch (err) { toast(err.message || 'The photo was not saved'); }
  };
  $('#more', card).onclick = async () => { await closeSheet(); rcCollect(where, null, after); };
  $('#dn', card).onclick = async () => { await closeSheet(); after && after(); };
}
/** The acknowledgement as a picture + text on WhatsApp: "Received ₹x by Cash on date, subject to verification". */
async function rcShareAck(id, btn, keep = false) {
  busy(btn, true, keep ? '' : 'Preparing…');
  try {
    const a = (await api('rc_ack', { id })).ack;
    const W2 = 720, cv = document.createElement('canvas'), g = cv.getContext('2d');
    cv.width = W2; cv.height = 560;
    g.fillStyle = '#fff'; g.fillRect(0, 0, W2, 560);
    g.fillStyle = '#1d4ed8'; g.fillRect(0, 0, W2, 92);
    const tx = (t, x, y, sz, w, col, al = 'left') => { g.font = `${w} ${sz}px sans-serif`; g.fillStyle = col; g.textAlign = al; g.fillText(t, x, y); };
    tx(a.shop, 36, 54, 30, '700', '#fff'); tx('Payment acknowledgement · ' + a.no, 36, 80, 17, '500', 'rgba(255,255,255,.85)');
    tx('Received from', 36, 146, 18, '500', '#64748b'); tx(a.customer, 36, 182, 28, '700', '#0f172a');
    tx(inr2(a.amount), 36, 262, 56, '800', '#0a7d1f');
    tx('by ' + a.mode + (a.ref ? ' · ' + a.ref : ''), 36, 302, 22, '600', '#0f172a');
    tx(a.when, 36, 340, 20, '500', '#334155'); tx('Collected by ' + a.by, 36, 372, 20, '500', '#334155');
    g.fillStyle = '#fef3c7'; g.fillRect(36, 410, W2 - 72, 70);
    tx('Subject to verification by the office.', 56, 440, 19, '600', '#92400e'); tx('The official receipt follows after it is verified.', 56, 466, 17, '500', '#92400e');
    tx('Thank you!', W2 / 2, 528, 20, '600', '#0f172a', 'center');
    busy(btn, false);
    const file = 'acknowledgement_' + a.no + '.png', pic = cv.toDataURL('image/png');
    if (keep) savePicture(pic, file); else sharePicture(pic, file, a.text, a.phone);
  } catch (e) { busy(btn, false); toast(e.message); }
}
/** A collection: status, proof photo, acknowledgement; change it while awaiting / needs correction. */
async function rcCollectionSheet(id, after) {
  let c;
  try { c = (await api('rc_collection', { id })).collection; } catch (e) { return toast(e.message); }
  const card = sheet(`<h3>${inr2(c.amount)} · ${esc(c.mode_label)}</h3><p class="small muted" style="margin:-8px 0 8px">${esc(c.customer)} · ${dmy(c.collected_at.slice(0, 10))} ${rcTime(c.collected_at)}</p>
    <p>${rcStatusHtml(c.status)}${c.reject_reason ? ` <span class="small">${esc(c.reject_reason)}${c.reject_note ? ' — ' + esc(c.reject_note) : ''}</span>` : ''}</p>
    ${c.ref_no ? `<p class="small">Ref ${esc(c.ref_no)}</p>` : ''}${c.cheque_no ? `<p class="small">Cheque ${esc(c.cheque_no)} · ${dmy(c.cheque_date)} · ${esc(c.cheque_bank)}</p>` : ''}${c.note ? `<p class="small">${esc(c.note)}</p>` : ''}
    <div class="rt-pics"><div id="pp"><div class="spin"></div></div>${c.ack ? '<div id="pa"><div class="spin"></div></div>' : ''}</div>
    <div class="sheet-acts">${c.editable ? `<button class="btn" id="ced">${ic('edit')}${c.status === 'needs_correction' ? 'Correct and send again' : 'Change'}</button>` : ''}
      <button class="btn wa" id="cash2">${ic('share')}Share acknowledgement</button>${saveBtn()}</div>`);
  const pic = (w, el) => api('rc_picture', { id, w }).then(r => { const x = $(el, card); if (x) x.innerHTML = `<img class="pic" src="${r.photo}" alt="">`; }).catch(() => { const x = $(el, card); if (x) x.innerHTML = ''; });
  if (c.proof) pic('proof', '#pp'); else $('#pp', card).innerHTML = '';
  if (c.ack) pic('ack', '#pa');
  if ($('#ced', card)) $('#ced', card).onclick = async () => { await closeSheet(); rcCollect({ customer_id: c.customer_id, name: c.customer }, c, after); };
  $('#cash2', card).onclick = e => rcShareAck(c.id, e.currentTarget);
  $('[data-save]', card).onclick = e => rcShareAck(c.id, e.currentTarget, true);
}

/** Quotation: Items (MRP → the admin's % → rate, read-only) and Voice / Photo (hold to record, up to 5 photos). */
routes.rcQuote = async (a, b) => {
  const editId = a === 'e' ? +b : 0, visitId = editId ? 0 : +a;
  const main = frame('home', { back: true, title: editId ? 'Quotation' : 'New quotation' });
  const Q = { uuid: rcUuid(), id: editId, visit_id: visitId, customer_id: 0, customer: '', lines: [], voices: [], photos: [], files: [], remove: [], notes: '', tab: 'items' };
  try {
    if (editId) {
      const q = (await api('rc_quote', { id: editId })).quote;
      if (!q.editable) toast('Seen by the admin — it can no longer be changed');
      Object.assign(Q, { customer_id: q.customer_id, customer: q.customer, notes: q.notes, files: q.files, editable: q.editable, no: q.no,
        lines: q.lines.map(l => ({ item_id: l.item_id, name: l.name, mrp: l.mrp, pct: l.pct, rate: l.rate, qty: l.qty })) });
    } else {
      const v = (await api('rc_visit', { id: visitId })).visit;
      if (v.out_at) throw new Error('This visit is checked out.');
      Object.assign(Q, { customer_id: v.customer_id, customer: v.customer, editable: true });
    }
  } catch (e) { return showError(main, e, () => routes.rcQuote(a, b)); }
  $('.top h1').innerHTML = esc(Q.no || 'New quotation') + `<span class="sub">${esc(Q.customer)}</span>`;
  const maxS = (S().route && S().route.voice_max_s) || 120, mmss = s => Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  const total = () => Q.lines.reduce((t, l) => t + l.rate * l.qty, 0);
  let rec = null;
  const draw = () => {
    const ro = !Q.editable;
    main.innerHTML = `${chipGroup('qt', [['items', 'Items' + (Q.lines.length ? ' · ' + Q.lines.length : '')], ['cap', 'Voice / Photo' + (Q.voices.length + Q.photos.length + Q.files.length ? ' · ' + (Q.voices.length + Q.photos.length + Q.files.length) : '')]], Q.tab)}
      <div id="qp"></div>
      <label class="field" style="margin-top:12px"><span>Note (optional)</span><input id="qn" maxlength="400" value="${esc(Q.notes)}" ${ro ? 'disabled' : ''} data-nofocus="1"></label>
      <div class="rt-bottom"><div class="kv total"><span>Total</span><span>${inr2(Math.round(total() * 100) / 100)}</span></div>
        ${ro ? '' : `<button class="btn" id="qsave">${ic('check')}Save quotation</button>`}</div>`;
    wireChips(main, (k, v) => { Q.tab = v; draw(); });
    $('#qn').oninput = e => { Q.notes = e.target.value; };
    const p = $('#qp');
    if (Q.tab === 'items') {
      p.innerHTML = `${ro ? '' : `<input class="search" id="qs" placeholder="Search products by name, part no. or brand" autocomplete="off" data-nofocus="1"><div id="qr"></div>`}
        <div class="list">${Q.lines.map((l, i) => `<div class="row rt-ql"><span class="grow"><div class="t">${esc(l.name)}</div>
          <div class="d">MRP ${inr2(l.mrp)} · <span class="rt-pct">−${+l.pct}%</span> → <b>${inr2(l.rate)}</b></div></span>
          <span class="step"><button type="button" data-m="${i}" ${ro ? 'disabled' : ''}>−</button><input data-q="${i}" inputmode="decimal" value="${qty(l.qty)}" ${ro ? 'disabled' : ''}><button type="button" data-p="${i}" ${ro ? 'disabled' : ''}>+</button></span>
          <span class="num rt-qa">${inr2(Math.round(l.rate * l.qty * 100) / 100)}</span></div>`).join('') || '<p class="small muted" style="text-align:center">No products yet. Search above, or record a voice order.</p>'}</div>`;
      const setQ = (i, v) => { v = Math.round(v * 1000) / 1000; if (v > 0) Q.lines[i].qty = v; else Q.lines.splice(i, 1); draw(); };
      p.querySelectorAll('[data-p]').forEach(x => x.onclick = () => setQ(+x.dataset.p, Q.lines[+x.dataset.p].qty + 1));
      p.querySelectorAll('[data-m]').forEach(x => x.onclick = () => setQ(+x.dataset.m, Q.lines[+x.dataset.m].qty - 1));
      p.querySelectorAll('[data-q]').forEach(x => { x.onfocus = () => x.select(); x.onchange = () => setQ(+x.dataset.q, parseFloat(x.value) || 0); });
      const qs = $('#qs');
      if (qs) {
        let seq = 0;
        const find = debounce(async () => {
          const my = ++seq, r = $('#qr');
          if (!qs.value.trim()) { r.innerHTML = ''; return; }
          try {
            const d = await api('rc_items', { customer_id: Q.customer_id, q: qs.value.trim() });
            if (my !== seq) return;
            r.innerHTML = `<div class="list">${d.rows.map((it, i) => `<button class="row" data-a="${i}"><span class="grow"><div class="t">${esc(it.name)}</div>
              <div class="d">${esc([it.brand, it.part].filter(Boolean).join(' · '))}</div><div class="d">MRP ${inr2(it.mrp)} · <span class="rt-pct">−${+it.pct}%</span> → <b>${inr2(it.rate)}</b></div></span>${ic('plus')}</button>`).join('') || '<p class="small muted">Nothing found</p>'}</div>`;
            r.querySelectorAll('[data-a]').forEach(x => x.onclick = () => {
              const it = d.rows[+x.dataset.a], l = Q.lines.find(z => z.item_id === it.id);
              if (l) l.qty += 1; else Q.lines.push({ item_id: it.id, name: it.name, mrp: it.mrp, pct: it.pct, rate: it.rate, qty: 1 });
              toast(it.name + ' added'); draw(); setTimeout(() => $('#qs')?.focus(), 50);
            });
          } catch (e) { r.innerHTML = `<p class="small muted">${esc(e.message)}</p>`; }
        }, 300);
        qs.oninput = find;
      }
      return;
    }
    const nPh = Q.photos.length + Q.files.filter(f => f.kind === 'photo').length;
    p.innerHTML = `${ro ? '' : `<div class="rt-rec"><button type="button" class="rt-hold" id="hold">${ic('mic')}<b>Hold to record</b><small>up to ${mmss(maxS)}</small></button></div>`}
      <h4 class="rt-h">Voice orders</h4><div class="list">${[...Q.files.filter(f => f.kind === 'voice').map(f => ({ old: f })), ...Q.voices.map((x, i) => ({ nw: x, i }))].map((x, n) =>
        `<div class="row"><span class="av">${ic('mic')}</span><span class="grow"><div class="t">Voice order ${n + 1}</div><div class="d">${mmss(x.old ? x.old.seconds || 0 : x.nw.seconds)}</div></span>
        <button class="icon-btn" data-play="${x.old ? 'f' + x.old.id : 'n' + x.i}" aria-label="Play">▶</button>${ro ? '' : `<button class="icon-btn" data-rm="${x.old ? 'f' + x.old.id : 'n' + x.i}" aria-label="Remove">${ic('trash')}</button>`}</div>`).join('') || '<p class="small muted">None yet.</p>'}</div>
      <h4 class="rt-h">Photos of the list <small class="muted">(${nPh} of 5)</small></h4><div class="rt-phs">
        ${Q.files.filter(f => f.kind === 'photo').map(f => `<span class="bph"><img data-fimg="${f.id}" alt="">${ro ? '' : `<button type="button" data-rm="f${f.id}" aria-label="Remove">${ic('close')}</button>`}</span>`).join('')}
        ${Q.photos.map((ph, i) => `<span class="bph"><img src="${ph}" alt="">${ro ? '' : `<button type="button" data-rm="p${i}" aria-label="Remove">${ic('close')}</button>`}</span>`).join('')}
        ${!ro && nPh < 5 ? `<label class="bph bph-add">${ic('camera')}<small>Camera</small><input type="file" accept="image/*" capture="environment" hidden data-doc data-ph></label>
          <label class="bph bph-add">${ic('image')}<small>Gallery</small><input type="file" accept="image/*" hidden data-doc data-ph></label>` : ''}</div>`;
    p.querySelectorAll('[data-fimg]').forEach(im => api('rc_quote_file', { id: im.dataset.fimg }).then(r => { im.src = r.data; }).catch(() => {}));
    p.querySelectorAll('[data-ph]').forEach(inp => inp.onchange = async () => {
      const fl = inp.files[0]; inp.value = ''; if (!fl) return;
      try { Q.photos.push(await shrinkPhoto(fl, 1600, 0.8)); draw(); } catch (e) { toast('This photo could not be read'); }
    });
    p.querySelectorAll('[data-rm]').forEach(x => x.onclick = () => {
      const k = x.dataset.rm;
      if (k[0] === 'f') { Q.remove.push(+k.slice(1)); Q.files = Q.files.filter(f => f.id !== +k.slice(1)); }
      else if (k[0] === 'n') Q.voices.splice(+k.slice(1), 1); else Q.photos.splice(+k.slice(1), 1);
      draw();
    });
    p.querySelectorAll('[data-play]').forEach(x => x.onclick = async () => {
      const k = x.dataset.play;
      try { const src = k[0] === 'n' ? Q.voices[+k.slice(1)].url : (await api('rc_quote_file', { id: k.slice(1) })).data; new Audio(src).play(); }
      catch (e) { toast(e.message || 'Could not play'); }
    });
    const hold = $('#hold');
    if (hold) {
      const stop = () => { if (rec) rec.stop(); };
      hold.onpointerdown = async e => {
        e.preventDefault();
        if (rec) return;
        rec = { stop() { this.want = true; } };   // released before the microphone opened: stop at once
        const mine = rec;
        let stream;
        try { stream = await navigator.mediaDevices.getUserMedia({ audio: true }); }
        catch (err) { rec = null; return toast(err.name === 'NotAllowedError' ? 'Allow the microphone for Billora (phone Settings → Apps → Billora → Permissions)' : 'The microphone could not start'); }
        const type = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg'].find(t => window.MediaRecorder && MediaRecorder.isTypeSupported(t)) || '';
        const mr = new MediaRecorder(stream, type ? { mimeType: type } : undefined), chunks = [], t0 = Date.now();
        mr.ondataavailable = ev => { if (ev.data.size) chunks.push(ev.data); };
        mr.onstop = () => {
          clearInterval(tick); stream.getTracks().forEach(t => t.stop()); hold.classList.remove('on'); rec = null;
          const sec = Math.round((Date.now() - t0) / 1000);
          if (sec < 1) return toast('Hold the button while you speak');
          const blob = new Blob(chunks, { type: mr.mimeType || type || 'audio/webm' }), fr = new FileReader();
          fr.onload = () => { Q.voices.push({ data: fr.result, seconds: Math.min(sec, maxS), url: URL.createObjectURL(blob) }); draw(); };
          fr.readAsDataURL(blob);
        };
        rec = { stop() { if (mr.state !== 'inactive') mr.stop(); } };
        mr.start(250); hold.classList.add('on');
        const tick = setInterval(() => {
          const left = maxS - Math.floor((Date.now() - t0) / 1000);
          const lb = $('small', hold); if (lb) lb.textContent = mmss(Math.max(0, left)) + ' left · release to stop';
          if (left <= 0) rec && rec.stop();
        }, 250);
        if (mine.want) rec.stop();
      };
      hold.onpointerup = hold.onpointerleave = hold.onpointercancel = stop;
      hold.oncontextmenu = e => e.preventDefault();
    }
  };
  draw();
  main.addEventListener('click', async e => {
    if (!e.target.closest('#qsave')) return;
    const b = $('#qsave');
    if (!Q.lines.length && !Q.voices.length && !Q.photos.length && !Q.files.length && !Q.notes.trim()) return toast('Add products, a voice order or a photo of the list');
    busy(b, true, 'Saving…');
    try {
      const r = await rcPost('rc_quote_save', { client_uuid: Q.uuid, id: Q.id || '', customer_id: Q.customer_id, visit_id: Q.visit_id || '', notes: Q.notes,
        items: Q.lines.map(l => ({ item_id: l.item_id, qty: l.qty })), voices: Q.voices.map(v => ({ data: v.data, seconds: v.seconds })), photos: Q.photos, remove_files: Q.remove });
      if (r.queued) toast('No signal — the quotation is kept on the phone and uploads by itself');
      else toast(r.quote.no + ' saved · ' + inr2(r.quote.total));
      appBack();
    } catch (err) { busy(b, false); toast(err.message); }
  });
};

/**
 * Period bar (UI guide §2.2): ‹ Today · 11-Dec-2026 ▾ › — tap the middle for presets / own dates; ‹ › step by the same length.
 * Remembered per screen for the session. onChange(from, to) runs at once and after each change. Returns the HTML.
 */
function periodBar(key, def, onChange) {
  const id = 'pb' + Math.random().toString(36).slice(2, 8), today = ymd(new Date());
  let st; try { st = JSON.parse(sessionStorage.getItem('pb:' + key)); } catch (e) { st = null; }
  const fromPreset = p => { const [f, t] = periodRange(p); return { from: f, to: t || today }; };
  if (!st || !st.from) st = fromPreset(def);
  const add = (d, n) => { const x = new Date(d + 'T00:00:00'); x.setDate(x.getDate() + n); return ymd(x); };
  const label = () => {
    const P = ['today', 'yesterday', 'week', 'month', 'last'].find(p => { const r = fromPreset(p); return r.from === st.from && r.to === st.to; });
    const name = { today: 'Today', yesterday: 'Yesterday', week: 'This week', month: 'This month', last: 'Last month' }[P];
    const dates = st.from === st.to ? dlong(st.from) : dmy(st.from) + ' – ' + dmy(st.to);
    return name ? name + (P === 'today' || P === 'yesterday' ? ' · ' + dlong(st.from) : '') : dates;
  };
  const step = dir => {
    const f = new Date(st.from + 'T00:00:00'), t = new Date(st.to + 'T00:00:00');
    const monthStart = f.getDate() === 1, monthEnd = add(st.to, 1).slice(8) === '01' || st.to === today && monthStart;
    if (st.from === st.to) st = { from: add(st.from, dir), to: add(st.to, dir) };
    else if (monthStart && monthEnd) {   // whole months → the month before / after
      const a = new Date(f.getFullYear(), f.getMonth() + dir, 1), z = new Date(a.getFullYear(), a.getMonth() + 1, 0);
      st = { from: ymd(a), to: ymd(z) };
    } else {
      const n = Math.round((t - f) / 864e5) + 1, len = f.getDay() === 1 && st.to === today && n < 7 ? 7 : n;   // This week steps by weeks
      st = { from: add(st.from, dir * len), to: add(st.from, dir * len + len - 1) };
    }
    if (st.to > today) st.to = today;
  };
  const fire = () => {
    sessionStorage.setItem('pb:' + key, JSON.stringify(st));
    const el = document.getElementById(id); if (!el) return;
    $('.pb-l', el).textContent = label();
    $('.pb-n', el).disabled = add(st.from, 1) > today || st.to >= today && st.from === st.to;
    onChange(st.from, st.to);
  };
  setTimeout(() => {
    const el = document.getElementById(id); if (!el) return;
    $('.pb-p', el).onclick = () => { step(-1); fire(); };
    $('.pb-n', el).onclick = () => { if (st.to < today) { step(1); fire(); } };
    $('.pb-m', el).onclick = () => {
      const card = sheet(`<h3>Period</h3>${chipGroup('pp', [['today', 'Today'], ['yesterday', 'Yesterday'], ['week', 'This week'], ['month', 'This month'], ['last', 'Last month'], ['custom', 'Custom…']], '')}
        <div class="dates" id="pbc" hidden><label class="field"><span>From</span><input type="date" id="pf" max="${today}" value="${st.from}" data-nofocus="1"></label>
        <label class="field"><span>To</span><input type="date" id="pt" max="${today}" value="${st.to}" data-nofocus="1"></label><button class="btn" id="pa">Apply</button></div>`);
      wireChips(card, async (k, v) => {
        if (v === 'custom') { $('#pbc', card).hidden = false; return; }
        st = fromPreset(v); await closeSheet(); fire();
      });
      $('#pa', card).onclick = async () => {
        let a = $('#pf', card).value, z = $('#pt', card).value || today;
        if (!a) return toast('Pick the start date');
        if (a > z) [a, z] = [z, a];
        st = { from: a, to: z > today ? today : z }; await closeSheet(); fire();
      };
    };
    fire();
  });
  return `<div class="pbar" id="${id}"><button type="button" class="pb-p" aria-label="Earlier">‹</button><button type="button" class="pb-m"><span class="pb-l">${esc(label())}</span> ▾</button><button type="button" class="pb-n" aria-label="Later">›</button></div>`;
}

routes.rcCollections = async () => {
  const main = frame('rcCollections', { title: 'My collections', sub: S().user.name });
  main.innerHTML = periodBar('rccol', 'today', (from, to) => load(from, to)) + '<div id="cl"><div class="spin"></div></div>';
  let seq = 0;
  const load = async (from, to) => {
    const my = ++seq, el = $('#cl'); if (!el) return;
    el.innerHTML = '<div class="spin"></div>';
    let r;
    try { r = await api('rc_collections', { from, to }); } catch (e) { return showError(el, e, () => load(from, to)); }
    if (my !== seq) return;
    let M = null;   // V063: the same numbers as the website dashboard (cash in hand, UPI / cheque / bank split)
    if (S().route && S().route.money) { try { M = await api('rc_money', { from, to }); } catch (e) { M = null; } }
    if (my !== seq) return;
    if (M) return moneyView(el, r, M.money, M.needs_correction, from, to);
    const T = r.totals, part = m => r.rows.filter(x => (m === 'cash' ? x.mode === 'cash' : x.mode !== 'cash') && x.status !== 'cancelled' && x.status !== 'rejected');
    const split = m => { const rows = part(m), v = rows.filter(x => x.status === 'verified').reduce((a, x) => a + x.amount, 0); return `verified ${inr(v)} · awaiting ${inr(rows.reduce((a, x) => a + x.amount, 0) - v)}`; };
    el.innerHTML = `<div class="card rt-colh"><small>Collected</small><b>${inr(T.all)}</b>
        <div class="kv"><span>Cash <small class="muted">${split('cash')}</small></span><b class="num">${inr(T.cash)}</b></div>
        <div class="kv"><span>Online <small class="muted">${split('online')}</small></span><b class="num">${inr(T.online)}</b></div>
        ${T.correction ? `<div class="kv warnline"><span>Needs correction</span><b>${T.correction}</b></div>` : ''}</div>
      <div class="list">${r.rows.map(x => `<button class="row" data-c="${x.id}"><span class="grow"><div class="t">${esc(x.customer)}</div>
        <div class="d">${esc(x.mode_label)} · ${dmy(x.collected_at.slice(0, 10))} ${rcTime(x.collected_at)}</div></span>
        <span class="right"><div class="b num">${inr2(x.amount)}</div>${rcStatusHtml(x.status)}</span></button>`).join('') || '<div class="card empty">No collections in this period.</div>'}</div>`;
    el.querySelectorAll('[data-c]').forEach(b => b.onclick = () => rcCollectionSheet(+b.dataset.c, () => load(from, to)));
  };
};

/** Collections tab (V063): Collected → Cash › / Online › (verified · awaiting), cash in hand [Hand over], needs correction ›, then the collections. */
function moneyView(el, r, m, fix, from, to) {
  const list = rows => rows.map(x => `<button class="row" data-c="${x.id}"><span class="grow"><div class="t">${esc(x.customer)}</div>
      <div class="d">${esc(x.mode_label)} · ${dmy(x.collected_at.slice(0, 10))} ${rcTime(x.collected_at)}</div></span>
      <span class="right"><div class="b num">${inr2(x.amount)}</div>${rcStatusHtml(x.status)}</span></button>`).join('');
  const free = Math.max(0, m.in_hand - m.handover_pending);
  el.innerHTML = `<div class="card rt-colh"><small>Collected</small><b>${inr(m.total)}</b>
      <a class="kv rt-go" href="#/rcMoney/cash/${from}_${to}"><span>Cash<small class="muted">verified ${inr(m.cash_verified)} · awaiting ${inr(m.cash_awaiting)}</small></span><b class="num">${inr(m.cash)} ›</b></a>
      <a class="kv rt-go" href="#/rcMoney/online/${from}_${to}"><span>Online<small class="muted">UPI ${inr(m.upi)} · Cheque ${inr(m.cheque)} · Bank ${inr(m.bank)}</small></span><b class="num">${inr(m.online)} ›</b></a></div>
    <div class="card rt-colh"><div class="kv"><span>Cash in hand<small class="muted">${m.handover_pending > 0 ? inr(m.handover_pending) + ' handed over, waiting for the office' : 'all cash not yet handed to the office'}</small></span><b class="num">${inr(m.in_hand)}</b></div>
      ${free > 0.5 ? `<button class="btn" id="cho" style="margin-top:8px">${ic('wallet')}Hand over</button>` : ''}</div>
    ${fix.length ? `<h4 class="rt-h rt-warn">Needs correction · ${fix.length}</h4><div class="list">${list(fix)}</div>` : ''}
    <h4 class="rt-h">Collections</h4><div class="list">${list(r.rows) || '<div class="card empty">No collections in this period.</div>'}</div>`;
  el.querySelectorAll('[data-c]').forEach(b => b.onclick = () => rcCollectionSheet(+b.dataset.c, () => routes.rcCollections()));
  const ho = $('#cho', el);
  if (ho) ho.onclick = () => {
    const uuid = rcUuid();
    const card = sheet(`<h3>Hand over cash</h3><p class="small muted" style="margin:-8px 0 8px">The office confirms it when they count it.</p>
      <label class="field"><span>Amount</span><input type="number" inputmode="decimal" id="hoa" value="${Math.round(free * 100) / 100}" min="1" step="0.01"></label>
      <label class="field"><span>Note (optional)</span><input id="hon" maxlength="255" placeholder="e.g. Given to the manager"></label>
      <div class="sheet-acts"><button class="btn" id="hos">Hand over</button></div>`);
    $('#hos', card).onclick = async e => {
      const amount = +$('#hoa', card).value;
      if (!(amount > 0)) return toast('Enter the amount');
      const bt = e.currentTarget; busy(bt, true, 'Saving…'); const stop = () => busy(bt, false);
      try { const r = await rcPost('rc_handover', { amount, note: $('#hon', card).value, client_uuid: uuid }, 'Hand over ' + inr2(amount)); await closeSheet();
        toast(r.queued ? 'No signal — kept on the phone, it uploads by itself' : 'Handed over ' + inr2(amount) + ' — waiting for the office'); routes.rcCollections(); }
      catch (er) { toast(er.message); } finally { stop(); }
    };
  };
}

/** Cash › / Online › — one row per customer: due before, collected, remaining, days overdue (red over the limit), "also paid". */
routes.rcMoney = async (kind, span) => {
  kind = kind === 'online' ? 'online' : 'cash';
  let [from, to] = String(span || '').split('_'); const today = ymd(new Date());
  if (!/^\d{4}-\d\d-\d\d$/.test(from || '')) from = today;
  if (!/^\d{4}-\d\d-\d\d$/.test(to || '')) to = from;
  const main = frame('rcCollections', { back: true, title: kind === 'cash' ? 'Cash' : 'Online', sub: from === to ? dlong(from) : dmy(from) + ' – ' + dmy(to) });
  main.innerHTML = '<div class="spin"></div>';
  let r;
  try { r = await api('rc_money_list', { kind, from, to }); } catch (e) { return showError(main, e, () => routes.rcMoney(kind, span)); }
  const tot = r.rows.reduce((a, x) => a + x.collected, 0);
  main.innerHTML = `<div class="card rt-colh"><small>${kind === 'cash' ? 'Cash' : 'Online'} collected</small><b>${inr(tot)}</b></div>
    <div class="list">${r.rows.map(c => `<a class="row" href="#/customer/${c.customer_id}"><span class="grow"><div class="t">${esc(c.name)}</div>
      <div class="d">Due before ${inr(c.due_before)} · left ${inr(c.remaining)}${c.also > 0 ? ` · also paid ${inr(c.also)} ${kind === 'cash' ? 'online' : 'by cash'}` : ''}</div>
      <div class="d">${esc(c.modes)}${c.days !== null ? ` · <span class="rt-od${c.overdue ? ' due' : ''}"><span>since</span> ${dago(dayPlus(-c.days))}</span>` : ''}</div></span>
      <span class="right"><div class="b num">${inr2(c.collected)}</div>${rcStatusHtml(c.awaiting ? 'awaiting' : 'verified')}</span></a>`).join('') || '<div class="card empty">Nothing collected this way in this period.</div>'}</div>`;
};

/** Me → My rank: "3 of 12 · 78 / 100" and the four parts as thin bars (own card only). */
let rcRankSeq = 0;
async function rcRank(from, to) {
  const my = ++rcRankSeq, el = $('#rk'); if (!el) return;
  el.innerHTML = '<div class="spin"></div>';
  let r;
  try { r = (await api('rc_rank', { from, to })).rank; } catch (e) { if (my === rcRankSeq && $('#rk')) $('#rk').innerHTML = `<p class="small muted">${esc(rcOffline(e) ? 'No signal — the rank shows when online.' : e.message)}</p>`; return; }
  if (my !== rcRankSeq || !$('#rk')) return;
  if (!r) { $('#rk').innerHTML = '<p class="small muted" style="margin:0">No rank for this period.</p>'; return; }
  const bar = (label, v, w) => `<div class="rt-rb"><span>${label}<small class="muted"> · ${Math.round(v * 100)}% · ${w} pts</small></span><i><b style="width:${Math.round(v * 100)}%"></b></i></div>`;
  $('#rk').innerHTML = `<div class="rt-rank"><b>${r.rank}</b><span>of ${r.of}</span><em>${r.score} / 100</em></div>
    ${bar('Collection', r.parts.collection, r.weights[0])}${bar('Visits', r.parts.visits, r.weights[1])}${bar('Overdue reduced', r.parts.overdue, r.weights[2])}${bar('Proof', r.parts.proof, r.weights[3])}`;
}

routes.rcMe = async () => {
  const main = frame('rcMe', { title: S().user.name, sub: 'Me' });
  let t = null;
  try { t = await api('rc_today'); } catch (e) { /* offline: profile only */ }
  const p = S().user.photo && /^data:image\//.test(S().user.photo);
  const day = t && t.day, onFor = day ? Math.round(((day.ended_at ? new Date(day.ended_at.replace(' ', 'T')) : new Date()) - new Date(day.started_at.replace(' ', 'T'))) / 60000) : 0;
  main.innerHTML = `<div class="mehead">${p ? `<img src="${S().user.photo}" alt="">` : `<span class="av">${esc(initials(S().user.name))}</span>`}
      <div><b>${esc(S().user.name)}</b><small>Route collection${S().profile?.id_no ? ' · ' + esc(S().profile.id_no) : ''}</small></div><a class="btn light sm" href="#/settings/profile">Profile</a></div>
    <div class="card"><h2>Today</h2>${day ? `<div class="kv"><span>Day started</span><b>${rcTime(day.started_at)}</b></div>
      ${day.ended_at ? `<div class="kv"><span>Day ended</span><b>${rcTime(day.ended_at)}</b></div>` : ''}<div class="kv"><span>Time on duty</span><b>${rcDur(Math.max(0, onFor))}</b></div>
      <div class="kv"><span>Visits</span><b>${t.summary.visited} of ${t.summary.stops}</b></div><div class="kv"><span>Collected</span><b>${inr(t.summary.collected)}</b></div>`
      : '<p class="small muted" style="margin:0">The day has not been started.</p>'}
      <a class="btn light" href="#/home" style="margin-top:10px">${ic('cal')}${day && !day.ended_at ? 'Today\'s plan · End Day' : 'Today\'s plan · Start Day'}</a></div>
    ${S().route && S().route.tracking ? `<div class="card"><h2>My rank</h2>${periodBar('rcrank', 'month', (from, to) => rcRank(from, to))}<div id="rk"><div class="spin"></div></div></div>` : ''}
    <a class="btn light" href="#/settings">${ic('gear')}Settings</a>`;
};

// ------------------------------------------------------------------ app 1.36: one Share, one Print; sales / purchase returns
/** Share a bill: it asks — the bill as a PDF (A4) or the receipt as a picture. A day-bill receipt has only the picture. */
function billShare(id, btn, receiptOnly) {
  if (receiptOnly) return receiptImageSheet(id, btn);
  const card = sheet(`<h3>${ic('share')}Share the bill</h3><div class="dl2">
      <button class="btn wa" data-s="pdf">${ic('file')}Bill PDF<small>A4 page</small></button>
      <button class="btn wa" data-s="img">${ic('image')}Receipt<small>Picture</small></button></div>`);
  card.querySelectorAll('[data-s]').forEach(x => x.onclick = async () => { await closeSheet(); x.dataset.s === 'pdf' ? shareBill(id, '', btn) : receiptImageSheet(id, btn); });
}
/** Print a bill: the Bluetooth receipt printer, or the A4 PDF (print from the viewer). Only one way → straight to it. */
function billPrint(id, btn) {
  if (!nativeHas('printRaw')) return openPdf('bill', id, '', '', btn, '');
  const card = sheet(`<h3>${ic('print')}Print</h3><div class="dl2">
      <button class="btn" data-p="bt">${ic('print')}Receipt printer<small>${printer() ? esc(printer().name) : 'Bluetooth'}</small></button>
      <button class="btn light" data-p="a4">${ic('file')}A4 bill<small>Open the PDF to print</small></button></div>`);
  card.querySelectorAll('[data-p]').forEach(x => x.onclick = async () => { await closeSheet(); x.dataset.p === 'bt' ? printBill(id, btn) : openPdf('bill', id, '', '', btn, ''); });
}
const RETURN_REASONS = ['Damaged', 'Wrong item', 'Not needed', 'Other'];
/** app 1.72: send a sales return (credit note) / purchase return (debit note): it asks — the A4 PDF or the receipt picture (like a bill). */
function shareReturn(kind, id, btn) {
  const what = kind === 'purchase' ? 'debit note' : 'credit note';
  const card = sheet(`<h3>${ic('share')}Share the ${what}</h3><div class="dl2">
      <button class="btn wa" data-s="pdf">${ic('file')}${kind === 'purchase' ? 'Debit note' : 'Credit note'} PDF<small>A4 page</small></button>
      <button class="btn wa" data-s="img">${ic('image')}Receipt<small>Picture</small></button></div>`);
  card.querySelectorAll('[data-s]').forEach(x => x.onclick = async () => { await closeSheet(); x.dataset.s === 'pdf' ? returnPdf(kind, id, btn) : askLang(lang => returnPicSheet(kind, id, btn, lang)); });
}
const returnErr = e => /unknown|not found/i.test(e.message) && !/Return not found/.test(e.message) ? 'The shop\'s website needs an update to share returns.' : e.message;
async function returnPdf(kind, id, btn) {
  if (btn) busy(btn, true, btn.classList.contains('ret-share') ? ' ' : 'Preparing…');   // the small row button: only the spinner
  try {
    const x = await post('return_share', { kind, id });
    if (nativeHas('sharePdf')) { window.BilloraNative.sharePdf(x.url, x.file, x.text, x.phone || ''); toast('Opening share…'); }
    else if (navigator.share) { try { await navigator.share({ text: x.text, url: x.url }); } catch (e) { } }
    else window.open(x.url, '_system');
  } catch (e) { toast(returnErr(e)); }
  if (btn) setTimeout(() => busy(btn, false), 1200);
}
/** The return as a receipt picture (drawn on the phone like a bill's receipt): preview, then Share / Save. */
async function returnPicSheet(kind, id, btn, lang) {
  if (btn) busy(btn, true, btn.classList.contains('ret-share') ? ' ' : 'Preparing…');
  let x, url;
  try { x = await post('return_share', { kind, id, pic: 1 }); if (!x.doc) throw new Error('The shop\'s website needs an update to share returns as a picture.'); await setPicLang(lang); url = await returnPicture(x.doc, x.shop); }
  catch (e) { toast(returnErr(e)); if (btn) busy(btn, false); return; }
  finally { picLang = 'en'; }
  if (btn) busy(btn, false);
  const file = x.file.replace(/\.pdf$/i, '') + '.png';
  const card = sheet(`<h3>${kind === 'purchase' ? 'Debit note' : 'Credit note'} picture</h3><img class="pic" src="${url}" alt="${esc(x.doc.no)}">
    <div class="sheet-acts"><button class="btn wa" id="rsi">${ic('share')}Share picture</button>${saveBtn()}</div>`);
  saveWire(card, () => [url, file]);
  $('#rsi', card).onclick = () => sharePicture(url, file, x.text, x.phone);
}
/** Receipt picture of a return: shop, CREDIT NOTE / DEBIT NOTE, no. + date, to, against bill, items, GST, total, how it was settled. */
async function returnPicture(d, shop) {
  const buy = d.kind === 'purchase', W = 560, C = picSkin(), X = C.x;
  const P = painter(W, 1000 + d.lines.length * 70);
  const { font, text, fit, wrap, rule } = P;
  let y = await slipHead(P, d.gst ? shop : { ...shop, gstin: '' }, W, X, tr(buy ? 'DEBIT NOTE' : 'CREDIT NOTE'), C);
  y += 28; font('800', 18); text(fit(tr('No: ') + d.no, W - 2 * X - 170), X, y, 'left', C.ink);
  font('400', 14); text(dlong(d.date), W - X, y, 'right', C.mute);
  y += 22; font('600', 15); text(fit(tr('To: ') + d.party, W - 2 * X - (d.phone ? 150 : 0)), X, y, 'left', C.ink);
  if (d.phone) { font('400', 14); text(d.phone, W - X, y, 'right', C.mute); }
  y += 19; font('400', 13);
  text(fit((buy ? tr('Purchase return') : tr('Sales return')) + (d.ref_no ? ' · ' + (buy ? tr('your bill ') : tr('bill ')) + d.ref_no + (d.ref_date ? ' (' + dlong(d.ref_date) + ')' : '') : '') + (d.reason ? ' · ' + d.reason : ''), W - 2 * X), X, y, 'left', C.mute);
  y += 14; rule(X, W - X, y);
  y += 20; font('600', 12); text(tr('ITEM'), X, y, 'left', C.mute); text(tr('AMOUNT'), W - X, y, 'right', C.mute);
  y += 9; rule(X, W - X, y);
  d.lines.forEach(l => {
    font('600', 15);
    for (const t of wrap(l.name, W - 2 * X, 2)) { y += 21; text(t, X, y, 'left', C.ink); }
    y += 20; font('400', 13);
    text(`${qty(l.qty)}${l.unit ? ' ' + l.unit : ''} × ${picMoney(l.rate, 2)}${d.gst ? '  ·  GST ' + (+l.gst) + '%' : ''}`, X, y, 'left', C.mute);
    font('700', 15); text(picMoney(l.amount, 2), W - X, y, 'right', C.ink);
    y += 10; rule(X, W - X, y, C.faint);
  });
  const kv = (l, v) => { y += 24; font('400', 15); text(l, X, y, 'left', C.mute); font('600', 15); text(v, W - X, y, 'right', C.ink); };
  y += 4;
  if (d.gst) {
    kv(tr('Taxable value'), picMoney(d.taxable, 2));
    if (d.cgst === null) kv('GST', picMoney(d.tax, 2)); else if (d.igst) kv('IGST', picMoney(d.igst, 2)); else { kv('CGST', picMoney(d.cgst, 2)); kv('SGST', picMoney(d.sgst, 2)); }
  }
  if (Math.abs(d.round) > 0.004) kv(tr('Round off'), (d.round > 0 ? '+ ' : '− ') + picMoney(Math.abs(d.round), 2));
  // the return's amount stands in a border, like the balance on a bill receipt
  y += 14; P.rrect(X, y, W - 2 * X, 56, 10, null, C.green); P.g.lineWidth = 3; P.g.stroke();
  font('700', 17); text(fit(tr(buy ? 'Debit amount' : 'Credit amount'), W - 2 * X - 210), X + 18, y + 35, 'left', C.ink);
  font('800', 26); text(picMoney(d.total, 2), W - X - 18, y + 37, 'right', C.green); y += 56;
  if (d.settle) { y += 26; font('600', 14); text(fit(tr(d.settle), W - 2 * X), W / 2, y, 'center', C.ink); }
  if (d.note) { y += 20; font('400', 13); for (const t of wrap(d.note, W - 2 * X, 2)) { text(t, W / 2, y, 'center', C.mute); y += 18; } }
  y += 16; rule(X, W - X, y, C.dash, true);
  y += 24; font('400', 11); text(tr('Generated ') + dlong(ymd(new Date())) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', C.mute);
  return picDone(P, y + 18, W, C);
}
/** Return goods of a bill (kind 'sale' → credit note) or of a purchase (kind 'purchase' → back to the supplier). */
async function returnSheet(kind, id, after) {
  let r;
  try { r = await api('return_lines', { kind, id }); } catch (e) { return toast(e.message); }
  const lines = r.lines.filter(l => l.can > 0);
  if (!lines.length) return toast('Everything on this ' + (kind === 'sale' ? 'bill' : 'purchase') + ' has already gone back');
  const sale = kind === 'sale', want = {};
  const card = sheet(`<h3>${ic('undo')}${sale ? 'Sales return' : 'Return to supplier'}</h3>
    <p class="small muted" style="margin:-6px 0 10px">${esc(r.no || '')} · ${esc(r.party)} · tap + for what ${sale ? 'comes back' : 'goes back'}</p>
    <div class="retlist">${lines.map(l => `<div class="retl"><span class="grow"><b>${esc(l.name)}</b><small>${qty(l.can)} ${esc(l.unit)} can ${sale ? 'come' : 'go'} back · ${sale ? inr2(l.rate) + (+l.gst ? ' + GST ' + (+l.gst) + '%' : '') : inr2(wGst(l.rate, l.gst)) + (+l.gst ? ' with GST' : '')}</small></span>
        <span class="step"><button type="button" data-m="${l.id}">−</button><input data-q="${l.id}" inputmode="decimal" value="0"><button type="button" data-p="${l.id}">+</button></span></div>`).join('')}</div>
    <div class="field"><span>Reason</span>${chipGroup('reason', RETURN_REASONS.map(x => [x, x]), 'Damaged')}</div>
    ${sale ? (r.walkin ? `<div class="field"><span>Money back by</span>${chipGroup('refund', [['Cash', 'Cash'], ['UPI', 'UPI']], 'Cash')}</div>`
      : `<div class="field"><span>Settle</span>${chipGroup('refund', [['', 'Take off the dues'], ['Cash', 'Cash back'], ['UPI', 'UPI back']], '')}</div>`)
      + `<div class="field"><span>Goods</span>${chipGroup('restock', [['1', 'Back into stock'], ['0', 'Damaged · not to stock']], '1')}</div>` : ''}
    <label class="field"><span>Note (optional)</span><input id="rnote" maxlength="200"></label>
    <div class="kv total"><span>Total</span><span id="rtot">₹0</span></div>
    <button class="btn" id="rsave" disabled>${ic('check')}Save return</button>`);
  wireChips(card, (k, v) => { if (k === 'reason' && v === 'Other') $('#rnote', card).focus(); });
  const tot = () => {
    const t = lines.reduce((s, l) => s + (want[l.id] || 0) * l.rate * (1 + (+l.gst) / 100), 0);
    $('#rtot', card).textContent = inr2(Math.round(t)); $('#rsave', card).disabled = !(t > 0);
  };
  const set = (lid, v) => { const l = lines.find(x => x.id === lid); want[lid] = Math.max(0, Math.min(l.can, Math.round(v * 1000) / 1000 || 0)); $(`[data-q="${lid}"]`, card).value = qty(want[lid]); tot(); };
  card.querySelectorAll('[data-p]').forEach(b => b.onclick = () => set(+b.dataset.p, (want[+b.dataset.p] || 0) + 1));
  card.querySelectorAll('[data-m]').forEach(b => b.onclick = () => set(+b.dataset.m, (want[+b.dataset.m] || 0) - 1));
  card.querySelectorAll('[data-q]').forEach(q => { q.onfocus = () => q.select(); q.onchange = () => set(+q.dataset.q, parseFloat(q.value)); });
  if (lines.length === 1) set(lines[0].id, Math.min(1, lines[0].can));
  $('#rsave', card).onclick = async e => {
    const g = n => card.querySelector(`input[name="${n}"]`)?.value ?? '';
    const reason = g('reason') === 'Other' ? ($('#rnote', card).value.trim() || 'Other') : g('reason');
    busy(e.currentTarget, true, 'Saving…');
    try {
      const res = await post('return_save', { kind, id, reason, note: $('#rnote', card).value, refund_mode: g('refund'), restock: g('restock') !== '0',
        lines: Object.entries(want).filter(([, q]) => q > 0).map(([lid, q]) => ({ id: +lid, qty: q })) });
      await closeSheet();
      toast(`${res.no} saved · ${inr2(res.total)} ${res.say}`);
      (res.notes || []).forEach(n => toast(n));
      after && after();
      // app 1.72: send it now — the credit note to the customer, the debit note to the supplier
      const done = sheet(`<h3>${ic('check')}${esc(res.no)} saved</h3>
        <p class="small muted" style="margin:-6px 0 12px">${inr2(res.total)} · ${esc(res.say)}</p>
        <button class="btn wa" id="rshare">${ic('share')}Share ${sale ? 'credit note' : 'debit note'}<small>PDF or picture to ${sale ? 'the customer' : 'the supplier'}</small></button>
        <button class="btn light" id="rdone" style="margin-top:8px">Done</button>`);
      $('#rshare', done).onclick = e => shareReturn(kind, res.id, e.currentTarget);
      $('#rdone', done).onclick = () => closeSheet();
    } catch (err) { busy(e.currentTarget, false); toast(err.message); }
  };
}
routes.returns = async (kind) => {
  const sale = kind !== 'purchase';
  const main = frame(sale ? 'bills' : 'purchases', { back: true, title: sale ? 'Sales returns' : 'Purchase returns', sub: 'Last 100' });
  try {
    const r = await api('returns', { kind: sale ? 'sale' : 'purchase' });
    main.innerHTML = `<p class="small muted" style="margin:6px 2px 10px">To return goods, open the ${sale ? 'bill' : 'purchase'} and tap <b>Return</b>.</p>
      <div class="list">${r.rows.map(x => `<a class="row" data-rid="${x.id}" href="${x.ref ? (sale ? '#/billview/' : '#/purchase/') + x.ref : '#/returns/' + (sale ? 'sale' : 'purchase')}">
        <span class="av">${ic('undo')}</span><span class="grow"><div class="t">${esc(x.no)} · ${esc(x.party)}</div><div class="d">${dago(x.date)}${x.reason ? ' · ' + esc(x.reason) : ''}${sale ? ' · ' + (x.refund ? 'refunded ' + esc(x.refund) : 'off the dues') : ''}</div></span>
        <span class="right"><div class="b num">${inr2(x.total)}</div></span>
        <button type="button" class="ret-share" data-share="${x.id}" aria-label="Share ${sale ? 'credit note' : 'debit note'} ${esc(x.no)}">${ic('share')}</button></a>`).join('') || '<div class="row muted">No returns yet</div>'}</div>`;
    // app 1.72: the share button of a row sends that return's PDF (the row itself still opens its bill / purchase)
    main.querySelectorAll('[data-share]').forEach(b => b.onclick = e => { e.preventDefault(); e.stopPropagation(); shareReturn(sale ? 'sale' : 'purchase', +b.dataset.share, b); });
  } catch (e) { showError(main, e, () => routes.returns(kind)); }
};

// ------------------------------------------------------------------ router
// The app keeps its own list of screens; the phone's back button (MainActivity -> appBack) walks it:
// sheet open -> close it · inner screen -> the one before · a tab -> Home · Home -> "press back again to exit".
const ROOT_TABS = ['bills', 'customers', 'stock', 'purchases', 'settings', 'rcCollections', 'rcMe'];
let stack = [], backing = false, backFrom = false, exitAt = 0;
// app 1.34: where each screen was scrolled to — Back returns to the same place (More → Notifications → back: More, at Notifications)
const scrollMem = {}; let shownHash = null;
function scrollBack(y) {   // the screen draws after its data arrives: wait until it is tall enough, at most ~2 s
  let n = 0;
  const t = () => { if (document.documentElement.scrollHeight - innerHeight >= y - 2 || n++ > 40) window.scrollTo(0, y); else setTimeout(t, 50); };
  requestAnimationFrame(t);
}
function go(h) { if (location.hash === h) route(); else location.hash = h; }
function route() {
  closeSheet(true);
  leaveGuard = null;
  if (shownHash) scrollMem[shownHash] = window.scrollY;
  const back = backFrom = backing; route.from = shownHash;
  const h = location.hash || '#/home';
  shownHash = h;
  const [name, a, b] = h.replace(/^#\/?/, '').split('/');
  if (name === 'register') { stack = ['#/login', '#/register']; backing = false; return routes.register(); }
  if (!S() || !S().token) { if (name !== 'login') { location.hash = '#/login'; return; } stack = ['#/login']; backing = false; return routes.login(); }
  if (!lockGet() && !document.getElementById('lockScr')) lockShow('setup');   // app 1.29: signed in → the app needs its PIN
  if (backing) backing = false;
  else if (name === 'home' || !routes[name]) stack = ['#/home'];
  else if (ROOT_TABS.includes(name) && !(name === 'settings' && a)) stack = ['#/home', h];   // a More page goes back to More
  else if (stack[stack.length - 1] !== h) stack.push(h);
  const fn = routes[name] || routes.home;
  window.scrollTo(0, 0);
  fn(a, b);
  if (back && scrollMem[h] > 0) scrollBack(scrollMem[h]);
}
// ------------------------------------------------------------------ app 1.28: notifications (messages), push, calculator, update, review
let noteCount = 0;          // unread messages for this login (the bell)
let canSendNotes = false;   // this login may send messages (admin, messages.send)
function setNoteCount(n) {
  noteCount = Math.max(0, +n || 0);
  document.querySelectorAll('.nbadge').forEach(b => { b.textContent = noteCount > 99 ? '99+' : noteCount; b.hidden = !noteCount; });
}
const bellHtml = () => `<a class="icon-btn bellbtn" href="#/notes" aria-label="Notifications">${ic('bell')}<span class="nbadge" ${noteCount ? '' : 'hidden'}>${noteCount > 99 ? '99+' : noteCount}</span></a>`;
/** Every 30 s while the app is open (also tells the admin "online now"), and at once when a notification arrives. */
async function notesPoll() {
  if (!S() || !S().token || document.hidden) return;
  try { const r = await api('notes_poll'); setNoteCount(r.unread); canSendNotes = !!r.can_send; if ('cash_alert' in r) setCashAlert(r.cash_alert); } catch (e) { /* offline: try again later */ }
}
setInterval(notesPoll, 30000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) notesPoll(); });
let meAt = Date.now();   // app 1.49: rights changed by the admin reach an app that stays open: asked again on coming back, at most every 2 minutes
document.addEventListener('visibilitychange', () => { if (!document.hidden && S() && S().token && Date.now() - meAt > 120000) { meAt = Date.now(); refreshMe(); } });
window.pushArrived = () => { notesPoll(); if (/^#\/notes\/?$/.test(location.hash)) routes.notes(); };

/** Tell every shop on this phone where to send notifications (Firebase address), the app version and the address it uses. */
function pushRegister(tries = 0) {
  if (!nativeHas('pushToken')) return;
  let tok = '';
  try { tok = window.BilloraNative.pushToken() || ''; } catch (e) { return; }
  if (!tok && tries < 6) return setTimeout(() => pushRegister(tries + 1), 4000);   // Firebase gives it a moment after start
  const allowed = nativeHas('notifyAllowed') ? !!window.BilloraNative.notifyAllowed() : true;
  const done = store.get('pushReg', {}), day = ymd(new Date());
  shops.forEach(sh => {
    if (!sh.token) return;
    const key = [tok, allowed ? 1 : 0, APP_VERSION, day].join('|');
    if (done[sh.base] === key) return;
    call(sh.base, 'push_register', { token: tok, allowed: allowed ? 1 : 0, version: APP_VERSION, base: sh.base }, sh.token)
      .then(() => { done[sh.base] = key; store.set('pushReg', done); }).catch(() => {});
  });
}

const noteWhen = s => { const d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? '' : dmy(ymd(d)) + ' ' + d.toTimeString().slice(0, 5); };
routes.notes = async (id) => {
  if (id === 'send') return routes.notesend();
  const main = frame('home', { back: true, title: id ? 'Message' : 'Notifications' });
  if (id) {
    let r;
    try { r = await api('note', { id }); } catch (e) { return showError(main, e, () => routes.notes(id)); }
    const m = r.note, f = m.file;
    setNoteCount(r.unread);
    main.innerHTML = `<div class="card note-view"><div class="small muted">${esc(m.from)} · ${esc(noteWhen(m.at))}</div>
        <h2 style="margin:6px 0 10px">${esc(m.title || (m.kind === 'update' ? 'App update' : 'Message'))}</h2>
        ${m.kind === 'update' ? `<img class="note-photo" src="${esc(S().base)}assets/img/og-billora.jpg" alt="Billora" onerror="this.remove()">` : ''}
        ${m.body ? `<div class="note-body">${esc(m.body)}</div>` : ''}
        ${f && f.image && f.data ? `<img class="note-photo" id="nph" src="${f.data}" alt="Photo">` : ''}
        ${f && !f.image ? `<div class="note-file">${ic('file')}<div class="grow"><b>${esc(f.name)}</b><div class="small muted">${Math.max(1, Math.round(f.size / 1024))} KB</div></div></div>` : ''}
        <div class="btns" style="margin-top:12px">
          ${m.kind === 'update' ? `<button class="btn" id="nupd">${ic('refresh')}Update the app</button>` : ''}
          ${m.kind === 'stock' ? `<a class="btn" href="#/stock/low">${ic('box')}Open low stock</a>` : ''}
          ${f && f.image && f.data ? `<button class="btn light" id="nsave">${ic('share')}Share</button>${saveBtn()}` : ''}
          ${f && !f.image ? `<button class="btn" id="nopen">${ic('file')}Open</button>${f.mime === 'application/pdf' && nativeHas('sharePdf') ? `<button class="btn light" id="nshare">${ic('share')}Share</button>` : ''}` : ''}
        </div></div>`;
    if ($('#nph')) $('#nph').onclick = () => photoViewer(f.data);
    if ($('#nsave')) $('#nsave').onclick = () => sharePicture(f.data, (f.name || 'photo.jpg').replace(/\.[^.]+$/, '') + '.jpg', '', '');
    if ($('#nsave')) saveWire($('#nsave').parentElement, () => [f.data, (f.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg']);
    if ($('#nopen')) $('#nopen').onclick = () => window.open(f.url, '_system');
    if ($('#nshare')) $('#nshare').onclick = () => { window.BilloraNative.sharePdf(f.url, f.name, '', ''); toast('Opening share…'); };
    if ($('#nupd')) { updPaint(); $('#nupd').onclick = () => checkUpdate(true); }
    return;
  }
  main.innerHTML = '<div class="spin"></div>';
  let r;
  try { r = await api('notes'); } catch (e) { return showError(main, e, () => routes.notes()); }
  setNoteCount(r.unread); canSendNotes = !!r.can_send;
  // app 1.28.4: an app update shows the update sign; every other message the message sign (the Billora logo is only on the
  // phone's notification bar)
  const pic = n => n.kind === 'update' ? `<span class="av nupd">${ic('download')}</span>` : n.kind === 'stock' ? `<span class="av nstk">${ic('box')}</span>` : `<span class="av">${ic('chat')}</span>`;
  main.innerHTML = `${canSendNotes ? `<a class="btn" href="#/notes/send" style="margin-bottom:10px">${ic('send')}Send a message</a>` : ''}
    ${r.unread > 0 ? `<button class="btn light" id="nall" style="margin-bottom:10px">${ic('check')}Mark all as read</button>` : ''}
    ${r.rows.length ? `<div class="list">${r.rows.map(n => `<a class="row note-row ${n.read ? '' : 'unread'}" href="#/notes/${n.id}">
        ${pic(n)}<span class="grow"><div class="t">${esc(n.title || n.body.slice(0, 60) || (n.file ? n.file.name : 'Message'))}</div>
        <div class="d">${esc(n.from)} · ${esc(noteWhen(n.at))}${n.title && n.body ? ' · ' + esc(n.body.slice(0, 70)) : ''}</div></span>
        ${n.read ? '' : '<span class="badge low">New</span>'}</a>`).join('')}</div>`
      : `<div class="card empty">${ic('bell')}<p>No messages yet. Messages from your shop and from Billora show here.</p></div>`}`;
  if ($('#nall')) $('#nall').onclick = async e => {   // app 1.47.1
    const bt = e.currentTarget; busy(bt, true); const stop = () => busy(bt, false);
    try { await post('notes_read_all', {}); setNoteCount(0); toast('All marked as read'); routes.notes(); }
    catch (er) { stop(); toast(er.status === 404 ? 'Update the shop\'s website first' : er.message); }
  };
};
function photoViewer(src) {
  const el = document.createElement('div');
  el.className = 'photoview';
  el.innerHTML = `<button class="icon-btn" aria-label="Close">${ic('close')}</button><div class="pv-scroll"><img src="${src}" alt=""></div>`;
  document.body.appendChild(el);
  const img = $('img', el);
  img.onclick = () => img.classList.toggle('big');   // tap: zoom in / out
  $('button', el).onclick = () => el.remove();
}
routes.notesend = async () => {
  const main = frame('home', { back: true, title: 'Send a message' });
  let r;
  try { r = await api('note_users'); } catch (e) { return showError(main, e, routes.notesend); }
  const N = { to: new Set(r.rows.filter(u => u.has_app && u.id !== S().user.id).map(u => u.id)), file: '', fileName: '' };
  main.innerHTML = `<div class="card"><h2>To</h2><div class="chips" style="margin-bottom:6px"><button class="chip" data-sel="app">App users</button><button class="chip" data-sel="all">All</button><button class="chip" data-sel="none">None</button></div>
      <div class="list" style="box-shadow:none;margin:0">${r.rows.map(u => `<label class="row" style="padding-left:2px;padding-right:2px"><input type="checkbox" data-u="${u.id}" ${N.to.has(u.id) ? 'checked' : ''}>
        <span class="grow"><div class="t">${esc(u.name)} <span class="small muted">${esc(u.role)}</span></div><div class="d ${u.online ? 'adv' : ''}">${u.online ? '● ' : ''}${esc(u.presence)}${u.has_app && !u.push_on ? ' · notifications off' : ''}</div></span></label>`).join('')}</div></div>
    <div class="card"><label class="field"><span>Title (optional)</span><input id="nt" maxlength="150"></label>
      <label class="field"><span>Message</span><textarea id="nb" rows="5" maxlength="5000"></textarea></label>
      <div class="btns"><label class="btn light">${ic('camera')}Photo<input type="file" accept="image/*" hidden id="npic"></label>
        <label class="btn light">${ic('file')}File<input type="file" accept="application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.txt,.csv" hidden id="nfile"></label></div>
      <div id="natt" class="small muted" style="margin-top:6px"></div></div>
    <button class="btn big" id="nsend">${ic('send')}Send</button>`;
  const boxes = () => [...main.querySelectorAll('[data-u]')];
  boxes().forEach(b => b.onchange = () => { b.checked ? N.to.add(+b.dataset.u) : N.to.delete(+b.dataset.u); });
  main.querySelectorAll('[data-sel]').forEach(c => c.onclick = () => {
    boxes().forEach(b => { const u = r.rows.find(x => x.id === +b.dataset.u); b.checked = c.dataset.sel === 'all' || (c.dataset.sel === 'app' && u.has_app); b.onchange(); });
  });
  const att = (data, name) => { N.file = data; N.fileName = name; $('#natt').innerHTML = data ? `${ic('check', 'sm')} ${esc(name)} <a href="#" id="nrm">remove</a>` : ''; if ($('#nrm')) $('#nrm').onclick = e => { e.preventDefault(); att('', ''); }; };
  $('#npic').onchange = async e => { const f = e.target.files[0]; e.target.value = ''; if (!f) return; try { att(await shrinkPhoto(f, 1600, 0.82), f.name || 'photo.jpg'); } catch (x) { toast('This photo could not be read'); } };
  $('#nfile').onchange = e => {
    const f = e.target.files[0]; e.target.value = ''; if (!f) return;
    if (f.size > 8 * 1048576) return toast('The file is too big (up to 8 MB)');
    const fr = new FileReader(); fr.onload = () => att(String(fr.result), f.name); fr.readAsDataURL(f);
  };
  $('#nsend').onclick = async () => {
    if (!N.to.size) return toast('Choose who gets it');
    const btn = $('#nsend'); busy(btn, true, 'Sending…');
    try {
      const x = await post('note_send', { to: [...N.to], title: $('#nt').value, body: $('#nb').value, file: N.file, file_name: N.fileName });
      toast('Sent to ' + x.to + (x.to === 1 ? ' person' : ' people'));
      stack.pop(); backing = true; go('#/notes');
    } catch (e) { toast(e.message); busy(btn, false); }
  };
};

// ---- calculator: keypad with GST, and (Premium) "Check a photo" — the AI reads the lines, the shop's website does the sums
// app 1.31: 🧮 on price / amount fields — work the price out (390−30%+18% = 322.14, each % on the running total) and Apply it
function calcPop(inp) {
  if ($('#cpop')) $('#cpop').remove();
  let expr = String(inp.value || '').trim();
  const el = document.createElement('div');
  el.id = 'cpop'; el.className = 'cpop';
  const keys = ['C', '⌫', '%', '÷', '7', '8', '9', '×', '4', '5', '6', '−', '1', '2', '3', '+', '00', '0', '.', '='];
  el.innerHTML = `<div class="cpop-card" role="dialog" aria-label="Calculator">
    <div class="cpop-h"><b>${ic('calc')}${esc(inp.closest('label') && inp.closest('label').querySelector('span') ? inp.closest('label').querySelector('span').textContent : 'Calculator')}</b>
      <button class="icon-btn" data-x aria-label="Close">${ic('x')}</button></div>
    <div class="calc-screen"><div class="calc-expr" id="cpx"></div><div class="calc-val" id="cpv">0</div></div>
    <div class="calc-gst">${['−10%', '−20%', '−30%', '+5%', '+12%', '+18%', '+28%'].map(g => `<button class="chip" data-c="${g}">${g}</button>`).join('')}</div>
    <div class="calc-keys">${keys.map(k => `<button class="ck ${/[÷×−+=]/.test(k) ? 'op' : ''} ${k === '=' ? 'eq' : ''}" data-k="${k}">${k}</button>`).join('')}</div>
    <button class="btn cpop-apply" data-apply>${ic('check')}<span>Apply</span></button>
    <p class="small muted" style="margin:6px 0 0;text-align:center">Example: 390 − 30% + 18% = 322.14 · each % is on the amount so far</p></div>`;
  document.body.appendChild(el);
  const val = () => (expr ? calcEval(expr) : NaN);
  const show = () => {
    const v = val();
    $('#cpx', el).textContent = expr || ' ';
    $('#cpv', el).textContent = Number.isNaN(v) ? '…' : '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    $('[data-apply] span', el).textContent = Number.isNaN(v) ? 'Apply' : 'Apply ₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    $('[data-apply]', el).disabled = Number.isNaN(v) || v < 0;
  };
  el.querySelectorAll('[data-k]').forEach(b => b.onclick = () => {
    const k = b.dataset.k;
    if (k === 'C') expr = '';
    else if (k === '⌫') expr = expr.slice(0, -1);
    else if (k === '=') { const v = val(); if (!Number.isNaN(v)) expr = String(v); }
    else if (/[÷×−+]/.test(k) && /[÷×−+]$/.test(expr)) expr = expr.slice(0, -1) + k;
    else expr += k;
    show();
  });
  el.querySelectorAll('[data-c]').forEach(b => b.onclick = () => { if (expr && !/[÷×−+]$/.test(expr)) { expr += b.dataset.c; show(); } });
  el.onclick = e => { if (e.target === el) el.remove(); };
  $('[data-x]', el).onclick = () => el.remove();
  $('[data-apply]', el).onclick = () => {
    const v = val(); if (Number.isNaN(v) || v < 0) return;
    inp.value = String(v);
    inp.dispatchEvent(new Event('input', { bubbles: true })); inp.dispatchEvent(new Event('change', { bubbles: true }));
    el.remove(); toast('Applied ₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 }));
  };
  show();
}
function calcFields(root) {   // inputs marked data-calc get a 🧮 button inside the box
  (root || document).querySelectorAll('input[data-calc]:not([data-calcd])').forEach(inp => {
    inp.dataset.calcd = '1';
    const w = document.createElement('span'); w.className = 'calcwrap';
    inp.parentNode.insertBefore(w, inp); w.appendChild(inp);
    const b = document.createElement('button'); b.type = 'button'; b.className = 'calcbtn'; b.setAttribute('aria-label', 'Calculator'); b.innerHTML = ic('calc');
    b.onclick = e => { e.preventDefault(); e.stopPropagation(); calcPop(inp); };
    w.appendChild(b);
  });
}
new MutationObserver(() => { if (document.querySelector('input[data-calc]:not([data-calcd])')) calcFields(); }).observe(document.body, { childList: true, subtree: true });
let calcState = { expr: '', hist: store.get('calcHist', []) };
function calcEval(s) {   // + − × ÷ and % (of the number before), no eval()
  const t = String(s).replace(/×/g, '*').replace(/÷/g, '/').replace(/−/g, '-').replace(/,/g, '').match(/\d+(?:\.\d+)?%?|[-+*/()]/g) || [];
  let i = 0;
  const num = () => { let x = t[i++]; if (x === '-') return -num(); if (x === '(') { const v = sum(); i++; return v; } return x && x.endsWith('%') ? parseFloat(x) / 100 : parseFloat(x); };
  const prod = () => { let v = num(); while (t[i] === '*' || t[i] === '/') { const o = t[i++], w = num(); v = o === '*' ? v * w : v / w; } return v; };
  const sum = () => {
    let v = prod();
    while (t[i] === '+' || t[i] === '-') { const o = t[i++]; const pct = t[i] && t[i].endsWith('%') && !/[*/]/.test(t[i + 1] || ''); let w = prod(); if (pct) w = v * w; v = o === '+' ? v + w : v - w; }
    return v;
  };
  const v = sum();
  return Number.isFinite(v) ? Math.round(v * 100) / 100 : NaN;
}
function calcOpen() {
  const aiOn = !!(S() && S().ai && S().ai.calc);
  const card = sheet(`<h3>${ic('calc')}Calculator</h3>
    <div class="calc-screen"><div class="calc-expr" id="cx"></div><div class="calc-val" id="cv">0</div></div>
    <div class="calc-gst">${[5, 12, 18, 28].map(g => `<button class="chip" data-g="${g}">+${g}%</button>`).join('')}${[5, 12, 18, 28].map(g => `<button class="chip" data-g="-${g}">−${g}%</button>`).join('')}</div>
    <div class="calc-keys">${['C', '⌫', '%', '÷', '7', '8', '9', '×', '4', '5', '6', '−', '1', '2', '3', '+', '00', '0', '.', '='].map(k => `<button class="ck ${/[÷×−+=]/.test(k) ? 'op' : ''} ${k === '=' ? 'eq' : ''}" data-k="${k}">${k}</button>`).join('')}</div>
    ${aiOn ? `<div class="btns" style="margin-top:10px"><label class="btn light">${ic('camera')}Check a photo<input type="file" accept="image/*" capture="environment" hidden data-cp></label>
      <label class="btn light">${ic('image')}From gallery<input type="file" accept="image/*" hidden data-cp></label></div>
      <p class="small muted" style="margin:6px 0 0">A photo of a hand-written bill or sum: every line and the total are checked — ✓ correct or ✗ wrong.</p>` : ''}
    <div id="chist" class="calc-hist"></div>
    ${nativeHas('calcPin') && window.BilloraNative.calcPinOk() ? `<button type="button" class="btn light" id="cpin" style="margin-top:10px">${ic('plus')}Put the calculator on the home screen</button>` : ''}`, c => c.classList.add('calc-sheet'));
  if ($('#cpin', card)) $('#cpin', card).onclick = () => window.BilloraNative.calcPin();   // app 1.69.2: CalcWidget.java
  const show = () => {
    const v = calcState.expr ? calcEval(calcState.expr) : 0;
    $('#cx', card).textContent = calcState.expr || ' ';
    $('#cv', card).textContent = Number.isNaN(v) ? '…' : '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    $('#chist', card).innerHTML = calcState.hist.slice(0, 5).map(h => `<button class="row" data-h="${esc(h.v)}"><span class="grow small muted">${esc(h.e)}</span><b class="num">= ${esc(h.v)}</b></button>`).join('');
    card.querySelectorAll('[data-h]').forEach(b => b.onclick = () => { calcState.expr = b.dataset.h; show(); });
  };
  const keep = (e, v) => { calcState.hist.unshift({ e, v: String(v) }); calcState.hist = calcState.hist.slice(0, 10); store.set('calcHist', calcState.hist); };
  card.querySelectorAll('[data-k]').forEach(b => b.onclick = () => {
    const k = b.dataset.k, e = calcState.expr;
    if (k === 'C') calcState.expr = '';
    else if (k === '⌫') calcState.expr = e.slice(0, -1);
    else if (k === '=') { const v = calcEval(e); if (!Number.isNaN(v) && e) { keep(e, v); calcState.expr = String(v); } }
    else if (/[÷×−+]/.test(k) && /[÷×−+]$/.test(e)) calcState.expr = e.slice(0, -1) + k;   // change the sign just typed
    else calcState.expr = e + k;
    show();
  });
  card.querySelectorAll('[data-g]').forEach(b => b.onclick = () => {   // +18% adds GST; −18% takes the GST out of an amount that includes it
    const v = calcEval(calcState.expr || '0'), g = +b.dataset.g;
    if (Number.isNaN(v)) return;
    const r = g > 0 ? Math.round(v * (1 + g / 100) * 100) / 100 : Math.round(v / (1 - g / 100) * 100) / 100;
    keep(`${v} ${g > 0 ? '+' : '−'} GST ${Math.abs(g)}%`, r);
    toast(g > 0 ? `GST ${g}% = ₹${Math.round((r - v) * 100) / 100}` : `Without GST · GST was ₹${Math.round((v - r) * 100) / 100}`);
    calcState.expr = String(r); show();
  });
  card.querySelectorAll('[data-cp]').forEach(inp => inp.onchange = async () => {
    const f = inp.files[0]; inp.value = '';
    if (!f) return;
    let photo;
    try { photo = await shrinkPhoto(f, 2000, 0.85); } catch (e) { return toast('This photo could not be read'); }
    await closeSheet();
    const ov = document.createElement('div');
    ov.className = 'scanning';
    ov.innerHTML = `<div class="scan-orb"></div><div class="scan-text"><b>Checking the sums…</b><span>Every line and the total</span></div>`;
    document.body.appendChild(ov);
    try { const r = await post('calc_check', { photo }); ov.remove(); calcResult(r, photo); }
    catch (e) { ov.remove(); toast(e.message); }
  });
  show();
}
function calcResult(r, photo) {
  const money = n => n === null || n === undefined ? '—' : '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
  const bad = r.lines.filter(l => !l.ok).length + (r.total.ok ? 0 : 1);
  sheet(`<h3>${r.all_ok ? ic('check') + 'All correct' : ic('alert') + bad + ' mistake' + (bad === 1 ? '' : 's') + ' found'}</h3>
    <div class="list calc-res" style="box-shadow:none;margin:0">${r.lines.map(l => `<div class="row ${l.ok ? '' : 'wrong'}"><span class="grow">
        <div class="t">${esc(l.text || (l.kind === 'subtotal' ? 'Subtotal' : l.kind === 'balance' ? 'Balance' : 'Line'))}${l.kind === 'received' ? ' <span class="small muted">(received)</span>' : l.minus ? ' <span class="small muted">(less)</span>' : ''}</div>
        <div class="d">${l.qty !== null && l.rate !== null ? `${qty(l.qty)} × ${money(l.rate)} = ${money(l.right)}` : ''}${l.written !== null ? ` · written ${money(l.written)}` : ''}</div>
        ${l.ok ? '' : `<div class="d due">Should be ${money(l.right)}</div>`}</span><span class="${l.ok ? 'adv' : 'due'}">${ic(l.ok ? 'check' : 'x')}</span></div>`).join('')}
      <div class="row ${r.total.ok ? '' : 'wrong'}"><span class="grow"><div class="t"><b>${r.total.balance ? 'Balance' : 'Total'}</b></div>
        <div class="d">Worked out ${money(r.total.right)}${r.total.written !== null ? ` · written ${money(r.total.written)}` : ''}</div>
        ${r.total.ok ? '' : `<div class="d due"><b>Should be ${money(r.total.right)}</b></div>`}</span><span class="${r.total.ok ? 'adv' : 'due'}">${ic(r.total.ok ? 'check' : 'x')}</span></div></div>
    ${r.problem ? `<p class="small muted">${esc(r.problem)}</p>` : ''}
    <img src="${photo}" class="calc-photo" alt="">
    <div class="btns"><button class="btn light" id="cagain">${ic('calc')}Calculator</button><button class="btn" data-close>Done</button></div>`,
    c => { $('#cagain', c).onclick = async () => { calcState.expr = String(r.total.right); await closeSheet(); calcOpen(); }; });
}

// ---- in-app update: a new version on the download place → "What's new" + Update (Android asks to install it)
let upd = null;   // {version, url, notes, state}
const verNewer = (a, b) => { const x = String(a).split('.').map(Number), y = String(b).split('.').map(Number); for (let i = 0; i < 3; i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0); } return false; };
// app 1.28.5: a red dot on "Check for update" while a newer version is waiting
const updReady = () => { const v = store.get('updAvail', ''); return !!v && verNewer(v, APP_VERSION); };
const updDot = () => { const b = document.getElementById('updchk'); if (b) b.classList.toggle('has', updReady()); updPaint(); };
async function checkUpdate(show) {
  if (!S() || !S().token) return;
  try {
    const r = await api('app_latest', show ? { fresh: 1 } : undefined);
    if (!r.version || !verNewer(r.version, APP_VERSION)) { store.set('updAvail', ''); store.set('updInfo', null); updDot(); if (show) toast('You have the newest version (' + APP_VERSION + ')'); return; }
    store.set('updAvail', r.version);
    upd = { version: r.version, url: r.url, notes: r.notes || [], size: r.size, state: upd && upd.version === r.version ? upd.state : '' };
    store.set('updInfo', upd); updDot();
    if (show || store.get('updSeen', '') !== r.version + ymd(new Date())) { store.set('updSeen', r.version + ymd(new Date())); updateSheet(); }
  } catch (e) {
    if (!show) return;
    if (!upd) upd = store.get('updInfo', null);   // no internet: a version already on the phone can still be installed
    if (updStage() === 100) updateSheet(); else toast(e.message);
  }
}
// app 1.50: -1 not on the phone, 0–99 downloading, 100 downloaded (kept until it is installed, also when the app is closed)
function updStage() {
  const v = store.get('updAvail', '');
  if (!v || !verNewer(v, APP_VERSION) || !nativeHas('updateState')) return -1;
  try { return window.BilloraNative.updateState(v); } catch (e) { return -1; }
}
// the Update button of the sheet, of the message and of Settings: Update now → Downloading… 42% with a bar → Install
function updPaint() {
  const p = updStage(), down = p >= 0 && p < 100;
  const set = (b, icon, label) => {
    if (!b) return;
    const key = down ? 'down' : p === 100 ? 'ready' : 'new';
    if (b.dataset.stage !== key) { b.dataset.stage = key; b.classList.toggle('updown', down); b.innerHTML = `${ic(icon)}<span class="updtx"></span><i class="rdot" aria-label="New version"></i><i class="updfill"></i>`; }
    const tx = b.querySelector('.updtx'); if (tx.textContent !== label) tx.textContent = label;
    b.querySelector('.updfill').style.width = `calc((100% - 24px) * ${down ? p / 100 : 0})`;
  };
  const label = first => down ? uiT('Downloading… {p}%', { p }) : p === 100 ? uiT('Install') : uiT(first), icon = first => p >= 0 ? 'download' : first;
  const go = document.getElementById('updgo'), st = document.getElementById('updst');
  set(go, icon('refresh'), label('Update now')); if (go) go.disabled = down;
  set(document.getElementById('nupd'), icon('refresh'), label('Update the app'));
  set(document.getElementById('updchk'), icon('refresh'), p === 100 ? uiT('Install {v}', { v: store.get('updAvail', '') }) : label('Check for update'));
  const line = down ? uiT('You can close this and go on working.') : p === 100 ? uiT('Downloaded. Install it now or later — your shops and data stay as they are.') : '';
  if (st && !(upd && upd.state === 'perm') && st.textContent !== line) st.textContent = line;
}
let updTimer = 0;
function updWatch() {   // while it downloads: the buttons follow, wherever they are
  clearInterval(updTimer);
  updTimer = setInterval(() => {
    const p = updStage(); updPaint();
    if (p >= 0 && p < 100) return;
    clearInterval(updTimer); updTimer = 0;
    if (p === 100 && ($('#sheet').hidden || !document.getElementById('updgo'))) toast('New version downloaded — tap Install in Settings');
  }, 400);
}
function updateSheet() {
  if (!upd) return;
  const card = sheet(`<h3>${ic('refresh')}Billora ${esc(upd.version)} is ready</h3>
    <p class="small muted" style="margin:-6px 0 8px">You have ${APP_VERSION}${upd.size ? ' · download ' + (upd.size / 1048576).toFixed(1) + ' MB' : ''}</p>
    ${upd.notes.length ? `<div class="card" style="box-shadow:none;border:1px solid var(--line)"><b>What's new</b><ul class="upd-notes">${upd.notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul></div>` : ''}
    <div id="updst" class="small muted" style="margin:8px 0" aria-live="polite"></div>
    <div class="btns"><button class="btn" id="updgo">${ic('refresh')}Update now</button><button class="btn light" data-close>Later</button></div>`);
  updPaint();
  $('#updgo', card).onclick = () => {
    const N = window.BilloraNative, p = updStage();
    if (p === 100) { N.installDownloaded(upd.version); return; }   // Android asks once more, then installs
    if (nativeHas('fetchUpdate')) { if (p < 0) N.fetchUpdate(upd.url, upd.version); updPaint(); updWatch(); return; }
    window.open(upd.url, '_system');
    $('#updst', card).innerHTML = '<b>Downloading in your browser.</b> When it finishes, tap the downloaded file and then <b>Update</b>. Your shops and data stay as they are.';
  };
}
window.updateEvent = ev => {
  const st = document.getElementById('updst');
  if (ev.type === 'permission') {
    if (upd) upd.state = 'perm';
    if (st) st.innerHTML = '<b>One time only:</b> turn on “Allow from this source” for Billora, then come back — the install starts by itself.';
  }
  if (ev.type === 'ready') { if (upd) upd.state = ''; if (st) st.innerHTML = 'Tap <b>Update</b> on the next screen. Your shops and data stay as they are.'; }
  if (ev.type === 'error') { if (upd) upd.state = ''; clearInterval(updTimer); updTimer = 0; updPaint(); toast(ev.message || 'The update failed — try again'); }
};
window.appResumed = () => {
  payinCheck(); bankCheck();
  if (S() && isRoute()) { rcqSync(); rcqBadge(); }   // app 1.47: offline items and GPS points upload when the app comes back
  const N = window.BilloraNative;
  if (upd && upd.state === 'perm' && N && N.canInstallApps && N.canInstallApps()) { upd.state = ''; N.installDownloaded(upd.version); }
  else if (updStage() >= 0) { updPaint(); if (updStage() < 100 && !updTimer) updWatch(); }
  notesPoll();
};

// ---- review: "Rate Billora" (Settings, and asked once after a few days) → the provider approves it for the website
function reviewSheet() {
  let stars = 0;
  const card = sheet(`<h3>${ic('star')}Rate Billora</h3><p class="small muted" style="margin:-6px 0 10px">How is the app for your shop? Your words may be shown on our website (with your name and shop).</p>
    <div class="stars" id="rst">${[1, 2, 3, 4, 5].map(i => `<button data-s="${i}" aria-label="${i} star${i > 1 ? 's' : ''}">★</button>`).join('')}</div>
    <label class="field"><span>Your words (optional)</span><textarea id="rcm" rows="4" maxlength="1000" placeholder="What do you like? What should we make better?"></textarea></label>
    <label class="field"><span>Town / city (optional)</span><input id="rcity" maxlength="80"></label>
    <button class="btn" id="rsend">${ic('send')}Send</button>`);
  const paint = () => card.querySelectorAll('[data-s]').forEach(b => b.classList.toggle('on', +b.dataset.s <= stars));
  card.querySelectorAll('[data-s]').forEach(b => b.onclick = () => { stars = +b.dataset.s; paint(); });
  $('#rsend', card).onclick = async () => {
    if (!stars) return toast('Tap the stars first');
    const btn = $('#rsend', card); busy(btn, true, 'Sending…');
    try { await post('review_send', { rating: stars, comment: $('#rcm', card).value, city: $('#rcity', card).value, version: APP_VERSION }); store.set('reviewDone', 1); await closeSheet(); toast('Thank you! 🙏'); }
    catch (e) { toast(e.message); busy(btn, false); }
  };
}
function maybeAskReview() {
  const first = store.get('firstUse', 0);
  if (!first) return store.set('firstUse', Date.now());
  if (store.get('reviewDone', 0) || store.get('reviewAsked', 0) || Date.now() - first < 5 * 86400000) return;
  store.set('reviewAsked', 1);
  const card = sheet(`<h3>Enjoying Billora?</h3><p class="small muted">A short rating helps other shops find us. It takes a minute.</p>
    <div class="btns"><button class="btn" id="rnow">${ic('star')}Rate now</button><button class="btn light" data-close>Later</button></div>`);
  $('#rnow', card).onclick = async () => { await closeSheet(); reviewSheet(); };
}

// ---- the period of the figures: Home (tap the period line) and Reports (one tap on a chip)
const periodPick = p => { if (p === 'custom') return customPeriod(); dashPeriod = { p, from: '', to: '' }; dashRerun(); };
const periodChips = (from, to) => `<div class="pchips">${chipGroup('dper', DASH_PERIODS, dashPeriod.p)}<p class="small muted">${from === to ? dmy(from) : dmy(from) + ' – ' + dmy(to)}</p></div>`;
const periodWire = main => { const el = $('.pchips', main); if (!el) return; wireChips(el, (k, v) => periodPick(v)); chipsShow(el); };
function filterSheet() {
  const was = dashPeriod, hint = p => { if (p === 'custom') return was.p === 'custom' && was.from ? dmy(was.from) + ' – ' + dmy(was.to) : 'Choose the dates'; dashPeriod = { p, from: '', to: '' }; const [f, t] = dashRange(); dashPeriod = was; return f === t ? dmy(f) : dmy(f) + ' – ' + dmy(t); };
  radioSheet('Report duration', DASH_PERIODS.map(([k, l]) => [k, l, hint(k)]), dashPeriod.p, periodPick);
}

/** Called by the Android back button. true = handled here; false = leave the app. */
window.appBack = function () {
  if (window.askCancel) { window.askCancel(); return true; }   // app 1.64: our own question box closes first
  if (window.pickCancel) { window.pickCancel(); return true; }   // app 1.67: a list to choose from
  if (document.getElementById('lockScr')) return false;   // app 1.29: locked — back leaves the app
  if (tour) { tourStop(); return true; }   // app 1.59: a lesson stops first
  if ($('#find')) { findClose(); return true; }   // app 1.64
  if ($('#drawer')) { menuClose(); return true; }   // app 1.63
  if (window.photoCropCancel) { window.photoCropCancel(); return true; }
  if ($('.pview')) { $('.pview').remove(); return true; }   // app 1.54: a photo seen big closes before its sheet
  if ($('#vmode') && window.voiceClose) { window.voiceClose(); return true; }   // the voice screen closes first
  if ($('#cpop')) { $('#cpop').remove(); return true; }   // app 1.31: the field calculator closes before its sheet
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
// ---- app 1.30: profile photo, barcode scan, Bluetooth printer (ESC/POS), UPI collect, barcode labels, shortcut "scan"
const avatarHtml = u => u && u.photo && /^data:image\//.test(u.photo) ? `<img src="${u.photo}" alt="">` : `<span>${esc(((u && (u.name || u.username)) || '?').trim().charAt(0).toUpperCase())}</span>`;
/** Google's barcode scanner (its own camera screen) → the code, or null. */
function scanCode() {
  return new Promise(res => {
    if (!nativeHas('scanCode')) { toast('Update the Billora app to scan barcodes'); return res(null); }
    window.scanResult = r => { window.scanResult = null; if (r && r.ok && r.code) res(r.code); else { if (r && r.msg) toast('Scanner: ' + r.msg); res(null); } };
    window.BilloraNative.scanCode();
  });
}
// ---- app 1.55: serial numbers by scanner, photo or gallery — New / Edit product, bill lines, purchase lines
/** The phone itself reads the barcodes and the print on a photo (no internet, no AI): {codes, text}. */
function readLabel(dataUrl) {
  return new Promise((res, rej) => {
    if (!nativeHas('readLabel')) return rej(new Error('Update the Billora app to read photos'));
    const end = (f, v) => { clearTimeout(t); window.labelRead = null; f(v); };
    const t = setTimeout(() => end(rej, new Error('The photo took too long to read — try again')), 30000);
    window.labelRead = r => r.ok ? end(res, r) : end(rej, new Error(r.msg || 'The photo could not be read'));
    window.BilloraNative.readLabel(dataUrl.split(',')[1]);
  });
}
function snBoxHtml(value, title = 'Serial numbers — one per line') {
  return `<div class="snbox"><label class="field"><span>${title} <b class="snc"></b></span><textarea name="serials" rows="3" autocapitalize="characters" autocomplete="off" data-nofocus="1" placeholder="Scan, take a photo, or type">${esc(value || '')}</textarea></label>
    <div class="btns ico"><button type="button" class="btn light" data-snscan>${ic('scan')}Scan</button>
      <label class="btn light">${ic('camera')}Photo<input type="file" accept="image/*" capture="environment" hidden data-snph></label>
      <label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" multiple hidden data-snph></label></div>
    <div class="snmsg" hidden></div></div>`;
}
/**
 * Wires a serial box. o.need(): units on the line (0 = any number); o.known(): numbers of this product in stock — one of them in
 * a photo is taken at once; o.change(): after every change. The scanner opens again by itself until all units have a number.
 */
function snBoxWire(card, o = {}) {
  const box = $('.snbox', card), ta = $('textarea', box), msg = $('.snmsg', box), need = () => Math.ceil((o.need && o.need()) || 0);
  const list = () => snSplit(ta.value);
  const count = () => { const n = list().length, m = need(), c = $('.snc', box); c.textContent = m ? n + ' / ' + m : n ? String(n) : ''; c.classList.toggle('due', m > 0 && n !== m); o.change && o.change(list()); };
  const add = xs => {
    const cur = list(), have = new Set(cur.map(x => x.toUpperCase())), fresh = xs.filter(x => !have.has(x.toUpperCase()));
    ta.value = [...cur, ...fresh].join('\n'); count();
    toast(fresh.length ? 'Added ' + fresh.join(', ') : xs[0] + ' is already in the list');
    return fresh.length;
  };
  const choose = xs => {   // not clear which one it is: the person taps it
    msg.hidden = false; msg.innerHTML = `<div class="small muted">Which is the serial number? Tap it</div><div class="chips snpick">${xs.map(x => `<button type="button" class="chip" data-x="${esc(x)}">${esc(x)}</button>`).join('')}</div>`;
    msg.querySelectorAll('[data-x]').forEach(b => b.onclick = () => { add([b.dataset.x]); b.remove(); if (!$('[data-x]', msg)) msg.hidden = true; });
  };
  /** Mobile phone shop: IMEI numbers from a photo, ticked when the check digit is right — added only after "Add". */
  const confirmImei = (ok, check) => {
    const have = new Set(list().map(x => x.toUpperCase()));
    const row = (x, on, note) => `<label class="imrow"><input type="checkbox" value="${esc(x)}"${on && !have.has(x) ? ' checked' : ''}${have.has(x) ? ' disabled' : ''}><span class="num">${esc(x)}</span>${have.has(x) ? '<small class="muted">already in the list</small>' : note ? `<small class="due">${note}</small>` : ''}</label>`;
    msg.hidden = false;
    msg.innerHTML = `<div class="imeis"><b>IMEI numbers in the photo</b><div class="small muted">Check them with the phone or the box, then add.</div>
      ${ok.map(x => row(x, true, '')).join('')}${check.map(x => row(x, false, 'a digit may be misread — compare it')).join('')}
      <div class="btns"><button type="button" class="btn sm" data-imadd>${ic('check')}Add ticked</button><button type="button" class="btn light sm" data-imno>Cancel</button></div></div>`;
    $('[data-imadd]', msg).onclick = () => { const xs = [...msg.querySelectorAll('input:checked:not(:disabled)')].map(i => i.value); msg.hidden = true; msg.innerHTML = ''; if (xs.length) add(xs); };
    $('[data-imno]', msg).onclick = () => { msg.hidden = true; msg.innerHTML = ''; };
  };
  /** → true when a number was taken without asking. */
  const take = (codes, text) => {
    const f = snFind(codes, text), all = [...f.sure, ...f.maybe], up = new Map((o.known ? o.known() : []).map(x => [x.toUpperCase(), x]));
    const hit = all.filter(x => up.has(x.toUpperCase())).map(x => up.get(x.toUpperCase()));
    if (hit.length) { add(hit); return true; }
    if (f.sure.length === 1) { add(f.sure); return true; }
    if (all.length) choose(all);
    return false;
  };
  $('[data-snscan]', box).onclick = async () => {
    msg.hidden = true;
    for (;;) {
      const code = await scanCode(); if (!code || !ta.isConnected) return;
      if (!take([code], [])) { if (msg.hidden) toast('No serial number in this code'); return; }
      if (need() && list().length >= need()) return;
      await new Promise(ok => setTimeout(ok, 700));   // time to see what was added; the phone's back button ends it
    }
  };
  box.querySelectorAll('[data-snph]').forEach(inp => inp.onchange = async () => {
    const files = [...inp.files]; inp.value = ''; if (!files.length) return;
    const lbl = inp.closest('label'), ask = [], bad = []; lbl.classList.add('busy');
    msg.hidden = false; msg.innerHTML = '<span class="spin sm"></span> Reading the photo…';
    if (S().shop && S().shop.imei) {   // app 1.74, mobile phone shop: the IMEI numbers in the photos, added only after the person confirms them
      const ok = [], check = [];
      for (const f of files) {
        try { const r = await readLabel(await shrinkPhoto(f, 2400, 0.9)), x = imeiFind(r.codes || [], r.text || []); ok.push(...x.ok); check.push(...x.check); if (!x.ok.length && !x.check.length) bad.push('No IMEI number found. Take the photo of the box label or the phone\'s "About phone" screen, closer and in good light, or type the number.'); }
        catch (e) { bad.push(e.message === 'bad image' ? 'This photo could not be read' : e.message); }
      }
      lbl.classList.remove('busy'); msg.innerHTML = '';
      const good = [...new Set(ok)], maybe = [...new Set(check)].filter(x => !good.includes(x));
      if (good.length || maybe.length) return confirmImei(good, maybe);
      msg.innerHTML = `<div class="small due">${files.length > 1 ? bad.length + ' of ' + files.length + ' photos: ' : ''}${esc(bad[0] || 'No IMEI number found')}</div>`;
      return;
    }
    for (const f of files) {
      try {
        const r = await readLabel(await shrinkPhoto(f, 2400, 0.9));
        msg.innerHTML = '';
        if (!take(r.codes || [], r.text || [])) { const c = [...msg.querySelectorAll('[data-x]')].map(b => b.dataset.x); if (c.length) ask.push(...c); else bad.push('No serial number found. Take the photo closer and in good light, or type the number.'); }
      } catch (e) { bad.push(e.message === 'bad image' ? 'This photo could not be read' : e.message); }
    }
    lbl.classList.remove('busy');
    msg.hidden = true; msg.innerHTML = '';
    if (ask.length) choose(snSplit(ask.join('\n')));
    if (bad.length) { msg.hidden = false; msg.insertAdjacentHTML('beforeend', `<div class="small due">${files.length > 1 ? bad.length + ' of ' + files.length + ' photos: ' : ''}${esc(bad[0])}</div>`); }
  });
  ta.addEventListener('input', count); count();
  return { add, list, count };
}
/** Numbers to tap under a serial box; used: numbers already on other lines. */
function snChips(el, rows, sb, used, none) {
  const up = new Set(used.map(x => x.toUpperCase()));
  const free = rows.filter(x => !up.has(String(x).toUpperCase()));
  el.innerHTML = free.length ? free.map(x => `<button type="button" class="chip" data-sn="${esc(x)}">${esc(x)}</button>`).join('') : none ? `<span class="small muted">${none}</span>` : '';
  el.querySelectorAll('[data-sn]').forEach(b => b.onclick = () => sb.add([b.dataset.sn]));
  const mark = () => { const on = new Set(sb.list().map(x => x.toUpperCase())); el.querySelectorAll('[data-sn]').forEach(b => { b.hidden = on.has(b.dataset.sn.toUpperCase()); }); };
  mark(); return mark;
}
/**
 * Asked right after a product with serial numbers is put on a bill (mode 'sale') or a purchase ('buy'): which units?
 * Changes line l; more numbers than units raise the quantity. → false when the person went back (don't ask for the next one).
 */
function askSerials(l, mode, used = []) {
  return new Promise(res => {
    const units = () => Math.max(0, l.qty + (l.free || 0));
    const card = sheet(`<h3>Which serial number?</h3><p class="small muted" style="margin:-8px 0 12px">${esc(l.name)} · ${qty(units())} ${mode === 'sale' ? 'going out on this bill' : 'coming in on this purchase'}</p>
      <form>${snBoxHtml(l.serials)}<div class="small muted snhead" hidden>${mode === 'sale' ? 'In stock — tap to add' : 'Added on the product — tap the ones on this purchase'}</div><div class="chips snpick" data-known></div>
      <p class="small muted snq" hidden></p><button class="btn" type="submit">OK</button><button class="btn light" type="button" data-later style="margin-top:8px">Add later</button></form>`);
    let known = [], mark = null, closed = false;
    const qn = $('.snq', card);
    const sb = snBoxWire(card, { need: units, known: () => known, change: L => { mark && mark(); qn.hidden = !(L.length > units()); if (!qn.hidden) qn.textContent = `Quantity becomes ${L.length + (units() - l.qty) - (l.free || 0)}`; } });
    api(mode === 'sale' ? 'serials' : 'item_serials', { item_id: l.item_id }).then(r => {
      known = mode === 'sale' ? r.rows : r.rows.filter(x => x.free).map(x => x.sn);
      $('.snhead', card).hidden = !known.length;
      mark = snChips($('[data-known]', card), known, sb, used, mode === 'sale' ? 'None in stock — scan or type the number.' : '');
    }).catch(() => {});
    const back = () => { if (!closed) { closed = true; res(false); } };
    addEventListener('popstate', back, { once: true });
    const finish = async save => {
      if (closed) return; closed = true; removeEventListener('popstate', back);
      if (save) { const L = sb.list(); if (L.length > units()) l.qty = L.length - (l.free || 0); l.serial = true; l.serials = L.join('\n'); }
      await closeSheet(); res(true);
    };
    $('form', card).onsubmit = e => { e.preventDefault(); finish(true); };
    $('[data-later]', card).onclick = () => finish(false);
  });
}
const printer = () => store.get('printer', null);   // {name, addr, width: 32 (58 mm) | 48 (80 mm)}
const pm2 = v => (Math.round((+v || 0) * 100) / 100).toFixed(2);
function btReady() {
  return new Promise(res => {
    if (!nativeHas('btAllowed')) return res(false);
    if (window.BilloraNative.btAllowed()) return res(true);
    window.btState = ok => { window.btState = null; res(!!ok); };
    window.BilloraNative.askBt();
  });
}
async function pickPrinter() {
  if (!(await btReady())) return toast('Allow "Nearby devices" for Billora to use the printer');
  let r; try { r = JSON.parse(window.BilloraNative.printers()); } catch (e) { r = { ok: false }; }
  if (!r.ok) return toast(r.why === 'off' ? 'Turn on Bluetooth on the phone' : r.why === 'nobt' ? 'This phone has no Bluetooth' : 'Allow "Nearby devices" for Billora');
  if (!r.list.length) return toast('Pair the printer in the phone\'s Bluetooth settings first');
  const card = sheet(`<h3>${ic('print')}Choose printer</h3><p class="small muted" style="margin:-6px 0 8px">Paired in the phone's Bluetooth settings</p>
    <div class="list" style="box-shadow:none;margin:0">${r.list.map((p, i) => `<button class="row" data-p="${i}" style="padding-left:2px;padding-right:2px"><span class="grow"><div class="t">${esc(p.name)}</div><div class="d">${esc(p.addr)}</div></span>${printer() && printer().addr === p.addr ? ic('check') : ''}</button>`).join('')}</div>`);
  card.querySelectorAll('[data-p]').forEach(b => b.onclick = async () => {
    const p = r.list[+b.dataset.p];
    store.set('printer', { name: p.name, addr: p.addr, width: (printer() || store.get('paper', {})).width || 32 });
    await closeSheet(); toast('Printer: ' + p.name);
    if ((location.hash || '').startsWith('#/settings')) routes.settings(setSec);
  });
}
function printBytes(bytes) {
  return new Promise(async (res, rej) => {
    const p = printer(); if (!p) return rej(new Error('Choose the printer in Settings → Receipt printer'));
    if (!(await btReady())) return rej(new Error('Allow "Nearby devices" for Billora'));
    window.printDone = (ok, msg) => { window.printDone = null; ok ? res() : rej(new Error(msg || 'Printing failed')); };
    let bin = ''; for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    window.BilloraNative.printRaw(p.addr, btoa(bin));
  });
}
/** ESC/POS for 58 mm (32 letters) / 80 mm (48) thermal printers. Letters only (no ₹ / Tamil in the printer's font: "Rs."). */
function Esc(width) {
  const out = [], push = (...b) => { for (const x of b) out.push(x & 255); };
  const ascii = s => String(s ?? '').replace(/₹/g, 'Rs.').normalize('NFKD').replace(/[^\x20-\x7E]/g, '');
  const x = {
    align(a) { push(0x1B, 0x61, a === 'c' ? 1 : a === 'r' ? 2 : 0); return x; },
    bold(on) { push(0x1B, 0x45, on ? 1 : 0); return x; },
    size(n) { push(0x1D, 0x21, n === 2 ? 0x11 : 0); return x; },
    text(s) { for (const ch of ascii(s)) push(ch.charCodeAt(0)); push(0x0A); return x; },
    line(ch = '-') { return x.text(ch.repeat(width)); },
    lr(l, r) { l = ascii(l); r = ascii(r); if (l.length + r.length + 1 > width) { x.text(l); return x.text(' '.repeat(Math.max(0, width - r.length)) + r); } return x.text(l + ' '.repeat(width - l.length - r.length) + r); },
    qr(data) {
      const d = [...ascii(data)].map(c => c.charCodeAt(0)), n = d.length + 3;
      push(0x1D, 0x28, 0x6B, 4, 0, 0x31, 0x41, 0x32, 0); push(0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x43, width > 40 ? 7 : 6);
      push(0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x45, 0x31); push(0x1D, 0x28, 0x6B, n & 255, n >> 8, 0x31, 0x50, 0x30, ...d);
      push(0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x51, 0x30); push(0x0A); return x;
    },
    barcode(code) {
      const c = ascii(code); push(0x1D, 0x48, 2, 0x1D, 0x68, 72, 0x1D, 0x77, width > 40 ? 3 : 2);
      if (/^\d{13}$/.test(c)) push(0x1D, 0x6B, 67, 13, ...[...c].map(v => v.charCodeAt(0)));             // EAN-13
      else { const d = [0x7B, 0x42, ...[...c].map(v => v.charCodeAt(0))]; push(0x1D, 0x6B, 73, d.length, ...d); }   // Code 128
      push(0x0A); return x;
    },
    feed(n = 3) { push(0x1B, 0x64, n); return x; },
    cut() { push(0x1D, 0x56, 0x42, 0); return x; },
    bytes() { return Uint8Array.from(out); },
  };
  push(0x1B, 0x40);
  return x;
}
async function printBill(id, btn) {
  if (!printer()) { toast('Choose your Bluetooth printer'); return pickPrinter(); }
  busy(btn, true, 'Printing…');
  try {
    const r = await api('bill', { id, shop: 1 }), b = r.bill, sh = r.shop || {}, W = printer().width || 32, e = Esc(W), gst = b.type === 'gst';
    e.align('c').bold(true).size(2).text(sh.name || S().shop.name).size(0).bold(false);
    if (sh.address) e.text(sh.address);
    if (sh.phone) e.text('Ph: ' + sh.phone);
    if (gst && sh.gstin) e.text('GSTIN: ' + sh.gstin);
    e.align('l').line().lr((gst ? 'Tax invoice ' : 'Bill ') + b.no, dmy(b.date)).text('Customer: ' + b.customer);
    if (b.phone) e.text('Ph: ' + b.phone);
    e.line();
    r.lines.forEach(l => { e.text(l.name); e.lr('  ' + qty(l.qty) + ' x ' + pm2(l.rate) + (l.disc ? ' -' + pm2(l.disc) : ''), pm2(l.amount)); });
    e.line();
    if (b.discount) e.lr('Discount', '-' + pm2(b.discount));
    if (gst) { if (b.igst) e.lr('IGST', pm2(b.igst)); else { e.lr('CGST', pm2(b.cgst)); e.lr('SGST', pm2(b.sgst)); } }
    if (Math.abs(b.round) > 0.004) e.lr('Round off', pm2(b.round));
    e.bold(true).lr('TOTAL', 'Rs.' + pm2(b.total)).bold(false).lr('Paid', pm2(b.paid));
    if (b.due > 0.5) e.bold(true).lr('Due', 'Rs.' + pm2(b.due)).bold(false);
    if (r.upi && b.due > 0.5) e.align('c').line().text('Scan to pay by UPI').qr(r.upi.uri).text(r.upi.vpa);
    e.align('c').line().text('Thank you! Visit again').feed(4).cut();
    await printBytes(e.bytes()); toast('Printed');
  } catch (err) { toast(err.message); } finally { busy(btn, false); }
}
/** Collect what is due on a bill by UPI: the QR on screen, or the phone's UPI apps; then Mark received (a payment on the bill). */
function upiSheet(b, u) {
  const card = sheet(`<h3>${ic('qr')}Collect by UPI</h3><p class="small muted" style="margin:-6px 0 8px">Bill ${esc(b.no)} · ${esc(b.customer)}</p>
    <div class="upiqr"><img src="${u.qr}" alt="UPI QR code"><div class="v">${inr2(u.amount)}</div><div class="small muted">${esc(u.payee)} · ${esc(u.vpa)}</div></div>
    <p class="small muted" style="text-align:center;margin:8px 0 12px">The customer scans it with GPay, PhonePe, Paytm or any UPI app.</p><div data-mabill hidden></div><div data-payph></div>
    <div class="btns">${nativeHas('openUpi') ? `<button class="btn light" id="upiapp">${ic('phone')}Pay from this phone</button>` : ''}<button class="btn" id="upigot">${ic('check')}Mark ${inr2(u.amount)} received</button></div><div data-upisend style="margin-top:10px"></div>`);
  let acc = null; if (S().accounts) maBill($('[data-mabill]', card), S().accounts, { mode: () => 'UPI', pick: v => { acc = v; } });   // app 1.76
  const photos = payPhotos($('[data-payph]', card));
  qrSendWire($('[data-upisend]', card), u, { invoice_id: b.id, amount: u.amount }, b.customer, b.phone, x => { $('.upiqr img', card).src = x.qr; $('.upiqr .small', card).textContent = x.payee + ' · ' + x.vpa; u = x; });
  payWaitPut({ k: 'b' + b.id, bill: b.id, cid: b.customer_id, name: b.customer, no: b.no, amount: u.amount });
  if ($('#upiapp', card)) $('#upiapp', card).onclick = () => { if (!window.BilloraNative.openUpi(u.uri)) toast('No UPI app on this phone'); };
  $('#upigot', card).onclick = async () => {
    if (!await ask('Did ' + inr2(u.amount) + ' reach your account? Check the UPI app or the bank SMS first.')) return;
    const btn = $('#upigot', card); busy(btn, true, 'Saving…');
    try { const r = await post('bill_collect', { id: b.id, amount: u.amount, mode: 'UPI', ...(acc ? { account_id: acc } : {}), ...(photos.length ? { photos } : {}) }); payWaitDel('b' + b.id); await closeSheet(); toast(r.warn || 'Payment saved · UPI'); routes.billview(b.id); }
    catch (e) { toast(e.message); busy(btn, false); }
  };
}
/** A product's barcode label: its own barcode, or one made from the product's number; print N on the Bluetooth printer. */
async function barcodeSheet(it) {
  if (imeiShop()) return labelSheet('product', it.id);   // app 1.79: choose what is on the label, share it as a picture
  let r; try { r = await api('item_barcode', { id: it.id }); } catch (e) { return toast(e.message); }
  const draw = () => {
    const card = sheet(`<h3>${ic('barcode')}Barcode label</h3><p class="small muted" style="margin:-6px 0 10px">${esc(r.name)}${r.part ? ' · ' + esc(r.part) : ''}</p>
      ${r.code ? `<div class="bclabel"><img src="${r.svg}" alt="${esc(r.code)}"></div>
        <p class="small muted" style="text-align:center;margin:6px 0 10px">${r.made ? 'Made by Billora from the product\'s number — scan it in bills and stock' : 'The maker\'s barcode'}</p>
        ${nativeHas('printRaw') ? `<label class="field"><span>Labels to print</span><input id="bcn" type="number" min="1" max="100" value="1" inputmode="numeric"></label>
        <button class="btn" id="bcprint">${ic('print')}Print on ${printer() ? esc(printer().name) : 'the Bluetooth printer'}</button>` : ''}
        <p class="small muted" style="margin:8px 0 0">Label sheets (A4 / label printer): on the website, Stock → the barcode button.</p>`
      : `<p style="margin:0 0 10px">This product has no barcode from the maker.</p>${r.can_make ? `<button class="btn" id="bcmake">${ic('barcode')}Make a barcode from its number</button>
        <p class="small muted" style="margin:8px 0 0">It is saved with the product, so scanning the label finds it in bills and stock.</p>` : '<p class="small muted">Ask the admin — making a barcode needs "Edit products".</p>'}`}`);
    if ($('#bcmake', card)) $('#bcmake', card).onclick = async () => {
      const btn = $('#bcmake', card); busy(btn, true, 'Making…');
      try { r = await post('item_barcode', { id: it.id, make: 1 }); await closeSheet(); draw(); toast('Barcode ' + r.code + ' saved'); } catch (e) { toast(e.message); busy(btn, false); }
    };
    if ($('#bcprint', card)) $('#bcprint', card).onclick = async () => {
      if (!printer()) { toast('Choose your Bluetooth printer'); return pickPrinter(); }
      const n = Math.max(1, Math.min(100, +$('#bcn', card).value || 1)), W = printer().width || 32, e = Esc(W);
      const pr = r.mrp > 0 ? 'MRP Rs.' + pm2(r.mrp) : r.price > 0 ? 'Rs.' + pm2(r.price) : '';
      for (let i = 0; i < n; i++) { e.align('c').bold(true).text(r.name.slice(0, W * 2)).bold(false); if (r.part) e.text(r.part); e.barcode(r.code); if (pr) e.bold(true).text(pr).bold(false); e.feed(2); }
      e.cut();
      const btn = $('#bcprint', card); busy(btn, true, 'Printing…');
      try { await printBytes(e.bytes()); toast(n + ' label' + (n === 1 ? '' : 's') + ' printed'); } catch (err) { toast(err.message); } finally { busy(btn, false); }
    };
  };
  draw();
}
routes.scan = () => {   // the "Scan bill" shortcut on the app icon
  location.replace('#/home');
  setTimeout(() => { if (can('purchases.create')) scanBill(); else toast('Your login may not add purchases'); }, 700);
};

// ---- app 1.29: app lock — fingerprint (the phone's own sheet) and a 4-digit PIN. Shown when the app opens and after
// LOCK_AFTER_MIN minutes in the background. The PIN is kept only as a salted SHA-256 on this phone. Forgot it → sign in again.
const LOCK_AFTER_MIN = 2, PIN_LEN = 4, PIN_TRIES = 5;
const lockGet = () => store.get('lock', null);   // {salt, hash, bio}
const bioState = () => { try { return window.BilloraNative && window.BilloraNative.bioState ? window.BilloraNative.bioState() : 'none'; } catch (e) { return 'none'; } };
async function pinHash(pin, salt) {
  const d = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(salt + ':' + pin));
  return [...new Uint8Array(d)].map(b => b.toString(16).padStart(2, '0')).join('');
}
let lockHiddenAt = 0;
// app 1.32 (V058): the website decides — lock required (default) or may be switched off, fingerprint allowed, Reset PIN
const lockPolicy = () => (S() && S().lock) || { required: true, bio: true, reset: 0 };
function applyLockPolicy() {
  const P = lockPolicy(), L = lockGet();
  if (P.reset && L && !L.off && (L.at || 0) < P.reset * 1000) {   // the admin reset this login's PIN: password again, then a new PIN
    const s = S(); if (s && s.token) { post('logout', {}).catch(() => {}); s.token = ''; }
    store.set('lock', null); store.set('lockTries', 0); saveShops();
    const ls = document.getElementById('lockScr'); if (ls) { ls.remove(); document.body.classList.remove('applock'); }
    toast('Your app PIN was reset by the admin — sign in again'); location.hash = '#/login'; route(); return;
  }
  if (P.required && L && L.off) { store.set('lock', null); lockShow('setup'); return; }   // switched back to required
  if (P.bio === false && L && L.bio) { L.bio = false; store.set('lock', L); }
}
function lockShow(mode) {   // mode: unlock | setup
  if (!shops.some(x => x.token) || document.getElementById('lockScr')) return;
  if (mode === 'unlock' && (!lockGet() || lockGet().off)) return;   // app 1.32: switched off (only when the website allows it)
  const s = S() && S().token ? S() : shops.find(x => x.token), u = (s && s.user) || {}, name = u.name || u.username || '';
  const L = lockGet(), bio = mode === 'unlock' && L && L.bio && lockPolicy().bio !== false && bioState() === 'ready';
  let pin = '', first = '', busyNow = false;
  const el = document.createElement('div');
  el.id = 'lockScr'; el.className = 'lock';
  const av = u.photo && /^data:image\//.test(u.photo) ? `<img src="${u.photo}" alt="">` : `<span>${esc((name.trim().charAt(0) || '?').toUpperCase())}</span>`;
  el.innerHTML = `<div class="lk-top"><div class="lk-av">${av}</div>
      <h2>${mode === 'setup' ? 'Set your app PIN' : 'Welcome, ' + esc(name.split(' ')[0] || name)}</h2>
      <p class="lk-sub">${mode === 'setup' ? 'Choose 4 numbers. You will use them (or your fingerprint) to open Billora.' : esc(s && s.shop ? s.shop.name : '')}</p></div>
    ${bio ? `<button class="lk-bio" id="lkBio" aria-label="Unlock with fingerprint">${ic('finger')}<span>Touch the sensor</span></button>` : ''}
    <div class="lk-dots">${'<i></i>'.repeat(PIN_LEN)}</div><div class="lk-msg" id="lkMsg">${mode === 'setup' ? '' : bio ? 'or enter your PIN' : 'Enter your PIN'}</div>
    <div class="lk-pad">${[1, 2, 3, 4, 5, 6, 7, 8, 9].map(n => `<button data-n="${n}">${n}</button>`).join('')}
      ${bio ? `<button data-bio="1" aria-label="Fingerprint">${ic('finger')}</button>` : '<span></span>'}<button data-n="0">0</button><button data-del="1" aria-label="Delete">⌫</button></div>
    ${mode === 'unlock' ? '<button class="lk-forgot" id="lkForgot">Forgot PIN? Sign in again</button>' : ''}`;
  document.body.appendChild(el);
  document.body.classList.add('applock');
  const dots = el.querySelectorAll('.lk-dots i'), msg = el.querySelector('#lkMsg');
  const paint = () => dots.forEach((d, i) => d.classList.toggle('on', i < pin.length));
  const shake = t => { msg.textContent = t; el.querySelector('.lk-dots').classList.remove('bad'); void el.offsetWidth; el.querySelector('.lk-dots').classList.add('bad'); };
  const open = () => { el.remove(); document.body.classList.remove('applock'); window.bioResult = null; store.set('lockTries', 0); };
  const askBio = () => { if (!bio) return; window.bioResult = r => { if (r && r.ok) open(); }; try { window.BilloraNative.bioAsk('Unlock Billora', name ? 'Welcome, ' + name : ''); } catch (e) { /* PIN still works */ } };
  const done = async () => {
    if (busyNow) return; busyNow = true;
    try {
      if (mode === 'setup') {
        if (!first) { first = pin; pin = ''; paint(); msg.textContent = 'Enter the same 4 numbers again'; return; }
        if (pin !== first) { first = ''; pin = ''; paint(); shake('They did not match — choose your PIN again'); return; }
        const salt = [...crypto.getRandomValues(new Uint8Array(12))].map(b => b.toString(16).padStart(2, '0')).join('');
        const keepBio = (L && !L.off ? L.bio : bioState() === 'ready') && lockPolicy().bio !== false;   // fingerprint on by default when the phone has one
        store.set('lock', { salt, hash: await pinHash(pin, salt), bio: keepBio, at: Date.now() });   // at: a Reset PIN on the website after this asks again
        open(); toast(keepBio ? 'App lock on — fingerprint or PIN' : 'App lock on — PIN');
        return;
      }
      if (L && await pinHash(pin, L.salt) === L.hash) return open();
      const n = (+store.get('lockTries', 0) || 0) + 1; store.set('lockTries', n);
      pin = ''; paint();
      if (n >= PIN_TRIES) return forgot(true);
      shake('Wrong PIN — ' + (PIN_TRIES - n) + ' tr' + (PIN_TRIES - n === 1 ? 'y' : 'ies') + ' left');
    } finally { busyNow = false; }
  };
  const forgot = async force => {
    if (!force && !await ask('Sign in again with your username and password? This phone forgets the PIN and signs out of its shops.')) return;
    for (const x of shops) if (x.token) { try { await call(x.base, 'logout', {}, x.token); } catch (e) { /* offline: signed out here anyway */ } x.token = ''; }
    store.set('lock', null); store.set('lockTries', 0); cur = 0; saveShops();
    el.remove(); document.body.classList.remove('applock');
    if (force) toast('Too many wrong PINs — sign in with your password');
    location.hash = '#/login'; route();
  };
  el.querySelectorAll('[data-n]').forEach(b => b.onclick = () => { if (pin.length < PIN_LEN) { pin += b.dataset.n; paint(); if (pin.length === PIN_LEN) setTimeout(done, 120); } });
  el.querySelector('[data-del]').onclick = () => { pin = pin.slice(0, -1); paint(); };
  el.querySelectorAll('[data-bio]').forEach(b => b.onclick = askBio);
  if (el.querySelector('#lkBio')) el.querySelector('#lkBio').onclick = askBio;
  if (el.querySelector('#lkForgot')) el.querySelector('#lkForgot').onclick = () => forgot(false);
  if (bio) setTimeout(askBio, 350);   // the fingerprint sheet comes up by itself
}
document.addEventListener('visibilitychange', () => {
  if (document.hidden) { lockHiddenAt = Date.now(); return; }
  if (lockHiddenAt && lockGet() && Date.now() - lockHiddenAt > LOCK_AFTER_MIN * 60000) lockShow('unlock');
  lockHiddenAt = 0;
});
uiRoutes();   // app 1.56: the screens of ui.js
learnRoutes();   // app 1.59: How to use
payinRoutes();   // app 1.62: UPI money received
bankRoutes();   // app 1.67: bank messages
serviceRoutes();   // app 1.79: phones for service (IMEI shops)
addEventListener('hashchange', route);
applyLook();
// opened by tapping the morning notification: that shop's Reminders
try { const o = nativeHas('takeOpen') ? window.BilloraNative.takeOpen() : ''; if (o) { const j = JSON.parse(o), i = shops.findIndex(x => x.base === j.base && x.token); if ('shared' in j) bankShared = j.shared; if (i >= 0) { cur = i; store.set('cur', cur); } location.hash = j.open || '#/reminders'; } } catch (e) { /* normal start */ }
if (regPending() && !/^#\/register/.test(location.hash)) location.hash = '#/register';   // a registration waits for its code
if (lockGet() && shops.some(x => x.token)) lockShow('unlock');   // app 1.29: fingerprint / PIN first
route();
if (S() && S().token) refreshMe();
syncBrief();   // keeps the native alarm in step (also after an update of the app)
snImeiPage(document.body, () => !!(S() && S().shop && S().shop.imei));   // app 1.74: a mobile phone shop reads "serial / IMEI number" everywhere
if (S() && S().token) setTimeout(() => syncAlarms(), 3000);   // reminders with a time: ring on this phone
if (S() && S().token) { setTimeout(pushRegister, 2000); setTimeout(notesPoll, 1200); setTimeout(() => checkUpdate(false), 6000); }   // app 1.28
if (notify.on && nativeHas('askNotify') && !window.BilloraNative.notifyAllowed() && !store.get('notifyAsked', false) && shops.some(x => x.token)) {
  store.set('notifyAsked', true); setTimeout(() => window.BilloraNative.askNotify(), 1500);
}
