<?php
/**
 * GST returns from the month's data — GSTR-1 (outward supplies) and GSTR-3B (summary + tax payable).
 *
 * GSTR-1 sections (same split as the GST portal / offline tool):
 *   b2b    bills to customers with a GSTIN, one row per bill per GST rate
 *   b2cl   other-state bills to customers without a GSTIN, bill value above B2CL_LIMIT
 *   b2cs   every other bill without a GSTIN (incl. DIRECT CUSTOMERS day bills), totalled by place of supply + rate,
 *          less the credit notes of such bills
 *   cdnr   credit notes (sales returns) to customers with a GSTIN
 *   cdnur  credit notes of B2CL bills
 *   hsn    HSN-wise summary, B2B and B2C separately, net of credit notes
 *   docs   bill and credit note number ranges
 * Bills come from gst_sales_register() (so late bills sit in the month they are reported in); credit notes by their
 * own date. Taxable value and GST per rate are scaled per bill so they add up to the bill's own figures (a bill's
 * extra discount is spread over its lines). Downloads: CSV files in the offline tool's column layout, in one ZIP.
 *
 * GSTR-3B: 3.1(a) taxable outward supplies, 3.1(c) nil-rated, 3.2 inter-state B2C by state, 4 input tax credit
 * (purchases less purchase returns) and what is left to pay in cash after using the credit (IGST first, rule 88A).
 */
require_once __DIR__ . '/gst_report.php';
require_once __DIR__ . '/credit_notes.php';
require_once __DIR__ . '/invoice_pdf.php';   // GST_STATES

const B2CL_LIMIT = 100000;   // B2C large: other-state bill above ₹1 lakh

/** "33-Tamil Nadu" as the offline tool wants the place of supply. */
function gstr_pos(string $code): string
{
    $code = str_pad(substr(preg_replace('/\D/', '', $code), 0, 2), 2, '0', STR_PAD_LEFT);
    return $code . '-' . (GST_STATES[$code] ?? '');
}

/** 05-Nov-26 (offline tool date format). */
function gstr_date(string $d): string { return date('d-M-y', strtotime($d)); }

/** UQC as the offline tool lists it: "NOS-NUMBERS". */
const GSTR_UQC_NAMES = ['NOS' => 'NUMBERS', 'PCS' => 'PIECES', 'KGS' => 'KILOGRAMS', 'GMS' => 'GRAMMES', 'LTR' => 'LITRES', 'MLT' => 'MILILITRE',
    'PAC' => 'PACKS', 'BOX' => 'BOX', 'SET' => 'SETS', 'PRS' => 'PAIRS', 'MTR' => 'METERS', 'BAG' => 'BAGS', 'BTL' => 'BOTTLES', 'DOZ' => 'DOZENS',
    'ROL' => 'ROLLS', 'TIN' => 'TINS', 'CAN' => 'CANS', 'TON' => 'TONNES', 'QTL' => 'QUINTAL', 'OTH' => 'OTHERS'];

/** Unit → GST unit quantity code (UQC). */
function gstr_uqc(?string $unit): string
{
    $u = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $unit));
    return ['NOS' => 'NOS', 'NO' => 'NOS', 'PCS' => 'PCS', 'PC' => 'PCS', 'KG' => 'KGS', 'KGS' => 'KGS', 'GM' => 'GMS', 'GMS' => 'GMS', 'G' => 'GMS',
            'LTR' => 'LTR', 'L' => 'LTR', 'LITRE' => 'LTR', 'ML' => 'MLT', 'PKT' => 'PAC', 'PACK' => 'PAC', 'BOX' => 'BOX', 'SET' => 'SET',
            'PAIR' => 'PRS', 'PRS' => 'PRS', 'MTR' => 'MTR', 'M' => 'MTR', 'BAG' => 'BAG', 'BTL' => 'BTL', 'BOTTLE' => 'BTL', 'DOZ' => 'DOZ',
            'ROLL' => 'ROL', 'TIN' => 'TIN', 'CAN' => 'CAN', 'TON' => 'TON', 'QTL' => 'QTL'][$u] ?? 'OTH';
}

/**
 * Per-rate split of bills: [invoice_id => [rate => [taxable, cgst, sgst, igst]]], each bill's lines scaled to its own
 * taxable value and GST (the bill's extra discount lowers every line in proportion).
 */
