// Vendhan billing - shared UI helpers

function money(n) {
  return (Math.round((parseFloat(n) || 0) * 100) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function escHtml(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// Live item search -> fills a row. Used on billing / quotation / purchase screens.
// The result list is attached to <body> with position:fixed, so it floats above everything and is never
// clipped by the scrolling .table-responsive around the line items. Keyboard: ↑ ↓ to move, Enter to pick, Esc to close.
function attachItemSearch(input, onPick) {
  let box = null, active = -1, seq = 0;
  const close = () => { if (box) { box.remove(); box = null; active = -1; } };
  const place = () => {
    if (!box) return;
    const r = input.getBoundingClientRect();
    if (r.bottom < 0 || r.top > window.innerHeight) { close(); return; }   // row scrolled out of view
    const below = window.innerHeight - r.bottom - 8, above = r.top - 8;
    const up = below < 220 && above > below;                               // not enough room below -> open upwards
    box.style.left = Math.max(4, Math.min(r.left, window.innerWidth - box.offsetWidth - 4)) + 'px';
    box.style.maxHeight = Math.max(160, Math.min(340, up ? above : below)) + 'px';
    box.style.top = up ? '' : (r.bottom + 2) + 'px';
    box.style.bottom = up ? (window.innerHeight - r.top + 2) + 'px' : '';
  };
  const highlight = i => {
    const items = box ? box.children : [];
    if (!items.length) return;
    active = (i + items.length) % items.length;
    [...items].forEach((el, k) => el.classList.toggle('active', k === active));
    items[active].scrollIntoView({ block: 'nearest' });
  };
  input.setAttribute('autocomplete', 'off');
  input.addEventListener('input', async () => {
    const term = input.value.trim(), my = ++seq;
    if (term.length < 2) { close(); return; }
    let rows;
    try { rows = await (await fetch(BASE_URL + 'api/item_search.php?q=' + encodeURIComponent(term))).json(); } catch { return; }
    if (my !== seq) return;            // a newer search already started; ignore this older answer
    close();
    if (!rows.length) return;
    box = document.createElement('div');
    box.className = 'list-group shadow item-search-results';
    rows.forEach(r => {
      const a = document.createElement('button');
      a.type = 'button';
      a.className = 'list-group-item list-group-item-action';
      a.innerHTML = `<strong>${escHtml(r.part_number)}</strong>${r.mfr_part_no ? ' <span class="text-muted">[' + escHtml(r.mfr_part_no) + ']</span>' : ''} — ${escHtml(r.name)} <span class="text-muted">(${escHtml(r.brand || '')})</span>
        <br><small>Stock: ${escHtml(r.stock_qty)} · MRP ₹${money(r.mrp)} · Retail ₹${money(r.sale_price)}${parseFloat(r.dealer_price) > 0 ? ' · Dealer ₹' + money(r.dealer_price) : ''} · GST ${escHtml(r.gst_rate)}%</small>`;
      a.addEventListener('mousedown', ev => ev.preventDefault());   // keep focus in the input
      a.onclick = () => { onPick(r); close(); };
      box.appendChild(a);
    });
    document.body.appendChild(box);
    place();
  });
  input.addEventListener('keydown', ev => {
    if (!box) return;
    if (ev.key === 'ArrowDown') { ev.preventDefault(); highlight(active + 1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); highlight(active - 1); }
    else if (ev.key === 'Enter') { ev.preventDefault(); box.children[Math.max(0, active)].click(); }   // never submits the bill
    else if (ev.key === 'Escape') { close(); }
  });
  input.addEventListener('blur', () => setTimeout(close, 150));
  window.addEventListener('resize', place);
  document.addEventListener('scroll', place, true);   // capture: also catches the table's own horizontal scroll
}

// Retail / dealer pricing on bill & quotation forms.
// Stored item prices are before GST. Dealers get dealer_price when set, otherwise retail sale_price; if neither is set
// the MRP is used (MRP already includes GST). incl = the form's rates include GST.
const round2 = n => Math.round((n + Number.EPSILON) * 100) / 100;
function priceFor(r, type, incl = false) {
  const g = 1 + (parseFloat(r.gst_rate) || 0) / 100;
  const d = parseFloat(r.dealer_price) || 0, s = parseFloat(r.sale_price) || 0, m = parseFloat(r.mrp) || 0;
  const excl = type === 'dealer' && d > 0 ? d : s;
  if (excl > 0) return round2(incl ? excl * g : excl);
  return round2(incl ? m : m / g);
}
// Put an auto price on a line and remember the item, so a later customer / GST-mode change can re-price it.
function setAutoRate(tr, r, type, incl = false) {
  tr._item = r;
  const v = priceFor(r, type, incl);
  tr.querySelector('.rate').value = v;
  tr.dataset.autoRate = String(v);
}
// Re-price lines whose rate is still the automatic one (hand-typed rates are left alone). Returns how many changed.
function repriceLines(tbody, type, incl = false) {
  let n = 0;
  tbody.querySelectorAll('tr').forEach(tr => {
    if (!tr._item || !tr.querySelector('.iid').value) return;
    const rate = tr.querySelector('.rate');
    if (parseFloat(rate.value) !== parseFloat(tr.dataset.autoRate)) return;
    const v = priceFor(tr._item, type, incl);
    if (v !== parseFloat(rate.value)) { rate.value = v; n++; }
    tr.dataset.autoRate = String(v);
  });
  return n;
}

// Searchable dropdowns: add class "js-search" to any <select> with a long list (customers, suppliers, open bills).
// The original <select> stays in the form and still fires 'change', so page scripts keep working unchanged.
function makeSearchable(sel) {
  if (!window.TomSelect || sel.tomselect) return;
  new TomSelect(sel, {
    allowEmptyOption: true,          // keep "Walk-in / New", "General / On account" etc. selectable
    maxOptions: null,                // show every match, not just the first 50
    create: false,
    searchField: ['text'],
    placeholder: sel.dataset.placeholder || 'Type to search…',
  });
}

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('select.js-search').forEach(makeSearchable);
  document.querySelectorAll('[data-confirm]').forEach(el => {
    el.addEventListener('click', ev => {
      if (!confirm(el.dataset.confirm)) ev.preventDefault();
    });
  });
});

// ---------------------------------------------------------------- date pickers (daterangepicker + moment)
// app.js loads in <head> (so page scripts can use money(), attachItemSearch() etc. right away);
// jQuery, moment and daterangepicker load at the end of <body>, so this part waits for the page.
document.addEventListener('DOMContentLoaded', function () {
  if (!window.jQuery || !jQuery.fn.daterangepicker || !window.moment) return;
  const $ = jQuery;
  const ISO = 'YYYY-MM-DD', SHOW = 'DD-MM-YYYY';
  const fyStart = m => moment([m.month() >= 3 ? m.year() : m.year() - 1, 3, 1]);
  const ALL = 'All Dates';

  function rangePicker(el) {
    const $el = $(el), wrap = el.closest('.col-auto') || el.parentNode.parentNode;
    const hFrom = wrap.querySelector('input[name="from"]'), hTo = wrap.querySelector('input[name="to"]');
    const today = moment();
    const ranges = {
      'Today': [today.clone(), today.clone()],
      'Yesterday': [today.clone().subtract(1, 'day'), today.clone().subtract(1, 'day')],
      'Last 7 Days': [today.clone().subtract(6, 'days'), today.clone()],
      'Last 30 Days': [today.clone().subtract(29, 'days'), today.clone()],
      'This Month': [today.clone().startOf('month'), today.clone()],
      'Last Month': [today.clone().subtract(1, 'month').startOf('month'), today.clone().subtract(1, 'month').endOf('month')],
      'This Financial Year': [fyStart(today), today.clone()],
      'Last Financial Year': [fyStart(today).subtract(1, 'year'), fyStart(today).subtract(1, 'day')],
    };
    ranges[ALL] = [moment('2000-01-01'), today.clone()];
    const f = el.dataset.from, t = el.dataset.to;
    $el.daterangepicker({
      startDate: f ? moment(f) : today.clone(), endDate: t ? moment(t) : today.clone(),
      ranges, alwaysShowCalendars: true, showDropdowns: true, autoUpdateInput: false,
      opens: el.getBoundingClientRect().left > window.innerWidth / 2 ? 'left' : 'right',
      linkedCalendars: false, locale: { format: SHOW, firstDay: 1, customRangeLabel: 'Custom Range' },
    });
    $el.on('apply.daterangepicker', (ev, p) => {
      if (p.chosenLabel === ALL) { hFrom.value = ''; hTo.value = ''; el.value = 'All dates'; }
      else { hFrom.value = p.startDate.format(ISO); hTo.value = p.endDate.format(ISO);
             el.value = p.startDate.isSame(p.endDate, 'day') ? p.startDate.format(SHOW) : p.startDate.format(SHOW) + ' – ' + p.endDate.format(SHOW); }
      const form = el.closest('form');
      if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
    });
  }

  // <input type="date"> -> same calendar, shown as dd-mm-yyyy; the original input keeps the yyyy-mm-dd value and name.
  function singlePicker(inp) {
    const disp = document.createElement('input');
    disp.type = 'text'; disp.className = inp.className; disp.readOnly = true; disp.placeholder = 'dd-mm-yyyy';
    disp.style.background = '#fff'; disp.style.cursor = 'pointer';
    const required = inp.required;
    inp.type = 'hidden'; inp.required = false;
    inp.after(disp);
    if ('optional' in inp.dataset) {   // optional date (data-optional): Backspace / Delete clears it
      disp.placeholder = 'dd-mm-yyyy';
      disp.title = 'Backspace / Delete to clear';
      disp.addEventListener('keydown', ev => {
        if (ev.key === 'Backspace' || ev.key === 'Delete') { ev.preventDefault(); inp.value = ''; disp.value = ''; inp.dispatchEvent(new Event('change', { bubbles: true })); }
      });
    }
    const show = () => { disp.value = inp.value ? moment(inp.value, ISO).format(SHOW) : ''; };
    show();
    $(disp).daterangepicker({
      singleDatePicker: true, showDropdowns: true, autoApply: true, autoUpdateInput: false,
      startDate: inp.value ? moment(inp.value, ISO) : moment(), locale: { format: SHOW, firstDay: 1 },
    });
    $(disp).on('apply.daterangepicker', (ev, p) => {
      inp.value = p.startDate.format(ISO); show();
      inp.dispatchEvent(new Event('change', { bubbles: true }));
    });
    if (required) {
      inp.closest('form')?.addEventListener('submit', ev => {
        if (!inp.value) { ev.preventDefault(); disp.classList.add('is-invalid'); disp.focus(); }
      });
    }
  }

  document.querySelectorAll('.js-daterange').forEach(rangePicker);
  document.querySelectorAll('input[type="date"]:not([data-native])').forEach(singlePicker);
});

// ---------------------------------------------------------------- sidebar: Ctrl+B to collapse / open, remembered per browser
document.addEventListener('DOMContentLoaded', () => {
  const sb = document.querySelector('aside.sidebar');
  if (!sb) return;
  const btn = sb.querySelector('.sidebar-toggle');
  const sync = () => {
    const mini = sb.classList.contains('sidebar-mini');
    if (btn) {
      btn.dataset.hint = mini ? 'Open menu' : 'Collapse menu';
      btn.setAttribute('aria-label', btn.dataset.hint + ' (Ctrl+B)');
    }
    // remember only the user's choice, not Hope UI's automatic collapse on small screens
    if (!sb.classList.contains('on-resize')) { try { localStorage.setItem('vendhan.sidebarMini', mini ? '1' : '0'); } catch (e) {} }
  };
  new MutationObserver(sync).observe(sb, { attributes: true, attributeFilter: ['class'] });
  sync();
  document.addEventListener('keydown', ev => {
    if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && !ev.altKey && (ev.key === 'b' || ev.key === 'B')) {
      ev.preventDefault();
      sb.classList.remove('on-resize');
      sb.classList.toggle('sidebar-mini');
    }
  });
});
