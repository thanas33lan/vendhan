/*
 * App 1.59 — How to use: short lessons for beginners (☰ → How to use, More → How to use, and a card on Home at first).
 * A lesson opens the real screens and points at the real button; the screen under it cannot be touched, so nothing is saved.
 * Loaded before app.js like ui.js; learnRoutes() at the end of app.js adds the screen.
 */

// a step: {at: screen, tap: button pressed first (opens a sheet), sel: what is pointed at, t: title, d: words, opt: left out when not on the screen}
function lessons() {
  const kinds = billKinds(), asks = kinds.length > 1 || photoBillOk(), billAt = '#/bill/' + (can('bills.create') ? 'cash' : (kinds[0] || [''])[0]);
  return [
    { k: 'home', ic: 'home', tone: 'blue', t: 'Find your way', d: 'What is where on Home', ok: true, steps: [
      { at: '#/home', sel: '.hrem', opt: 1, t: 'Reminders', d: 'Who has to pay you today, and whom you have to pay.' },
      { at: '#/home', sel: '.front .collect', opt: 1, t: 'Collect', d: 'Tap this when a customer gives you money for old bills.' },
      { at: '#/home', sel: '#fbill', opt: 1, t: 'Bill', d: 'Tap this when you sell something.' },
      { at: '#/home', sel: '#pline', opt: 1, t: 'Dates', d: 'The figures below are for these dates. Tap here to see today, last month or any days you choose.' },
      { at: '#/home', sel: '.tile.hero', opt: 1, t: 'Figures', d: 'Tap any figure to see the bills behind it.' },
      { at: '#/home', sel: 'nav.tabs', t: 'The bar at the bottom', d: 'It takes you to the main parts of the shop. Search finds everything.' },
      { at: '#/home', sel: '#hmenu', opt: 1, t: 'Menu', d: 'All the other pages, notifications and these lessons are here.' },
    ] },
    { k: 'bill', ic: 'bill', tone: 'blue', t: 'Make a bill', d: 'From choosing the product to sending the bill', ok: can('bills.create'), steps: [
      { at: '#/home', sel: '#fbill', t: 'Start here', d: 'Tap Bill on Home.' },
      asks && { at: '#/home', tap: '#fbill', sel: '.bk', t: 'Choose the kind', d: 'Cash bill has no GST. GST invoice is the tax invoice.' },
      { at: billAt, sel: '#cust', t: 'Customer', d: 'Tap to choose the customer. For someone who pays and goes, leave it as Walk-in customer.' },
      { at: billAt, sel: '#addp', t: 'Add product', d: 'Search by name or scan the barcode. Add as many products as you need.' },
      { at: billAt, sel: '.btable', t: 'Check the items', d: 'Change the quantity or type a discount in percent. Tap an item to change its rate.' },
      { at: billAt, sel: '.billbar', t: 'Payment and save', d: 'After you add a product, the payment box appears. Choose Cash, UPI or Credit, then press this button.' },
      { t: 'Send the bill', d: 'The saved bill opens. From there you can print it or share it on WhatsApp.' },
    ] },
    { k: 'collect', ic: 'rupee', tone: 'green', t: 'Collect money', d: 'When a customer pays an old balance', ok: canCollect(), steps: [
      { at: '#/home', sel: '.front .collect', t: 'Start here', d: 'Tap Collect on Home.' },
      { at: '#/collect', sel: '#chero', opt: 1, t: 'What came in', d: 'The money collected today. Change the day above it, tap Cash or UPI to see only those.' },
      { at: '#/collect', sel: '.cgo', opt: 1, t: 'Collect from customer', d: 'Tap this when a customer pays. New customer makes a new account first.' },
      { at: '#/collect/new', sel: '.lhead', t: 'Find the customer', d: 'Type the name or phone number. The highest due is first.' },
      { at: '#/collect/new', sel: '#res .row', opt: 1, t: 'Tap the customer', d: 'The amount on the right is what the customer owes you.' },
      { at: '#/collect/new', tap: '#res .row', sel: '#sheet [name=amount]', opt: 1, t: 'Amount', d: 'The full balance is filled in. If less is paid, type what you received.' },
      { at: '#/collect/new', tap: '#res .row', sel: '#sheet [data-chips="mode"]', opt: 1, t: 'How it was paid', d: 'Choose Cash, UPI, Card, Bank or Cheque.' },
      { at: '#/collect/new', tap: '#res .row', sel: '#sheet button[type=submit]', opt: 1, t: 'Save payment', d: 'The balance goes down and a receipt is ready to share.' },
    ] },
    { k: 'remind', ic: 'bell', tone: 'orange', t: 'Reminders', d: 'Never forget a cheque or a payment', ok: can('reminders.view'), steps: [
      can('reminders.send') && { at: '#/reminders', sel: '#tadd', t: 'New reminder', d: 'Tap + to add a cheque, a payment or a to-do.' },
      can('reminders.send') && { at: '#/reminders', tap: '#tadd', sel: '#sheet [name=date]', t: 'Date', d: 'Choose the day. If you also give a time, the phone rings then.' },
      { at: '#/reminders', sel: '.rrow', opt: 1, t: 'Your reminders', d: 'Call the customer, or press Collect when the money comes. The reminder closes by itself.' },
      { at: '#/reminders', sel: '.rrow .rr-m', opt: 1, t: 'Open a reminder', d: 'Tap it to change the date or cancel it. Tap the name there to see the customer.' },
      { t: 'In the morning', d: 'The app tells you every morning what is due. Change the time in More, Notifications.' },
    ] },
    { k: 'product', ic: 'box', tone: 'teal', t: 'Products and stock', d: 'Add a product and see what is left', ok: can('items.view'), steps: [
      can('items.create') && { at: '#/stock', sel: '#addp', t: 'New product', d: 'Tap + and enter the name, the price and how many you have.' },
      { at: '#/stock', sel: '.lhead', t: 'Find a product', d: 'Type its name, code or brand. With the scan button you can read the barcode.' },
      { at: '#/stock', sel: '#cnt .tiles', t: 'What is running low', d: 'Tap Low or Out to see what to order.' },
      { t: 'The count looks after itself', d: 'A bill takes the goods out of stock. A purchase brings them in.' },
    ] },
    { k: 'customer', ic: 'users', tone: 'violet', t: 'Customers', d: 'Save a customer and see the balance', ok: can('customers.view'), steps: [
      can('customers.create') && { at: '#/customers', sel: '#add', t: 'New customer', d: 'Tap + and enter the name and phone number. The rest can wait.' },
      { at: '#/customers', sel: '.lhead', t: 'Find a customer', d: 'Type the name or phone number.' },
      { at: '#/customers', sel: '#res .row', opt: 1, t: 'Open a customer', d: 'Tap the name to see the bills, the payments and the balance. You can call or send a message from there.' },
    ] },
    { k: 'buy', ic: 'truck', tone: 'orange', t: 'Enter a purchase', d: 'When goods come from a supplier', ok: can('purchases.create') && can('purchases.view'), steps: [
      { at: '#/purchases', sel: '.nb.gst', t: 'Start here', d: 'Tap New purchase when the goods arrive with a bill.' },
      { at: '#/buy', sel: '#sup', t: 'Supplier', d: 'Choose who sent the goods, or add a new supplier.' },
      { at: '#/buy', sel: '#addp', t: 'Add product', d: 'Add each line of the bill with its quantity and price.' },
      { t: 'Save purchase', d: 'The goods go into stock, and what you did not pay is added to the supplier’s balance.' },
      aiScan() && { at: '#/purchases', sel: '#scanb', t: 'Or let the AI type', d: 'Take a photo of the supplier’s bill. Check the lines before you save.' },
    ] },
    { k: 'money', ic: 'chart', tone: 'violet', t: 'See how the shop is doing', d: 'Sales, dues and expenses', ok: repOk(), steps: [
      { at: '#/home', sel: '.tiles.rise', t: 'On Home', d: 'Sales, money collected, dues and stock at a glance.' },
      can('expenses.add') && { at: '#/expenses', sel: '#eadd2, #eadd', opt: 1, t: 'Write down expenses', d: 'Tea, transport, rent. Add them the same day so that nothing is forgotten.' },
      { at: '#/reports', sel: '#main .card', opt: 1, t: 'Reports', d: 'Tap a bar or a name to see the details.' },
    ] },
    // deleting: one short lesson for each kind (g: 'del' = the second list of the screen)
    { k: 'delcustomer', g: 'del', ic: 'users', tone: 'red', t: 'Delete a customer', d: 'For a customer added by mistake', ok: can('customers.view') && can('customers.edit'), steps: [
      { at: '#/customers', sel: '.lhead', t: 'Find the customer', d: 'Type the name or phone number, then tap the name.' },
      { at: '#/customers', tap: '#res .row', sel: '#plus', opt: 1, t: 'Tap +, then Delete', d: 'The app tells you what will happen. Tap the red button to go on, or Keep it.' },
      { t: 'Deleted or hidden', d: 'A customer without bills or payments is deleted for good. One with bills is only hidden, so the old bills stay correct.' },
    ] },
    { k: 'delsupplier', g: 'del', ic: 'truck', tone: 'red', t: 'Delete a supplier', d: 'For a supplier added by mistake', ok: can('suppliers.view') && can('suppliers.edit'), steps: [
      { at: '#/purchases', sel: '#q', t: 'Find the supplier', d: 'Type the name or phone number, then tap the name.' },
      { at: '#/purchases', tap: '#res .row', sel: '#plus', opt: 1, t: 'Tap +, then Delete', d: 'The app tells you what will happen. Tap the red button to go on, or Keep it.' },
      { t: 'Deleted or hidden', d: 'A supplier without purchases or payments is deleted for good. One with purchases is only hidden, so the old records stay correct.' },
    ] },
    { k: 'delproduct', g: 'del', ic: 'box', tone: 'red', t: 'Delete a product', d: 'For a product you no longer sell', ok: can('items.view') && can('items.edit'), steps: [
      { at: '#/stock', sel: '.lhead', t: 'Find the product', d: 'Type its name or code, then tap it.' },
      { at: '#/stock', tap: '#res .row', sel: '#plus', opt: 1, t: 'Tap +, then Delete', d: 'A product never bought or sold is deleted for good, a used one is only hidden.' },
    ] },
    { k: 'delbill', g: 'del', ic: 'bill', tone: 'red', t: 'Cancel a bill', d: 'The goods come back into stock', ok: can('bills.view') && can('bills.delete'), steps: [
      { at: '#/bills', sel: '#main .row', opt: 1, t: 'Open the bill', d: 'Tap the bill in the list.' },
      { t: 'Tap +, then Cancel bill', d: 'The goods come back into stock, and the bill and the payments on it are removed. This cannot be undone.' },
      { t: 'Only a small mistake?', d: 'Then do not cancel it. Tap + and choose Edit bill.' },
    ] },
    { k: 'delpurchase', g: 'del', ic: 'truck', tone: 'red', t: 'Delete a purchase', d: 'For a purchase entered twice or wrongly', ok: can('purchases.view') && can('purchases.delete'), steps: [
      { at: '#/purchases', sel: '#res .row', opt: 1, t: 'Open the purchase', d: 'Tap the supplier, then the purchase. The delete button is at the bottom of the purchase.' },
      { t: 'The admin confirms', d: 'The app sends a request. The purchase is deleted when the admin confirms it on the website, in Delete requests.' },
      { t: 'If it says no', d: 'When its goods are already sold, a purchase cannot be deleted. Edit it instead.' },
    ] },
    { k: 'delpayment', g: 'del', ic: 'rupee', tone: 'red', t: 'Delete a payment', d: 'For a payment entered by mistake', ok: can('customers.view') && can('payments.delete'), steps: [
      { t: 'Open the ledger', d: 'Open the customer or supplier and tap Ledger.' },
      { t: 'Tap the red bin', d: 'It is in the row of the payment. The amount goes back on the balance. To correct the amount only, tap the pencil.' },
    ] },
  ].filter(l => l.ok).map(l => ({ ...l, steps: l.steps.filter(Boolean) }));
}

