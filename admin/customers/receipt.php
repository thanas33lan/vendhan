<?php
/**
 * Receipt of one customer payment (?id=<customer_payments.id>): old balance, amount received, balance now.
 * Prints on A5 / thermal paper; "Send on WhatsApp" in the shop's languages (main ones as buttons, the rest in a list). Same figures as the app's receipt picture
 * (customer_payment_slip() in includes/customer_ledger.php).
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/customer_ledger.php';
require_login();
need('customers.view');

$sl = customer_payment_slip((int) get('id'));
if (!$sl) error_page(404, 'Receipt not found', 'This payment may have been deleted.', error_links(false), 'search');
party_guard('customer', $sl['customer_id']);

$shop = company_name();
$addr = trim(preg_replace('/\s+/', ' ', (string) setting('company_address', '')));
$phone = (string) setting('company_phone', '');
$gstin = (string) setting('company_gstin', '');
$logo = function_exists('company_logo_url') ? company_logo_url() : '';
$m = fn($n) => '₹' . money(abs((float) $n));
$balRow = function (float $n, string $label) use ($m): string {
    if ($n > 0.5) return '<tr><td>' . $label . ' balance</td><td class="r due">' . $m($n) . '</td></tr>';
    if ($n < -0.5) return '<tr><td>' . $label . ' advance</td><td class="r adv">' . $m($n) . '</td></tr>';
    return '<tr><td>' . $label . ' balance</td><td class="r">' . $m(0) . '</td></tr>';
};
$wa = fn(string $lang) => 'https://wa.me/' . $sl['wa'] . '?text=' . rawurlencode(customer_payment_slip_text($sl, $shop, $lang));
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Receipt <?= e($sl['no']) ?> · <?= e($sl['customer']) ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#111827}
.slip{max-width:420px;margin:24px auto;background:#fff;border-radius:14px;padding:22px 22px 16px;box-shadow:0 10px 30px -18px rgba(0,0,0,.35);border-top:6px solid #1f3a8a}
.c{text-align:center}.mute{color:#6b7280}.logo{max-height:56px;max-width:160px;margin-bottom:6px}
h1{font-size:20px;margin:2px 0}h2{font-size:14px;letter-spacing:.12em;color:#1f3a8a;margin:14px 0 10px;text-align:center}
.row{display:flex;justify-content:space-between;gap:10px;font-size:14px}
table{width:100%;border-collapse:collapse;margin-top:10px}td{padding:7px 0;border-bottom:1px dashed #e5e7eb}.r{text-align:right;font-weight:600}
.due{color:#dc2626}.adv{color:#15803d}
.now{border:3px solid currentColor;border-radius:10px;padding:11px 14px;display:flex;justify-content:space-between;align-items:center;margin:14px 0 4px}
.now span{color:#111827;font-weight:700;font-size:17px}.now b{font-size:26px;font-weight:800}
.acts{max-width:420px;margin:0 auto 30px;display:flex;gap:8px;flex-wrap:wrap}
.acts a,.acts button{flex:1;min-width:120px;text-align:center;padding:10px;border-radius:10px;border:1px solid #cbd5e1;background:#fff;color:#111827;text-decoration:none;font:600 14px system-ui;cursor:pointer}
.acts .wa{background:#16a34a;border-color:#16a34a;color:#fff}
.acts .wa-more{flex:1;min-width:180px;padding:10px;border-radius:10px;border:1px solid #16a34a;background:#f0fdf4;color:#14532d;font:600 14px system-ui;cursor:pointer}
@media print{body{background:#fff}.slip{box-shadow:none;margin:0 auto;border-radius:0}.acts{display:none}}
</style></head><body>
<div class="slip">
  <div class="c">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><br><?php endif; ?>
    <h1><?= e($shop) ?></h1>
    <?php if ($addr): ?><div class="mute small"><?= e($addr) ?></div><?php endif; ?>
    <?php if ($phone || $gstin): ?><div class="mute"><?= e(implode('  ·  ', array_filter([$phone ? 'Ph: ' . $phone : '', $gstin ? 'GSTIN: ' . $gstin : '']))) ?></div><?php endif; ?>
  </div>
  <h2><?= $sl['refund'] ? 'PAYMENT TO CUSTOMER' : 'PAYMENT RECEIPT' ?></h2>
  <div class="row"><b>No: <?= e($sl['no']) ?></b><span class="mute"><?= date('d-M-Y', strtotime($sl['date'])) ?><?= $sl['time'] ? ' · ' . e($sl['time']) : '' ?></span></div>
  <div class="row" style="margin-top:4px"><b><?= $sl['refund'] ? 'To' : 'From' ?>: <?= e($sl['customer']) ?></b><span class="mute"><?= e($sl['phone']) ?></span></div>
  <table>
    <?= $balRow((float) $sl['before'], 'Old') ?>
    <tr><td><?= $sl['refund'] ? 'Amount refunded' : 'Amount received' ?></td><td class="r<?= $sl['refund'] ? '' : ' adv' ?>"><?= ($sl['refund'] ? '+ ' : '− ') . $m($sl['amount']) ?></td></tr>
    <tr><td>Paid by</td><td class="r"><?= e($sl['mode'] ?: 'Cash') ?></td></tr>
    <?php if ($sl['bill_no']): ?><tr><td>Against bill</td><td class="r"><?= e($sl['bill_no']) ?></td></tr><?php endif; ?>
    <?php if ($sl['note'] && $sl['note'] !== 'Against ' . $sl['bill_no']): ?><tr><td>Note</td><td class="r"><?= e($sl['note']) ?></td></tr><?php endif; ?>
  </table>
  <?php $now = (float) $sl['balance']; /* what is owed now stands out, as on a bill */ ?>
  <div class="now <?= $now > 0.5 ? 'due' : 'adv' ?>"><span><?= $now > 0.5 ? 'Balance now' : ($now < -0.5 ? 'Advance now' : 'Account') ?></span><b><?= abs($now) > 0.5 ? $m($now) : 'Settled ✓' ?></b></div>
  <p class="c" style="margin:16px 0 0;font-weight:600">Thank you!</p>
</div>
<div class="acts">
  <button onclick="window.print()">Print</button>
  <?php if ($sl['wa']): require_once APP_ROOT . '/includes/send_lang.php'; echo wa_lang_links_html($wa); endif; ?>
  <a href="<?= url('admin/customers/view.php?id=' . $sl['customer_id']) ?>">Back to <?= e($sl['customer']) ?></a>
</div>
</body></html>
