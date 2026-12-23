<?php
/**
 * V059 (app 1.35): the day's cash, loans, and time spent per login.
 *  - Open the day: count the cash in hand in the morning. It must match what the books say (the last closing); a difference is
 *    explained first (expense, supplier paid, deposited in the bank, owner took / gave, loan taken, bill not entered …) and each
 *    explanation is booked, so the books and the drawer agree again.
 *  - Close the day: count the cash at night, against the books; the same explanations. Until a day is closed the app shows an
 *    alert in its header.
 *  - Loans: taking one books the money in (cash or a bank), each EMI paid books it out; a repeating reminder tells when it is due.
 *    V066: without interest too, the total to give back, what is overdue, and a supplier's bills paid in instalments.
 * Everything works before V059: cash_ready() is false and the app shows the old Expenses button.
 */
require_once __DIR__ . '/books.php';

function cash_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = books_ready() && (bool) all("SHOW TABLES LIKE 'cash_days'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Time spent: a poll / page of this login adds the seconds since its last one (at most 60, none after 2 minutes away). */
function usage_tick(int $uid): void
{
    static $done = false;
    if ($done || !$uid || !cash_ready()) return;
    $done = true;
    try {
        q("INSERT INTO app_usage (user_id, day, seconds, last_at) VALUES (?, CURDATE(), 30, NOW())
           ON DUPLICATE KEY UPDATE seconds = seconds + IF(TIMESTAMPDIFF(SECOND, last_at, NOW()) BETWEEN 0 AND 120, LEAST(TIMESTAMPDIFF(SECOND, last_at, NOW()), 60), 0), last_at = NOW()", [$uid]);
    } catch (Throwable $e) { /* never stops a page */ }
}

/** Cash in hand the books expect: at the start of $day (opening) and at its end (closing). */
function cash_book(string $day): array
{
    $b = book_rows(0, $day, $day);
    return ['opening' => (float) $b['opening'], 'closing' => (float) $b['closing'], 'in' => (float) $b['in'], 'out' => (float) $b['out']];
}

function cash_day_row(string $day): ?array
{
    return one("SELECT * FROM cash_days WHERE day = ?", [$day]) ?: null;
}

/*
 * 2026-12-21 — the day's closing, as the shop asked:
 *  - the opening of a day is the closing of the day before (cash and every bank): nothing to count in the morning;
 *  - at the end of the day the summary (bills by cash / bank / credit, money paid out to suppliers and loans, expenses) and the closing;
 *    the person counts the cash and confirms the closing;
 *  - not confirmed that day: the next day asks for it; not confirmed by the end of the next day either, the day closes by itself at the
 *    books' figure ("closed by itself", closed_by NULL). A day without any money in or out closes by itself, nothing to ask.
 * No migration: an automatic close is a cash_days row with closed_at and no closed_by.
 */

/** Did any money move on $day (bills paid, payments, expenses, money entries)? Cheap: used by the alert every poll. */
function cash_day_busy(string $day): bool
{
    return (bool) scalar("SELECT EXISTS(SELECT 1 FROM invoices WHERE invoice_date = :d AND account_only = 0 AND paid_amount <> 0)
        OR EXISTS(SELECT 1 FROM customer_payments WHERE paid_on = :d2 AND account_only = 0)
        OR EXISTS(SELECT 1 FROM supplier_payments WHERE paid_on = :d3)
        OR EXISTS(SELECT 1 FROM expenses WHERE spent_on = :d4)
        OR EXISTS(SELECT 1 FROM money_transfers WHERE entry_date = :d5)", ['d' => $day, 'd2' => $day, 'd3' => $day, 'd4' => $day, 'd5' => $day]);
}

/** Closes $day at the books' figure, by itself (not counted). A day already closed is left alone. */
function cash_close_auto(string $day): void
{
    $row = cash_day_row($day);
    if ($row && $row['closed_at']) return;
    $b = cash_book($day);
    $set = ['closing' => $b['closing'], 'closing_expected' => $b['closing'], 'closed_by' => null, 'closed_at' => date('Y-m-d H:i:s'), 'note' => 'Closed by itself'];
    if (!$row || !$row['opened_at']) $set += ['opening' => $b['opening'], 'opening_expected' => $b['opening'], 'opened_by' => null, 'opened_at' => date('Y-m-d H:i:s')];
    if ($row) update('cash_days', $set, 'day = :d', ['d' => $day]); else insert('cash_days', ['day' => $day] + $set);
}

/**
 * Once a day: every day before yesterday that is not closed closes by itself (from the first day the shop used it, at most 60 days back),
 * and yesterday too when no money moved. Returns how many it closed.
 */
function cash_autoclose(bool $force = false): int
{
    if (!cash_ready()) return 0;
    if (!$force && setting('cash_auto_on', '') === today()) return 0;
    save_setting('cash_auto_on', today());
    $y = date('Y-m-d', strtotime(today() . ' -1 day'));
    $last = date('Y-m-d', strtotime(today() . ' -2 days'));
    $first = (string) (scalar("SELECT MIN(day) FROM cash_days") ?: $last);
    $first = max($first, date('Y-m-d', strtotime(today() . ' -60 days')));
    $closed = array_flip(array_column(all("SELECT day FROM cash_days WHERE closed_at IS NOT NULL AND day >= ?", [$first]), 'day'));
    $n = 0;
    for ($d = $first; $d <= $last; $d = date('Y-m-d', strtotime($d . ' +1 day'))) if (!isset($closed[$d])) { cash_close_auto($d); $n++; }
    if (!isset($closed[$y]) && !cash_day_busy($y) && !(($r = cash_day_row($y)) && $r['closed_at'])) { cash_close_auto($y); $n++; }
    return $n;
}

/** Days whose closing waits to be confirmed: yesterday (money moved, not closed) and today from 8 pm. Older days have closed by themselves. */
function cash_pending(): array
{
    if (!cash_ready()) return [];
    try { cash_autoclose(); } catch (Throwable $e) { /* never stops a page */ }
    $days = [];
    $y = date('Y-m-d', strtotime(today() . ' -1 day'));
    foreach (array_column(all("SELECT day FROM cash_days WHERE closed_at IS NULL AND day < ? ORDER BY day LIMIT 10", [$y]), 'day') as $d) $days[] = $d;   // older ones not closed yet (the once-a-day run comes tomorrow)
    if (!(($r = cash_day_row($y)) && $r['closed_at']) && cash_day_busy($y)) $days[] = $y;
    if ((int) date('G') >= 20 && !(($t = cash_day_row(today())) && $t['closed_at']) && cash_day_busy(today())) $days[] = today();
    return $days;
}

/** One line for the header alert, or null. */
function cash_alert(): ?string
{
    if (!cash_ready() || !can('books.manage')) return null;
    $p = cash_pending();
    if (!$p) return null;
    return count($p) === 1 ? ($p[0] === today() ? 'Confirm today\'s closing' : 'Confirm the closing of ' . date('d-M', strtotime($p[0]))) : 'Confirm the closing of ' . count($p) . ' days';
}

/** How a day stands: closed (confirmed by whom / by itself), its opening from the day before. */
function cash_day_state(string $day): array
{
    $row = cash_day_row($day);
    $prev = cash_day_row(date('Y-m-d', strtotime($day . ' -1 day')));
    $who = fn($id) => $id ? (string) scalar("SELECT name FROM users WHERE id = ?", [(int) $id]) : '';
    $y = date('Y-m-d', strtotime(today() . ' -1 day'));
    return [
        'closed' => $row && $row['closed_at'] ? ['amount' => (float) $row['closing'], 'at' => $row['closed_at'], 'auto' => !$row['closed_by'], 'by' => $who($row['closed_by'])] : null,
        'prev' => $prev && $prev['closed_at'] ? ['amount' => (float) $prev['closing'], 'auto' => !$prev['closed_by'], 'by' => $who($prev['closed_by'])] : null,
        // closes by itself at the end of the next day
        'auto_on' => $day >= $y && !($row && $row['closed_at']) ? date('Y-m-d', strtotime($day . ' +1 day')) : null,
    ];
}

/**
 * The day's summary for the closing, per account (cash in hand and each bank):
 *   bills    every bill of the day: paid by cash / bank / cheque, or left on credit
 *   groups   money in: sales paid, old dues collected, other money in (loan taken, owner, withdrawn …);
 *            money out: suppliers paid, loan instalments, refunds, other; expenses; moved between cash and bank
 *   accounts opening, in, out, closing of each account; totals cash / bank.
 */
function cash_day_summary(string $day): array
{
    $A = book_accounts();
    $G = [];
    $add = function (string $g, array $r, int $acc, float $amt) use (&$G, $A) {
        $tr = $r['kind'] === 'transfer' && (string) ($r['ref'] ?? '') !== '';   // a money entry: its note says what it was (EMI 3 of 52 · lender, deposit …)
        $G[$g]['rows'][] = ['label' => (string) $r['label'], 'party' => $tr ? (string) $r['ref'] : (string) ($r['party'] ?? ''), 'ref' => $tr ? '' : (string) ($r['ref'] ?? ''), 'link' => (string) ($r['link'] ?? ''),
                            'acc' => $acc, 'acc_name' => $A[$acc]['name'] ?? '', 'amount' => round($amt, 2), 'at' => (string) ($r['at'] ?? '')];
        $G[$g][$acc === 0 ? 'cash' : 'bank'] = round(($G[$g][$acc === 0 ? 'cash' : 'bank'] ?? 0) + $amt, 2);
    };
    $accounts = []; $seen = [];
    foreach ($A as $id => $a) {
        $B = book_rows($id, $day, $day);
        $accounts[] = ['id' => $id, 'name' => $a['name'], 'qr' => $a['settles_to'], 'opening' => $B['opening'], 'in' => $B['in'], 'out' => $B['out'], 'closing' => $B['closing']];
        foreach ($B['rows'] as $r) {
            $in = (float) $r['in']; $out = (float) $r['out'];
            if ($r['kind'] === 'transfer' && $r['from_acc'] !== null && $r['to_acc'] !== null) {   // one line per move: out of one account, into the other
                $k = $id === 0 ? 'cash' : 'bank';
                $G['moved'][$k] = round(($G['moved'][$k] ?? 0) + $in - $out, 2);
                if (!isset($seen[$r['src']])) {
                    $seen[$r['src']] = count($G['moved']['rows'] ?? []);
                    $G['moved']['rows'][] = ['label' => (string) $r['label'], 'party' => (string) ($r['ref'] ?? '') ?: (string) $r['label'], 'ref' => '', 'link' => (string) ($r['link'] ?? ''),
                                             'acc' => $id, 'acc_name' => $A[$id]['name'] ?? '', 'amount' => round($in - $out, 2), 'cash' => 0.0, 'bank' => 0.0, 'at' => (string) ($r['at'] ?? '')];
                }
                $G['moved']['rows'][$seen[$r['src']]][$k] = round($G['moved']['rows'][$seen[$r['src']]][$k] + $in - $out, 2);
                continue;
            }
            $loan = !empty($r['loan_id']);
            $g = match (true) {
                $r['kind'] === 'sale' && $in > 0 => 'sales',
                $r['kind'] === 'receipt' || ($r['kind'] === 'cheque' && $in > 0) => 'collected',
                $r['kind'] === 'payment' || ($r['kind'] === 'cheque' && $out > 0) => 'suppliers',
                $r['kind'] === 'expense' => 'expenses',
                $r['kind'] === 'transfer' && $loan && $out > 0 => 'loans',
                in_array($r['kind'], ['paid_customer', 'sale_return', 'sale'], true) => 'refunds',
                default => $in > 0 ? 'other_in' : 'other_out',
            };
            $add($g, $r, $id, $in > 0 ? $in : $out);
        }
    }
    $T = ['sales' => 'Sales (bills paid)', 'collected' => 'Old dues collected', 'other_in' => 'Other money in', 'suppliers' => 'Paid to suppliers', 'loans' => 'Loan instalments (EMI)',
          'refunds' => 'Refunds to customers', 'other_out' => 'Other money out', 'expenses' => 'Expenses', 'moved' => 'Moved between cash and bank'];
    $dir = ['sales' => 'in', 'collected' => 'in', 'other_in' => 'in', 'suppliers' => 'out', 'loans' => 'out', 'refunds' => 'out', 'other_out' => 'out', 'expenses' => 'out', 'moved' => 'move'];
    $groups = [];
    foreach ($T as $k => $title) if (!empty($G[$k]['rows'])) $groups[] = ['key' => $k, 'title' => $title, 'dir' => $dir[$k], 'rows' => $G[$k]['rows'],
        'cash' => $G[$k]['cash'] ?? 0.0, 'bank' => $G[$k]['bank'] ?? 0.0, 'total' => round(($G[$k]['cash'] ?? 0) + ($G[$k]['bank'] ?? 0), 2)];
    $sum = fn(string $d, string $w) => round(array_sum(array_map(fn($g) => $g['dir'] === $d ? $g[$w] : 0, $groups)), 2);
    $bills = []; $bt = ['count' => 0, 'total' => 0.0, 'cash' => 0.0, 'bank' => 0.0, 'cheque' => 0.0, 'credit' => 0.0];
    foreach (all("SELECT id, invoice_no, customer_name, total, paid_amount, payment_mode, day_bill_id, created_at" . (pay_accounts_ready() ? ', account_id' : '') . " FROM invoices WHERE account_only = 0 AND invoice_date = ? ORDER BY created_at, id", [$day]) as $i) {
        $paid = (float) $i['paid_amount']; $acc = abs($paid) > 0.004 ? book_pay_account($i['payment_mode'], $i['account_id'] ?? 0, $A) : null;
        $how = $acc === null ? '' : ($acc === 'cheque' ? 'cheque' : ($acc === 0 ? 'cash' : 'bank'));
        $credit = max(0, round((float) $i['total'] - max(0, $paid), 2));
        $bills[] = ['id' => (int) $i['id'], 'no' => $i['invoice_no'], 'party' => (string) ($i['customer_name'] ?: 'Walk-in'), 'total' => (float) $i['total'], 'paid' => $paid,
                    'how' => $how, 'mode' => (string) $i['payment_mode'], 'credit' => $credit, 'link' => 'admin/invoices/view.php?id=' . $i['id'], 'at' => substr((string) $i['created_at'], 11, 5)];
        $bt['count']++; $bt['total'] += (float) $i['total']; $bt['credit'] += $credit; if ($how !== '') $bt[$how] += $paid;
    }
    $bt = array_map(fn($v) => is_float($v) ? round($v, 2) : $v, $bt);
    $cash = array_values(array_filter($accounts, fn($a) => $a['id'] === 0))[0];
    $banks = array_values(array_filter($accounts, fn($a) => $a['id'] !== 0));
    $bk = fn(string $k) => round(array_sum(array_column($banks, $k)), 2);
    return ['day' => $day, 'accounts' => $accounts, 'bills' => $bills, 'bills_total' => $bt, 'groups' => $groups,
            'in' => ['cash' => $sum('in', 'cash'), 'bank' => $sum('in', 'bank')], 'out' => ['cash' => $sum('out', 'cash'), 'bank' => $sum('out', 'bank')],
            'opening' => ['cash' => $cash['opening'], 'bank' => $bk('opening')], 'closing' => ['cash' => $cash['closing'], 'bank' => $bk('closing')]];
}

/**
 * Books one explanation of a difference on $day. $dir 'out' = cash went out without an entry (less in the drawer),
 * 'in' = cash came in without an entry (more in the drawer). Kinds: expense (category), bank (deposit / withdraw, bank id),
 * owner, sale (bill not entered), other. Supplier / customer payments and loans use their own screens. Returns a label.
 */
function cash_adjust(string $day, string $dir, string $kind, float $amount, array $d, int $uid): string
{
    if ($amount <= 0) throw new RuntimeException('Enter the amount.');
    $note = mb_substr(trim((string) ($d['note'] ?? '')), 0, 200);
    if ($kind === 'expense') {
        if ($dir !== 'out') throw new RuntimeException('An expense takes money out.');
        $cat = mb_substr(trim((string) ($d['category'] ?? '')), 0, 80);
        if ($cat === '') throw new RuntimeException('Choose the expense category.');
        insert('expenses', ['category' => $cat, 'amount' => $amount, 'spent_on' => $day, 'paid_to' => mb_substr(trim((string) ($d['paid_to'] ?? '')), 0, 150) ?: null,
                            'mode' => 'Cash', 'note' => $note ?: 'Entered at the cash count', 'created_by' => $uid]);
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$cat]);
        return 'Expense · ' . $cat;
    }
    $bank = null;
    if ($kind === 'bank') {
        $bank = (int) ($d['bank_id'] ?? 0);
        if ($bank <= 0 || !one("SELECT id FROM bank_accounts WHERE id = ? AND active = 1", [$bank])) throw new RuntimeException('Choose the bank account.');
    }
    $labels = ['out' => ['bank' => 'Deposited in the bank', 'owner' => 'Owner took cash', 'other' => 'Cash short'],
               'in'  => ['bank' => 'Withdrawn from the bank', 'owner' => 'Owner\'s money in', 'sale' => 'Sale not billed', 'other' => 'Cash extra']];
    if (!isset($labels[$dir][$kind])) throw new RuntimeException('Choose why.');
    if ($kind === 'other' && $note === '') throw new RuntimeException('Write what it was.');
    $label = $labels[$dir][$kind];
    insert('money_transfers', ['entry_date' => $day, 'from_acc' => $dir === 'out' ? 0 : $bank, 'to_acc' => $dir === 'out' ? $bank : 0, 'amount' => $amount,
                               'note' => mb_substr($label . ($note !== '' ? ': ' . $note : ''), 0, 255), 'created_by' => $uid, 'cash_day' => $day]);
    return $label;
}

/** Days are closed in order: a day can't be confirmed while one before it still waits (its bank difference would be booked on both days). */
function cash_close_check(string $day): void
{
    foreach (cash_pending() as $d) if ($d < $day) throw new RuntimeException('Confirm the closing of ' . date('d-M-Y', strtotime($d)) . ' first, then ' . date('d-M-Y', strtotime($day)) . '. Nothing was saved.');
}

/** Opens ($what 'open') or closes ('close') $day with the counted cash; the books must agree (±₹1) — explain the difference first. */
function cash_count(string $day, string $what, float $counted, int $uid, string $note = ''): array
{
    if ($day > today()) throw new RuntimeException('That day has not come yet.');
    $b = cash_book($day);
    // the drawer is counted as it is now: opened late in the day it already holds the day's sales — the books' cash at that moment
    $expected = $b['closing'];
    if (abs($counted - $expected) > 1) throw new RuntimeException('The count differs from the books by ₹' . number_format(abs($counted - $expected), 2) . ' — explain it first.');
    $row = cash_day_row($day);
    $set = $what === 'open'
        ? ['opening' => round($counted - $b['in'] + $b['out'], 2), 'opening_expected' => $b['opening'], 'opened_by' => $uid, 'opened_at' => date('Y-m-d H:i:s')]   // the morning's cash, worked back from the count
        : ['closing' => $counted, 'closing_expected' => $expected, 'closed_by' => $uid, 'closed_at' => date('Y-m-d H:i:s')];
    if ($what === 'close' && (!$row || !$row['opened_at'])) $set += ['opening' => $b['opening'], 'opening_expected' => $b['opening'], 'opened_by' => $uid, 'opened_at' => date('Y-m-d H:i:s')];
    if ($note !== '') $set['note'] = mb_substr($note, 0, 255);
    if ($row) update('cash_days', $set, 'day = :d', ['d' => $day]); else insert('cash_days', ['day' => $day] + $set);
    return cash_day_row($day);
}

/**
 * Would new opening balances change days that are already confirmed? Then the question to ask first, with the balances they lead to; null = nothing to ask.
 * (2026-12-23: the evening's figures were typed as the opening of three days before, so the money of those days counted twice.)
 */
function cash_openings_ask(string $date, array $amounts): ?string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return null;   // refused when saved
    $day = scalar("SELECT MAX(day) FROM cash_days WHERE closed_by IS NOT NULL AND day >= ?", [$date]);
    if (!$day) return null;
    $was = book_balances();
    $cache = &settings_cache(); $keep = $cache;
    db()->beginTransaction();
    try { cash_set_openings($date, $amounts); $new = book_balances(); }
    finally { db()->rollBack(); $cache = $keep; }
    $l = [];
    foreach ($new as $id => $a) if (abs($a['balance'] - $was[$id]['balance']) > 0.004) $l[] = $a['name'] . ': ' . inr($was[$id]['balance']) . ' becomes ' . inr($a['balance']);
    if (!$l) return null;
    return 'Closings up to ' . date('d-M-Y', strtotime($day)) . ' are already confirmed. An opening balance is the money at the START of ' . date('d-M-Y', strtotime($date))
        . ', before that day\'s sales and payments. With these figures the balance now changes. ' . implode('. ', $l) . '. If you want to correct today\'s money, use Confirm the closing instead.';
}

