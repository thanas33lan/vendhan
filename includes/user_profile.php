<?php
/**
 * V058 (app 1.32): a login's profile + ID card, and the app lock set from the website.
 *  - Profile: date of birth, blood group, phone, address, emergency contact; ID number <CODE>-<year joined>-<user id, 4 digits>
 *    (CODE = the Billora company code, else the shop name's initials), given the first time it is needed and never changed.
 *  - App lock (Settings → Users): required (default on), fingerprint allowed, Reset PIN. The app reads it in session_info.
 * Everything works before the migration: profile_ready() is false, the old screens show, the app keeps its own lock.
 */

const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

function profile_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM users LIKE 'applock_reset_at'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Short code for ID numbers: the company code on a many-company copy, else the shop name's initials (VAS for Vendhan Auto Spares). */
function id_prefix(): string
{
    if (function_exists('multi_company') && multi_company() && function_exists('tenant') && tenant() !== '') return strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', tenant()), 0, 6));
    $words = preg_split('/\s+/', trim(preg_replace('/[^a-z0-9 ]/i', ' ', company_name())));
    $p = '';
    foreach ($words as $w) if ($w !== '') $p .= strtoupper($w[0]);
    if (strlen($p) < 2) $p = strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', company_name()), 0, 3));
    return substr($p ?: 'ID', 0, 5);
}

/** The login's ID number; given (and saved) the first time. '' before the migration. */
function user_id_no(int $uid): string
{
    if (!profile_ready()) return '';
    $u = one("SELECT id, id_no, created_at FROM users WHERE id = ?", [$uid]);
    if (!$u) return '';
    if ($u['id_no']) return (string) $u['id_no'];
    $no = id_prefix() . '-' . date('Y', strtotime((string) $u['created_at'] ?: 'now')) . '-' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT);
    try { q("UPDATE users SET id_no = ? WHERE id = ? AND id_no IS NULL", [$no, $uid]); }
    catch (PDOException $e) { $no .= 'X'; q("UPDATE users SET id_no = ? WHERE id = ? AND id_no IS NULL", [$no, $uid]); }   // the same number already taken (renamed shop): add a mark
    return (string) scalar("SELECT id_no FROM users WHERE id = ?", [$uid]);
}

/** Profile fields of a login (empty strings before the migration). */
function profile_get(int $uid): array
{
    $base = ['dob' => '', 'blood_group' => '', 'phone' => '', 'address' => '', 'emergency_contact' => '', 'id_no' => ''];
    if (!profile_ready()) return $base;
    $r = one("SELECT dob, blood_group, phone, address, emergency_contact FROM users WHERE id = ?", [$uid]) ?: [];
    foreach ($r as $k => $v) $base[$k] = (string) ($v ?? '');
    $base['id_no'] = user_id_no($uid);
    return $base;
}

/** Saves name + profile fields; throws RuntimeException with a clear message. */
function profile_save(int $uid, array $in): void
{
    $name = trim((string) ($in['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 100) throw new RuntimeException('Please type your name (up to 100 letters).');
    if (!profile_ready()) { q("UPDATE users SET name = ? WHERE id = ?", [$name, $uid]); return; }
    $dob = trim((string) ($in['dob'] ?? ''));
    if ($dob !== '') {
        $t = strtotime($dob);
        if (!$t || $t > time() || $t < strtotime('-110 years')) throw new RuntimeException('Date of birth does not look right.');
        $dob = date('Y-m-d', $t);
    }
    $bg = strtoupper(str_replace(' ', '', (string) ($in['blood_group'] ?? '')));
    if ($bg !== '' && !in_array($bg, BLOOD_GROUPS, true)) throw new RuntimeException('Pick a blood group from the list.');
    $phone = preg_replace('/[^0-9+]/', '', (string) ($in['phone'] ?? ''));
    if ($phone !== '' && (strlen($phone) < 8 || strlen($phone) > 15)) throw new RuntimeException('Phone number should have 10 digits.');
    $addr = mb_substr(trim((string) ($in['address'] ?? '')), 0, 255);
    $emg = mb_substr(trim((string) ($in['emergency_contact'] ?? '')), 0, 120);
    // everything checked above — only now anything is written
    q("UPDATE users SET name = ?, dob = ?, blood_group = ?, phone = ?, address = ?, emergency_contact = ? WHERE id = ?",
      [$name, $dob ?: null, $bg ?: null, $phone ?: null, $addr ?: null, $emg ?: null, $uid]);
    user_id_no($uid);
}

/** The app lock rules for a login, as the app gets them: required, fingerprint allowed, reset time (unix seconds). */
function applock_policy(int $uid): array
{
    $p = ['required' => true, 'bio' => true, 'reset' => 0];
    if (!profile_ready()) return $p;
    $r = one("SELECT applock_required, applock_bio, applock_reset_at FROM users WHERE id = ?", [$uid]);
    if (!$r) return $p;
    $p['required'] = $r['applock_required'] === null ? true : (bool) $r['applock_required'];
    $p['bio'] = (bool) $r['applock_bio'];
    $p['reset'] = $r['applock_reset_at'] ? (int) strtotime((string) $r['applock_reset_at']) : 0;
    return $p;
}

function applock_save(int $uid, bool $required, bool $bio): void
{
    if (!profile_ready()) return;
    q("UPDATE users SET applock_required = ?, applock_bio = ? WHERE id = ?", [$required ? 1 : 0, $bio ? 1 : 0, $uid]);
}

/** Reset PIN: phones of this login that set their PIN before now ask for the password again (and a new PIN). */
function applock_reset(int $uid): void
{
    if (!profile_ready()) return;
    q("UPDATE users SET applock_reset_at = NOW() WHERE id = ?", [$uid]);
}
