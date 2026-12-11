<?php
/**
 * Messages to the shop's users (V054, app 1.28+): text, a photo or a file, from the shop's admin (privilege
 * messages.send) or from the software provider (includes/owner_messages.php). They show in the app (Notifications,
 * the bell in the header) and on the website (the bell in the top bar); read on one = read on both.
 * Phones get a notification at once through Firebase (includes/fcm.php); while the app is open it also checks every
 * 30 s (API notes_poll), which is how the admin sees who is online.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/fcm.php';

const APPMSG_FILE_MAX = 8 << 20;           // a file sent with a message (8 MB)
const APPMSG_ONLINE_SECONDS = 120;         // the app asked within 2 minutes = online now
/** Files that may be sent besides photos: PDF, Office, text. */
const APPMSG_FILE_TYPES = ['application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/zip' => 'zip'];

function appmsg_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { q("SELECT id FROM app_messages LIMIT 0"); q("SELECT fcm_token FROM mobile_tokens LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/**
 * A file for a message from bytes: photos become a JPEG (max 1600 px, turned upright), other allowed files are kept
 * as they are. Returns [name, mime, bytes]. Throws RuntimeException with a message for the person.
 */
function appmsg_file_from_bytes(string $bin, string $name): array
{
    if ($bin === '') throw new RuntimeException('The file did not arrive — try again.');
    if (strlen($bin) > APPMSG_FILE_MAX) throw new RuntimeException('The file is too big (up to 8 MB).');
    $tmp = tempnam(sys_get_temp_dir(), 'amsg');
    try {
        file_put_contents($tmp, $bin);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $name = trim(preg_replace('/[^\w.\- ()]+/u', '_', basename($name))) ?: 'file';
        if (str_starts_with($mime, 'image/')) {
            require_once __DIR__ . '/party_files.php';
            $j = party_file_jpeg($tmp);
            return [preg_replace('/\.[^.]+$/', '', $name) . '.jpg', 'image/jpeg', $j['data']];
        }
        if ($mime === 'application/octet-stream' || $mime === 'application/x-empty') $mime = '';
        if ($mime === '' || !isset(APPMSG_FILE_TYPES[$mime])) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $byExt = array_search($ext, APPMSG_FILE_TYPES, true);
            if ($byExt === false) throw new RuntimeException('Send a photo, PDF, Word, Excel or text file.');
            $mime = (string) $byExt;
        }
        return [mb_substr($name, 0, 150), $mime, $bin];
    } finally { @unlink($tmp); }
}

/** A file posted from the website form ($_FILES entry), or null when none was chosen. */
function appmsg_file_from_upload(?array $f): ?array
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('The file did not arrive (it may be too big — up to 8 MB).');
    return appmsg_file_from_bytes((string) file_get_contents($f['tmp_name']), (string) $f['name']);
}

/** A file sent by the app as a data URL ("data:image/jpeg;base64,…"), or null. */
function appmsg_file_from_dataurl(string $data, string $name): ?array
{
    if ($data === '') return null;
    if (!preg_match('#^data:[^;,]*;base64,#', $data, $m)) throw new RuntimeException('The file did not arrive — try again.');
    $bin = base64_decode(substr($data, strlen($m[0])), true);
    if ($bin === false) throw new RuntimeException('The file did not arrive — try again.');
    return appmsg_file_from_bytes($bin, $name);
}

/**
 * The shop's users for sending, with how they use the app: [{id, name, role, has_app, push_on, app_version,
 * ago (seconds since the app last asked, null = never), online}], app users first.
 */