/**
 * Sets the opening balance of cash in hand and of each bank account as on $date (the books of each account start that day).
 * $amounts: [account id => amount]; 0 = cash in hand. Returns the total opening.
 */
function cash_set_openings(string $date, array $amounts): float
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date) || $date > today()) throw new RuntimeException('Choose the date of the opening balances (today or before).');
    $A = book_accounts();
    $total = 0.0;
    in_tx(function () use ($amounts, $date, $A, &$total) {
        foreach ($amounts as $id => $amt) {
            $id = (int) $id; $amt = round((float) $amt, 2);
            if ($id === 0) { save_setting('cash_opening_balance', (string) $amt); save_setting('cash_opening_date', $date); }
            elseif ($id > 0 && isset($A[$id])) q("UPDATE bank_accounts SET opening_balance = ?, opening_date = ? WHERE id = ?", [$amt, $date, $id]);
            else continue;
            $total += $amt;
        }
    });
    return round($total, 2);
}

/** Adds a bank account (current, CC / OD, savings …) with its opening balance as on $date. The first one becomes the default. Returns its id.
 *  $settles: it is a merchant QR, and its money is deposited in this bank account (V073). */
function cash_bank_add(string $name, float $opening, string $date, bool $cheques = false, int $settles = 0): int
{
    $name = mb_substr(trim($name), 0, 100);
    if ($name === '') throw new RuntimeException('Type the bank account name, e.g. "SBI current account".');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > today()) $date = today();
    if (one("SELECT id FROM bank_accounts WHERE name = ? AND active = 1", [$name])) throw new RuntimeException('There is already a bank account with that name.');
    if ($settles !== 0) {   // -1 = a merchant QR without its bank account: refused
        qr_link_check($settles);
        return (int) insert('bank_accounts', ['name' => $name, 'opening_balance' => round($opening, 2), 'opening_date' => $date, 'active' => 1, 'is_default' => 0, 'modes' => null, 'settles_to' => $settles]);
    }
    $first = !scalar("SELECT 1 FROM bank_accounts WHERE active = 1");
    if (!$first && $cheques) money_accounts_freeze();   // older cheques stay in the account they are in
    return (int) insert('bank_accounts', ['name' => $name, 'opening_balance' => round($opening, 2), 'opening_date' => $date, 'active' => 1, 'is_default' => $first ? 1 : 0,
                                          'modes' => $first ? 'UPI,Card,Bank Transfer' . ($cheques ? ',Cheque' : '') : ($cheques ? 'Cheque' : null)]);
}

