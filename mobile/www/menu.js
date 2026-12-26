/*
 * App 1.63 — the app's menu and look.
 *   Trial, Professional: the floating menu. Enterprise: the side menu. Premium: the Premium AI look.
 *   Enterprise and Premium may choose another one, show / hide and arrange its pages, and set an own background (this phone only).
 * The edition's rules come from the shop's website: S().ui = {menu, change, level, posters, wa} (includes/mobile_settings.php).
 */
const uiInfo = () => {
  if (S() && S().ui) return S().ui;
  const ed = S() && S().edition ? S().edition.code : '';   // an older shop website
  return { menu: 'float', change: ed === 'enterprise' || ed === 'premium', level: 0, posters: false, wa: 'classic' };
};
const menuCfg = () => ({ style: '', hide: [], order: [], auto: false, ...(uiInfo().change ? store.get('menu', {}) : {}) });
const menuSave = c => { store.set('menu', c); applyLook(); };
const MENU_STYLES = [['float', 'Floating', 0], ['side', 'Side menu', 1], ['ai', 'Premium AI', 2], ['bar', 'Simple bar', 1]];
const menuStyles = () => MENU_STYLES.filter(s => s[2] <= uiInfo().level || s[0] === uiInfo().menu);
/** float | side | ai | bar. Route collection logins keep their simple bar. */
function menuStyle() {
  if (!S() || isRoute()) return 'bar';
  const c = menuCfg().style;
  return c && menuStyles().some(s => s[0] === c) ? c : uiInfo().menu;
}
/** Every page: [key, label, icon, colour, address, may this login open it]. Home and Settings always stay. */
const MENU_PAGES = [
  ['home', 'Home', 'home', 'blue', '#/home', () => true],
  ['bills', 'Billing', 'bill', 'blue', '#/bills', () => can('bills.create') || can('bills.view')],
  ['customers', 'Customers', 'users', 'violet', '#/customers', () => can('customers.view')],
  ['stock', 'Stock', 'box', 'teal', '#/stock', () => can('items.view')],
  ['purchases', 'Purchases', 'truck', 'orange', '#/purchases', () => can('purchases.view') || can('suppliers.view') || can('purchases.orders')],
  ['service', 'Service', 'tool', 'teal', '#/service', () => svcOn() && svcKinds().includes('phone')],   // app 1.79: phones for repair, IMEI shops
  ['warranty', 'Warranty', 'shield', 'teal', '#/service/warranty', () => svcOn() && svcKinds().includes('warranty')],   // … warranty claims, any shop
  ['reminders', 'Reminders', 'bell', 'orange', '#/reminders', () => can('reminders.view')],
  ['cash', 'Cash & Bank', 'bank', 'green', '#/cash', () => can('books.view')],
  ['expenses', 'Expenses', 'expense', 'rose', '#/expenses', () => can('expenses.view')],
  ['docs', 'Quotations', 'file', 'violet', '#/docs', () => can('quotes.view') && srv56()],
  ['reports', 'Reports', 'chart', 'blue', '#/reports', () => repOk()],
  ['posters', 'Posters & flex', 'image', 'rose', '#/posters', () => uiInfo().posters],
  ['learn', 'How to use', 'help', 'teal', '#/learn', () => true],
  ['settings', 'Settings', 'gear', 'blue', '#/settings', () => true],
];
const MENU_FIXED = ['home', 'settings'];
/** The pages this login may open, in the person's order. all = hidden ones too. */
function menuPages(all) {
  const c = menuCfg(), at = k => { const i = c.order.indexOf(k); return i < 0 ? 100 + MENU_PAGES.findIndex(p => p[0] === k) : i; };
  return MENU_PAGES.filter(p => p[5]() && (all || MENU_FIXED.includes(p[0]) || !c.hide.includes(p[0]))).sort((a, b) => at(a[0]) - at(b[0]));
}
let menuCounts = {};   // filled by Home: {reminders: [n, late], stock: n}
const menuBadge = () => `<span class="nbadge" ${noteCount ? '' : 'hidden'}>${noteCount > 99 ? '99+' : noteCount}</span>`;   // unread messages, on the ☰

/** App 1.65 (Enterprise, Premium; since 1.66 only the floating and the side menu — the attached one always has Search): the button in the middle of the menu fits the page: + New bill on Billing, + New customer on Customers … (list pages only). */
const PAGE_NEW = {
  bills: [() => canBillAny(), 'New bill', () => billChooser()],
  customers: [() => can('customers.create'), 'New customer', () => customerForm(null)],
  purchases: [() => can('purchases.create'), 'New purchase', () => go('#/buy')],
  stock: [() => can('items.create'), 'New product', () => $('#addp') ? $('#addp').click() : productForm(() => routes.stock())],
};
const pageNew = (tab, back) => !back && uiInfo().level >= 1 && !isRoute() && PAGE_NEW[tab] && PAGE_NEW[tab][0]() ? PAGE_NEW[tab] : null;
/** The poster pages: their own two tabs (Home is on top). */
function posterNav() {
  const h = location.hash || '', mine = /^#\/posters\/mine/.test(h);
  return `<nav class="tabs m-poster"><a href="#/posters" class="${mine ? '' : 'on'}">${ic('plus')}<span>New poster</span></a><a href="#/posters/mine" class="${mine ? 'on' : ''}">${ic('image')}<span>My designs</span></a></nav>`;
}

