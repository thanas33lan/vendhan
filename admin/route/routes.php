<?php
/**
 * Route collection → Routes (V061): a route = customers in visiting order, shown on a map (Leaflet + OpenStreetMap).
 *   ?id=<route>  edit that route    ?new=1  a new route    ?find=<text>  JSON: customers to add (name / phone / address)
 * "Add many customers" = the two-panel bulk picker (assets/js/dual-pick.js), recently used first.
 * Saving a route re-maps the customers of every route user who visits it (route_sync_parties()).
 */
$PAGE_TITLE = 'Routes';
$NAV = 'route_routes';
require_once __DIR__ . '/../../includes/header.php';
need('route.routes');

if (!route_ready()) {
    echo '<div class="alert alert-warning">Routes need the database update (migration V061). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

if (isset($_GET['find'])) {   // customer search for "Add customer"
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    $t = '%' . trim((string) get('find')) . '%';
    exit(json_encode(all("SELECT id, name, phone, address, latitude AS lat, longitude AS lng FROM customers
        WHERE active = 1 AND (name LIKE ? OR phone LIKE ? OR address LIKE ?) ORDER BY name LIMIT 30", [$t, $t, $t]), JSON_UNESCAPED_UNICODE));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $id = (int) post('id');
    try {
        if (post('action') !== 'route_save') throw new RuntimeException('Unknown action.');
        $name = mb_substr(trim((string) post('name')), 0, 100);
        if ($name === '') throw new RuntimeException(__('Type the route name.'));
        if (one("SELECT id FROM routes WHERE name = ? AND id <> ?", [$name, $id])) throw new RuntimeException(__('A route with this name already exists.'));
        $row = ['name' => $name, 'area' => mb_substr(trim((string) post('area')), 0, 120) ?: null,
                'notes' => mb_substr(trim((string) post('notes')), 0, 400) ?: null, 'active' => post('active') ? 1 : 0];
        if ($id) {
            if (!one("SELECT id FROM routes WHERE id = ?", [$id])) throw new RuntimeException('Route not found.');
            update('routes', $row, 'id = :id', ['id' => $id]);
        } else $id = insert('routes', $row + ['created_by' => (int) $U['id']]);
        // the stops come as one field [[customer, radius], …]: a field per stop would stop at PHP's max_input_vars (1000)
        $rows = [];
        if (isset($_POST['stops'])) {
            $stopsIn = json_decode((string) $_POST['stops'], true);
            if (!is_array($stopsIn)) throw new RuntimeException(__('The customers of the route did not arrive. Please save again.'));
            foreach ($stopsIn as $r) if (is_array($r)) $rows[] = [(int) ($r[0] ?? 0), $r[1] ?? null];
        } else foreach ((array) ($_POST['cust'] ?? []) as $n => $cid) $rows[] = [(int) $cid, $_POST['radius'][$n] ?? null];
        route_save_customers($id, $rows);
        flash(__('Route "{name}" saved with {n} customer(s).', ['name' => e($name), 'n' => count(array_filter($rows, fn($r) => $r[0] > 0))]));
        redirect('admin/route/routes.php?id=' . $id);
    } catch (RuntimeException $e) {
        flash(e($e->getMessage()), 'danger');
        redirect('admin/route/routes.php' . ($id ? '?id=' . $id : '?new=1'));
    }
}

$routes = all("SELECT r.*, (SELECT COUNT(*) FROM route_customers rc WHERE rc.route_id = r.id) AS n,
                      (SELECT COUNT(DISTINCT s.user_id) FROM route_schedule s WHERE s.route_id = r.id) AS users
               FROM routes r ORDER BY r.active DESC, r.name");
$sel = null;
foreach ($routes as $r) if ((int) $r['id'] === (int) get('id')) $sel = $r;
if (!$sel && !get('new') && $routes) $sel = $routes[0];
$stops = $sel ? all("SELECT c.id, c.name, c.phone, c.address, c.latitude AS lat, c.longitude AS lng, rc.radius_m
                     FROM route_customers rc JOIN customers c ON c.id = rc.customer_id WHERE rc.route_id = ? ORDER BY rc.seq", [$sel['id']]) : [];
$radiusDef = (int) route_setting('route_radius_m');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-signpost-split"></i> Routes</h4>
  <div class="d-flex gap-2">
    <?php if (can('route.schedule')): ?><a class="btn btn-light" href="<?= url('admin/route/schedule.php') ?>"><i class="bi bi-calendar-week"></i> Schedule</a><?php endif; ?>
    <a class="btn btn-primary" href="?new=1"><i class="bi bi-plus-lg"></i> New route</a>
  </div>
</div>

<div class="row g-3 rt">
  <div class="col-xl-2 col-lg-3">
    <div class="list-group rt-routes">
      <?php foreach ($routes as $r): ?>
      <a class="list-group-item list-group-item-action<?= $sel && $r['id'] === $sel['id'] ? ' active' : '' ?>" href="?id=<?= (int) $r['id'] ?>">
        <div class="fw-semibold text-truncate"><?= e($r['name']) ?><?php if (!$r['active']): ?> <span class="badge text-bg-secondary">off</span><?php endif; ?></div>
        <div class="small opacity-75 text-truncate"><?= $r['area'] ? e($r['area']) . ' · ' : '' ?><?= (int) $r['n'] ?> stops · <?= (int) $r['users'] ?> user(s)</div>
      </a>
      <?php endforeach; ?>
      <?php if (!$routes): ?><div class="list-group-item text-muted small">No routes yet. Make the first one: name it, add its customers in visiting order.</div><?php endif; ?>
    </div>
  </div>

  <div class="col-xl-5 col-lg-9">
    <form method="post" class="card" id="rtForm"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="route_save"><input type="hidden" name="id" value="<?= (int) ($sel['id'] ?? 0) ?>">
      <div class="row g-2">
        <div class="col-sm-6"><label class="form-label small mb-1">Route name <span class="text-danger">*</span></label>
          <input class="form-control" name="name" maxlength="100" required value="<?= e($sel['name'] ?? '') ?>" placeholder="e.g. Surandai"></div>
        <div class="col-sm-6"><label class="form-label small mb-1">Area / beat</label>
          <input class="form-control" name="area" maxlength="120" value="<?= e($sel['area'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label small mb-1">Notes</label>
          <input class="form-control" name="notes" maxlength="400" value="<?= e($sel['notes'] ?? '') ?>"></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="active" value="1" id="rtActive" <?= !$sel || $sel['active'] ? 'checked' : '' ?>>
          <label class="form-check-label" for="rtActive">Active</label></div></div>
      </div>
      <hr>
      <div class="d-flex justify-content-between align-items-center mb-2">
        <h6 class="mb-0">Customers in visiting order <span class="badge text-bg-light" id="rtCount"><?= count($stops) ?></span></h6>
        <span class="small text-muted">Drag <i class="bi bi-grip-vertical"></i> or use ↑ ↓ to reorder</span>
      </div>
      <div class="d-flex gap-2"><div class="flex-grow-1 min-w-0"><select id="rtAdd" placeholder="Add customer — type a name, phone or place"></select></div>
        <button type="button" class="btn btn-outline-primary text-nowrap" id="rtBulk"><i class="bi bi-ui-checks"></i> Add many</button></div>
      <ul class="list-group mt-2 rt-stops" id="rtStops">
        <?php foreach ($stops as $c): ?>
        <li class="list-group-item rt-stop" draggable="true" data-id="<?= (int) $c['id'] ?>" data-lat="<?= e($c['lat']) ?>" data-lng="<?= e($c['lng']) ?>">
          <input type="hidden" name="cust[]" value="<?= (int) $c['id'] ?>">
          <div class="d-flex align-items-center gap-2">
            <i class="bi bi-grip-vertical rt-grip text-muted"></i><span class="rt-no badge rounded-pill text-bg-primary"></span>
            <div class="flex-grow-1 min-w-0"><div class="fw-semibold text-truncate" translate="no"><?= e($c['name']) ?></div>
              <div class="small text-muted text-truncate"><?= e(trim(($c['phone'] ?: '') . ($c['address'] ? ' · ' . $c['address'] : ''), ' ·')) ?></div>
              <?php if ($c['lat'] === null): ?><span class="badge text-bg-warning rt-noloc"><i class="bi bi-geo-alt"></i> No location</span><?php endif; ?></div>
            <div class="input-group input-group-sm rt-radius" title="Check-in radius (empty = <?= $radiusDef ?> m)"><input class="form-control" type="number" min="10" max="5000" name="radius[]" value="<?= e($c['radius_m']) ?>" placeholder="<?= $radiusDef ?>"><span class="input-group-text">m</span></div>
            <div class="btn-group-vertical btn-group-sm"><button type="button" class="btn btn-light py-0 rt-up" aria-label="Up">↑</button><button type="button" class="btn btn-light py-0 rt-down" aria-label="Down">↓</button></div>
            <button type="button" class="btn btn-sm btn-outline-danger rt-del" title="Remove from route" aria-label="Remove"><i class="bi bi-x-lg"></i></button>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
      <div class="text-muted small mt-2" id="rtEmpty"<?= $stops ? ' hidden' : '' ?>>No customers yet. Add them above in the order the route user visits them.</div>
      <div class="small text-muted mt-2"><i class="bi bi-info-circle"></i> A customer without a location can be added; the route user saves it at the first visit, after that only the admin can change it.</div>
      <button class="btn btn-primary w-100 mt-3"><i class="bi bi-check2"></i> Save route</button>
    </div></form>
  </div>

  <div class="col-xl-5 col-lg-12">
    <div class="card rt-mapcard"><div class="card-body p-2">
      <div id="rtMap" style="height:560px;border-radius:.5rem"></div>
      <div class="small text-muted px-1 pt-2" id="rtMapNote"></div>
    </div></div>
  </div>
</div>

<div class="modal fade" id="rtModal" tabindex="-1" aria-labelledby="rtModalT">
  <div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
    <div class="modal-header py-2"><h6 class="modal-title" id="rtModalT"><i class="bi bi-ui-checks"></i> Customers of this route</h6><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div id="rtPick"></div></div>
    <div class="modal-footer py-2"><span class="small text-muted me-auto">New customers go to the end of the route; change the visiting order afterwards, then save the route.</span>
      <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="rtPickOk" disabled><i class="bi bi-check2"></i> Use these customers</button></div>
  </div></div>
</div>

<template id="rtTpl">
  <li class="list-group-item rt-stop" draggable="true">
    <input type="hidden" name="cust[]">
    <div class="d-flex align-items-center gap-2">
      <i class="bi bi-grip-vertical rt-grip text-muted"></i><span class="rt-no badge rounded-pill text-bg-primary"></span>
      <div class="flex-grow-1 min-w-0"><div class="fw-semibold text-truncate rt-name" translate="no"></div><div class="small text-muted text-truncate rt-sub"></div></div>
      <div class="input-group input-group-sm rt-radius" title="Check-in radius (empty = <?= $radiusDef ?> m)"><input class="form-control" type="number" min="10" max="5000" name="radius[]" placeholder="<?= $radiusDef ?>"><span class="input-group-text">m</span></div>
      <div class="btn-group-vertical btn-group-sm"><button type="button" class="btn btn-light py-0 rt-up" aria-label="Up">↑</button><button type="button" class="btn btn-light py-0 rt-down" aria-label="Down">↓</button></div>
      <button type="button" class="btn btn-sm btn-outline-danger rt-del" title="Remove from route" aria-label="Remove"><i class="bi bi-x-lg"></i></button>
    </div>
  </li>
</template>
<style>
.rt-stop.active { background: var(--bs-primary-bg-subtle); }
.rt-stop.dragging { opacity: .5; }
.rt-grip { cursor: grab; font-size: 1.1rem; }
.rt-radius { width: 105px; flex: none; }
.rt-no { min-width: 1.8rem; }
.rt-stops { max-height: 520px; overflow: auto; }
.rt-pin { background: var(--bs-primary); color: #fff; border: 2px solid #fff; border-radius: 50%; width: 26px; height: 26px; display: flex; align-items: center; justify-content: center; font: 600 12px/1 system-ui; box-shadow: 0 1px 4px rgba(0,0,0,.4); }
.rt-pin.on { background: var(--bs-warning); color: #000; transform: scale(1.25); }
@media (max-width: 575px) { .rt-radius { width: 84px; } }
</style>
<?php
$FOOT_JS = ($FOOT_JS ?? '') . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css">
<script src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="' . url('assets/js/dual-pick.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/dual-pick.js') . '"></script>
<script>
(() => {
  const list = document.getElementById("rtStops"), tpl = document.getElementById("rtTpl");
  const T = s => (window.t ? window.t(s) : s);
  let map = null, layer = null, markers = {};
  // ---- numbering, empty note, map pins
  function renumber() {
    const rows = [...list.querySelectorAll(".rt-stop")];
    rows.forEach((li, i) => li.querySelector(".rt-no").textContent = i + 1);
    document.getElementById("rtCount").textContent = rows.length;
    document.getElementById("rtEmpty").hidden = rows.length > 0;
    drawMap();
  }
  function drawMap() {
    if (!window.L) return;
    if (!map) {
      map = L.map("rtMap", { scrollWheelZoom: false }).setView([11.0, 78.5], 7);   // Tamil Nadu until the shops are known
      L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", { maxZoom: 19, attribution: "&copy; OpenStreetMap contributors" }).addTo(map);
      map.on("focus", () => map.scrollWheelZoom.enable()); map.on("blur", () => map.scrollWheelZoom.disable());
      layer = L.featureGroup().addTo(map);
    }
    layer.clearLayers(); markers = {};
    const pts = [];
    let noLoc = 0;
    list.querySelectorAll(".rt-stop").forEach((li, i) => {
      const lat = parseFloat(li.dataset.lat), lng = parseFloat(li.dataset.lng), name = li.querySelector(".fw-semibold").textContent;
      if (isNaN(lat) || isNaN(lng)) { noLoc++; return; }
      const m = L.marker([lat, lng], { icon: L.divIcon({ className: "", html: `<div class="rt-pin">${i + 1}</div>`, iconSize: [26, 26], iconAnchor: [13, 13] }) })
        .bindTooltip((i + 1) + ". " + name.replace(/[&<>]/g, c => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;" }[c]))).addTo(layer);
      m.on("click", () => pick(li.dataset.id, false));
      markers[li.dataset.id] = m; pts.push([lat, lng]);
    });
    if (pts.length > 1) L.polyline(pts, { color: "#3b82f6", weight: 2, dashArray: "4 6" }).addTo(layer);
    if (pts.length) map.fitBounds(layer.getBounds().pad(0.2), { maxZoom: 15 });
    document.getElementById("rtMapNote").textContent = noLoc ? noLoc + " " + T("customer(s) without a location are not on the map.") : "";
  }
  // row <-> pin highlight
  function pick(id, fromList) {
    list.querySelectorAll(".rt-stop").forEach(li => li.classList.toggle("active", li.dataset.id === id));
    Object.entries(markers).forEach(([k, m]) => m.getElement()?.firstChild?.classList.toggle("on", k === id));
    const m = markers[id];
    if (fromList && m) map.panTo(m.getLatLng());
    if (!fromList) list.querySelector(`.rt-stop[data-id="${id}"]`)?.scrollIntoView({ block: "nearest", behavior: "smooth" });
  }
  list.addEventListener("click", ev => {
    const li = ev.target.closest(".rt-stop"); if (!li) return;
    if (ev.target.closest(".rt-del")) { li.remove(); renumber(); return; }
    if (ev.target.closest(".rt-up")) { li.previousElementSibling && list.insertBefore(li, li.previousElementSibling); renumber(); return; }
    if (ev.target.closest(".rt-down")) { li.nextElementSibling && list.insertBefore(li.nextElementSibling, li); renumber(); return; }
    if (!ev.target.closest("input,button")) pick(li.dataset.id, true);
  });
  // drag to reorder (HTML5)
  let drag = null;
  list.addEventListener("dragstart", ev => { drag = ev.target.closest(".rt-stop"); drag?.classList.add("dragging"); ev.dataTransfer.effectAllowed = "move"; });
  list.addEventListener("dragend", () => { drag?.classList.remove("dragging"); drag = null; renumber(); });
  list.addEventListener("dragover", ev => {
    if (!drag) return; ev.preventDefault();
    const after = [...list.querySelectorAll(".rt-stop:not(.dragging)")].find(li => { const b = li.getBoundingClientRect(); return ev.clientY < b.top + b.height / 2; });
    after ? list.insertBefore(drag, after) : list.appendChild(drag);
  });
  // add a customer (search)
  function addStop(c, many) {
    if (list.querySelector(`.rt-stop[data-id="${c.id}"]`)) { pick(String(c.id), true); return; }
    const li = tpl.content.firstElementChild.cloneNode(true);
    li.dataset.id = c.id; li.dataset.lat = c.lat ?? ""; li.dataset.lng = c.lng ?? "";
    li.querySelector("input[name=\'cust[]\']").value = c.id;
    li.querySelector(".rt-name").textContent = c.name;
    li.querySelector(".rt-sub").textContent = [c.phone, c.address].filter(Boolean).join(" · ");
    if (c.lat === null) li.querySelector(".rt-sub").insertAdjacentHTML("afterend", `<span class="badge text-bg-warning rt-noloc"><i class="bi bi-geo-alt"></i> ${T("No location")}</span>`);
    list.appendChild(li);
    if (!many) { renumber(); pick(String(c.id), true); }
  }
  // the stops are sent as one field, however many there are
  document.getElementById("rtForm").addEventListener("formdata", ev => {
    ev.formData.delete("cust[]"); ev.formData.delete("radius[]");
    ev.formData.set("stops", JSON.stringify([...list.querySelectorAll(".rt-stop")].map(li => [+li.dataset.id, li.querySelector(".rt-radius input").value])));
  });
  // add / remove many (two panels)
  const pickBox = document.getElementById("rtPick"), pickOk = document.getElementById("rtPickOk");
  let pool = null, dual = null;
  document.getElementById("rtBulk").addEventListener("click", async () => {
    const modal = bootstrap.Modal.getOrCreateInstance("#rtModal");
    pickOk.disabled = true; pickBox.className = ""; pickBox.innerHTML = `<div class="text-center p-5"><div class="spinner-border text-primary"></div></div>`;
    modal.show();
    try {
      if (!pool) { const r = await fetch("' . url('admin/api/assign_list.php') . '?route=1").then(x => x.json()); if (!r.ok) throw new Error(r.error); pool = r.rows; }
    } catch (e) {
      pickBox.innerHTML = `<div class="alert alert-danger mb-0">${T("Could not load the list. Check the connection and try again.")}</div>`; return;
    }
    const stops = [...list.querySelectorAll(".rt-stop")], known = new Set(pool.map(r => r.id));
    // a stop that is not in the list (customer switched off) stays on the route
    const extra = stops.filter(li => !known.has(+li.dataset.id)).map(li => ({ id: +li.dataset.id, name: li.querySelector(".fw-semibold").textContent, sub: "", last: null, off: true }));
    dual = new DualPick(pickBox, { rows: pool.concat(extra), chosen: stops.map(li => +li.dataset.id), ordered: true });
    pickOk.disabled = false;
  });
  pickOk.addEventListener("click", () => {
    const ids = dual.ids(), on = new Set(ids);
    list.querySelectorAll(".rt-stop").forEach(li => { if (!on.has(+li.dataset.id)) li.remove(); });   // the others keep their place and radius
    const here = new Set([...list.querySelectorAll(".rt-stop")].map(li => +li.dataset.id));
    ids.filter(id => !here.has(id)).forEach(id => { const c = dual.byId.get(id); addStop({ id, name: c.name, phone: c.sub, address: "", lat: c.lat ?? null, lng: c.lng ?? null }, true); });
    renumber();
    bootstrap.Modal.getOrCreateInstance("#rtModal").hide();
  });
  const found = {};
  if (window.TomSelect) {
    const ts = new TomSelect("#rtAdd", {
      valueField: "id", labelField: "name", searchField: ["name", "phone", "address"], maxOptions: 30, loadThrottle: 250,
      load: (q, cb) => fetch(location.pathname + "?find=" + encodeURIComponent(q)).then(r => r.json()).then(rows => { rows.forEach(r => found[r.id] = r); cb(rows); }).catch(() => cb()),
      render: { option: (d, esc) => `<div><span translate="no">${esc(d.name)}</span><div class="small text-muted">${esc([d.phone, d.address].filter(Boolean).join(" · "))}${d.lat === null ? " · " + esc(T("No location")) : ""}</div></div>`,
                no_results: () => `<div class="no-results">${T("No match")}</div>` },
      onChange: v => { if (v && found[v]) { addStop(found[v]); ts.clear(true); ts.clearOptions(); } },
    });
  }
  renumber();
})();
</script>';
require_once __DIR__ . '/../../includes/footer.php';