/** Each bank's figure typed at the closing against the books: [[id, name, books, typed, diff]] of the ones that differ by more than ₹1. */
function cash_bank_diffs(string $day, array $typed): array
{
    $o = [];
    foreach (book_accounts() as $id => $a) {
        if ($id <= 0 || $a['settles_to'] || !array_key_exists($id, $typed) || $typed[$id] === '' || $typed[$id] === null) continue;
        $books = book_rows($id, $day, $day)['closing']; $t = round((float) $typed[$id], 2);
        if (abs($t - $books) > 1) $o[] = ['id' => $id, 'name' => $a['name'], 'books' => $books, 'typed' => $t, 'diff' => round($t - $books, 2)];
    }
    return $o;
}

/** Books each bank difference as a money entry on $day (bank charges, interest, money not entered …), so the bank agrees with the books. */
function cash_bank_match(string $day, array $typed, int $uid, string $note = ''): int
{
    $n = 0;
    foreach (cash_bank_diffs($day, $typed) as $d) {
        insert('money_transfers', ['entry_date' => $day, 'from_acc' => $d['diff'] < 0 ? $d['id'] : null, 'to_acc' => $d['diff'] < 0 ? null : $d['id'], 'amount' => abs($d['diff']),
            'note' => mb_substr('Bank balance matched at the closing' . (trim($note) !== '' ? ': ' . trim($note) : ''), 0, 255), 'created_by' => $uid, 'cash_day' => $day]);
        cash_bank_rematch($day, $d['id'], $d['diff']);
        $n++;
    }
    return $n;
}

