<?php
/** One phone for service or one warranty claim (V075): change its status, send it to the company, tell the customer, photos, label. */
$PAGE_TITLE = 'Details';
$NAV = 'service';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/warranty_ui.php';
need('service.view');
if (!service_on()) { redirect('admin/service/index.php'); }
$id = (int) get('id');
$j = service_job($id, $U);
if (!$j) { flash('Service job not found.', 'danger'); redirect('admin/service/index.php'); }
$kind = $j['kind']; $war = $kind === 'warranty'; $MAY = can('service.manage'); $here = 'admin/service/view.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need('service.manage');
    $act = post('action');
    try {
        if (claim_post($act, $j, $U)) {}
        elseif ($act === 'status') {
            $j = service_set_status($id, (string) post('to'), ['note' => (string) post('note'), 'reason' => (string) post('reason'), 'from' => (string) post('from'), 'user' => (int) $U['id']]);
            $mail = service_notify($id);
            flash('Status: ' . service_status($j['status'], $kind)[0] . '.' . ($mail === true ? ' The customer was told by email.' : ''));
            if (is_string($mail)) flash($mail, 'warning');
        } elseif ($act === 'mail') {
            $mail = service_notify($id, true);
            flash($mail === true ? 'Email sent.' : ($mail ?? 'No email goes with this status.'), $mail === true ? 'success' : 'warning');
        } elseif ($act === 'files') {
            [$n, $bad] = upload_each('files', fn(string $tmp, string $name) => service_file_add($id, $tmp, $name, (int) $U['id']));
            if ($n) flash($n === 1 ? 'File added.' : $n . ' files added.');
            if ($bad) flash('Not added: ' . e(implode(', ', $bad)), 'warning');
        } elseif ($act === 'file_del') { if (service_file_drop($id, (int) post('f'))) flash('Removed.'); }
        elseif ($act === 'delete' && service_can_delete($j, $U)) { service_delete($id); flash(service_w('job', $kind) . ' deleted.'); redirect('admin/service/index.php?kind=' . $kind); }
    } catch (PDOException $e) { throw $e; }
    catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect($here);
}
[$sl, $si, $sc] = service_status($j['status'], $kind);
$claims = claims_of_job($id); $away = array_values(array_filter($claims, fn($c) => !$c['back_on']))[0] ?? null;
$rec = $war ? warranty_unit_of($j['imei'], (int) $j['item_id']) : null;   // what the shop's own records say about the number
$wOver = $war ? warranty_state($j['warranty_until'], substr($j['received_at'] ?: $j['created_at'], 0, 10)) : '';
$events = array_reverse(service_events($id)); $files = service_files($id);
$link = service_track_url($j['track_code'], $kind);
$next = service_next($j['status']);
// the usual next step first, as the main button
$main = ['requested' => 'received', 'received' => 'repairing', 'repairing' => 'ready', 'waiting' => 'repairing', 'back' => 'ready', 'ready' => 'delivered'][$j['status']] ?? '';
$DO = ['received' => $j['status'] === 'requested' ? 'Accept: ' . service_w('your', $kind) . ' received' : 'Received', 'repairing' => service_w('start', $kind), 'waiting' => service_w('wait', $kind), 'ready' => 'Ready for collection', 'delivered' => 'Handed over', 'declined' => 'Decline'];
$mailed = in_array($j['status'], SERVICE_MAILS, true) ? $j['mailed_' . $j['status']] : null;
$row = fn(string $l, $v) => trim((string) $v) === '' ? '' : '<div class="col-sm-6"><div class="small text-muted">' . e(__($l)) . '</div><div class="fw-semibold text-break" data-no-tr>' . e((string) $v) . '</div></div>';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><span class="font-monospace" data-no-tr><?= e(service_code_show($j['track_code'])) ?></span> <span class="badge bg-<?= $sc ?><?= in_array($sc, ['warning', 'info'], true) ? ' text-dark' : '' ?> fs-6"><i class="bi <?= $si ?>"></i> <?= e($sl) ?></span></h4>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-primary" href="<?= url('admin/party/label.php?kind=job&id=' . $id) ?>"><i class="bi bi-upc-scan"></i> Label</a>
    <?php if ($j['cust_phone']): ?><a class="btn btn-outline-success" target="_blank" rel="noopener" href="<?= e(wa_link($j['cust_phone'], service_wa_text($j))) ?>"><i class="bi bi-whatsapp"></i> WhatsApp</a><?php endif; ?>
    <?php if ($MAY): ?><a class="btn btn-outline-primary" href="<?= url('admin/service/edit.php?id=' . $id) ?>"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <?php if (service_can_delete($j, $U)): ?><form method="post" onsubmit="return confirm('Delete this job with its photos? This cannot be undone.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-outline-danger"><i class="bi bi-trash3"></i> Delete</button></form><?php endif; ?>
  </div>
