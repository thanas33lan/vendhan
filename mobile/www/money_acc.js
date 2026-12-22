/* The same file is in mobile/www/money_acc.js. "From / Into account" of a payment form, and for a cheque: has the bank passed it,
   and when that account is short, where the money for it came from. Server: includes/money_accounts.php (pay_account_input).
   maPick(el, info, opt): info = money_account_info(); opt = {dir: 'in' | 'out', cheque, value, only (cheque_pass sheet), amount, load: () => Promise<{id: balance}>}
   It sits inside the form and follows its mode, amount and direction fields. */
(() => {
  const N = n => Math.round((parseFloat(String(n ?? '').replace(/,/g, '')) || 0) * 100) / 100;
  const rs = n => (n < 0 ? '−' : '') + '₹' + Math.abs(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
  const day = () => { const t = new Date(); return new Date(t - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
  const X = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  window.maPick = (el, info, opt = {}) => {
    const form = el.closest('form'), q = s => el.querySelector(s), names = { 0: 'Cash in hand' };
    info.banks.forEach(b => { names[b.id] = b.name; });
    el.classList.add('ma');
    el.innerHTML = `<label class="ma-f field"><span class="form-label" data-ma-l></span><select class="form-select" name="account_id" data-ma-acc data-native></select></label><div class="ma-bal" data-ma-bal></div>
      <div data-ma-chq hidden><div class="ma-q"><span class="form-label" data-ma-q></span><div class="ma-seg"><button type="button" data-ma-p="0">Not yet</button><button type="button" data-ma-p="1">Yes, passed</button></div></div>
        <label class="ma-f field" data-ma-onw hidden><span class="form-label">Passed on</span><input type="date" class="form-control" data-native data-nofocus="1" name="passed_on"></label>
        <div class="ma-short" data-ma-short hidden><b data-ma-st></b><p>Where did the money for it come from?</p><div data-ma-rows></div><div class="ma-left" data-ma-left></div></div></div>
      <input type="hidden" name="passed" value="0"><input type="hidden" name="topup" value="">`;
    const acc = q('[data-ma-acc]'), on = q('[name=passed_on]'), rows = q('[data-ma-rows]');
    on.max = on.value = day();
    let bal = null, picked = false, lastMode = null, lastKey = '', typed = false, dir = opt.dir || 'out';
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
      if (m !== lastMode) {
        if (lastMode !== null && !(picked && m !== 'Cash' && !chq && lastMode !== 'Cheque')) picked = false;
        const want = picked ? acc.value : lastMode === null && opt.value !== undefined && opt.value !== null ? opt.value : std(m);
        acc.innerHTML = (chq ? '' : `<option value="0">${names[0]}</option>`) + info.banks.map(b => `<option value="${b.id}">${X(b.name)}</option>`).join('');
        acc.value = want; if (acc.selectedIndex < 0) acc.value = std(m);
        lastMode = m;
      } else if (!picked && lastKey && lastKey !== d) acc.value = std(m);
      lastKey = d;
      q('[data-ma-l]').textContent = d === 'in' ? (chq ? 'Cheque goes into' : 'Into account') : (chq ? 'Cheque is from' : 'From account');
      const b = bal ? bal[acc.value] : undefined, a = amount(), low = d === 'out' && b !== undefined && a > 0 && a - b > 0.5 && !opt.saved;
      q('[data-ma-bal]').textContent = b === undefined ? '' : `Balance ${rs(b)}` + (low ? ` · short by ${rs(a - b)}` : '');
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
