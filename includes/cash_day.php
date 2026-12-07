<?php
/**
 * V059 (app 1.35): the day's cash, loans, and time spent per login.
 *  - Open the day: count the cash in hand in the morning. It must match what the books say (the last closing); a difference is
 *    explained first (expense, supplier paid, deposited in the bank, owner took / gave, loan taken, bill not entered …) and each
 *    explanation is booked, so the books and the drawer agree again.
 *  - Close the day: count the cash at night, against the books; the same explanations. Until a day is closed the app shows an
 *    alert in its header.
 *  - Loans: taking one books the money in (cash or a bank), each EMI paid books it out; a repeating reminder tells when it is due.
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

/** Days opened but not closed before today (and today after 8 pm). [] before the shop first opens a day. */
function cash_pending(): array
{
    if (!cash_ready()) return [];
    $days = array_column(all("SELECT day FROM cash_days WHERE closed_at IS NULL AND opened_at IS NOT NULL AND day < CURDATE() ORDER BY day LIMIT 10"), 'day');
    if ((int) date('G') >= 20 && ($t = cash_day_row(today())) && $t['opened_at'] && !$t['closed_at']) $days[] = today();
    return $days;
}

/** One line for the app's header alert, or null. */
function cash_alert(): ?string
{
    if (!cash_ready() || !can('books.manage')) return null;
    $p = cash_pending();
    if ($p) return count($p) === 1 ? ($p[0] === today() ? 'Close today\'s cash' : 'Close the cash of ' . date('d-M', strtotime($p[0]))) : 'Close the cash of ' . count($p) . ' days';
    $t = cash_day_row(today());
    if ((!$t || !$t['opened_at']) && all("SELECT day FROM cash_days LIMIT 1")) return 'Open today\'s cash';   // once the shop has started using it
    return null;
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

/* ---------------------------------------------------------------- loans */

const LOAN_EVERY = ['day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month'];

/** Takes a loan: the money comes into cash / a bank, and a repeating reminder for the EMI. Returns the loan id. */
function loan_save(array $d, int $uid): int
{
    $lender = mb_substr(trim((string) ($d['lender'] ?? '')), 0, 120);
    $amt = round((float) ($d['principal'] ?? 0), 2);
    $emi = round((float) ($d['emi_amount'] ?? 0), 2);
    $every = array_key_exists($d['emi_every'] ?? '', LOAN_EVERY) ? $d['emi_every'] : 'month';
    $first = (string) ($d['first_emi'] ?? '');
    $taken = (string) ($d['taken_on'] ?? '') ?: today();
    $acc = (int) ($d['into_acc'] ?? 0);
    if ($lender === '') throw new RuntimeException('Who gave the loan? (bank, finance or person)');
    if ($amt <= 0) throw new RuntimeException('Enter the loan amount.');
    if ($emi < 0 || $emi > $amt * 2) throw new RuntimeException('The EMI does not look right.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $first) || !strtotime($first)) throw new RuntimeException('Choose the date of the first EMI.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $taken) || $taken > today()) throw new RuntimeException('The date the loan was taken does not look right.');
    if ($acc !== 0 && !one("SELECT id FROM bank_accounts WHERE id = ? AND active = 1", [$acc])) throw new RuntimeException('Choose where the money came: cash or a bank.');
    $rate = max(0, min(100, round((float) ($d['interest_rate'] ?? 0), 2)));
    $emis = max(0, min(1000, (int) ($d['emis'] ?? 0)));
    db()->beginTransaction();
    try {
        $id = (int) insert('loans', ['lender' => $lender, 'principal' => $amt, 'interest_rate' => $rate, 'emi_amount' => $emi, 'emi_every' => $every, 'emis' => $emis,
            'first_emi' => $first, 'taken_on' => $taken, 'into_acc' => $acc, 'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null, 'created_by' => $uid]);
        insert('money_transfers', ['entry_date' => $taken, 'from_acc' => null, 'to_acc' => $acc, 'amount' => $amt, 'note' => 'Loan from ' . $lender,
                                   'created_by' => $uid, 'loan_id' => $id]);
        if ($emi > 0) {
            $rid = (int) insert('task_reminders', ['kind' => 'payment', 'title' => 'EMI · ' . $lender, 'amount' => $emi, 'due_date' => $first,
                                                    'remind_before' => $every === 'day' ? 0 : 1, 'repeat_every' => $every, 'note' => 'Loan ₹' . number_format($amt) . ($rate ? ' at ' . $rate . '%' : ''), 'created_by' => $uid]);
            q("UPDATE loans SET reminder_id = ? WHERE id = ?", [$rid, $id]);
        }
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return $id;
}

/** Pays one EMI from cash / a bank (booked out of that account). */
function loan_pay(int $id, int $acc, float $amount, int $uid, string $on = ''): void
{
    $l = one("SELECT * FROM loans WHERE id = ? AND active = 1", [$id]);
    if (!$l) throw new RuntimeException('Loan not found.');
    if ($amount <= 0) throw new RuntimeException('Enter the EMI amount.');
    if ($acc !== 0 && !one("SELECT id FROM bank_accounts WHERE id = ? AND active = 1", [$acc])) throw new RuntimeException('Choose cash or a bank.');
    $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) && $on <= today() ? $on : today();
    $n = (int) scalar("SELECT COUNT(*) FROM money_transfers WHERE loan_id = ? AND to_acc IS NULL", [$id]) + 1;
    insert('money_transfers', ['entry_date' => $on, 'from_acc' => $acc, 'to_acc' => null, 'amount' => round($amount, 2),
                               'note' => 'EMI ' . $n . ($l['emis'] ? ' of ' . $l['emis'] : '') . ' · ' . $l['lender'], 'created_by' => $uid, 'loan_id' => $id]);
    if ($l['emis'] && $n >= (int) $l['emis']) {   // the last EMI: the loan is over, its reminder stops
        q("UPDATE loans SET active = 0 WHERE id = ?", [$id]);
        if ($l['reminder_id']) q("DELETE FROM task_reminders WHERE id = ?", [(int) $l['reminder_id']]);
    }
}

/** Loans with what is paid so far. */
function loans_list(bool $all = false): array
{
    $rows = all("SELECT l.*, COALESCE(SUM(CASE WHEN t.to_acc IS NULL THEN t.amount END), 0) paid, COUNT(CASE WHEN t.to_acc IS NULL THEN 1 END) emis_paid
                 FROM loans l LEFT JOIN money_transfers t ON t.loan_id = l.id" . ($all ? '' : ' WHERE l.active = 1') . " GROUP BY l.id ORDER BY l.active DESC, l.taken_on DESC");
    $r = $rows ? all("SELECT id, due_date FROM task_reminders WHERE id IN (" . implode(',', array_map(fn($x) => (int) $x['reminder_id'], $rows)) . ")") : [];
    $due = array_column($r, 'due_date', 'id');
    return array_map(fn($l) => ['id' => (int) $l['id'], 'lender' => $l['lender'], 'principal' => (float) $l['principal'], 'rate' => (float) $l['interest_rate'],
        'emi' => (float) $l['emi_amount'], 'every' => $l['emi_every'], 'emis' => (int) $l['emis'], 'emis_paid' => (int) $l['emis_paid'], 'paid' => (float) $l['paid'],
        'taken_on' => $l['taken_on'], 'next_due' => $due[(int) $l['reminder_id']] ?? null, 'into_acc' => (int) $l['into_acc'], 'active' => (bool) $l['active'],
        'left' => $l['emis'] ? max(0, (int) $l['emis'] - (int) $l['emis_paid']) * (float) $l['emi_amount'] : null], $rows);
}
