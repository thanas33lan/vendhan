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
