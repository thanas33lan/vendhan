<?php
// Monthly GST report downloads.  ?month=YYYY-MM &what=
//   sales_csv | purchase_csv | hsn_csv   Excel (CSV) registers for the accountant
//   report_pdf                           GST report PDF (summary + sales + purchase registers)
//   bills_pdf                            ONE PDF of every sales GST bill of the month, for the auditor. Built in a
//                                        temporary folder, sent, and deleted at once — it is never kept on disk.
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/gst_report.php';
require_login();
need_page();   // role privilege for this page (permissions.pages)

$M = gst_month(get('month'));
$what = get('what');
$tag = strtolower(date('M_Y', strtotime($M['from'])));
$co = pdf_slug(company_name());
$d = fn($x) => date('d/m/Y', strtotime($x));
$n = fn($x) => number_format((float) $x, 2, '.', '');

if ($what === 'sales_csv') {
    $rows = gst_sales_register($M['from'], $M['to']);
    $t = gst_totals($rows);
    gst_send_csv("{$co}_gst_sales_{$tag}.csv",
        ['GSTIN of buyer', 'Trade name', 'Legal name', 'Invoice number', 'Invoice Date', 'Type', 'Place of supply', 'Invoice Value', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax', 'Note'],
        array_merge(
            array_map(fn($r) => [$r['gstin'], $r['name'], $r['legal_name'] ?? '', $r['invoice_no'], $d($r['date']), $r['b2b'] ? 'B2B' : 'B2C', $r['pos'],
                                 $n($r['value']), $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst']),
                                 $r['late'] ? 'Previous-period bill (' . date('M Y', strtotime($r['date'])) . ')' : ''], $rows),
            // months with late bills: subtotal of the month's own bills and of the previous-period bills, before the TOTAL
            array_map(fn($lbl, $s) => ['', 'SUBTOTAL', '', $lbl, '', '', '', $n($s['value']), $n($s['taxable']), $n($s['cgst']), $n($s['sgst']), $n($s['igst']), ''],
                      array_keys($sub = gst_sales_subtotals($rows, $M['label'])), $sub)),
        ['', 'TOTAL', '', count($rows) . ' bills', '', '', '', $n($t['value']), $n($t['taxable']), $n($t['cgst']), $n($t['sgst']), $n($t['igst']), '']);
} elseif ($what === 'purchase_csv') {
    $rows = gst_purchase_register($M['from'], $M['to']);
    $t = gst_totals($rows);
    gst_send_csv("{$co}_gst_purchase_{$tag}.csv",
        ['GSTIN of supplier', 'Trade/Legal name', 'Invoice number', 'Invoice Date', 'Invoice Value', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax'],
        array_map(fn($r) => [$r['gstin'], $r['name'], $r['bill_no'], $d($r['date']), $n($r['value']), $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst'])], $rows),
        ['', 'TOTAL', count($rows) . ' bills', '', $n($t['value']), $n($t['taxable']), $n($t['cgst']), $n($t['sgst']), $n($t['igst'])]);
} elseif ($what === 'hsn_csv') {
    $rows = gst_hsn_summary($M['from'], $M['to']);
    gst_send_csv("{$co}_gst_hsn_{$tag}.csv",
        ['HSN', 'UQC', 'Total Quantity', 'Total Value', 'Rate', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax'],
        array_map(fn($r) => [$r['hsn'], strtoupper($r['uqc']), (float) $r['qty'], $n($r['value']), (float) $r['rate'], $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst'])], $rows));
} elseif ($what === 'report_pdf' || $what === 'bills_pdf') {
    @set_time_limit(0);
    try {
        if ($what === 'bills_pdf') {
            // bills NOT ticked on the GST Monthly page (?skip=invoice:12,day_bill:5); none = every bill
            $skip = array_values(array_filter(explode(',', (string) get('skip')), fn($k) => preg_match('/^(invoice|day_bill):\d+$/', $k)));
            $bytes = gst_auditor_pdf($M, $skip);
            $name = "{$co}_sales_gst_bills_{$tag}.pdf";
        } else {
            $bytes = gst_pdf_render(gst_report_html($M))->output();
            $name = "{$co}_gst_report_{$tag}.pdf";
        }
    } catch (Throwable $e) {
        error_log('GST export failed: ' . $e->getMessage());
        flash($e->getMessage(), 'danger');
        redirect('admin/reports/gst_month.php?month=' . $M['ym']);
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: ' . (get('dl') ? 'attachment' : 'inline') . '; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $bytes;
} else {
    http_response_code(400);
    echo 'Unknown export.';
}
