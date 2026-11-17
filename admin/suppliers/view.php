<?php
$PAGE_TITLE = 'Supplier Ledger';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
$s  = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
if (!$s) { flash('Supplier not found', 'danger'); redirect('admin/suppliers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'pay') {
    need('suppliers.pay');
    $amt = num(post('amount'));
    if ($amt > 0) {
        insert('supplier_payments', [
            'supplier_id' => $id,
            'purchase_id' => (int) post('purchase_id') ?: null,
            'amount'      => $amt,
            'mode'        => post('mode') ?: 'Cash',
            'paid_on'     => post('paid_on') ?: today(),
            'note'        => trim(post('note')) ?: null,
            'created_by'  => $U['id'],
        ]);
        if ((int) post('purchase_id')) {
            q("UPDATE purchases SET paid_amount = paid_amount + ? WHERE id = ?", [$amt, (int) post('purchase_id')]);
        }
        flash('Payment of ' . inr($amt) . ' recorded.');
    }
    redirect('admin/suppliers/view.php?id=' . $id);
}

$bal = supplier_balance($id);
$purchases = all("SELECT * FROM purchases WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC", [$id]);
$payments  = all("SELECT * FROM supplier_payments WHERE supplier_id = ? ORDER BY paid_on DESC, id DESC", [$id]);
$openP = array_filter($purchases, fn($p) => $p['paid_amount'] + 0.01 < $p['total']);
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><?= e($s['name']) ?> <span class="text-muted fs-6"><?= e($s['phone']) ?></span></h4>
  <div>
    <?php if (can('suppliers.edit')): ?><a class="btn btn-outline-primary" href="<?= url('admin/suppliers/edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <?php if (can('purchases.create')): ?><a class="btn btn-primary" href="<?= url('admin/purchases/edit.php?supplier_id=' . $id) ?>"><i class="bi bi-truck"></i> New Purchase</a><?php endif; ?>
  </div>
</div>

<div class="row g-3 mb-3">
  <div class="col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Pending Due</div>
    <div class="stat-value <?= $bal > 0.5 ? 'text-danger' : 'text-success' ?>"><?= inr($bal) ?></div></div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Total Purchased</div>
    <div class="stat-value"><?= inr(array_sum(array_column($purchases, 'total'))) ?></div></div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Total Paid</div>
    <div class="stat-value"><?= inr(array_sum(array_column($payments, 'amount'))) ?></div></div></div></div>
  <div class="col-md-3"><div class="card stat-card"><div class="card-body"><div class="stat-label">Opening Balance</div>
    <div class="stat-value"><?= inr($s['opening_balance']) ?></div></div></div></div>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card mb-3"><div class="card-header">Purchases</div><div class="table-responsive">
      <table class="table table-sm mb-0"><thead><tr><th>Bill</th><th>Date</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Due</th></tr></thead><tbody>
      <?php foreach ($purchases as $p): ?>
        <tr><td><a href="<?= url('admin/purchases/view.php?id=' . $p['id']) ?>"><?= e($p['bill_no'] ?: '#' . $p['id']) ?></a></td>
        <td><?= date('d-M-Y', strtotime($p['bill_date'])) ?></td>
        <td class="num"><?= money($p['total']) ?></td><td class="num"><?= money($p['paid_amount']) ?></td>
        <td class="num <?= $p['total'] - $p['paid_amount'] > 0.5 ? 'text-danger' : '' ?>"><?= money($p['total'] - $p['paid_amount']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$purchases): ?><tr><td colspan="5" class="text-muted text-center py-3">No purchases</td></tr><?php endif; ?>
      </tbody></table>
    </div></div>
    <div class="card"><div class="card-header">Payments Made</div><div class="table-responsive">
      <table class="table table-sm mb-0"><thead><tr><th>Date</th><th class="num">Amount</th><th>Mode</th><th>Against</th><th>Note</th></tr></thead><tbody>
      <?php foreach ($payments as $p): ?>
        <tr><td><?= date('d-M-Y', strtotime($p['paid_on'])) ?></td><td class="num"><?= money($p['amount']) ?></td>
        <td><?= e($p['mode']) ?></td><td><?= $p['purchase_id'] ? 'Purchase #' . $p['purchase_id'] : '—' ?></td><td><?= e($p['note']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$payments): ?><tr><td colspan="5" class="text-muted text-center py-3">No payments</td></tr><?php endif; ?>
      </tbody></table>
    </div></div>
  </div>
  <div class="col-lg-5">
    <?php if (can('suppliers.pay')): ?>
    <div class="card"><div class="card-header">Record Payment to Supplier</div><div class="card-body">
      <form method="post" class="row g-2">
        <?= csrf_field() ?><input type="hidden" name="action" value="pay">
        <div class="col-6"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" required></div>
        <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="paid_on" value="<?= today() ?>"></div>
        <div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode">
          <option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Cheque</option></select></div>
        <div class="col-6"><label class="form-label">Against Purchase</label><select class="form-select js-search" name="purchase_id">
          <option value="">General / On account</option>
          <?php foreach ($openP as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['bill_no'] ?: '#' . $p['id']) ?> (<?= money($p['total'] - $p['paid_amount']) ?> due)</option><?php endforeach; ?>
        </select></div>
        <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note"></div>
        <div class="col-12"><button class="btn btn-success w-100"><i class="bi bi-cash"></i> Record Payment</button></div>
      </form>
    </div></div>
    <?php endif; ?>
  </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
