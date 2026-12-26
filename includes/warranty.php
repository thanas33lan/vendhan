<?php
/**
 * Warranty (V075): what the shop's own records say about a serial number, a bill or a product, and the units sent back to the
 * company / distributor (service_claims): which number went, when, to whom, and what came back when — a new unit (its number), the
 * same one repaired, a credit, or the same one refused. For customers' jobs (service_jobs.php) and for the shop's own faulty stock.
 *
 * The register of serial numbers (item_serials) follows: a unit of the shop's stock is not "in stock" while it is away; a new unit
 * takes the place of the old one, on the same bill and with the same warranty. The stock quantity never changes here.
 */
require_once __DIR__ . '/service_jobs.php';

/** outcome => [label for the shop, icon, colour, what the customer reads on the tracking page] */
const CLAIM_OUTCOMES = [
    'replaced' => ['New one given',    'bi-arrow-repeat',  'success',   'The company gave a new one. New serial number: '],
    'repaired' => ['Repaired',         'bi-tools',         'success',   'The company repaired it.'],
    'credit'   => ['Credit given',     'bi-cash-coin',     'info',      'The company gave a credit for it.'],
    'rejected' => ['Not accepted',     'bi-x-circle',      'danger',    'The company did not accept the claim and returned it.'],
];
const CLAIM_LATE_DAYS = 15;   // away longer than this = shown as late

// ------------------------------------------------------------------ the shop's records

/** Over, running, or not known: 'over' | 'in' | ''. */
function warranty_state(?string $until, ?string $on = null): string { return $until ? ($until < ($on ?: today()) ? 'over' : 'in') : ''; }

/** One unit of the register with its sale, warranty and what is going on with it. Names only where this login may see them. */
function warranty_unit(array $r): array
{
    $s = one("SELECT s.*, i.name, i.brand, i.warranty_months, i.supplier_id item_supplier FROM item_serials s JOIN items i ON i.id = s.item_id WHERE s.id = ?", [$r['id']]);
    $b = $s['invoice_id'] ? one("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_id, i.customer_name, c.phone FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id WHERE i.id = ? AND " . party_bill_sql('i.'), [$s['invoice_id']]) : null;
    if ($b && !can('bills.view')) $b = null;
    $p = $s['purchase_id'] ? one("SELECT supplier_id FROM purchases WHERE id = ?", [$s['purchase_id']]) : null;
    $sup = (int) ($p['supplier_id'] ?? $s['item_supplier']);
    $sup = $sup && claim_sees_suppliers() && party_allowed('supplier', $sup) ? one("SELECT id, name FROM suppliers WHERE id = ?", [$sup]) : null;
    $sold = $s['status'] === 'sold' ? $s['sold_on'] : null;
    $until = $sold ? ($s['warranty_until'] ?: warranty_end($sold, $s['warranty_months'])) : null;
    return ['type' => 'unit', 'item_id' => (int) $s['item_id'], 'product' => $s['name'], 'brand' => (string) $s['brand'], 'serial' => $s['serial'], 'status' => $s['status'],
        'text' => serials_unit_info($s + ['match' => 'exact'])['text'], 'sold_on' => (string) $sold, 'bill_no' => (string) ($b['invoice_no'] ?? ''), 'invoice_id' => (int) ($b['id'] ?? 0),
        'customer_id' => (int) ($b['customer_id'] ?? 0), 'cust_name' => (string) ($b['customer_name'] ?? ''), 'cust_phone' => (string) ($b['phone'] ?? ''),
        'supplier_id' => (int) ($sup['id'] ?? 0), 'supplier' => (string) ($sup['name'] ?? ''), 'warranty_until' => (string) $until, 'state' => warranty_state($until)]
        + warranty_open((int) $s['item_id'], $s['serial']);
}

