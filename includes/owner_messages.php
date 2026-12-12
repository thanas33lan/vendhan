<?php
/**
 * The software provider's messages to every shop's users, and app reviews (V054, app 1.28+).
 *
 * Licence server (vendhan.codewemedia.com, the owner): admin/licence/app_messages.php lists every shop that checks in
 * (support_threads: licensed copies, Demo copies, each Billora company) with its app users as each shop last reported
 * them — online / last seen / app not installed — and sends text, a photo or a file to companies, never to a single
 * user (a company's own admin sends to its users, admin/messages). Who in a company sees it:
 *   'admins' — a message to the company: its admin logins only;
 *   'all'    — a main message, and every app update notice: every user of the company.
 * Messages made by themselves — a new app release, a website deploy (tools/release_notice.php) — are DRAFTS: nothing
 * goes out until the owner reads them on App Messages, edits them if needed, and presses Approve & send.
 *
 * Shops never trust the server's call: the server only says "ask me now" (licence_notify.php what=owner); the shop then
 * asks the server itself with its install id + support secret (action owner_sync), the same proof the support chat
 * uses. In that call the shop tells its app users (for the owner's list) and who received / read the provider's
 * messages, and takes the new ones, which it saves as its own messages (includes/app_messages.php) and pushes to phones.
 * A shop also syncs by itself at most once a minute while its app or website is in use.
 *
 * Reviews: the app's "Rate Billora" goes to the licence server (action review), waits there for the owner's approval
 * (admin/licence/reviews.php), and approved ones are shown by testimonials.php on the product website.
 */
require_once __DIR__ . '/licence.php';
require_once __DIR__ . '/app_messages.php';

const OWNER_SYNC_EVERY = 60;   // seconds between a shop's own syncs while it is in use

function owner_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { q("SELECT id FROM owner_messages LIMIT 0"); q("SELECT id FROM app_reviews LIMIT 0"); $ok = true; } catch (PDOException $e) { $ok = false; } }
    return $ok;
}

/* ================================================================ shop side */

