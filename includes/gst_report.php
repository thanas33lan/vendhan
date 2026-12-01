<?php
/**
 * Monthly GST report for the accountant: sales register (outward, GSTR-1), purchase register (inward / ITC, like the
 * shop's Excel sheet: GSTIN of supplier, trade/legal name, invoice no/date/value, taxable, central, state tax),
 * rate-wise and HSN summaries.
 *
 * Sales documents = GST bills to other customers + DIRECT CUSTOMERS day bills (one GST bill per day that merges
 * that day's receipts 26A, 26B …). The receipts themselves are not separate GST invoices, so they are never listed.
 *
 * Late bills (…/12LT001, invoices.gst_period set) are GST bills entered after their month's return was filed: they are
 * reported in the month of gst_period — listed there as "previous-period bills" with their real date — and never
 * change the filed month's figures.
 */

/** SQL: bill i (optionally joined to day bill d) belongs to the GST period ?..? — 4 params: from, to, from-month, to-month. */
function gst_period_sql(string $date = 'i.invoice_date'): string
{
    if (!gst_late_ready()) return "($date BETWEEN ? AND ? AND ? <= ?)";   // before migration V021: no late bills yet (same 4 params)
    return "((i.gst_period IS NULL AND $date BETWEEN ? AND ?) OR i.gst_period BETWEEN ? AND ?)";
}

function gst_period_params(string $from, string $to): array
{
    return [$from, $to, substr($from, 0, 7), substr($to, 0, 7)];
}
require_once APP_ROOT . '/includes/day_bill.php';

/**
 * ['from' => Y-m-01, 'to' => last day, 'ym' => Y-m, 'label' => 'November 2026'] for ?month=YYYY-MM.
 * Default: the previous month — the one sent to the auditor (in December, November's bills).
 */
function gst_month(?string $ym = null): array
{
    if (!$ym || !preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $ym)) {
        $ym = date('Y-m', strtotime('first day of last month'));
    }
    $from = $ym . '-01';
    return ['from' => $from, 'to' => date('Y-m-t', strtotime($from)), 'ym' => $ym, 'label' => date('F Y', strtotime($from))];
}

function gst_company_state(): string
{
    $c = (string) setting('company_state_code', '');
    if ($c === '' && preg_match('/^\d{2}/', (string) setting('company_gstin', ''), $m)) $c = $m[0];
    return $c;
}

/** Key of a sales register row for picking bills: "invoice:12" / "day_bill:5". */
function gst_row_key(array $r): string
{
    return $r['kind'] . ':' . $r['id'];
}

/** Natural sort key for bill numbers: VEN2026-27/9 before VEN2026-27/10. */
function gst_no_key(string $no): string
{
    return preg_replace_callback('/\d+/', fn($m) => str_pad($m[0], 10, '0', STR_PAD_LEFT), $no);
}

/**
 * Sales register rows, one per GST invoice:
 *   kind (invoice|day_bill), id, invoice_no, date, name, legal_name, gstin, pos (place-of-supply state code), b2b,
 *   value, taxable, cgst, sgst, igst, open (day bill not yet closed), receipts (day bill only)
 */
