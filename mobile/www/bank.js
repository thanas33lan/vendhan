/*
 * App 1.67 — the bank's SMS on this phone (PayNotify.java, BankText.java): money in, money out, a cheque that came to the bank.
 * App 1.69.2: the app may not read SMS by itself (Play Protect); the person shares or pastes them, one or many, and they wait on a list.
 * Billora asks what it was: customer or loan · supplier, loan due or expense. The answer is kept on the server
 * (includes/bank_messages.php), so the next message with the same name has it picked already. Nothing is saved without a tap.
 */
const bankCan = () => can('payments.receive') || can('suppliers.pay');
/** 2026-12-21: reading bank / UPI messages is switched OFF until the Play Store approves it — nothing shows in More, nothing is read.
 *  To bring it back: set this to true (and the SEND intent-filter in AndroidManifest.xml). */
const MSG_READING = false;
const bankHas = () => MSG_READING && nativeHas('bankList') && bankCan();
const bankList = () => { if (!bankHas()) return []; try { return JSON.parse(window.BilloraNative.bankList()).filter(m => can(m.kind === 'in' ? 'payments.receive' : 'suppliers.pay')); } catch (e) { return []; } };
let bankShared = null;   // how many messages were shared from the SMS app just now; null = none
const bankOff = new Set();   // messages without a tick on the list
let bankAns = {}, bankMore = { loans: [], categories: [] }, bankErr = '', bankBase = '', bankTold = '';
/** Asks the shop about the waiting messages; the ones answered on another phone go away. */
async function bankLook(list) {
  if (bankBase !== S().base) { bankAns = {}; bankErr = ''; bankBase = S().base; }
  if (!list.length) return [];
  try {
    const r = await post('bank_look', { rows: list.map(({ raw, ...m }) => m) });   // the SMS itself stays on the phone
    bankErr = ''; bankMore = r; r.rows.forEach(x => { bankAns[x.k] = x; if (x.done) window.BilloraNative.bankDone(x.k); });
  } catch (e) { if (!e.status) throw e; bankErr = e.message; return []; }
  return list.filter(m => bankAns[m.k] && !bankAns[m.k].done);
}
const bankIcon = m => m.kind === 'cheque' ? ['bill', 'violet'] : m.kind === 'out' ? ['expense', 'orange'] : ['bank', 'green'];
const bankLine = m => `${inr2(m.amount)}${m.who ? ' · ' + esc(m.who) : ''}`;
const BANK_WHAT = { cheque: 'Cheque came to the bank', out: 'Paid from the bank', in: 'Came to the bank' };
/** The answer picked before the person touches anything: the cheque with this number, or the one of last time. */
function bankFirst(a) {
  const f = a.found[0], l = a.last;
  if (f && (f.sure || (l && l.type === f.type && l.id === f.party))) return { src: f.src, name: f.name };
  if (l) return { type: l.type, id: l.id, name: l.name, again: true };
  return null;
}
function bankGuess(m) {
  const a = bankAns[m.k]; if (!a) return '';
  const p = bankFirst(a);
  return p ? `<span translate="no">${esc(p.name)}</span>?` : a.ignore || a.upi_company ? 'Not a payment to save?' : m.kind === 'in' ? 'Customer or loan?' : m.kind === 'out' ? 'Supplier, loan or expense?' : 'Which supplier?';
}
const bankRows = (L, tick) => L.map(m => { const [i, tone] = bankIcon(m); return `<div class="pkr">${tick ? `<label class="bktick"><input type="checkbox" data-tick="${esc(m.k)}" ${bankOff.has(m.k) ? '' : 'checked'} aria-label="Select"></label>` : ''}<button type="button" class="hr" data-bk="${esc(m.k)}"><span class="mi sm ${tone}">${ic(i)}</span><span class="grow"><b translate="no">${bankLine(m)}</b>
    <small>${BANK_WHAT[m.kind]} · ${payinWhen(m.at)}</small>${m.ref ? `<small translate="no">${bankRef(m)}</small>` : ''}<small class="bkq">${bankGuess(m)}</small></span><em>${m.kind === 'cheque' ? 'Done?' : 'Save'}</em></button></div>`; }).join('');
