<?php
/**
 * Route collection, phase 2 (migration V062): the route user's field work — the app (admin/api/mobile.php, rc_*) and the
 * website (admin/route/my.php) both use these functions, so the rules are the same everywhere.
 *
 *   rv_today($U)                     today's plan: stops with due badges, the open visit, questions still to answer
 *   rv_day_start($U) / rv_day_end    Start Day (makes the day's stops from the route) / End Day (auto check-out, missed stops)
 *   rv_checkin($U, …)                inside the radius only, live selfie; an open visit is checked out automatically
 *   rv_checkout($U, $visitId, …)     no-collection reason when due > 0 and nothing collected; delay reason after the limit
 *   rv_collect($U, …)                cash / UPI / bank / cheque with a proof photo → Awaiting verification (not in the ledger)
 *   rv_quote_save($U, …)             a quotation: items at MRP − the admin's % (never the purchase price), voice, photos
 *
 * $U = the signed-in user's row. Every function checks that the row belongs to $U and the customer is one of theirs.
 * Rows made on the phone carry a client_uuid: sending the same one again returns the saved row (no duplicates).
 * A problem is thrown as RuntimeException (its message is for the user); RouteAsk carries data the app acts on.
 */
require_once __DIR__ . '/route_collection.php';
require_once __DIR__ . '/party_files.php';     // party_file_jpeg(), customer_geo_ready()
require_once __DIR__ . '/sales_docs.php';      // next_sales_doc_no()

const RV_MODES = ['cash' => 'Cash', 'upi' => 'UPI', 'bank' => 'Bank', 'cheque' => 'Cheque'];
const RV_STATUS = ['awaiting' => 'Awaiting verification', 'needs_correction' => 'Needs correction', 'verified' => 'Verified',
                   'rejected' => 'Rejected', 'cancelled' => 'Cancelled'];
const RV_QUOTE_PHOTOS = 5;               // photos of a handwritten list per quotation
const RV_QUOTE_VOICES = 5;               // voice orders per quotation
const RV_VOICE_MAX_BYTES = 6 * 1048576;  // one voice recording (2 min of Opus is well under 1 MB)

/** A question the app has to answer first (check out of another shop, save the location, give the reasons). */
class RouteAsk extends RuntimeException
{
    public function __construct(string $message, public string $ask, public array $data = []) { parent::__construct($message); }
}

/** V062 applied? */
function rv_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { q("SELECT id FROM visits LIMIT 0"); q("SELECT seen_at FROM quotations LIMIT 0"); $ok[$k] = route_ready(); }
        catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/**
 * Now — or, for something done on the phone while offline and uploaded later (V064 queue), the phone's time of it:
 * $GLOBALS['RV_CLIENT_AT'] (set by the app API from client_at; only accepted within the last 3 days and not ahead).
 */
function rv_now(): string
{
    $c = $GLOBALS['RV_CLIENT_AT'] ?? null;
    if (is_string($c) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $c) && ($t = strtotime($c)) && $t <= time() + 120 && $t >= time() - 3 * 86400) return $c;
    return date('Y-m-d H:i:s');
}

/** Straight-line distance in metres (haversine). */
function rv_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}

/** A client UUID from the phone (letters, digits, dashes), or '' when none / not valid. */
function rv_uuid(?string $u): string
{
    $u = trim((string) $u);
    return preg_match('/^[A-Za-z0-9-]{8,40}$/', $u) ? $u : '';
}

/** A new UUID (website rows have none from a phone). */
function rv_new_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40); $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** The user must be a route user, and the tables must be there. */
function rv_need_route_user(array $U): void
{
    if (!rv_ready()) throw new RuntimeException('Route collection needs a database update on the website: run php tools/migrate.php.');
    if (!is_route_user($U)) throw new RuntimeException('Only for route collection logins.');
}

/** One of the user's customers, or an error. */
function rv_customer(array $U, int $customerId): array
{
    $c = $customerId > 0 && party_allowed('customer', $customerId) ? one("SELECT * FROM customers WHERE id = ? AND active = 1", [$customerId]) : null;
    if (!$c) throw new RuntimeException('This customer is not one of yours.');
    return $c;
}

/** Check-in radius of a customer (the route's own value for that customer, else the setting). */
function rv_radius(int $customerId, ?int $routeId): int
{
    $r = $routeId ? scalar("SELECT radius_m FROM route_customers WHERE route_id = ? AND customer_id = ?", [$routeId, $customerId]) : null;
    if ($r === null || $r === false) $r = scalar("SELECT MIN(radius_m) FROM route_customers WHERE customer_id = ? AND radius_m IS NOT NULL", [$customerId]);
    return (int) ($r ?: max(10, (int) route_setting('route_radius_m')));
}

/** Saved location of a customer: [lat, lng] or null. */
function rv_customer_geo(int $customerId): ?array
{
    if (!customer_geo_ready()) return null;
    $g = one("SELECT latitude, longitude FROM customers WHERE id = ?", [$customerId]);
    return $g && $g['latitude'] !== null && $g['longitude'] !== null ? [(float) $g['latitude'], (float) $g['longitude']] : null;
}

/**
 * Due of a customer for the badge: ['due' => ledger balance, 'awaiting' => collected but not verified yet,
 * 'days' => days since the oldest bill still unpaid (bills paid oldest first) or null, 'overdue' => days > the setting].
 */
