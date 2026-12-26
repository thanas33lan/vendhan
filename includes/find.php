<?php
/**
 * One search for everything (app 1.64: the Search button; website: Ctrl+K): customers with their due and last bill,
 * suppliers with what we owe and the last purchase, products with stock and price, bills by number.
 * Every part follows the login's privileges and, for a limited login (V047), its own customers / suppliers / products.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/daily_brief.php';
require_once __DIR__ . '/vehicles.php';
require_once __DIR__ . '/serials.php';

/** ['customers' => [...], 'suppliers' => [...], 'items' => [...], 'bills' => [...]] — empty lists below 2 letters. */
function find_all(string $q, int $n = 6): array
{
    $out = ['customers' => [], 'suppliers' => [], 'items' => [], 'bills' => []];
    $q = trim(mb_substr($q, 0, 60));
    if (mb_strlen($q) < 2) return $out;
    require_once __DIR__ . '/service_jobs.php';
    if (serials_imei() || service_on()) {   // V075: the phones in for service / warranty claims, and in a mobile phone shop the code of a printed label finds its customer / supplier / phone alone
        require_once __DIR__ . '/party_labels.php';
        $u = current_user();
        $jobRow = fn($j) => ['id' => (int) $j['id'], 'no' => $j['job_no'], 'code' => service_code_show($j['track_code']), 'name' => $j['cust_name'], 'phone' => (string) $j['cust_phone'],
            'device' => service_device($j), 'status' => $j['status'], 'kind' => $j['kind'], 'label' => service_status($j['status'], $j['kind'])[0]];
        if ($u && ($L = party_label_find($q, $u))) {
            if ($L['kind'] === 'job') { $out['jobs'] = [$jobRow(service_job($L['id'], $u))]; return $out; }
            $k = $L['kind'] . 's';
            foreach (with_due_days($L['kind'], all("SELECT * FROM (" . ($k === 'customers' ? customers_sql() : suppliers_sql()) . ") x WHERE id = ?", [$L['id']])) as $r)
                $out[$k][] = ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone'], 'balance' => round((float) $r['balance'], 2), 'due_days' => $r['due_days'],
                    'bills' => (int) $r['bills'], 'last_bill' => $r['last_bill'], 'last_no' => '', 'last_total' => null];
            return $out;
        }
        if ($u && service_on() && can('service.view')) $out['jobs'] = array_map($jobRow, service_jobs($u, '', $q, $n));
    }
    $esc = fn(string $s) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    $like = '%' . $esc($q) . '%'; $starts = $esc($q) . '%';
    // the newest bill of each party: [party id => row]
    $last = function (string $table, string $col, string $date, string $no, array $rows): array {
        $ids = array_map(fn($r) => (int) $r['id'], $rows);
        if (!$ids) return [];
        $m = [];
        foreach (all("SELECT x.id, x.$col pid, x.$no no, x.total FROM $table x JOIN (SELECT $col pid, MAX($date) d FROM $table WHERE $col IN (" . implode(',', $ids) . ") GROUP BY $col) z
                      ON z.pid = x.$col AND z.d = x.$date ORDER BY x.id") as $r) $m[(int) $r['pid']] = $r;
        return $m;
    };
    $party = fn(array $r, ?array $b) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone'], 'balance' => round((float) $r['balance'], 2),
        'due_days' => $r['due_days'], 'bills' => (int) $r['bills'], 'last_bill' => $r['last_bill'], 'last_no' => (string) ($b['no'] ?? ''), 'last_total' => $b ? round((float) $b['total'], 2) : null];

    if (can('customers.view')) {
        $P = [$like, $like, $like, $like, $like];
        if (vehicles_ready()) $P[] = $like;
        $rows = all("SELECT * FROM (" . customers_sql() . " WHERE c.active = 1 AND (c.name LIKE ? OR c.legal_name LIKE ? OR c.phone LIKE ? OR c.whatsapp LIKE ? OR c.vehicle_no LIKE ?" . vehicle_search_sql('c', '?') . ")) x
                     ORDER BY (name LIKE ?) DESC, last_activity DESC, id DESC LIMIT $n", [...$P, $starts]);
        $b = can('bills.view') ? $last('invoices', 'customer_id', 'invoice_date', 'invoice_no', $rows) : [];
        $out['customers'] = array_map(fn($r) => $party($r, $b[(int) $r['id']] ?? null), with_due_days('customer', $rows));
    }
    if (can('suppliers.view') || can('purchases.view')) {
        $rows = all("SELECT * FROM (" . suppliers_sql() . " WHERE s.active = 1 AND (s.name LIKE ? OR s.phone LIKE ? OR s.gstin LIKE ?)) x
                     ORDER BY (name LIKE ?) DESC, last_activity DESC, id DESC LIMIT $n", [$like, $like, $like, $starts]);
        $b = can('purchases.view') ? $last('purchases', 'supplier_id', 'bill_date', 'bill_no', $rows) : [];
        $out['suppliers'] = array_map(fn($r) => $party($r, $b[(int) $r['id']] ?? null), with_due_days('supplier', $rows));
    }
    if (can('items.view')) {
        // every word somewhere in the name, brand or codes: "turmeric 50" finds "50 GM Turmeric Powder"; a serial number finds its product
        $w = []; $P = [];
        foreach (array_slice(preg_split('/\s+/', $q), 0, 6) as $x) {
            $w[] = '(name LIKE ? OR part_number LIKE ? OR brand LIKE ? OR mfr_part_no LIKE ? OR category LIKE ? OR barcode LIKE ?)';
            array_push($P, ...array_fill(0, 6, '%' . $esc($x) . '%'));
        }
        $run = fn(int $sn) => all("SELECT id, name, part_number, brand, unit, stock_qty, sale_price, dealer_price, purchase_price, gst_rate FROM items
                     WHERE active = 1 AND " . item_sql('id') . " AND ((" . implode(' AND ', $w) . ") OR id = ?)
                     ORDER BY (id = ?) DESC, (part_number = ? OR barcode = ?) DESC, (name LIKE ?) DESC, " . item_last_used_sql() . " DESC, id DESC LIMIT $n", [...$P, $sn, $sn, $q, $q, $starts]);
        $rows = $run((int) (serials_find($q, false)[0]['item_id'] ?? 0));
        $out['items'] = array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => (string) $r['part_number'], 'brand' => (string) $r['brand'], 'unit' => (string) $r['unit'],
            'qty' => round((float) $r['stock_qty'], 3), 'price' => round((float) with_gst($r['sale_price'], $r['gst_rate']), 2),
            'dealer' => round((float) with_gst($r['dealer_price'], $r['gst_rate']), 2), 'cost' => can('items.cost') ? round((float) with_gst($r['purchase_price'], $r['gst_rate']), 2) : null], $rows);
    }
    if (can('bills.view') && preg_match('/\d/', $q)) {
        $rows = all("SELECT id, invoice_no, invoice_date, customer_id, customer_name, total, status FROM invoices WHERE " . party_bill_sql() . " AND invoice_no LIKE ? ORDER BY invoice_date DESC, id DESC LIMIT $n", [$like]);
        $out['bills'] = array_map(fn($r) => ['id' => (int) $r['id'], 'no' => $r['invoice_no'], 'date' => $r['invoice_date'], 'customer' => (string) $r['customer_name'],
            'total' => round((float) $r['total'], 2), 'due' => $r['due']], bills_with_due($rows));
    }
    return $out;
}
