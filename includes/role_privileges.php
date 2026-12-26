<?php
/**
 * Switches of a role, shared by the website (admin/settings/roles.php) and the app (a=role / role_set in mobile_settings.php).
 *
 * Two sides: 'web' = role_permissions.allowed (no row = allowed) and, V067, 'app' = role_permissions.app_allowed for what the
 * app uses (APP_PERMS). The app side only takes away: role_denied() (includes/auth.php) applies it on requests of the app.
 */

/** What the mobile app asks for (mobile_need() / can() in its API). mobile.use and mobile.reports are about the app already. */
const APP_PERMS = ['dashboard.view', 'bills.view', 'bills.create', 'bills.edit', 'creditnotes.view', 'creditnotes.create',
    'customers.view', 'customers.create', 'customers.edit', 'payments.receive', 'payments.edit', 'payments.delete',
    'items.view', 'items.create', 'items.edit', 'items.adjust', 'items.cost',
    'purchases.view', 'purchases.create', 'purchases.edit', 'purchases.delete', 'purchases.scan', 'purchases.orders', 'purchases.return', 'purchases.returns_view',
    'suppliers.view', 'suppliers.create', 'suppliers.edit', 'suppliers.pay',
    'quotes.view', 'quotes.create', 'quotes.convert',   // app 1.56
    'expenses.view', 'expenses.add', 'expenses.delete', 'reminders.view', 'reminders.send', 'books.view', 'books.manage',
    'settings.company', 'settings.messages', 'settings.categories', 'settings.language', 'settings.users', 'messages.send',
    'service.view', 'service.manage'];   // V075, mobile phone shops

/** The privileges to show: "Mobile service" only in a shop that has it (V075, IMEI numbers on). */
function perms_shown(): array
{
    require_once __DIR__ . '/service_jobs.php';
    return all("SELECT * FROM permissions" . (service_on() ? '' : " WHERE module <> 'service'") . " ORDER BY sort");
}

/** V067 applied? Per company on a multi-company copy, so asked again each time. */
function app_perms_ready(): bool
{
    try { return (bool) all("SHOW COLUMNS FROM role_permissions LIKE 'app_allowed'"); } catch (PDOException $e) { return false; }
}

/** Allow / deny privileges of a role on one side ('web' | 'app'). Locked ones (LOCKED_PERMS, a route role's forced ones) are skipped. Returns how many were saved. */
function role_perms_set(array $role, array $list, bool $allowed, string $side = 'web'): int
{
    $known = array_column(all("SELECT perm FROM permissions"), 'perm');
    if ($side === 'app') { if (!app_perms_ready()) throw new RuntimeException('The website needs its database update first (V067).'); $known = array_intersect($known, APP_PERMS); }
    $skip = [...(LOCKED_PERMS[$role['slug']] ?? []), ...($allowed ? route_role_forced_denials($role['slug']) : [])];
    $col = $side === 'app' ? 'app_allowed' : 'allowed';
    $n = 0;
    foreach (array_unique(array_map('strval', $list)) as $p) {
        if (!in_array($p, $known, true) || in_array($p, $skip, true)) continue;
        q("INSERT INTO role_permissions (role_id, perm, $col) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE $col = VALUES($col)", [(int) $role['id'], $p, $allowed ? 1 : 0]);
        $n++;
    }
    role_denied('*');   // forget the cached switches
    return $n;
}

/** Privileges switched off for the app alone: [perm => true]. */
function role_app_off(int $roleId): array
{
    return app_perms_ready() ? array_fill_keys(array_column(all("SELECT perm FROM role_permissions WHERE role_id = ? AND app_allowed = 0", [$roleId]), 'perm'), true) : [];
}
