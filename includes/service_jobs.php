<?php
/**
 * Service and warranty jobs (V075): what a customer brings (or asks for on the website), its status, the emails to the customer and the
 * tracking page. Two kinds of the same thing: 'phone' = repairs, in shops with "Mobile phones: IMEI numbers" on; 'warranty' = products
 * under warranty, in every shop that has it switched on (Settings → Company). A mobile phone shop can have both. Shared by the website (admin/service/), the app
 * (includes/mobile_service.php) and the public pages track-service.php / service-request.php. Units sent to the company: warranty.php.
 *
 * The customer gets an email three times at most: when the phone is taken in (code + link), when it is ready, or when it is declined.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/stock_ops.php';        // in_tx()
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/serials.php';
require_once __DIR__ . '/party_scope.php';
require_once __DIR__ . '/party_files.php';      // party_file_jpeg()
require_once __DIR__ . '/bill_files.php';       // bill_file_jpeg_bytes()

/**
 * status => [label for the shop, icon, colour (Bootstrap), title for the customer, text for the customer], for a phone in for repair.
 * "sent" and "back" are set only by sending the unit to the company and taking it back (includes/warranty.php).
 */
const SERVICE_STATUS = [
    'requested' => ['New request',       'bi-inbox',        'info',      'Request received',      'We have your service request. The shop will check it and get back to you.'],
    'received'  => ['Received',          'bi-phone',        'secondary', 'Phone received',        'Your phone is with us. We will start working on it soon.'],
    'repairing' => ['Repair in progress', 'bi-tools',       'primary',   'Repair in progress',    'Our technician is working on your phone.'],
    'waiting'   => ['Waiting for parts', 'bi-hourglass-split', 'warning', 'Waiting for a spare part', 'We are waiting for a spare part. The repair will continue as soon as it arrives.'],
    'sent'      => ['Sent to the company', 'bi-truck',      'warning',   'Sent to the company',   'Your phone was sent to the company. We will update this page when it comes back.'],
    'back'      => ['Back from the company', 'bi-box-seam', 'primary',   'Back from the company', 'Your phone is back at the shop. We will tell you when it is ready to collect.'],
    'ready'     => ['Ready',             'bi-check2-circle', 'success',  'Ready for collection',  'Good news! Your phone is ready. Please collect it from the shop.'],
    'delivered' => ['Handed over',       'bi-bag-check',    'success',   'Handed over',           'Your phone has been handed over. Thank you for choosing us.'],
    'declined'  => ['Declined',          'bi-x-circle',     'danger',    'Service declined',      'We are sorry. We are unable to take up this service.'],
];
/** The same for a product under warranty. */
const WARRANTY_STATUS = [
    'requested' => ['New request',       'bi-inbox',        'info',      'Request received',      'We have your warranty request. The shop will check it and get back to you.'],
    'received'  => ['Received',          'bi-box-seam',     'secondary', 'Product received',      'Your product is with us. We will check it soon.'],
    'repairing' => ['Being checked',     'bi-search',       'primary',   'Being checked',         'We are checking your product and its warranty.'],
    'waiting'   => ['Waiting',           'bi-hourglass-split', 'warning', 'Waiting',              'Your claim is waiting for the next step. We will update this page.'],
    'sent'      => ['Sent to the company', 'bi-truck',      'warning',   'Sent to the company',   'Your product was sent to the company under warranty. We will update this page when it comes back.'],
    'back'      => ['Back from the company', 'bi-arrow-return-left', 'primary', 'Back from the company', 'The company has answered. We will tell you when you can collect it.'],
    'ready'     => ['Ready',             'bi-check2-circle', 'success',  'Ready for collection',  'Good news! Your warranty claim is finished. Please collect your product from the shop.'],
    'delivered' => ['Handed over',       'bi-bag-check',    'success',   'Handed over',           'Your product has been handed over. Thank you for choosing us.'],
    'declined'  => ['Declined',          'bi-x-circle',     'danger',    'Warranty claim declined', 'We are sorry. This warranty claim could not be accepted.'],
];
/** Why a service is declined. The customer sees the text. */
const SERVICE_REASONS = [
    'no_part'    => 'The spare part is not available',
    'no_fix'     => 'The fault cannot be repaired',
    'too_costly' => 'The repair would cost more than the phone is worth',
    'water'      => 'The phone has severe water damage',
    'not_ours'   => 'We do not service this model',
    'cancelled'  => 'Cancelled at the customer\'s request',
    'other'      => 'Other reason',
];
const WARRANTY_REASONS = [
    'expired'    => 'The warranty period is over',
    'damage'     => 'This damage is not covered by the warranty',
    'no_fault'   => 'No fault was found',
    'no_bill'    => 'There is no bill or proof of purchase',
    'not_ours'   => 'The product was not bought from us',
    'company'    => 'The company did not accept the claim',
    'cancelled'  => 'Cancelled at the customer\'s request',
    'other'      => 'Other reason',
];
const SERVICE_NEEDS = ['Screen / display', 'Battery', 'Charging problem', 'Speaker / microphone', 'Camera', 'Software / update', 'Water damage', 'Not switching on', 'Network / SIM', 'Buttons / body', 'General check-up', 'Other'];
const WARRANTY_NEEDS = ['Not working', 'Stops after some time', 'Low backup', 'Not charging', 'Physical damage', 'Noise or vibration', 'Leakage', 'Wrong or missing part', 'Other'];
/** The words of the two kinds, for the shop's screens and the customer's pages. */
const SERVICE_WORDS = [
    'phone' => ['menu' => 'Service', 'icon' => 'bi-tools', 'prefix' => 'SRV', 'job' => 'Service job', 'new' => 'New service job', 'thing' => 'Phone', 'your' => 'phone', 'serial' => 'IMEI / serial number', 'need' => 'Service needed',
        'take' => 'Receive phone', 'number' => 'Service number', 'start' => 'Start repair', 'wait' => 'Waiting for parts', 'left' => 'Charger, SIM, back cover',
        'track' => 'Track a service', 'request' => 'Request a service', 'track_h' => 'Track your phone service', 'request_h' => 'Request a phone service', 'steps' => ['received' => ['Received', 'bi-phone'], 'repairing' => ['Repair', 'bi-tools']]],
    'warranty' => ['menu' => 'Warranty', 'icon' => 'bi-shield-check', 'prefix' => 'WAR', 'job' => 'Warranty claim', 'new' => 'New warranty claim', 'thing' => 'Product', 'your' => 'product', 'serial' => 'Serial number', 'need' => 'Problem',
        'take' => 'Receive product', 'number' => 'Claim number', 'start' => 'Being checked', 'wait' => 'Waiting', 'left' => 'Charger, box, warranty card',
        'track' => 'Track a warranty claim', 'request' => 'Claim a warranty', 'track_h' => 'Track your warranty claim', 'request_h' => 'Claim a warranty', 'steps' => ['received' => ['Received', 'bi-box-seam'], 'repairing' => ['Checked', 'bi-search']]],
];
const SERVICE_BRANDS = ['Apple', 'Samsung', 'Vivo', 'Oppo', 'Xiaomi / Redmi', 'Realme', 'OnePlus', 'Motorola', 'Nokia', 'iQOO', 'Poco', 'Google', 'Nothing', 'Infinix', 'Tecno', 'Lava'];
const SERVICE_OPEN = ['requested', 'received', 'repairing', 'waiting', 'sent', 'back', 'ready'];
const SERVICE_WORK = ['received', 'repairing', 'waiting', 'sent', 'back'];   // in the shop's hands: an expected date counts
const SERVICE_MAILS = ['received', 'ready', 'declined'];
const SERVICE_CODE_CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I/L
const SERVICE_PHOTOS_MAX = 8;                    // of one job
const SERVICE_WEB_PHOTOS = 4;                    // … sent with a request on the website
const SERVICE_VIDEO_MAX = 25 * 1024 * 1024;      // our own cap; PHP's limits may be lower
const SERVICE_VIDEO_TYPES = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/3gpp' => '3gp', 'video/webm' => 'webm', 'video/x-m4v' => 'mp4'];
const SERVICE_WEB_PER_HOUR = 5;                  // website requests from one address
const SERVICE_WEB_PER_DAY = 100;                 // … to one shop

