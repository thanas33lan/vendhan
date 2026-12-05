<?php
/**
 * Online shop on the public website (migration V050).
 *
 *   Pages (no login): shop.php (catalogue), product.php (one product, photos), cart.php, checkout.php, order.php (the buyer's order page).
 *   Admin: admin/shop/orders.php + order.php (orders, status, shop settings), admin/items/photos.php (product photos).
 *   An order becomes a normal bill with "Make bill" → admin/invoices/edit.php?web_order=<id> (stock and GST reports follow the bill).
 *
 * Products: active, with an MRP or a selling price. The website sells at the MRP (MRP always includes GST); a product
 * without an MRP is sold at its retail price including GST (items store selling prices before GST).
 * Payment: cash on delivery only (for now).
 * Photos: up to SHOP_MAX_PHOTOS per product, saved as WEBP in UPLOADS_REL/products/. Two kinds:
 *   upload — the shop's own photo of the part;
 *   free   — a picture with NO copyright (public domain mark / CC0) found through Openverse (api.openverse.org). Shown as
 *            "Representative picture" with its credit: it shows that kind of part, not necessarily the exact one.
 * Nothing here runs before the migration: shop_ready() is false and every page / link stays hidden.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

const SHOP_MAX_PHOTOS = 3;
const SHOP_PER_PAGE   = 24;
const SHOP_MAX_QTY    = 999;
const SHOP_STATUSES   = [   // status => [label, badge colour, icon]
    'new'       => ['New',       'warning',   'bi-bell'],
    'confirmed' => ['Confirmed', 'info',      'bi-check2'],
    'packed'    => ['Packed',    'primary',   'bi-box-seam'],
    'shipped'   => ['On the way','primary',   'bi-truck'],
    'delivered' => ['Delivered', 'success',   'bi-check2-all'],
    'cancelled' => ['Cancelled', 'secondary', 'bi-x-circle'],
];
const OPENVERSE_API = 'https://api.openverse.org/v1/images/';
const FREE_LICENCES = ['cc0' => 'CC0 (no rights reserved)', 'pdm' => 'Public domain'];

/** Are the shop tables there (migration V050)? */
function shop_ready(): bool
{
    static $ok = null;
    if ($ok === null) { try { $ok = (bool) all("SHOW TABLES LIKE 'web_orders'") && (bool) all("SHOW TABLES LIKE 'item_images'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Is the shop open on the website? */
function shop_on(): bool
{
    return shop_ready() && (string) setting('shop_on', '0') === '1';
}

/** Shop settings (Online orders → Shop settings), with defaults. */
function shop_opts(): array
{
    return [
        'delivery_charge' => max(0, (float) setting('shop_delivery_charge', '0')),   // ₹ per order
        'free_above'      => max(0, (float) setting('shop_free_above', '0')),        // free delivery from this order value (0 = never)
        'min_order'       => max(0, (float) setting('shop_min_order', '0')),
        'show_no_stock'   => (string) setting('shop_show_no_stock', '1') === '1',    // list out-of-stock products ("Ask on WhatsApp")
        'order_no_stock'  => (string) setting('shop_order_no_stock', '0') === '1',   // let buyers order them anyway
        'need_photo'      => (string) setting('shop_need_photo', '0') === '1',       // list only products that have a photo
        'area'            => trim((string) setting('shop_area', '')),                // "We deliver in and around …"
        'notify_email'    => trim((string) setting('shop_notify_email', '')) ?: trim((string) setting('company_email', '')),
    ];
}

/* ------------------------------------------------------------------ products */

/** Website price per unit including GST: the MRP; without an MRP the retail price incl. GST. 2 decimals. */
function shop_price(array $it): float
{
    if ((float) $it['mrp'] > 0) return round((float) $it['mrp'], 2);
    return round((float) $it['sale_price'] * (1 + (float) $it['gst_rate'] / 100), 2);
}

/** SQL condition for products the website lists (alias i). */
function shop_where(?array $o = null): string
{
    $o ??= shop_opts();
    $w = "i.active = 1 AND (i.mrp > 0 OR i.sale_price > 0)";
    if (!$o['show_no_stock']) $w .= " AND i.stock_qty > 0";
    if ($o['need_photo']) $w .= " AND EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)";
    return $w;
}

/** Can this product be put in the cart? [ok, max qty] */
function shop_orderable(array $it, ?array $o = null): array
{
    $o ??= shop_opts();
    $stock = (float) $it['stock_qty'];
    if ($stock <= 0 && !$o['order_no_stock']) return [false, 0];
    return [true, $o['order_no_stock'] ? SHOP_MAX_QTY : (int) min(SHOP_MAX_QTY, floor($stock))];
}

/** Photos of these products: [item_id => [rows…]] in display order (at most SHOP_MAX_PHOTOS each). */
function shop_images(array $itemIds): array
{
    $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
    if (!$itemIds || !shop_ready()) return [];
    $out = [];
    foreach (array_chunk($itemIds, 500) as $chunk) {
        $rows = all("SELECT * FROM item_images WHERE item_id IN (" . implode(',', $chunk) . ") ORDER BY item_id, sort, id");
        foreach ($rows as $r) {
            if (count($out[(int) $r['item_id']] ?? []) < SHOP_MAX_PHOTOS) $out[(int) $r['item_id']][] = $r;
        }
    }
    return $out;
}

/** Public URL of a product photo (cache-busted), '' when the file is missing. */
function shop_img_url(string $rel): string
{
    if ($rel === '' || str_contains($rel, '..') || !str_starts_with($rel, shop_image_dir() . '/')) return '';
    $f = APP_ROOT . '/' . $rel;
    return is_file($f) ? url($rel) . '?v=' . filemtime($f) : '';
}

function shop_image_dir(): string { return UPLOADS_REL . '/products'; }

/** Address of a product page. */
function shop_product_url(array $it): string
{
    $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $it['name'])), '-');
    return url('product.php?id=' . (int) $it['id'] . ($slug !== '' ? '&n=' . substr($slug, 0, 60) : ''));
}

/* ------------------------------------------------------------------ photos */

/**
 * Re-encode a picture file to WEBP (checked with getimagesize, drawn again with GD: nothing but the picture is kept),
 * at most $maxPx on the long side, saved under shop_image_dir(). Returns [relative path, null] or [null, error].
 */
function shop_image_from_file(string $path, int $maxPx = 1200): array
{
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) return [null, 'use a JPG, PNG, WEBP or GIF picture'];
    if ($info[0] * $info[1] > 40_000_000) return [null, 'picture is too big (over 40 megapixels)'];
    $src = @imagecreatefromstring((string) file_get_contents($path));
    if (!$src) return [null, 'that file is not a readable picture'];
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {          // phone photos: honour rotation
        $or = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        if ($or === 3) $src = imagerotate($src, 180, 0); elseif ($or === 6) $src = imagerotate($src, -90, 0); elseif ($or === 8) $src = imagerotate($src, 90, 0);
    }
    [$w, $h] = [imagesx($src), imagesy($src)];
    $k = min(1, $maxPx / max($w, $h));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($h * $k));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $dir = APP_ROOT . '/' . shop_image_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [null, 'could not create ' . shop_image_dir() . ' (is assets/uploads writable?)'];
    $rel = shop_image_dir() . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(5)) . '.webp';
    if (!@imagewebp($dst, APP_ROOT . '/' . $rel, 82)) return [null, 'could not save the picture'];
    @chmod(APP_ROOT . '/' . $rel, 0644);
    return [$rel, null];
}

