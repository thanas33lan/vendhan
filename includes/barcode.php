<?php
/**
 * Barcodes for products that have none from the maker (app 1.30). Each product gets an in-shop EAN-13 made from its
 * own number (items.id): "2" (in-store range) + "0" + the id in 10 digits + the check digit — e.g. id 57 → 2000000000572.
 * It is saved in items.barcode the first time it is needed, so scanning finds the product (bill, stock) like any barcode.
 * ean13_svg() draws it for the label page (admin/items/label.php); the app prints it on the Bluetooth printer.
 */

/** The EAN-13 check digit of 12 digits. */
function ean13_check(string $d12): int
{
    $s = 0;
    for ($i = 0; $i < 12; $i++) $s += (int) $d12[$i] * ($i % 2 ? 3 : 1);
    return (10 - $s % 10) % 10;
}

/** The in-shop code for a product id ("2" + "0"…; another prefix digit when that code is taken by a different product). */
function item_internal_barcode(int $id): string
{
    foreach (['20', '21', '22', '23', '24'] as $pre) {
        $d12 = $pre . str_pad((string) $id, 10, '0', STR_PAD_LEFT);
        $code = $d12 . ean13_check($d12);
        $other = scalar("SELECT id FROM items WHERE barcode = ? AND id <> ? LIMIT 1", [$code, $id]);
        if (!$other) return $code;
    }
    throw new RuntimeException('Could not make a free barcode for this product.');
}

/** The product's barcode — its own, or a new in-shop one saved now ($make = false: only read). null when none. */
function item_barcode_ensure(int $id, bool $make = true): ?string
{
    $cur = trim((string) scalar("SELECT barcode FROM items WHERE id = ?", [$id]));
    if ($cur !== '') return $cur;
    if (!$make) return null;
    $code = item_internal_barcode($id);
    q("UPDATE items SET barcode = ? WHERE id = ? AND (barcode IS NULL OR barcode = '')", [$code, $id]);
    return trim((string) scalar("SELECT barcode FROM items WHERE id = ?", [$id])) ?: $code;
}

/** Is it a valid EAN-13 (13 digits, right check digit)? */
function is_ean13(string $c): bool
{
    return (bool) preg_match('/^\d{13}$/', $c) && ean13_check(substr($c, 0, 12)) === (int) $c[12];
}

/** SVG of a barcode: EAN-13 when the code is one, else Code 128 (any text a maker printed). $h = bar height in px. */
function barcode_svg(string $code, int $h = 56, float $m = 2.0): string
{
    $bits = is_ean13($code) ? ean13_bits($code) : code128_bits($code);
    $w = strlen($bits) * $m + 20 * $m;
    $x = 10 * $m; $rects = '';
    for ($i = 0, $n = strlen($bits); $i < $n; $i++) {
        if ($bits[$i] !== '1') continue;
        $j = $i; while ($j + 1 < $n && $bits[$j + 1] === '1') $j++;
        $rects .= '<rect x="' . ($x + $i * $m) . '" y="0" width="' . (($j - $i + 1) * $m) . '" height="' . $h . '"/>';
        $i = $j;
    }
    $txt = htmlspecialchars($code, ENT_QUOTES);
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . ($h + 16) . '" width="' . $w . '" height="' . ($h + 16) . '" role="img" aria-label="' . $txt . '">'
        . '<rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $rects . '</g>'
        . '<text x="' . ($w / 2) . '" y="' . ($h + 13) . '" font-family="monospace" font-size="13" text-anchor="middle" letter-spacing="1">' . $txt . '</text></svg>';
}

function ean13_bits(string $c): string
{
    $L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    $G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];
    $R = ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'];
    $P = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];
    $par = $P[(int) $c[0]];
    $b = '101';
    for ($i = 1; $i <= 6; $i++) $b .= $par[$i - 1] === 'L' ? $L[(int) $c[$i]] : $G[(int) $c[$i]];
    $b .= '01010';
    for ($i = 7; $i <= 12; $i++) $b .= $R[(int) $c[$i]];
    return $b . '101';
}

/** Code 128 (set B, printable ASCII) as bars. */
function code128_bits(string $s): string
{
    static $P = ['11011001100','11001101100','11001100110','10010011000','10010001100','10001001100','10011001000','10011000100','10001100100','11001001000',
      '11001000100','11000100100','10110011100','10011011100','10011001110','10111001100','10011101100','10011100110','11001110010','11001011100',
      '11001001110','11011100100','11001110100','11101101110','11101001100','11100101100','11100100110','11101100100','11100110100','11100110010',
      '11011011000','11011000110','11000110110','10100011000','10001011000','10001000110','10110001000','10001101000','10001100010','11010001000',
      '11000101000','11000100010','10110111000','10110001110','10001101110','10111011000','10111000110','10001110110','11101110110','11010001110',
      '11000101110','11011101000','11011100010','11011101110','11101011000','11101000110','11100010110','11101101000','11101100010','11100011010',
      '11101111010','11001000010','11110001010','10100110000','10100001100','10010110000','10010000110','10000101100','10000100110','10110010000',
      '10110000100','10011010000','10011000010','10000110100','10000110010','11000010010','11001010000','11110111010','11000010100','10001111010',
      '10100111100','10010111100','10010011110','10111100100','10011110100','10011110010','11110100100','11110010100','11110010010','11011011110',
      '11011110110','11110110110','10101111000','10100011110','10001011110','10111101000','10111100010','11110101000','11110100010','10111011110',
      '10111101110','11101011110','11110101110','11010000100','11010010000','11010011100','1100011101011'];
    $s = preg_replace('/[^\x20-\x7E]/', '', $s);
    $sum = 104; $b = $P[104];
    for ($i = 0, $n = strlen($s); $i < $n; $i++) { $v = ord($s[$i]) - 32; $sum += $v * ($i + 1); $b .= $P[$v]; }
    return $b . $P[$sum % 103] . $P[106];
}

