/*
 * App 1.79: phones taken in for service (mobile phone shops, "IMEI numbers" on) or warranty claims (any shop that has them on; a mobile phone
 * shop can have both): #/service, #/service/warranty, #/service/<id>, #/service/new, #/service/new/warranty; the units at the company or distributor: #/service/company; and barcode labels.
 * Loaded before app.js and uses its helpers; serviceRoutes() at the end of app.js adds the screens.
 */
const imeiShop = () => !!(S() && S().shop && S().shop.imei);
/** The words of the two kinds. */
const SVC_WORDS = {
  phone: { title: 'Service', sub: 'Phones for repair', job: 'Service job', add: 'New service job', form: 'Phone for service', thing: 'Phone', ic: 'mobile', find: 'Name, phone, model, IMEI or code', none: 'No phones for service right now', need: 'Service needed', own: 'Which service', serial: 'IMEI / serial no.', take: 'Take in the phone', got: 'Phone received', with: 'SIM, cover, charger', est: 'Estimate' },
  warranty: { title: 'Warranty', sub: 'Claims of customers', job: 'Warranty claim', add: 'New warranty claim', form: 'Warranty claim', thing: 'Product', ic: 'box', find: 'Name, phone, product, serial number or code', none: 'No warranty claims right now', need: 'Problem', own: 'What is wrong', serial: 'Serial number', take: 'Take in the product', got: 'Product received', with: 'Charger, box, warranty card', est: 'Charges' },
};
/** The kinds of this shop, and the one the open screen is about. */
const svcKinds = () => (S() && S().service && S().service.kinds) || [];
let svcAt = '';
const svcKind = () => svcKinds().includes(svcAt) ? svcAt : svcKinds()[0] || 'phone';
const svcW = kind => { const w = SVC_WORDS[kind || svcKind()] || SVC_WORDS.phone; return imeiShop() ? { ...w, serial: SVC_WORDS.phone.serial } : w; };
const svcIc = kind => kind === 'warranty' ? 'shield' : 'tool';
/** Opens the form for a new one: of a customer, or empty. */
const svcNew = (kind, pre = null) => { svcFor = pre; go('#/service/new' + (kind === 'warranty' ? '/warranty' : '')); };
const svcOn = () => !!(S() && S().service), svcEdit = () => svcOn() && S().service.manage;
/** "Due ₹1,500 · 12 days" of a customer / "We owe …" of a supplier; '' when nothing is open. x = {balance, due_days}. */
function dueWords(x, kind) {
  const n = +(x && x.balance) || 0; if (Math.abs(n) <= 0.5) return '';
  if (n < 0) return (kind === 'supplier' ? 'They owe us ' : 'Advance ') + inr2(-n);
  const d = x.due_days;
  return (kind === 'supplier' ? 'We owe ' : 'Due ') + inr2(n) + (d == null ? '' : d === 0 ? ' · today' : ' · ' + d + (d === 1 ? ' day' : ' days'));
}
/** Lines of money and what is left: rows [[words, amount]] (null = no line), + adds to the dues, − takes off. */
function moneySum(rows, left) {
  const L = rows.filter(Boolean);
  return `<div class="msum">${L.map(([t, n], i) => `<div class="kv"><span>${t}</span><span class="num">${n < 0 ? '− ' : i ? '+ ' : ''}${inr2(Math.abs(n))}</span></div>`).join('')}
    <div class="kv total"><span>${left < -0.5 ? 'Advance after this' : 'Balance due after this'}</span><span class="num ${left > 0.5 ? 'due' : 'adv'}">${inr2(Math.abs(left) > 0.004 ? Math.abs(left) : 0)}</span></div></div>`;
}

// ------------------------------------------------------------------ service jobs
const SVC_LOOK = { requested: ['mail', 'violet', 'ed'], received: ['mobile', 'blue', 'ed'], repairing: ['tool', 'orange', 'low'], waiting: ['clock', 'orange', 'low'], sent: ['truck', 'orange', 'low'], back: ['bag', 'blue', 'ed'], ready: ['check', 'green', 'ok'], delivered: ['bag', 'teal', 'ok'], declined: ['close', 'red', 'out'] };
/** Icon and colours of a job's status; a product is not a phone. */
const svcLook = j => { const L = SVC_LOOK[j.status] || SVC_LOOK.received; return j.kind === 'warranty' && ['received', 'repairing'].includes(j.status) ? [j.status === 'received' ? 'box' : 'search', L[1], L[2]] : L; };
/** The usual next step: [status, words on the button]. */
const SVC_STEP = { requested: ['received', 'Phone received'], received: ['repairing', 'Start the repair'], repairing: ['ready', 'Repair finished'], waiting: ['repairing', 'Continue the repair'], back: ['ready', 'Ready for collection'], ready: ['delivered', 'Hand over'] };
const WAR_STEP = { ...SVC_STEP, requested: ['received', 'Product received'], received: ['repairing', 'Check it'], repairing: ['ready', 'Ready for collection'], waiting: ['ready', 'Ready for collection'] };
const SVC_MAILS = ['received', 'ready', 'declined'];
const svcToday = () => ymd(new Date());
const svcTime = s => dmy(String(s).slice(0, 10)) + ' ' + String(s).slice(11, 16);
let svcFilter = '', svcFilterOf = '', svcForm = null;   // svcForm: the needs, brands, reasons and customers, asked again after a minute
async function svcFormData(kind = svcKind()) {
  if (!svcForm || svcForm.kind !== kind || svcForm.base !== S().base || Date.now() - svcForm.t > 60000) svcForm = Object.assign(await api('svc_form', { kind }), { kind, base: S().base, t: Date.now() });
  return svcForm;
}
const svcNo = main => showError(main, new Error('Service is not switched on for this shop or your login. Ask the admin.'));

