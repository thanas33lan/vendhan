<?php
/**
 * One customer's or supplier's account as a receipt-size statement for a date range: opening balance, every entry with
 * a running balance, totals and the closing balance. Website: admin/customers/statement_slip.php,
 * admin/suppliers/statement_slip.php; app: picture drawn from API account_slip. Same figures as the A4 statements
 * (customer_ledger() / supplier_ledger()).
 * Balance sign: customer + = they owe us (− = advance with us); supplier + = we owe them (− = they owe us).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/customer_ledger.php';
require_once __DIR__ . '/stock_ops.php';

function account_slip(string $type, int $id, string $from, string $to): ?array
{
    $cust = $type === 'customer';
    if ($cust) {
        $p = one("SELECT * FROM customers WHERE id = ?", [$id]);
        if (!$p) return null;
        $L = customer_ledger($id, $from, $to);
        $phone = (string) ($p['whatsapp'] ?: $p['phone']);
    } else {
        $p = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
        if (!$p) return null;
        $L = supplier_ledger($id, $from, $to);
        $phone = (string) $p['phone'];
    }
    $rows = [];
    foreach ($L['rows'] as $r) {
        $up = $cust ? $r['debit'] > 0 : $r['credit'] > 0;   // this entry raises the balance
        $text = (string) $r['particulars'];
        if (!$cust) $text = preg_replace('/ – .*$/u', '', $text);   // "Purchase – 3 items…": the slip keeps the kind only
        $rows[] = ['date' => $r['date'], 'text' => $text, 'ref' => (string) ($r['ref'] ?? ''), 'up' => $up,
                   'amount' => round($up ? ($cust ? $r['debit'] : $r['credit']) : ($cust ? $r['credit'] : $r['debit']), 2), 'balance' => round((float) $r['balance'], 2)];
    }
    require_once __DIR__ . '/statement_model.php';
    $wa = preg_replace('/\D+/', '', $phone);
    if (strlen($wa) === 10) $wa = '91' . $wa;
    return ['type' => $cust ? 'customer' : 'supplier', 'id' => $id, 'name' => $p['name'], 'phone' => $phone, 'wa' => strlen($wa) >= 11 ? $wa : '',
            'gstin' => (string) ($p['gstin'] ?? ''), 'from' => $from, 'to' => $to ?: today(),
            'opening' => round((float) $L['opening'], 2), 'rows' => $rows, 'model' => statement_rows($L),   // app 1.68: the ledger look
            'debit' => $L['debit'], 'credit' => $L['credit'],
            'up' => round($cust ? $L['debit'] : $L['credit'], 2), 'down' => round($cust ? $L['credit'] : $L['debit'], 2), 'closing' => round((float) $L['closing'], 2),
            'up_label' => $cust ? 'Bills' : 'Purchases', 'down_label' => $cust ? 'Received / returns' : 'Paid / returns'];
}

/** "Balance due ₹…", "Advance ₹…", … for a balance of this kind of account. [label, is_owed_to_us_or_by_us_side, amount] */
function account_slip_balance(array $S, float $n): array
{
    if (abs($n) < 0.5) return ['Balance', 'ok', 0.0];
    if ($S['type'] === 'customer') return $n > 0 ? ['Balance due', 'due', $n] : ['Advance with us', 'adv', -$n];
    return $n > 0 ? ['We owe (payable)', 'due', $n] : ['Supplier owes us', 'adv', -$n];
}

/** WhatsApp text of the statement slip. */
function account_slip_text(array $S, string $shop): string
{
    require_once __DIR__ . '/wa_messages.php';
    $rs = fn($n) => 'Rs. ' . wa_money(abs($n));
    $per = ($S['from'] ? date('d-M-Y', strtotime($S['from'])) : 'Start') . ' to ' . date('d-M-Y', strtotime($S['to']));
    [$ol, , $oa] = account_slip_balance($S, $S['opening']);
    [$cl, , $ca] = account_slip_balance($S, $S['closing']);
    $open = 'Opening: ' . ($oa ? $ol . ' ' . $rs($oa) : 'nil'); $close = 'Closing: ' . ($ca ? $cl . ' ' . $rs($ca) : 'account settled ✓');
    $up = $S['up_label'] . ': ' . $rs($S['up']); $down = $S['down_label'] . ': ' . $rs($S['down']);
    if ($S['type'] !== 'customer') return wa_msg_text('account', [['greet', 'Dear ' . $S['name'] . ','], ['head', $shop . ' — account statement'], ['head', $per], ['open', $open], ['moves', $up . ' · ' . $down], ['bal', $close], ['sign', 'Thank you!']]);
    return wa_msg_text('statement', [['greet', 'Dear ' . $S['name'] . ','], ['head', $shop . ' — account statement'], ['head', $per], ['open', $open], ['sales', $up], ['recv', $down], ['bal', $close],
        ['upi', $S['closing'] > 0.5 ? wa_msg_upi() : null], ['sign', 'Thank you!']]);
}

