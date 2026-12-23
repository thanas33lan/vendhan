<?php
/**
 * Where a login is signed in: the browsers (website) and the phones (Billora app).
 *
 * Browsers: each signed-in browser gets a random id in its session ($_SESSION['wsid']). The list of a login is kept in
 * settings key web_sess_<user id> (JSON, the last WEB_SESS_MAX, newest first): id, browser, address, signed in at, last seen.
 * "Sign out" puts the id on web_sess_out_<user id>: that session is refused on its next page (current_user()).
 * The list itself only shows; losing a line (two browsers saving at once) never signs anyone out — the next page adds it again.
 *
 * Phones: the app's sign-ins (mobile_tokens). They are listed only: nothing here signs the app out.
 * No database update needed (the settings table).
 */
require_once __DIR__ . '/db.php';

const WEB_SESS_MAX = 20;        // browsers remembered per login
const WEB_SESS_TOUCH = 300;     // "last seen" is written at most every 5 minutes

function web_sessions(int $uid): array
{
    $l = json_decode((string) setting('web_sess_' . $uid, ''), true);
    if (!is_array($l)) return [];
    $cut = time() - max(1, (int) (defined('SESSION_IDLE_HOURS') ? SESSION_IDLE_HOURS : 8)) * 3600;   // idle that long: signed out anyway
    $reset = (int) setting('pw_reset_at_' . $uid, 0);                                   // signed in before a password reset: gone
    $out = web_sess_revoked($uid);
    return array_values(array_filter($l, fn($s) => is_array($s) && preg_match('/^[a-f0-9]{24}$/', (string) ($s['id'] ?? ''))
        && (int) ($s['seen'] ?? 0) >= $cut && (int) ($s['at'] ?? 0) >= $reset && !in_array($s['id'], $out, true)));
}

function web_sess_save(int $uid, array $list): void
{
    usort($list, fn($a, $b) => (int) $b['seen'] <=> (int) $a['seen']);
    save_setting('web_sess_' . $uid, json_encode(array_slice(array_values($list), 0, WEB_SESS_MAX)));
}

/** Browser ids signed out from the list (the last 50). */
function web_sess_revoked(int $uid): array
{
    $l = json_decode((string) setting('web_sess_out_' . $uid, ''), true);
    return is_array($l) ? $l : [];
}

/**
 * Called on every page of a signed-in browser (current_user()). False: this browser was signed out from the list.
 * Adds the browser to the list (also one signed in before this list existed) and keeps "last seen".
 */