const bankRef = m => `${uiT(m.kind === 'cheque' ? 'Cheque no.' : 'Ref.')} ${esc(m.ref)}`;   // the bank's reference number: saved with the payment
const bankRowsWire = (box, L) => box.querySelectorAll('[data-bk]').forEach(b => b.onclick = () => bankSheet(L.find(m => m.k === b.dataset.bk)));

/** Home: bank messages that still need an answer. */
async function bankCard() {
  if (!$('#bankin')) return;
  const all = bankList(); let L = [];
  if (all.length) try { L = await bankLook(all); } catch (e) { L = []; }
  const box = $('#bankin'); if (!box) return;
  box.innerHTML = L.length ? `<div class="card payin"><h2>${ic('bank')}Bank messages <span class="cnt">${L.length}</span></h2>${bankRows(L.slice(0, 3))}${L.length > 3 ? '<a class="more" href="#/settings/bank">See all</a>' : ''}</div>` : '';
  bankRowsWire(box, L);
}
/** A new message while the app is open: Home shows it, other screens say so. */
function bankCheck(now) {
  if (!S() || !S().token || document.body.classList.contains('applock') || !bankHas()) return;
  window.BilloraNative.payShop(S().base);
  bankCard(); if ($('#bankBox')) bankPage();
  const m = bankList()[0];
  if (!now || !m || m.k === bankTold || Date.now() - m.seen > 15 * 60000) return;
  bankTold = m.k; toast(`${uiT(BANK_WHAT[m.kind])} · ${inr2(m.amount)}${m.who ? ' · ' + m.who : ''}`);
}

