<?php
/**
 * The morning brief: what to collect, what to pay and what to remember today — for the signed-in user (it follows
 * their privileges). Shown as the morning notification on the phone (Billora app, admin/api/mobile.php a=brief) and
 * in the browser (web push, includes/web_push.php + tools/morning_brief.php), and on Reminders → Cheques & To-dos.
 *
 *   Collect  — customers whose balance is above zero.
 *   Pay      — suppliers with money owed for purchases older than `supplier_due_days` days (setting, default 20):
 *              what we owe minus the purchases of the last N days (payments settle the oldest bills first).
 *   Remember — own reminders showing today (cheques, payments, to-dos) and service reminders due today.
 */
require_once __DIR__ . '/credit_notes.php';
require_once __DIR__ . '/task_reminders.php';

/** Customers with their balance (same maths as customer_balance()). */
function customers_sql(): string
{
    return "SELECT c.id, c.name, c.legal_name, c.customer_type, c.phone, c.whatsapp, c.gstin, c.address, c.state_code, c.opening_balance,
        ROUND(c.opening_balance + COALESCE(i.billed, 0) - COALESCE(i.paid, 0) - COALESCE(p.paid, 0) - COALESCE(g.goods, 0) - COALESCE(cn.cn, 0), 2) AS balance,
        COALESCE(i.n, 0) AS bills, i.last_bill,
        GREATEST(COALESCE(i.last_bill, '1000-01-01'), COALESCE(p.last_paid, '1000-01-01'), DATE(c.created_at)) AS last_activity   -- newest bill / payment / added
    FROM " . (party_scoped() ? "(SELECT * FROM customers WHERE " . party_sql('customer', 'id') . ")" : 'customers') . " c   -- V047: a limited login: only its customers
    LEFT JOIN (SELECT customer_id, SUM(total) billed, SUM(paid_amount) paid, COUNT(*) n, MAX(invoice_date) last_bill FROM invoices GROUP BY customer_id) i ON i.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(amount) paid, MAX(paid_on) last_paid FROM customer_payments GROUP BY customer_id) p ON p.customer_id = c.id
    LEFT JOIN (SELECT customer_id, SUM(total) goods FROM customer_goods GROUP BY customer_id) g ON g.customer_id = c.id
    " . credit_notes_join_sql();
}

/**
 * The customers of the latest bills and payments (by the time they were entered), newest first: ids for the top of the app's Collect list.
 * Without DIRECT CUSTOMERS (every walk-in bill is theirs) and imported credit-book entries.
 */
