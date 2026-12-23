<?php
/** One product, to look at: price, stock, serial numbers in stock, last bills. Everything else is behind "+". */
$PAGE_TITLE = 'Product';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/serials.php';
require_once __DIR__ . '/../../includes/item_photos.php';
need('items.view');

$id = (int) get('id');
if ($id) item_guard($id);
$it = one("SELECT * FROM items WHERE id = ?", [$id]);
if (!$it) { flash('Product not found', 'danger'); redirect('admin/items/index.php'); }
delreq_web_post('item', $id, 'admin/items/index.php', (int) $U['id']);
item_photos_handle_post($id, 'admin/items/view.php?id=' . $id);

$edit = can('items.edit'); $cost = can('items.cost'); $packs = feature_on('packs');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'serials') {
    need('items.edit');
    if (serials_ready()) {
        if (!$it['has_serial']) update('items', ['has_serial' => 1], 'id = :id', ['id' => $id]);
        [$n, $warn] = serials_add_to_item($id, serials_parse(mb_substr((string) post('serials'), 0, 20000)));
        flash($n . ' serial number' . ($n === 1 ? '' : 's') . ' added.');
        if ($warn) flash('Serial numbers: ' . e(implode(' · ', $warn)), 'warning');
    }
    redirect('admin/items/view.php?id=' . $id);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'serial_fix') {   // a wrongly entered number: corrected or removed
    need('items.edit');
    $gone = (bool) post('remove');
    try { $s = serials_change($id, (string) post('serial'), $gone ? null : (string) post('new')); flash('Serial number ' . e($s) . ($gone ? ' removed.' : ' saved.')); }
    catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/items/view.php?id=' . $id);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'alert') {
    need('items.edit');
    update('items', ['reorder_level' => max(0, num(post('reorder_level')))], 'id = :id', ['id' => $id]);
    flash('Low stock alert saved.');
    redirect('admin/items/view.php?id=' . $id);
}