/** A difference booked on $day also moves the days after it: the next one already matched for this bank keeps the balance typed then. */
function cash_bank_rematch(string $day, int $bank, float $diff): void
{
    $t = one("SELECT * FROM money_transfers WHERE cash_day > ? AND note LIKE 'Bank balance matched at the closing%' AND (from_acc = ? OR to_acc = ?) ORDER BY cash_day, id LIMIT 1", [$day, $bank, $bank]);
    if (!$t) return;
    $left = round(((int) $t['to_acc'] === $bank && $t['to_acc'] !== null ? 1 : -1) * (float) $t['amount'] - $diff, 2);
    if (abs($left) < 0.005) q("DELETE FROM money_transfers WHERE id = ?", [$t['id']]);
    else q("UPDATE money_transfers SET from_acc = ?, to_acc = ?, amount = ? WHERE id = ?", [$left < 0 ? $bank : null, $left < 0 ? null : $bank, abs($left), $t['id']]);
}

/* ---------------------------------------------------------------- loans */

const LOAN_EVERY = ['day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month'];

/** V066 applied (no interest / total to return, supplier's bills in instalments)? Before it, loans work as they did. */
function loan_details_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = cash_ready() && all("SHOW COLUMNS FROM loans LIKE 'repay_total'") && all("SHOW COLUMNS FROM supplier_payments LIKE 'loan_id'"); } catch (Throwable $e) { $ok = false; } }
    return (bool) $ok;
}

