/*
 * App 1.63 — designs: the GST bill, the receipt and the receipt picture for WhatsApp (Settings → Bill and receipt designs).
 * The lists and the rules come from the website (includes/doc_designs.php). The WhatsApp pictures are drawn here, on the phone.
 * Enterprise and Premium: five designs each. Premium: some more.
 */
const WA_SKINS = {   // key: [name, level (0 all, 1 Enterprise, 2 Premium), colours]
  classic: ['Classic', 0, () => ({ brand: accentHex() })],
  band: ['Colour head', 1, () => ({ brand: '#0f766e', hi: '#f59e0b' })],
  ticket: ['Ticket', 1, () => ({ brand: '#1d4ed8', page: '#dbe4f5', x: 44 })],
  simple: ['Simple', 1, () => ({ brand: '#111827', on: '#111827', x: 30 })],
  soft: ['Soft green', 1, () => ({ bg: '#eefaf1', brand: '#166534', ink: '#12351f', mute: '#4d6b57', line: '#cfe8d6', dash: '#a9d3b5', faint: '#ddf1e3' })],
  night: ['Night blue', 2, () => ({ bg: '#0d1b3e', brand: '#35d6c6', on: '#06222a', ink: '#f2f6ff', mute: '#a9b9e2', line: '#27396f', dash: '#40558f', faint: '#1c2c5c', red: '#ff9a9a', green: '#5fe0a0' })],
  royal: ['Royal gold', 2, () => ({ bg: '#fffcf4', brand: '#0b1f4b', on: '#f3d78d', ink: '#15213f', mute: '#6d6a5c', line: '#e6dabb', dash: '#c9a24b', faint: '#f3ebd6', x: 40 })],
  aurora: ['Aurora', 2, () => ({ brand: '#1747a6', hi: '#0fa3a3', ink: '#0f1b33', mute: '#5b6a86' })],
};
let waUse = '';   // chosen while sending (this picture only)
const waKeys = () => Object.keys(WA_SKINS).filter(k => WA_SKINS[k][1] <= (uiInfo().level || 0));
const waKey = () => { const k = waUse || uiInfo().wa; return WA_SKINS[k] && (waKeys().includes(k) || waUse) ? k : 'classic'; };
/** Colours and edges of the chosen design. */
function picSkin() {
  const k = waKey();
  return { key: k, bg: '#ffffff', ink: '#111827', mute: '#5f6876', line: '#e5e7eb', dash: '#cbd5e1', faint: '#f1f5f9', on: '#ffffff', red: '#dc2626', green: '#15803d', x: 26, ...WA_SKINS[k][2]() };
}
const roundLogo = (P, img, x, y, hh, maxW, plate) => {
  const ww = Math.min(maxW, img.width * hh / img.height), h2 = img.height * ww / img.width;
  if (plate) P.rrect(x, y, ww + 14, hh + 12, 12, '#ffffff');
  P.g.drawImage(img, x + (plate ? 7 : 0), y + (plate ? 6 : 0) + (hh - h2) / 2, ww, h2);
  return ww + (plate ? 14 : 0);
};
/** Page, shop head and title of a receipt picture; returns y under the title. */
async function slipHead(P, shop, W, X, title, C) {
  const { g, font, text, fit, wrap, rrect, rule } = P, logo = await loadImg(shop.logo);
  P.lineC = C.line;
  g.fillStyle = C.page || C.bg; g.fillRect(0, 0, W, 1e5);
  if (C.key === 'ticket') { g.fillStyle = '#ffffff'; g.fillRect(16, 16, W - 32, 1e5); g.fillStyle = C.brand; g.fillRect(16, 16, W - 32, 10); }
  font('400', 13);
  const addr = shop.address ? wrap(shop.address, W - 2 * X - (['band', 'aurora', 'simple'].includes(C.key) ? 100 : 0), 2) : [];
  const contact = [shop.phone && tr('Ph: ') + shop.phone, shop.gstin && 'GSTIN: ' + shop.gstin].filter(Boolean).join('  ·  ');
  let y;
  if (C.key === 'band' || C.key === 'aurora') {   // shop on the left, on colour
    const H = 74 + addr.length * 19 + (contact ? 19 : 0);
    if (C.key === 'band') { g.fillStyle = C.brand; g.fillRect(0, 0, W, H); g.fillStyle = C.hi; g.fillRect(0, H, W, 6); }
    else {
      const lg = g.createLinearGradient(0, 0, W, H); lg.addColorStop(0, '#13369c'); lg.addColorStop(1, '#0fa3a3');
      g.fillStyle = lg; g.beginPath(); g.moveTo(0, 0); g.lineTo(W, 0); g.lineTo(W, H - 4); g.bezierCurveTo(W * .7, H + 26, W * .35, H - 22, 0, H + 12); g.closePath(); g.fill();
      for (const [x, yy, r] of [[W - 40, 0, 110], [W - 130, -20, 70]]) { g.fillStyle = 'rgba(255,255,255,.09)'; g.beginPath(); g.arc(x, yy, r, 0, 7); g.fill(); }
    }
    const lw = logo ? roundLogo(P, logo, X, 24, 50, 80, true) + 16 : 0;
    font('800', 24); y = 48; text(fit(shop.name, W - 2 * X - lw), X + lw, y, 'left', '#fff');
    font('400', 13); y += 3; for (const l of addr) { y += 19; text(l, X + lw, y, 'left', 'rgba(255,255,255,.92)'); }
    if (contact) { y += 19; text(fit(contact, W - 2 * X - lw), X + lw, y, 'left', '#fff'); }
    y = H + 12;
  } else if (C.key === 'simple') {
    y = 34; if (logo) roundLogo(P, logo, W - X - Math.min(76, logo.width * 50 / logo.height), 26, 50, 76, false);
    font('800', 27); y += 20; text(fit(shop.name, W - 2 * X - 96), X, y, 'left', C.ink);
    font('400', 13); for (const l of addr) { y += 19; text(l, X, y, 'left', C.mute); }
    if (contact) { y += 19; text(fit(contact, W - 2 * X), X, y, 'left', C.mute); }
    y += 18; g.fillStyle = C.ink; g.fillRect(X, y, W - 2 * X, 2.5);
    font('800', 19); y += 33; text(title, X, y, 'left', C.ink); return y;
  } else {
    y = C.key === 'ticket' ? 44 : 26;
    if (C.key === 'classic') { g.fillStyle = C.brand; g.fillRect(0, 0, W, 8); }
    const top = C.key === 'royal' || C.key === 'night' ? 62 + (logo ? 78 : 0) + addr.length * 19 + (contact ? 19 : 0) : 0;
    if (C.key === 'royal') { g.fillStyle = C.brand; g.fillRect(16, 16, W - 32, top); g.fillStyle = C.dash; g.fillRect(16, 16 + top, W - 32, 3); y = 34; }
    if (C.key === 'night') { const r = g.createRadialGradient(W, 0, 0, W, 0, 420); r.addColorStop(0, 'rgba(53,214,198,.38)'); r.addColorStop(1, 'rgba(53,214,198,0)'); g.fillStyle = r; g.fillRect(0, 0, W, 440); const q = g.createRadialGradient(0, 0, 0, 0, 0, 380); q.addColorStop(0, 'rgba(47,99,255,.5)'); q.addColorStop(1, 'rgba(47,99,255,0)'); g.fillStyle = q; g.fillRect(0, 0, W, 400); }
    const onC = C.key === 'royal', plate = onC || C.key === 'night' || C.key === 'soft';
    if (logo) { const hh = 58, ww = Math.min(170, logo.width * hh / logo.height); roundLogo(P, logo, (W - ww - (plate ? 14 : 0)) / 2, y, hh, 170, plate); y += hh + (plate ? 20 : 12); }
    font('800', 25); y += 24; text(fit(shop.name, W - 2 * X), W / 2, y, 'center', onC ? C.on : C.ink);
    font('400', 13); for (const l of addr) { y += 19; text(l, W / 2, y, 'center', onC ? '#ffffff' : C.mute); }
    if (contact) { y += 19; text(fit(contact, W - 2 * X), W / 2, y, 'center', onC ? '#ffffff' : C.mute); }
    if (onC) y = 16 + top + 4;
    else if (C.key === 'ticket') { y += 24; P.notch = y; rule(X - 10, W - X + 10, y, C.dash, true); }
    else { y += 18; if (C.key !== 'soft' && C.key !== 'night') rule(X, W - X, y, C.dash, true); else y -= 6; }
  }
  if (C.key === 'soft') { font('700', 14); const tw = g.measureText(title).width + 36; y += 8; rrect((W - tw) / 2, y, tw, 30, 15, C.brand); text(title, W / 2, y + 20, 'center', '#fff'); return y + 32; }
  font('700', 15); y += 27; text(title, W / 2, y, 'center', C.key === 'night' ? C.brand : C.key === 'royal' ? '#8a6a1c' : C.brand);
  return y;
}
/** The bar behind the total. */
function picBar(P, x, y, w, h, C) {
  const { g, rrect } = P;
  if (C.key === 'simple') { g.fillStyle = C.ink; g.fillRect(x, y, w, 2.5); g.fillRect(x, y + h - 2.5, w, 2.5); return; }
  if (C.key === 'ticket') { g.save(); g.setLineDash([7, 5]); rrect(x, y, w, h, 14, C.brand); g.restore(); return; }
  if (C.key === 'aurora') { const l = g.createLinearGradient(x, 0, x + w, 0); l.addColorStop(0, C.brand); l.addColorStop(1, C.hi); rrect(x, y, w, h, 16, l); return; }
  rrect(x, y, w, h, C.key === 'soft' ? h / 2 : C.key === 'band' || C.key === 'royal' ? 6 : 12, C.brand);
  if (C.key === 'royal') rrect(x + 4, y + 4, w - 8, h - 8, 4, null, C.dash);
}
/** Frame, cut edges, then the picture. */
function picDone(P, y, W, C) {
  const { g } = P;
  if (C.key === 'royal') { y += 22; g.strokeStyle = C.dash; g.lineWidth = 3; g.strokeRect(8, 8, W - 16, y - 16); g.lineWidth = 1; g.strokeRect(14, 14, W - 28, y - 28); }
  if (C.key === 'band') { y += 4; g.fillStyle = C.brand; g.fillRect(0, y - 8, W, 8); }
  if (C.key === 'aurora') { y += 4; const l = g.createLinearGradient(0, 0, W, 0); l.addColorStop(0, C.brand); l.addColorStop(1, C.hi); g.fillStyle = l; g.fillRect(0, y - 8, W, 8); }
  if (C.key === 'ticket') {
    y += 30; g.fillStyle = C.page;
    if (P.notch) for (const x of [16, W - 16]) { g.beginPath(); g.arc(x, P.notch, 13, 0, 7); g.fill(); }
    const base = y - 16; g.fillRect(0, base, W, 60);
    for (let x = 16; x < W - 16; x += 22) { g.beginPath(); g.moveTo(x, base + 1); g.lineTo(x + 11, base - 11); g.lineTo(x + 22, base + 1); g.closePath(); g.fill(); }
  }
  return P.done(y);
}
/** Designs to choose from while sending a picture; draw() makes it again with waUse. */
const waChipsHtml = () => waKeys().length < 2 ? '' : `<div class="wadz" data-wadz>${waKeys().map(k => `<button type="button" class="chip ${k === waKey() ? 'on' : ''}" data-wa="${k}">${WA_SKINS[k][0]}</button>`).join('')}</div>`;
function waChipsWire(card, draw) {
  card.querySelectorAll('[data-wa]').forEach(b => b.onclick = async () => {
    waUse = b.dataset.wa; card.querySelectorAll('[data-wa]').forEach(x => x.classList.toggle('on', x === b));
    try { $('.pic', card).src = await draw(); } catch (e) { toast('Could not draw the receipt'); } finally { waUse = ''; }
  });
}
/** A sample payment receipt in one design, with the shop's own name and logo. */
async function waSample(k) {
  waUse = k;
  try { return await custSlipPicture({ shop: { name: S().shop.name, logo: waSample.logo || '', phone: '90000 00001', address: waSample.address || '' }, no: 'RC-118', date: ymd(new Date()), time: '5:30 PM', customer: 'Anand Two Wheelers', phone: '90000 00011', before: 12450, amount: 5000, balance: 7450, mode: 'UPI' }); }
  finally { waUse = ''; }
}

