<?php
/** "Collect" on the dashboard: pick the customer who is paying, their payment form opens next. */
$PAGE_TITLE = 'Collect money';
$NAV = 'customers';
require_once __DIR__ . '/../../includes/header.php';
require_once APP_ROOT . '/includes/credit_notes.php';
require_once APP_ROOT . '/includes/daily_brief.php';     // customers_sql()
require_once APP_ROOT . '/includes/reminder_ui.php';     // party_avatar()
need('payments.receive'); need('customers.view');

$rows = with_due_days('customer', all("SELECT id, name, phone, balance, last_bill FROM (" . customers_sql() . " WHERE c.active = 1) x ORDER BY balance > 0.5 DESC, CASE WHEN balance > 0.5 THEN balance END DESC, name LIMIT 2000"));
$due = array_filter($rows, fn($r) => $r['balance'] > 0.5);
?>
<h4 class="mb-3">Who is paying?</h4>
<div class="row g-3">
  <div class="col-lg-4"><div class="ua-hero good">
    <div class="lab">To collect</div><div class="val" data-ua-count="<?= round(array_sum(array_column($due, 'balance')), 2) ?>" data-fmt="money"><?= inr(array_sum(array_column($due, 'balance'))) ?></div>
    <div class="sub"><?= count($due) ?> customer<?= count($due) === 1 ? '' : 's' ?> with a balance</div></div>
    <?php if (can('customers.create')): ?><a class="btn btn-outline-primary w-100 mt-3" href="<?= url('admin/customers/edit.php') ?>"><i class="bi bi-person-plus"></i> New customer</a><?php endif; ?>
  </div>
  <div class="col-lg-8"><div class="card mb-0">
    <div class="card-body pb-2"><input type="search" class="form-control form-control-lg" placeholder="Name or phone" aria-label="Name or phone" autocomplete="off" autofocus data-ua-find=".ua-pick" data-none="#cNone"></div>
    <div>
      <?php foreach ($rows as $r): ?><a class="ua-pick" data-find="<?= e(mb_strtolower($r['name'] . ' ' . $r['phone'])) ?>" href="<?= url('admin/customers/view.php?id=' . $r['id']) ?>#pay">
        <?= party_avatar($r['name']) ?><span class="w"><b translate="no"><?= e($r['name']) ?></b><small class="text-muted"><?= e($r['phone']) ?><?= $r['last_bill'] ? ($r['phone'] ? ' · ' : '') . 'last bill ' . date_ago($r['last_bill']) : '' ?></small></span>
        <span class="amt <?= $r['balance'] > 0.5 ? 'text-danger' : 'text-muted fw-normal' ?>"><?= $r['balance'] > 0.5 ? inr($r['balance']) . ($r['due_days'] !== null ? '<small class="d-block fw-normal text-end">' . due_days_text($r['due_days']) . '</small>' : '') : ($r['balance'] < -0.5 ? 'Advance ' . inr(-$r['balance']) : 'No due') ?></span><i class="bi bi-chevron-right text-muted"></i></a><?php endforeach; ?>
      <div class="text-center text-muted py-4" id="cNone"<?= $rows ? ' hidden' : '' ?>>No customer found</div>
    </div>
  </div></div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