function rv_due(int $customerId): array
{
    $due = round(customer_balance($customerId), 2);
    $awaiting = (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE customer_id = ? AND status IN ('awaiting','needs_correction')", [$customerId]);
    $days = null;
    if ($due > 0.5) {
        $acc = 0.0; $oldest = null;
        foreach (all("SELECT invoice_date, total FROM invoices WHERE customer_id = ? ORDER BY invoice_date DESC, id DESC LIMIT 1000", [$customerId]) as $b) {
            $acc += (float) $b['total']; $oldest = $b['invoice_date'];
            if ($acc >= $due - 0.5) break;
        }
        if ($oldest) $days = max(0, (int) floor((strtotime(today()) - strtotime($oldest)) / 86400));
    }
    return ['due' => max(0, $due), 'awaiting' => round($awaiting, 2), 'days' => $days,
            'overdue' => $days !== null && $days > (int) route_setting('route_overdue_days')];
}

// ---------------------------------------------------------------------------------------------------- the day

function rv_day(int $userId, string $date): ?array
{
    return one("SELECT * FROM route_days WHERE user_id = ? AND day = ?", [$userId, $date]) ?: null;
}

/** Days before today that were never ended: ended at the Auto End Day time of that day (open visits checked out). */
function rv_close_old_days(int $userId): void
{
    $end = preg_match('/^\d{2}:\d{2}$/', route_setting('route_auto_end')) ? route_setting('route_auto_end') : '21:00';
    // a day left open: yesterday's (or older), or today's after the auto End Day time (V064)
    $todayToo = date('H:i') >= $end;
    foreach (all("SELECT * FROM route_days WHERE user_id = ? AND (day < ? OR (day = ? AND ?)) AND ended_at IS NULL", [$userId, today(), today(), $todayToo ? 1 : 0]) as $d) {
        $at = max($d['started_at'], $d['day'] . ' ' . $end . ':00');
        rv_day_finish($d, true, $at);
    }
}

/** Ends a day: the open visit is checked out (its questions are asked later), stops not visited become missed. */
function rv_day_finish(array $day, bool $auto, string $at, ?float $lat = null, ?float $lng = null): void
{
    foreach (all("SELECT * FROM visits WHERE user_id = ? AND out_at IS NULL", [$day['user_id']]) as $v) rv_visit_close($v, 'day_end', max($v['in_at'], $at));
    q("UPDATE route_stops SET status = 'missed' WHERE day_id = ? AND status = 'planned'", [$day['id']]);
    q("UPDATE route_days SET ended_at = ?, auto_ended = ?, end_lat = ?, end_lng = ? WHERE id = ?", [$at, $auto ? 1 : 0, $lat, $lng, $day['id']]);
}

/** Start Day: today's stops come from the day's route (a one-day change wins over the weekly schedule). */
function rv_day_start(array $U, ?float $lat = null, ?float $lng = null): array
{
    rv_need_route_user($U);
    $uid = (int) $U['id'];
    rv_close_old_days($uid);
    $d = rv_day($uid, today());
    if ($d) {   // already started today (ended by mistake: start again)
        if ($d['ended_at']) q("UPDATE route_days SET ended_at = NULL, auto_ended = 0 WHERE id = ?", [$d['id']]);
        q("UPDATE route_stops SET status = 'planned' WHERE day_id = ? AND status = 'missed'", [$d['id']]);
        return rv_day($uid, today());
    }
    $plan = route_for_date($uid, today());
    if ($plan && $plan['absent']) throw new RuntimeException('You are on leave today (set by the admin).');
    if (!$plan && empty($U['route_any_customer'])) throw new RuntimeException('No route today. Ask the admin to set your weekly schedule.');
    $dayId = insert('route_days', ['user_id' => $uid, 'day' => today(), 'route_id' => $plan['route_id'] ?? null, 'route_name' => $plan['name'] ?? null,
                                   'started_at' => rv_now(), 'start_lat' => $lat, 'start_lng' => $lng]);
    if ($plan) {
        $seq = 0;
        foreach (all("SELECT rc.customer_id FROM route_customers rc JOIN customers c ON c.id = rc.customer_id AND c.active = 1
                      WHERE rc.route_id = ? ORDER BY rc.seq, rc.customer_id", [$plan['route_id']]) as $r) {
            q("INSERT IGNORE INTO route_stops (day_id, customer_id, seq, planned) VALUES (?, ?, ?, 1)", [$dayId, $r['customer_id'], ++$seq]);
        }
    }
    return rv_day($uid, today());
}

/** End Day (manual). */
function rv_day_end(array $U, ?float $lat = null, ?float $lng = null): void
{
    rv_need_route_user($U);
    $d = rv_day((int) $U['id'], today());
    if (!$d) throw new RuntimeException('The day has not been started.');
    if ($d['ended_at']) return;
    rv_day_finish($d, false, rv_now(), $lat, $lng);
}

/** The route user changes the order of today's stops (Optimized route → Confirm). $customerIds in the new order. */
function rv_reorder(array $U, array $customerIds): void
{
    rv_need_route_user($U);
    $d = rv_day((int) $U['id'], today());
    if (!$d || $d['ended_at']) throw new RuntimeException('Start the day first.');
    $seq = 0;
    foreach ($customerIds as $cid) q("UPDATE route_stops SET seq = ? WHERE day_id = ? AND customer_id = ?", [++$seq, $d['id'], (int) $cid]);
}

/** Today for the route user: the plan, each stop with its due, the open visit, questions still to answer. */
function rv_today(array $U): array
{
    rv_need_route_user($U);
    $uid = (int) $U['id'];
    rv_close_old_days($uid);
    $day = rv_day($uid, today());
    $plan = route_for_date($uid, today());
    $geo = customer_geo_ready() ? ', c.latitude lat, c.longitude lng' : ', NULL lat, NULL lng';
    if ($day) {
        $rows = all("SELECT s.id stop_id, s.customer_id, s.seq, s.planned, s.status, c.name, c.phone, c.whatsapp, c.address, c.customer_type $geo
                     FROM route_stops s JOIN customers c ON c.id = s.customer_id WHERE s.day_id = ? ORDER BY s.seq, s.id", [$day['id']]);
    } elseif ($plan && !$plan['absent']) {
        $rows = all("SELECT 0 stop_id, rc.customer_id, rc.seq, 1 planned, 'planned' status, c.name, c.phone, c.whatsapp, c.address, c.customer_type $geo
                     FROM route_customers rc JOIN customers c ON c.id = rc.customer_id AND c.active = 1 WHERE rc.route_id = ? ORDER BY rc.seq", [$plan['route_id']]);
    } else $rows = [];
    $visits = [];
    foreach (all("SELECT id, customer_id, in_at, out_at, minutes FROM visits WHERE user_id = ? AND in_at >= ? ORDER BY id", [$uid, today() . ' 00:00:00']) as $v) {
        $visits[(int) $v['customer_id']] = $v;   // the last visit of the day per customer
    }
    $stops = [];
    foreach ($rows as $r) {
        $cid = (int) $r['customer_id'];
        $v = $visits[$cid] ?? null;
        $stops[] = ['stop_id' => (int) $r['stop_id'], 'customer_id' => $cid, 'seq' => (int) $r['seq'], 'planned' => (bool) $r['planned'],
            'status' => $r['status'], 'name' => $r['name'], 'phone' => (string) ($r['whatsapp'] ?: $r['phone']), 'address' => (string) $r['address'],
            'type' => $r['customer_type'], 'lat' => $r['lat'] !== null ? (float) $r['lat'] : null, 'lng' => $r['lng'] !== null ? (float) $r['lng'] : null,
            'due' => rv_due($cid), 'radius_m' => rv_radius($cid, $day ? ((int) $day['route_id'] ?: null) : ($plan['route_id'] ?? null)),
            'visit' => $v ? ['id' => (int) $v['id'], 'in_at' => $v['in_at'], 'out_at' => $v['out_at'], 'minutes' => $v['minutes'] !== null ? (int) $v['minutes'] : null] : null];
    }
    $collected = (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE user_id = ? AND collected_at >= ? AND status <> 'cancelled'",
                                [$uid, today() . ' 00:00:00']);
    $open = rv_open_visit($uid);
    return [
        'date' => today(),
        'day' => $day ? ['started_at' => $day['started_at'], 'ended_at' => $day['ended_at'], 'route' => $day['route_name']] : null,
        'plan' => $plan ? ['route' => $plan['name'], 'absent' => $plan['absent'], 'note' => $plan['note'], 'source' => $plan['source']] : null,
        'stops' => $stops,
        'summary' => ['stops' => count(array_filter($stops, fn($s) => $s['planned'])), 'visited' => count(array_filter($stops, fn($s) => $s['status'] === 'visited' || $s['status'] === 'checked_in')),
                      'collected' => round($collected, 2)],
        'open' => $open ? rv_visit_info($open) : null,
        'ask' => rv_questions($uid),
        'any_customer' => !empty($U['route_any_customer']),
        'settings' => ['radius_m' => (int) route_setting('route_radius_m'), 'delay_min' => (int) route_setting('route_delay_min'),
                       'voice_max_s' => (int) route_setting('route_voice_max_s'), 'overdue_days' => (int) route_setting('route_overdue_days')],
    ];
}

// ---------------------------------------------------------------------------------------------------- visits

function rv_open_visit(int $userId): ?array
{
    return one("SELECT * FROM visits WHERE user_id = ? AND out_at IS NULL ORDER BY id DESC LIMIT 1", [$userId]) ?: null;
}

/** One of the user's visits, or an error. */
function rv_visit(array $U, int $visitId): array
{
    $v = $visitId > 0 ? one("SELECT * FROM visits WHERE id = ? AND user_id = ?", [$visitId, (int) $U['id']]) : null;
    if (!$v) throw new RuntimeException('Visit not found.');
    return $v;
}

/** Minutes spent so far (open) or in all (closed). */
function rv_visit_minutes(array $v): int
{
    if ($v['minutes'] !== null && $v['out_at'] !== null) return (int) $v['minutes'];
    return max(0, (int) floor((strtotime($v['out_at'] ?? rv_now()) - strtotime($v['in_at'])) / 60));
}

/** Which reasons a check-out needs: no collection (due > 0 and nothing collected in the visit), delay (over the limit). */
function rv_visit_needs(array $v): array
{
    $collected = (int) scalar("SELECT COUNT(*) FROM route_collections WHERE visit_id = ? AND status <> 'cancelled'", [$v['id']]);
    return ['nocollect' => $collected === 0 && customer_balance((int) $v['customer_id']) > 0.5,
            'delay' => rv_visit_minutes($v) > max(1, (int) route_setting('route_delay_min'))];
}

/** Visit for the app / website: customer, times, what was done there. */
function rv_visit_info(array $v): array
{
    $c = one("SELECT name, phone, whatsapp FROM customers WHERE id = ?", [$v['customer_id']]);
    $cols = all("SELECT id, mode, amount, status FROM route_collections WHERE visit_id = ? AND status <> 'cancelled' ORDER BY id", [$v['id']]);
    return ['id' => (int) $v['id'], 'customer_id' => (int) $v['customer_id'], 'customer' => (string) ($c['name'] ?? ''),
            'phone' => (string) (($c['whatsapp'] ?? '') ?: ($c['phone'] ?? '')),
            'in_at' => $v['in_at'], 'out_at' => $v['out_at'], 'minutes' => rv_visit_minutes($v), 'distance_m' => $v['in_distance_m'] !== null ? (int) $v['in_distance_m'] : null,
            'due' => rv_due((int) $v['customer_id']), 'needs' => $v['out_at'] === null ? rv_visit_needs($v) : null,
            'collections' => array_map(fn($c) => ['id' => (int) $c['id'], 'mode' => $c['mode'], 'amount' => round((float) $c['amount'], 2), 'status' => $c['status']], $cols),
            'quotes' => (int) scalar("SELECT COUNT(*) FROM quotations WHERE visit_id = ?", [$v['id']])];
}

/** Closes a visit without asking (auto / End Day): the reasons it needs are asked when the app opens next. */
function rv_visit_close(array $v, string $mode, ?string $at = null, ?float $lat = null, ?float $lng = null): void
{
    $at = $at ?? rv_now();
    $v['out_at'] = $at; $v['minutes'] = null;
    $min = rv_visit_minutes($v);
    $v['minutes'] = $min;
    $needs = rv_visit_needs($v);
    $done = (!$needs['nocollect'] || $v['nocollect_reason_id']) && (!$needs['delay'] || $v['delay_reason_id']);
    q("UPDATE visits SET out_at = ?, out_lat = ?, out_lng = ?, out_mode = ?, minutes = ?, reasons_done = ? WHERE id = ? AND out_at IS NULL",
      [$at, $lat, $lng, $mode, $min, $done ? 1 : 0, $v['id']]);
    if ($v['stop_id']) q("UPDATE route_stops SET status = 'visited' WHERE id = ?", [$v['stop_id']]);
}

/** Closed visits whose reasons are still missing (an automatic check-out): asked before the next check-in. */
function rv_questions(int $userId): array
{
    $out = [];
    foreach (all("SELECT * FROM visits WHERE user_id = ? AND out_at IS NOT NULL AND reasons_done = 0 ORDER BY id", [$userId]) as $v) {
        $needs = ['nocollect' => !$v['nocollect_reason_id'] && (int) scalar("SELECT COUNT(*) FROM route_collections WHERE visit_id = ? AND status <> 'cancelled'", [$v['id']]) === 0
                                 && customer_balance((int) $v['customer_id']) > 0.5,
                  'delay' => !$v['delay_reason_id'] && (int) $v['minutes'] > max(1, (int) route_setting('route_delay_min'))];
        if (!$needs['nocollect'] && !$needs['delay']) { q("UPDATE visits SET reasons_done = 1 WHERE id = ?", [$v['id']]); continue; }
        $out[] = ['visit_id' => (int) $v['id'], 'customer' => (string) scalar("SELECT name FROM customers WHERE id = ?", [$v['customer_id']]),
                  'in_at' => $v['in_at'], 'out_at' => $v['out_at'], 'minutes' => (int) $v['minutes'], 'mode' => $v['out_mode'], 'needs' => $needs];
    }
    return $out;
}

/** The reasons of a type (active, in order) — for the reason sheets. */
function rv_reasons(?string $type = null): array
{
    $rows = all("SELECT id, type, label, asks_date FROM route_reasons WHERE active = 1" . ($type ? " AND type = ?" : '') . " ORDER BY type, sort, id", $type ? [$type] : []);
    return array_map(fn($r) => ['id' => (int) $r['id'], 'type' => $r['type'], 'label' => $r['label'], 'asks_date' => (bool) $r['asks_date'],
                                'other' => strcasecmp(trim($r['label']), 'Other') === 0], $rows);
}

/** A reason picked for a question: [id, note, promise date] after the checks. */
function rv_reason_pick(string $type, $reasonId, $note, $promise = null): array
{
    $r = (int) $reasonId > 0 ? one("SELECT * FROM route_reasons WHERE id = ? AND type = ? AND active = 1", [(int) $reasonId, $type]) : null;
    $what = $type === 'delay' ? 'why the visit took long' : 'why nothing was collected';
    if (!$r) throw new RouteAsk('Choose ' . $what . '.', 'reason', ['type' => $type]);
    $note = mb_substr(trim((string) $note), 0, 255);
    if (strcasecmp(trim($r['label']), 'Other') === 0 && $note === '') throw new RouteAsk('Write a note for "Other".', 'reason', ['type' => $type]);
    $date = null;
    if ($r['asks_date']) {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $promise) ? (string) $promise : '';
        if ($date === '' || $date < today()) throw new RouteAsk('Pick the date the customer promised to pay (today or later).', 'reason', ['type' => $type]);
    }
    return [(int) $r['id'], $note !== '' ? $note : null, $date];
}

/** Save the location of a customer who has none (the first visit). After that only the admin changes it. */
function rv_save_location(array $U, int $customerId, float $lat, float $lng): void
{
    rv_need_route_user($U);
    rv_customer($U, $customerId);
    if (!customer_geo_ready()) throw new RuntimeException('Customer locations need a database update on the website.');
    if (abs($lat) < 0.0001 && abs($lng) < 0.0001 || abs($lat) > 90 || abs($lng) > 180) throw new RuntimeException('The location is not valid — is GPS on?');
    if (rv_customer_geo($customerId)) throw new RuntimeException('This customer already has a location. Only the admin can change it.');
    q("UPDATE customers SET latitude = ?, longitude = ? WHERE id = ? AND latitude IS NULL", [round($lat, 7), round($lng, 7), $customerId]);
}

/** A picture (data URL from the app) saved as a resized JPEG in route_files. Returns its id. */
function rv_file_from_data(string $kind, string $dataUrl, int $userId): int
{
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $m)) throw new RuntimeException('The photo did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'rvf');
    try { file_put_contents($tmp, $bin); return rv_file_from_tmp($kind, $tmp, $userId); }
    finally { @unlink($tmp); }
}

/** A picture file (upload / temp file) saved as a resized JPEG in route_files. Returns its id. */
function rv_file_from_tmp(string $kind, string $tmp, int $userId): int
{
    $j = party_file_jpeg($tmp);
    return insert('route_files', ['kind' => $kind, 'user_id' => $userId ?: null, 'width' => $j['width'], 'height' => $j['height'],
                                  'bytes' => strlen($j['data']), 'data' => $j['data']]);
}

/**
 * Check in at a customer: Start Day first, inside the radius, live selfie. An open visit (another shop) is checked out
 * automatically first; reasons still missing from earlier visits must be given before the next check-in (RouteAsk 'reasons').
 */
function rv_checkin(array $U, int $customerId, ?float $lat, ?float $lng, ?float $accuracy, string $selfieDataUrl, string $uuid): array
{
    rv_need_route_user($U);
    $uid = (int) $U['id'];
    $uuid = rv_uuid($uuid);
    if ($uuid === '') throw new RuntimeException('The app did not send the visit number — update the app.');
    if ($same = one("SELECT * FROM visits WHERE client_uuid = ?", [$uuid])) {
        if ((int) $same['user_id'] !== $uid) throw new RuntimeException('Visit not found.');
        return rv_visit_info($same);
    }
    rv_customer($U, $customerId);
    $day = rv_day($uid, today());
    if (!$day || $day['ended_at']) throw new RuntimeException('Start your day first (Today → Start Day).');
    $stop = one("SELECT * FROM route_stops WHERE day_id = ? AND customer_id = ?", [$day['id'], $customerId]);
    if (!$stop && empty($U['route_any_customer'])) throw new RuntimeException('This customer is not in today\'s plan.');
    if ($lat === null || $lng === null) throw new RuntimeException('Your location is needed to check in — turn on GPS.');
    $geo = rv_customer_geo($customerId);
    if (!$geo) throw new RouteAsk('This customer has no saved location yet. Save your current location as the shop\'s location first.', 'location');
    $dist = rv_distance_m($lat, $lng, $geo[0], $geo[1]);
    $radius = rv_radius($customerId, $day['route_id'] ? (int) $day['route_id'] : null);
    if ($dist > $radius) throw new RouteAsk('You are about ' . rv_metres($dist) . ' away from the shop. Check in within ' . $radius . ' m of it.', 'far',
                                           ['distance_m' => (int) round($dist), 'radius_m' => $radius]);
    if ($selfieDataUrl === '') throw new RuntimeException('Take the selfie with the customer to check in.');
    if ($open = rv_open_visit($uid)) {
        if ((int) $open['customer_id'] === $customerId) return rv_visit_info($open);   // already here
        rv_visit_close($open, 'auto');
    }
    if ($ask = rv_questions($uid)) throw new RouteAsk('Answer the questions about your last visit first.', 'reasons', ['ask' => $ask]);
    $selfie = rv_file_from_data('selfie', $selfieDataUrl, $uid);
    if (!$stop) {
        $seq = (int) scalar("SELECT COALESCE(MAX(seq), 0) + 1 FROM route_stops WHERE day_id = ?", [$day['id']]);
        insert('route_stops', ['day_id' => $day['id'], 'customer_id' => $customerId, 'seq' => $seq, 'planned' => 0, 'status' => 'planned']);
        $stop = one("SELECT * FROM route_stops WHERE day_id = ? AND customer_id = ?", [$day['id'], $customerId]);
    }
    $id = insert('visits', ['client_uuid' => $uuid, 'user_id' => $uid, 'customer_id' => $customerId, 'day_id' => $day['id'], 'stop_id' => $stop['id'],
        'in_at' => rv_now(), 'in_lat' => round($lat, 7), 'in_lng' => round($lng, 7), 'in_accuracy_m' => $accuracy !== null ? (int) round($accuracy) : null,
        'in_distance_m' => (int) round($dist), 'selfie_id' => $selfie]);
    q("UPDATE route_stops SET status = 'checked_in' WHERE id = ?", [$stop['id']]);
    return rv_visit_info(one("SELECT * FROM visits WHERE id = ?", [$id]));
}

function rv_metres(float $m): string { return $m >= 1000 ? round($m / 1000, 1) . ' km' : (int) round($m) . ' m'; }

/**
 * Check out (manual), or answer the questions of a visit closed automatically. $in: nocollect_reason, nocollect_note,
 * promise_date, delay_reason, delay_note, lat, lng. Without a needed reason: RouteAsk 'reason' (the app opens the sheet).
 */
function rv_checkout(array $U, int $visitId, array $in): array
{
    rv_need_route_user($U);
    $v = rv_visit($U, $visitId);
    $open = $v['out_at'] === null;
    if (!$open && $v['reasons_done']) return rv_visit_info($v);
    $needs = rv_visit_needs($v);
    if (!$open) $needs['delay'] = (int) $v['minutes'] > max(1, (int) route_setting('route_delay_min'));
    $set = [];
    if ($needs['nocollect'] && !$v['nocollect_reason_id']) {
        [$set['nocollect_reason_id'], $set['nocollect_note'], $set['promise_date']] = rv_reason_pick('nocollect', $in['nocollect_reason'] ?? 0, $in['nocollect_note'] ?? '', $in['promise_date'] ?? null);
    }
    if ($needs['delay'] && !$v['delay_reason_id']) {
        [$set['delay_reason_id'], $set['delay_note']] = rv_reason_pick('delay', $in['delay_reason'] ?? 0, $in['delay_note'] ?? '');
    }
    if ($set) update('visits', $set, 'id = :id', ['id' => $v['id']]);
    if ($open) {
        $lat = isset($in['lat']) && $in['lat'] !== '' ? (float) $in['lat'] : null;
        $lng = isset($in['lng']) && $in['lng'] !== '' ? (float) $in['lng'] : null;
        rv_visit_close(one("SELECT * FROM visits WHERE id = ?", [$v['id']]), 'manual', null, $lat, $lng);
    }
    q("UPDATE visits SET reasons_done = 1 WHERE id = ?", [$v['id']]);
    return rv_visit_info(one("SELECT * FROM visits WHERE id = ?", [$v['id']]));
}

// ---------------------------------------------------------------------------------------------------- collections

/** One of the user's collections, or an error. */
function rv_collection(array $U, int $id): array
{
    $c = $id > 0 ? one("SELECT * FROM route_collections WHERE id = ? AND user_id = ?", [$id, (int) $U['id']]) : null;
    if (!$c) throw new RuntimeException('Collection not found.');
    return $c;
}

/** May the route user still change it? Only while awaiting verification or sent back for correction. */
function rv_collection_editable(array $c): bool
{
    return in_array($c['status'], ['awaiting', 'needs_correction'], true);
}

/**
 * Save a collection (new, or an edit while not verified). $d: client_uuid, customer_id, visit_id, mode, amount, ref_no,
 * cheque_no, cheque_date, cheque_bank, note. $proof / $ack: ['data' => dataUrl] (app) or ['tmp' => file] (website) or null.
 * A new collection needs its proof; an edit keeps the old proof unless a new one comes.
 */
function rv_collect(array $U, array $d, ?array $proof, ?array $ack = null, int $id = 0): array
{
    rv_need_route_user($U);
    $uid = (int) $U['id'];
    $old = $id ? rv_collection($U, $id) : null;
    if ($old && !rv_collection_editable($old)) throw new RuntimeException('This collection is ' . strtolower(RV_STATUS[$old['status']]) . ' — only the admin can change it now.');
    if (!$old) {
        $uuid = rv_uuid($d['client_uuid'] ?? '') ?: rv_new_uuid();
        if ($same = one("SELECT * FROM route_collections WHERE client_uuid = ?", [$uuid])) {
            if ((int) $same['user_id'] !== $uid) throw new RuntimeException('Collection not found.');
            return rv_collection_row($same);
        }
    }
    $cid = $old ? (int) $old['customer_id'] : (int) ($d['customer_id'] ?? 0);
    rv_customer($U, $cid);
    $mode = (string) ($d['mode'] ?? '');
    if (!isset(RV_MODES[$mode])) throw new RuntimeException('Choose how the money was paid: Cash, UPI, Bank or Cheque.');
    $amount = round((float) ($d['amount'] ?? 0), 2);
    if ($amount <= 0) throw new RuntimeException('Enter the amount received.');
    if ($amount > 10000000) throw new RuntimeException('The amount is too big.');
    $row = ['mode' => $mode, 'amount' => $amount, 'ref_no' => null, 'cheque_no' => null, 'cheque_date' => null, 'cheque_bank' => null,
            'note' => mb_substr(trim((string) ($d['note'] ?? '')), 0, 255) ?: null];
    if ($mode === 'upi' || $mode === 'bank') {
        $row['ref_no'] = mb_substr(trim((string) ($d['ref_no'] ?? '')), 0, 60);
        if ($row['ref_no'] === '') throw new RuntimeException('Enter the ' . ($mode === 'upi' ? 'UPI' : 'bank') . ' reference number.');
    }
    if ($mode === 'cheque') {
        $row['cheque_no'] = mb_substr(trim((string) ($d['cheque_no'] ?? '')), 0, 30);
        $row['cheque_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['cheque_date'] ?? '')) ? $d['cheque_date'] : null;
        $row['cheque_bank'] = mb_substr(trim((string) ($d['cheque_bank'] ?? '')), 0, 80);
        if ($row['cheque_no'] === '' || !$row['cheque_date'] || $row['cheque_bank'] === '') throw new RuntimeException('Enter the cheque number, date and bank.');
    }
    $visitId = null;
    if (!$old && !empty($d['visit_id'])) {
        $v = rv_visit($U, (int) $d['visit_id']);
        if ((int) $v['customer_id'] !== $cid) throw new RuntimeException('This visit is at another customer.');
        $visitId = (int) $v['id'];
    }
    $save = function (?array $f, string $kind) use ($uid): ?int {
        if (!$f) return null;
        if (!empty($f['data'])) return rv_file_from_data($kind, (string) $f['data'], $uid);
        if (!empty($f['tmp'])) return rv_file_from_tmp($kind, (string) $f['tmp'], $uid);
        return null;
    };
    $proofId = $save($proof, 'proof');
    if (!$old && !$proofId) throw new RuntimeException(['cash' => 'Take a photo of the cash.', 'upi' => 'Add the UPI screenshot.', 'bank' => 'Add the bank transfer screenshot.',
                                                         'cheque' => 'Take a photo of the cheque.'][$mode]);
    $ackId = $save($ack, 'ack');
    if ($old) {
        if ($proofId) { $row['proof_id'] = $proofId; q("DELETE FROM route_files WHERE id = ?", [$old['proof_id']]); }
        if ($ackId) { $row['ack_id'] = $ackId; if ($old['ack_id']) q("DELETE FROM route_files WHERE id = ?", [$old['ack_id']]); }
        if ($old['status'] === 'needs_correction') $row['status'] = 'awaiting';   // fixed and sent again
        update('route_collections', $row, 'id = :id', ['id' => $old['id']]);
        return rv_collection_row(one("SELECT * FROM route_collections WHERE id = ?", [$old['id']]));
    }
    $id = insert('route_collections', $row + ['client_uuid' => $uuid, 'user_id' => $uid, 'customer_id' => $cid, 'visit_id' => $visitId,
                                              'proof_id' => $proofId, 'ack_id' => $ackId, 'collected_at' => rv_now()]);
    return rv_collection_row(one("SELECT * FROM route_collections WHERE id = ?", [$id]));
}

/** Add / replace the photo of a handwritten acknowledgement (until verified). */
function rv_collect_ack(array $U, int $id, array $file): array
{
    $c = rv_collection($U, $id);
    if (!rv_collection_editable($c)) throw new RuntimeException('This collection is ' . strtolower(RV_STATUS[$c['status']]) . ' — only the admin can change it now.');
    return rv_collect($U, ['mode' => $c['mode'], 'amount' => $c['amount'], 'ref_no' => $c['ref_no'], 'cheque_no' => $c['cheque_no'],
                           'cheque_date' => $c['cheque_date'], 'cheque_bank' => $c['cheque_bank'], 'note' => $c['note']], null, $file, $id);
}

/** A collection for the app / website (no picture data). */
function rv_collection_row(array $c): array
{
    return ['id' => (int) $c['id'], 'uuid' => $c['client_uuid'], 'customer_id' => (int) $c['customer_id'],
            'customer' => (string) scalar("SELECT name FROM customers WHERE id = ?", [$c['customer_id']]),
            'visit_id' => $c['visit_id'] !== null ? (int) $c['visit_id'] : null, 'mode' => $c['mode'], 'mode_label' => RV_MODES[$c['mode']],
            'amount' => round((float) $c['amount'], 2), 'ref_no' => $c['ref_no'], 'cheque_no' => $c['cheque_no'], 'cheque_date' => $c['cheque_date'],
            'cheque_bank' => $c['cheque_bank'], 'note' => $c['note'], 'status' => $c['status'], 'status_label' => RV_STATUS[$c['status']],
            'editable' => rv_collection_editable($c), 'proof' => (bool) $c['proof_id'], 'ack' => (bool) $c['ack_id'],
            'reject_reason' => $c['reject_reason_id'] && $c['status'] === 'needs_correction' ? (string) scalar("SELECT label FROM route_reasons WHERE id = ?", [$c['reject_reason_id']]) : null,
            'reject_note' => $c['reject_note'], 'collected_at' => $c['collected_at']];
}

/** The user's own collections in a period (dates inclusive), newest first. */
function rv_collections(array $U, string $from, string $to, ?int $customerId = null): array
{
    rv_need_route_user($U);
    $p = [(int) $U['id'], $from . ' 00:00:00', $to . ' 23:59:59'];
    if ($customerId) $p[] = $customerId;
    return array_map('rv_collection_row', all("SELECT * FROM route_collections WHERE user_id = ? AND collected_at BETWEEN ? AND ?"
        . ($customerId ? " AND customer_id = ?" : '') . " ORDER BY collected_at DESC, id DESC LIMIT 500", $p));
}

/** A picture of a collection (proof / ack) as JPEG bytes, for its owner or anyone who may verify. */
function rv_collection_picture(array $U, int $id, string $which): ?string
{
    $c = one("SELECT * FROM route_collections WHERE id = ?", [$id]);
    if (!$c) return null;
    if ((int) $c['user_id'] !== (int) $U['id'] && is_route_user($U)) return null;   // another route user's
    $fid = $which === 'ack' ? $c['ack_id'] : $c['proof_id'];
    return $fid ? ((string) scalar("SELECT data FROM route_files WHERE id = ?", [$fid]) ?: null) : null;
}

/** Acknowledgement to share on WhatsApp: "Received ₹x by Cash on date, subject to verification". */
function rv_ack(array $U, int $id): array
{
    $c = rv_collection($U, $id);
    $cust = one("SELECT name, phone, whatsapp FROM customers WHERE id = ?", [$c['customer_id']]);
    $phone = preg_replace('/\D+/', '', (string) (($cust['whatsapp'] ?? '') ?: ($cust['phone'] ?? '')));
    if (strlen($phone) === 10) $phone = '91' . $phone;
    $when = date('d-M-Y h:i a', strtotime($c['collected_at']));
    $how = RV_MODES[$c['mode']] . ($c['ref_no'] ? ' (Ref ' . $c['ref_no'] . ')' : '') . ($c['cheque_no'] ? ' (Cheque ' . $c['cheque_no'] . ', ' . $c['cheque_bank'] . ')' : '');
    $text = implode("\n", ['Dear ' . ($cust['name'] ?? 'Customer') . ',',
        'Received Rs. ' . money((float) $c['amount']) . ' by ' . $how . ' on ' . $when . ', subject to verification.',
        'Collected by ' . $U['name'] . ' for ' . company_name() . '.',
        'The official receipt follows once the office verifies it. Thank you!']);
    return ['text' => $text, 'phone' => strlen($phone) >= 11 ? $phone : '', 'customer' => (string) ($cust['name'] ?? ''), 'amount' => round((float) $c['amount'], 2),
            'mode' => RV_MODES[$c['mode']], 'ref' => $c['ref_no'] ?: $c['cheque_no'], 'when' => $when, 'by' => $U['name'], 'shop' => company_name(),
            'no' => 'RC-' . $c['id']];
}

// ---------------------------------------------------------------------------------------------------- quotations

/** Price of a product for a customer: MRP (incl. GST) − the admin's % → rate. Never the purchase price. */
function rv_item_price(int $customerId, array $item): array
{
    $mrp = (float) $item['mrp'];
    $rule = $mrp > 0 ? route_discount_rule($customerId, (int) $item['id']) : ['pct' => 0.0, 'from' => 'none'];
    if ($mrp <= 0) $mrp = round((float) $item['sale_price'] * (1 + (float) $item['gst_rate'] / 100), 2);   // no MRP: the selling price incl. GST
    $pct = max(0, min(100, (float) $rule['pct']));
    return ['mrp' => round($mrp, 2), 'pct' => round($pct, 2), 'from' => $rule['from'], 'rate' => route_discount_rate($mrp, $pct)];
}

/** Products for a quotation (name, part no., brand), each with MRP → % → rate. */
function rv_items(array $U, int $customerId, string $q, int $limit = 30): array
{
    rv_need_route_user($U);
    rv_customer($U, $customerId);
    $q = trim($q);
    $where = "active = 1 AND " . (function_exists('item_sql') ? item_sql('id') : '1=1');
    $p = [];
    if ($q !== '') {
        foreach (preg_split('/\s+/', $q) as $w) { $where .= " AND (name LIKE ? OR part_number LIKE ? OR brand LIKE ? OR mfr_part_no LIKE ?)"; array_push($p, "%$w%", "%$w%", "%$w%", "%$w%"); }
    }
    $rows = all("SELECT id, name, part_number, brand, unit, gst_rate, hsn_code, mrp, sale_price, stock_qty FROM items WHERE $where ORDER BY name LIMIT " . max(1, min(100, $limit)), $p);
    return array_map(fn($it) => ['id' => (int) $it['id'], 'name' => $it['name'], 'part' => $it['part_number'], 'brand' => (string) $it['brand'],
                                 'unit' => $it['unit'], 'gst' => (float) $it['gst_rate'], 'in_stock' => (float) $it['stock_qty'] > 0] + rv_item_price($customerId, $it), $rows);
}

/** Route status of a quotation: taken → seen (admin opened it) → billed / cancelled. */
function rv_quote_status(array $q): string
{
    return match ($q['status']) { 'converted' => 'billed', 'rejected' => 'cancelled', default => $q['seen_at'] ? 'seen' : 'taken' };
}

/** One of the user's quotations with its lines and files (no file data). */
function rv_quote(array $U, int $id): array
{
    $q = $id > 0 ? one("SELECT * FROM quotations WHERE id = ? AND created_by = ?", [$id, (int) $U['id']]) : null;
    if (!$q) throw new RuntimeException('Quotation not found.');
    return rv_quote_row($q);
}

function rv_quote_row(array $q): array
{
    $lines = all("SELECT item_id, description, qty, rate, discount, gst_rate, amount FROM quotation_items WHERE quotation_id = ? ORDER BY id", [$q['id']]);
    $files = all("SELECT id, kind, mime, seconds, bytes FROM quotation_files WHERE quotation_id = ? ORDER BY id", [$q['id']]);
    $st = rv_quote_status($q);
    return ['id' => (int) $q['id'], 'no' => $q['quote_no'], 'uuid' => $q['client_uuid'], 'customer_id' => (int) $q['customer_id'], 'customer' => $q['customer_name'],
            'date' => $q['quote_date'], 'total' => round((float) $q['total'], 2), 'notes' => (string) $q['notes'], 'status' => $st,
            'status_label' => ['taken' => 'Taken', 'seen' => 'Seen by admin', 'billed' => 'Billed', 'cancelled' => 'Cancelled'][$st],
            'editable' => $st === 'taken', 'visit_id' => $q['visit_id'] !== null ? (int) $q['visit_id'] : null,
            'lines' => array_map(function ($l) {
                $gross = (float) $l['qty'] * (float) $l['rate'];
                $pct = $gross > 0 ? round((float) $l['discount'] / $gross * 100, 2) : 0.0;
                $f = 1 + (float) $l['gst_rate'] / 100;
                return ['item_id' => (int) $l['item_id'], 'name' => $l['description'], 'qty' => (float) $l['qty'], 'mrp' => round((float) $l['rate'] * $f, 2),
                        'pct' => $pct, 'rate' => round((float) $l['rate'] * $f * (1 - $pct / 100), 2), 'amount' => round((float) $l['amount'], 2)];
            }, $lines),
            'files' => array_map(fn($f) => ['id' => (int) $f['id'], 'kind' => $f['kind'], 'mime' => $f['mime'], 'seconds' => $f['seconds'] !== null ? (int) $f['seconds'] : null,
                                            'bytes' => (int) $f['bytes']], $files)];
}

/** A voice recording (data URL from the app): [mime, bytes] after the checks. */
function rv_voice_from_data(string $dataUrl): array
{
    if (!preg_match('#^data:(audio/(?:webm|ogg|mp4|mpeg|aac|x-m4a|3gpp|wav))(?:;[^,;]*)*;base64,#', $dataUrl, $m)) throw new RuntimeException('The voice recording did not arrive — try again.');
    $bin = base64_decode(substr($dataUrl, strlen($m[0])), true);
    if ($bin === false || $bin === '') throw new RuntimeException('The voice recording did not arrive — try again.');
    if (strlen($bin) > RV_VOICE_MAX_BYTES) throw new RuntimeException('The voice recording is too long.');
    return [$m[1], $bin];
}

/**
 * Save a quotation taken at a customer (new, or an edit until the admin has seen it).
 * $d: client_uuid, id, customer_id, visit_id, notes, items [{item_id, qty}], photos [dataUrl | ['tmp' => file]],
 *     voices [{data, seconds}], remove_files [file ids]. Prices come from the server: MRP − the admin's %; the rate is kept
 *     before GST with the % as the line discount, so billing it carries the same % (requirements §3.4).
 */
function rv_quote_save(array $U, array $d): array
{
    rv_need_route_user($U);
    $uid = (int) $U['id'];
    $id = (int) ($d['id'] ?? 0);
    $old = null;
    if ($id) {
        $old = one("SELECT * FROM quotations WHERE id = ? AND created_by = ?", [$id, $uid]);
        if (!$old) throw new RuntimeException('Quotation not found.');
        if (rv_quote_status($old) !== 'taken') throw new RuntimeException('The admin has already seen this quotation — it cannot be changed now.');
    } else {
        $uuid = rv_uuid($d['client_uuid'] ?? '') ?: rv_new_uuid();
        if ($same = one("SELECT * FROM quotations WHERE client_uuid = ?", [$uuid])) {
            if ((int) $same['created_by'] !== $uid) throw new RuntimeException('Quotation not found.');
            return rv_quote_row($same);
        }
        if ($lim = edition_limit_msg('quotations')) throw new RuntimeException($lim);
    }
    $cid = $old ? (int) $old['customer_id'] : (int) ($d['customer_id'] ?? 0);
    $cust = rv_customer($U, $cid);
    $gstOn = !function_exists('gst_on') || gst_on();
    $lines = [];
    foreach ((array) ($d['items'] ?? []) as $l) {
        $qty = round((float) ($l['qty'] ?? 0), 3);
        $it = (int) ($l['item_id'] ?? 0) > 0 ? one("SELECT * FROM items WHERE id = ? AND active = 1", [(int) $l['item_id']]) : null;
        if (!$it || $qty <= 0) continue;
        if (function_exists('item_scoped') && item_scoped($U) && !isset(party_ids('item')[(int) $it['id']])) continue;
        $pr = rv_item_price($cid, $it);
        $gst = $gstOn ? (float) $it['gst_rate'] : 0.0;
        // the amount is what the route user saw (MRP − % per unit × qty); the rate is the MRP before GST, the % its line discount
        $rate = round($pr['mrp'] / (1 + $gst / 100), 2);
        $amount = round($pr['rate'] * $qty, 2);
        $taxable = round($amount / (1 + $gst / 100), 2);
        $disc = max(0, round($rate * $qty - $taxable, 2));
        $lines[] = ['item_id' => (int) $it['id'], 'pn' => $it['part_number'], 'desc' => $it['name'], 'hsn' => $it['hsn_code'], 'qty' => $qty,
                    'rate' => $rate, 'disc' => $disc, 'gst' => $gst, 'amount' => $amount, 'gross' => $rate * $qty, 'tax' => $amount - $taxable];
    }
    $photos = (array) ($d['photos'] ?? []); $voices = (array) ($d['voices'] ?? []);
    $remove = array_map('intval', (array) ($d['remove_files'] ?? []));
    $notes = mb_substr(trim((string) ($d['notes'] ?? '')), 0, 400);
    $keptFiles = $old ? (int) scalar("SELECT COUNT(*) FROM quotation_files WHERE quotation_id = ?" . ($remove ? " AND id NOT IN (" . implode(',', $remove) . ")" : ''), [$old['id']]) : 0;
    if (!$lines && !$photos && !$voices && !$keptFiles && $notes === '') throw new RuntimeException('Add products, a voice order or a photo of the list.');
    $maxS = max(10, (int) route_setting('route_voice_max_s'));
    $voiceBins = [];
    foreach ($voices as $vc) {
        [$mime, $bin] = rv_voice_from_data((string) ($vc['data'] ?? ''));
        $sec = max(1, min($maxS, (int) ($vc['seconds'] ?? 0)));
        $voiceBins[] = [$mime, $bin, $sec];
    }
    $visitId = null;
    if (!$old && !empty($d['visit_id'])) {
        $v = rv_visit($U, (int) $d['visit_id']);
        if ((int) $v['customer_id'] !== $cid) throw new RuntimeException('This visit is at another customer.');
        $visitId = (int) $v['id'];
    }
    $sub = array_sum(array_column($lines, 'gross')); $disc = array_sum(array_column($lines, 'disc')); $tax = array_sum(array_column($lines, 'tax'));
    $data = ['customer_id' => $cid, 'customer_name' => $cust['name'], 'customer_phone' => ($cust['whatsapp'] ?: $cust['phone']) ?: null,
             'is_interstate' => $gstOn && $cust['state_code'] && $cust['state_code'] !== (string) setting('company_state_code', '33') ? 1 : 0,
             'subtotal' => round($sub, 2), 'discount' => round($disc, 2), 'gst_amount' => round($tax, 2), 'total' => round($sub - $disc + $tax, 2),
             'notes' => $notes !== '' ? $notes : null];
    $pdo = db(); $pdo->beginTransaction();
    try {
        if ($old) {
            update('quotations', $data, 'id = :id', ['id' => $old['id']]);
            q("DELETE FROM quotation_items WHERE quotation_id = ?", [$old['id']]);
            if ($remove) q("DELETE FROM quotation_files WHERE quotation_id = ? AND id IN (" . implode(',', $remove) . ")", [$old['id']]);
            $qid = (int) $old['id'];
        } else {
            $data += ['quote_no' => next_sales_doc_no('quote'), 'quote_date' => today(), 'created_by' => $uid, 'visit_id' => $visitId, 'client_uuid' => $uuid];
            if (sales_docs_ready()) $data['doc_kind'] = 'quote';
            $qid = insert('quotations', $data);
        }
        foreach ($lines as $l) {
            insert('quotation_items', ['quotation_id' => $qid, 'item_id' => $l['item_id'], 'part_number' => $l['pn'] ?: null, 'description' => $l['desc'],
                'hsn_code' => $l['hsn'] ?: null, 'qty' => $l['qty'], 'rate' => $l['rate'], 'discount' => $l['disc'], 'gst_rate' => $l['gst'], 'amount' => $l['amount']]);
        }
        $have = (int) scalar("SELECT COUNT(*) FROM quotation_files WHERE quotation_id = ? AND kind = 'photo'", [$qid]);
        foreach ($photos as $ph) {
            if (++$have > RV_QUOTE_PHOTOS) throw new RuntimeException('At most ' . RV_QUOTE_PHOTOS . ' photos on a quotation.');
            $tmp = is_array($ph) ? (string) ($ph['tmp'] ?? '') : '';
            if ($tmp === '') {
                if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', (string) $ph, $m) || ($bin = base64_decode(substr((string) $ph, strlen($m[0])), true)) === false || $bin === '') {
                    throw new RuntimeException('A photo did not arrive — try again.');
                }
                $tmp = tempnam(sys_get_temp_dir(), 'rvq'); file_put_contents($tmp, $bin); $del = true;
            } else $del = false;
            try { $j = party_file_jpeg($tmp); } finally { if ($del) @unlink($tmp); }
            insert('quotation_files', ['quotation_id' => $qid, 'kind' => 'photo', 'mime' => 'image/jpeg', 'bytes' => strlen($j['data']), 'data' => $j['data'], 'created_by' => $uid]);
        }
        $haveV = (int) scalar("SELECT COUNT(*) FROM quotation_files WHERE quotation_id = ? AND kind = 'voice'", [$qid]);
        foreach ($voiceBins as [$mime, $bin, $sec]) {
            if (++$haveV > RV_QUOTE_VOICES) throw new RuntimeException('At most ' . RV_QUOTE_VOICES . ' voice orders on a quotation.');
            insert('quotation_files', ['quotation_id' => $qid, 'kind' => 'voice', 'mime' => $mime, 'seconds' => $sec, 'bytes' => strlen($bin), 'data' => $bin, 'created_by' => $uid]);
        }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return rv_quote_row(one("SELECT * FROM quotations WHERE id = ?", [$qid]));
}

/** The user's own quotations (newest first): for a customer, or all. */
function rv_quotes(array $U, ?int $customerId = null, int $limit = 50): array
{
    rv_need_route_user($U);
    $p = [(int) $U['id']];
    if ($customerId) $p[] = $customerId;
    return array_map('rv_quote_row', all("SELECT * FROM quotations WHERE created_by = ?" . ($customerId ? " AND customer_id = ?" : '') . " ORDER BY id DESC LIMIT " . max(1, min(200, $limit)), $p));
}

/** A file of a quotation: [mime, bytes] for whoever may see the quotation (the route user: only their own). */
function rv_quote_file(array $U, int $fileId): ?array
{
    $f = one("SELECT f.*, q.created_by, q.customer_id FROM quotation_files f JOIN quotations q ON q.id = f.quotation_id WHERE f.id = ?", [$fileId]);
    if (!$f) return null;
    if (is_route_user($U) && (int) $f['created_by'] !== (int) $U['id']) return null;
    if ($f['customer_id'] && !party_allowed('customer', (int) $f['customer_id'])) return null;
    return [$f['mime'], (string) $f['data']];
}

/** The admin (not a route user) opened a quotation: "Seen by admin" — the route user can no longer change it. */
function rv_quote_seen(int $quoteId, array $U): void
{
    if (!rv_ready() || is_route_user($U)) return;
    q("UPDATE quotations SET seen_at = NOW(), seen_by = ? WHERE id = ? AND seen_at IS NULL AND client_uuid IS NOT NULL", [(int) $U['id'], $quoteId]);
}
