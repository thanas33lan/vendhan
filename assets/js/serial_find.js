/**
 * Serial numbers from what a scanner or a photo gives. Used by the website and the Billora app: assets/js/serial_find.js and
 * mobile/www/serial_find.js are the same file (tests/item_serials.php checks it).
 */
/** The numbers in a serial box: one per line (commas too), no repeats. */
function snSplit(t) { const seen = new Set(); return String(t || '').split(/[\n,;]+/).map(x => x.trim()).filter(x => x && !seen.has(x.toUpperCase()) && seen.add(x.toUpperCase())); }
/** A product's EAN / UPC barcode (right check digit): the same on every unit, so not a serial number. */
function isEan(c) { return /^(\d{8}|\d{12,13})$/.test(c) && [...c].reverse().reduce((t, d, i) => t + d * (i % 2 ? 3 : 1), 0) % 10 === 0; }
/**
 * What a label says → { sure: numbers marked "S/N" / "Serial No" or alone in a barcode, maybe: others that could be one }.
 * codes: contents of barcodes / QR codes; text: lines printed on the label.
 */
function snFind(codes, text = []) {
  const sure = [], maybe = [], add = (L, x) => { x = x.replace(/^[^A-Za-z0-9]+|[^A-Za-z0-9]+$/g, ''); if (x.length >= 4 && x.length <= 80 && /\d/.test(x)) L.push(x); };
  const marked = t => { for (const m of t.matchAll(/(?:^|[^A-Za-z0-9])(?:s\s?[\/.]\s?n|sn|serial|s[lr]\.?\s?no)\b[ .]*(?:number|num|no)?[\s.:=#-]*([A-Za-z0-9][A-Za-z0-9\-\/]{3,})/gi)) add(sure, m[1]); };
  const words = t => t.split(/[\s,;|=&?#:"<>()\[\]{}\/]+/).filter(w => w.length >= 6 && /\d/.test(w) && !/^\d{1,2}[-.]\d{1,2}[-.]\d{2,4}$/.test(w) && !/^\d+\.\d{1,2}$/.test(w)).forEach(w => add(maybe, w));
  for (const c of codes.map(x => String(x || '').trim()).filter(Boolean)) {
    if (!/[\s,;|=&?#:\/]/.test(c)) { add(isEan(c) ? maybe : sure, c); continue; }
    marked(c); words(c);
  }
  const t = text.join('\n'); marked(t); words(t);
  const a = snSplit(sure.join('\n')), up = new Set(a.map(x => x.toUpperCase()));
  return { sure: a, maybe: snSplit(maybe.join('\n')).filter(x => !up.has(x.toUpperCase())).slice(0, 24) };
}

// ---- IMEI (mobile phone shops: Settings → "Mobile phones: IMEI numbers")
/** An IMEI: 15 digits, the last one a check digit (Luhn). */
function imeiOk(s) {
  if (!/^\d{15}$/.test(s)) return false;
  let t = 0;
  for (let i = 0; i < 15; i++) { let d = +s[i]; if (i % 2) { d *= 2; if (d > 9) d -= 9; } t += d; }
  return t % 10 === 0;
}
/**
 * IMEI numbers in what a scanner or a photo gave → { ok: right check digit, check: 15 digits with a wrong one (misread?) }.
 * Printed as one run ("352099001761481", "…/01") or in the usual groups ("35 209900 176148 1").
 */
function imeiFind(codes, text = []) {
  const ok = [], check = [], seen = new Set(), all = [...codes, ...text].map(x => String(x || '')).join('\n');
  const put = d => { if (d.length !== 15 || seen.has(d)) return; seen.add(d); (imeiOk(d) ? ok : check).push(d); };
  for (const m of all.matchAll(/(?<!\d)(?:\d{2}[ -]\d{6}[ -]\d{6}[ -]\d|\d{15})(?!\d)/g)) put(m[0].replace(/\D/g, ''));   // in the order printed: IMEI 1 first
  return { ok, check };
}
/** Mobile phone shops: every "serial number" reads "serial / IMEI number", "S/N" reads "IMEI". */
function snImeiWords(s) {
  if (!s || /IMEI/.test(s) || !/serial|S\/N/i.test(s)) return s;
  return s.replace(/\b(serial)(?=\s+(?:numbers?|nos?\b|no\.))/gi, '$1 / IMEI').replace(/\bS\/N\b/g, 'IMEI');
}
/**
 * Keeps the words on a page in IMEI form, also for what is drawn later (not typed text or names marked translate="no").
 * on(): whether it applies now (the app: the shop in use is a mobile phone shop); left out = always.
 */
function snImeiPage(root, on) {
  const skip = n => { if (on && !on()) return true; const p = n.nodeType === 1 ? n : n.parentElement; return !p || !!p.closest('textarea, script, style, [contenteditable], [translate="no"]'); };
  const fixText = n => { if (skip(n)) return; const v = snImeiWords(n.nodeValue); if (v !== n.nodeValue) n.nodeValue = v; };
  const fixEl = el => { for (const a of ['placeholder', 'title', 'aria-label']) { const v = el.getAttribute && el.getAttribute(a); if (v) { const w = snImeiWords(v); if (w !== v) el.setAttribute(a, w); } } };
  const fix = node => {
    if (node.nodeType === 3) return fixText(node);
    if (node.nodeType !== 1 || skip(node)) return;
    fixEl(node); node.querySelectorAll('[placeholder], [title], [aria-label]').forEach(fixEl);
    const w = document.createTreeWalker(node, NodeFilter.SHOW_TEXT); for (let t; (t = w.nextNode());) fixText(t);
  };
  fix(root);
  new MutationObserver(ms => ms.forEach(m => m.type === 'characterData' ? fixText(m.target) : m.type === 'attributes' ? fixEl(m.target) : m.addedNodes.forEach(fix)))
    .observe(root, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['placeholder', 'title', 'aria-label'] });
}
