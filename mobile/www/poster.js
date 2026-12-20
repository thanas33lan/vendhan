/*
 * App 1.63 — posters (Premium): a product, or only words, as a picture for WhatsApp status, Instagram, Facebook (post, cover,
 * profile), a flex banner in feet, or any exact width × height. Drawn on the phone; nothing is sent until the person shares it.
 * Starts from a finished design; then everything can be touched and changed: words, letters (English and Tamil apart), colour, size,
 * turn. More words, photos, badges and shapes can be added. Undo, redo, own designs kept on the phone.
 */
const POSTER_SIZES = [   // [key, name, size text, width, height]
  ['status', 'WhatsApp status', '1080 × 1920', 1080, 1920], ['wa', 'WhatsApp poster', '1080 × 1350', 1080, 1350],
  ['ig', 'Instagram post', '1080 × 1080', 1080, 1080], ['ig4', 'Instagram tall post', '1080 × 1350', 1080, 1350],
  ['story', 'Instagram story', '1080 × 1920', 1080, 1920], ['fb', 'Facebook post', '1200 × 630', 1200, 630],
  ['fbc', 'Facebook cover', '1702 × 630', 1702, 630], ['fbp', 'Facebook profile', '1080 × 1080, round', 1080, 1080],
];
const FLEX_SIZES = [[6, 3], [8, 4], [10, 4], [4, 3], [3, 6], [2, 5]];   // feet
/** 'status' | 'f6x3' (feet) | 'c1200x800' (pixels) → {key, name, w, h, sub, round} */
function posterSize(k) {
  const z = POSTER_SIZES.find(x => x[0] === k); if (z) return { key: k, name: z[1], sub: z[2], w: z[3], h: z[4], round: k === 'fbp' };
  const m = /^([fc])([\d.]+)x([\d.]+)$/.exec(k || ''); if (!m) return posterSize('status');
  const a = +m[2], b = +m[3];
  if (m[1] === 'c') return { key: k, name: 'Own size', sub: `${a} × ${b}`, w: Math.round(a), h: Math.round(b) };
  const s = Math.min(4800 / Math.max(a, b), Math.sqrt(12e6 / (a * b))); /* large enough for the flex printer, small enough for the phone */ return { key: k, name: `Flex ${a} × ${b} ft`, sub: `${Math.round(a * s)} × ${Math.round(b * s)}`, w: Math.round(a * s), h: Math.round(b * s), flex: true };
}
const POSTER_COLORS = [   // dark, strong, bright
  ['#0a2472', '#1d5cff', '#ffc83d'], ['#8a0f24', '#e5233d', '#ffd23f'], ['#05443f', '#0c9a90', '#ffd166'], ['#0b4727', '#1a9b50', '#ffe14d'], ['#7c2d00', '#f26a0f', '#ffe08a'], ['#34106b', '#8438ec', '#ffcf4a'],
];
const GOLD = '#e9c877', BAL = '"Baloo Thambi 2", "Noto Sans Tamil", sans-serif', FIG = 'Figtree, "Baloo Thambi 2", sans-serif', PLAY = '"Playfair Display", "Baloo Thambi 2", serif';
const rad = (g, x, y, r, stops) => { const q = g.createRadialGradient(x, y, 0, x, y, r); stops.forEach(([o, c]) => q.addColorStop(o, c)); return q; };
const lin = (g, x1, y1, x2, y2, stops) => { const q = g.createLinearGradient(x1, y1, x2, y2); stops.forEach(([o, c]) => q.addColorStop(o, c)); return q; };
const circle = (g, x, y, r, fill) => { g.beginPath(); g.arc(x, y, Math.max(0, r), 0, 7); g.fillStyle = fill; g.fill(); };
const rr = (g, x, y, w, h, r) => { r = Math.max(0, Math.min(r, w / 2, h / 2)); g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r); g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath(); };
const star = (g, x, y, r, n, inner, fill) => { g.beginPath(); for (let i = 0; i < n * 2; i++) { const a = Math.PI * i / n - Math.PI / 2, q = i % 2 ? r * inner : r; g.lineTo(x + Math.cos(a) * q, y + Math.sin(a) * q); } g.closePath(); g.fillStyle = fill; g.fill(); };
/** Designs: name, letters, colours of the words, how the price looks, and the background. c = [dark, strong, bright], ph = photo box. */
const POSTER_TPL = {
  spot: { name: 'Spotlight', font: BAL, ink: () => '#fff', sub: c => c[2], price: 'pill', bg(g, W, H, c, ph, u) {
    const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2; g.fillStyle = rad(g, x, y, Math.max(W, H) * .8, [[0, c[1]], [.55, c[0]], [1, '#050b22']]); g.fillRect(0, 0, W, H);
    g.save(); g.translate(x, y); g.globalAlpha = .07; for (let i = 0; i < 18; i++) { g.rotate(Math.PI / 9); g.beginPath(); g.moveTo(0, 0); g.lineTo(W + H, -(W + H) * .07); g.lineTo(W + H, (W + H) * .07); g.fillStyle = '#fff'; g.fill(); } g.restore();
    g.globalAlpha = .28; circle(g, x, y, Math.min(ph.w, ph.h) * .56, rad(g, x, y, Math.min(ph.w, ph.h) * .56, [[0, '#fff'], [1, 'rgba(255,255,255,0)']])); g.globalAlpha = 1; } },
  split: { name: 'Two colours', font: FIG, ink: c => c[0], sub: c => c[1], price: 'bar', paper: true, bg(g, W, H, c, ph, u, B) {
    g.fillStyle = '#ffffff'; g.fillRect(0, 0, W, H); const wide = W > H * 1.35, l = B.foot && W > H * .66 ? .5 : .6, q = l - (l < .6 ? .13 : .2), e = .018; g.beginPath();
    if (wide) { g.moveTo(W * .62, 0); g.lineTo(W, 0); g.lineTo(W, H); g.lineTo(W * .52, H); } else { g.moveTo(0, H * l); g.lineTo(W, H * q); g.lineTo(W, H); g.lineTo(0, H); }
    g.closePath(); g.fillStyle = lin(g, 0, H * .4, W, H, [[0, c[1]], [1, c[0]]]); g.fill();
    g.beginPath(); if (wide) { g.moveTo(W * .60, 0); g.lineTo(W * .62, 0); g.lineTo(W * .52, H); g.lineTo(W * .50, H); } else { g.moveTo(0, H * (l - e)); g.lineTo(W, H * (q - e)); g.lineTo(W, H * q); g.lineTo(0, H * l); } g.closePath(); g.fillStyle = c[2]; g.fill(); } },
  burst: { name: 'Big offer', font: BAL, ink: c => c[0], sub: c => c[1], price: 'star', bg(g, W, H, c, ph, u, B) {
    g.fillStyle = c[2]; g.fillRect(0, 0, W, H); const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2, R = W + H; g.save(); g.translate(x, y); g.fillStyle = 'rgba(255,255,255,.42)';
    for (let i = 0; i < 16; i++) { g.beginPath(); g.moveTo(0, 0); g.arc(0, 0, R, i * Math.PI / 8, i * Math.PI / 8 + Math.PI / 16); g.closePath(); g.fill(); } g.restore();
    circle(g, x, y, Math.min(ph.w, ph.h) * .5, '#fff'); g.fillStyle = c[1]; if (B.foot) { const y2 = B.foot.y - B.foot.h * .35; g.fillRect(0, y2, W, H - y2); } } },
  clean: { name: 'Clean', font: FIG, ink: () => '#101828', sub: () => '#475467', price: 'plain', bg(g, W, H, c, ph) {
    g.fillStyle = '#f6f7fb'; g.fillRect(0, 0, W, H); const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2, r = Math.min(ph.w, ph.h) * .53; g.globalAlpha = .15; circle(g, x, y, r * 1.18, c[1]); g.globalAlpha = 1; circle(g, x, y, r, lin(g, x - r, y - r, x + r, y + r, [[0, c[1]], [1, c[0]]])); } },
  gold: { name: 'Royal gold', font: PLAY, ink: () => '#fff7e0', sub: () => GOLD, price: 'gold', fixed: true, bg(g, W, H, c, ph, u) {
    g.fillStyle = rad(g, W / 2, H * .45, Math.max(W, H) * .75, [[0, '#1b3a86'], [.5, '#0b1f4b'], [1, '#060f28']]); g.fillRect(0, 0, W, H);
    const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2, r = Math.min(ph.w, ph.h) * .52; g.strokeStyle = GOLD; for (const [q, a, w] of [[1, .9, 5], [1.06, .5, 2], [1.14, .25, 2]]) { g.globalAlpha = a; g.lineWidth = w * u; g.beginPath(); g.arc(x, y, r * q, 0, 7); g.stroke(); }
    g.globalAlpha = .22; circle(g, x, y, r, rad(g, x, y, r, [[0, GOLD], [1, 'rgba(233,200,119,0)']])); g.globalAlpha = 1; const m = 22 * u; g.lineWidth = 4 * u; g.strokeRect(m, m, W - 2 * m, H - 2 * m); g.lineWidth = 1.5 * u; g.strokeRect(m * 1.55, m * 1.55, W - 3.1 * m, H - 3.1 * m); } },
  neon: { name: 'Night glow', font: FIG, ink: () => '#ffffff', sub: () => '#a8c2ff', price: 'pill', bg(g, W, H, c, ph, u) {
    g.fillStyle = '#070b1f'; g.fillRect(0, 0, W, H); const M = Math.max(W, H); g.fillStyle = rad(g, 0, 0, M * .6, [[0, c[1] + 'aa'], [1, c[1] + '00']]); g.fillRect(0, 0, W, H); g.fillStyle = rad(g, W, H, M * .6, [[0, '#00b8a999'], [1, '#00b8a900']]); g.fillRect(0, 0, W, H);
    const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2, r = Math.min(ph.w, ph.h) * .5; g.save(); g.shadowColor = c[2]; g.shadowBlur = 60 * u; g.lineWidth = 9 * u; g.strokeStyle = lin(g, x - r, y - r, x + r, y + r, [[0, c[2]], [1, '#35d6c6']]); g.beginPath(); g.arc(x, y, r, 0, 7); g.stroke(); g.restore(); } },
  wave: { name: 'Waves', font: FIG, ink: () => '#ffffff', sub: () => '#ffffff', price: 'pill', bg(g, W, H, c, ph, u, B) {
    g.fillStyle = lin(g, 0, 0, W, H, [[0, c[1]], [1, c[0]]]); g.fillRect(0, 0, W, H); circle(g, W * .92, H * .06, Math.min(W, H) * .3, 'rgba(255,255,255,.09)'); circle(g, W * .05, H * .4, Math.min(W, H) * .2, 'rgba(255,255,255,.07)');
    const wide = W > H * 1.35, top = wide ? .74 : B.foot ? (W < H * .66 ? .6 : .64) : .775, sp = B.foot ? 1 : .5; [[0, .16, '#ffffff'], [.05, .26, '#ffffff'], [.1, 1, '#ffffff']].forEach(([o, a, f], i) => { const y = H * (top + o * sp); g.globalAlpha = a; g.fillStyle = f; g.beginPath(); g.moveTo(0, y); g.bezierCurveTo(W * .3, y - H * .09 + i * H * .02, W * .62, y + H * .09, W, y - H * .025); g.lineTo(W, H); g.lineTo(0, H); g.closePath(); g.fill(); }); g.globalAlpha = 1; }, foot: c => c[0], priceOnWhite: true },
  fest: { name: 'Festival', font: BAL, ink: () => '#fff', sub: c => c[2], price: 'star', bg(g, W, H, c, ph, u) {
    g.fillStyle = lin(g, 0, 0, 0, H, [[0, c[0]], [.6, c[1]], [1, c[0]]]); g.fillRect(0, 0, W, H); const x = ph.x + ph.w / 2, y = ph.y + ph.h / 2, r = Math.min(ph.w, ph.h) * .54;
    g.save(); g.translate(x, y); for (const [n, q, a] of [[24, 1.12, .16], [16, 1, .2], [12, .86, .26]]) { g.globalAlpha = a; g.fillStyle = c[2]; for (let i = 0; i < n; i++) { g.rotate(Math.PI * 2 / n); g.beginPath(); g.ellipse(0, -r * q * .82, r * q * .12, r * q * .24, 0, 0, 7); g.fill(); } } g.restore(); g.globalAlpha = 1;
    const n = Math.max(4, Math.round(W / (190 * u))), s = W / n, f = W / H < .66 ? 1 : .42, b = (f < 1 ? 7 : 11) * u; for (let i = 0; i < n; i++) for (let k = 0; k <= 12; k++) { const t = k / 12, px = (i + t) * s, py = (f < 1 ? 7 : 14) * u + Math.sin(Math.PI * t) * 58 * u * f; circle(g, px, py, b, k % 2 ? '#ff8a00' : '#ffd23f'); circle(g, px - b * .25, py - b * .25, b * .4, 'rgba(255,255,255,.35)'); }
    for (let i = 1; i < n; i++) { g.strokeStyle = '#ffd23f'; g.lineWidth = 2 * u; g.beginPath(); g.moveTo(i * s, 8 * u); g.lineTo(i * s, 92 * u * f); g.stroke(); circle(g, i * s, 98 * u * f, 10 * u * (f < 1 ? .6 : 1), '#ff5a3c'); } } },
};
/** Letters: English and Tamil are chosen apart ("P …" in fresh.css hold only their own letters, so both work in one line). */
const POSTER_EN = { round: ['Round', 'P Baloo'], clean: ['Clean', 'Figtree'], modern: ['Modern', 'P Poppins'], tall: ['Tall', 'P Anton'], script: ['Style', 'P Lobster'], classic: ['Classic', 'Playfair Display'] };
const POSTER_TA = { round: ['பாலூ', BAL.split(',')[0]], plain: ['முக்தா', 'P Mukta Malar'], modern: ['கட்டமரன்', 'P Catamaran'], book: ['நூல்', 'P Noto Serif Tamil'], arima: ['அரிமா', 'P Arima'], fat: ['காயினி', 'P Coiny'], hand: ['கவிவனார்', 'P Kavivanar'] };
const partOf = (p, key) => (p.ex || []).find(e => e.id === key) || (p.mv || {})[key] || {};
function posterFont(p, key, base) {
  const m = partOf(p, key), e = POSTER_EN[m.fe || p.fe], t = POSTER_TA[m.ft || p.ft]; if (!e && !t) return base;
  return `${e ? e[1] : base === BAL ? 'P Baloo' : base === PLAY ? 'Playfair Display' : 'Figtree'}, ${t ? t[1] : BAL.split(',')[0]}, Noto Sans Tamil, sans-serif`;
}
const posterFontsReady = p => Promise.all([p, ...Object.values(p.mv || {}), ...(p.ex || [])].flatMap(m => [POSTER_EN[m.fe] && document.fonts.load('800 20px ' + POSTER_EN[m.fe][1], 'A₹'), POSTER_TA[m.ft] && document.fonts.load('800 20px ' + POSTER_TA[m.ft][1], 'அ')]).filter(Boolean)).catch(() => {});
const hexRgb = h => [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16)), inkOn = h => { const [r, g, b] = hexRgb(h); return r * .299 + g * .587 + b * .114 > 150 ? '#1d1600' : '#ffffff'; };
const posterCol = p => /^#[0-9a-f]{6}$/i.test(p.hex || '') ? ['#' + hexRgb(p.hex).map(v => Math.round(v * .38).toString(16).padStart(2, '0')).join(''), p.hex, '#ffd23f'] : POSTER_COLORS[p.col] || POSTER_COLORS[0];
const POSTER_IMG = {};   // added photos and the own background: id → picture
/** Things to add: kind → [name, words inside, width, height (shares of the short side), drawing]. */
const POSTER_ADD = {
  burst: ['Offer star', 'OFFER', .34, .34, (g, w, h) => star(g, 0, 0, w / 2, 18, .85, g.fillStyle)], ribbon: ['Ribbon', 'Best price', .56, .12, (g, w, h) => { g.beginPath(); [[-.5, -.5], [.5, -.5], [.44, 0], [.5, .5], [-.5, .5], [-.44, 0]].forEach(([a, b]) => g.lineTo(a * w, b * h)); g.closePath(); g.fill(); }],
  pill: ['Label', 'Free delivery', .5, .11, (g, w, h) => { rr(g, -w / 2, -h / 2, w, h, h / 2); g.fill(); }], round: ['Circle', 'NEW', .26, .26, (g, w) => circle(g, 0, 0, w / 2, g.fillStyle)], box: ['Box', '', .4, .22, (g, w, h) => { rr(g, -w / 2, -h / 2, w, h, h * .12); g.fill(); }],
  star5: ['Star', '', .18, .18, (g, w) => star(g, 0, 0, w / 2, 5, .46, g.fillStyle)], heart: ['Heart', '', .18, .18, (g, w) => { const k = w / 2; g.beginPath(); g.moveTo(0, k * .9); g.bezierCurveTo(-k * 1.6, -k * .2, -k * .7, -k * 1.3, 0, -k * .45); g.bezierCurveTo(k * .7, -k * 1.3, k * 1.6, -k * .2, 0, k * .9); g.fill(); }],
  arrow: ['Arrow', '', .3, .14, (g, w, h) => { g.beginPath(); [[-.5, -.18], [.12, -.18], [.12, -.5], [.5, 0], [.12, .5], [.12, .18], [-.5, .18]].forEach(([a, b]) => g.lineTo(a * w, b * h)); g.closePath(); g.fill(); }], tick: ['Tick', '', .16, .16, (g, w) => { const f = g.fillStyle; circle(g, 0, 0, w / 2, f); g.strokeStyle = inkOn(f); g.lineWidth = w * .12; g.lineCap = 'round'; g.beginPath(); g.moveTo(-w * .22, w * .02); g.lineTo(-w * .05, w * .19); g.lineTo(w * .24, -w * .15); g.stroke(); }],
  line: ['Line', '', .6, .012, (g, w, h) => { rr(g, -w / 2, -h / 2, w, h, h / 2); g.fill(); }],
};
/** Where things go: tall (status), upright / square, wide (cover, flex), round (profile). Shares of W and H. */
function posterBoxes(W, H, round, noPhoto) {
  const b = (x, y, w, h, a) => ({ x: x * W, y: y * H, w: w * W, h: h * H, a }), r = W / H;
  if (round) return { shop: b(.25, .085, .5, .07, 'c'), tag: b(.3, .165, .4, .05, 'c'), photo: b(.24, .225, .52, .38, 'c'), head: b(.13, .615, .74, .15, 'c'), line: b(.2, .765, .6, .045, 'c'), price: b(.27, .815, .46, .1, 'c') };
  if (r < .66) return { shop: b(.07, .07, .86, .055, 'c'), tag: b(.2, .145, .6, .036, 'c'), head: b(.07, .187, .86, .135, 'c'), line: b(.1, .325, .8, .032, 'c'), photo: b(.08, .37, .84, .345, 'c'), price: b(.1, .722, .8, .122, 'c'), foot: b(.06, .855, .88, .05, 'c') };
  if (r <= 1.35) return { shop: b(.06, .05, .6, .07, 'l'), tag: b(.06, .145, .5, .045, 'l'), head: b(.06, .195, .88, .165, 'l'), line: b(.06, .365, .6, .04, 'l'), photo: b(.42, .40, .53, .47, 'c'), price: b(.05, .53, .37, .21, 'l'), foot: b(.06, .915, .88, .055, 'l') };
  const k = r > 2.2 ? .04 : .05; return { shop: b(k, .07, .42, .12, 'l'), tag: b(k, .225, .4, .075, 'l'), head: b(k, .3, .5, .24, 'l'), line: b(k, .55, .48, .06, 'l'), price: b(k, .635, .36, .23, 'l'), photo: b(.58, .08, .37, .76, 'c'), foot: b(k, .905, 1 - 2 * k, .065, 'l') };
}
/** The biggest letters that fit the box: {size, lines}. */
function fitWords(g, t, font, weight, w, h, maxLines, lh = 1.06) {
  const words = String(t).trim().split(/\s+/); let size = h;
  for (; size > 6; size *= .94) {
    g.font = `${weight} ${size}px ${font}`; const lines = []; let cur = '', ok = true;
    for (const x of words) { if (g.measureText(x).width > w) { ok = false; break; } const n = cur ? cur + ' ' + x : x; if (g.measureText(n).width <= w) cur = n; else { lines.push(cur); cur = x; } }
    if (!ok) continue; lines.push(cur);
    if (lines.length <= maxLines && lines.length * size * lh <= h * 1.04) return { size, lines };
  }
  return { size, lines: [words.join(' ')] };
}
/** Draws the poster p on g in W × H; returns the boxes of its parts (for moving them). */
function posterDraw(g, W, H, p) {
  const T = POSTER_TPL[p.tpl] || POSTER_TPL.spot, c = posterCol(p), z = posterSize(p.size), B = posterBoxes(W, H, z.round), u = Math.sqrt(W * H) / 1080, hits = [];
  g.save(); g.clearRect(0, 0, W, H); g.textBaseline = 'alphabetic'; g.lineJoin = 'round';
  if (T === POSTER_TPL.gold && B.foot) B.foot.y -= H * .024;   // inside the frame
  T.bg(g, W, H, c, B.photo, u, B); let cur = ''; const PF = base => posterFont(p, cur, base), own = d => partOf(p, cur).c || d;
  const back = POSTER_IMG[p.bgi]; if (back) { const k = Math.max(W / back.width, H / back.height); g.drawImage(back, (W - back.width * k) / 2, (H - back.height * k) / 2, back.width * k, back.height * k); g.globalAlpha = .5; g.fillStyle = ['#fff', '#ffffff', '#fff7e0'].includes(T.ink(c)) ? c[0] : '#ffffff'; g.fillRect(0, 0, W, H); g.globalAlpha = 1; }
  const part = (key, box, fn) => {
    cur = key; const m = partOf(p, key), s = m.s || 1, a = (m.r || 0) * Math.PI / 180, cx = box.x + box.w / 2, cy = box.y + box.h / 2, dx = (m.x || 0) * W, dy = (m.y || 0) * H;
    g.save(); g.translate(cx + dx, cy + dy); g.rotate(a); g.scale(s, s); g.translate(-cx, -cy); const q = fn(box) || box; g.restore();
    const ox = (q.x + q.w / 2 - cx) * s, oy = (q.y + q.h / 2 - cy) * s, mx = cx + dx + ox * Math.cos(a) - oy * Math.sin(a), my = cy + dy + ox * Math.sin(a) + oy * Math.cos(a);
    hits.push({ key, x: mx - q.w * s / 2, y: my - q.h * s / 2, w: q.w * s, h: q.h * s, r: a });
  };
  const put = (box, t, font, weight, color, lines, lh) => {   // words in a box; returns the part they really cover
    font = PF(font); if (cur !== 'price' && !String(cur).startsWith('x')) color = own(color);
    const f = fitWords(g, t, font, weight, box.w, box.h, lines, lh), L = f.size * (lh || 1.06), tot = f.lines.length * L; g.font = `${weight} ${f.size}px ${font}`; g.fillStyle = color; g.textAlign = box.a === 'c' ? 'center' : 'left';
    const x = box.a === 'c' ? box.x + box.w / 2 : box.x, y0 = box.y + (box.h - tot) / 2; let mw = 0; f.lines.forEach((l, i) => { g.fillText(l, x, y0 + i * L + f.size * .86); mw = Math.max(mw, g.measureText(l).width); });
    return { x: box.a === 'c' ? x - mw / 2 : x, y: y0, w: mw, h: tot, size: f.size };
  };
  const extra = e => part(e.id, { x: 0, y: 0, w: W, h: H }, () => {
    const M = Math.min(W, H), cx = W / 2, cy = H / 2; let w, h;
    if (e.k === 'img') { const i = POSTER_IMG[e.id]; if (!i) return { x: cx, y: cy, w: 0, h: 0 }; const q = M * .42 / Math.max(i.width, i.height); w = i.width * q; h = i.height * q; g.save(); if (!i.cut) { rr(g, cx - w / 2, cy - h / 2, w, h, M * .025); g.clip(); } g.drawImage(i, cx - w / 2, cy - h / 2, w, h); g.restore(); return { x: cx - w / 2, y: cy - h / 2, w, h }; }
    if (e.k === 'text') return put({ x: cx - W * .45, y: cy - M * .12, w: W * .9, h: Math.min(M * .24, M * .085 * Math.ceil(String(e.t).length / 22)), a: 'c' }, e.t || ' ', T.font, 800, e.c || ink, 4);
    const A = POSTER_ADD[e.k]; if (!A) return { x: cx, y: cy, w: 0, h: 0 }; w = A[2] * M; h = A[3] * M; const f = e.c || (T === POSTER_TPL.gold ? GOLD : T.paper || T === POSTER_TPL.burst || T === POSTER_TPL.clean ? c[1] : c[2]);
    g.save(); g.translate(cx, cy); g.shadowColor = 'rgba(0,0,0,.22)'; g.shadowBlur = 14 * u; g.shadowOffsetY = 5 * u; g.fillStyle = f; A[4](g, w, h); g.restore();
    if (e.t) { const a = w > h * 1.5 ? .84 : .66, b = w > h * 1.5 ? .64 : .5; put({ x: cx - w * a / 2, y: cy - h * b / 2, w: w * a, h: h * b, a: 'c' }, e.t, T.font, 800, inkOn(f), w > h * 1.5 && e.k !== 'box' ? 1 : 2); }
    return { x: cx - w / 2, y: cy - h / 2, w, h };
  });
  const low = z.round && T === POSTER_TPL.split, ink = T.ink(c), lightTop = ['#fff', '#ffffff', '#fff7e0'].includes(ink);
  (p.ex || []).filter(e => e.back).forEach(extra);
  if (p.photo) part('photo', B.photo, b => {
    const img = p.photo, cut = img.cut; let k = cut ? Math.min(b.w / img.width, b.h / img.height) : Math.min(b.w, b.h) * .94, w = cut ? img.width * k : k, h = cut ? img.height * k : k; const x = b.x + (b.w - w) / 2, y = b.y + (b.h - h) / 2;
    if (cut) { g.save(); g.globalAlpha = .34; g.translate(x + w / 2, y + h * .985); g.scale(1, .13); circle(g, 0, 0, w * .46, rad(g, 0, 0, w * .46, [[0, '#000'], [1, 'rgba(0,0,0,0)']])); g.restore(); g.save(); g.shadowColor = 'rgba(0,0,0,.35)'; g.shadowBlur = 26 * u; g.shadowOffsetY = 14 * u; g.drawImage(img, x, y, w, h); g.restore(); }
    else { const r = w * .09, e = w * .022, s = Math.min(img.width, img.height); g.save(); g.shadowColor = 'rgba(0,0,0,.4)'; g.shadowBlur = 34 * u; g.shadowOffsetY = 14 * u; rr(g, x - e, y - e, w + 2 * e, h + 2 * e, r + e); g.fillStyle = '#fff'; g.fill(); g.restore(); g.save(); rr(g, x, y, w, h, r); g.clip(); g.drawImage(img, (img.width - s) / 2, (img.height - s) / 2, s, s, x, y, w, h); g.restore(); }
    return { x, y, w, h };
  });
  if (p.showShop !== false) part('shop', B.shop, b => {
    const lg = p.logo, ls = lg ? b.h : 0, gap = lg ? b.h * .24 : 0; g.font = `800 ${b.h * .56}px ${PF(T.font)}`; let name = p.shop || '', fs = b.h * .56; while (g.measureText(name).width > b.w - ls - gap && fs > 6) { fs *= .94; g.font = `800 ${fs}px ${PF(T.font)}`; }
    const tw = g.measureText(name).width, x = b.a === 'c' ? b.x + (b.w - tw - ls - gap) / 2 : b.x;
    if (lg) { rr(g, x, b.y, ls, ls, ls * .24); g.fillStyle = '#fff'; g.fill(); const k = Math.min(ls * .82 / lg.width, ls * .82 / lg.height); g.drawImage(lg, x + (ls - lg.width * k) / 2, b.y + (ls - lg.height * k) / 2, lg.width * k, lg.height * k); }
    g.textAlign = 'left'; g.fillStyle = own(T === POSTER_TPL.gold ? GOLD : ink); g.fillText(name, x + ls + gap, b.y + b.h / 2 + fs * .33); return { x, y: b.y, w: tw + ls + gap, h: b.h };
  });
  if (p.tag) part('tag', B.tag, b => { let fs = b.h * .62; g.font = `700 ${fs}px ${PF(T.font)}`; while (g.measureText(p.tag).width > b.w - b.h * .9 && fs > 6) { fs *= .94; g.font = `700 ${fs}px ${PF(T.font)}`; } const tw = g.measureText(p.tag).width + b.h * .9, x = b.a === 'c' ? b.x + (b.w - tw) / 2 : b.x; rr(g, x, b.y, tw, b.h, b.h * .28);
    const oc = own(''); g.fillStyle = oc || (T === POSTER_TPL.gold ? GOLD : T === POSTER_TPL.burst || T === POSTER_TPL.clean || T === POSTER_TPL.split ? c[1] : c[2]); g.fill(); g.fillStyle = oc ? inkOn(oc) : T === POSTER_TPL.gold ? '#2a1c00' : T === POSTER_TPL.burst || T === POSTER_TPL.clean || T === POSTER_TPL.split ? '#fff' : '#1d1600'; g.textAlign = 'left'; g.fillText(p.tag, x + b.h * .45, b.y + b.h / 2 + fs * .34); return { x, y: b.y, w: tw, h: b.h }; });
  if (p.head) part('head', B.head, b => { if (lightTop && T.font === BAL) { g.shadowColor = 'rgba(0,0,0,.28)'; g.shadowBlur = 10 * u; g.shadowOffsetY = 4 * u; } return put(b, p.head, T.font, 800, low ? '#ffffff' : ink, W > H * 1.35 ? 2 : 3, T.font === BAL ? .98 : 1.05); });
  if (p.line) part('line', B.line, b => put(b, p.line, T.font === PLAY ? PLAY : FIG, 600, low ? c[2] : T.sub(c), 1));
  if (p.price) part('price', B.price, b => {
    const oc = own(''), st = T.price, pr = picMoney(p.price), old = p.old > p.price ? picMoney(p.old) : '', off = old ? Math.round((1 - p.price / p.old) * 100) : 0;
    if (st === 'star' && !z.round) { const wd = W > H * 1.35, r = wd ? H * .175 : Math.min(b.w, b.h * 1.5, W * .42) * .58, x = wd ? Math.max(b.x + r, W * .45) : b.a === 'c' ? b.x + b.w / 2 : b.x + Math.max(r * .96, b.w / 2), y = wd ? H * .7 : b.y + b.h * (b.a === 'c' ? .36 : .5), dark = T === POSTER_TPL.fest; star(g, x, y, r, 20, .86, oc || (dark ? c[2] : c[1])); g.lineWidth = 3 * u; g.setLineDash([9 * u, 7 * u]); g.strokeStyle = oc ? inkOn(oc) : dark ? c[0] : '#fff'; g.beginPath(); g.arc(x, y, r * .76, 0, 7); g.stroke(); g.setLineDash([]); const col = oc ? inkOn(oc) : dark ? c[0] : '#fff';
      if (old) { const q = put({ x: x - r * .5, y: y - r * .56, w: r, h: r * .26, a: 'c' }, old, FIG, 600, col, 1); g.fillStyle = col; g.fillRect(q.x - 4 * u, q.y + q.h * .5, q.w + 8 * u, Math.max(2, 4 * u)); }
      put({ x: x - r * .66, y: y - r * (old ? .3 : .34), w: r * 1.32, h: r * .62, a: 'c' }, pr, BAL, 800, col, 1); if (off >= 1) put({ x: x - r * .5, y: y + r * .3, w: r, h: r * .24, a: 'c' }, off + '% OFF', BAL, 700, col, 1); return { x: x - r, y: y - r, w: r * 2, h: r * 2 }; }
    const onWhite = T.priceOnWhite && b.y / H > (W > H * 1.35 ? .9 : .6), big = oc ? (st === 'plain' ? oc : inkOn(oc)) : st === 'plain' ? c[1] : st === 'gold' ? '#2a1c00' : st === 'bar' || T === POSTER_TPL.burst ? '#ffffff' : '#1d1600', bg = oc || (st === 'gold' ? lin(g, b.x, 0, b.x + b.w, 0, [[0, '#c9973a'], [.5, '#f6e2a5'], [1, '#c9973a']]) : st === 'bar' ? c[0] : T === POSTER_TPL.burst ? c[1] : c[2]), smallInk = st === 'plain' ? '#475467' : st === 'bar' ? (W > H * 1.35 ? c[0] : '#fff') : onWhite ? '#344054' : lightTop ? '#ffffff' : c[0];
    const h = old ? b.h * .66 : Math.min(b.h, b.w * .42), y = b.y + (old ? b.h - h : (b.h - h) / 2); let fs = h * .78; g.font = `800 ${fs}px ${PF(T.font === PLAY ? PLAY : BAL)}`; while (g.measureText(pr).width > b.w - h * .5 && fs > 6) { fs *= .95; g.font = `800 ${fs}px ${PF(T.font === PLAY ? PLAY : BAL)}`; }
    const tw = g.measureText(pr).width, w = tw + (st === 'plain' ? 0 : h * .56), x = b.a === 'c' ? b.x + (b.w - w) / 2 : b.x; if (st !== 'plain') { g.save(); g.shadowColor = 'rgba(0,0,0,.25)'; g.shadowBlur = 18 * u; g.shadowOffsetY = 8 * u; rr(g, x, y, w, h, st === 'pill' ? h * .3 : h * .12); g.fillStyle = bg; g.fill(); g.restore(); }
    g.textAlign = 'left'; g.fillStyle = big; g.font = `800 ${fs}px ${PF(T.font === PLAY ? PLAY : BAL)}`; g.fillText(pr, x + (w - tw) / 2, y + h / 2 + fs * .3);
    if (old) { const s2 = b.h * .24; g.font = `600 ${s2}px ${PF(FIG)}`; const ow = g.measureText(old).width, t2 = off >= 1 ? off + '% OFF' : '', gw = g.measureText(t2).width, x2 = b.a === 'c' ? b.x + (b.w - ow - gw - s2 * .6) / 2 : x, y2 = b.y + s2 * .9; g.fillStyle = smallInk; g.fillText(old, x2, y2); g.fillRect(x2 - 3 * u, y2 - s2 * .33, ow + 6 * u, Math.max(2, s2 * .09)); g.font = `800 ${s2}px ${PF(FIG)}`; g.fillStyle = st === 'plain' || onWhite || T === POSTER_TPL.burst ? '#c5162e' : st === 'bar' && W > H * 1.35 ? '#c5162e' : st === 'gold' ? GOLD : st === 'bar' ? c[2] : c[2]; g.fillText(t2, x2 + ow + s2 * .6, y2); }
    return { x, y: b.y, w, h: b.h };
  });
  if (B.foot && p.foot) part('foot', B.foot, b => {
    const col = T.foot ? T.foot(c) : T === POSTER_TPL.clean ? '#101828' : T === POSTER_TPL.gold ? GOLD : '#ffffff'; if (T === POSTER_TPL.split && W > H * 1.35) return put({ ...b, w: W * .46 }, p.foot, FIG, 700, c[0], 2);
    return put(b, p.foot, FIG, 700, col, 2);
  });
  (p.ex || []).filter(e => !e.back).forEach(extra);
  g.restore(); return hits;
}