function appmsg_users(): array
{
    $rows = all("SELECT u.id, u.name, u.username, u.role,
                        (SELECT MAX(t.last_used_at) FROM mobile_tokens t WHERE t.user_id = u.id) seen,
                        (SELECT COUNT(*) FROM mobile_tokens t WHERE t.user_id = u.id) apps,
                        (SELECT MAX(t.push_on AND t.fcm_token IS NOT NULL) FROM mobile_tokens t WHERE t.user_id = u.id) push,
                        (SELECT t.app_version FROM mobile_tokens t WHERE t.user_id = u.id ORDER BY t.last_used_at DESC LIMIT 1) ver
                 FROM users u WHERE u.active = 1 ORDER BY apps > 0 DESC, seen DESC, u.name");
    $now = time();
    return array_map(function ($r) use ($now) {
        $ago = $r['seen'] ? max(0, $now - strtotime((string) $r['seen'])) : null;
        return ['id' => (int) $r['id'], 'name' => (string) ($r['name'] ?: $r['username']), 'role' => (string) $r['role'],
                'has_app' => (int) $r['apps'] > 0, 'push_on' => (bool) $r['push'], 'app_version' => $r['ver'] ? (string) $r['ver'] : null,
                'ago' => $ago, 'online' => $ago !== null && $ago <= APPMSG_ONLINE_SECONDS];
    }, $rows);
}

/** "Online now" / "Last seen 5 min ago" / "App not installed". */
function appmsg_presence(array $u): string
{
    if (!$u['has_app']) return 'App not installed';
    if ($u['online']) return 'Online now';
    if ($u['ago'] === null) return 'App signed in';
    $m = intdiv((int) $u['ago'], 60);
    return 'Last seen ' . ($m < 60 ? max(1, $m) . ' min ago' : ($m < 1440 ? intdiv($m, 60) . ' h ago' : intdiv($m, 1440) . ' day' . ($m >= 2880 ? 's' : '') . ' ago'));
}

/**
 * Save a message for $userIds and send the phone notifications. $file = [name, mime, bytes] or null.
 * $from: ['by' => user id or null, 'name' => shown as the sender, 'owner_id' => provider's id or null, 'kind' => message|update].
 * Returns the new message id.
 */
function appmsg_create(string $title, string $body, ?array $file, array $userIds, array $from = []): int
{
    $title = mb_substr(trim($title), 0, 150);
    $body = mb_substr(trim($body), 0, 5000);
    if ($title === '' && $body === '' && !$file) throw new RuntimeException('Write a message or add a photo / file.');
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) throw new RuntimeException('Choose who gets it.');
    $id = (int) insert('app_messages', ['kind' => in_array($from['kind'] ?? '', ['message', 'update', 'stock'], true) ? $from['kind'] : 'message',   // stock: low-stock alert (1.30)
        'title' => $title !== '' ? $title : null, 'body' => $body !== '' ? $body : null,
        'file_name' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'file_size' => $file ? strlen($file[2]) : 0, 'file_data' => $file[2] ?? null,
        'sent_by' => $from['by'] ?? null, 'from_name' => mb_substr((string) ($from['name'] ?? ''), 0, 100) ?: null, 'owner_id' => $from['owner_id'] ?? null]);
    foreach ($userIds as $u) q("INSERT IGNORE INTO app_message_to (message_id, user_id) VALUES (?, ?)", [$id, $u]);
    appmsg_push($id);
    return $id;
}

