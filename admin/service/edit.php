<?php
/** Take in a phone for service or a product under warranty, or correct a job (V075). */
$PAGE_TITLE = 'Service job';
$NAV = 'service';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/warranty_ui.php';
need('service.manage');
if (!service_on()) { redirect('admin/service/index.php'); }

$id = (int) get('id');
$j = $id ? service_job($id, $U) : null;
if ($id && !$j) { flash('Service job not found.', 'danger'); redirect('admin/service/index.php'); }
$cid = (int) get('customer_id');
if (!$j && $cid && party_allowed('customer', $cid) && ($c = one("SELECT id, name, phone FROM customers WHERE id = ?", [$cid]))) $v = ['customer_id' => $c['id'], 'cust_name' => $c['name'], 'cust_phone' => $c['phone']];
$v = ($v ?? []) + ($j ?? []) + array_fill_keys(['customer_id', 'cust_name', 'cust_phone', 'cust_email', 'brand', 'model', 'imei', 'service_need', 'comments', 'accessories', 'estimate', 'promised_on', 'staff_note', 'item_id', 'bill_no', 'sold_on', 'warranty_until'], '');
$kind = $j['kind'] ?? service_kind(); $war = $kind === 'warranty';
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $v = array_merge($v, array_intersect_key(array_map(fn($x) => is_string($x) ? $x : '', $_POST), $v));
    try {
        $cust = (int) post('customer_id');
        if ($cust && (!party_allowed('customer', $cust) || !scalar("SELECT id FROM customers WHERE id = ?", [$cust]))) $cust = 0;
        $f = service_clean($_POST, false, $kind);
        if ($j) { if ($war) $f = warranty_fill($f); update('service_jobs', $f + ['customer_id' => $cust ?: service_customer_of($f['cust_phone'])], 'id = :id', ['id' => $id]); $new = false; }
        else [$id, $new] = service_add($f, ['customer_id' => $cust, 'created_by' => (int) $U['id'], 'client_uuid' => (string) post('uuid')]);
        [, $bad] = upload_each('files', fn(string $tmp, string $name) => service_file_add($id, $tmp, $name, (int) $U['id']));
        $mail = $new ? service_notify($id) : null;
        flash($j ? 'Saved.' : service_w('job', $kind) . ' created.' . ($mail === true ? ' The customer got the tracking code by email.' : ''));
        if (is_string($mail)) flash($mail, 'warning');
        if ($bad) flash('Not added: ' . e(implode(', ', $bad)), 'warning');
        redirect('admin/service/view.php?id=' . $id);
    } catch (PDOException $e) { throw $e; }
    catch (RuntimeException $e) { $err = $e->getMessage(); }
}
$customers = can('customers.view') ? all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY name") : [];
$x = fn(string $k) => e((string) $v[$k]);
$mb = service_video_max() >> 20;
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><i class="bi <?= service_w('icon', $kind) ?>"></i> <?= $j ? 'Edit ' . e(service_code_show($j['track_code'])) : service_w('new', $kind) ?></h4>
  <a class="btn btn-outline-secondary btn-sm" href="<?= url($j ? 'admin/service/view.php?id=' . $id : 'admin/service/index.php?kind=' . $kind) ?>"><i class="bi bi-arrow-left"></i> Back</a>
