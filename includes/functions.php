<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/serials.php';   // serial numbers of units (battery …): bills, purchases, PDFs
require_once __DIR__ . '/validate.php';  // field checks (phone, GSTIN, amounts, dates, passwords) shared by web and app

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

require_once __DIR__ . '/error_page.php';   // designed not-found / not-allowed pages
require_once __DIR__ . '/party_scope.php';  // logins limited to their own customers / suppliers (V047)

function url(string $path = ''): string
{
    return BASE_URL . clean_path(ltrim($path, '/'));
}

/**
 * Clean addresses (.htaccess): page links without ".php" — admin/login.php → admin/login, admin/index.php → admin/.
 * Endpoints the app and other servers call by name (…/api/…, captcha.php, licence_*.php, site_ask.php, install.php)
 * keep their name. CLEAN_URLS = false in config/local.php turns it off (a server that ignores .htaccess).
 */
function clean_path(string $path): string
{
    if ((defined('CLEAN_URLS') && !CLEAN_URLS) || !str_contains($path, '.php')) return $path;
    $file = (string) preg_replace('/[?#].*$/s', '', $path);
    if (str_contains($file, 'api/') || preg_match('~(^|/)(captcha|find|licence_api|licence_chat|licence_notify|site_ask|install|robots|sitemap|testimonials)\.php$~', $file)) return $path;
    return (string) preg_replace(['~(^|/)index\.php(?=$|[?#])~', '~\.php(?=$|[?#])~'], ['$1', ''], $path, 1);
}

function redirect(string $path): void
{
    header('Location: ' . (str_starts_with($path, 'http') ? $path : url($path)));
    exit;
}

/** The alerts at the top of a page (messages are made by the code: trusted HTML, user text inside is escaped with e()). */
function flash_html(array $list): string
{
    $out = '';
    foreach ($list as $f) {
        $type = in_array($f['type'], ['success', 'danger', 'warning', 'info', 'primary', 'secondary', 'light', 'dark'], true) ? $f['type'] : 'info';
        $out .= '<div class="alert alert-' . $type . ' alert-dismissible fade show d-print-none" role="' . ($type === 'danger' || $type === 'warning' ? 'alert' : 'status') . '">'
              . $f['msg'] . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    }
    return $out;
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

/** "today", "yesterday", "12 days ago"; a coming date: "tomorrow", "in 3 days". '' without a date. */
function days_ago(?string $date): string
{
    if (!$date) return '';
    $d = (int) round((strtotime(today()) - strtotime(substr($date, 0, 10))) / 86400);
    return $d === 0 ? 'today' : ($d === 1 ? 'yesterday' : ($d > 1 ? $d . ' days ago' : ($d === -1 ? 'tomorrow' : 'in ' . -$d . ' days')));
}

/** HTML: the date with how long ago beside it (app 1.64). Sorting, exports and print leave the .d-ago part out. */
function date_ago(?string $date, string $empty = ''): string
{
    if (!$date) return $empty;
    return date('d-M-Y', strtotime($date)) . ' <span class="d-ago">' . days_ago($date) . '</span>';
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

/**
 * Late bills: GST bills dated in a month whose GST return is already filed (setting gst_filed_upto = 'YYYY-MM'),
 * or ticked "late bill" for an earlier month. They keep their date but are reported in the GST return of the month
 * they are entered in, so a filed month's report never changes.
 */
function gst_filed_upto(): string
{
    $v = (string) setting('gst_filed_upto', '');
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) ? $v : '';
}

/** Has the database got invoices.gst_period (migration V021)? Until then, late bills can't be saved; ordinary bills work as before. */
function gst_late_ready(): bool
{
    static $ok = null;
    return $ok ??= (bool) all("SHOW COLUMNS FROM invoices LIKE 'gst_period'");
}

/** Has the database got suppliers.phone2 (migration V034)? Until then the second-phone box is hidden. */
function supplier_phone2_ready(): bool
{
    static $ok = null;
    return $ok ??= (bool) all("SHOW COLUMNS FROM suppliers LIKE 'phone2'");
}

/** Has the database got suppliers.legal_name (migration V065)? Until then the legal-name box is hidden. */
function supplier_legal_ready(): bool
{
    static $ok = null;
    return $ok ??= (bool) all("SHOW COLUMNS FROM suppliers LIKE 'legal_name'");
}

/** GSTIN without spaces / punctuation, upper case — for comparing two GSTINs. */
function norm_key_gstin(string $g): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $g));
}

