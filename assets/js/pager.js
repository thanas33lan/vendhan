/* Data tables: every list table in the app gets one slim toolbar and paging.
     top    — Show [10 ▾] rows · quick search · Columns ▾ (show / hide) · Density (compact / comfortable) · Download ▾ (reports)
     bottom — "1–10 of 57" · page buttons
   10 rows a page by default; rows-per-page and density are remembered per browser, hidden columns per page + table.
   - Tables: same as click-to-sort. Skipped: entry forms (inputs in the rows), .line-table, [data-no-pager], printed
     documents, modals, Quick Bill, several <tbody>, grouped tables (a row with a merged cell), and small tables
     (10 rows or fewer) that are not report tables — unless the table asks for it with data-pager (same look on every tab).
   - The quick search is left out when the page has a live search box of its own (Stock list, Customers).
   - Sorting (sortable.js) fires "rows:changed"; filtered-out rows carry data-rk-hide so Excel / PDF (reports.js)
     export every match across all pages. Hidden columns are left out of the export too.
   - Printing shows every matching row, not only the current page. */
(function () {
  'use strict';
  const SIZES = [10, 25, 50, 100, 0];   // 0 = all
  const store = {
    get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} },
  };
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

  function usable(t) {
    if (t.matches('[data-no-pager], .line-table') || t.closest('.doc-print, .modal, .qb, .d-print-block, [data-no-pager]')) return false;
    if (!t.tHead || !t.tBodies.length || t.tBodies.length > 1) return false;
    const body = t.tBodies[0];
    if (body.querySelector('input:not([type=hidden]), select, textarea, td[rowspan], th[rowspan], tr.collapse')) return false;
    if (body.rows.length > 1 && [...body.rows].some(r => [...r.cells].some(c => c.colSpan > 1))) return false;
    if (t.tHead.rows.length > 1) return false;
    return body.rows.length > SIZES[0] || t.hasAttribute('data-export') || t.hasAttribute('data-pager');   // data-pager: always, even small
  }

  function setup(t, n) {
    const body = t.tBodies[0];
    const heads = [...t.tHead.rows[0].cells];
    const anchor = t.closest('.table-responsive') || t;
    const ownSearch = !!document.querySelector('.content-inner form[data-live-search] input[name=q]');   // the page already searches as you type
    const colKey = 'vendhan.cols:' + location.pathname + ':' + n;
    // columns that can be hidden: named ones, except the first (the row's name / number)
    const cols = heads.map((th, i) => ({ i, label: th.textContent.replace(/\s+/g, ' ').trim() }))
      .filter(c => c.i > 0 && c.label && !/^actions?$/i.test(c.label));

    const top = document.createElement('div');
    top.className = 'dt-top d-print-none';
    top.innerHTML = `
      <label class="dt-size">Show <select class="form-select form-select-sm" aria-label="Rows per page">${SIZES.map(s => `<option value="${s}">${s || 'All'}</option>`).join('')}</select> rows</label>
      <div class="dt-right">
        ${ownSearch ? '' : `<div class="dt-search"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" placeholder="Search in table…" aria-label="Search in table"></div>`}
        ${cols.length > 1 ? `<div class="dropdown"><button type="button" class="dt-btn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Show / hide columns"><i class="bi bi-layout-three-columns"></i><span>Columns</span></button>
          <div class="dropdown-menu dropdown-menu-end dt-cols">${cols.map(c => `<label class="dropdown-item"><input type="checkbox" class="form-check-input" data-col="${c.i}" checked> ${esc(c.label)}</label>`).join('')}
            <div class="dropdown-divider"></div><button type="button" class="dropdown-item small text-primary" data-cols-all><i class="bi bi-arrow-counterclockwise me-1"></i>Show all columns</button></div></div>` : ''}
        <button type="button" class="dt-btn dt-density" title="Compact / comfortable rows" aria-pressed="false"><i class="bi bi-arrows-collapse"></i><span>Compact</span></button>
        <span class="dt-slot"></span>
      </div>`;
    const bottom = document.createElement('div');
    bottom.className = 'dt-bottom d-print-none';
    bottom.innerHTML = `<span class="dt-info"></span><nav aria-label="Pages"><ul class="pagination pagination-sm mb-0 dt-pages"></ul></nav>`;
    anchor.parentNode.insertBefore(top, anchor);
    anchor.parentNode.insertBefore(bottom, anchor.nextSibling);
    t.classList.add('dt-table');

    const sel = top.querySelector('select'), info = bottom.querySelector('.dt-info'), pages = bottom.querySelector('.dt-pages');
    let size = store.get('vendhan.pageSize', 10); if (!SIZES.includes(size)) size = 10;
    let page = 1;
    sel.value = String(size);

    function render() {
      const rows = [...body.rows];
      const shown = rows.filter(r => !r.dataset.rkHide);
      const cnt = shown.length, total = rows.length, last = size ? Math.max(1, Math.ceil(cnt / size)) : 1;
      page = Math.min(Math.max(1, page), last);
      const from = size ? (page - 1) * size : 0, to = size ? Math.min(cnt, from + size) : cnt;
      rows.forEach(r => { r.classList.toggle('pg-filtered', !!r.dataset.rkHide); r.classList.remove('pg-off'); });
      shown.forEach((r, i) => { if (i < from || i >= to) r.classList.add('pg-off'); });
      const empty = total === 1 && body.rows[0].cells.length === 1;   // "nothing here" row
      info.innerHTML = empty ? '' : cnt ? `Showing <b>${from + 1}–${to}</b> of <b>${cnt}</b>${cnt !== total ? ` <span class="text-muted">(filtered from ${total})</span>` : ''}` : 'No matching rows';
      bottom.classList.toggle('d-none', empty || (total <= SIZES[0] && cnt === total));
      const btn = (p, label, dis, act, title) => `<li class="page-item${dis ? ' disabled' : ''}${act ? ' active' : ''}"><button type="button" class="page-link" data-p="${p}"${title ? ` title="${title}" aria-label="${title}"` : ''}${act ? ' aria-current="page"' : ''}>${label}</button></li>`;
      let h = '';
      if (last > 1) {
        h += btn(page - 1, '<i class="bi bi-chevron-left"></i>', page === 1, false, 'Previous page');
        let prev = 0;
        [...new Set([1, last, page - 1, page, page + 1])].filter(p => p >= 1 && p <= last).sort((a, b) => a - b).forEach(p => {
          if (p - prev > 1) h += '<li class="page-item disabled"><span class="page-link">…</span></li>';
          h += btn(p, p, false, p === page); prev = p;
        });
        h += btn(page + 1, '<i class="bi bi-chevron-right"></i>', page === last, false, 'Next page');
      }
      pages.innerHTML = h;
    }

    // rows per page
    sel.addEventListener('change', () => { size = parseInt(sel.value, 10) || 0; store.set('vendhan.pageSize', size); page = 1; render(); });
    pages.addEventListener('click', e => {
      const b = e.target.closest('[data-p]');
      if (!b || b.closest('.disabled')) return;
      page = parseInt(b.dataset.p, 10); render();
      if (top.getBoundingClientRect().top < 0) top.scrollIntoView({ block: 'start', behavior: 'smooth' });
    });
    t.addEventListener('rows:changed', e => { if (e.detail && e.detail.reset) page = 1; render(); });

    // quick search over the rows already on the page
    const q = top.querySelector('.dt-search input');
    if (q) q.addEventListener('input', () => {
      const s = q.value.trim().toLowerCase();
      [...body.rows].forEach(r => { if (!s || r.textContent.toLowerCase().includes(s)) delete r.dataset.rkHide; else r.dataset.rkHide = '1'; });
      page = 1; render();
    });

    // show / hide columns
    const applyCols = hidden => {
      [...t.rows].forEach(r => { if (r.cells.length === heads.length) [...r.cells].forEach((c, i) => c.classList.toggle('pg-col-off', hidden.includes(i))); });
      top.querySelectorAll('[data-col]').forEach(cb => { cb.checked = !hidden.includes(+cb.dataset.col); });
      const btnC = top.querySelector('[data-bs-toggle=dropdown] span');
      if (btnC) btnC.textContent = hidden.length ? `Columns (${hidden.length} hidden)` : 'Columns';
    };
    let hidden = store.get(colKey, []).filter(i => cols.some(c => c.i === i));
    applyCols(hidden);
    top.querySelectorAll('[data-col]').forEach(cb => cb.addEventListener('change', () => {
      const i = +cb.dataset.col;
      hidden = cb.checked ? hidden.filter(x => x !== i) : [...hidden, i];
      if (hidden.length >= cols.length) { hidden = hidden.filter(x => x !== i); cb.checked = true; }   // keep one column
      store.set(colKey, hidden); applyCols(hidden);
    }));
    const all = top.querySelector('[data-cols-all]');
    if (all) all.addEventListener('click', () => { hidden = []; store.set(colKey, hidden); applyCols(hidden); });

    // density
    const dBtn = top.querySelector('.dt-density');
    const applyDensity = on => {
      t.classList.toggle('dt-compact', on);
      dBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      dBtn.classList.toggle('on', on);
      dBtn.querySelector('i').className = 'bi ' + (on ? 'bi-arrows-expand' : 'bi-arrows-collapse');
      dBtn.querySelector('span').textContent = on ? 'Comfortable' : 'Compact';
    };
    applyDensity(store.get('vendhan.dense', false));
    dBtn.addEventListener('click', () => { const on = !t.classList.contains('dt-compact'); store.set('vendhan.dense', on); applyDensity(on); });

    render();
  }

  function init() {
    document.querySelectorAll('.content-inner table').forEach((t, n) => {
      if (t.dataset.pagerReady || !usable(t)) return;
      t.dataset.pagerReady = '1';
      setup(t, n);
    });
  }
  window.vendhanPagerInit = init;   // re-run after live search swaps a table in
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
