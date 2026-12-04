<?php
// Goods from a customer: the customer gives us material (we buy it from them).
// Picked products go into stock; the total is credited to the customer's account and shows in their statement.
$PAGE_TITLE = 'Goods from Customer';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/customer_goods.php';

// ?id=<goods entry> = edit that entry (privilege goods.edit); otherwise ?customer_id= = new entry (goods.create)
$gid = (int) (get('id') ?: post('goods_id'));
$g = $gid ? one("SELECT * FROM customer_goods WHERE id = ?", [$gid]) : null;
if ($gid && !$g) { flash('Goods entry not found', 'danger'); redirect('admin/customers/index.php'); }
need($g ? 'goods.edit' : 'goods.create');

$cid = $g ? (int) $g['customer_id'] : (int) (get('customer_id') ?: post('customer_id'));
party_guard('customer', $cid);
$c = one("SELECT id, name, phone, customer_type FROM customers WHERE id = ?", [$cid]);
if (!$c) { flash('Customer not found', 'danger'); redirect('admin/customers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = [];
    foreach ((array) ($_POST['item_id'] ?? []) as $n => $itemId) {
        $lines[] = ['item_id' => (int) $itemId, 'qty' => num($_POST['qty'][$n] ?? 0), 'rate' => num($_POST['rate'][$n] ?? 0)];
    }
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('entry_date')) ? post('entry_date') : today();
    if ($g) {
        try {
            update_customer_goods($gid, $date, $lines, post('note'));
            $n = one("SELECT entry_no, total FROM customer_goods WHERE id = ?", [$gid]);
            flash('Goods entry <strong>' . e($n['entry_no']) . '</strong> updated — ' . inr($n['total']) . ' credited to ' . e($c['name']) . '; stock adjusted for the changes.');
            redirect('admin/customers/view.php?id=' . $cid . '#g' . $gid);
        } catch (Throwable $e) {
            flash(e($e->getMessage()), 'danger');
            redirect('admin/customers/goods.php?id=' . $gid);
        }
    }
    try {
        $gid = create_customer_goods($cid, $date, $lines, post('note'), (int) $U['id']);
        $g = one("SELECT entry_no, total FROM customer_goods WHERE id = ?", [$gid]);
        flash('Goods entry <strong>' . e($g['entry_no']) . '</strong> saved — ' . inr($g['total']) . ' credited to ' . e($c['name']) . ' and the items added to stock.');
        redirect('admin/customers/view.php?id=' . $cid . '#g' . $gid);
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
        redirect('admin/customers/goods.php?customer_id=' . $cid);
    }
}
$bal = customer_balance($cid);
// lines to show when editing (with the product details the row needs)
$initLines = $g ? all("SELECT gi.qty, gi.rate, i.id, i.name, i.part_number, i.brand, i.stock_qty, i.purchase_price
                       FROM customer_goods_items gi JOIN items i ON i.id = gi.item_id WHERE gi.goods_id = ? ORDER BY gi.id", [$gid]) : [];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><?= $g ? 'Edit goods from' : 'Goods from' ?> <?= e($c['name']) ?> <span class="text-muted fs-6">· <?= e($g ? $g['entry_no'] : next_goods_no()) ?></span></h4>
  <div class="small">Current balance: <strong class="<?= $bal > 0.5 ? 'text-danger' : 'text-success' ?>"><?= inr(abs($bal)) ?> <?= $bal > 0.5 ? 'due from customer' : ($bal < -0.5 ? 'advance (we owe)' : '') ?></strong></div>
</div>

<form method="post" class="card goods-form" id="goodsForm"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="customer_id" value="<?= $cid ?>"><?php if ($g): ?><input type="hidden" name="goods_id" value="<?= $gid ?>"><?php endif; ?>
  <?php if ($g): ?>
  <div class="alert alert-warning py-2 small d-flex gap-2 align-items-start">
    <i class="bi bi-pencil-square mt-1"></i>
    <div>Editing entry <strong><?= e($g['entry_no']) ?></strong> (saved <?= date('d-M-Y h:i A', strtotime($g['created_at'])) ?>, ₹<?= money($g['total']) ?>).
      When you save, stock changes only by the difference — e.g. qty 2 → 3 adds 1; a removed product is taken back out of stock.</div>
  </div>
  <?php endif; ?>
  <div class="alert alert-info py-2 small d-flex gap-2 align-items-start">
    <i class="bi bi-info-circle-fill mt-1"></i>
    <div>Pick the products the customer gave you. They are <strong>added to stock</strong>, and the total is <strong>credited to the customer's account</strong>
      (it reduces what they owe and appears in their statement). Paying them cash for it? Record it on the customer page as <em>Paid to customer</em>.</div>
  </div>
  <div class="row g-3 mb-3">
    <div class="col-sm-4 col-md-3"><label class="form-label">Date</label><input type="date" class="form-control" name="entry_date" value="<?= e($g['entry_date'] ?? today()) ?>" max="<?= today() ?>"></div>
    <div class="col-sm-8 col-md-9"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" value="<?= e($g['note'] ?? '') ?>" placeholder="Optional — e.g. old batteries exchanged, returned unused parts"></div>
  </div>

  <div class="position-relative mb-2">
    <i class="bi bi-search goods-search-icon"></i>
    <input class="form-control form-control-lg goods-search" id="goodsSearch" placeholder="Search product to add — part no., name, brand…" autocomplete="off">
  </div>
  <div class="table-responsive">
    <table class="table table-sm align-middle line-table" id="goodsLines" data-no-sort>
      <thead><tr><th>Product</th><th class="num" style="width:110px">In stock</th><th style="width:110px">Qty</th><th style="width:140px">Rate ₹</th><th class="num" style="width:130px">Amount</th><th class="no-sort text-nowrap" style="width:44px">Action</th></tr></thead>
      <tbody></tbody>
      <tfoot><tr class="fw-bold"><td colspan="4" class="text-end">Total credited to customer</td><td class="num fs-5 text-success" id="goodsTotal">0.00</td><td></td></tr></tfoot>
    </table>
  </div>
  <div class="text-muted small mb-3" id="goodsEmpty"><i class="bi bi-arrow-up"></i> Search and pick a product to add it. Product not in the list? <a href="<?= url('admin/items/edit.php') ?>" target="_blank">Create it</a> first, then search again.</div>
  <hr>
  <button class="btn btn-success" id="goodsSave" disabled><i class="bi bi-check-lg"></i> <?= $g ? 'Save changes' : 'Save — add to stock &amp; credit customer' ?></button>
  <a href="<?= url('admin/customers/view.php?id=' . $cid . ($g ? '#g' . $gid : '')) ?>" class="btn btn-light">Cancel</a>
</div></form>

<script>
(function () {
  const tbody = document.querySelector('#goodsLines tbody'), search = document.getElementById('goodsSearch');
  const fmt = n => Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  function calc() {
    let t = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
      const a = (parseFloat(tr.querySelector('.qty').value) || 0) * (parseFloat(tr.querySelector('.rate').value) || 0);
      tr.querySelector('.amt').textContent = fmt(a); t += a;
    });
    document.getElementById('goodsTotal').textContent = fmt(t);
    const n = tbody.children.length;
    document.getElementById('goodsSave').disabled = !n;
    document.getElementById('goodsEmpty').classList.toggle('d-none', n > 0);
  }
  function add(r, init) {
    const have = init ? null : tbody.querySelector('tr[data-item="' + r.id + '"]');
    if (have) { const q = have.querySelector('.qty'); q.value = (parseFloat(q.value) || 0) + 1; calc(); q.focus(); q.select(); return; }
    const tr = document.createElement('tr');
    tr.dataset.item = r.id;
    tr.innerHTML = `<td><input type="hidden" name="item_id[]" value="${r.id}"><div class="fw-semibold">${escHtml(r.name)}</div>
        <div class="small text-muted">${escHtml(r.part_number)}${r.brand ? ' · ' + escHtml(r.brand) : ''}</div></td>
      <td class="num text-muted">${escHtml(String(parseFloat(r.stock_qty)))}</td>
      <td><input class="form-control form-control-sm num qty" name="qty[]" value="${init ? +init.qty : 1}" inputmode="decimal" required></td>
      <td><input class="form-control form-control-sm num rate" name="rate[]" value="${init ? +init.rate : (parseFloat(r.purchase_price) || 0)}" inputmode="decimal" required></td>
      <td class="num amt">0.00</td>
      <td><button type="button" class="btn btn-sm btn-icon btn-outline-danger" title="Remove"><i class="bi bi-x-lg"></i></button></td>`;
    tr.querySelector('button').onclick = () => { tr.remove(); calc(); search.focus(); };
    tr.querySelectorAll('input.num').forEach(i => i.addEventListener('input', calc));
    tbody.appendChild(tr);
    calc();
    if (init) return;
    const q = tr.querySelector('.qty'); q.focus(); q.select();
  }
  // editing: the entry's saved lines
  <?= json_encode($initLines, JSON_HEX_TAG | JSON_HEX_AMP) ?>.forEach(l => add(l, l));
  attachItemSearch(search, r => { search.value = ''; add(r); });
  // Enter in qty/rate jumps back to the product search instead of saving half-filled
  document.getElementById('goodsForm').addEventListener('keydown', ev => {
    if (ev.key === 'Enter' && ev.target.matches('#goodsLines input')) { ev.preventDefault(); search.focus(); }
  });
  calc();
  search.focus();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
