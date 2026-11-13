<?php
/**
 * Import a customer's credit-book export (Excel "Report" sheet: Date | Notes | Payment | Credit | Balance, newest first)
 * onto that customer's account in this system.
 *
 *  - every sale day becomes ONE account receipt (ACC<FY>/<n>, non-GST), one line per credit entry of that day;
 *  - every "Payment" row becomes a customer payment (Cash, or UPI when the note says online/GPay/UPI…);
 *    a "₹200 discount" inside a payment note is saved as a separate "Discount" entry;
 *  - payments are allocated to the receipts oldest-first so each receipt shows paid / partial / due;
 *  - all of it is flagged account_only = 1: it shows on the customer's account, statement and reminders,
 *    but NOT in sales, collections, GST or stock reports (those sales were billed elsewhere already).
 */

final class CreditBookError extends RuntimeException {}

/** Text of every cell of the first sheet: [rowNumber => ['A' => 'value', …]]. */
function xlsx_first_sheet_cells(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new CreditBookError("Cannot open $path as an .xlsx file");
    $read = function (string $name) use ($zip) {
        $xml = $zip->getFromName($name);
        return $xml === false ? null : simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    };
    $shared = [];
    if ($ss = $read('xl/sharedStrings.xml')) {
        foreach ($ss->si as $si) {
            $t = '';
            foreach ($si->xpath('.//*[local-name()="t"]') as $node) $t .= (string) $node;
            $shared[] = $t;
        }
    }
    $wb = $read('xl/workbook.xml');
    $rels = $read('xl/_rels/workbook.xml.rels');
    if (!$wb || !$rels) throw new CreditBookError('Not a valid .xlsx workbook');
    $first = $wb->sheets->sheet[0];
    $rid = (string) $first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
    $target = null;
    foreach ($rels->Relationship as $r) if ((string) $r['Id'] === $rid) $target = (string) $r['Target'];
    if (!$target) throw new CreditBookError('First sheet not found');
    $sheet = $read('xl/' . preg_replace('#^/?(xl/)?#', '', $target));
    $zip->close();
    if (!$sheet) throw new CreditBookError('First sheet could not be read');

    $cells = [];
    foreach ($sheet->sheetData->row as $row) {
        foreach ($row->c as $c) {
            if (!preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $m)) continue;
            $t = (string) $c['t'];
            if ($t === 's') $v = $shared[(int) $c->v] ?? '';
            elseif ($t === 'inlineStr') { $v = ''; foreach ($c->xpath('.//*[local-name()="t"]') as $n) $v .= (string) $n; }
            else $v = (string) $c->v;
            $cells[(int) $m[2]][$m[1]] = $v;
        }
    }
    ksort($cells);
    return $cells;
}

/** "30 Sept 2026" / "04 Nov 2026" / Excel serial 46327 -> "2026-09-30" */
function credit_book_date(string $s): ?string
{
    $s = trim($s);
    if (preg_match('/^\d{5}(\.\d+)?$/', $s)) return gmdate('Y-m-d', ((int) $s - 25569) * 86400);
    $s = preg_replace('/\bSept\b/i', 'Sep', $s);
    $d = DateTime::createFromFormat('!d M Y', $s);
    return $d ? $d->format('Y-m-d') : null;
}

/**
 * Read a credit-book export. Returns ['name', 'mobile', 'entries' (oldest first: date, note, payment, credit), 'balance'
 * (amount the customer owes at the end: +ve = owes us)]. Checks every row against the sheet's own running balance.
 */