async function svcList() {
  const main = frame('service', { title: svcW().title, sub: svcW().sub }), kind = svcKind();
  if (svcFilterOf !== kind) { svcFilterOf = kind; svcFilter = ''; }
  if (!svcOn()) return svcNo(main);
  let q = '';
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="${svcW().find}"></div><a class="linkrow" href="#/service/company" style="margin:0 0 12px">${ic('truck')}<span class="grow">Sent to company</span><span class="badge low" id="svaw" hidden></span>${ic('back', 'chev')}</a><div class="chips" id="ks"></div><div id="res"><div class="spin"></div></div>
    ${svcEdit() ? `<button class="fab" id="addsv" aria-label="${svcW().add}">${ic('plus')}</button>` : ''}`;
  let seq = 0;
  const load = async () => {
    const res = $('#res'), my = ++seq;
    try {
      const r = await api('svc_list', { f: svcFilter, q, kind }); if (my !== seq || !res.isConnected) return;
      const chips = [['', 'Open', r.open], ...r.statuses.filter(([k]) => r.counts[k] || k === svcFilter).map(([k, l]) => [k, l, r.counts[k] || 0]), ['all', 'All', 0]];
      $('#svaw').hidden = !r.away; $('#svaw').textContent = r.away || '';
      $('#ks').innerHTML = chips.map(([v, l, n]) => `<button class="chip ${v === svcFilter ? 'on' : ''}" data-k="${v}">${esc(l)}${n ? ' · ' + n : ''}</button>`).join('');
      $('#ks').querySelectorAll('[data-k]').forEach(b => b.onclick = () => { svcFilter = b.dataset.k; load(); });
      res.innerHTML = r.rows.length ? `<div class="list">${r.rows.map(svcRow).join('')}</div>`
        : `<div class="card empty">${ic(svcW().ic)}<p>${q ? 'Nothing found' : svcFilter ? 'Nothing here' : svcW().none}</p></div>`;
    } catch (e) { if (my === seq) showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#addsv')) $('#addsv').onclick = () => svcNew(kind);
  load();
}
const svcRow = j => { const L = svcLook(j); return `<a class="row" href="#/service/${j.id}"><span class="mi sm ${L[1]}">${ic(L[0])}</span><span class="grow"><div class="t" translate="no">${esc(j.device)}</div>
  <div class="d">${esc(j.name)} · ${esc(j.need)}<br>${esc(j.no)} · ${dago(String(j.at).slice(0, 10))}${j.warranty === 'over' ? ' · <span class="due">warranty over</span>' : ''}</div></span><span class="right"><span class="badge ${L[2]}">${esc(j.label)}</span></span></a>`; };

async function svcView(id) {
  let main = frame('service', { back: true, title: svcW().title });
  if (!svcOn()) return svcNo(main);
  let j; try { j = (await api('svc_get', { id })).job; } catch (e) { return showError(main, e, () => routes.service(id)); }
  if (j.kind !== svcKind()) { svcAt = j.kind; main = frame('service', { back: true, title: svcW().title }); }   // opened from Search
  svcDraw(main, j);
}
function svcDraw(main, j) {
  const L = svcLook(j), ed = svcEdit(), war = j.kind === 'warranty', WD = svcW(j.kind), step = ed && (war ? WAR_STEP : SVC_STEP)[j.status];
  const redraw = r => { if (location.hash === '#/service/' + j.id && main.isConnected) svcDraw(main, r.job || r); };
  const kv = (k, v) => v ? `<div class="kv"><span>${k}</span><span translate="no">${v}</span></div>` : '';
  $('.top h1').innerHTML = esc(j.no) + `<span class="sub">${esc(j.label)}</span>`;
  main.innerHTML = `<div class="phero ${L[1]}"><div class="ph-top"><span class="ph-av">${ic(L[0])}</span><div class="grow"><b>${esc(j.name)}</b><small>${esc(j.phone)}</small></div><span class="ph-badge">${esc(j.label)}</span></div>
      <div class="ph-v svdev">${esc(j.device)}</div><div class="ph-s">${esc(j.need)}${j.promised ? ' · expected ' + dmy(j.promised) : ''}</div></div>
    ${ed && j.next.length ? `<div class="mainbar">${step ? `<button class="btn" id="svn">${ic(svcLook({ kind: j.kind, status: step[0] })[0])}${step[1]}</button>` : ''}
      ${j.status === 'requested' ? `<button class="btn light" id="svd">${ic('close')}Decline</button>` : `<button class="btn light" id="svs">${ic('swap')}Change status</button>`}${plusBtn()}</div>` : `<div class="mainbar">${plusBtn()}</div>`}
    ${j.status === 'declined' && (j.reason || j.reason_note) ? `<div class="card"><h2>${ic('alert')}Why it was declined</h2><p style="margin:0">${esc([j.reason, j.reason_note].filter(Boolean).join('. '))}</p></div>` : ''}
    ${war ? `<div class="card svwar ${j.warranty}"><h2>${ic('shield')}${j.warranty === 'over' ? 'Warranty is over' : j.warranty === 'in' ? 'Under warranty' : 'Warranty not known'}</h2>${kv('Warranty until', j.warranty_until ? dmy(j.warranty_until) : '')}${kv('Bill number', esc(j.bill_no))}${kv('Date of purchase', j.sold_on ? dmy(j.sold_on) : '')}
      ${j.record ? `<p class="small muted" style="margin:8px 0 0">Your records: ${esc(j.record.text)}</p>${j.record.invoice_id && can('bills.view') ? `<div class="btns"><a class="btn light" href="#/bill/${j.record.invoice_id}">${ic('bill')}Open the bill</a></div>` : ''}` : j.imei ? '<p class="small due" style="margin:8px 0 0">This serial number is not in your records. Check the bill.</p>' : ''}</div>` : ''}
    ${j.claims.length || ed && j.can_send ? `<div class="card"><h2>${ic('truck')}Company / distributor</h2>${j.claims.map((c, i) => claimHtml(c, ed && (!c.back_on || i === 0))).join('') || '<p class="small muted" style="margin:0 0 10px">Not sent. Note it here when you give it to the company: the number, the date, and later what came back.</p>'}
      ${ed && j.can_send ? `<button class="btn light" id="svsend">${ic('truck')}Send to the company</button>` : ''}</div>` : ''}
    <div class="card"><h2>${ic('scan')}Tracking code</h2><div class="svcode" translate="no">${esc(j.code)}</div>
      <p class="small muted" style="text-align:center;margin:4px 0 10px">The customer types it on your website, or opens the link.</p>
      <div class="btns"><button class="btn light" id="svcopy">${ic('copy')}Copy link</button><button class="btn wa" id="svwa">${ic('chat')}WhatsApp</button></div>
      ${j.mail ? `<p class="small ${j.mail.sent ? 'muted' : 'due'}" style="margin:10px 0 0">${j.mail.sent ? 'Email sent ' + svcTime(j.mail.sent) : j.email ? 'The email for this status was not sent yet.' : 'No email address, so no email was sent.'}
        ${ed && j.email ? `<button type="button" class="lnk" id="svmail">${j.mail.sent ? 'Send again' : 'Send now'}</button>` : ''}</p>` : ''}</div>
    <div class="card"><h2>${ic(WD.ic)}Details</h2>${kv(WD.serial, esc(j.imei))}${kv('Email', esc(j.email))}${kv('Came with it', esc(j.accessories))}${kv(WD.est, j.estimate ? inr2(j.estimate) : '')}${kv('Expected date', j.promised ? dmy(j.promised) : '')}${kv('Taken in', svcTime(j.at) + (j.web ? ' · website' : ''))}
      ${j.comments ? `<p style="margin:10px 0 0;white-space:pre-line">${esc(j.comments)}</p>` : ''}${j.staff_note ? `<p class="small muted" style="margin:10px 0 0;white-space:pre-line">${ic('lock', 'sm')} Only for the shop: ${esc(j.staff_note)}</p>` : ''}</div>
    ${ed || j.files.length ? `<div class="card"><h2>${ic('image')}Photos and videos</h2>${j.files.length ? `<div class="bphotos">${j.files.map(f => `<span class="bph">${f.video ? `<span class="svvid" role="button" data-ph="${f.id}" aria-label="Play the video">${ic('play')}<small>${f.mb} MB</small></span>` : `<img src="${f.thumb}" alt="Photo" data-ph="${f.id}">`}${ed ? `<button type="button" data-phd="${f.id}" aria-label="Remove">${ic('close')}</button>` : ''}</span>`).join('')}</div>` : ''}
      ${ed ? `<div class="btns"><label class="btn light">${ic('camera')}Camera<input type="file" accept="image/*" capture="environment" hidden data-add></label><label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*,video/*" multiple hidden data-add></label></div>` : ''}</div>` : ''}
    <div class="card"><h2>${ic('clock')}History</h2><div class="svtl">${[...j.events].reverse().map((e, i) => `<div class="${i ? '' : 'on'}" style="--d:${i}"><b>${esc(e.label)}</b><small>${svcTime(e.at)}${e.by ? ' · ' + esc(e.by) : ''}</small>${e.note ? `<p>${esc(e.note)}</p>` : ''}</div>`).join('')}</div></div>`;
  if ($('#svn')) $('#svn').onclick = () => svcStatusSheet(j, step[0], redraw);
  if ($('#svd')) $('#svd').onclick = () => svcStatusSheet(j, 'declined', redraw);
  if ($('#svs')) $('#svs').onclick = () => {
    const rest = j.next.filter(n => !step || n[0] !== step[0]);   // the usual next step has its own button
    const c = sheet(`<h3>Change status</h3><p class="small muted" style="margin:-8px 0 8px">Now: ${esc(j.label)}</p><div class="list" style="box-shadow:none;margin:0">${rest.map(([k, l]) => `<button class="row" data-to="${k}"><span class="mi sm ${SVC_LOOK[k][1]}">${ic(svcLook({ kind: j.kind, status: k })[0])}</span><span class="grow"><div class="t">${esc(l)}</div></span></button>`).join('')}</div>`);
    c.querySelectorAll('[data-to]').forEach(b => b.onclick = async () => { await closeSheet(); svcStatusSheet(j, b.dataset.to, redraw); });
  };
  if ($('#svsend')) $('#svsend').onclick = () => claimSendSheet(j, redraw);
  claimButtons(main, j.claims, redraw, j.id);
  $('#svcopy').onclick = () => { if (navigator.clipboard) navigator.clipboard.writeText(j.link).then(() => toast('Link copied')).catch(() => toast(j.link)); else toast(j.link); };
  $('#svwa').onclick = () => window.open('https://wa.me/' + waDigits(j.phone) + '?text=' + encodeURIComponent(j.wa_text), '_system');
  if ($('#svmail')) $('#svmail').onclick = async e => { const b = e.currentTarget; busy(b, true, 'Sending…'); try { const r = await post('svc_mail', { id: j.id }); toast(r.warn || 'Email sent'); redraw(r); } catch (x) { toast(x.message); busy(b, false); } };
  $('#plus').onclick = () => plusSheet(j.no, [['', [
    { ic: 'barcode', t: 'Barcode label', tone: 'teal', run: () => labelSheet('job', j.id) },
    { ic: 'phone', t: 'Call', tone: 'green', run: () => { location.href = 'tel:' + j.phone; } },
    ed && { ic: 'edit', t: 'Edit', tone: 'violet', href: '#/service/edit-' + j.id },
    j.customer_id && can('customers.view') && { ic: 'users', t: 'Customer', tone: 'blue', href: '#/customer/' + j.customer_id },
    ed && j.can_delete && { ic: 'trash', t: 'Delete', tone: 'red', run: async () => {
      if (!await ask(`Delete ${j.no} (${j.device})? Its photos and history go too, and the tracking link stops working.`)) return;
      try { await post('svc_delete', { id: j.id }); toast('Deleted'); appBack(); } catch (e) { toast(e.message); } } },
  ]]]);
  main.querySelectorAll('[data-ph]').forEach(p => p.onclick = async () => {
    try { const r = await api('svc_photo', { id: j.id, file_id: p.dataset.ph }); r.url ? window.open(r.url, '_system') : photoViewer(r.photo); } catch (e) { toast(e.message); }
  });
  main.querySelectorAll('[data-phd]').forEach(b => b.onclick = async () => {
    if (!await ask('Remove this file from the job?')) return;
    try { redraw(await post('svc_file_del', { id: j.id, file_id: b.dataset.phd })); } catch (e) { toast(e.message); }
  });
  main.querySelectorAll('[data-add]').forEach(inp => inp.onchange = async () => {
    const F = [...inp.files], lab = inp.closest('label'); inp.value = ''; if (!F.length) return;
    lab.classList.add('off'); let last = null;
    for (const [i, f] of F.entries()) {
      toast(`Sending ${i + 1} of ${F.length}…`);
      try { last = await post('svc_file_add', { id: j.id, name: f.name, file: await svcFileData(f) }); } catch (e) { toast(e.message || 'This file could not be read'); break; }
    }
    lab.classList.remove('off'); if (last) { toast('Saved'); redraw(last); }
  });
}
/** A photo made smaller, or a video as it is → data URL. */
const SVC_VIDEO_MB = 25;
function svcFileData(f) {
  if (!/^video\//.test(f.type)) return shrinkPhoto(f, 1600, .8);
  if (f.size > SVC_VIDEO_MB * 1048576) return Promise.reject(new Error(`The video is ${Math.ceil(f.size / 1048576)} MB. The limit is ${SVC_VIDEO_MB} MB: send a shorter one.`));
  return new Promise((res, rej) => { const fr = new FileReader(); fr.onload = () => res(String(fr.result)); fr.onerror = () => rej(new Error('This file could not be read')); fr.readAsDataURL(f); });
}
/** The new status with a note the customer sees; declined: with the reason. */
async function svcStatusSheet(j, to, done) {
  let R = null; if (to === 'declined') { try { const F = await svcFormData(); R = F.reasons_of ? F.reasons_of[j.kind] : F.reasons; } catch (e) { return toast(e.message); } }
  const name = (j.next.find(n => n[0] === to) || [to, to])[1], mails = SVC_MAILS.includes(to);
  const card = sheet(`<h3>${ic(svcLook({ kind: j.kind, status: to })[0])}${esc(name)}</h3><p class="small muted" style="margin:-8px 0 12px">${esc(j.device)} · ${esc(j.name)}</p><form>
    ${R ? `<label class="field"><span>Reason</span><select name="reason" required><option value="">Choose a reason</option>${Object.entries(R).map(([k, t]) => `<option value="${k}">${esc(t)}</option>`).join('')}</select></label>` : ''}
    <label class="field"><span id="svopt">${R ? 'More about the reason' : 'Note for the customer'} (optional)</span><textarea name="note" rows="3" maxlength="500" placeholder="${to === 'ready' && j.kind !== 'warranty' ? 'Screen replaced. Total ₹2,400.' : R ? 'In your own words' : ''}"></textarea></label>
    <p class="small muted" style="margin:0 0 12px">${mails ? j.email ? `The customer gets an email now, at ${esc(j.email)}.` : 'No email address, so no email goes out. Send the link on WhatsApp instead.' : 'No email for this step. The customer sees it on the tracking page.'}${R ? ' They see the reason and your words.' : ''}</p>
    <button class="btn" type="submit"${to === 'declined' ? ' style="background:var(--bad)"' : ''}>${to === 'declined' ? 'Decline' : 'Save'}</button></form>`);
  if (R) $('form', card).elements.reason.onchange = e => { const o = e.target.value === 'other'; $('#svopt', card).textContent = o ? 'The reason, in your own words' : 'More about the reason (optional)'; $('form', card).elements.note.required = o; };
  sheetForm(card, 'svc_status', r => { toast(r.warn || (r.mailed ? 'Saved · email sent' : 'Saved')); done(r); }, () => ({ id: j.id, to, from: j.status }));
}

let svcFor = null;   // the customer the phone belongs to, chosen on their page
async function svcEditor(id) {
  const main = frame('service', { back: true, title: id ? 'Edit' : svcW().form }); let pre = svcFor; svcFor = null;
  if (!svcEdit()) return svcNo(main);
  let F, j = null;
  try { if (id) j = (await api('svc_get', { id })).job; F = await svcFormData(j ? j.kind : svcKind()); } catch (e) { return showError(main, e, () => svcEditor(id)); }
  const v = j || { customer_id: pre ? pre.id : 0, name: pre ? pre.name : '', phone: pre ? pre.phone : '', email: '', brand: '', model: '', imei: '', need: '', comments: '', accessories: '', estimate: '', promised: '', staff_note: '' };
  const war = (j ? j.kind : svcKind()) === 'warranty', WD = svcW(war ? 'warranty' : 'phone'), uuid = rcUuid(), photos = [];
  const known = v.need === '' || F.needs.includes(v.need);
  main.innerHTML = `<form id="svf">
    ${war ? `<div class="card"><h2>${ic('search')}Find it in your bills</h2>${wfHtml()}</div>` : ''}
    <div class="card"><h2>${ic('users')}Customer</h2>
      ${F.customers.length ? `<label class="field"><span>Saved customer (optional)</span><select name="customer_id"><option value="">New or walk-in</option>${F.customers.map(c => `<option value="${c.id}" ${c.id === v.customer_id ? 'selected' : ''}>${esc(c.name + (c.phone ? ' · ' + c.phone : ''))}</option>`).join('')}</select></label>` : `<input type="hidden" name="customer_id" value="${v.customer_id || ''}">`}
      <label class="field"><span>Name</span><input name="cust_name" maxlength="150" required value="${esc(v.name)}"></label>
      <label class="field"><span>Phone</span><input name="cust_phone" inputmode="tel" maxlength="20" required value="${esc(v.phone || '')}"></label>
      <label class="field" style="margin:0"><span>Email (for the tracking link)</span><input name="cust_email" type="email" maxlength="150" autocapitalize="off" value="${esc(v.email)}"></label></div>
    <div class="card"><h2>${ic(WD.ic)}${WD.thing}</h2>
      ${war ? `<input type="hidden" name="item_id" value="${v.item_id || ''}"><label class="field"><span>Product</span><input name="model" maxlength="180" required value="${esc(v.model)}"></label><label class="field"><span>Brand (optional)</span><input name="brand" maxlength="60" value="${esc(v.brand)}"></label>`
        : `<div class="sv2"><label class="field"><span>Brand</span><input name="brand" maxlength="60" list="svbr" value="${esc(v.brand)}"></label><label class="field"><span>Model</span><input name="model" maxlength="100" required value="${esc(v.model)}"></label></div>
      <datalist id="svbr">${F.brands.map(b => `<option value="${esc(b)}">`).join('')}</datalist>`}
      <label class="field"><span>${WD.serial} (optional)</span><span class="svscan"><input name="imei" maxlength="${war ? 80 : 40}" autocapitalize="characters" value="${esc(v.imei)}">${nativeHas('scanCode') ? `<button type="button" class="icon-btn" id="svsc" aria-label="Scan the number">${ic('scan')}</button>` : ''}</span></label>
      ${war ? `<label class="field"><span>Bill number (optional)</span><input name="bill_no" maxlength="40" value="${esc(v.bill_no || '')}"></label><div class="sv2"><label class="field"><span>Date of purchase</span><input name="sold_on" type="date" value="${esc(v.sold_on || '')}"></label><label class="field"><span>Warranty until</span><input name="warranty_until" type="date" value="${esc(v.warranty_until || '')}"></label></div><p class="small" id="svwst" role="status" style="margin:-6px 0 10px" hidden></p>` : ''}
      <label class="field"><span>${WD.need}</span><select name="need" required><option value="">Choose</option>${F.needs.map(n => `<option ${n === v.need ? 'selected' : ''}>${esc(n)}</option>`).join('')}<option value="*" ${known ? '' : 'selected'}>Something else</option></select></label>
      <label class="field" id="svown"${known ? ' hidden' : ''}><span>${WD.own}</span><input name="own" maxlength="200" value="${known ? '' : esc(v.need)}"></label>
      <label class="field" style="margin:0"><span>Problem, in the customer's words (optional)</span><textarea name="comments" rows="3" maxlength="2000">${esc(v.comments)}</textarea></label></div>
    <div class="card"><h2>${ic('file')}For the shop</h2>
      <label class="field"><span>Came with it (optional)</span><input name="accessories" maxlength="200" placeholder="${WD.with}" value="${esc(v.accessories)}"></label>
      <div class="sv2"><label class="field"><span>${WD.est} ₹</span><input name="estimate" inputmode="decimal" value="${v.estimate || ''}"></label><label class="field"><span>Expected date</span><input name="promised_on" type="date" value="${esc(v.promised)}"></label></div>
      <label class="field" style="margin:0"><span>Private note (the customer does not see it)</span><input name="staff_note" maxlength="1000" value="${esc(v.staff_note)}"></label></div>
    ${id ? '' : `<div class="card"><h2>${ic('image')}Photos</h2><div class="bphotos" id="svph"></div><div class="btns"><label class="btn light">${ic('camera')}Camera<input type="file" accept="image/*" capture="environment" hidden data-add></label><label class="btn light">${ic('image')}Gallery<input type="file" accept="image/*" multiple hidden data-add></label></div></div>`}
    <button class="btn" type="submit">${ic('check')}${id ? 'Save' : WD.take}</button></form>`;
  const f = $('#svf'), E = f.elements;
  if (E.customer_id.tagName === 'SELECT') E.customer_id.onchange = () => { const c = F.customers.find(x => x.id === +E.customer_id.value); if (c) { E.cust_name.value = c.name; if (c.phone) E.cust_phone.value = c.phone; } };
  E.need.onchange = () => { $('#svown').hidden = E.need.value !== '*'; E.own.required = E.need.value === '*'; };
  if ($('#svsc')) $('#svsc').onclick = async e => { e.preventDefault(); const c = await scanCode(); if (c) E.imei.value = c.trim(); };
  if (war) {
    const st = $('#svwst'), state = () => { const d = E.warranty_until.value, over = d && d < svcToday(); st.hidden = !d; st.className = 'small ' + (over ? 'due' : 'adv'); st.textContent = over ? 'The warranty is over.' : 'Under warranty.'; };
    E.warranty_until.onchange = state; state(); E.model.oninput = () => { E.item_id.value = ''; };   // another product was typed
    wfWire(main, u => {
      E.item_id.value = u.item_id || ''; E.model.value = u.product; E.brand.value = u.brand; E.imei.value = u.serial; E.bill_no.value = u.bill_no; E.sold_on.value = u.sold_on; E.warranty_until.value = u.warranty_until; state();
      if (u.cust_name && !E.cust_name.value) { E.cust_name.value = u.cust_name; E.cust_phone.value = u.cust_phone; if (u.customer_id) E.customer_id.value = String(u.customer_id); }
      toast('Filled from your records');
    });
  }
  const pics = () => { const b = $('#svph'); b.innerHTML = photos.map((p, i) => `<span class="bph"><img src="${p}" alt="Photo"><button type="button" data-rm="${i}" aria-label="Remove">${ic('close')}</button></span>`).join(''); b.querySelectorAll('[data-rm]').forEach(x => x.onclick = () => { photos.splice(+x.dataset.rm, 1); pics(); }); };
  f.querySelectorAll('[data-add]').forEach(inp => inp.onchange = async () => {
    for (const x of [...inp.files]) { if (photos.length >= 8) { toast('8 photos at most'); break; } try { photos.push(await shrinkPhoto(x, 1600, .8)); } catch (e) { toast('This photo could not be read'); } }
    inp.value = ''; pics();
  });
  f.onsubmit = async ev => {
    ev.preventDefault(); const b = $('button[type=submit]', f), d = Object.fromEntries(new FormData(f).entries());
    const body = { ...d, service_need: d.need === '*' ? d.own : d.need, uuid, kind: war ? 'warranty' : 'phone', ...(id ? { id } : {}) }; delete body.need; delete body.own;
    busy(b, true, 'Saving…');
    try {
      const r = await post('svc_save', body); let bad = '';
      for (const [i, p] of photos.entries()) { busy(b, true, `Photo ${i + 1} of ${photos.length}…`); try { await post('svc_file_add', { id: r.id, name: 'photo.jpg', file: p }); } catch (e) { bad = 'The job is saved, but a photo was not: ' + e.message; break; } }
      toast(bad || r.warn || (id ? 'Saved' : r.mailed ? r.job.no + ' saved · email sent' : r.job.no + ' saved'));
      if (id) return appBack();
      stack.pop(); go('#/service/' + r.id);   // Back goes to the list, not to the empty form
    } catch (e) { toast(e.message); busy(b, false); }
  };
}

// ------------------------------------------------------------------ the shop's records, and units at the company
/** Search box: a serial number, bill number or product. wfWire(root, use) calls use(row) with the chosen one. */
const wfHtml = () => `<div class="field" style="margin:0"><span class="svscan"><input id="wfq" type="search" placeholder="Serial number, bill number or product" autocapitalize="characters" autocomplete="off" enterkeyhint="search">${nativeHas('scanCode') ? `<button type="button" class="icon-btn" id="wfsc" aria-label="Scan the number">${ic('scan')}</button>` : ''}</span></div>
  <p class="small muted" style="margin:6px 0 0">It fills in the product, the bill and the warranty. You can also type them below.</p><div id="wfl" role="status"></div>`;
function wfWire(root, use) {
  const q = $('#wfq', root), out = $('#wfl', root); let seq = 0;
  const run = async () => {
    const v = q.value.trim(), my = ++seq; if (v.length < 2) { out.innerHTML = ''; return; }
    let r; try { r = (await api('svc_lookup', { q: v })).rows; } catch (e) { if (my === seq) out.innerHTML = `<p class="small due">${esc(e.message)}</p>`; return; }
    if (my !== seq || !out.isConnected) return;
    out.innerHTML = r.length ? `<div class="list" style="box-shadow:none;margin:8px 0 0">${r.map((u, i) => `<button type="button" class="row" data-i="${i}"><span class="grow"><div class="t" translate="no">${esc(u.product)}${u.serial ? ' · ' + esc(u.serial) : ''}</div><div class="d">${esc(u.text)}${u.away ? `<br><span class="due">At the company since ${dmy(u.away.sent_on)}</span>` : ''}${u.job ? `<br><span class="due">Already taken in: ${esc(u.job.no)}</span>` : ''}</div></span>
      ${u.state ? `<span class="badge ${u.state === 'over' ? 'out' : 'ok'}">${u.state === 'over' ? 'Over' : 'Warranty'} ${dmy(u.warranty_until)}</span>` : ''}</button>`).join('')}</div>` : '<p class="small muted" style="margin:8px 0 0">Nothing found in your bills or products. Type the details below.</p>';
    out.querySelectorAll('[data-i]').forEach(b => b.onclick = () => { out.innerHTML = ''; q.value = ''; use(r[+b.dataset.i]); });
  };
  q.oninput = debounce(run); q.onkeydown = e => { if (e.key === 'Enter') { e.preventDefault(); run(); } };
  if ($('#wfsc', root)) $('#wfsc', root).onclick = async () => { const c = await scanCode(); if (c) { q.value = c.trim(); run(); } };
}
/** One unit at the company: what was given, when, and what came back. */
function claimHtml(c, ed) {
  const kv = (k, v) => v ? `<div class="kv"><span>${k}</span><span translate="no">${esc(v)}</span></div>` : '';
  return `<div class="svcl"><div class="svclh"><b translate="no">${esc(c.company)}</b><span class="badge ${c.back_on ? c.outcome === 'rejected' ? 'out' : 'ok' : c.late ? 'out' : 'low'}">${c.back_on ? esc(c.result) : c.days ? c.days + (c.days === 1 ? ' day' : ' days') : 'today'}</span></div>
    ${kv('Serial number given', c.serial)}${kv('Given on', dmy(c.sent_on))}${kv('Complaint number', c.ref)}${kv('Sent by', c.courier)}${kv('Note', c.note)}${c.back_on ? kv('Came back on', dmy(c.back_on)) + kv('New serial number', c.new) + kv('Amount', c.amount > 0 ? inr2(c.amount) : '') + kv('Note', c.note_back) : ''}
    ${ed ? `<div class="btns">${c.back_on ? '' : `<button class="btn" data-clb="${c.id}">${ic('bag')}It came back</button>`}<button class="btn light" data-clu="${c.id}">${c.back_on ? 'Correct this' : 'Was not sent'}</button></div>` : ''}</div>`;
}
function claimButtons(root, list, done, jobId = 0) {
  const of = id => list.find(c => c.id === +id);
  root.querySelectorAll('[data-clb]').forEach(b => b.onclick = () => claimBackSheet(of(b.dataset.clb), done, jobId));
  root.querySelectorAll('[data-clu]').forEach(b => b.onclick = async () => {
    const c = of(b.dataset.clu);
    if (!await ask(c.back_on ? 'Mark it as still at the company? What came back is removed.' : 'It was never sent? The entry is removed.')) return;
    try { const r = await post(c.back_on ? 'svc_claim_undo' : 'svc_claim_off', { claim_id: c.id, id: jobId }); toast('Saved'); done(r); } catch (e) { toast(e.message); }
  });
}
/** A unit goes to the company: of a job, or (j = null) the shop's own stock. */
async function claimSendSheet(j, done) {
  let F; try { F = await svcFormData(); } catch (e) { return toast(e.message); }
  const sup = j && j.record ? j.record.supplier_id : 0, uuid = rcUuid();
  const card = sheet(`<h3>${ic('truck')}Send to the company</h3>${j ? `<p class="small muted" style="margin:-8px 0 12px" translate="no">${esc(j.device)} · ${esc(j.name)}</p>` : `<p class="small muted" style="margin:-8px 0 12px">For your own faulty stock. For a customer, open the claim and send it from there.</p>${wfHtml()}`}<form${j ? '' : ' style="margin-top:12px"'}>
    ${j ? '' : '<input type="hidden" name="item_id"><label class="field"><span>Product</span><input name="product" maxlength="180" required></label>'}
    <label class="field"><span>Serial number given</span><input name="serial" maxlength="80" autocapitalize="characters" value="${esc(j ? j.imei : '')}"></label>
    ${F.suppliers.length ? `<label class="field"><span>Supplier</span><select name="supplier_id"><option value="">Another company</option>${F.suppliers.map(s => `<option value="${s.id}" ${s.id === sup ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select></label>` : ''}
    <label class="field" id="clco"${sup ? ' hidden' : ''}><span>Company or distributor</span><input name="company" maxlength="150"></label>
    <div class="sv2"><label class="field"><span>Given on</span><input name="sent_on" type="date" required max="${svcToday()}" value="${svcToday()}"></label><label class="field"><span>Complaint no.</span><input name="ref_no" maxlength="80"></label></div>
    <label class="field"><span>Sent by (courier, docket or person)</span><input name="courier" maxlength="150"></label>
    <label class="field"><span>Private note</span><input name="note" maxlength="500"></label>
    ${j ? '<p class="small muted" style="margin:0 0 12px">The customer sees "Sent to the company", not the name.</p>' : ''}<button class="btn" type="submit">${ic('check')}Save as sent</button></form>`);
  const E = $('form', card).elements, co = () => { $('#clco', card).hidden = !!(E.supplier_id && E.supplier_id.value); };
  if (E.supplier_id) E.supplier_id.onchange = co;
  if (!j) { E.product.oninput = () => { E.item_id.value = ''; }; wfWire(card, u => { E.item_id.value = u.item_id || ''; E.product.value = u.product; E.serial.value = u.serial; if (E.supplier_id && u.supplier_id) { E.supplier_id.value = String(u.supplier_id); co(); } }); }
  sheetForm(card, 'svc_claim_send', r => { toast('Marked as sent'); done(r); }, () => ({ id: j ? j.id : 0, uuid }));
}
async function claimBackSheet(c, done, jobId) {
  let F; try { F = await svcFormData(); } catch (e) { return toast(e.message); }
  const card = sheet(`<h3>${ic('bag')}What came back?</h3><p class="small muted" style="margin:-8px 0 12px" translate="no">${esc(c.product)}${c.serial ? ' · ' + esc(c.serial) : ''}<br>${esc(c.company)}</p><form>
    <div class="field clout">${chipGroup('outcome', Object.entries(F.outcomes), '')}</div>
    <label class="field" id="clnew" hidden><span>New serial number</span><span class="svscan"><input name="serial_in" maxlength="80" autocapitalize="characters" autocomplete="off">${nativeHas('scanCode') ? `<button type="button" class="icon-btn" id="clsc" aria-label="Scan the number">${ic('scan')}</button>` : ''}</span></label>
    <label class="field" id="clamt" hidden><span>Amount ₹</span><input name="amount" inputmode="decimal"></label>
    <label class="field"><span>Came back on</span><input name="back_on" type="date" required min="${esc(c.sent_on)}" max="${svcToday()}" value="${svcToday()}"></label>
    <label class="field"><span>Private note</span><input name="note" maxlength="500"></label>
    ${c.job_id ? '' : '<p class="small muted" id="clcr" style="margin:0 0 12px" hidden>The stock count does not change here. Enter a purchase return for the credit.</p>'}<button class="btn" type="submit">${ic('check')}Save</button></form>`);
  const E = $('form', card).elements;
  wireChips(card, (k, o) => { $('#clnew', card).hidden = o !== 'replaced'; E.serial_in.required = o === 'replaced' && !!c.serial; $('#clamt', card).hidden = !['credit', 'repaired'].includes(o); if ($('#clcr', card)) $('#clcr', card).hidden = o !== 'credit'; });
  if ($('#clsc', card)) $('#clsc', card).onclick = async e => { e.preventDefault(); const x = await scanCode(); if (x) E.serial_in.value = x.trim(); };
  sheetForm(card, 'svc_claim_back', r => { toast('Saved'); done(r); }, () => ({ claim_id: c.id, id: jobId || 0 }));
}
let claimFilter = 'out';
/** Everything at the company, how long it is away, and what came back. */
async function claimList() {
  const main = frame('service', { back: true, title: 'Sent to company', sub: 'Which number, when, what came back' });
  if (!svcOn()) return svcNo(main);
  let q = '', seq = 0;
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="Serial number, product, company or customer"></div><div class="chips" id="ks"></div><div id="res"><div class="spin"></div></div>
    ${svcEdit() ? `<button class="fab" id="addcl" aria-label="Send a unit">${ic('plus')}</button>` : ''}`;
  const load = async () => {
    const res = $('#res'), my = ++seq;
    try {
      const r = await api('svc_claims', { f: q ? 'all' : claimFilter, q }); if (my !== seq || !res.isConnected) return;
      $('#ks').innerHTML = r.filters.filter(([k, , n]) => n || ['out', 'all', claimFilter].includes(k)).map(([k, l, n]) => `<button class="chip ${k === claimFilter ? 'on' : ''}" data-k="${k}">${esc(l)}${n ? ' · ' + n : ''}</button>`).join('');
      $('#ks').querySelectorAll('[data-k]').forEach(b => b.onclick = () => { claimFilter = b.dataset.k; load(); });
      res.innerHTML = (r.counts.late && claimFilter === 'out' && !q ? `<p class="small due" style="margin:0 0 10px">${r.counts.late} at the company for more than ${r.late_days} days</p>` : '')
        + (r.rows.length ? r.rows.map(c => `<div class="card"><div class="t" style="font-weight:700" translate="no">${esc(c.product)}</div><p class="small muted" style="margin:2px 0 8px">${esc(c.no)} · ${c.job_id ? `<a href="#/service/${c.job_id}">${esc(c.customer)} · ${esc(c.job_no)}</a>` : 'our stock'}</p>${claimHtml(c, svcEdit())}</div>`).join('') : `<div class="card empty">${ic('truck')}<p>${q ? 'Nothing found' : claimFilter === 'out' ? 'Nothing is at the company now' : 'Nothing here yet'}</p></div>`);
      claimButtons(res, r.rows, load);
    } catch (e) { if (my === seq) showError(res, e, load); }
  };
  $('#q').oninput = debounce(e => { q = e.target.value.trim(); load(); });
  if ($('#addcl')) $('#addcl').onclick = () => claimSendSheet(null, load);
  load();
}

// ------------------------------------------------------------------ labels: product, customer, supplier, service job
const LABEL_T = { product: 'Product label', customer: 'Customer label', supplier: 'Supplier label', job: 'Service label' };
const LABEL_OFF = ['shop', 'brand', 'part', 'address'];   // not on the label until switched on
async function labelSheet(kind, id) {
  let r;
  const read = async make => {
    if (kind !== 'product') return api('label_info', { kind, id });
    const x = make ? await post('item_barcode', { id, make: 1 }) : await api('item_barcode', { id });
    return { ...x, sub: [['part', W('code'), x.part], ['price', x.mrp > 0 ? 'MRP' : 'Price', x.label_price]].filter(s => s[2]) };
  };
  try { r = await read(); } catch (e) { return toast(e.message); }
  if (!r.code) {   // a product without a barcode
    const c = sheet(`<h3>${ic('barcode')}${LABEL_T[kind]}</h3><p style="margin:0 0 10px">${esc(r.name)} has no barcode yet.</p>${r.can_make ? `<button class="btn" id="lbmk">${ic('barcode')}Make a barcode</button><p class="small muted" style="margin:8px 0 0">It is saved with the product, so scanning the label finds it.</p>` : '<p class="small muted">Ask the admin: making a barcode needs "Edit products".</p>'}`);
    if ($('#lbmk', c)) $('#lbmk', c).onclick = async e => { const b = e.currentTarget; busy(b, true, 'Making…'); try { await read(true); await closeSheet(); labelSheet(kind, id); } catch (x) { toast(x.message); busy(b, false); } };
    return;
  }
  const key = 'label.' + kind, parts = [['shop', 'Shop name', S().shop.name], ['name', 'Name', r.name], ...r.sub], set = store.get(key, {});
  const on = k => k in set ? set[k] : !LABEL_OFF.includes(k), val = k => { const p = parts.find(x => x[0] === k); return p && on(k) ? p[2] : ''; };
  const lines = () => parts.filter(p => !['shop', 'name'].includes(p[0]) && on(p[0])).map(p => p[2]);
  const native = nativeHas('printRaw');
  const card = sheet(`<h3>${ic('barcode')}${LABEL_T[kind]}</h3><div class="bclabel" id="lbp" translate="no"></div>
    <div class="field" style="margin-top:12px"><span>On the label</span><div class="chips lbch">${parts.map(([k, l]) => `<button type="button" class="chip ${on(k) ? 'on' : ''}" data-lb="${k}" aria-pressed="${on(k)}">${esc(l)}</button>`).join('')}</div></div>
    ${native ? `<label class="field"><span>Labels to print</span><input id="lbn" type="number" min="1" max="100" value="1" inputmode="numeric"></label><button class="btn" id="lbpr">${ic('print')}Print on ${printer() ? esc(printer().name) : 'the Bluetooth printer'}</button>` : ''}
    <div class="btns"><button class="btn light" id="lbsh">${ic('share')}Share</button><button class="btn light" id="lbsv">${ic('download')}Save picture</button></div>
    <p class="small muted" style="margin:10px 0 0">Scan it in Search to open ${kind === 'product' ? 'the product' : kind === 'job' ? 'the service job' : 'the ' + kind}.</p>`);
  const draw = () => { $('#lbp', card).innerHTML = `${val('shop') ? `<small>${esc(val('shop'))}</small>` : ''}${val('name') ? `<b>${esc(val('name'))}</b>` : ''}<img src="${r.svg}" alt="${esc(r.code)}">${lines().map(t => `<span>${esc(t)}</span>`).join('')}`; };
  draw();
  card.querySelectorAll('[data-lb]').forEach(b => b.onclick = () => { const k = b.dataset.lb, v = !on(k); set[k] = v; store.set(key, set); b.classList.toggle('on', v); b.setAttribute('aria-pressed', v); draw(); });
  const picture = async () => {
    const img = await loadImg(r.svg); if (!img) throw new Error('Could not draw the label');
    const WD = 600, { g, font, text, fit, wrap, done } = painter(WD, 900); let y = 20;
    g.fillStyle = '#ffffff'; g.fillRect(0, 0, WD, 900);
    if (val('shop')) { font(600, 24); y += 26; text(fit(val('shop'), 550), 300, y, 'center', '#374151'); y += 8; }
    if (val('name')) { font(800, 34); for (const t of wrap(val('name'), 550, 2)) { y += 40; text(t, 300, y, 'center', '#000000'); } y += 8; }
    const w = 500, h = Math.min(230, Math.round(w * img.height / img.width)); g.drawImage(img, 50, y + 10, w, h); y += h + 14;
    font(600, 26); for (const t of lines()) { y += 34; text(fit(t, 550), 300, y, 'center', '#000000'); }
    return done(y + 26);
  };
  const file = 'label-' + String(r.code).replace(/[^\w-]+/g, '-') + '.png';
  $('#lbsh', card).onclick = async () => { try { sharePicture(await picture(), file, '', ''); } catch (e) { toast(e.message); } };
  $('#lbsv', card).onclick = async () => { try { savePicture(await picture(), file); } catch (e) { toast(e.message); } };
  if ($('#lbpr', card)) $('#lbpr', card).onclick = async () => {
    if (!printer()) { toast('Choose your Bluetooth printer'); return pickPrinter(); }
    const n = Math.max(1, Math.min(100, +$('#lbn', card).value || 1)), WD = printer().width || 32, e = Esc(WD), b = $('#lbpr', card);
    const plain = t => /[\x21-\x7E]/.test(String(t).replace(/₹/g, 'Rs.').normalize('NFKD').replace(/[^\x20-\x7E]/g, ''));   // the printer has English letters only
    if (val('name') && !plain(val('name'))) toast('This printer has English letters only: the name is left out. Use Share to print the picture.');
    for (let i = 0; i < n; i++) {
      e.align('c'); if (val('shop') && plain(val('shop'))) e.text(val('shop').slice(0, WD));
      if (val('name') && plain(val('name'))) e.bold(true).text(val('name').slice(0, WD * 2)).bold(false);
      e.barcode(r.code); for (const t of lines()) if (plain(t)) e.text(t.slice(0, WD * 2)); e.feed(2);
    }
    e.cut(); busy(b, true, 'Printing…');
    try { await printBytes(e.bytes()); toast(n + ' label' + (n === 1 ? '' : 's') + ' printed'); } catch (x) { toast(x.message); } finally { busy(b, false); }
  };
}

function serviceRoutes() {
  routes.service = (arg, b) => {
    const m = /^edit-(\d+)$/.exec(arg || '');
    if (!arg || arg === 'warranty' || arg === 'new') svcAt = arg === 'warranty' || b === 'warranty' ? 'warranty' : 'phone';
    return arg === 'new' ? svcEditor(0) : arg === 'company' ? claimList() : m ? svcEditor(+m[1]) : arg && arg !== 'warranty' ? svcView(+arg) : svcList();
  };
}
