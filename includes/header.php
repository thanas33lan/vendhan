<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/reminder_ticker.php';
require_once __DIR__ . '/ui_actions.php';   // round buttons, "+" sheets
// Buffer the page so redirect() still works after the (large) layout HTML below has been
// emitted — pages handle their POST after including this file.
lang_start();   // also translates the finished page when Tamil is on (includes/lang.php)
$U = require_login();
require_once __DIR__ . '/cash_day.php'; usage_tick((int) $U['id']);   // V059: time spent (My profile)
// V047: a login limited to its own customers / suppliers sees no shop-wide figures (reports, books, GST); its home is its customers
if (party_scoped($U)) {
    $cpp = current_page_path();
    if (preg_match('~^admin/(reports|books)/~', $cpp)) party_guard_shop_wide();
    if ($cpp === 'admin/index.php') redirect(can('customers.view') ? 'admin/customers/index.php' : 'admin/invoices/index.php');
}
check_csrf();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { require_once __DIR__ . '/low_stock.php'; low_stock_check(); }   // app 1.30: low-stock alert to the admins' phones (at most every 3 minutes)
// Role privileges: the page's own privilege (permissions.pages) is checked here; actions are checked in the pages.
$DENY_PERM = (($pp = page_perm(current_page_path())) && !can($pp)) ? $pp : null;
$ROLE_NAME = (string) (scalar("SELECT name FROM roles WHERE slug = ?", [$U['role']]) ?: ucfirst($U['role']));
$PAGE_TITLE = $PAGE_TITLE ?? 'Dashboard';
$NAV = $NAV ?? '';
$HU = url('assets/hope-ui/');

$links = [
    'route_my'   => ['admin/route/my.php',           'My Route',   'bi-signpost-2'],         // a route user's own day (V062)
    'route_mycol'=> ['admin/route/my.php?tab=collections', 'My Collections', 'bi-cash-coin'],
    'quick'      => ['admin/invoices/quick.php',     'Quick Bill', 'bi-lightning-charge'],
    'dashboard'  => ['admin/index.php',             'Dashboard',  'bi-speedometer2'],
    'invoices'   => ['admin/invoices/index.php',     'Billing',    'bi-receipt'],
    'daybills'   => ['admin/invoices/day_bills.php', 'Day Bills',  'bi-calendar-check'],
    'creditnotes'=> ['admin/invoices/credit_notes.php', 'Sales Returns', 'bi-arrow-counterclockwise'],   // credit notes
    'quotations' => ['admin/quotations/index.php',   'Quotations', 'bi-file-earmark-text'],
    'proformas'  => ['admin/quotations/index.php?kind=proforma', 'Proforma Invoices', 'bi-file-earmark-ruled'],
    'challans'   => ['admin/quotations/index.php?kind=challan',  'Delivery Challans', 'bi-truck-flatbed'],
    'gquotes'    => ['admin/quotations/groups.php',  'Group Quotations', 'bi-grid-3x3-gap'],   // one price list, several customers
    'service'    => ['admin/service/index.php',      'Service jobs', 'bi-tools'],   // V075: phones for repair (mobile phone shops) or warranty claims
    'svcwar'     => ['admin/service/index.php?kind=warranty', 'Warranty claims', 'bi-shield-check'],   // … a mobile phone shop can have both
    'claims'     => ['admin/service/claims.php',     'Sent to company', 'bi-truck'],   // V075: units at the company / distributor
    'items'      => ['admin/items/index.php',        biz('stock_menu'), 'bi-box-seam'],
    'stockctl'   => ['admin/stock/issues.php',       'Free & Wastage', 'bi-gift'],
    'godowns'    => ['admin/stock/godowns.php',      'Godowns', 'bi-buildings'],
    'purchases'  => ['admin/purchases/index.php',    'Purchases',  'bi-truck'],
    'returns'    => ['admin/purchases/returns.php',  'Purchase Returns', 'bi-arrow-return-left'],
    'porders'    => ['admin/purchases/orders.php',   'Purchase Orders', 'bi-clipboard-check'],
    'customers'  => ['admin/customers/index.php',    'Customers',  'bi-people'],
    'suppliers'  => ['admin/suppliers/index.php',    'Suppliers',  'bi-building'],
    'expenses'   => ['admin/expenses/index.php',     'Expenses',   'bi-cash-stack'],
    'books'      => ['admin/books/index.php',        'Cash & Bank', 'bi-bank2'],   // cash book, bank books, cheques
    'reminders'  => ['admin/reminders/index.php',    'Reminders',  'bi-whatsapp'],
    // Route collection (V061): one group
    'route_routes'    => ['admin/route/routes.php',    'Routes',          'bi-signpost-split'],
    'route_schedule'  => ['admin/route/schedule.php',  'Weekly Schedule', 'bi-calendar-week'],
    'route_reasons'   => ['admin/route/reasons.php',   'Route Reasons',   'bi-chat-left-text'],
    'route_discounts' => ['admin/route/discounts.php', 'Route Discounts', 'bi-percent'],
    'route_verify'    => ['admin/route/verify.php',    'Verify Collections', 'bi-patch-check'],   // V063
    'route_collections' => ['admin/route/collections.php', 'Route Collections', 'bi-cash-coin'],
    'route_cash'      => ['admin/route/cash.php',      'Cash Handover',   'bi-wallet2'],
    'route_live'      => ['admin/route/live.php',      'Live Map',        'bi-geo-alt'],   // V064
    'route_rank'      => ['admin/route/rank.php',      'Route Rank',      'bi-trophy'],
    'route_settings'  => ['admin/settings/index.php#troute', 'Route Settings', 'bi-gear'],
    // Reports menu (one entry with a sub-menu, see $MENU_GROUPS)
    'reports'    => ['admin/reports/index.php',      'Overview', 'bi-bar-chart'],   // Business Summary (P&L)
    'rep_sales'  => ['admin/reports/sales.php',      'Sales Report', 'bi-graph-up-arrow'],
    'rep_cust'   => ['admin/reports/customers.php',  'Customer Report', 'bi-person-lines-fill'],
    'rep_purch'  => ['admin/reports/purchases.php',  'Purchase Report', 'bi-cart-check'],
    'rep_exp'    => ['admin/reports/expenses.php',   'Expenses Report', 'bi-wallet2'],
    'pnl'        => ['admin/reports/pnl.php',        'Profit & Loss', 'bi-clipboard2-data'],
    'daybook'    => ['admin/reports/daybook.php',    'Day Book', 'bi-journal-text'],
    'stockrep'   => ['admin/stock/report.php',       'Stock Reports', 'bi-clipboard-data'],
    'gstmonth'   => ['admin/reports/gst_month.php',  'GST Monthly', 'bi-file-earmark-spreadsheet'],
    'gstr'       => ['admin/reports/gstr.php',       'GST Returns', 'bi-bank'],   // GSTR-1 / GSTR-3B
    'site'       => ['admin/site/index.php',   'Website',    'bi-globe2'],
];

