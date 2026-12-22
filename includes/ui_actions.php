<?php
/**
 * The round buttons, "+" sheets and reminder sheet of the website: the same look as the app's (assets/css/ui.css, assets/js/ui.js).
 *
 *   A button is [icon (bi-*), text, tone, href or '', extra attributes]. false / null entries are skipped, so a page can
 *   write  can('x') ? [...] : null.  Tones: blue, violet, teal, green, orange, rose, red.
 *   ua_sheet('id', 'Title', [['Group', [buttons]], …])      opened by any data-ua-open="#id"
 *   ua_form_sheet('id', 'Title', '#card')                   shows a form that is already on the page inside a sheet
 */
require_once __DIR__ . '/sales_docs.php';
require_once __DIR__ . '/task_reminders.php';
require_once __DIR__ . '/payment_files.php';
require_once __DIR__ . '/books.php';   // + money_accounts.php: from / into which account

function ua_round(array $b, int $n = 0): string
{
    [$ic, $t, $tone, $href, $attr] = $b + [2 => 'blue', 3 => '', 4 => ''];
    $in = '<span class="ua-ic ua-' . $tone . '"><i class="bi ' . $ic . '"></i></span><span class="ua-t">' . e($t) . '</span>';
    $at = ' class="ua-rb" style="--i:' . $n . '"' . ($attr !== '' ? ' ' . $attr : '');
    return $href !== '' ? '<a href="' . e($href) . '"' . $at . '>' . $in . '</a>' : '<button type="button"' . $at . '>' . $in . '</button>';
}

function ua_rounds(array $list, string $class = ''): string
{
    $h = ''; $n = 0;
    foreach (array_filter($list) as $b) $h .= ua_round($b, $n++);
    return $h === '' ? '' : '<div class="ua-rbs ' . $class . '">' . $h . '</div>';
}

function ua_modal(string $id, string $title, string $body, string $attr = ''): string
{
    return '<div class="modal fade ua-sheet d-print-none" id="' . e($id) . '" tabindex="-1" aria-labelledby="' . e($id) . 'T" aria-hidden="true"' . ($attr !== '' ? ' ' . $attr : '') . '><div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">'
        . '<div class="modal-header"><h5 class="modal-title" id="' . e($id) . 'T">' . e($title) . '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        . '<div class="modal-body">' . $body . '</div></div></div></div>';
}

/** "+" sheet: groups of round buttons. '' when there is nothing this login may do. */
function ua_sheet(string $id, string $title, array $groups): string
{
    $h = ''; $n = 0;
    foreach ($groups as [$head, $list]) {
        $g = '';
        foreach (array_filter($list) as $b) $g .= ua_round($b, $n++);
        if ($g !== '') $h .= ($head !== '' ? '<div class="ua-h">' . e($head) . '</div>' : '') . '<div class="ua-rbs grid">' . $g . '</div>';
    }
    return $h === '' ? '' : ua_modal($id, $title, $h, 'data-ua-menu');
}

/** A form of the page (a card body …) shown in a sheet; it goes back to its place when the sheet closes. */
function ua_form_sheet(string $id, string $title, string $from): string { return ua_modal($id, $title, '', 'data-ua-from="' . e($from) . '"'); }

function ua_plus(string $sheet, string $label = 'More options'): string
{
    return '<button type="button" class="btn ua-plus" data-ua-open="#' . e($sheet) . '" aria-label="' . e($label) . '" title="' . e($label) . '"><i class="bi bi-plus-lg"></i></button>';
}

/**
 * ✎ on money already collected or paid (ledgers): opens the edit sheet (ua_pay_edit_sheet). '' when this login may not change payments.
 * $d: what = pay | bill (paid at billing), id, amount, mode, date, note, bill (id), bill_no, sub (a line under the title), old (dues besides this bill).
 */
function ua_pay_edit_btn(array $d): string
{
    require_once __DIR__ . '/payment_edit.php';
    if (!payments_can_edit()) return '';
    return '<button type="button" class="btn btn-sm btn-icon btn-outline-secondary" data-ua-payedit="' . e(json_encode($d, JSON_UNESCAPED_UNICODE)) . '" title="Edit this payment" aria-label="Edit this payment"><i class="bi bi-pencil"></i></button>';
}

