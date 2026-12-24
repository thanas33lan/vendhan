/*
 * App 1.62 — UPI: the shop's QR with the amount while receiving a payment, sending it (asks which UPI ID first), and
 * "₹850 received" read from the UPI app's message on this phone (PayNotify.java) → one tap saves the payment.
 * Nothing is saved without the person's tap; the messages stay on the phone.
 */

// ---------- QRs that wait for money (this phone, three days): [{k, base, cid | bill, name, no, amount, at}]
const PAY_WAIT_MS = 3 * 86400000;
const payWaitAll = () => store.get('payWait', []).filter(x => Date.now() - x.at < PAY_WAIT_MS);
function payWaitPut(x) { store.set('payWait', [{ ...x, base: S().base, at: Date.now() }, ...payWaitAll().filter(y => !(y.k === x.k && y.base === S().base))].slice(0, 40)); }
function payWaitDel(k) { store.set('payWait', payWaitAll().filter(y => !(y.k === k && y.base === S().base))); }

/** Receive payment → UPI: a button, then the QR with the typed amount (the money may be here already). show = asked for before: the QR at once. Returns the refresh function. */
function payQrWire(card, c, show) {
  const box = $('[data-upi]', card), f = $('form', card); let n = 0, seen = '';
  const load = async () => {
    const amount = +String(f.elements.amount.value).replace(/[₹,\s]/g, '') || 0, me = ++n;
    if (f.elements.mode.value !== 'UPI') { box.innerHTML = seen = ''; return; }
    if (!show) {
      box.innerHTML = `<button type="button" class="btn light" data-qrshow style="margin-bottom:14px">${ic('qr')}Show the UPI QR code</button>`;
      $('[data-qrshow]', box).onclick = () => { show = true; load(); };
      return;
    }
    if (amount < 1) { seen = ''; box.innerHTML = `<p class="small muted qrhint">${ic('qr', 'sm')}Enter the amount to show the QR</p>`; return; }
    if (seen === String(amount)) return;
    let u; try { u = (await api('pay_qr', { customer_id: c.id, amount })).upi; } catch (e) { if (me === n) { seen = ''; box.innerHTML = `<p class="small muted qrhint">${esc(e.message)}</p>`; } return; }
    if (me !== n || !box.isConnected) return;
    seen = String(amount);
    box.innerHTML = `<div class="upiqr"><img src="${u.qr}" alt="UPI QR code"><div class="v">${inr2(u.amount)}</div><div class="small muted">${esc(u.payee)} · ${esc(u.vpa)}</div></div>
      <p class="small muted" style="text-align:center;margin:8px 0">The customer scans it with Google Pay, PhonePe, Paytm or any UPI app. The amount is filled in.</p>
      <div data-upisend></div>${payinHint()}`;
    qrSendWire($('[data-upisend]', box), u, { customer_id: c.id, amount }, c.name, c.wa || c.phone, x => { $('.upiqr img', box).src = x.qr; $('.upiqr .small', box).textContent = x.payee + ' · ' + x.vpa; });
    if ($('[data-payin]', box)) $('[data-payin]', box).onclick = async () => { await closeSheet(); go('#/settings/payin'); };
    payWaitPut({ k: 'c' + c.id, cid: c.id, name: c.name, amount });
  };
  f.elements.amount.addEventListener('input', debounce(load));
  return load;
}
/** Under a QR: what happens when the money comes. */
const payinHint = () => nativeHas('payAllowed') && window.BilloraNative.payAllowed() ? `<p class="small muted qrhint" style="margin-top:12px">${ic('bell', 'sm')}Billora tells you here when the money arrives</p>`
  : `<p class="small muted" style="text-align:center;margin:12px 0 6px">Save the payment after the money reaches your account.</p>${nativeHas('payAllowed') ? `<button type="button" class="linkrow" data-payin style="margin-bottom:14px">${ic('bell')}<span class="grow">Let Billora tell you when the money arrives</span>${ic('back', 'chev')}</button>` : ''}`;

