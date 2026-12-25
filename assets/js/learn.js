/*
 * How to use (website): short lessons on the real pages, like the app's (mobile/www/learn.js).
 * A lesson opens the real page and points at the real button; the page under it cannot be clicked or typed in,
 * so nothing is saved. It may move from page to page: where it is is kept in sessionStorage.
 * Lessons this login may see: window.LEARN (includes/learn.php). Page: admin/learn.php. Card on the Dashboard at first.
 */
(function () {
  const C = window.LEARN; if (!C) return;
  const T = s => (typeof window.t === 'function' ? window.t(s) : s);   // assets/js/lang.js
  const OK = C.ok || {}, LAST = C.last || {};   // last: the newest record of each kind (deleting lessons)
  const KEY = 'learn.' + C.uid + '.';
  const ls = { get: (k, d) => { try { const v = localStorage.getItem(KEY + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
               set: (k, v) => { try { localStorage.setItem(KEY + k, JSON.stringify(v)); } catch (e) {} } };
  const ss = { get: () => { try { return JSON.parse(sessionStorage.getItem(KEY + 'run') || 'null'); } catch (e) { return null; } },
               set: v => { try { v ? sessionStorage.setItem(KEY + 'run', JSON.stringify(v)) : sessionStorage.removeItem(KEY + 'run'); } catch (e) {} } };
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const base = (typeof BASE_URL === 'string' ? BASE_URL : '/').replace(/\/?$/, '/');
  const abs = at => new URL(base + at, location.href);
  const path = p => p.replace(/\.php$/, '').replace(/\/index$/, '/');   // admin/ = admin/index = admin/index.php (links are written without .php)
  const link = (p, all) => [p, p + '.php'].map(x => (all ? 'a' : 'a.btn') + '[href$="' + x + '"]').join(', ');   // a link to that page
  const here = at => path(abs(at).pathname) === path(location.pathname);

  // a step: {at: page, sel: what is pointed at, up: point at its closest(up) instead, t: title, d: words,
  //          opt: left out when it is not on the page}. A step without sel is a note in the middle of the page.
  function lessons() {
    const D = 'admin/index.php', BILL = 'admin/invoices/edit.php';
    return [
      { k: 'home', ic: 'bi-compass', tone: 'blue', t: 'Find your way', d: 'The menu, search and the Dashboard', ok: OK.home, steps: [
        { at: D, sel: '.sidebar .sidebar-list', opt: 1, t: 'The menu', d: 'Every page of the shop is in this menu. Click a heading, such as Sales or Purchases, to see its pages.' },
        { at: D, sel: '.nav-finder', t: 'Search', d: 'Find any page, customer, product or bill by typing a few letters. From any page press Ctrl + K.' },
        { at: D, sel: '.dash-head form', opt: 1, t: 'Dates', d: 'The figures below are for these dates. Click to see today, last month or any days you choose.' },
        { at: D, sel: '.dash-head ~ .row', opt: 1, t: 'Figures', d: 'Sales, money collected, what customers owe you and what you owe suppliers. Click a figure to see the bills behind it.' },
        { at: D, sel: '#dashTasks', opt: 1, t: 'Reminders', d: 'Cheques, payments and to-dos that are due. Collect or pay straight from here.' },
        { at: D, sel: '.dash-head .btn-primary', opt: 1, t: 'New bill', d: 'Click this when you sell something.' },
        { at: D, sel: '#noteNav', opt: 1, t: 'Messages', d: 'Messages from the shop and news about the software come here.' },
        { at: D, sel: '#navUserDrop', t: 'Your name', d: 'My profile, your photo, Settings and these lessons are here. Log out when you leave the computer.' },
      ] },
      { k: 'bill', ic: 'bi-receipt', tone: 'blue', t: 'Make a bill', d: 'From the customer to the saved bill', ok: OK.bill, steps: [
        OK.home && { at: D, sel: '.dash-head .btn-primary', t: 'Start here', d: 'Click New bill on the Dashboard, or press N then B on any page.' },
        { at: BILL, sel: '#invType', opt: 1, t: 'Kind of bill', d: 'Cash bill has no GST. GST invoice is the tax invoice.' },
        { at: BILL, sel: '#custSelect', t: 'Customer', d: 'Type the name or phone number to choose the customer. For someone who pays and goes, leave it as walk-in.' },
        { at: BILL, sel: '#lines', t: 'Products', d: 'Type the product name or code, or scan the barcode. Change the quantity, the rate, or type a discount in percent (10 = 10 % off).' },
        { at: BILL, sel: '#t_total', up: 'table', opt: 1, t: 'Totals', d: 'GST and the round off are worked out for you.' },
        { at: BILL, sel: '#paidNow', t: 'Paid now', d: 'Type what the customer paid now and how (cash, UPI, card…). What is not paid is added to the customer’s balance.' },
        { at: BILL, sel: '#billForm button.btn-lg', t: 'Save the bill', d: 'Click Save Bill. The stock goes down by itself.' },
        { t: 'Print or send', d: 'The saved bill opens. From there you can print it, download the PDF or send it on WhatsApp.' },
      ] },
      { k: 'collect', ic: 'bi-cash-coin', tone: 'green', t: 'Receive payment', d: 'When a customer pays an old balance', ok: OK.collect, steps: [
        OK.home && { at: D, sel: link('customers/collect'), opt: 1, t: 'Start here', d: 'Click Receive payment on the Dashboard.' },
        { at: 'admin/customers/collect.php', sel: '.ua-hero', t: 'To collect', d: 'What all customers owe you together.' },
        { at: 'admin/customers/collect.php', sel: 'input[data-ua-find]', t: 'Find the customer', d: 'Type the name or phone number. The highest balance is at the top.' },
        { at: 'admin/customers/collect.php', sel: '.ua-pick', opt: 1, t: 'Click the customer', d: 'The amount on the right is what the customer owes you.' },
        { t: 'Record the payment', d: 'The customer’s page opens with the payment form. The full balance is filled in: if less is paid, type what you received. Choose the mode and click Record Payment Received. A receipt is ready to print or send.' },
      ] },
      { k: 'customer', ic: 'bi-people', tone: 'violet', t: 'Customers', d: 'Add a customer and see the balance', ok: OK.customer, steps: [
        OK.custNew && { at: 'admin/customers/index.php', sel: link('admin/customers/edit'), opt: 1, t: 'New customer', d: 'Click this to add a customer.' },
        { at: 'admin/customers/index.php', sel: 'input[name=q]', t: 'Find a customer', d: 'Type the name or phone number and click Search.' },
        { at: 'admin/customers/index.php', sel: '.table-responsive', opt: 1, t: 'The list', d: 'Click a name to see the bills, the payments and the balance, and to send a statement.' },
        OK.custNew && { at: 'admin/customers/edit.php', sel: 'input[name=name]', t: 'Name', d: 'The only box you must fill. The rest can wait.' },
        OK.custNew && { at: 'admin/customers/edit.php', sel: 'input[name=phone]', t: 'Phone', d: 'A 10-digit mobile number, so that bills and receipts can be sent on WhatsApp.' },
        OK.custNew && { at: 'admin/customers/edit.php', sel: '#cGstin', opt: 1, t: 'GSTIN', d: 'Only for a business customer. The state is taken from it.' },
        OK.custNew && { at: 'admin/customers/edit.php', sel: 'form button.btn-primary', t: 'Save', d: 'If a box is wrong it turns red and says why. Nothing is saved until it is right.' },
      ] },
      { k: 'product', ic: 'bi-box-seam', tone: 'teal', t: 'Products and stock', d: 'Add a product and see what is left', ok: OK.product, steps: [
        OK.itemNew && { at: 'admin/items/index.php', sel: link('admin/items/edit'), opt: 1, t: 'New product', d: 'Click this to add a product.' },
        { at: 'admin/items/index.php', sel: 'input[name=q]', t: 'Find a product', d: 'Type its name, code or brand.' },
        { at: 'admin/items/index.php', sel: '.table-responsive', opt: 1, t: 'Stock', d: 'How many you have of each product. The ⋮ button on the right opens a menu: change the stock by hand, edit, print barcode labels or show every movement.' },
        OK.itemNew && { at: 'admin/items/edit.php', sel: '#prices', opt: 1, t: 'Prices', d: 'Purchase price, selling price and MRP. Switch on Prices include GST to type the selling prices with GST.' },
        OK.itemNew && { at: 'admin/items/edit.php', sel: 'form button.btn-primary', t: 'Save', d: 'Save the product. It can be billed straight away.' },
        { t: 'The stock looks after itself', d: 'A bill takes the goods out of stock. A purchase brings them in. A return puts them back.' },
      ] },
      { k: 'buy', ic: 'bi-truck', tone: 'orange', t: 'Enter a purchase', d: 'When goods come from a supplier', ok: OK.buy, steps: [
        { at: 'admin/purchases/index.php', sel: link('admin/purchases/edit'), t: 'Start here', d: 'Click New Purchase when the goods arrive with the supplier’s bill.' },
        { at: 'admin/purchases/edit.php', sel: 'select[name=supplier_id]', t: 'Supplier', d: 'Choose who sent the goods.' },
        { at: 'admin/purchases/edit.php', sel: '#supAdd', opt: 1, t: 'New supplier', d: 'Not in the list? Type the GSTIN and the name and address are filled in.' },
        { at: 'admin/purchases/edit.php', sel: '#billNo', t: 'Bill number', d: 'The number on the supplier’s bill, and its date beside it.' },
        { at: 'admin/purchases/edit.php', sel: '#lines', t: 'Products', d: 'Each line of the bill with its quantity and price.' },
        OK.scan && { at: 'admin/purchases/edit.php', sel: 'a[href*="purchases/scan"]', opt: 1, t: 'Or upload a photo', d: 'Upload a photo of the supplier’s bill and the lines are typed for you. Check them before you save.' },
        { at: 'admin/purchases/edit.php', sel: 'form button.btn-primary', t: 'Save', d: 'The goods go into stock, and what you did not pay is added to what you owe the supplier.' },
      ] },
      { k: 'returns', ic: 'bi-arrow-counterclockwise', tone: 'red', t: 'Returns', d: 'Goods back from a customer, or back to a supplier', ok: OK.cn || OK.pr, steps: [
        OK.cn && { at: 'admin/invoices/credit_notes.php', sel: link('admin/invoices/credit_note', 1), t: 'Sales return', d: 'When a customer brings goods back. It makes a credit note.' },
        OK.cn && { at: 'admin/invoices/credit_note.php', sel: 'input[name=bill]', up: 'form', t: 'From the bill', d: 'Type the bill number. The rate, the GST and how many can come back are taken from the bill.' },
        OK.cn && { at: 'admin/invoices/credit_note.php', sel: 'select[name=customer_id]', up: 'form', opt: 1, t: 'Without a bill', d: 'Choose the customer, then the products that came back.' },
        OK.cn && { t: 'What it does', d: 'The amount comes off the customer’s balance, and the goods can go back into stock.' },
        OK.pr && { at: 'admin/purchases/returns.php', sel: link('admin/purchases/return', 1), t: 'Purchase return', d: 'When you send goods back to a supplier. It makes a debit note: the goods go out of stock and what you owe the supplier goes down.' },
        { t: 'Print or send', d: 'Open a return to print it or download the PDF. In the app you can also send it as a PDF or a picture.' },
      ] },
      { k: 'reports', ic: 'bi-bar-chart', tone: 'violet', t: 'See how the shop is doing', d: 'Profit, sales and GST', ok: OK.reports, steps: [
        { at: 'admin/reports/index.php', sel: '.card form', opt: 1, t: 'Dates', d: 'Choose the days the report is for.' },
        OK.pnl && { at: 'admin/reports/index.php', sel: link('admin/reports/pnl', 1), opt: 1, t: 'Profit & Loss', d: 'Sales, purchases and expenses on one page.' },
        OK.gst && { at: 'admin/reports/index.php', sel: link('admin/reports/gst_month', 1), opt: 1, t: 'GST for the accountant', d: 'The month’s GST bills in one file to send to your auditor.' },
        { at: 'admin/reports/index.php', sel: 'a[href="#sidebar-reports"]', opt: 1, t: 'More reports', d: 'Sales, customers, purchases, expenses, stock and the day book are under Reports in the menu.' },
      ] },
      { k: 'users', ic: 'bi-person-gear', tone: 'gray', t: 'Logins for your staff', d: 'Give each person their own login', ok: OK.users, steps: [
        { at: 'admin/settings/index.php#tu', sel: '#tu input[value=user_add]', up: '.card', t: 'Add a login', d: 'One login for each person, with a password of at least 8 characters. Never share one login.' },
        OK.roles && { at: 'admin/settings/index.php#tu', sel: '#tu .roles-banner', opt: 1, t: 'Roles', d: 'Choose what each role may open and do, page by page.' },
        { t: 'Where signed in', d: 'In the list of logins, the Action menu shows each browser and phone where that person is signed in. A browser can be signed out from there; the app on the phone stays signed in.' },
      ] },
      // deleting: one short lesson for each kind (g: 'del' = the second list of the page)
      { k: 'delcustomer', g: 'del', ic: 'bi-person-x', tone: 'red', t: 'Delete a customer', d: 'For a customer added by mistake', ok: OK.del && OK.delCust, steps: [
        { at: 'admin/customers/index.php', sel: 'input[name=q]', t: 'Find the customer', d: 'Type the name or phone number, then click the name to open the page.' },
        LAST.customer && { at: 'admin/customers/view.php?id=' + LAST.customer, sel: '[data-ua-open="#custPlus"]', opt: 1, t: 'Click +, then Delete', d: 'A box tells you what will happen. Click the red button in it to go on, or Keep it.' },
        { t: 'Deleted or hidden', d: 'A customer without bills or payments is deleted for good. One with bills is only hidden, so the old bills stay correct.' },
        { at: 'admin/customers/index.php', sel: 'select[name=filter]', t: 'Bring back a hidden one', d: 'Choose Hidden in this list, open the name and click Show again.' },
      ] },
      { k: 'delsupplier', g: 'del', ic: 'bi-shop', tone: 'red', t: 'Delete a supplier', d: 'For a supplier added by mistake', ok: OK.del && OK.delSup, steps: [
        { at: 'admin/suppliers/index.php', sel: 'input[name=q]', t: 'Find the supplier', d: 'Type the name or phone number, then click the name to open the page.' },
        LAST.supplier && { at: 'admin/suppliers/view.php?id=' + LAST.supplier, sel: '[data-ua-open="#supPlus"]', opt: 1, t: 'Click +, then Delete', d: 'A box tells you what will happen. Click the red button in it to go on, or Keep it.' },
        { t: 'Deleted or hidden', d: 'A supplier without purchases or payments is deleted for good. One with purchases is only hidden, so the old records stay correct.' },
        { at: 'admin/suppliers/index.php', sel: 'select[name=filter]', t: 'Bring back a hidden one', d: 'Choose Hidden in this list, open the name and click Show again.' },
      ] },
      { k: 'delproduct', g: 'del', ic: 'bi-box-seam', tone: 'red', t: 'Delete a product', d: 'For a product you no longer sell', ok: OK.del && OK.delItem, steps: [
        { at: 'admin/items/index.php', sel: 'input[name=q]', t: 'Find the product', d: 'Type its name or code, then click it to open the page.' },
        LAST.item && { at: 'admin/items/view.php?id=' + LAST.item, sel: '[data-ua-open="#itemPlus"]', opt: 1, t: 'Click +, then Delete', d: 'A box tells you what will happen. Click the red button in it to go on, or Keep it.' },
        { t: 'Deleted or hidden', d: 'A product never bought or sold is deleted for good. A used one is hidden: it cannot be billed, and the old bills stay correct.' },
        { at: 'admin/items/index.php', sel: 'select[name=filter]', t: 'Bring back a hidden one', d: 'Choose Inactive in this list, open the product and click Show again.' },
      ] },
      { k: 'delbill', g: 'del', ic: 'bi-receipt', tone: 'red', t: 'Cancel a bill', d: 'The goods come back into stock', ok: OK.delBill, steps: [
        { at: 'admin/invoices/index.php', sel: '.table-responsive', t: 'Open the bill', d: 'Click the bill number in the list.' },
        LAST.bill && { at: 'admin/invoices/view.php?id=' + LAST.bill, sel: '#sidePanelBtn', opt: 1, t: 'Click the gear', d: 'The bill options open at the side. Cancel Bill is at the bottom.' },
        { t: 'What it does', d: 'The goods come back into stock, and the bill and the payments on it are removed. This cannot be undone.' },
        { t: 'Only a small mistake?', d: 'Then do not cancel it. Open the bill and click Edit bill.' },
        { t: 'If it says no', d: 'A bill with a sales return can be cancelled after that return is deleted. A receipt inside a closed day bill cannot be cancelled.' },
      ] },
      { k: 'delpurchase', g: 'del', ic: 'bi-truck', tone: 'red', t: 'Delete a purchase', d: 'For a purchase entered twice or wrongly', ok: OK.del && OK.delBuy, steps: [
        { at: 'admin/purchases/index.php', sel: '.table-responsive', t: 'Open the purchase', d: 'Click the bill number in the list.' },
        LAST.purchase && { at: 'admin/purchases/view.php?id=' + LAST.purchase, sel: '[data-ua-open="#delSheet"]', opt: 1, t: 'Click Delete', d: 'The goods go out of stock again and the amount leaves the supplier’s balance. A login without the right to confirm sends a request to the admin.' },
        { t: 'If it says no', d: 'When goods of this purchase are already sold or returned, it cannot be deleted. Open it and click Edit to correct it.' },
      ] },
      { k: 'delpayment', g: 'del', ic: 'bi-cash-coin', tone: 'red', t: 'Delete a payment', d: 'For a payment entered by mistake', ok: OK.delPay, steps: [
        LAST.customer && { at: 'admin/customers/view.php?id=' + LAST.customer, sel: '[data-bs-target="#tabPayments"]', opt: 1, t: 'Open Payments', d: 'Open the customer, then click Payments. For money paid to a supplier, open the supplier in the same way.' },
        { t: 'Click the red bin', d: 'It is in the row of the payment. The amount goes back on the balance.' },
        { t: 'Only the amount is wrong?', d: 'Click the pencil beside the bin and correct it.' },
      ] },
      { k: 'delquote', g: 'del', ic: 'bi-file-earmark-text', tone: 'red', t: 'Delete a quotation', d: 'Quotation, proforma or delivery challan', ok: OK.del && OK.delQuote, steps: [
        { at: 'admin/quotations/index.php', sel: '.table-responsive', t: 'Open the quotation', d: 'Click its number in the list.' },
        LAST.quote && { at: 'admin/quotations/view.php?id=' + LAST.quote, sel: '[data-ua-open="#delSheet"]', opt: 1, t: 'Click Delete', d: 'The goods of a delivery challan come back into stock. One that is already made into a bill is kept.' },
      ] },
      { k: 'delexpense', g: 'del', ic: 'bi-wallet2', tone: 'red', t: 'Delete an expense', d: 'For an expense entered by mistake', ok: OK.delExp, steps: [
        { at: 'admin/expenses/index.php', sel: '.table-responsive', t: 'Click the bin', d: 'Find the expense in this list and click the bin in its row.' },
      ] },
      { k: 'delreturn', g: 'del', ic: 'bi-arrow-counterclockwise', tone: 'red', t: 'Delete a return', d: 'Sales return or purchase return', ok: OK.cn || OK.pr, steps: [
        OK.cn && { at: 'admin/invoices/credit_notes.php', sel: '.table-responsive', opt: 1, t: 'Sales return', d: 'Open the credit note in this list and click Delete. The stock and the balance go back to what they were.' },
        OK.pr && { at: 'admin/purchases/returns.php', sel: '.table-responsive', opt: 1, t: 'Purchase return', d: 'Open the return in this list and click Delete. The goods come back into your stock.' },
        { t: 'Check first', d: 'A deleted return cannot be brought back. You have to enter it again.' },
      ] },
    ].filter(l => l.ok).map(l => ({ ...l, steps: l.steps.filter(Boolean) }));
  }
  const done = () => ls.get('done', []);

  // ------------------------------------------------------------------ the pointer over the real page
  let tour = null;   // {k, steps, i, el, timer, run}
  const seen = el => !!el && (el.offsetParent !== null || el.getClientRects().length > 0) && getComputedStyle(el).visibility !== 'hidden';
  function target(s) {
    for (const x of document.querySelectorAll(s.sel)) {
      let el = x;
      if (el.tomselect) el = el.tomselect.wrapper;   // a search box (Tom Select) hides the real <select>
      if (s.up && el.closest(s.up)) el = el.closest(s.up);
      if (seen(el)) return el;
    }
    return null;
  }
  async function find(s, run) {
    for (const end = Date.now() + (s.opt ? 1500 : 3000); ;) {
      const el = target(s);
      if (el || !tour || tour.run !== run || Date.now() > end) return el;
      await new Promise(ok => setTimeout(ok, 80));
    }
  }

  function open(k, i, dir) {
    const l = lessons().find(x => x.k === k); if (!l) { ss.set(null); return; }
    if (tour) close(true);
    const box = document.createElement('div');
    box.id = 'learnTour'; box.className = 'learn-tour'; box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-label', T('How to use'));
    box.innerHTML = `<div class="lt-hole" hidden></div><div class="lt-box" tabindex="-1">
      <button type="button" class="btn-close lt-x" aria-label="${esc(T('Stop the lesson'))}" title="${esc(T('Stop the lesson'))} (Esc)"></button>
      <div class="lt-k small text-muted">${esc(T(l.t))}</div><b class="lt-t"></b><p class="lt-d" aria-live="polite"></p>
      <div class="lt-f"><small class="lt-n text-muted"></small><button type="button" class="btn btn-sm btn-light" data-lb>${esc(T('Back'))}</button><button type="button" class="btn btn-sm btn-primary" data-ln></button></div></div>`;
    document.body.appendChild(box);
    tour = { k, steps: l.steps, i: 0, el: null, run: 0, at: '', timer: setInterval(place, 200) };
    box.querySelector('.lt-x').onclick = () => close();
    box.querySelector('[data-lb]').onclick = () => step(tour.i - 1, -1);
    box.querySelector('[data-ln]').onclick = () => (tour.i >= tour.steps.length - 1 ? finish() : step(tour.i + 1, 1));
    box.addEventListener('mousedown', e => { if (!e.target.closest('.lt-box')) e.preventDefault(); });   // the page under it stays as it is
    document.addEventListener('keydown', keys, true);
    addEventListener('resize', place); addEventListener('scroll', place, true);
    step(i || 0, dir || 1);
  }
  // keys go to the lesson, never to the page (no typing, no shortcuts): Esc stops, arrows move
  function keys(e) {
    if (!tour) return;
    const inBox = e.target.closest && e.target.closest('.lt-box');
    if (e.key === 'Escape') { e.preventDefault(); close(); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); document.querySelector('#learnTour [data-ln]').click(); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); if (tour.i > 0) step(tour.i - 1, -1); }
    else if (e.key === 'Tab') { const b = [...document.querySelectorAll('#learnTour .lt-box button')].filter(seen); if (!b.length) return;
      const n = b.indexOf(document.activeElement); e.preventDefault(); b[(n + (e.shiftKey ? -1 : 1) + b.length) % b.length].focus(); }
    else if (inBox && (e.key === 'Enter' || e.key === ' ') && e.target.tagName === 'BUTTON') return;   // the lesson's own buttons
    else if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown', 'Home', 'End'].includes(e.key) && !e.ctrlKey && !e.altKey) return;   // scrolling the page
    else e.preventDefault();
    e.stopImmediatePropagation();
  }

  async function step(i, dir) {
    if (!tour) return;
    if (i < 0) i = 0;
    if (i >= tour.steps.length) return finish();
    const s = tour.steps[i], run = ++tour.run, box = document.getElementById('learnTour');
    if (s.at && !here(s.at)) {   // another page: carry on there
      ss.set({ k: tour.k, i, dir });
      box.classList.add('wait');
      location.href = abs(s.at).href;
      return;
    }
    ss.set({ k: tour.k, i, dir });
    box.classList.add('wait');
    const tab = s.at && abs(s.at).hash, tb = tab && document.querySelector('.nav-tabs [data-bs-target="' + tab + '"]');
    if (tb && window.bootstrap && !tb.classList.contains('active')) bootstrap.Tab.getOrCreateInstance(tb).show();   // a tab of the page (Settings → Users)
    if (document.activeElement && document.activeElement !== document.body && !document.activeElement.closest('.lt-box')) document.activeElement.blur();   // a box the page put the cursor in
    const el = s.sel ? await find(s, run) : null;
    if (!tour || tour.run !== run) return;
    if (s.sel && !el && s.opt) {   // not on this page for this login: the next one
      const nx = i + (i === 0 ? 1 : dir);
      if (nx < 0) return step(0, 1);
      return nx >= tour.steps.length ? finish() : step(nx, i === 0 ? 1 : dir);
    }
    tour.i = i; tour.el = el; tour.at = '';
    if (el) el.scrollIntoView({ block: el.offsetHeight > innerHeight * 0.55 ? 'start' : 'center', behavior: 'instant' });
    box.querySelector('.lt-t').textContent = T(s.t);
    box.querySelector('.lt-d').textContent = T(s.d);
    box.querySelector('.lt-n').textContent = (i + 1) + ' / ' + tour.steps.length;
    box.querySelector('[data-lb]').hidden = i === 0;
    box.querySelector('[data-ln]').textContent = T(i === tour.steps.length - 1 ? 'Finish' : 'Next');
    box.classList.remove('wait');
    place();
    box.querySelector('[data-ln]').focus({ preventScroll: true });
  }
  /** Keeps the light on the button and the words beside it (the page may move under it). */
  function place() {
    const box = document.getElementById('learnTour'); if (!tour || !box || box.classList.contains('wait')) return;
    const s = tour.steps[tour.i], hole = box.querySelector('.lt-hole'), card = box.querySelector('.lt-box');
    if (tour.el && !tour.el.isConnected) tour.el = s.sel ? target(s) : null;
    const r = tour.el ? tour.el.getBoundingClientRect() : null;
    const at = r ? [r.left, r.top, r.width, r.height, innerWidth, innerHeight, card.offsetHeight].map(Math.round).join() : 'none' + innerWidth + innerHeight;
    if (at === tour.at) return;
    tour.at = at;
    hole.hidden = !r; box.classList.toggle('plain', !r);
    const w = card.offsetWidth, h = card.offsetHeight;
    if (!r) { card.style.top = Math.max(16, (innerHeight - h) / 2) + 'px'; card.style.left = Math.max(16, (innerWidth - w) / 2) + 'px'; return; }
    const p = 6, top = Math.max(4, r.top - p), bot = Math.min(innerHeight - 4, r.bottom + p), left = Math.max(4, r.left - p), right = Math.min(innerWidth - 4, r.right + p);
    Object.assign(hole.style, { top: top + 'px', left: left + 'px', width: Math.max(0, right - left) + 'px', height: Math.max(0, bot - top) + 'px' });
    let y, x;
    if (innerHeight - bot >= h + 24) y = bot + 12;                    // below
    else if (top >= h + 24) y = top - h - 12;                         // above
    else y = null;
    if (y !== null) x = Math.min(Math.max(16, left), innerWidth - w - 16);
    else if (innerWidth - right >= w + 24) { x = right + 12; y = Math.min(Math.max(16, top), innerHeight - h - 16); }   // right
    else if (left >= w + 24) { x = left - w - 12; y = Math.min(Math.max(16, top), innerHeight - h - 16); }              // left
    else { x = Math.max(16, (innerWidth - w) / 2); y = innerHeight - h - 16; }
    card.style.top = y + 'px'; card.style.left = x + 'px';
  }
  function close(quiet) {
    if (!tour) return;
    clearInterval(tour.timer); tour = null; ss.set(null);
    document.removeEventListener('keydown', keys, true);
    removeEventListener('resize', place); removeEventListener('scroll', place, true);
    const b = document.getElementById('learnTour'); if (b) b.remove();
    if (!quiet) note(T('Lesson stopped. Start it again from How to use, under your name at the top.'));
  }
  function finish() {
    const k = tour.k, d = done();
    close(true);
    if (!d.includes(k)) ls.set('done', [...d, k]);
    ss.set({ fin: k });
    location.href = C.page;
  }
  function note(msg, type) {
    const fb = document.getElementById('flashBox'); if (!fb) return;
    fb.insertAdjacentHTML('beforeend', `<div class="alert alert-${type || 'info'} alert-dismissible fade show" role="alert">${esc(msg)}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>`);
  }

  // ------------------------------------------------------------------ How to use page, Dashboard card
  const QA = [
    ['The customer pays only a part', 'On the bill, type what was paid in Paid now. The rest is added to the customer’s balance and shows on the Dashboard under To collect.'],
    ['I made a mistake in a bill', 'Open the bill and click Edit bill. If you do not see it, ask the admin of your shop.'],
    ['I want to delete something', 'See the lessons under How to delete on this page: a customer, supplier, product, bill, purchase or payment.'],
    ['I cannot find a page', 'Press Ctrl + K and type what you are looking for: a page, a customer, a product or a bill number.'],
    ['A box turned red', 'The words under it say what is wrong, such as a phone number with too few digits. Correct it and save again.'],
    ['I forgot my password', 'On the sign-in page click Forgot password, or ask the admin of your shop to set a new one.'],
    ['I want the website in my language', 'Click your name at the top, then My profile, and choose the language.'],
    ['I am leaving the computer', 'Click your name at the top and Log out. After 8 hours without use the website signs you out by itself.'],
  ];
  function page(root) {
    const A = lessons(), L = A.filter(l => !l.g), DEL = A.filter(l => l.g === 'del'), d = done(), n = L.filter(l => d.includes(l.k)).length, next = L.find(l => !d.includes(l.k));
    const run = ss.get(); if (run && run.fin) { ss.set(null); const l = A.find(x => x.k === run.fin); if (l) note(T('Lesson finished') + ': ' + T(l.t), 'success'); }
    const row = l => `
          <div class="list-group-item d-flex align-items-center gap-3">
            <button type="button" class="btn btn-link p-0 text-reset text-decoration-none d-flex align-items-center gap-3 flex-grow-1 text-start" data-l="${l.k}">
              <span class="learn-ic ${l.tone}"><i class="bi ${l.ic}"></i></span>
              <span class="flex-grow-1"><span class="fw-semibold d-block">${esc(T(l.t))}</span><span class="small text-muted">${esc(T(l.d))} · ${l.steps.length} ${esc(T('steps'))}</span></span>
              ${d.includes(l.k) ? `<span class="badge badge-soft-success"><i class="bi bi-check2"></i> ${esc(T('Done'))}</span>` : `<i class="bi bi-play-circle fs-5 text-primary"></i>`}
            </button>
            ${VIDS.includes(l.k) ? `<button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" data-v="${l.k}" title="${esc(T('Video with Tamil voice and subtitles'))}"><i class="bi bi-camera-video"></i> ${esc(T('Video'))}</button>` : ''}
          </div>`;
    root.innerHTML = `<div class="row g-3">
      <div class="col-xl-8">
        <div class="card learn-hero mb-3"><div class="card-body d-flex flex-wrap flex-md-nowrap align-items-center gap-3">
          <span class="learn-ic blue"><i class="bi bi-mortarboard"></i></span>
          <div class="flex-grow-1"><h5 class="mb-1">${esc(T(n === L.length ? 'You have seen every lesson' : 'Learn on the real pages'))}</h5>
            <div class="text-muted small">${esc(T('Each lesson opens the real page and points at each button. You cannot break anything: the page cannot be clicked or typed in during a lesson, so nothing is saved.'))}</div>
            <div class="progress mt-2" style="height:6px" role="progressbar" aria-label="${n} / ${L.length}" aria-valuenow="${n}" aria-valuemin="0" aria-valuemax="${L.length}"><div class="progress-bar" style="width:${L.length ? Math.round(n / L.length * 100) : 0}%"></div></div></div>
          ${next ? `<button type="button" class="btn btn-primary text-nowrap flex-shrink-0" data-l="${next.k}"><i class="bi bi-play-fill"></i> ${esc(T(n ? 'Next lesson' : 'Start'))}</button>` : ''}
        </div></div>
        <div class="card mb-0"><div class="list-group list-group-flush learn-list">${L.map(row).join('') || `<div class="list-group-item text-muted">${esc(T('No lessons for this login.'))}</div>`}</div></div>
        ${DEL.length ? `<h5 class="mt-4 mb-2">${esc(T('How to delete'))}</h5><div class="card mb-0"><div class="list-group list-group-flush learn-list">${DEL.map(row).join('')}</div></div>` : ''}
      </div>
      <div class="col-xl-4">
        <div class="card mb-0"><div class="card-header">${esc(T('When you are stuck'))}</div><div class="card-body learn-qa">${QA.map(([q, a]) => `<details><summary>${esc(T(q))}</summary><p class="small text-muted mb-0">${esc(T(a))}</p></details>`).join('')}</div></div>
      </div></div>`;
    root.querySelectorAll('[data-l]').forEach(b => b.onclick = () => open(b.dataset.l, 0));
    root.querySelectorAll('[data-v]').forEach(b => b.onclick = () => video(L.find(l => l.k === b.dataset.v)));
  }
  // each lesson as a short video: Tamil voice and subtitles (tools/videos), kept on codewemedia.com for every site
  const VID_BASE = C.videos || '', VIDS = VID_BASE ? ['home', 'bill', 'collect', 'customer', 'product', 'buy', 'returns', 'reports', 'users'] : [];
  function video(l) {
    if (!l || !window.bootstrap) return;
    const m = document.createElement('div');
    m.className = 'modal fade'; m.tabIndex = -1; m.setAttribute('aria-label', T(l.t));
    m.innerHTML = `<div class="modal-dialog modal-xl modal-dialog-centered"><div class="modal-content">
      <div class="modal-header py-2"><h6 class="modal-title">${esc(T(l.t))} <span class="small text-muted fw-normal">· ${esc(T('Tamil voice and subtitles'))}</span></h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="${esc(T('Close'))}"></button></div>
      <div class="modal-body p-0 bg-dark"><video class="w-100 d-block" style="aspect-ratio:16/9" src="${esc(VID_BASE + l.k)}.mp4" controls autoplay playsinline preload="metadata"></video>
      <div class="alert alert-warning m-3 d-none">${esc(T('The video did not load. Check the internet and try again.'))}</div></div></div></div>`;
    document.body.appendChild(m);
    const v = m.querySelector('video'); v.onerror = () => { v.classList.add('d-none'); m.querySelector('.alert').classList.remove('d-none'); };
    m.addEventListener('hidden.bs.modal', () => { v.pause(); m.remove(); });
    bootstrap.Modal.getOrCreateInstance(m).show();
  }
  /** Dashboard: a card for someone new (first two weeks in this browser, until a lesson is done or it is closed). */
  function card() {
    const head = document.querySelector('.dash-head'); if (!head || !lessons().length) return;
    let first = ls.get('first', 0); if (!first) ls.set('first', first = Date.now());
    if (ls.get('hide', 0) || done().length || Date.now() - first > 14 * 86400000) return;
    head.insertAdjacentHTML('afterend', `<div class="card learn-card mb-3"><div class="card-body d-flex flex-wrap align-items-center gap-3 py-3">
      <span class="learn-ic violet"><i class="bi bi-mortarboard"></i></span>
      <div class="flex-grow-1"><div class="fw-semibold">${esc(T('New here? Take a short lesson'))}</div><div class="small text-muted">${esc(T('The website points at each button and tells you what it does. Nothing is saved while you learn.'))}</div></div>
      <button type="button" class="btn btn-primary btn-sm" data-lgo><i class="bi bi-play-fill"></i> ${esc(T('Start'))}</button>
      <a class="btn btn-light btn-sm" href="${esc(C.page)}">${esc(T('All lessons'))}</a>
      <button type="button" class="btn btn-link btn-sm text-muted" data-lno>${esc(T('Not now'))}</button></div></div>`);
    const c = head.nextElementSibling;
    c.querySelector('[data-lgo]').onclick = () => open(lessons()[0].k, 0);
    c.querySelector('[data-lno]').onclick = () => { ls.set('hide', 1); c.remove(); note(T('You find the lessons under your name at the top: How to use.')); };
  }

  /** Dashboard, a new login (made in the last 30 days), once in each browser: asks straight away whether to learn. */
  function ask() {
    const L = lessons(); if (!C.fresh || !L.length || !window.bootstrap || ls.get('asked', 0) || done().length) return false;
    ls.set('asked', 1);
    const first = L[0], hasVid = VIDS.includes(first.k);
    const m = document.createElement('div');
    m.className = 'modal fade'; m.tabIndex = -1; m.setAttribute('aria-labelledby', 'learnAskT');
    m.innerHTML = `<div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-body p-4 text-center">
      <span class="learn-ic violet mb-3" style="width:56px;height:56px;font-size:1.6rem"><i class="bi bi-mortarboard"></i></span>
      <h5 id="learnAskT" class="mb-2">${esc(T('Welcome'))}${C.name ? ', ' + esc(C.name) : ''}!</h5>
      <p class="text-muted mb-4">${esc(T('Shall we show you around? A short lesson points at each button on the real pages. Nothing is saved while you learn.'))}</p>
      <div class="d-grid gap-2">
        <button type="button" class="btn btn-primary" data-a="go"><i class="bi bi-play-fill"></i> ${esc(T('Start the first lesson'))}</button>
        ${hasVid ? `<button type="button" class="btn btn-outline-secondary" data-a="vid"><i class="bi bi-camera-video"></i> ${esc(T('Watch the video (Tamil)'))}</button>` : ''}
        <a class="btn btn-light" href="${esc(C.page)}">${esc(T('See all lessons'))}</a>
        <button type="button" class="btn btn-link text-muted" data-bs-dismiss="modal">${esc(T('Not now'))}</button>
      </div></div></div></div>`;
    document.body.appendChild(m);
    let then = null;
    m.querySelector('[data-a="go"]').onclick = () => { then = () => open(first.k, 0); bootstrap.Modal.getInstance(m).hide(); };
    if (hasVid) m.querySelector('[data-a="vid"]').onclick = () => { then = () => video(first); bootstrap.Modal.getInstance(m).hide(); };
    m.addEventListener('hidden.bs.modal', () => { m.remove(); if (then) then(); else card(); });
    bootstrap.Modal.getOrCreateInstance(m).show();
    return true;
  }

  function boot() {
    const root = document.getElementById('learnPage');
    if (root) page(root);
    const run = ss.get();
    if (run && run.k) {   // a lesson that moved here from another page
      const l = lessons().find(x => x.k === run.k), s = l && l.steps[run.i];
      if (s && (!s.at || here(s.at))) { open(run.k, run.i, run.dir); return; }
      ss.set(null);   // the person went somewhere else: the lesson stops
    }
    if (document.body.dataset.nav === 'dashboard' && !ask()) card();
  }
  window.Learn = { open, lessons };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
