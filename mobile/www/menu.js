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
const menuDot = () => noteCount > 0 || (menuCounts.reminders && menuCounts.reminders[1] > 0) ? '<span class="mdot"></span>' : '';

/** The menu at the bottom of every page (app.js frame()). */
function navHtml(tab) {
  const st = menuStyle(), on = k => k === tab ? 'on' : '';
  if (st === 'bar') {
    const hide = isRoute() ? [] : menuCfg().hide;
    return `<nav class="tabs m-bar">${(isRoute() ? RC_TABS : TABS).filter(t => t[3]() && (MENU_FIXED.includes(t[0]) || !hide.includes(t[0]))).map(t => `<a href="#/${t[0]}" class="${on(t[0])}">${ic(t[2])}<span>${t[1]}</span></a>`).join('')}</nav>`;
  }
  if (st === 'side') {
    const b = canBillAny();
    return `<nav class="tabs m-side"><button type="button" data-menu>${ic('menu')}<span>Menu</span>${menuDot()}</button>${b ? `<button type="button" class="w" data-newbill>${ic('plus')}<span>New bill</span></button>` : canCollect() ? `<a class="w" href="#/collect">${ic('rupee')}<span>Collect</span></a>` : tab !== 'home' ? `<a class="w" href="#/home">${ic('home')}<span>Home</span></a>` : ''}</nav>`;
  }
  const P = menuPages().filter(p => p[0] !== 'settings'), dock = P.slice(0, 3), link = p => `<a href="${p[4]}" class="${on(p[0])}">${ic(p[2])}<span>${p[1]}</span></a>`;
  const ai = st === 'ai' && voiceOk(), more = `<button type="button" data-menu class="${dock.some(p => p[0] === tab) ? '' : 'on'}" aria-label="Menu">${ic('menu')}<span>Menu</span>${menuDot()}</button>`;
  const mid = `<button type="button" class="mid" ${ai ? 'data-voice aria-label="Ask Billora"' : 'data-quick aria-label="New"'}>${st === 'ai' ? `<i class="orb">${ai ? '<b class="pul"></b>' : ''}${ic(ai ? 'mic' : 'plus')}</i>` : `<i>${ic('plus')}</i>`}</button>`;
  return `<nav class="tabs m-${st}">${dock.slice(0, 2).map(link).join('')}${mid}${dock.slice(2).map(link).join('')}${more}</nav>`;
}
document.addEventListener('click', e => {
  const b = e.target.closest && e.target.closest('nav.tabs button'); if (!b) return;
  if ('menu' in b.dataset) menuOpen();
  else if ('voice' in b.dataset) voiceMode();
  else if ('quick' in b.dataset) quickNew();
  else if ('newbill' in b.dataset) billChooser();
});

