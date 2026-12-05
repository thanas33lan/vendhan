<?php
/** Online shop: orders from the website (status filter, search) and the shop settings. See includes/shop.php. */
$PAGE_TITLE = 'Online Orders';
$NAV = 'shoporders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/shop.php';
need('shop.orders');
if (!shop_ready()) {
    echo '<div class="alert alert-warning">The online shop needs a database update first: run <code>php tools/migrate.php</code> on the server (it takes a backup).</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}
$canSet = can('site.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'settings') {
    if (!$canSet) { flash('Only a login that may manage the website can change the shop settings.', 'danger'); redirect('admin/shop/orders.php'); }
    save_setting('shop_on', post('shop_on') ? '1' : '0');
    save_setting('shop_delivery_charge', (string) max(0, num(post('delivery_charge'))));
    save_setting('shop_free_above', (string) max(0, num(post('free_above'))));
    save_setting('shop_min_order', (string) max(0, num(post('min_order'))));
    save_setting('shop_show_no_stock', post('show_no_stock') ? '1' : '0');
    save_setting('shop_order_no_stock', post('order_no_stock') ? '1' : '0');
    save_setting('shop_need_photo', post('need_photo') ? '1' : '0');
    save_setting('shop_area', mb_substr(trim((string) post('area')), 0, 120));
    $mail = trim((string) post('notify_email'));
    save_setting('shop_notify_email', filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : '');
    flash('Shop settings saved.');
    redirect('admin/shop/orders.php');
}

$status = array_key_exists(get('status'), SHOP_STATUSES) ? get('status') : (get('status') === 'all' ? 'all' : 'open');
$q = trim((string) get('q'));
$where = ['1=1']; $p = [];
if ($status === 'open') $where[] = "o.status NOT IN ('delivered','cancelled')";
elseif ($status !== 'all') { $where[] = 'o.status = :st'; $p['st'] = $status; }
if ($q !== '') { $where[] = '(o.order_no LIKE :q1 OR o.name LIKE :q2 OR o.phone LIKE :q3)'; $p['q1'] = $p['q2'] = $p['q3'] = '%' . $q . '%'; }
$orders = all("SELECT o.*, (SELECT COUNT(*) FROM web_order_items wi WHERE wi.order_id = o.id) AS n_lines, inv.invoice_no
               FROM web_orders o LEFT JOIN invoices inv ON inv.id = o.invoice_id
               WHERE " . implode(' AND ', $where) . " ORDER BY o.id DESC LIMIT 300", $p);
$counts = array_column(all("SELECT status, COUNT(*) n FROM web_orders GROUP BY status"), 'n', 'status');
$o = shop_opts();
$photoStats = one("SELECT COUNT(*) AS total, SUM(EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)) AS with_photo FROM items i WHERE " . shop_where(array_merge($o, ['need_photo' => false, 'show_no_stock' => true])));
?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
  <h4 class="mb-0">Online Orders <span class="text-muted fs-6">· cash on delivery</span></h4>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="<?= url('shop.php') ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i> Open the shop</a>
    <?php if ($canSet): ?><button class="btn btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#shopSet"><i class="bi bi-gear"></i> Shop settings</button><?php endif; ?>
  </div>
</div>

<?php if (!shop_on()): ?><div class="alert alert-warning py-2"><i class="bi bi-pause-circle"></i> The shop is <b>closed</b> — visitors do not see it. Open it in Shop settings.</div><?php endif; ?>

<?php if ($canSet): ?>
<div class="collapse mb-3" id="shopSet"><div class="card"><div class="card-body">
  <form method="post" class="row g-3">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="shop_on" id="sOn"<?= shop_on() ? ' checked' : '' ?>>
      <label class="form-check-label fw-semibold" for="sOn">Shop is open on the website</label></div></div>
    <div class="col-md-3"><label class="form-label">Delivery charge ₹</label><input class="form-control" name="delivery_charge" inputmode="decimal" value="<?= e((string) $o['delivery_charge']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Free delivery from ₹</label><input class="form-control" name="free_above" inputmode="decimal" value="<?= e((string) $o['free_above']) ?>"><div class="form-text">0 = never free</div></div>
    <div class="col-md-3"><label class="form-label">Smallest order ₹</label><input class="form-control" name="min_order" inputmode="decimal" value="<?= e((string) $o['min_order']) ?>"></div>
    <div class="col-md-3"><label class="form-label">Email for new orders</label><input class="form-control" name="notify_email" type="email" value="<?= e((string) setting('shop_notify_email', '')) ?>" placeholder="<?= e((string) setting('company_email', '')) ?: 'company email' ?>"></div>
    <div class="col-md-6"><label class="form-label">Delivery area (shown to buyers)</label><input class="form-control" name="area" maxlength="120" value="<?= e($o['area']) ?>" placeholder="e.g. We deliver in Chennai and nearby towns"></div>
    <div class="col-md-6">
      <div class="form-check"><input class="form-check-input" type="checkbox" name="show_no_stock" id="sNs"<?= $o['show_no_stock'] ? ' checked' : '' ?>><label class="form-check-label" for="sNs">List out-of-stock products (buyers can ask on WhatsApp)</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="order_no_stock" id="sOns"<?= $o['order_no_stock'] ? ' checked' : '' ?>><label class="form-check-label" for="sOns">Allow ordering out-of-stock products</label></div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="need_photo" id="sNp"<?= $o['need_photo'] ? ' checked' : '' ?>><label class="form-check-label" for="sNp">List only products that have a photo</label></div>
    </div>
    <div class="col-12 text-muted small">Prices on the website are the <b>MRP</b> (incl. GST); a product without an MRP shows its retail price incl. GST.
      Products with a photo: <b><?= (int) $photoStats['with_photo'] ?></b> of <?= (int) $photoStats['total'] ?> — <a href="<?= url('admin/shop/photos.php') ?>">Product Photos</a>.</div>
    <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> Save settings</button></div>
  </form>
</div></div></div>
<?php endif; ?>

<div class="card mb-3"><div class="card-body py-2">
  <form class="row g-2 align-items-center">
    <div class="col-md-4"><input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Order no., name or phone"></div>
    <div class="col-md-8 d-flex flex-wrap gap-1">
      <?php foreach (['open' => 'Open', 'all' => 'All'] + array_map(fn($s) => $s[0], SHOP_STATUSES) as $k => $l): ?>
      <button class="btn btn-sm <?= $status === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" name="status" value="<?= $k ?>"><?= e($l) ?><?php if (isset($counts[$k])): ?> <span class="badge bg-light text-dark"><?= (int) $counts[$k] ?></span><?php endif; ?></button>
      <?php endforeach; ?>
    </div>
  </form>
</div></div>

<div class="card">
  <div class="table-responsive">
    <table class="table table-sm table-hover mb-0">
      <thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Phone</th><th class="num">Items</th><th class="num">Total</th><th>Status</th><th>Bill</th><th class="no-sort"></th></tr></thead>
      <tbody>
      <?php foreach ($orders as $r): ?>
        <tr<?= $r['status'] === 'new' ? ' class="table-warning"' : '' ?>>
          <td><a class="fw-semibold" href="<?= url('admin/shop/order.php?id=' . $r['id']) ?>"><?= e($r['order_no']) ?></a></td>
          <td class="text-nowrap"><?= e(date('d-M-Y g:i A', strtotime($r['created_at']))) ?></td>
          <td><?= e($r['name']) ?><?= $r['customer_id'] ? ' <i class="bi bi-person-check text-success" title="Existing customer"></i>' : '' ?><br><small class="text-muted"><?= e(mb_strimwidth((string) $r['address'], 0, 60, '…')) ?></small></td>
          <td><a href="tel:<?= e($r['phone']) ?>"><?= e($r['phone']) ?></a></td>
          <td class="num"><?= (int) $r['n_lines'] ?></td>
          <td class="num fw-semibold"><?= money($r['total']) ?></td>
          <td><?= shop_status_badge($r['status']) ?></td>
          <td><?= $r['invoice_id'] ? '<a href="' . url('admin/invoices/view.php?id=' . $r['invoice_id']) . '">' . e((string) $r['invoice_no']) . '</a>' : '<span class="text-muted">—</span>' ?></td>
          <td><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/shop/order.php?id=' . $r['id']) ?>">Open</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$orders): ?><tr><td colspan="9" class="text-center text-muted py-4">No orders here yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
