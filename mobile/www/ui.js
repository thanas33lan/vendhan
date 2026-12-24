/*
 * App 1.56 — the new look: Home with Collect and Bill in front, a report behind every tile, "+" sheets with round buttons,
 * one Sort button on every list, reminders that take the payment, quotations / proforma / challans, and the product page.
 * Loaded before app.js and uses its helpers ($, ic, esc, sheet, api …); uiRoutes() at the end of app.js adds the screens.
 */

// ------------------------------------------------------------------ shared pieces
/** The shop's website knows the 1.56 actions (older ones: the app keeps the old way). */
const srv56 = () => !!(S() && Array.isArray(S().tiles));
const tileOk = k => srv56() && S().tiles.includes(k) && (!S().perms || !('mobile.reports' in S().perms) || can('mobile.reports'));
const calm = () => true;   // app 1.65.1: no animations in the app (the user: not professional) — figures, menus and lists show at once
const dayPlus = n => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d); };

/** Round tinted button with its word below: {ic, t, tone, id | href | act, sub}. */
const roundBtn = (b, i) => {
  const inner = `<span class="rb-i ${b.tone || 'blue'}">${ic(b.ic)}</span><span class="rb-t">${esc(b.t)}</span>`;
  return b.href ? `<a class="rb" style="--d:${i}" href="${esc(b.href)}"${b.blank ? ' target="_blank"' : ''}>${inner}</a>` : `<button type="button" class="rb" style="--d:${i}" ${b.id ? `id="${b.id}"` : `data-act="${i}"`}>${inner}</button>`;
};
const roundRow = list => { const L = list.filter(Boolean); return L.length ? `<div class="rbs" style="--n:${Math.min(5, L.length)}">${L.map(roundBtn).join('')}</div>` : ''; };
/** The "+" sheet: groups of round buttons. groups = [[heading, [{ic, t, tone, href | run}]]]; empty ones are left out. */
function plusSheet(title, groups) {
  const G = groups.map(([h, L]) => [h, L.filter(Boolean)]).filter(([, L]) => L.length), flat = G.flatMap(([, L]) => L);
  let n = 0;
  const card = sheet(`<h3>${esc(title)}</h3>${G.map(([h, L]) => `<div class="ps-g">${h ? `<div class="ps-h">${esc(h)}</div>` : ''}<div class="rbs grid">${L.map(b => roundBtn({ ...b, href: '' }, n++)).join('')}</div></div>`).join('')}`);
  card.querySelectorAll('[data-act]').forEach(b => b.onclick = async () => {
    const x = flat[+b.dataset.act];
    if (x.href && x.blank) { await closeSheet(); window.open(x.href, '_system'); return; }
    await closeSheet();
    if (x.href) go(x.href); else x.run();
  });
}
const plusBtn = (id = 'plus') => `<button type="button" class="btn plusb" id="${id}" aria-label="More options">${ic('plus')}</button>`;

/** One Sort button per list; the choice is remembered on this phone. key e.g. 'customers', opts [[value, label]], the first is the default. */
const sortGet = (key, opts) => { const v = store.get('sort.' + key, ''); return opts.some(o => o[0] === v) ? v : opts[0][0]; };
/** App 1.69.1: the dates chosen on a list's sort button, per list, until the app is closed: {p, from, to}. */
const LIST_DATES = [['', 'All dates'], ['today', 'Today'], ['yday', 'Yesterday'], ['7', 'Last 7 days'], ['month', 'This month'], ['last', 'Last month'], ['custom', 'Choose dates']];
const listDates = {};
function listRange(key) {   // ['', ''] = all dates
  const d = listDates[key], t = ymd(new Date()); if (!d || !d.p) return ['', ''];
  if (d.p === 'custom') return [d.from, d.to];
  const [f, to] = periodRange(d.p); return [f, to || t];
}
const listDateName = key => { const d = listDates[key]; if (!d || !d.p) return ''; if (d.p !== 'custom') return LIST_DATES.find(x => x[0] === d.p)[1]; return d.from === d.to ? dmy(d.from) : dmy(d.from) + ' – ' + dmy(d.to); };
const sortText = (key, opts) => [listDateName(key), (opts.find(o => o[0] === sortGet(key, opts)) || opts[0])[1]].filter(Boolean).join(' · ');
/** What a list of some dates adds up to. */
const listSum = (L, word) => L.length ? `<p class="lsum"><span>${L.length >= 500 ? 'First 500' : L.length} ${L.length === 1 ? word.replace(/s$/, '') : word}</span><b class="num">${inr2(L.reduce((t, b) => t + b.total, 0))}</b></p>` : '';
/** dates: the name of the list's date ("Bill date") — the same button then filters by it too. */
const sortBtn = (key, opts, dates = '') => `<button type="button" class="sortb ${dates && listDateName(key) ? 'on' : ''}" data-sort="${key}">${ic('sortic', 'sm')}<span>${esc(dates ? sortText(key, opts) : (opts.find(o => o[0] === sortGet(key, opts)) || opts[0])[1])}</span></button>`;
function sortWire(root, key, opts, reload, dates = '') {
  const b = $(`[data-sort="${key}"]`, root); if (!b) return;
  if (!dates) { b.onclick = () => radioSheet('Sort by', opts, sortGet(key, opts), v => { store.set('sort.' + key, v); $('span', b).textContent = opts.find(o => o[0] === v)[1]; reload(v); }); return; }
  b.onclick = () => {
    const d = listDates[key] || { p: '' }, t = ymd(new Date());
    const card = sheet(`<h3>Filter and sort</h3><h4 class="sfh">${esc(dates)}</h4><div class="sfd">${chipGroup('ld', LIST_DATES, d.p)}</div>
      <div class="dates" ${d.p === 'custom' ? '' : 'hidden'}><label class="field"><span>From</span><input type="date" name="f" max="${t}" value="${d.from || t}" data-nofocus="1"></label><label class="field"><span>To</span><input type="date" name="t" max="${t}" value="${d.to || t}" data-nofocus="1"></label></div>
      <h4 class="sfh">Sort by</h4><div class="radios">${opts.map(([v, l]) => `<button type="button" class="rad ${v === sortGet(key, opts) ? 'on' : ''}" data-v="${esc(v)}"><span class="grow"><b>${esc(l)}</b></span><i></i></button>`).join('')}</div>
      <button class="btn" data-close style="margin-top:12px">Done</button>`);
    const box = $('.dates', card), [f, to] = box.querySelectorAll('input');
    const use = () => { $('span', b).textContent = sortText(key, opts); b.classList.toggle('on', !!listDateName(key)); reload(); };   // the list changes at once, behind the sheet
    const own = () => { if (!f.value || !to.value) return; listDates[key] = { p: 'custom', from: f.value < to.value ? f.value : to.value, to: f.value < to.value ? to.value : f.value }; use(); };
    wireChips(card, (k, v) => { box.hidden = v !== 'custom'; if (v === 'custom') return own(); listDates[key] = { p: v }; use(); });
    f.onchange = own; to.onchange = own;
    card.querySelectorAll('.rad').forEach(x => x.onclick = () => { card.querySelectorAll('.rad').forEach(y => y.classList.toggle('on', y === x)); store.set('sort.' + key, x.dataset.v); use(); });
  };
}
/** A list to choose one from, with round marks (like the report's period). */
function radioSheet(title, opts, val, pick) {
  const card = sheet(`<h3>${esc(title)}</h3><div class="radios">${opts.map(([v, l, s]) => `<button type="button" class="rad ${v === val ? 'on' : ''}" data-v="${esc(v)}"><span class="grow"><b>${esc(l)}</b>${s ? `<small>${esc(s)}</small>` : ''}</span><i></i></button>`).join('')}</div>`);
  card.querySelectorAll('[data-v]').forEach(b => b.onclick = async () => {
    card.querySelectorAll('.rad').forEach(x => x.classList.toggle('on', x === b));
    if (!calm()) await new Promise(ok => setTimeout(ok, 130));
    await closeSheet(); pick(b.dataset.v);
  });
}

