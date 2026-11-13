<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
// Buffer the page so redirect() still works after the (large) layout HTML below has been
// emitted — pages handle their POST after including this file.
ob_start();
$U = require_login();
check_csrf();
$PAGE_TITLE = $PAGE_TITLE ?? 'Dashboard';
$NAV = $NAV ?? '';
$HU = url('assets/hope-ui/');

$links = [
    'quick'      => ['invoices/quick.php',     'Quick Bill', 'bi-lightning-charge'],
    'dashboard'  => ['index.php',              'Dashboard',  'bi-speedometer2'],
    'invoices'   => ['invoices/index.php',     'Billing',    'bi-receipt'],
    'daybills'   => ['invoices/day_bills.php', 'Day Bills',  'bi-calendar-check'],
    'quotations' => ['quotations/index.php',   'Quotations', 'bi-file-earmark-text'],
    'items'      => ['items/index.php',        'Stock',      'bi-box-seam'],
    'purchases'  => ['purchases/index.php',    'Purchases',  'bi-truck'],
    'customers'  => ['customers/index.php',    'Customers',  'bi-people'],
    'suppliers'  => ['suppliers/index.php',    'Suppliers',  'bi-building'],
    'expenses'   => ['expenses/index.php',     'Expenses',   'bi-cash-stack'],
    'reminders'  => ['reminders/index.php',    'Reminders',  'bi-whatsapp'],
    'reports'    => ['reports/index.php',      'Reports',    'bi-bar-chart'],
    'gstmonth'   => ['reports/gst_month.php',  'GST Monthly', 'bi-file-earmark-spreadsheet'],
];
?>
<!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
<title><?= e($PAGE_TITLE) ?> &middot; <?= e(company_name()) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= url('assets/img/favicon.svg') ?>">
<link rel="alternate icon" href="<?= url('assets/img/favicon.ico') ?>" sizes="16x16 32x32 48x48">
<link rel="apple-touch-icon" href="<?= url('assets/img/apple-touch-icon.png') ?>">
<link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>vendor/aos/dist/aos.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link rel="stylesheet" href="<?= $HU ?>css/custom.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= url('assets/vendor/daterangepicker/daterangepicker.css') ?>" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.bootstrap5.min.css" rel="stylesheet">
<link href="<?= url('assets/css/app.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/app.css') ?>" rel="stylesheet">
<script>const BASE_URL = <?= json_encode(BASE_URL) ?>;</script>
<script src="<?= url('assets/js/app.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/app.js') ?>"></script>
</head>
<body>

<aside class="sidebar sidebar-default sidebar-white sidebar-base navs-rounded-all d-print-none">
  <div class="sidebar-header d-flex align-items-center justify-content-start">
    <a href="<?= url('index.php') ?>" class="navbar-brand">
      <span class="logo-main"><img src="<?= e(company_logo_url() ?: url('assets/img/logo-mark.svg')) ?>" alt="" style="width:34px;height:34px;object-fit:contain"></span>
      <h4 class="logo-title ms-2"><?= e(company_name()) ?></h4>
    </a>
    <div class="sidebar-toggle" data-toggle="sidebar" data-active="true" data-hint="Collapse menu" aria-label="Collapse menu (Ctrl+B)">
      <i class="icon"><i class="bi bi-chevron-left"></i></i>
    </div>
  </div>
  <div class="sidebar-body pt-0 data-scrollbar">
    <div class="sidebar-list">
      <ul class="navbar-nav iq-main-menu" id="sidebar-menu">
        <li class="nav-item static-item">
          <a class="nav-link static-item disabled" href="#" tabindex="-1">
            <span class="default-icon">Menu</span>
            <span class="mini-icon">-</span>
          </a>
        </li>
        <?php foreach ($links as $key => [$href, $label, $icon]): ?>
        <li class="nav-item">
          <a class="nav-link <?= $NAV === $key ? 'active' : '' ?>" <?= $NAV === $key ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>">
            <i class="icon"><i class="bi <?= $icon ?>"></i></i>
            <span class="item-name"><?= $label ?></span>
          </a>
        </li>
        <?php endforeach; ?>
        <?php if ($U['role'] === 'admin'): ?>
        <li class="nav-item">
          <a class="nav-link <?= $NAV === 'settings' ? 'active' : '' ?>" href="<?= url('settings/index.php') ?>">
            <i class="icon"><i class="bi bi-sliders"></i></i>
            <span class="item-name">Settings</span>
          </a>
        </li>
        <?php endif; ?>
        <li class="nav-item">
          <a class="nav-link" href="<?= url('logout.php') ?>">
            <i class="icon"><i class="bi bi-box-arrow-right"></i></i>
            <span class="item-name">Log out</span>
          </a>
        </li>
      </ul>
    </div>
  </div>
  <div class="sidebar-footer"></div>
  <script>/* restore collapsed menu before first paint (wide screens only; Hope UI auto-collapses below 1025px).
     Must stay INSIDE <aside>: Hope UI widens the page with ".sidebar-mini + .main-content", so nothing may sit between them. */
  try { if (localStorage.getItem('vendhan.sidebarMini') === '1' && window.innerWidth >= 1025) document.querySelector('aside.sidebar').classList.add('sidebar-mini'); } catch (e) {}
  </script>