/** How many photos a product has. */
function shop_photo_count(int $itemId): int
{
    return (int) scalar("SELECT COUNT(*) FROM item_images WHERE item_id = ?", [$itemId]);
}

/** Add a saved photo file to a product (last place). $meta: source, licence, credit, source_url. */
function shop_add_photo(int $itemId, string $rel, array $meta = []): int
{
    $sort = (int) scalar("SELECT COALESCE(MAX(sort) + 1, 0) FROM item_images WHERE item_id = ?", [$itemId]);
    return insert('item_images', [
        'item_id' => $itemId, 'file' => $rel, 'sort' => min(120, $sort),
        'source' => ($meta['source'] ?? 'upload') === 'free' ? 'free' : 'upload',
        'licence' => isset($meta['licence']) ? mb_substr((string) $meta['licence'], 0, 20) : null,
        'credit' => isset($meta['credit']) ? mb_substr((string) $meta['credit'], 0, 255) : null,
        'source_url' => isset($meta['source_url']) ? mb_substr((string) $meta['source_url'], 0, 400) : null,
    ]);
}

/** Remove a photo; its file goes too unless another product uses the same file. */
function shop_delete_photo(int $photoId): void
{
    $p = one("SELECT * FROM item_images WHERE id = ?", [$photoId]);
    if (!$p) return;
    q("DELETE FROM item_images WHERE id = ?", [$photoId]);
    if (!scalar("SELECT 1 FROM item_images WHERE file = ? LIMIT 1", [$p['file']])
        && str_starts_with((string) $p['file'], shop_image_dir() . '/') && !str_contains((string) $p['file'], '..')) {
        @unlink(APP_ROOT . '/' . $p['file']);
    }
}

