<?php
/**
 * Barcode labels for customers and suppliers (mobile phone shops: IMEI numbers on) and for what is in for service or warranty, beside the
 * product labels of includes/barcode.php. The codes are read by the app's Scan and by the search on the website:
 *   CUS-0012  customer 12      SUP-0007  supplier 7      K7MQ2XRD  a service job (its tracking code)
 */
require_once __DIR__ . '/service_jobs.php';
require_once __DIR__ . '/barcode.php';

const LABEL_KINDS = ['customer' => 'Customer', 'supplier' => 'Supplier', 'job' => 'Service / warranty'];

function party_label_code(string $kind, int $id): string { return ($kind === 'supplier' ? 'SUP-' : 'CUS-') . str_pad((string) $id, 4, '0', STR_PAD_LEFT); }

/** May this login print it? */
function party_label_can(string $kind): bool { return match ($kind) { 'customer' => serials_imei() && can('customers.view'), 'supplier' => serials_imei() && can('suppliers.view'), 'job' => service_on() && can('service.view'), default => false }; }

/**
 * One label: ['kind', 'id', 'code', 'name' => the big line, 'sub' => [[key, words, value]], 'back' => page of the website] or null.
 * The parts of 'sub' are switches: each can be left out of the print.
 */
function party_label(string $kind, int $id, array $u): ?array
{
    if (!party_label_can($kind)) return null;
    if ($kind === 'job') {
        $j = service_job($id, $u);
        return $j ? ['kind' => $kind, 'id' => $id, 'code' => $j['track_code'], 'name' => $j['cust_name'], 'back' => 'admin/service/view.php?id=' . $id,
            'sub' => array_values(array_filter([['device', service_w('thing', $j['kind']), service_device($j)], ['serial', 'Serial number', $j['kind'] === 'warranty' ? (string) $j['imei'] : ''], ['need', service_w('need', $j['kind']), $j['service_need']], ['phone', 'Phone number', (string) $j['cust_phone']],
                ['date', 'Date', date('d-M-Y', strtotime($j['received_at'] ?: $j['created_at']))]], fn($x) => $x[2] !== ''))] : null;
    }
    $t = $kind === 'customer' ? 'customers' : 'suppliers';
    $r = party_allowed($kind, $id) ? one("SELECT id, name, phone, address FROM $t WHERE id = ?", [$id]) : null;
    return $r ? ['kind' => $kind, 'id' => $id, 'code' => party_label_code($kind, $id), 'name' => $r['name'], 'back' => "admin/$t/view.php?id=$id",
        'sub' => array_values(array_filter([['phone', 'Phone number', (string) $r['phone']], ['address', 'Address', trim(preg_replace('/\s+/', ' ', (string) $r['address']))]], fn($x) => $x[2] !== ''))] : null;
}

/** What a scanned label is: ['kind' => customer | supplier | job, 'id'] or null (then it is a product or a serial number). */
function party_label_find(string $code, array $u): ?array
{
    if (!serials_imei() && !service_on()) return null;
    $code = strtoupper(trim($code));
    if (preg_match('/^(CUS|SUP)-?0*([1-9]\d{0,9})$/', $code, $m)) {
        $k = $m[1] === 'CUS' ? 'customer' : 'supplier';
        return party_label_can($k) && party_allowed($k, (int) $m[2]) && scalar("SELECT id FROM {$k}s WHERE id = ?", [(int) $m[2]]) ? ['kind' => $k, 'id' => (int) $m[2]] : null;
    }
    // the tracking code: 8 characters, as printed or typed with the dash; or the link from the customer's email
    if (preg_match('~track-(?:service|warranty)(?:\.php)?\?code=([A-Z0-9-]+)~i', $code, $m)) $code = $m[1];
    if (!party_label_can('job') || !preg_match('/^[A-Z0-9]{4}-?[A-Z0-9]{4}$/', $code) || ($c = service_code_norm($code)) === '') return null;
    $id = (int) scalar("SELECT id FROM service_jobs WHERE track_code = ? AND " . service_scope_sql($u), [$c]);
    return $id ? ['kind' => 'job', 'id' => $id] : null;
}

/** The sheet to print. $parts = the keys of 'sub' to show; $o as label_sheet_html(). */
function party_label_sheet(array $L, int $n, array $parts, array $o): string
{
    $sub = array_column(array_filter($L['sub'], fn($s) => in_array($s[0], $parts, true)), 2);
    $row = ['id' => 1, 'name' => $L['name'], 'part_number' => '', 'brand' => implode(' · ', $sub), 'category' => '', 'barcode' => $L['code'], 'mrp' => 0, 'sale_price' => 0, 'gst_rate' => 0, 'price_includes_gst' => 0];
    return label_sheet_html([$row], [1 => max(1, min(LABELS_EACH_MAX, $n))], ['brand' => true, 'cat' => false, 'mrp' => false] + $o);
}