/** V075 applied? */
function service_ready(): bool
{
    static $ok = [];
    $k = function_exists('tenant_prefix') ? tenant_prefix() : '';
    if (!isset($ok[$k])) { try { scalar("SELECT 1 FROM service_job_files LIMIT 1"); $ok[$k] = serials_claims_ready(); } catch (PDOException $e) { $ok[$k] = false; } }
    return $ok[$k];
}

/** Settings → Company: warranty claims. By itself on in a mobile phone shop and where every product line has a serial number box. */
function warranty_on(): bool { return serials_ready() && setting('warranty_on', serials_imei() || serials_all_lines() ? '1' : '0') === '1'; }

/** The tracker is there: a mobile phone shop (service) or a shop with warranty claims, after the database update. */
function service_on(): bool { return (serials_imei() || warranty_on()) && service_ready(); }

/** What this shop takes in: 'phone', 'warranty' or both. */
function service_kinds(): array { return array_values(array_filter([serials_imei() ? 'phone' : '', warranty_on() ? 'warranty' : ''])) ?: ['warranty']; }
/** The kind this page or request is about: the first of the shop, until a page says another one it has. */
function service_kind(string $use = ''): string
{
    static $now = '';
    if ($use !== '') $now = $use;
    $all = service_kinds();
    return in_array($now, $all, true) ? $now : $all[0];
}
/** The kind of the admin page being opened: ?kind=, or that of the job ?id=. */
function service_page_kind(): string
{
    $id = is_string($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
    return service_kind($id ? (string) scalar("SELECT kind FROM service_jobs WHERE id = ?", [$id]) : (is_string($_GET['kind'] ?? null) ? $_GET['kind'] : ''));
}
function service_w(string $key, ?string $kind = null): mixed
{
    if ($key === 'serial' && serials_imei()) return SERVICE_WORDS['phone']['serial'];
    if ($key === 'track_h' && count(service_kinds()) > 1) return 'Track your service or warranty claim';   // one page finds both
    return SERVICE_WORDS[$kind ?? service_kind()][$key] ?? '';
}
/** The row of a status in the words of the job's kind. */
function service_status(string $status, ?string $kind = null): array { return (($kind ?? service_kind()) === 'warranty' ? WARRANTY_STATUS : SERVICE_STATUS)[$status] ?? [$status, 'bi-circle', 'secondary', $status, '']; }
function service_reasons(string $kind): array { return $kind === 'warranty' ? WARRANTY_REASONS : SERVICE_REASONS; }
function service_needs(string $kind): array { return $kind === 'warranty' ? WARRANTY_NEEDS : SERVICE_NEEDS; }

function service_code_show(string $code): string { return substr($code, 0, 4) . '-' . substr($code, 4); }

/** A code as typed → the 8 characters, '' when it cannot be one. */
function service_code_norm(string $s): string
{
    $s = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $s));
    return strlen($s) === 8 && strspn($s, SERVICE_CODE_CHARS) === 8 ? $s : '';
}