/** App 1.66: the open page's icon in the bar is solid (f = filled, k = line in the bar's own colour). Others only get a thicker line. */
const NAV_SOLID = {
  home: '<path class="f" d="M3 10.5L12 3l9 7.5V21h-6.5v-6h-5v6H3z"/>',
  bill: '<path class="f" d="M6 2h12v20l-3-2-3 2-3-2-3 2z"/><path class="k" d="M9 7h6M9 11h6M9 15h4"/>',
  users: '<circle class="f" cx="9" cy="8" r="4"/><path class="f" d="M2 21c0-4 3-6 7-6s7 2 7 6z"/><path d="M16.5 4a4 4 0 010 8M22 21c0-3-2-5-4-5.6"/>',
  box: '<path class="f" d="M12 3l9 5v8l-9 5-9-5V8z"/><path class="k" d="M4 8.6l8 4.4 8-4.4M12 13v7"/>',
  truck: '<path class="f" d="M1 6h13v10H1zM15 9h3l4 3v4h-7z"/><circle class="f w" cx="5.5" cy="18" r="2.6"/><circle class="f w" cx="17.5" cy="18" r="2.6"/>',
  bell: '<path class="f" d="M18 8a6 6 0 10-12 0c0 7-3 9-3 9h18s-3-2-3-9z"/><path d="M13.7 21a2 2 0 01-3.4 0"/>',
};
const navIc = (n, on) => on && NAV_SOLID[n] ? `<svg class="i" viewBox="0 0 24 24" aria-hidden="true">${NAV_SOLID[n]}</svg>` : ic(n);
/** Is Search the middle button of the menu? Then no page has a second one on top. */
const navFinds = () => ['ai', 'bar'].includes(menuStyle()) && !isRoute();

const NAV_SHORT = { stock: 'Stocks', purchases: 'Purchase' };   // the word in the bar, when not the page's name
/** The menu at the bottom of every page (app.js frame()). Premium AI and Simple bar: attached to the edge, Search in the middle. */
function navHtml(tab, back) {
  const st = menuStyle(), on = k => k === tab ? 'on' : '', pn = pageNew(tab, back), flat = st !== 'float';
  if (isRoute()) return `<nav class="tabs m-bar">${RC_TABS.filter(t => t[3]()).map(t => `<a href="#/${t[0]}" class="${on(t[0])}">${ic(t[2])}<span>${t[1]}</span></a>`).join('')}</nav>`;
  if (st === 'side') {
    const b = canBillAny();
    const w = pn ? `<button type="button" class="w" data-pnew="${tab}">${ic('plus')}<span>${pn[1]}</span></button>`
      : b ? `<button type="button" class="w" data-newbill>${ic('plus')}<span>New bill</span></button>` : canCollect() ? `<a class="w" href="#/collect">${ic('rupee')}<span>Collect</span></a>` : '';
    const h = tab !== 'home' ? `<a href="#/home">${ic('home')}<span>Home</span></a>` : '';
    return `<nav class="tabs m-side" ${h || w ? '' : 'hidden'}>${h}${w}</nav>`;
  }
  // App 1.69.4 (asked by the owner): Home, Billing · Search · Customers, Stocks. Purchases is in the ☰ on top, with all pages.
  // A person who arranged the pages (Settings → Menu) gets the first three of their own order; so does a login without one of these.
  const P = menuPages().filter(p => p[0] !== 'settings' && p[0] !== 'home'), dock = P.slice(0, 3), link = p => `<a href="${p[4]}" class="${on(p[0])}">${navIc(p[2], flat && on(p[0]))}<span>${NAV_SHORT[p[0]] || p[1]}</span></a>`, home = link(MENU_PAGES[0]);
  const mid = pn && !flat ? `<button type="button" class="mid" data-pnew="${tab}" aria-label="${pn[1]}"><i>${ic('plus')}</i></button>`
    : `<button type="button" class="mid" ${flat ? 'data-find aria-label="Search"' : 'data-quick aria-label="New"'}><i>${ic(flat ? 'search' : 'plus')}</i></button>`;
  return `<nav class="tabs ${flat ? 'm-bar' : 'm-float'}">${home}${dock.slice(0, 1).map(link).join('')}${mid}${dock.slice(1).map(link).join('')}</nav>`;
}
document.addEventListener('click', e => {
  const b = e.target.closest && e.target.closest('nav.tabs button'); if (!b) return;
  if (b.dataset.pnew) { const x = PAGE_NEW[b.dataset.pnew]; if (x && x[0]()) x[2](); }
  else if ('find' in b.dataset) findOpen();
  else if ('quick' in b.dataset) quickNew();
  else if ('newbill' in b.dataset) billChooser();
});

