<?php
// A label photo without a readable barcode → the serial numbers printed on it, read by AI (assets/js/serials.js).
//   POST (with _csrf) photo=<file> → {ok, serials:[…]} | {ok:false, error}. Enterprise / Premium, like the other AI photo reading.
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/photo_read.php';
require_once __DIR__ . '/../../includes/party_files.php';
require_login();
header('Content-Type: application/json');
header('Cache-Control: no-store');
$fail = function (string $m): never { exit(json_encode(['ok' => false, 'error' => $m], JSON_UNESCAPED_UNICODE)); };
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Send a photo.');
check_csrf();
if (!can('items.edit') && !can('items.create') && !can('purchases.create') && !can('bills.create')) $fail('Not allowed.');
if (!photo_read_allowed()) $fail('No barcode or QR code found on this photo. Take it closer, or type the number.');
$tmp = (string) ($_FILES['photo']['tmp_name'] ?? '');
if ($tmp === '' || !is_uploaded_file($tmp)) $fail('The photo did not arrive — try again.');
@set_time_limit(120);
try { echo json_encode(['ok' => true, 'serials' => serial_read(party_file_jpeg($tmp)['data'])], JSON_UNESCAPED_UNICODE); }
catch (RuntimeException $e) { $fail($e->getMessage()); }
