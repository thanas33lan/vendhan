<?php
/**
 * Route collection → Day timeline (V064): one route user's day — the GPS path on the map (Leaflet + OpenStreetMap) and,
 * on the left, Start Day → each visit (in, minutes, selfie, collected, reasons) → idle stops → End Day, in time order.
 * Totals: km (good GPS points only), time on duty, visits done / planned / missed, collected.
 *   ?user=<id>&date=YYYY-MM-DD        ?selfie=<route_files id>  the check-in selfie
 */
$PAGE_TITLE = 'Day Timeline';
$NAV = 'route_live';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/route_tracking.php';
need('route.live');

if (!rt_ready()) {
    echo '<div class="alert alert-warning">The timeline needs the database update (migration V064). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if (isset($_GET['selfie'])) {
    $f = one("SELECT f.data FROM route_files f JOIN visits v ON v.selfie_id = f.id WHERE f.id = ? AND f.kind = 'selfie'", [(int) get('selfie')]);
    while (ob_get_level()) ob_end_clean();
    if (!$f) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=3600');
    exit($f['data']);
}
$users = route_users();
$uid = (int) get('user') ?: (int) ($users[0]['id'] ?? 0);
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) get('date')) ? get('date') : today();
if ($date > today()) $date = today();
$T = $uid ? rt_timeline($uid, $date) : null;
$t = fn(?string $at) => $at ? date('h:i a', strtotime($at)) : '';
$dur = fn(int $m) => $m >= 60 ? intdiv($m, 60) . ' h ' . sprintf('%02d', $m % 60) . ' min' : $m . ' min';
$step = fn(int $n) => url('admin/route/timeline.php') . '?user=' . $uid . '&date=' . date('Y-m-d', strtotime($date . ($n > 0 ? ' +1 day' : ' -1 day')));

// the day's events in time order
$ev = [];
if ($T && $T['day']) {
    $ev[] = ['at' => $T['day']['started_at'], 'kind' => 'start'];
    foreach ($T['visits'] as $v) $ev[] = ['at' => $v['in_at'], 'kind' => 'visit', 'v' => $v];
    foreach ($T['idle'] as $i) {   // an idle stop during a visit is just the visit
        $inVisit = false;
        foreach ($T['visits'] as $v) if ($i['from'] >= $v['in_at'] && $i['from'] <= ($v['out_at'] ?? '9999')) { $inVisit = true; break; }
        if (!$inVisit) $ev[] = ['at' => $i['from'], 'kind' => 'idle', 'i' => $i];
    }
    if ($T['day']['ended_at']) $ev[] = ['at' => $T['day']['ended_at'], 'kind' => 'end'];
    usort($ev, fn($a, $b) => strcmp($a['at'], $b['at']));
}
?>
<nav class="small mb-2"><a href="<?= url('admin/route/live.php') ?>">Live map</a> › Day timeline</nav>
<form class="d-flex flex-wrap align-items-end gap-2 mb-3" method="get">
  <div class="me-auto"><h4 class="mb-0"><i class="bi bi-clock-history"></i> Day timeline</h4></div>
  <div><label class="form-label small mb-1">Route user</label><select name="user" class="form-select" onchange="this.form.submit()">
    <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"<?= $uid === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label small mb-1">Date</label><div class="input-group flex-nowrap">
    <a class="btn btn-outline-secondary" href="<?= e($step(-1)) ?>" title="Day before">‹</a>
    <input type="date" name="date" class="form-control" value="<?= e($date) ?>" max="<?= e(today()) ?>" onchange="this.form.submit()">
    <a class="btn btn-outline-secondary<?= $date >= today() ? ' disabled' : '' ?>" href="<?= e($step(1)) ?>" title="Day after">›</a></div></div>
</form>

