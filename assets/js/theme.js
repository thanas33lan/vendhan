/* Theme style (modern / classic), mode (light / dark / auto) + accent colour, remembered per browser.
 * Classic (the default) = plain business-software look: always light, no animations, no glows / gradients / patterns
 * (theme.css "CLASSIC"). Modern = light / dark / auto, accent colours, animations — once picked in the theme menu.
 * Loaded in <head> without defer so the right theme is set before the page is painted (no white flash).
 * Markup: any [data-theme-set="light|dark|auto"] and [data-accent-set="blue|…"] buttons work as pickers. */
(function () {
  var KEY_STYLE = 'vendhan.style', KEY_MODE = 'vendhan.theme', KEY_ACCENT = 'vendhan.accent', KEY_ANIM = 'vendhan.anim', KEY_NAVKEYS = 'vendhan.navKeys';
  var ACCENTS = ['blue', 'violet', 'teal', 'green', 'orange', 'rose', 'gold'];
  var root = document.documentElement;
  var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function read(k, d) { try { return localStorage.getItem(k) || d; } catch (e) { return d; } }
  function write(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  function apply() {
    var mode = read(KEY_MODE, 'light');
    var def = root.getAttribute('data-default-accent') || 'blue';   // green for a grocery shop (includes/header.php)
    var accent = read(KEY_ACCENT, def);
    if (ACCENTS.indexOf(accent) < 0) accent = def;
    var locked = root.getAttribute('data-lock-style');   // Demo edition: Classic only (includes/header.php)
    var style = locked ? locked : read(KEY_STYLE, 'classic') === 'modern' ? 'modern' : 'classic';   // Classic is the default; Modern when picked
    var classic = style === 'classic';
    var dark = !classic && (mode === 'dark' || (mode === 'auto' && media && media.matches));   // classic is always light
    root.setAttribute('data-style', style);
    root.classList.toggle('dark', dark);          // Hope UI dark.css styles ".dark …"
    root.setAttribute('data-theme', dark ? 'dark' : 'light');
    root.setAttribute('data-theme-mode', mode);
    root.setAttribute('data-accent', accent);
    root.style.colorScheme = dark ? 'dark' : 'light';
    root.classList.toggle('no-anim', classic || read(KEY_ANIM, 'on') === 'off');
    root.classList.toggle('hide-nav-keys', root.hasAttribute('data-no-shortcuts') || read(KEY_NAVKEYS, 'on') === 'off');
    if (document.body) markActive(mode, accent, style);
  }

  function markActive(mode, accent, style) {
    document.querySelectorAll('[data-style-set]').forEach(function (b) {
      var on = b.getAttribute('data-style-set') === style;
      b.classList.toggle('active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-theme-set]').forEach(function (b) {
      var on = b.getAttribute('data-theme-set') === mode;
      b.classList.toggle('active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    document.querySelectorAll('[data-accent-set]').forEach(function (b) {
      var on = b.getAttribute('data-accent-set') === accent;
      b.classList.toggle('active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    var sw = document.getElementById('animToggle');
    if (sw) sw.checked = !root.classList.contains('no-anim');
    var nk = document.getElementById('navKeysToggle');
    if (nk) nk.checked = !root.classList.contains('hide-nav-keys');
    var icon = document.getElementById('themeIcon');
    if (icon) icon.className = 'bi ' + (style === 'classic' ? 'bi-journal-bookmark-fill' : mode === 'dark' ? 'bi-moon-stars-fill' : mode === 'auto' ? 'bi-circle-half' : 'bi-sun-fill');
  }

  /* Page heading gets the page's menu icon (animated per page by theme.css: .page-icon[data-anim=…]) */
  function pageIcon() {
    var icon = document.body.getAttribute('data-page-icon'), nav = document.body.getAttribute('data-nav');
    var h = document.querySelector('.content-inner h4, .content-inner h3');
    if (!icon || !h || h.querySelector('.bi') || h.closest('.card, .doc-print, .modal, .qb')) return;
    var i = document.createElement('i');
    i.className = 'bi ' + icon + '-fill page-icon';
    i.setAttribute('data-anim', nav); i.setAttribute('aria-hidden', 'true');
    h.insertBefore(i, h.firstChild);
    // fall back to the outline icon if the "-fill" variant does not exist in Bootstrap Icons
    if (getComputedStyle(i, '::before').content === 'none' || getComputedStyle(i, '::before').content === '""') i.className = 'bi ' + icon + ' page-icon';
  }

  /* Breadcrumb: last crumb shows what the page heading says (customer name, bill no., "Edit Item"…) */
  function crumbTitle() {
    var t = document.querySelector('.crumbs .crumb-current:not(:nth-child(2)) [data-crumb-title]');
    var h = document.querySelector('.content-inner h4, .content-inner h3');
    if (!t || !h || h.closest('.card, .doc-print, .modal, .qb, .crumbs')) return;
    var txt = '';
    h.childNodes.forEach(function (n) { if (n.nodeType === 3) txt += n.textContent; });
    txt = txt.replace(/\s+/g, ' ').replace(/[\s—·-]+$/, '').trim();
    if (txt && txt.length <= 80) { t.title = t.textContent; t.textContent = txt; }
  }

  /* Cards rise in one after another when a page opens */
  function staggerCards() {
    document.querySelectorAll('.content-inner .card').forEach(function (c, n) {
      if (n < 14) c.style.setProperty('--enter-delay', (n * 45) + 'ms');
    });
  }

  apply();
  if (media && media.addEventListener) media.addEventListener('change', apply);

  document.addEventListener('DOMContentLoaded', function () {
    apply();
    pageIcon();
    crumbTitle();
    staggerCards();
    document.addEventListener('change', function (ev) {
      if (ev.target.matches('[data-anim-toggle]')) write(KEY_ANIM, ev.target.checked ? 'on' : 'off');
      else if (ev.target.matches('[data-navkeys-toggle]')) write(KEY_NAVKEYS, ev.target.checked ? 'on' : 'off');
      else return;
      apply();
    });
    document.addEventListener('click', function (ev) {
      var m = ev.target.closest('[data-theme-set]'), a = ev.target.closest('[data-accent-set]'), st = ev.target.closest('[data-style-set]');
      if (!m && !a && !st) return;
      ev.preventDefault(); ev.stopPropagation();   // keep the dropdown open while choosing
      if (m) write(KEY_MODE, m.getAttribute('data-theme-set'));
      if (a) write(KEY_ACCENT, a.getAttribute('data-accent-set'));
      if (st && !root.getAttribute('data-lock-style')) write(KEY_STYLE, st.getAttribute('data-style-set'));
      root.classList.add('theme-switching');
      apply();
      setTimeout(function () { root.classList.remove('theme-switching'); }, 350);
    });
  });
})();
