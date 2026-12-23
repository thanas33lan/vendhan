<?php
// Cash & Bank: balances of cash in hand and every bank account, a running book per account, money entries
// (deposit, withdraw, owner's money, charges), the cheque register and the bank accounts themselves.
//   ?tab=overview | day (&day=, the day's closing) | book (&acc=) | entries | cheques (&status=) | accounts
$PAGE_TITLE = 'Cash & Bank';
$NAV = 'books';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/books.php';

if (!books_ready()) {
    echo '<div class="alert alert-warning">Cash &amp; bank books need the database update (migration V037). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$tab = in_array(get('tab'), ['overview', 'day', 'book', 'entries', 'cheques', 'accounts'], true) ? get('tab') : 'overview';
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
            $old = $id ? one("SELECT * FROM bank_accounts WHERE id = ?", [$id]) : null;
            $link = post('is_qr') === '1' ? (int) post('settles_to') : 0;
            if (qr_ready()) {
                if ($link || post('is_qr') === '1') {   // a merchant QR: no modes of its own (Default accounts can send all UPI money to it)
                    qr_link_check($link, $id);
                    if ($old && $old['is_default']) throw new RuntimeException('This is the default account. Make another account the default first.');
                    $row['modes'] = $old && $old['settles_to'] ? $old['modes'] : null;
                } elseif ($old && $old['settles_to']) $row['modes'] = null;
                $row['settles_to'] = $link ?: null;
                if (!$row['active'] && $id && ($x = current(array_filter(book_accounts(), fn($a) => $a['settles_to'] === $id)))) throw new RuntimeException($x['name'] . ' is deposited in this account. Link it to another account first.');
                if (!$row['active'] && $old && $old['settles_to'] && qr_waits_in($id, today()) > 0.004) throw new RuntimeException('Money is still waiting in this merchant QR. Save its deposit first.');
            }
            if (one("SELECT id FROM bank_accounts LIMIT 1")) money_accounts_freeze();   // older entries stay in the account they are in
            if ($id) update('bank_accounts', $row, 'id = :id', ['id' => $id]); else $id = insert('bank_accounts', $row);
            if (!$link) if (post('is_default') || !scalar("SELECT 1 FROM bank_accounts WHERE is_default = 1 AND active = 1")) {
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
            money_transfer_save($f, $t, $amt, $date('entry_date'), (string) post('note'), (int) $U['id']);
            flash('Entry saved — ' . inr($amt) . '.');
            redirect('admin/books/index.php?tab=' . (post('back') === 'overview' ? 'overview' : 'entries'));
        }
        if ($act === 'defaults') {   // which account money comes into, goes out of, and cheques are from
            money_defaults_save((int) post('def_in'), (int) post('def_out'), (int) post('def_cheque'));
            flash('Default accounts saved. Older entries stay in the account they are in.');
            redirect('admin/books/index.php?tab=accounts');
        }
        if ($act === 'qr_settle') {   // the QR company deposited the money
            qr_settle((int) post('id'), num(post('amount')), $date('on'), post('rest') === 'charges' ? 'charges' : 'wait', (int) $U['id']);
            flash('Deposit saved.');
            redirect('admin/books/index.php?tab=' . (post('back') === 'day' ? 'day' : 'overview'));
        }
        if ($act === 'transfer_delete') {
            q("DELETE FROM money_transfers WHERE id = ?", [(int) post('id')]);
            flash('Entry deleted.', 'warning');
            redirect('admin/books/index.php?tab=entries');
        }
        if ($act === 'day_close' || $act === 'day_adjust') {   // 2026-12-21: confirm the day's closing; a difference is explained first (each reason booked)
            if (!cash_ready()) throw new RuntimeException('Needs the database update (V059).');
            $day = $date('day'); if ($day > today()) $day = today();
            $counted = round(num(post('counted')), 2);
            $banks = [];
            foreach ((array) ($_POST['bank'] ?? []) as $bid => $v) if (trim((string) $v) !== '') $banks[(int) $bid] = round(num($v), 2);
            $back = 'admin/books/index.php?tab=day&day=' . $day . ($banks ? '&' . http_build_query(['bank' => $banks]) : '');
            if ($act === 'day_close') {
                cash_close_check($day);
                $qr = array_filter((array) ($_POST['qr'] ?? []), fn($d) => is_array($d) && num($d['amount'] ?? 0) > 0);
                db()->beginTransaction();
                try {
                    qr_settle_all($qr, $day, (int) $U['id']);   // merchant QR money that came into the bank
                    if ($bd = cash_bank_diffs($day, $banks)) {
                        if (!post('fix_banks')) { db()->rollBack(); redirect($back . ($qr ? '&' . http_build_query(['qr' => $qr]) : '') . '&counted=' . $counted . '&bankask=1'); }
                        $n = cash_bank_match($day, $banks, (int) $U['id'], trim((string) post('bnote')));
                        flash($n . ' bank difference' . ($n === 1 ? '' : 's') . ' booked.');
                    }
                    db()->commit();
                } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
            }
            if ($act === 'day_adjust') {
                $l = cash_adjust($day, post('dir') === 'in' ? 'in' : 'out', (string) post('kind'), round(num(post('amount')), 2),
                                 ['note' => post('note'), 'category' => post('category'), 'paid_to' => post('paid_to'), 'bank_id' => post('bank_id')], (int) $U['id']);
                flash('Saved: ' . e($l) . '.');
            }
            if (abs($counted - cash_book($day)['closing']) <= 1) {
                cash_count($day, 'close', $counted, (int) $U['id'], trim((string) post('cnote')));
                flash('Closing of ' . date('d-M-Y', strtotime($day)) . ' confirmed — cash ' . inr($counted) . '.');
                redirect($back);
            }
            redirect($back . '&counted=' . $counted);
        }
        if ($act === 'bank_add') {   // a new bank account from the Day closing tab
            if (!cash_ready()) throw new RuntimeException('Needs the database update (V059).');
            cash_bank_add((string) post('name'), num(post('opening')), $date('open_date'), (bool) post('cheques'), post('is_qr') === '1' ? ((int) post('settles_to') ?: -1) : 0);
            flash('Bank account added: ' . e(trim((string) post('name'))) . '.');
            redirect('admin/books/index.php?tab=day');
        }
        if ($act === 'openings') {   // the opening balance of cash and every bank account, as on one date
            if (!cash_ready()) throw new RuntimeException('Needs the database update (V059).');
            $am = array_map(fn($v) => num($v), (array) ($_POST['open'] ?? []));
            if (!post('sure') && cash_openings_ask($date('open_date'), $am)) redirect('admin/books/index.php?' . http_build_query(['tab' => 'day', 'openask' => $date('open_date'), 'open' => $am]) . '#openings');
            $t = cash_set_openings($date('open_date'), $am);
            flash('Opening balances saved as on ' . date('d-M-Y', strtotime($date('open_date'))) . ' — total ' . inr($t) . '.');
            redirect('admin/books/index.php?tab=day&day=' . $date('open_date'));
        }
        if ($act === 'cheque') {
            cheque_set_status(post('source'), (int) post('source_id'), post('status'), [
                'cheque_no' => post('cheque_no'), 'cheque_date' => post('cheque_date'), 'bank_name' => post('bank_name'),
                'bank_account_id' => post('bank_account_id'), 'note' => post('note'), 'date' => post('status_date'),
            ], (int) $U['id']);
            flash(['pending' => 'Cheque details saved.', 'cleared' => 'Cheque marked cleared — it is now in the bank book.', 'bounced' => 'Cheque marked bounced — the payment is reversed on the party\'s account.'][post('status')] ?? 'Saved.');
            $cacc = (int) post('bank_account_id') ?: book_cheque_account(); $has = money_balances()[$cacc] ?? 0;
            if (post('status') === 'cleared' && $has < -0.5 && (cheque_payment(post('source'), (int) post('source_id'))['amount'] ?? 0) < 0)   // where did the money for it come from?
                redirect('admin/books/index.php?tab=cheques&short=' . $cacc . '&amt=' . -$has . '&on=' . $date('status_date'));
            redirect('admin/books/index.php?tab=cheques');
        }
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
        if ($act === 'day_close' || $act === 'day_adjust') redirect('admin/books/index.php?tab=day&day=' . $date('day') . '&counted=' . round(num(post('counted')), 2));
        redirect('admin/books/index.php?tab=' . $tab);
    }
}

