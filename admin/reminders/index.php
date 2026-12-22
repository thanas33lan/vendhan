<?php
$PAGE_TITLE = 'Reminders';
$NAV = 'reminders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/task_reminders.php';
require_once __DIR__ . '/../../includes/web_push.php';   // + daily_brief.php
require_once __DIR__ . '/../../includes/send_lang.php';
require_once __DIR__ . '/../../includes/wa_messages.php';   // service_message()
require_once __DIR__ . '/../../includes/reminder_files.php';   // photos and PDFs with a reminder
require_once __DIR__ . '/../../includes/reminder_ui.php';   // tiles, charts, party pictures

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action'); $id = (int) post('id');
    if ($act === 'task_settle' || $act === 'task_move') {   // "Done" with the money, or another due date (includes/ui_actions.php)
        need('reminders.view');
        $back = post('back') === 'dash' ? 'admin/index.php' : 'admin/reminders/index.php?tab=todo';
        $r = one("SELECT * FROM task_reminders WHERE id = ? AND status = 'open'", [$id]);
        if (!$r) { flash('This reminder is already closed.', 'warning'); redirect($back); }
        $cus = (int) $r['customer_id']; $sup = (int) $r['supplier_id'];
        if ($cus) party_guard('customer', $cus); elseif ($sup) party_guard('supplier', $sup);
        elseif (party_scoped() && (int) $r['created_by'] !== (int) $U['id']) { flash('This reminder belongs to another login.', 'danger'); redirect($back); }
        try {
            if ($act === 'task_move') {
                need('reminders.send');
                task_reminder_move($id, (string) post('date'));
                flash('New due date: ' . date('d-M-Y', strtotime((string) post('date'))) . '.');
            } else {
                need($cus ? 'payments.receive' : 'suppliers.pay');
                $s = task_reminder_settle($id, ['amount' => num(post('amount')), 'mode' => post('mode'), 'paid_on' => post('paid_on'), 'note' => post('note'), 'next_date' => post('next_date'), 'seen' => post('seen'), 'acc' => pay_account_input('post')], (int) $U['id']);
                payment_files_from_form($s['kind'], $s['pay_id'], (int) $U['id']);
                reminder_files_to_payment($id, $s['kind'], $s['pay_id']);
                flash(inr(num(post('amount'))) . ($cus ? ' received and added to the ledger.' : ' paid and added to the ledger.') . ($s['next'] ? ' Next reminder on ' . date('d-M-Y', strtotime($s['next'])) . '.' : ' Reminder closed.')
                    . ' <a class="fw-semibold" target="_blank" href="' . url('admin/' . ($cus ? 'customers' : 'suppliers') . '/receipt.php?id=' . $s['pay_id']) . '"><i class="bi bi-receipt"></i> Print / send the receipt</a>');
            }
        } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
        redirect($back);
    }
    need('reminders.send');
    if (str_starts_with($act, 'task_')) {   // Cheques & to-dos tab
        try {
            if ($act === 'task_save') { $rid = task_reminder_save($_POST, $id, (int) $U['id']); foreach (reminder_files_from_form($rid, (int) $U['id']) as $bad) flash('Reminder saved, but a file was not: ' . e($bad), 'warning'); flash($id ? 'Reminder updated.' : 'Reminder added — it shows in the Today strip from ' . max(0, (int) post('remind_before')) . ' day(s) before the date.'); }
            if ($act === 'task_done') { $next = task_reminder_done($id); flash($next ? 'Done — next reminder on ' . date('d-M-Y', strtotime($next)) . '.' : 'Marked done.'); }
            if ($act === 'task_cancel') q("UPDATE task_reminders SET status = 'cancelled' WHERE id = ?", [$id]);
            if ($act === 'task_reopen' && ($o = one("SELECT * FROM task_reminders WHERE id = ?", [$id])) && task_reminder_collects($o) && customer_balance((int) $o['customer_id']) <= 0.5)
                flash('This customer owes nothing now, so the reminder stays closed.', 'warning');
            elseif ($act === 'task_reopen') q("UPDATE task_reminders SET status = 'open' WHERE id = ?", [$id]);
            if ($act === 'task_delete') task_reminder_delete($id);
        } catch (RuntimeException $e) { flash($e->getMessage(), 'danger'); }
        redirect($act === 'task_done' && post('back') === 'dash' ? 'admin/index.php' : 'admin/reminders/index.php?tab=todo');
    }
    if ($act === 'done')      q("UPDATE service_reminders SET status = 'done' WHERE id = ?", [$id]);
    if ($act === 'cancel')    q("UPDATE service_reminders SET status = 'cancelled' WHERE id = ?", [$id]);
    if ($act === 'reopen')    q("UPDATE service_reminders SET status = 'pending' WHERE id = ?", [$id]);
    if ($act === 'log_due') {
        insert('reminder_log', ['reminder_kind' => 'payment_due', 'customer_id' => $id, 'phone' => post('phone') ?: null, 'message' => post('msg') ?: null, 'sent_by' => $U['id']]);
    }
    redirect('admin/reminders/index.php?tab=' . get('tab', 'service'));
}

$svc = feature_on('vehicles') || (int) scalar("SELECT COUNT(*) FROM service_reminders WHERE status = 'pending'") > 0;   // service tab: switch on, or reminders still open
$tab = get('tab', $svc ? 'service' : 'due');
if ($tab === 'service' && !$svc) $tab = 'due';
$horizon = (int) get('days', 14);
?>
<div class="rm">
<div class="mb-3"><h4 class="mb-0">Reminders</h4><div class="text-muted small">Cheques, payments and to-dos to remember, and WhatsApp reminders to customers</div></div>
<?php $todoDue = count(task_reminders_open(true)); ?>
<nav class="card rm-tabs">
  <?php foreach (array_filter([
      'service' => $svc ? ['bi-tools', 'Service reminders'] : null,
      'due' => ['bi-cash-coin', 'Payment due'],
      'todo' => ['bi-card-checklist', 'Cheques & To-dos'],
      'log' => ['bi-send-check', 'Sent log'],
  ]) as $k => [$ic, $l]): ?>
  <a class="<?= $tab === $k ? 'active' : '' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?> href="?tab=<?= $k ?>"><i class="bi <?= $ic ?>"></i><span><?= e($l) ?></span><?= $k === 'todo' && $todoDue ? '<span class="badge bg-warning text-dark">' . $todoDue . '</span>' : '' ?></a>
  <?php endforeach; ?>
