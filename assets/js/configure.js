/* Settings → Configure: config keys, SSH and FTP of every server (admin/settings/configure.php). */
(() => {
  const P = JSON.parse(document.getElementById('cfgData').textContent), $ = id => document.getElementById(id);
  const site = $('cfgSite'), body = $('cfgBody'), msg = $('cfgMsg');
  let servers = [], cur = null, until = 0, dirty = false, seq = 0;

  /** el('div.a.b', {attr}, ...children) — text is always text, never HTML. */
  function el(tag, at = {}, ...kids) {
    const [t, ...c] = tag.split('.'), n = document.createElement(t);
    if (c.length) n.className = c.join(' ');
    for (const k in at) if (k.startsWith('on')) n[k] = at[k]; else if (at[k] === true) n.setAttribute(k, ''); else if (at[k] !== false && at[k] != null) n.setAttribute(k, at[k]);
    n.append(...kids.flat().filter(x => x != null));
    return n;
  }
  const ico = n => el('i.bi.' + n, { 'aria-hidden': 'true' });
  const isOpen = () => Date.now() < until;

  function say(text, bad = false) {
    msg.hidden = !text; msg.textContent = text || '';
    msg.className = 'alert py-2 ' + (bad ? 'alert-danger' : 'alert-success');
    if (text) msg.scrollIntoView({ block: 'nearest' });
  }
  async function call(a, more = {}) {
    const f = new URLSearchParams({ _csrf: P.csrf, a, site: site.value, ...more });
    if (more.data) f.set('data', JSON.stringify(more.data));
    let r;
    try { r = await (await fetch(P.url, { method: 'POST', body: f, headers: { Accept: 'application/json' } })).json(); }
    catch (e) { throw new Error('No answer from the server. Open the page again and retry.'); }
    if (!r.ok) { if (r.locked) { until = 0; lockView(); $('cfgPw').focus(); } throw new Error(r.error || 'This did not work.'); }
    return r;
  }
  /** Runs fn with the button off; an error is shown, not thrown. */
  async function busy(btn, fn) {
    if (btn) btn.disabled = true;
    try { await fn(); } catch (e) { say(e.message, true); } finally { if (btn) btn.disabled = btn.classList.contains('need') && !isOpen(); }
  }

  function lockView() {
    const on = isOpen();
    $('cfgUnlock').hidden = on; $('cfgOpen').hidden = !on;
    body.querySelectorAll('.need').forEach(b => { b.disabled = !on; });
    if (!on) body.querySelectorAll('[data-secret]').forEach(i => { if (i.dataset.shown) { i.value = ''; i.type = 'password'; delete i.dataset.shown; } });
    if (on) { const s = Math.round((until - Date.now()) / 1000); $('cfgLeft').textContent = s > 60 ? Math.ceil(s / 60) + ' minutes left' : s + ' seconds left'; }
  }
  setInterval(() => { if (until) { if (!isOpen()) until = 0; lockView(); } }, 5000);

  const section = (id, icon, title, note, open) => {
    const inner = el('div.card-body.pt-0');
    const d = el('details.card.mb-2.cfg-sec', { open, 'data-id': id },
      el('summary', {}, el('span.cfg-pm', {}, el('i.bi.bi-plus-lg.pm'), el('i.bi.bi-dash-lg.pm')), ico(icon), el('span.flex-grow-1', {}, title), el('span.small.fw-normal.text-muted', {}, note)), inner);
    return [d, inner];
  };

  /** Password box with the eye: shows the saved one (asked from the server only now) or what was typed. */
  function secretBox(id, key, has, label) {
    const inp = el('input.form-control', { type: 'password', id, autocomplete: 'new-password', spellcheck: 'false', placeholder: has ? '•••••••• saved — type to change' : 'Not set', 'data-secret': true });
    inp.addEventListener('input', () => { delete inp.dataset.shown; inp.dataset.typed = inp.value ? '1' : ''; });
    const eye = el('button.btn.btn-outline-secondary' + (has ? '.need' : ''), { type: 'button', title: 'Show', 'aria-label': 'Show ' + label, onclick: () => busy(eye, async () => {
      if (inp.type === 'text') { inp.type = 'password'; if (inp.dataset.shown) { inp.value = ''; delete inp.dataset.shown; } return; }
      if (!inp.value && has) { inp.value = (await call('reveal', { key })).value; inp.dataset.shown = '1'; }
      inp.type = 'text';
    }) }, ico('bi-eye'));
    return [inp, eye];
  }

  // ------------------------------------------------------------ config keys
  function keyRow(k, have) {
    const id = 'cfg_' + k.key, set = !!have, type = have ? have.type : k.type;
    let box, get = () => undefined;
    if (type === 'lock' || (set && !have.plain)) {
      box = el('div.small.text-muted', {}, ico(type === 'lock' ? 'bi-lock' : 'bi-pencil'), type === 'lock' ? (set && have.filled ? ' Set on this website' : ' Not set on this website') : ' Written by hand in config/local.php — change it there');
    } else {
      let inp, eye = null, was = set ? have.value : '';
      if (type === 'secret') {
        [inp, eye] = secretBox(id, k.key, set && have.filled, k.label);
        get = () => inp.value !== '' && !inp.dataset.shown ? inp.value : undefined;
      } else {
        if (type === 'bool' || type === 'env') {
          inp = el('select.form-select', { id }, ...[['', 'Not set — the built-in choice'], ...(type === 'bool' ? [['1', 'On'], ['0', 'Off']] : [['production', 'production'], ['sandbox', 'sandbox (test)']])].filter(o => !set || o[0] !== '').map(o => el('option', { value: o[0] }, o[1])));
        } else inp = el('input.form-control', { id, type: type === 'int' ? 'number' : 'text', min: type === 'int' ? 0 : null, spellcheck: 'false', autocapitalize: 'off', autocomplete: 'off', placeholder: set ? 'Empty' : 'Not set' });
        inp.value = was;
        get = () => inp.value !== was ? inp.value : undefined;
      }
      inp.addEventListener('input', () => { dirty = true; });
      box = el('div.input-group', {}, inp, eye);
      if (set && !/^DB_(HOST|NAME|USER|PASS)$/.test(k.key)) {
        const del = el('button.btn.btn-outline-danger.need', { type: 'button', title: 'Remove this key', 'aria-label': 'Remove ' + k.label, 'aria-pressed': 'false', onclick: () => {
          const g = row.classList.toggle('gone'); inp.disabled = g; del.setAttribute('aria-pressed', g); dirty = true;
          del.replaceChildren(ico(g ? 'bi-arrow-counterclockwise' : 'bi-dash-lg')); note.textContent = g ? 'Will be removed when you save.' : k.help;
        } }, ico('bi-dash-lg'));
        box.append(del);
      }
    }
    const note = el('div.form-text', {}, k.help || '');
    const row = el('div.cfg-row', {}, el('div.d-flex.flex-wrap.justify-content-between.gap-1.mb-1', {}, el('label.fw-semibold', { for: id }, k.label), el('code', {}, k.key)), box, note);
    row.read = out => { if (row.classList.contains('gone')) { out.del.push(k.key); return; } const v = get(); if (v !== undefined) out.set[k.key] = v; };
    return row;
  }

  const saveBtn = fn => { const b = el('button.btn.btn-primary.need', { type: 'button', onclick: () => busy(b, fn) }, 'Save'); return b; };

  function keySection(s, keys, open) {
    const n = s.keys.filter(k => keys[k.key] && keys[k.key].filled).length;
    const [d, inner] = section(s.id, s.icon, s.title, n ? n + ' set' : 'Not set', open);
    if (s.help) inner.append(el('p.small.text-muted', {}, s.help));
    const rows = s.keys.map(k => keyRow(k, keys[k.key]));
    inner.append(...rows);
    const foot = el('div.d-flex.flex-wrap.gap-2.pt-3.border-top');
    foot.append(saveBtn(async () => {
      const data = { set: {}, del: [] };
      rows.forEach(r => r.read(data)); (inner.extra || []).forEach(r => r.read(data));
      if (!Object.keys(data.set).length && !data.del.length) { say('Nothing was changed.'); return; }
      if (data.del.length && !confirm('Remove ' + data.del.join(', ') + ' from ' + label() + '?')) return;
      const r = await call('save', { data });
      await load(); say(r.changed.length ? 'Saved on ' + label() + ': ' + r.changed.join(', ') : 'Nothing was changed.');
    }));
    if (s.id === 'mail') {
      const to = el('input.form-control', { type: 'email', id: 'cfgTestTo', placeholder: 'you@example.com', autocomplete: 'email' });
      const b = el('button.btn.btn-outline-primary.need', { type: 'button', onclick: () => busy(b, async () => {
        const r = await call('testmail', { to: to.value });
        say('Test email sent to ' + to.value + (r.smtp ? ' from the mailbox.' : ' — without a mailbox (no mail server is set), so it can land in Spam.'));
      }) }, 'Send test email');
      inner.append(el('div.cfg-row', {}, el('label.fw-semibold.mb-1', { for: 'cfgTestTo' }, 'Try it'), el('div.input-group', {}, to, b), el('div.form-text', {}, 'Save first. The test uses the saved values of this website.')));
    }
    if (s.id === 'other') {
      inner.extra = [];
      foot.append(el('button.btn.btn-outline-primary.need', { type: 'button', onclick: () => {
        const name = el('input.form-control', { placeholder: 'KEY_NAME', 'aria-label': 'Key name', spellcheck: 'false' }), val = el('input.form-control', { placeholder: 'Value', 'aria-label': 'Value', spellcheck: 'false', autocomplete: 'off' });
        name.addEventListener('input', () => { name.value = name.value.toUpperCase().replace(/[^A-Z0-9_]/g, ''); });
        const row = el('div.cfg-row', {}, el('div.input-group', {}, name, val, el('button.btn.btn-outline-danger', { type: 'button', 'aria-label': 'Remove this line', onclick: () => { row.remove(); inner.extra = inner.extra.filter(r => r !== row); } }, ico('bi-dash-lg'))));
        row.read = out => { if (name.value) out.set[name.value] = val.value; };
        inner.extra.push(row); foot.before(row); name.focus();
      } }, ico('bi-plus-lg'), ' Add key'));
    }
    inner.append(foot);
    return d;
  }

  // ------------------------------------------------------------ SSH / FTP
  function accessSection(kind, open) {
    const a = cur.access[kind], K = kind.toUpperCase();
    const [d, inner] = section(kind, kind === 'ssh' ? 'bi-terminal' : 'bi-folder-symlink', K, a ? 'Saved' : 'Not saved', open);
    const mk = (f, lab, ph, t = 'text') => { const i = el('input.form-control', { id: kind + '_' + f, type: t, placeholder: ph, spellcheck: 'false', autocapitalize: 'off', autocomplete: 'off' }); i.value = a ? a[f] : ''; i.addEventListener('input', () => { dirty = true; }); return [i, lab]; };
    const F = { host: mk('host', 'Host', 'Server name or IP number'), port: mk('port', 'Port', kind === 'ssh' ? '22 (Hostinger: 65002)' : '21', 'number'), user: mk('user', 'User name', ''), folder: mk('folder', 'Folder', cur.folder || '') };
    const [pass, eye] = secretBox(kind + '_pass', kind + ':', !!(a && a.has_pass), K + ' password');
    if (!a && cur.folder && kind === 'ssh') F.folder[0].value = cur.folder;
    inner.append(el('p.small.text-muted', {}, kind === 'ssh' ? 'To open the server\'s command line. Saved here encrypted, for you to look up and copy.' : 'To open the server\'s files with FileZilla or another FTP program. Saved here encrypted.'));
    inner.append(el('div.row.g-3', {}, ...Object.entries(F).map(([f, [i, lab]]) => el('div.' + (f === 'port' ? 'col-sm-4' : f === 'host' ? 'col-sm-8' : 'col-sm-6'), {}, el('label.form-label', { for: i.id }, lab), i)),
      el('div.col-12', {}, el('label.form-label', { for: pass.id }, 'Password'), el('div.input-group', {}, pass, eye), kind === 'ssh' ? el('div.form-text', {}, 'Leave it empty when you sign in with an SSH key.') : null)));
    if (a) {
      const cmd = kind === 'ssh' ? `ssh -p ${a.port} ${a.user}@${a.host}` : `ftp://${a.user}@${a.host}:${a.port}`;
      const c = el('button.btn.btn-sm.btn-outline-primary', { type: 'button', onclick: async () => { try { await navigator.clipboard.writeText(cmd); c.lastChild.textContent = ' Copied'; } catch (e) { say('Select the text and copy it.', true); } } }, ico('bi-copy'), ' Copy');
      inner.append(el('div.d-flex.flex-wrap.align-items-center.gap-2.mt-3', {}, el('code.cfg-cmd', {}, cmd), c));
    }
    const all = el('input.form-check-input', { type: 'checkbox', id: kind + '_all' });
    if (cur.site) inner.append(el('div.form-check.mt-3', {}, all, el('label.form-check-label', { for: all.id }, 'Use these for all Billora websites here (the folder too)')));
    const foot = el('div.d-flex.flex-wrap.gap-2.pt-3');
    foot.append(saveBtn(async () => {
      const v = {}; for (const f in F) v[f] = F[f][0].value;
      v.pass = pass.dataset.shown ? '' : pass.value;
      await call('access', { kind, data: { v, all: all.checked } });
      await load(); say(K + ' details saved.');
    }));
    if (a) { const b = el('button.btn.btn-outline-danger.need', { type: 'button', onclick: () => busy(b, async () => {
      if (!confirm('Remove the ' + K + ' details of ' + label() + '?')) return;
      await call('access', { kind, data: { remove: 1 } }); await load(); say(K + ' details removed.');
    }) }, ico('bi-dash-lg'), ' Remove'); foot.append(b); }
    inner.append(foot);
    return d;
  }

  // ------------------------------------------------------------ page
  const label = () => site.selectedOptions[0] ? site.selectedOptions[0].textContent : '';
  function fill(list, pick) {
    servers = list; site.replaceChildren(...list.map(s => el('option', { value: s.id }, s.label)));
    if (pick) site.value = pick;
  }
  async function load() {
    const my = ++seq, open = new Set([...body.querySelectorAll('details[open]')].map(d => d.dataset.id));
    const r = await call('load');
    if (my !== seq) return;
    cur = r; dirty = false; until = r.unlocked ? Date.now() + r.unlocked * 1000 : 0;
    $('cfgRemove').hidden = !servers.some(s => s.id === site.value && s.own);
    const out = [accessSection('ssh', open.has('ssh')), accessSection('ftp', open.has('ftp'))];
    if (r.site) {
      const known = new Set(P.sections.flatMap(s => s.keys.map(k => k.key)));
      P.sections.forEach(s => out.push(keySection(s, r.keys, open.has(s.id))));
      out.push(keySection({ id: 'other', title: 'Other keys', icon: 'bi-three-dots', help: 'Keys of this website that are not in the lists above.',
        keys: Object.keys(r.keys).filter(k => !known.has(k)).map(k => ({ key: k, label: k, type: 'text', help: '' })) }, r.keys, open.has('other')));
    }
    const [log, li] = section('log', 'bi-clock-history', 'Last changes', '', open.has('log'));
    li.append(...(r.changes.length ? r.changes.map(c => el('div.small.border-top.py-2', {}, el('span.text-muted', {}, c[0] + ' · '), c[1] + ' · ' + c[2])) : [el('p.small.text-muted.mb-0', {}, 'No changes yet.')]));
    body.replaceChildren(...out, log);
    lockView();
  }
  let last = '';
  site.addEventListener('change', async () => {
    if (dirty && !await ask('You have changes that are not saved. Leave them?')) { site.value = last; return; }
    last = site.value; say(''); body.replaceChildren(); busy(null, load);
  });
  $('cfgUnlock').addEventListener('submit', e => {
    e.preventDefault();
    busy(e.target.querySelector('button'), async () => { const p = $('cfgPw').value; $('cfgPw').value = ''; const r = await call('unlock', { password: p }); until = Date.now() + r.seconds * 1000; lockView(); say(''); });
  });
  $('cfgLock').addEventListener('click', () => busy(null, async () => { await call('lock'); until = 0; lockView(); }));
  $('cfgAdd').addEventListener('click', () => {
    const n = prompt('Address of the server, example: codewemedia.com'); if (!n) return;
    busy($('cfgAdd'), async () => { const r = await call('add', { label: n }); fill(r.servers, r.id); last = r.id; await load(); say('Server added. Type its SSH and FTP details.'); });
  });
  $('cfgRemove').addEventListener('click', () => {
    if (!confirm('Remove ' + label() + ' and its saved SSH and FTP details from this list?')) return;
    busy($('cfgRemove'), async () => { const r = await call('remove'); fill(r.servers); last = site.value; await load(); say('Server removed from the list.'); });
  });
  let started = false;
  const start = () => { if (started) return; started = true; busy(null, async () => { fill((await call('list')).servers); last = site.value; await load(); }); };
  document.querySelector('[data-bs-target="#tcfg"]').addEventListener('shown.bs.tab', start);
  if ($('tcfg').classList.contains('active') || location.hash === '#tcfg') start();
  window.addEventListener('beforeunload', e => { if (dirty) e.preventDefault(); });
})();