/** Make this photo the product's main (first) picture. */
function shop_photo_to_front(int $photoId): void
{
    $p = one("SELECT * FROM item_images WHERE id = ?", [$photoId]);
    if (!$p) return;
    $ids = array_column(all("SELECT id FROM item_images WHERE item_id = ? ORDER BY sort, id", [$p['item_id']]), 'id');
    $ids = array_merge([$photoId], array_values(array_diff(array_map('intval', $ids), [$photoId])));
    foreach ($ids as $n => $id) q("UPDATE item_images SET sort = ? WHERE id = ?", [$n, $id]);
}

/* ------------------------------------------------------------------ free pictures (no copyright) */

/** Words to search free pictures with for a product: its category, else the start of its name (no part numbers / sizes). */
function free_photo_query(array $it): string
{
    $src = trim((string) ($it['category'] ?? '')) !== '' ? (string) $it['category'] : (string) $it['name'];
    $words = preg_split('/[^a-z]+/', strtolower($src), -1, PREG_SPLIT_NO_EMPTY);
    $stop = ['and', 'for', 'the', 'with', 'set', 'kit', 'assy', 'assembly', 'nos', 'pcs', 'new', 'type', 'big', 'small', 'front', 'rear', 'left', 'right', 'lh', 'rh', 'misc', 'other', 'others', 'general', 'parts', 'part', 'spares', 'spare'];
    $words = array_values(array_filter($words, fn($w) => strlen($w) >= 3 && !in_array($w, $stop, true)));
    return implode(' ', array_slice($words, 0, 3));
}

/**
 * Search Openverse for pictures with no copyright (public domain mark / CC0 only). Each result:
 * [id, title, creator, licence, url, thumb, landing, width, height, source]. Pictures whose title / tags do not
 * contain every search word are dropped (the search alone also returns unrelated photos). Throws on network errors.
 */
function free_photo_search(string $query, int $want = 12, bool $strict = true): array
{
    $query = trim(preg_replace('/\s+/', ' ', $query));
    if ($query === '') return [];
    $res = free_photo_http(OPENVERSE_API . '?' . http_build_query(['q' => $query, 'license' => 'cc0,pdm', 'page_size' => 20, 'mature' => 'false']));
    $d = json_decode($res, true);
    if (!is_array($d) || !isset($d['results'])) throw new RuntimeException('The free picture library gave no answer' . (is_array($d) && isset($d['detail']) ? ': ' . (is_string($d['detail']) ? $d['detail'] : json_encode($d['detail'])) : '.'));
    $words = preg_split('/\s+/', strtolower($query));
    $out = [];
    foreach ($d['results'] as $r) {
        $lic = strtolower((string) ($r['license'] ?? ''));
        if (!isset(FREE_LICENCES[$lic]) || empty($r['url']) || !preg_match('~^https://~', (string) $r['url'])) continue;
        if ((int) ($r['width'] ?? 0) && (int) $r['width'] < 300) continue;
        if (!empty($r['mature'])) continue;
        $hay = strtolower((string) ($r['title'] ?? '') . ' ' . implode(' ', array_map(fn($t) => (string) ($t['name'] ?? ''), (array) ($r['tags'] ?? []))));
        if ($strict) {
            $hit = true;
            foreach ($words as $w) {   // every word, allowing plural / singular (plug ~ plugs)
                if (!preg_match('/\b' . preg_quote(rtrim($w, 's'), '/') . '(s|es)?\b/', $hay)) { $hit = false; break; }
            }
            if (!$hit) continue;
        }
        $out[] = [
            'id' => (string) $r['id'], 'title' => mb_substr(trim((string) ($r['title'] ?? '')), 0, 120) ?: 'Untitled',
            'creator' => mb_substr(trim((string) ($r['creator'] ?? '')), 0, 80), 'licence' => $lic,
            'url' => (string) $r['url'], 'thumb' => (string) ($r['thumbnail'] ?? $r['url']),
            'landing' => (string) ($r['foreign_landing_url'] ?? ''), 'width' => (int) ($r['width'] ?? 0), 'height' => (int) ($r['height'] ?? 0),
            'source' => (string) ($r['source'] ?? ''),
        ];
        if (count($out) >= $want) break;
    }
    return $out;
}