</nav>
<script>(n => { const a = n.querySelector('.active'); if (a) n.scrollLeft = a.offsetLeft - (n.clientWidth - a.offsetWidth) / 2; })(document.querySelector('.rm-tabs'));   // phones: the open tab in view</script>

<?php if ($tab === 'service'):
  $rows = all("SELECT sr.*, c.name cname, c.phone, c.whatsapp FROM service_reminders sr JOIN customers c ON c.id = sr.customer_id
               WHERE sr.status = 'pending' AND sr.due_date <= ? ORDER BY sr.due_date", [date('Y-m-d', strtotime("+$horizon days"))]);
  $upcoming = all("SELECT sr.*, c.name cname, c.phone, c.whatsapp FROM service_reminders sr JOIN customers c ON c.id = sr.customer_id
               WHERE sr.status = 'pending' AND sr.due_date > ? ORDER BY sr.due_date LIMIT 100", [date('Y-m-d', strtotime("+$horizon days"))]);
  $pend = all("SELECT due_date, service_type, customer_id FROM service_reminders WHERE status = 'pending'");
  $in = fn(int $from, int $to) => count(array_filter($pend, function ($r) use ($from, $to) {
      $d = (int) round((strtotime($r['due_date']) - strtotime(today())) / 86400); return $d >= $from && $d <= $to; }));
  $late = $in(-99999, -1);
  $cols = [['label' => 'Overdue', 'parts' => ['late' => $late]], ['label' => 'Today', 'parts' => ['all' => $in(0, 0)], 'on' => true],
           ['label' => '1–7 days', 'parts' => ['all' => $in(1, 7)]], ['label' => '8–14 days', 'parts' => ['all' => $in(8, 14)]],
           ['label' => '15–30 days', 'parts' => ['all' => $in(15, 30)]], ['label' => '31–60 days', 'parts' => ['all' => $in(31, 60)]],
           ['label' => 'Later', 'parts' => ['all' => $in(61, 99999)]]];
  foreach ($cols as &$c) $c['tip'] = [$c['label'], rm_count(array_sum($c['parts']), 'reminder', 'reminders')];
  unset($c);
  $types = ['oil' => 'Engine oil', 'battery' => 'Battery', 'tyre' => 'Tyre', 'general' => 'General service'];
  $byType = array_count_values(array_column($pend, 'service_type')); arsort($byType);
  $pics = party_shop_photo_ids('customer', array_merge(array_column($rows, 'customer_id'), array_column($upcoming, 'customer_id')));
?>
  <?= rm_tiles([
      [$late ? 'bi-exclamation-circle' : 'bi-check2-circle', $late ? 'bad' : 'good', 'Overdue', $late, $late ? 'Send these first' : 'Nothing late'],
      ['bi-calendar-event', 'warn', 'Due today', $in(0, 0), ''],
      ['bi-calendar-week', 'brand', 'Next 7 days', $in(1, 7), ''],
      ['bi-people', 'info', 'Customers to remind', count(array_unique(array_column($pend, 'customer_id'))), rm_count(count($pend), 'reminder', 'reminders')],
  ]) ?>
  <?php if ($pend): ?>
  <div class="row g-3 mb-3">
    <div class="col-lg-8"><?= rm_card('When they fall due', 'Reminders not sent yet', rm_columns($cols)) ?></div>
    <div class="col-lg-4"><?= rm_card('By service', 'Reminders not sent yet', rm_bars(array_map(fn($t, $n) => ['label' => $types[$t] ?? ucfirst($t), 'value' => $n, 'text' => (string) $n], array_keys($byType), $byType))) ?></div>
  </div>
  <?php endif; ?>
  <form class="d-flex align-items-center gap-2 mb-3"><input type="hidden" name="tab" value="service">
    <label class="form-label mb-0" for="rmDays">Show due within</label>
    <select class="form-select form-select-sm w-auto" id="rmDays" name="days" onchange="this.form.submit()">
      <?php foreach ([7, 14, 30, 60, 90] as $d): ?><option value="<?= $d ?>" <?= $horizon === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?>
    </select>
  </form>
  <div class="card rm-list">
    <?php foreach ([['Due now', $rows], ['Upcoming', $upcoming]] as [$label, $set]): if (!$set) continue; ?>
      <div class="rm-group"><span><?= $label ?></span><span class="badge"><?= count($set) ?></span></div>
      <?php foreach ($set as $r):
        $ph = $r['whatsapp'] ?: $r['phone'];
        $msg = service_message($r, $r['cname'], (string) $r['vehicle_no']);
        $cls = $r['due_date'] < today() ? 'late' : ($r['due_date'] === today() ? 'now' : '');
      ?>
      <div class="rm-row">
        <div class="rm-day <?= $cls ?>" title="<?= date('d-M-Y', strtotime($r['due_date'])) ?>"><b><?= date('d', strtotime($r['due_date'])) ?></b><span><?= date(substr($r['due_date'], 0, 4) === date('Y') ? 'M' : "M 'y", strtotime($r['due_date'])) ?></span></div>
        <?= party_avatar($r['cname'], $pics[$r['customer_id']] ?? null) ?>
        <div class="rm-main">
          <a class="rm-ti" translate="no" href="<?= url('admin/customers/view.php?id=' . $r['customer_id']) ?>"><?= e($r['cname']) ?></a>
          <div class="rm-sub" translate="no"><?= e(implode(' · ', array_filter([$ph, $r['vehicle_no']]))) ?></div>
          <div class="rm-chips"><span class="rm-chip"><?= $types[$r['service_type']] ?? ucfirst($r['service_type']) ?></span>
            <?php if ($cls): ?><span class="rm-chip <?= $cls ?>"><?= $cls === 'late' ? 'Overdue' : 'Today' ?></span><?php endif; ?>
            <?php if ($r['last_service_date']): ?><span class="rm-chip">Last service <?= date('d-M-Y', strtotime($r['last_service_date'])) ?></span><?php endif; ?></div>
          <details class="rm-msg mt-1"><summary>Message</summary><div translate="no"><?= e($msg) ?></div></details>
        </div>
        <div class="rm-acts">
            <?php if ($ph): ?><a class="btn btn-sm btn-success" target="_blank"
              href="<?= e(wa_link($ph, $msg)) ?>"
              onclick="fetch(BASE_URL+'admin/reminders/mark_sent.php?id=<?= $r['id'] ?>&phone=<?= urlencode($ph) ?>')"><i class="bi bi-whatsapp"></i> Send</a><?php endif; ?>
            <?php if (can('reminders.send')): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="tab" value="service"><input type="hidden" name="action" value="done"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-success" title="Mark done"><i class="bi bi-check2"></i></button></form>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="tab" value="service"><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-secondary" title="Cancel"><i class="bi bi-x-lg"></i></button></form>
            <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if (!$rows && !$upcoming) echo rm_empty('bi-check2-circle', 'No pending reminders'); ?>
  </div>

<?php elseif ($tab === 'due'):
  $list = all("SELECT id, name, phone, whatsapp, balance bal FROM (" . customers_sql() . " WHERE c.active = 1) x WHERE balance > 0.5 ORDER BY balance DESC");
  $total = array_sum(array_map(fn($c) => (float) $c['bal'], $list));
  // last money from each customer: a collection, or paid on a bill
  $lastPaid = array_column(all("SELECT customer_id, MAX(d) d FROM (SELECT customer_id, MAX(paid_on) d FROM customer_payments GROUP BY customer_id
                                UNION ALL SELECT customer_id, MAX(invoice_date) d FROM invoices WHERE paid_amount > 0 AND customer_id IS NOT NULL GROUP BY customer_id) x GROUP BY customer_id"), 'd', 'customer_id');
  $lastSent = array_column(all("SELECT customer_id, MAX(sent_at) d FROM reminder_log WHERE reminder_kind = 'payment_due' AND customer_id IS NOT NULL GROUP BY customer_id"), 'd', 'customer_id');
  $age = ['Paid in the last 30 days' => [0, 0], '31–60 days ago' => [0, 0], '61–90 days ago' => [0, 0], 'Over 90 days ago' => [0, 0], 'No payment yet' => [0, 0]];
  $week = 0;
  foreach ($list as $c) {
      $d = $lastPaid[$c['id']] ?? null;
      $n = $d ? (strtotime(today()) - strtotime($d)) / 86400 : null;
      $k = $n === null ? 'No payment yet' : ($n <= 30 ? 'Paid in the last 30 days' : ($n <= 60 ? '31–60 days ago' : ($n <= 90 ? '61–90 days ago' : 'Over 90 days ago')));
      $age[$k][0] += (float) $c['bal']; $age[$k][1]++;
      if (isset($lastSent[$c['id']]) && strtotime($lastSent[$c['id']]) >= strtotime(today() . ' -6 days')) $week++;
  }
  $quiet = $age['Over 90 days ago'][1] + $age['No payment yet'][1];
  $pics = party_shop_photo_ids('customer', array_column($list, 'id'));
  $view = fn($id) => url('admin/customers/view.php?id=' . $id);
?>
  <?= rm_tiles([
      ['bi-cash-stack', 'bad', 'To collect', inr($total), ''],
      ['bi-people', 'brand', 'Customers with dues', count($list), $list ? 'Average ' . inr($total / count($list)) : ''],
      ['bi-hourglass-split', 'warn', 'No payment for 90 days', $quiet, $quiet ? inr($age['Over 90 days ago'][0] + $age['No payment yet'][0]) : ''],
      ['bi-whatsapp', 'good', 'Reminded in 7 days', $week, $list ? 'of ' . rm_count(count($list), 'customer', 'customers') : ''],
  ]) ?>
  <?php if ($list): ?>
  <div class="row g-3 mb-3">
    <div class="col-lg-7"><?= rm_card('Highest dues', 'Customers who owe the most', rm_bars(array_map(fn($c) => ['label' => $c['name'], 'party' => true, 'value' => (float) $c['bal'], 'text' => inr($c['bal']),
        'href' => $view($c['id']), 'avatar' => party_avatar($c['name'], $pics[$c['id']] ?? null, 'sm')], array_slice($list, 0, 6)))) ?></div>
    <div class="col-lg-5"><?= rm_card('When they last paid', 'Amount due, by the last payment received', rm_bars(array_map(fn($k, $v) => ['label' => $k, 'value' => $v[0], 'text' => inr($v[0]),
        'sub' => rm_count($v[1], 'customer', 'customers')], array_keys($age), $age))) ?></div>
  </div>
  <?php endif; ?>
  <?php if (!$list): ?><div class="card rm-list"><?= rm_empty('bi-emoji-smile', 'No pending balances 🎉') ?></div><?php else: ?>
  <div class="card rm-list"><div class="table-responsive"><table class="table mb-0 rm-table" data-pager>
    <thead><tr><th>Customer</th><th class="num">Pending</th><th>Last paid</th><th>Last reminded</th><th>Message</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $c):
      $ph = $c['whatsapp'] ?: $c['phone'];
      $msg = due_message($c['name'], (float) $c['bal'], send_lang_default());   // shown; Send asks English / தமிழ்
      $lp = $lastPaid[$c['id']] ?? null; $ls = $lastSent[$c['id']] ?? null;
    ?>
      <tr>
        <td data-sort="<?= e($c['name']) ?>"><div class="rm-who"><?= party_avatar($c['name'], $pics[$c['id']] ?? null) ?><div translate="no"><a class="fw-semibold" href="<?= $view($c['id']) ?>"><?= e($c['name']) ?></a><div class="rm-note"><?= e($ph) ?></div></div></div></td>
        <td class="num text-danger fw-bold" data-sort="<?= (float) $c['bal'] ?>"><?= inr($c['bal']) ?></td>
        <td class="text-nowrap" data-sort="<?= e((string) $lp) ?>"><?php if ($lp): ?><?= date('d-M-Y', strtotime($lp)) ?><div class="rm-note"><?= rm_ago($lp) ?></div><?php else: ?><span class="rm-chip">No payment yet</span><?php endif; ?></td>
        <td class="text-nowrap" data-sort="<?= e((string) $ls) ?>"><?php if ($ls): ?><?= date('d-M-Y', strtotime($ls)) ?><div class="rm-note"><?= rm_ago($ls) ?></div><?php else: ?><span class="rm-note">Not yet</span><?php endif; ?></td>
        <td><details class="rm-msg"><summary>Read</summary><div translate="no"><?= e($msg) ?></div></details></td>
        <td class="text-end">
          <?php if ($ph): ?>
          <a class="btn btn-sm btn-success" target="_blank" <?= wa_lang_attrs((string) $ph, fn($l) => due_message($c['name'], (float) $c['bal'], $l)) ?>
             data-after-send="logdue<?= $c['id'] ?>" title="Send"><i class="bi bi-whatsapp"></i><span class="d-none d-sm-inline"> Send</span></a>
          <form method="post" id="logdue<?= $c['id'] ?>" class="d-none"><?= csrf_field() ?><input type="hidden" name="tab" value="due"><input type="hidden" name="action" value="log_due"><input type="hidden" name="id" value="<?= $c['id'] ?>"><input type="hidden" name="phone" value="<?= e($ph) ?>"></form>
          <?php else: ?><span class="rm-note rm-nophone">No phone number</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
  <?php endif; ?>

<?php elseif ($tab === 'todo'):
  if (!task_reminders_ready()): ?>
  <div class="alert alert-warning">Cheque &amp; to-do reminders need the database update (migration V042). Ask your software provider.</div>
  <?php else:
  $edit = (int) get('edit') ? one("SELECT * FROM task_reminders WHERE id = ?", [(int) get('edit')]) : null;
  if ($edit && ($eDue = task_reminder_due($edit))) $edit['amount'] = $eDue['amount'];   // as the list shows it
  $f = $edit ?: ['kind' => in_array(get('kind'), array_keys(TASK_KINDS), true) ? get('kind') : 'cheque', 'title' => '', 'amount' => get('amount'), 'cheque_no' => '', 'bank_name' => '',
                 'due_date' => '', 'due_time' => '', 'remind_before' => 1, 'repeat_every' => 'none', 'note' => '', 'supplier_id' => null, 'customer_id' => null];
  $fParty = $edit ? ($edit['supplier_id'] ? 's:' . $edit['supplier_id'] : ($edit['customer_id'] ? 'c:' . $edit['customer_id'] : '')) : (string) get('party');
  $open = task_reminders_open();
  $showing = array_values(array_filter($open, fn($r) => strtotime($r['due_date'] . ' -' . (int) $r['remind_before'] . ' days') <= strtotime(today())));
  $later = array_values(array_filter($open, fn($r) => !in_array($r, $showing, true)));
  $closed = array_map('task_reminder_decorate', all("SELECT t.*, s.name sname, s.phone sphone, c.name cname, c.phone cphone FROM task_reminders t
              LEFT JOIN suppliers s ON s.id = t.supplier_id LEFT JOIN customers c ON c.id = t.customer_id WHERE t.status <> 'open' ORDER BY t.updated_at DESC LIMIT 50"));
  $sups = all("SELECT id, name, phone FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY name", [(int) ($f['supplier_id'] ?? 0)]);
  $custs = all("SELECT id, name, phone FROM customers WHERE ((active = 1 AND " . party_sql('customer', 'id') . ") OR id = ?) ORDER BY name", [(int) ($f['customer_id'] ?? 0)]);
  $canEdit = can('reminders.send');
  $nFiles = reminder_files_counts();
  $filesOf = fn($r) => isset($nFiles[$r['id']]) ? party_files_thumbs_html(reminder_files((int) $r['id']), false, 'admin/reminders/file.php') : '';
  $kindIcon = ['cheque' => 'bi-card-heading', 'payment' => 'bi-currency-rupee', 'task' => 'bi-check2-square'];
  $brief = daily_brief(5);
  $cPics = party_shop_photo_ids('customer', array_merge(array_column($open, 'customer_id'), array_column($brief['collect']['top'] ?? [], 'id')));
  $sPics = party_shop_photo_ids('supplier', array_merge(array_column($open, 'supplier_id'), array_column($brief['pay']['top'] ?? [], 'id')));
  $pick = fn(callable $f) => array_values(array_filter($open, $f));
  $sum = fn(array $set) => array_sum(array_map(fn($r) => (float) $r['amount'], $set));
  $note = fn(array $set) => $sum($set) > 0 ? inr($sum($set)) : '';
  $late = $pick(fn($r) => $r['days'] < 0); $now = $pick(fn($r) => $r['days'] === 0); $next7 = $pick(fn($r) => $r['days'] >= 1 && $r['days'] <= 7);
  $chq = $pick(fn($r) => task_reminder_is_cheque($r));
  $tip = function (string $head, array $set): array {
      $t = [$head, $set ? rm_count(count($set), 'reminder', 'reminders') : 'No reminders'];
      foreach (array_slice($set, 0, 4) as $r) $t[] = mb_strimwidth(task_reminder_text($r), 0, 60, '…');
      if (count($set) > 4) $t[] = '+' . (count($set) - 4);
      return $t;
  };
  $cols = [['label' => 'Late', 'parts' => ['late' => count($late)], 'tip' => $tip('Overdue', $late)]];
  for ($i = 0; $i < 14; $i++) {
      $day = strtotime(today() . " +$i days"); $set = $pick(fn($r) => $r['days'] === $i);
      $cols[] = ['label' => date('j', $day), 'sub' => date('D', $day), 'parts' => ['all' => count($set)], 'on' => $i === 0, 'tip' => $tip(date('d-M-Y', $day), $set)];
  }
?>
<?= rm_tiles([
    [$late ? 'bi-exclamation-circle' : 'bi-check2-circle', $late ? 'bad' : 'good', 'Overdue', count($late), $late ? $note($late) : 'Nothing late', 'when:late'],
    ['bi-calendar-event', 'warn', 'Due today', count($now), $note($now), 'when:today'],
    ['bi-calendar-week', 'brand', 'Next 7 days', count($next7), $note($next7), 'when:week'],
    ['bi-card-heading', 'info', 'Open cheques', count($chq), $note($chq), 'type:cheque'],
]) ?>
<div class="row g-3">
  <div class="col-lg-4 order-2">
  <?php if ($canEdit): ?>
    <form method="post" class="card rm-card mb-3" id="taskForm" enctype="multipart/form-data"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="task_save"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <h6 class="mb-3"><?= $edit ? 'Change reminder' : 'New reminder' ?></h6>
      <div class="btn-group w-100 mb-3" role="group">
        <?php foreach (TASK_KINDS as $k => $l): ?>
        <input type="radio" class="btn-check" name="kind" id="tk_<?= $k ?>" value="<?= $k ?>" <?= $f['kind'] === $k ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary btn-sm" for="tk_<?= $k ?>"><i class="bi <?= $kindIcon[$k] ?>"></i> <?= $l ?></label>
        <?php endforeach; ?>
      </div>
      <div class="row g-2">
        <div class="col-12"><label class="form-label">Party <span class="text-muted small">(optional)</span></label>
          <select class="form-select js-search" name="party" data-placeholder="Type a name or phone…">
            <option value="">— none —</option>
            <?php if ($sups): ?><optgroup label="Suppliers"><?php foreach ($sups as $s): ?><option value="s:<?= $s['id'] ?>" <?= $fParty === 's:' . $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['phone'] ? ' · ' . e($s['phone']) : '' ?></option><?php endforeach; ?></optgroup><?php endif; ?>
            <?php if ($custs): ?><optgroup label="Customers"><?php foreach ($custs as $c): ?><option value="c:<?= $c['id'] ?>" <?= $fParty === 'c:' . $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?></option><?php endforeach; ?></optgroup><?php endif; ?>
          </select></div>
        <div class="col-12"><label class="form-label">What</label>
          <input class="form-control" name="title" maxlength="150" value="<?= e($f['title']) ?>" placeholder="e.g. Cheque given / Pay weekly dues / Order oil stock"></div>
        <div class="col-6"><label class="form-label">Amount ₹ <span class="text-muted small">(optional)</span></label>
          <input class="form-control num" name="amount" inputmode="decimal" value="<?= e($f['amount'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label" data-date-label>Date</label>
          <input type="date" class="form-control" name="due_date" required value="<?= e($f['due_date']) ?>"></div>
        <?php if (task_reminder_time_ready()): ?><div class="col-6"><label class="form-label">Time <span class="text-muted small">(optional — the app rings then)</span></label>
          <input type="time" class="form-control" name="due_time" value="<?= e(substr((string) ($f['due_time'] ?? ''), 0, 5)) ?>"></div><?php endif; ?>
        <div class="col-6 task-chq"><label class="form-label">Cheque no.</label><input class="form-control" name="cheque_no" maxlength="30" value="<?= e($f['cheque_no'] ?? '') ?>"></div>
        <div class="col-6 task-chq"><label class="form-label">Bank</label><input class="form-control" name="bank_name" maxlength="80" value="<?= e($f['bank_name'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">Remind me</label>
          <select class="form-select" name="remind_before">
            <?php foreach ([0 => 'On the day', 1 => '1 day before', 2 => '2 days before', 3 => '3 days before', 5 => '5 days before', 7 => '1 week before'] as $k => $l): ?>
            <option value="<?= $k ?>" <?= (int) $f['remind_before'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
            <?php if (!in_array((int) $f['remind_before'], [0, 1, 2, 3, 5, 7], true)): ?><option value="<?= (int) $f['remind_before'] ?>" selected><?= (int) $f['remind_before'] ?> days before</option><?php endif; ?>
          </select></div>
        <div class="col-6"><label class="form-label">Repeat</label>
          <select class="form-select" name="repeat_every"><?php foreach (TASK_REPEATS as $k => $l): ?><option value="<?= $k ?>" <?= $f['repeat_every'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label">Note <span class="text-muted small">(optional)</span></label>
          <input class="form-control" name="note" maxlength="255" value="<?= e($f['note'] ?? '') ?>"></div>
        <?php if (reminder_files_ready()): ?><div class="col-12"><label class="form-label">Photo / PDF <span class="text-muted small">(optional)</span></label><?= reminder_files_input_html((int) ($edit['id'] ?? 0)) ?></div><?php endif; ?>
      </div>
      <div class="small text-muted mt-2" data-task-hint></div>
      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-primary"><i class="bi bi-bell"></i> <?= $edit ? 'Save' : 'Add reminder' ?></button>
        <?php if ($edit): ?><a class="btn btn-outline-secondary" href="?tab=todo">Cancel</a><?php endif; ?>
      </div>
      <div class="small text-muted mt-2">Adding a reminder enters no money. When it is paid, press Done on it: the payment goes into the ledger.</div>
    </div></form>
  <?php endif; ?>
    <div class="card rm-card" id="pushCard"><div class="card-body">
      <h6 class="mb-1"><i class="bi bi-bell"></i> Morning notification</h6>
      <p class="small text-muted mb-2">Every morning at <b><?= e(brief_time()) ?></b>: reminders due, money to collect and suppliers to pay — on this computer / phone browser, and in the Billora app (its Settings).</p>
      <?php if (!web_push_ready()): ?>
        <div class="small text-warning">Needs the database update (migration V043).</div>
      <?php else: ?>
        <div class="small mb-2" data-push-state>Checking this browser…</div>
        <div class="d-flex flex-wrap gap-2">
          <button type="button" class="btn btn-sm btn-primary d-none" data-push-on><i class="bi bi-bell"></i> Turn on in this browser</button>
          <button type="button" class="btn btn-sm btn-outline-primary d-none" data-push-test><i class="bi bi-send"></i> Send a test</button>
          <button type="button" class="btn btn-sm btn-outline-secondary d-none" data-push-off>Turn off here</button>
        </div>
        <?php if ($canEdit): ?>
        <form class="row g-2 mt-2 align-items-end" data-push-settings>
          <div class="col-6"><label class="form-label small mb-0">Time (shop-wide)</label><input type="time" class="form-control form-control-sm" name="brief_time" value="<?= e(brief_time()) ?>" required></div>
          <div class="col-6"><label class="form-label small mb-0">Pay suppliers after</label><div class="input-group input-group-sm"><input type="number" class="form-control" name="supplier_due_days" min="1" max="365" value="<?= supplier_due_days() ?>"><span class="input-group-text">days</span></div></div>
          <div class="col-12"><button class="btn btn-sm btn-outline-primary">Save</button></div>
        </form>
        <?php endif; ?>
      <?php endif; ?>
    </div></div>
  </div>
  <div class="col-lg-8 order-1">
    <?php if ($canEdit): ?><a class="btn btn-primary w-100 mb-3 d-lg-none" href="#taskForm"><i class="bi bi-plus-lg"></i> <?= $edit ? 'Change reminder' : 'New reminder' ?></a><?php endif; ?>
    <div class="mb-3"><?= rm_card('Next 14 days', 'Reminders on each day — a repeating one is counted on its next date', rm_columns($cols)) ?></div>
    <?php if (count($open) > 1):   // filter by date and by type together; the tiles above press the same buttons
      $whenOf = fn($r) => $r['days'] < 0 ? 'late' : ($r['days'] === 0 ? 'today' : ($r['days'] <= 7 ? 'week' : 'later'));
      $bars = ['when' => ['Filter by date', ['late' => 'Overdue', 'today' => 'Today', 'week' => 'Next 7 days', 'later' => 'Later'], array_count_values(array_map($whenOf, $open))],
               'type' => ['Filter by type', TASK_TYPES, array_count_values(array_map('task_reminder_type', $open))]]; ?>
    <div data-rm-filter>
      <?php foreach ($bars as $bar => [$aria, $names, $n]): ?><div class="rm-filter" role="group" aria-label="<?= $aria ?>">
        <button type="button" class="btn btn-sm btn-primary" data-f="<?= $bar ?>:" aria-pressed="true"><?= $bar === 'when' ? 'All' : 'All types' ?></button>
        <?php foreach ($names as $k => $l): ?><button type="button" class="btn btn-sm btn-outline-secondary" data-f="<?= $bar . ':' . $k ?>" aria-pressed="false"><?= $l ?> (<?= $n[$k] ?? 0 ?>)</button>
        <?php endforeach; ?></div><?php endforeach; ?>
      <div class="small text-muted mb-2" data-rm-sum role="status" hidden></div>
    </div>
    <?php endif; ?>
    <div class="card rm-list mb-3">
      <?php foreach ([['Showing in Today', $showing], ['Coming up', $later]] as [$label, $set]): if (!$set) continue; ?>
        <div data-rm-set><div class="rm-group"><span><?= $label ?></span><span class="badge"><?= count($set) ?></span></div>
        <?php foreach ($set as $r): $cls = $r['days'] < 0 ? 'late' : ($r['days'] === 0 ? 'now' : ''); $ts = strtotime($r['due_date']); ?>
        <div class="rm-row" data-type="<?= task_reminder_type($r) ?>" data-days="<?= $r['days'] ?>" data-amt="<?= (float) $r['amount'] ?>">
          <div class="rm-day <?= $cls ?>" title="<?= date('d-M-Y', $ts) ?>"><b><?= date('d', $ts) ?></b><span><?= date(date('Y', $ts) === date('Y') ? 'M' : "M 'y", $ts) ?></span></div>
          <?= $r['party'] !== '' ? party_avatar($r['party'], $r['supplier_id'] ? ($sPics[$r['supplier_id']] ?? null) : ($cPics[$r['customer_id']] ?? null))
                                 : '<span class="rm-av plain"><i class="bi ' . $kindIcon[$r['kind']] . '"></i></span>' ?>
          <div class="rm-main">
            <div class="rm-ti"><?= e($r['title']) ?></div>
            <?php if ($r['party'] !== ''): ?><div class="rm-sub"><?= $r['supplier_id'] ? 'to' : 'from' ?> <a translate="no" href="<?= e(url($r['link'])) ?>"><?= e($r['party']) ?></a></div><?php endif; ?>
            <?php if ($r['note']): ?><div class="rm-sub" translate="no"><?= e($r['note']) ?></div><?php endif; ?>
            <div class="rm-chips">
              <span class="rm-chip <?= $cls ?>"><?= e($r['days'] < 0 ? rm_count(-$r['days'], 'day late', 'days late') : ($r['days'] === 0 ? 'Today' : ($r['days'] === 1 ? 'Tomorrow' : 'in ' . $r['days'] . ' days'))) ?></span>
              <?php if ($r['due_time']): ?><span class="rm-chip"><i class="bi bi-clock"></i> <?= date('h:i A', strtotime('2000-01-01 ' . $r['due_time'])) ?></span><?php endif; ?>
              <span class="rm-chip"><?= TASK_KINDS[$r['kind']] ?></span>
              <?php if ($r['kind'] === 'cheque' && ($r['cheque_no'] || $r['bank_name'])): ?><span class="rm-chip" translate="no"><?= e(trim(($r['cheque_no'] ? 'No. ' . $r['cheque_no'] : '') . ' ' . ($r['bank_name'] ?? ''))) ?></span><?php endif; ?>
              <?php if ($r['repeat_every'] !== 'none'): ?><span class="rm-chip"><i class="bi bi-arrow-repeat"></i> <?= TASK_REPEATS[$r['repeat_every']] ?></span><?php endif; ?>
              <span class="rm-chip"><i class="bi bi-bell"></i> <?= (int) $r['remind_before'] ? rm_count((int) $r['remind_before'], 'day before', 'days before') : 'On the day' ?></span>
            </div>
            <?= $filesOf($r) ?>
          </div>
          <?php if ($r['amount'] !== null && (float) $r['amount'] != 0): ?><div class="rm-amt"><?= inr($r['amount']) ?><?php if ($r['due'] !== null && $r['due'] - (float) $r['amount'] > 0.5): ?><div class="small text-muted fw-normal">of <?= inr($r['due']) ?> due</div><?php endif; ?></div><?php elseif ($r['due'] !== null): ?><div class="rm-amt"><?= $r['due'] > 0.5 ? inr($r['due']) : '<span class="small text-muted fw-normal">Nothing is due</span>' ?></div><?php endif; ?>
          <?php if ($canEdit || ua_task_can_pay($r)): ?><div class="rm-acts"><?= ua_task_button($r) ?>
            <?php if ($canEdit): ?>
            <a class="btn btn-sm btn-icon btn-outline-primary" href="?tab=todo&edit=<?= $r['id'] ?>#taskForm" title="Change"><i class="bi bi-pencil"></i></a>
            <form method="post" class="d-inline" onsubmit="return confirm('Cancel this reminder?')"><?= csrf_field() ?><input type="hidden" name="action" value="task_cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-secondary" title="Cancel"><i class="bi bi-x-lg"></i></button></form>
          <?php endif; ?></div><?php endif; ?>
        </div>
        <?php endforeach; ?></div>
      <?php endforeach; ?>
      <?= ua_task_sheet() ?>
      <?php if (!$open) echo rm_empty('bi-bell', $canEdit ? 'No reminders yet — add a cheque, a payment or any to-do with the New reminder form.' : 'No reminders yet.'); ?>
    </div>
    <div class="row g-3">
      <?php if ($brief['collect']): ?>
      <div class="col-md-6"><?= rm_card('To collect', '', '<div class="rm-val">' . inr($brief['collect']['total']) . '</div><div class="rm-note mb-3">' . rm_count($brief['collect']['count'], 'customer', 'customers') . '</div>'
          . ($brief['collect']['top'] ? rm_bars(array_map(fn($c) => ['label' => $c['name'], 'party' => true, 'value' => $c['amount'], 'text' => inr($c['amount']), 'href' => url('admin/customers/view.php?id=' . $c['id']),
              'avatar' => party_avatar($c['name'], $cPics[$c['id']] ?? null, 'sm')], $brief['collect']['top'])) : rm_empty('bi-emoji-smile', 'No pending dues 🎉')),
          '<a href="?tab=due">See all</a>') ?></div>
      <?php endif; ?>
      <?php if ($brief['pay']): ?>
      <div class="col-md-6"><?= rm_card('To pay', '', '<div class="rm-val">' . inr($brief['pay']['total']) . '</div><div class="rm-note mb-3">Purchases over ' . $brief['pay']['days'] . ' days</div>'
          . ($brief['pay']['top'] ? rm_bars(array_map(fn($x) => ['label' => $x['name'], 'party' => true, 'value' => $x['amount'], 'text' => inr($x['amount']), 'href' => url('admin/suppliers/view.php?id=' . $x['id']),
              'sub' => [$x['oldest'] ? 'Since ' . date(substr($x['oldest'], 0, 4) === date('Y') ? 'd-M' : 'd-M-Y', strtotime($x['oldest'])) . ' · ' . days_ago($x['oldest']) : '', $x['balance'] - $x['amount'] > 0.5 ? 'Total due ' . inr($x['balance']) : ''],
              'avatar' => party_avatar($x['name'], $sPics[$x['id']] ?? null, 'sm')], $brief['pay']['top'])) : rm_empty('bi-emoji-smile', 'Nothing overdue 🎉'))) ?></div>
      <?php endif; ?>
    </div>
    <?php if ($closed): ?>
    <details class="mt-3"><summary class="small text-muted">Done &amp; cancelled (last <?= count($closed) ?>)</summary>
      <div class="card mt-2"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><tbody>
      <?php foreach ($closed as $r): ?><tr class="text-muted">
        <td class="text-nowrap"><?= date('d-M-Y', strtotime($r['due_date'])) ?></td>
        <td><?= e(task_reminder_text($r)) ?><?= $filesOf($r) ?></td>
        <td><span class="badge bg-<?= $r['status'] === 'done' ? 'success' : 'secondary' ?>"><?= $r['status'] ?></span></td>
        <td class="text-end text-nowrap"><?php if ($canEdit): ?>
          <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="task_reopen"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary" title="Open again"><i class="bi bi-arrow-counterclockwise"></i></button></form>
          <form method="post" class="d-inline" onsubmit="return confirm('Delete for good?')"><?= csrf_field() ?><input type="hidden" name="action" value="task_delete"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form>
        <?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table></div></div>
    </details>
    <?php endif; ?>
  </div>
</div>
<script>
(box => {   // date + type filter; kept while this tab is open (after Done the same list shows again)
  if (!box) return;
  const KEY = 'rmFilter', btns = [...box.querySelectorAll('[data-f]')], sum = box.querySelector('[data-rm-sum]'), on = { when: '', type: '' };
  const fits = { '': () => true, late: d => d < 0, today: d => d === 0, week: d => d >= 1 && d <= 7, later: d => d > 7 };
  const show = () => {
    let n = 0, amt = 0;
    btns.forEach(b => { const [k, v] = b.dataset.f.split(':'), y = on[k] === v; b.classList.toggle('btn-primary', y); b.classList.toggle('btn-outline-secondary', !y); b.setAttribute('aria-pressed', y); });
    document.querySelectorAll('[data-rm-set]').forEach(g => {
      let c = 0;
      g.querySelectorAll('.rm-row').forEach(r => {
        const y = fits[on.when](+r.dataset.days) && (!on.type || r.dataset.type === on.type);
        r.style.display = y ? '' : 'none'; if (y) { c++; amt += +r.dataset.amt; }
      });
      g.style.display = c ? '' : 'none'; g.querySelector('.rm-group .badge').textContent = c; n += c;
    });
    sum.hidden = !on.when && !on.type;
    sum.textContent = n ? n + (n === 1 ? ' reminder' : ' reminders') + (amt > 0 ? ' · ₹' + amt.toLocaleString('en-IN', { maximumFractionDigits: 2 }) : '') : 'No reminders here.';
    try { sessionStorage.setItem(KEY, on.when + ':' + on.type); } catch (e) {}
  };
  const set = f => { const [k, v] = f.split(':'); on[k] = v; show(); };
  btns.forEach(b => b.onclick = () => set(b.dataset.f));
  document.querySelectorAll('[data-rm-pick]').forEach(t => t.onclick = () => { on.when = on.type = ''; set(t.dataset.rmPick); box.scrollIntoView({ behavior: 'smooth', block: 'center' }); });
  let was = ''; try { was = sessionStorage.getItem(KEY) || ''; } catch (e) {}
  const [w, y] = was.split(':');
  if (btns.some(b => b.dataset.f === 'when:' + w)) on.when = w;
  if (btns.some(b => b.dataset.f === 'type:' + y)) on.type = y;
  if (on.when || on.type) show();
})(document.querySelector('[data-rm-filter]'));
/* Done / Change date: the sheet is printed below */
(async card => {   // morning notification in this browser (admin/push-sw.js, admin/api/push.php)
  const st = card && card.querySelector('[data-push-state]'); if (!st) return;
  const $b = k => card.querySelector('[data-push-' + k + ']');
  const API = BASE_URL + 'admin/api/push.php', CSRF = <?= json_encode(csrf_token()) ?>;
  const call = async (a, data = {}) => {
    const fd = new FormData(); fd.append('a', a); fd.append('_csrf', CSRF); for (const k in data) fd.append(k, data[k]);
    const r = await fetch(API, { method: 'POST', body: fd, credentials: 'same-origin' }); const j = await r.json().catch(() => ({ ok: false, error: 'Error ' + r.status }));
    if (!j.ok) throw new Error(j.error || 'Failed'); return j;
  };
  const show = (txt, on) => { st.innerHTML = txt; $b('on').classList.toggle('d-none', on !== false); $b('test').classList.toggle('d-none', !on); $b('off').classList.toggle('d-none', !on); };
  const sf = card.querySelector('[data-push-settings]');
  if (sf) sf.onsubmit = async e => { e.preventDefault(); try { await call('settings', Object.fromEntries(new FormData(sf))); location.reload(); } catch (x) { alert(x.message); } };
  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !window.isSecureContext) { show('<span class="text-muted">This browser can\'t show notifications from websites (needs https and a modern browser). Use the Billora app.</span>', null); return; }
  const reg = await navigator.serviceWorker.register(BASE_URL + 'admin/push-sw.js', { scope: BASE_URL + 'admin/' }).catch(() => null);
  if (!reg) { show('<span class="text-muted">Could not start notifications in this browser.</span>', null); return; }
  let sub = await reg.pushManager.getSubscription();
  const refresh = () => Notification.permission === 'denied'
    ? show('<span class="text-danger">Notifications are blocked for this site — allow them in the browser\'s site settings (lock icon in the address bar).</span>', null)
    : sub ? show('<i class="bi bi-check-circle-fill text-success"></i> On in this browser.', true) : show('Off in this browser.', false);
  refresh();
  $b('on').onclick = async () => {
    try {
      if (await Notification.requestPermission() !== 'granted') return refresh();
      const { key } = await (await fetch(API + '?a=key', { credentials: 'same-origin' })).json();
      const raw = atob(key.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((key.length + 3) % 4));
      sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: Uint8Array.from(raw, c => c.charCodeAt(0)) });
      await call('subscribe', { sub: JSON.stringify(sub) });
      refresh();
    } catch (x) { st.textContent = x.message; }
  };
  $b('off').onclick = async () => { try { await call('unsubscribe', { endpoint: sub.endpoint }); await sub.unsubscribe(); sub = null; refresh(); } catch (x) { st.textContent = x.message; } };
  $b('test').onclick = async () => { try { await call('test', { endpoint: sub.endpoint }); st.innerHTML = '<i class="bi bi-send-check"></i> Sent — the notification should appear in a few seconds.'; } catch (x) { st.textContent = x.message; } };
})(document.getElementById('pushCard'));
(f => { if (!f) return;
  const sync = () => {
    const k = f.querySelector('[name=kind]:checked')?.value, rb = +f.remind_before.value, d = f.due_date.value;
    f.querySelectorAll('.task-chq').forEach(x => x.classList.toggle('d-none', k !== 'cheque'));
    f.querySelector('[data-date-label]').textContent = k === 'cheque' ? 'Cheque date' : 'Date';
    let h = '';
    if (d) { const s = new Date(d + 'T00:00'); s.setDate(s.getDate() - rb);
      h = 'Shows in the header Today strip from <b>' + s.toLocaleDateString('en-GB', {day: '2-digit', month: 'short', year: 'numeric'}).replace(/ /g, '-') + '</b>'
        + ({week: ', then every week', month: ', then every month'}[f.repeat_every.value] || '') + '.'; }
    f.querySelector('[data-task-hint]').innerHTML = h;
  };
  f.addEventListener('change', sync); f.addEventListener('input', sync); sync();
})(document.getElementById('taskForm'));
</script>
<?php endif; ?>

<?php else:
  $log = all("SELECT rl.*, c.name cname, u.name uname FROM reminder_log rl LEFT JOIN customers c ON c.id = rl.customer_id LEFT JOIN users u ON u.id = rl.sent_by ORDER BY rl.id DESC LIMIT 200");
  $from30 = date('Y-m-d', strtotime(today() . ' -29 days'));
  $sent = [];
  foreach (all("SELECT DATE(sent_at) d, reminder_kind k, COUNT(*) n FROM reminder_log WHERE sent_at >= ? GROUP BY DATE(sent_at), reminder_kind", [$from30]) as $x) $sent[$x['d']][$x['k']] = (int) $x['n'];
  $since = fn(int $days) => array_sum(array_map(fn($d, $v) => strtotime($d) >= strtotime(today() . ' -' . ($days - 1) . ' days') ? array_sum($v) : 0, array_keys($sent), $sent));
  $reached = (int) scalar("SELECT COUNT(DISTINCT customer_id) FROM reminder_log WHERE sent_at >= ?", [$from30]);
  $cols = [];
  for ($i = 13; $i >= 0; $i--) {
      $ts = strtotime(today() . " -$i days"); $v = $sent[date('Y-m-d', $ts)] ?? [];
      $cols[] = ['label' => date('j', $ts), 'sub' => date('D', $ts), 'on' => $i === 0, 'parts' => ['s2' => $v['service'] ?? 0, 's1' => $v['payment_due'] ?? 0],
                 'tip' => [date('d-M-Y', $ts), 'Payment due: ' . ($v['payment_due'] ?? 0), 'Service: ' . ($v['service'] ?? 0)]];
  }
  $pics = party_shop_photo_ids('customer', array_column($log, 'customer_id'));
?>
  <?= rm_tiles([
      ['bi-send', 'brand', 'Sent today', $since(1), ''],
      ['bi-calendar-week', 'info', 'Last 7 days', $since(7), ''],
      ['bi-calendar3', 'good', 'Last 30 days', $since(30), ''],
      ['bi-people', 'warn', 'Customers reminded', $reached, 'Last 30 days'],
  ]) ?>
  <?php if ($sent): ?><div class="mb-3"><?= rm_card('Sent each day', 'Last 14 days', '<div class="rm-legend"><span><i style="background:var(--rm-s1)"></i><span>Payment due</span></span><span><i style="background:var(--rm-s2)"></i><span>Service</span></span></div>' . rm_columns($cols)) ?></div><?php endif; ?>
  <?php if (!$log): ?><div class="card rm-list"><?= rm_empty('bi-send', 'Nothing sent yet') ?></div><?php else: ?>
  <div class="card rm-list"><div class="table-responsive"><table class="table mb-0 rm-table" data-pager>
    <thead><tr><th>Customer</th><th>Sent At</th><th>Kind</th><th>Sent by</th><th>Message</th></tr></thead>
    <tbody>
    <?php foreach ($log as $l): $nm = $l['cname'] ?? ''; ?>
      <tr><td data-sort="<?= e($nm) ?>"><div class="rm-who"><?= party_avatar($nm, $pics[$l['customer_id']] ?? null) ?><div translate="no"><?php if ($nm !== ''): ?><a class="fw-semibold" href="<?= url('admin/customers/view.php?id=' . $l['customer_id']) ?>"><?= e($nm) ?></a><?php else: ?>—<?php endif; ?><div class="rm-note"><?= e($l['phone']) ?></div></div></div></td>
      <td class="text-nowrap" data-sort="<?= e(substr($l['sent_at'], 0, 16)) ?>"><?= date('d-M-Y', strtotime($l['sent_at'])) ?><div class="rm-note"><?= date('h:i A', strtotime($l['sent_at'])) ?></div></td>
      <td><span class="rm-chip"><i class="bi <?= $l['reminder_kind'] === 'service' ? 'bi-tools' : 'bi-cash-coin' ?>"></i> <?= $l['reminder_kind'] === 'service' ? 'Service' : 'Payment due' ?></span></td>
      <td translate="no"><?= e($l['uname'] ?? '—') ?></td>
      <td><?php if ((string) $l['message'] !== ''): ?><details class="rm-msg"><summary>Read</summary><div translate="no"><?= e($l['message']) ?></div></details><?php else: ?>—<?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
  <?php endif; ?>
<?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
