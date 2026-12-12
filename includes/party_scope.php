<?php
/**
 * Logins limited to their own customers and suppliers (migration V047).
 *
 * users.party_scope = 1 → the login sees only the customers / suppliers mapped to it in user_parties, and only their
 * bills, purchases, payments and ledgers (website and app). Nothing mapped = empty lists. A customer / supplier that
 * such a login adds is mapped to it at once. Shop-wide figures (reports, books, GST) are closed for these logins.
 * Mapping is set in Settings → Users (and on each customer / supplier form, "Logins that see this").
 *
 *   party_scoped()                      is the current login limited?
 *   party_sql('customer', 'c.id')       SQL condition for a list ('1=1' when not limited)
 *   party_guard('customer', $id)        detail page: not this login's party → "not found" page / JSON error
 *   party_map_new('customer', $id)      after adding a party: map it to the limited login that added it
 *
 * Products (V060): users.item_scope = 1 → the login sees only the products mapped to it (party_type 'item') and the ones
 * it adds itself. item_scoped(), item_sql('i.id'), item_guard($id); party_map_new('item', $id) after adding a product.
 */

function party_scope_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { scalar("SELECT party_scope FROM users LIMIT 1"); scalar("SELECT 1 FROM user_parties LIMIT 1"); $ok[$k] = true; }
        catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** Is this login (default: the signed-in one) limited to its own customers / suppliers? The owner (admin) never is; a route user always is. */
function party_scoped(?array $u = null): bool
{
    $u = $u ?? (function_exists('current_user') ? current_user() : null);
    if (!$u || $u['role'] === 'admin' || !party_scope_ready()) return false;
    return !empty($u['party_scope']) || (function_exists('is_route_user') && is_route_user($u));   // V061: route users always are
}

/** Ids mapped to a login: [id => true]. */
function party_ids(string $type, ?int $userId = null): array
{
    static $cache = [];
    $userId = $userId ?? (int) (current_user()['id'] ?? 0);
    $k = (function_exists('tenant_prefix') ? tenant_prefix() : '') . "|$type|$userId|" . ($GLOBALS['__party_ids_bust'] ?? 0);
    if (!isset($cache[$k])) {
        $cache[$k] = [];
        if (party_scope_ready()) foreach (all("SELECT party_id FROM user_parties WHERE user_id = ? AND party_type = ?", [$userId, $type]) as $r) $cache[$k][(int) $r['party_id']] = true;
    }
    return $cache[$k];
}

/** Forget cached mappings (after a change in the same request). */
function party_ids_reset(): void
{
    $GLOBALS['__party_ids_bust'] = ($GLOBALS['__party_ids_bust'] ?? 0) + 1;
}

/** SQL condition limiting a column to this login's parties ('1=1' when not limited, '0=1' when nothing is mapped). */
function party_sql(string $type, string $col): string
{
    if (!party_scoped()) return '1=1';
    $ids = array_keys(party_ids($type));
    return $ids ? $col . ' IN (' . implode(',', array_map('intval', $ids)) . ')' : '0=1';
}

/** May this login see the party? */
function party_allowed(string $type, ?int $id): bool
{
    if (!party_scoped()) return true;
    return $id !== null && $id > 0 && isset(party_ids($type)[$id]);
}

/** Detail page / API of one party (or of a bill / purchase of it): stop when this login may not see it. */
function party_guard(string $type, ?int $id): void
{
    if (party_allowed($type, $id)) return;
    $what = $type === 'supplier' ? 'supplier' : 'customer';
    error_page(404, ucfirst($what) . ' not found', 'This ' . $what . ' is not one of yours. Ask the owner to map it to your login.', function_exists('error_links') ? error_links(false) : [], 'search');
}

/** Shop-wide pages (reports, books, GST, day book): closed for limited logins. */
function party_guard_shop_wide(): void
{
    if (!party_scoped()) return;
    error_page(403, 'Not for your login', 'This page shows the whole shop\'s figures. Your login sees only your own customers and suppliers.', function_exists('error_links') ? error_links(false) : [], 'lock');
}

/** A limited login added a customer / supplier / product: it is theirs. */
function party_map_new(string $type, int $id, ?array $u = null): void
{
    $u = $u ?? current_user();
    if (!$u || !($type === 'item' ? item_scoped($u) : party_scoped($u))) return;
    q("INSERT IGNORE INTO user_parties (user_id, party_type, party_id) VALUES (?, ?, ?)", [(int) $u['id'], $type, $id]);
    party_ids_reset();
}

/** Replace the parties mapped to a login. */
function party_set_for_user(int $userId, string $type, array $ids): void
{
    party_ids_reset();
    q("DELETE FROM user_parties WHERE user_id = ? AND party_type = ?", [$userId, $type]);
    foreach (array_chunk(array_unique(array_filter(array_map('intval', $ids))), 500) as $some) {   // many at once (bulk picker)
        q("INSERT IGNORE INTO user_parties (user_id, party_type, party_id) VALUES " . implode(',', array_fill(0, count($some), '(?, ?, ?)')),
          array_merge(...array_map(fn($id) => [$userId, $type, $id], $some)));
    }
}