// ---- label sheets (admin/items/label.php → label_print.php), 2026-12-25

const LABELS_EACH_MAX = 500;    // of one product
const LABELS_MAX = 3000;        // in one print
const LABELS_ITEMS_MAX = 500;   // products in one print

/** Sticker sizes in mm. A4 sheets: w × h of one sticker, columns × rows, the first one's left / top, gap between columns. roll = a label printer, one sticker a page. */
const LABEL_LAYOUTS = [
    'a4-65'  => ['name' => 'A4, 65 labels (38 × 21 mm)',  'w' => 38.1, 'h' => 21.2, 'cols' => 5, 'rows' => 13, 'left' => 4.75, 'top' => 10.7,  'gap' => 2.5],
    'a4-40'  => ['name' => 'A4, 40 labels (48 × 25 mm)',  'w' => 48.5, 'h' => 25.4, 'cols' => 4, 'rows' => 10, 'left' => 8,    'top' => 21.5,  'gap' => 0],
    'a4-24'  => ['name' => 'A4, 24 labels (64 × 34 mm)',  'w' => 63.5, 'h' => 33.9, 'cols' => 3, 'rows' => 8,  'left' => 7.25, 'top' => 12.9,  'gap' => 2.5],
    'a4-21'  => ['name' => 'A4, 21 labels (64 × 38 mm)',  'w' => 63.5, 'h' => 38.1, 'cols' => 3, 'rows' => 7,  'left' => 7.25, 'top' => 15.15, 'gap' => 2.5],
    'a4-12'  => ['name' => 'A4, 12 labels (100 × 44 mm)', 'w' => 100,  'h' => 44,   'cols' => 2, 'rows' => 6,  'left' => 4,    'top' => 16.5,  'gap' => 2],
    'r50-25' => ['name' => 'Label printer, 50 × 25 mm',   'w' => 50,   'h' => 25,   'roll' => true],
    'r38-25' => ['name' => 'Label printer, 38 × 25 mm',   'w' => 38,   'h' => 25,   'roll' => true],
];

/** "12:5,40:1" → [12 => 5, 40 => 1] (product id => labels), within the limits. */
function label_counts(string $s): array
{
    $o = []; $sum = 0;
    foreach (explode(',', $s) as $p) {
        if (!preg_match('/^(\d{1,10}):(\d{1,6})$/', trim($p), $m) || !(int) $m[1] || isset($o[(int) $m[1]])) continue;
        $n = min((int) $m[2], LABELS_EACH_MAX, LABELS_MAX - $sum);
        if ($n < 1 || count($o) >= LABELS_ITEMS_MAX) continue;
        $o[(int) $m[1]] = $n; $sum += $n;
    }
    return $o;
}

/** The price on a label: the MRP, or — without one — the selling price as the Stock list shows it. '' = none. */
function label_price(array $it): string
{
    if ((float) $it['mrp'] > 0) return 'MRP ' . inr($it['mrp']);
    if ((float) $it['sale_price'] <= 0) return '';
    return inr((int) $it['price_includes_gst'] === 1 ? with_gst($it['sale_price'], $it['gst_rate']) : $it['sale_price']);
}

/**
 * The page to print (a whole HTML document). $items: rows of items (with a barcode), $counts: id => labels.
 * $o: layout, name, mrp (bool),  brand, cat (bool), skip (stickers already used on the first A4 sheet), dx / dy (mm), lines (cut lines).
 */
