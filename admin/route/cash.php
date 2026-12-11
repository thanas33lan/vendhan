<?php
/**
 * Route collection → Cash handover (V063): cash route users hand to the office waits here until the admin confirms it —
 * Received (the full amount) or Short (what really came; the rest stays in their hand). Below: cash in hand per route user,
 * and day by day for one user (opening, collected, handed over, closing).   ?user=<id>&from=&to=
 */
$PAGE_TITLE = 'Cash Handover';
$NAV = 'route_cash';
require_once __DIR__ . '/../../includes/header.php';
need('route.cash');

if (!rc_money_ready()) {
    echo '<div class="alert alert-warning">Cash handover needs the database update (migration V063). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $st = (string) post('status');
        rc_handover_confirm((int) post('id'), $st, post('received') !== '' && post('received') !== null ? (float) post('received') : null, (string) post('note'), (int) $U['id']);
        flash(['received' => __('Handover confirmed as received.'), 'short' => __('Marked short — the difference stays in the route user\'s cash in hand.'),
               'cancelled' => __('Handover cancelled.')][$st] ?? __('Saved.'), $st === 'received' ? 'success' : 'warning');
    } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/route/cash.php' . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
}
$R = date_range('week');
$from = $R['from'] ?: date('Y-m-d', strtotime('-6 days')); $to = $R['to'] ?: today();
$uid = (int) get('user');
$users = route_users();
$pending = rc_handovers(null, '2000-01-01', today(), 'pending');
$amt = fn($n) => inr($n);
?>
<div class="d-flex flex-wrap align-items-end gap-2 mb-3">
  <div class="me-auto"><h4 class="mb-0"><i class="bi bi-wallet2"></i> Cash handover</h4>
    <div class="text-muted small">Cash in hand = cash collected − cash the office received.</div></div>
</div>

<h6>To confirm <?php if ($pending): ?><span class="badge bg-warning text-dark"><?= count($pending) ?></span><?php endif; ?></h6>
<?php if (!$pending): ?><div class="card mb-4"><div class="card-body text-muted">No handover waits for confirmation.</div></div>
<?php else: ?>
<div class="card mb-4"><div class="table-responsive"><table class="table align-middle mb-0">
  <thead><tr><th>Route user</th><th>Handed over</th><th class="text-end">Amount</th><th>Note</th><th class="text-end" style="min-width:360px"></th></tr></thead><tbody>
  <?php foreach ($pending as $h): ?><tr>
    <td class="fw-semibold"><?= e($h['user']) ?></td><td><?= e(date('d-M-Y h:i a', strtotime($h['handed_at']))) ?></td>
    <td class="text-end fw-semibold"><?= $amt($h['amount']) ?></td><td class="small"><?= e((string) $h['note']) ?></td>
    <td class="text-end"><form method="post" class="d-inline-flex flex-wrap gap-1 justify-content-end m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $h['id'] ?>">
      <button class="btn btn-success btn-sm" name="status" value="received"><i class="bi bi-check2"></i> Received</button>
      <div class="input-group input-group-sm" style="width:190px"><span class="input-group-text">Got ₹</span><input class="form-control" name="received" type="number" min="0" step="0.01" max="<?= e((string) $h['amount']) ?>" placeholder="less">
        <button class="btn btn-outline-danger" name="status" value="short" onclick="if(!this.form.received.value){alert('Type the amount actually received.');return false}">Short</button></div>
      <button class="btn btn-outline-secondary btn-sm" name="status" value="cancelled" onclick="return confirm('Cancel this handover? The cash stays in the route user\'s hand.')">Cancel</button>
    </form></td>
  </tr><?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>

<h6>Cash in hand now</h6>
<div class="row g-2 mb-4">
  <?php foreach ($users as $u): $ih = rc_cash_in_hand((int) $u['id']); ?>
  <div class="col-6 col-md-3"><a class="card text-reset text-decoration-none<?= $uid === (int) $u['id'] ? ' border-primary' : '' ?>" href="?user=<?= (int) $u['id'] ?>&from=<?= e($from) ?>&to=<?= e($to) ?>"><div class="card-body py-2">
    <div class="small text-muted text-truncate"><?= e($u['name']) ?></div><div class="fs-5 fw-semibold<?= $ih > 0.5 ? '' : ' text-muted' ?>"><?= $amt($ih) ?></div></div></a></div>
  <?php endforeach; ?>
  <?php if (!$users): ?><div class="col-12 text-muted">No route users yet.</div><?php endif; ?>
</div>

<?php if ($uid): $days = rc_cash_days($uid, $from, $to); $hs = rc_handovers($uid, $from, $to); $name = (string) scalar("SELECT name FROM users WHERE id = ?", [$uid]); ?>
<form class="row g-2 align-items-end mb-2" method="get"><input type="hidden" name="user" value="<?= $uid ?>">
  <div class="col-auto me-auto"><h6 class="mb-0"><?= e($name) ?> · day by day</h6></div>
  <?= date_range_field($R, 'Period') ?>
</form>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Date</th><th class="text-end">Opening</th><th class="text-end">Collected</th><th class="text-end">Handed over</th><th class="text-end">Closing</th></tr></thead><tbody>
  <?php foreach (array_reverse($days) as $d): ?><tr<?= $d['collected'] == 0 && $d['handed'] == 0 ? ' class="text-muted"' : '' ?>>
    <td><?= e(date('D, d-M-Y', strtotime($d['date']))) ?></td><td class="text-end"><?= $amt($d['opening']) ?></td>
    <td class="text-end text-success"><?= $amt($d['collected']) ?></td><td class="text-end"><?= $amt($d['handed']) ?></td><td class="text-end fw-semibold"><?= $amt($d['closing']) ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div></div>
<?php if ($hs): ?>
<div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
  <thead><tr><th>Handed over</th><th class="text-end">Amount</th><th>Status</th><th class="text-end">Received</th><th>Note</th></tr></thead><tbody>
  <?php foreach ($hs as $h): ?><tr><td><?= e(date('d-M-Y h:i a', strtotime($h['handed_at']))) ?></td><td class="text-end"><?= $amt($h['amount']) ?></td>
    <td><span class="badge <?= ['pending' => 'bg-warning text-dark', 'received' => 'bg-success', 'short' => 'bg-danger', 'cancelled' => 'bg-secondary'][$h['status']] ?>"><?= e(ucfirst($h['status'])) ?></span>
      <?= $h['status'] === 'short' ? '<span class="small text-danger">' . $amt($h['short']) . ' short</span>' : '' ?></td>
    <td class="text-end"><?= $h['received'] !== null ? $amt($h['received']) : '—' ?></td><td class="small"><?= e(trim(($h['note'] ?? '') . ($h['confirm_note'] ? ' · ' . $h['confirm_note'] : ''), ' ·')) ?></td></tr>
  <?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