// menu pages the role may open
$NAV_PERMS = ['quick' => 'bills.quick', 'dashboard' => 'dashboard.view', 'invoices' => 'bills.view', 'daybills' => 'daybills.view',
              'creditnotes' => 'creditnotes.view', 'quotations' => 'quotes.view', 'proformas' => 'quotes.view', 'challans' => 'quotes.view', 'gquotes' => 'quotes.view', 'items' => 'items.view', 'stockctl' => 'stock.free', 'godowns' => 'stock.godowns', 'purchases' => 'purchases.view', 'returns' => 'purchases.returns_view', 'porders' => 'purchases.orders', 'stockrep' => 'reports.stock', 'customers' => 'customers.view',
              'suppliers' => 'suppliers.view', 'expenses' => 'expenses.view', 'books' => 'books.view', 'pnl' => 'reports.pnl', 'daybook' => 'reports.daybook', 'reminders' => 'reminders.view',
              'reports' => 'reports.view', 'rep_sales' => 'reports.sales', 'rep_cust' => 'reports.customers', 'rep_purch' => 'reports.purchases',
              'rep_exp' => 'reports.expenses', 'gstmonth' => 'reports.gst', 'gstr' => 'reports.gst', 'site' => 'site.manage',
              'route_my' => 'customers.view', 'route_mycol' => 'customers.view',
              'route_routes' => 'route.routes', 'route_schedule' => 'route.schedule', 'route_reasons' => 'route.reasons', 'route_discounts' => 'route.discounts', 'route_settings' => 'route.settings',
              'route_verify' => 'route.verify', 'route_collections' => 'route.collections', 'route_cash' => 'route.cash',
              'route_live' => 'route.live', 'route_rank' => 'route.rank', 'service' => 'service.view', 'svcwar' => 'service.view', 'claims' => 'service.view'];
$links = array_filter($links, fn($k) => can($NAV_PERMS[$k]), ARRAY_FILTER_USE_KEY);
if (!edition_has('group_quotes')) unset($links['gquotes']);   // Enterprise only
if (!route_ready()) unset($links['route_routes'], $links['route_schedule'], $links['route_reasons'], $links['route_discounts'], $links['route_settings']);   // until migration V061
elseif (!can('settings.view')) unset($links['route_settings']);   // it is a tab of the Settings page
require_once __DIR__ . '/route_visits.php';
if (!rv_ready() || !is_route_user()) unset($links['route_my'], $links['route_mycol']);   // field pages: route users only, after V062
if (!rc_money_ready()) unset($links['route_verify'], $links['route_collections'], $links['route_cash']);   // until migration V063
require_once __DIR__ . '/route_tracking.php';
if (!rt_ready()) unset($links['route_live'], $links['route_rank']);   // until migration V064
route_daily_sync();   // once a day: route users lose the customers of one-day changes that have passed
require_once __DIR__ . '/credit_notes.php';
if (!credit_notes_ready()) unset($links['creditnotes']);   // until migration V035
require_once __DIR__ . '/sales_docs.php';
if (!sales_docs_ready()) unset($links['proformas'], $links['challans']);   // until migration V036
require_once __DIR__ . '/books.php';
if (!books_ready()) unset($links['books']);   // until migration V037
require_once __DIR__ . '/purchase_orders.php';
if (!purchase_orders_ready()) unset($links['porders']);   // until migration V038
require_once __DIR__ . '/godowns.php';
if (!godowns_ready()) unset($links['godowns']);   // until migration V039
require_once __DIR__ . '/service_jobs.php';
if (!service_on()) unset($links['service'], $links['claims']);   // IMEI numbers or warranty claims on, after migration V075
elseif ($NAV === 'service' && service_page_kind() === 'warranty' && count(service_kinds()) > 1) $NAV = 'svcwar';
if (!service_on() || count(service_kinds()) < 2) unset($links['svcwar']);
if (isset($links['service']) && service_kinds() === ['warranty']) { $links['service'][1] = 'Warranty claims'; $links['service'][2] = 'bi-shield-check'; }
if (isset($links[$NAV]) && in_array($NAV, ['service', 'svcwar'], true) && current_page_path() === 'admin/service/index.php') $PAGE_TITLE = $links[$NAV][1];
require_once __DIR__ . '/delete_requests.php';
$DELREQ_WAIT = delreq_can_review() ? delreq_pending_count() : 0;   // deletes asked from the app, waiting for review (V045)
try { $CASH_ALERT = cash_alert(); $CASH_PEND = $CASH_ALERT ? cash_pending() : []; } catch (Throwable $e) { $CASH_ALERT = null; $CASH_PEND = []; }   // 2026-12-21: the day's closing waits to be confirmed

// Keyboard shortcuts: "G then <key>" opens a menu page, "N then <key>" starts something new.
// Shown as badges in the side menu and listed in the Ctrl+K page finder (assets/js/shortcuts.js).
$NAV_KEYS = ['quick' => 'Q', 'dashboard' => 'D', 'invoices' => 'B', 'daybills' => 'Y', 'creditnotes' => 'N', 'quotations' => 'O', 'gquotes' => 'Z', 'items' => 'S',
             'stockctl' => 'F', 'returns' => 'X', 'stockrep' => 'K',
             'purchases' => 'P', 'customers' => 'C', 'suppliers' => 'U', 'expenses' => 'E', 'reminders' => 'R',
             'reports' => 'T', 'rep_sales' => 'H', 'rep_cust' => 'J', 'rep_purch' => 'I', 'rep_exp' => 'V',
             'gstmonth' => 'M', 'site' => 'W', 'settings' => 'A', 'logout' => 'L'];
// side-menu entries shown as one item with a sub-menu (only the pages this role may open)
// A group shows where its first page would be; with only one page allowed for the role it is a plain link.
$MENU_GROUPS = [
    'sales'     => ['Sales',     'bi-receipt-cutoff',  ['invoices', 'daybills', 'creditnotes', 'quotations', 'proformas', 'challans', 'gquotes']],
    'stock'     => [biz('stock_menu'), 'bi-box-seam', ['items', 'godowns', 'stockctl']],
    'purchase'  => ['Purchases', 'bi-truck',           ['purchases', 'porders', 'returns']],
    'people'    => ['Parties',   'bi-people',          ['customers', 'suppliers', 'reminders']],   // customers + suppliers in one place
    'money'     => ['Money',     'bi-wallet2',         ['books', 'expenses']],
    'service'   => [service_w('menu', service_kinds()[0]), service_w('icon', service_kinds()[0]), ['service', 'svcwar', 'claims']],   // V075
    'route'     => ['Route Collection', 'bi-signpost-split', ['route_live', 'route_verify', 'route_collections', 'route_cash', 'route_rank', 'route_routes', 'route_schedule', 'route_reasons', 'route_discounts', 'route_settings']],
    'reports'   => ['Reports',   'bi-bar-chart-line',  ['reports', 'pnl', 'daybook', 'rep_sales', 'rep_cust', 'rep_purch', 'rep_exp', 'stockrep', 'gstmonth', 'gstr']],
];
// shorter names inside a group (the group already says "Reports" / "Purchases"); the full name stays in titles,
// breadcrumbs, the Ctrl+K finder and the item's tooltip
$SUB_LABELS = ['creditnotes' => 'Returns', 'proformas' => 'Proforma', 'challans' => 'Challans', 'gquotes' => 'Group Quotes', 'rep_sales' => 'Sales', 'rep_cust' => 'Customers', 'rep_purch' => 'Purchases', 'rep_exp' => 'Expenses',
               'stockrep' => 'Stock', 'returns' => 'Returns', 'pnl' => 'Profit & Loss', 'daybook' => 'Day Book', 'porders' => 'Orders',
               'route_routes' => 'Routes', 'route_schedule' => 'Schedule', 'route_reasons' => 'Reasons', 'route_discounts' => 'Discounts', 'route_settings' => 'Settings',
               'route_verify' => 'Verify', 'route_collections' => 'Collections', 'route_cash' => 'Cash handover',
               'route_live' => 'Live map', 'route_rank' => 'Rank'];
