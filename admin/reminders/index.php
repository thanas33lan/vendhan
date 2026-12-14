<?php
$PAGE_TITLE = 'Reminders';
$NAV = 'reminders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/task_reminders.php';
require_once __DIR__ . '/../../includes/web_push.php';   // + daily_brief.php
require_once __DIR__ . '/../../includes/send_lang.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need('reminders.send');
    $act = post('action'); $id = (int) post('id');
    if (str_starts_with($act, 'task_')) {   // Cheques & to-dos tab
        try {
            if ($act === 'task_save') { task_reminder_save($_POST, $id, (int) $U['id']); flash($id ? 'Reminder updated.' : 'Reminder added — it shows in the Today strip from ' . max(0, (int) post('remind_before')) . ' day(s) before the date.'); }
            if ($act === 'task_done') { $next = task_reminder_done($id); flash($next ? 'Done — next reminder on ' . date('d-M-Y', strtotime($next)) . '.' : 'Marked done.'); }
            if ($act === 'task_cancel') q("UPDATE task_reminders SET status = 'cancelled' WHERE id = ?", [$id]);
            if ($act === 'task_reopen') q("UPDATE task_reminders SET status = 'open' WHERE id = ?", [$id]);
            if ($act === 'task_delete') q("DELETE FROM task_reminders WHERE id = ?", [$id]);
        } catch (RuntimeException $e) { flash($e->getMessage(), 'danger'); }
        redirect('admin/reminders/index.php?tab=todo');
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
<h4 class="mb-3">Reminders <span class="text-muted fs-6">· WhatsApp click-to-send, cheques &amp; to-dos</span></h4>
<ul class="nav nav-tabs mb-3">
  <?php if ($svc): ?><li class="nav-item"><a class="nav-link <?= $tab === 'service' ? 'active' : '' ?>" href="?tab=service">Service Reminders (Oil / Battery / Tyre)</a></li><?php endif; ?>
  <li class="nav-item"><a class="nav-link <?= $tab === 'due' ? 'active' : '' ?>" href="?tab=due">Payment Due Reminders</a></li>
  <?php $todoDue = count(task_reminders_open(true)); ?>
  <li class="nav-item"><a class="nav-link <?= $tab === 'todo' ? 'active' : '' ?>" href="?tab=todo"><i class="bi bi-card-checklist"></i> Cheques &amp; To-dos<?= $todoDue ? ' <span class="badge bg-warning text-dark">' . $todoDue . '</span>' : '' ?></a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'log' ? 'active' : '' ?>" href="?tab=log">Sent Log</a></li>
</ul>

<?php if ($tab === 'service'):
  $rows = all("SELECT sr.*, c.name cname, c.phone, c.whatsapp FROM service_reminders sr JOIN customers c ON c.id = sr.customer_id
               WHERE sr.status = 'pending' AND sr.due_date <= ? ORDER BY sr.due_date", [date('Y-m-d', strtotime("+$horizon days"))]);
  $upcoming = all("SELECT sr.*, c.name cname, c.phone, c.whatsapp FROM service_reminders sr JOIN customers c ON c.id = sr.customer_id
               WHERE sr.status = 'pending' AND sr.due_date > ? ORDER BY sr.due_date LIMIT 100", [date('Y-m-d', strtotime("+$horizon days"))]);
?>
  <form class="mb-3"><input type="hidden" name="tab" value="service">
    <label class="form-label">Show due within</label>
    <select class="form-select d-inline-block w-auto" name="days" onchange="this.form.submit()">
      <?php foreach ([7, 14, 30, 60, 90] as $d): ?><option value="<?= $d ?>" <?= $horizon === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?>
    </select>
  </form>
  <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Customer</th><th>Vehicle</th><th>Type</th><th>Last Service</th><th>Due</th><th>Message</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ([['Due now', $rows], ['Upcoming', $upcoming]] as [$label, $set]): ?>
      <?php if ($set): ?><tr class="table-light"><td colspan="7" class="fw-bold small text-uppercase"><?= $label ?></td></tr><?php endif; ?>
      <?php foreach ($set as $r):
        $ph = $r['whatsapp'] ?: $r['phone'];
        $msg = strtr(setting('service_msg_' . $r['service_type'], setting('service_msg_general', '')), [
          '{name}' => $r['cname'], '{vehicle}' => $r['vehicle_no'], '{due}' => date('d-M-Y', strtotime($r['due_date'])),
          '{company}' => company_name(), '{phone}' => setting('company_phone', ''),
        ]);
      ?>
        <tr>
          <td><a href="<?= url('admin/customers/view.php?id=' . $r['customer_id']) ?>"><?= e($r['cname']) ?></a><br><small class="text-muted"><?= e($ph) ?></small></td>
          <td><?= e($r['vehicle_no']) ?></td>
          <td><span class="badge bg-secondary"><?= ucfirst($r['service_type']) ?></span></td>
          <td><?= $r['last_service_date'] ? date('d-M-Y', strtotime($r['last_service_date'])) : '—' ?></td>
          <td class="<?= $r['due_date'] < today() ? 'text-danger fw-semibold' : '' ?>"><?= date('d-M-Y', strtotime($r['due_date'])) ?></td>
          <td class="small text-muted" style="max-width:280px"><?= e($msg) ?></td>
          <td class="text-nowrap text-end">
            <?php if ($ph): ?><a class="btn btn-sm btn-success" target="_blank"
              href="<?= e(wa_link($ph, $msg)) ?>"
              onclick="fetch(BASE_URL+'admin/reminders/mark_sent.php?id=<?= $r['id'] ?>&phone=<?= urlencode($ph) ?>')"><i class="bi bi-whatsapp"></i></a><?php endif; ?>
            <?php if (can('reminders.send')): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="tab" value="service"><input type="hidden" name="action" value="done"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-success" title="Mark done">✓</button></form>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="tab" value="service"><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary" title="Cancel">✕</button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if (!$rows && !$upcoming): ?><tr><td colspan="7" class="text-center text-muted py-4">No pending reminders</td></tr><?php endif; ?>
    </tbody>
  </table></div></div>

<?php elseif ($tab === 'due'):
  $custs = all("SELECT * FROM customers WHERE active = 1 AND " . party_sql('customer', 'id'));
  $list = [];
  foreach ($custs as $c) { $b = customer_balance((int) $c['id']); if ($b > 0.5) $list[] = $c + ['bal' => $b]; }
  usort($list, fn($a, $b) => $b['bal'] <=> $a['bal']);
?>
  <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Customer</th><th>Phone</th><th class="num">Pending</th><th>Message</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $c):
      $ph = $c['whatsapp'] ?: $c['phone'];
      $msg = due_message($c['name'], (float) $c['bal'], send_lang_default());   // shown; Send asks English / தமிழ்
    ?>
      <tr>
        <td><a href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>"><?= e($c['name']) ?></a></td>
        <td><?= e($ph) ?></td>
        <td class="num text-danger fw-semibold"><?= money($c['bal']) ?></td>
        <td class="small text-muted" style="max-width:320px"><?= e($msg) ?></td>
        <td class="text-end">
          <?php if ($ph): ?>
          <a class="btn btn-sm btn-success" target="_blank" <?= wa_lang_attrs((string) $ph, fn($l) => due_message($c['name'], (float) $c['bal'], $l)) ?>
             data-after-send="logdue<?= $c['id'] ?>"><i class="bi bi-whatsapp"></i> Send</a>
          <form method="post" id="logdue<?= $c['id'] ?>" class="d-none"><?= csrf_field() ?><input type="hidden" name="tab" value="due"><input type="hidden" name="action" value="log_due"><input type="hidden" name="id" value="<?= $c['id'] ?>"><input type="hidden" name="phone" value="<?= e($ph) ?>"></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="5" class="text-center text-muted py-4">No pending balances 🎉</td></tr><?php endif; ?>
    </tbody>
  </table></div></div>

<?php elseif ($tab === 'todo'):
  if (!task_reminders_ready()): ?>
  <div class="alert alert-warning">Cheque &amp; to-do reminders need the database update (migration V042). Ask your software provider.</div>
  <?php else:
  $edit = (int) get('edit') ? one("SELECT * FROM task_reminders WHERE id = ?", [(int) get('edit')]) : null;
  $f = $edit ?: ['kind' => in_array(get('kind'), array_keys(TASK_KINDS), true) ? get('kind') : 'cheque', 'title' => '', 'amount' => get('amount'), 'cheque_no' => '', 'bank_name' => '',
                 'due_date' => '', 'due_time' => '', 'remind_before' => 1, 'repeat_every' => 'none', 'note' => '', 'supplier_id' => null, 'customer_id' => null];
  $fParty = $edit ? ($edit['supplier_id'] ? 's:' . $edit['supplier_id'] : ($edit['customer_id'] ? 'c:' . $edit['customer_id'] : '')) : (string) get('party');
  $open = task_reminders_open();
  $showing = array_values(array_filter($open, fn($r) => strtotime($r['due_date'] . ' -' . (int) $r['remind_before'] . ' days') <= strtotime(today())));
  $later = array_values(array_filter($open, fn($r) => !in_array($r, $showing, true)));
  $closed = array_map('task_reminder_decorate', all("SELECT t.*, s.name sname, s.phone sphone, c.name cname, c.phone cphone FROM task_reminders t
              LEFT JOIN suppliers s ON s.id = t.supplier_id LEFT JOIN customers c ON c.id = t.customer_id WHERE t.status <> 'open' ORDER BY t.updated_at DESC LIMIT 50"));
  $sups = all("SELECT id, name FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY name", [(int) ($f['supplier_id'] ?? 0)]);
  $custs = all("SELECT id, name, phone FROM customers WHERE ((active = 1 AND " . party_sql('customer', 'id') . ") OR id = ?) ORDER BY name", [(int) ($f['customer_id'] ?? 0)]);
  $canEdit = can('reminders.send');
  $kindIcon = ['cheque' => 'bi-card-heading', 'payment' => 'bi-currency-rupee', 'task' => 'bi-check2-square'];
?>
<div class="row g-3">
  <div class="col-lg-4 order-lg-2">
  <?php if ($canEdit): ?>
    <form method="post" class="card mb-3" id="taskForm"><div class="card-body">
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
          <select class="form-select" name="party">
            <option value="">— none —</option>
            <?php if ($sups): ?><optgroup label="Suppliers"><?php foreach ($sups as $s): ?><option value="s:<?= $s['id'] ?>" <?= $fParty === 's:' . $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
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
      </div>
      <div class="small text-muted mt-2" data-task-hint></div>
      <div class="d-flex gap-2 mt-3">
        <button class="btn btn-primary"><i class="bi bi-bell"></i> <?= $edit ? 'Save' : 'Add reminder' ?></button>
        <?php if ($edit): ?><a class="btn btn-outline-secondary" href="?tab=todo">Cancel</a><?php endif; ?>
      </div>
      <div class="small text-muted mt-2">Only a reminder — it does not enter money in the books. When the cheque is paid / cleared, save the payment on the party's page as usual.</div>
    </div></form>
  <?php endif; ?>
    <div class="card" id="pushCard"><div class="card-body">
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
  <div class="col-lg-8 order-lg-1">
    <?php $brief = daily_brief(8); ?>
    <div class="row g-3 mb-3">
      <?php if ($brief['collect']): ?>
      <div class="col-md-6"><div class="card h-100"><div class="card-body">
        <div class="d-flex justify-content-between"><h6 class="mb-2"><i class="bi bi-people"></i> To collect</h6><a class="small" href="?tab=due">All <?= $brief['collect']['count'] ?> →</a></div>
        <div class="fs-5 fw-bold text-danger mb-1"><?= inr($brief['collect']['total']) ?></div>
        <?php foreach ($brief['collect']['top'] as $c): ?><div class="d-flex justify-content-between small"><a href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>"><?= e($c['name']) ?></a><span><?= inr($c['amount']) ?></span></div><?php endforeach; ?>
        <?php if (!$brief['collect']['top']): ?><div class="small text-muted">No pending dues 🎉</div><?php endif; ?>
      </div></div></div>
      <?php endif; ?>
      <?php if ($brief['pay']): ?>
      <div class="col-md-6"><div class="card h-100"><div class="card-body">
        <h6 class="mb-2"><i class="bi bi-truck"></i> To pay <span class="small text-muted fw-normal">· purchases over <?= $brief['pay']['days'] ?> days</span></h6>
        <div class="fs-5 fw-bold mb-1"><?= inr($brief['pay']['total']) ?></div>
        <?php foreach ($brief['pay']['top'] as $x): ?><div class="d-flex justify-content-between gap-2 small"><span><a href="<?= url('admin/suppliers/view.php?id=' . $x['id']) ?>"><?= e($x['name']) ?></a><?= $x['oldest'] ? ' <span class="text-muted text-nowrap">since ' . date(substr($x['oldest'], 0, 4) === date('Y') ? 'd-M' : 'd-M-Y', strtotime($x['oldest'])) . '</span>' : '' ?></span><span class="text-end text-nowrap"><?= inr($x['amount']) ?><?php if ($x['balance'] - $x['amount'] > 0.5): ?><div class="text-muted">Total due <?= inr($x['balance']) ?></div><?php endif; ?></span></div><?php endforeach; ?>
        <?php if (!$brief['pay']['top']): ?><div class="small text-muted">Nothing overdue 🎉</div><?php endif; ?>
      </div></div></div>
      <?php endif; ?>
    </div>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Date</th><th>Reminder</th><th>Repeat</th><th class="no-sort text-end">Action</th></tr></thead>
      <tbody>
      <?php foreach ([['Showing in Today', $showing], ['Coming up', $later]] as [$label, $set]): ?>
        <?php if ($set): ?><tr class="table-light"><td colspan="4" class="fw-bold small text-uppercase"><?= $label ?></td></tr><?php endif; ?>
        <?php foreach ($set as $r): ?>
        <tr>
          <td class="text-nowrap <?= $r['days'] < 0 ? 'text-danger fw-semibold' : ($r['days'] <= 1 ? 'fw-semibold' : '') ?>"><?= date('d-M-Y', strtotime($r['due_date'])) ?><div class="small text-muted"><?= e($r['when']) ?></div></td>
          <td><i class="bi <?= $kindIcon[$r['kind']] ?> text-muted"></i> <b><?= e($r['title']) ?></b><?= $r['amount'] !== null && (float) $r['amount'] != 0 ? ' · <span class="fw-semibold">' . inr($r['amount']) . '</span>' : '' ?>
            <?php if ($r['party'] !== ''): ?><div class="small"><?= $r['supplier_id'] ? 'to' : 'from' ?> <a href="<?= e(url($r['link'])) ?>"><?= e($r['party']) ?></a></div><?php endif; ?>
            <?php if ($r['kind'] === 'cheque' && ($r['cheque_no'] || $r['bank_name'])): ?><div class="small text-muted">Cheque <?= e(trim(($r['cheque_no'] ? 'No. ' . $r['cheque_no'] : '') . ' ' . ($r['bank_name'] ?? ''))) ?></div><?php endif; ?>
            <?php if ($r['note']): ?><div class="small text-muted"><?= e($r['note']) ?></div><?php endif; ?></td>
          <td class="small"><?= TASK_REPEATS[$r['repeat_every']] ?><div class="text-muted"><?= (int) $r['remind_before'] ? (int) $r['remind_before'] . 'd before' : 'on the day' ?></div></td>
          <td class="text-nowrap text-end">
            <?php if ($canEdit): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="task_done"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-success" title="<?= $r['repeat_every'] === 'none' ? 'Mark done' : 'Done — move to the next date' ?>"><i class="bi bi-check2"></i> Done</button></form>
            <a class="btn btn-sm btn-icon btn-outline-primary" href="?tab=todo&edit=<?= $r['id'] ?>" title="Change"><i class="bi bi-pencil"></i></a>
            <form method="post" class="d-inline" onsubmit="return confirm('Cancel this reminder?')"><?= csrf_field() ?><input type="hidden" name="action" value="task_cancel"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-secondary" title="Cancel"><i class="bi bi-x-lg"></i></button></form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      <?php if (!$open): ?><tr><td colspan="4" class="text-center text-muted py-4">No reminders yet — add a cheque, a payment or any to-do<?= $canEdit ? ' on the right' : '' ?>.</td></tr><?php endif; ?>
      </tbody>
    </table></div></div>
    <?php if ($closed): ?>
    <details class="mt-3"><summary class="small text-muted">Done &amp; cancelled (last <?= count($closed) ?>)</summary>
      <div class="card mt-2"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><tbody>
      <?php foreach ($closed as $r): ?><tr class="text-muted">
        <td class="text-nowrap"><?= date('d-M-Y', strtotime($r['due_date'])) ?></td>
        <td><?= e(task_reminder_text($r)) ?></td>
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
  $log = all("SELECT rl.*, c.name cname FROM reminder_log rl LEFT JOIN customers c ON c.id = rl.customer_id ORDER BY rl.id DESC LIMIT 200");
?>
  <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Sent At</th><th>Kind</th><th>Customer</th><th>Phone</th><th>Message</th></tr></thead>
    <tbody>
    <?php foreach ($log as $l): ?>
      <tr><td><?= date('d-M-Y h:i A', strtotime($l['sent_at'])) ?></td>
      <td><span class="badge bg-<?= $l['reminder_kind'] === 'service' ? 'secondary' : 'warning text-dark' ?>"><?= str_replace('_', ' ', $l['reminder_kind']) ?></span></td>
      <td><?= e($l['cname']) ?></td><td><?= e($l['phone']) ?></td><td class="small text-muted"><?= e(mb_strimwidth((string) $l['message'], 0, 90, '…')) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$log): ?><tr><td colspan="5" class="text-center text-muted py-4">Nothing sent yet</td></tr><?php endif; ?>
    </tbody>
  </table></div></div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
