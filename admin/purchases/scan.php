<?php
// Photo-based purchase entry, step 1: take/upload the supplier bill photo.
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();

// A request bigger than post_max_size arrives with empty $_POST, which the CSRF check would
// report as "session expired". Catch it first and say what actually happened.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    flash('The photo is too large to upload. Please try again — this page shrinks photos automatically when JavaScript is enabled.', 'danger');
    redirect('admin/purchases/scan.php');
}

$PAGE_TITLE = 'Purchase from Bill Photo';
$NAV = 'purchases';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/bill_scan.php';
require_once __DIR__ . '/../../includes/party_files.php';   // doc_scan_script()

$problems = bill_scan_setup_problems();
$ocrReady = bill_ocr_configured();
$preSup = (int) get('supplier_id');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$problems) {
    $preSup = (int) post('supplier_id');
    try {
        $stored = bill_store_upload($_FILES['bill_photo'] ?? null);
        $draftId = insert('purchase_bill_drafts', [
            'image_file' => $stored['file'], 'image_sha256' => $stored['sha256'],
            'status' => 'uploaded', 'created_by' => $U['id'],
        ]);
        if ($ocrReady) {
            @set_time_limit(180);
            try {
                $data = bill_extract(bill_image_path($stored['file']), null, (int) $draftId);
                update('purchase_bill_drafts', [
                    'status' => 'extracted',
                    'extracted_json' => json_encode($data, JSON_UNESCAPED_UNICODE),
                    'error' => null,
                ], 'id = :id', ['id' => $draftId]);
            } catch (BillExtractError $ex) {
                update('purchase_bill_drafts', ['status' => 'failed', 'error' => mb_substr($ex->getMessage(), 0, 400)], 'id = :id', ['id' => $draftId]);
            } catch (Throwable $ex) {
                error_log('bill_scan: extraction failed: ' . get_class($ex) . ' ' . $ex->getMessage());
                update('purchase_bill_drafts', ['status' => 'failed', 'error' => 'The bill could not be read because of an unexpected error. Press Retry, or enter it by hand.'], 'id = :id', ['id' => $draftId]);
            }
        } else {
            update('purchase_bill_drafts', ['status' => 'failed', 'error' => 'Automatic bill reading is not set up, so enter the details by hand beside the photo.'], 'id = :id', ['id' => $draftId]);
        }
        redirect('admin/purchases/scan_review.php?id=' . $draftId . ($preSup ? '&supplier_id=' . $preSup : ''));
    } catch (BillUploadError $ex) {
        flash($ex->getMessage(), 'danger');
    }
}

