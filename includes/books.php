<?php
/**
 * Day book, cash book and bank books — built from what is already recorded (no double entry by hand):
 *
 *   money in   paid at billing (invoices.paid_amount, payment_mode), payments received (customer_payments > 0),
 *              money a supplier paid us (supplier_payments < 0)
 *   money out  payments to suppliers (supplier_payments > 0), money paid to a customer / refunds (customer_payments < 0,
 *              walk-in refunds of credit notes), expenses
 *   transfers  money_transfers: cash deposited / withdrawn, owner's money in or out, bank charges … (V037)
 *   documents  bills, purchases, sales & purchase returns — shown in the day book, no money of their own
 *
 * Where money lands: mode "Cash" → cash in hand (account 0); "Cheque" → the bank on the day the cheque clears
 * (cheques table); "Set off" / "Cheque bounced" and the old software's "Adjustment" / "Purchase Return" / "Sales Return" /
 * "Discount" entries → no money; any other mode (UPI, Card, Bank Transfer …) → the bank
 * account whose `modes` lists it, else the default bank account. Without any bank account the virtual account -1
 * "Bank / UPI" holds it. Imported credit-book entries (account_only = 1) are not money of this business period.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/credit_notes.php';

const BOOK_NO_MONEY = ['Set off', 'Cheque bounced', 'Adjustment', 'Purchase Return', 'Sales Return', 'Discount'];

/** A payment entry that only settles an account (a bounced cheque is not one: in the day book it takes back the cheque's money). */
function book_account_only_mode(?string $mode): bool
{
    return $mode !== 'Cheque bounced' && in_array(trim((string) $mode), BOOK_NO_MONEY, true);
}

/** Has the database got the cash & bank tables (migration V037)? */
function books_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'bank_accounts'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** [id => [id, name, sub, opening, date, modes[]]]: 0 = cash in hand, then the bank accounts (or -1 "Bank / UPI"). */
function book_accounts(bool $withInactive = false): array
{
    $acc = [0 => ['id' => 0, 'name' => 'Cash in hand', 'sub' => '', 'opening' => (float) setting('cash_opening_balance', 0),
                  'date' => (string) setting('cash_opening_date', ''), 'modes' => ['Cash'], 'is_default' => 0, 'active' => 1, 'settles_to' => 0]];
    $banks = books_ready() ? all("SELECT * FROM bank_accounts" . ($withInactive ? '' : ' WHERE active = 1') . " ORDER BY is_default DESC, name") : [];
    foreach ($banks as $b) {
        $acc[(int) $b['id']] = ['id' => (int) $b['id'], 'name' => $b['name'], 'sub' => trim(($b['account_no'] ? 'A/c ' . $b['account_no'] : '') . ($b['ifsc'] ? ' · ' . $b['ifsc'] : '')),
                                'opening' => (float) $b['opening_balance'], 'date' => (string) $b['opening_date'],
                                'modes' => array_values(array_filter(array_map('trim', explode(',', (string) $b['modes'])))), 'is_default' => (int) $b['is_default'], 'active' => (int) $b['active'],
                                'settles_to' => (int) ($b['settles_to'] ?? 0)];   // V073: a merchant QR, deposited in this bank account
    }
    if (!$banks) $acc[-1] = ['id' => -1, 'name' => 'Bank / UPI', 'sub' => 'add your bank account to split this', 'opening' => 0.0, 'date' => '', 'modes' => [], 'is_default' => 1, 'active' => 1, 'settles_to' => 0];
    return $acc;
}

/** Account a payment mode lands in ($dir in) or is paid from (out): 0 cash, bank id, -1 virtual bank, 'cheque' (decided by the cheque), null = no money. */
function book_mode_account(?string $mode, ?array $accounts = null, string $dir = 'in')
{
    $mode = trim((string) $mode);
    if ($mode === '' || strcasecmp($mode, 'Cash') === 0) return 0;
    if (in_array($mode, BOOK_NO_MONEY, true)) return null;
    if (strcasecmp($mode, 'Cheque') === 0) return 'cheque';
    $accounts ??= book_accounts();
    if ($dir === 'out' && ($o = (int) setting('acc_out_default', 0)) > 0 && !empty($accounts[$o]['active'])) return $o;   // V072: money paid out has its own default
    $default = null;
    foreach ($accounts as $id => $a) {
        if ($id === 0) continue;
        if (!empty($a['settles_to']) && ($dir === 'out' || strcasecmp($mode, 'UPI') !== 0)) continue;   // a merchant QR only takes UPI money in
        foreach ($a['modes'] as $m) if (strcasecmp($m, $mode) === 0) return $id;   // this bank receives that mode
        if (!empty($a['settles_to'])) continue;
        if ($a['is_default'] || $default === null) $default = $a['is_default'] ? $id : ($default ?? $id);
    }
    return $default ?? -1;
}

