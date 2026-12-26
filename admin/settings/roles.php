<?php
/**
 * Roles & privileges: what each role may open (pages) and do (actions).
 * Catalogue: table `permissions`. Switches: table `role_permissions` (no row = allowed). Every switch saves at once.
 * V067: what the mobile app uses has a second switch, "App" — off = not in the app, still on the website.
 * Page privilege: settings.users (permissions.pages) — the Admin role always keeps it (LOCKED_PERMS).
 */
$PAGE_TITLE = 'Roles & Privileges';
$NAV = 'settings';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/role_privileges.php';
need_feature('privileges', 'Roles & privileges');   // Enterprise only

$perms = perms_shown();
$permKeys = array_column($perms, 'perm');
$inShown = "perm IN ('" . implode("','", array_map('addslashes', $permKeys)) . "')";   // privileges hidden in this shop do not count

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    $role = one("SELECT * FROM roles WHERE id = ?", [(int) post('role_id')]);
    $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

    if ($act === 'set' && $role) {   // a switch (or a whole module / everything) — saved immediately, answered with JSON
        $list = post('perm') === '*' ? $permKeys : (array) post('perms', []);
        $side = post('side') === 'app' && app_perms_ready() ? 'app' : 'web';
        role_perms_set($role, $list, post('allowed') === '1', $side);
        $denied = (int) scalar("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND allowed = 0 AND $inShown", [$role['id']]);
        while (ob_get_level()) ob_end_clean();   // header.php buffers the layout: send only the JSON
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'allowed' => count($permKeys) - $denied, 'total' => count($permKeys)]);
        exit;
    }
    if ($act === 'route_flag' && $role && route_ready()) {   // V061: "Route line collection role"
        try {
            $on = post('is_route_collection') === '1';
            route_role_apply((int) $role['id'], $on);
            flash($on ? __('"{role}" is now a route collection role: billing, deletes, stock, purchases, suppliers, expenses, settings, shop-wide reports and purchase prices are off, and its users see only the customers on their routes.', ['role' => e($role['name'])])
                      : __('"{role}" is no longer a route collection role. Its switches stay as they are — turn on what its users need.', ['role' => e($role['name'])]), $on ? 'success' : 'warning');
        } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
        redirect('admin/settings/roles.php?role=' . $role['id']);
    }
    if ($act === 'role_add') {
        $name = trim((string) post('name'));
        $slug = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_');
        if ($name === '' || $slug === '') flash('Enter a role name.', 'danger');
        elseif (one("SELECT id FROM roles WHERE slug = ? OR name = ?", [$slug, $name])) flash('A role with this name already exists.', 'danger');
        else {
            $id = insert('roles', ['slug' => mb_substr($slug, 0, 40), 'name' => mb_substr($name, 0, 60), 'description' => trim((string) post('description')) ?: null]);
            if ($from = (int) post('copy_from')) {   // start with the same switches as another role
                $cols = 'perm, allowed' . (app_perms_ready() ? ', app_allowed' : '');
                q("INSERT INTO role_permissions (role_id, $cols) SELECT ?, $cols FROM role_permissions WHERE role_id = ?", [$id, $from]);
            }
            flash('Role "' . e($name) . '" created — every privilege is allowed until you switch it off.');
            redirect('admin/settings/roles.php?role=' . $id);
        }
        redirect('admin/settings/roles.php');
    }
    if ($act === 'role_rename' && $role) {
        $name = trim((string) post('name'));
        if ($name !== '' && !one("SELECT id FROM roles WHERE name = ? AND id <> ?", [$name, $role['id']])) {
            update('roles', ['name' => mb_substr($name, 0, 60), 'description' => trim((string) post('description')) ?: null], 'id = :id', ['id' => $role['id']]);
            flash('Role saved.');
        } else flash('Choose a different name.', 'danger');
        redirect('admin/settings/roles.php?role=' . $role['id']);
    }
    if ($act === 'role_delete' && $role) {
        $users = (int) scalar("SELECT COUNT(*) FROM users WHERE role = ?", [$role['slug']]);
        if ($role['is_system']) flash('Admin and Staff are built in and cannot be deleted.', 'danger');
        elseif ($users) flash("Move its $users user(s) to another role first (Settings → Users).", 'danger');
        else {
            q("DELETE FROM role_permissions WHERE role_id = ?", [$role['id']]);
            q("DELETE FROM roles WHERE id = ?", [$role['id']]);
            flash('Role "' . e($role['name']) . '" deleted.', 'warning');
        }
        redirect('admin/settings/roles.php');
    }
    redirect('admin/settings/roles.php');
}