/** One picture from the library by its id (to save the one the admin picked: details are read again, never trusted from the form). */
function free_photo_get(string $id): ?array
{
    if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) return null;
    $d = json_decode(free_photo_http(OPENVERSE_API . $id . '/'), true);
    if (!is_array($d) || empty($d['url'])) return null;
    $lic = strtolower((string) ($d['license'] ?? ''));
    if (!isset(FREE_LICENCES[$lic]) || !preg_match('~^https://~', (string) $d['url'])) return null;
    return ['id' => (string) $d['id'], 'title' => mb_substr(trim((string) ($d['title'] ?? '')), 0, 120) ?: 'Untitled',
            'creator' => mb_substr(trim((string) ($d['creator'] ?? '')), 0, 80), 'licence' => $lic, 'url' => (string) $d['url'],
            'landing' => (string) ($d['foreign_landing_url'] ?? ''), 'source' => (string) ($d['source'] ?? '')];
}

/** Download a free picture and add it to the product. Returns the new photo id. */
function free_photo_save(int $itemId, array $pic): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'fp');
    try {
        file_put_contents($tmp, free_photo_http($pic['url'], 12 * 1024 * 1024));
        [$rel, $err] = shop_image_from_file($tmp);
        if (!$rel) throw new RuntimeException($err);
    } finally { @unlink($tmp); }
    $credit = '"' . $pic['title'] . '"' . ($pic['creator'] !== '' ? ' by ' . $pic['creator'] : '') . ($pic['source'] !== '' ? ' (' . $pic['source'] . ')' : '');
    return shop_add_photo($itemId, $rel, ['source' => 'free', 'licence' => $pic['licence'], 'credit' => $credit, 'source_url' => $pic['landing'] ?: $pic['url']]);
}

/** GET over HTTPS with a size limit. */
function free_photo_http(string $url, int $maxBytes = 2 * 1024 * 1024): string
{
    if (!preg_match('~^https://~', $url)) throw new RuntimeException('Only https addresses.');
    $ch = curl_init($url);
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'ShopCatalog/1.0 (product pictures; public domain only)',
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $maxBytes) {
            $buf .= $chunk;
            return strlen($buf) > $maxBytes ? 0 : strlen($chunk);   // 0 stops the download
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (strlen($buf) > $maxBytes) throw new RuntimeException('The picture is too big.');
    if ($ok === false) throw new RuntimeException('Could not reach the picture library: ' . $err);
    if ($code === 429) throw new RuntimeException('The free picture library is busy (too many searches) — try again in a few minutes.');
    if ($code < 200 || $code >= 300) throw new RuntimeException("The picture library answered HTTP $code.");
    return $buf;
}

/* ------------------------------------------------------------------ cart (in the visitor's session) */

/** Cart as [item_id => qty]. */
function shop_cart(): array
{
    $c = $_SESSION['shop_cart'] ?? [];
    return is_array($c) ? array_filter(array_map('intval', $c), fn($q) => $q > 0) : [];
}

function shop_cart_set(int $itemId, int $qty): void
{
    $c = shop_cart();
    if ($qty <= 0) unset($c[$itemId]); else $c[$itemId] = min(SHOP_MAX_QTY, $qty);
    if (count($c) > 100) $c = array_slice($c, -100, null, true);
    $_SESSION['shop_cart'] = $c;
}

function shop_cart_count(): int { return array_sum(shop_cart()); }

