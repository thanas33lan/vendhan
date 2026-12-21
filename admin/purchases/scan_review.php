<?php
// Photo-based purchase entry, step 2: review / correct the extracted bill, then confirm.
$PAGE_TITLE = 'Review Bill Photo';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/bill_scan.php';
require_once __DIR__ . '/../../includes/party_files.php';
require_once __DIR__ . '/../../includes/payment_files.php';   // payment receipt / G-Pay screenshot with what is paid now

$id = (int) get('id');
$draft = load_bill_draft($id);
if (!$draft) { flash('Bill photo not found.', 'danger'); redirect('admin/purchases/scan.php'); }
if ($draft['status'] === 'saved') { flash('This bill is already saved.'); redirect('admin/purchases/view.php?id=' . $draft['purchase_id']); }
if ($draft['status'] === 'discarded') { flash('That bill photo was discarded.', 'warning'); redirect('admin/purchases/scan.php'); }

$data = $draft['data'];
$check = null;
$f = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = post('action');
    if ($act === 'retry') {
        if (!bill_ocr_configured()) {
            flash('Automatic reading is not set up. Enter the details by hand.', 'warning');
        } elseif ($path = bill_image_path($draft['image_file'])) {
            @set_time_limit(180);
            try {
                $new = bill_extract($path, null, $id);
                update('purchase_bill_drafts', ['status' => 'extracted', 'extracted_json' => json_encode($new, JSON_UNESCAPED_UNICODE), 'error' => null], 'id = :id', ['id' => $id]);
                flash('Bill read again. Please check the details.');
            } catch (BillExtractError $ex) {
                update('purchase_bill_drafts', ['status' => 'failed', 'error' => mb_substr($ex->getMessage(), 0, 400)], 'id = :id', ['id' => $id]);
                flash($ex->getMessage(), 'danger');
            } catch (Throwable $ex) {
                error_log('bill_scan: retry failed: ' . get_class($ex) . ' ' . $ex->getMessage());
                flash('The bill could not be read because of an unexpected error. Enter it by hand, or try again later.', 'danger');
            }
        } else {
            flash('The stored photo is missing. Please upload it again.', 'danger');
        }
        redirect('admin/purchases/scan_review.php?id=' . $id);
    } elseif ($act === 'discard') {
        update('purchase_bill_drafts', ['status' => 'discarded'], 'id = :id AND status <> :s', ['id' => $id, 's' => 'saved']);
        bill_delete_files($draft['image_file']);
        flash('Bill photo discarded. Nothing was saved.');
        redirect('admin/purchases/scan.php');
    } elseif ($act === 'save') {
        $f = bill_review_form_from_post($_POST);
        try {
            $purchaseId = bill_review_save($id, $f, (int) $U['id']);
            flash('Purchase recorded from the bill photo. Stock updated.');
            payment_files_from_purchase((int) $purchaseId, (int) $U['id']);
            redirect('admin/purchases/view.php?id=' . $purchaseId);
        } catch (BillReviewError $ex) {
            $check = bill_review_check($f, $draft);   // for showing discrepancies / duplicates again
            $check['errors'] = $ex->errors;
        } catch (Throwable $ex) {
            error_log('bill_scan: save failed: ' . get_class($ex) . ' ' . $ex->getMessage());
            $check = bill_review_check($f, $draft);
            $check['errors'] = ['The purchase could not be saved: ' . $ex->getMessage() . ' Nothing was changed.'];
        }
    }
}

$f ??= bill_review_form_from_draft($draft, (int) get('supplier_id'));
if ($check === null) {
    // Show discrepancies / duplicates straight away, without nagging about the confirmation boxes yet.
    $check = bill_review_check($f + [], $draft);
    $check['errors'] = [];
}
$conf = $data['confidence'] ?? ['supplier' => 'low', 'bill_no' => 'low', 'bill_date' => 'low', 'totals' => 'low'];
$supMatch = match_supplier($data['supplier'] ?? ['name' => null, 'gstin' => null, 'phone' => null]);
$supIds = array_column($supMatch['candidates'], 'id');
$suppliers = all("SELECT id, name, gstin FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name");   // recently active first
$snItems = serials_ready() ? array_map('intval', array_column(all("SELECT id FROM items WHERE has_serial = 1"), 'id')) : [];   // battery …: ask the serial numbers

// Field state: '' fine, 'check' uncertain, 'missing' empty
$state = function (string $key) use ($f, $conf, $data): string {
    $v = $f[$key] ?? null;
    if ($v === null || $v === '') return 'missing';
    if (!$data) return '';
    $c = ['bill_no' => 'bill_no', 'bill_date' => 'bill_date', 'bill_total' => 'totals', 'bill_subtotal' => 'totals', 'bill_gst' => 'totals'][$key] ?? null;
    return $c && ($conf[$c] ?? 'low') !== 'high' ? 'check' : '';
};
$cls = fn(string $s) => $s === 'missing' ? 'field-missing' : ($s === 'check' ? 'field-check' : '');
$hint = fn(string $s) => $s === 'missing' ? '<div class="field-hint text-danger">Not found on the photo — please enter</div>'
    : ($s === 'check' ? '<div class="field-hint text-warning-emphasis">Unclear on the photo — please check</div>' : '');