/** Due date of instalment $n (1 = the first). Months keep the first one's day (31 Jan → 28 Feb → 31 Mar). */
function loan_due_date(string $first, string $every, int $n): string
{
    $n--;
    if ($every !== 'month') return date('Y-m-d', strtotime($first . ' +' . ($every === 'day' ? $n : $n * 7) . ' days'));
    [$y, $m, $d] = array_map('intval', explode('-', $first));
    $m += $n; $y += intdiv($m - 1, 12); $m = ($m - 1) % 12 + 1;
    return sprintf('%04d-%02d-%02d', $y, $m, min($d, (int) date('t', mktime(0, 0, 0, $m, 1, $y))));
}

/** Instalments due from the first one up to $day, that day included. */
function loan_due_count(string $first, string $every, string $day): int
{
    if ($day < $first) return 0;
    if ($every !== 'month') return intdiv((int) (new DateTime($first))->diff(new DateTime($day))->days, $every === 'day' ? 1 : 7) + 1;
    $n = ((int) substr($day, 0, 4) - (int) substr($first, 0, 4)) * 12 + (int) substr($day, 5, 2) - (int) substr($first, 5, 2);
    return $n + (loan_due_date($first, $every, $n + 1) <= $day ? 1 : 0);
}

/** May loan money go through this account: cash, a bank, or (no bank account added yet) the books' own "Bank / UPI" (-1)? */
function loan_account_ok(int $acc): bool
{
    return $acc === 0 || ($acc === -1 ? isset(book_accounts()[-1]) : (bool) one("SELECT id FROM bank_accounts WHERE id = ? AND active = 1", [$acc]));
}