$pending = all("SELECT d.id, d.status, d.created_at, d.extracted_json, u.name uname FROM purchase_bill_drafts d
                LEFT JOIN users u ON u.id = d.created_by
                WHERE d.status IN ('uploaded','extracted','failed') ORDER BY d.id DESC LIMIT 10");
$maxMb = round(bill_effective_max_bytes() / 1048576, 1);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0">New Purchase from Bill Photo</h4>
  <a href="<?= url('admin/purchases/edit.php' . ($preSup ? '?supplier_id=' . $preSup : '')) ?>" class="btn btn-light"><i class="bi bi-keyboard"></i> Enter manually instead</a>
</div>

<?php if ($problems): ?>
<div class="alert alert-warning">
  <strong>Bill photo entry is not ready on this server.</strong>
  <ul class="mb-1"><?php foreach ($problems as $p): ?><li><?= e($p) ?></li><?php endforeach; ?></ul>
  <?php if (can('settings.view')): ?>
  <div class="small">To set up the private photo folder, run on the server:<br>
    <code>sudo mkdir -p <?= e(bill_storage_dir()) ?> &amp;&amp; sudo chown www-data:www-data <?= e(bill_storage_dir()) ?> &amp;&amp; sudo chmod 750 <?= e(bill_storage_dir()) ?></code></div>
  <?php else: ?><div class="small">Please ask the administrator.</div><?php endif; ?>
  <div class="mt-2"><a href="<?= url('admin/purchases/edit.php') ?>">Manual purchase entry</a> works as usual.</div>
</div>
<?php else: ?>

<?php if (!$ocrReady): ?>
<div class="alert alert-info small">Automatic reading is not set up (no Anthropic API key in <code>config/local.php</code>). You can still upload the photo and type the bill beside it.</div>
<?php else: ?>
<div class="alert alert-light border small mb-3"><i class="bi bi-info-circle"></i> The photo is sent to Anthropic's Claude service to read the bill. Nothing is saved to purchases or stock until you check the details and confirm.
  <?php [$aiUsed, $aiLimit] = ai_limit_state(); if ($aiLimit !== null): ?><br><i class="bi bi-stars"></i> AI readings this month: <strong><?= $aiUsed ?> of <?= $aiLimit ?></strong><?php endif; ?></div>
<?php if ($aiWhy = ai_blocked_reason()): ?><div class="alert alert-warning small"><i class="bi bi-pause-circle"></i> <?= e($aiWhy) ?> You can still upload the photo and type the bill beside it.</div><?php endif; ?>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card" id="scanForm"><div class="card-body">
  <?= csrf_field() ?>
  <input type="hidden" name="supplier_id" value="<?= $preSup ?: '' ?>">
  <input type="file" name="bill_photo" id="billPhoto" accept="image/jpeg,image/png,image/webp,application/pdf,.pdf" class="d-none" data-doc>
  <input type="file" id="billCamera" accept="image/*" capture="environment" class="d-none" data-doc>

  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-primary btn-lg" onclick="document.getElementById('billCamera').click()"><i class="bi bi-camera"></i> Take photo</button>
    <button type="button" class="btn btn-outline-primary btn-lg" onclick="document.getElementById('billPhoto').click()"><i class="bi bi-image"></i> Choose image or PDF</button>
  </div>
  <div class="text-muted small mb-3">JPG, PNG or WEBP photo, or the supplier's PDF bill (up to <?= BILL_PDF_MAX_PAGES ?> pages, all pages read). Photos: lay the bill flat, fill the frame, and avoid shadows and glare. One page per photo.</div>

  <div id="preview" class="mb-3 d-none">
    <img id="previewImg" alt="Bill photo preview" class="img-fluid border rounded" style="max-height:420px">
    <div id="previewPdf" class="d-none border rounded p-3 d-inline-flex align-items-center gap-2"><i class="bi bi-file-earmark-pdf fs-2 text-danger"></i><span id="previewPdfName"></span></div>
    <div class="small text-muted mt-1" id="previewInfo"></div>
  </div>
  <div id="scanError" class="alert alert-danger d-none"></div>

  <button class="btn btn-success" id="scanSubmit" disabled><i class="bi bi-magic"></i> <?= $ocrReady ? 'Read bill' : 'Upload photo' ?></button>
  <span id="scanBusy" class="ms-2 text-muted d-none"><span class="spinner-border spinner-border-sm"></span> Uploading<?= $ocrReady ? ' and reading the bill — this can take up to a minute' : '' ?>…</span>
</div></form>
<?php endif; ?>

<?php if ($pending): ?>
<div class="card mt-3"><div class="card-body">
  <h6>Unfinished bill photos</h6>
  <table class="table table-sm mb-0">
    <?php foreach ($pending as $p): $pd = $p['extracted_json'] ? json_decode($p['extracted_json'], true) : null; ?>
    <tr>
      <td><?= date('d-M-Y h:i A', strtotime($p['created_at'])) ?></td>
      <td><?= e($pd['supplier']['name'] ?? '—') ?> <?= !empty($pd['bill_no']) ? '· ' . e($pd['bill_no']) : '' ?></td>
      <td><?= e($p['uname'] ?? '') ?></td>
      <td><span class="badge bg-<?= $p['status'] === 'extracted' ? 'info' : 'secondary' ?>"><?= $p['status'] === 'extracted' ? 'ready to review' : 'needs manual entry' ?></span></td>
      <td class="text-end"><a href="<?= url('admin/purchases/scan_review.php?id=' . $p['id']) ?>">Continue →</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div></div>
<?php endif; ?>

<?= doc_scan_script() ?>
<script>
(() => {
  const form = document.getElementById('scanForm');
  if (!form) return;
  const real = document.getElementById('billPhoto'), cam = document.getElementById('billCamera');
  const btn = document.getElementById('scanSubmit'), err = document.getElementById('scanError');
  const MAX_BYTES = <?= (int) bill_effective_max_bytes() ?>, MAX_SIDE = 2000;
  const showErr = m => { err.textContent = m; err.classList.toggle('d-none', !m); };
  const isPdf = f => f.type === 'application/pdf' || /\.pdf$/i.test(f.name || '');

  // Shrink large photos in the browser so they fit the server's upload limit.
  async function shrink(file) {
    if (isPdf(file)) return file;   // the server turns a PDF into a picture itself
    try {
      const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
      const scale = Math.min(1, MAX_SIDE / Math.max(bmp.width, bmp.height));
      if (scale === 1 && file.size <= MAX_BYTES && /^image\/(jpeg|png|webp)$/.test(file.type)) return file;
      const c = document.createElement('canvas');
      c.width = Math.round(bmp.width * scale); c.height = Math.round(bmp.height * scale);
      c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      const blob = await new Promise(r => c.toBlob(r, 'image/jpeg', 0.85));
      return blob ? new File([blob], 'bill.jpg', { type: 'image/jpeg' }) : file;
    } catch (e) { return file; }   // browser cannot decode (e.g. HEIC): let the server decide
  }
  async function take(file) {
    showErr('');
    if (!file) return;
    const f = await shrink(file);
    if (f.size > MAX_BYTES) { showErr(isPdf(f) ? 'This PDF is too large (' + (f.size / 1048576).toFixed(1) + ' MB, limit <?= $maxMb ?> MB).' : 'This photo is too large (' + (f.size / 1048576).toFixed(1) + ' MB, limit <?= $maxMb ?> MB). Retake it at a lower resolution.'); btn.disabled = true; return; }
    const dt = new DataTransfer(); dt.items.add(f); real.files = dt.files;
    const pdf = isPdf(f), img = document.getElementById('previewImg'), pbox = document.getElementById('previewPdf');
    img.classList.toggle('d-none', pdf); pbox.classList.toggle('d-none', !pdf);
    if (pdf) document.getElementById('previewPdfName').textContent = f.name || 'bill.pdf';
    else img.src = URL.createObjectURL(f);
    document.getElementById('previewInfo').textContent = (f.size / 1024).toFixed(0) + ' KB';
    document.getElementById('preview').classList.remove('d-none');
    btn.disabled = false;
  }
  real.addEventListener('change', () => { if (real.files[0] && !real.dataset.busy) { real.dataset.busy = 1; take(real.files[0]).finally(() => delete real.dataset.busy); } });
  cam.addEventListener('change', () => take(cam.files[0]));
  form.addEventListener('submit', () => { btn.disabled = true; document.getElementById('scanBusy').classList.remove('d-none'); });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