function gstr_bill_rates(array $invoiceIds): array
{
    $invoiceIds = array_values(array_unique(array_map('intval', $invoiceIds)));
    if (!$invoiceIds) return [];
    $in = implode(',', $invoiceIds);
    $head = array_column(all("SELECT id, taxable_value, cgst, sgst, igst FROM invoices WHERE id IN ($in)"), null, 'id');
    $out = [];
    $sum = [];
    foreach (all("SELECT invoice_id, gst_rate, SUM(taxable_amount) t, SUM(cgst) c, SUM(sgst) s, SUM(igst) i FROM invoice_items
                  WHERE invoice_id IN ($in) GROUP BY invoice_id, gst_rate") as $l) {
        $out[(int) $l['invoice_id']][(string) (float) $l['gst_rate']] = ['taxable' => (float) $l['t'], 'cgst' => (float) $l['c'], 'sgst' => (float) $l['s'], 'igst' => (float) $l['i']];
        foreach (['taxable' => 't', 'cgst' => 'c', 'sgst' => 's', 'igst' => 'i'] as $k => $c) $sum[(int) $l['invoice_id']][$k] = ($sum[(int) $l['invoice_id']][$k] ?? 0) + (float) $l[$c];
    }
    foreach ($out as $id => &$rates) {
        $h = $head[$id] ?? null;
        if (!$h) continue;
        $map = ['taxable' => 'taxable_value', 'cgst' => 'cgst', 'sgst' => 'sgst', 'igst' => 'igst'];
        foreach ($map as $k => $col) {
            $s = $sum[$id][$k] ?? 0;
            $f = $s > 0 ? (float) $h[$col] / $s : 0;
            foreach ($rates as &$r) $r[$k] = round($r[$k] * $f, 2);
            unset($r);
        }
    }
    unset($rates);
    return $out;
}

/** Credit notes (GST, sales returns) dated in the period, with the customer's GSTIN and the original bill. */
function gstr_credit_notes(string $from, string $to): array
{
    if (!credit_notes_ready()) return [];
    $home = gst_company_state();
    $rows = [];
    foreach (all("SELECT cn.*, c.gstin, c.legal_name, c.state_code, i.invoice_no, i.invoice_date, i.total AS inv_total, i.is_interstate AS inv_inter
                  FROM credit_notes cn LEFT JOIN customers c ON c.id = cn.customer_id LEFT JOIN invoices i ON i.id = cn.invoice_id
                  WHERE cn.note_type = 'gst' AND cn.note_date BETWEEN ? AND ? ORDER BY cn.note_date, cn.id", [$from, $to]) as $n) {
        $gstin = strtoupper(trim((string) $n['gstin']));
        $pos = substr($gstin, 0, 2) ?: ($n['state_code'] ?: $home);
        $rates = [];
        foreach (all("SELECT gst_rate, SUM(taxable_amount) t, SUM(cgst) c, SUM(sgst) s, SUM(igst) i FROM credit_note_items WHERE credit_note_id = ? GROUP BY gst_rate", [$n['id']]) as $l)
            $rates[(string) (float) $l['gst_rate']] = ['taxable' => (float) $l['t'], 'cgst' => (float) $l['c'], 'sgst' => (float) $l['s'], 'igst' => (float) $l['i']];
        $b2cl = $gstin === '' && $n['invoice_id'] && (int) $n['inv_inter'] && (float) $n['inv_total'] > B2CL_LIMIT;
        $rows[] = ['id' => (int) $n['id'], 'note_no' => $n['note_no'], 'date' => $n['note_date'], 'name' => $n['legal_name'] ?: $n['customer_name'],
                   'gstin' => $gstin, 'pos' => $pos, 'value' => (float) $n['total'], 'taxable' => (float) $n['taxable_value'],
                   'cgst' => (float) $n['cgst'], 'sgst' => (float) $n['sgst'], 'igst' => (float) $n['igst'], 'rates' => $rates,
                   'section' => $gstin !== '' ? 'cdnr' : ($b2cl ? 'cdnur' : 'b2cs'),
                   'invoice_no' => $n['invoice_no'], 'invoice_date' => $n['invoice_date']];
    }
    return $rows;
}

/** Purchase returns (debit notes to suppliers) dated in the period, GST split by the supplier's state. */
function gstr_debit_notes(string $from, string $to): array
{
    $home = gst_company_state();
    $rows = [];
    foreach (all("SELECT r.*, s.name, s.gstin, s.state_code FROM purchase_returns r JOIN suppliers s ON s.id = r.supplier_id
                  WHERE r.return_date BETWEEN ? AND ? ORDER BY r.return_date, r.id", [$from, $to]) as $r) {
        $gstin = strtoupper(trim((string) $r['gstin']));
        $state = substr($gstin, 0, 2) ?: (string) $r['state_code'];
        $inter = $home !== '' && $state !== '' && $state !== $home;
        $g = (float) $r['gst_amount']; $c = $inter ? 0.0 : round($g / 2, 2);
        $rows[] = ['id' => (int) $r['id'], 'no' => $r['return_no'], 'date' => $r['return_date'], 'name' => $r['name'], 'gstin' => $gstin,
                   'value' => (float) $r['total'], 'taxable' => (float) $r['subtotal'],
                   'cgst' => $c, 'sgst' => $inter ? 0.0 : round($g - $c, 2), 'igst' => $inter ? $g : 0.0];
    }
    return $rows;
}

/** Everything GSTR-1 needs for a month ($M from gst_month()). */
function gstr1_data(array $M): array
{
    $home = gst_company_state();
    $reg = gst_sales_register($M['from'], $M['to']);
    $billIds = [];
    $dayReceipts = [];
    foreach ($reg as $r) {
        if ($r['kind'] === 'invoice') $billIds[] = $r['id'];
        else foreach (all("SELECT id FROM invoices WHERE day_bill_id = ?", [$r['id']]) as $v) { $billIds[] = (int) $v['id']; $dayReceipts[$r['id']][] = (int) $v['id']; }
    }
    $rates = gstr_bill_rates($billIds);
    $b2b = $b2cl = $b2cs = [];
    $addB2cs = function (string $pos, string $rate, array $v, int $sign = 1) use (&$b2cs) {
        $k = $pos . '|' . $rate;
        $b2cs[$k] ??= ['pos' => $pos, 'rate' => (float) $rate, 'taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0];
        foreach (['taxable', 'cgst', 'sgst', 'igst'] as $f) $b2cs[$k][$f] = round($b2cs[$k][$f] + $sign * $v[$f], 2);
    };
    foreach ($reg as $r) {
        if ($r['kind'] === 'day_bill') {
            foreach ($dayReceipts[$r['id']] ?? [] as $vid) foreach ($rates[$vid] ?? [] as $rate => $v) $addB2cs($home, $rate, $v);
            continue;
        }
        $inter = $r['igst'] > 0 || ($r['pos'] !== '' && $r['pos'] !== $home);
        foreach ($rates[$r['id']] ?? [] as $rate => $v) {
            $row = ['invoice_no' => $r['invoice_no'], 'date' => $r['date'], 'value' => $r['value'], 'pos' => $r['pos'], 'rate' => (float) $rate] + $v;
            if ($r['b2b']) $b2b[] = $row + ['gstin' => $r['gstin'], 'name' => $r['legal_name'] ?: $r['name']];
            elseif ($inter && $r['value'] > B2CL_LIMIT) $b2cl[] = $row;
            else $addB2cs($r['pos'] ?: $home, $rate, $v);
        }
    }
    $cn = gstr_credit_notes($M['from'], $M['to']);
    foreach ($cn as $n) if ($n['section'] === 'b2cs') foreach ($n['rates'] as $rate => $v) $addB2cs($n['pos'], $rate, $v, -1);
    ksort($b2cs);

    // HSN summary, B2B / B2C, net of credit notes
    $hsn = ['b2b' => [], 'b2c' => []];
    $b2bIds = array_flip(array_map(fn($r) => $r['id'], array_filter($reg, fn($r) => $r['kind'] === 'invoice' && $r['b2b'])));
    $scale = [];   // per bill: [taxable factor, tax factor] (the bill's extra discount)
    foreach ($rates as $id => $rs) {
        $line = one("SELECT SUM(taxable_amount) t, SUM(cgst + sgst + igst) x FROM invoice_items WHERE invoice_id = ?", [$id]);
        $h = one("SELECT taxable_value t, cgst + sgst + igst x FROM invoices WHERE id = ?", [$id]);
        $scale[$id] = [(float) $line['t'] > 0 ? (float) $h['t'] / (float) $line['t'] : 0, (float) $line['x'] > 0 ? (float) $h['x'] / (float) $line['x'] : 0];
    }
    $addHsn = function (string $side, array $l, float $ft, float $fx, int $sign) use (&$hsn) {
        $code = trim((string) $l['hsn_code']) ?: 'NA';
        $k = $code . '|' . (float) $l['gst_rate'];
        $hsn[$side][$k] ??= ['hsn' => $code, 'desc' => mb_substr((string) $l['description'], 0, 30), 'uqc' => gstr_uqc($l['unit'] ?? null),
                             'rate' => (float) $l['gst_rate'], 'qty' => 0.0, 'value' => 0.0, 'taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
        $H = &$hsn[$side][$k];
        $t = (float) $l['taxable_amount'] * $ft; $c = (float) $l['cgst'] * $fx; $s = (float) $l['sgst'] * $fx; $i = (float) $l['igst'] * $fx;
        $H['qty'] = round($H['qty'] + $sign * (float) $l['qty'], 3);
        $H['taxable'] = round($H['taxable'] + $sign * $t, 2);
        $H['cgst'] = round($H['cgst'] + $sign * $c, 2); $H['sgst'] = round($H['sgst'] + $sign * $s, 2); $H['igst'] = round($H['igst'] + $sign * $i, 2);
        $H['value'] = round($H['taxable'] + $H['cgst'] + $H['sgst'] + $H['igst'], 2);
    };
    if ($billIds) foreach (all("SELECT ii.*, it.unit FROM invoice_items ii LEFT JOIN items it ON it.id = ii.item_id WHERE ii.invoice_id IN (" . implode(',', array_map('intval', $billIds)) . ")") as $l) {
        [$ft, $fx] = $scale[(int) $l['invoice_id']] ?? [1, 1];
        $addHsn(isset($b2bIds[(int) $l['invoice_id']]) ? 'b2b' : 'b2c', $l, $ft, $fx, 1);
    }
    foreach ($cn as $n) foreach (all("SELECT ci.*, it.unit FROM credit_note_items ci LEFT JOIN items it ON it.id = ci.item_id WHERE ci.credit_note_id = ?", [$n['id']]) as $l)
        $addHsn($n['gstin'] !== '' ? 'b2b' : 'b2c', $l, 1, 1, -1);
    foreach ($hsn as &$h) { ksort($h); $h = array_values($h); }
    unset($h);

    // documents issued: bill and credit note number ranges
    $docs = [];
    $nos = array_column(array_filter($reg, fn($r) => !$r['late']), 'invoice_no');
    if ($nos) { usort($nos, fn($a, $b) => gst_no_key($a) <=> gst_no_key($b)); $docs[] = ['nature' => 'Invoices for outward supply', 'from' => $nos[0], 'to' => end($nos), 'total' => count($nos), 'cancelled' => 0]; }
    $late = array_column(array_filter($reg, fn($r) => $r['late']), 'invoice_no');
    if ($late) { usort($late, fn($a, $b) => gst_no_key($a) <=> gst_no_key($b)); $docs[] = ['nature' => 'Invoices for outward supply', 'from' => $late[0], 'to' => end($late), 'total' => count($late), 'cancelled' => 0]; }
    if ($cn) { $cnNos = array_column($cn, 'note_no'); usort($cnNos, fn($a, $b) => gst_no_key($a) <=> gst_no_key($b)); $docs[] = ['nature' => 'Credit Note', 'from' => $cnNos[0], 'to' => end($cnNos), 'total' => count($cnNos), 'cancelled' => 0]; }

    return ['b2b' => $b2b, 'b2cl' => $b2cl, 'b2cs' => array_values($b2cs), 'cdnr' => array_values(array_filter($cn, fn($n) => $n['section'] === 'cdnr')),
            'cdnur' => array_values(array_filter($cn, fn($n) => $n['section'] === 'cdnur')), 'cn' => $cn, 'hsn' => $hsn, 'docs' => $docs,
            'open' => array_values(array_filter($reg, fn($r) => $r['open']))];
}

/** GSTR-3B figures for a month. */
function gstr3b_data(array $M): array
{
    $home = gst_company_state();
    $g1 = gstr1_data($M);
    $z = ['taxable' => 0.0, 'igst' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0];
    $out = $z; $nil = $z; $inter = [];
    $add = function (array &$t, array $v, int $sign = 1) { foreach (['taxable', 'igst', 'cgst', 'sgst'] as $k) $t[$k] = round($t[$k] + $sign * $v[$k], 2); };
    $rows = array_merge($g1['b2b'], $g1['b2cl'], array_map(fn($r) => $r + ['b2cs' => true], $g1['b2cs']));
    foreach ($rows as $r) {
        if ((float) $r['rate'] == 0) { $add($nil, $r); continue; }
        $add($out, $r);
        if (!empty($r['b2cs']) || !isset($r['gstin'])) {   // supplies to unregistered persons in other states (3.2)
            if (($r['pos'] ?? $home) !== $home && $r['igst'] != 0) { $inter[$r['pos']] ??= ['pos' => $r['pos'], 'taxable' => 0.0, 'igst' => 0.0]; $inter[$r['pos']]['taxable'] += $r['taxable']; $inter[$r['pos']]['igst'] += $r['igst']; }
        }
    }
    foreach (array_merge($g1['cdnr'], $g1['cdnur']) as $n) foreach ($n['rates'] as $rate => $v) {   // b2cs notes are already netted
        if ((float) $rate == 0) $add($nil, $v, -1); else $add($out, $v, -1);
    }
    ksort($inter);

    $pur = gst_totals(gst_purchase_register($M['from'], $M['to']));
    $dn = gst_totals(gstr_debit_notes($M['from'], $M['to']));
    $itc = ['igst' => round($pur['igst'] - $dn['igst'], 2), 'cgst' => round($pur['cgst'] - $dn['cgst'], 2), 'sgst' => round($pur['sgst'] - $dn['sgst'], 2)];

    // use the credit: IGST credit first (IGST, then CGST, then SGST); CGST credit → CGST then IGST; SGST credit → SGST then IGST
    $L = ['igst' => max(0, $out['igst']), 'cgst' => max(0, $out['cgst']), 'sgst' => max(0, $out['sgst'])];
    $C = ['igst' => max(0, $itc['igst']), 'cgst' => max(0, $itc['cgst']), 'sgst' => max(0, $itc['sgst'])];
    $used = ['igst' => ['igst' => 0, 'cgst' => 0, 'sgst' => 0], 'cgst' => ['igst' => 0, 'cgst' => 0, 'sgst' => 0], 'sgst' => ['igst' => 0, 'cgst' => 0, 'sgst' => 0]];
    $use = function (string $cr, string $li) use (&$L, &$C, &$used) { $u = round(min($C[$cr], $L[$li]), 2); $C[$cr] -= $u; $L[$li] -= $u; $used[$cr][$li] += $u; };
    $use('igst', 'igst'); $use('igst', 'cgst'); $use('igst', 'sgst');
    $use('cgst', 'cgst'); $use('cgst', 'igst');
    $use('sgst', 'sgst'); $use('sgst', 'igst');
    return ['out' => $out, 'nil' => $nil, 'inter' => array_values($inter), 'purchases' => $pur, 'debit_notes' => $dn, 'itc' => $itc,
            'used' => $used, 'cash' => array_map(fn($v) => round($v, 2), $L), 'carry' => array_map(fn($v) => round($v, 2), $C),
            'credit_notes' => gst_totals($g1['cn']), 'open' => $g1['open']];
}

/** CSV files of GSTR-1 in the offline tool's layout: [filename => [header, rows]]. */
function gstr1_csv_files(array $g): array
{
    $f = [];
    $f['b2b.csv'] = [['GSTIN/UIN of Recipient', 'Receiver Name', 'Invoice Number', 'Invoice date', 'Invoice Value', 'Place Of Supply', 'Reverse Charge',
                      'Applicable % of Tax Rate', 'Invoice Type', 'E-Commerce GSTIN', 'Rate', 'Taxable Value', 'Cess Amount'],
        array_map(fn($r) => [$r['gstin'], $r['name'], $r['invoice_no'], gstr_date($r['date']), $r['value'], gstr_pos($r['pos']), 'N', '', 'Regular B2B', '', $r['rate'], $r['taxable'], 0], $g['b2b'])];
    $f['b2cl.csv'] = [['Invoice Number', 'Invoice date', 'Invoice Value', 'Place Of Supply', 'Applicable % of Tax Rate', 'Rate', 'Taxable Value', 'Cess Amount', 'E-Commerce GSTIN'],
        array_map(fn($r) => [$r['invoice_no'], gstr_date($r['date']), $r['value'], gstr_pos($r['pos']), '', $r['rate'], $r['taxable'], 0, ''], $g['b2cl'])];
    $f['b2cs.csv'] = [['Type', 'Place Of Supply', 'Applicable % of Tax Rate', 'Rate', 'Taxable Value', 'Cess Amount', 'E-Commerce GSTIN'],
        array_map(fn($r) => ['OE', gstr_pos($r['pos']), '', $r['rate'], $r['taxable'], 0, ''], $g['b2cs'])];
    $cd = [];
    foreach ($g['cdnr'] as $n) foreach ($n['rates'] as $rate => $v)
        $cd[] = [$n['gstin'], $n['name'], $n['note_no'], gstr_date($n['date']), 'C', gstr_pos($n['pos']), 'N', 'Regular B2B', $n['value'], '', (float) $rate, $v['taxable'], 0];
    $f['cdnr.csv'] = [['GSTIN/UIN of Recipient', 'Receiver Name', 'Note Number', 'Note Date', 'Note Type', 'Place Of Supply', 'Reverse Charge',
                       'Note Supply Type', 'Note Value', 'Applicable % of Tax Rate', 'Rate', 'Taxable Value', 'Cess Amount'], $cd];
    $cu = [];
    foreach ($g['cdnur'] as $n) foreach ($n['rates'] as $rate => $v)
        $cu[] = ['B2CL', $n['note_no'], gstr_date($n['date']), 'C', gstr_pos($n['pos']), $n['value'], '', (float) $rate, $v['taxable'], 0];
    $f['cdnur.csv'] = [['UR Type', 'Note Number', 'Note Date', 'Note Type', 'Place Of Supply', 'Note Value', 'Applicable % of Tax Rate', 'Rate', 'Taxable Value', 'Cess Amount'], $cu];
    $hh = ['HSN', 'Description', 'UQC', 'Total Quantity', 'Total Value', 'Rate', 'Taxable Value', 'Integrated Tax Amount', 'Central Tax Amount', 'State/UT Tax Amount', 'Cess Amount'];
    foreach (['b2b', 'b2c'] as $s)
        $f["hsn($s).csv"] = [$hh, array_map(fn($h) => [$h['hsn'], $h['desc'], $h['uqc'] . '-' . (GSTR_UQC_NAMES[$h['uqc']] ?? 'OTHERS'), $h['qty'], $h['value'], $h['rate'], $h['taxable'], $h['igst'], $h['cgst'], $h['sgst'], 0], $g['hsn'][$s])];
    $f['docs.csv'] = [['Nature of Document', 'Sr. No. From', 'Sr. No. To', 'Total Number', 'Cancelled'],
        array_map(fn($d) => [$d['nature'], $d['from'], $d['to'], $d['total'], $d['cancelled']], $g['docs'])];
    return $f;
}

/** ZIP (bytes) of the GSTR-1 CSV files. */
function gstr1_zip(array $g): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'gstr1');
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot make the ZIP file.');
    foreach (gstr1_csv_files($g) as $name => [$head, $rows]) {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, $head, ',', '"', '');
        foreach ($rows as $r) fputcsv($h, $r, ',', '"', '');
        rewind($h);
        $z->addFromString($name, stream_get_contents($h));
        fclose($h);
    }
    $z->close();
    $bytes = file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
}

const GSTR3B_CSV_HEAD = ['Table', 'Taxable value', 'IGST', 'CGST', 'SGST'];

/** GSTR-3B as CSV rows (the GST Returns download and the "all GST files" ZIP). */
function gstr3b_csv_rows(array $B): array
{
    $rows = [['3.1(a) Outward taxable supplies', $B['out']['taxable'], $B['out']['igst'], $B['out']['cgst'], $B['out']['sgst']],
             ['3.1(c) Nil rated / exempted', $B['nil']['taxable'], 0, 0, 0]];
    foreach ($B['inter'] as $r) $rows[] = ['3.2 Unregistered persons — ' . gstr_pos($r['pos']), round($r['taxable'], 2), round($r['igst'], 2), '', ''];
    $rows[] = ['4(A)(5) All other ITC (purchases)', '', $B['purchases']['igst'], $B['purchases']['cgst'], $B['purchases']['sgst']];
    $rows[] = ['4(B)(2) ITC reversed (purchase returns)', '', $B['debit_notes']['igst'], $B['debit_notes']['cgst'], $B['debit_notes']['sgst']];
    $rows[] = ['4(C) Net ITC available', '', $B['itc']['igst'], $B['itc']['cgst'], $B['itc']['sgst']];
    $rows[] = ['Tax payable in cash', '', $B['cash']['igst'], $B['cash']['cgst'], $B['cash']['sgst']];
    $rows[] = ['Credit carried forward', '', $B['carry']['igst'], $B['carry']['cgst'], $B['carry']['sgst']];
    return $rows;
}
