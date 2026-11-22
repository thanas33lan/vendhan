<?php
$PAGE_TITLE = 'Reminders';
$NAV = 'reminders';
require_once __DIR__ . '/../../includes/header.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need('reminders.send');
    $act = post('action'); $id = (int) post('id');
    if ($act === 'done')      q("UPDATE service_reminders SET status = 'done' WHERE id = ?", [$id]);
    if ($act === 'cancel')    q("UPDATE service_reminders SET status = 'cancelled' WHERE id = ?", [$id]);
    if ($act === 'reopen')    q("UPDATE service_reminders SET status = 'pending' WHERE id = ?", [$id]);
    if ($act === 'log_due') {
        insert('reminder_log', ['reminder_kind' => 'payment_due', 'customer_id' => $id, 'phone' => post('phone') ?: null, 'message' => post('msg') ?: null, 'sent_by' => $U['id']]);
    }
    redirect('admin/reminders/index.php?tab=' . get('tab', 'service'));
}

$tab = get('tab', 'service');
$horizon = (int) get('days', 14);
?>
<h4 class="mb-3">Customer Reminders <span class="text-muted fs-6">· WhatsApp click-to-send</span></h4>
<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'service' ? 'active' : '' ?>" href="?tab=service">Service Reminders (Oil / Battery / Tyre)</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'due' ? 'active' : '' ?>" href="?tab=due">Payment Due Reminders</a></li>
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
  $custs = all("SELECT * FROM customers WHERE active = 1");
  $list = [];
  foreach ($custs as $c) { $b = customer_balance((int) $c['id']); if ($b > 0.5) $list[] = $c + ['bal' => $b]; }
  usort($list, fn($a, $b) => $b['bal'] <=> $a['bal']);
?>
  <div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
    <thead><tr><th>Customer</th><th>Phone</th><th class="num">Pending</th><th>Message</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($list as $c):
      $ph = $c['whatsapp'] ?: $c['phone'];
      $msg = strtr(setting('due_msg', ''), ['{name}' => $c['name'], '{company}' => company_name(), '{amount}' => money($c['bal']), '{phone}' => setting('company_phone', '')]);
    ?>
      <tr>
        <td><a href="<?= url('admin/customers/view.php?id=' . $c['id']) ?>"><?= e($c['name']) ?></a></td>
        <td><?= e($ph) ?></td>
        <td class="num text-danger fw-semibold"><?= money($c['bal']) ?></td>
        <td class="small text-muted" style="max-width:320px"><?= e($msg) ?></td>
        <td class="text-end">
          <?php if ($ph): ?>
          <a class="btn btn-sm btn-success" target="_blank" href="<?= e(wa_link($ph, $msg)) ?>"
             onclick="document.getElementById('logdue<?= $c['id'] ?>').submit()"><i class="bi bi-whatsapp"></i> Send</a>
          <form method="post" id="logdue<?= $c['id'] ?>" class="d-none"><?= csrf_field() ?><input type="hidden" name="tab" value="due"><input type="hidden" name="action" value="log_due"><input type="hidden" name="id" value="<?= $c['id'] ?>"><input type="hidden" name="phone" value="<?= e($ph) ?>"></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$list): ?><tr><td colspan="5" class="text-center text-muted py-4">No pending balances 🎉</td></tr><?php endif; ?>
    </tbody>
  </table></div></div>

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
