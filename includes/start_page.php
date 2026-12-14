<?php
/**
 * Start page: the page a login opens after signing in on the website. Chosen by each login itself (My profile), by the admin for
 * a login (Settings → Users → Edit), or for the whole shop (Settings → Users). Kept in settings: start_page = the shop's,
 * start_page_u<user id> = that login's ('' = as the shop). A page the role may not open is skipped; then the first page it may open
 * (home_path() in auth.php). A route user always starts at My Route.
 */

/** key => [path, name, privileges: one of them is enough]. */
const START_PAGES = [
    'dashboard' => ['admin/index.php', 'Dashboard', ['dashboard.view']],
    'quick'     => ['admin/invoices/quick.php', 'Quick Bill', ['bills.quick']],
    'bill_new'  => ['admin/invoices/edit.php', 'New Bill (full form)', ['bills.create']],
    'bills'     => ['admin/invoices/index.php', 'Billing', ['bills.view']],
    'quotes'    => ['admin/quotations/index.php', 'Quotations', ['quotes.view']],
    'stock'     => ['admin/items/index.php', 'Stock', ['items.view']],
    'reorder'   => ['admin/purchases/reorder.php', 'Order sheets', ['purchases.orders']],
    'purchases' => ['admin/purchases/index.php', 'Purchases', ['purchases.view']],
    'scan'      => ['admin/purchases/scan.php', 'Purchase from Bill Photo', ['purchases.scan']],
    'customers' => ['admin/customers/index.php', 'Customers', ['customers.view']],
    'suppliers' => ['admin/suppliers/index.php', 'Suppliers', ['suppliers.view']],
    'reminders' => ['admin/reminders/index.php', 'Reminders', ['reminders.view']],
    'expenses'  => ['admin/expenses/index.php', 'Expenses', ['expenses.view']],
    'books'     => ['admin/books/index.php', 'Cash & Bank', ['books.view']],
    'reports'   => ['admin/reports/index.php', 'Reports', ['reports.view']],
];

/** May the signed-in login start there? (reports and the dashboard are closed for a login limited to its own customers) */
function start_page_allowed(string $key): bool
{
    [$path, , $perms] = START_PAGES[$key] ?? ['', '', []];
    if ($path === '' || (party_scoped() && in_array($key, ['dashboard', 'reports'], true))) return false;
    if ($key === 'books') { require_once __DIR__ . '/books.php'; if (!books_ready()) return false; }   // until migration V037
    return (bool) array_filter($perms, 'can');
}

/** The chosen key: of this login, or ($userId 0) the shop's. '' = none. */
function start_page_key(int $userId = 0): string
{
    $k = (string) setting($userId ? 'start_page_u' . $userId : 'start_page', '');
    return isset(START_PAGES[$k]) ? $k : '';
}

function start_page_save(string $key, int $userId = 0): void
{
    save_setting($userId ? 'start_page_u' . $userId : 'start_page', isset(START_PAGES[$key]) ? $key : '');
}

/** The page this login opens after signing in, or null = the first page its role may open. */
function start_page_path(int $userId): ?string
{
    foreach ([start_page_key($userId), start_page_key()] as $k) if ($k !== '' && start_page_allowed($k)) return START_PAGES[$k][0];
    return null;
}

/** <option>s for a start page box; $mine = only pages the signed-in login may open. */
function start_page_options(string $chosen, string $none, bool $mine = false): string
{
    $h = '<option value="">' . e($none) . '</option>';
    foreach (START_PAGES as $k => [, $name]) if (!$mine || $k === $chosen || start_page_allowed($k)) $h .= '<option value="' . $k . '"' . ($k === $chosen ? ' selected' : '') . '>' . e($name) . '</option>';
    return $h;
}