const BANK_TYPES = { customer: ['users', 'Customer paid'], supplier: ['truck', 'Supplier'], loan: ['bank', 'Loan due'], expense: ['expense', 'Expense'], newloan: ['bank', 'Loan taken'], bill: ['bill', 'Make a bill'] };
const BANK_FOUND = { cheque: 'Cheque given', reminder: 'Cheque reminder', payment: 'Payment entered', expense: 'Expense entered', 'loan taken': 'Loan entered', 'loan paid': 'Loan payment entered', 'loan due': 'Loan due' };
/** "₹1,800 paid to NEW T": what was it? */
async function bankSheet(m, q) {   // q = {keys, i}: several were chosen, this is number i
  if (!m) return;
  if (!bankAns[m.k] || bankBase !== S().base) { try { await bankLook([m]); } catch (e) { return toast(e.message); } if (bankErr) return toast(bankErr); }
  const a = bankAns[m.k]; if (!a) return toast('This bank message could not be read.');
  if (a.done) { bankCard(); return q && q.i + 1 < q.keys.length ? bankNext(q) : toast('This bank message is already saved.'); }
  await closeSheet();
  const chq = m.kind === 'cheque', types = (m.kind === 'in' ? ['customer', can('bills.create') && 'bill', bankMore.can_loan && 'newloan'] : ['supplier', bankMore.can_loan && 'loan', bankMore.can_expense && 'expense']).filter(Boolean);
  let sel = bankFirst(a); const today = ymd(new Date()), day = ymd(new Date(m.at));
  const title = chq ? 'came to the bank' : m.kind === 'out' ? 'paid from the bank' : 'came to the bank', [icn, tone] = bankIcon(m);
  const more = q && q.i + 1 < q.keys.length;
  const card = sheet(`${q && q.keys.length > 1 ? `<p class="bkn" translate="no">${q.i + 1} / ${q.keys.length}</p>` : ''}<div class="bkh"><span class="mi ${tone}">${ic(icn)}</span><div class="grow"><div class="v num">${inr2(m.amount)}</div><b>${chq ? 'Cheque ' : ''}${title}</b>
      <small class="muted" translate="no">${[m.who && esc(m.who), m.ref && bankRef(m), m.acc && 'A/c ' + esc(m.acc), payinWhen(m.at)].filter(Boolean).join(' · ')}</small></div></div>
    ${a.upi_company ? '<p class="bknote">This is your own UPI money reaching the bank. Save the customers\' payments, not this one.</p>' : a.ignore ? '<p class="bknote">Last time you said this is not for the shop.</p>' : ''}
    <div data-bf></div><div class="btns" style="margin-top:14px">${chq ? '<button type="button" class="btn light" data-later>Not yet</button>' : more ? '<button type="button" class="btn light" data-later>Skip</button>' : ''}<button type="button" class="btn" data-ok>${ic('check')}<span></span></button></div>
    <button type="button" class="btn light" data-no style="margin-top:8px">${ic('x')}Not for the shop</button>
    <details class="moref" style="margin-top:12px"><summary>Date and the bank's message</summary><label class="field"><span>Date</span><input type="date" name="on" data-nofocus="1" value="${day > today ? today : day}" max="${today}"></label>
      <p class="small muted" translate="no" style="margin:0;overflow-wrap:anywhere">${esc(m.raw)}</p></details>`);
  const ok = $('[data-ok]', card), save = async (src, extra = {}) => {
    const { raw, ...msg } = m, r = await post('bank_save', { msg, src, date: $('[name=on]', card)?.value || day, ...extra });
    window.BilloraNative.bankDone(m.k); delete bankAns[m.k]; return r;
  };
  const after = async t => { bankAns = {}; await closeSheet(); toast(t); if (more) return bankNext(q); bankCard(); if ($('#bankBox')) bankPage(); };
  const draw = () => {
    $('[data-bf]', card).innerHTML = `${a.found.length ? `<p class="bkl">${a.found.length > 1 ? 'Is it one of these?' : 'Is it this one?'}</p><div class="radios">${a.found.map(f => `<button type="button" class="rad ${sel && sel.src === f.src ? 'on' : ''}" data-f="${f.src}"><span class="grow"><b translate="no">${esc(f.name)}</b><small>${BANK_FOUND[f.label]} · ${dmy(f.date)}${f.no ? ' · No. ' + esc(f.no) : ''}</small></span><i></i></button>`).join('')}</div>` : ''}
      <p class="bkl">${a.found.length ? 'Or something else' : m.kind === 'in' ? 'Who was it from?' : 'What was it for?'}</p>
      <div class="bkt n${types.length}">${types.map(t => `<button type="button" class="${sel && sel.type === t ? 'on' : ''}" data-t="${t}">${ic(BANK_TYPES[t][0])}<span>${BANK_TYPES[t][1]}</span></button>`).join('')}</div>
      ${sel && sel.type && sel.type !== 'newloan' ? `<button type="button" class="bkp" data-p><span class="grow"><b translate="no">${esc(sel.name)}</b><small>${sel.again ? 'Same as last time' : 'Tap to change'}</small></span>${ic('back', 'chev')}</button>` : sel && sel.type === 'newloan' ? '<p class="small muted" style="margin:10px 2px 0">Next: the loan details. The amount and the date are filled in.</p>' : ''}`;
    $('span', ok).textContent = uiT(!sel ? 'Choose one' : sel.type === 'newloan' ? 'Enter the loan' : chq ? 'Yes, mark it done' : 'Yes, save it'); ok.disabled = !sel;
    card.querySelectorAll('[data-f]').forEach(b => b.onclick = () => { const f = a.found.find(x => x.src === b.dataset.f); sel = { src: f.src, name: f.name }; draw(); });
    card.querySelectorAll('[data-t]').forEach(b => b.onclick = () => choose(b.dataset.t));
    if ($('[data-p]', card)) $('[data-p]', card).onclick = () => choose(sel.type);
  };
  const set = (type, id, name) => { sel = { type, id, name }; draw(); };
  const choose = async t => {
    if (t === 'bill') {   // app 1.69: the bill is made now and this money pays it; the message is answered when the bill is saved
      const { raw, ...msg } = m, cid = sel && sel.type === 'customer' ? sel.id : 0;
      await closeSheet(); return moneyBill({ amount: m.amount, from: m.who || '', mode: m.upi ? 'UPI' : 'Bank Transfer', bank: msg, k: m.k }, cid);
    }
    const val = sel && sel.type === t ? sel.id : null;
    if (t === 'newloan') return set(t, 0, '');
    if (t === 'loan') return bankMore.loans.length ? pickBox({ title: uiT('Which loan?'), value: val, items: bankMore.loans.map(l => ({ v: l.id, t: l.name, d: [l.due && uiT('due') + ' ' + dmy(l.due), l.left !== null && uiT('left') + ' ' + inr2(l.left)].filter(Boolean).join(' · '), r: l.amount ? inr2(l.amount) : '' })), onPick: (v, x) => set(t, v, x.t) }) : toast('No loan is open. Add it in Cash & Bank.');
    if (t === 'expense') return pickBox({ title: uiT('Which expense?'), value: sel && sel.type === t ? sel.name : null, search: true, items: [...new Set([...bankMore.categories, 'Tea / snacks', 'Transport', 'Salary', 'Rent', 'Electricity', 'Fuel', 'Repairs', 'Stationery'])].map(c => ({ v: c, t: c })), onPick: v => set(t, 0, v) });
    const api_ = t === 'customer' ? 'customers' : 'suppliers';
    pickBox({ title: uiT(t === 'customer' ? 'Which customer?' : 'Which supplier?'), value: val, place: 'Name or phone', load: async q => (await api(api_, { q, sort: q ? 'az' : 'due' })).rows.map(x => ({ v: x.id, t: x.name, d: x.phone || '', r: x.balance > 0.5 ? inr(x.balance) : '' })), onPick: (v, x) => set(t, v, x.t) });
  };
  draw();
  if ($('[data-later]', card)) $('[data-later]', card).onclick = async () => { await closeSheet(); if (more) bankNext(q); };
  ok.onclick = async () => {
    if (!sel) return;
    if (sel.type === 'newloan') { bankLoan = { m, acc: a.bank || -1, on: $('[name=on]', card).value }; await closeSheet(); return location.hash === '#/cash' ? routes.cash() : go('#/cash'); }
    busy(ok, true, 'Saving…');
    try { const r = await save(sel.src || (sel.type === 'expense' ? 'expense' : sel.type + ':' + sel.id), sel.type === 'expense' ? { category: sel.name } : {}); await after(uiT(chq ? 'Cheque done' : 'Saved') + ' · ' + r.party); }
    catch (e) { busy(ok, false); toast(e.message); }
  };
  $('[data-no]', card).onclick = async e => {
    const b = e.currentTarget;
    if (!await ask('Leave out ' + inr2(m.amount) + '? Nothing is saved in the books.', { ok: 'Leave it out' })) return;
    busy(b, true); try { await save('ignore'); await after(uiT('Left out')); } catch (err) { busy(b, false); toast(err.message); }
  };
}
/** The chosen messages one after the other: each is answered (or skipped) in its own sheet. Closing a sheet stops; the rest keep waiting. */
function bankNext(q) {
  const L = bankList(); let i = q.i + 1, m = null;
  while (i < q.keys.length && !(m = L.find(x => x.k === q.keys[i]))) i++;
  if ($('#bankBox')) bankPage();
  if (m) setTimeout(() => bankSheet(m, { keys: q.keys, i }), 250);
}
let bankLoan = null;   // Cash & Bank opens the new loan form for this message
/** The loan is saved: ties the message to its money entry, so it is not asked again. */
async function bankLoanDone(b, loanId) {
  try {
    const { raw, ...msg } = b.m, f = (await post('bank_look', { rows: [msg] })).rows[0].found.find(x => x.type === 'loan' && x.party === loanId);
    if (f) { await post('bank_save', { msg, src: f.src }); window.BilloraNative.bankDone(b.m.k); bankAns = {}; }
  } catch (e) { toast(e.message); }
}

