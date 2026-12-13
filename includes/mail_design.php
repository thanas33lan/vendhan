<?php
/**
 * The design of Billora's emails (codewemedia.com look): CodeWeMedia logo, white card on light blue, teal → blue line,
 * credits at the bottom. Tables and inline styles only — mail programs know little else. Every email also has a plain
 * text version (send_mail()). Values passed in are text: they are escaped here; only mail_*() pieces are HTML.
 */
const MAIL_FONT = "font-family:'DM Sans',Arial,Helvetica,sans-serif;";

function mail_site(string $path = ''): string { return rtrim(company_url(''), '/') . '/' . $path; }

function mail_p(string $text): string
{
    return '<p style="margin:0 0 16px;' . MAIL_FONT . 'font-size:16px;line-height:1.6;color:#3c5269">' . e($text) . '</p>';
}

/** The code, as one piece of text: easy to select, and mail programs that offer "Copy code" find it. */
function mail_code(string $code): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 22px"><tr><td align="center" bgcolor="#e8f4fd" style="background:#e8f4fd;border-radius:8px;padding:22px 12px">'
        . '<p style="margin:0 0 6px;' . MAIL_FONT . 'font-size:14px;line-height:1.4;font-weight:bold;color:#3c5269">Your verification code</p>'
        . '<p style="margin:0;font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:42px;line-height:1.2;font-weight:bold;letter-spacing:8px;color:#001f43">' . e($code) . '</p></td></tr></table>';
}

function mail_button(string $url, string $label): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px"><tr><td align="center" bgcolor="#0061c3" style="background:#0061c3;border-radius:4px">'
        . '<a href="' . e($url) . '" style="display:block;padding:16px 20px;' . MAIL_FONT . 'font-size:16px;line-height:1.3;font-weight:bold;color:#ffffff;text-decoration:none">' . e($label) . '</a></td></tr></table>';
}

/** Rows of label → value. */
function mail_facts(array $rows): string
{
    $h = '';
    foreach ($rows as $k => $v) $h .= '<tr><td style="padding:12px 0;border-bottom:1px solid #dbe7f2;' . MAIL_FONT . 'font-size:14px;line-height:1.5;color:#4d657c">' . e($k)
        . '<br><strong style="font-size:16px;color:#001f43;word-break:break-word">' . e($v) . '</strong></td></tr>';
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border-top:1px solid #dbe7f2">' . $h . '</table>';
}

/** The whole email. $preview: the line shown beside the subject in the inbox; $why: why this person gets it. */
function mail_page(string $title, string $preview, string $body, string $why): string
{
    $link = fn(string $u, string $t) => '<a href="' . e($u) . '" style="color:#0061c3;font-weight:bold;text-decoration:none">' . e($t) . '</a>';
    $small = 'margin:0 0 8px;' . MAIL_FONT . 'font-size:13px;line-height:1.6;color:#4d657c';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#e8f4fd"><div style="display:none;max-height:0;overflow:hidden;opacity:0">' . e($preview) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#e8f4fd" style="background:#e8f4fd"><tr><td align="center" style="padding:28px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="max-width:560px;background:#ffffff;border-radius:8px;overflow:hidden">'
        . '<tr><td align="center" bgcolor="#ffffff" style="background:#ffffff;padding:24px 24px 18px"><a href="' . VENDOR_URL . '"><img src="' . e(mail_site('assets/img/mail-codewemedia.png')) . '" width="150" alt="CodeWeMedia" style="display:block;border:0;width:150px;height:auto;' . MAIL_FONT . 'font-size:20px;font-weight:bold;color:#001f43"></a></td></tr>'
        . '<tr><td height="4" bgcolor="#0061c3" style="height:4px;font-size:0;line-height:0;background:#0061c3;background-image:linear-gradient(120deg,#00d4c5,#0061c3)">&nbsp;</td></tr>'
        . '<tr><td style="padding:32px 28px 12px"><h1 style="margin:0 0 18px;font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:28px;line-height:1.2;letter-spacing:-0.5px;color:#001f43">' . e($title) . '</h1>' . $body . '</td></tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px"><tr><td align="center" style="padding:22px 20px 6px">'
        . '<p style="' . $small . '">' . e($why) . '</p>'
        . '<p style="' . $small . '">' . $link(mail_site('#help'), 'Help') . ' &nbsp;&middot;&nbsp; ' . $link('https://codewemedia.com/billora/', 'About Billora') . ' &nbsp;&middot;&nbsp; ' . $link(mail_site('terms'), 'Terms') . '</p>'
        . '<p style="' . $small . '"><strong style="color:#001f43">Billora</strong> is made by ' . $link(VENDOR_URL, VENDOR_NAME) . '</p></td></tr></table></td></tr></table></body></html>';
}
