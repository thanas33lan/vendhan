<?php
/**
 * Route collection → Weekly schedule (V061): route users × Mon–Sun, one route per cell; it repeats every week.
 * One-day changes (another route, or absent / leave) for the chosen week show as amber chips in the cells.
 *   ?week=<any date of the week>
 * Every change re-maps the user's customers (route_sync_parties()).
 */
$PAGE_TITLE = 'Weekly schedule';
$NAV = 'route_schedule';
require_once __DIR__ . '/../../includes/header.php';
need('route.schedule');

if (!route_ready()) {
    echo '<div class="alert alert-warning">The schedule needs the database update (migration V061). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

$validDate = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : '';
$anyDay = $validDate(get('week')) ?: today();
$monday = date('Y-m-d', strtotime($anyDay . ' -' . (date('N', strtotime($anyDay)) - 1) . ' days'));
$back = 'admin/route/schedule.php?week=' . $monday;
$users = route_users();
$userIds = array_map('intval', array_column($users, 'id'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $act = post('action');
    try {
        $routeOk = fn($rid) => $rid > 0 && one("SELECT id FROM routes WHERE id = ? AND active = 1", [$rid]);
        if ($act === 'grid_save') {
            $cells = (array) ($_POST['cell'] ?? []);
            foreach ($userIds as $uid) {
                q("DELETE FROM route_schedule WHERE user_id = ?", [$uid]);
                foreach ((array) ($cells[$uid] ?? []) as $wd => $rid) {
                    $wd = (int) $wd; $rid = (int) $rid;
                    if ($wd >= 1 && $wd <= 7 && $routeOk($rid)) q("INSERT INTO route_schedule (user_id, weekday, route_id) VALUES (?, ?, ?)", [$uid, $wd, $rid]);
                }
                q("UPDATE users SET route_any_customer = ? WHERE id = ?", [isset($_POST['any'][$uid]) ? 1 : 0, $uid]);
                route_sync_parties($uid);
            }
            flash(__('Weekly schedule saved — it repeats every week.'));
        } elseif ($act === 'override_add') {
            $uid = (int) post('user_id'); $day = $validDate(post('day')); $what = (string) post('what');
            if (!in_array($uid, $userIds, true)) throw new RuntimeException(__('Pick a route user.'));
            if ($day === '') throw new RuntimeException(__('Pick the date.'));
            if ($day < today()) throw new RuntimeException(__('Pick today or a later date.'));
            $absent = $what === 'absent';
            $rid = $absent ? null : (int) $what;
            if (!$absent && !$routeOk($rid)) throw new RuntimeException(__('Pick a route, or Absent / leave.'));
            q("INSERT INTO route_schedule_overrides (user_id, day, route_id, absent, note, created_by) VALUES (?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE route_id = VALUES(route_id), absent = VALUES(absent), note = VALUES(note), created_by = VALUES(created_by)",
              [$uid, $day, $rid, $absent ? 1 : 0, mb_substr(trim((string) post('note')), 0, 255) ?: null, (int) $U['id']]);
            route_sync_parties($uid);
            flash(__('Change for {date} saved.', ['date' => date('d-M-Y', strtotime($day))]));
            $back = 'admin/route/schedule.php?week=' . $day;
        } elseif ($act === 'override_del') {
            $uid = (int) post('user_id'); $day = $validDate(post('day'));
            q("DELETE FROM route_schedule_overrides WHERE user_id = ? AND day = ?", [$uid, $day]);
            route_sync_parties($uid);
            flash(__('Change removed — the weekly schedule applies on that day again.'), 'warning');
        }
    } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect($back);
}

$routes = all("SELECT id, name, area FROM routes WHERE active = 1 ORDER BY name");
$grid = [];
foreach (all("SELECT user_id, weekday, route_id FROM route_schedule") as $r) $grid[(int) $r['user_id']][(int) $r['weekday']] = (int) $r['route_id'];
$sunday = date('Y-m-d', strtotime($monday . ' +6 days'));
$over = [];
foreach (all("SELECT o.*, r.name AS route_name FROM route_schedule_overrides o LEFT JOIN routes r ON r.id = o.route_id WHERE o.day BETWEEN ? AND ?", [$monday, $sunday]) as $o)
    $over[(int) $o['user_id']][(int) date('N', strtotime($o['day']))] = $o;
$days = [];
for ($i = 0; $i < 7; $i++) $days[$i + 1] = date('Y-m-d', strtotime($monday . " +$i days"));
$wdNames = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
$prevW = date('Y-m-d', strtotime($monday . ' -7 days')); $nextW = date('Y-m-d', strtotime($monday . ' +7 days'));
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-calendar-week"></i> Weekly schedule</h4>
  <?php if (can('route.routes')): ?><a class="btn btn-light" href="<?= url('admin/route/routes.php') ?>"><i class="bi bi-signpost-split"></i> Routes</a><?php endif; ?>
</div>

<?php if (!$users): ?>
<div class="card"><div class="card-body text-center p-4">
  <div class="fs-1 text-muted"><i class="bi bi-person-walking"></i></div>
  <h5 class="mt-2">No route users yet</h5>
  <p class="text-muted mb-0">Tick "Route line collection role" on a role in Settings → Roles &amp; privileges, then give that role to the field staff's logins in Settings → Users.</p>
</div></div>
<?php elseif (!$routes): ?>
<div class="alert alert-light border">No active routes yet. <a href="<?= url('admin/route/routes.php?new=1') ?>">Make a route</a> first, then come back to plan the week.</div>
<?php else: ?>

<form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3 rs-week">
  <a class="btn btn-light" href="?week=<?= $prevW ?>" aria-label="Previous week">‹</a>
  <div class="fw-semibold">Week of <?= date('d-M-Y', strtotime($monday)) ?> – <?= date('d-M-Y', strtotime($sunday)) ?></div>
  <a class="btn btn-light" href="?week=<?= $nextW ?>" aria-label="Next week">›</a>
  <div style="width:170px"><input type="date" class="form-control form-control-sm" name="week" value="<?= $monday ?>" onchange="this.form.submit()"></div>
  <?php if ($monday !== date('Y-m-d', strtotime(today() . ' -' . (date('N') - 1) . ' days'))): ?><a class="btn btn-sm btn-link" href="?">This week</a><?php endif; ?>
</form>

<form method="post" class="card mb-3"><div class="card-body p-0">
  <?= csrf_field() ?><input type="hidden" name="action" value="grid_save">
  <div class="table-responsive"><table class="table table-sm align-middle mb-0 rs-grid">
    <thead><tr><th style="min-width:150px">Route user</th>
      <?php foreach ($days as $wd => $d): ?><th class="<?= $d === today() ? 'rs-today' : '' ?>" style="min-width:140px"><?= $wdNames[$wd] ?> <span class="small text-muted fw-normal"><?= date('d-M', strtotime($d)) ?></span></th><?php endforeach; ?>
      <th class="text-center" title="May visit customers not in today's plan" style="min-width:110px">Unplanned visits</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $uid = (int) $u['id']; ?>
      <tr><td class="fw-semibold"><?= e($u['name']) ?><div class="small text-muted fw-normal"><?= e($u['username']) ?></div></td>
        <?php foreach ($days as $wd => $d): $o = $over[$uid][$wd] ?? null; ?>
        <td class="<?= $d === today() ? 'rs-today' : '' ?>">
          <select class="form-select form-select-sm" name="cell[<?= $uid ?>][<?= $wd ?>]" aria-label="<?= e($u['name'] . ' ' . $wdNames[$wd]) ?>">
            <option value="">—</option>
            <?php foreach ($routes as $r): ?><option value="<?= (int) $r['id'] ?>" <?= ($grid[$uid][$wd] ?? 0) === (int) $r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach; ?>
          </select>
          <?php if ($o): ?>
          <span class="badge rs-chip mt-1" title="<?= e($o['note'] ?? '') ?>"><?= $wdNames[$wd] ?>: <?= $o['absent'] ? 'Leave' : e($o['route_name'] ?? '?') ?>
            <button type="submit" form="rsDel" class="btn-close btn-close-sm ms-1" style="font-size:.55rem" aria-label="Remove change"
              onclick="document.getElementById('rsDelU').value='<?= $uid ?>';document.getElementById('rsDelD').value='<?= $d ?>';return confirm(<?= e(json_encode(__('Remove this one-day change?'))) ?>)"></button></span>
          <?php endif; ?>
        </td>
        <?php endforeach; ?>
        <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input class="form-check-input" type="checkbox" role="switch" name="any[<?= $uid ?>]" value="1" <?= $u['route_any_customer'] ? 'checked' : '' ?> aria-label="May visit customers not in today's plan"></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3 border-top">
    <span class="small text-muted"><i class="bi bi-arrow-repeat"></i> The weekly schedule repeats every week. Amber chips are one-day changes for this week.</span>
    <button class="btn btn-primary"><i class="bi bi-check2"></i> Save schedule</button>
  </div>
</div></form>
<form method="post" id="rsDel"><?= csrf_field() ?><input type="hidden" name="action" value="override_del"><input type="hidden" name="user_id" id="rsDelU"><input type="hidden" name="day" id="rsDelD"></form>

<form method="post" class="card" style="max-width:820px"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="action" value="override_add">
  <h6 class="mb-1"><i class="bi bi-calendar-event"></i> Change one day</h6>
  <p class="small text-muted mb-3">A different route, or absent / leave, for one date. Absent days do not count as missed visits.</p>
  <div class="row g-2 align-items-end">
    <div class="col-sm-3"><label class="form-label small mb-1">Route user</label>
      <select class="form-select" name="user_id" required><option value="">Pick…</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-sm-3"><label class="form-label small mb-1">Date</label><input type="date" class="form-control" name="day" value="<?= max(today(), $monday) ?>" required></div>
    <div class="col-sm-3"><label class="form-label small mb-1">Route</label>
      <select class="form-select" name="what" required><option value="">Pick…</option><option value="absent">Absent / leave</option>
        <?php foreach ($routes as $r): ?><option value="<?= (int) $r['id'] ?>"><?= e($r['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-sm-3"><label class="form-label small mb-1">Note</label><input class="form-control" name="note" maxlength="255"></div>
    <div class="col-12"><button class="btn btn-outline-primary"><i class="bi bi-plus-lg"></i> Save change</button></div>
  </div>
</div></form>
<?php endif; ?>
<style>
.rs-chip { background: var(--bs-warning-bg-subtle); color: var(--bs-warning-text-emphasis); border: 1px solid var(--bs-warning-border-subtle); font-weight: 500; display: inline-flex; align-items: center; }
.rs-today { background: var(--bs-primary-bg-subtle) !important; }
</style>
<?php require_once __DIR__ . '/../../includes/footer.php';