/** A supplier's phone numbers, "phone / phone2" (either may be empty). */
function supplier_phones(array $s): string
{
    return implode(' / ', array_filter([trim((string) ($s['phone'] ?? '')), trim((string) ($s['phone2'] ?? ''))], 'strlen'));
}

/** Is a bill dated $date in a month already marked as filed? */
function gst_month_filed(string $date): bool
{
    $f = gst_filed_upto();
    return $f !== '' && substr($date, 0, 7) <= $f;
}

/** GST return month a late bill entered today goes into: this month (or the first month after the filed ones). */
function gst_late_period(): string
{
    $p = date('Y-m');
    $f = gst_filed_upto();
    return $f !== '' && $f >= $p ? date('Y-m', strtotime($f . '-01 +1 month')) : $p;
}

/**
 * Late bill number: the last GST bill number used on or before $date in its financial year, then LT001, LT002 …
 * e.g. last bill of 12-Oct was VEN2026-27/12 -> VEN2026-27/12LT001. The ordinary series (13, 14 …) is not touched.
 */
function next_late_invoice_no(string $prefix, string $date): string
{
    $base = $prefix . fin_year_full($date) . '/';
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base) . '%';
    $n = max(
        // ordinary bills (plain numbers; not receipts 26A or late bills 12LT001)
        (int) scalar("SELECT MAX(CAST(SUBSTRING(invoice_no, ?) AS UNSIGNED)) FROM invoices
                      WHERE invoice_no LIKE ? AND SUBSTRING(invoice_no, ?) REGEXP '^[0-9]+$' AND invoice_date <= ?",
                     [strlen($base) + 1, $like, strlen($base) + 1, $date]),
        // day bills (DIRECT CUSTOMERS) of that date or before
        (int) scalar("SELECT MAX(CAST(SUBSTRING(invoice_no, ?) AS UNSIGNED)) FROM day_bills
                      WHERE invoice_no LIKE ? AND SUBSTRING(invoice_no, ?) REGEXP '^[0-9]+$' AND bill_date <= ?",
                     [strlen($base) + 1, $like, strlen($base) + 1, $date]));
    $stem = $base . $n . 'LT';
    $likeStem = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $stem) . '%';
    $seq = (int) scalar("SELECT MAX(CAST(SUBSTRING(invoice_no, ?) AS UNSIGNED)) FROM invoices WHERE invoice_no LIKE ?",
                        [strlen($stem) + 1, $likeStem]);
    return $stem . str_pad((string) ($seq + 1), 3, '0', STR_PAD_LEFT);
}

/** Why the date of a saved bill can never be changed, or null (then bill_date_error() checks the new date). */
function bill_date_lock(array $inv): ?string
{
    if (!empty($inv['day_bill_id'])) return 'This receipt belongs to a day bill, so it keeps the day bill\'s date.';
    if ($inv['invoice_type'] !== 'gst') return null;   // cash bills are in no GST return
    if (!empty($inv['gst_period'])) return 'This is a late bill: its number and GST month are fixed, so the date stays.';
    if (gst_month_filed($inv['invoice_date'])) return 'GST for ' . date('F Y', strtotime($inv['invoice_date'])) . ' is already filed, so the date of this bill stays.';
    return null;
}

/** First date a saved GST bill may move to: its number carries the financial year, and filed GST months stay closed. '' = no limit (cash bill). */
function bill_date_min(array $inv): string
{
    if ($inv['invoice_type'] !== 'gst') return '';
    $fy = substr(fin_year_full($inv['invoice_date']), 0, 4) . '-04-01';
    $f = gst_filed_upto();
    return $f === '' ? $fy : max($fy, date('Y-m-d', strtotime($f . '-01 +1 month')));
}

