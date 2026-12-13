<?php
/**
 * "Forgot password?" by email OTP (admin/forgot.php). Only on a copy with a real mail server (MAIL_SMTP_HOST).
 * The waiting OTP of a login: settings key pw_reset_<user id>, JSON {hash, exp, tries, sent: [times of the last 24 h]} — no OTP in clear.
 * The page answers the same for a login that exists and one that does not, and the email leaves after the answer.
 * A reset also signs the login out everywhere: app tokens are deleted, web sessions older than pw_reset_at_<id> end
 * (current_user() in auth.php).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/signin_notice.php';   // signin_mail_ready(), mail_after_answer(), the mailer and the design
require_once __DIR__ . '/login_directory.php';

const PW_OTP_MINUTES = 15;
const PW_OTP_TRIES = 5;
const PW_OTP_PER_HOUR = 5;
const PW_OTP_PER_DAY = 10;
const PW_MIN = 6;
const PW_NO_HASH = '$2y$12$SAVQZgSAYFQZH2sugu2SA.ud.KKqu3jbc79Oz48m6WqPZYItKPbym';   // compared when there is no OTP, so the answer takes as long

function pw_reset_offered(): bool { return signin_mail_ready(['email' => 'a@example.com']); }

/** Runs $fn(the saved state) with that state locked, so two requests at once cannot get extra tries; saves what it returns first. */
function pw_reset_locked(int $uid, callable $fn): mixed
{
    $k = 'pw_reset_' . $uid;
    q("INSERT IGNORE INTO settings (k, v) VALUES (?, '')", [$k]);
    db()->beginTransaction();
    try {
        $s = json_decode((string) scalar("SELECT v FROM settings WHERE k = ? FOR UPDATE", [$k]), true) ?: [];
        [$new, $result] = $fn($s);
        q("UPDATE settings SET v = ? WHERE k = ?", [$new ? json_encode($new) : '', $k]);
        db()->commit();
        return $result;
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
}

/** Makes an OTP for this username / email and emails it (call it through mail_after_answer(), so the time says nothing either); nothing when there is no such login, no email, or too many were asked. */
function pw_reset_send(string $login): void
{
    $u = user_for_login($login);
    if (!$u || !signin_mail_ready($u)) return;
    $otp = (string) random_int(100000, 999999);
    $ok = pw_reset_locked((int) $u['id'], function (array $s) use ($otp) {
        $sent = array_values(array_filter($s['sent'] ?? [], fn($t) => $t > time() - 86400));
        $hour = count(array_filter($sent, fn($t) => $t > time() - 3600));
        if (($sent && end($sent) > time() - 60) || $hour >= PW_OTP_PER_HOUR || count($sent) >= PW_OTP_PER_DAY) return [$s, false];
        return [['hash' => password_hash($otp, PASSWORD_DEFAULT), 'exp' => time() + PW_OTP_MINUTES * 60, 'tries' => 0, 'sent' => [...$sent, time()]], true];
    });
    if ($ok) pw_otp_mail($u['email'], $u['name'], company_name(), $otp);
}

/** Checks the OTP and sets the new password. False: wrong, used or too old — the caller says no more than that. */
function pw_reset_finish(string $login, string $otp, string $password): bool
{
    if (strlen($password) < PW_MIN) throw new InvalidArgumentException('Use at least ' . PW_MIN . ' characters.');
    $otp = preg_replace('/\D/', '', $otp);
    $u = user_for_login($login);
    if (!$u) { password_verify($otp, PW_NO_HASH); return false; }
    $ok = pw_reset_locked((int) $u['id'], function (array $s) use ($otp, $u, $password) {
        if (empty($s['hash']) || $s['exp'] < time() || $s['tries'] >= PW_OTP_TRIES) { password_verify($otp, PW_NO_HASH); return [$s, false]; }
        if (!password_verify($otp, $s['hash'])) { $s['tries']++; return [$s, false]; }
        q("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        return [['sent' => $s['sent']], true];   // used: it cannot work again
    });
    if (!$ok) return false;
    save_setting('pw_reset_at_' . $u['id'], (string) time());
    try { q("DELETE FROM mobile_tokens WHERE user_id = ?", [$u['id']]); } catch (PDOException $e) { /* a copy without the app tables */ }
    if (signin_mail_ready($u)) mail_after_answer(fn() => pw_changed_mail($u['email'], $u['name'], company_name(), date('d M Y, h:i A')));
    return true;
}

function pw_otp_mail(string $email, string $name, string $company, string $otp): bool
{
    $app = APP_NAME; $mins = PW_OTP_MINUTES;
    $why = "You get this email because someone asked for a new password for your login of $company. If it was not you, ignore it: your password stays as it is.";
    $line = ["The OTP to reset your password on $app is ", ". It is valid for $mins minutes and can be used only once."];
    $never = "Never share this OTP with anyone. $app and " . VENDOR_NAME . ' will not ask you for it by phone, email or WhatsApp.';
    return send_mail($email, "$otp is your OTP to reset your $app password",
        "Hello $name,\n\n{$line[0]}$otp{$line[1]}\n\nOTP:\n\n    $otp\n\nShop: $company\n\n$never\n\n" . mail_foot_text($why),
        mail_page('Reset your password', "{$line[0]}$otp{$line[1]}", mail_p("Hello $name,") . mail_p($line[0], $otp, $line[1])
            . mail_code($otp) . mail_button(mail_copy_url($otp), 'Copy code') . mail_facts(['Shop' => $company]) . mail_p($never), $why));
}

function pw_changed_mail(string $email, string $name, string $company, string $when): bool
{
    $app = APP_NAME;
    $why = "You get this email because this address belongs to a login of $company on $app.";
    $intro = "The password of your login for $company was changed with an OTP sent to this email. You are signed out on every phone and computer: sign in with the new password.";
    $not = 'If it was not you, change the password of this email account first. Then write to ' . VENDOR_EMAIL . ' or call ' . VENDOR_PHONE . '.';
    return send_mail($email, "Your $app password was changed", "Hello $name,\n\n$intro\n\nTime: $when\n\n$not\n\n" . mail_foot_text($why),
        mail_page('Password changed', "The password for $company was changed.", mail_p("Hello $name,") . mail_p($intro) . mail_facts(['Shop' => $company, 'Time' => $when]) . mail_p($not), $why));
}
