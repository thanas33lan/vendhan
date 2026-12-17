/* Report toolkit (Reports menu pages): ApexCharts in the theme colours, and Excel · PDF · Image export for every chart
   and every report table, plus a quick row filter for tables.

   Charts:  <div class="rk-chart" id="x"></div> + rkChart('x', 'Title', apexOptions)   (includes/report_kit.php rk_chart())
   Tables:  <table data-export="Title"> — gets a toolbar (filter box, Excel, PDF, Image) above it automatically.
            Columns with class "no-export" (and the Action column) are left out of Excel / PDF.
   Export libraries (SheetJS, jsPDF + autoTable) load only when an export button is used. */
(function () {
  'use strict';
  const LIBS = {
    xlsx: 'https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js',
    jspdf: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js',
    autotable: 'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js',
  };
  const loaded = {};
  const load = k => loaded[k] ||= new Promise((res, rej) => {
    const s = document.createElement('script'); s.src = LIBS[k]; s.onload = res;
    s.onerror = () => { delete loaded[k]; rej(new Error('Could not load the export tool — check the internet connection.')); };
    document.head.appendChild(s);
  });
  const need = async (...ks) => { for (const k of ks) await load(k); };

  const META = window.RK_META || { company: '', period: '', report: document.title };
  const isDark = () => document.documentElement.classList.contains('dark');
  const css = (v, f) => (getComputedStyle(document.documentElement).getPropertyValue(v) || '').trim() || f;
  const slug = s => String(s).toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') || 'report';
  const fileName = (title, ext) => [META.company, title, META.period].filter(Boolean).map(slug).join('_') + '.' + ext;
  const rupee = n => '₹' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
  const short = n => { const a = Math.abs(n); return (a >= 1e7 ? (n / 1e7).toFixed(1) + ' Cr' : a >= 1e5 ? (n / 1e5).toFixed(1) + ' L' : a >= 1e3 ? (n / 1e3).toFixed(1) + 'k' : Math.round(n)); };
  const busy = async (btn, fn) => {
    btn = btn.closest('.dropdown')?.querySelector('.dropdown-toggle') || btn;   // spinner on the "Download as" button
    const html = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
    try { await fn(); } catch (e) { console.error(e); alertBox(e.message || 'Export failed'); } finally { btn.disabled = false; btn.innerHTML = html; }
  };
  function alertBox(msg) {
    const d = document.createElement('div');
    d.className = 'alert alert-danger position-fixed bottom-0 end-0 m-3 shadow'; d.style.zIndex = 2000; d.textContent = msg;
    document.body.appendChild(d); setTimeout(() => d.remove(), 5000);
  }
  function download(blobOrUrl, name) {
    const a = document.createElement('a');
    a.href = typeof blobOrUrl === 'string' ? blobOrUrl : URL.createObjectURL(blobOrUrl); a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    if (typeof blobOrUrl !== 'string') setTimeout(() => URL.revokeObjectURL(a.href), 5000);
  }
  // jsPDF's built-in fonts have no ₹ or Tamil: ₹ -> "Rs.", and text with other scripts makes the PDF use a picture instead
  const pdfText = s => String(s ?? '').replace(/₹\s?/g, 'Rs. ').replace(/[–—]/g, '-').replace(/[·]/g, '-');
  const latinOnly = s => !/[^\u0000-ɏ -⁯₹]/.test(s);

  async function newPdf(title, landscape) {
    await need('jspdf', 'autotable');
    const doc = new window.jspdf.jsPDF({ orientation: landscape ? 'landscape' : 'portrait', unit: 'pt', format: 'a4' });
    const w = doc.internal.pageSize.getWidth();
    doc.setFontSize(13); doc.setFont('helvetica', 'bold'); doc.text(pdfText(META.company || ''), 36, 34);
    doc.setFontSize(10); doc.setFont('helvetica', 'normal');
    doc.text(pdfText(title + (META.period ? '  -  ' + META.period : '')), 36, 50);
    doc.setTextColor(120); doc.setFontSize(8);
    doc.text('Generated ' + new Date().toLocaleString('en-IN'), w - 36, 34, { align: 'right' });
    doc.setTextColor(0);
    return doc;
  }
  function pdfPageNumbers(doc) {
    const n = doc.internal.getNumberOfPages(), w = doc.internal.pageSize.getWidth(), h = doc.internal.pageSize.getHeight();
    for (let i = 1; i <= n; i++) { doc.setPage(i); doc.setFontSize(8); doc.setTextColor(130); doc.text(`Page ${i} of ${n}`, w - 36, h - 18, { align: 'right' }); }
  }
  // put a (possibly tall) picture on as many PDF pages as it needs
  function pdfImage(doc, canvas, top) {
    const pw = doc.internal.pageSize.getWidth() - 72, ph = doc.internal.pageSize.getHeight() - 40;
    const scale = pw / canvas.width; let y = 0, first = true;
    while (y < canvas.height) {
      const avail = (first ? ph - top : ph - 40) / scale, h = Math.min(avail, canvas.height - y);
      const part = document.createElement('canvas'); part.width = canvas.width; part.height = h;
      part.getContext('2d').drawImage(canvas, 0, y, canvas.width, h, 0, 0, canvas.width, h);
      if (!first) doc.addPage();
      doc.addImage(part.toDataURL('image/jpeg', 0.92), 'JPEG', 36, first ? top : 36, pw, h * scale);   // JPEG keeps the PDF small
      y += h; first = false;
    }
  }

  /* ------------------------------------------------------------------ charts */
  const charts = {};
  function palette() {
    return [css('--brand', '#3a57e8'), '#22c55e', '#0ea5e9', '#f59e0b', '#a855f7', '#ef4444', '#14b8a6', '#64748b', '#ec4899', '#84cc16'];
  }
  function baseOptions(o) {
    const dark = isDark(), fore = dark ? '#aeb6cc' : '#4b5563', grid = dark ? 'rgba(255,255,255,.07)' : 'rgba(16,24,40,.08)';
    const money = o.money !== false;
    const base = {
      chart: { height: o.height || 320, background: 'transparent', foreColor: fore, toolbar: { show: false }, zoom: { enabled: false },
               fontFamily: 'inherit', animations: { enabled: true, speed: 450 } },
      theme: { mode: dark ? 'dark' : 'light' },
      colors: o.colors || palette(),
      grid: { borderColor: grid, strokeDashArray: 3 },
      dataLabels: { enabled: false },
      legend: { position: 'top', horizontalAlign: 'left', labels: { colors: fore } },
      tooltip: { theme: dark ? 'dark' : 'light', y: { formatter: v => money ? rupee(v) : Number(v).toLocaleString('en-IN') } },
      yaxis: { labels: { formatter: v => money ? '₹' + short(v) : Number(v).toLocaleString('en-IN', { maximumFractionDigits: 1 }) } },
      stroke: { width: 2, curve: 'smooth' },
      noData: { text: 'No data for this period', style: { color: fore } },
    };
    if (['donut', 'pie'].includes(o.chart?.type)) {
      delete base.yaxis; delete base.grid;
      base.legend = { position: 'bottom', labels: { colors: fore } };
      base.dataLabels = { enabled: true, formatter: v => v.toFixed(0) + '%' };
      base.plotOptions = { pie: { donut: { size: '62%', labels: { show: true, total: { show: true, label: 'Total', color: fore,
        formatter: w => (money ? rupee : n => n.toLocaleString('en-IN'))(w.globals.seriesTotals.reduce((a, b) => a + b, 0)) },
        value: { formatter: v => money ? rupee(v) : v } } } } };
    }
    return base;
  }
  const deepMerge = (a, b) => {
    for (const k in b) {
      if (b[k] === undefined) continue;
      if (b[k] && typeof b[k] === 'object' && !Array.isArray(b[k]) && typeof b[k] !== 'function' && a[k] && typeof a[k] === 'object' && !Array.isArray(a[k])) deepMerge(a[k], b[k]);
      else a[k] = b[k];
    }
    return a;
  };
  /** Draw a chart. opts = ApexCharts options (+ money:false for counts, height). */
  window.rkChart = function (id, title, opts) {
    const el = document.getElementById(id);
    if (!el || typeof ApexCharts === 'undefined') return null;
    const o = deepMerge(baseOptions(opts), opts);
    delete o.money;
    const ch = new ApexCharts(el, o);
    ch.render();
    charts[id] = { chart: ch, title, opts };
    return ch;
  };

  // chart as a PNG canvas: the SVG drawn on the card colour (labels stay readable in both themes)
  async function chartCanvas(id) {
    const el = document.getElementById(id), svg = el.querySelector('svg');
    if (!svg) throw new Error('Chart not ready yet');
    const r = svg.getBoundingClientRect(), scale = 2;
    const clone = svg.cloneNode(true);
    clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg'); clone.setAttribute('width', r.width); clone.setAttribute('height', r.height);
    // legend is HTML in some Apex versions (foreignObject) — keep it; fonts: use the page font
    clone.style.fontFamily = getComputedStyle(el).fontFamily;
    const data = new XMLSerializer().serializeToString(clone);
    const img = new Image();
    await new Promise((res, rej) => { img.onload = res; img.onerror = () => rej(new Error('Could not draw the chart')); img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(data); });
    const head = 46, cv = document.createElement('canvas');
    cv.width = r.width * scale; cv.height = (r.height + head) * scale;
    const g = cv.getContext('2d'); g.scale(scale, scale);
    g.fillStyle = isDark() ? css('--surface', '#131a2d') : '#ffffff'; g.fillRect(0, 0, r.width, r.height + head);
    g.fillStyle = isDark() ? '#eef1f8' : '#111827'; g.font = '600 15px system-ui, sans-serif'; g.fillText(charts[id]?.title || '', 12, 22);
    g.fillStyle = isDark() ? '#8790a8' : '#6b7280'; g.font = '12px system-ui, sans-serif'; g.fillText([META.company, META.period].filter(Boolean).join(' · '), 12, 39);
    g.drawImage(img, 0, head, r.width, r.height);
    return cv;
  }
  // the chart's numbers as rows: [category, series1, series2 …]
  function chartRows(id) {
    const c = charts[id], w = c.chart.w, o = c.opts;
    if (['donut', 'pie'].includes(o.chart?.type)) {
      return [['Name', o.valueLabel || 'Value'], ...w.globals.labels.map((l, i) => [l, Number(w.globals.series[i]) || 0])];
    }
    const cats = (o.xaxis && o.xaxis.categories) || w.globals.categoryLabels || w.globals.labels || [];
    const series = o.series || [];
    return [['', ...series.map(s => s.name)], ...cats.map((cat, i) => [Array.isArray(cat) ? cat.join(' ') : cat, ...series.map(s => {
      const v = s.data[i]; return Number(v && typeof v === 'object' ? v.y : v) || 0;
    })])];
  }
  async function chartExport(id, kind, btn) {
    const title = charts[id]?.title || 'chart';
    if (kind === 'image') return download((await chartCanvas(id)).toDataURL('image/png'), fileName(title, 'png'));
    if (kind === 'excel') {
      await need('xlsx');
      const ws = XLSX.utils.aoa_to_sheet(chartRows(id)), wb = XLSX.utils.book_new();
      ws['!cols'] = chartRows(id)[0].map((_, i) => ({ wch: i ? 14 : 28 }));
      XLSX.utils.book_append_sheet(wb, ws, title.slice(0, 31).replace(/[\\/?*[\]:]/g, ' '));
      return XLSX.writeFile(wb, fileName(title, 'xlsx'));
    }
    if (kind === 'pdf') {
      const doc = await newPdf(title, true), cv = await chartCanvas(id);
      pdfImage(doc, cv, 64);
      const rows = chartRows(id);
      if (rows.length > 1 && rows.every(r => r.every(c => latinOnly(String(c))))) {
        doc.addPage();
        doc.autoTable({ head: [rows[0].map(pdfText)], body: rows.slice(1).map(r => r.map((c, i) => i && typeof c === 'number' ? c.toLocaleString('en-IN', { maximumFractionDigits: 2 }) : pdfText(c))),
          startY: 40, styles: { fontSize: 8 }, headStyles: { fillColor: hexRgb(css('--brand', '#3a57e8')) },
          columnStyles: Object.fromEntries(rows[0].map((_, i) => [i, { halign: i ? 'right' : 'left' }])) });
      }
      pdfPageNumbers(doc);
      return doc.save(fileName(title, 'pdf'));
    }
  }
  const hexRgb = h => { const m = /^#?([\da-f]{2})([\da-f]{2})([\da-f]{2})/i.exec(h); return m ? [1, 2, 3].map(i => parseInt(m[i], 16)) : [58, 87, 232]; };

  /* ------------------------------------------------------------------ tables */
  // visible rows / columns of a report table as text, numbers as numbers (for Excel)
  function tableData(t, forExcel) {
    const headRow = t.tHead ? t.tHead.rows[t.tHead.rows.length - 1] : t.rows[0];
    const cells = [...headRow.cells];
    const keep = cells.map((c, i) => !(c.classList.contains('no-export') || c.classList.contains('pg-col-off') || /^actions?$/i.test(c.textContent.trim()) || (i === cells.length - 1 && t.classList.contains('sticky-actions') && c.textContent.trim() === '')));
    const isNum = cells.map(c => c.classList.contains('num') || c.classList.contains('text-end'));
    const plain = c => { if (!c.querySelector('.d-ago')) return c.innerText || c.textContent; const k = c.cloneNode(true); k.querySelectorAll('.d-ago').forEach(x => x.remove()); return k.textContent; };   // "12 days ago" stays out of the files
    const txt = c => plain(c).replace(/\s+/g, ' ').trim();
    const val = (c, i) => {
      const s = txt(c);
      if (!forExcel || !isNum[i]) return s;
      const n = s.replace(/[₹,\s]|Dr$|Cr$/g, '');
      return /^-?\d+(\.\d+)?$/.test(n) ? (/Cr$/.test(s) ? -1 : 1) * parseFloat(n) : s;
    };
    const pick = row => [...row.cells].filter((_, i) => keep[i] !== false).map((c, j) => val(c, [...row.cells].indexOf(c)));
    const head = cells.filter((_, i) => keep[i]).map(txt);
    const body = [...t.tBodies].flatMap(b => [...b.rows]).filter(r => !r.dataset.rkHide && !r.classList.contains('rk-empty') && r.cells.length > 1)
      .map(r => r.cells.length === cells.length ? pick(r) : [txt(r.cells[0])]);
    const foot = t.tFoot ? [...t.tFoot.rows].map(r => {
      // footer cells can span columns: spread them out so the totals sit under their columns
      const out = []; [...r.cells].forEach(c => { out.push(val(c, out.length)); for (let k = 1; k < c.colSpan; k++) out.push(''); });
      return out.filter((_, i) => keep[i] !== false);
    }) : [];
    return { head, body, foot, numCols: cells.filter((_, i) => keep[i]).map((c, j) => isNum[cells.indexOf(c)]) };
  }
  async function tableExport(t, kind) {
    const title = t.dataset.export || 'table';
    if (kind === 'excel') {
      await need('xlsx');
      const d = tableData(t, true), aoa = [d.head, ...d.body, ...d.foot];
      const ws = XLSX.utils.aoa_to_sheet(aoa), wb = XLSX.utils.book_new();
      ws['!cols'] = d.head.map((h, i) => ({ wch: Math.min(48, Math.max(10, h.length + 2, ...aoa.slice(1, 200).map(r => String(r[i] ?? '').length + 1))) }));
      XLSX.utils.book_append_sheet(wb, ws, title.slice(0, 31).replace(/[\\/?*[\]:]/g, ' '));
      return XLSX.writeFile(wb, fileName(title, 'xlsx'));
    }
    if (kind === 'pdf') {
      const d = tableData(t, false), wide = d.head.length > 6;
      const doc = await newPdf(title, wide);
      if ([d.head, ...d.body, ...d.foot].every(r => r.every(c => latinOnly(String(c))))) {
        doc.autoTable({ head: [d.head.map(pdfText)], body: d.body.map(r => r.map(pdfText)), foot: d.foot.map(r => r.map(pdfText)),
          startY: 64, styles: { fontSize: 7.5, cellPadding: 3 }, headStyles: { fillColor: hexRgb(css('--brand', '#3a57e8')) },
          footStyles: { fillColor: [241, 244, 249], textColor: 20, fontStyle: 'bold' }, showFoot: 'lastPage',
          columnStyles: Object.fromEntries(d.numCols.map((n, i) => [i, { halign: n ? 'right' : 'left' }])) });
      } else {
        pdfImage(doc, await tableCanvas(t), 64);   // Tamil or other scripts: the PDF carries a picture of the table
      }
      pdfPageNumbers(doc);
      return doc.save(fileName(title, 'pdf'));
    }
    if (kind === 'image') return download((await tableCanvas(t)).toDataURL('image/png'), fileName(title, 'png'));
  }
  // picture of the whole table (every row, not just the scrolled part), drawn on a canvas: title, header in the
  // theme colour, striped rows, numbers right-aligned, totals in bold. No action column. Any script (Tamil) works.
  async function tableCanvas(t) {
    const d = tableData(t, false), dark = isDark(), S = 2, FONT = getComputedStyle(document.body).fontFamily || 'system-ui, sans-serif';
    const rows = [...d.body, ...d.foot], nFoot = d.foot.length;
    const g0 = document.createElement('canvas').getContext('2d');
    const w = (s, bold) => { g0.font = `${bold ? '600 ' : ''}13px ${FONT}`; return g0.measureText(String(s)).width; };
    const cols = d.head.map((h, i) => Math.min(340, Math.max(w(h, true), ...rows.map((r, k) => w(r[i] ?? '', k >= d.body.length))) + 20));
    const W = Math.max(cols.reduce((a, b) => a + b, 0) + 32, 420), RH = 26, top = 62;
    const H = top + RH * (rows.length + 1) + 24;
    if (H * S > 32000) throw new Error('Too many rows for one picture — use the filter, or download Excel / PDF.');
    const cv = document.createElement('canvas'); cv.width = W * S; cv.height = H * S;
    const g = cv.getContext('2d'); g.scale(S, S); g.textBaseline = 'middle';
    const C = dark ? { bg: css('--surface', '#131a2d'), ink: '#e5e9f4', mute: '#8790a8', stripe: 'rgba(255,255,255,.035)', line: 'rgba(255,255,255,.08)', foot: 'rgba(255,255,255,.06)' }
                   : { bg: '#ffffff', ink: '#111827', mute: '#6b7280', stripe: '#f7f8fb', line: '#e5e7eb', foot: '#eef1f6' };
    g.fillStyle = C.bg; g.fillRect(0, 0, W, H);
    g.fillStyle = C.ink; g.font = `600 16px ${FONT}`; g.fillText(t.dataset.export || '', 16, 22);
    g.fillStyle = C.mute; g.font = `12px ${FONT}`; g.fillText([META.company, META.period].filter(Boolean).join(' · '), 16, 42);
    const fit = (s, max) => { s = String(s ?? ''); if (g.measureText(s).width <= max) return s; while (s.length > 1 && g.measureText(s + '…').width > max) s = s.slice(0, -1); return s + '…'; };
    const drawRow = (cells, y, bold, color) => {
      let x = 16; g.font = `${bold ? '600 ' : ''}13px ${FONT}`; g.fillStyle = color;
      cells.forEach((c, i) => { const right = d.numCols[i]; g.textAlign = right ? 'right' : 'left'; g.fillText(fit(c, cols[i] - 16), right ? x + cols[i] - 8 : x + 8, y + RH / 2); x += cols[i]; });
      g.textAlign = 'left';
    };
    let y = top;
    g.fillStyle = css('--brand', '#3a57e8'); g.fillRect(16, y, W - 32, RH); drawRow(d.head, y, true, '#ffffff'); y += RH;
    rows.forEach((r, k) => {
      const isFoot = k >= rows.length - nFoot;
      if (isFoot) { g.fillStyle = C.foot; g.fillRect(16, y, W - 32, RH); } else if (k % 2) { g.fillStyle = C.stripe; g.fillRect(16, y, W - 32, RH); }
      g.fillStyle = C.line; g.fillRect(16, y + RH - 1, W - 32, 1);
      drawRow(r, y, isFoot, C.ink); y += RH;
    });
    return cv;
  }

  // toolbar above every table[data-export]: quick filter + Excel / PDF / Image
  function tableTools(t) {
    if (t.dataset.rkTools) return; t.dataset.rkTools = '1';
    const anchor = t.closest('.table-responsive') || t;
    const dtTop = t.dataset.pagerReady && anchor.previousElementSibling && anchor.previousElementSibling.classList.contains('dt-top') ? anchor.previousElementSibling : null;
    if (dtTop) {   // paged table (pager.js): its toolbar already has search; add only the Download menu to it
      const dl = document.createElement('div');
      dl.className = 'dropdown rk-dl';
      dl.innerHTML = `<button type="button" class="dt-btn dt-btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download"></i><span>Download</span></button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><button type="button" class="dropdown-item" data-k="excel"><i class="bi bi-file-earmark-excel text-success me-2"></i>Excel (.xlsx)</button></li>
          <li><button type="button" class="dropdown-item" data-k="pdf"><i class="bi bi-file-earmark-pdf text-danger me-2"></i>PDF</button></li>
          <li><button type="button" class="dropdown-item" data-k="image"><i class="bi bi-image text-primary me-2"></i>Image (PNG)</button></li></ul>`;
      dtTop.querySelector('.dt-slot').appendChild(dl);
      dl.querySelectorAll('[data-k]').forEach(b => b.addEventListener('click', () => busy(b, () => tableExport(t, b.dataset.k))));
      return;
    }
    const bar = document.createElement('div');
    bar.className = 'rk-tools d-flex flex-wrap align-items-center gap-2 px-2 py-2 d-print-none';
    bar.innerHTML = `<div class="input-group input-group-sm rk-filter"><span class="input-group-text"><i class="bi bi-funnel"></i></span>
        <input type="search" class="form-control" placeholder="Filter rows…" aria-label="Filter rows"></div>
      <span class="small text-muted rk-count"></span>
      <div class="dropdown rk-dl ms-auto"><button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download"></i> Download as</button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><button type="button" class="dropdown-item" data-k="excel"><i class="bi bi-file-earmark-excel text-success me-2"></i>Excel (.xlsx)</button></li>
          <li><button type="button" class="dropdown-item" data-k="pdf"><i class="bi bi-file-earmark-pdf text-danger me-2"></i>PDF</button></li>
          <li><button type="button" class="dropdown-item" data-k="image"><i class="bi bi-image text-primary me-2"></i>Image (PNG)</button></li></ul></div>`;
    anchor.parentNode.insertBefore(bar, anchor);
    const rows = () => [...t.tBodies].flatMap(b => [...b.rows]).filter(r => r.cells.length > 1);
    const count = bar.querySelector('.rk-count');
    const upd = () => { const all = rows(), vis = all.filter(r => !r.dataset.rkHide); count.textContent = all.length ? (vis.length === all.length ? `${all.length} rows` : `${vis.length} of ${all.length} rows`) : ''; };
    bar.querySelector('input').addEventListener('input', e => {
      const q = e.target.value.trim().toLowerCase();
      // rows that do not match are marked; pager.js hides them and pages the rest (Excel / PDF take every match)
      rows().forEach(r => { if (!q || r.textContent.toLowerCase().includes(q)) delete r.dataset.rkHide; else r.dataset.rkHide = '1'; });
      if (!t.dataset.pagerReady) rows().forEach(r => { r.style.display = r.dataset.rkHide ? 'none' : ''; });
      t.dispatchEvent(new CustomEvent('rows:changed', { detail: { reset: true } }));
      upd();
    });
    bar.querySelectorAll('[data-k]').forEach(b => b.addEventListener('click', () => busy(b, () => tableExport(t, b.dataset.k))));
    upd();
  }

  document.addEventListener('click', e => {
    const b = e.target.closest('[data-rk-chart]');
    if (b) busy(b, () => chartExport(b.dataset.rkChart, b.dataset.k));
  });
  document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('table[data-export]').forEach(tableTools));
  window.rkTableTools = tableTools;
  window.rkRupee = rupee;
})();
