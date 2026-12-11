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

// ================================================================================================ phase 3 (V063): money
// Verify / reject collections, cash handover, and the numbers of the collections dashboard. The website pages
// (admin/route/verify.php, collections.php, cash.php) and the app (includes/mobile_route.php) use only these, so their
// figures always agree. "Counted" = awaiting, needs correction or verified (rejected / cancelled count nowhere);
// "awaiting" in totals includes needs correction (not in the ledger yet).

const RC_COUNTED = "('awaiting','needs_correction','verified')";
const RC_PAY_MODE = ['cash' => 'Cash', 'upi' => 'UPI', 'bank' => 'Bank', 'cheque' => 'Cheque'];   // route mode → customer_payments.mode

/** V062 + V063 applied? */
function rc_money_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { q("SELECT id FROM route_collections LIMIT 0"); q("SELECT id FROM cash_handovers LIMIT 0"); $ok[$k] = route_ready(); }
        catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** A row of zero totals. */
function rc_zero(): array
{
    return ['total' => 0.0, 'cash' => 0.0, 'online' => 0.0, 'upi' => 0.0, 'bank' => 0.0, 'cheque' => 0.0, 'verified' => 0.0, 'awaiting' => 0.0,
            'cash_verified' => 0.0, 'cash_awaiting' => 0.0, 'online_verified' => 0.0, 'online_awaiting' => 0.0, 'count' => 0, 'correction' => 0];
}

/** Totals per user of a period (dates inclusive): [user_id => rc_zero() filled]. $userId: one user only. */
function rc_totals(string $from, string $to, ?int $userId = null): array
{
    $p = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($userId) $p[] = $userId;
    $o = [];
    foreach (all("SELECT user_id, mode, status, SUM(amount) s, COUNT(*) n FROM route_collections WHERE status IN " . RC_COUNTED . " AND collected_at BETWEEN ? AND ?"
                 . ($userId ? " AND user_id = ?" : '') . " GROUP BY user_id, mode, status", $p) as $r) {
        $u = (int) $r['user_id']; $o[$u] ??= rc_zero();
        $s = round((float) $r['s'], 2); $kind = $r['mode'] === 'cash' ? 'cash' : 'online'; $v = $r['status'] === 'verified' ? 'verified' : 'awaiting';
        $o[$u]['total'] += $s; $o[$u][$kind] += $s; $o[$u][$v] += $s; $o[$u][$kind . '_' . $v] += $s; $o[$u]['count'] += (int) $r['n'];
        if ($kind === 'online') $o[$u][$r['mode']] += $s;
        if ($r['status'] === 'needs_correction') $o[$u]['correction'] += (int) $r['n'];
    }
    foreach ($o as &$t) foreach ($t as $k => $x) if (is_float($x)) $t[$k] = round($x, 2);
    return $o;
}

/**
 * Level 1: one card per route user (also anyone else who collected in the period), with the totals and cash in hand.
 * $sort: total (top first), name, cash, online, awaiting.
 */