/** May this saved bill be dated $new? An error text, or null when it may (or the date is unchanged). The bill number stays. */
function bill_date_error(array $inv, string $new): ?string
{
    if ($new === $inv['invoice_date']) return null;
    if ($why = bill_date_lock($inv)) return $why;
    if ($new > today()) return 'The bill date is in the future.';
    if ($inv['invoice_type'] !== 'gst') return null;
    if (fin_year_full($new) !== fin_year_full($inv['invoice_date'])) return 'The bill number ' . $inv['invoice_no'] . ' belongs to the year ' . fin_year_full($inv['invoice_date']) . '. Choose a date in that year.';
    if ($new < bill_date_min($inv)) return 'GST for ' . date('F Y', strtotime($new)) . ' is already filed. Choose a later date.';
    return null;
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
    require_once __DIR__ . '/godowns.php';
    $godown = godown_stock_move($itemId, $qtyChange);   // the working godown's stock too (V039); null before godowns exist
    insert('stock_movements', ($godown ? ['godown_id' => $godown] : []) + [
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
        ? '<span class="badge badge-soft-dealer">' . biz('dealer') . '</span>'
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

/**
 * SQL: what one unit of a sold line cost. Purchase prices are kept before GST. On a line sold with GST that is the cost (the
 * GST paid is set off against the GST collected); a line sold without GST (cash bill) has the GST paid inside its cost.
 * $line = alias of the bill / return line (its gst_rate), $item = alias of items (may be LEFT JOINed).
 */
function unit_cost_sql(string $line = 'ii', string $item = 'it'): string
{
    return "(COALESCE($item.purchase_price, 0) * IF($line.gst_rate > 0, 1, 1 + COALESCE($item.gst_rate, 0) / 100))";
}

/** Price before GST -> including GST, and back. */
function with_gst($excl, $gstRate): float { return round((float) $excl * (1 + (float) $gstRate / 100), 2); }
function without_gst($incl, $gstRate, int $dp = 4): float { return round((float) $incl / (1 + (float) $gstRate / 100), $dp); }

/**
 * "Save as new price" from a bill line: the rate typed on the bill becomes the product's Retail ($type 'retail')
 * or Dealer ('dealer') price. $typedIncl = the rate was typed including GST (GST bill with "Rates incl. GST").
 * Stored before GST like every item price. Returns [name, new price incl. GST] or null when nothing changed.
 */
function save_item_price_from_bill(int $itemId, string $type, float $typedRate, bool $typedIncl, ?int $invoiceId = null): ?array
{
    $item = one("SELECT id, name, gst_rate, sale_price, dealer_price FROM items WHERE id = ?", [$itemId]);
    if (!$item || $typedRate <= 0) return null;
    $col = $type === 'dealer' ? 'dealer_price' : 'sale_price';
    $excl = $typedIncl ? without_gst($typedRate, $item['gst_rate']) : round($typedRate, 4);
    if (abs($excl - (float) $item[$col]) < 0.0001) return null;
    q("UPDATE items SET $col = ? WHERE id = ?", [$excl, $itemId]);
    log_price_changes($itemId, [$col => (float) $item[$col]], [$col => $excl], 'bill', $invoiceId, null, true);
    return [$item['name'], $type, with_gst($excl, $item['gst_rate'])];
}

const PRICE_FIELDS = ['purchase_price' => 'Purchase', 'sale_price' => 'Retail', 'dealer_price' => 'Dealer', 'mrp' => 'MRP'];

/**
 * Record price changes of one item: $old / $new are [field => value] (before GST; MRP incl. GST, as stored).
 * Only fields present in $new that really changed are logged. $seen = false makes it a notification
 * (supplier purchases); the user's own changes (bill, item form) are logged as already seen.
 * Returns the number of fields logged.
 */
function log_price_changes(int $itemId, array $old, array $new, string $source, ?int $refId = null, ?int $supplierId = null, bool $seen = false): int
{
    $n = 0;
    foreach ($new as $f => $v) {
        if (!isset(PRICE_FIELDS[$f]) || !array_key_exists($f, $old)) continue;
        if (abs((float) $v - (float) $old[$f]) < 0.005) continue;
        insert('item_price_changes', [
            'item_id' => $itemId, 'field' => $f, 'old_value' => (float) $old[$f], 'new_value' => (float) $v,
            'source' => $source, 'ref_id' => $refId, 'supplier_id' => $supplierId,
            'created_by' => $GLOBALS['U']['id'] ?? null, 'seen_at' => $seen ? date('Y-m-d H:i:s') : null,
        ]);
        $n++;
    }
    return $n;
}

/** Unseen supplier price changes, newest first ($itemId = one product, 0 = all products). */
function unseen_price_changes(int $itemId = 0, int $limit = 200): array
{
    $w = $itemId ? 'AND c.item_id = ' . $itemId : '';
    return all("SELECT c.*, i.name, i.part_number, i.gst_rate, i.price_includes_gst, i.purchase_price AS cur_buy,
                       i.sale_price AS cur_sale, s.name AS supplier_name, p.bill_no, p.bill_date
                FROM item_price_changes c JOIN items i ON i.id = c.item_id
                LEFT JOIN suppliers s ON s.id = c.supplier_id LEFT JOIN purchases p ON p.id = c.ref_id AND c.source = 'purchase'
                WHERE c.seen_at IS NULL $w ORDER BY c.id DESC LIMIT " . (int) $limit);
}

/** A price as the item shows it (its own incl./before GST mode; MRP and the purchase price are always incl. GST). */
function price_show(array $row, string $field, $value): string
{
    if ($field === 'purchase_price' || ($field !== 'mrp' && (int) $row['price_includes_gst'] === 1)) $value = with_gst($value, $row['gst_rate']);
    return inr((float) $value);
}

/** "Purchase ₹300 → ₹320 (+6.7%)" for one change row. */
function price_change_text(array $c): string
{
    $o = (float) $c['old_value']; $n = (float) $c['new_value'];
    $pct = $o > 0 ? round(($n - $o) / $o * 100, 1) : null;
    $cls = $n > $o ? 'text-danger' : 'text-success';
    if ($c['field'] !== 'purchase_price') $cls = $n > $o ? 'text-success' : 'text-danger';   // selling price up = good
    return '<strong>' . PRICE_FIELDS[$c['field']] . '</strong> ' . price_show($c, $c['field'], $o) . ' → <strong class="' . $cls . '">'
         . price_show($c, $c['field'], $n) . '</strong>' . ($pct !== null ? ' <span class="' . $cls . ' small">(' . ($pct > 0 ? '+' : '') . $pct . '%)</span>' : '');
}

/** Where a change came from: "ABC Motors · Bill 123 · 16-Nov-2026" (linked to the purchase). */
function price_change_source(array $c): string
{
    if ($c['source'] === 'purchase') {
        $t = e($c['supplier_name'] ?: 'Supplier') . ($c['bill_no'] ? ' · Bill ' . e($c['bill_no']) : '');
        return '<a href="' . url('admin/purchases/view.php?id=' . (int) $c['ref_id']) . '">' . $t . '</a>';
    }
    if ($c['source'] === 'bill') return $c['ref_id'] ? '<a href="' . url('admin/invoices/view.php?id=' . (int) $c['ref_id']) . '">Bill</a>' : 'Saved from a bill';
    return 'Edited on item form';
}

/**
 * Notification card: supplier price updates not yet seen. $itemId = 0 for the Stock list (all products),
 * otherwise only that product. Empty string when there is nothing new.
 */
function price_alert_html(int $itemId = 0): string
{
    if (!can('items.cost')) return '';   // buying prices are hidden from this role
    $rows = unseen_price_changes($itemId);
    if (!$rows) return '';
    $items = count(array_unique(array_column($rows, 'item_id')));
    $back = $_SERVER['REQUEST_URI'] ?? '';
    ob_start(); ?>
<div class="price-alert card mb-3" id="priceAlert">
  <div class="card-body py-2">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <span class="pa-bell"><i class="bi bi-bell-fill"></i></span>
      <div class="flex-grow-1">
        <div class="fw-semibold"><?= $itemId ? 'New price from supplier' : ($items . ' product' . ($items > 1 ? 's' : '') . ' got a new price from suppliers') ?></div>
        <small class="text-muted">The last purchase changed <?= $itemId ? 'this product\'s' : 'these' ?> prices. Check the selling price still gives a good margin.</small>
      </div>
      <form method="post" action="<?= url('admin/items/price_seen.php') ?>" class="m-0">
        <?= csrf_field() ?><input type="hidden" name="item_id" value="<?= $itemId ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
        <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-check2-all"></i> Mark as seen</button>
      </form>
    </div>
    <div class="table-responsive mt-2">
      <table class="table table-sm mb-0 pa-table" data-no-sort>
        <tbody>
        <?php foreach (array_slice($rows, 0, $itemId ? 50 : 30) as $c):
            $buy = (float) $c['cur_buy']; $sale = (float) $c['cur_sale'];
            $margin = $buy > 0 && $sale > 0 ? round(($sale - $buy) / $buy * 100, 1) : null; ?>
          <tr>
            <?php if (!$itemId): ?><td><a class="fw-semibold" href="<?= url('admin/items/edit.php?id=' . (int) $c['item_id']) ?>"><?= e($c['name']) ?></a><br><small class="text-muted"><?= e($c['part_number']) ?></small></td><?php endif; ?>
            <td><?= price_change_text($c) ?></td>
            <td class="small"><?php if ($margin !== null && $c['field'] === 'purchase_price'): ?>Retail <?= inr(with_gst($sale, $c['gst_rate'])) ?> · margin
              <span class="<?= $margin < 10 ? 'text-danger fw-semibold' : 'text-muted' ?>"><?= $margin ?>%</span><?php endif; ?></td>
            <td class="small text-muted"><?= price_change_source($c) ?><br><?= date('d-M-Y', strtotime($c['bill_date'] ?: $c['created_at'])) ?></td>
            <?php if (!$itemId): ?><td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= url('admin/items/edit.php?id=' . (int) $c['item_id']) ?>#prices" title="Change selling price"><i class="bi bi-pencil"></i></a></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        <?php if (count($rows) > ($itemId ? 50 : 30)): ?><tr><td colspan="5" class="text-muted small">… and <?= count($rows) - ($itemId ? 50 : 30) ?> more</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php return (string) ob_get_clean();
}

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
    // goods the customer brought back (sales returns / credit notes); a refund is its own negative payment
    require_once __DIR__ . '/credit_notes.php';
    $cn     = customer_credited($customerId);
    return round((float) $c['opening_balance'] + $inv - $atBill - $pay - $goods - $cn, 2);
}

/** Supplier outstanding (what we owe) = opening + purchases - payments - purchase returns - goods the supplier took */
function supplier_balance(int $supplierId): float
{
    $s = one("SELECT opening_balance FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) return 0.0;
    $pur = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = ?", [$supplierId]);
    // payments: + paid to the supplier, - money the supplier paid us
    $pay = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = ?", [$supplierId]);
    // goods sent back (purchase returns) and goods the supplier took from our stock reduce what we owe
    $ret = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE supplier_id = ?", [$supplierId]);
    $took = (float) scalar("SELECT COALESCE(SUM(total),0) FROM supplier_goods WHERE supplier_id = ?", [$supplierId]);
    return round((float) $s['opening_balance'] + $pur - $pay - $ret - $took, 2);
}

/**
 * What we owed the supplier just before a bill dated $date — the figure a supplier writes as "O/B" on that bill.
 * Bills before that date count (same date: only bills entered earlier than $purchaseId; no $purchaseId = a new bill,
 * so all of that day's bills count); payments, returns and goods taken count only before that date (a payment made
 * the same day is taken as made after the bill). The bill itself and money paid with it never count.
 */
function supplier_balance_before(int $supplierId, string $date, int $purchaseId = 0): float
{
    $s = one("SELECT opening_balance FROM suppliers WHERE id = ?", [$supplierId]);
    if (!$s) return 0.0;
    $pur = (float) scalar($purchaseId
        ? "SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = ? AND (bill_date < ? OR (bill_date = ? AND id < ?))"
        : "SELECT COALESCE(SUM(total),0) FROM purchases WHERE supplier_id = ? AND bill_date <= ?",
        $purchaseId ? [$supplierId, $date, $date, $purchaseId] : [$supplierId, $date]);
    $pay = (float) scalar("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE supplier_id = ? AND paid_on < ? AND (purchase_id IS NULL OR purchase_id <> ?)",
        [$supplierId, $date, $purchaseId]);
    $ret = (float) scalar("SELECT COALESCE(SUM(total),0) FROM purchase_returns WHERE supplier_id = ? AND return_date < ?", [$supplierId, $date]);
    $took = (float) scalar("SELECT COALESCE(SUM(total),0) FROM supplier_goods WHERE supplier_id = ? AND entry_date < ?", [$supplierId, $date]);
    return round((float) $s['opening_balance'] + $pur - $pay - $ret - $took, 2);
}

/**
 * GST billing on (default) or off — Settings → Company & invoice on the website. Off: the app has no GST bill, no HSN codes and no
 * GST rates (cash bills only), and the website's new bills are cash bills. Saved GST bills stay as they are.
 */
function gst_on(): bool { return setting('gst_on', '1') !== '0'; }

require_once __DIR__ . '/party_dues.php';   // what is still owed on bills, and since how many days

/** Paid at billing + payments linked to the bill. Money on account is not in it: see bill_with_due(). */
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
    require_once __DIR__ . '/credit_notes.php';
    $paid = invoice_paid_total($invoiceId) + invoice_credited($invoiceId);   // goods returned on the bill settle it too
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

/** The software provider, credited (with a link) on every screen. */
const VENDOR_NAME = 'CodeWeMedia';
const VENDOR_URL  = 'https://codewemedia.com';
const VENDOR_EMAIL = 'ceo@codewemedia.com';
const VENDOR_PHONE = '+91 99437 34726';
const VENDOR_ADDRESS = 'Sambavarvadakarai, Tenkasi, Tamil Nadu, India';

/** <a> to the provider's website around $inner (default: "Software by CodeWeMedia"). */
function vendor_credit(string $inner = '', string $class = 'vendor-credit', string $style = ''): string
{
    return '<a class="' . e($class) . '"' . ($style !== '' ? ' style="' . e($style) . '"' : '') . ' href="' . VENDOR_URL . '" target="_blank" rel="noopener" title="' . VENDOR_NAME . ' — codewemedia.com">'
         . ($inner !== '' ? $inner : 'Software by ' . VENDOR_NAME) . '</a>';
}

/** The Android app lives in ONE place (codewemedia.com/downloads, always the latest version); every site links there.
 *  APP_DOWNLOAD_URL in config/local.php overrides it ('' = no "Get the app" link on this site). */
function app_apk_url(): ?string
{
    $u = defined('APP_DOWNLOAD_URL') ? trim((string) APP_DOWNLOAD_URL) : 'https://codewemedia.com/downloads/billora';
    return $u !== '' ? $u : null;
}

/** One centred "Software by CodeWeMedia" line for the stand-alone pages (sign-in, set-up, licence, lock, share). */
function vendor_credit_line(): string
{
    return '<p style="text-align:center;font-size:12.5px;opacity:.75;margin:18px 0 6px">Software by '
         . vendor_credit(VENDOR_NAME, 'vendor-credit', 'color:inherit;font-weight:600;text-decoration:underline;text-underline-offset:3px') . '</p>';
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
            $file = UPLOADS_REL . "/favicon-$size.png";
            $abs = APP_ROOT . '/' . $file;
            if (!is_file($abs) || filemtime($abs) < filemtime($logo)) make_square_icon($logo, $abs, $size);
            if (!is_file($abs)) { $out = ''; break; }
            $out .= '<link rel="' . $rel . '" type="image/png" sizes="' . $size . 'x' . $size . '" href="' . e(url($file) . '?v=' . filemtime($abs)) . '">' . "\n";
        }
        if ($out !== '') return $out;
    }
    // no shop logo yet: the built-in logo (assets/img/logo-default.png) as icons
    return '<link rel="icon" type="image/png" sizes="32x32" href="' . e(url('assets/img/favicon-32.png')) . '">' . "\n"
         . '<link rel="icon" type="image/png" sizes="192x192" href="' . e(url('assets/img/favicon-192.png')) . '">' . "\n"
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
        @unlink(APP_ROOT . '/' . UPLOADS_REL . '/logo.' . $ext);
    }
    @unlink(APP_ROOT . '/' . UPLOADS_REL . '/favicon-32.png');
    @unlink(APP_ROOT . '/' . UPLOADS_REL . '/favicon-180.png');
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
        'yesterday'  => [date('Y-m-d', strtotime($t . ' -1 day')), date('Y-m-d', strtotime($t . ' -1 day'))],
        'week'       => [date('Y-m-d', strtotime($t . ' -' . (date('N', strtotime($t)) - 1) . ' days')), $t],   // Monday … today
        '7d'    => [date('Y-m-d', strtotime('-6 days')), $t],   // the default of list and report pages (user 2026-12-07)
        'month' => [date('Y-m-01'), $t],
        'last_month' => [date('Y-m-01', strtotime(date('Y-m-01', strtotime($t)) . ' -1 month')), date('Y-m-t', strtotime(date('Y-m-01', strtotime($t)) . ' -1 month'))],
        'quarter' => [date('Y-m-01', strtotime(date('Y-m-01', strtotime($t)) . ' -' . ((date('n', strtotime($t)) - 1) % 3) . ' months')), $t],   // Apr–Jun, Jul–Sep …
        'last_fy' => [((int) substr(fin_year_full($t), 0, 4) - 1) . '-04-01', substr(fin_year_full($t), 0, 4) . '-03-31'],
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

/** One-tap periods of a report page: each opens the page again with that period, the other filters stay. */
function date_range_chips(array $r): string
{
    $h = '<div class="ua-chips d-print-none" role="group" aria-label="Period">';
    foreach (['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', 'month' => 'This month', 'last_month' => 'Last month', 'quarter' => 'This quarter',
              'fy' => 'This financial year', 'last_fy' => 'Last financial year'] as $k => $l) {
        [$f, $t] = date_preset($k);
        $h .= '<a class="' . ($r['from'] === $f && $r['to'] === $t ? 'on' : '') . '" href="?' . e(http_build_query(['from' => $f, 'to' => $t] + array_diff_key($_GET, ['page' => 1]))) . '">' . $l . '</a>';
    }
    return $h . '</div>';
}

/**
 * Date-range picker control (one box + hidden from/to). Changing it submits the surrounding form.
 * ‹ › beside the box step back / forward by the same length (a day, a whole month, 7 days …); › stops at today (assets/js/app.js).
 */
function date_range_field(array $r, string $label = 'Date range'): string
{
    return '<div class="col-auto"><label class="form-label">' . e($label) . '</label>'
        . '<div class="input-group flex-nowrap">'
        . '<button type="button" class="btn btn-outline-secondary js-drstep" data-step="-1" title="Previous period" aria-label="Previous period">‹</button>'
        . '<span class="input-group-text"><i class="bi bi-calendar3"></i></span>'
        . '<input type="text" class="form-control js-daterange" readonly style="min-width:215px;background:#fff;cursor:pointer" value="' . e($r['label']) . '"'
        . ' data-from="' . e($r['from']) . '" data-to="' . e($r['to']) . '">'
        . '<button type="button" class="btn btn-outline-secondary js-drstep" data-step="1" title="Next period" aria-label="Next period">›</button></div>'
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
    // shop's own prefix (setup wizard: same as the bill prefix); the original shop keeps VEN
    $prefix = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) setting('item_code_prefix', ITEM_CODE_PREFIX))) ?: ITEM_CODE_PREFIX;
    return $prefix . item_code_letters($brand) . item_code_letters($category) . str_pad((string) $itemNo, 3, '0', STR_PAD_LEFT);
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
    if (function_exists('party_map_new')) party_map_new('item', (int) $id);   // V060: a login limited to its own products owns what it adds
    return (int) $id;
}

