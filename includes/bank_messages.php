<?php
/**
 * Bank messages (V069, app 1.67): the phone reads the bank's SMS (mobile/www/bank.js) and asks what the money was.
 *   in      money that came in   → a customer's payment, or a loan taken
 *   out     money that went out  → a payment to a supplier, a loan instalment, or an expense
 *   cheque  the shop's own cheque that came to the bank → the same; a supplier's cheque is marked cleared (or its reminder settled)
 * Each answer is kept, so a message is saved once, and the next one with the same name has its answer picked already.
 */
require_once __DIR__ . '/books.php';
require_once __DIR__ . '/stock_ops.php';   // in_tx()
require_once __DIR__ . '/task_reminders.php';
require_once __DIR__ . '/customer_ledger.php';
require_once __DIR__ . '/cash_day.php';    // loans

/** UPI companies paying the day's takings into the bank: the customers' payments are entered one by one already. */
const BANK_UPI_COMPANY = '/google ?india|googlepay|phonepe|paytm|one ?97|razorpay|bharatpe|cashfree|pine ?labs/i';
const BANK_SOURCES = ['customer_payments', 'supplier_payments', 'money_transfers', 'expenses'];
const BANK_ENTRIES = [...BANK_SOURCES, 'invoices'];   // + a bill made from the message (bank_message_bill)

function bank_messages_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT COUNT(*) FROM bank_messages WHERE id = 0"); $ok[$k] = true; } catch (Throwable $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** A message from the phone, cleaned. Throws when it makes no sense. */
function bank_message_clean(array $m): array
{
    $kind = in_array($m['kind'] ?? '', ['in', 'out', 'cheque'], true) ? $m['kind'] : '';
    $amt = round((float) ($m['amount'] ?? 0), 2);
    if ($kind === '' || $amt <= 0) throw new RuntimeException('This bank message could not be read.');
    $at = (int) ((float) ($m['at'] ?? 0) / 1000);   // the phone's clock is in milliseconds
    if ($at < strtotime('2020-01-01') || $at > time() + 86400) $at = time();
    $who = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($m['who'] ?? ''))), 0, 80);
    $ref = mb_substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($m['ref'] ?? ''))), 0, 40);
    $whoKey = mb_substr(preg_replace('/[^\p{L}\p{M}\p{N}]/u', '', mb_strtolower($who)), 0, 80);
    return ['kind' => $kind, 'amount' => $amt, 'who' => $who, 'who_key' => $whoKey, 'ref' => $ref, 'acc' => mb_substr(preg_replace('/\D/', '', (string) ($m['acc'] ?? '')), -4),
            'upi' => !empty($m['upi']), 'at' => date('Y-m-d H:i:s', $at), 'date' => min(date('Y-m-d', $at), today()),
            'ukey' => sha1($ref !== '' ? "$kind|$ref|$amt" : "$kind|$amt|$whoKey|" . date('Y-m-d H:i', $at))];
}

/** The earlier answer to this very message, or null (also when the entry it made was deleted since). */
function bank_message_answered(array $m): ?array
{
    $r = one("SELECT * FROM bank_messages WHERE ukey = ?", [$m['ukey']]);
    if (!$r) return null;
    if ($r['source_id'] && in_array($r['source'], BANK_ENTRIES, true) && !one("SELECT id FROM {$r['source']} WHERE id = ?", [$r['source_id']])) return null;
    return $r;
}

/** The bank account of the message: the one whose number ends like it, else the default one; 0 = no bank account added yet. */
function bank_message_account(array $m): int
{
    if (!books_ready()) return 0;
    if ($m['acc'] !== '') foreach (all("SELECT id, account_no FROM bank_accounts WHERE active = 1 ORDER BY is_default DESC") as $b)
        if (str_ends_with(preg_replace('/\D/', '', (string) $b['account_no']), $m['acc'])) return (int) $b['id'];
    $d = book_mode_account('Bank Transfer');
    return is_int($d) && $d > 0 ? $d : 0;
}

/** Loans still being paid, for "loan due": the next instalment each. Only for a login that manages the books. */
function bank_message_loans(): array
{
    if (!can('books.manage') || !cash_ready()) return [];
    $L = array_filter(loans_list(), fn($l) => $l['active'] && ($l['kind'] !== 'supplier' || (can('suppliers.pay') && party_allowed('supplier', $l['supplier_id']))));
    return array_values(array_map(fn($l) => ['id' => $l['id'], 'name' => $l['lender'], 'due' => $l['next_due'], 'amount' => $l['next_amount'] ?: $l['emi'], 'left' => $l['left'], 'kind' => $l['kind']], $L));
}