/** The printable slip page (both admin/*\/statement_slip.php). */
function account_slip_page(array $S, string $back): void
{
    $shop = company_name();
    $addr = trim(preg_replace('/\s+/', ' ', (string) setting('company_address', '')));
    $phone = (string) setting('company_phone', '');
    $gstin = (string) setting('company_gstin', '');
    $logo = function_exists('company_logo_url') ? company_logo_url() : '';
    $m = fn($n) => '₹' . money(abs((float) $n));
    $bal = function (float $n, string $when, bool $now = false) use ($S, $m): string {
        [$l, $cls, $a] = account_slip_balance($S, $n);
        return '<tr' . ($now ? ' class="now"' : '') . '><td>' . $when . ' · ' . $l . '</td><td class="r ' . ($a ? $cls : 'adv') . '">' . ($a ? $m($a) : ($now ? 'Settled ✓' : $m(0))) . '</td></tr>';
    };
    $per = ($S['from'] ? date('d-M-Y', strtotime($S['from'])) : 'Start') . ' – ' . date('d-M-Y', strtotime($S['to']));
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Statement · <?= e($S['name']) ?></title>
<link rel="stylesheet" href="<?= url('assets/css/slip.css') ?>">
</head><body>
<form class="acts pick" method="get">
  <input type="hidden" name="id" value="<?= (int) $S['id'] ?>">
  <label>From <input type="date" name="from" value="<?= e($S['from']) ?>"></label>
  <label>To <input type="date" name="to" value="<?= e($S['to']) ?>"></label>
  <button>Show</button>
</form>
<div class="slip">
  <div class="c">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><br><?php endif; ?>
    <h1><?= e($shop) ?></h1>
    <?php if ($addr): ?><div class="mute"><?= e($addr) ?></div><?php endif; ?>
    <?php if ($phone || $gstin): ?><div class="mute"><?= e(implode('  ·  ', array_filter([$phone ? 'Ph: ' . $phone : '', $gstin ? 'GSTIN: ' . $gstin : '']))) ?></div><?php endif; ?>
  </div>
  <h2>ACCOUNT STATEMENT</h2>
  <div class="row"><b><?= $S['type'] === 'customer' ? 'Customer' : 'Supplier' ?>: <?= e($S['name']) ?></b><span class="mute"><?= e($S['phone']) ?></span></div>
  <?php if ($S['gstin']): ?><div class="mute small">GSTIN: <?= e($S['gstin']) ?></div><?php endif; ?>
  <div class="mute small" style="margin-top:2px">Period: <?= e($per) ?></div>
  <table><?= $bal($S['opening'], 'Opening') ?></table>
  <table class="lines">
    <thead><tr><th>Date · entry</th><th class="r">Amount</th><th class="r">Balance</th></tr></thead>
    <tbody>
    <?php foreach ($S['rows'] as $r): ?>
      <tr><td><?= e($r['text']) ?><span class="sub"><?= date('d-M-y', strtotime($r['date'])) ?><?= $r['ref'] !== '' ? ' · ' . e($r['ref']) : '' ?></span></td>
        <td class="r <?= $r['up'] ? 'due' : 'adv' ?>"><?= ($r['up'] ? '+' : '−') . money($r['amount']) ?></td>
        <td class="r"><?= ($r['balance'] < -0.004 ? '−' : '') . money(abs($r['balance'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$S['rows']): ?><tr><td colspan="3" class="mute c">No entries in this period</td></tr><?php endif; ?>
    </tbody>
  </table>
  <table>
    <tr><td><?= e($S['up_label']) ?></td><td class="r due">+<?= money($S['up']) ?></td></tr>
    <tr><td><?= e($S['down_label']) ?></td><td class="r adv">−<?= money($S['down']) ?></td></tr>
  </table>
  <?php [$cl, $cc, $ca] = account_slip_balance($S, $S['closing']); ?>
  <div class="hero"><span><?= $ca ? strtoupper(e($cl)) : 'ACCOUNT SETTLED' ?></span><b><?= $m($ca) ?></b></div>
  <p class="c mute small" style="margin:12px 0 0">Printed <?= date('d-M-Y h:i A') ?></p>
</div>
<div class="acts">
  <button onclick="window.print()">Print</button>
  <?php if ($S['wa']): ?><a class="wa" target="_blank" href="<?= e('https://wa.me/' . $S['wa'] . '?text=' . rawurlencode(account_slip_text($S, $shop))) ?>">WhatsApp</a><?php endif; ?>
  <a href="<?= e($back) ?>">Back to <?= e($S['name']) ?></a>
</div>
</body></html>
<?php
}
