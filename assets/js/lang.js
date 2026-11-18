/* Tamil in the browser (only loaded when Tamil is on — includes/lang.php lang_head()).
 * The page itself arrives translated from the server; this file translates what scripts add later
 * (popups, search lists, toasts, table rows) and alert / confirm / prompt messages, from the same dictionary.
 * window.t('Phrase', {name: value}) is there for scripts that want a translated string themselves. */
(function () {
  'use strict';
  var L = window.VLANG;
  if (!L) { window.t = function (s, v) { return fill(s, v); }; return; }
  var D = L.d || {};
  var P = (L.p || []).map(function (p) { try { return [new RegExp('^' + p[0] + '$', 'u'), p[1], p[2]]; } catch (e) { return null; } }).filter(Boolean);
  var SKIP = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, CODE: 1, PRE: 1, KBD: 1, SVG: 1, NOSCRIPT: 1 };
  var ATTRS = ['placeholder', 'title', 'aria-label', 'alt', 'data-hint', 'data-bs-title', 'data-title'];

  function key(s) { return String(s).replace(/\s+/g, ' ').trim(); }
  function fill(s, v) { s = String(s); if (v) for (var n in v) s = s.split('{' + n + '}').join(v[n]); return s; }

  function lookup(k) {
    if (Object.prototype.hasOwnProperty.call(D, k)) return D[k];
    var m = k.match(/^(.*?[^\s:*…])(\s*(?::|\*|…|\.\.\.|\s→|\s›|:\s*\*)\s*)$/);
    if (m && Object.prototype.hasOwnProperty.call(D, m[1])) return D[m[1]] + m[2];
    m = k.match(/^(\(|\[)(.+)(\)|\])$/);
    if (m && Object.prototype.hasOwnProperty.call(D, m[2])) return m[1] + D[m[2]] + m[3];
    if (k.length > 400 || !/[A-Za-z]/.test(k)) return null;
    for (var i = 0; i < P.length; i++) {
      var r = k.match(P[i][0]);
      if (!r) continue;
      var out = P[i][1], names = P[i][2];
      for (var j = 0; j < names.length; j++) { var val = r[j + 1], tv = lookup(key(val)); out = out.split('{' + names[j] + '}').join(tv == null ? val : tv); }
      return out;
    }
    return null;
  }

  /** translate keeping the outer spaces; null = no translation */
  function tr(s) {
    if (s == null) return null;
    s = String(s);
    var k = key(s);
    if (!k || !/[A-Za-z]/.test(k)) return null;
    var t = lookup(k);
    if (t == null) return null;
    return s.match(/^\s*/)[0] + t + s.match(/\s*$/)[0];
  }

  window.t = function (s, v) { var x = tr(s); return fill(x == null ? s : x, v); };

  function skipEl(el) {
    for (var e = el; e && e.nodeType === 1; e = e.parentNode) {
      if (SKIP[e.nodeName.toUpperCase()] || e.getAttribute('translate') === 'no' || e.hasAttribute('data-no-tr')) return true;
    }
    return false;
  }

  function doAttrs(el) {
    for (var i = 0; i < ATTRS.length; i++) {
      var a = ATTRS[i];
      if (!el.hasAttribute(a)) continue;
      var x = tr(el.getAttribute(a));
      if (x != null) el.setAttribute(a, x);
    }
    if (el.nodeName === 'INPUT' && /^(submit|button|reset)$/i.test(el.type)) { var v = tr(el.value); if (v != null) el.value = v; }
  }

  function walk(root) {
    if (root.nodeType === 3) {
      if (root.parentNode && !skipEl(root.parentNode)) { var x = tr(root.data); if (x != null) root.data = x; }
      return;
    }
    if (root.nodeType !== 1 && root.nodeType !== 11) return;
    if (root.nodeType === 1 && skipEl(root)) return;
    if (root.nodeType === 1) doAttrs(root);
    var w = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        if (n.nodeType === 1) return (SKIP[n.nodeName.toUpperCase()] || n.getAttribute('translate') === 'no' || n.hasAttribute('data-no-tr')) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT;
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var n, texts = [];
    while ((n = w.nextNode())) { if (n.nodeType === 1) doAttrs(n); else texts.push(n); }
    texts.forEach(function (t) { var x = tr(t.data); if (x != null) t.data = x; });
  }
  window.translateTree = walk;

  var busy = false;
  var mo = new MutationObserver(function (list) {
    if (busy) return;
    busy = true;
    try {
      list.forEach(function (m) {
        if (m.type === 'childList') m.addedNodes.forEach(walk);
        else if (m.type === 'characterData') walk(m.target);
        else if (m.type === 'attributes' && !skipEl(m.target)) doAttrs(m.target);
      });
    } finally { mo.takeRecords(); busy = false; }
  });
  function start() {
    walk(document.body);   // anything a script wrote before this ran
    mo.observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ATTRS.concat(['value']) });
  }
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);

  // browser dialogs
  ['alert', 'confirm', 'prompt'].forEach(function (f) {
    var orig = window[f];
    if (!orig) return;
    window[f] = function (msg) { var a = Array.prototype.slice.call(arguments); if (typeof msg === 'string') a[0] = msgTr(msg); return orig.apply(window, a); };
  });
  /** messages may be several lines / sentences: translate whole, else line by line */
  function msgTr(msg) {
    var x = tr(msg);
    if (x != null) return x;
    return msg.split('\n').map(function (line) { var y = tr(line); return y == null ? line : y; }).join('\n');
  }
})();
