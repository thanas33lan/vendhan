<?php
/**
 * Route collection (migration V061, docs/route-collection): field staff visit the customers on their route.
 *
 * Phase 1 — admin setup:
 *   is_route_user($u)                 is this login a route user (its role has "Route line collection role" ticked)?
 *   route_role_apply($roleId, $on)    tick / untick the flag on a role: switches off everything outside ROUTE_ROLE_ALLOW,
 *                                     forces party_scope on for its users and gives them their routes' customers
 *   route_for_date($userId, $date)    the route a user visits on a date (a one-day change wins over the weekly schedule)
 *   route_sync_parties($userId)       user_parties (customers) = customers on the user's routes; call after every change
 *   route_discount_pct($cust, $item)  discount % from MRP: product > brand > customer > the product's own dealer price
 *
 * A route role is enforced in role_denied() (includes/auth.php) too: privileges outside ROUTE_ROLE_ALLOW stay denied even
 * when one is switched back on, and privileges added by later updates (which start "allowed") are denied for it.
 */
require_once __DIR__ . '/party_scope.php';

/** The only privileges a route line collection role may have: statements, past bills, quotations, the app. */
const ROUTE_ROLE_ALLOW = ['customers.view', 'bills.view', 'quotes.view', 'quotes.create', 'quotes.edit', 'mobile.use'];

/** Settings → Route collection: key => [label, default, unit]. */
const ROUTE_SETTINGS = [
    'route_radius_m'     => ['Check-in radius', '100', 'm'],
    'route_away_m'       => ['Auto check-out when away more than', '250', 'm'],
    'route_away_min'     => ['… for at least', '3', 'min'],
    'route_delay_min'    => ['Delay limit (asks a reason after)', '30', 'min'],
    'route_gps_min'      => ['GPS point every', '2', 'min'],
    'route_auto_end'     => ['Auto End Day at', '21:00', ''],
    'route_idle_min'     => ['Idle stop shown on the timeline after', '10', 'min'],
    'route_overdue_days' => ['Overdue highlight after (from bill date)', '15', 'days'],
    'route_voice_max_s'  => ['Voice order max length', '120', 'sec'],
    'route_rank_weights' => ['Rank weights: collection / visits / overdue / proof', '40,25,20,15', ''],
];

/** Reason lists (route_reasons.type => label). */
const ROUTE_REASON_TYPES = ['nocollect' => 'No collection', 'delay' => 'Delay', 'reject' => 'Reject collection'];

/** V061 applied? */
function route_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { scalar("SELECT is_route_collection FROM roles LIMIT 1"); scalar("SELECT 1 FROM routes LIMIT 1"); $ok[$k] = true; }
        catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** Slugs of the route line collection roles: [slug => true]. route_role_slugs(true) forgets the cache. */
function route_role_slugs(bool $reset = false): array
{
    static $cache = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if ($reset) { $cache = []; return []; }
    if (!isset($cache[$k])) {
        $cache[$k] = [];
        if (route_ready()) foreach (all("SELECT slug FROM roles WHERE is_route_collection = 1 AND slug <> 'admin'") as $r) $cache[$k][$r['slug']] = true;
    }
    return $cache[$k];
}

function is_route_role(string $slug): bool
{
    return $slug !== 'admin' && isset(route_role_slugs()[$slug]);
}

/** Is this login (default: the signed-in one) a route user? The owner (admin) never is. */
function is_route_user(?array $u = null): bool
{
    $u = $u ?? (function_exists('current_user') ? current_user() : null);
    return $u !== null && is_route_role((string) $u['role']);
}

/** Privileges a route role can never have (used by role_denied()): every privilege outside ROUTE_ROLE_ALLOW. */
function route_role_forced_denials(string $slug): array
{
    if (!is_route_role($slug)) return [];
    return array_values(array_diff(array_column(all("SELECT perm FROM permissions"), 'perm'), ROUTE_ROLE_ALLOW));   // role_denied() caches it
}

/** Active route users (for the schedule grid). */
function route_users(): array
{
    $slugs = array_keys(route_role_slugs());
    if (!$slugs) return [];
    return all("SELECT id, name, username, role, route_any_customer FROM users WHERE active = 1 AND role IN (" . implode(',', array_fill(0, count($slugs), '?')) . ") ORDER BY name", $slugs);
}

/**
 * Tick / untick "Route line collection role". Ticking switches off every privilege outside ROUTE_ROLE_ALLOW, turns on
 * party_scope for the role's users and maps their routes' customers to them. Unticking only clears the flag: the switches
 * stay as they are for the admin to turn back on.
 */
