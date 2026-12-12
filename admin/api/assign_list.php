<?php
// Lists for the two-panel bulk picker (includes/assign_list.php, assets/js/dual-pick.js), recently used first.
//   GET ?user=N    what a login may see (Settings → Users): {ok, name, route, party_scope, item_scope, kinds: {customer: {rows, chosen}, …}}
//   GET ?route=1   customers for a route (Route Collection → Routes): {ok, rows}
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/assign_list.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
$out = function (array $r, int $code = 200) { http_response_code($code); echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; };

if (isset($_GET['route'])) {
    if (!can('route.routes')) $out(['ok' => false, 'error' => __('Not allowed.')], 403);
    $out(['ok' => true, 'rows' => assign_rows('customer')]);
}

if (!can('settings.users') || !party_scope_ready()) $out(['ok' => false, 'error' => __('Not allowed.')], 403);
$u = one("SELECT * FROM users WHERE id = ?", [(int) get('user')]);
if (!$u || $u['role'] === 'admin') $out(['ok' => false, 'error' => __('Login not found.')], 404);
$route = is_route_user($u);   // their customers come from the routes in the weekly schedule
$kinds = [];
foreach (array_merge($route ? [] : ['customer'], ['supplier'], item_scope_ready() ? ['item'] : []) as $k) {
    $mine = array_keys(party_ids($k, (int) $u['id']));
    $kinds[$k] = ['rows' => assign_rows($k, $mine), 'chosen' => $mine];
}
$out(['ok' => true, 'name' => $u['name'], 'route' => $route, 'route_customers' => $route ? count(party_ids('customer', (int) $u['id'])) : 0,
      'party_scope' => !empty($u['party_scope']), 'item_scope' => !empty($u['item_scope']), 'kinds' => $kinds]);