$A = book_accounts(true);
$active = array_filter($A, fn($a) => $a['active']);
$bal = book_balances();
$pending = cheque_register('pending');
$tabs = ['overview' => ['Balances', 'bi-speedometer2'], 'day' => ['Day closing', 'bi-calendar-check'], 'book' => ['Books', 'bi-journal-text'], 'entries' => ['Money entries', 'bi-arrow-left-right'],
         'cheques' => ['Cheques', 'bi-card-heading'], 'accounts' => ['Accounts', 'bi-bank2']];
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-bank2"></i> Cash &amp; Bank</h4><div class="small text-muted">Cash in hand and bank balances from your bills, payments and expenses</div></div>
  <?php if (can('books.manage') && $tab !== 'entries'): ?><button type="button" class="btn btn-primary" data-ua-open="#moveMoney"><i class="bi bi-arrow-left-right"></i> Transfer between accounts</button><?php endif; ?>
</div>
<?php if (can('books.manage') && $tab !== 'entries'):   // the same entry as Money entries, with the balances
  $short = isset($active[(int) get('short')]) && (int) get('short') > 0 ? (int) get('short') : 0; $ids = array_keys($active);
  $mTo = $short ?: ($ids[1] ?? 0); $mFrom = $short ? (current(array_filter($ids, fn($i) => $i !== $short && $i > 0 && $bal[$i]['balance'] > 0)) ?: 0) : 0;
  $mOpt = function (int $sel) use ($active, $bal) { $h = ''; foreach ($active as $id => $a) $h .= '<option value="' . $id . '"' . ($id === $sel ? ' selected' : '') . '>' . e($a['name']) . ' (' . e(inr($bal[$id]['balance'] ?? 0)) . ')</option>'; return $h; };
  echo ua_modal('moveMoney', 'Transfer between accounts', ($short ? '<div class="alert alert-warning py-2 small">' . e($active[$short]['name']) . ' is short by <b>' . e(inr($bal[$short]['balance'] * -1)) . '</b> now that the cheque is cleared. Where did the money for it come from? Close this if the account really is overdrawn.</div>' : '')
    . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="transfer"><input type="hidden" name="back" value="overview"><div class="row g-2">'
    . '<div class="col-12"><label class="form-label">From</label><select class="form-select" name="from_acc">' . $mOpt($mFrom) . '<option value="out">Outside (own money, loan, G-Pay merchant account …)</option></select></div>'
    . '<div class="col-12"><label class="form-label">To</label><select class="form-select" name="to_acc">' . $mOpt($mTo) . '<option value="out">Outside (owner took, bank charges …)</option></select></div>'
    . '<div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" inputmode="decimal" autocomplete="off" required value="' . ($short ? e((string) round((float) get('amt'), 2)) : '') . '"></div>'
    . '<div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="entry_date" value="' . e($short && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) get('on')) ? get('on') : today()) . '" max="' . today() . '"></div>'
    . '<div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" value="' . ($short ? 'For the cheque' : '') . '"></div>'
    . '</div><p class="small text-muted mt-2 mb-0">It is not a sale or an expense: only the balances change.</p><button class="btn btn-primary w-100 mt-3"><i class="bi bi-check-lg"></i> Save transfer</button></form>');
  if ($short): ?><script>addEventListener('load', () => uaOpen('#moveMoney'));</script><?php endif;
