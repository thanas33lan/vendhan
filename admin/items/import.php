<?php
$PAGE_TITLE = 'Import Items';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['csv']['tmp_name'])) {
    $fh = fopen($_FILES['csv']['tmp_name'], 'r');
    $header = fgetcsv($fh);
    $header = array_map(fn($h) => strtolower(trim($h)), $header ?: []);
    $created = $updated = $skipped = 0;
    $errs = [];
    $row = 1;
    while (($data = fgetcsv($fh)) !== false) {
        $row++;
        $r = array_combine($header, array_pad($data, count($header), ''));
        $pn = trim($r['part_number'] ?? $r['partnumber'] ?? '');
        $name = trim($r['name'] ?? '');
        if ($name === '') { $skipped++; $errs[] = "Row $row: missing name"; continue; }
        $fields = [
            'name'           => $name,
            'brand'          => trim($r['brand'] ?? '') ?: null,
            'category'       => trim($r['category'] ?? '') ?: null,
            'hsn_code'       => trim($r['hsn_code'] ?? $r['hsn'] ?? '') ?: null,
            'unit'           => trim($r['unit'] ?? '') ?: 'Nos',
            'gst_rate'       => num($r['gst_rate'] ?? $r['gst'] ?? 18),
            'purchase_price' => num($r['purchase_price'] ?? $r['buy'] ?? 0),
            'sale_price'     => num($r['sale_price'] ?? $r['sell'] ?? 0),
            'mrp'            => num($r['mrp'] ?? 0),
            'reorder_level'  => num($r['reorder_level'] ?? $r['reorder'] ?? 0),
        ];
        // only touch dealer price when the file has that column (older CSVs don't)
        if (array_key_exists('dealer_price', $r) || array_key_exists('dealer', $r)) $fields['dealer_price'] = num($r['dealer_price'] ?? $r['dealer'] ?? 0);
        // optional price_includes_gst column (1/yes): the file's purchase/sale/dealer prices include GST
        if (array_key_exists('price_includes_gst', $r)) {
            $fields['price_includes_gst'] = in_array(strtolower(trim($r['price_includes_gst'])), ['1', 'y', 'yes', 'true'], true) ? 1 : 0;
            if ($fields['price_includes_gst']) {
                foreach (['purchase_price', 'sale_price', 'dealer_price'] as $k) {
                    if (isset($fields[$k])) $fields[$k] = without_gst($fields[$k], $fields['gst_rate']);
                }
            }
        }
        // part_number in the file: our VEN code or the supplier/manufacturer part no. -> update that item; otherwise a new item
        $existing = find_item_by_pn($pn);
        if ($existing) {
            update('items', $fields, 'id = :id', ['id' => $existing['id']]);
            sync_item_code((int) $existing['id']);
            $updated++;
        } else {
            $mfr = $pn !== '' && !preg_match('/^' . ITEM_CODE_PREFIX . '[A-Z0-9]{6}\d{3,}$/', $pn) ? $pn : null;
            $newId = create_item($fields + ['mfr_part_no' => $mfr, 'stock_qty' => 0]);
            $oq = num($r['opening_qty'] ?? $r['stock'] ?? $r['stock_qty'] ?? 0);
            if ($oq != 0) move_stock($newId, $oq, 'opening', 'opening', null, 'CSV import opening stock');
            $created++;
        }
    }
    fclose($fh);
    $report = compact('created', 'updated', 'skipped', 'errs');
}
?>
<h4 class="mb-3">Import Items from CSV</h4>
<?php if ($report): ?>
  <div class="alert alert-success"><?= $report['created'] ?> created, <?= $report['updated'] ?> updated, <?= $report['skipped'] ?> skipped.</div>
  <?php if ($report['errs']): ?><div class="alert alert-warning small"><?= implode('<br>', array_map('e', array_slice($report['errs'], 0, 30))) ?></div><?php endif; ?>
<?php endif; ?>
<div class="card" style="max-width:640px"><div class="card-body">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="mb-3"><label class="form-label">CSV file</label><input type="file" class="form-control" name="csv" accept=".csv" required></div>
    <button class="btn btn-primary">Upload &amp; Import</button>
    <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">Back</a>
  </form>
  <hr>
  <p class="small text-muted mb-1">Expected columns (header row, order flexible):</p>
  <code class="small">part_number, name, brand, category, hsn_code, unit, gst_rate, purchase_price, sale_price, dealer_price, mrp, price_includes_gst, reorder_level, opening_qty</code>
  <p class="small text-muted mt-2">Existing part numbers are updated (stock untouched); new ones are created with <code>opening_qty</code> as opening stock.</p>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
