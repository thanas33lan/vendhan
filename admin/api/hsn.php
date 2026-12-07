<?php
// HSN search for the product forms: ?q=<product name or code digits>[&cat=<category>] → [{code, desc, yours}]
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/hsn.php';
require_login();
header('Content-Type: application/json');
echo json_encode(hsn_search(mb_substr(trim(get('q')), 0, 150), 10, mb_substr(trim(get('cat')), 0, 80)));
