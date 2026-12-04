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
party_guard_shop_wide();   // V047: shop-wide figures
need_page();   // role privilege for this page (permissions.pages)

$M = gst_month(get('month'));
$what = get('what');
$tag = gst_file_tag($M);
$co = pdf_slug(company_name());

if (in_array($what, ['sales_csv', 'purchase_csv', 'hsn_csv'], true)) {
    [$name, $bytes] = gst_file($what, $M);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: private, no-store');
    echo $bytes;
} elseif ($what === 'report_pdf' || $what === 'bills_pdf') {
    @set_time_limit(0);
    try {
        if ($what === 'bills_pdf') {
            // bills NOT ticked on the GST Monthly page (?skip=invoice:12,day_bill:5); none = every bill
            $skip = array_values(array_filter(explode(',', (string) get('skip')), fn($k) => preg_match('/^(invoice|day_bill):\d+$/', $k)));
            $bytes = gst_auditor_pdf($M, $skip);
            $name = "{$co}_sales_gst_bills_{$tag}.pdf";
        } else {
            [$name, $bytes] = gst_file('report_pdf', $M);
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
