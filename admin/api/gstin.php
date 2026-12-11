<?php
// GSTIN search for the supplier form (includes/gstin_lookup.php).
//   POST (with _csrf) gstin, [id = the supplier being edited]
//   -> {ok: true, gstin, legal_name, trade_name, address, state_code, state, status, registered_on, type, existing}
//   -> {ok: false, error, existing}   existing = {id, name, url} of a saved supplier with the same GSTIN (other than id)
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/gstin_lookup.php';
require_login();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'POST only']); exit; }
if (!can('suppliers.create') && !can('suppliers.edit')) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Not allowed.']); exit; }
if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['_csrf'] ?? ''))) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Session expired — reload the page and try again.']); exit; }

$gstin = norm_key_gstin((string) post('gstin'));
$id    = (int) post('id');

$existing = null;
if ($gstin !== '') {
    $row = one("SELECT id, name FROM suppliers WHERE REPLACE(UPPER(gstin), ' ', '') = ? AND id <> ? ORDER BY active DESC, id LIMIT 1", [$gstin, $id]);
    if ($row) $existing = ['id' => (int) $row['id'], 'name' => $row['name'], 'url' => url('admin/suppliers/view.php?id=' . $row['id'])];
}
$own = norm_key_gstin((string) setting('company_gstin', ''));
if ($gstin !== '' && $gstin === $own) { echo json_encode(['ok' => false, 'error' => 'This is your own shop\'s GSTIN, not the supplier\'s.', 'existing' => null]); exit; }

// The same GSTIN searched again in this session: no second charge.
$cache = &$_SESSION['gstin_lookup'];
if (!is_array($cache)) $cache = [];
if (isset($cache[$gstin])) { $r = $cache[$gstin]; }
else {
    $r = gstin_lookup($gstin);
    if ($r['ok']) { $cache[$gstin] = $r; if (count($cache) > 30) array_shift($cache); }
}
echo json_encode($r + ['existing' => $existing]);
