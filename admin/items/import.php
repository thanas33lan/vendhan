<?php
$PAGE_TITLE = 'Import Items';
$NAV = 'items';
require_once __DIR__ . '/../../includes/header.php';

// example rows (old spare-parts / grocery setups keep their own; any business gets everyday products)
$EXAMPLES = [
    'grocery' => [
        ['TRM-50', '50 GM Turmeric Powder', 'Aachi', 'Masala Powders', '0910', 'Pkt', '5', '9', '12', '11', '15', '1', '20', '100', '8901234567890'],
        ['TRM-100', '100 GM Turmeric Powder', 'Aachi', 'Masala Powders', '0910', 'Pkt', '5', '17', '22', '20', '26', '1', '20', '60', ''],
        ['', '1 KG Ponni Rice', 'Own brand', 'Rice & Grains', '1006', 'Kg', '0', '48', '58', '54', '', '1', '50', '250', ''],
        ['', '1 LTR Sunflower Oil', 'Gold Winner', 'Edible Oil', '1512', 'Pkt', '5', '128', '145', '140', '160', '1', '24', '48', ''],
        ['', '500 GM துவரம் பருப்பு', '', 'Dal & Pulses', '0713', 'Pkt', '5', '62', '75', '70', '', '1', '20', '40', ''],
    ],
    'spares' => [
        ['OIL-5W30-1L', 'Engine Oil 5W30 1L', 'Castrol', 'Engine Oil', '27101980', 'Ltr', '18', '350', '480', '440', '520', '0', '5', '20', ''],
        ['BAT-EXIDE-35', 'Exide Battery 35Ah', 'Exide', 'Battery', '8507', 'Nos', '28', '3200', '4100', '3850', '4500', '0', '2', '4', ''],
        ['TYRE-9010-TVS', 'Tyre 90/90-10', 'TVS Eurogrip', 'Tyre', '4011', 'Nos', '28', '1100', '1450', '1380', '1600', '0', '4', '10', ''],
        ['BRK-PAD-ACT', 'Brake Pad Set Activa', 'Bosch', 'Brakes', '8708', 'Set', '28', '180', '320', '290', '360', '0', '6', '15', ''],
        ['', 'Clutch Cable Splendor', 'Minda', 'Cables', '8714', 'Nos', '18', '95', '150', '135', '170', '0', '10', '25', ''],
    ],
    'general' => [
        ['LED-9W', 'LED Bulb 9W', 'Philips', 'Lighting', '8539', 'Nos', '18', '65', '99', '90', '120', '1', '10', '50', ''],
        ['NB-A4-200', 'Notebook A4 200 pages', 'Classmate', 'Stationery', '4820', 'Nos', '18', '48', '70', '64', '75', '1', '20', '100', '8901234500011'],
        ['USB-C-1M', 'USB-C Cable 1 m', 'boAt', 'Accessories', '8544', 'Nos', '18', '120', '199', '180', '299', '1', '10', '40', ''],
        ['', 'Steel Water Bottle 1 L', 'Milton', 'Household', '7323', 'Nos', '18', '210', '320', '295', '399', '1', '6', '24', ''],
        ['', 'Cotton T-Shirt (M)', '', 'Clothing', '6109', 'Pcs', '5', '180', '299', '260', '', '1', '10', '30', ''],
    ],
][business_type()];
$ex = $EXAMPLES[0];
// columns of the file, in the order of the example file: [column, what it is, example]
$IMPORT_COLS = [
    ['part_number', 'Your code or the supplier / company part no. A row with a code that is already in stock updates that product. Empty = new product, code made automatically.', $ex[0]],
    ['name', 'Product name (required). Tamil names are fine.', $ex[1]],
    ['brand', 'Brand', $ex[2]],
    ['category', 'Category', $ex[3]],
    ['hsn_code', 'HSN code for GST bills', $ex[4]],
    ['unit', 'Unit: Nos, Pkt, Kg, Ltr, Box, Set…', $ex[5]],
    ['gst_rate', 'GST % (0, 5, 12, 18, 28)', $ex[6]],
    ['purchase_price', 'Buying price', $ex[7]],
    ['sale_price', 'Retail selling price', $ex[8]],
    ['dealer_price', ucfirst(strtolower(biz('dealer_price'))) . ' (empty = same as retail)', $ex[9]],
    ['mrp', 'MRP (always including GST)', $ex[10]],
    ['price_includes_gst', '1 = the prices in this row include GST; 0 or empty = before GST', '1'],
    ['reorder_level', 'Show in the reorder list when stock falls to this', $ex[12]],
    ['opening_qty', 'Stock in the shop now (new products only)', $ex[13]],
    ['barcode', 'Barcode printed on the pack (optional)', $ex[14]],
];

