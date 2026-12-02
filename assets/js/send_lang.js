/* Language of what is sent to a customer (includes/send_lang.php). window.SEND_LANG = {def: 'en'|'ta', ask: bool} comes
 * from the page head. SendLang.pick(cb) asks "English / தமிழ்" (the shop's language first) unless the shop switched
 * asking off (Settings → Company), then calls cb('en' | 'ta').
 * Links: <a href="(English link)" data-wa-ta="(Tamil link)" target="_blank"> — a click asks, then opens the one picked;
 * data-after-send="<form id>" submits that form afterwards (e.g. the "sent" log). */
(function () {
  var C = window.SEND_LANG || { def: 'en', ask: true }, modal = null, pending = null;
  function build() {
    document.body.insertAdjacentHTML('beforeend',
      '<div class="modal fade" id="sendLangModal" tabindex="-1" aria-labelledby="sendLangTitle"><div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">' +
      '<div class="modal-body text-center p-4"><div class="fw-semibold mb-3" id="sendLangTitle"><i class="bi bi-translate"></i> Send in which language?</div>' +
      '<div class="d-grid gap-2"><button type="button" class="btn" data-send-lang="en" translate="no">English</button>' +
      '<button type="button" class="btn" data-send-lang="ta" translate="no">தமிழ்</button></div>' +
      '<div class="small text-muted mt-3">Default language and "ask every time": Settings → Company</div></div></div></div></div>');
    var el = document.getElementById('sendLangModal');
    modal = bootstrap.Modal.getOrCreateInstance(el);
    el.querySelectorAll('[data-send-lang]').forEach(function (b) {
      b.addEventListener('click', function () { var cb = pending; pending = null; modal.hide(); if (cb) cb(b.getAttribute('data-send-lang')); });
    });
  }
  function pick(cb) {
    if (!C.ask || !window.bootstrap) return cb(C.def);
    if (!modal) build();
    document.querySelectorAll('#sendLangModal [data-send-lang]').forEach(function (b) {
      var first = b.getAttribute('data-send-lang') === C.def;
      b.className = 'btn ' + (first ? 'btn-primary' : 'btn-outline-primary');
    });
    pending = cb; modal.show();
    setTimeout(function () { var f = document.querySelector('#sendLangModal .btn-primary'); if (f) f.focus(); }, 250);
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-wa-ta]');
    if (!a) return;
    e.preventDefault();
    var en = a.getAttribute('href'), ta = a.getAttribute('data-wa-ta');
    pick(function (l) {
      window.open(l === 'ta' ? ta : en, '_blank', 'noopener');
      var f = a.getAttribute('data-after-send'); if (f && document.getElementById(f)) document.getElementById(f).submit();   // e.g. "sent" log
    });
  });
  window.SendLang = { pick: pick, def: C.def, ask: C.ask };
})();