// Focused questions for the person reviewing
$questions = $data['questions'] ?? [];
if ($f['supplier_choice'] === '') {
    $questions[] = $supMatch['candidates']
        ? 'Which supplier is this? The bill matches more than one possibility, or only weakly — choose below.'
        : 'This supplier was not found in your supplier list. Choose an existing supplier or create a new one.';
}
$unmatched = 0;
foreach ($f['lines'] as $l) if ($l['match'] === '' && ($l['pn'] !== '' || $l['name'] !== '')) $unmatched++;
if ($unmatched) $questions[] = $unmatched . ' line(s) need you to choose the stock item, or confirm creating a new item.';
$ctx = ['supplier_name' => (string) ($data['supplier']['name'] ?? '')];
$lineMatch = []; $warnLines = 0;
foreach ($f['lines'] as $i => $l) {
    $lineMatch[$i] = !empty($l['memo']) ? ['candidates' => [], 'selected' => null]   // remembered for this supplier: shown as the chosen item
        : (($l['pn'] !== '' || $l['name'] !== '') ? match_item($l, null, $ctx) : ['candidates' => [], 'selected' => null]);
    $chosen = ctype_digit((string) $l['match']) ? one("SELECT purchase_price, sale_price, mrp, hsn_code FROM items WHERE id = ?", [(int) $l['match']]) : null;
    if (bill_line_warnings($l, $chosen)) $warnLines++;
}
if ($warnLines) $questions[] = $warnLines . ' line(s) have a price or HSN warning (shown under the item). Check them before saving.';
$gstinWarn = bill_gstin_warnings($data, ctype_digit((string) $f['supplier_choice']) ? (int) $f['supplier_choice'] : null);
$flagged = count(array_filter($f['lines'], fn($l) => !empty($l['flags'])));
if ($flagged) $questions[] = $flagged . ' line(s) have unclear values (highlighted). Check them against the photo.';
?>
<style>
.field-check { border-color: #f0ad4e !important; background: #fff8e6 !important; }
.field-missing { border-color: #dc3545 !important; background: #fff0f0 !important; }
.field-hint { font-size: .78rem; }
.bill-photo { position: sticky; top: 80px; }
.bill-photo img { max-height: calc(100vh - 140px); object-fit: contain; cursor: zoom-in; }
.line-table td { vertical-align: top; }
.line-table tr.flagged > td:first-child { border-left: 3px solid #f0ad4e; }
.line-table tr.unmatched > td:first-child { border-left: 3px solid #dc3545; }
.match-why { font-size: .75rem; }
.line-warn { font-size: .75rem; }
/* totals always fit their column: fixed columns, inputs may shrink (a bare input is ~20 characters wide) */
#totals { table-layout: fixed; width: 100%; }
#totals td, #totals th { white-space: normal; overflow-wrap: anywhere; }
#totals .form-control { min-width: 0; width: 100%; }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">Review Bill Photo <span class="text-muted fs-6">· draft #<?= $id ?></span></h4>
  <div class="d-flex gap-2">
    <a href="<?= url('admin/purchases/scan.php') ?>" class="btn btn-light">← Upload another</a>
    <form method="post" class="d-inline" onsubmit="return confirm('Discard this bill photo? Nothing will be saved.')">
      <?= csrf_field() ?><input type="hidden" name="action" value="discard">
      <button class="btn btn-outline-danger"><i class="bi bi-trash"></i> Discard</button>
    </form>
  </div>
</div>

<?php if ($draft['status'] === 'failed' || ($data && !$data['readable'])): ?>
<div class="alert alert-warning d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div><strong>The bill could not be read automatically.</strong>
    <?= e($draft['error'] ?: ($data['problem'] ?? 'The photo was not clear enough.')) ?>
    You can retry, retake the photo, or type the details below while looking at the photo.</div>
  <div class="d-flex gap-2">
    <?php if (bill_ocr_configured()): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><button class="btn btn-sm btn-warning"><i class="bi bi-arrow-repeat"></i> Retry reading</button></form>
    <?php endif; ?>
    <a href="<?= url('admin/purchases/scan.php') ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-camera"></i> Retake photo</a>
  </div>
</div>
<?php endif; ?>

<?php foreach ($gstinWarn as $gw): ?>
<div class="alert alert-danger py-2"><i class="bi bi-exclamation-octagon"></i> <?= e($gw) ?></div>
<?php endforeach; ?>

<?php if ($check['errors']): ?>
<div class="alert alert-danger"><strong>Not saved yet.</strong> Please fix:
  <ul class="mb-0"><?php foreach ($check['errors'] as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<?php if ($questions || !empty($data['notes'])): ?>
<div class="alert alert-info">
  <strong><i class="bi bi-question-circle"></i> Please check:</strong>
  <ul class="mb-0">
    <?php foreach ($questions as $qq): ?><li><?= e($qq) ?></li><?php endforeach; ?>
    <?php foreach ($data['notes'] ?? [] as $n): ?><li class="text-muted">Note from the bill reader: <?= e($n) ?></li><?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-5">
    <div class="card bill-photo"><div class="card-body p-2 text-center">
      <a href="<?= url('admin/purchases/bill_image.php?id=' . $id) ?>" target="_blank" rel="noopener" title="Open full size">
        <img src="<?= url('admin/purchases/bill_image.php?id=' . $id) ?>" alt="Supplier bill photo" class="img-fluid border rounded">
      </a>
      <div class="small text-muted mt-1">Tap the photo to open it full size.<?php if (bill_pdf_path($draft['image_file'])): ?>
        · <a href="<?= url('admin/purchases/bill_image.php?pdf=1&id=' . $id) ?>" target="_blank" rel="noopener"><i class="bi bi-file-earmark-pdf"></i> Open the PDF</a><?php endif; ?></div>
    </div></div>
  </div>

  <div class="col-lg-7">
  <form method="post" class="card" id="reviewForm" enctype="multipart/form-data"><div class="card-body">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">

    <h6 class="mb-2">Supplier</h6>
    <?php if ($data && ($data['supplier']['name'] || $data['supplier']['gstin'])): ?>
      <div class="small text-muted mb-2">On the bill: <strong><?= e($data['supplier']['name'] ?: '—') ?></strong>
        <?= $data['supplier']['gstin'] ? ' · GSTIN ' . e($data['supplier']['gstin']) : '' ?>
        <?= $data['supplier']['phone'] ? ' · ' . e($data['supplier']['phone']) : '' ?></div>
    <?php endif; ?>
    <?php $dueOf = party_due_options('supplier'); ?>
    <select class="form-select js-search <?= $f['supplier_choice'] === '' ? 'field-missing' : '' ?>" name="supplier_choice" id="supplierChoice" required>
      <option value="">— choose the supplier —</option>
      <?php if ($supMatch['candidates']): ?>
      <optgroup label="Possible matches">
        <?php foreach ($supMatch['candidates'] as $c): ?>
          <option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?> <?= $f['supplier_choice'] === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?> — <?= e($c['why']) ?></option>
        <?php endforeach; ?>
      </optgroup>
      <?php endif; ?>
      <option value="new" <?= $f['supplier_choice'] === 'new' ? 'selected' : '' ?>>+ Create new supplier from this bill</option>
      <optgroup label="All suppliers">
        <?php foreach ($suppliers as $s): if (in_array((int) $s['id'], $supIds, true)) continue; ?>
          <option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $f['supplier_choice'] === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['gstin'] ? ' · ' . e($s['gstin']) : '' ?></option>
        <?php endforeach; ?>
      </optgroup>
    </select>
    <?php if ($f['supplier_choice'] !== '' && $f['supplier_choice'] !== 'new' && $supMatch['selected'] && (string) $supMatch['selected'] === $f['supplier_choice']): ?>
      <div class="small text-success mt-1"><i class="bi bi-check-circle"></i> Matched automatically (<?= e($supMatch['candidates'][0]['why']) ?>). Change it if wrong.</div>
    <?php endif; ?>
    <div id="newSupplier" class="row g-2 mt-1 <?= $f['supplier_choice'] === 'new' ? '' : 'd-none' ?>">
      <div class="col-12 small text-muted">A new supplier will be created only when you save this purchase.</div>
      <div class="col-md-6"><label class="form-label">GSTIN</label>
        <div class="input-group"><input class="form-control" name="ns_gstin" id="nsGstin" value="<?= e($f['new_supplier']['gstin']) ?>" maxlength="15" style="text-transform:uppercase">
          <?php if (can('suppliers.create')): ?><button type="button" class="btn btn-outline-primary" id="nsGstGo"><i class="bi bi-search"></i> Search GST</button><?php endif; ?></div>
        <div class="small mt-1" id="nsGstMsg"></div></div>
      <div class="col-md-6"><label class="form-label">Trade Name</label><input class="form-control" name="ns_name" id="nsName" value="<?= e($f['new_supplier']['name']) ?>"></div>
      <?php if (supplier_legal_ready()): ?>
      <div class="col-md-6"><label class="form-label">Legal Name</label><input class="form-control" name="ns_legal_name" id="nsLegal" value="<?= e($f['new_supplier']['legal_name'] ?? '') ?>" maxlength="200"></div>
      <?php endif; ?>
      <div class="col-md-6"><label class="form-label">Phone</label><input class="form-control" name="ns_phone" value="<?= e($f['new_supplier']['phone']) ?>"></div>
      <div class="col-12"><label class="form-label">Address</label><input class="form-control" name="ns_address" id="nsAddr" value="<?= e($f['new_supplier']['address']) ?>"></div>
    </div>
    <div class="mt-2" id="supCard"></div><!-- the chosen supplier's details (assets/js/supplier-card.js) -->

    <div class="row g-3 mt-1">
      <div class="col-sm-6"><label class="form-label">Supplier Bill No.</label>
        <input class="form-control <?= $cls($state('bill_no')) ?>" name="bill_no" value="<?= e($f['bill_no']) ?>" id="billNo"><?= $hint($state('bill_no')) ?></div>
      <div class="col-sm-6"><label class="form-label required">Bill Date</label>
        <input type="date" class="form-control <?= $cls($state('bill_date')) ?>" name="bill_date" value="<?= e($f['bill_date']) ?>" required><?= $hint($state('bill_date')) ?></div>
    </div>

    <?php if ($check['duplicates']): ?>
    <div class="alert alert-warning mt-3 mb-0">
      <strong><i class="bi bi-exclamation-triangle"></i> Possible duplicate.</strong> This bill may already be entered:
      <ul class="mb-1">
        <?php foreach ($check['duplicates'] as $dp): ?>
        <li><a href="<?= url('admin/purchases/view.php?id=' . $dp['id']) ?>" target="_blank">Purchase #<?= (int) $dp['id'] ?></a>
          <?= $dp['bill_no'] ? '· bill ' . e($dp['bill_no']) : '' ?> <?= $dp['bill_date'] ? '· ' . date('d-M-Y', strtotime($dp['bill_date'])) : '' ?>
          <?= $dp['total'] !== null ? '· ' . inr($dp['total']) : '' ?> <span class="text-muted">(<?= e($dp['reason']) ?>)</span></li>
        <?php endforeach; ?>
      </ul>
      <label class="form-check mb-0"><input type="checkbox" class="form-check-input" name="confirm_duplicate" value="1" <?= $f['confirm_duplicate'] ? 'checked' : '' ?>>
        <span class="form-check-label">This is a different bill — save it anyway.</span></label>
    </div>
    <?php endif; ?>

    <h6 class="mt-4 mb-2">Items</h6>
    <div class="small text-muted mb-2">Rate is per unit <strong>with GST</strong>, before the discount; the small box under it is the rate before GST, as many bills print it — type in either one. Disc is a <strong>%</strong> of qty × rate, or <strong>₹</strong> off the line (switch beside the box). Each line must be matched to a stock item, or set to create a new item.</div>
    <div class="table-responsive">
    <table class="table table-sm line-table" id="lines">
      <thead><tr>
        <th style="min-width:230px">Stock item</th><th style="min-width:120px">Part No.</th><th style="min-width:180px">Description</th>
        <th style="width:70px">Qty</th><th style="width:105px">Rate <small class="text-muted">with GST</small></th><th style="width:125px">Disc</th><th style="width:65px">GST%</th>
        <th style="width:95px">Sell ₹ <small class="text-muted">with GST</small></th><th style="width:85px">MRP ₹</th><th class="num">Amount <small class="text-muted">with GST</small></th><th class="no-sort text-nowrap">Action</th>
      </tr></thead>
      <tbody>
      <?php
      // product facts the price / HSN warnings need (also set by the item search)
      $dataAttrs = fn(array $c) => ' data-pp="' . e((float) ($c['purchase_price'] ?? 0)) . '" data-sale="' . e((float) ($c['sale_price'] ?? 0))
          . '" data-mrp="' . e((float) ($c['mrp'] ?? 0)) . '" data-hsn="' . e((string) ($c['hsn_code'] ?? '')) . '"';
      foreach ($f['lines'] as $li => $l):
          $m = $lineMatch[$li];
          $candIds = array_column($m['candidates'], 'id');
          $extra = ($l['match'] !== '' && $l['match'] !== 'new' && !in_array((int) $l['match'], $candIds, true))
              ? one("SELECT id, part_number, name, purchase_price, sale_price, mrp, hsn_code FROM items WHERE id = ?", [(int) $l['match']]) : null;
          $rowCls = ($l['match'] === '' ? 'unmatched' : '') . (!empty($l['flags']) ? ' flagged' : '');
      ?>
        <tr class="<?= $rowCls ?>">
          <td>
            <select class="form-select form-select-sm match <?= $l['match'] === '' ? 'field-missing' : '' ?>" name="match[]">
              <option value="">— choose item —</option>
              <?php foreach ($m['candidates'] as $c): ?>
                <option value="<?= $c['id'] ?>"<?= $dataAttrs($c) ?> <?= $l['match'] === (string) $c['id'] ? 'selected' : '' ?>><?= e($c['part_number']) ?> — <?= e(mb_strimwidth($c['name'], 0, 40, '…')) ?> (<?= e($c['why']) ?>)</option>
              <?php endforeach; ?>
              <?php if ($extra): ?><option value="<?= $extra['id'] ?>"<?= $dataAttrs($extra) ?> selected><?= e($extra['part_number']) ?> — <?= e($extra['name']) ?></option><?php endif; ?>
              <option value="new" <?= $l['match'] === 'new' ? 'selected' : '' ?>>+ Create new item</option>
            </select>
            <input class="form-control form-control-sm mt-1 find" placeholder="Search other stock item…" autocomplete="off">
            <?php if (!empty($l['memo']) && $l['match'] !== ''): ?><div class="match-why text-success"><i class="bi bi-check-circle"></i> picked last time for this supplier — change it if wrong</div>
            <?php elseif ($m['selected'] && $l['match'] === (string) $m['selected']): ?><div class="match-why text-success"><i class="bi bi-check-circle"></i> matched automatically</div><?php endif; ?>
            <?php if ($l['flags']): ?><div class="match-why text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> <?= e(implode('; ', $l['flags'])) ?></div><?php endif; ?>
            <?php if ($l['note'] !== ''): ?><div class="match-why text-muted"><?= e($l['note']) ?></div><?php endif; ?>
            <div class="line-warn text-danger"></div>
            <input type="hidden" name="flags[]" value="<?= e(implode('|', $l['flags'])) ?>"><input type="hidden" name="lnote[]" value="<?= e($l['note']) ?>"><input type="hidden" name="bname[]" value="<?= e($l['bname'] ?? '') ?>">
          </td>
          <td><input class="form-control form-control-sm pn" name="pn[]" value="<?= e($l['pn']) ?>" placeholder="auto" title="Empty = the product's own code (new products get one automatically)"></td>
          <td><input class="form-control form-control-sm nm" name="name[]" value="<?= e($l['name']) ?>">
            <div class="hsn-line"><span>HSN</span><input class="form-control form-control-sm hsn" name="hsn[]" value="<?= e($l['hsn']) ?>" placeholder="—" maxlength="10"></div>
            <input type="hidden" class="sn" name="serials[]" value="<?= e($l['serials'] ?? '') ?>"><div class="sn-host"></div>
            <input type="hidden" class="hsn-flag" name="has_sn[]" value="<?= e($l['has_sn'] ?? (($l['serials'] ?? '') !== '' ? '1' : '')) ?>"><label class="sn-ask small d-none"><input type="checkbox" class="form-check-input me-1">This product has serial numbers <span class="text-muted">(asked on every bill / purchase)</span></label></td>
          <td><input class="form-control form-control-sm qty num <?= $l['qty'] <= 0 ? 'field-missing' : ($l['flags'] ? 'field-check' : '') ?>" name="qty[]" value="<?= e(rtrim(rtrim(number_format((float) $l['qty'], 2, '.', ''), '0'), '.')) ?>"></td>
          <td><input class="form-control form-control-sm rate num <?= $l['flags'] ? 'field-check' : '' ?>" name="rate[]" value="<?= e(round((float) ($l['grate'] ?? $l['rate']), 4)) ?>"></td>
          <td><div class="input-group input-group-sm flex-nowrap disc-g"><input class="form-control form-control-sm disc num" name="disc[]" value="<?= ($l['disc'] ?? 0) > 0 ? e(rtrim(rtrim(number_format((float) $l['disc'], 2, '.', ''), '0'), '.')) : '' ?>" placeholder="0" inputmode="decimal">
            <select class="form-select form-select-sm dtype" name="disc_type[]" title="% of qty × rate, or ₹ off the line" style="max-width:52px;padding-right:1.2rem"><option value="pct"<?= ($l['disc_type'] ?? 'pct') === 'pct' ? ' selected' : '' ?>>%</option><option value="amt"<?= ($l['disc_type'] ?? 'pct') === 'amt' ? ' selected' : '' ?>>₹</option></select></div></td>
          <td><input class="form-control form-control-sm gst num <?= in_array('GST % missing', $l['flags'], true) ? 'field-missing' : '' ?>" name="gst[]" value="<?= e((float) $l['gst']) ?>"></td>
          <td><input class="form-control form-control-sm sell num" name="sell[]" value="<?= e((float) $l['sell']) ?>"></td>
          <td><input class="form-control form-control-sm mrp num" name="mrp[]" value="<?= e((float) $l['mrp']) ?>"></td>
          <td class="num amt">0.00</td>
          <td><button type="button" class="btn btn-sm btn-outline-danger del" title="Remove line"><i class="bi bi-x"></i></button></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <button type="button" class="btn btn-sm btn-outline-primary" id="addLine"><i class="bi bi-plus"></i> Add line</button>

    <div class="row g-3 mt-2">
      <div class="col-xxl-5">
        <label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"><?= e($f['notes']) ?></textarea>
        <div class="mt-3">
          <table class="table table-sm mb-0">
            <tr><td>Paid now ₹</td><td><input class="form-control form-control-sm num" name="paid_amount" value="<?= e((float) $f['paid_amount']) ?>"></td></tr>
            <tr><td>Pay mode</td><td><select class="form-select form-select-sm" name="pay_mode">
              <?php foreach (['Cash', 'UPI', 'Bank Transfer', 'Cheque'] as $pm): ?><option <?= $f['pay_mode'] === $pm ? 'selected' : '' ?>><?= $pm ?></option><?php endforeach; ?>
            </select></td></tr>
          </table>
          <?= payment_files_input_html() ?>
        </div>
      </div>
      <div class="col-xxl-7">
        <table class="table table-sm" id="totals">
          <colgroup><col><col style="width:28%"><col style="width:36%"></colgroup>
          <thead><tr><th></th><th class="num">Calculated</th><th class="num">On the bill</th></tr></thead>
          <tr><td>Lines before GST (after their discounts)</td><td class="num" id="linesSum">0.00</td><td></td></tr>
          <tr><td>Bill discount</td><td colspan="2"><div class="input-group input-group-sm flex-nowrap">
            <input class="form-control form-control-sm num" name="bill_disc" id="billDisc" value="<?= ($f['bill_disc'] ?? 0) > 0 ? e(rtrim(rtrim(number_format((float) $f['bill_disc'], 2, '.', ''), '0'), '.')) : '' ?>" placeholder="0" inputmode="decimal">
            <select class="form-select form-select-sm" name="bill_disc_type" id="billDiscType" style="max-width:70px"><option value="pct"<?= ($f['bill_disc_type'] ?? 'pct') === 'pct' ? ' selected' : '' ?>>%</option><option value="amt"<?= ($f['bill_disc_type'] ?? 'pct') === 'amt' ? ' selected' : '' ?>>₹</option></select>
            <span class="input-group-text" id="billDiscOff">− 0.00</span></div>
            <div class="form-text">On the whole bill, before the taxable subtotal (spread over the lines' rates when saved).</div></td></tr>
          <tr data-k="sub"><td>Taxable subtotal</td><td class="num calc">0.00</td>
            <td><input class="form-control form-control-sm num billv <?= $cls($state('bill_subtotal')) ?>" name="bill_subtotal" value="<?= e($f['bill_subtotal'] ?? '') ?>"></td></tr>
          <tr data-k="gst"><td>GST</td><td class="num calc">0.00</td>
            <td><input class="form-control form-control-sm num billv <?= $cls($state('bill_gst')) ?>" name="bill_gst" value="<?= e($f['bill_gst'] ?? '') ?>"></td></tr>
          <tr><td>Other / round-off ₹</td><td colspan="2"><input class="form-control form-control-sm num" name="other_charges" id="other" value="<?= e((float) $f['other_charges']) ?>"></td></tr>
          <tr data-k="total" class="fw-bold"><td>Total</td><td class="num calc">0.00</td>
            <td><input class="form-control form-control-sm num billv <?= $cls($state('bill_total')) ?>" name="bill_total" value="<?= e($f['bill_total'] ?? '') ?>"><?= $hint($state('bill_total')) ?></td></tr>
        </table>
        <div id="totalsWarn" class="alert alert-warning py-2 small d-none"></div>
        <label class="form-check" id="confirmTotalsWrap">
          <input type="checkbox" class="form-check-input" name="confirm_totals" value="1" <?= $f['confirm_totals'] ? 'checked' : '' ?>>
          <span class="form-check-label small">I accept the difference between the calculated totals and the bill (or there is no bill total to check against).</span>
        </label>
      </div>
    </div>
    <hr>
    <label class="form-check mb-3">
      <input type="checkbox" class="form-check-input" name="confirm_review" value="1" required>
      <span class="form-check-label">I have checked these details against the bill. Save the purchase and add the stock.</span>
    </label>
    <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Confirm &amp; Save Purchase</button>
    <span class="small text-muted ms-2">Nothing is saved until you press this.</span>
  </div></form>
  </div>
</div>

<template id="rowTpl">
  <tr class="unmatched">
    <td>
      <select class="form-select form-select-sm match field-missing" name="match[]"><option value="">— choose item —</option><option value="new">+ Create new item</option></select>
      <input class="form-control form-control-sm mt-1 find" placeholder="Search stock item…" autocomplete="off">
      <div class="line-warn text-danger"></div>
      <input type="hidden" name="flags[]" value=""><input type="hidden" name="lnote[]" value=""><input type="hidden" name="bname[]" value="">
    </td>
    <td><input class="form-control form-control-sm pn" name="pn[]" placeholder="auto"></td>
    <td><input class="form-control form-control-sm nm" name="name[]">
      <div class="hsn-line"><span>HSN</span><input class="form-control form-control-sm hsn" name="hsn[]" placeholder="—" maxlength="10"></div>
      <input type="hidden" class="sn" name="serials[]"><div class="sn-host"></div>
      <input type="hidden" class="hsn-flag" name="has_sn[]" value=""><label class="sn-ask small d-none"><input type="checkbox" class="form-check-input me-1">This product has serial numbers <span class="text-muted">(asked on every bill / purchase)</span></label></td>
    <td><input class="form-control form-control-sm qty num" name="qty[]" value="1"></td>
    <td><input class="form-control form-control-sm rate num" name="rate[]" value="0"></td>
    <td><div class="input-group input-group-sm flex-nowrap disc-g"><input class="form-control form-control-sm disc num" name="disc[]" value="" placeholder="0" inputmode="decimal">
            <select class="form-select form-select-sm dtype" name="disc_type[]" title="% of qty × rate, or ₹ off the line" style="max-width:52px;padding-right:1.2rem"><option value="pct" selected>%</option><option value="amt">₹</option></select></div></td>
    <td><input class="form-control form-control-sm gst num" name="gst[]" value="18"></td>
    <td><input class="form-control form-control-sm sell num" name="sell[]" value="0"></td>
    <td><input class="form-control form-control-sm mrp num" name="mrp[]" value="0"></td>
    <td class="num amt">0.00</td>
    <td><button type="button" class="btn btn-sm btn-outline-danger del" title="Remove line"><i class="bi bi-x"></i></button></td>
  </tr>
</template>

<script>
(() => {
  const TOL = <?= json_encode(BILL_TOTAL_TOLERANCE) ?>;
  const tbody = document.querySelector('#lines tbody');
  const val = el => parseFloat(String(el.value).replace(/,/g, '')) || 0;
  // line after discount: qty × rate − (Disc % of it, or Disc ₹); net = per unit (what is saved as the purchase rate)
  const lineAmt = tr => { const q = val(tr.querySelector('.qty')), g = q * val(tr.querySelector('.rate')), d = Math.max(0, val(tr.querySelector('.disc')));
    return Math.max(0, g - (tr.querySelector('.dtype').value === 'amt' ? d : g * Math.min(d, 100) / 100)); };
  const netRate = tr => { const q = val(tr.querySelector('.qty')); return q > 0 ? lineAmt(tr) / q : val(tr.querySelector('.rate')); };

  // serial numbers (battery …): a box under the line once it is matched to a product with "Has serial numbers"
  const SN_ITEMS = new Set(<?= json_encode($snItems) ?>);
  function serials(tr) {
    const id = +tr.querySelector('.match').value || 0, host = tr.querySelector('.sn-host'), sn = tr.querySelector('.sn');
    const sel = t => t.querySelector('.match').value;
    // the "has serial numbers" tick: shown once a product is chosen; ticked for products that have them or when the bill lists serials
    const flag = tr.querySelector('.hsn-flag'), ask = tr.querySelector('.sn-ask'), box = ask && ask.querySelector('input');
    if (ask) {
      ask.classList.toggle('d-none', sel(tr) === '');
      if (flag.value === '') flag.value = (SN_ITEMS.has(id) || sn.value.trim() !== '') ? '1' : '';
      box.checked = flag.value === '1';
      box.onchange = () => { flag.value = box.checked ? '1' : '0'; serials(tr); };
    }
    const on = SN_ITEMS.has(id) || sn.value.trim() !== '' || (flag && flag.value === '1') || (window.SN_ALL && sel(tr) !== '');   // serials read from the bill, ticked, products with "Has serial numbers", or every line (Settings)
    if (!window.SerialBox || !on) { host.innerHTML = ''; tr._sn = null; return; }
    const k = id || sel(tr);
    if (tr._snItem === k && tr._sn) return;
    tr._snItem = k;
    tr._sn = SerialBox(host, { mode: 'purchase', itemId: id, value: sn.value, qty: () => val(tr.querySelector('.qty')), onChange: t => { sn.value = t; } });
  }
  // price / HSN warnings against the chosen product (same rules as bill_line_warnings() in includes/bill_scan.php)
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  function warn(tr) {
    const box = tr.querySelector('.line-warn'), o = tr.querySelector('.match').selectedOptions[0];
    const w = [];
    if (o && /^\d+$/.test(o.value) && o.dataset.pp !== undefined) {
      const rate = Math.round(netRate(tr) * 100) / 100, gst = val(tr.querySelector('.gst'));
      const last = +o.dataset.pp || 0, mrp = +o.dataset.mrp || 0, sale = +o.dataset.sale || 0;
      const gf = 1 + gst / 100;
      if (rate > 0 && last > 0) {
        const ch = (rate - last) / last * 100;
        if (Math.abs(ch) >= 10) w.push('Price ' + (ch > 0 ? 'up' : 'down') + ' ' + Math.round(Math.abs(ch)) + '%: last cost ₹' + money(last * gf) + ' → now ₹' + money(rate * gf) + ' (with GST)');
      }
      const cost = rate * (1 + gst / 100);
      if (rate > 0 && mrp > 0 && cost >= mrp * 0.95) w.push('Cost with GST ₹' + money(cost) + ' is ' + (cost > mrp ? 'above' : 'close to') + ' the MRP ₹' + money(mrp) + ' — check the selling price');
      else if (rate > 0 && sale > 0 && rate >= sale) w.push('Cost ₹' + money(cost) + ' is ' + (rate > sale ? 'above' : 'equal to') + ' your selling price ₹' + money(sale * gf) + ' (both with GST)');
      const bh = tr.querySelector('.hsn').value.replace(/\D/g, ''), ih = (o.dataset.hsn || '').replace(/\D/g, '');
      if (bh && ih && !bh.startsWith(ih) && !ih.startsWith(bh)) w.push('HSN on the bill ' + bh + ', product has ' + ih + ' — saving will change the product\'s HSN to ' + bh);
      else if (!bh && ih && ![4, 6, 8].includes(ih.length)) w.push('The product\'s HSN ' + ih + ' looks wrong (' + ih.length + ' digits) — please check it');
    }
    box.innerHTML = w.map(x => '<div><i class="bi bi-exclamation-triangle"></i> ' + esc(x) + '</div>').join('');
  }
  function wire(tr) {
    const sel = tr.querySelector('.match'), gstBox = tr.querySelector('.gst');
    tr._gp = [gstPrice(tr.querySelector('.rate'), gstBox, { both: true }), gstPrice(tr.querySelector('.sell'), gstBox)];   // shown and typed with GST, posted before GST
    sel.addEventListener('change', () => {
      sel.classList.toggle('field-missing', sel.value === '');
      tr.classList.toggle('unmatched', sel.value === '');
      serials(tr);
      warn(tr);
    });
    ['.rate', '.gst', '.hsn', '.disc', '.qty'].forEach(c => tr.querySelector(c).addEventListener('input', () => warn(tr)));
    tr.querySelector('.dtype').addEventListener('change', () => { warn(tr); calc(); });
    warn(tr);
    tr.querySelector('.qty').addEventListener('input', () => tr._sn && tr._sn.refresh());
    if (window.SerialBox) serials(tr); else document.addEventListener('DOMContentLoaded', () => serials(tr));
    attachItemSearch(tr.querySelector('.find'), r => {
      if (+r.has_serial === 1) SN_ITEMS.add(+r.id);
      let opt = [...sel.options].find(o => o.value === String(r.id));
      if (!opt) { opt = new Option(r.part_number + ' — ' + r.name + ' (chosen)', r.id); sel.insertBefore(opt, sel.querySelector('option[value=new]')); }
      Object.assign(opt.dataset, { pp: parseFloat(r.purchase_price) || 0, sale: parseFloat(r.sale_price) || 0, mrp: parseFloat(r.mrp) || 0, hsn: r.hsn_code || '' });
      sel.value = String(r.id); sel.dispatchEvent(new Event('change'));
      tr.querySelector('.find').value = '';
      if (!tr.querySelector('.hsn').value) tr.querySelector('.hsn').value = r.hsn_code || '';
      if (!val(tr.querySelector('.sell'))) tr.querySelector('.sell').value = parseFloat(r.sale_price) || 0;
      if (!val(tr.querySelector('.mrp'))) tr.querySelector('.mrp').value = parseFloat(r.mrp) || 0;
      calc();
    }, { quickAdd: false });   // this screen has its own "new item" choice
    tr.querySelector('.del').addEventListener('click', () => { tr.remove(); calc(); });
  }
  tbody.querySelectorAll('tr').forEach(wire);
  document.getElementById('addLine').addEventListener('click', () => {
    tbody.appendChild(document.getElementById('rowTpl').content.cloneNode(true));
    wire(tbody.lastElementChild); calc();
  });

  function calc() {
    let sub = 0, gst = 0;
    tbody.querySelectorAll('tr').forEach(tr => { const amt = lineAmt(tr); tr._gp.forEach(show => show()); tr.querySelector('.amt').textContent = money(amt * (1 + val(tr.querySelector('.gst')) / 100)); sub += amt; });
    // the bill's discount: a % of the lines, or ₹ — taken off before the taxable subtotal, GST on what is left
    const bd = Math.max(0, val(document.getElementById('billDisc'))), lines = Math.round(sub * 100) / 100;
    const off = Math.round(Math.min(lines, document.getElementById('billDiscType').value === 'amt' ? bd : lines * Math.min(bd, 100) / 100) * 100) / 100;
    const k = lines > 0 ? (lines - off) / lines : 1;
    tbody.querySelectorAll('tr').forEach(tr => { gst += lineAmt(tr) * k * val(tr.querySelector('.gst')) / 100; });
    document.getElementById('linesSum').textContent = money(lines);
    document.getElementById('billDiscOff').textContent = '− ' + money(off);
    sub = Math.round((lines - off) * 100) / 100; gst = Math.round(gst * 100) / 100;
    const calcd = { sub, gst, total: Math.round((sub + gst + val(document.getElementById('other'))) * 100) / 100 };
    const msgs = [];
    document.querySelectorAll('#totals tr[data-k]').forEach(row => {
      const k = row.dataset.k, input = row.querySelector('.billv');
      row.querySelector('.calc').textContent = money(calcd[k]);
      const off = input.value.trim() !== '' && Math.abs(val(input) - calcd[k]) > TOL;
      row.classList.toggle('table-danger', off);
      if (off) msgs.push(row.cells[0].textContent + ': calculated ₹' + money(calcd[k]) + ' vs bill ₹' + money(val(input)));
    });
    const noTotal = document.querySelector('[name=bill_total]').value.trim() === '';
    if (noTotal) msgs.push('No bill total entered, so the total cannot be checked.');
    const w = document.getElementById('totalsWarn');
    w.innerHTML = msgs.length ? '<strong>Totals do not match the bill.</strong> Fix the lines/charges, or tick the box below to accept.<br>' + msgs.map(m => m.replace(/</g, '&lt;')).join('<br>') : '';
    w.classList.toggle('d-none', !msgs.length);
    document.getElementById('confirmTotalsWrap').classList.toggle('d-none', !msgs.length);
  }
  document.getElementById('reviewForm').addEventListener('input', calc);
  document.getElementById('billDiscType').addEventListener('change', calc);
  document.getElementById('supplierChoice').addEventListener('change', e => {
    document.getElementById('newSupplier').classList.toggle('d-none', e.target.value !== 'new');
    [e.target, e.target.tomselect && e.target.tomselect.wrapper].forEach(el => el && el.classList.toggle('field-missing', e.target.value === ''));
  });
  calc();
})();
</script>
<?php require_once __DIR__ . '/../../includes/invoice_pdf.php'; ?>
<script src="<?= url('assets/js/supplier-card.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/supplier-card.js') ?>"></script>
<script>
(() => {
  const API = <?= json_encode(url('admin/api/supplier_card.php')) ?>, GST = <?= json_encode(url('admin/api/gstin.php')) ?>, TOKEN = <?= json_encode(csrf_token()) ?>;
  SupplierCard({select: document.getElementById('supplierChoice'), host: document.getElementById('supCard'), billNo: document.getElementById('billNo'),
    api: API, gstApi: GST, token: TOKEN, states: <?= json_encode(GST_STATES) ?>, canCreate: false, canEdit: <?= json_encode(can('suppliers.edit')) ?>});
  // new supplier from this bill: the GSTIN fills the trade name, legal name and address from the GST records
  const go = document.getElementById('nsGstGo'); if (!go) return;
  const $ = id => document.getElementById(id), msg = $('nsGstMsg');
  const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const fill = (el, v) => { if (el && v) { el.value = v; el.style.background = '#ecfdf3'; } };
  go.addEventListener('click', async () => {
    const g = $('nsGstin').value.toUpperCase().replace(/[^0-9A-Z]/g, '');
    if (g.length !== 15) { msg.innerHTML = '<span class="text-danger">A GSTIN has 15 characters (' + g.length + ' typed).</span>'; return; }
    go.disabled = true; msg.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm"></span> Searching the GST records…</span>';
    const fd = new FormData(); fd.append('_csrf', TOKEN); fd.append('gstin', g);
    let d; try { d = await (await fetch(GST, {method: 'POST', body: fd, credentials: 'same-origin'})).json(); } catch (e) { d = {ok: false, error: 'Search failed. Try again.'}; }
    go.disabled = false; $('nsGstin').value = g;
    const ex = d.existing ? ` <span class="text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> Already saved as <strong>${esc(d.existing.name)}</strong> — choose it in the list above.</span>` : '';
    if (!d.ok) { msg.innerHTML = '<span class="text-danger">' + esc(d.error) + '</span>' + ex; return; }
    fill($('nsName'), d.trade_name); fill($('nsLegal'), d.legal_name); fill($('nsAddr'), d.address);
    msg.innerHTML = '<span class="text-success"><i class="bi bi-check-circle"></i> Filled from GST records</span>'
      + (d.status ? ` <span class="badge ${/^active$/i.test(d.status) ? 'bg-success' : 'bg-danger'}">${esc(d.status)}</span>` : '') + ex;
  });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
