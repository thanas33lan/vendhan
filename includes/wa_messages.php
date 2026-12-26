<?php
/**
 * WhatsApp messages, one by one (Settings → WhatsApp messages, website and app): bill, money received, statement, due reminder.
 * Each can be switched off (the picture / PDF goes alone), each part of its text can be left out, and the shop's own line can be
 * added at the end. Kept in the setting wa_msgs as JSON; what is not there is as in WA_MSGS.
 */
require_once __DIR__ . '/send_lang.php';
require_once __DIR__ . '/customer_ledger.php';   // bill_account(), customer_payment_slip_text()

/** type => [title, what it is, [part => [label, on by default]]] */
const WA_MSGS = [
    'bill' => ['Bill', 'Sent with a bill or receipt', [
        'greet' => ['Dear customer name', 1], 'thanks' => ['Thank you for shopping', 1], 'no' => ['Bill number and date', 1],
        'old' => ['Old balance and total balance', 1], 'paid' => ['Amount collected', 1], 'bal' => ['Balance', 1], 'upi' => ['UPI ID to pay', 1]]],
    'collection' => ['Collection', 'Sent when money is received', [
        'greet' => ['Dear customer name', 1], 'no' => ['Receipt number', 1], 'date' => ['Date and time', 1], 'old' => ['Old balance', 1],
        'bal' => ['Balance now', 1], 'thanks' => ['Thank you', 1]]],
    'statement' => ['Statement', 'Sent with the account statement', [
        'greet' => ['Dear customer name', 1], 'head' => ['Shop name and dates', 1], 'open' => ['Opening or pending amount', 1], 'sales' => ['Sales', 1],
        'recv' => ['Amount received', 1], 'bal' => ['Balance due', 1], 'ask' => ['Request to pay', 1], 'upi' => ['UPI ID to pay', 1], 'sign' => ['Shop name and phone at the end', 1]]],
    'reminder' => ['Due reminder', 'Sent from Reminders; its text is below', ['upi' => ['UPI ID to pay', 0]]],
    'qr' => ['Payment QR', 'Sent with the payment QR from the app', [
        'greet' => ['Dear customer name', 1], 'amount' => ['Amount to pay', 1], 'how' => ['How to scan and pay', 1], 'upi' => ['UPI ID to pay', 1], 'thanks' => ['Thank you', 1]]],
    'quote' => ['Quotation', 'Sent with a quotation, proforma or challan', [
        'greet' => ['Hello customer name', 1], 'total' => ['Total amount', 1], 'valid' => ['Valid till (quotation)', 1]]],
    'credit' => ['Credit note', 'Sent for a sales return', [
        'greet' => ['Hello customer name', 1], 'total' => ['Total amount', 1], 'how' => ['Refunded or taken off the account', 1]]],
    'supplier' => ['Supplier payment', 'Sent to a supplier with a payment receipt', [
        'greet' => ['Dear supplier name', 1], 'no' => ['Receipt number', 1], 'date' => ['Date and time', 1], 'old' => ['Old balance', 1],
        'bal' => ['Balance now', 1], 'thanks' => ['Thank you', 1]]],
    'purchase' => ['Purchase bill', 'Sent to a supplier with a purchase bill', [
        'greet' => ['Dear supplier name', 1], 'total' => ['Number of items and total', 1], 'paid' => ['Paid and returned', 1], 'bal' => ['Due on this bill', 1], 'thanks' => ['Thank you', 1]]],
    'order' => ['Purchase order', 'Sent to a supplier with an order', [
        'date' => ['Order date and date needed', 1], 'note' => ['Note of the order', 1], 'thanks' => ['Thank you', 1]]],
    'account' => ['Supplier account', 'Sent with the statement of a supplier, or of a customer who is also a supplier', [
        'greet' => ['Dear name', 1], 'head' => ['Shop name and dates', 1], 'open' => ['Opening balance', 1], 'moves' => ['Sales, purchases and payments', 1],
        'bal' => ['Balance', 1], 'upi' => ['UPI ID to pay', 1], 'sign' => ['Shop name or thank you at the end', 1]]],
    'route' => ['Route collection', 'Sent by a collection login when money is collected', [
        'greet' => ['Dear customer name', 1], 'by' => ['Collected by', 1], 'later' => ['The official receipt follows', 1]]],
    'service' => ['Service reminder', 'Sent for a vehicle service; its texts are below', []],
];

