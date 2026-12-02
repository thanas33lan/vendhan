<?php
/**
 * Language of what is sent to customers (bills, receipts, statements, due reminders — PDF, picture and WhatsApp text).
 *
 *   send_lang_default()  the shop's language = Settings → Company → Bill language (setting bill_lang), 'en' or 'ta'
 *   send_lang_ask()      ask English / தமிழ் every time something is sent (setting send_lang_ask, default on)
 *
 * On the website every Send goes through assets/js/send_lang.js (SendLang.pick); in the Billora app through
 * askLang() in mobile/www/app.js. PDFs take &lang=ta|en (includes/pdf_lang.php bill_lang_force).
 */
require_once __DIR__ . '/pdf_lang.php';

function send_lang_default(): string { return bill_lang_setting(); }
function send_lang_ask(): bool { return setting('send_lang_ask', '1') !== '0'; }
function send_lang($v): string { return $v === 'ta' || $v === 'en' ? $v : send_lang_default(); }

/** Tamil due-reminder text when the shop has not written its own (Settings → Messages). */
const DUE_MSG_TA = 'வணக்கம் {name}, {company} வழங்கும் நினைவூட்டல். உங்கள் நிலுவைத் தொகை ரூ.{amount}. தயவுசெய்து விரைவில் செலுத்தவும். நன்றி!';

/** The payment-due WhatsApp text for a customer in a language. */
function due_message(string $name, float $amount, string $lang): string
{
    $tpl = $lang === 'ta' ? ((string) setting('due_msg_ta', '') ?: DUE_MSG_TA) : (string) setting('due_msg', '');
    return strtr($tpl, ['{name}' => $name, '{company}' => company_name(), '{amount}' => money(max(0, $amount)), '{phone}' => setting('company_phone', '')]);
}

/** WhatsApp text sent with a bill / receipt (website bill page). */
function bill_message(array $inv, float $due, string $lang, ?array $upi = null): string
{
    $v = ['{name}' => $inv['customer_name'] ?: ($lang === 'ta' ? 'வாடிக்கையாளர்' : 'Customer'), '{company}' => company_name(), '{no}' => $inv['invoice_no'],
          '{date}' => date('d-M-Y', strtotime($inv['invoice_date'])), '{total}' => money($inv['total']), '{due}' => money($due)];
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
    return '<script>window.SEND_LANG = ' . json_encode(['def' => send_lang_default(), 'ask' => send_lang_ask()]) . ';</script>';
}
