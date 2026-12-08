<?php
/**
 * Language of what is sent to customers (bills, receipts, statements, due reminders — PDF, picture and WhatsApp text).
 *
 *   send_lang_default()  the shop's language = Settings → Company → Bill language (setting bill_lang), 'en' or 'ta'
 *   send_lang_ask()      ask the language every time something is sent (setting send_lang_ask, default on): the main
 *                        languages as buttons, the others in a search list (Settings → Languages)
 *
 * On the website every Send goes through assets/js/send_lang.js (SendLang.pick); in the Billora app through
 * askLang() in mobile/www/app.js. PDFs take &lang=ta|en (includes/pdf_lang.php bill_lang_force).
 */
require_once __DIR__ . '/pdf_lang.php';

function send_lang_default(): string { return bill_lang_setting(); }
function send_lang_ask(): bool { return setting('send_lang_ask', '1') !== '0'; }
function send_lang($v): string { return is_string($v) && isset(langs_menu()[$v]) ? $v : send_lang_default(); }

/** Tamil due-reminder text when the shop has not written its own (Settings → Messages). */
const DUE_MSG_TA = 'வணக்கம் {name}, {company} வழங்கும் நினைவூட்டல். உங்கள் நிலுவைத் தொகை ரூ.{amount}. தயவுசெய்து விரைவில் செலுத்தவும். நன்றி!';

/** The payment-due WhatsApp text for a customer in a language. */
function due_message(string $name, float $amount, string $lang): string
{
    $tpl = $lang === 'en' ? (string) setting('due_msg', '')
        : ((string) setting('due_msg_' . str_replace('-', '_', $lang), '') ?: ($lang === 'ta' ? DUE_MSG_TA
            : lang_doc_tr($lang, 'Hello {name}, this is a reminder from {company}. Your pending amount is Rs.{amount}. Please pay at the earliest. Thank you!')));
    return strtr($tpl, ['{name}' => $name, '{company}' => company_name(), '{amount}' => money(max(0, $amount)), '{phone}' => setting('company_phone', '')]);
}

/** WhatsApp text sent with a bill / receipt (website bill page). */
function bill_message(array $inv, float $due, string $lang, ?array $upi = null): string
{
    $v = ['{name}' => $inv['customer_name'] ?: ($lang === 'ta' ? 'வாடிக்கையாளர்' : lang_doc_tr($lang, 'Customer')), '{company}' => company_name(), '{no}' => $inv['invoice_no'],
          '{date}' => date('d-M-Y', strtotime($inv['invoice_date'])), '{total}' => money($inv['total']), '{due}' => money($due)];
    if ($lang !== 'en' && $lang !== 'ta') {   // any other language (includes/lang_world.php)
        $m = strtr(lang_doc_tr($lang, 'Hello {name}, thank you for your purchase at {company}. Bill {no} dated {date}, amount Rs.{total}. Balance due Rs.{due}.'), $v);
        if ($upi && ($upi['upi'] ?? '') !== '') $m .= ' ' . lang_doc_tr($lang, 'Pay by UPI: {upi} ({payee}).', ['upi' => $upi['upi'], 'payee' => $upi['name']]);
        return $m;
    }
    $m = $lang === 'ta'
        ? strtr('வணக்கம் {name}, {company}-இல் பொருட்கள் வாங்கியதற்கு நன்றி. பில் {no}, தேதி {date}, தொகை ரூ.{total}. நிலுவை ரூ.{due}.', $v)
        : strtr('Hello {name}, thank you for your purchase at {company}. Bill {no} dated {date}, amount Rs.{total}. Balance due Rs.{due}.', $v);
    if ($upi && ($upi['upi'] ?? '') !== '') $m .= $lang === 'ta' ? ' UPI மூலம் செலுத்த: ' . $upi['upi'] . ' (' . $upi['name'] . ').'
                                                                : ' Pay by UPI: ' . $upi['upi'] . ' (' . $upi['name'] . ').';
    return $m;
}

/** <script> for the page head: what the language chooser offers first and whether it asks. */
function send_lang_js(): string
{
    return '<script>window.SEND_LANG = ' . json_encode(['def' => send_lang_default(), 'ask' => send_lang_ask(), 'main' => langs_main(), 'langs' => lang_customer_choices()], JSON_UNESCAPED_UNICODE) . ';</script>';
}

/**
 * A WhatsApp link that asks the language first (assets/js/send_lang.js): href = the English message,
 * data-wa-langs = {code: link} for every language of the shop. $msg = fn(string $lang): string.
 */
function wa_lang_attrs(string $phone, callable $msg): string
{
    $links = [];
    foreach (array_keys(langs_menu()) as $l) $links[$l] = wa_link($phone, $msg($l));
    return 'href="' . e($links['en']) . '" data-wa-langs="' . e(json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}

/**
 * WhatsApp buttons of a printable receipt page: one per main language (Settings → Languages), the shop's other languages in
 * a list that opens the chat when one is picked. No main languages = only the list. $link = fn(string $lang): string (wa.me link).
 */
function wa_lang_links_html(callable $link): string
{
    ['main' => $main, 'more' => $more] = lang_pick_split();
    if (count($main) + count($more) < 2) return '<a class="wa" target="_blank" href="' . e($link('en')) . '">WhatsApp</a>';
    $o = '';
    foreach ($main as $l => $ln) $o .= '<a class="wa" target="_blank" href="' . e($link($l)) . '" translate="no">WhatsApp (' . e($ln) . ')</a>';
    if ($more) {
        $o .= '<select class="wa-more" translate="no" aria-label="WhatsApp in another language" onchange="if(this.value){window.open(this.value,\'_blank\');this.selectedIndex=0}">'
            . '<option value="">' . ($main ? 'WhatsApp in another language…' : 'WhatsApp — choose the language…') . '</option>';
        foreach ($more as $l => $ln) $o .= '<option value="' . e($link($l)) . '">' . e($ln) . '</option>';
        $o .= '</select>';
    }
    return $o;
}