function web_session_touch(int $uid, bool $now = false): bool
{
    if (defined('MOBILE_API') || PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) return true;
    $id = (string) ($_SESSION['wsid'] ?? '');
    if ($id !== '' && in_array($id, web_sess_revoked($uid), true)) return false;
    if ($id === '') { $id = $_SESSION['wsid'] = bin2hex(random_bytes(12)); $now = true; }
    if (!$now && (int) ($_SESSION['wseen'] ?? 0) > time() - WEB_SESS_TOUCH) return true;
    $_SESSION['wseen'] = time();
    try {
        $list = web_sessions($uid); $found = false;
        foreach ($list as &$s) if ($s['id'] === $id) { $s['seen'] = time(); $found = true; }
        unset($s);
        if (!$found) {
            require_once __DIR__ . '/signin_notice.php';   // signin_browser_name()
            $list[] = ['id' => $id, 'b' => mb_substr(signin_browser_name((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 60),
                       'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), 'at' => (int) ($_SESSION['at'] ?? time()), 'seen' => time()];
        }
        web_sess_save($uid, $list);
    } catch (Throwable $e) { error_log('web_session_touch: ' . $e->getMessage()); }   // the list never stops a page
    return true;
}

/** Sign one browser of a login out (its next page goes to the sign-in page). */
function web_session_end(int $uid, string $id): void
{
    $out = web_sess_revoked($uid);
    if (!in_array($id, $out, true)) $out[] = $id;
    save_setting('web_sess_out_' . $uid, json_encode(array_slice($out, -50)));
    web_sess_save($uid, array_filter(web_sessions($uid), fn($s) => $s['id'] !== $id));
}

/** The browser signs out by itself (Sign out): off the list. */
function web_session_forget(int $uid, string $id): void
{
    try { web_sess_save($uid, array_filter(web_sessions($uid), fn($s) => $s['id'] !== $id)); } catch (Throwable $e) { }
}

/** The phones the app is signed in on (newest use first). Empty on a copy without the app tables. */
function app_signins(int $uid): array
{
    try {
        return all("SELECT id, device, created_at, last_used_at, app_version FROM mobile_tokens WHERE user_id = ? ORDER BY COALESCE(last_used_at, created_at) DESC LIMIT 50", [$uid]);
    } catch (PDOException $e) {
        try { return all("SELECT id, device, created_at, last_used_at, NULL app_version FROM mobile_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 50", [$uid]); }
        catch (PDOException $e2) { return []; }
    }
}

/** "5 min ago", "2 h ago", else the date. */
function signin_ago(int $t): string
{
    $d = time() - $t;
    if ($d < 90) return 'just now';
    if ($d < 3600) return round($d / 60) . ' min ago';
    if ($d < 86400) return round($d / 3600) . ' h ago';
    return date('d M Y, h:i A', $t);
}

/**
 * Sign-out buttons of the list (POST action signin_end id=<browser id> / signin_end_all). $own: the person's own list
 * (their own browser is never signed out from here). Returns true when it handled the post.
 */
function signins_handle_post(int $uid, bool $own): bool
{
    $act = (string) post('action');
    if ($act !== 'signin_end' && $act !== 'signin_end_all') return false;
    $mine = $own ? (string) ($_SESSION['wsid'] ?? '') : '';
    if ($act === 'signin_end') {
        $id = (string) post('sid');
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) flash('That sign-in was not found.', 'danger');
        elseif ($id === $mine) flash('This is the browser you are using. Use Sign out in the top bar to leave it.', 'warning');
        else { web_session_end($uid, $id); flash('That browser is signed out. It shows the sign-in page on its next click.'); }
    } else {
        $n = 0;
        foreach (web_sessions($uid) as $s) if ($s['id'] !== $mine) { web_session_end($uid, $s['id']); $n++; }
        flash($n ? $n . ' browser' . ($n > 1 ? 's' : '') . ' signed out' . ($own ? ' (this one stays signed in)' : '') . '. Phones with the app stay signed in.'
                 : 'No other browser was signed in.', $n ? 'success' : 'info');
    }
    return true;
}

/** The card: browsers (with Sign out) and phones (listed only). */
function signins_html(int $uid, bool $own): string
{
    $mine = $own ? (string) ($_SESSION['wsid'] ?? '') : '';
    $web = web_sessions($uid);
    usort($web, fn($a, $b) => ($b['id'] === $mine) <=> ($a['id'] === $mine) ?: (int) $b['seen'] <=> (int) $a['seen']);   // this browser first
    $apps = app_signins($uid);
    $others = count(array_filter($web, fn($s) => $s['id'] !== $mine));
    $form = fn(string $inner, string $act, string $sid = '', string $ask = '') => '<form method="post" class="d-inline m-0"' . ($ask ? ' onsubmit="return confirm(' . e(json_encode($ask)) . ')"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="action" value="' . $act . '">' . ($sid !== '' ? '<input type="hidden" name="sid" value="' . e($sid) . '">' : '') . $inner . '</form>';

    $h = '<div class="d-flex flex-wrap align-items-center gap-2 mb-2"><h6 class="mb-0 me-auto"><i class="bi bi-display"></i> Browsers <span class="text-muted fw-normal">(website)</span></h6>';
    if ($others) $h .= $form('<button class="btn btn-sm btn-outline-danger"><i class="bi bi-box-arrow-right"></i> Sign out ' . ($own ? 'all other browsers' : 'all browsers') . '</button>',
        'signin_end_all', '', $own ? 'Sign out every other browser? The app on phones stays signed in.' : 'Sign this login out of every browser? The app on phones stays signed in.');
    $h .= '</div>';
    if (!$web) {
        $h .= '<p class="text-muted small mb-3">Not signed in on any browser now.</p>';
    } else {
        $h .= '<div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0"><thead><tr><th>Browser</th><th>Address</th><th>Signed in</th><th>Last used</th><th></th></tr></thead><tbody>';
        foreach ($web as $s) {
            $me = $s['id'] === $mine;
            $h .= '<tr><td><i class="bi bi-globe2 text-muted"></i> ' . e($s['b'] ?? 'A browser') . ($me ? ' <span class="badge bg-success-subtle text-success-emphasis">This browser</span>' : '') . '</td>'
                . '<td class="text-muted small">' . e($s['ip'] ?? '') . '</td>'
                . '<td class="small">' . e(date('d M Y, h:i A', (int) $s['at'])) . '</td>'
                . '<td class="small">' . ($me ? 'now' : e(signin_ago((int) $s['seen']))) . '</td>'
                . '<td class="text-end">' . ($me ? '' : $form('<button class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-right"></i> Sign out</button>', 'signin_end', $s['id'])) . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    $h .= '<h6 class="mb-2"><i class="bi bi-phone"></i> Phones <span class="text-muted fw-normal">(Billora app)</span></h6>';
    if (!$apps) {
        $h .= '<p class="text-muted small mb-0">The app is not signed in on any phone.</p>';
    } else {
        require_once __DIR__ . '/signin_notice.php';   // signin_phone_model()
        $h .= '<div class="table-responsive"><table class="table table-sm align-middle mb-1"><thead><tr><th>Phone</th><th>App</th><th>Signed in</th><th>Last used</th></tr></thead><tbody>';
        foreach ($apps as $a) {
            $used = $a['last_used_at'] ? strtotime((string) $a['last_used_at']) : 0;
            $h .= '<tr><td><i class="bi bi-phone text-muted"></i> ' . e(signin_phone_model((string) $a['device'])) . '</td>'
                . '<td class="small">' . ($a['app_version'] ? e('Version ' . $a['app_version']) : '<span class="text-muted">—</span>') . '</td>'
                . '<td class="small">' . e(date('d M Y, h:i A', strtotime((string) $a['created_at']))) . '</td>'
                . '<td class="small">' . ($used ? e(signin_ago($used)) : '<span class="text-muted">—</span>') . '</td></tr>';
        }
        $h .= '</tbody></table></div><p class="small text-muted mb-0"><i class="bi bi-info-circle"></i> Phones are only listed here — signing out browsers never signs the app out.</p>';
    }
    return $h;
}
