<?php
/**
 * Route collection → Live map (V064): every route user on duty today — last GPS point on the map (Leaflet + OpenStreetMap),
 * green = moving, amber = idle over 15 min, grey = no signal over 10 min; the list shows last seen, battery, the customer
 * they are at and visits done. Refreshes every 60 s (?json=1). A name opens that user's day timeline.
 */
$PAGE_TITLE = 'Live Map';
$NAV = 'route_live';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/route_tracking.php';
need('route.live');

if (!rt_ready()) {
    echo '<div class="alert alert-warning">The live map needs the database update (migration V064). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if (isset($_GET['json'])) {
    $L = rt_live();
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    exit(json_encode(['ok' => true, 'now' => date('Y-m-d H:i:s'), 'users' => $L], JSON_UNESCAPED_UNICODE));
}
$L = rt_live();
?>
<div class="d-flex flex-wrap align-items-end gap-2 mb-3">
  <div class="me-auto"><h4 class="mb-0"><i class="bi bi-geo-alt"></i> Live map</h4>
    <div class="text-muted small">Route users on duty today · refreshes every minute · <span id="lvAt"><?= e(date('h:i a')) ?></span></div></div>
  <div class="small d-flex gap-3"><span><span class="lv-dot moving"></span> Moving</span><span><span class="lv-dot idle"></span> Idle 15+ min</span><span><span class="lv-dot lost"></span> No signal 10+ min</span></div>
</div>
<div class="row g-3">
  <div class="col-lg-4"><div class="card"><div class="list-group list-group-flush" id="lvList"></div></div></div>
  <div class="col-lg-8"><div class="card"><div id="lvMap" style="height:70vh;min-height:380px;border-radius:var(--bs-card-border-radius)"></div></div></div>
</div>
<style>
.lv-dot{display:inline-block;width:11px;height:11px;border-radius:50%;vertical-align:middle;background:#9ca3af}
.lv-dot.moving{background:#16a34a}.lv-dot.idle{background:#f59e0b}.lv-dot.lost,.lv-dot.off{background:#9ca3af}
.lv-pin{width:34px;height:34px;border-radius:50%;color:#fff;font-weight:700;display:flex;align-items:center;justify-content:center;border:3px solid #fff;box-shadow:0 2px 6px rgba(0,0,0,.35)}
.lv-pin.moving{background:#16a34a}.lv-pin.idle{background:#f59e0b}.lv-pin.lost,.lv-pin.off{background:#9ca3af}
</style>
<?php
$FOOT_JS = ($FOOT_JS ?? '') . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(() => {
  const TL = ' . json_encode(url('admin/route/timeline.php')) . ', JS = ' . json_encode(url('admin/route/live.php') . '?json=1') . ';
  const map = L.map("lvMap").setView([' . json_encode((float) setting('route_map_lat', '8.97')) . ', ' . json_encode((float) setting('route_map_lng', '77.42')) . '], 11);
  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {maxZoom: 19, attribution: "&copy; OpenStreetMap"}).addTo(map);
  const layer = L.layerGroup().addTo(map); let fitted = false;
  const esc = s => String(s ?? "").replace(/[&<>"]/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", "\"": "&quot;"}[c]));
  const ago = at => { const m = Math.max(0, Math.round((Date.now() - new Date(at.replace(" ", "T"))) / 60000)); return m < 1 ? "just now" : m < 60 ? m + " min ago" : Math.floor(m / 60) + " h " + (m % 60) + " min ago"; };
  const label = {moving: "Moving", idle: "Idle", lost: "No signal", off: "Day ended"};
  const draw = users => {
    layer.clearLayers(); const pts = [];
    document.getElementById("lvList").innerHTML = users.length ? users.map(u => `<a class="list-group-item list-group-item-action" href="${TL}?user=${u.user_id}" data-u="${u.user_id}">
      <div class="d-flex align-items-center gap-2"><span class="lv-dot ${u.state}"></span><strong class="me-auto">${esc(u.name)}</strong><small class="text-muted">${label[u.state]}</small></div>
      <div class="small text-muted">${u.last ? "Seen " + ago(u.last.at) + (u.last.battery != null ? " · battery " + u.last.battery + "%" : "") : "No location yet"}${u.at_customer ? " · at " + esc(u.at_customer) : ""}</div>
      <div class="small text-muted">${esc(u.route || "No route")} · ${u.visited} of ${u.stops} visited</div></a>`).join("")
      : `<div class="list-group-item text-muted">Nobody has started the day yet.</div>`;
    users.forEach(u => {
      if (!u.last) return;
      const ll = [u.last.lat, u.last.lng]; pts.push(ll);
      L.marker(ll, {icon: L.divIcon({className: "", html: `<div class="lv-pin ${u.state}">${esc(u.name.slice(0, 1).toUpperCase())}</div>`, iconSize: [34, 34], iconAnchor: [17, 17]})})
        .bindPopup(`<b>${esc(u.name)}</b><br>${label[u.state]} · ${ago(u.last.at)}${u.at_customer ? "<br>At " + esc(u.at_customer) : ""}<br><a href="${TL}?user=${u.user_id}">Day timeline ›</a>`).addTo(layer);
    });
    if (pts.length && !fitted) { map.fitBounds(pts, {padding: [40, 40], maxZoom: 15}); fitted = true; }
  };
  draw(' . json_encode($L, JSON_UNESCAPED_UNICODE) . ');
  setInterval(async () => {
    try { const r = await (await fetch(JS, {cache: "no-store"})).json(); if (r.ok) { draw(r.users); document.getElementById("lvAt").textContent = new Date().toLocaleTimeString([], {hour: "2-digit", minute: "2-digit"}); } } catch (e) {}
  }, 60000);
})();
</script>';
require_once __DIR__ . '/../../includes/footer.php';