$photos = item_photos($id);
$sizes = $packs ? all("SELECT id, pack_size, stock_qty FROM items WHERE active = 1 AND COALESCE(group_id, id) = ? ORDER BY id", [(int) ($it['group_id'] ?: $it['id'])]) : [];
$sn = serials_ready() && $it['has_serial'] ? all("SELECT s.serial, s.purchase_id, p.bill_date, u.name sup FROM item_serials s LEFT JOIN purchases p ON p.id = s.purchase_id LEFT JOIN suppliers u ON u.id = p.supplier_id
        WHERE s.item_id = ? AND s.status = 'in_stock' ORDER BY s.id DESC LIMIT 500", [$id]) : [];
$bills = can('bills.view') ? all("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_name, ii.qty, ii.amount FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
        WHERE ii.item_id = ? AND i.account_only = 0 AND " . party_bill_sql('i.') . " ORDER BY i.invoice_date DESC, i.id DESC LIMIT 8", [$id]) : [];
$sold30 = can('bills.view') ? (float) scalar("SELECT COALESCE(SUM(ii.qty), 0) FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.item_id = ? AND i.account_only = 0 AND i.invoice_date >= ? AND " . party_bill_sql('i.'), [$id, date('Y-m-d', strtotime('-30 days'))]) : null;
$state = $it['stock_qty'] <= 0 ? ['due', 'Out of stock'] : ($it['stock_qty'] <= $it['reorder_level'] ? ['due', 'Running low'] : ['good', 'In stock']);
$editUrl = url('admin/items/edit.php?id=' . $id);
$price = fn($k) => (float) $it[$k] > 0 ? inr(with_gst($it[$k], $it['gst_rate'])) : '—';
?>
<?= delreq_banner('item', $id) ?><?= delreq_hidden_strip('item', $it) ?>
<?= price_alert_html($id) ?>
<div class="ua-party mb-3">
  <div class="ua-hero <?= $state[0] ?> d-flex flex-column justify-content-center">
    <div class="d-flex align-items-center gap-3 mb-2"><?php if ($photos): ?><img src="<?= e(item_thumb_url((string) $photos[0]['file'])) ?>" alt="" width="64" height="64" class="rounded-3" style="object-fit:cover;background:#fff"><?php endif; ?>
      <div style="min-width:0"><h4 class="mb-0 text-white" translate="no"><?= e($it['name']) ?></h4><div class="sub"><?= e(implode(' · ', array_filter([$it['part_number'], $it['brand'], $it['hsn_code'] ? 'HSN ' . $it['hsn_code'] : '']))) ?></div></div></div>
    <div class="lab"><?= $state[1] ?></div><div class="val"><?= qty_fmt($it['stock_qty']) ?> <small class="fs-5 fw-normal"><?= e($it['unit']) ?></small></div>
    <div class="sub">Alert at <?= qty_fmt($it['reorder_level']) ?><?= $sold30 !== null ? ' · ' . qty_fmt($sold30) . ' sold in 30 days' : '' ?></div>
  </div>
  <div class="card mb-0"><div class="card-body">
    <?= ua_rounds([
        can('items.adjust') ? ['bi-sliders', 'Change stock', 'teal', url('admin/items/adjust.php?id=' . $id)] : null,
        $edit && serials_ready() ? ['bi-upc-scan', 'Serial numbers', 'violet', '', 'data-ua-open="#snSheet"'] : null,
        ['bi-clock-history', 'History', 'orange', url('admin/items/ledger.php?id=' . $id)],
        ['bi-upc', 'Barcode label', 'blue', url('admin/items/label.php?id=' . $id)],
    ], 'ua-prow') ?>
    <div class="ua-main"><?php if ($edit): ?><a class="btn btn-primary" href="<?= $editUrl ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
      <a class="btn btn-outline-primary" href="<?= url('admin/items/index.php') ?>">All products</a><?= ua_plus('itemPlus') ?></div>
  </div></div>
</div>
<div class="tr-cards mb-3">
  <?php foreach (array_filter([['Retail', $price('sale_price')], ['Dealer', (float) $it['dealer_price'] > 0 ? $price('dealer_price') : ''], ['MRP', (float) $it['mrp'] > 0 ? inr($it['mrp']) : ''], $cost ? ['Purchase', $price('purchase_price')] : null]) as [$l, $v]): if ($v === '') continue; ?>
  <div class="card mb-0"><div class="card-body py-3"><div class="small text-muted"><?= $l === 'Dealer' ? biz('dealer') : $l ?></div><div class="fs-5 fw-bold"><?= $v ?></div><?php if ($l !== 'MRP'): ?><div class="small text-muted">with GST <?= rtrim(rtrim($it['gst_rate'], '0'), '.') ?>%</div><?php endif; ?></div></div><?php endforeach; ?>
</div>
<?php if (count($sizes) > 1): ?><div class="ua-chips mb-3"><?php foreach ($sizes as $s): ?><a class="<?= (int) $s['id'] === $id ? 'on' : '' ?>" href="<?= url('admin/items/view.php?id=' . $s['id']) ?>"><?= e($s['pack_size']) ?> · <?= qty_fmt($s['stock_qty']) ?></a><?php endforeach; ?></div><?php endif; ?>
<div class="row g-3">
  <?php if (serials_ready() && $it['has_serial']): ?><div class="col-lg-6"><div class="card mb-0 h-100"><div class="card-body">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3"><h6 class="mb-0 me-auto"><i class="bi bi-upc-scan"></i> Serial numbers in stock · <?= count($sn) ?></h6>
      <?php if (count($sn) > 8): ?><input type="search" class="form-control form-control-sm" style="max-width:180px" placeholder="Find" aria-label="Find a serial number" data-ua-find=".sn-list span" data-none="#snNone"><?php endif; ?></div>
    <div class="sn-list" style="max-height:300px;overflow:auto"><?php foreach ($sn as $s): ?><span translate="no" data-find="<?= e(mb_strtolower($s['serial'])) ?>"<?= serials_can_change((int) $s['purchase_id']) ? ' role="button" tabindex="0" data-snfix="' . e($s['serial']) . '"' : '' ?> title="<?= e($s['bill_date'] && can('purchases.view') ? $s['sup'] . ' · ' . date('d-M-Y', strtotime($s['bill_date'])) : '') ?>"><?= e($s['serial']) ?></span><?php endforeach; ?></div>
    <div class="text-muted" id="snNone"<?= $sn ? ' hidden' : '' ?>><?= $sn ? 'Nothing found' : 'No serial numbers in stock yet.' ?></div>
  </div></div></div><?php endif; ?>
  <?php if (can('bills.view')): ?><div class="col-lg-6"><div class="card mb-0 h-100"><div class="card-body pb-2 flex-grow-0"><h6 class="mb-0">Last bills</h6></div>
    <?php if ($bills): ?><div class="table-responsive"><table class="table mb-0"><tbody><?php foreach ($bills as $b): ?><tr><td><a class="fw-semibold" href="<?= url('admin/invoices/view.php?id=' . $b['id']) ?>"><?= e($b['invoice_no']) ?></a><div class="small text-muted"><?= date('d-M-Y', strtotime($b['invoice_date'])) ?></div></td><td translate="no"><?= e($b['customer_name']) ?></td><td class="num"><?= qty_fmt($b['qty']) ?></td><td class="num"><?= inr($b['amount']) ?></td></tr><?php endforeach; ?></tbody></table></div>
    <?php else: ?><div class="card-body pt-2 text-muted">Not sold yet.</div><?php endif; ?></div></div><?php endif; ?>
</div>
<?= ua_sheet('itemPlus', $it['name'], [
    ['Stock', [
        can('items.adjust') ? ['bi-sliders', 'Change stock', 'teal', url('admin/items/adjust.php?id=' . $id)] : null,
        $edit ? ['bi-bell', 'Low alert', 'orange', '', 'data-ua-open="#alertSheet"'] : null,
        $edit && serials_ready() ? ['bi-upc-scan', 'Serial numbers', 'violet', '', 'data-ua-open="#snSheet"'] : null,
        can('purchases.create') ? ['bi-truck', 'Purchase', 'green', url('admin/purchases/edit.php')] : null,
    ]],
    ['Product', [
        $edit && item_photos_ready() ? ['bi-images', 'Photos', 'rose', '', 'data-ua-open="#photoSheet"'] : null,
        item_photos((int) ($it['group_id'] ?: $id)) ? ['bi-download', 'Download photos', 'green', url('admin/items/photos.php?id=' . $id)] : null,
        $edit ? ['bi-pencil', 'Edit details', 'blue', $editUrl] : null,
        ['bi-upc', 'Barcode label', 'teal', url('admin/items/label.php?id=' . $id)],
        can('items.create') ? ['bi-copy', 'Copy as new', 'violet', url('admin/items/edit.php?clone=' . $id)] : null,
        ['bi-clock-history', 'History', 'orange', url('admin/items/ledger.php?id=' . $id)],
        delreq_round('item'),
    ]],
]) ?>
<?= delreq_web_sheet('item', $id) ?>
<?php if ($edit): ?>
<?= ua_modal('alertSheet', 'Low stock alert', '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="alert"><label class="form-label" for="rl">Tell me when the stock is at or below</label><input class="form-control form-control-lg" id="rl" name="reorder_level" inputmode="decimal" value="' . e(qty_fmt($it['reorder_level'])) . '"><button class="btn btn-primary w-100 mt-3">Save</button></form>') ?>
<?php if (item_photos_ready()) echo ua_modal('photoSheet', 'Photos', item_photos_card_html($id)); ?>
<?php if (serials_ready()) echo ua_modal('snSheet', 'Add serial numbers', '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="serials"><label class="form-label" for="snT">Scan or type, one on each line</label><textarea class="form-control font-monospace" id="snT" name="serials" rows="6" required autocomplete="off"></textarea><div class="small text-muted mt-1">The stock count does not change. To correct or remove a number, click it in the list.</div><button class="btn btn-primary w-100 mt-3">Add</button></form>'); ?>
<?php if ($sn): ?>
<?= ua_modal('snFix', 'Correct or remove', '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="serial_fix"><input type="hidden" name="serial"><label class="form-label" for="snN">Serial number</label><input class="form-control form-control-lg font-monospace" id="snN" name="new" maxlength="80" autocomplete="off" required><div class="small text-muted mt-1">A number that came with a purchase changes on that purchase too. The stock count does not change.</div>'
    . '<button class="btn btn-primary w-100 mt-3">Save</button><button class="btn btn-outline-danger w-100 mt-2" name="remove" value="1" formnovalidate onclick="return confirm(\'Remove this serial number?\')"><i class="bi bi-trash3"></i> Remove</button></form>') ?>
<script>
document.querySelectorAll('[data-snfix]').forEach(s => {
  const open = () => { const m = document.getElementById('snFix'); m.querySelector('[name=serial]').value = m.querySelector('[name=new]').value = s.dataset.snfix; uaOpen('#snFix'); };
  s.addEventListener('click', open);
  s.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
});
</script>
<?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
