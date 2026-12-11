<?php
/**
 * App actions of a route user (route collection phase 2, ?a=rc_…) — called from admin/api/mobile.php after the token check.
 * Route users only, own data only; the rules live in includes/route_visits.php (the website uses the same functions).
 *
 *   rc_today          today's plan, the open visit, questions still to answer      rc_reasons     reason lists
 *   rc_day_start      Start Day                       rc_day_end     End Day       rc_reorder     order of today's stops
 *   rc_save_location  a customer's first location     rc_checkin     check in (GPS + live selfie)
 *   rc_checkout       check out / answer the questions of a visit closed automatically
 *   rc_collect        new collection with proof       rc_collect_edit  change it (until verified; ack photo too)
 *   rc_collections    own collections of a period     rc_picture     a proof / ack photo     rc_ack   acknowledgement text
 *   rc_items          products with MRP → % → rate (never the purchase price)
 *   rc_quote_save     quotation (items, voice, photos)  rc_quotes  rc_quote  rc_quote_file
 *   rc_money          own totals, cash in hand, needs correction (V063)   rc_money_list  cash / online per customer
 *   rc_handover       hand cash to the office           rc_handovers  own handovers of a period
 *   rc_gps            GPS points from the on-duty service (V064; geofence auto check-out)   rc_rank  own rank card
 * client_at (any action): the phone's time of something done offline and uploaded later.
 *
 * A RouteAsk answers 409 with {ask, data}: the app opens what is needed (save location, reasons) and tries again.
 */
require_once __DIR__ . '/route_visits.php';
require_once __DIR__ . '/route_tracking.php';

/** What the app needs to know about the login's route role (in "me"). */
function mobile_route_info(array $U): ?array
{
    if (!rv_ready() || !is_route_user($U)) return null;
    return ['on' => true, 'any_customer' => !empty($U['route_any_customer']), 'radius_m' => (int) route_setting('route_radius_m'),
            'delay_min' => (int) route_setting('route_delay_min'), 'voice_max_s' => (int) route_setting('route_voice_max_s'),
            'overdue_days' => (int) route_setting('route_overdue_days'), 'money' => rc_money_ready(),
            'tracking' => rt_ready(), 'gps_min' => max(1, (int) route_setting('route_gps_min')), 'auto_end' => route_setting('route_auto_end')];
}