function credit_book_read(string $path): array
{
    $cells = xlsx_first_sheet_cells($path);
    $name = $mobile = '';
    $header = null;
    $opening = 0.0;
    foreach ($cells as $r => $row) {
        foreach ($row as $v) {
            if (preg_match('/^Customer:\s*(.+)$/i', trim($v), $m)) $name = trim($m[1]);
            if (preg_match('/^Mobile:\s*([\d +-]+)$/i', trim($v), $m)) $mobile = preg_replace('/\D+/', '', $m[1]);
        }
        if (strcasecmp(trim($row['A'] ?? ''), 'Opening Balance') === 0) $opening = (float) ($row['B'] ?? 0);
        if (strcasecmp(trim($row['A'] ?? ''), 'Date') === 0 && stripos($row['C'] ?? '', 'Payment') !== false) { $header = $r; break; }
    }
    if ($header === null) throw new CreditBookError('Header row "Date | Notes | Payment | Credit | Balance" not found');

    $entries = [];
    foreach ($cells as $r => $row) {
        if ($r <= $header) continue;
        $date = credit_book_date($row['A'] ?? '');
        if ($date === null) continue;                       // "Current Balance" footer, blank rows
        $pay = round((float) ($row['C'] ?? 0), 2);
        $cr  = round((float) ($row['D'] ?? 0), 2);
        if ($pay == 0 && $cr == 0) continue;
        $entries[] = ['row' => $r, 'date' => $date, 'note' => trim(preg_replace('/\s*\n\s*/', '; ', trim($row['B'] ?? '')), '; '),
                      'payment' => $pay, 'credit' => $cr, 'sheet_balance' => isset($row['E']) && $row['E'] !== '' ? (float) $row['E'] : null];
    }
    $entries = array_reverse($entries);                      // the export is newest first
    // stable chronological order (same-day rows keep the sheet's order, bottom to top)
    $owed = -$opening;                                      // sheet balance: negative = customer owes us
    foreach ($entries as $e) {
        $owed = round($owed + $e['credit'] - $e['payment'], 2);
        if ($e['sheet_balance'] !== null && abs(-$owed - $e['sheet_balance']) > 0.01) {
            throw new CreditBookError(sprintf('Running balance does not match the sheet at row %d (%s): sheet %s, computed %s',
                $e['row'], $e['date'], $e['sheet_balance'], -$owed));
        }
    }
    if (!$entries) throw new CreditBookError('No entries found');
    return ['name' => $name, 'mobile' => $mobile, 'opening' => -$opening, 'entries' => $entries, 'balance' => $owed];
}

/** Next account receipt number for a date: ACC2026-27/1, /2 … (its own series; never touches the GST bill numbers). */
function next_account_receipt_no(string $date): string
{
    $base = 'ACC' . fin_year_full($date) . '/';
    $n = (int) scalar("SELECT MAX(CAST(SUBSTRING(invoice_no, ?) AS UNSIGNED)) FROM invoices WHERE invoice_no LIKE ?", [strlen($base) + 1, $base . '%']);
    return $base . ($n + 1);
}

/**
 * Create the customer and put the whole book on their account. $customer = customers row fields (name, phone, …).
 * Refuses when a customer with the same phone already exists (so it can't be imported twice).
 * Returns a summary; with $dryRun everything is rolled back.
 */
