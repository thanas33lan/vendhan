<?php
// Offers: buy N get M free (10 + 1). When a bill is saved, the free goods are given automatically and recorded
// as a free-goods entry linked to the bill and the shop (admin/stock/issues.php?kind=free).
$PAGE_TITLE = 'Offers';
$NAV = 'stockctl';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = post('action');
    if ($a === 'toggle') {
        q("UPDATE offers SET active = 1 - active WHERE id = ?", [(int) post('id')]);
        flash('Offer updated.');
    } elseif ($a === 'delete') {
        q("DELETE FROM offers WHERE id = ?", [(int) post('id')]);
        flash('Offer deleted. Free goods already given stay in the free goods list.');
    } else {
        $item = (int) post('item_id'); $free = (int) post('free_item_id');
        $buy = num(post('buy_qty')); $fq = num(post('free_qty'));
        $vf = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('valid_from')) ? post('valid_from') : null;
        $vt = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('valid_to')) ? post('valid_to') : null;
        $name = trim(post('name'));
        $it = $item ? one("SELECT id, name FROM items WHERE id = ?", [$item]) : null;
        if (!$it) flash('Pick the product the customer buys.', 'danger');
        elseif ($buy <= 0 || $fq <= 0) flash('Enter how many to buy and how many are free.', 'danger');
        elseif ($vf && $vt && $vf > $vt) flash('The offer ends before it starts — check the dates.', 'danger');
        else {
            $data = [
                'name' => mb_substr($name !== '' ? $name : $it['name'] . ' ' . qty_fmt($buy) . ' + ' . qty_fmt($fq), 0, 120),
                'item_id' => $item, 'buy_qty' => $buy, 'free_item_id' => $free && $free !== $item ? $free : null, 'free_qty' => $fq,
                'customer_type' => in_array(post('customer_type'), ['retail', 'dealer'], true) ? post('customer_type') : 'all',
                'valid_from' => $vf, 'valid_to' => $vt,
            ];
            if ((int) post('id')) { update('offers', $data, 'id = :id', ['id' => (int) post('id')]); flash('Offer saved.'); }
            else { insert('offers', $data + ['active' => 1, 'created_by' => $U['id']]); flash('Offer added — it is given automatically on new bills.'); }
        }
    }
    redirect('admin/stock/offers.php');
}

