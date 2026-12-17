/*
 * Own question and message boxes (app 1.64) instead of the browser's grey ones. The same file is used by the app
 * (mobile/www/dialog.js) and the website (assets/js/dialog.js): keep both the same.
 *
 *   await ask('Remove this photo?')            → true / false       (the app uses these three)
 *   await askText('New password', {value})     → text / null
 *   tell('Could not save')                     → a message with OK
 *
 * Old code on the website keeps working: confirm() and prompt() inside a click / submit / key press stop the action,
 * show our box, and on Yes the same click or submit runs again with the answer. alert() shows our box at once.
 */
(function () {
  const CSS = `
dialog.dlg { --d-bg: var(--card, var(--bs-body-bg, #fff)); --d-tx: var(--text, var(--bs-body-color, #16202c)); --d-mu: var(--muted, var(--bs-secondary-color, #5c6670)); --d-br: var(--brand, var(--bs-primary, #2563eb)); --d-rd: #c8323c;
  position: fixed; inset: 0; width: min(380px, calc(100vw - 40px)); max-height: calc(100dvh - 48px); margin: auto; padding: 24px 22px 20px; border: 0; border-radius: 22px; background: var(--d-bg); color: var(--d-tx); font: inherit; text-align: center; overflow: auto; box-shadow: 0 30px 70px -20px rgba(6, 14, 40, .6); overscroll-behavior: contain; }
dialog.dlg[open] { animation: dlgIn .24s cubic-bezier(.2, 1.15, .4, 1); } dialog.dlg::backdrop { background: rgba(8, 14, 34, .56); animation: dlgBg .2s ease-out; }
html:not(.dark) dialog.dlg { --d-tx: #17202e; --d-mu: #55606f; }
html.dark dialog.dlg, html[data-bs-theme=dark] dialog.dlg { box-shadow: 0 0 0 1px rgba(255, 255, 255, .14), 0 30px 70px -20px #000; } html.prem.dark dialog.dlg { --d-bg: #0f1f55; } html.dark dialog.dlg { --d-rd: #d8434d; }
@keyframes dlgIn { from { opacity: 0; transform: translateY(14px) scale(.95); } } @keyframes dlgBg { from { opacity: 0; } }
dialog.dlg .d-ic { width: 58px; height: 58px; margin: 0 auto 14px; border-radius: 50%; display: grid; place-items: center; color: var(--d-br); background: color-mix(in srgb, var(--d-br) 14%, transparent); } html.dark dialog.dlg .d-ic { color: var(--t-blue, #8db8ff); } dialog.dlg.red .d-ic { color: #dc3f49; background: rgba(220, 63, 73, .15); } html.dark dialog.dlg.red .d-ic { color: #ff8d94; }
dialog.dlg .d-ic svg { width: 28px; height: 28px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
dialog.dlg h3 { margin: 0; font-size: 18px; line-height: 1.35; font-weight: 700; color: inherit; overflow-wrap: anywhere; text-wrap: balance; } dialog.dlg p { margin: 9px 0 0; font-size: 14.5px; line-height: 1.5; color: var(--d-mu); white-space: pre-line; overflow-wrap: anywhere; }
dialog.dlg input { width: 100%; margin-top: 14px; min-height: 50px; padding: 0 14px; border-radius: 12px; border: 1px solid color-mix(in srgb, var(--d-tx) 25%, transparent); background: transparent; color: inherit; font: inherit; font-size: 16px; outline: none; } dialog.dlg input:focus { border-color: var(--d-br); box-shadow: 0 0 0 1px var(--d-br); }
dialog.dlg .d-b { display: flex; gap: 10px; margin-top: 22px; } dialog.dlg .d-b button { flex: 1 1 0; min-width: 0; min-height: 50px; padding: 8px 12px; border-radius: 14px; border: 0; font: inherit; font-size: 15.5px; line-height: 1.2; font-weight: 700; color: var(--d-tx); background: color-mix(in srgb, var(--d-tx) 9%, transparent); cursor: pointer; }
dialog.dlg .d-b button.y { background: var(--d-br); color: #fff; } dialog.dlg.red .d-b button.y { background: var(--d-rd); } dialog.dlg .d-b button:active { transform: scale(.97); } dialog.dlg .d-b button:focus-visible { outline: 3px solid color-mix(in srgb, var(--d-br) 45%, transparent); outline-offset: 2px; }
@media (prefers-reduced-motion: reduce) { dialog.dlg[open], dialog.dlg::backdrop { animation: none; } }`;
  const IC = {
    bin: '<path d="M4 7h16M9.5 7V4.5h5V7M6.5 7l.8 12.5h9.4L17.5 7M10 11v5M14 11v5"/>', ask: '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 1 1 3.6 2.3c-.8.4-1.2 1-1.2 1.9M12 16.8v.1"/>',
    out: '<path d="M14 4H6v16h8M10 12h10M16.5 8.5 20 12l-3.5 3.5"/>', info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.2M12 7.8v.1"/>', pen: '<path d="M4 20l1-4L16.5 4.5l3 3L8 19z"/>',
  };
  // [what the question starts with, yes button, no button, icon, red]
  const KINDS = [
    [/^(cancel)\b/i, 'Yes, cancel it', 'Keep it', 'bin', 1], [/^(delete)\b/i, 'Delete', 'Keep it', 'bin', 1], [/^(remove)\b/i, 'Remove', 'Keep it', 'bin', 1], [/^(clear)\b/i, 'Clear', 'Cancel', 'bin', 1],
    [/^sign out\b/i, 'Sign out', 'Cancel', 'out', 1], [/^(switch off|turn off|deny|mark bounced|reset)\b/i, 'Yes', 'Cancel', 'ask', 1],
  ];
  const tr = s => { try { if (typeof uiT === 'function') return uiT(s); if (typeof window.t === 'function') return window.t(s); } catch (e) { /* English */ } return s; };
  const native = { confirm: window.confirm.bind(window), prompt: window.prompt.bind(window), alert: window.alert.bind(window) };
  let cssIn = false, queue = Promise.resolve();

  function show(kind, msg, o) {
    if (!('showModal' in HTMLDialogElement.prototype)) return Promise.resolve(kind === 'ask' ? native.confirm(msg) : kind === 'text' ? native.prompt(msg, o.value || '') : native.alert(msg));
    if (!cssIn) { cssIn = true; const s = document.createElement('style'); s.textContent = CSS; document.head.appendChild(s); }
    msg = String(msg == null ? '' : msg).trim();
    const K = kind === 'ask' ? KINDS.find(k => k[0].test(msg)) : null;
    let full = tr(msg); if (full === msg && msg.includes('\n')) full = msg.split('\n').map(x => x ? tr(x) : x).join('\n');
    let head = full, body = '';
    const cut = full.indexOf('\n'), q = full.indexOf('? ');
    if (cut > 0 && cut <= 160) { head = full.slice(0, cut); body = full.slice(cut).trim(); } else if (q > 0 && q < 110) { head = full.slice(0, q + 1); body = full.slice(q + 2); } else if (full.length > 160) { head = ''; body = full; }
    const d = document.createElement('dialog'), el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x) e.textContent = x; return e; };
    d.className = 'dlg' + (K && K[4] || o.red ? ' red' : ''); d.setAttribute('translate', 'no');
    const ic = el('div', 'd-ic'); ic.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true">' + IC[K ? K[3] : kind === 'tell' ? 'info' : kind === 'text' ? 'pen' : 'ask'] + '</svg>';
    d.append(ic); if (head) { const h = el('h3', '', head); h.id = 'dlg-h'; d.append(h); d.setAttribute('aria-labelledby', 'dlg-h'); } if (body) d.append(el('p', '', body));
    let inp = null; if (kind === 'text') { inp = el('input'); inp.value = o.value || ''; inp.autocomplete = 'off'; inp.setAttribute('aria-label', head || body); d.append(inp); }
    const b = el('div', 'd-b'), yes = el('button', 'y', tr(o.ok || (K ? K[1] : kind === 'ask' ? 'Yes' : 'OK'))), no = kind === 'tell' ? null : el('button', '', tr(/tap cancel/i.test(msg) ? 'Cancel' : o.no || (K ? K[2] : 'Cancel')));
    yes.type = 'button'; if (no) { no.type = 'button'; b.append(no); } b.append(yes); d.append(b);
    return new Promise(res => {
      let done = false;
      const end = ok => { if (done) return; done = true; window.askCancel = null; d.close(); d.remove(); res(kind === 'text' ? (ok ? inp.value : null) : ok); };
      yes.onclick = () => end(true); if (no) no.onclick = () => end(false);
      d.addEventListener('cancel', e => { e.preventDefault(); end(false); });
      d.addEventListener('click', e => { e.stopPropagation(); if (e.target === d && kind !== 'text') { const r = d.getBoundingClientRect(); if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) end(false); } });
      d.addEventListener('keydown', e => { e.stopPropagation(); if (inp && e.key === 'Enter') { e.preventDefault(); end(true); } });
      document.body.appendChild(d); window.askCancel = () => end(false);
      d.showModal(); (inp || (d.classList.contains('red') ? no : yes)).focus();
    });
  }
  const line = (k, m, o) => { const p = queue.then(() => show(k, m, o || {})); queue = p.catch(() => {}); return p; };   // one box at a time
  window.ask = (m, o) => line('ask', m, o);
  window.askText = (m, o) => line('text', m, o);
  window.tell = m => line('tell', m);
  window.alert = m => { line('tell', m); };

  // ---- confirm() / prompt() of older code: stop the action, ask, then do the same action again with the answer
  const given = new Map();   // message → answer, only while the action runs again
  function again(kind, msg, value) {
    const key = kind + msg;
    if (given.has(key)) return given.get(key);
    const ev = window.event;
    if (!ev || !ev.target || !['click', 'submit', 'keydown'].includes(ev.type)) return kind === 'ask' ? native.confirm(msg) : native.prompt(msg, value || '');
    const type = ev.type, at = ev.currentTarget instanceof Element ? ev.currentTarget : ev.target, sub = ev.submitter || null;
    const x = { key: ev.key, code: ev.code, ctrlKey: ev.ctrlKey, altKey: ev.altKey, shiftKey: ev.shiftKey, metaKey: ev.metaKey }, target = type === 'click' ? (at.contains(ev.target) && /^(BUTTON|A|INPUT)$/.test(at.tagName) ? at : ev.target) : ev.target;
    const before = new Map(given);
    line(kind, msg, { value }).then(r => {
      if (kind === 'ask' ? !r : r === null) return;
      before.forEach((v, k) => given.set(k, v)); given.set(key, r);
      try {
        if (type === 'submit') target.requestSubmit ? target.requestSubmit(sub && sub.form === target ? sub : undefined) : target.submit();
        else if (type === 'keydown') target.dispatchEvent(new KeyboardEvent('keydown', { ...x, bubbles: true, cancelable: true }));
        else if (target.click) target.click(); else target.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
      } finally { setTimeout(() => given.clear(), 0); }
    });
    return kind === 'ask' ? false : null;
  }
  window.confirm = m => again('ask', String(m));
  window.prompt = (m, v) => again('text', String(m), v);
})();
