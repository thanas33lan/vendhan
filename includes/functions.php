<?php
require_once __DIR__ . '/db.php';

function e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function money($n): string
{
    return number_format((float) $n, 2, '.', ',');
}

function inr($n): string
{
    return '₹' . money($n);
}

function url(string $path = ''): string
{
    return BASE_URL . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . (str_starts_with($path, 'http') ? $path : url($path)));
    exit;
}

function flash(string $msg = null, string $type = 'success')
{
    if ($msg !== null) {
        $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
        return null;
    }
    $out = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $out;
}

function post(string $k, $default = '')
{
    return $_POST[$k] ?? $default;
}

function get(string $k, $default = '')
{
    return $_GET[$k] ?? $default;
}

function num($v): float
{
    return (float) str_replace([',', ' '], '', (string) $v);
}

function today(): string
{
    return date('Y-m-d');
}

/** Indian financial year label for a date, e.g. 2026-05-01 -> "26-27" */
function fin_year(string $date = null): string
{
    $ts = strtotime($date ?? 'now');
    $y  = (int) date('Y', $ts);
    $m  = (int) date('n', $ts);
    $start = $m >= 4 ? $y : $y - 1;
    return sprintf('%02d-%02d', $start % 100, ($start + 1) % 100);
}

/** Full Indian financial year for a date, e.g. 2026-10-01 -> "2026-27", 2027-02-10 -> "2026-27". */
function fin_year_full(string $date): string
{
    $ts = strtotime($date);
    $y  = (int) date('Y', $ts);
    $start = (int) date('n', $ts) >= 4 ? $y : $y - 1;
    return sprintf('%d-%02d', $start, ($start + 1) % 100);
}

/**
 * Next GST bill number, continuing the old software's series: <prefix><FY>/<n>, e.g. VEN2026-27/25.
 * The financial year comes from the bill date; numbering restarts at 1 every April.
 */
function next_invoice_no(string $prefix, string $date): string
{
    $base = $prefix . fin_year_full($date) . '/';
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base) . '%';
    // numbers used by bills, by day-bill receipts (26A → 26) and reserved by day bills (DIRECT CUSTOMERS)
    $num = fn($t) => (int) scalar("SELECT MAX(CAST(REGEXP_SUBSTR(SUBSTRING(invoice_no, ?), '^[0-9]+') AS UNSIGNED)) FROM $t WHERE invoice_no LIKE ?",
        [strlen($base) + 1, $like]);
    return $base . (max($num('invoices'), $num('day_bills')) + 1);
}

/** Generate next document number: PREFIX/FY/0001 */
function next_doc_no(string $table, string $col, string $prefix): string
{
    $fy  = fin_year();
    $like = $prefix . '/' . $fy . '/%';
    $last = scalar("SELECT $col FROM $table WHERE $col LIKE ? ORDER BY id DESC LIMIT 1", [$like]);
    $seq = 1;
    if ($last && preg_match('#/(\d+)$#', $last, $m)) {
        $seq = (int) $m[1] + 1;
    }
    return sprintf('%s/%s/%04d', $prefix, $fy, $seq);
}

/**
 * Apply a stock movement and keep items.stock_qty in sync.
 * $qtyChange: positive = stock in, negative = stock out.
 */
function move_stock(int $itemId, float $qtyChange, string $type, string $refType = null, int $refId = null, string $note = null): void
{
    $u = current_user();
    q("UPDATE items SET stock_qty = stock_qty + :d WHERE id = :id", ['d' => $qtyChange, 'id' => $itemId]);
    $bal = (float) scalar("SELECT stock_qty FROM items WHERE id = ?", [$itemId]);
    insert('stock_movements', [
        'item_id'    => $itemId,
        'type'       => $type,
        'qty_change' => $qtyChange,
        'balance'    => $bal,
        'ref_type'   => $refType,
        'ref_id'     => $refId,
        'note'       => $note,
        'created_by' => $u['id'] ?? null,
    ]);
}

