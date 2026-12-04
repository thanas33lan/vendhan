<?php
// A supplier takes goods from our stock (e.g. their salesman takes back stock, or buys from us).
// The products go out of stock; the total is taken off what we owe the supplier and shows in the supplier statement.
$PAGE_TITLE = 'Goods taken by Supplier';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'delete') {
    try {
        $g = delete_supplier_goods((int) post('id'));
        flash('Entry ' . e($g['entry_no']) . ' deleted — the goods are back in stock.');
        redirect('admin/suppliers/view.php?id=' . $g['supplier_id'] . '&tab=goods');
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/suppliers/index.php'); }
}

$sid = (int) (get('supplier_id') ?: post('supplier_id'));
party_guard('supplier', $sid);
$s = one("SELECT * FROM suppliers WHERE id = ?", [$sid]);
if (!$s) { flash('Supplier not found', 'danger'); redirect('admin/suppliers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lines = [];
    foreach ((array) ($_POST['item_id'] ?? []) as $n => $iid) $lines[] = ['item_id' => (int) $iid, 'qty' => num($_POST['qty'][$n] ?? 0), 'rate' => num($_POST['rate'][$n] ?? 0)];
    try {
        $gid = create_supplier_goods($sid, preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('entry_date')) ? post('entry_date') : today(), $lines, post('note'), (int) $U['id']);
        $g = one("SELECT entry_no, total FROM supplier_goods WHERE id = ?", [$gid]);
        $paid = num(post('received'));
        if ($paid > 0) {   // supplier paid for it now: money received from the supplier (negative supplier payment)
            insert('supplier_payments', ['supplier_id' => $sid, 'amount' => -min($paid, (float) $g['total']), 'mode' => post('mode') ?: 'Cash',
                'paid_on' => post('entry_date') ?: today(), 'note' => 'Paid for goods ' . $g['entry_no'], 'created_by' => $U['id']]);
        }
        flash('Entry <strong>' . e($g['entry_no']) . '</strong> saved — ' . inr($g['total']) . ' taken off what we owe ' . e($s['name'])
            . ($paid > 0 ? ', and ' . inr(min($paid, (float) $g['total'])) . ' received from them' : '') . '. Goods taken out of stock. '
            . '<a href="' . e(url('admin/suppliers/goods_pdf.php?id=' . $gid)) . '" target="_blank"><i class="bi bi-file-earmark-pdf"></i> Goods note PDF</a>');
        redirect('admin/suppliers/view.php?id=' . $sid . '&tab=goods');
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
        redirect('admin/suppliers/goods.php?supplier_id=' . $sid);
    }
}
$bal = supplier_balance($sid);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">Goods taken by <?= e($s['name']) ?> <span class="text-muted fs-6">· <?= e(next_supplier_goods_no()) ?></span></h4>
  <div class="small">We owe now: <strong class="<?= $bal > 0.5 ? 'text-danger' : 'text-success' ?>"><?= inr(abs($bal)) ?> <?= $bal < -0.5 ? '(they owe us)' : '' ?></strong></div>
</div>
<form method="post" class="card" id="sgForm"><div class="card-body">
  <?= csrf_field() ?><input type="hidden" name="supplier_id" value="<?= $sid ?>">
  <div class="alert alert-info py-2 small d-flex gap-2"><i class="bi bi-info-circle-fill mt-1"></i>
    <div>Pick the products the supplier took from your shop. They go <strong>out of stock</strong> and the total is <strong>taken off what you owe the supplier</strong>
      (shown in the supplier statement). If they paid cash for it, enter it in <em>Received now</em>.</div></div>
  <div class="row g-2 mb-3">
    <div class="col-sm-3"><label class="form-label">Date</label><input type="date" class="form-control" name="entry_date" value="<?= today() ?>" max="<?= today() ?>"></div>
    <div class="col-sm-9"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="e.g. salesman took 2 bags for another shop"></div>
  </div>
  <input class="form-control form-control-lg mb-2" id="sgSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
  <div class="table-responsive"><table class="table table-sm align-middle line-table" id="sgLines" data-no-sort>
    <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:100px">In stock</th><th style="width:100px">Qty</th><th style="width:130px">Rate ₹</th><th class="num" style="width:120px">Amount</th><th class="no-sort text-nowrap" style="width:40px">Action</th></tr></thead>
    <tbody></tbody>
    <tfoot><tr class="fw-bold"><td colspan="4" class="text-end">Total — taken off what we owe</td><td class="num fs-5" id="sgTotal">0.00</td><td></td></tr></tfoot>
  </table></div>
  <div class="small text-muted mb-2" id="sgEmpty"><i class="bi bi-arrow-up"></i> Search and pick a product. Rate starts at the purchase price — change it to the agreed price.</div>
  <div class="row g-2 mb-2">
    <div class="col-sm-4"><label class="form-label">Received now ₹ <span class="text-muted small">(optional)</span></label><input class="form-control num" name="received" value="0"></div>
    <div class="col-sm-4"><label class="form-label">Mode</label><select class="form-select" name="mode"><option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Cheque</option></select></div>
  </div>
  <hr>
  <button class="btn btn-success" id="sgSave" disabled><i class="bi bi-check-lg"></i> Save</button>
  <a class="btn btn-light" href="<?= url('admin/suppliers/view.php?id=' . $sid) ?>">Cancel</a>
</div></form>
<script>
lineTable({ table: '#sgLines', search: '#sgSearch', rate: r => Math.round((parseFloat(r.purchase_price) || 0) * (1 + (parseFloat(r.gst_rate) || 0) / 100) * 100) / 100,
            total: '#sgTotal', save: '#sgSave', empty: '#sgEmpty' });
document.getElementById('sgSearch').focus();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
