<?php
/**
 * Money collected from customers, one line per collection: the app's Collect page and the list on Route Collection → Collections.
 *   collections_list(from, to, mode, max) = ['total', 'count', 'prev', 'modes', 'on_bills', 'old_dues', 'rows', 'awaiting', 'route', 'own']
 * The total is the same as "Money collected" on Home (includes/tile_reports.php): money paid while billing + payments received.
 * Route money that is not verified yet is not in the ledger, so it is given apart ('awaiting') and never counted in the total.
 * Who collected, and where, is given only in a shop with route collection, to a login that may see it (route.collections).
 */
require_once __DIR__ . '/tile_reports.php';
require_once __DIR__ . '/route_collection.php';

/** May this login see collections at all? Without the reports right: only the money it took itself. */
function collections_allowed(): bool { return tile_report_allowed('collected') || can('payments.receive'); }

/** Does this login see who collected and where (a shop with route collection)? */
function collections_route_view(): bool
{
    return rc_money_ready() && can('route.collections') && (route_users() || scalar("SELECT 1 FROM route_collections LIMIT 1"));
}

/** The period to compare with: the day before for one day, else as the reports do. */
function collections_prev(string $from, string $to): array
{
    if ($from !== $to) return tile_prev_period($from, $to);
    $d = date('Y-m-d', strtotime("$from -1 day"));
    return [$d, $d];
}

/** Money in of a period: [sql, params]; every row: src, id, d, v, m, cust, who, bill, no, note, at, by_id. */
function collections_sql(string $from, string $to): array
{
    $me = (int) (current_user()['id'] ?? 0);
    $own = tile_report_allowed('collected') ? '' : ' AND %screated_by = ' . $me;
    $mode = fn($c) => "CASE WHEN $c IS NULL OR $c IN ('', 'Credit') THEN 'Cash' WHEN $c = 'Bank Transfer' THEN 'Bank' ELSE $c END";
    return ["SELECT 'bill' src, i.id, i.invoice_date d, i.paid_amount v, " . $mode('i.payment_mode') . " m, i.customer_id cust, i.customer_name who, i.id bill, i.invoice_no no, '' note, i.created_at at, i.created_by by_id
               FROM invoices i WHERE i.account_only = 0 AND " . party_bill_sql('i.') . " AND i.paid_amount > 0 AND i.invoice_date BETWEEN ? AND ?" . sprintf($own, 'i.') . "
             UNION ALL
             SELECT 'pay', p.id, p.paid_on, p.amount, " . $mode('p.mode') . ", p.customer_id, c.name, p.invoice_id, b.invoice_no, COALESCE(p.note, ''), p.created_at, p.created_by
               FROM customer_payments p LEFT JOIN customers c ON c.id = p.customer_id LEFT JOIN invoices b ON b.id = p.invoice_id
              WHERE p.account_only = 0 AND p.amount > 0 AND " . party_sql('customer', 'p.customer_id') . " AND p.paid_on BETWEEN ? AND ?" . sprintf($own, 'p.'),
            [$from, $to, $from, $to]];
}

/** Where route collections were made: the check-in of their visit. [collection row fields] → [lat, lng] or null. */
function collections_place(array $r): ?array
{
    return isset($r['in_lat'], $r['in_lng']) ? ['lat' => (float) $r['in_lat'], 'lng' => (float) $r['in_lng']] : null;
}

