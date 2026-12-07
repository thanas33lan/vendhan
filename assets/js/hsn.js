/* HSN finder (2026-12-07): on every HSN box of a product form / purchase line, a list of likely HSN codes for the product's name
 * (the shop's own codes first, then the GST portal's HSN list). Pick one, or keep typing your own code — digits look it up. */
(function () {
  const API = (document.currentScript ? document.currentScript.src.replace(/assets\/js\/hsn\.js.*$/, '') : '/') + 'admin/api/hsn.php';
  let box = null, timer = null, cur = null;
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const isHsn = el => el && el.tagName === 'INPUT' && el.type !== 'hidden' && (el.name === 'hsn_code' || (el.name === 'hsn[]' && el.classList.contains('hsn')));
  // the product's name for this box: the line's name (purchase) or the form's name / category
  const nameFor = el => {
    const row = el.closest('tr');
    const nm = row ? row.querySelector('.nm, [name="name[]"]') : el.form && el.form.querySelector('[name="name"]');
    const cat = el.form && el.form.querySelector('[name="category"]');
    return { q: (nm && nm.value || '').trim(), cat: (cat && cat.value || '').trim() };
  };
  const close = () => { if (box) box.remove(); box = null; cur = null; };
  async function show(el) {
    const typed = el.value.replace(/\D/g, '');
    const { q, cat } = nameFor(el);
    const query = typed.length >= 2 ? typed : q;
    if (!query) { close(); return; }
    let rows = [];
    try { rows = await fetch(API + '?q=' + encodeURIComponent(query) + '&cat=' + encodeURIComponent(cat), { credentials: 'same-origin' }).then(r => r.json()); } catch (e) { return; }
    if (document.activeElement !== el) return;
    if (!box) { box = document.createElement('div'); box.className = 'hsn-pop'; document.body.appendChild(box); }
    cur = el;
    const r = el.getBoundingClientRect();
    box.style.left = Math.max(8, Math.min(r.left + scrollX, scrollX + innerWidth - 440)) + 'px';
    box.style.top = (r.bottom + scrollY + 4) + 'px';
    box.innerHTML = `<div class="hsn-h">${typed.length >= 2 ? 'HSN codes starting ' + esc(typed) : 'HSN for <b>' + esc(q) + '</b>'} · pick one or type your own</div>`
      + (rows.length ? rows.map(x => `<button type="button" data-code="${esc(x.code)}"><b>${esc(x.code)}</b>${x.yours ? `<span class="hsn-y">on ${x.yours} of your products</span>` : ''}<small>${esc(x.desc)}</small></button>`).join('')
        : '<div class="hsn-none">No match — type the code, or a simpler product name</div>');
    box.querySelectorAll('[data-code]').forEach(b => b.onmousedown = e => {
      e.preventDefault();
      el.value = b.dataset.code;
      el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true }));
      close();
    });
  }
  document.addEventListener('focusin', e => { if (isHsn(e.target)) show(e.target); });
  document.addEventListener('input', e => { if (isHsn(e.target)) { clearTimeout(timer); timer = setTimeout(() => show(e.target), 250); } });
  document.addEventListener('focusout', e => { if (e.target === cur) setTimeout(() => { if (document.activeElement !== cur) close(); }, 150); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && box) close(); });
  const css = document.createElement('style');
  css.textContent = `.hsn-pop{position:absolute;z-index:3000;width:430px;max-width:calc(100vw - 16px);max-height:320px;overflow:auto;background:#fff;border:1px solid #dbe1ea;border-radius:10px;box-shadow:0 12px 30px rgba(15,23,42,.18);padding:4px}
  .hsn-pop .hsn-h{font-size:12px;color:#64748b;padding:6px 8px}.hsn-pop .hsn-none{font-size:13px;color:#64748b;padding:8px}
  .hsn-pop button{display:block;width:100%;text-align:left;border:0;background:none;padding:7px 8px;border-radius:8px;line-height:1.25}
  .hsn-pop button:hover{background:#eff4ff}.hsn-pop button b{font-family:monospace;font-size:14px;color:#1d4ed8;margin-right:6px}
  .hsn-pop .hsn-y{font-size:11px;background:#dcfce7;color:#166534;border-radius:6px;padding:1px 6px}
  .hsn-pop small{display:block;color:#475569;font-size:12px;margin-top:2px}`;
  document.head.appendChild(css);
})();