endif; ?>
<ul class="nav nav-tabs mb-3">
  <?php foreach ($tabs as $k => [$l, $i]): ?><li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="?tab=<?= $k ?>"><i class="bi <?= $i ?>"></i> <?= $l ?><?= $k === 'cheques' && $pending ? ' <span class="badge bg-warning text-dark">' . count($pending) . '</span>' : '' ?></a></li><?php endforeach; ?>
</ul>

<?php if ($tab === 'overview'): ?>
<div class="row g-3 mb-3">
  <?php foreach ($bal as $id => $b): ?>
  <div class="col-sm-6 col-lg-4"><a class="card stat-card text-decoration-none h-100" href="?tab=book&acc=<?= $id ?>"><div class="card-body">
    <div class="stat-label"><i class="bi <?= $id === 0 ? 'bi-cash-coin' : ($b['settles_to'] ? 'bi-qr-code' : 'bi-bank') ?>"></i> <?= e($b['name']) ?></div>
    <div class="stat-value <?= $b['balance'] < 0 ? 'text-danger' : '' ?>"><?= inr($b['balance']) ?></div>
    <div class="small text-muted"><?= e($b['settles_to'] ? 'Merchant QR · waiting to be deposited in ' . ($A[$b['settles_to']]['name'] ?? '') : ($b['sub'] ?: ($id === 0 ? 'Cash payments, expenses and refunds' : implode(', ', $b['modes'])))) ?><?= $b['date'] === '' && $id >= 0 ? ' · <span class="text-warning-emphasis">set the opening balance</span>' : '' ?></div>
  </div></a></div>
  <?php endforeach; ?>
  <div class="col-sm-6 col-lg-4"><a class="card stat-card text-decoration-none h-100" href="?tab=cheques"><div class="card-body">
    <div class="stat-label"><i class="bi bi-card-heading"></i> Cheques to clear</div>
    <div class="stat-value"><?= inr(array_sum(array_map(fn($c) => $c['amount'], $pending))) ?></div>
    <div class="small text-muted"><?= count($pending) ?> cheque<?= count($pending) === 1 ? '' : 's' ?> not yet in the bank</div></div></a></div>
</div>
<?php if (can('books.manage')) echo qr_deposit_card(qr_waiting(), 'overview'); $today = book_rows(0, today(), today()); ?>
<div class="card"><div class="card-header fw-semibold">Cash in hand today</div><div class="card-body small">
  Opening <?= inr($today['opening']) ?> · in <span class="text-success"><?= inr($today['in']) ?></span> · out <span class="text-danger"><?= inr($today['out']) ?></span> · closing <strong><?= inr($today['closing']) ?></strong>
  · <a href="?tab=book&acc=0">open the cash book →</a> · <a href="<?= url('admin/reports/daybook.php') ?>">day book →</a>
</div></div>

<?php elseif ($tab === 'day'):
  $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) get('day')) && strtotime(get('day')) ? get('day') : today();
  if ($day > today()) $day = today();
  if (!cash_ready()): ?><div class="alert alert-warning">The day's closing needs the database update (V059).</div><?php else:
  $S = cash_day_summary($day); $st = cash_day_state($day); $bk = cash_book($day); $bt = $S['bills_total'];
  $prevDay = date('Y-m-d', strtotime($day . ' -1 day')); $nextDay = date('Y-m-d', strtotime($day . ' +1 day'));
  $pend = cash_pending();
  $counted = get('counted') !== null && get('counted') !== '' ? round(num(get('counted')), 2) : null;
  $diff = $counted !== null ? round($counted - $bk['closing'], 2) : 0.0;
  $two = fn($c, $b) => '<td class="num">' . ($c ? money($c) : '—') . '</td><td class="num">' . ($b ? money($b) : '—') . '</td>';
  $byDir = fn($d) => array_values(array_filter($S['groups'], fn($g) => $g['dir'] === $d));
  $grpRows = function (array $g) use ($two) {
      $h = '<tr class="table-light"><td colspan="2" class="fw-semibold">' . e($g['title']) . '</td>' . str_replace('<td class="num">', '<td class="num fw-semibold">', $two($g['cash'], $g['bank'])) . '</tr>';
      foreach ($g['rows'] as $r) $h .= '<tr><td class="ps-4">' . e($r['party'] ?: $r['label']) . ($r['party'] ? '<div class="small text-muted">' . e($r['label']) . '</div>' : '') . '</td><td class="small">'
          . ($r['link'] ? '<a href="' . e(url($r['link'])) . '">' . e(mb_substr($r['ref'] ?: 'open', 0, 40)) . '</a>' : e(mb_substr($r['ref'], 0, 40))) . '</td>' . (isset($r['cash'], $r['bank']) ? $two($r['cash'], $r['bank']) : ($r['acc'] === 0 ? $two($r['amount'], 0) : $two(0, $r['amount']))) . '</tr>';
      return $h;
  }; ?>