/** Takes an even, light background away from a product photo (flood from the edges). Returns a canvas; .cut = true when it worked. */
function posterCut(img, force) {
  const k = Math.min(1, 1200 / Math.max(img.width, img.height)), w = Math.max(1, Math.round(img.width * k)), h = Math.max(1, Math.round(img.height * k)), cv = document.createElement('canvas'); cv.width = w; cv.height = h;
  const g = cv.getContext('2d', { willReadFrequently: true }); g.drawImage(img, 0, 0, w, h); const D = g.getImageData(0, 0, w, h), d = D.data;
  let clear = 0; for (let i = 3; i < d.length; i += 4 * 97) clear += d[i] < 20; if (clear > d.length / 4 / 97 * .12) { cv.cut = true; return trimCut(cv, g, D); }   // a see-through PNG
  const P = []; for (let i = 0; i < 24; i++) { const x = Math.round(i / 23 * (w - 1)), y = Math.round(i / 23 * (h - 1)); P.push(y * w, y * w + w - 1, x); }
  const mid = n => { const a = P.map(i => d[i * 4 + n]).sort((a, b) => a - b); return a[a.length >> 1]; }, m = [mid(0), mid(1), mid(2)], near = (i, t) => Math.abs(d[i * 4] - m[0]) + Math.abs(d[i * 4 + 1] - m[1]) + Math.abs(d[i * 4 + 2] - m[2]) < t;
  const even = P.filter(i => near(i, 60)).length / P.length; cv.even = even; if (even < (force ? .45 : .86) || (!force && m[0] + m[1] + m[2] < 480)) return cv;
  const seen = new Uint8Array(w * h), q = []; const add = i => { if (!seen[i] && near(i, 74)) { seen[i] = 1; q.push(i); } };
  for (let x = 0; x < w; x++) { add(x); add((h - 1) * w + x); } for (let y = 0; y < h; y++) { add(y * w); add(y * w + w - 1); }
  while (q.length) { const i = q.pop(), x = i % w; if (x) add(i - 1); if (x < w - 1) add(i + 1); if (i >= w) add(i - w); if (i < w * (h - 1)) add(i + w); }
  let n = 0; for (let i = 0; i < seen.length; i++) if (seen[i]) { d[i * 4 + 3] = 0; n++; }
  if (n / seen.length > .97 || n / seen.length < .04) return cv;
  for (let i = w; i < seen.length - w; i++) if (!seen[i] && (seen[i - 1] || seen[i + 1] || seen[i - w] || seen[i + w])) d[i * 4 + 3] = 130;   // soft edge
  cv.cut = true; return trimCut(cv, g, D);
}
function trimCut(cv, g, D) {
  const { width: w, height: h, data: d } = D; let x0 = w, y0 = h, x1 = 0, y1 = 0; for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) if (d[(y * w + x) * 4 + 3] > 40) { if (x < x0) x0 = x; if (x > x1) x1 = x; if (y < y0) y0 = y; if (y > y1) y1 = y; }
  g.putImageData(D, 0, 0); if (x1 <= x0 || y1 <= y0) return cv; const o = document.createElement('canvas'); o.width = x1 - x0 + 1; o.height = y1 - y0 + 1; o.getContext('2d').drawImage(cv, -x0, -y0); o.cut = true; return o;
}

