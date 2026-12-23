/* The same file is in mobile/www/money_acc.js. "From / Into account" of a payment form, and for a cheque: has the bank passed it,
   and when that account is short, where the money for it came from. Server: includes/money_accounts.php (pay_account_input).
   maPick(el, info, opt): info = money_account_info(); opt = {dir: 'in' | 'out', cheque, value, only (cheque_pass sheet), amount, load: () => Promise<{id: balance}>}
   It sits inside the form and follows its mode, amount and direction fields. */
(() => {
  const N = n => Math.round((parseFloat(String(n ?? '').replace(/,/g, '')) || 0) * 100) / 100;
  const rs = n => (n < 0 ? '−' : '') + '₹' + Math.abs(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
  const day = () => { const t = new Date(); return new Date(t - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
  const X = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  /* Merchant QR (app 1.76). info.qr = [{id, name, to, to_name}] */
  const seg = (list, on) => `<div class="ma-seg">${list.map(([v, l]) => `<button type="button" data-v="${v}" class="${String(v) === String(on) ? 'on' : ''}">${X(l)}</button>`).join('')}</div>`;
  /* The two answers to "Received in": each merchant QR, and the bank account UPI money goes into otherwise (not a QR). */
  const qrChoices = info => { const Q = info.qr || [], d = info.def.in.UPI, q = Q.find(x => x.id === d), b = info.banks.find(x => x.id === (q ? q.to : d)); return [...Q.map(x => [x.id, x.name]), ...(b ? [[b.id, b.name]] : [])]; };
  const qrHint = (info, v) => { const q = (info.qr || []).find(x => String(x.id) === String(v)); return q ? `Waits in the merchant QR until it is deposited in ${q.to_name}.` : ''; };
  /** On a bill: UPI money, into the merchant QR or the bank account? mode() = the bill's payment mode now; pick(id) at every change, null = not asked
      (the server then leaves the account as it is). Writes a hidden account_id. */
  window.maBill = (el, info, { mode, value = 0, pick } = {}) => {
    let v = value;
    const draw = () => {
      const C = mode() === 'UPI' && info && (info.qr || []).length ? qrChoices(info) : [];
      el.hidden = !C.length;
      if (!C.length) { el.innerHTML = ''; if (pick) pick(null); return; }
      if (!v) v = info.def.in.UPI;
      if (!C.some(c => c[0] === v)) { const b = info.banks.find(x => x.id === v); if (b) C.push([b.id, b.name]); }   // an account chosen elsewhere stays
      const known = C.some(c => c[0] === v);   // a closed account: nothing marked, nothing sent until one is tapped
      el.classList.add('ma');
      el.innerHTML = `<span class="form-label">Received in</span>${seg(C, v)}<div class="ma-bal">${X(qrHint(info, v))}</div>${known ? `<input type="hidden" name="account_id" value="${v}">` : ''}`;
      el.querySelectorAll('[data-v]').forEach(b => b.onclick = () => { v = +b.dataset.v; draw(); });
      if (pick) pick(known ? v : null);
    };
    draw();
    return { sync: draw };
  };
  /** At the closing: has the merchant QR money come into the bank? w = {id, name, to, to_name, amount, typed, rest}. Fields qr[id][amount], qr[id][rest]. */
  window.maQrAsk = (el, w) => {
    const form = el.closest('form');
    el.classList.add('ma');
    el.innerHTML = `<span class="form-label"></span>${seg([['0', 'Not yet'], ['1', 'Yes, deposited']], w.typed > 0 ? '1' : '0')}
      <div data-y><label class="ma-row"><span>Amount that came</span><input class="form-control" inputmode="decimal" autocomplete="off" data-nofocus="1" name="qr[${w.id}][amount]"></label>
        <label class="ma-row" data-r><span data-rl></span><select class="form-select" data-native name="qr[${w.id}][rest]"><option value="wait">Still to come</option><option value="charges">QR charges</option></select></label></div>`;
    el.querySelector('.form-label').textContent = `${w.name}: ${rs(w.amount)} is waiting. Has it come into ${w.to_name}?`;
    const amt = el.querySelector('input'), rest = el.querySelector('select'), bank = form && form.querySelector(`[data-bank="${w.to}"]`);
    let yes = w.typed > 0, put = yes ? w.typed : 0;   // put = already added to the bank's figure in the form
    amt.value = yes ? w.typed : ''; rest.value = w.rest || 'wait';
    if (bank) bank.addEventListener('input', () => { bank.dataset.typed = 1; });
    const sync = () => {
      const a = yes ? N(amt.value) : 0, l = Math.round((w.amount - a) * 100) / 100;
      el.querySelector('[data-y]').hidden = !yes;
      el.querySelector('[data-r]').hidden = !(l > 0.004); el.querySelector('[data-rl]').textContent = `The other ${rs(Math.max(0, l))}`;
      if (bank && !bank.dataset.typed && a !== put) { bank.value = Math.round((N(bank.value) + a - put) * 100) / 100; put = a; }   // the bank then has it too, unless its figure was typed
    };
    el.querySelectorAll('[data-v]').forEach(b => b.onclick = () => { yes = b.dataset.v === '1'; amt.value = yes ? w.amount : ''; el.querySelectorAll('[data-v]').forEach(x => x.classList.toggle('on', x === b)); sync(); });
    amt.addEventListener('input', sync);
    sync();
  };
  /** New bank account: a merchant QR? Then its linked account is asked, and what is only for a bank ([data-notqr]) goes away. */
  window.maIsQr = el => {
    const form = el.closest('form'), h = el.querySelector('[name=is_qr]');
    const sync = () => {
      el.querySelectorAll('[data-v]').forEach(b => b.classList.toggle('on', b.dataset.v === h.value));
      el.querySelector('[data-onqr]').hidden = h.value !== '1';
      form.querySelectorAll('[data-notqr]').forEach(x => { x.hidden = h.value === '1'; });
    };
    el.querySelectorAll('[data-v]').forEach(b => b.onclick = () => { h.value = b.dataset.v; sync(); });
    sync();
  };
  window.maPick = (el, info, opt = {}) => {
    const form = el.closest('form'), q = s => el.querySelector(s), names = { 0: 'Cash in hand' };
    const Q = info.qr || [];
    [...info.banks, ...Q].forEach(b => { names[b.id] = b.name; });
    el.classList.add('ma');
    el.innerHTML = `<div data-ma-qr hidden></div><label class="ma-f field"><span class="form-label" data-ma-l></span><select class="form-select" name="account_id" data-ma-acc data-native></select></label><div class="ma-bal" data-ma-bal></div>
      <div data-ma-chq hidden><div class="ma-q"><span class="form-label" data-ma-q></span><div class="ma-seg"><button type="button" data-ma-p="0">Not yet</button><button type="button" data-ma-p="1">Yes, passed</button></div></div>
        <label class="ma-f field" data-ma-onw hidden><span class="form-label">Passed on</span><input type="date" class="form-control" data-native data-nofocus="1" name="passed_on"></label>
        <div class="ma-short" data-ma-short hidden><b data-ma-st></b><p>Where did the money for it come from?</p><div data-ma-rows></div><div class="ma-left" data-ma-left></div></div></div>
      <input type="hidden" name="passed" value="0"><input type="hidden" name="topup" value="">`;
    const acc = q('[data-ma-acc]'), on = q('[name=passed_on]'), rows = q('[data-ma-rows]');
    on.max = on.value = day();
    let bal = null, picked = false, lastMode = null, lastKey = '', typed = false, hadQr = false, dir = opt.dir || 'out';
    const field = n => form.elements[n];
    const mode = () => opt.only ? 'Cheque' : (field('mode') ? field('mode').value : 'Cash') || 'Cash';
    const amount = () => opt.only ? N(opt.amount) : N(field('amount') && field('amount').value);
    const way = () => { const d = field('direction'); return d && (d.value === 'in' || d.value === 'out') ? d.value : dir; };
    const std = m => m === 'Cash' ? 0 : m === 'Cheque' ? info.cheque : (info.def[way()][m] || info.def[way()].UPI);
    const setMode = m => {   // a select, radio buttons, or the app's chips
      const f = field('mode'); if (!f) return;
      if (f.tagName === 'SELECT') { f.value = m; f.dispatchEvent(new Event('change', { bubbles: true })); return; }
      const chip = form.querySelector(`[data-m="${m}"], [data-chips="mode"] [data-v="${m}"]`);
      if (chip) return chip.click();
      const r = [...form.querySelectorAll('input[type=radio][name=mode]')].find(x => x.value === m);
      if (r) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); }
    };
    const passed = () => q('[name=passed]').value === '1';
    const sum = () => [...rows.querySelectorAll('input')].reduce((t, i) => t + N(i.value), 0);
    const left = () => {
      const l = Math.round((amount() - (bal ? bal[acc.value] || 0 : 0) - sum()) * 100) / 100, x = {};
      rows.querySelectorAll('input').forEach(i => { if (N(i.value) > 0) x[i.dataset.from] = N(i.value); });
      q('[name=topup]').value = q('[data-ma-short]').hidden ? '' : JSON.stringify(x);
      q('[data-ma-left]').textContent = l > 0.5 ? `Still short ${rs(l)}. ${names[acc.value]} goes to ${rs(-l)}.` : `${names[acc.value]} has ${rs(-l)} after the cheque.`;
      q('[data-ma-left]').classList.toggle('bad', l > 0.5);
    };
    const sync = () => {
      const m = mode(), d = way(), chq = m === 'Cheque';
      const qrOn = Q.length > 0 && d === 'in' && (m === 'UPI' || m === 'Cash');   // a merchant QR takes only UPI money that comes in
      if (m !== lastMode || qrOn !== hadQr) {
        if (lastMode !== null && !(picked && m !== 'Cash' && !chq && lastMode !== 'Cheque')) picked = false;
        const want = picked ? acc.value : lastMode === null && opt.value !== undefined && opt.value !== null ? opt.value : std(m);
        acc.innerHTML = (chq ? '' : `<option value="0">${names[0]}</option>`) + [...(qrOn ? Q : []), ...info.banks].map(b => `<option value="${b.id}">${X(b.name)}</option>`).join('');
        acc.value = want; if (acc.selectedIndex < 0) acc.value = std(m);
        lastMode = m; hadQr = qrOn;
      } else if (!picked && lastKey && lastKey !== d) acc.value = std(m);
      lastKey = d;
      q('[data-ma-l]').textContent = d === 'in' ? (chq ? 'Cheque goes into' : 'Into account') : (chq ? 'Cheque is from' : 'From account');
      const b = bal ? bal[acc.value] : undefined, a = amount(), low = d === 'out' && b !== undefined && a > 0 && a - b > 0.5 && !opt.saved;
      const qb = q('[data-ma-qr]'); qb.hidden = !(qrOn && m === 'UPI');
      if (!qb.hidden) {   // merchant QR or the usual account: one tap; any other account in the list below
        qb.innerHTML = `<span class="form-label">Received in</span>${seg(qrChoices(info), acc.value)}`;
        qb.querySelectorAll('[data-v]').forEach(x => x.onclick = () => { acc.value = x.dataset.v; picked = true; sync(); });
      }
      const hint = d === 'in' ? qrHint(info, acc.value) : '';
      q('[data-ma-bal]').textContent = hint || (b === undefined ? '' : `Balance ${rs(b)}` + (low ? ` · short by ${rs(a - b)}` : ''));
      q('[data-ma-bal]').classList.toggle('bad', low);
      const ask = chq && !!opt.cheque && !!info.manage;
      q('[data-ma-chq]').hidden = !ask;
      if (!ask) q('[name=passed]').value = '0';
      q('.ma-q').hidden = !!opt.only; if (opt.only) q('[name=passed]').value = '1';
      q('[data-ma-q]').textContent = d === 'in' ? 'Has the money come into the bank?' : 'Has the bank passed the cheque?';
      el.querySelectorAll('[data-ma-p]').forEach(x => x.classList.toggle('on', x.dataset.maP === q('[name=passed]').value));
      q('[data-ma-onw]').hidden = !passed();
      const s = q('[data-ma-short]'), show = ask && passed() && low;
      if (show) {
        q('[data-ma-st]').textContent = `${names[acc.value]} has ${rs(b)}, the cheque is ${rs(a)}: short by ${rs(a - b)}`;
        const key = acc.value + '|' + a + '|' + b;
        if (s.hidden || (rows.dataset.key !== key && !typed) || rows.dataset.acc !== acc.value) {
          let need = Math.round((a - b) * 100) / 100;
          const from = [...info.banks.map(x => String(x.id)), '0'].filter(x => x !== acc.value);
          rows.innerHTML = [...from, 'out'].map(x => {
            const has = x === 'out' ? 0 : Math.max(0, bal[x] || 0), put = Math.min(need, has); need = Math.round((need - put) * 100) / 100;
            return `<label class="ma-row"><span>${x === 'out' ? 'Outside (own money, loan …)' : X(names[x])}${x === 'out' ? '' : `<small>has ${rs(bal[x] || 0)}</small>`}</span><input class="form-control" inputmode="decimal" autocomplete="off" data-nofocus="1" data-from="${x}" placeholder="0" value="${put > 0 ? put : ''}"></label>`;
          }).join('');
          rows.dataset.key = key; rows.dataset.acc = acc.value; typed = false;
        }
      }
      s.hidden = !show;
      left();
    };
    acc.addEventListener('change', () => {
      picked = true;
      const m = mode();
      if (acc.value === '0' && m !== 'Cash') { setMode('Cash'); } else if (acc.value !== '0' && m === 'Cash') { const v = acc.value; lastMode = 'UPI'; setMode('UPI'); acc.value = v; }
      sync();
    });
    rows.addEventListener('input', () => { typed = true; left(); });
    el.querySelectorAll('[data-ma-p]').forEach(b => b.addEventListener('click', () => { q('[name=passed]').value = b.dataset.maP; sync(); }));
    ['input', 'change', 'click'].forEach(t => form.addEventListener(t, e => { if (!el.contains(e.target)) setTimeout(sync); }));
    form.addEventListener('submit', sync, true);
    const load = () => { if (info.bal && opt.load) opt.load().then(x => { bal = x; sync(); }).catch(() => { /* the form works without the balances */ }); };
    sync(); load();
    return { sync, load, set(o) { Object.assign(opt, o); if (o.dir) dir = o.dir; picked = false; lastMode = null; typed = false; q('[name=passed]').value = '0'; on.value = day(); rows.dataset.acc = ''; sync(); load(); } };
  };
})();
