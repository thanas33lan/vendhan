<?php
/**
 * Photos with one payment (signed receipt, G-Pay / bank screenshot …): see them, add more, remove.
 *   ?kind=customer|supplier&id=<payment id>            the page
 *   ?kind=…&id=…&photo=<payment_files id>[&thumb=1]    one photo (JPEG) — only for logins that may see that customer / supplier
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/payment_files.php';
$U = require_login();

$kind = get('kind') === 'supplier' ? 'supplier' : 'customer';
$id = (int) get('id');
$p = payment_files_ready() ? payment_files_payment($kind, $id) : null;
if (!$p) error_page(404, 'Payment not found', 'It may have been deleted.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
if (!payment_files_can_view($kind)) need($kind === 'supplier' ? 'suppliers.view' : 'customers.view');
party_guard($kind, (int) $p['party_id']);

if (get('photo')) {
    $data = scalar("SELECT data FROM payment_files WHERE id = ? AND kind = ? AND payment_id = ?", [(int) get('photo'), $kind, $id]);
    if (!$data) error_page(404, 'Photo not found', 'It may have been removed.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
    $data = bill_file_jpeg_bytes((string) $data, (bool) get('thumb'));
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($data));
    header('Content-Disposition: inline; filename="payment-' . $id . '-' . (int) get('photo') . '.jpg"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    exit($data);
}

$self = 'admin/party/payment_photos.php?kind=' . $kind . '&id=' . $id;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    if (post('action') === 'add') {
        if (!payment_files_can_add($kind)) need($kind === 'supplier' ? 'suppliers.pay' : 'payments.receive');
        [$n, $bad] = payment_files_save_upload($kind, $id, 'pay_photos', (int) $U['id']);
        if ($n) flash($n . ' photo' . ($n > 1 ? 's' : '') . ' added to the payment.');
        foreach ($bad as $b) flash(e($b), 'warning');
        if (!$n && !$bad) flash('Choose a photo first.', 'warning');
    } elseif (post('action') === 'del') {
        if (!payment_files_can_delete()) need('payments.delete');
        if (payment_file_delete($kind, $id, (int) post('file_id'))) flash('Photo removed.');
    }
    redirect($self);
}

$PAGE_TITLE = 'Payment photos';
$NAV = $kind === 'supplier' ? 'suppliers' : 'customers';
require_once __DIR__ . '/../../includes/header.php';
$name = (string) scalar("SELECT name FROM " . ($kind === 'supplier' ? 'suppliers' : 'customers') . " WHERE id = ?", [$p['party_id']]);
$amt = (float) $p['amount'];
$what = $kind === 'supplier' ? ($amt < 0 ? 'Received from supplier' : 'Paid to supplier') : ($amt < 0 ? 'Paid to customer' : 'Received from customer');
$files = payment_files($kind, $id);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-images"></i> Payment photos</h4>
  <a class="btn btn-outline-secondary" href="<?= url('admin/' . $kind . 's/view.php?id=' . (int) $p['party_id']) ?>"><i class="bi bi-arrow-left"></i> <?= e($name) ?></a>
</div>
<div class="card"><div class="card-body">
  <div class="mb-3"><span class="fs-5 fw-bold"><?= inr(abs($amt)) ?></span> · <span><?= $what ?></span> · <?= e($p['mode']) ?> · <?= date('d-M-Y', strtotime($p['paid_on'])) ?>
    <?php if ($p['note']): ?><div class="small text-muted"><?= e($p['note']) ?></div><?php endif; ?></div>
  <?php if ($files): ?><div class="d-flex flex-wrap gap-3 mb-3">
    <?php foreach ($files as $f): $src = url($self . '&photo=' . $f['id']); ?>
    <div class="text-center">
      <a href="<?= e($src) ?>" target="_blank" title="Open in full size"><img src="<?= e($src) ?>&amp;thumb=1" alt="Payment photo" loading="lazy" style="height:220px;max-width:100%;object-fit:contain;border-radius:8px;border:1px solid #8885"></a>
      <div class="small text-muted mt-1"><?= date('d-M-Y h:i A', strtotime($f['created_at'])) ?>
        <?php if (payment_files_can_delete()): ?><form method="post" class="d-inline" onsubmit="return confirm('Remove this photo?')"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="file_id" value="<?= (int) $f['id'] ?>"><button class="btn btn-link btn-sm p-0 ms-1 text-danger" title="Remove"><i class="bi bi-trash3"></i></button></form><?php endif; ?></div>
    </div>
    <?php endforeach; ?></div>
  <?php else: ?><p class="text-muted">No photos yet.</p><?php endif; ?>
  <?php if (payment_files_can_add($kind) && count($files) < PAYMENT_FILES_MAX): ?>
  <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <?= payment_files_input_html() ?><button class="btn btn-sm btn-primary"><i class="bi bi-upload"></i> Save photos</button></form>
  <?php endif; ?>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
