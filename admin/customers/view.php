<?php
$PAGE_TITLE = 'Customer Ledger';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/customer_ledger.php';
require_once __DIR__ . '/../../includes/wa_messages.php';   // what is in the due reminder message
require_once __DIR__ . '/../../includes/party.php';   // also a supplier: one account
require_once __DIR__ . '/../../includes/vehicles.php';
require_once __DIR__ . '/../../includes/party_files.php';
require_once __DIR__ . '/../../includes/payment_files.php';   // photos with a payment (signed receipt, G-Pay screenshot …)
require_once __DIR__ . '/../../includes/upi.php';   // pay QR on the due reminder picture

$id = (int) get('id');
party_guard('customer', $id);
$c  = one("SELECT * FROM customers WHERE id = ?", [$id]);
if (!$c) { flash('Customer not found', 'danger'); redirect('admin/customers/index.php'); }
delreq_web_post('customer', $id, 'admin/customers/index.php', (int) $U['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'collect') {
        $amt = num(post('amount'));
        $out = post('direction') === 'out';   // money paid TO the customer (e.g. for goods bought from them) = negative payment
        need($out ? 'payments.pay' : 'payments.receive');
        if ($amt > 0) {
            $invId = $out ? null : ((int) post('invoice_id') ?: null);
            $paidOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('paid_on')) && strtotime(post('paid_on')) ? post('paid_on') : today();
            $paidAt = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) post('paid_time')) ? post('paid_time') . ':00' : date('H:i:s');
            $payId = customer_payment_receive($id, $out ? -$amt : $amt, (string) (post('mode') ?: 'Cash'), $paidOn, $invId, (string) post('note'), (int) $U['id'], $paidAt);
            try { pay_account_after('customer_payments', (int) $payId, (string) (post('mode') ?: 'Cash'), pay_account_input('post'), (int) $U['id']); }
            catch (PDOException $ex) { throw $ex; } catch (RuntimeException $ex) { flash('Payment saved, but not its account: ' . e($ex->getMessage()), 'warning'); }
            payment_files_from_form('customer', (int) $payId, (int) $U['id']);
            flash(($out ? 'Payment of ' . inr($amt) . ' to the customer' : 'Payment of ' . inr($amt)) . ' recorded. <a class="fw-semibold" target="_blank" href="' . url('admin/customers/receipt.php?id=' . (int) $payId) . '"><i class="bi bi-receipt"></i> Print / send the receipt</a>');
        }
    } elseif (in_array(post('action'), ['edit_payment', 'edit_bill_paid'], true)) {   // ✎ on money already collected
        require_once APP_ROOT . '/includes/payment_edit.php';
        if (!payments_can_edit()) { flash('Your role may not change payments. Ask the admin.', 'danger'); redirect('admin/customers/view.php?id=' . $id); }
        $pid = (int) post('payment_id'); $isBill = post('action') === 'edit_bill_paid';
        if (!one('SELECT id FROM ' . ($isBill ? 'invoices' : 'customer_payments') . ' WHERE id = ? AND customer_id = ?', [$pid, $id])) { flash('Payment not found.', 'danger'); redirect('admin/customers/view.php?id=' . $id); }
        $d = ['amount' => post('amount'), 'mode' => post('mode'), 'paid_on' => post('paid_on'), 'note' => post('note'), 'invoice_id' => post('bill_id'), 'for' => post('for'), 'acc' => pay_account_input('post')];
        try {
            if ($isBill) flash(e(bill_paid_update($pid, $d, (int) $U['id'])));
            else { customer_payment_update($pid, $d); flash('Payment changed.'); }
        } catch (PDOException $ex) { throw $ex; } catch (RuntimeException $ex) { flash(e($ex->getMessage()), 'danger'); }
    } elseif (post('action') === 'delete_payment') {
        need('payments.delete');
        $p = one("SELECT * FROM customer_payments WHERE id = ? AND customer_id = ?", [(int) post('payment_id'), $id]);
        require_once APP_ROOT . '/includes/credit_notes.php';
        if ($p && credit_notes_ready() && ($cnNo = scalar("SELECT note_no FROM credit_notes WHERE refund_payment_id = ?", [$p['id']]))) {
            flash('This is the refund of sales return ' . e($cnNo) . ' — delete that credit note instead.', 'warning');
            $p = null;
        }
        if ($p) {
            q("DELETE FROM customer_payments WHERE id = ?", [$p['id']]);
            payment_files_drop('customer');
            if ($p['invoice_id']) {
                refresh_invoice_status((int) $p['invoice_id']);
                q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$p['invoice_id']]);   // saved bill PDF is rebuilt with the new due
            }
            flash(((float) $p['amount'] < 0 ? 'Payment to customer' : 'Received amount') . ' of ' . inr(abs((float) $p['amount'])) . ' dated '
                  . date('d-M-Y', strtotime($p['paid_on'])) . ' deleted.', 'warning');
        }
    } elseif (post('action') === 'delete_goods') {
        need('goods.delete');
        try {
            $g = delete_customer_goods((int) post('goods_id'));
            flash('Goods entry ' . e($g['entry_no']) . ' deleted — its items were taken back out of stock.', 'warning');
        } catch (Throwable $e) {
            flash(e($e->getMessage()), 'danger');
        }
    } elseif (post('action') === 'reminder') {
        need('reminders.send');
        insert('service_reminders', [
            'customer_id'  => $id,
            'service_type' => post('service_type') ?: 'general',
            'vehicle_no'   => post('vehicle_no') ?: $c['vehicle_no'],
            'last_service_date' => post('last_service_date') ?: null,
            'due_date'     => post('due_date') ?: today(),
            'note'         => trim(post('note')) ?: null,
            'created_by'   => $U['id'],
        ]);
        flash('Service reminder added.');
    }
    redirect('admin/customers/view.php?id=' . $id . (isset($_GET['from']) || isset($_GET['to']) ? '&from=' . urlencode((string) get('from')) . '&to=' . urlencode((string) get('to')) : ''));
}