/** Phone notifications for a message (to every phone of every recipient that has not read it). Returns phones reached. */
function appmsg_push(int $id): int
{
    if (!fcm_ready()) return 0;
    $m = one("SELECT id, kind, title, body, file_name, file_mime, from_name FROM app_messages WHERE id = ?", [$id]);
    if (!$m) return 0;
    $text = trim((string) $m['body']) !== '' ? mb_strimwidth(preg_replace('/\s+/', ' ', (string) $m['body']), 0, 180, '…')
          : ($m['file_mime'] && str_starts_with((string) $m['file_mime'], 'image/') ? '📷 Photo' : ($m['file_name'] ? '📎 ' . $m['file_name'] : ''));
    $title = (string) ($m['title'] ?: ($m['from_name'] ? 'Message from ' . $m['from_name'] : 'New message'));
    $n = 0;
    foreach (all("SELECT t.id tid, t.token_hash, t.fcm_token, t.app_base, mt.user_id FROM app_message_to mt JOIN mobile_tokens t ON t.user_id = mt.user_id
                  WHERE mt.message_id = ? AND mt.read_at IS NULL AND t.fcm_token IS NOT NULL", [$id]) as $r) {
        $res = fcm_send((string) $r['fcm_token'], ['type' => $m['kind'] === 'update' ? 'update' : 'note', 'id' => (string) $id,
            'title' => $title, 'body' => $text, 'open' => $m['kind'] === 'stock' ? '#/stock/low' : '#/notes/' . $id, 'base' => (string) $r['app_base'],
            'image' => appmsg_push_image($m, $r)]);
        if ($res === 'gone') q("UPDATE mobile_tokens SET fcm_token = NULL, push_on = 0 WHERE id = ?", [$r['tid']]);
        if ($res === 'ok') { $n++; q("UPDATE app_message_to SET pushed_at = NOW() WHERE message_id = ? AND user_id = ?", [$id, $r['user_id']]); }
    }
    return $n;
}

/**
 * App 1.28.2: the picture shown in the phone notification — the photo itself (a link signed for that phone, 10 minutes,
 * the same as the app's file links: admin/api/mobile.php a=pdf w=note), the Billora banner for an app update, or ''
 * (then only the app icon shows).
 */
function appmsg_push_image(array $m, array $t): string
{
    $base = rtrim((string) $t['app_base'], '/') . '/';
    if ($base === '/') return '';
    if ($m['file_mime'] && str_starts_with((string) $m['file_mime'], 'image/') && !empty($t['token_hash'])) {
        $exp = time() + 600; $tid = (int) $t['tid'];
        $sig = hash_hmac('sha256', "note:{$m['id']}|$tid|$exp", (string) $t['token_hash']);
        return $base . 'admin/api/mobile.php?' . http_build_query(['a' => 'pdf', 'w' => 'note', 'id' => (int) $m['id'], 'tid' => $tid, 'exp' => $exp, 'sig' => $sig]);
    }
    return $m['kind'] === 'update' ? $base . 'assets/img/og-billora.jpg' : '';
}

/** Messages to $uid, newest first: the list for the app / the website (no file bytes). $deliver: mark them as reached. */
function appmsg_inbox(int $uid, int $limit = 50, int $before = 0, bool $deliver = true): array
{
    $rows = all("SELECT m.id, m.kind, m.title, m.body, m.file_name, m.file_mime, m.file_size, m.from_name, m.sent_by, m.owner_id, m.created_at,
                        mt.read_at, mt.delivered_at, u.name sender
                 FROM app_message_to mt JOIN app_messages m ON m.id = mt.message_id LEFT JOIN users u ON u.id = m.sent_by
                 WHERE mt.user_id = ?" . ($before ? ' AND m.id < ' . (int) $before : '') . " ORDER BY m.id DESC LIMIT " . max(1, min(200, $limit)), [$uid]);
    if ($deliver && $rows) q("UPDATE app_message_to SET delivered_at = NOW() WHERE user_id = ? AND delivered_at IS NULL", [$uid]);
    return array_map('appmsg_row', $rows);
}

/** One message row → what the app / website shows. */
function appmsg_row(array $r): array
{
    return ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'title' => (string) ($r['title'] ?? ''), 'body' => (string) ($r['body'] ?? ''),
        'from' => (string) ($r['from_name'] ?: ($r['sender'] ?? '') ?: ($r['owner_id'] ? 'Billora' : 'Admin')),
        'from_provider' => $r['owner_id'] !== null && $r['sent_by'] === null,
        'file' => $r['file_name'] ? ['name' => (string) $r['file_name'], 'mime' => (string) $r['file_mime'], 'size' => (int) $r['file_size'],
                                     'image' => str_starts_with((string) $r['file_mime'], 'image/')] : null,
        'at' => (string) $r['created_at'], 'read' => !empty($r['read_at'])];
}

/** One message for $uid (a recipient, or its sender), or null. */
function appmsg_get(int $id, int $uid): ?array
{
    $r = one("SELECT m.id, m.kind, m.title, m.body, m.file_name, m.file_mime, m.file_size, m.from_name, m.sent_by, m.owner_id, m.created_at,
                     mt.read_at, u.name sender
              FROM app_messages m LEFT JOIN app_message_to mt ON mt.message_id = m.id AND mt.user_id = ? LEFT JOIN users u ON u.id = m.sent_by
              WHERE m.id = ? AND (mt.user_id IS NOT NULL OR m.sent_by = ?)", [$uid, $id, $uid]);
    return $r ? appmsg_row($r) : null;
}

/** The file of a message, for a recipient or the sender: [name, mime, bytes] or null. */
function appmsg_file(int $id, int $uid): ?array
{
    $r = one("SELECT m.file_name, m.file_mime, m.file_data FROM app_messages m LEFT JOIN app_message_to mt ON mt.message_id = m.id AND mt.user_id = ?
              WHERE m.id = ? AND m.file_name IS NOT NULL AND (mt.user_id IS NOT NULL OR m.sent_by = ?)", [$uid, $id, $uid]);
    return $r ? [(string) $r['file_name'], (string) $r['file_mime'], (string) $r['file_data']] : null;
}

/** Sends the file to the browser (inline for photos / PDF, else as a download). */
function appmsg_file_out(array $f, bool $download = false): never
{
    [$name, $mime, $bin] = $f;
    $inline = !$download && (str_starts_with($mime, 'image/') || $mime === 'application/pdf');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bin));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $name) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=600');
    echo $bin;
    exit;
}