/** Messages this shop can't send (their switch or setup is off): no tab in the settings. */
function wa_msg_hidden(string $type): bool
{
    if ($type === 'service') return !feature_on('vehicles');
    if ($type === 'route') { require_once __DIR__ . '/route_collection.php'; return !route_ready(); }
    return false;
}

/** Text of a vehicle service reminder. $r: service_type, due_date. */
function service_message(array $r, string $name, string $vehicle): string
{
    return wa_msg_text('service', [['', strtr(setting('service_msg_' . $r['service_type'], setting('service_msg_general', '')), [
        '{name}' => $name, '{vehicle}' => $vehicle, '{due}' => date('d-M-Y', strtotime($r['due_date'])), '{company}' => company_name(), '{phone}' => setting('company_phone', '')])]]);
}

/** Text sent with a quotation, proforma or challan. $label: "quotation" … */
function quote_wa_text(string $name, string $label, string $no, string $date, float $total, string $valid = ''): string
{
    $p = wa_msg('quote')['p'];
    return wa_msg_text('quote', [['', ($p['greet'] ? "Hello $name, please" : 'Please') . ' find our ' . $label . ' ' . $no . ' dated ' . $date . ($p['total'] ? ' for Rs.' . money($total) : '') . ' from ' . company_name() . '.'
        . ($valid !== '' && $p['valid'] ? ' Valid till ' . $valid . '.' : '')]]);
}

/** Text sent for a credit note (row of credit_notes with the customer's name). */
function credit_wa_text(array $cn): string
{
    $p = wa_msg('credit')['p'];
    $t = ($p['greet'] ? 'Hello ' . $cn['customer_name'] . ', credit' : 'Credit') . ' note ' . $cn['note_no'] . ' dated ' . date('d-M-Y', strtotime($cn['note_date'])) . ($p['total'] ? ' for Rs.' . money($cn['total']) : '') . ' from ' . company_name();
    return wa_msg_text('credit', [['', $t . (!$p['how'] ? '.' : ($cn['refund_mode'] !== null ? ' (refunded by ' . $cn['refund_mode'] . ').' : ' has been taken off your account.'))]]);
}

/** Write ".00" after whole amounts in messages and WhatsApp pictures? Off unless the shop switched it on. */
function wa_zeros(): bool { return !empty((json_decode((string) setting('wa_msgs', ''), true) ?: [])['zeros']); }

/** Sharing a bill or a payment receipt from the app opens the customer's own chat? On unless the shop switched it off (then WhatsApp shows its contact list). */
function wa_direct(): bool { return (bool) ((json_decode((string) setting('wa_msgs', ''), true) ?: [])['direct'] ?? true); }

/** The number WhatsApp opens for a shared bill / receipt; '' = the person picks the chat (switched off, no number, or a landline: WhatsApp would share nothing). */
function wa_chat_phone(string $n): string
{
    $d = preg_replace('/\D+/', '', $n);
    if (preg_match('/^0[6-9]\d{9}$/', $d)) $d = substr($d, 1);
    if (strlen($d) === 10) $d = '91' . $d;
    return !wa_direct() || strlen($d) < 11 || $d[0] === '0' || (str_starts_with($d, '91') && !preg_match('/^91[6-9]\d{9}$/', $d)) ? '' : $d;
}

/** An amount for a message: 2,500 · 2,500.50 (2,500.00 with wa_zeros()). */
function wa_money($n): string { $s = money($n); return wa_zeros() ? $s : preg_replace('/\.00$/', '', $s); }

/**
 * Mobile phone shops (IMEI numbers on): a statement goes as the PDF / picture alone until the shop switches its text on. 'set' marks a choice
 * the person saved in the settings after this rule came; before it, every message was stored as on whether chosen or not.
 */
const WA_MSGS_QUIET = ['statement', 'account'];
function wa_msg_quiet(string $type, array $s): bool
{
    require_once __DIR__ . '/serials.php';
    return in_array($type, WA_MSGS_QUIET, true) && empty($s['set']) && serials_imei();
}

/** One message's switches: ['on' => bool, 'p' => [part => bool], 'foot' => own line at the end]. */
function wa_msg(string $type): array
{
    $all = json_decode((string) setting('wa_msgs', ''), true);
    $s = is_array($all[$type] ?? null) ? $all[$type] : [];
    $p = [];
    foreach (WA_MSGS[$type][2] as $k => [, $def]) $p[$k] = (bool) ($s['p'][$k] ?? $def);
    return ['on' => ($s['on'] ?? true) && !wa_msg_quiet($type, $s), 'p' => $p, 'foot' => (string) ($s['foot'] ?? '')];
}