const learnDone = () => store.get('learnDone', []);
/** Home: a card for someone new (first two weeks on this phone, until a lesson is done or it is closed). */
function learnCard() {
  const first = store.get('firstUse', 0);
  if (store.get('learnHide', 0) || learnDone().length || (first && Date.now() - first > 14 * 86400000)) return '';
  return `<div class="card lcard"><span class="mi violet">${ic('play')}</span><div class="grow"><b>New to Billora?</b><small>Short lessons show you each button. Nothing is saved while you learn.</small>
    <div class="lc-a"><button type="button" class="btn sm" data-lgo>Start</button><button type="button" class="btn light sm" data-lno>Not now</button></div></div></div>`;
}
function learnWire(root) {
  if ($('[data-lgo]', root)) $('[data-lgo]', root).onclick = () => tourStart('home');
  if ($('[data-lno]', root)) $('[data-lno]', root).onclick = e => { store.set('learnHide', 1); e.currentTarget.closest('.lcard').remove(); toast('You find the lessons in the menu: How to use'); };
}

const LEARN_QA = [
  ['The customer pays only a part', 'Choose the customer on the bill and type the amount paid now. The rest is added to the balance.'],
  ['I left a bill half way', 'It is kept on this phone. Open Billing and tap it to carry on.'],
  ['I made a mistake in a bill', 'Open the bill and choose Edit. If you do not see Edit, ask the admin of your shop.'],
  ['I want to delete something', 'See the lessons under How to delete on this screen.'],
  ['I forgot the app PIN', 'On the PIN screen tap Forgot PIN, then sign in with your password and choose a new PIN.'],
  ['I want the app in my language', 'Open More, then Languages.'],
];
function learnScreen() {
  const main = frame('settings', { back: true, title: 'How to use', sub: 'Lessons for beginners' });
  const all = lessons(), L = all.filter(l => !l.g), DEL = all.filter(l => l.g === 'del'), done = learnDone(), n = L.filter(l => done.includes(l.k)).length, next = L.find(l => !done.includes(l.k));
  const row = l => `<button type="button" class="row" data-l="${l.k}"><span class="mi ${l.tone}">${ic(l.ic)}</span><span class="grow"><div class="t">${l.t}</div><div class="d wrap">${l.d}</div></span>
      ${done.includes(l.k) ? `<span class="badge ok">${ic('check', 'sm')}Done</span>` : ic('play', 'lplay')}</button>`;
  main.innerHTML = `<div class="card lhero"><b>${n === L.length ? 'You have seen every lesson' : 'Learn on the real screens'}</b>
      <p>The app points at each button and tells you what it does. You cannot break anything: nothing is saved during a lesson.</p>
      <div class="lbar" role="img" aria-label="${n} / ${L.length}"><i style="width:${Math.round(n / L.length * 100)}%"></i></div>
      ${next ? `<button type="button" class="btn" data-l="${next.k}">${ic('play')}<span>${n ? 'Next lesson' : 'Start'}</span></button>` : ''}</div>
    <div class="list">${L.map(row).join('')}</div>
    ${DEL.length ? `<h2 class="sec">How to delete</h2><div class="list">${DEL.map(row).join('')}</div>` : ''}
    <h2 class="sec">Watch in Tamil</h2>
    <div class="list">${L.filter(l => LEARN_VIDS.includes(l.k)).map(l => `<button type="button" class="row" data-v="${l.k}"><span class="mi ${l.tone}">${ic('play')}</span><span class="grow"><div class="t">${l.t}</div><div class="d wrap">Video with Tamil voice and subtitles</div></span>${ic('play', 'lplay')}</button>`).join('')}</div>
    <h2 class="sec">When you are stuck</h2>
    <div class="card lqa">${LEARN_QA.map(([q, a]) => `<details><summary>${q}</summary><p>${a}</p></details>`).join('')}</div>`;
  main.querySelectorAll('[data-l]').forEach(b => b.onclick = () => tourStart(b.dataset.l));
  main.querySelectorAll('[data-v]').forEach(b => b.onclick = () => learnVideo(L.find(l => l.k === b.dataset.v)));
}
// app 1.73: each lesson as a short video (Tamil voice and subtitles, made with tools/videos), kept on codewemedia.com
const LEARN_VID_BASE = 'https://codewemedia.com/downloads/videos/app/';
const LEARN_VIDS = ['home', 'bill', 'collect', 'remind', 'product', 'customer', 'buy', 'money'];
function learnVideo(l) {
  if (!l) return;
  const card = sheet(`<h2>${esc(l.t)}</h2><p class="muted small">Tamil voice and subtitles. It needs the internet.</p>
    <video class="lvid" src="${LEARN_VID_BASE + l.k}.mp4" controls autoplay playsinline preload="metadata"></video>
    <div class="err" hidden>The video did not load. Check the internet and try again.</div>
    <button type="button" class="btn light" data-close>Close</button>`);
  const v = $('video', card); v.onerror = () => { v.hidden = true; $('.err', card).hidden = false; };
}