function appmsg_mark_read(int $id, int $uid): void
{
    q("UPDATE app_message_to SET read_at = COALESCE(read_at, NOW()), delivered_at = COALESCE(delivered_at, NOW()) WHERE message_id = ? AND user_id = ?", [$id, $uid]);
}

/** "Mark all as read": every message to $uid not read yet. Returns how many. */
function appmsg_mark_all_read(int $uid): int
{
    if (!appmsg_ready()) return 0;
    return q("UPDATE app_message_to SET read_at = NOW(), delivered_at = COALESCE(delivered_at, NOW()) WHERE user_id = ? AND read_at IS NULL", [$uid])->rowCount();
}

function appmsg_unread(int $uid): int
{
    if (!appmsg_ready()) return 0;
    return (int) scalar("SELECT COUNT(*) FROM app_message_to WHERE user_id = ? AND read_at IS NULL", [$uid]);
}

/** Messages sent from this shop (not the provider's), newest first, with how many reached / read them. */
function appmsg_sent(int $limit = 50): array
{
    return all("SELECT m.id, m.title, m.body, m.file_name, m.file_mime, m.created_at, u.name sender,
                       COUNT(mt.user_id) n, SUM(mt.delivered_at IS NOT NULL) delivered, SUM(mt.read_at IS NOT NULL) seen
                FROM app_messages m JOIN app_message_to mt ON mt.message_id = m.id LEFT JOIN users u ON u.id = m.sent_by
                WHERE m.sent_by IS NOT NULL GROUP BY m.id ORDER BY m.id DESC LIMIT " . max(1, min(200, $limit)));
}

/** Who got message $id: [{name, delivered_at, read_at}]. */
function appmsg_status(int $id): array
{
    return all("SELECT u.id, COALESCE(NULLIF(u.name, ''), u.username) name, mt.pushed_at, mt.delivered_at, mt.read_at
                FROM app_message_to mt JOIN users u ON u.id = mt.user_id WHERE mt.message_id = ? ORDER BY mt.read_at IS NULL, u.name", [$id]);
}

/** The phone tells its push address (and whether notifications are allowed) for its sign-in. */
function appmsg_register_phone(int $tokenId, string $fcm, bool $allowed, string $version, string $base): void
{
    $fcm = mb_substr(trim($fcm), 0, 255);
    if ($fcm !== '') q("UPDATE mobile_tokens SET fcm_token = NULL, push_on = 0 WHERE fcm_token = ? AND id <> ?", [$fcm, $tokenId]);   // same phone signed in again
    q("UPDATE mobile_tokens SET fcm_token = ?, push_on = ?, app_version = ?, app_base = ? WHERE id = ?",
      [$fcm !== '' ? $fcm : null, $allowed && $fcm !== '' ? 1 : 0, mb_substr($version, 0, 20) ?: null,
       preg_match('#^https?://\S+/$#', $base) ? mb_substr($base, 0, 190) : null, $tokenId]);
}
