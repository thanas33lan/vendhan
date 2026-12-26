<?php
/**
 * Email (registration codes, welcome): plain text, or text + HTML (includes/mail_design.php).
 * To stay out of Spam: send by SMTP from a real mailbox, with SPF, DKIM and DMARC records on the sender's domain.
 *   SMTP   when MAIL_SMTP_HOST is set in config/local.php: MAIL_SMTP_PORT (465 = SSL, 587 = STARTTLS), MAIL_SMTP_USER, MAIL_SMTP_PASS
 *   log    MAIL_LOG_FILE set (tests / a copy without email): the message is appended to that file instead
 *   mail() otherwise (Hostinger delivers it when MAIL_FROM is a mailbox of the domain)
 * MAIL_FROM is the sender address, MAIL_FROM_NAME the name shown.
 */
require_once __DIR__ . '/../config/config.php';

/** $c: other MAIL_* values than this site's own (Settings → Configure, test email); $err: why it was not sent. */
function send_mail(string $to, string $subject, string $text, string $html = '', ?array $c = null, string &$err = ''): bool
{
    if ($c === null) foreach (['MAIL_FROM', 'MAIL_FROM_NAME', 'MAIL_SMTP_HOST', 'MAIL_SMTP_PORT', 'MAIL_SMTP_USER', 'MAIL_SMTP_PASS'] as $k) if (defined($k)) $c[$k] = constant($k);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $from = $c['MAIL_FROM'] ?? 'no-reply@' . preg_replace('/^www\./', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $name = $c['MAIL_FROM_NAME'] ?? APP_NAME;
    $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $head = ['From' => '=?UTF-8?B?' . base64_encode($name) . "?= <$from>", 'Reply-To' => $c['MAIL_REPLY_TO'] ?? $from, 'MIME-Version' => '1.0',
             'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => '8bit'];
    $body = $text;
    if ($html !== '') {
        $b = 'b' . bin2hex(random_bytes(12));
        $part = fn(string $type, string $c) => "--$b\nContent-Type: $type; charset=UTF-8\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode($c), 76, "\n") . "\n";
        $body = $part('text/plain', $text) . $part('text/html', $html) . "--$b--\n";
        $head['Content-Type'] = 'multipart/alternative; boundary="' . $b . '"';
        unset($head['Content-Transfer-Encoding']);
    }
    if (defined('MAIL_LOG_FILE') && MAIL_LOG_FILE !== '') {
        return @file_put_contents(MAIL_LOG_FILE, "To: $to\nSubject: $subject\n\n$text\n----\n", FILE_APPEND | LOCK_EX) !== false;
    }
    if (($c['MAIL_SMTP_HOST'] ?? '') !== '') {
        try { return smtp_send($from, $to, $subj, $head, $body, $c); }
        catch (Throwable $e) { $err = $e->getMessage(); error_log('send_mail: ' . $err); return false; }
    }
    $h = '';
    foreach ($head as $k => $v) $h .= "$k: $v\r\n";
    return @mail($to, $subj, $body, $h, '-f' . $from);
}

/** Minimal SMTP client: AUTH LOGIN over SSL (465) or STARTTLS (587). */
function smtp_send(string $from, string $to, string $subj, array $head, string $text, array $c): bool
{
    $port = (int) ($c['MAIL_SMTP_PORT'] ?? 465);
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $c['MAIL_SMTP_HOST'] . ':' . $port, $errno, $err, 20);
    if (!$fp) throw new RuntimeException("SMTP connect: $err");
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): string {
        $all = '';
        while (($l = fgets($fp, 1024)) !== false) { $all .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        return $all;
    };
    $cmd = function (string $c, int $want) use ($fp, $read): string {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        $r = $read();
        if ((int) substr($r, 0, 3) !== $want) throw new RuntimeException('SMTP: ' . trim($r));
        return $r;
    };
    $host = gethostname() ?: 'localhost';
    $cmd('', 220);
    $cmd("EHLO $host", 250);
    if ($port !== 465) {
        $cmd('STARTTLS', 220);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('SMTP: STARTTLS failed');
        $cmd("EHLO $host", 250);
    }
    $cmd('AUTH LOGIN', 334);
    $cmd(base64_encode($c['MAIL_SMTP_USER'] ?? $from), 334);
    $cmd(base64_encode($c['MAIL_SMTP_PASS'] ?? ''), 235);
    $cmd("MAIL FROM:<$from>", 250);
    $cmd("RCPT TO:<$to>", 250);
    $cmd('DATA', 354);
    $msg = "To: <$to>\r\nSubject: $subj\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . ">\r\n";
    foreach ($head as $k => $v) $msg .= "$k: $v\r\n";
    $body = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $text));
    $cmd($msg . "\r\n" . str_replace("\n", "\r\n", $body) . "\r\n.", 250);
    fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return true;
}
