<?php
// Free goods (offers, samples, gifts — which shop and why) and wastage (expired, damaged … — why).
// ?kind=free|waste  list with filters + new entry form.  ?id= one entry.
$NAV = 'stockctl';
$kind = ($_GET['kind'] ?? $_POST['kind'] ?? 'free') === 'waste' ? 'waste' : 'free';
$PAGE_TITLE = $kind === 'free' ? 'Free Goods' : 'Wastage';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/stock_ops.php';
if ($kind === 'waste') need('stock.waste');
$perm = $kind === 'free' ? 'stock.free' : 'stock.waste';
$reasons = $kind === 'free' ? FREE_REASONS : WASTE_REASONS;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    need($perm);
    try {
        if (post('action') === 'delete') {
            $s = delete_stock_issue((int) post('id'));
            flash('Entry ' . e($s['issue_no']) . ' deleted — the stock is back.');
        } else {
            $lines = [];
            foreach ((array) ($_POST['item_id'] ?? []) as $n => $iid) $lines[] = ['item_id' => (int) $iid, 'qty' => num($_POST['qty'][$n] ?? 0)];
            $reason = post('reason') === 'Other' && trim(post('reason_other')) !== '' ? trim(post('reason_other')) : post('reason');
            $id = create_stock_issue($kind, [
                'issue_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) post('issue_date')) ? post('issue_date') : today(),
                'customer_id' => (int) post('customer_id'), 'reason' => $reason, 'note' => post('note'), 'lines' => $lines,
            ], (int) $U['id']);
            $s = one("SELECT issue_no, total_cost FROM stock_issues WHERE id = ?", [$id]);
            flash(($kind === 'free' ? 'Free goods' : 'Wastage') . ' <strong>' . e($s['issue_no']) . '</strong> saved — taken out of stock'
                . (can('items.cost') ? ' (cost ' . inr($s['total_cost']) . ')' : '') . '.');
        }
    } catch (Throwable $e) {
        flash(e($e->getMessage()), 'danger');
    }
    redirect('admin/stock/issues.php?kind=' . $kind);
}

