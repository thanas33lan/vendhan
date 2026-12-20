<?php
// Download product photos (JPG).
//   ?id=<product>             its photos: one = a JPG, more = a ZIP
//   ?id=<product>&photo=<id>  one photo
//   (nothing)                 the photos of all active products, in one ZIP
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/item_photos.php';
require_login();
need('items.view');

$id = (int) get('id');
$back = $id ? 'admin/items/view.php?id=' . $id : 'admin/items/index.php';
if ($id) {
    item_guard($id);
    $it = one("SELECT id, name, group_id FROM items WHERE id = ?", [$id]);
    if (!$it) { flash('Product not found', 'danger'); redirect('admin/items/index.php'); }
    $photos = array_map(fn($p) => $p + ['name' => $it['name']], item_photos((int) ($it['group_id'] ?: $id)));   // pack sizes share the first size's photos
    if ($pid = (int) get('photo')) $photos = array_values(array_filter($photos, fn($p) => (int) $p['id'] === $pid));
    $zipName = item_photo_name((string) $it['name']) . ' photos';
} else {
    $photos = item_photos_ready() ? all("SELECT p.id, p.file, i.name FROM item_images p JOIN items i ON i.id = p.item_id WHERE i.active = 1 AND " . item_sql('i.id') . " ORDER BY i.name, i.id, p.sort, p.id") : [];
    $zipName = 'product-photos-' . date('Y-m-d');
}
session_write_close();   // a big ZIP does not hold up the other pages
set_time_limit(600);

$send = function (string $type, string $name, int $size) {
    header('Content-Type: ' . $type);
    header('Content-Length: ' . $size);
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
};
if ($id && count($photos) === 1 && ($jpg = item_photo_jpg((string) $photos[0]['file'])) !== null) {
    $send('image/jpeg', item_photo_name((string) $photos[0]['name']) . '.jpg', strlen($jpg));
    echo $jpg;
    exit;
}
$zip = $photos ? item_photos_zip($photos) : null;
if ($zip === null) { @session_start(); flash('There are no photos to download.', 'warning'); redirect($back); }
$send('application/zip', $zipName . '.zip', (int) filesize($zip));
while (ob_get_level()) ob_end_clean();
readfile($zip);
@unlink($zip);
