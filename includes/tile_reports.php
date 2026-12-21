<?php
/**
 * The report behind a dashboard tile, the same for the app (a=tile_report) and the website (admin/reports/tile.php):
 * one shape for every kind, so one screen, one Excel and one PDF serve them all.
 *
 *   tile_report('sales', from, to) = ['kind', 'title', 'icon', 'fmt' (money|int), 'total', 'sub', 'from', 'to', 'dated',
 *       'prev' => [from, to, total] | null, 'good' => 1 more is better | -1 less is better | 0,
 *       'labels', 'keys', 'trend'        (chart by day / month; empty for dues and stock)
 *       'split_title', 'split' => [[name, v]], 'cards' => [[label, value, fmt]],
 *       'cols' => [[key, label, fmt]], 'rows' => [{key: value, 'go': [screen, id]}], 'count', 'note']
 *
 * Figures use the same rules as the dashboard (imported credit-book bills left out) and only this login's customers,
 * suppliers and products. tile_report_kinds() = what this login may open.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/daily_brief.php';   // customers_sql()

const TILE_KINDS = [   // kind => [title, icon (Bootstrap), dated]
    'sales'     => ['Sales', 'bi-receipt', true],
    'collected' => ['Money collected', 'bi-wallet2', true],
    'profit'    => ['Profit by product', 'bi-graph-up-arrow', true],
    'gst'       => ['GST on sales', 'bi-percent', true],
    'dues'      => ['Pending dues', 'bi-people', false],
    'purchases' => ['Purchases', 'bi-truck', true],
    'expenses'  => ['Expenses', 'bi-cash-stack', true],
    'stock'     => ['Stock', 'bi-box-seam', false],
    'low'       => ['Running low', 'bi-exclamation-triangle', false],
    'out'       => ['Out of stock', 'bi-x-circle', false],
];
const TILE_ROWS_MAX = 5000;

function tile_report_allowed(string $kind): bool
{
    $bills = can('dashboard.view') || can('bills.view');
    return match ($kind) {
        'sales', 'collected' => $bills,
        'profit'    => $bills && can('items.cost'),
        'gst'       => $bills && gst_on(),
        'dues'      => can('customers.view'),
        'purchases' => can('purchases.view'),
        'expenses'  => can('expenses.view'),
        'stock', 'low', 'out' => can('items.view'),
        default     => false,
    };
}

function tile_report_kinds(): array { return array_values(array_filter(array_keys(TILE_KINDS), 'tile_report_allowed')); }

/** The period just before [from, to]: the same days of the month before when it starts on the 1st, else as many days. */
function tile_prev_period(string $from, string $to): array
{
    $f = new DateTimeImmutable($from); $t = new DateTimeImmutable($to);
    if ($f->format('d') === '01' && $f->format('Y-m') === $t->format('Y-m')) {
        $pf = $f->modify('-1 month');
        $last = (int) $pf->format('t');
        $day = $t->format('d') === $t->format('t') ? $last : min($last, (int) $t->format('d'));
        return [$pf->format('Y-m-d'), $pf->setDate((int) $pf->format('Y'), (int) $pf->format('m'), $day)->format('Y-m-d')];
    }
    $n = $f->diff($t)->days + 1;
    return [$f->modify("-$n days")->format('Y-m-d'), $f->modify('-1 day')->format('Y-m-d')];
}

