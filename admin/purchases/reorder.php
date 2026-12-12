<?php
// Order sheets: products at / below their reorder level or sold out, by their usual supplier (reorder_rows()). Tick the products,
// set how much, add others by search, and one button per supplier makes the purchase order (or adds to one still open) — its page
// has the order sheet PDF and sends it.   ?supplier_id= one supplier   ?show=out|low   ?sort=stock|sold|last&dir=asc|desc
$PAGE_TITLE = 'Order sheets';
$NAV = 'porders';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/purchase_orders.php';
need('purchases.orders');

if (!purchase_orders_ready()) {
    echo '<div class="alert alert-warning">Purchase orders need the database update (migration V038). Ask your software provider to run it.</div>';
    require_once __DIR__ . '/../../includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sid = (int) post('supplier_id');
    try {
        // all lines in one field: a field each would stop at PHP's max_input_vars (1000)
        $lines = json_decode((string) post('lines'), true);
        if (!is_array($lines)) throw new RuntimeException('The products did not arrive. Please try again.');
        $gst = []; $cost = [];
        $ids = array_filter(array_map(fn($l) => (int) ($l['id'] ?? 0), $lines));
        if ($ids) foreach (all("SELECT id, gst_rate, purchase_price FROM items WHERE " . item_sql('id') . " AND id IN (" . implode(',', $ids) . ")") as $r) { $gst[(int) $r['id']] = (float) $r['gst_rate']; $cost[(int) $r['id']] = (float) $r['purchase_price']; }
        $lines = array_map(fn($l) => ['item_id' => (int) $l['id'], 'qty' => num($l['qty'] ?? 0), 'rate' => can('items.cost') ? num($l['rate'] ?? 0) : $cost[(int) $l['id']], 'gst' => $gst[(int) $l['id']]],
                           array_values(array_filter($lines, fn($l) => isset($gst[(int) ($l['id'] ?? 0)]))));
        if ($sid) party_guard('supplier', $sid);
        $to = (int) post('order_id');
        $newId = $to ? po_add_lines($to, $sid, $lines, (int) $U['id']) : save_purchase_order(['supplier_id' => $sid, 'po_date' => today(), 'lines' => $lines], (int) $U['id']);
        flash(($to ? 'Products added to the order.' : 'Order sheet made.') . ' Open the PDF, or send it to the supplier.');
        redirect('admin/purchases/order.php?id=' . $newId);
    } catch (Throwable $e) { flash(e($e->getMessage()), 'danger'); redirect('admin/purchases/reorder.php'); }
}

