<?php
// A serial number, bill number or product name → what the shop's records say (includes/warranty.php), for the warranty forms. GET ?q=
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/warranty.php';
require_login();
need('service.manage');
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['rows' => service_on() ? warranty_lookup((string) get('q')) : []], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
