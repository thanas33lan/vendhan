<?php
$PAGE_TITLE = 'Adjust Stock';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
if ($id) item_guard($id);   // V060: a login limited to its own products
$item = one("SELECT * FROM items WHERE id = ?", [$id]);
if (!$item) { flash('Item not found', 'danger'); redirect('admin/items/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = post('mode');
    $qty  = num(post('qty'));
    $note = trim(post('note'));
    if ($qty <= 0) {
        flash('Enter a quantity greater than zero.', 'danger');
    } else {
        $change = $mode === 'in' ? $qty : ($mode === 'out' ? -$qty : ($qty - (float) $item['stock_qty']));
        move_stock($id, $change, 'adjustment', 'adjust', null, $note ?: 'Manual adjustment');
        flash('Stock adjusted. New balance: ' . rtrim(rtrim(scalar("SELECT stock_qty FROM items WHERE id=?", [$id]), '0'), '.'));
        redirect('admin/items/index.php?q=' . urlencode($item['part_number']));
    }
}
?>
<h4 class="mb-3">Adjust Stock — <?= e($item['part_number']) ?> <span class="text-muted"><?= e($item['name']) ?></span></h4>
<form method="post" class="card" style="max-width:520px"><div class="card-body">
  <?= csrf_field() ?>
  <p>Current stock: <strong><?= rtrim(rtrim($item['stock_qty'], '0'), '.') ?> <?= e($item['unit']) ?></strong></p>
  <div class="mb-3"><label class="form-label">Adjustment type</label>
    <select class="form-select" name="mode">
      <option value="in">Add stock (+)</option>
      <option value="out">Remove stock (−)</option>
      <option value="set">Set exact count</option>
    </select>
  </div>
  <div class="mb-3"><label class="form-label">Quantity</label><input class="form-control num" name="qty" autofocus required></div>
  <div class="mb-3"><label class="form-label">Reason / Note</label><input class="form-control" name="note" placeholder="Damaged, stock count correction, free replacement…"></div>
  <button class="btn btn-primary">Apply</button>
  <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
