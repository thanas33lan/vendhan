<?php
// Serial numbers of a product that are in stock — the picker on bills (assets/js/serials.js).
//   GET ?item_id=<id>[&q=<part>][&purchase_id=<id> — only from that purchase (returns)] → {"serials":["A1","A2",…]}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/serials.php';
require_login();
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['serials' => serials_in_stock((int) get('item_id'), trim((string) get('q')), 300, (int) get('purchase_id'))], JSON_UNESCAPED_UNICODE);
