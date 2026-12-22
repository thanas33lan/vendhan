<?php
/**
 * Own reminders (migration V042, table task_reminders): a post-dated cheque given to a supplier / received from a
 * customer, a payment to make, or any to-do — once, every week or every month. Each shows in the header "Today"
 * strip from `remind_before` days before its date until it is marked done (a repeating one then moves on to its
 * next date). Entered on Reminders → Cheques & to-dos. These are reminders only: they never touch the books —
 * the payment itself is still saved on the party's page (mode Cheque → Cash & Bank → Cheques).
 */

const TASK_KINDS   = ['cheque' => 'Cheque', 'payment' => 'Payment', 'task' => 'To-do'];
const TASK_REPEATS = ['none' => 'Once', 'day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month'];   // 'day' needs V059 (daily EMI)

/** May a reminder repeat every day? (V059 added 'day' to repeat_every) */
function task_daily_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = str_contains((string) (one("SHOW COLUMNS FROM task_reminders LIKE 'repeat_every'")['Type'] ?? ''), "'day'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Has the database got the task_reminders table (migration V042)? */
function task_reminders_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'task_reminders'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Has task_reminders.due_time (migration V047: a time of day; the app rings then)? */
function task_reminder_time_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT due_time FROM task_reminders LIMIT 1"); $ok[$k] = true; } catch (Throwable $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** Open reminders with party name / phone, by date. $dueOnly = only those showing today (date − remind_before ≤ today). */
function task_reminders_open(bool $dueOnly = false, int $limit = 500): array
{
    if (!task_reminders_ready()) return [];
    $rows = all("SELECT t.*, s.name sname, s.phone sphone, c.name cname, COALESCE(NULLIF(c.whatsapp, ''), c.phone) cphone, COALESCE(NULLIF(c.phone, ''), c.whatsapp) ccall
                 FROM task_reminders t LEFT JOIN suppliers s ON s.id = t.supplier_id LEFT JOIN customers c ON c.id = t.customer_id
                 WHERE t.status = 'open'" . (party_scoped() ? " AND (" . party_sql('customer', 't.customer_id') . " OR " . party_sql('supplier', 't.supplier_id') . " OR t.created_by = " . (int) current_user()['id'] . ")" : '') . ($dueOnly ? " AND DATE_SUB(t.due_date, INTERVAL t.remind_before DAY) <= ?" : '') . "
                 ORDER BY t.due_date, t.id LIMIT " . (int) $limit, $dueOnly ? [today()] : []);
    $rows = array_map('task_reminder_decorate', $rows);
    return array_values(array_filter($rows, fn($r) => !task_reminder_close_collected($r)));
}

/** Is this reminder about money a customer owes? Also a to-do called "Collect payment" with an amount. */
function task_reminder_collects(array $r): bool
{
    return $r['customer_id'] && ($r['kind'] === 'payment' || ($r['kind'] === 'task' && $r['amount'] !== null && strcasecmp(trim((string) $r['title']), 'Collect payment') === 0));
}

const TASK_TYPES = ['collect' => 'To collect', 'pay' => 'To pay', 'cheque' => 'Cheques', 'todo' => 'To-dos'];   // the type filter of the lists

/**
 * A cheque reminder: kind Cheque, or a Payment / To-do whose title says "cheque" (e.g. "Cheque given" saved as Payment,
 * the number in the note). Goes under the Cheques filter and its Done picks Cheque with that number.
 */
function task_reminder_is_cheque(array $r): bool
{
    return $r['kind'] === 'cheque' || stripos((string) $r['title'], 'cheque') !== false;
}

/** The cheque number: the one typed in Cheque no., else a number in the note of such a reminder ("72010049", "No. 123456"). */
function task_reminder_cheque_no(array $r): string
{
    if ((string) ($r['cheque_no'] ?? '') !== '') return (string) $r['cheque_no'];
    return task_reminder_is_cheque($r) && preg_match('/(?<![\d.,])(\d{6,12})(?![\d.,])/', (string) ($r['note'] ?? ''), $m) ? $m[1] : '';
}

/** Which of TASK_TYPES a reminder is. */
function task_reminder_type(array $r): string
{
    if (task_reminder_is_cheque($r)) return 'cheque';
    if (task_reminder_collects($r)) return 'collect';
    return ['cheque' => 'cheque', 'payment' => 'pay'][$r['kind']] ?? 'todo';
}

/** What the customer owed when the reminder was made: today's balance without the bills and payments entered since. */
function task_reminder_owed_then(array $r): float
{
    $at = [(int) $r['customer_id'], $r['created_at']];
    return customer_balance($at[0]) - (float) scalar("SELECT COALESCE(SUM(total - paid_amount), 0) FROM invoices WHERE customer_id = ? AND created_at > ?", $at)
        + (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE customer_id = ? AND created_at > ?", $at);
}

/**
 * All collected, wherever the money was entered (bill, customer page, route, bank message): the reminder closes by itself, a
 * repeating one too. While anything is due it stays. One made before there was anything to collect waits for the bill.
 * $r = a decorated open reminder ('due' set). True = closed now.
 */
function task_reminder_close_collected(array $r): bool
{
    if ($r['due'] === null || $r['due'] > 0.5) return false;
    if (task_reminder_owed_then($r) <= 0.5
        && !scalar("SELECT 1 FROM customer_payments WHERE customer_id = ? AND amount > 0 AND created_at >= ? LIMIT 1", [(int) $r['customer_id'], $r['created_at']])) return false;
    q("UPDATE task_reminders SET status = 'done', last_done_on = ? WHERE id = ? AND status = 'open'", [today(), (int) $r['id']]);
    return true;
}

/** Has task_reminders.whole_due (migration V070)? */
function task_reminder_whole_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT whole_due FROM task_reminders LIMIT 1"); $ok[$k] = true; } catch (Throwable $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/**
 * What an open payment reminder of a customer asks for today: ['due' => what they owe in all, 'amount' => to collect]. One that
 * was made for the whole balance follows it (a new bill, a payment); a fixed amount stays, but never more than is owed.
 * Null for every other reminder (cheques, suppliers, to-dos, loans): their amount is as typed.
 */
function task_reminder_due(array $r): ?array
{
    if (!task_reminder_collects($r) || $r['status'] !== 'open') return null;
    $cid = (int) $r['customer_id'];
    $due = max(0.0, customer_balance($cid));
    if ($r['amount'] === null) return ['due' => $due, 'amount' => null, 'whole' => false];
    $amt = (float) $r['amount'];
    $whole = $r['whole_due'] ?? null;
    if ($whole === null) {   // made before V070: was it the whole balance then? Today's balance without what was entered since
        $whole = abs(task_reminder_owed_then($r) - $amt) < 0.01;
    }
    return ['due' => $due, 'amount' => $whole ? $due : min($amt, $due), 'whole' => (bool) $whole];
}

/** Adds party, link, days (to the date; negative = overdue) and a short "when" text. */
function task_reminder_decorate(array $r): array
{
    $r['party'] = $r['sname'] ?? $r['cname'] ?? '';
    $r['phone'] = $r['sphone'] ?? $r['cphone'] ?? '';
    $r['link']  = $r['supplier_id'] ? 'admin/suppliers/view.php?id=' . $r['supplier_id'] : ($r['customer_id'] ? 'admin/customers/view.php?id=' . $r['customer_id'] : '');
    $r['due'] = null;
    if ($d = task_reminder_due($r)) { $r['due'] = $d['due']; $r['amount'] = $d['amount']; }   // due: all the customer owes today
    $r['days']  = (int) round((strtotime($r['due_date']) - strtotime(today())) / 86400);
    $r['when']  = $r['days'] === 0 ? 'today' : ($r['days'] === 1 ? 'tomorrow' : ($r['days'] < 0 ? 'overdue ' . date('d-M', strtotime($r['due_date'])) . ' · ' . days_ago($r['due_date']) : 'on ' . date('d-M', strtotime($r['due_date'])) . ' · ' . days_ago($r['due_date'])));
    $r['due_time'] = !empty($r['due_time']) ? substr((string) $r['due_time'], 0, 5) : null;   // V047: "HH:MM" or null
    if ($r['due_time']) $r['when'] .= ' ' . date('h:i A', strtotime('2000-01-01 ' . $r['due_time']));
    return $r;
}

/** The number to call about a reminder: the supplier's, or the customer's phone before their WhatsApp. '' = none. */
function task_reminder_call(array $r): string
{
    return trim((string) ($r['supplier_id'] ? $r['sphone'] : $r['ccall']));
}

/** One-line text for the strip / lists: "Cheque ₹5,000.00 to Thamarai Enterprises · No. 123456". */
function task_reminder_text(array $r): string
{
    $amt = $r['amount'] !== null && (float) $r['amount'] != 0 ? ' ' . inr($r['amount']) : '';
    $dir = $r['supplier_id'] ? ' to ' : ($r['customer_id'] ? ' from ' : '');
    $party = $r['party'] !== '' ? $dir . $r['party'] : '';
    $chq = $r['kind'] === 'cheque' && $r['cheque_no'] ? ' · No. ' . $r['cheque_no'] : '';
    return $r['title'] . $amt . $party . $chq;
}

/** Next date for a repeating reminder: one step after $date, then on until it is after today. */
function task_reminder_next(string $date, string $every): string
{
    $step = function (string $d) use ($every): string {
        if ($every === 'day') return date('Y-m-d', strtotime($d . ' +1 day'));
        if ($every === 'week') return date('Y-m-d', strtotime($d . ' +7 days'));
        [$y, $m, $day] = array_map('intval', explode('-', $d));   // month: same day, or the month's last day (31 Jan → 28 Feb)
        $m++; if ($m > 12) { $m = 1; $y++; }
        return sprintf('%04d-%02d-%02d', $y, $m, min($day, (int) date('t', mktime(0, 0, 0, $m, 1, $y))));
    };
    $d = $step($date);
    while ($d <= today()) $d = $step($d);
    return $d;
}

/** Add / change a reminder from form data. Returns its id. Throws on bad input. */
function task_reminder_save(array $d, int $id, int $userId): int
{
    if (!task_reminders_ready()) throw new RuntimeException('Reminders need the database update (migration V042). Ask your software provider.');
    $kind = array_key_exists($d['kind'] ?? '', TASK_KINDS) ? $d['kind'] : 'task';
    $date = (string) ($d['due_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new RuntimeException('Pick the date.');
    $sup = $cus = null;
    if (preg_match('/^([sc]):(\d+)$/', (string) ($d['party'] ?? ''), $m)) {
        if ($m[1] === 's' && one("SELECT id FROM suppliers WHERE id = ?", [(int) $m[2]])) $sup = (int) $m[2];
        if ($m[1] === 'c' && one("SELECT id FROM customers WHERE id = ?", [(int) $m[2]])) $cus = (int) $m[2];
    }
    $title = trim((string) ($d['title'] ?? ''));
    if ($title === '') $title = $kind === 'cheque' ? ($cus ? 'Cheque to deposit' : 'Cheque given') : ($kind === 'payment' ? ($cus ? 'Collect payment' : 'Pay') : '');
    if ($title === '') throw new RuntimeException('Write what to remind.');
    $amt = trim(str_replace(',', '', (string) ($d['amount'] ?? '')));
    if ($amt !== '' && !is_numeric($amt)) throw new RuntimeException('Amount should be a number.');
    $row = [
        'kind' => $kind, 'title' => mb_substr($title, 0, 150), 'supplier_id' => $sup, 'customer_id' => $cus,
        'amount' => $amt === '' ? null : round((float) $amt, 2),
        'cheque_no' => $kind === 'cheque' ? (mb_substr(trim((string) ($d['cheque_no'] ?? '')), 0, 30) ?: null) : null,
        'bank_name' => $kind === 'cheque' ? (mb_substr(trim((string) ($d['bank_name'] ?? '')), 0, 80) ?: null) : null,
        'due_date' => $date, 'remind_before' => max(0, min(60, (int) ($d['remind_before'] ?? 1))),
        'repeat_every' => array_key_exists($d['repeat_every'] ?? '', TASK_REPEATS) && ($d['repeat_every'] !== 'day' || task_daily_ready()) ? $d['repeat_every'] : 'none',
        'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null,
    ];
    if (task_reminder_whole_ready()) $row['whole_due'] = $kind === 'payment' && $cus && $amt !== '' ? (int) (abs((float) $amt - customer_balance($cus)) < 0.01) : null;
    if (task_reminder_time_ready()) {   // V047: optional time of day
        $tm = trim((string) ($d['due_time'] ?? ''));
        if ($tm !== '' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $tm)) throw new RuntimeException('Pick a time like 10:30.');
        $row['due_time'] = $tm === '' ? null : $tm . ':00';
    }
    if ($id) {
        if (!one("SELECT id FROM task_reminders WHERE id = ?", [$id])) throw new RuntimeException('Reminder not found.');
        update('task_reminders', $row, 'id = :id', ['id' => $id]);
        return $id;
    }
    return insert('task_reminders', $row + ['created_by' => $userId]);
}

/** Done: a one-time reminder closes; a repeating one moves to its next date. Returns the next date or null. */
function task_reminder_done(int $id): ?string
{
    $r = task_reminders_ready() ? one("SELECT * FROM task_reminders WHERE id = ?", [$id]) : null;
    if (!$r) throw new RuntimeException('Reminder not found.');
    if ($r['repeat_every'] === 'none') {
        update('task_reminders', ['status' => 'done', 'last_done_on' => today()], 'id = :id', ['id' => $id]);
        return null;
    }
    $next = task_reminder_next($r['due_date'], $r['repeat_every']);
    update('task_reminders', ['status' => 'open', 'due_date' => $next, 'last_done_on' => today()], 'id = :id', ['id' => $id]);
    return $next;
}

/** Deletes a reminder for good, with its photos and PDFs. */
function task_reminder_delete(int $id): void
{
    require_once __DIR__ . '/reminder_files.php';
    q("DELETE FROM task_reminders WHERE id = ?", [$id]);
    reminder_files_drop();
}

/** The loan whose instalments this reminder is about (V059), or 0: its payment is made on Cash & Bank, not here. */
function task_reminder_loan(int $id): int
{
    try { return (int) scalar("SELECT id FROM loans WHERE reminder_id = ? AND active = 1 LIMIT 1", [$id]); } catch (PDOException $e) { return 0; }
}

/** A new due date for an open reminder ("Change due date"). */
function task_reminder_move(int $id, string $date): void
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) throw new RuntimeException('Pick the date.');
    if ($date < today()) throw new RuntimeException('The new date is in the past.');
    if (task_reminder_loan($id)) throw new RuntimeException('This is a loan instalment. Its dates come from the loan in Cash & Bank.');
    if (!q("UPDATE task_reminders SET due_date = ? WHERE id = ? AND status = 'open'", [$date, $id])->rowCount()
        && !one("SELECT id FROM task_reminders WHERE id = ? AND status = 'open'", [$id])) throw new RuntimeException('This reminder is already closed.');
}

/**
 * "Done" on a payment / cheque reminder with a customer or supplier: the money goes into their ledger and the reminder
 * closes or moves on, both or neither. The caller has checked the privilege and the party scope.
 *
 *   $d: acc (pay_account_input(): account, cheque passed), amount, mode, paid_on, note, next_date (when the rest will be paid), seen (the due date on the user's screen:
 *       a second tap, or someone else settling it first, is refused instead of entering the money twice)
 *
 * Afterwards: part paid with a next date → open on that date for the rest · a repeating one → its next date, and for a
 * customer never for more than they still owe (closed when nothing is owed) · otherwise done.
 * Returns ['pay_id', 'kind' => customer|supplier, 'party_id', 'next' => date or null, 'amount' => asked then, 'balance'].
 */
function task_reminder_settle(int $id, array $d, int $userId): array
{
    require_once __DIR__ . '/customer_ledger.php';
    $amt = round((float) ($d['amount'] ?? 0), 2);
    if ($amt <= 0) throw new RuntimeException('Enter the amount.');
    $on = (string) ($d['paid_on'] ?? '') ?: today();
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !strtotime($on)) throw new RuntimeException('Pick the date of the payment.');
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    $next = (string) ($d['next_date'] ?? '');
    if ($next !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $next) || !strtotime($next) || $next < today())) throw new RuntimeException('Pick a later date for the rest.');
    $mode = in_array($d['mode'] ?? '', ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? $d['mode'] : 'Cash';
    if (task_reminder_loan($id)) throw new RuntimeException('This is a loan instalment. Pay it on the loan in Cash & Bank.');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $r = one("SELECT * FROM task_reminders WHERE id = ? FOR UPDATE", [$id]);
        if (!$r || $r['status'] !== 'open' || (!empty($d['seen']) && $d['seen'] !== $r['due_date'])) throw new RuntimeException('This reminder was already settled. Open the list again.');
        $cus = (int) $r['customer_id']; $sup = (int) $r['supplier_id'];
        $due = task_reminder_due($r);   // before the payment: what it asks for today
        if ($due) $r['amount'] = $due['amount'];
        if (!$cus && !$sup) throw new RuntimeException('This reminder has no customer or supplier.');
        $note = trim((string) ($d['note'] ?? ''));
        if ($note === '' && $mode === 'Cheque' && ($no = task_reminder_cheque_no($r)) !== '') $note = 'Cheque ' . $no . ($r['bank_name'] ? ' · ' . $r['bank_name'] : '');
        if ($cus) {
            $payId = customer_payment_receive($cus, $amt, $mode, $on, null, $note, $userId);
            $bal = round(customer_balance($cus), 2);
        } else {
            $payId = (int) insert('supplier_payments', ['supplier_id' => $sup, 'purchase_id' => null, 'amount' => $amt, 'mode' => $mode, 'paid_on' => $on,
                'note' => mb_substr($note, 0, 255) ?: null, 'created_by' => $userId ?: null]);
            $bal = round(supplier_balance($sup), 2);
        }
        if (isset($d['acc'])) { require_once __DIR__ . '/books.php'; pay_account_after($cus ? 'customer_payments' : 'supplier_payments', (int) $payId, $mode, $d['acc'], $userId); }   // app 1.75: which account, cheque passed or not
        $asked = $r['amount'] === null ? null : (float) $r['amount'];
        $rest = $asked === null ? max(0, $bal) : max(0, round($asked - $amt, 2));
        if ($next !== '') {
            $after = ['status' => 'open', 'due_date' => $next, 'amount' => $rest > 0 ? $rest : $r['amount']];
        } elseif ($r['repeat_every'] === 'none' || ($cus && $bal <= 0.5)) {
            $after = ['status' => 'done', 'amount' => $r['amount']];
        } else {
            $after = ['status' => 'open', 'due_date' => task_reminder_next($r['due_date'], $r['repeat_every']),
                      'amount' => $cus && $asked !== null ? min($asked, $bal) : $r['amount']];
        }
        if ($due && $due['amount'] !== null && task_reminder_whole_ready()) $after['whole_due'] = (int) ($due['whole'] && abs((float) $after['amount'] - max(0, $bal)) < 0.01);
        update('task_reminders', $after + ['last_done_on' => today()], 'id = :id', ['id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return ['pay_id' => (int) $payId, 'kind' => $cus ? 'customer' : 'supplier', 'party_id' => $cus ?: $sup,
            'next' => $after['due_date'] ?? null, 'amount' => $after['amount'] === null ? null : (float) $after['amount'], 'balance' => $bal];
}