function gst_sales_register(string $from, string $to): array
{
    $home = gst_company_state();
    $rows = [];
    foreach (all("SELECT i.*, c.legal_name, c.gstin, c.state_code
                  FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id
                  WHERE i.invoice_type = 'gst' AND i.day_bill_id IS NULL AND " . gst_period_sql(), gst_period_params($from, $to)) as $i) {
        $gstin = strtoupper(trim((string) $i['gstin']));
        $pos = substr($gstin, 0, 2) ?: ($i['state_code'] ?: $home);
        $rows[] = [
            'kind' => 'invoice', 'id' => (int) $i['id'], 'invoice_no' => $i['invoice_no'], 'date' => $i['invoice_date'],
            'name' => $i['customer_name'] ?: 'Walk-in', 'legal_name' => $i['legal_name'], 'gstin' => $gstin, 'pos' => $pos,
            'b2b' => $gstin !== '', 'value' => (float) $i['total'], 'taxable' => (float) $i['taxable_value'],
            'cgst' => (float) $i['cgst'], 'sgst' => (float) $i['sgst'], 'igst' => (float) $i['igst'], 'open' => false, 'receipts' => 0,
            'late' => ($i['gst_period'] ?? null) !== null,
        ];
    }
    $direct = direct_customer_id() ? one("SELECT * FROM customers WHERE id = ?", [direct_customer_id()]) : null;
    foreach (all("SELECT d.*, COUNT(v.id) n, SUM(v.total) value, SUM(v.taxable_value) taxable, SUM(v.cgst) cgst, SUM(v.sgst) sgst, SUM(v.igst) igst
                  FROM day_bills d JOIN invoices v ON v.day_bill_id = d.id
                  WHERE d.status <> 'void' AND d.bill_date BETWEEN ? AND ? GROUP BY d.id", [$from, $to]) as $d) {
        $rows[] = [
            'kind' => 'day_bill', 'id' => (int) $d['id'], 'invoice_no' => $d['invoice_no'], 'date' => $d['bill_date'],
            'name' => $direct['name'] ?? 'DIRECT CUSTOMERS', 'legal_name' => null, 'gstin' => '', 'pos' => $home, 'b2b' => false,
            'value' => round((float) $d['value'], 2), 'taxable' => round((float) $d['taxable'], 2),
            'cgst' => round((float) $d['cgst'], 2), 'sgst' => round((float) $d['sgst'], 2), 'igst' => round((float) $d['igst'], 2),
            'open' => $d['status'] === 'open', 'receipts' => (int) $d['n'], 'late' => false,
        ];
    }
    // the month's own bills first, then the late (previous-period) bills
    usort($rows, fn($a, $b) => [$a['late'], $a['date'], gst_no_key($a['invoice_no'])] <=> [$b['late'], $b['date'], gst_no_key($b['invoice_no'])]);
    return $rows;
}

/**
 * Purchase register rows, one per supplier bill (input tax credit):
 *   id, gstin, name, bill_no, date, value, taxable, cgst, sgst, igst, inter (other-state supplier → IGST)
 */
function gst_purchase_register(string $from, string $to): array
{
    $home = gst_company_state();
    $rows = [];
    foreach (all("SELECT p.*, s.name, s.gstin, s.state_code FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                  WHERE p.bill_date BETWEEN ? AND ? ORDER BY p.bill_date, p.id", [$from, $to]) as $p) {
        $gstin = strtoupper(trim((string) $p['gstin']));
        $state = substr($gstin, 0, 2) ?: (string) $p['state_code'];
        $inter = $home !== '' && $state !== '' && $state !== $home;
        $gst = (float) $p['gst_amount'];
        $cgst = $inter ? 0.0 : round($gst / 2, 2);
        $rows[] = [
            'id' => (int) $p['id'], 'gstin' => $gstin, 'name' => $p['name'], 'bill_no' => (string) $p['bill_no'], 'date' => $p['bill_date'],
            'value' => (float) $p['total'], 'taxable' => (float) $p['subtotal'],
            'cgst' => $cgst, 'sgst' => $inter ? 0.0 : round($gst - $cgst, 2), 'igst' => $inter ? $gst : 0.0, 'inter' => $inter,
        ];
    }
    return $rows;
}

/** Rate-wise totals: [rate => [taxable, cgst, sgst, igst]] for sales (from bill lines) or purchases. */
function gst_rate_summary(string $kind, string $from, string $to): array
{
    $home = gst_company_state();
    if ($kind === 'sales') {
        $rows = all("SELECT ii.gst_rate rate, SUM(ii.taxable_amount) taxable, SUM(ii.cgst) cgst, SUM(ii.sgst) sgst, SUM(ii.igst) igst
                     FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                     LEFT JOIN day_bills d ON d.id = i.day_bill_id
                     WHERE i.invoice_type = 'gst' AND " . gst_period_sql('COALESCE(d.bill_date, i.invoice_date)') . "
                     GROUP BY ii.gst_rate ORDER BY ii.gst_rate", gst_period_params($from, $to));
    } else {
        // each bill's own taxable value and GST (as on the supplier's invoice) spread over its GST rates in the
        // proportion of its lines, so the totals always equal the purchase register
        $rows = [];
        $lines = [];
        foreach (all("SELECT pi.purchase_id, pi.gst_rate, SUM(pi.amount) amt, SUM(pi.amount * pi.gst_rate / 100) gst
                      FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                      WHERE p.bill_date BETWEEN ? AND ? GROUP BY pi.purchase_id, pi.gst_rate", [$from, $to]) as $l) $lines[$l['purchase_id']][] = $l;
        foreach (gst_purchase_register($from, $to) as $p) {
            $ls = $lines[$p['id']] ?? [['gst_rate' => $p['taxable'] > 0 ? round(($p['cgst'] + $p['sgst'] + $p['igst']) / $p['taxable'] * 100) : 0, 'amt' => 1, 'gst' => 1]];
            $amt = array_sum(array_column($ls, 'amt')); $gst = array_sum(array_column($ls, 'gst'));
            foreach ($ls as $l) {
                $k = (string) (float) $l['gst_rate'];
                $rows[$k] ??= ['rate' => $l['gst_rate'], 'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0];
                $rows[$k]['taxable'] += $amt > 0 ? $p['taxable'] * $l['amt'] / $amt : 0;
                $sh = $gst > 0 ? $l['gst'] / $gst : 0;
                foreach (['cgst', 'sgst', 'igst'] as $t) $rows[$k][$t] += $p[$t] * $sh;
            }
        }
        ksort($rows, SORT_NUMERIC);
        $rows = array_values($rows);
    }
    return array_map(fn($r) => ['rate' => (float) $r['rate'], 'taxable' => round((float) $r['taxable'], 2), 'cgst' => round((float) $r['cgst'], 2),
                                'sgst' => round((float) $r['sgst'], 2), 'igst' => round((float) $r['igst'], 2)], $rows);
}

/** HSN-wise summary of sales (GSTR-1 table 12): hsn, rate, uqc, qty, value, taxable, cgst, sgst, igst. */
function gst_hsn_summary(string $from, string $to): array
{
    return all("SELECT COALESCE(NULLIF(TRIM(ii.hsn_code), ''), '—') hsn, ii.gst_rate rate, COALESCE(MAX(it.unit), 'NOS') uqc,
                       SUM(ii.qty) qty, SUM(ii.amount) value, SUM(ii.taxable_amount) taxable,
                       SUM(ii.cgst) cgst, SUM(ii.sgst) sgst, SUM(ii.igst) igst
                FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                LEFT JOIN day_bills d ON d.id = i.day_bill_id LEFT JOIN items it ON it.id = ii.item_id
                WHERE i.invoice_type = 'gst' AND " . gst_period_sql('COALESCE(d.bill_date, i.invoice_date)') . "
                GROUP BY hsn, ii.gst_rate ORDER BY hsn, ii.gst_rate", gst_period_params($from, $to));
}

/**
 * Sales register split for subtotals: [label => totals] — the month's own bills, then previous-period (late) bills.
 * Empty when the month has no late bills (the grand total alone is enough).
 */
function gst_sales_subtotals(array $rows, string $monthLabel): array
{
    $late = array_values(array_filter($rows, fn($r) => $r['late']));
    if (!$late) return [];
    $own = array_values(array_filter($rows, fn($r) => !$r['late']));
    return [$monthLabel . ' bills (' . count($own) . ')' => gst_totals($own),
            'Previous-period bills (' . count($late) . ')' => gst_totals($late)];
}

/** Column sums of a register. */
function gst_totals(array $rows): array
{
    $t = [];
    foreach (['value', 'taxable', 'cgst', 'sgst', 'igst'] as $k) $t[$k] = round(array_sum(array_column($rows, $k)), 2);
    $t['tax'] = round($t['cgst'] + $t['sgst'] + $t['igst'], 2);
    return $t;
}

function gst_rate_label($r): string
{
    return rtrim(rtrim(number_format((float) $r, 2, '.', ''), '0'), '.') . '%';
}

/** Send rows as a CSV download (opens in Excel). Numbers are written plain so Excel can add them up. */
function gst_send_csv(string $filename, array $head, array $rows, ?array $foot = null): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, no-store');
    echo gst_csv_string($head, $rows, $foot);
}

/** CSV text with a BOM so Excel reads ₹ / Tamil names as UTF-8. */
function gst_csv_string(array $head, array $rows, ?array $foot = null): string
{
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head, ',', '"', '');
    foreach ($rows as $r) fputcsv($out, $r, ',', '"', '');
    if ($foot) fputcsv($out, $foot, ',', '"', '');
    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);
    return $csv;
}

/** File name tag of a month, e.g. "nov_2026". */
function gst_file_tag(array $M): string
{
    return strtolower(date('M_Y', strtotime($M['from'])));
}

/**
 * One GST Monthly download as [file name, bytes, content type].
 * $what: sales_csv | purchase_csv | hsn_csv | report_pdf  (the auditor bills PDF is gst_auditor_pdf).
 */
function gst_file(string $what, array $M): array
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $tag = gst_file_tag($M);
    $co = pdf_slug(company_name());
    $d = fn($x) => date('d/m/Y', strtotime($x));
    $n = fn($x) => number_format((float) $x, 2, '.', '');
    if ($what === 'sales_csv') {
        $rows = gst_sales_register($M['from'], $M['to']);
        $t = gst_totals($rows);
        return ["{$co}_gst_sales_{$tag}.csv", gst_csv_string(
            ['GSTIN of buyer', 'Trade name', 'Legal name', 'Invoice number', 'Invoice Date', 'Type', 'Place of supply', 'Invoice Value', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax', 'Note'],
            array_merge(
                array_map(fn($r) => [$r['gstin'], $r['name'], $r['legal_name'] ?? '', $r['invoice_no'], $d($r['date']), $r['b2b'] ? 'B2B' : 'B2C', $r['pos'],
                                     $n($r['value']), $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst']),
                                     $r['late'] ? 'Previous-period bill (' . date('M Y', strtotime($r['date'])) . ')' : ''], $rows),
                // months with late bills: subtotal of the month's own bills and of the previous-period bills, before the TOTAL
                array_map(fn($lbl, $s) => ['', 'SUBTOTAL', '', $lbl, '', '', '', $n($s['value']), $n($s['taxable']), $n($s['cgst']), $n($s['sgst']), $n($s['igst']), ''],
                          array_keys($sub = gst_sales_subtotals($rows, $M['label'])), $sub)),
            ['', 'TOTAL', '', count($rows) . ' bills', '', '', '', $n($t['value']), $n($t['taxable']), $n($t['cgst']), $n($t['sgst']), $n($t['igst']), '']), 'text/csv; charset=utf-8'];
    }
    if ($what === 'purchase_csv') {
        $rows = gst_purchase_register($M['from'], $M['to']);
        $t = gst_totals($rows);
        return ["{$co}_gst_purchase_{$tag}.csv", gst_csv_string(
            ['GSTIN of supplier', 'Trade/Legal name', 'Invoice number', 'Invoice Date', 'Invoice Value', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax'],
            array_map(fn($r) => [$r['gstin'], $r['name'], $r['bill_no'], $d($r['date']), $n($r['value']), $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst'])], $rows),
            ['', 'TOTAL', count($rows) . ' bills', '', $n($t['value']), $n($t['taxable']), $n($t['cgst']), $n($t['sgst']), $n($t['igst'])]), 'text/csv; charset=utf-8'];
    }
    if ($what === 'hsn_csv') {
        $rows = gst_hsn_summary($M['from'], $M['to']);
        return ["{$co}_gst_hsn_{$tag}.csv", gst_csv_string(
            ['HSN', 'UQC', 'Total Quantity', 'Total Value', 'Rate', 'Taxable Value', 'Central Tax', 'State/UT Tax', 'Integrated Tax'],
            array_map(fn($r) => [$r['hsn'], strtoupper($r['uqc']), (float) $r['qty'], $n($r['value']), (float) $r['rate'], $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst'])], $rows)), 'text/csv; charset=utf-8'];
    }
    if ($what === 'report_pdf') return ["{$co}_gst_report_{$tag}.pdf", gst_pdf_render(gst_report_html($M))->output(), 'application/pdf'];
    throw new RuntimeException('Unknown export.');
}

/**
 * Build one PDF of the month's sales GST bills for the auditor: the full sales register first (every bill and the
 * month's totals, always complete), then the bill copies — all of them, or all except the $skip keys (gst_row_key).
 * Joined in memory and returned as bytes, so nothing stays on disk. The background export (includes/exports.php)
 * builds the same PDF step by step from gst_auditor_plan / gst_auditor_cover / gst_auditor_bill.
 */
function gst_auditor_pdf(array $M, array $skip = []): string
{
    $plan = gst_auditor_plan($M, $skip);
    $pdfs = [gst_auditor_cover($M, $plan['left'])];
    foreach ($plan['keys'] as $k) $pdfs[] = gst_auditor_bill($k);
    return gst_join_pdfs($pdfs);
}

/** Which bills go in the auditor PDF: ['keys' => row keys to attach, in order, 'left' => invoice nos not attached]. */
function gst_auditor_plan(array $M, array $skip = []): array
{
    $all = gst_sales_register($M['from'], $M['to']);
    if (!$all) throw new RuntimeException('No GST sales bills in ' . $M['label'] . '.');
    $skip = array_flip($skip);
    $rows = array_values(array_filter($all, fn($r) => !isset($skip[gst_row_key($r)])));
    if (!$rows) throw new RuntimeException('Tick at least one bill for the PDF.');
    if ($open = array_filter($rows, fn($r) => $r['open'])) {
        throw new RuntimeException('Close the day bill ' . implode(', ', array_column($open, 'invoice_no')) . ' first — its GST bill is not final yet.');
    }
    $left = array_filter($all, fn($r) => isset($skip[gst_row_key($r)]));
    return ['keys' => array_map('gst_row_key', $rows), 'left' => array_values(array_column($left, 'invoice_no'))];
}

/** The register page in front of the bills (PDF bytes). */
function gst_auditor_cover(array $M, array $left = []): string
{
    return gst_pdf_render(gst_report_html($M, ['sales'], true, $left))->output();
}

/** One bill copy (PDF bytes) by its row key, e.g. "invoice:12" or "day_bill:5". */
function gst_auditor_bill(string $key): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    if (!preg_match('/^(invoice|day_bill):(\d+)$/', $key, $m)) throw new RuntimeException('Unknown bill.');
    [, $bytes] = $m[1] === 'day_bill' ? day_bill_pdf_bytes((int) $m[2]) : invoice_pdf_saved((int) $m[2]);
    return $bytes;
}

/** Join PDFs in PHP (Hostinger has exec / shell_exec off); pdfunite only as a fallback where the server allows it. */
function gst_join_pdfs(array $pdfs): string
{
    require_once APP_ROOT . '/includes/pdf_join.php';
    try {
        return pdf_join($pdfs);
    } catch (RuntimeException $e) {
        return gst_pdfunite($pdfs) ?? throw $e;
    }
}

/** Join with poppler's pdfunite when exec() is allowed and it is installed; null when it is not available. */
function gst_pdfunite(array $pdfs): ?string
{
    $off = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
    if (!function_exists('exec') || in_array('exec', $off, true)) return null;
    @exec('command -v pdfunite 2>/dev/null', $o, $rc);
    $bin = trim($o[0] ?? '');
    if ($rc !== 0 || $bin === '') return null;
    $dir = sys_get_temp_dir() . '/vendhan_auditor_' . bin2hex(random_bytes(6));
    if (!@mkdir($dir, 0700)) throw new RuntimeException('Cannot create a temporary folder.');
    try {
        $files = [];
        foreach ($pdfs as $n => $bytes) file_put_contents($files[] = sprintf('%s/%04d.pdf', $dir, $n), $bytes);
        $out = "$dir/all.pdf";
        exec(escapeshellarg($bin) . ' ' . implode(' ', array_map('escapeshellarg', $files)) . ' ' . escapeshellarg($out) . ' 2>&1', $msg, $rc);
        if ($rc !== 0 || !is_file($out)) throw new RuntimeException('Could not join the bill PDFs: ' . implode(' ', $msg));
        return file_get_contents($out);
    } finally {
        foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
        @rmdir($dir);
    }
}

/** dompdf render of a GST report page (A4 landscape) with page numbers; returns the Dompdf object. */
function gst_pdf_render(string $html): Dompdf\Dompdf
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $opt = new Dompdf\Options();
    $opt->set('isRemoteEnabled', false);
    $opt->set('defaultFont', 'DejaVu Sans');
    $opt->setChroot(APP_ROOT);
    $pdf = new Dompdf\Dompdf($opt);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    $c = $pdf->getCanvas();
    $c->page_text($c->get_width() - 98, $c->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 6.5, [0.42, 0.45, 0.5]);
    return $pdf;
}

/**
 * Printable GST report (A4 landscape HTML for dompdf). $parts: any of sales, purchase, summary.
 * $cover = the register page placed in front of the bills in the auditor PDF.
 */
function gst_report_html(array $M, array $parts = ['summary', 'sales', 'purchase'], bool $cover = false, array $notAttached = []): string
{
    $sales = gst_sales_register($M['from'], $M['to']);
    $purch = gst_purchase_register($M['from'], $M['to']);
    $st = gst_totals($sales); $pt = gst_totals($purch);
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $m = fn($x) => money($x);
    ob_start(); ?>
<!doctype html><html><head><meta charset="utf-8"><style>
  @page { size: A4 landscape; margin: 12mm 10mm 14mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 7.6pt; color: #111; }
  h1 { font-size: 13pt; margin: 0; } h2 { font-size: 10pt; margin: 12px 0 4px; }
  .muted { color: #555; }
  table { width: 100%; border-collapse: collapse; }
  th, td { border: 0.6px solid #777; padding: 2.5px 4px; vertical-align: top; }
  th { background: #e9edf3; font-weight: bold; text-align: center; }
  td.n, th.n { text-align: right; white-space: nowrap; }
  tfoot td { font-weight: bold; background: #f4f6f9; }
  .warn { color: #b00; }
  .brk { page-break-before: always; }
  .sum td { font-size: 8.5pt; }
</style></head><body>
  <table style="border:0"><tr>
    <td style="border:0"><h1><?= e(company_name()) ?> — <?= $cover ? 'Sales GST Bills' : 'GST Report' ?>, <?= e($M['label']) ?></h1>
      <div class="muted"><?= e(setting('company_address', '')) ?><?= setting('company_gstin') ? ' · GSTIN: <b>' . e(setting('company_gstin')) . '</b>' : '' ?></div></td>
    <td class="n muted" style="border:0">Period <?= $d($M['from']) ?> to <?= $d($M['to']) ?><br>Generated <?= date('d-M-Y h:i A') ?></td>
  </tr></table>

<?php if (in_array('summary', $parts, true)):
  $out = $st['tax']; $in = $pt['tax']; ?>
  <h2>Summary</h2>
  <table class="sum" style="width:70%">
    <thead><tr><th></th><th class="n">Bills</th><th class="n">Invoice Value</th><th class="n">Taxable Value</th><th class="n">Central Tax</th><th class="n">State/UT Tax</th><th class="n">Integrated Tax</th><th class="n">Total Tax</th></tr></thead>
    <tbody>
      <tr><td>Sales (output tax)</td><td class="n"><?= count($sales) ?></td><td class="n"><?= $m($st['value']) ?></td><td class="n"><?= $m($st['taxable']) ?></td><td class="n"><?= $m($st['cgst']) ?></td><td class="n"><?= $m($st['sgst']) ?></td><td class="n"><?= $m($st['igst']) ?></td><td class="n"><?= $m($out) ?></td></tr>
      <tr><td>Purchases (input tax credit)</td><td class="n"><?= count($purch) ?></td><td class="n"><?= $m($pt['value']) ?></td><td class="n"><?= $m($pt['taxable']) ?></td><td class="n"><?= $m($pt['cgst']) ?></td><td class="n"><?= $m($pt['sgst']) ?></td><td class="n"><?= $m($pt['igst']) ?></td><td class="n"><?= $m($in) ?></td></tr>
    </tbody>
    <tfoot><tr><td colspan="4"><?= $out >= $in ? 'Net GST payable (output − input)' : 'Excess input tax credit (carried forward)' ?></td>
      <td class="n"><?= $m($st['cgst'] - $pt['cgst']) ?></td><td class="n"><?= $m($st['sgst'] - $pt['sgst']) ?></td><td class="n"><?= $m($st['igst'] - $pt['igst']) ?></td><td class="n"><?= $m(abs($out - $in)) ?></td></tr></tfoot>
  </table>
  <table style="margin-top:8px"><tr>
  <?php foreach (['sales' => 'Sales by GST rate', 'purchase' => 'Purchases by GST rate'] as $k => $title): $rs = gst_rate_summary($k, $M['from'], $M['to']); ?>
    <td style="border:0;width:50%;padding:0 6px 0 0"><h2><?= $title ?></h2><table>
      <thead><tr><th>Rate</th><th class="n">Taxable</th><th class="n">Central Tax</th><th class="n">State/UT Tax</th><th class="n">Integrated Tax</th></tr></thead>
      <tbody><?php foreach ($rs as $r): ?><tr><td><?= gst_rate_label($r['rate']) ?></td><td class="n"><?= $m($r['taxable']) ?></td><td class="n"><?= $m($r['cgst']) ?></td><td class="n"><?= $m($r['sgst']) ?></td><td class="n"><?= $m($r['igst']) ?></td></tr><?php endforeach; ?>
      <?php if (!$rs): ?><tr><td colspan="5" class="muted">None</td></tr><?php endif; ?></tbody>
    </table></td>
  <?php endforeach; ?>
  </tr></table>
<?php endif; ?>

<?php if (in_array('sales', $parts, true)): ?>
  <h2 class="<?= in_array('summary', $parts, true) ? 'brk' : '' ?>">Sales Register (outward supplies) — <?= count($sales) ?> bills</h2>
  <table>
    <thead><tr><th>#</th><th>GSTIN of buyer</th><th>Trade/Legal name</th><th>Invoice number</th><th>Invoice Date</th><th>Type</th><th class="n">Invoice Value (₹)</th><th class="n">Taxable Value (₹)</th><th class="n">Central Tax (₹)</th><th class="n">State/UT Tax (₹)</th><th class="n">Integrated Tax (₹)</th></tr></thead>
    <tbody>
    <?php $lateShown = false; foreach ($sales as $i => $r): if ($r['late'] && !$lateShown): $lateShown = true; ?>
      <tr><td colspan="11" style="background:#fff7e6"><b>Previous-period bills</b> — dated in an earlier month whose return was already filed; reported in <?= e($M['label']) ?></td></tr>
    <?php endif; ?>
      <tr><td class="n"><?= $i + 1 ?></td><td><?= e($r['gstin'] ?: '—') ?></td>
        <td><?= e($r['name']) ?><?= $r['legal_name'] && strcasecmp($r['legal_name'], $r['name']) ? ' / ' . e($r['legal_name']) : '' ?><?= $r['kind'] === 'day_bill' ? ' <span class="muted">(day bill, ' . $r['receipts'] . ' receipts)</span>' : '' ?><?= $r['open'] ? ' <b class="warn">OPEN</b>' : '' ?></td>
        <td><?= e($r['invoice_no']) ?></td><td><?= $d($r['date']) ?></td><td><?= $r['b2b'] ? 'B2B' : 'B2C' ?><?= $r['late'] ? ' · late' : '' ?></td>
        <td class="n"><?= $m($r['value']) ?></td><td class="n"><?= $m($r['taxable']) ?></td><td class="n"><?= $m($r['cgst']) ?></td><td class="n"><?= $m($r['sgst']) ?></td><td class="n"><?= $m($r['igst']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$sales): ?><tr><td colspan="11" class="muted">No GST sales bills</td></tr><?php endif; ?>
    </tbody>
    <tfoot>
    <?php foreach (gst_sales_subtotals($sales, $M['label']) as $lbl => $t): ?>
      <tr><td colspan="6" style="font-weight:normal">Subtotal — <?= e($lbl) ?></td><td class="n"><?= $m($t['value']) ?></td><td class="n"><?= $m($t['taxable']) ?></td><td class="n"><?= $m($t['cgst']) ?></td><td class="n"><?= $m($t['sgst']) ?></td><td class="n"><?= $m($t['igst']) ?></td></tr>
    <?php endforeach; ?>
    <tr><td colspan="6">Total</td><td class="n"><?= $m($st['value']) ?></td><td class="n"><?= $m($st['taxable']) ?></td><td class="n"><?= $m($st['cgst']) ?></td><td class="n"><?= $m($st['sgst']) ?></td><td class="n"><?= $m($st['igst']) ?></td></tr>
    </tfoot>
  </table>
  <?php if ($cover): ?><p class="muted"><?= $notAttached
      ? 'Bill copies attached: ' . (count($sales) - count($notAttached)) . ' of ' . count($sales) . ', in this order. Not attached: ' . e(implode(', ', $notAttached)) . '.'
      : 'The ' . count($sales) . ' GST bills listed above follow, in this order.' ?></p><?php endif; ?>
  <?php if ($cover): foreach (array_filter($sales, fn($r) => $r['late']) as $r): ?>
  <p class="muted"><b><?= e($r['invoice_no']) ?></b> was billed on <?= $d($r['date']) ?> (<?= date('F Y', strtotime($r['date'])) ?>) and is reported in <?= e($M['label']) ?>, because the <?= date('F Y', strtotime($r['date'])) ?> return was already filed when it was entered.</p>
  <?php endforeach; endif; ?>
<?php endif; ?>

<?php if (in_array('purchase', $parts, true)): ?>
  <h2 class="brk">Purchase Register (inward supplies / input tax credit) — <?= count($purch) ?> bills</h2>
  <table>
    <thead><tr><th>#</th><th>GSTIN of supplier</th><th>Trade/Legal name</th><th>Invoice number</th><th>Invoice Date</th><th class="n">Invoice Value (₹)</th><th class="n">Taxable Value (₹)</th><th class="n">Central Tax (₹)</th><th class="n">State/UT Tax (₹)</th><th class="n">Integrated Tax (₹)</th></tr></thead>
    <tbody>
    <?php foreach ($purch as $i => $r): ?>
      <tr><td class="n"><?= $i + 1 ?></td><td><?= $r['gstin'] !== '' ? e($r['gstin']) : '<span class="warn">missing</span>' ?></td><td><?= e($r['name']) ?></td>
        <td><?= $r['bill_no'] !== '' ? e($r['bill_no']) : '<span class="warn">missing</span>' ?></td><td><?= $d($r['date']) ?></td>
        <td class="n"><?= $m($r['value']) ?></td><td class="n"><?= $m($r['taxable']) ?></td><td class="n"><?= $m($r['cgst']) ?></td><td class="n"><?= $m($r['sgst']) ?></td><td class="n"><?= $m($r['igst']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$purch): ?><tr><td colspan="10" class="muted">No purchases</td></tr><?php endif; ?>
    </tbody>
    <tfoot><tr><td colspan="5">Total</td><td class="n"><?= $m($pt['value']) ?></td><td class="n"><?= $m($pt['taxable']) ?></td><td class="n"><?= $m($pt['cgst']) ?></td><td class="n"><?= $m($pt['sgst']) ?></td><td class="n"><?= $m($pt['igst']) ?></td></tr></tfoot>
  </table>
<?php endif; ?>
</body></html>
<?php
    return ob_get_clean();
}