<?php $others = array_values(array_filter($pend, fn($d) => $d !== $day)); if ($others): ?>
<div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle"></i> Closing waits to be confirmed: <?php foreach ($others as $d): ?><a class="fw-semibold" href="?tab=day&day=<?= $d ?>"><?= date('d-M-Y', strtotime($d)) ?></a> <?php endforeach; ?>— not confirmed by the end of the next day, a day closes by itself at the books' figure.</div>
<?php endif; ?>
<div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
  <a class="btn btn-sm btn-outline-secondary" href="?tab=day&day=<?= $prevDay ?>"><i class="bi bi-chevron-left"></i> <?= date('d-M', strtotime($prevDay)) ?></a>
  <form class="d-flex gap-2"><input type="hidden" name="tab" value="day"><input type="date" class="form-control form-control-sm" name="day" value="<?= $day ?>" max="<?= today() ?>" onchange="this.form.submit()"></form>
  <?php if ($day < today()): ?><a class="btn btn-sm btn-outline-secondary" href="?tab=day&day=<?= $nextDay ?>"><?= date('d-M', strtotime($nextDay)) ?> <i class="bi bi-chevron-right"></i></a><?php endif; ?>
  <span class="small text-muted ms-2">Opening = closing of <?= date('d-M-Y', strtotime($prevDay)) ?><?= $st['prev'] ? ($st['prev']['auto'] ? ' (closed by itself)' : ' — confirmed' . ($st['prev']['by'] ? ' by ' . e($st['prev']['by']) : '')) : '' ?></span>
  <a class="btn btn-sm btn-outline-secondary ms-auto" href="javascript:print()"><i class="bi bi-printer"></i> Print</a>
</div>
<div class="row g-3">
<div class="col-xl-8">
  <div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Account</th><th class="num">Opening</th><th class="num">In</th><th class="num">Out</th><th class="num">Closing</th></tr></thead>
    <tbody><?php foreach ($S['accounts'] as $a): ?><tr><td><i class="bi <?= $a['id'] === 0 ? 'bi-cash-coin' : 'bi-bank' ?>"></i> <a href="?tab=book&acc=<?= $a['id'] ?>&from=<?= $day ?>&to=<?= $day ?>"><?= e($a['name']) ?></a></td>
      <td class="num"><?= money($a['opening']) ?></td><td class="num text-success"><?= money($a['in']) ?></td><td class="num text-danger"><?= money($a['out']) ?></td><td class="num fw-bold"><?= money($a['closing']) ?></td></tr><?php endforeach; ?></tbody>
    <tfoot><tr class="fw-bold"><td>Total</td><td class="num"><?= money($S['opening']['cash'] + $S['opening']['bank']) ?></td><td class="num"><?= money(array_sum(array_column($S['accounts'], 'in'))) ?></td><td class="num"><?= money(array_sum(array_column($S['accounts'], 'out'))) ?></td><td class="num"><?= money($S['closing']['cash'] + $S['closing']['bank']) ?></td></tr></tfoot>
  </table></div></div>

  <div class="card mb-3"><div class="card-header fw-semibold d-flex flex-wrap gap-3"><span><i class="bi bi-receipt"></i> Sales · <?= $bt['count'] ?> bill<?= $bt['count'] === 1 ? '' : 's' ?> · <?= inr($bt['total']) ?></span>
    <span class="small fw-normal ms-auto">Cash <b><?= inr($bt['cash']) ?></b> · Bank / UPI <b><?= inr($bt['bank']) ?></b><?= $bt['cheque'] ? ' · Cheque <b>' . inr($bt['cheque']) . '</b>' : '' ?> · Credit <b class="text-danger"><?= inr($bt['credit']) ?></b></span></div>
    <div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Bill</th><th>Customer</th><th>Time</th><th>Paid by</th><th class="num">Paid</th><th class="num">Credit</th><th class="num">Total</th></tr></thead>
    <tbody><?php foreach ($S['bills'] as $x): ?><tr><td><a href="<?= e(url($x['link'])) ?>"><?= e($x['no']) ?></a></td><td><?= e($x['party']) ?></td><td class="small"><?= e($x['at']) ?></td>
      <td class="small"><?= $x['how'] ? e($x['mode']) : '—' ?></td><td class="num"><?= $x['paid'] ? money($x['paid']) : '' ?></td><td class="num text-danger"><?= $x['credit'] > 0 ? money($x['credit']) : '' ?></td><td class="num"><?= money($x['total']) ?></td></tr><?php endforeach; ?>
    <?php if (!$S['bills']): ?><tr><td colspan="7" class="text-center text-muted py-3">No bills this day.</td></tr><?php endif; ?></tbody></table></div></div>

  <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Particulars</th><th>Ref.</th><th class="num">Cash</th><th class="num">Bank</th></tr></thead>
    <tbody>
      <tr><td colspan="4" class="fw-bold text-success text-uppercase small pt-2">Money in</td></tr>
      <?php foreach ($byDir('in') as $g) echo $grpRows($g); if (!$byDir('in')): ?><tr><td colspan="4" class="text-muted small">Nothing came in.</td></tr><?php endif; ?>
      <tr class="fw-bold border-top"><td colspan="2">Sub total in</td><?= $two($S['in']['cash'], $S['in']['bank']) ?></tr>
      <tr><td colspan="4" class="fw-bold text-danger text-uppercase small pt-3">Money out</td></tr>
      <?php foreach ($byDir('out') as $g) echo $grpRows($g); if (!$byDir('out')): ?><tr><td colspan="4" class="text-muted small">Nothing went out.</td></tr><?php endif; ?>
      <tr class="fw-bold border-top"><td colspan="2">Sub total out</td><?= $two($S['out']['cash'], $S['out']['bank']) ?></tr>
      <?php foreach ($byDir('move') as $g) echo $grpRows($g); ?>
    </tbody>
    <tfoot><tr class="fw-bold fs-6"><td colspan="2">Opening</td><?= $two($S['opening']['cash'], $S['opening']['bank']) ?></tr>
      <tr class="fw-bold fs-5 table-primary"><td colspan="2">Closing balance</td><?= $two($S['closing']['cash'], $S['closing']['bank']) ?></tr></tfoot>
  </table></div></div>
