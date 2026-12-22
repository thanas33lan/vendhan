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

/** The open bank accounts: [[id, name]]. */
function money_banks(): array
{
    return array_values(array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name']], array_filter(book_accounts(), fn($a) => $a['id'] > 0)));
}

/** What the "From / Into account" choice of a payment form needs; null = nothing to choose (no bank account yet, or before V072). */
function money_account_info(): ?array
{
    if (!pay_accounts_ready() || !($banks = money_banks())) return null;
    $A = book_accounts();
    $def = [];
    foreach (['in', 'out'] as $d) foreach (['UPI', 'Card', 'Bank', 'Bank Transfer'] as $m) $def[$d][$m] = (int) book_mode_account($m, $A, $d);
    return ['banks' => $banks, 'def' => $def, 'cheque' => book_cheque_account($A), 'bal' => can('books.view'), 'manage' => can('books.manage')];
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

function money_bank_check(int $id): void
{
    $A = book_accounts();
    if ($id <= 0 || !isset($A[$id])) throw new RuntimeException('Choose one of your bank accounts.');
}

/** Sets the default accounts (bank account ids). Older entries stay in the account they are in. */
function money_defaults_save(int $in, int $out, int $cheque): void
{
    if (!pay_accounts_ready()) throw new RuntimeException('Needs the database update (V072).');
    foreach ([$in, $out, $cheque] as $id) money_bank_check($id);
    $now = money_defaults();
    if ($now === ['in' => $in, 'out' => $out, 'cheque' => $cheque]) return;
    in_tx(function () use ($in, $out, $cheque, $now) {
        money_accounts_freeze();
        $move = array_merge($in !== $now['in'] ? MONEY_BANK_MODES : [], $cheque !== $now['cheque'] ? ['Cheque'] : []);
        if ($move) foreach (book_accounts(true) as $id => $a) {
            if ($id <= 0) continue;
            $m = array_diff($a['modes'], $move);
            if ($id === $in && $in !== $now['in']) $m = array_merge(MONEY_BANK_MODES, $m);
            if ($id === $cheque && $cheque !== $now['cheque']) $m[] = 'Cheque';
            q("UPDATE bank_accounts SET modes = ? WHERE id = ?", [implode(',', $m) ?: null, $id]);
        }
        if ($in !== $now['in']) q("UPDATE bank_accounts SET is_default = (id = ?)", [$in]);
        save_setting('acc_out_default', (string) $out);
    });
}

/** Saves the account a payment names. Only a bank account with a bank mode counts; anything else = by the payment mode. */
function pay_account_set(string $table, int $id, int $acc): void
{
    if (!pay_accounts_ready() || !in_array($table, ['customer_payments', 'supplier_payments', 'expenses'], true)) return;
    if ($acc > 0) money_bank_check($acc);
    q("UPDATE $table SET account_id = ? WHERE id = ?", [$acc > 0 ? $acc : null, $id]);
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