/** Records a loan (money taken, or a supplier's bills to pay in instalments) with its repeating reminder. Returns the loan id. */
function loan_save(array $d, int $uid): int
{
    $more = loan_details_ready();
    $kind = $more && ($d['kind'] ?? '') === 'supplier' ? 'supplier' : 'money';
    $lender = mb_substr(trim((string) ($d['lender'] ?? '')), 0, 120);
    $sup = null;
    if ($kind === 'supplier') {
        $sup = one("SELECT id, name FROM suppliers WHERE id = ?", [(int) ($d['supplier_id'] ?? 0)]);
        if (!$sup) throw new RuntimeException('Choose the supplier.');
        $lender = mb_substr($sup['name'], 0, 120);
    }
    $amt = round((float) ($d['principal'] ?? 0), 2);
    $emi = round((float) ($d['emi_amount'] ?? 0), 2);
    $every = array_key_exists($d['emi_every'] ?? '', LOAN_EVERY) ? $d['emi_every'] : 'month';
    $first = (string) ($d['first_emi'] ?? '');
    $taken = (string) ($d['taken_on'] ?? '') ?: today();
    $acc = $kind === 'supplier' ? 0 : (int) ($d['into_acc'] ?? 0);
    $rate = max(0, min(100, round((float) ($d['interest_rate'] ?? 0), 2)));
    $emis = max(0, min(5000, (int) ($d['emis'] ?? 0)));
    $total = round((float) ($d['repay_total'] ?? 0), 2);   // to give back in all; 0 = not sent (older app)
    if ($lender === '') throw new RuntimeException('Who gave the loan? (bank, finance or person)');
    if ($amt <= 0) throw new RuntimeException($sup ? 'Enter the amount to pay in instalments.' : 'Enter the loan amount.');
    if ($emi < 0 || $emi > $amt * 2) throw new RuntimeException('The EMI does not look right.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $first) || !strtotime($first)) throw new RuntimeException('Choose the date of the first EMI.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $taken) || $taken > today()) throw new RuntimeException('The date the loan was taken does not look right.');
    if ($first < $taken) throw new RuntimeException('The first instalment cannot be before the day the loan was taken.');
    if (!loan_account_ok($acc)) throw new RuntimeException('Choose where the money came: cash or a bank.');
    if ($total > 0) {
        if ($total < $amt) throw new RuntimeException('The total to give back is less than the amount taken.');
        if ($emi <= 0 && $emis > 0) $emi = ceil($total / $emis);           // whole rupees; the last one is smaller
        if ($emi <= 0) throw new RuntimeException('Enter how many instalments, or the amount of one.');
        $emis = (int) ceil(round($total / $emi, 6));                       // as many as the total needs
        if ($emis > 5000) throw new RuntimeException('That is too many instalments. Enter a bigger amount for one.');
    }
    db()->beginTransaction();
    try {
        $row = ['lender' => $lender, 'principal' => $amt, 'interest_rate' => $rate, 'emi_amount' => $emi, 'emi_every' => $every, 'emis' => $emis,
            'first_emi' => $first, 'taken_on' => $taken, 'into_acc' => $acc, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'created_by' => $uid];
        if ($more) $row += ['kind' => $kind, 'supplier_id' => $sup['id'] ?? null, 'repay_total' => $total > 0 ? $total : null,
            'phone' => mb_substr(trim((string) ($d['phone'] ?? '')), 0, 20) ?: null, 'ref_no' => mb_substr(trim((string) ($d['ref_no'] ?? '')), 0, 60) ?: null];
        $id = (int) insert('loans', $row);
        if ($kind === 'money') insert('money_transfers', ['entry_date' => $taken, 'from_acc' => null, 'to_acc' => $acc, 'amount' => $amt, 'note' => 'Loan from ' . $lender,
                                   'created_by' => $uid, 'loan_id' => $id]);
        if ($emi > 0) loan_remind(one("SELECT * FROM loans WHERE id = ?", [$id]), $first, $total > 0 ? min($emi, $total) : $emi);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return $id;
}

