/* Language of what is sent to a customer (includes/send_lang.php). window.SEND_LANG = {def, ask, main: [codes], langs: [{code, name}]}
 * comes from the page head. SendLang.pick(cb) asks which of the shop's languages unless the shop switched asking off
 * (Settings → Company) or uses English only, then calls cb(code). The shop's main languages (Settings → Languages, up to two)
 * are buttons; its other languages are in a searchable list. No main languages = only the list (the default picked) + Send.
 * Links: <a href="(English link)" data-wa-langs='{"en": link, "ta": link, …}' target="_blank"> (older pages: data-wa-ta="(Tamil link)")
 * — a click asks, then opens the one picked; data-after-send="<form id>" submits that form afterwards (e.g. the "sent" log). */
(function () {
  var C = window.SEND_LANG || { def: 'en', ask: true }, modal = null, pending = null;
  var LANGS = C.langs && C.langs.length ? C.langs : [{ code: 'en', name: 'English' }];
  var MAIN = (C.main || []).filter(function (c) { return LANGS.some(function (l) { return l.code === c; }); });
  var MORE = LANGS.filter(function (l) { return MAIN.indexOf(l.code) < 0; });
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function name(c) { for (var i = 0; i < LANGS.length; i++) if (LANGS[i].code === c) return LANGS[i].name; return c; }
  function done(code) { var cb = pending; pending = null; modal.hide(); if (cb && code) cb(code); }
  function build() {
    var btns = MAIN.map(function (c) { return '<button type="button" class="btn" data-send-lang="' + esc(c) + '" translate="no">' + esc(name(c)) + '</button>'; }).join('');
    var list = MORE.length ? '<select class="form-select" id="sendLangMore" translate="no" data-placeholder="' + (MAIN.length ? 'Another language…' : 'Type to search…') + '">' +
      (MAIN.length ? '<option value=""></option>' : '') +
      MORE.map(function (l) { return '<option value="' + esc(l.code) + '">' + esc(l.name) + '</option>'; }).join('') + '</select>' : '';
    document.body.insertAdjacentHTML('beforeend',
      '<div class="modal fade" id="sendLangModal" tabindex="-1" aria-labelledby="sendLangTitle"><div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">' +
      '<div class="modal-body text-center p-4"><div class="fw-semibold mb-3" id="sendLangTitle"><i class="bi bi-translate"></i> Send in which language?</div>' +
      '<div class="d-grid gap-2 text-start">' + btns + list + (MAIN.length ? '' : '<button type="button" class="btn btn-primary" id="sendLangGo">Send</button>') + '</div>' +
      '<div class="small text-muted mt-3">Main languages: Settings → Languages · default and "ask every time": Settings → Company</div></div></div></div></div>');
    var el = document.getElementById('sendLangModal');
    modal = bootstrap.Modal.getOrCreateInstance(el);
    el.querySelectorAll('[data-send-lang]').forEach(function (b) { b.addEventListener('click', function () { done(b.getAttribute('data-send-lang')); }); });
    var sel = document.getElementById('sendLangMore');
    if (sel) {
      if (typeof window.makeSearchable === 'function') window.makeSearchable(sel);
      if (MAIN.length) sel.addEventListener('change', function () { if (sel.value) done(sel.value); });
    }
    var go = document.getElementById('sendLangGo');
    if (go) go.addEventListener('click', function () { done(sel && sel.value); });
  }
  function setList(v) {
    var sel = document.getElementById('sendLangMore'); if (!sel) return;
    if (sel.tomselect) sel.tomselect.setValue(v, true); else sel.value = v;
  }
  function pick(cb) {
    if (!C.ask || !window.bootstrap || LANGS.length < 2) return cb(C.def);
    if (!modal) build();
    document.querySelectorAll('#sendLangModal [data-send-lang]').forEach(function (b) {
      b.className = 'btn ' + (b.getAttribute('data-send-lang') === C.def ? 'btn-primary' : 'btn-outline-primary');
    });
    setList(MAIN.length ? '' : C.def);   // no main languages: the default is already picked, Send sends it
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
