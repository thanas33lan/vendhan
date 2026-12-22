<?php
/**
 * Field checks used by the website forms AND the app API (admin/api/mobile.php), so both say the same thing.
 * Each v_*() returns [clean value, null] or [what was typed, the message for the person].
 * An empty value is fine (null) unless the field is required: the caller says when a field must be filled.
 */

const PW_MIN = 8;   // the shortest password: new logins, resets by the admin, the app, forgot password

/** Why this password cannot be used, or null when it is fine. */
function password_problem(string $pw, string $username = ''): ?string
{
    if (strlen($pw) < PW_MIN) return 'The password needs at least ' . PW_MIN . ' characters.';
    if (strlen($pw) > 200) return 'The password is too long (200 characters at most).';
    if ($username !== '' && strcasecmp(trim($pw), trim($username)) === 0) return 'The password cannot be the same as the username.';
    if (preg_match('/^(.)\1+$/', $pw)) return 'The password cannot be one character repeated.';
    if (in_array(strtolower($pw), ['password', 'password1', '12345678', '123456789', '1234567890', 'qwertyui', 'qwerty123', '11111111', 'abcd1234'], true)) {
        return 'This password is too easy to guess. Choose another.';
    }
    return null;
}

/**
 * Sign a login out everywhere: every phone (app tokens) and every browser session (signed in before now).
 * Used when an admin sets a new password or when the person asks for "Sign out everywhere".
 * $keepTokenId: the phone doing it (the app) stays signed in.
 */
function user_sign_out_everywhere(int $uid, int $keepTokenId = 0): void
{
    save_setting('pw_reset_at_' . $uid, (string) time());   // current_user() drops sessions that signed in before this
    try { q("DELETE FROM mobile_tokens WHERE user_id = ? AND id <> ?", [$uid, $keepTokenId]); } catch (PDOException $e) { /* a copy without the app tables */ }
    if (session_status() === PHP_SESSION_ACTIVE && (int) ($_SESSION['uid'] ?? 0) === $uid && !defined('MOBILE_API')) {
        $_SESSION['at'] = time() + 1;   // the person doing it stays signed in on this browser
    }
}

/**
 * A phone number. Indian mobile: 10 digits starting 6–9 (+91 / 91 / 0 in front is taken off).
 * A landline is kept when $mobileOnly is false: 0 + STD code + number (11 digits) or 10 digits without the 0.
 */
function v_phone(?string $s, string $label = 'Phone', bool $mobileOnly = false): array
{
    $s = trim((string) $s);
    if ($s === '') return [null, null];
    if (preg_match('/[^0-9+\-\s().]/', $s)) return [$s, "$label: use digits only (spaces and - are fine)."];
    $d = preg_replace('/\D/', '', $s);
    if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0' && preg_match('/^[6-9]/', substr($d, 1))) $d = substr($d, 1);
    if (preg_match('/^[6-9]\d{9}$/', $d)) return [$d, null];
    if (!$mobileOnly && (preg_match('/^0[1-9]\d{9}$/', $d) || preg_match('/^[2-5]\d{9}$/', $d))) return [$d, null];
    return [$s, $mobileOnly ? "$label: enter a 10-digit mobile number (starting with 6, 7, 8 or 9)."
                            : "$label: enter a 10-digit mobile number, or a landline with its STD code (e.g. 0452 2345678)."];
}

/** Does $g look like a real GSTIN: 15 characters, valid state code, PAN pattern and the check character right? */
function gstin_valid(string $g): bool
{
    $g = strtoupper(trim($g));
    if (!preg_match('/^(\d{2})[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $g, $m)) return false;
    if ((int) $m[1] < 1 || (int) $m[1] > 99) return false;
    $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $sum = 0;
    for ($i = 0; $i < 14; $i++) {
        $p = strpos($chars, $g[$i]) * ($i % 2 ? 2 : 1);
        $sum += intdiv($p, 36) + $p % 36;
    }
    return $g[14] === $chars[(36 - $sum % 36) % 36];
}

/** A GSTIN, upper case without spaces. */
function v_gstin(?string $s): array
{
    $g = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $s));
    if ($g === '') return [null, null];
    if (strlen($g) !== 15) return [$g, 'GSTIN: it has 15 characters (you typed ' . strlen($g) . ').'];
    if (!gstin_valid($g)) return [$g, 'GSTIN ' . $g . ' is not valid — check each character (2-digit state code, the PAN, then 3 more).'];
    if (!v_state_ok(substr($g, 0, 2))) return [$g, 'GSTIN: ' . substr($g, 0, 2) . ' is not a state code.'];
    return [$g, null];
}

/** GST state codes: 01–38, 97 (other territory), 99 (centre jurisdiction). */
function v_state_ok(string $c): bool
{
    return ctype_digit($c) && strlen($c) === 2 && (((int) $c >= 1 && (int) $c <= 38) || in_array((int) $c, [97, 99], true));
}

/** A state code, 2 digits ("7" becomes "07"). With a GSTIN, the code must be the GSTIN's first 2 digits (empty = taken from it). */
function v_state(?string $s, ?string $gstin = null): array
{
    $c = trim((string) $s);
    if ($c !== '' && !ctype_digit($c)) return [$s, 'State code: use the 2-digit GST state code (01 to 38, e.g. 33 for Tamil Nadu).'];
    if (strlen($c) === 1) $c = '0' . $c;
    $fromGst = $gstin ? substr($gstin, 0, 2) : '';
    if ($c === '') return [$fromGst ?: null, null];
    if (!v_state_ok($c)) return [$s, 'State code: use the 2-digit GST state code (01 to 38, e.g. 33 for Tamil Nadu).'];
    if ($fromGst !== '' && $c !== $fromGst) return [$c, "State code $c does not match the GSTIN, which starts with $fromGst."];
    return [$c, null];
}

