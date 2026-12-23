/* Round buttons, "+" sheets, reminder sheet, remembered sorting (includes/ui_actions.php). */
(() => {
  const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const calm = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
  const mem = { get: k => { try { return localStorage.getItem('ua.' + k) || ''; } catch (e) { return ''; } }, set: (k, v) => { try { localStorage.setItem('ua.' + k, v); } catch (e) {} } };

  // sorting: the choice of each list is kept in this browser. Runs before the page is shown, so a list does not jump.
  const sel = () => {
    const s = $('[data-ua-sort]'); if (!s) return;
    const key = 'sort.' + s.dataset.uaSort, has = new URLSearchParams(location.search).has('sort'), want = mem.get(key);
    if (!has && want && want !== s.value && [...s.options].some(o => o.value === want)) {
      const u = new URL(location.href); u.searchParams.set('sort', want); location.replace(u); return;
    }
    s.addEventListener('change', () => { mem.set(key, s.value); if (s.form && !s.form.hasAttribute('data-live-search')) s.form.submit(); });
  };

  const modal = el => bootstrap.Modal.getOrCreateInstance(el);
  const open = id => {
    const m = $(id); if (!m) return;
    const other = $('.modal.show');
    if (other && other !== m) { other.addEventListener('hidden.bs.modal', () => modal(m).show(), { once: true }); modal(other).hide(); } else modal(m).show();
  };
  window.uaOpen = open;

  function taskSheet(d) {
    const m = $('#uaTask'), set = (k, v) => $$('[data-t="' + k + '"]', m).forEach(x => { x.textContent = v; });
    const money = n => '₹' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    set('party', d.party || d.title); set('title', d.party ? d.title + (d.amount ? ' · ' + money(d.amount) : '') : ''); set('date', d.dateText);
    const who = $('a[data-t=party]', m); if (d.link) who.href = d.link; else who.removeAttribute('href');   // the name opens the customer / supplier
    set('amtLabel', d.sup ? 'Amount paid' : 'Amount received'); set('goPay', d.sup ? 'Save payment to supplier' : 'Save money received');
    set('doneText', d.loan ? 'This is a loan instalment. Pay it on the loan in the app (Cash & Bank). Here the reminder only moves to its next date.' : d.repeat ? 'No money is entered. The reminder moves to its next date.' : 'No money is entered. The reminder is closed.');
    $$('form', m).forEach(f => { f.reset(); f.id.value = d.id; f.seen.value = d.date; $$('.ua-go', f).forEach(b => { b.disabled = false; }); });
    const f = $('[data-form=pay]', m), rest = $('[data-rest]', m);
    f.amount.value = d.amount; if (d.cheque) f.querySelector('[value=Cheque]').checked = true;
    if (d.cheque && d.chequeNo) f.note.value = 'Cheque ' + d.chequeNo;   // the number goes with the payment
    f.amount.oninput = () => {
      const left = +d.amount - +f.amount.value.replace(/,/g, ''), on = d.amount && f.amount.value && left > 0.5;
      rest.hidden = !on; if (on) set('rest', money(left) + ' left'); else f.next_date.value = '';
    };
    f.amount.oninput();
    const ma = $('.ma', f); if (ma && ma.maPick) ma.maPick.set({ dir: d.sup ? 'out' : 'in' });
    const tabs = $$('.ua-seg button', m), allow = { pay: d.pay, move: d.edit && !d.loan, done: d.edit };
    const show = k => { tabs.forEach(b => { const on = b.dataset.pane === k; b.classList.toggle('on', on); b.setAttribute('aria-selected', on); }); $$('[data-form]', m).forEach(x => { x.hidden = x.dataset.form !== k; }); };
    tabs.forEach(b => { b.hidden = !allow[b.dataset.pane]; b.onclick = () => show(b.dataset.pane); });
    $$('[data-d]', m).forEach(b => { b.onclick = () => { $('#uaMove').value = b.dataset.d; $$('[data-d]', m).forEach(x => x.classList.toggle('on', x === b)); }; b.classList.remove('on'); });
    show(d.pay ? 'pay' : (d.party && !d.loan ? 'move' : 'done'));
    modal(m).show();
    if (d.pay) m.addEventListener('shown.bs.modal', () => { if (matchMedia('(pointer: fine)').matches) f.amount.select(); }, { once: true });
  }

  function countUp(el) {   // data-ua-count="12345.5" data-fmt="money|int"
    const to = +el.dataset.uaCount, money = el.dataset.fmt !== 'int', txt = el.textContent;
    if (calm() || !to || document.documentElement.classList.contains('no-anim')) return;
    const t0 = performance.now(), fmt = n => (money ? '₹' : '') + n.toLocaleString('en-IN', money ? { minimumFractionDigits: 2, maximumFractionDigits: 2 } : { maximumFractionDigits: 0 });
    const step = t => { const p = Math.min(1, (t - t0) / 650), k = 1 - (1 - p) ** 3; el.textContent = p < 1 ? fmt(to * k) : txt; if (p < 1) requestAnimationFrame(step); };
    requestAnimationFrame(step);
  }

  /** Money received with a new bill while there are old dues: for which one? ok('bill' | 'old'); closing the sheet = not saved yet. */
  window.uaPaidFor = (paid, total, old, ok) => {
    const m = $('#uaPaidFor');
    if (!m || !(old > 0.5) || !(paid > 0) || paid >= total + old - 0.5) return ok('bill');   // enough for both: nothing to ask
    const rs = n => '₹' + Math.max(0, n).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }), set = (k, n) => { const x = $('[data-v="' + k + '"]', m); x.textContent = rs(n); if (x.nodeName === 'EM') x.classList.toggle('due', n > 0.5); };
    const b = Math.min(paid, total), o = Math.min(paid, old);
    set('paid', paid); set('old', old); set('bill-bill', total - b); set('bill-old', old - (paid - b)); set('old-bill', total - Math.min(paid - o, total)); set('old-old', old - o);
    $$('[data-k]', m).forEach(x => { x.onclick = () => { m.addEventListener('hidden.bs.modal', () => ok(x.dataset.k), { once: true }); modal(m).hide(); }; });
    modal(m).show();
  };

  /** ✎ of a ledger row (ua_pay_edit_btn). */
  function payEdit(d) {
    const m = $('#uaPayEdit'); if (!m) return;
    const f = $('form', m), bill = d.what === 'bill', set = (n, v) => { const x = f.elements[n]; if (x) x.value = v == null ? '' : v; };
    $$('[data-for]', f).forEach(x => { x.hidden = x.dataset.for !== d.what || ('old' in x.dataset && !(d.old > 0.5)) || ('bill' in x.dataset && !!d.out); });
    $('[data-t=sub]', m).textContent = d.sub || '';
    f.elements.action.value = bill ? 'edit_bill_paid' : 'edit_payment';
    if (d.bill && ![...f.elements.bill_id.options].some(o => o.value === String(d.bill))) f.elements.bill_id.add(new Option(d.bill_no || '#' + d.bill, d.bill));
    if (d.mode && ![...f.elements.mode.options].some(o => o.value === d.mode)) f.elements.mode.add(new Option(d.mode, d.mode));
    set('payment_id', d.id); set('amount', d.amount); set('mode', d.mode || 'Cash'); set('paid_on', d.date); set('bill_id', d.bill || ''); set('note', d.note); set('for', 'bill');
    const ma = $('.ma', f); if (ma && ma.maPick) ma.maPick.set({ dir: d.dir, value: d.acc });
    modal(m).show();
  }

  /** "From / Into account" of the payment forms (money_acc.js); the balances are asked once for a page, on the first form shown. */
  let balP = null;
  const accounts = () => $$('[data-ma]').forEach(el => {
    const i = JSON.parse(el.dataset.ma);
    el.maPick = maPick(el, i, { ...i, load: () => balP = balP || fetch(i.url, { credentials: 'same-origin' }).then(r => r.json()).then(r => { if (!r.ok) throw 0; return r.bal; }) });
  });

  /** Merchant QR (money_acc.js): on a bill, at the day's closing, and on the bank account forms. */
  const merchantQr = () => {
    $$('[data-ma-bill]').forEach(el => {
      const i = JSON.parse(el.dataset.maBill), m = $('[data-qr-mode]', el.closest('form')), b = maBill(el, i, { mode: () => m.value, value: i.value });
      m.addEventListener('change', b.sync);
    });
    $$('[data-ma-qrask]').forEach(el => maQrAsk(el, JSON.parse(el.dataset.maQrask)));
    $$('[data-ma-isqr]').forEach(maIsQr);
  };

  document.addEventListener('DOMContentLoaded', () => {
    sel();
    accounts();
    merchantQr();
    $$('.ua-sheet').forEach(m => {
      document.body.appendChild(m);
      if (!m.dataset.uaFrom) return;
      const body = $('.modal-body', m); let from = null, kids = [];
      m.addEventListener('show.bs.modal', () => { from = $(m.dataset.uaFrom); kids = from ? [...from.childNodes] : []; kids.forEach(k => body.appendChild(k)); });
      m.addEventListener('hidden.bs.modal', () => { if (from) kids.forEach(k => from.appendChild(k)); });
      m.addEventListener('shown.bs.modal', () => { const a = $('[name=amount]', body); if (a && matchMedia('(pointer: fine)').matches) { a.focus(); a.select(); } });
    });
    const last = mem.get('kind');
    $$('[data-ua-kind]').forEach(b => {
      if (b.dataset.uaKind === last) b.classList.add('last');
      b.addEventListener('click', () => mem.set('kind', b.dataset.uaKind));
    });
    document.addEventListener('click', e => {
      const o = e.target.closest('[data-ua-open]'); if (o) { e.preventDefault(); open(o.dataset.uaOpen); return; }
      const pe = e.target.closest('[data-ua-payedit]'); if (pe) { payEdit(JSON.parse(pe.dataset.uaPayedit)); return; }
      const t = e.target.closest('[data-ua-task]'); if (t) { taskSheet(JSON.parse(t.dataset.uaTask)); return; }
      const c = e.target.closest('[data-ua-click]'); if (c) {   // press another control of the page after the sheet is gone
        const go = () => { const x = $(c.dataset.uaClick); if (x) x.click(); }, m = c.closest('.modal');
        if (m) { m.addEventListener('hidden.bs.modal', go, { once: true }); modal(m).hide(); } else go();
        return;
      }
      const j = e.target.closest('[data-ua-jump]'); if (j) {
        const go = () => { const x = $(j.dataset.uaJump); if (!x) return; x.scrollIntoView({ behavior: calm() ? 'auto' : 'smooth', block: 'center' }); x.classList.add('ua-flash'); setTimeout(() => x.classList.remove('ua-flash'), 1800); }, m = j.closest('.modal');
        if (m) { m.addEventListener('hidden.bs.modal', go, { once: true }); modal(m).hide(); } else go();
      }
    });
    $$('#uaTask form').forEach(f => f.addEventListener('submit', () => $$('.ua-go', f).forEach(b => { b.disabled = true; })));
    $$('[data-ua-count]').forEach(countUp);
    $$('[data-ua-find]').forEach(i => {   // search box over rows with data-find
      const rows = $$(i.dataset.uaFind), none = $(i.dataset.none || '#none-');
      i.addEventListener('input', () => { const q = i.value.trim().toLowerCase(); let n = 0; rows.forEach(r => { const on = !q || r.dataset.find.includes(q); r.hidden = !on; n += on; }); if (none) none.hidden = n > 0; });
    });
    if (location.hash === '#pay' && $('#paySheet')) setTimeout(() => open('#paySheet'), 150);
  });
})();
/** Close the sheet a button is in, then run fn. */
window.uaAfter = (b, fn) => { const m = b.closest('.modal'); m.addEventListener('hidden.bs.modal', () => fn(), { once: true }); bootstrap.Modal.getOrCreateInstance(m).hide(); };