/** Ask the provider now (when told to, or once a minute while in use): report users + receipts, take new messages. */
function owner_sync_now(): array
{
    if (licence_is_server() || !appmsg_ready()) return ['ok' => false];
    $u = support_api_url();
    if ($u === '') return ['ok' => false];
    save_setting('owner_sync_at', (string) time());
    $users = array_map(fn($x) => ['id' => $x['id'], 'name' => $x['name'], 'role' => $x['role'], 'has_app' => $x['has_app'] ? 1 : 0,
                                  'push_on' => $x['push_on'] ? 1 : 0, 'ver' => $x['app_version'], 'ago' => $x['ago']], appmsg_users());
    $rec = all("SELECT m.owner_id, mt.user_id, mt.delivered_at, mt.read_at FROM app_message_to mt JOIN app_messages m ON m.id = mt.message_id
                WHERE m.owner_id IS NOT NULL AND m.sent_by IS NULL AND (mt.delivered_at IS NOT NULL OR mt.read_at IS NOT NULL)
                  AND (mt.reported_at IS NULL OR mt.reported_at < GREATEST(COALESCE(mt.delivered_at, '2000-01-01'), COALESCE(mt.read_at, '2000-01-01'))) LIMIT 500");
    $now = time();
    $receipts = array_map(fn($r) => ['m' => (int) $r['owner_id'], 'u' => (int) $r['user_id'],
        'd' => $r['delivered_at'] ? max(0, $now - strtotime((string) $r['delivered_at'])) : null,
        'r' => $r['read_at'] ? max(0, $now - strtotime((string) $r['read_at'])) : null], $rec);
    $r = licence_server_call($u, ['action' => 'owner_sync', 'users' => json_encode($users), 'receipts' => json_encode($receipts)] + support_auth_fields(), 20);
    if (empty($r['ok'])) return ['ok' => false];
    edition_switches_apply($r);   // the owner's per-edition feature switches
    foreach ($rec as $x) q("UPDATE app_message_to mt JOIN app_messages m ON m.id = mt.message_id SET mt.reported_at = NOW() WHERE m.owner_id = ? AND mt.user_id = ?",
                           [$x['owner_id'], $x['user_id']]);
    $got = 0;
    foreach ((array) ($r['messages'] ?? []) as $m) {
        $oid = (int) ($m['id'] ?? 0);
        if (!$oid || scalar("SELECT 1 FROM app_messages WHERE owner_id = ? AND sent_by IS NULL", [$oid])) continue;   // already here
        $ids = owner_recipients($m['to'] ?? null);
        if (!$ids) continue;
        $file = !empty($m['file']) && ($bin = base64_decode((string) $m['file']['data'], true)) !== false
              ? [mb_substr((string) $m['file']['name'], 0, 150), mb_substr((string) $m['file']['mime'], 0, 80), $bin] : null;
        try {
            appmsg_create((string) ($m['title'] ?? ''), (string) ($m['body'] ?? ''), $file, $ids,
                          ['by' => null, 'name' => (string) ($m['from'] ?? 'Billora'), 'owner_id' => $oid, 'kind' => (string) ($m['kind'] ?? 'message')]);
            $got++;
        } catch (RuntimeException $e) { /* empty message: nothing to show */ }
    }
    return ['ok' => true, 'got' => $got];
}

/** Who in this company gets a provider message: 'admins' = the admin logins (everyone when there is none), else everyone. */
function owner_recipients($to): array
{
    $all = array_map('intval', array_column(all("SELECT id FROM users WHERE active = 1"), 'id'));
    if ($to !== 'admins') return $all;
    $admins = array_map('intval', array_column(all("SELECT id FROM users WHERE active = 1 AND role = 'admin'"), 'id'));
    return $admins ?: $all;
}

/** At most once a minute, and only on a shop that has app users or provider messages to report. Never throws. */
function owner_sync_maybe(): void
{
    try {
        if (licence_is_server() || !appmsg_ready() || time() - (int) setting('owner_sync_at', '0') < OWNER_SYNC_EVERY) return;
        if (!scalar("SELECT 1 FROM mobile_tokens LIMIT 1")) { save_setting('owner_sync_at', (string) time()); return; }
        owner_sync_now();
    } catch (Throwable $e) { /* never stop the shop because of this */ }
}

/** The app's review → the provider (or stored here on the licence server). [ok, message] */
function review_send(int $rating, string $comment, string $name, string $city, string $version, ?string $photo = null): array
{
    if ($rating < 1 || $rating > 5) return [false, 'Choose 1 to 5 stars.'];
    $comment = mb_substr(trim($comment), 0, 1000);
    $f = ['rating' => $rating, 'comment' => $comment, 'name' => mb_substr(trim($name), 0, 100), 'city' => mb_substr(trim($city), 0, 80), 'ver' => mb_substr($version, 0, 20)];
    if ($photo !== null) $f['photo'] = $photo;   // V056: the writer's own photo (Settings → Users), shown before the shop's logo
    if (licence_is_server()) { review_store(null, company_name(), $f); return [true, 'Thank you!']; }
    $u = support_api_url();
    if ($u === '') return [false, 'Reviews are not set up on this copy.'];
    $logo = review_own_logo();   // V055: a small copy of this shop's logo goes with the review
    if ($logo !== null) $f['logo'] = base64_encode($logo);
    if (isset($f['photo'])) $f['photo'] = base64_encode($f['photo']);
    $r = licence_server_call($u, ['action' => 'review'] + $f + support_auth_fields(), 15);
    return !empty($r['ok']) ? [true, 'Thank you!'] : [false, (string) ($r['error'] ?? 'Could not send the review. Try again later.')];
}

/* ================================================================ licence server side */

/** action=owner_sync: the shop's users and receipts in, its new messages out. */
function owner_server_sync(array $req): array
{
    if (!owner_ready()) return ['ok' => false, 'error' => 'Not ready on the provider\'s server yet.'];
    $t = support_thread_of($req, true);
    if (!$t) { usleep(300000); return ['ok' => false, 'error' => 'This copy is not known.']; }
    $tid = (int) $t['id'];
    $users = json_decode((string) ($req['users'] ?? '[]'), true);
    if (is_array($users)) {
        $keep = [];
        foreach (array_slice($users, 0, 500) as $u) {
            $uid = (int) ($u['id'] ?? 0);
            if ($uid <= 0) continue;
            $keep[] = $uid;
            $ago = isset($u['ago']) && $u['ago'] !== null ? max(0, (int) $u['ago']) : null;
            q("INSERT INTO owner_app_users (thread_id, user_id, name, role, has_app, push_on, app_version, app_seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE name = VALUES(name), role = VALUES(role), has_app = VALUES(has_app), push_on = VALUES(push_on),
                                       app_version = VALUES(app_version), app_seen_at = VALUES(app_seen_at), updated_at = NOW()",
              [$tid, $uid, mb_substr((string) ($u['name'] ?? ''), 0, 100) ?: 'User ' . $uid, mb_substr((string) ($u['role'] ?? ''), 0, 30) ?: null,
               !empty($u['has_app']) ? 1 : 0, !empty($u['push_on']) ? 1 : 0, mb_substr((string) ($u['ver'] ?? ''), 0, 20) ?: null,
               $ago === null ? null : date('Y-m-d H:i:s', time() - $ago)]);
        }
        q("DELETE FROM owner_app_users WHERE thread_id = ?" . ($keep ? " AND user_id NOT IN (" . implode(',', $keep) . ")" : ''), [$tid]);
        q("UPDATE owner_app_users SET updated_at = NOW() WHERE thread_id = ?", [$tid]);
    }
    foreach (array_slice((array) json_decode((string) ($req['receipts'] ?? '[]'), true), 0, 500) as $r) {
        $mid = (int) ($r['m'] ?? 0); $uid = (int) ($r['u'] ?? 0);
        if (!$mid || !$uid || !scalar("SELECT 1 FROM owner_message_to WHERE message_id = ? AND thread_id = ?", [$mid, $tid])) continue;
        $at = fn($k) => isset($r[$k]) && $r[$k] !== null ? date('Y-m-d H:i:s', time() - max(0, (int) $r[$k])) : null;
        q("INSERT INTO owner_message_status (message_id, thread_id, user_id, delivered_at, read_at) VALUES (?, ?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, VALUES(delivered_at)), read_at = COALESCE(read_at, VALUES(read_at))",
          [$mid, $tid, $uid, $at('d'), $at('r')]);
    }
    $out = [];
    foreach (all("SELECT m.*, mt.user_ids, u.name sender FROM owner_message_to mt JOIN owner_messages m ON m.id = mt.message_id LEFT JOIN users u ON u.id = m.sent_by
                  WHERE mt.thread_id = ? AND mt.fetched_at IS NULL ORDER BY m.id LIMIT 20", [$tid]) as $m) {
        $out[] = ['id' => (int) $m['id'], 'kind' => (string) $m['kind'], 'title' => (string) ($m['title'] ?? ''), 'body' => (string) ($m['body'] ?? ''),
                  'from' => 'Billora', 'to' => $m['user_ids'] !== null ? json_decode((string) $m['user_ids'], true) : null,
                  'file' => $m['file_name'] ? ['name' => $m['file_name'], 'mime' => $m['file_mime'], 'data' => base64_encode((string) $m['file_data'])] : null];
        q("UPDATE owner_message_to SET fetched_at = NOW() WHERE message_id = ? AND thread_id = ?", [$m['id'], $tid]);
    }
    return ['ok' => true, 'messages' => $out, 'features' => edition_switches_out()];
}

/** Every shop that has checked in, with its app users as last reported (the server's own shop first, as thread 0). */
function owner_shops(): array
{
    $local = ['id' => 0, 'company' => company_name() . ' (this site)', 'app_url' => licence_self_url(), 'edition' => 'server', 'reported' => 0,
              'users' => array_map(fn($u) => $u + ['presence' => appmsg_presence($u)], appmsg_users())];
    $out = [$local];
    $now = time();
    // the total sits in a sub-select: the live MySQL refuses "ORDER BY reported IS NULL" on the alias of MAX() (error 1247)
    foreach (all("SELECT * FROM (SELECT t.id, t.company, t.app_url, t.edition, t.last_seen_at, MAX(a.updated_at) reported FROM support_threads t
                  LEFT JOIN owner_app_users a ON a.thread_id = t.id GROUP BY t.id, t.company, t.app_url, t.edition, t.last_seen_at) s
                  ORDER BY s.reported IS NULL, s.reported DESC, s.last_seen_at DESC") as $t) {
        $users = [];
        foreach (all("SELECT * FROM owner_app_users WHERE thread_id = ? ORDER BY has_app DESC, app_seen_at DESC, name", [$t['id']]) as $u) {
            $ago = $u['app_seen_at'] ? max(0, $now - strtotime((string) $u['app_seen_at'])) : null;
            $x = ['id' => (int) $u['user_id'], 'name' => (string) $u['name'], 'role' => (string) $u['role'], 'has_app' => (bool) $u['has_app'],
                  'push_on' => (bool) $u['push_on'], 'app_version' => $u['app_version'], 'ago' => $ago, 'online' => $ago !== null && $ago <= APPMSG_ONLINE_SECONDS + 60];
            $users[] = $x + ['presence' => appmsg_presence($x)];
        }
        $out[] = ['id' => (int) $t['id'], 'company' => (string) ($t['company'] ?: 'Shop #' . $t['id']), 'app_url' => (string) $t['app_url'],
                  'edition' => (string) $t['edition'], 'reported' => $t['reported'] ? max(0, $now - strtotime((string) $t['reported'])) : null, 'users' => $users];
    }
    return $out;
}

/** Ask shops to sync now (they then report their users and fetch new messages). $threadIds empty = all with an address. */
function owner_poke(array $threadIds = []): int
{
    $n = 0;
    $sql = "SELECT id, app_url, install_id FROM support_threads WHERE app_url IS NOT NULL AND app_url <> ''" . ($threadIds ? " AND id IN (" . implode(',', array_map('intval', $threadIds)) . ")" : '');
    foreach (all($sql) as $t) if (licence_notify_copy((string) $t['app_url'], (string) $t['install_id'], 4, ['what' => 'owner']) !== null) $n++;
    return $n;
}

/**
 * Send from the owner to companies. $shopIds: support thread ids (0 = this site). $who: 'admins' (a message to the
 * company — its admins) or 'all' (a main message — every user); an app update notice always goes to every user.
 * Returns [owner message id, shops reached now].
 */
function owner_send(string $title, string $body, ?array $file, array $shopIds, string $who, int $by, string $kind = 'message'): array
{
    $title = mb_substr(trim($title), 0, 150); $body = mb_substr(trim($body), 0, 5000);
    if ($title === '' && $body === '' && !$file) throw new RuntimeException('Write a message or add a photo / file.');
    $kind = $kind === 'update' ? 'update' : 'message';
    $who = $kind === 'update' || $who === 'all' ? 'all' : 'admins';
    $shopIds = array_values(array_unique(array_map('intval', $shopIds)));
    if (!$shopIds) throw new RuntimeException('Choose the companies.');
    $id = (int) insert('owner_messages', ['kind' => $kind, 'title' => $title ?: null, 'body' => $body ?: null, 'audience' => $who, 'status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'),
        'file_name' => $file[0] ?? null, 'file_mime' => $file[1] ?? null, 'file_size' => $file ? strlen($file[2]) : 0, 'file_data' => $file[2] ?? null, 'sent_by' => $by]);
    return [$id, owner_deliver($id, $shopIds, $who)];
}

/** Hand message $id to the companies: queue it for each shop (they fetch it on their next sync, poked now) and save it here for thread 0. */
function owner_deliver(int $id, array $shopIds, string $who): int
{
    $m = one("SELECT title, body, kind, file_name, file_mime, file_data FROM owner_messages WHERE id = ?", [$id]);
    if (!$m) return 0;
    $title = (string) ($m['title'] ?? ''); $body = (string) ($m['body'] ?? ''); $kind = (string) $m['kind'];
    $file = $m['file_name'] ? [(string) $m['file_name'], (string) $m['file_mime'], (string) $m['file_data']] : null;
    $shopIds = array_values(array_unique(array_map('intval', $shopIds)));
    $shops = array_values(array_filter($shopIds, fn($t) => $t > 0));
    foreach ($shops as $tid) {
        q("INSERT IGNORE INTO owner_message_to (message_id, thread_id, user_ids) VALUES (?, ?, ?)", [$id, $tid, $who === 'admins' ? '"admins"' : null]);
    }
    if (in_array(0, $shopIds, true) && ($ids = owner_recipients($who))) {
        appmsg_create($title, $body, $file, $ids, ['by' => null, 'name' => 'Billora', 'owner_id' => $id, 'kind' => $kind]);
    }
    return $shops ? owner_poke($shops) : 0;
}

/* ---------------------------------------------------------------- drafts: made by themselves, sent only after the owner approves */

/** Every company the owner can reach: this site (0) + every shop that has checked in. */
function owner_all_shop_ids(): array
{
    return array_merge([0], array_map('intval', array_column(all("SELECT id FROM support_threads"), 'id')));
}

/** A draft from $source (one per source: a second call for the same release does nothing). Returns its id, or 0 when it was there already. */
function owner_draft_make(string $source, string $title, string $body, string $kind = 'message', string $audience = 'all'): int
{
    if (!owner_ready() || !licence_is_server()) return 0;
    if (scalar("SELECT 1 FROM owner_messages WHERE source = ?", [$source])) return 0;
    return (int) insert('owner_messages', ['kind' => $kind === 'update' ? 'update' : 'message', 'title' => mb_substr(trim($title), 0, 150) ?: null,
        'body' => mb_substr(trim($body), 0, 5000) ?: null, 'status' => 'draft', 'source' => mb_substr($source, 0, 60), 'audience' => $audience === 'admins' ? 'admins' : 'all']);
}

/** A new app on the download place → the draft "Billora x.y.z is ready" with its What's new. */
function owner_release_draft(string $version, string $notes = ''): int
{
    if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) return 0;
    $body = trim($notes) !== '' ? "What's new:\n" . trim($notes) . "\n\n" : '';
    $body .= 'Open the Billora app — it shows the update; tap Update to install it. (Or Settings → Check for update.)';
    return owner_draft_make('release:' . $version, "Billora $version is ready", $body, 'update', 'all');
}