/** Replace the limited logins that see one party. */
function party_set_users(string $type, int $partyId, array $userIds): void
{
    party_ids_reset();
    q("DELETE up FROM user_parties up JOIN users u ON u.id = up.user_id WHERE up.party_type = ? AND up.party_id = ? AND u.party_scope = 1", [$type, $partyId]);
    foreach (array_unique(array_filter(array_map('intval', $userIds))) as $uid) q("INSERT IGNORE INTO user_parties (user_id, party_type, party_id) VALUES (?, ?, ?)", [$uid, $type, $partyId]);
}

/** Limited logins (for the "Logins that see this" pick on a party's form). */
function party_scoped_users(): array
{
    if (!party_scope_ready()) return [];
    return all("SELECT id, name, username FROM users WHERE party_scope = 1 AND active = 1 AND role <> 'admin' ORDER BY name");
}

/** Ids of the limited logins that see a party. */
function party_users_of(string $type, int $partyId): array
{
    if (!party_scope_ready() || !$partyId) return [];
    return array_map('intval', array_column(all("SELECT user_id FROM user_parties WHERE party_type = ? AND party_id = ?", [$type, $partyId]), 'user_id'));
}

/** Bills a limited login sees: of its customers, or made by itself (walk-in bills). $a = table alias with dot ('i.'). */
function party_bill_sql(string $a = ''): string
{
    if (!party_scoped()) return '1=1';
    return '(' . party_sql('customer', $a . 'customer_id') . ' OR ' . $a . 'created_by = ' . (int) current_user()['id'] . ')';
}

/** Purchases a limited login sees: of its suppliers, or entered by itself. */
function party_purchase_sql(string $a = ''): string
{
    if (!party_scoped()) return '1=1';
    return '(' . party_sql('supplier', $a . 'supplier_id') . ' OR ' . $a . 'created_by = ' . (int) current_user()['id'] . ')';
}

/** One bill (a row of invoices): stop when this login may not see it. */
function party_guard_bill(?array $inv): void
{
    if (!$inv || !party_scoped()) return;
    if ((int) ($inv['created_by'] ?? 0) === (int) current_user()['id'] || party_allowed('customer', $inv['customer_id'] !== null ? (int) $inv['customer_id'] : null)) return;
    error_page(404, 'Bill not found', 'This bill is not for one of your customers.', function_exists('error_links') ? error_links(false) : [], 'search');
}

/** One purchase: stop when this login may not see it. */
function party_guard_purchase(?array $p): void
{
    if (!$p || !party_scoped()) return;
    if ((int) ($p['created_by'] ?? 0) === (int) current_user()['id'] || party_allowed('supplier', (int) $p['supplier_id'])) return;
    error_page(404, 'Purchase not found', 'This purchase is not from one of your suppliers.', function_exists('error_links') ? error_links(false) : [], 'search');
}

// ---------------------------------------------------------------- products (V060)

/** V060 applied (users.item_scope, party_type 'item')? */
function item_scope_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT item_scope FROM users LIMIT 1"); $ok[$k] = party_scope_ready(); } catch (PDOException $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** Is this login limited to its own products? The owner (admin) never is. */
function item_scoped(?array $u = null): bool
{
    $u = $u ?? (function_exists('current_user') ? current_user() : null);
    return $u && !empty($u['item_scope']) && $u['role'] !== 'admin' && item_scope_ready();
}

/** SQL condition limiting a product id column ('1=1' when not limited, '0=1' when nothing is mapped). */
function item_sql(string $col): string
{
    if (!item_scoped()) return '1=1';
    $ids = array_keys(party_ids('item'));
    return $ids ? $col . ' IN (' . implode(',', array_map('intval', $ids)) . ')' : '0=1';
}

function item_allowed(?int $id): bool
{
    if (!item_scoped()) return true;
    return $id !== null && $id > 0 && isset(party_ids('item')[$id]);
}

/** One product page / API call: stop when this login may not see it. */
function item_guard(?int $id): void
{
    if (item_allowed($id)) return;
    error_page(404, 'Product not found', 'This product is not one of yours. Ask the owner to map it to your login.', function_exists('error_links') ? error_links(false) : [], 'search');
}

/** Limit a login to its own products (on / off) and set them. */
function item_scope_set(int $userId, bool $on, ?array $ids = null): void
{
    if (!item_scope_ready()) return;
    q("UPDATE users SET item_scope = ? WHERE id = ?", [$on ? 1 : 0, $userId]);
    if ($ids !== null) party_set_for_user($userId, 'item', $ids);
}
