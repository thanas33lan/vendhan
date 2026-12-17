/**
 * "Normal photo or Document?" and the document scanner, used by the website and the Billora app: assets/js/doc_scan.js and
 * mobile/www/scan.js are the same file (tests/payment_files.php checks it). Nothing leaves the phone: no AI, works offline.
 *
 * <input type="file" data-doc>: a tap first asks Normal or Document, then opens the camera / gallery as before. Normal: the
 * photo goes on untouched. Document: docScan(file) finds the paper, the four corners can be dragged, the page is cut out and
 * straightened, shadows are taken off; the clean page replaces the picked file (name scan.jpg) and the input's own change
 * handlers run as if it had been picked. A PDF is left alone.
 */
(function () {
  const OUT = 2000;        // longest side of the finished page (what the server keeps)
  const SRC = 2600;        // longest side of the photo we work on
  const OVER = 0.09;       // a corner may lie this far outside the photo (cut off when the picture was taken)

  // ---------------------------------------------------------------- geometry
  const hypot = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);
  const area = q => Math.abs(q.reduce((s, p, i) => { const n = q[(i + 1) % 4]; return s + p[0] * n[1] - n[0] * p[1]; }, 0)) / 2;
  const convex = q => { let sg = 0; for (let i = 0; i < 4; i++) { const a = q[i], b = q[(i + 1) % 4], c = q[(i + 2) % 4], k = (b[0] - a[0]) * (c[1] - b[1]) - (b[1] - a[1]) * (c[0] - b[0]); if (!k || (sg && Math.sign(k) !== sg)) return false; sg = Math.sign(k); } return true; };
  /** Corners as top-left, top-right, bottom-right, bottom-left. */
  function order(q) {
    const cx = (q[0][0] + q[1][0] + q[2][0] + q[3][0]) / 4, cy = (q[0][1] + q[1][1] + q[2][1] + q[3][1]) / 4;
    const s = [...q].sort((a, b) => Math.atan2(a[1] - cy, a[0] - cx) - Math.atan2(b[1] - cy, b[0] - cx));
    let k = 0; for (let i = 1; i < 4; i++) if (s[i][0] + s[i][1] < s[k][0] + s[k][1]) k = i;
    return [0, 1, 2, 3].map(i => s[(k + i) % 4]);
  }
  /** Lines as [nx, ny, rho] (nx·x + ny·y = rho) → where two meet, or null. */
  const meet = (a, b) => { const d = a[0] * b[1] - a[1] * b[0]; return Math.abs(d) < 1e-6 ? null : [(a[2] * b[1] - a[1] * b[2]) / d, (a[0] * b[2] - a[2] * b[0]) / d]; };
  /** Projective map taking the unit rectangle w × h onto the corners q: [a, b, c, d, e, f, g, h]. */
  function homography(q, w, h) {
    const [[x0, y0], [x1, y1], [x2, y2], [x3, y3]] = q, sx = x0 - x1 + x2 - x3, sy = y0 - y1 + y2 - y3;
    const dx1 = x1 - x2, dx2 = x3 - x2, dy1 = y1 - y2, dy2 = y3 - y2, den = dx1 * dy2 - dx2 * dy1;
    const g = (sx * dy2 - dx2 * sy) / den, k = (dx1 * sy - sx * dy1) / den;
    return [(x1 - x0 + g * x1) / w, (x3 - x0 + k * x3) / h, x0, (y1 - y0 + g * y1) / w, (y3 - y0 + k * y3) / h, y0, g / w, k / h];
  }
  /** Width : height of the real page behind a tilted photo (W × H). Falls back on the side lengths when the sum makes no sense. */
  function pageRatio(q, W, H) {
    const w = (hypot(q[0], q[1]) + hypot(q[3], q[2])) / 2, h = (hypot(q[0], q[3]) + hypot(q[1], q[2])) / 2, plain = w / h;
    const u0 = W / 2, v0 = H / 2, m = q.map(p => [p[0] - u0, p[1] - v0, 1]), [m1, m2, m4, m3] = [m[0], m[1], m[2], m[3]];
    const cross = (a, b) => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]], dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
    const k2 = dot(cross(m1, m4), m3) / dot(cross(m2, m4), m3), k3 = dot(cross(m1, m4), m2) / dot(cross(m3, m4), m2);
    const n2 = m2.map((v, i) => k2 * v - m1[i]), n3 = m3.map((v, i) => k3 * v - m1[i]);
    const big = Math.max(W, H); let f2 = Math.abs(n2[2]) < 0.02 || Math.abs(n3[2]) < 0.02 ? 0 : -(n2[0] * n3[0] + n2[1] * n3[1]) / (n2[2] * n3[2]);
    if (!(f2 > (0.5 * big) ** 2 && f2 < (2.5 * big) ** 2)) f2 = (0.8 * big) ** 2;   // tilted one way only, or no phone has such a lens: take the usual one
    const r = Math.sqrt(((n2[0] ** 2 + n2[1] ** 2) / f2 + n2[2] ** 2) / ((n3[0] ** 2 + n3[1] ** 2) / f2 + n3[2] ** 2));
    return r > plain / 1.5 && r < plain * 1.5 ? r : plain;
  }

  // ---------------------------------------------------------------- finding the paper
  /** Sliding maximum / minimum, radius r, over one channel (rows, then columns). */
  function ext(a, w, h, r, max) {
    const t = new Float32Array(w * h), o = new Float32Array(w * h), pick = max ? Math.max : Math.min;
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { let v = a[y * w + x]; for (let k = Math.max(0, x - r); k <= Math.min(w - 1, x + r); k++) v = pick(v, a[y * w + k]); t[y * w + x] = v; }
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { let v = t[y * w + x]; for (let k = Math.max(0, y - r); k <= Math.min(h - 1, y + r); k++) v = pick(v, t[k * w + x]); o[y * w + x] = v; }
    return o;
  }
  function blur(a, w, h) {   // 1 4 6 4 1 both ways
    const t = new Float32Array(w * h), o = new Float32Array(w * h), c = (v, m) => v < 0 ? 0 : v > m ? m : v;
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const r = y * w; t[r + x] = (a[r + c(x - 2, w - 1)] + a[r + c(x + 2, w - 1)] + 4 * (a[r + c(x - 1, w - 1)] + a[r + c(x + 1, w - 1)]) + 6 * a[r + x]) / 16; }
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) o[y * w + x] = (t[c(y - 2, h - 1) * w + x] + t[c(y + 2, h - 1) * w + x] + 4 * (t[c(y - 1, h - 1) * w + x] + t[c(y + 1, h - 1) * w + x]) + 6 * t[y * w + x]) / 16;
    return o;
  }
  /** The four corners of the paper in a small RGBA picture (about 360 px), or null when nothing looks like a page. */
  function findPaper(px, w, h) {
    let b = look4(px, w, h, 3);
    if (!b || b.score < 0.66) { const c = look4(px, w, h, 0); if (c && (!b || c.score > b.score)) b = c; }   // white paper on a white table: only its thin shadow shows
    return b && b.score > 0.4 ? order(b.q) : null;
  }
  function look4(px, w, h, close) {
    const N = w * h, gx = new Float32Array(N), gy = new Float32Array(N), mag = new Float32Array(N);
    for (let c = 0; c < 3; c++) {   // each colour on its own: white paper on a light-blue table still has an edge
      let a = new Float32Array(N); for (let i = 0; i < N; i++) a[i] = px[i * 4 + c];
      a = blur(close ? ext(ext(a, w, h, close, true), w, h, close, false) : a, w, h);   // closing: the writing and printed lines disappear
      for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) {
        const i = y * w + x, X = a[i + 1 - w] + 2 * a[i + 1] + a[i + 1 + w] - a[i - 1 - w] - 2 * a[i - 1] - a[i - 1 + w], Y = a[i + w - 1] + 2 * a[i + w] + a[i + w + 1] - a[i - w - 1] - 2 * a[i - w] - a[i - w + 1], m = Math.hypot(X, Y);
        if (m > mag[i]) { mag[i] = m; gx[i] = X; gy[i] = Y; }
      }
    }
    const sorted = Float32Array.from(mag).sort(), thr = Math.max(14, Math.min(60, sorted[Math.floor(N * 0.88)]));
    const edge = new Uint8Array(N), D = Math.ceil(Math.hypot(w, h)), TH = 180, acc = new Float32Array(TH * (2 * D + 1));
    const cs = [], sn = []; for (let t = 0; t < TH; t++) { cs.push(Math.cos(t * Math.PI / TH)); sn.push(Math.sin(t * Math.PI / TH)); }
    for (let y = 2; y < h - 2; y++) for (let x = 2; x < w - 2; x++) {
      const i = y * w + x, m = mag[i]; if (m < thr) continue;
      const ux = gx[i] / m, uy = gy[i] / m, a = mag[Math.round(y + uy) * w + Math.round(x + ux)], b = mag[Math.round(y - uy) * w + Math.round(x - ux)];
      if (m < a || m < b) continue;
      edge[i] = 1;
      const t0 = Math.round(((Math.atan2(uy, ux) + Math.PI) % Math.PI) * TH / Math.PI), v = Math.min(m, 160) / 160 + 0.6;
      for (let d = -4; d <= 4; d++) { const t = (t0 + d + TH) % TH; acc[t * (2 * D + 1) + Math.round(x * cs[t] + y * sn[t]) + D] += v * (1 - Math.abs(d) * 0.1); }
    }
    // the strongest lines
    const lines = [], A = acc.slice(), min = Math.min(w, h) * 0.12;
    while (lines.length < 30) {
      let bi = 0; for (let i = 1; i < A.length; i++) if (A[i] > A[bi]) bi = i;
      if (A[bi] < min) break;
      const t = Math.floor(bi / (2 * D + 1)), r = bi % (2 * D + 1) - D;
      lines.push({ l: [cs[t], sn[t], r], t });
      for (let d = -5; d <= 5; d++) { const wrap = t + d < 0 || t + d >= TH, tt = (t + d + TH) % TH, rr = wrap ? -r : r; for (let k = -6; k <= 6; k++) { const q = rr + k + D; if (q >= 0 && q <= 2 * D) A[tt * (2 * D + 1) + q] = 0; } }
    }
    if (lines.length < 2) return null;
    // along each line: how much of it really is an edge, and on which side it is brighter (running sums, so any stretch is quick)
    const prep = (L, border) => {
      const [nx, ny, r] = L.l, sup = new Float32Array(2 * D + 2), sign = new Float32Array(2 * D + 2), seen = new Float32Array(2 * D + 2);
      for (let s = -D; s <= D; s++) {
        const x = nx * r - ny * s, y = ny * r + nx * s; let hit = 0, sg = 0; seen[s + D + 1] = seen[s + D] + (x >= 3 && y >= 3 && x < w - 3 && y < h - 3 ? 1 : 0);
        for (let k = -2; k <= 2 && !hit; k++) { const X = Math.round(x + nx * k), Y = Math.round(y + ny * k); if (X < 0 || Y < 0 || X >= w || Y >= h) continue; const i = Y * w + X; if (edge[i]) { const d = (gx[i] * nx + gy[i] * ny) / mag[i]; if (Math.abs(d) > 0.9) { hit = 1; sg = Math.sign(d); } } }
        sup[s + D + 1] = sup[s + D] + hit; sign[s + D + 1] = sign[s + D] + sg;
      }
      return { ...L, sup, sign, seen, border };
    };
    const side = (L, p, q) => {
      const [nx, ny] = L.l, at = v => Math.max(0, Math.min(2 * D + 1, Math.round(-ny * v[0] + nx * v[1]) + D)); let a = at(p), b = at(q); if (a > b) [a, b] = [b, a];
      const n = L.seen[b] - L.seen[a]; if (n < 12) return [0, 0, 0];   // only the part on the photo counts
      const e = Math.max(6, Math.round((b - a) * 0.1)), a0 = Math.max(0, a - e), b0 = Math.min(2 * D + 1, b + e), out = Math.max(1, L.seen[a] - L.seen[a0]), out2 = Math.max(1, L.seen[b0] - L.seen[b]);
      // the edge runs on past the corner: then it is no corner of the paper (a printed bar on the page, a joint in the table)
      const on = ((L.sup[Math.max(0, a - 2)] - L.sup[a0]) / out + (L.sup[b0] - L.sup[Math.min(2 * D + 1, b + 2)]) / out2) / 2;
      return [Math.min(1, (L.sup[b] - L.sup[a]) / n), (L.sign[b] - L.sign[a]) / n, on];
    };
    const ref = lines[0].t, off = t => { const d = Math.abs(t - ref) % TH; return Math.min(d, TH - d); };
    const one = [], two = [];
    for (const L of lines) (off(L.t) <= 45 ? one : two).push(prep(L));
    for (const L of [{ l: [1, 0, 1], t: 0 }, { l: [1, 0, w - 2], t: 0 }, { l: [0, 1, 1], t: 90 }, { l: [0, 1, h - 2], t: 90 }]) (off(L.t) <= 45 ? one : two).push(prep(L, true));   // a page that runs out of the photo
    const pad = Math.max(w, h) * OVER, inside = p => p && p[0] > -pad && p[1] > -pad && p[0] < w + pad && p[1] < h + pad;
    let best = null;
    for (let a = 0; a < one.length; a++) for (let b = a + 1; b < one.length; b++) for (let c = 0; c < two.length; c++) {
      const p1 = meet(one[a].l, two[c].l), p2 = meet(one[b].l, two[c].l); if (!inside(p1) || !inside(p2)) continue;
      for (let d = c + 1; d < two.length; d++) {
        const p3 = meet(one[b].l, two[d].l), p4 = meet(one[a].l, two[d].l); if (!inside(p3) || !inside(p4)) continue;
        const q = [p1, p2, p3, p4], ar = area(q) / N; if (ar < 0.12 || !convex(q)) continue;
        const LN = [two[c], one[b], two[d], one[a]]; if (LN.filter(l => l.border).length > 2) continue;
        const cx = (p1[0] + p2[0] + p3[0] + p4[0]) / 4, cy = (p1[1] + p2[1] + p3[1] + p4[1]) / 4;
        let sum = 0, low = 1, bright = 0, run = 0, ok = true;
        for (let i = 0; i < 4 && ok; i++) {
          const L = LN[i], p = q[i], r = q[(i + 1) % 4]; if (hypot(p, r) < Math.min(w, h) * 0.18) { ok = false; break; }
          let s, g, on = 0; if (L.border) { s = 0.36; g = 0; } else { [s, g, on] = side(L, p, r); g *= Math.sign(L.l[0] * cx + L.l[1] * cy - L.l[2]); }
          sum += s; run += on; low = Math.min(low, s); bright += g;
        }
        if (!ok || low < 0.33) continue;
        const deg = q.reduce((m, p, i) => { const u = q[(i + 3) % 4], v = q[(i + 1) % 4], c1 = Math.abs(((u[0] - p[0]) * (v[0] - p[0]) + (u[1] - p[1]) * (v[1] - p[1])) / (hypot(u, p) * hypot(v, p))); return Math.max(m, c1); }, 0);
        if (deg > 0.64) continue;   // a corner sharper than 50° is no page
        const score = (sum / 4 * 0.6 + low * 0.4) * (0.45 + 0.55 * Math.sqrt(Math.min(1, ar))) * (1 + 0.25 * bright / 4) * (1 - 0.25 * deg) * (1 - 0.6 * run / 4);
        if (!best || score > best.score) best = { score, q };
      }
    }
    return best;
  }
  /** Puts the corners exactly on the paper's edge, in a bigger picture (they come from a small one). */
  function refine(px, w, h, q, reach) {
    const lum = (x, y, c) => { x = Math.max(0, Math.min(w - 1, Math.round(x))); y = Math.max(0, Math.min(h - 1, Math.round(y))); return px[(y * w + x) * 4 + c]; };
    const L = [0, 1, 2, 3].map(i => {
      const p = q[i], r = q[(i + 1) % 4], len = hypot(p, r), dx = (r[0] - p[0]) / len, dy = (r[1] - p[1]) / len, nx = -dy, ny = dx, pts = [];
      for (let k = 2; k <= 46; k++) {
        const x = p[0] + dx * len * k / 48, y = p[1] + dy * len * k / 48; if (x < 3 || y < 3 || x > w - 4 || y > h - 4) continue;
        let bv = 24, bo = null;
        for (let o = -reach; o <= reach; o++) {
          let m = 0; for (let c = 0; c < 3; c++) { let s = 0; for (let j = 1; j <= 3; j++) s += lum(x + nx * (o + j), y + ny * (o + j), c) - lum(x + nx * (o - j), y + ny * (o - j), c); m = Math.max(m, Math.abs(s)); }
          m *= 1 - 0.3 * Math.abs(o) / reach; if (m > bv) { bv = m; bo = o; }
        }
        if (bo !== null) pts.push([len * k / 48, bo]);
      }
      if (pts.length < 12) return [nx, ny, nx * p[0] + ny * p[1]];
      let a = 0, b = 0, use = pts;
      for (let it = 0; it < 6; it++) {   // straight line through the points, dropping the ones that are off
        const n = use.length, sx = use.reduce((s, v) => s + v[0], 0), sy = use.reduce((s, v) => s + v[1], 0), sxx = use.reduce((s, v) => s + v[0] * v[0], 0), sxy = use.reduce((s, v) => s + v[0] * v[1], 0);
        b = (n * sxy - sx * sy) / (n * sxx - sx * sx || 1); a = (sy - b * sx) / n;
        const e = use.map(v => Math.abs(v[1] - a - b * v[0])).sort((x, y) => x - y), lim = Math.max(1.5, e[Math.floor(n / 2)] * 2), nx2 = use.filter(v => Math.abs(v[1] - a - b * v[0]) <= lim);
        if (nx2.length < 10 || nx2.length === n) break; use = nx2;
      }
      if (use.length < 12 || Math.abs(a) > reach * 1.2 || Math.abs(a + b * len) > reach * 1.2) return [nx, ny, nx * p[0] + ny * p[1]];
      const P = [p[0] + nx * a, p[1] + ny * a], R = [r[0] + nx * (a + b * len), r[1] + ny * (a + b * len)], l2 = hypot(P, R), ux = -(R[1] - P[1]) / l2, uy = (R[0] - P[0]) / l2;
      return [ux, uy, ux * P[0] + uy * P[1]];
    });
    const out = [0, 1, 2, 3].map(i => meet(L[(i + 3) % 4], L[i]));
    return out.every((p, i) => p && hypot(p, q[i]) < reach * 4) && convex(out) ? out : q;
  }

  // ---------------------------------------------------------------- the page: cut out, straighten, clean
  const pause = () => new Promise(r => setTimeout(r));
  async function warp(src, q) {
    const W = src.width, H = src.height, sp = src.getContext('2d').getImageData(0, 0, W, H).data, ratio = pageRatio(q, W, H);
    let w = Math.max(hypot(q[0], q[1]), hypot(q[3], q[2])), h = Math.max(hypot(q[0], q[3]), hypot(q[1], q[2]));
    if (w / h > ratio) h = w / ratio; else w = h * ratio;
    const k = Math.min(1, OUT / Math.max(w, h)); w = Math.max(40, Math.round(w * k)); h = Math.max(40, Math.round(h * k));
    const [a, b, c, d, e, f, g, i] = homography(q, w, h), img = new ImageData(w, h), o = img.data;
    for (let y = 0; y < h; y++) {
      if (y % 400 === 399) await pause();   // the screen stays alive
      for (let x = 0; x < w; x++) {
        const z = g * x + i * y + 1; let X = (a * x + b * y + c) / z, Y = (d * x + e * y + f) / z;
        const n = (y * w + x) * 4; if (X < -1 || Y < -1 || X > W || Y > H) { o[n] = o[n + 1] = o[n + 2] = o[n + 3] = 255; continue; }   // not on the photo
        X = X < 0 ? 0 : X > W - 1.001 ? W - 1.001 : X; Y = Y < 0 ? 0 : Y > H - 1.001 ? H - 1.001 : Y;
        const x0 = X | 0, y0 = Y | 0, fx = X - x0, fy = Y - y0, s = (y0 * W + x0) * 4, t = s + W * 4;
        for (let m = 0; m < 3; m++) o[n + m] = (sp[s + m] * (1 - fx) + sp[s + 4 + m] * fx) * (1 - fy) + (sp[t + m] * (1 - fx) + sp[t + 4 + m] * fx) * fy;
        o[n + 3] = 255;
      }
    }
    return img;
  }
  /** mode 'colour' | 'bw': how bright the bare paper is at every place is worked out, and divided away (shadows, yellow light). */
  async function clean(img, mode) {
    const { width: w, height: h, data: p } = img, B = 16, bw = Math.ceil(w / B), bh = Math.ceil(h / B), out = new ImageData(w, h), o = out.data, bg = [];
    for (let c = 0; c < 3; c++) {
      let g = new Float32Array(bw * bh);
      for (let y = 0; y < bh; y++) for (let x = 0; x < bw; x++) {
        const H = new Uint16Array(64); let n = 0;
        for (let Y = y * B; Y < Math.min(h, y * B + B); Y += 2) for (let X = x * B; X < Math.min(w, x * B + B); X += 2) { H[p[(Y * w + X) * 4 + c] >> 2]++; n++; }
        let k = 63, s = 0; while (k > 0 && (s += H[k]) < n * 0.2) k--;
        g[y * bw + x] = k * 4 + 2;
      }
      g = blur(ext(ext(g, bw, bh, 4, true), bw, bh, 4, false), bw, bh);   // closing: thick print and stamps do not count as a shadow
      const top = Float32Array.from(g).sort()[Math.floor(g.length * 0.9)]; for (let i = 0; i < g.length; i++) g[i] = Math.max(g[i], top * 0.35, 24);
      bg.push(g);
    }
    await pause();
    const lut = new Uint8ClampedArray(512), lo = mode === 'bw' ? 0.38 : 0.1, hi = mode === 'bw' ? 0.84 : 0.91;
    for (let i = 0; i < 512; i++) { let t = Math.max(0, Math.min(1, (i / 400 - lo) / (hi - lo))); if (mode === 'bw') t = t * t * (3 - 2 * t); lut[i] = 255 * t; }
    const v = [0, 0, 0];
    for (let y = 0; y < h; y++) {
      if (y % 400 === 399) await pause();
      const Y = Math.max(0, Math.min(bh - 1.001, (y + 0.5) / B - 0.5)), y0 = Y | 0, fy = Y - y0, r0 = y0 * bw, r1 = Math.min(bh - 1, y0 + 1) * bw;
      for (let x = 0; x < w; x++) {
        const X = Math.max(0, Math.min(bw - 1.001, (x + 0.5) / B - 0.5)), x0 = X | 0, x1 = Math.min(bw - 1, x0 + 1), fx = X - x0, n = (y * w + x) * 4;
        for (let c = 0; c < 3; c++) { const g = bg[c]; v[c] = p[n + c] / ((g[r0 + x0] * (1 - fx) + g[r0 + x1] * fx) * (1 - fy) + (g[r1 + x0] * (1 - fx) + g[r1 + x1] * fx) * fy) * 400; }
        if (mode === 'bw') o[n] = o[n + 1] = o[n + 2] = lut[Math.min(511, (v[0] * 0.3 + v[1] * 0.59 + v[2] * 0.11) | 0)];
        else for (let c = 0; c < 3; c++) o[n + c] = lut[Math.min(511, v[c] | 0)];
        o[n + 3] = 255;
      }
    }
    return out;
  }

  // ---------------------------------------------------------------- pictures and canvases
  const canvas = (w, h) => { const c = document.createElement('canvas'); c.width = w; c.height = h; return c; };
  const sized = (src, w, h, max) => { const k = Math.min(1, max / Math.max(w, h)), c = canvas(Math.max(1, Math.round(w * k)), Math.max(1, Math.round(h * k))), g = c.getContext('2d', { willReadFrequently: true }); g.imageSmoothingQuality = 'high'; g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(src, 0, 0, c.width, c.height); return c; };
  const load = file => new Promise((ok, no) => {
    const img = new Image(), u = URL.createObjectURL(file);
    img.onload = () => { const c = sized(img, img.naturalWidth, img.naturalHeight, SRC); URL.revokeObjectURL(u); ok(c); };
    img.onerror = () => { URL.revokeObjectURL(u); no(new Error('This photo could not be read')); };
    img.src = u;
  });
  const turned = c => { const t = canvas(c.height, c.width), g = t.getContext('2d', { willReadFrequently: true }); g.translate(t.width, 0); g.rotate(Math.PI / 2); g.drawImage(c, 0, 0); return t; };
  /** Corners of the paper in a canvas, or null. */
  function detect(c) {
    const s = sized(c, c.width, c.height, 360), d = s.getContext('2d').getImageData(0, 0, s.width, s.height).data, q = findPaper(d, s.width, s.height);
    if (!q) return null;
    const m = sized(c, c.width, c.height, 1300), k = m.width / s.width, r = refine(m.getContext('2d').getImageData(0, 0, m.width, m.height).data, m.width, m.height, q.map(p => [(p[0] + 0.5) * k, (p[1] + 0.5) * k]), Math.ceil(k * 2.5));
    const z = c.width / m.width;
    const o = OVER * Math.max(c.width, c.height);
    return r.map(p => [Math.max(-o, Math.min(c.width + o, p[0] * z)), Math.max(-o, Math.min(c.height + o, p[1] * z))]);
  }

  // ---------------------------------------------------------------- screens
  const CSS = `.dscan { position: fixed; inset: 0; z-index: 9500; background: #0a0d16; color: #fff; display: flex; flex-direction: column; align-items: center; gap: 12px; font-size: 15px;
      padding: calc(14px + env(safe-area-inset-top, 0px)) 14px calc(16px + env(safe-area-inset-bottom, 0px)); box-sizing: border-box; -webkit-user-select: none; user-select: none; }
    .dscan .ds-t { font-weight: 600; font-size: 17px; text-align: center; } .dscan .ds-h { opacity: .78; font-size: 13px; text-align: center; min-height: 1.3em; }
    .dscan .ds-s { flex: 1; min-height: 0; width: 100%; display: flex; align-items: center; justify-content: center; position: relative; }
    .dscan .ds-p { position: relative; touch-action: none; } .dscan .ds-p canvas { display: block; border-radius: 4px; }
    .dscan svg { position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible; pointer-events: none; }
    .dscan svg polygon { fill: rgba(80, 150, 255, .16); stroke: #5b9dff; stroke-width: 2.5; stroke-linejoin: round; }
    .dscan .ds-c { position: absolute; width: 48px; height: 48px; margin: -24px 0 0 -24px; padding: 0 !important; border-radius: 50% !important; background: none !important; touch-action: none; cursor: grab; }
    .dscan .ds-c::after { content: ""; position: absolute; inset: 12px; border-radius: 50%; background: rgba(255, 255, 255, .28); border: 3px solid #fff; box-shadow: 0 0 0 1.5px #2f6fe0, 0 1px 6px rgba(0, 0, 0, .5); box-sizing: border-box; }
    .dscan .ds-c:focus-visible { outline: 3px solid #ffd35c; outline-offset: -6px; }
    .dscan .ds-m { position: absolute; top: 0; width: 112px; height: 112px; border-radius: 50%; border: 3px solid #fff; box-shadow: 0 2px 12px rgba(0, 0, 0, .6); overflow: hidden; display: none; z-index: 2; background: #000; pointer-events: none; }
    .dscan .ds-b { display: flex; gap: 8px; width: 100%; max-width: 460px; } .dscan .ds-b button { flex: 1; min-width: 0; }
    .dscan button { border: 0; border-radius: 12px; padding: 12px 10px; font: inherit; font-weight: 600; background: rgba(255, 255, 255, .15); color: #fff; cursor: pointer; }
    .dscan button[aria-pressed=true] { background: #2f6fe0; } .dscan .ds-ok { background: #fff !important; color: #10131f !important; } .dscan button:disabled { opacity: .45; }
    .dscan .ds-w { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; } .dscan .ds-w i { width: 38px; height: 38px; border-radius: 50%; border: 4px solid rgba(255, 255, 255, .25); border-top-color: #fff; animation: dsr .8s linear infinite; }
    @keyframes dsr { to { transform: rotate(1turn); } }
    .dask { position: fixed; inset: 0; z-index: 9500; background: rgba(8, 10, 18, .55); display: flex; align-items: flex-end; justify-content: center; font-size: 15px; }
    @media (min-width: 640px) { .dask { align-items: center; } .dask .da-c { border-radius: 18px !important; } }
    .dask .da-c { background: #fff; color: #10131f; width: 100%; max-width: 460px; border-radius: 18px 18px 0 0; padding: 18px 16px calc(18px + env(safe-area-inset-bottom, 0px)); box-sizing: border-box; box-shadow: 0 -6px 30px rgba(0, 0, 0, .25); }
    .dask .da-t { font-weight: 700; font-size: 17px; margin: 0 2px 12px; } .dask .da-o { display: flex; gap: 10px; }
    .dask button { font: inherit; color: inherit; border: 1.5px solid #d5dae6; background: #f7f8fb; border-radius: 14px; cursor: pointer; } .dask button:focus-visible { outline: 3px solid #2f6fe0; outline-offset: 2px; }
    .dask .da-o button { flex: 1; min-width: 0; padding: 16px 10px; text-align: center; display: flex; flex-direction: column; align-items: center; gap: 6px; } .dask .da-o b { font-size: 16px; } .dask .da-o small { font-size: 12.5px; color: #5a6377; line-height: 1.35; }
    .dask .da-o svg { width: 34px; height: 34px; stroke: #2f6fe0; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
    .dask .da-x { display: block; width: 100%; margin-top: 12px; padding: 12px; border-color: transparent; font-weight: 600; }`;
  const css = () => { if (document.getElementById('dscancss')) return; const st = document.createElement('style'); st.id = 'dscancss'; st.textContent = CSS; document.head.appendChild(st); };
  const ICON = { normal: '<path d="M3 8h4l2-3h6l2 3h4v12H3z"/><circle cx="12" cy="13" r="4"/>', doc: '<path d="M4 8V4h4M16 4h4v4M20 16v4h-4M8 20H4v-4"/><path d="M8 9h8M8 12h8M8 15h5"/>', gallery: '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.8"/><path d="M4 18l5-5 4 4 3-3 4 4"/>' };
  /** A screen over everything: Escape and the app's back button (window.photoCropCancel, as for the square crop) close it. */
  function overlay(el, cancel) {
    const was = document.activeElement;
    const key = e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cancel(); } else if (e.key === 'Tab') { const f = [...el.querySelectorAll('button')].filter(b => !b.disabled && b.offsetParent); if (f.length && (!el.contains(document.activeElement) || document.activeElement === (e.shiftKey ? f[0] : f[f.length - 1]))) { e.preventDefault(); f[e.shiftKey ? f.length - 1 : 0].focus(); } } };
    css(); document.body.appendChild(el); document.addEventListener('keydown', key, true); window.photoCropCancel = cancel;
    const b = el.querySelector('button'); if (b) b.focus({ preventScroll: true });
    return () => { document.removeEventListener('keydown', key, true); el.remove(); if (window.photoCropCancel === cancel) delete window.photoCropCancel; if (was && was.isConnected && was.focus) was.focus({ preventScroll: true }); };
  }
  /** Big buttons to choose from; pick(value) runs inside the tap (so a file window may open). */
  function ask(title, opts, pick) {
    const el = document.createElement('div'); el.className = 'dask'; el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.setAttribute('aria-label', title);
    el.innerHTML = `<div class="da-c"><div class="da-t">${title}</div><div class="da-o">${opts.map(([v, i, t, s]) => `<button type="button" data-v="${v}"><svg viewBox="0 0 24 24" aria-hidden="true">${ICON[i]}</svg><b>${t}</b>${s ? `<small>${s}</small>` : ''}</button>`).join('')}</div><button type="button" class="da-x">Cancel</button></div>`;
    const close = overlay(el, () => close());
    el.addEventListener('click', e => { e.stopPropagation(); const b = e.target.closest('[data-v]'); if (b) { close(); pick(b.dataset.v); } else if (e.target === el || e.target.closest('.da-x')) close(); });
  }

  /** Photo of a page → the clean page as a JPEG Blob; null = cancelled, 'retake' = take it again (only offered with opts.retake). */
  window.docScan = async (file, opts = {}) => {
    const el = document.createElement('div'); el.className = 'dscan'; el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.setAttribute('aria-label', 'Scan document');
    el.innerHTML = '<div class="ds-t">Scan document</div><div class="ds-h">Looking for the paper…</div><div class="ds-s"><div class="ds-w"><i></i></div></div><div class="ds-b"><button type="button">Cancel</button></div>';
    let done, gone = false; const result = new Promise(r => { done = r; });
    const end = v => { if (gone) return; gone = true; close(); done(v); };
    const close = overlay(el, () => end(null)); el.querySelector('button').onclick = () => end(null);
    let fit = () => {};
    const refit = () => fit(); addEventListener('resize', refit);
    const head = el.querySelector('.ds-t'), hint = el.querySelector('.ds-h'), stage = el.querySelector('.ds-s'), bar = el.querySelector('.ds-b');
    const spin = () => { stage.querySelector('.ds-w') || stage.insertAdjacentHTML('beforeend', '<div class="ds-w"><i></i></div>'); bar.querySelectorAll('button').forEach(b => { b.disabled = true; }); };
    const show = (c, box) => { const o = box && q.some(p => p[0] < 0 || p[1] < 0 || p[0] > src.width || p[1] > src.height) ? 1 + 2 * OVER * 0.8 : 1, k = Math.min((stage.clientWidth - 24) / c.width / o, (stage.clientHeight - 12) / c.height / o, 1.5); c.style.width = Math.round(c.width * k) + 'px'; c.style.height = Math.round(c.height * k) + 'px'; if (box) { box.style.width = c.style.width; box.style.height = c.style.height; } return k; };
    let src, q, found;
    const look = () => { q = detect(src); found = !!q; const i = 0.06; q = q || [[src.width * i, src.height * i], [src.width * (1 - i), src.height * i], [src.width * (1 - i), src.height * (1 - i)], [src.width * i, src.height * (1 - i)]]; };

    function corners() {   // step 1: the paper on the photo, corners to drag
      head.textContent = 'Set the corners';
      hint.textContent = found ? 'Paper found · drag a corner if it is not on the edge' : 'Paper not found · drag the 4 corners onto it';
      stage.innerHTML = '<div class="ds-p"><svg><polygon/></svg></div><div class="ds-m"></div>';
      const box = stage.firstChild, view = sized(src, src.width, src.height, 1400), lens = stage.querySelector('.ds-m'), poly = box.querySelector('polygon'); box.prepend(view);
      const zoom = canvas(224, 224); zoom.style.width = zoom.style.height = '112px'; lens.appendChild(zoom);
      const names = ['Top left corner', 'Top right corner', 'Bottom right corner', 'Bottom left corner'];
      const dots = names.map((n, i) => { const b = document.createElement('button'); b.type = 'button'; b.className = 'ds-c'; b.setAttribute('aria-label', n); box.appendChild(b); return b; });
      let k = 1;   // screen px per photo px
      const draw = () => { poly.setAttribute('points', q.map(p => p[0] * k + ',' + p[1] * k).join(' ')); dots.forEach((d, i) => { d.style.left = q[i][0] * k + 'px'; d.style.top = q[i][1] * k + 'px'; }); poly.style.stroke = convex(q) ? '' : '#ff6b6b'; bar.querySelector('.ds-ok').disabled = !convex(q); };
      fit = () => { k = show(view, box) * view.width / src.width; draw(); };
      const magnify = i => {   // what is under the finger
        const g = zoom.getContext('2d'), r = 46 / k / 2, [x, y] = q[i]; g.fillStyle = '#000'; g.fillRect(0, 0, 224, 224); g.drawImage(src, x - r, y - r, 2 * r, 2 * r, 0, 0, 224, 224);
        g.strokeStyle = '#5b9dff'; g.lineWidth = 4; for (const j of [(i + 1) % 4, (i + 3) % 4]) { g.beginPath(); g.moveTo(112, 112); g.lineTo(112 + (q[j][0] - x) * 112 / r, 112 + (q[j][1] - y) * 112 / r); g.stroke(); }
        lens.style.display = 'block'; const right = x * k < box.clientWidth / 2; lens.style.left = right ? 'auto' : '0'; lens.style.right = right ? '0' : 'auto';
      };
      const move = (i, x, y) => { const o = OVER * Math.max(src.width, src.height); q[i] = [Math.max(-o, Math.min(src.width + o, x)), Math.max(-o, Math.min(src.height + o, y))]; draw(); };
      dots.forEach((d, i) => {
        let at = null;
        d.addEventListener('pointerdown', e => { e.preventDefault(); d.setPointerCapture(e.pointerId); at = [e.clientX - q[i][0] * k, e.clientY - q[i][1] * k]; magnify(i); });
        d.addEventListener('pointermove', e => { if (at) { move(i, (e.clientX - at[0]) / k, (e.clientY - at[1]) / k); magnify(i); } });
        for (const t of ['pointerup', 'pointercancel', 'lostpointercapture']) d.addEventListener(t, () => { at = null; lens.style.display = 'none'; });
        d.addEventListener('keydown', e => { const m = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key]; if (m) { e.preventDefault(); const s = (e.shiftKey ? 20 : 4) / k; move(i, q[i][0] + m[0] * s, q[i][1] + m[1] * s); } });
      });
      bar.innerHTML = `<button type="button" data-a="x">${opts.retake ? 'Retake' : 'Cancel'}</button><button type="button" data-a="all">Whole photo</button><button type="button" data-a="turn">Rotate</button><button type="button" class="ds-ok" data-a="next">Next</button>`;
      bar.onclick = async e => {
        const a = e.target.closest('[data-a]')?.dataset.a; if (!a) return;
        if (a === 'x') end(opts.retake ? 'retake' : null);
        if (a === 'all') { q = [[0, 0], [src.width, 0], [src.width, src.height], [0, src.height]]; draw(); }
        if (a === 'turn') { const H = src.height; src = turned(src); q = order(q.map(([x, y]) => [H - y, x])); corners(); }
        if (a === 'next') { spin(); await pause(); await pause(); page(); }
      };
      fit();
    }
    async function page() {   // step 2: the clean page
      try {
        q = order(q);
        const flat = await warp(src, q), made = {}; let mode = '', out, busy = false, turns = 0;
        if (gone) return;
        const set = async m => {
          if (busy) return; busy = true; if (!made[m] && out) { spin(); await pause(); }
          if (!made[m]) { const im = m === 'plain' ? flat : await clean(flat, m); made[m] = canvas(im.width, im.height); made[m].getContext('2d').putImageData(im, 0, 0); for (let i = 0; i < turns % 4; i++) made[m] = turned(made[m]); }
          busy = false; if (gone) return;
          mode = m; out = made[m]; stage.innerHTML = ''; stage.appendChild(out); fit = () => show(out); fit();
          modes.querySelectorAll('button').forEach(b => { b.disabled = false; b.setAttribute('aria-pressed', b.dataset.m === m); }); bar.querySelectorAll('button').forEach(b => { b.disabled = false; });
        };
        head.textContent = 'Check the page'; hint.textContent = '';
        const modes = document.createElement('div'); modes.className = 'ds-b';
        modes.innerHTML = '<button type="button" data-m="colour">Colour</button><button type="button" data-m="bw">Black & white</button><button type="button" data-m="plain">Original</button>';
        hint.replaceChildren(modes); hint.style.opacity = 1; hint.style.width = '100%'; hint.style.display = 'flex'; hint.style.justifyContent = 'center';
        modes.onclick = e => { const b = e.target.closest('[data-m]'); if (b && b.dataset.m !== mode) set(b.dataset.m); };
        bar.innerHTML = `<button type="button" data-a="back">Corners</button><button type="button" data-a="turn">Rotate</button>${opts.retake ? '<button type="button" data-a="again">Retake</button>' : ''}<button type="button" class="ds-ok" data-a="use">Use</button>`;
        bar.onclick = e => {
          const a = e.target.closest('[data-a]')?.dataset.a; if (!a || busy) return;
          if (a === 'back') { hint.removeAttribute('style'); corners(); }
          if (a === 'again') end('retake');
          if (a === 'turn') { for (const m in made) made[m] = turned(made[m]); turns++; out = made[mode]; stage.innerHTML = ''; stage.appendChild(out); fit(); }
          if (a === 'use') { spin(); out.toBlob(b => end(b), 'image/jpeg', 0.86); }
        };
        await set('colour');
      } catch (err) { end(Object.assign(new Error('This photo could not be read'), { cause: err })); }
    }
    result.then(() => removeEventListener('resize', refit));
    try { src = await load(file); await pause(); look(); if (!gone) corners(); } catch (e) { if (!gone) end(e); }
    const v = await result; if (v instanceof Error) throw v;
    return v;
  };
  window.docScan.parts = { findPaper, detect, warp, clean, order, pageRatio };   // for tests

  // ---------------------------------------------------------------- <input type="file" data-doc>
  const mine = t => t instanceof HTMLInputElement && t.type === 'file' && t.hasAttribute('data-doc');
  const pass = new WeakSet(), kind = new WeakMap(), lent = new WeakSet();   // lent: "capture" put on by us for one picture
  const open = (inp, cam) => { if (cam) { inp.setAttribute('capture', 'environment'); lent.add(inp); } pass.add(inp); inp.click(); pass.delete(inp); };
  document.addEventListener('click', e => {
    const inp = e.target; if (!mine(inp) || pass.has(inp) || inp.disabled) return;
    e.preventDefault(); e.stopImmediatePropagation();
    if (lent.has(inp)) { inp.removeAttribute('capture'); lent.delete(inp); }
    const pdf = /pdf/.test(inp.accept || '');
    ask('What is this photo?', [['normal', 'normal', pdf ? 'Normal / PDF' : 'Normal', 'A photo, kept as it is'], ['doc', 'doc', 'Document', 'Bill, receipt, slip: cut out, straight and clear']], k => {
      kind.set(inp, k);
      // a phone's browser may offer only the gallery: ask which, like the app's two buttons
      if (!inp.hasAttribute('capture') && !inp.dataset.picked && !window.BilloraNative && !window.Capacitor && matchMedia('(pointer: coarse)').matches) ask(k === 'doc' ? 'Document' : 'Photo', [['cam', 'normal', 'Camera', ''], ['gal', 'gallery', pdf ? 'Gallery / PDF' : 'Gallery', '']], s => open(inp, s === 'cam'));
      else open(inp);
    });
  }, true);
  document.addEventListener('change', async e => {
    const inp = e.target; if (!mine(inp) || pass.has(inp) || kind.get(inp) !== 'doc') return;
    const files = [...inp.files]; if (!files.some(f => /^image\//.test(f.type))) return;
    e.preventDefault(); e.stopImmediatePropagation();
    const dt = new DataTransfer(); let n = 0, again = false;
    for (const f of files) {
      if (!/^image\//.test(f.type)) { dt.items.add(f); n++; continue; }
      let b; try { b = await window.docScan(f, { retake: files.length === 1 }); } catch (err) { alert(err.message); continue; }
      if (b === 'retake') { again = true; break; }
      if (b) { dt.items.add(new File([b], files.length > 1 ? 'scan-' + (n + 1) + '.jpg' : 'scan.jpg', { type: 'image/jpeg' })); n++; }
    }
    if (again) { inp.value = ''; return open(inp); }
    if (!n) { inp.value = ''; inp.dispatchEvent(new CustomEvent('doccancel')); return; }
    inp.files = dt.files;
    pass.add(inp); inp.dispatchEvent(new Event('change', { bubbles: true })); pass.delete(inp);
  }, true);
})();