</div>
<?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" id="svcForm"><?= csrf_field() ?><input type="hidden" name="uuid" value="<?= e((string) post('uuid') ?: bin2hex(random_bytes(16))) ?>">
<?php if ($war): ?><div class="card mb-3"><div class="card-body"><label class="form-label fw-bold" for="wfQ">Find it in your bills</label>
  <?= warranty_find_html() ?></div></div><?php endif; ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="card h-100"><div class="card-body"><h6 class="fw-bold mb-3">Customer</h6><div class="row g-3">
    <?php if ($customers): ?><div class="col-12"><label class="form-label" for="svcCust">Choose a saved customer (optional)</label>
      <select class="form-select js-search" name="customer_id" id="svcCust" data-no-tr><option value="">New or not saved</option>
        <?php foreach ($customers as $c): ?><option value="<?= $c['id'] ?>" data-name="<?= e($c['name']) ?>" data-phone="<?= e($c['phone']) ?>" <?= (int) $v['customer_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name'] . ($c['phone'] ? ' · ' . $c['phone'] : '')) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <div class="col-sm-6"><label class="form-label">Name *</label><input class="form-control" name="cust_name" maxlength="150" required value="<?= $x('cust_name') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Phone *</label><input class="form-control" name="cust_phone" inputmode="tel" maxlength="20" required value="<?= $x('cust_phone') ?>"></div>
    <div class="col-12"><label class="form-label">Email</label><input class="form-control" type="email" name="cust_email" maxlength="150" value="<?= $x('cust_email') ?>">
      <div class="form-text">The tracking code and link go to this address<?= $j ? '' : ' as soon as you save' ?>.</div></div>
  </div></div></div></div>
  <div class="col-lg-6"><div class="card h-100"><div class="card-body"><h6 class="fw-bold mb-3"><?= service_w('thing', $kind) ?></h6><div class="row g-3">
    <?php if ($war): ?><input type="hidden" name="item_id" value="<?= $x('item_id') ?>">
    <div class="col-sm-8"><label class="form-label">Product *</label><input class="form-control" name="model" maxlength="180" required value="<?= $x('model') ?>"></div>
    <div class="col-sm-4"><label class="form-label">Brand</label><input class="form-control" name="brand" maxlength="60" value="<?= $x('brand') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Serial number</label><input class="form-control" name="imei" maxlength="80" value="<?= $x('imei') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Bill number</label><input class="form-control" name="bill_no" maxlength="40" value="<?= $x('bill_no') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Date of purchase</label><input class="form-control" type="date" name="sold_on" max="<?= today() ?>" value="<?= $x('sold_on') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Warranty until</label><input class="form-control" type="date" name="warranty_until" value="<?= $x('warranty_until') ?>"><div class="form-text" id="wfState" role="status"></div></div>
    <?php else: ?>
    <div class="col-sm-6"><label class="form-label">Brand</label><input class="form-control" name="brand" maxlength="60" list="svcBrands" value="<?= $x('brand') ?>"></div>
    <div class="col-sm-6"><label class="form-label">Model *</label><input class="form-control" name="model" maxlength="100" required value="<?= $x('model') ?>"></div>
    <div class="col-sm-6"><label class="form-label">IMEI / serial number</label><input class="form-control" name="imei" maxlength="40" value="<?= $x('imei') ?>"></div>
    <?php endif; ?>
    <div class="<?= $war ? 'col-12' : 'col-sm-6' ?>"><label class="form-label">Left with the <?= service_w('your', $kind) ?></label><input class="form-control" name="accessories" maxlength="200" placeholder="<?= service_w('left', $kind) ?>" value="<?= $x('accessories') ?>"></div>
  </div></div></div></div>
  <div class="col-12"><div class="card"><div class="card-body"><h6 class="fw-bold mb-3"><?= $war ? 'Claim' : 'Service' ?></h6><div class="row g-3">
    <div class="col-md-4"><label class="form-label"><?= service_w('need', $kind) ?> *</label><input class="form-control" name="service_need" maxlength="200" required list="svcNeeds" value="<?= $x('service_need') ?>"></div>
    <div class="col-md-4"><label class="form-label"><?= $war ? 'Charges ₹ (if any)' : 'Estimated cost ₹' ?></label><input class="form-control" name="estimate" inputmode="decimal" value="<?= (float) $v['estimate'] > 0 ? e(rtrim(rtrim((string) $v['estimate'], '0'), '.')) : '' ?>"><div class="form-text">The customer sees it.</div></div>
    <div class="col-md-4"><label class="form-label">Expected date</label><input class="form-control" type="date" name="promised_on" value="<?= $x('promised_on') ?>"><div class="form-text">The customer sees it.</div></div>
    <div class="col-md-6"><label class="form-label">Problem in the customer's words</label><textarea class="form-control" name="comments" rows="3" maxlength="2000"><?= $x('comments') ?></textarea></div>
    <div class="col-md-6"><label class="form-label"><i class="bi bi-lock"></i> Private note</label><textarea class="form-control" name="staff_note" rows="3" maxlength="1000"><?= $x('staff_note') ?></textarea><div class="form-text">Only your staff sees it.</div></div>
    <?php if (!$j): ?><div class="col-12"><label class="form-label">Photos or a video (optional)</label><input class="form-control" type="file" name="files[]" multiple accept="image/*,video/mp4,video/quicktime,video/3gpp,video/webm">
      <div class="form-text">Up to <?= SERVICE_PHOTOS_MAX ?> photos and one video of <?= $mb ?> MB. Only your staff sees them.</div></div><?php endif; ?>
  </div></div></div></div>
</div>
<datalist id="svcBrands"><?php foreach (SERVICE_BRANDS as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist>
<datalist id="svcNeeds"><?php foreach (service_needs($kind) as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist>
<button class="btn btn-primary mt-3"><i class="bi bi-check-lg"></i> <?= $j ? 'Save' : service_w('take', $kind) ?></button>
</form>
<script>
(function () {
  const f = document.getElementById('svcForm'), s = document.getElementById('svcCust');
  if (s) s.addEventListener('change', () => { const o = s.selectedOptions[0]; if (!o || !o.value) return; f.cust_name.value = o.dataset.name; if (o.dataset.phone) f.cust_phone.value = o.dataset.phone; });
  f.addEventListener('submit', () => setTimeout(() => f.querySelectorAll('button').forEach(b => b.disabled = true)));
})();
</script>
<?php if ($war): ?><?= warranty_find_js() ?><script>
(function () {   // a found unit fills the form; the customer only when none is typed yet
  const f = document.getElementById('svcForm'), st = document.getElementById('wfState');
  const state = () => { const d = f.warranty_until.value; st.textContent = !d ? '' : d < <?= json_encode(today()) ?> ? 'The warranty is over.' : 'Under warranty.'; st.className = 'form-text fw-semibold ' + (d && d < <?= json_encode(today()) ?> ? 'text-danger' : 'text-success'); };
  f.warranty_until.addEventListener('input', state); state();
  f.model.addEventListener('input', () => { f.item_id.value = ''; });   // another product was typed
  warrantyFind(u => {
    f.item_id.value = u.item_id || ''; f.model.value = u.product; f.brand.value = u.brand;
    [['imei', u.serial], ['bill_no', u.bill_no], ['sold_on', u.sold_on], ['warranty_until', u.warranty_until]].forEach(([k, v]) => { f[k].value = v || ''; }); state();
    if (u.cust_name && !f.cust_name.value) { f.cust_name.value = u.cust_name; f.cust_phone.value = u.cust_phone; if (f.customer_id && u.customer_id) { f.customer_id.value = String(u.customer_id); f.customer_id.dispatchEvent(new Event('change', { bubbles: true })); } }
    (f.cust_name.value ? f.service_need : f.cust_name).focus();
  });
})();
</script><?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
