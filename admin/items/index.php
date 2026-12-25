<?php
$PAGE_TITLE = 'Stock';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

$search = trim(get('q'));
$filter = get('filter');
$where  = [item_sql('id')];   // V060: a login limited to its own products sees only those
$params = [];
if ($search !== '') {
    $where[] = '(part_number LIKE :s1 OR name LIKE :s2 OR brand LIKE :s3 OR category LIKE :s4 OR mfr_part_no LIKE :s5 OR barcode = :s6 /*sn*/)';
    $params['s1'] = $params['s2'] = $params['s3'] = $params['s4'] = $params['s5'] = "%$search%";
    $params['s6'] = $search;
}
if ($filter === 'low')      $where[] = 'stock_qty <= reorder_level AND active = 1';
if ($filter === 'inactive') $where[] = 'active = 0';
if ($filter === '' && $search === '') $where[] = 'active = 1';   // a hidden product: under Inactive, or by searching

$G = feature_on('packs');
$SORTS = ($G ? ['' => 'Product, then size'] : ['' => 'Recently used first']) + ['new' => 'Newest added first', 'name' => 'Name A–Z', 'low' => 'Lowest stock first', 'high' => 'Highest stock first'];
$sort = ua_sort('items', $SORTS);
$sortSql = ['new' => 'id DESC', 'name' => 'name, id', 'low' => 'stock_qty, name', 'high' => 'stock_qty DESC, name'][$sort] ?? '';
// grocery: the sizes of one product stay together (product name, then the order the sizes were added)
$list = fn(string $or = '') => all("SELECT * FROM items WHERE " . str_replace('/*sn*/', $or, implode(' AND ', $where)) . ($sortSql !== '' ? " ORDER BY $sortSql LIMIT " . ($G ? 800 : 500) : ($G ? " ORDER BY COALESCE(NULLIF(base_name, ''), name), COALESCE(group_id, id), id LIMIT 800" : " ORDER BY " . item_last_used_sql() . " DESC, id DESC LIMIT 500")), $params);   // recently used first (latest sale / purchase / adjustment); click a column header to sort
// a battery's serial number typed or scanned finds its product (part of it / a number that looks the same: only when nothing else is found)
require_once __DIR__ . '/../../includes/serials.php';
$units = [];
$snOr = function (array $found) use (&$units) { foreach ($found as $u) $units[(int) $u['item_id']] ??= $u; return $units ? ' OR id IN (' . implode(',', array_keys($units)) . ')' : ''; };
$items = $list($search !== '' ? $snOr(serials_find($search, false)) : '');
if (!$items && $search !== '' && ($or = $snOr(serials_find($search)))) $items = $list($or);
$priceNew = array_flip(array_map('intval', array_column(all("SELECT DISTINCT item_id FROM item_price_changes WHERE seen_at IS NULL"), 'item_id')));
$seeCost = can('items.cost');
$stockValue = (float) scalar("SELECT COALESCE(SUM(stock_qty * purchase_price),0) FROM items WHERE active = 1 AND " . item_sql('id'));
$DELREQ_IDS = delreq_pending_ids('item');   // records the app asked to delete (V045)
require_once __DIR__ . '/../../includes/item_photos.php';
$PICS = item_main_photos($items);   // main photo of each product (thumbnail before the name)
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><?= $G ? 'Products &amp; Stock' : 'Stock / Items' ?> <?php if ($seeCost): ?><span class="text-muted fs-6" data-live="sum">· stock value <?= inr($stockValue) ?></span><?php endif; ?></h4>
  <div>
    <?php if ($PICS): ?><a href="<?= url('admin/items/photos.php') ?>" class="btn btn-outline-secondary" title="Photos of all active products in one ZIP file"><i class="bi bi-images"></i> Download photos</a><?php endif; ?>
    <a href="<?= url('admin/items/label.php') ?>" class="btn btn-outline-secondary"><i class="bi bi-upc"></i> Barcode labels</a>
    <?php if (can('items.import')): ?><a href="<?= url('admin/items/import.php') ?>" class="btn btn-outline-secondary"><i class="bi bi-upload"></i> Import CSV</a><?php endif; ?>
    <?php if (can('items.create')): ?><a href="<?= url('admin/items/edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New <?= biz('item') ?></a><?php endif; ?>
  </div>
</div>

<?= price_alert_html() ?>
<?php if ($filter === 'low' && can('purchases.orders')): ?><a class="btn btn-primary btn-sm mb-2" href="<?= url('admin/purchases/reorder.php') ?>"><i class="bi bi-file-earmark-text"></i> Prepare order sheets</a><?php endif; ?>

<div class="card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-center" data-live-search>
    <div class="col-md-4"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off" type="search"></div>
    <div class="col-md-3">
      <select class="form-select" name="filter" onchange="this.form.submit()">
        <option value="">All active</option>
        <option value="low" <?= $filter === 'low' ? 'selected' : '' ?>>Low stock only</option>
        <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>Everything</option>
        <option value="inactive" <?= $filter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
      </select>
    </div>
    <div class="col-md-3"><?= ua_sort_select('items', $SORTS, $sort) ?></div>
    <div class="col-md-2"><button class="btn btn-primary w-100">Search</button></div>
  </form>
