<?php
/**
 * The ledger look of account statements (PDFs of customers and suppliers, the statement picture in the app):
 * Date | Voucher no. | Particulars | Debit | Credit | Balance Dr / Cr. A day's date is written once and its balance once, after its last
 * entry; one payment split over several bills is one line ("Ag. 132, 292").
 */

/** Rows from customer_ledger() / supplier_ledger(): [['date' => '' when same as above, 'voucher', 'text', 'debit', 'credit', 'balance' => null inside a day, 'new' => first of its day]]. */
function statement_rows(array $L, string $lang = 'en'): array
{
    $cust = isset($L['customer']);
    $T = fn(string $s) => $lang === 'en' ? $s : lang_doc_tr($lang, $s);
    $mode = fn($r) => trim((string) ($r['mode'] ?? '')) !== '' ? ' (' . $T((string) $r['mode']) . ')' : '';
    $out = []; $prev = null;
    foreach ($L['rows'] as $r) {
        $ref = (string) ($r['ref'] ?? ''); $v = ''; $ag = []; $note = '';
        switch ($r['type']) {
            case 'bill': $text = $T('Bill No.') . ' ' . $ref; break;
            case 'paid_at_bill': $v = 'RC-B' . $r['id']; $text = $T('Received') . $mode($r); $ag = [$ref]; break;
            case 'payment':
                $in = $cust ? $r['credit'] > 0 : $r['credit'] > 0;   // money to us
                $v = ($cust ? 'RC-' : 'SP-') . $r['id'];
                $text = $T($in ? 'Received' : 'Paid') . $mode($r);
                if ($ref !== '') $ag = [$ref];
                $note = trim((string) ($r['note'] ?? ''));
                if ($note === 'Against ' . $ref || in_array($note, ['Received', 'Paid with purchase entry'], true)) $note = '';
                break;
            case 'purchase': $text = $T('Bill No.') . ' ' . $ref . preg_replace('/^Purchase/', '', $r['particulars']); break;
            case 'credit_note': $v = $ref; $text = 'C/N ' . preg_replace('/^Sales return – /u', '', $r['particulars']); break;
            default: $v = $ref; $text = (string) $r['particulars'];   // goods, returns
        }
        $at = (string) ($r['at'] ?? '');
        $same = $prev && $ag && $r['type'] === 'payment' && $prev['type'] === 'payment' && $prev['ag'] && $at !== '' && $prev['at'] === $at
            && $prev['day'] === $r['date'] && $prev['head'] === $text && $prev['note'] === $note && ($prev['debit'] > 0) === ($r['debit'] > 0);
        if ($same) {   // one payment split over bills
            $i = count($out) - 1;
            $out[$i]['debit'] = round($out[$i]['debit'] + $r['debit'], 2); $out[$i]['credit'] = round($out[$i]['credit'] + $r['credit'], 2);
            $out[$i]['balance'] = $r['balance']; $out[$i]['ag'][] = $ag[0];
        } else $out[] = ['type' => $r['type'], 'day' => $r['date'], 'at' => $at, 'head' => $text, 'note' => $note, 'ag' => $ag, 'voucher' => $v,
                         'debit' => (float) $r['debit'], 'credit' => (float) $r['credit'], 'balance' => (float) $r['balance']];
        $prev = $out[count($out) - 1];
    }
    $rows = [];
    foreach ($out as $i => $r) {
        $first = !$i || $out[$i - 1]['day'] !== $r['day'];
        $last = !isset($out[$i + 1]) || $out[$i + 1]['day'] !== $r['day'];
        $rows[] = ['date' => $first ? date('d-M-y', strtotime($r['day'])) : '', 'voucher' => $r['voucher'], 'new' => $first,
                   'text' => $r['head'] . ($r['ag'] ? ' Ag. ' . implode(', ', array_unique($r['ag'])) : '') . ($r['note'] !== '' ? ' – ' . $r['note'] : ''),
                   'debit' => round($r['debit'], 2), 'credit' => round($r['credit'], 2), 'balance' => $last ? round($r['balance'], 2) : null];
    }
    return $rows;
}

/** The table of the PDFs. $bal = fn(number): "1,234.00 Dr". */
function statement_table_html(array $L, callable $bal, string $lang = 'en'): string
{
    $T = fn(string $s) => $lang === 'en' ? $s : lang_doc_tr($lang, $s);
    ob_start(); ?>
  <style>
  .sm { margin-top: 10pt; } .sm thead { display: table-header-group; }
  .sm th { border-top: 1pt solid #111827; border-bottom: 1pt solid #111827; font-size: 7.6pt; padding: 5pt 3pt; text-align: left; color: #111827; } .sm th.r { text-align: right; }
  .sm td { padding: 2.2pt 3pt; font-size: 7.8pt; color: #111827; } .sm tr.n td { padding-top: 4pt; } .sm td.v { font-size: 7pt; color: #374151; } .sm tr { page-break-inside: avoid; }
  .sm tr.t td { border-top: 1pt solid #111827; border-bottom: 1pt solid #111827; padding: 5pt 3pt; font-weight: bold; font-size: 8.4pt; } .sm .nw { white-space: nowrap; }
  </style>
  <table class="sm">
    <thead><tr><th style="width:48pt">Date</th><th style="width:54pt"><?= e($T('Voucher No.')) ?></th><th>Particulars</th>
      <th class="r" style="width:60pt">Debit</th><th class="r" style="width:60pt"><?= $lang === 'ta' ? 'வரவு' : 'Credit' /* on a bill "Credit" is கடன் */ ?></th><th class="r" style="width:78pt">Balance</th></tr></thead>
    <tbody>
      <?php if (abs($L['opening']) > 0.004 || $L['from']): ?><tr class="n"><td class="nw"><?= $L['from'] ? date('d-M-y', strtotime($L['from'])) : '' ?></td><td></td><td><b>Opening Balance</b></td><td></td><td></td><td class="r nw"><?= $bal($L['opening']) ?></td></tr><?php endif; ?>
      <?php foreach (statement_rows($L, $lang) as $r): ?>
      <tr class="<?= $r['new'] ? 'n' : '' ?>"><td class="nw"><?= $r['date'] ?></td><td class="v"><?= e($r['voucher']) ?></td><td><?= e($r['text']) ?></td>
        <td class="r nw"><?= $r['debit'] ? money($r['debit']) : '' ?></td><td class="r nw"><?= $r['credit'] ? money($r['credit']) : '' ?></td><td class="r nw"><?= $r['balance'] === null ? '' : $bal($r['balance']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$L['rows']): ?><tr><td colspan="6" class="muted" style="text-align:center; padding:10pt">No transactions in this period</td></tr><?php endif; ?>
      <tr class="t"><td colspan="3" class="r" style="padding-right:14pt">Total</td><td class="r nw"><?= money($L['debit']) ?></td><td class="r nw"><?= money($L['credit']) ?></td><td class="r nw"><?= $bal($L['closing']) ?></td></tr>
    </tbody>
  </table>
<?php
    return ob_get_clean();
}
