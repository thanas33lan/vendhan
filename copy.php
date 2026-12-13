<?php
/**
 * "Copy code" of the OTP emails: the code (after the # of the address, so it never reaches the server) and one button.
 * Nothing else here — no sign-up or sign-in.
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Copy code · <?= e(APP_NAME) ?></title>
<link href="<?= url('assets/css/landing.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/landing.css') ?>" rel="stylesheet">
</head><body class="copypage">
<main>
  <h1 id="t">Your OTP</h1>
  <div class="bigotp" id="c"></div>
  <button class="btn grad" type="button" id="b">Copy code</button>
  <p id="m" role="status">Then go back to the page or app that asked for it and paste it.</p>
</main>
<script>
(() => {
  const $ = id => document.getElementById(id), code = (location.hash.match(/^#(\d{6})$/) || [])[1];
  if (!code) { $('t').textContent = 'No code here'; $('c').remove(); $('b').remove(); $('m').textContent = 'Press the Copy code button in the email again, or type the code from the email.'; return; }
  $('c').textContent = code;
  const done = () => { $('b').textContent = 'Copied'; $('m').textContent = 'Copied. Go back to the page or app that asked for it and paste it.'; };
  const old = () => { const i = document.createElement('input'); i.value = code; document.body.append(i); i.select(); const ok = document.execCommand('copy'); i.remove(); return ok; };
  $('b').onclick = async () => {   // the old way first: it works at once in every browser
    if (old()) return done();
    try { await navigator.clipboard.writeText(code); done(); } catch (e) { $('m').textContent = 'Your browser did not allow it. Hold the code and choose Copy.'; }
  };
})();
</script>
</body></html>