/** More → Bank messages: on / off, what waits, paste one, the last answers. */
async function bankPage(main) {
  main = main || ($('#bankBox') && $('#bankBox').parentElement); if (!main) return;
  if (!nativeHas('bankList')) { main.innerHTML = '<div class="card" id="bankBox">Update the Billora app to use this.</div>'; return; }
  const N = window.BilloraNative, auto = nativeHas('payAllowed'), access = auto && N.payAllowed(), on = access && N.bankOn(), all = bankList();
  let L = [], log = [];
  if (!$('#bankBox')) main.innerHTML = '<div id="bankBox"><div class="spin"></div></div>';
  try { L = await bankLook(all); log = (await api('bank_log')).rows; } catch (e) { if (e.status) bankErr = e.message; else return showError(main, e, () => bankPage(main)); }
  if (!$('#bankBox')) return;
  const many = nativeHas('bankAdd'), none = bankShared === 0; bankShared = null;
  const names = { customer: 'Customer', supplier: 'Supplier', loan: 'Loan', expense: 'Expense' };
  main.innerHTML = `<div id="bankBox">${bankErr ? `<div class="err">${esc(bankErr)}</div>` : ''}
    ${auto ? `<div class="card"><label class="swrow" style="padding:0"><span class="grow"><b>Read the bank's messages</b><small>When the bank sends an SMS about money in, money out or a cheque, Billora asks what it was.</small></span><input type="checkbox" class="swt" id="bkon" ${on ? 'checked' : ''}></label>
      ${!access && N.bankOn() ? `<p class="small muted" style="margin:12px 0 8px">One step is left: find Billora in the list, switch it on and tap Allow.</p><button type="button" class="btn" data-open="access">${ic('sliders')}Open Notification access</button><button type="button" class="btn light" data-open="app" style="margin-top:8px">${ic('sliders')}Restricted setting? Open App info</button>` : ''}</div>` : ''}
    ${L.length ? `<div class="card payin"><h2>${ic('bank')}Waiting for your answer <span class="cnt">${L.length}</span></h2>${L.length > 1 ? '<label class="bkall"><input type="checkbox" id="bkall"><span>Select all</span></label>' : ''}${bankRows(L, L.length > 1)}${L.length > 1 ? `<button type="button" class="btn" id="bkgo" style="margin-top:12px">${ic('check')}<span></span></button>` : ''}</div>` : on ? '<div class="card"><p class="small muted" style="margin:0">Nothing is waiting.</p></div>' : ''}
    ${none ? '<div class="err">This does not look like a bank message about money.</div>' : ''}
    ${many ? `<div class="card"><h2>${ic('share')}Bring messages from your SMS app</h2><ol class="steps"><li><span>1</span><div><b>Share</b><small>In your SMS app, hold your finger on the bank\'s message, tap Share and choose Billora.</small></div></li><li><span>2</span><div><b>Or copy</b><small>Copy one or more messages, come back here and tap Paste.</small></div></li></ol><button type="button" class="btn" id="bkclip">${ic('copy')}Paste copied messages</button></div>` : ''}
    <${many ? 'details' : 'div'} class="card ${many ? 'moref' : ''}">${many ? '<summary>Type or paste it yourself</summary>' : `<h2>${ic('copy')}Paste a bank message</h2><p class="small muted" style="margin:0 0 8px">Copy it in your SMS app and paste it here.</p>`}
      <label class="field"><textarea id="bkt" rows="3" placeholder="A/c *0007 Credited for Rs:3000.00 …" aria-label="Bank message"></textarea></label><button type="button" class="btn light" id="bkr">Read it</button></${many ? 'details' : 'div'}>
    ${log.length ? `<div class="card"><h2>${ic('bill')}Last answers</h2>${log.map(r => `<div class="kv bklog"><span class="grow"><b translate="no">${esc(r.party || r.who || '')}</b><small>${r.status === 'ignored' ? 'Not for the shop' : names[r.type]} · ${r.kind === 'cheque' ? 'Cheque' + ' · ' : ''}${payinWhen(r.at)}${r.ref && r.kind !== 'cheque' ? ' · <span translate="no">' + bankRef(r) + '</span>' : ''}${r.who && r.party ? ' · <span translate="no">' + esc(r.who) + '</span>' : ''}</small></span><span class="num ${r.kind === 'in' ? 'adv' : ''}">${r.kind === 'in' ? '+' : '−'}${inr2(r.amount)}</span></div>`).join('')}</div>` : ''}
    <p class="small muted" style="margin:0 6px">Use the phone that gets the bank's SMS. The SMS stays on this phone. When you save, the amount, the name and the reference number go to your shop.</p></div>`;
  bankRowsWire(main, L);
  main.querySelectorAll('[data-open]').forEach(b => b.onclick = () => N.payOpen(b.dataset.open));
  if (auto) $('#bkon').onchange = e => { N.bankSet(e.target.checked); if (e.target.checked && !access) N.payOpen('access'); bankPage(main); };
  if ($('#bkgo')) {
    const T = [...main.querySelectorAll('[data-tick]')], go_ = $('#bkgo'), all_ = $('#bkall');
    const count = () => { const n = T.filter(x => x.checked).length; all_.checked = n === T.length; go_.disabled = !n; $('span', go_).textContent = n ? uiT('Save the selected ({n})', { n }) : uiT('Select messages'); };
    T.forEach(x => x.onchange = () => { x.checked ? bankOff.delete(x.dataset.tick) : bankOff.add(x.dataset.tick); count(); });
    all_.onchange = () => { T.forEach(x => { x.checked = all_.checked; x.onchange(); }); };
    go_.onclick = () => bankNext({ keys: T.filter(x => x.checked).map(x => x.dataset.tick), i: -1 });
    count();
  }
  const add = t => {   // one message: its question opens; several: they come on the list
    let R = []; try { R = JSON.parse(N.bankAdd(t)); } catch (e) { /* none */ }
    const ok = R.filter(m => can(m.kind === 'in' ? 'payments.receive' : 'suppliers.pay'));
    if (!R.length) return toast('This does not look like a bank message about money.');
    if (!ok.length) return toast('Not allowed for your login. Ask the admin.');
    ok.forEach(m => { delete bankAns[m.k]; bankOff.delete(m.k); });
    $('#bkt').value = '';
    if (ok.length === 1) return bankSheet(ok[0]);
    toast(uiT('{n} messages read', { n: ok.length })); bankPage(main); window.scrollTo(0, 0);
  };
  if ($('#bkclip')) $('#bkclip').onclick = () => { const t = N.clipText(); t ? add(t) : toast('Nothing is copied yet. Copy the message in your SMS app first.'); };
  $('#bkr').onclick = async () => {
    const t = $('#bkt').value.trim(); if (!t) return $('#bkt').focus();
    if (many) return add(t);
    const r = N.bankRead(t); if (!r) return toast('This does not look like a bank message about money.');
    const m = JSON.parse(r); if (!can(m.kind === 'in' ? 'payments.receive' : 'suppliers.pay')) return toast('Not allowed for your login. Ask the admin.');
    delete bankAns[m.k]; $('#bkt').value = ''; bankSheet(m);
  };
}
function bankRoutes() {
  routes.bank = k => {   // a tapped "Cheque ₹5,000 came to the bank" notification
    history.replaceState(null, '', '#/home'); routes.home();
    const m = bankList().find(x => x.k === k); if (m) setTimeout(() => bankSheet(m), 600);
  };
}