$SUB_LABELS += ['service' => service_kinds() === ['warranty'] ? 'Claims' : 'Jobs', 'svcwar' => 'Warranty', 'claims' => 'At company'];
$inGroup = [];
foreach ($MENU_GROUPS as $g => [, , $keys]) foreach ($keys as $k) $inGroup[$k] = $g;
$finder = [];
foreach ($links as $k => [$href, $label, $icon]) {
    $finder[] = ['group' => 'Pages', 'label' => $label, 'href' => url($href), 'icon' => $icon, 'keys' => isset($NAV_KEYS[$k]) ? 'G ' . $NAV_KEYS[$k] : ''];
}
$finder[] = ['group' => 'Pages', 'label' => 'How to use', 'href' => url('admin/learn.php'), 'icon' => 'bi-mortarboard', 'keys' => '', 'kw' => 'help lessons learn training tour guide'];
if (can('settings.view')) $finder[] = ['group' => 'Pages', 'label' => 'Settings', 'href' => url('admin/settings/index.php'), 'icon' => 'bi-sliders', 'keys' => 'G A'];
if (can('settings.view')) $finder[] = ['group' => 'Pages', 'label' => 'AI usage', 'href' => url('admin/settings/ai_usage.php'), 'icon' => 'bi-stars', 'keys' => '', 'kw' => 'ai cost tokens bill reading usage'];
foreach ([
    ['New Bill (full form)',        'admin/invoices/edit.php',     'bi-receipt',             'N B', 'invoice create',         'bills.create'],
    ['New Quotation',               'admin/quotations/edit.php',   'bi-file-earmark-plus',   'N O', 'estimate quote',         'quotes.create'],
    ['New Proforma Invoice',        'admin/quotations/edit.php?kind=proforma', 'bi-file-earmark-ruled', '', 'proforma advance pi', 'quotes.create'],
    ['New Delivery Challan',        'admin/quotations/edit.php?kind=challan',  'bi-truck-flatbed', 'N D', 'delivery challan dc dispatch', 'quotes.create'],
    ['New Purchase Entry',          'admin/purchases/edit.php',    'bi-truck',               'N P', 'stock in supplier bill', 'purchases.create'],
    ['New Purchase Order',          'admin/purchases/order.php',   'bi-clipboard-check',     'N Y', 'po order supplier indent', 'purchases.orders'],
    ['Purchase from Bill Photo',    'admin/purchases/scan.php',    'bi-camera',              'N F', 'scan photo image',       'purchases.scan'],
    ['New Customer',                'admin/customers/edit.php',    'bi-person-plus',         'N C', 'add customer dealer',    'customers.create'],
    ['New Supplier',                'admin/suppliers/edit.php',    'bi-building-add',        'N U', 'add supplier vendor',    'suppliers.create'],
    ['New ' . biz('item'),          'admin/items/edit.php',        'bi-box-seam',            'N I', 'add stock part product item pack size', 'items.create'],
    ['Return goods to supplier',    'admin/purchases/return.php',  'bi-arrow-return-left',   'N X', 'purchase return debit note', 'purchases.return'],
    ['Sales return (credit note)',  'admin/invoices/credit_note.php', 'bi-arrow-counterclockwise', 'N R', 'customer return credit note refund', 'creditnotes.create'],
    ['Give goods free',             'admin/stock/issues.php?kind=free', 'bi-gift',          '',    'free gift sample offer', 'stock.free'],
    ['Record wastage',              'admin/stock/issues.php?kind=waste', 'bi-trash3',       'N W', 'waste expired damaged', 'stock.waste'],
    ['Offers (buy N get free)',     'admin/stock/offers.php',      'bi-stars',               '',    'scheme 10+1 free offer', 'stock.offers'],
    ['Import Items from CSV',       'admin/items/import.php',      'bi-upload',              '',    'excel upload',           'items.import'],
    ['Add Expense',                 'admin/expenses/index.php',    'bi-cash-stack',          'N E', 'spend',                  'expenses.add'],
    ...array_map(fn($k) => [ucwords(service_w('new', $k)), 'admin/service/edit.php?kind=' . $k, service_w('icon', $k), '', $k === 'phone' ? 'repair mobile phone imei' : 'warranty claim serial', 'service.manage'], service_kinds()),
] as [$label, $href, $icon, $keys, $kw, $perm]) {
    if (!can($perm)) continue;
    if ($perm === 'service.manage' && !service_on()) continue;
    $finder[] = ['group' => 'Create', 'label' => $label, 'href' => url($href), 'icon' => $icon, 'keys' => $keys, 'kw' => $kw];
}
foreach ([
    ['Payment Due Reminders',       'admin/reminders/index.php?tab=due',  'bi-currency-rupee', 'collect dues whatsapp'],
    ['Reminder Sent Log',           'admin/reminders/index.php?tab=log',  'bi-clock-history',  'history whatsapp'],
    ['Service Reminders',           'admin/reminders/index.php?tab=service', 'bi-tools',       'oil battery tyre'],
] as [$label, $href, $icon, $kw]) {
    if (!can('reminders.view')) break;
    if (str_ends_with($href, 'service') && !feature_on('vehicles')) continue;
    $finder[] = ['group' => 'More', 'label' => $label, 'href' => url($href), 'icon' => $icon, 'keys' => '', 'kw' => $kw];
}
if (licence_manager_allowed()) $finder[] = ['group' => 'Pages', 'label' => 'Licence Keys', 'href' => url('admin/licence/index.php'), 'icon' => 'bi-key', 'keys' => '', 'kw' => 'licence license key activate edition'];
if (is_admin()) $finder[] = ['group' => 'More', 'label' => 'Licence & edition', 'href' => url('activate.php'), 'icon' => 'bi-gem', 'keys' => '', 'kw' => 'licence license key upgrade demo professional enterprise'];
$finder[] = ['group' => 'More', 'label' => 'Open the public website', 'href' => url(''), 'icon' => 'bi-box-arrow-up-right', 'keys' => '', 'kw' => 'site home page view'];
$finder[] = ['group' => 'More', 'label' => 'Log out', 'href' => url('admin/logout.php'), 'icon' => 'bi-box-arrow-right', 'keys' => 'G L', 'kw' => 'sign out exit logout'];
// Demo: Classic style only, no keyboard shortcuts (EDITION_FEATURES_OFF in includes/licence.php)
$LOCK_STYLE = !edition_has('themes');
$LIC_CLIENT = licence_client_auth() !== null;   // licensed customer copy: watch for a cancelled key + messages
$SUPPORT_CLIENT = support_api_url() !== '';      // every customer copy (all editions): chat button to the software provider
$SUPPORT_SERVER = licence_manager_allowed() && support_ready();   // the provider: alerts for new customer messages
if (licence_manager_allowed()) support_provider_touch();   // shops see the provider "Online now" while a page is open
if (licence_manager_allowed()) $finder[] = ['group' => 'Pages', 'label' => 'AI usage (all companies)', 'href' => url('admin/licence/ai.php'), 'icon' => 'bi-stars', 'keys' => '', 'kw' => 'ai cost tokens switch off billora limit'];
if (licence_manager_allowed()) $finder[] = ['group' => 'Pages', 'label' => 'Licence Customers', 'href' => url('admin/licence/customers.php'), 'icon' => 'bi-person-badge', 'keys' => '', 'kw' => 'customers licence requests registered billora companies trial'];
if (delreq_can_review()) $finder[] = ['group' => 'Pages', 'label' => 'Delete requests', 'href' => url('admin/deletions/index.php'), 'icon' => 'bi-trash3', 'keys' => '', 'kw' => 'delete requests app review remove hide'];
if (licence_manager_allowed()) $finder[] = ['group' => 'Pages', 'label' => 'Support Inbox', 'href' => url('admin/licence/messages.php'), 'icon' => 'bi-chat-dots', 'keys' => '', 'kw' => 'messages chat customers support'];
require_once APP_ROOT . '/includes/doc_designs.php';
$GOLD = design_level() === 2;   // Premium: gold edge on the logo and the top bar (ui.css)
$NO_KEYS = !edition_has('shortcuts');
if ($NO_KEYS) foreach ($finder as &$f) $f['keys'] = '';
unset($f);
?>
<!doctype html>
<html lang="en" dir="ltr"<?= $GOLD ? ' class="gold"' : '' ?> data-default-accent="<?= default_accent() ?>"<?= $LOCK_STYLE ? ' data-lock-style="classic"' : '' ?><?= $NO_KEYS ? ' data-no-shortcuts' : '' ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
<title><?= e($PAGE_TITLE) ?> &middot; <?= e(company_name()) ?></title>
<?= favicon_tags() ?><link rel="stylesheet" href="<?= $HU ?>css/core/libs.min.css">
<link rel="stylesheet" href="<?= $HU ?>vendor/aos/dist/aos.css">
<link rel="stylesheet" href="<?= $HU ?>css/hope-ui.min.css?v=4.0.0">
<link rel="stylesheet" href="<?= $HU ?>css/custom.min.css?v=4.0.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= url('assets/vendor/daterangepicker/daterangepicker.css') ?>" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.bootstrap5.min.css" rel="stylesheet">
<link rel="stylesheet" href="<?= $HU ?>css/dark.min.css?v=4.0.0">
<link href="<?= url('assets/css/app.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/app.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/theme.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/theme.css') ?>" rel="stylesheet">
<link href="<?= url('assets/css/ui.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/ui.css') ?>" rel="stylesheet">
<script>window.VENDHAN_FINDER = <?= json_encode($finder, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php if ($SUPPORT_CLIENT || $SUPPORT_SERVER): ?>
<script>window.SUPPORT_CFG = <?= json_encode($SUPPORT_SERVER
    ? ['mode' => 'server', 'threadsUrl' => url('admin/licence/chat.php?action=threads'), 'inboxUrl' => url('admin/licence/messages.php'),
       'lastId' => (int) scalar("SELECT COALESCE(MAX(id), 0) FROM licence_messages WHERE sender = 'customer'")]
    : ['mode' => 'client', 'chatUrl' => url('licence_chat.php'), 'csrf' => csrf_token(), 'unread' => (int) setting('licence_chat_unread', '0'),
       'provider' => support_provider_status()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;</script>
<?php if (!$SUPPORT_SERVER): ?><script src="<?= url('assets/js/licence_chat.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/licence_chat.js') ?>" defer></script><?php endif; ?>
<script src="<?= url('assets/js/support.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/support.js') ?>" defer></script>
<?php endif; ?>
<?php if ($LIC_CLIENT || $SUPPORT_CLIENT): ?>
<script>
/* Customer copy: is the key still good, did the software provider write? (admin/api/licence_ping.php) */
document.addEventListener('DOMContentLoaded', () => {
  const PING = <?= json_encode(url('admin/api/licence_ping.php')) ?>, esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ping = () => fetch(PING, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(r => r.json()).then(r => {
    if (!r.ok) return;
    if (window.SupportChat) { window.SupportChat.setUnread(r.unread); if (r.provider) window.SupportChat.setProvider(r.provider); }   // assets/js/support.js
    if (r.revoked && !document.querySelector('.lic-revoked-pop')) {
      document.body.insertAdjacentHTML('beforeend', '<div class="lic-revoked-pop" role="alertdialog" aria-modal="true"><div class="box">' +
        '<i class="bi bi-shield-x"></i><h4 class="mt-2 mb-1">Licence cancelled</h4>' +
        '<p class="text-muted mb-1">Your software provider has cancelled the licence of this copy.</p>' +
        (r.reason ? '<p class="mb-1"><strong>Reason:</strong> ' + esc(r.reason) + '</p>' : '') +
        '<p class="small text-muted mb-3">Opening the licence page — you can message your software provider there.</p>' +
        '<a class="btn btn-primary" href="' + esc(r.url) + '"><i class="bi bi-chat-dots"></i> Open the licence page</a></div></div>');
      setTimeout(() => { location.href = r.url; }, 4000);
    }
  }).catch(() => {});
  // every few seconds: cheap (this copy's own state); the licence server itself is asked at most once a minute, and it
  // tells this copy at once when the key is cancelled / restored (licence_notify.php)
  setTimeout(ping, 1500);
  setInterval(() => { if (!document.hidden) ping(); }, <?= LICENCE_PAGE_PING * 1000 ?>);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) ping(); });
});
</script>
<?php endif; ?>
<script src="<?= url('assets/js/shortcuts.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/shortcuts.js') ?>" defer></script>
<script src="<?= url('assets/js/tab-badge.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/tab-badge.js') ?>" defer></script>
<script src="<?= url('assets/js/sortable.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/sortable.js') ?>" defer></script>
<script src="<?= url('assets/js/pager.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/pager.js') ?>" defer></script>
<?php require_once APP_ROOT . '/includes/send_lang.php'; echo send_lang_js(); /* Send → English / தமிழ் */ ?>
<script src="<?= url('assets/js/send_lang.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/send_lang.js') ?>" defer></script>
<script src="<?= url('assets/js/theme.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/theme.js') ?>"></script>
<script>window.BIZ = <?= json_encode(['dealer' => biz('dealer'), 'retail' => biz('retail'), 'code' => biz('code'), 'item' => biz('item'), 'mfr_code' => biz('mfr_code'),
  'unit' => biz_default_unit(), 'gst' => biz_default_gst(), 'example_item' => business_type() === 'spares' ? 'e.g. BRAKE SHOE SPLENDOR' : (feature_on('packs') ? 'e.g. 50 GM TURMERIC POWDER' : 'e.g. PRODUCT NAME'), 'grocery' => feature_on('packs')]) ?>;</script>
<script>const BASE_URL = <?= json_encode(BASE_URL) ?>, CSRF = <?= json_encode(csrf_token()) ?>,
  CAN = <?= json_encode(array_combine($jsPerms = ['items.create', 'bills.price_save', 'items.cost', 'bills.create'], array_map('can', $jsPerms))) ?>;   // privileges the page scripts need</script>
<script src="<?= url('assets/js/dialog.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/dialog.js') ?>"></script>
<script src="<?= url('assets/js/app.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/app.js') ?>"></script>
<script src="<?= url('assets/js/hsn.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/hsn.js') ?>" defer></script>
<script>window.SN_ALL = <?= serials_all_lines() ? 'true' : 'false' ?>;   // serial box on every product line (Settings)
  window.SN_IMEI = <?= serials_imei() ? 'true' : 'false' ?>;   // mobile phone shop: "serial / IMEI numbers", photos ask to confirm IMEI numbers</script>
<?php if (edition_has('voice')): require_once APP_ROOT . '/includes/voice.php'; ?>
<script>window.VOICE_CFG = <?= json_encode(['url' => url('admin/api/voice.php'), 'csrf' => csrf_token(), 'page' => $NAV, 'quickUrl' => url('admin/invoices/quick.php'),
    'lang' => is_tamil() ? 'ta-IN' : 'en-IN',
    'pages' => array_map(fn($p) => [url($p[0]), $p[1]], VOICE_PAGES)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= url('assets/js/voice.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/voice.js') ?>" defer></script>
<?php endif; ?>
<script src="<?= url('assets/js/serial_find.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/serial_find.js') ?>" defer></script>
<script src="<?= url('assets/js/serials.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/serials.js') ?>" defer></script>
<?= lang_head() ?>
<script src="<?= url('assets/js/money_acc.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/money_acc.js') ?>" defer></script>
<script src="<?= url('assets/js/ui.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/ui.js') ?>" defer></script>
<script src="<?= url('assets/js/lines.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/lines.js') ?>"></script>
<?php require_once APP_ROOT . '/includes/learn.php'; /* How to use: lessons on the real pages */ ?>
<link href="<?= url('assets/css/learn.css') . '?v=' . filemtime(APP_ROOT . '/assets/css/learn.css') ?>" rel="stylesheet">
<script>window.LEARN = <?= json_encode(learn_cfg($links, $U), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= url('assets/js/learn.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/learn.js') ?>" defer></script>
</head>
<?php $pageIcon = $NAV === 'settings' ? 'bi-gear' : ($NAV === 'licence' ? 'bi-key' : ($links[$NAV][2] ?? '')); ?>
<body data-nav="<?= e($NAV) ?>" data-page-icon="<?= e($pageIcon) ?>" data-biz="<?= business_type() ?>">

<aside class="sidebar sidebar-default sidebar-white sidebar-base navs-rounded-all d-print-none">
  <div class="sidebar-header brand-center d-flex align-items-center justify-content-center">
    <a href="<?= url('admin/index.php') ?>" class="navbar-brand brand-logo" aria-label="<?= e(company_name()) ?> — Dashboard">
      <span class="brand-halo" aria-hidden="true"></span>
      <span class="logo-main"><img src="<?= e(company_logo_url() ?: default_logo_url()) ?>" alt="<?= e(company_name()) ?>"></span>
      <span class="brand-tip" role="tooltip"><span class="brand-tip-text"><?= e(company_name()) ?></span></span>
    </a>
    <div class="sidebar-toggle" data-toggle="sidebar" data-active="true" data-hint="Collapse menu" aria-label="Collapse menu (Ctrl+B)">
      <i class="icon"><i class="bi bi-chevron-left"></i></i>
    </div>
  </div>
  <div class="sidebar-body pt-0 data-scrollbar">
    <div class="sidebar-list">
      <ul class="navbar-nav iq-main-menu" id="sidebar-menu">
        <?php $groupDone = []; foreach ($links as $key => [$href, $label, $icon]):
          if ($key === 'site' && can('settings.view')) continue;   // shown inside the Settings group
          if (isset($inGroup[$key])):
            $g = $inGroup[$key];
            if (isset($groupDone[$g])) continue;
            $groupDone[$g] = true;
            [$gLabel, $gIcon, $gKeys] = $MENU_GROUPS[$g];
            $gKeys = array_values(array_filter($gKeys, fn($k) => isset($links[$k])));
            $gOpen = in_array($NAV, $gKeys, true);
            if (count($gKeys) === 1): [$key, [$href, $label, $icon]] = [$gKeys[0], $links[$gKeys[0]]]; else: ?>
        <li class="nav-item nav-group">
          <a class="nav-link <?= $gOpen ? 'active' : '' ?>" data-bs-toggle="collapse" href="#sidebar-<?= $g ?>" role="button" aria-expanded="<?= $gOpen ? 'true' : 'false' ?>" aria-controls="sidebar-<?= $g ?>">
            <i class="icon"><i class="bi <?= $gIcon ?>"></i></i>
            <span class="item-name"><?= $gLabel ?></span>
            <i class="right-icon bi bi-chevron-right"></i>
          </a>
          <ul class="sub-nav collapse <?= $gOpen ? 'show' : '' ?>" id="sidebar-<?= $g ?>" data-bs-parent="#sidebar-menu">
            <?php foreach ($gKeys as $sk): [$sh, $full, $si] = $links[$sk]; $sl = $SUB_LABELS[$sk] ?? $full; ?>
            <li class="nav-item">
              <a class="nav-link <?= $NAV === $sk ? 'active' : '' ?>" <?= $NAV === $sk ? 'aria-current="page"' : '' ?> href="<?= url($sh) ?>" title="<?= e(strip_tags($full)) ?>">
                <i class="icon"><i class="bi <?= $si ?>"></i></i>
                <span class="item-name"><?= $sl ?></span>
                <?php if (!$NO_KEYS && isset($NAV_KEYS[$sk])): ?><kbd class="nav-key" title="Press G then <?= $NAV_KEYS[$sk] ?>">G <?= $NAV_KEYS[$sk] ?></kbd><?php endif; ?>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
        </li>
        <?php continue; endif; endif; ?>
        <li class="nav-item">
          <a class="nav-link <?= $NAV === $key ? 'active' : '' ?>" <?= $NAV === $key ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>">
            <i class="icon"><i class="bi <?= $icon ?>"></i></i>
            <span class="item-name"><?= $label ?></span>
            <?php if (!$NO_KEYS && isset($NAV_KEYS[$key])): ?><kbd class="nav-key" title="Press G then <?= $NAV_KEYS[$key] ?>">G <?= $NAV_KEYS[$key] ?></kbd><?php endif; ?>
          </a>
        </li>
        <?php endforeach; ?>
        <?php if (can('settings.view')):
          $setSubs = [['settings', 'admin/settings/index.php', 'Settings', 'bi-sliders', 'A']];
          if (isset($links['site'])) $setSubs[] = ['site', 'admin/site/index.php', 'Website', 'bi-globe2', 'W'];
          $setSubs[] = ['ai_usage', 'admin/settings/ai_usage.php', 'AI usage', 'bi-stars', ''];
          $setSubs[] = ['profile', 'admin/profile.php', 'My profile', 'bi-person-circle', ''];
          $setOpen = in_array($NAV, ['settings', 'site'], true) || str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'admin/profile.php'); ?>
        <li class="nav-item nav-group">
          <a class="nav-link <?= $setOpen ? 'active' : '' ?>" data-bs-toggle="collapse" href="#sidebar-setup" role="button" aria-expanded="<?= $setOpen ? 'true' : 'false' ?>" aria-controls="sidebar-setup">
            <i class="icon"><i class="bi bi-sliders"></i></i>
            <span class="item-name">Settings</span>
            <i class="right-icon bi bi-chevron-right"></i>
          </a>
          <ul class="sub-nav collapse <?= $setOpen ? 'show' : '' ?>" id="sidebar-setup" data-bs-parent="#sidebar-menu">
            <?php foreach ($setSubs as [$sk, $sh, $sl, $si, $kk]):
              $on = $sk === 'profile' ? str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'admin/profile.php')
                  : ($sk === 'ai_usage' ? str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'ai_usage.php')
                  : ($sk === 'settings' ? $NAV === 'settings' && !str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'ai_usage.php') : $NAV === $sk)); ?>
            <li class="nav-item">
              <a class="nav-link <?= $on ? 'active' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?> href="<?= url($sh) ?>">
                <i class="icon"><i class="bi <?= $si ?>"></i></i>
                <span class="item-name"><?= $sl ?></span>
                <?php if (!$NO_KEYS && $kk): ?><kbd class="nav-key" title="Press G then <?= $kk ?>">G <?= $kk ?></kbd><?php endif; ?>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
        </li>
        <?php endif; ?>
        <?php if (licence_manager_allowed()): /* licence server, vendhan login only — one group */
          require_once APP_ROOT . '/includes/billora_db.php'; require_once APP_ROOT . '/includes/site_questions.php';
          $sqWait = defined('BILLORA_DB_NAME') && BILLORA_DB_NAME !== '' ? site_questions_waiting(billora_pdo()) : 0;
          $draftWait = 0; try { $draftWait = (int) scalar("SELECT COUNT(*) FROM owner_messages WHERE status = 'draft'"); } catch (PDOException $e) {}
          $rvWait = 0; try { $rvWait = (int) scalar("SELECT COUNT(*) FROM app_reviews WHERE status = 'pending'"); } catch (PDOException $e) {}
          $lkUnread = licence_unread('admin');
          $licSubs = [
              ['licence', 'admin/licence/index.php', 'Licence Keys', 'bi-key', 0, ''],
              ['licence_customers', 'admin/licence/customers.php', 'Customers', 'bi-person-badge', 0, ''],
              ['support', 'admin/licence/messages.php', 'Support Inbox', 'bi-chat-dots', $lkUnread, 'Unread messages from customers'],
              ['site_questions', 'admin/licence/questions.php', 'Website Questions', 'bi-patch-question', $sqWait, 'Questions waiting for an answer'],
              ['app_reviews', 'admin/licence/reviews.php', 'App Reviews', 'bi-star-half', $rvWait, 'Reviews waiting for approval'],
              ['app_messages', 'admin/licence/app_messages.php', 'App Messages', 'bi-broadcast', $draftWait, 'Notices waiting for your approval'],
              ['editions', 'admin/licence/editions.php', 'Edition Features', 'bi-toggles', 0, ''],
          ];
          $licOpen = in_array($NAV, array_column($licSubs, 0), true);
          $licWait = $lkUnread + $sqWait + $rvWait + $draftWait; ?>
        <li class="nav-item nav-group">
          <a class="nav-link <?= $licOpen ? 'active' : '' ?>" data-bs-toggle="collapse" href="#sidebar-billora" role="button" aria-expanded="<?= $licOpen ? 'true' : 'false' ?>" aria-controls="sidebar-billora">
            <i class="icon"><i class="bi bi-key"></i></i>
            <span class="item-name">Billora admin</span>
            <?php if ($licWait): ?><span class="badge bg-danger rounded-pill ms-auto" title="Waiting for you"><?= $licWait ?></span><?php endif; ?>
            <i class="right-icon bi bi-chevron-right"></i>
          </a>
          <ul class="sub-nav collapse <?= $licOpen ? 'show' : '' ?>" id="sidebar-billora" data-bs-parent="#sidebar-menu">
            <?php foreach ($licSubs as [$sk, $sh, $sl, $si, $n, $tip]): ?>
            <li class="nav-item">
              <a class="nav-link <?= $NAV === $sk ? 'active' : '' ?>" <?= $NAV === $sk ? 'aria-current="page"' : '' ?> href="<?= url($sh) ?>">
                <i class="icon"><i class="bi <?= $si ?>"></i></i>
                <span class="item-name"><?= $sl ?></span>
                <?php if ($sk === 'support'): ?><span class="badge bg-danger rounded-pill ms-auto<?= $n ? '' : ' d-none' ?>" data-lic-unread-nav title="<?= $tip ?>"><?= $n ?></span>
                <?php elseif ($n): ?><span class="badge <?= $sk === 'app_messages' ? 'bg-warning text-dark' : 'bg-danger' ?> rounded-pill ms-auto" title="<?= $tip ?>"><?= $n ?></span><?php endif; ?>
              </a>
            </li>
            <?php endforeach; ?>
          </ul>
        </li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
  <div class="sidebar-footer"></div>
  <script>/* restore collapsed menu before first paint (wide screens only; Hope UI auto-collapses below 1025px).
     Must stay INSIDE <aside>: Hope UI widens the page with ".sidebar-mini + .main-content", so nothing may sit between them. */
  try { if (localStorage.getItem('vendhan.sidebarMini') === '1' && window.innerWidth >= 1025) document.querySelector('aside.sidebar').classList.add('sidebar-mini'); } catch (e) {}
  </script>
