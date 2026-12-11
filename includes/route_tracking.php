<?php
/**
 * Route collection, phase 4 (V064): GPS points from the phone's on-duty service, geofence auto check-out, km travelled,
 * idle stops, the live map, a day's timeline and the rank of route users.
 *   rt_save_points()   points uploaded by the phone (offline ones later; client_uuid: never twice) → then the geofence
 *   rt_geofence_due()  pure: away from the checked-in customer > route_away_m for route_away_min → the first away point
 *   rt_km()            km along good points (accuracy ≤ 100 m, no jumps faster than 150 km/h)
 *   rt_idle()          idle stops: within 100 m for at least route_idle_min
 *   rt_live()          on-duty users now: last point, moving / idle > 15 min / no signal > 10 min
 *   rt_timeline()      one user's day: path, visits, idle stops, totals
 *   route_rank()       score out of 100 (weights: Settings → Route collection) — includes/route_collection.php style, here
 */
require_once __DIR__ . '/route_visits.php';

const RT_BAD_ACCURACY = 100;   // metres: worse points are not used for km / geofence / idle
const RT_MAX_KMH = 150;        // a jump faster than this between two points is a bad fix
const RT_IDLE_R = 100;         // metres: an idle stop stays within this
const RT_LIVE_IDLE = 15;       // minutes: idle on the live map
const RT_LIVE_LOST = 10;       // minutes: no signal on the live map

function rt_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) {
        try { q("SELECT id FROM gps_points LIMIT 0"); $ok[$k] = rv_ready(); }
        catch (PDOException $e) { $ok[$k] = false; }
    }
    return $ok[$k];
}

/** A usable point for km / geofence / idle. */
function rt_good(array $p): bool
{
    return $p['accuracy_m'] === null || (int) $p['accuracy_m'] <= RT_BAD_ACCURACY;
}

/**
 * Save points from the phone: [{uuid, at 'Y-m-d H:i:s', lat, lng, acc, bat}]. Points older than 7 days, from the future or
 * off the map are skipped; a uuid already saved is ignored. Then the geofence runs. Returns [saved, auto_out (visit id|null), on_duty].
 */
function rt_save_points(array $U, array $points): array
{
    if (!is_route_user($U)) throw new RuntimeException('Only for route collection logins.');
    $uid = (int) $U['id']; $saved = 0;
    foreach (array_slice($points, 0, 1000) as $p) {
        if (!is_array($p)) continue;
        $uuid = rv_uuid($p['uuid'] ?? '');
        $at = (string) ($p['at'] ?? '');
        $t = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) ? strtotime($at) : false;
        $lat = (float) ($p['lat'] ?? 0); $lng = (float) ($p['lng'] ?? 0);
        if ($uuid === '' || !$t || $t > time() + 300 || $t < time() - 7 * 86400 || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0 && $lng == 0)) continue;
        $acc = isset($p['acc']) && $p['acc'] !== '' ? max(0, min(100000, (int) round((float) $p['acc']))) : null;
        $bat = isset($p['bat']) && $p['bat'] !== '' ? max(0, min(100, (int) $p['bat'])) : null;
        $saved += q("INSERT IGNORE INTO gps_points (client_uuid, user_id, at, lat, lng, accuracy_m, battery) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$uuid, $uid, $at, round($lat, 7), round($lng, 7), $acc, $bat])->rowCount();
    }
    $out = rt_geofence($uid);
    rv_close_old_days($uid);
    $day = rv_day($uid, today());
    return [$saved, $out, $day && !$day['ended_at']];
}

/**
 * Pure decision: $points (at, lat, lng, accuracy_m; oldest first, after the check-in) and the customer's place →
 * the first point of the last unbroken run of good points all farther than $awayM, when that run (up to the newest point)
 * lasts at least $awayMin minutes; else null.
 */
function rt_geofence_due(array $points, float $lat, float $lng, int $awayM, int $awayMin): ?array
{
    $run = null;
    foreach ($points as $p) {
        if (!rt_good($p)) continue;
        $far = rv_distance_m((float) $p['lat'], (float) $p['lng'], $lat, $lng) > $awayM;
        if ($far) $run ??= $p; else $run = null;
        $last = $p;
    }
    if (!$run || !isset($last)) return null;
    return strtotime($last['at']) - strtotime($run['at']) >= $awayMin * 60 ? $run : null;
}