</aside>

<main class="main-content">
  <div class="position-relative">
    <nav class="nav navbar navbar-expand-lg navbar-light iq-navbar sticky-top d-print-none">
      <div class="container-fluid navbar-inner">
        <a href="<?= url('index.php') ?>" class="navbar-brand d-lg-none d-flex align-items-center">
          <img src="<?= e(company_logo_url() ?: url('assets/img/logo-mark.svg')) ?>" alt="" style="width:28px;height:28px;object-fit:contain">
          <span class="logo-title ms-2"><?= e(company_name()) ?></span>
        </a>
        <div class="sidebar-toggle" data-toggle="sidebar" data-active="true">
          <i class="icon">
            <svg width="20px" class="icon-20" viewBox="0 0 24 24"><path fill="currentColor" d="M4,11V13H16L10.5,18.5L11.92,19.92L19.84,12L11.92,4.08L10.5,5.5L16,11H4Z"/></svg>
          </i>
        </div>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarTop" aria-controls="navbarTop" aria-expanded="false" aria-label="Toggle navigation">
          <span class="navbar-toggler-icon">
            <span class="mt-2 navbar-toggler-bar bar1"></span>
            <span class="navbar-toggler-bar bar2"></span>
            <span class="navbar-toggler-bar bar3"></span>
          </span>
        </button>
        <div class="collapse navbar-collapse" id="navbarTop">
          <ul class="mb-2 navbar-nav ms-auto align-items-center navbar-list mb-lg-0">
            <li class="nav-item dropdown">
              <a class="py-0 nav-link d-flex align-items-center" href="#" id="navUserDrop" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                <img src="<?= $HU ?>images/avatars/01.png" alt="user" class="img-fluid avatar avatar-40 avatar-rounded">
                <div class="caption ms-2 d-none d-md-block">
                  <h6 class="mb-0 caption-title"><?= e($U['name']) ?></h6>
                  <p class="mb-0 caption-sub-title small"><?= e(ucfirst($U['role'])) ?></p>
                </div>
              </a>
              <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="navUserDrop">
                <?php if ($U['role'] === 'admin'): ?>
                <li><a class="dropdown-item" href="<?= url('settings/index.php') ?>"><i class="bi bi-sliders me-2"></i>Settings</a></li>
                <li><hr class="dropdown-divider"></li>
                <?php endif; ?>
                <li><a class="dropdown-item" href="<?= url('logout.php') ?>"><i class="bi bi-box-arrow-right me-2"></i>Log out</a></li>
              </ul>
            </li>
          </ul>
        </div>
      </div>
    </nav>
  </div>

  <div class="container-fluid content-inner py-4">
    <?php foreach (flash() as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show d-print-none" role="alert">
        <?= $f['msg'] /* trusted */ ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endforeach; ?>