/** A website deploy → a draft notice to every company ($label: e.g. the date or commit, one draft per label). */
function owner_deploy_draft(string $label, string $notes): int
{
    $notes = trim($notes);
    if ($notes === '') return 0;
    return owner_draft_make('deploy:' . mb_substr($label, 0, 50), 'New in Billora', $notes, 'message', 'all');
}

/** Licence server, at most every 30 minutes: a newer app on the download place than the last release draft → a draft. */
function owner_release_check(): int
{
    if (!owner_ready() || !licence_is_server() || time() - (int) setting('owner_release_check_at', '0') < 1800) return 0;
    save_setting('owner_release_check_at', (string) time());
    $url = defined('APP_LATEST_INFO_URL') ? APP_LATEST_INFO_URL : 'https://codewemedia.com/downloads/billora?info=1';
    if (!function_exists('curl_init')) return 0;
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
                           CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $raw = curl_exec($c);
    curl_close($c);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['version'])) return 0;
    return owner_release_draft((string) $j['version'], owner_notes_text($j['notes'] ?? ''));
}

/** What's new from the download place (a list of lines, or text) → text with one "• " line each. */
function owner_notes_text($notes): string
{
    if (!is_array($notes)) return trim((string) $notes);
    return implode("\n", array_map(fn($n) => '• ' . trim((string) $n), array_filter($notes, fn($n) => trim((string) $n) !== '')));
}