function mobile_route_action(string $a, array $U): void
{
    if (!str_starts_with($a, 'rc_')) return;
    $f = fn(string $k) => ($v = in($k, null)) === null || $v === '' ? null : (float) $v;
    $range = function (): array {   // from / to of a period (default today)
        $to = clean_date(in('to')) ?: today();
        $from = clean_date(in('from')) ?: $to;
        return $from > $to ? [$to, $from] : [$from, $to];
    };
    $GLOBALS['RV_CLIENT_AT'] = in('client_at');   // V064: done offline on the phone, uploaded now — its real time (rv_now)
    try {
        rv_need_route_user($U);
        switch ($a) {
        case 'rc_today':
            out(['ok' => true] + rv_today($U));

        case 'rc_reasons':
            out(['ok' => true, 'reasons' => rv_reasons()]);

        case 'rc_day_start':
            rv_day_start($U, $f('lat'), $f('lng'));
            out(['ok' => true] + rv_today($U));

        case 'rc_day_end':
            rv_day_end($U, $f('lat'), $f('lng'));
            out(['ok' => true] + rv_today($U));

        case 'rc_reorder':
            rv_reorder($U, array_map('intval', (array) in('order', [])));
            out(['ok' => true] + rv_today($U));

        case 'rc_save_location':
            rv_save_location($U, (int) in('customer_id'), (float) in('lat'), (float) in('lng'));
            out(['ok' => true]);

        case 'rc_checkin':
            $v = rv_checkin($U, (int) in('customer_id'), $f('lat'), $f('lng'), $f('accuracy'), (string) in('selfie'), (string) in('client_uuid'));
            out(['ok' => true, 'visit' => $v]);

        case 'rc_visit':
            out(['ok' => true, 'visit' => rv_visit_info(rv_visit($U, (int) in('id')))]);

        case 'rc_checkout':
            $in = [];
            foreach (['nocollect_reason', 'nocollect_note', 'promise_date', 'delay_reason', 'delay_note', 'lat', 'lng'] as $k) $in[$k] = in($k);
            out(['ok' => true, 'visit' => rv_checkout($U, (int) in('visit_id'), $in), 'ask' => rv_questions((int) $U['id'])]);

        case 'rc_collect':
        case 'rc_collect_edit':
            $d = [];
            foreach (['client_uuid', 'customer_id', 'visit_id', 'mode', 'amount', 'ref_no', 'cheque_no', 'cheque_date', 'cheque_bank', 'note'] as $k) $d[$k] = in($k);
            $proof = (string) in('proof') !== '' ? ['data' => (string) in('proof')] : null;
            $ack = (string) in('ack') !== '' ? ['data' => (string) in('ack')] : null;
            if ($a === 'rc_collect_edit' && in('mode', null) === null && $ack) out(['ok' => true, 'collection' => rv_collect_ack($U, (int) in('id'), $ack)]);   // only the ack photo
            out(['ok' => true, 'collection' => rv_collect($U, $d, $proof, $ack, $a === 'rc_collect_edit' ? (int) in('id') : 0)]);

        case 'rc_collections':
            $to = clean_date(in('to')) ?: today();
            $from = clean_date(in('from')) ?: $to;
            if ($from > $to) [$from, $to] = [$to, $from];
            $rows = rv_collections($U, $from, $to, (int) in('customer_id') ?: null);
            $sum = fn($w) => round(array_sum(array_map(fn($r) => $r['amount'], array_filter($rows, $w))), 2);
            out(['ok' => true, 'from' => $from, 'to' => $to, 'rows' => $rows,
                 'totals' => ['all' => $sum(fn($r) => $r['status'] !== 'cancelled' && $r['status'] !== 'rejected'),
                              'cash' => $sum(fn($r) => $r['mode'] === 'cash' && !in_array($r['status'], ['cancelled', 'rejected'], true)),
                              'online' => $sum(fn($r) => $r['mode'] !== 'cash' && !in_array($r['status'], ['cancelled', 'rejected'], true)),
                              'verified' => $sum(fn($r) => $r['status'] === 'verified'),
                              'awaiting' => $sum(fn($r) => $r['status'] === 'awaiting'),
                              'correction' => count(array_filter($rows, fn($r) => $r['status'] === 'needs_correction'))]]);

        case 'rc_collection':
            out(['ok' => true, 'collection' => rv_collection_row(rv_collection($U, (int) in('id')))]);

        case 'rc_picture':
            $bin = rv_collection_picture($U, (int) in('id'), in('w') === 'ack' ? 'ack' : 'proof');
            if ($bin === null) fail('Photo not found.', 404);
            out(['ok' => true, 'photo' => 'data:image/jpeg;base64,' . base64_encode($bin)]);

        case 'rc_ack':
            out(['ok' => true, 'ack' => rv_ack($U, (int) in('id'))]);

        case 'rc_items':
            out(['ok' => true, 'rows' => rv_items($U, (int) in('customer_id'), (string) in('q'), 40)]);

        case 'rc_quote_save':
            $d = [];
            foreach (['client_uuid', 'id', 'customer_id', 'visit_id', 'notes', 'items', 'photos', 'voices', 'remove_files'] as $k) $d[$k] = in($k);
            out(['ok' => true, 'quote' => rv_quote_save($U, $d)]);

        case 'rc_quotes':
            out(['ok' => true, 'rows' => rv_quotes($U, (int) in('customer_id') ?: null)]);

        case 'rc_quote':
            out(['ok' => true, 'quote' => rv_quote($U, (int) in('id'))]);

        case 'rc_quote_file':
            $file = rv_quote_file($U, (int) in('id'));
            if (!$file) fail('File not found.', 404);
            out(['ok' => true, 'data' => 'data:' . $file[0] . ';base64,' . base64_encode($file[1])]);

        // ---------------------------------------------------------------- phase 3 (V063): own money — same numbers as the website dashboard
        case 'rc_money':   // Collections tab: own totals of a period, cash in hand, needs correction
            if (!rc_money_ready()) fail('Needs the database update (migration V063).');
            [$from, $to] = $range();
            $L = rc_level_user((int) $U['id'], $from, $to);
            unset($L['user_id']);
            $fix = array_map('rv_collection_row', all("SELECT * FROM route_collections WHERE user_id = ? AND status = 'needs_correction' ORDER BY collected_at DESC LIMIT 100", [(int) $U['id']]));
            out(['ok' => true, 'from' => $from, 'to' => $to, 'money' => $L, 'needs_correction' => $fix]);

        case 'rc_money_list':   // Cash / Online → one row per customer
            if (!rc_money_ready()) fail('Needs the database update (migration V063).');
            [$from, $to] = $range();
            out(['ok' => true, 'from' => $from, 'to' => $to, 'kind' => in('kind') === 'online' ? 'online' : 'cash',
                 'rows' => array_map(fn($r) => array_diff_key($r, ['ids' => 1]), rc_level_customers((int) $U['id'], $from, $to, (string) in('kind')))]);

        case 'rc_handover':   // hand cash to the office (the admin confirms it)
            if (!rc_money_ready()) fail('Needs the database update (migration V063).');
            $h = rc_handover($U, (float) in('amount'), (string) in('note'), (string) in('client_uuid'));
            out(['ok' => true, 'handover' => $h, 'in_hand' => rc_cash_in_hand((int) $U['id'])]);

        // ---------------------------------------------------------------- phase 4 (V064): GPS points, own rank
        case 'rc_gps':   // points from the on-duty service (also late ones from offline): {points: [{uuid, at, lat, lng, acc, bat}]}
            if (!rt_ready()) fail('Needs the database update (migration V064).');
            $pts = in('points', []);
            [$saved, $auto, $duty] = rt_save_points($U, is_array($pts) ? $pts : []);
            out(['ok' => true, 'saved' => $saved, 'auto_out' => $auto, 'duty' => $duty]);

        case 'rc_rank':   // Me tab: own rank card only — never other users' figures
            if (!rt_ready()) fail('Needs the database update (migration V064).');
            [$from, $to] = $range();
            out(['ok' => true, 'from' => $from, 'to' => $to, 'rank' => route_rank($from, $to, (int) $U['id']) ?: null]);

        case 'rc_handovers':
            if (!rc_money_ready()) fail('Needs the database update (migration V063).');
            [$from, $to] = $range();
            out(['ok' => true, 'rows' => rc_handovers((int) $U['id'], $from, $to)]);
        }
    } catch (RouteAsk $e) {
        out(['ok' => false, 'error' => $e->getMessage(), 'ask' => $e->ask, 'data' => $e->data], 409);
    } catch (RuntimeException $e) {
        fail($e->getMessage());
    }
    fail('Unknown action.', 404);
}
