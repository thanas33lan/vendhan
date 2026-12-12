<?php
/**
 * Lists for the two-panel bulk picker (assets/js/dual-pick.js): customers, suppliers and products, recently used first.
 * "Used" = the last bill, payment, goods entry or route visit of a customer; the last purchase or payment of a supplier;
 * the last sale or purchase of a product. Never used = after the used ones, by name.
 * Used by Settings → Users (what a login sees) and Route Collection → Routes (customers of a route), through admin/api/assign_list.php.
 */

/** Last day each customer / supplier / item was used: [id => 'Y-m-d']. */
function assign_last_used(string $type): array
{
    $sql = [
        'customer' => ["SELECT customer_id AS id, MAX(invoice_date) AS d FROM invoices WHERE customer_id IS NOT NULL GROUP BY customer_id",
                       "SELECT customer_id AS id, MAX(paid_on) AS d FROM customer_payments GROUP BY customer_id",
                       "SELECT customer_id AS id, MAX(entry_date) AS d FROM customer_goods GROUP BY customer_id",
                       "SELECT customer_id AS id, DATE(MAX(in_at)) AS d FROM visits GROUP BY customer_id"],
        'supplier' => ["SELECT supplier_id AS id, MAX(bill_date) AS d FROM purchases GROUP BY supplier_id",
                       "SELECT supplier_id AS id, MAX(paid_on) AS d FROM supplier_payments GROUP BY supplier_id"],
        'item'     => ["SELECT ii.item_id AS id, MAX(i.invoice_date) AS d FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.item_id IS NOT NULL GROUP BY ii.item_id",
                       "SELECT pi.item_id AS id, MAX(p.bill_date) AS d FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id GROUP BY pi.item_id"],
    ][$type];
    $last = [];
    foreach ($sql as $s) {
        try { $rows = all($s); } catch (PDOException $e) { continue; }   // a table of a later migration (visits: V062)
        foreach ($rows as $r) if ($r['d'] !== null && $r['d'] > ($last[(int) $r['id']] ?? '')) $last[(int) $r['id']] = (string) $r['d'];
    }
    return $last;
}

/**
 * Rows to pick from: [{id, name, sub, last, off}], recently used first. $keep = ids already assigned: they are listed even
 * when switched off, so saving does not quietly drop them.
 */
function assign_rows(string $type, array $keep = []): array
{
    [$table, $cols] = ['customer' => ['customers', 'phone, address, latitude AS lat, longitude AS lng'],
                       'supplier' => ['suppliers', 'phone, address'],
                       'item' => ['items', 'part_number, brand']][$type];
    $scope = $type === 'item' ? item_sql('id') : party_sql($type, 'id');
    $keep = array_filter(array_map('intval', $keep));
    $last = assign_last_used($type);
    $out = [];
    foreach (all("SELECT id, name, active, $cols FROM $table WHERE $scope AND (active = 1" . ($keep ? ' OR id IN (' . implode(',', $keep) . ')' : '') . ") ORDER BY name, id") as $r) {
        $sub = $type === 'item' ? [$r['part_number'], $r['brand']] : [$r['phone'], $r['address']];
        $row = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'sub' => implode(' · ', array_filter(array_map(fn($x) => trim((string) $x), $sub), 'strlen')),
                'last' => $last[(int) $r['id']] ?? null, 'off' => !$r['active']];
        if ($type === 'customer') $row += ['lat' => $r['lat'], 'lng' => $r['lng']];
        $out[] = $row;
    }
    usort($out, fn($a, $b) => strcmp((string) $b['last'], (string) $a['last']));   // stable: same day stays by name
    return $out;
}

/** The picker sends its ids as one field "3,8,12": a field per id would stop at PHP's max_input_vars (1000). */
function assign_ids($v): array
{
    return array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : explode(',', (string) $v)), fn($x) => $x > 0)));
}