function credit_book_import(array $book, array $customer, ?int $userId = null, bool $dryRun = false, string $source = ''): array
{
    $phone = preg_replace('/\D+/', '', (string) ($customer['phone'] ?? ''));
    if ($phone !== '' && ($dup = one("SELECT id, name FROM customers WHERE RIGHT(REGEXP_REPLACE(COALESCE(phone,''), '[^0-9]', ''), 10) = RIGHT(?, 10)
                                         OR RIGHT(REGEXP_REPLACE(COALESCE(whatsapp,''), '[^0-9]', ''), 10) = RIGHT(?, 10)", [$phone, $phone]))) {
        throw new CreditBookError("A customer with phone $phone already exists: #{$dup['id']} {$dup['name']} — nothing imported");
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $custId = (int) insert('customers', $customer + ['opening_balance' => $book['opening'] ?? 0, 'active' => 1]);
        $note = 'Imported from credit book' . ($source !== '' ? ' (' . $source . ')' : '');

        // one account receipt per sale day
        $byDay = [];
        foreach ($book['entries'] as $e) if ($e['credit'] != 0) $byDay[$e['date']][] = $e;
        $receipts = [];   // [id, total] oldest first
        foreach ($byDay as $date => $lines) {
            $total = round(array_sum(array_column($lines, 'credit')), 2);
            $id = (int) insert('invoices', [
                'invoice_no' => next_account_receipt_no($date), 'invoice_type' => 'non_gst', 'account_only' => 1,
                'customer_id' => $custId, 'customer_name' => $customer['name'], 'customer_phone' => $phone ?: null,
                'invoice_date' => $date, 'subtotal' => $total, 'discount' => 0, 'taxable_value' => $total,
                'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'round_off' => 0, 'total' => $total, 'paid_amount' => 0,
                'payment_mode' => 'Credit', 'status' => 'unpaid', 'notes' => $note, 'created_by' => $userId, 'created_at' => $date . ' 12:00:00',
            ]);
            foreach ($lines as $l) {
                $desc = $l['note'] !== '' ? $l['note'] : 'Items (no details in credit book)';
                insert('invoice_items', ['invoice_id' => $id, 'item_id' => null, 'description' => mb_substr($desc, 0, 200),
                    'qty' => 1, 'rate' => $l['credit'], 'discount' => 0, 'gst_rate' => 0, 'taxable_amount' => $l['credit'], 'amount' => $l['credit']]);
            }
            $receipts[] = ['id' => $id, 'due' => $total];
        }

        // payments, allocated to the oldest receipt still due
        $pays = 0; $rows = 0; $k = 0;
        foreach ($book['entries'] as $e) {
            if ($e['payment'] == 0) continue;
            $parts = [];
            $disc = preg_match('/₹\s*([\d,]+(?:\.\d+)?)\s*discount/iu', $e['note'], $m) ? min($e['payment'], (float) str_replace(',', '', $m[1])) : 0.0;
            $mode = preg_match('/online|gpay|g pay|upi|phonepe|phone pe|paytm|bank|neft|imps/i', $e['note']) ? 'UPI' : 'Cash';
            if ($e['payment'] - $disc > 0.004) $parts[] = [round($e['payment'] - $disc, 2), $mode];
            if ($disc > 0) $parts[] = [$disc, 'Discount'];
            foreach ($parts as [$amt, $md]) {
                $pays++;
                $left = $amt;
                while ($left > 0.004) {
                    while ($k < count($receipts) && $receipts[$k]['due'] <= 0.004) $k++;
                    $rid = $k < count($receipts) ? $receipts[$k]['id'] : null;
                    $take = $rid ? round(min($left, $receipts[$k]['due']), 2) : $left;   // nothing due: advance on account
                    insert('customer_payments', ['customer_id' => $custId, 'invoice_id' => $rid, 'amount' => $take, 'mode' => $md,
                        'paid_on' => $e['date'], 'note' => mb_substr($e['note'] !== '' ? $e['note'] : 'Received', 0, 255),
                        'account_only' => 1, 'created_by' => $userId, 'created_at' => $e['date'] . ' 12:00:00']);
                    $rows++;
                    if ($rid) $receipts[$k]['due'] = round($receipts[$k]['due'] - $take, 2);
                    $left = round($left - $take, 2);
                }
            }
        }
        foreach ($receipts as $r) refresh_invoice_status($r['id']);

        $balance = customer_balance($custId);
        if (abs($balance - $book['balance']) > 0.01) {
            throw new CreditBookError("Balance after import is $balance but the credit book says {$book['balance']} — nothing imported");
        }
        $summary = ['customer_id' => $custId, 'receipts' => count($receipts), 'lines' => array_sum(array_map('count', $byDay)),
                    'sales' => round(array_sum(array_column($book['entries'], 'credit')), 2),
                    'payments' => $pays, 'payment_rows' => $rows, 'received' => round(array_sum(array_column($book['entries'], 'payment')), 2),
                    'balance' => $balance,
                    'unpaid_receipts' => (int) scalar("SELECT COUNT(*) FROM invoices WHERE customer_id = ? AND status <> 'paid'", [$custId])];
        $dryRun ? $pdo->rollBack() : $pdo->commit();
        return $summary;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