// ------------------------------------------------------------------ the pointer over the real screen
let tour = null;   // {k, steps, i, run, hash, el, timer}
const tourSeen = sel => [...document.querySelectorAll(sel)].find(x => x.offsetParent !== null || x.getClientRects().length) || null;
async function tourFind(sel, ms, run) {
  for (const end = Date.now() + ms; ;) {
    const el = tourSeen(sel);
    if (el || !tour || tour.run !== run || Date.now() > end) return el;
    await new Promise(ok => setTimeout(ok, 80));
  }
}
function tourStart(k) {
  const l = lessons().find(x => x.k === k); if (!l) return;
  if (tour) tourStop(true);
  const box = document.createElement('div');
  box.id = 'tour'; box.className = 'tour'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-label', 'How to use');
  box.innerHTML = `<div class="tr-hole" hidden></div><div class="tr-box" tabindex="-1"><button type="button" class="icon-btn tr-x" aria-label="Stop the lesson">${ic('close')}</button>
    <b class="tr-t"></b><p class="tr-d" aria-live="polite"></p><div class="tr-f"><small class="num"></small><button type="button" class="btn light sm" data-tb>Back</button><button type="button" class="btn sm" data-tn></button></div></div>`;
  document.body.appendChild(box);
  tour = { k, steps: l.steps, i: 0, run: 0, hash: location.hash, el: null, timer: setInterval(tourPlace, 200) };
  $('.tr-x', box).onclick = () => tourStop();
  $('[data-tb]', box).onclick = () => tourStep(tour.i - 1, -1);
  $('[data-tn]', box).onclick = () => tour.i >= tour.steps.length - 1 ? tourEnd() : tourStep(tour.i + 1, 1);
  tourStep(0, 1);
}
async function tourStep(i, dir) {
  if (!tour) return;
  if (i < 0) i = 0;
  if (i >= tour.steps.length) return tourEnd();
  const s = tour.steps[i], run = ++tour.run, box = $('#tour'), live = () => tour && tour.run === run;
  box.classList.add('wait');
  if (!$('#sheet').hidden && !s.tap) { await closeSheet(); if (!live()) return; }
  if (s.at && (location.hash || '#/home') !== s.at) {
    if (!$('#sheet').hidden) { await closeSheet(); if (!live()) return; }
    tour.hash = s.at; location.hash = s.at;
    await new Promise(ok => setTimeout(ok, 60)); if (!live()) return;   // the old screen is gone before we look for the button
  }
  if (s.tap && $('#sheet').hidden) {
    const b = await tourFind(s.tap, s.opt ? 4000 : 8000, run); if (!live()) return;
    if (b) { tour.tapped = true; b.click(); }   // the button may open its own screen: the lesson goes along
  }
  const el = s.sel ? await tourFind(s.sel, s.opt ? 4000 : 8000, run) : null;
  if (!live()) return;
  tour.tapped = false;
  if (s.sel && !el && s.opt) return tourStep(i + (i === 0 ? 1 : dir), i === 0 ? 1 : dir);   // not on this phone's screen: the next one
  tour.i = i; tour.el = el; tour.at = '';
  tourScroll();
  $('.tr-t', box).textContent = s.t; $('.tr-d', box).textContent = s.d;
  $('.num', box).textContent = (i + 1) + ' / ' + tour.steps.length;
  $('[data-tb]', box).hidden = i === 0;
  $('[data-tn]', box).textContent = i === tour.steps.length - 1 ? 'Finish' : 'Next';
  box.classList.remove('wait');
  tourPlace();
  $('.tr-box', box).focus({ preventScroll: true });
}
const tourScroll = () => { const el = tour.el; if (el) el.scrollIntoView({ block: el.offsetHeight > innerHeight * 0.5 ? 'start' : 'center' }); };
/** Keeps the light on the button (the screen may draw itself again) and the words beside it. */
function tourPlace() {
  const box = $('#tour'); if (!tour || !box || box.classList.contains('wait')) return;
  const s = tour.steps[tour.i], hole = $('.tr-hole', box), card = $('.tr-box', box);
  if (tour.el && !tour.el.isConnected) { tour.el = tourSeen(s.sel); tourScroll(); }
  const r = tour.el ? tour.el.getBoundingClientRect() : null, at = r ? [r.left, r.top, r.width, r.height, innerHeight, card.offsetHeight].map(Math.round).join() : 'none' + innerHeight + card.offsetHeight;
  if (at === tour.at) return;
  tour.at = at;
  hole.hidden = !r; box.classList.toggle('plain', !r);
  if (!r) { card.style.top = Math.max(16, (innerHeight - card.offsetHeight) / 2) + 'px'; return; }
  const p = 6, top = Math.max(4, r.top - p), bot = Math.min(innerHeight - 4, r.bottom + p), left = Math.max(4, r.left - p), right = Math.min(innerWidth - 4, r.right + p), h = card.offsetHeight;
  Object.assign(hole.style, { top: top + 'px', left: left + 'px', width: right - left + 'px', height: Math.max(0, bot - top) + 'px', borderRadius: Math.min(22, (bot - top) / 2) + 'px' });
  card.style.top = (innerHeight - bot >= h + 26 ? bot + 14 : top >= h + 26 ? top - h - 14 : innerHeight - h - 16) + 'px';
}
function tourStop(quiet) {
  if (!tour) return;
  clearInterval(tour.timer); tour = null;
  $('#tour').remove();
  if (!$('#sheet').hidden) closeSheet();
  if (!quiet) toast('Lesson stopped. Start it again from How to use');
}
async function tourEnd() {
  const k = tour.k, done = learnDone();
  tourStop(true);
  if (!done.includes(k)) store.set('learnDone', [...done, k]);
  toast('Lesson finished');
  setTimeout(() => go('#/learn'), 80);   // a sheet that was open steps back in history first
}
addEventListener('hashchange', () => { if (tour && tour.tapped) { tour.tapped = false; tour.hash = location.hash; return; } if (tour && (location.hash || '#/home') !== (tour.hash || '#/home')) tourStop(true); });   // a notification opened another screen
function learnRoutes() { routes.learn = () => isRoute() ? go('#/home') : learnScreen(); }
