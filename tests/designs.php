<?php
/**
 * App 1.63: bill, receipt and WhatsApp designs — which edition may use which, the fallback, and every design really prints
 * the same bill (same total, GST, one page). Throwaway database, dropped at the end.   php tests/designs.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_NAME', 'vendhan_test_designs');
define('INVOICE_PDF_DIR', sys_get_temp_dir() . '/vendhan_designs_' . getmypid());
require __DIR__ . '/../config/config.php';
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS vendhan_test_designs'); $root->exec('CREATE DATABASE vendhan_test_designs CHARACTER SET utf8mb4'); $root->exec('USE vendhan_test_designs');
$root->exec(file_get_contents(__DIR__ . '/../config/schema.sql'));
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/receipt_pdf.php';
require_once __DIR__ . '/../includes/doc_designs.php';
register_shutdown_function(function () use ($root) { $root->exec('DROP DATABASE IF EXISTS vendhan_test_designs'); @rmdir(INVOICE_PDF_DIR); });
$pass = $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) $pass++; else $fail++; echo $c ? '  ok   ' : '  FAIL ', $m, "\n"; }
$allow = fn(int $l) => save_setting('edition_switches', json_encode(['templates' => ['demo' => $l >= 1], 'posters' => ['demo' => $l >= 2]]));

ok(in_array('templates', EDITION_FEATURES_OFF['professional'], true) && in_array('templates', EDITION_FEATURES_OFF['demo'], true) && !in_array('templates', EDITION_FEATURES_OFF['enterprise'], true), 'designs: Enterprise and above');
ok(in_array('posters', EDITION_FEATURES_OFF['enterprise'], true) && !isset(EDITION_FEATURES_OFF['premium']), 'posters: Premium only');
$allow(0); ok(design_level() === 0 && design_of('bill') === 'modern' && !design_save('bill', 'band') && design_save('bill', 'tally') && design_of('bill') === 'tally', 'level 0: the two standard bills only');
$allow(1); ok(design_save('bill', 'band') && design_of('bill') === 'band' && !design_save('bill', 'royal') && !design_save('bill', 'nope') && !design_save('x', 'band'), 'level 1: five designs, not the Premium ones');
$allow(2); ok(design_save('bill', 'royal') && design_save('receipt', 'royal') && design_save('wa', 'aurora') && design_of('wa') === 'aurora', 'level 2: the Premium ones');
$allow(0); ok(design_of('bill') === 'modern' && design_of('receipt') === 'thermal' && design_of('wa') === 'classic', 'a lower edition falls back to the standard design');
$allow(2); ok(design_of('bill') === 'royal', '… and the choice comes back with the edition');
foreach (['bill' => 5, 'receipt' => 6, 'wa' => 5] as $k => $n) ok(count(array_filter(DESIGN_KINDS[$k][1], fn($d) => $d[2] <= 1)) === $n, "$k: $n designs without Premium");
$js = file_get_contents(__DIR__ . '/../mobile/www/designs.js');
foreach (WA_DESIGNS as $k => [$n, , $l]) ok((bool) preg_match("/\b$k: \['" . preg_quote($n) . "', $l,/", $js), "the app draws the WhatsApp design $k");
foreach (DESIGN_KINDS as $k => [, $list]) foreach (array_keys($list) as $d) if (!is_file(__DIR__ . "/../assets/img/designs/$k-$d.webp")) ok(false, "picture of $k-$d");

save_setting('company_name', 'Kaveri Auto Spares'); save_setting('company_gstin', '33ABCDE1234F1Z5'); save_setting('upi_id', 'kaveri@okbank');
$id = insert('invoices', ['invoice_no' => 'KAS/118', 'invoice_type' => 'gst', 'invoice_date' => today(), 'customer_name' => 'Anand Two Wheelers', 'subtotal' => 1000, 'taxable_value' => 1000, 'cgst' => 90, 'sgst' => 90, 'total' => 1180, 'status' => 'unpaid', 'payment_mode' => 'Credit']);
insert('invoice_items', ['invoice_id' => $id, 'description' => 'Fork Oil', 'qty' => 10, 'rate' => 100, 'gst_rate' => 18, 'hsn_code' => '27101990', 'amount' => 1180, 'taxable_amount' => 1000]);
foreach (array_keys(BILL_DESIGNS) as $d) {
    design_save('bill', $d); $h = invoice_pdf_html_for(invoice_pdf_data($id)); $pdf = invoice_pdf_render($h);
    ok(str_contains($h, '1,180.00') && str_contains($h, 'KAS/118') && str_contains($h, '33ABCDE1234F1Z5') && str_contains($h, '27101990') && $pdf->getCanvas()->get_page_count() === 1, "bill $d: total, number, GSTIN, HSN, one page");
}
foreach (array_keys(RECEIPT_DESIGNS) as $d) { design_save('receipt', $d); $h = receipt_pdf_html($id); ok(str_contains($h, '1,180.00') && substr_count($h, 'KAVERI AUTO SPARES') === 1 && str_contains($h, 'receipt-end') && strlen(receipt_pdf_bytes($id)) > 3000, "receipt $d: total, shop once, prints"); }
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