/**
 * App 1.69.2: the size calculator — not the sum calculator of the other pages. Width and height are linked by a shape (1:1, 16:9 …
 * or the shape of the two numbers typed): typing one works out the other. Not linked: each is typed by itself.
 * t = 'f' (feet) | 'c' (pixels); w, h = the size now (0 = empty); use(key) gets 'f6x3' / 'c1200x800'.
 */
const POSTER_SHAPES = ['1:1', '4:5', '3:4', '2:3', '9:16', '5:4', '4:3', '3:2', '16:9', '2:1', '3:1'];
const sizeNum = (t, v) => t === 'f' ? Math.round(v * 100) / 100 : Math.round(v);
/** The other side: from = 'w' | 'h' (the side typed), v = its number, r = width ÷ height. */
const sizeOther = (t, from, v, r) => sizeNum(t, from === 'w' ? v / r : v * r);
const shapeRatio = s => { const [a, b] = s.split(':'); return a / b; };
function posterSizeCalc(t, w, h, use, note) {
  const flex = t === 'f', [min, max] = flex ? [1, 40] : [200, 4800];
  let r = !flex || (w && h) ? (w && h ? w / h : 1) : 0, last = 'w';   // r = 0: not linked
  const num = el => { const v = parseFloat(el.value.replace(',', '.')); return v > 0 ? v : 0; };
  const card = sheet(`<div class="szc"><h3>${flex ? 'Flex banner' : 'Own size'}</h3>${flex ? `<h4>Ready sizes</h4><div class="chips">${FLEX_SIZES.map(([a, b]) => `<button type="button" class="chip" data-p="${a}x${b}">${a} × ${b}</button>`).join('')}</div>` : ''}
    <h4>Shape (width : height)</h4><div class="chips">${POSTER_SHAPES.map(x => `<button type="button" class="chip" data-r="${x}" translate="no">${x}</button>`).join('')}</div>
    <form><div class="szr">${flex ? '<label class="field"><span>Width (feet)</span>' : '<label class="field"><span>Width (pixels)</span>'}<input name="w" inputmode="decimal" autocomplete="off" data-nofocus="1" value="${w || ''}"></label><button type="button" class="szl" aria-label="Link width and height">${ic('link')}</button>${flex ? '<label class="field"><span>Height (feet)</span>' : '<label class="field"><span>Height (pixels)</span>'}<input name="h" inputmode="decimal" autocomplete="off" value="${h || ''}"></label></div>
    <div class="szp"><span class="box"><i></i></span><span><b translate="no"></b><small></small></span></div>${note ? `<p class="small muted">${note}</p>` : ''}<button class="btn">${ic('check')}Use this size</button></form></div>`);
  const f = $('form', card), W = f.elements.w, H = f.elements.h, link = $('.szl', card);
  const bad = (a, b) => !(a >= min && a <= max && b >= min && b <= max) ? 'range' : a / b > 6 || b / a > 6 ? 'long' : '';
  const why = (a, b) => bad(a, b) === 'range' ? `Enter a width and height from ${min} to ${max}` : 'One side may be at most 6 times the other';
  const show = () => {
    const a = num(W), b = num(H), near = r && POSTER_SHAPES.find(x => Math.abs(shapeRatio(x) / r - 1) < .002), k = 80 / Math.max(a, b, 1), i = $('.szp i', card);
    card.querySelectorAll('[data-r]').forEach(c => c.classList.toggle('on', c.dataset.r === near));
    link.classList.toggle('on', !!r); link.setAttribute('aria-pressed', !!r);
    i.hidden = !(a && b); i.style.cssText = `width:${Math.max(4, a * k)}px;height:${Math.max(4, b * k)}px`;
    $('.szp b', card).textContent = a && b ? `${a} × ${b}` : '';
    $('.szp small', card).textContent = uiT(a && b && bad(a, b) ? why(a, b) : r ? 'Type one side, the other is worked out' : 'Not linked, type both sides');
  };
  const fill = () => { const src = last === 'w' ? W : H, to = last === 'w' ? H : W, v = num(src); if (r) to.value = v ? sizeOther(t, last, v, r) : ''; show(); };
  W.oninput = () => { last = 'w'; fill(); }; H.oninput = () => { last = 'h'; fill(); };
  link.onclick = () => { const a = num(W), b = num(H); r = r ? 0 : a && b ? a / b : 1; if (r) { if (!num(last === 'w' ? W : H)) last = last === 'w' ? 'h' : 'w'; fill(); } else show(); };
  card.querySelectorAll('[data-r]').forEach(c => c.onclick = () => { r = shapeRatio(c.dataset.r); if (!num(last === 'w' ? W : H)) last = last === 'w' ? 'h' : 'w'; fill(); });
  const ok = async (a, b) => { if (bad(a, b)) return toast(uiT(why(a, b))); await closeSheet(); use(`${t}${a}x${b}`); };
  card.querySelectorAll('[data-p]').forEach(b => b.onclick = () => ok(...b.dataset.p.split('x').map(Number)));
  f.onsubmit = e => { e.preventDefault(); ok(sizeNum(t, num(W)), sizeNum(t, num(H))); };
  show();
}
// ------------------------------------------------------------------ screens: where → product → make it
const posterLocked = main => { main.innerHTML = `<div class="card empty">${ic('lock')}<p>Posters for WhatsApp status, Instagram, Facebook and flex banners come with the Premium edition.</p></div>`; };
async function postersScreen(id) {
  const mineOnly = id === 'mine'; if (mineOnly) id = '';   // app 1.65: My designs is its own tab of the poster menu
  const main = frame('posters', { back: true, home: true, title: mineOnly ? 'My designs' : 'Posters & flex', sub: mineOnly ? 'Open one to change it' : 'Where will you use it?' });
  if (!uiInfo().posters) return posterLocked(main);
  const next = k => go(id ? `#/poster/${id}/${k}` : `#/posterpick/${k}`);
  const shape = (w, h, r) => { const s = 36 / Math.max(w, h); return `<span class="sh"><i style="width:${Math.max(9, w * s)}px;height:${Math.max(9, h * s)}px;${r ? 'border-radius:50%' : ''}"></i></span>`; };
  const mine = mineOnly ? posterMine() : [];
  if (mineOnly) main.innerHTML = mine.length ? `<div class="pmine" style="margin-top:12px">${mine.map(m => `<div><button type="button" data-m="${m.id}"><img src="${m.th}" alt=""><span translate="no">${esc(m.d.head || posterSize(m.size).name)}</span></button><button type="button" class="x" data-x="${m.id}" aria-label="Remove">${ic('close', 'sm')}</button></div>`).join('')}</div>`
    : `<div class="card empty">${ic('image')}<p>No designs saved yet. Make a poster and keep it as your own design.</p><a class="btn" href="#/posters">${ic('plus')}New poster</a></div>`;
  else main.innerHTML = `<div class="pwh">${POSTER_SIZES.map((z, i) => `<button type="button" style="--d:${i}" data-z="${z[0]}">${shape(z[3], z[4], z[0] === 'fbp')}<span><b>${z[1]}</b><small>${z[2]}</small></span></button>`).join('')}
      <button type="button" style="--d:8" data-flex>${shape(6, 3)}<span><b>Flex banner</b><small>Size in feet</small></span></button><button type="button" style="--d:9" data-own>${shape(4, 3)}<span><b>Own size</b><small>Width × height</small></span></button></div>`;
  main.querySelectorAll('[data-z]').forEach(b => b.onclick = () => next(b.dataset.z));
  main.querySelectorAll('[data-m]').forEach(b => b.onclick = () => { const m = posterMine().find(x => x.id === +b.dataset.m); if (!m) return; posterOpen = m; posterNow = null; go(`#/poster/${m.item}/${m.size}`); });
  main.querySelectorAll('[data-x]').forEach(b => b.onclick = async () => { if (!await ask(uiT('Remove this design?'))) return; store.set(posterMineKey(), posterMine().filter(x => x.id !== +b.dataset.x)); postersScreen('mine'); });
  if (mineOnly) return;
  $('[data-flex]', main).onclick = () => posterSizeCalc('f', 0, 0, next);
  $('[data-own]', main).onclick = () => posterSizeCalc('c', 1080, 1080, next);
}
async function posterPick(size) {
  const main = frame('posters', { back: true, home: true, title: 'Choose the product', sub: posterSize(size).name }); if (!uiInfo().posters) return posterLocked(main);
  main.innerHTML = `<div class="search">${ic('search')}<input id="q" type="search" placeholder="Search products" autocomplete="off"></div><button type="button" class="linkrow" id="noit" style="width:100%;text-align:left">${ic('edit')}<span class="grow">Only words, no product</span>${ic('back', 'chev')}</button><div id="res"><div class="spin"></div></div>`;
  $('#noit').onclick = () => go('#/poster/0/' + size); let n = 0;
  const load = async () => { const me = ++n, res = $('#res'); try { const r = await api('stock', { f: '', q: $('#q').value.trim() }); if (me !== n || !res.isConnected) return;
    res.innerHTML = r.rows.length ? `<div class="list">${r.rows.slice(0, 80).map(it => `<a class="row" href="#/poster/${it.id}/${size}">${itemPic(it)}<span class="grow"><div class="t">${esc(it.name)}</div><div class="d">${esc([it.part, it.brand].filter(Boolean).join(' · '))}</div></span><span class="chev">›</span></a>`).join('')}</div>` : '<div class="card empty">No products found</div>'; } catch (e) { showError(res, e, load); } };
  $('#q').oninput = debounce(load); load();
}
const POSTER_TAGS = ['New arrival', 'Best price', 'Special offer', 'In stock now', 'Festival sale', 'புதிய வரவு', 'சிறந்த விலை', 'சிறப்பு சலுகை'];
let posterNow = null, posterOpen = null;   // the poster being made; an own design to open
const posterMineKey = () => 'posterMine:' + S().base, posterMine = () => store.get(posterMineKey(), []);
const POSTER_KEEP = ['tpl', 'col', 'hex', 'bgi', 'fe', 'ft', 'mv', 'ex', 'shop', 'showShop', 'foot', 'head', 'line', 'price', 'old', 'tag', 'src', 'cut', 'force'];
const posterSnap = p => JSON.stringify(Object.fromEntries(POSTER_KEEP.map(k => [k, p[k] ?? null])));
const POSTER_INKS = ['#ffffff', '#101828', '#ffd23f', '#e5233d', '#f26a0f', '#1a9b50', '#0c9a90', '#1d5cff', '#8438ec', '#ff5fa2'];
/** A picture small enough to keep with an own design (keeps a see-through background). */
const posterSmall = (i, max) => { const k = Math.min(1, max / Math.max(i.width, i.height)), c = document.createElement('canvas'); c.width = Math.round(i.width * k); c.height = Math.round(i.height * k); c.getContext('2d').drawImage(i, 0, 0, c.width, c.height); return c.toDataURL('image/webp', .8); };
async function posterScreen(id, size) {
  const z = posterSize(size), main = frame('posters', { back: true, home: true, title: z.name, sub: z.sub, action: uiInfo().posters ? `<button type="button" class="icon-btn" id="psize" aria-label="Size calculator">${ic('size')}</button>` : '' }); if (!uiInfo().posters) return posterLocked(main);
  $('#psize').onclick = () => {   // another size for the same poster; Back does not stop at the old size
    const m = /^f([\d.]+)x([\d.]+)$/.exec(z.key), moved = posterNow && Object.values(posterNow.mv || {}).some(x => x && Object.keys(x).length);
    posterSizeCalc(m ? 'f' : 'c', m ? +m[1] : z.w, m ? +m[2] : z.h, k => { if (k !== z.key && !(k === `c${z.w}x${z.h}` && !m)) { stack.pop(); location.replace(`#/poster/${id}/${k}`); } }, moved ? 'What you moved or turned on the poster goes back to its place in the new size.' : '');
  };
  $('nav.tabs').remove(); main.style.paddingBottom = '24px';   // the whole screen is for the poster; Back is on top
  const keep = store.get('poster', {}), open = posterOpen; posterOpen = null;
  let p = !open && posterNow && posterNow.id === +id ? { ...posterNow, size, mv: posterNow.size === size ? posterNow.mv : {} } : null;
  async function usePhoto() { const raw = p.src >= 0 ? await loadImg(p.srcs[p.src]) : null; if (!raw) { p.photo = null; return; } const c = posterCut(raw, p.force); p.canCut = !!c.cut; p.photo = p.cut && c.cut ? c : raw; if (!(p.cut && c.cut)) p.photo.cut = false; }
  try {
    await Promise.all(['800 20px "Baloo Thambi 2"', '700 20px "Baloo Thambi 2"', '800 20px Figtree', '600 20px Figtree', '800 20px "Playfair Display"'].flatMap(f => [document.fonts.load(f, 'A₹'), f.includes('Baloo') ? document.fonts.load(f, 'அ') : null]));
    if (!p) {
      const r = +id ? await api('poster_item', { id }) : { item: null, photos: [], shop: (await api('poster_shop')).shop }, s = r.shop, it = r.item;
      p = { id: +id, size, tpl: keep.tpl || 'spot', col: keep.col || 0, hex: keep.hex || '', fe: keep.fe || '', ft: keep.ft || '', mv: {}, ex: [], shop: s.name, logo: await loadImg(s.logo), foot: [s.phone, s.address].filter(Boolean).join('  ·  '), phone: s.phone, head: it ? it.name : 'Your offer here', line: it ? it.brand || '' : '', price: it ? it.price : 0, old: it && it.mrp > it.price ? it.mrp : 0, tag: it ? 'New arrival' : 'Special offer', srcs: r.photos, src: r.photos.length ? 0 : -1, cut: true };
      if (open) {
        Object.assign(p, open.d); p.mv = p.mv || {}; p.ex = p.ex || []; p.mine = open.id;
        for (const [k, u] of Object.entries(open.im || {})) { const i = await loadImg(u); if (i) { i.cut = !!(open.ct || {})[k]; POSTER_IMG[k] = i; } }
        if (open.ph) { p.srcs.push(open.ph); p.src = p.srcs.length - 1; } else if (p.src >= p.srcs.length) p.src = p.srcs.length ? 0 : -1;
      }
      p.own = r.photos.length - (open && open.ph ? 1 : 0); await usePhoto();
    }
    await posterFontsReady(p);
  } catch (e) { return showError(main, e, () => { posterOpen = open; posterScreen(id, size); }); }
  posterNow = p; if (!main.isConnected) return;
  const k = Math.min(1, 1100 / Math.max(z.w, z.h)), W = Math.round(z.w * k), H = Math.round(z.h * k); let hits = [], sel = '', tab = 'tpl', past = [posterSnap(p)], at = 0;
  main.innerHTML = `<div class="pcv"><canvas width="${W}" height="${H}" aria-label="Poster"></canvas><div class="sel" hidden><i></i></div><div class="pedit"><button type="button" id="pun" aria-label="Undo">${ic('undo')}</button><button type="button" id="pre" aria-label="Redo">${ic('undo', 'flip')}</button><span></span><button type="button" id="pkeep">${ic('star', 'sm')}<b>Keep</b></button><button type="button" id="pshare" class="go">${ic('share', 'sm')}<b>Share</b></button></div></div>
    <div class="ptabs five">${[['tpl', 'Design', ic('spark')], ['fnt', 'Fonts', '<em translate="no">Aa</em>'], ['txt', 'Words', ic('edit')], ['pho', 'Photo', ic('image')], ['add', 'Add', ic('plus')]].map(([a, l, i]) => `<button type="button" data-t="${a}">${i}<span>${l}</span></button>`).join('')}</div><div id="pbody"></div>`;
  const cv = $('canvas', main), g = cv.getContext('2d'), box = $('.sel', main), NAME = { photo: 'Photo', head: 'Big words', line: 'Small line', price: 'Price', tag: 'Label', shop: 'Shop name', foot: 'Phone and address' };
  const isX = () => sel.startsWith('x'), part = () => isX() ? p.ex.find(e => e.id === sel) || {} : p.mv[sel] || (p.mv[sel] = {});
  const frameSel = () => {
    const h = hits.find(x => x.key === sel); box.hidden = !h; if (!h) return; const s = cv.clientWidth / W, o = 5;
    Object.assign(box.style, { left: cv.offsetLeft + h.x * s - o + 'px', top: cv.offsetTop + h.y * s - o + 'px', width: h.w * s + 2 * o + 'px', height: h.h * s + 2 * o + 'px', transform: `rotate(${h.r || 0}rad)` });
    const m = part(), a = $('#psr', main), b = $('#ptu', main); if (a) { a.value = Math.round((m.s || 1) * 100); a.nextElementSibling.textContent = a.value + '%'; } if (b) { b.value = Math.round(m.r || 0); b.nextElementSibling.textContent = b.value + '°'; }
  };
  const draw = () => { hits = posterDraw(g, W, H, p); frameSel(); store.set('poster', { tpl: p.tpl, col: p.col, hex: p.hex, fe: p.fe, ft: p.ft }); };
  const steps = () => { $('#pun', main).disabled = at < 1; $('#pre', main).disabled = at >= past.length - 1; };
  const done = () => { const n = posterSnap(p); if (n !== past[at]) { past = past.slice(0, at + 1).concat(n).slice(-60); at = past.length - 1; } steps(); };   // one step for Undo
  const step = async d => { if (d < 0) done(); if (!past[at + d]) return; at += d; const o = p.src + '|' + p.cut + '|' + p.force; Object.assign(p, JSON.parse(past[at])); p.mv = p.mv || {}; p.ex = p.ex || []; if (p.src + '|' + p.cut + '|' + p.force !== o) await usePhoto(); await posterFontsReady(p); draw(); if (sel && !hits.some(h => h.key === sel)) sel = ''; frameSel(); body(); steps(); };
  const pick = key => { if (key === sel) return; done(); sel = key; frameSel(); body(); };
  const thumbs = () => main.querySelectorAll('[data-tpl]').forEach(b => { const c = $('canvas', b); posterDraw(c.getContext('2d'), c.width, c.height, { ...p, tpl: b.dataset.tpl, mv: {}, ex: [] }); });
  // letters: English and Tamil, for all words or for the part that is chosen
  const fontRows = (m, all) => [['fe', 'English letters', POSTER_EN, 'Abc 123'], ['ft', 'Tamil letters', POSTER_TA, 'அஆஇ']].map(([f, l, list, smp]) => `<div class="field"><span>${l}</span><div class="pfn" data-f="${f}"><button type="button" data-v="" class="${m[f] ? '' : 'on'}"><b>${f === 'fe' ? 'Abc' : 'அஆ'}</b><small>${all ? 'Of the design' : 'Same as all'}</small></button>${Object.entries(list).map(([a, [n, css]]) => `<button type="button" data-v="${a}" class="${m[f] === a ? 'on' : ''}"><b translate="no" style="font-family:${esc(css)}">${smp}</b><small ${f === 'ft' ? 'translate="no"' : ''}>${n}</small></button>`).join('')}</div></div>`).join('');
  const fontWire = (el, m) => el.querySelectorAll('.pfn button').forEach(b => b.onclick = async () => { const f = b.parentNode.dataset.f; m()[f] = b.dataset.v; b.parentNode.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); await posterFontsReady(p); draw(); done(); });
  const inks = m => `<div class="field"><span>Colour</span><div class="pcol s"><button type="button" data-k="" class="au ${m.c ? '' : 'on'}" aria-label="Colour of the design">A</button>${POSTER_INKS.map(c => `<button type="button" data-k="${c}" class="${m.c === c ? 'on' : ''}" aria-label="Colour" style="background:${c}"></button>`).join('')}<label class="any ${m.c && !POSTER_INKS.includes(m.c) ? 'on' : ''}" aria-label="Any colour"><input type="color" value="${m.c || '#1d5cff'}"></label></div></div>`;
  const F = (n, l, v, x = '') => `<label class="field"><span>${l}</span><input name="${n}" value="${esc(v ?? '')}" autocomplete="off" data-nofocus="1" ${x}></label>`, num = v => +String(v).replace(/[₹,\s]/g, '') || 0;
  const selBody = el => {
    const m = part(), x = isX(), words = x ? m.k === 'text' || m.k in POSTER_ADD && !['line', 'tick', 'arrow', 'heart', 'star5'].includes(m.k) : sel !== 'photo', img = sel === 'photo' || m.k === 'img';
    el.innerHTML = `<div class="card psel"><div class="ph"><b>${x ? (m.k === 'text' ? 'Words' : m.k === 'img' ? 'Photo' : POSTER_ADD[m.k][0]) : NAME[sel]}</b><span>${x ? `<button type="button" id="pcp" aria-label="Copy">${ic('copy')}</button><button type="button" id="pla">${m.back ? 'To front' : 'To back'}</button>` : ''}<button type="button" id="psd" aria-label="Remove" class="rd">${ic('trash')}</button><button type="button" id="pok" aria-label="Done" class="ok">${ic('check')}</button></span></div>
      ${sel === 'price' ? `<div class="grid2">${F('price', 'Price', p.price || '', 'inputmode="decimal"')}${F('old', 'Old price (crossed out)', p.old || '', 'inputmode="decimal"')}</div>` : words ? F('t', 'Words', x ? m.t : p[sel], 'maxlength="140"') : ''}
      <label class="rng"><span>Size</span><input type="range" min="20" max="400" id="psr"><output></output></label><label class="rng"><span>Turn</span><input type="range" min="-180" max="180" id="ptu"><output></output></label>
      ${img ? '' : inks(m)}${words ? fontRows(m, false) : ''}${x ? '' : `<button type="button" class="btn light sm" id="psu">${ic('undo', 'sm')}Back in place</button>`}</div>`;
    frameSel(); fontWire(el, part);
    el.querySelectorAll('input[name]').forEach(i => { i.oninput = () => { if (i.name === 't') { if (x) part().t = i.value; else p[sel] = i.value; } else p[i.name] = num(i.value); draw(); }; i.onchange = done; });
    $('#psr', el).oninput = e => { part().s = e.target.value / 100; draw(); }; $('#ptu', el).oninput = e => { const v = +e.target.value; part().r = Math.abs(v) < 4 ? 0 : v; draw(); }; $('#psr', el).onchange = $('#ptu', el).onchange = done;
    el.querySelectorAll('.pcol button').forEach(b => b.onclick = () => { part().c = b.dataset.k; draw(); done(); el.querySelectorAll('.pcol > *').forEach(q => q.classList.toggle('on', q === b)); });
    const any = $('.any input', el); if (any) { any.oninput = () => { part().c = any.value; draw(); }; any.onchange = () => { done(); el.querySelectorAll('.pcol > *').forEach(q => q.classList.toggle('on', q === any.parentNode)); }; }
    $('#pok', el).onclick = () => pick('');
    $('#psd', el).onclick = () => { if (x) p.ex = p.ex.filter(e => e.id !== sel); else if (sel === 'photo') { p.src = -1; p.photo = null; } else if (sel === 'shop') p.showShop = false; else p[sel] = sel === 'price' ? 0 : ''; sel = ''; draw(); done(); body(); };
    if ($('#psu', el)) $('#psu', el).onclick = () => { const { x: a, y: b, s, r, ...rest } = part(); p.mv[sel] = rest; draw(); done(); };
    if (x) { $('#pcp', el).onclick = () => { const n = { ...part(), id: 'x' + Date.now(), x: (m.x || 0) + .05, y: (m.y || 0) + .05 }; if (POSTER_IMG[m.id]) POSTER_IMG[n.id] = POSTER_IMG[m.id]; p.ex.push(n); draw(); pick(n.id); done(); }; $('#pla', el).onclick = () => { part().back = !part().back; draw(); done(); body(); }; }
  };
  const addOne = e => { const n = p.ex.length; e = { id: 'x' + Date.now(), x: (n % 3 - 1) * .04, y: (n % 4) * .04, ...e }; p.ex.push(e); draw(); pick(e.id); done(); return e; };
  const body = () => {
    const el = $('#pbody', main); main.querySelectorAll('[data-t]').forEach(b => b.classList.toggle('on', !sel && b.dataset.t === tab));
    if (sel) return selBody(el);
    if (tab === 'tpl') {
      const tw = 190, th = Math.round(Math.max(90, Math.min(300, tw * z.h / z.w))), hex = p.hex && !POSTER_TPL[p.tpl].fixed;
      el.innerHTML = `<p class="small muted" style="text-align:center;margin:0 0 10px">Touch anything on the poster to change it</p><div class="ptpl">${Object.entries(POSTER_TPL).map(([a, t]) => `<button type="button" data-tpl="${a}" class="${p.tpl === a ? 'on' : ''}"><canvas width="${tw}" height="${th}"></canvas>${t.name}</button>`).join('')}</div>${POSTER_TPL[p.tpl].fixed ? '' : `<div class="pcol">${POSTER_COLORS.map((c, i) => `<button type="button" data-c="${i}" class="${!hex && p.col === i ? 'on' : ''}" aria-label="Colour ${i + 1}" style="background:linear-gradient(135deg,${c[1]} 0 60%,${c[2]} 60%)"></button>`).join('')}<label class="any ${hex ? 'on' : ''}" aria-label="Any colour"><input type="color" value="${p.hex || '#1d5cff'}"></label></div>`}
        <div class="btns" style="margin:12px 0 0"><label class="btn light">${ic('image')}<span>Own background</span><input type="file" accept="image/*" hidden id="pbg"></label>${p.bgi ? `<button type="button" class="btn light" id="pbx">${ic('trash')}Remove</button>` : ''}</div>`;
      requestAnimationFrame(thumbs);
      el.querySelectorAll('[data-tpl]').forEach(b => b.onclick = () => { p.tpl = b.dataset.tpl; draw(); done(); body(); }); el.querySelectorAll('[data-c]').forEach(b => b.onclick = () => { p.col = +b.dataset.c; p.hex = ''; draw(); done(); body(); });
      const any = $('.any input', el); if (any) { any.oninput = () => { p.hex = any.value; draw(); }; any.onchange = () => { done(); body(); }; }
      $('#pbg', el).onchange = async e => { if (!e.target.files[0]) return; try { const i = await loadImg(await shrinkPhoto(e.target.files[0], 2000, .88)), n = 'b' + Date.now(); if (!i) throw 0; POSTER_IMG[n] = i; p.bgi = n; draw(); done(); body(); } catch (x) { toast('That file is not a picture.'); } }; if ($('#pbx', el)) $('#pbx', el).onclick = () => { p.bgi = ''; draw(); done(); body(); };
    } else if (tab === 'fnt') { el.innerHTML = `<div class="card">${fontRows(p, true)}<p class="small muted" style="margin:0">For one line only: touch it on the poster, then choose its letters.</p></div>`; fontWire(el, () => p); }
    else if (tab === 'add') {
      el.innerHTML = `<div class="padd"><button type="button" data-a="text"><i><em translate="no">Aa</em></i>Words</button><label><i>${ic('image')}</i>Photo<input type="file" accept="image/*" hidden id="pim"></label>${Object.entries(POSTER_ADD).map(([a, d]) => `<button type="button" data-a="${a}"><canvas width="132" height="100"></canvas>${d[0]}</button>`).join('')}</div>`;
      el.querySelectorAll('[data-a] canvas').forEach(c => { const q = c.getContext('2d'), d = POSTER_ADD[c.parentNode.dataset.a], f = Math.min(110 / d[2], 80 / d[3]); q.translate(66, 50); q.fillStyle = posterCol(p)[1]; d[4](q, d[2] * f, Math.max(6, d[3] * f)); });
      el.querySelectorAll('[data-a]').forEach(b => b.onclick = () => { const a = b.dataset.a; addOne({ k: a, t: a === 'text' ? 'Your words' : POSTER_ADD[a][1] }); });
      $('#pim', el).onchange = async e => { if (!e.target.files[0]) return; try { const raw = await loadImg(await shrinkPhoto(e.target.files[0], 1200, .9)); if (!raw) throw 0; const c = posterCut(raw), n = 'x' + Date.now(); POSTER_IMG[n] = c.cut ? c : raw; addOne({ id: n, k: 'img', t: '' }); } catch (x) { toast('That file is not a picture.'); } };
    } else if (tab === 'txt') {
      el.innerHTML = `<form class="card">${F('head', 'Big words', p.head, 'maxlength="90"')}${F('line', 'Small line', p.line, 'maxlength="70"')}<div class="grid2">${F('price', 'Price', p.price || '', 'inputmode="decimal"')}${F('old', 'Old price (crossed out)', p.old || '', 'inputmode="decimal"')}</div>
        ${F('tag', 'Label', p.tag, 'maxlength="30"')}<div class="chips" style="flex-wrap:wrap;margin:-6px 0 14px" translate="no">${POSTER_TAGS.map(t => `<button type="button" class="chip" data-tag="${t}">${t}</button>`).join('')}</div>
        ${F('shop', 'Shop name', p.shop, 'maxlength="50"')}${z.round ? '' : F('foot', 'Phone and address', p.foot, 'maxlength="140"')}<label class="swrow"><span class="grow"><b>Show the shop name and logo</b></span><input type="checkbox" class="swt" name="showShop" ${p.showShop === false ? '' : 'checked'}></label></form>`;
      const f = $('form', el); f.onsubmit = e => e.preventDefault(); f.oninput = e => { const n = e.target.name; p[n] = n === 'showShop' ? e.target.checked : n === 'price' || n === 'old' ? num(e.target.value) : e.target.value; draw(); }; f.onchange = done;
      el.querySelectorAll('[data-tag]').forEach(b => b.onclick = () => { p.tag = f.elements.tag.value = b.dataset.tag; draw(); done(); });
    } else {
      el.innerHTML = `<div class="pphs">${p.srcs.map((s, i) => `<button type="button" class="${i === p.src ? 'on' : ''}" data-i="${i}"><img src="${s}" alt="Photo ${i + 1}"></button>`).join('')}<label>${ic('camera')}Camera<input type="file" accept="image/*" capture="environment" hidden data-f></label><label>${ic('image')}Gallery<input type="file" accept="image/*" hidden data-f></label>${p.photo ? `<button type="button" data-i="-1">${ic('x')}No photo</button>` : ''}</div>
        ${p.photo ? `<label class="swrow"><span class="grow"><b>Cut out the background</b><small>Best when the photo has one plain colour behind the product.</small></span><input type="checkbox" class="swt" id="pcut" ${p.cut && p.canCut ? 'checked' : ''}></label>` : '<p class="small muted">Add a photo of the product. A plain white paper behind it gives the best poster.</p>'}`;
      const redo = async () => { await usePhoto(); draw(); done(); body(); };
      el.querySelectorAll('[data-i]').forEach(b => b.onclick = () => { p.src = +b.dataset.i; p.force = false; redo(); });
      el.querySelectorAll('[data-f]').forEach(i => i.onchange = async () => { if (!i.files[0]) return; try { p.srcs.push(await shrinkPhoto(i.files[0], 1400, .9)); p.src = p.srcs.length - 1; p.cut = true; p.force = false; await redo(); } catch (e) { toast('That file is not a picture.'); } });
      if ($('#pcut', el)) $('#pcut', el).onchange = async e => { p.cut = e.target.checked; p.force = p.cut; await redo(); if (p.cut && !p.canCut) { p.cut = false; done(); toast('The background has many colours, so it stays in the photo.'); body(); } };
    }
  };
  main.querySelectorAll('[data-t]').forEach(b => b.onclick = () => { done(); sel = ''; tab = b.dataset.t; frameSel(); body(); });
  $('#pun', main).onclick = () => step(-1); $('#pre', main).onclick = () => step(1);
  // fingers: one moves (sticks to the middle), two resize and turn, the corner resizes
  const pts = new Map(), pos = e => { const r = cv.getBoundingClientRect(); return [(e.clientX - r.left) * W / r.width, (e.clientY - r.top) * H / r.height]; }; let drag = null, pinch = null;
  const inside = (h, x, y) => { const pad = W * .015, cx = h.x + h.w / 2, cy = h.y + h.h / 2, a = -(h.r || 0), dx = x - cx, dy = y - cy; return Math.abs(dx * Math.cos(a) - dy * Math.sin(a)) < h.w / 2 + pad && Math.abs(dx * Math.sin(a) + dy * Math.cos(a)) < h.h / 2 + pad; };
  const spread = () => { const [a, b] = [...pts.values()]; return [Math.hypot(a[0] - b[0], a[1] - b[1]) || 1, Math.atan2(b[1] - a[1], b[0] - a[0]) * 180 / Math.PI]; };
  const guide = (v, h) => { g.save(); g.strokeStyle = '#ff3d8b'; g.lineWidth = 2.5 * W / Math.max(1, cv.clientWidth); g.beginPath(); if (v) { g.moveTo(W / 2, 0); g.lineTo(W / 2, H); } if (h) { g.moveTo(0, H / 2); g.lineTo(W, H / 2); } g.stroke(); g.restore(); };
  cv.onpointerdown = e => {
    const [x, y] = pos(e); pts.set(e.pointerId, [x, y]); try { cv.setPointerCapture(e.pointerId); } catch (q) { /* the pointer is gone already */ }
    if (pts.size === 2 && sel) { const [d, a] = spread(), m = part(); pinch = { d, a, s: m.s || 1, r: m.r || 0 }; drag = null; return; } if (pts.size > 1) return;
    const own = hits.find(h => h.key === sel && inside(h, x, y)), hit = own || [...hits].reverse().find(h => inside(h, x, y)); pick(hit ? hit.key : ''); if (!hit) return;
    const m = part(); drag = { x, y, mx: m.x || 0, my: m.y || 0, cx: hit.x + hit.w / 2, cy: hit.y + hit.h / 2 };
  };
  cv.onpointermove = e => {
    if (!pts.has(e.pointerId)) return; const [x, y] = pos(e); pts.set(e.pointerId, [x, y]);
    if (pinch && pts.size > 1) { const [d, a] = spread(), m = part(); let r = pinch.r + a - pinch.a; r = ((r + 540) % 360) - 180; m.s = Math.max(.2, Math.min(6, pinch.s * d / pinch.d)); m.r = Math.abs(r) < 5 ? 0 : Math.round(r); return draw(); }
    if (!drag) return; let dx = x - drag.x, dy = y - drag.y; const v = Math.abs(drag.cx + dx - W / 2) < W * .012, h = Math.abs(drag.cy + dy - H / 2) < H * .012; if (v) dx = W / 2 - drag.cx; if (h) dy = H / 2 - drag.cy;
    Object.assign(part(), { x: drag.mx + dx / W, y: drag.my + dy / H }); draw(); if (v || h) guide(v, h);
  };
  cv.onpointerup = cv.onpointercancel = e => { pts.delete(e.pointerId); if (pts.size < 2) pinch = null; if (!pts.size) { drag = null; draw(); done(); } };
  const grip = $('i', box); let gs = null;
  grip.onpointerdown = e => { e.preventDefault(); const h = hits.find(q => q.key === sel), [x, y] = pos(e); if (!h) return; gs = { cx: h.x + h.w / 2, cy: h.y + h.h / 2, s: part().s || 1 }; gs.d = Math.hypot(x - gs.cx, y - gs.cy) || 1; try { grip.setPointerCapture(e.pointerId); } catch (q) { /* gone */ } };
  grip.onpointermove = e => { if (!gs) return; const [x, y] = pos(e); part().s = Math.max(.2, Math.min(6, gs.s * Math.hypot(x - gs.cx, y - gs.cy) / gs.d)); draw(); }; grip.onpointerup = grip.onpointercancel = () => { gs = null; done(); };
  $('#pkeep', main).onclick = () => {
    const c = document.createElement('canvas'), f = 220 / Math.max(z.w, z.h), use = [p.bgi, ...p.ex.filter(e => e.k === 'img').map(e => e.id)].filter(i => POSTER_IMG[i]); c.width = Math.round(z.w * f); c.height = Math.round(z.h * f); posterDraw(c.getContext('2d'), c.width, c.height, p);
    const n = { id: p.mine || Date.now(), item: p.id, size, d: JSON.parse(posterSnap(p)), th: c.toDataURL('image/jpeg', .8), im: Object.fromEntries(use.map(i => [i, posterSmall(POSTER_IMG[i], i === p.bgi ? 1000 : 600)])), ct: Object.fromEntries(use.map(i => [i, !!POSTER_IMG[i].cut])) };
    const raw = p.src >= p.own ? p.photo : null; if (raw) n.ph = posterSmall(raw, 800);
    store.set(posterMineKey(), [n, ...posterMine().filter(x => x.id !== n.id)].slice(0, 12)); if (!posterMine().some(x => x.id === n.id && x.th === n.th)) return toast('This phone has no room for the picture.'); p.mine = n.id; toast('Kept in My designs');
  };
  $('#pshare', main).onclick = e => { done(); posterShare(p, z, e.currentTarget); };
  draw(); body(); steps();
}
/** The finished picture in its exact size: share it or keep it on the phone. */
async function posterShare(p, z, btn) {
  busy(btn, true, 'Preparing…'); await new Promise(r => setTimeout(r, 30)); let url;
  try { const c = document.createElement('canvas'); c.width = z.w; c.height = z.h; posterDraw(c.getContext('2d'), z.w, z.h, p); url = c.toDataURL('image/jpeg', .93); c.width = 0; } catch (e) { return toast('Could not make the picture.'); } finally { busy(btn, false); }
  const file = (String(p.head || 'poster').replace(/[^\p{L}\p{M}\p{N}]+/gu, '-').replace(/^-|-$/g, '').slice(0, 40) || 'poster') + `-${z.w}x${z.h}.jpg`, cap = [p.head, p.price ? picMoney(p.price) : '', p.shop, p.phone].filter(Boolean).join(' · ');
  const how = z.key === 'status' ? 'In the list choose WhatsApp, then My status.' : z.key === 'story' ? 'In the list choose Instagram Stories or Facebook.' : /^ig/.test(z.key) ? 'In the list choose Instagram, then Post.' : /^fb/.test(z.key) ? (z.key === 'fb' ? 'In the list choose Facebook.' : 'Save it, then choose it as your picture on Facebook.') : z.flex ? 'Send this file to the flex printer. It is made in the right shape for your size.' : '';
  const card = sheet(`<h3>Your poster is ready</h3><img class="dzprev" src="${url}" alt="" style="max-height:44vh;width:auto;max-width:100%;margin:0 auto 10px"><p class="small muted" style="text-align:center;margin:0 0 12px"><span>${z.w} × ${z.h}</span>${how ? ` · <span>${how}</span>` : ''}</p>
    ${z.flex || z.key === 'fbc' || z.key === 'fbp' ? '' : `<label class="field"><span>Words sent with it</span><textarea id="pcap" rows="2" data-nofocus="1">${esc(cap)}</textarea></label>`}<div class="sheet-acts"><button class="btn wa" id="ps1">${ic('share')}Share</button>${saveBtn()}</div>`);
  $('#ps1', card).onclick = () => sharePicture(url, file, $('#pcap', card) ? $('#pcap', card).value : '', '');
  saveWire(card, () => [url, file]);
}
