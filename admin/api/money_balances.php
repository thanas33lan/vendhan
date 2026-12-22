<?php
// Balances of cash in hand and every bank account now, for the account choice on payment forms: {ok, bal: {"0": 2132, "1": 583}}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/books.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!can('books.view')) { http_response_code(403); echo json_encode(['ok' => false]); exit; }
echo json_encode(['ok' => true, 'bal' => (object) money_balances()]);