/** All of them (the app draws some texts itself: session field wa_msg). */
function wa_msg_all(): array { $o = ['zeros' => wa_zeros(), 'direct' => wa_direct()]; foreach (WA_MSGS as $t => $_) $o[$t] = wa_msg($t); return $o; }

/** Saves the switches from a form: wm[type][on], wm[type][p][part], wm[type][foot] (a part not sent = off). */
function wa_msg_save(array $in): void
{
    $o = ['zeros' => array_key_exists('zeros', $in) ? !empty($in['zeros']) : wa_zeros(), 'direct' => array_key_exists('direct', $in) ? !empty($in['direct']) : wa_direct()];
    $was = json_decode((string) setting('wa_msgs', ''), true) ?: [];
    foreach (WA_MSGS as $t => [, , $parts]) {
        if (!is_array($in[$t] ?? null)) { $o[$t] = ['on' => (bool) ($was[$t]['on'] ?? true)] + wa_msg($t) + (empty($was[$t]['set']) ? [] : ['set' => 1]); continue; }
        $p = [];
        foreach ($parts as $k => $_) $p[$k] = !empty($in[$t]['p'][$k]);
        $o[$t] = ['on' => !empty($in[$t]['on']), 'p' => $p, 'foot' => mb_substr(trim((string) ($in[$t]['foot'] ?? '')), 0, 500)] + (in_array($t, WA_MSGS_QUIET, true) && serials_imei() ? ['set' => 1] : []);
    }
    save_setting('wa_msgs', json_encode($o, JSON_UNESCAPED_UNICODE));
}

/** The text from its lines: [part or '' (always), line]. '' when the message is switched off. */
function wa_msg_text(string $type, array $lines): string
{
    $m = wa_msg($type);
    if (!$m['on']) return '';
    $out = [];
    foreach ($lines as [$part, $line]) if ($line !== null && ($part === '' || ($m['p'][$part] ?? true))) $out[] = $line;
    if ($m['foot'] !== '') $out[] = $m['foot'];
    return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n", $out)));
}

/** "UPI: shop@bank" for a message, null without a UPI ID. */
function wa_msg_upi(): ?string
{
    require_once __DIR__ . '/upi.php';
    $u = upi_pay_id();
    return $u !== '' ? 'UPI: ' . $u : null;
}

/** Labels of the bill's account in Tamil (other languages: includes/lang_world.php). */
const WA_BILL_TA = ['Old balance: {amount}' => 'முந்தைய நிலுவை: {amount}', 'Old advance: {amount}' => 'முந்தைய முன்பணம்: {amount}', "Today's bill: {amount}" => 'இன்றைய பில்: {amount}',
    'This bill: {amount}' => 'இந்த பில்: {amount}', 'Subtotal: {amount}' => 'கூட்டுத்தொகை: {amount}', 'Paid: {amount}' => 'செலுத்தியது: {amount}', 'Balance: {amount}' => 'நிலுவை: {amount}',
    'Balance today (all bills): {amount}' => 'இன்றைய மொத்த நிலுவை (அனைத்து பில்கள்): {amount}', 'Bill total: {amount}' => 'பில் தொகை: {amount}', 'This bill due: {amount}' => 'இந்த பில் நிலுவை: {amount}',
    'Advance with us: {amount}' => 'எங்களிடம் முன்பணம்: {amount}', 'Dear Customer,' => 'அன்புள்ள வாடிக்கையாளர்,', 'Dear {name},' => 'அன்புள்ள {name},',
    'Thank you for shopping at {company}.' => '{company}-இல் வாங்கியதற்கு நன்றி.', 'Receipt {no} · {date}' => 'ரசீது {no} · {date}', 'Bill {no} · {date}' => 'பில் {no} · {date}', 'Payment receipt' => 'பணம் பெற்ற ரசீது'];

/**
 * The text sent with a bill / receipt (app and website):
 *   old balance, today's bill, ----, subtotal, − collection, ----, balance.
 * Without an old balance: bill, collection, balance. $acct = bill_account(), null for a walk-in.
 */