function route_role_apply(int $roleId, bool $on): void
{
    $role = one("SELECT * FROM roles WHERE id = ?", [$roleId]);
    if (!$role) throw new RuntimeException('Role not found.');
    if ($role['slug'] === 'admin' && $on) throw new RuntimeException('The Admin role cannot be a route collection role.');
    q("UPDATE roles SET is_route_collection = ? WHERE id = ?", [$on ? 1 : 0, $roleId]);
    route_role_slugs(true);
    if (function_exists('role_denied')) role_denied('*');
    if (!$on) return;
    foreach (all("SELECT perm FROM permissions") as $p) {
        if (in_array($p['perm'], ROUTE_ROLE_ALLOW, true)) continue;
        q("INSERT INTO role_permissions (role_id, perm, allowed) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE allowed = 0", [$roleId, $p['perm']]);
    }
    q("UPDATE users SET party_scope = 1 WHERE role = ?", [$role['slug']]);
    foreach (all("SELECT id FROM users WHERE role = ?", [$role['slug']]) as $u) route_sync_parties((int) $u['id']);
}

/** A login was given a role (Settings → Users): a route role turns party_scope on and maps the routes' customers. */
function route_user_assigned(int $userId): void
{
    if (!route_ready()) return;
    $u = one("SELECT id, role FROM users WHERE id = ?", [$userId]);
    if (!$u || !is_route_role((string) $u['role'])) return;
    q("UPDATE users SET party_scope = 1 WHERE id = ?", [$userId]);
    route_sync_parties($userId);
}

/**
 * The route of a user on a date: ['route_id' => int|null, 'name' => string, 'absent' => bool, 'source' => 'override'|'weekly'],
 * or null when nothing is planned. A one-day change (route or leave) wins over the weekly schedule; inactive routes count as none.
 */
