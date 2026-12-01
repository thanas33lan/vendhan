/* Top-bar "Exports" panel.
   - Big files (auditor bills PDF, all-GST-files ZIP) are made on the server a few parts per request
     (admin/api/exports.php) with a progress bar; when ready they download by themselves. They carry on after you move
     to another page.
   - Every other download link in the app (…&dl=1, Excel files, GSTR files) is fetched here with a progress bar too and
     then saved; "Download again" keeps working while the page is open.
   - A finished server export can be shared with the auditor as a secret link (share.php, valid 7 days). */
(function () {
  const nav = document.getElementById('expNav'), list = document.getElementById('expList'), btn = document.getElementById('expBtn');
  if (!nav || !window.EXPORTS_URL) return;
  const dot = nav.querySelector('.exp-dot');
  let jobs = [], shares = [], localN = 0;
  const running = new Set();   // server job ids this page is working on

  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const mb = n => (n / 1048576).toFixed(n < 104858 ? 2 : 1) + ' MB';
  const dlUrl = id => EXPORTS_URL + '?a=download&id=' + encodeURIComponent(id);
  async function api(a, data) {
    const opt = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
    let url = EXPORTS_URL + '?a=' + a;
    if (data) {
      const fd = new FormData(); fd.append('a', a); fd.append('_csrf', CSRF);
      Object.entries(data).forEach(([k, v]) => fd.append(k, v));
      Object.assign(opt, { method: 'POST', body: fd }); url = EXPORTS_URL;
    }
    const r = await fetch(url, opt);
    const j = await r.json().catch(() => ({ ok: false, error: 'The server did not answer (' + r.status + ').' }));
    if (!j.ok) throw new Error(j.error || 'Failed');
    return j;
  }

  /* ---------------------------------------------------------------- drawing */
  function line(j) {
    let bar, text, pct = 0;
    const striped = '<div class="progress-bar progress-bar-striped progress-bar-animated" style="width:';
    if (j.status === 'ready') {
      bar = '<div class="progress-bar bg-success" style="width:100%"></div>';
      text = (j.downloaded ? 'Download started' : 'Ready') + ' · <a href="#" class="js-exp-dl" data-id="' + esc(j.id) + '">' + (j.downloaded ? 'Download again' : 'Download') + '</a>'
           + (j.size ? ' <span class="text-muted">(' + mb(j.size) + ')</span>' : '')
           + (j.local ? '' : '<br><a href="#" class="js-exp-share" data-id="' + esc(j.id) + '"><i class="bi bi-link-45deg"></i> Share a link with the auditor</a>');
    } else if (j.status === 'error') {
      bar = '<div class="progress-bar bg-danger" style="width:100%"></div>';
      text = '<span class="text-danger">' + esc(j.error || 'Failed') + '</span>'
           + (j.url ? ' · <a href="' + esc(j.url) + '" data-no-export target="_blank" rel="noopener">Open it here</a>' : '');
    } else if (j.local) {
      pct = j.length ? Math.round(100 * j.received / j.length) : 0;
      bar = striped + (j.received ? Math.max(pct, 3) : 100) + '%"></div>';
      text = !j.received ? 'Preparing the file…' : 'Downloading <b>' + mb(j.received) + '</b>' + (j.length ? ' of ' + mb(j.length) + ' <span class="text-muted">· ' + pct + '%</span>' : '');
    } else {
      pct = Math.round(100 * j.done / j.total);
      bar = striped + Math.max(pct, 3) + '%"></div>';
      text = j.kind === 'gst_bills'
        ? (j.done === 0 ? 'Making the register page…' : j.done >= j.total ? 'Joining ' + j.bills + ' bills into one PDF…'
           : 'Bills done: <b>' + j.bills_done + '</b> of ' + j.bills + ' <span class="text-muted">· ' + pct + '%</span>')
        : 'Done <b>' + j.done + '</b> of ' + j.total + ' <span class="text-muted">· ' + pct + '% · ' + esc(j.doing) + '</span>';
    }
    return '<div class="exp-item"><div class="d-flex align-items-center gap-2"><i class="bi ' + (/\.csv$/i.test(j.name || '') ? 'bi-file-earmark-excel text-success' : /\.zip$/i.test(j.name || '') || j.kind === 'gst_zip' ? 'bi-file-earmark-zip text-primary' : 'bi-file-earmark-pdf text-danger') + '"></i>'
      + '<b class="flex-grow-1 text-truncate" title="' + esc(j.title) + '">' + esc(j.title) + '</b>'
      + '<button type="button" class="btn-close btn-sm js-exp-del" data-id="' + esc(j.id) + '" title="' + (j.status === 'running' ? 'Stop and remove' : 'Remove') + '"></button></div>'
      + '<div class="progress" role="progressbar" aria-valuenow="' + pct + '" aria-valuemax="100">' + bar + '</div>'
      + '<div class="small">' + text + '</div></div>';
  }
  function shareLine(s) {
    return '<div class="exp-item"><div class="d-flex align-items-center gap-2"><i class="bi bi-link-45deg text-primary"></i>'
      + '<b class="flex-grow-1 text-truncate">' + esc(s.title) + '</b>'
      + '<button type="button" class="btn btn-sm btn-link text-danger p-0 js-exp-unshare" data-hash="' + esc(s.hash) + '" title="The link stops working at once">Stop</button></div>'
      + '<div class="input-group input-group-sm my-1"><input class="form-control" readonly value="' + esc(s.url) + '" aria-label="Link for the auditor">'
      + '<button class="btn btn-outline-primary js-exp-copy" type="button" data-url="' + esc(s.url) + '"><i class="bi bi-clipboard"></i> Copy</button></div>'
      + '<div class="small text-muted">Anyone with this link can download it · valid till ' + esc(s.expires) + ' · opened ' + s.downloads + '×</div></div>';
  }
  function render() {
    const any = jobs.length || shares.length;
    nav.classList.toggle('d-none', !any);
    list.innerHTML = (jobs.map(line).join('') || (shares.length ? '' : '<div class="exp-item small text-muted">No exports.</div>'))
      + (shares.length ? '<div class="px-3 pt-2 pb-1 small fw-semibold text-muted border-top">Shared links</div>' + shares.map(shareLine).join('') : '');
    const run = jobs.some(j => j.status === 'running');
    dot.classList.toggle('d-none', !any);
    dot.classList.toggle('run', run);
    btn.title = run ? 'Exports — working…' : 'Exports';
  }
  function put(j) {
    const i = jobs.findIndex(x => x.id === j.id);
    if (i < 0) jobs.unshift(j); else jobs[i] = Object.assign(jobs[i], j);
    render();
  }
  const open = () => { nav.classList.remove('d-none'); bootstrap.Dropdown.getOrCreateInstance(btn).show(); };
  function save(href, name) {
    const a = document.createElement('a');
    a.href = href; a.download = name || ''; a.hidden = true; a.dataset.noExport = '';
    list.appendChild(a); a.click(); a.remove();   // clicked inside the panel, so the open panel stays open
  }
  function download(id) {
    const j = jobs.find(x => x.id === id);
    if (!j) return;
    save(j.local ? j.blobUrl : dlUrl(id), j.local ? j.name : '');
    j.downloaded = true; render();
  }

  /* ---------------------------------------------------------------- server jobs */
  async function work(id) {
    if (running.has(id)) return;
    running.add(id);
    try {
      for (;;) {
        const before = jobs.find(x => x.id === id);
        if (!before) return;   // removed meanwhile
        const prevDone = before.done;
        const { job } = await api('step', { id });
        if (!jobs.find(x => x.id === id)) return;
        put(job);
        if (job.status === 'ready' && !job.downloaded) { download(id); return; }
        if (job.status !== 'running') return;
        // another tab holds the job: progress did not move, so wait a little longer
        await new Promise(r => setTimeout(r, job.done === prevDone ? 1500 : 150));
      }
    } catch (e) {
      const j = jobs.find(x => x.id === id);
      if (j) { j.status = 'error'; j.error = e.message; render(); }
    } finally { running.delete(id); }
  }

  /* ---------------------------------------------------------------- any other download link */
  async function fetchDownload(url, title) {
    const j = { id: 'local' + (++localN), local: true, title, url, status: 'running', received: 0, length: 0 };
    jobs.unshift(j); render();
    setTimeout(open, 0);   // after Bootstrap's own "click outside closes the panel" for this click
    try {
      const r = await fetch(url, { credentials: 'same-origin' });
      const type = r.headers.get('Content-Type') || '';
      if (!r.ok || type.startsWith('text/html')) throw new Error(r.status === 403 ? 'Not allowed.' : 'Could not make the file.');
      const cd = r.headers.get('Content-Disposition') || '';
      j.name = decodeURIComponent((cd.match(/filename\*=UTF-8''([^;]+)/i) || [])[1] || '') || (cd.match(/filename="?([^";]+)"?/i) || [])[1] || 'download';
      j.title = j.name; j.length = +r.headers.get('Content-Length') || 0;
      const chunks = [], reader = r.body.getReader();
      let last = 0;
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        if (!jobs.includes(j)) { reader.cancel(); return; }   // removed while downloading
        chunks.push(value); j.received += value.length;
        if (performance.now() - last > 120) { last = performance.now(); render(); }
      }
      j.blobUrl = URL.createObjectURL(new Blob(chunks, { type: type || 'application/octet-stream' }));
      j.size = j.received; j.status = 'ready';
      download(j.id);
    } catch (e) {
      j.status = 'error'; j.error = e.message || 'Download failed.'; render();
    }
  }
  // links that download a file: "&dl=…" (bill / statement PDFs, GSTR files), the GST Excel files, the import sample,
  // or an <a download>. Viewing links (open a PDF in a tab) are left alone; data-no-export opts a link out.
  const DOWNLOAD = /[?&]dl=[^&]|gst_export\.php\?[^#]*what=(sales|purchase|hsn)_csv|items\/import\.php\?sample=1/;
  document.addEventListener('click', e => {
    if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    const a = e.target.closest('a[href]');
    if (!a || a.closest('#expNav') || a.hasAttribute('data-no-export')) return;
    const u = new URL(a.href, location.href);
    if (u.origin !== location.origin || !(a.hasAttribute('download') || DOWNLOAD.test(u.pathname + u.search))) return;
    e.preventDefault();
    fetchDownload(u.href, (a.textContent || '').trim().replace(/\s+/g, ' ') || 'Download');
  });

  /* ---------------------------------------------------------------- panel buttons */
  list.addEventListener('click', async e => {
    const t = e.target.closest('.js-exp-del, .js-exp-dl, .js-exp-share, .js-exp-copy, .js-exp-unshare');
    if (!t) return;
    e.preventDefault();
    if (t.matches('.js-exp-dl')) return download(t.dataset.id);
    if (t.matches('.js-exp-copy')) {
      try { await navigator.clipboard.writeText(t.dataset.url); } catch { t.previousElementSibling.select(); document.execCommand('copy'); }
      t.innerHTML = '<i class="bi bi-check2"></i> Copied'; setTimeout(() => { t.innerHTML = '<i class="bi bi-clipboard"></i> Copy'; }, 1500);
      return;
    }
    if (t.matches('.js-exp-share')) {
      t.textContent = 'Making the link…';
      try {
        const { share } = await api('share', { id: t.dataset.id });
        shares.unshift(share); render();
        try { await navigator.clipboard.writeText(share.url); } catch {}
      } catch (err) { t.textContent = err.message; }
      return;
    }
    if (t.matches('.js-exp-unshare')) {
      shares = shares.filter(s => s.hash !== t.dataset.hash); render();
      api('unshare', { hash: t.dataset.hash }).catch(() => {});
      return;
    }
    const j = jobs.find(x => x.id === t.dataset.id);
    jobs = jobs.filter(x => x !== j); render();
    if (j && j.local) { if (j.blobUrl) URL.revokeObjectURL(j.blobUrl); }
    else api('delete', { id: t.dataset.id }).catch(() => {});
  });
  document.getElementById('expClear').addEventListener('click', e => {
    e.preventDefault();
    jobs.forEach(j => j.blobUrl && URL.revokeObjectURL(j.blobUrl));
    jobs = []; render(); api('clear', {}).catch(() => {});   // shared links stay until stopped or expired
  });

  window.Exports = {
    /** Start a server export, open the panel and work on it. params: {kind, month, skip} */
    async start(params) {
      try {
        const { job } = await api('start', params);
        put(job); open();
        work(job.id);
      } catch (e) { alert(e.message); }
    }
  };

  api('list').then(r => {
    jobs = r.jobs.concat(jobs.filter(j => j.local)); shares = r.shares; render();
    jobs.filter(j => j.status === 'running' && !j.local).forEach(j => work(j.id));
  }).catch(() => {});
})();
