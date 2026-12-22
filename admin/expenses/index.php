<?php
$PAGE_TITLE = 'Expenses';
$NAV = 'expenses';
require_once __DIR__ . '/../../includes/header.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (post('action') === 'add') {
        need('expenses.add');
        $V = new Checks;   // includes/validate.php
        $cat  = $V->take(v_text(post('category'), 'Category', 80, true), 'category');
        $amt  = (float) $V->take(v_amount(post('amount'), 'Amount', 0, 10000000), 'amount');
        if ($V->ok() && $amt <= 0) $V->add('amount', 'Enter the amount (more than 0).');
        $on   = $V->take(v_date(post('spent_on'), 'Date', false, 2), 'spent_on') ?: today();
        $paid = $V->take(v_text(post('paid_to'), 'Paid to', 150), 'paid_to');
        $note = $V->take(v_text(post('note'), 'Note', 300), 'note');
        $mode = in_array(post('mode'), ['Cash', 'UPI', 'Bank Transfer', 'Card'], true) ? post('mode') : 'Cash';
        if ($V->ok()) {
            $eid = insert('expenses', [
                'category' => $cat, 'amount' => round($amt, 2), 'spent_on' => $on,
                'paid_to' => $paid, 'mode' => $mode, 'note' => $note, 'created_by' => $U['id'],
            ]);
            $acc = pay_account_input('post');
            if (!isset(book_accounts()[$acc['account_id']])) $acc['account_id'] = 0;   // closed meanwhile: by the payment mode
            pay_account_after('expenses', (int) $eid, $mode, $acc, (int) $U['id']);
            flash('Expense added.');
        } else $V->flash();
    } elseif (post('action') === 'delete') {
        need('expenses.delete');
        q("DELETE FROM expenses WHERE id = ?" . (party_scoped() ? ' AND created_by = ' . (int) $U['id'] : ''), [(int) post('id')]);
        flash('Expense deleted.');
    }
    redirect('admin/expenses/index.php?' . http_build_query(['from' => get('from'), 'to' => get('to')]));
}

$R = date_range('7d');
$cats = all("SELECT name FROM expense_categories ORDER BY name");
$SORTS = ['' => 'Newest date first', 'new' => 'Last entered first', 'old' => 'Oldest first', 'amount' => 'Highest amount first', 'name' => 'Category A–Z'];
$sort = ua_sort('expenses', $SORTS);
$hasPhoto = (bool) (function () { try { return all("SHOW COLUMNS FROM expenses LIKE 'photo'"); } catch (Throwable $e) { return []; } })();   // V057
$rows = all("SELECT id, category, amount, spent_on, paid_to, mode, note, created_by, created_at, " . (pay_accounts_ready() ? 'account_id, ' : '') . ($hasPhoto ? 'photo IS NOT NULL' : '0') . " has_photo FROM expenses WHERE spent_on BETWEEN ? AND ?" . (party_scoped() ? ' AND created_by = ' . (int) $U['id'] : '') . " ORDER BY " . (['new' => 'id DESC', 'old' => 'spent_on, id', 'amount' => 'amount DESC, id DESC', 'name' => 'category, id DESC'][$sort] ?? 'spent_on DESC, id DESC'), [$R['sql_from'], $R['sql_to']]);   // V047: a limited login sees its own
$total = array_sum(array_column($rows, 'amount'));
$byCat = [];
$accs = book_accounts(true);
foreach ($rows as $r) $byCat[$r['category']] = ($byCat[$r['category']] ?? 0) + $r['amount'];
arsort($byCat);
?>
<h4 class="mb-3">Expense Tracker</h4>
<div class="row g-3">
  <div class="col-lg-4">
    <?php if (can('expenses.add')): ?>
    <div class="card mb-3"><div class="card-header">Add Expense</div><div class="card-body">
      <form method="post" class="row g-2">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="col-7"><label class="form-label">Category</label>
          <input class="form-control" name="category" list="catlist" required maxlength="80"></div>
        <div class="col-5"><label class="form-label">Amount ₹</label><input class="form-control num" name="amount" required inputmode="decimal" pattern="[0-9,]*\.?[0-9]{0,2}" title="Amount in rupees, e.g. 1250.50"></div>
        <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" name="spent_on" value="<?= today() ?>" max="<?= today() ?>" min="<?= date('Y-m-d', strtotime('-2 years')) ?>"></div>
        <div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode"><option>Cash</option><option>UPI</option><option>Bank Transfer</option><option>Card</option></select></div>
        <div class="col-12"><?= pay_account_html('out') ?></div>
        <div class="col-12"><label class="form-label">Paid To</label><input class="form-control" name="paid_to" maxlength="150"></div>
        <div class="col-12"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="300"></div>
        <div class="col-12"><button class="btn btn-primary w-100">Add</button></div>
      </form>
    </div></div>
    <?php endif; ?>
    <div class="card"><div class="card-header">By Category (range)</div>
      <table class="table table-sm mb-0">
        <?php foreach ($byCat as $c => $a): ?><tr><td><?= e($c) ?></td><td class="num"><?= money($a) ?></td></tr><?php endforeach; ?>
        <tr class="fw-bold"><td>Total</td><td class="num"><?= money($total) ?></td></tr>
      </table>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card mb-3"><div class="card-body py-2"><form class="row g-2 align-items-end">
      <?= date_range_field($R) ?>
      <div class="col-auto"><label class="form-label">Sort</label><?= ua_sort_select('expenses', $SORTS, $sort) ?></div>
      <div class="col-auto"><button class="btn btn-primary">Go</button></div>
      <div class="col text-end"><span class="badge bg-danger fs-6">Total <?= inr($total) ?></span></div>
    </form></div></div>
    <div class="card"><div class="table-responsive">
      <table class="table table-sm table-hover mb-0">
        <thead><tr><th>Date</th><th>Category</th><th>Paid To</th><th>Mode</th><th>Note</th><th class="num">Amount</th><th class="no-sort text-nowrap">Action</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><?= date('d-M-Y', strtotime($r['spent_on'])) ?></td>
            <td><?= e($r['category']) ?></td><td><?= e($r['paid_to']) ?></td><td><?= e(pay_mode_label('expenses', $r, $accs)) ?></td><td><?= e($r['note']) ?><?php if (!empty($r['has_photo'])): ?> <a href="<?= e(url('admin/expenses/photo.php')) ?>?id=<?= (int) $r['id'] ?>" target="_blank" title="Receipt photo (from the app)"><i class="bi bi-image"></i></a><?php endif; ?></td>
            <td class="num"><?= money($r['amount']) ?></td>
            <td class="text-end"><?php if (can('expenses.delete')): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No expenses in range</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div></div>
  </div>
</div>
<datalist id="catlist"><?php foreach ($cats as $c): ?><option value="<?= e($c['name']) ?>"><?php endforeach; ?></datalist>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
