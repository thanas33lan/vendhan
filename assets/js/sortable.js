/* Click-to-sort for every list table in the app.
   - Lists already come from the server newest first (descending); the first click on a column sorts it high→low / newest first,
     the next click flips it.
   - The choice is remembered per page + table (localStorage "vendhan.sort:<page>:<n>").
   - Skipped: entry forms (inputs in the rows), .line-table, [data-no-sort], printed documents, Quick Bill, tables with
     merged cells. A header with class "no-sort" (or empty, e.g. action buttons) is not sortable.
   - A cell can give its own sort value with data-sort="…" (e.g. ISO date). */
(function () {
  'use strict';
  const MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, oct: 10, nov: 11, dec: 12 };
  const store = {
    get(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} },
  };

  // -> [kind, value]  kind 0 = empty (always last), 1 = number/date, 2 = text
  function key(cell) {
    if (!cell) return [0, ''];
    let t = cell.textContent;
    const ago = cell.dataset.sort === undefined && cell.querySelector('.d-ago');   // "16-Nov-2026 · 12 days ago": the date counts
    if (ago) t = t.replace(ago.textContent, '');
    let s = (cell.dataset.sort !== undefined ? cell.dataset.sort : t).replace(/\s+/g, ' ').trim();
    if (s === '' || s === '—' || s === '-') return [0, ''];
    let m;
    if ((m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/)))                // 2026-11-16 [10:30]
      return [1, +(m[1] + m[2] + m[3] + (m[4] || '00') + (m[5] || '00'))];
    if ((m = s.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{2,4})(?:,?\s+(\d{1,2}):(\d{2})\s*([AP]M)?)?/i))) {   // 16-11-2026 [10:30 AM]
      let y = +m[3]; if (y < 100) y += 2000;
      let h = +(m[4] || 0); if (m[6]) h = (h % 12) + (/p/i.test(m[6]) ? 12 : 0);
      return [1, y * 1e8 + m[2] * 1e6 + m[1] * 1e4 + h * 100 + +(m[5] || 0)];
    }
    if ((m = s.match(/^(\d{1,2})[-\s]([A-Za-z]{3})[a-z]*,?[-\s](\d{4})(?:,?\s+(\d{1,2}):(\d{2})\s*([AP]M)?)?/i)) && MONTHS[m[2].toLowerCase()]) {   // 25-Aug-2026 [10:30 AM]
      let h = +(m[4] || 0); if (m[6]) h = (h % 12) + (/p/i.test(m[6]) ? 12 : 0);
      return [1, +m[3] * 1e8 + MONTHS[m[2].toLowerCase()] * 1e6 + +m[1] * 1e4 + h * 100 + +(m[5] || 0)];
    }
    const n = s.replace(/[₹,\s]|Rs\.?/g, '').replace(/%$/, '');
    if ((m = n.match(/^([-+]?\d+(?:\.\d+)?)(Dr|Cr)?$/i))) return [1, parseFloat(m[1]) * (/cr/i.test(m[2] || '') ? -1 : 1)];
    return [2, s.toLowerCase()];
  }

  function cmp(a, b) {
    if (a[0] === 0 || b[0] === 0) return 0;   // empties are handled by the caller
    if (a[0] !== b[0]) return a[0] - b[0];
    return a[0] === 1 ? a[1] - b[1] : a[1].localeCompare(b[1], 'en', { numeric: true });
  }

  function usable(table) {
    if (table.matches('[data-no-sort], .line-table') || table.closest('.doc-print, .modal, .qb, .no-sort, .d-print-block')) return false;
    if (!table.tHead || !table.tBodies.length) return false;
    const body = table.tBodies[0];
    if (body.rows.length < 2) return false;
    if (body.querySelector('input:not([type=hidden]), select, textarea, td[rowspan], th[rowspan]')) return false;
    const heads = table.tHead.rows[table.tHead.rows.length - 1].cells;
    if ([...heads].some(th => th.colSpan > 1)) return false;
    return [...body.rows].every(r => r.cells.length === heads.length);
  }

  function setup(table, n) {
    const body = table.tBodies[0];
    const heads = [...table.tHead.rows[table.tHead.rows.length - 1].cells];
    const skey = 'vendhan.sort:' + location.pathname + ':' + n;
    [...body.rows].forEach((r, i) => { r.dataset.sortOrig = i; });
    table.classList.add('table-sortable');

    function apply(col, dir, save) {
      const rows = [...body.rows];
      const keyed = rows.map(r => ({ r, k: key(r.cells[col]), i: +r.dataset.sortOrig }));
      keyed.sort((a, b) => {
        if (a.k[0] === 0 && b.k[0] === 0) return a.i - b.i;
        if (a.k[0] === 0) return 1;
        if (b.k[0] === 0) return -1;
        const c = cmp(a.k, b.k);
        return c ? (dir === 'asc' ? c : -c) : a.i - b.i;
      });
      const frag = document.createDocumentFragment();
      keyed.forEach(x => frag.appendChild(x.r));
      body.appendChild(frag);
      heads.forEach((th, i) => {
        th.classList.toggle('sort-asc', i === col && dir === 'asc');
        th.classList.toggle('sort-desc', i === col && dir === 'desc');
        if (th.classList.contains('sortable')) th.setAttribute('aria-sort', i === col ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
      });
      if (save) store.set(skey, { col, dir });
      table.dispatchEvent(new CustomEvent('rows:changed'));   // pager.js shows the right page again
    }

    heads.forEach((th, i) => {
      if (th.classList.contains('no-sort') || th.textContent.trim() === '') return;
      th.classList.add('sortable');
      th.tabIndex = 0;
      th.title = th.title || 'Click to sort';
      const go = () => {
        const dir = th.classList.contains('sort-desc') ? 'asc' : 'desc';   // first click: high→low / newest first
        apply(i, dir, true);
      };
      th.addEventListener('click', go);
      th.addEventListener('keydown', ev => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); go(); } });
    });

    const saved = store.get(skey);
    if (saved && heads[saved.col] && heads[saved.col].classList.contains('sortable')) apply(saved.col, saved.dir === 'asc' ? 'asc' : 'desc', false);
  }

  function init() {
    document.querySelectorAll('.content-inner table').forEach((t, n) => {
      if (t.dataset.sortReady || !usable(t)) return;
      t.dataset.sortReady = '1';
      setup(t, n);
    });
  }
  window.vendhanSortInit = init;   // re-run after live search swaps a table in
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
