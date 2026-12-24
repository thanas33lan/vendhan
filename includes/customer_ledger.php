<?php
require_once __DIR__ . '/customer_goods.php';
require_once __DIR__ . '/credit_notes.php';
/**
 * Customer ledger statement for a date range: opening balance, dated debit/credit rows with running
 * balance, and closing balance. Used by customers/view.php and the statement PDF (customers/statement_pdf.php).
 *
 * Debits  = bills (invoices.total, on invoice_date).
 * Credits = amount paid at billing (invoices.paid_amount, on invoice_date) + later collections (customer_payments)
 *           + goods the customer gave us (customer_goods) + goods brought back (credit_notes). Money paid out to the customer is a negative payment = debit.
 * Opening = customers.opening_balance + everything dated before $from.
 */

function customer_ledger(int $customerId, string $from, string $to): array
{
    $c = one("SELECT * FROM customers WHERE id = ?", [$customerId]);
    if (!$c) throw new RuntimeException("Customer $customerId not found");
    $f = $from ?: '1000-01-01';
    $t = $to ?: '9999-12-31';

    $opening = (float) $c['opening_balance'];
    if ($from) {
        $P = [$customerId, $from];
        $opening += (float) scalar("SELECT COALESCE(SUM(total - paid_amount),0) FROM invoices WHERE customer_id = ? AND invoice_date < ?", $P)
                  - (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE customer_id = ? AND paid_on < ?", $P)
                  - (float) scalar("SELECT COALESCE(SUM(total),0) FROM customer_goods WHERE customer_id = ? AND entry_date < ?", $P)
                  - customer_credited($customerId, $from);
    }

    $rows = [];
    foreach (all("SELECT id, invoice_no, invoice_date, total, paid_amount, payment_mode FROM invoices
                  WHERE customer_id = ? AND invoice_date BETWEEN ? AND ? ORDER BY invoice_date, id", [$customerId, $f, $t]) as $i) {
        $rows[] = ['date' => $i['invoice_date'], 'k' => 0, 'id' => (int) $i['id'], 'type' => 'bill', 'invoice_id' => (int) $i['id'],
                   'ref' => $i['invoice_no'], 'particulars' => 'Sales bill', 'debit' => (float) $i['total'], 'credit' => 0.0];
        if (abs((float) $i['paid_amount']) > 0.004) {
            $rows[] = ['date' => $i['invoice_date'], 'k' => 1, 'id' => (int) $i['id'], 'type' => 'paid_at_bill', 'invoice_id' => (int) $i['id'],
                       'ref' => $i['invoice_no'], 'particulars' => 'Paid at billing', 'debit' => 0.0, 'credit' => (float) $i['paid_amount'], 'mode' => $i['payment_mode'] === 'Credit' ? '' : (string) $i['payment_mode']];
        }
    }
    foreach (all("SELECT p.*, i.invoice_no FROM customer_payments p LEFT JOIN invoices i ON i.id = p.invoice_id
                  WHERE p.customer_id = ? AND p.paid_on BETWEEN ? AND ? ORDER BY p.paid_on, p.id", [$customerId, $f, $t]) as $p) {
        $part = 'Payment received' . ($p['mode'] ? ' (' . $p['mode'] . ')' : '');
        if ($p['note'] && $p['note'] !== 'Against ' . $p['invoice_no']) $part .= ' – ' . $p['note'];
        $rows[] = ['date' => $p['paid_on'], 'k' => 2, 'id' => (int) $p['id'], 'type' => 'payment', 'invoice_id' => $p['invoice_id'] ? (int) $p['invoice_id'] : null,
                   'ref' => $p['invoice_no'] ?: '', 'particulars' => $part, 'debit' => 0.0, 'credit' => (float) $p['amount'],
                   'mode' => $p['mode'], 'note' => $p['note'], 'at' => $p['created_at']];
    }
    foreach (all("SELECT * FROM customer_goods WHERE customer_id = ? AND entry_date BETWEEN ? AND ? ORDER BY entry_date, id", [$customerId, $f, $t]) as $g) {
        $part = 'Goods received – ' . customer_goods_summary((int) $g['id']) . ($g['note'] ? ' (' . $g['note'] . ')' : '');
        $rows[] = ['date' => $g['entry_date'], 'k' => 3, 'id' => (int) $g['id'], 'type' => 'goods', 'invoice_id' => null,
                   'ref' => $g['entry_no'], 'particulars' => $part, 'debit' => 0.0, 'credit' => (float) $g['total']];
    }
    if (credit_notes_ready()) {
        foreach (all("SELECT cn.*, i.invoice_no FROM credit_notes cn LEFT JOIN invoices i ON i.id = cn.invoice_id
                      WHERE cn.customer_id = ? AND cn.note_date BETWEEN ? AND ? ORDER BY cn.note_date, cn.id", [$customerId, $f, $t]) as $n) {
            $part = 'Sales return – ' . credit_note_summary((int) $n['id']) . ($n['invoice_no'] ? ' (bill ' . $n['invoice_no'] . ')' : '');
            $rows[] = ['date' => $n['note_date'], 'k' => 4, 'id' => (int) $n['id'], 'type' => 'credit_note', 'invoice_id' => $n['invoice_id'] ? (int) $n['invoice_id'] : null,
                       'ref' => $n['note_no'], 'particulars' => $part, 'debit' => 0.0, 'credit' => (float) $n['total']];
        }
    }
    usort($rows, fn($a, $b) => [$a['date'], $a['k'], $a['id']] <=> [$b['date'], $b['k'], $b['id']]);

    $bal = $opening;
    $debit = $credit = 0.0;
    foreach ($rows as &$r) {
        // Negative entries go to the other column: refund paid out to the customer = debit, negative bill (return) = credit.
        if ($r['credit'] < 0) {
            [$r['debit'], $r['credit']] = [-$r['credit'], 0.0];
            $r['particulars'] = preg_replace('/^Payment received/', 'Paid to customer', $r['particulars']);
        } elseif ($r['debit'] < 0) {
            [$r['credit'], $r['debit']] = [-$r['debit'], 0.0];
        }
        $bal += $r['debit'] - $r['credit'];
        $r['balance'] = round($bal, 2);
        $debit += $r['debit'];
        $credit += $r['credit'];
    }
    unset($r);

    return ['customer' => $c, 'from' => $from, 'to' => $to, 'opening' => round($opening, 2), 'rows' => $rows,
            'debit' => round($debit, 2), 'credit' => round($credit, 2), 'closing' => round($bal, 2)];
}

/**
 * One day's account summary for the WhatsApp due-reminder image:
 * opening balance (before $date), that day's bill items and total, amount received that day, balance at the end of the day.
 */
function customer_day_summary(int $customerId, string $date): array
{
    $L = customer_ledger($customerId, $date, $date);
    $items = all("SELECT i.invoice_no, ii.description, ii.qty, ii.amount FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                  WHERE i.customer_id = ? AND i.invoice_date = ? ORDER BY i.id, ii.id", [$customerId, $date]);
    $billTotal = (float) scalar("SELECT COALESCE(SUM(total), 0) FROM invoices WHERE customer_id = ? AND invoice_date = ?", [$customerId, $date]);
    $itemSum = array_sum(array_map(fn($r) => (float) $r['amount'], $items));
    return [
        'date'     => $date,
        'opening'  => $L['opening'],
        'items'    => array_map(fn($r) => ['bill' => $r['invoice_no'], 'name' => $r['description'],
                                           'qty' => rtrim(rtrim((string) $r['qty'], '0'), '.'), 'amount' => round((float) $r['amount'], 2)], $items),
        'round_off'=> round($billTotal - $itemSum, 2),   // bills are rounded to the rupee
        'sales'    => round($billTotal, 2),
        'received' => $L['credit'],
        'balance'  => $L['closing'],
    ];
}

/**
 * Day-wise timeline for the WhatsApp due-reminder image: pending balance before $from, then every sale ("given")
 * and payment ("received") from $from to $to in the order they happened, each with the running amount due.
 * Payment rows that were only split across bills (same date, time, mode and note) are shown as one payment.
 */
function customer_timeline(int $customerId, string $from, string $to): array
{
    $L = customer_ledger($customerId, $from, $to);
    $time = function (?string $created, $accountOnly): string {
        // imported entries (credit book / old software) have no real time of day
        if (!$created || $accountOnly || in_array(substr($created, 11), ['00:00:00', ''], true)) return '';
        return date('h:i A', strtotime($created));
    };
    $ev = [];
    foreach ($L['rows'] as $n => $r) {
        $sale = $r['debit'] > 0;
        $e = ['date' => $r['date'], 'kind' => $sale ? 'sale' : 'received', 'amount' => $sale ? $r['debit'] : $r['credit'],
              'ref' => $r['ref'], 'note' => '', 'time' => '', 'sort' => '', 'n' => $n];
        if ($r['type'] === 'credit_note') {
            $n = one("SELECT created_at FROM credit_notes WHERE id = ?", [$r['id']]);
            $e['note'] = 'Returned: ' . credit_note_summary($r['id']);
            $e['time'] = $time($n['created_at'], 0);
            $e['sort'] = (string) $n['created_at'];
        } elseif ($r['type'] === 'goods') {
            $g = one("SELECT created_at FROM customer_goods WHERE id = ?", [$r['id']]);
            $e['note'] = 'Goods: ' . customer_goods_summary($r['id']);
            $e['time'] = $time($g['created_at'], 0);
            $e['sort'] = (string) $g['created_at'];
        } elseif ($r['type'] === 'payment') {
            $p = one("SELECT created_at, account_only, mode, note FROM customer_payments WHERE id = ?", [$r['id']]);
            $note = trim((string) $p['note']);
            if (($r['ref'] !== '' && $note === 'Against ' . $r['ref']) || $note === 'Received') $note = '';
            $e['note'] = $sale ? 'Paid to customer' . ($note !== '' ? ' – ' . $note : '') : ($note !== '' ? $note : (string) $p['mode']);
            $e['mode'] = (string) $p['mode'];
            $e['time'] = $time($p['created_at'], $p['account_only']);
            $e['sort'] = (string) $p['created_at'];
        } else {
            $i = one("SELECT created_at, account_only, payment_mode FROM invoices WHERE id = ?", [$r['invoice_id']]);
            if ($r['type'] === 'bill') {
                $items = all("SELECT description, qty FROM invoice_items WHERE invoice_id = ? ORDER BY id", [$r['invoice_id']]);
                $e['note'] = implode(', ', array_map(fn($x) => $x['description'] . ((float) $x['qty'] != 1 ? ' ×' . rtrim(rtrim((string) $x['qty'], '0'), '.') : ''), $items));
            } else {
                $e['note'] = 'Paid at billing' . ($i['payment_mode'] ? ' (' . $i['payment_mode'] . ')' : '');
            }
            $e['time'] = $time($i['created_at'], $i['account_only']);
            $e['sort'] = (string) $i['created_at'];
        }
        // one payment split over several bills -> one entry
        $prev = $ev ? $ev[count($ev) - 1] : null;
        if ($r['type'] === 'payment' && $prev && ($prev['payment'] ?? false) && $prev['kind'] === $e['kind'] && $prev['date'] === $e['date']
            && $prev['sort'] === $e['sort'] && $prev['note'] === $e['note']) {
            $ev[count($ev) - 1]['amount'] = round($prev['amount'] + $e['amount'], 2);
            continue;
        }
        $e['payment'] = $r['type'] === 'payment';
        $ev[] = $e;
    }
    // in the order they happened that day (sale at 9 PM after a payment at noon)
    usort($ev, fn($a, $b) => [$a['date'], substr($a['sort'], 0, 10) === $a['date'] ? $a['sort'] : '', $a['n']]
                          <=> [$b['date'], substr($b['sort'], 0, 10) === $b['date'] ? $b['sort'] : '', $b['n']]);
    $due = $L['opening'];
    $sales = $received = 0.0;
    foreach ($ev as &$e) {
        $due = round($due + ($e['kind'] === 'sale' ? $e['amount'] : -$e['amount']), 2);
        $e['due'] = $due;
        if ($e['kind'] === 'sale') $sales += $e['amount']; else $received += $e['amount'];
        unset($e['sort'], $e['n'], $e['payment']);
    }
    unset($e);
    return ['from' => $from, 'to' => $to, 'opening' => $L['opening'], 'events' => $ev,
            'sales' => round($sales, 2), 'received' => round($received, 2), 'balance' => $L['closing']];
}

/** "1,234.50 Dr" / "1,234.50 Cr" */
function drcr($n): string
{
    return money(abs($n)) . (abs($n) < 0.005 ? '' : ($n > 0 ? ' Dr' : ' Cr'));
}

function customer_statement_pdf_name(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';
    $d = fn($x) => strtolower(date('d_M_Y', strtotime($x)));
    $span = $L['from'] ? $d($L['from']) . '_to_' . $d($L['to'] ?: today()) : 'upto_' . $d($L['to'] ?: today());
    return pdf_slug($L['customer']['name']) . '_statement_' . $span . '.pdf';
}

function customer_statement_pdf_bytes(array $L): string
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';   // dompdf autoload + pdf_image_uri()
    $c    = $L['customer'];
    $logo = pdf_image_uri(APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/'), 300);
    $addr = trim(preg_replace('/\s*\n\s*/', ', ', (string) setting('company_address', '')));
    $ph   = setting('company_phone', '');
    $mail = setting('company_email', '');
    $gstin = setting('company_gstin', '');
    $d = fn($x) => date('d-M-Y', strtotime($x));
    $ta = function_exists('bill_lang') && bill_lang() === 'ta';   // Tamil statement (lines with dates; the rest via pdf_lang_html)
    $bl = function_exists('bill_lang') ? bill_lang() : 'en';
    $period = !$L['from'] && !$L['to'] ? ($ta ? $d(today()) . ' வரையிலான அனைத்து பரிவர்த்தனைகள்' : lang_doc_tr($bl, 'All transactions up to {date}', ['date' => $d(today())]))
        : ($ta ? ($L['from'] ? $d($L['from']) : 'தொடக்கம்') . ' முதல் ' . $d($L['to'] ?: today()) . ' வரை'
               : ($bl === 'en' ? ($L['from'] ? $d($L['from']) : 'Start') . '  to  ' . $d($L['to'] ?: today())
                               : lang_doc_tr($bl, '{from} to {to}', ['from' => $L['from'] ? $d($L['from']) : lang_doc_tr($bl, 'Start'), 'to' => $d($L['to'] ?: today())])));
    $asOn = $d($L['to'] && $L['to'] < today() ? $L['to'] : today());

    ob_start(); ?>
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 26pt 26pt 38pt 26pt; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2937; margin: 0; line-height: 1.35; }
  table { border-collapse: collapse; width: 100%; }
  td, th { padding: 0; vertical-align: top; }
  .r { text-align: right; } .b { font-weight: bold; } .navy { color: #1e3a8a; } .muted { color: #6b7280; }
  .co { font-size: 16pt; font-weight: bold; color: #1e3a8a; }
  .doc-title { background: #1e3a8a; color: #fff; font-size: 11pt; font-weight: bold; letter-spacing: 1.2pt; text-align: center; padding: 6pt 0; }
  .accent { height: 3pt; background: #2b8fcb; margin: 8pt 0; }
  .box { border: 0.75pt solid #cbd5e1; padding: 6pt 8pt; }
  .lbl { font-size: 6.8pt; letter-spacing: .6pt; text-transform: uppercase; color: #6b7280; font-weight: bold; }
  .sum td { border: 0.75pt solid #cbd5e1; padding: 5pt 7pt; width: 25%; }
  .sum .v { font-size: 10pt; font-weight: bold; margin-top: 2pt; }
  .dr { color: #b91c1c; } .cr { color: #15803d; }
</style></head>
<body>
  <table>
    <tr>
      <td style="width:62pt; vertical-align:middle"><?php if ($logo): ?><img src="<?= $logo ?>" style="width:56pt"><?php endif; ?></td>
      <td style="padding-left:6pt; vertical-align:middle">
        <div class="co"><?= e(strtoupper(company_name())) ?></div>
        <div style="font-size:7.6pt; color:#374151">
          <?= e($addr) ?><br>
          <?php if ($ph): ?>Ph: <?= e($ph) ?><?php endif; ?><?php if ($ph && $mail): ?> &nbsp;|&nbsp; <?php endif; ?><?= e($mail) ?>
          <?php if ($gstin): ?><br><b class="navy">GSTIN: <?= e($gstin) ?></b><?php endif; ?>
        </div>
      </td>
      <td style="width:170pt; vertical-align:middle">
        <div class="doc-title">ACCOUNT STATEMENT</div>
        <div style="text-align:center; font-size:7.4pt; padding-top:4pt"><?= e($period) ?></div>
      </td>
    </tr>
  </table>
  <div class="accent"></div>

  <table>
    <tr>
      <td style="width:55%; padding-right:6pt"><div class="box">
        <div class="lbl">Customer</div>
        <div class="b" style="font-size:9.5pt; color:#111827; margin-top:2pt"><?= e(strtoupper($c['name'])) ?></div>
        <?php if (trim((string) $c['legal_name']) !== '' && strcasecmp(trim($c['legal_name']), $c['name']) !== 0): ?><div>Legal Name: <b><?= e($c['legal_name']) ?></b></div><?php endif; ?>
        <?php if (trim((string) $c['address']) !== ''): ?><div><?= nl2br(e(trim($c['address']))) ?></div><?php endif; ?>
        <?php if ($c['phone']): ?><div>Ph: <?= e($c['phone']) ?></div><?php endif; ?>
        <?php if ($c['gstin']): ?><div>GSTIN: <b class="navy"><?= e($c['gstin']) ?></b></div><?php endif; ?>
        <?php require_once __DIR__ . '/vehicles.php'; $vs = array_column(customer_vehicles((int) $c['id']), 'vehicle_no'); ?>
        <?php if ($vs): ?><div>Vehicle<?= count($vs) > 1 ? 's' : '' ?>: <?= e(implode(', ', $vs)) ?></div><?php endif; ?>
      </div></td>
      <td><div class="box">
        <div class="lbl">Statement Date</div><div class="b" style="margin-top:2pt"><?= $d(today()) ?></div>
        <div class="lbl" style="margin-top:5pt"><?= $ta ? $asOn . ' அன்று நிலுவை' : 'Balance as on ' . $asOn ?></div>
        <div class="b <?= $L['closing'] > 0.005 ? 'dr' : 'cr' ?>" style="font-size:12pt; margin-top:2pt">Rs. <?= drcr($L['closing']) ?></div>
      </div></td>
    </tr>
  </table>

  <table class="sum" style="margin-top:8pt">
    <tr>
      <td><div class="lbl">Opening Balance</div><div class="v"><?= drcr($L['opening']) ?></div></td>
      <td><div class="lbl">Total Debit (bills, paid out)</div><div class="v dr"><?= money($L['debit']) ?></div></td>
      <td><div class="lbl">Total Credit (received, goods)</div><div class="v cr"><?= money($L['credit']) ?></div></td>
      <td><div class="lbl">Closing Balance</div><div class="v"><?= drcr($L['closing']) ?></div></td>
    </tr>
  </table>

  <?php require_once __DIR__ . '/statement_model.php'; echo statement_table_html($L, 'drcr', $bl); ?>

  <div style="margin-top:10pt; font-size:6.8pt; color:#6b7280"><?php if ($ta): ?>Dr = வாடிக்கையாளர் செலுத்த வேண்டியது &nbsp;·&nbsp; Cr = முன்பணம் / கூடுதலாகச் செலுத்தியது.
    இது கணினி மூலம் உருவாக்கப்பட்ட அறிக்கை.<?php else: ?>Dr = amount due from customer &nbsp;·&nbsp; Cr = advance / excess paid.
    This is a computer generated statement.<?php endif; ?></div>
</body></html>
<?php
    $pdf = invoice_pdf_render(pdf_lang_html(ob_get_clean()));   // Tamil when picked (includes/pdf_lang.php)
    $canvas = $pdf->getCanvas();
    $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
    $canvas->page_text($canvas->get_width() - 98, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 6.5, [0.42, 0.45, 0.5]);
    return $pdf->output();
}

/**
 * Record money received from (or, negative, paid to) a customer — the one way a "Receive payment" is saved: the website
 * ledger page, the app and verified route collections. $at = 'H:i:s' of the payment (default now). Returns the payment id.
 */
function customer_payment_receive(int $customerId, float $amount, string $mode, string $paidOn, ?int $invoiceId, ?string $note, int $by, ?string $at = null, int $acc = 0): int   // $acc: the bank account or merchant QR it went into (0 = by the mode)
{
    $payId = (int) insert('customer_payments', [
        'customer_id' => $customerId,
        'invoice_id'  => $invoiceId ?: null,
        'amount'      => round($amount, 2),
        'mode'        => $mode !== '' ? $mode : 'Cash',
        'paid_on'     => $paidOn,
        'note'        => ($note = mb_substr(trim((string) $note), 0, 255)) !== '' ? $note : null,
        'created_by'  => $by ?: null,
        'created_at'  => $paidOn . ' ' . ($at ?: date('H:i:s')),   // time of the payment (payments list, due reminder picture)
    ]);
    if ($acc > 0) { require_once __DIR__ . '/books.php'; pay_account_set('customer_payments', $payId, $acc); }
    if ($invoiceId) {
        refresh_invoice_status($invoiceId);
        q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$invoiceId]);   // a back-dated time must still rebuild the saved bill PDF
    }
    return $payId;
}

/** A bill's payment mode as a payment's mode. */
function payment_mode_of_bill(?string $mode): string { return ['Credit' => 'Cash', 'Bank Transfer' => 'Bank', '' => 'Cash'][(string) $mode] ?? (string) $mode; }

/**
 * Money taken while billing: for this bill ($for 'bill', the default) or for the old dues first ($for 'old').
 * Call BEFORE the bill is saved (the balance must not have it yet). Returns [paid on the bill, taken to the old dues];
 * give the second to bill_extra_paid() as $oldFirst once the bill is saved.
 */
function bill_paid_split(?int $customerId, float $given, float $billTotal, string $for): array
{
    require_once __DIR__ . '/day_bill.php';
    $old = 0.0;
    if ($for === 'old' && $customerId && $given > 0 && $customerId !== direct_customer_id()) $old = round(min($given, max(0.0, customer_balance($customerId))), 2);
    return [round(min($given - $old, $billTotal), 2), $old];
}

/**
 * The customer gave more than the new bill ("₹2,000 for a ₹1,000 bill, old due ₹4,000"): the bill is paid in full and the
 * extra is a payment on account against the old balance, up to what they owe. Call after the bill is saved, inside its
 * transaction. Returns messages for the person billing: what went to the old balance, and what was more than everything owed
 * (not recorded: change to give back, or an advance to enter with Receive payment).
 */
function bill_extra_paid(?int $customerId, float $given, float $billTotal, ?string $mode, string $date, string $invNo, int $by, float $oldFirst = 0.0, bool $keep = false, int $acc = 0): array   // $keep: money already in the bank or UPI — what is over stays as the customer's advance
{
    if ($oldFirst >= 0.01) {   // "received for old dues" (bill_paid_split): that part first, on account
        customer_payment_receive((int) $customerId, $oldFirst, payment_mode_of_bill($mode), $date, null, 'Old dues, paid with bill ' . $invNo, $by, null, $acc);
        return [inr($oldFirst) . ' was taken to the old dues. Balance now: ' . inr(max(0, customer_balance((int) $customerId))) . '.',
                ...bill_extra_paid($customerId, round($given - $oldFirst, 2), $billTotal, $mode, $date, $invNo, $by, 0.0, $keep, $acc)];
    }
    $extra = round($given - $billTotal, 2);
    if ($extra < 0.01) return [];
    require_once __DIR__ . '/day_bill.php';
    $known = $customerId && $customerId !== direct_customer_id();
    if ($known && $keep) {
        customer_payment_receive($customerId, $extra, payment_mode_of_bill($mode), $date, null, 'Extra paid with bill ' . $invNo, $by, null, $acc);
        $b = customer_balance($customerId);
        return [inr($extra) . ' more than the bill is kept in the account. ' . ($b < -0.009 ? 'Advance now: ' : 'Balance now: ') . inr(abs($b)) . '.'];
    }
    $old = $known ? min($extra, max(0.0, customer_balance($customerId))) : 0.0;   // the bill itself is paid: what is left is the old due
    $msg = [];
    if ($old >= 0.01) {
        customer_payment_receive($customerId, $old, payment_mode_of_bill($mode), $date, null, 'Extra paid with bill ' . $invNo, $by, null, $acc);
        $msg[] = inr($old) . ' extra was taken to the old balance. Balance now: ' . inr(max(0, customer_balance($customerId))) . '.';
    }
    $left = round($extra - $old, 2);
    if ($left >= 0.01) $msg[] = inr($left) . ' is more than ' . ($known ? 'everything owed' : 'the bill') . ' and was not recorded. Give it back as change'
        . ($known ? ', or enter it with Receive payment to keep it as an advance.' : '.');
    return $msg;
}

/**
 * The customer's account around one bill, as it is written on a bill book: ['old' => balance before it, 'bill' => its total, 'sub' => both,
 * 'got' => money received with it (on the bill, for the old balance, and collected later against it), 'balance' => what is left,
 * 'now' => the balance today with everything after it]. Null for a walk-in. + = they owe us, − = advance.
 */
function bill_account(array $inv): ?array
{
    require_once __DIR__ . '/day_bill.php';
    $cid = (int) $inv['customer_id'];
    if (!$cid || $cid === direct_customer_id()) return null;
    $id = (int) $inv['id']; $d = $inv['invoice_date']; $no = $inv['invoice_no'];
    $old = customer_ledger($cid, $d, $d)['opening'];
    // the same day, before this bill: earlier bills, and money / goods / returns entered before it
    $old += (float) scalar("SELECT COALESCE(SUM(total - paid_amount), 0) FROM invoices WHERE customer_id = ? AND invoice_date = ? AND id < ?", [$cid, $d, $id]);
    $with = ['Extra paid with bill ' . $no, 'Old dues, paid with bill ' . $no];
    if (substr((string) $inv['created_at'], 0, 10) === $d) {
        $at = $inv['created_at'];
        $old -= (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE customer_id = ? AND paid_on = ? AND created_at < ? AND COALESCE(invoice_id, 0) <> ? AND COALESCE(note, '') NOT IN (?, ?)", [$cid, $d, $at, $id, ...$with]);
        $old -= (float) scalar("SELECT COALESCE(SUM(total), 0) FROM customer_goods WHERE customer_id = ? AND entry_date = ? AND created_at < ?", [$cid, $d, $at]);
        if (credit_notes_ready()) $old -= (float) scalar("SELECT COALESCE(SUM(total), 0) FROM credit_notes WHERE customer_id = ? AND note_date = ? AND created_at < ? AND COALESCE(invoice_id, 0) <> ?", [$cid, $d, $at, $id]);
    }
    $got = invoice_paid_total($id) + (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE customer_id = ? AND invoice_id IS NULL AND note IN (?, ?)", [$cid, ...$with]);
    $total = (float) $inv['total'];
    return ['old' => round($old, 2), 'bill' => round($total, 2), 'sub' => round($old + $total, 2), 'got' => round($got, 2),
            'balance' => round($old + $total - $got, 2), 'now' => round(customer_balance($cid), 2),
            'rc' => bill_receipt_nos($inv)];
}

/**
 * Receipt numbers of the money received with / against a bill, for "Payment receipt" beside the bill number: "RC-B12" = paid at
 * billing (kept on the bill itself: B + the bill's id), "RC-345" = a payment entry, as in the statement. '' = no money.
 */
function bill_receipt_nos(array $inv): string
{
    $id = (int) $inv['id']; $no = $inv['invoice_no'];
    $r = (float) $inv['paid_amount'] > 0.004 ? ['RC-B' . $id] : [];
    foreach (all("SELECT id FROM customer_payments WHERE amount > 0 AND (invoice_id = ? OR (customer_id = ? AND invoice_id IS NULL AND note IN (?, ?))) ORDER BY id",
        [$id, (int) $inv['customer_id'], 'Extra paid with bill ' . $no, 'Old dues, paid with bill ' . $no]) as $p) $r[] = 'RC-' . $p['id'];
    return count($r) > 3 ? implode(', ', array_slice($r, 0, 3)) . ' +' . (count($r) - 3) : implode(', ', $r);
}

/**
 * One customer payment for its receipt (app picture + website print): what they owed before it, what was received,
 * and what is left after it — the ledger's running balance at that payment. Null when not found.
 * Balance: + = still to pay us, − = advance with us.
 */
function customer_payment_slip(int $payId): ?array
{
    $p = one("SELECT p.*, c.name customer, c.phone, c.whatsapp, i.invoice_no FROM customer_payments p JOIN customers c ON c.id = p.customer_id
              LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?", [$payId]);
    if (!$p) return null;
    $after = null;
    foreach (customer_ledger((int) $p['customer_id'], '', '')['rows'] as $r) if ($r['type'] === 'payment' && $r['id'] === (int) $p['id']) { $after = round((float) $r['balance'], 2); break; }
    $after = $after ?? round(customer_balance((int) $p['customer_id']), 2);
    $amt = round((float) $p['amount'], 2);
    $wa = preg_replace('/\D+/', '', (string) ($p['whatsapp'] ?: $p['phone']));
    if (strlen($wa) === 10) $wa = '91' . $wa;
    $time = $p['created_at'] ? date('h:i A', strtotime($p['created_at'])) : '';
    return ['id' => (int) $p['id'], 'no' => 'RC-' . $p['id'], 'date' => $p['paid_on'], 'time' => $time, 'amount' => abs($amt), 'refund' => $amt < 0,
            'mode' => (string) $p['mode'], 'bill_no' => (string) ($p['invoice_no'] ?? ''), 'invoice_id' => $p['invoice_id'] ? (int) $p['invoice_id'] : null, 'note' => (string) $p['note'],
            'customer_id' => (int) $p['customer_id'], 'customer' => $p['customer'], 'phone' => (string) ($p['whatsapp'] ?: $p['phone']),
            'wa' => strlen($wa) >= 11 ? $wa : '', 'before' => round($after + $amt, 2), 'balance' => $after];
}

/** WhatsApp text of a payment receipt; what is in it: Settings → WhatsApp messages → Collection. '' when switched off. */
function customer_payment_slip_text(array $sl, string $shop, string $lang = 'en'): string
{
    require_once __DIR__ . '/wa_messages.php';
    $rs = fn($n) => 'Rs. ' . wa_money(abs($n));
    $when = date('d-M-Y', strtotime($sl['date'])) . ($sl['time'] ? ' ' . $sl['time'] : '');
    $bal = fn($n, $ta) => $n > 0.5 ? ($ta ? 'நிலுவை: ' : 'Balance due: ') . $rs($n) : ($n < -0.5 ? ($ta ? 'எங்களிடம் முன்பணம்: ' : 'Advance with us: ') . $rs($n) : ($ta ? 'கணக்கு முடிந்தது ✓' : 'Account settled ✓'));
    if ($lang === 'ta') $L = ['அன்புள்ள ' . $sl['customer'] . ',', $shop . ' — பணம் பெற்ற ரசீது', ' ' . $sl['no'], $when,
        'முந்தைய ' . $bal($sl['before'], true), 'பெற்றது: ' . $rs($sl['amount']) . ' (' . $sl['mode'] . ')', 'இப்போது ' . $bal($sl['balance'], true), 'நன்றி!'];
    elseif ($lang !== 'en') {   // any other language: the same lines from the language's words (includes/lang_world.php)
        $T = fn($en, $v = []) => lang_doc_tr($lang, $en, $v);
        $b = fn($n) => $n > 0.5 ? $T('Balance due: {amount}', ['amount' => $rs($n)]) : ($n < -0.5 ? $T('Advance with us: {amount}', ['amount' => $rs($n)]) : $T('Account settled ✓'));
        $L = [$T('Dear {name},', ['name' => $sl['customer']]), $T('{shop} — payment receipt {no}', ['shop' => $shop, 'no' => wa_msg('collection')['p']['no'] ? $sl['no'] : '']), '', $when,
            $T('Before: {balance}', ['balance' => $b($sl['before'])]),
            $T($sl['refund'] ? 'Refunded: {amount} ({mode})' : 'Received: {amount} ({mode})', ['amount' => $rs($sl['amount']), 'mode' => $T($sl['mode'])]) . ($sl['bill_no'] ? ' ' . $T('against bill {no}', ['no' => $sl['bill_no']]) : ''),
            $T('Now: {balance}', ['balance' => $b($sl['balance'])]), $T('Thank you!')];
    } else $L = ['Dear ' . $sl['customer'] . ',', $shop . ' — payment receipt', ' ' . $sl['no'], $when,
        'Old ' . lcfirst($bal($sl['before'], false)), ($sl['refund'] ? 'Refunded: ' : 'Received: ') . $rs($sl['amount']) . ' (' . $sl['mode'] . ')' . ($sl['bill_no'] ? ' against ' . $sl['bill_no'] : ''),
        'Now ' . lcfirst($bal($sl['balance'], false)), 'Thank you!'];
    return wa_msg_text('collection', [['greet', $L[0]], ['', rtrim($L[1] . (wa_msg('collection')['p']['no'] ? $L[2] : ''))], ['date', $L[3]], ['old', $L[4]], ['', $L[5]], ['bal', '*' . $L[6] . '*'], ['thanks', $L[7]]]);   // bold: the balance, as on a bill
}
