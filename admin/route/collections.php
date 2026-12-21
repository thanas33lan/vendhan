<?php
/**
 * Route collection → Collections dashboard (V063), three levels (docs/route-collection/02-ui-guide.md §4.3):
 *   1. (no user)          one card per route user: total, Cash · Online, awaiting — sort: total, name, cash, online, awaiting
 *   2. ?user=<id>         that user's Cash / Online (UPI · Cheque · Bank), each verified / awaiting, cash in hand
 *   3. ?user=…&kind=cash|online   one row per customer: due before, collected, remaining, days overdue, proof
 * Date range: from / to (presets Today, Yesterday, This week …), default Today. The numbers come from
 * includes/route_collection.php — the same as the app's Collections tab.
 */
$PAGE_TITLE = 'Collections';
$NAV = 'route_collections';
require_once __DIR__ . '/../../includes/header.php';
need('route.collections');

if (!rc_money_ready()) {
    echo '<div class="alert alert-warning">The collections dashboard needs the database update (migration V063). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$R = date_range('today');
$from = $R['from'] ?: today(); $to = $R['to'] ?: today();
$uid = (int) get('user');
$kind = in_array(get('kind'), ['cash', 'online'], true) ? get('kind') : '';
$sort = in_array(get('sort'), ['total', 'name', 'cash', 'online', 'awaiting'], true) ? get('sort') : 'total';
$qs = fn(array $x = []) => url('admin/route/collections.php') . '?' . http_build_query(array_filter(['from' => $from, 'to' => $to, 'sort' => $sort !== 'total' ? $sort : null] + $x));
$amt = fn($n) => '₹' . preg_replace('/\.\d+$/', '', money(round((float) $n)));   // cards: no paise
$verifyUrl = can('route.verify') ? url('admin/route/verify.php') : '';
?>
<nav class="small mb-2"><a href="<?= $qs() ?>">Collections</a><?php if ($uid): $L2 = rc_level_user($uid, $from, $to); ?> › <a href="<?= $qs(['user' => $uid]) ?>"><?= e($L2['name']) ?></a><?php if ($kind): ?> › <?= $kind === 'cash' ? 'Cash' : 'Online' ?><?php endif; endif; ?></nav>
<form class="row g-2 align-items-end mb-3" method="get">
  <?php if ($uid): ?><input type="hidden" name="user" value="<?= $uid ?>"><?php endif; ?>
  <?php if ($kind): ?><input type="hidden" name="kind" value="<?= e($kind) ?>"><?php endif; ?>
  <div class="col-auto me-auto"><h4 class="mb-0"><i class="bi bi-cash-coin"></i> <?= $uid ? e($L2['name']) . ($kind ? ' · ' . ($kind === 'cash' ? 'Cash' : 'Online') : '') : 'Collections' ?></h4></div>
  <?= date_range_field($R, 'Period') ?>
  <?php if (!$uid): ?><div class="col-auto"><label class="form-label">Sort</label>
    <select name="sort" class="form-select" onchange="this.form.submit()">
      <?php foreach (['total' => 'Total (top first)', 'name' => 'Name', 'cash' => 'Cash', 'online' => 'Online', 'awaiting' => 'Awaiting verification'] as $k => $l): ?>
      <option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
</form>

<?php if (!$uid): $L1 = rc_level_users($from, $to, $sort); $sumAll = array_sum(array_column($L1, 'total')); ?>
  <div class="mb-3"><span class="text-muted">Collected · <?= e($R['label']) ?></span><div class="display-6 fw-semibold text-success"><?= $amt($sumAll) ?></div></div>
  <?php if (!$L1): ?><div class="alert alert-info">No route users yet. Tick "Route line collection role" on a role (Settings → Roles) and give it logins.</div><?php endif; ?>
  <div class="row g-3">
  <?php foreach ($L1 as $u): ?>
    <div class="col-12 col-md-6 col-xl-3"><a class="card h-100 text-reset text-decoration-none rc-card" href="<?= $qs(['user' => $u['user_id']]) ?>"><div class="card-body">
      <div class="d-flex align-items-center gap-2 mb-2"><span class="rc-avatar"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span><strong class="text-truncate"><?= e($u['name']) ?></strong></div>
      <div class="fs-3 fw-semibold"><?= $amt($u['total']) ?></div>
      <div class="small text-muted">Cash <?= $amt($u['cash']) ?> · Online <?= $amt($u['online']) ?></div>
      <div class="mt-2 d-flex flex-wrap gap-1">
        <?php if ($u['awaiting'] > 0): ?><span class="badge bg-warning text-dark"><?= $amt($u['awaiting']) ?> awaiting</span><?php endif; ?>
        <?php if ($u['correction'] > 0): ?><span class="badge bg-warning text-dark"><?= $u['correction'] ?> to fix</span><?php endif; ?>
        <?php if ($u['in_hand'] > 0.5): ?><span class="badge bg-light text-dark border">In hand <?= $amt($u['in_hand']) ?></span><?php endif; ?>
      </div>
    </div></a></div>
  <?php endforeach; ?>
  </div>
  <?php   // every collection of the period: who, when, where, from whom (the staff's not verified yet on top)
    require_once __DIR__ . '/../../includes/collections.php';
    $L = collections_list($from, $to, '', 500); $lines = array_merge($L['awaiting']['rows'] ?? [], $L['rows']);
    usort($lines, fn($a, $b) => [$b['date'], (string) $b['time']] <=> [$a['date'], (string) $a['time']]); ?>
  <div class="card mt-4"><div class="card-body d-flex flex-wrap align-items-center gap-3 py-3">
      <div class="me-auto"><h6 class="mb-0">All collections</h6><div class="small text-muted"><?= number_format($L['count']) ?> in the accounts, <?= inr($L['total']) ?><?= !empty($L['awaiting']['count']) ? ' · ' . $L['awaiting']['count'] . ' awaiting, ' . inr($L['awaiting']['total']) : '' ?> · route staff and the shop</div></div>
      <input type="search" class="form-control d-print-none" style="max-width:260px" placeholder="Customer, staff or mode" aria-label="Search" data-ua-find="#rcAll tr" data-none="#rcNone"></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
      <thead><tr><th>Date and time</th><th>Customer</th><th class="num">Amount</th><th>Paid by</th><th>For</th><th>Collected by</th><th>Status</th></tr></thead><tbody id="rcAll">
      <?php foreach ($lines as $x): $wait = in_array($x['status'] ?? null, ['awaiting', 'needs_correction'], true); $by = $x['by'] ?? ''; $pl = $x['place'] ?? null; ?>
      <tr data-find="<?= e(mb_strtolower($x['customer'] . ' ' . $by . ' ' . $x['mode'] . ' ' . $x['bill_no'])) ?>">
        <td class="text-nowrap"><?= e(date('d-M-y', strtotime($x['date']))) ?><div class="small text-muted"><?= $x['time'] ? e(date('g:i A', strtotime($x['time']))) : '' ?></div></td>
        <td class="text-wrap"><?= $x['customer_id'] && can('customers.view') ? '<a class="fw-semibold" href="' . url('admin/customers/view.php?id=' . $x['customer_id']) . '">' . e($x['customer']) . '</a>' : e($x['customer']) ?></td>
        <td class="num fw-semibold"><?= inr($x['amount']) ?></td>
        <td><?= e($x['mode']) ?></td>
        <td><?php $for = $x['src'] === 'bill' ? 'On bill ' . $x['bill_no'] : ($x['bill_no'] !== '' ? 'Bill ' . $x['bill_no'] : 'Old balance');
          echo $x['bill_id'] && can('bills.view') ? '<a href="' . url('admin/invoices/view.php?id=' . $x['bill_id']) . '">' . e($for) . '</a>' : e($for); ?></td>
        <td><?= $by !== '' ? e($by) : '<span class="text-muted">—</span>' ?><?= $pl ? '<div class="small">' . '<a target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&amp;query=' . $pl['lat'] . ',' . $pl['lng'] . '"><i class="bi bi-geo-alt"></i> Location</a>' . '</div>' : '' ?></td>
        <td><?php if ($wait): ?><span class="badge bg-warning text-dark"><?= $x['status'] === 'awaiting' ? 'Awaiting' : 'Needs correction' ?></span><?php elseif (($x['status'] ?? null) === 'verified'): ?><span class="badge bg-success">Verified</span><?php else: ?><span class="badge bg-light text-dark border">Shop</span><?php endif; ?><?php if ($verifyUrl && !empty($x['proof'])): ?> <a class="small text-nowrap" href="<?= e($verifyUrl . '?pic=' . $x['rc_id']) ?>&amp;w=proof" target="_blank"><i class="bi bi-image"></i> Proof</a><?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <div class="text-center text-muted py-4" id="rcNone"<?= $lines ? ' hidden' : '' ?>><?= $lines ? 'Nothing found' : 'Nothing collected in this period' ?></div>
    <?php if ($L['count'] > count($L['rows'])): ?><div class="small text-muted text-center py-2">The latest <?= count($L['rows']) ?> are shown. Choose a shorter period to see the rest.</div><?php endif; ?></div>

<?php elseif (!$kind): ?>
  <div class="mb-3"><span class="text-muted">Collected · <?= e($R['label']) ?></span><div class="display-6 fw-semibold text-success"><?= $amt($L2['total']) ?></div>
    <?php if ($L2['awaiting'] > 0): ?><span class="badge bg-warning text-dark"><?= $amt($L2['awaiting']) ?> awaiting verification</span>
      <?php if ($verifyUrl): ?><a class="small ms-1" href="<?= $verifyUrl ?>?user=<?= $uid ?>">Verify ›</a><?php endif; ?><?php endif; ?></div>
  <div class="row g-3">
    <div class="col-md-6"><a class="card h-100 text-reset text-decoration-none rc-card" href="<?= $qs(['user' => $uid, 'kind' => 'cash']) ?>"><div class="card-body">
      <div class="text-muted"><i class="bi bi-cash"></i> Cash</div><div class="fs-2 fw-semibold"><?= $amt($L2['cash']) ?></div>
      <div class="small"><span class="text-success">verified <?= $amt($L2['cash_verified']) ?></span> · <span class="text-warning-emphasis">awaiting <?= $amt($L2['cash_awaiting']) ?></span></div>
      <div class="small text-muted mt-1">Cash in hand now <?= $amt($L2['in_hand']) ?><?= $L2['handover_pending'] > 0 ? ' · handed over, to confirm ' . $amt($L2['handover_pending']) : '' ?></div>
    </div></a></div>
    <div class="col-md-6"><a class="card h-100 text-reset text-decoration-none rc-card" href="<?= $qs(['user' => $uid, 'kind' => 'online']) ?>"><div class="card-body">
      <div class="text-muted"><i class="bi bi-phone"></i> Online</div><div class="fs-2 fw-semibold"><?= $amt($L2['online']) ?></div>
      <div class="small"><span class="text-success">verified <?= $amt($L2['online_verified']) ?></span> · <span class="text-warning-emphasis">awaiting <?= $amt($L2['online_awaiting']) ?></span></div>
      <div class="small text-muted mt-1">UPI <?= $amt($L2['upi']) ?> · Cheque <?= $amt($L2['cheque']) ?> · Bank <?= $amt($L2['bank']) ?></div>
    </div></a></div>
  </div>
  <?php if (can('route.cash')): ?><div class="mt-3"><a href="<?= url('admin/route/cash.php') ?>?user=<?= $uid ?>&from=<?= e($from) ?>&to=<?= e($to) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-wallet2"></i> Cash in hand, day by day</a></div><?php endif; ?>

<?php else: $L3 = rc_level_customers($uid, $from, $to, $kind); $other = $kind === 'cash' ? 'online' : 'cash'; $pic = url('admin/route/verify.php') . '?pic='; ?>
  <div class="mb-3"><span class="text-muted"><?= $kind === 'cash' ? 'Cash' : 'Online' ?> · <?= e($R['label']) ?></span>
    <div class="display-6 fw-semibold text-success"><?= $amt(array_sum(array_column($L3, 'collected'))) ?></div></div>
  <?php if (!$L3): ?><div class="alert alert-info">Nothing collected <?= $kind === 'cash' ? 'in cash' : 'online' ?> in this period.</div><?php else: ?>
  <div class="card"><div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>Customer</th><th class="text-end">Due before</th><th class="text-end">Collected</th><th class="text-end">Remaining</th><th>Days overdue</th><th>Status</th><th>Proof</th></tr></thead><tbody>
    <?php foreach ($L3 as $c): ?><tr>
      <td><a class="fw-semibold" href="<?= url('admin/customers/view.php?id=' . $c['customer_id']) ?>"><?= e($c['name']) ?></a>
        <div class="small text-muted"><?= e($c['modes']) ?><?= $c['also'] > 0 ? ' · also paid ' . inr($c['also']) . ' ' . ($other === 'cash' ? 'by cash' : 'online') : '' ?></div></td>
      <td class="text-end"><?= inr($c['due_before']) ?></td>
      <td class="text-end fw-semibold text-success"><?= inr($c['collected']) ?></td>
      <td class="text-end<?= $c['remaining'] > 0.5 ? ' text-danger' : '' ?>"><?= inr($c['remaining']) ?></td>
      <td><?php if ($c['days'] !== null): ?><span class="badge <?= $c['overdue'] ? 'bg-danger' : 'bg-light text-dark border' ?>"><?= (int) $c['days'] ?> days</span><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
      <td><?= $c['awaiting'] ? '<span class="badge bg-warning text-dark">Awaiting</span>' : '<span class="badge bg-success">Verified</span>' ?></td>
      <td><?php if ($verifyUrl): foreach (array_slice($c['ids'], 0, 3) as $i): ?><a href="<?= e($pic . $i) ?>&w=proof" target="_blank"><img src="<?= e($pic . $i) ?>&w=proof" alt="Proof" class="rounded border me-1" style="height:36px;width:48px;object-fit:cover" loading="lazy"></a><?php endforeach; endif; ?></td>
    </tr><?php endforeach; ?>
  </tbody></table></div></div>
  <?php endif; ?>
<?php endif; ?>
<style>.rc-card{transition:box-shadow .15s}.rc-card:hover{box-shadow:0 6px 18px -10px rgba(0,0,0,.35)}
.rc-avatar{width:34px;height:34px;border-radius:50%;background:var(--bs-primary-bg-subtle);color:var(--bs-primary-text-emphasis);display:inline-flex;align-items:center;justify-content:center;font-weight:600}</style>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
