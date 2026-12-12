<?php
/**
 * A purchase bill as a small slip (?id=<purchases.id>): supplier, bill no. and date, each product (qty × rate, GST %),
 * totals, paid, returned, due on this bill and what we owe the supplier on all bills. Prints on A5 / thermal paper;
 * "Send on WhatsApp" to the supplier. Same figures as the app's purchase picture (purchase_slip() in includes/stock_ops.php).
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_login();
need('purchases.view');

$sl = purchase_slip((int) get('id'));
party_guard_purchase($sl ? one("SELECT * FROM purchases WHERE id = ?", [$sl['id']]) : null);
if (!$sl) error_page(404, 'Purchase not found', 'This purchase may have been deleted.', error_links(false), 'search');

$shop = company_name();
$addr = trim(preg_replace('/\s+/', ' ', (string) setting('company_address', '')));
$phone = (string) setting('company_phone', '');
$gstin = (string) setting('company_gstin', '');
$logo = function_exists('company_logo_url') ? company_logo_url() : '';
$m = fn($n) => '₹' . money(abs((float) $n));
$q = fn($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.');
$rs = fn($n) => 'Rs. ' . money(abs((float) $n));
$waText = implode("\n", array_filter(['Dear ' . $sl['supplier'] . ',', $shop . ' — purchase bill ' . $sl['bill_no'] . ' dated ' . date('d-M-Y', strtotime($sl['date'])),
    count($sl['lines']) . ' item' . (count($sl['lines']) === 1 ? '' : 's') . ' · Total ' . $rs($sl['total']),
    'Paid ' . $rs($sl['paid']) . ($sl['returned'] > 0 ? ' · Returned ' . $rs($sl['returned']) : ''),
    $sl['due'] > 0.5 ? 'Due on this bill: ' . $rs($sl['due']) : 'This bill is settled ✓', 'Thank you!']));
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Purchase <?= e($sl['bill_no']) ?> · <?= e($sl['supplier']) ?></title>
<link rel="stylesheet" href="<?= url('assets/css/slip.css') ?>">
</head><body>
<div class="slip">
  <div class="c">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><br><?php endif; ?>
    <h1><?= e($shop) ?></h1>
    <?php if ($addr): ?><div class="mute"><?= e($addr) ?></div><?php endif; ?>
    <?php if ($phone || $gstin): ?><div class="mute"><?= e(implode('  ·  ', array_filter([$phone ? 'Ph: ' . $phone : '', $gstin ? 'GSTIN: ' . $gstin : '']))) ?></div><?php endif; ?>
  </div>
  <h2>PURCHASE BILL</h2>
  <div class="row"><b>Bill No: <?= e($sl['bill_no']) ?></b><span class="mute"><?= date('d-M-Y', strtotime($sl['date'])) ?></span></div>
  <div class="row" style="margin-top:4px"><b>Supplier: <?= e($sl['supplier']) ?></b><span class="mute"><?= e($sl['phone']) ?></span></div>
  <?php if ($sl['gstin']): ?><div class="mute small">GSTIN: <?= e($sl['gstin']) ?></div><?php endif; ?>
  <table class="lines">
    <thead><tr><th>Item</th><th class="r">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($sl['lines'] as $l): ?>
      <tr><td><?= e($l['name']) ?>
        <span class="sub"><?= $q($l['qty']) ?><?= $l['unit'] ? ' ' . e($l['unit']) : '' ?><?= $l['free'] > 0 ? ' + ' . $q($l['free']) . ' free' : '' ?> × <?= money(with_gst($l['rate'], $l['gst'])) ?> · <span>with GST</span> <?= $q($l['gst']) ?>%<?= $l['hsn'] ? ' · HSN ' . e($l['hsn']) : '' ?></span></td>
        <td class="r"><?= money(with_gst($l['amount'], $l['gst'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <table>
    <tr><td>Before GST</td><td class="r"><?= $m($sl['subtotal']) ?></td></tr>
    <tr><td>GST</td><td class="r"><?= $m($sl['gst']) ?></td></tr>
    <?php if (abs($sl['other']) >= 0.005): ?><tr><td><?= abs($sl['other']) < 1 ? 'Round off' : 'Other charges' ?></td><td class="r"><?= ($sl['other'] < 0 ? '− ' : '') . $m($sl['other']) ?></td></tr><?php endif; ?>
  </table>
  <div class="hero"><span>BILL TOTAL</span><b><?= $m($sl['total']) ?></b></div>
  <table>
    <tr><td>Paid</td><td class="r"><?= $m($sl['paid']) ?></td></tr>
    <?php if ($sl['returned'] > 0): ?><tr><td>Goods returned</td><td class="r"><?= $m($sl['returned']) ?></td></tr><?php endif; ?>
    <?php if ($sl['due'] > 0.5): ?><tr class="now"><td>Due on this bill</td><td class="r due"><?= $m($sl['due']) ?></td></tr>
    <?php else: ?><tr class="now"><td>This bill</td><td class="r adv">Settled ✓</td></tr><?php endif; ?>
    <tr><td class="mute"><?= $sl['balance'] < -0.5 ? 'Supplier owes us' : 'We owe ' . e($sl['supplier']) ?> (all bills)</td><td class="r <?= $sl['balance'] > 0.5 ? 'due' : ($sl['balance'] < -0.5 ? 'adv' : '') ?>"><?= $m(abs($sl['balance']) > 0.5 ? $sl['balance'] : 0) ?></td></tr>
  </table>
  <?php if ($sl['notes']): ?><p class="mute small" style="margin:10px 0 0"><?= e($sl['notes']) ?></p><?php endif; ?>
</div>
<div class="acts">
  <button onclick="window.print()">Print</button>
  <?php if ($sl['wa']): ?><a class="wa" target="_blank" href="<?= e('https://wa.me/' . $sl['wa'] . '?text=' . rawurlencode($waText)) ?>">WhatsApp to supplier</a><?php endif; ?>
  <a href="<?= url('admin/purchases/view.php?id=' . $sl['id']) ?>">Back to the purchase</a>
</div>
</body></html>
