<?php
// Cash & Bank: balances of cash in hand and every bank account, a running book per account, money entries
// (deposit, withdraw, owner's money, charges), the cheque register and the bank accounts themselves.
//   ?tab=overview | book (&acc=) | entries | cheques (&status=) | accounts
$PAGE_TITLE = 'Cash & Bank';
$NAV = 'books';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/books.php';

if (!books_ready()) {
    echo '<div class="alert alert-warning">Cash &amp; bank books need the database update (migration V037). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$tab = in_array(get('tab'), ['overview', 'book', 'entries', 'cheques', 'accounts'], true) ? get('tab') : 'overview';
$MODES = ['UPI', 'Card', 'Bank Transfer', 'Cheque'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need('books.manage');
    $act = post('action');
    $date = fn($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post($k)) ? post($k) : today();
    try {
        if ($act === 'account') {
            $id = (int) post('id');
            $row = ['name' => mb_substr(trim(post('name')), 0, 100), 'account_no' => mb_substr(trim(post('account_no')), 0, 40) ?: null,
                    'ifsc' => strtoupper(mb_substr(trim(post('ifsc')), 0, 20)) ?: null,
                    'modes' => implode(',', array_intersect((array) ($_POST['modes'] ?? []), $MODES)) ?: null,
                    'opening_balance' => num(post('opening_balance')), 'opening_date' => $date('opening_date'), 'active' => post('active', '1') === '1' ? 1 : 0];
            if ($row['name'] === '') throw new RuntimeException('Type the bank account name, e.g. "SBI current account".');
            if ($id) update('bank_accounts', $row, 'id = :id', ['id' => $id]); else $id = insert('bank_accounts', $row);
            if (post('is_default') || !scalar("SELECT 1 FROM bank_accounts WHERE is_default = 1 AND active = 1")) {
                q("UPDATE bank_accounts SET is_default = (id = ?)", [$id]);
            }
            flash('Bank account saved.');
            redirect('admin/books/index.php?tab=accounts');
        }
        if ($act === 'cash_opening') {
            save_setting('cash_opening_balance', (string) num(post('cash_opening_balance')));
            save_setting('cash_opening_date', $date('cash_opening_date'));
            flash('Cash in hand opening balance saved.');
            redirect('admin/books/index.php?tab=accounts');
        }
        if ($act === 'transfer') {
            $acc = fn($v) => $v === 'out' ? null : (int) $v;
            $f = $acc(post('from_acc')); $t = $acc(post('to_acc')); $amt = round(num(post('amount')), 2);
            if ($amt <= 0) throw new RuntimeException('Type the amount.');
            if ($f === $t) throw new RuntimeException('Choose two different places for the money.');
            insert('money_transfers', ['entry_date' => $date('entry_date'), 'from_acc' => $f, 'to_acc' => $t, 'amount' => $amt,
                                       'note' => mb_substr(trim(post('note')), 0, 255) ?: null, 'created_by' => $U['id']]);
            flash('Entry saved — ' . inr($amt) . '.');
            redirect('admin/books/index.php?tab=entries');
        }
        if ($act === 'transfer_delete') {
            q("DELETE FROM money_transfers WHERE id = ?", [(int) post('id')]);
            flash('Entry deleted.', 'warning');
            redirect('admin/books/index.php?tab=entries');
        }
        if ($act === 'cheque') {
            cheque_set_status(post('source'), (int) post('source_id'), post('status'), [
                'cheque_no' => post('cheque_no'), 'cheque_date' => post('cheque_date'), 'bank_name' => post('bank_name'),
                'bank_account_id' => post('bank_account_id'), 'note' => post('note'), 'date' => post('status_date'),
            ], (int) $U['id']);
            flash(['pending' => 'Cheque details saved.', 'cleared' => 'Cheque marked cleared — it is now in the bank book.', 'bounced' => 'Cheque marked bounced — the payment is reversed on the party\'s account.'][post('status')] ?? 'Saved.');
            redirect('admin/books/index.php?tab=cheques');
        }
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/books/index.php?tab=' . $tab); }
}

$A = book_accounts(true);
$active = array_filter($A, fn($a) => $a['active']);
$bal = book_balances();
$pending = cheque_register('pending');
$tabs = ['overview' => ['Balances', 'bi-speedometer2'], 'book' => ['Books', 'bi-journal-text'], 'entries' => ['Money entries', 'bi-arrow-left-right'],
         'cheques' => ['Cheques', 'bi-card-heading'], 'accounts' => ['Accounts', 'bi-bank2']];
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-bank2"></i> Cash &amp; Bank</h4><div class="small text-muted">Cash in hand and bank balances from your bills, payments and expenses</div></div>
  <?php if (can('books.manage')): ?><a class="btn btn-primary" href="?tab=entries#new"><i class="bi bi-plus-lg"></i> Money entry</a><?php endif; ?>
</div>
<ul class="nav nav-tabs mb-3">
  <?php foreach ($tabs as $k => [$l, $i]): ?><li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="?tab=<?= $k ?>"><i class="bi <?= $i ?>"></i> <?= $l ?><?= $k === 'cheques' && $pending ? ' <span class="badge bg-warning text-dark">' . count($pending) . '</span>' : '' ?></a></li><?php endforeach; ?>
</ul>

<?php if ($tab === 'overview'): ?>
<div class="row g-3 mb-3">
  <?php foreach ($bal as $id => $b): ?>
  <div class="col-sm-6 col-lg-4"><a class="card stat-card text-decoration-none h-100" href="?tab=book&acc=<?= $id ?>"><div class="card-body">
    <div class="stat-label"><i class="bi <?= $id === 0 ? 'bi-cash-coin' : 'bi-bank' ?>"></i> <?= e($b['name']) ?></div>
    <div class="stat-value <?= $b['balance'] < 0 ? 'text-danger' : '' ?>"><?= inr($b['balance']) ?></div>
    <div class="small text-muted"><?= e($b['sub'] ?: ($id === 0 ? 'Cash payments, expenses and refunds' : implode(', ', $b['modes']))) ?><?= $b['date'] === '' && $id >= 0 ? ' · <span class="text-warning-emphasis">set the opening balance</span>' : '' ?></div>
  </div></a></div>
  <?php endforeach; ?>
  <div class="col-sm-6 col-lg-4"><a class="card stat-card text-decoration-none h-100" href="?tab=cheques"><div class="card-body">
    <div class="stat-label"><i class="bi bi-card-heading"></i> Cheques to clear</div>
    <div class="stat-value"><?= inr(array_sum(array_map(fn($c) => $c['amount'], $pending))) ?></div>
    <div class="small text-muted"><?= count($pending) ?> cheque<?= count($pending) === 1 ? '' : 's' ?> not yet in the bank</div></div></a></div>
</div>
<?php $today = book_rows(0, today(), today()); ?>
<div class="card"><div class="card-header fw-semibold">Cash in hand today</div><div class="card-body small">
  Opening <?= inr($today['opening']) ?> · in <span class="text-success"><?= inr($today['in']) ?></span> · out <span class="text-danger"><?= inr($today['out']) ?></span> · closing <strong><?= inr($today['closing']) ?></strong>
  · <a href="?tab=book&acc=0">open the cash book →</a> · <a href="<?= url('admin/reports/daybook.php') ?>">day book →</a>
</div></div>

<?php elseif ($tab === 'book'):
  $acc = (int) get('acc', 0);
  if (!isset($A[$acc])) $acc = 0;
  $R = date_range('7d');
  $B = book_rows($acc, $R['sql_from'], $R['sql_to']); ?>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
  <input type="hidden" name="tab" value="book">
  <div class="col-auto"><label class="form-label">Account</label><select class="form-select" name="acc" onchange="this.form.submit()">
    <?php foreach ($A as $id => $a): ?><option value="<?= $id ?>" <?= $id === $acc ? 'selected' : '' ?>><?= e($a['name']) ?><?= $a['active'] ? '' : ' (closed)' ?></option><?php endforeach; ?></select></div>
  <?= date_range_field($R) ?>
  <div class="col-auto"><button class="btn btn-primary">Go</button></div>
  <div class="col text-end small">Opening <strong><?= inr($B['opening']) ?></strong> · in <span class="text-success"><?= inr($B['in']) ?></span> · out <span class="text-danger"><?= inr($B['out']) ?></span> · closing <strong><?= inr($B['closing']) ?></strong></div>
</form></div></div>
<?php if ($B['account']['date'] === ''): ?><div class="alert alert-warning small py-2">No opening balance set for <?= e($B['account']['name']) ?> — the book counts everything ever recorded. Set it under <a href="?tab=accounts">Accounts</a>.</div><?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0" data-pager>
  <thead><tr><th>Date</th><th>Particulars</th><th>Ref.</th><th>Party</th><th>Mode</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th></tr></thead>
  <tbody>
    <tr class="table-light"><td colspan="7" class="fw-semibold">Opening balance</td><td class="num fw-semibold"><?= money($B['opening']) ?></td></tr>
    <?php foreach ($B['rows'] as $r): ?><tr>
      <td class="text-nowrap" data-sort="<?= e($r['date']) ?>"><?= date('d-M-Y', strtotime($r['date'])) ?></td><td><?= e($r['label']) ?></td>
      <td class="small"><?= $r['link'] ? '<a href="' . e(url($r['link'])) . '">' . e($r['ref'] ?: 'open') . '</a>' : e($r['ref']) ?></td><td class="small"><?= e($r['party']) ?></td><td class="small"><?= e($r['mode']) ?></td>
      <td class="num text-success"><?= $r['in'] > 0 ? money($r['in']) : '' ?></td><td class="num text-danger"><?= $r['out'] > 0 ? money($r['out']) : '' ?></td><td class="num fw-semibold"><?= money($r['balance']) ?></td></tr><?php endforeach; ?>
  </tbody>
  <tfoot><tr class="fw-bold"><td colspan="5" class="text-end">Closing balance</td><td class="num text-success"><?= money($B['in']) ?></td><td class="num text-danger"><?= money($B['out']) ?></td><td class="num"><?= money($B['closing']) ?></td></tr></tfoot>
</table></div></div>

<?php elseif ($tab === 'entries'):
  $R = date_range('7d');
  $rows = all("SELECT t.*, u.name AS by_name FROM money_transfers t LEFT JOIN users u ON u.id = t.created_by WHERE t.entry_date BETWEEN ? AND ? ORDER BY t.entry_date DESC, t.id DESC", [$R['sql_from'], $R['sql_to']]); ?>
<?php if (can('books.manage')): ?>
<form method="post" class="card mb-3" id="new"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="action" value="transfer">
  <h6 class="mb-2">New money entry</h6>
  <div class="row g-2 align-items-end">
    <div class="col-sm-2 col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="entry_date" value="<?= today() ?>" max="<?= today() ?>"></div>
    <div class="col-sm-3 col-6"><label class="form-label">From</label><select class="form-select" name="from_acc">
      <?php foreach ($active as $id => $a): ?><option value="<?= $id ?>"><?= e($a['name']) ?></option><?php endforeach; ?><option value="out">Outside — owner's money, loan, other income</option></select></div>
    <div class="col-sm-3 col-6"><label class="form-label">To</label><select class="form-select" name="to_acc">
      <?php foreach ($active as $id => $a): ?><option value="<?= $id ?>" <?= $id !== 0 && count($active) > 1 && $id === array_keys($active)[1] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?><option value="out">Outside — owner took, bank charges, other</option></select></div>
    <div class="col-sm-2 col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" inputmode="decimal" required></div>
    <div class="col-sm-2 col-12"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="e.g. deposited at SBI"></div>
  </div>
  <div class="small text-muted mt-2">Cash → bank = deposit · bank → cash = withdrawal · outside → cash = owner's money in · bank → outside = bank charges.</div>
  <button class="btn btn-primary mt-2"><i class="bi bi-check-lg"></i> Save entry</button>
</div></form>
<?php endif; ?>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end"><input type="hidden" name="tab" value="entries"><?= date_range_field($R) ?><div class="col-auto"><button class="btn btn-primary">Go</button></div></form></div></div>
<div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Date</th><th>Entry</th><th>Note</th><th>By</th><th class="num">Amount</th><th></th></tr></thead>
  <tbody><?php foreach ($rows as $t): ?><tr><td class="text-nowrap"><?= date('d-M-Y', strtotime($t['entry_date'])) ?></td><td><?= e(book_transfer_label($t, $A)) ?></td><td class="small"><?= e($t['note']) ?></td>
    <td class="small text-muted"><?= e($t['by_name']) ?></td><td class="num"><?= money($t['amount']) ?></td>
    <td class="text-end"><?php if (can('books.manage')): ?><form method="post" onsubmit="return confirm('Delete this entry?')"><?= csrf_field() ?><input type="hidden" name="action" value="transfer_delete"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">No money entries in this period.</td></tr><?php endif; ?></tbody>
</table></div></div>

<?php elseif ($tab === 'cheques'):
  $st = in_array(get('status'), ['pending', 'cleared', 'bounced'], true) ? get('status') : 'pending';
  $list = cheque_register($st); ?>
<div class="mb-3"><?php foreach (['pending' => 'To clear', 'cleared' => 'Cleared', 'bounced' => 'Bounced'] as $k => $l): ?>
  <a class="btn btn-sm <?= $st === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?tab=cheques&status=<?= $k ?>"><?= $l ?></a><?php endforeach; ?>
  <span class="small text-muted ms-2">Every payment saved with mode <b>Cheque</b>. A cheque counts in the bank book on the day it clears.</span>
  <?php if (can('reminders.send')): ?><a class="btn btn-sm btn-outline-primary float-end" href="<?= url('admin/reminders/index.php?tab=todo&kind=cheque') ?>"><i class="bi bi-bell"></i> Post-dated cheque reminder</a><?php endif; ?></div>
<?php require_once APP_ROOT . '/includes/task_reminders.php';
  $chqRem = array_values(array_filter(task_reminders_open(), fn($r) => $r['kind'] === 'cheque'));
  if ($chqRem): ?>
<div class="card mb-3"><div class="card-body py-2">
  <div class="small fw-semibold mb-1"><i class="bi bi-bell"></i> Cheque reminders <a class="small fw-normal ms-1" href="<?= url('admin/reminders/index.php?tab=todo') ?>">open →</a></div>
  <?php foreach ($chqRem as $r): ?><div class="small"><span class="<?= $r['days'] < 0 ? 'text-danger fw-semibold' : '' ?>"><?= date('d-M-Y', strtotime($r['due_date'])) ?></span> · <?= e(task_reminder_text($r)) ?> <span class="text-muted">(<?= e($r['when']) ?>)</span></div><?php endforeach; ?>
</div></div>
<?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Date</th><th>Party</th><th>For</th><th class="num">Amount</th><th>Cheque</th><th>Status</th><?php if (can('books.manage')): ?><th style="min-width:340px">Update</th><?php endif; ?></tr></thead>
  <tbody><?php foreach ($list as $c): $ch = $c['cheque'] ?? []; ?><tr>
    <td class="text-nowrap"><?= date('d-M-Y', strtotime($c['date'])) ?></td>
    <td><a href="<?= e(url($c['link'])) ?>"><?= e($c['party']) ?></a></td>
    <td class="small"><?= e($c['label']) ?><?= $c['ref'] ? ' · ' . e($c['ref']) : '' ?></td>
    <td class="num <?= $c['amount'] < 0 ? 'text-danger' : 'text-success' ?>"><?= money(abs($c['amount'])) ?> <small><?= $c['amount'] < 0 ? 'out' : 'in' ?></small></td>
    <td class="small"><?= e(trim(($ch['cheque_no'] ?? '') . ' ' . ($ch['bank_name'] ?? ''))) ?: '—' ?><?= !empty($ch['cheque_date']) ? '<br>dated ' . date('d-M-Y', strtotime($ch['cheque_date'])) : '' ?></td>
    <td><span class="badge bg-<?= ['pending' => 'warning text-dark', 'cleared' => 'success', 'bounced' => 'danger'][$c['status']] ?>"><?= $c['status'] ?></span><?= !empty($ch['status_date']) ? '<div class="small text-muted">' . date('d-M', strtotime($ch['status_date'])) . '</div>' : '' ?></td>
    <?php if (can('books.manage')): ?><td><form method="post" class="d-flex flex-wrap gap-1">
      <?= csrf_field() ?><input type="hidden" name="action" value="cheque"><input type="hidden" name="source" value="<?= e($c['source']) ?>"><input type="hidden" name="source_id" value="<?= (int) $c['source_id'] ?>">
      <input class="form-control form-control-sm" style="width:90px" name="cheque_no" placeholder="Cheque no." value="<?= e($ch['cheque_no'] ?? '') ?>">
      <input class="form-control form-control-sm" style="width:90px" name="bank_name" placeholder="Bank" value="<?= e($ch['bank_name'] ?? '') ?>">
      <input type="date" class="form-control form-control-sm" style="width:130px" name="status_date" value="<?= e($ch['status_date'] ?? today()) ?>" title="Cleared / bounced on">
      <?php if (count($active) > 2): ?><select class="form-select form-select-sm" style="width:120px" name="bank_account_id" title="Bank account of the cheque"><?php foreach ($active as $id => $a): if ($id <= 0) continue; ?><option value="<?= $id ?>" <?= (int) ($ch['bank_account_id'] ?? 0 ?: book_cheque_account($A)) === $id ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
      <select class="form-select form-select-sm" style="width:110px" name="status"><?php foreach (['pending' => 'To clear', 'cleared' => 'Cleared', 'bounced' => 'Bounced'] as $k => $l): ?><option value="<?= $k ?>" <?= $c['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm btn-primary" onclick="return this.form.status.value!=='bounced'||confirm('Mark bounced? The payment is reversed on the party\'s account.')">Save</button>
    </form></td><?php endif; ?>
  </tr><?php endforeach; ?>
  <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted py-4">No cheques here.</td></tr><?php endif; ?></tbody>
</table></div></div>

<?php else: /* accounts */
  $edit = (int) get('edit') ? one("SELECT * FROM bank_accounts WHERE id = ?", [(int) get('edit')]) : null; ?>
<div class="row g-3">
  <div class="col-lg-7"><div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Account</th><th>Payment modes that land here</th><th class="num">Opening</th><th>From</th><th></th></tr></thead>
    <tbody>
      <tr><td><i class="bi bi-cash-coin"></i> Cash in hand</td><td class="small">Cash</td><td class="num"><?= money($A[0]['opening']) ?></td><td class="small"><?= $A[0]['date'] ? date('d-M-Y', strtotime($A[0]['date'])) : '—' ?></td><td></td></tr>
      <?php foreach ($A as $id => $a): if ($id <= 0) continue; ?><tr class="<?= $a['active'] ? '' : 'text-muted' ?>">
        <td><i class="bi bi-bank"></i> <?= e($a['name']) ?> <?= $a['is_default'] ? '<span class="badge badge-soft-success">default</span>' : '' ?><?= $a['active'] ? '' : ' <span class="badge bg-secondary">closed</span>' ?><div class="small text-muted"><?= e($a['sub']) ?></div></td>
        <td class="small"><?= e(implode(', ', $a['modes'])) ?: ($a['is_default'] ? 'every mode not listed elsewhere' : '—') ?></td><td class="num"><?= money($a['opening']) ?></td>
        <td class="small"><?= $a['date'] ? date('d-M-Y', strtotime($a['date'])) : '—' ?></td>
        <td class="text-end"><?php if (can('books.manage')): ?><a class="btn btn-sm btn-icon btn-outline-primary" href="?tab=accounts&edit=<?= $id ?>" title="Edit"><i class="bi bi-pencil"></i></a><?php endif; ?></td></tr><?php endforeach; ?>
      <?php if (isset($A[-1])): ?><tr><td colspan="5" class="small text-muted">No bank account yet — UPI, card and bank payments are kept together as "Bank / UPI". Add your bank account to split them.</td></tr><?php endif; ?>
    </tbody></table></div></div></div>
  <?php if (can('books.manage')): ?>
  <div class="col-lg-5">
    <form method="post" class="card mb-3"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="account"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <h6><?= $edit ? 'Edit bank account' : 'Add a bank account' ?></h6>
      <div class="row g-2">
        <div class="col-12"><label class="form-label">Name</label><input class="form-control" name="name" required maxlength="100" value="<?= e($edit['name'] ?? '') ?>" placeholder="SBI current account"></div>
        <div class="col-7"><label class="form-label">Account no.</label><input class="form-control" name="account_no" maxlength="40" value="<?= e($edit['account_no'] ?? '') ?>"></div>
        <div class="col-5"><label class="form-label">IFSC</label><input class="form-control text-uppercase" name="ifsc" maxlength="20" value="<?= e($edit['ifsc'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">Opening balance ₹</label><input class="form-control num" name="opening_balance" value="<?= e($edit['opening_balance'] ?? '0') ?>"></div>
        <div class="col-6"><label class="form-label">as on</label><input type="date" class="form-control" name="opening_date" value="<?= e($edit['opening_date'] ?? today()) ?>"></div>
        <div class="col-12"><label class="form-label">Payments by these modes land here</label><div>
          <?php $em = array_map('trim', explode(',', (string) ($edit['modes'] ?? ''))); foreach ($MODES as $m): ?>
          <label class="form-check form-check-inline"><input type="checkbox" class="form-check-input" name="modes[]" value="<?= $m ?>" <?= in_array($m, $em, true) ? 'checked' : '' ?>> <?= $m ?></label><?php endforeach; ?></div>
          <div class="small text-muted">Cheques land on the day they clear (Cheques tab).</div></div>
        <div class="col-6"><label class="form-check"><input type="checkbox" class="form-check-input" name="is_default" value="1" <?= !empty($edit['is_default']) ? 'checked' : '' ?>> Default account</label></div>
        <div class="col-6"><select class="form-select form-select-sm" name="active"><option value="1">Open</option><option value="0" <?= isset($edit['active']) && !$edit['active'] ? 'selected' : '' ?>>Closed</option></select></div>
      </div>
      <button class="btn btn-primary mt-2"><i class="bi bi-check-lg"></i> Save</button><?php if ($edit): ?> <a class="btn btn-light mt-2" href="?tab=accounts">Cancel</a><?php endif; ?>
    </div></form>
    <form method="post" class="card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="cash_opening">
      <h6>Cash in hand — opening balance</h6>
      <div class="row g-2"><div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="cash_opening_balance" value="<?= e(setting('cash_opening_balance', '0')) ?>"></div>
        <div class="col-6"><label class="form-label">as on</label><input type="date" class="form-control" name="cash_opening_date" value="<?= e(setting('cash_opening_date', '') ?: today()) ?>"></div></div>
      <div class="small text-muted mt-1">Count the cash in the drawer and type it here; the cash book starts from that day.</div>
      <button class="btn btn-primary mt-2"><i class="bi bi-check-lg"></i> Save</button>
    </div></form>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