function service_public_url(string $path): string
{
    require_once __DIR__ . '/seo.php';
    return site_origin() . url($path);
}
function service_track_page(?string $kind = null): string { return ($kind ?? service_kind()) === 'warranty' ? 'track-warranty.php' : 'track-service.php'; }
function service_request_page(?string $kind = null): string { return ($kind ?? service_kind()) === 'warranty' ? 'warranty-request.php' : 'service-request.php'; }
/** The customer pages: [page => words]. In the website's Support menu the words are short, and one page is there to track (it finds every code). */
function service_links(bool $menu = false): array
{
    if (!service_on()) return [];
    $o = [];
    foreach (service_kinds() as $k) {
        if (!$menu || !$o) $o[service_track_page($k)] = $menu ? 'Track' : service_w('track', $k);
        $o[service_request_page($k)] = $menu ? ($k === 'phone' ? 'Service request' : 'Warranty') : service_w('request', $k);
    }
    return $o;
}
/** "Support" of the website's main menu: Track, Contact, Service request, Warranty. $contact: address of the contact part, '' = not shown; $here: the open page. */
function service_support_html(string $contact, string $here = ''): string
{
    $li = []; foreach (service_links(true) as $p => $l) $li[] = '<li><a href="' . url($p) . '"' . ($p === $here ? ' class="here" aria-current="page"' : '') . ">$l</a></li>";
    if ($contact !== '') array_splice($li, 1, 0, ['<li><a href="' . e($contact) . '">Contact</a></li>']);
    return '<li class="has-sub"><button type="button" aria-expanded="false" aria-controls="subSupport"' . ($here !== '' ? ' class="here"' : '') . '>Support<i class="bi bi-chevron-down"></i></button><ul class="sub" id="subSupport">' . implode('', $li) . '</ul></li>';
}
/**
 * The key in the customer's own link (email, WhatsApp): it opens the status at once. A code typed on the page, or a link without
 * the right key, asks for the letters in a picture first, so nobody can try codes by machine.
 */
function service_link_key(string $code): string
{
    require_once __DIR__ . '/captcha.php';
    return substr(hash_hmac('sha256', 'service-link|' . (function_exists('tenant_prefix') ? tenant_prefix() : '') . '|' . $code, captcha_secret()), 0, 20);
}
function service_track_path(string $code, ?string $kind = null): string { return service_track_page($kind) . '?code=' . service_code_show($code) . '&k=' . service_link_key($code); }
function service_track_url(string $code = '', ?string $kind = null): string { return service_public_url($code !== '' ? service_track_path($code, $kind) : service_track_page($kind)); }
function service_request_url(?string $kind = null): string { return service_public_url(service_request_page($kind)); }

function service_device(array $j): string
{
    $b = trim((string) $j['brand']); $m = trim((string) $j['model']);
    return trim(($b !== '' && mb_stripos($m, $b) === false ? "$b " : '') . $m) ?: service_w('thing', $j['kind']);   // "EXIDE 35AH" already says EXIDE
}

/** The WHERE of the jobs a login sees: a limited login its own customers' and those it took in; website requests are open to all. */
function service_scope_sql(array $u): string
{
    if (!party_scoped($u)) return '1=1';
    return '(' . party_sql('customer', 'customer_id') . ' OR created_by = ' . (int) $u['id'] . " OR (customer_id IS NULL AND source = 'web'))";
}

function service_job(int $id, array $u): ?array { return $id ? one("SELECT * FROM service_jobs WHERE id = ? AND " . service_scope_sql($u), [$id]) : null; }

/** Jobs for a list, of one kind or all. $f: '' = open, a status, 'all'; $q: name, phone, code, number, IMEI, model. */
function service_jobs(array $u, string $f = '', string $q = '', int $limit = 300, string $kind = ''): array
{
    $w = [service_scope_sql($u) . service_kind_sql($kind)]; $p = [];
    if (isset(SERVICE_STATUS[$f])) { $w[] = 'status = ?'; $p[] = $f; }
    elseif ($f !== 'all' && $q === '') $w[] = "status IN ('" . implode("','", SERVICE_OPEN) . "')";
    if (($q = trim(mb_substr($q, 0, 60))) !== '') {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $w[] = '(cust_name LIKE ? OR cust_phone LIKE ? OR job_no LIKE ? OR imei LIKE ? OR model LIKE ? OR brand LIKE ? OR bill_no LIKE ? OR track_code = ? OR id IN (SELECT job_id FROM service_claims WHERE job_id IS NOT NULL AND (serial_in LIKE ? OR ref_no LIKE ?)))';
        array_push($p, $like, $like, $like, $like, $like, $like, $like, service_code_norm($q), $like, $like);
    }
    // new requests first, then the phones ready to go, then by age
    return all("SELECT * FROM service_jobs WHERE " . implode(' AND ', $w) . " ORDER BY status = 'requested' DESC, id DESC LIMIT " . (int) $limit, $p);
}

/** Only where the shop has both: a shop with one kind sees all its old jobs in its one list. */
function service_kind_sql(string $kind): string { return isset(SERVICE_WORDS[$kind]) && count(service_kinds()) > 1 ? " AND kind = '$kind'" : ''; }

/** How many jobs in each status: [status => n]. */
function service_counts(array $u, string $kind = ''): array
{
    return array_map('intval', array_column(all("SELECT status, COUNT(*) n FROM service_jobs WHERE " . service_scope_sql($u) . service_kind_sql($kind) . " GROUP BY status"), 'n', 'status'));
}

