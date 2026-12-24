<?php
require_once __DIR__ . '/../../includes/sales_docs.php';
$KIND = sales_doc_kind($_GET['kind'] ?? 'quote');   // quotations / proforma invoices / delivery challans
$KL = sales_doc_label($KIND);
$PAGE_TITLE = $KL . 's';
$NAV = SALES_DOC_KINDS[$KIND][4];
require_once __DIR__ . '/../../includes/header.php';

$status = get('status');
$w = ['1=1']; $p = [];
if (sales_docs_ready()) { $w[] = 'doc_kind = :k'; $p['k'] = $KIND; }
if (in_array($status, ['pending', 'accepted', 'rejected', 'converted'])) { $w[] = 'status = :s'; $p['s'] = $status; }
if (party_scoped()) $w[] = '(' . party_sql('customer', 'customer_id') . ' OR created_by = ' . (int) $U['id'] . ')';   // a limited login: its own customers' only
if (is_route_user()) $w[] = 'created_by = ' . (int) $U['id'];                                                       // a route user: only what they took
$rows = all("SELECT * FROM quotations WHERE " . implode(' AND ', $w) . " ORDER BY quote_date DESC, id DESC LIMIT 500", $p);
$RV = rv_ready();   // V062: route quotations — voice orders / photos of the list, Taken → Seen by admin
$QF = [];
if ($RV && $rows) foreach (all("SELECT quotation_id, kind, COUNT(*) n FROM quotation_files WHERE quotation_id IN (" . implode(',', array_map(fn($r) => (int) $r['id'], $rows)) . ") GROUP BY quotation_id, kind") as $f) $QF[$f['quotation_id']][$f['kind']] = (int) $f['n'];
?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><i class="bi <?= SALES_DOC_KINDS[$KIND][3] ?>"></i> <?= e($KL) ?>s</h4>
  <div class="d-flex gap-2"><?php if (edition_has('group_quotes') && $KIND === 'quote'): ?><a href="<?= url('admin/quotations/groups.php') ?>" class="btn btn-outline-primary" title="One price list for several customers"><i class="bi bi-grid-3x3-gap"></i> Group Quotations</a><?php endif; ?>
  <?php if (can('quotes.create')): ?><a href="<?= url('admin/quotations/edit.php?kind=' . $KIND) ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New <?= e($KL) ?></a><?php endif; ?></div>
</div>
<div class="mb-3">
  <?php $tabs = $KIND === 'challan' ? ['' => 'All', 'pending' => 'Delivered (not billed)', 'converted' => 'Billed', 'rejected' => 'Cancelled']
             : ($KIND === 'proforma' ? ['' => 'All', 'pending' => 'Open', 'accepted' => 'Accepted', 'converted' => 'Billed', 'rejected' => 'Cancelled']
             : ['' => 'All', 'pending' => 'Pending', 'accepted' => 'Accepted', 'converted' => 'Converted', 'rejected' => 'Rejected']);
  foreach ($tabs as $k => $lbl): ?>
    <a class="btn btn-sm <?= $status === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?kind=<?= $KIND ?>&status=<?= $k ?>"><?= $lbl ?></a>
  <?php endforeach; ?>
</div>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0">
    <thead><tr><th>No.</th><th>Date</th><?php $VCOL = $KIND !== 'challan' || !serials_imei(); /* mobile phone shop: challans without the Vehicle column */ if ($VCOL): ?><th><?= $KIND === 'challan' ? 'Vehicle' : 'Valid Until' ?></th><?php endif; ?><th>Customer</th><th class="num">Total</th><th>Status</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a href="<?= url('admin/quotations/view.php?id=' . $r['id']) ?>" class="fw-semibold"><?= e($r['quote_no']) ?></a></td>
        <td><?= date_ago($r['quote_date']) ?></td>
        <?php if ($KIND === 'challan'): if ($VCOL): ?><td><?= e($r['vehicle_no'] ?? '') ?: '—' ?></td><?php endif; else: ?>
        <td class="<?= $r['valid_until'] && $r['valid_until'] < today() && $r['status'] === 'pending' ? 'text-danger' : '' ?>"><?= $r['valid_until'] ? date('d-M-Y', strtotime($r['valid_until'])) : '—' ?></td><?php endif; ?>
        <td><?= e($r['customer_name']) ?><?php if ($RV && !empty($QF[$r['id']])): ?> <span class="small text-muted" title="Voice order / photos of the list"><?= isset($QF[$r['id']]['voice']) ? '🎤' . $QF[$r['id']]['voice'] : '' ?> <?= isset($QF[$r['id']]['photo']) ? '📷' . $QF[$r['id']]['photo'] : '' ?></span><?php endif; ?></td>
        <td class="num"><?= money($r['total']) ?></td>
        <td><span class="badge bg-<?= ['pending' => 'warning text-dark', 'accepted' => 'info', 'converted' => 'success', 'rejected' => 'secondary'][$r['status']] ?>"><?= e(sales_doc_status($KIND, $r['status'])) ?></span><?php if ($RV && ($r['client_uuid'] ?? null) !== null && $r['status'] === 'pending'): ?> <span class="badge <?= ($r['seen_at'] ?? null) ? 'bg-light text-dark border' : 'bg-primary' ?>" title="Taken by a route user"><?= ($r['seen_at'] ?? null) ? 'Seen' : 'Taken' ?></span><?php endif; ?></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/quotations/view.php?id=' . $r['id']) ?>"><i class="bi bi-eye"></i></a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No <?= e(strtolower($KL)) ?>s</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