/** Customer outstanding = opening + invoiced totals - collections */
/** Retail / dealer badge for a customer row. */
function customer_type_badge(?string $type): string
{
    return $type === 'dealer'
        ? '<span class="badge badge-soft-dealer">Dealer</span>'
        : '<span class="badge badge-soft-secondary">Retail</span>';
}

/**
 * Price an item for a customer type: dealers get dealer_price when it is set, everyone else the retail sale_price.
 * Stored prices are before GST; $incl = return it including GST. With no price set, the MRP (which includes GST) is used.
 * Same rule as priceFor() in assets/js/app.js.
 */
function item_price_for(array $item, ?string $customerType, bool $incl = false): float
{
    $g = 1 + (float) ($item['gst_rate'] ?? 0) / 100;
    $excl = $customerType === 'dealer' && (float) ($item['dealer_price'] ?? 0) > 0 ? (float) $item['dealer_price'] : (float) ($item['sale_price'] ?? 0);
    if ($excl > 0) return round($incl ? $excl * $g : $excl, 2);
    $mrp = (float) ($item['mrp'] ?? 0);
    return round($incl ? $mrp : $mrp / $g, 2);
}

/** Price before GST -> including GST, and back. */
function with_gst($excl, $gstRate): float { return round((float) $excl * (1 + (float) $gstRate / 100), 2); }
function without_gst($incl, $gstRate, int $dp = 4): float { return round((float) $incl / (1 + (float) $gstRate / 100), $dp); }

function customer_balance(int $customerId): float
{
    $c = one("SELECT opening_balance FROM customers WHERE id = ?", [$customerId]);
    if (!$c) return 0.0;
    $inv  = (float) scalar("SELECT COALESCE(SUM(total),0) FROM invoices WHERE customer_id = ?", [$customerId]);
    // Payments come from two places: amount paid at billing time (invoices.paid_amount)
    // and later collections (customer_payments). They never overlap.
    $atBill = (float) scalar("SELECT COALESCE(SUM(paid_amount),0) FROM invoices WHERE customer_id = ?", [$customerId]);
    $pay    = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE customer_id = ?", [$customerId]);
    // goods the customer gave us (customer_goods) are credited to their account
    $goods  = (float) scalar("SELECT COALESCE(SUM(total),0) FROM customer_goods WHERE customer_id = ?", [$customerId]);
    return round((float) $c['opening_balance'] + $inv - $atBill - $pay - $goods, 2);
}

/** Supplier outstanding = opening + purchase totals - payments */
function supplier_balance(int $supplierId): float
{
    $s = one("SELECT opening_balance FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) return 0.0;
    $pur = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = ?", [$supplierId]);
    $pay = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = ?", [$supplierId]);
    return round((float) $s['opening_balance'] + $pur - $pay, 2);
}

function invoice_paid_total(int $invoiceId): float
{
    $direct = (float) scalar("SELECT paid_amount FROM invoices WHERE id = ?", [$invoiceId]);
    $extra  = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ?", [$invoiceId]);
    return round($direct + $extra, 2);
}

function refresh_invoice_status(int $invoiceId): void
{
    $inv = one("SELECT total FROM invoices WHERE id = ?", [$invoiceId]);
    if (!$inv) return;
    $paid = invoice_paid_total($invoiceId);
    $status = $paid <= 0 ? 'unpaid' : ($paid + 0.01 >= (float) $inv['total'] ? 'paid' : 'partial');
    q("UPDATE invoices SET status = ? WHERE id = ?", [$status, $invoiceId]);
}

/** Build a wa.me click-to-send link. Phone auto-prefixed with country code. */
function wa_link(?string $phone, string $message): string
{
    $p = preg_replace('/\D+/', '', (string) $phone);
    if ($p === '') return '#';
    if (strlen($p) === 10) {
        $p = preg_replace('/\D+/', '', (string) setting('country_code', '91')) . $p;   // setting may be "+91"
    }
    return 'https://wa.me/' . $p . '?text=' . rawurlencode($message);
}

function company_name(): string
{
    return setting('company_name', APP_NAME);
}

/** Image types accepted for the shop logo: extension => canonical extension. */
const LOGO_TYPES = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'webp' => 'webp', 'gif' => 'gif'];