function route_for_date(int $userId, string $date): ?array
{
    if (!route_ready()) return null;
    $o = one("SELECT o.route_id, o.absent, o.note, r.name, r.active FROM route_schedule_overrides o LEFT JOIN routes r ON r.id = o.route_id
              WHERE o.user_id = ? AND o.day = ?", [$userId, $date]);
    if ($o) {
        if ($o['absent']) return ['route_id' => null, 'name' => '', 'absent' => true, 'source' => 'override', 'note' => $o['note']];
        if ($o['route_id'] && $o['active']) return ['route_id' => (int) $o['route_id'], 'name' => $o['name'], 'absent' => false, 'source' => 'override', 'note' => $o['note']];
    }
    $w = one("SELECT s.route_id, r.name FROM route_schedule s JOIN routes r ON r.id = s.route_id AND r.active = 1
              WHERE s.user_id = ? AND s.weekday = ?", [$userId, (int) date('N', strtotime($date))]);
    return $w ? ['route_id' => (int) $w['route_id'], 'name' => $w['name'], 'absent' => false, 'source' => 'weekly', 'note' => null] : null;
}

/**
 * A route user's customers = customers on every active route in their weekly schedule or in a one-day change from today on.
 * Replaces only the user's customer mappings (suppliers / products stay). Returns how many customers they now see.
 */
function route_sync_parties(int $userId): int
{
    if (!route_ready()) return 0;
    $u = one("SELECT id, role FROM users WHERE id = ?", [$userId]);
    if (!$u || !is_route_role((string) $u['role'])) return 0;
    $ids = array_column(all("SELECT DISTINCT rc.customer_id FROM route_customers rc JOIN routes r ON r.id = rc.route_id AND r.active = 1
        WHERE rc.route_id IN (SELECT route_id FROM route_schedule WHERE user_id = ?
                              UNION SELECT route_id FROM route_schedule_overrides WHERE user_id = ? AND day >= ? AND route_id IS NOT NULL)",
        [$userId, $userId, today()]), 'customer_id');
    party_set_for_user($userId, 'customer', $ids);
    return count($ids);
}

/** A route (or its customers) changed: re-map every user who visits it. */
function route_sync_route(int $routeId): void
{
    foreach (all("SELECT user_id FROM route_schedule WHERE route_id = ? UNION SELECT user_id FROM route_schedule_overrides WHERE route_id = ? AND day >= ?",
                 [$routeId, $routeId, today()]) as $r) route_sync_parties((int) $r['user_id']);
}

/** Once a day (first page / app call): re-map every route user, so the customers of a one-day change that has passed drop off. */
function route_daily_sync(): void
{
    if (!route_ready() || !route_role_slugs()) return;
    if ((string) setting('route_sync_day', '') === today()) return;
    save_setting('route_sync_day', today());
    foreach (route_users() as $u) route_sync_parties((int) $u['id']);
}

/** Replace a route's customers: $rows = [[customer_id, radius_m|null], …] in visiting order. */
function route_save_customers(int $routeId, array $rows): void
{
    q("DELETE FROM route_customers WHERE route_id = ?", [$routeId]);
    $seq = 0; $seen = [];
    foreach ($rows as [$cid, $radius]) {
        $cid = (int) $cid;
        if ($cid <= 0 || isset($seen[$cid])) continue;
        $seen[$cid] = true;
        $radius = $radius === null || $radius === '' ? null : max(10, min(5000, (int) $radius));
        q("INSERT INTO route_customers (route_id, customer_id, seq, radius_m) VALUES (?, ?, ?, ?)", [$routeId, $cid, ++$seq, $radius]);
    }
    route_sync_route($routeId);
}

/** A setting of Settings → Route collection (with its default). */
function route_setting(string $key): string
{
    return (string) setting($key, ROUTE_SETTINGS[$key][1] ?? '');
}

/** A product's own discount from its MRP: the dealer price (incl. GST) set on the product, as % below the MRP. */
function route_item_dealer_pct(array $item): float
{
    $mrp = (float) ($item['mrp'] ?? 0);
    $dealer = (float) ($item['dealer_price'] ?? 0);
    if ($mrp <= 0 || $dealer <= 0) return 0.0;
    $incl = $dealer * (1 + (float) ($item['gst_rate'] ?? 0) / 100);
    return max(0.0, round(($mrp - $incl) / $mrp * 100, 2));
}

/**
 * Discount % from MRP for a customer and a product (set by the admin; the route user only sees it).
 * Most specific wins: the product > the product's brand > the customer > the product's own dealer price (MRP − %) > 0.
 * The number is a percentage (20 = 20 % off every unit), never rupees.
 */
function route_discount_pct(int $customerId, int $itemId): float
{
    return route_discount_rule($customerId, $itemId)['pct'];
}

/** The same, with where it came from: ['pct' => float, 'from' => 'item'|'brand'|'customer'|'dealer'|'none', 'mrp' => float]. */
function route_discount_rule(int $customerId, int $itemId): array
{
    $item = one("SELECT id, brand, mrp, dealer_price, gst_rate FROM items WHERE id = ?", [$itemId]);
    if (!$item) return ['pct' => 0.0, 'from' => 'none', 'mrp' => 0.0];
    $mrp = (float) $item['mrp'];
    $brandPct = $custPct = null;
    if (route_ready()) {
        foreach (all("SELECT brand, item_id, pct FROM route_discounts WHERE customer_id = ?", [$customerId]) as $r) {
            if ((int) $r['item_id'] === $itemId) return ['pct' => (float) $r['pct'], 'from' => 'item', 'mrp' => $mrp];
            if ((int) $r['item_id'] === 0 && $r['brand'] !== '' && mb_strtolower($r['brand']) === mb_strtolower((string) $item['brand'])) $brandPct = (float) $r['pct'];
            if ((int) $r['item_id'] === 0 && $r['brand'] === '') $custPct = (float) $r['pct'];
        }
    }
    if ($brandPct !== null) return ['pct' => $brandPct, 'from' => 'brand', 'mrp' => $mrp];
    if ($custPct !== null) return ['pct' => $custPct, 'from' => 'customer', 'mrp' => $mrp];
    $d = route_item_dealer_pct($item);
    return ['pct' => $d, 'from' => $d > 0 ? 'dealer' : 'none', 'mrp' => $mrp];
}

/** Rate after the discount: MRP − pct %, rounded to paise. */
function route_discount_rate(float $mrp, float $pct): float
{
    return round($mrp * (1 - $pct / 100), 2);
}

/** Save one discount rule (pct null = remove it). $brand '' and $itemId 0 = the whole customer. */
function route_discount_set(int $customerId, string $brand, int $itemId, ?float $pct, int $by = 0): void
{
    $brand = $itemId > 0 ? '' : mb_substr(trim($brand), 0, 100);
    if ($pct === null) { q("DELETE FROM route_discounts WHERE customer_id = ? AND brand = ? AND item_id = ?", [$customerId, $brand, $itemId]); return; }
    if ($pct < 0 || $pct > 100) throw new RuntimeException('The discount must be between 0 and 100 %.');
    q("INSERT INTO route_discounts (customer_id, brand, item_id, pct, updated_by) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE pct = VALUES(pct), updated_by = VALUES(updated_by)", [$customerId, $brand, $itemId, round($pct, 2), $by ?: null]);
}
