<?php
/**
 * Which account money comes from or goes to (V072, app 1.75). Loaded by includes/books.php.
 *
 *   Default accounts   money received by UPI / card / bank → the account with those modes ticked (else the default account) ·
 *                      money paid that way ← setting acc_out_default (else the same account) · cheques ← the account with Cheque ticked.
 *                      Changing one first writes the present account on every older entry, so old entries stay where they are.
 *   One payment        account_id on the payment / expense; cash is always cash in hand; a cheque's account is on its `cheques` row.
 *   Cheque             given and already passed by the bank: cleared at once, with the money moved in to cover it (top-up).
 *   Transfer           between own accounts, or from / to outside (null).
 *   Merchant QR        (V073) an account with settles_to: UPI money customers pay on the shop's QR stays in it until the QR company
 *                      deposits it in the linked bank account (qr_settle(), asked at the day's closing). No money is paid out of it.
 */

require_once __DIR__ . '/stock_ops.php';   // in_tx()

const MONEY_BANK_MODES = ['UPI', 'Card', 'Bank Transfer'];

/** Can a payment name its account (migration V072)? */
function pay_accounts_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = books_ready() && (bool) all("SHOW COLUMNS FROM expenses LIKE 'account_id'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Can an account be a merchant QR (migration V073)? */
function qr_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = pay_accounts_ready() && (bool) all("SHOW COLUMNS FROM bank_accounts LIKE 'settles_to'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** The open bank accounts, without the merchant QRs: [[id, name]]. */
function money_banks(): array
{
    return array_values(array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name']], array_filter(book_accounts(), fn($a) => $a['id'] > 0 && !$a['settles_to'])));
}

/** The merchant QRs in use: [[id, name, to, to_name]]; to = the bank account its money is deposited in. */
function money_qrs(): array
{
    $A = book_accounts();
    return array_values(array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'to' => $a['settles_to'], 'to_name' => $A[$a['settles_to']]['name'] ?? ''],
        array_filter($A, fn($a) => $a['id'] > 0 && $a['settles_to'] && isset($A[$a['settles_to']]))));
}

/** What the "From / Into account" choice of a payment form needs; null = nothing to choose (no bank account yet, or before V072). */
function money_account_info(): ?array
{
    if (!pay_accounts_ready() || !($banks = money_banks())) return null;
    $A = book_accounts();
    $def = [];
    foreach (['in', 'out'] as $d) foreach (['UPI', 'Card', 'Bank', 'Bank Transfer'] as $m) $def[$d][$m] = (int) book_mode_account($m, $A, $d);
    return ['banks' => $banks, 'qr' => money_qrs(), 'def' => $def, 'cheque' => book_cheque_account($A), 'bal' => can('books.view'), 'manage' => can('books.manage')];
}

/** Balances now: [account id => amount]. */
function money_balances(): array { return array_map(fn($a) => round((float) $a['balance'], 2), book_balances()); }

/** [in, out, cheque]: the default account ids. */
function money_defaults(): array
{
    $A = book_accounts();
    return ['in' => (int) book_mode_account('UPI', $A), 'out' => (int) book_mode_account('UPI', $A, 'out'), 'cheque' => book_cheque_account($A)];
}

/** Writes on every entry without an account the one it is counted in now. Call before a default account or an account's modes change. */
function money_accounts_freeze(): void
{
    if (!pay_accounts_ready()) return;
    $A = book_accounts();
    foreach ([['customer_payments', 'mode', 'amount < 0'], ['supplier_payments', 'mode', 'amount >= 0'], ['expenses', 'mode', '1'],
              ['credit_notes', 'refund_mode', '1'], ['invoices', 'payment_mode', 'paid_amount < 0']] as [$t, $col, $out]) {
        $keep = $t === 'invoices' ? ', updated_at = updated_at' : '';   // the saved bill PDFs are not out of date by this
        foreach (all("SELECT DISTINCT $col m, ($out) o FROM $t WHERE account_id IS NULL AND $col IS NOT NULL") as $r) {
            $acc = book_mode_account($r['m'], $A, $r['o'] ? 'out' : 'in');
            if (is_int($acc) && $acc > 0) q("UPDATE $t SET account_id = ?$keep WHERE account_id IS NULL AND $col = ? AND ($out) = ?", [$acc, $r['m'], (int) $r['o']]);
        }
    }
    if (($acc = book_mode_account('UPI', $A)) > 0) foreach (['from_acc', 'to_acc'] as $c) q("UPDATE money_transfers SET $c = ? WHERE $c = -1", [$acc]);
    if (($acc = book_cheque_account($A)) > 0) q("UPDATE cheques SET bank_account_id = ?, updated_at = updated_at WHERE bank_account_id IS NULL AND status = 'cleared'", [$acc]);
}

/** Is $id one of the bank accounts? $qr: may it be a merchant QR (UPI money coming in)? */
function money_bank_check(int $id, bool $qr = false): void
{
    $A = book_accounts();
    if ($id <= 0 || !isset($A[$id])) throw new RuntimeException('Choose one of your bank accounts.');
    if (!$qr && $A[$id]['settles_to']) throw new RuntimeException($A[$id]['name'] . ' is a merchant QR: it only takes UPI money from customers. Choose a bank account.');
}

/** Sets the default accounts (bank account ids). Older entries stay in the account they are in. */
function money_defaults_save(int $in, int $out, int $cheque): void
{
    if (!pay_accounts_ready()) throw new RuntimeException('Needs the database update (V072).');
    money_bank_check($in, true); money_bank_check($out); money_bank_check($cheque);
    $inQr = (bool) book_accounts()[$in]['settles_to'];   // a merchant QR takes only the UPI money; card and bank transfers stay with the bank
    $now = money_defaults();
    if ($now === ['in' => $in, 'out' => $out, 'cheque' => $cheque]) return;
    in_tx(function () use ($in, $out, $cheque, $now, $inQr) {
        money_accounts_freeze();
        $take = $inQr ? ['UPI'] : MONEY_BANK_MODES;
        $move = array_merge($in !== $now['in'] ? $take : [], $cheque !== $now['cheque'] ? ['Cheque'] : []);
        if ($move) foreach (book_accounts(true) as $id => $a) {
            if ($id <= 0) continue;
            $m = array_diff($a['modes'], $move);
            if ($id === $in && $in !== $now['in']) $m = array_merge($take, $m);
            if ($id === $cheque && $cheque !== $now['cheque']) $m[] = 'Cheque';
            q("UPDATE bank_accounts SET modes = ? WHERE id = ?", [implode(',', $m) ?: null, $id]);
        }
        if ($in !== $now['in'] && !$inQr) q("UPDATE bank_accounts SET is_default = (id = ?)", [$in]);
        save_setting('acc_out_default', (string) $out);
    });
}

/** Saves the account a payment names. Only a bank account with a bank mode counts; anything else = by the payment mode. */
function pay_account_set(string $table, int $id, int $acc): void
{
    if (!pay_accounts_ready() || !in_array($table, ['customer_payments', 'supplier_payments', 'expenses'], true)) return;
    if ($acc > 0) {   // a merchant QR takes only money that comes in by UPI
        $r = one("SELECT amount, mode FROM $table WHERE id = ?", [$id]);
        $in = $r && $r['mode'] === 'UPI' && ($table === 'customer_payments' ? (float) $r['amount'] > 0 : ($table === 'supplier_payments' && (float) $r['amount'] < 0));
        money_bank_check($acc, $in);
    }
    q("UPDATE $table SET account_id = ? WHERE id = ?", [$acc > 0 ? $acc : null, $id]);
}

/** The account money paid at billing went into (forms: account_id, asked for UPI when the shop has a merchant QR). Not sent (older app) = left as it is. */
function bill_account_set(int $invId, array $d): void
{
    if (!$d['given'] || !pay_accounts_ready()) return;
    $i = one("SELECT payment_mode, paid_amount FROM invoices WHERE id = ?", [$invId]);
    if (!$i) return;
    q("UPDATE invoices SET account_id = ?, updated_at = updated_at WHERE id = ?", [bill_account_for((string) $i['payment_mode'], $d) ?: null, $invId]);
}

/** The account of money taken with a bill by $mode: the one chosen, checked; 0 = by the payment mode. */
function bill_account_for(string $mode, array $d): int
{
    if (!$d['given'] || $d['account_id'] <= 0 || !pay_accounts_ready() || !in_array($mode, [...MONEY_BANK_MODES, 'Bank'], true)) return 0;
    money_bank_check($d['account_id'], $mode === 'UPI');
    return $d['account_id'];
}

/** The account fields of a payment form (money_acc.js); $get reads one field of the request. */
function pay_account_input(callable $get): array
{
    $top = [];
    foreach ((array) json_decode((string) $get('topup'), true) as $k => $v) if (is_numeric($v) && (float) $v > 0) $top[(string) $k] = round((float) $v, 2);
    return ['given' => (string) $get('account_id') !== '', 'account_id' => (int) $get('account_id'), 'passed' => (string) $get('passed') === '1', 'passed_on' => (string) $get('passed_on'), 'topup' => $top];
}

/**
 * After a payment is saved: its account, and for a cheque its row in the register, passed by the bank or not yet, with the money moved in
 * to cover it. $table customer_payments | supplier_payments | expenses. Does nothing when the form had no account choice (older app).
 */
function pay_account_after(string $table, int $id, string $mode, array $d, int $uid, bool $edit = false): void
{
    if (!$d['given'] || !pay_accounts_ready() || !money_banks()) return;
    $acc = $d['account_id'];
    if ($mode !== 'Cheque' || $table === 'expenses') { pay_account_set($table, $id, $mode === 'Cash' ? 0 : $acc); return; }
    money_bank_check($acc);
    $src = $table === 'customer_payments' ? 'customer_payment' : 'supplier_payment';
    $c = one("SELECT * FROM cheques WHERE source = ? AND source_id = ?", [$src, $id]);
    if ($edit) {   // only the account changes: passed / bounced stays as it is
        if ($c) q("UPDATE cheques SET bank_account_id = ? WHERE id = ?", [$acc, $c['id']]);
        else cheque_set_status($src, $id, 'pending', ['cheque_no' => cheque_no_in(cheque_payment($src, $id)['ref'] ?? ''), 'bank_account_id' => $acc], $uid);
        return;
    }
    if ($d['passed'] && can('books.manage')) cheque_pass($src, $id, $acc, $d['passed_on'], $d['topup'], $uid);
    else cheque_set_status($src, $id, 'pending', ['cheque_no' => cheque_no_in(cheque_payment($src, $id)['ref'] ?? ''), 'bank_account_id' => $acc], $uid);
}

/** The cheque number typed in a note: "Cheque 72010049", "No. 123456". */
function cheque_no_in(string $note): string { return preg_match('/(?<![\d.,])(\d{6,12})(?![\d.,])/', $note, $m) ? $m[1] : ''; }

/**
 * The bank passed a cheque on $on: cleared in $acc. $topup [account id => amount, 'out' => amount] = money moved into that account
 * for it (0 = cash, out = from outside), entered as transfers of the same day.
 */
function cheque_pass(string $source, int $id, int $acc, string $on, array $topup, int $uid): void
{
    money_bank_check($acc);
    $p = cheque_payment($source, $id);
    if (!$p) throw new RuntimeException('That payment no longer exists.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !strtotime($on)) $on = today();
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    if ($on < $p['date']) throw new RuntimeException('The cheque was given on ' . date('d-M-Y', strtotime($p['date'])) . '. It can\'t pass before that.');
    in_tx(function () use ($source, $id, $acc, $on, $topup, $uid, $p) {
        $c = one("SELECT * FROM cheques WHERE source = ? AND source_id = ? FOR UPDATE", [$source, $id]);
        if ($c && $c['status'] === 'cleared') throw new RuntimeException('This cheque is already marked cleared.');
        $no = (string) ($c['cheque_no'] ?? '') ?: cheque_no_in($p['ref']);
        foreach ($topup as $from => $amt) {
            money_transfer_save($from === 'out' ? null : (int) $from, $acc, (float) $amt, $on, 'For cheque ' . trim($no . ' · ' . $p['party'], ' ·'), $uid);
        }
        cheque_set_status($source, $id, 'cleared', ['cheque_no' => $no, 'cheque_date' => $c['cheque_date'] ?? '', 'bank_name' => $c['bank_name'] ?? '',
            'note' => $c['note'] ?? '', 'bank_account_id' => $acc, 'date' => $on], $uid);
    });
}

/** Money moved between own accounts (0 = cash in hand); null = outside the business. Returns the entry's id. */
function money_transfer_save(?int $from, ?int $to, float $amount, string $on, string $note, int $uid): int
{
    $amount = round($amount, 2);
    if ($amount <= 0) throw new RuntimeException('Type the amount.');
    if ($from === $to) throw new RuntimeException('Choose two different places for the money.');
    $A = book_accounts();
    foreach ([$from, $to] as $x) if ($x !== null && !isset($A[$x])) throw new RuntimeException('Choose one of your accounts.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !strtotime($on)) $on = today();
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    return (int) insert('money_transfers', ['entry_date' => $on, 'from_acc' => $from, 'to_acc' => $to, 'amount' => $amount,
                                            'note' => mb_substr(trim($note), 0, 255) ?: null, 'created_by' => $uid]);
}

/** The account a saved payment is counted in, for its edit form (0 = cash). */
function pay_account_of(string $table, array $row): int
{
    static $A = null;   // a ledger page asks for every row
    $A ??= book_accounts();
    $out = $table === 'supplier_payments' ? (float) $row['amount'] >= 0 : ($table === 'expenses' || (float) $row['amount'] < 0);
    $acc = book_pay_account($row['mode'], $row['account_id'] ?? 0, $A, $out ? 'out' : 'in');
    if ($acc !== 'cheque') return (int) $acc;
    $src = $table === 'customer_payments' ? 'customer_payment' : 'supplier_payment';
    return (int) scalar("SELECT bank_account_id FROM cheques WHERE source = ? AND source_id = ?", [$src, $row['id']]) ?: book_cheque_account($A);
}

/** "UPI · Current account" for lists; only the mode when there is one bank account or none. */
function pay_mode_label(string $table, array $row, ?array $A = null): string
{
    $A ??= book_accounts(true);
    if (count($A) < 3) return (string) $row['mode'];
    $acc = book_pay_account($row['mode'], $row['account_id'] ?? 0, $A, $table === 'expenses' ? 'out' : 'in');
    return $row['mode'] . (is_int($acc) && $acc > 0 && isset($A[$acc]) ? ' · ' . $A[$acc]['name'] : '');
}

/** The account choice on a website form (assets/js/money_acc.js fills it). $o: dir in | out, cheque (ask if it passed), value. '' = nothing to choose. */
function pay_account_html(string $dir, array $o = []): string
{
    $i = money_account_info();
    if (!$i) return '';
    return '<div class="ma" data-ma="' . e(json_encode($i + ['dir' => $dir, 'url' => url('admin/api/money_balances.php')] + $o, JSON_UNESCAPED_UNICODE)) . '"></div>';
}

/** On a bill form: money by UPI, merchant QR or the bank account? Follows the field [data-qr-mode] of its form. '' = no merchant QR. */
function bill_account_html(int $value = 0): string
{
    $i = money_account_info();
    return $i && $i['qr'] ? '<div class="ma" data-ma-bill="' . e(json_encode($i + ['value' => $value], JSON_UNESCAPED_UNICODE)) . '"></div>' : '';
}

/* ---------------------------------------------------------------- merchant QR (V073) */

/** Checks the bank account a merchant QR is deposited in: an open, ordinary bank account other than itself. */
function qr_link_check(int $to, int $self = 0): void
{
    if (!qr_ready()) throw new RuntimeException('A merchant QR needs the database update (V073).');
    $A = book_accounts();
    if ($to <= 0 || $to === $self || !isset($A[$to]) || $A[$to]['settles_to']) throw new RuntimeException('Choose the bank account the QR money is deposited in. Add that bank account first.');
    if ($self && ($x = current(array_filter($A, fn($a) => $a['settles_to'] === $self)))) throw new RuntimeException($x['name'] . ' is deposited in this account, so it can\'t be a merchant QR itself.');
}

/** Money waiting in each merchant QR at the end of $day (and still there now): [[id, name, to, to_name, amount]]; only those with something. */
function qr_waiting(?string $day = null): array
{
    if (!qr_ready()) return [];
    $o = [];
    foreach (money_qrs() as $r) {
        $amt = qr_waits_in($r['id'], $day ?? today());
        if ($amt > 0.004) $o[] = $r + ['amount' => $amt];
    }
    return $o;
}

/** What can still be deposited from one QR on $day: its balance that day, less anything deposited since. */
function qr_waits_in(int $qr, string $day): float
{
    $b = book_rows($qr, $day, $day)['closing'];
    return round(max(0, $day < today() ? min($b, book_rows($qr, today(), today())['closing']) : $b), 2);
}

/**
 * The QR company deposited $amount of a merchant QR in its bank account on $on. $rest: when less came than was waiting,
 * 'wait' = the rest is still to come, 'charges' = the QR company kept it.
 */
function qr_settle(int $qr, float $amount, string $on, string $rest, int $uid): void
{
    $q = current(array_filter(money_qrs(), fn($r) => $r['id'] === $qr));
    if (!$q) throw new RuntimeException('Choose the merchant QR.');
    $amount = round($amount, 2);
    if ($amount <= 0) throw new RuntimeException('Type the amount that came into ' . $q['to_name'] . '.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !strtotime($on)) $on = today();
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    in_tx(function () use ($q, $qr, $amount, $on, $rest, $uid) {
        one("SELECT id FROM bank_accounts WHERE id = ? FOR UPDATE", [$qr]);   // tapped twice: the second one sees nothing waiting
        $has = qr_waits_in($qr, $on);
        if ($amount > $has + 0.004) throw new RuntimeException($has > 0
            ? 'Only ' . inr($has) . ' is waiting in ' . $q['name'] . '. If ' . inr($amount) . ' came, first enter the sale or payment of the other ' . inr($amount - $has) . '.'
            : 'Nothing is waiting in ' . $q['name'] . ' on ' . date('d-M-Y', strtotime($on)) . '. Enter the sales and payments it received first.');
        money_transfer_save($qr, $q['to'], $amount, $on, 'Merchant QR deposit · ' . $q['name'], $uid);
        $left = round($has - $amount, 2);
        if ($rest === 'charges' && $left > 0.004) money_transfer_save($qr, null, $left, $on, 'Merchant QR charges · ' . $q['name'], $uid);
    });
}

/** The deposits typed at the day's closing: {qr id: {amount, rest}} → booked on $day. */
function qr_settle_all(array $qr, string $day, int $uid): void
{
    foreach ($qr as $id => $d) if (is_array($d) && num($d['amount'] ?? 0) > 0) qr_settle((int) $id, num($d['amount']), $day, ($d['rest'] ?? '') === 'charges' ? 'charges' : 'wait', $uid);
}

/** "Is this a merchant QR? Which account is it linked to?" on the website's bank account forms; what is only for a bank has [data-notqr]. */
function qr_link_fields(int $to = 0, int $self = 0): string
{
    if (!qr_ready()) return '';
    $h = '';
    foreach (money_banks() as $b) if ($b['id'] !== $self) $h .= '<option value="' . $b['id'] . '"' . ($b['id'] === $to ? ' selected' : '') . '>' . e($b['name']) . '</option>';
    if ($h === '') return '';   // a merchant QR needs a bank account first
    return '<div class="ma" data-ma-isqr><span class="form-label">Is this a merchant QR (G-Pay, PhonePe, Paytm business)?</span><div class="ma-seg"><button type="button" data-v="0">No, a bank account</button><button type="button" data-v="1">Yes, merchant QR</button></div>'
        . '<input type="hidden" name="is_qr" value="' . ($to ? 1 : 0) . '"><div data-onqr hidden><label class="form-label">Which account is it linked to?</label><select class="form-select" name="settles_to">' . $h . '</select>'
        . '<div class="small text-muted mt-1">Customers\' QR payments wait here until they are deposited in that account, usually at the end of the day.</div></div></div>';
}

/** "Waiting in the merchant QR": the deposit form of each QR with money in it (website). $back: overview | day. */
function qr_deposit_card(array $waiting, string $back): string
{
    $h = '';
    foreach ($waiting as $w) $h .= '<form method="post" class="card mb-3"><div class="card-body">' . csrf_field() . '<input type="hidden" name="action" value="qr_settle"><input type="hidden" name="back" value="' . e($back) . '"><input type="hidden" name="id" value="' . $w['id'] . '">'
        . '<h6 class="mb-2"><i class="bi bi-qr-code"></i> ' . e($w['name']) . ': ' . e(inr($w['amount'])) . ' waiting</h6><div class="row g-2 align-items-end">'
        . '<div class="col-sm-3 col-6"><label class="form-label">Came into ' . e($w['to_name']) . ' ₹</label><input class="form-control num" name="amount" inputmode="decimal" autocomplete="off" required value="' . $w['amount'] . '"></div>'
        . '<div class="col-sm-3 col-6"><label class="form-label">On</label><input type="date" class="form-control" name="on" value="' . today() . '" max="' . today() . '"></div>'
        . '<div class="col-sm-3 col-6"><label class="form-label">If less came, the rest</label><select class="form-select" name="rest"><option value="wait">is still to come</option><option value="charges">was QR charges</option></select></div>'
        . '<div class="col-sm-3 col-6"><button class="btn btn-primary w-100"><i class="bi bi-check-lg"></i> Deposited</button></div></div></div></form>';
    return $h;
}