/** Is this number in the shop as a job, or at the company, right now? */
function warranty_open(int $itemId, string $serial): array
{
    if ($serial === '') return ['job' => null, 'away' => null];
    $j = one("SELECT id, job_no FROM service_jobs WHERE imei = ? AND (item_id = ? OR item_id IS NULL) AND status IN ('" . implode("','", SERVICE_OPEN) . "') AND " . service_scope_sql(current_user()) . " ORDER BY id DESC LIMIT 1", [$serial, $itemId]);
    $c = one("SELECT id, claim_no, sent_on FROM service_claims WHERE serial_out = ? AND item_id = ? AND back_on IS NULL LIMIT 1", [$serial, $itemId]);
    return ['job' => $j ? ['id' => (int) $j['id'], 'no' => $j['job_no']] : null, 'away' => $c ? ['id' => (int) $c['id'], 'no' => $c['claim_no'], 'sent_on' => $c['sent_on']] : null];
}

/**
 * A serial number (typed or scanned), a bill number or a product name → what the forms may be filled with: units, else the lines of
 * the bill, else products. All rows have the same keys; type = unit | line | item.
 */
function warranty_lookup(string $q, int $limit = 12): array
{
    $q = trim(mb_substr($q, 0, 200));
    if (mb_strlen($q) < 2) return [];
    $out = [];
    foreach (serials_find($q, true, $limit) as $r) if ($r['match'] !== 'similar') $out[] = warranty_unit($r);
    if ($out) return $out;
    $row = fn(array $x) => $x + ['type' => 'item', 'item_id' => 0, 'product' => '', 'brand' => '', 'serial' => '', 'status' => '', 'text' => '', 'sold_on' => '', 'bill_no' => '', 'invoice_id' => 0,
        'customer_id' => 0, 'cust_name' => '', 'cust_phone' => '', 'supplier_id' => 0, 'supplier' => '', 'warranty_until' => '', 'state' => '', 'job' => null, 'away' => null];
    $like = '%' . addcslashes($q, '\\%_') . '%';
    if (can('bills.view') && preg_match('/\d/', $q)) {
        foreach (all("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_id, i.customer_name, c.phone, l.item_id, l.serials, COALESCE(p.name, l.description) name, p.brand, p.warranty_months, p.supplier_id
                      FROM invoices i JOIN invoice_items l ON l.invoice_id = i.id LEFT JOIN items p ON p.id = l.item_id LEFT JOIN customers c ON c.id = i.customer_id
                      WHERE (i.invoice_no = ? OR i.invoice_no LIKE ?) AND " . party_bill_sql('i.') . " ORDER BY i.id DESC, l.id LIMIT 40", [$q, '%/' . addcslashes($q, '\\%_')]) as $l) {
            $until = warranty_end($l['invoice_date'], $l['warranty_months']);
            $sup = (int) $l['supplier_id'];
            foreach (serials_parse($l['serials']) ?: [''] as $sn) {
                if ($sn !== '' && $l['item_id']) $sn = serials_current((int) $l['item_id'], $sn, (int) $l['id']);
                $out[] = $row(['type' => 'line', 'item_id' => (int) $l['item_id'], 'product' => (string) $l['name'], 'brand' => (string) $l['brand'], 'serial' => $sn, 'text' => 'Sold on ' . date('d-m-Y', strtotime($l['invoice_date'])) . ' · bill ' . $l['invoice_no'] . ' · ' . $l['customer_name'],
                    'sold_on' => $l['invoice_date'], 'bill_no' => $l['invoice_no'], 'invoice_id' => (int) $l['id'], 'customer_id' => (int) $l['customer_id'], 'cust_name' => (string) $l['customer_name'], 'cust_phone' => (string) $l['phone'],
                    'supplier_id' => $sup && claim_sees_suppliers() && party_allowed('supplier', $sup) ? $sup : 0, 'warranty_until' => (string) $until, 'state' => warranty_state($until)] + warranty_open((int) $l['item_id'], $sn));
                if (count($out) >= 40) break 2;
            }
        }
        if ($out) return $out;
    }
    if (mb_strlen($q) < 3) return [];
    foreach (all("SELECT id, name, brand, part_number, supplier_id, warranty_months FROM items WHERE active = 1 AND (name LIKE ? OR part_number LIKE ? OR barcode = ?) AND " . item_sql('id') . " ORDER BY name LIMIT " . $limit, [$like, $like, $q]) as $i)
        $out[] = $row(['item_id' => (int) $i['id'], 'product' => $i['name'], 'brand' => (string) $i['brand'], 'text' => implode(' · ', array_filter([$i['part_number'], $i['warranty_months'] ? $i['warranty_months'] . ' months warranty' : ''])),
            'supplier_id' => $i['supplier_id'] && claim_sees_suppliers() && party_allowed('supplier', (int) $i['supplier_id']) ? (int) $i['supplier_id'] : 0]);
    return $out;
}

/** The unit with exactly this number (of this product, when known), only when there is one. */
function warranty_unit_of(?string $serial, ?int $itemId): ?array
{
    if ((string) $serial === '') return null;
    $r = all("SELECT id FROM item_serials WHERE serial = ?" . ($itemId ? ' AND item_id = ' . $itemId : '') . " LIMIT 2", [$serial]);
    return count($r) === 1 ? warranty_unit($r[0]) : null;
}

/** Fields of a warranty job: what the person left empty comes from the shop's records (serial number, then bill number, then the product). */
function warranty_fill(array $f): array
{
    $f += ['item_id' => null, 'bill_no' => null, 'sold_on' => null, 'warranty_until' => null];
    $f['invoice_id'] = null;
    if ($u = warranty_unit_of($f['imei'] ?? null, (int) $f['item_id'])) {
        $f['item_id'] = $u['item_id'];
        foreach (['bill_no', 'sold_on', 'warranty_until'] as $k) if (!$f[$k] && $u[$k] !== '') $f[$k] = $u[$k];
    }
    if ($f['bill_no'] && ($b = one("SELECT id, invoice_date FROM invoices WHERE invoice_no = ? AND " . party_bill_sql() . " LIMIT 1", [$f['bill_no']]))) {
        $f['invoice_id'] = (int) $b['id'];
        $f['sold_on'] = $f['sold_on'] ?: $b['invoice_date'];
    }
    if (!$f['warranty_until'] && $f['item_id']) $f['warranty_until'] = warranty_end($f['sold_on'], scalar("SELECT warranty_months FROM items WHERE id = ?", [$f['item_id']]));
    return $f;
}

/** A request from the website is taken in: the shop's records count, not what was typed. What the customer wrote differently stays in the private note. */
function warranty_accept(array $j): array
{
    $u = warranty_unit_of($j['imei'], (int) $j['item_id']);
    $f = ['item_id' => $j['item_id'], 'imei' => $j['imei'], 'bill_no' => $j['bill_no'], 'sold_on' => $j['sold_on'], 'warranty_until' => $j['warranty_until']];
    $note = [];
    if ($u) foreach (['bill_no' => 'bill number', 'sold_on' => 'date of purchase'] as $k => $l) {
        if ($u[$k] === '') continue;
        if ($f[$k] && $f[$k] !== $u[$k]) $note[] = "$l " . ($k === 'sold_on' ? date('d-m-Y', strtotime($f[$k])) : $f[$k]);
        $f[$k] = $u[$k];
    }
    $f = array_intersect_key(warranty_fill($f), array_flip(['item_id', 'invoice_id', 'bill_no', 'sold_on', 'warranty_until']));
    return $f + ($note ? ['staff_note' => mb_substr(trim($j['staff_note'] . "\nThe customer wrote: " . implode(', ', $note)), 0, 1000)] : []);
}

// ------------------------------------------------------------------ units at the company

/** A limited login sees the units of its own suppliers and those it sent. */
function claim_scope_sql(array $u, string $a = 'c.'): string
{
    return party_scoped($u) ? '(' . party_sql('supplier', $a . 'supplier_id') . ' OR ' . $a . 'created_by = ' . (int) $u['id'] . ')' : '1=1';
}

const CLAIM_SQL = "SELECT c.*, j.job_no, j.cust_name, j.track_code, u.name by_name, DATEDIFF(COALESCE(c.back_on, CURDATE()), c.sent_on) days
                   FROM service_claims c LEFT JOIN service_jobs j ON j.id = c.job_id LEFT JOIN users u ON u.id = c.created_by WHERE ";

function claim_get(int $id, array $u): ?array { return $id ? one(CLAIM_SQL . "c.id = ? AND " . claim_scope_sql($u), [$id]) : null; }
function claims_of_job(int $jobId): array { return all(CLAIM_SQL . "c.job_id = ? ORDER BY c.id DESC", [$jobId]); }

/** $f: 'out' = still at the company (oldest first), 'back', an outcome, 'all'. */
function claims_list(array $u, string $f = 'out', string $q = '', int $supplier = 0, int $limit = 300): array
{
    $w = [claim_scope_sql($u)]; $p = [];
    if (isset(CLAIM_OUTCOMES[$f])) { $w[] = 'c.outcome = ?'; $p[] = $f; }
    elseif ($f === 'back') $w[] = 'c.back_on IS NOT NULL';
    elseif ($f !== 'all' && trim($q) === '') $w[] = 'c.back_on IS NULL';
    if ($supplier) { $w[] = 'c.supplier_id = ?'; $p[] = $supplier; }
    if (($q = trim(mb_substr($q, 0, 60))) !== '') {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $w[] = '(c.product LIKE ? OR c.serial_out LIKE ? OR c.serial_in LIKE ? OR c.company LIKE ? OR c.ref_no LIKE ? OR c.claim_no LIKE ? OR j.cust_name LIKE ? OR j.job_no LIKE ?)';
        array_push($p, ...array_fill(0, 8, $like));
    }
    return all(CLAIM_SQL . implode(' AND ', $w) . ' ORDER BY ' . ($f === 'out' ? 'c.sent_on, c.id' : 'c.id DESC') . ' LIMIT ' . (int) $limit, $p);
}

/** ['out' => n, 'late' => n, 'back' => n, outcome => n …] */
function claims_counts(array $u): array
{
    $r = ['out' => 0, 'late' => 0, 'back' => 0] + array_fill_keys(array_keys(CLAIM_OUTCOMES), 0);
    foreach (all("SELECT c.outcome, COUNT(*) n, SUM(c.back_on IS NULL AND c.sent_on < CURDATE() - INTERVAL " . CLAIM_LATE_DAYS . " DAY) late FROM service_claims c WHERE " . claim_scope_sql($u) . " GROUP BY c.outcome") as $x) {
        if ($x['outcome'] === null) { $r['out'] = (int) $x['n']; $r['late'] = (int) $x['late']; }
        else { $r[$x['outcome']] = (int) $x['n']; $r['back'] += (int) $x['n']; }
    }
    return $r;
}

/**
 * A unit goes to the company. $in: product, item_id, serial, supplier_id or company, ref_no, courier, sent_on, note, uuid. With $job the
 * product and number are the job's, and its status becomes "Sent to the company". Returns the id. Throws a readable message.
 */
function claim_send(array $in, ?array $job, array $u): int
{
    if (!service_ready()) throw new RuntimeException('It needs the database update (V075).');
    $uuid = preg_match('/^[A-Za-z0-9-]{8,40}$/', (string) ($in['uuid'] ?? '')) ? (string) $in['uuid'] : null;
    if ($uuid && ($id = (int) scalar("SELECT id FROM service_claims WHERE client_uuid = ?", [$uuid]))) return $id;   // sent twice
    $bad = [];
    $text = function (string $k, string $label, int $max, bool $must = false) use ($in, &$bad) { [$v, $e] = v_text($in[$k] ?? '', $label, $max, $must); if ($e) $bad[] = $e; return $v; };
    if ($job) { $item = (int) $job['item_id']; $product = service_device($job); $typed = trim((string) ($in['serial'] ?? '')) ?: (string) $job['imei']; }
    else {
        $item = (int) ($in['item_id'] ?? 0); $typed = (string) ($in['serial'] ?? '');
        if ($item && (!item_allowed($item) || !scalar("SELECT 1 FROM items WHERE id = ?", [$item]))) $item = 0;
        $product = $item ? (string) scalar("SELECT name FROM items WHERE id = ?", [$item]) : $text('product', 'Product', 180, true);
    }
    $sn = serials_parse($typed);
    if (count($sn) > 1) $bad[] = 'Enter one serial number. Send each unit on its own.';
    $serial = $sn[0] ?? null;
    $sup = (int) ($in['supplier_id'] ?? 0);
    if ($sup && !(party_allowed('supplier', $sup) && ($company = scalar("SELECT name FROM suppliers WHERE id = ?", [$sup])))) $bad[] = 'Supplier not found.';
    if (!$sup) { $company = $text('company', 'Company or distributor', 150); if (!$company && !$bad) $bad[] = 'Choose the supplier, or type the company it goes to.'; }
    [$on, $e] = v_date($in['sent_on'] ?? '', 'Sent on', false, 5); if ($e) $bad[] = $e;
    $row = ['ref_no' => $text('ref_no', 'Complaint number', 80), 'courier' => $text('courier', 'Sent by', 150), 'note_out' => $text('note', 'Private note', 500)];
    if ($bad) throw new RuntimeException(implode(' ', array_slice($bad, 0, 3)));
    if (!$item && ($x = warranty_unit_of($serial, null))) $item = $x['item_id'];   // the register knows the number
    $row += ['job_id' => $job['id'] ?? null, 'item_id' => $item ?: null, 'product' => mb_substr((string) $product, 0, 180), 'serial_out' => $serial, 'supplier_id' => $sup ?: null, 'company' => $company, 'sent_on' => $on ?: today(),
             'client_uuid' => $uuid, 'created_by' => (int) $u['id']];
    for ($try = 1; ; $try++) {
        $row['claim_no'] = next_doc_no('service_claims', 'claim_no', 'CLM');
        try {
            return in_tx(function () use ($row, $job, $u) {
                if ($job) {
                    $j = one("SELECT status FROM service_jobs WHERE id = ? FOR UPDATE", [$job['id']]);
                    if (!in_array($j['status'], ['received', 'repairing', 'waiting', 'back'], true)) throw new RuntimeException('This job is "' . service_status($j['status'], $job['kind'])[0] . '" now. Look at it again.');
                    if ($n = one("SELECT claim_no FROM service_claims WHERE job_id = ? AND back_on IS NULL", [$job['id']])) throw new RuntimeException('It is already at the company (' . $n['claim_no'] . ').');
                }
                $inv = $job['invoice_id'] ?? null; $was = null;
                if ($row['item_id'] && $row['serial_out']) {
                    $s = one("SELECT id, status, invoice_id FROM item_serials WHERE item_id = ? AND serial = ? FOR UPDATE", [$row['item_id'], $row['serial_out']]);
                    if ($n = one("SELECT claim_no FROM service_claims WHERE item_id = ? AND serial_out = ? AND back_on IS NULL", [$row['item_id'], $row['serial_out']])) throw new RuntimeException($row['serial_out'] . ' is already at the company (' . $n['claim_no'] . ').');
                    if ($s && $s['status'] === 'returned') throw new RuntimeException($row['serial_out'] . ' is not in the shop: ' . serials_unit_info(['item_id' => $row['item_id'], 'serial' => $row['serial_out'], 'status' => 'returned', 'purchase_id' => null, 'match' => 'exact'])['text'] . '.');
                    if ($s) { $was = $s['status']; $inv = $s['invoice_id'] ?: $inv; }
                    if ($was === 'in_stock') q("UPDATE item_serials SET status = 'returned' WHERE id = ?", [$s['id']]);   // not to be sold while it is away
                }
                $id = (int) insert('service_claims', $row + ['prev_status' => $was, 'invoice_id' => $inv ?: null]);
                if ($job) claim_job_step((int) $job['id'], 'sent', null, (int) $u['id']);
                return $id;
            });
        } catch (PDOException $e) {
            if ($uuid && ($id = (int) scalar("SELECT id FROM service_claims WHERE client_uuid = ?", [$uuid]))) return $id;
            if (($e->errorInfo[1] ?? 0) !== 1062 || $try >= 6) throw $e;
        }
    }
}

function claim_job_step(int $jobId, string $status, ?string $note, ?int $userId): void
{
    update('service_jobs', ['status' => $status], 'id = :id', ['id' => $jobId]);
    insert('service_job_events', ['job_id' => $jobId, 'status' => $status, 'note' => $note, 'created_by' => $userId]);
}

/** It came back. $in: outcome, serial_in (the new unit's number), amount, back_on, note. Throws a readable message. */
function claim_back(int $id, array $in, array $u): void
{
    $bad = []; $o = (string) ($in['outcome'] ?? '');
    if (!isset(CLAIM_OUTCOMES[$o])) throw new RuntimeException('Choose what came back.');
    [$note, $e] = v_text($in['note'] ?? '', 'Private note', 500); if ($e) $bad[] = $e;
    [$on, $e] = v_date($in['back_on'] ?? '', 'Came back on', false, 5); if ($e) $bad[] = $e;
    [$amt, $e] = v_amount($in['amount'] ?? '', 'Amount'); if ($e) $bad[] = $e;
    $on = $on ?: today();
    $new = $o === 'replaced' ? serials_parse((string) ($in['serial_in'] ?? '')) : [];
    if (count($new) > 1) $bad[] = 'Enter one new serial number.';
    elseif ($new && serials_imei() && preg_match('/^\d{15}$/', $new[0]) && !imei_ok($new[0])) $bad[] = 'This IMEI is not right. Check the 15 digits.';
    if ($bad) throw new RuntimeException(implode(' ', $bad));
    in_tx(function () use ($id, $o, $note, $on, $amt, $new, $u) {
        $c = one("SELECT * FROM service_claims WHERE id = ? FOR UPDATE", [$id]);
        if (!$c) throw new RuntimeException('This entry was not found.');
        if ($c['back_on']) throw new RuntimeException('It is already marked as back.');
        if ($on < $c['sent_on']) throw new RuntimeException('It was sent on ' . date('d-m-Y', strtotime($c['sent_on'])) . ', so it cannot come back before that.');
        $in = $new[0] ?? null;
        if ($o === 'replaced' && $in === null && $c['serial_out'] !== null) throw new RuntimeException('Enter the serial number of the new one.');
        if ($in !== null && $c['serial_out'] !== null && mb_strtoupper($in) === mb_strtoupper($c['serial_out'])) throw new RuntimeException('The new one has the same number as the old one. If it is the same unit, choose "Repaired".');
        update('service_claims', ['outcome' => $o, 'serial_in' => $in, 'amount' => $amt > 0 ? $amt : null, 'back_on' => $on, 'note_back' => $note, 'closed_by' => (int) $u['id']], 'id = :id', ['id' => $id]);
        $s = $c['item_id'] && $c['serial_out'] !== null ? one("SELECT * FROM item_serials WHERE item_id = ? AND serial = ? FOR UPDATE", [$c['item_id'], $c['serial_out']]) : null;
        if ($o === 'replaced' && $in !== null && $c['item_id']) {
            if ($x = one("SELECT status FROM item_serials WHERE item_id = ? AND serial = ?", [$c['item_id'], $in])) throw new RuntimeException("$in is already on this product (" . ['in_stock' => 'in stock', 'sold' => 'sold', 'returned' => 'returned'][$x['status']] . '). Check the number.');
            $sold = $s ? $s['status'] === 'sold' : (bool) $c['invoice_id'] || $c['job_id'];   // the customer's unit, or the shop's own
            insert('item_serials', ['item_id' => $c['item_id'], 'serial' => $in, 'status' => $sold ? 'sold' : 'in_stock', 'invoice_id' => $sold ? ($s['invoice_id'] ?? $c['invoice_id']) : null, 'sold_on' => $sold ? ($s['sold_on'] ?? null) : null,
                'warranty_until' => $sold ? ($s['warranty_until'] ?? ($c['job_id'] ? scalar("SELECT warranty_until FROM service_jobs WHERE id = ?", [$c['job_id']]) : null)) : null, 'claim_id' => $id]);
            if ($s) q("UPDATE item_serials SET status = 'returned', invoice_id = NULL WHERE id = ?", [$s['id']]);
        } elseif ($s && $c['prev_status'] === 'in_stock' && $s['status'] === 'returned' && $o !== 'credit') q("UPDATE item_serials SET status = 'in_stock' WHERE id = ?", [$s['id']]);   // on the shelf again
        if ($c['job_id'] && scalar("SELECT status FROM service_jobs WHERE id = ?", [$c['job_id']]) === 'sent')
            claim_job_step((int) $c['job_id'], 'back', $o === 'replaced' ? ($in !== null ? CLAIM_OUTCOMES[$o][3] . $in : 'The company gave a new one.') : CLAIM_OUTCOMES[$o][3], (int) $u['id']);
    });
}

/** The last step was a mistake: "back" becomes "at the company" again, or a unit never sent is taken off the list ($off). */
function claim_undo(int $id, bool $off, array $u): void
{
    in_tx(function () use ($id, $off) {
        $c = one("SELECT * FROM service_claims WHERE id = ? FOR UPDATE", [$id]);
        if (!$c) throw new RuntimeException('This entry was not found.');
        $s = $c['item_id'] && $c['serial_out'] !== null ? one("SELECT * FROM item_serials WHERE item_id = ? AND serial = ? FOR UPDATE", [$c['item_id'], $c['serial_out']]) : null;
        $step = function (string $of) use ($c) {   // the job goes back to the status before this step, if nothing was done since
            if (!$c['job_id'] || scalar("SELECT status FROM service_jobs WHERE id = ?", [$c['job_id']]) !== $of) return;
            q("DELETE FROM service_job_events WHERE job_id = ? AND status = ? ORDER BY id DESC LIMIT 1", [$c['job_id'], $of]);
            update('service_jobs', ['status' => (string) scalar("SELECT status FROM service_job_events WHERE job_id = ? ORDER BY id DESC LIMIT 1", [$c['job_id']]) ?: 'received'], 'id = :id', ['id' => $c['job_id']]);
        };
        if ($off) {
            if ($c['back_on']) throw new RuntimeException('It came back already, so it stays on the list.');
            if ($s && $c['prev_status'] === 'in_stock' && $s['status'] === 'returned') q("UPDATE item_serials SET status = 'in_stock' WHERE id = ?", [$s['id']]);
            q("DELETE FROM service_claims WHERE id = ?", [$id]);
            $step('sent');
            return;
        }
        if (!$c['back_on']) throw new RuntimeException('It is still at the company.');
        if (one("SELECT 1 FROM service_claims WHERE id > ? AND item_id = ? AND serial_out IN (?, ?)", [$id, $c['item_id'], (string) $c['serial_out'], (string) $c['serial_in']])) throw new RuntimeException('This unit was sent again later, so it can no longer be changed.');
        if ($c['outcome'] === 'replaced' && $c['item_id'] && $c['serial_in'] !== null) {
            $n = one("SELECT * FROM item_serials WHERE item_id = ? AND serial = ? FOR UPDATE", [$c['item_id'], $c['serial_in']]);
            if ($n && ((int) $n['claim_id'] !== $id || ($c['prev_status'] === 'in_stock' && $n['status'] !== 'in_stock'))) throw new RuntimeException($c['serial_in'] . ' was sold or moved in the meantime, so this can no longer be changed.');
            if ($n) q("DELETE FROM item_serials WHERE id = ?", [$n['id']]);
            // a bill changed or cancelled since then: the old unit stands where the new one stood
            if ($s && $c['prev_status'] === 'sold') q("UPDATE item_serials SET status = ?, invoice_id = ?, sold_on = ? WHERE id = ?", [$n['status'] ?? 'sold', $n ? $n['invoice_id'] : $c['invoice_id'], $n ? $n['sold_on'] : $s['sold_on'], $s['id']]);
        } elseif ($s && $c['prev_status'] === 'in_stock') {
            if ($s['status'] === 'sold') throw new RuntimeException($c['serial_out'] . ' was sold in the meantime, so this can no longer be changed.');
            q("UPDATE item_serials SET status = 'returned' WHERE id = ?", [$s['id']]);
        }
        update('service_claims', ['outcome' => null, 'serial_in' => null, 'amount' => null, 'back_on' => null, 'note_back' => null, 'closed_by' => null], 'id = :id', ['id' => $id]);
        $step('back');
    });
}

/** May this login know where the shop buys? Others type the name of the company. */
function claim_sees_suppliers(): bool { return can('suppliers.view') || can('purchases.view'); }

/** Suppliers this login may send to: [[id, name] …]. */
function claim_suppliers(): array
{
    return claim_sees_suppliers() ? all("SELECT id, name FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY name") : [];
}
