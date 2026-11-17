<?php
// "Mark as seen" for supplier price-change notifications: one product (item_id) or all (item_id = 0).
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_login();
check_csrf();
need_page();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('admin/items/index.php');
$itemId = (int) post('item_id');
$n = q("UPDATE item_price_changes SET seen_at = NOW() WHERE seen_at IS NULL" . ($itemId ? ' AND item_id = ?' : ''), $itemId ? [$itemId] : [])->rowCount();
flash($n ? 'Price updates marked as seen.' : 'Nothing new.');
$back = (string) post('back');
// only a path inside this app (no open redirect)
if ($back !== '' && str_starts_with($back, BASE_URL) && !str_contains($back, '//')) { header('Location: ' . $back); exit; }
redirect($itemId ? 'admin/items/edit.php?id=' . $itemId : 'admin/items/index.php');