/** + in the middle: what can be entered from anywhere. */
function quickNew() {
  plusSheet('New', [['', [
    canBillAny() && { ic: 'bill', t: 'Bill', tone: 'blue', run: () => billChooser() },
    canCollect() && { ic: 'rupee', t: 'Collect', tone: 'green', run: () => go('#/collect') },
    can('purchases.create') && { ic: 'truck', t: 'Purchase', tone: 'orange', run: () => go('#/buy') },
    ...(svcEdit() ? svcKinds().map(k => ({ ic: svcIc(k), t: svcW(k).title, tone: 'teal', run: () => svcNew(k) })) : []),
    can('expenses.add') && { ic: 'expense', t: 'Expense', tone: 'rose', run: () => go('#/expenses') },
    can('reminders.send') && { ic: 'bell', t: 'Reminder', tone: 'orange', run: () => go('#/reminders/new') },
    uiInfo().posters && { ic: 'image', t: 'Poster', tone: 'rose', run: () => go('#/posters') },
  ]]]);
}

/** The drawer with every page, a search, and what waits. */
function menuOpen() {
  if ($('#drawer')) return;
  const st = menuStyle(), tab = (location.hash || '#/home').replace(/^#\/?/, '').split('/')[0] || 'home', s = S(), d = document.createElement('div');
  const badge = { reminders: menuCounts.reminders && menuCounts.reminders[0] ? menuCounts.reminders[0] + ' due' : '', stock: menuCounts.stock ? menuCounts.stock + ' low' : '' };
  const row = (p, n) => `<a class="d-i ${p[0] === tab ? 'on' : ''}" style="--d:${n}" href="${p[4]}" data-t="${esc(p[1].toLowerCase())}">${ic(p[2])}<span>${p[1]}</span>${badge[p[0]] ? `<em>${badge[p[0]]}</em>` : p[0] === 'posters' ? '<em class="gold">Premium</em>' : ''}</a>`;
  const P = menuPages();
  // app 1.69: what the old ☰ of Home and the buttons on top had
  const quick = [['notes', 'bell', 'Notifications'], ['learn', 'help', 'How to use']];   // Home: the period is changed on the page itself, pulling down refreshes (pullWire)
  d.id = 'drawer'; d.className = 'm-' + st;
  d.innerHTML = `<div class="d-bg"></div><div class="d-in" role="dialog" aria-label="Menu"><a class="d-me" href="#/settings/profile">${logoHtml(s.shop)}<span class="grow">${esc(s.shop.name)}<small>${esc(s.user.name)} · ${st === 'ai' ? `<span class="gold">${esc(edLabel(s.edition))}</span>` : esc(edLabel(s.edition))}</small></span></a>
    <label class="d-s">${ic('search')}<input type="search" placeholder="Find a page" autocomplete="off" aria-label="Find a page"></label>
    <div class="d-q">${quick.map(([k, i, l]) => `<button type="button" data-dq="${k}">${ic(i)}<span>${l}</span>${k === 'notes' && noteCount ? `<em>${noteCount > 99 ? '99+' : noteCount}</em>` : ''}</button>`).join('')}</div>
    <div class="d-l">${P.filter(p => p[0] !== 'settings' && p[0] !== 'learn').map(row).join('')}<hr>${P.filter(p => p[0] === 'settings').map((p, i) => row(p, P.length - 2 + i)).join('')}
      <p class="d-none" hidden>No page with this name</p></div>
    ${uiInfo().change ? `<a class="d-e" href="#/settings/menu">${ic('sliders')}<span>Change the menu</span></a>` : ''}</div>`;
  document.body.appendChild(d);
  const q = $('input', d);
  q.oninput = () => { const v = q.value.trim().toLowerCase(); let n = 0; d.querySelectorAll('.d-i').forEach(a => { const hit = !v || a.dataset.t.includes(v) || a.textContent.toLowerCase().includes(v); a.style.display = hit ? '' : 'none'; n += hit; }); $('.d-none', d).hidden = n > 0; $('hr', d).hidden = !!v; };
  q.onkeydown = e => { if (e.key === 'Enter') { const a = [...d.querySelectorAll('.d-i')].find(x => x.style.display !== 'none'); if (a) a.click(); } };
  $('.d-bg', d).onclick = menuClose;
  d.addEventListener('click', e => {
    const b = e.target.closest('[data-dq]'); if (!b) { if (e.target.closest('a')) menuClose(); return; }
    menuClose();
    ({ notes: () => go('#/notes'), learn: () => go('#/learn') })[b.dataset.dq]();
  });
  // a swipe to the right closes it; scrolling the pages up or down with a slanting finger does not
  let at = null; const box = $('.d-in', d);
  box.addEventListener('touchstart', e => { at = e.touches.length === 1 ? [e.touches[0].clientX, e.touches[0].clientY] : null; }, { passive: true });
  box.addEventListener('touchcancel', () => { at = null; }, { passive: true });
  box.addEventListener('touchend', e => {
    const t = e.changedTouches[0], x = at ? t.clientX - at[0] : 0, y = at ? Math.abs(t.clientY - at[1]) : 0; at = null;
    if (x > 60 && x > y * 2) menuClose();
  }, { passive: true });
}
function menuClose() {
  const d = $('#drawer'); if (!d || d.classList.contains('out')) return;
  if (calm()) return d.remove();
  d.classList.add('out'); setTimeout(() => d.remove(), 210);
}
/** Hide the menu while reading down, show it again on the way up (Change the menu → Hide while scrolling). */
let navY = 0;
addEventListener('scroll', () => {
  const y = scrollY, top = document.querySelector('header.top'); if (top) top.classList.toggle('stuck', y > 6);
  if (!menuCfg().auto) { navY = y; return; }
  if (y < 40 || y < navY - 8) document.body.classList.remove('nav-off');
  else if (y > navY + 8 && y + innerHeight < document.documentElement.scrollHeight - 30) document.body.classList.add('nav-off');
  if (Math.abs(y - navY) > 8) navY = y;
}, { passive: true });

// ------------------------------------------------------------------ background: plain, soft, drawings, moving glow, own picture + blur
const lookFull = () => !S() || uiInfo().change;   // own picture, glow and blur: Enterprise and Premium
/** Draws #bgpic behind the page; returns true when it covers the background. */
function bgDraw(L, st) {
  let el = $('#bgpic');
  // app 1.65.1: the Premium AI look starts with the glow, but a background the person picks (Drawings, Soft, Plain) is kept
  const pic = L.bg === 'image' && lookFull() ? store.get('bgphoto', '') : '', glow = L.bg === 'glow' && lookFull() || (st === 'ai' && !pic && !L.bgSet && L.bg !== 'plain');
  document.body.classList.toggle('haspic', !!(pic || glow));
  if (!pic && !glow) { if (el) el.remove(); return false; }
  if (!el) { el = document.createElement('div'); el.id = 'bgpic'; document.body.prepend(el); }
  const key = pic ? 'p' + (L.blur ?? 6) + '.' + (L.dim ?? 55) + '.' + pic.length : 'g';
  if (el.dataset.k !== key) {
    el.dataset.k = key;
    el.innerHTML = pic ? `<div class="ph" style="filter:blur(${+(L.blur ?? 6)}px)"></div><div class="veil" style="opacity:${(+(L.dim ?? 55)) / 100}"></div>` : '<i></i><i></i><i></i>';
    if (pic) $('.ph', el).style.backgroundImage = `url("${pic}")`;
  }
  return true;
}
/** The Background part of Settings → Look of the app. */
function bgCard(themed) {
  const full = lookFull(), has = !!store.get('bgphoto', '');
  const art = doodles(ACCENTS[look.accent] || ACCENTS.blue).replace(/'/g, '%27').replace(/"/g, "'");
  const opt = (k, l, css, off) => `<button type="button" data-bg="${k}" class="${look.bg === k ? 'on' : ''}" ${off ? 'disabled' : ''} style="${css}">${off && themed ? ic('lock', 'sm') : ''}${l}</button>`;
  return `<div class="field"><span>Background</span><div class="bgs">${opt('plain', 'Plain', '', !themed)}${opt('soft', 'Soft glow', 'background-image:radial-gradient(circle at 100% 0, rgba(var(--brand-rgb),.35), transparent 70%)', !themed)}
      ${opt('illustrated', 'Drawings', 'background-image:' + art, !themed)}${opt('glow', 'Moving glow', 'background-image:radial-gradient(circle at 0 0, rgba(var(--brand-rgb),.55), transparent 65%),radial-gradient(circle at 100% 20%, rgba(0,184,169,.5), transparent 60%)', !full)}
      ${opt('image', 'My picture', has ? `background:url(${store.get('bgphoto', '')}) center/cover;color:#fff;text-shadow:0 1px 4px #000` : '', !full)}</div></div>
    ${full ? `<div id="bgown" ${look.bg === 'image' ? '' : 'hidden'}><label class="btn light">${ic('image')}<span>${has ? 'Change the picture' : 'Choose a picture'}</span><input type="file" accept="image/*" hidden id="bgfile"></label>
      ${has ? `<label class="rng"><span>Blur</span><input type="range" min="0" max="24" value="${look.blur ?? 6}" id="bgblur"><output>${look.blur ?? 6}</output></label>
      <label class="rng"><span>Fade</span><input type="range" min="20" max="90" step="5" value="${look.dim ?? 55}" id="bgdim"><output>${look.dim ?? 55}%</output></label>` : ''}</div>`
    : themed ? `<div class="locked">${ic('lock')}Own background picture, blur and moving glow come with the Enterprise edition and above.</div>` : ''}`;
}
function bgWire(main, again) {
  main.querySelectorAll('[data-bg]').forEach(b => b.onclick = () => {
    look.bg = b.dataset.bg; look.bgSet = true; store.set('look', look); applyLook();
    if (look.bg === 'image' && !store.get('bgphoto', '')) { again(); setTimeout(() => $('#bgfile') && $('#bgfile').click(), 60); } else again();
  });
  const f = $('#bgfile', main);
  if (f) f.onchange = async () => {
    if (!f.files[0]) return;
    try {
      const d = await shrinkPhoto(f.files[0], 1100, 0.72);
      store.set('bgphoto', d);
      if (store.get('bgphoto', '') !== d) throw new Error('This phone has no room for the picture.');
      look.bg = 'image'; look.bgSet = true; store.set('look', look); applyLook(); again(); toast('Background changed');
    } catch (e) { toast(e.message === 'bad image' ? 'That file is not a picture.' : e.message); }
  };
  for (const [id, key, unit] of [['#bgblur', 'blur', ''], ['#bgdim', 'dim', '%']]) { const r = $(id, main); if (r) r.oninput = () => { look[key] = +r.value; r.nextElementSibling.textContent = r.value + unit; store.set('look', look); applyLook(); }; }
}

// ------------------------------------------------------------------ Settings → Menu
function menuPage(main) {
  const info = uiInfo();
  if (!info.change) { main.innerHTML = `<div class="card empty">${ic('lock')}<p>Choosing another menu, hiding pages and arranging them come with the Enterprise edition and above.</p></div>`; return; }
  const draw = () => {
    const c = menuCfg(), st = menuStyle(), P = menuPages(true);
    main.innerHTML = `<div class="card"><h2>Menu style</h2><div class="mstyle">${menuStyles().map(([k, l]) => `<button type="button" class="k-${k} ${st === k ? 'on' : ''}" data-st="${k}"><i></i>${l}</button>`).join('')}</div></div>
      <div class="card"><h2>Pages in the menu</h2><p class="small muted" style="margin:-4px 0 12px">${st !== 'side' ? '<span>Home and the next three pages are at the bottom of the screen, the others in the menu on top.</span> ' : ''}<span>Hold the dots and move a page up or down.</span></p>
        <div class="ord">${P.map(p => { const fix = MENU_FIXED.includes(p[0]), off = c.hide.includes(p[0]); return `<div class="o ${off ? 'off' : ''}" data-k="${p[0]}"><button type="button" class="grip" aria-label="Move ${p[1]}">${ic('menu', 'sm')}</button><span class="mi sm ${p[3]}">${ic(p[2])}</span><span class="grow">${p[1]}${fix ? '<small>Always shown</small>' : ''}</span>
          <input type="checkbox" class="swt" data-hide="${p[0]}" aria-label="${p[1]}" ${off ? '' : 'checked'} ${fix ? 'disabled' : ''}></div>`; }).join('')}</div></div>
      <div class="card"><label class="swrow" style="padding:0"><span class="grow"><b>Hide while scrolling</b><small>The menu goes away when you read down and comes back on the way up.</small></span><input type="checkbox" class="swt" id="mauto" ${c.auto ? 'checked' : ''}></label></div>
      <button type="button" class="btn light" id="mreset">${ic('undo')}Back to the usual menu</button>`;
    const nav = () => { const n = $('nav.tabs'); if (n) n.outerHTML = navHtml('settings'); };
    main.querySelectorAll('[data-st]').forEach(b => b.onclick = () => { menuSave({ ...menuCfg(), style: b.dataset.st }); nav(); draw(); });
    main.querySelectorAll('[data-hide]').forEach(b => b.onchange = () => { const m = menuCfg(), k = b.dataset.hide; menuSave({ ...m, hide: b.checked ? m.hide.filter(x => x !== k) : [...m.hide, k] }); b.closest('.o').classList.toggle('off', !b.checked); nav(); });
    $('#mauto', main).onchange = e => { menuSave({ ...menuCfg(), auto: e.target.checked }); document.body.classList.remove('nav-off'); };
    $('#mreset', main).onclick = () => { menuSave({}); nav(); draw(); toast('The usual menu is back'); };
    const list = $('.ord', main), keep = () => { menuSave({ ...menuCfg(), order: [...list.children].map(x => x.dataset.k) }); nav(); };
    list.querySelectorAll('.grip').forEach(g => {
      const o = g.closest('.o');
      g.onkeydown = e => { if (e.key === 'ArrowUp' && o.previousElementSibling) list.insertBefore(o, o.previousElementSibling); else if (e.key === 'ArrowDown' && o.nextElementSibling) list.insertBefore(o.nextElementSibling, o); else return; e.preventDefault(); g.focus(); keep(); };
      g.onpointerdown = e => {
        e.preventDefault(); g.setPointerCapture(e.pointerId); o.classList.add('lift'); let y0 = e.clientY;
        g.onpointermove = m => {
          let dy = m.clientY - y0; const up = o.previousElementSibling, dn = o.nextElementSibling, step = o.offsetHeight + 8;
          if (dy < -step / 2 && up) { list.insertBefore(o, up); y0 -= step; dy += step; } else if (dy > step / 2 && dn) { list.insertBefore(dn, o); y0 += step; dy -= step; }
          o.style.transform = `translateY(${dy}px)`;
          if (m.clientY > innerHeight - 130) scrollBy(0, 8); else if (m.clientY < 110) scrollBy(0, -8);
        };
        g.onpointerup = g.onpointercancel = () => { o.classList.remove('lift'); o.style.transform = ''; g.onpointermove = g.onpointerup = g.onpointercancel = null; keep(); };
      };
    });
  };
  draw();
}

// ------------------------------------------------------------------ Home: sales line
/** A small line of the last months' sales under the figure. */
function sparkSvg(chart) {
  const v = (chart || []).map(x => +x.v || 0); if (v.length < 3 || Math.max(...v) <= 0) return '';
  const max = Math.max(...v), P = v.map((n, i) => [i * 100 / (v.length - 1), 34 - n / max * 26]);
  let d = `M${P[0]}`; for (let i = 1; i < P.length; i++) { const [a, b] = P[i - 1], [x, y] = P[i], m = (a + x) / 2; d += ` C${m} ${b} ${m} ${y} ${x} ${y}`; }
  return `<svg class="sp" viewBox="0 0 100 40" preserveAspectRatio="none" aria-hidden="true"><path class="f" d="${d} L100 40 L0 40Z"/><path class="ln" d="${d}" vector-effect="non-scaling-stroke"/></svg>`;
}

// ------------------------------------------------------------------ app 1.64: one search for everything (the website's Ctrl+K)
/** What can be opened or started without the shop's data: [group, label, icon, colour, address or function, extra words]. */
function findLocal() {
  const A = [
    canBillAny() && ['New', 'New bill', 'bill', 'blue', () => billChooser(), 'invoice sale cash gst'],
    canCollect() && ['New', 'Collect payment', 'rupee', 'green', '#/collect/new', 'receive money due'],
    can('customers.create') && ['New', 'New customer', 'users', 'violet', () => customerForm(null), 'add party'],
    can('suppliers.create') && ['New', 'New supplier', 'truck', 'orange', () => supplierForm(s => s && s.id && go('#/supplier/' + s.id)), 'add party'],
    can('purchases.create') && ['New', 'New purchase', 'truck', 'orange', '#/buy', 'supplier bill stock in'],
    can('items.create') && ['New', 'New product', 'box', 'teal', () => productForm(it => go('#/item/' + it.id)), 'add item part'],
    ...(svcEdit() ? svcKinds().map(k => ['New', svcW(k).add, svcIc(k), 'teal', '#/service/new' + (k === 'warranty' ? '/warranty' : ''), k === 'warranty' ? 'warranty claim serial' : 'phone repair mobile']) : []),
    svcOn() && ['Pages', 'Sent to company', 'truck', 'teal', '#/service/company', 'warranty claim distributor serial returned'],
    can('expenses.add') && ['New', 'New expense', 'expense', 'rose', '#/expenses', 'spent'],
    can('reminders.send') && ['New', 'New reminder', 'bell', 'orange', '#/reminders/new', 'cheque to do'],
    ['New', 'Calculator', 'calc', 'teal', () => calcOpen(), 'sum total'],
  ].filter(Boolean);
  const P = menuPages(true).map(p => ['Pages', p[1], p[2], p[3], p[4], p[0]]);
  P.push(['Pages', 'Notifications', 'mail', 'blue', '#/notes', 'messages']);
  for (const [k, i, t] of [['profile', 'users', 'blue'], ['company', 'shop', 'blue'], ['look', 'sliders', 'teal'], ['menu', 'menu', 'orange'], ['printer', 'print', 'gray'], ['language', 'globe', 'teal'], ['lock', 'finger', 'violet'], ['app', 'star', 'violet']])
    if (SET_SECS[k]) P.push(['Settings', SET_SECS[k][0], i, t, '#/settings/' + k, 'settings ' + SET_SECS[k][1]]);
  return [...A, ...P];
}
function findScore(x, q) {
  const l = x[1].toLowerCase(), t = String(uiT(x[1])).toLowerCase();
  return l.startsWith(q) || t.startsWith(q) ? 3 : l.split(/\W+/).some(w => w.startsWith(q)) || t.includes(q) ? 2 : (x[5] || '').toLowerCase().includes(q) ? 1 : 0;
}
/** The shop's answer for what was typed; an older shop website has no 'find' yet: its three lists do. */
async function findAsk(q) {
  try { return await api('find', { q }); } catch (e) {
    if (e.status !== 404) throw e;
    const get = (ok, a) => ok ? api(a, { q }).then(r => r.rows.slice(0, 6)).catch(() => []) : [];
    const [customers, suppliers, items] = await Promise.all([get(can('customers.view'), 'customers'), get(can('suppliers.view') || can('purchases.view'), 'suppliers'), get(can('items.view'), 'stock')]);
    return { customers, suppliers, items, bills: [] };
  }
}
let findLast = '';   // typed last time, offered again
function findOpen() {
  if ($('#find') || $('#lockScr') || !S() || !S().token || isRoute()) return;
  menuClose();
  const d = document.createElement('div'); d.id = 'find'; d.setAttribute('role', 'dialog'); d.setAttribute('aria-label', 'Search');
  d.innerHTML = `<div class="f-h"><label class="f-s">${ic('search')}<input type="search" enterkeyhint="search" placeholder="Customer, supplier, product, bill, page" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="Search">${can('items.view') && nativeHas('scanCode') ? `<button type="button" class="f-scan" aria-label="Scan barcode">${ic('scan')}</button>` : ''}</label><button type="button" class="f-x">Close</button></div><div class="f-l"></div>`;
  document.body.appendChild(d);
  const q = $('input', d), box = $('.f-l', d), L = findLocal(); let seq = 0, got = null, acts = [];
  const row = (act, icon, tone, t, sub, right = '', plain = false) => { acts.push(act); return `<button type="button" class="row" data-f="${acts.length - 1}"><span class="mi sm ${tone}">${ic(icon)}</span><span class="grow"><div class="t"${plain ? '' : ' translate="no"'}>${t}</div>${sub ? `<div class="d">${sub}</div>` : ''}</span>${right}</button>`; };
  const bal = (n, owe, adv, none, x) => `<span class="right"><div class="b num ${n > 0.5 ? 'due' : n < -0.5 ? 'adv' : 'muted'}">${Math.abs(n) > 0.5 ? inr(Math.abs(n)) : '—'}</div><small class="muted">${n > 0.5 ? owe : n < -0.5 ? adv : none}</small>${dueDays(x)}</span>`;
  const sec = (t, rows) => rows.length ? `<h4>${t}</h4><div class="list">${rows.join('')}</div>` : '';
  const lastLine = (x, w, none) => x.last_bill ? `<span>${w}</span> ${dago(x.last_bill)}${x.last_total != null ? ' · ' + inr(x.last_total) : ''}` : `<span>${none}</span>`;
  const draw = (state = '') => {
    const v = q.value.trim().toLowerCase(); acts = [];
    const loc = v ? L.map(x => [findScore(x, v), x]).filter(x => x[0]).sort((a, b) => b[0] - a[0]).map(x => x[1]).slice(0, 8) : L;
    const locHtml = g => sec(g, loc.filter(x => x[0] === g).map(x => row(x[4], x[2], x[3], x[1], '', '', true)));
    const R = v.length > 1 && got ? got : { customers: [], suppliers: [], items: [], bills: [] };
    const html = sec(svcKinds().map(k => svcW(k).title).join(' / '), (R.jobs || []).map(j => row('#/service/' + j.id, svcIc(j.kind), 'teal', esc(j.device), `${esc(j.name)}<br>${esc(j.no)}`, `<span class="right"><span class="badge ${(SVC_LOOK[j.status] || SVC_LOOK.received)[2]}">${esc(j.label)}</span></span>`)))
      + sec('Customers', R.customers.map(c => row('#/customer/' + c.id, 'users', 'violet', esc(c.name), `${c.phone ? esc(c.phone) + '<br>' : ''}${lastLine(c, 'Last bill', 'No bills yet')}`, bal(c.balance, 'due', 'advance', 'No due', c))))
      + sec('Suppliers', R.suppliers.map(s => row('#/supplier/' + s.id, 'truck', 'orange', esc(s.name), `${s.phone ? esc(s.phone) + '<br>' : ''}${lastLine(s, 'Last purchase', 'No purchases yet')}`, bal(s.balance, 'we owe', 'they owe us', 'Nothing to pay', s))))
      + sec('Products', R.items.map(i => row('#/item/' + i.id, 'box', 'teal', esc(i.name), esc([i.part, i.brand].filter(Boolean).join(' · ')) + priceLine(i, 'sale'), `<span class="right"><div class="b num">${inr(i.price)}</div><small class="${i.qty > 0 ? 'muted' : 'due'}">${i.qty > 0 ? `<span>${qty(i.qty)}</span> <span>in stock</span>` : 'Out of stock'}</small></span>`)))
      + sec('Bills', R.bills.map(b => row('#/billview/' + b.id, 'bill', 'blue', esc(b.no), `${esc(b.customer)}<br>${dago(b.date)}`, `<span class="right"><div class="b num">${inr(b.total)}</div><small class="${b.due > 0.5 ? 'due' : 'muted'}">${b.due > 0.5 ? `due ${inr(b.due)}` : 'Paid'}</small></span>`)));
    const own = ['New', 'Pages', 'Settings'].map(locHtml).join('');
    box.innerHTML = (state === 'wait' ? '<div class="f-w"></div>' : '') + (state && state !== 'wait' ? `<p class="f-n">${esc(state)}</p>` : '') + html + own + (!html && !own && !state ? '<p class="f-n">Nothing found</p>' : '');
  };
  const ask = debounce(async () => {
    const v = q.value.trim(), my = ++seq; if (v.length < 2) return;
    try { const r = await findAsk(v); if (my !== seq || !d.isConnected) return; got = r; draw(); }
    catch (e) { if (my === seq && d.isConnected) { got = null; draw(e.message); } }
  }, 220);
  q.oninput = () => { seq++; const on = q.value.trim().length > 1; if (!on) got = null; draw(on ? 'wait' : ''); ask(); box.scrollTop = 0; };
  const run = n => { const a = acts[n]; if (a === undefined) return; findLast = q.value.trim(); d.remove(); typeof a === 'function' ? a() : go(a); };
  q.onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); if (q.value.trim()) run(0); } else if (e.key === 'ArrowDown') { const b = $('[data-f]', box); if (b) { e.preventDefault(); b.focus(); } } };
  box.onclick = e => { const b = e.target.closest('[data-f]'); if (b) run(+b.dataset.f); };
  box.onkeydown = e => {
    const all = [...box.querySelectorAll('[data-f]')], i = all.indexOf(document.activeElement);
    if (e.key === 'ArrowDown' && all[i + 1]) all[i + 1].focus(); else if (e.key === 'ArrowUp') (all[i - 1] || q).focus(); else return; e.preventDefault();
  };
  box.addEventListener('touchmove', () => q.blur(), { passive: true });   // the keyboard makes room for the list
  $('.f-x', d).onclick = findClose;
  // app 1.66: scan a barcode, a QR or a serial number — one product opens at once, several are listed (the same search as Stock)
  const scan = $('.f-scan', d);
  if (scan) scan.onclick = async e => {
    e.preventDefault(); q.blur();
    const code = ((await scanCode()) || '').trim(); if (!code || !d.isConnected) return;
    const my = ++seq; q.value = code; got = null; box.innerHTML = '<div class="f-w"></div>';
    try {
      if (imeiShop() || svcOn()) {   // app 1.79: the label of a customer, a supplier or a phone / product taken in
        const f = (await api('label_find', { code })).found; if (my !== seq || !d.isConnected) return;
        if (f) { findLast = ''; d.remove(); return go('#/' + (f.kind === 'job' ? 'service' : f.kind) + '/' + f.id); }
      }
      const r = await api('stock', { q: code }); if (my !== seq || !d.isConnected) return;
      const open = it => { findLast = ''; d.remove(); if (!srv56()) return itemSheet({ ...it, del_ok: !!r.del_ok, del_direct: !!r.del_direct }, () => {}); itemSn = it.sn ? { id: it.id, sn: it.sn } : null; go('#/item/' + it.id); };
      if (r.rows.length === 1 && !(r.rows[0].sn && r.rows[0].sn.match === 'similar')) return open(r.rows[0]);
      acts = [];
      box.innerHTML = r.rows.length ? sec('Products', r.rows.slice(0, 30).map(i => row(() => open(i), 'box', 'teal', esc(i.name), esc([i.part, i.brand].filter(Boolean).join(' · ')) + priceLine(i, 'sale') + snFound(i.sn), `<span class="right"><div class="b num">${inr(i.price)}</div><small class="${i.qty > 0 ? 'muted' : 'due'}">${i.qty > 0 ? `<span>${qty(i.qty)}</span> <span>in stock</span>` : 'Out of stock'}</small></span>`))) : scanMiss(code);
    } catch (x) { if (my === seq && d.isConnected) box.innerHTML = `<p class="f-n">${esc(x.message)}</p>`; }
  };
  q.value = findLast; draw(findLast.length > 1 ? 'wait' : ''); q.focus(); if (findLast) { q.select(); ask(); }
}
function findClose() { const d = $('#find'); if (d) d.remove(); }
document.addEventListener('keydown', e => {   // a keyboard on the phone or tablet
  if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') { e.preventDefault(); $('#find') ? findClose() : findOpen(); }
  else if (e.key === 'Escape' && $('#find')) findClose();
});
addEventListener('hashchange', findClose);