/** Public URL of the uploaded shop logo (cache-busted), or null if none set. */
function company_logo_url(): ?string
{
    $rel = (string) setting('company_logo', '');
    if ($rel === '') return null;
    $abs = APP_ROOT . '/' . ltrim($rel, '/');
    if (!is_file($abs)) return null;
    return url($rel) . '?v=' . filemtime($abs);
}

/** Delete every stored logo file variant. */
/**
 * Browser-tab icon tags. Uses the shop logo when one is uploaded (small square PNG copies are made
 * from it on first use and remade whenever the logo file changes), else the built-in placeholder icon.
 */
function favicon_tags(): string
{
    $logo = APP_ROOT . '/' . ltrim((string) setting('company_logo', ''), '/');
    if (setting('company_logo', '') !== '' && is_file($logo)) {
        $out = '';
        foreach ([32 => 'icon', 180 => 'apple-touch-icon'] as $size => $rel) {
            $file = "assets/uploads/favicon-$size.png";
            $abs = APP_ROOT . '/' . $file;
            if (!is_file($abs) || filemtime($abs) < filemtime($logo)) make_square_icon($logo, $abs, $size);
            if (!is_file($abs)) { $out = ''; break; }
            $out .= '<link rel="' . $rel . '" type="image/png" sizes="' . $size . 'x' . $size . '" href="' . e(url($file) . '?v=' . filemtime($abs)) . '">' . "\n";
        }
        if ($out !== '') return $out;
    }
    return '<link rel="icon" type="image/svg+xml" href="' . e(url('assets/img/favicon.svg')) . '">' . "\n"
         . '<link rel="alternate icon" href="' . e(url('assets/img/favicon.ico')) . '" sizes="16x16 32x32 48x48">' . "\n"
         . '<link rel="apple-touch-icon" href="' . e(url('assets/img/apple-touch-icon.png')) . '">' . "\n";
}

