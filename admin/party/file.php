<?php
// A photo of old records (opening balance) of a customer / supplier — only for signed-in users who may see that party.
//   ?id=<party_files id>   (&thumb=1 → small preview)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/party_files.php';
require_login();

$f = party_files_ready() ? one("SELECT * FROM party_files WHERE id = ?", [(int) get('id')]) : null;
if (!$f) error_page(404, 'Photo not found', 'It may have been removed.', [['Go back', 'back', true], ['Dashboard', url('admin/')]]);
need($f['party_type'] === 'customer' ? 'customers.view' : 'suppliers.view');

$data = $f['data'];
if (get('thumb')) {
    $img = @imagecreatefromstring($data);
    if ($img) {
        $k = min(1, 320 / max(imagesx($img), imagesy($img)));
        $t = imagescale($img, max(1, (int) round(imagesx($img) * $k)), -1, IMG_BICUBIC);
        ob_start(); imagejpeg($t ?: $img, null, 75); $data = (string) ob_get_clean();
    }
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . strlen($data));
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo((string) $f['title'], PATHINFO_FILENAME) ?: 'photo') . '.jpg"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
echo $data;