/** Geofence auto check-out of the user's open visit (out_mode auto, at the first away point). Returns the visit id or null. */
function rt_geofence(int $userId): ?int
{
    $v = rv_open_visit($userId);
    if (!$v) return null;
    $geo = rv_customer_geo((int) $v['customer_id']);
    if (!$geo) return null;
    $pts = all("SELECT at, lat, lng, accuracy_m FROM gps_points WHERE user_id = ? AND at >= ? ORDER BY at, id LIMIT 2000", [$userId, $v['in_at']]);
    $first = rt_geofence_due($pts, $geo[0], $geo[1], max(20, (int) route_setting('route_away_m')), max(1, (int) route_setting('route_away_min')));
    if (!$first) return null;
    rv_visit_close($v, 'auto', max($v['in_at'], $first['at']), (float) $first['lat'], (float) $first['lng']);
    return (int) $v['id'];
}

/** Km along the points (oldest first): only good points, a jump faster than RT_MAX_KMH is skipped. */
function rt_km(array $points): float
{
    $m = 0.0; $prev = null;
    foreach ($points as $p) {
        if (!rt_good($p)) continue;
        if ($prev) {
            $d = rv_distance_m((float) $prev['lat'], (float) $prev['lng'], (float) $p['lat'], (float) $p['lng']);
            $h = max(1, strtotime($p['at']) - strtotime($prev['at'])) / 3600;
            if ($d / 1000 / $h > RT_MAX_KMH) continue;   // a bad fix: keep the previous point
            $m += $d;
        }
        $prev = $p;
    }
    return round($m / 1000, 2);
}

/** Idle stops: runs of good points within RT_IDLE_R of the run's first point lasting ≥ $minMin minutes → [from, to, minutes, lat, lng]. */
function rt_idle(array $points, int $minMin): array
{
    $o = []; $run = [];
    $flush = function () use (&$run, &$o, $minMin) {
        if (count($run) >= 2) {
            $min = (int) floor((strtotime(end($run)['at']) - strtotime($run[0]['at'])) / 60);
            if ($min >= $minMin) $o[] = ['from' => $run[0]['at'], 'to' => end($run)['at'], 'minutes' => $min, 'lat' => (float) $run[0]['lat'], 'lng' => (float) $run[0]['lng']];
        }
        $run = [];
    };
    foreach ($points as $p) {
        if (!rt_good($p)) continue;
        if ($run && rv_distance_m((float) $run[0]['lat'], (float) $run[0]['lng'], (float) $p['lat'], (float) $p['lng']) > RT_IDLE_R) { $flush(); }
        $run[] = $p;
    }
    $flush();
    return $o;
}

/** Live map: every route user on duty today (started, not ended), with the last point and the state. */
function rt_live(): array
{
    $o = [];
    foreach (route_users() as $u) {
        rv_close_old_days((int) $u['id']);
        $d = rv_day((int) $u['id'], today());
        if (!$d) continue;
        $last = one("SELECT at, lat, lng, accuracy_m, battery FROM gps_points WHERE user_id = ? AND at >= ? ORDER BY at DESC, id DESC LIMIT 1", [$u['id'], $d['started_at']]);
        $state = 'lost';
        if ($d['ended_at']) $state = 'off';
        elseif ($last && time() - strtotime($last['at']) <= RT_LIVE_LOST * 60) {
            $recent = all("SELECT at, lat, lng, accuracy_m FROM gps_points WHERE user_id = ? AND at >= ? ORDER BY at", [$u['id'], date('Y-m-d H:i:s', strtotime($last['at']) - RT_LIVE_IDLE * 60)]);
            $still = count($recent) >= 2 && strtotime($recent[0]['at']) <= strtotime($last['at']) - (RT_LIVE_IDLE - 1) * 60;
            foreach ($recent as $p) if (rt_good($p) && rv_distance_m((float) $p['lat'], (float) $p['lng'], (float) $last['lat'], (float) $last['lng']) > RT_IDLE_R) { $still = false; break; }
            $state = $still ? 'idle' : 'moving';
        }
        $v = rv_open_visit((int) $u['id']);
        $o[] = ['user_id' => (int) $u['id'], 'name' => $u['name'], 'state' => $state, 'started_at' => $d['started_at'], 'ended_at' => $d['ended_at'], 'route' => $d['route_name'],
                'last' => $last ? ['at' => $last['at'], 'lat' => (float) $last['lat'], 'lng' => (float) $last['lng'], 'acc' => $last['accuracy_m'] !== null ? (int) $last['accuracy_m'] : null,
                                   'battery' => $last['battery'] !== null ? (int) $last['battery'] : null] : null,
                'at_customer' => $v ? (string) scalar("SELECT name FROM customers WHERE id = ?", [$v['customer_id']]) : null,
                'visited' => (int) scalar("SELECT COUNT(*) FROM route_stops WHERE day_id = ? AND status IN ('visited','checked_in')", [$d['id']]),
                'stops' => (int) scalar("SELECT COUNT(*) FROM route_stops WHERE day_id = ? AND planned = 1", [$d['id']])];
    }
    return $o;
}