/** "Send this QR": first asks which UPI ID gets the money, then makes the QR for it and opens the share menu. */
function qrSendWire(box, u, ask, name, phone, changed) {
  const first = () => { box.innerHTML = `<button type="button" class="btn light" data-go>${ic('share')}Send this QR</button>`; $('[data-go]', box).onclick = choose; };
  const choose = async () => {
    const b = $('[data-go]', box); busy(b, true);
    let r; try { r = await api('pay_qr', ask); } catch (e) { busy(b, false); return toast(e.message); }
    draw(r.ids, r.ids.find(x => x.toLowerCase() === u.vpa.toLowerCase()) || r.ids[0], r.can_add);
  };
  const draw = (ids, val, canAdd) => {
    box.innerHTML = `<div class="qrsend"><b>Which UPI ID gets the money?</b><div class="radios">${ids.map((v, i) => `<button type="button" class="rad ${v === val ? 'on' : ''}" data-v="${esc(v)}"><span class="grow"><b>${esc(v)}</b>${i ? '' : '<small>Main UPI ID of the shop</small>'}</span><i></i></button>`).join('')}</div>
      ${canAdd ? `<div class="qradd"><input data-new inputmode="email" autocapitalize="off" autocomplete="off" placeholder="Another UPI ID, like shop@okbizaxis" data-nofocus="1"><button type="button" class="btn light" data-add>Add</button></div>` : ''}
      <label class="swrow" ${waMsg('qr').on ? '' : 'hidden'}><span class="grow"><b>Send a message with the QR</b><small>Off: only the QR picture is sent.</small></span><input type="checkbox" class="swt" data-qrtext ${store.get('qrText', true) ? 'checked' : ''}></label>
      <div class="btns"><button type="button" class="btn light" data-no>Cancel</button><button type="button" class="btn" data-ok>${ic('share')}Send</button>${saveBtn()}</div></div>`;
    box.querySelectorAll('[data-v]').forEach(b => b.onclick = () => { val = b.dataset.v; box.querySelectorAll('.rad').forEach(x => x.classList.toggle('on', x === b)); });
    $('[data-no]', box).onclick = first;
    $('[data-qrtext]', box).onchange = e => store.set('qrText', e.target.checked);   // remembered on this phone
    if (canAdd) {
      $('[data-new]', box).onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); $('[data-add]', box).click(); } };
      $('[data-add]', box).onclick = async e => {
        const v = $('[data-new]', box).value.replace(/\s+/g, ''); if (!v) return $('[data-new]', box).focus();
        const btn = e.currentTarget; busy(btn, true);
        try { const r = await post('upi_add', { vpa: v }); draw(r.ids, r.ids.find(x => x.toLowerCase() === v.toLowerCase()) || val, true); } catch (err) { busy(btn, false); toast(err.message); }
      };
    }
    $('[data-ok]', box).onclick = $('[data-save]', box).onclick = async e => {
      const btn = e.currentTarget, keep = 'save' in btn.dataset; busy(btn, true);
      try { const x = (await api('pay_qr', { ...ask, vpa: val })).upi; u = x; changed && changed(x); first(); sendPayQr(x, name, phone, keep); } catch (err) { busy(btn, false); toast(err.message); }
    };
  };
  first();
}

// ---------- money received, read from the UPI app's message
const payinOn = () => MSG_READING && nativeHas('payList') && window.BilloraNative.payAllowed() && can('payments.receive');
const payinList = () => { if (!MSG_READING || !nativeHas('payList')) return []; try { return JSON.parse(window.BilloraNative.payList()); } catch (e) { return []; } };
const payinMatch = m => payWaitAll().filter(w => w.base === S().base && Math.abs(w.amount - m.amount) < 0.005);
let payinTold = '';   // the newest one already shown by itself