function bill_wa_text(array $inv, string $lang, bool $receipt = false): string
{
    $T = function (string $en, array $v = []) use ($lang): string {
        if ($lang !== 'ta' || !isset(WA_BILL_TA[$en])) return lang_doc_tr($lang, $en, $v);
        $r = []; foreach ($v as $k => $x) $r['{' . $k . '}'] = (string) $x;
        return strtr(WA_BILL_TA[$en], $r);
    };
    $rs = fn($n) => 'Rs. ' . wa_money(abs((float) $n));
    $amt = fn(string $en, $n, string $sign = '') => $T($en, ['amount' => $sign . $rs($n)]);
    $a = bill_account($inv);
    $m = wa_msg('bill')['p'];
    $x = bill_with_due($inv); $due = $x['due'];   // money on account counts too
    $paid = round(invoice_paid_total((int) $inv['id']) + $x['on_account'], 2);
    $rule = '--------------------';
    $L = [['greet', $a ? $T('Dear {name},', ['name' => $inv['customer_name']]) : $T('Dear Customer,')],
          ['thanks', $T('Thank you for shopping at {company}.', ['company' => company_name()])],
          ['no', $T($receipt ? 'Receipt {no} · {date}' : 'Bill {no} · {date}', ['no' => $inv['invoice_no'], 'date' => date('d-M-Y', strtotime($inv['invoice_date']))])]];
    $this_ = $inv['invoice_date'] === today() ? "Today's bill: {amount}" : 'This bill: {amount}';
    if ($a && $m['old']) {
        $hasOld = abs($a['old']) > 0.5; $got = $a['got'];
        if ($hasOld) $L[] = ['', $amt($a['old'] < 0 ? 'Old advance: {amount}' : 'Old balance: {amount}', $a['old'], $a['old'] < 0 ? '- ' : '')];
        $L[] = ['', $amt($this_, $a['bill'])];
        if (abs($got) > 0.004 && $m['paid']) {
            if ($hasOld) { $L[] = ['', $rule]; $L[] = ['', $amt('Subtotal: {amount}', $a['sub'], $a['sub'] < 0 ? '- ' : '')]; }
            $L[] = ['', $amt('Paid: {amount}', $got, $got < 0 ? '+ ' : '- ') . ($a['rc'] !== '' ? ' (' . $a['rc'] . ')' : '')];
        }
        $L[] = ['bal', $rule];
        $later = abs($a['now'] - $a['balance']) > 0.5; $b = $later ? '' : '*';   // bold: the last total balance
        $L[] = ['bal', $b . $amt($a['balance'] < -0.009 ? 'Advance with us: {amount}' : 'Balance: {amount}', $a['balance']) . $b];
        if ($later) $L[] = ['bal', '*' . ($a['now'] < -0.009 ? $amt('Advance with us: {amount}', $a['now']) : $amt('Balance today (all bills): {amount}', $a['now'])) . '*'];
    } else {
        $L[] = ['', $amt('Bill total: {amount}', $inv['total'])];
        if ($paid > 0.004) $L[] = ['paid', $amt('Paid: {amount}', $paid, '- ') . ($a && $a['rc'] !== '' ? ' (' . $a['rc'] . ')' : '')];
        $L[] = ['bal', '*' . $amt('This bill due: {amount}', $due) . '*'];
    }
    if ($due > 0.5 || ($a && $m['old'] && $a['now'] > 0.5)) $L[] = ['upi', wa_msg_upi()];
    return wa_msg_text('bill', $L);
}

/** For the settings pages: every message with its parts, switches and an example made with them. */
function wa_msg_form(): array
{
    $o = [];
    foreach (WA_MSGS as $t => [$title, $about, $parts]) {
        if (wa_msg_hidden($t)) continue;
        $m = wa_msg($t);
        $o[] = ['key' => $t, 'title' => $title, 'about' => $about, 'on' => $m['on'], 'foot' => $m['foot'], 'sample' => wa_msg_sample($t),
                'parts' => array_map(fn($k) => ['key' => $k, 'label' => $parts[$k][0], 'on' => $m['p'][$k]], array_keys($parts))];
    }
    return $o;
}

