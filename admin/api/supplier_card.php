<?php
// The supplier panel on the purchase pages (includes/supplier_card.php, assets/js/supplier-card.js).
//   GET  ?id=N [&bill_no=X]              -> {ok, supplier: {...}, same_bill: [...]}
//   POST (with _csrf) id (0 = new), name, legal_name, gstin, state_code, address, phone, phone2
//                                        -> {ok, supplier: {...}} | {ok: false, error}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/gstin_lookup.php';
require_once __DIR__ . '/../../includes/supplier_card.php';
require_login();
header('Content-Type: application/json');
$out = function (array $r, int $code = 200) { http_response_code($code); echo json_encode($r); exit; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) $out(['ok' => false, 'error' => 'Session expired — reload the page and try again.'], 403);
    $id = (int) post('id');
    if (!can($id ? 'suppliers.edit' : 'suppliers.create')) $out(['ok' => false, 'error' => 'You are not allowed to ' . ($id ? 'change' : 'add') . ' suppliers.'], 403);
    if ($id && (!party_allowed('supplier', $id) || !one("SELECT id FROM suppliers WHERE id = ?", [$id]))) $out(['ok' => false, 'error' => 'Supplier not found.'], 404);
    [$sid, $err] = supplier_quick_save($_POST, $id);
    if ($err) $out(['ok' => false, 'error' => $err]);
    $out(['ok' => true, 'created' => !$id, 'supplier' => supplier_card_info($sid)]);
}

if (!can('purchases.create') && !can('purchases.edit') && !can('suppliers.view')) $out(['ok' => false, 'error' => 'Not allowed.'], 403);
$id = (int) get('id');
if (!$id || !party_allowed('supplier', $id)) $out(['ok' => false, 'error' => 'Supplier not found.'], 404);
$info = supplier_card_info($id);
if (!$info) $out(['ok' => false, 'error' => 'Supplier not found.'], 404);
$out(['ok' => true, 'supplier' => $info, 'same_bill' => supplier_card_same_bill($id, (string) get('bill_no')),
    'can_edit' => can('suppliers.edit'), 'can_search' => can('suppliers.create') || can('suppliers.edit')]);