/** + in the middle: what can be entered from anywhere. */
function quickNew() {
  plusSheet('New', [['', [
    canBillAny() && { ic: 'bill', t: 'Bill', tone: 'blue', run: () => billChooser() },
    canCollect() && { ic: 'rupee', t: 'Collect', tone: 'green', run: () => go('#/collect') },
    can('purchases.create') && { ic: 'truck', t: 'Purchase', tone: 'orange', run: () => go('#/buy') },
    can('expenses.add') && { ic: 'expense', t: 'Expense', tone: 'rose', run: () => go('#/expenses') },
    can('reminders.send') && { ic: 'bell', t: 'Reminder', tone: 'orange', run: () => go('#/reminders/new') },
    { ic: 'calc', t: 'Calculator', tone: 'teal', run: () => calcOpen() },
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
  d.id = 'drawer'; d.className = 'm-' + st;
  d.innerHTML = `<div class="d-bg"></div><div class="d-in" role="dialog" aria-label="Menu"><a class="d-me" href="#/settings/profile">${logoHtml(s.shop)}<span class="grow">${esc(s.shop.name)}<small>${esc(s.user.name)} · ${st === 'ai' ? `<span class="gold">${esc(edLabel(s.edition))}</span>` : esc(edLabel(s.edition))}</small></span></a>
    <label class="d-s">${ic('search')}<input type="search" placeholder="Find a page" autocomplete="off" aria-label="Find a page"></label>
    <div class="d-l">${P.filter(p => p[0] !== 'settings' && p[0] !== 'learn').map(row).join('')}<hr>${P.filter(p => p[0] === 'settings' || p[0] === 'learn').map((p, i) => row(p, P.length - 2 + i)).join('')}
      <a class="d-i" href="#/notes" style="--d:${P.length}" data-t="notifications">${ic('mail')}<span>Notifications</span>${noteCount ? `<em>${noteCount}</em>` : ''}</a><p class="d-none" hidden>No page with this name</p></div>
    ${uiInfo().change ? `<a class="d-e" href="#/settings/menu">${ic('sliders')}<span>Change the menu</span></a>` : ''}</div>`;
  document.body.appendChild(d);
  const q = $('input', d);
  q.oninput = () => { const v = q.value.trim().toLowerCase(); let n = 0; d.querySelectorAll('.d-i').forEach(a => { const hit = !v || a.dataset.t.includes(v) || a.textContent.toLowerCase().includes(v); a.style.display = hit ? '' : 'none'; n += hit; }); $('.d-none', d).hidden = n > 0; $('hr', d).hidden = !!v; };
  q.onkeydown = e => { if (e.key === 'Enter') { const a = [...d.querySelectorAll('.d-i')].find(x => x.style.display !== 'none'); if (a) a.click(); } };
  $('.d-bg', d).onclick = menuClose;
  d.addEventListener('click', e => { if (e.target.closest('a')) menuClose(); });
  let x0 = null; const box = $('.d-in', d);
  box.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; }, { passive: true });
  box.addEventListener('touchend', e => { if (x0 !== null && e.changedTouches[0].clientX - x0 < -60) menuClose(); x0 = null; }, { passive: true });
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
  const pic = L.bg === 'image' && lookFull() ? store.get('bgphoto', '') : '', glow = L.bg === 'glow' && lookFull() || (st === 'ai' && !pic && L.bg !== 'plain');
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
    look.bg = b.dataset.bg; store.set('look', look); applyLook();
    if (look.bg === 'image' && !store.get('bgphoto', '')) { again(); setTimeout(() => $('#bgfile') && $('#bgfile').click(), 60); } else again();
  });
  const f = $('#bgfile', main);
  if (f) f.onchange = async () => {
    if (!f.files[0]) return;
    try {
      const d = await shrinkPhoto(f.files[0], 1100, 0.72);
      store.set('bgphoto', d);
      if (store.get('bgphoto', '') !== d) throw new Error('This phone has no room for the picture.');
      look.bg = 'image'; store.set('look', look); applyLook(); again(); toast('Background changed');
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
      <div class="card"><h2>Pages in the menu</h2><p class="small muted" style="margin:-4px 0 12px">${st === 'float' || st === 'ai' ? '<span>The first three are at the bottom of the screen, the others under Menu.</span> ' : ''}<span>Hold the dots and move a page up or down.</span></p>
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

// ------------------------------------------------------------------ Home: sales line, Ask Billora
/** A small line of the last months' sales under the figure. */
function sparkSvg(chart) {
  const v = (chart || []).map(x => +x.v || 0); if (v.length < 3 || Math.max(...v) <= 0) return '';
  const max = Math.max(...v), P = v.map((n, i) => [i * 100 / (v.length - 1), 34 - n / max * 26]);
  let d = `M${P[0]}`; for (let i = 1; i < P.length; i++) { const [a, b] = P[i - 1], [x, y] = P[i], m = (a + x) / 2; d += ` C${m} ${b} ${m} ${y} ${x} ${y}`; }
  return `<svg class="sp" viewBox="0 0 100 40" preserveAspectRatio="none" aria-hidden="true"><path class="f" d="${d} L100 40 L0 40Z"/><path class="ln" d="${d}" vector-effect="non-scaling-stroke"/></svg>`;
}
const ASK_HINTS = ['“today\'s sales”', '“2 Amaron 35Ah for Ravi, UPI”', '“Ravi balance”', '“open stock”'];
const askBar = () => menuStyle() === 'ai' && voiceOk() ? `<button type="button" class="askb" id="askb"><span class="orb">${ic('mic')}</span><span class="grow"><b>Ask Billora</b><small>${ASK_HINTS[0]}</small></span><span class="wv">${[0, 1, 2, 3, 4].map(n => `<i style="--n:${n}"></i>`).join('')}</span></button>` : '';
function askWire() {
  const b = $('#askb'); if (!b) return;
  b.onclick = () => voiceMode();
  let i = 0; const t = setInterval(() => { if (!b.isConnected) return clearInterval(t); $('small', b).textContent = ASK_HINTS[++i % ASK_HINTS.length]; }, 3200);
}
