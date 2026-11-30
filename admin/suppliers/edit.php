<?php
$PAGE_TITLE = 'Supplier';
$NAV = 'suppliers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/party_files.php';   // photos of old records (opening balance)

$id = (int) get('id');
need($id ? 'suppliers.edit' : 'suppliers.create');
$s  = $id ? one("SELECT * FROM suppliers WHERE id = ?", [$id]) : null;
if ($id && !$s) { flash('Supplier not found', 'danger'); redirect('admin/suppliers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = [
        'name'    => trim(post('name')),
        'phone'   => trim(post('phone')) ?: null,
        'gstin'   => trim(post('gstin')) ?: null,
        'state_code' => trim(post('state_code')) ?: null,
        'address' => trim(post('address')) ?: null,
        'opening_balance' => num(post('opening_balance')),
        'active'  => 1,
    ];
    if (supplier_phone2_ready()) $data['phone2'] = trim(post('phone2')) ?: null;
    $own = norm_key_gstin((string) setting('company_gstin', ''));
    if ($data['name'] === '') flash('Name is required.', 'danger');
    elseif ($data['gstin'] && $own !== '' && norm_key_gstin($data['gstin']) === $own) flash('GSTIN ' . e($data['gstin']) . ' is your own shop\'s GSTIN, not the supplier\'s. Enter the supplier\'s GSTIN or leave it empty.', 'danger');
    else {
        if ($id) { update('suppliers', $data, 'id = :id', ['id' => $id]); flash('Supplier updated.'); }
        else { $id = insert('suppliers', $data); flash('Supplier added.'); }
        $gone = party_files_delete('supplier', $id, (array) post('remove_file', []));
        [$added, $bad] = party_files_save_upload('supplier', $id, 'opening_files', (int) $U['id']);
        if ($added || $gone) flash(($added ? $added . ' photo' . ($added > 1 ? 's' : '') . ' of old records added. ' : '') . ($gone ? $gone . ' removed.' : ''), 'info');
        foreach ($bad as $m) flash(e($m), 'warning');
        redirect('admin/suppliers/view.php?id=' . $id);
    }
    $s = $data + ['id' => $id];
}
$v = fn($k, $d = '') => e($s[$k] ?? $d);
?>
<h4 class="mb-3"><?= $id ? 'Edit Supplier' : 'New Supplier' ?></h4>
<form method="post" class="card" style="max-width:720px" enctype="multipart/form-data"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-md-6"><label class="form-label required">Name</label><input class="form-control" name="name" value="<?= $v('name') ?>" required autofocus></div>
    <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= $v('phone') ?>" maxlength="20"></div>
    <div class="col-md-3"><label class="form-label">GSTIN</label><input class="form-control" name="gstin" value="<?= $v('gstin') ?>"></div>
    <?php if (supplier_phone2_ready()): ?>
    <div class="col-md-3"><label class="form-label">Second Phone</label><input class="form-control" name="phone2" value="<?= $v('phone2') ?>" maxlength="20"></div>
    <?php endif; ?>
    <div class="col-md-2"><label class="form-label">State Code</label><input class="form-control" name="state_code" value="<?= $v('state_code') ?>"></div>
    <div class="col-md-4"><label class="form-label">Opening Balance (₹)</label><input class="form-control num" name="opening_balance" value="<?= $v('opening_balance', '0') ?>">
      <small class="text-muted">+ve = you owe them</small></div>
    <div class="col-md-6"><label class="form-label">Old records <span class="fw-normal text-muted">(photos behind the opening balance)</span></label>
      <?= party_files_input_html('supplier', (int) $id) ?></div>
    <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?= $v('address') ?></textarea></div>
  </div>
  <hr><button class="btn btn-primary">Save</button>
  <a href="<?= url('admin/suppliers/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