/** A repeating reminder for the instalments of a loan, from $due on. */
function loan_remind(array $l, string $due, float $amount): void
{
    $sup = ($l['kind'] ?? 'money') === 'supplier';
    $rid = (int) insert('task_reminders', ['kind' => 'payment', 'title' => mb_substr(($sup ? 'Instalment · ' : 'EMI · ') . $l['lender'], 0, 150), 'amount' => $amount, 'due_date' => $due,
        'supplier_id' => $sup ? $l['supplier_id'] : null, 'remind_before' => $l['emi_every'] === 'day' ? 0 : 1, 'repeat_every' => $l['emi_every'],
        'note' => ($sup ? 'Supplier bills ₹' : 'Loan ₹') . number_format((float) $l['principal']) . ((float) $l['interest_rate'] ? ' at ' . (float) $l['interest_rate'] . '%' : '')
                . ((int) $l['emis'] ? ' · ' . (int) $l['emis'] . ' instalments' : ''), 'created_by' => $l['created_by']]);
    q("UPDATE loans SET reminder_id = ?, active = 1 WHERE id = ?", [$rid, $l['id']]);
}

/** The payments made on a loan, oldest first: [id, date, amount, from]. */
function loan_payments(array $l): array
{
    if (($l['kind'] ?? 'money') === 'supplier')
        return array_map(fn($p) => ['id' => (int) $p['id'], 'date' => $p['paid_on'], 'amount' => (float) $p['amount'], 'from' => (string) $p['mode']],
            all("SELECT id, paid_on, amount, mode FROM supplier_payments WHERE loan_id = ? ORDER BY paid_on, id", [$l['id']]));
    $A = book_accounts(true);
    return array_map(fn($p) => ['id' => (int) $p['id'], 'date' => $p['entry_date'], 'amount' => (float) $p['amount'], 'from' => $A[(int) $p['from_acc']]['name'] ?? ''],
        all("SELECT id, entry_date, amount, from_acc FROM money_transfers WHERE loan_id = ? AND to_acc IS NULL ORDER BY entry_date, id", [$l['id']]));
}

/**
 * Where a loan stands on $day, worked out from the money paid (so part payments and extra payments count): total, paid, left, done (whole
 * instalments covered), next_due + next_amount, behind (amount overdue) + behind_n (instalments), ends (last due date).
 */
function loan_status(array $l, ?string $day = null): array
{
    $day ??= today();
    $pay = loan_payments($l);
    $paid = round(array_sum(array_column($pay, 'amount')), 2);
    $emi = (float) $l['emi_amount']; $n = (int) $l['emis']; $first = $l['first_emi']; $every = $l['emi_every'];
    $total = ($l['repay_total'] ?? null) !== null ? (float) $l['repay_total'] : ($n && $emi > 0 ? round($n * $emi, 2) : null);   // null = no fixed end
    $left = $total === null ? null : max(0, round($total - $paid, 2));
    $done = $emi > 0 ? (int) floor(($paid + 0.5) / $emi) : count($pay);
    if ($total !== null && $left <= 0.5) $done = $n ?: $done;
    $over = $total !== null && $left <= 0.5;
    $r = ['payments' => $pay, 'paid' => $paid, 'total' => $total, 'left' => $left, 'done' => $n ? min($done, $n) : $done, 'over' => $over,
          'next_due' => null, 'next_amount' => null, 'behind' => 0.0, 'behind_n' => 0, 'ends' => $n ? loan_due_date($first, $every, $n) : null];
    if ($emi <= 0 || $over) return $r;
    $r['next_due'] = loan_due_date($first, $every, $done + 1);
    $r['next_amount'] = round(min(($done + 1) * $emi, $total ?? INF) - $paid, 2);   // what is still missing of that instalment
    $due = loan_due_count($first, $every, date('Y-m-d', strtotime($day . ' -1 day')));   // overdue = due before today
    if ($n) $due = min($due, $n);
    $r['behind'] = max(0, round(min($due * $emi, $total ?? INF) - $paid, 2));
    $r['behind_n'] = $r['behind'] > 0.5 ? max(1, $due - $done) : 0;
    if ($r['behind'] <= 0.5) $r['behind'] = 0.0;
    return $r;
}

/** After a payment: the loan ends when all is paid (its reminder goes), else its reminder moves to the next instalment. */
function loan_refresh(int $id): void
{
    $l = one("SELECT * FROM loans WHERE id = ?", [$id]);
    if (!$l || !$l['active']) return;
    $s = loan_status($l);
    if ($s['over']) {
        q("UPDATE loans SET active = 0 WHERE id = ?", [$id]);
        if ($l['reminder_id']) task_reminder_delete((int) $l['reminder_id']);
    } elseif ($l['reminder_id'] && $s['next_due']) {
        q("UPDATE task_reminders SET due_date = ?, amount = ?, status = 'open' WHERE id = ?", [$s['next_due'], $s['next_amount'], (int) $l['reminder_id']]);
    }
}

/** The payment mode that books a supplier payment on this account (0 cash, a bank; -1 = Bank / UPI when the shop has no bank account). */
function loan_supplier_mode(int $acc): string
{
    if ($acc === 0) return 'Cash';
    $A = book_accounts();
    if (isset($A[$acc])) foreach (array_unique(array_merge(['Bank Transfer', 'UPI', 'Card'], $A[$acc]['modes'])) as $m) if (book_mode_account($m, $A, 'out') === $acc) return $m;
    if (isset($A[$acc]) && pay_accounts_ready()) return 'Bank Transfer';   // V072: the payment itself names the account
    throw new RuntimeException(isset($A[$acc]) ? 'Payments to suppliers do not go through ' . $A[$acc]['name'] . '. Choose cash or another bank.' : 'Choose cash or a bank.');
}