/** Fit an image into a transparent $size×$size PNG (keeps proportions). Returns false if it cannot. */
function make_square_icon(string $src, string $dest, int $size): bool
{
    $data = @file_get_contents($src);
    $im = $data !== false ? @imagecreatefromstring($data) : false;
    if (!$im) return false;
    $w = imagesx($im); $h = imagesy($im);
    $scale = min($size / $w, $size / $h);
    $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($size, $size);
    imagealphablending($dst, false); imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagealphablending($dst, true);
    imagecopyresampled($dst, $im, (int) (($size - $nw) / 2), (int) (($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
    imagealphablending($dst, false);
    $ok = @imagepng($dst, $dest, 9);
    imagedestroy($im); imagedestroy($dst);
    return $ok;
}

function delete_company_logo(): void
{
    foreach (array_unique(LOGO_TYPES) as $ext) {
        @unlink(APP_ROOT . '/assets/uploads/logo.' . $ext);
    }
    @unlink(APP_ROOT . '/assets/uploads/favicon-32.png');
    @unlink(APP_ROOT . '/assets/uploads/favicon-180.png');
    save_setting('company_logo', '');
}

/** <img> tag for the shop logo, or '' when no logo is set. Used on print documents. */
function logo_tag(string $style = 'max-height:64px;max-width:230px;object-fit:contain'): string
{
    $u = company_logo_url();
    return $u ? '<img src="' . e($u) . '" alt="' . e(company_name()) . '" style="' . e($style) . '">' : '';
}

/** Indian-style amount in words (rupees). */
function amount_words($n): string
{
    $n = (int) round($n);
    if ($n === 0) return 'Zero Rupees Only';
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $two = function ($x) use ($ones, $tens) {
        if ($x < 20) return $ones[$x];
        return trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
    };
    $three = function ($x) use ($ones, $two) {
        $h = intdiv($x, 100); $r = $x % 100;
        return trim(($h ? $ones[$h] . ' Hundred ' : '') . ($r ? $two($r) : ''));
    };
    $parts = [];
    $crore = intdiv($n, 10000000); $n %= 10000000;
    $lakh  = intdiv($n, 100000);   $n %= 100000;
    $thou  = intdiv($n, 1000);     $n %= 1000;
    if ($crore) $parts[] = $three($crore) . ' Crore';
    if ($lakh)  $parts[] = $three($lakh) . ' Lakh';
    if ($thou)  $parts[] = $three($thou) . ' Thousand';
    if ($n)     $parts[] = $three($n);
    return trim(implode(' ', $parts)) . ' Rupees Only';
}

/** Start/end (Y-m-d) of a named period. */
function date_preset(string $name): array
{
    $t = today();
    return match ($name) {
        'today' => [$t, $t],
        'month' => [date('Y-m-01'), $t],
        'fy'    => [substr(fin_year_full($t), 0, 4) . '-04-01', $t],
        default => ['', ''],   // all dates
    };
}

/**
 * Date range from ?from=&to= (Y-m-d). Missing params -> $default preset; present but empty -> all dates.
 * Returns from/to as given ('' = open end), sql_from/sql_to safe for BETWEEN, and a display label.
 */
function date_range(string $default = 'today'): array
{
    $valid = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : '';
    if (array_key_exists('from', $_GET) || array_key_exists('to', $_GET)) {
        $f = $valid($_GET['from'] ?? ''); $t = $valid($_GET['to'] ?? '');
    } else {
        [$f, $t] = date_preset($default);
    }
    if ($f && $t && $f > $t) [$f, $t] = [$t, $f];
    $fmt = fn($d) => date('d-M-Y', strtotime($d));
    $label = !$f && !$t ? 'All dates'
        : ($f === $t ? $fmt($f) : ($f ? $fmt($f) : 'Start') . ' – ' . ($t ? $fmt($t) : 'Today'));
    return ['from' => $f, 'to' => $t, 'sql_from' => $f ?: '1000-01-01', 'sql_to' => $t ?: '9999-12-31', 'label' => $label];
}

/** Date-range picker control (one box + hidden from/to). Changing it submits the surrounding form. */
function date_range_field(array $r, string $label = 'Date range'): string
{
    return '<div class="col-auto"><label class="form-label">' . e($label) . '</label>'
        . '<div class="input-group flex-nowrap"><span class="input-group-text"><i class="bi bi-calendar3"></i></span>'
        . '<input type="text" class="form-control js-daterange" readonly style="min-width:215px;background:#fff;cursor:pointer" value="' . e($r['label']) . '"'
        . ' data-from="' . e($r['from']) . '" data-to="' . e($r['to']) . '"></div>'
        . '<input type="hidden" name="from" value="' . e($r['from']) . '"><input type="hidden" name="to" value="' . e($r['to']) . '"></div>';
}

/* ------------------------------------------------------------------ item codes (part numbers)
 * Part number = "VEN" + 3 letters of brand + 3 letters of category + the item's permanent number (items.item_no),
 * e.g. SUPER LUBE / MULTIGRADE / #1 -> VENSUPMUL001. The number never changes; the letters follow brand/category edits.
 * The supplier's / manufacturer's own part number is kept separately in items.mfr_part_no.
 */
const ITEM_CODE_PREFIX = 'VEN';

function item_code_letters(?string $s): string
{
    $s = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $s));
    return $s === '' ? 'GEN' : str_pad(substr($s, 0, 3), 3, 'X');
}

function item_code(?string $brand, ?string $category, int $itemNo): string
{
    return ITEM_CODE_PREFIX . item_code_letters($brand) . item_code_letters($category) . str_pad((string) $itemNo, 3, '0', STR_PAD_LEFT);
}

/**
 * Give an item its permanent number (if it has none) and (re)build its part number from brand + category.
 * Past bill / quotation / purchase lines of the item are updated to the new part number too.
 * Call after every insert into items, and after brand/category edits. Returns the part number.
 */
/**
 * A product was renamed: bill / quotation / purchase lines of that product that still carry the OLD name get the new one
 * (lines whose description was typed differently are left alone). Saved bill PDFs are marked for rebuilding.
 * Returns how many lines changed.
 */
function sync_item_name(int $itemId, string $oldName, string $newName): int
{
    if ($oldName === $newName || trim($newName) === '') return 0;
    $bills = array_column(all("SELECT DISTINCT invoice_id FROM invoice_items WHERE item_id = ? AND description = ?", [$itemId, $oldName]), 'invoice_id');
    $n = 0;
    foreach (['invoice_items', 'quotation_items', 'purchase_items'] as $t) {
        $n += q("UPDATE $t SET description = ? WHERE item_id = ? AND description = ?", [$newName, $itemId, $oldName])->rowCount();
    }
    refresh_bill_pdfs($bills);
    return $n;
}

/** Bills whose lines changed after saving: rebuild their saved PDFs (bill + closed day bill) the next time they are opened. */
function refresh_bill_pdfs(array $invoiceIds): void
{
    $invoiceIds = array_values(array_filter(array_map('intval', $invoiceIds)));
    if (!$invoiceIds) return;
    $in = implode(',', array_fill(0, count($invoiceIds), '?'));
    q("UPDATE invoices SET updated_at = NOW() WHERE id IN ($in)", $invoiceIds);   // invoice_pdf_saved() rebuilds when updated_at is newer
    $days = array_column(all("SELECT DISTINCT day_bill_id FROM invoices WHERE day_bill_id IS NOT NULL AND id IN ($in)", $invoiceIds), 'day_bill_id');
    if ($days) {
        require_once APP_ROOT . '/includes/day_bill.php';
        foreach ($days as $d) @unlink(day_bill_pdf_path((int) $d));                 // closed day bills are re-saved on next open
    }
}

function sync_item_code(int $itemId, ?int $wantNo = null): string
{
    $it = one("SELECT id, item_no, brand, category, part_number FROM items WHERE id = ?", [$itemId]);
    if (!$it) throw new RuntimeException("Item $itemId not found");
    $no = $it['item_no'] !== null ? (int) $it['item_no'] : null;
    if ($no === null) {
        $free = $wantNo && $wantNo > 0 && !scalar("SELECT 1 FROM items WHERE item_no = ?", [$wantNo]);
        $no = $free ? $wantNo : (int) scalar("SELECT COALESCE(MAX(item_no), 0) + 1 FROM items");
        q("UPDATE items SET item_no = ? WHERE id = ?", [$no, $itemId]);
    }
    $code = item_code($it['brand'], $it['category'], $no);
    if ($code !== $it['part_number']) {
        q("UPDATE items SET part_number = ? WHERE id = ?", [$code, $itemId]);
        foreach (['invoice_items', 'quotation_items', 'purchase_items'] as $t) {
            q("UPDATE $t SET part_number = ? WHERE item_id = ?", [$code, $itemId]);
        }
        refresh_bill_pdfs(array_column(all("SELECT DISTINCT invoice_id FROM invoice_items WHERE item_id = ?", [$itemId]), 'invoice_id'));
    }
    return $code;
}

/** Insert a new stock item with an auto part number. $data must not need a part_number. Returns the new id. */
function create_item(array $data): int
{
    unset($data['part_number'], $data['item_no']);
    // temporary unique placeholder (part_number is NOT NULL UNIQUE) until the number is assigned
    $id = insert('items', $data + ['part_number' => 'TMP-' . bin2hex(random_bytes(6))]);
    sync_item_code((int) $id);
    return (int) $id;
}

/** Stock item whose own code or supplier/manufacturer part number equals $pn (case-insensitive). */
function find_item_by_pn(string $pn): ?array
{
    if (trim($pn) === '') return null;
    return one("SELECT * FROM items WHERE part_number = ? OR mfr_part_no = ? ORDER BY part_number = ? DESC LIMIT 1", [$pn, $pn, $pn]) ?: null;
}
