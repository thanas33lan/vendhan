<?php
/** A login's photo (V056) for Settings → Users — signed-in people of this shop only. */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/owner_messages.php';
require_login();
$b = user_photo_bytes((int) ($_GET['id'] ?? 0));
if ($b === null) { http_response_code(404); exit; }
header('Content-Type: ' . (str_starts_with($b, "\x89PNG") ? 'image/png' : 'image/webp'));
header('Cache-Control: private, max-age=31536000');
header('Content-Length: ' . strlen($b));
echo $b;