</div>
<div class="row g-3">
  <div class="col-lg-7">
    <?php if ($MAY): ?><div class="card mb-3"><div class="card-body">
      <h6 class="fw-bold mb-3">Change status</h6>
      <form method="post" id="svcSt"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="from" value="<?= e($j['status']) ?>">
        <div class="d-flex flex-wrap gap-2 mb-3">
          <?php foreach ($next as $s): ?><input type="radio" class="btn-check" name="to" id="to_<?= $s ?>" value="<?= $s ?>" required <?= $s === $main ? 'checked' : '' ?>><label class="btn btn-sm btn-outline-<?= $s === 'declined' ? 'danger' : 'primary' ?>" for="to_<?= $s ?>"><i class="bi <?= service_status($s, $kind)[1] ?>"></i> <?= e($DO[$s]) ?></label><?php endforeach; ?>
        </div>
        <div class="mb-3" id="svcWhy" hidden><label class="form-label" for="svcReason">Reason</label><select class="form-select" name="reason" id="svcReason"><option value="">Choose a reason</option><?php foreach (service_reasons($kind) as $k => $t): ?><option value="<?= $k ?>"><?= e($t) ?></option><?php endforeach; ?></select></div>
        <label class="form-label" for="svcNote"><span id="svcNoteL">Note for the customer (optional)</span></label>
        <textarea class="form-control" name="note" id="svcNote" rows="2" maxlength="500"></textarea>
        <div class="form-text mb-3"><i class="bi bi-eye"></i> The customer sees it on the tracking page. <span id="svcMailNote"></span></div>
        <button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save status</button>
      </form>
    </div></div><?php endif; ?>
    <?php if ($claims || ($MAY && in_array($j['status'], ['received', 'repairing', 'waiting', 'back'], true))): ?><div class="card mb-3"><div class="card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h6 class="fw-bold mb-0"><i class="bi bi-truck"></i> Company / distributor</h6>
        <?php if ($MAY && $away): ?><button type="button" class="btn btn-sm btn-primary" data-ua-open="#clBack"><i class="bi bi-box-arrow-in-down"></i> It came back</button>
        <?php elseif ($MAY && in_array($j['status'], ['received', 'repairing', 'waiting', 'back'], true)): ?><button type="button" class="btn btn-sm btn-outline-primary" data-ua-open="#clSend"><i class="bi bi-truck"></i> Send to the company</button><?php endif; ?></div>
      <?php if (!$claims): ?><p class="small text-muted mb-0">Not sent. When you give it to the company or the distributor, note it here: the serial number, the date, and later what came back.</p><?php endif; ?>
      <?php foreach ($claims as $n => $c): ?><div class="<?= $n ? 'border-top pt-3 mt-3' : 'pt-1' ?> d-flex flex-wrap justify-content-between gap-3">
        <div><strong data-no-tr><?= e($c['company']) ?></strong><div class="small text-muted" data-no-tr><?= e($c['claim_no']) ?> · <?= date('d-M-Y', strtotime($c['sent_on'])) ?><?= $c['by_name'] ? ' · ' . e($c['by_name']) : '' ?></div>
          <?php foreach (['Serial number given' => $c['serial_out'], 'Complaint number' => $c['ref_no'], 'Sent by' => $c['courier'], 'Note' => $c['note_out']] as $l => $t) if ($t) echo '<div class="small"><span class="text-muted">' . e(__($l)) . ':</span> <span data-no-tr>' . e($t) . '</span></div>'; ?></div>
        <div class="text-end"><?= claim_result_html($c) ?>
          <?php if ($MAY && ($c['back_on'] ? $n === 0 : true)): ?><form method="post" onsubmit="return confirm(<?= $c['back_on'] ? "'Mark it as still at the company? What came back is removed.'" : "'It was never sent? The entry is removed.'" ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $c['back_on'] ? 'claim_undo' : 'claim_off' ?>"><input type="hidden" name="claim" value="<?= $c['id'] ?>"><button class="btn btn-sm btn-link p-0"><?= $c['back_on'] ? 'Correct this' : 'Was not sent' ?></button></form><?php endif; ?></div>
      </div><?php endforeach; ?>
    </div></div><?php endif; ?>
    <div class="card mb-3"><div class="card-body"><div class="row g-3">
      <div class="col-sm-6"><div class="small text-muted">Customer</div><div class="fw-semibold" data-no-tr><?php if ($j['customer_id'] && can('customers.view') && party_allowed('customer', (int) $j['customer_id'])): ?><a href="<?= url('admin/customers/view.php?id=' . (int) $j['customer_id']) ?>"><?= e($j['cust_name']) ?></a><?php else: ?><?= e($j['cust_name']) ?><?php endif; ?></div>
        <div class="small" data-no-tr><a href="tel:<?= e($j['cust_phone']) ?>"><?= e($j['cust_phone']) ?></a><?= $j['cust_email'] ? '<br>' . e($j['cust_email']) : '' ?></div></div>
      <?= $row(service_w('thing', $kind), service_device($j)) . $row(service_w('serial', $kind), $j['imei']) . $row(service_w('need', $kind), $j['service_need']) . $row('Bill number', $j['bill_no']) . $row('Date of purchase', $j['sold_on'] ? date('d-m-Y', strtotime($j['sold_on'])) : '') . $row('Came with it', $j['accessories'])
        . $row($war ? 'Charges' : 'Estimated cost', (float) $j['estimate'] > 0 ? inr($j['estimate']) : '') . $row('Expected date', $j['promised_on'] ? date('d-M-Y', strtotime($j['promised_on'])) : '') . $row(service_w('number', $kind), $j['job_no'] . ($j['source'] === 'web' ? ' · website request' : '')) ?>
      <?php if ($war): ?><div class="col-12"><div class="alert alert-<?= ['over' => 'danger', 'in' => 'success'][$wOver] ?? 'warning' ?> mb-0"><i class="bi bi-shield-<?= $wOver === 'in' ? 'check' : 'exclamation' ?>"></i> <strong><?= $wOver === '' ? 'Warranty not known' : ($wOver === 'over' ? 'Warranty was over on ' : 'Under warranty until ') . date('d-M-Y', strtotime($j['warranty_until'])) ?></strong>
        <?php if ($rec): ?><div class="small" data-no-tr>Your records: <?= e($rec['text']) ?><?= $rec['invoice_id'] ? ' <a href="' . url('admin/invoices/view.php?id=' . $rec['invoice_id']) . '">Open the bill</a>' : '' ?></div>
        <?php elseif ($j['imei']): ?><div class="small">This serial number is not in your records. Check the bill.</div><?php endif; ?>
        <?= $wOver === '' && $MAY ? '<div class="small">Enter the date with Edit, or set the warranty months of the product.</div>' : '' ?></div></div><?php endif; ?>
      <?php if ($j['comments']): ?><div class="col-12"><div class="small text-muted">Problem in the customer's words</div><div class="text-break" data-no-tr><?= nl2br(e($j['comments'])) ?></div></div><?php endif; ?>
      <?php if ($j['staff_note']): ?><div class="col-12"><div class="small text-muted"><i class="bi bi-lock"></i> Private note</div><div class="text-break" data-no-tr><?= nl2br(e($j['staff_note'])) ?></div></div><?php endif; ?>
      <?php if ($j['status'] === 'declined'): [$r, $own] = service_reason($j); ?><div class="col-12"><div class="alert alert-danger mb-0"><strong><?= e($r) ?></strong><?= $own !== '' ? '<br>' . e($own) : '' ?></div></div><?php endif; ?>
    </div></div></div>
    <div class="card"><div class="card-body"><h6 class="fw-bold mb-3">Photos and video</h6>
      <div class="d-flex flex-wrap gap-3 align-items-start">
      <?php foreach ($files as $f): $src = url('admin/service/file.php?id=' . $id . '&f=' . $f['id']); ?>
        <div><?php if ($f['kind'] === 'video'): ?><video src="<?= e($src) ?>" controls preload="metadata" class="rounded border" style="max-width:300px;max-height:220px"></video>
          <?php else: ?><a href="<?= e($src) ?>" target="_blank"><img src="<?= e($src . '&t=1') ?>" alt="Photo" class="rounded border" style="height:120px;max-width:200px;object-fit:cover"></a><?php endif; ?>
          <?php if ($MAY): ?><form method="post" class="mt-1" onsubmit="return confirm('Remove this file?')"><?= csrf_field() ?><input type="hidden" name="action" value="file_del"><input type="hidden" name="f" value="<?= $f['id'] ?>"><button class="btn btn-sm btn-link text-danger p-0">Remove</button></form><?php endif; ?></div>
      <?php endforeach; ?>
      <?php if (!$files): ?><p class="text-muted small mb-0">No photos yet.</p><?php endif; ?></div>
      <?php if ($MAY): ?><form method="post" enctype="multipart/form-data" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="files"><label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-camera"></i> Add photo or video<input type="file" name="files[]" multiple hidden accept="image/*,video/mp4,video/quicktime,video/3gpp,video/webm" onchange="this.form.submit()"></label>
        <span class="small text-muted ms-2">Video up to <?= service_video_max() >> 20 ?> MB. Only your staff sees them.</span></form><?php endif; ?>
    </div></div>
  </div>
  <div class="col-lg-5">
    <div class="card mb-3"><div class="card-body"><h6 class="fw-bold mb-3">What the customer has</h6>
      <div class="input-group mb-2"><input class="form-control" readonly value="<?= e($link) ?>" data-no-tr onclick="this.select()" aria-label="Tracking link"><a class="btn btn-outline-primary" href="<?= e($link) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open</a></div>
      <?php if (!$j['cust_email']): ?><p class="small text-warning-emphasis mb-0">No email address: share the tracking code on WhatsApp.</p>
      <?php elseif (in_array($j['status'], SERVICE_MAILS, true)): ?><div class="d-flex flex-wrap align-items-center gap-2"><span class="small <?= $mailed ? 'text-success' : 'text-warning-emphasis' ?>"><i class="bi bi-envelope<?= $mailed ? '-check' : '' ?>"></i> <?= $mailed ? 'Email sent ' . date('d-M h:i a', strtotime($mailed)) : 'The email for this status was not sent' ?></span>
        <?php if ($MAY): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mail"><button class="btn btn-sm btn-outline-primary"><?= $mailed ? 'Send again' : 'Send now' ?></button></form><?php endif; ?></div>
      <?php else: ?><p class="small text-muted mb-0">Emails go when it is received, ready or declined. This status shows on the tracking page.</p><?php endif; ?>
    </div></div>
    <div class="card"><div class="card-body"><h6 class="fw-bold mb-3">History</h6><ul class="list-unstyled mb-0">
      <?php foreach ($events as $ev): [$el, $ei, $ec] = service_status($ev['status'], $kind); ?><li class="d-flex gap-3 mb-3"><span class="badge rounded-circle bg-<?= $ec ?><?= in_array($ec, ['warning', 'info'], true) ? ' text-dark' : '' ?> d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:34px;height:34px"><i class="bi <?= $ei ?>"></i></span>
        <span><strong><?= e($el) ?></strong><span class="d-block small text-muted"><?= date('d-M-Y h:i a', strtotime($ev['created_at'])) ?><?= $ev['by_name'] ? ' · <span data-no-tr>' . e($ev['by_name']) . '</span>' : '' ?></span><?= $ev['note'] ? '<span class="d-block" data-no-tr>' . e($ev['note']) . '</span>' : '' ?></span></li><?php endforeach; ?>
    </ul></div></div>
  </div>
</div>
<?php if ($MAY && $away) echo ua_modal('clBack', 'What came back?', claim_back_form($away)) . claim_back_js();
elseif ($MAY) echo ua_modal('clSend', 'Send to the company', '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="claim_send"><p class="mb-3"><strong data-no-tr>' . e(service_device($j)) . '</strong></p>'
    . '<div class="mb-3"><label class="form-label">Serial number given</label><input class="form-control" name="serial" maxlength="80" value="' . e((string) $j['imei']) . '"></div>' . claim_send_fields((int) ($rec['supplier_id'] ?? 0))
    . '<p class="small text-muted mt-3 mb-0">The customer sees "Sent to the company" on the tracking page, not the name of the supplier.</p><button class="btn btn-primary mt-3"><i class="bi bi-truck"></i> Save as sent</button></form>'); ?>
<script>
(function () {
  const f = document.getElementById('svcSt'); if (!f) return;
  const mails = <?= json_encode(array_combine(SERVICE_MAILS, array_map(fn($s) => (bool) $j["mailed_$s"], SERVICE_MAILS))) ?>, has = <?= json_encode((bool) $j['cust_email']) ?>;
  const sync = () => {
    const to = (f.querySelector('[name=to]:checked') || {}).value || '', no = to === 'declined';
    document.getElementById('svcWhy').hidden = !no; f.reason.required = no; f.note.required = no && f.reason.value === 'other';
    document.getElementById('svcNoteL').textContent = no ? (f.reason.value === 'other' ? 'Type the reason' : 'More about the reason (optional)') : 'Note for the customer (optional)';
    document.getElementById('svcMailNote').textContent = has && to in mails && !mails[to] ? 'An email goes to the customer too.' : '';
  };
  f.addEventListener('change', sync); sync();
  f.addEventListener('submit', () => setTimeout(() => f.querySelectorAll('button').forEach(b => b.disabled = true)));
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
