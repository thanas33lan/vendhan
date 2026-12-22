<?php
/**
 * The supplier panel on the purchase pages (New Purchase, purchase from a bill photo):
 * everything about the chosen supplier in one place — trade name, legal name, GSTIN, state, address, phones,
 * what we owe, the last purchase, CGST + SGST or IGST — and a quick add / edit that saves the supplier
 * without leaving the purchase (admin/api/supplier_card.php, assets/js/supplier-card.js).
 */
require_once __DIR__ . '/invoice_pdf.php';   // GST_STATES

/** Our own state code (Settings → company state code, else the first two digits of our GSTIN). */
function supplier_card_own_state(): string
{
    $sc = trim((string) setting('company_state_code', ''));
    if ($sc === '') { $g = norm_key_gstin((string) setting('company_gstin', '')); if (ctype_digit(substr($g, 0, 2))) $sc = substr($g, 0, 2); }
    return $sc === '' ? '' : str_pad($sc, 2, '0', STR_PAD_LEFT);
}

/** Everything the panel shows about one supplier, or null when it does not exist. */
function supplier_card_info(int $id): ?array
{
    $s = one("SELECT * FROM suppliers WHERE id = ?", [$id]);
    if (!$s) return null;
    $gstin = norm_key_gstin((string) $s['gstin']);
    $sc = trim((string) $s['state_code']);
    if ($sc === '' && ctype_digit(substr($gstin, 0, 2))) $sc = substr($gstin, 0, 2);
    $sc = $sc === '' ? '' : str_pad($sc, 2, '0', STR_PAD_LEFT);
    $own = supplier_card_own_state();
    $last = one("SELECT id, bill_no, bill_date, total FROM purchases WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC LIMIT 1", [$id]);
    $count = (int) scalar("SELECT COUNT(*) FROM purchases WHERE supplier_id = ?", [$id]);
    $tax = ($sc === '' || $own === '') ? '' : ($sc === $own ? 'intra' : 'inter');   // CGST + SGST / IGST
    return [
        'id' => (int) $s['id'],
        'name' => (string) $s['name'],
        'legal_name' => (string) ($s['legal_name'] ?? ''),
        'gstin' => $gstin,
        'gstin_ok' => $gstin !== '' && function_exists('gstin_valid') ? gstin_valid($gstin) : ($gstin !== ''),
        'state_code' => $sc,
        'state' => GST_STATES[$sc] ?? '',
        'address' => (string) $s['address'],
        'phone' => (string) $s['phone'],
        'phone2' => (string) ($s['phone2'] ?? ''),
        'active' => (int) $s['active'],
        'balance' => supplier_balance($id),
        'purchases' => $count,
        'last' => $last ? ['id' => (int) $last['id'], 'bill_no' => (string) $last['bill_no'], 'date' => date('d-M-Y', strtotime($last['bill_date'])),
            'total' => (float) $last['total'], 'url' => url('admin/purchases/view.php?id=' . $last['id'])] : null,
        'tax' => $tax,
        'own_state' => GST_STATES[$own] ?? '',
        'urls' => ['ledger' => url('admin/suppliers/view.php?id=' . $id), 'edit' => url('admin/suppliers/edit.php?id=' . $id)],
    ];
}

/** Purchases of this supplier with the same bill number (another entry of the same bill?). */
function supplier_card_same_bill(int $supplierId, string $billNo): array
{
    $b = strtoupper(preg_replace('/\s+/', '', $billNo));
    if ($supplierId <= 0 || $b === '') return [];
    return array_map(fn($r) => ['id' => (int) $r['id'], 'bill_no' => (string) $r['bill_no'], 'date' => date('d-M-Y', strtotime($r['bill_date'])),
        'total' => (float) $r['total'], 'url' => url('admin/purchases/view.php?id=' . $r['id'])],
        all("SELECT id, bill_no, bill_date, total FROM purchases WHERE supplier_id = ? AND UPPER(REPLACE(bill_no, ' ', '')) = ? ORDER BY id DESC LIMIT 5", [$supplierId, $b]));
}

/**
 * Add a supplier ($id = 0) or change the details the panel edits (name, legal name, GSTIN, state, address, phones).
 * Other fields (opening balance, old-record photos, logins) are left as they are.
 * Returns [supplier id, null] or [0, error message].
 */
function supplier_quick_save(array $in, int $id = 0): array
{
    $data = [
        'name'    => mb_substr(trim((string) ($in['name'] ?? '')), 0, 150),
        'gstin'   => norm_key_gstin((string) ($in['gstin'] ?? '')) ?: null,
        'state_code' => substr(preg_replace('/\D/', '', (string) ($in['state_code'] ?? '')), 0, 2) ?: null,
        'address' => mb_substr(trim((string) ($in['address'] ?? '')), 0, 400) ?: null,
        'phone'   => mb_substr(trim((string) ($in['phone'] ?? '')), 0, 20) ?: null,
    ];
    if (supplier_phone2_ready()) $data['phone2'] = mb_substr(trim((string) ($in['phone2'] ?? '')), 0, 20) ?: null;
    if (supplier_legal_ready()) $data['legal_name'] = mb_substr(trim((string) ($in['legal_name'] ?? '')), 0, 200) ?: null;
    if ($data['name'] === '') return [0, 'Enter the trade name.'];
    foreach (['phone' => 'Phone', 'phone2' => 'Second phone'] as $k => $label) {   // same checks as the supplier form (includes/validate.php)
        if (!array_key_exists($k, $data)) continue;
        [$data[$k], $why] = v_phone($data[$k], $label);
        if ($why) return [0, $why];
    }
    if ($data['gstin']) {
        if ($why = v_gstin($data['gstin'])[1]) return [0, $why];
        if ($data['state_code'] && ($why = v_state($data['state_code'], $data['gstin'])[1])) return [0, $why];
        $own = norm_key_gstin((string) setting('company_gstin', ''));
        if ($own !== '' && $data['gstin'] === $own) return [0, 'GSTIN ' . $data['gstin'] . ' is your own shop\'s GSTIN, not the supplier\'s.'];
        $dup = one("SELECT id, name FROM suppliers WHERE REPLACE(UPPER(gstin), ' ', '') = ? AND id <> ? AND active = 1 LIMIT 1", [$data['gstin'], $id]);
        if ($dup) return [0, 'GSTIN ' . $data['gstin'] . ' is already saved as ' . $dup['name'] . ' — choose that supplier.'];
        if (!$data['state_code']) $data['state_code'] = substr($data['gstin'], 0, 2);
    } elseif ($data['state_code'] && ($why = v_state($data['state_code'])[1])) return [0, $why];
    if ($id) {
        update('suppliers', $data, 'id = :id', ['id' => $id]);
        return [$id, null];
    }
    $data['opening_balance'] = 0;
    $data['active'] = 1;
    $id = insert('suppliers', $data);
    party_map_new('supplier', $id);
    return [$id, null];
}