</aside>

<main class="main-content">
  <div class="position-relative">
    <nav class="nav navbar navbar-expand-lg navbar-light iq-navbar sticky-top d-print-none">
      <div class="container-fluid navbar-inner">
        <a href="<?= url('admin/index.php') ?>" class="navbar-brand d-lg-none d-flex align-items-center">
          <img src="<?= e(company_logo_url() ?: default_logo_url()) ?>" alt="" style="width:28px;height:28px;object-fit:contain">
          <span class="logo-title ms-2"><?= e(company_name()) ?></span>
        </a>
        <div class="sidebar-toggle" data-toggle="sidebar" data-active="true">
          <i class="icon">
            <svg width="20px" class="icon-20" viewBox="0 0 24 24"><path fill="currentColor" d="M4,11V13H16L10.5,18.5L11.92,19.92L19.84,12L11.92,4.08L10.5,5.5L16,11H4Z"/></svg>
          </i>
        </div>
        <?= feature_on('vehicles') ? reminder_ticker_html() : (is_demo() ? '<a class="rem-ticker-label rem-ticker-demo demo-pill d-none d-md-inline-flex" href="' . url('activate.php') . '"><i class="bi bi-rocket-takeoff-fill"></i> ' . e(demo_badge_text()) . '</a>' : '') ?>
        <?php if ($DELREQ_WAIT): /* small screens: the top bar list is folded away, so the alert sits here */ ?>
        <a class="btn btn-sm btn-danger rounded-pill d-lg-none ms-auto me-2" href="<?= url('admin/deletions/index.php') ?>" title="Delete requests waiting for review"><i class="bi bi-trash3-fill"></i> <?= $DELREQ_WAIT ?></a>
        <?php endif; ?>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarTop" aria-controls="navbarTop" aria-expanded="false" aria-label="Toggle navigation">
          <span class="navbar-toggler-icon">
            <span class="mt-2 navbar-toggler-bar bar1"></span>
            <span class="navbar-toggler-bar bar2"></span>
            <span class="navbar-toggler-bar bar3"></span>
          </span>
        </button>
        <div class="collapse navbar-collapse" id="navbarTop">
          <ul class="mb-2 navbar-nav ms-auto align-items-center navbar-list mb-lg-0">
            <?php if ($CASH_ALERT): ?>
            <li class="nav-item me-2">
              <a class="cash-close-alert" href="<?= url('admin/books/index.php?tab=day&day=' . e($CASH_PEND[0] ?? today())) ?>" title="<?= e($CASH_ALERT) ?> — count the cash and confirm">
                <i class="bi bi-lock"></i><span><?= count($CASH_PEND) === 1 ? 'Close ' . ($CASH_PEND[0] === today() ? 'today' : date('d M', strtotime($CASH_PEND[0]))) : 'Close ' . count($CASH_PEND) . ' days' ?></span></a>
            </li>
            <?php endif; ?>
            <?php if ($DELREQ_WAIT): ?>
            <li class="nav-item me-2">
              <a class="btn btn-sm btn-danger rounded-pill d-flex align-items-center gap-1 delreq-alert" href="<?= url('admin/deletions/index.php') ?>" title="Deletes asked from the app — review and confirm">
                <i class="bi bi-trash3-fill"></i><span><?= $DELREQ_WAIT ?> delete request<?= $DELREQ_WAIT === 1 ? '' : 's' ?></span><span class="d-none d-xl-inline">· review</span></a>
            </li>
            <?php endif; ?>
            <?php if (isset($draftWait)): /* the owner on the licence server: notices waiting for approval */ ?>
            <li class="nav-item me-2">
              <a class="nav-link position-relative" href="<?= url('admin/licence/app_messages.php') ?>" title="<?= $draftWait ? 'Notices waiting for your approval' : 'App Messages' ?>" aria-label="App Messages">
                <i class="bi bi-broadcast"></i><?php if ($draftWait): ?><span class="lic-msg-badge"><?= $draftWait ?></span><?php endif; ?>
              </a>
            </li>
            <?php endif; ?>
            <?php require_once APP_ROOT . '/includes/app_messages.php'; if (appmsg_ready()): $noteUnread = appmsg_unread((int) $U['id']); ?>
            <li class="nav-item me-2" id="noteNav">
              <a class="nav-link position-relative" href="<?= url('admin/messages/index.php') ?>" title="Messages" aria-label="Messages">
                <i class="bi bi-bell"></i><span class="lic-msg-badge note-badge<?= $noteUnread ? '' : ' d-none' ?>"><?= $noteUnread ?></span>
              </a>
            </li>
            <script>
            /* the bell: unread messages for me (admin/api/notes.php — also fetches the software provider's new ones) */
            document.addEventListener('DOMContentLoaded', () => {
              const b = document.querySelector('.note-badge'), U = <?= json_encode(url('admin/api/notes.php')) ?>;
              const tick = () => fetch(U, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(r => r.json()).then(r => {
                if (!r.ok || !b) return;
                b.textContent = r.unread; b.classList.toggle('d-none', !r.unread);
              }).catch(() => {});
              setInterval(tick, 60000);   // also in the background: the tab's icon shows the count (assets/js/tab-badge.js)
              document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
            });
            </script>
            <?php endif; ?>
            <?php if ($SUPPORT_CLIENT): $licUnread = (int) setting('licence_chat_unread', '0'); ?>
            <li class="nav-item me-2" id="licMsgNav">
              <a class="nav-link position-relative" href="#support" data-support-open title="Chat with your software provider">
                <i class="bi bi-chat-dots"></i><span class="lic-msg-badge<?= $licUnread ? '' : ' d-none' ?>"><?= $licUnread ?></span>
              </a>
            </li>
            <?php endif; ?>
            <?php /* Exports panel (assets/js/exports.js): every download goes through it; shown once there is one */ ?>
            <li class="nav-item dropdown me-2 d-none" id="expNav">
              <a class="nav-link position-relative" href="#" id="expBtn" role="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Exports" aria-label="Exports">
                <i class="bi bi-file-earmark-arrow-down"></i><span class="exp-dot d-none"></span>
              </a>
              <div class="dropdown-menu dropdown-menu-end exp-menu p-0" aria-labelledby="expBtn">
                <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom"><b>Exports</b><a href="#" class="small" id="expClear">Clear all</a></div>
                <div id="expList"></div>
              </div>
            </li>
            <script>window.EXPORTS_URL = <?= json_encode(url('admin/api/exports.php')) ?>;</script>
            <script src="<?= url('assets/js/exports.js') . '?v=' . filemtime(APP_ROOT . '/assets/js/exports.js') ?>" defer></script>
            <?php if (edition_has('voice')): ?>
            <li class="nav-item me-2"><a class="nav-link nav-voice" href="#" id="voiceBtn" title="Voice control (Alt+V)" aria-label="Voice control"><i class="bi bi-mic-fill"></i></a></li>
            <?php endif; ?>
            <?php if (godowns_on()): $GW = stock_godown_current(); ?>
            <li class="nav-item dropdown me-2">
              <a class="nav-link" href="#" id="navGodown" role="button" data-bs-toggle="dropdown" aria-expanded="false" title="Godown you are working in — your bills and purchases move its stock"><i class="bi bi-buildings"></i> <span class="small"><?= e(godown_list()[$GW]['name'] ?? '') ?></span></a>
              <div class="dropdown-menu dropdown-menu-end" aria-labelledby="navGodown"><form method="post" action="<?= url('admin/api/godown_switch.php') ?>" class="px-2">
                <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
                <div class="small text-muted px-1 mb-1">Work in godown</div>
                <?php foreach (godown_list() as $gid => $g): ?><button class="dropdown-item <?= $gid === $GW ? 'active' : '' ?>" name="godown" value="<?= $gid ?>"><?= e($g['name']) ?></button><?php endforeach; ?>
              </form></div>
            </li>
            <?php endif; ?>
            <?php /* the language is chosen in My profile (each login) and Settings → Languages (the shop's default), not up here */ ?>
            <li class="nav-item me-2 nav-finder-item">
              <a class="nav-link nav-finder" href="#" data-finder-open title="Find any page<?= $NO_KEYS ? '' : ' (Ctrl+K)' ?>">
                <i class="bi bi-search"></i><span class="nf-text d-none d-md-inline">Search pages, customers, products…</span><?= $NO_KEYS ? '' : '<kbd class="d-none d-md-inline">Ctrl K</kbd>' ?>
              </a>
            </li>
            <li class="nav-item dropdown me-2">
              <a class="nav-link nav-theme" href="#" id="navThemeDrop" role="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Theme &amp; colour">
                <i class="bi bi-sun-fill" id="themeIcon"></i>
              </a>
              <div class="dropdown-menu dropdown-menu-end theme-menu" aria-labelledby="navThemeDrop">
                <div class="theme-label">Style</div>
                <div class="theme-modes theme-styles mb-3">
                  <?php if ($LOCK_STYLE): ?>
                  <button type="button" disabled title="Not in the Demo"><i class="bi bi-lock-fill"></i> Modern</button>
                  <?php else: ?>
                  <button type="button" data-style-set="modern"><i class="bi bi-stars"></i> Modern</button>
                  <?php endif; ?>
                  <button type="button" data-style-set="classic"><i class="bi bi-journal-bookmark"></i> Classic</button>
                </div>
                <?php if ($LOCK_STYLE): ?>
                <div class="theme-classic-note">The Demo uses the Classic style. Modern (dark mode, colours, animations) and keyboard shortcuts come with <a href="<?= url('activate.php') ?>">Professional or Enterprise</a>.</div>
                <?php else: ?>
                <div class="theme-classic-note">Classic (default): a plain, old-style business look — always light, no animations or effects. Pick Modern for dark mode, colours and animations.</div>
                <?php endif; ?>
                <div class="theme-modern-only">
                <div class="theme-label">Mode</div>
                <div class="theme-modes mb-3">
                  <button type="button" data-theme-set="light"><i class="bi bi-sun"></i> Light</button>
                  <button type="button" data-theme-set="dark"><i class="bi bi-moon-stars"></i> Dark</button>
                  <button type="button" data-theme-set="auto"><i class="bi bi-circle-half"></i> Auto</button>
                </div>
                <div class="theme-label">Colour</div>
                <div class="theme-swatches">
                  <?php foreach (['blue' => 'Blue', 'violet' => 'Violet', 'teal' => 'Teal', 'green' => 'Green', 'orange' => 'Orange', 'rose' => 'Rose', 'gold' => 'Gold'] as $k => $lbl): ?>
                  <button type="button" data-accent-set="<?= $k ?>" title="<?= $lbl ?>" aria-label="<?= $lbl ?>"></button>
                  <?php endforeach; ?>
                </div>
                <div class="form-check form-switch theme-anim mt-3 mb-0">
                  <input class="form-check-input" type="checkbox" role="switch" id="animToggle" data-anim-toggle checked>
                  <label class="form-check-label" for="animToggle">Animations &amp; lighting</label>
                </div>
                </div><!-- /modern only -->
                <?php if (!$NO_KEYS): ?>
                <div class="form-check form-switch theme-anim theme-anim-next mb-0">
                  <input class="form-check-input" type="checkbox" role="switch" id="navKeysToggle" data-navkeys-toggle checked>
                  <label class="form-check-label" for="navKeysToggle">Show shortcut keys in menu</label>
                </div>
                <?php endif; ?>
              </div>
            </li>
            <li class="nav-item dropdown">
              <a class="nav-link nav-account" href="#" id="navUserDrop" role="button" data-bs-toggle="dropdown" aria-expanded="false" title="<?= e($U['name']) ?>">
                <?php if (!empty($U['photo'])): /* V056: the login's photo */ ?><img class="nav-av" src="<?= e(url('admin/settings/user_photo.php')) ?>?id=<?= (int) $U['id'] ?>&v=<?= substr(md5((string) $U['photo']), 0, 8) ?>" alt=""><?php endif; ?>
                <span><?= e($ROLE_NAME) ?></span>
                <i class="bi bi-chevron-down"></i>
              </a>
              <ul class="dropdown-menu dropdown-menu-end nav-account-menu" aria-labelledby="navUserDrop">
                <li class="px-3 pt-1 pb-2">
                  <div class="fw-semibold text-body"><?= e($U['name']) ?></div>
                  <div class="small text-muted"><?= e($U['username'] ?? '') ?> &middot; <?= e($ROLE_NAME) ?></div>
                </li>
                <li><hr class="dropdown-divider mt-0"></li>
                <li><a class="dropdown-item" href="<?= url('admin/profile.php') ?>"><i class="bi bi-person-circle me-2"></i>My profile &amp; photo</a></li>
                <li><a class="dropdown-item" href="<?= url('admin/learn.php') ?>"><i class="bi bi-mortarboard me-2"></i>How to use</a></li>
                <li><a class="dropdown-item" href="<?= url('') ?>" target="_blank" rel="noopener"><i class="bi bi-globe2 me-2"></i>View website</a></li>
                <?php if (can('settings.view')): ?>
                <li><a class="dropdown-item" href="<?= url('admin/settings/index.php') ?>"><i class="bi bi-sliders me-2"></i>Settings</a></li>
                <li><hr class="dropdown-divider"></li>
                <?php endif; ?>
                <li><a class="dropdown-item" href="<?= url('admin/logout.php') ?>"><i class="bi bi-box-arrow-right me-2"></i>Log out</a></li>
              </ul>
            </li>
          </ul>
        </div>
      </div>
    </nav>
  </div>

  <div class="container-fluid content-inner py-4">
    <?php
    // Breadcrumb: Home › [parent section] › section › page. The last crumb is filled in from the
    // page's own heading by theme.js (e.g. the customer's name, bill no.), $PAGE_TITLE until then.
    $CRUMB_PARENT = ['godowns' => 'items', 'porders' => 'purchases', 'gstr' => 'reports', 'pnl' => 'reports', 'daybook' => 'reports', 'daybills' => 'invoices', 'creditnotes' => 'invoices', 'proformas' => 'invoices', 'challans' => 'invoices', 'quick' => 'invoices', 'gstmonth' => 'reports', 'returns' => 'purchases', 'stockctl' => 'items', 'stockrep' => 'reports',
                     'rep_sales' => 'reports', 'rep_cust' => 'reports', 'rep_purch' => 'reports', 'rep_exp' => 'reports'];
    $crumbs = [];
    if ($NAV !== 'dashboard') {
        if (isset($CRUMB_PARENT[$NAV], $links[$CRUMB_PARENT[$NAV]])) { [$h, $l, $i] = $links[$CRUMB_PARENT[$NAV]]; $crumbs[] = [url($h), $l, $i]; }
        $sec = $NAV === 'settings' ? ['admin/settings/index.php', 'Settings', 'bi-sliders'] : ($links[$NAV] ?? null);
        if ($sec) $crumbs[] = [url($sec[0]), $sec[1], $sec[2]];
        if (!$sec || strcasecmp($sec[1], $PAGE_TITLE) !== 0) $crumbs[] = [null, $PAGE_TITLE, ''];
    } else {
        $crumbs[] = [null, 'Dashboard', 'bi-speedometer2'];
    }
    $last = count($crumbs) - 1;
    ?>
    <nav class="crumbs d-print-none" aria-label="Breadcrumb">
      <button type="button" class="crumbs-back" onclick="history.length > 1 ? history.back() : location.href='<?= url('admin/index.php') ?>'" title="Back (Alt+←)" aria-label="Go back">
        <i class="bi bi-arrow-left"></i>
      </button>
      <ol>
        <li class="crumb crumb-home" style="--i:0">
          <a href="<?= url('admin/index.php') ?>" title="Dashboard"><i class="bi bi-house-door-fill"></i><span class="visually-hidden">Home</span></a>
        </li>
        <?php foreach ($crumbs as $n => [$href, $label, $icon]): ?>
        <li class="crumb<?= $n === $last ? ' crumb-current' : '' ?>" style="--i:<?= $n + 1 ?>"<?= $n === $last ? ' aria-current="page"' : '' ?>>
          <i class="bi bi-chevron-right crumb-sep" aria-hidden="true"></i>
          <?php if ($n === $last || !$href): ?>
            <span class="crumb-pill"><?php if ($icon): ?><i class="bi <?= $icon ?>"></i><?php endif; ?><span class="crumb-text" data-crumb-title><?= e($label) ?></span></span>
          <?php else: ?>
            <a href="<?= e($href) ?>"><i class="bi <?= $icon ?>"></i><span class="crumb-text"><?= e($label) ?></span></a>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ol>
    </nav>
    <div id="flashBox"><?= flash_html(flash()) ?></div>
<?php
define('LAYOUT_OPEN', true);   // need() can now show its "No access" card inside the layout
if ($DENY_PERM) { http_response_code(403); echo no_access_html($DENY_PERM); require __DIR__ . '/footer.php'; exit; }
?>
