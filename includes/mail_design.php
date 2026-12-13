<?php
/**
 * The design of Billora's emails (codewemedia.com look): CodeWeMedia logo, white card on light blue, teal → blue line,
 * the company's address, email and phone in a navy footer. Tables and inline styles only — mail programs know little else. Every email also has a plain
 * text version (send_mail()). Values passed in are text: they are escaped here; only mail_*() pieces are HTML.
 */
const MAIL_FONT = "font-family:'DM Sans',Arial,Helvetica,sans-serif;";

/** copy.php of Billora's public site: only the code (after the #, so it is in no server log) and a Copy button. */
function mail_copy_url(string $code): string { return rtrim((string) LOGIN_DIRECTORY_URL, '/') . '/copy#' . $code; }

/** A page of this copy. */
function mail_site(string $path = ''): string { return rtrim(company_url(''), '/') . '/' . $path; }

/** A paragraph; $bold and $after: a highlighted piece in the middle of it. */
function mail_p(string $text, string $bold = '', string $after = ''): string
{
    return '<p style="margin:0 0 16px;' . MAIL_FONT . 'font-size:16px;line-height:1.6;color:#3c5269">' . e($text) . ($bold !== '' ? '<strong style="color:#001f43">' . e($bold) . '</strong>' : '') . e($after) . '</p>';
}

/** The code, as one piece of text: easy to select, and mail programs that offer "Copy code" find it. */
function mail_code(string $code): string
{
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 22px"><tr><td align="center" bgcolor="#e8f4fd" style="background:#e8f4fd;border-radius:8px;padding:22px 12px">'
        . '<p style="margin:0 0 6px;' . MAIL_FONT . 'font-size:14px;line-height:1.4;font-weight:bold;color:#3c5269">Your OTP</p>'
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

/** Numbered guidance: what to do → how. */
function mail_steps(string $heading, array $steps): string
{
    $h = ''; $n = 0;
    foreach ($steps as $k => $v) $h .= '<tr><td width="44" valign="top" style="padding:0 0 16px"><table role="presentation" cellpadding="0" cellspacing="0"><tr><td width="30" height="30" align="center" bgcolor="#001f43" style="background:#001f43;border-radius:15px;' . MAIL_FONT . 'font-size:14px;font-weight:bold;color:#ffffff">' . ++$n . '</td></tr></table></td>'
        . '<td valign="top" style="padding:3px 0 16px;' . MAIL_FONT . 'font-size:15px;line-height:1.55;color:#3c5269"><strong style="color:#001f43">' . e($k) . '</strong><br>' . e($v) . '</td></tr>';
    return '<h2 style="margin:8px 0 16px;font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:19px;line-height:1.3;color:#001f43">' . e($heading) . '</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px">' . $h . '</table>';
}

/** The same steps for the plain text version. */
function mail_steps_text(string $heading, array $steps): string
{
    $t = "$heading\n"; $n = 0;
    foreach ($steps as $k => $v) $t .= ++$n . ". $k — $v\n";
    return $t;
}

/** The end of every plain text email. */
function mail_foot_text(string $why): string
{
    return "$why\n\n" . APP_NAME . ' is made by ' . VENDOR_NAME . "\n" . VENDOR_ADDRESS . "\nEmail: " . VENDOR_EMAIL . "\nPhone: " . VENDOR_PHONE . "\n" . VENDOR_URL;
}

/** The whole email. $preview: the line shown beside the subject in the inbox; $why: why this person gets it. */
function mail_page(string $title, string $preview, string $body, string $why): string
{
    $link = fn(string $u, string $t, string $c = '#0061c3') => '<a href="' . e($u) . '" style="color:' . $c . ';font-weight:bold;text-decoration:none">' . e($t) . '</a>';
    $line = fn(string $label, string $html) => '<tr><td valign="top" width="72" style="padding:3px 0;' . MAIL_FONT . 'font-size:14px;line-height:1.6;color:#a9c4de">' . $label . '</td><td valign="top" style="padding:3px 0;' . MAIL_FONT . 'font-size:14px;line-height:1.6;color:#ffffff">' . $html . '</td></tr>';
    $pub = fn(string $path) => rtrim((string) LOGIN_DIRECTORY_URL, '/') . '/' . $path;   // Billora's public site: logo, help and terms open from every copy
    $logo = e($pub('assets/img/mail-codewemedia.png'));
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#e8f4fd"><div style="display:none;max-height:0;overflow:hidden;opacity:0">' . e($preview) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#e8f4fd" style="background:#e8f4fd"><tr><td align="center" style="padding:28px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="max-width:600px;background:#ffffff;border-radius:8px;overflow:hidden">'
        // header
        . '<tr><td style="padding:20px 28px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td valign="middle"><a href="' . VENDOR_URL . '"><img src="' . $logo . '" width="120" alt="CodeWeMedia" style="display:block;border:0;width:120px;height:auto;' . MAIL_FONT . 'font-size:20px;font-weight:bold;color:#001f43"></a></td>'
        . '<td align="right" valign="middle" style="font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:22px;line-height:1.2;font-weight:bold;color:#001f43">' . e(APP_NAME) . '<br><span style="' . MAIL_FONT . 'font-size:13px;font-weight:normal;color:#4d657c">Billing for your shop</span></td></tr></table></td></tr>'
        . '<tr><td height="4" bgcolor="#0061c3" style="height:4px;font-size:0;line-height:0;background:#0061c3;background-image:linear-gradient(120deg,#00d4c5,#0061c3)">&nbsp;</td></tr>'
        // body
        . '<tr><td style="padding:32px 28px 14px"><h1 style="margin:0 0 18px;font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:28px;line-height:1.2;letter-spacing:-0.5px;color:#001f43">' . e($title) . '</h1>' . $body . '</td></tr>'
        // footer
        . '<tr><td bgcolor="#001f43" style="background:#001f43;padding:26px 28px"><p style="margin:0 0 10px;font-family:\'Space Grotesk\',Arial,Helvetica,sans-serif;font-size:20px;line-height:1.3;font-weight:bold;color:#ffffff">' . e(VENDOR_NAME) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $line('Address', e(VENDOR_ADDRESS)) . $line('Email', $link('mailto:' . VENDOR_EMAIL, VENDOR_EMAIL, '#4fe3d8'))
        . $line('Phone', $link('tel:' . str_replace(' ', '', VENDOR_PHONE), VENDOR_PHONE, '#4fe3d8')) . $line('Website', $link(VENDOR_URL, preg_replace('#^https?://#', '', VENDOR_URL), '#4fe3d8')) . '</table></td></tr></table>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px"><tr><td align="center" style="padding:20px 20px 6px;' . MAIL_FONT . 'font-size:13px;line-height:1.6;color:#4d657c">' . e($why) . '<br>'
        . $link($pub('#help'), 'Help') . ' &nbsp;&middot;&nbsp; ' . $link('https://codewemedia.com/billora/', 'About Billora') . ' &nbsp;&middot;&nbsp; ' . $link($pub('terms'), 'Terms') . '</td></tr></table></td></tr></table></body></html>';
}