// ------------------------------------------------------------------ Settings → Bill and receipt designs
let dzTab = 'bill';
async function designsPage(main) {
  let r, shop = null;
  try { r = await api('designs'); shop = (await api('company_full')).company; } catch (e) { return showError(main, e, () => designsPage(main)); }
  waSample.address = shop && shop.fields ? (shop.fields.company_address || '').replace(/\s+/g, ' ') : '';
  const TIPS = { bill: 'The A4 bill for printing and sending as PDF. Saved bills are made again in the new design.', receipt: 'The small 80 mm receipt. A Bluetooth printer prints the ordinary receipt.', wa: 'The picture sent on WhatsApp for a bill or a payment. You can also change it while sending.' };
  const tag = d => `${d.on ? `<span class="tg">${ic('check')}In use</span>` : d.locked ? `<span class="tg l">${ic('lock')}${d.level > 1 ? 'Premium' : 'Enterprise'}</span>` : d.level > 1 ? '<span class="tg g">Premium</span>' : ''}`;
  const draw = () => {
    main.innerHTML = `<div class="ptabs" role="tablist">${[['bill', 'Bill'], ['receipt', 'Receipt'], ['wa', 'WhatsApp']].map(([k, l]) => `<button type="button" data-t="${k}" class="${k === dzTab ? 'on' : ''}">${l}</button>`).join('')}</div>
      <p class="small muted" style="margin:0 2px 12px">${TIPS[dzTab]}</p>
      <div class="dzs ${dzTab}">${r[dzTab].map((d, i) => `<button type="button" class="dzb ${d.on ? 'on' : ''} ${d.locked ? 'lk' : ''}" style="--d:${i}" data-k="${d.key}"><span class="im">${d.img ? `<img src="${esc(d.img)}" alt="" loading="lazy">` : ''}${tag(d)}</span><b>${esc(d.name)}</b><small>${esc(d.about)}</small></button>`).join('')}</div>
      ${r.level < 1 ? `<div class="locked" style="margin-top:14px">${ic('lock')}More designs come with the Enterprise edition, and the gold and colour ones with Premium.</div>` : ''}`;
    main.querySelectorAll('[data-t]').forEach(b => b.onclick = () => { dzTab = b.dataset.t; draw(); });
    main.querySelectorAll('[data-k]').forEach(b => b.onclick = () => open(r[dzTab].find(d => d.key === b.dataset.k)));
    if (dzTab === 'wa') (async () => { for (const d of r.wa) { if (!main.isConnected || dzTab !== 'wa') return; d.img = d.img && d.img.startsWith('data:') ? d.img : await waSample(d.key); const im = $(`[data-k="${d.key}"] .im`, main); if (im) im.innerHTML = `<img src="${d.img}" alt="">` + tag(d); } })();
  };
  const open = d => {
    const kind = dzTab, card = sheet(`<h3>${esc(d.name)}</h3>${d.img ? `<img class="dzprev" src="${esc(d.img)}" alt="">` : ''}<p class="small muted">${esc(d.about)}</p>
      <div class="sheet-acts">${d.on ? `<button class="btn light" data-close>${ic('check')}In use</button>` : d.locked ? `<div class="locked">${ic('lock')}${d.level > 1 ? 'This design comes with the Premium edition.' : 'This design comes with the Enterprise edition and above.'}</div>` : `<button class="btn" id="dzu">${ic('check')}Use this design</button>`}</div>`);
    if ($('#dzu', card)) $('#dzu', card).onclick = async e => {
      busy(e.currentTarget, true, 'Saving…');
      try { const was = r.wa; r = await post('designs_save', { kind, key: d.key }); r.wa.forEach(x => { const o = was.find(y => y.key === x.key); if (o) x.img = o.img; }); S().ui = r.ui; saveShops(); await closeSheet(); draw(); toast(`${d.name} is in use`); }
      catch (x) { toast(x.message); busy($('#dzu', card), false); }
    };
  };
  draw();
}
