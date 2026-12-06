<?php
/**
 * Terms & Conditions (includes/terms.php) — public, on every copy: linked from registration (website + app) and from
 * the licence page, where a business ticks "I agree".
 */
define('LICENCE_NO_GUARD', true);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/terms.php';
$title = 'Terms & Conditions · ' . APP_NAME;
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<?= seo_head(['title' => $title, 'path' => 'terms.php', 'icons' => true,
    'description' => 'The terms for using ' . APP_NAME . ' billing software by CodeWeMedia: free trial, licence, your data, AI features, GST responsibility and more.']) ?>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= url('assets/css/company.css') . '?v=' . @filemtime(APP_ROOT . '/assets/css/company.css') ?>" rel="stylesheet">
</head><body class="legal-body">
<main class="legal">
  <a class="brand" href="<?= url('') ?>"><img src="<?= url('assets/img/logo-default.png') ?>" alt=""><b><?= e(APP_NAME) ?></b></a>
  <h1>Terms &amp; Conditions</h1>
  <p class="sub">Last updated <?= e(date('j F Y', strtotime(TERMS_VERSION))) ?> · Billora by CodeWeMedia</p>
  <nav class="toc"><?php foreach (terms_sections() as $i => [$h]): ?><a href="#t<?= $i + 1 ?>"><?= $i + 1 ?>. <?= e($h) ?></a><?php endforeach; ?></nav>
  <?php foreach (terms_sections() as $i => [$h, $ps]): ?>
    <section id="t<?= $i + 1 ?>"><h2><span><?= $i + 1 ?></span><?= e($h) ?></h2><?php foreach ($ps as $p): ?><p><?= e($p) ?></p><?php endforeach; ?></section>
  <?php endforeach; ?>
  <p class="alt"><a href="javascript:history.length > 1 ? history.back() : location.href = '<?= e(url('')) ?>'"><i class="bi bi-arrow-left"></i> Back</a></p>
  <?= vendor_credit_line() ?>
</main>
</body></html>