<?php if (!$users): ?><div class="alert alert-info">No route users yet.</div>
<?php elseif (!$T['day']): ?><div class="alert alert-info"><?= e((string) scalar("SELECT name FROM users WHERE id = ?", [$uid])) ?> did not start a day on <?= e(date('d-M-Y', strtotime($date))) ?>.</div>
<?php else: $S = $T['totals']; ?>
<div class="row g-2 mb-3 text-center">
  <div class="col-6 col-md"><div class="card"><div class="card-body py-2"><div class="small text-muted">Travelled</div><div class="fs-5 fw-semibold"><?= e(rtrim(rtrim(number_format($S['km'], 1), '0'), '.')) ?> km</div></div></div></div>
  <div class="col-6 col-md"><div class="card"><div class="card-body py-2"><div class="small text-muted">On duty</div><div class="fs-5 fw-semibold"><?= e($dur($S['duty_min'])) ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card"><div class="card-body py-2"><div class="small text-muted">Visits</div><div class="fs-5 fw-semibold"><?= $S['done'] ?> / <?= $S['planned'] ?></div></div></div></div>
  <div class="col-6 col-md"><div class="card"><div class="card-body py-2"><div class="small text-muted">Missed</div><div class="fs-5 fw-semibold<?= $S['missed'] ? ' text-danger' : '' ?>"><?= $S['missed'] ?></div></div></div></div>
  <div class="col-12 col-md"><div class="card"><div class="card-body py-2"><div class="small text-muted">Collected</div><div class="fs-5 fw-semibold text-success"><?= inr($S['collected']) ?></div></div></div></div>
</div>
<div class="row g-3">
  <div class="col-lg-5"><div class="card"><div class="card-body tl">
  <?php foreach ($ev as $k => $x): ?>
    <div class="tl-item tl-<?= $x['kind'] ?>"<?= $x['kind'] === 'visit' && $x['v']['lat'] !== null ? ' data-ll="' . $x['v']['lat'] . ',' . $x['v']['lng'] . '"' : ($x['kind'] === 'idle' ? ' data-ll="' . $x['i']['lat'] . ',' . $x['i']['lng'] . '"' : '') ?>>
      <div class="tl-time"><?= e($t($x['at'])) ?></div>
      <?php if ($x['kind'] === 'start'): ?><div class="fw-semibold">Start Day</div><div class="small text-muted"><?= e($T['day']['route_name'] ?: 'No route') ?></div>
      <?php elseif ($x['kind'] === 'end'): ?><div class="fw-semibold">End Day<?= $T['day']['auto_ended'] ? ' <span class="badge bg-light text-dark border">automatic</span>' : '' ?></div>
      <?php elseif ($x['kind'] === 'idle'): ?><div class="fw-semibold text-warning-emphasis">Idle <?= e($dur($x['i']['minutes'])) ?></div><div class="small text-muted">until <?= e($t($x['i']['to'])) ?></div>
      <?php else: $v = $x['v']; ?>
        <div class="d-flex gap-2">
          <?php if ($v['selfie_id']): ?><a href="?selfie=<?= $v['selfie_id'] ?>" target="_blank"><img src="?selfie=<?= $v['selfie_id'] ?>" alt="Selfie" class="rounded border" style="width:46px;height:46px;object-fit:cover" loading="lazy"></a><?php endif; ?>
          <div><a class="fw-semibold" href="<?= url('admin/customers/view.php?id=' . $v['customer_id']) ?>"><?= e($v['customer']) ?></a>
            <div class="small text-muted"><?= e($dur($v['minutes'])) ?><?= $v['out_at'] ? ' · out ' . e($t($v['out_at'])) . ($v['out_mode'] === 'auto' ? ' (left the place)' : ($v['out_mode'] === 'day_end' ? ' (End Day)' : '')) : ' · still there' ?>
              <?= $v['distance_m'] !== null ? ' · ' . (int) $v['distance_m'] . ' m from the shop' : '' ?></div>
            <?= $v['collected'] > 0 ? '<div class="small text-success fw-semibold">Collected ' . inr($v['collected']) . '</div>' : '' ?>
            <?= $v['nocollect'] ? '<div class="small text-danger">No collection: ' . e($v['nocollect']) . '</div>' : '' ?>
            <?= $v['delay'] ? '<div class="small text-warning-emphasis">Delay: ' . e($v['delay']) . '</div>' : '' ?></div>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div></div></div>
  <div class="col-lg-7"><div class="card"><div id="tlMap" style="height:72vh;min-height:380px;border-radius:var(--bs-card-border-radius)"></div></div>
    <div class="small text-muted mt-1"><?= count($T['points']) ?> GPS points<?= $T['points'] ? '' : ' — the phone sent no location (location off, or app 1.47 not installed yet)' ?></div></div>
