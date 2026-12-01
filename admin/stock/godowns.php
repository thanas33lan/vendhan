<?php
// Godowns: stock per godown, add / rename godowns, move goods between them (stock transfers).
//   ?g=<id>  stock in that godown   ?tab=transfers   ?tab=new (new transfer)
$PAGE_TITLE = 'Godowns';
$NAV = 'godowns';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/godowns.php';

if (!godowns_ready()) {
    echo '<div class="alert alert-warning">Godowns need the database update (migration V039). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (post('action') === 'godown') {
            $id = (int) post('id');
            $name = mb_substr(trim(post('name')), 0, 80);
            if ($name === '') throw new RuntimeException('Type the godown name.');
            $active = post('active', '1') === '1' ? 1 : 0;
            if ($id && !$active) {
                if ($id === godown_main_id()) throw new RuntimeException('The main godown cannot be closed.');
                if ((float) scalar("SELECT COALESCE(SUM(ABS(qty)), 0) FROM godown_stock WHERE godown_id = ?", [$id]) > 0.0005) throw new RuntimeException('Move its stock to another godown first.');
            }
            $row = ['name' => $name, 'address' => mb_substr(trim(post('address')), 0, 255) ?: null, 'active' => $active];
            if ($id) update('godowns', $row, 'id = :id', ['id' => $id]); else insert('godowns', $row);
            flash('Godown saved.');
            redirect('admin/stock/godowns.php');
        }
        if (post('action') === 'transfer') {
            $lines = [];
            foreach ((array) ($_POST['item_id'] ?? []) as $n => $iid) $lines[] = ['item_id' => (int) $iid, 'qty' => num($_POST['qty'][$n] ?? 0)];
            $tid = create_stock_transfer((int) post('from'), (int) post('to'), post('date'), $lines, post('note'), (int) $U['id']);
            flash('Transfer ' . e(scalar("SELECT transfer_no FROM stock_transfers WHERE id = ?", [$tid])) . ' saved.');
            redirect('admin/stock/godowns.php?tab=transfers');
        }
        if (post('action') === 'transfer_delete') {
            delete_stock_transfer((int) post('id'));
            flash('Transfer deleted — the goods are back where they were.', 'warning');
            redirect('admin/stock/godowns.php?tab=transfers');
        }
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/stock/godowns.php' . (post('action') === 'transfer' ? '?tab=new' : '')); }
}

$G = godown_list(true);
$main = godown_main_id();
$tab = in_array(get('tab'), ['transfers', 'new'], true) ? get('tab') : 'stock';
$sel = (int) get('g') ?: stock_godown_current();
if (!isset($G[$sel])) $sel = $main;
// stock value per godown (at purchase price)
$val = [];
$cnt = [];
foreach (all("SELECT gs.godown_id, SUM(gs.qty * i.purchase_price) v, SUM(gs.qty > 0) n FROM godown_stock gs JOIN items i ON i.id = gs.item_id GROUP BY gs.godown_id") as $r) { $val[(int) $r['godown_id']] = (float) $r['v']; $cnt[(int) $r['godown_id']] = (int) $r['n']; }
$tot = one("SELECT SUM(stock_qty * purchase_price) v, SUM(stock_qty > 0) n FROM items WHERE active = 1");
$val[$main] = (float) $tot['v'] - array_sum(array_diff_key($val, [$main => 0]));
$edit = (int) get('edit') ? ($G[(int) get('edit')] ?? null) : null;
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-buildings"></i> Godowns</h4><div class="small text-muted">You are working in <strong><?= e($G[stock_godown_current()]['name'] ?? 'Main') ?></strong> — your bills and purchases move its stock (switch in the top bar).</div></div>
  <div class="d-flex gap-2"><a class="btn btn-<?= $tab === 'new' ? 'primary' : 'outline-primary' ?>" href="?tab=new"><i class="bi bi-arrow-left-right"></i> Move stock</a>
    <a class="btn btn-<?= $tab === 'transfers' ? 'primary' : 'outline-secondary' ?>" href="?tab=transfers">Transfers</a></div>