$R = date_range('all');
$L = customer_ledger($id, $R['from'], $R['to']);
$rq = 'id=' . $id . '&from=' . urlencode($R['from']) . '&to=' . urlencode($R['to']);
$bal = customer_balance($id);
$payPics = payment_files_counts('customer', $id);   // payment id => photos
$invoices = all("SELECT * FROM invoices WHERE customer_id = ? AND invoice_date BETWEEN ? AND ? ORDER BY invoice_date DESC, id DESC", [$id, $R['sql_from'], $R['sql_to']]);
$payments = all("SELECT p.*, i.invoice_no FROM customer_payments p LEFT JOIN invoices i ON i.id = p.invoice_id
                 WHERE p.customer_id = ? AND p.paid_on BETWEEN ? AND ? ORDER BY p.paid_on DESC, p.created_at DESC, p.id DESC", [$id, $R['sql_from'], $R['sql_to']]);
$goods = all("SELECT * FROM customer_goods WHERE customer_id = ? AND entry_date BETWEEN ? AND ? ORDER BY entry_date DESC, id DESC", [$id, $R['sql_from'], $R['sql_to']]);
$goodsLines = [];
if ($goods) {
    foreach (all("SELECT * FROM customer_goods_items WHERE goods_id IN (" . implode(',', array_map(fn($g) => (int) $g['id'], $goods)) . ") ORDER BY id") as $l) {
        $goodsLines[(int) $l['goods_id']][] = $l;
    }
}
// ✎ of a payment / of what was paid at billing: '' when it can't be changed here
require_once __DIR__ . '/../../includes/payment_edit.php';
$payById = array_column($payments, null, 'id');
$payEdit = function (int $pid) use ($payById): string {
    $p = $payById[$pid] ?? null;
    if (!$p || !payments_can_edit() || customer_payment_locked($p) !== '') return '';
    return ua_pay_edit_btn(['what' => 'pay', 'id' => $pid, 'amount' => abs(round((float) $p['amount'], 2)), 'out' => (float) $p['amount'] < 0, 'dir' => (float) $p['amount'] < 0 ? 'out' : 'in', 'acc' => pay_account_of('customer_payments', $p), 'mode' => $p['mode'], 'date' => $p['paid_on'], 'note' => $p['note'],
                            'bill' => (int) $p['invoice_id'], 'bill_no' => $p['invoice_no'], 'sub' => 'RC-' . $pid . ($p['invoice_no'] ? ' · ' . $p['invoice_no'] : '')]);
};
$billPaidEdit = function (int $inv): string {
    if (!payments_can_edit() || !($b = bill_paid_info($inv)) || $b['locked']) return '';
    return ua_pay_edit_btn(['what' => 'bill', 'id' => $inv, 'amount' => $b['paid'], 'dir' => 'in', 'acc' => $b['acc'], 'mode' => $b['mode'], 'old' => $b['old'], 'sub' => $b['no'] . ' · ' . inr($b['total'])]);
};
$reminders = all("SELECT * FROM service_reminders WHERE customer_id = ? ORDER BY due_date DESC", [$id]);
$openInvoices = array_filter(bills_with_due(all("SELECT * FROM invoices WHERE customer_id = ? AND status <> 'paid' ORDER BY invoice_date DESC, id DESC", [$id])), fn($i) => $i['status'] !== 'paid');   // not the ones money on account already settled

$wa = $c['whatsapp'] ?: $c['phone'];
// WhatsApp due reminder image: day-wise timeline for the selected date range (same range as the statement + Statement PDF)
$rTo = $R['to'] ?: today();
$timeline = customer_timeline($id, $R['from'], $rTo);
$timeline['all'] = !$R['from'];   // "All dates": pending = account opening balance
$dueMsg = strtr(setting('due_msg', ''), ['{name}' => $c['name'], '{company}' => company_name(), '{amount}' => money(max(0, $bal)), '{phone}' => setting('company_phone', '')]);
?>
<?= delreq_banner('customer', $id) ?><?= delreq_hidden_strip('customer', $c) ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div><h4 class="mb-0"><?= e($c['name']) ?> <?= customer_type_badge($c['customer_type']) ?><?php if (!empty($c['day_bill'])): ?> <span class="badge badge-soft-warning fs-6" title="GST bills go as receipts of the DIRECT CUSTOMERS day bill">Day bill</span><?php endif; ?> <span class="text-muted fs-6"><?= e($c['phone']) ?></span></h4>
    <?php $vehicles = customer_vehicles($id); if ($vehicles): ?><div class="veh-chips"><?php foreach ($vehicles as $vh): ?><span class="veh-chip" title="<?= e($vh['model']) ?>"><i class="bi bi-<?= 'bus-front' ?>"></i> <?= e($vh['vehicle_no']) ?><?= $vh['model'] ? ' <small>' . e($vh['model']) . '</small>' : '' ?></span><?php endforeach; ?>
      <?php if (count($vehicles) > 1): ?><span class="small text-muted"><?= count($vehicles) ?> vehicles</span><?php endif; ?></div><?php endif; ?>
    <?php if (trim((string) $c['legal_name']) !== ''): ?><div class="small text-muted">Legal name: <strong><?= e($c['legal_name']) ?></strong></div>
    <?php elseif ($c['customer_type'] === 'dealer'): ?><div class="small text-danger"><i class="bi bi-exclamation-circle"></i> Legal name missing — <a href="<?= url('admin/customers/edit.php?id=' . $c['id']) ?>">add it</a> for GST bills.</div><?php endif; ?></div>
  <a class="btn btn-outline-primary d-none d-sm-inline-block" href="<?= url('admin/customers/index.php') ?>">All customers</a>
</div>
<?php
$canIn = can('payments.receive'); $canOut = can('payments.pay');
$remUrl = url('admin/reminders/index.php?tab=todo&kind=payment&party=c:' . $id . ($bal > 0.5 ? '&amount=' . round($bal, 2) : '') . '#taskForm');
$editUrl = url('admin/customers/edit.php?id=' . $id);
$lastBill = $invoices ? max(array_column($invoices, 'invoice_date')) : null;
?>
<div class="ua-party mb-3">
  <div class="ua-hero <?= $bal > 0.5 ? 'due' : 'good' ?> d-flex flex-column justify-content-center">
    <div class="lab"><?= $bal > 0.5 ? 'To collect' : ($bal < -0.5 ? 'Advance with us' : 'Balance') ?></div>
    <div class="val" data-ua-count="<?= round(abs($bal), 2) ?>" data-fmt="money"><?= inr(abs($bal)) ?></div>
    <div class="sub"><?= count($openInvoices) ?> unpaid bill<?= count($openInvoices) === 1 ? '' : 's' ?><?= $lastBill ? ' · last bill ' . date_ago($lastBill) : '' ?></div>
  </div>
  <div class="card mb-0"><div class="card-body">
    <?= ua_rounds([
        $c['phone'] ? ['bi-telephone', 'Call', 'green', 'tel:' . preg_replace('/[^+0-9]/', '', $c['phone'])] : null,
        $wa ? ['bi-whatsapp', 'WhatsApp', 'teal', wa_link($wa, ''), 'target="_blank" rel="noopener"'] : null,
        $wa ? ['bi-image', 'Reminder', 'orange', '', 'onclick="openReminder()"'] : null,
        can('reminders.send') ? ['bi-alarm', 'Due date', 'rose', $remUrl] : null,
        can('customers.edit') ? ['bi-pencil', 'Edit', 'violet', $editUrl] : null,
    ], 'ua-prow') ?>
    <div class="ua-main"><?php if ($canIn || $canOut): ?><button type="button" class="btn btn-success" data-ua-open="#paySheet"><i class="bi bi-cash-coin"></i> <?= $canIn ? 'Receive' : 'Pay' ?></button><?php endif; ?>
      <?php if ($bk = ua_bill_kinds('customer_id=' . $id)): ?><button type="button" class="btn btn-primary" data-ua-open="#billSheet"><i class="bi bi-receipt"></i> Bill</button><?php endif; ?><?= ua_plus('custPlus') ?></div>
  </div></div>
</div>
<?= $bk ? ua_sheet('billSheet', 'What do you want to make?', [['', ua_bill_buttons('customer_id=' . $id)]]) : '' ?>
<?= $canIn || $canOut ? ua_form_sheet('paySheet', $c['name'], '#payCard') : '' ?>
<?= ua_pay_edit_sheet(array_column(array_map(fn($i) => [(int) $i['id'], $i['invoice_no'] . ' · ' . date('d-M-Y', strtotime($i['invoice_date']))], $openInvoices), 1, 0)) ?>
<?= ua_sheet('custPlus', $c['name'], [
    ['Account', [
        ['bi-file-earmark-pdf', 'Statement PDF', 'red', url('admin/customers/statement_pdf.php?' . $rq), 'target="_blank"'],
        ['bi-receipt', 'Statement slip', 'teal', url('admin/customers/statement_slip.php?' . ($R['from'] || $R['to'] ? $rq : 'id=' . $id)), 'target="_blank"'],
        $wa ? ['bi-image', 'Reminder', 'orange', '', 'onclick="uaAfter(this, openReminder)"'] : null,
        can('reminders.send') ? ['bi-alarm', 'Due date', 'rose', $remUrl] : null,
    ]],
    ['Goods', [
        can('creditnotes.create') && credit_notes_ready() ? ['bi-arrow-counterclockwise', 'Sales return', 'orange', url('admin/invoices/credit_note.php?customer_id=' . $id)] : null,
        can('goods.create') ? ['bi-box-arrow-in-down', 'Goods from customer', 'green', url('admin/customers/goods.php?customer_id=' . $id)] : null,
    ]],
    ['Customer', [
        can('customers.edit') ? ['bi-pencil', 'Edit', 'violet', $editUrl] : null,
        serials_imei() ? ['bi-upc-scan', 'Barcode label', 'teal', url('admin/party/label.php?kind=customer&id=' . $id)] : null,   // mobile phone shops
        ...(service_on() && can('service.manage') ? array_map(fn($k) => $k === 'phone' ? ['bi-tools', 'Phone for service', 'blue', url('admin/service/edit.php?kind=phone&customer_id=' . $id)]
            : ['bi-shield-check', 'Warranty claim', 'teal', url('admin/service/edit.php?kind=warranty&customer_id=' . $id)], service_kinds()) : []),
        !empty($c['latitude']) && !empty($c['longitude']) ? ['bi-geo-alt', 'Open in Maps', 'green', 'https://www.google.com/maps/search/?api=1&query=' . $c['latitude'] . ',' . $c['longitude'], 'target="_blank" rel="noopener"'] : null,
        delreq_round('customer'),
    ]],
]) ?>
<?= delreq_web_sheet('customer', $id) ?>

<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end fitbar">
  <input type="hidden" name="id" value="<?= $id ?>">
  <?= date_range_field($R) ?>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col-auto ms-auto tools">
    <a class="btn btn-outline-danger" target="_blank" href="<?= url('admin/customers/statement_pdf.php?' . $rq) ?>" title="Statement PDF"><i class="bi bi-file-earmark-pdf"></i> <span class="bl">Statement PDF</span></a>
    <a class="btn btn-outline-secondary" href="<?= url('admin/customers/statement_pdf.php?' . $rq . '&dl=1') ?>" title="Download PDF"><i class="bi bi-download"></i></a>
    <a class="btn btn-outline-primary" target="_blank" href="<?= url('admin/customers/statement_slip.php?' . ($R['from'] || $R['to'] ? $rq : 'id=' . $id)) ?>" title="Receipt-size statement to print or send (this month unless dates are chosen)"><i class="bi bi-receipt"></i> <span class="bl">Statement slip</span></a>
  </div>
</form></div></div>

<div class="row g-3 mb-3">
  <div class="col-md-4"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Opening Balance<?= $R['from'] ? ' · ' . date('d-M-Y', strtotime($R['from'])) : '' ?></div><div class="stat-value"><?= inr($L['opening']) ?></div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Billed / Paid out · <?= e($R['label']) ?></div><div class="stat-value"><?= inr($L['debit']) ?></div></div></div></div>
  <div class="col-md-4"><div class="card stat-card"><div class="card-body">
    <div class="stat-label">Received (cash + goods) · <?= e($R['label']) ?></div><div class="stat-value"><?= inr($L['credit']) ?></div>
    <div class="small text-muted">Closing balance <?= inr($L['closing']) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-xl-8 col-lg-7">
    <div class="card cust-tabs">
      <div class="card-header pb-0 border-0">
        <ul class="nav nav-tabs card-header-tabs" role="tablist">
          <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabStatement" type="button" role="tab"><i class="bi bi-journal-text"></i> Statement</button></li>
          <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabBills" type="button" role="tab"><i class="bi bi-receipt"></i> Bills <span class="badge rounded-pill bg-light text-muted"><?= count($invoices) ?></span></button></li>
          <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabPayments" type="button" role="tab"><i class="bi bi-cash-coin"></i> Payments <span class="badge rounded-pill bg-light text-muted"><?= count($payments) ?></span></button></li>
          <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabGoods" type="button" role="tab"><i class="bi bi-box-arrow-in-down"></i> Goods <span class="badge rounded-pill bg-light text-muted"><?= count($goods) ?></span></button></li>
        </ul>
      </div>
      <div class="tab-content">

      <!-- statement: newest first, running balance after each entry -->
      <div class="tab-pane fade show active" id="tabStatement" role="tabpanel">
        <div class="table-responsive"><table class="table table-sm mb-0 stmt-table">
          <thead><tr><th>Date</th><th>Particulars</th><th>Ref.</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr></thead>
          <tbody>
          <?php foreach (array_reverse($L['rows']) as $r):
            $link = $r['type'] === 'goods' ? '#g' . $r['id'] : ($r['type'] === 'credit_note' ? url('admin/invoices/credit_note.php?id=' . $r['id']) : ($r['invoice_id'] ? url('admin/invoices/view.php?id=' . $r['invoice_id']) : ''));
          ?>
            <tr class="stmt-<?= e($r['type']) ?>">
              <td data-sort="<?= e($r['date']) ?>"><?= date_ago($r['date']) ?></td>
              <td class="stmt-part"><?php if ($r['type'] === 'goods'): ?><i class="bi bi-box-arrow-in-down text-success"></i> <?php elseif ($r['type'] === 'credit_note'): ?><i class="bi bi-arrow-counterclockwise text-warning"></i> <?php elseif ($r['debit'] > 0 && $r['type'] === 'payment'): ?><i class="bi bi-arrow-up-right text-danger"></i> <?php endif; ?><?= e($r['particulars']) ?><?php if ($r['type'] === 'payment' && isset($payPics[(int) $r['id']])): ?> <?= payment_files_button('customer', (int) $r['id'], $payPics[(int) $r['id']]) ?><?php endif; ?><?= $r['type'] === 'payment' ? ' ' . $payEdit((int) $r['id']) : ($r['type'] === 'paid_at_bill' ? ' ' . $billPaidEdit((int) $r['invoice_id']) : '') ?></td>
              <td><?= $link ? '<a href="' . e($link) . '"' . ($r['type'] === 'goods' ? ' data-goods-link' : '') . '>' . e($r['ref']) . '</a>' : e($r['ref']) ?></td>
              <td class="num text-danger"><?= $r['debit'] ? money($r['debit']) : '' ?></td>
              <td class="num text-success"><?= $r['credit'] ? money($r['credit']) : '' ?></td>
              <td class="num fw-semibold"><?= drcr($r['balance']) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$L['rows']): ?><tr><td colspan="6" class="text-muted text-center py-3">No transactions in this period</td></tr><?php endif; ?>
          </tbody>
          <tfoot>
            <tr class="ledger-open"><td colspan="3"><i class="bi bi-flag"></i> Opening balance<?= $R['from'] ? ' · ' . date('d-M-Y', strtotime($R['from'])) : '' ?></td><td></td><td></td><td class="num fw-semibold"><?= drcr($L['opening']) ?></td></tr>
            <tr class="fw-bold"><td colspan="3">Total &nbsp;/&nbsp; Closing balance</td><td class="num text-danger"><?= money($L['debit']) ?></td><td class="num text-success"><?= money($L['credit']) ?></td><td class="num"><?= drcr($L['closing']) ?></td></tr>
          </tfoot>
        </table></div>
        <div class="small text-muted px-3 py-2">Dr = customer owes us · Cr = we owe the customer (advance). Same entries as the Statement PDF.</div>
      </div>

      <div class="tab-pane fade" id="tabBills" role="tabpanel">
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>No.</th><th>Date</th><th class="num">Total</th><th class="num">Paid</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach (bills_with_due($invoices) as $i): ?>
          <tr>
            <td><a href="<?= url('admin/invoices/view.php?id=' . $i['id']) ?>"><?= e($i['invoice_no']) ?></a></td>
            <td><?= date_ago($i['invoice_date']) ?></td>
            <td class="num"><?= money($i['total']) ?></td>
            <td class="num"><?= money(invoice_paid_total((int) $i['id']) + $i['on_account']) ?></td>
            <td><span class="badge badge-soft-<?= $i['status'] === 'paid' ? 'success' : ($i['status'] === 'partial' ? 'warning' : 'danger') ?>"><?= $i['status'] ?></span></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$invoices): ?><tr><td colspan="5" class="text-muted text-center py-3">No bills</td></tr><?php endif; ?>
        </tbody>
      </table></div>
      </div>

      <div class="tab-pane fade" id="tabPayments" role="tabpanel">
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Date</th><th>Type</th><th class="num">Amount</th><th>Mode</th><th>Against</th><th>Note</th><?php if (can('payments.delete') || payments_can_edit()): ?><th class="no-sort text-nowrap">Action</th><?php endif; ?></tr></thead>
        <tbody>
        <?php $cpayAsk = delreq_pending_ids('cpay'); foreach ($payments as $p): $out = (float) $p['amount'] < 0;
              // time of day: only for payments entered here (imported credit-book rows have none)
              $pt = !$p['account_only'] && substr((string) $p['created_at'], 0, 10) === $p['paid_on'] && substr((string) $p['created_at'], 11) !== '00:00:00'
                  ? date('h:i A', strtotime($p['created_at'])) : ''; ?>
          <tr><td data-sort="<?= e($p['paid_on'] . ' ' . substr((string) $p['created_at'], 11)) ?>"><?= date_ago($p['paid_on']) ?><?php if ($pt): ?> <small class="text-muted text-nowrap"><?= $pt ?></small><?php endif; ?></td>
          <td><?= $out ? '<span class="badge badge-soft-danger"><i class="bi bi-arrow-up-right"></i> Paid to customer</span>' : '<span class="badge badge-soft-success"><i class="bi bi-arrow-down-left"></i> Received</span>' ?>
            <a class="small ms-1 text-nowrap" target="_blank" href="<?= url('admin/customers/receipt.php?id=' . (int) $p['id']) ?>" title="Receipt: old balance, received, balance now"><i class="bi bi-receipt"></i> Receipt</a> <?= payment_files_button('customer', (int) $p['id'], $payPics[(int) $p['id']] ?? 0) ?><?= isset($cpayAsk[(int) $p['id']]) ? delreq_badge() : '' ?></td>
          <td class="num <?= $out ? 'text-danger' : '' ?>"><?= money(abs((float) $p['amount'])) ?></td>
          <td><?= e($p['mode']) ?></td>
          <td><?= $p['invoice_id'] ? '<a href="' . url('admin/invoices/view.php?id=' . $p['invoice_id']) . '">' . e($p['invoice_no'] ?: 'Bill #' . $p['invoice_id']) . '</a>' : '—' ?></td><td><?= e($p['note']) ?></td>
          <?php if (can('payments.delete') || payments_can_edit()): ?><td class="text-end text-nowrap"><?= $payEdit((int) $p['id']) ?>
            <?php if (can('payments.delete')): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this <?= $out ? 'payment to the customer' : 'received amount' ?> of ₹<?= money(abs((float) $p['amount'])) ?> dated <?= date('d-M-Y', strtotime($p['paid_on'])) ?>?\nThe customer\'s balance will change.')">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete_payment"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
              <button class="btn btn-sm btn-icon btn-outline-danger" title="Delete this receipt"><i class="bi bi-trash"></i></button>
            </form><?php endif; ?>
          </td><?php endif; ?></tr>
        <?php endforeach; ?>
        <?php if (!$payments): ?><tr><td colspan="7" class="text-muted text-center py-3">No payments</td></tr><?php endif; ?>
        </tbody>
      </table></div>
      </div>

      <div class="tab-pane fade" id="tabGoods" role="tabpanel">
        <div class="d-flex align-items-center px-3 py-2 small text-muted">
          <span class="me-auto">Goods this customer gave us — added to stock and credited to their account.</span>
          <a class="btn btn-sm btn-success" href="<?= url('admin/customers/goods.php?customer_id=' . $id) ?>"><i class="bi bi-plus-lg"></i> Add goods</a>
        </div>
        <div class="table-responsive"><table class="table table-sm mb-0">
          <thead><tr><th>Entry</th><th>Date</th><th>Items</th><th class="num">Amount</th><?php if (can('goods.edit') || can('goods.delete')): ?><th class="no-sort text-nowrap">Action</th><?php endif; ?></tr></thead>
          <tbody>
          <?php foreach ($goods as $g): ?>
            <tr id="g<?= (int) $g['id'] ?>">
              <td class="fw-semibold"><?= e($g['entry_no']) ?></td>
              <td data-sort="<?= e($g['entry_date']) ?>"><?= date_ago($g['entry_date']) ?></td>
              <td><?php foreach ($goodsLines[(int) $g['id']] ?? [] as $l): ?>
                <div><a href="<?= url('admin/items/ledger.php?id=' . $l['item_id']) ?>"><?= e($l['description']) ?></a>
                  <span class="text-muted small"><?= e($l['part_number']) ?> · <?= rtrim(rtrim(number_format((float) $l['qty'], 2, '.', ''), '0'), '.') ?> × ₹<?= money($l['rate']) ?></span></div>
              <?php endforeach; ?>
              <?php if ($g['note']): ?><div class="small text-muted"><i class="bi bi-chat-left-text"></i> <?= e($g['note']) ?></div><?php endif; ?></td>
              <td class="num text-success fw-semibold"><?= money($g['total']) ?></td>
              <?php if (can('goods.edit') || can('goods.delete')): ?><td class="text-end text-nowrap">
                <?php if (can('goods.edit')): ?><a class="btn btn-sm btn-icon btn-outline-primary" href="<?= url('admin/customers/goods.php?id=' . (int) $g['id']) ?>" title="Edit this goods entry"><i class="bi bi-pencil"></i></a><?php endif; ?>
                <?php if (can('goods.delete')): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete goods entry <?= e($g['entry_no']) ?> (₹<?= money($g['total']) ?>)?\nIts items will be taken back out of stock and the credit removed from the customer\'s account.')">
                  <?= csrf_field() ?><input type="hidden" name="action" value="delete_goods"><input type="hidden" name="goods_id" value="<?= (int) $g['id'] ?>">
                  <button class="btn btn-sm btn-icon btn-outline-danger" title="Delete this goods entry"><i class="bi bi-trash"></i></button>
                </form><?php endif; ?>
              </td><?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <?php if (!$goods): ?><tr><td colspan="5" class="text-muted text-center py-3">No goods received from this customer</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>

      </div>
    </div>
  </div>

  <div class="col-xl-4 col-lg-5">
    <?= party_card_html('customer', $id) ?>
    <div class="card mb-3">
      <div class="card-header">Payment</div>
      <div class="card-body" id="payCard">
        <?php if ($canIn || $canOut): ?>
        <form method="post" class="row g-2" id="payForm" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="action" value="collect">
          <div class="col-12">
            <div class="btn-group w-100 pay-dir" role="group" aria-label="Payment direction">
              <?php if ($canIn): ?><input type="radio" class="btn-check" name="direction" id="dirIn" value="in" checked>
              <label class="btn btn-outline-success" for="dirIn"><i class="bi bi-arrow-down-left"></i> Received from customer</label><?php endif; ?>
              <?php if ($canOut): ?><input type="radio" class="btn-check" name="direction" id="dirOut" value="out" <?= $canIn ? '' : 'checked' ?>>
              <label class="btn btn-outline-danger" for="dirOut"><i class="bi bi-arrow-up-right"></i> Paid to customer</label><?php endif; ?>
            </div>
            <div class="small text-muted mt-1 d-none" id="dirOutHint">Money we gave the customer (e.g. for goods we bought from them). It is added to what they owe.</div>
          </div>
          <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" inputmode="decimal" value="<?= $canIn && $bal > 0.5 ? round($bal, 2) : '' ?>" required></div>
          <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="paid_on" value="<?= today() ?>"></div>
          <div class="col-6"><label class="form-label">Time</label><input type="time" class="form-control" name="paid_time" id="payTime" value="<?= date('H:i') ?>"></div>
          <div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode">
            <option>Cash</option><option>UPI</option><option>Card</option><option>Bank Transfer</option><option>Cheque</option></select></div>
          <div class="col-12"><?= pay_account_html($canIn ? 'in' : 'out', ['cheque' => true]) ?></div>
          <?php if ($canIn && upi_pay_id() !== ''): ?><div class="col-12 d-none" id="payQr"><div class="border rounded-3 text-center p-3 bg-white text-dark">
            <img alt="UPI QR" style="width:200px;height:200px"><div class="fs-4 fw-bold" data-amt></div>
            <div class="small" data-vpa style="color:#555"></div><div class="small mt-1" style="color:#555">The customer scans it with Google Pay, PhonePe, Paytm or any UPI app. The amount is filled in.</div></div>
            <div class="small text-muted mt-1">Record the payment after the money reaches your account.</div></div><?php endif; ?>
          <div class="col-12" id="againstWrap"><label class="form-label">Against Bill</label><select class="form-select js-search" name="invoice_id">
            <option value="">General / On account</option>
            <?php foreach ($openInvoices as $i): ?><option value="<?= $i['id'] ?>"><?= e($i['invoice_no']) ?> (<?= money($i['due']) ?> due)</option><?php endforeach; ?>
          </select></div>
          <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note"></div>
          <?php if (payment_files_ready()): ?><div class="col-12"><?= payment_files_input_html() ?></div><?php endif; ?>
          <div class="col-12"><button class="btn btn-success w-100" id="payBtn"><i class="bi bi-cash"></i> <span>Record Payment Received</span></button></div>
        </form>
        <script>
        // mode UPI: the shop's QR with this amount in it
        let payQrT = 0, payQrN = 0;
        function payQrShow() {
          const box = document.getElementById('payQr'); if (!box) return;
          const f = document.getElementById('payForm'), amt = parseFloat(f.amount.value.replace(/,/g, '')) || 0, n = ++payQrN;
          clearTimeout(payQrT);
          if (f.mode.value !== 'UPI' || document.getElementById('dirOut')?.checked || amt < 1) return box.classList.add('d-none');
          payQrT = setTimeout(async () => {
            try {
              const r = await (await fetch(<?= json_encode(url('admin/customers/pay_qr.php') . '?id=' . $id . '&amount=') ?> + amt)).json();
              if (n !== payQrN) return;
              box.classList.toggle('d-none', !r.ok); if (!r.ok) return;
              box.querySelector('img').src = r.qr; box.querySelector('[data-vpa]').textContent = r.payee + ' · ' + r.vpa;
              box.querySelector('[data-amt]').textContent = '₹' + r.amount.toLocaleString('en-IN', { minimumFractionDigits: 2 });
            } catch (e) { if (n === payQrN) box.classList.add('d-none'); }
          }, 300);
        }
        document.querySelector('#payForm [name=mode]').addEventListener('change', payQrShow);
        document.querySelector('#payForm [name=amount]').addEventListener('input', payQrShow);
        document.querySelectorAll('#payForm [name=direction]').forEach(r => r.addEventListener('change', () => {
          const out = !!document.getElementById('dirOut')?.checked, b = document.getElementById('payBtn');
          b.className = 'btn w-100 ' + (out ? 'btn-danger' : 'btn-success');
          b.querySelector('span').textContent = out ? 'Record Payment to Customer' : 'Record Payment Received';
          document.getElementById('againstWrap').classList.toggle('d-none', out);
          document.getElementById('dirOutHint').classList.toggle('d-none', !out);
          payQrShow();
          const am = document.querySelector('#payForm [name=amount]'); if (out && am.value === am.defaultValue) am.value = ''; else if (!out && !am.value) am.value = am.defaultValue;   // the balance is what they pay us
        }));
        document.querySelector('#payForm [name=direction]:checked')?.dispatchEvent(new Event('change'));
        // time: keeps following the clock until it is changed by hand
        (() => { const t = document.getElementById('payTime'); let manual = false;
          t.addEventListener('input', () => manual = true);
          const now = () => { if (!manual) { const d = new Date(); t.value = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); } };
          setInterval(now, 30000); document.getElementById('payForm').addEventListener('submit', now); })();   // only "paid to" allowed -> set up for it
        </script>
        <?php else: ?><div class="text-muted small"><i class="bi bi-shield-lock"></i> Your role may not record payments.</div><?php endif; ?>
      </div>
    </div>

    <?php $shopPic = party_shop_photo('customer', $id); $hasGeo = customer_geo_ready() && $c['latitude'] !== null && $c['longitude'] !== null;
    if ($shopPic || $hasGeo || can('customers.edit')): ?>
    <div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><span><i class="bi bi-shop"></i> Shop</span>
      <?php if (can('customers.edit')): ?><a class="small" href="<?= url('admin/customers/edit.php?id=' . $id) ?>"><?= $shopPic || $hasGeo ? 'Change' : 'Add photo / location' ?></a><?php endif; ?></div>
      <div class="card-body py-2 d-flex gap-3 align-items-center flex-wrap">
        <?php if ($shopPic): $src = url('admin/party/file.php?id=' . $shopPic['id']); ?>
          <a href="<?= e($src) ?>" target="_blank"><img src="<?= e($src) ?>&thumb=1" alt="Shop photo" style="max-height:110px;max-width:100%;border-radius:8px;border:1px solid #ddd"></a>
        <?php endif; ?>
        <div class="small">
          <?php if ($hasGeo): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(geo_map_url($c['latitude'], $c['longitude'])) ?>" target="_blank"><i class="bi bi-geo-alt"></i> Open in Maps</a>
            <div class="text-muted mt-1"><?= e(rtrim(rtrim($c['latitude'], '0'), '.') . ', ' . rtrim(rtrim($c['longitude'], '0'), '.')) ?></div>
          <?php elseif (!$shopPic): ?><span class="text-muted">No shop photo or location yet.</span><?php endif; ?>
        </div></div></div>
    <?php endif; ?>
    <?php $oldRecs = party_files('customer', $id); if ($oldRecs || (float) $c['opening_balance'] != 0): ?>
    <div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><span><i class="bi bi-images"></i> Old records</span>
      <?php if (can('customers.edit')): ?><a class="small" href="<?= url('admin/customers/edit.php?id=' . $id) ?>"><?= $oldRecs ? 'Add / remove' : 'Add photos / PDF' ?></a><?php endif; ?></div>
      <div class="card-body py-2"><div class="small text-muted mb-1">Opening balance <?= inr($c['opening_balance']) ?><?= $oldRecs ? ' · ' . count($oldRecs) . ' file' . (count($oldRecs) > 1 ? 's' : '') : ' · no photos yet' ?></div>
        <?= party_files_thumbs_html($oldRecs) ?></div></div>
    <?php endif; ?>
    <?php if (feature_on('vehicles') || $reminders): /* vehicles & service reminders switch (Settings → Features); old ones always show */ ?>
    <div class="card">
      <div class="card-header d-flex justify-content-between"><span>Service Reminders</span></div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <tbody>
        <?php foreach ($reminders as $r):
          $msg = service_message($r, $c['name'], (string) ($r['vehicle_no'] ?: $c['vehicle_no']));
        ?>
          <tr>
            <td><span class="badge bg-secondary"><?= ucfirst($r['service_type']) ?></span> <?= e($r['vehicle_no']) ?>
              <br><small class="<?= $r['due_date'] < today() && $r['status'] === 'pending' ? 'text-danger' : 'text-muted' ?>">Due <?= date('d-M-Y', strtotime($r['due_date'])) ?> · <?= $r['status'] ?></small></td>
            <td class="text-end">
              <?php if ($wa): ?><a class="btn btn-sm btn-outline-success" target="_blank" href="<?= e(wa_link($wa, $msg)) ?>"
                 onclick="fetch(BASE_URL+'admin/reminders/mark_sent.php?id=<?= $r['id'] ?>')"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$reminders): ?><tr><td class="text-muted text-center py-3">None</td></tr><?php endif; ?>
        </tbody>
      </table></div>
      <div class="card-body">
        <?php if (can('reminders.send')): ?><form method="post" class="row g-2">
          <?= csrf_field() ?><input type="hidden" name="action" value="reminder">
          <div class="col-6"><label class="form-label">Type</label><select class="form-select" name="service_type">
            <option value="oil">Engine Oil</option><option value="battery">Battery</option><option value="tyre">Tyre</option><option value="general">General Service</option></select></div>
          <div class="col-6"><label class="form-label">Due Date</label><input type="date" class="form-control" name="due_date" value="<?= date('Y-m-d', strtotime('+3 months')) ?>" required></div>
          <div class="col-6"><label class="form-label">Vehicle</label><input class="form-control text-uppercase" name="vehicle_no" value="<?= e($c['vehicle_no']) ?>" list="custVehicles">
            <datalist id="custVehicles"><?php foreach ($vehicles as $vh): ?><option value="<?= e($vh['vehicle_no']) ?>"><?= e($vh['model']) ?></option><?php endforeach; ?></datalist></div>
          <div class="col-6"><label class="form-label">Last Service</label><input type="date" class="form-control" name="last_service_date"></div>
          <div class="col-12"><button class="btn btn-outline-primary w-100"><i class="bi bi-plus"></i> Add Reminder</button></div>
        </form><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<script>