window.payArrived = () => { payinCheck(true); bankCheck(true); };
/** New money while the app is open: the sheet opens by itself only when a QR is on the screen or nothing else is being done. */
function payinCheck(now) {
  if (!S() || !S().token || document.body.classList.contains('applock') || !payinOn()) return;
  window.BilloraNative.payShop(S().base);
  const L = payinList(), m = L[0];
  payinCard();
  if ($('#payinBox')) payinPage();
  if (!m || m.k === payinTold || Date.now() - m.at > 15 * 60000) return;
  const sh = $('#sheet'), qrOpen = !sh.hidden && $('.upiqr', sh);
  if (!now && !qrOpen) return;
  payinTold = m.k;
  if (qrOpen || (sh.hidden && payinMatch(m).length && !/^#\/(bill|buy)\//.test(location.hash))) return payinSheet(m);
  toast(inr2(m.amount) + ' received' + (m.from ? ' · ' + m.from : '') + ' · see Home');
}
/** Home: money that still has no customer. */
function payinCard() {
  const box = $('#payin'); if (!box) return;
  const L = payinOn() ? payinList() : [];
  box.innerHTML = L.length ? `<div class="card payin"><h2>${ic('qr')}UPI money received <span class="cnt">${L.length}</span></h2>${payinRows(L.slice(0, 3))}${L.length > 3 ? `<a class="more" href="#/settings/payin">See all</a>` : ''}</div>` : '';
  payinRowsWire(box, L);
}
const payinRows = L => L.map(m => { const w = payinMatch(m); return `<div class="pkr"><button type="button" class="hr" data-pk="${esc(m.k)}"><span class="mi sm green">${ic('rupee')}</span><span class="grow"><b>${inr2(m.amount)}${m.from ? ' · ' + esc(m.from) : ''}</b>
    <small>${w.length === 1 ? 'For ' + esc(w[0].name) + '?' : w.length ? w.length + ' customers match' : 'Choose the customer'} · ${payinWhen(m.at)}</small></span><em>Save</em></button><button type="button" class="pkx" data-px="${esc(m.k)}" aria-label="Remove from this list">${ic('x', 'sm')}</button></div>`; }).join('');
const payinWhen = at => { const d = new Date(at), t = d.toTimeString().slice(0, 5); return ymd(d) === ymd(new Date()) ? t : dmy(ymd(d)) + ' ' + t; };
const payinRowsWire = (box, L) => {
  box.querySelectorAll('[data-pk]').forEach(b => b.onclick = () => payinSheet(L.find(m => m.k === b.dataset.pk)));
  box.querySelectorAll('[data-px]').forEach(b => b.onclick = () => payinSkip(L.find(m => m.k === b.dataset.px)));
};
const payinSkip = async m => { if (!await ask('Remove ' + inr2(m.amount) + ' from this list? No payment is saved.')) return false; payinDone(m); return true; };
/** App 1.64.1: a UPI payment was typed in by hand: is it the one still waiting on Home? Then it must not be asked again. */
async function payinSaved(amount) {
  const a = +String(amount).replace(/[₹,\s]/g, ''), m = payinOn() ? payinList().find(x => Math.abs(x.amount - a) < 0.005) : null;
  if (m && await ask(m.from ? `Is this the ${inr2(m.amount)} from ${m.from} that came by UPI at ${payinWhen(m.at)}?` : `Is this the ${inr2(m.amount)} that came by UPI at ${payinWhen(m.at)}?`, { no: 'No, another one' })) payinDone(m);
}
const payinDone = m => { window.BilloraNative.payDone(m.k); payinCard(); if ($('#payinBox')) payinPage(); };

/** "₹850 received — save it for Anand?" One tap saves; the person always decides. */
async function payinSheet(m) {
  if (!m) return;
  await closeSheet();
  const W = payinMatch(m); let i = 0;
  const card = sheet(`<div class="payok"><span class="payok-i">${ic('check')}</span><div class="v">${inr2(m.amount)}</div><b>received${m.from ? ' from ' + esc(m.from) : ''}</b><small class="muted">${esc(m.app)} · ${payinWhen(m.at)}</small></div>
    ${W.length ? `<p class="small muted" style="margin:0 0 6px">${W.length > 1 ? 'Whose payment is it?' : 'You showed this QR to:'}</p><div class="radios">${W.map((w, n) => `<button type="button" class="rad ${n ? '' : 'on'}" data-n="${n}"><span class="grow"><b>${esc(w.name)}</b>${w.no ? `<small>${esc(w.no)}</small>` : ''}</span><i></i></button>`).join('')}</div>
      <button class="btn" data-save>${ic('check')}Yes, save the payment</button>` : '<p class="muted" style="text-align:center;margin:0 0 12px">Whose payment is it?</p>'}
    <button class="btn ${W.length ? 'light' : ''}" data-other style="margin-top:8px">${ic('users')}${W.length ? 'Another customer' : 'Choose the customer'}</button>
    ${can('bills.create') ? `<button class="btn light" data-mkbill style="margin-top:8px">${ic('bill')}Make a bill</button>` : ''}
    <button class="btn light" data-skip style="margin-top:8px">${ic('x')}Not a customer payment</button>`);
  card.querySelectorAll('[data-n]').forEach(b => b.onclick = () => { i = +b.dataset.n; card.querySelectorAll('.rad').forEach(x => x.classList.toggle('on', x === b)); });
  if (W.length) $('[data-save]', card).onclick = async e => {
    const w = W[i], btn = e.currentTarget; busy(btn, true, 'Saving…');
    try {
      const r = w.bill ? await post('bill_collect', { id: w.bill, amount: m.amount, mode: 'UPI' })
        : await post('payment', { customer_id: w.cid, amount: m.amount, mode: 'UPI', paid_on: ymd(new Date(m.at)), note: m.from ? 'UPI from ' + m.from : 'UPI' });
      payWaitDel(w.k); draftDel('cpay' + w.cid); payinDone(m); await closeSheet();
      toast(r.warn || 'Payment saved · ' + w.name);
      if (w.bill) { if (location.hash === '#/billview/' + w.bill) route(); else go('#/billview/' + w.bill); } else if (r.slip) { go('#/customer/' + w.cid + '/ledger'); setTimeout(() => custSlipSheet(r.slip), 700); }
    } catch (err) { busy(btn, false); toast(err.message); }
  };
  $('[data-other]', card).onclick = async () => { await closeSheet(); payinFor = m; go('#/collect/new'); };
  if ($('[data-mkbill]', card)) $('[data-mkbill]', card).onclick = async () => { const w = W[i]; await closeSheet(); moneyBill(payinMoney(m), w && !w.bill ? w.cid : 0); };
  $('[data-skip]', card).onclick = async () => { if (await payinSkip(m)) await closeSheet(); };
}
const payinMoney = m => ({ amount: m.amount, from: m.from || '', mode: 'UPI', bank: null, k: m.k });
let payinFor = null;   // Collect was opened to find the customer of this money
const payinTake = () => { const m = payinFor; payinFor = null; return m ? { m, amount: m.amount, from: m.from, done: () => payinDone(m) } : null; };

/** More → UPI money received: on / off, the steps, what came in. */
function payinPage(main) {
  main = main || ($('#payinBox') && $('#payinBox').parentElement); if (!main) return;
  const has = nativeHas('payAllowed'), on = has && window.BilloraNative.payAllowed();
  let odd = []; if (on) try { odd = JSON.parse(window.BilloraNative.payUnread()); } catch (e) { /* none */ }
  const L = on ? payinList() : [], step = (n, t, d) => `<li><span>${n}</span><div><b>${t}</b><small>${d}</small></div></li>`;
  if (!has) { main.innerHTML = '<div class="card" id="payinBox">Update the Billora app to use this.</div>'; return; }
  main.innerHTML = `<div id="payinBox"><div class="card"><h2>${ic(on ? 'check' : 'bell')}${on ? 'Switched on' : 'Switched off'}</h2>
      <p class="small muted" style="margin:0 0 ${on ? 0 : 10}px">${on ? 'When Google Pay for Business, Google Pay, PhonePe, Paytm or BHIM on this phone shows a money received message, Billora asks you to save it.' : 'Billora can read the money received message of your UPI app and ask you to save the payment.'}</p>
      ${on ? '' : `<button class="btn" data-open="access">${ic('sliders')}Open Notification access</button>`}</div>
    ${on ? `<div class="card payin"><h2>${ic('qr')}Waiting to be saved</h2>${L.length ? payinRows(L) : '<p class="small muted" style="margin:0">Nothing is waiting.</p>'}</div>` : ''}
    <div class="card"><h2>${ic('help')}${on ? 'How to use it' : 'How to switch it on'}</h2><ol class="steps">${on
      ? step(1, 'Show the QR', 'Open the customer, tap Receive payment, choose UPI. The QR has the amount in it.') + step(2, 'The customer pays', 'They scan it with any UPI app and pay.') + step(3, 'Tap Yes', 'Billora shows the amount and the name. Tap Yes, save the payment.')
        + step(4, 'If nothing comes', 'Check your UPI app. If the money is there, tap Save payment yourself.')
      : step(1, 'Use the right phone', 'This must be the phone where Google Pay for Business shows the money received message.') + step(2, 'Tap Open Notification access', 'Find Billora in the list, switch it on and tap Allow.')
        + step(3, 'If Android says Restricted setting', 'Tap OK, then tap Open App info below. Tap the three dots at the top, then Allow restricted settings. Then do step 2 again.') + step(4, 'Try it', 'Ask someone to pay ₹1 with your QR. Billora should ask you to save it.')}</ol>
      ${on ? `<button class="btn light" data-open="access">${ic('sliders')}Switch it off</button>` : `<button class="btn light" data-open="app">${ic('sliders')}Open App info</button>`}</div>
    ${odd.length ? `<div class="card"><h2>${ic('alert')}Messages Billora did not save</h2><p class="small muted" style="margin:0 0 8px">If one of these was money from a customer, send a screenshot to CodeWeMedia.</p>${odd.map(o => `<p class="small odd"><b>${esc(o.app)}</b> · ${payinWhen(o.at)}<br>${esc(o.raw)}</p>`).join('')}</div>` : ''}
    <p class="small muted" style="margin:0 6px">Android lets Billora see all notifications, but it only looks at these UPI apps, and at the bank messages if you switch them on. The messages stay on this phone. When you save, the amount and the sender's name go to your shop.</p></div>`;
  payinRowsWire(main, L);
  main.querySelectorAll('[data-open]').forEach(b => b.onclick = () => window.BilloraNative.payOpen(b.dataset.open));
}
function payinRoutes() {
  routes.payin = k => {   // a tapped "₹850 received" notification
    history.replaceState(null, '', '#/home'); routes.home();
    const m = payinList().find(x => x.k === k); if (m) setTimeout(() => payinSheet(m), 600);
  };
}