/**
 * The cart priced from the database now: [lines, problems]. A line: item row + qty, rate (incl. GST), amount, max.
 * Products no longer sold are dropped; quantities above the stock are lowered (each change is a "problem" message).
 */
function shop_cart_lines(?array $cart = null): array
{
    $cart ??= shop_cart();
    if (!$cart) return [[], []];
    $o = shop_opts();
    $rows = all("SELECT * FROM items i WHERE i.id IN (" . implode(',', array_map('intval', array_keys($cart))) . ")");
    $byId = array_column($rows, null, 'id');
    $lines = []; $problems = [];
    foreach ($cart as $id => $qty) {
        $it = $byId[$id] ?? null;
        if (!$it || !$it['active'] || shop_price($it) <= 0) { $problems[] = 'A product in your cart is no longer sold and was taken out.'; shop_cart_set((int) $id, 0); continue; }
        [$ok, $max] = shop_orderable($it, $o);
        if (!$ok || $max < 1) { $problems[] = $it['name'] . ' is out of stock and was taken out of the cart.'; shop_cart_set((int) $id, 0); continue; }
        if ($qty > $max) { $problems[] = 'Only ' . $max . ' of ' . $it['name'] . ' in stock — quantity changed.'; $qty = $max; shop_cart_set((int) $id, $qty); }
        $rate = shop_price($it);
        $lines[] = $it + ['qty' => $qty, 'rate' => $rate, 'amount' => round($rate * $qty, 2), 'max' => $max];
    }
    return [$lines, $problems];
}

/** Totals of priced lines: [items_total, delivery_charge, total]. */
function shop_totals(array $lines, ?array $o = null): array
{
    $o ??= shop_opts();
    $items = round(array_sum(array_column($lines, 'amount')), 2);
    $del = $items > 0 && !($o['free_above'] > 0 && $items >= $o['free_above']) ? $o['delivery_charge'] : 0;
    return [$items, $del, round($items + $del, 2)];
}

/* ------------------------------------------------------------------ orders */

/** 10-digit Indian mobile number from what was typed, or '' when it is not one. */
function shop_mobile(string $phone): string
{
    $d = preg_replace('/\D/', '', $phone);
    if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('/^[6-9]\d{9}$/', $d) ? $d : '';
}

/** Existing customer with this mobile number (phone or WhatsApp), or null. */
function shop_customer_by_phone(string $mobile): ?int
{
    if ($mobile === '') return null;
    $id = scalar("SELECT id FROM customers WHERE active = 1 AND (RIGHT(REGEXP_REPLACE(COALESCE(phone,''), '[^0-9]', ''), 10) = ?
                  OR RIGHT(REGEXP_REPLACE(COALESCE(whatsapp,''), '[^0-9]', ''), 10) = ?) ORDER BY id LIMIT 1", [$mobile, $mobile]);
    return $id ? (int) $id : null;
}

/**
 * Check the checkout form. Returns [clean data, errors].
 */
function shop_order_form(array $in): array
{
    $t = fn($k, $n) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($in[$k] ?? ''))), 0, $n);
    $d = ['name' => $t('name', 150), 'phone' => shop_mobile((string) ($in['phone'] ?? '')), 'email' => $t('email', 150),
          'address' => $t('address', 400), 'city' => $t('city', 80), 'pincode' => preg_replace('/\D/', '', (string) ($in['pincode'] ?? '')),
          'vehicle' => $t('vehicle', 80), 'note' => $t('note', 500)];
    $err = [];
    if (mb_strlen($d['name']) < 2) $err['name'] = 'Type your name.';
    if ($d['phone'] === '') $err['phone'] = 'Type a 10-digit mobile number.';
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $err['email'] = 'That email address does not look right.';
    if (mb_strlen($d['address']) < 8) $err['address'] = 'Type the full delivery address.';
    if ($d['pincode'] !== '' && !preg_match('/^[1-9]\d{5}$/', $d['pincode'])) $err['pincode'] = 'PIN code has 6 digits.';
    foreach (['email', 'city', 'pincode', 'vehicle', 'note'] as $k) if ($d[$k] === '') $d[$k] = null;
    return [$d, $err];
}

