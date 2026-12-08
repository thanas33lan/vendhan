/* Language of what is sent to a customer (includes/send_lang.php). window.SEND_LANG = {def, ask, langs: [{code, name}]} comes
 * from the page head. SendLang.pick(cb) asks which of the shop's languages (its own first) unless the shop switched
 * asking off (Settings → Company) or uses English only, then calls cb(code).
 * Links: <a href="(English link)" data-wa-langs='{"en": link, "ta": link, …}' target="_blank"> (older pages: data-wa-ta="(Tamil link)")
 * — a click asks, then opens the one picked; data-after-send="<form id>" submits that form afterwards (e.g. the "sent" log). */
(function () {
  var C = window.SEND_LANG || { def: 'en', ask: true }, modal = null, pending = null;
  var LANGS = C.langs && C.langs.length ? C.langs : [{ code: 'en', name: 'English' }, { code: 'ta', name: 'தமிழ்' }];
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function build() {
    document.body.insertAdjacentHTML('beforeend',
      '<div class="modal fade" id="sendLangModal" tabindex="-1" aria-labelledby="sendLangTitle"><div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">' +
      '<div class="modal-body text-center p-4"><div class="fw-semibold mb-3" id="sendLangTitle"><i class="bi bi-translate"></i> Send in which language?</div>' +
      '<div class="d-grid gap-2">' + LANGS.map(function (l) { return '<button type="button" class="btn" data-send-lang="' + esc(l.code) + '" translate="no">' + esc(l.name) + '</button>'; }).join('') + '</div>' +
      '<div class="small text-muted mt-3">Default language and "ask every time": Settings → Company</div></div></div></div></div>');
    var el = document.getElementById('sendLangModal');
    modal = bootstrap.Modal.getOrCreateInstance(el);
    el.querySelectorAll('[data-send-lang]').forEach(function (b) {
      b.addEventListener('click', function () { var cb = pending; pending = null; modal.hide(); if (cb) cb(b.getAttribute('data-send-lang')); });
    });
  }
  function pick(cb) {
    if (!C.ask || !window.bootstrap || LANGS.length < 2) return cb(C.def);
    if (!modal) build();
    document.querySelectorAll('#sendLangModal [data-send-lang]').forEach(function (b) {
      var first = b.getAttribute('data-send-lang') === C.def;
      b.className = 'btn ' + (first ? 'btn-primary' : 'btn-outline-primary');
    });
    pending = cb; modal.show();
    setTimeout(function () { var f = document.querySelector('#sendLangModal .btn-primary'); if (f) f.focus(); }, 250);
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-wa-ta], a[data-wa-langs]');
    if (!a) return;
    e.preventDefault();
    var links = {};
    try { links = JSON.parse(a.getAttribute('data-wa-langs') || '{}'); } catch (x) { links = {}; }
    if (a.getAttribute('data-wa-ta')) links.ta = a.getAttribute('data-wa-ta');
    links.en = links.en || a.getAttribute('href');
    pick(function (l) {
      window.open(links[l] || links.en, '_blank', 'noopener');
      var f = a.getAttribute('data-after-send'); if (f && document.getElementById(f)) document.getElementById(f).submit();   // e.g. "sent" log
    });
  });
  window.SendLang = { pick: pick, def: C.def, ask: C.ask };
})();