</div>
<style>
.tl{position:relative;padding-left:22px}.tl:before{content:"";position:absolute;left:8px;top:6px;bottom:6px;width:2px;background:var(--bs-border-color)}
.tl-item{position:relative;padding:0 0 14px 8px;cursor:default}.tl-item:before{content:"";position:absolute;left:-19px;top:4px;width:12px;height:12px;border-radius:50%;background:var(--bs-primary);border:2px solid var(--bs-body-bg)}
.tl-idle:before{background:#f59e0b}.tl-start:before,.tl-end:before{background:#111827}.tl-item[data-ll]{cursor:pointer}.tl-time{font-size:.78rem;color:var(--bs-secondary-color)}
</style>
<?php
$FOOT_JS = ($FOOT_JS ?? '') . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(() => {
  const P = ' . json_encode(array_values(array_filter($T['points'], fn($p) => $p[3] === null || $p[3] <= RT_BAD_ACCURACY))) . ', V = ' . json_encode(array_values(array_filter($T['visits'], fn($v) => $v['lat'] !== null))) . ', I = ' . json_encode($T['idle']) . ';
  const map = L.map("tlMap");
  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {maxZoom: 19, attribution: "&copy; OpenStreetMap"}).addTo(map);
  const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;"}[c]));
  const all = [];
  if (P.length) { const line = P.map(p => [p[0], p[1]]); L.polyline(line, {color: "#1d4ed8", weight: 4, opacity: .75}).addTo(map); all.push(...line);
    L.circleMarker(line[0], {radius: 7, color: "#111827", fillColor: "#16a34a", fillOpacity: 1}).bindTooltip("Start").addTo(map);
    L.circleMarker(line[line.length - 1], {radius: 7, color: "#111827", fillColor: "#dc2626", fillOpacity: 1}).bindTooltip("Last point").addTo(map); }
  V.forEach((v, i) => { L.marker([v.lat, v.lng], {icon: L.divIcon({className: "", html: `<div style="background:#1d4ed8;color:#fff;border-radius:50%;width:26px;height:26px;display:flex;align-items:center;justify-content:center;font-weight:700;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.4)">${i + 1}</div>`, iconSize: [26, 26], iconAnchor: [13, 13]})})
    .bindPopup(`<b>${esc(v.customer)}</b><br>${v.minutes} min${v.collected > 0 ? "<br>Collected ₹" + v.collected : ""}`).addTo(map); all.push([v.lat, v.lng]); });
  I.forEach(i => { L.circleMarker([i.lat, i.lng], {radius: 9, color: "#f59e0b", fillColor: "#fde68a", fillOpacity: .9}).bindTooltip("Idle " + i.minutes + " min").addTo(map); all.push([i.lat, i.lng]); });
  if (all.length) map.fitBounds(all, {padding: [30, 30], maxZoom: 16}); else map.setView([8.97, 77.42], 11);
  document.querySelectorAll(".tl-item[data-ll]").forEach(el => el.addEventListener("click", () => map.setView(el.dataset.ll.split(",").map(Number), 17)));
})();
</script>';
endif;
require_once __DIR__ . '/../../includes/footer.php';
