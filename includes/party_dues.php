<?php
/**
 * What is still owed, the same on every screen (app 1.69).
 *
 * A payment can be saved "on account" (no bill chosen), so a bill's own figures (invoices.paid_amount + payments linked to it, invoices.status)
 * may say "unpaid" although the customer owes nothing. Here money on account settles the customer's bills oldest first, as the dues ageing and
 * the "due since" days always did: the balance belongs to the newest bills. Nothing is written; linked payments stay as they were entered.
 */

/** Balances of these customers (null = everybody): [customer id => balance], same maths as customer_balance(). */
function customer_balances(?array $ids): array
{
    if ($ids !== null && count($ids) <= 3) { $o = []; foreach ($ids as $id) $o[$id] = customer_balance($id); return $o; }
    require_once __DIR__ . '/credit_notes.php';
    $o = [];
    foreach (all("SELECT c.id, ROUND(c.opening_balance + COALESCE(i.owed, 0) - COALESCE(p.paid, 0) - COALESCE(g.goods, 0) - COALESCE(cn.cn, 0), 2) AS balance FROM customers c
        LEFT JOIN (SELECT customer_id, SUM(total - paid_amount) owed FROM invoices GROUP BY customer_id) i ON i.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) paid FROM customer_payments GROUP BY customer_id) p ON p.customer_id = c.id
        LEFT JOIN (SELECT customer_id, SUM(total) goods FROM customer_goods GROUP BY customer_id) g ON g.customer_id = c.id
        " . credit_notes_join_sql() . ($ids !== null ? ' WHERE c.id IN (' . implode(',', array_map('intval', $ids)) . ')' : '')) as $r) $o[(int) $r['id']] = (float) $r['balance'];
    return $o;
}

/**
 * Every bill not settled by its own payments: [bill id => ['own' => owed going by its own payments and returns, 'due' => really still owed,
 * 'total' => bill total]]. $customerIds null = all customers.
 */