/** Figures count up once when they appear: <span data-up="1234.5" data-f="inr|short|int">. */
function countUps(root) {
  const F = { inr: v => inr(Math.round(v)), inr2, short, int: v => Math.round(v).toLocaleString('en-IN'), qty: v => qty(v) };
  root.querySelectorAll('[data-up]').forEach(el => {
    const to = +el.dataset.up, f = F[el.dataset.f] || F.inr, end = el.dataset.f === 'inr' && Math.abs(to % 1) > 0.004 ? inr2(to) : f(to);
    el.removeAttribute('data-up');
    if (calm() || document.hidden || !to) { el.textContent = end; return; }
    const t0 = performance.now(), ms = 650;
    const step = t => {
      if (!el.isConnected) return;
      const k = Math.min(1, (t - t0) / ms);
      el.textContent = k < 1 ? f(to * (1 - Math.pow(1 - k, 3))) : end;
      if (k < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
    setTimeout(() => { el.textContent = end; }, ms + 200);   // a sleeping screen never leaves a half-counted figure
  });
}
const up = (v, f = 'inr') => `<span data-up="${+v || 0}" data-f="${f}">${f === 'short' ? short(+v || 0) : f === 'int' ? Math.round(+v || 0) : f === 'qty' ? qty(+v || 0) : inr2(+v || 0)}</span>`;

/** A file of the shop (Excel / PDF link): the phone's share menu, or opened by the phone. */
async function fileShare(r, mime) {
  if (mime !== 'application/pdf' && nativeHas('shareFile')) { window.BilloraNative.shareFile(r.url, r.file, r.text || '', r.phone || '', mime); toast('Opening share…'); return; }
  if (mime === 'application/pdf' && nativeHas('sharePdf')) { window.BilloraNative.sharePdf(r.url, r.file, r.text || '', r.phone || ''); toast('Opening share…'); return; }
  window.open(r.url, '_system');
}

// ------------------------------------------------------------------ Home
const TILE_LOOK = {   // kind: [icon, tone, word]
  sales: ['bill', 'blue', 'Sales'], collected: ['wallet', 'green', 'Collected'], profit: ['chart', 'violet', 'Gross profit'], gst: ['percent', 'teal', 'GST on sales'],
  dues: ['users', 'red', 'Pending dues'], purchases: ['truck', 'orange', 'Purchases'], expenses: ['expense', 'rose', 'Expenses'],
  stock: ['box', 'teal', 'Stock'], low: ['alert', 'orange', 'Running low'], out: ['x', 'red', 'Out of stock'],
};
/** One figure on Home; opens its report (older shop websites: the list it opened before). */
function homeTile(kind, html, sub, old, cls = '') {
  const [icon, tone, word] = TILE_LOOK[kind], href = tileOk(kind) ? '#/tile/' + kind : old || '', tag = href ? 'a' : 'div';
  return `<${tag} class="tile t2" ${href ? `href="${href}"` : ''}><span class="mi sm ${tone}">${ic(icon)}</span><div class="l">${word}</div><div class="v ${cls}">${html}</div><div class="s">${sub}</div></${tag}>`;
}
const canBillAny = () => can('bills.create') || ((S().docs || []).length > 0);
const canCollect = () => can('payments.receive') && can('customers.view');
function frontBtns() {   // app 1.59: two separate buttons, under the reminders (look: app 1.61)
  const c = canCollect(), b = canBillAny();
  if (!c && !b) return '';
  return `<div class="front ${c && b ? '' : 'one'}">
    ${c ? `<a class="gb collect" href="#/collect"><span class="gb-i">${ic('rupee')}</span><span>Collect</span></a>` : ''}
    ${b ? `<button type="button" class="gb bill" id="fbill"><span class="gb-i">${ic('bill')}</span><span>Bill</span></button>` : ''}</div>`;
}
const DOC_LOOK = { quote: ['file', 'violet', 'Quotation', 'Price offer'], proforma: ['draft', 'teal', 'Proforma invoice', 'Before the bill'], challan: ['truck', 'orange', 'Delivery challan', 'Goods go now, bill later'] };
/** What this login may make: bills by "Make bills", the others by "Make quotations". cust = already chosen on their page. */
function billKinds() {
  return [
    can('bills.create') && ['cash', 'cash', 'green', 'Cash bill', 'No GST'],
    can('bills.create') && gstOn() && ['gst', 'bill', 'blue', 'GST invoice', 'Tax invoice'],
    ...(S().docs || []).map(k => [k, DOC_LOOK[k][0], DOC_LOOK[k][1], DOC_LOOK[k][2], DOC_LOOK[k][3]]),
  ].filter(Boolean);
}
function billChooser(cust) {
  const K = billKinds(), last = store.get('billLast', ''), all = !cust && !/^#\/bills/.test(location.hash);   // all: the Billing page, not only in the ☰ menu (app 1.69.2)
  const start = k => { store.set('billLast', k); billFor = cust || null; go('#/bill/' + k); };
  if (!K.length) return toast('Your login may not make bills. Ask the admin.');
  if (K.length === 1 && !photoBillOk()) return start(K[0][0]);
  const card = sheet(`<h3>${cust ? 'New for ' + esc(cust.name) : 'What do you want to make?'}</h3><div class="bk">${K.map(([k, i, tone, t, s], n) => `<button type="button" class="bkb" style="--d:${n}" data-k="${k}">
      <span class="mi ${tone}">${ic(i)}</span><span class="grow"><b>${t}</b><small>${s}</small></span>${k === last ? '<em>Last used</em>' : ''}</button>`).join('')}
    ${photoBillOk() && !cust ? `<button type="button" class="bkb" style="--d:${K.length}" data-photo><span class="mi violet">${ic('spark')}</span><span class="grow"><b>Bill from a photo</b><small>The AI reads the list</small></span></button>` : ''}
    ${all ? `<button type="button" class="bkb" style="--d:${K.length + 1}" data-bills><span class="mi orange">${ic('rows')}</span><span class="grow"><b>Billing</b><small>See all bills</small></span></button>` : ''}</div>
    ${!cust && can('quotes.view') && srv56() ? `<button type="button" class="linkrow" data-docs>${ic('file')}<span class="grow">Saved quotations and challans</span>${ic('back', 'chev')}</button>` : ''}`);
  card.querySelectorAll('[data-k]').forEach(b => b.onclick = async () => { await closeSheet(); start(b.dataset.k); });
  if ($('[data-photo]', card)) $('[data-photo]', card).onclick = async () => { await closeSheet(); go('#/bill/' + (gstOn() ? 'gst' : 'cash') + '/photo'); };
  if ($('[data-bills]', card)) $('[data-bills]', card).onclick = async () => { await closeSheet(); go('#/bills'); };
  if ($('[data-docs]', card)) $('[data-docs]', card).onclick = async () => { await closeSheet(); go('#/docs'); };
}

/** Reminders on Home: the three that matter most, then "See all". */
const HOME_REMS = 2;   // app 1.65: a short card; the rest under See all
function homeReminders(b) {
  if (!b.collect && !b.pay && !can('reminders.view')) return '';
  const T = b.tasks || [], late = T.filter(t => t.days < 0).length, n = T.length;
  const rows = T.slice(0, HOME_REMS).map(t => `<div class="hrw"><button type="button" class="hr" data-task="${t.id}"><span class="mi sm ${t.days < 0 ? 'red' : 'orange'}">${ic(KIND_ICON[t.kind] || 'bell')}</span>
      <span class="grow"><b>${esc(t.party || t.title || t.text)}</b><small class="${t.days < 0 ? 'due' : ''}">${t.amount && t.party ? inr2(t.amount) + ' · ' : ''}${t.date ? `${dmy(t.date)}${t.days ? ` · <span>${lateT(t)}</span>` : ' · <span>today</span>'}` : esc(t.when)}${t.repeat !== 'none' ? ' · every ' + t.repeat : ''}</small></span>${ic('back', 'chev')}</button></div>`).join('');
  // app 1.65: no To collect / To pay boxes here — the big Collect button is right above, To pay is on Reminders
  const sum = (b.collect && b.collect.count) || (b.pay && b.pay.count);
  return `<div class="card hrem"><h2>${ic('bell')}Reminders${n ? ` <span class="cnt ${late ? 'late' : ''}">${n}</span>` : ''}${can('reminders.send') ? `<a class="more" href="#/reminders/new">${ic('plus', 'sm')}New</a>` : ''}</h2>
    ${rows || `<p class="small muted" style="margin:0 0 6px">All clear for today 🎉</p>`}
    ${n > HOME_REMS ? `<a class="seeall" href="#/reminders">See all ${n}${late ? ` · ${late} overdue` : ''}${ic('back', 'chev')}</a>` : n || sum ? `<a class="seeall" href="#/reminders">Open reminders${ic('back', 'chev')}</a>` : ''}</div>`;
}
/** The full reminder row behind a short one. */
async function taskById(id) {
  const rows = (await api('tasks')).rows || [];
  return rows.find(r => r.id === id) || null;
}

async function homeScreen() {
  const main = frame('home');
  setTimeout(maybeAskReview, 2500);
  const [from, to] = dashRange();
  const briefP = api('brief').catch(() => null);   // older shop website: no brief, no card
  main.innerHTML = `<div class="skel" style="height:140px;margin-top:30px"></div>${frontBtns()}<div class="skel" style="height:110px"></div><div class="tiles"><div class="skel"></div><div class="skel"></div><div class="skel"></div><div class="skel"></div></div>`;
  if ($('#fbill')) $('#fbill').onclick = () => billChooser();
  let d;
  try { d = await api('dashboard', { from, to }); } catch (e) { return showError(main, e, routes.home); }
  if (!main.isConnected) return;
  const R = d.range || {}, rs = R.sales, plabel = periodLabel(from, to), hr = new Date().getHours();
  if (nativeHas('setWidget')) {   // app 1.30: the home-screen widget gets today's figures (it also asks the shop by itself)
    const cfg = JSON.stringify({ base: S().base, token: S().token });
    api('closing').then(c => { if (c && c.widget) window.BilloraNative.setWidget(JSON.stringify(c.widget), cfg); }).catch(() => {});
  }
  const heroTag = tileOk('sales') ? 'a' : 'div';
  const sp = d.sales ? sparkSvg(d.sales.chart) : '', tall = sp ? ' tall' : '';   // app 1.63: the big figure is on top, with the last months as a line
  let t = '', top = '';
  if (rs) top += `<${heroTag} class="tile hero${tall}" ${heroTag === 'a' ? 'href="#/tile/sales"' : ''}>${sp}<div class="l">Sales · ${esc(plabel)}</div><div class="v">${up(rs.total)}</div>
      <div class="s">${rs.bills} bill${rs.bills === 1 ? '' : 's'}${rs.bills ? ' · avg ' + inr(rs.avg) : ''}${d.sales ? ` · today ${inr(d.sales.today)}` : ''}</div>${heroTag === 'a' ? '<span class="go">›</span>' : ''}</${heroTag}>`;
  else if (d.sales) top += `<div class="tile hero${tall}">${sp}<div class="l">Today's sales</div><div class="v">${up(d.sales.today)}</div><div class="s">${d.sales.bills_today} bill${d.sales.bills_today === 1 ? '' : 's'} today · ${inr(d.sales.month)} this month</div></div>`;
  if (rs) t += homeTile('collected', up(rs.collected, 'short'), 'cash + payments', '', 'adv');
  if (rs && rs.profit !== undefined) t += homeTile('profit', up(rs.profit, 'short'), 'sales − cost of goods', '', rs.profit < 0 ? 'due' : '');
  if (d.pending) t += homeTile('dues', up(d.pending.total, 'short'), d.pending.customers + ' customers', '#/customers/due', 'due');
  if (rs && rs.gst) t += homeTile('gst', up(rs.gst, 'short'), 'CGST + SGST + IGST');
  if (R.purchases) t += homeTile('purchases', up(R.purchases.total, 'short'), esc(plabel), '#/purchases');
  else if (d.purchases) t += homeTile('purchases', up(d.purchases.month, 'short'), 'This month', '#/purchases');
  if (R.expenses) t += homeTile('expenses', up(R.expenses.total, 'short'), esc(plabel), '#/expenses');
  if (d.stock) menuCounts.stock = d.stock.low || 0;
  if (d.stock) t += homeTile('low', up(d.stock.low, 'int'), 'products', '#/stock/low', 'warn') + homeTile('out', up(d.stock.out, 'int'), 'products', '#/stock/out', 'due');
  const quick = roundRow([
    can('purchases.create') && { ic: 'truck', t: 'Purchase', tone: 'orange', href: '#/buy' },
    can('expenses.view') && { ic: 'expense', t: 'Expenses', tone: 'rose', href: '#/expenses' },
    can('books.view') && { ic: 'bank', t: 'Cash & Bank', tone: 'green', href: '#/cash' },
    can('quotes.view') && srv56() && { ic: 'file', t: 'Quotes', tone: 'violet', href: '#/docs' },
    repOk() && { ic: 'chart', t: 'Reports', tone: 'blue', href: '#/reports' },
  ]);
  main.innerHTML = `<p class="muted small greet" style="margin:4px 0 0"><a href="#/me" class="greet" aria-label="My work">${S().user.photo && /^data:image\//.test(S().user.photo) ? `<img class="gav" src="${S().user.photo}" alt="">` : ''}Good ${hr < 12 ? 'morning' : hr < 17 ? 'afternoon' : 'evening'}, ${esc(S().user.name)}</a> · ${dmy(d.today)}</p>
    ${top ? `<div class="hometop tiles rise">${top}</div>` : ''}${learnCard()}<div id="payin"></div><div id="bankin"></div>${frontBtns()}<div id="brief"><div class="skel" style="height:110px"></div></div>${quick ? `<div class="card qk">${quick}</div>` : ''}
    ${t ? `<button class="period-line" id="pline">${ic('cal', 'sm')} ${esc(plabel)} <span class="small muted">· change</span>${R.from ? '' : ' · update the shop\'s website for period charts'}</button><div class="tiles rise">${t}</div>` : ''}`;
  countUps(main);
  if ($('#fbill')) $('#fbill').onclick = () => billChooser();
  if ($('#pline')) $('#pline').onclick = filterSheet;
  learnWire(main); payinCard(); bankCard();
  briefP.then(b => {
    const box = $('#brief'); if (!box) return;
    if (!b) { box.innerHTML = ''; return; }
    menuCounts.reminders = [(b.tasks || []).length, (b.tasks || []).filter(x => x.days < 0).length];
    box.innerHTML = homeReminders(b);
    const full = async id => { const r = await taskById(+id); if (!r) { toast('This reminder is already closed.'); routes.home(); } return r; };
    box.querySelectorAll('[data-task]').forEach(x => x.onclick = async () => {
      x.classList.add('busy');
      try { const r = await full(x.dataset.task); if (r) taskSheet(r, () => routes.home()); }
      catch (e) { toast(e.message); } finally { x.classList.remove('busy'); }
    });
  });
}

// ------------------------------------------------------------------ Collect: what was collected (#/collect), then Collect from customer (#/collect/new)
const MODE_LOOK = { Cash: ['cash', 'green'], UPI: ['qr', 'violet'], Card: ['idcard', 'blue'], Bank: ['bank', 'teal'], Cheque: ['file', 'orange'] };
const modeLook = m => MODE_LOOK[m] || ['wallet', 'gray'];
const clock = t => { const [h, m] = t.split(':'); return (h % 12 || 12) + ':' + m + (h < 12 ? ' AM' : ' PM'); };
let collectSlip = null;   // the receipt of the payment just saved, shown on the Collect page
const collectScreen = a => a === 'new' || !S().collections || payinFor ? collectPick() : collectPage();   // an older shop website: straight to the customers

async function collectPage() {
  const main = frame('home', { back: true, title: 'Collect', sub: 'Money received' });
  if (!canCollect()) return showError(main, new Error('Your login may not receive payments. Ask the admin.'));
  let from = '', to = '', mode = '', wait = false, seq = 0;
  main.innerHTML = `${periodBar('collect', 'today', (f, t) => { from = f; to = t; mode = ''; wait = false; load(); })}<div id="chero"><div class="skel" style="height:148px"></div></div>
    <div class="cacts"><a class="gb collect cgo" href="#/collect/new"><span class="gb-i">${ic('rupee')}</span><span>Collect from customer</span></a>
      ${can('customers.create') ? `<button type="button" class="cnew" id="cnew">${ic('plus')}<span>New customer</span></button>` : ''}</div><div id="cbody"></div>`;
  if ($('#cnew')) $('#cnew').onclick = () => collectNew('');
  if (collectSlip) { const sl = collectSlip; collectSlip = null; setTimeout(() => custSlipSheet(sl), 350); }
  const load = async () => {
    const my = ++seq, hero = $('#chero'), body = $('#cbody');
    let r;
    try { r = await api('collections', { from, to, mode }); } catch (e) { if (my === seq && body.isConnected) { hero.innerHTML = ''; showError(body, e, load); } return; }
    if (my !== seq || !body.isConnected) return;
    const W = r.awaiting && r.awaiting.count ? r.awaiting : null, diff = Math.round(r.total - r.prev.total), one = from === to;
    const prevT = r.prev.from === r.prev.to ? dmy(r.prev.from) : dmy(r.prev.from) + ' – ' + dmy(r.prev.to);
    hero.innerHTML = `<div class="tile hero chero"><div class="l">${r.own ? 'Collected by you' : 'Total collected'}</div><div class="v">${up(r.total)}</div>
        <div class="s">${r.count} collection${r.count === 1 ? '' : 's'}${r.prev.total > 0 && diff ? ` · <b>${diff > 0 ? '▲' : '▼'} ${inr(Math.abs(diff))}</b> <span>${diff > 0 ? 'more than' : 'less than'}</span> ${prevT}` : ''}</div>
        <div class="cgrid2"><div><span>Old balance</span><b>${inr2(r.old_dues)}</b></div><div><span>With bills</span><b>${inr2(r.on_bills)}</b></div></div></div>`;
    countUps(hero);
    const rows = wait && W ? W.rows : r.rows, days = {};
    rows.forEach(x => (days[x.date] ||= []).push(x));
    const all = wait || (mode ? (r.modes.find(m => m.name === mode) || { n: 0 }).n : r.count) <= rows.length;
    const line = x => {
      const [icon, tone] = modeLook(x.mode), what = x.src === 'bill' ? 'With bill ' + esc(x.bill_no) : x.bill_no ? 'For bill ' + esc(x.bill_no) : 'Old balance';
      return `<div class="crow"><button type="button" class="cr" data-r="${rows.indexOf(x)}"><span class="mi sm ${tone}">${ic(icon)}</span>
          <span class="grow"><b>${esc(x.customer)}</b><small>${esc(x.mode)}${x.time ? ' · ' + clock(x.time) : ''} · <span>${what}</span></small></span>
          <span class="right"><b class="num ${x.status === 'awaiting' || x.status === 'needs_correction' ? 'cw' : 'adv'}">${inr2(x.amount)}</b>${x.status === 'needs_correction' ? '<small class="due">Needs correction</small>' : x.status === 'awaiting' ? '<small class="cw">Awaiting</small>' : x.status === 'verified' ? '<small class="adv">Verified</small>' : ''}</span></button>
        ${r.route && (x.by || x.place) ? `<div class="cwho">${x.by ? `<span>${ic('users', 'sm')}${esc(x.by)}</span>` : ''}${x.place ? `<a target="_blank" rel="noopener" href="${mapUrl(x.place.lat, x.place.lng)}">${ic('pin', 'sm')}Location</a>` : ''}</div>` : ''}</div>`;
    };
    body.innerHTML = `${r.modes.length ? `<div class="card cmodes"><div class="seg">${r.modes.map(m => `<i style="flex:${Math.max(m.v, r.total / 60)};background:var(--t-${modeLook(m.name)[1]}, var(--muted))"></i>`).join('')}</div>
        <div class="cmg ${r.modes.length % 2 ? '' : 'two'}">${r.modes.map(m => `<button type="button" class="cm ${mode === m.name && !wait ? 'on' : ''}" data-m="${esc(m.name)}" aria-pressed="${mode === m.name && !wait}"><span class="k"><i style="background:var(--t-${modeLook(m.name)[1]}, var(--muted))"></i>${esc(m.name)}</span><b>${inr2(m.v)}</b><small>${m.n} time${m.n === 1 ? '' : 's'}</small></button>`).join('')}</div></div>` : ''}
      ${W ? `<button type="button" class="card cwait ${wait ? 'on' : ''}" id="cwait" aria-pressed="${wait}">${ic('alert')}<span class="grow"><b>${inr2(W.total)} awaiting verification</b><small>${W.count} from route staff · not in the total yet</small></span><em>${wait ? 'Show all' : 'Show'}</em></button>` : ''}
      ${rows.length ? `<div class="chead"><h2>${wait ? 'Awaiting verification' : mode ? esc(mode) + ' collections' : 'Collections'}</h2>${mode && !wait ? '<button type="button" class="btn light sm" id="callm">Show all</button>' : ''}</div>
        ${Object.entries(days).map(([d, L]) => `${one ? '' : `<div class="cday"><span>${dlong(d)}</span>${all ? `<b>${inr2(L.reduce((t, x) => t + x.amount, 0))}</b>` : ''}</div>`}<div class="card clist">${L.map(line).join('')}</div>`).join('')}
        ${all ? '' : `<p class="small muted" style="text-align:center">Latest ${rows.length} shown. Choose a shorter period to see the rest.</p>`}`
        : `<div class="card empty">${ic('wallet')}<p>Nothing collected in this period</p></div>`}`;
    body.querySelectorAll('[data-m]').forEach(b => b.onclick = () => { mode = mode === b.dataset.m && !wait ? '' : b.dataset.m; wait = false; load(); });
    if ($('#callm')) $('#callm').onclick = () => { mode = ''; load(); };
    if ($('#cwait')) $('#cwait').onclick = () => { wait = !wait; mode = ''; load(); };
    body.querySelectorAll('[data-r]').forEach(b => b.onclick = async () => {
      const x = rows[+b.dataset.r];
      if (x.src === 'bill') return can('bills.view') ? go('#/billview/' + x.bill_id) : toast('Your login may not open bills.');
      if (x.src === 'route') return go('#/customer/' + x.customer_id);
      b.classList.add('busy');
      try { custSlipSheet((await api('customer_slip', { id: x.id })).slip); } catch (e) { toast(e.message); } finally { b.classList.remove('busy'); }
    });
  };
}
/** A payment was saved from the Collect screens: back on the Collect page at today, with the receipt. */
function collectDone(p) {
  collectSlip = p.slip || null; sessionStorage.removeItem('pb:collect');
  stack = ['#/home']; go('#/collect');
}
/** A new customer account (with its old balance), then the money received at once. */
function collectNew(name, money, after = collectDone) {
  customerForm(null, { name, onSaved: async c => {
    try { const x = await api('customer', { id: c.id }); paymentForm(x.customer, x.bills, after, money); } catch (e) { toast(e.message); }
  } });
}

async function collectPick() {
  const main = frame('home', { back: true, title: 'Collect money', sub: 'Choose the customer' });
  if (!canCollect()) return showError(main, new Error('Your login may not receive payments. Ask the admin.'));
  const opts = [['due', 'Highest due'], ['recent', 'Recent first'], ['az', 'A – Z']];
  let money = payinTake();   // app 1.62: UPI money that came in, looking for its customer
  let q = '', seq = 0;
  main.innerHTML = `<div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Name, phone${featOn('vehicles') ? ' or vehicle' : ''}"></div>${sortBtn('collect', opts)}</div><div id="res"><div class="spin"></div></div>`;
  if (money) main.insertAdjacentHTML('afterbegin', `<div class="card paymoney">${ic('rupee')}<span class="grow"><b>${inr2(money.amount)}${money.from ? ' · ' + esc(money.from) : ''}</b><small>Tap the customer who paid this</small></span>${can('bills.create') ? `<button type="button" class="btn light sm" data-mkbill style="width:auto;flex:none">${ic('bill', 'sm')}Make a bill</button>` : ''}</div>`);
  if (money && $('[data-mkbill]')) $('[data-mkbill]').onclick = () => moneyBill(payinMoney(money.m));
  const saved = async p => { if (S().collections) return collectDone(p); money = null; $('.paymoney')?.remove(); await load(); if (p.slip) custSlipSheet(p.slip); };
  const load = async () => {
    const res = $('#res'), my = ++seq;
    try {
      const r = await api('customers', { q, sort: sortGet('collect', opts), latest: 1 });   // latest bills / payments on top (Collect only)
      if (my !== seq || !res.isConnected) return;
      const rows = r.rows, dueN = rows.filter(c => c.balance > 0.5);
      res.innerHTML = (!q && dueN.length ? `<div class="csum"><span>${dueN.length}${rows.length >= 300 ? '+' : ''} customers to collect from</span><b>${inr(dueN.reduce((t, c) => t + c.balance, 0))}</b></div>` : '')
        + (rows.length ? `<div class="list">${rows.map((c, i) => `<button class="row" data-i="${i}"><span class="av">${esc(initials(c.name))}</span>
          <span class="grow"><div class="t">${esc(c.name)}</div><div class="d">${[esc(c.phone || ''), c.last_bill ? '<span>last bill</span> ' + dago(c.last_bill) : ''].filter(Boolean).join('<br>')}</div></span>
          <span class="right"><div class="b num ${c.balance > 0.5 ? 'due' : c.balance < -0.5 ? 'adv' : 'muted'}">${Math.abs(c.balance) > 0.5 ? inr(Math.abs(c.balance)) : '—'}</div>${dueDays(c)}
          <span class="badge ok">Collect</span></span></button>`).join('')}</div>` : '<div class="card empty">No customers found</div>');
      if (can('customers.create') && (q ? mkNewWanted(rows, q) : !rows.length)) { res.insertAdjacentHTML('beforeend', mkNewRow('customer', q)); $('[data-mknew]', res).onclick = () => collectNew(q, money, saved); }
      res.querySelectorAll('[data-i]').forEach(b => b.onclick = async () => {
        const c = rows[+b.dataset.i]; b.classList.add('busy');
        try { const x = await api('customer', { id: c.id }); paymentForm(x.customer, x.bills, saved, money); }
        catch (e) { toast(e.message); } finally { b.classList.remove('busy'); }
      });
    } catch (e) { showError(res, e, load); }
  };
  sortWire(main, 'collect', opts, load);
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  load();
}

// ------------------------------------------------------------------ reminders: Done = payment into the ledger, or another date
const taskSide = r => r.party_key ? r.party_key[0] : '';
/** The money can be entered from the reminder: any kind (To-do too, app 1.58) with a customer or supplier, and this login may enter it. */
const taskPays = r => srv56() && !r.loan && taskSide(r) && can(taskSide(r) === 'c' ? 'payments.receive' : 'suppliers.pay');
/** … and "Done" asks for it. A to-do without an amount ("Order oil") is simply done; its money has a button of its own. */
/** What it asks for: its amount, or all the customer owes when none was typed (app 1.67: the server keeps it at today's balance). */
const taskAmt = r => r.amount ?? r.due ?? 0;
const taskAsks = r => taskPays(r) && (r.kind !== 'task' || r.amount > 0);
const payWord = side => side === 'c' ? 'Collect' : 'Pay';
const telHref = p => { const n = String(p || '').replace(/[^\d+]/g, ''); return n.length >= 5 ? 'tel:' + n : ''; };
async function taskDoneOnly(r, done) {
  try { const x = await post('task_done', { id: r.id }); await closeSheet(); toast(x.next ? 'Done · next on ' + dmy(x.next) : 'Done'); done(); } catch (e) { toast(e.message); }
}
let openLoan = 0;   // a loan's reminder: Cash & Bank opens this loan
async function taskLoan(r) { await closeSheet(); if (!can('books.view')) return toast('Your login may not see Cash & Bank. Ask the admin.'); openLoan = r.loan; go('#/cash'); }
/** The Done button of a reminder. */
function taskDone(r, done) {
  if (r.loan) return taskLoan(r);
  if (taskAsks(r)) return settleSheet(r, done);
  return taskDoneOnly(r, done);
}
/** Under a reminder: Call on the left, Collect payment in the middle, ^ on the right with the other choices (WhatsApp first for a customer). */
function taskBar(r) {
  const add = can('reminders.send'), pays = taskPays(r), tel = telHref(r.phone), side = taskSide(r);
  const main = r.loan ? ['done', 'bank', 'Pay on the loan'] : pays ? ['pay', 'rupee', side === 'c' ? 'Collect payment' : 'Pay supplier'] : add ? ['done', 'check', r.repeat === 'none' ? 'Mark done' : 'Done'] : null;
  const wa = side === 'c' && tel && can('customers.view') && ['wa', 'chat', 'teal', 'Send reminder on WhatsApp'];   // app 1.65: customers only
  const more = [wa, ...(add ? [!r.loan && ['move', 'cal', 'orange', 'Change due date'], pays && ['only', 'check', 'green', taskAsks(r) ? 'Done, no payment' : 'Done'], ['edit', 'edit', 'violet', 'Edit reminder'], ['cancel', 'x', 'red', 'Cancel it']] : [])].filter(Boolean);
  if (!tel && !main) return '';
  return `<div class="tb">${tel ? `<a class="tb-c" href="${tel}">${ic('phone', 'sm')}<span>Call</span></a>` : ''}${main ? `<button type="button" class="tb-m" data-tb="${main[0]}" data-id="${r.id}">${ic(main[1], 'sm')}<span>${main[2]}</span></button>` : ''}${more.length ? `<button type="button" class="tb-x" aria-expanded="false" aria-label="More choices">${ic('back', 'chev')}</button>` : ''}</div>
    ${more.length ? `<div class="tb-o" hidden>${more.map(([k, i, tone, t]) => `<button type="button" data-tb="${k}" data-id="${r.id}"${k === 'only' && taskAsks(r) ? ' data-ask="1"' : ''}><span class="mi sm ${tone}">${ic(i)}</span><span>${t}</span></button>`).join('')}</div>` : ''}`;
}
/** app 1.65: the shop's due reminder text (Settings → WhatsApp messages) to the reminder's customer, in the language chosen. */
function taskWa(r) {
  const id = +String(r.party_key || '').slice(2); if (!id) return;
  askLang(async lang => {
    try { const x = await api('due_text', { id, lang }); window.open(x.wa, '_system'); }
    catch (e) {
      if (/phone/i.test(e.message)) return toast(e.message);
      try {   // an older shop website: the app's own words
        const c = (await api('customer', { id })).customer;
        if (!c.wa) return toast('This customer has no phone number.');
        window.open(c.wa + encodeURIComponent(`Hello ${c.name}, this is a gentle reminder from ${S().shop.name}. Your pending balance is ${inr2(Math.max(0, c.balance))}. Kindly clear it at your convenience. Thank you!`), '_system');
      } catch (e2) { toast(e2.message); }
    }
  });
}
async function taskCancel(r, done) {
  if (!await ask('Cancel this reminder?')) return;
  try { await post('task_cancel', { id: r.id }); await closeSheet(); toast('Reminder cancelled'); done(); } catch (e) { toast(e.message); }
}
/** get(id) → the full reminder; done() after a change. */
function taskBarWire(root, get, done, inSheet) {
  root.querySelectorAll('.tb-x').forEach(x => x.onclick = () => {
    const o = x.parentElement.nextElementSibling, on = o.hidden;
    root.querySelectorAll('.tb-x[aria-expanded=true]').forEach(y => { y.setAttribute('aria-expanded', 'false'); y.parentElement.nextElementSibling.hidden = true; });   // one at a time
    o.hidden = !on; x.setAttribute('aria-expanded', on);
    if (on) o.scrollIntoView({ block: 'nearest' });
  });
  root.querySelectorAll('[data-tb]').forEach(b => b.onclick = async () => {
    if (b.disabled) return; b.disabled = true;
    try {
      const k = b.dataset.tb, me = { id: +b.dataset.id };
      if (k === 'cancel') return await taskCancel(me, done);   // these two need only the number: the question comes at once
      if (k === 'only') { if (!b.dataset.ask || await ask('Close this reminder without entering a payment?')) await taskDoneOnly(me, done); return; }
      const r = await get(b.dataset.id); if (!r) return;
      if (k === 'wa') return taskWa(r);
      if (inSheet) await closeSheet();
      if (k === 'pay') settleSheet(r, done);
      else if (k === 'done') await taskDone(r, done);
      else if (k === 'move') moveSheet(r, done);
      else if (k === 'edit') taskForm(r);
    } catch (e) { toast(e.message); } finally { b.disabled = false; }
  });
}
/** Call / Collect on a row of "To collect" / "To pay" (Reminders). p = {id, call | phone}, side c | s. */
const dueBtns = (p, side) => { const tel = telHref(p.call || p.phone), pay = side === 'c' ? canCollect() : can('suppliers.pay') && (can('suppliers.view') || can('purchases.view'));
  // app 1.65: under the name, the full width, see-through buttons
  return tel || pay ? `<div class="due-a ${tel && pay ? '' : 'one'}">${tel ? `<a class="btn light sm da-c" href="${tel}">${ic('phone', 'sm')}Call</a>` : ''}${pay ? `<button type="button" class="btn light sm da-p" data-due="${side}:${p.id}">${ic('rupee', 'sm')}${payWord(side)}</button>` : ''}</div>` : ''; };
function dueWire(root, done) {
  root.querySelectorAll('[data-due]').forEach(b => b.onclick = async () => {
    const [side, id] = b.dataset.due.split(':'); b.disabled = true;
    try {
      const r = await api(side === 'c' ? 'customer' : 'supplier', { id });
      if (side === 'c') paymentForm(r.customer, r.bills, async p => { await done(); if (p.slip) custSlipSheet(p.slip); });
      else supplierPayForm(r.supplier, r.open || [], async p => { await done(); slipSheet(p.slip); });
    } catch (e) { toast(e.message); } finally { b.disabled = false; }
  });
}
/** A tap on a reminder: what it is, then Call · Collect payment · ^ with the other choices (app 1.64.1: here, not on Home). */
function taskSheet(r, done) {
  const side = taskSide(r);
  const sees = side && r.party && (side === 'c' ? can('customers.view') : can('suppliers.view') || can('purchases.view')), page = (side === 'c' ? '#/customer/' : '#/supplier/') + String(r.party_key || '').slice(2);   // app 1.59: the name opens the customer / supplier
  const card = sheet(`<div class="rm-h"><span class="mi ${r.days < 0 ? 'red' : 'orange'}">${ic(KIND_ICON[r.kind] || 'bell')}</span><div class="grow"><h3>${sees ? `<a class="rm-p" id="tl" href="${page}">${esc(r.party)}${ic('back', 'chev')}</a>` : esc(r.party || r.title || r.text)}</h3>
      <p class="small ${r.days < 0 ? 'due' : 'muted'}">${dmy(r.date)}${r.time ? ' ' + esc(r.time) : ''} · <span>${lateT(r)}</span>${r.repeat !== 'none' ? ' · every ' + r.repeat : ''}</p></div>${taskAmt(r) ? `<span class="rm-am"><b class="num">${inr2(taskAmt(r))}</b>${r.due - taskAmt(r) > 0.5 ? `<small class="muted">of ${inr2(r.due)} due</small>` : ''}</span>` : r.due === 0 ? '<small class="muted">Nothing is due</small>' : ''}</div>
    ${r.party && r.title ? `<p class="small" style="margin:0 0 4px">${esc(r.title)}</p>` : ''}${r.cheque_no ? `<p class="small muted" style="margin:0 0 4px">Cheque ${esc(r.cheque_no)}${r.bank_name ? ' · ' + esc(r.bank_name) : ''}</p>` : ''}${r.note ? `<p class="small muted" style="margin:0 0 4px">${esc(r.note)}</p>` : ''}${r.files ? '<div data-att style="margin-top:10px"></div>' : ''}
    ${taskBar(r)}`);
  if (r.files) attShow($('[data-att]', card), 'task', r.id);   // app 1.68: the cheque's photo
  taskBarWire(card, () => r, done, true);
  if ($('#tl', card)) $('#tl', card).onclick = async e => { e.preventDefault(); await closeSheet(); go(page); };
}
const DATE_CHIPS = () => [[dayPlus(1), 'Tomorrow'], [dayPlus(3), '3 days'], [dayPlus(7), '1 week'], [dayPlus(15), '15 days'], [dayPlus(30), '1 month']];
/** Change due date: one tap on a quick choice, or the calendar. */
function moveSheet(r, done) {
  if (!srv56()) return taskForm(r);
  const card = sheet(`<h3>Change due date</h3><p class="small muted" style="margin:-8px 0 12px">${esc(r.text)} · now ${dmy(r.date)}</p>
    <div class="dq">${DATE_CHIPS().map(([d, l], i) => `<button type="button" class="dqb" style="--d:${i}" data-d="${d}"><b>${l}</b><small>${dmy(d)}</small></button>`).join('')}
      <label class="dqb pick" style="--d:5"><b>${ic('cal', 'sm')}Pick a date</b><small>Calendar</small><input type="date" min="${ymd(new Date())}" value="" data-nofocus="1" aria-label="Pick a date"></label></div>`);
  const save = async d => {
    card.querySelectorAll('button').forEach(b => { b.disabled = true; });
    try { await post('task_move', { id: r.id, date: d }); await closeSheet(); toast('Due date is now ' + dmy(d)); done(); }
    catch (e) { toast(e.message); card.querySelectorAll('button').forEach(b => { b.disabled = false; }); }
  };
  card.querySelectorAll('[data-d]').forEach(b => b.onclick = () => save(b.dataset.d));
  const inp = $('input[type=date]', card);
  inp.onclick = () => { try { inp.showPicker(); } catch (e) { /* opens by itself */ } };
  inp.onchange = () => { if (inp.value) save(inp.value); };
}
/** How it was paid, as five buttons with pictures; fills the hidden field "mode". */
const modesHtml = () => `<div class="modes">${[['Cash', 'cash'], ['UPI', 'qr'], ['Bank', 'bank'], ['Card', 'idcard'], ['Cheque', 'bill']].map(([m, i]) => `<button type="button" data-m="${m}">${ic(i)}<span>${m === 'UPI' ? 'UPI / G-Pay' : m}</span></button>`).join('')}</div><input type="hidden" name="mode" value="">`;
function modesWire(card, first) {
  const set = m => { $('input[name=mode]', card).value = m; card.querySelectorAll('[data-m]').forEach(b => b.classList.toggle('on', b.dataset.m === m)); };
  card.querySelectorAll('[data-m]').forEach(b => b.onclick = () => set(b.dataset.m));
  set(first);
}
/** Collect on a bill: amount, how, photo → the bill, the ledger and the receipt. */
function billCollect(b, upi, done) {
  const card = sheet(`<div class="rm-h"><span class="mi green">${ic('rupee')}</span><div class="grow"><h3>Money received</h3><p class="small muted">Bill ${esc(b.no)} · ${esc(b.customer)} · due ${inr2(b.due)}</p></div></div><form>
    <label class="bigamt"><span>₹</span><input name="amount" inputmode="decimal" data-calc required placeholder="0" value="${b.due}" autocomplete="off"></label>${modesHtml()}<div data-acc></div>
    ${upi ? `<button type="button" class="btn light" id="bq" style="margin-bottom:10px">${ic('qr')}Show the UPI QR code</button>` : ''}<div data-payph></div>
    <button class="btn" type="submit">${ic('check')}Save payment</button></form>`);
  modesWire(card, store.get('payMode', 'Cash'));
  if (b.customer_id) accWire(card, { dir: 'in', cheque: true });
  const photos = payPhotos($('[data-payph]', card)), f = $('form', card);
  if ($('#bq', card)) $('#bq', card).onclick = async () => { await closeSheet(); upiSheet(b, upi); };
  sheetForm(card, 'bill_collect', async r => {
    store.set('payMode', f.elements.mode.value);
    toast(r.warn || 'Payment saved');
    if (f.elements.mode.value === 'UPI') await payinSaved(f.amount.value);
    await done();
    if (b.customer_id) try { custSlipSheet((await api('customer_slip', { id: r.id })).slip); } catch (e) { /* a walk-in bill: no receipt of its own */ }
  }, () => ({ id: b.id, ...(photos.length ? { photos } : {}) }));
}
/** Delete / ask to delete from a + sheet: the same steps as the button on the page. */
function delAsk(kind, del, id, what, reload, gone) {
  const t = document.createElement('div'); t.innerHTML = delHtml(del, what); delWire(t, kind, id, what, reload, gone);
  const b = t.querySelector('[data-delnow], [data-delask]'); if (b) b.click();
}
/** Done with the money: amount, how it was paid, a photo of the G-Pay screen, the date for the rest → ledger, reminder and receipt in one step. */
function settleSheet(r, done) {
  const cus = taskSide(r) === 'c', once = r.repeat === 'none';
  const card = sheet(`<div class="rm-h"><span class="mi ${cus ? 'green' : 'orange'}">${ic('rupee')}</span><div class="grow"><h3>${cus ? 'Money received' : 'Money paid'}</h3><p class="small muted">${esc(r.party)} · due ${dago(r.date)}</p></div></div><form>
    <label class="bigamt"><span>₹</span><input name="amount" inputmode="decimal" data-calc required placeholder="0" value="${taskAmt(r) || ''}" autocomplete="off"></label>
    ${modesHtml()}<div data-acc></div>
    <div class="rest" hidden><b></b><div class="chips">${DATE_CHIPS().slice(0, 4).map(([d, l]) => `<button type="button" class="chip" data-n="${d}">${l}</button>`).join('')}<label class="chip pickd">${ic('cal', 'sm')}<span>Pick a date</span><input type="date" min="${ymd(new Date())}" data-nofocus="1" aria-label="Pick a date"></label><button type="button" class="chip" data-n="">No reminder</button></div></div>
    <div data-payph></div>
    <details class="moref"><summary>Date and note</summary><label class="field"><span>Date of the payment</span><input type="date" name="paid_on" value="${ymd(new Date())}" max="${ymd(new Date())}" data-nofocus="1"></label>
      <label class="field"><span>Note (optional)</span><input name="note" maxlength="200" data-nofocus="1" placeholder="UPI ref., cheque no. …"></label></details>
    <button class="btn" type="submit">${ic('check')}<span data-go>Save · Done</span></button></form>
    <div class="btns">${can('reminders.send') ? `<button type="button" class="btn light" id="sm">${ic('cal')}Change due date</button>` : ''}${can('reminders.send') ? `<button type="button" class="btn light" id="sn">Done without payment</button>` : ''}</div>`);
  const f = $('form', card), rest = $('.rest', card), photos = payPhotos($('[data-payph]', card));
  let next = null;   // null = not chosen yet
  modesWire(card, r.kind === 'cheque' || r.type === 'cheque' ? 'Cheque' : store.get('payMode', 'Cash'));
  accWire(card, { dir: cus ? 'in' : 'out', cheque: true });
  const left = () => once && r.amount ? Math.round((r.amount - (parseFloat(f.amount.value) || 0)) * 100) / 100 : 0;
  const draw = () => {
    const a = parseFloat(f.amount.value) || 0, l = a > 0 ? left() : 0;
    rest.hidden = !(l > 0.5);
    if (l > 0.5) $('b', rest).textContent = `When will the other ${inr2(l)} come?`;
    if (l > 0.5 && !cus) $('b', rest).textContent = `When will you pay the other ${inr2(l)}?`;
    $('[data-go]', card).textContent = a > 0 ? (cus ? 'Received ' : 'Paid ') + inr2(a) + ' · Done' : 'Save · Done';
  };
  const setNext = (v, el) => { next = v; rest.querySelectorAll('.chip').forEach(c => c.classList.toggle('on', c === el)); };
  rest.querySelectorAll('[data-n]').forEach(b => b.onclick = () => setNext(b.dataset.n, b));
  const pd = $('.pickd input', rest);
  pd.onclick = () => { try { pd.showPicker(); } catch (e) { /* opens by itself */ } };
  pd.onchange = () => { if (pd.value) { setNext(pd.value, pd.parentElement); $('span', pd.parentElement).textContent = dmy(pd.value); } };
  f.amount.addEventListener('input', draw); f.amount.addEventListener('change', draw); draw();
  if ($('#sm', card)) $('#sm', card).onclick = async () => { await closeSheet(); moveSheet(r, done); };
  if ($('#sn', card)) $('#sn', card).onclick = async () => { if (await ask('Close this reminder without entering a payment?')) taskDoneOnly(r, done); };
  f.onsubmit = async e => {
    e.preventDefault();
    if (!(parseFloat(f.amount.value) > 0)) return toast('Enter the amount.');
    if (!rest.hidden && next === null) { rest.classList.remove('nudge'); void rest.offsetWidth; rest.classList.add('nudge'); return toast('Choose when the rest is due, or No reminder'); }
    const btn = $('button[type=submit]', f); busy(btn, true, 'Saving…');
    try {
      const x = await post('task_settle', { id: r.id, seen: r.date, amount: f.amount.value, mode: f.elements.mode.value, paid_on: f.paid_on.value, note: f.note.value, ...(f.elements.account_id ? { account_id: f.elements.account_id.value, passed: f.elements.passed.value, passed_on: f.elements.passed_on.value, topup: f.elements.topup.value } : {}), next_date: rest.hidden ? '' : next, ...(photos.length ? { photos } : {}) });
      balGot = null; if (f.elements.mode.value !== 'Cheque') store.set('payMode', f.elements.mode.value);
      await closeSheet();
      toast(x.warn || (cus ? 'Received · ledger updated' : 'Paid · ledger updated') + (x.next ? ' · next on ' + dmy(x.next) : ''));
      if (cus && f.elements.mode.value === 'UPI') await payinSaved(f.amount.value);
      await done();
      if (x.slip) (cus ? custSlipSheet : slipSheet)(x.slip);
    } catch (err) { $('.err', f)?.remove(); f.insertAdjacentHTML('afterbegin', `<div class="err">${esc(err.message)}</div>`); busy(btn, false); }
  };
}

// ------------------------------------------------------------------ the report behind a tile: #/tile/<kind>
const periodLabel = (from, to) => dashPeriod.p === 'custom' ? (from === to ? dmy(from) : `${dmy(from)} – ${dmy(to)}`) : DASH_PERIODS.find(p => p[0] === dashPeriod.p)[1];
const tFmt = (v, f) => v === null || v === undefined || v === '' ? '' : f === 'money' ? inr2(+v) : f === 'date' ? dmy(String(v)) : f === 'qty' ? qty(v) : f === 'pct' ? +v + '%' : f === 'int' ? (+v).toLocaleString('en-IN') : String(v);
const TILE_GO = { bill: ['#/billview/', 'bills.view'], customer: ['#/customer/', 'customers.view'], purchase: ['#/purchase/', 'purchases.view'], item: ['#/item/', 'items.view'] };
async function tileScreen(kind) {
  const main = frame('home', { back: true, title: (TILE_LOOK[kind] || TILE_LOOK.sales)[2], sub: '', action: `<button class="icon-btn" id="tdl" aria-label="Download">${ic('download')}</button>` });
  if (!tileOk(kind)) return showError(main, new Error('Your login may not open this report. Ask the admin.'));
  const [from, to] = dashRange(), [icon, tone] = TILE_LOOK[kind];
  let R;
  try { R = await api('tile_report', { kind, from, to }); } catch (e) { return showError(main, e, () => routes.tile(kind)); }
  if (!main.isConnected) return;
  const money = R.fmt !== 'int', label = R.dated ? periodLabel(from, to) : 'As of today';
  const ch = R.prev && R.prev.total ? (R.total - R.prev.total) / Math.abs(R.prev.total) * 100 : null;
  const good = ch === null || !R.good ? '' : (ch >= 0) === (R.good > 0) ? 'up' : 'down';
  $('.top h1').innerHTML = esc(R.title) + `<span class="sub">${esc(label)}</span>`;
  const pts = R.trend.map((v, i) => ({ m: R.labels[i], v }));
  const amtCol = R.cols[R.cols.length - 1], nameCol = R.cols[0], mid = R.cols.slice(1, -1);
  const line = r => mid.map(c => { const t = tFmt(r[c[0]], c[2]); return t === '' || t === '₹0' && c[2] === 'money' ? '' : c[2] === 'text' || c[2] === 'date' ? esc(t) : `${esc(c[1])} ${esc(t)}`; }).filter(Boolean).join(' · ');
  main.innerHTML = `<div class="chips kinds">${(R.kinds || []).map(k => `<a class="chip ${k === kind ? 'on' : ''}" href="#/tile/${k}">${ic(TILE_LOOK[k][0], 'sm')}${TILE_LOOK[k][2]}</a>`).join('')}</div>
    ${R.dated ? periodChips(R.from, R.to) : ''}
    <div class="rhero ${tone}"><span class="rh-i">${ic(icon)}</span><div class="l">${esc(R.title)} · ${esc(label)}</div><div class="v">${up(R.total, money ? 'inr' : 'int')}</div><div class="s">${esc(R.sub)}</div>
      ${ch !== null ? `<div class="delta ${good}"><b>${ch >= 0 ? '▲' : '▼'} ${Math.abs(ch) >= 1000 ? '999+' : Math.abs(ch).toFixed(Math.abs(ch) < 10 ? 1 : 0)}%</b> <span>before: ${money ? inr(Math.round(R.prev.total)) : R.prev.total} · ${dmy(R.prev.from)} – ${dmy(R.prev.to)}</span></div>` : ''}</div>
    <div class="rcards">${R.cards.map(([l, v, f], i) => `<div class="rcard" style="--d:${i}"><small>${esc(l)}</small><b>${f === 'money' ? short(v) : esc(tFmt(v, f))}</b></div>`).join('')}</div>
    ${pts.length > 1 ? `<div class="card grow-bars"><h2>${ic('chart')}${R.by === 'month' ? 'Month by month' : 'Day by day'}</h2>${barChart(pts, R.title)}</div>` : ''}
    ${R.split.filter(x => x.v > 0).length ? `<div class="card"><h2>${esc(R.split_title)}</h2>${money ? donut(R.split) : stockBlock(Object.fromEntries(['ok', 'low', 'out'].map((k, i) => [k, (R.split[i] || {}).v || 0])))}</div>` : ''}
    <div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Search in this report"></div>${sortBtn('tile', TILE_SORTS)}</div><div id="rows"></div>
    ${R.note ? `<p class="small muted" style="text-align:center">${esc(R.note)}</p>` : ''}
    <button class="btn" id="tdl2" style="margin-top:6px">${ic('download')}Download or share ▾</button>`;
  countUps(main);
  let q = '', show = 60;
  const draw = () => {
    const so = sortGet('tile', TILE_SORTS), L = R.rows.filter(r => !q || R.cols.some(c => String(r[c[0]] ?? '').toLowerCase().includes(q)));
    if (so === 'high') L.sort((a, b) => b[amtCol[0]] - a[amtCol[0]]); else if (so === 'low') L.sort((a, b) => a[amtCol[0]] - b[amtCol[0]]); else if (so === 'az') L.sort((a, b) => String(a[nameCol[0]]).localeCompare(String(b[nameCol[0]])));
    $('#rows').innerHTML = L.length ? `<div class="list">${L.slice(0, show).map(r => {
      const g = r.go && TILE_GO[r.go[0]] && can(TILE_GO[r.go[0]][1]) ? TILE_GO[r.go[0]][0] + r.go[1] : '', tag = g ? 'a' : 'div';
      return `<${tag} class="row" ${g ? `href="${g}"` : ''}><span class="grow"><div class="t">${esc(tFmt(r[nameCol[0]], nameCol[2]) || '—')}</div><div class="d wrap">${line(r)}</div></span><span class="b num ${+r[amtCol[0]] < 0 ? 'due' : ''}">${esc(tFmt(r[amtCol[0]], amtCol[2]))}</span></${tag}>`; }).join('')}</div>
      ${L.length > show ? `<button class="btn light" id="mr">Show more · ${L.length - show} left</button>` : ''}${R.count > R.rows.length ? `<p class="small muted" style="text-align:center">First ${R.rows.length} of ${R.count} shown · the Excel file has all of them</p>` : ''}` : '<div class="card empty">Nothing here</div>';
    if ($('#mr')) $('#mr').onclick = () => { show += 100; draw(); };
  };
  draw();
  $('#q').oninput = debounce(e => { q = e.target.value.trim().toLowerCase(); show = 60; draw(); }, 200);
  sortWire(main, 'tile', TILE_SORTS, draw);
  periodWire(main);
  const menu = () => tileDownload(kind, R, label);
  $('#tdl').onclick = menu; $('#tdl2').onclick = menu;
  const on = $('.kinds .on'); if (on) on.parentElement.scrollLeft = on.offsetLeft - 60;
}
const TILE_SORTS = [['', 'As listed'], ['high', 'Highest first'], ['low', 'Lowest first'], ['az', 'A – Z']];
function tileDownload(kind, R, label) {
  const file = async (fmt, view) => {
    toast(fmt === 'xlsx' ? 'Making the Excel file…' : 'Making the PDF…');
    try { return await post('tile_file', { kind, from: R.from, to: R.to, fmt, view: view ? 1 : 0 }); } catch (e) { toast(e.message); return null; }
  };
  const text = `${S().shop.name} · ${R.title} · ${label}: ${R.fmt === 'int' ? R.total : inr2(R.total)}`;
  const XL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
  plusSheet(R.title + ' · ' + label, [
    ['Download', [
      { ic: 'table', t: 'Excel', tone: 'green', run: async () => { const r = await file('xlsx'); if (r) window.open(r.url, '_system'); } },
      { ic: 'file', t: 'PDF', tone: 'red', run: async () => { const r = await file('pdf'); if (r) window.open(r.url, '_system'); } },
      { ic: 'image', t: 'Chart image', tone: 'violet', run: async () => { try { const url = await tilePicture(R, label); const c = sheet(`<h3>${esc(R.title)}</h3><img class="pic" src="${url}" alt="${esc(R.title)}"><div class="sheet-acts"><button class="btn wa" id="si">${ic('share')}Share picture</button>${saveBtn()}</div>`); saveWire(c, () => [url, kind + '-report.png']); $('#si', c).onclick = () => sharePicture(url, kind + '-report.png', text); } catch (e) { toast(e.message); } } },
      { ic: 'print', t: 'Print', tone: 'blue', run: async () => { const r = await file('pdf', 1); if (r) window.open(r.url, '_system'); } },
    ]],
    ['Share', [
      { ic: 'chat', t: 'Share PDF', tone: 'teal', run: async () => { const r = await file('pdf'); if (r) fileShare({ ...r, text }, 'application/pdf'); } },
      { ic: 'share', t: 'Share Excel', tone: 'green', run: async () => { const r = await file('xlsx'); if (r) fileShare({ ...r, text }, XL); } },
    ]],
  ]);
}
/** The report as one picture: total, cards, bars, split. */
async function tilePicture(R, label) {
  const W = 720, X = 34, P = painter(W, 1500), { g, font, text, fit, rrect } = P, brand = accentHex(), money = R.fmt !== 'int', show = v => money ? picMoney(v, 0) : String(v);
  g.fillStyle = '#ffffff'; g.fillRect(0, 0, W, 1500);
  g.fillStyle = brand; g.fillRect(0, 0, W, 150);
  const logo = await loadImg(S().shop.logo);
  if (logo) { const h = 54, w = Math.min(110, logo.width * h / logo.height); rrect(W - X - w - 12, 28, w + 12, h + 12, 10, '#ffffff'); g.drawImage(logo, W - X - w - 6, 34, w, h); }
  font('600', 17); text(fit(S().shop.name + ' · ' + label, 470), X, 42, 'left', 'rgba(255,255,255,.9)');
  font('800', 27); text(R.title, X, 78, 'left', '#ffffff'); font('800', 34); text(show(R.total), X, 124, 'left', '#ffffff');
  let y = 172;
  const cw = (W - 2 * X - 24) / 3;
  R.cards.slice(0, 3).forEach(([l, v, f], i) => { const x = X + i * (cw + 12); rrect(x, y, cw, 70, 12, '#f3f5f9'); font('400', 14); text(fit(l, cw - 24), x + 12, y + 26, 'left', '#6b7280'); font('700', 20); text(fit(f === 'money' ? picMoney(v, 0) : tFmt(v, f), cw - 24), x + 12, y + 54, 'left', '#111827'); });
  y += 100;
  if (R.trend.length > 1) {
    const H = 260, n = R.trend.length, max = Math.max(1, ...R.trend), slot = (W - 2 * X) / n, bw = Math.max(3, Math.min(40, slot * .62)), step = Math.ceil(n / 10);
    font('700', 17); text(R.by === 'month' ? 'Month by month' : 'Day by day', X, y + 6, 'left', '#111827'); y += 26;
    for (let i = 0; i <= 2; i++) P.rule(X, W - X, y + H - H * i / 2 * .92);
    R.trend.forEach((v, i) => { const h = Math.max(v > 0 ? 3 : 0, H * .92 * Math.max(0, v) / max), x = X + slot * i + (slot - bw) / 2; if (h) rrect(x, y + H - h, bw, h, Math.min(5, h / 2, bw / 2), brand); if (i % step === 0) { font('400', 12); text(R.labels[i], x + bw / 2, y + H + 18, 'center', '#6b7280'); } });
    font('400', 12); text(short(max), X, y - 2 + H * .08, 'left', '#6b7280');
    y += H + 46;
  }
  const sp = R.split.filter(x => x.v > 0).slice(0, 6);
  if (sp.length) {
    font('700', 17); text(R.split_title, X, y + 6, 'left', '#111827'); y += 24;
    const mx = Math.max(...sp.map(x => x.v));
    sp.forEach(s => { font('500', 15); text(fit(s.name, 440), X, y + 14, 'left', '#111827'); font('700', 15); text(show(s.v), W - X, y + 14, 'right', '#111827'); rrect(X, y + 22, W - 2 * X, 8, 4, '#eef1f6'); rrect(X, y + 22, Math.max(8, (W - 2 * X) * s.v / mx), 8, 4, brand); y += 46; });
  }
  font('400', 12); text(dlong(ymd(new Date())) + ' · ' + APP_NAME, W / 2, y + 16, 'center', '#9ca3af');
  return P.done(y + 34);
}

// ------------------------------------------------------------------ quotations, proforma invoices, delivery challans
const docTone = s => ({ converted: 'ok', accepted: 'ok', rejected: 'out' }[s] || 'ed');
async function docsScreen(kind) {
  const main = frame('bills', { back: true, title: 'Quotations', sub: 'Proforma invoices, challans' });
  if (!can('quotes.view') || !srv56()) return showError(main, new Error('Your login may not see quotations. Ask the admin.'));
  let q = '', k = DOC_LOOK[kind] ? kind : '';
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="Number or customer"></div><div class="chips" id="ks"></div>
    ${draftsCard(S().docs || [])}<div id="res"><div class="spin"></div></div>${(S().docs || []).length ? `<button class="fab" id="addd" aria-label="New">${ic('plus')}</button>` : ''}`;
  draftsWire(main, () => routes.docs(k));
  const load = async () => {
    const res = $('#res');
    try {
      const r = await api('docs', { kind: k, q });
      $('#ks').innerHTML = r.kinds.length > 1 ? [['', 'All'], ...r.kinds.map(x => [x, DOC_LOOK[x][2]])].map(([v, l]) => `<button class="chip ${v === k ? 'on' : ''}" data-k="${v}">${l}</button>`).join('') : '';
      $('#ks').querySelectorAll('[data-k]').forEach(b => b.onclick = () => { k = b.dataset.k; load(); });
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(d => `<a class="row" href="#/doc/${d.id}"><span class="mi sm ${DOC_LOOK[d.kind][1]}">${ic(DOC_LOOK[d.kind][0])}</span><span class="grow"><div class="t">${esc(d.customer)}</div><div class="d">${esc(d.no)} · ${dago(d.date)}</div></span>
        <span class="right"><div class="b num">${inr2(d.total)}</div><span class="badge ${docTone(d.status)}">${esc(d.status_text)}</span></span></a>`).join('')}</div>` : '<div class="card empty">Nothing here yet</div>';
    } catch (e) { showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#addd')) $('#addd').onclick = () => { const D = (S().docs || []); if (k && D.includes(k)) return go('#/bill/' + k); if (D.length === 1) return go('#/bill/' + D[0]); plusSheet('New', [['', D.map(x => ({ ic: DOC_LOOK[x][0], t: DOC_LOOK[x][2], tone: DOC_LOOK[x][1], href: '#/bill/' + x }))]]); };
  load();
}
async function docShare(id, btn) {
  busy(btn, true, 'Opening…');
  try { await fileShare(await post('doc_share', { id }), 'application/pdf'); } catch (e) { toast(e.message); } finally { busy(btn, false); }
}
async function docScreen(id) {
  const main = frame('bills', { back: true, title: 'Quotation' });
  let r;
  try { r = await api('doc', { id }); } catch (e) { return showError(main, e, () => routes.doc(id)); }
  const d = r.doc, L = DOC_LOOK[d.kind];
  $('.top h1').innerHTML = esc(d.no) + `<span class="sub">${esc(d.label)} · ${dago(d.date)}</span>`;
  main.innerHTML = `<div class="phero ${L[1]}"><div class="ph-top"><span class="ph-av">${ic(L[0])}</span><div class="grow"><b>${esc(d.customer)}</b><small>${esc(d.phone || d.label)}</small></div><span class="ph-badge">${esc(d.status_text)}</span></div>
      <div class="ph-v">${up(d.total)}</div><div class="ph-s">${r.lines.length} item${r.lines.length === 1 ? '' : 's'}${d.valid ? ' · valid until ' + dmy(d.valid) : ''}${d.vehicle ? ' · vehicle ' + esc(d.vehicle) : ''}</div></div>
    <div class="mainbar"><button class="btn wa" id="ds">${ic('share')}Share</button>${r.can_convert ? `<button class="btn" id="dc">${ic('bill')}Make the bill</button>` : d.bill_id && can('bills.view') ? `<a class="btn" href="#/billview/${d.bill_id}">${ic('bill')}Open the bill</a>` : ''}${plusBtn()}</div>
    <div class="card"><h2>Items (${r.lines.length})</h2>${r.lines.map(l => `<div class="kv" style="align-items:flex-start"><span style="color:var(--text);min-width:0"><div style="white-space:normal">${esc(l.name)}</div><div class="small muted">${l.hsn && d.gst ? 'HSN ' + esc(l.hsn) + ' · ' : ''}${qty(l.qty)} × ${inr2(l.rate)}${l.gst ? ' · GST ' + (+l.gst) + '%' : ''}</div></span><span class="num b">${inr2(l.amount)}</span></div>`).join('')}
      ${d.gst ? `<div class="kv"><span>Value before GST</span><span>${inr2(d.total - d.gst)}</span></div><div class="kv"><span>GST</span><span>${inr2(d.gst)}</span></div>` : ''}<div class="kv total"><span>Total</span><span>${inr2(d.total)}</span></div>${d.notes ? `<p class="small muted" style="margin:8px 0 0">${esc(d.notes)}</p>` : ''}</div>`;
  countUps(main);
  $('#ds').onclick = e => docShare(d.id, e.currentTarget);
  if ($('#dc')) $('#dc').onclick = async e => {
    const b = e.currentTarget;
    if (!await ask(`Make a GST bill from ${d.no}?` + (d.kind === 'challan' ? ' The goods already left the stock with the challan.' : ' The stock goes down now.'))) return;
    busy(b, true, 'Making the bill…');
    try { const x = await post('doc_convert', { id: d.id }); toast('Bill ' + x.no + ' made'); stack.pop(); go('#/billview/' + x.id); } catch (err) { toast(err.message); busy(b, false); }
  };
  $('#plus').onclick = () => plusSheet(d.no, [['', [
    { ic: 'print', t: 'Print PDF', tone: 'blue', run: async () => { try { const x = await post('doc_share', { id: d.id }); window.open(x.url, '_system'); } catch (e) { toast(e.message); } } },
    d.customer_id && can('customers.view') && { ic: 'users', t: 'Customer', tone: 'violet', href: '#/customer/' + d.customer_id },
    d.phone && { ic: 'phone', t: 'Call', tone: 'green', run: () => { location.href = 'tel:' + d.phone; } },
    (S().docs || []).includes(d.kind) && { ic: 'plus', t: 'New one', tone: 'orange', href: '#/bill/' + d.kind },
  ]]]);
}

// ------------------------------------------------------------------ product page: #/item/<id>
let itemSn = null;   // the serial number that was scanned to find it
async function itemScreen(id) {
  const main = frame('stock', { back: true, title: 'Product' });
  let r;
  try { r = await api('item_view', { id }); } catch (e) { return showError(main, e, () => routes.item(id)); }
  const it = r.item, sn = itemSn && itemSn.id === it.id ? itemSn.sn : null, again = () => routes.item(id); itemSn = null;
  const st = { ok: ['ok', 'In stock'], low: ['low', 'Running low'], out: ['out', 'Out of stock'] }[it.state], edit = can('items.edit');
  $('.top h1').innerHTML = esc(it.name) + `<span class="sub">${esc([it.part, it.brand].filter(Boolean).join(' · '))}</span>`;
  const margin = it.cost > 0 && it.price > 0 ? Math.round((it.price - it.cost) / it.price * 1000) / 10 : null;
  main.innerHTML = `<div class="card ihero">${it.photo ? `<img class="ih-p" id="iphoto" src="${esc(it.photo)}" alt="Photo of ${esc(it.name)}">` : `<span class="ih-p none">${ic('box', 'big')}</span>`}
      <div class="grow"><b class="ih-n">${esc(it.name)}</b><small class="muted">${esc([it.hsn && gstOn() ? 'HSN ' + it.hsn : '', it.category, it.rack ? 'Rack ' + it.rack : ''].filter(Boolean).join(' · '))}</small>
        <div class="ih-q"><b class="num ${it.state === 'out' ? 'due' : ''}">${up(it.qty, 'qty')}</b> ${esc(it.unit || '')} <span class="badge ${st[0]}">${st[1]}</span></div></div></div>
    ${sn ? `<div class="card">${snFound(sn)}</div>` : ''}
    <div class="mainbar">${can('items.adjust') ? `<button class="btn" id="adj">${ic('box')}Change stock</button>` : ''}${edit ? `<button class="btn light" id="edb">${ic('edit')}Edit</button>` : ''}${plusBtn()}</div>
    <div class="rcards">${[['Selling price', inr2(it.price), 'sale'], it.cost !== null && it.cost !== undefined ? ['Purchase price', inr2(it.cost), 'purchase'] : null, it.dealer > 0 || (edit && it.dealer_edit) ? [esc(W('dealer_price')), it.dealer > 0 ? inr2(it.dealer) : 'Not set', 'dealer'] : null, it.mrp > 0 || (edit && it.mrp_edit) ? ['MRP', it.mrp > 0 ? inr2(it.mrp) : 'Not set', 'mrp'] : null].filter(Boolean).map(([l, v, k], i) => edit ? `<button type="button" class="rcard tap" style="--d:${i}" data-price="${k}"><small>${l}${ic('edit', 'sm')}</small><b>${v}</b></button>` : `<div class="rcard" style="--d:${i}"><small>${l}</small><b>${v}</b></div>`).join('')}</div>
    ${gstOn() ? `<p class="small muted" style="margin:6px 2px 0">Prices include GST ${+it.gst}%${margin !== null ? ` · margin ${margin}%` : ''}</p>` : margin !== null ? `<p class="small muted" style="margin:6px 2px 0">Margin ${margin}%</p>` : ''}
    ${it.serial ? `<div class="card"><h2>${ic('barcode')}Serial numbers in stock <span class="cnt">${r.serials.length}</span>${edit ? `<button type="button" class="more lnk" id="sna">${ic('plus', 'sm')}Add</button>` : ''}</h2>
      ${r.serials.length > 8 ? `<div class="search inset">${ic('search')}<input id="snq" type="search" placeholder="Find a serial number"></div>` : ''}<div id="snl"></div>
      ${r.serials.length < it.qty ? `<p class="small due" style="margin:8px 0 0">${qty(it.qty - r.serials.length)} in stock without a serial number</p>` : ''}</div>` : ''}
    <div class="card"><div class="kv"><span>Sold in the last 30 days</span><span class="b">${it.sold30 === null ? '—' : qty(it.sold30) + ' ' + esc(it.unit || '')}</span></div>
      ${it.last_sold ? `<div class="kv"><span>Last sold</span><span>${dago(it.last_sold)}</span></div>` : ''}<div class="kv"><span>Alert when stock falls to</span><span>${it.low_at > 0 ? qty(it.low_at) : 'Not set'}</span></div>
      <div class="kv"><span>${esc(W('code'))}</span><span>${esc(it.part || '—')}</span></div></div>
    ${it.del_asked ? delHtml({ pending: {}, direct: false }, 'product') : ''}`;
  countUps(main);
  if (it.del_asked) delWire(main, 'item', it.id, 'product', again);
  if ($('#iphoto')) $('#iphoto').onclick = () => { const c = sheet(`<h3>${esc(it.name)}</h3><img class="pic" src="${esc(it.photo)}" alt="Photo"><button type="button" class="btn light" id="ipsave" style="margin-top:12px">${ic('download')}Download photos</button>`); $('#ipsave', c).onclick = e => itemPhotoSave(it.id, 0, e.currentTarget); };
  if (it.serial) {
    let all = r.serials.length <= 24;
    const draw = q => {
      const L = r.serials.filter(s => !q || s.sn.toLowerCase().includes(q)), n = all || q ? L.length : 24;
      $('#snl').innerHTML = L.length ? `<div class="snl">${L.slice(0, n).map(s => `<button type="button" class="snc1" data-sn="${esc(s.sn)}"><b>${esc(s.sn)}${edit && s.can ? ic('edit', 'sm') : ''}</b>${s.from ? `<small>${esc(s.from.sup)} · ${dmy(s.from.date)}</small>` : ''}</button>`).join('')}</div>${L.length > n ? `<button type="button" class="btn light" id="snm" style="margin-top:8px">Show all ${L.length}</button>` : ''}`
        : `<p class="small muted" style="margin:0">${q ? 'No such serial number in stock' : 'None entered yet'}</p>`;
      if ($('#snm')) $('#snm').onclick = () => { all = true; draw(q); };
      $('#snl').querySelectorAll('[data-sn]').forEach(b => b.onclick = () => { const s = r.serials.find(x => x.sn === b.dataset.sn); if (edit && s.can) serialFixSheet(it, s, again); else copySn(s.sn); });
    };
    draw('');
    if ($('#snq')) $('#snq').oninput = debounce(e => draw(e.target.value.trim().toLowerCase()), 150);
  }
  const small = (title, html, action, msg) => {   // one small sheet per job
    const card = sheet(`<h3>${title}</h3><p class="small muted" style="margin:-8px 0 12px">${esc(it.name)}</p><form>${html}<button class="btn" type="submit">Save</button></form>`);
    wireChips(card);
    sheetForm(card, action, x => { toast(msg(x)); again(); }, () => ({ item_id: it.id }));
    return card;
  };
  const stockS = () => {
    const c = small('Change stock', `<div class="bigq"><small>Now</small><b>${qty(it.qty)} ${esc(it.unit || '')}</b><i>→</i><b id="aft" class="adv">${qty(it.qty)}</b></div><div class="field">${chipGroup('mode', [['in', 'Add +'], ['out', 'Remove −'], ['set', 'Set count']], 'in')}</div>
      <label class="field"><span>Quantity</span><input name="qty" inputmode="decimal" required></label><label class="field"><span>Reason (optional)</span><input name="note" placeholder="Damaged, counted again…"></label>`, 'stock_adjust', x => 'Stock now ' + qty(x.qty) + ' ' + (it.unit || ''));
    const f = $('form', c), aft = () => { const n = parseFloat(f.qty.value) || 0, m = f.elements.mode.value; $('#aft', c).textContent = qty(m === 'in' ? it.qty + n : m === 'out' ? it.qty - n : f.qty.value === '' ? it.qty : n); };
    f.addEventListener('input', aft); c.querySelectorAll('[data-chips] .chip').forEach(b => b.addEventListener('click', () => setTimeout(aft)));
  };
  const priceS = (k = 'sale') => {   // all three prices; the one that was tapped is ready to type over
    const c = small('Prices', `<label class="field"><span>Selling price${gstOn() ? ' (with GST)' : ''}</span><input name="sale" inputmode="decimal" data-calc value="${it.price}" required data-nofocus="1"></label>
      ${it.cost != null ? `<label class="field"><span>Purchase price (with GST)</span><input name="purchase" inputmode="decimal" data-calc value="${it.cost}" data-nofocus="1"></label>` : ''}
      ${it.dealer_edit ? `<label class="field"><span><span style="display:inline">${esc(W('dealer_price'))}</span>${gstOn() ? ' <span style="display:inline">(with GST)</span>' : ''}</span><input name="dealer" inputmode="decimal" data-calc value="${it.dealer > 0 ? it.dealer : ''}" placeholder="Same as the selling price" data-nofocus="1"></label>` : ''}
      ${it.mrp_edit ? `<label class="field"><span>MRP${gstOn() ? ' (with GST)' : ''}</span><input name="mrp" inputmode="decimal" data-calc value="${it.mrp > 0 ? it.mrp : ''}" placeholder="Not set" data-nofocus="1"></label>` : ''}`, 'item_prices', x => 'Prices saved · selling ' + inr2(x.price));
    const i = $(`input[name=${k}]`, c); if (i) setTimeout(() => { i.focus(); i.select(); }, 250);
  };
  const alertS = () => small('Low stock alert', `<label class="field"><span>Alert me when stock falls to</span><input name="level" inputmode="decimal" value="${qty(it.low_at)}"></label>`, 'low_level', () => 'Alert level saved');
  const editS = () => productForm(again, '', it.id);
  if ($('#adj')) $('#adj').onclick = stockS;
  if ($('#edb')) $('#edb').onclick = editS;
  main.querySelectorAll('[data-price]').forEach(b => b.onclick = () => priceS(b.dataset.price));
  if ($('#sna')) $('#sna').onclick = () => serialAddSheet(it, again);
  $('#plus').onclick = () => plusSheet(it.name, [
    ['Stock', [
      can('items.adjust') && { ic: 'box', t: 'Change stock', tone: 'teal', run: stockS },
      edit && { ic: 'alert', t: 'Low alert', tone: 'orange', run: alertS },
      edit && it.serials_ok && { ic: 'barcode', t: 'Serial numbers', tone: 'violet', run: () => serialAddSheet(it, again) },
      can('purchases.create') && { ic: 'truck', t: 'Purchase', tone: 'green', href: '#/buy' },
    ]],
    ['Product', [
      edit && { ic: 'rupee', t: 'Prices', tone: 'green', run: () => priceS() },
      edit && { ic: 'image', t: 'Photos', tone: 'rose', run: () => itemPhotosSheet(it, again) },
      edit && { ic: 'edit', t: 'Edit details', tone: 'blue', run: editS },
      uiInfo().posters && { ic: 'spark', t: 'Poster', tone: 'rose', run: () => go('#/posters/' + it.id) },
      { ic: 'scan', t: 'Barcode label', tone: 'teal', run: () => barcodeSheet(it) },
      can('items.create') && { ic: 'copy', t: 'Copy as new', tone: 'violet', run: () => productForm(x => go('#/item/' + x.id), '', 0, it.id) },
      it.del_ok && !it.del_asked && { ic: 'trash', t: 'Delete', tone: 'red', run: () => deleteNowSheet('item', it.id, 'product', () => appBack()) },
    ]],
  ]);
}
/** Serial numbers of the units in stock, without opening the whole Edit form. */
function serialAddSheet(it, done) {
  const card = sheet(`<h3>${ic('barcode')}Add serial numbers</h3><p class="small muted" style="margin:-8px 0 12px">${esc(it.name)}</p><form>${snBoxHtml('')}<button class="btn" type="submit">Save</button></form>`);
  snBoxWire(card);
  sheetForm(card, 'item_serials_add', r => { toast(r.warn || r.added + ' serial number' + (r.added === 1 ? '' : 's') + ' added'); done(); }, () => ({ item_id: it.id }));
}

const copySn = sn => { if (navigator.clipboard) navigator.clipboard.writeText(sn).then(() => toast('Copied ' + sn)).catch(() => {}); };
/** app 1.58: a serial number in stock that was entered wrongly: correct it, or take it off. s = {sn, free, from}. */
function serialFixSheet(it, s, done) {
  const card = sheet(`<h3>${ic('barcode')}Serial number</h3><p class="small muted" style="margin:-8px 0 12px">${esc(it.name)}${s.from ? ' · ' + esc(s.from.sup) + ' · ' + dmy(s.from.date) : ''}</p><form>
    <label class="field"><span>Correct the number</span><input name="new" required maxlength="80" autocapitalize="characters" autocomplete="off" data-nofocus="1" value="${esc(s.sn)}"></label>
    <p class="small muted" style="margin:-4px 0 12px">${s.free ? '' : 'It changes on the purchase bill too. '}The stock quantity does not change.</p>
    <button class="btn" type="submit">${ic('check')}Save</button></form>
    <div class="btns"><button type="button" class="btn light" id="sfs">${ic('scan')}Scan</button><button type="button" class="btn light" id="sfc">${ic('copy')}Copy</button><button type="button" class="btn light" id="sfd" style="color:var(--bad)">${ic('trash')}Remove</button></div>`);
  const inp = $('input[name=new]', card);
  sheetForm(card, 'item_serial_edit', r => { toast('Saved ' + r.serial); done(); }, () => ({ item_id: it.id, serial: s.sn }));
  $('#sfs', card).onclick = async () => { const code = await scanCode(); if (!code || !inp.isConnected) return; const f = snFind([code], []), x = [...f.sure, ...f.maybe][0]; if (x) inp.value = x; else toast('No serial number in this code'); };
  $('#sfc', card).onclick = () => copySn(s.sn);
  $('#sfd', card).onclick = async e => {
    const b = e.currentTarget;
    if (!await ask('Remove serial number ' + s.sn + '?')) return;
    busy(b, true);
    try { await post('item_serial_del', { item_id: it.id, serial: s.sn }); await closeSheet(); toast('Removed ' + s.sn); done(); } catch (err) { toast(err.message); busy(b, false); }
  };
}

/** Photos of a product, each saved at once. */
async function itemPhotosSheet(it, done) {
  const card = sheet(`<h3>${ic('image')}Photos</h3><p class="small muted" style="margin:-8px 0 12px">${esc(it.name)}</p><div class="bphotos ptiles" id="ptiles"><div class="spin"></div></div><button class="btn" id="pdone" style="margin-top:12px">Done</button>`);
  let r; try { r = await api('item_get', { id: it.id }); } catch (e) { await closeSheet(); return toast(e.message); }
  const tiles = $('#ptiles', card), draw = list => photoTiles(tiles, list.map(p => ({ src: p.thumb, big: p.url, id: p.id })), r.photo_max || 0, {
    add: async photo => { const x = await post('item_photo_add', { id: it.id, photo }); toast('Photo saved'); draw(x.photos); },
    del: async t => { const x = await post('item_photo_del', { id: it.id, photo_id: t.id }); toast('Photo removed'); draw(x.photos); },
    main: async t => { const x = await post('item_photo_main', { id: it.id, photo_id: t.id }); toast('Main photo changed'); draw(x.photos); },
    save: t => itemPhotoSave(it.id, t.id) });
  draw(r.item.photos || []);
  $('#pdone', card).onclick = async () => { await closeSheet(); done(); };
}

// ------------------------------------------------------------------ bills list: search, sort, unpaid only
const BILL_SORTS = [['', 'Newest first'], ['date', 'Bill date'], ['amount', 'Highest amount'], ['due', 'Highest due'], ['name', 'Customer A – Z'], ['old', 'Oldest first']];
async function billsScreen() {
  const main = frame('bills', { title: 'Billing', sub: '' });
  const full = srv56() && can('bills.view');
  let q = '', show = '', seq = 0;
  main.innerHTML = `${canBillAny() ? `<button type="button" class="nbar" id="fbill"><i>${ic('plus')}</i><span class="grow"><b>New bill</b><small>${billKinds().map(k => k[3]).slice(0, 3).join(', ')}</small></span>${ic('back')}</button>` : ''}
    ${roundRow([
      photoBillOk() && { ic: 'spark', t: 'From a photo', tone: 'violet', href: `#/bill/${gstOn() ? 'gst' : 'cash'}/photo` },
      can('quotes.view') && srv56() && { ic: 'file', t: 'Quotes', tone: 'teal', href: '#/docs' },
      can('creditnotes.view') && { ic: 'undo', t: 'Returns', tone: 'orange', href: '#/returns/sale' },
      canCollect() && { ic: 'rupee', t: 'Collect', tone: 'green', href: '#/collect' },
    ])}
    ${draftsCard([...(can('bills.create') ? ['gst', 'non_gst'] : []), ...(S().docs || []), ...(can('payments.receive') ? ['cpay'] : [])])}
    ${full ? `<div class="lhead"><div class="search">${ic('search')}<input id="q" type="search" placeholder="Bill no., customer or phone"></div>${sortBtn('bills', BILL_SORTS, 'Bill date')}</div>
      <div class="chips">${chipGroup('show', [['', 'All'], ['unpaid', 'Unpaid'], ...(gstOn() ? [['gst', 'GST'], ['cash', 'Cash']] : [])], '')}</div>` : '<h2 class="sec">Recent bills</h2>'}<div id="rb"><div class="spin"></div></div>`;
  draftsWire(main, () => routes.bills());
  if ($('#fbill')) $('#fbill').onclick = () => billChooser();
  const load = async () => {
    const el = $('#rb'), my = ++seq, [from, to] = full ? listRange('bills') : ['', ''];
    try {
      const L = full ? (await api('bills', { q, show, sort: sortGet('bills', BILL_SORTS), from, to })).rows.filter(b => !from || b.date >= from && b.date <= to) : can('bills.create') ? (await api('bill_start')).recent : [];
      if (my !== seq || !el.isConnected) return;
      el.innerHTML = (from ? listSum(L, 'bills') : '') + (L.length ? `<div class="list">${L.map(b => { const due = b.paid === undefined ? 0 : Math.round((b.total - b.paid) * 100) / 100; return `<button class="row" data-bill="${b.id}"><span class="av">${esc(initials(b.customer))}</span>
          <span class="grow"><div class="t">${esc(b.customer)}</div><div class="d">${esc(b.no)} · ${dago(b.date)} <span class="badge ${b.type === 'gst' ? 'ed' : ''}">${b.type === 'gst' ? 'GST' : 'Cash'}</span></div></span>
          <span class="right"><div class="b num">${inr2(b.total)}</div><span class="badge ${b.status === 'paid' ? 'ok' : 'out'}">${b.status === 'paid' ? 'Paid' : due > 0.5 ? 'due ' + inr2(due) : b.status === 'partial' ? 'Part paid' : 'Unpaid'}</span></span></button>`; }).join('')}</div>${!from && L.length >= 100 ? '<p class="small muted" style="text-align:center">First 100 shown · search to find more</p>' : ''}` : `<div class="card empty">${q || show ? 'Nothing found' : from ? 'No bills on these dates' : 'No bills yet'}</div>`);
      el.querySelectorAll('[data-bill]').forEach(b => b.onclick = () => go('#/billview/' + b.dataset.bill));
    } catch (e) { showError(el, e, load); }
  };
  if (full) { $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); }); sortWire(main, 'bills', BILL_SORTS, load, 'Bill date'); wireChips(main, (k, v) => { show = v; load(); }); }
  load();
}

/** Head of a customer / supplier page: name, what is owed, then the round buttons. */
const partyHero = (p, tone, word, amount, sub) => `<div class="phero ${tone}"><div class="ph-top">${p.photo ? `<img class="ph-av" src="${p.photo}" alt="Shop photo" id="shopimg">` : `<span class="ph-av">${esc(initials(p.name))}</span>`}<div class="grow"><b>${esc(p.name)}</b><small>${esc([p.phone, p.gstin].filter(Boolean).join(' · '))}</small></div></div>
    <div class="ph-l">${word}</div><div class="ph-v">${up(Math.abs(amount))}</div><div class="ph-s">${sub}</div></div>`;

/** Adds the screens of this file (called at the end of app.js). */
function uiRoutes() {
  routes.home = () => isRoute() ? routes.rcToday() : homeScreen();   // app 1.45: a route user's home is Today's plan
  Object.assign(routes, { collect: collectScreen, tile: tileScreen, docs: docsScreen, doc: docScreen, item: itemScreen, bills: billsScreen });
}