/** An example of a message as it is set now (made-up customer). */
function wa_msg_sample(string $type): string
{
    require_once __DIR__ . '/stock_ops.php'; require_once __DIR__ . '/send_lang.php'; require_once __DIR__ . '/upi.php';
    $sh = company_name(); $d = date('d-M-Y'); $upi = wa_msg_upi();
    $m = wa_msg('bill')['p']; $r = '--------------------';
    $t = match ($type) {
        'bill' => wa_msg_text('bill', [['greet', 'Dear Ravi Motors,'], ['thanks', "Thank you for shopping at $sh."], ['no', 'Bill 0001 · ' . $d],
            ...($m['old'] ? [['', 'Old balance: Rs. 4,000.00'], ['', "Today's bill: Rs. 1,000.00"], ['paid', $r], ['paid', 'Subtotal: Rs. 5,000.00'], ['paid', 'Paid: - Rs. 2,000.00'], ['bal', $r], ['bal', '*Balance: Rs. 3,000.00*']]
                : [['', 'Bill total: Rs. 1,000.00'], ['paid', 'Paid: - Rs. 400.00'], ['bal', '*This bill due: Rs. 600.00*']]), ['upi', $upi]]),
        'collection' => customer_payment_slip_text(['customer' => 'Ravi Motors', 'no' => 'RC-101', 'date' => today(), 'time' => '05:30 PM', 'amount' => 2000, 'refund' => false, 'mode' => 'UPI', 'bill_no' => '', 'before' => 5000, 'balance' => 3000], $sh),
        'statement' => wa_msg_text('statement', [['greet', 'Dear Ravi Motors,'], ['head', "Account update from $sh ($d):\n"], ['open', 'Pending amount: ₹4,000'], ['sales', 'New sales: ₹1,000'], ['recv', 'Received: ₹2,000'],
            ['bal', '*Balance due: ₹3,000*'], ['ask', "\nKindly pay the balance at the earliest."], ['upi', $upi], ['sign', "\n— $sh"]]),
        'qr' => wa_msg_text('qr', [['greet', 'Dear Ravi Motors,'], ['amount', "Please pay ₹3,000.00 to $sh."], ['how', 'Scan this QR in Google Pay, PhonePe or any UPI app. The amount is filled in.'],
            ['upi', 'UPI ID: ' . (upi_pay_id() ?: 'shop@bank')], ['thanks', 'Thank you.']]),
        'quote' => quote_wa_text('Ravi Motors', 'quotation', 'QT-12', $d, 3000, date('d-M-Y', strtotime('+7 days'))),
        'credit' => credit_wa_text(['customer_name' => 'Ravi Motors', 'note_no' => 'CN-5', 'note_date' => today(), 'total' => 500, 'refund_mode' => null]),
        'supplier' => supplier_payment_slip_text(['supplier' => 'Sri Agencies', 'no' => 'SP-31', 'date' => today(), 'time' => '05:30 PM', 'amount' => 2000, 'in' => false, 'mode' => 'UPI', 'bill_no' => '', 'before' => 5000, 'balance' => 3000], $sh),
        'purchase' => purchase_wa_text(['supplier' => 'Sri Agencies', 'bill_no' => 'A-118', 'date' => today(), 'lines' => [1, 2, 3], 'total' => 5000, 'paid' => 2000, 'returned' => 0, 'due' => 3000], $sh),
        'order' => wa_msg_text('order', [['', "Purchase order PO-8 from $sh"], ['date', "Date: $d"], ['', "\n1. Product A — 10\n2. Product B — 5"], ['note', "\nNote: Please send soon"], ['thanks', "\nThank you."]]),
        'account' => wa_msg_text('account', [['greet', 'Dear Sri Agencies,'], ['head', "$sh — account statement"], ['head', "Start to $d"], ['open', 'Opening: nil'], ['moves', 'Purchases: Rs. 5,000 · Paid / returns: Rs. 2,000'],
            ['bal', 'Closing: We owe (payable) Rs. 3,000'], ['sign', 'Thank you!']]),
        'route' => wa_msg_text('route', [['greet', 'Dear Ravi Motors,'], ['', "Received Rs. 2,000.00 by Cash on $d, subject to verification."], ['by', "Collected by Kumar for $sh."],
            ['later', 'The official receipt follows once the office verifies it. Thank you!']]),
        'service' => service_message(['service_type' => 'oil', 'due_date' => today()], 'Ravi', 'TN 01 AB 1234'),
        default => due_message('Ravi Motors', 3000, 'en'),
    };
    return wa_zeros() ? $t : preg_replace('/(\d)\.00\b/', '$1', $t);
}
