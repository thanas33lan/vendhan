<?php
/**
 * Receipt of one supplier payment (?id=<supplier_payments.id>): what we owed before, amount paid, what we owe now.
 * Prints on A5 / thermal paper; "Send on WhatsApp" to the supplier in English or Tamil. Same figures as the app's
 * payment picture (supplier_payment_slip() in includes/stock_ops.php).
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_login();
if (!can('suppliers.view')) need('purchases.view');

$sl = supplier_payment_slip((int) get('id'));
if (!$sl) error_page(404, 'Receipt not found', 'This payment may have been deleted.', error_links(false), 'search');
party_guard('supplier', $sl['supplier_id']);

$shop = company_name();
$addr = trim(preg_replace('/\s+/', ' ', (string) setting('company_address', '')));
$phone = (string) setting('company_phone', '');
$gstin = (string) setting('company_gstin', '');
$logo = function_exists('company_logo_url') ? company_logo_url() : '';
$m = fn($n) => '₹' . money(abs((float) $n));
$balRow = function (float $n, string $label) use ($m): string {
    if ($n > 0.5) return '<tr><td>' . $label . ' balance payable</td><td class="r due">' . $m($n) . '</td></tr>';
    if ($n < -0.5) return '<tr><td>' . $label . ' balance (supplier owes us)</td><td class="r adv">' . $m($n) . '</td></tr>';
    return '<tr><td>' . $label . ' balance</td><td class="r">' . $m(0) . '</td></tr>';
};
$wa = fn(string $lang) => 'https://wa.me/' . $sl['wa'] . '?text=' . rawurlencode(supplier_payment_slip_text($sl, $shop, $lang));
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Payment <?= e($sl['no']) ?> · <?= e($sl['supplier']) ?></title>
<link rel="stylesheet" href="<?= url('assets/css/slip.css') ?>">
</head><body>
<div class="slip">
  <div class="c">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><br><?php endif; ?>
    <h1><?= e($shop) ?></h1>
    <?php if ($addr): ?><div class="mute"><?= e($addr) ?></div><?php endif; ?>
    <?php if ($phone || $gstin): ?><div class="mute"><?= e(implode('  ·  ', array_filter([$phone ? 'Ph: ' . $phone : '', $gstin ? 'GSTIN: ' . $gstin : '']))) ?></div><?php endif; ?>
  </div>
  <h2><?= $sl['in'] ? 'RECEIPT FROM SUPPLIER' : 'PAYMENT RECEIPT' ?></h2>
  <div class="row"><b>No: <?= e($sl['no']) ?></b><span class="mute"><?= date('d-M-Y', strtotime($sl['date'])) ?><?= $sl['time'] ? ' · ' . e($sl['time']) : '' ?></span></div>
  <div class="row" style="margin-top:4px"><b><?= $sl['in'] ? 'From' : 'Paid to' ?>: <?= e($sl['supplier']) ?></b><span class="mute"><?= e($sl['phone']) ?></span></div>
  <table><?= $balRow((float) $sl['before'], 'Old') ?></table>
  <div class="hero"><span><?= $sl['in'] ? 'AMOUNT RECEIVED' : 'AMOUNT PAID' ?></span><b><?= $m($sl['amount']) ?></b></div>
  <table>
    <tr><td>Paid by</td><td class="r"><?= e($sl['mode'] ?: 'Cash') ?></td></tr>
    <?php if ($sl['bill_no']): ?><tr><td>Against bill</td><td class="r"><?= e($sl['bill_no']) ?></td></tr><?php endif; ?>
    <?php if ($sl['note']): ?><tr><td>Note</td><td class="r"><?= e($sl['note']) ?></td></tr><?php endif; ?>
    <?= str_replace('<tr>', '<tr class="now">', $balRow((float) $sl['balance'], 'Now')) ?>
  </table>
  <div class="sign"><span>Received by</span><span>For <?= e($shop) ?></span></div>
</div>
<div class="acts">
  <button onclick="window.print()">Print</button>
  <?php if ($sl['wa']): ?><?php foreach (langs_menu() as $l => $ln): ?><a class="wa" target="_blank" href="<?= e($wa($l)) ?>" translate="no">WhatsApp (<?= e($ln) ?>)</a><?php endforeach; ?><?php endif; ?>
  <a href="<?= url('admin/suppliers/view.php?id=' . $sl['supplier_id'] . '&tab=payments') ?>">Back to <?= e($sl['supplier']) ?></a>
</div>
</body></html>
