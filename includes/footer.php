  </div><!-- /.content-inner -->

  <footer class="footer d-print-none">
    <div class="footer-body">
      <div class="left-panel text-muted small">
        <?= e(company_name()) ?> &middot; <?= is_grocery() ? 'Grocery Billing &amp; Stock' : 'Spare Parts Billing' ?>
      </div>
      <div class="right-panel ms-auto d-flex align-items-center gap-2 text-muted small app-credit">
        <span>&copy; <?= date('Y') ?> Code We Media. All rights reserved.</span>
        <span class="app-credit-logo" title="Code We Media">
          <img class="mono" src="<?= url('assets/img/codewemedia-mono.png') ?>" alt="Code We Media">
          <img class="color" src="<?= url('assets/img/codewemedia.png') ?>" alt="" aria-hidden="true">
        </span>
      </div>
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
<?= $FOOT_JS ?? '' /* page scripts that need the libraries above (e.g. report charts: ApexCharts) */ ?>
</body>
</html>
