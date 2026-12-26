<?php
/**
 * API of the Android app (mobile/ in this repo). One file, ?a=<action>. JSON in (body) and JSON out.
 *
 * Sign-in: POST a=login {username, password, device} -> {token, shop, user, edition, perms}. Every other call sends
 * the token in the X-Auth-Token header (Authorization: Bearer also works). There is no session cookie here
 * (MOBILE_API stops includes/auth.php from starting one); the token's user is put into $_SESSION for this request
 * only, so can() / current_user() / move_stock() work exactly as on the web: same roles, same edition rules.
 * Privilege "mobile.use" (Settings → Roles) decides who may use the app at all.
 *
 * Bill / statement PDFs open in the phone's browser through a signed link (a=pdf_link -> a=pdf&…&sig=), valid 10 min.
 */
define('MOBILE_API', true);
define('LICENCE_NO_GUARD', true);   // the lock is answered below as JSON, not as the "under construction" page
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/credit_notes.php';
require_once __DIR__ . '/../../includes/books.php';   // + money_accounts.php: the account of a payment (V072)
require_once __DIR__ . '/../../includes/customer_ledger.php';
require_once __DIR__ . '/../../includes/party_files.php';     // customer's shop photo + location
require_once __DIR__ . '/../../includes/bill_files.php';      // photos on a bill (warranty card …)
require_once __DIR__ . '/../../includes/reminder_files.php';  // photos and PDFs with a reminder (the cheque …)
require_once __DIR__ . '/../../includes/payment_files.php';   // photos with a payment (signed receipt, G-Pay screenshot …)
require_once __DIR__ . '/../../includes/serials.php';         // battery … serial numbers (items.has_serial)
require_once __DIR__ . '/../../includes/daily_brief.php';
require_once __DIR__ . '/../../includes/user_profile.php';   // V058: profile, ID card, app lock from the website
require_once __DIR__ . '/../../includes/mobile_settings.php';   // app 1.39: Settings like the website (licence, company, messages, categories, users)
require_once __DIR__ . '/../../includes/mobile_home.php';    // app 1.56: tile reports, settling reminders, quotations, product page
require_once __DIR__ . '/../../includes/mobile_service.php'; // app 1.79: phones for service and labels (svc_*, label_*), mobile phone shops
require_once __DIR__ . '/../../includes/mobile_orders.php';  // app 1.49: order sheets for suppliers (os_*, orders, order)
require_once __DIR__ . '/../../includes/mobile_route.php';   // route collection phase 2: rc_* actions of a route user (V062)
require_once __DIR__ . '/../../includes/wa_messages.php';   // the texts sent on WhatsApp, part by part
require_once __DIR__ . '/../../includes/send_lang.php';   // English / தமிழ் for what is sent to customers   // customers_sql(), suppliers_sql(), the morning brief, own reminders

header('Access-Control-Allow-Origin: *');   // token in a header, never a cookie: no other site can use a visitor's login
header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const MOBILE_FAILS_MAX = 10;        // wrong passwords per address …
const MOBILE_FAILS_MINUTES = 15;    // … in this many minutes
const MOBILE_PDF_MINUTES = 10;      // signed PDF links stay valid this long
/** Where the newest app is described (version, file, size, notes) — the one download place (app 1.28 in-app update). */
defined('APP_LATEST_INFO_URL') || define('APP_LATEST_INFO_URL', 'https://codewemedia.com/downloads/billora?info=1');
/** Privileges the app looks at (shows / hides screens and buttons). */
const MOBILE_PERMS = ['dashboard.view', 'bills.view', 'bills.create', 'bills.edit', 'customers.view', 'customers.create', 'customers.edit', 'payments.receive',
                      'purchases.view', 'suppliers.view', 'items.view', 'items.adjust', 'items.edit', 'items.cost', 'settings.company',
                      'suppliers.create', 'suppliers.edit', 'purchases.create', 'items.create', 'purchases.edit', 'purchases.delete',
                      'reminders.view', 'reminders.send', 'suppliers.pay', 'purchases.scan',
                      'expenses.view', 'expenses.add', 'reports.view', 'mobile.reports',   // app 1.32: every screen follows the role
                      'books.view', 'books.manage',   // app 1.35: Cash & Bank (day open / close, loans)
                      'creditnotes.view', 'creditnotes.create', 'purchases.return', 'purchases.returns_view',   // app 1.36: returns
                      'purchases.orders',   // app 1.49: order sheets
                      'quotes.view', 'quotes.create', 'quotes.convert',   // app 1.56: quotation, proforma, challan from the Bill button
                      'bills.delete', 'payments.delete'];   // app 1.77: the lessons Cancel a bill and Delete a payment

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
function fail(string $msg, int $code = 400): never { out(['ok' => false, 'error' => $msg], $code); }

/**
 * Delete from the app = a request (includes/delete_requests.php, V045): null when this user may not ask (or the
 * website is not updated yet), else ['pending' => null | {id, at, by, reason}] — the app shows "Ask to delete" or
 * "Delete requested · waiting for review".
 */
function mobile_del(string $kind, int $id): ?array
{
    require_once APP_ROOT . '/includes/delete_requests.php';
    if (!delreq_can_ask($kind)) return null;
    $d = delreq_pending($kind, $id);
    return ['pending' => $d ? ['id' => (int) $d['id'], 'at' => $d['requested_at'], 'by' => $d['asked_by'], 'reason' => $d['reason']] : null,
            'direct' => $kind !== 'purchase'];   // app 1.14+: only a purchase waits for review; the rest is deleted (or hidden when used) at once
}

/** Who may see / delete this record from the app (limited logins: only their own parties). */
function mobile_del_guard(string $kind, int $rid): void
{
    if ($kind === 'customer' || $kind === 'supplier') party_guard($kind, $rid);
    if ($kind === 'purchase') party_guard_purchase(one("SELECT * FROM purchases WHERE id = ?", [$rid]) ?: null);
    if ($kind === 'bill' && ($b = one("SELECT * FROM invoices WHERE id = ?", [$rid]))) party_guard_bill($b);
    if ($kind === 'quote') fail('Delete it on the website.');
    if ($kind === 'cpay') party_guard('customer', (int) scalar("SELECT customer_id FROM customer_payments WHERE id = ?", [$rid]));
    if ($kind === 'spay') party_guard('supplier', (int) scalar("SELECT supplier_id FROM supplier_payments WHERE id = ?", [$rid]));
}

/** May this payment be changed from the app? null = no right; ['locked' => why, 'bills' => bills it can be against]. */
function mobile_pay_edit(string $kind, int $id): ?array
{
    require_once APP_ROOT . '/includes/payment_edit.php';
    if (!payments_can_edit()) return null;
    if ($kind === 'cpay') {
        $p = one("SELECT * FROM customer_payments WHERE id = ?", [$id]);
        if (!$p) return null;
        $bills = (float) $p['amount'] < 0 ? [] : all("SELECT i.id, i.invoice_no no, i.invoice_date date,
                ROUND(i.total - i.paid_amount - COALESCE((SELECT SUM(amount) FROM customer_payments cp WHERE cp.invoice_id = i.id AND cp.id <> ?), 0), 2) AS due
             FROM invoices i WHERE i.customer_id = ? AND (i.status <> 'paid' OR i.id = ?) ORDER BY i.invoice_date DESC, i.id DESC LIMIT 60", [$id, $p['customer_id'], (int) $p['invoice_id']]);
        return ['locked' => customer_payment_locked($p), 'acc' => pay_account_of('customer_payments', $p), 'out' => (float) $p['amount'] < 0,
                'bills' => array_map(fn($b) => ['id' => (int) $b['id'], 'no' => $b['no'], 'date' => $b['date'], 'due' => fnum($b['due'])], $bills)];
    }
    $p = one("SELECT * FROM supplier_payments WHERE id = ?", [$id]);
    if (!$p) return null;
    $bills = (float) $p['amount'] < 0 ? [] : all("SELECT p.id, p.bill_no no, p.bill_date date,
            ROUND(p.total - p.paid_amount - COALESCE((SELECT SUM(r.total) FROM purchase_returns r WHERE r.purchase_id = p.id), 0) + IF(p.id = ?, ?, 0), 2) AS due
         FROM purchases p WHERE p.supplier_id = ? HAVING due > 0.5 OR id = ? ORDER BY p.bill_date DESC, p.id DESC LIMIT 60",
        [(int) $p['purchase_id'], (float) $p['amount'], $p['supplier_id'], (int) $p['purchase_id']]);
    return ['locked' => supplier_payment_locked($p), 'acc' => pay_account_of('supplier_payments', $p), 'out' => (float) $p['amount'] > 0,
            'bills' => array_map(fn($b) => ['id' => (int) $b['id'], 'no' => $b['no'] ?: 'No bill no.', 'date' => $b['date'], 'due' => fnum($b['due'])], $bills)];
}

/** JSON body (the app) or form fields. */
function in(string $k, $default = '')
{
    static $body = null;
    if ($body === null) {
        $j = json_decode((string) file_get_contents('php://input'), true);
        $body = is_array($j) ? $j : [];
    }
    return $body[$k] ?? $_POST[$k] ?? $_GET[$k] ?? $default;
}

function mobile_ready(): bool
{
    // a database hiccup is not "signed out": answer "busy" (503) so the phone keeps its sign-in (2026-12-07: a short DB error logged the app out)
    try { return (bool) all("SHOW TABLES LIKE 'mobile_tokens'"); }
    catch (Throwable $e) { error_log('mobile: database not reachable — ' . substr($e->getMessage(), 0, 200)); fail('The shop\'s server is busy — try again in a minute.', 503); }
}

function mobile_need(string $perm): void
{
    if (can($perm)) return;
    fail(edition_denies($perm) ? perm_label($perm) . ' is not in the ' . edition_label() . ' edition.'
                               : 'Not allowed for your login: ' . perm_label($perm) . '. Ask the admin.', 403);
}

/** This copy's address as the phone sees it, e.g. https://shop.example.com/ */
function self_base(): string
{
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'
          || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;
}
function abs_url(?string $rel): ?string
{
    if (!$rel) return null;
    return self_base() . ltrim(substr($rel, strlen(BASE_URL) - 1), '/');   // url() gives BASE_URL + path
}

function licence_json_block(): void
{
    $s = licence_state();
    if (!$s['locked']) return;
    // the app shows a lock screen with a button that opens the activation page in the phone's browser
    out(['ok' => false, 'locked' => true, 'activate_url' => self_base() . 'activate.php', 'can_key' => true,
         'error' => $s['status'] === 'expired' ? (multi_company() ? 'Your ' . trial_days() . '-day free trial is over. Enter a licence key on the website to continue — your data is kept.'
                                                                  : 'The demo time is over. Enter a licence key on the website to continue.')
                                               : 'The licence of this shop is not active. Open the website to sort it out.'], 423);
}

/** Who the token belongs to; sets the "session" for can() / current_user(). */
function token_user(): array
{
    $tok = (string) ($_SERVER['HTTP_X_AUTH_TOKEN'] ?? '');
    if ($tok === '' && preg_match('/^Bearer\s+(\S+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $tok = $m[1];
    if ($tok === '' || !mobile_ready()) fail('Please sign in again.', 401);
    $row = one("SELECT t.id tid, u.* FROM mobile_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND u.active = 1", [hash('sha256', $tok)]);
    if (!$row) fail('Please sign in again.', 401);
    sign_in_as((int) $row['id']);
    if (!can('mobile.use')) fail('Your login may not use the mobile app. Ask the admin.', 403);
    q("UPDATE mobile_tokens SET last_used_at = NOW() WHERE id = ?", [$row['tid']]);
    route_daily_sync();   // V061: once a day, route users lose the customers of one-day changes that have passed
    return $row;
}

function sign_in_as(int $userId): void
{
    $_SESSION = ['uid' => $userId, 'db' => session_db_key()];
}

function shop_info(): array
{
    return [
        'name'    => company_name(),
        'tagline' => (string) setting('company_tagline', ''),
        'logo'    => abs_url(company_logo_url()),
        'phone'   => (string) setting('company_phone', ''),
        'imei'    => (require_once APP_ROOT . '/includes/serials.php') && serials_imei(),   // mobile phone shop: serial / IMEI numbers (app 1.74)
    ];
}

function session_info(array $u): array
{
    require_once APP_ROOT . '/includes/owner_messages.php';   // user_photo_data_url (V056)
    $s = licence_state();
    $perms = [];
    foreach (MOBILE_PERMS as $p) $perms[$p] = can($p);
    return [
        'ok'      => true,
        'shop'    => shop_info(),
        'user'    => ['name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'],
                      'photo' => user_photo_data_url((int) $u['id'])],   // V056: the app's lock screen
        'edition' => ['code' => $s['edition'], 'label' => edition_label(), 'demo_left' => $s['edition'] === 'demo' ? $s['left'] : null,
                      'trial_days_left' => $s['status'] === 'demo' && isset($s['left_days']) ? $s['left_days'] : null],
        'themes'  => edition_has('themes'),
        'ui'      => mobile_ui_info(),   // app 1.63: menu by edition, designs, posters
        'send_lang' => send_lang_info(can('settings.company')),
        'pay_photos' => payment_files_ready() ? PAYMENT_FILES_MAX : 0,   // app 1.54: photos with a payment (V068)
        'wa_msg' => wa_msg_all(),     // app 1.68: what is in the WhatsApp messages the app writes itself
        'att' => mobile_att_info(),   // app 1.68: photos and PDFs with a reminder (V071) and of an opening balance
        'accounts' => money_account_info(),   // app 1.75: from / into which account (V072)
        'upi' => mobile_upi_on(),   // app 1.62: a QR with the amount while receiving a payment
        'gst' => gst_on(),   // app 1.41: GST billing off (website Settings) = cash bills only, no HSN / GST rates
        'langs'   => lang_session_info(),   // app 1.39: the app's own screens in the shop's languages
        'perms'   => $perms,
        'docs'    => mobile_doc_kinds(),   // app 1.56: what the Bill button offers beside bills
        'tiles'   => tile_report_kinds(),  // app 1.56: reports behind the Home tiles
        'service' => mobile_service_info(),   // app 1.79: phones for service, null = not in this shop
        'collections' => true,             // the Collect page: what was collected, then Collect from customer
        'route'   => mobile_route_info($u),   // app 1.45: a route collection login gets its own home (Today · Customers · Collections · Me)
        'settings' => mobile_settings_tabs(),   // app 1.39: which Settings sections this login may open
        // app 1.32 (V058): the app lock as set on the website (Settings → Users), and the login's profile + ID card
        'lock'    => applock_policy((int) $u['id']),
        'profile' => profile_get((int) $u['id']) + ['ready' => profile_ready()],
        // app 1.18+: AI bill reading (Enterprise / Premium / a Billora trial) and the voice assistant (Premium)
        'ai'      => ['scan' => can('purchases.scan') && can('purchases.create') && defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY !== '',
                      'voice' => edition_has('voice'), 'off' => mobile_ai_off(),
                      // app 1.22+: a photo fills New supplier (bill) / New customer (shop board, card) / New product (label) — Enterprise / Premium
                      'photo' => mobile_photo_read_on(),
                      // app 1.28+: Calculator → "Check a photo" (Premium by default; the owner switches it per edition)
                      'calc' => edition_has('calc_photo') && !edition_denies('purchases.scan') && defined('ANTHROPIC_API_KEY') && ANTHROPIC_API_KEY !== ''],
        // the shop's own words and switches (Settings → Company → Features): the app names and hides things the same way
        'biz'     => ['words' => ['code' => biz('code'), 'dealer' => biz('dealer'), 'dealer_price' => biz('dealer_price'), 'item' => biz('item')],
                      'features' => array_combine(array_keys(BIZ_FEATURES), array_map('feature_on', array_keys(BIZ_FEATURES)))],
    ];
}

function fnum($v): float { return round((float) $v, 2); }

/** Why the AI can't be used now (provider switched it off, monthly limit used), or null. */
function mobile_photo_read_on(): bool
{
    require_once APP_ROOT . '/includes/photo_read.php';
    return photo_read_allowed();
}

/** app 1.33: the posted photo (data URI) → a JPEG for the AI readers, after the same checks as photo_read. Fails with a message. */
function mobile_ai_photo(): string
{
    require_once APP_ROOT . '/includes/photo_read.php';
    if (!photo_read_allowed()) fail(edition_denies('purchases.scan') ? 'Reading photos comes with the Enterprise edition.' : 'Reading photos is not set up on this shop\'s website.', 403);
    if ($why = ai_blocked_reason()) fail($why);
    $pic = (string) in('photo');
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $pic, $m) || ($bin = base64_decode(substr($pic, strlen($m[0])), true)) === false || $bin === '') fail('The photo did not arrive — try again.');
    $tmp = tempnam(sys_get_temp_dir(), 'pread');
    try { file_put_contents($tmp, $bin); return party_file_jpeg($tmp)['data']; }
    catch (RuntimeException $e) { fail($e->getMessage()); }
    finally { @unlink($tmp); }
}

function mobile_ai_off(): ?string
{
    require_once APP_ROOT . '/includes/ai.php';
    return ai_blocked_reason();
}

/** The customer's shop photo for the app, as a data URI (the app has no session cookie for an <img> link), at most 900 px; null = none. */
function mobile_shop_photo(int $id): ?string
{
    $p = party_shop_photo('customer', $id);
    if (!$p) return null;
    $data = (string) scalar("SELECT data FROM party_files WHERE id = ?", [$p['id']]);
    if (max((int) $p['width'], (int) $p['height']) > 900 && ($img = @imagecreatefromstring($data))) {
        $k = 900 / max(imagesx($img), imagesy($img));
        $t = imagescale($img, max(1, (int) round(imagesx($img) * $k)), -1, IMG_BICUBIC);
        ob_start(); imagejpeg($t ?: $img, null, 78); $data = (string) ob_get_clean();
    }
    return 'data:image/jpeg;base64,' . base64_encode($data);
}
/** Stand-in picture of a PDF for apps that only show photos. */
const MOBILE_PDF_TILE = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'%3E%3Crect width='100' height='100' fill='%23fff'/%3E%3Ctext x='50' y='60' font-size='30' font-weight='700' font-family='sans-serif' text-anchor='middle' fill='%23b91c1c'%3EPDF%3C/text%3E%3C/svg%3E";
/** Photos and PDFs on a bill for the app: small previews as data URIs (the app has no session cookie for an <img> link). */
function mobile_bill_photos(int $invoiceId): array
{
    $out = [];
    foreach (bill_files($invoiceId) as $f) {
        if ($f['pdf']) { $out[] = ['id' => (int) $f['id'], 'pdf' => true, 'name' => (string) $f['title'], 'thumb' => MOBILE_PDF_TILE]; continue; }   // app 1.58; apps before it show the tile
        $out[] = ['id' => (int) $f['id'], 'thumb' => 'data:image/jpeg;base64,' . base64_encode(bill_file_jpeg_bytes((string) scalar("SELECT data FROM invoice_files WHERE id = ?", [$f['id']]), true))];
    }
    return $out;
}
/** A product's photos for the app (app 1.24+): [{id, thumb, url}], main first. Pack sizes share the first size's photos. */
function mobile_item_photos(int $itemId): array
{
    require_once APP_ROOT . '/includes/item_photos.php';
    return array_map(fn($p) => ['id' => (int) $p['id'], 'thumb' => abs_url(item_thumb_url((string) $p['file'])), 'url' => abs_url(item_photo_url((string) $p['file']))],
                     item_photos(mobile_item_photo_owner($itemId)));
}
/** How many photos a product may have; 0 = the site has no product photos. */
function mobile_item_photo_max(): int
{
    require_once APP_ROOT . '/includes/item_photos.php';
    return item_photos_ready() ? ITEM_PHOTOS_MAX : 0;
}
function mobile_item_photo_owner(int $itemId): int
{
    return (int) (scalar("SELECT COALESCE(group_id, id) FROM items WHERE id = ?", [$itemId]) ?: $itemId);
}

/** Why this bill cannot be edited in the app (null = it can): the same rules as the website's Edit bill. */
function mobile_bill_edit_block(array $inv): ?string
{
    if (!can('bills.edit')) return 'Your login may not edit bills. Ask the admin.';
    require_once APP_ROOT . '/includes/credit_notes.php';
    if (invoice_credit_notes((int) $inv['id'])) return 'This bill has sales returns, so it cannot be edited. Make another sales return or a new bill instead.';
    if (!empty($inv['account_only'])) return 'This entry is an opening balance, not a bill.';
    return null;
}

/** Can this login add / remove photos on bills? (null = the site has no bill photos yet: V051 not run). */
function mobile_bill_photo_rights(): ?array
{
    return bill_files_ready() ? ['add' => can('bills.create') || can('bills.edit'), 'del' => can('bills.edit'), 'max' => BILL_FILES_PER_BILL, 'pdf_max' => bill_file_pdf_max(true)] : null;
}
/** app 1.54: photos with a payment, small previews as data URIs + what this login may do; photo_rights null = V068 not run. $kind customer | supplier */
function mobile_payment_photos(string $kind, int $payId): array
{
    $rights = mobile_payment_photo_rights($kind);
    if (!$rights || !payment_files_can_view($kind)) return ['photos' => [], 'photo_rights' => null];
    return ['photos' => array_map(fn($f) => ['id' => (int) $f['id'], 'thumb' => 'data:image/jpeg;base64,' . base64_encode(bill_file_jpeg_bytes((string) scalar("SELECT data FROM payment_files WHERE id = ?", [$f['id']]), true))],
                                  payment_files($kind, $payId)), 'photo_rights' => $rights];
}
function mobile_payment_photo_rights(string $kind): ?array
{
    return payment_files_ready() ? ['add' => payment_files_can_add($kind), 'del' => payment_files_can_delete(), 'max' => PAYMENT_FILES_MAX] : null;
}
/** Photos sent with a new payment (data URLs): kept after the payment is safe. Returns what went wrong, '' = nothing. */
function mobile_payment_photos_save(string $kind, int $payId, int $uid): string
{
    $bad = [];
    foreach (array_slice((array) in('photos', []), 0, PAYMENT_FILES_MAX) as $ph) {
        try { payment_file_add_data($kind, $payId, (string) $ph, $uid); } catch (Throwable $e) { $bad[] = $e->getMessage(); }
    }
    return $bad ? 'Payment saved, but a photo was not: ' . $bad[0] : '';
}
/** app 1.68: what may be attached: how many files a reminder / an opening balance takes (0 = not on this site), the largest PDF. */
function mobile_att_info(): array
{
    return ['task' => reminder_files_ready() ? REMINDER_FILES_MAX : 0, 'opening' => party_files_ready() ? PARTY_FILES_PER_PARTY : 0, 'buy' => 10,   // buy: PURCHASE_BILLS_MAX
        'pdf_max' => bill_file_pdf_max(true)];
}
/** The files of a reminder ('task') or a customer's opening balance ('opening'), with what this login may do. Fails when it may not see them. */
function mobile_att_rights(string $of, int $id): array
{
    $info = mobile_att_info();
    if ($of === 'task') {
        mobile_need('reminders.view');
        $r = $info['task'] ? one("SELECT * FROM task_reminders WHERE id = ?", [$id]) : null;
        if (!$r || !task_reminder_visible($r)) fail('Reminder not found.', 404);
        $edit = can('reminders.send');
        return ['add' => $edit, 'del' => $edit, 'max' => $info['task'], 'pdf_max' => $info['pdf_max']];
    }
    $c = $info['opening'] ? one("SELECT id, created_at > NOW() - INTERVAL 15 MINUTE AS fresh FROM customers WHERE id = ?", [$id]) : null;
    if (!$c) fail('Customer not found.', 404);
    party_guard('customer', $id);
    $add = can('customers.edit') || (can('customers.create') && $c['fresh']);   // the files of a customer just made come after it is saved
    if (!$add) mobile_need('customers.view');
    return ['add' => $add, 'del' => can('customers.edit'), 'max' => $info['opening'], 'pdf_max' => $info['pdf_max']];
}
function mobile_att_list(string $of, int $id): array
{
    $t = $of === 'task' ? 'reminder_files' : 'party_files';
    return array_map(fn($f) => ['id' => (int) $f['id']] + ($f['pdf'] ? ['pdf' => true, 'name' => (string) $f['title']]
        : ['thumb' => 'data:image/jpeg;base64,' . base64_encode(bill_file_jpeg_bytes((string) scalar("SELECT data FROM $t WHERE id = ?", [$f['id']]), true))]),
        $of === 'task' ? reminder_files($id) : party_files('customer', $id));
}
function fqty($v): float { return round((float) $v, 3); }

/** One supplier payment for the app's receipt picture: old balance, amount, balance now (supplier_payment_slip()) + the shop. */
function supplier_slip(int $payId): ?array
{
    require_once APP_ROOT . '/includes/stock_ops.php';
    $sl = supplier_payment_slip($payId);
    return $sl ? $sl + ['shop' => share_shop()] : null;
}

/** Stock state of an item: out (nothing left), low (at / below its low-stock level), ok. */
const STOCK_STATE_SQL = "CASE WHEN stock_qty <= 0 THEN 'out' WHEN stock_qty <= reorder_level THEN 'low' ELSE 'ok' END";

