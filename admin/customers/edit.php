<?php
$PAGE_TITLE = 'Customer';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';

$id = (int) get('id');
need($id ? 'customers.edit' : 'customers.create');
$c  = $id ? one("SELECT * FROM customers WHERE id = ?", [$id]) : null;
if ($id && !$c) { flash('Customer not found', 'danger'); redirect('admin/customers/index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = [
        'name'          => trim(post('name')),
        'legal_name'    => trim(post('legal_name')) ?: null,
        'customer_type' => post('customer_type') === 'dealer' ? 'dealer' : 'retail',
        'day_bill'      => post('day_bill') ? 1 : 0,
        'phone'         => trim(post('phone')) ?: null,
        'whatsapp'      => trim(post('whatsapp')) ?: (trim(post('phone')) ?: null),
        'gstin'         => trim(post('gstin')) ?: null,
        'state_code'    => trim(post('state_code')) ?: null,
        'address'       => trim(post('address')) ?: null,
        'vehicle_no'    => strtoupper(trim(post('vehicle_no'))) ?: null,
        'vehicle_model' => trim(post('vehicle_model')) ?: null,
        'opening_balance' => num(post('opening_balance')),
        'active'        => 1,
    ];
    if ($data['name'] === '') {
        flash('Name is required.', 'danger');
    } elseif ($data['customer_type'] === 'dealer' && $data['legal_name'] === null) {
        flash('Legal name is required for a dealer (the name registered with GST).', 'danger');
    } elseif ($data['day_bill'] && $data['gstin'] !== null) {
        flash('A customer with a GSTIN needs their own GST bill (B2B) — untick "Bill under DIRECT CUSTOMERS day bill" or remove the GSTIN.', 'danger');
    } else {
        if ($id) {
            // the customer's bills / quotations that still show the old name & phone get the new ones
            require_once APP_ROOT . '/includes/customer_sync.php';
            db()->beginTransaction();
            try {
                update('customers', $data, 'id = :id', ['id' => $id]);
                $synced = sync_customer_to_bills($id, $c, $data);
                db()->commit();
            } catch (Throwable $ex) {
                db()->rollBack();
                throw $ex;
            }
            $more = array_filter([$synced['bills'] ? $synced['bills'] . ' bill' . ($synced['bills'] > 1 ? 's' : '') : '',
                                  $synced['quotes'] ? $synced['quotes'] . ' quotation' . ($synced['quotes'] > 1 ? 's' : '') : '']);
            flash('Customer updated.' . ($more ? ' Name / phone also updated on ' . implode(' and ', $more) . '.' : ''));
        }
        else { $id = insert('customers', $data); flash('Customer added.'); }
        redirect('admin/customers/view.php?id=' . $id);
    }
    $c = $data + ['id' => $id];
}
$v = fn($k, $d = '') => e($c[$k] ?? $d);
?>
<h4 class="mb-3"><?= $id ? 'Edit Customer' : 'New Customer' ?></h4>
<form method="post" class="card" style="max-width:820px"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-12"><label class="form-label d-block">Customer Type</label>
      <?php $ct = ($c['customer_type'] ?? 'retail') === 'dealer' ? 'dealer' : 'retail'; ?>
      <div class="btn-group" role="group">
        <input type="radio" class="btn-check" name="customer_type" id="ctRetail" value="retail" <?= $ct === 'retail' ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary" for="ctRetail"><i class="bi bi-person"></i> Retail</label>
        <input type="radio" class="btn-check" name="customer_type" id="ctDealer" value="dealer" <?= $ct === 'dealer' ? 'checked' : '' ?>>
        <label class="btn btn-outline-warning" for="ctDealer"><i class="bi bi-shop"></i> <?= is_grocery() ? 'Wholesale (shop)' : 'Dealer / Wholesale' ?></label>
      </div>
      <small class="text-muted ms-2"><?= is_grocery() ? 'Wholesale customers (shops) are billed at each product\'s Wholesale Price.' : 'Dealers are billed at each item\'s Dealer Price.' ?></small>
      <div class="form-check mt-2"><input type="checkbox" class="form-check-input" name="day_bill" id="dayBill" value="1" <?= !empty($c['day_bill']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="dayBill">Bill under DIRECT CUSTOMERS day bill <span class="text-muted">(receipts 26A, 26B … merged into the day's one GST bill; dues &amp; payments still tracked on this customer)</span></label>
        <div class="form-text">Only for customers without a GSTIN.</div></div></div>
    <div class="col-md-6"><label class="form-label required" id="nameLbl">Name</label><input class="form-control" name="name" value="<?= $v('name') ?>" required autofocus></div>
    <div class="col-md-6" id="legalWrap"><label class="form-label" id="legalLbl">Legal Name <span class="fw-normal text-muted">(as per GST)</span></label>
      <input class="form-control" name="legal_name" id="legalName" value="<?= $v('legal_name') ?>" maxlength="200" placeholder="Registered legal name of the business">
      <div class="form-text">Printed on the GST bill under the trade name. Required for dealers.</div></div>
    <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= $v('phone') ?>"></div>
    <div class="col-md-3"><label class="form-label">WhatsApp</label><input class="form-control" name="whatsapp" value="<?= $v('whatsapp') ?>" placeholder="if different"></div>
    <div class="col-md-4"><label class="form-label">GSTIN</label><input class="form-control" name="gstin" value="<?= $v('gstin') ?>"></div>
    <div class="col-md-2"><label class="form-label">State Code</label><input class="form-control" name="state_code" value="<?= $v('state_code') ?>" placeholder="33"></div>
    <div class="col-md-3"><label class="form-label">Vehicle No.</label><input class="form-control text-uppercase" name="vehicle_no" value="<?= $v('vehicle_no') ?>"></div>
    <?php if (!is_grocery()): ?><div class="col-md-3"><label class="form-label">Vehicle Model</label><input class="form-control" name="vehicle_model" value="<?= $v('vehicle_model') ?>"></div><?php else: ?><input type="hidden" name="vehicle_model" value="<?= $v('vehicle_model') ?>"><?php endif; ?>
    <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?= $v('address') ?></textarea></div>
    <div class="col-md-3"><label class="form-label">Opening Balance (₹)</label><input class="form-control num" name="opening_balance" value="<?= $v('opening_balance', '0') ?>">
      <small class="text-muted">+ve = customer owes you</small></div>
  </div>
  <hr>
  <button class="btn btn-primary">Save</button>
  <a href="<?= url('admin/customers/index.php') ?>" class="btn btn-light">Cancel</a>
</div></form>
<script>
// Dealers: "Name" is the trade name and the legal name (as per GST) is required.
(() => {
  const legal = document.getElementById('legalName'), lbl = document.getElementById('legalLbl'), nameLbl = document.getElementById('nameLbl');
  const sync = () => {
    const dealer = document.getElementById('ctDealer').checked;
    legal.required = dealer;
    lbl.classList.toggle('required', dealer);
    nameLbl.textContent = dealer ? 'Trade Name (shop / company name)' : 'Name';
  };
  document.querySelectorAll('[name=customer_type]').forEach(r => r.addEventListener('change', sync));
  sync();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