function tile_report(string $kind, string $from, string $to, int $max = 500): array
{
    if (!isset(TILE_KINDS[$kind])) throw new InvalidArgumentException('Unknown report.');
    if ($from > $to) [$from, $to] = [$to, $from];
    [$title, $icon, $dated] = TILE_KINDS[$kind];
    $max = max(1, min(TILE_ROWS_MAX, $max));
    $n2 = fn($v) => round((float) $v, 2);
    $q3 = fn($v) => round((float) $v, 3);
    $bill = 'i.account_only = 0 AND ' . party_bill_sql('i.');
    $pay = 'p.account_only = 0 AND p.amount > 0 AND ' . party_sql('customer', 'p.customer_id');
    $pur = party_purchase_sql('p.');
    $exp = party_scoped() ? 'e.created_by = ' . (int) (current_user()['id'] ?? 0) : '1=1';
    $D = 'BETWEEN ? AND ?'; $P = [$from, $to];
    $profit = 'ii.taxable_amount - ii.qty * ' . unit_cost_sql();
    $lines = "invoice_items ii JOIN invoices i ON i.id = ii.invoice_id LEFT JOIN items it ON it.id = ii.item_id WHERE $bill AND i.invoice_date $D";
    $mode = fn($c) => "CASE WHEN $c IS NULL OR $c IN ('', 'Credit') THEN 'Cash' WHEN $c = 'Bank Transfer' THEN 'Bank' ELSE $c END";
    $moneyIn = "SELECT i.invoice_date d, i.paid_amount v, " . $mode('i.payment_mode') . " m, i.customer_name who, i.invoice_no ref, i.id bill, i.customer_id cust, i.created_at at
                  FROM invoices i WHERE $bill AND i.paid_amount > 0 AND i.invoice_date $D
                UNION ALL SELECT p.paid_on, p.amount, " . $mode('p.mode') . ", c.name, COALESCE(p.note, ''), 0, p.customer_id, p.created_at
                  FROM customer_payments p LEFT JOIN customers c ON c.id = p.customer_id WHERE $pay AND p.paid_on $D";
    $P2 = [$from, $to, $from, $to];

    // total of a period: [sql, how many times (from, to) goes in]
    $sumSql = [
        'sales'     => ["SELECT SUM(i.total) FROM invoices i WHERE $bill AND i.invoice_date $D", 1],
        'collected' => ["SELECT SUM(v) FROM ($moneyIn) x", 2],
        'profit'    => ["SELECT SUM($profit) FROM $lines", 1],
        'gst'       => ["SELECT SUM(i.cgst + i.sgst + i.igst) FROM invoices i WHERE $bill AND i.invoice_date $D", 1],
        'purchases' => ["SELECT SUM(p.total) FROM purchases p WHERE $pur AND p.bill_date $D", 1],
        'expenses'  => ["SELECT SUM(e.amount) FROM expenses e WHERE $exp AND e.spent_on $D", 1],
    ][$kind] ?? null;
    $sum = fn(string $f, string $t) => $n2(scalar($sumSql[0], $sumSql[1] === 2 ? [$f, $t, $f, $t] : [$f, $t]));

    $R = ['kind' => $kind, 'title' => $title, 'icon' => $icon, 'fmt' => 'money', 'dated' => $dated, 'from' => $from, 'to' => $to, 'total' => 0.0, 'sub' => '', 'prev' => null,
          'good' => ['purchases' => 0, 'expenses' => -1, 'gst' => 0][$kind] ?? 1, 'labels' => [], 'keys' => [], 'trend' => [],
          'split_title' => '', 'split' => [], 'cards' => [], 'cols' => [], 'rows' => [], 'count' => 0, 'note' => ''];

    if ($dated) {
        $R['total'] = $sum($from, $to);
        [$pf, $pt] = tile_prev_period($from, $to);
        $R['prev'] = ['from' => $pf, 'to' => $pt, 'total' => $sum($pf, $pt)];
        $byMonth = (strtotime($to) - strtotime($from)) / 86400 > 62;
        $fmt = $byMonth ? '%Y-%m' : '%Y-%m-%d';
        $bk = [];
        for ($t = strtotime($byMonth ? date('Y-m-01', strtotime($from)) : $from), $i = 0; $t <= strtotime($to) && $i < 400; $i++) {
            $bk[date($byMonth ? 'Y-m' : 'Y-m-d', $t)] = date($byMonth ? 'M y' : 'j M', $t);
            $t = strtotime($byMonth ? '+1 month' : '+1 day', $t);
        }
        $tr = [
            'sales'     => "SELECT DATE_FORMAT(i.invoice_date, '$fmt') b, SUM(i.total) v FROM invoices i WHERE $bill AND i.invoice_date $D GROUP BY b",
            'collected' => "SELECT DATE_FORMAT(d, '$fmt') b, SUM(v) v FROM ($moneyIn) x GROUP BY b",
            'profit'    => "SELECT DATE_FORMAT(i.invoice_date, '$fmt') b, SUM($profit) v FROM $lines GROUP BY b",
            'gst'       => "SELECT DATE_FORMAT(i.invoice_date, '$fmt') b, SUM(i.cgst + i.sgst + i.igst) v FROM invoices i WHERE $bill AND i.invoice_date $D GROUP BY b",
            'purchases' => "SELECT DATE_FORMAT(p.bill_date, '$fmt') b, SUM(p.total) v FROM purchases p WHERE $pur AND p.bill_date $D GROUP BY b",
            'expenses'  => "SELECT DATE_FORMAT(e.spent_on, '$fmt') b, SUM(e.amount) v FROM expenses e WHERE $exp AND e.spent_on $D GROUP BY b",
        ][$kind];
        $got = array_column(all($tr, $kind === 'collected' ? $P2 : $P), 'v', 'b');
        $R['labels'] = array_values($bk); $R['keys'] = array_keys($bk);
        $R['trend'] = array_map(fn($k) => $n2($got[$k] ?? 0), array_keys($bk));
        $R['by'] = $byMonth ? 'month' : 'day';
    }
    $split = fn(string $sql, array $p) => array_map(fn($r) => ['name' => (string) ($r['name'] ?: '—'), 'v' => $n2($r['v'])], all($sql, $p));

    switch ($kind) {
    case 'sales':
        $s = one("SELECT COUNT(*) n, COALESCE(SUM(i.total - i.paid_amount - (SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp WHERE cp.invoice_id = i.id)), 0) due, COALESCE(MAX(i.total), 0) big FROM invoices i WHERE $bill AND i.invoice_date $D", $P);
        $R['count'] = (int) $s['n'];
        $R['cards'] = [['Bills', (int) $s['n'], 'int'], ['Average bill', $s['n'] ? $n2($R['total'] / $s['n']) : 0.0, 'money'], ['Biggest bill', $n2($s['big']), 'money']];
        $R['split_title'] = 'GST / cash bills';
        $R['split'] = $split("SELECT IF(i.invoice_type = 'gst', 'GST bills', 'Cash bills') name, SUM(i.total) v FROM invoices i WHERE $bill AND i.invoice_date $D GROUP BY name ORDER BY v DESC", $P);
        $R['cols'] = [['name', 'Customer', 'text'], ['no', 'Bill no.', 'text'], ['date', 'Date', 'date'], ['paid', 'Paid', 'money'], ['v', 'Amount', 'money']];
        foreach (all("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_name, i.total, i.paid_amount + (SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp WHERE cp.invoice_id = i.id) paid_amount FROM invoices i WHERE $bill AND i.invoice_date $D ORDER BY i.invoice_date DESC, i.id DESC LIMIT $max", $P) as $r)
            $R['rows'][] = ['name' => $r['customer_name'] ?: 'Walk-in', 'no' => $r['invoice_no'], 'date' => $r['invoice_date'], 'paid' => $n2($r['paid_amount']), 'v' => $n2($r['total']), 'go' => ['bill', (int) $r['id']]];
        break;
    case 'collected':
        $R['count'] = (int) scalar("SELECT COUNT(*) FROM ($moneyIn) x", $P2);
        $R['split_title'] = 'Payment modes';
        $R['split'] = $split("SELECT m name, SUM(v) v FROM ($moneyIn) x GROUP BY m ORDER BY v DESC", $P2);
        $R['cards'] = [['Receipts', $R['count'], 'int'], ...array_map(fn($x) => [$x['name'], $x['v'], 'money'], array_slice($R['split'], 0, 2))];
        $R['cols'] = [['name', 'Customer', 'text'], ['date', 'Date', 'date'], ['time', 'Time', 'text'], ['mode', 'Paid by', 'text'], ['ref', 'Bill / note', 'text'], ['v', 'Amount', 'money']];
        foreach (all("SELECT * FROM ($moneyIn) x ORDER BY d DESC, at DESC LIMIT $max", $P2) as $r)
            $R['rows'][] = ['name' => $r['who'] ?: 'Walk-in', 'date' => $r['d'], 'time' => substr((string) $r['at'], 0, 10) === $r['d'] ? date('g:i A', strtotime($r['at'])) : '', 'mode' => $r['m'], 'ref' => (string) $r['ref'], 'v' => $n2($r['v']),
                            'go' => $r['bill'] ? ['bill', (int) $r['bill']] : ($r['cust'] ? ['customer', (int) $r['cust']] : null)];
        break;
    case 'profit':
        $s = one("SELECT COALESCE(SUM(ii.taxable_amount), 0) net, COALESCE(SUM(ii.qty), 0) q, COUNT(DISTINCT COALESCE(ii.item_id, ii.description)) n FROM $lines", $P);
        $R['count'] = (int) $s['n'];
        $R['cards'] = [['Net sales', $n2($s['net']), 'money'], ['Quantity sold', $q3($s['q']), 'qty'], ['Margin', $s['net'] > 0 ? round($R['total'] / $s['net'] * 100, 1) : 0.0, 'pct']];
        $R['cols'] = [['name', 'Product', 'text'], ['q', 'Qty sold', 'qty'], ['net', 'Net sales', 'money'], ['pct', 'Margin', 'pct'], ['v', 'Net profit', 'money']];
        foreach (all("SELECT COALESCE(MAX(it.name), MAX(ii.description)) name, MAX(ii.item_id) id, SUM(ii.qty) q, SUM(ii.taxable_amount) net, SUM($profit) v
                      FROM $lines GROUP BY COALESCE(CONCAT('#', ii.item_id), ii.description) ORDER BY v DESC LIMIT $max", $P) as $r)
            $R['rows'][] = ['name' => $r['name'], 'q' => $q3($r['q']), 'net' => $n2($r['net']), 'pct' => $r['net'] > 0 ? round($r['v'] / $r['net'] * 100, 1) : 0.0, 'v' => $n2($r['v']), 'go' => $r['id'] ? ['item', (int) $r['id']] : null];
        $R['split_title'] = 'Most profit from';
        $R['split'] = array_map(fn($r) => ['name' => $r['name'], 'v' => $r['v']], array_slice(array_filter($R['rows'], fn($r) => $r['v'] > 0), 0, 6));
        $R['note'] = 'Sales without GST, less today\'s purchase price of each product (with GST for cash bills). Sales returns and expenses are not taken off.';
        break;
    case 'gst':
        $s = one("SELECT COUNT(*) n, COALESCE(SUM(i.taxable_value), 0) tv, COALESCE(SUM(i.cgst), 0) c, COALESCE(SUM(i.sgst), 0) s, COALESCE(SUM(i.igst), 0) ig FROM invoices i WHERE $bill AND i.invoice_type = 'gst' AND i.invoice_date $D", $P);
        $R['count'] = (int) $s['n'];
        $R['cards'] = [['Taxable value', $n2($s['tv']), 'money'], ['CGST + SGST', $n2($s['c'] + $s['s']), 'money'], ['IGST', $n2($s['ig']), 'money']];
        $R['split_title'] = 'By GST rate';
        $R['split'] = $split("SELECT CONCAT(TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM ii.gst_rate)), '%') name, SUM(ii.cgst + ii.sgst + ii.igst) v FROM $lines GROUP BY ii.gst_rate HAVING v > 0 ORDER BY v DESC", $P);
        $R['cols'] = [['name', 'Customer', 'text'], ['no', 'Bill no.', 'text'], ['date', 'Date', 'date'], ['tv', 'Taxable', 'money'], ['cgst', 'CGST', 'money'], ['sgst', 'SGST', 'money'], ['igst', 'IGST', 'money'], ['v', 'GST', 'money']];
        foreach (all("SELECT i.* FROM invoices i WHERE $bill AND i.invoice_type = 'gst' AND i.invoice_date $D ORDER BY i.invoice_date DESC, i.id DESC LIMIT $max", $P) as $r)
            $R['rows'][] = ['name' => $r['customer_name'] ?: 'Walk-in', 'no' => $r['invoice_no'], 'date' => $r['invoice_date'], 'tv' => $n2($r['taxable_value']), 'cgst' => $n2($r['cgst']), 'sgst' => $n2($r['sgst']),
                            'igst' => $n2($r['igst']), 'v' => $n2($r['cgst'] + $r['sgst'] + $r['igst']), 'go' => ['bill', (int) $r['id']]];
        break;
    case 'purchases':
        $s = one("SELECT COUNT(*) n, COUNT(DISTINCT p.supplier_id) s FROM purchases p WHERE $pur AND p.bill_date $D", $P);
        $R['count'] = (int) $s['n'];
        $R['cards'] = [['Bills', (int) $s['n'], 'int'], ['Suppliers', (int) $s['s'], 'int'], ['Average bill', $s['n'] ? $n2($R['total'] / $s['n']) : 0.0, 'money']];
        $R['split_title'] = 'Top suppliers';
        $R['split'] = $split("SELECT s.name, SUM(p.total) v FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE $pur AND p.bill_date $D GROUP BY s.id, s.name ORDER BY v DESC LIMIT 6", $P);
        $R['cols'] = [['name', 'Supplier', 'text'], ['no', 'Bill no.', 'text'], ['date', 'Date', 'date'], ['v', 'Amount', 'money']];
        foreach (all("SELECT p.id, p.bill_no, p.bill_date, p.total, s.name FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE $pur AND p.bill_date $D ORDER BY p.bill_date DESC, p.id DESC LIMIT $max", $P) as $r)
            $R['rows'][] = ['name' => (string) $r['name'], 'no' => (string) $r['bill_no'], 'date' => $r['bill_date'], 'v' => $n2($r['total']), 'go' => ['purchase', (int) $r['id']]];
        break;
    case 'expenses':
        $R['count'] = (int) scalar("SELECT COUNT(*) FROM expenses e WHERE $exp AND e.spent_on $D", $P);
        $R['split_title'] = 'By category';
        $R['split'] = $split("SELECT e.category name, SUM(e.amount) v FROM expenses e WHERE $exp AND e.spent_on $D GROUP BY e.category ORDER BY v DESC LIMIT 8", $P);
        $days = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
        $R['cards'] = [['Entries', $R['count'], 'int'], ['Per day', $n2($R['total'] / max(1, $days)), 'money'], ['Categories', count($R['split']), 'int']];
        $R['cols'] = [['name', 'Category', 'text'], ['note', 'Details', 'text'], ['date', 'Date', 'date'], ['mode', 'Paid by', 'text'], ['v', 'Amount', 'money']];
        foreach (all("SELECT e.category, e.paid_to, e.note, e.spent_on, e.mode, e.amount FROM expenses e WHERE $exp AND e.spent_on $D ORDER BY e.spent_on DESC, e.id DESC LIMIT $max", $P) as $r)
            $R['rows'][] = ['name' => $r['category'], 'note' => implode(' · ', array_filter([$r['paid_to'], $r['note']])), 'date' => $r['spent_on'], 'mode' => $r['mode'], 'v' => $n2($r['amount']), 'go' => null];
        break;
    case 'dues':
        $rows = all("SELECT * FROM (" . customers_sql() . ") x WHERE balance > 0.5 ORDER BY balance DESC, id");
        $R['good'] = -1;
        $R['total'] = $n2(array_sum(array_column($rows, 'balance'))); $R['count'] = count($rows);
        $old = array_filter($rows, fn($r) => $r['last_activity'] < date('Y-m-d', strtotime('-30 days')));
        $R['cards'] = [['Customers', count($rows), 'int'], ['Highest due', $n2($rows[0]['balance'] ?? 0), 'money'], ['Quiet over 30 days', $n2(array_sum(array_column($old, 'balance'))), 'money']];
        $R['split_title'] = 'Highest dues';
        $R['split'] = array_map(fn($r) => ['name' => $r['name'], 'v' => $n2($r['balance'])], array_slice($rows, 0, 6));
        $R['cols'] = [['name', 'Customer', 'text'], ['phone', 'Phone', 'text'], ['date', 'Last bill', 'date'], ['v', 'Due', 'money']];
        foreach (array_slice($rows, 0, $max) as $r) $R['rows'][] = ['name' => $r['name'], 'phone' => (string) $r['phone'], 'date' => $r['last_bill'], 'v' => $n2($r['balance']), 'go' => ['customer', (int) $r['id']]];
        break;
    default:   // stock, low, out
        $state = "CASE WHEN stock_qty <= 0 THEN 'out' WHEN stock_qty <= reorder_level THEN 'low' ELSE 'ok' END";
        $w = 'active = 1 AND ' . item_sql('id');
        $c = array_column(all("SELECT $state st, COUNT(*) v FROM items WHERE $w GROUP BY st"), 'v', 'st') + ['ok' => 0, 'low' => 0, 'out' => 0];
        if ($kind !== 'stock') $w .= " AND $state = '$kind'";
        $R['fmt'] = 'int'; $R['good'] = $kind === 'stock' ? 0 : -1;
        $R['total'] = $R['count'] = (int) ($kind === 'stock' ? array_sum($c) : $c[$kind]);
        $R['cards'] = [['In stock', (int) $c['ok'], 'int'], ['Running low', (int) $c['low'], 'int'], ['Out of stock', (int) $c['out'], 'int']];
        $R['split_title'] = 'Stock status';
        $R['split'] = [['name' => 'In stock', 'v' => (int) $c['ok']], ['name' => 'Running low', 'v' => (int) $c['low']], ['name' => 'Out of stock', 'v' => (int) $c['out']]];
        $R['cols'] = [['name', 'Product', 'text'], ['code', 'Code', 'text'], ['price', 'Selling price', 'money'], ['low', 'Alert at', 'qty'], ['v', 'In stock', 'qty']];
        foreach (all("SELECT id, name, part_number, unit, stock_qty, reorder_level, sale_price, gst_rate FROM items WHERE $w ORDER BY " . ($kind === 'stock' ? 'name' : 'stock_qty - reorder_level, name') . " LIMIT $max") as $r)
            $R['rows'][] = ['name' => $r['name'], 'code' => $r['part_number'], 'price' => with_gst($r['sale_price'], $r['gst_rate']), 'low' => $q3($r['reorder_level']), 'v' => $q3($r['stock_qty']), 'unit' => $r['unit'], 'go' => ['item', (int) $r['id']]];
    }
    return $R;
}

/** A value as text for the PDF and the website's table. */
function tile_fmt($v, string $fmt): string
{
    if ($v === null || $v === '') return '';
    return match ($fmt) {
        'money' => money($v), 'date' => date('d-M-Y', strtotime((string) $v)), 'qty' => qty_fmt($v), 'pct' => rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.') . '%',
        'int' => number_format((int) $v), default => (string) $v,
    };
}

function tile_period_text(array $R): string
{
    return !$R['dated'] ? 'As on ' . date('d-M-Y') : date('d-M-Y', strtotime($R['from'])) . ($R['from'] === $R['to'] ? '' : ' to ' . date('d-M-Y', strtotime($R['to'])));
}

function tile_file_name(array $R, string $ext): string
{
    return trim(preg_replace('/[^A-Za-z0-9]+/', '-', $R['title']), '-') . '-' . ($R['dated'] ? $R['from'] . '-to-' . $R['to'] : today()) . '.' . $ext;
}

/** Excel file (.xlsx): heading, period, total, then every row with real numbers and dates. */
function tile_xlsx(array $R): string
{
    $x = fn($s) => htmlspecialchars(preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = fn(int $i) => chr(65 + $i);
    $n = 0; $xml = '';
    $row = function (array $cells) use (&$n, &$xml, $col, $x) {   // cell: [value, style, is text]
        $n++;
        $xml .= "<row r=\"$n\">";
        foreach (array_values($cells) as $i => [$v, $st, $txt]) {
            if ($v === '' || $v === null) continue;
            $ref = $col($i) . $n;
            $xml .= $txt ? "<c r=\"$ref\" s=\"$st\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . $x($v) . '</t></is></c>' : "<c r=\"$ref\" s=\"$st\"><v>" . (float) $v . '</v></c>';
        }
        $xml .= '</row>';
    };
    $row([[company_name(), 1, true]]);
    $row([[$R['title'] . ' · ' . tile_period_text($R), 0, true]]);
    $row([['Total', 1, true], [$R['total'], $R['fmt'] === 'money' ? 5 : 1, false]]);
    foreach ($R['cards'] as [$l, $v, $f]) $row([[$l . ($f === 'pct' ? ' %' : ''), 0, true], [$v, $f === 'money' ? 3 : 0, false]]);
    $n++;
    $row(array_map(fn($c) => [$c[1] . ($c[2] === 'pct' ? ' %' : ''), 2, true], $R['cols']));
    $head = $n;
    $epoch = new DateTimeImmutable('1899-12-30');
    foreach ($R['rows'] as $r) $row(array_map(function ($c) use ($r, $epoch) {
        $v = $r[$c[0]] ?? '';
        if ($c[2] === 'text' || $v === '' || $v === null) return [$v, 0, true];
        if ($c[2] === 'date') return [$epoch->diff(new DateTimeImmutable(substr((string) $v, 0, 10)))->days, 4, false];
        return [$v, $c[2] === 'money' ? 3 : 0, false];
    }, $R['cols']));
    $cols = '';
    foreach ($R['cols'] as $i => $c) $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . ($i === 0 ? 34 : ($c[2] === 'text' ? 20 : 14)) . '" customWidth="1"/>';
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'; $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'; $h = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $files = [
        '[Content_Types].xml' => $h . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => $h . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => $h . "<workbook xmlns=\"$ns\" xmlns:r=\"$rel\"><sheets><sheet name=\"" . $x(mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], ' ', $R['title']), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => $h . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => $h . "<styleSheet xmlns=\"$ns\"><numFmts count=\"2\"><numFmt numFmtId=\"170\" formatCode=\"#,##0.00\"/><numFmt numFmtId=\"171\" formatCode=\"dd\\-mmm\\-yyyy\"/></numFmts><fonts count=\"3\"><font><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"12\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><color rgb=\"FFFFFFFF\"/><name val=\"Calibri\"/></font></fonts><fills count=\"3\"><fill><patternFill patternType=\"none\"/></fill><fill><patternFill patternType=\"gray125\"/></fill><fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF1E3A8A\"/></patternFill></fill></fills><borders count=\"1\"><border/></borders><cellStyleXfs count=\"1\"><xf/></cellStyleXfs><cellXfs count=\"6\"><xf/><xf fontId=\"1\" applyFont=\"1\"/><xf fontId=\"2\" fillId=\"2\" applyFont=\"1\" applyFill=\"1\"/><xf numFmtId=\"170\" applyNumberFormat=\"1\"/><xf numFmtId=\"171\" applyNumberFormat=\"1\"/><xf numFmtId=\"170\" fontId=\"1\" applyFont=\"1\" applyNumberFormat=\"1\"/></cellXfs></styleSheet>",
        'xl/worksheets/sheet1.xml' => $h . "<worksheet xmlns=\"$ns\"><sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"$head\" topLeftCell=\"A" . ($head + 1) . "\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews><cols>$cols</cols><sheetData>$xml</sheetData><autoFilter ref=\"A$head:" . $col(count($R['cols']) - 1) . max($head, $n) . '"/></worksheet>',
    ];
    $tmp = tempnam(sys_get_temp_dir(), 'xl');
    try {
        $z = new ZipArchive();
        if ($z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot make the Excel file.');
        foreach ($files as $name => $body) $z->addFromString($name, $body);
        $z->close();
        return (string) file_get_contents($tmp);
    } finally { @unlink($tmp); }
}

/** A4 PDF of the report: total, cards, the trend as bars, then the rows. */
function tile_pdf(array $R): string
{
    require_once __DIR__ . '/invoice_pdf.php';
    $rows = array_slice($R['rows'], 0, 1500);   // dompdf: a longer table takes minutes (Excel has every row)
    $max = max(1, ...array_map('abs', $R['trend'] ?: [1]));
    $bars = array_map(null, $R['labels'], $R['trend']);
    $step = max(1, (int) ceil(count($bars) / 12));
    $val = fn($v, $f) => ($f === 'money' ? '₹ ' : '') . tile_fmt($v, $f);
    ob_start(); ?>
<!doctype html><html><head><meta charset="utf-8"><style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; } body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; }
  table { border-collapse: collapse; width: 100%; } td, th { padding: 0; vertical-align: top; } .r { text-align: right; } .b { font-weight: bold; } .muted { color: #6b7280; }
  .hero { background: #1e3a8a; color: #fff; padding: 12pt 14pt; margin: 10pt 0 8pt; } .hero .v { font-size: 19pt; font-weight: bold; }
  .card { border: 0.75pt solid #cbd5e1; padding: 7pt 9pt; } .card .v { font-size: 11pt; font-weight: bold; }
  .li { margin-top: 10pt; } .li th { background: #1e3a8a; color: #fff; font-size: 7.2pt; padding: 5pt 4pt; text-align: left; } .li th.r { text-align: right; } .li thead { display: table-header-group; }
  .li tr { page-break-inside: avoid; } .li td { padding: 4pt; border-bottom: 0.5pt solid #d8dee8; font-size: 7.6pt; }
</style></head><body>
<div class="b" style="font-size:14pt; color:#1e3a8a"><?= pdf_text(company_name(), 14, true, '#1e3a8a') ?></div>
<div class="muted"><?= e($R['title']) ?> · <?= e(tile_period_text($R)) ?></div>
<div class="hero"><div><?= e($R['title']) ?></div><div class="v"><?= e($val($R['total'], $R['fmt'])) ?></div>
  <?php if ($R['prev']): ?><div style="font-size:7.4pt"><?= e(date('d M', strtotime($R['prev']['from'])) . ' – ' . date('d M Y', strtotime($R['prev']['to']))) ?>: <?= e($val($R['prev']['total'], $R['fmt'])) ?></div><?php endif; ?></div>
<table><tr><?php foreach ($R['cards'] as $i => [$l, $v, $f]): ?><td style="width:33%;<?= $i ? ' padding-left:6pt' : '' ?>"><div class="card"><div class="muted" style="font-size:7pt"><?= pdf_text((string) $l, 7, false, '#6b7280') ?></div><div class="v"><?= e($val($v, $f)) ?></div></div></td><?php endforeach; ?></tr></table>
<?php if (count($bars) > 1): ?><table style="margin-top:12pt; table-layout:fixed"><tr><?php foreach ($bars as [$l, $v]): ?><td style="vertical-align:bottom; height:74pt; padding:0 1pt"><div style="height:<?= round(max(0, $v) / $max * 70, 1) ?>pt; background:#3b82f6"></div></td><?php endforeach; ?></tr>
  <tr><?php foreach ($bars as $i => [$l, $v]): ?><td class="muted" style="font-size:5.6pt; border-top:0.5pt solid #cbd5e1; white-space:nowrap"><?= $i % $step ? '' : e($l) ?></td><?php endforeach; ?></tr></table><?php endif; ?>
<table class="li"><thead><tr><?php foreach ($R['cols'] as $c): ?><th<?= $c[2] === 'text' || $c[2] === 'date' ? '' : ' class="r"' ?>><?= e($c[1]) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><?php foreach ($R['cols'] as $c): ?><td<?= $c[2] === 'text' || $c[2] === 'date' ? '' : ' class="r"' ?>><?= $c[2] === 'text' ? pdf_text((string) ($r[$c[0]] ?? ''), 7.6) : e(tile_fmt($r[$c[0]] ?? '', $c[2])) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="<?= count($R['cols']) ?>" class="muted">Nothing in this period</td></tr><?php endif; ?>
</tbody></table>
<?php if ($R['count'] > count($rows)): ?><p class="muted">First <?= count($rows) ?> of <?= $R['count'] ?> rows.</p><?php endif; ?>
<?php if ($R['note']): ?><p class="muted"><?= e($R['note']) ?></p><?php endif; ?>
</body></html>
<?php
    $pdf = invoice_pdf_render(ob_get_clean());
    $cv = $pdf->getCanvas();
    $cv->page_text($cv->get_width() - 98, $cv->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/** Sends the report as a file (xlsx | pdf). $inline: a PDF opens in the viewer (Print). */
function tile_send(array $R, string $fmt, bool $inline = false): never
{
    $x = $fmt === 'xlsx';
    $bytes = $x ? tile_xlsx($R) : tile_pdf($R);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . ($x ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf'));
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: ' . ($inline && !$x ? 'inline' : 'attachment') . '; filename="' . tile_file_name($R, $x ? 'xlsx' : 'pdf') . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}