/** An email address (lower case). */
function v_email(?string $s, string $label = 'Email'): array
{
    $s = strtolower(trim((string) $s));
    if ($s === '') return [null, null];
    if (strlen($s) > 150 || !filter_var($s, FILTER_VALIDATE_EMAIL)) return [$s, "$label: enter a full email address, like name@example.com."];
    return [$s, null];
}

/** A 6-digit Indian PIN code. */
function v_pincode(?string $s): array
{
    $s = preg_replace('/\s+/', '', (string) $s);
    if ($s === '') return [null, null];
    return preg_match('/^[1-9]\d{5}$/', $s) ? [$s, null] : [$s, 'PIN code: 6 digits, not starting with 0.'];
}

/**
 * Text no longer than its database column. $required: say so when it is empty.
 * Returns [trimmed text or null, message or null].
 */
function v_text(?string $s, string $label, int $max, bool $required = false): array
{
    $s = trim((string) $s);
    if ($s === '') return [null, $required ? "$label is required." : null];
    if (mb_strlen($s) > $max) return [$s, "$label is too long — $max characters at most (you typed " . mb_strlen($s) . ').'];
    return [$s, null];
}

/**
 * An amount or number typed in a box ("1,250.50" is fine). Empty = 0.
 * $min / $max: the smallest / largest allowed; $label names the box in the message.
 */
function v_amount($s, string $label, float $min = 0, float $max = 10000000): array
{
    $t = trim(str_replace([',', '₹', ' '], '', (string) $s));
    if ($t === '') return [0.0, null];
    if (!is_numeric($t)) return [$s, "$label: type a number."];
    $n = (float) $t;
    if ($n < $min) return [$n, $min == 0 ? "$label cannot be below 0." : "$label must be at least " . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.') . '.'];
    if ($n > $max) return [$n, "$label is too large (" . number_format($max, 0, '.', ',') . ' at most).'];
    return [round($n, 4), null];
}

/** GST rates a product can have. */
const GST_RATES = [0, 0.1, 0.25, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40];

/** Is $r one of the GST rates (18 and 18.00 both are)? */
function gst_rate_ok($r): bool
{
    if (!is_numeric($r)) return false;
    foreach (GST_RATES as $g) if (abs((float) $r - $g) < 0.001) return true;
    return false;
}

function v_gst_rate($s): array
{
    $t = trim(str_replace('%', '', (string) $s));
    if ($t === '') return [0.0, null];
    if (!gst_rate_ok($t)) return [$s, 'GST rate: choose one of ' . implode(', ', GST_RATES) . ' %.'];
    return [(float) $t, null];
}

/**
 * A date typed as YYYY-MM-DD (from <input type="date">). $future: may it be after today?
 * $years: how far back it may go.
 */
function v_date(?string $s, string $label = 'Date', bool $future = false, int $years = 10): array
{
    $s = trim((string) $s);
    if ($s === '') return [null, null];
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s) return [$s, "$label: not a real date."];
    if (!$future && $s > date('Y-m-d')) return [$s, "$label cannot be in the future."];
    if ($s < date('Y-m-d', strtotime("-$years years"))) return [$s, "$label is more than $years years ago — check the year."];
    return [$s, null];
}

/**
 * Collects the messages of one form: $V = new Checks; $x = $V->take(v_phone(...), 'phone'); if ($V->ok()) save.
 * ->flash() shows them in one red alert at the top; ->errors gives field => message for marking the boxes red.
 */
final class Checks
{
    public array $errors = [];

    public function take(array $r, string $field)
    {
        [$v, $err] = $r;
        if ($err !== null && !isset($this->errors[$field])) $this->errors[$field] = $err;
        return $v;
    }

    public function add(string $field, string $msg): void
    {
        if (!isset($this->errors[$field])) $this->errors[$field] = $msg;
    }

    public function ok(): bool { return !$this->errors; }

    public function first(): ?string { return $this->errors ? reset($this->errors) : null; }

    /** One alert listing every problem (escaped). Also keeps the fields for form_errors_js(). */
    public function flash(): void
    {
        if (!$this->errors) return;
        $n = count($this->errors);
        $list = $n === 1 ? e($this->first()) : 'Please fix ' . $n . ' things:<ul class="mb-0 mt-1">' . implode('', array_map(fn($m) => '<li>' . e($m) . '</li>', $this->errors)) . '</ul>';
        flash('<i class="bi bi-exclamation-octagon-fill"></i> ' . $list, 'danger');
        $GLOBALS['FORM_ERRORS'] = $this->errors;
    }
}

/**
 * Marks the boxes of the last failed save red, with the reason under each (Bootstrap .is-invalid + .invalid-feedback).
 * Put it once on the page, after the form. Field names are the form's name="" attributes.
 */
function form_errors_js(): string
{
    $errs = $GLOBALS['FORM_ERRORS'] ?? [];
    if (!$errs) return '';
    return '<script>(function(){var E=' . json_encode($errs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',first=null;'
        . 'Object.keys(E).forEach(function(n){var el=document.querySelector(\'[name="\'+n+\'"]\');if(!el)return;'
        . 'el.classList.add("is-invalid");var f=document.createElement("div");f.className="invalid-feedback d-block js-invalid";f.textContent=E[n];'
        . '(el.closest(".input-group")||el).insertAdjacentElement("afterend",f);first=first||el;'
        . 'el.addEventListener("input",function(){el.classList.remove("is-invalid");f.remove();},{once:true});});'
        . 'if(first){first.focus({preventScroll:true});first.scrollIntoView({block:"center"});}})();</script>';
}