/** Account of one payment: the one saved with it (V072), else by its mode. Cash is always cash in hand, whatever was saved before. */
function book_pay_account(?string $mode, $saved, ?array $accounts = null, string $dir = 'in')
{
    $acc = book_mode_account($mode, $accounts, $dir);
    if (!empty($accounts[(int) $saved]['settles_to']) && ($dir === 'out' || trim((string) $mode) !== 'UPI')) $saved = 0;   // changed from UPI since: not in the merchant QR any more
    return is_int($acc) && $acc !== 0 && (int) $saved > 0 ? (int) $saved : $acc;
}

/** Bank account cheques go through when the cheque itself names none: the account with "Cheque" ticked, else the default bank. */
function book_cheque_account(?array $accounts = null): int
{
    $accounts ??= book_accounts();
    foreach ($accounts as $id => $a) if ($id > 0 && $a['active'] && empty($a['settles_to']) && in_array('Cheque', $a['modes'], true)) return $id;
    return (int) book_mode_account('Bank Transfer', $accounts);
}

/** Status rows of cheques: ['invoice:12' => row, …]. */
function cheque_rows(): array
{
    if (!books_ready()) return [];
    $o = [];
    foreach (all("SELECT * FROM cheques") as $c) $o[$c['source'] . ':' . $c['source_id']] = $c;
    return $o;
}

/**
 * Everything that happened between $from and $to, oldest first. Each row:
 *   date, at (created_at), kind, label, ref, link, party, doc (bill / document amount, 0 for pure money),
 *   in, out, mode, acc (account id, 'cheque' or null), src ('invoice:12' …)
 * Entries that only settle an account (set off, adjustment, return, discount) show their amount in doc, never in / out.
 * $docs = include documents without money (day book). Cheques land on their clearing date in the books (see book_rows).
 */
