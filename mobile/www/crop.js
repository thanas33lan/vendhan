/**
 * Square (1:1) photo crop, used by the website and the Billora app: assets/js/photo_crop.js and mobile/www/crop.js are the
 * same file (tests/app_bill_date.php checks it). photoCrop(file) opens the picture full screen: drag to move, pinch / wheel /
 * slider to zoom, turn it. Resolves to a JPEG data URL (512 × 512), or null when cancelled; rejects when it is no picture.
 * Website: an <input type="file" data-square> inside a form is cropped first, then its form is sent with the square picture.
 */
(function () {
  const CSS = `.pcrop { position: fixed; inset: 0; z-index: 9500; background: rgba(8, 10, 18, .96); color: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center;
      gap: 16px; padding: 20px 16px calc(20px + env(safe-area-inset-bottom, 0px)); box-sizing: border-box; font-size: 15px; }
    .pcrop .pc-t { font-weight: 600; font-size: 17px; } .pcrop .pc-h { opacity: .75; font-size: 13px; text-align: center; }
    .pcrop .pc-s { position: relative; width: min(86vw, 52vh, 420px); aspect-ratio: 1; border-radius: 14px; overflow: hidden; touch-action: none; cursor: grab; background: #fff; outline: none; }
    .pcrop .pc-s:active { cursor: grabbing; } .pcrop .pc-s:focus-visible { box-shadow: 0 0 0 3px #7aa2ff; }
    .pcrop canvas { width: 100%; height: 100%; display: block; }
    .pcrop .pc-s::after { content: ""; position: absolute; inset: 0; border-radius: 50%; box-shadow: 0 0 0 999px rgba(8, 10, 18, .45), inset 0 0 0 2px rgba(255, 255, 255, .85); pointer-events: none; z-index: 1; }
    .pcrop .pc-z { display: flex; align-items: center; gap: 12px; width: min(86vw, 420px); } .pcrop .pc-z input { flex: 1; min-width: 0; accent-color: #7aa2ff; }
    .pcrop .pc-b { display: flex; gap: 10px; width: min(86vw, 420px); }
    .pcrop button { border: 0; border-radius: 12px; padding: 12px 14px; font: inherit; font-weight: 600; background: rgba(255, 255, 255, .16); color: #fff; cursor: pointer; }
    .pcrop .pc-b button { flex: 1; } .pcrop .pc-ok { background: #fff !important; color: #10131f !important; }`;
  const load = file => new Promise((ok, no) => {
    const img = new Image(), u = URL.createObjectURL(file);
    img.onload = () => {   // kept at most 2000 px, upright, on white (a see-through PNG)
      const k = Math.min(1, 2000 / Math.max(img.naturalWidth, img.naturalHeight)), c = document.createElement('canvas');
      c.width = Math.max(1, Math.round(img.naturalWidth * k)); c.height = Math.max(1, Math.round(img.naturalHeight * k));
      const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(u); ok(c);
    };
    img.onerror = () => { URL.revokeObjectURL(u); no(new Error('This photo could not be read')); };
    img.src = u;
  });
  window.photoCrop = async (file, side = 512) => {
    let src = await load(file);
    if (!document.getElementById('pcropcss')) { const st = document.createElement('style'); st.id = 'pcropcss'; st.textContent = CSS; document.head.appendChild(st); }
    const el = document.createElement('div');
    el.className = 'pcrop'; el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true'); el.setAttribute('aria-label', 'Crop the photo');
    el.innerHTML = `<div class="pc-t">Crop the photo</div><div class="pc-s" tabindex="0"><canvas width="640" height="640"></canvas></div>
      <div class="pc-h">Drag to move · pinch or slide to zoom</div>
      <div class="pc-z"><input type="range" min="1" max="5" step="0.01" value="1" aria-label="Zoom"><button type="button" class="pc-r">Rotate</button></div>
      <div class="pc-b"><button type="button" class="pc-x">Cancel</button><button type="button" class="pc-ok">Use photo</button></div>`;
    document.body.appendChild(el);
    const stage = el.querySelector('.pc-s'), cv = el.querySelector('canvas'), zoom = el.querySelector('input');
    let cx = src.width / 2, cy = src.height / 2, z = 1;   // centre of the square (in the picture) and zoom: 1 = the largest square
    const size = () => Math.min(src.width, src.height) / z;
    const paint = (c, n) => { const s = size(), g = c.getContext('2d'); g.imageSmoothingQuality = 'high'; g.drawImage(src, cx - s / 2, cy - s / 2, s, s, 0, 0, n, n); };
    const draw = () => {
      z = Math.min(5, Math.max(1, z));
      const h = size() / 2;   // the square never leaves the picture
      cx = Math.min(src.width - h, Math.max(h, cx)); cy = Math.min(src.height - h, Math.max(h, cy));
      zoom.value = z; paint(cv, cv.width);
    };
    const move = (dx, dy) => { const k = size() / stage.clientWidth; cx -= dx * k; cy -= dy * k; };
    const P = new Map();
    const gap = () => { const [a, b] = [...P.values()]; return Math.hypot(a.x - b.x, a.y - b.y); };
    stage.addEventListener('pointerdown', e => { e.preventDefault(); stage.focus(); stage.setPointerCapture(e.pointerId); if (P.size < 2) P.set(e.pointerId, { x: e.clientX, y: e.clientY }); });
    stage.addEventListener('pointermove', e => {
      const p = P.get(e.pointerId); if (!p) return;
      const was = P.size === 2 ? gap() : 0;
      move((e.clientX - p.x) / P.size, (e.clientY - p.y) / P.size);
      p.x = e.clientX; p.y = e.clientY;
      if (was > 0) z *= gap() / was;
      draw();
    });
    for (const t of ['pointerup', 'pointercancel', 'lostpointercapture']) stage.addEventListener(t, e => P.delete(e.pointerId));
    stage.addEventListener('wheel', e => { e.preventDefault(); z *= e.deltaY < 0 ? 1.08 : 1 / 1.08; draw(); }, { passive: false });
    zoom.addEventListener('input', () => { z = +zoom.value; draw(); });
    el.querySelector('.pc-r').onclick = () => {   // a quarter turn to the right, around what is in the square
      const c = document.createElement('canvas'); c.width = src.height; c.height = src.width;
      const g = c.getContext('2d'); g.translate(c.width, 0); g.rotate(Math.PI / 2); g.drawImage(src, 0, 0);
      [cx, cy] = [src.height - cy, cx]; src = c; draw();
    };
    draw(); stage.focus();
    return new Promise(done => {
      const key = e => {
        const d = { ArrowLeft: [12, 0], ArrowRight: [-12, 0], ArrowUp: [0, 12], ArrowDown: [0, -12] }[e.key];
        if (e.key === 'Escape') { e.preventDefault(); end(null); }
        else if (d && document.activeElement === stage) { e.preventDefault(); move(...d); draw(); }
      };
      const end = v => { document.removeEventListener('keydown', key, true); el.remove(); delete window.photoCropCancel; done(v); };
      document.addEventListener('keydown', key, true);
      window.photoCropCancel = () => end(null);   // the app's back button
      el.querySelector('.pc-x').onclick = () => end(null);
      el.querySelector('.pc-ok').onclick = () => { const c = document.createElement('canvas'); c.width = c.height = side; paint(c, side); end(c.toDataURL('image/jpeg', 0.9)); };
    });
  };
  document.addEventListener('change', async e => {   // website forms
    const inp = e.target; if (!(inp instanceof HTMLInputElement) || inp.type !== 'file' || !inp.hasAttribute('data-square') || !inp.files[0]) return;
    let v;
    try { v = await window.photoCrop(inp.files[0]); } catch (err) { inp.value = ''; alert(err.message); return; }
    if (!v) { inp.value = ''; return; }
    const bin = atob(v.split(',')[1]), b = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) b[i] = bin.charCodeAt(i);
    const dt = new DataTransfer(); dt.items.add(new File([b], 'photo.jpg', { type: 'image/jpeg' }));
    inp.files = dt.files; inp.form.submit();
  });
})();