/**
 * Save an order from the cart (prices and stock read again inside the transaction). Returns the order row.
 * Throws RuntimeException with a message for the buyer when something changed (empty cart, minimum order…).
 */
function shop_place_order(array $data, array $cart): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($cart) q("SELECT id FROM items WHERE id IN (" . implode(',', array_map('intval', array_keys($cart))) . ") FOR UPDATE");
        [$lines, $problems] = shop_cart_lines($cart);
        if ($problems) throw new RuntimeException(implode(' ', $problems) . ' Please check your cart again.');
        if (!$lines) throw new RuntimeException('Your cart is empty.');
        $o = shop_opts();
        [$itemsTotal, $del, $total] = shop_totals($lines, $o);
        if ($o['min_order'] > 0 && $itemsTotal < $o['min_order']) throw new RuntimeException('The smallest order is ₹' . money($o['min_order']) . '.');
        $last = (string) scalar("SELECT order_no FROM web_orders ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $n = (int) preg_replace('/\D/', '', $last) + 1;
        $row = $data + [
            'order_no' => 'W' . str_pad((string) $n, 5, '0', STR_PAD_LEFT), 'token' => bin2hex(random_bytes(16)),
            'customer_id' => shop_customer_by_phone((string) $data['phone']), 'payment' => 'cod', 'status' => 'new',
            'items_total' => $itemsTotal, 'delivery_charge' => $del, 'total' => $total,
            'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        ];
        $id = insert('web_orders', $row);
        foreach ($lines as $l) {
            insert('web_order_items', ['order_id' => $id, 'item_id' => (int) $l['id'], 'part_number' => $l['part_number'], 'name' => $l['name'],
                'qty' => $l['qty'], 'rate' => $l['rate'], 'gst_rate' => (float) $l['gst_rate'], 'amount' => $l['amount']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return one("SELECT * FROM web_orders WHERE id = ?", [$id]);
}

/** Email the shop about a new order (Shop settings → email, else the company email). Never stops the order. */
function shop_notify(array $order): void
{
    $to = shop_opts()['notify_email'];
    if ($to === '') return;
    try {
        require_once __DIR__ . '/mailer.php';
        $lines = all("SELECT * FROM web_order_items WHERE order_id = ? ORDER BY id", [$order['id']]);
        $txt = "New online order {$order['order_no']} — cash on delivery\n\n"
             . "{$order['name']} · {$order['phone']}\n{$order['address']}" . ($order['city'] ? ", {$order['city']}" : '') . ($order['pincode'] ? " - {$order['pincode']}" : '') . "\n"
             . ($order['vehicle'] ? "Vehicle: {$order['vehicle']}\n" : '') . ($order['note'] ? "Note: {$order['note']}\n" : '') . "\n";
        foreach ($lines as $l) $txt .= '- ' . $l['name'] . ' (' . $l['part_number'] . ') × ' . qty_fmt($l['qty']) . ' = Rs. ' . money($l['amount']) . "\n";
        $txt .= ($order['delivery_charge'] > 0 ? 'Delivery: Rs. ' . money($order['delivery_charge']) . "\n" : '') . 'Total: Rs. ' . money($order['total']) . "\n\n"
              . 'Open it: ' . shop_abs_url('admin/shop/order.php?id=' . $order['id']) . "\n";
        send_mail($to, 'New online order ' . $order['order_no'] . ' · Rs. ' . money($order['total']), $txt);
    } catch (Throwable $e) { error_log('shop_notify: ' . $e->getMessage()); }
}

/** Full address (https://host/…) of a page of this site. */
function shop_abs_url(string $path): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^[a-z0-9.:-]+$/i', $host)) return url($path);
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . $host . url($path);
}

/** Orders waiting for the shop (status new) — the badge in the admin menu. */
function shop_new_orders(): int
{
    if (!shop_ready()) return 0;
    try { return (int) scalar("SELECT COUNT(*) FROM web_orders WHERE status = 'new'"); } catch (Throwable $e) { return 0; }
}

function shop_status_badge(string $s): string
{
    [$label, $c, $i] = SHOP_STATUSES[$s] ?? [$s, 'secondary', 'bi-dot'];
    return '<span class="badge bg-' . $c . '"><i class="bi ' . $i . '"></i> ' . e($label) . '</span>';
}
