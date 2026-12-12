/* Red count on the browser tab's icon: unread messages (the bell), chat with the software provider and, on the licence server,
   chats waiting. It follows the badges already on the page (they are updated by header.php / support.js); 0 = the normal icon. */
(() => {
  const SRC = ['#noteNav .note-badge', '#licMsgNav .lic-msg-badge', '[data-lic-unread-nav]'];
  const icons = [...document.querySelectorAll('link[rel~="icon"]')];
  let shown = 0, mine = null, img = null;
  const count = () => SRC.reduce((n, s) => { const b = document.querySelector(s); return n + (b && !b.classList.contains('d-none') ? parseInt(b.textContent, 10) || 0 : 0); }, 0);
  function paint(n) {
    const c = document.createElement('canvas'), x = c.getContext('2d'), t = n > 99 ? '99+' : String(n);
    c.width = c.height = 64;
    if (img && img.naturalWidth) x.drawImage(img, 0, 0, 64, 64);
    const h = 42, w = t.length === 1 ? h : t.length === 2 ? 54 : 64, l = 64 - w, r = h / 2;
    x.beginPath(); x.arc(l + r, r, r, Math.PI / 2, Math.PI * 1.5); x.arc(64 - r, r, r, -Math.PI / 2, Math.PI / 2); x.closePath();
    x.fillStyle = '#e11d21'; x.fill();
    x.fillStyle = '#fff'; x.font = 'bold ' + (t.length > 2 ? 30 : 38) + 'px Arial, sans-serif'; x.textAlign = 'center'; x.textBaseline = 'alphabetic';
    x.fillText(t, l + w / 2, r + (t.length > 2 ? 11 : 14));
    return c.toDataURL('image/png');
  }
  function update() {
    const n = count();
    if (n === shown) return;
    shown = n;
    if (mine) { mine.remove(); mine = null; }
    if (!n) { icons.forEach(i => document.head.appendChild(i)); return; }
    icons.forEach(i => i.remove());
    mine = document.createElement('link'); mine.rel = 'icon'; mine.type = 'image/png'; mine.href = paint(n);
    document.head.appendChild(mine);
  }
  const start = () => {
    update();
    const seen = new MutationObserver(update);
    SRC.forEach(s => document.querySelectorAll(s).forEach(b => seen.observe(b, { childList: true, characterData: true, subtree: true, attributes: true, attributeFilter: ['class'] })));
  };
  const first = icons.find(i => !/\.ico/.test(i.href));
  if (!first) { start(); return; }
  img = new Image(); img.onload = img.onerror = start; img.src = first.href;
})();
