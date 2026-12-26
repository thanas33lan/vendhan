<?php
$PAGE_TITLE = 'Supplier Ledger';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
require_once __DIR__ . '/../../includes/party.php';   // also a customer: one account
require_once __DIR__ . '/../../includes/party_files.php';
require_once __DIR__ . '/../../includes/payment_files.php';   // photos with a payment (signed receipt, G-Pay screenshot …)

$id = (int) get('id');
party_guard('supplier', $id);
$s  = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
if (!$s) { flash('Supplier not found', 'danger'); redirect('admin/suppliers/index.php'); }
delreq_web_post('supplier', $id, 'admin/suppliers/index.php', (int) $U['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'pay') {
    need('suppliers.pay');
    $amt = num(post('amount'));
    $in = post('direction') === 'in';   // money the supplier paid us (refund / for goods they took)
    if ($amt > 0) {
        $pid = $in ? 0 : (int) post('purchase_id');
        $payId = insert('supplier_payments', [
            'supplier_id' => $id, 'purchase_id' => $pid ?: null, 'amount' => $in ? -$amt : $amt,
            'mode' => post('mode') ?: 'Cash', 'paid_on' => post('paid_on') ?: today(),
            'note' => trim(post('note')) ?: null, 'created_by' => $U['id'],
        ]);
        if ($pid) q("UPDATE purchases SET paid_amount = paid_amount + ? WHERE id = ?", [$amt, $pid]);
        try { pay_account_after('supplier_payments', (int) $payId, (string) (post('mode') ?: 'Cash'), pay_account_input('post'), (int) $U['id']); }
        catch (PDOException $ex) { throw $ex; } catch (RuntimeException $ex) { flash('Payment saved, but not its account: ' . e($ex->getMessage()), 'warning'); }
        payment_files_from_form('supplier', (int) $payId, (int) $U['id']);
        flash(($in ? 'Received ' . inr($amt) . ' from the supplier.' : 'Payment of ' . inr($amt) . ' recorded.')
            . ' <a class="fw-semibold" target="_blank" href="' . url('admin/suppliers/receipt.php?id=' . (int) $payId) . '"><i class="bi bi-receipt"></i> Print / send the receipt</a>');
    }
    redirect('admin/suppliers/view.php?id=' . $id);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'edit_payment') {   // ✎ on a payment already entered
    require_once APP_ROOT . '/includes/payment_edit.php';
    if (!payments_can_edit()) flash('Your role may not change payments. Ask the admin.', 'danger');
    elseif (!one("SELECT id FROM supplier_payments WHERE id = ? AND supplier_id = ?", [(int) post('payment_id'), $id])) flash('Payment not found.', 'danger');
    else {
        try {
            supplier_payment_update((int) post('payment_id'), ['amount' => post('amount'), 'mode' => post('mode'), 'paid_on' => post('paid_on'), 'note' => post('note'), 'purchase_id' => post('bill_id'), 'acc' => pay_account_input('post')]);
            flash('Payment changed.');
        } catch (PDOException $ex) { throw $ex; } catch (RuntimeException $ex) { flash(e($ex->getMessage()), 'danger'); }
    }
    redirect('admin/suppliers/view.php?id=' . $id . '&tab=' . (get('tab') === 'payments' ? 'payments' : 'statement'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'del_pay') {
    need('payments.delete');
    $p = one("SELECT * FROM supplier_payments WHERE id = ? AND supplier_id = ?", [(int) post('pid'), $id]);
    if ($p) {
        if ($p['purchase_id'] && $p['amount'] > 0) q("UPDATE purchases SET paid_amount = GREATEST(0, paid_amount - ?) WHERE id = ?", [$p['amount'], $p['purchase_id']]);
        q("DELETE FROM supplier_payments WHERE id = ?", [$p['id']]);
        payment_files_drop('supplier');
        flash('Payment entry deleted.');
    }
    redirect('admin/suppliers/view.php?id=' . $id . '&tab=' . (post('back') === 'statement' ? 'statement' : 'payments'));
}

$R = date_range('all');
$L = supplier_ledger($id, $R['from'], $R['to']);
$bal = supplier_balance($id);
$payPics = payment_files_counts('supplier', $id);   // payment id => photos
$tab = in_array(get('tab'), ['statement', 'purchases', 'returns', 'goods', 'payments'], true) ? get('tab') : 'statement';
$purchases = all("SELECT p.*, (SELECT COALESCE(SUM(total),0) FROM purchase_returns r WHERE r.purchase_id = p.id) AS returned
                  FROM purchases p WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC", [$id]);
$payments  = all("SELECT sp.*, p.bill_no FROM supplier_payments sp LEFT JOIN purchases p ON p.id = sp.purchase_id WHERE sp.supplier_id = ? ORDER BY paid_on DESC, sp.id DESC", [$id]);
$returns   = all("SELECT r.*, p.bill_no FROM purchase_returns r LEFT JOIN purchases p ON p.id = r.purchase_id WHERE r.supplier_id = ? ORDER BY return_date DESC, r.id DESC", [$id]);
$goods     = all("SELECT * FROM supplier_goods WHERE supplier_id = ? ORDER BY entry_date DESC, id DESC", [$id]);
$openP = array_filter($purchases, fn($p) => $p['paid_amount'] + $p['returned'] + 0.01 < $p['total']);
require_once __DIR__ . '/../../includes/payment_edit.php';
$payById = array_column($payments, null, 'id');
$payEdit = function (int $pid) use ($payById): string {   // ✎; one paid with the purchase entry: edit the purchase instead
    $p = $payById[$pid] ?? null;
    if (!$p || !payments_can_edit() || supplier_payment_locked($p) !== '') return '';
    return ' ' . ua_pay_edit_btn(['what' => 'pay', 'id' => $pid, 'amount' => abs(round((float) $p['amount'], 2)), 'out' => (float) $p['amount'] < 0, 'dir' => (float) $p['amount'] < 0 ? 'in' : 'out', 'acc' => pay_account_of('supplier_payments', $p), 'mode' => $p['mode'], 'date' => $p['paid_on'], 'note' => $p['note'],
                                  'bill' => (int) $p['purchase_id'], 'bill_no' => $p['bill_no'], 'sub' => $p['bill_no'] ? 'Bill ' . $p['bill_no'] : '']);
};
$sum = fn($rows, $k) => array_sum(array_column($rows, $k));
$paidOut = array_sum(array_filter(array_column($payments, 'amount'), fn($a) => $a > 0));
$paidIn = -array_sum(array_filter(array_column($payments, 'amount'), fn($a) => $a < 0));
$qs = 'id=' . $id . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to']);
?>
<?= delreq_banner('supplier', $id) ?><?= delreq_hidden_strip('supplier', $s) ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><?= e($s['name']) ?> <span class="text-muted fs-6"><?= e(supplier_phones($s)) ?><?= $s['gstin'] ? ' · ' . e($s['gstin']) : '' ?></span></h4>
  <a class="btn btn-outline-primary d-none d-sm-inline-block" href="<?= url('admin/suppliers/index.php') ?>">All suppliers</a>
</div>
<?php
$remUrl = url('admin/reminders/index.php?tab=todo&kind=payment&party=s:' . $id . ($bal > 0.5 ? '&amount=' . round($bal, 2) : '') . '#taskForm');
$editUrl = url('admin/suppliers/edit.php?id=' . $id); $canPay = can('suppliers.pay');
?>
<div class="ua-party mb-3">
  <div class="ua-hero <?= $bal > 0.5 ? 'due' : 'good' ?> d-flex flex-column justify-content-center">
    <div class="lab"><?= $bal > 0.5 ? 'To pay' : ($bal < -0.5 ? 'Supplier owes us' : 'Balance') ?></div>
    <div class="val" data-ua-count="<?= round(abs($bal), 2) ?>" data-fmt="money"><?= inr(abs($bal)) ?></div>
    <div class="sub"><?= count($openP) ?> unpaid purchase<?= count($openP) === 1 ? '' : 's' ?><?= $purchases ? ' · last ' . date_ago($purchases[0]['bill_date']) : '' ?></div>
  </div>
  <div class="card mb-0"><div class="card-body">
    <?= ua_rounds([
        $s['phone'] ? ['bi-telephone', 'Call', 'green', 'tel:' . preg_replace('/[^+0-9]/', '', $s['phone'])] : null,
        $s['phone'] ? ['bi-whatsapp', 'WhatsApp', 'teal', wa_link($s['phone'], ''), 'target="_blank" rel="noopener"'] : null,
        can('reminders.send') ? ['bi-alarm', 'Due date', 'rose', $remUrl] : null,
        can('reminders.send') ? ['bi-card-heading', 'Cheque', 'orange', url('admin/reminders/index.php?tab=todo&kind=cheque&party=s:' . $id . '#taskForm')] : null,
        can('suppliers.edit') ? ['bi-pencil', 'Edit', 'violet', $editUrl] : null,
    ], 'ua-prow') ?>
    <div class="ua-main"><?php if ($canPay): ?><button type="button" class="btn btn-success" data-ua-open="#paySheet"><i class="bi bi-cash-coin"></i> Pay</button><?php endif; ?>
      <?php if (can('purchases.create')): ?><a class="btn btn-primary" href="<?= url('admin/purchases/edit.php?supplier_id=' . $id) ?>"><i class="bi bi-truck"></i> Purchase</a><?php endif; ?><?= ua_plus('supPlus') ?></div>
  </div></div>
</div>
<?= $canPay ? ua_form_sheet('paySheet', $s['name'], '#payCard') : '' ?>
<?= ua_pay_edit_sheet(array_column(array_map(fn($p) => [(int) $p['id'], ($p['bill_no'] ?: '#' . $p['id']) . ' · ' . date('d-M-Y', strtotime($p['bill_date']))], $openP), 1, 0)) ?>
<?= ua_sheet('supPlus', $s['name'], [
    ['Account', [
        ['bi-file-earmark-pdf', 'Statement PDF', 'red', url('admin/suppliers/statement_pdf.php?' . $qs), 'target="_blank"'],
        ['bi-receipt', 'Statement slip', 'teal', url('admin/suppliers/statement_slip.php?' . ($R['from'] || $R['to'] ? $qs : 'id=' . $id)), 'target="_blank"'],
        can('reminders.send') ? ['bi-alarm', 'Due date', 'rose', $remUrl] : null,
    ]],
    ['Goods', [
        can('purchases.return') ? ['bi-arrow-return-left', 'Return goods', 'orange', url('admin/purchases/return.php?supplier_id=' . $id)] : null,
        can('suppliers.goods') ? ['bi-box-arrow-right', 'Goods taken by supplier', 'green', url('admin/suppliers/goods.php?supplier_id=' . $id)] : null,
        can('purchases.orders') ? ['bi-clipboard-check', 'Purchase order', 'blue', url('admin/purchases/order.php?supplier_id=' . $id)] : null,
    ]],
    ['Supplier', [can('suppliers.edit') ? ['bi-pencil', 'Edit', 'violet', $editUrl] : null,
        serials_imei() && can('suppliers.view') ? ['bi-upc-scan', 'Barcode label', 'teal', url('admin/party/label.php?kind=supplier&id=' . $id)] : null,   // mobile phone shops
        delreq_round('supplier')]],
]) ?>
<?= delreq_web_sheet('supplier', $id) ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-md"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">Purchased</div><div class="stat-value"><?= inr($sum($purchases, 'total')) ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">Paid</div><div class="stat-value"><?= inr($paidOut) ?></div>
    <?php if ($paidIn > 0): ?><div class="small text-muted">received back <?= inr($paidIn) ?></div><?php endif; ?></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">Returned</div><div class="stat-value"><?= inr($sum($returns, 'total')) ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card stat-card mb-0"><div class="card-body"><div class="stat-label">Goods they took</div><div class="stat-value"><?= inr($sum($goods, 'total')) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-8">
    <ul class="nav nav-tabs mb-0">
      <?php foreach (['statement' => ['Statement', 'bi-journal-text'], 'purchases' => ['Purchases', 'bi-truck'], 'returns' => ['Returns', 'bi-arrow-return-left'],
                      'goods' => ['Goods taken', 'bi-box-arrow-right'], 'payments' => ['Payments', 'bi-cash']] as $k => [$l, $ic]): ?>
        <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="<?= url('admin/suppliers/view.php?' . $qs . '&tab=' . $k) ?>"><i class="bi <?= $ic ?>"></i> <?= $l ?></a></li>
      <?php endforeach; ?>
    </ul>
    <div class="card" style="border-top-left-radius:0">
    <?php if ($tab === 'statement'): ?>
      <div class="card-body py-2 border-bottom"><form class="row g-2 align-items-end fitbar">
        <input type="hidden" name="id" value="<?= $id ?>">
        <?= date_range_field($R, 'Period') ?>
        <div class="col-auto"><button class="btn btn-primary">Go</button></div>
        <div class="col-auto ms-auto tools">
          <?php if (can('suppliers.statement')): ?>
          <a class="btn btn-outline-danger" target="_blank" href="<?= url('admin/suppliers/statement_pdf.php?' . $qs) ?>" title="Statement PDF"><i class="bi bi-file-earmark-pdf"></i> <span class="bl">Statement PDF</span></a>
          <a class="btn btn-outline-secondary" href="<?= url('admin/suppliers/statement_pdf.php?' . $qs . '&dl=1') ?>" title="Download"><i class="bi bi-download"></i></a>
          <a class="btn btn-outline-primary" target="_blank" href="<?= url('admin/suppliers/statement_slip.php?' . ($R['from'] || $R['to'] ? $qs : 'id=' . $id)) ?>" title="Receipt-size statement to print or send (this month unless dates are chosen)"><i class="bi bi-receipt"></i> <span class="bl">Statement slip</span></a>
          <?php endif; ?>
        </div>
      </form></div>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager>
        <thead><tr><th>Date</th><th>Particulars</th><th>Ref.</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th><th class="no-sort no-export text-nowrap">Action</th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($L['rows']) as $r):   /* newest first; the balance column is the balance after each entry */
              $link = ['purchase' => 'admin/purchases/view.php?id=', 'return' => 'admin/purchases/return.php?id='][$r['type']] ?? null; ?>
          <tr>
            <td class="text-nowrap" data-sort="<?= e($r['date']) ?>"><?= date_ago($r['date']) ?></td>
            <td class="small"<?= !empty($r['full']) && str_contains($r['particulars'], ' more') ? ' title="' . e($r['full']) . '"' : '' ?>><?= e($r['particulars']) ?></td>
            <td class="small text-nowrap"><?= $link ? '<a href="' . url($link . $r['id']) . '">' . e($r['ref']) . '</a>'
              : ($r['type'] === 'goods' ? '<a href="' . e(url('admin/suppliers/goods_pdf.php?id=' . $r['id'])) . '" target="_blank" title="Goods note PDF">' . e($r['ref']) . '</a>' : e($r['ref'])) ?></td>
            <td class="num"><?= $r['debit'] ? money($r['debit']) : '' ?></td>
            <td class="num"><?= $r['credit'] ? money($r['credit']) : '' ?></td>
            <td class="num text-nowrap"><?= crdr($r['balance']) ?></td>
            <td class="text-end text-nowrap"><?= $r['type'] === 'payment' ? payment_files_button('supplier', (int) $r['id'], $payPics[(int) $r['id']] ?? 0) . ' ' : '' ?><?= supplier_row_actions($r['type'], (int) $r['id'], $r['type'] === 'payment' ? $payEdit((int) $r['id']) : '') ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$L['rows']): ?><tr><td colspan="7" class="text-center text-muted py-3">No entries in this period</td></tr><?php endif; ?>
        </tbody>
        <tfoot>
          <tr class="ledger-open"><td colspan="3"><i class="bi bi-flag"></i> Opening balance<?= $L['from'] ? ' · ' . date('d-M-Y', strtotime($L['from'])) : '' ?></td><td></td><td></td><td class="num fw-semibold"><?= crdr($L['opening']) ?></td><td></td></tr>
          <tr class="fw-bold"><td colspan="3">Total / closing balance</td><td class="num"><?= money($L['debit']) ?></td><td class="num"><?= money($L['credit']) ?></td><td class="num"><?= crdr($L['closing']) ?></td><td></td></tr>
        </tfoot>
      </table></div>
      <div class="card-body py-2 small text-muted">Newest entry first. Credit = purchases (we owe more) · Debit = payments, returns and goods the supplier took (we owe less). <strong>Cr</strong> balance = we owe the supplier, <strong>Dr</strong> = the supplier owes us.</div>

    <?php elseif ($tab === 'purchases'): ?>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager><thead><tr><th>Bill</th><th>Date</th><th class="num">Total</th><th class="num">Returned</th><th class="num">Paid</th><th class="num">Due</th><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php foreach ($purchases as $p): $due = $p['total'] - $p['paid_amount'] - $p['returned']; ?>
        <tr><td><a href="<?= url('admin/purchases/view.php?id=' . $p['id']) ?>"><?= e($p['bill_no'] ?: '#' . $p['id']) ?></a></td>
        <td data-sort="<?= e($p['bill_date']) ?>"><?= date_ago($p['bill_date']) ?></td>
        <td class="num"><?= money($p['total']) ?></td><td class="num"><?= $p['returned'] > 0 ? money($p['returned']) : '' ?></td><td class="num"><?= money($p['paid_amount']) ?></td>
        <td class="num <?= $due > 0.5 ? 'text-danger' : '' ?>"><?= money($due) ?></td>
        <td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= url('admin/purchases/receipt.php?id=' . $p['id']) ?>" title="Bill slip to print / send"><i class="bi bi-receipt"></i></a>
          <?php if (can('purchases.return')): ?><a class="btn btn-sm btn-outline-danger" href="<?= url('admin/purchases/return.php?purchase_id=' . $p['id']) ?>" title="Return goods from this bill"><i class="bi bi-arrow-return-left"></i></a><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$purchases): ?><tr><td colspan="7" class="text-muted text-center py-3">No purchases</td></tr><?php endif; ?>
      </tbody></table></div>

    <?php elseif ($tab === 'returns'): ?>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager><thead><tr><th>Date</th><th>Return No.</th><th>Bill</th><th><?= biz('items') ?></th><th>Reason</th><th class="num">Amount</th></tr></thead><tbody>
      <?php foreach ($returns as $r): ?>
        <tr><td data-sort="<?= e($r['return_date']) ?>"><?= date_ago($r['return_date']) ?></td>
        <td><a href="<?= url('admin/purchases/return.php?id=' . $r['id']) ?>"><?= e($r['return_no']) ?></a></td>
        <td><?= $r['purchase_id'] ? '<a href="' . url('admin/purchases/view.php?id=' . $r['purchase_id']) . '">' . e($r['bill_no'] ?: '#' . $r['purchase_id']) . '</a>' : '—' ?></td>
        <?php $rl = all("SELECT description, qty FROM purchase_return_items WHERE return_id = ?", [$r['id']]); ?><td class="small" title="<?= e(lines_summary($rl, 200)) ?>"><?= e(lines_summary($rl)) ?></td>
        <td class="small"><?= e($r['reason']) ?></td><td class="num"><?= money($r['total']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$returns): ?><tr><td colspan="6" class="text-muted text-center py-3">Nothing returned to this supplier</td></tr><?php endif; ?>
      </tbody></table></div>

    <?php elseif ($tab === 'goods'): ?>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager><thead><tr><th>Date</th><th>Entry</th><th><?= biz('items') ?> taken</th><th class="num">Amount</th><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php foreach ($goods as $g): $gl = all("SELECT description, qty, rate FROM supplier_goods_items WHERE goods_id = ? ORDER BY id", [$g['id']]); ?>
        <tr><td data-sort="<?= e($g['entry_date']) ?>"><?= date_ago($g['entry_date']) ?></td><td><?= e($g['entry_no']) ?></td>
        <td class="small"><?php foreach ($gl as $l): ?><div><?= e($l['description']) ?> <strong>× <?= qty_fmt($l['qty']) ?></strong> <span class="text-muted">@ <?= money($l['rate']) ?></span></div><?php endforeach; ?>
          <?= $g['note'] ? '<div class="text-muted">' . e($g['note']) . '</div>' : '' ?></td>
        <td class="num"><?= money($g['total']) ?></td>
        <td class="text-end text-nowrap">
          <a class="btn btn-sm btn-icon btn-outline-secondary" target="_blank" href="<?= url('admin/suppliers/goods_pdf.php?id=' . $g['id']) ?>" title="Goods note PDF"><i class="bi bi-file-earmark-pdf"></i></a>
          <a class="btn btn-sm btn-icon btn-outline-secondary" href="<?= url('admin/suppliers/goods_pdf.php?id=' . $g['id'] . '&dl=1') ?>" title="Download PDF"><i class="bi bi-download"></i></a>
          <?php if (can('suppliers.goods')): ?><form method="post" class="d-inline" action="<?= url('admin/suppliers/goods.php') ?>" onsubmit="return confirm('Delete <?= e($g['entry_no']) ?>? The goods come back into stock.')">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $g['id'] ?>">
          <button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$goods): ?><tr><td colspan="5" class="text-muted text-center py-3">The supplier has not taken any goods from us</td></tr><?php endif; ?>
      </tbody></table></div>

    <?php else: ?>
      <div class="table-responsive"><table class="table table-sm mb-0" data-pager><thead><tr><th>Date</th><th class="num">Amount</th><th>Mode</th><th>Against</th><th>Note</th><th class="no-sort text-nowrap">Action</th></tr></thead><tbody>
      <?php $spayAsk = delreq_pending_ids('spay'); foreach ($payments as $p): ?>
        <tr><td data-sort="<?= e($p['paid_on']) ?>"><?= date_ago($p['paid_on']) ?><?= isset($spayAsk[(int) $p['id']]) ? delreq_badge() : '' ?></td>
        <td class="num <?= $p['amount'] < 0 ? 'text-success' : '' ?>"><?= $p['amount'] < 0 ? 'Received ' . money(-$p['amount']) : money($p['amount']) ?></td>
        <td><?= e($p['mode']) ?></td><td><?= $p['purchase_id'] ? 'Bill ' . e($p['bill_no'] ?: '#' . $p['purchase_id']) : '—' ?></td><td class="small"><?= e($p['note']) ?></td>
        <td class="text-end text-nowrap"><?= payment_files_button('supplier', (int) $p['id'], $payPics[(int) $p['id']] ?? 0) ?> <a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= url('admin/suppliers/receipt.php?id=' . (int) $p['id']) ?>" title="Receipt: old balance, paid, balance now"><i class="bi bi-receipt"></i></a>
          <?= $payEdit((int) $p['id']) ?> <?php if (can('payments.delete')): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this payment entry?')"><?= csrf_field() ?>
          <input type="hidden" name="action" value="del_pay"><input type="hidden" name="pid" value="<?= $p['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-danger"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$payments): ?><tr><td colspan="6" class="text-muted text-center py-3">No payments</td></tr><?php endif; ?>
      </tbody></table></div>
    <?php endif; ?>
    </div>
  </div>
  <div class="col-xl-4">
    <?php if (can('suppliers.pay')): ?>
    <div class="card"><div class="card-header">Payment</div><div class="card-body" id="payCard">
      <form method="post" class="row g-2" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="pay">
        <div class="col-12"><div class="btn-group btn-group-sm w-100" role="group">
          <input type="radio" class="btn-check" name="direction" id="dirOut" value="out" checked><label class="btn btn-outline-primary" for="dirOut"><i class="bi bi-arrow-up-right"></i> Paid to supplier</label>
          <input type="radio" class="btn-check" name="direction" id="dirIn" value="in"><label class="btn btn-outline-success" for="dirIn"><i class="bi bi-arrow-down-left"></i> Received from supplier</label>
        </div></div>
        <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" inputmode="decimal" value="<?= $bal > 0.5 ? round($bal, 2) : '' ?>" required></div>
        <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="paid_on" value="<?= today() ?>"></div>
        <div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode">
          <option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Cheque</option></select></div>
        <div class="col-6" id="againstWrap"><label class="form-label">Against bill</label><select class="form-select js-search" name="purchase_id">
          <option value="">On account</option>
          <?php foreach ($openP as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['bill_no'] ?: '#' . $p['id']) ?> (<?= money($p['total'] - $p['paid_amount'] - $p['returned']) ?> due)</option><?php endforeach; ?>
        </select></div>
        <div class="col-12"><?= pay_account_html('out', ['cheque' => true]) ?></div>
        <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note"></div>
        <?php if (payment_files_ready()): ?><div class="col-12"><?= payment_files_input_html() ?></div><?php endif; ?>
        <div class="col-12"><button class="btn btn-success w-100"><i class="bi bi-cash"></i> Save</button></div>
      </form>
      <p class="small text-muted mt-2 mb-0"><em>Received from supplier</em> = the supplier paid you (refund, or for goods they took).</p>
    </div></div>
    <?php endif; ?>
    <div class="mt-3"><?= party_card_html('supplier', $id) ?></div>
    <div class="card mt-3"><div class="card-body small">
      <div class="fw-semibold mb-1">Supplier details</div>
      <?= !empty($s['legal_name']) && $s['legal_name'] !== $s['name'] ? 'Legal name: ' . e($s['legal_name']) . '<br>' : '' ?>
      <?= $s['address'] ? nl2br(e($s['address'])) . '<br>' : '' ?>
      <?= supplier_phones($s) !== '' ? 'Ph: ' . e(supplier_phones($s)) . '<br>' : '' ?>
      <?= $s['gstin'] ? 'GSTIN: ' . e($s['gstin']) . '<br>' : '' ?>
      Opening balance: <?= inr($s['opening_balance']) ?>
      <?php $oldRecs = party_files('supplier', $id); if ($oldRecs): ?><div class="mt-2"><div class="text-muted mb-1"><i class="bi bi-images"></i> Old records · <?= count($oldRecs) ?> file<?= count($oldRecs) > 1 ? 's' : '' ?></div><?= party_files_thumbs_html($oldRecs) ?></div>
      <?php elseif ((float) $s['opening_balance'] != 0 && can('suppliers.edit')): ?><br><a href="<?= url('admin/suppliers/edit.php?id=' . $id) ?>"><i class="bi bi-camera"></i> Add photo / PDF of old records</a><?php endif; ?>
      <?php $prods = (int) scalar("SELECT COUNT(*) FROM items WHERE supplier_id = ?", [$id]);
      if ($prods && can('reports.stock')): ?><br><a href="<?= url('admin/stock/report.php?tab=reorder&supplier_id=' . $id) ?>"><?= $prods ?> <?= strtolower(biz('items')) ?> from this supplier — reorder list</a><?php endif; ?>
    </div></div>
  </div>
</div>
<script>
(() => { const w = document.getElementById('againstWrap');
  document.querySelectorAll('[name=direction]').forEach(r => r.addEventListener('change', () => w.classList.toggle('d-none', document.getElementById('dirIn').checked))); })();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
