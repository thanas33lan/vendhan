<?php
// Ctrl+K on the website: customers, suppliers, products and bills for what was typed (includes/find.php).
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/find.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(find_all((string) get('q')), JSON_UNESCAPED_UNICODE);