$R = date_range('7d');
$fReason = trim(get('reason'));
$fCust = (int) get('customer_id');
$w = ["s.kind = ?", "s.issue_date BETWEEN ? AND ?"]; $p = [$kind, $R['sql_from'], $R['sql_to']];
if ($fReason !== '') { $w[] = 's.reason = ?'; $p[] = $fReason; }
if ($fCust) { $w[] = 's.customer_id = ?'; $p[] = $fCust; }
$rows = all("SELECT s.*, c.name AS customer, i.invoice_no, o.name AS offer_name, u.name AS by_name
             FROM stock_issues s LEFT JOIN customers c ON c.id = s.customer_id LEFT JOIN invoices i ON i.id = s.invoice_id
             LEFT JOIN offers o ON o.id = s.offer_id LEFT JOIN users u ON u.id = s.created_by
             WHERE " . implode(' AND ', $w) . " ORDER BY s.issue_date DESC, s.id DESC LIMIT 500", $p);
$lineRows = $rows ? all("SELECT * FROM stock_issue_items WHERE issue_id IN (" . implode(',', array_map('intval', array_column($rows, 'id'))) . ") ORDER BY id") : [];
$byIssue = [];
foreach ($lineRows as $l) $byIssue[(int) $l['issue_id']][] = $l;
$totCost = array_sum(array_column($rows, 'total_cost'));
$totQty = array_sum(array_column($lineRows, 'qty'));
$seeCost = can('items.cost');
$customers = all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY name");
$usedReasons = array_column(all("SELECT DISTINCT reason FROM stock_issues WHERE kind = ? ORDER BY reason", [$kind]), 'reason');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi <?= $kind === 'free' ? 'bi-gift' : 'bi-trash3' ?>"></i> <?= $PAGE_TITLE ?></h4>
  <div class="btn-group">
    <a class="btn <?= $kind === 'free' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= url('admin/stock/issues.php?kind=free') ?>"><i class="bi bi-gift"></i> Free goods</a>
    <?php if (can('stock.waste')): ?><a class="btn <?= $kind === 'waste' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= url('admin/stock/issues.php?kind=waste') ?>"><i class="bi bi-trash3"></i> Wastage</a><?php endif; ?>
    <?php if (can('stock.offers')): ?><a class="btn btn-outline-primary" href="<?= url('admin/stock/offers.php') ?>"><i class="bi bi-stars"></i> Offers</a><?php endif; ?>
    <?php if (can('reports.stock')): ?><a class="btn btn-outline-secondary" href="<?= url('admin/stock/report.php?tab=' . $kind) ?>"><i class="bi bi-bar-chart"></i> Report</a><?php endif; ?>
  </div>
</div>

<div class="row g-3">
  <div class="col-xl-5">
    <form method="post" class="card" id="issueForm"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="kind" value="<?= $kind ?>">
      <h6 class="mb-1"><?= $kind === 'free' ? 'Give goods free' : 'Record wastage' ?> <span class="text-muted small fw-normal">· <?= e(next_doc_no('stock_issues', 'issue_no', ISSUE_KINDS[$kind][1])) ?></span></h6>
      <p class="small text-muted"><?= $kind === 'free'
        ? 'Goods handed over without charge — an offer (10 + 1), a sample, a festival gift. They go out of stock and show in the report with the shop and the reason. Offers set up under <em>Offers</em> are given automatically when a bill is saved.'
        : 'Stock thrown away or lost — expired, torn packs, insects, spilled. It goes out of stock and the loss (at purchase price) shows in the report by reason.' ?></p>
      <div class="row g-2 mb-2">
        <div class="col-sm-5"><label class="form-label">Date</label><input type="date" class="form-control" name="issue_date" value="<?= today() ?>" max="<?= today() ?>"></div>
        <div class="col-sm-7"><label class="form-label">Reason <span class="text-danger">*</span></label>
          <select class="form-select" name="reason" id="reasonSel" required>
            <?php foreach ($reasons as $r): ?><option><?= e($r) ?></option><?php endforeach; ?>
          </select>
          <input class="form-control mt-1 d-none" name="reason_other" id="reasonOther" maxlength="60" placeholder="Type the reason"></div>
        <?php if ($kind === 'free'): ?>
        <div class="col-12"><label class="form-label">Given to (shop / customer)</label>
          <select class="form-select js-search" name="customer_id" data-placeholder="Type the shop name…">
            <option value="">— not a customer / walk-in —</option>
            <?php $dueOf = party_due_options('customer'); foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?>><?= e($c['name']) ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?></option><?php endforeach; ?>
          </select></div>
        <?php endif; ?>
        <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255" placeholder="<?= $kind === 'free' ? 'e.g. Diwali gift, new shop opening' : 'e.g. batch B12, found in back store' ?>"></div>
      </div>
      <div class="position-relative mb-2">
        <input class="form-control" id="issueSearch" placeholder="<?= e(biz('search_hint')) ?>" autocomplete="off">
      </div>
      <div class="table-responsive"><table class="table table-sm align-middle line-table" id="issueLines" data-no-sort>
        <thead><tr><th><?= biz('item') ?></th><th class="num" style="width:90px">In stock</th><th style="width:100px">Qty</th><th class="no-sort text-nowrap" style="width:40px">Action</th></tr></thead>
        <tbody></tbody>
      </table></div>
      <div class="small text-muted mb-2" id="issueEmpty"><i class="bi bi-arrow-up"></i> Search and pick the products.</div>
      <?php if (can($perm)): ?>
      <button class="btn btn-<?= $kind === 'free' ? 'success' : 'danger' ?> w-100" id="issueSave" disabled><i class="bi bi-check-lg"></i> Save — take out of stock</button>
      <?php else: ?><div class="alert alert-secondary small mb-0">You can see the list but not add entries.</div><?php endif; ?>
    </div></form>
  </div>

  <div class="col-xl-7">
    <div class="card mb-3"><div class="card-body py-2">
      <form class="row g-2 align-items-end">
        <input type="hidden" name="kind" value="<?= $kind ?>">
        <?= date_range_field($R) ?>
        <div class="col-auto"><label class="form-label">Reason</label><select class="form-select" name="reason" onchange="this.form.submit()">
          <option value="">All reasons</option>
          <?php foreach (array_unique(array_merge($reasons, $usedReasons)) as $r): ?><option <?= $fReason === $r ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?>
        </select></div>
        <?php if ($kind === 'free'): ?>
        <div class="col-auto" style="min-width:200px"><label class="form-label">Shop</label><select class="form-select js-search" name="customer_id" onchange="this.form.submit()">
          <option value="">All</option>
          <?php foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"<?= $dueOf($c['id']) ?> <?= $fCust === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select></div>
        <?php endif; ?>
        <div class="col-auto"><button class="btn btn-primary">Go</button></div>
      </form>
    </div></div>
    <div class="row g-2 mb-3">
      <div class="col-4"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label">Entries</div><div class="stat-value"><?= count($rows) ?></div></div></div></div>
      <div class="col-4"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label">Total qty</div><div class="stat-value"><?= qty_fmt($totQty) ?></div></div></div></div>
      <?php if ($seeCost): ?><div class="col-4"><div class="card stat-card mb-0"><div class="card-body py-2"><div class="stat-label"><?= $kind === 'free' ? 'Cost of free goods' : 'Loss (at cost)' ?></div><div class="stat-value text-danger"><?= inr($totCost) ?></div></div></div></div><?php endif; ?>
    </div>
    <div class="card"><div class="table-responsive">
      <table class="table table-sm table-hover mb-0">
        <thead><tr><th>Date</th><th>No.</th><th><?= biz('items') ?></th><th>Reason</th><?php if ($kind === 'free'): ?><th>Given to</th><?php endif; ?><?php if ($seeCost): ?><th class="num">Cost</th><?php endif; ?><th class="no-sort text-nowrap">Action</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="text-nowrap" data-sort="<?= e($r['issue_date']) ?>"><?= date('d-M-Y', strtotime($r['issue_date'])) ?></td>
            <td class="text-nowrap"><?= e($r['issue_no']) ?></td>
            <td class="small"><?php foreach ($byIssue[(int) $r['id']] ?? [] as $l): ?><div><?= e($l['description']) ?> <strong>× <?= qty_fmt($l['qty']) ?></strong></div><?php endforeach; ?></td>
            <td class="small"><?= e($r['reason']) ?><?= $r['offer_name'] ? '<br><span class="text-muted">' . e($r['offer_name']) . '</span>' : '' ?><?= $r['note'] && !$r['offer_name'] ? '<br><span class="text-muted">' . e($r['note']) . '</span>' : '' ?></td>
            <?php if ($kind === 'free'): ?><td class="small"><?= $r['customer'] ? '<a href="' . url('admin/customers/view.php?id=' . $r['customer_id']) . '">' . e($r['customer']) . '</a>' : '<span class="text-muted">—</span>' ?>
              <?= $r['invoice_no'] ? '<br><a class="text-muted" href="' . url('admin/invoices/view.php?id=' . $r['invoice_id']) . '">Bill ' . e($r['invoice_no']) . '</a>' : '' ?></td><?php endif; ?>
            <?php if ($seeCost): ?><td class="num"><?= money($r['total_cost']) ?></td><?php endif; ?>
            <td class="text-end"><?php if (can($perm) && !$r['offer_id']): ?>
              <form method="post" class="d-inline" onsubmit="return confirm('Delete <?= e($r['issue_no']) ?>? The stock comes back.')">
                <?= csrf_field() ?><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-icon btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button></form><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">Nothing recorded in this period.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div></div>
    <?php if ($kind === 'free'): ?><p class="small text-muted mt-2">Free goods given by an offer are linked to the bill — cancel or edit the bill to change them.</p><?php endif; ?>
  </div>
</div>
<script>
lineTable({ table: '#issueLines', search: '#issueSearch', save: '#issueSave', empty: '#issueEmpty' });
(() => { const s = document.getElementById('reasonSel'), o = document.getElementById('reasonOther');
  s.addEventListener('change', () => { o.classList.toggle('d-none', s.value !== 'Other'); if (s.value === 'Other') o.focus(); }); })();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
