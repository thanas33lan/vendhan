<?php
// The shop's UPI QR with an amount, for the payment form on the customer page: GET ?id=N&amount=850 → {ok, qr, amount, vpa, payee}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/upi.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
$out = function (array $r, int $code = 200) { http_response_code($code); echo json_encode($r, JSON_UNESCAPED_UNICODE); exit; };
if (!can('payments.receive')) $out(['ok' => false, 'error' => __('Not allowed.')], 403);
$id = (int) get('id');
party_guard('customer', $id);
$name = (string) scalar("SELECT name FROM customers WHERE id = ?", [$id]);
$q = $name === '' ? null : upi_collect_qr((float) get('amount'), 'Payment ' . mb_substr($name, 0, 40));
$out($q ? ['ok' => true] + $q : ['ok' => false]);
