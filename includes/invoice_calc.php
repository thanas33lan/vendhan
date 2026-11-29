<?php
/**
 * Bill maths shared by "New Bill" and "Edit Bill" (admin/invoices/edit.php).
 * Same rules as calc() in that page's JavaScript.
 */

/**
 * Work out each line and the bill totals.
 * $lines: [['qty','rate','disc','gst', …], …] as typed. With $incl (GST bill, "Rates include GST") the typed rate and
 * discount are final prices: GST is taken out and the stored rate / discount / taxable are before GST.
 * Lines come back with rate/disc converted and _taxable _cgst _sgst _igst _amount set.
 * Returns [lines, invoice columns: subtotal discount taxable_value cgst sgst igst round_off total].
 */
function compute_bill(array $lines, string $type, bool $incl, bool $isInter, float $extraDisc): array
{
    $subtotal = $discountTotal = $taxable = $cgst = $sgst = $igst = 0;
    foreach ($lines as &$l) {
        $rate = $type === 'gst' ? $l['gst'] : 0;
        if ($incl) {
            $amt = round(max(0, $l['qty'] * $l['rate'] - $l['disc']), 2);
            $ta = round($amt / (1 + $rate / 100), 2);
            $tax = $amt - $ta;
            $l['rate'] = without_gst($l['rate'], $rate);
            $l['disc'] = round($l['disc'] / (1 + $rate / 100), 2);
            $gross = $ta + $l['disc'];
        } else {
            $gross = $l['qty'] * $l['rate'];
            $ta = max(0, $gross - $l['disc']);
            $tax = $ta * $rate / 100;
        }
        $l['_taxable'] = $ta; $l['_tax'] = $tax;
        $l['_cgst'] = $isInter ? 0 : $tax / 2;
        $l['_sgst'] = $isInter ? 0 : $tax / 2;
        $l['_igst'] = $isInter ? $tax : 0;
        $l['_amount'] = $ta + $tax;
        $subtotal += $gross; $discountTotal += $l['disc']; $taxable += $ta;
        $cgst += $l['_cgst']; $sgst += $l['_sgst']; $igst += $l['_igst'];
    }
    unset($l);
    if ($incl && $taxable > 0) {
        // extra discount was typed including GST: take it off taxable value and GST in proportion
        $share = min(1, $extraDisc / ($taxable + $cgst + $sgst + $igst));
        $cgst *= 1 - $share; $sgst *= 1 - $share; $igst *= 1 - $share;
        $extraDisc = round($taxable * $share, 2);
    } elseif ($taxable > 0 && $extraDisc > 0) {
        // discount on the bill lowers the taxable value, so GST is charged on the amount after discount (as Tally does)
        $share = min(1, $extraDisc / $taxable);
        $cgst *= 1 - $share; $sgst *= 1 - $share; $igst *= 1 - $share;
    }
    $taxable -= $extraDisc;
    // from the rounded figures that get printed, so taxable + GST + round off = total exactly
    $rawTotal = round($taxable, 2) + round($cgst, 2) + round($sgst, 2) + round($igst, 2);
    $total = round($rawTotal);
    return [$lines, [
        'subtotal' => round($subtotal, 2), 'discount' => round($discountTotal + $extraDisc, 2),
        'taxable_value' => round($taxable, 2),
        'cgst' => round($cgst, 2), 'sgst' => round($sgst, 2), 'igst' => round($igst, 2),
        'round_off' => round($total - $rawTotal, 2), 'total' => $total,
    ]];
}

/** Columns of an invoice_items row for a computed line. */
function bill_line_row(int $invId, array $l, string $type): array
{
    return [
        'invoice_id' => $invId, 'item_id' => $l['item_id'], 'part_number' => $l['pn'] ?: null,
        'description' => $l['desc'], 'hsn_code' => $l['hsn'] ?: null,
        'qty' => $l['qty'], 'rate' => $l['rate'], 'discount' => $l['disc'], 'gst_rate' => $type === 'gst' ? $l['gst'] : 0,
        'taxable_amount' => round($l['_taxable'], 2),
        'cgst' => round($l['_cgst'], 2), 'sgst' => round($l['_sgst'], 2), 'igst' => round($l['_igst'], 2),
        'amount' => round($l['_amount'], 2),
    ] + (function_exists('serials_ready') && serials_ready() && ($sn = serials_parse($l['serials'] ?? '')) ? ['serials' => serials_text($sn)] : []);
}

/**
 * Put a saved bill back into the form's terms: lines as typed (incl. GST when the bill was entered that way)
 * and the extra discount. Returns [lines for the form, extra discount].
 */
function bill_form_lines(array $inv, array $items): array
{
    $incl = $inv['invoice_type'] === 'gst' && !empty($inv['prices_include_gst']);
    $rows = []; $lineDisc = $lineTaxable = $lineTax = 0;
    foreach ($items as $it) {
        $g = $inv['invoice_type'] === 'gst' ? (float) $it['gst_rate'] : 0;
        $f = $incl ? 1 + $g / 100 : 1;
        $rows[] = [
            'iid' => $it['item_id'] ?: '', 'pn' => (string) $it['part_number'], 'desc' => $it['description'],
            'hsn' => (string) $it['hsn_code'], 'qty' => (float) $it['qty'],
            'rate' => round((float) $it['rate'] * $f, 2), 'disc' => round((float) $it['discount'] * $f, 2), 'gst' => $g,
        ];
        $lineDisc += (float) $it['discount'];
        $lineTaxable += (float) $it['taxable_amount'];
        $lineTax += (float) $it['cgst'] + (float) $it['sgst'] + (float) $it['igst'];
    }
    $extra = max(0, round((float) $inv['discount'] - $lineDisc, 2));
    if ($incl && $lineTaxable > 0) $extra = round($extra / $lineTaxable * ($lineTaxable + $lineTax), 2);
    return [$rows, $extra];
}