</div>
<div class="col-xl-4">
  <?php if ($st['closed'] && !$st['closed']['auto'] && $counted === null): ?>
  <div class="card border-success"><div class="card-body"><h6 class="text-success mb-1"><i class="bi bi-check-circle-fill"></i> Closing confirmed</h6>
    <div class="small">Cash <?= inr($st['closed']['amount']) ?> · <?= e($st['closed']['by']) ?> · <?= date('d-M H:i', strtotime($st['closed']['at'])) ?></div>
    <?php if (abs($st['closed']['amount'] - $bk['closing']) > 1): ?><div class="small text-warning-emphasis mt-1">The books now say <?= inr($bk['closing']) ?> (an entry changed later). Count again below.</div><?php endif; ?></div></div>
  <?php endif; ?>
  <?php if (can('books.manage') && (!$st['closed'] || $st['closed']['auto'] || $counted !== null || abs($st['closed']['amount'] - $bk['closing']) > 1)): ?>
  <form method="post" class="card border-primary mb-3"><div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="day_close"><input type="hidden" name="day" value="<?= $day ?>">
    <?php if ($st['closed'] && $st['closed']['auto']): ?><div class="small text-muted mb-2"><i class="bi bi-lock"></i> Closed by itself at the books' figure (cash <?= inr($st['closed']['amount']) ?>). You can still count and confirm it.</div><?php endif; ?>
    <h6><i class="bi bi-lock"></i> Confirm the closing</h6>
    <div class="small text-muted mb-2">Count the cash in the drawer. The books say <b><?= inr($bk['closing']) ?></b>.
      <?php $bks = array_filter($S['accounts'], fn($a) => $a['id'] > 0 && !$a['qr']); if ($bks): ?>For each bank, type the balance your bank app shows.<?php endif; ?></div>
    <label class="form-label small mb-1">Cash in hand (counted)</label>
    <div class="input-group mb-2"><span class="input-group-text">₹</span><input class="form-control num" name="counted" inputmode="decimal" required placeholder="Cash counted" value="<?= $counted !== null ? e((string) $counted) : '' ?>"></div>
    <?php foreach (qr_waiting($day) as $w): $qv = (array) ($_GET['qr'][$w['id']] ?? []); ?><div class="ma" data-ma-qrask="<?= e(json_encode($w + ['typed' => $qv ? round(num($qv['amount'] ?? 0), 2) : null, 'rest' => ($qv['rest'] ?? '') === 'charges' ? 'charges' : 'wait'], JSON_UNESCAPED_UNICODE)) ?>"></div><?php endforeach; ?>
    <?php foreach ($bks as $a): $tv = $_GET['bank'][$a['id']] ?? null; ?>
    <label class="form-label small mb-1"><?= e($a['name']) ?> <span class="text-muted">(books <?= inr($a['closing']) ?>)</span></label>
    <div class="input-group mb-2"><span class="input-group-text">₹</span><input class="form-control num" name="bank[<?= $a['id'] ?>]" data-bank="<?= $a['id'] ?>" inputmode="decimal" value="<?= e($tv !== null ? (string) $tv : (string) $a['closing']) ?>" title="The balance your bank app shows"></div>
    <?php endforeach; ?>
    <?php $bd = [];
    if (get('bankask')) {   // as it would be with the merchant QR deposits typed, nothing saved
        db()->beginTransaction();
        try { qr_settle_all((array) ($_GET['qr'] ?? []), $day, (int) $U['id']); $bd = cash_bank_diffs($day, array_map('floatval', (array) ($_GET['bank'] ?? []))); } catch (RuntimeException $e) { /* said when it is saved */ } finally { db()->rollBack(); }
    }
    if ($bd): ?>
    <div class="alert alert-warning small py-2 mb-2"><b>The bank differs from the books</b>
      <?php foreach ($bd as $d): ?><div><?= e($d['name']) ?>: books <?= inr($d['books']) ?>, you typed <?= inr($d['typed']) ?> → <b><?= ($d['diff'] > 0 ? '+' : '−') . inr(abs($d['diff'])) ?></b></div><?php endforeach; ?>
      <div class="mt-1">If a payment or cheque is missing, enter it first. Otherwise the difference is booked as a bank entry (charges, interest, money not entered).</div>
      <input type="hidden" name="fix_banks" value="1"><input class="form-control form-control-sm mt-1" name="bnote" maxlength="150" placeholder="What was it? (optional)"></div>
    <?php endif; ?>
    <input class="form-control form-control-sm mb-2" name="cnote" maxlength="255" placeholder="Note (optional)">
    <button class="btn btn-primary w-100"><?= $bd ? 'Book the difference and confirm' : 'Confirm' ?></button>
    <?php if ($st['auto_on']): ?><div class="small text-muted mt-2">Not confirmed by the end of <?= date('d-M-Y', strtotime($st['auto_on'])) ?>, this day closes by itself at the books' figure, and that is the next day's opening.</div><?php endif; ?>
  </div></form>
  <?php if ($counted !== null && abs($diff) > 1): $dir = $diff < 0 ? 'out' : 'in'; $bankList = array_filter($S['accounts'], fn($a) => $a['id'] > 0 && !$a['qr']); ?>
  <form method="post" class="card border-warning"><div class="card-body">
    <?= csrf_field() ?><input type="hidden" name="action" value="day_adjust"><input type="hidden" name="day" value="<?= $day ?>"><input type="hidden" name="counted" value="<?= e((string) $counted) ?>"><input type="hidden" name="dir" value="<?= $dir ?>"><?php foreach ((array) ($_GET['bank'] ?? []) as $bid => $v): ?><input type="hidden" name="bank[<?= (int) $bid ?>]" value="<?= e((string) $v) ?>"><?php endforeach; ?>
    <h6 class="text-warning-emphasis"><?= $dir === 'out' ? 'Cash is less' : 'Cash is more' ?> by <?= inr(abs($diff)) ?></h6>
    <div class="small text-muted mb-2">Counted <?= inr($counted) ?> · the books say <?= inr($bk['closing']) ?>. <?= $dir === 'out' ? 'Where did it go?' : 'Where did it come from?' ?> Add each reason with its amount.
      A supplier or customer payment, or a loan: enter it on <?= $dir === 'out' ? '<a href="' . e(url('admin/suppliers/index.php')) . '">Suppliers</a>' : '<a href="' . e(url('admin/customers/index.php')) . '">Customers</a>' ?> (mode Cash, date <?= date('d-M', strtotime($day)) ?>), then confirm again.</div>
    <label class="form-label small mb-1">Reason</label>
    <select class="form-select form-select-sm mb-2" name="kind" onchange="this.form.querySelectorAll('[data-k]').forEach(x=>x.hidden=!x.dataset.k.split(' ').includes(this.value))">
      <?php foreach ($dir === 'out' ? ['expense' => 'Expense', 'bank' => 'Deposited in the bank', 'owner' => 'Owner took cash', 'other' => 'Other'] : ['sale' => 'Sale not billed', 'owner' => 'Owner\'s money in', 'bank' => 'Withdrawn from the bank', 'other' => 'Other'] as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?></select>
    <div class="row g-2">
      <div class="col-6"><label class="form-label small mb-1">Amount ₹</label><input class="form-control form-control-sm num" name="amount" value="<?= e((string) abs($diff)) ?>" required></div>
      <?php if ($dir === 'out'): ?><div class="col-6" data-k="expense"><label class="form-label small mb-1">Category</label><input class="form-control form-control-sm" name="category" list="xcats" placeholder="Rent, tea…">
        <datalist id="xcats"><?php foreach (all("SELECT name FROM expense_categories ORDER BY name") as $c): ?><option value="<?= e($c['name']) ?>"><?php endforeach; ?></datalist></div><?php endif; ?>
      <div class="col-6" data-k="bank" hidden><label class="form-label small mb-1">Bank account</label><select class="form-select form-select-sm" name="bank_id"><?php foreach ($bankList as $a): ?><option value="<?= $a['id'] ?>"><?= e($a['name']) ?></option><?php endforeach; ?></select></div>
      <div class="col-12"><label class="form-label small mb-1">Note</label><input class="form-control form-control-sm" name="note" maxlength="200" placeholder="Required for Other"></div>
    </div>
    <button class="btn btn-sm btn-warning mt-2"><i class="bi bi-check-lg"></i> Save reason</button>
  </div></form>
  <?php endif; endif; ?>
  <?php if (can('books.manage')): $AA = book_accounts(); $od = $AA[0]['date'] ?: today(); $oq = null;
    if (get('openask')) { $ov = array_map(fn($v) => round(num($v), 2), (array) ($_GET['open'] ?? [])); try { $oq = cash_openings_ask((string) get('openask'), $ov); } catch (RuntimeException $e) { $oq = null; } }
    if ($oq) { $od = get('openask'); foreach ($ov as $k => $v) if (isset($AA[$k])) $AA[$k]['opening'] = $v; } ?>
  <details class="card mt-3" id="openings" <?= $AA[0]['date'] === '' || $oq ? 'open' : '' ?>><summary class="card-header fw-semibold" style="cursor:pointer"><i class="bi bi-pencil"></i> Opening balances
    <span class="small fw-normal text-muted">· <?= inr(array_sum(array_map(fn($a) => $a['opening'], $AA))) ?> as on <?= $AA[0]['date'] ? date('d-M-Y', strtotime($AA[0]['date'])) : '—' ?></span></summary>
    <form method="post" class="card-body"><?= csrf_field() ?><input type="hidden" name="action" value="openings">
      <?php if ($oq): ?><div class="alert alert-warning small py-2"><b>Not saved yet.</b> <?= e($oq) ?><input type="hidden" name="sure" value="1"></div><?php endif; ?>
      <label class="form-label small mb-1">As on</label><input type="date" class="form-control form-control-sm mb-2" name="open_date" value="<?= e($od) ?>" max="<?= today() ?>" required>
      <?php foreach ($AA as $id => $a): if ($id < 0) continue; ?>
      <label class="form-label small mb-1"><?= e($a['name']) ?><?= $id > 0 && $a['date'] && $a['date'] !== $AA[0]['date'] ? ' <span class="text-muted">(now from ' . date('d-M-Y', strtotime($a['date'])) . ')</span>' : '' ?></label>
      <div class="input-group input-group-sm mb-2"><span class="input-group-text">₹</span><input class="form-control num" name="open[<?= $id ?>]" inputmode="decimal" value="<?= e((string) $a['opening']) ?>" oninput="dayOpenSum(this.form)"></div>
      <?php endforeach; ?>
      <div class="d-flex justify-content-between small fw-semibold border-top pt-2 mb-2"><span>Total opening</span><span id="openSum"><?= inr(array_sum(array_map(fn($a) => $a['opening'], array_filter($AA, fn($a) => $a['id'] >= 0)))) ?></span></div>
      <div class="small text-muted mb-2">Cash, current and CC account as they were at the start of that day. The books of each account start again from it; a cheque dated before it is already in the opening.<?= isset($AA[-1]) ? ' Add your bank accounts under <a href="?tab=accounts">Accounts</a> first.' : '' ?></div>
      <button class="btn btn-sm btn-primary" onclick="return confirm('Save these opening balances? The books start again from that date.')"><i class="bi bi-check-lg"></i> <?= $oq ? 'Save them anyway' : 'Save opening balances' ?></button>
    </form>
    <form method="post" class="card-body border-top pt-3"><?= csrf_field() ?><input type="hidden" name="action" value="bank_add"><input type="hidden" name="open_date" value="<?= e($od) ?>">
      <div class="small fw-semibold mb-2"><i class="bi bi-plus-lg"></i> Add a bank account</div>
      <input class="form-control form-control-sm mb-2" name="name" required maxlength="100" placeholder="Name, e.g. SBI savings / Indian Bank OD">
      <div class="input-group input-group-sm mb-2"><span class="input-group-text">Opening ₹</span><input class="form-control num" name="opening" inputmode="decimal" value="0"></div>
      <?= qr_link_fields() ?>
      <label class="form-check small mb-2" data-notqr><input type="checkbox" class="form-check-input" name="cheques" value="1"> Cheques we give go from this account</label>
      <div class="small text-muted mb-2">Opening as on <?= date('d-M-Y', strtotime($od)) ?>. Account no., IFSC and which payment modes land here: <a href="?tab=accounts">Accounts</a>.</div>
      <button class="btn btn-sm btn-outline-primary"><i class="bi bi-plus-lg"></i> Add bank account</button>
    </form></details>
  <script>function dayOpenSum(f){let t=0;f.querySelectorAll('[name^=open\\[]').forEach(i=>t+=parseFloat(i.value)||0);document.getElementById('openSum').textContent='₹'+t.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}</script>
  <?php endif; ?>
</div>
</div>
<?php endif; ?>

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
    <td><span class="badge bg-<?= ['pending' => 'warning text-dark', 'cleared' => 'success', 'bounced' => 'danger'][$c['status']] ?>"><?= $c['status'] ?></span><?= !empty($ch['status_date']) ? '<div class="small text-muted">' . date('d-M', strtotime($ch['status_date'])) . '</div>' : '' ?>
      <?php $cacc = (int) (($ch['bank_account_id'] ?? 0) ?: book_cheque_account($A)); if ($ch && isset($A[$cacc]) && cheque_in_opening($ch, $c, $A[$cacc]['date'] ?: '2000-01-01')): ?><div class="small text-muted" title="Dated before the opening balance of <?= e($A[$cacc]['name']) ?> (<?= date('d-M-Y', strtotime($A[$cacc]['date'])) ?>): already in that balance, not counted again">in the opening</div><?php endif; ?></td>
    <?php if (can('books.manage')): ?><td><form method="post" class="d-flex flex-wrap gap-1">
      <?= csrf_field() ?><input type="hidden" name="action" value="cheque"><input type="hidden" name="source" value="<?= e($c['source']) ?>"><input type="hidden" name="source_id" value="<?= (int) $c['source_id'] ?>">
      <input class="form-control form-control-sm" style="width:90px" name="cheque_no" placeholder="Cheque no." value="<?= e($ch['cheque_no'] ?? '') ?>">
      <input class="form-control form-control-sm" style="width:90px" name="bank_name" placeholder="Bank" value="<?= e($ch['bank_name'] ?? '') ?>">
      <input type="date" class="form-control form-control-sm" style="width:130px" name="status_date" value="<?= e($ch['status_date'] ?? today()) ?>" title="Cleared / bounced on">
      <?php if (count($active) > 2): ?><select class="form-select form-select-sm" style="width:120px" name="bank_account_id" title="Bank account of the cheque"><?php foreach ($active as $id => $a): if ($id <= 0 || $a['settles_to']) continue; ?><option value="<?= $id ?>" <?= (int) ($ch['bank_account_id'] ?? 0 ?: book_cheque_account($A)) === $id ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
      <select class="form-select form-select-sm" style="width:110px" name="status"><?php foreach (['pending' => 'To clear', 'cleared' => 'Cleared', 'bounced' => 'Bounced'] as $k => $l): ?><option value="<?= $k ?>" <?= $c['status'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm btn-primary" onclick="return this.form.status.value!=='bounced'||confirm('Mark bounced? The payment is reversed on the party\'s account.')">Save</button>
    </form></td><?php endif; ?>
  </tr><?php endforeach; ?>
  <?php if (!$list): ?><tr><td colspan="7" class="text-center text-muted py-4">No cheques here.</td></tr><?php endif; ?></tbody>
</table></div></div>

<?php else: /* accounts */
  $edit = (int) get('edit') ? one("SELECT * FROM bank_accounts WHERE id = ?", [(int) get('edit')]) : null;
  if (can('books.manage') && pay_accounts_ready() && count($bk = money_banks()) + count($qrs = money_qrs()) > 1): $df = money_defaults();
    $dOpt = function (int $sel, array $more = []) use ($bk) { $h = ''; foreach ([...$bk, ...$more] as $b) $h .= '<option value="' . $b['id'] . '"' . ($b['id'] === $sel ? ' selected' : '') . '>' . e($b['name']) . '</option>'; return $h; }; ?>
<form method="post" class="card mb-3"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="action" value="defaults">
  <h6 class="mb-2">Default accounts</h6>
  <div class="row g-2 align-items-end">
    <div class="col-md-3 col-sm-6"><label class="form-label">Money received goes into</label><select class="form-select" name="def_in"><?= $dOpt($df['in'], $qrs) ?></select></div>
    <div class="col-md-3 col-sm-6"><label class="form-label">Money paid out comes from</label><select class="form-select" name="def_out"><?= $dOpt($df['out']) ?></select></div>
    <div class="col-md-3 col-sm-6"><label class="form-label">Cheques we give are from</label><select class="form-select" name="def_cheque"><?= $dOpt($df['cheque']) ?></select></div>
    <div class="col-md-3 col-sm-6"><button class="btn btn-primary w-100"><i class="bi bi-check-lg"></i> Save</button></div>
  </div>
  <div class="small text-muted mt-2">For UPI, card and bank payments. Cash is always cash in hand. Every payment form starts with these and you can choose another account there. Older entries stay where they are.</div>
</div></form>
<?php endif; ?>
<div class="row g-3">
  <div class="col-lg-7"><div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Account</th><th>Payment modes that land here</th><th class="num">Opening</th><th>From</th><th></th></tr></thead>
    <tbody>
      <tr><td><i class="bi bi-cash-coin"></i> Cash in hand</td><td class="small">Cash</td><td class="num"><?= money($A[0]['opening']) ?></td><td class="small"><?= $A[0]['date'] ? date('d-M-Y', strtotime($A[0]['date'])) : '—' ?></td><td></td></tr>
      <?php foreach ($A as $id => $a): if ($id <= 0) continue; ?><tr class="<?= $a['active'] ? '' : 'text-muted' ?>">
        <td><i class="bi <?= $a['settles_to'] ? 'bi-qr-code' : 'bi-bank' ?>"></i> <?= e($a['name']) ?> <?= $a['is_default'] ? '<span class="badge badge-soft-success">default</span>' : '' ?><?= $a['active'] ? '' : ' <span class="badge bg-secondary">closed</span>' ?><div class="small text-muted"><?= e($a['sub']) ?></div></td>
        <td class="small"><?= $a['settles_to'] ? 'Merchant QR → ' . e($A[$a['settles_to']]['name'] ?? '') . ($a['modes'] ? ' · all UPI money' : '') : (e(implode(', ', $a['modes'])) ?: ($a['is_default'] ? 'every mode not listed elsewhere' : '—')) ?></td><td class="num"><?= money($a['opening']) ?></td>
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
        <?php if ($qf = qr_link_fields((int) ($edit['settles_to'] ?? 0), (int) ($edit['id'] ?? 0))): ?><div class="col-12"><?= $qf ?></div><?php endif; ?>
        <div class="col-12" data-notqr><label class="form-label">Payments by these modes land here</label><div>
          <?php $em = array_map('trim', explode(',', (string) ($edit['modes'] ?? ''))); foreach ($MODES as $m): ?>
          <label class="form-check form-check-inline"><input type="checkbox" class="form-check-input" name="modes[]" value="<?= $m ?>" <?= in_array($m, $em, true) ? 'checked' : '' ?>> <?= $m ?></label><?php endforeach; ?></div>
          <div class="small text-muted">Cheques land on the day they clear (Cheques tab).</div></div>
        <div class="col-6" data-notqr><label class="form-check"><input type="checkbox" class="form-check-input" name="is_default" value="1" <?= !empty($edit['is_default']) ? 'checked' : '' ?>> Default account</label></div>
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