$edit = get('edit') ? one("SELECT o.*, i.name AS item_name, fi.name AS free_name FROM offers o JOIN items i ON i.id = o.item_id
                            LEFT JOIN items fi ON fi.id = o.free_item_id WHERE o.id = ?", [(int) get('edit')]) : null;
$offers = all("SELECT o.*, i.name AS item_name, i.stock_qty, COALESCE(fi.name, i.name) AS free_name,
                      (SELECT COUNT(*) FROM stock_issues s WHERE s.offer_id = o.id) AS times,
                      (SELECT COALESCE(SUM(si.qty),0) FROM stock_issues s JOIN stock_issue_items si ON si.issue_id = s.id WHERE s.offer_id = o.id) AS given,
                      (SELECT COALESCE(SUM(s.total_cost),0) FROM stock_issues s WHERE s.offer_id = o.id) AS cost
               FROM offers o JOIN items i ON i.id = o.item_id LEFT JOIN items fi ON fi.id = o.free_item_id ORDER BY o.active DESC, o.id DESC");
$t = today();
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-stars"></i> Offers — buy N get M free</h4>
  <div class="btn-group">
    <a class="btn btn-outline-primary" href="<?= url('admin/stock/issues.php?kind=free') ?>"><i class="bi bi-gift"></i> Free goods given</a>
    <?php if (can('stock.waste')): ?><a class="btn btn-outline-primary" href="<?= url('admin/stock/issues.php?kind=waste') ?>"><i class="bi bi-trash3"></i> Wastage</a><?php endif; ?>
  </div>
</div>
<div class="row g-3">
  <div class="col-lg-5">
    <form method="post" class="card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
      <h6><?= $edit ? 'Edit offer' : 'New offer' ?></h6>
      <p class="small text-muted">Example: buy <strong>10</strong> packets of 50 GM Turmeric, get <strong>1</strong> free. When a bill has 10 or more,
        the free packet is taken out of stock and listed under the shop's name — 20 bought = 2 free.</p>
      <div class="row g-2">
        <div class="col-12"><label class="form-label">Customer buys <span class="text-danger">*</span></label>
          <input type="hidden" name="item_id" id="oItem" value="<?= (int) ($edit['item_id'] ?? 0) ?>">
          <input class="form-control" id="oItemSearch" value="<?= e($edit['item_name'] ?? '') ?>" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off"></div>
        <div class="col-6"><label class="form-label">Buy qty</label><input class="form-control num" name="buy_qty" value="<?= qty_fmt($edit['buy_qty'] ?? 10) ?>" required></div>
        <div class="col-6"><label class="form-label">Free qty</label><input class="form-control num" name="free_qty" value="<?= qty_fmt($edit['free_qty'] ?? 1) ?>" required></div>
        <div class="col-12"><label class="form-label">Free product <span class="text-muted small">(empty = the same product)</span></label>
          <input type="hidden" name="free_item_id" id="oFree" value="<?= (int) ($edit['free_item_id'] ?? 0) ?>">
          <div class="input-group"><input class="form-control" id="oFreeSearch" value="<?= e($edit['free_name'] ?? '') ?>" placeholder="Same product" autocomplete="off">
            <button type="button" class="btn btn-outline-secondary" onclick="oFree.value='';oFreeSearch.value=''">Same</button></div></div>
        <div class="col-12"><label class="form-label">For</label>
          <select class="form-select" name="customer_type">
            <?php foreach (['all' => 'Everyone', 'retail' => biz('retail') . ' customers only', 'dealer' => biz('dealers') . ' only'] as $k => $l): ?>
              <option value="<?= $k ?>" <?= ($edit['customer_type'] ?? 'all') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-6"><label class="form-label">From</label><input type="date" class="form-control" name="valid_from" value="<?= e($edit['valid_from'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">Until</label><input type="date" class="form-control" name="valid_to" value="<?= e($edit['valid_to'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">Name <span class="text-muted small">(optional)</span></label><input class="form-control" name="name" maxlength="120" value="<?= e($edit['name'] ?? '') ?>" placeholder="e.g. Diwali 10 + 1"></div>
      </div>
      <hr>
      <button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= $edit ? 'Save offer' : 'Add offer' ?></button>
      <?php if ($edit): ?><a class="btn btn-light" href="<?= url('admin/stock/offers.php') ?>">Cancel</a><?php endif; ?>
    </div></form>
  </div>
  <div class="col-lg-7">
    <div class="card"><div class="table-responsive">
      <table class="table table-sm table-hover mb-0">
        <thead><tr><th>Offer</th><th>For</th><th>Dates</th><th class="num">Given</th><?php if (can('items.cost')): ?><th class="num">Cost</th><?php endif; ?><th class="no-sort text-nowrap">Action</th></tr></thead>
        <tbody>
        <?php foreach ($offers as $o):
            $running = $o['active'] && (!$o['valid_from'] || $o['valid_from'] <= $t) && (!$o['valid_to'] || $o['valid_to'] >= $t); ?>
          <tr class="<?= $o['active'] ? '' : 'text-muted' ?>">
            <td><div class="fw-semibold"><?= e($o['name']) ?></div><div class="small"><?= e($o['item_name']) ?> — <?= e(offer_text($o)) ?></div>
              <span class="badge <?= $running ? 'badge-soft-success' : 'badge-soft-secondary' ?>"><?= $running ? 'Running' : ($o['active'] ? 'Not in dates' : 'Off') ?></span></td>
            <td class="small"><?= $o['customer_type'] === 'all' ? 'Everyone' : e($o['customer_type'] === 'dealer' ? biz('dealer') : biz('retail')) ?></td>
            <td class="small text-nowrap"><?= $o['valid_from'] ? date('d-M-Y', strtotime($o['valid_from'])) : 'Any time' ?><br><?= $o['valid_to'] ? 'to ' . date('d-M-Y', strtotime($o['valid_to'])) : '' ?></td>
            <td class="num"><?= qty_fmt($o['given']) ?><div class="small text-muted"><?= (int) $o['times'] ?> bill<?= (int) $o['times'] === 1 ? '' : 's' ?></div></td>
            <?php if (can('items.cost')): ?><td class="num"><?= money($o['cost']) ?></td><?php endif; ?>
            <td class="text-end text-nowrap">
              <a class="btn btn-sm btn-icon btn-outline-primary" href="<?= url('admin/stock/offers.php?edit=' . $o['id']) ?>" title="Edit"><i class="bi bi-pencil"></i></a>
              <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $o['id'] ?>">
                <button class="btn btn-sm btn-icon btn-outline-secondary" title="<?= $o['active'] ? 'Switch off' : 'Switch on' ?>"><i class="bi bi-<?= $o['active'] ? 'pause' : 'play' ?>"></i></button></form>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete this offer?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $o['id'] ?>">
                <button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$offers): ?><tr><td colspan="6" class="text-center text-muted py-4">No offers yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div></div>
  </div>
</div>
<script>
const oItem = document.getElementById('oItem'), oItemSearch = document.getElementById('oItemSearch'),
      oFree = document.getElementById('oFree'), oFreeSearch = document.getElementById('oFreeSearch');
attachItemSearch(oItemSearch, r => { oItem.value = r.id; oItemSearch.value = r.name; }, { quickAdd: false });
attachItemSearch(oFreeSearch, r => { oFree.value = r.id; oFreeSearch.value = r.name; }, { quickAdd: false });
oItemSearch.addEventListener('input', () => oItem.value = '');
oFreeSearch.addEventListener('input', () => oFree.value = '');
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