/** The name of a customer / supplier / loan, or null when it is gone or this login may not see it. */
function bank_message_party(string $type, int $id): ?string
{
    if ($type === 'loan') { foreach (bank_message_loans() as $l) if ($l['id'] === $id) return $l['name']; return null; }
    if (!party_allowed($type, $id)) return null;
    return one($type === 'customer' ? "SELECT name FROM customers WHERE id = ?" : "SELECT name FROM suppliers WHERE id = ?", [$id])['name'] ?? null;
}

/**
 * What the app shows for a message: done (answered before, maybe on another phone) · found (entries already in the books
 * that fit: payments, expenses and loans of the same amount, cheques not yet cleared, open cheque reminders) · last (the
 * answer given last time for this name: type, id, name) · ignore (last time it was "not the shop's") · upi_company.
 */
function bank_message_look(array $m): array
{
    $in = $m['kind'] === 'in';
    $o = ['done' => false, 'found' => [], 'last' => null, 'ignore' => false, 'upi_company' => $in && preg_match(BANK_UPI_COMPANY, $m['who']) === 1];
    if (bank_message_answered($m)) return ['done' => true] + $o;
    if ($m['who_key'] !== '' && ($l = one("SELECT * FROM bank_messages WHERE who_key = ? AND (kind = 'in') = ? ORDER BY id DESC LIMIT 1", [$m['who_key'], $in ? 1 : 0]))) {
        if ($l['status'] === 'ignored') $o['ignore'] = true;
        elseif ($l['party_type'] === 'expense') { if (can('expenses.add')) $o['last'] = ['type' => 'expense', 'id' => 0, 'name' => (string) $l['category']]; }
        elseif ($l['party_id'] && !($in && $l['party_type'] === 'loan') && ($n = bank_message_party($l['party_type'], (int) $l['party_id'])) !== null) $o['last'] = ['type' => $l['party_type'], 'id' => (int) $l['party_id'], 'name' => $n];
    }
    $last = $o['last'] ? $o['last']['type'] . $o['last']['id'] : '';
    $add = function (string $src, string $type, int $party, ?string $name, string $date, string $no, string $label) use (&$o, $m, $last) {
        $name ??= bank_message_party($type, $party);
        if ($name === null) return;
        $digits = preg_replace('/\D/', '', $no);
        $sameNo = $m['kind'] === 'cheque' && $digits !== '' && ltrim($digits, '0') === ltrim($m['ref'], '0');
        if ($m['kind'] === 'cheque' && $digits !== '' && !$sameNo) return;   // another cheque
        $o['found'][] = ['src' => $src, 'type' => $type, 'party' => $party, 'name' => $name, 'date' => $date, 'no' => $no, 'label' => $label, 'sure' => $sameNo,
                         'rank' => ($sameNo ? 0 : ($last === $type . $party ? 1000 : 2000)) + min(900, abs((int) round((strtotime($date) - strtotime($m['date'])) / 86400)))];
    };
    $free = fn(string $table) => "NOT EXISTS (SELECT 1 FROM bank_messages b WHERE b.source = '$table' AND b.source_id = p.id)";   // not another message's
    $near = fn(string $col) => "p.$col BETWEEN DATE_SUB(?, INTERVAL 2 DAY) AND DATE_ADD(?, INTERVAL 2 DAY)";
    $P = [$m['amount'], $m['date'], $m['date']];
    if ($m['kind'] === 'cheque') {
        if (books_ready()) foreach (all("SELECT p.id, p.supplier_id, p.paid_on, p.note, c.cheque_no FROM supplier_payments p LEFT JOIN cheques c ON c.source = 'supplier_payment' AND c.source_id = p.id
                WHERE p.mode = 'Cheque' AND ABS(p.amount - ?) < 0.01 AND COALESCE(c.status, 'pending') = 'pending'", [$m['amount']]) as $p)
            $add('supplier_payments:' . $p['id'], 'supplier', (int) $p['supplier_id'], null, $p['paid_on'], (string) ($p['cheque_no'] ?: (preg_match('/(?:cheque|chq|no)\D{0,6}(\d{5,12})/i', (string) $p['note'], $x) ? $x[1] : '')), 'cheque');
        if (task_reminders_ready()) foreach (all("SELECT id, supplier_id, due_date, cheque_no FROM task_reminders WHERE status = 'open' AND kind = 'cheque' AND supplier_id IS NOT NULL AND ABS(amount - ?) < 0.01", [$m['amount']]) as $t)
            if (!task_reminder_loan((int) $t['id'])) $add('task:' . $t['id'], 'supplier', (int) $t['supplier_id'], null, $t['due_date'], (string) $t['cheque_no'], 'reminder');
    } else {   // typed in by hand before the message was answered
        [$side, $table] = $in ? ['customer', 'customer_payments'] : ['supplier', 'supplier_payments'];
        foreach (all("SELECT p.id, p.{$side}_id pid, p.paid_on FROM $table p WHERE ABS(p.amount - ?) < 0.01 AND p.mode NOT IN ('Cash', 'Cheque') AND " . $near('paid_on') . " AND " . $free($table) . " ORDER BY p.id DESC LIMIT 20", $P) as $p)
            $add("$table:" . $p['id'], $side, (int) $p['pid'], null, $p['paid_on'], '', 'payment');
        if (!$in && can('expenses.add')) foreach (all("SELECT p.id, p.category, p.paid_to, p.spent_on FROM expenses p WHERE ABS(p.amount - ?) < 0.01 AND p.mode <> 'Cash' AND " . $near('spent_on') . " AND " . $free('expenses') . " ORDER BY p.id DESC LIMIT 10", $P) as $p)
            $add('expenses:' . $p['id'], 'expense', 0, $p['category'] . ($p['paid_to'] ? ' · ' . $p['paid_to'] : ''), $p['spent_on'], '', 'expense');
        if (can('books.manage') && cash_ready()) foreach (all("SELECT p.id, p.loan_id, p.entry_date, l.lender FROM money_transfers p JOIN loans l ON l.id = p.loan_id
                WHERE ABS(p.amount - ?) < 0.01 AND " . ($in ? "p.from_acc IS NULL AND COALESCE(p.to_acc, 0) <> 0" : "p.to_acc IS NULL AND COALESCE(p.from_acc, 0) <> 0") . " AND " . $near('entry_date') . " AND " . $free('money_transfers') . " LIMIT 10", $P) as $p)
            $add('money_transfers:' . $p['id'], 'loan', (int) $p['loan_id'], $p['lender'], $p['entry_date'], '', $in ? 'loan taken' : 'loan paid');
    }
    if (!$in) foreach (bank_message_loans() as $l)   // an instalment of this amount is due about now
        if ($l['due'] && abs($l['amount'] - $m['amount']) < 0.01 && abs(strtotime($l['due']) - strtotime($m['date'])) <= 7 * 86400) $add('loan:' . $l['id'], 'loan', $l['id'], $l['name'], $l['due'], '', 'loan due');
    usort($o['found'], fn($a, $b) => $a['rank'] <=> $b['rank']);
    $o['found'] = array_map(function ($f) { unset($f['rank']); return $f; }, array_slice($o['found'], 0, 8));
    return $o;
}

/** May this login save such an answer? The privilege it needs. */
function bank_message_need(string $type): string
{
    return ['customer' => 'payments.receive', 'supplier' => 'suppliers.pay', 'loan' => 'books.manage', 'expense' => 'expenses.add'][$type];
}

/**
 * Saves the answer. $src:
 *   'supplier_payments:ID', 'task:ID' …  a row of bank_message_look()['found']: already in the books, only ticked off (a reminder is settled)
 *   'customer:ID' · 'supplier:ID'        a new payment of this customer / supplier
 *   'loan:ID'                            an instalment of this loan
 *   'expense'                            a new expense of $category
 *   'ignore'                             not the shop's
 * Returns ['type', 'party' => name, 'party_id', 'source', 'source_id', 'what' => ignored | linked | paid | cleared].
 */
function bank_message_save(array $m, string $src, string $date, string $category, int $userId): array
{
    if (!bank_messages_ready()) throw new RuntimeException('Bank messages need the database update (migration V069). Ask your software provider.');
    $in = $m['kind'] === 'in';
    $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? $date : $m['date'];
    if ($on > today()) throw new RuntimeException('The date is in the future.');
    if (bank_message_answered($m)) throw new RuntimeException('This bank message is already saved.');
    [$how, $id] = explode(':', $src, 2) + [1 => '0'];
    $id = (int) $id; $type = null; $party = 0; $name = '';
    if ($how === 'task' || in_array($how, BANK_SOURCES, true)) {   // only what really fits this message
        $f = array_values(array_filter(bank_message_look($m)['found'], fn($f) => $f['src'] === $src));
        if (!$f) throw new RuntimeException('That entry is no longer open. Open the message again.');
        $type = $f[0]['type']; $party = (int) $f[0]['party']; $name = $f[0]['name'];
        if ($type === 'expense') $category = (string) scalar("SELECT category FROM expenses WHERE id = ?", [$id]);
    } elseif ($how === 'expense' && !$in) {
        $type = 'expense'; $name = $category = mb_substr(trim($category), 0, 80);
        if ($category === '') throw new RuntimeException('Choose or type a category.');
    } elseif (in_array($how, $in ? ['customer'] : ['supplier', 'loan'], true)) {
        $type = $how; $party = $id; $name = bank_message_party($type, $id);
        if ($name === null) throw new RuntimeException(ucfirst($type) . ' not found.');
    } elseif ($how !== 'ignore') throw new RuntimeException('Choose whose money it was.');
    if ($type && !can(bank_message_need($type))) throw new RuntimeException('Not allowed for your login: ' . perm_label(bank_message_need($type)) . '. Ask the admin.');
    $acc = bank_message_account($m);
    if ($how === 'loan' && !$acc) {
        if (($l = one("SELECT * FROM loans WHERE id = ?", [$id])) && ($l['kind'] ?? 'money') === 'supplier') $acc = -1;   // a supplier's payment needs no bank account
        else throw new RuntimeException('Add your bank account first: on the website, Cash & Bank, Accounts.');
    }
    q("DELETE FROM bank_messages WHERE ukey = ?", [$m['ukey']]);   // an older answer whose entry was deleted since
    try {   // first the message: two phones answering it at the same time make one entry
        $row = (int) insert('bank_messages', ['ukey' => $m['ukey'], 'kind' => $m['kind'], 'amount' => $m['amount'], 'who' => $m['who'] ?: null, 'who_key' => $m['who_key'] ?: null, 'ref_no' => $m['ref'] ?: null,
            'account' => $m['acc'] ?: null, 'msg_at' => $m['at'], 'status' => $type ? 'saved' : 'ignored', 'party_type' => $type, 'party_id' => $party ?: null, 'category' => $type === 'expense' ? $category : null, 'created_by' => $userId ?: null]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') throw new RuntimeException('This bank message is already saved.');
        throw $e;
    }
    $what = 'ignored'; $to = null; $pay = 0;
    try {
        $note = $m['kind'] === 'cheque' ? 'Cheque ' . $m['ref'] : 'Bank' . ($m['who'] !== '' ? ' · ' . $m['who'] : '') . ($m['ref'] !== '' ? ' · Ref ' . $m['ref'] : '');
        $mode = $m['upi'] ? 'UPI' : 'Bank';
        if (in_array($how, BANK_SOURCES, true)) { $to = $how; $pay = $id; $what = 'linked'; }
        elseif ($how === 'task') { $to = 'supplier_payments'; $pay = task_reminder_settle($id, ['amount' => $m['amount'], 'mode' => 'Cheque', 'paid_on' => $on, 'note' => $note], $userId)['pay_id']; }
        elseif ($how === 'customer') { $to = 'customer_payments'; $pay = customer_payment_receive($party, $m['amount'], $mode, $on, null, $note, $userId); }
        elseif ($how === 'supplier') {
            $to = 'supplier_payments';
            $pay = (int) insert($to, ['supplier_id' => $party, 'purchase_id' => null, 'amount' => $m['amount'], 'mode' => $m['kind'] === 'cheque' ? 'Cheque' : $mode, 'paid_on' => $on, 'note' => mb_substr($note, 0, 255), 'created_by' => $userId ?: null]);
        } elseif ($how === 'loan') {
            $pay = loan_pay($id, $acc, $m['amount'], $userId, $on, $note);
            $to = (one("SELECT * FROM loans WHERE id = ?", [$id])['kind'] ?? 'money') === 'supplier' ? 'supplier_payments' : 'money_transfers';
        } elseif ($how === 'expense') {   // by cheque too: it has left the bank on this day
            $to = 'expenses';
            $pay = (int) insert($to, ['category' => $category, 'amount' => $m['amount'], 'spent_on' => $on, 'paid_to' => $m['who'] ?: null, 'mode' => $m['upi'] ? 'UPI' : 'Bank Transfer', 'note' => mb_substr($note, 0, 300), 'created_by' => $userId ?: null]);
            q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$category]);
        }
        if ($what === 'linked' && $m['ref'] !== '' && $m['kind'] !== 'cheque' && !str_contains((string) (one("SELECT note FROM $to WHERE id = ?", [$pay])['note'] ?? ''), $m['ref']))   // typed in by hand earlier: now with the bank's reference number too
            q("UPDATE $to SET note = LEFT(CONCAT_WS(' · ', NULLIF(note, ''), ?), 255) WHERE id = ?", ['Ref ' . $m['ref'], $pay]);
        if ($pay) { update('bank_messages', ['source' => $to, 'source_id' => $pay], 'id = :id', ['id' => $row]); if ($what !== 'linked') $what = 'paid'; }
    } catch (Throwable $e) { if (!$pay) q("DELETE FROM bank_messages WHERE id = ?", [$row]); throw $e; }
    if ($m['kind'] === 'cheque' && $type === 'supplier') {
        if (books_ready()) {   // in the bank book on this day
            $c = one("SELECT * FROM cheques WHERE source = 'supplier_payment' AND source_id = ?", [$pay]) ?: [];
            cheque_set_status('supplier_payment', $pay, 'cleared', ['cheque_no' => ($c['cheque_no'] ?? '') ?: $m['ref'], 'cheque_date' => $c['cheque_date'] ?? '', 'bank_name' => $c['bank_name'] ?? '',
                'bank_account_id' => $c['bank_account_id'] ?? 0 ?: $acc, 'note' => $c['note'] ?? '', 'date' => $on], $userId);
        }
        // the reminder of the same cheque, when the payment itself was entered earlier
        if ($what === 'linked' && $m['ref'] !== '' && task_reminders_ready()) foreach (all("SELECT id, cheque_no FROM task_reminders WHERE status = 'open' AND kind = 'cheque' AND supplier_id = ? AND cheque_no IS NOT NULL", [$party]) as $t)
            if (ltrim(preg_replace('/\D/', '', $t['cheque_no']), '0') === ltrim($m['ref'], '0') && !task_reminder_loan((int) $t['id'])) task_reminder_done((int) $t['id']);
        $what = 'cleared';
    }
    return ['type' => (string) $type, 'party' => (string) $name, 'party_id' => $party, 'source' => (string) $to, 'source_id' => $pay, 'what' => $what];
}

/** App 1.69: money in, answered by making a bill (bill_save, inside its transaction): the message belongs to that bill, so it is never asked or saved again. */
function bank_message_bill(array $m, int $invoiceId, ?int $customerId, string $invNo, int $userId): void
{
    require_once __DIR__ . '/day_bill.php';
    if ($m['kind'] !== 'in') throw new RuntimeException('Only money that came in can be settled with a bill.');
    if (bank_message_answered($m)) throw new RuntimeException('This bank message is already saved.');
    if ($customerId && $customerId === direct_customer_id()) $customerId = null;   // a walk-in: not "the customer of this name" next time
    q("DELETE FROM bank_messages WHERE ukey = ?", [$m['ukey']]);
    try {
        insert('bank_messages', ['ukey' => $m['ukey'], 'kind' => 'in', 'amount' => $m['amount'], 'who' => $m['who'] ?: null, 'who_key' => $m['who_key'] ?: null, 'ref_no' => $m['ref'] ?: null, 'account' => $m['acc'] ?: null,
            'msg_at' => $m['at'], 'status' => 'saved', 'party_type' => 'customer', 'party_id' => $customerId ?: null, 'category' => mb_substr('Bill ' . $invNo, 0, 80), 'source' => 'invoices', 'source_id' => $invoiceId, 'created_by' => $userId ?: null]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') throw new RuntimeException('This bank message is already saved.');   // another phone was faster
        throw $e;
    }
}

/** The last answers, newest first (a login limited to its own parties sees only those). */
function bank_message_log(int $limit = 30): array
{
    $loan = cash_ready();
    $rows = all("SELECT b.*, s.name sname, c.name cname" . ($loan ? ', l.lender' : '') . " FROM bank_messages b LEFT JOIN suppliers s ON b.party_type = 'supplier' AND s.id = b.party_id
                 LEFT JOIN customers c ON b.party_type = 'customer' AND c.id = b.party_id" . ($loan ? " LEFT JOIN loans l ON b.party_type = 'loan' AND l.id = b.party_id" : '') . " ORDER BY b.id DESC LIMIT " . (int) $limit);
    $rows = array_filter($rows, fn($r) => !$r['party_type'] ? !party_scoped() : can(bank_message_need($r['party_type'])) && (!in_array($r['party_type'], ['customer', 'supplier'], true) || party_allowed($r['party_type'], (int) $r['party_id'])));
    return array_values(array_map(fn($r) => ['kind' => $r['kind'], 'amount' => (float) $r['amount'], 'who' => (string) $r['who'], 'ref' => (string) $r['ref_no'], 'at' => strtotime($r['msg_at']) * 1000,
        'status' => $r['status'], 'type' => (string) $r['party_type'], 'party' => (string) ($r['sname'] ?? $r['cname'] ?? $r['lender'] ?? $r['category'] ?? '')], $rows));
}