function stock_counts(): array
{
    $r = one("SELECT COUNT(*) total, SUM(stock_qty > 0 AND stock_qty > reorder_level) ok, SUM(stock_qty > 0 AND stock_qty <= reorder_level) low,
                     SUM(stock_qty <= 0) out_ FROM items WHERE active = 1 AND " . item_sql('id'));
    return ['total' => (int) $r['total'], 'ok' => (int) $r['ok'], 'low' => (int) $r['low'], 'out' => (int) $r['out_']];
}

function pdf_sig(string $what, int $tid, int $exp): string
{
    $th = (string) scalar("SELECT token_hash FROM mobile_tokens WHERE id = ?", [$tid]);
    return hash_hmac('sha256', "$what|$tid|$exp", $th);
}

/** A return for the app (includes/return_pdf.php), after the privilege and the login's own parties are checked. */
function mobile_return_doc(string $kind, int $id): array
{
    require_once APP_ROOT . '/includes/credit_notes.php';
    if ($kind === 'purchase') {
        mobile_need('purchases.returns_view');
        $sid = scalar("SELECT supplier_id FROM purchase_returns WHERE id = ?", [$id]);
        if (!$sid) fail('Return not found.', 404);
        party_guard('supplier', (int) $sid);
    } else {
        mobile_need('creditnotes.view');
        if (!credit_notes_ready()) fail('Sales returns need the database update (V035).');
        $cn = one("SELECT id, customer_id FROM credit_notes WHERE id = ?", [$id]);
        if (!$cn) fail('Return not found.', 404);
        if ($cn['customer_id']) party_guard('customer', (int) $cn['customer_id']);
    }
    $d = return_doc($kind, $id);
    if (!$d) fail('Return not found.', 404);
    return $d;
}

/** Signed link to a bill / receipt / statement PDF, valid MOBILE_PDF_MINUTES. */
function pdf_url(string $what, int $id, int $tid, string $from = '', string $to = '', bool $receipt = false, string $lang = ''): string
{
    $exp = time() + MOBILE_PDF_MINUTES * 60;
    $receipt = $receipt && $what === 'bill';
    $key = $what === 'stmt' ? "stmt:$id:$from:$to" : (in_array($what, ['pbill', 'pbfile', 'bfile', 'tfile', 'ofile', 'note', 'po', 'por', 'cn', 'prt', 'svc'], true) ? "$what:$id" : "bill:$id" . ($receipt ? ':receipt' : ''));
    $qs = ['a' => 'pdf', 'w' => $what, 'id' => $id, 'tid' => $tid, 'exp' => $exp] + ($what === 'stmt' ? ['from' => $from, 'to' => $to] : [])
        + ($receipt ? ['fmt' => 'receipt'] : []) + ($lang !== '' && isset(langs_menu()[$lang]) ? ['lang' => $lang] : []) + ['sig' => pdf_sig($key, $tid, $exp)];
    return self_base() . 'admin/api/mobile.php?' . http_build_query($qs);
}

/** The supplier's bill kept with a purchase, for the app: null = none, else whether it is a PDF and whether this login may change it. */
function mobile_purchase_bill(int $pid): array
{
    $can = can('purchases.create') || can('purchases.edit');
    try {
        require_once APP_ROOT . '/includes/bill_scan.php';
        $b = purchase_bill_file($pid);
        $files = [];
        foreach (purchase_bill_files($pid) as $f) if ($path = bill_image_path($f['image_file']))
            $files[] = ['id' => (int) $f['id'], 'pdf' => $pdf = (bool) bill_pdf_path($f['image_file'])]
                + ($pdf ? [] : ['thumb' => 'data:image/jpeg;base64,' . base64_encode(bill_file_jpeg_bytes((string) file_get_contents($path), true))]);
    } catch (PDOException $e) { return ['has' => false, 'can' => false]; }   // no bill-photo table on this copy
    return ['has' => (bool) ($b && bill_image_path($b['image_file'])), 'pdf' => (bool) ($b && bill_pdf_path($b['image_file'])), 'can' => $can,
            'files' => $files, 'max' => PURCHASE_BILLS_MAX,   // app 1.69.1: several pages / PDFs; has and pdf = the newest, for older apps
            'max_mb' => round(bill_effective_max_bytes() / 1048576, 1)];
}

/** A plain GET (follows redirects) → body or null. */
function mobile_http_get(string $url, int $timeout = 8): ?string
{
    if (!function_exists('curl_init')) return null;
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => $timeout,
                           CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cache-Control: no-cache']]);
    $out = curl_exec($c);
    $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return $code === 200 && is_string($out) ? $out : null;
}

/** App 1.27+: lines that came from a scanned bill carry the name written on it — remember the product picked for it. */
function mobile_learn_bill_names(int $supplierId): void
{
    $have = false;
    foreach ((array) in('lines', []) as $l) if (trim((string) ($l['bill_name'] ?? '')) !== '') { $have = true; break; }
    if (!$have) return;
    require_once APP_ROOT . '/includes/bill_scan.php';
    foreach ((array) in('lines', []) as $l) {
        $bn = trim((string) ($l['bill_name'] ?? ''));
        if ($bn !== '' && (int) ($l['item_id'] ?? 0) > 0) bill_memory_learn($supplierId, '', mb_substr($bn, 0, 255), (int) $l['item_id']);
    }
}

function clean_date($v): string { return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? (string) $v : ''; }

/** Shop details for pictures the app draws (receipt / statement image): logo as a data URI so the phone's canvas may use it. */
/** V057 applied (expenses.photo)? */
function expenses_photo_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW COLUMNS FROM expenses LIKE 'photo'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** A photo sent as a data: address → JPEG bytes, longest side at most 1600 px (re-drawn: nothing else of the file kept), or null. */
function expense_photo_jpeg(string $dataUrl): ?string
{
    if (!preg_match('~^data:image/[a-z+]+;base64,~', $dataUrl) || strlen($dataUrl) > 12 * 1048576) return null;
    $raw = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
    if ($raw === false || @getimagesizefromstring($raw) === false || !($src = @imagecreatefromstring($raw))) return null;
    $w = imagesx($src); $h = imagesy($src); $k = min(1, 1600 / max($w, $h, 1));
    $dst = imagecreatetruecolor(max(1, (int) round($w * $k)), max(1, (int) round($h * $k)));
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
    ob_start(); imagejpeg($dst, null, 80); $out = (string) ob_get_clean();
    imagedestroy($src); imagedestroy($dst);
    return $out !== '' ? $out : null;
}

/** App 1.62: can a pay QR with an amount be made (UPI ID or a readable QR picture in Settings)? */
function mobile_upi_on(): bool
{
    require_once APP_ROOT . '/includes/upi.php';
    return upi_pay_id() !== '';
}

/** App 1.30: the UPI request for what is still due on a bill — {uri, qr (data: PNG), vpa, amount} — or null (nothing due / no UPI ID). */
function mobile_bill_upi(array $inv, float $due): ?array
{
    require_once APP_ROOT . '/includes/upi.php';
    return upi_collect_qr($due, 'Bill ' . $inv['invoice_no']);
}

function share_shop(): array
{
    require_once APP_ROOT . '/includes/invoice_pdf.php';   // pdf_image_uri()
    $rel = (string) setting('company_logo', '');
    return [
        'name'    => company_name(),
        'address' => trim(preg_replace('/\s+/', ' ', (string) setting('company_address', ''))),
        'phone'   => (string) setting('company_phone', ''),
        'gstin'   => (string) setting('company_gstin', ''),
        'upi'     => trim((string) setting('upi_id', '')),
        'logo'    => $rel !== '' ? pdf_image_uri(APP_ROOT . '/' . ltrim($rel, '/'), 260) : null,
    ];
}

/**
 * Dashboard charts for a date range (the app's period filter; default this month): totals, sales / collected / purchases
 * trend (by day, or by month for long ranges), payment modes, GST / cash bills, top products, customers, suppliers, expenses.
 * Each part only when the login may see it.
 */
function dashboard_range(string $from, string $to): array
{
    if ($from > $to) [$from, $to] = [$to, $from];
    $P = ['f' => $from, 't' => $to];
    // a limited login: only its own customers' bills and payments, its suppliers' purchases, its own expenses
    $BI = 'account_only = 0 AND ' . party_bill_sql(); $BJ = 'i.account_only = 0 AND ' . party_bill_sql('i.');
    $CP = 'account_only = 0 AND ' . party_sql('customer', 'customer_id'); $PU = party_purchase_sql('p.'); $EX = party_scoped() ? 'created_by = ' . (int) current_user()['id'] : '1=1';
    $byMonth = (strtotime($to) - strtotime($from)) / 86400 > 62;
    $buckets = [];
    for ($t = strtotime($byMonth ? date('Y-m-01', strtotime($from)) : $from), $i = 0; $t <= strtotime($to) && $i < 400; $i++) {
        if ($byMonth) { $buckets[date('Y-m', $t)] = date('M y', $t); $t = strtotime('+1 month', $t); }
        else { $buckets[date('Y-m-d', $t)] = date('j M', $t); $t = strtotime('+1 day', $t); }
    }
    $fmt = $byMonth ? '%Y-%m' : '%Y-%m-%d';
    $trend = function (string $sql, array $params) use ($buckets): array {
        $got = [];
        foreach (all($sql, $params) as $r) $got[$r['b']] = fnum($r['v']);
        return array_map(fn($k) => $got[$k] ?? 0.0, array_keys($buckets));
    };
    $named = fn(array $rows) => array_map(fn($r) => ['name' => (string) ($r['name'] ?: '—'), 'v' => fnum($r['v'])] + (isset($r['id']) ? ['id' => (int) $r['id']] : []), $rows);
    $R = ['from' => $from, 'to' => $to, 'by' => $byMonth ? 'month' : 'day', 'labels' => array_values($buckets), 'keys' => array_keys($buckets)];

    if (can('dashboard.view') || can('bills.view')) {
        $s = one("SELECT COALESCE(SUM(total),0) total, COUNT(*) n, COALESCE(SUM(cgst+sgst+igst),0) gst,
                         COALESCE(SUM(CASE WHEN invoice_type = 'gst' THEN total END),0) gst_bills, COALESCE(SUM(CASE WHEN invoice_type <> 'gst' THEN total END),0) cash_bills
                  FROM invoices WHERE $BI AND invoice_date BETWEEN :f AND :t", $P);
        $collected = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE $CP AND amount > 0 AND paid_on BETWEEN :f AND :t", $P)
                   + (float) scalar("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE $BI AND invoice_date BETWEEN :f AND :t", $P);
        $R['sales'] = [
            'total' => fnum($s['total']), 'bills' => (int) $s['n'], 'gst' => fnum($s['gst']), 'collected' => fnum($collected),
            'avg' => (int) $s['n'] ? fnum($s['total'] / $s['n']) : 0.0,
            'types' => [['name' => 'GST bills', 'v' => fnum($s['gst_bills'])], ['name' => 'Cash bills', 'v' => fnum($s['cash_bills'])]],
            'trend' => $trend("SELECT DATE_FORMAT(invoice_date,'$fmt') b, SUM(total) v FROM invoices WHERE $BI AND invoice_date BETWEEN :f AND :t GROUP BY b", $P),
            'collected_trend' => $trend("SELECT b, SUM(v) v FROM (
                    SELECT DATE_FORMAT(paid_on,'$fmt') b, amount v FROM customer_payments WHERE $CP AND amount > 0 AND paid_on BETWEEN :f AND :t
                    UNION ALL SELECT DATE_FORMAT(invoice_date,'$fmt'), paid_amount FROM invoices WHERE $BI AND invoice_date BETWEEN :f2 AND :t2) x GROUP BY b",
                    $P + ['f2' => $from, 't2' => $to]),
            'modes' => $named(all("SELECT name, SUM(v) v FROM (
                    SELECT CASE WHEN payment_mode IN ('', 'Credit') OR payment_mode IS NULL THEN 'Cash' WHEN payment_mode = 'Bank Transfer' THEN 'Bank' ELSE payment_mode END name, paid_amount v
                      FROM invoices WHERE $BI AND paid_amount > 0 AND invoice_date BETWEEN :f AND :t
                    UNION ALL SELECT CASE WHEN mode = 'Bank Transfer' THEN 'Bank' ELSE COALESCE(NULLIF(mode, ''), 'Cash') END, amount
                      FROM customer_payments WHERE $CP AND amount > 0 AND paid_on BETWEEN :f2 AND :t2) x GROUP BY name ORDER BY v DESC",
                    $P + ['f2' => $from, 't2' => $to])),
            'items' => array_map(fn($r) => ['name' => $r['name'], 'v' => fnum($r['v']), 'q' => fqty($r['q']), 'id' => (int) $r['id']],
                all("SELECT ii.description name, SUM(ii.amount) v, SUM(ii.qty) q, MAX(ii.item_id) id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                     WHERE $BJ AND i.invoice_date BETWEEN :f AND :t GROUP BY ii.description ORDER BY v DESC LIMIT 6", $P)),
        ];
        if (can('customers.view')) {
            require_once APP_ROOT . '/includes/day_bill.php';
            $R['sales']['customers'] = $named(all("SELECT c.id, c.name, SUM(i.total) v FROM invoices i JOIN customers c ON c.id = i.customer_id
                     WHERE $BJ AND i.invoice_date BETWEEN :f AND :t AND c.id <> :d GROUP BY c.id, c.name ORDER BY v DESC LIMIT 6", $P + ['d' => (int) direct_customer_id()]));
        }
        if (can('items.cost')) {   // gross profit: sales before GST − purchase price of what was sold (same as the Business Summary report)
            $p = one("SELECT COALESCE(SUM(ii.taxable_amount),0) rev, COALESCE(SUM(ii.qty * " . unit_cost_sql() . "),0) cost
                      FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id LEFT JOIN items it ON it.id = ii.item_id
                      WHERE $BJ AND i.invoice_date BETWEEN :f AND :t", $P);
            $R['sales']['profit'] = fnum($p['rev'] - $p['cost']);
        }
    }
    if (can('purchases.view')) {
        $R['purchases'] = [
            'total' => fnum(scalar("SELECT COALESCE(SUM(total),0) FROM purchases p WHERE $PU AND bill_date BETWEEN :f AND :t", $P)),
            'trend' => $trend("SELECT DATE_FORMAT(bill_date,'$fmt') b, SUM(total) v FROM purchases p WHERE $PU AND bill_date BETWEEN :f AND :t GROUP BY b", $P),
            'suppliers' => $named(all("SELECT s.id, s.name, SUM(p.total) v FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                     WHERE $PU AND p.bill_date BETWEEN :f AND :t GROUP BY s.id, s.name ORDER BY v DESC LIMIT 6", $P)),
        ];
    }
    if (can('expenses.view')) {
        $R['expenses'] = [
            'total' => fnum(scalar("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE $EX AND spent_on BETWEEN :f AND :t", $P)),
            'cats'  => $named(all("SELECT category name, SUM(amount) v FROM expenses WHERE $EX AND spent_on BETWEEN :f AND :t GROUP BY category ORDER BY v DESC LIMIT 6", $P)),
        ];
    }
    return $R;
}

// ============================================================================================ actions
$a = (string) ($_GET['a'] ?? '');
try {
    if ($a === 'ping') out(['ok' => true, 'app' => 'billing', 'shop' => shop_info(), 'ready' => mobile_ready()]);

    // ------------------------------------------------------------------------- sign in
    if ($a === 'login') {
        if (!mobile_ready()) fail('This shop\'s software needs an update before the app can sign in (database update V040).', 503);
        licence_json_block();
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        q("DELETE FROM mobile_login_fails WHERE at < NOW() - INTERVAL 1 DAY");
        if ((int) scalar("SELECT COUNT(*) FROM mobile_login_fails WHERE ip = ? AND at > NOW() - INTERVAL " . MOBILE_FAILS_MINUTES . " MINUTE", [$ip]) >= MOBILE_FAILS_MAX) {
            fail('Too many wrong passwords. Try again in ' . MOBILE_FAILS_MINUTES . ' minutes.', 429);
        }
        require_once __DIR__ . '/../../includes/captcha.php';
        if (in('captcha_token', null) === null) fail('Please update the Billora app to sign in (version 1.8 or newer): ' . self_base() . 'app.php', 426);
        if (!captcha_check((string) in('captcha_token'), (string) in('captcha'))) out(['error' => 'The letters did not match. Type the new picture.', 'captcha' => true], 400);
        require_once APP_ROOT . '/includes/login_directory.php';
        $u = user_for_login((string) in('username'));   // username or email (V046)
        if (!$u || !password_verify((string) in('password'), $u['password_hash'])) {
            insert('mobile_login_fails', ['ip' => $ip]);
            usleep(400000);
            fail(str_contains((string) in('username'), '@') ? 'Wrong email or password.' : 'Wrong username or password.', 401);
        }
        sign_in_as((int) $u['id']);
        if (!can('mobile.use')) fail('Your login may not use the mobile app. Ask the admin.', 403);
        $tok = bin2hex(random_bytes(32));
        require_once APP_ROOT . '/includes/signin_notice.php';
        signin_note_app($u, trim((string) in('device')));   // before the token: phones signed in earlier count as known
        insert('mobile_tokens', ['user_id' => $u['id'], 'token_hash' => hash('sha256', $tok),
                                 'device' => mb_substr(trim((string) in('device')), 0, 100) ?: null, 'last_used_at' => date('Y-m-d H:i:s')]);
        q("DELETE FROM mobile_login_fails WHERE ip = ?", [$ip]);
        out(['token' => $tok] + session_info($u));
    }

    // ------------------------------------------------------------------------- forgot password (app 1.53): the OTP, then the new password
    if ($a === 'forgot' || $a === 'forgot_reset') {
        if (!mobile_ready()) fail('This shop\'s software needs an update before the app can sign in (database update V040).', 503);
        licence_json_block();
        require_once APP_ROOT . '/includes/password_reset.php';
        if (!pw_reset_offered()) fail('This shop cannot send emails. Ask your shop admin for a new password.');
        $login = trim((string) in('username'));
        if ($login === '') fail('Type your email or username first.');
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        if ($a === 'forgot') {
            require_once APP_ROOT . '/includes/captcha.php';
            if (!captcha_check((string) in('captcha_token'), (string) in('captcha'))) out(['error' => 'The letters did not match. Type the new picture.', 'captcha' => true], 400);
            mail_after_answer(fn() => pw_reset_send($login));   // the same answer whether the login exists or not
            out(['ok' => true, 'minutes' => PW_OTP_MINUTES]);
        }
        q("DELETE FROM mobile_login_fails WHERE at < NOW() - INTERVAL 1 DAY");
        if ((int) scalar("SELECT COUNT(*) FROM mobile_login_fails WHERE ip = ? AND at > NOW() - INTERVAL " . MOBILE_FAILS_MINUTES . " MINUTE", [$ip]) >= MOBILE_FAILS_MAX) fail('Too many tries. Try again in ' . MOBILE_FAILS_MINUTES . ' minutes.', 429);
        try { $done = pw_reset_finish($login, (string) in('otp'), (string) in('password')); }
        catch (InvalidArgumentException $e) { fail($e->getMessage()); }
        if (!$done) { insert('mobile_login_fails', ['ip' => $ip]); fail('This OTP is wrong, used or too old. Check it, or ask for a new one.'); }
        out(['ok' => true]);
    }

    // ------------------------------------------------------------------------- signed PDF (opened in the phone's browser)
    if ($a === 'pdf') {
        $tid = (int) get('tid'); $exp = (int) get('exp'); $what = (string) get('w'); $id = (int) get('id');
        $from = clean_date(get('from')); $to = clean_date(get('to'));
        $fmt = get('fmt') === 'receipt' ? 'receipt' : '';
        $key = $what === 'stmt' ? "stmt:$id:$from:$to" : (in_array($what, ['pbill', 'pbfile', 'bfile', 'tfile', 'ofile', 'note', 'po', 'por', 'cn', 'prt', 'svc'], true) ? "$what:$id" : "bill:$id" . ($fmt ? ':receipt' : ''));
        $rep = (string) get('r'); $view = (bool) get('view'); $rfmt = get('fmt') === 'xlsx' ? 'xlsx' : 'pdf';
        if (in_array($what, ['doc', 'rep'], true)) $key = mobile_home_file_key($what, $id, $rep, $from, $to, $rfmt, $view);   // app 1.56
        if ($exp < time() || !hash_equals(pdf_sig($key, $tid, $exp), (string) get('sig'))) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(403, 'This link has expired', 'For safety, these links work for 10 minutes. Open the bill again from the app.', [], 'link'); }
        $uid = (int) scalar("SELECT t.user_id FROM mobile_tokens t JOIN users u ON u.id = t.user_id AND u.active = 1 WHERE t.id = ?", [$tid]);
        if (!$uid) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(403, 'Please sign in again', 'Sign in again in the app, then open the bill again.', [], 'lock'); }
        sign_in_as($uid);
        licence_json_block();
        $_GET = ['id' => (string) $id] + (isset(langs_menu()[(string) get('lang')]) ? ['lang' => (string) get('lang')] : []);
        if (in_array($what, ['doc', 'rep'], true)) mobile_home_file($what, $id, $rep, $from, $to, $rfmt, $view);
        if ($what === 'note') {   // app 1.28+: the file of a message (only for whoever got it)
            require_once APP_ROOT . '/includes/app_messages.php';
            $f = appmsg_file($id, $uid);
            if (!$f) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(404, 'File not found', 'It may have been removed.', [], 'search'); }
            appmsg_file_out($f, (bool) get('dl'));
        }
        if ($what === 'svc') {   // app 1.79: the video (or a photo) of a phone for service
            mobile_need('service.view');
            $jid = service_on() ? (int) scalar("SELECT job_id FROM service_job_files WHERE id = ?", [$id]) : 0;
            if (!$jid || !service_job($jid, current_user())) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(404, 'File not found', 'It may have been removed.', [], 'search'); }
            service_file_out($jid, $id);
        }
        if ($what === 'cn' || $what === 'prt') {   // app 1.72: a sales return (credit note) / purchase return (debit note)
            require_once APP_ROOT . '/includes/return_pdf.php';
            $d = mobile_return_doc($what === 'prt' ? 'purchase' : 'sale', $id);
            $bytes = return_pdf_bytes($d);
            header('Content-Type: application/pdf');
            header('Content-Length: ' . strlen($bytes));
            header('Content-Disposition: inline; filename="' . return_pdf_name($d) . '"');
            header('Cache-Control: private, no-store');
            echo $bytes;
            exit;
        }
        if ($what === 'po' || $what === 'por') {   // app 1.49: order sheet for the supplier (por = with rates)
            mobile_need('purchases.orders');
            if ($what === 'por') mobile_need('items.cost');
            $po = mobile_order_row($id);
            $bytes = po_pdf_bytes($po, $what === 'por');
            header('Content-Type: application/pdf');
            header('Content-Length: ' . strlen($bytes));
            header('Content-Disposition: inline; filename="' . po_pdf_name($po) . '"');
            header('Cache-Control: private, no-store');
            echo $bytes;
            exit;
        }
        if ($what === 'tfile' || $what === 'ofile') {   // app 1.68: a PDF with a reminder, or behind a customer's opening balance
            $f = $what === 'tfile' ? (reminder_files_ready() ? one("SELECT reminder_id AS of_id, title, data FROM reminder_files WHERE id = ?", [$id]) : null)
                : one("SELECT party_id AS of_id, title, data FROM party_files WHERE id = ? AND party_type = 'customer' AND kind = 'opening'", [$id]);
            if (!$f) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(404, 'File not found', 'It may have been removed.', [], 'search'); }
            mobile_att_rights($what === 'tfile' ? 'task' : 'opening', (int) $f['of_id']);
            file_photo_or_pdf_out($f['data'], pathinfo((string) $f['title'], PATHINFO_FILENAME));
        }
        if ($what === 'bfile') {   // app 1.58: a PDF kept with a sales bill
            mobile_need('bills.view');
            $f = bill_files_ready() ? one("SELECT * FROM invoice_files WHERE id = ?", [$id]) : null;
            $inv = $f ? one("SELECT * FROM invoices WHERE id = ?", [$f['invoice_id']]) : null;
            if (!$inv) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(404, 'File not found', 'It may have been removed.', [], 'search'); }
            party_guard_bill($inv);
            file_photo_or_pdf_out($f['data'], $inv['invoice_no'] . '-' . $f['id']);   // app 1.69: photos too, to send them with the bill
        }
        if ($what === 'pbill' || $what === 'pbfile') {   // the supplier's bill PDF kept with a purchase (pbfile: one of several, by its own id)
            mobile_need('purchases.view');
            $b = null;
            if ($what === 'pbfile') {
                $b = one("SELECT image_file, purchase_id FROM purchase_bill_drafts WHERE id = ? AND status = 'saved'", [$id]);
                $id = (int) ($b['purchase_id'] ?? 0);
            }
            $p = one("SELECT * FROM purchases WHERE id = ?", [$id]);
            party_guard_purchase($p ?: null);
            require_once APP_ROOT . '/includes/bill_scan.php';
            $b = $p ? $b ?? purchase_bill_file($id) : null;
            $pdf = $b ? bill_pdf_path($b['image_file']) : null;
            if (!$pdf) { require_once APP_ROOT . '/includes/error_page.php'; $_SERVER['SCRIPT_NAME'] = 'pdf'; error_page(404, 'No PDF for this bill', 'This purchase has no PDF bill kept with it.', [], 'search'); }
            header('Content-Type: application/pdf');
            header('Content-Length: ' . filesize($pdf));
            header('Content-Disposition: inline; filename="purchase-bill-' . $id . '.pdf"');
            header('X-Content-Type-Options: nosniff');
            readfile($pdf);
            exit;
        }
        if ($what === 'stmt') {
            mobile_need('customers.view');
            $_GET += ['from' => $from, 'to' => $to];
            require APP_ROOT . '/admin/customers/statement_pdf.php';
        } else {
            mobile_need('bills.view');
            if ($fmt) $_GET['fmt'] = 'receipt';
            require APP_ROOT . '/admin/invoices/pdf.php';
        }
        exit;
    }

    // everything below needs a signed-in app
    $U = token_user();
    mobile_licence_action($a, $U);   // Licence: also while the shop is locked (trial over), so the key can be entered in the app
    licence_json_block();

    // V060: a login limited to its own products opens only those
    if (in_array($a, ['item_prices', 'item_get', 'poster_item', 'item_photo_get', 'item_photo_add', 'item_photo_del', 'item_photo_main', 'item_update', 'item_barcode', 'stock_adjust', 'low_level', 'serials', 'item_serials', 'item_serial_del', 'item_serial_edit', 'item_serials_add', 'item_view'], true)
        || ($a === 'report' && in('kind') === 'item')) item_guard((int) (in('item_id', null) ?? in('id')));

    switch ($a) {
    // ------------------------------------------------------------------------- session
    case 'me':
        out(session_info($U));

    case 'logout':
        q("DELETE FROM mobile_tokens WHERE id = ?", [$U['tid']]);
        out(['ok' => true]);

    case 'pdf_link':
        $what = in('w') === 'stmt' ? 'stmt' : 'bill';
        mobile_need($what === 'stmt' ? 'customers.view' : 'bills.view');
        if ($what === 'stmt') party_guard('customer', (int) in('id')); else party_guard_bill(one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]) ?: null);
        out(['ok' => true, 'url' => pdf_url($what, (int) in('id'), (int) $U['tid'], clean_date(in('from')), clean_date(in('to')), in('fmt') === 'receipt', (string) in('lang'))]);

    case 'bill_share':   // a bill / receipt to send on WhatsApp: PDF link (the app attaches the file), message and phone
        mobile_need('bills.view');
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        require_once APP_ROOT . '/includes/day_bill.php';
        $receipt = in('fmt') === 'receipt';
        $x = bill_with_due($inv); $due = $x['due'];   // money on account counts too
        $paid = round(invoice_paid_total((int) $inv['id']) + $x['on_account'], 2);
        $cid = (int) $inv['customer_id'];
        $walkin = !$cid || $cid === direct_customer_id();
        $bal = $walkin ? null : round(customer_balance($cid), 2);
        $c = $walkin ? null : one("SELECT whatsapp, phone FROM customers WHERE id = ?", [$cid]);
        $lang = send_lang(in('lang'));
        out(['ok' => true, 'lang' => $lang, 'url' => pdf_url('bill', (int) $inv['id'], (int) $U['tid'], '', '', $receipt, $lang),
             'file' => preg_replace('/[^A-Za-z0-9_-]+/', '_', $inv['invoice_no']) . ($receipt ? '_receipt' : '') . '.pdf',
             'phone' => wa_chat_phone((string) ($c['whatsapp'] ?? '') ?: (string) ($c['phone'] ?? '') ?: (string) $inv['customer_phone']),   // WhatsApp opens this chat; Settings → WhatsApp messages switches it off
             'files' => array_map(fn($f) => ['name' => preg_replace('/[^A-Za-z0-9_-]+/', '_', $inv['invoice_no']) . '_file_' . $f['id'] . ($f['pdf'] ? '.pdf' : '.jpg'), 'mime' => $f['pdf'] ? 'application/pdf' : 'image/jpeg',
                 'url' => pdf_url('bfile', (int) $f['id'], (int) $U['tid'])], bill_files((int) $inv['id'])),   // app 1.69: the app asks whether they go along
             'text' => bill_wa_text($inv, $lang, $receipt),   // what is in it: Settings → WhatsApp messages
             'total' => fnum($inv['total']), 'paid' => fnum($paid), 'due' => fnum($due), 'balance' => $bal]);

    case 'bill':   // one bill for the details screen: lines, totals, what is paid and pending, the customer's balance
        mobile_need('bills.view');
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        require_once APP_ROOT . '/includes/day_bill.php';
        $x = bill_with_due($inv);   // money on account counts too: a customer who owes nothing has no unpaid bill
        $paid = round(invoice_paid_total((int) $inv['id']) + $x['on_account'], 2);
        $cid = (int) $inv['customer_id'];
        $walkin = !$cid || $cid === direct_customer_id();
        $incl = (int) $inv['prices_include_gst'] === 1;
        $lines = all("SELECT ii.*, i.unit FROM invoice_items ii LEFT JOIN items i ON i.id = ii.item_id WHERE ii.invoice_id = ? ORDER BY ii.id", [$inv['id']]);
        $pays = all("SELECT amount, mode, paid_on, note FROM customer_payments WHERE invoice_id = ? ORDER BY paid_on, id", [$inv['id']]);
        out(['ok' => true, 'bill' => [
                'id' => (int) $inv['id'], 'no' => $inv['invoice_no'], 'type' => $inv['invoice_type'], 'date' => $inv['invoice_date'],
                'receipt' => (bool) $inv['day_bill_id'], 'customer_id' => $walkin ? null : $cid,
                'party_id' => $cid && party_allowed('customer', $cid) ? $cid : null,   // app 1.69: the name opens the customer, the direct customers' account too
                'customer' => $inv['customer_name'] ?: 'Walk-in', 'phone' => $inv['customer_phone'], 'note' => $inv['customer_note'],
                'subtotal' => fnum($inv['subtotal']), 'discount' => fnum($inv['discount']), 'taxable' => fnum($inv['taxable_value']),
                'cgst' => fnum($inv['cgst']), 'sgst' => fnum($inv['sgst']), 'igst' => fnum($inv['igst']), 'round' => fnum($inv['round_off']),
                'total' => fnum($inv['total']), 'paid' => fnum($paid), 'due' => fnum($x['due']), 'on_account' => fnum($x['on_account']),
                'mode' => $inv['payment_mode'], 'status' => $x['status'], 'notes' => $inv['notes'],
                'balance' => $walkin ? null : round(customer_balance($cid), 2), 'acct' => bill_account($inv)],   // acct (app 1.68): old balance, bill, collection, balance
             'lines' => array_map(fn($l) => ['name' => $l['description'], 'part' => $l['part_number'], 'hsn' => $l['hsn_code'], 'qty' => fqty($l['qty']),
                'unit' => $l['unit'], 'rate' => $incl ? with_gst($l['rate'], $l['gst_rate']) : fnum($l['rate']), 'disc' => fnum($l['discount']),
                'gst' => fnum($l['gst_rate']), 'amount' => fnum($l['amount']), 'serials' => serials_parse($l['serials'] ?? null)], $lines),
             'payments' => array_map(fn($p) => ['amount' => fnum($p['amount']), 'mode' => $p['mode'], 'date' => $p['paid_on'], 'note' => $p['note']], $pays),
             'time' => $inv['created_at'] ? date('h:i A', strtotime($inv['created_at'])) : '',
             'photos' => mobile_bill_photos((int) $inv['id']), 'photo_rights' => mobile_bill_photo_rights(),   // app 1.20+: warranty card …
             'upi' => mobile_bill_upi($inv, $x['due']),   // app 1.30: Collect by UPI (QR + the phone's UPI apps)
             'can_collect' => can('payments.receive'),
             'del' => mobile_del('bill', (int) $inv['id']),   // app 1.77: cancel the bill
             'can_edit' => mobile_bill_edit_block($inv) === null,   // app 1.41: Edit bill (lines, payment, customer)
             'shop' => in('shop') ? share_shop() : null]);

    case 'att_list':   // app 1.68: photos and PDFs with a reminder (of=task) or behind a customer's opening balance (of=opening)
    case 'att_view':
    case 'att_add':
    case 'att_del':
        $of = in('of') === 'task' ? 'task' : 'opening'; $id = (int) in('id'); $fid = (int) in('file_id');
        $rights = mobile_att_rights($of, $id);
        if ($a === 'att_view') {
            $data = $of === 'task' ? scalar("SELECT data FROM reminder_files WHERE id = ? AND reminder_id = ?", [$fid, $id])
                : scalar("SELECT data FROM party_files WHERE id = ? AND party_type = 'customer' AND party_id = ? AND kind = 'opening'", [$fid, $id]);
            if (!$data) fail('File not found.', 404);
            if (bill_file_is_pdf((string) $data)) out(['ok' => true, 'url' => pdf_url($of === 'task' ? 'tfile' : 'ofile', $fid, (int) $U['tid'])]);
            out(['ok' => true, 'photo' => 'data:image/jpeg;base64,' . base64_encode((string) $data)]);
        }
        if ($a === 'att_add') {
            if (!$rights['add']) mobile_need($of === 'task' ? 'reminders.send' : 'customers.edit');
            try {
                file_from_data_url((string) in('file'), (string) in('name'), fn($tmp, $name) => $of === 'task'
                    ? reminder_file_add($id, $tmp, $name, (int) $U['id']) : party_file_add('customer', $id, $tmp, $name, (int) $U['id']));
            } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        }
        if ($a === 'att_del') {
            if (!$rights['del']) mobile_need($of === 'task' ? 'reminders.send' : 'customers.edit');
            if ($of === 'task') reminder_file_delete($id, $fid);
            elseif (one("SELECT id FROM party_files WHERE id = ? AND kind = 'opening'", [$fid])) party_files_delete('customer', $id, [$fid]);
        }
        out(['ok' => true, 'files' => mobile_att_list($of, $id), 'rights' => $rights]);

    case 'bill_photo':   // one photo on a bill, full size (data URI)
        mobile_need('bills.view');
        $f = bill_files_ready() ? one("SELECT * FROM invoice_files WHERE id = ?", [(int) in('photo_id')]) : null;
        $inv = $f ? one("SELECT * FROM invoices WHERE id = ?", [$f['invoice_id']]) : null;
        if (!$f || !$inv) fail('Photo not found.', 404);
        party_guard_bill($inv);
        if (bill_file_is_pdf($f['data'])) out(['ok' => true, 'photo' => MOBILE_PDF_TILE, 'url' => pdf_url('bfile', (int) $f['id'], (int) $U['tid'])]);
        out(['ok' => true, 'photo' => 'data:image/jpeg;base64,' . base64_encode($f['data'])]);

    case 'bill_photo_add':   // a photo (data URL) on a saved bill
        if (!can('bills.create') && !can('bills.edit')) mobile_need('bills.edit');
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        try { bill_file_add_data((int) $inv['id'], (string) in('photo'), (int) $U['id'], (string) in('name')); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'photos' => mobile_bill_photos((int) $inv['id'])]);

    case 'bill_photo_del':
        mobile_need('bills.edit');
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        bill_file_delete((int) $inv['id'], (int) in('photo_id'));
        out(['ok' => true, 'photos' => mobile_bill_photos((int) $inv['id'])]);

    case 'item_prices':   // purchase / selling price / MRP (app 1.58) of a product, typed including GST (same log as the website's item page)
        mobile_need('items.edit');
        $id = (int) in('item_id');
        $it = one("SELECT * FROM items WHERE id = ?", [$id]);
        if (!$it) fail('Product not found.', 404);
        $g = (float) $it['gst_rate'];
        $new = []; $given = false;
        $put = function (string $f, float $v) use (&$new, &$given, $it, $g) { $given = true; if (abs(with_gst((float) $it[$f], $g) - $v) >= 0.005) $new[$f] = without_gst($v, $g); };   // a price left as it was is not written again
        if (in('sale', null) !== null && in('sale') !== '') {
            $v = num(in('sale'));
            if ($v < 0) fail('Enter a selling price.');
            $field = in('ctype') === 'dealer' && (float) $it['dealer_price'] > 0 ? 'dealer_price' : 'sale_price';   // the price the bill used
            $put($field, $v);
        }
        if (in('purchase', null) !== null && in('purchase') !== '') {
            mobile_need('items.cost');
            $v = num(in('purchase'));
            if ($v < 0) fail('Enter a purchase price.');
            $put('purchase_price', $v);
        }
        if (in('mrp', null) !== null) {   // MRP is kept as printed, with GST; empty = none
            $v = num(in('mrp'));
            if ($v < 0) fail('Enter the MRP.');
            $given = true;
            if (abs((float) $it['mrp'] - $v) >= 0.005) $new['mrp'] = $v;
        }
        if (in('dealer', null) !== null) {   // app 1.69: empty = dealers pay the selling price
            $v = num(in('dealer'));
            if ($v < 0) fail('Enter the dealer price.');
            $put('dealer_price', $v);
        }
        if (!$given) fail('Enter a price.');
        $old = one("SELECT purchase_price, sale_price, dealer_price, mrp FROM items WHERE id = ?", [$id]);
        if ($new) { update('items', $new, 'id = :id', ['id' => $id]); log_price_changes($id, $old, $new, 'manual', null, null, true); }
        $it = one("SELECT * FROM items WHERE id = ?", [$id]);
        out(['ok' => true, 'price' => with_gst($it['sale_price'], $g), 'dealer' => with_gst($it['dealer_price'], $g),
             'cost' => can('items.cost') ? with_gst($it['purchase_price'], $g) : null, 'mrp' => fnum($it['mrp'])]);

    // ------------------------------------------------------------------------- dashboard
    case 'dashboard':
        $d = ['ok' => true, 'today' => today()];
        $first = date('Y-m-01', strtotime('-5 months', strtotime(date('Y-m-01'))));
        $months = [];
        for ($t = strtotime($first); $t <= time(); $t = strtotime('+1 month', $t)) $months[date('Y-m', $t)] = date('M', $t);
        $series = function (string $sql, int $params = 1) use ($months, $first): array {
            $got = [];
            foreach (all($sql, array_fill(0, $params, $first)) as $r) $got[$r['ym']] = fnum($r['v']);
            $outp = [];
            foreach ($months as $ym => $label) $outp[] = ['m' => $label, 'v' => $got[$ym] ?? 0.0];
            return $outp;
        };
        if (can('dashboard.view') || can('bills.view')) {
            $d['sales'] = [
                'today'  => fnum(scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date = CURDATE()")),
                'bills_today' => (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date = CURDATE()"),
                'month'  => fnum(scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date >= ?", [date('Y-m-01')])),
                'chart'  => $series("SELECT DATE_FORMAT(invoice_date,'%Y-%m') ym, SUM(total) v FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date >= ? GROUP BY ym"),
                'collected' => $series("SELECT ym, SUM(v) v FROM (
                        SELECT DATE_FORMAT(paid_on,'%Y-%m') ym, amount v FROM customer_payments WHERE account_only = 0 AND " . party_sql('customer', 'customer_id') . " AND amount > 0 AND paid_on >= ?
                        UNION ALL SELECT DATE_FORMAT(invoice_date,'%Y-%m'), paid_amount FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date >= ?) x GROUP BY ym", 2),
            ];
        }
        if (can('customers.view')) {
            $rows = all("SELECT * FROM (" . customers_sql() . ") x WHERE balance > 0.5 ORDER BY balance DESC");
            $d['pending'] = [
                'total'     => fnum(array_sum(array_column($rows, 'balance'))),
                'customers' => count($rows),
                'top'       => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'v' => fnum($r['balance'])], array_slice($rows, 0, 6)),
            ];
        }
        if (can('purchases.view')) {
            $d['purchases'] = [
                'month' => fnum(scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE " . party_purchase_sql() . " AND bill_date >= ?", [date('Y-m-01')])),
                'chart' => $series("SELECT DATE_FORMAT(bill_date,'%Y-%m') ym, SUM(total) v FROM purchases WHERE " . party_purchase_sql() . " AND bill_date >= ? GROUP BY ym"),
                'suppliers' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'v' => fnum($r['v'])],
                    all("SELECT s.id, s.name, SUM(p.total) v FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                         WHERE p.bill_date >= ? AND " . party_purchase_sql('p.') . " GROUP BY s.id, s.name ORDER BY v DESC LIMIT 5", [$first])),
            ];
        }
        if (can('items.view')) $d['stock'] = stock_counts();
        $d['range'] = dashboard_range(clean_date(in('from')) ?: date('Y-m-01'), clean_date(in('to')) ?: today());
        out($d);

    // ------------------------------------------------------------------------- customers
    case 'report':   // app 1.32 Reports: what is behind a bar or a row (product, customer, supplier, bills of a day, an expense category)
        mobile_need('mobile.reports');
        $kind = (string) in('kind');
        $from = clean_date(in('from')) ?: date('Y-m-01'); $to = clean_date(in('to')) ?: today();
        if ($from > $to) [$from, $to] = [$to, $from];
        $P = [$from, $to];
        if ($kind === 'item') {   // a product: sold, who buys it again and again, which suppliers bring it, stock now
            mobile_need('bills.view');
            $id = (int) in('id'); $name = trim((string) in('name'));
            $it = $id ? one("SELECT id, name, part_number, stock_qty, unit FROM items WHERE id = ?", [$id]) : null;
            $match = $it ? 'ii.item_id = ' . (int) $it['id'] : 'ii.description = ' . db()->quote($name);
            $sum = one("SELECT COALESCE(SUM(ii.qty),0) q, COALESCE(SUM(ii.amount),0) v, COUNT(DISTINCT ii.invoice_id) n FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                        WHERE $match AND i.account_only = 0 AND " . party_bill_sql('i.') . " AND i.invoice_date BETWEEN ? AND ?", $P);
            $buyers = can('customers.view') ? all("SELECT c.id, c.name, COUNT(DISTINCT i.id) bills, SUM(ii.qty) q, SUM(ii.amount) v, MAX(i.invoice_date) last
                        FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id JOIN customers c ON c.id = i.customer_id
                        WHERE $match AND i.account_only = 0 AND " . party_bill_sql('i.') . " AND i.invoice_date BETWEEN ? AND ?
                        GROUP BY c.id, c.name ORDER BY bills DESC, q DESC LIMIT 10", $P) : [];
            $sups = $it && can('purchases.view') ? all("SELECT s.id, s.name, SUM(pi.qty + pi.free_qty) q, MAX(p.bill_date) last,
                        SUBSTRING_INDEX(GROUP_CONCAT(ROUND(pi.rate * (1 + pi.gst_rate / 100), 2) ORDER BY p.bill_date DESC, p.id DESC), ',', 1) rate
                        FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id JOIN suppliers s ON s.id = p.supplier_id
                        WHERE pi.item_id = ? AND " . party_purchase_sql('p.') . " GROUP BY s.id, s.name ORDER BY last DESC LIMIT 8", [(int) $it['id']]) : [];
            out(['ok' => true, 'name' => $it ? $it['name'] : $name, 'id' => $it ? (int) $it['id'] : 0, 'code' => $it['part_number'] ?? '',
                 'stock' => $it && can('items.view') ? fqty($it['stock_qty']) : null, 'unit' => $it['unit'] ?? '',
                 'qty' => fqty($sum['q']), 'amount' => fnum($sum['v']), 'bills' => (int) $sum['n'], 'avg' => $sum['q'] > 0 ? fnum($sum['v'] / $sum['q']) : 0.0,
                 'buyers' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'bills' => (int) $r['bills'], 'q' => fqty($r['q']), 'v' => fnum($r['v']), 'last' => $r['last']], $buyers),
                 'suppliers' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'q' => fqty($r['q']), 'rate' => fnum($r['rate']), 'last' => $r['last']], $sups)]);
        }
        if ($kind === 'customer') {   // a customer: what they buy most in the period
            mobile_need('customers.view'); mobile_need('bills.view');
            $id = (int) in('id'); party_guard('customer', $id);
            $c = one("SELECT id, name FROM customers WHERE id = ?", [$id]) ?: fail('Customer not found.', 404);
            $sum = one("SELECT COALESCE(SUM(total),0) v, COUNT(*) n, MAX(invoice_date) last FROM invoices WHERE customer_id = ? AND account_only = 0 AND invoice_date BETWEEN ? AND ?", [$id, $from, $to]);
            $items = all("SELECT MAX(ii.item_id) id, ii.description name, SUM(ii.qty) q, SUM(ii.amount) v, COUNT(DISTINCT i.id) bills FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                          WHERE i.customer_id = ? AND i.account_only = 0 AND i.invoice_date BETWEEN ? AND ? GROUP BY ii.description ORDER BY v DESC LIMIT 12", [$id, $from, $to]);
            out(['ok' => true, 'name' => $c['name'], 'id' => (int) $c['id'], 'amount' => fnum($sum['v']), 'bills' => (int) $sum['n'], 'last' => $sum['last'],
                 'items' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'q' => fqty($r['q']), 'v' => fnum($r['v']), 'bills' => (int) $r['bills']], $items)]);
        }
        if ($kind === 'supplier') {   // a supplier: the products bought from them, last rate
            mobile_need('purchases.view');
            $id = (int) in('id'); party_guard('supplier', $id);
            $sp = one("SELECT id, name FROM suppliers WHERE id = ?", [$id]) ?: fail('Supplier not found.', 404);
            $sum = one("SELECT COALESCE(SUM(total),0) v, COUNT(*) n, MAX(bill_date) last FROM purchases WHERE supplier_id = ? AND bill_date BETWEEN ? AND ?", [$id, $from, $to]);
            $items = all("SELECT it.id, it.name, SUM(pi.qty + pi.free_qty) q, SUM(pi.qty * pi.rate * (1 + pi.gst_rate / 100)) v,
                          SUBSTRING_INDEX(GROUP_CONCAT(ROUND(pi.rate * (1 + pi.gst_rate / 100), 2) ORDER BY p.bill_date DESC, p.id DESC), ',', 1) rate
                          FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id JOIN items it ON it.id = pi.item_id
                          WHERE p.supplier_id = ? AND p.bill_date BETWEEN ? AND ? GROUP BY it.id, it.name ORDER BY v DESC LIMIT 12", [$id, $from, $to]);
            out(['ok' => true, 'name' => $sp['name'], 'id' => (int) $sp['id'], 'amount' => fnum($sum['v']), 'bills' => (int) $sum['n'], 'last' => $sum['last'],
                 'items' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'q' => fqty($r['q']), 'v' => fnum($r['v']), 'rate' => fnum($r['rate'])], $items)]);
        }
        if ($kind === 'bills') {   // bills of a day / month bar, of a payment mode or of GST / cash
            mobile_need('bills.view');
            $w = ''; $mode = (string) in('mode'); $type = (string) in('type');
            if ($type === 'gst') $w .= " AND i.invoice_type = 'gst'"; elseif ($type === 'cash') $w .= " AND i.invoice_type <> 'gst'";
            if ($mode !== '') $w .= $mode === 'Cash' ? " AND (i.payment_mode IN ('', 'Cash', 'Credit') OR i.payment_mode IS NULL) AND i.paid_amount > 0"
                                  : ($mode === 'Bank' ? " AND i.payment_mode = 'Bank Transfer' AND i.paid_amount > 0" : ' AND i.payment_mode = ' . db()->quote($mode) . ' AND i.paid_amount > 0');
            $rows = all("SELECT i.id, i.invoice_no, i.invoice_date, i.customer_id, i.total, i.paid_amount, i.status, COALESCE(c.name, '') customer FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id
                         WHERE i.account_only = 0 AND " . party_bill_sql('i.') . " AND i.invoice_date BETWEEN ? AND ? $w ORDER BY i.invoice_date DESC, i.id DESC LIMIT 200", $P);
            out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'no' => $r['invoice_no'], 'date' => $r['invoice_date'], 'customer' => $r['customer'],
                 'total' => fnum($r['total']), 'paid' => fnum($r['paid_amount']), 'status' => $r['status']], bills_with_due($rows)),
                 'total' => fnum(array_sum(array_column($rows, 'total')))]);
        }
        if ($kind === 'purchases') {   // purchase bills of a bar
            mobile_need('purchases.view');
            $rows = all("SELECT p.id, p.bill_no, p.bill_date, p.total, s.name supplier FROM purchases p JOIN suppliers s ON s.id = p.supplier_id
                         WHERE " . party_purchase_sql('p.') . " AND p.bill_date BETWEEN ? AND ? ORDER BY p.bill_date DESC, p.id DESC LIMIT 200", $P);
            out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'no' => (string) $r['bill_no'], 'date' => $r['bill_date'], 'supplier' => $r['supplier'], 'total' => fnum($r['total'])], $rows),
                 'total' => fnum(array_sum(array_column($rows, 'total')))]);
        }
        if ($kind === 'expenses') {   // an expense category
            mobile_need('expenses.view');
            $cat = (string) in('cat');
            $rows = all("SELECT id, category, amount, spent_on, note FROM expenses WHERE spent_on BETWEEN ? AND ?" . ($cat !== '' ? ' AND category = ?' : '')
                        . (party_scoped() ? ' AND created_by = ' . (int) $U['id'] : '') . " ORDER BY spent_on DESC, id DESC LIMIT 200", $cat !== '' ? [$from, $to, $cat] : $P);
            out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'cat' => $r['category'], 'amount' => fnum($r['amount']), 'date' => $r['spent_on'], 'note' => (string) $r['note']], $rows),
                 'total' => fnum(array_sum(array_column($rows, 'amount')))]);
        }
        fail('Unknown report.');

    case 'profile_save':   // app 1.32: my name and profile (V058)
        try { profile_save((int) $U['id'], ['name' => in('name'), 'dob' => in('dob'), 'blood_group' => in('blood_group'), 'phone' => in('phone'),
                                            'address' => in('address'), 'emergency_contact' => in('emergency_contact')]); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'name' => (string) scalar("SELECT name FROM users WHERE id = ?", [(int) $U['id']]), 'profile' => profile_get((int) $U['id']) + ['ready' => profile_ready()]]);

    case 'find':   // app 1.64: the Search button — customers, suppliers, products, bills in one go
        require_once APP_ROOT . '/includes/find.php';
        out(['ok' => true] + find_all((string) in('q')));

    case 'customers':
        mobile_need('customers.view');
        $term = trim((string) in('q'));
        // Home → Collect (app 1.78.1+ sends latest=1): without a search, the customers of the latest bills / payments come first, then the highest due.
        // Customers → Highest due is the highest balance only.
        $ids = $term === '' && !in_array(in('sort'), ['new', 'az'], true) && (in('sort') !== 'due' || in('latest')) ? implode(',', customers_recent_ids()) : '';
        $latest = $ids !== '' ? "FIELD(id, $ids) = 0, FIELD(id, $ids), " : '';
        $sort = ['due' => $latest . 'balance DESC, last_activity DESC', 'new' => 'id DESC', 'az' => 'name, id'][in('sort')]
            ?? 'last_activity DESC, ' . $latest . 'id DESC';   // recent: latest bill / payment first, the last one entered on top of its day ('name' of older apps too)
        if ($term === '') {
            $rows = all("SELECT * FROM (" . customers_sql() . " WHERE c.active = 1) x ORDER BY $sort LIMIT 300");
        } else {
            $like = '%' . $term . '%';
            $rows = all("SELECT * FROM (" . customers_sql() . " WHERE c.active = 1 AND (c.name LIKE ? OR c.legal_name LIKE ? OR c.phone LIKE ? OR c.vehicle_no LIKE ?)) x
                         ORDER BY (name LIKE ?) DESC, $sort LIMIT 100", [$like, $like, $like, $like, $term . '%']);
        }
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => $r['phone'],
            'type' => $r['customer_type'], 'state' => (string) ($r['state_code'] ?? ''), 'balance' => fnum($r['balance']), 'due_days' => $r['due_days'], 'bills' => (int) $r['bills'], 'last_bill' => $r['last_bill']], with_due_days('customer', $rows))]);

    case 'customer':
        mobile_need('customers.view');
        $id = (int) in('id');
        $c = one("SELECT * FROM (" . customers_sql() . ") x WHERE id = ?", [$id]);
        if (!$c) fail('Customer not found.', 404);
        $geo = customer_geo_ready() ? one("SELECT latitude, longitude FROM customers WHERE id = ?", [$id]) : null;
        $bills = can('bills.view') ? bills_with_due(all("SELECT i.id, i.customer_id, i.invoice_no, i.invoice_date, i.total, i.status
             FROM invoices i WHERE i.customer_id = ? ORDER BY i.invoice_date DESC, i.id DESC LIMIT 200", [$id])) : [];
        foreach ($bills as &$b) { $b['id'] = (int) $b['id']; $b['total'] = fnum($b['total']); $b['due'] = fnum($b['due']); }
        unset($b);
        out(['ok' => true, 'customer' => [
            'id' => (int) $c['id'], 'name' => $c['name'], 'legal_name' => $c['legal_name'], 'type' => $c['customer_type'],
            'state' => (string) ($c['state_code'] ?? ''),   // app 1.26+: New bill from the customer screen (IGST or not)
            'phone' => $c['phone'], 'whatsapp' => $c['whatsapp'], 'gstin' => $c['gstin'], 'address' => $c['address'],
            'opening_balance' => fnum($c['opening_balance']), 'balance' => fnum($c['balance']), 'bills' => (int) $c['bills'],
            'wa' => $c['whatsapp'] || $c['phone'] ? wa_link($c['whatsapp'] ?: $c['phone'], '') : null,
            'geo_ok' => customer_geo_ready(), 'lat' => isset($geo['latitude']) ? (float) $geo['latitude'] : null, 'lng' => isset($geo['longitude']) ? (float) $geo['longitude'] : null,
            'photo' => mobile_shop_photo($id), 'old_files' => count(party_files('customer', $id)),   // app 1.68: photos / PDFs behind the opening balance
            'del' => mobile_del('customer', $id),
        ], 'bills' => $bills]);

    case 'due_text':            // app 1.65: Reminders → ^ → Send reminder on WhatsApp: the shop's own due text (Settings → WhatsApp messages)
        mobile_need('customers.view');
        $c = one("SELECT * FROM (" . customers_sql() . ") x WHERE id = ?", [(int) in('id')]);
        if (!$c) fail('Customer not found.', 404);
        $ph = (string) ($c['whatsapp'] ?: $c['phone']);
        if (preg_replace('/\D+/', '', $ph) === '') fail('This customer has no phone number.');
        $text = due_message($c['name'], (float) $c['balance'], send_lang((string) in('lang', '')));
        out(['ok' => true, 'text' => $text, 'wa' => wa_link($ph, $text), 'balance' => fnum($c['balance'])]);

    case 'payment_photo':       // app 1.54: one photo of a payment, full size (data URI)
    case 'payment_photo_add':   // a photo (data URL) with a saved payment
    case 'payment_photo_del':
        $kind = in('kind') === 'supplier' ? 'supplier' : 'customer';
        $p = payment_files_ready() ? payment_files_payment($kind, (int) in('id')) : null;
        if (!$p) fail('Payment not found.', 404);
        party_guard($kind, (int) $p['party_id']);
        if (!payment_files_can_view($kind)) mobile_need($kind === 'supplier' ? 'suppliers.view' : 'customers.view');
        if ($a === 'payment_photo') {
            $data = scalar("SELECT data FROM payment_files WHERE id = ? AND kind = ? AND payment_id = ?", [(int) in('photo_id'), $kind, (int) $p['id']]);
            if (!$data) fail('Photo not found.', 404);
            out(['ok' => true, 'photo' => 'data:image/jpeg;base64,' . base64_encode((string) $data)]);
        }
        if ($a === 'payment_photo_add') {
            if (!payment_files_can_add($kind)) mobile_need($kind === 'supplier' ? 'suppliers.pay' : 'payments.receive');
            try { payment_file_add_data($kind, (int) $p['id'], (string) in('photo'), (int) $U['id']); }
            catch (RuntimeException $e) { fail($e->getMessage()); }
        } else {
            if (!payment_files_can_delete()) mobile_need('payments.delete');
            payment_file_delete($kind, (int) $p['id'], (int) in('photo_id'));
        }
        out(['ok' => true] + mobile_payment_photos($kind, (int) $p['id']));

    case 'ledger':
        mobile_need('customers.view');
        $from = clean_date(in('from')); $to = clean_date(in('to'));
        party_guard('customer', (int) in('id'));
        $L = customer_ledger((int) in('id'), $from, $to);
        require_once APP_ROOT . '/includes/delete_requests.php';
        require_once APP_ROOT . '/includes/payment_edit.php';
        $asked = delreq_pending_ids('cpay');
        $pics = payment_files_counts('customer', (int) in('id'));   // app 1.54
        out(['ok' => true, 'from' => $from, 'to' => $to, 'opening' => $L['opening'], 'debit' => $L['debit'], 'credit' => $L['credit'], 'closing' => $L['closing'],
             'del_ok' => delreq_can_ask('cpay'),   // app 1.26+: a 🗑 on payment rows
             'edit_ok' => payments_can_edit(),   // app 1.60: ✎ on money already collected
             'rows' => array_map(fn($r) => ['date' => $r['date'], 'type' => $r['type'], 'id' => $r['id'], 'ref' => $r['ref'], 'text' => $r['particulars'],
                                            'invoice_id' => $r['invoice_id'], 'debit' => fnum($r['debit']), 'credit' => fnum($r['credit']), 'balance' => fnum($r['balance']),
                                            'photos' => $r['type'] === 'payment' ? $pics[(int) $r['id']] ?? 0 : 0,
                                            'asked' => $r['type'] === 'payment' && isset($asked[(int) $r['id']])], array_reverse($L['rows']))]);   // newest first (each row keeps its own running balance)

    case 'timeline':   // the WhatsApp statement picture (same as the website's due reminder): pending, each day's sales and payments, balance
        mobile_need('customers.view');
        $id = (int) in('id');
        party_guard('customer', $id);
        $c = one("SELECT id, name, phone, whatsapp FROM customers WHERE id = ?", [$id]);
        if (!$c) fail('Customer not found.', 404);
        $to = clean_date(in('to')) ?: today();
        $from = clean_date(in('from'));
        if ($from && $from > $to) [$from, $to] = [$to, $from];
        $T = customer_timeline($id, $from, $to);
        $T['all'] = !$from;
        $phone = preg_replace('/\D+/', '', (string) ($c['whatsapp'] ?: $c['phone']));
        if (strlen($phone) === 10) $phone = '91' . $phone;
        out(['ok' => true, 'tl' => $T, 'customer' => $c['name'], 'phone' => (string) ($c['whatsapp'] ?: $c['phone']),
             'wa' => strlen($phone) >= 11 ? $phone : '', 'today' => today(), 'shop' => share_shop()]);

    case 'customer_save':
        $id = (int) in('id');
        mobile_need($id ? 'customers.edit' : 'customers.create');
        if ($id) party_guard('customer', $id);
        $old = $id ? one("SELECT * FROM customers WHERE id = ?", [$id]) : null;
        if ($id && !$old) fail('Customer not found.', 404);
        $name = trim((string) in('name'));
        if ($name === '') fail('Enter the customer\'s name.');
        if (mb_strlen($name) > 150) fail('Name is too long — 150 characters at most.');
        $type = in('type') === 'dealer' ? 'dealer' : 'retail';
        // same checks as the website's customer form (includes/validate.php); not sent = not checked (kept below)
        [$gstin, $why] = v_gstin((string) in('gstin')); if ($why && in('gstin', null) !== null) fail($why);
        [$phone, $why] = v_phone((string) in('phone')); if ($why && in('phone', null) !== null) fail($why);
        if (mb_strlen(trim((string) in('address'))) > 400) fail('Address is too long — 400 characters at most.');
        // only the fields the app shows; everything else (vehicles, legal name, day bill …) stays as the web set it
        $data = ['name' => $name, 'customer_type' => $type, 'phone' => $phone, 'gstin' => $gstin,
                 'address' => trim((string) in('address')) ?: null,
                 // app 1.12.1+: amount + ob_kind owe / adv (an advance is kept as a minus balance); older apps send the signed number
                 'opening_balance' => in('ob_kind') === 'adv' ? -abs(num(in('opening_balance'))) : (in('ob_kind') === 'owe' ? abs(num(in('opening_balance'))) : num(in('opening_balance')))];
        if ($old) foreach (['customer_type' => 'type', 'phone' => 'phone', 'gstin' => 'gstin', 'address' => 'address', 'opening_balance' => 'opening_balance'] as $col => $k) {
            if (in($k, null) === null) $data[$col] = $old[$col];   // not sent: keep what is there
        }
        if (customer_geo_ready() && in('latitude', null) !== null) {   // shop location (V044): only when the app sends it
            try { [$data['latitude'], $data['longitude']] = geo_clean(in('latitude'), in('longitude')); }
            catch (RuntimeException $e) { fail($e->getMessage()); }
        }
        $phone = $data['phone']; $gstin = $data['gstin']; $type = $data['customer_type'];
        if ($gstin && strlen($gstin) >= 2 && ctype_digit(substr($gstin, 0, 2))) $data['state_code'] = substr($gstin, 0, 2);
        if (!$old || !$old['whatsapp'] || $old['whatsapp'] === $old['phone']) $data['whatsapp'] = $phone && preg_match('/^[6-9]\d{9}$/', $phone) ? $phone : null;   // a landline gets no WhatsApp
        if ($type === 'dealer' && !($old['legal_name'] ?? null)) $data['legal_name'] = $name;   // dealer needs a legal name: the web form can change it
        if ($gstin && ($old['day_bill'] ?? 0)) $data['day_bill'] = 0;                           // a GSTIN customer gets their own bills
        if ($id) {
            require_once APP_ROOT . '/includes/customer_sync.php';
            db()->beginTransaction();
            try { update('customers', $data, 'id = :id', ['id' => $id]); sync_customer_to_bills($id, $old, $data + $old); db()->commit(); }
            catch (Throwable $e) { db()->rollBack(); throw $e; }
        } else {
            $id = insert('customers', $data + ['active' => 1]);
            party_map_new('customer', (int) $id);
        }
        $warn = '';   // shop photo: a picture the app already shrank, as a data URL; the customer is saved even if it fails
        if (in('photo_remove')) party_shop_photo_delete('customer', $id);
        if (is_string($pic = in('photo', null)) && $pic !== '') {
            try { party_shop_photo_set_data('customer', $id, $pic, (int) $U['id']); }
            catch (Throwable $e) { $warn = 'Shop photo not saved: ' . $e->getMessage(); }
        }
        out(['ok' => true, 'id' => $id, 'warn' => $warn]);

    case 'payment':
        mobile_need('payments.receive');
        $id = (int) in('customer_id');
        party_guard('customer', $id);
        if (!one("SELECT id FROM customers WHERE id = ?", [$id])) fail('Customer not found.', 404);
        $amt = num(in('amount'));
        if ($amt <= 0) fail('Enter the amount received.');
        $invId = (int) in('invoice_id') ?: null;
        if ($invId && !one("SELECT id FROM invoices WHERE id = ? AND customer_id = ?", [$invId, $id])) $invId = null;
        $paidOn = clean_date(in('paid_on')) ?: today();
        if ($paidOn > today()) fail('The date is in the future.');
        $mode = in('mode');
        $mode = in_array($mode, ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? $mode : 'Cash';
        try {   // app 1.75: with its account (and a cheque the bank already passed), both or neither
            $pid = in_tx(function () use ($id, $amt, $mode, $paidOn, $invId, $U) {
                $pid = customer_payment_receive($id, $amt, $mode, $paidOn, $invId, (string) in('note'), (int) $U['id']);
                pay_account_after('customer_payments', (int) $pid, $mode, pay_account_input('in'), (int) $U['id']);
                return $pid;
            });
        } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        $warn = mobile_payment_photos_save('customer', (int) $pid, (int) $U['id']);
        $slip = customer_payment_slip((int) $pid); if ($slip) $slip['wa'] = wa_chat_phone($slip['wa']);   // the receipt picture: old balance, received, balance now
        out(['ok' => true, 'id' => $pid, 'balance' => customer_balance($id), 'warn' => $warn, 'slip' => $slip ? $slip + mobile_payment_photos('customer', (int) $pid) + ['shop' => share_shop(), 'del' => mobile_del('cpay', (int) $pid), 'edit' => mobile_pay_edit('cpay', (int) $pid)] : null]);

    case 'pay_qr':   // app 1.62: the shop's UPI QR with an amount, for a customer who pays now
        mobile_need('payments.receive');
        if ($bid = (int) in('invoice_id')) {   // for one bill (walk-in customers too)
            $pb = one("SELECT * FROM invoices WHERE id = ?", [$bid]);
            if (!$pb) fail('Bill not found.', 404);
            party_guard_bill($pb);
            $note = 'Bill ' . $pb['invoice_no'];
        } else {
            party_guard('customer', (int) in('customer_id'));
            $cn = (string) scalar("SELECT name FROM customers WHERE id = ?", [(int) in('customer_id')]);
            if ($cn === '') fail('Customer not found.', 404);
            $note = 'Payment ' . mb_substr($cn, 0, 40);
        }
        require_once APP_ROOT . '/includes/upi.php';
        $vpa = trim((string) in('vpa', ''));
        if ($vpa !== '' && !in_array(strtolower($vpa), array_map('strtolower', upi_ids()), true)) fail('This UPI ID is not saved for the shop.');
        $pq = upi_collect_qr((float) in('amount'), $note, $vpa);
        if (!$pq) fail(upi_pay_id() === '' ? 'Add your UPI ID or payment QR in Settings first.' : 'Enter the amount first.');
        out(['ok' => true, 'upi' => $pq, 'ids' => upi_ids(), 'can_add' => can('settings.company')]);

    case 'upi_add':   // app 1.62: one more UPI ID of the shop, offered when a QR is sent
        mobile_need('settings.company');
        require_once APP_ROOT . '/includes/upi.php';
        $vpa = preg_replace('/\s+/', '', (string) in('vpa'));
        if (!preg_match(UPI_ID_PATTERN, $vpa)) fail('This UPI ID does not look right. It should be like name@okaxis.');
        if (upi_pay_id() === '') save_setting('upi_id', $vpa);
        elseif (!in_array(strtolower($vpa), array_map('strtolower', upi_ids()), true)) upi_ids_save(setting('upi_ids', '') . "\n" . $vpa);
        out(['ok' => true, 'ids' => upi_ids()]);

    case 'collections':   // Home → Collect: what was collected in a period (includes/collections.php)
        require_once APP_ROOT . '/includes/collections.php';
        if (!collections_allowed()) mobile_need('payments.receive');
        $from = clean_date(in('from')) ?: today(); $to = clean_date(in('to')) ?: $from;
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? in('mode') : '';
        out(['ok' => true] + collections_list($from, $to, $mode));

    case 'customer_slip':   // the receipt of an earlier payment (from the customer's ledger)
        mobile_need('customers.view');
        $slip = customer_payment_slip((int) in('id')); if ($slip) $slip['wa'] = wa_chat_phone($slip['wa']);
        if (!$slip) fail('Payment not found.', 404);
        party_guard('customer', $slip['customer_id']);
        out(['ok' => true, 'slip' => $slip + mobile_payment_photos('customer', (int) $slip['id']) + ['shop' => share_shop(), 'del' => mobile_del('cpay', (int) $slip['id']), 'edit' => mobile_pay_edit('cpay', (int) $slip['id'])]]);

    case 'payment_update':   // change a customer payment: amount, mode, date, note, bill (direction stays)
        require_once APP_ROOT . '/includes/payment_edit.php';
        if (!payments_can_edit()) fail('Your role may not change payments. Ask the admin.', 403);
        $id = (int) in('id');
        $cid = (int) scalar("SELECT customer_id FROM customer_payments WHERE id = ?", [$id]);
        if (!$cid) fail('Payment not found.', 404);
        party_guard('customer', $cid);
        try { customer_payment_update($id, ['amount' => in('amount'), 'mode' => in('mode'), 'paid_on' => in('paid_on'), 'note' => in('note'), 'invoice_id' => in('invoice_id'), 'acc' => pay_account_input('in')]); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        $slip = customer_payment_slip($id); if ($slip) $slip['wa'] = wa_chat_phone($slip['wa']);
        out(['ok' => true, 'balance' => customer_balance($cid), 'slip' => $slip + mobile_payment_photos('customer', $id) + ['shop' => share_shop(), 'del' => mobile_del('cpay', $id), 'edit' => mobile_pay_edit('cpay', $id)]]);

    case 'bill_paid':          // app 1.60: the "Paid at billing" entry of the ledger, for its edit form
    case 'bill_paid_update':   // … amount, mode, and whether it was for this bill or the old dues
        require_once APP_ROOT . '/includes/payment_edit.php';
        if (!payments_can_edit()) fail('Your role may not change payments. Ask the admin.', 403);
        $I = bill_paid_info((int) in('id'));
        if (!$I) fail('Bill not found.', 404);
        party_guard_bill(one("SELECT * FROM invoices WHERE id = ?", [$I['id']]));
        if ($a === 'bill_paid') out(['ok' => true, 'bill' => $I]);
        try { $msg = bill_paid_update($I['id'], ['amount' => in('amount'), 'mode' => in('mode'), 'for' => in('for'), 'acc' => pay_account_input('in')], (int) $U['id']); }
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'msg' => $msg, 'customer_id' => $I['customer_id'], 'balance' => round(customer_balance($I['customer_id']), 2)]);

    // ------------------------------------------------------------------------- billing (new GST / cash bill)
    case 'bill_start':   // what the new-bill screen needs: the walk-in customer, the shop's state, recent bills
        if (!mobile_doc_kinds()) mobile_need('bills.create');
        require_once APP_ROOT . '/includes/day_bill.php';
        $direct = direct_customer_id();
        $prefix = setting('invoice_prefix', 'VEN');   // next numbers, shown on the new bill (the real one is given on save)
        out(['ok' => true, 'direct_id' => $direct ?: null, 'state_code' => (string) setting('company_state_code', '33'),
             'next_no' => ['gst' => next_invoice_no($prefix, today()), 'non_gst' => next_doc_no('invoices', 'invoice_no', $prefix . '/C')], 'today' => today(),
             'dates' => ['filed' => gst_filed_upto(), 'late_month' => date('F Y', strtotime(gst_late_period() . '-01'))],   // app 1.48: the bill date can be chosen
             'gstin' => (string) setting('company_gstin', ''), 'modes' => ['Cash', 'UPI', 'Card', 'Bank Transfer', 'Credit'], 'gst' => gst_on(),
             'photo_rights' => mobile_bill_photo_rights(),   // app 1.20+: photos with the bill (warranty card …)
             'recent' => can('bills.view') ? array_map(fn($b) => ['id' => (int) $b['id'], 'no' => $b['invoice_no'], 'date' => $b['invoice_date'], 'type' => $b['invoice_type'],
                    'customer' => $b['customer_name'], 'total' => fnum($b['total']), 'status' => $b['status']],
                bills_with_due(all("SELECT id, invoice_no, invoice_date, invoice_type, customer_id, customer_name, total, status FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " ORDER BY id DESC LIMIT 30"))) : []]);

    case 'bill_items':   // product search for a bill: price for this customer's type, including GST
        if (!mobile_doc_kinds()) mobile_need('bills.create');
        $term = trim((string) in('q'));
        $ctype = in('ctype') === 'dealer' ? 'dealer' : 'retail';
        $P = [];
        $w = 'active = 1 AND ' . item_sql('id');   // V060: a login limited to its own products
        if ($ids = array_filter(array_map('intval', explode(',', (string) in('ids'))))) {   // re-price products already on the bill
            $w .= ' AND id IN (' . implode(',', $ids) . ')'; $term = '';
        } elseif ($term !== '') array_push($P, "%$term%", "%$term%", "%$term%", "%$term%", $term);
        // recently used products first (newest sale / purchase / adjustment), never used last; a search keeps names starting with it on top
        $run = fn(string $or = '', array $op = []) => all("SELECT * FROM items WHERE $w" . ($term !== '' ? " AND (name LIKE ? OR part_number LIKE ? OR mfr_part_no LIKE ? OR brand LIKE ? OR barcode = ?$or)" : '') . " ORDER BY " . ($term !== '' ? '(name LIKE ?) DESC, ' : '') . item_last_used_sql() . " DESC, id DESC LIMIT 60",
                    $term !== '' ? [...$P, ...$op, $term . '%'] : $P);
        [$rows, $units] = $term !== '' ? serials_search($term, $run) : [$run(), []];   // app 1.51: scan a battery's serial number
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => $r['part_number'], 'brand' => $r['brand'],
            'hsn' => $r['hsn_code'], 'unit' => $r['unit'], 'qty' => fqty($r['stock_qty']), 'gst' => fnum($r['gst_rate']),
            'price' => item_price_for($r, $ctype, true), 'sale' => with_gst($r['sale_price'], $r['gst_rate']), 'dealer' => with_gst($r['dealer_price'], $r['gst_rate']), 'mrp' => fnum($r['mrp']), 'sn' => serials_unit_info($units[(int) $r['id']] ?? null),
            'serial' => serials_ready() && !empty($r['has_serial']),   // app 1.21+: ask for the serial numbers
            'cost' => can('items.cost') ? with_gst($r['purchase_price'], $r['gst_rate']) : null], $rows)]);

    case 'serials':   // serial numbers of a product in stock, for the bill's serial picker (oldest first)
        mobile_need('bills.create');
        out(['ok' => true, 'rows' => serials_in_stock((int) in('item_id'), trim((string) in('q')), 200)]);

    case 'item_serials':   // app 1.55: a product's numbers in stock, for Edit product and purchases; free = entered on the product, on no purchase yet
        if (!can('purchases.create')) mobile_need('items.edit');
        out(['ok' => true, 'rows' => !serials_ready() ? [] : array_map(fn($r) => ['sn' => $r['serial'], 'free' => $r['purchase_id'] === null, 'can' => serials_can_change((int) $r['purchase_id'])],
            all("SELECT serial, purchase_id FROM item_serials WHERE item_id = ? AND status = 'in_stock' ORDER BY purchase_id IS NOT NULL, id LIMIT 500", [(int) in('item_id')]))]);

    case 'item_serial_del':   // app 1.55: a wrongly entered number off the product
        mobile_need('items.edit');
        try { serials_change((int) in('item_id'), (string) in('serial')); } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true]);

    case 'item_serial_edit':   // app 1.58: a wrongly entered number corrected (on its purchase too)
        mobile_need('items.edit');
        try { $sn = serials_change((int) in('item_id'), (string) in('serial'), (string) in('new')); } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'serial' => $sn]);

    case 'item_serials_add':   // app 1.56: numbers of units in stock, from the product page's + (the product is marked "has serial numbers")
        mobile_need('items.edit');
        $it = one("SELECT id FROM items WHERE id = ?", [(int) in('item_id')]) ?: fail('Product not found.', 404);
        if (!serials_ready()) fail('Serial numbers need a website update.');
        $L = serials_parse(mb_substr((string) in('serials'), 0, 20000));
        if (!$L) fail('Enter at least one serial number.');
        [$n, $notes] = serials_add_to_item((int) $it['id'], $L);
        if (!$n && $notes) fail(implode(' ', $notes));
        q("UPDATE items SET has_serial = 1 WHERE id = ?", [(int) $it['id']]);
        out(['ok' => true, 'added' => $n, 'warn' => implode(' ', $notes)]);

    case 'bill_save':   // same rules as a new bill on the website (admin/invoices/edit.php), without the extras
        mobile_need('bills.create');
        require_once APP_ROOT . '/includes/invoice_calc.php';
        require_once APP_ROOT . '/includes/day_bill.php';
        require_once APP_ROOT . '/includes/serials.php';
        require_once APP_ROOT . '/includes/stock_ops.php';
        $type = in('type') === 'non_gst' ? 'non_gst' : 'gst';
        if ($type === 'gst' && !gst_on()) fail('GST billing is switched off for this shop (website → Settings → Company & invoice). Make a cash bill.');
        if ($lim = edition_limit_msg('invoices')) fail(html_entity_decode(strip_tags($lim)), 403);
        $lines = [];
        foreach ((array) in('lines', []) as $l) {
            $iid = (int) ($l['item_id'] ?? 0);
            $qty = num($l['qty'] ?? 0);
            if ($qty <= 0) continue;
            $it = $iid ? one("SELECT * FROM items WHERE id = ?", [$iid]) : null;
            $desc = trim((string) ($l['desc'] ?? '')) ?: ($it['name'] ?? '');
            if ($desc === '') continue;
            $lines[] = ['item_id' => $it ? (int) $it['id'] : null, 'pn' => (string) ($it['part_number'] ?? ''), 'desc' => mb_substr($desc, 0, 255),
                        'hsn' => (string) ($it['hsn_code'] ?? ''), 'qty' => $qty, 'rate' => max(0, num($l['rate'] ?? 0)),
                        'disc' => max(0, num($l['disc'] ?? 0)), 'gst' => $it ? (float) $it['gst_rate'] : num($l['gst'] ?? 0),
                        'serials' => mb_substr((string) ($l['serials'] ?? ''), 0, 4000)];   // app 1.21+: battery … serial numbers
        }
        if (!$lines) fail('Add at least one product.');
        $custId = (int) in('customer_id') ?: null;
        if ($custId) party_guard('customer', $custId);
        $c = $custId ? one("SELECT * FROM customers WHERE id = ?", [$custId]) : null;
        if ($custId && !$c) fail('Customer not found.', 404);
        $custName = $c ? $c['name'] : (mb_substr(trim((string) in('customer_name')), 0, 150) ?: 'Walk-in');
        $custPhone = $c ? ($c['whatsapp'] ?: $c['phone']) : (mb_substr(trim((string) in('customer_phone')), 0, 20) ?: null);
        $companyState = (string) setting('company_state_code', '33');
        if (!$custId && in('mode') === 'Credit') fail('Choose the customer for a credit bill.');
        $isInter = $type === 'gst' && $c && $c['state_code'] && $c['state_code'] !== $companyState ? 1 : 0;   // other state: IGST
        if (is_direct_sale($custId, $type)) $isInter = 0;
        $incl = $type === 'gst' ? 1 : 0;   // the app always shows prices including GST
        $billDate = clean_date(in('date')) ?: today();   // app 1.48: the bill date can be chosen
        if ($billDate > today()) fail('The bill date is in the future.');
        $late = $type === 'gst' && $billDate < date('Y-m-01') && gst_month_filed($billDate);   // that month's GST is filed: a late bill, as on the website
        if ($late && !gst_late_ready()) fail('GST for that month is filed. Late bills need a database update on the website first.');
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank Transfer', 'Credit'], true) ? in('mode') : 'Cash';
        $bankMsg = null;   // app 1.69: a bill made from a bank message about money that came in
        if (is_array(in('bank_msg', null)) && $mode !== 'Credit') {
            mobile_need('payments.receive');
            require_once APP_ROOT . '/includes/bank_messages.php';
            try { $bankMsg = bank_messages_ready() ? bank_message_clean(in('bank_msg')) : null; } catch (RuntimeException $e) { fail($e->getMessage()); }
            if ($bankMsg && bank_message_answered($bankMsg)) fail('This bank message is already saved.');
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            [$lines, $tot] = compute_bill($lines, $type, (bool) $incl, (bool) $isInter, max(0, num(in('extra_discount'))));
            $total = $tot['total'];
            $given = $mode === 'Credit' ? 0.0 : max(0, in('paid', null) === null || in('paid') === '' ? $total : num(in('paid')));
            [$paid, $oldFirst] = bill_paid_split($custId, $given, $total, (string) in('paid_for'));   // app 1.60: for this bill, or the old dues first
            $dayBill = !$late && is_direct_sale($custId, $type) ? open_day_bill($billDate, (int) $U['id']) : null;
            $prefix = setting('invoice_prefix', 'VEN');
            $invNo = $late ? next_late_invoice_no($prefix, $billDate) : ($dayBill ? next_receipt_no($dayBill)
                   : ($type === 'gst' ? next_invoice_no($prefix, $billDate) : next_doc_no('invoices', 'invoice_no', $prefix . '/C')));
            $invId = insert('invoices', [
                'invoice_no' => $invNo, 'invoice_type' => $type, 'day_bill_id' => $dayBill['id'] ?? null,
                'customer_id' => $custId, 'customer_name' => $custName, 'customer_phone' => $custPhone,
                'invoice_date' => $billDate, 'is_interstate' => $isInter, 'prices_include_gst' => $incl,
            ] + $tot + [
                'paid_amount' => $paid, 'payment_mode' => $oldFirst > 0 && $paid < 0.01 ? 'Credit' : $mode,
                'status' => $paid <= 0 ? 'unpaid' : ($paid + 0.01 >= $total ? 'paid' : 'partial'),
                'notes' => mb_substr(trim((string) in('notes')), 0, 500) ?: null,
                'created_by' => $U['id'],
            ] + ($late ? ['gst_period' => gst_late_period()] : []));
            foreach ($lines as $l) {
                insert('invoice_items', bill_line_row($invId, $l, $type));
                if ($l['item_id']) move_stock((int) $l['item_id'], -$l['qty'], 'sale', 'invoice', $invId, 'Bill ' . $invNo);
            }
            $warn = serials_sell_invoice((int) $invId, $billDate);
            $free = apply_bill_offers((int) $invId, (int) $U['id']);
            $billAcc = pay_account_input('in');   // app 1.76: merchant QR or the bank account
            $extraMsg = $mode === 'Credit' ? [] : bill_extra_paid($custId, $given, $total, $mode, $billDate, $invNo, (int) $U['id'], $oldFirst, (bool) in('keep_extra'), bill_account_for($mode, $billAcc));   // more than the bill: to the old balance
            bill_account_set((int) $invId, $billAcc);
            if ($bankMsg) bank_message_bill($bankMsg, (int) $invId, $custId, $invNo, (int) $U['id']);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); if ($bankMsg && $e instanceof RuntimeException && !$e instanceof PDOException) fail($e->getMessage()); throw $e; }
        if (!$dayBill) { try { require_once APP_ROOT . '/includes/invoice_pdf.php'; save_invoice_pdf((int) $invId); } catch (Throwable $e) { /* made on first open */ } }
        $bal = $custId && $custId !== direct_customer_id() ? round(customer_balance($custId), 2) : null;
        $phBad = [];   // photos taken while billing (warranty card …): after the bill is safe. A PDF (app 1.58) is {data, name}
        foreach (array_slice((array) in('photos', []), 0, BILL_FILES_PER_BILL) as $ph) {
            try { bill_file_add_data((int) $invId, (string) (is_array($ph) ? $ph['data'] ?? '' : $ph), (int) $U['id'], is_array($ph) ? (string) ($ph['name'] ?? '') : ''); } catch (Throwable $e) { $phBad[] = $e->getMessage(); }
        }
        require_once APP_ROOT . '/includes/low_stock.php'; low_stock_check(true);   // app 1.30: products that just went low → the admins' phones
        out(['ok' => true, 'id' => (int) $invId, 'no' => $invNo, 'date' => $billDate, 'total' => fnum($total), 'paid' => fnum($paid), 'receipt' => (bool) $dayBill, 'bank_saved' => (bool) $bankMsg, 'balance' => $bal, 'party_id' => $custId && party_allowed('customer', (int) $custId) ? (int) $custId : null, 'acct' => bill_account(one("SELECT * FROM invoices WHERE id = ?", [(int) $invId])),
             'notes' => array_values(array_filter([
                 ...$extraMsg,
                 $late ? 'Late bill: reported in the ' . date('F Y', strtotime(gst_late_period() . '-01')) . ' GST return.' : null,
                 $warn ? 'Serial numbers: ' . implode(' · ', $warn) : null,
                 $free ? 'Give free: ' . implode(', ', array_map(fn($f) => $f[0] . ' × ' . qty_fmt($f[1]), $free)) : null,
                 $phBad ? 'Photo not saved: ' . $phBad[0] . ' Add it again on the bill.' : null]))]);

    case 'bill_edit':   // app 1.41: a saved bill for the bill screen — its lines (rates with GST as typed), discount, payment, customer
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        if ($why = mobile_bill_edit_block($inv)) fail($why, 403);
        require_once APP_ROOT . '/includes/invoice_calc.php';
        require_once APP_ROOT . '/includes/day_bill.php';
        require_once APP_ROOT . '/includes/serials.php';
        $items = all("SELECT ii.*, i.stock_qty, i.has_serial FROM invoice_items ii LEFT JOIN items i ON i.id = ii.item_id WHERE ii.invoice_id = ? ORDER BY ii.id", [$inv['id']]);
        [$rows, $extra] = bill_form_lines($inv, $items);
        $cid = (int) $inv['customer_id'];
        $c = $cid && $cid !== direct_customer_id() ? one("SELECT id, name, customer_type, state_code FROM customers WHERE id = ?", [$cid]) : null;
        $later = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ?", [$inv['id']]);
        out(['ok' => true, 'bill' => ['id' => (int) $inv['id'], 'no' => $inv['invoice_no'], 'type' => $inv['invoice_type'], 'date' => $inv['invoice_date'],
                'date_lock' => bill_date_lock($inv), 'date_min' => bill_date_min($inv),   // app 1.48: null = the date can be changed
                'receipt' => (bool) $inv['day_bill_id'], 'mode' => $inv['payment_mode'] ?: 'Cash', 'paid' => fnum($inv['paid_amount']), 'later' => fnum($later), 'acc' => (int) ($inv['account_id'] ?? 0),
                'extra' => fnum($extra), 'notes' => (string) $inv['notes'],
                'customer' => $c ? ['id' => (int) $c['id'], 'name' => $c['name'], 'type' => $c['customer_type'], 'state' => (string) $c['state_code'],
                                    'balance' => round(customer_balance((int) $c['id']), 2)] : null],
             'lines' => array_map(fn($r, $it) => ['item_id' => $r['iid'] ? (int) $r['iid'] : null, 'name' => $r['desc'], 'hsn' => $r['hsn'], 'qty' => fqty($r['qty']),
                'rate' => fnum($r['rate']), 'disc' => fnum($r['disc']), 'gst' => fnum($r['gst']),
                'stock' => $it['item_id'] ? fqty((float) $it['stock_qty'] + (float) $r['qty']) : null,   // what is in stock with this bill's qty back
                'serial' => !empty($it['has_serial']) || trim((string) ($it['serials'] ?? '')) !== '', 'serials' => implode("\n", serials_parse($it['serials'] ?? null))], $rows, $items)]);

    case 'bill_update':   // app 1.41: save an edited bill — same rules as the website's Edit bill (admin/invoices/edit.php)
        require_once APP_ROOT . '/includes/invoice_calc.php';
        require_once APP_ROOT . '/includes/day_bill.php';
        require_once APP_ROOT . '/includes/serials.php';
        require_once APP_ROOT . '/includes/stock_ops.php';
        require_once APP_ROOT . '/includes/invoice_pdf.php';
        $id = (int) in('id');
        $edit = one("SELECT * FROM invoices WHERE id = ?", [$id]);
        if (!$edit) fail('Bill not found.', 404);
        party_guard_bill($edit);
        if ($why = mobile_bill_edit_block($edit)) fail($why, 403);
        $type = $edit['invoice_type'];
        $billDate = clean_date(in('date')) ?: $edit['invoice_date'];   // app 1.48: older apps send none — the date stays
        if ($why = bill_date_error($edit, $billDate)) fail($why);
        $lines = [];
        foreach ((array) in('lines', []) as $l) {
            $iid = (int) ($l['item_id'] ?? 0);
            $qty = num($l['qty'] ?? 0);
            if ($qty <= 0) continue;
            $it = $iid ? one("SELECT * FROM items WHERE id = ?", [$iid]) : null;
            $desc = trim((string) ($l['desc'] ?? '')) ?: ($it['name'] ?? '');
            if ($desc === '') continue;
            $gst = isset($l['gst']) && $l['gst'] !== '' ? num($l['gst']) : ($it ? (float) $it['gst_rate'] : 0);
            $lines[] = ['item_id' => $it ? (int) $it['id'] : null, 'pn' => (string) ($it['part_number'] ?? ''), 'desc' => mb_substr($desc, 0, 255),
                        'hsn' => (string) (($l['hsn'] ?? '') !== '' ? $l['hsn'] : ($it['hsn_code'] ?? '')), 'qty' => $qty, 'rate' => max(0, num($l['rate'] ?? 0)),
                        'disc' => max(0, num($l['disc'] ?? 0)), 'gst' => $type === 'gst' ? $gst : 0, 'serials' => mb_substr((string) ($l['serials'] ?? ''), 0, 4000)];
        }
        if (!$lines) fail('Add at least one product.');
        // the customer: kept, or chosen now (not on a day-bill receipt — it belongs to the day's GST bill for direct customers)
        $custId = $edit['customer_id'] ? (int) $edit['customer_id'] : null;
        $custName = $edit['customer_name']; $custPhone = $edit['customer_phone'];
        $newCust = (int) in('customer_id');
        if (!$edit['day_bill_id'] && $newCust && $newCust !== $custId) {
            party_guard('customer', $newCust);
            $c = one("SELECT * FROM customers WHERE id = ?", [$newCust]);
            if (!$c) fail('Customer not found.', 404);
            [$custId, $custName, $custPhone] = [(int) $c['id'], $c['name'], $c['whatsapp'] ?: $c['phone']];
        }
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank Transfer', 'Credit'], true) ? in('mode') : ($edit['payment_mode'] ?: 'Cash');
        $walkin = !$custId || $custId === direct_customer_id();
        if ($mode === 'Credit' && $walkin) fail($edit['day_bill_id'] ? 'This is a walk-in receipt of the day bill, so it cannot be on credit. Make a sales return and a new credit bill for the customer.'
                                                                       : 'Choose the customer for a credit bill.');
        $cust = $custId ? one("SELECT * FROM customers WHERE id = ?", [$custId]) : null;
        $companyState = (string) setting('company_state_code', '33');
        $isInter = $type === 'gst' && $cust && $cust['state_code'] && $cust['state_code'] !== $companyState && !$edit['day_bill_id'] ? 1 : 0;
        if ($edit['day_bill_id']) $isInter = 0;
        $incl = $type === 'gst' ? 1 : 0;   // the app shows rates including GST
        $later = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ?", [$id]);   // collected after billing: stays
        $invNo = $edit['invoice_no'];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            q("SELECT id FROM invoices WHERE id = ? FOR UPDATE", [$id]);
            [$lines, $tot] = compute_bill($lines, $type, (bool) $incl, (bool) $isInter, max(0, num(in('extra_discount'))));
            $total = $tot['total'];
            $paid = $mode === 'Credit' ? 0.0 : max(0, min(in('paid', null) === null || in('paid') === '' ? $total - $later : num(in('paid')), $total - $later));
            $old = []; $new = [];
            foreach (all("SELECT item_id, qty FROM invoice_items WHERE invoice_id = ? AND item_id IS NOT NULL", [$id]) as $li) $old[(int) $li['item_id']] = ($old[(int) $li['item_id']] ?? 0) + (float) $li['qty'];
            foreach ($lines as $l) if ($l['item_id']) $new[(int) $l['item_id']] = ($new[(int) $l['item_id']] ?? 0) + $l['qty'];
            foreach ($old + $new as $iid => $_) {   // stock moves only by the difference per product
                $back = round(($old[$iid] ?? 0) - ($new[$iid] ?? 0), 3);
                if (abs($back) < 0.0005) continue;
                move_stock($iid, $back, $back > 0 ? 'sale_return' : 'sale', 'invoice', $id, 'Bill ' . $invNo . ' edited');
            }
            q("DELETE FROM invoice_items WHERE invoice_id = ?", [$id]);
            serials_release_invoice($id);
            q("UPDATE invoices SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($tot))) .
              ", invoice_date = ?, customer_id = ?, customer_name = ?, customer_phone = ?, is_interstate = ?, prices_include_gst = ?, paid_amount = ?, payment_mode = ?, notes = ?, updated_at = NOW() WHERE id = ?",
              [...array_values($tot), $billDate, $custId, $custName ?: 'Walk-in', $custPhone ?: null, $isInter, $incl, $paid, $mode, mb_substr(trim((string) in('notes')), 0, 500) ?: null, $id]);
            foreach ($lines as $l) insert('invoice_items', bill_line_row($id, $l, $type));
            $warn = serials_sell_invoice($id, $billDate);
            bill_account_set($id, pay_account_input('in'));
            refresh_invoice_status($id);
            $free = apply_bill_offers($id, (int) $U['id']);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        delete_invoice_pdf($edit);   // rebuilt from the new lines
        $dayBill = $edit['day_bill_id'] ? one("SELECT * FROM day_bills WHERE id = ?", [$edit['day_bill_id']]) : null;
        try { if ($dayBill && $dayBill['status'] === 'closed') save_day_bill_pdf((int) $dayBill['id']); elseif (!$dayBill) save_invoice_pdf($id); } catch (Throwable $e) { /* made on first open */ }
        $bal = !$walkin ? round(customer_balance($custId), 2) : null;
        $paidAll = invoice_paid_total($id);
        out(['ok' => true, 'id' => $id, 'no' => $invNo, 'date' => $billDate, 'total' => fnum($total), 'paid' => fnum($paidAll), 'receipt' => (bool) $dayBill, 'balance' => $bal, 'party_id' => $custId && party_allowed('customer', (int) $custId) ? (int) $custId : null, 'acct' => bill_account(one("SELECT * FROM invoices WHERE id = ?", [$id])), 'edited' => true,
             'notes' => array_values(array_filter([
                 $mode !== 'Credit' && num(in('paid')) > max(0, $total - $later) + 0.01 ? 'Only ' . inr($paid) . ' is kept as paid on this bill. Enter the extra ' . inr(num(in('paid')) - $paid) . ' with Receive payment.' : null,
                 $later > $total + 0.01 ? 'Already collected ' . inr($later) . ' against this bill — more than the new total.' : null,
                 $warn ? 'Serial numbers: ' . implode(' · ', $warn) : null,
                 $free ? 'Give free: ' . implode(', ', array_map(fn($f) => $f[0] . ' × ' . qty_fmt($f[1]), $free)) : null]))]);

    // ------------------------------------------------------------------------- suppliers & purchases
    case 'suppliers':
        if (!can('suppliers.view')) mobile_need('purchases.view');
        $term = trim((string) in('q'));
        $sort = ['due' => 'balance DESC, last_activity DESC', 'new' => 'id DESC', 'az' => 'name, id', 'most' => 'purchased DESC, id DESC'][in('sort')] ?? 'last_activity DESC, id DESC';   // recent: latest purchase / payment first
        $w = "WHERE s.active = 1"; $P = [];
        if ($term !== '') { $w .= " AND (s.name LIKE ? OR s.phone LIKE ? OR s.gstin LIKE ?)"; $P = array_fill(0, 3, "%$term%"); }
        $rows = all("SELECT * FROM (" . suppliers_sql() . " $w) x ORDER BY $sort LIMIT 300", $P);
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => $r['phone'],
            'balance' => fnum($r['balance']), 'due_days' => $r['due_days'], 'purchased' => fnum($r['purchased']), 'bills' => (int) $r['bills'], 'last_bill' => $r['last_bill']], with_due_days('supplier', $rows))]);

    case 'supplier':
        if (!can('suppliers.view')) mobile_need('purchases.view');
        $id = (int) in('id');
        $s = one("SELECT * FROM (" . suppliers_sql() . ") x WHERE id = ?", [$id]);
        if (!$s) fail('Supplier not found.', 404);
        $bills = can('purchases.view') ? all("SELECT id, bill_no, bill_date, total, (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) lines_n
                                              FROM purchases p WHERE supplier_id = ? ORDER BY bill_date DESC, id DESC LIMIT 200", [$id]) : [];
        // bills still to pay (for "Pay supplier" → against a bill): total less paid and goods returned on it
        $open = can('suppliers.pay') ? all("SELECT p.id, p.bill_no, p.bill_date,
                ROUND(p.total - p.paid_amount - COALESCE((SELECT SUM(r.total) FROM purchase_returns r WHERE r.purchase_id = p.id), 0), 2) AS due
             FROM purchases p WHERE p.supplier_id = ? HAVING due > 0.5 ORDER BY p.bill_date, p.id LIMIT 100", [$id]) : [];
        out(['ok' => true, 'supplier' => ['id' => (int) $s['id'], 'name' => $s['name'], 'phone' => $s['phone'], 'gstin' => $s['gstin'], 'address' => $s['address'],
                'balance' => fnum($s['balance']), 'purchased' => fnum($s['purchased']), 'bills' => (int) $s['bills'], 'del' => mobile_del('supplier', $id)],
             'purchases' => array_map(fn($b) => ['id' => (int) $b['id'], 'bill_no' => $b['bill_no'], 'date' => $b['bill_date'], 'total' => fnum($b['total']), 'lines' => (int) $b['lines_n']], $bills),
             'open' => array_map(fn($b) => ['id' => (int) $b['id'], 'bill_no' => $b['bill_no'], 'date' => $b['bill_date'], 'due' => fnum($b['due'])], $open)]);

    case 'supplier_ledger':   // the supplier's statement: purchases (we owe more), payments / returns / goods they took (we owe less)
        if (!can('suppliers.view')) mobile_need('purchases.view');
        require_once APP_ROOT . '/includes/stock_ops.php';
        $from = clean_date(in('from')); $to = clean_date(in('to'));
        party_guard('supplier', (int) in('id'));
        try { $L = supplier_ledger((int) in('id'), $from, $to); } catch (RuntimeException $e) { fail('Supplier not found.', 404); }
        require_once APP_ROOT . '/includes/delete_requests.php';
        require_once APP_ROOT . '/includes/payment_edit.php';
        $asked = delreq_pending_ids('spay');
        $pics = payment_files_counts('supplier', (int) in('id'));   // app 1.54
        out(['ok' => true, 'from' => $from, 'to' => $to, 'opening' => $L['opening'], 'debit' => $L['debit'], 'credit' => $L['credit'], 'closing' => $L['closing'],
             'del_ok' => delreq_can_ask('spay'),   // app 1.26+: a 🗑 on payment rows
             'edit_ok' => payments_can_edit(),   // app 1.60
             'rows' => array_map(fn($r) => ['date' => $r['date'], 'type' => $r['type'], 'id' => $r['id'], 'ref' => $r['ref'], 'text' => $r['particulars'],
                                            'debit' => fnum($r['debit']), 'credit' => fnum($r['credit']), 'balance' => fnum($r['balance']),
                                            'photos' => $r['type'] === 'payment' ? $pics[(int) $r['id']] ?? 0 : 0,
                                            'asked' => $r['type'] === 'payment' && isset($asked[(int) $r['id']])], array_reverse($L['rows']))]);   // newest first (each row keeps its own running balance)

    case 'supplier_payment':   // money given to the supplier (or, direction=in, money the supplier gave us) — same as the website's Supplier → Payment
        mobile_need('suppliers.pay');
        $sid = (int) in('supplier_id');
        party_guard('supplier', $sid);
        if (!one("SELECT id FROM suppliers WHERE id = ?", [$sid])) fail('Supplier not found.', 404);
        $amt = round(num(in('amount')), 2);
        if ($amt <= 0) fail('Enter the amount.');
        $in = in('direction') === 'in';
        $pid = $in ? 0 : (int) in('purchase_id');
        if ($pid && !one("SELECT id FROM purchases WHERE id = ? AND supplier_id = ?", [$pid, $sid])) $pid = 0;
        $paidOn = clean_date(in('paid_on')) ?: today();
        if ($paidOn > today()) fail('The date is in the future.');
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? in('mode') : 'Cash';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $payId = insert('supplier_payments', ['supplier_id' => $sid, 'purchase_id' => $pid ?: null, 'amount' => $in ? -$amt : $amt, 'mode' => $mode, 'paid_on' => $paidOn,
                'note' => mb_substr(trim((string) in('note')), 0, 255) ?: null, 'created_by' => $U['id']]);
            pay_account_after('supplier_payments', (int) $payId, $mode, pay_account_input('in'), (int) $U['id']);
            if ($pid) q("UPDATE purchases SET paid_amount = paid_amount + ? WHERE id = ?", [$amt, $pid]);
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); if ($e instanceof RuntimeException && !$e instanceof PDOException) fail($e->getMessage()); throw $e; }
        $warn = mobile_payment_photos_save('supplier', (int) $payId, (int) $U['id']);
        out(['ok' => true, 'id' => (int) $payId, 'balance' => fnum(supplier_balance($sid)), 'warn' => $warn, 'slip' => supplier_slip((int) $payId) + mobile_payment_photos('supplier', (int) $payId) + ['del' => mobile_del('spay', (int) $payId), 'edit' => mobile_pay_edit('spay', (int) $payId)]]);

    case 'supplier_slip':   // the "payment given" picture of an earlier payment (from the supplier's ledger)
        mobile_need('suppliers.pay');
        $slip = supplier_slip((int) in('id'));
        if (!$slip) fail('Payment not found.', 404);
        party_guard('supplier', (int) scalar("SELECT supplier_id FROM supplier_payments WHERE id = ?", [(int) in('id')]));
        out(['ok' => true, 'slip' => $slip + mobile_payment_photos('supplier', (int) $slip['id']) + ['del' => mobile_del('spay', (int) $slip['id']), 'edit' => mobile_pay_edit('spay', (int) $slip['id'])]]);

    case 'account_slip':   // app 1.17+: a customer's / supplier's account as a receipt-size statement picture, for a date range
        require_once APP_ROOT . '/includes/account_slip.php';
        $type = in('type') === 'supplier' ? 'supplier' : 'customer';
        $id = (int) in('id');
        if ($type === 'customer') mobile_need('customers.view');
        elseif (!can('suppliers.view')) mobile_need('purchases.view');
        party_guard($type, $id);
        $slip = account_slip($type, $id, clean_date(in('from')), clean_date(in('to')));
        if (!$slip) fail(($type === 'customer' ? 'Customer' : 'Supplier') . ' not found.', 404);
        out(['ok' => true, 'slip' => $slip + ['shop' => share_shop()]]);

    case 'purchase_slip':   // app 1.16+: a purchase bill as a picture to share (lines, totals, paid, due) + the shop
        mobile_need('purchases.view');
        if (!can('items.cost') && !(can('purchases.create') && can('purchases.edit'))) fail('Your role does not see purchase rates.', 403);
        require_once APP_ROOT . '/includes/stock_ops.php';
        $pid = (int) in('id');
        party_guard_purchase(one("SELECT * FROM purchases WHERE id = ?", [$pid]) ?: null);
        $slip = purchase_slip($pid);
        if (!$slip) fail('Purchase not found.', 404);
        out(['ok' => true, 'slip' => $slip + ['shop' => share_shop()]]);

    case 'supplier_payment_update':   // change a supplier payment: amount, mode, date, note, bill (direction stays)
        require_once APP_ROOT . '/includes/payment_edit.php';
        if (!payments_can_edit()) fail('Your role may not change payments. Ask the admin.', 403);
        $id = (int) in('id');
        $sid = (int) scalar("SELECT supplier_id FROM supplier_payments WHERE id = ?", [$id]);
        if (!$sid) fail('Payment not found.', 404);
        party_guard('supplier', $sid);
        try { supplier_payment_update($id, ['amount' => in('amount'), 'mode' => in('mode'), 'paid_on' => in('paid_on'), 'note' => in('note'), 'purchase_id' => in('purchase_id'), 'acc' => pay_account_input('in')]); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'balance' => fnum(supplier_balance($sid)), 'slip' => supplier_slip($id) + mobile_payment_photos('supplier', $id) + ['del' => mobile_del('spay', $id), 'edit' => mobile_pay_edit('spay', $id)]]);

    case 'phone_check':   // a phone number picked from contacts / typed in a new customer or supplier: who already has it
        $ph = substr(preg_replace('/\D+/', '', (string) in('phone')), -10);
        if (strlen($ph) < 10) out(['ok' => true, 'customers' => [], 'suppliers' => []]);
        $norm = fn($col) => "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($col, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), 10)";
        $cus = can('customers.view') ? all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " AND ({$norm('phone')} = ? OR {$norm('whatsapp')} = ?) ORDER BY id LIMIT 5", [$ph, $ph]) : [];
        $sup = can('suppliers.view') || can('purchases.view') ? all("SELECT id, name, phone FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " AND {$norm('phone')} = ? ORDER BY id LIMIT 5", [$ph]) : [];
        $map = fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => $r['phone']];
        out(['ok' => true, 'customers' => array_map($map, $cus), 'suppliers' => array_map($map, $sup)]);

    case 'purchase':
        mobile_need('purchases.view');
        $p = one("SELECT p.*, s.name supplier FROM purchases p LEFT JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [(int) in('id')]);
        if (!$p) fail('Purchase not found.', 404);
        party_guard_purchase($p);
        require_once APP_ROOT . '/includes/purchase.php';
        $canEdit = can('purchases.create') && can('purchases.edit');
        $cost = can('items.cost') || $canEdit;   // editing needs the rates
        $lines = all("SELECT pi.*, i.name item_name, i.unit" . (serials_ready() ? ', i.has_serial' : '') . " FROM purchase_items pi LEFT JOIN items i ON i.id = pi.item_id WHERE pi.purchase_id = ? ORDER BY pi.id", [$p['id']]);
        require_once APP_ROOT . '/includes/purchase.php';
        $exact = $cost ? purchase_exact_rates($p, $lines) : [];   // saving an edit must not move the bill total
        $pay = one("SELECT amount, mode FROM supplier_payments WHERE purchase_id = ? AND note = 'Paid with purchase entry' ORDER BY id LIMIT 1", [$p['id']]);
        out(['ok' => true, 'purchase' => ['id' => (int) $p['id'], 'bill_no' => $p['bill_no'], 'date' => $p['bill_date'], 'supplier' => $p['supplier'], 'supplier_id' => (int) $p['supplier_id'],
                'subtotal' => fnum($p['subtotal']), 'gst' => fnum($p['gst_amount']), 'other' => fnum($p['other_charges']), 'total' => fnum($p['total']), 'notes' => $p['notes'],
                'paid_now' => $pay ? fnum($pay['amount']) : 0.0, 'mode' => $pay['mode'] ?? 'Cash',
                'can_edit' => $canEdit, 'slip' => $cost, 'can_delete' => can('purchases.create') && can('purchases.delete'), 'locked' => purchase_locked_reason((int) $p['id']),
                'no_delete' => purchase_delete_blocked((int) $p['id']), 'del' => mobile_del('purchase', (int) $p['id']),
                'bill' => mobile_purchase_bill((int) $p['id'])],   // app 1.15+: the supplier's bill kept with it
             'lines' => array_map(fn($l, $i) => ['item_id' => (int) $l['item_id'], 'name' => $l['item_name'] ?: $l['description'], 'part' => $l['part_number'], 'qty' => fqty($l['qty']), 'free' => fqty($l['free_qty']),
                'unit' => $l['unit'], 'rate' => $cost ? $exact[$i] : null, 'gst' => fnum($l['gst_rate']), 'amount' => $cost ? fnum($l['amount']) : null,
                'serials' => (string) ($l['serials'] ?? ''), 'serial' => !empty($l['has_serial'])], $lines, array_keys($lines))]);   // app 1.57: serial numbers shown and edited

    case 'purchase_bill':          // the supplier's bill kept with a purchase: the picture (data URI), or a signed link to the PDF
    case 'purchase_bill_save':     // attach / replace it: a photo the app shrank, or a PDF, as a data URL
    case 'purchase_bill_remove':
        if ($a !== 'purchase_bill_save' || !can('purchases.create')) mobile_need('purchases.view');   // app 1.60: the bill is sent right after a new purchase
        $pid = (int) in('id');
        $p = one("SELECT * FROM purchases WHERE id = ?", [$pid]);
        if (!$p) fail('Purchase not found.', 404);
        party_guard_purchase($p);
        require_once APP_ROOT . '/includes/bill_scan.php';
        if ($a === 'purchase_bill') {
            $fid = (int) in('file_id');
            $b = $fid ? one("SELECT image_file FROM purchase_bill_drafts WHERE id = ? AND purchase_id = ? AND status = 'saved'", [$fid, $pid]) : purchase_bill_file($pid);
            $path = $b ? bill_image_path($b['image_file']) : null;
            if (!$path) fail('No bill is kept with this purchase.', 404);
            if (in('pdf') && bill_pdf_path($b['image_file'])) out(['ok' => true, 'url' => $fid ? pdf_url('pbfile', $fid, (int) $U['tid']) : pdf_url('pbill', $pid, (int) $U['tid'])]);
            out(['ok' => true, 'pic' => 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents($path)), 'pdf' => (bool) bill_pdf_path($b['image_file'])]);
        }
        if (!can('purchases.create') && !can('purchases.edit')) fail('You are not allowed to change the bill of a purchase.', 403);
        if ($a === 'purchase_bill_remove') {
            purchase_remove_bill($pid, (int) in('file_id'));
            out(['ok' => true, 'bill' => in('file_id') ? mobile_purchase_bill($pid) : null]);
        }
        $file = (string) in('file');
        if (!preg_match('#^data:(image/(?:jpeg|png|webp)|application/pdf);base64,#', $file, $m)) fail('The bill did not arrive — try again.');
        $bin = base64_decode(substr($file, strlen($m[0])), true);
        if ($bin === false || $bin === '') fail('The bill did not arrive — try again.');
        $tmp = tempnam(sys_get_temp_dir(), 'pbill');
        try {
            file_put_contents($tmp, $bin);
            purchase_attach_bill($pid, ['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK], (int) $U['id'], false, (bool) in('add'));   // add: one more, app 1.69.1
        } catch (BillUploadError $e) { fail($e->getMessage()); }
        finally { @unlink($tmp); }
        out(['ok' => true, 'bill' => mobile_purchase_bill($pid)]);

    case 'delete_request':          // "Ask to delete" a purchase / customer / supplier / product: nothing changes until reviewed
    case 'delete_request_cancel':   // changed their mind
        require_once APP_ROOT . '/includes/delete_requests.php';
        $kind = (string) in('kind'); $rid = (int) in('id');
        if (!isset(DELREQ_KINDS[$kind])) fail('This can\'t be deleted from the app.');
        if (!delreq_ready()) fail('Ask the shop to update the website first (delete requests).');
        mobile_need(DELREQ_KINDS[$kind][2]);
        mobile_del_guard($kind, $rid);
        try {
            if ($a === 'delete_request') {
                $plan = delreq_plan($kind, $rid);
                if ($plan['do'] === 'none') fail($plan['why']);   // the reviewer couldn't delete it either: say so now
                delreq_create($kind, $rid, (int) $U['id'], (string) in('reason'), 'app');
            }
            else delreq_cancel($kind, $rid);
        } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'del' => mobile_del($kind, $rid)]);

    case 'delete_plan':   // app 1.14+: what "Delete" will do to this customer / supplier / product / payment (shown before confirming)
    case 'delete_now':    // … and do it: deleted for good, or hidden when it is already used; kept in the website's delete log
        require_once APP_ROOT . '/includes/delete_requests.php';
        $kind = (string) in('kind'); $rid = (int) in('id');
        if (!isset(DELREQ_KINDS[$kind]) || $kind === 'purchase') fail('This can\'t be deleted at once from the app.');
        if (!delreq_ready()) fail('Ask the shop to update the website first (delete requests).');
        mobile_need(DELREQ_KINDS[$kind][2]);
        mobile_del_guard($kind, $rid);
        $plan = delreq_plan($kind, $rid);
        if ($a === 'delete_plan') out(['ok' => true, 'do' => $plan['do'], 'why' => $plan['why']]);
        if ($plan['do'] === 'gone') fail('It is no longer there.', 404);
        if ($plan['do'] === 'none') fail($plan['why']);
        try {
            $msg = delreq_do_now($kind, $rid, (int) $U['id'], (string) in('reason'), 'app', 'Deleted from the app');
        } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'done' => $plan['do'] === 'hide' ? 'hidden' : 'deleted', 'message' => $msg]);

    case 'purchase_update':   // change a saved purchase (supplier stays); stock moves by the difference
    case 'purchase_delete':
        mobile_need('purchases.create');
        mobile_need($a === 'purchase_update' ? 'purchases.edit' : 'purchases.delete');
        require_once APP_ROOT . '/includes/purchase.php';
        $pid = (int) in('id');
        $p = one("SELECT * FROM purchases WHERE id = ?", [$pid]);
        if (!$p) fail('Purchase not found.', 404);
        party_guard_purchase($p);
        if ($a === 'purchase_delete') {   // apps before 1.12 still call this: it only asks now (reviewed on the website)
            require_once APP_ROOT . '/includes/delete_requests.php';
            if (delreq_ready()) { delreq_create('purchase', $pid, (int) $U['id']); fail('Sent for review: the delete is confirmed on the website. The bill stays until then.'); }
        }
        if ($why = $a === 'purchase_delete' ? purchase_delete_blocked($pid) : purchase_locked_reason($pid)) fail($why);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($a === 'purchase_delete') {
                $label = delete_purchase($pid);
            } else {
                $lines = [];
                foreach ((array) in('lines', []) as $l) {
                    $qty = num($l['qty'] ?? 0);
                    if ((int) ($l['item_id'] ?? 0) <= 0 || $qty <= 0) continue;
                    $lines[] = ['item_id' => (int) $l['item_id'], 'qty' => $qty, 'free' => max(0, num($l['free'] ?? 0)), 'rate' => max(0, num($l['rate'] ?? 0)), 'gst' => num($l['gst'] ?? 0),
                        'serials' => isset($l['serials']) ? mb_substr((string) $l['serials'], 0, 8000) : null, 'has_serial' => $l['has_serial'] ?? null];   // app 1.57; older apps send none: kept as they are
                }
                $date = clean_date(in('bill_date')) ?: $p['bill_date'];
                if ($date > today()) throw new RuntimeException('The bill date is in the future.');
                update_purchase($pid, ['bill_no' => mb_substr(trim((string) in('bill_no')), 0, 50), 'bill_date' => $date, 'lines' => $lines,
                    'paid_amount' => max(0, num(in('paid'))), 'pay_mode' => in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? in('mode') : 'Cash'], (int) $U['id']);
                mobile_learn_bill_names((int) $p['supplier_id']);
            }
            $pdo->commit();
        } catch (PDOException $e) { $pdo->rollBack(); throw $e; }   // database trouble: logged, not shown
          catch (RuntimeException $e) { $pdo->rollBack(); fail($e->getMessage()); }
          catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        $out = ['ok' => true, 'balance' => fnum(supplier_balance((int) $p['supplier_id'])), 'supplier_id' => (int) $p['supplier_id']];
        if ($a === 'purchase_update') { $n = one("SELECT total, paid_amount FROM purchases WHERE id = ?", [$pid]); $out += ['total' => fnum($n['total']), 'paid' => fnum($n['paid_amount'])];
            if (in('photos', []) && ($payId = purchase_entry_payment_id($pid))) $out['warn'] = mobile_payment_photos_save('supplier', $payId, (int) $U['id']); }
        out($out);

    case 'supplier_save':   // new supplier (or, with id, edit one — app 1.36): the few fields the app asks (the website has the rest)
        $id = (int) in('id');
        mobile_need($id ? 'suppliers.edit' : 'suppliers.create');
        if ($id) { party_guard('supplier', $id); if (!scalar("SELECT id FROM suppliers WHERE id = ?", [$id])) fail('Supplier not found.', 404); }
        $name = trim(preg_replace('/\s+/', ' ', (string) in('name')));
        if ($name === '') fail('Enter the supplier\'s name.');
        if (mb_strlen($name) > 150) fail('Name is too long — 150 characters at most.');
        [$gstin, $why] = v_gstin((string) in('gstin')); if ($why) fail($why);          // includes/validate.php
        [$sPhone, $why] = v_phone((string) in('phone')); if ($why) fail($why);
        if (mb_strlen(trim((string) in('address'))) > 400) fail('Address is too long — 400 characters at most.');
        [$sOb, $why] = v_amount(in('opening_balance'), 'Opening balance', -100000000, 100000000); if ($why) fail($why);
        $own = norm_key_gstin((string) setting('company_gstin', ''));
        if ($gstin && $own !== '' && norm_key_gstin($gstin) === $own) fail('That GSTIN is your own shop\'s. Enter the supplier\'s GSTIN or leave it empty.');
        if ($same = one("SELECT id, name FROM suppliers WHERE UPPER(TRIM(name)) = UPPER(?) AND id <> ? LIMIT 1", [$name, $id])) fail('A supplier named "' . $same['name'] . '" is already there.');
        if ($id) {   // the opening balance is changed from the ledger (supplier_ob), not here
            q("UPDATE suppliers SET name = ?, phone = ?, gstin = ?, state_code = COALESCE(?, state_code), address = ? WHERE id = ?",
              [mb_substr($name, 0, 150), $sPhone, $gstin,
               $gstin && ctype_digit(substr($gstin, 0, 2)) ? substr($gstin, 0, 2) : null, trim((string) in('address')) ?: null, $id]);
            out(['ok' => true, 'id' => $id, 'name' => $name]);
        }
        $sid = insert('suppliers', ['name' => mb_substr($name, 0, 150), 'phone' => $sPhone, 'gstin' => $gstin,
            'state_code' => $gstin && ctype_digit(substr($gstin, 0, 2)) ? substr($gstin, 0, 2) : null,
            'address' => trim((string) in('address')) ?: null, 'opening_balance' => (float) $sOb, 'active' => 1]);
        party_map_new('supplier', (int) $sid);
        out(['ok' => true, 'id' => (int) $sid, 'name' => $name]);

    case 'purchase_items':   // product search for a purchase: last purchase rate (before GST) and GST %
        if (!can('purchases.orders')) mobile_need('purchases.create');   // app 1.49: also for an order sheet
        $term = trim((string) in('q'));
        $P = []; $w = 'active = 1 AND ' . item_sql('id');   // V060
        if ($term !== '') array_push($P, "%$term%", "%$term%", "%$term%", "%$term%", $term);
        $run = fn(string $or = '', array $op = []) => all("SELECT * FROM items WHERE $w" . ($term !== '' ? " AND (name LIKE ? OR part_number LIKE ? OR mfr_part_no LIKE ? OR brand LIKE ? OR barcode = ?$or)" : '') . " ORDER BY " . ($term !== '' ? '(name LIKE ?) DESC, ' : '') . item_last_used_sql() . " DESC, id DESC LIMIT 60", $term !== '' ? [...$P, ...$op, $term . '%'] : $P);   // recently used first
        [$rows, $units] = $term !== '' ? serials_search($term, $run) : [$run(), []];
        $cost = can('items.cost');
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => $r['part_number'], 'brand' => $r['brand'],
            'unit' => $r['unit'], 'qty' => fqty($r['stock_qty']), 'gst' => fnum($r['gst_rate']), 'rate' => $cost ? round((float) $r['purchase_price'], 2) : null,
            'price' => with_gst($r['sale_price'], $r['gst_rate']), 'dealer' => with_gst($r['dealer_price'], $r['gst_rate']),   // app 1.69
            'serial' => !empty($r['has_serial']), 'sn' => serials_unit_info($units[(int) $r['id']] ?? null)], $rows)]);

    case 'purchase_save':   // same as the website's New Purchase (create_purchase): stock in, prices noted, supplier dues
        mobile_need('purchases.create');
        require_once APP_ROOT . '/includes/purchase.php';
        $supId = (int) in('supplier_id');
        if (!$supId || !one("SELECT id FROM suppliers WHERE id = ?", [$supId])) fail('Choose the supplier.');
        party_guard('supplier', $supId);
        $lines = [];
        foreach ((array) in('lines', []) as $l) {
            $it = one("SELECT * FROM items WHERE id = ?", [(int) ($l['item_id'] ?? 0)]);
            $qty = num($l['qty'] ?? 0);
            if (!$it || $qty <= 0) continue;
            $rate = max(0, num($l['rate'] ?? 0));
            $lines[] = ['pn' => $it['part_number'], 'item_id' => (int) $it['id'], 'name' => $it['name'], 'qty' => $qty, 'free' => max(0, num($l['free'] ?? 0)),
                        'rate' => $rate, 'gst' => num($l['gst'] ?? $it['gst_rate']), 'sell' => 0, 'mrp' => 0, 'hsn' => '',
                        'serials' => mb_substr((string) ($l['serials'] ?? ''), 0, 8000),   // app 1.36: units' serial numbers (scanned or typed)
                        'has_serial' => isset($l['has_serial']) ? (int) (bool) $l['has_serial'] : null];   // app 1.38: "has serial numbers" asked on the line
        }
        if (!$lines) fail('Add at least one product with its quantity.');
        $date = clean_date(in('bill_date')) ?: today();
        if ($date > today()) fail('The bill date is in the future.');
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? in('mode') : 'Cash';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pid = create_purchase(['supplier_id' => $supId, 'bill_no' => mb_substr(trim((string) in('bill_no')), 0, 50), 'bill_date' => $date,
                'other_charges' => max(0, num(in('other_charges'))), 'paid_amount' => max(0, num(in('paid'))), 'pay_mode' => $mode,
                'notes' => mb_substr(trim((string) in('notes')), 0, 500), 'lines' => $lines], (int) $U['id'], false);
            mobile_learn_bill_names($supId);
            if ($draftId = (int) in('draft_id')) {   // app 1.18+: the bill the app read is kept with this purchase (like the website's bill-photo entry)
                q("UPDATE purchase_bill_drafts SET status = 'saved', purchase_id = ? WHERE id = ? AND purchase_id IS NULL AND status IN ('uploaded', 'extracted', 'failed')",
                  [$pid, $draftId]);
            }
            $pdo->commit();
        } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
        $p = one("SELECT total, paid_amount FROM purchases WHERE id = ?", [$pid]);
        $warn = in('photos', []) && ($payId = purchase_entry_payment_id((int) $pid)) ? mobile_payment_photos_save('supplier', $payId, (int) $U['id']) : '';   // app 1.60: payment receipt / G-Pay screenshot
        out(['ok' => true, 'warn' => $warn, 'id' => (int) $pid, 'total' => fnum($p['total']), 'paid' => fnum($p['paid_amount']), 'balance' => fnum(supplier_balance($supId)), 'bill' => mobile_purchase_bill((int) $pid)]);

    case 'bill_read':   // app 1.18+: a photo / PDF of the supplier's bill → read by the AI → a New purchase to check (nothing saved yet)
        mobile_need('purchases.create');
        mobile_need('purchases.scan');
        require_once APP_ROOT . '/includes/bill_scan.php';
        if (!bill_ocr_configured()) fail('Automatic bill reading is not set up on this shop\'s website.');
        if ($why = ai_blocked_reason()) fail($why);
        $file = (string) in('file');
        if (!preg_match('#^data:(image/(?:jpeg|png|webp)|application/pdf);base64,#', $file, $m)) fail('The bill did not arrive — try again.');
        $bin = base64_decode(substr($file, strlen($m[0])), true);
        if ($bin === false || $bin === '') fail('The bill did not arrive — try again.');
        $tmp = tempnam(sys_get_temp_dir(), 'pread');
        try {
            file_put_contents($tmp, $bin);
            try { $st = bill_store_upload(['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK], false); } catch (BillUploadError $e) { fail($e->getMessage()); }
        } finally { @unlink($tmp); }
        $draftId = (int) insert('purchase_bill_drafts', ['image_file' => $st['file'], 'image_sha256' => $st['sha256'], 'status' => 'uploaded', 'created_by' => $U['id']]);
        @set_time_limit(180);
        try {
            $data = bill_extract(bill_image_path($st['file']), null, $draftId);
            update('purchase_bill_drafts', ['status' => 'extracted', 'extracted_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'error' => null], 'id = :id', ['id' => $draftId]);
        } catch (BillExtractError $e) {
            update('purchase_bill_drafts', ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 400)], 'id = :id', ['id' => $draftId]);
            fail($e->getMessage());
        }
        if (empty($data['readable'])) {
            update('purchase_bill_drafts', ['status' => 'failed', 'error' => 'Not readable'], 'id = :id', ['id' => $draftId]);
            fail('The bill could not be read' . (!empty($data['problem']) ? ': ' . $data['problem'] : '') . '. Take the photo again, closer and in good light.');
        }
        $f = bill_review_form_from_draft(load_bill_draft($draftId));
        $sup = $f['supplier_choice'] !== '' ? one("SELECT id, name FROM suppliers WHERE id = ?", [(int) $f['supplier_choice']]) : null;
        if ($sup && !party_allowed('supplier', (int) $sup['id'])) $sup = null;
        $lines = [];
        foreach ($f['lines'] as $l) {
            if (trim((string) $l['name']) === '' && trim((string) $l['pn']) === '') continue;
            $it = $l['match'] !== '' ? one("SELECT * FROM items WHERE id = ? AND active = 1", [(int) $l['match']]) : null;
            $lines[] = ['item_id' => $it ? (int) $it['id'] : null, 'name' => $it ? $it['name'] : (string) $l['name'], 'bill_name' => trim($l['pn'] . ' ' . $l['name']), 'memo' => !empty($l['memo']), 'serials' => (string) ($l['serials'] ?? ''),
                        'hsn' => (string) ($l['hsn'] ?? ''), 'part' => (string) ($l['pn'] ?? ''),   // app 1.70.1: a new product starts with the bill's HSN and part no.
                        'serial' => !empty($it['has_serial']) || trim((string) ($l['serials'] ?? '')) !== '',
                        'qty' => fqty($l['qty'] ?: 1), 'rate' => fnum($l['rate'] ?? 0), 'gst' => fnum($l['gst'] ?? ($it['gst_rate'] ?? 18)),
                        'warn' => array_values(array_filter(array_map('strval', (array) ($l['flags'] ?? []))))];
        }
        $date = $f['bill_date'] !== '' && $f['bill_date'] <= today() ? $f['bill_date'] : today();
        require_once APP_ROOT . '/includes/purchase.php';
        $dup = $sup && $f['bill_no'] !== '' ? (find_duplicate_purchases((int) $sup['id'], $f['bill_no'])[0] ?? null) : null;   // same bill no. (ignoring spaces, case, / -)
        $existing = null;
        if ($dup) {   // app 1.27+: this bill is already entered — line up what was read with what was saved
            $ex = all("SELECT pi.item_id, COALESCE(i.name, pi.description) name, pi.qty, pi.rate, pi.gst_rate FROM purchase_items pi
                       LEFT JOIN items i ON i.id = pi.item_id WHERE pi.purchase_id = ? ORDER BY pi.id", [$dup['id']]);
            $amt = fn($q, $r, $g) => round((float) $q * (float) $r * (1 + (float) $g / 100), 2);
            $near = fn($a, $b) => abs($a - $b) <= max(2, 0.01 * max($a, $b));
            $pairs = [];
            foreach ($lines as $i => $l) foreach ($ex as $j => $e) {
                $sa = $amt($l['qty'], $l['rate'], $l['gst']); $ea = $amt($e['qty'], $e['rate'], $e['gst_rate']);
                $sameQty = abs((float) $l['qty'] - (float) $e['qty']) < 0.001;
                $sc = ($l['item_id'] && (int) $l['item_id'] === (int) $e['item_id'] ? 3 : 0) + ($near($sa, $ea) ? 2 : 0) + ($sameQty ? 1 : 0)
                    + name_similarity(strtolower($l['bill_name']), strtolower((string) $e['name'])) + ($i === $j ? 0.3 : 0);
                if ($sc >= 2.5) $pairs[] = [$sc, $i, $j, $near($sa, $ea) && $sameQty];
            }
            usort($pairs, fn($a, $b) => $b[0] <=> $a[0]);
            $usedI = $usedJ = [];
            foreach ($pairs as [$sc, $i, $j, $same]) {
                if (isset($usedI[$i]) || isset($usedJ[$j])) continue;
                $usedI[$i] = $usedJ[$j] = true;
                $e = $ex[$j];
                $lines[$i]['saved'] = ['n' => $j, 'item_id' => (int) $e['item_id'], 'name' => $e['name'], 'qty' => fqty($e['qty']),
                                       'amount' => $amt($e['qty'], $e['rate'], $e['gst_rate']), 'same' => $same];
                if ($e['item_id'] && (!$lines[$i]['item_id'] || $same)) { $lines[$i]['item_id'] = (int) $e['item_id']; $lines[$i]['name'] = $e['name']; }
                if ($same && $e['item_id']) bill_memory_learn((int) $sup['id'], '', $lines[$i]['bill_name'], (int) $e['item_id']);   // same bill, same qty and amount: this is what they call it
            }
            $existing = ['id' => (int) $dup['id'], 'bill_no' => $dup['bill_no'], 'date' => $dup['bill_date'], 'total' => fnum($dup['total']),
                'balance_before' => fnum(supplier_balance_before((int) $sup['id'], $dup['bill_date'], (int) $dup['id'])),
                'missing' => array_values(array_map(fn($j) => ['name' => $ex[$j]['name'], 'qty' => fqty($ex[$j]['qty']), 'amount' => $amt($ex[$j]['qty'], $ex[$j]['rate'], $ex[$j]['gst_rate'])],
                                                   array_diff(array_keys($ex), array_keys($usedJ))))];   // saved, but not on the bill read now
        }
        out(['ok' => true, 'draft_id' => $draftId, 'supplier' => $sup ? ['id' => (int) $sup['id'], 'name' => $sup['name']] : null,
             'new_supplier' => $f['new_supplier'], 'bill_no' => $f['bill_no'], 'bill_date' => $date, 'lines' => $lines,
             'bill_total' => $f['bill_total'] !== null ? fnum($f['bill_total']) : null, 'other_charges' => fnum($f['other_charges']),
             'old_balance' => isset($data['old_balance']) && $data['old_balance'] !== null ? fnum($data['old_balance']) : null,   // app 1.25+: O/B written on the bill
             'duplicate' => $dup ? (int) $dup['id'] : null, 'existing' => $existing, 'notes' => array_slice((array) ($data['notes'] ?? []), 0, 5)]);

    // ------------------------------------------------------------------------- app 1.28: messages, phone push, update, review, calculator
    case 'notes_poll':   // every 30 s while the app is open (also "online" for the admin): unread count; the provider's new messages
        require_once APP_ROOT . '/includes/owner_messages.php';
        if (!appmsg_ready()) out(['ok' => true, 'unread' => 0, 'ready' => false]);
        owner_sync_maybe();
        require_once APP_ROOT . '/includes/low_stock.php'; low_stock_check();   // app 1.30 (at most every 3 minutes)
        require_once APP_ROOT . '/includes/cash_day.php'; usage_tick((int) $U['id']);   // app 1.35: time spent; the day's cash alert
        out(['ok' => true, 'ready' => true, 'unread' => appmsg_unread((int) $U['id']), 'can_send' => can('messages.send') && edition_has('app_messages'), 'push' => fcm_ready(),
             'cash_alert' => cash_alert()]);

    case 'push_register':   // the phone's Firebase address, whether notifications are allowed, the app's version and the shop address it uses
        require_once APP_ROOT . '/includes/app_messages.php';
        if (!appmsg_ready()) out(['ok' => true]);
        appmsg_register_phone((int) $U['tid'], (string) in('token'), (bool) in('allowed'), (string) in('version'), (string) in('base'));
        out(['ok' => true, 'push' => fcm_ready()]);

    case 'notes':   // Notifications screen: messages to me, newest first (?before=id for more)
        require_once APP_ROOT . '/includes/app_messages.php';
        if (!appmsg_ready()) out(['ok' => true, 'rows' => [], 'unread' => 0]);
        $rows = appmsg_inbox((int) $U['id'], 40, (int) in('before'));
        foreach ($rows as &$row) if ($row['file'] && $row['file']['image']) $row['thumb'] = pdf_url('note', $row['id'], (int) $U['tid']);   // app 1.28.2: the photo in the list
        unset($row);
        out(['ok' => true, 'rows' => $rows, 'unread' => appmsg_unread((int) $U['id']), 'can_send' => can('messages.send') && edition_has('app_messages')]);

    case 'notes_read_all':   // app 1.47.1: Notifications → Mark all as read
        require_once APP_ROOT . '/includes/app_messages.php';
        out(['ok' => true, 'marked' => appmsg_ready() ? appmsg_mark_all_read((int) $U['id']) : 0, 'unread' => 0]);

    case 'note':   // one message (opened = read): a photo comes as a picture, any file as a signed link to open / save
        require_once APP_ROOT . '/includes/app_messages.php';
        $nid = (int) in('id');
        $m = appmsg_ready() ? appmsg_get($nid, (int) $U['id']) : null;
        if (!$m) fail('Message not found.', 404);
        appmsg_mark_read($nid, (int) $U['id']);
        if ($m['file']) {
            $m['file']['url'] = pdf_url('note', $nid, (int) $U['tid']);
            if ($m['file']['image'] && ($f = appmsg_file($nid, (int) $U['id']))) $m['file']['data'] = 'data:image/jpeg;base64,' . base64_encode($f[2]);
        }
        out(['ok' => true, 'note' => $m, 'unread' => appmsg_unread((int) $U['id'])]);

    case 'note_users':   // Send a message: the shop's users with online / last seen
        mobile_need('messages.send');
        if (!edition_has('app_messages')) fail('Sending messages is not in this edition.');
        require_once APP_ROOT . '/includes/app_messages.php';
        out(['ok' => true, 'rows' => array_map(fn($u) => $u + ['presence' => appmsg_presence($u)], appmsg_users())]);

    case 'note_send':   // admin → the shop's users: text and / or a photo or file (data URL)
        mobile_need('messages.send');
        if (!edition_has('app_messages')) fail('Sending messages is not in this edition.');
        require_once APP_ROOT . '/includes/app_messages.php';
        try {
            $file = appmsg_file_from_dataurl((string) in('file'), (string) in('file_name'));
            $to = array_map('intval', (array) in('to', []));
            $to = array_values(array_intersect($to, array_map('intval', array_column(all("SELECT id FROM users WHERE active = 1"), 'id'))));
            $id = appmsg_create((string) in('title'), (string) in('body'), $file, $to, ['by' => (int) $U['id'], 'name' => (string) ($U['name'] ?: $U['username'])]);
        } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id, 'to' => count($to), 'push' => fcm_ready()]);

    case 'note_status':   // who got a message I sent
        mobile_need('messages.send');
        require_once APP_ROOT . '/includes/app_messages.php';
        out(['ok' => true, 'rows' => appmsg_status((int) in('id'))]);

    case 'app_latest':   // the newest app on the download place, with "What's new" (kept 30 minutes)
        $c = json_decode((string) setting('app_latest_cache', ''), true);
        if (!is_array($c) || ($c['at'] ?? 0) < time() - 1800 || in('fresh')) {
            $raw = mobile_http_get(APP_LATEST_INFO_URL, 8);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($j) && !empty($j['version'])) { $c = ['at' => time(), 'info' => $j]; save_setting('app_latest_cache', json_encode($c)); }
        }
        $i = is_array($c['info'] ?? null) ? $c['info'] : [];
        out(['ok' => true, 'version' => (string) ($i['version'] ?? ''), 'url' => (string) ($i['url'] ?? ''), 'size' => (int) ($i['size'] ?? 0),
             'notes' => array_values(array_filter(array_map('strval', (array) ($i['notes'] ?? []))))]);

    case 'review_send':   // "Rate Billora": stars + comment → the software provider (shown on the website only after approval)
        require_once APP_ROOT . '/includes/owner_messages.php';
        [$ok, $msg] = review_send((int) in('rating'), (string) in('comment'), (string) ($U['name'] ?: $U['username']), (string) in('city'), (string) in('version'),
                                  user_photo_bytes((int) $U['id']));
        if (!$ok) fail($msg);
        out(['ok' => true, 'say' => $msg]);

    case 'calc_check':   // Calculator → check a photo: the AI reads the written lines and total, the sums are done here
        require_once APP_ROOT . '/includes/calc_check.php';
        if (!edition_has('calc_photo')) fail('Checking a photo comes with the Premium edition.');
        if (!calc_check_allowed()) fail('Reading photos is not set up on this shop\'s website.');
        if ($why = ai_blocked_reason()) fail($why);
        $pic = (string) in('photo');
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $pic, $m) || ($bin = base64_decode(substr($pic, strlen($m[0])), true)) === false || $bin === '') fail('The photo did not arrive — try again.');
        $tmp = tempnam(sys_get_temp_dir(), 'calc');
        try { file_put_contents($tmp, $bin); require_once APP_ROOT . '/includes/party_files.php'; $jpeg = party_file_jpeg($tmp)['data']; }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        finally { @unlink($tmp); }
        @set_time_limit(120);
        try { $r = calc_check($jpeg); } catch (BillExtractError $e) { fail($e->getMessage()); }
        out(['ok' => true] + $r);

    case 'supplier_ob':   // app 1.25+: what we owe a supplier now; set=1: make it the old balance written on their bill (changes the opening balance)
        if (!can('suppliers.view') && !can('purchases.create')) mobile_need('suppliers.view');
        $sid = (int) in('id');
        if (!scalar("SELECT 1 FROM suppliers WHERE id = ?", [$sid]) || !party_allowed('supplier', $sid)) fail('Supplier not found.', 404);
        // app 1.27+: date (+ purchase_id for a bill already entered) = the balance just before that bill, not today's
        $obDate = clean_date(in('date'));
        $obPid = (int) in('purchase_id');
        if ($obPid && !scalar("SELECT 1 FROM purchases WHERE id = ? AND supplier_id = ?", [$obPid, $sid])) $obPid = 0;
        $before = fn() => $obDate ? supplier_balance_before($sid, $obDate, $obPid) : supplier_balance($sid);
        if (in('set')) {
            mobile_need('suppliers.edit');
            $want = round(num(in('amount')), 2);
            $delta = round($want - $before(), 2);
            if (abs($delta) >= 0.01) q("UPDATE suppliers SET opening_balance = opening_balance + ? WHERE id = ?", [$delta, $sid]);
        }
        out(['ok' => true, 'balance' => fnum($before()), 'now' => fnum(supplier_balance($sid)), 'can_set' => can('suppliers.edit')]);

    case 'photo_read':   // app 1.22+: a photo → the New supplier / customer / product form filled in (nothing saved here) — Enterprise / Premium
        require_once APP_ROOT . '/includes/photo_read.php';
        $kind = (string) in('kind');
        if (!in_array($kind, PHOTO_READ_KINDS, true)) fail('Unknown kind of photo.');
        mobile_need(['supplier' => 'suppliers.create', 'customer' => 'customers.create', 'product' => 'items.create'][$kind]);
        if (edition_denies('purchases.scan')) fail('Filling forms from a photo comes with the Enterprise edition.', 403);
        if (!bill_ocr_configured()) fail('Reading photos is not set up on this shop\'s website.');
        if ($why = ai_blocked_reason()) fail($why);
        $pic = (string) in('photo');
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $pic, $m) || ($bin = base64_decode(substr($pic, strlen($m[0])), true)) === false || $bin === '') fail('The photo did not arrive — try again.');
        $tmp = tempnam(sys_get_temp_dir(), 'pread');
        try { file_put_contents($tmp, $bin); $jpeg = party_file_jpeg($tmp)['data']; }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        finally { @unlink($tmp); }
        @set_time_limit(120);
        try { $r = photo_read($kind, $jpeg); } catch (BillExtractError $e) { fail($e->getMessage()); }
        if (!$r['readable'] || $r['name'] === '') fail('Nothing could be read' . ($r['problem'] !== '' ? ': ' . $r['problem'] : '') . '. Take the photo again, closer and in good light.');
        // already in the list? (same GSTIN or phone) — the app offers to open it instead
        $same = null;
        if ($kind !== 'product') {
            $tbl = $kind === 'supplier' ? 'suppliers' : 'customers';
            $w = []; $p = [];
            if ($r['gstin'] !== '') { $w[] = 'gstin = ?'; $p[] = $r['gstin']; }
            if ($r['phone'] !== '') { $w[] = "RIGHT(REPLACE(REPLACE(phone, ' ', ''), '-', ''), 10) = ?"; $p[] = substr($r['phone'], -10); }
            if ($w && ($row = one("SELECT id, name FROM $tbl WHERE active = 1 AND (" . implode(' OR ', $w) . ") AND " . party_sql($kind, 'id') . " LIMIT 1", $p))) $same = ['id' => (int) $row['id'], 'name' => $row['name']];
        } elseif ($r['barcode'] !== '' || $r['part_no'] !== '') {
            $row = one("SELECT id, name FROM items WHERE active = 1 AND (" . ($r['barcode'] !== '' ? 'barcode = ?' : '0') . ' OR ' . ($r['part_no'] !== '' ? 'mfr_part_no = ?' : '0') . ") LIMIT 1",
                       array_values(array_filter([$r['barcode'], $r['part_no']], fn($x) => $x !== '')));
            if ($row) $same = ['id' => (int) $row['id'], 'name' => $row['name']];
        }
        out(['ok' => true, 'read' => $r, 'same' => $same]);

    // ------------------------------------------------------------------------- app 1.35: Cash & Bank (day open / close, loans), My stats
    case 'cash_day':   // today's cash: opened? what the books expect, the banks, days waiting to be closed, loans
        mobile_need('books.view');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) out(['ok' => true, 'ready' => false]);
        $day = clean_date(in('day')) ?: today();
        $b = cash_book($day); $row = cash_day_row($day);
        $banks = [];
        foreach (book_balances($day) as $id => $a) if ($id > 0 && !$a['settles_to']) $banks[] = ['id' => $id, 'name' => $a['name'], 'balance' => round($a['balance'], 2)];
        $moves = array_map(fn($r) => ['label' => $r['label'] ?? '', 'party' => (string) ($r['party'] ?? ''), 'amount' => round((float) (($r['in'] ?? 0) ?: -($r['out'] ?? 0)), 2)],
                           array_slice(array_reverse(book_rows(0, $day, $day)['rows']), 0, 30));
        out(['ok' => true, 'ready' => true, 'day' => $day, 'today' => today(), 'book' => $b, 'moves' => $moves,
             'opened' => $row && $row['opened_at'] ? ['amount' => (float) $row['opening'], 'at' => $row['opened_at']] : null,
             'closed' => $row && $row['closed_at'] ? ['amount' => (float) $row['closing'], 'at' => $row['closed_at']] : null,
             'pending' => cash_pending(), 'banks' => $banks, 'loans' => loans_list(true), 'loan2' => loan_details_ready(),   // app 1.48: loans in detail (V066)
             'can_manage' => can('books.manage'),
             'qr' => money_qrs(), 'qr_wait' => qr_waiting($day), 'qr_ok' => qr_ready(),   // app 1.76: merchant QR, what waits to be deposited
             'transfer' => true, 'defaults' => pay_accounts_ready() && count(money_banks()) + count(money_qrs()) > 1 ? money_defaults() : null,   // app 1.75
             'balances' => (object) money_balances(),
             'cheques' => array_map(fn($c) => ['source' => $c['source'], 'id' => (int) $c['source_id'], 'party' => $c['party'], 'amount' => round(abs($c['amount']), 2), 'out' => $c['amount'] < 0, 'date' => $c['date'],
                 'no' => (string) ($c['cheque']['cheque_no'] ?? '') ?: cheque_no_in($c['ref']), 'acc' => (int) ($c['cheque']['bank_account_id'] ?? 0) ?: null], array_slice(cheque_register('pending'), 0, 60)),
             'summary' => cash_day_summary($day), 'state' => cash_day_state($day),   // 2026-12-21: the day's closing (app 1.70)
             'openings' => array_values(array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'amount' => (float) $a['opening'], 'date' => $a['date']], array_filter(book_accounts(), fn($a) => $a['id'] >= 0))),   // app 1.70.1
             'categories' => array_column(all("SELECT name FROM expense_categories ORDER BY name"), 'name')]);

    case 'cash_adjust':   // one explanation of a difference between the count and the books (booked on that day)
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        $day = clean_date(in('day')) ?: today();
        if ($day > today()) fail('That day has not come yet.');
        try { $l = cash_adjust($day, in('dir') === 'in' ? 'in' : 'out', (string) in('kind'), round(num(in('amount')), 2),
                             ['note' => in('note'), 'category' => in('category'), 'paid_to' => in('paid_to'), 'bank_id' => in('bank_id')], (int) $U['id']); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'label' => $l, 'book' => cash_book($day)]);

    case 'cash_count':   // open / close a day with the counted cash (must agree with the books)
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        $day = clean_date(in('day')) ?: today();
        $banks = [];   // app 1.70.1: each bank's balance as the bank app shows it
        foreach ((array) (in('banks') ?: []) as $bid => $v) if ($v !== '' && $v !== null) $banks[(int) $bid] = round(num($v), 2);
        db()->beginTransaction();   // all of it or nothing
        try {
            if (in('what') === 'close') { cash_close_check($day); qr_settle_all((array) (in('qr') ?: []), $day, (int) $U['id']); }   // app 1.76: merchant QR money that came into the bank
            if ($banks && ($bd = cash_bank_diffs($day, $banks))) {
                if (!in('fix_banks')) { db()->rollBack(); out(['ok' => true, 'bank_diffs' => $bd]); }   // nothing saved: the app asks first
                cash_bank_match($day, $banks, (int) $U['id'], (string) in('bank_note'));
            }
            $r = cash_count($day, in('what') === 'close' ? 'close' : 'open', round(num(in('counted')), 2), (int) $U['id'], trim((string) in('note')));
            db()->commit();
        } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); if ($e instanceof RuntimeException && !$e instanceof PDOException) fail($e->getMessage()); throw $e; }
        out(['ok' => true, 'day' => $r, 'pending' => cash_pending()]);

    case 'money_balances':   // app 1.75: cash and every bank account now, for the account choice of a payment
        mobile_need('books.view');
        out(['ok' => true, 'bal' => (object) money_balances()]);

    case 'money_transfer':   // app 1.75: between own accounts; from / to 'out' = outside the business
        mobile_need('books.manage');
        if (!books_ready()) fail('Needs the database update (V037).');
        $side = fn($v) => $v === 'out' ? null : (is_numeric($v) ? (int) $v : fail('Choose the accounts.'));
        try { $id = money_transfer_save($side(in('from')), $side(in('to')), num(in('amount')), (string) in('on'), (string) in('note'), (int) $U['id']); }
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id]);

    case 'money_defaults_save':   // app 1.75: money in, money out, cheques given
        mobile_need('books.manage');
        try { money_defaults_save((int) in('in'), (int) in('out'), (int) in('cheque')); } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'accounts' => money_account_info()]);

    case 'cheque_pass':   // app 1.75: the bank passed a cheque; topup = the money moved in to cover it
        mobile_need('books.manage');
        if (!books_ready()) fail('Needs the database update (V037).');
        $src = (string) in('source');
        $d = pay_account_input('in');
        $p = in_array($src, ['invoice', 'customer_payment', 'supplier_payment'], true) ? cheque_payment($src, (int) in('id')) : null;
        if (!$p) fail('Cheque not found.', 404);
        if ($p['customer_id']) party_guard('customer', (int) $p['customer_id']); elseif ($p['supplier_id']) party_guard('supplier', (int) $p['supplier_id']);
        try { cheque_pass($src, (int) in('id'), $d['account_id'], $d['passed_on'], $d['topup'], (int) $U['id']); }
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true]);

    case 'qr_settle':   // app 1.76: the QR company deposited the money of a merchant QR in its bank account
        mobile_need('books.manage');
        try { qr_settle((int) in('id'), num(in('amount')), (string) in('on'), in('rest') === 'charges' ? 'charges' : 'wait', (int) $U['id']); }
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true]);

    case 'bank_add':   // app 1.70.1: a new bank account with its opening balance
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        try { $id = cash_bank_add((string) in('name'), num(in('opening')), (string) in('date'), (bool) in('cheques'), in('is_qr') ? ((int) in('settles_to') ?: -1) : 0); } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id]);

    case 'cash_openings':   // app 1.70.1: the opening balance of cash and every bank account, as on one date
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        $am = array_map(fn($v) => num($v), (array) (in('amounts') ?: []));
        try { if (!in('sure') && ($q = cash_openings_ask((string) in('date'), $am))) out(['ok' => false, 'error' => $q, 'ask' => true], 409); }   // days already confirmed would change
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        try { $t = cash_set_openings((string) in('date'), array_map(fn($v) => num($v), (array) (in('amounts') ?: []))); } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'total' => $t]);

    case 'loan_save':
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        if (in('kind') === 'supplier') { mobile_need('suppliers.pay'); party_guard('supplier', (int) in('supplier_id')); }
        try { $id = loan_save(array_combine($k = ['lender', 'principal', 'interest_rate', 'emi_amount', 'emi_every', 'emis', 'first_emi', 'taken_on', 'into_acc', 'note', 'kind', 'supplier_id', 'repay_total', 'phone', 'ref_no'], array_map(fn($x) => in($x), $k)), (int) $U['id']); } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id]);

    case 'loan_pay':
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        $sid = loan_details_ready() ? (int) scalar("SELECT supplier_id FROM loans WHERE id = ?", [(int) in('id')]) : 0;
        if ($sid) { mobile_need('suppliers.pay'); party_guard('supplier', $sid); }
        try { loan_pay((int) in('id'), (int) in('acc'), round(num(in('amount')), 2), (int) $U['id'], (string) in('on'), (string) in('note')); } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true] + ($sid ? ['supplier_balance' => fnum(supplier_balance($sid))] : []));

    case 'loan_close':   // app 1.48: settled before the end, or (remove=1) entered by mistake
        mobile_need('books.manage');
        require_once APP_ROOT . '/includes/cash_day.php';
        if (!cash_ready()) fail('Needs the database update (V059).');
        if (loan_details_ready() && ($sid = (int) scalar("SELECT supplier_id FROM loans WHERE id = ?", [(int) in('id')]))) party_guard('supplier', $sid);
        try { loan_close((int) in('id'), (bool) in('remove')); } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true]);

    case 'my_stats':   // My profile: time spent, bills made, money collected and from whom — this login, for a period (this month by default)
        require_once APP_ROOT . '/includes/cash_day.php';
        $from = clean_date(in('from')) ?: date('Y-m-01'); $to = clean_date(in('to')) ?: today();
        if ($from > $to) [$from, $to] = [$to, $from];
        $uid = (int) $U['id'];
        $secs = cash_ready() ? (int) scalar("SELECT COALESCE(SUM(seconds), 0) FROM app_usage WHERE user_id = ? AND day BETWEEN ? AND ?", [$uid, $from, $to]) : null;
        $days = cash_ready() ? (int) scalar("SELECT COUNT(*) FROM app_usage WHERE user_id = ? AND day BETWEEN ? AND ? AND seconds >= 60", [$uid, $from, $to]) : null;
        $bills = one("SELECT COUNT(*) n, COALESCE(SUM(total), 0) t, COALESCE(SUM(paid_amount), 0) p FROM invoices WHERE created_by = ? AND invoice_date BETWEEN ? AND ?", [$uid, $from, $to]);
        $pays = one("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) t FROM customer_payments WHERE created_by = ? AND paid_on BETWEEN ? AND ? AND amount > 0 AND account_only = 0 AND invoice_id IS NULL", [$uid, $from, $to]);
        $top = all("SELECT x.customer_id id, COALESCE(c.name, 'Walk-in') name, SUM(x.amt) amount, COUNT(*) times FROM (
                      SELECT customer_id, paid_amount amt FROM invoices WHERE created_by = :u AND invoice_date BETWEEN :f AND :t AND paid_amount > 0
                      UNION ALL SELECT customer_id, amount FROM customer_payments WHERE created_by = :u2 AND paid_on BETWEEN :f2 AND :t2 AND amount > 0 AND account_only = 0 AND invoice_id IS NULL
                    ) x LEFT JOIN customers c ON c.id = x.customer_id GROUP BY x.customer_id ORDER BY amount DESC LIMIT 8",
                   ['u' => $uid, 'f' => $from, 't' => $to, 'u2' => $uid, 'f2' => $from, 't2' => $to]);
        out(['ok' => true, 'from' => $from, 'to' => $to, 'seconds' => $secs, 'days' => $days,
             'bills' => ['n' => (int) $bills['n'], 'total' => fnum($bills['t'])],
             'collected' => ['n' => (int) $bills['n'] + (int) $pays['n'], 'total' => fnum((float) $bills['p'] + (float) $pays['t']), 'on_bills' => fnum($bills['p']), 'payments' => fnum($pays['t'])],
             'top' => array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'amount' => fnum($r['amount']), 'times' => (int) $r['times']], $top)]);

    // ------------------------------------------------------------------------- app 1.36: sales return (credit note) and purchase return
    case 'return_lines':   // the lines of a bill / purchase that can still go back
        require_once APP_ROOT . '/includes/credit_notes.php';
        require_once APP_ROOT . '/includes/stock_ops.php';
        $id = (int) in('id');
        if (in('kind') === 'purchase') {
            mobile_need('purchases.return');
            $p = one("SELECT p.id, p.bill_no, p.supplier_id, s.name FROM purchases p JOIN suppliers s ON s.id = p.supplier_id WHERE p.id = ?", [$id]);
            if (!$p) fail('Purchase not found.', 404);
            party_guard('supplier', (int) $p['supplier_id']);
            $rows = purchase_returnable($id);
            out(['ok' => true, 'party' => $p['name'], 'no' => $p['bill_no'], 'walkin' => false,
                 'lines' => array_map(fn($r) => ['id' => (int) $r['id'], 'item_id' => (int) $r['item_id'], 'name' => $r['description'], 'unit' => (string) $r['unit'],
                     'qty' => fqty($r['qty'] + $r['free_qty']), 'returned' => fqty($r['returned']), 'can' => fqty($r['can_return']), 'rate' => fnum($r['rate']), 'gst' => fnum($r['gst_rate'])], $rows)]);
        }
        mobile_need('creditnotes.create');
        if (!credit_notes_ready()) fail('Sales returns need the database update (V035).');
        $inv = one("SELECT id, invoice_no, customer_id, customer_name FROM invoices WHERE id = ?", [$id]);
        if (!$inv) fail('Bill not found.', 404);
        if ($inv['customer_id']) party_guard('customer', (int) $inv['customer_id']);
        $rows = invoice_returnable($id);
        out(['ok' => true, 'party' => $inv['customer_name'] ?: 'Walk-in', 'no' => $inv['invoice_no'], 'walkin' => !$inv['customer_id'],
             'lines' => array_map(fn($r) => ['id' => (int) $r['id'], 'item_id' => (int) $r['item_id'], 'name' => $r['description'], 'unit' => (string) $r['unit'],
                 'qty' => fqty($r['qty']), 'returned' => fqty($r['returned']), 'can' => fqty($r['can_return']), 'rate' => round((float) $r['unit_rate'], 2), 'gst' => fnum($r['gst_rate'])], $rows)]);

    case 'return_save':   // kind sale: a credit note on the bill (stock back, off the dues or refunded); kind purchase: goods back to the supplier
        require_once APP_ROOT . '/includes/credit_notes.php';
        require_once APP_ROOT . '/includes/stock_ops.php';
        $id = (int) in('id');
        $want = [];
        foreach ((array) in('lines', []) as $l) if (($q = round((float) ($l['qty'] ?? 0), 3)) > 0) $want[(int) ($l['id'] ?? 0)] = $q;
        if (!$want) fail('Choose how many of which product go back.');
        $reason = mb_substr(trim((string) in('reason')), 0, 100);
        $warn = [];
        try {
            if (in('kind') === 'purchase') {
                mobile_need('purchases.return');
                $p = one("SELECT id, supplier_id FROM purchases WHERE id = ?", [$id]);
                if (!$p) fail('Purchase not found.', 404);
                party_guard('supplier', (int) $p['supplier_id']);
                $lines = [];
                foreach (purchase_returnable($id) as $r) if (isset($want[(int) $r['id']])) {
                    if ($want[(int) $r['id']] > (float) $r['can_return'] + 0.0005) fail('Only ' . fqty($r['can_return']) . ' of ' . $r['description'] . ' can go back.');
                    $lines[] = ['item_id' => (int) $r['item_id'], 'purchase_item_id' => (int) $r['id'], 'qty' => $want[(int) $r['id']], 'rate' => (float) $r['rate'], 'gst' => (float) $r['gst_rate']];
                }
                $rid = create_purchase_return(['supplier_id' => (int) $p['supplier_id'], 'purchase_id' => $id, 'return_date' => today(), 'reason' => $reason,
                                               'note' => mb_substr(trim((string) in('note')), 0, 255), 'lines' => $lines], (int) $U['id'], $warn);
                $r = one("SELECT return_no no, total FROM purchase_returns WHERE id = ?", [$rid]);
                out(['ok' => true, 'id' => $rid, 'no' => $r['no'], 'total' => fnum($r['total']), 'notes' => $warn, 'say' => 'taken off the supplier\'s due · stock reduced']);
            }
            mobile_need('creditnotes.create');
            $inv = one("SELECT id, customer_id FROM invoices WHERE id = ?", [$id]);
            if (!$inv) fail('Bill not found.', 404);
            if ($inv['customer_id']) party_guard('customer', (int) $inv['customer_id']);
            $lines = [];
            foreach (invoice_returnable($id) as $r) if (isset($want[(int) $r['id']])) {
                if ($want[(int) $r['id']] > (float) $r['can_return'] + 0.0005) fail('Only ' . fqty($r['can_return']) . ' of ' . $r['description'] . ' can come back.');
                $lines[] = ['invoice_item_id' => (int) $r['id'], 'item_id' => (int) $r['item_id'], 'qty' => $want[(int) $r['id']], 'rate' => round((float) $r['unit_rate'], 2), 'gst' => (float) $r['gst_rate']];
            }
            $mode = (string) in('refund_mode');
            if (!$inv['customer_id'] && $mode === '') $mode = 'Cash';   // a walk-in has no dues to take it off: money back
            if ($mode !== '' && !in_array($mode, ['Cash', 'UPI', 'Bank Transfer', 'Card'], true)) $mode = 'Cash';
            $cid = create_credit_note(['invoice_id' => $id, 'note_date' => today(), 'reason' => $reason, 'note' => mb_substr(trim((string) in('note')), 0, 255),
                                       'restock' => !in_array(in('restock', true), [false, 0, '0'], true), 'refund_mode' => $mode, 'lines' => $lines], (int) $U['id'], $warn);
            $c = one("SELECT note_no no, total, refund_mode FROM credit_notes WHERE id = ?", [$cid]);
            out(['ok' => true, 'id' => $cid, 'no' => $c['no'], 'total' => fnum($c['total']), 'notes' => $warn,
                 'say' => $c['refund_mode'] !== null ? 'refunded (' . $c['refund_mode'] . ')' : 'taken off the customer\'s due']);
        } catch (RuntimeException $e) { fail($e->getMessage()); }

    case 'returns':   // recent returns: kind sale (credit notes) / purchase
        require_once APP_ROOT . '/includes/credit_notes.php';
        if (in('kind') === 'purchase') {
            mobile_need('purchases.returns_view');
            $rows = all("SELECT r.id, r.return_no no, r.return_date d, r.total, r.reason, s.name party, r.purchase_id ref FROM purchase_returns r JOIN suppliers s ON s.id = r.supplier_id
                         WHERE " . party_sql('supplier', 'r.supplier_id') . " ORDER BY r.return_date DESC, r.id DESC LIMIT 100");
        } else {
            mobile_need('creditnotes.view');
            $rows = credit_notes_ready() ? all("SELECT id, note_no no, note_date d, total, reason, customer_name party, invoice_id ref, refund_mode FROM credit_notes
                         WHERE (" . party_sql('customer', 'customer_id') . " OR customer_id IS NULL) ORDER BY note_date DESC, id DESC LIMIT 100") : [];
        }
        out(['ok' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'no' => $r['no'], 'date' => $r['d'], 'total' => fnum($r['total']), 'reason' => (string) $r['reason'],
            'party' => (string) $r['party'], 'ref' => (int) $r['ref'], 'refund' => $r['refund_mode'] ?? null], $rows)]);

    case 'return_share':   // app 1.72: a sales return (credit note) / purchase return (debit note) as a PDF to send
        require_once APP_ROOT . '/includes/return_pdf.php';
        $kind = in('kind') === 'purchase' ? 'purchase' : 'sale';
        $d = mobile_return_doc($kind, (int) in('id'));
        // a customer gets no number (like bills: share-without-number); a supplier gets theirs (like supplier slips, order sheets)
        $ph = $kind === 'purchase' ? preg_replace('/\D+/', '', (string) $d['phone']) : '';
        $pic = in('pic') ? ['shop' => share_shop(), 'doc' => [   // the receipt picture drawn on the phone (app 1.72)
            'kind' => $d['kind'], 'no' => $d['no'], 'date' => $d['date'], 'party' => $d['party'], 'phone' => $kind === 'purchase' ? (string) $d['phone'] : '',
            'ref_no' => (string) $d['ref_no'], 'ref_date' => (string) $d['ref_date'], 'reason' => (string) $d['reason'], 'note' => (string) $d['note'], 'settle' => $d['settle'],
            'gst' => $kind === 'purchase' || !empty($d['gst_doc']), 'taxable' => fnum($d['taxable']), 'tax' => fnum($d['gst']),
            'cgst' => $d['cgst'] === null ? null : fnum($d['cgst']), 'sgst' => $d['sgst'] === null ? null : fnum($d['sgst']), 'igst' => $d['igst'] === null ? null : fnum($d['igst']),
            'round' => fnum($d['round']), 'total' => fnum($d['total']),
            'lines' => array_map(fn($l) => ['name' => $l['name'], 'unit' => (string) $l['unit'], 'qty' => fqty($l['qty']), 'rate' => fnum($l['rate']), 'gst' => fnum($l['gst']), 'amount' => fnum($l['amount'])], $d['lines'])]] : [];
        out(['ok' => true, 'url' => pdf_url($kind === 'purchase' ? 'prt' : 'cn', (int) in('id'), (int) $U['tid']), 'file' => return_pdf_name($d),
             'text' => return_send_text($d), 'phone' => strlen($ph) === 10 ? preg_replace('/\D+/', '', (string) setting('country_code', '91')) . $ph : $ph] + $pic);

    case 'hsn':   // app 1.35: likely HSN codes for a product name (or the start of a code) — the product form's HSN box
        require_once APP_ROOT . '/includes/hsn.php';
        out(['ok' => true, 'rows' => hsn_search(mb_substr(trim((string) in('q')), 0, 150), 8, mb_substr(trim((string) in('cat')), 0, 80))]);

    case 'sale_read':   // app 1.33: a photo of an order list / chit / bill → New bill lines matched to our products (nothing saved here)
        mobile_need('bills.create');
        $jpeg = mobile_ai_photo();
        @set_time_limit(150);
        try { $r = sale_read($jpeg); } catch (BillExtractError $e) { fail($e->getMessage()); }
        if (!$r['readable']) fail('No products could be read' . ($r['problem'] !== '' ? ': ' . $r['problem'] : '') . '. Take the photo again, closer and in good light.');
        $m = sale_read_match($r);
        $cust = null;
        if (($c = sale_read_customer($r)) && ($row = one("SELECT id, name, customer_type, state_code FROM customers WHERE id = ?", [$c['id']]))) {
            $cust = ['id' => (int) $row['id'], 'name' => $row['name'], 'type' => $row['customer_type'], 'state' => (string) ($row['state_code'] ?? ''), 'balance' => round(customer_balance((int) $row['id']), 2)];
        }
        out(['ok' => true, 'lines' => $m['lines'], 'pending' => $m['pending'], 'customer' => $cust,
             'customer_text' => trim($r['customer_name'] . ($r['customer_phone'] !== '' ? ' · ' . $r['customer_phone'] : '')), 'problem' => $r['problem']]);

    case 'expense_read':   // app 1.33: a receipt / bill / UPI screenshot → the Add expense form filled in (nothing saved here)
        mobile_need('expenses.add');
        $jpeg = mobile_ai_photo();
        @set_time_limit(120);
        $cats = array_values(array_unique([...array_column(all("SELECT name FROM expense_categories ORDER BY name"), 'name'),
                                           ...array_column(all("SELECT DISTINCT category FROM expenses ORDER BY category LIMIT 60"), 'category'),
                                           'Tea / snacks', 'Transport', 'Salary', 'Rent', 'Electricity', 'Fuel', 'Repairs', 'Stationery']));
        try { $r = expense_read($jpeg, $cats); } catch (BillExtractError $e) { fail($e->getMessage()); }
        if (!$r['readable']) fail('The amount could not be read' . ($r['problem'] !== '' ? ': ' . $r['problem'] : '') . '. Take the photo again, or type it.');
        out(['ok' => true, 'read' => $r]);

    case 'voice':   // app 1.18+: a spoken sentence → what the app does (the free reader first, the AI as backup) — Premium
        if (!edition_has('voice')) fail('The voice assistant comes with the Premium edition.');
        require_once APP_ROOT . '/includes/voice.php';
        $text = trim((string) in('text'));
        if ($text === '') fail('Nothing was heard.');
        $lang = in('lang') === 'ta-IN' ? 'ta-IN' : 'en-IN';
        try { $cmd = voice_interpret($text, $lang, mb_substr(preg_replace('/[^a-z_]/', '', (string) in('page')), 0, 30)); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        $screen = mb_substr(preg_replace('/[^a-z_]/', '', (string) in('page')), 0, 30);
        // app 1.28+ (screen=1): what is said is looked for on the screen the app shows; older apps: everything, as before
        $res = in('screen') ? voice_resolve_screen($cmd, $lang === 'ta-IN', $screen, $text) : voice_resolve($cmd, $lang === 'ta-IN');
        $app = ['ok' => true, 'heard' => $text, 'do' => $res['do'], 'say' => (string) ($res['say'] ?? '')];
        if ($res['do'] === 'go') $app['page'] = (string) ($cmd['page'] ?? '');
        if ($res['do'] === 'elsewhere') $app['page'] = (string) $res['page'];
        if (!empty($res['item_id'])) $app['item_id'] = (int) $res['item_id'];
        if (!empty($res['search'])) $app['search'] = (string) $res['search'];
        if ($res['do'] === 'search') $app['text'] = (string) ($res['text'] ?? '');
        if (!empty($res['miss'])) $app['miss'] = true;   // app 1.19: nothing / not found — counts towards "shall we practise?"
        if (!empty($res['customer_id'])) $app['customer_id'] = (int) $res['customer_id'];
        if (!empty($res['supplier_id'])) $app['supplier_id'] = (int) $res['supplier_id'];
        if (!empty($res['item'])) $app['item_id'] = (int) $res['item']['id'];
        if ($res['do'] === 'bill') {
            $app['lines'] = array_map(fn($l) => ['id' => (int) $l['item']['id'], 'name' => (string) $l['item']['name'], 'qty' => (float) $l['qty'], 'rate' => $l['rate']], $res['lines']);
            $app['missing'] = array_values($res['missing'] ?? []);
            $c = $res['customer'] ? one("SELECT id, name, customer_type, state_code FROM customers WHERE id = ?", [(int) $res['customer']['id']]) : null;
            $app['customer'] = $c ? ['id' => (int) $c['id'], 'name' => $c['name'], 'type' => $c['customer_type'], 'state' => (string) ($c['state_code'] ?? '')] : null;
            $app['payment'] = $res['payment'];
        }
        out($app);

    case 'voice_practice':   // app 1.19+: examples for the voice tutorial — this shop's products, customers, suppliers
        if (!edition_has('voice')) fail('The voice assistant comes with the Premium edition.');
        require_once APP_ROOT . '/includes/voice.php';
        $ex = voice_practice_examples(4);
        if (!can('customers.view')) $ex['customers'] = [];
        if (!can('suppliers.view') && !can('purchases.view')) $ex['suppliers'] = [];
        out(['ok' => true] + $ex);

    // ------------------------------------------------------------------------- stock
    case 'item_meta':   // lists for the New / Edit product form
        if (!can('items.edit')) mobile_need('items.create');
        $col = fn($c) => array_column(all("SELECT DISTINCT $c v FROM items WHERE $c IS NOT NULL AND $c <> '' ORDER BY $c LIMIT 300"), 'v');
        $units = array_values(array_unique([...biz_units(), ...$col('unit')]));
        out(['ok' => true, 'brands' => $col('brand'), 'categories' => $col('category'), 'units' => array_slice($units, 0, 8),
             'gst' => biz_default_gst(), 'rates' => [0, 5, 12, 18, 28], 'cost' => can('items.cost'), 'dealer' => true, 'serials' => serials_ready(), 'warranty' => serials_claims_ready(), 'photo_max' => mobile_item_photo_max()]);

    case 'item_get':   // one product for the Edit product form (prices including GST); clone=1: to copy it as a new product
        if (in('clone') && can('items.create')) { /* copying needs only "add products" */ } else mobile_need('items.edit');
        $r = one("SELECT * FROM items WHERE id = ?", [(int) in('id')]);
        if (!$r) fail('Product not found.', 404);
        $g = (float) $r['gst_rate'];
        out(['ok' => true, 'item' => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => $r['part_number'], 'brand' => (string) $r['brand'], 'category' => (string) $r['category'],
             'unit' => (string) $r['unit'], 'gst' => fnum($g), 'hsn' => (string) $r['hsn_code'], 'sale' => with_gst($r['sale_price'], $g), 'dealer' => with_gst($r['dealer_price'], $g), 'mrp' => fnum($r['mrp']),
             'purchase' => can('items.cost') ? with_gst($r['purchase_price'], $g) : null, 'low' => fqty($r['reorder_level']), 'qty' => fqty($r['stock_qty']), 'rack' => (string) $r['rack_location'],
             'serial' => !empty($r['has_serial']), 'warranty' => (int) ($r['warranty_months'] ?? 0),
             'photos' => in('clone') ? [] : mobile_item_photos((int) $r['id'])], 'photo_max' => mobile_item_photo_max()]);

    case 'poster_shop':
        out(['ok' => true, 'shop' => share_shop()]);

    case 'poster_item':   // app 1.63 (Premium): a product for a poster; photos as data addresses, so the phone may draw them
        mobile_need('items.view');
        require_once APP_ROOT . '/includes/doc_designs.php';
        if (design_level() < 2) fail('Posters come with the Premium edition.', 403);
        require_once APP_ROOT . '/includes/item_photos.php';
        $it = one("SELECT * FROM items WHERE id = ?", [(int) in('id')]);
        if (!$it) fail('Product not found.', 404);
        $pics = [];
        foreach (array_slice(item_photos(mobile_item_photo_owner((int) $it['id'])), 0, 6) as $p) {
            $f = APP_ROOT . '/' . $p['file'];
            if (item_photo_url((string) $p['file']) !== '') $pics[] = 'data:image/webp;base64,' . base64_encode((string) file_get_contents($f));
        }
        out(['ok' => true, 'item' => ['id' => (int) $it['id'], 'name' => $it['name'], 'brand' => (string) ($it['brand'] ?? ''), 'unit' => (string) ($it['unit'] ?? ''),
             'price' => round(with_gst($it['sale_price'], (float) $it['gst_rate']), 2), 'mrp' => round((float) ($it['mrp'] ?? 0))], 'photos' => $pics, 'shop' => share_shop()]);

    case 'item_photo_get':   // app 1.69.2: a product's photos (photo_id: only that one) as JPG, for the phone's gallery
        mobile_need('items.view');
        require_once APP_ROOT . '/includes/item_photos.php';
        $it = one("SELECT id, name FROM items WHERE id = ?", [(int) in('id')]);
        if (!$it) fail('Product not found.', 404);
        $pics = []; $only = (int) in('photo_id');
        foreach (item_photos(mobile_item_photo_owner((int) $it['id'])) as $n => $p) {
            if ($only && (int) $p['id'] !== $only) continue;
            $jpg = item_photo_jpg((string) $p['file']);
            if ($jpg !== null) $pics[] = ['name' => item_photo_name((string) $it['name'], $n + 1) . '.jpg', 'data' => 'data:image/jpeg;base64,' . base64_encode($jpg)];
        }
        if (!$pics) fail('This product has no photos.');
        out(['ok' => true, 'photos' => $pics]);

    case 'item_photo_add':   // app 1.24+: a photo (data URL) on a saved product — Edit product → +
    case 'item_photo_del':
    case 'item_photo_main':
        mobile_need('items.edit');
        require_once APP_ROOT . '/includes/item_photos.php';
        if (!item_photos_ready()) fail('Product photos need a website update.');
        $iid = (int) in('id');
        if (!scalar("SELECT 1 FROM items WHERE id = ?", [$iid])) fail('Product not found.', 404);
        $own = mobile_item_photo_owner($iid);
        if ($a === 'item_photo_add') { $err = item_photo_add_data($own, (string) in('photo')); if ($err) fail(ucfirst($err) . '.'); }
        elseif ($a === 'item_photo_del') item_photo_delete($own, (int) in('photo_id'));
        else item_photo_to_front($own, (int) in('photo_id'));
        out(['ok' => true, 'photos' => mobile_item_photos($iid)]);

    case 'item_update':   // change a product: name, brand, category, unit, GST, HSN, prices (with GST), low alert, rack — same as the website's Edit item
        mobile_need('items.edit');
        $id = (int) in('id');
        $old = one("SELECT * FROM items WHERE id = ?", [$id]);
        if (!$old) fail('Product not found.', 404);
        $name = trim(preg_replace('/\s+/', ' ', (string) in('name')));
        if ($name === '') fail('Enter the product name.');
        if (one("SELECT id FROM items WHERE active = 1 AND id <> ? AND UPPER(TRIM(name)) = UPPER(?) LIMIT 1", [$id, $name])) fail('Another product already has this name.');
        $g = num(in('gst'));
        if (!gst_rate_ok($g)) fail('Choose the GST rate.');
        if (mb_strlen($name) > 180) fail('The product name is too long — 180 characters at most.');
        $sale = num(in('sale'));
        if ($sale < 0) fail('Enter the selling price.');
        foreach (['sale' => 'Selling price', 'mrp' => 'MRP', 'purchase' => 'Purchase price', 'dealer' => 'Dealer price', 'low' => 'Low-stock level'] as $k => $label) {
            if (in($k, null) !== null && ($why = v_amount(in($k), $label, 0, 100000000)[1])) fail($why);   // includes/validate.php
        }
        if (num(in('opening')) < 0) fail('Opening stock cannot be below 0.');
        $data = ['name' => $name, 'brand' => mb_substr(trim((string) in('brand')), 0, 100) ?: null,
                 'category' => mb_substr(trim((string) in('category')), 0, 100) ?: null, 'unit' => mb_substr(trim((string) in('unit')), 0, 20) ?: 'Nos',
                 'hsn_code' => mb_substr(trim((string) in('hsn')), 0, 20) ?: null, 'gst_rate' => $g,
                 'sale_price' => without_gst($sale, $g), 'mrp' => max(0, num(in('mrp'))), 'reorder_level' => max(0, num(in('low'))),
                 'rack_location' => mb_substr(trim((string) in('rack')), 0, 50) ?: null];
        if (serials_ready() && in('has_serial', null) !== null) $data['has_serial'] = in('has_serial') ? 1 : 0;   // app 1.21+
        if (serials_claims_ready() && in('warranty_months', null) !== null) $data['warranty_months'] = min(600, max(0, (int) in('warranty_months'))) ?: null;   // app 1.79
        // a dealer price was kept before GST at the old rate: keep the same price with GST at the new rate
        if (in('dealer', null) !== null) $data['dealer_price'] = without_gst(max(0, num(in('dealer'))), $g);   // app 1.69; empty = dealers pay the selling price
        elseif ((float) $old['dealer_price'] > 0 && abs($g - (float) $old['gst_rate']) > 0.001) $data['dealer_price'] = without_gst(with_gst($old['dealer_price'], $old['gst_rate']), $g);
        if (can('items.cost') && in('purchase', null) !== null && in('purchase') !== '') $data['purchase_price'] = without_gst(max(0, num(in('purchase'))), $g);
        elseif (abs($g - (float) $old['gst_rate']) > 0.001) $data['purchase_price'] = without_gst(with_gst($old['purchase_price'], $old['gst_rate']), $g);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            update('items', $data, 'id = :id', ['id' => $id]);
            log_price_changes($id, ['purchase_price' => $old['purchase_price'], 'sale_price' => $old['sale_price'], 'dealer_price' => $old['dealer_price'], 'mrp' => $old['mrp']],
                array_intersect_key($data, PRICE_FIELDS), 'manual', null, null, true);
            [, $snNotes] = !empty($data['has_serial']) ? serials_add_to_item($id, serials_parse(mb_substr((string) in('serials'), 0, 20000))) : [0, []];   // app 1.55
            $pn = sync_item_code($id);
            $renamed = function_exists('sync_item_name') ? sync_item_name($id, (string) $old['name'], $data['name']) : 0;
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        out(['ok' => true, 'part' => $pn, 'renamed' => (int) $renamed, 'name' => $data['name'], 'sn_warn' => $snNotes ? implode(' · ', array_slice($snNotes, 0, 5)) : null]);

    case 'item_save':   // new product; prices are typed including GST like everywhere in the app
        mobile_need('items.create');
        $name = trim(preg_replace('/\s+/', ' ', (string) in('name')));
        if ($name === '') fail('Enter the product name.');
        if (one("SELECT id FROM items WHERE active = 1 AND UPPER(TRIM(name)) = UPPER(?) LIMIT 1", [$name])) fail('A product with this name is already there. Search for it in Stock.');
        $g = num(in('gst'));
        if (!in_array($g, [0, 0.25, 3, 5, 12, 18, 28])) fail('Choose the GST rate.');
        $sale = num(in('sale'));
        if ($sale < 0) fail('Enter the selling price.');
        $data = ['name' => mb_substr($name, 0, 200), 'brand' => mb_substr(trim((string) in('brand')), 0, 100) ?: null,
                 'category' => mb_substr(trim((string) in('category')), 0, 100) ?: null, 'unit' => mb_substr(trim((string) in('unit')), 0, 20) ?: 'Nos',
                 'hsn_code' => mb_substr(trim((string) in('hsn')), 0, 20) ?: null, 'gst_rate' => $g,
                 'sale_price' => without_gst($sale, $g), 'mrp' => max(0, num(in('mrp'))),
                 'purchase_price' => can('items.cost') ? without_gst(max(0, num(in('purchase'))), $g) : 0,
                 'reorder_level' => max(0, num(in('low'))), 'price_includes_gst' => 1, 'active' => 1, 'stock_qty' => 0];
        if (serials_ready() && in('has_serial', null) !== null) $data['has_serial'] = in('has_serial') ? 1 : 0;   // app 1.21+
        if (serials_claims_ready() && in('warranty_months', null) !== null) $data['warranty_months'] = min(600, max(0, (int) in('warranty_months'))) ?: null;   // app 1.79
        if (in('dealer', null) !== null) $data['dealer_price'] = without_gst(max(0, num(in('dealer'))), $g);   // app 1.69
        if (($v = mb_substr(trim((string) in('mfr_part_no')), 0, 80)) !== '') $data['mfr_part_no'] = $v;   // app 1.22+: read from the product photo
        if (($v = preg_replace('/\D/', '', (string) in('barcode'))) !== '' && strlen($v) <= 40 && !scalar("SELECT 1 FROM items WHERE barcode = ?", [$v])) $data['barcode'] = $v;
        // "Copy as new product" (app 1.21+): what the form doesn't show comes from the copied product, like the website's Clone
        // (never its codes, barcode, stock or pack group)
        if (($src = (int) in('clone_of')) && ($from = one("SELECT * FROM items WHERE id = ?", [$src]))) {
            $keep = array_intersect_key($from, array_flip(['supplier_id', 'dealer_price', 'rack_location', 'has_serial', 'warranty_months']));
            if ((float) ($keep['dealer_price'] ?? 0) > 0 && abs($g - (float) $from['gst_rate']) > 0.001) $keep['dealer_price'] = without_gst(with_gst($from['dealer_price'], $from['gst_rate']), $g);
            $data += $keep;
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $iid = create_item($data);
            $open = num(in('opening'));
            if ($open != 0) {
                if (!can('items.adjust') && $open < 0) fail('Opening stock cannot be below zero.');
                move_stock($iid, $open, 'opening', 'opening', null, 'Opening stock (mobile app)');
            }
            if (!empty($data['has_serial'])) serials_add_to_item($iid, serials_parse(mb_substr((string) in('serials'), 0, 20000)));   // app 1.55: numbers of the units on the shelf
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        $phWarn = null;   // photos taken in New product (app 1.24+: photos[], up to 3; app 1.22–1.23: the label photo as 'photo')
        $pics = array_values(array_filter(array_map('strval', (array) in('photos', [])), 'strlen'));
        if (($pic = (string) in('photo')) !== '') array_unshift($pics, $pic);
        if ($pics) {
            require_once APP_ROOT . '/includes/item_photos.php';
            if (item_photos_ready()) foreach (array_slice($pics, 0, ITEM_PHOTOS_MAX) as $pic) { $e = item_photo_add_data($iid, $pic); $phWarn ??= $e; }
        }
        $r = one("SELECT * FROM items WHERE id = ?", [$iid]);
        out(['ok' => true, 'warn' => $phWarn, 'item' => ['id' => (int) $r['id'], 'name' => $r['name'], 'part' => $r['part_number'], 'brand' => $r['brand'], 'unit' => $r['unit'],
             'qty' => fqty($r['stock_qty']), 'gst' => fnum($r['gst_rate']), 'price' => with_gst($r['sale_price'], $r['gst_rate']),
             'serial' => serials_ready() && !empty($r['has_serial']), 'rate' => can('items.cost') ? round((float) $r['purchase_price'], 2) : null]]);

    // ------------------------------------------------------------------------- expenses (same table as the website's Expense Tracker)
    case 'expenses':
        mobile_need('expenses.view');
        $from = clean_date(in('from')) ?: date('Y-m-01'); $to = clean_date(in('to')) ?: today();
        if ($from > $to) [$from, $to] = [$to, $from];
        $mine = party_scoped() ? ' AND created_by = ' . (int) $U['id'] : '';   // a login limited to its own parties: only its own expenses
        $rows = all("SELECT e.id, e.category, e.amount, e.spent_on, e.paid_to, e.mode, e.note, e.created_by, u.name by_name, " . (pay_accounts_ready() ? 'e.account_id, ' : '') . (expenses_photo_ready() ? 'e.photo IS NOT NULL' : '0') . " photo
                     FROM expenses e LEFT JOIN users u ON u.id = e.created_by WHERE e.spent_on BETWEEN ? AND ?" . str_replace('created_by', 'e.created_by', $mine) . " ORDER BY e.spent_on DESC, e.id DESC LIMIT 500", [$from, $to]);
        $by = []; $accs = book_accounts(true);
        foreach ($rows as $r) $by[$r['category']] = ($by[$r['category']] ?? 0) + (float) $r['amount'];
        arsort($by);
        $cats = array_values(array_unique([...array_column(all("SELECT name FROM expense_categories ORDER BY name"), 'name'),
                                           ...array_column(all("SELECT DISTINCT category FROM expenses ORDER BY category LIMIT 100"), 'category')]));
        out(['ok' => true, 'from' => $from, 'to' => $to, 'total' => fnum(array_sum(array_column($rows, 'amount'))),
             'by' => array_map(fn($k, $v) => ['name' => $k, 'v' => fnum($v)], array_keys($by), array_values($by)),
             'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'date' => $r['spent_on'], 'category' => $r['category'], 'amount' => fnum($r['amount']),
                 'paid_to' => (string) $r['paid_to'], 'mode' => pay_mode_label('expenses', $r, $accs), 'note' => (string) $r['note'], 'by' => (string) $r['by_name'],
                 'photo' => !empty($r['photo'])], $rows),
             'categories' => $cats, 'can_add' => can('expenses.add'), 'can_delete' => can('expenses.delete'), 'photo_ok' => expenses_photo_ready()]);

    case 'expense_save':
        mobile_need('expenses.add');
        $amt = round(num(in('amount')), 2);
        $cat = mb_substr(trim((string) in('category')), 0, 80);
        if ($cat === '') fail('Choose or type a category.');
        if ($amt <= 0) fail('Enter the amount.');
        if ($amt > 10000000) fail('The amount is too large — check it (₹1 crore at most).');
        $on = clean_date(in('spent_on')) ?: today();
        if ($why = v_date($on, 'The date', false, 2)[1]) fail($why);
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Bank Transfer', 'Card'], true) ? in('mode') : 'Cash';
        $row = ['category' => $cat, 'amount' => $amt, 'spent_on' => $on, 'paid_to' => mb_substr(trim((string) in('paid_to')), 0, 150) ?: null,
            'mode' => $mode, 'note' => mb_substr(trim((string) in('note')), 0, 300) ?: null, 'created_by' => $U['id']];
        if (($ph = (string) in('photo')) !== '' && expenses_photo_ready()) {   // app 1.30: the receipt photo (made JPEG, at most 1600 px)
            $jpg = expense_photo_jpeg($ph);
            if ($jpg === null) fail('The receipt photo could not be read. Take it again.');
            $row['photo'] = $jpg;
        }
        $eid = insert('expenses', $row);
        $acc = pay_account_input('in');
        if (!isset(book_accounts()[$acc['account_id']])) $acc['account_id'] = 0;   // closed meanwhile: by the payment mode
        pay_account_after('expenses', (int) $eid, $mode, $acc, (int) $U['id']);
        q("INSERT IGNORE INTO expense_categories (name) VALUES (?)", [$cat]);   // the website's category list learns it too
        out(['ok' => true, 'id' => (int) $eid]);

    case 'expense_delete':
        mobile_need('expenses.delete');
        $eid = (int) in('id');
        $e = one("SELECT * FROM expenses WHERE id = ?", [$eid]);
        if (!$e) fail('Expense not found.', 404);
        if (party_scoped() && (int) $e['created_by'] !== (int) $U['id']) fail('Expense not found.', 404);
        q("DELETE FROM expenses WHERE id = ?", [$eid]);
        out(['ok' => true]);

    // ------------------------------------------------------------------------- app 1.30
    case 'my_photo':   // the login's own photo (Settings → My profile): a new one replaces the old; remove=1 takes it away
        require_once APP_ROOT . '/includes/owner_messages.php';
        if (!users_photo_ready()) fail('Photos need the database update (V056). Ask your software provider.');
        if (in('remove')) { q("UPDATE users SET photo = NULL WHERE id = ?", [$U['id']]); out(['ok' => true, 'photo' => null]); }
        $d = (string) in('photo');
        $raw = preg_match('~^data:image/[a-z+]+;base64,~', $d) ? base64_decode(substr($d, strpos($d, ',') + 1), true) : false;
        $small = $raw ? review_logo_thumb($raw, 256, true) : null;   // made small again here: 256 px WebP, nothing else of the file kept
        if ($small === null) fail('This photo could not be read. Try another one.');
        q("UPDATE users SET photo = ? WHERE id = ?", [$small, $U['id']]);
        out(['ok' => true, 'photo' => user_photo_data_url((int) $U['id'])]);

    case 'closing':   // the evening closing summary (a notification at the time set in the app) and the home-screen widget
        $tday = today(); $by = [];
        $sales = 0.0; $bills = 0; $exp = 0.0; $dues = null; $dueN = 0;
        if (can('dashboard.view') || can('bills.view')) {
            $sales = fnum(scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date = ?", [$tday]));
            $bills = (int) scalar("SELECT COUNT(*) FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date = ?", [$tday]);
            foreach (all("SELECT mode, SUM(v) v FROM (SELECT COALESCE(NULLIF(payment_mode, ''), 'Cash') mode, paid_amount v FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date = ? AND paid_amount > 0
                          UNION ALL SELECT mode, amount FROM customer_payments WHERE account_only = 0 AND " . party_sql('customer', 'customer_id') . " AND amount > 0 AND paid_on = ?) x GROUP BY mode ORDER BY v DESC", [$tday, $tday]) as $r) {
                $m = $r['mode'] === 'Bank Transfer' ? 'Bank' : (string) $r['mode'];
                if ($m === 'Credit') continue;
                $by[$m] = ($by[$m] ?? 0) + fnum($r['v']);
            }
        }
        if (can('expenses.view')) $exp = fnum(scalar("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE spent_on = ?" . (party_scoped() ? ' AND created_by = ' . (int) $U['id'] : ''), [$tday]));
        if (can('customers.view')) {
            $rows = all("SELECT balance FROM (" . customers_sql() . ") x WHERE balance > 0.5");
            $dues = fnum(array_sum(array_column($rows, 'balance'))); $dueN = count($rows);
        }
        $inr = fn($v) => '₹' . number_format((float) $v, 0, '.', ',');
        $got = array_sum($by);
        $body = [];
        $body[] = 'Sales ' . $inr($sales) . ' · ' . $bills . ' bill' . ($bills === 1 ? '' : 's');
        if ($got > 0) $body[] = 'Collected ' . $inr($got) . ': ' . implode(' · ', array_map(fn($k, $v) => $k . ' ' . $inr($v), array_keys($by), array_values($by)));
        if ($exp > 0) $body[] = 'Expenses ' . $inr($exp);
        if ($dues !== null && $dues > 0) $body[] = 'To collect ' . $inr($dues) . ' from ' . $dueN . ' customer' . ($dueN === 1 ? '' : 's');
        $low = can('items.view') ? stock_counts() : null;
        if ($low && ($low['low'] + $low['out']) > 0) $body[] = 'Stock: ' . $low['low'] . ' low · ' . $low['out'] . ' out';
        // app 1.31 widget: last 7 days as a chart (sales / collected / purchases) and today's reminders
        $from7 = date('Y-m-d', strtotime($tday . ' -6 days')); $days = [];
        for ($i = 0; $i < 7; $i++) { $d = date('Y-m-d', strtotime($from7 . " +$i days")); $days[$d] = ['d' => date('D', strtotime($d)), 's' => 0.0, 'c' => 0.0, 'p' => 0.0]; }
        if (can('dashboard.view') || can('bills.view')) {
            foreach (all("SELECT invoice_date d, SUM(total) v FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date BETWEEN ? AND ? GROUP BY invoice_date", [$from7, $tday]) as $r)
                if (isset($days[$r['d']])) $days[$r['d']]['s'] = fnum($r['v']);
            foreach (all("SELECT d, SUM(v) v FROM (SELECT invoice_date d, paid_amount v FROM invoices WHERE account_only = 0 AND " . party_bill_sql() . " AND invoice_date BETWEEN ? AND ? AND paid_amount > 0
                          AND COALESCE(payment_mode, '') <> 'Credit'
                          UNION ALL SELECT paid_on, amount FROM customer_payments WHERE account_only = 0 AND " . party_sql('customer', 'customer_id') . " AND amount > 0 AND paid_on BETWEEN ? AND ?) x GROUP BY d", [$from7, $tday, $from7, $tday]) as $r)
                if (isset($days[$r['d']])) $days[$r['d']]['c'] = fnum($r['v']);
        }
        if (can('purchases.view'))
            foreach (all("SELECT bill_date d, SUM(total) v FROM purchases WHERE " . party_sql('supplier', 'supplier_id') . " AND bill_date BETWEEN ? AND ? GROUP BY bill_date", [$from7, $tday]) as $r)
                if (isset($days[$r['d']])) $days[$r['d']]['p'] = fnum($r['v']);
        $rem = null;
        if (can('reminders.view')) {
            $B = daily_brief(3);
            $rem = ['n' => count($B['tasks'] ?? []), 'late' => count(array_filter($B['tasks'] ?? [], fn($t) => ($t['days'] ?? 0) < 0)),
                    'items' => array_map(fn($t) => ['t' => (string) ($t['text'] ?? ''), 'w' => (string) ($t['when'] ?? ''), 'late' => ($t['days'] ?? 0) < 0], array_slice($B['tasks'] ?? [], 0, 3))];
        }
        out(['ok' => true, 'shop' => company_name(), 'title' => 'Today at ' . company_name(), 'body' => $body, 'empty' => $bills === 0 && $got <= 0 && $exp <= 0,
             'widget' => ['shop' => company_name(), 'sales' => $sales, 'bills' => $bills, 'collected' => fnum($got), 'dues' => $dues, 'at' => date('h:i A'),
                          'days' => array_values($days), 'purch' => can('purchases.view'), 'rem' => $rem]]);

    case 'bill_collect':   // money received for a bill (Collect by UPI → Mark received): on the bill's customer, walk-in too
        mobile_need('payments.receive');
        $inv = one("SELECT * FROM invoices WHERE id = ?", [(int) in('id')]);
        if (!$inv) fail('Bill not found.', 404);
        party_guard_bill($inv);
        $amt = round(num(in('amount')), 2);
        if ($amt <= 0) fail('Enter the amount received.');
        $mode = in_array(in('mode'), ['Cash', 'UPI', 'Card', 'Bank', 'Cheque'], true) ? in('mode') : 'UPI';
        $pid = insert('customer_payments', ['customer_id' => (int) $inv['customer_id'], 'invoice_id' => (int) $inv['id'], 'amount' => $amt, 'mode' => $mode, 'paid_on' => today(),
            'note' => 'Bill ' . $inv['invoice_no'] . ($mode === 'UPI' ? ' · UPI' : ''), 'created_by' => $U['id'], 'created_at' => date('Y-m-d H:i:s')]);
        refresh_invoice_status((int) $inv['id']); q("UPDATE invoices SET updated_at = NOW() WHERE id = ?", [$inv['id']]);
        $accWarn = '';
        try { pay_account_after('customer_payments', (int) $pid, $mode, pay_account_input('in'), (int) $U['id']); }
        catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { $accWarn = 'Payment saved, but not its account: ' . $e->getMessage(); }
        out(['ok' => true, 'id' => (int) $pid, 'warn' => $accWarn ?: mobile_payment_photos_save('customer', (int) $pid, (int) $U['id'])]);

    case 'item_barcode':   // a product's barcode for a label: its own, or (make=1) an in-shop EAN-13 from its number, saved
        mobile_need('items.view');
        require_once APP_ROOT . '/includes/barcode.php';
        $it = one("SELECT id, name, part_number, brand, unit, sale_price, mrp, gst_rate, price_includes_gst, barcode FROM items WHERE id = ?", [(int) in('id')]);
        if (!$it) fail('Product not found.', 404);
        $code = trim((string) $it['barcode']);
        if ($code === '' && in('make')) {
            mobile_need('items.edit');
            try { $code = (string) item_barcode_ensure((int) $it['id']); } catch (RuntimeException $e) { fail($e->getMessage()); }
        }
        out(['ok' => true, 'code' => $code !== '' ? $code : null, 'made' => $code !== '' && str_starts_with($code, '2') && is_ean13($code),
             'ean13' => $code !== '' && is_ean13($code), 'can_make' => can('items.edit'),
             'svg' => $code !== '' ? 'data:image/svg+xml;base64,' . base64_encode(barcode_svg($code)) : null,
             'name' => $it['name'], 'part' => (string) $it['part_number'], 'mrp' => fnum($it['mrp']), 'price' => fnum($it['sale_price']), 'label_price' => label_price($it)]);   // label_price: MRP, else with GST as on the website's labels

    case 'expense_photo':   // the receipt photo of an expense (data URI)
        mobile_need('expenses.view');
        if (!expenses_photo_ready()) fail('Not found.', 404);
        $e = one("SELECT id, created_by, photo FROM expenses WHERE id = ?", [(int) in('id')]);
        if (!$e || !$e['photo'] || (party_scoped() && (int) $e['created_by'] !== (int) $U['id'])) fail('Photo not found.', 404);
        out(['ok' => true, 'photo' => 'data:image/jpeg;base64,' . base64_encode((string) $e['photo'])]);

    // ------------------------------------------------------------------------- morning brief + own reminders (includes/daily_brief.php)
    case 'brief':   // the morning notification (the app asks for it once a day by itself) and the Reminders screen header
        out(['ok' => true, 'shop' => company_name()] + daily_brief());

    case 'tasks':   // open reminders (cheques, payments, to-dos); with lists=1 also the suppliers / customers for the form
        mobile_need('reminders.view');
        if (!task_reminders_ready()) fail('Reminders need the database update (migration V042). Ask your software provider.');
        $nf = reminder_files_counts();   // app 1.68
        $map = fn($r) => ['id' => (int) $r['id'], 'files' => $nf[(int) $r['id']] ?? 0, 'kind' => $r['kind'], 'type' => task_reminder_type($r), 'title' => $r['title'], 'text' => task_reminder_text($r), 'loan' => task_reminder_loan((int) $r['id']),   // app 1.56: an instalment is paid on the loan
            'party' => $r['party'], 'phone' => task_reminder_call($r), 'party_key' => $r['supplier_id'] ? 's:' . $r['supplier_id'] : ($r['customer_id'] ? 'c:' . $r['customer_id'] : ''),
            'amount' => $r['amount'] === null ? null : fnum($r['amount']), 'due' => $r['due'] === null ? null : fnum($r['due']), 'cheque_no' => $r['cheque_no'], 'bank_name' => $r['bank_name'],
            'date' => $r['due_date'], 'time' => $r['due_time'], 'days' => $r['days'], 'when' => $r['when'], 'remind_before' => (int) $r['remind_before'],
            'repeat' => $r['repeat_every'], 'note' => $r['note'],
            'showing' => strtotime($r['due_date'] . ' -' . (int) $r['remind_before'] . ' days') <= strtotime(today())];
        $res = ['ok' => true, 'rows' => array_map($map, task_reminders_open()), 'due_days' => supplier_due_days(), 'time_ok' => task_reminder_time_ready()];
        if (in('lists')) {
            $res['suppliers'] = array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone']], all("SELECT id, name, phone FROM suppliers WHERE active = 1 AND " . party_sql('supplier', 'id') . " ORDER BY name"));
            $res['customers'] = array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'phone' => (string) $r['phone']], all("SELECT id, name, phone FROM customers WHERE active = 1 AND " . party_sql('customer', 'id') . " ORDER BY name"));
            if (serials_imei()) foreach (['suppliers' => 'supplier', 'customers' => 'customer'] as $k => $t) {   // app 1.79, mobile phone shops: the due with days
                if ($t === 'customer' ? !can('customers.view') : !can('suppliers.view') && !can('purchases.view')) continue;
                $due = array_column(with_due_days($t, all("SELECT id, balance FROM (" . ($t === 'customer' ? customers_sql() : suppliers_sql()) . ") x WHERE ABS(balance) > 0.5")), null, 'id');
                foreach ($res[$k] as &$r) if (isset($due[$r['id']])) $r += ['balance' => fnum($due[$r['id']]['balance']), 'due_days' => $due[$r['id']]['due_days']];
                unset($r);
            }
        }
        out($res);

    case 'bank_look':   // app 1.67: what the bank's messages on this phone are (includes/bank_messages.php); nothing is saved
    case 'bank_save':   // … the answer to one
    case 'bank_log':    // … the last answers
        require_once APP_ROOT . '/includes/bank_messages.php';
        if (!can('payments.receive') && !can('suppliers.pay')) mobile_need('payments.receive');
        if (!bank_messages_ready()) fail('Bank messages need the database update (migration V069). Ask your software provider.', 409);
        if ($a === 'bank_log') out(['ok' => true, 'rows' => bank_message_log()]);
        $need = fn($m) => $m['kind'] === 'in' ? 'payments.receive' : 'suppliers.pay';
        try {
            if ($a === 'bank_look') {
                $rows = []; $accs = [];
                foreach (array_slice((array) in('rows', []), 0, 60) as $x) {
                    if (!is_array($x)) continue;
                    try { $m = bank_message_clean($x); } catch (RuntimeException $e) { continue; }
                    if (can($need($m))) $rows[] = ['k' => (string) ($x['k'] ?? ''), 'bank' => $accs[$m['acc']] ??= bank_message_account($m)] + bank_message_look($m);
                }
                out(['ok' => true, 'rows' => $rows, 'loans' => bank_message_loans(), 'can_loan' => can('books.manage') && cash_ready(), 'can_expense' => can('expenses.add'),
                     'categories' => can('expenses.add') ? array_column(all("SELECT name FROM expense_categories ORDER BY name"), 'name') : []]);
            }
            $m = bank_message_clean((array) in('msg', []));
            mobile_need($need($m));
            $r = bank_message_save($m, (string) in('src'), clean_date(in('date')) ?: '', (string) in('category'), (int) $U['id']);
        } catch (PDOException $e) { throw $e; } catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true] + $r);

    case 'task_save':
        mobile_need('reminders.send');
        try { $id = task_reminder_save([
                'kind' => in('kind'), 'party' => in('party'), 'title' => in('title'), 'amount' => in('amount'), 'cheque_no' => in('cheque_no'),
                'bank_name' => in('bank_name'), 'due_date' => in('date'), 'due_time' => in('time'), 'remind_before' => in('remind_before', 1), 'repeat_every' => in('repeat'), 'note' => in('note'),
            ], (int) in('id'), (int) $U['id']); }
        catch (RuntimeException $e) { fail($e->getMessage()); }
        out(['ok' => true, 'id' => $id]);

    case 'task_done':
    case 'task_cancel':
        mobile_need('reminders.send');
        $id = (int) in('id');
        if (!task_reminders_ready() || !one("SELECT id FROM task_reminders WHERE id = ? AND status = 'open'", [$id])) fail('Reminder not found.', 404);
        if ($a === 'task_cancel') { q("UPDATE task_reminders SET status = 'cancelled' WHERE id = ?", [$id]); out(['ok' => true]); }
        $next = task_reminder_done($id);
        out(['ok' => true, 'next' => $next]);

    case 'stock':
        mobile_need('items.view');
        $f = (string) in('f');
        $w = ['active = 1', item_sql('id')]; $P = [];   // V060: own products only for a limited login
        if (in_array($f, ['ok', 'low', 'out'], true)) $w[] = STOCK_STATE_SQL . " = '$f'";
        if (($term = trim((string) in('q'))) !== '') array_push($P, "%$term%", "%$term%", "%$term%", $term);
        $order = $f === 'low' || $f === 'out' ? 'stock_qty - reorder_level, name' : item_last_used_sql() . ' DESC, id DESC';   // recently used first
        $order = ['new' => 'id DESC', 'az' => 'name, id', 'qty' => 'stock_qty DESC, id DESC', 'least' => 'stock_qty, id DESC', 'price' => 'sale_price DESC, id DESC', 'recent' => item_last_used_sql() . ' DESC, id DESC'][in('sort')] ?? $order;
        $run = fn(string $or = '', array $op = []) => all("SELECT id, group_id, part_number, name, brand, unit, stock_qty, reorder_level, sale_price, dealer_price, purchase_price, gst_rate, mrp, rack_location, " . STOCK_STATE_SQL . " state
                     FROM items WHERE " . implode(' AND ', $w) . ($term !== '' ? " AND (name LIKE ? OR part_number LIKE ? OR brand LIKE ? OR barcode = ?$or)" : '') . " ORDER BY $order LIMIT 300", [...$P, ...$op]);
        [$rows, $units] = $term !== '' ? serials_search($term, $run) : [$run(), []];   // app 1.51: a battery's serial number (QR) finds its product
        require_once APP_ROOT . '/includes/delete_requests.php';
        $delAsk = delreq_can_ask('item'); $delIds = $delAsk ? delreq_pending_ids('item') : [];
        require_once APP_ROOT . '/includes/item_photos.php';
        $pics = item_main_photos($rows);   // app 1.23+: thumbnail in the list, the photo on the product sheet
        out(['ok' => true, 'counts' => stock_counts(), 'del_ok' => $delAsk, 'del_direct' => true, 'rows' => array_map(fn($r) => ['id' => (int) $r['id'], 'part' => $r['part_number'], 'name' => $r['name'], 'del_asked' => isset($delIds[(int) $r['id']]), 'sn' => serials_unit_info($units[(int) $r['id']] ?? null),
            'thumb' => isset($pics[(int) $r['id']]) ? abs_url(item_thumb_url($pics[(int) $r['id']])) : null,
            'photo' => isset($pics[(int) $r['id']]) ? abs_url(item_photo_url($pics[(int) $r['id']])) : null,
            'brand' => $r['brand'], 'unit' => $r['unit'], 'qty' => fqty($r['stock_qty']), 'low_at' => fqty($r['reorder_level']), 'state' => $r['state'],
            'price' => with_gst($r['sale_price'], $r['gst_rate']), 'dealer' => with_gst($r['dealer_price'], $r['gst_rate']), 'mrp' => fnum($r['mrp']), 'rack' => $r['rack_location'], 'gst' => fnum($r['gst_rate']),
            'cost' => can('items.cost') ? with_gst($r['purchase_price'], $r['gst_rate']) : null], $rows)]);

    case 'stock_adjust':
        mobile_need('items.adjust');
        $id = (int) in('item_id');
        $it = one("SELECT * FROM items WHERE id = ?", [$id]);
        if (!$it) fail('Product not found.', 404);
        $mode = (string) in('mode'); $qty = num(in('qty'));
        if ($qty < 0 || ($qty == 0 && $mode !== 'set')) fail('Enter a quantity.');
        $change = $mode === 'in' ? $qty : ($mode === 'out' ? -$qty : $qty - (float) $it['stock_qty']);
        if (abs($change) > 0.0001) move_stock($id, $change, 'adjustment', 'adjust', null, mb_substr(trim((string) in('note')), 0, 200) ?: 'Adjusted from the mobile app');
        out(['ok' => true, 'qty' => fqty(scalar("SELECT stock_qty FROM items WHERE id = ?", [$id]))]);

    case 'low_level':
        mobile_need('items.edit');
        $id = (int) in('item_id');
        if (!one("SELECT id FROM items WHERE id = ?", [$id])) fail('Product not found.', 404);
        q("UPDATE items SET reorder_level = ? WHERE id = ?", [max(0, num(in('level'))), $id]);
        out(['ok' => true]);

    // ------------------------------------------------------------------------- settings (company details)
    case 'company':
        out(['ok' => true, 'can_edit' => can('settings.company'), 'company' => [
            'company_name' => company_name(), 'company_tagline' => (string) setting('company_tagline', ''),
            'company_address' => (string) setting('company_address', ''), 'company_phone' => (string) setting('company_phone', ''),
            'company_email' => (string) setting('company_email', ''), 'company_gstin' => (string) setting('company_gstin', ''),
            'company_state' => (string) setting('company_state', ''), 'company_state_code' => (string) setting('company_state_code', ''),
        ], 'logo' => abs_url(company_logo_url())]);

    case 'send_lang_save':   // the shop's language for customers + ask every time (same as Settings → Company on the website)
        mobile_need('settings.company');
        save_setting('bill_lang', lang_customer_ok((string) in('lang')));
        save_setting('send_lang_ask', in('ask') ? '1' : '0');
        save_setting('pdf_settings_ts', (string) time());   // saved bill PDFs are re-made in the new language
        out(['ok' => true, 'send_lang' => send_lang_info(true)]);

    case 'company_save':
        mobile_need('settings.company');
        if (trim((string) in('company_name')) === '') fail('Enter the shop name.');
        foreach (['company_name', 'company_tagline', 'company_address', 'company_phone', 'company_email', 'company_gstin', 'company_state', 'company_state_code'] as $k) {
            save_setting($k, mb_substr(trim((string) in($k)), 0, 500));
        }
        save_setting('pdf_settings_ts', (string) time());   // bill PDFs are rebuilt with the new details
        out(['ok' => true, 'shop' => shop_info()]);

    case 'logo_save':
        mobile_need('settings.company');
        if (!preg_match('#^data:image/(png|jpe?g|webp);base64,(.+)$#s', (string) in('image'), $m)) fail('Choose a PNG or JPG picture.');
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) > 2 * 1024 * 1024) fail('The picture must be under 2 MB.');
        if (@getimagesizefromstring($bytes) === false) fail('That file is not a picture.');
        $ext = LOGO_TYPES[$m[1]] ?? 'png';
        delete_company_logo();
        $dest = UPLOADS_REL . '/logo.' . $ext;
        if (@file_put_contents(APP_ROOT . '/' . $dest, $bytes) === false) fail('The logo could not be saved on the server (assets/uploads not writable).', 500);
        @chmod(APP_ROOT . '/' . $dest, 0644);
        save_setting('company_logo', $dest);
        save_setting('pdf_settings_ts', (string) time());
        out(['ok' => true, 'shop' => shop_info()]);
    }
    mobile_route_action($a, $U);      // rc_*: route collection (includes/mobile_route.php)
    mobile_home_action($a, $U);
    mobile_orders_action($a, $U);
    mobile_settings_action($a, $U);
    mobile_service_action($a, $U);
    fail('Unknown action.', 404);
} catch (Throwable $e) {
    error_log('mobile api ' . $a . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    fail('Something went wrong on the server. Try again.', 500);
}