function rc_level_users(string $from, string $to, string $sort = 'total'): array
{
    $T = rc_totals($from, $to);
    $users = [];
    foreach (route_users() as $u) $users[(int) $u['id']] = $u['name'];
    if ($T) foreach (all("SELECT id, name FROM users WHERE id IN (" . implode(',', array_map('intval', array_keys($T))) . ")") as $u) $users[(int) $u['id']] = $u['name'];
    $o = [];
    foreach ($users as $id => $name) $o[] = ['user_id' => $id, 'name' => $name, 'photo' => null] + ($T[$id] ?? rc_zero()) + ['in_hand' => rc_cash_in_hand($id)];
    usort($o, match ($sort) {
        'name' => fn($a, $b) => strcasecmp($a['name'], $b['name']),
        'cash', 'online', 'awaiting' => fn($a, $b) => [$b[$sort], $a['name']] <=> [$a[$sort], $b['name']],
        default => fn($a, $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']],
    });
    return $o;
}

/** Level 2: one user's Cash / Online totals (UPI / cheque / bank split), each verified / awaiting, + cash in hand. */
function rc_level_user(int $userId, string $from, string $to): array
{
    return (rc_totals($from, $to, $userId)[$userId] ?? rc_zero()) + ['user_id' => $userId, 'in_hand' => rc_cash_in_hand($userId),
            'handover_pending' => round((float) scalar("SELECT COALESCE(SUM(amount), 0) FROM cash_handovers WHERE user_id = ? AND status = 'pending'", [$userId]), 2),
            'name' => (string) scalar("SELECT name FROM users WHERE id = ?", [$userId])];
}

/**
 * Level 3: one row per customer of the user's cash or online collections ($kind 'cash' | 'online') in the period:
 * collected (this kind), also (the other kind, for the "also paid ₹x by …" note), due before, remaining (ledger balance
 * less what is still awaiting verification), days overdue from the oldest unpaid bill (red when over the setting),
 * the modes, whether anything awaits verification, and the collection ids (for the proof thumbnails).
 */
function rc_level_customers(int $userId, string $from, string $to, string $kind): array
{
    require_once __DIR__ . '/route_visits.php';
    $kind = $kind === 'online' ? 'online' : 'cash';
    $rows = all("SELECT r.id, r.customer_id, r.mode, r.status, r.amount, r.proof_id, c.name FROM route_collections r JOIN customers c ON c.id = r.customer_id
                 WHERE r.user_id = ? AND r.status IN " . RC_COUNTED . " AND r.collected_at BETWEEN ? AND ? ORDER BY r.collected_at", [$userId, $from . ' 00:00:00', $to . ' 23:59:59']);
    $C = [];
    foreach ($rows as $r) {
        $cid = (int) $r['customer_id'];
        $C[$cid] ??= ['customer_id' => $cid, 'name' => $r['name'], 'collected' => 0.0, 'also' => 0.0, 'modes' => [], 'awaiting' => false, 'ids' => []];
        $mine = ($r['mode'] === 'cash') === ($kind === 'cash');
        if ($mine) {
            $C[$cid]['collected'] += (float) $r['amount'];
            $C[$cid]['modes'][RC_PAY_MODE[$r['mode']]] = true;
            if ($r['status'] !== 'verified') $C[$cid]['awaiting'] = true;
            if ($r['proof_id']) $C[$cid]['ids'][] = (int) $r['id'];
        } else $C[$cid]['also'] += (float) $r['amount'];
    }
    $limit = (int) route_setting('route_overdue_days');
    $o = [];
    foreach ($C as $c) {
        if ($c['collected'] <= 0) continue;   // paid only the other way: in the other list
        $d = rv_due($c['customer_id']);
        $remaining = round(max(0, $d['due'] - $d['awaiting']), 2);
        $o[] = ['customer_id' => $c['customer_id'], 'name' => $c['name'], 'collected' => round($c['collected'], 2), 'also' => round($c['also'], 2),
                'due_before' => round($remaining + $c['collected'] + $c['also'], 2), 'remaining' => $remaining,
                'days' => $d['days'], 'overdue' => $d['days'] !== null && $d['days'] > $limit, 'modes' => implode(' · ', array_keys($c['modes'])),
                'awaiting' => $c['awaiting'], 'ids' => $c['ids']];
    }
    usort($o, fn($a, $b) => [$b['collected'], $a['name']] <=> [$a['collected'], $b['name']]);
    return $o;
}

// ------------------------------------------------------------------------------------------------ verify

/** The verification queue: awaiting collections grouped user → date. [user_id => ['name', 'count', 'total', 'days' => [date => rows]]]. */
function rc_queue(?int $userId = null): array
{
    $p = []; $w = "r.status = 'awaiting'";
    if ($userId) { $w .= ' AND r.user_id = ?'; $p[] = $userId; }
    $o = [];
    foreach (all("SELECT r.*, c.name customer, u.name user_name FROM route_collections r JOIN customers c ON c.id = r.customer_id LEFT JOIN users u ON u.id = r.user_id
                  WHERE $w ORDER BY u.name, r.user_id, r.collected_at, r.id LIMIT 2000", $p) as $r) {
        $u = (int) $r['user_id'];
        $o[$u] ??= ['user_id' => $u, 'name' => (string) ($r['user_name'] ?? ('User #' . $u)), 'count' => 0, 'total' => 0.0, 'days' => []];
        $o[$u]['days'][substr($r['collected_at'], 0, 10)][] = $r;
        $o[$u]['count']++; $o[$u]['total'] = round($o[$u]['total'] + (float) $r['amount'], 2);
    }
    return $o;
}

/** One collection for the admin. */
function rc_get(int $id): array
{
    $c = $id > 0 ? one("SELECT * FROM route_collections WHERE id = ?", [$id]) : null;
    if (!$c) throw new RuntimeException('Collection not found.');
    return $c;
}

/**
 * Verify: the money goes into the customer's account — a customer_payments row made the same way as any "Receive
 * payment" (customer_payment_receive), dated and timed when it was collected, created_by = the route user; a cheque
 * also gets its cheque register row (pending → cleared / bounced as usual). Returns the payment id.
 */
function rc_verify(int $id, int $by): int
{
    require_once __DIR__ . '/customer_ledger.php';
    require_once __DIR__ . '/stock_ops.php';
    if (is_file(__DIR__ . '/books.php')) require_once __DIR__ . '/books.php';
    return in_tx(function () use ($id, $by) {
        $c = one("SELECT * FROM route_collections WHERE id = ? FOR UPDATE", [$id]);
        if (!$c) throw new RuntimeException('Collection not found.');
        if ($c['status'] !== 'awaiting') throw new RuntimeException('This collection is ' . strtolower(rc_status_label($c['status'])) . ' — only awaiting ones can be verified.');
        $who = (string) scalar("SELECT name FROM users WHERE id = ?", [$c['user_id']]);
        $note = 'Route collection by ' . ($who ?: 'route user') . ($c['ref_no'] ? ' · Ref ' . $c['ref_no'] : '')
              . ($c['cheque_no'] ? ' · Cheque ' . $c['cheque_no'] . ', ' . $c['cheque_bank'] : '') . ($c['note'] ? ' · ' . $c['note'] : '');
        $pid = customer_payment_receive((int) $c['customer_id'], (float) $c['amount'], RC_PAY_MODE[$c['mode']], substr($c['collected_at'], 0, 10), null,
                                        $note, (int) $c['user_id'], substr($c['collected_at'], 11, 8));
        if ($c['mode'] === 'cheque' && function_exists('books_ready') && books_ready())
            cheque_set_status('customer_payment', $pid, 'pending', ['cheque_no' => $c['cheque_no'], 'cheque_date' => $c['cheque_date'], 'bank_name' => $c['cheque_bank']], $by);
        update('route_collections', ['status' => 'verified', 'verified_by' => $by, 'verified_at' => date('Y-m-d H:i:s'), 'payment_id' => $pid,
                                     'reject_reason_id' => null, 'reject_note' => null], 'id = :id', ['id' => $id]);
        return $pid;
    });
}

/** Reject: back to the route user as "Needs correction" (reason from the Reject list; "Other" needs a note). Never in the ledger. */
function rc_reject(int $id, int $reasonId, string $note, int $by): void
{
    $c = rc_get($id);
    if ($c['status'] !== 'awaiting') throw new RuntimeException('Only collections awaiting verification can be sent back.');
    $r = $reasonId > 0 ? one("SELECT * FROM route_reasons WHERE id = ? AND type = 'reject'", [$reasonId]) : null;
    if (!$r) throw new RuntimeException('Choose why it is rejected.');
    $note = mb_substr(trim($note), 0, 255);
    if (strcasecmp(trim($r['label']), 'Other') === 0 && $note === '') throw new RuntimeException('Write a note for "Other".');
    update('route_collections', ['status' => 'needs_correction', 'reject_reason_id' => (int) $r['id'], 'reject_note' => $note !== '' ? $note : null,
                                 'verified_by' => $by, 'verified_at' => date('Y-m-d H:i:s')], 'id = :id AND status = :s', ['id' => $id, 's' => 'awaiting']);
}

/** Cancel a collection that will not be fixed (awaiting or needs correction). Never in the ledger. */
function rc_cancel(int $id, int $by): void
{
    $c = rc_get($id);
    if (!in_array($c['status'], ['awaiting', 'needs_correction'], true)) throw new RuntimeException('Only collections not verified yet can be cancelled.');
    update('route_collections', ['status' => 'cancelled', 'verified_by' => $by, 'verified_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
}

function rc_status_label(string $s): string
{
    return ['awaiting' => 'Awaiting verification', 'needs_correction' => 'Needs correction', 'verified' => 'Verified', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled'][$s] ?? $s;
}

/** Receipt link of a verified collection's payment: the receipt page and the WhatsApp text (customer_payment_slip). */
function rc_receipt(int $paymentId): ?array
{
    require_once __DIR__ . '/customer_ledger.php';
    $sl = customer_payment_slip($paymentId);
    if (!$sl) return null;
    return ['page' => url('admin/customers/receipt.php?id=' . $paymentId),
            'wa' => $sl['wa'] !== '' ? 'https://wa.me/' . $sl['wa'] . '?text=' . rawurlencode(customer_payment_slip_text($sl, company_name(), 'en')) : '',
            'customer' => $sl['customer'], 'amount' => $sl['amount']];
}

// ------------------------------------------------------------------------------------------------ cash in hand / handover

/** Cash in hand of a route user at the end of $asOf (default now): cash collected (counted) − cash the office received. */
function rc_cash_in_hand(int $userId, ?string $asOf = null): float
{
    $end = ($asOf ?: today()) . ' 23:59:59';
    $in = (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE user_id = ? AND mode = 'cash' AND status IN " . RC_COUNTED . " AND collected_at <= ?", [$userId, $end]);
    $out = (float) scalar("SELECT COALESCE(SUM(received_amount), 0) FROM cash_handovers WHERE user_id = ? AND status IN ('received','short') AND handed_at <= ?", [$userId, $end]);
    return round($in - $out, 2);
}

/** Daily cash of a user: opening, collected, handed over (received by the office), closing — one row per day of the period. */
function rc_cash_days(int $userId, string $from, string $to): array
{
    $o = []; $open = rc_cash_in_hand($userId, date('Y-m-d', strtotime($from . ' -1 day')));
    for ($d = $from, $n = 0; $d <= $to && $n < 93; $d = date('Y-m-d', strtotime($d . ' +1 day')), $n++) {
        $col = round((float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE user_id = ? AND mode = 'cash' AND status IN " . RC_COUNTED . " AND collected_at BETWEEN ? AND ?",
                                    [$userId, $d . ' 00:00:00', $d . ' 23:59:59']), 2);
        $out = round((float) scalar("SELECT COALESCE(SUM(received_amount), 0) FROM cash_handovers WHERE user_id = ? AND status IN ('received','short') AND handed_at BETWEEN ? AND ?",
                                    [$userId, $d . ' 00:00:00', $d . ' 23:59:59']), 2);
        $close = round($open + $col - $out, 2);
        $o[] = ['date' => $d, 'opening' => $open, 'collected' => $col, 'handed' => $out, 'closing' => $close];
        $open = $close;
    }
    return $o;
}

/** The route user hands cash to the office (waits for the admin to confirm). A retry with the same uuid returns the same row. */
function rc_handover(array $U, float $amount, string $note, string $uuid = ''): array
{
    if (!is_route_user($U)) throw new RuntimeException('Only route collection logins hand over cash here.');
    $uid = (int) $U['id'];
    $uuid = preg_match('/^[A-Za-z0-9-]{8,40}$/', $uuid) ? $uuid : bin2hex(random_bytes(8)) . '-' . dechex(time());
    if ($same = one("SELECT * FROM cash_handovers WHERE client_uuid = ?", [$uuid])) {
        if ((int) $same['user_id'] !== $uid) throw new RuntimeException('Handover not found.');
        return rc_handover_row($same);
    }
    $amount = round($amount, 2);
    if ($amount <= 0) throw new RuntimeException('Enter the amount handed over.');
    $free = rc_cash_in_hand($uid) - (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM cash_handovers WHERE user_id = ? AND status = 'pending'", [$uid]);
    if ($amount > $free + 0.5) throw new RuntimeException('That is more than the cash in hand (' . inr(max(0, $free)) . ' not handed over yet).');
    $id = insert('cash_handovers', ['client_uuid' => $uuid, 'user_id' => $uid, 'amount' => $amount, 'note' => mb_substr(trim($note), 0, 255) ?: null, 'handed_at' => date('Y-m-d H:i:s')]);
    return rc_handover_row(one("SELECT * FROM cash_handovers WHERE id = ?", [$id]));
}

/** The office confirms a handover: received (the full amount) or short (what was received); or cancels it (never happened). */
function rc_handover_confirm(int $id, string $status, ?float $received, string $note, int $by): void
{
    $h = one("SELECT * FROM cash_handovers WHERE id = ?", [$id]);
    if (!$h) throw new RuntimeException('Handover not found.');
    if ($h['status'] !== 'pending') throw new RuntimeException('This handover is already ' . $h['status'] . '.');
    $amt = (float) $h['amount'];
    $row = ['status' => $status, 'confirmed_by' => $by, 'confirmed_at' => date('Y-m-d H:i:s'), 'confirm_note' => mb_substr(trim($note), 0, 255) ?: null];
    if ($status === 'received') $row += ['received_amount' => $amt, 'short_amount' => 0];
    elseif ($status === 'short') {
        $received = round((float) $received, 2);
        if ($received < 0 || $received >= $amt) throw new RuntimeException('Enter the amount actually received (less than ' . inr($amt) . ').');
        $row += ['received_amount' => $received, 'short_amount' => round($amt - $received, 2)];
    } elseif ($status !== 'cancelled') throw new RuntimeException('Unknown choice.');
    update('cash_handovers', $row, 'id = :id AND status = :s', ['id' => $id, 's' => 'pending']);
}

function rc_handover_row(array $h): array
{
    return ['id' => (int) $h['id'], 'uuid' => $h['client_uuid'], 'user_id' => (int) $h['user_id'], 'amount' => round((float) $h['amount'], 2), 'note' => $h['note'],
            'handed_at' => $h['handed_at'], 'status' => $h['status'], 'received' => $h['received_amount'] !== null ? round((float) $h['received_amount'], 2) : null,
            'short' => round((float) $h['short_amount'], 2), 'confirmed_at' => $h['confirmed_at'], 'confirm_note' => $h['confirm_note']];
}

/** Handovers of a period (newest first); $userId: one user; $status: one status. */
function rc_handovers(?int $userId, string $from, string $to, string $status = ''): array
{
    $w = ['h.handed_at BETWEEN ? AND ?']; $p = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($userId) { $w[] = 'h.user_id = ?'; $p[] = $userId; }
    if ($status !== '') { $w[] = 'h.status = ?'; $p[] = $status; }
    return array_map(fn($h) => rc_handover_row($h) + ['user' => (string) $h['user_name']],
        all("SELECT h.*, u.name user_name FROM cash_handovers h LEFT JOIN users u ON u.id = h.user_id WHERE " . implode(' AND ', $w) . " ORDER BY h.handed_at DESC, h.id DESC LIMIT 500", $p));
}
