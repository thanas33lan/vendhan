<?php
/**
 * The barcode labels themselves: only the stickers, in their real size (shown and printed in the frame of label.php).
 * POST items = "id:labels,…", layout, name, brand, cat, mrp, lines, skip, dx, dy.
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/barcode.php';
require_login();
need('items.view');
check_csrf();

$counts = label_counts((string) post('items'));
$rows = $counts ? all("SELECT id, name, part_number, brand, category, sale_price, mrp, gst_rate, price_includes_gst, barcode FROM items WHERE id IN (" . implode(',', array_keys($counts)) . ") AND " . item_sql('id')) : [];
$pos = array_flip(array_keys($counts));   // in the order of the list
usort($rows, fn($a, $b) => $pos[(int) $a['id']] <=> $pos[(int) $b['id']]);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-store');
echo label_sheet_html($rows, $counts, ['layout' => (string) post('layout'), 'name' => (bool) post('name'), 'brand' => (bool) post('brand'), 'cat' => (bool) post('cat'), 'mrp' => (bool) post('mrp'),
    'lines' => (bool) post('lines'), 'skip' => (int) post('skip'), 'dx' => (float) post('dx'), 'dy' => (float) post('dy')]);