function label_sheet_html(array $items, array $counts, array $o): string
{
    $L = LABEL_LAYOUTS[$o['layout'] ?? ''] ?? LABEL_LAYOUTS['a4-40'];
    $roll = !empty($L['roll']);
    if ($roll) $L += ['cols' => 1, 'rows' => 1, 'left' => 0, 'top' => 0, 'gap' => 0];
    $per = $L['cols'] * $L['rows'];
    $dx = max(-10, min(10, (float) ($o['dx'] ?? 0))); $dy = max(-10, min(10, (float) ($o['dy'] ?? 0)));
    $pad = 1.5; $inner = $L['w'] - 2 * $pad;
    $small = $L['h'] < 24;
    $cells = $roll ? [] : array_fill(0, max(0, min($per - 1, (int) ($o['skip'] ?? 0))), '');
    $defs = '';
    foreach ($items as $it) {
        $id = (int) $it['id']; $code = trim((string) $it['barcode']);
        if ($code === '' || empty($counts[$id])) continue;
        $bits = is_ean13($code) ? ean13_bits($code) : code128_bits($code);
        $mods = strlen($bits) + 20;   // 10 bars' width of white on both sides
        $d = '';
        preg_match_all('/1+/', $bits, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$run, $at]) $d .= 'M' . ($at + 10) . ' 0h' . strlen($run) . 'v10h-' . strlen($run) . 'z';
        $defs .= '<symbol id="b' . $id . '" viewBox="0 0 ' . $mods . ' 10" preserveAspectRatio="none"><path d="' . $d . '"/></symbol>';
        $h = '';
        if (!empty($o['name'])) $h .= '<div class="nm">' . e($it['name']) . '</div>';
        $sub = implode(' · ', array_filter(array_map('trim', [!empty($o['name']) && !$small ? (string) $it['part_number'] : '',   // the code goes with the name
            !empty($o['brand']) ? (string) $it['brand'] : '', !empty($o['cat']) ? (string) ($it['category'] ?? '') : '']), 'strlen'));
        if ($sub !== '') $h .= '<div class="sub">' . e($sub) . '</div>';
        $h .= '<svg style="width:' . round(min($inner, $mods * 0.42), 2) . 'mm"><use href="#b' . $id . '"/></svg><div class="cd">' . e($code) . '</div>';
        if (!empty($o['mrp']) && ($p = label_price($it)) !== '') $h .= '<div class="pr">' . e($p) . '</div>';
        for ($i = 0; $i < $counts[$id]; $i++) $cells[] = $h;
    }
    $pages = '';
    if ($defs !== '') foreach (array_chunk($cells, $per) as $chunk) {
        $pages .= '<div class="page">';
        foreach ($chunk as $i => $h) {
            if ($h === '') continue;
            $x = $L['left'] + ($i % $L['cols']) * ($L['w'] + $L['gap']) + $dx;
            $y = $L['top'] + intdiv($i, $L['cols']) * $L['h'] + $dy;
            $pages .= '<div class="lbl" style="left:' . round($x, 2) . 'mm;top:' . round($y, 2) . 'mm">' . $h . '</div>';
        }
        $pages .= '</div>';
    }
    [$pw, $ph] = $roll ? [$L['w'], $L['h']] : [210, 297];
    $f = $small ? 6.5 : ($L['h'] < 30 ? 7.5 : 9);
    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Barcode labels</title><style>
@page { size: ' . ($roll ? $pw . 'mm ' . $ph . 'mm' : 'A4 portrait') . '; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; background: #fff; color: #000; font-family: Arial, "Noto Sans Tamil", sans-serif; }
.page { position: relative; width: ' . $pw . 'mm; height: ' . ($ph - 0.1) . 'mm; overflow: hidden; break-after: page; background: #fff; }
.page:last-of-type { break-after: auto; }
.lbl { position: absolute; width: ' . $L['w'] . 'mm; height: ' . $L['h'] . 'mm; padding: 1mm ' . $pad . 'mm; overflow: hidden; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; line-height: 1.15;' . (!empty($o['lines']) ? ' outline: .2mm dashed #999; outline-offset: -.1mm;' : '') . ' }
.lbl > * { flex: none; max-width: 100%; }
.nm { font-size: ' . $f . 'pt; font-weight: 700; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: ' . ($small ? 1 : 2) . '; overflow-wrap: anywhere; }
.sub { font-size: ' . ($f - 1) . 'pt; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: ' . ($small ? 1 : 2) . '; overflow-wrap: anywhere; }
.lbl svg { flex: 1 1 0; min-height: 5mm; max-height: 16mm; margin-top: .5mm; display: block; shape-rendering: crispEdges; }
.cd { font-size: ' . ($f - .5) . 'pt; letter-spacing: .3mm; margin-top: .4mm; white-space: nowrap; overflow: hidden; }
.pr { font-size: ' . ($f + .5) . 'pt; font-weight: 700; white-space: nowrap; }
.none { padding: 24px; font-size: 15px; color: #555; }
@media screen { html, body { background: #e9ecef; } body { zoom: var(--z, 1); padding: 8px; } .page { margin: 0 auto 8px; box-shadow: 0 1px 4px rgba(0,0,0,.25); } .lbl { box-shadow: inset 0 0 0 1px #dde1e6; } }
</style></head><body>'
        . ($pages !== '' ? '<svg width="0" height="0" style="position:absolute" aria-hidden="true">' . $defs . '</svg>' . $pages : '<div class="none">Add a product to see its labels here.</div>')
        . '<script>(function () { var f = function () { var p = document.querySelector(".page"); if (p) document.documentElement.style.setProperty("--z", Math.min(1, innerWidth / (p.offsetWidth + 34)).toFixed(3)); }; f(); addEventListener("resize", f); })();</script></body></html>';
}
