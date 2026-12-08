<?php
/**
 * Barcode labels for a product (app 1.30): its own barcode, or — when it has none — an in-shop EAN-13 made from the
 * product's number (includes/barcode.php), saved so scanning finds it in billing and stock. Prints N labels on A4
 * label sheets or a label printer (the browser's Print). ?id=<item> &n=<labels>
 */
$PAGE_TITLE = 'Barcode labels';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/barcode.php';
need('items.view');

$id = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
$it = one("SELECT id, name, part_number, brand, unit, sale_price, mrp, barcode FROM items WHERE id = ?", [$id]);
if (!$it) { echo '<div class="alert alert-warning">Product not found.</div>'; require __DIR__ . '/../../includes/footer.php'; exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'make') {
    need('items.edit');
    try { $c = item_barcode_ensure($id); flash('Barcode made: ' . e($c) . ' — scan it in billing and stock.'); }
    catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/items/label.php?id=' . $id);
}
$code = trim((string) $it['barcode']);
$n = max(1, min(200, (int) (get('n') ?: 1)));
$price = (float) ($it['mrp'] > 0 ? $it['mrp'] : $it['sale_price']);
?>
<style>
.lbl-sheet { display: flex; flex-wrap: wrap; gap: 6mm; }
.lbl { width: 50mm; min-height: 25mm; border: 1px dashed #bbb; border-radius: 2mm; padding: 2mm; text-align: center; background: #fff; color: #000; break-inside: avoid; }
.lbl .nm { font-size: 9pt; font-weight: 700; line-height: 1.15; max-height: 2.3em; overflow: hidden; }
.lbl .sub { font-size: 7pt; }
.lbl svg { width: 100%; height: auto; max-height: 16mm; }
.lbl .pr { font-size: 9pt; font-weight: 700; }
@media print { body * { visibility: hidden; } .lbl-sheet, .lbl-sheet * { visibility: visible; } .lbl-sheet { position: absolute; left: 0; top: 0; } .lbl { border-color: transparent; } }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-upc-scan"></i> Barcode labels <span class="text-muted fs-6">· <?= e($it['name']) ?></span></h4>
  <a class="btn btn-outline-secondary btn-sm" href="<?= url('admin/items/index.php') ?>"><i class="bi bi-arrow-left"></i> Stock</a>
</div>
<?php if ($code === ''): ?>
  <div class="card"><div class="card-body">
    <p class="mb-2">This product has no barcode from the maker. Billora can make one from the product's own number — it is saved with the product, so scanning the label finds it in billing and stock.</p>
    <?php if (can('items.edit')): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="make"><button class="btn btn-primary"><i class="bi bi-upc"></i> Make a barcode</button></form>
    <?php else: ?><p class="text-muted small mb-0">Ask the admin: making a barcode needs "Edit products".</p><?php endif; ?>
  </div></div>
<?php else: ?>
  <form class="card mb-3"><div class="card-body d-flex flex-wrap gap-2 align-items-end">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div><label class="form-label small mb-1">Labels</label><input class="form-control" type="number" name="n" min="1" max="200" value="<?= $n ?>" style="width:110px"></div>
    <button class="btn btn-outline-primary">Show</button>
    <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
    <span class="small text-muted ms-auto">Barcode <?= e($code) ?><?= str_starts_with($code, '2') && is_ean13($code) ? ' (made by Billora)' : '' ?></span>
  </div></form>
  <div class="lbl-sheet">
    <?php $svg = barcode_svg($code); for ($i = 0; $i < $n; $i++): ?>
    <div class="lbl"><div class="nm"><?= e($it['name']) ?></div>
      <div class="sub"><?= e(implode(' · ', array_filter([$it['part_number'], $it['brand']]))) ?></div>
      <?= $svg ?>
      <?php if ($price > 0): ?><div class="pr"><?= $it['mrp'] > 0 ? 'MRP ' : '' ?>₹<?= number_format($price, 2) ?></div><?php endif; ?></div>
    <?php endfor; ?>
  </div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