/** Stock item whose own code or supplier/manufacturer part number equals $pn (case-insensitive). */
function find_item_by_pn(string $pn): ?array
{
    if (trim($pn) === '') return null;
    return one("SELECT * FROM items WHERE part_number = ? OR mfr_part_no = ? ORDER BY part_number = ? DESC LIMIT 1", [$pn, $pn, $pn]) ?: null;
}


/**
 * PDF -> one PNG (all pages stacked top to bottom, white background), for "download as image".
 * Uses poppler's pdftoppm where PHP may run programs (this laptop: ImageMagick's PDF reading is disabled by policy
 * there); otherwise Imagick + Ghostscript (Hostinger: exec() is switched off and there is no pdftoppm).
 */
function pdf_to_png_bytes(string $pdf, int $dpi = 200): string
{
    $canExec = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
    if (!$canExec) return pdf_to_png_imagick($pdf, $dpi);
    $dir = sys_get_temp_dir() . '/vendhan_img_' . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0700)) throw new RuntimeException('Could not make a temp folder.');
    try {
        file_put_contents("$dir/in.pdf", $pdf);
        exec('pdftoppm -png -r ' . (int) $dpi . ' ' . escapeshellarg("$dir/in.pdf") . ' ' . escapeshellarg("$dir/p") . ' 2>&1', $out, $rc);
        $pages = glob("$dir/p*.png");
        natsort($pages);
        $pages = array_values($pages);
        if (($rc !== 0 || !$pages) && extension_loaded('imagick')) return pdf_to_png_imagick($pdf, $dpi);   // no pdftoppm here
        if ($rc !== 0 || !$pages) throw new RuntimeException('Could not make the image: ' . implode(' ', $out));
        if (count($pages) === 1) return (string) file_get_contents($pages[0]);
        $imgs = array_map('imagecreatefrompng', $pages);
        $w = max(array_map('imagesx', $imgs));
        $gap = (int) round($dpi / 10);
        $h = array_sum(array_map('imagesy', $imgs)) + $gap * (count($imgs) - 1);
        $all = imagecreatetruecolor($w, $h);
        imagefill($all, 0, 0, imagecolorallocate($all, 255, 255, 255));
        $y = 0;
        foreach ($imgs as $im) { imagecopy($all, $im, 0, $y, 0, 0, imagesx($im), imagesy($im)); $y += imagesy($im) + $gap; imagedestroy($im); }
        ob_start(); imagepng($all, null, 6); imagedestroy($all);
        return (string) ob_get_clean();
    } finally {
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);
    }
}