</div>
<div class="row g-3 mb-3">
  <?php foreach ($G as $id => $g): if (!$g['active']) continue; ?>
  <div class="col-sm-6 col-lg-3"><a class="card stat-card text-decoration-none h-100 <?= $tab === 'stock' && $sel === $id ? 'border-primary' : '' ?>" href="?g=<?= $id ?>"><div class="card-body">
    <div class="stat-label"><?= e($g['name']) ?> <?= $g['is_main'] ? '<span class="badge badge-soft-success">main</span>' : '' ?></div>
    <div class="stat-value"><?= inr($val[$id] ?? 0) ?></div><div class="small text-muted">stock value<?= isset($cnt[$id]) ? ' · ' . $cnt[$id] . ' products' : '' ?></div></div></a></div>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'new'): ?>
<form method="post" class="card"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="action" value="transfer">
  <div class="row g-2 mb-3">
    <div class="col-sm-3"><label class="form-label">From</label><select class="form-select" name="from"><?php foreach ($G as $id => $g): if ($g['active']): ?><option value="<?= $id ?>" <?= $id === stock_godown_current() ? 'selected' : '' ?>><?= e($g['name']) ?></option><?php endif; endforeach; ?></select></div>
    <div class="col-sm-3"><label class="form-label">To</label><select class="form-select" name="to"><?php foreach ($G as $id => $g): if ($g['active']): ?><option value="<?= $id ?>" <?= $id !== stock_godown_current() ? 'selected' : '' ?>><?= e($g['name']) ?></option><?php endif; endforeach; ?></select></div>
    <div class="col-sm-2"><label class="form-label">Date</label><input type="date" class="form-control" name="date" value="<?= today() ?>" max="<?= today() ?>"></div>
    <div class="col-sm-4"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="e.g. sent with the auto"></div>
  </div>
  <input class="form-control mb-2" id="trSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
  <div class="table-responsive"><table class="table table-sm align-middle line-table" id="trLines" data-no-sort>
    <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:110px">Total stock</th><th style="width:110px">Qty to move</th><th style="width:40px"></th></tr></thead><tbody></tbody></table></div>
  <div class="small text-muted mb-2" id="trEmpty"><i class="bi bi-arrow-up"></i> Search and pick the products to move. A godown cannot send more than it has.</div>
  <button class="btn btn-primary" id="trSave"><i class="bi bi-arrow-left-right"></i> Move stock</button>
</div></form>
<script>lineTable({ table: '#trLines', search: '#trSearch', save: '#trSave', empty: '#trEmpty' });</script>

