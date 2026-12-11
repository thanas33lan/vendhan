<?php
/**
 * Route collection → Reasons (V061): the lists a route user picks from — no collection, delay over the limit — and the
 * admin's reasons for rejecting a collection. Add, rename, reorder, switch off. Never deleted: visits point to them.
 *   ?type=nocollect|delay|reject
 */
$PAGE_TITLE = 'Reasons';
$NAV = 'route_reasons';
require_once __DIR__ . '/../../includes/header.php';
need('route.reasons');

if (!route_ready()) {
    echo '<div class="alert alert-warning">Reasons need the database update (migration V061). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$type = isset(ROUTE_REASON_TYPES[get('type')]) ? get('type') : 'nocollect';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = post('action');
    $type = isset(ROUTE_REASON_TYPES[post('type')]) ? post('type') : $type;
    $r = one("SELECT * FROM route_reasons WHERE id = ?", [(int) post('id')]);
    $label = mb_substr(trim((string) post('label')), 0, 120);
    if ($act === 'add') {
        if ($label === '') flash(__('Type the reason.'), 'danger');
        elseif (one("SELECT id FROM route_reasons WHERE type = ? AND label = ?", [$type, $label])) flash(__('This reason is already in the list.'), 'danger');
        else {
            insert('route_reasons', ['type' => $type, 'label' => $label, 'asks_date' => post('asks_date') ? 1 : 0,
                'sort' => (int) scalar("SELECT COALESCE(MAX(sort), 0) + 1 FROM route_reasons WHERE type = ?", [$type])]);
            flash(__('Reason added.'));
        }
    } elseif ($r && $act === 'rename') {
        if ($label === '') flash(__('Type the reason.'), 'danger');
        else { update('route_reasons', ['label' => $label, 'asks_date' => post('asks_date') ? 1 : 0], 'id = :id', ['id' => $r['id']]); flash(__('Reason saved.')); }
    } elseif ($r && $act === 'toggle') {
        q("UPDATE route_reasons SET active = 1 - active WHERE id = ?", [$r['id']]);
        flash($r['active'] ? __('Reason switched off — route users no longer see it; past visits keep it.') : __('Reason switched on.'), $r['active'] ? 'warning' : 'success');
    } elseif ($r && ($act === 'up' || $act === 'down')) {   // swap with the neighbour
        $ids = array_map('intval', array_column(all("SELECT id FROM route_reasons WHERE type = ? ORDER BY sort, id", [$r['type']]), 'id'));
        $i = array_search((int) $r['id'], $ids, true); $j = $act === 'up' ? $i - 1 : $i + 1;
        if ($i !== false && isset($ids[$j])) {
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            foreach ($ids as $n => $id) q("UPDATE route_reasons SET sort = ? WHERE id = ?", [$n + 1, $id]);
        }
    }
    redirect('admin/route/reasons.php?type=' . ($r['type'] ?? $type));
}

$rows = all("SELECT * FROM route_reasons WHERE type = ? ORDER BY sort, id", [$type]);
$counts = array_column(all("SELECT type, SUM(active) n FROM route_reasons GROUP BY type"), 'n', 'type');
$hint = ['nocollect' => 'Asked at check-out when the customer owes money and nothing was collected.',
         'delay' => 'Asked at check-out when the visit took longer than the delay limit (Settings → Route collection).',
         'reject' => 'Picked by the admin when rejecting a collection; the route user sees it and corrects the entry.'][$type];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-chat-left-text"></i> Reasons</h4>
</div>
<ul class="nav nav-tabs mb-3">
  <?php foreach (ROUTE_REASON_TYPES as $t => $l): ?>
  <li class="nav-item"><a class="nav-link<?= $t === $type ? ' active' : '' ?>" href="?type=<?= $t ?>"><?= e($l) ?> <span class="badge text-bg-light"><?= (int) ($counts[$t] ?? 0) ?></span></a></li>
  <?php endforeach; ?>
</ul>
<div class="card" style="max-width:820px"><div class="card-body">
  <p class="small text-muted"><?= e($hint) ?> Every reason has an optional note.</p>
  <ul class="list-group mb-3">
    <?php foreach ($rows as $n => $r): ?>
    <li class="list-group-item<?= $r['active'] ? '' : ' text-muted bg-body-tertiary' ?>">
      <div class="d-flex align-items-center gap-2">
        <div class="btn-group-vertical btn-group-sm">
          <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="up"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <button class="btn btn-light py-0" <?= $n === 0 ? 'disabled' : '' ?> aria-label="Move up">↑</button></form>
          <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="down"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <button class="btn btn-light py-0" <?= $n === count($rows) - 1 ? 'disabled' : '' ?> aria-label="Move down">↓</button></form>
        </div>
        <form method="post" class="d-flex flex-grow-1 flex-wrap align-items-center gap-2 m-0"><?= csrf_field() ?>
          <input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
          <input class="form-control form-control-sm flex-grow-1" style="min-width:180px;max-width:360px" name="label" value="<?= e($r['label']) ?>" maxlength="120" required>
          <?php if ($type === 'nocollect'): ?>
          <div class="form-check m-0 small"><input class="form-check-input" type="checkbox" name="asks_date" value="1" id="ad<?= (int) $r['id'] ?>" <?= $r['asks_date'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="ad<?= (int) $r['id'] ?>">asks a date</label></div>
          <?php endif; ?>
          <button class="btn btn-sm btn-outline-primary">Save</button>
        </form>
        <form method="post" class="m-0"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
          <div class="form-check form-switch m-0" title="<?= $r['active'] ? 'On — switch off' : 'Off — switch on' ?>">
            <input class="form-check-input" type="checkbox" role="switch" <?= $r['active'] ? 'checked' : '' ?> onchange="this.form.submit()" aria-label="Active"></div></form>
      </div>
    </li>
    <?php endforeach; ?>
    <?php if (!$rows): ?><li class="list-group-item text-muted small">No reasons yet. Add the first one below.</li><?php endif; ?>
  </ul>
  <form method="post" class="d-flex flex-wrap gap-2 align-items-center"><?= csrf_field() ?>
    <input type="hidden" name="action" value="add"><input type="hidden" name="type" value="<?= e($type) ?>">
    <input class="form-control" style="max-width:360px" name="label" maxlength="120" placeholder="New reason" required>
    <?php if ($type === 'nocollect'): ?><div class="form-check m-0 small"><input class="form-check-input" type="checkbox" name="asks_date" value="1" id="adNew"><label class="form-check-label" for="adNew">asks a date</label></div><?php endif; ?>
    <button class="btn btn-primary"><i class="bi bi-plus-lg"></i> Add</button>
  </form>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php';