function open_bills(?array $customerIds = null): array
{
    if ($customerIds !== null && !($customerIds = array_values(array_unique(array_filter(array_map('intval', $customerIds)))))) return [];
    require_once __DIR__ . '/credit_notes.php';
    $cn = credit_notes_ready() ? " - COALESCE((SELECT SUM(n.total) FROM credit_notes n WHERE n.invoice_id = i.id AND n.refund_mode IS NULL), 0)" : '';
    $rows = all("SELECT i.id, i.customer_id, i.total, ROUND(i.total - i.paid_amount - COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp WHERE cp.invoice_id = i.id), 0)$cn, 2) AS own
        FROM invoices i WHERE i.status <> 'paid' AND i.customer_id IS NOT NULL" . ($customerIds !== null ? ' AND i.customer_id IN (' . implode(',', $customerIds) . ')' : '') . "
        ORDER BY i.customer_id, i.invoice_date DESC, i.id DESC");
    if (!$rows) return [];
    $left = customer_balances($customerIds);
    $o = [];
    foreach ($rows as $r) {
        $c = (int) $r['customer_id'];
        $own = max(0.0, (float) $r['own']);
        $due = round(min($own, max(0.0, $left[$c] ?? 0.0)), 2);
        $left[$c] = round(($left[$c] ?? 0.0) - $due, 2);
        $o[(int) $r['id']] = ['own' => $own, 'due' => $due, 'total' => (float) $r['total']];
    }
    return $o;
}

/**
 * Bills (rows with id, customer_id, total, status) with what is really owed: 'status' paid | partial | unpaid, 'due', and 'on_account' = the part
 * settled by money that was not linked to the bill (add it to the bill's own paid amount).
 */
function bills_with_due(array $rows): array
{
    $openC = [];
    foreach ($rows as $r) if ($r['status'] !== 'paid' && $r['customer_id']) $openC[] = (int) $r['customer_id'];
    $open = $openC ? open_bills($openC) : [];
    foreach ($rows as &$r) {
        $r['on_account'] = 0.0;
        if ($r['status'] === 'paid') { $r['due'] = 0.0; continue; }
        $x = $open[(int) $r['id']] ?? null;
        if (!$x) { $r['due'] = max(0.0, round((float) $r['total'] - invoice_paid_total((int) $r['id']), 2)); continue; }   // no customer on the bill
        $r['due'] = $x['due'];
        $r['on_account'] = round($x['own'] - $x['due'], 2);
        $r['status'] = bill_open_status($x);
    }
    unset($r);
    return $rows;
}
function bill_open_status(array $x): string { return $x['due'] <= 0.01 ? 'paid' : ($x['due'] + 0.01 >= $x['total'] ? 'unpaid' : 'partial'); }

/** One bill (its invoices row) with 'due', 'on_account' and the real 'status'. */
function bill_with_due(array $inv): array { return bills_with_due([$inv])[0]; }

/** SQL condition for a status filter on invoices, as the lists show it: paid | partial | unpaid | open (partial + unpaid). $a = alias with dot. */
function bill_status_sql(string $want, string $a = ''): string
{
    $by = ['paid' => [0], 'partial' => [0], 'unpaid' => [0]];
    foreach (open_bills() as $id => $x) $by[bill_open_status($x)][] = $id;
    $in = fn(string $k) => $a . 'id IN (' . implode(',', $by[$k]) . ')';
    if ($want === 'paid') return "({$a}status = 'paid' OR " . $in('paid') . ')';
    if ($want === 'open') return "({$a}status <> 'paid' AND NOT " . $in('paid') . ')';
    return '(' . $in($want) . " OR ({$a}customer_id IS NULL AND {$a}status = '" . ($want === 'partial' ? 'partial' : 'unpaid') . "'))";
}

/** ORDER BY part: the bills with the highest due first. */
function bill_due_order_sql(string $a = ''): string
{
    $d = array_filter(array_map(fn($x) => $x['due'], open_bills()), fn($v) => $v > 0.01);
    if (!$d) return $a . 'id DESC';
    asort($d);
    return 'FIELD(' . $a . 'id, ' . implode(',', array_keys($d)) . ') DESC, ' . $a . 'id DESC';
}

/**
 * Days since the oldest bill that is still unpaid, for parties that owe: [party id => days]. $balances: [party id => balance]; a party without
 * any bill (only an old balance) is left out. Bills are paid oldest first. $type customer | supplier (purchases we still have to pay).
 */
function party_due_days(string $type, array $balances): array
{
    $left = array_filter($balances, fn($b) => (float) $b > 0.5);
    if (!$left) return [];
    [$table, $col, $date] = $type === 'supplier' ? ['purchases', 'supplier_id', 'bill_date'] : ['invoices', 'customer_id', 'invoice_date'];
    $oldest = [];
    foreach (all("SELECT $col pid, $date d, total FROM $table WHERE $col IN (" . implode(',', array_map('intval', array_keys($left))) . ") AND total > 0 ORDER BY $col, $date DESC, id DESC") as $r) {
        $p = (int) $r['pid'];
        if ($left[$p] <= 0.5) continue;
        $oldest[$p] = $r['d']; $left[$p] -= (float) $r['total'];
    }
    return array_map(fn($d) => max(0, (int) round((strtotime(today()) - strtotime($d)) / 86400)), $oldest);
}

/** "45 days", "1 day", "today". */
function due_days_text(?int $n): string { return $n === null ? '' : ($n === 0 ? __('today') : $n . ' ' . ($n === 1 ? __('day') : __('days'))); }

/** rows (id, balance) with 'due_days' added (null = owes nothing, or only an old balance without a bill). */
function with_due_days(string $type, array $rows, string $bal = 'balance'): array
{
    $d = party_due_days($type, array_column($rows, $bal, 'id'));
    foreach ($rows as &$r) $r['due_days'] = $d[(int) $r['id']] ?? null;
    unset($r);
    return $rows;
}

/**
 * The due of every party for the drop-downs of the website: attributes for its <option> (assets/js/app.js shows them under the name).
 * echo $due($id). Nothing for a login that may not see balances.
 */
function party_due_options(string $type): callable
{
    require_once __DIR__ . '/daily_brief.php';
    if ($type === 'supplier' ? !can('suppliers.view') && !can('purchases.view') : !can('customers.view')) return fn($id) => '';
    $m = [];
    foreach (with_due_days($type, all("SELECT id, balance FROM (" . ($type === 'supplier' ? suppliers_sql() : customers_sql()) . ") x WHERE ABS(balance) > 0.5")) as $r) $m[(int) $r['id']] = $r;
    return function ($id) use ($m, $type): string {
        $r = $m[(int) $id] ?? null;
        if (!$r) return '';
        $owe = $r['balance'] > 0;
        $t = ($owe ? __($type === 'supplier' ? 'We owe' : 'Due') : __($type === 'supplier' ? 'They owe us' : 'Advance')) . ' ' . inr(abs((float) $r['balance']));
        if ($owe && $r['due_days'] !== null) $t .= ' · ' . due_days_text($r['due_days']);
        return ' data-due="' . e($t) . '" data-owe="' . ($owe ? 1 : 0) . '"';
    };
}
