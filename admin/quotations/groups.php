<?php
// Group quotations: one wholesale price list for one or more customers (includes/group_quote.php).
$PAGE_TITLE = 'Group Quotations';
$NAV = 'gquotes';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/group_quote.php';
need_feature('group_quotes', 'Group Quotations');   // Enterprise only
need('quotes.view');
$ready = gq_ready();
$rows = $ready ? all("SELECT g.*, (SELECT GROUP_CONCAT(name ORDER BY sort SEPARATOR ', ') FROM group_quote_parties p WHERE p.gq_id = g.id) AS who,
                     (SELECT COUNT(*) FROM group_quote_lines l WHERE l.gq_id = g.id) AS products
                     FROM group_quotes g ORDER BY g.order_month DESC, g.id DESC LIMIT 500") : [];
$totals = [];
foreach ($rows as $r) { $G = gq_load((int) $r['id']); $totals[$r['id']] = [$G['totals']['all_in'], $G['totals']['all_ex'], $G['totals']['all_units']]; }
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0">Group Quotations</h4><div class="small text-muted">One price list, several customers — each with their own quantities. PDF with or without GST.</div></div>
  <?php if (can('quotes.create') && $ready): ?><a href="<?= url('admin/quotations/group_edit.php') ?>" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Group Quotation</a><?php endif; ?>
</div>
<?php if (!$ready): ?>
  <div class="alert alert-warning">Group quotations need a database update first: run <code>php tools/migrate.php</code> on the server.</div>
<?php else: ?>
<div class="card"><div class="table-responsive">
  <table class="table table-sm table-hover mb-0" data-pager>
    <thead><tr><th>No.</th><th>Month</th><th>Title</th><th>Customers</th><th class="num">Products</th><th class="num">Units</th><th class="num">With GST</th><th class="num">Without GST</th><th class="no-sort text-nowrap">Action</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): [$in, $ex, $u] = $totals[$r['id']]; ?>
      <tr>
        <td class="text-nowrap" data-sort="<?= e($r['order_month'] . '-' . str_pad((string) $r['id'], 8, '0', STR_PAD_LEFT)) ?>"><a class="fw-semibold" href="<?= url('admin/quotations/group_view.php?id=' . $r['id']) ?>"><?= e($r['quote_no']) ?></a></td>
        <td data-sort="<?= e($r['order_month']) ?>"><?= date('M Y', strtotime($r['order_month'])) ?></td>
        <td><?= e($r['title']) ?></td><td><?= e($r['who']) ?></td>
        <td class="num"><?= (int) $r['products'] ?></td><td class="num"><?= gq_num($u) ?></td>
        <td class="num"><?= money($in) ?></td><td class="num"><?= money($ex) ?></td>
        <td class="text-end text-nowrap">
          <a class="btn btn-sm btn-icon btn-outline-success" target="_blank" href="<?= url('admin/quotations/group_pdf.php?id=' . $r['id'] . '&gst=1') ?>" title="PDF with GST"><i class="bi bi-file-earmark-pdf"></i></a>
          <a class="btn btn-sm btn-icon btn-outline-primary" target="_blank" href="<?= url('admin/quotations/group_pdf.php?id=' . $r['id'] . '&gst=0') ?>" title="PDF without GST"><i class="bi bi-file-earmark-pdf"></i></a>
          <a class="btn btn-sm btn-icon btn-outline-secondary" href="<?= url('admin/quotations/group_view.php?id=' . $r['id']) ?>" title="Open"><i class="bi bi-eye"></i></a>
          <?php if (can('quotes.edit')): ?><a class="btn btn-sm btn-icon btn-outline-primary" href="<?= url('admin/quotations/group_edit.php?id=' . $r['id']) ?>" title="Edit"><i class="bi bi-pencil"></i></a><?php endif; ?>
          <?php if (can('quotes.create')): ?><a class="btn btn-sm btn-icon btn-outline-secondary" href="<?= url('admin/quotations/group_edit.php?copy=' . $r['id']) ?>" title="Clone — same customers, products and prices"><i class="bi bi-copy"></i></a><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="9" class="text-center text-muted py-4">No group quotations yet — press <strong>New Group Quotation</strong>.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
