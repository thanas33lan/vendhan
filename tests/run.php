<?php
/**
 * Tests for photo-based purchase entry and the shared purchase save.
 * Uses a throwaway database `vendhan_test` (re-created on every run) and a temp
 * folder for photos. Never touches the live `vendhan` database. Makes no API calls.
 *
 *   php tests/run.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('DB_NAME', 'vendhan_test');
define('ANTHROPIC_API_KEY', '');
$storage = sys_get_temp_dir() . '/vendhan_test_bills_' . getmypid();
@mkdir($storage, 0700, true);
define('BILL_STORAGE_DIR', $storage);
define('INVOICE_PDF_DIR', $storage . '/invoices');
$_SERVER['DOCUMENT_ROOT'] = '/var/www';

require __DIR__ . '/../config/config.php';
// (Re)create the test database from the real schema.
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test');
$root->exec('CREATE DATABASE vendhan_test CHARACTER SET utf8mb4');
$root->exec('USE vendhan_test');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
$root = null;

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/bill_scan.php';
require __DIR__ . '/../includes/invoice_pdf.php';
require __DIR__ . '/../includes/gst_report.php';

/* ---------------------------------------------------------------- tiny harness */
$pass = 0; $fail = 0; $current = '';
function test(string $name, callable $fn): void
{
    global $pass, $fail, $current;
    $current = $name;
    try { $fn(); echo "  ok   $name\n"; $pass++; }
    catch (Throwable $e) { echo "  FAIL $name\n       " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
function ok($cond, string $msg = 'assertion failed'): void { if (!$cond) throw new Exception($msg); }
function eq($a, $b, string $msg = ''): void { if ($a != $b) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true)); }
function throws(string $class, callable $fn, ?string $contains = null): Throwable
{
    try { $fn(); } catch (Throwable $e) {
        if (!$e instanceof $class) throw new Exception("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        if ($contains !== null && stripos($e->getMessage(), $contains) === false) throw new Exception("message '{$e->getMessage()}' lacks '$contains'");
        return $e;
    }
    throw new Exception("expected $class, nothing thrown");
}
function counts(): array
{
    $o = [];
    foreach (['purchases', 'purchase_items', 'items', 'suppliers', 'supplier_payments', 'stock_movements'] as $t) $o[$t] = (int) scalar("SELECT COUNT(*) FROM $t");
    $o['stock_sum'] = (float) scalar("SELECT COALESCE(SUM(stock_qty),0) FROM items");
    return $o;
}
function tmp_file(string $bytes): array
{
    $p = tempnam(sys_get_temp_dir(), 'up');
    file_put_contents($p, $bytes);
    return ['name' => 'whatever.jpg', 'type' => 'image/jpeg', 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}
function png_bytes(int $w, int $h): string
{
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagestring($im, 5, 10, 10, bin2hex(random_bytes(8)), 0);   // every test photo unique
    ob_start(); imagepng($im); return ob_get_clean();
}
function new_draft(): array
{
    $st = bill_store_upload(tmp_file(png_bytes(800, 600)), false);
    $id = insert('purchase_bill_drafts', ['image_file' => $st['file'], 'image_sha256' => $st['sha256'], 'status' => 'extracted', 'extracted_json' => '{}']);
    return load_bill_draft($id);
}
function form(array $over = []): array
{
    return array_replace_recursive([
        'supplier_choice' => '', 'new_supplier' => ['name' => '', 'gstin' => '', 'phone' => '', 'address' => ''],
        'bill_no' => 'B-100', 'bill_date' => '2026-11-01', 'notes' => '', 'other_charges' => 0.0, 'paid_amount' => 0.0, 'pay_mode' => 'Cash',
        'bill_subtotal' => null, 'bill_gst' => null, 'bill_total' => null, 'lines' => [],
        'confirm_totals' => false, 'confirm_duplicate' => false, 'confirm_review' => true,
    ], $over);
}
function line(array $over = []): array
{
    return $over + ['pn' => 'X1', 'name' => 'Part', 'hsn' => '', 'qty' => 1.0, 'rate' => 100.0, 'gst' => 18.0, 'sell' => 0.0, 'mrp' => 0.0, 'match' => '', 'flags' => [], 'note' => ''];
}

// fixtures
$supA = insert('suppliers', ['name' => 'Sri Murugan Auto Agencies', 'gstin' => '33ABCDE1234F1Z5', 'phone' => '9876543210']);
$supB = insert('suppliers', ['name' => 'Murugan Auto Spares', 'gstin' => '33ZZZZZ9999Z1Z9', 'phone' => '9000000001']);
$supC = insert('suppliers', ['name' => 'Kaveri Motors Pvt Ltd', 'gstin' => null, 'phone' => '0427-2223334']);
$itOil = insert('items', ['part_number' => 'OF-1001', 'name' => 'Oil Filter Splendor', 'gst_rate' => 18, 'stock_qty' => 5]);
$itBrk = insert('items', ['part_number' => 'BP 2002', 'name' => 'Brake Shoe Pulsar', 'gst_rate' => 28, 'stock_qty' => 0]);
$itA1  = insert('items', ['part_number' => 'AB-12', 'name' => 'Air filter', 'gst_rate' => 18]);
$itA2  = insert('items', ['part_number' => 'A-B12', 'name' => 'Air filter element', 'gst_rate' => 18]);

echo "Upload validation\n";
test('rejects missing file', fn() => throws(BillUploadError::class, fn() => bill_store_upload(null, false), 'Choose or take'));
test('rejects PHP size-limit error with a size message', fn() => throws(BillUploadError::class,
    fn() => bill_store_upload(['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => ''], false), 'too large'));
test('rejects non-image content even when named .jpg', fn() => throws(BillUploadError::class,
    fn() => bill_store_upload(tmp_file("<?php echo 'hi';"), false), 'not a JPG'));
test('rejects GIF (not an accepted type)', function () {
    $im = imagecreatetruecolor(400, 400); ob_start(); imagegif($im); $g = ob_get_clean();
    throws(BillUploadError::class, fn() => bill_store_upload(tmp_file($g), false), 'not a JPG');
});
test('rejects a tiny image', fn() => throws(BillUploadError::class, fn() => bill_store_upload(tmp_file(png_bytes(100, 80)), false), 'too small'));
test('rejects an empty file', fn() => throws(BillUploadError::class, fn() => bill_store_upload(tmp_file(''), false), 'empty'));
test('rejects a non-uploaded file in web mode', fn() => throws(BillUploadError::class, fn() => bill_store_upload(tmp_file(png_bytes(400, 400))), 'did not complete'));
test('stores valid PNG as re-encoded JPEG with random name, outside web root', function () {
    $r = bill_store_upload(tmp_file(png_bytes(3000, 1000)), false);
    ok(preg_match('/^bill_\d{8}_[a-f0-9]{32}\.jpg$/', $r['file']), 'name pattern');
    $p = bill_image_path($r['file']);
    ok($p && str_starts_with($p, BILL_STORAGE_DIR), 'stored in private dir');
    eq((new finfo(FILEINFO_MIME_TYPE))->file($p), 'image/jpeg', 'mime');
    eq(getimagesize($p)[0], BILL_MAX_SIDE, 'scaled to max side');
    eq(hash_file('sha256', $p), $r['sha256']);
    eq(substr(sprintf('%o', fileperms($p)), -4), '0640', 'perms');
});
function pdf_bill_bytes(int $pages): string
{
    require_once APP_ROOT . '/vendor/autoload.php';
    $html = implode('<div style="page-break-after:always"></div>', array_map(fn($n) => "<h1>TAX INVOICE page $n</h1><p>" . bin2hex(random_bytes(8)) . '</p>', range(1, $pages)));
    $d = new \Dompdf\Dompdf(); $d->loadHtml($html); $d->setPaper('A4'); $d->render();
    return $d->output();
}
test('stores a PDF bill: the PDF kept, plus a JPEG of all its pages', function () {
    $pdf = pdf_bill_bytes(2);
    $r = bill_store_upload(tmp_file($pdf), false);
    ok($r['pdf'], 'flagged as pdf');
    $p = bill_image_path($r['file']);
    eq((new finfo(FILEINFO_MIME_TYPE))->file($p), 'image/jpeg', 'screen copy is a JPEG');
    [$w, $h] = getimagesize($p);
    ok($h > $w * 2, 'two pages stacked');
    eq(file_get_contents(bill_pdf_path($r['file'])), $pdf, 'original PDF kept as uploaded');
    eq($r['sha256'], hash('sha256', $pdf), 'hash is of the PDF');
    $sent = null;
    bill_extract($p, function ($bytes, $type) use (&$sent) { $sent = [$bytes, $type]; return ['readable' => true, 'lines' => []]; });
    eq($sent, [$pdf, 'application/pdf'], 'the PDF itself goes to the reader');
    bill_delete_files($r['file']);
    ok(!is_file($p) && bill_pdf_path($r['file']) === null, 'discard removes both files');
});
test('a photo is still sent as a JPEG', function () {
    $d = new_draft(); $t = null;
    bill_extract(bill_image_path($d['image_file']), function ($b, $type) use (&$t) { $t = $type; return ['readable' => true, 'lines' => []]; });
    eq($t, 'image/jpeg');
    eq(bill_pdf_path($d['image_file']), null);
});
test('rejects a PDF with too many pages', fn() => throws(BillUploadError::class,
    fn() => bill_store_upload(tmp_file("%PDF-1.4\n" . str_repeat("<< /Type /Page >>\n", BILL_PDF_MAX_PAGES + 1) . "%%EOF"), false), 'pages'));
test('rejects a broken PDF with a clear message', fn() => throws(BillUploadError::class,
    fn() => bill_store_upload(tmp_file("%PDF-1.4\n<< /Type /Page >> garbage %%EOF"), false), 'PDF'));
test('image path rejects traversal / foreign names', function () {
    ok(bill_image_path('../../etc/passwd') === null);
    ok(bill_image_path('logo.png') === null);
    ok(bill_image_path('bill_20261106_' . str_repeat('a', 32) . '.jpg') === null, 'non-existent');
});
test('setup check flags storage inside the web root', function () {
    $p = bill_scan_setup_problems();
    ok(!array_filter($p, fn($x) => str_contains($x, 'inside the public')), 'temp dir is fine');
});

echo "Extraction normalisation (uncertain / missing data)\n";
test('missing supplier, bill no, date and total become questions', function () {
    $d = bill_normalize(['readable' => true, 'supplier' => [], 'lines' => [], 'bill_date' => '31/02/2026', 'confidence' => []]);
    ok($d['bill_date'] === null, 'invalid date dropped');
    $q = implode("\n", $d['questions']);
    foreach (['Which supplier', 'bill number', 'bill date', 'grand total', 'No item lines'] as $w) ok(stripos($q, $w) !== false, "question about $w");
});
test('low confidence bill number asks for a check', function () {
    $d = bill_normalize(['readable' => true, 'supplier' => ['name' => 'X'], 'bill_no' => 'A1', 'bill_date' => '2026-11-01', 'bill_total' => 10,
        'confidence' => ['supplier' => 'high', 'bill_no' => 'low', 'bill_date' => 'high', 'totals' => 'high'], 'lines' => [['part_number' => 'P', 'qty' => 1, 'unit_rate' => 10, 'gst_rate' => 18, 'confidence' => 'high']]]);
    ok(str_contains(implode(' ', $d['questions']), 'check the bill number'));
});
test('unreadable photo is reported', function () {
    $d = bill_normalize(['readable' => false, 'problem' => 'too blurred']);
    ok(str_contains($d['questions'][0], 'too blurred'));
});
test('line flags: missing qty, unusual GST, amount mismatch; discount gives net rate', function () {
    $d = bill_normalize(['readable' => true, 'lines' => [
        ['part_number' => 'A', 'description' => 'a', 'qty' => null, 'unit_rate' => 50, 'gst_rate' => 18, 'confidence' => 'high'],
        ['part_number' => 'B', 'description' => 'b', 'qty' => 2, 'unit_rate' => 100, 'gst_rate' => 17, 'taxable_amount' => 200, 'confidence' => 'high'],
        ['part_number' => 'C', 'description' => 'c', 'qty' => 2, 'unit_rate' => 100, 'gst_rate' => 18, 'taxable_amount' => 150, 'confidence' => 'high'],
        ['part_number' => 'D', 'description' => 'd', 'qty' => 4, 'unit_rate' => 100, 'discount_percent' => 10, 'gst_rate' => 28, 'confidence' => 'high'],
    ]]);
    [$a, $b, $c, $dd] = $d['lines'];
    ok(in_array('quantity missing', $a['flags']) && $a['confidence'] === 'low');
    ok(in_array('unusual GST % 17', $b['flags']));
    ok((bool) array_filter($c['flags'], fn($f) => str_contains($f, 'does not match')));
    eq($dd['rate'], 90.0, 'net rate after 10% discount'); eq($dd['flags'], []);
});
test('round-off folded into other charges with a note', function () {
    $d = bill_normalize(['readable' => true, 'other_charges' => 50, 'round_off' => -0.4, 'lines' => []]);
    eq($d['other_total'], 49.6);
    ok(str_contains(implode(' ', $d['questions']), 'Round-off'));
});
test('hand-written estimate: old balance (O/B) kept out of this bill\'s total; GST 0 amounts stay as written', function () {
    $L = fn($n, $q, $a) => ['description' => $n, 'qty' => $q, 'unit_rate' => $a / $q, 'gst_rate' => 0, 'taxable_amount' => $a, 'line_total' => $a, 'confidence' => 'medium'];
    $lines = [$L('20/40 350ML', 20, 1300), $L('20/40 1/2 LT', 20, 1840), $L('20/40 1 LT POT', 5, 875), $L('90 GEAR 1 LT', 5, 925),
              $L('90 GEAR 1/2 LT', 5, 475), $L('2T 1 LT CAN', 5, 950), $L('LOOSE OIL', 50, 7750)];
    $d = bill_normalize(['readable' => true, 'lines' => $lines, 'bill_total' => 112115, 'old_balance' => 98000]);
    eq($d['old_balance'], 98000.0); eq($d['bill_total'], 14115.0, 'total read with the O/B in it: O/B taken out');
    eq($d['lines'][0]['rate'], 65.0); eq($d['lines'][0]['gst'], 0.0); eq($d['lines'][6]['qty'], 50.0);
    $d = bill_normalize(['readable' => true, 'lines' => $lines, 'bill_total' => 14115, 'old_balance' => 98000]);
    eq($d['bill_total'], 14115.0, 'total already without the O/B: unchanged');
    $d = bill_normalize(['readable' => true, 'lines' => $lines, 'bill_total' => 14115, 'old_balance' => 0]);
    eq($d['old_balance'], null, 'zero = no old balance');
    $schema = json_encode(bill_extraction_schema());
    ok(str_contains($schema, 'old_balance'), 'schema asks for it');
    ok(substr_count($schema, '["number","null"]') <= 16, 'at most 16 nullable fields');
});
test('extraction errors propagate as BillExtractError', function () {
    $d = new_draft();
    throws(BillExtractError::class, fn() => bill_extract(bill_image_path($d['image_file']), fn() => throw new BillExtractError('network down')), 'network');
});
test('without an API key, extraction explains manual entry', fn() => throws(BillExtractError::class, fn() => bill_call_claude('x'), 'by hand'));

echo "Supplier / item matching\n";
test('GSTIN match is auto-selected', function () use ($supA) {
    $m = match_supplier(['name' => 'SRI MURUGAN AUTO AGENCIES', 'gstin' => '33ABCDE1234F1Z5', 'phone' => null]);
    eq($m['selected'], $supA);
});
test('phone match is auto-selected', function () use ($supC) {
    eq(match_supplier(['name' => 'Kaveri', 'gstin' => null, 'phone' => '+91 427 2223334'])['selected'], $supC);
});
test('similar names only are NOT auto-selected', function () {
    $m = match_supplier(['name' => 'Murugan Auto', 'gstin' => null, 'phone' => null]);
    ok($m['selected'] === null, 'not selected'); ok(count($m['candidates']) >= 2, 'both offered');
});
test('name match with conflicting GSTIN is NOT auto-selected', function () use ($supA) {
    $m = match_supplier(['name' => 'Sri Murugan Auto Agencies', 'gstin' => '33QQQQQ0000Q1Z0', 'phone' => null]);
    ok($m['selected'] === null); ok(str_contains($m['candidates'][0]['why'], 'GSTIN differs'));
});
test('unknown supplier has no candidates', fn() => eq(match_supplier(['name' => 'Totally New Traders', 'gstin' => '29AAAAA1111A1Z1', 'phone' => null])['candidates'], []));
test('exact part number auto-selects', fn() => eq(match_item(['pn' => 'of-1001', 'name' => 'oil filter'])['selected'], $itOil));
test('part number differing only in spaces/dashes auto-selects when unique', fn() => eq(match_item(['pn' => 'BP-2002', 'name' => ''])['selected'], $itBrk));
test('ambiguous normalised part number is NOT auto-selected', function () {
    $m = match_item(['pn' => 'AB 12', 'name' => '']);
    ok($m['selected'] === null); eq(count($m['candidates']), 2);
});
test('description-only similarity is offered but NOT selected', function () {
    $m = match_item(['pn' => 'ZZ-9', 'name' => 'Brake shoe pulsar']);
    ok($m['selected'] === null); eq($m['candidates'][0]['id'], $GLOBALS['itBrk']);
});

echo "Duplicate detection\n";
db()->beginTransaction();
$dupPid = create_purchase(['supplier_id' => $supA, 'bill_no' => 'SMA/1234', 'bill_date' => '2026-10-01', 'lines' => [['pn' => 'OF-1001', 'name' => 'Oil', 'qty' => 1, 'rate' => 100, 'gst' => 18]]], 1);
db()->commit();
test('same supplier + bill number (ignoring punctuation/case) is a duplicate', fn() => eq(find_duplicate_purchases($supA, 'sma 1234')[0]['id'], $dupPid));
test('same bill number from another supplier is not', fn() => eq(find_duplicate_purchases($supB, 'SMA/1234'), []));
test('no bill number: same date and total is a duplicate', fn() => eq(count(find_duplicate_purchases($supA, '', '2026-10-01', 118.0)), 1));

echo "Nothing is saved before confirmation\n";
$stockOil = fn() => (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$itOil]);
$base = fn(array $over = []) => form(array_replace_recursive(['supplier_choice' => (string) $supA, 'bill_no' => 'NEW-1', 'bill_total' => 118.0,
    'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil])]], $over));
$cases = [
    'review box not ticked'          => [['confirm_review' => false], 'checked these details'],
    'no supplier chosen'             => [['supplier_choice' => ''], 'Choose the supplier'],
    'line not matched'               => [['lines' => [line(['pn' => 'OF-1001', 'match' => ''])]], 'choose which stock item'],
    'new item for existing part no.' => [['lines' => [line(['pn' => 'OF-1001', 'match' => 'new'])]], 'already exists in stock'],
    'totals differ, not accepted'    => [['bill_total' => 500.0], 'totals differ'],
    'no bill total, not accepted'    => [['bill_total' => null], 'bill total is empty'],
    'duplicate bill, not accepted'   => [['bill_no' => 'SMA-1234'], 'already entered'],
    'invalid date'                   => [['bill_date' => '2026-13-45'], 'valid bill date'],
    'new supplier with existing GSTIN' => [['supplier_choice' => 'new', 'new_supplier' => ['name' => 'Copy', 'gstin' => '33ABCDE1234F1Z5', 'phone' => '', 'address' => '']], 'already exists (Sri Murugan'],
];
foreach ($cases as $label => $over) {
    test("blocked: $label", function () use ($base, $over) {
        [$over, $expect] = $over;
        $d = new_draft(); $before = counts();
        $f = $base(); foreach ($over as $k => $v) $f[$k] = $v;   // replace whole keys (lines etc.)
        $e = throws(BillReviewError::class, fn() => bill_review_save($d['id'], $f, 1));
        eq(count($e->errors), 1, 'exactly one problem (' . implode(' | ', $e->errors) . ')');
        ok(stripos($e->errors[0], $expect) !== false, "error mentions '$expect': " . $e->errors[0]);
        eq(counts(), $before, 'no rows or stock changed');
        eq(scalar("SELECT status FROM purchase_bill_drafts WHERE id = ?", [$d['id']]), 'extracted', 'draft untouched');
    });
}
test('opening the review (building the form + checks) writes nothing', function () {
    $d = new_draft(); $before = counts();
    $d['data'] = bill_normalize(['readable' => true, 'supplier' => ['name' => 'Brand New Supplier'], 'bill_no' => 'Q1', 'bill_date' => '2026-11-01', 'bill_total' => 10,
        'lines' => [['part_number' => 'NEW-PN', 'description' => 'thing', 'qty' => 1, 'unit_rate' => 10, 'gst_rate' => 0, 'confidence' => 'high']]]);
    $f = bill_review_form_from_draft($d);
    bill_review_check($f, $d);
    eq($f['supplier_choice'], '', 'unknown supplier not chosen'); eq($f['lines'][0]['match'], '', 'unknown item not chosen');
    eq(counts(), $before);
});

echo "Bills without part numbers (distributor bills: brand + pack size)\n";
$vTake = insert('items', ['part_number' => 'VENVEEVEE001', 'name' => 'VEEDOL TAKE OFF 4T PRO 20W-50 SN 1LTR', 'brand' => 'VEEDOL', 'hsn_code' => '27101972', 'gst_rate' => 18, 'purchase_price' => 298.31, 'mrp' => 469, 'sale_price' => 440]);
$vTake9 = insert('items', ['part_number' => 'VENVEEVEE002', 'name' => 'VEEDOL TAKE OFF 4T 20W-40 SL 900ML', 'brand' => 'VEEDOL', 'hsn_code' => '27101972', 'gst_rate' => 18, 'purchase_price' => 194.07, 'mrp' => 335]);
$vLL500 = insert('items', ['part_number' => 'VENVEEVEE003', 'name' => 'VEEDOL LONG LIFE 500gm', 'brand' => 'VEEDOL', 'hsn_code' => '34039900', 'gst_rate' => 18, 'purchase_price' => 190.68, 'mrp' => 309]);
$vLL1 = insert('items', ['part_number' => 'VENVEEVEE004', 'name' => 'VEEDOL LONG LIFE 1KG', 'brand' => 'VEEDOL', 'hsn_code' => '2710980', 'gst_rate' => 18, 'purchase_price' => 374.58, 'mrp' => 606]);
$vLL2 = insert('items', ['part_number' => 'VENVEEVEE005', 'name' => 'VEEDOL LONG LIFE 2KG', 'brand' => 'VEEDOL', 'hsn_code' => '34039900', 'gst_rate' => 18, 'purchase_price' => 741.53, 'mrp' => 1200]);
insert('items', ['part_number' => 'VENGULGUL006', 'name' => 'GULF PRIDE 4T 20W-50 1LTR', 'brand' => 'GULF', 'gst_rate' => 18]);
$sgjCtx = ['supplier_name' => 'S.G.J.Distributors (P) Ltd - Veedol Division'];
test('pack size: the unit pack of a case line', function () {
    eq(pack_size('TAKE-OFF 4T PRO 20W-50 SN/MA2 (20X1 L)'), ['ml', 1000.0]);
    eq(pack_size('LONG LIFE PRO GREASE (16X500 GM)'), ['g', 500.0]);
    eq(pack_size('POWERTRON 5W30 SN [4x(4.5L+0.5L Free)]'), ['ml', 4500.0]);
    eq(pack_size('LW Veedol Chain Lube (12x8x125ml) T'), ['ml', 125.0]);
    eq(pack_size('VEEDOL LONG LIFE 1KG'), ['g', 1000.0]);
    eq(pack_size('VEEDOL TAKE OFF 4T 20W-40 SL 900ML'), ['ml', 900.0]);
    eq(pack_size('GUNK VEEDOL ULTRA SPONGE (10 x 10 EA) T'), null);
});
test('TAKE-OFF … (20X1 L) finds the 1 L product by brand from the supplier name and pack size, not the 900 ML one', function () use ($vTake, $vTake9, $sgjCtx) {
    $m = match_item(['pn' => '', 'name' => 'TAKE-OFF 4T PRO 20W-50 SN/MA2 (20X1 L)'], null, $sgjCtx);
    eq($m['selected'], $vTake, 'auto-selected: ' . json_encode(array_map(fn($c) => [$c['name'], $c['score'], $c['why']], $m['candidates'])));
    $ids = array_column($m['candidates'], 'id');
    ok(array_search($vTake, $ids) < array_search($vTake9, $ids), '1 L ranked above 900 ML');
});
test('grease lines pick the right pack: 500 GM and 1 KG (not 2 KG)', function () use ($vLL500, $vLL1, $sgjCtx) {
    eq(match_item(['pn' => '', 'name' => 'LONG LIFE PRO GREASE (16X500 GM)'], null, $sgjCtx)['selected'], $vLL500);
    eq(match_item(['pn' => '', 'name' => 'LONG LIFE PRO GREASE (12X1 KG)'], null, $sgjCtx)['selected'], $vLL1);
});
test('a product we do not stock is not auto-matched', function () use ($sgjCtx) {
    eq(match_item(['pn' => '', 'name' => 'POWERTRON 5W30 SN (4X3.5 L)'], null, $sgjCtx)['selected'], null);

});
test('without the brand (no supplier hint) a name match is only suggested, not auto-selected', function () use ($vLL500) {
    $m = match_item(['pn' => '', 'name' => 'LONG LIFE GREASE 500 GM'], null, []);
    eq($m['selected'], null); eq($m['candidates'][0]['id'] ?? null, $vLL500, 'still the top suggestion');
});
test('warnings: price rise, cost with GST near MRP, HSN differs / looks wrong', function () use ($vTake, $vLL1) {
    $take = one("SELECT * FROM items WHERE id = ?", [$vTake]);
    $w = implode(' | ', bill_line_warnings(['rate' => 393.22, 'gst' => 18, 'hsn' => '27101972'], $take));
    ok(str_contains($w, 'Price up 32%'), $w); ok(str_contains($w, 'close to the MRP'), $w); ok(!str_contains($w, 'HSN'), $w);
    $ll = one("SELECT * FROM items WHERE id = ?", [$vLL1]);
    $w2 = implode(' | ', bill_line_warnings(['rate' => 460.17, 'gst' => 18, 'hsn' => '27101990'], $ll));
    ok(str_contains($w2, 'Price up 23%'), $w2); ok(str_contains($w2, 'HSN on the bill 27101990, product has 2710980'), $w2);
    ok(str_contains(implode(' ', bill_line_warnings(['rate' => 374.58, 'gst' => 18, 'hsn' => ''], $ll)), 'looks wrong (7 digits)'));
    eq(bill_line_warnings(['rate' => 300, 'gst' => 18, 'hsn' => '2710'], $take), [], 'small change, HSN prefix: no warning');
    eq(bill_line_warnings(['rate' => 300, 'gst' => 18], null), [], 'new item: nothing to compare');
    ok(str_contains(implode(' ', bill_line_warnings(['rate' => 450, 'gst' => 18], ['purchase_price' => 440, 'sale_price' => 440, 'mrp' => 0])), 'above your selling price ₹519.20 (both with GST)'));
    eq(bill_line_warnings(['rate' => 300, 'gst' => 18], ['purchase_price' => 300, 'sale_price' => 340, 'mrp' => 0]), [], 'cost with GST above the before-GST sale price is fine');
});
test('our own GSTIN (the buyer on the bill) never matches a supplier, and is flagged', function () use ($supA) {
    save_setting('company_gstin', '33BLWPT0944E1ZS');
    $wrong = insert('suppliers', ['name' => 'Battery Shop', 'gstin' => '33BLWPT0944E1ZS']);
    $m = match_supplier(['name' => 'Some Distributor', 'gstin' => '33BLWPT0944E1ZS', 'phone' => null]);
    ok(!in_array($wrong, array_column($m['candidates'], 'id'), true), 'not matched on our GSTIN'); eq($m['selected'], null);
    $w = bill_gstin_warnings(['supplier' => ['gstin' => '33 BLWPT0944E1ZS']], $wrong);
    eq(count($w), 2, implode(' | ', $w));
    eq(bill_gstin_warnings(['supplier' => ['gstin' => '33ABCDE1234F1Z5']], $supA), []);
    q("DELETE FROM suppliers WHERE id = ?", [$wrong]);
});
test('blocked: new supplier with our own GSTIN', function () use ($itOil) {
    $d = new_draft(); $before = counts();
    $f = form(['supplier_choice' => 'new', 'new_supplier' => ['name' => 'X', 'gstin' => '33BLWPT0944E1ZS', 'phone' => '', 'address' => ''], 'bill_no' => 'OWN-1', 'bill_total' => 118.0,
        'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil])]]);
    $e = throws(BillReviewError::class, fn() => bill_review_save($d['id'], $f, 1));
    ok(str_contains(implode(' ', $e->errors), 'your own shop'), implode(' | ', $e->errors));
    eq(counts(), $before);
    save_setting('company_gstin', '');
});
test('a bill with no part numbers saves: matched lines use the product code, new lines get a new code', function () use ($supA, $vTake) {
    $d = new_draft();
    $f = form(['supplier_choice' => (string) $supA, 'bill_no' => 'NOPN-1', 'bill_total' => 590.0,
        'lines' => [line(['pn' => '', 'name' => 'TAKE-OFF 4T PRO 20W-50 SN/MA2 (20X1 L)', 'qty' => 1.0, 'rate' => 300.0, 'match' => (string) $vTake]),
                    line(['pn' => '', 'name' => 'VEEDOL GUNK ULTRA SPONGE', 'qty' => 10.0, 'rate' => 20.0, 'match' => 'new'])]]);
    $pid = bill_review_save($d['id'], $f, 1);
    $rows = all("SELECT part_number, description, item_id FROM purchase_items WHERE purchase_id = ? ORDER BY id", [$pid]);
    eq($rows[0]['part_number'], 'VENVEEVEE001'); eq((int) $rows[0]['item_id'], $vTake);
    $new = one("SELECT * FROM items WHERE id = ?", [$rows[1]['item_id']]);
    eq($new['name'], 'VEEDOL GUNK ULTRA SPONGE'); eq($new['mfr_part_no'], null); ok(str_starts_with($new['part_number'], 'VEN'), $new['part_number']);
});
test('blocked: the same new product (no part number) twice', function () use ($supA) {
    $d = new_draft();
    $f = form(['supplier_choice' => (string) $supA, 'bill_no' => 'NOPN-2', 'bill_total' => 47.2,
        'lines' => [line(['pn' => '', 'name' => 'NEW CHAIN LUBE', 'qty' => 1.0, 'rate' => 20.0, 'match' => 'new']),
                    line(['pn' => '', 'name' => 'New Chain Lube', 'qty' => 1.0, 'rate' => 20.0, 'match' => 'new'])]]);
    $e = throws(BillReviewError::class, fn() => bill_review_save($d['id'], $f, 1));
    ok(str_contains(implode(' ', $e->errors), 'created twice'), implode(' | ', $e->errors));
});

echo "Confirmed save\n";
test('confirmed save creates purchase, new supplier, new item, payment and stock in one go', function () use ($itOil, $stockOil) {
    $d = new_draft(); $before = counts(); $oil0 = $stockOil();
    $f = form(['supplier_choice' => 'new', 'new_supplier' => ['name' => 'Fresh Parts Co', 'gstin' => '33FRESH1234F1Z5', 'phone' => '9888877777'],
        'bill_no' => 'FP-9', 'paid_amount' => 100.0, 'other_charges' => 20.0,
        'bill_subtotal' => 700.0, 'bill_gst' => 126.0, 'bill_total' => 846.0,
        'lines' => [line(['pn' => 'OF-1001', 'qty' => 3.0, 'rate' => 100.0, 'match' => (string) $itOil]),
                    line(['pn' => 'NEW-77', 'name' => 'Clutch cable', 'qty' => 4.0, 'rate' => 100.0, 'sell' => 150.0, 'match' => 'new'])]]);
    $pid = bill_review_save($d['id'], $f, 1);
    $p = one("SELECT * FROM purchases WHERE id = ?", [$pid]);
    eq((float) $p['subtotal'], 700.0); eq((float) $p['gst_amount'], 126.0); eq((float) $p['total'], 846.0); eq((float) $p['paid_amount'], 100.0);
    $sup = one("SELECT * FROM suppliers WHERE id = ?", [$p['supplier_id']]);
    eq($sup['name'], 'Fresh Parts Co'); eq($sup['state_code'], '33');
    eq($stockOil(), $oil0 + 3, 'existing item stock');
    eq((float) scalar("SELECT stock_qty FROM items WHERE mfr_part_no = 'NEW-77'"), 4.0, 'new item stock');
    ok(str_starts_with((string) scalar("SELECT part_number FROM items WHERE mfr_part_no = 'NEW-77'"), 'VENGENGEN'), 'new item gets an auto VEN code');
    $after = counts();
    eq($after['purchases'], $before['purchases'] + 1); eq($after['items'], $before['items'] + 1);
    eq($after['suppliers'], $before['suppliers'] + 1); eq($after['supplier_payments'], $before['supplier_payments'] + 1);
    eq($after['stock_movements'], $before['stock_movements'] + 2);
    eq(supplier_balance((int) $p['supplier_id']), 746.0, 'supplier ledger');
    $dr = load_bill_draft($d['id']); eq($dr['status'], 'saved'); eq((int) $dr['purchase_id'], $pid);
    // a second submit of the same draft is refused and changes nothing
    $mid = counts();
    throws(BillReviewError::class, fn() => bill_review_save($d['id'], $f, 1), 'already saved');
    eq(counts(), $mid);
});
test('accepted total difference and accepted duplicate can be saved', function () use ($supA, $itOil) {
    $d = new_draft();
    $pid = bill_review_save($d['id'], form(['supplier_choice' => (string) $supA, 'bill_no' => 'SMA/1234', 'bill_total' => 999.0,
        'confirm_totals' => true, 'confirm_duplicate' => true, 'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil])]]), 1);
    ok($pid > 0);
});
test('same photo saved twice is flagged as duplicate', function () use ($supB, $itOil) {
    $d1 = new_draft();
    bill_review_save($d1['id'], form(['supplier_choice' => (string) $supB, 'bill_no' => 'P-1', 'bill_total' => 118.0, 'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil])]]), 1);
    $id2 = insert('purchase_bill_drafts', ['image_file' => $d1['image_file'], 'image_sha256' => $d1['image_sha256'], 'status' => 'extracted']);
    $chk = bill_review_check(form(['supplier_choice' => (string) $GLOBALS['supC'], 'bill_no' => 'other', 'bill_total' => 118.0, 'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil])]]), load_bill_draft($id2));
    ok((bool) array_filter($chk['duplicates'], fn($x) => str_contains($x['reason'], 'same photo')));
});
test('blocked: absurd quantity', function () use ($supC) {
    $d = new_draft(); $before = counts();
    $e = throws(BillReviewError::class, fn() => bill_review_save($d['id'], form(['supplier_choice' => (string) $supC, 'confirm_totals' => true,
        'lines' => [line(['pn' => 'HUGE', 'qty' => 1e13, 'match' => 'new'])]]), 1));
    ok(str_contains($e->errors[0], 'looks wrong')); eq(counts(), $before);
});
test('a database failure mid-save rolls everything back', function () use ($supC, $itOil) {
    // test-only trigger: fail on the 2nd line's stock movement, after the purchase, 1st line and new item are written
    db()->exec("CREATE TRIGGER t_fail BEFORE INSERT ON stock_movements FOR EACH ROW
                BEGIN IF NEW.note = 'Purchase RB-1' AND (SELECT COUNT(*) FROM stock_movements WHERE note = 'Purchase RB-1') >= 1
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated failure'; END IF; END");
    try {
        $d = new_draft(); $before = counts();
        $f = form(['supplier_choice' => 'new', 'new_supplier' => ['name' => 'Rollback Traders'], 'bill_no' => 'RB-1', 'confirm_totals' => true,
            'lines' => [line(['pn' => 'OF-1001', 'match' => (string) $itOil]), line(['pn' => 'RB-NEW', 'match' => 'new'])]]);
        throws(PDOException::class, fn() => bill_review_save($d['id'], $f, 1), 'simulated failure');
        eq(counts(), $before, 'nothing half-saved (purchase, supplier, item, stock)');
        eq(load_bill_draft($d['id'])['status'], 'extracted');
        ok(!db()->inTransaction(), 'transaction closed');
    } finally { db()->exec('DROP TRIGGER IF EXISTS t_fail'); }
});

echo "Manual entry (existing behaviour)\n";
test('manual purchase still auto-creates unknown part numbers and updates stock', function () use ($supC) {
    $before = counts();
    db()->beginTransaction();
    $pid = create_purchase(['supplier_id' => $supC, 'bill_no' => 'M-1', 'bill_date' => '2026-11-02', 'other_charges' => 0, 'paid_amount' => 0,
        'lines' => [['pn' => 'MANUAL-1', 'name' => 'Manual part', 'hsn' => '', 'qty' => 2, 'rate' => 50, 'gst' => 12, 'sell' => 70, 'mrp' => 80]]], 1, true);
    db()->commit();
    eq((float) scalar("SELECT total FROM purchases WHERE id = ?", [$pid]), 112.0);
    eq(counts()['items'], $before['items'] + 1);
    eq((float) scalar("SELECT stock_qty FROM items WHERE mfr_part_no = 'MANUAL-1'"), 2.0);
});
test('create_purchase refuses to run outside a transaction', fn() => throws(LogicException::class, fn() => create_purchase(['supplier_id' => 1, 'lines' => []], 1)));
test('photo-mode save refuses a line with no item decision', function () use ($supC) {
    db()->beginTransaction();
    try { throws(RuntimeException::class, fn() => create_purchase(['supplier_id' => $supC, 'lines' => [['pn' => 'ZZ', 'name' => 'z', 'qty' => 1, 'rate' => 1, 'gst' => 0]]], 1, false), 'no item chosen'); }
    finally { db()->rollBack(); }
});

echo "GST invoice PDF\n";
test('financial-year folder name', function () {
    eq(fin_year_full('2026-10-01'), '2026-27');
    eq(fin_year_full('2027-03-31'), '2026-27');
    eq(fin_year_full('2027-04-01'), '2027-28');
    eq(fin_year_full('2099-06-01'), '2099-00');
});
test('PDF file name: customer_date_invoiceno under bills/<FY>/', function () {
    eq(invoice_pdf_path(['customer_name' => 'Lakshmi Solar', 'invoice_date' => '2026-10-01', 'invoice_no' => 'VEN2026-27/24']),
        INVOICE_PDF_DIR . '/2026-27/lakshmi_solar_01_oct_2026_ven2026_27_24.pdf');
    eq(basename(invoice_pdf_path(['customer_name' => '', 'invoice_date' => '2027-01-05', 'invoice_no' => 'VASI/26-27/0003'])),
        'walk_in_05_jan_2027_vasi_26_27_0003.pdf');
    ok(!str_contains(invoice_pdf_path(['customer_name' => '../../etc/x', 'invoice_date' => '2026-10-01', 'invoice_no' => 'A/1']), '..'), 'no path traversal');
});
test('amount in words for the invoice', fn() => eq(amount_words_rupees(10250), 'Rupees Ten Thousand Two Hundred Fifty Only'));
test('saves a one-page PDF with the bill contents, and deletes it on cancel', function () {
    $c = insert('customers', ['name' => 'LAKSHMI SOLAR', 'address' => "3/178/1 Main Road\nTenkasi", 'gstin' => '33AQWPT7331D1ZI']);
    $id = insert('invoices', ['invoice_no' => 'VEN2026-27/24', 'invoice_type' => 'gst', 'customer_id' => $c, 'customer_name' => 'LAKSHMI SOLAR',
        'invoice_date' => '2026-10-01', 'taxable_value' => 1864.41, 'cgst' => 167.79, 'sgst' => 167.79, 'round_off' => 0.01, 'total' => 2200]);
    insert('invoice_items', ['invoice_id' => $id, 'description' => 'SPD', 'hsn_code' => '8535', 'qty' => 1, 'rate' => 1864.41, 'gst_rate' => 18,
        'taxable_amount' => 1864.41, 'cgst' => 167.79, 'sgst' => 167.79, 'amount' => 2199.99]);
    $path = save_invoice_pdf($id);
    eq($path, INVOICE_PDF_DIR . '/2026-27/lakshmi_solar_01_oct_2026_ven2026_27_24.pdf');
    ok(str_starts_with(file_get_contents($path), '%PDF-'), 'is a PDF');
    $html = invoice_pdf_html($id);
    foreach (['TAX INVOICE', 'VEN2026-27/24', '01-Oct-2026', 'LAKSHMI SOLAR', '33AQWPT7331D1ZI', '8535', '335.59', '2,200.00', 'Rupees Two Thousand Two Hundred Only'] as $needle) {
        ok(str_contains($html, $needle), "PDF html missing '$needle'");
    }
    delete_invoice_pdf(one("SELECT * FROM invoices WHERE id = ?", [$id]));
    ok(!is_file($path), 'deleted');
});

echo "Bill numbering (continues the old software's series)\n";
test('next GST bill number continues <prefix><FY>/<n> and restarts each April', function () {
    q("DELETE FROM invoices WHERE invoice_no LIKE 'VEN20%'");
    eq(next_invoice_no('VEN', '2026-11-12'), 'VEN2026-27/1');
    insert('invoices', ['invoice_no' => 'VEN2026-27/9', 'invoice_date' => '2026-10-01', 'customer_name' => 'x']);
    insert('invoices', ['invoice_no' => 'VEN2026-27/10', 'invoice_date' => '2026-10-02', 'customer_name' => 'x']);
    insert('invoices', ['invoice_no' => 'VEN2025-26/84', 'invoice_date' => '2026-03-02', 'customer_name' => 'x']);
    eq(next_invoice_no('VEN', '2026-11-12'), 'VEN2026-27/11', 'numeric max, not text max');
    eq(next_invoice_no('VEN', '2026-03-31'), 'VEN2025-26/85');
    eq(next_invoice_no('VEN', '2027-04-01'), 'VEN2027-28/1');
    q("DELETE FROM invoices WHERE invoice_no LIKE 'VEN20%'");
});

echo "Old software import\n";
test('imports items, parties, bills, purchases, payments; balances equal the old ledger', function () use ($storage) {
    $L = fn($id, $name, $g) => ['ledgerid' => $id, 'ledgername' => $name, 'groupid' => $g, 'mobile' => '98765 43210', 'phone' => '', 'gst' => '',
        'address1' => 'Main Rd', 'address2' => '', 'address3' => '', 'pincode' => '627856', 'stateid' => 1, 'doj' => '2025-04-01 00:00:00'];
    $V = fn($id, $type, $d, $c, $amt, $ref = '') => ['TransactionID' => $id, 'Date' => '2026-10-0' . min(9, $id) . ' 00:00:00', 'DebitID' => $d, 'CreditID' => $c,
        'DrAmount' => $amt, 'CrAmount' => '0', 'Type' => $type, 'Voucher_Prefix' => 'X', 'VoucherNo' => $id, 'Narration' => '', 'RefNo' => $ref, 'voucher_time' => '2026-10-01 10:00:00'];
    $S = fn($sid, $no, $net, $party) => ['sid' => $sid, 'date' => '2026-10-01 00:00:00', 'partyLedgerID' => $party, 'refstr' => 'VEN2026-27/', 'sales_type' => 1,
        'net_total' => $net, 'round_off' => 0, 'narration' => '', 'refNo' => '', 'vechicle_no' => '', 'salesno' => $no, 'party_name' => 'RAM AUTO', 'bill_time' => '2026-10-01 10:00:00'];
    $tables = [
        'tblgroup' => [['groupid' => 7, 'groupname' => 'Current Liabilities', 'under' => 0], ['groupid' => 10, 'groupname' => 'Sundry Creditors', 'under' => 7],
            ['groupid' => 13, 'groupname' => 'Current Assets', 'under' => 0], ['groupid' => 14, 'groupname' => 'Bank Accounts', 'under' => 13],
            ['groupid' => 15, 'groupname' => 'Cash in Hand', 'under' => 13], ['groupid' => 19, 'groupname' => 'Sundry Debtors', 'under' => 13]],
        'tblstate' => [['stateid' => 1, 'state' => 'TAMIL NADU', 'statecode' => '33']],
        'tblunit' => [['unitid' => 5, 'unit' => 'PCS']],
        'tblbrand' => [['brandid' => 1, 'brand' => 'SERVO']],
        'tblstockgroup' => [['stockgroupid' => 1, 'stockgroup' => 'ENGINE OIL', 'brandid' => 1]],
        'tblledger' => [$L(1, 'Cash', 15), $L(9, 'BANK', 14), $L(50, 'RAM AUTO', 19), $L(60, 'SUPPLIER X', 10)],
        'tblstockitem' => [['stockitemid' => 1, 'stockitem' => 'SERVO 20W40 1L', 'stockcode' => 'P1', 'stockgroupid' => 1, 'unitid' => 5, 'st_tax' => 18,
            'cmcode' => '2710', 'purchase_rate' => '80', 'selling_price' => '100', 'mrp' => '130', 'reorder_qty' => 2, 'st_status' => 1, 'balancestock' => '5.00']],
        'tblsales' => [$S(1, 'VEN2026-27/1', '118.00', 50), $S(2, 'VEN2026-27/2', '59.00', 50)],
        'tblsales1' => [['sid' => 1, 'stockitemid' => 1, 'qty' => 1, 'rate' => '100', 'discount' => '0', 'item_amt' => '100', 'tax_amt' => '18', 'tax' => 18],
            ['sid' => 2, 'stockitemid' => 1, 'qty' => 1, 'rate' => '50', 'discount' => '0', 'item_amt' => '50', 'tax_amt' => '9', 'tax' => 18]],
        'tblpurchase' => [['pid' => 1, 'date' => '2026-10-01 00:00:00', 'partyLedgerID' => 60, 'purchaseno' => 'VP1', 'refNo' => 'INV-77', 'net_total' => '236.00',
            'tax_total' => '36.00', 'narration' => null, 'WAY_BILL_NO' => '', 'VECHICLE_NO' => '', 'bill_time' => '2026-10-01 10:00:00']],
        'tblpurchase1' => [['pid' => 1, 'stockitemid' => 1, 'qty' => 2, 'rate' => '100', 'before_gst' => '200', 'item_amnt' => '200', 'tax' => 18]],
        'tblvoucher' => [$V(1, 'Sales', 50, 4, '118', 'VEN2026-27/1'), $V(2, 'Sales', 1, 4, '59', 'VEN2026-27/2'), $V(3, 'Purchase', 3, 60, '236', 'VP1'),
            $V(4, 'Receipt', 1, 50, '100'), $V(5, 'Payment', 60, 9, '200'), $V(6, 'OpenCR', 128, 60, '1000')],
        'tblopening' => [['ledgerid' => 60, 'opendr' => '0', 'opencr' => '1000']],
    ];
    $json = ['source' => 'fixture.bak', 'tables' => []];
    foreach ($tables as $t => $rows) {
        $json['tables'][$t] = ['rows' => $rows, 'columns' => array_map(fn($c) => ['name' => $c, 'xtype' => 167, 'length' => 200, 'prec' => 0, 'scale' => 0], array_keys($rows[0]))];
    }
    $f = $storage . '/legacy.json'; file_put_contents($f, json_encode($json));
    exec('php ' . escapeshellarg(__DIR__ . '/../tools/legacy_import/import.php') . ' ' . escapeshellarg($f) . ' --db=' . DB_NAME . ' 2>&1', $out, $rc);
    eq($rc, 0, 'importer exit code (' . implode(' | ', $out) . ')');
    $item = one("SELECT * FROM items WHERE mfr_part_no = 'P1'");   // old code kept as supplier part no.
    ok((bool) preg_match('/^VENSERENG\d{3,}$/', $item['part_number']), 'VEN code: ' . $item['part_number']);
    eq($item['name'], 'SERVO 20W40 1L'); eq($item['brand'], 'SERVO'); eq($item['category'], 'ENGINE OIL'); eq((float) $item['stock_qty'], 5.0);
    eq((int) scalar("SELECT COUNT(*) FROM stock_movements WHERE item_id = ? AND type = 'opening'", [$item['id']]), 1);
    $c = one("SELECT * FROM customers WHERE name = 'RAM AUTO'"); eq($c['phone'], '9876543210');
    eq(customer_balance((int) $c['id']), 18.0, 'customer owes 118 - 100 receipt (bill 2 was a cash sale)');
    eq(scalar("SELECT status FROM invoices WHERE invoice_no = 'VEN2026-27/1'"), 'partial');
    eq(scalar("SELECT status FROM invoices WHERE invoice_no = 'VEN2026-27/2'"), 'paid');
    $inv = one("SELECT * FROM invoices WHERE invoice_no = 'VEN2026-27/1'");
    eq([(float) $inv['taxable_value'], (float) $inv['cgst'], (float) $inv['sgst'], (float) $inv['total']], [100.0, 9.0, 9.0, 118.0]);
    $s = one("SELECT * FROM suppliers WHERE name = 'SUPPLIER X'");
    eq(supplier_balance((int) $s['id']), 1036.0, 'we owe 1000 opening + 236 - 200 paid'); eq((float) $s['opening_balance'], 1000.0);
    eq(one("SELECT mode, purchase_id IS NOT NULL linked FROM supplier_payments WHERE supplier_id = ?", [$s['id']]), ['mode' => 'Bank Transfer', 'linked' => 1]);
    eq((float) scalar("SELECT paid_amount FROM purchases WHERE supplier_id = ?", [$s['id']]), 200.0);
    eq((int) scalar("SELECT COUNT(*) FROM old_tblsales"), 2, 'raw copy kept');
    exec('php ' . escapeshellarg(__DIR__ . '/../tools/legacy_import/import.php') . ' ' . escapeshellarg($f) . ' --db=' . DB_NAME . ' 2>&1', $out2, $rc2);
    ok($rc2 !== 0, 'second import must be refused');
    eq((int) scalar("SELECT COUNT(*) FROM customers WHERE name = 'RAM AUTO'"), 1);
});

echo "Auto part numbers\n";
test('code = VEN + 3 brand + 3 category letters + number', function () {
    eq(item_code('SUPER LUBE', 'MULTIGRADE', 1), 'VENSUPMUL001');
    eq(item_code('LCV/HCV OIL', 'FUEL FILTER', 1257), 'VENLCVFUE1257');
    eq(item_code('3M', 'IL', 7), 'VEN3MXILX007');
    eq(item_code(null, '', 12), 'VENGENGEN012');
});
test('new item gets next number; brand change updates letters, keeps number, rewrites past bill lines', function () {
    $id = create_item(['name' => 'Grease 500g', 'brand' => 'Super Lube', 'category' => 'Grease']);
    $it = one("SELECT * FROM items WHERE id = ?", [$id]);
    eq((int) $it['item_no'], (int) scalar("SELECT MAX(item_no) FROM items"));
    eq($it['part_number'], item_code('Super Lube', 'Grease', (int) $it['item_no']));
    $inv = insert('invoices', ['invoice_no' => 'T/PN/1', 'invoice_date' => today(), 'customer_name' => 'x', 'total' => 1]);
    insert('invoice_items', ['invoice_id' => $inv, 'item_id' => $id, 'part_number' => $it['part_number'], 'description' => 'g', 'qty' => 1, 'rate' => 1]);
    q("UPDATE items SET brand = 'Castrol' WHERE id = ?", [$id]);
    $new = sync_item_code($id);
    eq($new, item_code('Castrol', 'Grease', (int) $it['item_no']));
    eq(scalar("SELECT part_number FROM invoice_items WHERE invoice_id = ?", [$inv]), $new);
    eq(find_item_by_pn($new)['id'], $id);
});
test('renumber keeps numeric old codes as the number and moves others to Mfr Part No', function () {
    $a = insert('items', ['part_number' => '98765', 'name' => 'Old A', 'brand' => 'TVS', 'category' => 'Cable']);
    $b = insert('items', ['part_number' => 'D2477', 'name' => 'Old B', 'brand' => 'Castrol', 'category' => '10W40']);
    require_once __DIR__ . '/../tools/renumber_items.php';
    renumber_all_items();
    eq(scalar("SELECT part_number FROM items WHERE id = ?", [$a]), 'VENTVSCAB98765');
    $rb = one("SELECT * FROM items WHERE id = ?", [$b]);
    eq($rb['mfr_part_no'], 'D2477'); ok(str_starts_with($rb['part_number'], 'VENCAS10W'), $rb['part_number']);
    eq((int) scalar("SELECT COUNT(*) FROM items WHERE part_number NOT LIKE 'VEN%'"), 0, 'every item has a VEN code');
});

echo "UPI scan & pay QR\n";
require_once __DIR__ . '/../includes/upi.php';
test('UPI ID check accepts real IDs, rejects junk', function () {
    foreach (['vendhan@okaxis', '9876543210@ybl', 'shop.name-1@paytm', 'a_b@okhdfcbank'] as $ok) ok((bool) preg_match(UPI_ID_PATTERN, $ok), $ok);
    foreach (['', 'vendhan', '@okaxis', 'ven dhan@okaxis', 'x@1bank', 'a@b"><script>'] as $bad) ok(!preg_match(UPI_ID_PATTERN, $bad), $bad);
});
test('bill QR = upi link with amount due + bill no., decodes back; none when paid or no UPI ID', function () {
    save_setting('upi_id', ''); 
    $inv = insert('invoices', ['invoice_no' => 'T/UPI/1', 'invoice_date' => today(), 'customer_name' => 'x', 'total' => 1650, 'paid_amount' => 650]);
    eq(invoice_upi_qr(one("SELECT * FROM invoices WHERE id = ?", [$inv])), null, 'no UPI ID set');
    save_setting('upi_id', 'shop@okaxis'); save_setting('upi_name', 'Vendhan & Co');
    $q = invoice_upi_qr(one("SELECT * FROM invoices WHERE id = ?", [$inv]));
    eq($q['amount'], 1000.0);
    eq($q['uri'], 'upi://pay?pa=shop@okaxis&pn=Vendhan%20%26%20Co&am=1000.00&cu=INR&tn=Bill%20T%2FUPI%2F1');
    $png = tempnam(sys_get_temp_dir(), 'qr'); file_put_contents($png, base64_decode(substr($q['qr'], strpos($q['qr'], ',') + 1)));
    $read = (new chillerlan\QRCode\QRCode(new chillerlan\QRCode\QROptions(['readerUseImagickIfAvailable' => false])))->readFromFile($png)->data;
    unlink($png);
    eq($read, $q['uri'], 'QR decodes to the pay link');
    // the bill page's "QR" switch off (pdf.php?noqr=1): no QR on that print, the bill and receipt PDFs are built without it
    upi_qr_hidden(true);
    eq(invoice_upi_qr(one("SELECT * FROM invoices WHERE id = ?", [$inv])), null, 'QR switched off: none');
    require_once APP_ROOT . '/includes/receipt_pdf.php';
    $rc = receipt_pdf_html($inv);
    ok(!str_contains($rc, 'Scan &amp; Pay'), 'receipt without the QR');
    upi_qr_hidden(false);
    ok(str_contains(receipt_pdf_html($inv), 'Scan &amp; Pay'), 'receipt with the QR');
    q("UPDATE invoices SET paid_amount = 1650 WHERE id = ?", [$inv]);
    eq(invoice_upi_qr(one("SELECT * FROM invoices WHERE id = ?", [$inv])), null, 'fully paid: no QR');
    save_setting('upi_id', '');
    // an uploaded QR image wins over the generated one (customer types the amount)
    q("UPDATE invoices SET paid_amount = 0 WHERE id = ?", [$inv]);
    $tmp = 'assets/uploads/test-payqr-' . getmypid() . '.png';
    file_put_contents(APP_ROOT . '/' . $tmp, base64_decode(substr($q['qr'], strpos($q['qr'], ',') + 1)));
    save_setting('company_payqr', $tmp);
    $u = invoice_upi_qr(one("SELECT * FROM invoices WHERE id = ?", [$inv]));
    unlink(APP_ROOT . '/' . $tmp); save_setting('company_payqr', '');
    ok($u['uploaded'] === true && $u['uri'] === null && $u['amount'] === 1650.0, 'uploaded QR used, amount due shown');
});
test('1.62: the shop\'s own QR picture with the amount put in it; the switch and signed / other pictures keep the picture', function () {
    $inv = one("SELECT * FROM invoices WHERE invoice_no = 'T/UPI/1'");
    $read = function (string $d) { $p = tempnam(sys_get_temp_dir(), 'qr'); file_put_contents($p, base64_decode(substr($d, strpos($d, ',') + 1)));
        $t = (new chillerlan\QRCode\QRCode(new chillerlan\QRCode\QROptions(['readerUseImagickIfAvailable' => false])))->readFromFile($p)->data; unlink($p); return $t; };
    $n = 0; $use = function (string $data) use (&$n) { $t = 'assets/uploads/test-payqr-' . getmypid() . '-' . ++$n . '.png'; $d = qr_png_data_uri($data);
        file_put_contents(APP_ROOT . '/' . $t, base64_decode(substr($d, strpos($d, ',') + 1))); save_setting('company_payqr', $t); return APP_ROOT . '/' . $t; };
    save_setting('upi_id', '');
    $f = $use('upi://pay?pa=myshop@okaxis&pn=My%20Shop&aid=uGICAgIC'); $want = 'upi://pay?pa=myshop@okaxis&pn=My%20Shop&aid=uGICAgIC&am=1650.00&cu=INR&tn=Bill%20T%2FUPI%2F1';
    $u = invoice_upi_qr($inv); eq($u['uri'], $want); eq($read($u['qr']), $want); eq($u['upi'], 'myshop@okaxis'); ok(!$u['uploaded'], 'amount filled in');
    eq(customer_due_upi_qr(99.5)['uploaded'], false); eq(upi_collect_qr(850, 'x')['amount'], 850.0); eq(upi_collect_qr(0), null); eq(upi_collect_qr(-5), null);
    save_setting('payqr_amount', '0'); ok(invoice_upi_qr($inv)['uploaded'], 'switch off: the picture'); eq(upi_collect_qr(850)['vpa'], 'myshop@okaxis', 'the counter QR still has the amount');
    save_setting('payqr_amount', '1'); unlink($f);
    foreach (['upi://pay?pa=myshop@okaxis&sign=MEUCIQ', 'https://example.com/pay'] as $other) { $f = $use($other); ok(invoice_upi_qr($inv)['uploaded'], $other); eq(upi_collect_qr(10), null); unlink($f); }
    save_setting('company_payqr', ''); save_setting('payqr_uri', '');
});

echo "Day bills (DIRECT CUSTOMERS)\n";
require_once __DIR__ . '/../includes/day_bill.php';
test('receipt letters A..Z, AA, AB', function () {
    eq(array_map('receipt_suffix', [1, 2, 26, 27, 28, 52, 53, 702, 703]), ['A', 'B', 'Z', 'AA', 'AB', 'AZ', 'BA', 'ZZ', 'AAA']);
});
test('direct sales take 26A, 26B …; other bills skip the reserved number; closing merges; later direct sale starts a new number', function () {
    save_setting('invoice_prefix', 'DBT');
    $direct = insert('customers', ['name' => 'DIRECT CUSTOMERS']);
    save_setting('direct_customer_id', (string) $direct);
    eq(direct_customer_id(), $direct);
    ok(is_direct_sale($direct, 'gst') && !is_direct_sale($direct, 'non_gst') && !is_direct_sale($direct + 999, 'gst'));
    $date = '2026-12-01';
    $base = 'DBT' . fin_year_full($date) . '/';
    $mk = function (string $no, ?int $dayId, float $taxable, float $gst) use ($date, $direct) {
        $id = insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'gst', 'day_bill_id' => $dayId, 'customer_id' => $direct, 'customer_name' => 'DIRECT CUSTOMERS',
            'invoice_date' => $date, 'subtotal' => $taxable, 'taxable_value' => $taxable, 'cgst' => $gst / 2, 'sgst' => $gst / 2, 'total' => $taxable + $gst, 'paid_amount' => $taxable + $gst, 'status' => 'paid']);
        insert('invoice_items', ['invoice_id' => $id, 'item_id' => null, 'description' => 'Oil', 'hsn_code' => '2710', 'qty' => 1, 'rate' => $taxable, 'gst_rate' => 18,
            'taxable_amount' => $taxable, 'cgst' => $gst / 2, 'sgst' => $gst / 2, 'amount' => $taxable + $gst]);
        return $id;
    };
    db()->beginTransaction();
    $d = open_day_bill($date, 1); $r1 = next_receipt_no($d); $mk($r1, (int) $d['id'], 100, 18);
    db()->commit();
    eq($d['invoice_no'], $base . '1'); eq($r1, $base . '1A');
    eq(next_invoice_no('DBT', $date), $base . '2', 'other customers skip the reserved day-bill number');
    insert('invoices', ['invoice_no' => $base . '2', 'invoice_type' => 'gst', 'customer_name' => 'Other', 'invoice_date' => $date, 'total' => 50]);
    db()->beginTransaction();
    $d2 = open_day_bill($date, 1); eq($d2['id'], $d['id'], 'same open day bill'); $r2 = next_receipt_no($d2); $mk($r2, (int) $d['id'], 100, 18);
    db()->commit();
    eq($r2, $base . '1B');
    [$inv, $lines] = day_bill_pdf_data((int) $d['id']);
    eq([$inv['invoice_no'], $inv['total'], count($lines), (float) $lines[0]['qty']], [$base . '1', 236.0, 1, 2.0], 'same item merged: qty 2, total 236');
    eq(close_day_bill((int) $d['id'], 1), 'closed');
    db()->beginTransaction();
    $d3 = open_day_bill($date, 1); $r3 = next_receipt_no($d3);
    db()->commit();
    eq($r3, $base . '3A', 'after closing, a new day bill takes the next free number');
    eq(close_stale_day_bills('2026-12-02'), 1, 'open day from an earlier date is closed automatically');
    eq(scalar("SELECT status FROM day_bills WHERE id = ?", [$d3['id']]), 'void', 'closed with no receipts = void');
    eq(next_invoice_no('DBT', $date), $base . '4');
    save_setting('invoice_prefix', 'VEN'); save_setting('direct_customer_id', '');
});

test('customers marked "day bill" (no GSTIN) become receipts but keep their own ledger; merged bill shows no balance', function () {
    $direct = insert('customers', ['name' => 'DIRECT CUSTOMERS']);
    save_setting('direct_customer_id', (string) $direct);
    $reg  = insert('customers', ['name' => 'Murugan', 'day_bill' => 1]);
    $gst  = insert('customers', ['name' => 'Has GSTIN', 'day_bill' => 1, 'gstin' => '33ABCDE1234F1Z5']);
    $norm = insert('customers', ['name' => 'Normal']);
    ok(is_direct_sale($reg, 'gst'), 'flagged customer -> receipt');
    ok(!is_direct_sale($reg, 'non_gst'), 'cash bill stays a cash bill');
    ok(!is_direct_sale($gst, 'gst'), 'customer with GSTIN always gets own B2B bill');
    ok(!is_direct_sale($norm, 'gst'));
    $date = '2027-01-10';
    db()->beginTransaction();
    $d = open_day_bill($date, 1); $no = next_receipt_no($d);
    $id = insert('invoices', ['invoice_no' => $no, 'invoice_type' => 'gst', 'day_bill_id' => $d['id'], 'customer_id' => $reg, 'customer_name' => 'Murugan',
        'invoice_date' => $date, 'subtotal' => 100, 'taxable_value' => 100, 'cgst' => 9, 'sgst' => 9, 'total' => 118, 'paid_amount' => 18, 'status' => 'partial']);
    insert('invoice_items', ['invoice_id' => $id, 'description' => 'Filter', 'qty' => 1, 'rate' => 100, 'gst_rate' => 18, 'taxable_amount' => 100, 'cgst' => 9, 'sgst' => 9, 'amount' => 118]);
    db()->commit();
    require_once APP_ROOT . '/includes/customer_ledger.php';
    $L = customer_ledger($reg, '', '');
    eq(round((float) end($L['rows'])['balance'], 2), 100.0, 'receipt dues (118 - 18) on the customer ledger');
    [$inv] = day_bill_pdf_data((int) $d['id']);
    eq([(float) $inv['total'], (float) $inv['paid_amount']], [118.0, 118.0], 'merged day bill shows no balance due');
    close_day_bill((int) $d['id'], 1);
    save_setting('direct_customer_id', '');
});

test('due reminder day summary: opening, that day items + total, received, balance', function () {
    require_once APP_ROOT . '/includes/customer_ledger.php';
    $c = insert('customers', ['name' => 'Summary Test', 'opening_balance' => 500]);
    insert('invoices', ['invoice_no' => 'SUMT/1', 'customer_id' => $c, 'customer_name' => 'Summary Test', 'invoice_date' => '2027-02-01', 'total' => 200, 'paid_amount' => 0]);
    $id = insert('invoices', ['invoice_no' => 'SUMT/2', 'customer_id' => $c, 'customer_name' => 'Summary Test', 'invoice_date' => '2027-02-02', 'total' => 354, 'paid_amount' => 100]);
    insert('invoice_items', ['invoice_id' => $id, 'description' => 'Oil filter', 'qty' => 2, 'rate' => 100, 'gst_rate' => 18, 'taxable_amount' => 200, 'amount' => 236]);
    insert('invoice_items', ['invoice_id' => $id, 'description' => 'Air filter', 'qty' => 1, 'rate' => 100, 'gst_rate' => 18, 'taxable_amount' => 100, 'amount' => 117.6]);
    insert('customer_payments', ['customer_id' => $c, 'amount' => 50, 'paid_on' => '2027-02-02', 'mode' => 'Cash']);
    $s = customer_day_summary($c, '2027-02-02');
    eq([$s['opening'], count($s['items']), $s['items'][0]['qty'], $s['round_off'], $s['sales'], $s['received'], $s['balance']],
       [700.0, 2, '2', 0.4, 354.0, 150.0, 904.0]);
    eq(customer_day_summary($c, '2027-02-03')['items'], [], 'no purchases that day');
});

echo "Credit book import\n";
test('credit book xlsx: reads newest-first sheet, one receipt per day, payments allocated, kept out of reports', function () {
    require_once APP_ROOT . '/includes/credit_book.php';
    require_once APP_ROOT . '/includes/customer_ledger.php';
    $rows = [['Customer: Test Garage X'], ['Mobile: 9000011111'], [], ['Opening Balance', '0'], [],
             ['Date', 'Notes', 'Payment', 'Credit', 'Balance'],
             ['05 Jan 2027', 'Received online', '300', '', '-200'],
             ['04 Jan 2027', 'Received ₹100 cash ₹20 discount', '120', '', '-500'],
             ['03 Jan 2027', "oil\nfilter", '', '400', '-620'],
             ['03 Jan 2027', '', '', '100', '-220'],
             ['30 Sept 2026', 'tube', '', '120', '-120'], [], ['Current Balance', '-200']];
    $ss = []; $sheet = '';
    foreach ($rows as $i => $r) {
        $sheet .= '<row r="' . ($i + 1) . '">';
        foreach ($r as $j => $v) { $ss[] = $v; $sheet .= '<c r="' . chr(65 + $j) . ($i + 1) . '" t="s"><v>' . (count($ss) - 1) . '</v></c>'; }
        $sheet .= '</row>';
    }
    $f = tempnam(sys_get_temp_dir(), 'cb') . '.xlsx';
    $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE);
    $M = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $z->addFromString('xl/workbook.xml', '<workbook xmlns="' . $M . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml" Type="x"/></Relationships>');
    $z->addFromString('xl/sharedStrings.xml', '<sst xmlns="' . $M . '">' . implode('', array_map(fn($v) => '<si><t>' . htmlspecialchars($v) . '</t></si>', $ss)) . '</sst>');
    $z->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="' . $M . '"><sheetData>' . $sheet . '</sheetData></worksheet>');
    $z->close();

    $book = credit_book_read($f);
    eq([$book['name'], $book['mobile'], count($book['entries']), $book['entries'][0]['date'], $book['balance']], ['Test Garage X', '9000011111', 5, '2026-09-30', 200.0]);
    eq($book['entries'][1]['note'], '', 'same-day rows: sheet bottom row first'); eq($book['entries'][2]['note'], 'oil; filter');
    $s = credit_book_import($book, ['name' => 'Test Garage X', 'phone' => '9000011111', 'day_bill' => 1], 1, false, 't.xlsx');
    eq([$s['receipts'], $s['lines'], $s['payments'], $s['balance'], $s['unpaid_receipts']], [2, 3, 3, 200.0, 1]);
    $c = $s['customer_id'];
    $inv = all("SELECT invoice_no, total, status, account_only FROM invoices WHERE customer_id = ? ORDER BY invoice_date", [$c]);
    eq(array_map(fn($r) => [$r['invoice_no'], (float) $r['total'], $r['status'], (int) $r['account_only']], $inv),
       [['ACC2026-27/1', 120.0, 'paid', 1], ['ACC2026-27/2', 500.0, 'partial', 1]]);
    eq(all("SELECT amount, mode FROM customer_payments WHERE customer_id = ? AND paid_on = '2027-01-04' ORDER BY id", [$c]),
       [['amount' => '100.00', 'mode' => 'Cash'], ['amount' => '20.00', 'mode' => 'Discount']], '"₹20 discount" saved as its own entry');
    eq(all("SELECT amount FROM customer_payments WHERE customer_id = ? AND paid_on = '2027-01-05' ORDER BY id", [$c]),
       [['amount' => '300.00']], 'rest goes to the next receipt');
    eq(scalar("SELECT mode FROM customer_payments WHERE customer_id = ? AND paid_on = '2027-01-05'", [$c]), 'UPI');
    eq(customer_ledger($c, '', '')['closing'], 200.0);
    eq((float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND customer_id = ?", [$c]), 0.0, 'kept out of sales queries');
    throws(CreditBookError::class, fn() => credit_book_import($book, ['name' => 'Again', 'phone' => '+91 90000 11111'], 1), 'already exists');
    @unlink($f);
});

test('due reminder timeline: pending, events in time order with running due, split payment shown once', function () {
    require_once APP_ROOT . '/includes/customer_ledger.php';
    $c = insert('customers', ['name' => 'Timeline Test', 'opening_balance' => 1000]);
    $a = insert('invoices', ['invoice_no' => 'TLT/1', 'customer_id' => $c, 'invoice_date' => '2027-03-01', 'total' => 300, 'created_at' => '2027-03-01 10:00:00']);
    $b = insert('invoices', ['invoice_no' => 'TLT/2', 'customer_id' => $c, 'invoice_date' => '2027-03-02', 'total' => 1250, 'created_at' => '2027-03-02 21:37:00']);
    insert('invoice_items', ['invoice_id' => $b, 'description' => 'battery', 'qty' => 1, 'amount' => 1250]);
    foreach ([[$a, 300], [null, 1200]] as [$inv, $amt])   // one 1,500 payment split over a bill + on account
        insert('customer_payments', ['customer_id' => $c, 'invoice_id' => $inv, 'amount' => $amt, 'mode' => 'Cash', 'note' => 'cash', 'paid_on' => '2027-03-02', 'created_at' => '2027-03-02 11:55:00']);
    $t = customer_timeline($c, '2027-03-02', '2027-03-02');
    eq([$t['opening'], count($t['events']), $t['sales'], $t['received'], $t['balance']], [1300.0, 2, 1250.0, 1500.0, 1050.0]);
    eq(array_map(fn($e) => [$e['kind'], $e['amount'], $e['time'], $e['due']], $t['events']),
       [['received', 1500.0, '11:55 AM', -200.0], ['sale', 1250.0, '09:37 PM', 1050.0]], 'payment at noon before the 9:37 PM sale');
    eq($t['events'][1]['note'], 'battery');
});

echo "Retail / dealer pricing\n";
test('dealers get dealer price, falling back to retail then MRP; retail ignores dealer price', function () {
    $it = ['sale_price' => 237.29, 'dealer_price' => 186.44, 'mrp' => 280];
    eq(item_price_for($it, 'retail'), 237.29);
    eq(item_price_for($it, 'dealer'), 186.44);
    eq(item_price_for(['sale_price' => 100, 'dealer_price' => 0, 'mrp' => 120], 'dealer'), 100.0);
    eq(item_price_for(['sale_price' => 0, 'dealer_price' => 0, 'mrp' => 50], 'dealer'), 50.0);
    eq(item_price_for($it, null), 237.29);
});
test('prices including GST: dealer/retail/MRP rules and exact round trip', function () {
    $it = ['sale_price' => 237.288, 'dealer_price' => 186.441, 'mrp' => 0, 'gst_rate' => 18];
    eq(item_price_for($it, 'retail', true), 280.0);
    eq(item_price_for($it, 'dealer', true), 220.0);
    eq(item_price_for($it, 'retail'), 237.29);
    $mrpOnly = ['sale_price' => 0, 'dealer_price' => 0, 'mrp' => 118, 'gst_rate' => 18];
    eq(item_price_for($mrpOnly, 'retail', true), 118.0, 'MRP already includes GST');
    eq(item_price_for($mrpOnly, 'retail'), 100.0, 'MRP without GST');
    foreach ([280, 300, 99.99, 1, 12345.67] as $p) foreach ([0, 5, 12, 18, 28] as $g) eq(with_gst(without_gst($p, $g), $g), round($p, 2), "$p @ $g%");
});
test('customer type defaults to retail and stores dealer', function () {
    $r = insert('customers', ['name' => 'Retail Guy']);
    $d = insert('customers', ['name' => 'Dealer Co', 'customer_type' => 'dealer']);
    eq(scalar("SELECT customer_type FROM customers WHERE id = ?", [$r]), 'retail');
    eq(scalar("SELECT customer_type FROM customers WHERE id = ?", [$d]), 'dealer');
});

test('GST month: day bill counted once (not its receipts), purchase tax split by supplier state', function () {
    save_setting('company_state_code', '33');
    $dc = insert('customers', ['name' => 'DIRECT CUSTOMERS']);
    $b2b = insert('customers', ['name' => 'Shop Trade', 'legal_name' => 'Shop Legal Pvt Ltd', 'gstin' => '33ABCDE1234F1Z5']);
    $day = insert('day_bills', ['invoice_no' => 'T/26', 'bill_date' => '2030-01-05', 'status' => 'closed', 'next_seq' => 3]);
    foreach (['T/26A' => 118, 'T/26B' => 236] as $no => $tot) {
        insert('invoices', ['invoice_no' => $no, 'customer_id' => $dc, 'customer_name' => 'DIRECT CUSTOMERS', 'invoice_date' => '2030-01-05', 'day_bill_id' => $day,
                            'taxable_value' => $tot / 1.18, 'cgst' => $tot * 9 / 118, 'sgst' => $tot * 9 / 118, 'total' => $tot]);
    }
    insert('invoices', ['invoice_no' => 'T/27', 'customer_id' => $b2b, 'customer_name' => 'Shop Trade', 'invoice_date' => '2030-01-06', 'taxable_value' => 1000, 'cgst' => 90, 'sgst' => 90, 'total' => 1180]);
    insert('invoices', ['invoice_no' => 'T/X1', 'invoice_type' => 'non_gst', 'customer_name' => 'Cash', 'invoice_date' => '2030-01-06', 'total' => 500]);
    $M = gst_month('2030-01');
    eq([$M['from'], $M['to']], ['2030-01-01', '2030-01-31']);
    $s = gst_sales_register($M['from'], $M['to']);
    eq(array_column($s, 'invoice_no'), ['T/26', 'T/27'], 'receipts merged into the day bill, non-GST bill left out');
    eq($s[0]['value'], 354.0);
    eq([$s[1]['b2b'], $s[1]['legal_name']], [true, 'Shop Legal Pvt Ltd']);
    eq(gst_totals($s)['value'], 1534.0);

    $local = insert('suppliers', ['name' => 'Local Sup', 'gstin' => '33AAAAA0000A1Z5']);
    $other = insert('suppliers', ['name' => 'Kerala Sup', 'gstin' => '32BBBBB0000B1Z5']);
    insert('purchases', ['supplier_id' => $local, 'bill_no' => 'L1', 'bill_date' => '2030-01-10', 'subtotal' => 1000, 'gst_amount' => 180.01, 'total' => 1180.01]);
    insert('purchases', ['supplier_id' => $other, 'bill_no' => 'K1', 'bill_date' => '2030-01-11', 'subtotal' => 500, 'gst_amount' => 90, 'total' => 590]);
    $p = gst_purchase_register($M['from'], $M['to']);
    eq([$p[0]['cgst'], $p[0]['sgst'], $p[0]['igst']], [90.01, 90.0, 0.0], 'same state: CGST + SGST');
    eq([$p[1]['cgst'], $p[1]['sgst'], $p[1]['igst']], [0.0, 0.0, 90.0], 'other state: IGST');
    $r = gst_rate_summary('purchase', $M['from'], $M['to']);
    eq(round(array_sum(array_column($r, 'taxable')), 2), 1500.0, 'rate-wise equals the register');
    eq(gst_no_key('A/9') < gst_no_key('A/10'), true);
});

echo "Late bills (GST month already filed)\n";
test('late bill number follows that date\'s last bill: …/12LT001, LT002; ordinary series untouched', function () {
    $b = 'LTB2031-32/';
    foreach ([['10', '2031-10-05'], ['12', '2031-10-12'], ['13', '2031-10-20'], ['14', '2031-11-02']] as [$n, $dt]) {
        insert('invoices', ['invoice_no' => $b . $n, 'invoice_type' => 'gst', 'customer_name' => 'X', 'invoice_date' => $dt, 'total' => 100]);
    }
    insert('invoices', ['invoice_no' => $b . '13A', 'invoice_type' => 'gst', 'customer_name' => 'X', 'invoice_date' => '2031-10-14', 'total' => 1]);   // receipt
    eq(next_late_invoice_no('LTB', '2031-10-15'), $b . '12LT001', 'last plain number dated on/before 15-Oct is 12');
    insert('invoices', ['invoice_no' => $b . '12LT001', 'invoice_type' => 'gst', 'customer_name' => 'X', 'invoice_date' => '2031-10-15', 'total' => 1]);
    eq(next_late_invoice_no('LTB', '2031-10-13'), $b . '12LT002');
    eq(next_late_invoice_no('LTB', '2031-10-31'), $b . '13LT001');
    eq(next_invoice_no('LTB', '2031-11-05'), $b . '15', 'ordinary numbering ignores the LT bills');
    $d = insert('day_bills', ['invoice_no' => $b . '16', 'bill_date' => '2031-11-10', 'status' => 'closed', 'next_seq' => 2]);
    eq(next_late_invoice_no('LTB', '2031-11-10'), $b . '16LT001', 'a day bill number counts too');
    eq(next_late_invoice_no('LTB', '2031-04-01'), $b . '0LT001', 'nothing earlier in the year');
});
test('filed months: late bill reported in the month it was entered; the filed month stays as filed', function () {
    save_setting('gst_filed_upto', '2031-10');
    ok(gst_month_filed('2031-10-31') && gst_month_filed('2031-09-01') && !gst_month_filed('2031-11-01'));
    save_setting('gst_filed_upto', 'junk'); eq(gst_filed_upto(), '');
    save_setting('gst_filed_upto', date('Y-m', strtotime('first day of last month')));
    eq(gst_late_period(), date('Y-m'));
    $Oct = gst_month('2031-10'); $Dec = gst_month('2031-12');
    $before = gst_totals(gst_sales_register($Oct['from'], $Oct['to']));
    $id = insert('invoices', ['invoice_no' => 'LTB2031-32/12LT009', 'invoice_type' => 'gst', 'customer_name' => 'Late', 'invoice_date' => '2031-10-15',
        'gst_period' => '2031-12', 'subtotal' => 1000, 'taxable_value' => 1000, 'cgst' => 90, 'sgst' => 90, 'total' => 1180]);
    insert('invoice_items', ['invoice_id' => $id, 'description' => 'Late item', 'hsn_code' => '9999', 'qty' => 1, 'rate' => 1000, 'gst_rate' => 18,
        'taxable_amount' => 1000, 'cgst' => 90, 'sgst' => 90, 'amount' => 1180]);
    eq(gst_totals(gst_sales_register($Oct['from'], $Oct['to'])), $before, 'October register unchanged');
    $dec = gst_sales_register($Dec['from'], $Dec['to']);
    $late = array_values(array_filter($dec, fn($r) => $r['late']));
    eq([count($late), $late[0]['invoice_no'], $late[0]['date']], [1, 'LTB2031-32/12LT009', '2031-10-15'], 'listed in December with its real date');
    eq(end($dec)['late'], true, 'late bills come last');
    $sub = gst_sales_subtotals($dec, $Dec['label']);
    eq(count($sub), 2, 'two subtotals when late bills exist');
    eq(round(array_sum(array_column($sub, 'value')), 2), gst_totals($dec)['value'], 'subtotals add up to the total');
    eq(array_values($sub)[1]['value'], 1180.0, 'previous-period subtotal');
    eq(gst_sales_subtotals(gst_sales_register($Oct['from'], $Oct['to']), 'October 2031'), [], 'no late bills: no subtotals');
    $html = gst_report_html($Dec, ['sales']);
    ok(str_contains($html, 'Subtotal — December 2031 bills') && str_contains($html, 'Subtotal — Previous-period bills (1)'), 'report PDF shows both subtotals');
    ok(!str_contains(gst_report_html($Oct, ['sales']), 'Subtotal'), 'no subtotals without late bills');
    eq(gst_month()['ym'], date('Y-m', strtotime('first day of last month')), 'GST month opens on the previous month');
    $keys = array_map('gst_row_key', $dec);
    throws(RuntimeException::class, fn() => gst_auditor_pdf($Dec, $keys), 'Tick at least one');
    $cov = gst_report_html($Dec, ['sales'], true, ['LTB2031-32/12LT009']);
    ok(str_contains($cov, 'Bill copies attached: ' . (count($dec) - 1) . ' of ' . count($dec)) && str_contains($cov, 'Not attached: LTB2031-32/12LT009'), 'cover says what is attached');
    ok(str_contains($cov, 'LTB2031-32/12LT009</td>'), 'cover register still lists every bill');
    $openKeys = array_map('gst_row_key', array_filter($dec, fn($r) => $r['open']));
    $all = gst_auditor_pdf($Dec, $openKeys);   // joined in PHP, no exec()
    $pages = preg_match_all('/\/Type\s*\/Page(?![a-z])/', $all);
    ok(!str_contains($all, '/Producer'), 'joined by pdf_join, not the pdfunite fallback');
    ok(str_starts_with($all, '%PDF-') && $pages >= count($dec) - count($openKeys) + 1, "auditor PDF joined without pdfunite ($pages pages)");
    require_once APP_ROOT . '/includes/pdf_join.php';
    throws(RuntimeException::class, fn() => pdf_join(['not a pdf']), 'not a PDF');
    ok(str_contains($cov, 'LTB2031-32/12LT009</b> was billed on 15-Oct-2031 (October 2031) and is reported in December 2031'), 'cover explains the late bill');
    // background export: started, stepped to the end, the PDF kept for download, other users cannot see it
    require_once APP_ROOT . '/includes/exports.php';
    foreach (export_list(777001) as $old) export_delete($old['id']);   // left by an earlier failed run
    $job = export_start_gst_bills(777001, $Dec, $openKeys);
    eq($job['total'], count($dec) - count($openKeys) + 1, 'export job: register + bills');
    ok(export_get($job['id'], 777002) === null && !export_list(777002), 'export job hidden from another user');
    for ($i = 0; $i < 50 && ($j = export_step($job['id'], 777001))['status'] === 'running'; $i++);
    eq($j['status'], 'ready', 'export job finished: ' . $j['error']);
    eq($j['done'], $j['total'], 'export job counted every part');
    $res = export_dir($job['id']) . '/result';
    ok(is_file($res) && preg_match_all('/\/Type\s*\/Page(?![a-z])/', file_get_contents($res)) === $pages, 'export job PDF has the same pages');
    ok(!glob(export_dir($job['id']) . '/part_*'), 'export job parts removed after joining');
    export_delete($job['id']);
    ok(!is_dir(export_dir($job['id'])) && !export_list(777001), 'export job deleted');
    throws(RuntimeException::class, fn() => export_dir('../etc'), 'Unknown export');
    // all GST files in one ZIP, then shared as a secret link
    $job = export_start_gst_zip(777001, $Dec, $openKeys, true);
    for ($i = 0; $i < 80 && ($j = export_step($job['id'], 777001))['status'] === 'running'; $i++);
    eq($j['status'], 'ready', 'zip job finished: ' . $j['error']);
    $z = new ZipArchive(); $z->open(export_dir($job['id']) . '/result');
    $names = []; for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i);
    ok(count(array_filter($names, fn($n) => preg_match('/_gst_(sales|purchase|hsn)_dec_2031\.csv$|_gst_report_dec_2031\.pdf$|^GSTR1_.*\.zip$|^GSTR3B_.*\.csv$|_sales_gst_bills_dec_2031\.pdf$/', $n))) === 7, 'zip has the 7 files: ' . implode(', ', $names));
    ok(str_starts_with($z->getFromName(array_values(array_filter($names, fn($n) => str_ends_with($n, '_sales_gst_bills_dec_2031.pdf')))[0]), '%PDF-'), 'zip bills PDF is a PDF');
    $z->close();
    $sh = export_share($job['id'], 777001);
    ok(export_share_find($sh['token'])['hash'] === $sh['hash'] && export_share_find(str_repeat('0', 48)) === null && export_share_find('x') === null, 'share found by its token only');
    ok(filesize(export_share_file($sh)) === $j['size'] && count(export_shares(777001)) === 1 && !export_shares(777002), 'share kept for its owner');
    throws(RuntimeException::class, fn() => export_share($job['id'], 777002), 'Only a finished export');
    export_delete($job['id']);
    ok(export_share_find($sh['token']) !== null, 'share outlives the export job');
    $exp = json_decode(file_get_contents(export_share_dir() . "/{$sh['hash']}.json"), true); $exp['expires'] = time() - 1;
    file_put_contents(export_share_dir() . "/{$sh['hash']}.json", json_encode($exp));
    ok(export_share_find($sh['token']) === null && !is_file(export_share_file($sh)), 'expired share removed');
    $job = export_start_gst_zip(777001, $Dec, array_map('gst_row_key', $dec), false);   // no bills ticked: still the other files
    eq(count($job['tasks']), 4, 'zip without bills or GSTR: 4 files');
    export_delete($job['id']);
    ok(in_array('9999', array_column(gst_hsn_summary($Dec['from'], $Dec['to']), 'hsn'), true), 'HSN summary of December');
    ok(!in_array('9999', array_column(gst_hsn_summary($Oct['from'], $Oct['to']), 'hsn'), true), 'not in October HSN');
    eq(array_sum(array_column(gst_rate_summary('sales', $Dec['from'], $Dec['to']), 'cgst')) >= 90, true, 'rate-wise of December');
    save_setting('gst_filed_upto', '');
});

echo "\nBill kept with a saved purchase\n";
test('attach, replace and remove a bill on a purchase', function () use ($supA, $itOil) {
    db()->beginTransaction();
    $pid = create_purchase(['supplier_id' => $supA, 'bill_no' => 'ATT-1', 'bill_date' => '2026-12-03',
        'lines' => [['item_id' => $itOil, 'pn' => '', 'name' => 'Oil Filter', 'qty' => 1, 'rate' => 10, 'gst' => 18]]], 1);
    db()->commit();
    ok(purchase_bill_file($pid) === null, 'none at first');
    throws(BillUploadError::class, fn() => purchase_attach_bill($pid, tmp_file('not a picture'), 1, false), 'not a JPG');
    ok(purchase_bill_file($pid) === null, 'bad file: nothing kept');
    throws(BillUploadError::class, fn() => purchase_attach_bill(999999, tmp_file(png_bytes(800, 600)), 1, false), 'not found');
    purchase_attach_bill($pid, tmp_file(pdf_bill_bytes(1)), 1, false);
    $a = purchase_bill_file($pid);
    ok($a && bill_image_path($a['image_file']) && bill_pdf_path($a['image_file']), 'PDF kept with its picture');
    purchase_attach_bill($pid, tmp_file(png_bytes(800, 600)), 1, false);
    $b = purchase_bill_file($pid);
    ok($b['id'] !== $a['id'] && bill_image_path($b['image_file']) && !bill_pdf_path($b['image_file']), 'replaced by the photo');
    ok(!bill_image_path($a['image_file']) && !bill_pdf_path($a['image_file']), 'old files deleted');
    eq((int) scalar("SELECT COUNT(*) FROM purchase_bill_drafts WHERE purchase_id = ? AND status = 'saved'", [$pid]), 1, 'one bill per purchase');
    ok(purchase_remove_bill($pid) && purchase_bill_file($pid) === null && !bill_image_path($b['image_file']), 'removed with its file');
    ok(!purchase_remove_bill($pid), 'nothing left to remove');
    // several files (app 1.69.1): added one by one, each removed alone; an older app replaces and removes only the newest
    $x = array_map(fn($f) => purchase_attach_bill($pid, $f, 1, false, true), [tmp_file(png_bytes(800, 600)), tmp_file(pdf_bill_bytes(1)), tmp_file(png_bytes(700, 500))]);
    eq(array_column(purchase_bill_files($pid), 'id'), $x, 'all three kept');
    ok(purchase_remove_bill($pid, $x[1]) && !purchase_remove_bill($pid, $x[1]) && !purchase_remove_bill(999999, $x[0]), 'only that one, only on its purchase');
    $n = purchase_attach_bill($pid, tmp_file(png_bytes(640, 480)), 1, false);
    eq(array_column(purchase_bill_files($pid), 'id'), [$x[0], $n], 'the newest replaced, the first stays');
    for ($i = 2; $i < PURCHASE_BILLS_MAX; $i++) purchase_attach_bill($pid, tmp_file(png_bytes(640, 480)), 1, false, true);
    throws(BillUploadError::class, fn() => purchase_attach_bill($pid, tmp_file(png_bytes(640, 480)), 1, false, true), 'At most');
    while (purchase_remove_bill($pid));
    eq(purchase_bill_files($pid), []);
});
test('a PDF this server cannot draw is still kept with the purchase (with a "PDF bill" card)', function () use ($supA, $itOil) {
    db()->beginTransaction();
    $pid = create_purchase(['supplier_id' => $supA, 'bill_no' => 'ATT-2', 'bill_date' => '2026-12-04',
        'lines' => [['item_id' => $itOil, 'pn' => '', 'name' => 'Oil Filter', 'qty' => 1, 'rate' => 10, 'gst' => 18]]], 1);
    db()->commit();
    $pdf = "%PDF-1.4\n<< /Type /Page >> not drawable %%EOF";   // the photo entry refuses this one (test above)
    purchase_attach_bill($pid, tmp_file($pdf), 1, false);
    $a = purchase_bill_file($pid);
    ok($a && bill_pdf_path($a['image_file']), 'kept');
    eq(file_get_contents(bill_pdf_path($a['image_file'])), $pdf, 'the PDF as uploaded');
    [$w, $h] = getimagesize(bill_image_path($a['image_file']));
    ok($w === 1240 && $h === 1754, 'page-shaped card as its picture');
    purchase_remove_bill($pid);
});

echo "\nSupplier payment receipt / purchase bill slip\n";
test('receipt: old balance, paid, balance now; purchase slip: lines, totals, paid, returned, due', function () use ($itOil) {
    require_once APP_ROOT . '/includes/stock_ops.php';
    $sid = insert('suppliers', ['name' => 'Slip Supplier', 'phone' => '98765 43210', 'opening_balance' => 500]);
    db()->beginTransaction();
    $pid = create_purchase(['supplier_id' => $sid, 'bill_no' => 'SL-1', 'bill_date' => '2026-12-01', 'other_charges' => 0.4, 'paid_amount' => 100, 'pay_mode' => 'Cash',
        'lines' => [['item_id' => $itOil, 'pn' => '', 'name' => 'Oil Filter', 'qty' => 2, 'free' => 1, 'rate' => 100, 'gst' => 18]]], 1);
    db()->commit();
    $pay = insert('supplier_payments', ['supplier_id' => $sid, 'purchase_id' => $pid, 'amount' => 50, 'mode' => 'UPI', 'paid_on' => '2026-12-02']);
    q("UPDATE purchases SET paid_amount = paid_amount + 50 WHERE id = ?", [$pid]);
    $back = insert('supplier_payments', ['supplier_id' => $sid, 'amount' => -20, 'mode' => 'Cash', 'paid_on' => '2026-12-03']);   // money they gave us
    $a = supplier_payment_slip($pay);
    eq($a['before'], 500 + 236.4 - 100, 'old balance = opening + bill - paid with it');
    eq([$a['amount'], $a['balance'], $a['in'], $a['bill_no'], $a['wa']], [50.0, 586.4, false, 'SL-1', '919876543210'], 'paid, now, bill, WhatsApp');
    $b = supplier_payment_slip($back);
    eq([$b['in'], $b['amount'], $b['before'], $b['balance']], [true, 20.0, 586.4, 606.4], 'money from the supplier raises what we owe');
    $first = (int) scalar("SELECT id FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry'", [$pid]);
    eq(supplier_payment_slip($first)['note'], '', 'purchase-entry payment: no note');
    ok(supplier_payment_slip(999999) === null, 'missing payment');
    ok(str_contains(supplier_payment_slip_text($a, 'Shop', 'en'), 'Old balance payable to you: Rs. 636.40') && str_contains(supplier_payment_slip_text($a, 'Shop', 'ta'), 'செலுத்தியது'), 'WhatsApp text');
    $s = purchase_slip($pid);
    eq([$s['subtotal'], $s['gst'], $s['other'], $s['total'], $s['paid'], $s['due'], $s['balance']], [200.0, 36.0, 0.4, 236.4, 150.0, 86.4, 606.4], 'totals, paid, due, balance');
    eq([$s['lines'][0]['qty'], $s['lines'][0]['free'], $s['lines'][0]['amount']], [2.0, 1.0, 200.0], 'line');
    ok(purchase_slip(999999) === null, 'missing purchase');
});

echo "\nAccount statement slip\n";
test('statement slip: opening, entries with running balance, totals, closing for customers and suppliers', function () {
    require_once APP_ROOT . '/includes/account_slip.php';
    $cid = insert('customers', ['name' => 'Slip Customer', 'phone' => '9894292663', 'opening_balance' => 300]);
    insert('invoices', ['invoice_no' => 'ST/1', 'customer_id' => $cid, 'invoice_date' => '2026-11-10', 'total' => 100, 'paid_amount' => 0]);   // before the period
    insert('invoices', ['invoice_no' => 'ST/2', 'customer_id' => $cid, 'invoice_date' => '2026-12-02', 'total' => 850, 'paid_amount' => 200]);
    insert('customer_payments', ['customer_id' => $cid, 'amount' => 500, 'mode' => 'UPI', 'paid_on' => '2026-12-03']);
    $c = account_slip('customer', $cid, '2026-12-01', '2026-12-31');
    eq([$c['opening'], count($c['rows']), $c['up'], $c['down'], $c['closing'], $c['wa']], [400.0, 3, 850.0, 700.0, 550.0, '919894292663'], 'customer figures');
    eq([$c['rows'][0]['up'], $c['rows'][1]['up'], $c['rows'][2]['balance']], [true, false, 550.0], 'bill raises, payment lowers');
    eq(account_slip_balance($c, -20)[0], 'Advance with us', 'customer advance words');
    $sid = insert('suppliers', ['name' => 'Slip Supplier 2', 'opening_balance' => 1000]);
    insert('purchases', ['supplier_id' => $sid, 'bill_no' => 'PB-1', 'bill_date' => '2026-12-02', 'subtotal' => 1000, 'gst_amount' => 180, 'total' => 1180]);
    insert('supplier_payments', ['supplier_id' => $sid, 'amount' => 2500, 'mode' => 'Cash', 'paid_on' => '2026-12-03']);
    $s = account_slip('supplier', $sid, '', '');
    eq([$s['opening'], $s['up'], $s['down'], $s['closing'], $s['rows'][0]['text']], [1000.0, 1180.0, 2500.0, -320.0, 'Purchase'], 'supplier figures');
    eq(account_slip_balance($s, $s['closing']), ['Supplier owes us', 'adv', 320.0], 'supplier owes us');
    ok(str_contains(account_slip_text($s, 'Shop'), 'Closing: Supplier owes us Rs. 320'), 'WhatsApp text');
    ok(account_slip('customer', 999999, '', '') === null, 'missing account');
});

/* ---------------------------------------------------------------- cleanup */
exec('rm -rf ' . escapeshellarg(INVOICE_PDF_DIR));
@rmdir(sys_get_temp_dir() . '/vendhan_exports_' . substr(sha1(APP_ROOT), 0, 12));   // export jobs folder (empty by now)
echo "\nAI usage: cost log, switches\n";
require_once APP_ROOT . '/includes/ai.php';
test('cost per model family', function () {
    eq(ai_cost_usd('claude-haiku-5-5', 1_000_000, 0), 0.10);
    eq(ai_cost_usd('claude-haiku-5-5', 4000, 2000), 0.0014);
    eq(ai_cost_usd('claude-opus-5-5', 1_000_000, 1_000_000), 24.0);
    eq(ai_cost_usd('something-new', 1_000_000, 0), 4.0, 'unknown model counted at the Opus price');
});
test('each answer is logged with its cost, numbers only', function () {
    $before = (int) scalar("SELECT COUNT(*) FROM ai_log");
    ai_log_use('bill_read', 'claude-haiku-5-5', (object) ['inputTokens' => 5000, 'outputTokens' => 3000], 77);
    $r = one("SELECT * FROM ai_log ORDER BY id DESC LIMIT 1");
    eq((int) scalar("SELECT COUNT(*) FROM ai_log"), $before + 1);
    eq([$r['feature'], (int) $r['input_tokens'], (int) $r['output_tokens'], (int) $r['ref_id']], ['bill_read', 5000, 3000, 77]);
    eq((float) $r['cost_usd'], 0.002, 'Haiku: 5000 in + 3000 out');
    ok($r['install_id'] === null, 'this site');
    $t = ai_month_totals(1)[date('Y-m')]['bill_read'];
    ok($t['uses'] >= 1 && $t['usd'] >= 0.002, 'month totals');
    ai_log_use('voice', 'claude-haiku-5-5', (object) ['inputTokens' => 100, 'outputTokens' => 50], null, ['install_id' => str_repeat('a', 32), 'company' => 'Other Shop']);
    eq(ai_month_totals(1)[date('Y-m')]['voice'] ?? null, null, 'AI run for another copy is not this site\'s own use');
});
test('provider switch: a copy told "off" stops using the AI', function () {
    ok(ai_blocked_reason() === null, 'on by default');
    ai_apply_server_answer(['ai_off' => true]);
    ok(str_contains((string) ai_blocked_reason(), 'switched off'), 'off');
    ai_apply_server_answer(['status' => 'unknown']);   // an answer without the switch changes nothing
    ok(ai_blocked_reason() !== null, 'still off');
    ai_apply_server_answer(['ai_off' => false]);
    ok(ai_blocked_reason() === null, 'on again');
});
test('licence server: reports stored per copy, switches per copy and for all', function () {
    $iid = str_repeat('b', 32);
    ai_server_store_report(['install_id' => $iid, 'ai_usage' => json_encode([date('Y-m') => ['bill_read' => ['uses' => 3, 'in' => 9000, 'out' => 6000, 'usd' => 0.0039], 'hack' => ['uses' => 9]]])],
                           ['company' => 'Phoenix', 'app_url' => 'https://phoenix.example/']);
    $r = one("SELECT * FROM ai_remote_usage WHERE install_id = ?", [$iid]);
    eq([(int) $r['uses'], $r['company']], [3, 'Phoenix']);
    eq((int) scalar("SELECT COUNT(*) FROM ai_remote_usage WHERE install_id = ?", [$iid]), 1, 'unknown features ignored');
    ai_server_store_report(['install_id' => $iid, 'ai_usage' => json_encode([date('Y-m') => ['bill_read' => ['uses' => 4, 'usd' => 0.005]]])], ['company' => 'Phoenix']);
    eq((int) scalar("SELECT uses FROM ai_remote_usage WHERE install_id = ?", [$iid]), 4, 'a newer report replaces the total');
    ai_server_store_report(['install_id' => str_repeat('c', 32), 'ai_usage' => '{}'], null);
    eq((int) scalar("SELECT COUNT(*) FROM ai_remote_usage WHERE install_id = ?", [str_repeat('c', 32)]), 0, 'a copy that did not prove itself is ignored');
    ok(!ai_server_off_for($iid));
    q("INSERT INTO ai_blocked (install_id) VALUES (?)", [$iid]);
    ok(ai_server_off_for($iid) && !ai_server_off_for(str_repeat('d', 32)), 'one copy off');
    save_setting('ai_off_all', '1');
    ok(ai_server_off_for(str_repeat('d', 32)), 'all off');
    save_setting('ai_off_all', '');
});
test('bill reading is refused (no charge) while the provider has it off', function () {
    save_setting('ai_off_provider', '1');
    try { throws(BillExtractError::class, fn() => bill_extract(__FILE__, null), 'switched off'); } finally { save_setting('ai_off_provider', ''); }
});

echo "What each supplier calls our products (V053)\n";
test('a written name is remembered per supplier, and a new pick replaces it', function () use ($supA, $supB, $itOil, $itBrk) {
    ok(bill_memory_get($supA, '', '20/40 350ml') === null, 'nothing yet');
    bill_memory_learn($supA, '', '20/40 350ml', $itOil);
    eq(bill_memory_get($supA, '', '20-40  350 ML'), $itOil);   // only spaces / punctuation / case differ
    ok(bill_memory_get($supA, '', '20/40 500ml') === null, 'another written name is not the same');
    ok(bill_memory_get($supB, '', '20/40 350ml') === null, 'another supplier does not share it');
    bill_memory_learn($supA, '', '20/40 350ml', $itBrk);
    eq(bill_memory_get($supA, '', '20/40 350ml'), $itBrk);
});
test('the review form picks the remembered product by itself', function () use ($supA, $itBrk) {
    $f = bill_review_form_from_draft(['data' => ['supplier' => ['name' => null, 'gstin' => null, 'phone' => null, 'address' => null],
        'lines' => [['pn' => '', 'name' => '20/40 350ml', 'hsn' => '', 'qty' => 20, 'rate' => 65, 'gst' => 0, 'flags' => []]]]], $supA);
    eq($f['lines'][0]['match'], (string) $itBrk); ok($f['lines'][0]['memo'], 'marked as remembered');
});
test('balance before a bill leaves out that bill, later bills and payments made from its date', function () use ($supC, $itOil) {
    q("UPDATE suppliers SET opening_balance = 98000 WHERE id = ?", [$supC]);
    $base = supplier_balance_before($supC, '2026-12-05', 0) - 98000;   // bills already in the test data before that date
    db()->beginTransaction();
    $p = create_purchase(['supplier_id' => $supC, 'bill_no' => '5506', 'bill_date' => '2026-12-05', 'lines' => [['pn' => 'OF-1001', 'item_id' => $itOil, 'name' => 'Oil', 'qty' => 1, 'rate' => 14115, 'gst' => 0]]], 1, false);
    db()->commit();
    insert('supplier_payments', ['supplier_id' => $supC, 'amount' => 500, 'mode' => 'Cash', 'paid_on' => '2026-12-05', 'created_by' => 1]);
    eq(supplier_balance_before($supC, '2026-12-05', (int) $p), round(98000 + $base, 2));
    eq(supplier_balance_before($supC, '2026-12-06', 0), round(98000 + $base + 14115 - 500, 2));
});

test('bill photo review: discount as % or ₹ per line → the net rate saved; read discount % shown as rate before discount', function () {
    $P = ['pn' => ['A', 'B', 'C', 'D'], 'name' => ['a', 'b', 'c', 'd'], 'qty' => [10, 4, 3, 2], 'rate' => [100, 250, 99.99, 50],
          'disc' => ['10', '100', '', '120'], 'disc_type' => ['pct', 'amt', 'pct', 'pct'], 'gst' => [18, 18, 18, 18], 'match' => ['new', 'new', 'new', 'new']];
    $f = bill_review_form_from_post($P);
    eq($f['lines'][0]['rate'], 90.0, '10 % off 100');
    eq($f['lines'][1]['rate'], 225.0, '₹100 off 4 × 250 = 900 → 225 each');
    eq($f['lines'][2]['rate'], 99.99, 'no discount: rate as typed');
    eq($f['lines'][0]['grate'], 100.0); eq($f['lines'][1]['disc_type'], 'amt');
    $f2 = bill_review_form_from_post(['pn' => ['X'], 'name' => ['x'], 'qty' => [2], 'rate' => [50], 'disc' => ['150'], 'disc_type' => ['amt'], 'gst' => [18], 'match' => ['new']]);
    eq($f2['lines'][0]['rate'], -25.0, 'more than the line');
    $old = bill_review_form_from_post(['pn' => ['Y'], 'name' => ['y'], 'qty' => [3], 'rate' => [80], 'gst' => [18], 'match' => ['new']]);   // the app / an old page: no disc boxes
    eq($old['lines'][0]['rate'], 80.0, 'no disc field: rate is the net rate');
    $d = bill_review_form_from_draft(['data' => ['supplier' => ['name' => null, 'gstin' => null, 'phone' => null, 'address' => null],
        'lines' => [['pn' => '', 'name' => 'Brake', 'hsn' => '', 'qty' => 5, 'rate' => 85, 'unit_rate' => 100, 'discount' => 15, 'gst' => 18, 'flags' => []]]]]);
    eq([$d['lines'][0]['grate'], $d['lines'][0]['disc'], $d['lines'][0]['rate']], [100.0, 15.0, 85]);
    // the bill's own discount, before the taxable subtotal: spread over the net rates
    $b = bill_review_form_from_post(['pn' => ['A', 'B'], 'name' => ['a', 'b'], 'qty' => [10, 2], 'rate' => [100, 500], 'disc' => ['10', ''], 'disc_type' => ['pct', 'pct'],
        'gst' => [18, 18], 'match' => ['new', 'new'], 'bill_disc' => '190', 'bill_disc_type' => 'amt']);   // lines 900 + 1000 = 1900, ₹190 off = 10 %
    eq([$b['lines'][0]['rate'], $b['lines'][1]['rate'], $b['bill_disc_off']], [81.0, 450.0, 190.0]);
    $b2 = bill_review_form_from_post(['pn' => ['A'], 'name' => ['a'], 'qty' => [4], 'rate' => [250], 'gst' => [18], 'match' => ['new'], 'bill_disc' => '5', 'bill_disc_type' => 'pct']);
    eq($b2['lines'][0]['rate'], 237.5, '5 % off the bill');
    $none = bill_review_form_from_post(['pn' => ['A'], 'name' => ['a'], 'qty' => [4], 'rate' => [250], 'gst' => [18], 'match' => ['new']]);
    eq([$none['lines'][0]['rate'], $none['bill_disc_off']], [250.0, 0.0]);
});

echo "App 1.28: messages, calculator check, edition switches, reviews, voice on the screen\n";
require_once __DIR__ . '/../includes/app_messages.php';
require_once __DIR__ . '/../includes/owner_messages.php';
require_once __DIR__ . '/../includes/calc_check.php';
require_once __DIR__ . '/../includes/voice.php';
test('calculator check: wrong lines and a wrong total are found, rounding to the rupee is fine', function () {
    $r = calc_check_math(['lines' => [['text' => 'oil', 'qty' => 2, 'rate' => 350, 'amount' => 700], ['text' => 'brake', 'qty' => 3, 'rate' => 120, 'amount' => 380],
        ['text' => 'less', 'qty' => null, 'rate' => null, 'amount' => 50, 'minus' => true], ['text' => 'nut', 'qty' => 3, 'rate' => 3.33, 'amount' => 10]], 'written_total' => 1030]);
    ok($r['lines'][0]['ok'] && !$r['lines'][1]['ok'] && $r['lines'][3]['ok'], 'line checks');
    eq($r['lines'][1]['right'], 360.0);
    eq($r['total']['right'], 1019.99); ok(!$r['total']['ok'] && !$r['all_ok'], 'total is wrong');
    $g = calc_check_math(['lines' => [['qty' => 2, 'rate' => 50, 'amount' => 100]], 'written_total' => 100]);
    ok($g['all_ok'], 'all right');
});
test('calculator check: subtotal, money received and balance (40 + 10 = 50, received 30, balance 20)', function () {
    $l = fn($t, $a, $k = null) => ['text' => $t, 'qty' => null, 'rate' => null, 'amount' => $a, 'minus' => false] + ($k ? ['kind' => $k] : []);
    $note = [$l('DC Inner', 40, 'item'), $l('Tunin', 10, 'item'), $l('', 50, 'subtotal'), $l('Varavu', 30, 'received'), $l('Balance', 20, 'balance')];
    $r = calc_check_math(['lines' => $note, 'written_total' => 20]);
    ok($r['all_ok'], 'all right'); eq([$r['total']['right'], $r['total']['written'], $r['total']['balance']], [20.0, 20.0, true]);
    $plain = array_map(fn($x) => ['kind' => 'item'] + $x, $note);   // every line called an item: the words and the sums sort it out
    $r = calc_check_math(['lines' => $plain, 'written_total' => 20]);
    ok($r['all_ok'], 'kinds not told'); eq($r['total']['right'], 20.0);
    $note[4]['amount'] = 25; $r = calc_check_math(['lines' => $note, 'written_total' => 25]);
    eq([$r['all_ok'], $r['total']['right'], $r['lines'][4]['ok']], [false, 20.0, false], 'a wrong balance');
    $r = calc_check_math(['lines' => [$l('Old balance', 100, 'balance'), $l('Oil', 50, 'item'), $l('paid', 120)], 'written_total' => 30]);
    ok($r['all_ok'], 'an old balance is added'); eq($r['total']['right'], 30.0);
    $r = calc_check_math(['lines' => [$l('', 50), $l('', 30), $l('', 80)], 'written_total' => 160]);
    ok($r['all_ok'], 'a real third figure stays an item');
});
test('a message reaches only the users it was sent to; read marks it read', function () {
    ok(appmsg_ready(), 'V054 tables');
    $u2 = (int) insert('users', ['username' => 'msgtest', 'password_hash' => 'x', 'name' => 'Msg Test', 'role' => 'staff', 'active' => 1]);
    $u3 = (int) insert('users', ['username' => 'msgtest2', 'password_hash' => 'x', 'name' => 'Other', 'role' => 'staff', 'active' => 1]);
    $id = appmsg_create('Hello', 'Body text', appmsg_file_from_bytes("hi\n", 'note.txt'), [$u2], ['name' => 'Billora']);
    ok($id > 0, 'made');
    eq(count(appmsg_inbox($u3)), 0, 'the other user did not get it');
    eq(appmsg_unread($u2), 1);
    $in = appmsg_inbox($u2);
    eq($in[0]['title'], 'Hello');
    ok(appmsg_get($id, $u3) === null, 'another user cannot open it');
    appmsg_mark_read($id, $u2);
    eq(appmsg_unread($u2), 0);
    ok(appmsg_status($id)[0]['read_at'] !== null, 'status shows read');
    // Mark all as read: only this user's unread ones
    appmsg_create('A', 'a', null, [$u2, $u3]); appmsg_create('B', 'b', null, [$u2]);
    eq(appmsg_unread($u2), 2);
    eq(appmsg_mark_all_read($u2), 2, 'two marked');
    eq(appmsg_unread($u2), 0); eq(appmsg_unread($u3), 1, 'the other user keeps theirs unread');
    eq(appmsg_mark_all_read($u2), 0, 'nothing left');
});
test('edition switches: the owner can turn a feature on or off for an edition (not on the licence server)', function () {
    $ed = edition(); $before = edition_has('themes');
    save_setting('edition_switches', json_encode(['themes' => [$ed => !$before], 'nonsense' => [$ed => true]]));
    eq(edition_has('themes'), licence_is_server() ? $before : !$before);
    ok(!isset(edition_switches()['nonsense']), 'unknown features are dropped');
    save_setting('edition_switches', '');
    eq(edition_has('themes'), $before);
});
test('the owner sends to companies: a company message reaches its admins, a main message and an update every user', function () {
    if (!scalar("SELECT 1 FROM users WHERE role = 'admin' AND active = 1")) insert('users', ['username' => 'ownmsgadm', 'password_hash' => 'x', 'name' => 'Adm', 'role' => 'admin', 'active' => 1]);
    if ((int) scalar("SELECT COUNT(*) FROM users WHERE role <> 'admin' AND active = 1") === 0) insert('users', ['username' => 'ownmsgstaff', 'password_hash' => 'x', 'name' => 'Staff', 'role' => 'staff', 'active' => 1]);
    $admins = owner_recipients('admins'); $all = owner_recipients('all');
    ok($admins && count($admins) < count($all), 'admins are fewer than everyone');
    foreach ($admins as $a) eq(scalar("SELECT role FROM users WHERE id = ?", [$a]), 'admin');
    [$id] = owner_send('To the company', 'Hi', null, [0], 'admins', 1);
    eq((int) scalar("SELECT COUNT(*) FROM app_message_to mt JOIN app_messages m ON m.id = mt.message_id WHERE m.owner_id = ?", [$id]), count($admins));
    [$id] = owner_send('New app', 'Update', null, [0], 'admins', 1, 'update');   // an update always goes to everyone
    eq((int) scalar("SELECT COUNT(*) FROM app_message_to mt JOIN app_messages m ON m.id = mt.message_id WHERE m.owner_id = ?", [$id]), count($all));
    throws(RuntimeException::class, fn() => owner_send('x', 'y', null, [], 'all', 1), 'companies');
});
test('a release notice waits as a draft; the owner edits and approves it, then it goes out', function () {
    $id = (int) insert('owner_messages', ['kind' => 'update', 'title' => 'Billora 9.9.9 is ready', 'body' => 'Old text', 'status' => 'draft', 'source' => 'release:9.9.9', 'audience' => 'all']);
    $sent = fn() => (int) scalar("SELECT COUNT(*) FROM app_message_to mt JOIN app_messages m ON m.id = mt.message_id WHERE m.owner_id = ?", [$id]);
    eq($sent(), 0, 'nothing sent while a draft');
    ok(in_array($id, array_map('intval', array_column(owner_drafts(), 'id'))), 'listed as a draft');
    ok(!in_array($id, array_map('intval', array_column(owner_sent(), 'id'))), 'not in Sent');
    owner_draft_approve($id, 'Billora 9.9.9', 'Edited text', 'update', [0], 'admins');
    eq(scalar("SELECT status FROM owner_messages WHERE id = ?", [$id]), 'sent');
    eq($sent(), count(owner_recipients('all')), 'an update reaches every user');
    eq(scalar("SELECT body FROM app_messages WHERE owner_id = ?", [$id]), 'Edited text');
    throws(RuntimeException::class, fn() => owner_draft_approve($id, 'x', 'y', 'message', [0], 'all'), 'already sent');
    if (licence_is_server()) { ok(owner_release_draft('9.9.9') === 0, 'one draft per release'); }
    else ok(owner_release_draft('9.9.8') === 0, 'drafts are made only on the licence server');
});
test('reviews show on the website only after approval', function () {
    $id = review_store(null, 'Test shop', ['name' => 'Ravi', 'city' => 'Madurai', 'rating' => 9, 'comment' => 'Very good', 'ver' => '1.28.0']);
    eq(count(reviews_public()), 0);
    q("UPDATE app_reviews SET status = 'approved', decided_at = NOW() WHERE id = ?", [$id]);
    $p = reviews_public(); eq(count($p), 1); eq($p[0]['rating'], 5);
});
test("a shop's logo comes with its review: kept small, given out only once approved", function () {
    $im = imagecreatetruecolor(900, 600); imagefill($im, 0, 0, imagecolorallocate($im, 20, 90, 200));
    ob_start(); imagepng($im); $png = ob_get_clean();
    $small = review_logo_thumb($png);
    ok($small !== null, 'a picture becomes a small copy');
    $sz = getimagesizefromstring($small); eq($sz[0], 200); eq($sz[1], 133);
    eq(review_logo_thumb('not a picture'), null);
    $id = review_store(7, 'Logo shop', ['name' => 'Meena', 'city' => '', 'rating' => 4, 'comment' => 'Nice', 'ver' => '1.28.5', 'logo' => $small]);
    eq(review_logo_bytes((string) $id), null);   // waiting for approval: not given out
    q("UPDATE app_reviews SET status = 'approved', decided_at = NOW() WHERE id = ?", [$id]);
    eq(review_logo_bytes((string) $id), $small);
    $mine = array_values(array_filter(reviews_public(), fn($r) => $r['shop'] === 'Logo shop'));
    ok(str_contains((string) $mine[0]['logo'], 'testimonials.php?logo=' . $id . '&v='), 'the website gets the logo address');
    eq(review_logo_bytes('1 OR 1=1'), null);
});
test("a login's photo (Settings → Users) goes on its reviews before the logo, and to the app's lock screen", function () {
    $im = imagecreatetruecolor(600, 600); imagefill($im, 0, 0, imagecolorallocate($im, 240, 160, 20));
    ob_start(); imagepng($im); $png = ob_get_clean();
    $small = review_logo_thumb($png, 256);
    $uid = insert('users', ['name' => 'Photo Person', 'username' => 'photo_person', 'password_hash' => 'x', 'role' => 'staff']);
    eq(user_photo_data_url($uid), null);
    q("UPDATE users SET photo = ? WHERE id = ?", [$small, $uid]);
    ok(str_starts_with((string) user_photo_data_url($uid), 'data:image/'), 'the app gets the photo');
    // a review sent from another shop with the writer's photo
    $id = review_store(9, 'Photo shop', ['name' => 'Photo Person', 'city' => '', 'rating' => 5, 'comment' => 'Super', 'ver' => '1.29.0', 'photo' => $small]);
    q("UPDATE app_reviews SET status = 'approved', decided_at = NOW() WHERE id = ?", [$id]);
    $r = array_values(array_filter(reviews_public(), fn($x) => $x['shop'] === 'Photo shop'))[0];
    ok(str_contains((string) $r['photo'], 'testimonials.php?logo=p' . $id . '&v='), 'the website gets the photo address');
    eq(review_logo_bytes('p' . $id), $small);
    // this site's own shop: an older review picks up the photo its login has now (matched by name)
    $own = review_store(null, 'Own shop', ['name' => 'Photo Person', 'city' => '', 'rating' => 5, 'comment' => 'Own', 'ver' => '1.29.0']);
    q("UPDATE app_reviews SET status = 'approved', decided_at = NOW() WHERE id = ?", [$own]);
    $r = array_values(array_filter(reviews_public(), fn($x) => $x['shop'] === 'Own shop'))[0];
    ok($r['photo'] !== null, 'own review shows the login photo');
    eq(review_logo_bytes('p' . $own), $small);
});
test('low-stock alert: the first check only remembers; a product that goes low later tells the admins once', function () {
    require_once APP_ROOT . '/includes/low_stock.php';
    require_once APP_ROOT . '/includes/barcode.php';
    $adm = insert('users', ['name' => 'Stock Admin', 'username' => 'stock_admin', 'password_hash' => 'x', 'role' => 'admin']);
    $a = insert('items', ['name' => 'Oil filter LS', 'part_number' => 'LS-OF1', 'unit' => 'pcs', 'stock_qty' => 1, 'reorder_level' => 5, 'sale_price' => 100]);
    eq(low_stock_check(true), 0);                       // first time: only remembers what is low now
    $b = insert('items', ['name' => 'Air filter LS', 'part_number' => 'LS-AF1', 'unit' => 'pcs', 'stock_qty' => 10, 'reorder_level' => 3, 'sale_price' => 100]);
    eq(low_stock_check(true), 0);
    q("UPDATE items SET stock_qty = 2 WHERE id = ?", [$b]);
    eq(low_stock_check(true), 1);                       // Air filter went low → one alert
    $m = one("SELECT m.kind, m.title FROM app_messages m JOIN app_message_to t ON t.message_id = m.id WHERE t.user_id = ? ORDER BY m.id DESC LIMIT 1", [$adm]);
    eq($m['kind'], 'stock'); ok(str_contains($m['title'], 'Air filter LS'), 'the title names it');
    eq(low_stock_check(true), 0);                       // not again
    q("UPDATE items SET stock_qty = 20 WHERE id = ?", [$b]); low_stock_check(true);
    q("UPDATE items SET stock_qty = 1 WHERE id = ?", [$b]);
    eq(low_stock_check(true), 1);                       // back above, then low again → alerts again
});
test('barcode for a product without one: an in-shop EAN-13 from its number, saved once, found by search', function () {
    require_once APP_ROOT . '/includes/barcode.php';
    $id = insert('items', ['name' => 'No code part', 'part_number' => 'BC-NC1', 'unit' => 'pcs', 'stock_qty' => 3, 'sale_price' => 50]);
    $c = item_barcode_ensure($id);
    ok(is_ean13($c) && str_starts_with($c, '20'), 'valid in-shop EAN-13');
    eq(item_barcode_ensure($id), $c);                   // the same next time
    eq((int) scalar("SELECT id FROM items WHERE barcode = ?", [$c]), $id);
    $own = insert('items', ['name' => 'Maker code part', 'part_number' => 'BC-MK1', 'unit' => 'pcs', 'barcode' => '8901234567890', 'sale_price' => 50]);
    eq(item_barcode_ensure($own), '8901234567890');     // the maker's barcode stays
    ok(str_contains(barcode_svg($c), '<svg'), 'label picture');
    ok(str_contains(barcode_svg('AB-12'), '<svg'), 'Code 128 for other codes');
});
test('barcode label sheets: A4 pages, with / without name and MRP, used stickers skipped, limits', function () {
    require_once APP_ROOT . '/includes/barcode.php';
    eq(label_counts('5:2,x:1,7:0,5:9,8:99999'), [5 => 2, 8 => LABELS_EACH_MAX]);
    eq(array_sum(label_counts(implode(',', array_map(fn($i) => "$i:500", range(1, 9))))), LABELS_MAX);
    foreach (LABEL_LAYOUTS as $k => $l) if (empty($l['roll'])) ok(2 * $l['left'] + $l['cols'] * $l['w'] + ($l['cols'] - 1) * $l['gap'] <= 211 && $l['top'] + $l['rows'] * $l['h'] <= 297, "$k fits A4");
    $it = ['id' => 5, 'name' => 'Oil <b>', 'part_number' => 'P5', 'brand' => 'BR', 'barcode' => '2000000000572', 'mrp' => 120, 'sale_price' => 100, 'gst_rate' => 18, 'price_includes_gst' => 1];
    $h = label_sheet_html([$it], [5 => 41], ['layout' => 'a4-40', 'name' => true, 'mrp' => true]);
    eq([substr_count($h, 'class="page"'), substr_count($h, 'class="lbl"'), substr_count($h, 'MRP ₹120.00'), substr_count($h, 'Oil &lt;b&gt;')], [2, 41, 41, 41]);
    $h = label_sheet_html([$it], [5 => 2], ['layout' => 'a4-40', 'skip' => 39]);
    eq([substr_count($h, 'class="page"'), substr_count($h, 'class="lbl"'), str_contains($h, '₹'), str_contains($h, 'Oil')], [2, 2, false, false]);
    $sub = fn(array $o, array $x = []) => preg_match('~class="sub">([^<]*)<~', label_sheet_html([$x + $it + ['category' => 'Oils']], [5 => 1], $o + ['layout' => 'a4-40']), $m) ? $m[1] : '';
    eq([$sub(['name' => 1]), $sub(['name' => 1, 'brand' => 1, 'cat' => 1]), $sub(['brand' => 1]), $sub(['cat' => 1]), $sub([]), $sub(['cat' => 1], ['category' => null]), $sub(['name' => 1, 'brand' => 1, 'layout' => 'a4-65'])],
       ['P5', 'P5 · BR · Oils', 'BR', 'Oils', '', '', 'BR']);
    eq(label_price(['mrp' => 0] + $it), '₹118.00');   // no MRP: the selling price as the Stock list shows it
    eq(substr_count(label_sheet_html([['barcode' => ''] + $it], [5 => 2], ['layout' => 'a4-40']), 'class="page"'), 0);
    eq(substr_count(label_sheet_html([$it], [5 => 3], ['layout' => 'r50-25', 'skip' => 5]), 'class="page"'), 3);
});
test('voice on Purchases: stock questions are asked to open Stock; on Home it answers as before', function () {
    $r = voice_resolve_screen(['intent' => 'question', 'question' => 'stock', 'subject' => 'oil'], false, 'purchases', 'stock of oil');
    eq($r['do'], 'elsewhere'); eq($r['page'], 'items');
    $r = voice_resolve_screen(['intent' => 'question', 'question' => 'supplier_due', 'subject' => 'x'], false, 'stock', 'how much do we owe x');
    eq($r['do'], 'elsewhere'); eq($r['page'], 'suppliers');
    $r = voice_resolve_screen(['intent' => 'navigate', 'page' => 'items'], false, 'purchases', 'open stock');
    ok($r['do'] !== 'elsewhere', 'going somewhere is not asked');
});

array_map('unlink', glob(BILL_STORAGE_DIR . '/*') ?: []);
@rmdir(BILL_STORAGE_DIR);
db()->exec('DROP DATABASE IF EXISTS vendhan_test');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
