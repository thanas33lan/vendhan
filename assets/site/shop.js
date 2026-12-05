/* Online shop pages: quantity − / + boxes, cart saves itself when a quantity changes, product photo thumbnails. */
(function () {
  'use strict';
  document.querySelectorAll('.qty-box').forEach(function (box) {
    var inp = box.querySelector('input');
    box.querySelectorAll('[data-step]').forEach(function (b) {
      b.addEventListener('click', function () {
        var min = +inp.min || 0, max = +inp.max || 999, v = (parseInt(inp.value, 10) || 0) + +b.dataset.step;
        inp.value = Math.max(min, Math.min(max, v));
        inp.dispatchEvent(new Event('change', { bubbles: true }));
      });
    });
  });
  var cart = document.getElementById('cartForm'), t = null;
  if (cart) cart.addEventListener('change', function (e) {
    if (!e.target.matches('[data-autosave]')) return;
    clearTimeout(t); t = setTimeout(function () { cart.submit(); }, 600);
  });
  var main = document.querySelector('.pd-main');
  document.querySelectorAll('.pd-thumbs button').forEach(function (b) {
    b.addEventListener('click', function () {
      main.querySelectorAll('img').forEach(function (im) { im.hidden = im.dataset.n !== b.dataset.n; });
      document.querySelectorAll('.pd-thumbs button').forEach(function (x) { x.classList.toggle('on', x === b); });
    });
  });
})();
