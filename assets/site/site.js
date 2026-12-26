/* Public website behaviour: theme switch, sticky nav, mobile menu, scroll reveal, number count-up,
   card tilt + glare, gallery lightbox, enquiry form → WhatsApp. No libraries. */
(function () {
  'use strict';
  var root = document.documentElement;
  var reduce = root.classList.contains('no-anim') || matchMedia('(prefers-reduced-motion: reduce)').matches;

  // ---------------------------------------------------------------- light / dark
  var themeBtn = document.getElementById('themeBtn');
  function themeIcon() {
    if (themeBtn) themeBtn.innerHTML = root.getAttribute('data-theme') === 'dark' ? '<i class="bi bi-sun-fill"></i>' : '<i class="bi bi-moon-stars-fill"></i>';
  }
  themeIcon();
  if (themeBtn) themeBtn.addEventListener('click', function () {
    var t = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    root.setAttribute('data-theme', t);
    try { localStorage.setItem('vsite.theme', t); } catch (e) {}
    themeIcon();
  });

  // ---------------------------------------------------------------- nav: solid on scroll, progress bar, active link
  var nav = document.querySelector('.nav'), bar = document.querySelector('.progress'), topBtn = document.querySelector('.fab .top');
  var links = Array.prototype.slice.call(document.querySelectorAll('.menu a[href^="#"]'));
  var targets = links.map(function (a) { return document.querySelector(a.getAttribute('href')); });
  function onScroll() {
    var y = window.scrollY, h = document.documentElement.scrollHeight - innerHeight;
    nav.classList.toggle('scrolled', y > 20);
    if (bar) bar.style.width = (h > 0 ? (y / h) * 100 : 0) + '%';
    if (topBtn) topBtn.classList.toggle('show', y > 600);
    var cur = -1;
    targets.forEach(function (t, i) { if (t && t.getBoundingClientRect().top < 140) cur = i; });
    links.forEach(function (a, i) { a.classList.toggle('active', i === cur); });
  }
  addEventListener('scroll', onScroll, { passive: true }); onScroll();
  if (topBtn) topBtn.addEventListener('click', function () { scrollTo({ top: 0, behavior: reduce ? 'auto' : 'smooth' }); });

  // ---------------------------------------------------------------- Support ▾ in the menu
  [].forEach.call(document.querySelectorAll('.has-sub'), function (li) {
    var b = li.querySelector('button'), wide = matchMedia('(min-width: 992px)'), t;
    function set(on) { clearTimeout(t); li.classList.toggle('open', on); b.setAttribute('aria-expanded', String(on)); }
    b.addEventListener('click', function () { set(li.dataset.over ? true : !li.classList.contains('open')); });
    li.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse' && wide.matches) { li.dataset.over = '1'; set(true); } });
    li.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse' && wide.matches) { delete li.dataset.over; t = setTimeout(function () { set(false); }, 180); } });
    li.addEventListener('focusout', function (e) { if (wide.matches && !li.contains(e.relatedTarget) && !li.dataset.over) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && li.classList.contains('open')) { var inside = li.contains(document.activeElement); set(false); if (inside) b.focus(); } });
    document.addEventListener('click', function (e) { if (!li.contains(e.target) || (wide.matches && e.target.closest('.sub a'))) set(false); });
  });

  // ---------------------------------------------------------------- mobile menu
  var burger = document.getElementById('burger'), menu = document.getElementById('menu');
  function closeMenu() { menu.classList.remove('open'); burger.setAttribute('aria-expanded', 'false'); burger.innerHTML = '<i class="bi bi-list"></i>'; }
  if (burger) {
    burger.addEventListener('click', function () {
      var open = !menu.classList.contains('open');
      menu.classList.toggle('open', open); burger.setAttribute('aria-expanded', String(open));
      burger.innerHTML = open ? '<i class="bi bi-x-lg"></i>' : '<i class="bi bi-list"></i>';
    });
    links.forEach(function (a) { a.addEventListener('click', closeMenu); });
    document.addEventListener('click', function (e) { if (menu.classList.contains('open') && !e.target.closest('.menu, #burger')) closeMenu(); });
  }

  // ---------------------------------------------------------------- reveal + count-up
  var rv = document.querySelectorAll('.rv');
  function countUp(el) {
    var txt = el.textContent, m = txt.match(/^(\D*)([\d,]+)(.*)$/);
    if (!m || reduce) return;
    var end = parseInt(m[2].replace(/,/g, ''), 10), comma = m[2].indexOf(',') > -1, t0 = null, dur = 1600;
    if (!end) return;
    function fmt(n) { return comma ? n.toLocaleString('en-IN') : String(n); }
    function step(ts) {
      if (!t0) t0 = ts;
      var k = Math.min(1, (ts - t0) / dur), e = 1 - Math.pow(1 - k, 3);
      el.textContent = m[1] + fmt(Math.round(end * e)) + m[3];
      if (k < 1) requestAnimationFrame(step); else el.textContent = txt;
    }
    requestAnimationFrame(step);
  }
  if ('IntersectionObserver' in window && !reduce) {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (!en.isIntersecting) return;
        en.target.classList.add('in');
        en.target.querySelectorAll('[data-count]').forEach(countUp);
        io.unobserve(en.target);
      });
    }, { threshold: .12, rootMargin: '0px 0px -40px 0px' });
    rv.forEach(function (el) { io.observe(el); });
  } else {
    rv.forEach(function (el) { el.classList.add('in'); });
  }

  // ---------------------------------------------------------------- product card tilt + glare (mouse only)
  if (!reduce && matchMedia('(hover: hover) and (pointer: fine)').matches) {
    document.querySelectorAll('.product').forEach(function (card) {
      card.addEventListener('mousemove', function (e) {
        var r = card.getBoundingClientRect(), x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
        card.style.transform = 'perspective(900px) rotateX(' + ((.5 - y) * 8).toFixed(2) + 'deg) rotateY(' + ((x - .5) * 10).toFixed(2) + 'deg) translateY(-6px)';
        card.style.setProperty('--mx', (x * 100) + '%'); card.style.setProperty('--my', (y * 100) + '%');
      });
      card.addEventListener('mouseleave', function () { card.style.transform = ''; });
    });
  }

  // ---------------------------------------------------------------- gallery lightbox
  var lb = document.querySelector('.lightbox');
  if (lb) {
    var lbImg = lb.querySelector('img'), lbCap = lb.querySelector('p');
    function openLb(fig) {
      var pic = fig.querySelector('img, svg');
      lbImg.src = fig.getAttribute('data-full'); lbImg.alt = pic ? (pic.getAttribute('alt') || pic.getAttribute('aria-label') || '') : '';
      lbCap.textContent = (fig.querySelector('figcaption') || {}).textContent || '';
      lb.classList.add('open'); lb.querySelector('button').focus();
    }
    function closeLb() { lb.classList.remove('open'); }
    document.querySelectorAll('.gallery figure').forEach(function (f) {
      f.addEventListener('click', function () { openLb(f); });
      f.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openLb(f); } });
    });
    lb.addEventListener('click', function (e) { if (e.target === lb || e.target.closest('button')) closeLb(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeLb(); });
  }

  // ---------------------------------------------------------------- enquiry → WhatsApp
  var form = document.getElementById('enquiry');
  if (form) form.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = form.elements, num = form.getAttribute('data-wa');
    var lines = ['Hi, I have an enquiry.', '', 'Name: ' + f.name.value.trim()];
    if (f.phone.value.trim()) lines.push('Phone: ' + f.phone.value.trim());
    if (f.vehicle.value.trim()) lines.push((f.vehicle.getAttribute('data-label') || 'Vehicle') + ': ' + f.vehicle.value.trim());
    lines.push((f.part.getAttribute('data-label') === 'List' ? 'My list: ' : 'Part needed: ') + f.part.value.trim());
    var url = 'https://wa.me/' + num + '?text=' + encodeURIComponent(lines.join('\n'));
    if (!num) { alert('WhatsApp number is not set yet. Please call the shop.'); return; }
    var cap = form.querySelector('.capt');
    if (!cap) { window.open(url, '_blank', 'noopener'); return; }
    // captcha: the server checks the letters first (captcha.php, each picture is good once)
    var btn = form.querySelector('[type=submit]'), inp = f.captcha, newBtn = cap.querySelector('.captnew');
    var err = cap.querySelector('.er');
    if (!err) { err = document.createElement('small'); err.className = 'er'; cap.appendChild(err); }
    err.textContent = ''; inp.classList.remove('bad');
    var fresh = function (d) {   // new picture after any try
      if (d && d.image) { cap.querySelector('img').src = d.image; f.captcha_token.value = d.token; inp.value = ''; }
      else if (newBtn) newBtn.click();
    };
    var body = new FormData();
    body.append('check', '1'); body.append('captcha_token', f.captcha_token.value); body.append('captcha', inp.value);
    btn.disabled = true;
    fetch(newBtn.getAttribute('data-u'), { method: 'POST', body: body, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        btn.disabled = false;
        if (!d.ok) { err.textContent = d.error || 'The letters did not match.'; inp.classList.add('bad'); fresh(d); inp.focus(); return; }
        fresh(null);   // used up: the next enquiry needs a new picture
        var w = window.open(url, '_blank');
        if (w) w.opener = null; else location.href = url;   // pop-up blocked: open WhatsApp here
      })
      .catch(function () { btn.disabled = false; err.textContent = 'Could not check the letters. Check the internet and try again.'; });
  });
})();