<?php elseif ($tab === 'transfers'):
  $R = date_range('month');
  $rows = all("SELECT t.*, (SELECT GROUP_CONCAT(CONCAT(description, ' ×', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM qty))) SEPARATOR ', ') FROM stock_transfer_items WHERE transfer_id = t.id) AS products
               FROM stock_transfers t WHERE t.transfer_date BETWEEN ? AND ? ORDER BY t.transfer_date DESC, t.id DESC", [$R['sql_from'], $R['sql_to']]); ?>
<div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end"><input type="hidden" name="tab" value="transfers"><?= date_range_field($R) ?><div class="col-auto"><button class="btn btn-primary">Go</button></div></form></div></div>
<div class="card"><div class="table-responsive"><table class="table table-sm mb-0">
  <thead><tr><th>Date</th><th>No.</th><th>From → To</th><th>Products</th><th>Note</th><th></th></tr></thead>
  <tbody><?php foreach ($rows as $t): ?><tr><td class="text-nowrap"><?= date('d-M-Y', strtotime($t['transfer_date'])) ?></td><td><?= e($t['transfer_no']) ?></td>
    <td><?= e($G[$t['from_godown']]['name'] ?? '?') ?> → <?= e($G[$t['to_godown']]['name'] ?? '?') ?></td><td class="small"><?= e($t['products']) ?></td><td class="small"><?= e($t['note']) ?></td>
    <td class="text-end"><form method="post" onsubmit="return confirm('Delete this transfer? The goods go back.')"><?= csrf_field() ?><input type="hidden" name="action" value="transfer_delete"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form></td></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">No transfers in this period.</td></tr><?php endif; ?></tbody>
</table></div></div>

<?php else:
  $q = trim((string) get('q'));
  $w = 'i.active = 1'; $p = [];
  if ($q !== '') { $w .= ' AND (i.name LIKE ? OR i.part_number LIKE ? OR i.brand LIKE ?)'; array_push($p, "%$q%", "%$q%", "%$q%"); }
  $items = all("SELECT i.id, i.part_number, i.name, i.brand, i.unit, i.stock_qty, i.purchase_price FROM items i WHERE $w ORDER BY i.name LIMIT 2000", $p);
  $map = godown_stock_map(array_column($items, 'id'));
  $active = array_filter($G, fn($g) => $g['active']); ?>
<div class="row g-3">
  <div class="col-lg-8">
    <div class="card"><div class="card-body py-2"><form class="row g-2 align-items-end"><input type="hidden" name="g" value="<?= $sel ?>">
      <div class="col"><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search products"></div><div class="col-auto"><button class="btn btn-primary">Search</button></div></form></div>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0" data-pager>
      <thead><tr><th><?= biz('item') ?></th><?php foreach ($active as $id => $g): ?><th class="num <?= $id === $sel ? 'table-primary' : '' ?>"><?= e($g['name']) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
      <tbody><?php foreach ($items as $i): $m = $map[(int) $i['id']] ?? []; if ($q === '' && abs($m[$sel] ?? 0) < 0.0005 && abs((float) $i['stock_qty']) < 0.0005) continue; ?><tr>
        <td><a href="<?= url('admin/items/ledger.php?id=' . $i['id']) ?>"><?= e($i['name']) ?></a><div class="small text-muted"><?= e($i['part_number']) ?></div></td>
        <?php foreach ($active as $id => $g): $v = $m[$id] ?? 0; ?><td class="num <?= $id === $sel ? 'fw-semibold' : '' ?> <?= $v < 0 ? 'text-danger' : '' ?>"><?= abs($v) < 0.0005 ? '<span class="text-muted">—</span>' : qty_fmt($v) ?></td><?php endforeach; ?>
        <td class="num"><?= qty_fmt($i['stock_qty']) ?> <small class="text-muted"><?= e($i['unit']) ?></small></td></tr><?php endforeach; ?></tbody>
    </table></div></div>
  </div>
  <div class="col-lg-4">
    <div class="card mb-3"><div class="card-header fw-semibold">Godowns</div><ul class="list-group list-group-flush">
      <?php foreach ($G as $id => $g): ?><li class="list-group-item d-flex justify-content-between align-items-center <?= $g['active'] ? '' : 'text-muted' ?>">
        <span><?= e($g['name']) ?><?= $g['is_main'] ? ' <span class="badge badge-soft-success">main</span>' : '' ?><?= $g['active'] ? '' : ' (closed)' ?><?= $g['address'] ? '<div class="small text-muted">' . e($g['address']) . '</div>' : '' ?></span>
        <a class="btn btn-sm btn-icon btn-outline-primary" href="?edit=<?= $id ?>" title="Edit"><i class="bi bi-pencil"></i></a></li><?php endforeach; ?>
    </ul></div>
    <form method="post" class="card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="godown"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <h6><?= $edit ? 'Edit godown' : 'Add a godown' ?></h6>
      <input class="form-control mb-2" name="name" required maxlength="80" placeholder="e.g. Back godown" value="<?= e($edit['name'] ?? '') ?>">
      <input class="form-control mb-2" name="address" maxlength="255" placeholder="Address (optional)" value="<?= e($edit['address'] ?? '') ?>">
      <?php if ($edit && !$edit['is_main']): ?><select class="form-select mb-2" name="active"><option value="1">Open</option><option value="0" <?= $edit['active'] ? '' : 'selected' ?>>Closed</option></select><?php endif; ?>
      <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save</button><?php if ($edit): ?> <a class="btn btn-light" href="?">Cancel</a><?php endif; ?>
      <div class="small text-muted mt-2">With two or more godowns, a switch appears in the top bar to choose where you work.</div>
    </div></form>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