</div></div>

<div class="card" data-live="list">
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr>
        <th><?= biz('code') ?></th><th>Name</th><?php if ($G): ?><th>Pack</th><?php endif; ?><th>Brand</th><th>Category</th>
        <th class="num">Stock</th><?php if ($seeCost): ?><th class="num">Buy <small class="text-muted">with GST</small></th><?php endif; ?><th class="num">Retail</th><th class="num"><?= biz('dealer') ?></th><th class="num">MRP</th><th>GST</th><th class="no-sort text-nowrap">Action</th>
      </tr></thead>
      <tbody>
      <?php foreach ($items as $it): ?>
        <tr class="<?= $it['stock_qty'] <= $it['reorder_level'] ? 'table-warning' : '' ?>">
          <td class="fw-semibold text-nowrap"><?= e($it['part_number']) ?><?php if ($it['mfr_part_no']): ?><br><small class="text-muted fw-normal">Mfr: <?= e($it['mfr_part_no']) ?></small><?php endif; ?></td>
          <td><?php if ($PICS): $pic = $PICS[(int) $it['id']] ?? null; ?><a href="<?= url('admin/items/view.php?id=' . $it['id']) ?>" class="ithumb float-start me-2"><?= $pic ? '<img src="' . e(item_thumb_url($pic)) . '" alt="" loading="lazy">' : '<i class="bi bi-image"></i>' ?></a><?php endif; ?><a class="fw-semibold" href="<?= url('admin/items/view.php?id=' . $it['id']) ?>"><?= e($G && $it['base_name'] ? $it['base_name'] : $it['name']) ?></a><?= $seeCost && isset($priceNew[(int) $it['id']]) ? ' <a href="' . url('admin/items/edit.php?id=' . $it['id']) . '" class="pa-dot" title="New price from supplier"><i class="bi bi-bell-fill"></i></a>' : '' ?><?= $it['active'] ? '' : ' <span class="badge bg-secondary">inactive</span>' ?><?= isset($DELREQ_IDS[(int) $it['id']]) ? delreq_badge() : '' ?><?php if (trim((string) $it['hsn_code']) !== ''): ?><br><small class="text-muted">HSN <?= e($it['hsn_code']) ?></small><?php endif; ?>
            <?php if ($u = serials_unit_info($units[(int) $it['id']] ?? null)): ?><br><small class="<?= $u['match'] === 'similar' ? 'text-warning-emphasis' : 'text-success-emphasis' ?>"><i class="bi bi-upc-scan"></i> <?= $u['match'] === 'similar' ? 'This number is not entered yet — similar to S/N ' . e($u['serial']) : 'S/N ' . e($u['serial']) . ' · ' . e($u['text']) ?></small><?php endif; ?></td>
          <?php if ($G): ?><td class="text-nowrap fw-semibold"><?= e($it['pack_size']) ?></td><?php endif; ?>
          <td><?= e($it['brand']) ?></td>
          <td><?= e($it['category']) ?></td>
          <td class="num"><?= qty_fmt($it['stock_qty']) ?> <span class="text-muted small"><?= e($it['unit']) ?></span></td>
          <?php $pi = (int) $it['price_includes_gst'] === 1;   // show in the item's own mode
                $px = fn($k) => money($pi ? with_gst($it[$k], $it['gst_rate']) : $it[$k]); ?>
          <?php if ($seeCost): ?><td class="num"><?= money(with_gst($it['purchase_price'], $it['gst_rate'])) ?></td><?php endif; ?>
          <td class="num"><?= $px('sale_price') ?><?= $pi ? '<br><span class="badge badge-soft-success">incl. GST</span>' : ((float) $it['sale_price'] > 0 && (float) $it['gst_rate'] > 0 ? '<br><small class="text-muted">before GST</small>' : '') ?></td>
          <td class="num"><?= (float) $it['dealer_price'] > 0 ? $px('dealer_price') : '<span class="text-muted">—</span>' ?></td>
          <td class="num"><?= money($it['mrp']) ?></td>
          <td><?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?>%</td>
          <td class="text-nowrap">
            <?php if (can('items.adjust')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('admin/items/adjust.php?id=' . $it['id']) ?>" title="Adjust stock"><i class="bi bi-sliders"></i></a><?php endif; ?>
            <?php if (can('items.edit')): ?><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/items/edit.php?id=' . $it['id']) ?>" title="Edit"><i class="bi bi-pencil"></i></a><?php endif; ?>
            <?php if (can('items.create')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('admin/items/edit.php?clone=' . $it['id']) ?>" title="Clone (copy to a new item)"><i class="bi bi-copy"></i></a><?php endif; ?>
            <a class="btn btn-sm btn-outline-primary" href="<?= url('admin/items/ledger.php?id=' . $it['id']) ?>" title="Stock movements"><i class="bi bi-clock-history"></i></a>
            <a class="btn btn-sm btn-outline-secondary" href="<?= url('admin/items/label.php?id=' . $it['id']) ?>" title="Barcode labels"><i class="bi bi-upc"></i></a>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="<?= ($seeCost ? 11 : 10) + ($G ? 1 : 0) ?>" class="text-center text-muted py-4">No items found</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