/** Pays one instalment (or any amount) from cash / a bank. For a supplier's bills it is a payment to the supplier. */
function loan_pay(int $id, int $acc, float $amount, int $uid, string $on = '', string $note = ''): int
{
    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    try {
        $l = one("SELECT * FROM loans WHERE id = ? AND active = 1 FOR UPDATE", [$id]);
        if (!$l) throw new RuntimeException('Loan not found.');
        if ($amount <= 0) throw new RuntimeException('Enter the EMI amount.');
        $s = loan_status($l);
        if ($s['left'] !== null && ($l['repay_total'] ?? null) !== null && $amount > $s['left'] + 0.5) throw new RuntimeException('Only ₹' . number_format($s['left'], 2) . ' is left to pay.');
        $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) && $on <= today() ? $on : today();
        $n = count($s['payments']) + 1;
        $note = mb_substr(trim($note), 0, 100);
        $supplier = ($l['kind'] ?? 'money') === 'supplier';
        $text = mb_substr(($supplier ? 'Instalment ' : 'EMI ') . $n . ($l['emis'] ? ' of ' . $l['emis'] : '') . ($supplier ? '' : ' · ' . $l['lender']) . ($note !== '' ? ' · ' . $note : ''), 0, 255);
        if ($supplier) {
            $pid = (int) insert('supplier_payments', ['supplier_id' => $l['supplier_id'], 'purchase_id' => null, 'amount' => round($amount, 2), 'mode' => loan_supplier_mode($acc),
                                         'paid_on' => $on, 'note' => $text, 'created_by' => $uid, 'loan_id' => $id]);
            pay_account_set('supplier_payments', $pid, $acc);
        } else {
            if (!loan_account_ok($acc)) throw new RuntimeException('Choose cash or a bank.');
            $pid = (int) insert('money_transfers', ['entry_date' => $on, 'from_acc' => $acc, 'to_acc' => null, 'amount' => round($amount, 2), 'note' => $text, 'created_by' => $uid, 'loan_id' => $id]);
        }
        loan_refresh($id);
        if ($own) db()->commit();
        return $pid;
    } catch (Throwable $e) { if ($own) db()->rollBack(); throw $e; }
}

/** Ends a loan by hand: nothing more to pay (settled / let off), its payments stay. One entered by mistake (nothing paid yet) is removed with its money entry. */
function loan_close(int $id, bool $remove): void
{
    $l = one("SELECT * FROM loans WHERE id = ?", [$id]);
    if (!$l) throw new RuntimeException('Loan not found.');
    if ($remove && loan_payments($l)) throw new RuntimeException('Instalments are already paid on this loan. Close it instead.');
    if (!$remove && !loan_details_ready()) throw new RuntimeException('Needs the database update (V066).');
    db()->beginTransaction();
    try {
        if ($l['reminder_id']) task_reminder_delete((int) $l['reminder_id']);
        if ($remove) { q("DELETE FROM money_transfers WHERE loan_id = ?", [$id]); q("DELETE FROM loans WHERE id = ?", [$id]); }
        else q("UPDATE loans SET active = 0, settled = 1 WHERE id = ?", [$id]);
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
}

/** Loans with where each stands (loan_status); $all: the finished ones too. */
function loans_list(bool $all = false): array
{
    // a finished loan whose payment was deleted or changed since: open again, reminded again
    if (loan_details_ready()) foreach (all("SELECT * FROM loans WHERE active = 0 AND settled = 0 AND repay_total IS NOT NULL") as $l) {
        $s = loan_status($l);
        if (!$s['over'] && $s['next_due']) loan_remind($l, $s['next_due'], $s['next_amount']);
    }
    $acc = array_map(fn($a) => $a['name'], book_accounts(true));
    return array_map(function ($l) use ($acc) {
        $s = loan_status($l);
        return ['id' => (int) $l['id'], 'kind' => $l['kind'] ?? 'money', 'supplier_id' => (int) ($l['supplier_id'] ?? 0) ?: null, 'lender' => $l['lender'],
            'phone' => (string) ($l['phone'] ?? ''), 'ref_no' => (string) ($l['ref_no'] ?? ''), 'note' => (string) $l['note'],
            'principal' => (float) $l['principal'], 'rate' => (float) $l['interest_rate'], 'interest' => $s['total'] === null ? null : max(0, round($s['total'] - (float) $l['principal'], 2)),
            'emi' => (float) $l['emi_amount'], 'every' => $l['emi_every'], 'emis' => (int) $l['emis'], 'emis_paid' => $s['done'], 'first_emi' => $l['first_emi'],
            'taken_on' => $l['taken_on'], 'into_acc' => (int) $l['into_acc'], 'into' => $acc[(int) $l['into_acc']] ?? '', 'active' => (bool) $l['active'], 'settled' => !empty($l['settled']),
            'paid' => $s['paid'], 'total' => $s['total'], 'left' => $s['left'], 'next_due' => $l['active'] ? $s['next_due'] : null, 'next_amount' => $s['next_amount'],
            'behind' => $l['active'] ? $s['behind'] : 0, 'behind_n' => $l['active'] ? $s['behind_n'] : 0, 'ends' => $s['ends'], 'payments' => array_slice(array_reverse($s['payments']), 0, 100)];
    }, all("SELECT * FROM loans" . ($all ? '' : ' WHERE active = 1') . " ORDER BY active DESC, taken_on DESC, id DESC LIMIT 200"));
}