$roles = all("SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role = r.slug) AS n,
                     (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id AND rp.allowed = 0 AND rp.$inShown) AS denied
              FROM roles r ORDER BY r.is_system DESC, r.name");
$sel = null;
foreach ($roles as $r) if ((int) $r['id'] === (int) get('role')) $sel = $r;
$sel = $sel ?: $roles[0];
$denied = array_flip(array_column(all("SELECT perm FROM role_permissions WHERE role_id = ? AND allowed = 0", [$sel['id']]), 'perm'));
$locked = LOCKED_PERMS[$sel['slug']] ?? [];
$RC = route_ready();                                            // V061
$forced = $RC ? array_flip(route_role_forced_denials($sel['slug'])) : [];   // off for a route collection role, cannot be switched on
$denied += $forced;
$denied = array_intersect_key($denied, array_flip($permKeys));
$APP = app_perms_ready();                                       // V067
$appOff = role_app_off((int) $sel['id']);
$members = all("SELECT name, username, active FROM users WHERE role = ? ORDER BY name", [$sel['slug']]);
$modules = [];
foreach ($perms as $p) $modules[$p['module']][] = $p;
$total = count($perms);
$allowedN = $total - count($denied);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">Roles &amp; Privileges</h4>
  <a href="<?= url('admin/settings/index.php#tu') ?>" class="btn btn-light"><i class="bi bi-people"></i> Users</a>
</div>

<div class="row g-3 rp">
  <!-- roles -->
  <div class="col-xl-3 col-lg-4">
    <div class="rp-roles">
      <?php foreach ($roles as $r): $on = $r['id'] === $sel['id']; $al = $total - (int) $r['denied']; ?>
        <a class="rp-role<?= $on ? ' active' : '' ?>" href="?role=<?= (int) $r['id'] ?>">
          <span class="rp-avatar"><?= e(mb_strtoupper(mb_substr($r['name'], 0, 1))) ?></span>
          <span class="flex-grow-1 min-w-0">
            <span class="d-flex align-items-center gap-1"><span class="fw-semibold text-truncate"><?= e($r['name']) ?></span>
              <?php if ($r['is_system']): ?><span class="badge rp-chip">built-in</span><?php endif; ?></span>
            <span class="small rp-sub"><?= (int) $r['n'] ?> user<?= (int) $r['n'] === 1 ? '' : 's' ?> · <?= $al ?>/<?= $total ?> allowed</span>
            <span class="rp-bar"><span style="width:<?= round($al / max(1, $total) * 100) ?>%"></span></span>
          </span>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="card mt-3"><div class="card-body">
      <h6 class="mb-2"><i class="bi bi-plus-circle"></i> New role</h6>
      <form method="post" class="vstack gap-2">
        <?= csrf_field() ?><input type="hidden" name="action" value="role_add">
        <input class="form-control" name="name" maxlength="60" placeholder="e.g. Cashier, Store keeper" required>
        <select class="form-select" name="copy_from">
          <option value="">Start with everything allowed</option>
          <?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>">Copy switches from <?= e($r['name']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-primary">Create role</button>
      </form>
    </div></div>
  </div>

  <!-- privileges of the selected role -->
  <div class="col-xl-9 col-lg-8">
    <div class="card rp-head mb-3"><div class="card-body">
      <div class="d-flex flex-wrap align-items-center gap-3">
        <div class="rp-ring" style="--p:<?= round($allowedN / max(1, $total) * 100) ?>" id="rpRing"><span id="rpRingTxt"><?= $allowedN ?><small>/<?= $total ?></small></span></div>
        <div class="flex-grow-1 min-w-0">
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <h5 class="mb-0"><?= e($sel['name']) ?></h5>
            <button class="btn btn-sm btn-link p-0" data-bs-toggle="collapse" data-bs-target="#rpRename" title="Rename"><i class="bi bi-pencil"></i></button>
          </div>
          <div class="small text-muted"><?= e($sel['description'] ?: 'Allowed privileges are on. Switch off what this role must not do.') ?></div>
          <div class="small mt-1"><?php if ($members): ?><i class="bi bi-people"></i>
            <?php foreach ($members as $m): ?><span class="rp-member<?= $m['active'] ? '' : ' off' ?>"><?= e($m['name']) ?></span><?php endforeach; ?>
            <?php else: ?><span class="text-muted">No users have this role yet.</span><?php endif; ?></div>
        </div>
        <div class="dropdown">
          <button type="button" class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-lightning-charge"></i> Quick actions</button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li><button type="button" class="dropdown-item" data-all="1"><i class="bi bi-check2-all me-2 text-success"></i>Allow all</button></li>
            <li><button type="button" class="dropdown-item" data-all="0"><i class="bi bi-slash-circle me-2 text-danger"></i>Deny all</button></li>
            <?php if ($APP): ?><li><hr class="dropdown-divider"></li>
            <li><button type="button" class="dropdown-item" data-all-app="1"><i class="bi bi-phone me-2 text-success"></i>Turn on all App switches</button></li>
            <li><button type="button" class="dropdown-item" data-all-app="0"><i class="bi bi-phone me-2 text-danger"></i>Turn off all App switches</button></li><?php endif; ?>
            <li><hr class="dropdown-divider"></li>
            <li><button type="button" class="dropdown-item" data-bs-toggle="collapse" data-bs-target="#rpRename"><i class="bi bi-pencil me-2"></i>Rename</button></li>
            <?php if (!$sel['is_system']): ?><li><form method="post" class="m-0" onsubmit="return confirm('Delete the role <?= e(addslashes($sel['name'])) ?>?')"><?= csrf_field() ?>
              <input type="hidden" name="action" value="role_delete"><input type="hidden" name="role_id" value="<?= (int) $sel['id'] ?>">
              <button class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i>Delete role</button></form></li><?php endif; ?>
          </ul>
        </div>
      </div>
      <?php if ($RC && $sel['slug'] !== 'admin'): ?>
      <form method="post" class="rp-route mt-3 d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?>
        <input type="hidden" name="action" value="route_flag"><input type="hidden" name="role_id" value="<?= (int) $sel['id'] ?>">
        <input type="hidden" name="is_route_collection" value="0">
        <div class="form-check form-switch m-0">
          <input class="form-check-input" type="checkbox" role="switch" name="is_route_collection" value="1" id="rpRoute" <?= $sel['is_route_collection'] ? 'checked' : '' ?>
                 onchange="if (!this.checked) this.form.submit(); else ask(<?= e(json_encode(__('Make this a route line collection role? Billing, deletes, stock, purchases, suppliers, expenses, settings, shop-wide reports and purchase prices are switched off, and its users see only the customers on their routes.'))) ?>).then(ok =&gt; { if (ok) this.form.submit(); else this.checked = false; });">
          <label class="form-check-label fw-semibold" for="rpRoute"><i class="bi bi-signpost-split"></i> Route line collection role</label>
        </div>
        <span class="small text-muted"><?= $sel['is_route_collection'] ? 'Its users visit the customers on their routes: statements, past bills and quotations only.' : 'Tick for field staff who visit customers on a route and collect payments.' ?></span>
      </form>
      <?php endif; ?>
      <form method="post" class="collapse mt-3" id="rpRename"><?= csrf_field() ?>
        <input type="hidden" name="action" value="role_rename"><input type="hidden" name="role_id" value="<?= (int) $sel['id'] ?>">
        <div class="row g-2"><div class="col-md-4"><input class="form-control" name="name" value="<?= e($sel['name']) ?>" maxlength="60" required></div>
          <div class="col-md-6"><input class="form-control" name="description" value="<?= e($sel['description']) ?>" maxlength="255" placeholder="What is this role for?"></div>
          <div class="col-md-2"><button class="btn btn-primary w-100">Save</button></div></div>
      </form>
    </div></div>

    <div class="card rp-tools mb-3"><div class="card-body py-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <div class="dropdown">
          <button type="button" class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-list-ul"></i> Go to section</button>
          <ul class="dropdown-menu rp-goto">
            <?php foreach ($modules as $mod => $list): ?><li><button type="button" class="dropdown-item d-flex align-items-center gap-2" data-goto="<?= e($mod) ?>"><i class="bi <?= e($list[0]['module_icon']) ?>"></i><span class="flex-grow-1"><?= e($list[0]['module_label']) ?></span><span class="small text-muted" data-goto-n></span></button></li><?php endforeach; ?>
          </ul>
        </div>
        <div class="rp-search flex-grow-1"><i class="bi bi-search"></i><input type="search" class="form-control" id="rpFind" placeholder="Find a privilege — e.g. delete, price, GST…" autocomplete="off"></div>
        <div class="btn-group btn-group-sm rp-filter" role="group">
          <button class="btn btn-outline-secondary active" data-show="all">All</button>
          <button class="btn btn-outline-secondary" data-show="off">Denied only</button>
          <?php if ($APP): ?><button class="btn btn-outline-secondary" data-show="app">Off in the app</button><?php endif; ?>
        </div>
      </div>
    </div></div>

    <div class="rp-grid" id="rpGrid" data-role="<?= (int) $sel['id'] ?>">
      <?php foreach ($modules as $mod => $list): $m0 = $list[0];
            $mAllowed = count(array_filter($list, fn($p) => !isset($denied[$p['perm']])));
            $pageOff = count(array_filter($list, fn($p) => $p['kind'] === 'page' && isset($denied[$p['perm']]))) === count(array_filter($list, fn($p) => $p['kind'] === 'page')) && array_filter($list, fn($p) => $p['kind'] === 'page'); ?>
      <section class="rp-mod<?= $pageOff ? ' page-off' : '' ?>" data-mod="<?= e($mod) ?>">
        <header>
          <span class="rp-mico"><i class="bi <?= e($m0['module_icon']) ?>"></i></span>
          <div class="flex-grow-1"><div class="fw-semibold"><?= e($m0['module_label']) ?></div>
            <div class="small rp-sub"><span data-cnt><?= $mAllowed ?></span>/<?= count($list) ?> allowed</div></div>
          <div class="form-check form-switch m-0" title="Allow / deny the whole section">
            <input class="form-check-input rp-master" type="checkbox" role="switch" <?= $mAllowed === count($list) ? 'checked' : '' ?>>
          </div>
        </header>
        <div class="rp-note"><i class="bi bi-info-circle"></i> The page is blocked, so these actions cannot be reached.</div>
        <ul>
          <?php foreach ($list as $p): $isForced = isset($forced[$p['perm']]); $isLocked = in_array($p['perm'], $locked, true) || $isForced; $on = !isset($denied[$p['perm']]);
                $hasApp = $APP && in_array($p['perm'], APP_PERMS, true); $appOn = $isLocked || !isset($appOff[$p['perm']]); ?>
          <li class="rp-row<?= $on ? '' : ' off' ?>" data-perm="<?= e($p['perm']) ?>" data-kind="<?= e($p['kind']) ?>" data-find="<?= e(mb_strtolower($p['label'] . ' ' . $p['description'] . ' ' . $m0['module_label'])) ?>">
            <span class="rp-kind <?= $p['kind'] ?>" title="<?= $p['kind'] === 'page' ? 'Opens a page' : 'An action on a page' ?>"><i class="bi <?= $p['kind'] === 'page' ? 'bi-window' : 'bi-lightning-charge' ?>"></i></span>
            <span class="flex-grow-1 min-w-0"><span class="rp-label"><?= e($p['label']) ?></span>
              <?php if ($p['description'] || $isLocked): ?><span class="rp-desc"><?= $isForced ? '<i class="bi bi-signpost-split"></i> Always off for a route collection role.' : ($isLocked ? '<i class="bi bi-lock-fill"></i> Always on for ' . e($sel['name']) . ' — so you cannot lock yourself out.' : e($p['description'])) ?></span><?php endif; ?></span>
            <span class="rp-state"><?= $on ? 'Allowed' : 'Denied' ?></span>
            <div class="form-check form-switch m-0"><input class="form-check-input rp-sw" type="checkbox" role="switch" <?= $on ? 'checked' : '' ?> <?= $isLocked ? 'disabled' : '' ?> aria-label="<?= e($p['label']) ?>"></div>
            <?php if ($APP): ?><label class="rp-appsw<?= $hasApp ? '' : ' none' ?>" title="In the mobile app"><?php if ($hasApp): ?><input type="checkbox" class="rp-app" <?= $appOn ? 'checked' : '' ?> <?= $isLocked ? 'data-lock="1" disabled' : '' ?> aria-label="<?= e($p['label']) ?> — App"><span><i class="bi bi-phone"></i> App</span><?php endif; ?></label><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endforeach; ?>
    </div>
    <?php if ($APP): ?><div class="text-muted small mt-3"><i class="bi bi-phone"></i> The switch is for the website and the app. <strong>App</strong> off: not in the mobile app, still on the website.</div><?php endif; ?>
    <div class="text-muted small mt-3"><i class="bi bi-info-circle"></i> Changes save as you switch and apply to these users on their next click.
      New privileges added in future updates start <strong>allowed</strong>.</div>
  </div>
</div>
<div class="rp-toast" id="rpToast"></div>

<script>
(() => {
  const grid = document.getElementById('rpGrid'), roleId = grid.dataset.role, total = <?= $total ?>;
  const toast = (msg, bad) => { const t = document.getElementById('rpToast'); t.innerHTML = msg; t.className = 'rp-toast show' + (bad ? ' bad' : ''); clearTimeout(t._h); t._h = setTimeout(() => t.className = 'rp-toast', 1600); };
  const refresh = () => {
    grid.querySelectorAll('.rp-mod').forEach(m => {
      const rows = [...m.querySelectorAll('.rp-row')], on = rows.filter(r => r.querySelector('.rp-sw').checked);
      m.querySelector('[data-cnt]').textContent = on.length;
      document.querySelector(`[data-goto="${m.dataset.mod}"] [data-goto-n]`).textContent = on.length + '/' + rows.length;
      m.querySelector('.rp-master').checked = on.length === rows.length;
      m.querySelector('.rp-master').indeterminate = on.length > 0 && on.length < rows.length;
      const pages = rows.filter(r => r.dataset.kind === 'page');
      m.classList.toggle('page-off', pages.length > 0 && pages.every(r => !r.querySelector('.rp-sw').checked));
      rows.forEach(r => { const c = r.querySelector('.rp-sw').checked; r.classList.toggle('off', !c); r.querySelector('.rp-state').textContent = c ? 'Allowed' : 'Denied';
        const a = r.querySelector('.rp-app'); if (a) { a.disabled = !c || !!a.dataset.lock; r.classList.toggle('app-off', c && !a.checked); } });
    });
    applyFilter();
  };
  const ring = n => { const el = document.getElementById('rpRing'); el.style.setProperty('--p', Math.round(n / total * 100)); document.getElementById('rpRingTxt').innerHTML = n + '<small>/' + total + '</small>'; };
  async function save(perms, allowed, revert, side = 'web') {
    const body = new FormData();
    body.append('_csrf', CSRF); body.append('action', 'set'); body.append('role_id', roleId); body.append('allowed', allowed ? '1' : '0'); body.append('side', side);
    if (perms === '*') body.append('perm', '*'); else perms.forEach(p => body.append('perms[]', p));
    try {
      const res = await (await fetch(location.pathname, { method: 'POST', body, headers: { Accept: 'application/json' } })).json();
      if (!res.ok) throw 0;
      ring(res.allowed);
      toast('<i class="bi bi-check2-circle"></i> Saved');
    } catch (e) { revert(); refresh(); toast('<i class="bi bi-exclamation-triangle"></i> Not saved — check the connection', true); }
  }
  grid.addEventListener('change', ev => {
    const t = ev.target;
    if (t.classList.contains('rp-app')) {
      refresh();
      save([t.closest('.rp-row').dataset.perm], t.checked, () => { t.checked = !t.checked; }, 'app');
    } else if (t.classList.contains('rp-sw')) {
      const row = t.closest('.rp-row');
      refresh();
      save([row.dataset.perm], t.checked, () => { t.checked = !t.checked; });
    } else if (t.classList.contains('rp-master')) {
      const sws = [...t.closest('.rp-mod').querySelectorAll('.rp-sw:not(:disabled)')], before = sws.map(s => s.checked);
      sws.forEach(s => s.checked = t.checked);
      refresh();
      save(sws.map(s => s.closest('.rp-row').dataset.perm), t.checked, () => sws.forEach((s, i) => s.checked = before[i]));
    }
  });
  document.querySelectorAll('[data-all]').forEach(b => b.onclick = () => {
    const on = b.dataset.all === '1';
    if (!on && !confirm('Deny every privilege for this role? Its users will only be able to sign in.')) return;
    const sws = [...grid.querySelectorAll('.rp-sw:not(:disabled)')], before = sws.map(s => s.checked);
    sws.forEach(s => s.checked = on);
    refresh();
    save('*', on, () => sws.forEach((s, i) => s.checked = before[i]));
  });
  document.querySelectorAll('[data-all-app]').forEach(b => b.onclick = () => {
    const on = b.dataset.allApp === '1';
    if (!on && !confirm(window.t('Turn off every App switch of this role? The website stays as it is.'))) return;
    const sws = [...grid.querySelectorAll('.rp-app:not([data-lock])')], before = sws.map(s => s.checked);
    sws.forEach(s => s.checked = on);
    refresh();
    save('*', on, () => sws.forEach((s, i) => s.checked = before[i]), 'app');
  });
  const toolTop = () => grid.style.setProperty('--rp-top', document.querySelector('.rp-tools').offsetHeight + 20 + 'px');   // the bar stays on top: sections stop below it
  toolTop(); addEventListener('resize', toolTop);
  // Go to section: a search or filter that hides it is cleared first
  document.querySelectorAll('[data-goto]').forEach(b => b.addEventListener('click', () => {
    const m = grid.querySelector(`.rp-mod[data-mod="${b.dataset.goto}"]`);
    if (m.classList.contains('d-none')) { document.getElementById('rpFind').value = ''; document.querySelector('.rp-filter [data-show="all"]').click(); }
    m.scrollIntoView({ behavior: 'smooth', block: 'start' });
    m.classList.remove('rp-here'); void m.offsetWidth; m.classList.add('rp-here');
  }));
  // find + "denied only"
  let mode = 'all';
  function applyFilter() {
    const q = document.getElementById('rpFind').value.trim().toLowerCase();
    grid.querySelectorAll('.rp-mod').forEach(m => {
      let any = false;
      m.querySelectorAll('.rp-row').forEach(r => {
        const show = (!q || r.dataset.find.includes(q)) && (mode === 'all' || r.classList.contains(mode === 'app' ? 'app-off' : 'off'));
        r.classList.toggle('d-none', !show); any = any || show;
      });
      m.classList.toggle('d-none', !any);
    });
  }
  document.getElementById('rpFind').addEventListener('input', () => { applyFilter(); const t = document.querySelector('.rp-tools'); if (t.getBoundingClientRect().top < 20) t.nextElementSibling.scrollIntoView({ block: 'start' }); });   // scrolled down: show what was found
  document.querySelectorAll('.rp-filter [data-show]').forEach(b => b.onclick = () => {
    mode = b.dataset.show;
    document.querySelectorAll('.rp-filter [data-show]').forEach(x => x.classList.toggle('active', x === b));
    applyFilter();
  });
  refresh();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