/** The sheet behind the ✎ buttons of one customer / supplier page. $bills = [id => label] a payment can be against. */
function ua_pay_edit_sheet(array $bills, string $action = ''): string
{
    require_once __DIR__ . '/payment_edit.php';
    if (!payments_can_edit()) return '';
    $opt = '<option value="">On account (no single bill)</option>';
    foreach ($bills as $id => $l) $opt .= '<option value="' . (int) $id . '">' . e($l) . '</option>';
    $modes = '';
    foreach (['Cash', 'UPI', 'Card', 'Bank', 'Cheque'] as $m) $modes .= "<option>$m</option>";
    return ua_modal('uaPayEdit', 'Edit payment', '<p class="text-muted small mb-2" data-t="sub" translate="no"></p><form method="post"' . ($action !== '' ? ' action="' . e($action) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="action"><input type="hidden" name="payment_id"><div class="row g-2">'
        . '<div class="col-6"><label class="form-label" for="uaPeAmt">Amount ₹</label><input class="form-control num" id="uaPeAmt" name="amount" inputmode="decimal" autocomplete="off" required></div>'
        . '<div class="col-6"><label class="form-label">Mode</label><select class="form-select" name="mode">' . $modes . '</select></div><div class="col-12" data-for="pay">' . pay_account_html('in', ['saved' => true]) . '</div>'
        . '<div class="col-6" data-for="pay"><label class="form-label">Date</label><input type="date" data-native class="form-control" name="paid_on" max="' . today() . '"></div>'
        . '<div class="col-6" data-for="pay" data-bill><label class="form-label">Against bill</label><select class="form-select" name="bill_id">' . $opt . '</select></div>'
        . '<div class="col-12" data-for="pay"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="255"></div>'
        . '<div class="col-12" data-for="bill" data-old><label class="form-label">This money was for</label><select class="form-select" name="for"><option value="bill">This bill</option><option value="old">Old dues</option></select></div>'
        . '<div class="col-12 small text-muted" data-for="bill">0 = nothing was paid at billing.</div>'
        . '</div><button class="btn btn-primary w-100 mt-3"><i class="bi bi-check-lg"></i> Save changes</button></form>');
}

/** "This bill" or "Old dues"? Asked when money comes in with a new bill of a customer with old dues (uaPaidFor in assets/js/ui.js). */
function ua_paid_for_sheet(): string
{
    $o = fn($k, $ic, $t) => '<button type="button" class="ua-pfor" data-k="' . $k . '"><b><i class="bi ' . $ic . '"></i> <span>' . $t . '</span></b>'
        . '<span><span>This bill due</span><em data-v="' . $k . '-bill"></em></span><span><span>Old dues left</span><em data-v="' . $k . '-old"></em></span></button>';
    return ua_modal('uaPaidFor', 'What is this money for?', '<div class="ua-pfor-top"><span><span>Amount received</span><b data-v="paid"></b></span><span><span>Old dues</span><b class="text-danger" data-v="old"></b></span></div>'
        . $o('bill', 'bi-receipt', 'This bill') . $o('old', 'bi-wallet2', 'Old dues'));
}

/** Sort list of a page: [value => label], the first is the default; assets/js/ui.js remembers the choice in this browser. */
function ua_sort(string $key, array $opts): string
{
    return isset($opts[(string) get('sort')]) ? (string) get('sort') : (string) array_key_first($opts);
}
function ua_sort_select(string $key, array $opts, string $cur): string
{
    $h = '<select class="form-select" name="sort" data-ua-sort="' . e($key) . '" aria-label="Sort">';
    foreach ($opts as $v => $l) $h .= '<option value="' . e((string) $v) . '"' . ((string) $v === $cur ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . '</select>';
}

/** What the Bill button may make for this login: [key => [text, icon, tone, link]]. $qs goes on every link (e.g. customer_id=5). */
function ua_bill_kinds(string $qs = ''): array
{
    $q = $qs !== '' ? '&' . $qs : '';
    $o = [];
    if (can('bills.create')) {
        $o['cash'] = ['Cash bill', 'bi-cash-stack', 'green', url('admin/invoices/edit.php?type=cash' . $q)];
        if (gst_on()) $o['gst'] = ['GST invoice', 'bi-receipt', 'blue', url('admin/invoices/edit.php?type=gst' . $q)];
    }
    if (can('quotes.create') && !is_route_user()) {
        $look = ['quote' => ['Quotation', 'bi-file-earmark-text', 'violet'], 'proforma' => ['Proforma invoice', 'bi-file-earmark-ruled', 'orange'], 'challan' => ['Delivery challan', 'bi-truck-flatbed', 'teal']];
        foreach (sales_docs_ready() ? $look : ['quote' => $look['quote']] as $k => [$t, $ic, $tone]) $o[$k] = [$t, $ic, $tone, url('admin/quotations/edit.php?kind=' . $k . $q)];
    }
    return $o;
}
function ua_bill_buttons(string $qs = ''): array
{
    $r = [];
    foreach (ua_bill_kinds($qs) as $k => [$t, $ic, $tone, $href]) $r[] = [$ic, $t, $tone, $href, 'data-ua-kind="' . $k . '"'];
    return $r;
}

/* ------------------------------------------------------------------ reminders: Done / Change date */

function ua_task_can_pay(array $t): bool { return $t['customer_id'] ? can('payments.receive') : ($t['supplier_id'] ? can('suppliers.pay') : false); }

/** Done button of one reminder (a task_reminders_open() row); '' when this login may do nothing with it. */
function ua_task_button(array $t, string $class = 'btn btn-sm btn-success'): string
{
    $edit = can('reminders.send'); $pay = ua_task_can_pay($t); $loan = task_reminder_loan((int) $t['id']);
    if (!$edit && !$pay) return '';
    if ($loan) { $pay = false; if (!$edit) return ''; }   // its instalment is paid on the loan (app: Cash & Bank)
    $d = ['id' => (int) $t['id'], 'date' => $t['due_date'], 'dateText' => date('d-M-Y', strtotime($t['due_date'])), 'title' => (string) $t['title'], 'party' => (string) $t['party'],
          'sup' => (bool) $t['supplier_id'], 'link' => $t['party'] !== '' && !empty($t['link']) && ($t['supplier_id'] ? can('suppliers.view') : can('customers.view')) ? url($t['link']) : '', 'amount' => $t['amount'] === null ? '' : (string) round((float) $t['amount'], 2), 'cheque' => task_reminder_is_cheque($t), 'chequeNo' => task_reminder_cheque_no($t),
          'repeat' => $t['repeat_every'] !== 'none', 'pay' => $pay, 'edit' => $edit, 'loan' => (bool) $loan];
    return '<button type="button" class="' . $class . '" data-ua-task="' . e(json_encode($d, JSON_UNESCAPED_UNICODE)) . '"><i class="bi bi-check2"></i> Done</button>';
}

/** The sheet behind those buttons (once per page). $back: 'dash' or '' (the reminders page). */
function ua_task_sheet(string $back = ''): string
{
    $hid = '<input type="hidden" name="id"><input type="hidden" name="seen"><input type="hidden" name="back" value="' . e($back) . '">';
    $act = e(url('admin/reminders/index.php?tab=todo'));
    $day = fn($n) => date('Y-m-d', strtotime(today() . " +$n days"));
    $chips = '<div class="ua-chips" data-ua-days>';
    foreach ([1 => 'Tomorrow', 3 => '3 days', 7 => '1 week', 15 => '15 days', 30 => '1 month'] as $n => $l) $chips .= '<button type="button" data-d="' . $day($n) . '">' . $l . '</button>';
    $chips .= '</div>';
    $modes = '';
    foreach (['Cash' => 'bi-cash', 'UPI' => 'bi-phone', 'Card' => 'bi-credit-card', 'Bank' => 'bi-bank', 'Cheque' => 'bi-card-heading'] as $m => $ic)
        $modes .= '<label><input type="radio" name="mode" value="' . $m . '"' . ($m === 'Cash' ? ' checked' : '') . '><span><i class="bi ' . $ic . '"></i>' . $m . '</span></label>';
    $body = '<div class="ua-task-top"><span class="ua-ic ua-orange"><i class="bi bi-bell"></i></span><div><b translate="no"><a data-t="party"></a></b><small data-t="title"></small></div><span class="ua-task-date" data-t="date"></span></div>'
        . '<div class="ua-seg" role="tablist"><button type="button" data-pane="pay">Payment</button><button type="button" data-pane="move">Change date</button><button type="button" data-pane="done">No payment</button></div>'
        . '<form method="post" action="' . $act . '" enctype="multipart/form-data" data-form="pay">' . csrf_field() . '<input type="hidden" name="action" value="task_settle">' . $hid
        . '<label class="form-label" for="uaAmt" data-t="amtLabel">Amount received</label><div class="ua-amt"><span>₹</span><input id="uaAmt" name="amount" inputmode="decimal" autocomplete="off" required></div>'
        . '<div class="ua-modes" role="radiogroup" aria-label="Paid by">' . $modes . '</div>' . pay_account_html('out', ['cheque' => true])
        . '<div class="row g-2 mt-1"><div class="col-6"><label class="form-label">Date</label><input type="date" data-native class="form-control" name="paid_on" value="' . today() . '" max="' . today() . '"></div>'
        . '<div class="col-6"><label class="form-label">Note</label><input class="form-control" name="note" maxlength="200" placeholder="Optional"></div></div>'
        . '<div class="ua-rest" data-rest hidden><label class="form-label"><span data-t="rest"></span> — remind again on</label><input type="date" data-native class="form-control" name="next_date" min="' . $day(1) . '"><div class="small text-muted mt-1">Leave empty to close this reminder.</div></div>'
        . (payment_files_ready() ? '<div class="mt-3">' . payment_files_input_html() . '</div>' : '')
        . '<button class="btn btn-success w-100 mt-3 ua-go"><i class="bi bi-check2-circle"></i> <span data-t="goPay">Save payment</span></button><div class="small text-muted text-center mt-2">Goes into the ledger and closes this reminder. You can send the receipt next.</div></form>'
        . '<form method="post" action="' . $act . '" data-form="move">' . csrf_field() . '<input type="hidden" name="action" value="task_move">' . $hid
        . $chips . '<label class="form-label mt-2" for="uaMove">New due date</label><input type="date" data-native class="form-control" id="uaMove" name="date" min="' . today() . '" required>'
        . '<button class="btn btn-primary w-100 mt-3 ua-go"><i class="bi bi-calendar-check"></i> Change date</button></form>'
        . '<form method="post" action="' . $act . '" data-form="done">' . csrf_field() . '<input type="hidden" name="action" value="task_done">' . $hid
        . '<p class="mb-2" data-t="doneText"></p><button class="btn btn-primary w-100 ua-go"><i class="bi bi-check2"></i> Mark done</button></form>';
    return ua_modal('uaTask', 'Reminder', $body);
}