/** Drafts waiting for the owner, newest first. */
function owner_drafts(): array
{
    if (!owner_ready()) return [];
    return all("SELECT id, kind, title, body, audience, source, file_name, created_at FROM owner_messages WHERE status = 'draft' ORDER BY id DESC");
}

/** The owner approves a draft (after editing it): it goes out now. Returns shops reached at once. */
function owner_draft_approve(int $id, string $title, string $body, string $kind, array $shopIds, string $who, ?array $file = null): int
{
    $d = one("SELECT id, file_name FROM owner_messages WHERE id = ? AND status = 'draft'", [$id]);
    if (!$d) throw new RuntimeException('This draft was already sent or deleted.');
    $title = mb_substr(trim($title), 0, 150); $body = mb_substr(trim($body), 0, 5000);
    if ($title === '' && $body === '' && !$file && !$d['file_name']) throw new RuntimeException('Write a message or add a photo / file.');
    $shopIds = array_values(array_unique(array_map('intval', $shopIds)));
    if (!$shopIds) throw new RuntimeException('Choose the companies.');
    $kind = $kind === 'update' ? 'update' : 'message';
    $who = $kind === 'update' || $who === 'all' ? 'all' : 'admins';
    $set = ['title' => $title ?: null, 'body' => $body ?: null, 'kind' => $kind, 'audience' => $who];
    if ($file) $set += ['file_name' => $file[0], 'file_mime' => $file[1], 'file_size' => strlen($file[2]), 'file_data' => $file[2]];
    q("UPDATE owner_messages SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($set))) . ", status = 'sent', sent_at = NOW(), sent_by = ? WHERE id = ? AND status = 'draft'",
      [...array_values($set), (int) (current_user()['id'] ?? 0) ?: null, $id]);
    return owner_deliver($id, $shopIds, $who);
}

