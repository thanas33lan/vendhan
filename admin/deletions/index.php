<?php
/**
 * Delete requests — what the mobile app asked to delete (includes/delete_requests.php, migration V045).
 * Waiting: the record is still there, unchanged. The reviewer deletes it for good (nothing points at it),
 * hides it (already used on bills / payments / stock — old records keep working), or keeps it.
 * Done: the last 200 answered requests.
 */
$PAGE_TITLE = 'Delete requests';
$NAV = 'deletions';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/delete_requests.php';

if (!delreq_ready()) {
    echo '<div class="alert alert-warning">Delete requests need the database update (migration V045). Run <code>php tools/migrate.php</code>.</div>';
    require __DIR__ . '/../../includes/footer.php';
    exit;
}
need('deletions.review');

$tab = get('tab') === 'done' ? 'done' : 'wait';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $msg = delreq_review((int) post('id'), (string) post('action'), (int) current_user()['id'], (string) post('note'));
        flash(e($msg), post('action') === 'keep' ? 'info' : 'warning');
    } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/deletions/index.php');
}

$rows = all("SELECT d.*, u.name asked_by, r.name reviewed_name FROM delete_requests d LEFT JOIN users u ON u.id = d.requested_by LEFT JOIN users r ON r.id = d.reviewed_by
             WHERE " . ($tab === 'wait' ? "d.status = 'pending' ORDER BY d.id" : "d.status <> 'pending' ORDER BY d.reviewed_at DESC, d.id DESC LIMIT 200"));
$waiting = delreq_pending_count();
$ST = ['deleted' => ['Deleted', 'bg-danger'], 'hidden' => ['Hidden', 'bg-warning text-dark'], 'kept' => ['Kept', 'bg-success'], 'cancelled' => ['Cancelled by the asker', 'bg-secondary']];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-trash3"></i> Delete requests</h4>
    <div class="small text-muted">Deleting from the app only asks. Nothing changes until you answer here: delete for good, hide when it is already used, or keep it.</div></div>
</div>

<ul class="nav nav-tabs mb-0">
  <li class="nav-item"><a class="nav-link <?= $tab === 'wait' ? 'active' : '' ?>" href="<?= url('admin/deletions/index.php') ?>"><i class="bi bi-hourglass-split"></i> Waiting
    <span class="badge rounded-pill <?= $waiting ? 'bg-danger' : 'bg-secondary' ?> ms-1"><?= $waiting ?></span></a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'done' ? 'active' : '' ?>" href="<?= url('admin/deletions/index.php?tab=done') ?>"><i class="bi bi-check2-all"></i> Done</a></li>
</ul>
<div class="card" style="border-top-left-radius:0"><div class="card-body">
<?php if (!$rows): ?>
  <div class="text-center text-muted py-5"><i class="bi bi-check2-circle fs-1 d-block mb-2"></i><?= $tab === 'wait' ? 'Nothing waiting. Deletes asked from the app show up here.' : 'No answered requests yet.' ?></div>
<?php elseif ($tab === 'wait'): ?>
  <div class="d-flex flex-column gap-3">
  <?php foreach ($rows as $d):
      [$kLabel, $kIcon] = DELREQ_KINDS[$d['kind']] ?? [ucfirst($d['kind']), 'bi-question'];
      $plan = delreq_plan($d['kind'], (int) $d['record_id']);
      $btn = ['delete' => ['Delete for good', 'btn-danger', 'bi-trash3', 'Delete for good? This can\'t be undone.'],
              'hide'   => ['Hide it', 'btn-warning', 'bi-eye-slash', 'Hide it? It leaves the lists; its old bills and records stay.'],
              'gone'   => ['Close request', 'btn-secondary', 'bi-x-lg', '']][$plan['do']] ?? null; ?>
    <div class="border rounded-3 p-3" id="req<?= (int) $d['id'] ?>">
      <div class="d-flex flex-wrap gap-2 align-items-start">
        <div class="flex-grow-1">
          <div class="small text-muted"><i class="bi <?= $kIcon ?>"></i> <?= e($kLabel) ?> · asked by <?= e($d['asked_by'] ?: '—') ?> from the <?= $d['via'] === 'web' ? 'website' : 'app' ?> · <?= date('d-M-Y h:i A', strtotime($d['requested_at'])) ?></div>
          <div class="fw-semibold fs-6"><?php if ($plan['do'] !== 'gone'): ?><a href="<?= e(delreq_url($d['kind'], (int) $d['record_id'])) ?>"><?= e($d['label']) ?></a><?php else: ?><?= e($d['label']) ?><?php endif; ?></div>
          <?php if ($d['reason']): ?><div class="small">Reason: “<?= e($d['reason']) ?>”</div><?php endif; ?>
          <div class="small mt-1 <?= $plan['do'] === 'delete' ? 'text-success' : ($plan['do'] === 'none' ? 'text-danger' : 'text-warning-emphasis') ?>">
            <i class="bi <?= $plan['do'] === 'delete' ? 'bi-check-circle' : 'bi-exclamation-triangle' ?>"></i> <?= e($plan['why']) ?></div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <?php if ($btn): ?>
          <form method="post"<?= $btn[3] !== '' ? ' onsubmit="return confirm(' . e(json_encode($btn[3])) . ')"' : '' ?>><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="action" value="confirm">
            <button class="btn btn-sm <?= $btn[1] ?>"><i class="bi <?= $btn[2] ?>"></i> <?= $btn[0] ?></button></form>
          <?php endif; ?>
          <?php if ($plan['do'] === 'none'): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(delreq_url($d['kind'], (int) $d['record_id'])) ?>"><i class="bi bi-eye"></i> Open the bill</a><?php endif; ?>
          <?php if ($plan['do'] !== 'gone'): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="action" value="keep">
            <button class="btn btn-sm btn-outline-success"><i class="bi bi-arrow-counterclockwise"></i> <?= $plan['do'] === 'none' ? 'Close request' : 'Keep it' ?></button></form>
          <?php endif; ?>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
<?php else: ?>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>What</th><th>Asked</th><th>Answer</th></tr></thead><tbody>
    <?php foreach ($rows as $d): [$kLabel, $kIcon] = DELREQ_KINDS[$d['kind']] ?? [ucfirst($d['kind']), 'bi-question']; [$sl, $sc] = $ST[$d['status']] ?? [$d['status'], 'bg-secondary']; ?>
      <tr><td><i class="bi <?= $kIcon ?> text-muted"></i> <?= in_array($d['status'], ['hidden', 'kept', 'cancelled'], true) ? '<a href="' . e(delreq_url($d['kind'], (int) $d['record_id'])) . '">' . e($d['label']) . '</a>' : e($d['label']) ?>
          <?php if ($d['reason']): ?><br><small class="text-muted">“<?= e($d['reason']) ?>”</small><?php endif; ?></td>
        <td class="small"><?= e($d['asked_by'] ?: '—') ?><br><span class="text-muted"><?= date('d-M-Y h:i A', strtotime($d['requested_at'])) ?></span></td>
        <td class="small"><span class="badge <?= $sc ?>"><?= e($sl) ?></span><?php if ($d['reviewed_at']): ?><br><span class="text-muted"><?= e($d['reviewed_name'] ?: '') ?> · <?= date('d-M-Y h:i A', strtotime($d['reviewed_at'])) ?></span><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
</div></div>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