/**
 * pdf_to_png_bytes() through Imagick (Ghostscript reads the PDF): pages stacked with a small gap, on white.
 * Each page is read by its number (file.pdf[n]) — on Hostinger a plain read returns only the first page.
 */
function pdf_to_png_imagick(string $pdf, int $dpi): string
{
    if (!extension_loaded('imagick')) throw new RuntimeException('Could not make the image: no pdftoppm and no Imagick on this server.');
    $file = tempnam(sys_get_temp_dir(), 'vimg');
    try {
        file_put_contents($file, $pdf);
        $count = max(1, preg_match_all('#/Type\s*/Page(?!s)#', $pdf));
        $gap = (int) round($dpi / 10);
        $pages = [];
        for ($n = 0; $n < $count; $n++) {
            $page = new Imagick();
            $page->setResolution($dpi, $dpi);
            $page->readImage($file . '[' . $n . ']');
            $flat = new Imagick();   // on white: a PDF page is see-through
            $flat->newImage($page->getImageWidth(), $page->getImageHeight(), 'white');
            $flat->compositeImage($page, Imagick::COMPOSITE_OVER, 0, 0);
            $page->clear();
            $pages[] = $flat;
        }
        $w = max(array_map(fn($p) => $p->getImageWidth(), $pages));
        $h = array_sum(array_map(fn($p) => $p->getImageHeight(), $pages)) + $gap * (count($pages) - 1);
        $all = new Imagick();
        $all->newImage($w, $h, 'white');
        $y = 0;
        foreach ($pages as $p) { $all->compositeImage($p, Imagick::COMPOSITE_OVER, 0, $y); $y += $p->getImageHeight() + $gap; $p->clear(); }
        $all->setImageFormat('png');
        $all->setImageUnits(Imagick::RESOLUTION_PIXELSPERINCH);
        $all->setImageResolution($dpi, $dpi);
        $png = $all->getImageBlob();
        $all->clear();
        return $png;
    } finally {
        @unlink($file);
    }
}