function owner_draft_delete(int $id): void
{
    q("DELETE FROM owner_messages WHERE id = ? AND status = 'draft'", [$id]);
}

/** Messages the owner sent, newest first, with reach: [{id, title, body, file_name, created_at, shops, users, delivered, seen}]. */
function owner_sent(int $limit = 30): array
{
    $rows = all("SELECT id, kind, title, body, file_name, file_mime, COALESCE(sent_at, created_at) created_at, source FROM owner_messages WHERE status = 'sent' ORDER BY COALESCE(sent_at, created_at) DESC, id DESC LIMIT " . max(1, min(200, $limit)));
    foreach ($rows as &$m) {
        $m['shops'] = (int) scalar("SELECT COUNT(*) FROM owner_message_to WHERE message_id = ?", [$m['id']]);
        $m['fetched'] = (int) scalar("SELECT COUNT(*) FROM owner_message_to WHERE message_id = ? AND fetched_at IS NOT NULL", [$m['id']]);
        $s = one("SELECT COUNT(*) n, SUM(delivered_at IS NOT NULL) d, SUM(read_at IS NOT NULL) r FROM owner_message_status WHERE message_id = ?", [$m['id']]);
        $l = one("SELECT COUNT(*) n, SUM(mt.delivered_at IS NOT NULL) d, SUM(mt.read_at IS NOT NULL) r FROM app_message_to mt JOIN app_messages a ON a.id = mt.message_id
                  WHERE a.owner_id = ? AND a.sent_by IS NULL", [$m['id']]);
        $m['delivered'] = (int) $s['d'] + (int) $l['d'];
        $m['seen'] = (int) $s['r'] + (int) $l['r'];
        $m['local_users'] = (int) $l['n'];
    }
    return $rows;
}

/** Who got owner message $id: [{shop, name, delivered_at, read_at}]. */
function owner_status(int $id): array
{
    $out = [];
    foreach (all("SELECT COALESCE(NULLIF(u.name, ''), u.username) name, mt.delivered_at, mt.read_at FROM app_message_to mt JOIN app_messages a ON a.id = mt.message_id
                  JOIN users u ON u.id = mt.user_id WHERE a.owner_id = ? AND a.sent_by IS NULL ORDER BY u.name", [$id]) as $r) $out[] = ['shop' => company_name()] + $r;
    foreach (all("SELECT t.company shop, mt.fetched_at, mt.user_ids, mt.thread_id FROM owner_message_to mt JOIN support_threads t ON t.id = mt.thread_id WHERE mt.message_id = ?", [$id]) as $t) {
        $st = all("SELECT COALESCE(a.name, CONCAT('User ', s.user_id)) name, s.delivered_at, s.read_at FROM owner_message_status s
                   LEFT JOIN owner_app_users a ON a.thread_id = s.thread_id AND a.user_id = s.user_id WHERE s.message_id = ? AND s.thread_id = ? ORDER BY name", [$id, $t['thread_id']]);
        if (!$st) $out[] = ['shop' => $t['shop'], 'name' => $t['fetched_at'] ? '(reached the shop)' : '(waiting for the shop to come online)', 'delivered_at' => null, 'read_at' => null];
        foreach ($st as $r) $out[] = ['shop' => $t['shop']] + $r;
    }
    return $out;
}

/** action=review from a shop's app. */
function review_server_take(array $req): array
{
    if (!owner_ready()) return ['ok' => false, 'error' => 'Reviews are not ready on the provider\'s server yet.'];
    $t = support_thread_of($req, true);
    if (!$t) { usleep(300000); return ['ok' => false, 'error' => 'This copy is not known.']; }
    if ((int) scalar("SELECT COUNT(*) FROM app_reviews WHERE thread_id = ? AND created_at > NOW() - INTERVAL 1 DAY", [$t['id']]) >= 20)
        return ['ok' => false, 'error' => 'Thank you — enough reviews from this shop today.'];
    $rating = (int) ($req['rating'] ?? 0);
    if ($rating < 1 || $rating > 5) return ['ok' => false, 'error' => 'Choose 1 to 5 stars.'];
    $logo = null;   // the shop's logo, made small again here (only a real picture is kept)
    $raw = isset($req['logo']) && strlen((string) $req['logo']) < 400000 ? base64_decode((string) $req['logo'], true) : false;
    if ($raw !== false && $raw !== '') $logo = review_logo_thumb($raw);
    $photo = null;   // V056: the writer's photo, made small again here
    $raw = isset($req['photo']) && strlen((string) $req['photo']) < 400000 ? base64_decode((string) $req['photo'], true) : false;
    if ($raw !== false && $raw !== '') $photo = review_logo_thumb($raw, 256);
    review_store((int) $t['id'], (string) ($t['company'] ?? ''), ['rating' => $rating, 'comment' => (string) ($req['comment'] ?? ''),
        'name' => (string) ($req['name'] ?? ''), 'city' => (string) ($req['city'] ?? ''), 'ver' => (string) ($req['ver'] ?? ''), 'logo' => $logo, 'photo' => $photo]);
    return ['ok' => true];
}

function review_store(?int $threadId, string $shop, array $f): int
{
    $row = ['thread_id' => $threadId, 'shop' => mb_substr(trim($shop), 0, 150) ?: null,
        'user_name' => mb_substr(trim((string) $f['name']), 0, 100) ?: null, 'city' => mb_substr(trim((string) $f['city']), 0, 80) ?: null,
        'rating' => max(1, min(5, (int) $f['rating'])), 'comment' => mb_substr(trim((string) $f['comment']), 0, 1000) ?: null,
        'app_version' => mb_substr((string) $f['ver'], 0, 20) ?: null];
    if (!empty($f['logo']) && reviews_logo_ready()) $row['shop_logo'] = $f['logo'];
    if (!empty($f['photo']) && reviews_photo_ready()) $row['user_photo'] = $f['photo'];
    return (int) insert('app_reviews', $row);
}

/** V056 applied (app_reviews.user_photo)? */
function reviews_photo_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM app_reviews LIKE 'user_photo'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** V056 applied (users.photo)? Per company on a multi-company copy. */
function users_photo_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { $ok[$k] = (bool) all("SHOW COLUMNS FROM users LIKE 'photo'"); } catch (Throwable $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** A login's photo (small WebP/PNG bytes) or null. */
function user_photo_bytes(int $userId): ?string
{
    if (!users_photo_ready()) return null;
    $b = scalar("SELECT photo FROM users WHERE id = ?", [$userId]);
    return $b ? (string) $b : null;
}

/** The photo as a data: address for the app (lock screen), or null. */
function user_photo_data_url(int $userId): ?string
{
    $b = user_photo_bytes($userId);
    if ($b === null) return null;
    return 'data:' . (str_starts_with($b, "\x89PNG") ? 'image/png' : 'image/webp') . ';base64,' . base64_encode($b);
}

/** V055 applied (app_reviews.shop_logo)? Code runs before the migration too. */
function reviews_logo_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM app_reviews LIKE 'shop_logo'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** A picture (any GD type) → a small copy, longest side $size px, transparency kept: WebP (PNG when WebP is missing). $square: the middle 1:1 part (people's photos). null = not a picture. */
function review_logo_thumb(string $bytes, int $size = 200, bool $square = false): ?string
{
    if (!function_exists('imagecreatefromstring') || strlen($bytes) > 8 * 1048576 || @getimagesizefromstring($bytes) === false) return null;
    $src = @imagecreatefromstring($bytes);
    if (!$src) return null;
    $w = imagesx($src); $h = imagesy($src);
    if ($w < 1 || $h < 1) { imagedestroy($src); return null; }
    $sx = $sy = 0;
    if ($square && $w !== $h) { $m = min($w, $h); $sx = intdiv($w - $m, 2); $sy = intdiv($h - $m, 2); $w = $h = $m; }
    $k = min(1, $size / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefilledrectangle($dst, 0, 0, $nw, $nh, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $nw, $nh, $w, $h);
    imagedestroy($src);
    ob_start();
    $ok = function_exists('imagewebp') ? imagewebp($dst, null, 85) : imagepng($dst, null, 9);
    $out = (string) ob_get_clean();
    imagedestroy($dst);
    return $ok && $out !== '' ? $out : null;
}

/** This site's shop logo as a small copy (for its reviews), or null when no logo is uploaded. */
function review_own_logo(): ?string
{
    $rel = (string) setting('company_logo', '');
    $abs = APP_ROOT . '/' . ltrim($rel, '/');
    if ($rel === '' || !is_file($abs)) return null;
    return review_logo_thumb((string) file_get_contents($abs));
}

/** Approved reviews for the website (newest first). logo: a small copy of the shop's logo served from here
 *  (testimonials.php?logo=<id>, or ?logo=self for this site's own shop), with a version so browsers keep it; null = none.
 *  photo (V056): the writer's own photo (?logo=p<id>) — the websites show it before the logo. */
function reviews_public(int $limit = 30): array
{
    if (!owner_ready()) return [];
    $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'vendhan.codewemedia.com') . BASE_URL . 'testimonials.php?logo=';
    $own = null;
    $rel = (string) setting('company_logo', '');
    if ($rel !== '' && is_file($abs = APP_ROOT . '/' . ltrim($rel, '/'))) $own = $base . 'self&v=' . filemtime($abs);
    $lv = reviews_logo_ready() ? "IF(r.shop_logo IS NULL, NULL, LEFT(MD5(r.shop_logo), 10))" : 'NULL';
    // V056: the writer's photo — kept with the review, or (this site's own shop) the photo its login has now.
    // BINARY: users and app_reviews have different collations on the live MariaDB (error 1267 on a plain '=')
    $pv = reviews_photo_ready() ? "IF(r.user_photo IS NULL, NULL, LEFT(MD5(r.user_photo), 10))" : 'NULL';
    $own_pv = users_photo_ready() ? "(SELECT LEFT(MD5(u.photo), 10) FROM users u WHERE r.thread_id IS NULL AND u.photo IS NOT NULL AND BINARY u.name = BINARY r.user_name ORDER BY u.id LIMIT 1)" : 'NULL';
    $rows = all("SELECT r.id, r.thread_id, r.rating, r.comment, r.user_name, r.shop, r.city, r.created_at, $lv logo_v, COALESCE($pv, $own_pv) photo_v FROM app_reviews r
                 WHERE r.status = 'approved' AND r.comment IS NOT NULL ORDER BY r.decided_at DESC, r.id DESC LIMIT " . max(1, min(100, $limit)));
    return array_map(fn($r) => ['rating' => (int) $r['rating'], 'comment' => (string) $r['comment'], 'name' => (string) ($r['user_name'] ?? ''),
                                'shop' => (string) ($r['shop'] ?? ''), 'city' => (string) ($r['city'] ?? ''), 'date' => substr((string) $r['created_at'], 0, 10),
                                'logo' => $r['logo_v'] ? $base . (int) $r['id'] . '&v=' . $r['logo_v'] : ($r['thread_id'] === null ? $own : null),
                                'photo' => $r['photo_v'] ? $base . 'p' . (int) $r['id'] . '&v=' . $r['photo_v'] : null], $rows);
}

/** testimonials.php?logo=<id|self>: the picture bytes, or null. Only approved reviews' logos are given out. */
function review_logo_bytes(string $which): ?string
{
    if ($which === 'self') return review_own_logo();
    if (preg_match('/^p(\d+)$/', $which, $m)) {   // V056: the writer's photo
        $r = one("SELECT id, thread_id, user_name" . (reviews_photo_ready() ? ', user_photo' : '') . " FROM app_reviews WHERE id = ? AND status = 'approved'", [(int) $m[1]]);
        if (!$r) return null;
        if (!empty($r['user_photo'])) return (string) $r['user_photo'];
        if ($r['thread_id'] === null && users_photo_ready()) {
            $b = scalar("SELECT photo FROM users WHERE photo IS NOT NULL AND name = ? ORDER BY id LIMIT 1", [(string) $r['user_name']]);
            return $b ? (string) $b : null;
        }
        return null;
    }
    if (!ctype_digit($which) || !reviews_logo_ready()) return null;
    $b = scalar("SELECT shop_logo FROM app_reviews WHERE id = ? AND status = 'approved'", [(int) $which]);
    return $b ? (string) $b : null;
}