$sups = reorder_rows();
$names = array_column(all("SELECT id, name FROM suppliers"), 'name', 'id');
uksort($sups, fn($a, $b) => ($a === 0) <=> ($b === 0) ?: strcasecmp($names[$a] ?? '', $names[$b] ?? ''));   // "no supplier yet" last
$only = (int) get('supplier_id');
if ($only) { party_guard('supplier', $only); $sups = [$only => $sups[$only] ?? []]; }   // also with nothing low: products are added by search
$allSup = all("SELECT id, name FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY " . supplier_last_activity_sql() . " DESC, name");
$openPo = [];
foreach (all("SELECT id, po_no, po_date, supplier_id FROM purchase_orders WHERE status = 'open' ORDER BY id DESC") as $o) $openPo[(int) $o['supplier_id']][] = $o;
$total = array_sum(array_map('count', $sups));
$show = in_array(get('show'), ['out', 'low'], true) ? get('show') : '';
$sort = in_array(get('sort'), ['stock', 'sold', 'last'], true) ? get('sort') : 'last';
$dir = in_array(get('dir'), ['asc', 'desc'], true) ? get('dir') : ($sort === 'stock' ? 'asc' : 'desc');
$qn = fn($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
$seeCost = can('items.cost');
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div><h4 class="mb-0"><i class="bi bi-cart-check"></i> Order sheets</h4>
    <div class="small text-muted">Low and sold-out products by supplier. Tick the products, set how much, and make the order sheet.</div></div>
  <div class="d-flex gap-2"><a class="btn btn-light" href="<?= url('admin/purchases/orders.php') ?>">All orders</a></div>
</div>

<div class="card mb-3"><div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
  <div style="min-width:220px"><select class="form-select form-select-sm js-search" id="osSup" aria-label="Supplier"><option value="">All suppliers</option>
    <?php foreach ($allSup as $s): ?><option value="<?= $s['id'] ?>" <?= $only === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
  <div class="btn-group btn-group-sm" id="osShow" role="group" aria-label="Show">
    <?php foreach (['' => 'All', 'low' => 'Low stock', 'out' => 'Out of stock'] as $k => $l): ?><button type="button" class="btn btn-outline-primary<?= $show === $k ? ' active' : '' ?>" data-show="<?= $k ?>"><?= $l ?></button><?php endforeach; ?></div>
  <input type="search" class="form-control form-control-sm" id="osQ" placeholder="Search in the list…" style="max-width:240px" autocomplete="off">
  <select class="form-select form-select-sm" id="osSort" style="width:auto" aria-label="Sort by">
    <?php foreach (['last-desc' => 'Last sold: newest first', 'last-asc' => 'Last sold: oldest first', 'sold-desc' => 'Sold 30 days: most first', 'sold-asc' => 'Sold 30 days: least first',
                    'stock-asc' => 'In stock: lowest first', 'stock-desc' => 'In stock: highest first'] as $k => $l): ?><option value="<?= $k ?>" <?= $k === "$sort-$dir" ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
</div></div>

<?php if (!$total): ?>
  <div class="card mb-3"><div class="card-body text-center text-muted py-4"><i class="bi bi-emoji-smile fs-2"></i><br>Nothing to reorder — every product is above its reorder level.
    <div class="small mt-2">Set a product's reorder level on its Edit page to get it here when stock runs low.</div></div></div>
<?php endif; ?>

<?php foreach ($sups as $sid => $items): ?>
<form method="post" class="card mb-3 os-form">
  <?= csrf_field() ?>
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <?php if ($sid): ?>
      <input type="hidden" name="supplier_id" value="<?= $sid ?>">
      <a class="fw-semibold" href="<?= url('admin/suppliers/view.php?id=' . $sid) ?>"><i class="bi bi-truck"></i> <span translate="no"><?= e($names[$sid] ?? 'Supplier #' . $sid) ?></span></a>
    <?php else: ?>
      <span class="fw-semibold"><i class="bi bi-question-circle"></i> No supplier yet</span>
      <div style="min-width:220px"><select class="form-select form-select-sm js-search" name="supplier_id" required><option value="">— order from —</option>
        <?php foreach ($allSup as $s): ?><option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <span class="small text-muted me-auto"><span class="os-n"><?= count($items) ?></span> products</span>
    <?php if ($sid && !empty($openPo[$sid])): ?><select class="form-select form-select-sm" name="order_id" style="width:auto" aria-label="Order"><option value="">New order sheet</option>
      <?php foreach ($openPo[$sid] as $o): ?><option value="<?= $o['id'] ?>">Add to <?= e($o['po_no']) ?> (<?= date('d-M', strtotime($o['po_date'])) ?>)</option><?php endforeach; ?></select><?php endif; ?>
    <button class="btn btn-sm btn-primary os-go" disabled><i class="bi bi-file-earmark-text"></i> Make order sheet <span class="os-c"></span></button>
  </div>
  <div class="table-responsive"><table class="table table-sm table-sortable align-middle mb-0" data-no-sort>
    <thead><tr><th style="width:32px"><input type="checkbox" class="form-check-input os-all" title="Select all shown" aria-label="Select all shown"></th><th><?= biz('item') ?></th>
      <th class="num sortable" data-sort="stock" tabindex="0">In stock</th><th class="num">Reorder at</th><th class="num sortable" data-sort="sold" tabindex="0">Sold 30 days</th><th class="sortable" data-sort="last" tabindex="0">Last sold</th><th class="num">On order</th><th style="width:110px">Order qty</th><?php if ($seeCost): ?><th style="width:120px">Rate ₹ <small class="text-muted">before GST</small></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($items as $r): $out = (float) $r['stock_qty'] <= 0; ?>
      <tr data-id="<?= (int) $r['id'] ?>" data-state="<?= $out ? 'out' : 'low' ?>" data-stock="<?= (float) $r['stock_qty'] ?>" data-sold="<?= $r['sold30'] ?>" data-last="<?= e((string) $r['last_sold']) ?>" data-q="<?= e(mb_strtolower($r['name'] . ' ' . $r['part_number'] . ' ' . $r['mfr_part_no'] . ' ' . $r['brand'])) ?>">
        <td><input type="checkbox" class="form-check-input os-pick" aria-label="<?= e($r['name']) ?>"></td>
        <td><a href="<?= url('admin/items/edit.php?id=' . $r['id']) ?>" translate="no"><?= e($r['name']) ?></a><?php if ($r['part_number']): ?> <span class="small text-muted"><?= e($r['part_number']) ?></span><?php endif; ?></td>
        <td class="num <?= $out ? 'text-danger fw-semibold' : 'text-warning' ?>"><?= $qn($r['stock_qty']) ?> <span class="small text-muted"><?= e($r['unit']) ?></span></td>
        <td class="num"><?= (float) $r['reorder_level'] > 0 ? $qn($r['reorder_level']) : '—' ?></td>
        <td class="num"><?= $r['sold30'] > 0 ? $qn($r['sold30']) : '' ?></td>
        <td class="small text-nowrap"><?= $r['last_sold'] ? date('d-M-Y', strtotime($r['last_sold'])) : '—' ?></td>
        <td class="num"><?= (float) $r['on_order'] > 0 ? $qn($r['on_order']) : '' ?></td>
        <td><input class="form-control form-control-sm num os-qty" inputmode="decimal" aria-label="Order qty" value="<?= $qn($r['suggest'] ?: 1) ?>"></td>
        <?php if ($seeCost): ?><td><input class="form-control form-control-sm num os-rate" inputmode="decimal" aria-label="Rate" value="<?= number_format((float) $r['purchase_price'], 2, '.', '') ?>"></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer py-2"><input class="form-control form-control-sm os-add" placeholder="Add another product to this order — type its name or part no." autocomplete="off"></div>
</form>
<?php endforeach; ?>
<p class="small text-muted">Order qty is a suggestion: up to twice the reorder level (no level: the last purchase quantity), or 30 days of sales when that is more, less what is in stock and already on order.<?= $seeCost ? ' The rate is the last purchase price — change it to the agreed price.' : '' ?></p>
<script>
(() => {
  const seeCost = <?= json_encode($seeCost) ?>, forms = [...document.querySelectorAll('.os-form')], Q = document.getElementById('osQ');
  let show = <?= json_encode($show) ?>;
  const rows = f => [...f.querySelectorAll('tbody tr')], visible = f => rows(f).filter(r => !r.hidden), num = v => parseFloat(String(v).replace(/,/g, '')) || 0;
  const picked = f => rows(f).filter(r => r.querySelector('.os-pick').checked);
  function count(f) {
    const n = picked(f).length, v = visible(f), on = v.filter(r => r.querySelector('.os-pick').checked).length, all = f.querySelector('.os-all');
    f.querySelector('.os-go').disabled = !n; f.querySelector('.os-c').textContent = n ? '(' + n + ')' : '';
    all.checked = on > 0 && on === v.length; all.indeterminate = on > 0 && on < v.length;
    rows(f).forEach(r => r.classList.toggle('table-active', r.querySelector('.os-pick').checked));
  }
  // a ticked product always stays in view, whatever the search or the Low / Out filter
  function filter() {
    const words = Q.value.toLowerCase().split(/\s+/).filter(Boolean);
    forms.forEach(f => {
      rows(f).forEach(r => { r.hidden = !r.querySelector('.os-pick').checked && ((show && r.dataset.state !== show) || !words.every(w => r.dataset.q.includes(w))); });
      const n = visible(f).length; f.querySelector('.os-n').textContent = n;
      f.hidden = !n && forms.length > 1; count(f);
    });
  }
  // sort every supplier's list (heading or the Sort box); products without a value (never sold) stay at the end
  const sortBox = document.getElementById('osSort');
  function sortBy(v, keep) {
    const [key, dir] = v.split('-'), up = dir === 'asc' ? 1 : -1;
    sortBox.value = v;
    forms.forEach(f => {
      const val = r => r.dataset[key] ?? '', body = f.querySelector('tbody');
      rows(f).sort((a, b) => {
        const x = val(a), y = val(b);
        if (x === '' || y === '') return (x === '') - (y === '');
        return up * (key === 'last' ? (x < y ? -1 : x > y ? 1 : 0) : num(x) - num(y));
      }).forEach(r => body.appendChild(r));
      f.querySelectorAll('th[data-sort]').forEach(h => {
        const on = h.dataset.sort === key;
        h.classList.toggle('sort-asc', on && up > 0); h.classList.toggle('sort-desc', on && up < 0);
        h.setAttribute('aria-sort', on ? (up > 0 ? 'ascending' : 'descending') : 'none');
      });
    });
    if (keep) setUrl({ sort: key, dir });
  }
  // filter and sort stay in the address: kept on reload and when another supplier is chosen
  function setUrl(o) { const u = new URL(location.href); Object.entries(o).forEach(([k, v]) => v ? u.searchParams.set(k, v) : u.searchParams.delete(k)); history.replaceState(history.state, '', u); }
  sortBox.addEventListener('change', () => sortBy(sortBox.value, true));
  document.querySelectorAll('.os-form th[data-sort]').forEach(h => {
    const go = () => { const k = h.dataset.sort, now = sortBox.value.split('-'); sortBy(k + '-' + (now[0] === k ? (now[1] === 'asc' ? 'desc' : 'asc') : k === 'stock' ? 'asc' : 'desc'), true); };
    h.addEventListener('click', go);
    h.addEventListener('keydown', ev => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); go(); } });
  });
  Q.addEventListener('input', filter);
  document.querySelectorAll('#osShow [data-show]').forEach(b => b.addEventListener('click', () => {
    show = b.dataset.show; document.querySelectorAll('#osShow [data-show]').forEach(x => x.classList.toggle('active', x === b)); setUrl({ show }); filter();
  }));
  document.getElementById('osSup').addEventListener('change', ev => { const u = new URL(location.href); ev.target.value ? u.searchParams.set('supplier_id', ev.target.value) : u.searchParams.delete('supplier_id'); location.href = u.href; });
  forms.forEach(f => {
    f.querySelector('.os-all').addEventListener('change', ev => { visible(f).forEach(r => { r.querySelector('.os-pick').checked = ev.target.checked; }); count(f); });
    f.addEventListener('change', ev => { if (ev.target.matches('.os-pick')) count(f); });
    f.addEventListener('input', ev => { if (ev.target.matches('.os-qty')) { ev.target.closest('tr').querySelector('.os-pick').checked = num(ev.target.value) > 0; count(f); } });   // a quantity typed = ordered
    f.addEventListener('keydown', ev => { if (ev.key === 'Enter' && ev.target.matches('.os-qty, .os-rate, .os-add')) ev.preventDefault(); });
    attachItemSearch(f.querySelector('.os-add'), r => {
      f.querySelector('.os-add').value = '';
      let tr = f.querySelector(`tbody tr[data-id="${r.id}"]`);
      if (!tr) {
        tr = document.createElement('tr'); tr.dataset.id = r.id; tr.dataset.state = ''; tr.dataset.stock = num(r.stock_qty); tr.dataset.q = (r.name + ' ' + (r.part_number || '') + ' ' + (r.brand || '')).toLowerCase();
        tr.innerHTML = `<td><input type="checkbox" class="form-check-input os-pick"></td><td><span translate="no">${escHtml(r.name)}</span> <span class="small text-muted">${escHtml(r.part_number || '')}</span></td>
          <td class="num">${num(r.stock_qty)} <span class="small text-muted">${escHtml(r.unit || '')}</span></td><td></td><td></td><td></td><td></td>
          <td><input class="form-control form-control-sm num os-qty" inputmode="decimal" value="1"></td>${seeCost ? `<td><input class="form-control form-control-sm num os-rate" inputmode="decimal" value="${num(r.purchase_price).toFixed(2)}"></td>` : ''}`;
        f.querySelector('tbody').appendChild(tr);
      }
      tr.hidden = false; tr.querySelector('.os-pick').checked = true; count(f);
      const q = tr.querySelector('.os-qty'); q.focus(); q.select();
    }, { quickAdd: false });
    f.addEventListener('submit', ev => {
      const bad = picked(f).find(r => num(r.querySelector('.os-qty').value) <= 0);
      if (bad) { ev.preventDefault(); const q = bad.querySelector('.os-qty'); q.classList.add('is-invalid'); q.focus(); }
    });
    f.addEventListener('formdata', ev => ev.formData.set('lines', JSON.stringify(picked(f).map(r => ({ id: +r.dataset.id, qty: r.querySelector('.os-qty').value, rate: r.querySelector('.os-rate')?.value || 0 })))));
  });
  sortBy(sortBox.value); filter();
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