/**
 * When a product was last used: its newest stock movement (sale, purchase, return, adjustment) — product lists and
 * searches show the recently used ones first, products never used last. $t = the items table name / alias in the query.
 */
function item_last_used_sql(string $t = 'items'): string
{
    return "(SELECT MAX(sm.created_at) FROM stock_movements sm WHERE sm.item_id = $t.id)";
}

/** When a customer was last active: newest bill or payment, else the day they were added. $t = customers table name / alias. */
function customer_last_activity_sql(string $t = 'customers'): string
{
    return "GREATEST(COALESCE((SELECT MAX(la_i.invoice_date) FROM invoices la_i WHERE la_i.customer_id = $t.id), '1000-01-01'),
                     COALESCE((SELECT MAX(la_p.paid_on) FROM customer_payments la_p WHERE la_p.customer_id = $t.id), '1000-01-01'), DATE($t.created_at))";
}

/** When a supplier was last active: newest purchase or payment, else the day they were added. $t = suppliers table name / alias. */
function supplier_last_activity_sql(string $t = 'suppliers'): string
{
    return "GREATEST(COALESCE((SELECT MAX(la_p.bill_date) FROM purchases la_p WHERE la_p.supplier_id = $t.id), '1000-01-01'),
                     COALESCE((SELECT MAX(la_s.paid_on) FROM supplier_payments la_s WHERE la_s.supplier_id = $t.id), '1000-01-01'), DATE($t.created_at))";
}
