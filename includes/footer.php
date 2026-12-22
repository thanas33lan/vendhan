  </div><!-- /.content-inner -->

  <footer class="footer d-print-none">
    <div class="footer-body">
      <div class="left-panel text-muted small">
        <?= e(company_name()) ?> &middot; <?= business_type() === 'spares' ? 'Spare Parts Billing' : 'Billing &amp; Stock' ?>
      </div>
      <?= vendor_credit('<span>&copy; ' . date('Y') . ' ' . VENDOR_NAME . '. All rights reserved.</span>
        <span class="app-credit-logo">
          <img class="mono" src="' . url('assets/img/codewemedia-mono.png') . '" alt="' . VENDOR_NAME . '">
          <img class="color" src="' . url('assets/img/codewemedia.png') . '" alt="" aria-hidden="true">
        </span>', 'right-panel ms-auto d-flex align-items-center gap-2 text-muted small app-credit') ?>
    </div>
  </footer>
</main>

<script src="<?= url('assets/hope-ui/js/core/libs.min.js') ?>"></script>
<script src="<?= url('assets/hope-ui/js/core/external.min.js') ?>"></script>
<script src="<?= url('assets/hope-ui/vendor/aos/dist/aos.js') ?>"></script>
<script src="<?= url('assets/hope-ui/js/hope-ui.js') ?>" defer></script>
<script src="<?= url('assets/hope-ui/vendor/moment.min.js') ?>"></script>
<script src="<?= url('assets/vendor/daterangepicker/daterangepicker.js') ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/js/tom-select.complete.min.js"></script>
<?php
// Alerts made while the page handled its form (after the top of the page was already written, e.g. "Name is required"):
// shown now, at the top with the others, instead of waiting for the next page.
if ($LATE = flash()): ?>
<template id="lateFlash"><?= flash_html($LATE) ?></template>
<script>(function(){var t=document.getElementById('lateFlash'),b=document.getElementById('flashBox');if(!t)return;if(!b){b=document.createElement('div');(document.querySelector('main')||document.body).prepend(b);}b.appendChild(t.content.cloneNode(true));t.remove();if(!document.querySelector('.is-invalid'))b.scrollIntoView({block:'nearest'});})();</script>
<?php endif; ?>
<?= function_exists('form_errors_js') ? form_errors_js() : '' /* boxes of a failed save: red, reason under each */ ?>
<?= $FOOT_JS ?? '' /* page scripts that need the libraries above (e.g. report charts: ApexCharts) */ ?>
</body>
</html>
