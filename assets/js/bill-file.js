/*
 * Supplier's bill file inputs (<input type="file" data-bill-file data-max-bytes="…">): a photo is shrunk in the
 * browser to a JPEG (2000 px, also turns an iPhone HEIC photo into a JPEG where the browser can read it), so a phone
 * camera picture fits the server's upload limit. A PDF is sent as it is. A file still too large is cleared, with a
 * message under the input (or in the element named by data-msg). data-autosubmit: send the form once the file is ready
 * (after data-confirm, if given).
 */
(() => {
  const MAX_SIDE = 2000;
  const isPdf = f => f.type === 'application/pdf' || /\.pdf$/i.test(f.name || '');
  const mb = n => (n / 1048576).toFixed(1);

  async function shrink(file) {
    if (isPdf(file)) return file;
    try {
      const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
      const scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
      if (scale === 1 && file.size <= 1.5 * 1048576 && /^image\/(jpeg|png|webp)$/.test(file.type)) return file;
      const c = document.createElement('canvas');
      c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
      const g = c.getContext('2d');
      g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);   // a see-through PNG on white
      g.drawImage(bmp, 0, 0, c.width, c.height);
      const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', 0.85));
      return blob ? new File([blob], 'bill.jpg', { type: 'image/jpeg' }) : file;
    } catch (e) { return file; }   // the browser cannot read it: the server says what is wrong
  }

  function msgBox(input) {
    let box = input.dataset.msg ? document.getElementById(input.dataset.msg) : input.nextElementSibling;
    if (!box || !box.classList.contains('bill-file-msg')) {
      box = document.createElement('div');
      box.className = 'bill-file-msg small mt-1';
      input.insertAdjacentElement('afterend', box);
    }
    return box;
  }
  function say(input, text, bad) {
    const box = msgBox(input);
    box.textContent = text;
    box.classList.toggle('text-danger', !!bad);
    box.classList.toggle('text-muted', !bad);
  }

  document.querySelectorAll('input[type=file][data-bill-file]').forEach(input => {
    const max = parseInt(input.dataset.maxBytes || '0', 10);
    input.addEventListener('change', async () => {
      if (input.dataset.busy) return;   // our own swap of the file below fires change again
      const file = input.files[0];
      say(input, '');
      if (!file) return;
      input.dataset.busy = '1';
      const form = input.form, buttons = form ? form.querySelectorAll('button, [type=submit]') : [];
      buttons.forEach(b => b.disabled = true);
      try {
        if (!isPdf(file)) say(input, 'Preparing the photo…');
        const f = await shrink(file);
        if (max && f.size > max) {
          input.value = '';
          say(input, (isPdf(f) ? 'This PDF is ' : 'This photo is ') + mb(f.size) + ' MB — the limit is ' + mb(max) + ' MB.'
            + (isPdf(f) ? ' Save only the bill pages, or take a photo of the bill.' : ''), true);
          return;
        }
        if (f !== file) { const dt = new DataTransfer(); dt.items.add(f); input.files = dt.files; }
        say(input, (isPdf(f) ? 'PDF' : 'Photo') + ' ready · ' + Math.max(1, Math.round(f.size / 1024)) + ' KB');
        if ('autosubmit' in input.dataset && form) {
          if (input.dataset.confirm && !(await ask(input.dataset.confirm))) { input.value = ''; say(input, ''); return; }
          say(input, 'Uploading…');
          form.submit();
        }
      } finally {
        delete input.dataset.busy;
        buttons.forEach(b => b.disabled = false);
      }
    });
  });
})();