// Goods links in the statement (and #goods after saving an entry) open the Goods tab and point at the entry.
function showGoods(hash) {
  const tab = document.querySelector('[data-bs-target="#tabGoods"]');
  if (!tab || !window.bootstrap) return;
  bootstrap.Tab.getOrCreateInstance(tab).show();
  const row = hash && hash.length > 2 ? document.querySelector(hash) : null;
  setTimeout(() => {
    (row || document.getElementById('tabGoods')).scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (row) { row.classList.add('row-flash'); setTimeout(() => row.classList.remove('row-flash'), 1800); }
  }, 180);
}
document.addEventListener('click', ev => {
  const a = ev.target.closest('[data-goods-link]');
  if (a) { ev.preventDefault(); showGoods(a.getAttribute('href')); }
});
document.addEventListener('DOMContentLoaded', () => { if (/^#(goods|g\d+)$/.test(location.hash)) showGoods(location.hash === '#goods' ? '' : location.hash); });
</script>
<?php if ($wa): ?>
<!-- WhatsApp due reminder: summary image + message -->
<div class="modal fade" id="reminderModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title"><i class="bi bi-whatsapp text-success"></i> Due reminder — <?= e($c['name']) ?></h6>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <form class="row g-2 align-items-end mb-2" method="get" action="<?= url('admin/customers/view.php') ?>#reminder">
        <input type="hidden" name="id" value="<?= $id ?>">
        <?= date_range_field($R, 'Period (statement, PDF and image)') ?>
      </form>
      <div class="d-flex align-items-center gap-2 mb-2"><span class="small text-muted"><i class="bi bi-translate"></i> Language</span>
        <?php ['main' => $rmMain, 'more' => $rmMore] = lang_pick_split(); ?>
        <div class="d-flex flex-wrap align-items-center gap-1" id="remLangPick" translate="no">
          <?php foreach ($rmMain as $lc => $ln): ?><button type="button" class="btn btn-sm btn-outline-primary" data-rem-lang="<?= e($lc) ?>"><?= e($ln) ?></button><?php endforeach; ?>
          <?php if ($rmMore): ?><select class="form-select form-select-sm js-search" id="remLangMore" style="min-width:170px" data-placeholder="<?= $rmMain ? 'Another language…' : 'Language…' ?>">
            <?php if ($rmMain): ?><option value=""></option><?php endif; ?>
            <?php foreach ($rmMore as $lc => $ln): ?><option value="<?= e($lc) ?>"><?= e($ln) ?></option><?php endforeach; ?>
          </select><?php endif; ?>
        </div></div>
      <img id="reminderImg" alt="Due reminder image" class="img-fluid border rounded w-100" style="min-height:120px">
      <label class="form-label small mt-2 mb-1" for="reminderText">Message (sent with the image)</label>
      <textarea class="form-control form-control-sm" id="reminderText" rows="7"></textarea>
      <div class="small text-muted mt-2" id="reminderHint"></div>
    </div>
    <div class="modal-footer py-2">
      <a class="btn btn-sm btn-outline-danger me-auto" target="_blank" id="remPdf" data-base="<?= e(url('admin/customers/statement_pdf.php?' . $rq)) ?>" href="<?= url('admin/customers/statement_pdf.php?' . $rq) ?>"><i class="bi bi-file-earmark-pdf"></i> Statement PDF</a>
      <button type="button" class="btn btn-sm btn-outline-secondary" onclick="downloadReminder()"><i class="bi bi-download"></i> Image</button>
      <button type="button" class="btn btn-sm btn-success" onclick="sendReminder()"><i class="bi bi-whatsapp"></i> Send on WhatsApp</button>
    </div>
  </div></div>
</div>
<script>
const REM = <?= json_encode([
    'msg' => wa_msg('statement'), 'tl' => $timeline, 'customer' => $c['name'], 'phone' => $c['whatsapp'] ?: $c['phone'],
    'company' => company_name(), 'companyPhone' => setting('company_phone', ''), 'address' => trim(preg_replace('/\s+/', ' ', (string) setting('company_address', ''))),
    'upi' => trim((string) setting('upi_id', '')), 'logo' => company_logo_url(), 'today' => today(),
    'payqr' => customer_due_upi_qr((float) $bal, 'Dues ' . mb_substr($c['name'], 0, 30)),
    'wa' => wa_link($wa, ''), 'file' => (strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $c['name']), '_')) ?: 'customer') . '_due_' . ($R['from'] ? $R['from'] . '_to_' : 'upto_') . $rTo . '.png',
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
// Language of the image, message and PDF: the shop's languages (main ones as buttons, the rest in a list — Settings → Languages)
const REM_TR = <?php
    $remKeys = ['Today', 'Yesterday', 'Ph: ', 'Account update', 'Opening balance', 'Pending amount', 'No sales or payments in this period', 'SALE', 'RECEIVED',
        ' Advance', ' Due', "Today's sales", 'Sales', 'Total sales', 'New sales', 'Received', 'Balance Due', 'Balance due', 'Advance with us', 'No balance due',
        'Pay by UPI: ', 'Scan & pay', 'Kindly pay the balance at the earliest.', 'Thank you for your business!', 'Generated on ', 'No balance due. Thank you!',
        'Up to {date}', '{from} to {to}', 'Pending before {date}', 'Sales ({days} days)', 'Dear {name},', 'Account update from {shop} ({period}):'];
    $remTr = [];
    foreach (array_keys(langs_menu()) as $rl) {
        if ($rl === 'en' || $rl === 'ta') continue;   // Tamil: REM_TA below
        foreach ($remKeys as $k) {
            preg_match('/^(\s*)(.*?)(\s*)$/su', $k, $m);
            $t = lang_doc_tr($rl, $m[2]);
            if ($t !== $m[2]) $remTr[$rl][$k] = $m[1] . $t . $m[3];
        }
    }
    echo json_encode((object) $remTr, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
let remLang = (window.SEND_LANG && window.SEND_LANG.def) || 'en';
const REM_TA = {
  'Today': 'இன்று', 'Yesterday': 'நேற்று', 'Ph: ': 'போன்: ', 'Account update': 'கணக்கு விவரம்', 'Opening balance': 'தொடக்க நிலுவை',
  'Pending amount': 'நிலுவைத் தொகை', 'No sales or payments in this period': 'இந்தக் காலத்தில் விற்பனை / வரவு இல்லை', 'SALE': 'விற்பனை',
  'RECEIVED': 'வரவு', ' Advance': ' முன்பணம்', ' Due': ' நிலுவை', "Today's sales": 'இன்றைய விற்பனை', 'Sales': 'விற்பனை',
  'Total sales': 'மொத்த விற்பனை', 'New sales': 'புதிய விற்பனை', 'Received': 'வரவு', 'Balance Due': 'செலுத்த வேண்டிய தொகை',
  'Advance with us': 'எங்களிடம் முன்பணம்', 'No balance due': 'நிலுவை இல்லை', 'Pay by UPI: ': 'UPI மூலம் செலுத்த: ', 'Scan & pay': 'ஸ்கேன் செய்து செலுத்துங்கள்',
  'Kindly pay the balance at the earliest.': 'மீதித் தொகையை விரைவில் செலுத்தவும்.', 'Thank you for your business!': 'உங்கள் வணிகத்திற்கு நன்றி!',
  'Generated on ': 'உருவாக்கிய நாள் ', 'No balance due. Thank you!': 'நிலுவை எதுவும் இல்லை. நன்றி!',
  'Balance due': 'செலுத்த வேண்டிய தொகை', 'Up to {date}': '{date} வரை', '{from} to {to}': '{from} முதல் {to} வரை',
  'Pending before {date}': '{date}க்கு முன் நிலுவை', 'Sales ({days} days)': 'விற்பனை ({days} நாட்கள்)', 'Dear {name},': 'அன்புள்ள {name},',
  'Account update from {shop} ({period}):': '{shop} — கணக்கு விவரம் ({period}):',
};
const rt = s => remLang === 'en' ? s : remLang === 'ta' ? (REM_TA[s] ?? s) : ((REM_TR[remLang] || {})[s] ?? s);
const rtv = (s, v) => rt(s).replace(/\{(\w+)\}/g, (m, k) => v[k] ?? m);   // a text with {values}
const remMoney = n => '₹' + Number(n).toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
const remDate = fmtDate;   // 25-Aug-2026
const remDayLabel = d => {
  if (d === REM.today) return rt('Today');
  const y = new Date(REM.today + 'T00:00:00Z'); y.setUTCDate(y.getUTCDate() - 1);
  if (d === y.toISOString().slice(0, 10)) return rt('Yesterday');
  const dt = new Date(d + 'T00:00:00'); return dt.toLocaleDateString(remLang === 'en' ? 'en-IN' : remLang, { weekday: 'short' }) + ', ' + fmtDate(d);
};
let remBlob = null;
// period of the image / message: one day, from – to, or the whole account ("All dates")
const remOneDay = t => t.from === t.to;
const remUpTo = d => rtv('Up to {date}', { date: remDate(d) });
const remPeriod = t => !t.from ? remUpTo(t.to) : remOneDay(t) ? (t.to === REM.today ? rt('Today') : remDate(t.to)) : rtv('{from} to {to}', { from: remDate(t.from), to: remDate(t.to) });
const remDays = t => t.from ? Math.round((new Date(t.to) - new Date(t.from)) / 864e5) + 1 : 0;
// Long periods: the image shows the latest whole days only (a canvas can't be taller than ~32,000 px);
// the earlier entries are added into the pending amount. The Statement PDF has every entry.
const REM_MAX_EVENTS = 120;
function remImageTimeline(t) {
  if (t.events.length <= REM_MAX_EVENTS) return t;
  let start = t.events.length - REM_MAX_EVENTS;
  const firstDay = t.events[start].date;
  while (start < t.events.length && t.events[start].date === firstDay && start > 0 && t.events[start - 1].date === firstDay) start++;
  if (start >= t.events.length) start = t.events.length - REM_MAX_EVENTS;   // one huge day: cut inside it
  const ev = t.events.slice(start), prev = t.events[start - 1];
  const sum = k => Math.round(ev.filter(e => e.kind === k).reduce((a, e) => a + e.amount, 0) * 100) / 100;
  return { ...t, from: ev[0].date, all: false, cut: true, opening: prev.due, events: ev, sales: sum('sale'), received: sum('received') };
}

function remMessage() {   // what is in it: Settings → WhatsApp messages → Statement
  const t = REM.tl, one = remOneDay(t), M = REM.msg, L = [], add = (k, ...x) => { if (M.p[k] !== false) L.push(...x); };
  if (!M.on) return '';
  add('greet', rtv('Dear {name},', { name: REM.customer })); add('head', rtv('Account update from {shop} ({period}):', { shop: REM.company, period: remPeriod(t) }), '');
  add('open', `${rt(t.all ? 'Opening balance' : 'Pending amount')}: ${remMoney(t.opening)}`);
  if (t.sales) add('sales', `${rt(one && t.to === REM.today ? "Today's sales" : t.all ? 'Total sales' : 'New sales')}: ${remMoney(t.sales)}`);
  if (t.received) add('recv', `${rt('Received')}: ${remMoney(t.received)}`);
  add('bal', t.balance > 0.5 ? `*${rt('Balance due')}: ${remMoney(t.balance)}*` : t.balance < -0.5 ? `${rt('Advance with us')}: ${remMoney(-t.balance)}` : rt('No balance due. Thank you!'));
  if (t.balance > 0.5) { add('ask', '', rt('Kindly pay the balance at the earliest.')); if (REM.upi) add('upi', `UPI: ${REM.upi}`); }
  add('sign', '', `— ${REM.company}${REM.companyPhone ? ', ' + REM.companyPhone : ''}`);
  if (M.foot) L.push(M.foot);
  return L.join('\n').trim();
}

function remLoadImage(src) {
  return new Promise(res => { if (!src) return res(null); const i = new Image(); i.onload = () => res(i); i.onerror = () => res(null); i.src = src; });
}

// Day-wise timeline image: pending -> each day's received (left, green) and sales (right, orange) with the running due
// -> totals -> balance due. Drawn on a tall scratch canvas, then cropped to the content height.
async function remDraw() {
  const t = remImageTimeline(REM.tl), W = 720, P = 28, FONT = 'system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "Nirmala UI", "Noto Sans Tamil", Latha, Arial, sans-serif';
  const C = { ink: '#1f2937', mute: '#6b7280', line: '#e5e7eb', brand: '#3a57e8', red: '#dc2626', redBg: '#fdecec',
              green: '#15803d', greenBg: '#e9f7ef', greenBd: '#bfe5cc', orange: '#c2410c', orangeBg: '#fff3ea', orangeBd: '#fbd5b5', bg: '#f4f6fb' };
  const logo = await remLoadImage(REM.logo);
  const maxH = 1750 + t.events.length * 150 + new Set(t.events.map(e => e.date)).size * 60;
  const SC = Math.min(2, 32000 / maxH);   // stay under the browser's canvas height limit
  const cv = document.createElement('canvas'); cv.width = W * SC; cv.height = maxH * SC;
  const g = cv.getContext('2d'); g.scale(SC, SC);
  const font = (w, px) => g.font = `${w} ${px}px ${FONT}`;
  const text = (s, x, y, align = 'left', color = C.ink) => { g.fillStyle = color; g.textAlign = align; g.fillText(s, x, y); };
  const fit = (s, max) => { if (g.measureText(s).width <= max) return s; while (s.length > 1 && g.measureText(s + '…').width > max) s = s.slice(0, -1); return s + '…'; };
  const wrap = (s, max, lines = 2) => {
    const out = []; let cur = '';
    for (const w of String(s).split(/\s+/).filter(Boolean)) {
      const tryS = cur ? cur + ' ' + w : w;
      if (g.measureText(tryS).width <= max) cur = tryS; else { if (cur) out.push(cur); cur = w; }
      if (out.length === lines) break;
    }
    if (out.length < lines && cur) out.push(cur);
    if (out.length === lines && out.join(' ').length < String(s).trim().length) out[lines - 1] = fit(out[lines - 1] + '…', max);
    return out.map(l => fit(l, max));
  };
  const rrect = (x, y, w, h, r, fill, stroke) => {
    g.beginPath(); g.moveTo(x + r, y); g.arcTo(x + w, y, x + w, y + h, r); g.arcTo(x + w, y + h, x, y + h, r);
    g.arcTo(x, y + h, x, y, r); g.arcTo(x, y, x + w, y, r); g.closePath();
    if (fill) { g.fillStyle = fill; g.fill(); } if (stroke) { g.strokeStyle = stroke; g.lineWidth = 1.5; g.stroke(); }
  };

  g.fillStyle = C.bg; g.fillRect(0, 0, W, maxH);
  // header
  g.fillStyle = C.brand; g.fillRect(0, 0, W, 104);
  let hx = P;
  if (logo) { const h = 64, w = Math.min(130, logo.width * h / logo.height); rrect(P - 4, 16, w + 8, h + 8, 8, '#fff'); g.drawImage(logo, P, 20, w, h); hx = P + w + 18; }
  font('700', 26); text(fit(REM.company, W - hx - P), hx, 50, 'left', '#fff');
  font('400', 14); text(fit([REM.address, REM.companyPhone && rt('Ph: ') + REM.companyPhone].filter(Boolean).join(' · '), W - hx - P), hx, 78, 'left', '#dbe3ff');
  // customer
  let y = 104;
  g.fillStyle = '#fff'; g.fillRect(0, y, W, 70);
  font('700', 21); text(fit(REM.customer, W - 2 * P - 200), P, y + 32);
  font('400', 14); text(REM.phone ? rt('Ph: ') + REM.phone : '', P, y + 54, 'left', C.mute);
  font('600', 15); text(!t.from ? remUpTo(t.to) : remOneDay(t) ? remDate(t.to) : remDate(t.from) + ' – ' + remDate(t.to), W - P, y + 32, 'right', C.mute);
  font('400', 13); text(rt('Account update'), W - P, y + 54, 'right', C.mute);
  y += 70; g.fillStyle = C.line; g.fillRect(0, y, W, 1);
  // pending (brought forward)
  y += 18; rrect(P, y, W - 2 * P, 58, 10, '#fff', C.line);
  font('600', 18); text(t.all ? rt('Opening balance') : t.cut ? rtv('Pending before {date}', { date: remDate(t.from) }) : rt('Pending amount'), P + 18, y + 36, 'left', C.ink);
  font('800', 22); text(remMoney(t.opening), W - P - 18, y + 37, 'right', t.opening > 0.5 ? C.red : C.green);
  y += 58;

  // timeline
  const bw = 400, inner = bw - 36;
  let day = null;
  if (!t.events.length) { y += 44; font('italic 400', 16); text(rt('No sales or payments in this period'), W / 2, y, 'center', C.mute); y += 10; }
  for (const e of t.events) {
    if (e.date !== day) {
      day = e.date; y += 26;
      font('600', 14); const lbl = remDayLabel(day), lw = g.measureText(lbl).width + 30;
      rrect(W / 2 - lw / 2, y, lw, 28, 14, '#dfe3ee'); text(lbl, W / 2, y + 19, 'center', '#374151'); y += 28;
    }
    const sale = e.kind === 'sale';
    font('400', 16); const lines = e.note ? wrap(e.note, inner, 2) : [];
    const bh = 58 + lines.length * 22;
    const bx = sale ? W - P - bw : P;
    y += 16;
    rrect(bx, y, bw, bh, 12, sale ? C.orangeBg : C.greenBg, sale ? C.orangeBd : C.greenBd);
    font('800', 26); text((sale ? '↑ ' : '↓ ') + remMoney(e.amount), bx + 18, y + 38, 'left', sale ? C.orange : C.green);
    font('600', 12); text(rt(sale ? 'SALE' : 'RECEIVED'), bx + bw - 16, y + 22, 'right', sale ? C.orange : C.green);
    if (e.time) { font('400', 13); text(e.time, bx + bw - 16, y + 40, 'right', C.mute); }
    font('400', 16); lines.forEach((l, i) => text(l, bx + 18, y + 66 + i * 22, 'left', '#374151'));
    y += bh;
    font('600', 15); text(remMoney(e.due) + rt(e.due < -0.5 ? ' Advance' : ' Due'), sale ? W - P - 6 : P + 6, y + 22, sale ? 'right' : 'left', e.due > 0.5 ? C.mute : C.green);
    y += 28;
  }

  // totals
  y += 24; rrect(P, y, W - 2 * P, 110, 12, '#fff', C.line);
  const one = remOneDay(t), salesLbl = one && t.to === REM.today ? rt("Today's sales") : one ? rt('Sales') : t.all ? rt('Total sales') : rtv('Sales ({days} days)', { days: remDays(t) });
  font('500', 18); text(salesLbl, P + 18, y + 40, 'left', C.ink); font('700', 19); text('+ ' + remMoney(t.sales), W - P - 18, y + 40, 'right', C.orange);
  g.fillStyle = C.line; g.fillRect(P + 18, y + 56, W - 2 * P - 36, 1);
  font('500', 18); text(rt('Received'), P + 18, y + 88, 'left', C.ink); font('700', 19); text('− ' + remMoney(t.received), W - P - 18, y + 88, 'right', C.green);
  y += 110;
  // balance
  y += 16;
  const due = t.balance > 0.5, adv = t.balance < -0.5;
  rrect(P, y, W - 2 * P, 84, 12, due ? C.red : C.green);
  font('600', 20); text(rt(due ? 'Balance Due' : adv ? 'Advance with us' : 'No balance due'), P + 22, y + 52, 'left', '#fff');
  font('800', 34); text(remMoney(Math.abs(t.balance)), W - P - 22, y + 55, 'right', '#fff');
  y += 84;
  // scan & pay: UPI QR for the balance due (uploaded QR, or one with the amount filled in)
  const pq = due && REM.payqr && t.to === REM.today ? await remLoadImage(REM.payqr.qr) : null;
  if (pq) {
    const S = 220; y += 22;
    rrect(P, y, W - 2 * P, S + 76, 12, '#fff', C.line);
    g.drawImage(pq, (W - S) / 2, y + 14, S, S);
    font('700', 18); text(rt('Scan & pay') + (REM.payqr.uploaded ? '' : ' · ' + remMoney(REM.payqr.amount)), W / 2, y + S + 40, 'center', C.ink);
    font('400', 14); text('GPay · PhonePe · Paytm · BHIM' + (REM.payqr.upi ? ' · ' + REM.payqr.upi : ''), W / 2, y + S + 62, 'center', C.mute);
    y += S + 76;
  }
  // footer
  y += 34; font('500', 16);
  text(due ? (REM.upi && !pq ? rt('Pay by UPI: ') + REM.upi : rt('Kindly pay the balance at the earliest.')) : rt('Thank you for your business!'), W / 2, y, 'center', '#374151');
  y += 24; font('400', 12); text(rt('Generated on ') + fmtDate(new Date()) + ' ' + new Date().toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }), W / 2, y, 'center', '#9ca3af');
  y += 22;

  const out = document.createElement('canvas'); out.width = W * SC; out.height = Math.ceil(y * SC);
  out.getContext('2d').drawImage(cv, 0, 0);
  return new Promise(res => out.toBlob(res, 'image/png'));
}

async function openReminder() {
  remLangShow();
  const pdfA = document.getElementById('remPdf'); if (pdfA) pdfA.href = pdfA.dataset.base + '&lang=' + remLang;
  document.getElementById('reminderText').value = remMessage();
  document.getElementById('reminderHint').innerHTML = REM.tl.events.length > REM_MAX_EVENTS
    ? '<i class="bi bi-info-circle"></i> Long period: the image shows the latest ' + REM_MAX_EVENTS + ' entries (earlier ones are in the pending amount). Send the Statement PDF for every entry.' : '';
  bootstrap.Modal.getOrCreateInstance(document.getElementById('reminderModal')).show();
  remBlob = await remDraw();
  const img = document.getElementById('reminderImg');
  if (img.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
  img.src = URL.createObjectURL(remBlob);
}

function downloadReminder() {
  if (!remBlob) return;
  const a = document.createElement('a');
  a.href = URL.createObjectURL(remBlob); a.download = REM.file;
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 5000);
}

// Phones (secure page): share the image + text straight to WhatsApp. Otherwise: copy the image to the clipboard
// when allowed, download it, and open the customer's WhatsApp chat with the text — paste (Ctrl+V) or attach the image.
async function sendReminder() {
  if (!remBlob) remBlob = await remDraw();
  const msg = document.getElementById('reminderText').value, hint = document.getElementById('reminderHint');
  const file = new File([remBlob], REM.file, { type: 'image/png' });
  try {
    if (navigator.canShare && navigator.canShare({ files: [file] })) { await navigator.share({ files: [file], text: msg }); return; }
  } catch (e) { if (e.name === 'AbortError') return; }
  let copied = false;
  try { if (navigator.clipboard && window.ClipboardItem) { await navigator.clipboard.write([new ClipboardItem({ 'image/png': remBlob })]); copied = true; } } catch (e) {}
  downloadReminder();
  window.open(REM.wa + encodeURIComponent(msg), '_blank');
  hint.innerHTML = copied
    ? '<i class="bi bi-clipboard-check"></i> Image copied — in the WhatsApp chat press <b>Ctrl+V</b> to paste it, then send.'
    : '<i class="bi bi-paperclip"></i> Image saved to Downloads — attach it in the WhatsApp chat (📎 → Photos).';
}
// the language: main-language buttons + the searchable list of the others
function remLangShow() {
  document.querySelectorAll('[data-rem-lang]').forEach(b => b.className = 'btn btn-sm ' + (b.dataset.remLang === remLang ? 'btn-primary' : 'btn-outline-primary'));
  const sel = document.getElementById('remLangMore'); if (!sel) return;
  const v = [...sel.options].some(o => o.value === remLang) ? remLang : '';
  if (sel.tomselect) sel.tomselect.setValue(v, true); else sel.value = v;
}
const remLangSet = l => { if (!l || l === remLang) return; remLang = l; remBlob = null; openReminder(); };
document.querySelectorAll('[data-rem-lang]').forEach(b => b.addEventListener('click', () => remLangSet(b.dataset.remLang)));
document.getElementById('remLangMore')?.addEventListener('change', e => remLangSet(e.target.value));
// reopen after changing the date (wait for the footer scripts: Bootstrap)
if (location.hash === '#reminder') document.addEventListener('DOMContentLoaded', openReminder);
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
