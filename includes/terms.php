<?php
/**
 * Terms & Conditions of Billora (CodeWeMedia): shown by terms.php, agreed to with a tick on registration
 * (register.php + the app) and on licence activation (activate.php). TERMS_VERSION is kept with each agreement, so a
 * new version can be told apart from the one a shop agreed to.
 */
const TERMS_VERSION = '2026-12-06';
const TERMS_CONTACT_WA = '+91 99437 34726';

/** [heading, [paragraph, …]] — plain words, no legal jargon. */
function terms_sections(): array
{
    $days = function_exists('trial_days') ? trial_days() : 14;
    return [
        ['About these terms', [
            'Billora is billing software made and run by CodeWeMedia ("we", "us"). It includes the Billora website, the Billora Android app, and copies of the software we install for a shop. "You" means the business that registers or activates Billora, and everyone who signs in to it for that business.',
            'By ticking "I agree" when you register or activate a licence, or by using Billora, you accept these terms. If you do not agree, please do not use Billora.',
        ]],
        ['Your account', [
            'Give true details when you register: business name, owner, mobile number, email and GSTIN (if you have one). Keep your username and password secret; you are responsible for what is done with your logins, including your staff\'s logins.',
            'Tell us at once if you think someone else is using your account.',
        ]],
        ['Free trial', [
            "A new business gets a free trial of $days days with every feature open. When the trial ends, the website and the app are locked until a licence key is entered. Nothing you made during the trial is deleted when it ends.",
        ]],
        ['Licence and editions', [
            'A licence key opens one edition (Professional, Enterprise or Premium) for one business. A key works for one company only and cannot be shared, sold or used again for another company.',
            'What each edition includes is shown on our website and on the licence page. We may improve, add or move features between editions. We will not take away a main feature you paid for during your paid period without telling you first.',
            'Prices, payment and renewal are as agreed with CodeWeMedia when you buy the licence. Fees already paid are not refunded, unless we agree otherwise in writing.',
            'If a licence is used against these terms (for example shared with another business, or not paid for), we may cancel it. The software then locks until the matter is settled.',
        ]],
        ['Your data', [
            'The bills, customers, products, suppliers, payments and photos you enter belong to you. We do not sell your data and do not show it to other businesses. Each company\'s data is kept apart and only your own users can sign in to it.',
            'We keep backups every night to protect against loss. Still, keep your own copies of important records (Billora lets you download bills and reports).',
            'We may look at your data only to run the service, to fix a problem you report, or when the law requires it.',
        ]],
        ['AI features', [
            'Some features use artificial intelligence (AI): reading supplier bills from a photo or PDF, filling in a supplier, customer or product from a photo, the voice assistant, and checking a photo in the calculator. For these, the photo, file or spoken words are sent to our AI provider to be read, and are used only to give you the answer.',
            'AI can make mistakes. Always check what it read — amounts, GST, quantities and totals — before you save a bill or rely on a result. You are responsible for the bills and returns you make.',
            'AI use may be limited per month in some editions, as shown on the licence page.',
        ]],
        ['GST, bills and reports', [
            'Billora helps you make GST bills and reports (such as GSTR-1, GSTR-3B and HSN summaries). You and your accountant remain responsible for the correctness of your bills, tax rates, HSN codes and tax returns, and for filing them on time.',
        ]],
        ['Messages and notifications', [
            'Billora can send phone notifications and messages: from your own admin to your users, and from CodeWeMedia about the service, app updates and important notices. You can turn phone notifications off in the phone\'s settings.',
            'When you send bills, receipts or reminders to your customers on WhatsApp, SMS or email, you are responsible for having their permission and for what you send.',
        ]],
        ['Fair use', [
            'Do not use Billora for anything unlawful, to send spam, to harm or overload the service, to copy or resell the software, or to try to get into other companies\' data. We may suspend an account that does.',
        ]],
        ['Availability and changes', [
            'We work to keep Billora running all day, every day, but there may be short breaks for updates or for reasons outside our control (internet, hosting, power). We are not liable for losses caused by such breaks.',
            'We update Billora regularly. We may change these terms; the new version is shown on this page with its date, and important changes are announced in the app or on the website. Using Billora after a change means you accept the new terms.',
        ]],
        ['Liability', [
            'Billora is provided as it is. As far as the law allows, CodeWeMedia is not liable for indirect losses such as lost profit, lost business or penalties, and our total liability for any claim is limited to the fees you paid us for Billora in the 12 months before the claim.',
        ]],
        ['Ending', [
            'You can stop using Billora at any time. Before you stop, download the records you need. We may close an account that breaks these terms, after telling you where possible.',
        ]],
        ['Law and contact', [
            'These terms are governed by the laws of India.',
            'Questions about these terms: write to us on WhatsApp ' . TERMS_CONTACT_WA . ', through the contact form on codewemedia.com, or with "Message your software provider" on the licence page.',
        ]],
    ];
}

/** "I agree" tick for a form: links to the terms page (opens in a new tab). */
function terms_checkbox_html(bool $checked = false, ?string $error = null, string $class = 'agree'): string
{
    return '<label class="' . e($class) . ($error ? ' bad' : '') . '"><input type="checkbox" name="agree" value="1"' . ($checked ? ' checked' : '') . ' required>'
         . '<span>I have read and agree to the <a href="' . e(url('terms.php')) . '" target="_blank" rel="noopener">Terms &amp; Conditions</a> of ' . e(APP_NAME) . '.</span></label>'
         . ($error ? '<small class="er">' . e($error) . '</small>' : '');
}

/** Keep who agreed and when (this copy's settings). */
function terms_record(string $where, string $who = ''): void
{
    try { save_setting('terms_accepted', json_encode(['v' => TERMS_VERSION, 'at' => date('Y-m-d H:i:s'), 'where' => $where, 'who' => $who])); }
    catch (Throwable $e) { /* not worth stopping for */ }
}
