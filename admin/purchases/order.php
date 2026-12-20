<?php
// Purchase order: new (?supplier_id=), view / print / WhatsApp / receive / cancel (?id=), change an open one (?id=&edit=1).
$PAGE_TITLE = 'Purchase Order';
$NAV = 'porders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase_orders.php';

if (!purchase_orders_ready()) {
    echo '<div class="alert alert-warning">Purchase orders need the database update (migration V038). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$id = (int) get('id');
$po = $id ? one("SELECT o.*, s.name AS sup, s.phone, s.phone2, s.gstin, s.address FROM purchase_orders o JOIN suppliers s ON s.id = o.supplier_id WHERE o.id = ?", [$id]) : null;
if ($id && !$po) { flash('Order not found', 'danger'); redirect('admin/purchases/orders.php'); }
if ($po) party_guard('supplier', (int) $po['supplier_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (post('action') === 'cancel' && $po) {
            q("UPDATE purchase_orders SET status = 'cancelled' WHERE id = ? AND status IN ('open', 'partial')", [$id]);
            flash('Order ' . e($po['po_no']) . ' cancelled.', 'warning');
            redirect('admin/purchases/order.php?id=' . $id);
        }
        if (post('action') === 'reopen' && $po) {
            $got = (float) scalar("SELECT COALESCE(SUM(received_qty), 0) FROM purchase_order_items WHERE order_id = ?", [$id]);
            q("UPDATE purchase_orders SET status = ? WHERE id = ? AND status = 'cancelled'", [$got > 0 ? 'partial' : 'open', $id]);
            flash('Order reopened.');
            redirect('admin/purchases/order.php?id=' . $id);
        }
        $lines = [];
        foreach ((array) ($_POST['item_id'] ?? []) as $n => $iid) $lines[] = ['item_id' => (int) $iid, 'qty' => num($_POST['qty'][$n] ?? 0), 'rate' => num($_POST['rate'][$n] ?? 0), 'gst' => num($_POST['gst'][$n] ?? 0)];
        $newId = save_purchase_order(['supplier_id' => (int) post('supplier_id'), 'po_date' => post('po_date'), 'expected_date' => post('expected_date'),
                                      'notes' => post('notes'), 'lines' => $lines], (int) $U['id'], $id);
        flash('Purchase order saved. Open the order sheet PDF, or send it to the supplier.');
        redirect('admin/purchases/order.php?id=' . $newId);
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/purchases/order.php?' . ($id ? 'id=' . $id . '&edit=1' : 'supplier_id=' . (int) post('supplier_id'))); }
}

if ($po && !get('edit')) {
    $lines = all("SELECT * FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id]);
    $open = in_array($po['status'], ['open', 'partial'], true);
    $wa = $po['phone'] ?: $po['phone2'];
    ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 d-print-none">
  <h4 class="mb-0"><?= e($po['po_no']) ?> <span class="badge bg-secondary"><?= $po['status'] === 'partial' ? 'part received' : e($po['status']) ?></span></h4>
  <div class="d-flex flex-wrap gap-2">
    <?php if ($open && can('purchases.create')): ?><a class="btn btn-success" href="<?= url('admin/purchases/edit.php?po_id=' . $id) ?>"><i class="bi bi-box-arrow-in-down"></i> Receive goods (purchase entry)</a><?php endif; ?>
    <?php $pdfUrl = url('admin/purchases/order_pdf.php?id=' . $id); ?>
    <div class="btn-group"><a class="btn btn-primary" target="_blank" href="<?= e($pdfUrl) ?>"><i class="bi bi-file-earmark-pdf"></i> Order sheet PDF</a>
      <button type="button" class="btn btn-primary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-label="More"></button>
      <ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="<?= e($pdfUrl . '&dl=1') ?>"><i class="bi bi-download"></i> Download</a></li>
        <?php if (can('items.cost')): ?><li><a class="dropdown-item" target="_blank" href="<?= e($pdfUrl . '&rates=1') ?>"><i class="bi bi-currency-rupee"></i> PDF with rates</a></li><?php endif; ?>
        <li><button type="button" class="dropdown-item" onclick="window.print()"><i class="bi bi-printer"></i> Print this page</button></li></ul></div>
    <div class="btn-group"><button type="button" class="btn btn-success" id="poSend"><i class="bi bi-whatsapp"></i> Send PDF to supplier</button>
      <?php if (($poText = po_whatsapp_text($id)) !== ''): /* switched off in Settings → WhatsApp messages: only the PDF */ ?><button type="button" class="btn btn-success dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" aria-label="More"></button>
      <ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" target="_blank" rel="noopener" href="<?= e($wa ? wa_link($wa, $poText) : 'https://wa.me/?text=' . rawurlencode($poText)) ?>">Send as a text message</a></li></ul><?php endif; ?></div>
    <?php if ($po['status'] === 'open'): ?><a class="btn btn-outline-primary" href="?id=<?= $id ?>&edit=1"><i class="bi bi-pencil"></i> Edit</a><?php endif; ?>
    <?php if ($open): ?><form method="post" onsubmit="return confirm('Cancel this order?')"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-outline-danger"><i class="bi bi-x-circle"></i> Cancel</button></form><?php endif; ?>
    <?php if ($po['status'] === 'cancelled'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reopen"><button class="btn btn-outline-secondary">Reopen</button></form><?php endif; ?>
  </div>
</div>
<div class="card print-box" style="max-width:860px"><div class="card-body doc-print">
  <div class="d-flex justify-content-between">
    <div><?php if ($lt = logo_tag()): ?><div class="mb-1"><?= $lt ?></div><?php endif; ?>
      <h1 class="mb-0"><?= e(company_name()) ?></h1>
      <div class="small"><?= nl2br(e(setting('company_address', ''))) ?></div>
      <div class="small">Ph: <?= e(setting('company_phone', '')) ?><?= setting('company_gstin') ? ' · GSTIN: ' . e(setting('company_gstin')) : '' ?></div></div>
    <div class="text-end"><h4 class="mb-0">PURCHASE ORDER</h4>
      <div class="small"><strong><?= e($po['po_no']) ?></strong><br>Date: <?= date('d-M-Y', strtotime($po['po_date'])) ?>
        <?= $po['expected_date'] ? '<br>Deliver by: ' . date('d-M-Y', strtotime($po['expected_date'])) : '' ?></div></div>
  </div>
  <hr>
  <div class="small mb-2"><strong>To (supplier):</strong><br><?= e($po['sup']) ?><?= $po['address'] ? '<br>' . nl2br(e($po['address'])) : '' ?><?= $po['phone'] ? '<br>Ph: ' . e(supplier_phones($po)) : '' ?><?= $po['gstin'] ? '<br>GSTIN: ' . e($po['gstin']) : '' ?></div>
  <table>
    <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><?php if ($po['status'] !== 'open'): ?><th class="num d-print-none">Received</th><?php endif; ?><th class="num">Rate <small>with GST</small></th><th class="num">GST%</th><th class="num">Amount</th></tr></thead>
    <tbody><?php foreach ($lines as $k => $l): ?><tr><td><?= $k + 1 ?></td><td><?= e($l['description']) ?><br><small class="text-muted"><?= e($l['part_number']) ?></small></td>
      <td class="num"><?= qty_fmt($l['qty']) ?></td><?php if ($po['status'] !== 'open'): ?><td class="num d-print-none <?= (float) $l['received_qty'] + 0.0005 >= (float) $l['qty'] ? 'text-success' : 'text-warning-emphasis' ?>"><?= qty_fmt($l['received_qty']) ?></td><?php endif; ?>
      <td class="num"><?= money(with_gst($l['rate'], $l['gst_rate'])) ?></td><td class="num"><?= qty_fmt($l['gst_rate']) ?></td><td class="num"><?= money(with_gst($l['amount'], $l['gst_rate'])) ?></td></tr><?php endforeach; ?></tbody>
  </table>
  <div class="row mt-2">
    <div class="col-7 small"><?php if ($po['notes']): ?><strong>Note:</strong> <?= e($po['notes']) ?><br><?php endif; ?>
      <?php if ($po['last_purchase_id']): ?><span class="d-print-none">Last received on <a href="<?= url('admin/purchases/view.php?id=' . $po['last_purchase_id']) ?>">purchase #<?= (int) $po['last_purchase_id'] ?></a></span><?php endif; ?></div>
    <div class="col-5"><table class="totals"><tr><td>Before GST</td><td class="num"><?= money($po['subtotal']) ?></td></tr><tr><td>GST</td><td class="num"><?= money($po['gst_amount']) ?></td></tr>
      <tr class="fw-bold"><td>TOTAL</td><td class="num">₹ <?= money($po['total']) ?></td></tr></table>
      <div class="text-end mt-5 small">For <?= e(company_name()) ?><br><br>Authorised Signatory</div></div>
  </div>
</div></div>
<script>
// phones / tablets: share the PDF itself; computers: save it and open the supplier's WhatsApp chat to attach it
document.getElementById('poSend').addEventListener('click', async () => {
  const pdf = <?= json_encode($pdfUrl) ?>, msg = <?= json_encode(po_send_text($po, count($lines)), JSON_UNESCAPED_UNICODE) ?>;
  const wa = <?= json_encode($wa && wa_link($wa, '') !== '#' ? wa_link($wa, '') : 'https://wa.me/?text=') ?> + encodeURIComponent(msg);
  try {
    const res = await fetch(pdf, { credentials: 'same-origin' });
    if (!res.ok) throw new Error('File ' + res.status);
    const blob = await res.blob(), file = new File([blob], <?= json_encode(po_pdf_name($po)) ?>, { type: 'application/pdf' });
    if (navigator.canShare && navigator.canShare({ files: [file] })) { await navigator.share({ files: [file], text: msg }); return; }
  } catch (e) { if (e.name === 'AbortError') return; }
  const a = document.createElement('a'); a.href = pdf + '&dl=1'; document.body.appendChild(a); a.click(); a.remove();
  window.open(wa, '_blank');
});
</script>
<?php
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

/* ---------- new / edit form */
if ($po && $po['status'] !== 'open') { flash('Only an open order can be changed.', 'warning'); redirect('admin/purchases/order.php?id=' . $id); }
$sid = $po ? (int) $po['supplier_id'] : (int) get('supplier_id');
$suppliers = all("SELECT id, name FROM suppliers WHERE ((active = 1 AND " . party_sql('supplier', 'id') . ") OR id = ?) ORDER BY " . supplier_last_activity_sql() . " DESC, name", [$sid]);
$init = $po ? array_map(fn($l) => ['id' => (int) $l['item_id'], 'name' => $l['description'], 'part_number' => $l['part_number'], 'stock_qty' => scalar("SELECT stock_qty FROM items WHERE id = ?", [$l['item_id']]),
                                   'unit' => '', 'qty' => (float) $l['qty'], 'rate' => (float) $l['rate'], 'gst_rate' => (float) $l['gst_rate']], all("SELECT * FROM purchase_order_items WHERE order_id = ? ORDER BY id", [$id])) : [];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-clipboard-check"></i> <?= $po ? 'Edit ' . e($po['po_no']) : 'New purchase order <span class="text-muted fs-6">· ' . e(next_po_no()) . '</span>' ?></h4>
  <a class="btn btn-light" href="<?= url('admin/purchases/orders.php') ?>">All orders</a>
</div>
<form method="post" class="card"><div class="card-body">
  <?= csrf_field() ?>
  <div class="row g-2 mb-3">
    <div class="col-md-4"><label class="form-label">Supplier</label><select class="form-select js-search" name="supplier_id" required>
      <option value="">— select —</option><?php $dueOf = party_due_options('supplier'); foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>"<?= $dueOf($s['id']) ?> <?= $sid === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2 col-6"><label class="form-label">Order date</label><input type="date" class="form-control" name="po_date" value="<?= e($po['po_date'] ?? today()) ?>"></div>
    <div class="col-md-2 col-6"><label class="form-label">Deliver by</label><input type="date" class="form-control" name="expected_date" value="<?= e($po['expected_date'] ?? '') ?>"></div>
    <div class="col-md-4"><label class="form-label">Note to supplier</label><input class="form-control" name="notes" maxlength="400" value="<?= e($po['notes'] ?? '') ?>"></div>
  </div>
  <input class="form-control mb-2" id="poSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
  <div class="table-responsive"><table class="table table-sm align-middle line-table" id="poLines" data-no-sort>
    <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:90px">In stock</th><th style="width:100px">Qty</th><th style="width:110px">Rate ₹ <small class="text-muted">with GST</small></th><th style="width:80px">GST%</th><th class="num">Amount</th><th style="width:40px"></th></tr></thead>
    <tbody></tbody>
    <tfoot><tr class="fw-bold"><td colspan="5" class="text-end">Order value (with GST)</td><td class="num fs-5" id="poTotal">0.00</td><td></td></tr></tfoot>
  </table></div>
  <div class="small text-muted mb-2" id="poEmpty"><i class="bi bi-arrow-up"></i> Search and pick the products to order. The rate is the last purchase price — change it to the agreed price.</div>
  <hr><button class="btn btn-primary" id="poSave"><i class="bi bi-check-lg"></i> Save order</button>
</div></form>
<script>lineTable({ table: '#poLines', search: '#poSearch', rate: r => parseFloat(r.purchase_price) || 0, gst: true, total: '#poTotal', save: '#poSave', empty: '#poEmpty', init: <?= json_encode($init) ?> });</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