function service_events(int $jobId): array
{
    return all("SELECT e.*, u.name by_name FROM service_job_events e LEFT JOIN users u ON u.id = e.created_by WHERE e.job_id = ? ORDER BY e.id", [$jobId]);
}

/** The customer with this phone number, when there is exactly one. */
function service_customer_of(?string $phone): ?int
{
    $d = substr(preg_replace('/\D/', '', (string) $phone), -10);
    if (strlen($d) < 10) return null;
    $clean = fn(string $c) => "RIGHT(REPLACE(REPLACE(REPLACE(COALESCE($c, ''), ' ', ''), '-', ''), '+', ''), 10)";
    $r = all("SELECT id FROM customers WHERE active = 1 AND ({$clean('phone')} = ? OR {$clean('whatsapp')} = ?) LIMIT 2", [$d, $d]);
    return count($r) === 1 ? (int) $r[0]['id'] : null;
}

/** The fields of a job from a form, checked. Throws a readable message. */
function service_clean(array $in, bool $web = false, ?string $kind = null): array
{
    $kind ??= service_kind(); $war = $kind === 'warranty';
    $o = []; $bad = [];
    $take = function (string $k, array $r) use (&$o, &$bad) { [$o[$k], $e] = $r; if ($e) $bad[] = $e; };
    $take('cust_name', v_text($in['cust_name'] ?? '', 'Name', 150, true));
    $take('cust_phone', v_phone($in['cust_phone'] ?? ''));
    if (!$o['cust_phone'] && !$bad) $bad[] = 'Phone is required.';
    $take('cust_email', v_email($in['cust_email'] ?? ''));
    if ($web && !$o['cust_email']) $bad[] = 'Email is required: we send the updates there.';
    $take('brand', v_text($in['brand'] ?? '', 'Brand', 60, $web && !$war));
    $take('model', v_text($in['model'] ?? '', $war ? 'Product' : 'Model', $war ? 180 : 100, true));
    $take('service_need', v_text($in['service_need'] ?? '', service_w('need', $kind), 200, true));
    $take('comments', v_text($in['comments'] ?? '', 'Comments', 2000));
    if ($war) {
        $sn = serials_parse((string) ($in['imei'] ?? ''));
        if (count($sn) > 1) $bad[] = 'Enter one serial number. Another product is another claim.';
        $o['imei'] = $sn[0] ?? null;
        $take('bill_no', v_text($in['bill_no'] ?? '', 'Bill number', 40));
        $take('sold_on', v_date($in['sold_on'] ?? '', 'Date of purchase', false, 20));
        if (!$web) {
            $take('warranty_until', v_date($in['warranty_until'] ?? '', 'Warranty until', true, 20));
            $it = (int) ($in['item_id'] ?? 0);
            $o['item_id'] = $it && item_allowed($it) && scalar("SELECT 1 FROM items WHERE id = ?", [$it]) ? $it : null;
        }
    }
    $im = $war ? '' : strtoupper(preg_replace('/[\s-]+/', '', (string) ($in['imei'] ?? '')));
    if ($im !== '' && !preg_match('/^[A-Z0-9]{4,40}$/', $im)) $bad[] = 'IMEI / serial number: letters and digits only.';
    elseif (preg_match('/^\d{15}$/', $im) && !imei_ok($im)) $bad[] = 'This IMEI is not right. Check the 15 digits.';
    if (!$war) $o['imei'] = $im !== '' ? $im : null;
    if (!$web) {
        $take('accessories', v_text($in['accessories'] ?? '', 'Accessories', 200));
        $take('staff_note', v_text($in['staff_note'] ?? '', 'Private note', 1000));
        [$n, $e] = v_amount($in['estimate'] ?? '', 'Estimate');
        if ($e) $bad[] = $e;
        $o['estimate'] = $n > 0 ? $n : null;
        $d = trim((string) ($in['promised_on'] ?? ''));
        if ($d !== '' && !(preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) $bad[] = 'Expected date: choose a date.';
        $o['promised_on'] = $d !== '' ? $d : null;
    }
    if ($bad) throw new RuntimeException(implode(' ', array_slice($bad, 0, 3)));
    return $o;
}

/**
 * A new job. $x: source, status, customer_id, created_by, client_uuid, ip_hash. The same client_uuid again = the job saved before.
 * Returns [id, new?].
 */
function service_add(array $fields, array $x = []): array
{
    $uuid = preg_match('/^[A-Za-z0-9-]{8,40}$/', (string) ($x['client_uuid'] ?? '')) ? (string) $x['client_uuid'] : null;
    $was = fn() => $uuid ? (int) scalar("SELECT id FROM service_jobs WHERE client_uuid = ?", [$uuid]) : 0;
    if ($id = $was()) return [$id, false];
    $status = $x['status'] ?? 'received';
    $kind = $x['kind'] ?? service_kind();
    if ($kind === 'warranty' && $status !== 'requested') $fields = warranty_fill($fields);
    $row = $fields + ['kind' => $kind, 'source' => $x['source'] ?? 'shop', 'status' => $status, 'customer_id' => ($x['customer_id'] ?? null) ?: service_customer_of($fields['cust_phone']),
        'client_uuid' => $uuid, 'ip_hash' => $x['ip_hash'] ?? null, 'created_by' => $x['created_by'] ?? null, 'received_at' => $status === 'requested' ? null : date('Y-m-d H:i:s')];
    for ($try = 1; ; $try++) {   // two at the same moment: the second takes the next number
        $row['track_code'] = '';
        for ($i = 0; $i < 8; $i++) $row['track_code'] .= SERVICE_CODE_CHARS[random_int(0, strlen(SERVICE_CODE_CHARS) - 1)];
        $row['job_no'] = next_doc_no('service_jobs', 'job_no', service_w('prefix', $kind));
        try {
            return [in_tx(function () use ($row, $status) {
                $id = (int) insert('service_jobs', $row);
                insert('service_job_events', ['job_id' => $id, 'status' => $status, 'created_by' => $row['created_by']]);
                return $id;
            }), true];
        } catch (PDOException $e) {
            if ($id = $was()) return [$id, false];
            if (($e->errorInfo[1] ?? 0) !== 1062 || $try >= 6) throw $e;
        }
    }
}

/** What a job in this status may become (a wrong tap can be put right; a phone in the shop never goes back to "request"). */
function service_next(string $status): array
{
    return array_values(array_diff(array_keys(SERVICE_STATUS), ['requested', 'sent', 'back', $status]));
}

/**
 * Change the status. $o: note (the customer sees it), reason + reason_note (declined), from (the status the person saw), user.
 * Returns the job as it is now. No email here: service_notify().
 */
function service_set_status(int $id, string $to, array $o = []): array
{
    return in_tx(function () use ($id, $to, $o) {
        $j = one("SELECT * FROM service_jobs WHERE id = ? FOR UPDATE", [$id]);
        if (!$j) throw new RuntimeException('Service job not found.');
        if (($o['from'] ?? '') !== '' && $o['from'] !== $j['status']) throw new RuntimeException('This job was changed in the meantime: it is now "' . service_status($j['status'], $j['kind'])[0] . '". Look at it again.');
        if (!in_array($to, service_next($j['status']), true)) throw new RuntimeException('Choose the new status.');
        $note = mb_substr(trim((string) ($o['note'] ?? '')), 0, 500) ?: null;
        $set = ['status' => $to, 'reason' => null, 'reason_note' => null];
        if ($to === 'declined') {
            $r = (string) ($o['reason'] ?? '');
            if (!isset(service_reasons($j['kind'])[$r])) throw new RuntimeException('Choose a reason for the customer.');
            if ($r === 'other' && $note === null) throw new RuntimeException('Type the reason for the customer.');
            $set = ['reason' => $r, 'reason_note' => $note] + $set;
            $note = null;   // shown as the reason
        } elseif (!$j['received_at']) {
            $set['received_at'] = date('Y-m-d H:i:s');
            if ($j['kind'] === 'warranty') $set += warranty_accept($j);   // what the shop's own records say about it
        }
        update('service_jobs', $set, 'id = :id', ['id' => $id]);
        insert('service_job_events', ['job_id' => $id, 'status' => $to, 'note' => $note, 'created_by' => $o['user'] ?? null]);
        return one("SELECT * FROM service_jobs WHERE id = ?", [$id]);
    });
}

/** The reason as the customer reads it: [reason, own words]. */
function service_reason(array $j): array
{
    $r = (string) $j['reason']; $n = trim((string) $j['reason_note']);
    $all = service_reasons($j['kind']);
    if ($r === 'other') return [$n !== '' ? $n : $all['other'], ''];
    return [$all[$r] ?? '', $n];
}

/** Title and text for the customer; a cancelled job and a phone still in the shop read differently. */
function service_words(array $j): array
{
    [, , , $title, $text] = service_status($j['status'], $j['kind']); $war = $j['kind'] === 'warranty';
    if ($j['status'] === 'declined') {
        if ($j['reason'] === 'cancelled') { $title = $war ? 'Claim cancelled' : 'Service cancelled'; $text = 'This ' . ($war ? 'claim' : 'service') . ' was cancelled at your request.'; }
        if ($j['received_at']) $text .= ' Please collect your ' . service_w('your', $j['kind']) . ' from the shop.';
    }
    return [$title, $text];
}

// ------------------------------------------------------------------ the emails

/** Does this step tell the customer, and was it told already? */
function service_mail_due(array $j): bool { return in_array($j['status'], SERVICE_MAILS, true) && $j['cust_email'] && !$j['mailed_' . $j['status']]; }

/** Send the email of the job's status, once ($again = the shop asked for it). Returns null = nothing to send, true = sent, or the problem. */
function service_notify(int $id, bool $again = false): bool|string|null
{
    require_once __DIR__ . '/mailer.php';
    $j = one("SELECT * FROM service_jobs WHERE id = ?", [$id]);
    if (!$j || !in_array($j['status'], SERVICE_MAILS, true) || !$j['cust_email']) return null;
    $col = 'mailed_' . $j['status'];
    // taken first: two taps at the same moment send one email
    if (!$again && q("UPDATE service_jobs SET $col = NOW() WHERE id = ? AND $col IS NULL", [$id])->rowCount() === 0) return null;
    [$subject, $text, $html] = service_mail($j);
    $c = ['MAIL_FROM_NAME' => company_name()];
    foreach (['MAIL_FROM', 'MAIL_SMTP_HOST', 'MAIL_SMTP_PORT', 'MAIL_SMTP_USER', 'MAIL_SMTP_PASS'] as $k) if (defined($k)) $c[$k] = constant($k);
    $mine = trim((string) setting('company_email', ''));
    if (filter_var($mine, FILTER_VALIDATE_EMAIL)) $c['MAIL_REPLY_TO'] = $mine;   // the customer's answer reaches the shop
    $err = '';
    if (send_mail((string) $j['cust_email'], $subject, $text, $html, $c, $err)) {
        if ($again) q("UPDATE service_jobs SET $col = NOW() WHERE id = ?", [$id]);
        return true;
    }
    if (!$again) q("UPDATE service_jobs SET $col = NULL WHERE id = ?", [$id]);
    return 'The email could not be sent. Check the address and send it again, or share the message on WhatsApp.';
}

/** The facts of a job for the email and the tracking page: label => value. What the shop's records say shows only after it took the product in. */
function service_facts(array $j): array
{
    $war = $j['kind'] === 'warranty'; $in = $j['status'] !== 'requested' && $j['received_at'];
    $f = ['Tracking code' => service_code_show($j['track_code']), service_w('number', $j['kind']) => $j['job_no'], service_w('thing', $j['kind']) => service_device($j)];
    if ($war && $j['imei']) $f['Serial number'] = $j['imei'];
    $f[service_w('need', $j['kind'])] = $j['service_need'];
    if ($war && $in && $j['warranty_until']) $f['Warranty until'] = date('d M Y', strtotime($j['warranty_until']));
    if ($new = one("SELECT serial_in FROM service_claims WHERE job_id = ? AND outcome = 'replaced' ORDER BY id DESC LIMIT 1", [$j['id']])) $f['New serial number'] = $new['serial_in'];
    if ($j['status'] !== 'declined') {
        if ((float) $j['estimate'] > 0) $f['Estimated cost'] = inr($j['estimate']);
        if ($j['promised_on'] && in_array($j['status'], SERVICE_WORK, true)) $f['Expected by'] = date('d M Y', strtotime($j['promised_on']));
    }
    return $f;
}

/** The email of the job's status: [subject, plain text, HTML]. */
function service_mail(array $j): array
{
    require_once __DIR__ . '/mail_design.php';
    require_once __DIR__ . '/site.php';
    $shop = company_name(); $phone = trim((string) setting('company_phone', '')); $addr = trim(preg_replace('/\s+/', ' ', (string) setting('company_address', '')));
    $dev = service_device($j); $link = service_track_url($j['track_code'], $j['kind']);
    $war = $j['kind'] === 'warranty'; $the = service_w('your', $j['kind']);
    [$title, $says] = service_words($j);
    $facts = service_facts($j);
    if ($j['status'] === 'received') {
        $subject = "We have received your $dev | " . service_code_show($j['track_code']);
        $lead = "Thank you for choosing $shop. Your $the is with us and " . ($war ? 'your warranty claim' : 'its service') . " is registered. Use the button below to see its status at any time.";
    } elseif ($j['status'] === 'ready') {
        $subject = "Your $dev is ready for collection | " . service_code_show($j['track_code']);
        $lead = "Good news! " . ($war ? 'Your warranty claim is finished.' : 'Your phone is ready.') . " Please collect it from $shop at a time that suits you, and bring your tracking code with you.";
    } else {
        $subject = ($j['reason'] === 'cancelled' ? ($war ? 'Your warranty claim was cancelled' : 'Your service was cancelled') : 'About the ' . ($war ? 'warranty claim' : 'service') . " of your $dev") . ' | ' . service_code_show($j['track_code']);
        $lead = $says;
        [$r, $own] = service_reason($j);
        $facts = ['Reason' => $r] + ($own !== '' ? ['Note from the shop' => $own] : []) + $facts;
    }
    $note = (string) (one("SELECT note FROM service_job_events WHERE job_id = ? ORDER BY id DESC LIMIT 1", [$j['id']])['note'] ?? '');
    if ($note !== '') $facts = ['Note from the shop' => $note] + $facts;
    $end = $j['status'] === 'declined' ? 'We are sorry for the trouble and hope to help you another time.' : 'You can reply to this email if you have a question.';
    if ($j['status'] !== 'declined' && !filter_var(trim((string) setting('company_email', '')), FILTER_VALIDATE_EMAIL)) $end = $phone !== '' ? 'For any question, please call us.' : '';
    $why = "You received this email because a " . ($war ? 'warranty claim' : 'phone service') . " was registered at $shop with this address.";

    $text = "Dear {$j['cust_name']},\n\n$lead\n\n";
    foreach ($facts as $k => $v) $text .= "$k: $v\n";
    $text .= "\nSee the status: $link\n" . ($end !== '' ? "\n$end\n" : '') . "\n$shop" . ($phone !== '' ? "\nPhone: $phone" : '') . ($addr !== '' ? "\n$addr" : '') . "\n\n$why";

    // the shop's own look: its logo, name and website colour
    $p = site_color(site_content()['theme']['primary'] ?? '', '#0061c3');
    [$R, $G, $B] = array_map('hexdec', str_split(ltrim($p, '#'), 2));
    $on = ($R * 299 + $G * 587 + $B * 114) / 1000 > 150 ? '#111827' : '#ffffff';
    $tone = $j['status'] === 'declined' ? '#b42318' : ($j['status'] === 'ready' ? '#067647' : '#0f3d7a');
    $soft = $j['status'] === 'declined' ? '#fef3f2' : ($j['status'] === 'ready' ? '#ecfdf3' : '#eff6ff');
    $rel = company_logo_url();
    $logo = $rel ? (preg_match('#^https?://#', $rel) ? $rel : service_origin() . $rel) : '';
    $F = "font-family:Arial,Helvetica,sans-serif;";
    $rows = '';
    foreach ($facts as $k => $v) $rows .= '<tr><td valign="top" width="38%" style="padding:11px 12px 11px 0;border-bottom:1px solid #e6eaf0;' . $F . 'font-size:14px;line-height:1.5;color:#5b6475">' . e($k)
        . '</td><td valign="top" style="padding:11px 0;border-bottom:1px solid #e6eaf0;' . $F . 'font-size:15px;line-height:1.5;color:#0f172a;font-weight:bold;word-break:break-word">' . e($v) . '</td></tr>';
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f1f4f9"><div style="display:none;max-height:0;overflow:hidden;opacity:0">' . e($says) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f1f4f9"><tr><td align="center" style="padding:28px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden">'
        . '<tr><td height="5" bgcolor="' . $p . '" style="height:5px;font-size:0;line-height:0;background:' . $p . '">&nbsp;</td></tr>'
        . '<tr><td style="padding:22px 28px 0"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . ($logo !== '' ? '<td valign="middle" style="padding-right:12px"><img src="' . e($logo) . '" height="44" alt="" style="display:block;border:0;height:44px;width:auto;max-width:140px"></td>' : '')
        . '<td valign="middle" style="' . $F . 'font-size:18px;line-height:1.3;font-weight:bold;color:#0f172a">' . e($shop) . '</td></tr></table></td></tr>'
        . '<tr><td style="padding:24px 28px 8px"><span style="display:inline-block;background:' . $soft . ';color:' . $tone . ';border-radius:20px;padding:6px 14px;' . $F . 'font-size:13px;line-height:1.3;font-weight:bold">' . e($title) . '</span>'
        . '<h1 style="margin:16px 0 14px;' . $F . 'font-size:24px;line-height:1.3;color:#0f172a">Dear ' . e($j['cust_name']) . ',</h1>'
        . '<p style="margin:0 0 20px;' . $F . 'font-size:16px;line-height:1.6;color:#3b4557">' . e($lead) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;border-top:1px solid #e6eaf0">' . $rows . '</table>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 22px"><tr><td align="center" bgcolor="' . $p . '" style="background:' . $p . ';border-radius:8px"><a href="' . e($link) . '" style="display:inline-block;padding:14px 26px;' . $F . 'font-size:16px;line-height:1.3;font-weight:bold;color:' . $on . ';text-decoration:none">See the status</a></td></tr></table>'
        . ($end !== '' ? '<p style="margin:0 0 20px;' . $F . 'font-size:15px;line-height:1.6;color:#3b4557">' . e($end) . '</p>' : '') . '</td></tr>'
        . '<tr><td bgcolor="#f8fafc" style="background:#f8fafc;border-top:1px solid #e6eaf0;padding:20px 28px;' . $F . 'font-size:14px;line-height:1.6;color:#5b6475"><strong style="color:#0f172a">' . e($shop) . '</strong>'
        . ($phone !== '' ? '<br><a href="tel:' . e(preg_replace('/[^+0-9]/', '', $phone)) . '" style="color:#5b6475;text-decoration:none">' . e($phone) . '</a>' : '') . ($addr !== '' ? '<br>' . e($addr) : '') . '</td></tr></table>'
        . '<p style="max-width:560px;margin:18px auto 0;' . $F . 'font-size:12px;line-height:1.6;color:#6b7688">' . e($why) . '</p></td></tr></table></body></html>';
    return [$subject, $text, $html];
}

function service_origin(): string { require_once __DIR__ . '/seo.php'; return site_origin(); }

/** The same news for WhatsApp, when the shop shares it by hand. */
function service_wa_text(array $j): string
{
    [$title, $says] = service_words($j);
    $t = "Dear {$j['cust_name']},\n$says\n\n*$title*\n" . service_w('thing', $j['kind']) . ': ' . service_device($j) . "\n" . ($j['kind'] === 'warranty' ? 'Problem' : 'Service') . ": {$j['service_need']}\nTracking code: " . service_code_show($j['track_code']);
    if ($j['status'] === 'declined') { [$r, $own] = service_reason($j); $t .= "\nReason: $r" . ($own !== '' ? "\n$own" : ''); }
    return $t . "\n\nSee the status: " . service_track_url($j['track_code'], $j['kind']) . "\n\n" . company_name();
}

// ------------------------------------------------------------------ photos and the video

/** The biggest video this server takes, in bytes ($room = kept free for photos in the same post). */
function service_video_max(int $room = 0): int
{
    $up = ini_parse_quantity(ini_get('upload_max_filesize') ?: '2M') ?: PHP_INT_MAX;
    $post = ini_parse_quantity(ini_get('post_max_size') ?: '8M') ?: PHP_INT_MAX;
    return max(1048576, (int) min(SERVICE_VIDEO_MAX, $up, $post - $room));
}

function service_dir(): string { return rtrim(BILL_STORAGE_DIR, '/') . '/service'; }

function service_files(int $jobId): array { return all("SELECT id, kind, title, mime, bytes, created_at FROM service_job_files WHERE job_id = ? ORDER BY id", [$jobId]); }

/** One photo or video from a file. Throws a readable message. */
function service_file_add(int $jobId, string $tmp, string $name, ?int $userId): int
{
    if (!is_file($tmp) || filesize($tmp) === 0) throw new RuntimeException('The file did not arrive. Try again.');
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $row = ['job_id' => $jobId, 'title' => mb_substr(basename($name), 0, 150), 'created_by' => $userId];
    $n = fn(string $kind) => (int) scalar("SELECT COUNT(*) FROM service_job_files WHERE job_id = ? AND kind = ?", [$jobId, $kind]);
    if (str_starts_with($mime, 'image/')) {
        if ($n('photo') >= SERVICE_PHOTOS_MAX) throw new RuntimeException('At most ' . SERVICE_PHOTOS_MAX . ' photos can be added.');
        $f = party_file_jpeg($tmp);
        return (int) insert('service_job_files', $row + ['kind' => 'photo', 'mime' => 'image/jpeg', 'bytes' => strlen($f['data']), 'data' => $f['data']]);
    }
    if (!isset(SERVICE_VIDEO_TYPES[$mime])) throw new RuntimeException('Only photos (JPG, PNG, WEBP) and videos (MP4, MOV, 3GP, WEBM) can be added.');
    if ($n('video') >= 1) throw new RuntimeException('Only one video can be added.');
    if (filesize($tmp) > SERVICE_VIDEO_MAX) throw new RuntimeException('The video is too big (over ' . (SERVICE_VIDEO_MAX >> 20) . ' MB).');
    if (!is_dir(service_dir()) && !@mkdir(service_dir(), 0750, true) && !is_dir(service_dir())) throw new RuntimeException('The video could not be saved on this server.');
    $disk = $jobId . '_' . bin2hex(random_bytes(12)) . '.' . SERVICE_VIDEO_TYPES[$mime];
    if (!@copy($tmp, service_dir() . '/' . $disk)) throw new RuntimeException('The video could not be saved on this server.');
    @chmod(service_dir() . '/' . $disk, 0640);
    return (int) insert('service_job_files', $row + ['kind' => 'video', 'mime' => $mime === 'video/x-m4v' ? 'video/mp4' : $mime, 'bytes' => filesize($tmp), 'disk_name' => $disk]);
}

function service_file_drop(int $jobId, int $fileId): bool
{
    $f = one("SELECT disk_name FROM service_job_files WHERE id = ? AND job_id = ?", [$fileId, $jobId]);
    if (!$f) return false;
    q("DELETE FROM service_job_files WHERE id = ?", [$fileId]);
    if ($f['disk_name']) @unlink(service_dir() . '/' . basename($f['disk_name']));
    return true;
}

/** Shows a photo or plays the video (parts of it, as players ask for). */
function service_file_out(int $jobId, int $fileId, bool $thumb = false): never
{
    while (ob_get_level()) ob_end_clean();
    $f = one("SELECT * FROM service_job_files WHERE id = ? AND job_id = ?", [$fileId, $jobId]);
    $path = $f && $f['disk_name'] ? service_dir() . '/' . basename($f['disk_name']) : '';
    if (!$f || ($path !== '' && !is_file($path))) { http_response_code(404); exit('Not found'); }
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=600');
    if ($path === '') {
        $d = bill_file_jpeg_bytes((string) $f['data'], $thumb);
        header('Content-Type: image/jpeg'); header('Content-Length: ' . strlen($d));
        exit($d);
    }
    $size = (int) filesize($path); $a = 0; $b = $size - 1;
    header('Content-Type: ' . $f['mime']); header('Accept-Ranges: bytes'); header('Content-Disposition: inline; filename="video.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $a = max(0, $size - (int) $m[2]);
        else { $a = (int) $m[1]; if ($m[2] !== '') $b = min($b, (int) $m[2]); }
        if ($a > $b) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206); header("Content-Range: bytes $a-$b/$size");
    }
    header('Content-Length: ' . ($b - $a + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
    set_time_limit(0);
    $h = fopen($path, 'rb'); fseek($h, $a);
    for ($left = $b - $a + 1; $left > 0 && !feof($h) && !connection_aborted(); $left -= 65536) { echo fread($h, min(65536, $left)); flush(); }
    exit;
}

/** A wrong or unwanted entry: only a request not taken in, or by an admin. */
function service_can_delete(array $j, array $u): bool { return can('service.manage') && ($u['role'] === 'admin' || $j['status'] === 'requested'); }

function service_delete(int $id): void
{
    foreach (service_files($id) as $f) service_file_drop($id, (int) $f['id']);
    in_tx(function () use ($id) {
        q("DELETE FROM service_job_events WHERE job_id = ?", [$id]);
        q("UPDATE service_claims SET job_id = NULL WHERE job_id = ?", [$id]);   // what went to the company stays on its own list
        q("DELETE FROM service_jobs WHERE id = ?", [$id]);
    });
}

// ------------------------------------------------------------------ requests from the website

function service_ip_hash(): string { return sha1('service|' . DB_NAME . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '')); }

/** Too many requests from this address, or today? A readable message, or ''. */
function service_web_limit(): string
{
    $phone = trim((string) setting('company_phone', ''));
    $call = $phone !== '' ? " Please call us: $phone." : ' Please try again later.';
    if ((int) scalar("SELECT COUNT(*) FROM service_jobs WHERE ip_hash = ? AND created_at > NOW() - INTERVAL 1 HOUR", [service_ip_hash()]) >= SERVICE_WEB_PER_HOUR) return 'Many requests came from your connection.' . $call;
    if ((int) scalar("SELECT COUNT(*) FROM service_jobs WHERE source = 'web' AND created_at > NOW() - INTERVAL 1 DAY") >= SERVICE_WEB_PER_DAY) return 'We cannot take more online requests today.' . $call;
    return '';
}

/** Tell the shop's admins (bell and phone notification) about a request from the website. */
function service_tell_shop(array $j): void
{
    try {
        require_once __DIR__ . '/app_messages.php';
        if (!appmsg_ready()) return;
        $to = array_map('intval', array_column(all("SELECT id FROM users WHERE active = 1 AND role = 'admin'"), 'id'));
        if ($to) appmsg_create(($j['kind'] === 'warranty' ? 'New warranty request: ' : 'New service request: ') . service_device($j), $j['cust_name'] . ' · ' . $j['cust_phone'] . "\n" . $j['service_need'] . ($j['comments'] ? "\n" . mb_substr((string) $j['comments'], 0, 300) : '')
            . "\n\nOpen " . service_w('menu', $j['kind']) . ' to accept or decline it.', null, $to, ['name' => service_w('menu', $j['kind']) . ' request']);
    } catch (Throwable $e) { error_log('service_tell_shop: ' . $e->getMessage()); }
}

require_once __DIR__ . '/warranty.php';
