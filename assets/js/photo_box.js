/*
 * Photo pickers of a form (includes/party_files.php photo_box_html): photos add up when picked one after the other, show as
 * small previews with ×, and are shrunk in the browser first (phone photos are 3–6 MB; the server takes 2 MB a file).
 */
(() => {
  const isPdf = f => f.type === 'application/pdf' || /\.pdf$/i.test(f.name);
  const shrink = (f, side) => new Promise(res => {
    if (!/^image\//.test(f.type)) return res(null);
    const img = new Image(), u = URL.createObjectURL(f);
    img.onload = () => {
      const k = Math.min(1, Math.max(side, /^scan/.test(f.name) ? 2000 : 1600) / Math.max(img.width, img.height)), c = document.createElement('canvas');
      c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
      const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(u);
      c.toBlob(b => res(b ? new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : f), 'image/jpeg', 0.82);
    };
    img.onerror = () => { URL.revokeObjectURL(u); res(f); };   // the server says what is wrong with it
    img.src = u;
  });
  const start = () => document.querySelectorAll('[data-photo-box]').forEach(root => {
    const inp = root.querySelector('input[type=file]'), box = root.querySelector('[data-pb-new]'), note = root.querySelector('[data-pb-note]'), first = note.textContent, max = +inp.dataset.max || 10, pdfMax = +inp.dataset.pdf || 0;   // data-pdf: PDFs too, up to this size
    let all = [];
    const keep = () => { const dt = new DataTransfer(); all.forEach(f => dt.items.add(f)); inp.files = dt.files; };
    const draw = msg => {
      box.querySelectorAll('img').forEach(i => URL.revokeObjectURL(i.src)); box.innerHTML = '';
      all.forEach((f, i) => {
        const s = document.createElement('span'); s.className = 'position-relative d-inline-block';
        const pdf = isPdf(f);
        s.innerHTML = (pdf ? '<span class="pf-pdf" style="height:52px"><i class="bi bi-file-earmark-pdf" style="font-size:1.2rem"></i><small translate="no"></small></span>' : '<img alt="" style="height:52px;border-radius:6px;border:1px solid #ccc">') + '<button type="button" aria-label="Remove" title="Remove" style="position:absolute;top:-8px;right:-8px;width:22px;height:22px;line-height:18px;padding:0;border-radius:50%;border:1px solid #ccc;background:#fff;color:#b00020;font-weight:700">×</button>';
        if (pdf) s.querySelector('small').textContent = f.name; else s.querySelector('img').src = URL.createObjectURL(f);
        s.querySelector('button').onclick = () => { all.splice(i, 1); keep(); draw(); };
        box.appendChild(s);
      });
      note.textContent = msg || (all.length ? all.length + (all.some(isPdf) ? (all.length > 1 ? ' files' : ' file') : all.length > 1 ? ' photos' : ' photo') + ' ready · saved when you press Save' : first);
    };
    inp.addEventListener('doccancel', keep);
    inp.addEventListener('change', async () => {
      const files = [...inp.files]; if (!files.length) return keep();
      const form = inp.form, btns = form ? [...form.querySelectorAll('button:not([type=button]), [type=submit]')].filter(b => !b.disabled) : [];
      btns.forEach(b => { b.disabled = true; }); note.textContent = 'Preparing the photo…';
      try {
        const big = files.filter(f => pdfMax && isPdf(f) && f.size > pdfMax);
        const add = (await Promise.all(files.map(f => pdfMax && isPdf(f) ? (big.includes(f) ? null : f) : shrink(f, +inp.dataset.side || 0)))).filter(Boolean), room = max - all.length;
        all = all.concat(add.slice(0, Math.max(0, room))); keep();
        draw(big.length ? 'That PDF is too big (up to ' + Math.floor(pdfMax / 1048576) + ' MB)' : add.length > room ? 'At most ' + max + (pdfMax ? ' files' : ' photos') : add.length ? '' : pdfMax ? 'Only photos and PDFs can be added here' : 'Only photos can be added here');
      } finally { btns.forEach(b => { b.disabled = false; }); }
    });
  });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
