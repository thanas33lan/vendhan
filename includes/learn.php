<?php
/**
 * How to use (website): short lessons on the real pages, like the app's (mobile/www/learn.js).
 * assets/js/learn.js draws them; this file tells it which lessons this login may see.
 * Nothing is stored on the server: what is done / closed is kept in the browser.
 */

/** @param array $links the menu pages this login may open (includes/header.php) */
function learn_cfg(array $links, array $U): array
{
    $has = fn(string $k) => isset($links[$k]);
    // the deleting lessons point at the button on a real page: the newest record this login may see (0 = none yet)
    $id = function (string $sql): int { try { return (int) scalar($sql); } catch (PDOException $e) { return 0; } };
    $last = [
        'customer' => $id("SELECT MAX(id) FROM customers WHERE active = 1 AND " . party_sql('customer', 'id')),
        'supplier' => $id("SELECT MAX(id) FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id')),
        'item'     => $id("SELECT MAX(id) FROM items WHERE active = 1 AND " . item_sql('id')),
        'bill'     => $id("SELECT MAX(id) FROM invoices WHERE " . party_sql('customer', 'customer_id')),
        'purchase' => $id("SELECT MAX(id) FROM purchases WHERE " . party_sql('supplier', 'supplier_id')),
        'quote'    => is_route_user() ? 0 : $id("SELECT MAX(id) FROM quotations WHERE " . party_sql('customer', 'customer_id')),
    ];
    return [
        'uid'  => (int) $U['id'],
        'name' => (string) ($U['name'] ?? ''),
        'fresh' => !empty($U['created_at']) && strtotime((string) $U['created_at']) > time() - 30 * 86400,   // a login made in the last 30 days: asked on the Dashboard
        'page' => url('admin/learn.php'),
        'videos' => 'https://codewemedia.com/downloads/videos/web/',   // <lesson>.mp4, made with tools/videos (Tamil voice)
        'ok'   => [
            'home'     => $has('dashboard'),
            'bill'     => $has('invoices') && can('bills.create'),
            'collect'  => can('payments.receive') && can('customers.view'),
            'customer' => $has('customers'),
            'custNew'  => can('customers.create'),
            'product'  => $has('items'),
            'itemNew'  => can('items.create'),
            'buy'      => $has('purchases') && can('purchases.create'),
            'scan'     => can('purchases.scan'),
            'cn'       => $has('creditnotes') && can('creditnotes.create'),
            'pr'       => $has('returns') && can('purchases.return'),
            'reports'  => $has('reports'),
            'pnl'      => $has('pnl'),
            'gst'      => $has('gstmonth'),
            'users'    => can('settings.users'),
            'roles'    => edition_has('privileges'),
            'del'      => delreq_ready(),
            'delBill'  => $has('invoices') && can('bills.delete'),
            'delCust'  => $has('customers') && can('customers.edit'),
            'delSup'   => $has('suppliers') && can('suppliers.edit'),
            'delItem'  => $has('items') && can('items.edit'),
            'delBuy'   => $has('purchases') && can('purchases.delete'),
            'delPay'   => $has('customers') && can('payments.delete'),
            'delQuote' => $has('quotations') && can('quotes.edit'),
            'delExp'   => $has('expenses') && can('expenses.delete'),
        ],
        'last' => $last,
    ];
}
