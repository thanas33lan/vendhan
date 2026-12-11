<?php
/**
 * Route collection → Discounts (V061): discount % from MRP per customer, optionally per brand or product.
 * The number is always a percentage: 20 = 20 % off the MRP of every unit (no % sign needed, never rupees).
 * Most specific wins: product > brand > customer > the product's own dealer price (MRP − %). Route users only see it.
 *   ?c=<customer>  rules of one customer    ?find=<text>  JSON customers    ?item=<text>  JSON products
 */
$PAGE_TITLE = 'Discounts';
$NAV = 'route_discounts';
require_once __DIR__ . '/../../includes/header.php';
need('route.discounts');

if (!route_ready()) {
    echo '<div class="alert alert-warning">Discounts need the database update (migration V061). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

if (isset($_GET['find']) || isset($_GET['item'])) {   // searches for the pickers
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    if (isset($_GET['find'])) {
        $t = '%' . trim((string) get('find')) . '%';
        exit(json_encode(all("SELECT id, name, phone FROM customers WHERE active = 1 AND (name LIKE ? OR phone LIKE ?) ORDER BY name LIMIT 30", [$t, $t]), JSON_UNESCAPED_UNICODE));
    }
    $t = '%' . trim((string) get('item')) . '%';
    exit(json_encode(all("SELECT id, name, part_number, brand, mrp FROM items WHERE active = 1 AND (name LIKE ? OR part_number LIKE ? OR mfr_part_no LIKE ?) ORDER BY name LIMIT 30", [$t, $t, $t]), JSON_UNESCAPED_UNICODE));
}

/** "20", "20%", "12.5 %" → 20 / 12.5; '' → null. */
$pctIn = function ($v): ?float {
    $v = trim(str_replace('%', '', (string) $v));
    if ($v === '') return null;
    if (!is_numeric($v)) throw new RuntimeException(__('Type the discount as a number, e.g. 20 for 20 %.'));
    return (float) $v;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $cid = (int) post('customer_id');
    try {
        if (!one("SELECT id FROM customers WHERE id = ?", [$cid])) throw new RuntimeException(__('Pick the customer.'));
        $level = (string) post('level');
        $brand = $level === 'brand' ? trim((string) post('brand')) : '';
        $itemId = $level === 'item' ? (int) post('item_id') : 0;
        if ($level === 'brand' && $brand === '') throw new RuntimeException(__('Pick the brand.'));
        if ($level === 'item' && !one("SELECT id FROM items WHERE id = ?", [$itemId])) throw new RuntimeException(__('Pick the product.'));
        if (post('action') === 'del') { route_discount_set($cid, $brand, $itemId, null); flash(__('Discount removed.'), 'warning'); }
        else {
            $pct = $pctIn(post('pct'));
            if ($pct === null) throw new RuntimeException(__('Type the discount %.'));
            route_discount_set($cid, $brand, $itemId, $pct, (int) $U['id']);
            flash(__('Discount saved.'));
        }
    } catch (RuntimeException $e) { flash(e($e->getMessage()), 'danger'); }
    redirect('admin/route/discounts.php' . ($cid ? '?c=' . $cid : ''));
}

$fc = (int) get('c');
$custName = $fc ? (string) scalar("SELECT name FROM customers WHERE id = ?", [$fc]) : '';
$rules = all("SELECT d.*, c.name AS cname, i.name AS iname, i.part_number, i.mrp
              FROM route_discounts d JOIN customers c ON c.id = d.customer_id LEFT JOIN items i ON i.id = d.item_id
              " . ($fc ? 'WHERE d.customer_id = ' . $fc : '') . " ORDER BY c.name, d.item_id > 0, d.brand <> '', d.brand, i.name LIMIT 1000");
$byCust = [];
foreach ($rules as $r) $byCust[(int) $r['customer_id']][] = $r;
$brands = array_column(all("SELECT DISTINCT brand FROM items WHERE brand IS NOT NULL AND brand <> '' ORDER BY brand"), 'brand');
// "Check a product": which rule wins
$chk = null;
if ((int) get('cc') && (int) get('ci')) {
    $chk = route_discount_rule((int) get('cc'), (int) get('ci'));
    $chk['cname'] = (string) scalar("SELECT name FROM customers WHERE id = ?", [(int) get('cc')]);
    $chk['iname'] = (string) scalar("SELECT name FROM items WHERE id = ?", [(int) get('ci')]);
}
$fromLbl = ['item' => 'this product\'s discount', 'brand' => 'the brand discount', 'customer' => 'the customer\'s discount',
            'dealer' => 'the product\'s own dealer price', 'none' => 'no discount set'];
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h4 class="mb-0"><i class="bi bi-percent"></i> Discounts</h4>
</div>
<div class="alert alert-light border small">
  <i class="bi bi-info-circle"></i> Type the discount as a number: <strong>20</strong> means <strong>20 % off the MRP</strong> of every unit — no % sign needed, never rupees.
  Most specific wins: <strong>product</strong> › <strong>brand</strong> › <strong>customer</strong> › the product's own <?= e(strtolower(biz('dealer_price'))) ?> (its % below MRP).
  Route users see the % but cannot change it.
</div>

<div class="row g-3">
  <div class="col-lg-5">
    <form method="post" class="card mb-3"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <h6 class="mb-3">Set a discount</h6>
      <label class="form-label small mb-1">Customer</label>
      <select class="mb-2" name="customer_id" id="dcCust" required placeholder="Type a customer name or phone">
        <?php if ($fc): ?><option value="<?= $fc ?>" selected><?= e($custName) ?></option><?php endif; ?></select>
      <div class="btn-group w-100 mb-2" role="group">
        <?php foreach (['customer' => 'All products', 'brand' => 'One brand', 'item' => 'One product'] as $lv => $ll): ?>
        <input type="radio" class="btn-check" name="level" value="<?= $lv ?>" id="lv<?= $lv ?>" <?= $lv === 'customer' ? 'checked' : '' ?>>
        <label class="btn btn-outline-secondary btn-sm" for="lv<?= $lv ?>"><?= $ll ?></label>
        <?php endforeach; ?>
      </div>
      <div class="mb-2 dc-brand" hidden><select class="form-select js-search" name="brand" data-placeholder="Pick the brand"><option value=""></option>
        <?php foreach ($brands as $b): ?><option><?= e($b) ?></option><?php endforeach; ?></select></div>
      <div class="mb-2 dc-item" hidden><select name="item_id" id="dcItem" placeholder="Type a product name or part number"></select></div>
      <label class="form-label small mb-1">Discount from MRP</label>
      <div class="input-group mb-3" style="max-width:200px"><input class="form-control" name="pct" inputmode="decimal" placeholder="e.g. 20" required><span class="input-group-text">%</span></div>
      <button class="btn btn-primary w-100"><i class="bi bi-check2"></i> Save discount</button>
    </div></form>

    <form method="get" class="card"><div class="card-body">
      <h6 class="mb-1">Check a product</h6>
      <p class="small text-muted mb-2">What a route user will see for this customer and product.</p>
      <select class="mb-2" name="cc" id="ckCust" required placeholder="Customer"><?php if ($chk): ?><option value="<?= (int) get('cc') ?>" selected><?= e($chk['cname']) ?></option><?php endif; ?></select>
      <select class="mb-2" name="ci" id="ckItem" required placeholder="Product"><?php if ($chk): ?><option value="<?= (int) get('ci') ?>" selected><?= e($chk['iname']) ?></option><?php endif; ?></select>
      <button class="btn btn-outline-primary btn-sm">Check</button>
      <?php if ($chk): ?>
      <div class="mt-3 p-2 rounded bg-body-tertiary">
        MRP <?= inr($chk['mrp']) ?> · −<?= rtrim(rtrim(number_format($chk['pct'], 2), '0'), '.') ?> % → <strong><?= inr(route_discount_rate($chk['mrp'], $chk['pct'])) ?></strong>
        <div class="small text-muted">From <?= e($fromLbl[$chk['from']]) ?>.</div>
      </div>
      <?php endif; ?>
    </div></form>
  </div>

  <div class="col-lg-7">
    <div class="card"><div class="card-body">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h6 class="mb-0"><?= $fc ? e($custName) : 'All discounts' ?> <span class="badge text-bg-light"><?= count($rules) ?></span></h6>
        <?php if ($fc): ?><a class="btn btn-sm btn-link" href="?">Show all customers</a><?php endif; ?>
      </div>
      <?php if (!$rules): ?>
      <p class="text-muted small mb-0">No discounts set<?= $fc ? ' for this customer' : '' ?>. Until you set one, a route user sees each product's own <?= e(strtolower(biz('dealer_price'))) ?> as its % below MRP.</p>
      <?php endif; ?>
      <?php foreach ($byCust as $cid => $list): ?>
      <div class="border rounded mb-2">
        <div class="px-3 py-2 bg-body-tertiary fw-semibold d-flex justify-content-between"><a href="?c=<?= $cid ?>" translate="no"><?= e($list[0]['cname']) ?></a><span class="small text-muted fw-normal"><?= count($list) ?> rule(s)</span></div>
        <table class="table table-sm align-middle mb-0">
          <?php foreach ($list as $r): $lv = $r['item_id'] > 0 ? 'item' : ($r['brand'] !== '' ? 'brand' : 'customer'); ?>
          <tr>
            <td class="ps-3"><?php if ($lv === 'item'): ?><i class="bi bi-box-seam"></i> <span translate="no"><?= e($r['iname'] ?? '?') ?></span><div class="small text-muted"><?= e($r['part_number'] ?? '') ?> · MRP <?= inr((float) $r['mrp']) ?></div>
              <?php elseif ($lv === 'brand'): ?><i class="bi bi-tag"></i> Brand: <span translate="no"><?= e($r['brand']) ?></span>
              <?php else: ?><i class="bi bi-person"></i> All products<?php endif; ?></td>
            <td style="width:190px">
              <form method="post" class="d-flex gap-1 m-0"><?= csrf_field() ?><input type="hidden" name="action" value="save">
                <input type="hidden" name="customer_id" value="<?= $cid ?>"><input type="hidden" name="level" value="<?= $lv ?>">
                <input type="hidden" name="brand" value="<?= e($r['brand']) ?>"><input type="hidden" name="item_id" value="<?= (int) $r['item_id'] ?>">
                <div class="input-group input-group-sm"><input class="form-control" name="pct" inputmode="decimal" value="<?= rtrim(rtrim($r['pct'], '0'), '.') ?>" required aria-label="Discount %"><span class="input-group-text">%</span></div>
                <button class="btn btn-sm btn-outline-primary" title="Save"><i class="bi bi-check2"></i></button>
              </form>
            </td>
            <td style="width:44px">
              <form method="post" class="m-0" onsubmit="return confirm(<?= e(json_encode(__('Remove this discount?'))) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="del">
                <input type="hidden" name="customer_id" value="<?= $cid ?>"><input type="hidden" name="level" value="<?= $lv ?>">
                <input type="hidden" name="brand" value="<?= e($r['brand']) ?>"><input type="hidden" name="item_id" value="<?= (int) $r['item_id'] ?>">
                <button class="btn btn-sm btn-outline-danger" title="Remove" aria-label="Remove"><i class="bi bi-x-lg"></i></button></form>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>
      <?php endforeach; ?>
    </div></div>
  </div>
</div>
<?php
$FOOT_JS = ($FOOT_JS ?? '') . '<script>
(() => {
  if (!window.TomSelect) return;
  const T = s => (window.t ? window.t(s) : s);
  const remote = (sel, param, label, sub) => new TomSelect(sel, {
    valueField: "id", labelField: label, searchField: [label, "phone", "part_number"], maxOptions: 30, loadThrottle: 250, preload: false,
    load: (q, cb) => fetch(location.pathname + "?" + param + "=" + encodeURIComponent(q)).then(r => r.json()).then(cb).catch(() => cb()),
    render: { option: (d, esc) => `<div><span translate="no">${esc(d[label])}</span><div class="small text-muted">${esc(sub(d))}</div></div>`,
              no_results: () => `<div class="no-results">${T("No match")}</div>` },
  });
  const custSub = d => d.phone || "", itemSub = d => [d.part_number, d.brand, d.mrp ? "MRP ₹" + d.mrp : ""].filter(Boolean).join(" · ");
  remote("#dcCust", "find", "name", custSub); remote("#ckCust", "find", "name", custSub);
  remote("#dcItem", "item", "name", itemSub); remote("#ckItem", "item", "name", itemSub);
  const lv = () => document.querySelector("input[name=level]:checked").value;
  const show = () => { document.querySelector(".dc-brand").hidden = lv() !== "brand"; document.querySelector(".dc-item").hidden = lv() !== "item"; };
  document.querySelectorAll("input[name=level]").forEach(r => r.addEventListener("change", show)); show();
})();
</script>';
require_once __DIR__ . '/../../includes/footer.php';