/** One user's day: the day row, path points, visits (customer, in / out, minutes, selfie, collected, reasons), idle stops and totals. */
function rt_timeline(int $userId, string $date): array
{
    $d = rv_day($userId, $date);
    $pts = all("SELECT at, lat, lng, accuracy_m FROM gps_points WHERE user_id = ? AND at BETWEEN ? AND ? ORDER BY at, id", [$userId, $date . ' 00:00:00', $date . ' 23:59:59']);
    $visits = [];
    foreach (all("SELECT v.*, c.name customer, c.latitude clat, c.longitude clng, n.label nocollect, dl.label delay FROM visits v JOIN customers c ON c.id = v.customer_id
                  LEFT JOIN route_reasons n ON n.id = v.nocollect_reason_id LEFT JOIN route_reasons dl ON dl.id = v.delay_reason_id
                  WHERE v.user_id = ? AND v.in_at BETWEEN ? AND ? ORDER BY v.in_at", [$userId, $date . ' 00:00:00', $date . ' 23:59:59']) as $v) {
        $visits[] = ['id' => (int) $v['id'], 'customer_id' => (int) $v['customer_id'], 'customer' => $v['customer'], 'in_at' => $v['in_at'], 'out_at' => $v['out_at'],
                     'out_mode' => $v['out_mode'], 'minutes' => rv_visit_minutes($v), 'selfie_id' => $v['selfie_id'] ? (int) $v['selfie_id'] : null,
                     'lat' => $v['in_lat'] !== null ? (float) $v['in_lat'] : null, 'lng' => $v['in_lng'] !== null ? (float) $v['in_lng'] : null, 'distance_m' => $v['in_distance_m'],
                     'collected' => round((float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE visit_id = ? AND status IN " . RC_COUNTED, [$v['id']]), 2),
                     'nocollect' => $v['nocollect'] ? $v['nocollect'] . ($v['nocollect_note'] ? ' — ' . $v['nocollect_note'] : '') . ($v['promise_date'] ? ' (promised ' . date('d-M', strtotime($v['promise_date'])) . ')' : '') : null,
                     'delay' => $v['delay'] ? $v['delay'] . ($v['delay_note'] ? ' — ' . $v['delay_note'] : '') : null];
    }
    $stops = $d ? all("SELECT status, planned FROM route_stops WHERE day_id = ?", [$d['id']]) : [];
    $planned = array_filter($stops, fn($s) => (int) $s['planned'] === 1);
    $end = $d ? ($d['ended_at'] ?: ($date === today() ? date('Y-m-d H:i:s') : $d['started_at'])) : null;
    return ['day' => $d, 'points' => array_map(fn($p) => [(float) $p['lat'], (float) $p['lng'], $p['at'], $p['accuracy_m'] !== null ? (int) $p['accuracy_m'] : null], $pts),
            'visits' => $visits, 'idle' => rt_idle($pts, max(1, (int) route_setting('route_idle_min'))),
            'totals' => ['km' => rt_km($pts), 'duty_min' => $d ? max(0, (int) floor((strtotime($end) - strtotime($d['started_at'])) / 60)) : 0,
                         'done' => count(array_filter($stops, fn($s) => in_array($s['status'], ['visited', 'checked_in'], true))), 'planned' => count($planned),
                         'missed' => count(array_filter($stops, fn($s) => $s['status'] === 'missed')),
                         'collected' => round(array_sum(array_column($visits, 'collected')), 2)]];
}

// ------------------------------------------------------------------------------------------------ rank

/** Weights [collection, visits, overdue, proof] from the setting (adds up to 100). */
function rt_weights(): array
{
    $w = array_map('intval', explode(',', route_setting('route_rank_weights')));
    return count($w) === 4 && array_sum($w) === 100 ? $w : [40, 25, 20, 15];
}

/** Pure: the score of parts (each 0…1) with the weights → 0…100 (1 decimal). */
function rt_score(array $parts, array $w): float
{
    return round($parts['collection'] * $w[0] + $parts['visits'] * $w[1] + $parts['overdue'] * $w[2] + $parts['proof'] * $w[3], 1);
}

/** A customer's balance at the end of $date (the ledger, so goods / returns count too). */
function rt_balance_on(int $customerId, string $date): float
{
    require_once __DIR__ . '/customer_ledger.php';
    $next = date('Y-m-d', strtotime($date . ' +1 day'));
    return (float) customer_ledger($customerId, $next, $next)['opening'];
}

/** Overdue part of a customer's balance at the end of $date: the balance less the bills of the last N days. */
function rt_overdue_on(int $customerId, string $date, int $days): float
{
    $bal = rt_balance_on($customerId, $date);
    $recent = (float) scalar("SELECT COALESCE(SUM(total - paid_amount), 0) FROM invoices WHERE customer_id = ? AND invoice_date > ? AND invoice_date <= ?",
                             [$customerId, date('Y-m-d', strtotime($date . " -$days days")), $date]);
    return max(0, round($bal - max(0, $recent), 2));
}

/**
 * Rank of route users for a period (sorted, best first; tie → higher total collected):
 *   collection = verified collected ÷ due on their customers at the period start   (nothing due: full marks)
 *   visits     = visited ÷ planned stops (days not worked — leave, no route — have no stops, so they do not count)
 *   overdue    = how much the overdue (older than the setting) on their customers went down from start to end
 *   proof      = verified ÷ (verified + ever sent back)
 * Their customers = the customers of their stops in the period, else their route's customers.
 */
function route_rank(string $from, string $to, ?int $onlyUser = null): array
{
    $w = rt_weights(); $od = max(1, (int) route_setting('route_overdue_days'));
    $before = date('Y-m-d', strtotime($from . ' -1 day'));
    $o = [];
    foreach (route_users() as $u) {
        $uid = (int) $u['id'];
        $cust = array_map('intval', array_column(all("SELECT DISTINCT s.customer_id FROM route_stops s JOIN route_days d ON d.id = s.day_id WHERE d.user_id = ? AND d.day BETWEEN ? AND ?", [$uid, $from, $to]), 'customer_id'));
        if (!$cust) $cust = array_keys(party_ids('customer', $uid));
        $dueStart = 0.0; $odStart = 0.0; $odEnd = 0.0;
        foreach ($cust as $c) { $dueStart += max(0, rt_balance_on($c, $before)); $odStart += rt_overdue_on($c, $before, $od); $odEnd += rt_overdue_on($c, $to, $od); }
        $range = [$uid, $from . ' 00:00:00', $to . ' 23:59:59'];
        $verified = (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE user_id = ? AND status = 'verified' AND collected_at BETWEEN ? AND ?", $range);
        $total = (float) scalar("SELECT COALESCE(SUM(amount), 0) FROM route_collections WHERE user_id = ? AND status IN " . RC_COUNTED . " AND collected_at BETWEEN ? AND ?", $range);
        $nVer = (int) scalar("SELECT COUNT(*) FROM route_collections WHERE user_id = ? AND status = 'verified' AND collected_at BETWEEN ? AND ?", $range);
        $nRej = (int) scalar("SELECT COUNT(*) FROM route_collections WHERE user_id = ? AND reject_reason_id IS NOT NULL AND collected_at BETWEEN ? AND ?", $range);
        $st = one("SELECT SUM(s.planned = 1) planned, SUM(s.planned = 1 AND s.status IN ('visited','checked_in')) visited FROM route_stops s JOIN route_days d ON d.id = s.day_id
                   WHERE d.user_id = ? AND d.day BETWEEN ? AND ?", [$uid, $from, $to]);
        $planned = (int) ($st['planned'] ?? 0); $visited = (int) ($st['visited'] ?? 0);
        $parts = ['collection' => $dueStart > 0.5 ? min(1, $verified / $dueStart) : 1.0,
                  'visits' => $planned > 0 ? min(1, $visited / $planned) : 0.0,
                  'overdue' => $odStart > 0.5 ? max(0, min(1, ($odStart - $odEnd) / $odStart)) : 1.0,
                  'proof' => $nVer + $nRej > 0 ? $nVer / ($nVer + $nRej) : 1.0];
        $o[] = ['user_id' => $uid, 'name' => $u['name'], 'score' => rt_score($parts, $w), 'parts' => array_map(fn($x) => round($x, 4), $parts), 'total' => round($total, 2),
                'verified' => round($verified, 2), 'due_start' => round($dueStart, 2), 'overdue_start' => round($odStart, 2), 'overdue_end' => round($odEnd, 2),
                'planned' => $planned, 'visited' => $visited, 'n_verified' => $nVer, 'n_rejected' => $nRej];
    }
    usort($o, fn($a, $b) => [$b['score'], $b['total'], $a['name']] <=> [$a['score'], $a['total'], $b['name']]);
    foreach ($o as $i => &$r) $r['rank'] = $i + 1;
    unset($r);
    if ($onlyUser !== null) {
        $me = array_values(array_filter($o, fn($r) => $r['user_id'] === $onlyUser));
        return $me ? ['rank' => $me[0]['rank'], 'of' => count($o), 'score' => $me[0]['score'], 'parts' => $me[0]['parts'], 'weights' => $w] : [];
    }
    return $o;
}