function money_events(string $from, string $to, bool $docs = true): array
{
    $ev = [];
    $A = book_accounts();
    $row = fn(array $r) => $r + ['doc' => 0.0, 'in' => 0.0, 'out' => 0.0, 'mode' => '', 'acc' => null, 'link' => '', 'party' => '', 'ref' => ''];
    foreach (all("SELECT id, invoice_no, invoice_date, customer_name, total, paid_amount, payment_mode, created_at, day_bill_id, invoice_type" . (pay_accounts_ready() ? ', account_id' : '') . " FROM invoices
                  WHERE account_only = 0 AND invoice_date BETWEEN ? AND ?", [$from, $to]) as $i) {
        $paid = (float) $i['paid_amount'];
        if ($docs || abs($paid) > 0.004) $ev[] = $row(['date' => $i['invoice_date'], 'at' => $i['created_at'], 'kind' => 'sale',
            'label' => ($i['day_bill_id'] ? 'Receipt' : 'Sales bill') . ($i['invoice_type'] === 'non_gst' ? ' (non-GST)' : ''),
            'ref' => $i['invoice_no'], 'link' => 'admin/invoices/view.php?id=' . $i['id'], 'party' => (string) $i['customer_name'],
            'doc' => (float) $i['total'], 'in' => max(0, $paid), 'out' => max(0, -$paid), 'mode' => abs($paid) > 0.004 ? (string) $i['payment_mode'] : '',
            'acc' => abs($paid) > 0.004 ? book_pay_account($i['payment_mode'], $i['account_id'] ?? 0, $A, $paid < 0 ? 'out' : 'in') : null, 'src' => 'invoice:' . $i['id']]);
    }
    foreach (all("SELECT p.*, c.name FROM customer_payments p JOIN customers c ON c.id = p.customer_id
                  WHERE p.account_only = 0 AND p.paid_on BETWEEN ? AND ?", [$from, $to]) as $p) {
        $a = (float) $p['amount'];
        $still = book_account_only_mode($p['mode']);   // no money moved
        $ev[] = $row(['date' => $p['paid_on'], 'at' => $p['created_at'], 'kind' => $a >= 0 ? 'receipt' : 'paid_customer',
            'label' => $still ? $p['mode'] . ' (no money)' : ($a >= 0 ? 'Payment received' : (str_starts_with((string) $p['note'], 'Refund') ? 'Refund to customer' : 'Paid to customer')),
            'ref' => (string) $p['note'], 'link' => 'admin/customers/view.php?id=' . $p['customer_id'], 'party' => $p['name'],
            'doc' => $still ? $a : 0.0, 'in' => $still ? 0.0 : max(0, $a), 'out' => $still ? 0.0 : max(0, -$a), 'mode' => (string) $p['mode'], 'acc' => book_pay_account($p['mode'], $p['account_id'] ?? 0, $A, $a < 0 ? 'out' : 'in'), 'src' => 'customer_payment:' . $p['id']]);
    }
    foreach (all("SELECT p.*, s.name FROM supplier_payments p JOIN suppliers s ON s.id = p.supplier_id WHERE p.paid_on BETWEEN ? AND ?", [$from, $to]) as $p) {
        $a = (float) $p['amount'];
        $still = book_account_only_mode($p['mode']);   // no money moved
        $ev[] = $row(['date' => $p['paid_on'], 'at' => $p['created_at'], 'kind' => $a >= 0 ? 'payment' : 'received_supplier',
            'label' => $still ? $p['mode'] . ' (no money)' : ($a >= 0 ? 'Paid to supplier' : 'Received from supplier'),
            'ref' => (string) $p['note'], 'link' => 'admin/suppliers/view.php?id=' . $p['supplier_id'], 'party' => $p['name'],
            'doc' => $still ? $a : 0.0, 'in' => $still ? 0.0 : max(0, -$a), 'out' => $still ? 0.0 : max(0, $a), 'mode' => (string) $p['mode'], 'acc' => book_pay_account($p['mode'], $p['account_id'] ?? 0, $A, $a < 0 ? 'in' : 'out'), 'src' => 'supplier_payment:' . $p['id']]);
    }
    foreach (all("SELECT * FROM expenses WHERE spent_on BETWEEN ? AND ?", [$from, $to]) as $x) {
        $ev[] = $row(['date' => $x['spent_on'], 'at' => $x['created_at'], 'kind' => 'expense', 'label' => 'Expense · ' . $x['category'],
            'ref' => (string) $x['note'], 'link' => 'admin/expenses/index.php', 'party' => (string) $x['paid_to'],
            'out' => (float) $x['amount'], 'mode' => (string) $x['mode'], 'acc' => book_pay_account($x['mode'], $x['account_id'] ?? 0, $A, 'out'), 'src' => 'expense:' . $x['id']]);
    }
    if (credit_notes_ready()) foreach (all("SELECT * FROM credit_notes WHERE note_date BETWEEN ? AND ?", [$from, $to]) as $n) {
        $walkinRefund = $n['refund_mode'] !== null && !$n['refund_payment_id'];   // no account: the refund is only here
        if ($docs || $walkinRefund) $ev[] = $row(['date' => $n['note_date'], 'at' => $n['created_at'], 'kind' => 'sale_return', 'label' => 'Sales return',
            'ref' => $n['note_no'], 'link' => 'admin/invoices/credit_note.php?id=' . $n['id'], 'party' => (string) $n['customer_name'],
            'doc' => -(float) $n['total'], 'out' => $walkinRefund ? (float) $n['total'] : 0.0, 'mode' => $walkinRefund ? (string) $n['refund_mode'] : '',
            'acc' => $walkinRefund ? book_pay_account($n['refund_mode'], $n['account_id'] ?? 0, $A, 'out') : null, 'src' => 'credit_note:' . $n['id']]);
    }
    if ($docs) {
        foreach (all("SELECT p.id, p.bill_no, p.bill_date, p.total, p.created_at, s.name FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                      WHERE p.bill_date BETWEEN ? AND ?", [$from, $to]) as $p)
            $ev[] = $row(['date' => $p['bill_date'], 'at' => $p['created_at'], 'kind' => 'purchase', 'label' => 'Purchase bill', 'ref' => (string) $p['bill_no'],
                'link' => 'admin/purchases/view.php?id=' . $p['id'], 'party' => $p['name'], 'doc' => (float) $p['total'], 'src' => 'purchase:' . $p['id']]);
        foreach (all("SELECT r.id, r.return_no, r.return_date, r.total, r.created_at, s.name FROM purchase_returns r JOIN suppliers s ON s.id = r.supplier_id
                      WHERE r.return_date BETWEEN ? AND ?", [$from, $to]) as $r)
            $ev[] = $row(['date' => $r['return_date'], 'at' => $r['created_at'], 'kind' => 'purchase_return', 'label' => 'Purchase return', 'ref' => $r['return_no'],
                'link' => 'admin/purchases/return.php?id=' . $r['id'], 'party' => $r['name'], 'doc' => -(float) $r['total'], 'src' => 'purchase_return:' . $r['id']]);
    }
    if (books_ready()) foreach (all("SELECT * FROM money_transfers WHERE entry_date BETWEEN ? AND ?", [$from, $to]) as $t) {
        // a loan entered as "Bank / UPI" (-1) before a bank account was added: with the other UPI money, in the bank that takes it
        foreach (['from_acc', 'to_acc'] as $k) if ((int) $t[$k] === -1 && !isset($A[-1])) $t[$k] = book_mode_account('UPI', $A);
        $ev[] = $row(['date' => $t['entry_date'], 'at' => $t['created_at'], 'kind' => 'transfer', 'label' => book_transfer_label($t, $A),
            'ref' => (string) $t['note'], 'link' => 'admin/books/index.php?tab=entries', 'in' => $t['from_acc'] === null ? (float) $t['amount'] : 0.0,
            'out' => $t['to_acc'] === null ? (float) $t['amount'] : 0.0, 'mode' => 'Transfer', 'acc' => null, 'src' => 'transfer:' . $t['id'], 'loan_id' => (int) ($t['loan_id'] ?? 0),
            'from_acc' => $t['from_acc'] === null ? null : (int) $t['from_acc'], 'to_acc' => $t['to_acc'] === null ? null : (int) $t['to_acc'], 'amount' => (float) $t['amount']]);
    }
    usort($ev, fn($a, $b) => [$a['date'], (string) $a['at']] <=> [$b['date'], (string) $b['at']]);
    return $ev;
}

/** "Cash → SBI current", "Owner's money → Cash in hand", "SBI → bank charges" */
function book_transfer_label(array $t, array $A): string
{
    $n = fn($id) => $id === null ? null : ($A[(int) $id]['name'] ?? 'Account #' . $id);
    if ($t['from_acc'] === null) return 'Money in → ' . $n($t['to_acc']);
    if ($t['to_acc'] === null) return 'Money out ← ' . $n($t['from_acc']);
    return $n($t['from_acc']) . ' → ' . $n($t['to_acc']);
}

/**
 * Running book of one account between $from and $to: opening balance (account opening + everything from its opening
 * date up to the day before $from), rows with in / out / balance, closing. Cheques count on the day they cleared.
 */
function book_rows(int $acc, string $from, string $to): array
{
    $A = book_accounts(true);
    if (!isset($A[$acc])) throw new RuntimeException('Account not found.');
    $a = $A[$acc];
    $start = $a['date'] !== '' ? $a['date'] : '2000-01-01';
    $lines = [];
    $collect = function (string $f, string $t) use ($acc, $A, $start) {
        if ($f > $t) return [];
        $out = [];
        $cheques = cheque_rows();
        foreach (money_events($f, $t, false) as $e) {
            if ($e['kind'] === 'transfer') {
                if ($e['from_acc'] === $acc) $out[] = ['out' => $e['amount'], 'in' => 0.0] + $e;
                if ($e['to_acc'] === $acc) $out[] = ['in' => $e['amount'], 'out' => 0.0] + $e;
                continue;
            }
            if ($e['acc'] === 'cheque') continue;   // cheques are added on their clearing date below
            if ($e['acc'] === $acc && ($e['in'] > 0 || $e['out'] > 0)) $out[] = $e;
        }
        // cheques that cleared in this period into this account
        $def = book_cheque_account($A);
        foreach ($cheques as $src => $c) {
            if ($c['status'] !== 'cleared' || !$c['status_date'] || $c['status_date'] < $f || $c['status_date'] > $t) continue;
            if ((int) ($c['bank_account_id'] ?: $def) !== $acc) continue;
            $p = cheque_payment($c['source'], (int) $c['source_id']);
            if (!$p) continue;
            if (cheque_in_opening($c, $p, $start)) continue;   // written before the account's opening: already in its opening balance
            $out[] = ['date' => $c['status_date'], 'at' => $c['updated_at'], 'kind' => 'cheque', 'label' => 'Cheque cleared · ' . $p['label'],
                      'ref' => trim(($c['cheque_no'] ? 'No. ' . $c['cheque_no'] : '') . ' ' . $p['ref']), 'link' => $p['link'], 'party' => $p['party'],
                      'doc' => 0.0, 'in' => $p['amount'] > 0 ? $p['amount'] : 0.0, 'out' => $p['amount'] < 0 ? -$p['amount'] : 0.0, 'mode' => 'Cheque', 'acc' => $acc, 'src' => $src];
        }
        usort($out, fn($x, $y) => [$x['date'], (string) $x['at']] <=> [$y['date'], (string) $y['at']]);
        return $out;
    };
    $opening = $a['opening'];
    if ($from > $start) foreach ($collect($start, date('Y-m-d', strtotime($from . ' -1 day'))) as $e) $opening += $e['in'] - $e['out'];
    $bal = $opening; $in = $out = 0.0;
    foreach ($collect(max($from, $start), $to) as $e) {
        $bal += $e['in'] - $e['out']; $in += $e['in']; $out += $e['out'];
        $lines[] = $e + ['balance' => round($bal, 2)];
    }
    return ['account' => $a, 'from' => $from, 'to' => $to, 'opening' => round($opening, 2), 'rows' => $lines,
            'in' => round($in, 2), 'out' => round($out, 2), 'closing' => round($bal, 2), 'starts' => $start];
}

/**
 * Already in the account's opening balance: a cheque given / received before the opening date (by the cheque's own date, else the payment's),
 * or one marked cleared on or before the opening date — the opening is the balance the bank showed that day, with that day's cheques in it.
 * A cheque that cleared after the opening was typed: set its cleared date to the next day (Cheques tab).
 */
function cheque_in_opening(array $c, array $p, string $start): bool
{
    if ($start <= '2000-01-01') return false;
    return ((string) ($c['cheque_date'] ?: $p['date'])) < $start || (($c['status'] ?? '') === 'cleared' && (string) ($c['status_date'] ?? '') !== '' && $c['status_date'] <= $start);
}

/**
 * A cheque payment by its source: label, party, amount (+ money in, − money out), date, ref, link, customer / supplier id.
 */
function cheque_payment(string $source, int $id): ?array
{
    if ($source === 'invoice') {
        $i = one("SELECT id, invoice_no, invoice_date, customer_id, customer_name, paid_amount FROM invoices WHERE id = ?", [$id]);
        return $i ? ['label' => 'Paid at billing', 'party' => (string) $i['customer_name'], 'amount' => (float) $i['paid_amount'], 'date' => $i['invoice_date'],
                     'ref' => $i['invoice_no'], 'link' => 'admin/invoices/view.php?id=' . $i['id'], 'customer_id' => $i['customer_id'], 'supplier_id' => null] : null;
    }
    if ($source === 'customer_payment') {
        $p = one("SELECT p.*, c.name FROM customer_payments p JOIN customers c ON c.id = p.customer_id WHERE p.id = ?", [$id]);
        return $p ? ['label' => (float) $p['amount'] >= 0 ? 'Payment received' : 'Paid to customer', 'party' => $p['name'], 'amount' => (float) $p['amount'],
                     'date' => $p['paid_on'], 'ref' => (string) $p['note'], 'link' => 'admin/customers/view.php?id=' . $p['customer_id'],
                     'customer_id' => (int) $p['customer_id'], 'supplier_id' => null, 'invoice_id' => $p['invoice_id']] : null;
    }
    $p = one("SELECT p.*, s.name FROM supplier_payments p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$id]);
    return $p ? ['label' => (float) $p['amount'] >= 0 ? 'Paid to supplier' : 'Received from supplier', 'party' => $p['name'], 'amount' => -(float) $p['amount'],
                 'date' => $p['paid_on'], 'ref' => (string) $p['note'], 'link' => 'admin/suppliers/view.php?id=' . $p['supplier_id'],
                 'customer_id' => null, 'supplier_id' => (int) $p['supplier_id']] : null;
}

/** Every payment made by cheque (newest first) with its status row: the cheque register. */
function cheque_register(string $status = ''): array
{
    $C = cheque_rows();
    $out = [];
    $add = function (string $src, int $id) use (&$out, $C) {
        $p = cheque_payment($src, $id);
        if (!$p || abs($p['amount']) < 0.005) return;
        $c = $C[$src . ':' . $id] ?? null;
        $out[] = $p + ['source' => $src, 'source_id' => $id, 'status' => $c['status'] ?? 'pending', 'cheque' => $c];
    };
    foreach (all("SELECT id FROM invoices WHERE payment_mode = 'Cheque' AND paid_amount <> 0 AND account_only = 0") as $r) $add('invoice', (int) $r['id']);
    foreach (all("SELECT id FROM customer_payments WHERE mode = 'Cheque' AND account_only = 0") as $r) $add('customer_payment', (int) $r['id']);
    foreach (all("SELECT id FROM supplier_payments WHERE mode = 'Cheque'") as $r) $add('supplier_payment', (int) $r['id']);
    if ($status !== '') $out = array_values(array_filter($out, fn($r) => $r['status'] === $status));
    usort($out, fn($a, $b) => [$b['date'], $b['source_id']] <=> [$a['date'], $a['source_id']]);
    return $out;
}

/**
 * Set a cheque's status. Bounced: the payment is reversed on the party's account (a "Cheque bounced" entry of the
 * opposite amount, no money); back to pending / cleared removes that reversal. $d: cheque_no, cheque_date, bank_name,
 * bank_account_id, note, date (status date).
 */
function cheque_set_status(string $source, int $id, string $status, array $d, int $userId): void
{
    if (!books_ready()) throw new RuntimeException('Cheques need the database update (migration V037).');
    if (!in_array($source, ['invoice', 'customer_payment', 'supplier_payment'], true) || !in_array($status, ['pending', 'cleared', 'bounced'], true))
        throw new RuntimeException('Unknown cheque.');
    $p = cheque_payment($source, $id);
    if (!$p) throw new RuntimeException('That payment no longer exists.');
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['date'] ?? '')) ? $d['date'] : today();
    in_tx(function () use ($source, $id, $status, $d, $p, $date, $userId) {
        $c = one("SELECT * FROM cheques WHERE source = ? AND source_id = ?", [$source, $id]);
        $rev = $c['reversal_id'] ?? null;
        if ($rev && $status !== 'bounced') {   // undo the bounce entry
            q($p['supplier_id'] ? "DELETE FROM supplier_payments WHERE id = ?" : "DELETE FROM customer_payments WHERE id = ?", [$rev]);
            $rev = null;
        }
        if ($status === 'bounced' && !$rev) {
            $note = 'Cheque bounced' . (($d['cheque_no'] ?? '') !== '' ? ' (No. ' . $d['cheque_no'] . ')' : '') . ' — ' . ($p['ref'] ?: $p['label']);
            if ($p['supplier_id']) $rev = insert('supplier_payments', ['supplier_id' => $p['supplier_id'], 'amount' => $p['amount'], 'mode' => 'Cheque bounced',
                                                                       'paid_on' => $date, 'note' => mb_substr($note, 0, 255), 'created_by' => $userId]);
            elseif ($p['customer_id']) {
                $rev = insert('customer_payments', ['customer_id' => $p['customer_id'], 'invoice_id' => $source === 'invoice' ? $id : ($p['invoice_id'] ?? null),
                                                    'amount' => -$p['amount'], 'mode' => 'Cheque bounced', 'paid_on' => $date, 'note' => mb_substr($note, 0, 255), 'created_by' => $userId]);
                $inv = $source === 'invoice' ? $id : (int) ($p['invoice_id'] ?? 0);
                if ($inv) refresh_invoice_status($inv);
            }
        }
        $row = ['cheque_no' => mb_substr(trim((string) ($d['cheque_no'] ?? '')), 0, 30) ?: null,
                'cheque_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['cheque_date'] ?? '')) ? $d['cheque_date'] : null,
                'bank_name' => mb_substr(trim((string) ($d['bank_name'] ?? '')), 0, 80) ?: null,
                'status' => $status, 'status_date' => $status === 'pending' ? null : $date,
                'bank_account_id' => (int) ($d['bank_account_id'] ?? 0) > 0 ? (int) $d['bank_account_id'] : null,
                'reversal_id' => $rev, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'updated_by' => $userId];
        if ($c) update('cheques', $row, 'id = :id', ['id' => $c['id']]);
        else insert('cheques', $row + ['source' => $source, 'source_id' => $id]);
        if ($source === 'invoice' || !empty($p['invoice_id'])) {
            $inv = $source === 'invoice' ? $id : (int) $p['invoice_id'];
            refresh_invoice_status($inv);
        }
    });
}

/** Balances of every account today (or on $date). */
function book_balances(?string $date = null): array
{
    $date ??= today();
    $o = [];
    foreach (book_accounts() as $id => $a) {
        $B = book_rows($id, $date, $date);
        $o[$id] = $a + ['balance' => $B['closing']];
    }
    return $o;
}

require_once __DIR__ . '/money_accounts.php';   // default accounts, account of a payment, transfers, cheque passed
