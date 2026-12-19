<?php
$PAGE_TITLE = 'Customer';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/vehicles.php';      // many vehicles per customer
require_once __DIR__ . '/../../includes/party_files.php';   // photos of old records (opening balance)

$id = (int) get('id');
need($id ? 'customers.edit' : 'customers.create');
if ($id) party_guard('customer', $id);
$c  = $id ? one("SELECT * FROM customers WHERE id = ?", [$id]) : null;
if ($id && !$c) { flash('Customer not found', 'danger'); redirect('admin/customers/index.php'); }

$vehicles = $id ? customer_vehicles($id) : [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $vehicles = vehicles_from_post((array) post('vehicle_no', []), (array) post('vehicle_model', []));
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
        'vehicle_no'    => $vehicles[0]['vehicle_no'] ?? null,   // the first vehicle; all of them go to customer_vehicles
        'vehicle_model' => $vehicles[0]['model'] ?? null,
        // typed as a positive amount + "they owe us" / "advance (they paid us)"; an advance is kept as a minus balance
        'opening_balance' => post('ob_kind') === 'adv' ? -abs(num(post('opening_balance'))) : (post('ob_kind') === 'owe' ? abs(num(post('opening_balance'))) : num(post('opening_balance'))),
        'active'        => 1,
    ];
    $geoErr = null;
    if (customer_geo_ready()) {   // shop location (V044)
        try { [$data['latitude'], $data['longitude']] = geo_clean(post('latitude'), post('longitude')); }
        catch (RuntimeException $ex) { $geoErr = $ex->getMessage(); $data['latitude'] = post('latitude'); $data['longitude'] = post('longitude'); }
    }
    if ($data['name'] === '') {
        flash('Name is required.', 'danger');
    } elseif ($data['customer_type'] === 'dealer' && $data['legal_name'] === null) {
        flash('Legal name is required for a dealer (the name registered with GST).', 'danger');
    } elseif ($data['day_bill'] && $data['gstin'] !== null) {
        flash('A customer with a GSTIN needs their own GST bill (B2B) — untick "Bill under DIRECT CUSTOMERS day bill" or remove the GSTIN.', 'danger');
    } elseif ($geoErr) {
        flash(e($geoErr), 'danger');
    } else {
        if ($id) {
            // the customer's bills / quotations that still show the old name & phone get the new ones
            require_once APP_ROOT . '/includes/customer_sync.php';
            db()->beginTransaction();
            try {
                update('customers', $data, 'id = :id', ['id' => $id]);
                save_customer_vehicles($id, $vehicles);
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
        else { $id = insert('customers', $data); party_map_new('customer', $id); save_customer_vehicles($id, $vehicles); flash('Customer added.'); }
        if (post('party_users_sent') && can('settings.users')) party_set_users('customer', (int) $id, (array) ($_POST['party_users'] ?? []));   // V047
        // photos of old records behind the opening balance
        $gone = party_files_delete('customer', $id, (array) post('remove_file', []));
        [$added, $bad] = party_files_save_upload('customer', $id, 'opening_files', (int) $U['id']);
        if ($added || $gone) flash(($added ? $added . ' file' . ($added > 1 ? 's' : '') . ' of old records added. ' : '') . ($gone ? $gone . ' removed.' : ''), 'info');
        foreach ($bad as $m) flash(e($m), 'warning');
        // the shop photo (one; a new one replaces the old)
        if (post('shop_photo_remove')) party_shop_photo_delete('customer', $id);
        $sp = $_FILES['shop_photo'] ?? null;
        if ($sp && ($sp['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                if ($sp['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($sp['tmp_name'])) throw new RuntimeException('the upload failed — try again.');
                party_shop_photo_set('customer', $id, $sp['tmp_name'], (int) $U['id']);
            } catch (Throwable $ex) { flash(e('Shop photo: ' . $ex->getMessage()), 'warning'); }
        }
        redirect('admin/customers/view.php?id=' . $id);
    }
    $c = $data + ['id' => $id];
}
$v = fn($k, $d = '') => e($c[$k] ?? $d);
?>
<h4 class="mb-3"><?= $id ? 'Edit Customer' : 'New Customer' ?></h4>
<form method="post" class="card" style="max-width:820px" enctype="multipart/form-data"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-3">
    <div class="col-12"><label class="form-label d-block">Customer Type</label>
      <?php $ct = ($c['customer_type'] ?? 'retail') === 'dealer' ? 'dealer' : 'retail'; ?>
      <div class="btn-group" role="group">
        <input type="radio" class="btn-check" name="customer_type" id="ctRetail" value="retail" <?= $ct === 'retail' ? 'checked' : '' ?>>
        <label class="btn btn-outline-primary" for="ctRetail"><i class="bi bi-person"></i> Retail</label>
        <input type="radio" class="btn-check" name="customer_type" id="ctDealer" value="dealer" <?= $ct === 'dealer' ? 'checked' : '' ?>>
        <label class="btn btn-outline-warning" for="ctDealer"><i class="bi bi-shop"></i> <?= biz_word_choice('word_dealer') === 'dealer' ? 'Dealer / Wholesale' : 'Wholesale' ?></label>
      </div>
      <small class="text-muted ms-2"><?= e(biz('dealers')) ?> are billed at each <?= strtolower(biz('item')) ?>'s <?= e(biz('dealer_price')) ?>.</small>
      <div class="form-check mt-2"><input type="checkbox" class="form-check-input" name="day_bill" id="dayBill" value="1" <?= !empty($c['day_bill']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="dayBill">Bill under DIRECT CUSTOMERS day bill <span class="text-muted">(receipts 26A, 26B … merged into the day's one GST bill; dues &amp; payments still tracked on this customer)</span></label>
        <div class="form-text">Only for customers without a GSTIN.</div></div></div>
    <div class="col-md-6"><label class="form-label required" id="nameLbl">Name</label><input class="form-control" name="name" value="<?= $v('name') ?>" required autofocus></div>
    <div class="col-md-6" id="legalWrap"><label class="form-label" id="legalLbl">Legal Name <span class="fw-normal text-muted">(as per GST)</span></label>
      <input class="form-control" name="legal_name" id="legalName" value="<?= $v('legal_name') ?>" maxlength="200" placeholder="Registered legal name of the business">
      <div class="form-text">Printed on the GST bill under the trade name. Required for <?= e(strtolower(biz('dealers'))) ?>.</div></div>
    <div class="col-md-3"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= $v('phone') ?>"></div>
    <div class="col-md-3"><label class="form-label">WhatsApp</label><input class="form-control" name="whatsapp" value="<?= $v('whatsapp') ?>" placeholder="if different"></div>
    <div class="col-md-4"><label class="form-label">GSTIN</label><input class="form-control" name="gstin" value="<?= $v('gstin') ?>"></div>
    <div class="col-md-2"><label class="form-label">State Code</label><input class="form-control" name="state_code" value="<?= $v('state_code') ?>" placeholder="33"></div>
    <?php if (feature_on('vehicles')): ?>
    <div class="col-12"><label class="form-label">Vehicles <span class="fw-normal text-muted">(a school or transport customer can have many — press + to add)</span></label>
      <?= vehicles_input_html($vehicles) ?></div>
    <?php else: foreach ($vehicles as $vh): ?><input type="hidden" name="vehicle_no[]" value="<?= e($vh['vehicle_no']) ?>"><input type="hidden" name="vehicle_model[]" value="<?= e($vh['model']) ?>"><?php endforeach; endif; ?>
    <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?= $v('address') ?></textarea></div>
    <?= customer_shop_fields_html((int) $id, $c ?? []) ?>
    <?php $ob = isset($_POST['opening_balance']) ? (post('ob_kind') === 'adv' ? -abs(num(post('opening_balance'))) : abs(num(post('opening_balance')))) : (float) ($c['opening_balance'] ?? 0);   // typed values stay after an error ?>
    <div class="col-md-3"><label class="form-label">Opening Balance (₹)</label>
      <div class="input-group"><input class="form-control num" name="opening_balance" value="<?= e(rtrim(rtrim(number_format(abs($ob), 2, '.', ''), '0'), '.')) ?>">
        <select class="form-select" name="ob_kind" style="max-width:52%" title="Old dues, or money they paid before">
          <option value="owe" <?= $ob >= 0 ? 'selected' : '' ?>>They owe us</option><option value="adv" <?= $ob < 0 ? 'selected' : '' ?>>Advance (they paid us)</option></select></div>
      <small class="text-muted">Before this software: dues they owe, or an advance they paid.</small></div>
    <div class="col-md-9"><label class="form-label">Old records <span class="fw-normal text-muted">(photos / PDFs behind the opening balance)</span></label>
      <?= party_files_input_html('customer', (int) $id) ?></div>
  </div>
  <hr>
<?php $psUsers = can('settings.users') ? party_scoped_users() : []; if ($psUsers): $psOn = array_flip($c ? party_users_of('customer', (int) $c['id']) : []); ?>
  <div class="mb-3"><label class="form-label">Logins that see this customer <small class="text-muted">(logins limited to their own customers &amp; suppliers)</small></label>
    <select class="form-select js-search" name="party_users[]" multiple data-placeholder="Pick logins"><?php foreach ($psUsers as $pu): ?><option value="<?= $pu['id'] ?>" <?= isset($psOn[(int) $pu['id']]) ? 'selected' : '' ?>><?= e($pu['name']) ?> (<?= e($pu['username']) ?>)</option><?php endforeach; ?></select>
    <input type="hidden" name="party_users_sent" value="1"></div>
  <?php endif; ?>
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