function customers_recent_ids(int $n = 15): array
{
    require_once __DIR__ . '/day_bill.php';
    return array_map('intval', array_column(all("SELECT x.customer_id, MAX(x.at) at
        FROM (SELECT customer_id, created_at at FROM invoices WHERE account_only = 0
              UNION ALL SELECT customer_id, created_at FROM customer_payments WHERE account_only = 0) x
        JOIN customers c ON c.id = x.customer_id AND c.active = 1
        WHERE c.id <> ? AND " . party_sql('customer', 'c.id') . "
        GROUP BY x.customer_id ORDER BY at DESC, x.customer_id DESC LIMIT " . max(1, $n), [direct_customer_id()]), 'customer_id'));
}

/** Suppliers with what we owe (same maths as supplier_balance()) and what we bought. */
function suppliers_sql(): string
{
    return "SELECT s.id, s.name, s.phone, s.gstin, s.address,
        ROUND(s.opening_balance + COALESCE(p.tot, 0) - COALESCE(sp.paid, 0) - COALESCE(r.ret, 0) - COALESCE(g.took, 0), 2) AS balance,
        COALESCE(p.tot, 0) AS purchased, COALESCE(p.n, 0) AS bills, p.last_bill,
        GREATEST(COALESCE(p.last_bill, '1000-01-01'), COALESCE(sp.last_paid, '1000-01-01'), DATE(s.created_at)) AS last_activity   -- newest purchase / payment / added
    FROM " . (party_scoped() ? "(SELECT * FROM suppliers WHERE " . party_sql('supplier', 'id') . ")" : 'suppliers') . " s   -- V047: a limited login: only its suppliers
    LEFT JOIN (SELECT supplier_id, SUM(total) tot, COUNT(*) n, MAX(bill_date) last_bill FROM purchases GROUP BY supplier_id) p ON p.supplier_id = s.id
    LEFT JOIN (SELECT supplier_id, SUM(amount) paid, MAX(paid_on) last_paid FROM supplier_payments GROUP BY supplier_id) sp ON sp.supplier_id = s.id
    LEFT JOIN (SELECT supplier_id, SUM(total) ret FROM purchase_returns GROUP BY supplier_id) r ON r.supplier_id = s.id
    LEFT JOIN (SELECT supplier_id, SUM(total) took FROM supplier_goods GROUP BY supplier_id) g ON g.supplier_id = s.id";
}

/** Days after a purchase that its payment is due (setting supplier_due_days, 1–365, default 20). */
function supplier_due_days(): int
{
    return max(1, min(365, (int) setting('supplier_due_days', '20')));
}

/** Suppliers with an amount past due: [id, name, phone, balance, due, oldest (bill date of the oldest unpaid purchase)]. */
function suppliers_overdue(?int $days = null): array
{
    $days ??= supplier_due_days();
    $cut = date('Y-m-d', strtotime(today() . " -$days days"));
    $rows = all("SELECT x.*, COALESCE(r.recent, 0) recent FROM (" . suppliers_sql() . " WHERE s.active = 1) x
                 LEFT JOIN (SELECT supplier_id, SUM(total) recent FROM purchases WHERE bill_date > ? GROUP BY supplier_id) r ON r.supplier_id = x.id
                 WHERE x.balance > 0.5", [$cut]);
    $out = [];
    foreach ($rows as $r) {
        $due = round((float) $r['balance'] - (float) $r['recent'], 2);
        if ($due <= 0.5) continue;
        // the oldest purchase not yet covered: walk back from the newest until the balance is used up
        $left = (float) $r['balance']; $oldest = null;
        foreach (all("SELECT bill_date, total FROM purchases WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC LIMIT 500", [$r['id']]) as $p) {
            $oldest = $p['bill_date']; $left -= (float) $p['total'];
            if ($left <= 0.5) break;
        }
        $out[] = ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone'], 'balance' => (float) $r['balance'], 'due' => $due,
                  'oldest' => $left > 0.5 ? null : $oldest];   // null = part of it is the opening balance
    }
    usort($out, fn($a, $b) => $b['due'] <=> $a['due']);
    return $out;
}

/**
 * The brief for the current user. Sections are left out when the user may not see them.
 * ['collect' => [count, total, top[]], 'pay' => [count, total, days, top[]], 'tasks' => [...], 'service' => n,
 *  'title', 'body' (one line per section), 'empty' => nothing to report].
 */
function daily_brief(int $top = 5): array
{
    $b = ['date' => today(), 'collect' => null, 'pay' => null, 'tasks' => [], 'service' => 0];
    if (can('customers.view') || can('reminders.view')) {
        $rows = all("SELECT id, name, phone, whatsapp, balance FROM (" . customers_sql() . " WHERE c.active = 1) x WHERE balance > 0.5 ORDER BY balance DESC");
        $b['collect'] = ['count' => count($rows), 'total' => round(array_sum(array_column($rows, 'balance')), 2),
                         'top' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'amount' => round((float) $r['balance'], 2),
                                                       'phone' => (string) ($r['whatsapp'] ?: $r['phone']), 'call' => (string) ($r['phone'] ?: $r['whatsapp'])], array_slice($rows, 0, $top))];
    }
    if (can('suppliers.view') || can('purchases.view')) {
        $rows = suppliers_overdue();
        $b['pay'] = ['count' => count($rows), 'total' => round(array_sum(array_column($rows, 'due')), 2), 'days' => supplier_due_days(),
                     'top' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'amount' => $r['due'], 'balance' => $r['balance'], 'oldest' => $r['oldest'], 'call' => $r['phone']], array_slice($rows, 0, $top))];
    }
    if (can('reminders.view')) {
        $b['tasks'] = array_map(fn($t) => ['id' => (int) $t['id'], 'kind' => $t['kind'], 'text' => task_reminder_text($t), 'when' => $t['when'],
                                           'date' => $t['due_date'], 'days' => $t['days'], 'repeat' => $t['repeat_every'],
                                           'phone' => task_reminder_call($t), 'loan' => task_reminder_loan((int) $t['id']),   // app 1.64: Call · Collect payment · ^ on Home
                                           'party_key' => $t['supplier_id'] ? 's:' . $t['supplier_id'] : ($t['customer_id'] ? 'c:' . $t['customer_id'] : ''),
                                           'party' => (string) $t['party'], 'title' => (string) $t['title'], 'amount' => $t['amount'] === null ? null : round((float) $t['amount'], 2)], task_reminders_open(true, 50));
        $b['service'] = (int) scalar("SELECT COUNT(*) FROM service_reminders WHERE status = 'pending' AND due_date <= ?", [today()]);
    }
    $lines = [];
    foreach ($b['tasks'] as $t) $lines[] = '🔔 ' . $t['text'] . ' — ' . $t['when'];
    if ($b['collect'] && $b['collect']['count']) $lines[] = '💰 Collect ' . inr($b['collect']['total']) . ' from ' . $b['collect']['count'] . ' customer' . ($b['collect']['count'] === 1 ? '' : 's')
        . ($b['collect']['top'] ? ' (top: ' . $b['collect']['top'][0]['name'] . ' ' . inr($b['collect']['top'][0]['amount']) . ')' : '');
    if ($b['pay'] && $b['pay']['count']) $lines[] = '🚚 Pay ' . inr($b['pay']['total']) . ' to ' . $b['pay']['count'] . ' supplier' . ($b['pay']['count'] === 1 ? '' : 's')
        . ' (purchases over ' . $b['pay']['days'] . ' days)' . ($b['pay']['top'] ? ' — ' . $b['pay']['top'][0]['name'] . ' ' . inr($b['pay']['top'][0]['amount']) : '');
    if ($b['service']) $lines[] = '🛠 ' . $b['service'] . ' service reminder' . ($b['service'] === 1 ? '' : 's') . ' due';
    $b['title'] = 'Good morning · ' . company_name();
    $b['body'] = $lines;
    $b['empty'] = !$lines;
    return $b;
}