// example file to fill in (Excel opens it; UTF-8 mark so Tamil names show correctly)
if (get('sample')) {
    $rows = $EXAMPLES;
    while (ob_get_level()) ob_end_clean();   // header.php buffers the layout: send only the file
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ['grocery' => 'grocery', 'spares' => 'spare-parts', 'general'=> 'products'][business_type()] . '-items-import-example.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_column($IMPORT_COLS, 0), ',', '"', '');
    // HSN and barcode as ="0910": Excel keeps them as text (no lost leading zero, no 8.9E+12)
    $hsnI = array_search('hsn_code', array_column($IMPORT_COLS, 0), true); $bcI = array_search('barcode', array_column($IMPORT_COLS, 0), true);
    foreach ($rows as $r) {
        foreach ([$hsnI, $bcI] as $i) if ($r[$i] !== '') $r[$i] = '="' . $r[$i] . '"';
        fputcsv($out, $r, ',', '"', '');
    }
    fclose($out);
    exit;
}

$report = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['csv']['tmp_name'])) {
    $fh = fopen($_FILES['csv']['tmp_name'], 'r');
    $header = fgetcsv($fh, null, ',', '"', '');
    // Excel "CSV UTF-8" starts with an invisible mark (BOM): without removing it the first column is not found
    $header = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header ?: []);
    $created = $updated = $skipped = 0;
    $errs = [];
    $row = 1;
    while (($data = fgetcsv($fh, null, ',', '"', '')) !== false) {
        $row++;
        if (count(array_filter($data, fn($v) => trim((string) $v) !== '')) === 0) continue;   // empty line
        // ="0910" (Excel text trick) -> 0910
        $data = array_map(fn($v) => preg_match('/^="(.*)"$/s', trim((string) $v), $m) ? $m[1] : $v, $data);
        $r = array_combine($header, array_slice(array_pad($data, count($header), ''), 0, count($header)));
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
        // Excel drops the leading zero of HSN codes (0910 -> 910): HSN codes have an even number of digits
        if ($fields['hsn_code'] !== null && preg_match('/^\d{3}$|^\d{5}$|^\d{7}$/', $fields['hsn_code'])) $fields['hsn_code'] = '0' . $fields['hsn_code'];
        $bc = trim($r['barcode'] ?? '');
        if ($bc !== '' && preg_match('/e\+/i', $bc)) $errs[] = "Row $row: barcode \"$bc\" was changed by Excel (format the column as Text) — barcode not saved";
        elseif ($bc !== '') $fields['barcode'] = $bc;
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
<div class="card" style="max-width:900px"><div class="card-body">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="mb-3"><label class="form-label">CSV file</label><input type="file" class="form-control" name="csv" accept=".csv" required></div>
    <button class="btn btn-primary">Upload &amp; Import</button>
    <a href="<?= url('admin/items/index.php') ?>" class="btn btn-light">Back</a>
  </form>
  <hr>
  <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    <a class="btn btn-outline-primary btn-sm" href="<?= url('admin/items/import.php?sample=1') ?>"><i class="bi bi-download me-1"></i>Download example file</a>
    <span class="small text-muted">Open it in Excel, replace the example rows with your products, save as <b>CSV UTF-8</b> and upload it here.
      Format the <code>hsn_code</code> and <code>barcode</code> columns as <b>Text</b> before typing, so Excel keeps leading zeros and long numbers.</span>
  </div>
  <p class="small text-muted mb-1">Columns (first row = these names, any order; only <code>name</code> is required):</p>
  <div class="table-responsive"><table class="table table-sm small mb-2" data-no-pager data-no-sort>
    <thead><tr><th>Column</th><th>What to type</th><th>Example</th></tr></thead>
    <tbody>
    <?php foreach ($IMPORT_COLS as [$col, $what, $ex]): ?>
      <tr><td translate="no"><code><?= e($col) ?></code></td><td style="white-space:normal"><?= e($what) ?></td><td translate="no"><?= e($ex) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="small text-muted mt-2 mb-0">Existing part numbers are updated (stock untouched); new ones are created with <code>opening_qty</code> as opening stock.</p>
</div></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