function collections_list(string $from, string $to, string $mode = '', int $max = 300): array
{
    if ($from > $to) [$from, $to] = [$to, $from];
    $n2 = fn($v) => round((float) $v, 2);
    $route = collections_route_view();
    [$sql, $P] = collections_sql($from, $to);
    $s = one("SELECT COUNT(*) n, COALESCE(SUM(v), 0) t, COALESCE(SUM(IF(src = 'bill', v, 0)), 0) b FROM ($sql) x", $P);
    [$pf, $pt] = collections_prev($from, $to);
    [$psql, $PP] = collections_sql($pf, $pt);
    $o = ['from' => $from, 'to' => $to, 'total' => $n2($s['t']), 'count' => (int) $s['n'], 'on_bills' => $n2($s['b']), 'old_dues' => $n2($s['t'] - $s['b']),
          'prev' => ['from' => $pf, 'to' => $pt, 'total' => $n2(scalar("SELECT COALESCE(SUM(v), 0) FROM ($psql) x", $PP))],
          'modes' => array_map(fn($r) => ['name' => $r['m'], 'v' => $n2($r['v']), 'n' => (int) $r['n']], all("SELECT m, SUM(v) v, COUNT(*) n FROM ($sql) x GROUP BY m ORDER BY v DESC", $P)),
          'route' => $route, 'own' => !tile_report_allowed('collected'), 'rows' => [], 'awaiting' => null];

    $max = max(1, min(TILE_ROWS_MAX, $max));
    $rows = all("SELECT * FROM ($sql) x" . ($mode !== '' ? ' WHERE m = ?' : '') . " ORDER BY d DESC, at DESC, src DESC, id DESC LIMIT $max", $mode !== '' ? [...$P, $mode] : $P);
    $by = $rc = [];
    if ($route && $rows) {
        $by = array_column(all("SELECT id, name FROM users"), 'name', 'id');
        $ids = array_map(fn($r) => (int) $r['id'], array_filter($rows, fn($r) => $r['src'] === 'pay'));
        if ($ids) foreach (all("SELECT r.id, r.payment_id, r.collected_at, r.proof_id, v.in_lat, v.in_lng FROM route_collections r LEFT JOIN visits v ON v.id = r.visit_id
                                WHERE r.payment_id IN (" . implode(',', $ids) . ")") as $r) $rc[(int) $r['payment_id']] = $r;
    }
    foreach ($rows as $r) {
        $c = $r['src'] === 'pay' ? ($rc[(int) $r['id']] ?? null) : null;
        $at = $c ? $c['collected_at'] : (string) $r['at'];
        $x = ['src' => $r['src'], 'id' => (int) $r['id'], 'date' => $r['d'], 'time' => substr($at, 0, 10) === $r['d'] ? substr($at, 11, 5) : null,   // entered on another day: no time
              'customer' => $r['who'] ?: 'Walk-in', 'customer_id' => $r['cust'] ? (int) $r['cust'] : null, 'mode' => $r['m'], 'amount' => $n2($r['v']),
              'bill_id' => $r['bill'] ? (int) $r['bill'] : null, 'bill_no' => (string) $r['no'], 'note' => (string) $r['note']];
        if ($route) $x += ['by' => (string) ($by[$r['by_id']] ?? ''), 'place' => $c ? collections_place($c) : null, 'status' => $c ? 'verified' : null, 'rc_id' => $c ? (int) $c['id'] : null, 'proof' => $c && $c['proof_id']];
        $o['rows'][] = $x;
    }
    if ($route) {
        $w = all("SELECT r.*, c.name customer, u.name by_name, v.in_lat, v.in_lng FROM route_collections r JOIN customers c ON c.id = r.customer_id
                  LEFT JOIN users u ON u.id = r.user_id LEFT JOIN visits v ON v.id = r.visit_id
                  WHERE r.status IN ('awaiting', 'needs_correction') AND r.collected_at BETWEEN ? AND ? AND " . party_sql('customer', 'r.customer_id') . "
                  ORDER BY r.collected_at DESC, r.id DESC", [$from . ' 00:00:00', $to . ' 23:59:59']);
        $o['awaiting'] = ['total' => $n2(array_sum(array_column($w, 'amount'))), 'count' => count($w), 'rows' => array_map(fn($r) => [
            'src' => 'route', 'id' => (int) $r['id'], 'rc_id' => (int) $r['id'], 'date' => substr($r['collected_at'], 0, 10), 'time' => substr($r['collected_at'], 11, 5), 'customer' => $r['customer'],
            'customer_id' => (int) $r['customer_id'], 'mode' => RC_PAY_MODE[$r['mode']], 'amount' => $n2($r['amount']), 'bill_id' => null, 'bill_no' => '', 'note' => (string) $r['note'],
            'by' => (string) $r['by_name'], 'place' => collections_place($r), 'status' => $r['status'], 'proof' => (bool) $r['proof_id']], array_slice($w, 0, $max))];
    }
    return $o;
}
