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
    $rows = all("SELECT t.*, s.name sname, s.phone sphone, c.name cname, COALESCE(NULLIF(c.whatsapp, ''), c.phone) cphone
                 FROM task_reminders t LEFT JOIN suppliers s ON s.id = t.supplier_id LEFT JOIN customers c ON c.id = t.customer_id
                 WHERE t.status = 'open'" . (party_scoped() ? " AND (" . party_sql('customer', 't.customer_id') . " OR " . party_sql('supplier', 't.supplier_id') . " OR t.created_by = " . (int) current_user()['id'] . ")" : '') . ($dueOnly ? " AND DATE_SUB(t.due_date, INTERVAL t.remind_before DAY) <= ?" : '') . "
                 ORDER BY t.due_date, t.id LIMIT " . (int) $limit, $dueOnly ? [today()] : []);
    return array_map('task_reminder_decorate', $rows);
}

/** Adds party, link, days (to the date; negative = overdue) and a short "when" text. */
function task_reminder_decorate(array $r): array
{
    $r['party'] = $r['sname'] ?? $r['cname'] ?? '';
    $r['phone'] = $r['sphone'] ?? $r['cphone'] ?? '';
    $r['link']  = $r['supplier_id'] ? 'admin/suppliers/view.php?id=' . $r['supplier_id'] : ($r['customer_id'] ? 'admin/customers/view.php?id=' . $r['customer_id'] : '');
    $r['days']  = (int) round((strtotime($r['due_date']) - strtotime(today())) / 86400);
    $r['when']  = $r['days'] === 0 ? 'today' : ($r['days'] === 1 ? 'tomorrow' : ($r['days'] < 0 ? 'overdue ' . date('d-M', strtotime($r['due_date'])) : 'on ' . date('d-M', strtotime($r['due_date']))));
    $r['due_time'] = !empty($r['due_time']) ? substr((string) $r['due_time'], 0, 5) : null;   // V047: "HH:MM" or null
    if ($r['due_time']) $r['when'] .= ' ' . date('h:i A', strtotime('2000-01-01 ' . $r['due_time']));
    return $r;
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
